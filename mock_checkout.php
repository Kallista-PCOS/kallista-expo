<?php
// mock_checkout.php
// FIX: this previously required 'db_connection.php', which doesn't exist
// anywhere else in this project — every other backend file uses config.php
// + getDB(). That mismatch was very likely why loading this page 404'd/
// errored before it could even render.
require_once 'config.php';

// config.php unconditionally sets Content-Type: application/json for
// every file that includes it — correct for the JSON API endpoints, but
// wrong here, since this page outputs a real HTML checkout page. Without
// this override, browsers receive HTML content labeled as JSON and show
// it as raw/pretty-printed source text instead of rendering it — which is
// exactly what was happening.
header('Content-Type: text/html; charset=utf-8');

$pdo = getDB();

// Accept these from either GET (initial load) or POST (carried forward
// across the bank-selection → confirm steps via hidden fields below).
$paymentRowId = intval($_POST['payment_row_id'] ?? $_GET['payment_row_id'] ?? 0);
$amountCents  = intval($_POST['amount_cents']   ?? $_GET['amount_cents']   ?? 0);
$userId       = intval($_POST['user_id']        ?? $_GET['user_id']        ?? 0);
$description  = htmlspecialchars($_POST['desc'] ?? $_GET['desc'] ?? 'Kallista Premium Subscription');

$amountRM = number_format($amountCents / 100, 2);

// A representative list of Malaysian FPX-participating banks, purely for
// visual realism — this is NOT a real FPX integration (that requires an
// SSM-registered merchant account with a real gateway like Curlec/Billplz/
// ToyyibPay). Selecting a bank here does not contact any bank; it only
// decides which "bank" name shows on the fake confirmation step.
$FPX_BANKS = [
    'maybank2u'  => 'Maybank2u',
    'cimb'       => 'CIMB Clicks',
    'public'     => 'Public Bank (PBe)',
    'rhb'        => 'RHB Now',
    'hlb'        => 'Hong Leong Connect',
    'ambank'     => 'AmOnline',
    'bankislam'  => 'Bank Islam',
    'rakyat'     => 'Bank Rakyat',
    'bsn'        => 'BSN',
    'affin'      => 'Affin Bank',
    'alliance'   => 'Alliance Bank',
    'muamalat'   => 'Bank Muamalat',
    'ocbc'       => 'OCBC Bank',
    'uob'        => 'UOB Bank',
];

$selectedBank = $_POST['bank'] ?? ($_GET['bank'] ?? '');

// When the user confirms payment on the final (post-bank-selection) screen
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_payment'])) {
    if ($paymentRowId > 0 && $userId > 0) {
        // 1. Mark the subscription payment entry as paid
        $paymentStmt = $pdo->prepare("UPDATE subscription_payments SET status = 'paid', paid_at = NOW() WHERE id = ?");
        $paymentStmt->execute([$paymentRowId]);

        // 2. Unlock the actual user's premium plan status in the database (1 Month Access)
        $userStmt = $pdo->prepare("UPDATE users SET is_subscribed = 1, subscription_end_date = DATE_ADD(NOW(), INTERVAL 1 MONTH) WHERE id = ?");
        $userStmt->execute([$userId]);
    }

    // 3. Redirect back to your mobile application scheme so it opens your real premium view
    header("Location: kallista://payment-return?status=success&payment_row_id=" . $paymentRowId);
    exit;
}

