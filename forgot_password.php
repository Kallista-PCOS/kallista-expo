<?php
// forgot_password.php
require_once 'db.php';
require_once 'mailer.php';

$msg = ""; $status = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email']);

    $stmt = $pdo->prepare("SELECT * FROM doctors WHERE email = ?");
    $stmt->execute([$email]);
    $doctor = $stmt->fetch();

    // We show the same message either way, so this form can't be used to
    // check which emails are registered doctors.
    $genericMsg = "If that email belongs to a registered account, a verification code has been sent to it.";

    if ($doctor) {
        $code = strval(random_int(100000, 999999)); // 6-digit code
        $codeHash = password_hash($code, PASSWORD_BCRYPT);

        // Invalidate any older unused codes for this doctor first, so only
        // the code in the email that's actually about to be sent can ever
        // be accepted — otherwise a code from an earlier request (e.g. one
        // sitting further down in the inbox) could still pass validation
        // even though it's not the one the doctor should be using.
        $pdo->prepare("UPDATE doctor_password_resets SET used = 1 WHERE doctor_id = ? AND used = 0")
            ->execute([$doctor['id']]);

        // expires_at is calculated by MySQL itself (NOW() + INTERVAL), not
        // PHP's strtotime(), so it's compared using the same clock it was
        // created with — avoiding any drift between the web server's PHP
        // timezone and the database server's timezone, which otherwise
        // could make a brand new code look "expired" immediately.
        $insert = $pdo->prepare("
            INSERT INTO doctor_password_resets (doctor_id, code_hash, expires_at)
            VALUES (?, ?, NOW() + INTERVAL 15 MINUTE)
        ");
        $insert->execute([$doctor['id'], $codeHash]);

        $bodyHtml = "
            <p>Hello Dr. " . htmlspecialchars($doctor['name']) . ",</p>
            <p>Your Kallista Portal verification code is:</p>
            <p style='font-size:28px; font-weight:bold; letter-spacing:4px;'>$code</p>
            <p>This code expires in 15 minutes. If you didn't request this, you can safely ignore this email.</p>
        ";
        $bodyPlain = "Your Kallista Portal verification code is: $code\nThis code expires in 15 minutes.";

        $mailError = null;
        $sent = sendMail($email, "Your Kallista Portal verification code", $bodyHtml, $bodyPlain, $mailError);

        if (!$sent) {
            // Real failure detail goes to the server log, not to the visitor —
            // avoids confirming/denying account existence via error content.
            error_log("Password reset email failed for doctor_id={$doctor['id']}: $mailError");
        }
    }

    $status = "success";
    $msg = $genericMsg;
}

$prefillEmail = $_GET['email'] ?? ($_POST['email'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kallista Portal — Reset Password</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="flex items-center justify-center min-h-screen" style="background-color: #FFEBEC;">
    <div class="bg-white p-8 rounded-2xl shadow-md max-w-md w-full border border-rose-100">
        <h2 class="text-xl font-bold text-rose-950 text-center mb-1">Reset your password</h2>
        <p class="text-sm text-slate-500 text-center mb-4">Enter your email and we'll send a verification code to reset your password.</p>

        <?php if($msg): ?>
            <div class="bg-emerald-50 text-emerald-700 text-sm p-3 rounded-lg mb-4 border border-emerald-200"><?= htmlspecialchars($msg) ?></div>
        <?php endif; ?>

        <?php if ($status === 'success'): ?>
            <a href="reset_password.php" class="block w-full text-center bg-rose-950 text-white font-semibold p-3 rounded-lg text-sm hover:bg-rose-900 transition shadow-sm">
                I have my code — Continue
            </a>
        <?php else: ?>
            <form method="POST" class="space-y-4">
                <div>
                    <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Your Email</label>
                    <input type="email" name="email" value="<?= htmlspecialchars($prefillEmail) ?>" autocomplete="off" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" placeholder="name@kallista.com" required>
                </div>
                <button type="submit" class="w-full bg-rose-950 text-white font-semibold p-3 rounded-lg text-sm hover:bg-rose-900 transition shadow-sm">Send Verification Code</button>
            </form>
        <?php endif; ?>

        <div class="text-center mt-4">
            <a href="login.php" class="text-xs font-semibold text-rose-700 hover:underline">Back to Log In</a>
        </div>
    </div>
</body>
</html>