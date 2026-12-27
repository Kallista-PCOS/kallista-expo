<?php
/**
 * fetch_appointment_updates.php
 * -------------------------------
 * Doctor-portal-facing endpoint, polled from appointments.php and index.php
 * so new patient booking requests show up live without refreshing.
 */

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (!isset($_SESSION['doctor_id'])) {
    http_response_code(401);
    echo json_encode([
        "error" => "Not logged in",
        "pending" => [],
        "pending_count" => 0,
        "confirmed_count" => 0,
    ]);
    exit;
}

require_once 'db.php';
$doctorId = (int)$_SESSION['doctor_id'];

try {
    $stmt = $pdo->prepare("
        SELECT a.id, a.appointment_date, a.appointment_time, a.reason,
               u.name AS patient_name, u.email AS patient_email
        FROM appointments a
        JOIN users u ON u.id = a.patient_id
        WHERE a.doctor_id = ? AND a.status = 'pending'
        ORDER BY a.appointment_date ASC, a.appointment_time ASC
    ");
    $stmt->execute([$doctorId]);
    $pending = $stmt->fetchAll();

    $conflictStmt = $pdo->prepare("
        SELECT u2.name AS patient_name
        FROM appointments a2
        JOIN users u2 ON u2.id = a2.patient_id
        WHERE a2.doctor_id = ? AND a2.appointment_date = ? AND a2.appointment_time = ?
          AND a2.status = 'confirmed' AND a2.id != ?
        LIMIT 1
    ");

    foreach ($pending as &$p) {
        $p['id'] = (int)$p['id'];
        $conflictStmt->execute([$doctorId, $p['appointment_date'], $p['appointment_time'], $p['id']]);
        $conflict = $conflictStmt->fetch();
        $p['conflict_with'] = $conflict ? $conflict['patient_name'] : null;
    }
    unset($p);

    $confirmedCountStmt = $pdo->prepare("
        SELECT COUNT(*) FROM appointments WHERE doctor_id = ? AND status = 'confirmed'
    ");
    $confirmedCountStmt->execute([$doctorId]);
    $confirmedCount = (int)$confirmedCountStmt->fetchColumn();

    echo json_encode([
        "pending" => $pending,
        "pending_count" => count($pending),
        "confirmed_count" => $confirmedCount,
        "server_time" => date('H:i:s'),
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        "error" => "Failed to fetch appointment updates",
        "pending" => [],
        "pending_count" => 0,
        "confirmed_count" => 0,
    ]);
}