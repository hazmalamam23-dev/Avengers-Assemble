<?php
declare(strict_types=1);

/* Section 08 — profile, password change, reset flow, account deletion, rate limits and hardening. */

section('08. Account lifecycle, password reset, deletion, rate limits and hardening');

$pres = $S['pres'];
$super = $S['super'];
$extra = $S['extra'];
$hr1 = $S['hr1'];
$m5 = $S['m5'];
$m1 = $S['m1'];
$quitter = $S['quitter'];
$alphaId = $S['alpha'];
$uid = $S['uid'];

/* ---- Profile and avatar ---- */
$extra->boot();
$r = $extra->post('update_profile', ['username' => 'extra_member', 'bio' => 'Testing the profile update.', 'favoriteHero' => 'thor']);
ok200($r, 'member updates their profile');
check(($r['json']['user']['bio'] ?? '') === 'Testing the profile update.' && ($r['json']['user']['favoriteHero'] ?? '') === 'thor', 'profile update response reflects new values');
$extra->boot();
check(($extra->lastBoot['me']['bio'] ?? '') === 'Testing the profile update.' && ($extra->lastBoot['me']['favoriteHero'] ?? '') === 'thor', 'profile update is persisted in the session snapshot');
$r = $extra->post('update_profile', ['username' => 'ab', 'bio' => '', 'favoriteHero' => '']);
api_err($r, 'profile username length is validated', 400, 'too short');
$r = $extra->post('update_profile', ['username' => 'bad name!', 'bio' => '', 'favoriteHero' => '']);
api_err($r, 'profile username characters are validated', 400, 'letters, numbers');
$r = $extra->post('update_profile', ['username' => 'member_one', 'bio' => '', 'favoriteHero' => '']);
api_err($r, 'profile username must be unique', 400, 'already taken');
$r = $extra->post('update_profile', ['username' => 'extra_member', 'bio' => str_repeat('a', 201), 'favoriteHero' => '']);
api_err($r, 'profile bio length is validated', 400, 'too long');
$r = $extra->post('update_profile', ['username' => 'extra_member', 'bio' => '', 'favoriteHero' => 'not-a-hero']);
api_err($r, 'profile favorite hero must be from the list', 400, 'hero from the list');
$r = $extra->post('update_avatar', ['avatar' => 'not-a-hero']);
api_err($r, 'avatar must be from the available list', 400, 'avatars');
$r = $extra->post('update_avatar', ['avatar' => 'captain-marvel']);
ok200($r, 'member updates their avatar');
check(($r['json']['user']['avatar'] ?? '') === 'captain-marvel', 'avatar update response reflects the new avatar');
$extra->boot();
check(($extra->lastBoot['me']['avatar'] ?? '') === 'captain-marvel', 'avatar update is persisted');
check((int) q1('SELECT COUNT(*) FROM audit_log WHERE action = ? AND target_id = ?', ['user.profile_update', $uid['extra']]) >= 1, 'profile update is audited');
check((int) q1('SELECT COUNT(*) FROM audit_log WHERE action = ? AND target_id = ?', ['user.avatar_update', $uid['extra']]) >= 1, 'avatar update is audited');

