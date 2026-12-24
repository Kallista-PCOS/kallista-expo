<?php
// ─── Auth API — auth.php ─────────────────────────────────────────────────────
// Handles:  POST /auth.php?action=signup
//           POST /auth.php?action=login
//           POST /auth.php?action=forgot_password
//           POST /auth.php?action=reset_password
//           POST /auth.php?action=update_profile
//           POST /auth.php?action=upload_avatar (multipart/form-data)

require_once 'config.php';

$action = $_GET['action'] ?? '';
$body   = ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_FILES)) ? getBody() : [];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'Method not allowed.'], 405);
}

// ── SIGN UP ──────────────────────────────────────────────────────────────────
if ($action === 'signup') {
    $email    = strtolower(trim((string) ($body['email'] ?? '')));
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
    $email    = strtolower(trim((string) ($body['email'] ?? '')));
    $password = (string) ($body['password'] ?? '');

    if (!$email || !$password) {
        respond(['success' => false, 'message' => 'Email and password are required.'], 400);
    }

    $db   = getDB();
    $stmt = $db->prepare(
        'SELECT id, email, password_hash, year_of_birth, name, avatar, cycle_length, period_duration
         FROM users WHERE LOWER(TRIM(email)) = ? LIMIT 1'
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
    $email     = strtolower(trim((string) ($body['email'] ?? '')));
    $pushToken = trim((string) ($body['push_token'] ?? ''));

    if (!$email) {
        respond(['success' => false, 'message' => 'Email is required.'], 400);
    }

    $db   = getDB();
    $stmt = $db->prepare('SELECT id FROM users WHERE LOWER(TRIM(email)) = ? LIMIT 1');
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
        $db->beginTransaction();

        $stmt = $db->prepare('UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0');
        $stmt->execute([$user['id']]);

        $stmt = $db->prepare(
            'INSERT INTO password_resets (user_id, code_hash, expires_at, push_token)
             VALUES (?, ?, NOW() + INTERVAL 15 MINUTE, ?)'
        );
        $stmt->execute([$user['id'], $codeHash, $pushToken ?: null]);

        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        respond(['success' => false, 'message' => 'Could not generate a reset code.'], 500);
    }

    $mailResult = sendResetCodeEmail($email, $code);
    if ($mailResult['ok'] !== true) {
        error_log('Password reset email error: ' . $mailResult['error']);
        respond([
            'success' => false,
            'message' => 'Could not send the verification email.',
            'debug'   => $mailResult['error'],
        ], 500);
    }

    if ($pushToken) {
        sendPushNotificationWithCode($pushToken, $code);
    }

    $response = $genericOk;
    if (!empty($mailResult['provider'])) {
        $response['provider'] = $mailResult['provider'];
    }
    if (!empty($mailResult['id'])) {
        $response['email_id'] = $mailResult['id'];
    }
    respond($response);
}

