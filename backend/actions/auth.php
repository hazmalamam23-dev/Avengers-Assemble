<?php
declare(strict_types=1);

const AA_AVATARS = [
    'ant-man', 'black-panther', 'black-widow', 'captain-america', 'captain-marvel',
    'deadpool', 'doctor-strange', 'drax', 'falcon', 'gamora', 'groot', 'hawkeye',
    'hulk', 'iron-man', 'nebula', 'nick-fury', 'rocket', 'spider-man', 'star-lord',
    'thor', 'vision', 'war-machine', 'wasp', 'yondu',
];

function aa_action_bootstrap(): never
{
    aa_get();
    $me = aa_user();
    $payload = aa_bootstrap_data($me);
    aa_cleanup_rate_limits();
    aa_json([
        'ok' => true,
        'me' => $payload['me'],
        'accountCount' => $payload['accountCount'],
        'csrf' => aa_csrf_token(),
        'today' => aa_today(),
        'timezone' => aa_config()['app']['timezone'] ?? 'UTC',
        'now' => (new DateTimeImmutable('now', aa_tz()))->format('Y-m-d\TH:i'),
        'data' => $payload['data'],
    ]);
}

function aa_action_register(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    aa_rate_limit('register:' . aa_client_ip(), 8, 3600);
    $in = aa_input();

    $email = strtolower(aa_str($in, 'email', 1, 190));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        aa_fail('Enter a valid email address.', 'email');
    }
    $username = aa_str($in, 'username', 3, 20);
    if (!preg_match('/^[A-Za-z0-9_]+$/', $username)) {
        aa_fail('Use only letters, numbers and underscores.', 'username');
    }
    $password = aa_raw_str($in, 'password');
    if ($p = aa_password_problem($password)) {
        aa_fail($p, 'password');
    }
    $dob = aa_str($in, 'dob', 1, 10);
    if (!aa_is_date($dob)) {
        aa_fail('Enter a valid date.', 'dob');
    }
    $birth = new DateTimeImmutable($dob, new DateTimeZone('UTC'));
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    if ($birth > $now) {
        aa_fail('Date of birth cannot be in the future.', 'dob');
    }
    $age = $birth->diff($now)->y;
    if ($age < 13) {
        aa_fail('You must be at least 13 years old to join.', 'dob');
    }
    if ($age > 120) {
        aa_fail('Enter a valid date of birth.', 'dob');
    }
    $avatar = aa_str($in, 'avatar', 1, 40);
    if (!in_array($avatar, AA_AVATARS, true)) {
        aa_fail('Choose one of the available avatars.', 'avatar');
    }
    $accountType = aa_raw_str($in, 'accountType', 'member');
    if (!in_array($accountType, ['member', 'president'], true)) {
        aa_fail('Choose an account type.', 'accountType');
    }

    if (aa_scalar('SELECT COUNT(*) FROM users WHERE email = ?', [$email])) {
        aa_fail('An account with this email already exists.', 'email');
    }
    if (aa_scalar('SELECT COUNT(*) FROM users WHERE username = ?', [$username])) {
        aa_fail('That username is already taken.', 'username');
    }

    $userId = aa_tx(function () use ($email, $username, $password, $dob, $avatar, $accountType) {
        aa_exec(
            'INSERT INTO users (email, username, password_hash, dob, avatar, favorite_hero, bio, platform_role, status, account_type, session_version, created_at)
             VALUES (?, ?, ?, ?, ?, \'\', \'\', \'user\', \'active\', ?, 0, ?)',
            [$email, $username, password_hash($password, PASSWORD_DEFAULT), $dob, $avatar, $accountType, aa_now()]
        );
        $id = (int) aa_db()->lastInsertId();
        aa_audit('user.register', ['actorId' => $id, 'targetId' => $id, 'entity' => 'user:' . $id], ['id' => $id, 'status' => 'active']);
        return $id;
    });

    $user = aa_one('SELECT * FROM users WHERE id = ?', [$userId]);
    aa_login_session($userId, (int) $user['session_version']);
    aa_ok(['user' => aa_self_user($user)]);
}