/* ---- Change password ---- */
clear_rate_limits();
$extraOther = new_client('extra_other');
$r = $extraOther->login('extra@example.com', 'MemPass123', 'public');
ok200($r, 'a second session for extra is opened before changing the password');
$r = $extra->post('change_password', ['currentPassword' => 'WrongPass1', 'newPassword' => 'NewPass456']);
api_err($r, 'change_password verifies the current password', 400, 'current password is incorrect');
$r = $extra->post('change_password', ['currentPassword' => 'MemPass123', 'newPassword' => 'short']);
api_err($r, 'change_password enforces password length', 400, 'at least 8');
$r = $extra->post('change_password', ['currentPassword' => 'MemPass123', 'newPassword' => 'NoDigitsHere']);
api_err($r, 'change_password requires a number', 400, 'number');
$r = $extra->post('change_password', ['currentPassword' => 'MemPass123', 'newPassword' => 'alllowercase1']);
api_err($r, 'change_password requires mixed case', 400, 'uppercase and lowercase');
$r = $extra->post('change_password', ['currentPassword' => 'MemPass123', 'newPassword' => 'MemPass123']);
api_err($r, 'change_password refuses reusing the same password', 400, 'different password');
$r = $extra->post('change_password', ['currentPassword' => 'MemPass123', 'newPassword' => 'NewPass456']);
ok200($r, 'member changes their password with the correct current password');
$newHash = (string) q1('SELECT password_hash FROM users WHERE id = ?', [$uid['extra']]);
check(password_verify('NewPass456', $newHash) && !password_verify('MemPass123', $newHash), 'new password hash replaces the old one');
$extra->boot();
check($extra->lastBoot['me'] !== null, 'the session that changed the password stays valid');
$extraOther->boot();
check(array_key_exists('me', $extraOther->lastBoot) && $extraOther->lastBoot['me'] === null, 'other sessions of the same account are invalidated after a password change');
clear_rate_limits();
$probe = new_client('extra_probe');
$r = $probe->login('extra@example.com', 'MemPass123', 'public');
api_err($r, 'old password no longer works after the change', 401, 'Incorrect');
clear_rate_limits();
$r = $probe->login('extra@example.com', 'NewPass456', 'public');
ok200($r, 'new password works after the change');

/* ---- Forgot / reset password (dev mailer) ---- */
$resetClient = new_client('reset');
$resetClient->boot();
clear_rate_limits();
$r = $resetClient->post('forgot_password', ['email' => 'not-an-email']);
api_err($r, 'forgot_password validates the email format', 400, 'valid email');
$r = $resetClient->post('forgot_password', ['email' => 'ghost@example.com']);
ok200($r, 'forgot_password for an unknown email returns the generic response');
$unknownForgotJson = $r['json'];
check(str_contains((string) ($r['json']['message'] ?? ''), 'If an account exists') && !isset($r['json']['dev_reset_link']), 'unknown email leaks neither existence nor a reset link');
/* forgot_password rate limit: 5 per hour per IP */
clear_rate_limits();
$statuses = [];
for ($i = 0; $i < 5; $i++) {
    $rr = $resetClient->post('forgot_password', ['email' => 'ghost@example.com']);
    $statuses[] = $rr['status'];
}
check($statuses === [200, 200, 200, 200, 200], 'first five forgot_password requests within the window are accepted', $statuses);
$r = $resetClient->post('forgot_password', ['email' => 'ghost@example.com']);
api_err($r, 'sixth forgot_password request is rate limited', 429, 'Too many attempts');
clear_rate_limits();

/* Suspended account responses must be indistinguishable from unknown emails. */
$S['reset_susp'] = register_user('reset_susp', 'reset_susp@example.com', 'reset_susp_user', 'SuspPass123');
$suspId = (int) ($S['reset_susp']->me['id'] ?? 0);
$r = $super->post('set_user_status', ['userId' => $suspId, 'status' => 'suspended']);
ok200($r, 'Super Admin suspends the throwaway reset-enumeration account');
clear_rate_limits();
$resetClient->boot();
$r = $resetClient->post('forgot_password', ['email' => 'reset_susp@example.com']);
ok200($r, 'forgot_password for a suspended account returns the generic response');
$suspForgotJson = $r['json'];
check(($suspForgotJson['message'] ?? null) === ($unknownForgotJson['message'] ?? null) && ($suspForgotJson['mail'] ?? null) === ($unknownForgotJson['mail'] ?? null) && array_keys($suspForgotJson) === array_keys($unknownForgotJson), 'suspended account response is shape-identical to an unknown email');
check(!isset($suspForgotJson['dev_reset_link']) && !isset($suspForgotJson['dev_expires_at']), 'suspended account gets no development reset link');
clear_rate_limits();

