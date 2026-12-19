<?php
declare(strict_types=1);

/**
 * Static + schema checks for Avengers Assemble.
 *
 * Verifies (without changing any real database):
 *   1. every PHP file passes `php -l`;
 *   2. every frontend JS file passes `node --check`;
 *   3. every HTML page loads js/api.js before js/storage.js and every local
 *      script/stylesheet reference exists;
 *   4. no stale prototype / browser-storage wording remains in HTML;
 *   5. forbidden client-side security/data fallbacks are gone (AA_DEV,
 *      client password hashing, Store.newId, raw.write callers, app-data in
 *      localStorage);
 *   6. every action the frontend calls via Api.post() is registered in
 *      backend/api.php, and every registered route has a handler function;
 *   7. backend has its .htaccess deny rules, the root api.php delegates to
 *      backend/api.php, and config.example.php contains no real secret;
 *   8. on a throwaway aa_test_static_* MariaDB/MySQL database: schema.sql +
 *      migration 003 yield 26 tables and 8 CHECK constraints, and
 *      database/validate_mysql.sql reports 94 PASS / 0 FAIL.
 *
 * Usage:  php tests/static_checks.php
 * Optional env overrides: AA_TEST_MARIADB, AA_TEST_NODE
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$ROOT = dirname(__DIR__);
$NODE = getenv('AA_TEST_NODE') ?: 'node';
$MARIADB = getenv('AA_TEST_MARIADB') ?: 'C:/xampp/mysql/bin/mariadb.exe';
if (!is_file($MARIADB)) {
    $MARIADB = 'C:/xampp/mysql/bin/mysql.exe';
}
if (!is_file($MARIADB)) {
    fwrite(STDERR, "MariaDB/MySQL client not found. Set AA_TEST_MARIADB.\n");
    exit(2);
}

$PASS = 0;
$FAIL = 0;
$FAILS = [];
$dbName = '';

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
        if (strlen($suffix) > 600) {
            $suffix = substr($suffix, 0, 600) . '...';
        }
    }
    echo "  [FAIL] $label$suffix\n";
}

function run_process(array $cmd, ?string $cwd = null, ?string $stdin = null): array
{
    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $desc, $pipes, $cwd);
    if (!is_resource($proc)) {
        return [127, '', 'proc_open failed'];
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
    return run_process($cmd, null, $sql);
}

/** @return string[] relative paths with forward slashes */
function list_files(string $root, string $sub, callable $filter): array
{
    $out = [];
    $dir = $root . '/' . $sub;
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && $filter($file->getPathname())) {
            $out[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        }
    }
    sort($out);
    return $out;
}

register_shutdown_function(static function (): void {
    global $dbName;
    if ($dbName !== '') {
        mysql_exec("DROP DATABASE IF EXISTS `$dbName`");
    }
});

/* ------------------------------------------------------- 1. PHP lint */

echo "Avengers Assemble static + schema checks\n";

section('1. PHP syntax (php -l)');
$phpFiles = ['api.php'];
$phpFiles = array_merge(
    $phpFiles,
    list_files($ROOT, 'backend', static fn(string $p) => str_ends_with($p, '.php')),
    list_files($ROOT, 'tests', static fn(string $p) => str_ends_with($p, '.php'))
);
$lintBad = [];
foreach ($phpFiles as $f) {
    [$code, $out, $err] = run_process([PHP_BINARY, '-l', $ROOT . '/' . $f]);
    if ($code !== 0) {
        $lintBad[] = $f . ': ' . trim($out . ' ' . $err);
    }
}
check(count($phpFiles) >= 20, 'PHP files discovered (' . count($phpFiles) . ')');
check($lintBad === [], 'all ' . count($phpFiles) . ' PHP files pass php -l', $lintBad);

/* -------------------------------------------------------- 2. JS lint */

