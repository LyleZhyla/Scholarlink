<?php

$db_env = is_file(__DIR__ . '/../.env') ? (@parse_ini_file(__DIR__ . '/../.env') ?: []) : [];
$host = trim((string) ($db_env['DB_HOST'] ?? getenv('DB_HOST') ?: '127.0.0.1')); // '127.0.0.1' avoids Windows named pipe & Linux socket differences
$db   = trim((string) ($db_env['DB_NAME'] ?? getenv('DB_NAME') ?: 'scholarlink_db'));
$user = trim((string) ($db_env['DB_USER'] ?? getenv('DB_USER') ?: 'root'));
$pass = (string) ($db_env['DB_PASSWORD'] ?? (getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : ''));
$port = (int) ($db_env['DB_PORT'] ?? getenv('DB_PORT') ?: 3306);

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        // Emulation must stay on: many queries reuse a named placeholder (e.g. :search twice),
        // which native prepares reject with SQLSTATE[HY093]
        PDO::ATTR_EMULATE_PREPARES   => true,
    ]);
} catch (PDOException $e) {
    error_log('Database Connection Failed: ' . $e->getMessage());
    http_response_code(500);
    die('Database connection failed. Please contact the system administrator.');
}

// One clock everywhere: Philippine time for PHP and the database, whatever the server is set to.
// (XAMPP's PHP defaults to Europe/Berlin, 7 hours behind, which made "x ago" and date checks wrong.)
date_default_timezone_set('Asia/Manila');
$pdo->exec("SET time_zone = '+08:00'");

// Every activity goes to the audit trail
require_once __DIR__ . '/audit.php';
auditTrackRequest($pdo);

// Super Admin → Security settings; signs out inactive users on every page and action
require_once __DIR__ . '/security_settings.php';
require_once __DIR__ . '/flash.php';   // flashHtml(): messages after an action, printed safely
enforceSessionTimeout($pdo);
// Refuses a signed-in user's POST that lacks the session's security token (forged cross-site requests)
enforceCsrf($pdo);