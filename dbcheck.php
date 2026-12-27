<?php
// dbcheck.php: TEMPORARY diagnostic. Delete it from the repo when finished.
header('Content-Type: text/plain; charset=utf-8');

$names = ['MYSQLHOST', 'MYSQLPORT', 'MYSQLDATABASE', 'MYSQLUSER', 'MYSQLPASSWORD', 'MYSQL_URL', 'MYSQL_PUBLIC_URL'];
echo "Railway variables seen by this service:\n";
foreach ($names as $n) {
    $v = getenv($n);
    if ($v === false || $v === '') { echo "  $n = (NOT SET)\n"; continue; }
    $secret = in_array($n, ['MYSQLPASSWORD', 'MYSQL_URL', 'MYSQL_PUBLIC_URL'], true);
    echo "  $n = " . ($secret ? '(set, hidden)' : $v) . "\n";
}

$host = getenv('MYSQLHOST');
echo "\n";
if ($host) {
    $port = getenv('MYSQLPORT') ?: '3306';
    $db   = getenv('MYSQLDATABASE') ?: 'railway';
    $user = getenv('MYSQLUSER') ?: 'root';
    $pass = getenv('MYSQLPASSWORD') ?: '';
    echo "db.php will use: $host:$port  database=$db  user=$user\n";
} else {
    $host = '127.0.0.1'; $port = '3306'; $db = 'kallista_app'; $user = 'root'; $pass = '';
    echo "MYSQLHOST is not set, so db.php would fall back to local XAMPP ($host:$port). That cannot work on Railway.\n";
}

echo "\nTrying to connect...\n";
try {
    $pdo = new PDO("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    echo "CONNECTED.\n";
    foreach (['users', 'doctors', 'appointments'] as $t) {
        try { echo "  $t: " . $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() . " rows\n"; }
        catch (Throwable $e) { echo "  $t: table not found\n"; }
    }
} catch (Throwable $e) {
    echo "FAILED: " . $e->getMessage() . "\n";
}