// Step 1 → Step 2: user picked a bank, show the fake "redirecting to bank" confirmation
$showBankConfirm = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bank']) && !isset($_POST['confirm_payment']);
if ($showBankConfirm) {
    $selectedBank = $_POST['bank'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kallista Secure Checkout</title>
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f0f2f5; display: flex; justify-content: center; align-items: center; min-height: 100vh; margin: 0; padding: 20px 0; }
        .card { background: white; padding: 32px; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); width: 380px; max-width: 90vw; text-align: center; }
        .title { font-size: 20px; font-weight: bold; color: #333; margin-bottom: 8px; }
        .desc { color: #666; font-size: 13px; margin-bottom: 20px; }
        .price-box { background: #e6f4ea; color: #137333; padding: 14px; border-radius: 8px; font-size: 24px; font-weight: bold; margin-bottom: 22px; }
        .btn { background: #1a73e8; color: white; border: none; padding: 12px 20px; width: 100%; border-radius: 6px; font-size: 15px; font-weight: bold; cursor: pointer; transition: background 0.2s; }
        .btn:hover { background: #1557b0; }
        .fpx-label { font-size: 11px; color: #888; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 10px; text-align: left; font-weight: bold; }
        .bank-list { list-style: none; margin: 0 0 20px; padding: 0; text-align: left; border: 1px solid #eee; border-radius: 8px; overflow: hidden; }
        .bank-item button {
            width: 100%; display: flex; align-items: center; justify-content: space-between;
            background: #fff; border: none; border-bottom: 1px solid #f0f0f0; padding: 13px 16px;
            font-size: 14px; color: #333; cursor: pointer; text-align: left;
        }
        .bank-item:last-child button { border-bottom: none; }
        .bank-item button:hover { background: #f7f9fc; }
        .bank-item .chevron { color: #ccc; }
        .disclaimer { font-size: 11px; color: #aaa; margin-top: 16px; line-height: 1.5; }
        .back-link { display: inline-block; margin-bottom: 16px; font-size: 13px; color: #1a73e8; text-decoration: none; }
        .bank-confirm-name { font-size: 16px; font-weight: bold; color: #333; margin-bottom: 4px; }
        .spinner {
            width: 28px; height: 28px; border: 3px solid #e0e0e0; border-top-color: #1a73e8;
            border-radius: 50%; margin: 0 auto 16px; animation: spin 0.8s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
    </style>
</head>
<body>

<?php if ($showBankConfirm): ?>
    <!-- Step 2: fake "redirecting to your bank" confirmation -->
    <div class="card">
        <div class="spinner"></div>
        <div class="bank-confirm-name"><?php echo htmlspecialchars($FPX_BANKS[$selectedBank] ?? 'Your Bank'); ?></div>
        <div class="desc">Confirming your payment of <strong>RM <?php echo $amountRM; ?></strong> for <?php echo htmlspecialchars($description); ?></div>

        <form method="POST">
            <input type="hidden" name="bank" value="<?php echo htmlspecialchars($selectedBank); ?>">
            <input type="hidden" name="confirm_payment" value="1">
            <input type="hidden" name="payment_row_id" value="<?php echo $paymentRowId; ?>">
            <input type="hidden" name="amount_cents" value="<?php echo $amountCents; ?>">
            <input type="hidden" name="user_id" value="<?php echo $userId; ?>">
            <input type="hidden" name="desc" value="<?php echo $description; ?>">
            <button type="submit" class="btn">Authorize Payment</button>
        </form>

        <div class="disclaimer">This is a simulated checkout for development/testing — no real bank is contacted and no money is transferred.</div>
    </div>
<?php else: ?>
    <!-- Step 1: bank selection, styled like a real FPX bank list -->
    <div class="card">
        <div class="title">Confirm Premium Plan</div>
        <div class="desc"><?php echo htmlspecialchars($description); ?></div>

        <div class="price-box">
            RM <?php echo $amountRM; ?>
        </div>

        <div class="fpx-label">Pay via Online Banking (FPX)</div>
        <ul class="bank-list">
            <?php foreach ($FPX_BANKS as $code => $label): ?>
                <li class="bank-item">
                    <form method="POST">
                        <input type="hidden" name="bank" value="<?php echo htmlspecialchars($code); ?>">
                        <input type="hidden" name="payment_row_id" value="<?php echo $paymentRowId; ?>">
                        <input type="hidden" name="amount_cents" value="<?php echo $amountCents; ?>">
                        <input type="hidden" name="user_id" value="<?php echo $userId; ?>">
                        <input type="hidden" name="desc" value="<?php echo $description; ?>">
                        <button type="submit">
                            <?php echo htmlspecialchars($label); ?>
                            <span class="chevron">›</span>
                        </button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>

        <div class="disclaimer">This is a simulated checkout for development/testing — no real bank is contacted and no money is transferred.</div>
    </div>
<?php endif; ?>

</body>
</html>