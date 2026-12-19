<?php
declare(strict_types=1);

/**
 * End-to-end HTTP integration tests for the Avengers Assemble PHP API.
 *
 * Self-contained runner:
 *   1. creates a throwaway MariaDB/MySQL database (aa_test_it_*),
 *   2. imports database/schema.sql + database/migrations/003_b2_platform.sql,
 *   3. starts `php -S` on a free local port against that database,
 *   4. seeds a Super Admin through the CLI seeder,
 *   5. drives every API route over real HTTP with cookies/CSRF/Origin,
 *   6. drops the throwaway database and stops the server.
 *
 * It never touches the real `avengers_assemble` database.
 * Usage:  php tests/api_integration.php
 * Optional env overrides: AA_TEST_MARIADB, AA_TEST_PHP
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__);
$PHP = getenv('AA_TEST_PHP') ?: PHP_BINARY;
$MARIADB = getenv('AA_TEST_MARIADB') ?: 'C:/xampp/mysql/bin/mariadb.exe';
if (!is_file($MARIADB)) {
    $MARIADB = 'C:/xampp/mysql/bin/mysql.exe';
}
if (!is_file($MARIADB)) {
    fwrite(STDERR, "MariaDB/MySQL client not found. Set AA_TEST_MARIADB.\n");
    exit(2);
}
if (!is_file($PHP)) {
    fwrite(STDERR, "PHP binary not found: $PHP\n");
    exit(2);
}

$dbName = 'aa_test_it_' . date('Ymd_His') . '_' . bin2hex(random_bytes(2));
$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aa_it_' . bin2hex(random_bytes(4));
@mkdir($tempDir, 0770, true);
$sessionDir = $tempDir . DIRECTORY_SEPARATOR . 'sessions';
@mkdir($sessionDir, 0770, true);

$PASS = 0;
$FAIL = 0;
$FAILS = [];
$serverProc = null;
$pdo = null;
$baseUrl = '';
$mailBefore = glob($ROOT . '/backend/storage/mail/*.eml') ?: [];

/* ------------------------------------------------------------- helpers */

function section(string $name): void
{
    echo "\n== $name ==\n";
}

function check(bool $cond, string $label, mixed $detail = null): void
{
    global $PASS, $FAIL, $FAILS;
    if ($cond) {
        $PASS++;
        echo "  [PASS] $label\n";
        return;
    }
    $FAIL++;
    $FAILS[] = $label;
    $suffix = '';
    if ($detail !== null) {
        $suffix = ' :: ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (strlen($suffix) > 500) {
            $suffix = substr($suffix, 0, 500) . '...';
        }
    }
    echo "  [FAIL] $label$suffix\n";
}

function ok200(array $r, string $label, string $msgPart = null): array
{
    $cond = $r['status'] === 200 && (($r['json']['ok'] ?? false) === true);
    if ($cond && $msgPart !== null) {
        $cond = str_contains((string) ($r['json']['error'] ?? ''), $msgPart);
    }
    check($cond, $label, ['status' => $r['status'], 'json' => $r['json']]);
    return $r;
}

function api_err(array $r, string $label, ?int $status = null, ?string $msgPart = null): array
{
    $cond = $r['status'] >= 400 && (($r['json']['ok'] ?? true) === false);
    if ($cond && $status !== null) {
        $cond = $r['status'] === $status;
    }
    if ($cond && $msgPart !== null) {
        $cond = str_contains((string) ($r['json']['error'] ?? ''), $msgPart);
    }
    check($cond, $label, ['status' => $r['status'], 'json' => $r['json']]);
    return $r;
}

function run_process(array $cmd, ?string $cwd = null, ?array $env = null, ?string $stdin = null): array
{
    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $desc, $pipes, $cwd, $env);
    if (!is_resource($proc)) {
        return [1, '', 'proc_open failed'];
    }
    if ($stdin !== null) {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, (string) $out, (string) $err];
}

function mysql_exec(string $sql, string $db = ''): array
{
    global $MARIADB;
    $cmd = [$MARIADB, '--default-character-set=utf8mb4', '-uroot', '-h127.0.0.1', '--batch', '--skip-column-names'];
    if ($db !== '') {
        $cmd[] = $db;
    }
    $cmd[] = '-e';
    $cmd[] = $sql;
    return run_process($cmd);
}

function mysql_file(string $db, string $file): array
{
    global $MARIADB;
    $sql = file_get_contents($file);
    if ($sql === false) {
        return [1, '', "cannot read $file"];
    }
    $cmd = [$MARIADB, '--default-character-set=utf8mb4', '-uroot', '-h127.0.0.1', $db];
    return run_process($cmd, null, null, $sql);
}

