<?php
/**
 * db_connect.php
 * - PDO connection for MySQL
 * - Uses environment-style constants for easy editing
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        return $pdo;
    } catch (PDOException $e) {
        http_response_code(500);
        // Do not leak credentials/paths. Log details on server.
        error_log('Database connection failed: ' . $e->getMessage());
        echo '<h1>Database connection failed</h1>';
        echo '<p>Please check your DB credentials in <code>includes/config.php</code>.</p>';
        exit;
    }
}


