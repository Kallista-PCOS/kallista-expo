<?php
// Suppress HTML error output so API responses stay valid JSON on PHP 8.5+
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// ─── Database Configuration ─────────────────────────────────────────────────
// Reads from Railway environment variables when present, or falls back to local defaults.

$dbUrl = getenv('MYSQL_URL') ?: (getenv('DATABASE_URL') ?: ($_ENV['MYSQL_URL'] ?? $_ENV['DATABASE_URL'] ?? ''));
$parsedUrl = $dbUrl ? parse_url($dbUrl) : [];

define('DB_HOST', getenv('MYSQLHOST') ?: ($_ENV['MYSQLHOST'] ?? ($parsedUrl['host'] ?? 'mysql.railway.internal')));
define('DB_NAME', getenv('MYSQLDATABASE') ?: ($_ENV['MYSQLDATABASE'] ?? (isset($parsedUrl['path']) ? ltrim($parsedUrl['path'], '/') : 'railway')));
define('DB_USER', getenv('MYSQLUSER') ?: ($_ENV['MYSQLUSER'] ?? ($parsedUrl['user'] ?? 'root')));
define('DB_PASS', getenv('MYSQLPASSWORD') ?: ($_ENV['MYSQLPASSWORD'] ?? ($parsedUrl['pass'] ?? '')));
define('DB_PORT', getenv('MYSQLPORT') ?: ($_ENV['MYSQLPORT'] ?? (isset($parsedUrl['port']) ? (string)$parsedUrl['port'] : '3306')));

// ─── API Base URL ───────────────────────────────────────────────────────────
// Must match client.js's API_BASE exactly.
define('API_BASE', 'https://kallista-expo-production.up.railway.app');

// ─── SMTP / Mail Configuration ──────────────────────────────────────────────
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_USER', 'kallista26.6.26@gmail.com');
define('SMTP_PASS', 'ayeghwxvncpucnit');
define('SMTP_FROM_EMAIL', 'kallista26.6.26@gmail.com');
define('SMTP_FROM_NAME', 'Kallista');

// ─── CORS Headers (allow React Native / Expo Go app) ────────────────────────
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

function getDB() {
    try {
        return new PDO(
            'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    } catch (PDOException $e) {
        error_log('DB connection failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'DB connection failed']);
        exit();
    }
}

function respond($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit();
}

function getBody() {
    return json_decode(file_get_contents('php://input'), true) ?? [];
}