$mailBefore = glob($ROOT . '/backend/storage/mail/*.eml') ?: [];
$r = $resetClient->post('forgot_password', ['email' => 'm2@example.com']);
ok200($r, 'forgot_password for a real account returns success');
check(($r['json']['mail']['sent'] ?? null) === false && ($r['json']['mail']['transport'] ?? '') === 'dev', 'dev mailer explicitly reports sent=false (no email was sent)');
check(str_contains((string) ($r['json']['message'] ?? ''), 'No email was sent'), 'response explicitly says no email was sent');
check(isset($r['json']['dev_reset_link']) && str_contains((string) $r['json']['dev_reset_link'], 'forgot-password.html?token='), 'dev_show_reset_link exposes the link only because the test server enables it');
$knownForgotJson = $r['json'];
check(($knownForgotJson['message'] ?? null) === ($unknownForgotJson['message'] ?? null) && ($knownForgotJson['mail'] ?? null) === ($unknownForgotJson['mail'] ?? null), 'known and unknown email responses carry the same message and mailer metadata');
check(array_keys($knownForgotJson) === array_merge(array_keys($unknownForgotJson), ['dev_reset_link', 'dev_expires_at']), 'known email only adds the development-only reset link fields');
$resetLink = (string) ($r['json']['dev_reset_link'] ?? '');
parse_str((string) parse_url($resetLink, PHP_URL_QUERY), $q);
$token = (string) ($q['token'] ?? '');
check(strlen($token) === 64, 'reset token is a 64-hex random value');
$tokenHash = hash('sha256', $token);
check((int) q1('SELECT COUNT(*) FROM password_resets WHERE token_hash = ? AND used_at IS NULL', [$tokenHash]) === 1, 'only the SHA-256 hash of the token is stored');
check((int) q1('SELECT COUNT(*) FROM password_resets WHERE token_hash = ?', [$token]) === 0, 'plaintext reset token is never stored in the database');
$exp = (string) q1('SELECT expires_at FROM password_resets WHERE token_hash = ? ORDER BY id DESC LIMIT 1', [$tokenHash]);
$diff = strtotime($exp . ' UTC') - time();
check($diff > 3500 && $diff <= 3600, 'reset token expires in one hour', $diff);
$mailAfter = glob($ROOT . '/backend/storage/mail/*.eml') ?: [];
$newMails = array_values(array_diff($mailAfter, $mailBefore));
check(count($newMails) >= 1, 'dev mailer wrote the message to backend/storage/mail/');
if (count($newMails) >= 1) {
    $content = (string) file_get_contents($newMails[0]);
    check(str_contains($content, $token) && str_contains($content, 'm2@example.com'), 'dev mailbox file contains the reset link for the right recipient');
}
check((int) q1('SELECT COUNT(*) FROM audit_log WHERE action = ?', ['auth.password_reset_request']) >= 1, 'password reset request is audited');

/* Production mode must never expose the development reset link. */
$testingConfig = (string) file_get_contents($tempConfigFile);
$prodConfig = str_replace("'env' => 'testing'", "'env' => 'production'", $testingConfig);
check($testingConfig !== $prodConfig, 'test harness can switch the temporary config to production mode for the reset-link gate');
file_put_contents($tempConfigFile, $prodConfig);
clear_rate_limits();
$rProd = null;
try {
    $resetClient->boot();
    $rProd = $resetClient->post('forgot_password', ['email' => 'extra@example.com']);
} finally {
    file_put_contents($tempConfigFile, $testingConfig);
}
ok200($rProd ?? [], 'forgot_password works in production mode');
check(($rProd['json']['message'] ?? null) === ($unknownForgotJson['message'] ?? null) && str_contains((string) ($rProd['json']['message'] ?? ''), 'If an account exists'), 'production forgot_password response is generic');
check(!isset($rProd['json']['dev_reset_link']) && !isset($rProd['json']['dev_expires_at']), 'production mode never returns a development reset link even when dev_show_reset_link is true');
clear_rate_limits();

