<?php
// ─── Onboarding API — /kallista-api/onboarding.php ──────────────────────────
// Handles:  POST /onboarding.php
//           Body: { user_id, year_of_birth, goals, predictions }

require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'POST required.'], 405);
}

$body = getBody();

$userId      = intval($body['user_id']       ?? 0);
$yearOfBirth = intval($body['year_of_birth'] ?? 0);
$goals       = $body['goals']       ?? [];
$predictions = $body['predictions'] ?? [];

if (!$userId || !$yearOfBirth) {
    respond(['success' => false, 'message' => 'user_id and year_of_birth are required.'], 400);
}

$db   = getDB();
$stmt = $db->prepare(
    'UPDATE users
     SET year_of_birth = ?, goals = ?, predictions = ?
     WHERE id = ?'
);
$stmt->execute([
    $yearOfBirth,
    json_encode($goals),
    json_encode($predictions),
    $userId,
]);

if ($stmt->rowCount() === 0) {
    respond(['success' => false, 'message' => 'User not found.'], 404);
}

respond(['success' => true, 'message' => 'Profile setup data saved.']);
