<?php
// ─── Auth API — auth.php ─────────────────────────────────────────────────────
// Handles:  POST /auth.php?action=signup
//           POST /auth.php?action=login
//           POST /auth.php?action=forgot_password
//           POST /auth.php?action=reset_password
//           POST /auth.php?action=update_profile

require_once 'config.php';

$action = $_GET['action'] ?? '';
$body   = getBody();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'Method not allowed.'], 405);
}

// ── SIGN UP ──────────────────────────────────────────────────────────────────
if ($action === 'signup') {
    $email    = trim($body['email']    ?? '');
    $password = (string) ($body['password'] ?? '');

    // Optional profile fields sent by the Sign Up screen.
    $age       = isset($body['age']) && is_numeric($body['age']) ? (int) $body['age'] : null;
    $cycleRaw  = strtolower(trim((string) ($body['cycle_type'] ?? '')));
    $cycleType = null;
    if (strpos($cycleRaw, 'regular') === 0)        $cycleType = 'regular';
    elseif (strpos($cycleRaw, 'irregular') === 0)  $cycleType = 'irregular';
    // 'Not sure' stays NULL.

    if (!$email || !$password) {
        respond(['success' => false, 'message' => 'Email and password are required.'], 400);
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(['success' => false, 'message' => 'Invalid email address.'], 400);
    }

    if (strlen($password) < 6) {
        respond(['success' => false, 'message' => 'Password must be at least 6 characters.'], 400);
    }

    $db   = getDB();
    $hash = password_hash($password, PASSWORD_BCRYPT);

    try {
        $stmt = $db->prepare('INSERT INTO users (email, password_hash, age, cycle_type) VALUES (?, ?, ?, ?)');
        $stmt->execute([$email, $hash, $age, $cycleType]);
        $userId = $db->lastInsertId();

        respond([
            'success' => true,
            'message' => 'Account created successfully.',
            'user'    => ['id' => $userId, 'email' => $email],
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            respond(['success' => false, 'message' => 'An account with this email already exists.'], 409);
        }
        respond(['success' => false, 'message' => 'Could not create account.'], 500);
    }
}

// ── LOG IN ───────────────────────────────────────────────────────────────────
if ($action === 'login') {
    $email    = trim($body['email']    ?? '');
    $password = (string) ($body['password'] ?? '');

    if (!$email || !$password) {
        respond(['success' => false, 'message' => 'Email and password are required.'], 400);
    }

    $db   = getDB();
    $stmt = $db->prepare(
        'SELECT id, email, password_hash, year_of_birth, name, avatar, cycle_length, period_duration
         FROM users WHERE email = ?'
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        respond(['success' => false, 'message' => 'Incorrect email or password.'], 401);
    }

    $onboarded = !empty($user['year_of_birth']);

    // Count a login as activity so the admin 'purge inactive patients' button
    // (which uses updated_at) does not delete people who still use the app.
    $db->prepare('UPDATE users SET updated_at = NOW() WHERE id = ?')->execute([$user['id']]);

    respond([
        'success' => true,
        'message' => 'Login successful.',
        'user'    => [
            'id'             => $user['id'],
            'user_id'        => $user['id'],
            'email'          => $user['email'],
            'onboarded'      => $onboarded,
            'name'           => $user['name'],
            'avatar'         => $user['avatar'],
            'cycleLength'    => (int) ($user['cycle_length'] ?? 29),
            'periodDuration' => (int) ($user['period_duration'] ?? 5),
        ],
    ]);
}

// ── FORGOT PASSWORD (SEND VERIFICATION CODE) ────────────────────────────────
if ($action === 'forgot_password') {
    $email     = trim($body['email'] ?? '');
    $pushToken = trim($body['push_token'] ?? '');

    if (!$email) {
        respond(['success' => false, 'message' => 'Email is required.'], 400);
    }

    $db   = getDB();
    $stmt = $db->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    $genericOk = [
        'success' => true,
        'message' => 'If an account exists for that email, a verification code has been sent.',
    ];

    if (!$user) {
        respond($genericOk);
    }

    $stmt = $db->prepare(
        'SELECT id FROM password_resets
         WHERE user_id = ? AND used = 0 AND created_at > (NOW() - INTERVAL 60 SECOND)
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$user['id']]);
    $recentReset = $stmt->fetch();

    if ($recentReset) {
        respond($genericOk);
    }

    $code     = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $codeHash = password_hash($code, PASSWORD_BCRYPT);

    try {
        $stmt = $db->prepare('UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0');
        $stmt->execute([$user['id']]);

        $stmt = $db->prepare(
            'INSERT INTO password_resets (user_id, code_hash, expires_at, push_token)
             VALUES (?, ?, NOW() + INTERVAL 15 MINUTE, ?)'
        );
        $stmt->execute([$user['id'], $codeHash, $pushToken ?: null]);
    } catch (PDOException $e) {
        respond(['success' => false, 'message' => 'Could not generate a reset code.'], 500);
    }

    $mailResult = sendResetCodeEmail($email, $code);
    if ($mailResult !== true) {
        error_log('Password reset email error: ' . $mailResult);
        respond(['success' => false, 'message' => 'Could not send the verification email.'], 500);
    }

    if ($pushToken) {
        sendPushNotificationWithCode($pushToken, $code);
    }

    respond($genericOk);
}