section('2. JavaScript syntax (node --check)');
$jsFiles = list_files($ROOT, 'js', static fn(string $p) => str_ends_with($p, '.js'));
$jsBad = [];
foreach ($jsFiles as $f) {
    [$code, $out, $err] = run_process([$NODE, '--check', $ROOT . '/' . $f]);
    if ($code !== 0) {
        $jsBad[] = $f . ': ' . trim($out . ' ' . $err);
    }
}
check(count($jsFiles) >= 35, 'JS files discovered (' . count($jsFiles) . ')');
check($jsBad === [], 'all ' . count($jsFiles) . ' JS files pass node --check', $jsBad);

/* ------------------------------------------------------ 3. HTML pages */

section('3. HTML pages: script order, local refs, wording');
$htmlFiles = [];
foreach (glob($ROOT . '/*.html') ?: [] as $p) {
    $htmlFiles[] = basename($p);
}
if (is_file($ROOT . '/platform-admin/login.html')) {
    $htmlFiles[] = 'platform-admin/login.html';
}

$orderBad = [];
$refBad = [];
$wordingBad = [];
$staleRe = '/prototype notice|in this prototype|has no server|browser only|from this browser|no email was sent|needs the server backend|preview only/i';

foreach ($htmlFiles as $f) {
    $html = (string) file_get_contents($ROOT . '/' . $f);
    $base = dirname($ROOT . '/' . $f);

    $apiPos = strpos($html, 'js/api.js');
    $storePos = strpos($html, 'js/storage.js');
    if ($apiPos === false || $storePos === false || $apiPos > $storePos) {
        $orderBad[] = $f;
    }

    if (preg_match_all('/<(?:script|link)\b[^>]*(?:src|href)="([^"]+)"/i', $html, $m)) {
        foreach ($m[1] as $ref) {
            if (preg_match('#^(https?:)?//#i', $ref) || str_starts_with($ref, 'data:') || str_starts_with($ref, '#')) {
                continue;
            }
            $clean = preg_replace('/[?#].*$/', '', $ref);
            $path = realpath($base . '/' . $clean);
            if ($path === false || !is_file($path)) {
                $refBad[] = "$f -> $ref";
            }
        }
    }

    if (preg_match($staleRe, $html, $mm)) {
        $wordingBad[] = "$f: " . $mm[0];
    }
}
check(count($htmlFiles) === 23, '23 HTML pages discovered (' . count($htmlFiles) . ')');
check($orderBad === [], 'js/api.js is loaded before js/storage.js on every page', $orderBad);
check($refBad === [], 'every local script/stylesheet reference exists', $refBad);
check($wordingBad === [], 'no stale prototype / browser-storage wording in HTML', $wordingBad);

$skipBad = [];
$mainBad = [];
foreach ($htmlFiles as $f) {
    $html = (string) file_get_contents($ROOT . '/' . $f);
    if (!str_contains($html, 'class="skip-link" href="#main-content"')) {
        $skipBad[] = $f;
    }
    if (!preg_match('/<main\b[^>]*\bid="main-content"/', $html)) {
        $mainBad[] = $f;
    }
}
check($skipBad === [], 'every HTML page has a skip link to #main-content', $skipBad);
check($mainBad === [], 'every HTML page has a main landmark with id="main-content"', $mainBad);

$dictSrc = (string) file_get_contents($ROOT . '/js/i18n-ar.js');
check(
    substr_count($dictSrc, 'I18n.add({') === 1 && substr_count($dictSrc, "\n});") === 1
    && !preg_match('/Prototype notice:|in this prototype|Preview only|No accounts exist on this browser/i', $dictSrc),
    'Arabic dictionary has no stale prototype entries'
);

/* ------------------------------------------- 4. Frontend safety rules */

