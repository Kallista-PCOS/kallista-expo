<?php
// reset_password.php
require_once 'db.php';

$error = ""; $success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email']);
    $code = trim($_POST['code']);
    $newPass = $_POST['password'];
    $confirmPass = $_POST['confirm_password'];

    if (empty($email) || empty($code) || empty($newPass)) {
        $error = "Please fill in all fields.";
    } elseif ($newPass !== $confirmPass) {
        $error = "Passwords do not match.";
    } elseif (strlen($newPass) < 6) {
        $error = "Password must be at least 6 characters.";
    } else {
        $stmt = $pdo->prepare("SELECT id FROM doctors WHERE email = ?");
        $stmt->execute([$email]);
        $doctor = $stmt->fetch();

        if (!$doctor) {
            $error = "Invalid email or verification code.";
        } else {
            // Get the most recent unused, unexpired code for this doctor.
            $resetStmt = $pdo->prepare("
                SELECT * FROM doctor_password_resets
                WHERE doctor_id = ? AND used = 0 AND expires_at > NOW()
                ORDER BY created_at DESC LIMIT 1
            ");
            $resetStmt->execute([$doctor['id']]);
            $reset = $resetStmt->fetch();

            if (!$reset || !password_verify($code, $reset['code_hash'])) {
                $error = "Invalid or expired verification code. Please request a new one.";
            } else {
                $newHash = password_hash($newPass, PASSWORD_BCRYPT);
                $pdo->prepare("UPDATE doctors SET password_hash = ? WHERE id = ?")
                    ->execute([$newHash, $doctor['id']]);
                $pdo->prepare("UPDATE doctor_password_resets SET used = 1 WHERE id = ?")
                    ->execute([$reset['id']]);

                header("Location: login.php?reset_success=1");
                exit;
            }
        }
    }
}

$prefillEmail = $_GET['email'] ?? ($_POST['email'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kallista Portal — Enter Verification Code</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="flex items-center justify-center min-h-screen" style="background-color: #FFEBEC;">
    <div class="bg-white p-8 rounded-2xl shadow-md max-w-md w-full border border-rose-100">
        <h2 class="text-xl font-bold text-rose-950 text-center mb-1">Enter your code</h2>
        <p class="text-sm text-slate-500 text-center mb-4">Check your email for the 6-digit verification code, then set a new password below.</p>

        <?php if($error): ?> <div class="bg-red-50 text-red-700 text-sm p-3 rounded-lg mb-4 border border-red-200"><?= htmlspecialchars($error) ?></div> <?php endif; ?>

        <form method="POST" class="space-y-4">
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Email</label>
                <input type="email" name="email" value="<?= htmlspecialchars($prefillEmail) ?>" autocomplete="off" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" required>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Verification Code</label>
                <input type="text" name="code" maxlength="6" inputmode="numeric" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none tracking-widest text-center font-bold" placeholder="123456" required>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">New Password</label>
                <div class="relative">
                    <input type="password" id="pass1" name="password" autocomplete="new-password" class="w-full text-sm p-3 pr-14 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" required>
                    <button type="button" onclick="togglePasswordVisibility('pass1', this)" class="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-rose-900 hover:text-rose-700 select-none">Show</button>
                </div>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Confirm New Password</label>
                <div class="relative">
                    <input type="password" id="pass2" name="confirm_password" autocomplete="new-password" class="w-full text-sm p-3 pr-14 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" required>
                    <button type="button" onclick="togglePasswordVisibility('pass2', this)" class="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-rose-900 hover:text-rose-700 select-none">Show</button>
                </div>
            </div>
            <button type="submit" class="w-full bg-rose-950 text-white font-semibold p-3 rounded-lg text-sm hover:bg-rose-900 transition shadow-sm">Reset Password</button>
        </form>

        <div class="text-center mt-4">
            <a href="forgot_password.php<?= $prefillEmail !== '' ? '?email=' . urlencode($prefillEmail) : '' ?>" class="text-xs font-semibold text-rose-700 hover:underline">Didn't get a code? Send again</a>
        </div>
    </div>

    <script>
    function togglePasswordVisibility(fieldId, btn) {
        const input = document.getElementById(fieldId);
        if (input.type === 'password') {
            input.type = 'text';
            btn.textContent = 'Hide';
        } else {
            input.type = 'password';
            btn.textContent = 'Show';
        }
    }
    </script>
</body>
</html>