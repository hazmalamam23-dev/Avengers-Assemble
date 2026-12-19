<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/session.php';
require_once __DIR__ . '/lib/permissions.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/mailer.php';
require_once __DIR__ . '/lib/bootstrap_data.php';

date_default_timezone_set(aa_config()['app']['timezone'] ?? 'UTC');
aa_session_start();
