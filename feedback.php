<?php
// ─── Patient Feedback API — /feedback.php ───────────────────────────────────
// Read-only, patient-facing view of doctor_notes — the full feedback
// history list. Same subscriber gating rule as appointments.php's list_my
// and patient_dashboard.php's summary: free users get a preview of each
// note and no meal plan recommendation; subscribers get both in full.
// Enforced here server-side so a free user can't read the full text or
// recommendation by inspecting the network response.

require_once 'config.php';

$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $subStmt = $db->prepare('SELECT is_subscribed FROM users WHERE id = ?');
    $subStmt->execute([$userId]);
    $subRow = $subStmt->fetch();
    $isSubscribed = $subRow ? (bool)$subRow['is_subscribed'] : false;

    $stmt = $db->prepare(
        'SELECT dn.note, dn.recommended_meal_plan, dn.updated_at, d.name AS doctor_name
         FROM doctor_notes dn
         LEFT JOIN doctors d ON d.id = dn.doctor_id
         WHERE dn.patient_id = ?
         ORDER BY dn.updated_at DESC'
    );
    $stmt->execute([$userId]);
    $feedback = $stmt->fetchAll();

    $previewLength = 60;
    foreach ($feedback as &$f) {
        $full = $f['note'] ?? '';
        $preview = mb_strlen($full) > $previewLength
            ? mb_substr($full, 0, $previewLength) . '…'
            : $full;
        $f['note_preview'] = $preview;
        $f['locked'] = !$isSubscribed;

        if (!$isSubscribed) {
            $f['note'] = $preview;
            // The doctor's suggested meal plan is a premium perk on its own —
            // free users see that one exists, not what it says.
            $f['recommended_meal_plan'] = $f['recommended_meal_plan'] ? '(Subscribe to view)' : null;
        }
    }
    unset($f);

    respond(['success' => true, 'feedback' => $feedback, 'is_subscribed' => $isSubscribed]);
}

respond(['success' => false, 'message' => 'GET required.'], 405);