$r = $resetClient->post('reset_password', ['token' => 'short', 'password' => 'ResetPass789']);
api_err($r, 'reset_password rejects a too-short token', 400, 'too short');
$r = $resetClient->post('reset_password', ['token' => str_repeat('0', 64), 'password' => 'ResetPass789']);
api_err($r, 'reset_password rejects an unknown token', 400, 'invalid or has expired');
$r = $resetClient->post('reset_password', ['token' => $token, 'password' => 'weak']);
api_err($r, 'reset_password enforces the password policy before consuming the token', 400, 'at least 8');
check((int) q1('SELECT COUNT(*) FROM password_resets WHERE token_hash = ? AND used_at IS NULL', [$tokenHash]) === 1, 'failed weak-password attempt does not consume the token');
$r = $resetClient->post('reset_password', ['token' => $token, 'password' => 'ResetPass789']);
ok200($r, 'reset_password succeeds with a valid token and strong password');
check(str_contains((string) ($r['json']['message'] ?? ''), 'Password reset'), 'reset_password returns a confirmation message');
check((int) q1('SELECT COUNT(*) FROM password_resets WHERE token_hash = ? AND used_at IS NOT NULL', [$tokenHash]) === 1, 'reset token is marked used');
$r = $resetClient->post('reset_password', ['token' => $token, 'password' => 'AnotherPass123']);
api_err($r, 'a used reset token cannot be reused', 400, 'invalid or has expired');
$oldM2 = $S['m2'];
$oldM2->boot();
check(array_key_exists('me', $oldM2->lastBoot) && $oldM2->lastBoot['me'] === null, 'password reset invalidates existing sessions');
clear_rate_limits();
$m2probe = new_client('m2probe');
$r = $m2probe->login('member_two@example.com', 'MemPass123', 'public');
api_err($r, 'old password fails after reset', 401, 'Incorrect');
clear_rate_limits();
$r = $m2probe->login('m2@example.com', 'ResetPass789', 'public');
ok200($r, 'new password works after reset');
$S['m2'] = $m2probe;
check((int) q1('SELECT COUNT(*) FROM audit_log WHERE action = ?', ['auth.password_reset']) === 1, 'completed password reset is audited');

/* expired token */
clear_rate_limits();
$r = $resetClient->post('forgot_password', ['email' => 'm2@example.com']);
$resetLink2 = (string) ($r['json']['dev_reset_link'] ?? '');
parse_str((string) parse_url($resetLink2, PHP_URL_QUERY), $q2);
$token2 = (string) ($q2['token'] ?? '');
$hash2 = hash('sha256', $token2);
$pdo->prepare('UPDATE password_resets SET expires_at = ? WHERE token_hash = ?')->execute([gmdate('Y-m-d H:i:s', time() - 60), $hash2]);
$r = $resetClient->post('reset_password', ['token' => $token2, 'password' => 'ResetPass790']);
api_err($r, 'an expired reset token is rejected', 400, 'invalid or has expired');
$oldest = $pdo->prepare('SELECT used_at FROM password_resets WHERE token_hash = ?');
$oldest->execute([$hash2]);
check($oldest->fetchColumn() === null, 'expired token stays unused (and unusable)');

/* ---- Delete account ---- */
$r = $pres->post('delete_account');
api_err($r, 'a President cannot delete their account before transferring the presidency', 400, 'Transfer the presidency');

