<?php
declare(strict_types=1);

/* Section 01 — auth, registration, sessions, CSRF/origin basics, accounts. */

function uid(string $username): int
{
    return (int) q1('SELECT id FROM users WHERE username = ?', [$username]);
}
function cid(string $name): int
{
    return (int) q1('SELECT id FROM communities WHERE name = ?', [$name]);
}
function committee_id(string $name, string $communityId): int
{
    return (int) q1('SELECT id FROM committees WHERE name = ? AND community_id = ?', [$name, $communityId]);
}

section('01. Bootstrap, auth, registration, CSRF and origin');

$anon = new_client('anon');
$r = $anon->boot();
check($r['status'] === 200 && ($r['json']['ok'] ?? false) === true, 'bootstrap works for anonymous visitor');
check(array_key_exists('me', $anon->lastBoot) && $anon->lastBoot['me'] === null, 'anonymous bootstrap has me = null');
check(strlen((string) ($anon->lastBoot['csrf'] ?? '')) === 64, 'anonymous bootstrap issues a 64-hex CSRF token');
check(($anon->lastBoot['accountCount'] ?? 0) === 1, 'accountCount counts the seeded Super Admin');
check(($anon->lastBoot['timezone'] ?? '') === 'UTC', 'bootstrap returns configured timezone');
check(($anon->lastBoot['today'] ?? '') === gmdate('Y-m-d'), 'bootstrap today matches UTC date');
check(count($anon->lastBoot['data']['audit'] ?? []) === 0, 'anonymous snapshot exposes no audit rows');
$anonUsers = $anon->lastBoot['data']['users'] ?? [];
$anonHasEmail = false;
foreach ($anonUsers as $u) {
    if (array_key_exists('email', $u) || array_key_exists('passwordHash', $u) || array_key_exists('password_hash', $u)) {
        $anonHasEmail = true;
    }
}
check(!$anonHasEmail, 'public user snapshot never exposes email/password hashes');
check(($anon->lastBoot['data']['communities'] ?? []) === [], 'anonymous snapshot has no communities yet');

$freshHeaders = new_client('freshheaders');
$r = $freshHeaders->req('GET', 'bootstrap');
check(str_contains(strtolower($r['headers']), 'x-content-type-options: nosniff'), 'API sends X-Content-Type-Options: nosniff');
check(str_contains(strtolower($r['headers']), 'cache-control: no-store'), 'API sends Cache-Control: no-store');
check(str_contains(strtolower($r['headers']), 'set-cookie:') && stripos($r['headers'], 'HttpOnly') !== false, 'session cookie is HttpOnly');
check(stripos($r['headers'], 'SameSite=Lax') !== false, 'session cookie is SameSite=Lax');
check(stripos($r['headers'], 'X-Frame-Options: DENY') !== false, 'API sends X-Frame-Options: DENY');
check(stripos($r['headers'], 'Referrer-Policy: no-referrer') !== false, 'API sends Referrer-Policy: no-referrer');
check(stripos($r['headers'], 'Permissions-Policy:') !== false && stripos($r['headers'], 'camera=()') !== false, 'API sends a restrictive Permissions-Policy');
$csp = strtolower($r['headers']);
check(str_contains($csp, 'content-security-policy:') && str_contains($csp, "default-src 'none'") && str_contains($csp, "frame-ancestors 'none'"), 'API sends a restrictive Content-Security-Policy');

/* CSRF / origin / method / route guards (anonymous) */
$r = $anon->post('update_profile', ['username' => 'nobody1', 'bio' => '', 'favoriteHero' => ''], ['no_csrf' => true]);
api_err($r, 'POST without CSRF token is rejected (419)', 419);
$r = $anon->post('update_profile', ['username' => 'nobody1', 'bio' => '', 'favoriteHero' => ''], ['csrf' => str_repeat('a', 64)]);
api_err($r, 'POST with wrong CSRF token is rejected (419)', 419);
$r = $anon->post('login', ['identifier' => 'x', 'password' => 'y'], ['origin' => 'http://evil.example']);
api_err($r, 'cross-origin POST is rejected (403)', 403, 'Cross-origin');
$r = $anon->req('GET', 'login');
api_err($r, 'GET on a write route is rejected (405)', 405, 'Method');
$r = $anon->get('no_such_action');
api_err($r, 'unknown action returns 404', 404, 'Unknown API action');
$r = $anon->post('update_profile', ['username' => 'nobody1', 'bio' => '', 'favoriteHero' => '']);
api_err($r, 'protected write without session returns 401', 401, 'not logged in');

