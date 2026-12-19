<?php
/**
 * Avengers Assemble — example configuration.
 *
 * Copy this file to backend/config.local.php and edit it. config.local.php is
 * ignored by git and MUST NOT be shipped in the final archive.
 *
 * Environment variables override every value below (AA_DB_HOST, AA_DB_NAME,
 * AA_DB_USER, AA_DB_PASS, AA_DB_PORT, AA_TIMEZONE, AA_ENV, AA_MAIL_TRANSPORT,
 * AA_DEV_SHOW_RESET_LINK, AA_SESSION_SAVE_PATH, AA_BASE_URL, AA_CONFIG_LOCAL).
 */

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'avengers_assemble',
        'user' => 'avengers_app',       // do NOT use root in production
        'pass' => 'change-me',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        // Dates for the six Infinity Stone stages are evaluated in this zone.
        'timezone' => 'UTC',
        // "development" enables the clearly-labelled dev mailer and optional
        // reset-link echo. "production" requires a real SMTP transport.
        'env' => 'production',
        'name' => 'Avengers Assemble',
    ],
    'mail' => [
        // "dev" writes messages to backend/storage/mail/ and sends nothing.
        // "smtp" uses the settings below.
        'transport' => 'dev',
        'from' => 'no-reply@example.invalid',
        'smtp_host' => '',
        'smtp_port' => 587,
        'smtp_user' => '',
        'smtp_pass' => '',
        'smtp_secure' => 'tls',
    ],
    'security' => [
        'session_name' => 'AA_SESSION',
        // Set true automatically on HTTPS; force true in production.
        'cookie_secure' => null,
        'cookie_samesite' => 'Lax',
        'session_lifetime' => 60 * 60 * 8,
        // Development only: include the reset link in the API response.
        'dev_show_reset_link' => false,
        // Absolute base URL used in password-reset emails. Empty = derive.
        'base_url' => '',
    ],
];
