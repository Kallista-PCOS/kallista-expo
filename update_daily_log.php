<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

$host = "localhost";
$db   = "kallista_app";
$user = "root";
$pass = "";

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo json_encode(["error" => "Connection failed"]);
    exit;
}

// Get the JSON data from React
$data = json_decode(file_get_contents("php://input"), true);

if (isset($data['user_id'])) {
    $userId  = $data['user_id'];
    $water   = $data['waterCount'] ?? 0;
    $mood    = $data['selectedMood'] ?? null;
    $status  = $data['mindfulStatus'] ?? 'idle';
    $today   = date('Y-m-d');

    // INSERT or UPDATE if the user/date combination already exists
    $sql = "INSERT INTO daily_logs (user_id, log_date, water_count, mood_emoji, mindful_status) 
            VALUES (:uid, :ldate, :water, :mood, :mstatus)
            ON DUPLICATE KEY UPDATE 
            water_count = :water, 
            mood_emoji = :mood, 
            mindful_status = :mstatus";

    $stmt = $pdo->prepare($sql);
    $success = $stmt->execute([
        ':uid'     => $userId,
        ':ldate'   => $today,
        ':water'   => $water,
        ':mood'    => $mood,
        ':mstatus' => $status
    ]);

    echo json_encode(["status" => "success", "message" => "Condition logged"]);
} else {
    echo json_encode(["status" => "error", "message" => "User ID missing"]);
}
?>