function q1(string $sql, array $params = []): mixed
{
    global $pdo;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

function qrow(string $sql, array $params = []): ?array
{
    global $pdo;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

function qall(string $sql, array $params = []): array
{
    global $pdo;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function clear_rate_limits(): void
{
    global $pdo;
    $pdo->exec('DELETE FROM rate_limits');
}

final class Http
{
    public string $base;
    public string $jar;
    public string $csrf = '';
    public ?array $me = null;
    public array $lastBoot = [];

    public function __construct(string $base, string $jar)
    {
        $this->base = rtrim($base, '/');
        $this->jar = $jar;
    }

    public function req(string $method, string $action, ?array $body = null, array $opts = []): array
    {
        $url = $this->base . '/api.php?action=' . rawurlencode($action);
        if (!empty($opts['query'])) {
            $url .= '&' . http_build_query($opts['query']);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $headers = ['Accept: application/json'];
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $payload = $body ?? [];
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $headers[] = 'Content-Type: application/json';
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }
        if (empty($opts['no_origin'])) {
            $headers[] = 'Origin: ' . ($opts['origin'] ?? $this->base);
        }
        if (empty($opts['no_csrf'])) {
            $tok = $opts['csrf'] ?? $this->csrf;
            if ($tok !== '') {
                $headers[] = 'X-CSRF-Token: ' . $tok;
            }
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            return ['status' => 0, 'json' => null, 'headers' => '', 'raw' => '', 'error' => $err];
        }
        $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $hdr = substr($raw, 0, $hsize);
        $bodyRaw = substr($raw, $hsize);
        $json = json_decode($bodyRaw, true);
        return ['status' => $status, 'json' => is_array($json) ? $json : null, 'headers' => $hdr, 'raw' => $bodyRaw];
    }

    public function boot(): array
    {
        $r = $this->req('GET', 'bootstrap');
        if ($r['status'] === 200 && is_array($r['json'])) {
            $this->csrf = (string) ($r['json']['csrf'] ?? '');
            $this->me = $r['json']['me'] ?? null;
            $this->lastBoot = $r['json'];
        }
        return $r;
    }

    public function post(string $action, array $body = [], array $opts = []): array
    {
        return $this->req('POST', $action, $body, $opts);
    }

    public function get(string $action, array $query = []): array
    {
        return $this->req('GET', $action, null, ['query' => $query]);
    }

    public function login(string $identifier, string $password, string $audience = 'public'): array
    {
        $this->boot();
        $r = $this->post('login', ['identifier' => $identifier, 'password' => $password, 'audience' => $audience]);
        $this->boot();
        return $r;
    }

    public function dataIds(string $table): array
    {
        $rows = $this->lastBoot['data'][$table] ?? [];
        return array_map(static fn(array $r) => (string) ($r['id'] ?? ''), $rows);
    }

    public function dataRow(string $table, string $id): ?array
    {
        foreach ($this->lastBoot['data'][$table] ?? [] as $r) {
            if ((string) ($r['id'] ?? '') === $id) {
                return $r;
            }
        }
        return null;
    }
}

function new_client(string $name): Http
{
    global $baseUrl, $tempDir;
    return new Http($baseUrl, $tempDir . DIRECTORY_SEPARATOR . 'jar_' . $name . '.txt');
}

function register_user(string $key, string $email, string $username, string $password, string $accountType = 'member', string $avatar = 'iron-man'): Http
{
    clear_rate_limits();
    $c = new_client($key);
    $c->boot();
    $r = $c->post('register', [
        'email' => $email,
        'username' => $username,
        'password' => $password,
        'dob' => '2000-01-15',
        'avatar' => $avatar,
        'accountType' => $accountType,
    ]);
    if (!($r['json']['ok'] ?? false)) {
        echo "  [SETUP ERROR] register $username: " . json_encode($r['json']) . "\n";
    }
    $c->boot();
    return $c;
}

/* --------------------------------------------------------------- setup */

echo "Avengers Assemble API integration tests\n";
echo "DB: $dbName\n";

[$code, $out, $err] = mysql_exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
if ($code !== 0) {
    fwrite(STDERR, "Could not create test database: $out $err\n");
    exit(2);
}
[$code, $out, $err] = mysql_file($dbName, $ROOT . '/database/schema.sql');
if ($code !== 0) {
    fwrite(STDERR, "schema.sql import failed: $out $err\n");
    mysql_exec("DROP DATABASE IF EXISTS `$dbName`");
    exit(2);
}
[$code, $out, $err] = mysql_file($dbName, $ROOT . '/database/migrations/003_b2_platform.sql');
if ($code !== 0) {
    fwrite(STDERR, "migration 003 import failed: $out $err\n");
    mysql_exec("DROP DATABASE IF EXISTS `$dbName`");
    exit(2);
}

$pdo = new PDO("mysql:host=127.0.0.1;dbname=$dbName;charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$sock) {
    fwrite(STDERR, "Could not reserve a port: $errstr\n");
    exit(2);
}
$sockName = stream_socket_get_name($sock, false);
$port = (int) substr((string) $sockName, strrpos((string) $sockName, ':') + 1);
fclose($sock);
$baseUrl = "http://127.0.0.1:$port";

$baseEnv = getenv();
if (!is_array($baseEnv)) {
    $baseEnv = [];
}
// PHP's proc_open on Windows drops environment variables whose value is an
// empty string, so an empty AA_DB_PASS cannot be passed that way. Write the
// test settings to a temporary config override file instead (picked up via
// AA_CONFIG_LOCAL) and keep the AA_* variables as a fallback.
$tempConfigFile = $tempDir . DIRECTORY_SEPARATOR . 'config.local.php';
file_put_contents($tempConfigFile, "<?php\nreturn " . var_export([
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => $dbName,
        'user' => 'root',
        'pass' => '',
        'charset' => 'utf8mb4',
    ],
    'app' => ['env' => 'testing', 'timezone' => 'UTC'],
    'mail' => ['transport' => 'dev'],
    'security' => ['dev_show_reset_link' => true, 'session_save_path' => $sessionDir],
], true) . ";\n");
$serverEnv = array_merge($baseEnv, [
    'AA_CONFIG_LOCAL' => $tempConfigFile,
    'AA_DB_HOST' => '127.0.0.1',
    'AA_DB_PORT' => '3306',
    'AA_DB_NAME' => $dbName,
    'AA_DB_USER' => 'root',
    'AA_DB_PASS' => '',
    'AA_ENV' => 'testing',
    'AA_TIMEZONE' => 'UTC',
    'AA_SESSION_SAVE_PATH' => $sessionDir,
    'AA_DEV_SHOW_RESET_LINK' => '1',
    'AA_MAIL_TRANSPORT' => 'dev',
]);
// Let the temporary config override file be authoritative for app.env,
// mail transport and the reset-link echo, so tests can toggle production
// mode per request. The DB settings above stay as a safety fallback.
unset($serverEnv['AA_ENV'], $serverEnv['AA_MAIL_TRANSPORT'], $serverEnv['AA_DEV_SHOW_RESET_LINK']);

$serverProc = proc_open(
    [$PHP, '-S', "127.0.0.1:$port", '-t', $ROOT],
    [0 => ['pipe', 'r'], 1 => ['file', $tempDir . '/server_out.log', 'a'], 2 => ['file', $tempDir . '/server_err.log', 'a']],
    $serverPipes,
    $ROOT,
    $serverEnv
);

$ready = false;
for ($i = 0; $i < 80; $i++) {
    $probe = @file_get_contents("$baseUrl/api.php?action=bootstrap");
    if ($probe !== false) {
        $ready = true;
        break;
    }
    usleep(150000);
}
if (!$ready) {
    fwrite(STDERR, "PHP dev server did not start on $baseUrl\n");
    echo @file_get_contents($tempDir . '/server_err.log');
    exit(2);
}

[$code, $out, $err] = run_process(
    [$PHP, $ROOT . '/backend/seed_super_admin.php', '--email=super@example.com', '--username=superuser', '--password=SuperPass1'],
    $ROOT,
    $serverEnv
);
if ($code !== 0) {
    fwrite(STDERR, "Seeder failed: $out $err\n");
    exit(2);
}
echo "Server: $baseUrl (PID started), Super Admin seeded.\n";

/* Shared state filled by the section files. */
$S = [];

$sections = glob(__DIR__ . '/sections/*.php') ?: [];
sort($sections);
try {
    foreach ($sections as $sectionFile) {
        require $sectionFile;
    }
} catch (Throwable $e) {
    fwrite(STDERR, "\nUNCAUGHT TEST ERROR: " . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    $FAIL++;
    $FAILS[] = 'uncaught: ' . $e->getMessage();
}

/* ------------------------------------------------------------ teardown */

$serverErrTail = substr((string) @file_get_contents($tempDir . '/server_err.log'), -2500);
if (is_resource($serverProc)) {
    proc_terminate($serverProc);
    @proc_close($serverProc);
}
mysql_exec("DROP DATABASE IF EXISTS `$dbName`");
if (is_dir($sessionDir)) {
    foreach (glob($sessionDir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($sessionDir);
}
foreach (glob($tempDir . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tempDir);
$mailAfter = glob($ROOT . '/backend/storage/mail/*.eml') ?: [];
foreach (array_diff($mailAfter, $mailBefore) as $f) {
    @unlink($f);
}

echo "\n==================================================\n";
echo "TOTAL: " . ($PASS + $FAIL) . "  PASSED: $PASS  FAILED: $FAIL\n";
if ($FAIL > 0) {
    echo "Failed checks:\n";
    foreach ($FAILS as $f) {
        echo " - $f\n";
    }
    echo "Server stderr tail:\n";
    echo $serverErrTail . "\n";
}
exit($FAIL > 0 ? 1 : 0);