function aa_action_login(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $in = aa_input();
    $identifier = strtolower(aa_str($in, 'identifier', 1, 190));
    $password = aa_raw_str($in, 'password');
    $audience = (($in['audience'] ?? 'public') === 'admin') ? 'admin' : 'public';
    aa_rate_limit('login:' . aa_client_ip() . ':' . $identifier, 10, 900);

    $user = aa_one('SELECT * FROM users WHERE LOWER(email) = ? OR LOWER(username) = ? LIMIT 1', [$identifier, $identifier]);
    $bad = static function (): never {
        aa_fail('Incorrect email/username or password.', null, 401);
    };
    if (!$user || !password_verify($password, $user['password_hash'])) {
        $bad();
    }
    $isAdmin = ($user['platform_role'] ?? 'user') === 'super_admin';
    if (($audience === 'admin') !== $isAdmin) {
        aa_audit('auth.login_wrong_door', ['actorId' => (int) $user['id'], 'detail' => $audience . ' login refused'], $user);
        $bad();
    }
    if ($user['status'] === 'suspended') {
        aa_audit('auth.login_blocked', ['actorId' => (int) $user['id'], 'detail' => 'suspended account'], $user);
        aa_fail('This account has been suspended. Contact a platform administrator.', null, 403);
    }
    if ($user['status'] !== 'active') {
        $bad();
    }
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        aa_exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
    }
    aa_login_session((int) $user['id'], (int) $user['session_version']);
    aa_audit('auth.login', ['actorId' => (int) $user['id']], $user);
    aa_ok(['user' => aa_self_user($user)]);
}

function aa_action_logout(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_user();
    if ($u) {
        aa_audit('auth.logout', ['actorId' => (int) $u['id']], $u);
    }
    aa_destroy_session();
    aa_ok();
}

function aa_action_update_profile(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $username = aa_str($in, 'username', 3, 20);
    if (!preg_match('/^[A-Za-z0-9_]+$/', $username)) {
        aa_fail('Use only letters, numbers and underscores.', 'username');
    }
    $bio = aa_str($in, 'bio', 0, 200);
    $favorite = aa_raw_str($in, 'favoriteHero');
    if ($favorite !== '' && !in_array($favorite, AA_AVATARS, true)) {
        aa_fail('Choose a hero from the list.', 'favoriteHero');
    }
    aa_tx(function () use ($u, $username, $bio, $favorite) {
        if (aa_scalar('SELECT COUNT(*) FROM users WHERE username = ? AND id <> ?', [$username, (int) $u['id']])) {
            aa_fail('That username is already taken.', 'username');
        }
        aa_exec('UPDATE users SET username = ?, bio = ?, favorite_hero = ? WHERE id = ?', [$username, $bio, $favorite, (int) $u['id']]);
        aa_audit('user.profile_update', ['actorId' => (int) $u['id'], 'targetId' => (int) $u['id'], 'entity' => 'user:' . $u['id']]);
    });
    $fresh = aa_one('SELECT * FROM users WHERE id = ?', [(int) $u['id']]);
    aa_ok(['user' => aa_self_user($fresh)]);
}

function aa_action_update_avatar(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $avatar = aa_str($in, 'avatar', 1, 40);
    if (!in_array($avatar, AA_AVATARS, true)) {
        aa_fail('Choose one of the available avatars.', 'avatar');
    }
    aa_tx(function () use ($u, $avatar) {
        aa_exec('UPDATE users SET avatar = ? WHERE id = ?', [$avatar, (int) $u['id']]);
        aa_audit('user.avatar_update', ['actorId' => (int) $u['id'], 'targetId' => (int) $u['id'], 'entity' => 'user:' . $u['id'], 'detail' => $avatar]);
    });
    $fresh = aa_one('SELECT * FROM users WHERE id = ?', [(int) $u['id']]);
    aa_ok(['user' => aa_self_user($fresh)]);
}