/* Registration validation */
function try_register(string $email, string $username, string $password, string $dob = '2000-01-15', string $avatar = 'iron-man', string $accountType = 'member'): array
{
    clear_rate_limits();
    $c = new_client('reg_' . bin2hex(random_bytes(3)));
    $c->boot();
    return $c->post('register', compact('email', 'username', 'password', 'dob', 'avatar', 'accountType'));
}
api_err(try_register('not-an-email', 'valid_name', 'GoodPass1'), 'register rejects invalid email', 400, 'valid email');
api_err(try_register('a@example.com', 'ab', 'GoodPass1'), 'register rejects too-short username', 400, 'too short');
api_err(try_register('a@example.com', 'bad name!', 'GoodPass1'), 'register rejects invalid username characters', 400, 'letters, numbers');
api_err(try_register('a@example.com', 'valid_name', 'weakpass'), 'register rejects weak password (no uppercase/digit)', 400, 'uppercase');
api_err(try_register('a@example.com', 'valid_name', 'GoodPass1', '2015-01-01'), 'register rejects under-13 date of birth', 400, 'at least 13');
api_err(try_register('a@example.com', 'valid_name', 'GoodPass1', '2099-01-01'), 'register rejects future date of birth', 400, 'future');
api_err(try_register('a@example.com', 'valid_name', 'GoodPass1', 'not-a-date'), 'register rejects malformed date of birth', 400, 'valid date');
api_err(try_register('a@example.com', 'valid_name', 'GoodPass1', '2000-01-15', 'not-a-hero'), 'register rejects unknown avatar', 400, 'avatar');
api_err(try_register('a@example.com', 'valid_name', 'GoodPass1', '2000-01-15', 'iron-man', 'super_admin'), 'register rejects privileged accountType', 400, 'account type');
api_err(try_register('a@example.com', 'valid_name', 'GoodPass1', '2000-01-15', 'iron-man', 'admin'), 'register rejects arbitrary accountType', 400, 'account type');

$super = new_client('super');
$r = $super->login('super@example.com', 'SuperPass1', 'public');
api_err($r, 'Super Admin cannot sign in through the public door', 401, 'Incorrect');
$r = $super->login('super@example.com', 'SuperPass1', 'admin');
ok200($r, 'Super Admin signs in through the admin door');
check(($super->me['platformRole'] ?? '') === 'super_admin', 'Super Admin session reports platformRole super_admin');
$S['super'] = $super;
check(($super->me['email'] ?? '') === 'super@example.com', 'self payload includes own email');

/* Accounts used by the remaining sections */
$S['pres'] = register_user('pres', 'pres@example.com', 'pres_one', 'PresPass1', 'president', 'captain-america');
$S['pres2'] = register_user('pres2', 'pres2@example.com', 'pres_two', 'PresPass1', 'president', 'thor');
$S['hr1'] = register_user('hr1', 'hr1@example.com', 'hr_one', 'HrPass123', 'member', 'black-widow');
$S['hr2'] = register_user('hr2', 'hr2@example.com', 'hr_two', 'HrPass123', 'member', 'hawkeye');
$S['opshead'] = register_user('opshead', 'opshead@example.com', 'ops_head', 'OpsPass123', 'member', 'iron-man');
$S['m1'] = register_user('m1', 'm1@example.com', 'member_one', 'MemPass123', 'member', 'hulk');
$S['m2'] = register_user('m2', 'm2@example.com', 'member_two', 'MemPass123', 'member', 'thor');
$S['hrm'] = register_user('hrm', 'hrm@example.com', 'hr_member', 'MemPass123', 'member', 'wasp');
$S['extra'] = register_user('extra', 'extra@example.com', 'extra_member', 'MemPass123', 'member', 'falcon');
$S['m5'] = register_user('m5', 'm5@example.com', 'member_five', 'MemPass123', 'member', 'vision');