$qid = $uid['quitter'];
check((int) q1('SELECT COUNT(*) FROM community_requests WHERE user_id = ? AND status = \'pending\'', [$qid]) === 1, 'quitter has a pending community request before deletion');
$anon3 = new_client('anon3');
$anon3->boot();
$countBefore = (int) $anon3->lastBoot['accountCount'];
$r = $quitter->post('delete_account');
ok200($r, 'member deletes their own account');
$qrow = qrow('SELECT * FROM users WHERE id = ?', [$qid]);
check($qrow !== null && $qrow['status'] === 'deleted', 'deleted account is kept with status deleted');
check($qrow['email'] === 'deleted+' . $qid . '@invalid.local' && $qrow['username'] === 'deleted_' . $qid, 'deleted account email and username are anonymised');
check($qrow['bio'] === '' && $qrow['favorite_hero'] === '', 'deleted account profile fields are cleared');
check(!password_verify('MemPass123', $qrow['password_hash']) && !password_verify('ResetPass789', $qrow['password_hash']), 'deleted account password is replaced with an unguessable hash');
check((int) q1('SELECT COUNT(*) FROM community_requests WHERE user_id = ? AND status = \'pending\'', [$qid]) === 0, 'pending community requests are cancelled on deletion');
check((int) q1('SELECT COUNT(*) FROM community_requests WHERE user_id = ? AND status = \'cancelled\'', [$qid]) >= 1, 'cancelled request row is kept for the record');
$quitter->boot();
check(array_key_exists('me', $quitter->lastBoot) && $quitter->lastBoot['me'] === null, 'delete_account destroys the session');
$r = $quitter->post('update_profile', ['username' => 'ghost_user', 'bio' => '', 'favoriteHero' => '']);
api_err($r, 'deleted account session cannot perform actions', 401, 'not logged in');
clear_rate_limits();
$ghost = new_client('ghost');
$r = $ghost->login('quitter@example.com', 'MemPass123', 'public');
api_err($r, 'deleted account old email/password cannot log in', 401, 'Incorrect');
$anon3->boot();
check((int) $anon3->lastBoot['accountCount'] === $countBefore - 1, 'accountCount decreases after account deletion');
$deletedInSnapshot = false;
foreach ($anon3->lastBoot['data']['users'] ?? [] as $su) {
    if ((string) ($su['id'] ?? '') === (string) $qid) {
        $deletedInSnapshot = true;
    }
}
check(!$deletedInSnapshot, 'deleted account is absent from the snapshot user list');
check((int) q1('SELECT COUNT(*) FROM audit_log WHERE action = ? AND target_id = ?', ['user.delete', $qid]) === 1, 'account deletion is audited');
$r = $super->post('set_user_status', ['userId' => $qid, 'status' => 'active']);
api_err($r, 'deleted accounts cannot be reactivated via set_user_status', 404, 'not found');
$r = $super->post('set_super_admin', ['userId' => $qid, 'grant' => true]);
api_err($r, 'deleted accounts cannot be granted Super Admin', 404, 'not found');

/* Regression: deleting an account releases any event seat it holds. */
$reggone = register_user('reggone', 'reggone@example.com', 'reggone_user', 'MemPass123');
$reggoneId = (int) $reggone->me['id'];
$r = $reggone->post('request_community', ['communityId' => $alphaId]);
ok200($r, 'seat-release member requests Alpha membership');
$reggoneReq = (int) ($r['json']['request']['id'] ?? 0);
$r = $pres->post('review_community_request', ['id' => $reggoneReq, 'approve' => true, 'reason' => '']);
ok200($r, 'President approves the seat-release member into Alpha');
$seatStart = gmdate('Y-m-d\TH:i', time() + 3 * 86400);
$seatEnd = gmdate('Y-m-d\TH:i', time() + 3 * 86400 + 3600);
$r = $pres->post('create_event', ['communityId' => $alphaId, 'title' => 'Seat Release Event', 'description' => '', 'location' => '', 'startsAt' => $seatStart, 'endsAt' => $seatEnd, 'capacity' => 1, 'committeeIds' => []]);
ok200($r, 'President creates a capacity-1 event for the seat-release regression');
$evSeat = (int) ($r['json']['eventId'] ?? 0);
$r = $reggone->post('register_event', ['eventId' => $evSeat]);
ok200($r, 'seat-release member takes the only event seat');
$r = $m1->post('register_event', ['eventId' => $evSeat]);
api_err($r, 'full capacity-1 event rejects another member while the seat is held', 400, 'full');
$r = $reggone->post('delete_account');
ok200($r, 'seat-release member deletes their own account');
check(q1('SELECT status FROM event_registrations WHERE event_id = ? AND user_id = ?', [$evSeat, $reggoneId]) === 'cancelled', 'deleting an account cancels its active event registrations');
$r = $m1->post('register_event', ['eventId' => $evSeat]);
ok200($r, 'freed event seat can be taken by another member after account deletion');
$r = $pres->post('delete_event', ['id' => $evSeat]);
ok200($r, 'President deletes the seat-release regression event');

