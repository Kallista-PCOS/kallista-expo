<?php
// login.php
session_start();
if (isset($_SESSION['doctor_id'])) {
    header("Location: index.php");
    exit;
}

require_once 'db.php';

$error = "";
$email = trim($_POST['email'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email']);
    $password = $_POST['password'];

    if (!empty($email) && !empty($password)) {
        $stmt = $pdo->prepare("SELECT * FROM doctors WHERE email = ?");
        $stmt->execute([$email]);
        $doctor = $stmt->fetch();

        // ✅ Fixed: this table's column is `password_hash`, not `password`.
        // The old code was checking against a column that doesn't exist,
        // so no login could ever succeed.
        if ($doctor && password_verify($password, $doctor['password_hash'])) {
            $_SESSION['doctor_id'] = $doctor['id'];
            $_SESSION['doctor_name'] = $doctor['name'];
            $_SESSION['doctor_specialty'] = $doctor['specialization'];
            header("Location: index.php");
            exit;
        } else {
            $error = "That email and password don't match our records.";
        }
    } else {
        $error = "Please enter both your email and password.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kallista Portal — Doctor Login</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="flex items-center justify-center min-h-screen" style="background-color: #FFEBEC;">
    <div class="bg-white p-8 rounded-2xl shadow-md max-w-md w-full border border-rose-100">
        <h2 class="text-2xl font-bold text-rose-950 text-center mb-1">Welcome back</h2>
        <p class="text-sm text-slate-500 text-center mb-6">Log in to view and manage your patients</p>

        <?php if($error): ?> <div class="bg-red-50 text-red-700 text-sm p-3 rounded-lg mb-4 border border-red-200"><?= htmlspecialchars($error) ?></div> <?php endif; ?>
        <?php if(isset($_GET['reset_success'])): ?> <div class="bg-emerald-50 text-emerald-700 text-sm p-3 rounded-lg mb-4 border border-emerald-200">Your password has been updated. Please log in below.</div> <?php endif; ?>

        <form method="POST" class="space-y-4" autocomplete="on">
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Email</label>
                <input type="email" name="email" autocomplete="username" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" required>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Password</label>
                <div class="relative">
                    <input type="password" id="login-password" name="password" autocomplete="current-password" class="w-full text-sm p-3 pr-14 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" required>
                    <button type="button" onclick="togglePasswordVisibility('login-password', this)" class="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-rose-900 hover:text-rose-700 select-none">Show</button>
                </div>
            </div>
            <div class="text-right">
                <a href="forgot_password.php<?= $email !== '' ? '?email=' . urlencode($email) : '' ?>" class="text-xs font-medium text-slate-500 hover:text-rose-900 transition">Forgot your password?</a>
            </div>
            <button type="submit" class="w-full bg-rose-950 text-white font-semibold p-3 rounded-lg text-sm hover:bg-rose-900 transition shadow-sm">Log In</button>
        </form>
        <p class="text-sm text-slate-500 text-center mt-5">New here? <a href="signup.php" class="text-rose-700 font-semibold hover:underline">Create an account</a></p>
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