// ── RESET PASSWORD (VERIFY CODE + UPDATE DATABASE) ──────────────────────────
if ($action === 'reset_password') {
    $email    = trim($body['email']        ?? '');
    $code     = trim($body['code']         ?? '');
    $password = (string) ($body['new_password'] ?? '');

    if (!$email || !$code || !$password) {
        respond(['success' => false, 'message' => 'Email, code, and new password are required.'], 400);
    }

    if (strlen($password) < 6) {
        respond(['success' => false, 'message' => 'Password must be at least 6 characters.'], 400);
    }

    $db   = getDB();
    $stmt = $db->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user) {
        respond(['success' => false, 'message' => 'Invalid code or email.'], 400);
    }

    $stmt = $db->prepare(
        'SELECT id, code_hash FROM password_resets
         WHERE user_id = ? AND used = 0 AND expires_at >= NOW()
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$user['id']]);
    $reset = $stmt->fetch();

    if (!$reset || !password_verify($code, $reset['code_hash'])) {
        respond(['success' => false, 'message' => 'Invalid or expired code.'], 400);
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);

    try {
        $db->beginTransaction();

        $stmt = $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $stmt->execute([$hash, $user['id']]);

        $stmt = $db->prepare('UPDATE password_resets SET used = 1 WHERE id = ?');
        $stmt->execute([$reset['id']]);

        $db->commit();

        respond(['success' => true, 'message' => 'Password has been updated successfully.']);
    } catch (PDOException $e) {
        $db->rollBack();
        respond(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

// ── UPDATE PROFILE (NAME / AVATAR URL / CYCLE SETTINGS) ─────────────────────
if ($action === 'update_profile') {
    $userId         = (int) ($body['user_id'] ?? 0);
    $name           = trim($body['name'] ?? '');
    $avatar         = $body['avatar'] ?? null;
    $cycleLength    = $body['cycleLength']    ?? null;
    $periodDuration = $body['periodDuration'] ?? null;

    if (!$userId) {
        respond(['success' => false, 'message' => 'Missing user_id.'], 400);
    }

    $fields = [];
    $params = [];

    if (array_key_exists('name', $body) && $body['name'] !== null) {
        $fields[] = 'name = ?';
        $params[] = $name;
    }
    if (array_key_exists('avatar', $body)) {
        $fields[] = 'avatar = ?';
        $params[] = $avatar;
    }
    if ($cycleLength !== null) {
        $fields[] = 'cycle_length = ?';
        $params[] = (int) $cycleLength;
    }
    if ($periodDuration !== null) {
        $fields[] = 'period_duration = ?';
        $params[] = (int) $periodDuration;
    }

    if (empty($fields)) {
        respond(['success' => false, 'message' => 'No fields to update.'], 400);
    }

    $params[] = $userId;

    $db = getDB();
    try {
        $sql  = 'UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        $stmt = $db->prepare(
            'SELECT id, email, name, avatar, cycle_length, period_duration FROM users WHERE id = ?'
        );
        $stmt->execute([$userId]);
        $updated = $stmt->fetch();

        respond([
            'success' => true,
            'message' => 'Profile updated.',
            'user'    => [
                'id'             => $updated['id'],
                'user_id'        => $updated['id'],
                'email'          => $updated['email'],
                'name'           => $updated['name'],
                'avatar'         => $updated['avatar'],
                'cycleLength'    => (int) $updated['cycle_length'],
                'periodDuration' => (int) $updated['period_duration'],
            ],
        ]);
    } catch (PDOException $e) {
        respond(['success' => false, 'message' => 'Could not update profile.'], 500);
    }
}

respond(['success' => false, 'message' => 'Unknown action.'], 400);

// ─── Helpers ─────────────────────────────────────────────────────────────────

function sendPushNotificationWithCode(string $pushToken, string $code): void
{
    $payload = [
        'to'       => $pushToken,
        'title'    => 'Kallista password reset',
        'body'     => 'Tap to auto-fill your verification code.',
        'data'     => ['type' => 'password_reset_code', 'code' => $code],
        'sound'    => 'default',
        'priority' => 'high',
    ];

    $ch = curl_init('https://exp.host/--/api/v2/push/send');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 5,
    ]);

    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        error_log('Expo push send failed: ' . curl_error($ch));
    } elseif ($response !== false) {
        $decoded = json_decode($response, true);
        if (isset($decoded['data']['status']) && $decoded['data']['status'] === 'error') {
            error_log('Expo push error: ' . json_encode($decoded['data']));
        }
    }
    curl_close($ch);
}

function sendResetCodeEmail(string $toEmail, string $code)
{
    // InfinityFree can't set environment variables, so the key comes from
    // config.php (define('RESEND_API_KEY', '...')); getenv() stays as a fallback.
    $apiKey = defined('RESEND_API_KEY') ? RESEND_API_KEY : (getenv('RESEND_API_KEY') ?: '');
    if ($apiKey === '') {
        return 'Missing RESEND_API_KEY configuration.';
    }

    $payload = [
        'from'    => 'Kallista <onboarding@resend.dev>',
        'to'      => [$toEmail],
        'subject' => 'Your Kallista password reset code',
        'html'    => "<p>Your verification code is:</p><h2 style=\"letter-spacing:4px;\">{$code}</h2><p>This code expires in 15 minutes. If you didn't request this, you can ignore this email.</p>",
        'text'    => "Your verification code is: {$code}\nThis code expires in 15 minutes.",
    ];

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 10,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if (curl_errno($ch)) {
        $errorMessage = 'Curl error: ' . curl_error($ch);
        error_log($errorMessage);
        curl_close($ch);
        return $errorMessage;
    }

    curl_close($ch);

    if ($httpCode === 200 || $httpCode === 201) {
        return true;
    }

    error_log('Resend API error: ' . $response);
    return 'API Error: ' . $response;
}