<?php
// fetch_live_updates.php
session_start();
header('Content-Type: application/json');

// Only a logged-in doctor may read patient logs.
if (!isset($_SESSION['doctor_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Not logged in']);
    exit;
}

require_once 'db.php';
require_once 'cycle_utils.php';

$patient_id = isset($_GET['patient_id']) ? intval($_GET['patient_id']) : 0;

if ($patient_id <= 0) {
    echo json_encode(['periods' => [], 'symptoms' => [], 'cycle_summary' => null]);
    exit;
}

$perStmt = $pdo->prepare("SELECT id, period_start, flow_level, notes FROM period_logs WHERE user_id = ? ORDER BY period_start DESC LIMIT 10");
$perStmt->execute([$patient_id]);
$periods = $perStmt->fetchAll();

$symStmt = $pdo->prepare("SELECT id, log_date, symptoms, mood, notes FROM symptom_logs WHERE user_id = ? ORDER BY log_date DESC LIMIT 10");
$symStmt->execute([$patient_id]);
$symptoms = $symStmt->fetchAll();

foreach ($symptoms as &$log) {
    $log['s_decoded'] = json_decode($log['symptoms'] ?? '[]', true) ?: [];
    $log['m_decoded'] = json_decode($log['mood'] ?? '[]', true) ?: [];
    unset($log['symptoms'], $log['mood']);
}

$cycle_summary = computeCycleSummary($pdo, $patient_id);

echo json_encode([
    'periods' => $periods,
    'symptoms' => $symptoms,
    'cycle_summary' => $cycle_summary,
]);