section('4. Frontend: no client-side auth or localStorage data fallback');
$jsAll = [];
foreach ($jsFiles as $f) {
    $jsAll[$f] = (string) file_get_contents($ROOT . '/' . $f);
}
$forbidden = [
    '/AA_DEV/' => 'AA_DEV helper',
    '/hashPassword\s*[=(]/' => 'client password hashing',
    '/CryptoJS/' => 'CryptoJS',
    '/Store\.newId/' => 'Store.newId',
    '/raw\.saveUsers/' => 'raw.saveUsers',
    '/Store\.raw\.write\s*\(/' => 'Store.raw.write call',
    '/\bStore\.migrateV2\b/' => 'Store.migrateV2',
    '/\bbtoa\s*\(/' => 'btoa()',
    '/localStorage\.setItem\(\s*["\']aa_(users|communities|memberships|committees|committee_members|join_requests|positions|nominations|community_requests|community_applications|seasons|tasks|submissions|events|event_regs|announcements|evaluations|audit|session)/i' => 'app data written to localStorage',
    '/sessionStorage\.setItem\s*\(/' => 'sessionStorage.setItem',
];
$forbiddenHits = [];
foreach ($forbidden as $re => $label) {
    foreach ($jsAll as $f => $src) {
        if (preg_match($re, $src)) {
            $forbiddenHits[] = "$f: $label";
        }
    }
}
check($forbiddenHits === [], 'forbidden client-side legacy patterns are absent', $forbiddenHits);

// raw.write is only defined/disabled in storage.js, never called by stores.
$rawWriteCallers = [];
foreach ($jsAll as $f => $src) {
    if ($f === 'js/storage.js') {
        continue;
    }
    if (preg_match('/\braw\.write\s*\(/', $src)) {
        $rawWriteCallers[] = $f;
    }
}
check($rawWriteCallers === [], 'no store calls raw.write()', $rawWriteCallers);

// localStorage.setItem is allowed only for display prefs, active community and the storage probe.
$localSet = [];
foreach ($jsAll as $f => $src) {
    if (!preg_match_all('/localStorage\.setItem\s*\(([^;]*)/', $src, $mm)) {
        continue;
    }
    foreach ($mm[1] as $arg) {
        $ok = ($f === 'js/prefs.js')
            || ($f === 'js/community-store.js' && str_contains($arg, 'ctxKey'))
            || ($f === 'js/ui.js' && str_contains($arg, 'aa_probe'));
        if (!$ok) {
            $localSet[] = "$f: " . trim(substr($arg, 0, 60));
        }
    }
}
check($localSet === [], 'localStorage.setItem used only for preferences/active context/probe', $localSet);

$storageSrc = $jsAll['js/storage.js'] ?? '';
check(
    str_contains($storageSrc, 'Api.post("login"') && str_contains($storageSrc, 'Api.post("register"')
    && str_contains($storageSrc, 'Api.post("logout"') && str_contains($storageSrc, 'Api.post("change_password"'),
    'Store account operations go through Api.post'
);
check(
    !preg_match('/function\s+resetAll[\s\S]{0,600}Api\.post/', $storageSrc),
    'Store.resetAll only clears local preferences/context, never server data'
);

/* --------------------------------------------- 5. Routes <-> frontend */

section('5. API routes: frontend calls and backend handlers');
$apiSrc = (string) file_get_contents($ROOT . '/backend/api.php');
preg_match_all("/'([a-z_]+)'\s*=>\s*'(aa_action_[a-z_]+)'/", $apiSrc, $rm, PREG_SET_ORDER);
$routes = [];
$handlers = [];
foreach ($rm as $r) {
    $routes[$r[1]] = $r[2];
    $handlers[$r[2]] = true;
}
$defined = [];
foreach ($phpFiles as $f) {
    if (!str_starts_with($f, 'backend/')) {
        continue;
    }
    $src = (string) file_get_contents($ROOT . '/' . $f);
    if (preg_match_all('/function\s+(aa_action_[a-z_]+)\s*\(/', $src, $dm)) {
        foreach ($dm[1] as $fn) {
            $defined[$fn] = $f;
        }
    }
}
check(count($routes) >= 60, 'routes registered in backend/api.php (' . count($routes) . ')');
$missingHandlers = [];
foreach ($routes as $action => $fn) {
    if (!isset($defined[$fn])) {
        $missingHandlers[] = "$action => $fn";
    }
}
check($missingHandlers === [], 'every registered route has a defined handler function', $missingHandlers);

