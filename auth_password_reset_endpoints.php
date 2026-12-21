<?php
/**
 * Drop-in handlers for the two actions ForgotPasswordScreen.js calls:
 *   POST auth.php?action=forgot_password   { email }
 *   POST auth.php?action=reset_password    { email, code, new_password }
 *
 * These are written to match your existing schema exactly:
 *   users(id, email, password_hash, updated_at, ...)
 *   password_resets(id, user_id, code_hash, expires_at, used, created_at)
 *
 * HOW TO USE
 * ----------
 * Your auth.php already has an if/switch on `$_GET['action']` (that's how
 * login/register work today). Paste the two blocks below into that same
 * dispatcher, in the same style. They assume a PDO connection called
 * `$pdo` — if your auth.php uses mysqli or a differently-named PDO
 * variable, swap that in (the logic doesn't change, just the connection
 * calls).
 *
 * They also assume you already have a way to send mail for the doctor
 * side (doctor_password_resets works the same way), so reuse whatever
 * mail()/PHPMailer setup you used there — just swap send_reset_email()
 * below for that.
 */

// ─────────────────────────────────────────────────────────────────────────
// action=forgot_password
// ─────────────────────────────────────────────────────────────────────────
if ($action === 'forgot_password') {
    $input = json_decode(file_get_contents('php://input'), true);
    $email = trim($input['email'] ?? '');

    if ($email === '') {
        echo json_encode(['success' => false, 'message' => 'Please enter your email address.']);
        exit;
    }

    // 1. Find the patient by email in `users`
    $stmt = $pdo->prepare('SELECT id, email FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        echo json_encode([
            'success' => false,
            'message' => 'We could not find an account with that email address.',
        ]);
        exit;
    }

    // 2. Generate a 6-digit code, hash it (never store the raw code)
    $code = (string) random_int(100000, 999999);
    $codeHash = password_hash($code, PASSWORD_BCRYPT);
    $expiresAt = date('Y-m-d H:i:s', strtotime('+15 minutes'));

    // 3. Invalidate any older unused codes for this user, then store the new one
    $pdo->prepare('UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0')
        ->execute([$user['id']]);

    $insert = $pdo->prepare(
        'INSERT INTO password_resets (user_id, code_hash, expires_at, used, created_at)
         VALUES (?, ?, ?, 0, NOW())'
    );
    $insert->execute([$user['id'], $codeHash, $expiresAt]);

    // 4. Email the plain code to the patient (reuse your existing mailer)
    try {
        send_reset_email($user['email'], $code);
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => 'Could not send verification email. Please try again.',
            'debug' => $e->getMessage(), // remove this line in production
        ]);
        exit;
    }

    echo json_encode(['success' => true, 'message' => 'Verification code sent.']);
    exit;
}

// ─────────────────────────────────────────────────────────────────────────
// action=reset_password
// ─────────────────────────────────────────────────────────────────────────
if ($action === 'reset_password') {
    $input = json_decode(file_get_contents('php://input'), true);
    $email = trim($input['email'] ?? '');
    $code = trim($input['code'] ?? '');
    $newPassword = (string) ($input['new_password'] ?? '');

    if ($email === '' || $code === '' || $newPassword === '') {
        echo json_encode(['success' => false, 'message' => 'Missing required fields.']);
        exit;
    }
    if (strlen($newPassword) < 8) {
        echo json_encode(['success' => false, 'message' => 'Password must be at least 8 characters.']);
        exit;
    }

    // 1. Find the patient
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'That code didn\'t work. Please check it and try again.']);
        exit;
    }

    // 2. Get the newest unused, unexpired reset row for this user
    $resetStmt = $pdo->prepare(
        'SELECT id, code_hash FROM password_resets
         WHERE user_id = ? AND used = 0 AND expires_at > NOW()
         ORDER BY id DESC LIMIT 1'
    );
    $resetStmt->execute([$user['id']]);
    $reset = $resetStmt->fetch(PDO::FETCH_ASSOC);

    if (!$reset || !password_verify($code, $reset['code_hash'])) {
        echo json_encode([
            'success' => false,
            'message' => 'That code is invalid or has expired. Please request a new one.',
        ]);
        exit;
    }

    // 3. Update the password in `users`
    $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
    $pdo->prepare('UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$newHash, $user['id']]);

    // 4. Mark the code as used so it can't be replayed
    $pdo->prepare('UPDATE password_resets SET used = 1 WHERE id = ?')
        ->execute([$reset['id']]);

    echo json_encode(['success' => true, 'message' => 'Password updated successfully.']);
    exit;
}

/**
 * Sends the plain verification code to the patient's email.
 * Swap this out for whatever mailer you already use for
 * doctor_password_resets (PHPMailer + SMTP, etc).
 */
function send_reset_email(string $toEmail, string $code): void
{
    $subject = 'Your Kallista password reset code';
    $message = "Your verification code is: {$code}\n\nThis code expires in 15 minutes.\nIf you didn't request this, you can ignore this email.";
    $headers = 'From: no-reply@kallista.com';

    $sent = mail($toEmail, $subject, $message, $headers);
    if (!$sent) {
        throw new Exception('mail() failed to send message.');
    }
}