// ── RESET PASSWORD (VERIFY CODE + UPDATE DATABASE) ──────────────────────────
if ($action === 'reset_password') {
    $email    = strtolower(trim((string) ($body['email'] ?? '')));
    $code     = trim((string) ($body['code'] ?? ''));
    $password = (string) ($body['new_password'] ?? '');

    if (!$email || !$code || !$password) {
        respond(['success' => false, 'message' => 'Email, code, and new password are required.'], 400);
    }

    if (strlen($password) < 6) {
        respond(['success' => false, 'message' => 'Password must be at least 6 characters.'], 400);
    }

    $db   = getDB();
    $stmt = $db->prepare('SELECT id FROM users WHERE LOWER(TRIM(email)) = ? LIMIT 1');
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
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        respond(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

// ── UPDATE PROFILE (NAME / AVATAR URL / CYCLE SETTINGS) ─────────────────────
if ($action === 'update_profile') {
    $userId         = (int) ($body['user_id'] ?? 0);
    $name           = trim((string) ($body['name'] ?? ''));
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
        $avatarVal = is_string($body['avatar']) ? trim($body['avatar']) : null;
        if ($avatarVal !== null && $avatarVal !== '' && preg_match('/^(file|content|ph):\/\//i', $avatarVal)) {
            respond(['success' => false, 'message' => 'Local device URIs cannot be saved. Upload the image first.'], 400);
        }
        if ($avatarVal !== null && strlen($avatarVal) > 2048) {
            respond(['success' => false, 'message' => 'Avatar value is too large. Upload as a file instead.'], 413);
        }
        $fields[] = 'avatar = ?';
        $params[] = ($avatarVal === '') ? null : $avatarVal;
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

    $fields[] = 'updated_at = NOW()';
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

// ── UPLOAD AVATAR (MULTIPART FILE -> LOCAL FALLBACK ON RAILWAY) ───────────
if ($action === 'upload_avatar') {
    $userId = (int) ($_POST['user_id'] ?? 0);
    if (!$userId) {
        respond(['success' => false, 'message' => 'Missing user_id.'], 400);
    }

    if (empty($_FILES['avatar']) || $_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
        respond(['success' => false, 'message' => 'No valid image file uploaded.'], 400);
    }

    $file = $_FILES['avatar'];
    if ($file['size'] > 3 * 1024 * 1024) {
        respond(['success' => false, 'message' => 'Image must be 3 MB or smaller.'], 413);
    }

    $finfo  = new finfo(FILEINFO_MIME_TYPE);
    $mime   = $finfo->file($file['tmp_name']);
    $extMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extMap[$mime])) {
        respond(['success' => false, 'message' => 'Only JPG, PNG, and WEBP images are allowed.'], 400);
    }

    // Note: Railway container disk is ephemeral across redeploys; use external
    // object storage (e.g., Cloudinary/S3/R2) for permanent persistence.
    $uploadDir = __DIR__ . '/uploads/avatars';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true)) {
        respond(['success' => false, 'message' => 'Could not create upload directory.'], 500);
    }

    $filename = 'user_' . $userId . '_' . time() . '.' . $extMap[$mime];
    $destPath = $uploadDir . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        respond(['success' => false, 'message' => 'Failed to save uploaded image.'], 500);
    }

    $scheme    = (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) ? $_SERVER['HTTP_X_FORWARDED_PROTO'] : 'https';
    $host      = $_SERVER['HTTP_HOST'] ?? 'kallista-expo-production.up.railway.app';
    $baseDir   = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
    $avatarUrl = $scheme . '://' . $host . ($baseDir ? $baseDir : '') . '/uploads/avatars/' . $filename;

    $db = getDB();
    try {
        $stmt = $db->prepare('UPDATE users SET avatar = ?, updated_at = NOW() WHERE id = ?');
        $stmt->execute([$avatarUrl, $userId]);

        $stmt = $db->prepare(
            'SELECT id, email, name, avatar, cycle_length, period_duration FROM users WHERE id = ?'
        );
        $stmt->execute([$userId]);
        $updated = $stmt->fetch();

        respond([
            'success' => true,
            'message' => 'Avatar uploaded.',
            'avatar'  => $avatarUrl,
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
        respond(['success' => false, 'message' => 'Could not save avatar.'], 500);
    }
}

respond(['success' => false, 'message' => 'Unknown action.'], 400);

// ─── Helpers ─────────────────────────────────────────────────────────────────

function readEnvOrConst(string $key, string $default = ''): string
{
    foreach ([$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)] as $val) {
        if (is_string($val) && trim($val) !== '') {
            return trim($val);
        }
    }
    if (defined($key)) {
        $val = constant($key);
        if (is_string($val) && trim($val) !== '') {
            return trim($val);
        }
    }
    return $default;
}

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
    if ($ch === false) {
        error_log('Expo push curl_init failed');
        return;
    }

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
    if ($response === false) {
        error_log('Expo push send failed: ' . curl_error($ch));
    } else {
        $decoded = json_decode($response, true);
        if (isset($decoded['data']['status']) && $decoded['data']['status'] === 'error') {
            error_log('Expo push error: ' . json_encode($decoded['data']));
        }
    }
}

