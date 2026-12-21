<?php
/**
 * distress_history.php
 * ----------------------
 * Patient-app-facing endpoint for distress-screening history and detail.
 * Built as a standalone file (doesn't touch your existing symptoms.php) so
 * the current submission flow keeps working exactly as-is.
 *
 * Uses the shared config.php (PDO, respond(), getBody() helpers) — same
 * pattern as auth.php, appointments.php, patient_dashboard.php.
 *
 * Actions:
 *   GET distress_history.php?action=history&user_id=1&limit=10
 *     → last N screenings (score, band, date) for a trend graph.
 *
 *   GET distress_history.php?action=latest_detail&user_id=1
 *     → the most recent screening WITH its decoded per-question answers,
 *       so "View Full Breakdown" always has real data to show.
 */

require_once 'config.php';

$pdo = getDB();
$action = $_GET['action'] ?? '';

function fail($message, $code = 400) {
  respond(["success" => false, "message" => $message], $code);
}

switch ($action) {

  case 'history': {
    $userId = intval($_GET['user_id'] ?? 0);
    $limit  = max(1, min(50, intval($_GET['limit'] ?? 10)));
    if (!$userId) fail("Missing user_id");

    $stmt = $pdo->prepare("
      SELECT id, screen_date, total_score, risk_level, flagged, logged_at
      FROM distress_screenings
      WHERE user_id = ?
      ORDER BY logged_at ASC
      LIMIT ?
    ");
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();

    respond(["success" => true, "history" => $stmt->fetchAll()]);
    break;
  }

  case 'latest_detail': {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) fail("Missing user_id");

    $stmt = $pdo->prepare("
      SELECT id, screen_date, answers, total_score, risk_level, flagged, logged_at
      FROM distress_screenings
      WHERE user_id = ?
      ORDER BY logged_at DESC
      LIMIT 1
    ");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    if (!$row) {
      respond(["success" => true, "screening" => null]);
      break;
    }

    $row['answers'] = json_decode($row['answers'] ?? '{}', true) ?: [];
    respond(["success" => true, "screening" => $row]);
    break;
  }

  default:
    fail("Unknown action", 404);
}
