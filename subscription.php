<?php
// ─── Subscription API — /subscription.php ───────────────────────────────────
// Rewritten to match the actual payment mechanism in this project:
// mock_checkout.php — a simulated checkout page, not a real payment
// gateway. (An earlier version of this file assumed Curlec/Razorpay-style
// integration; that was wrong for this project and should be deleted if
// you still have it on the server — this file replaces it.)
//
// Handles: GET  ?action=status&user_id=X        → is this user premium?
//          POST ?action=create_subscription      → create a pending payment
//                                                    row, return mock_checkout
//                                                    .php's URL to open
//          POST ?action=cancel                    → immediately unsubscribe
//                                                    (no gateway to call —
//                                                    this is a simulation)

require_once 'config.php';

$db = getDB();

$action = $_GET['action'] ?? (getBody()['action'] ?? '');

/* ── STATUS ──
   A subscription counts as active only while is_subscribed=1 AND
   subscription_end_date hasn't passed (or is null, for safety with older
   rows) — this lets a 1-month mock subscription actually expire. */
if ($action === 'status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $stmt = $db->prepare('SELECT is_subscribed, subscription_end_date FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    $isActive = false;
    if ($row && (int)$row['is_subscribed'] === 1) {
        $isActive = empty($row['subscription_end_date'])
            || strtotime($row['subscription_end_date']) >= time();

        // Self-healing expiry: patient_dashboard.php and doctor.php both
        // read the raw is_subscribed column directly and have no idea
        // about subscription_end_date. Without this, a lapsed 30-day
        // subscription would keep showing as Premium everywhere except
        // this one screen. Flipping the real column here, the moment
        // expiry is detected, keeps every file in the project agreeing
        // on the same answer.
        if (!$isActive) {
            $db->prepare('UPDATE users SET is_subscribed = 0 WHERE id = ?')->execute([$userId]);
        }
    }

    respond([
        'success' => true,
        'is_subscribed' => $isActive,
        'subscription_end_date' => $row['subscription_end_date'] ?? null,
    ]);
}

/* ── CREATE SUBSCRIPTION (starts the mock checkout) ──
   Creates a pending row in subscription_payments, then hands back the
   mock_checkout.php URL (built from the current request's own host, so
   this works whether you're on local XAMPP, a hotspot IP, or any future
   host — no hardcoded domain). */
if ($action === 'create_subscription' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body   = getBody();
    $userId = intval($body['user_id'] ?? 0);
    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $amountCents = 990; // RM9.90 — keep in sync with SubscriptionScreen.js's displayed price

    // Hygiene for repeated subscribe → back-out → re-subscribe cycles:
    // supersede any of THIS user's still-'pending' rows before creating a
    // new one, so abandoned checkouts don't pile up indefinitely. Uses the
    // existing 'failed' enum value (status is ENUM('pending','paid','failed')
    // in the schema — no migration needed). This is not required for
    // correctness — each checkout already carries its own explicit
    // payment_row_id, so an old pending row can never be accidentally
    // confirmed by a new attempt — it just keeps the table from growing
    // unbounded across thousands of cycles.
    $db->prepare(
        "UPDATE subscription_payments SET status = 'failed' WHERE user_id = ? AND status = 'pending'"
    )->execute([$userId]);

    $stmt = $db->prepare(
        "INSERT INTO subscription_payments (user_id, amount_cents, status) VALUES (?, ?, 'pending')"
    );
    $stmt->execute([$userId, $amountCents]);
    $paymentRowId = $db->lastInsertId();

    // FIX: prefer the API_BASE constant (defined in config.php, the exact
    // same value as API_BASE in client.js — e.g.
    // "http://10.25.252.221/kallista-expo/backend") over trying to
    // reconstruct the path from $_SERVER internals, which is fragile and
    // was still producing wrong URLs. If API_BASE genuinely isn't defined
    // anywhere, fall back to the folder-relative guess as a last resort.
    if (defined('API_BASE')) {
        $checkoutBase = API_BASE;
    } else {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $apiDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        $checkoutBase = $scheme . '://' . $host . $apiDir;
    }

    $checkoutUrl = $checkoutBase . '/mock_checkout.php?' . http_build_query([
        'payment_row_id' => $paymentRowId,
        'amount_cents'   => $amountCents,
        'user_id'        => $userId,
        'desc'           => 'Kallista Premium Subscription',
    ]);

    respond(['success' => true, 'checkout_url' => $checkoutUrl]);
}

/* ── CANCEL ──
   This is a simulation, so there's no gateway to call — cancelling just
   flips the flag immediately (a real integration would instead mark
   "cancel at period end" and wait for a webhook, as the old Curlec-based
   version of this file did). */
if ($action === 'cancel' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body   = getBody();
    $userId = intval($body['user_id'] ?? 0);
    if (!$userId) respond(['success' => false, 'message' => 'user_id required.'], 400);

    $db->prepare('UPDATE users SET is_subscribed = 0 WHERE id = ?')->execute([$userId]);

    respond(['success' => true, 'message' => 'Subscription cancelled.']);
}

respond(['success' => false, 'message' => 'Unknown action.'], 400);