function aa_action_change_password(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $in = aa_input();
    $current = aa_raw_str($in, 'currentPassword');
    $new = aa_raw_str($in, 'newPassword');
    if (!password_verify($current, $u['password_hash'])) {
        aa_fail('Your current password is incorrect.', 'currentPassword');
    }
    if ($p = aa_password_problem($new)) {
        aa_fail($p, 'newPassword');
    }
    if (password_verify($new, $u['password_hash'])) {
        aa_fail('Choose a different password.', 'newPassword');
    }
    aa_tx(function () use ($u, $new) {
        aa_exec(
            'UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?',
            [password_hash($new, PASSWORD_DEFAULT), (int) $u['id']]
        );
        aa_exec('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [aa_now(), (int) $u['id']]);
        // Pass the acting user explicitly: resolving aa_user() inside this
        // transaction would see the incremented session_version and log us out.
        aa_audit('user.password_change', ['actorId' => (int) $u['id'], 'targetId' => (int) $u['id']], $u);
    });
    $fresh = aa_one('SELECT * FROM users WHERE id = ?', [(int) $u['id']]);
    $_SESSION['sv'] = (int) $fresh['session_version'];
    aa_ok();
}

/** True only when the reset-link echo is enabled outside production. */
function aa_dev_reset_link_enabled(): bool
{
    $cfg = aa_config();
    $env = strtolower((string) ($cfg['app']['env'] ?? 'production'));
    return !empty($cfg['security']['dev_show_reset_link']) && $env !== 'production';
}

function aa_action_forgot_password(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    aa_rate_limit('forgot:' . aa_client_ip(), 5, 3600);
    $in = aa_input();
    $email = strtolower(aa_str($in, 'email', 1, 190));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        aa_fail('Enter a valid email address.', 'email');
    }
    // The response must never reveal whether an account exists. The shape and
    // wording are identical for unknown, suspended and active addresses; only
    // the development-only reset-link echo (off in production) is added for an
    // active account when explicitly enabled outside production.
    $transport = (string) (aa_config()['mail']['transport'] ?? 'dev');
    $isDevMailer = $transport === 'dev';
    $response = ['ok' => true, 'message' => 'If an account exists for that email, a reset link has been prepared.'];
    if ($isDevMailer) {
        $response['message'] .= ' Development mailer: No email was sent.';
        $response['mail'] = ['sent' => false, 'transport' => 'dev'];
    }
    $user = aa_one('SELECT * FROM users WHERE email = ? AND status = \'active\'', [$email]);
    if (!$user) {
        aa_json($response);
    }
    [$token, $expires] = aa_create_password_reset((int) $user['id'], aa_client_ip());
    $base = trim((string) (aa_config()['security']['base_url'] ?? ''));
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    $link = rtrim($base, '/') . '/forgot-password.html?token=' . urlencode($token);
    $body = "Hello {$user['username']},\n\n"
        . "A password reset was requested for your Avengers Assemble account.\n"
        . "Open this single-use link within one hour:\n\n{$link}\n\n"
        . "If you did not request this, ignore this message; your password is unchanged.\n";
    $mail = aa_mail($email, 'Reset your Avengers Assemble password', $body);
    if (!$isDevMailer && empty($mail['sent'])) {
        // Keep delivery failures out of the HTTP response (non-enumerating),
        // but make them visible to the server operator.
        $logDir = dirname(__DIR__) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0770, true);
        }
        @file_put_contents(
            $logDir . '/mail.log',
            sprintf("[%s] reset mail to %s failed: %s\n", gmdate('c'), $email, (string) ($mail['error'] ?? 'unknown error')),
            FILE_APPEND | LOCK_EX
        );
    }
    aa_audit('auth.password_reset_request', ['actorId' => (int) $user['id'], 'targetId' => (int) $user['id']]);
    if (aa_dev_reset_link_enabled()) {
        $response['dev_reset_link'] = $link;
        $response['dev_expires_at'] = $expires;
    }
    aa_json($response);
}

