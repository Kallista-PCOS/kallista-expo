<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");

// Database details
$host = "localhost";
$db   = "kallista_app";
$user = "root";
$pass = "";

try {
    $conn = new PDO("mysql:host=$host;dbname=$db", $user, $pass);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    die(json_encode(["error" => "Connection failed"]));
}

// Get JSON data from the React frontend
$data = json_decode(file_get_contents("php://input"), true);

if (isset($data['user_id']) && isset($data['mood'])) {
    $userId = $data['user_id'];
    $mood   = $data['mood'];
    $date   = date('Y-m-d');

    // "Upsert" logic: Update if already logged today, otherwise Insert new.
    $sql = "INSERT INTO health_logs (user_id, log_date, mood_emoji) 
            VALUES (:uid, :ldate, :mood)
            ON DUPLICATE KEY UPDATE mood_emoji = :mood";

    $stmt = $conn->prepare($sql);
    $stmt->execute([
        ':uid'   => $userId,
        ':ldate' => $date,
        ':mood'  => $mood
    ]);

    echo json_encode(["status" => "success", "feedback" => "Condition $mood logged for today!"]);
} else {
    echo json_encode(["status" => "error", "message" => "Data incomplete"]);
}
?>