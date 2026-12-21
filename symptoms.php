<?php
// ─── Symptom Log API — /kallista-api/symptoms.php ───────────────────────────
// Handles:  POST /symptoms.php                          → save symptoms & mood
//           GET  /symptoms.php?user_id                  → get today's symptom log
//           POST /symptoms.php?action=distress_screen    → score PCOS distress screen
//           GET  /symptoms.php?action=distress_screen&user_id → get latest screen result

require_once 'config.php';

$db     = getDB();
$action = $_GET['action'] ?? '';

// ════════════════════════════════════════════════════════════════════════════
//  PCOS-related distress screening
// ════════════════════════════════════════════════════════════════════════════
//
//  IMPORTANT — what this is and isn't:
//  This is a short, custom self-report checklist about the emotional burden
//  of living with PCOS (body image, mood swings, fatigue-related distress,
//  anxiety about fertility/health, social withdrawal, etc). It is NOT a
//  validated clinical instrument like the PHQ-9 or GAD-7, and the output
//  is a wellness indicator, not a diagnosis. Every response from this
//  endpoint says so explicitly, and the app-side UI must surface that
//  disclaimer to the user, not just log it server-side.
//
//  Each question is answered 0-3 (Never / Sometimes / Often / Nearly every
//  day), mirroring the response style of standard mental health screeners
//  so the scale feels familiar, without claiming their validation.

// The 7 screening items (each answered 0-3: Never / Sometimes / Often / Nearly every day)
$DISTRESS_QUESTIONS = [
    'body_image'         => 'Felt distressed about changes to your body (weight, hair growth, skin, acne)',
    'mood_swings'        => 'Had mood swings that felt hard to control',
    'fatigue_burden'     => 'Felt drained or hopeless because of low energy or fatigue',
    'fertility_anxiety'  => 'Felt anxious or worried about fertility or future pregnancy',
    'social_withdrawal'  => 'Avoided social situations because of how you were feeling physically or emotionally',
    'sleep_disruption'   => 'Had trouble sleeping because of racing thoughts or physical discomfort',
    'self_worth'         => 'Felt that PCOS was affecting how you see yourself or your self-worth',
];

// Item-level "high concern" rule: if the user reports any single item at the
// most severe level (3 = "nearly every day"), the risk level is lifted at
// least one band, even if the total score alone would land lower. This
// avoids one acute problem area being diluted/hidden by mild scores elsewhere.

function scoreDistressScreen($answers, $questionKeys) {
    $total   = 0;
    $flagged = false;

    foreach ($questionKeys as $key) {
        $val = intval($answers[$key] ?? 0);
        $val = max(0, min(3, $val)); // clamp to valid 0-3 range
        $total += $val;
        if ($val >= 3) $flagged = true;
    }

    $maxScore = count($questionKeys) * 3; // 21 with 7 questions

    // Score bands (out of 21): roughly even quartiles, mirroring the
    // "minimal / mild / moderate / high" language used by familiar
    // self-report screeners, recalibrated for this custom question set.
    if ($total <= 5) {
        $riskLevel = 'minimal';
    } elseif ($total <= 10) {
        $riskLevel = 'mild';
    } elseif ($total <= 15) {
        $riskLevel = 'moderate';
    } else {
        $riskLevel = 'high';
    }

    // A single severely-rated item always lifts the floor to at least
    // "moderate" — total score alone can mask one acute problem area.
    if ($flagged && $riskLevel === 'minimal') $riskLevel = 'mild';
    if ($flagged && $riskLevel === 'mild')    $riskLevel = 'moderate';

    return [
        'total_score' => $total,
        'max_score'   => $maxScore,
        'risk_level'  => $riskLevel,
        'flagged'     => $flagged,
    ];
}

function distressLevelCopy($riskLevel) {
    $copy = [
        'minimal'  => 'Your answers suggest PCOS isn\'t weighing heavily on your day-to-day right now. Keep checking in with yourself regularly.',
        'mild'     => 'Your answers suggest some emotional strain from PCOS symptoms. Self-care, tracking patterns, and talking to someone you trust can help.',
        'moderate' => 'Your answers suggest PCOS is having a noticeable impact on your wellbeing. Consider talking to a doctor or counselor about how you\'ve been feeling.',
        'high'     => 'Your answers suggest you may be carrying a significant emotional burden right now. Please consider reaching out to a healthcare provider or mental health professional soon.',
    ];
    return $copy[$riskLevel] ?? '';
}

