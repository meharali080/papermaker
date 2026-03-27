<?php
/**
 * config.php (single-file configuration)
 *
 * cPanel setup:
 * - Edit the DB_* values below to match your hosting database.
 * - Set PM_ENV to 'production' on live hosting.
 *
 * Security:
 * - Keep this file outside public repos if it contains real credentials.
 */
declare(strict_types=1);

// Environment: 'production' or 'development'
if (!defined('PM_ENV')) {
    define('PM_ENV', (string)(getenv('PM_ENV') ?: 'production'));
}

// Database settings (edit on cPanel)
if (!defined('DB_HOST')) define('DB_HOST', (string)(getenv('DB_HOST') ?: 'localhost'));
if (!defined('DB_NAME')) define('DB_NAME', (string)(getenv('DB_NAME') ?: 'papermaker'));
if (!defined('DB_USER')) define('DB_USER', (string)(getenv('DB_USER') ?: 'root'));
if (!defined('DB_PASS')) define('DB_PASS', (string)(getenv('DB_PASS') ?: ''));
if (!defined('DB_CHARSET')) define('DB_CHARSET', (string)(getenv('DB_CHARSET') ?: 'utf8mb4'));

// Error handling defaults
if (PM_ENV === 'production') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '1');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);
}

