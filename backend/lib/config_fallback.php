<?php
/**
 * Configuration loader used when backend/config.php is not present.
 *
 * The final archive ships without backend/config.php (it holds the local
 * development defaults). In that case the example configuration provides
 * the defaults, backend/config.local.php (created by the installer from
 * backend/config.example.php) overrides them, and AA_* environment
 * variables override everything for isolated tests.
 *
 * Nothing secret is stored here.
 */
declare(strict_types=1);

$aaConfig = require dirname(__DIR__) . '/config.example.php';
if (!is_array($aaConfig)) {
    $aaConfig = [];
}

$local = dirname(__DIR__) . '/config.local.php';
if (is_file($local)) {
    $override = require $local;
    if (is_array($override)) {
        $aaConfig = array_replace_recursive($aaConfig, $override);
    }
}

// Optional extra override file (used by isolated test runs and CI).
$extra = getenv('AA_CONFIG_LOCAL');
if ($extra !== false && $extra !== '' && is_file($extra)) {
    $override = require $extra;
    if (is_array($override)) {
        $aaConfig = array_replace_recursive($aaConfig, $override);
    }
}

$envMap = [
    'AA_DB_HOST' => ['db', 'host', 'string'],
    'AA_DB_PORT' => ['db', 'port', 'int'],
    'AA_DB_NAME' => ['db', 'name', 'string'],
    'AA_DB_USER' => ['db', 'user', 'string'],
    'AA_DB_PASS' => ['db', 'pass', 'string'],
    'AA_TIMEZONE' => ['app', 'timezone', 'string'],
    'AA_ENV' => ['app', 'env', 'string'],
    'AA_MAIL_TRANSPORT' => ['mail', 'transport', 'string'],
    'AA_DEV_SHOW_RESET_LINK' => ['security', 'dev_show_reset_link', 'bool'],
    'AA_SESSION_SAVE_PATH' => ['security', 'session_save_path', 'string'],
    'AA_BASE_URL' => ['security', 'base_url', 'string'],
];
foreach ($envMap as $env => [$section, $key, $type]) {
    $value = getenv($env);
    if ($value === false) {
        continue;
    }
    // An explicitly empty password is valid (default XAMPP root has none).
    if ($value === '' && $env !== 'AA_DB_PASS') {
        continue;
    }
    if ($type === 'int') {
        $value = (int) $value;
    } elseif ($type === 'bool') {
        $value = in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }
    $aaConfig[$section][$key] = $value;
}

return $aaConfig;
