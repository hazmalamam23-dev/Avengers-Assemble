<?php
declare(strict_types=1);

function aa_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $cfg = aa_config()['security'];
    $savePath = $cfg['session_save_path'] ?? '';
    if ($savePath !== '') {
        if (!is_dir($savePath)) {
            @mkdir($savePath, 0770, true);
        }
        session_save_path($savePath);
    }
    $secure = $cfg['cookie_secure'];
    if ($secure === null) {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }
    session_name((string) $cfg['session_name']);
    session_set_cookie_params([
        'lifetime' => (int) $cfg['session_lifetime'],
        'path' => '/',
        'domain' => '',
        'secure' => (bool) $secure,
        'httponly' => true,
        'samesite' => (string) $cfg['cookie_samesite'],
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    session_start();
}

function aa_csrf_token(): string
{
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function aa_require_csrf(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
    $known = $_SESSION['csrf'] ?? '';
    if (!is_string($sent) || !is_string($known) || $known === '' || !hash_equals($known, $sent)) {
        aa_fail('Your session token expired. Reload the page and try again.', null, 419);
    }
}

function aa_login_session(int $userId, int $sessionVersion): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = $userId;
    $_SESSION['sv'] = $sessionVersion;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['started_at'] = time();
    $_SESSION['last_seen'] = time();
}

function aa_destroy_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $p['path'],
            'domain' => $p['domain'],
            'secure' => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}

/** Current user from the server session, or null. Never trusts request ids. */
function aa_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    $u = aa_one('SELECT * FROM users WHERE id = ?', [(int) $_SESSION['uid']]);
    if (!$u) {
        aa_destroy_session();
        return null;
    }
    if (($u['status'] ?? '') !== 'active') {
        aa_destroy_session();
        return null;
    }
    if ((int) $u['session_version'] !== (int) ($_SESSION['sv'] ?? -1)) {
        aa_destroy_session();
        return null;
    }
    $cfg = aa_config()['security'];
    $idle = time() - (int) ($_SESSION['last_seen'] ?? time());
    if ($idle > (int) $cfg['session_lifetime']) {
        aa_destroy_session();
        return null;
    }
    $_SESSION['last_seen'] = time();
    return $u;
}

function aa_require_login(): array
{
    $u = aa_user();
    if (!$u) {
        aa_fail('You are not logged in.', null, 401);
    }
    return $u;
}

function aa_require_super(): array
{
    $u = aa_require_login();
    if (($u['platform_role'] ?? 'user') !== 'super_admin') {
        aa_deny();
    }
    return $u;
}

/** Safe user shape. Email is only included for the account owner. */
function aa_public_user(array $u, bool $withEmail = false): array
{
    $out = [
        'id' => (string) $u['id'],
        'username' => $u['username'],
        'avatar' => $u['avatar'],
        'favoriteHero' => $u['favorite_hero'] ?? '',
        'bio' => $u['bio'] ?? '',
        'status' => $u['status'],
        'accountType' => $u['account_type'] ?? 'member',
        'platformRole' => $u['platform_role'] ?? 'user',
        'createdAt' => aa_iso($u['created_at'] ?? null),
    ];
    if ($withEmail) {
        $out['email'] = $u['email'];
        $out['dob'] = $u['dob'] ?? null;
    }
    return $out;
}

function aa_self_user(array $u): array
{
    return aa_public_user($u, true);
}

/* ------------------------------------------------------------------ limits */

function aa_rate_limit(string $bucket, int $limit, int $windowSeconds): void
{
    // Store only an opaque hash (no raw emails/usernames) and keep the key
    // short enough for the VARCHAR(190) bucket column.
    $bucket = hash('sha256', $bucket);
    $now = time();
    $windowStart = gmdate('Y-m-d H:i:s', $now - ($now % $windowSeconds));
    try {
        aa_exec(
            'INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1',
            [$bucket, $windowStart]
        );
        $hits = (int) aa_scalar('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $windowStart]);
    } catch (Throwable $e) {
        // Fail closed: if the rate-limit store is unavailable, refuse the
        // attempt rather than silently allowing unlimited guessing.
        aa_log_error($e);
        aa_fail('Service temporarily unavailable. Please try again shortly.', null, 503);
    }
    if ($hits > $limit) {
        aa_fail('Too many attempts. Please wait and try again.', null, 429);
    }
}

function aa_cleanup_rate_limits(): void
{
    try {
        aa_exec('DELETE FROM rate_limits WHERE window_start < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    } catch (Throwable $e) {
        // best effort
    }
}

/* ------------------------------------------------------------- passwords */

function aa_password_problem(string $password): ?string
{
    if (mb_strlen($password) < 8) {
        return 'Password must be at least 8 characters.';
    }
    if (mb_strlen($password) > 200) {
        return 'Password is too long.';
    }
    if (!preg_match('/[a-z]/', $password) || !preg_match('/[A-Z]/', $password)) {
        return 'Include both uppercase and lowercase letters.';
    }
    if (!preg_match('/\d/', $password)) {
        return 'Include at least one number.';
    }
    return null;
}

function aa_create_password_reset(int $userId, string $ip): array
{
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $expires = gmdate('Y-m-d H:i:s', time() + 3600);
    aa_tx(function () use ($userId, $hash, $expires, $ip) {
        aa_exec('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [aa_now(), $userId]);
        aa_exec(
            'INSERT INTO password_resets (user_id, token_hash, expires_at, used_at, created_at, ip) VALUES (?, ?, ?, NULL, ?, ?)',
            [$userId, $hash, $expires, aa_now(), $ip]
        );
    });
    return [$token, $expires];
}