$calledActions = [];
foreach ($jsAll as $f => $src) {
    if (preg_match_all('/Api\.post\(\s*["\']([a-z_]+)["\']/', $src, $cm)) {
        foreach ($cm[1] as $a) {
            $calledActions[$a] = $f;
        }
    }
}
check(count($calledActions) >= 50, 'frontend Api.post actions discovered (' . count($calledActions) . ')');
$unknownActions = [];
foreach ($calledActions as $a => $f) {
    if (!isset($routes[$a])) {
        $unknownActions[] = "$a (in $f)";
    }
}
check($unknownActions === [], 'every frontend Api.post action exists on the server', $unknownActions);

// Mutating routes must enforce the HTTP method + CSRF somewhere in their handler.
$missPost = [];
foreach ($routes as $action => $fn) {
    if (in_array($action, ['bootstrap', 'platform_inspect'], true)) {
        continue;
    }
    $found = false;
    foreach ($phpFiles as $f) {
        if (!str_starts_with($f, 'backend/actions/')) {
            continue;
        }
        $src = (string) file_get_contents($ROOT . '/' . $f);
        if (preg_match('/function\s+' . preg_quote($fn, '/') . '\s*\([^)]*\)[^{]*\{/', $src, $hm, PREG_OFFSET_CAPTURE)) {
            $chunk = substr($src, $hm[0][1], 1200);
            if (str_contains($chunk, 'aa_post()') && str_contains($chunk, 'aa_require_csrf()')) {
                $found = true;
            }
            break;
        }
    }
    if (!$found) {
        $missPost[] = $action;
    }
}
check($missPost === [], 'every mutating action checks POST + CSRF early in its handler', $missPost);

// No raw SQL string interpolation with variables in PDO calls.
$sqlInterp = [];
foreach ($phpFiles as $f) {
    if (!str_starts_with($f, 'backend/')) {
        continue;
    }
    $src = (string) file_get_contents($ROOT . '/' . $f);
    if (preg_match_all('/\b(aa_all|aa_one|aa_exec|aa_val|aa_insert)\s*\(\s*"([^"]*\$[^"]*)"/', $src, $sm)) {
        foreach ($sm[2] as $sql) {
            // The only allowed interpolation is the internal allowlist closure in
            // bootstrap_data.php: table/order come from literal call arguments.
            $stripped = str_replace(['{$table}', '{$order}'], '', $sql);
            if (str_contains($stripped, '$')) {
                $sqlInterp[] = "$f: $sql";
            }
        }
    }
}
check($sqlInterp === [], 'no normally-quoted SQL string with PHP variables passed to PDO helpers', $sqlInterp);

/* -------------------------------------------- 6. Backend safety files */

section('6. Backend configuration and protection files');
$ht = (string) @file_get_contents($ROOT . '/backend/.htaccess');
check(str_contains($ht, 'Require all denied') && str_contains($ht, 'Deny from all'), 'backend/.htaccess denies HTTP access (Apache 2.4 + 2.2)');
$rootApi = (string) @file_get_contents($ROOT . '/api.php');
check(str_contains($rootApi, 'backend/api.php'), 'root api.php delegates to backend/api.php');
$exampleCfg = (string) @file_get_contents($ROOT . '/backend/config.example.php');
check(
    str_contains($exampleCfg, "'user' => 'avengers_app'") && str_contains($exampleCfg, 'change-me')
    && !str_contains($exampleCfg, "'user' => 'root'"),
    'config.example.php uses placeholder credentials, not root'
);
$sessionSrc = (string) @file_get_contents($ROOT . '/backend/lib/session.php');
check(
    str_contains($sessionSrc, "'httponly' => true") && str_contains($sessionSrc, "'samesite'")
    && str_contains($sessionSrc, "'secure'") && str_contains($sessionSrc, 'session_regenerate_id(true)'),
    'session cookie is HttpOnly + SameSite + Secure-aware and regenerated on login'
);
$dbSrc = (string) @file_get_contents($ROOT . '/backend/lib/db.php');
check(
    str_contains($dbSrc, 'PDO::ATTR_EMULATE_PREPARES => false') && str_contains($dbSrc, 'PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION'),
    'PDO uses real prepared statements and exceptions'
);
$authSrc = (string) @file_get_contents($ROOT . '/backend/actions/auth.php');
check(
    str_contains($authSrc, 'password_hash(') && str_contains($authSrc, 'password_verify('),
    'passwords use password_hash() / password_verify()'
);
$gitignore = (string) @file_get_contents($ROOT . '/backend/.gitignore');
check(str_contains($gitignore, 'config.local.php') && str_contains($gitignore, 'storage'), 'backend/.gitignore ignores local config and runtime storage');

