<?php
/**
 * patient_dashboard.php
 * ----------------------
 * Patient-app-facing endpoint that powers the "Doctor's Summary" card on the
 * home screen: the doctor's latest clinical note/feedback, a cycle summary
 * (current cycle day, next predicted period, average cycle length & average
 * period duration), and the most recent period/symptom logs.
 *
 * Uses the shared config.php (PDO, respond(), getBody() helpers) — same
 * pattern as auth.php and the rest of the backend.
 *
 * Action:
 *   GET  patient_dashboard.php?action=summary&user_id=1
 *
 * Note on the cycle-length/period-duration math: this is computed directly
 * here from period_logs (distinct logged dates grouped into "episodes" —
 * runs of consecutive calendar days, each treated as one period):
 *   - average period duration = average episode length in days
 *   - average cycle length = average gap between the START of consecutive
 *     episodes
 */

require_once 'config.php';

$pdo = getDB();
$action = $_GET['action'] ?? '';

function fail($message, $code = 400) {
  respond(["success" => false, "message" => $message], $code);
}

function computeCycleSummary($pdo, $userId) {
  $stmt = $pdo->prepare("SELECT DISTINCT period_start FROM period_logs WHERE user_id = ? ORDER BY period_start ASC");
  $stmt->execute([$userId]);
  $dates = array_map(fn($r) => $r['period_start'], $stmt->fetchAll());

  if (empty($dates)) {
    return ["has_data" => false];
  }

  // Group consecutive calendar days into "episodes" (one period each).
  $episodes = [];
  $episodeStart = $dates[0];
  $prev = $dates[0];

  foreach (array_slice($dates, 1) as $d) {
    $gapDays = (strtotime($d) - strtotime($prev)) / 86400;
    if ($gapDays > 1) {
      $episodes[] = ["start" => $episodeStart, "end" => $prev];
      $episodeStart = $d;
    }
    $prev = $d;
  }
  $episodes[] = ["start" => $episodeStart, "end" => $prev];

  // Average period duration (days per episode).
  $durations = array_map(fn($e) => ((strtotime($e['end']) - strtotime($e['start'])) / 86400) + 1, $episodes);
  $avgPeriodDuration = round(array_sum($durations) / count($durations));

  // Average cycle length (gap between episode start dates).
  $cycleLengths = [];
  for ($i = 1; $i < count($episodes); $i++) {
    $cycleLengths[] = (strtotime($episodes[$i]['start']) - strtotime($episodes[$i - 1]['start'])) / 86400;
  }
  $avgCycleLength = count($cycleLengths) > 0 ? round(array_sum($cycleLengths) / count($cycleLengths)) : 28; // fallback until 2+ periods logged

  $lastEpisode = end($episodes);
  $currentCycleDay = floor((strtotime(date('Y-m-d')) - strtotime($lastEpisode['start'])) / 86400) + 1;
  $nextPredictedDate = date('Y-m-d', strtotime($lastEpisode['start'] . " +$avgCycleLength days"));

  return [
    "has_data" => true,
    "current_cycle_day" => (int)$currentCycleDay,
    "next_predicted_date" => $nextPredictedDate,
    "avg_cycle_length" => (int)$avgCycleLength,
    "avg_period_duration" => (int)$avgPeriodDuration,
  ];
}

switch ($action) {

  case 'summary': {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) fail("Missing user_id");

    // Same subscriber-gating rule as appointments.php's list_my — full
    // doctor feedback is a subscriber perk, free users get a preview.
    // Enforced here server-side, not just hidden in the UI, so a free
    // user can't read the full note by inspecting the network response.
    $subStmt = $pdo->prepare("SELECT is_subscribed FROM users WHERE id = ?");
    $subStmt->execute([$userId]);
    $subRow = $subStmt->fetch();
    $isSubscribed = $subRow ? (bool)$subRow['is_subscribed'] : false;

    // --- Doctor's latest feedback / clinical note ---
    $noteStmt = $pdo->prepare("
      SELECT dn.note, dn.updated_at, d.name AS doctor_name
      FROM doctor_notes dn
      LEFT JOIN doctors d ON d.id = dn.doctor_id
      WHERE dn.patient_id = ?
      ORDER BY dn.updated_at DESC
      LIMIT 1
    ");
    $noteStmt->execute([$userId]);
    $doctorFeedback = $noteStmt->fetch() ?: null;

    if ($doctorFeedback) {
      $feedbackPreviewLength = 60;
      $full = $doctorFeedback['note'];
      $preview = mb_strlen($full) > $feedbackPreviewLength
        ? mb_substr($full, 0, $feedbackPreviewLength) . '…'
        : $full;
      $doctorFeedback['note_preview'] = $preview;
      $doctorFeedback['locked'] = !$isSubscribed;
      if (!$isSubscribed) {
        $doctorFeedback['note'] = $preview;
      }
    }

    // --- Cycle summary ---
    $cycleSummary = computeCycleSummary($pdo, $userId);

    // --- Recent period logs (for a short "Log Cycle" history preview) ---
    $periodStmt = $pdo->prepare("
      SELECT period_start, flow_level, notes
      FROM period_logs
      WHERE user_id = ?
      ORDER BY period_start DESC, logged_at DESC
      LIMIT 5
    ");
    $periodStmt->execute([$userId]);
    $recentPeriods = $periodStmt->fetchAll();

    // --- Recent symptom/mood logs ---
    $symptomStmt = $pdo->prepare("
      SELECT log_date, symptoms, mood, notes
      FROM symptom_logs
      WHERE user_id = ?
      ORDER BY logged_at DESC
      LIMIT 5
    ");
    $symptomStmt->execute([$userId]);
    $recentSymptoms = array_map(function ($row) {
      return [
        "log_date" => $row['log_date'],
        "symptoms" => json_decode($row['symptoms'] ?? '[]', true) ?: [],
        "mood"     => json_decode($row['mood'] ?? '[]', true) ?: [],
        "notes"    => $row['notes'],
      ];
    }, $symptomStmt->fetchAll());

    respond([
      "success" => true,
      "doctor_feedback" => $doctorFeedback,
      "is_subscribed" => $isSubscribed,
      "cycle_summary" => $cycleSummary,
      "recent_periods" => $recentPeriods,
      "recent_symptoms" => $recentSymptoms,
    ]);
    break;
  }

  default:
    fail("Unknown action", 404);
}