/* ---- Rate limiting ---- */
clear_rate_limits();
$rlLogin = new_client('rl_login');
$rlLogin->boot();
$loginStatuses = [];
for ($i = 0; $i < 10; $i++) {
    $rr = $rlLogin->post('login', ['identifier' => 'ratelimit@example.com', 'password' => 'Whatever1', 'audience' => 'public']);
    $loginStatuses[] = $rr['status'];
}
check($loginStatuses === array_fill(0, 10, 401), 'first ten failed logins for one identifier return 401', $loginStatuses);
$r = $rlLogin->post('login', ['identifier' => 'ratelimit@example.com', 'password' => 'Whatever1', 'audience' => 'public']);
api_err($r, 'eleventh failed login for the same identifier is rate limited', 429, 'Too many attempts');
$r = $rlLogin->post('login', ['identifier' => 'other@example.com', 'password' => 'Whatever1', 'audience' => 'public']);
api_err($r, 'a different identifier has its own login bucket', 401, 'Incorrect');
check((int) q1('SELECT COUNT(*) FROM rate_limits WHERE bucket LIKE ? OR bucket LIKE ?', ['%ratelimit%', '%@%']) === 0, 'rate-limit buckets are opaque hashes (no raw identifier/email stored)');
check((int) q1('SELECT COUNT(*) FROM rate_limits WHERE CHAR_LENGTH(bucket) <> 64') === 0, 'every rate-limit bucket is a 64-hex hash');
clear_rate_limits();

$rlReg = new_client('rl_reg');
$rlReg->boot();
$regStatuses = [];
for ($i = 0; $i < 8; $i++) {
    $rr = $rlReg->post('register', ['email' => 'bad', 'username' => 'valid_name', 'password' => 'GoodPass1', 'dob' => '2000-01-15', 'avatar' => 'iron-man', 'accountType' => 'member']);
    $regStatuses[] = $rr['status'];
}
check($regStatuses === array_fill(0, 8, 400), 'first eight registration attempts from one IP reach validation (400)', $regStatuses);
$r = $rlReg->post('register', ['email' => 'bad', 'username' => 'valid_name', 'password' => 'GoodPass1', 'dob' => '2000-01-15', 'avatar' => 'iron-man', 'accountType' => 'member']);
api_err($r, 'ninth registration attempt from one IP is rate limited', 429, 'Too many attempts');
clear_rate_limits();

/* ---- Injection, malformed bodies, CSRF rotation, method guards ---- */
clear_rate_limits();
$inj = new_client('inject');
$inj->boot();
$r = $inj->post('login', ['identifier' => "' OR '1'='1", 'password' => "' OR '1'='1", 'audience' => 'public']);
api_err($r, 'SQL-injection style login identifier is rejected generically', 401, 'Incorrect');
$inj->boot();
check(array_key_exists('me', $inj->lastBoot) && $inj->lastBoot['me'] === null, 'injection attempt never establishes a session');
$r = $extra->post('update_profile', ['username' => "x' OR 1=1 --", 'bio' => '', 'favoriteHero' => '']);
api_err($r, 'SQL-injection style username is rejected by validation', 400, 'letters, numbers');
$r = $super->get('platform_inspect', ['communityId' => $alphaId . " OR 1=1"]);
api_err($r, 'non-numeric community id in platform_inspect is rejected', 400, 'number');
check((int) q1('SELECT COUNT(*) FROM users WHERE username = ?', ['deleted_' . $qid]) === 1, 'parameters are bound, not interpolated (username with quote did not alter data)');

