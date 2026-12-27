<?php
// signup.php
session_start();
if (isset($_SESSION['doctor_id'])) {
    header("Location: index.php");
    exit;
}

require_once 'db.php';
require_once __DIR__ . '/portal_config.php'; // defines DOCTOR_INVITE_CODE (keep this file private)

$error = ""; $success = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name']);
    $email = trim($_POST['email']);
    $specialization = trim($_POST['specialization']);
    $licence_number = trim($_POST['licence_number']);
    $password = $_POST['password'];
    $invite = trim($_POST['invite_code'] ?? '');

    // Only people who were given the clinic's invite code may register as a doctor.
    if (!defined('DOCTOR_INVITE_CODE') || DOCTOR_INVITE_CODE === '' || !hash_equals(DOCTOR_INVITE_CODE, $invite)) {
        $error = "A valid invite code from the clinic administrator is required.";
    } elseif (!empty($name) && !empty($email) && !empty($specialization) && !empty($licence_number) && !empty($password)) {

        $stmt = $pdo->prepare("SELECT id FROM doctors WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $error = "That email is already registered.";
        } else {
            $stmtLic = $pdo->prepare("SELECT id FROM doctors WHERE licence_number = ?");
            $stmtLic->execute([$licence_number]);
            if ($stmtLic->fetch()) {
                $error = "That licence number is already registered to another account.";
            } else {
                $hashedPassword = password_hash($password, PASSWORD_BCRYPT);

                // ✅ Fixed: insert into `password_hash`, matching the real
                // column name. The old query inserted into a `password`
                // column that doesn't exist on this table, so every signup
                // would have failed with a database error.
                $insert = $pdo->prepare("INSERT INTO doctors (name, email, specialization, licence_number, password_hash, created_at, updated_at) VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");

                if ($insert->execute([$name, $email, $specialization, $licence_number, $hashedPassword])) {
                    $success = "Account created! You can log in now.";
                } else {
                    $error = "Something went wrong. Please try again.";
                }
            }
        }
    } else {
        $error = "Please fill in all fields.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kallista Portal — Doctor Sign Up</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="flex items-center justify-center min-h-screen py-10" style="background-color: #FFEBEC;">
    <div class="bg-white p-8 rounded-2xl shadow-md max-w-md w-full border border-rose-100">
        <h2 class="text-2xl font-bold text-rose-950 text-center mb-1">Create your account</h2>
        <p class="text-sm text-slate-500 text-center mb-6">Register to start tracking your patients</p>

        <?php if($error): ?> <div class="bg-red-50 text-red-700 text-sm p-3 rounded-lg mb-4 border border-red-200"><?= htmlspecialchars($error) ?></div> <?php endif; ?>
        <?php if($success): ?> <div class="bg-emerald-50 text-emerald-700 text-sm p-3 rounded-lg mb-4 border border-emerald-200"><?= htmlspecialchars($success) ?></div> <?php endif; ?>

        <form method="POST" class="space-y-4">
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Full Name</label>
                <input type="text" name="name" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" placeholder="Jane Doe" required>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Email</label>
                <input type="email" name="email" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" placeholder="jane.doe@kallista.com" required>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Specialization</label>
                <input type="text" name="specialization" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" placeholder="Gynaecologist" required>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Licence Number</label>
                <input type="text" name="licence_number" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" placeholder="e.g. MMC12345" required>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Invite Code</label>
                <input type="text" name="invite_code" autocomplete="off" class="w-full text-sm p-3 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" placeholder="Given by the administrator" required>
            </div>
            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase mb-1">Password</label>
                <div class="relative">
                    <input type="password" id="reg-password" name="password" class="w-full text-sm p-3 pr-14 border border-slate-200 rounded-lg focus:ring-2 focus:ring-rose-900 focus:outline-none" placeholder="••••••••" required>
                    <button type="button" onclick="togglePasswordVisibility('reg-password', this)" class="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-rose-900 hover:text-rose-700 select-none">Show</button>
                </div>
            </div>
            <button type="submit" class="w-full bg-rose-950 text-white font-semibold p-3 rounded-lg text-sm hover:bg-rose-900 transition shadow-sm">Create Account</button>
        </form>
        <p class="text-sm text-slate-500 text-center mt-5">Already have an account? <a href="login.php" class="text-rose-700 font-semibold hover:underline">Log in</a></p>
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
