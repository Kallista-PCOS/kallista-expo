<?php
// ─── Avatar Upload — /kallista-api/upload_avatar.php ────────────────────────
// POST multipart/form-data:
//   user_id  (text field)
//   avatar   (file field — the image)
//
// Uploads to Cloudinary when CLOUDINARY_CLOUD_NAME + CLOUDINARY_UPLOAD_PRESET
// are configured (persistent across Railway redeploys), with a local disk
// fallback for local/hotspot development.

require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'POST required.'], 405);
}

$userId = (int) ($_POST['user_id'] ?? 0);
if (!$userId) {
    respond(['success' => false, 'message' => 'Missing user_id.'], 400);
}

if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
    respond(['success' => false, 'message' => 'No image uploaded, or upload failed.'], 400);
}

$file = $_FILES['avatar'];

// ── Basic validation ─────────────────────────────────────────────────────
$maxBytes = 5 * 1024 * 1024; // 5 MB
if ($file['size'] > $maxBytes) {
    respond(['success' => false, 'message' => 'Image is too large (max 5MB).'], 400);
}

$allowedTypes = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];

$imageInfo = @getimagesize($file['tmp_name']);
if ($imageInfo === false || !isset($allowedTypes[$imageInfo['mime']])) {
    respond(['success' => false, 'message' => 'File must be a JPG, PNG, or WEBP image.'], 400);
}
$extension = $allowedTypes[$imageInfo['mime']];

$db = getDB();
$stmt = $db->prepare('SELECT avatar FROM users WHERE id = ?');
$stmt->execute([$userId]);
$existing = $stmt->fetch();

$cloudName    = trim((string) (getenv('CLOUDINARY_CLOUD_NAME') ?: ($_ENV['CLOUDINARY_CLOUD_NAME'] ?? '')));
$uploadPreset = trim((string) (getenv('CLOUDINARY_UPLOAD_PRESET') ?: ($_ENV['CLOUDINARY_UPLOAD_PRESET'] ?? '')));
$folder       = trim((string) (getenv('CLOUDINARY_AVATAR_FOLDER') ?: 'kallista/avatars'));

$avatarUrl = null;
$storage   = 'local';

// ── 1. Persistent external storage (Cloudinary) ──────────────────────────
if ($cloudName !== '' && $uploadPreset !== '') {
    $endpoint = "https://api.cloudinary.com/v1_1/{$cloudName}/image/upload";
    $publicId = 'user_' . $userId . '_' . bin2hex(random_bytes(5));

    $postFields = [
        'file'          => new CURLFile($file['tmp_name'], $imageInfo['mime'], "avatar.{$extension}"),
        'upload_preset' => $uploadPreset,
        'folder'        => $folder,
        'public_id'     => $publicId,
    ];

    $ch = curl_init($endpoint);
    if ($ch === false) {
        respond(['success' => false, 'message' => 'Failed to initialize upload client.'], 500);
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $postFields,
        CURLOPT_TIMEOUT        => 20,
    ]);

    $rawResponse = curl_exec($ch);
    $httpCode    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($rawResponse === false) {
        error_log('Cloudinary upload curl error: ' . curl_error($ch));
        respond(['success' => false, 'message' => 'Cloud upload failed.'], 502);
    }

    $decoded = json_decode($rawResponse, true);
    if ($httpCode < 200 || $httpCode >= 300 || empty($decoded['secure_url'])) {
        error_log("Cloudinary upload HTTP {$httpCode}: {$rawResponse}");
        respond(['success' => false, 'message' => 'Cloud upload rejected the image.'], 502);
    }

    $avatarUrl = (string) $decoded['secure_url'];
    $storage   = 'cloudinary';
} else {
    // ── 2. Local disk fallback (ephemeral on Railway without a Volume) ──
    $uploadDir = __DIR__ . '/uploads/avatars';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        respond(['success' => false, 'message' => 'Could not create upload directory.'], 500);
    }

    $filename = 'user' . $userId . '_' . bin2hex(random_bytes(6)) . '.' . $extension;
    $destPath = $uploadDir . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        respond(['success' => false, 'message' => 'Could not save the uploaded image.'], 500);
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme    = $isHttps ? 'https' : 'http';
    $host      = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'];
    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    $avatarUrl = "{$scheme}://{$host}{$scriptDir}/uploads/avatars/{$filename}";

    // Clean up previous local avatar file only when it was stored locally.
    if (!empty($existing['avatar']) && strpos($existing['avatar'], '/uploads/avatars/') !== false) {
        $oldFilename = basename((string) parse_url($existing['avatar'], PHP_URL_PATH));
        $oldPath     = $uploadDir . '/' . $oldFilename;
        $realUpload  = realpath($uploadDir);
        $realOld     = realpath($oldPath);
        if ($oldFilename && $realUpload && $realOld && dirname($realOld) === $realUpload && is_file($realOld)) {
            @unlink($realOld);
        }
    }
}

// ── Save permanent URL in MySQL ──────────────────────────────────────────
$stmt = $db->prepare('UPDATE users SET avatar = ?, updated_at = NOW() WHERE id = ?');
$stmt->execute([$avatarUrl, $userId]);

respond([
    'success' => true,
    'avatar'  => $avatarUrl,
    'storage' => $storage,
]);
