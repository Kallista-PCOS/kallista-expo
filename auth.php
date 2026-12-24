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

    $age       = isset($body['age']) && is_numeric($body['age']) ? (int) $body['age'] : null;
    $cycleRaw  = strtolower(trim((string) ($body['cycle_type'] ?? '')));
    $cycleType = null;
    if (strpos($cycleRaw, 'regular') === 0)        $cycleType = 'regular';
    elseif (strpos($cycleRaw, 'irregular') === 0)  $cycleType = 'irregular';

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
        error_log('Signup SQL error: ' . $e->getMessage());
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
    $forceSend = !empty($body['force_resend']);

    if (!$email) {
        respond(['success' => false, 'message' => 'Email is required.'], 400);
    }

    $db   = getDB();
    $stmt = $db->prepare('SELECT id, email FROM users WHERE LOWER(TRIM(email)) = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user) {
        respond([
            'success' => false,
            'message' => 'We could not find an account with that email address.',
        ], 404);
    }

    if (!$forceSend) {
        $stmt = $db->prepare(
            'SELECT id FROM password_resets
             WHERE user_id = ? AND used = 0 AND created_at > (NOW() - INTERVAL 60 SECOND)
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$user['id']]);
        if ($stmt->fetch()) {
            respond([
                'success'  => true,
                'cooldown' => true,
                'message'  => 'A verification code was already sent within the last 60 seconds. Check your inbox/spam or wait before resending.',
            ]);
        }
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
        error_log('Password reset insert error: ' . $e->getMessage());
        respond(['success' => false, 'message' => 'Could not generate a reset code.'], 500);
    }

    $mailResult = sendResetCodeEmail($user['email'], $code);
    if (!is_array($mailResult) || empty($mailResult['ok'])) {
        $errDetail = is_array($mailResult) ? ($mailResult['error'] ?? 'Unknown mail error') : (string) $mailResult;
        error_log('Password reset email error: ' . $errDetail);
        respond([
            'success' => false,
            'message' => 'Could not send the verification email.',
            'debug'   => $errDetail,
        ], 500);
    }

    if ($pushToken) {
        sendPushNotificationWithCode($pushToken, $code);
    }

    respond([
        'success'   => true,
        'cooldown'  => false,
        'message'   => 'Verification code sent.',
        'email_id'  => $mailResult['id'] ?? null,
    ]);
}

// ── RESET PASSWORD (VERIFY CODE + UPDATE DATABASE) ──────────────────────────
if ($action === 'reset_password') {
    $email    = strtolower(trim((string) ($body['email'] ?? '')));
    $code     = trim((string) ($body['code'] ?? ''));
    $password = (string) ($body['new_password'] ?? '');

    if (!$email || !$code || !$password) {
        respond(['success' => false, 'message' => 'Email, code, and new password are required.'], 400);
    }

    if (strlen($password) < 8) {
        respond(['success' => false, 'message' => 'Password must be at least 8 characters.'], 400);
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

        $stmt = $db->prepare('UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?');
        $stmt->execute([$hash, $user['id']]);

        $stmt = $db->prepare('UPDATE password_resets SET used = 1 WHERE id = ?');
        $stmt->execute([$reset['id']]);

        $db->commit();

        respond(['success' => true, 'message' => 'Password has been updated successfully.']);
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Reset password SQL error: ' . $e->getMessage());
        respond(['success' => false, 'message' => 'Database error occurred.'], 500);
    }
}

// ── UPDATE PROFILE (NAME / AVATAR URL / CYCLE SETTINGS) ─────────────────────
if ($action === 'update_profile') {
    $userId         = (int) ($body['user_id'] ?? 0);
    $name           = trim($body['name'] ?? '');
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
        if (is_string($val)) {
            $trimmed = trim($val);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }
    }

    if (defined($key)) {
        $constVal = trim((string) constant($key));
        if ($constVal !== '') {
            return $constVal;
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

function sendResetCodeEmail(string $toEmail, string $code): array
{
    $apiKey = readEnvOrConst('RESEND_API_KEY', '');
    if ($apiKey === '') {
        return ['ok' => false, 'error' => 'Missing RESEND_API_KEY configuration.'];
    }

    $from = readEnvOrConst('MAIL_FROM', 'Kallista <onboarding@resend.dev>');

    $payload = [
        'from'    => $from,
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
        return ['ok' => false, 'error' => $errorMessage];
    }

    curl_close($ch);

    $decoded = json_decode((string) $response, true);
    if ($httpCode === 200 || $httpCode === 201) {
        error_log('Resend sent ok: ' . ($decoded['id'] ?? 'no-id'));
        return ['ok' => true, 'id' => $decoded['id'] ?? null];
    }

    error_log("Resend API error ({$httpCode}): " . $response);
    return ['ok' => false, 'error' => "HTTP {$httpCode}: {$response}"];
}
