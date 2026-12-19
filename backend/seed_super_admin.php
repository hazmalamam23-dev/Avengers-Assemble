<?php
/**
 * Create (or promote) a Platform Super Admin from the command line.
 *
 * There is NO public Super Admin sign-up. Run this on the server:
 *
 *   php backend/seed_super_admin.php --email=admin@example.com --username=admin
 *
 * Options:
 *   --email=...      required
 *   --username=...   required (3-20 letters, numbers, underscores)
 *   --password=...   optional; if omitted it is read from the AA_SEED_PASSWORD
 *                    environment variable, or prompted without echo.
 *   --dob=YYYY-MM-DD optional (default 1990-01-01)
 *
 * If the email or username already exists, that account is promoted to
 * super_admin and reactivated (its password is NOT overwritten unless
 * --set-password is also passed). Every change is audit-logged.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found.\n");
}

require_once __DIR__ . '/bootstrap.php';

function aa_seed_arg(string $name): ?string
{
    foreach ($_SERVER['argv'] ?? [] as $arg) {
        if (str_starts_with($arg, '--' . $name . '=')) {
            return substr($arg, strlen($name) + 3);
        }
    }
    return null;
}

function aa_seed_env_password(): ?string
{
    $v = getenv('AA_SEED_PASSWORD');
    return ($v === false || $v === '') ? null : (string) $v;
}

function aa_seed_interactive(): bool
{
    if (function_exists('stream_isatty')) {
        return @stream_isatty(STDIN);
    }
    return function_exists('posix_isatty') && @posix_isatty(STDIN);
}

/** Prompt for a password without echoing it when the terminal allows. */
function aa_seed_prompt_password(string $label = 'Password: '): string
{
    if (!aa_seed_interactive()) {
        fwrite(STDERR, "A password is required but no interactive terminal is available. Pass --password=... or set AA_SEED_PASSWORD.\n");
        return '';
    }
    fwrite(STDOUT, $label);
    if (PHP_OS_FAMILY === 'Windows') {
        // PowerShell's Read-Host -AsSecureString reads from the console with
        // echo disabled and returns the plain value on stdout for this script.
        $script = '$s = Read-Host -AsSecureString; $b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s); [Console]::Out.Write([Runtime.InteropServices.Marshal]::PtrToStringBSTR($b))';
        $pipes = [];
        $proc = @proc_open(['powershell', '-NoProfile', '-Command', $script], [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($proc)) {
            $out = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            fwrite(STDOUT, PHP_EOL);
            if ($code === 0 && is_string($out)) {
                return trim($out);
            }
        }
        // Never fall back to visible echo: refuse and let the operator use
        // --password=... or AA_SEED_PASSWORD instead.
        fwrite(STDERR, "Could not hide password input in this terminal. Pass --password=... or set AA_SEED_PASSWORD.\n");
        return '';
    }
    $hidden = false;
    if (function_exists('exec')) {
        $out = [];
        $rc = 1;
        @exec('stty -echo 2>/dev/null', $out, $rc);
        $hidden = ($rc === 0);
    }
    if (!$hidden) {
        fwrite(STDERR, "Could not hide password input in this terminal. Pass --password=... or set AA_SEED_PASSWORD.\n");
        return '';
    }
    try {
        $value = fgets(STDIN);
    } finally {
        @exec('stty echo 2>/dev/null');
        fwrite(STDOUT, PHP_EOL);
    }
    return $value === false ? '' : trim($value);
}

$email = $argvEmail = aa_seed_arg('email');
$username = aa_seed_arg('username');
$password = aa_seed_arg('password');
$dob = aa_seed_arg('dob') ?? '1990-01-01';
$setPassword = in_array('--set-password', $_SERVER['argv'] ?? [], true);

if ($email === null || $username === null) {
    fwrite(STDERR, "Usage: php backend/seed_super_admin.php --email=... --username=... [--password=...] [--set-password]\n");
    exit(1);
}
$email = strtolower(trim($email));
$username = trim($username);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Invalid email address.\n");
    exit(1);
}
if (!preg_match('/^[A-Za-z0-9_]{3,20}$/', $username)) {
    fwrite(STDERR, "Username must be 3-20 letters, numbers or underscores.\n");
    exit(1);
}
if (!aa_is_date($dob)) {
    fwrite(STDERR, "Invalid --dob date (expected YYYY-MM-DD).\n");
    exit(1);
}

$existing = aa_one('SELECT * FROM users WHERE email = ? OR username = ?', [$email, $username]);

if ($existing === null) {
    if ($password === null || $password === '') {
        $password = aa_seed_env_password();
    }
    if ($password === null || $password === '') {
        $password = aa_seed_prompt_password();
    }
    if (($problem = aa_password_problem((string) $password)) !== null) {
        fwrite(STDERR, $problem . "\n");
        exit(1);
    }
    $id = aa_tx(function () use ($email, $username, $password, $dob) {
        aa_exec(
            'INSERT INTO users (email, username, password_hash, dob, avatar, favorite_hero, bio, platform_role, status, account_type, session_version, created_at)
             VALUES (?, ?, ?, ?, \'captain-america\', \'\', \'\', \'super_admin\', \'active\', \'member\', 0, ?)',
            [$email, $username, password_hash((string) $password, PASSWORD_DEFAULT), $dob, aa_now()]
        );
        $uid = (int) aa_db()->lastInsertId();
        aa_audit('admin.seed', ['actorId' => null, 'targetId' => $uid, 'entity' => 'user:' . $uid, 'detail' => 'Provisioned by backend/seed_super_admin.php']);
        return $uid;
    });
    fwrite(STDOUT, "Created Super Admin #{$id} ({$username} / {$email}).\n");
    exit(0);
}

// Existing account: promote it. Confirm email AND username belong to the same row.
if (strtolower($existing['email']) !== $email || strtolower($existing['username']) !== $username) {
    fwrite(STDERR, "Email and username belong to different existing accounts. Use matching values for the account you want to promote.\n");
    exit(1);
}
if ($existing['status'] === 'deleted') {
    fwrite(STDERR, "That account was deleted and cannot be promoted.\n");
    exit(1);
}
if ($setPassword) {
    if ($password === null || $password === '') {
        $password = aa_seed_env_password();
    }
    if ($password === null || $password === '') {
        $password = aa_seed_prompt_password('New password: ');
    }
    if (($problem = aa_password_problem((string) $password)) !== null) {
        fwrite(STDERR, $problem . "\n");
        exit(1);
    }
}
aa_tx(function () use ($existing, $setPassword, $password) {
    if ($setPassword) {
        aa_exec(
            'UPDATE users SET platform_role = \'super_admin\', status = \'active\', password_hash = ?, session_version = session_version + 1 WHERE id = ?',
            [password_hash((string) $password, PASSWORD_DEFAULT), (int) $existing['id']]
        );
    } else {
        aa_exec(
            'UPDATE users SET platform_role = \'super_admin\', status = \'active\', session_version = session_version + 1 WHERE id = ?',
            [(int) $existing['id']]
        );
    }
    aa_audit('admin.seed', ['actorId' => null, 'targetId' => (int) $existing['id'], 'entity' => 'user:' . $existing['id'], 'detail' => 'Promoted by backend/seed_super_admin.php']);
});
fwrite(STDOUT, "Promoted existing account #{$existing['id']} ({$username} / {$email}) to Super Admin.\n");