// ── POST: submit & score a distress screening ────────────────────────────────
if ($action === 'distress_screen' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body    = getBody();
    $userId  = intval($body['user_id'] ?? 0);
    $answers = $body['answers'] ?? [];
    $screenDate = $body['screen_date'] ?? date('Y-m-d');

    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);
    if (!is_array($answers) || count($answers) === 0) {
        respond(['success' => false, 'message' => 'answers are required.'], 400);
    }

    $questionKeys = array_keys($GLOBALS['DISTRESS_QUESTIONS']);
    $result = scoreDistressScreen($answers, $questionKeys);

    $stmt = $db->prepare(
        'INSERT INTO distress_screenings (user_id, screen_date, answers, total_score, risk_level, flagged)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
             answers      = VALUES(answers),
             total_score  = VALUES(total_score),
             risk_level   = VALUES(risk_level),
             flagged      = VALUES(flagged),
             logged_at    = CURRENT_TIMESTAMP'
    );
    $stmt->execute([
        $userId,
        $screenDate,
        json_encode($answers),
        $result['total_score'],
        $result['risk_level'],
        $result['flagged'] ? 1 : 0,
    ]);

    respond([
        'success'     => true,
        'message'     => 'Screening saved.',
        'total_score' => $result['total_score'],
        'max_score'   => $result['max_score'],
        'risk_level'  => $result['risk_level'],
        'flagged'     => $result['flagged'],
        'summary'     => distressLevelCopy($result['risk_level']),
        'disclaimer'  => 'This is a self-report wellness check, not a clinical diagnosis. If you are in crisis or thinking about harming yourself, please contact a local crisis line or emergency services right away.',
    ]);
}

// ── GET: latest distress screening result for a user ─────────────────────────
if ($action === 'distress_screen' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $stmt = $db->prepare(
        'SELECT screen_date, answers, total_score, risk_level, flagged, logged_at
         FROM distress_screenings
         WHERE user_id = ?
         ORDER BY screen_date DESC
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    if ($row) {
        $row['answers'] = json_decode($row['answers'], true);
        $row['summary']  = distressLevelCopy($row['risk_level']);
    }

    respond([
        'success'    => true,
        'data'       => $row ?: null,
        'questions'  => $GLOBALS['DISTRESS_QUESTIONS'],
        'disclaimer' => 'This is a self-report wellness check, not a clinical diagnosis. If you are in crisis or thinking about harming yourself, please contact a local crisis line or emergency services right away.',
    ]);
}

// ════════════════════════════════════════════════════════════════════════════
//  Existing symptom log endpoints (unchanged)
// ════════════════════════════════════════════════════════════════════════════

// ── GET today's symptom log ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === '') {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $stmt = $db->prepare(
        'SELECT symptoms, mood, notes, log_date
         FROM symptom_logs
         WHERE user_id = ? AND log_date = CURDATE()
         ORDER BY logged_at DESC
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $log = $stmt->fetch();

    if ($log) {
        $log['symptoms'] = json_decode($log['symptoms'], true);
        $log['mood']     = json_decode($log['mood'],     true);
    }

    respond(['success' => true, 'data' => $log ?: null]);
}

// ── POST save symptom log ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === '') {
    $body     = getBody();
    $userId   = intval($body['user_id'] ?? 0);
    $symptoms = $body['symptoms'] ?? [];
    $mood     = $body['mood']     ?? [];
    $notes    = $body['notes']    ?? '';
    $logDate  = $body['log_date'] ?? date('Y-m-d');

    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $stmt = $db->prepare(
        'INSERT INTO symptom_logs (user_id, log_date, symptoms, mood, notes)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
             symptoms  = VALUES(symptoms),
             mood      = VALUES(mood),
             notes     = VALUES(notes),
             logged_at = CURRENT_TIMESTAMP'
    );
    $stmt->execute([
        $userId,
        $logDate,
        json_encode($symptoms),
        json_encode($mood),
        $notes,
    ]);

    respond(['success' => true, 'message' => 'Symptoms saved.']);
}

respond(['success' => false, 'message' => 'GET or POST required.'], 405);