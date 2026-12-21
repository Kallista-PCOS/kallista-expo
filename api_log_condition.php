<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");

// Database credentials
$host = "localhost";
$db_name = "kallista_app";
$username = "root";
$password = "";

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    echo json_encode(["status" => "error", "message" => "Database connection failed"]);
    exit;
}

// Read the JSON sent from React
$data = json_decode(file_get_contents("php://input"), true);

if (isset($data['user_id']) && isset($data['mood'])) {
    $userId = $data['user_id'];
    $mood = $data['mood'];
    $today = date('Y-m-d');

    // Interpret the emoji into a text status for the database if you want
    $feedbackMap = [
        '😌' => 'Calm',
        '😐' => 'Neutral',
        '😫' => 'Overwhelmed'
    ];
    $statusText = $feedbackMap[$mood] ?? 'Unknown';

    // Using "ON DUPLICATE KEY UPDATE" so it updates if they change their mind today
    $sql = "INSERT INTO user_conditions (user_id, log_date, mood_emoji, condition_text) 
            VALUES (:uid, :ldate, :mood, :txt)
            ON DUPLICATE KEY UPDATE mood_emoji = :mood, condition_text = :txt";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':uid' => $userId,
        ':ldate' => $today,
        ':mood' => $mood,
        ':txt' => $statusText
    ]);

    echo json_encode([
        "status" => "success", 
        "message" => "Feedback saved",
        "condition" => $statusText
    ]);
} else {
    echo json_encode(["status" => "error", "message" => "Incomplete data"]);
}
?>