function aa_raw_post(Http $c, string $action, string $raw): array
{
    $url = $c->base . '/api.php?action=' . rawurlencode($action);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $c->jar,
        CURLOPT_COOKIEFILE => $c->jar,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $raw,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-CSRF-Token: ' . $c->csrf],
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) {
        curl_close($ch);
        return ['status' => 0, 'json' => null, 'headers' => '', 'raw' => ''];
    }
    $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $body = substr($resp, $hsize);
    $json = json_decode($body, true);
    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'headers' => substr($resp, 0, $hsize), 'raw' => $body];
}
$mal = new_client('malformed');
$mal->boot();
$r = aa_raw_post($mal, 'login', '{not valid json');
api_err($r, 'malformed JSON body is rejected cleanly', 400, 'Invalid request body');
check(!str_contains($r['raw'], 'Stack trace') && !str_contains($r['raw'], 'SQLSTATE'), 'error responses never leak stack traces or SQL errors');

/* CSRF token rotation on login */
clear_rate_limits();
$rot = new_client('rotate');
$rot->boot();
$csrf1 = $rot->csrf;
$r = $rot->post('login', ['identifier' => 'm5@example.com', 'password' => 'MemPass123', 'audience' => 'public']);
ok200($r, 'login succeeds for the CSRF rotation check');
check(stripos($r['headers'], 'samesite=lax') !== false && stripos($r['headers'], 'httponly') !== false, 'login sets an HttpOnly SameSite=Lax session cookie');
$rot->boot();
$csrf2 = $rot->csrf;
check($csrf1 !== '' && $csrf2 !== '' && $csrf1 !== $csrf2, 'CSRF token is rotated on login');
$r = $rot->post('update_profile', ['username' => 'member_five', 'bio' => '', 'favoriteHero' => ''], ['csrf' => $csrf1]);
api_err($r, 'the pre-login CSRF token no longer works after login', 419);
$r = $rot->post('update_profile', ['username' => 'member_five', 'bio' => '', 'favoriteHero' => ''], ['csrf' => $csrf2]);
ok200($r, 'the rotated CSRF token works for authenticated writes');
$r = $rot->post('logout');
ok200($r, 'logout succeeds with the rotated token');

/* Method guards */
$r = $resetClient->post('bootstrap');
api_err($r, 'POST on the read-only bootstrap route is rejected', 405, 'Method');
$r = $super->post('platform_inspect', ['communityId' => $alphaId]);
api_err($r, 'POST on platform_inspect is rejected', 405, 'Method');
$r = $resetClient->post('no_such_action');
api_err($r, 'unknown action via POST returns 404', 404, 'Unknown API action');
$r = $resetClient->boot();
check($resetClient->lastBoot['today'] === gmdate('Y-m-d') && $resetClient->lastBoot['timezone'] === 'UTC', 'bootstrap still reports server-side today/timezone');
$dbTables = (int) q1('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()');
check($dbTables === 26, 'schema + migration 003 yields 26 tables', $dbTables);

/* ---- Seeder refuses to read a password from a non-interactive pipe ---- */
$seedHashBefore = (string) q1('SELECT password_hash FROM users WHERE email = ?', ['super@example.com']);
$seedEnv = $serverEnv ?? getenv();
if (!is_array($seedEnv)) {
    $seedEnv = [];
}
unset($seedEnv['AA_SEED_PASSWORD']);
[$scode, $sout, $serr] = run_process([$PHP, $ROOT . '/backend/seed_super_admin.php', '--email=super@example.com', '--username=superuser', '--set-password'], $ROOT, $seedEnv);
check($scode !== 0 && str_contains($serr, 'interactive terminal'), 'seeder --set-password without a password refuses non-interactive input', ['code' => $scode, 'out' => $sout, 'err' => $serr]);
$seedHashAfter = (string) q1('SELECT password_hash FROM users WHERE email = ?', ['super@example.com']);
check($seedHashAfter === $seedHashBefore, 'refused seeder run leaves the existing password unchanged');
