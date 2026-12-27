<?php
// db.php: shared database connection for the doctor portal.
//
// On Railway, MYSQLHOST / MYSQLPORT / MYSQLUSER / MYSQLPASSWORD / MYSQLDATABASE
// are set automatically, so the doctor portal uses the SAME database as the
// patient app (config.php reads the same variables). Host and port always come
// from the same place. No password is stored in this file.
//
// Without those variables (your own PC with XAMPP) it falls back to local XAMPP.
// This site cannot run on InfinityFree: free hosting blocks connections to a
// remote database, and it would never see the app's bookings anyway.

$host = getenv('MYSQLHOST');
if ($host) {
    $port = getenv('MYSQLPORT') ?: '3306';
    $db   = getenv('MYSQLDATABASE') ?: 'railway';
    $user = getenv('MYSQLUSER') ?: 'root';
    $pass = getenv('MYSQLPASSWORD') ?: '';
} else {
    $host = '127.0.0.1';
    $port = '3306';
    $db   = 'kallista_app';
    $user = 'root';
    $pass = '';
}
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