function aa_action_reset_password(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    aa_rate_limit('reset:' . aa_client_ip(), 10, 3600);
    $in = aa_input();
    $token = aa_str($in, 'token', 20, 200);
    $password = aa_raw_str($in, 'password');
    if ($p = aa_password_problem($password)) {
        aa_fail($p, 'password');
    }
    $hash = hash('sha256', $token);
    // Lock the token row and consume it conditionally inside the transaction
    // so two concurrent requests cannot both reset the password.
    $reset = aa_tx(function () use ($hash, $password) {
        $row = aa_one(
            'SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1 FOR UPDATE',
            [$hash, aa_now()]
        );
        if (!$row) {
            return false;
        }
        $consumed = aa_exec('UPDATE password_resets SET used_at = ? WHERE id = ? AND used_at IS NULL', [aa_now(), (int) $row['id']]);
        if ($consumed !== 1) {
            return false;
        }
        aa_exec('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [aa_now(), (int) $row['user_id']]);
        aa_exec(
            'UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?',
            [password_hash($password, PASSWORD_DEFAULT), (int) $row['user_id']]
        );
        aa_audit('auth.password_reset', ['actorId' => (int) $row['user_id'], 'targetId' => (int) $row['user_id']], ['id' => (int) $row['user_id']]);
        return true;
    });
    if (!$reset) {
        aa_fail('This reset link is invalid or has expired.', null, 400);
    }
    aa_ok(['message' => 'Password reset. Sign in with your new password.']);
}

function aa_action_delete_account(): never
{
    aa_post();
    aa_check_origin();
    aa_require_csrf();
    $u = aa_require_login();
    $uid = (int) $u['id'];

    $pres = aa_one(
        'SELECT m.community_id, c.name FROM memberships m JOIN communities c ON c.id = m.community_id
         WHERE m.user_id = ? AND m.role = \'president\' AND m.status = \'active\' LIMIT 1',
        [$uid]
    );
    if ($pres) {
        aa_fail('You are the President of "' . $pres['name'] . '". Transfer the presidency before deleting your account.');
    }
    if (($u['platform_role'] ?? 'user') === 'super_admin') {
        $others = (int) aa_scalar('SELECT COUNT(*) FROM users WHERE platform_role = \'super_admin\' AND status = \'active\' AND id <> ?', [$uid]);
        if ($others < 1) {
            aa_fail('You are the only Super Admin. Grant Super Admin to another account before deleting yours.');
        }
    }

    aa_tx(function () use ($uid, $u) {
        aa_exec('UPDATE memberships SET status = \'left\' WHERE user_id = ? AND status = \'active\'', [$uid]);
        aa_exec('UPDATE committee_members SET status = \'left\' WHERE user_id = ? AND status = \'active\'', [$uid]);
        aa_exec('UPDATE join_requests SET status = \'cancelled\' WHERE user_id = ? AND status IN (\'pending_head\',\'pending_final\')', [$uid]);
        aa_exec('UPDATE community_requests SET status = \'cancelled\', decided_at = ? WHERE user_id = ? AND status = \'pending\'', [aa_now(), $uid]);
        aa_exec('UPDATE community_applications SET status = \'cancelled\', decided_at = ? WHERE applicant_id = ? AND status = \'pending\'', [aa_now(), $uid]);
        // Release any event seat the account is holding so capacity is not
        // permanently consumed by a deleted account.
        aa_exec('UPDATE event_registrations SET status = \'cancelled\' WHERE user_id = ? AND status <> \'cancelled\'', [$uid]);
        aa_exec('UPDATE nominations SET status = \'declined\', decided_at = ?, decision_reason = \'Nominee account deleted\' WHERE nominee_id = ? AND status = \'pending\'', [aa_now(), $uid]);
        aa_exec(
            'UPDATE users SET email = ?, username = ?, password_hash = ?, bio = \'\', favorite_hero = \'\', status = \'deleted\', session_version = session_version + 1 WHERE id = ?',
            ['deleted+' . $uid . '@invalid.local', 'deleted_' . $uid, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $uid]
        );
        aa_audit('user.delete', ['actorId' => $uid, 'targetId' => $uid, 'entity' => 'user:' . $uid], $u);
    });
    aa_destroy_session();
    aa_ok();
}
