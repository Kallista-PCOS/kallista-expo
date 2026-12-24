<?php
// Adds users.age and users.cycle_type if missing. Runs before each deploy.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

$pdo = new PDO(
    sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        getenv('MYSQLHOST') ?: 'mysql.railway.internal',
        getenv('MYSQLPORT') ?: '3306',
        getenv('MYSQLDATABASE') ?: 'railway'
    ),
    getenv('MYSQLUSER') ?: 'root',
    getenv('MYSQLPASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

function userColumns(PDO $pdo): array {
    $rows = $pdo->query(
        "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' ORDER BY ORDINAL_POSITION"
    )->fetchAll(PDO::FETCH_ASSOC);
    $columns = [];
    foreach ($rows as $row) {
        $columns[$row['COLUMN_NAME']] = $row['COLUMN_TYPE'] . ($row['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL');
    }
    return $columns;
}

function describe(array $columns): string {
    return implode(', ', array_map(fn($name, $type) => "$name $type", array_keys($columns), $columns));
}

$columns = userColumns($pdo);
if (!$columns) {
    fwrite(STDERR, "users table not found\n");
    exit(1);
}
echo 'users columns before: ' . describe($columns) . "\n";

foreach (['age' => 'INT NULL', 'cycle_type' => 'VARCHAR(20) NULL'] as $name => $definition) {
    if (isset($columns[$name])) {
        echo "$name already exists, left unchanged\n";
        continue;
    }
    $pdo->exec("ALTER TABLE users ADD COLUMN $name $definition");
    echo "$name added\n";
}

echo 'users columns after: ' . describe(userColumns($pdo)) . "\n";
