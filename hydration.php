<?php
/**
 * hydration.php
 * -------------
 * Persists daily water intake to `health_logs` and returns supportive
 * PCOS-aware hydration context (non-diagnostic).
 */

require_once 'config.php';
$pdo = getDB();

$action = $_GET['action'] ?? '';
$GOAL_GLASSES = 8;

function fail($message, $code = 400) {
  http_response_code($code);
  echo json_encode(["success" => false, "message" => $message]);
  exit;
}

function buildHydrationInsight(PDO $pdo, int $userId, int $waterCount, int $goal): array {
  $userStmt = $pdo->prepare("SELECT cycle_type, goals FROM users WHERE id = ?");
  $userStmt->execute([$userId]);
  $userRow = $userStmt->fetch() ?: [];
  $cycleType = $userRow['cycle_type'] ?? 'irregular';
  $goalsJson = $userRow['goals'] ?? '';
  $mentionsPcosGoal = stripos($goalsJson, 'PCOS') !== false;

  // Last 7 days average from health_logs
  $histStmt = $pdo->prepare("
    SELECT log_date, water_count
    FROM health_logs
    WHERE user_id = ? AND log_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    ORDER BY log_date DESC
  ");
  $histStmt->execute([$userId]);
  $history = $histStmt->fetchAll();

  $daysLogged = count($history);
  $sumWater = 0;
  $daysAtGoal = 0;
  foreach ($history as $h) {
    $wc = intval($h['water_count']);
    $sumWater += $wc;
    if ($wc >= $goal) $daysAtGoal++;
  }
  $avg7d = $daysLogged > 0 ? round($sumWater / $daysLogged, 1) : $waterCount;

  // Recent symptoms (last 7 days) to give relevant context
  $symStmt = $pdo->prepare("
    SELECT symptoms FROM symptom_logs
    WHERE user_id = ? AND log_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    ORDER BY log_date DESC LIMIT 10
  ");
  $symStmt->execute([$userId]);
  $recentSymptomsText = json_encode($symStmt->fetchAll());
  $hasFatigueOrBloating = (
    stripos($recentSymptomsText, 'Fatigue') !== false ||
    stripos($recentSymptomsText, 'Bloating') !== false ||
    stripos($recentSymptomsText, 'Headache') !== false
  );

  $relation = ($mentionsPcosGoal || $cycleType !== 'regular') ? 'supportive_pcos_context' : 'general_wellness';

  if ($waterCount >= 14) {
    $status = 'very_high';
    $title = 'High intake logged today';
    $message = 'Hydration does not diagnose or cure PCOS. If you are feeling unusually thirsty or urinating very often, mention it to your doctor for routine checks.';
  } elseif ($waterCount >= $goal) {
    $status = 'on_target';
    $title = 'Daily hydration goal met';
    $message = 'Staying hydrated does not directly treat PCOS, but it supports digestion, circulation, and energy alongside your cycle and symptom tracking.';
  } elseif ($hasFatigueOrBloating && $relation === 'supportive_pcos_context') {
    $status = 'below_goal';
    $title = 'Below target — may worsen overlapping symptoms';
    $message = 'Low water intake does not cause PCOS, but dehydration can make fatigue, headaches, or bloating feel heavier. Consider logging how you feel later today.';
  } else {
    $status = 'below_goal';
    $title = 'Below daily target';
    $message = 'Hydration alone will not regulate PCOS cycles, though steady intake is a helpful baseline habit to pair with sleep, nutrition, and clinical advice.';
  }

  return [
    'pcos_relation' => $relation,
    'status' => $status,
    'title' => $title,
    'message' => $message,
    'disclaimer' => 'Informational wellness guidance only; not a medical diagnosis.',
    'avg_7d' => $avg7d,
    'days_at_goal_7d' => $daysAtGoal,
    'history_7d' => $history,
  ];
}

switch ($action) {
  case 'get_today': {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) fail("Missing user_id");

    $stmt = $pdo->prepare("SELECT water_count FROM health_logs WHERE user_id = ? AND log_date = CURDATE()");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    $count = $row ? intval($row['water_count']) : 0;

    respond([
      "success" => true,
      "water_count" => $count,
      "goal" => $GOAL_GLASSES,
      "insight" => buildHydrationInsight($pdo, $userId, $count, $GOAL_GLASSES),
    ]);
    break;
  }

  case 'save': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $count  = intval($input['water_count'] ?? 0);
    if (!$userId) fail("Missing user_id");
    if ($count < 0) $count = 0;
    if ($count > 30) $count = 30;

    $stmt = $pdo->prepare("
      INSERT INTO health_logs (user_id, log_date, water_count)
      VALUES (?, CURDATE(), ?)
      ON DUPLICATE KEY UPDATE water_count = VALUES(water_count)
    ");
    $stmt->execute([$userId, $count]);

    respond([
      "success" => true,
      "water_count" => $count,
      "goal" => $GOAL_GLASSES,
      "insight" => buildHydrationInsight($pdo, $userId, $count, $GOAL_GLASSES),
    ]);
    break;
  }

  default:
    fail("Unknown action", 404);
}