function sendViaResend(string $toEmail, string $subject, string $html, string $text): array
{
    $apiKey = readEnvOrConst('RESEND_API_KEY');
    if ($apiKey === '') {
        return ['ok' => false, 'http' => 0, 'error' => 'Missing RESEND_API_KEY configuration.'];
    }

    $from = readEnvOrConst('RESEND_FROM', readEnvOrConst('MAIL_FROM', 'Kallista <onboarding@resend.dev>'));

    $payload = [
        'from'    => $from,
        'to'      => [$toEmail],
        'subject' => $subject,
        'html'    => $html,
        'text'    => $text,
    ];

    $ch = curl_init('https://api.resend.com/emails');
    if ($ch === false) {
        return ['ok' => false, 'http' => 0, 'error' => 'Failed to initialize cURL for Resend.'];
    }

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
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($response === false) {
        return ['ok' => false, 'http' => $httpCode, 'error' => 'Resend curl error: ' . curl_error($ch)];
    }

    $decoded = json_decode($response, true);
    if ($httpCode === 200 || $httpCode === 201) {
        return [
            'ok'       => true,
            'provider' => 'resend',
            'id'       => is_array($decoded) ? ($decoded['id'] ?? null) : null,
        ];
    }

    return [
        'ok'    => false,
        'http'  => $httpCode,
        'error' => "Resend HTTP {$httpCode}: {$response}",
    ];
}

function sendViaBrevo(string $toEmail, string $subject, string $html, string $text): array
{
    $apiKey = readEnvOrConst('BREVO_API_KEY');
    if ($apiKey === '') {
        return ['ok' => false, 'error' => 'Missing BREVO_API_KEY configuration.'];
    }

    $senderEmail = readEnvOrConst('BREVO_FROM', readEnvOrConst('SMTP_FROM_EMAIL', 'kallista26.6.26@gmail.com'));
    $senderName  = readEnvOrConst('BREVO_FROM_NAME', readEnvOrConst('SMTP_FROM_NAME', 'Kallista'));

    $payload = [
        'sender'      => ['name' => $senderName, 'email' => $senderEmail],
        'to'          => [['email' => $toEmail]],
        'subject'     => $subject,
        'htmlContent' => $html,
        'textContent' => $text,
    ];

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    if ($ch === false) {
        return ['ok' => false, 'error' => 'Failed to initialize cURL for Brevo.'];
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'api-key: ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 10,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($response === false) {
        return ['ok' => false, 'error' => 'Brevo curl error: ' . curl_error($ch)];
    }

    $decoded = json_decode($response, true);
    if ($httpCode === 200 || $httpCode === 201 || $httpCode === 202) {
        return [
            'ok'       => true,
            'provider' => 'brevo',
            'id'       => is_array($decoded) ? ($decoded['messageId'] ?? null) : null,
        ];
    }

    return [
        'ok'    => false,
        'error' => "Brevo HTTP {$httpCode}: {$response}",
    ];
}

function sendResetCodeEmail(string $toEmail, string $code): array
{
    $subject = 'Your Kallista password reset code';
    $html    = "<p>Your verification code is:</p><h2 style=\"letter-spacing:4px;\">{$code}</h2><p>This code expires in 15 minutes. If you didn't request this, you can ignore this email.</p>";
    $text    = "Your verification code is: {$code}\nThis code expires in 15 minutes.";

    $resend = sendViaResend($toEmail, $subject, $html, $text);
    if ($resend['ok'] === true) {
        return $resend;
    }

    // Fallback to Brevo HTTPS API if Resend is unconfigured or blocked by sandbox (403).
    $brevo = sendViaBrevo($toEmail, $subject, $html, $text);
    if ($brevo['ok'] === true) {
        return $brevo;
    }

    return [
        'ok'    => false,
        'error' => $resend['error'] . ' | Fallback: ' . $brevo['error'],
    ];
}
