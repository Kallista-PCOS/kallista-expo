<?php
// ─── Period Log API — /kallista-api/period.php ──────────────────────────────
// Handles:  POST /period.php         → save a period log
//           GET  /period.php?user_id → get latest period log

require_once 'config.php';

$db = getDB();

// ── GET latest period log ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $stmt = $db->prepare(
        'SELECT period_start, flow_level, notes, logged_at
         FROM period_logs
         WHERE user_id = ?
         ORDER BY period_start DESC
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $log = $stmt->fetch();

    respond(['success' => true, 'data' => $log ?: null]);
}

// ── POST save period log ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body        = getBody();
    $userId      = intval($body['user_id']      ?? 0);
    $periodStart = $body['period_start'] ?? date('Y-m-d');
    $flowLevel   = $body['flow_level']   ?? 'Medium';
    $notes       = $body['notes']        ?? '';

    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $allowed = ['Light', 'Medium', 'Heavy', 'Spotting'];
    if (!in_array($flowLevel, $allowed)) $flowLevel = 'Medium';

    $stmt = $db->prepare(
        'INSERT INTO period_logs (user_id, period_start, flow_level, notes)
         VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$userId, $periodStart, $flowLevel, $notes]);

    respond(['success' => true, 'message' => 'Period log saved.', 'id' => $db->lastInsertId()]);
}

respond(['success' => false, 'message' => 'GET or POST required.'], 405);
