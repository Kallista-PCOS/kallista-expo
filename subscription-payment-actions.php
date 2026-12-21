<?php
/**
 * subscription.php — additions for real payment via Curlec (Razorpay Malaysia)
 * -----------------------------------------------------------------------
 * Paste these three `case` blocks into your existing switch ($action) in
 * subscription.php, alongside your current 'status'/'subscribe'/'unsubscribe'.
 *
 * You'll need, from your Curlec dashboard (https://dashboard.curlec.com):
 *   - CURLEC_KEY_ID / CURLEC_KEY_SECRET  (Settings > API Keys)
 *   - CURLEC_WEBHOOK_SECRET              (Settings > Webhooks, after you add one)
 *
 * Start in TEST MODE (rzp_test_... keys) until you've confirmed the full
 * flow end-to-end, then switch to live keys.
 */

define('CURLEC_KEY_ID',        'rzp_test_XXXXXXXXXXXX');   // replace
define('CURLEC_KEY_SECRET',    'YOUR_SECRET_KEY');          // replace, keep private
define('CURLEC_WEBHOOK_SECRET','YOUR_WEBHOOK_SECRET');      // replace, from Curlec webhook setup
define('APP_SCHEME',           'kallista');                 // must match app.json "scheme"

// ── action=create_payment ───────────────────────────────────────────────
// Called by the app when the user taps "Subscribe". Creates a Curlec
// Payment Link (a hosted checkout URL supporting FPX/cards/e-wallets) and
// returns it so the app can open it in a browser.
case 'create_payment': {
  $input = getBody();
  $userId = intval($input['user_id'] ?? 0);
  if (!$userId) fail("Missing user_id");

  $userStmt = $pdo->prepare("SELECT COALESCE(NULLIF(name, ''), SUBSTRING_INDEX(email, '@', 1)) AS name, email FROM users WHERE id = ?");
  $userStmt->execute([$userId]);
  $u = $userStmt->fetch();
  if (!$u) fail("User not found", 404);

  // Record a pending payment row so the webhook (below) has something to
  // match the gateway's payment_link id against.
  $insert = $pdo->prepare("INSERT INTO subscription_payments (user_id, amount_cents, status) VALUES (?, 990, 'pending')");
  $insert->execute([$userId]);
  $paymentRowId = $pdo->lastInsertId();

  $ch = curl_init('https://api.curlec.com/v1/payment_links');
  curl_setopt_array($ch, [
    CURLOPT_USERPWD => CURLEC_KEY_ID . ':' . CURLEC_KEY_SECRET,
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode([
      'amount'      => 990, // RM 9.90, in sen — smallest currency unit
      'currency'    => 'MYR',
      'description' => 'Kallista Premium — Monthly',
      'customer'    => ['name' => $u['name'], 'email' => $u['email']],
      'notify'      => ['sms' => false, 'email' => true],
      'reminder_enable' => false,
      // notes travel through to the webhook payload untouched — this is
      // how the webhook knows which user/row to activate.
      'notes' => ['user_id' => strval($userId), 'payment_row_id' => strval($paymentRowId)],
      // Curlec redirects the browser here after checkout. This is a
      // convenience bounce-back only — see the 'return' case below for
      // why it never activates anything by itself.
      'callback_url'    => API_BASE . '/subscription.php?action=return&payment_row_id=' . $paymentRowId,
      'callback_method' => 'get',
    ]),
  ]);
  $response = curl_exec($ch);
  $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $curlErr   = curl_error($ch);
  curl_close($ch);

  if ($curlErr) fail("Could not reach payment provider: $curlErr", 502);

  $data = json_decode($response, true);
  if ($httpCode >= 300 || !isset($data['short_url'])) {
    fail("Could not start payment: " . ($data['error']['description'] ?? 'unknown error'), 500);
  }

  $pdo->prepare("UPDATE subscription_payments SET gateway_payment_link_id = ? WHERE id = ?")
      ->execute([$data['id'], $paymentRowId]);

  respond(["success" => true, "checkout_url" => $data['short_url'], "payment_row_id" => $paymentRowId]);
  break;
}

// ── action=return ────────────────────────────────────────────────────────
// The browser lands here after checkout (success, failure, or the user
// backing out). This ONLY bounces the user back into the app via a deep
// link — it must never flip is_subscribed itself, since these query
// params arrive from the user's own browser and could be replayed or
// forged. Only the signed webhook below is trusted for that.
case 'return': {
  $paymentRowId = intval($_GET['payment_row_id'] ?? 0);
  $status = $_GET['razorpay_payment_link_status'] ?? 'unknown';
  header('Location: ' . APP_SCHEME . '://payment-return?status=' . urlencode($status) . '&payment_row_id=' . $paymentRowId);
  exit;
}

// ── action=webhook ───────────────────────────────────────────────────────
// Curlec calls this directly, server-to-server, signed with your webhook
// secret. This is the ONLY code path that activates a subscription.
// Register this URL (https://yourdomain.com/subscription.php?action=webhook)
// in the Curlec dashboard under Settings > Webhooks, subscribed to the
// "payment_link.paid" event.
case 'webhook': {
  $payload   = file_get_contents('php://input');
  $signature = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';
  $expected  = hash_hmac('sha256', $payload, CURLEC_WEBHOOK_SECRET);

  if (!hash_equals($expected, $signature)) fail("Invalid signature", 401);

  $event = json_decode($payload, true);
  if (($event['event'] ?? '') === 'payment_link.paid') {
    $entity      = $event['payload']['payment_link']['entity'] ?? [];
    $linkId      = $entity['id'] ?? null;
    $paidUserId  = intval($entity['notes']['user_id'] ?? 0);

    if ($linkId && $paidUserId) {
      $pdo->prepare("UPDATE subscription_payments SET status = 'paid', paid_at = NOW() WHERE gateway_payment_link_id = ?")
          ->execute([$linkId]);
      $pdo->prepare("UPDATE users SET is_subscribed = 1 WHERE id = ?")
          ->execute([$paidUserId]);
    }
  }

  // Curlec expects a 200 response to know the webhook was received —
  // without this it will keep retrying the same event.
  respond(["success" => true]);
  break;
}
