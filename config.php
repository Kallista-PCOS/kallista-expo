<?php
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
// ─── SMTP Configuration (for password reset emails via PHPMailer) ──────────
// Dedicated sending account (not a personal inbox) — kallista26.6.26@gmail.com
// Requires 2-Step Verification enabled on this account, then an App Password
// created at https://myaccount.google.com/apppasswords — use that 16-character
// app password below, NOT the account's normal login password.

define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_USER', 'kallista26.6.26@gmail.com');    // dedicated sending account
define('SMTP_PASS', 'ayeghwxvncpucnit');           // 16-char Gmail App Password — paste yours here
define('SMTP_FROM_EMAIL', 'kallista26.6.26@gmail.com');
define('SMTP_FROM_NAME', 'Kallista');

// ─── CORS Headers (allow React Native / Expo Go app) ────────────────────────
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json');

// Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// ─── PDO Connection ─────────────────────────────────────────────────────────
function getDB() {
    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        return $pdo;
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'DB connection failed: ' . $e->getMessage()]);
        exit();
    }
}

// ─── Helper: send JSON response ──────────────────────────────────────────────
function respond($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit();
}

// ─── Helper: get request body as array ──────────────────────────────────────
function getBody() {
    return json_decode(file_get_contents('php://input'), true) ?? [];
}