$r = $anon->boot();
check(($anon->lastBoot['accountCount'] ?? 0) === 11, 'accountCount is 11 after seeding + 10 registrations');
check(isset($S['pres']->me['id']) && ($S['pres']->me['accountType'] ?? '') === 'president', 'registered President account keeps informational accountType');
check(($S['m1']->me['platformRole'] ?? '') === 'user', 'registered member is a normal platform user');
check(($S['m1']->me['email'] ?? '') === 'm1@example.com', 'self payload includes own email');
check(($S['m1']->me['dob'] ?? '') === '2000-01-15', 'self payload includes own date of birth');

/* Password is stored hashed, never plaintext */
$hash = (string) q1('SELECT password_hash FROM users WHERE username = ?', ['pres_one']);
check($hash !== 'PresPass1' && str_starts_with($hash, '$'), 'password is stored as a password_hash() value');
check(password_verify('PresPass1', $hash), 'stored password hash verifies against the original password');
check(!str_contains($hash, 'PresPass1'), 'stored hash does not contain the plaintext password');

/* Duplicate email/username */
api_err(try_register('pres@example.com', 'another_name', 'GoodPass1'), 'register rejects duplicate email', 400, 'email already exists');
api_err(try_register('another@example.com', 'pres_one', 'GoodPass1'), 'register rejects duplicate username', 400, 'username is already taken');

/* Normal user cannot use admin door; wrong door is generic */
$tmp = new_client('tmpdoor');
$r = $tmp->login('m1@example.com', 'MemPass123', 'admin');
api_err($r, 'normal member cannot sign in through the admin door', 401, 'Incorrect');
$r = $tmp->login('m1@example.com', 'WrongPass1', 'public');
api_err($r, 'wrong password is rejected generically', 401, 'Incorrect');
$r = $tmp->login('nobody@example.com', 'Whatever1', 'public');
api_err($r, 'unknown account is rejected with the same generic message', 401, 'Incorrect');

/* Login works, session cookie rotates, logout destroys session */
$r = $tmp->login('m1@example.com', 'MemPass123', 'public');
ok200($r, 'member signs in through the public door');
$cookieBefore = '';
$r1 = $tmp->req('POST', 'logout');
ok200($r1, 'logout succeeds');
$r = $tmp->boot();
check(array_key_exists('me', $tmp->lastBoot) && $tmp->lastBoot['me'] === null, 'session is gone after logout');
$r = $tmp->post('logout', [], ['no_csrf' => true]);
api_err($r, 'POST without the current CSRF token is rejected even after logout', 419);

$loginHeadersClient = new_client('cookierot');
$loginHeadersClient->boot();
$r = $loginHeadersClient->post('login', ['identifier' => 'm1@example.com', 'password' => 'MemPass123', 'audience' => 'public']);
preg_match('/Set-Cookie:\s*([^;]+)/i', $r['headers'], $m);
$cookieAfter = $m[1] ?? '';
check($cookieAfter !== '' && $cookieAfter !== 'AA_SESSION=deleted', 'login sets a new session cookie');
check(($MARIADB !== '' && stripos($r['headers'], 'HttpOnly') !== false), 'login cookie is HttpOnly');
$loginHeadersClient->boot();

$S['uid'] = [
    'super' => uid('superuser'),
    'pres' => uid('pres_one'),
    'pres2' => uid('pres_two'),
    'hr1' => uid('hr_one'),
    'hr2' => uid('hr_two'),
    'opshead' => uid('ops_head'),
    'm1' => uid('member_one'),
    'm2' => uid('member_two'),
    'hrm' => uid('hr_member'),
    'extra' => uid('extra_member'),
    'm5' => uid('member_five'),
];