/* ------------------------------------------ 7. Schema + migration (DB) */

section('7. Schema + migration 003 + validate_mysql.sql on throwaway DB');
$dbName = 'aa_test_static_' . date('Ymd_His') . '_' . bin2hex(random_bytes(2));
[$code, $out, $err] = mysql_exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
if ($code !== 0) {
    fwrite(STDERR, "Could not create throwaway database: $out $err\n");
    exit(2);
}
[$code, $out, $err] = mysql_file($dbName, $ROOT . '/database/schema.sql');
check($code === 0, 'database/schema.sql imports cleanly', trim($out . ' ' . $err));
if ($code === 0) {
    [, $tables] = mysql_exec('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()', $dbName);
    check(trim($tables) === '22', 'schema.sql creates 22 tables (found ' . trim($tables) . ')');

    [, $checks] = mysql_exec("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'CHECK'", $dbName);
    check(trim($checks) === '8', '8 CHECK constraints present (found ' . trim($checks) . ')');

    // validate_mysql.sql is the B1 harness for schema.sql alone (22 tables + b1_results).
    [$vcode, $vout, $verr] = mysql_file($dbName, $ROOT . '/database/validate_mysql.sql');
    $passRows = preg_match_all('/\tPASS\t/', $vout);
    $failRows = preg_match_all('/\tFAIL\t/', $vout);
    check($vcode === 0 && $passRows === 94 && $failRows === 0, "validate_mysql.sql on schema.sql: 94 PASS / 0 FAIL (exit $vcode, PASS $passRows, FAIL $failRows)", trim($verr));

    // Migration 003 is applied after validation (validate leaves b1_results + fixture rows).
    [$code, $out, $err] = mysql_file($dbName, $ROOT . '/database/migrations/003_b2_platform.sql');
    check($code === 0, 'migration 003 imports cleanly', trim($out . ' ' . $err));
    if ($code === 0) {
        [, $tables2] = mysql_exec("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> 'b1_results'", $dbName);
        check(trim($tables2) === '26', 'schema + migration 003 yields 26 tables (found ' . trim($tables2) . ')');

        [, $names] = mysql_exec("SELECT GROUP_CONCAT(TABLE_NAME ORDER BY TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()", $dbName);
        $have = explode(',', trim($names));
        $need = ['community_requests', 'community_applications', 'password_resets', 'rate_limits'];
        $missing = array_values(array_diff($need, $have));
        check($missing === [], 'migration tables community_requests/applications, password_resets, rate_limits exist', $missing);

        [, $cols] = mysql_exec("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME IN ('account_type','session_version')", $dbName);
        check(trim($cols) === '2', 'users has account_type + session_version columns (found ' . trim($cols) . ')');
    }
}

mysql_exec("DROP DATABASE IF EXISTS `$dbName`");
$dbName = '';

/* -------------------------------------------------------------- summary */

echo "\n==================================================\n";
echo "TOTAL: " . ($PASS + $FAIL) . "  PASSED: $PASS  FAILED: $FAIL\n";
if ($FAIL > 0) {
    echo "FAILED CHECKS:\n";
    foreach ($FAILS as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
exit(0);
