<?php
// ─── Medication Reminders API — /kallista-api/medication.php ────────────────
// Handles:  POST /medication.php         → save medication schedule
//           GET  /medication.php?user_id → get current schedule

require_once 'config.php';

$db = getDB();

// ── GET medication schedule ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $stmt = $db->prepare(
        'SELECT med_hour, med_minute, med_frequency, med_second_hour, med_second_minute, med_days
         FROM medication_reminders WHERE user_id = ?'
    );
    $stmt->execute([$userId]);
    $data = $stmt->fetch();

    respond(['success' => true, 'data' => $data ?: null]);
}

// ── POST save medication schedule ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body      = getBody();
    $userId    = intval($body['user_id']       ?? 0);
    $medHour   = intval($body['med_hour']      ?? 7);
    $medMinute = intval($body['med_minute']    ?? 0);
    $medFreq   = $body['med_frequency'] ?? 'Daily';

    $secondHourRaw   = $body['med_second_hour']   ?? null;
    $secondMinuteRaw = $body['med_second_minute'] ?? null;
    $medDaysRaw      = $body['med_days']          ?? null;

    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    // Matches the three options MedsScreens.js actually offers — "Every
    // other day" was never a real option in the UI, and "Specific days"
    // (which is) used to fall through this check and get silently
    // downgraded to "Daily" below.
    $allowed = ['Daily', 'Twice a day', 'Specific days'];
    if (!in_array($medFreq, $allowed)) $medFreq = 'Daily';
    if ($medHour < 0 || $medHour > 23) $medHour = 7;
    if ($medMinute < 0 || $medMinute > 59) $medMinute = 0;

    $secondHour = ($secondHourRaw !== null && $secondHourRaw !== '')
        ? max(0, min(23, intval($secondHourRaw))) : null;
    $secondMinute = ($secondMinuteRaw !== null && $secondMinuteRaw !== '')
        ? max(0, min(59, intval($secondMinuteRaw))) : null;
    $medDays = ($medDaysRaw !== null && trim((string)$medDaysRaw) !== '')
        ? trim($medDaysRaw) : null;

    $stmt = $db->prepare(
        'INSERT INTO medication_reminders
            (user_id, med_hour, med_minute, med_frequency, med_second_hour, med_second_minute, med_days)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
             med_hour          = VALUES(med_hour),
             med_minute        = VALUES(med_minute),
             med_frequency     = VALUES(med_frequency),
             med_second_hour   = VALUES(med_second_hour),
             med_second_minute = VALUES(med_second_minute),
             med_days          = VALUES(med_days)'
    );
    $stmt->execute([$userId, $medHour, $medMinute, $medFreq, $secondHour, $secondMinute, $medDays]);

    respond(['success' => true, 'message' => 'Medication schedule saved.']);
}

respond(['success' => false, 'message' => 'GET or POST required.'], 405);