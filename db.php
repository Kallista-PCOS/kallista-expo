<?php
// db.php — shared database connection for the doctor portal.
// Include this instead of repeating the PDO setup in every file.
//
// Uses the SAME Railway MySQL database as the patient app.

$host    = getenv('MYSQLHOST') ?: 'tramway.proxy.rlwy.net';
$db      = getenv('MYSQLDATABASE') ?: 'railway';
$user    = getenv('MYSQLUSER') ?: 'root';
$pass    = getenv('MYSQLPASSWORD') ?: 'uVCMlgUlIZsAbxIJpOixFOqJKqpWYkSA';
$port    = getenv('MYSQLPORT') ?: '36360';
$charset = 'utf8mb4';

try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$db;charset=$charset", $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (\PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}
