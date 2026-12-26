<?php
/**
 * appointments.php (patient mobile app API)
 * -------------------------------------------
 */

require_once 'config.php';
$pdo = getDB();
$pdo->exec("SET time_zone = '+08:00'");

$action = $_GET['action'] ?? '';

function fail($message, $code = 400) {
  http_response_code($code);
  echo json_encode(["success" => false, "message" => $message]);
  exit;
}

// NOTE: getBody() was removed from here because it's already defined in config.php

switch ($action) {

  // ── Booking flow (BookAppointmentScreen.js) ──────────────────────────

  case 'list_doctors': {
    $stmt = $pdo->query("SELECT id, name, specialization, hospital FROM doctors ORDER BY name ASC");
    echo json_encode(["success" => true, "doctors" => $stmt->fetchAll()]);
    break;
  }

  case 'list_doctor_availability': {
    $doctorId = intval($_GET['doctor_id'] ?? 0);
    if (!$doctorId) fail("Missing doctor_id");

    $stmt = $pdo->prepare("
      SELECT id, unavailable_date, start_time, end_time, reason
      FROM doctor_unavailability
      WHERE doctor_id = ? AND unavailable_date >= CURDATE()
      ORDER BY unavailable_date ASC, start_time ASC
    ");
    $stmt->execute([$doctorId]);
    echo json_encode(["success" => true, "unavailability" => $stmt->fetchAll()]);
    break;
  }

  case 'request': {
    $input = getBody();
    $userId   = intval($input['user_id'] ?? 0);
    $doctorId = intval($input['doctor_id'] ?? 0);
    $date     = $input['appointment_date'] ?? '';
    $time     = $input['appointment_time'] ?? '';
    $reason   = trim($input['reason'] ?? '');

    if (!$userId || !$doctorId || !$date || !$time) fail("Missing required fields");

    $blockStmt = $pdo->prepare("
      SELECT start_time, end_time FROM doctor_unavailability
      WHERE doctor_id = ? AND unavailable_date = ?
    ");
    $blockStmt->execute([$doctorId, $date]);
    foreach ($blockStmt->fetchAll() as $b) {
      $wholeDay = $b['start_time'] === null || $b['end_time'] === null;
      if ($wholeDay || ($time >= $b['start_time'] && $time < $b['end_time'])) {
        fail("That doctor is unavailable at this date/time. Please choose another.");
      }
    }

    $stmt = $pdo->prepare("
      INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, reason, status)
      VALUES (?, ?, ?, ?, ?, 'pending')
    ");
    $stmt->execute([$userId, $doctorId, $date, $time, $reason ?: null]);

    echo json_encode(["success" => true, "appointment_id" => (int)$pdo->lastInsertId()]);
    break;
  }

  // ── Viewing flow (MyAppointmentsScreen.js) ────────────────────────────

  case 'list_my': {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) fail("Missing user_id");

    $subStmt = $pdo->prepare("SELECT is_subscribed FROM users WHERE id = ?");
    $subStmt->execute([$userId]);
    $isSubscribed = !!intval($subStmt->fetchColumn());

    $stmt = $pdo->prepare("
      SELECT
        a.id, a.appointment_date, a.appointment_time, a.reason, a.status,
        a.doctor_response_note, a.updated_at,
        a.feedback_summary, a.visit_feedback, a.feedback_audience_tags, a.feedback_given_at,
        d.name AS doctor_name, d.specialization, d.hospital
      FROM appointments a
      JOIN doctors d ON d.id = a.doctor_id
      WHERE a.patient_id = ?
      ORDER BY
        FIELD(a.status, 'pending', 'confirmed', 'completed', 'declined', 'cancelled'),
        a.appointment_date DESC, a.appointment_time DESC
    ");
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();

    $appointments = array_map(function ($a) use ($isSubscribed) {
      $hasDetail = !empty($a['visit_feedback']);
      return [
        "id" => (int)$a['id'],
        "appointment_date" => $a['appointment_date'],
        "appointment_time" => $a['appointment_time'],
        "reason" => $a['reason'],
        "status" => $a['status'],
        "doctor_response_note" => $a['doctor_response_note'],
        "updated_at" => $a['updated_at'],
        "doctor_name" => $a['doctor_name'],
        "specialization" => $a['specialization'],
        "hospital" => $a['hospital'],
        "feedback_summary" => $a['feedback_summary'],
        "visit_feedback" => ($isSubscribed && $hasDetail) ? $a['visit_feedback'] : null,
        "feedback_locked" => $hasDetail && !$isSubscribed,
        "feedback_tags" => ($isSubscribed && $a['feedback_audience_tags'])
          ? explode(',', $a['feedback_audience_tags'])
          : [],
        "feedback_given_at" => $a['feedback_given_at'],
      ];
    }, $rows);

    echo json_encode(["success" => true, "appointments" => $appointments, "is_subscribed" => $isSubscribed]);
    break;
  }

  case 'cancel': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $apptId = intval($input['appointment_id'] ?? 0);
    if (!$userId || !$apptId) fail("Missing user_id or appointment_id");

    $stmt = $pdo->prepare("
      UPDATE appointments
      SET status = 'cancelled'
      WHERE id = ? AND patient_id = ? AND status IN ('pending','confirmed')
    ");
    $stmt->execute([$apptId, $userId]);

    if ($stmt->rowCount() === 0) fail("Could not cancel — appointment not found or already past that stage.");

    echo json_encode(["success" => true]);
    break;
  }

  default:
    fail("Unknown action", 404);
}
