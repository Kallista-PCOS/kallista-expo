<?php
// ─── Avatar Upload — /kallista-api/upload_avatar.php ────────────────────────
// POST multipart/form-data:
//   user_id  (text field)
//   avatar   (file field — the image)
//
// Saves the image to /uploads/avatars/ and updates users.avatar with a
// public URL pointing at it. Returns that URL so the client can update
// its local state immediately without waiting for a fresh login.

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

// Use getimagesize() rather than trusting the client-supplied mime type,
// since that can be spoofed — this actually reads the file header.
$imageInfo = @getimagesize($file['tmp_name']);
if ($imageInfo === false || !isset($allowedTypes[$imageInfo['mime']])) {
    respond(['success' => false, 'message' => 'File must be a JPG, PNG, or WEBP image.'], 400);
}
$extension = $allowedTypes[$imageInfo['mime']];

// ── Save to disk ─────────────────────────────────────────────────────────
$uploadDir = __DIR__ . '/uploads/avatars';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// Filename includes user_id + a random suffix, so re-uploading doesn't
// collide with a cached copy of the old file at the same URL.
$filename = 'user' . $userId . '_' . bin2hex(random_bytes(6)) . '.' . $extension;
$destPath = $uploadDir . '/' . $filename;

if (!move_uploaded_file($file['tmp_name'], $destPath)) {
    respond(['success' => false, 'message' => 'Could not save the uploaded image.'], 500);
}

// ── Build the public URL ─────────────────────────────────────────────────
// Derived from the current request. Behind ngrok the request arrives as
// plain http, so also honour X-Forwarded-Proto and use https when ngrok
// says the public request was https.
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$scheme     = $isHttps ? 'https' : 'http';
$host       = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'];
$scriptDir  = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$avatarUrl  = "{$scheme}://{$host}{$scriptDir}/uploads/avatars/{$filename}";

// ── Update the database, and clean up the previous avatar file if any ────
$db = getDB();
$stmt = $db->prepare('SELECT avatar FROM users WHERE id = ?');
$stmt->execute([$userId]);
$existing = $stmt->fetch();

$stmt = $db->prepare('UPDATE users SET avatar = ? WHERE id = ?');
$stmt->execute([$avatarUrl, $userId]);

if (!empty($existing['avatar'])) {
    $oldFilename = basename(parse_url($existing['avatar'], PHP_URL_PATH));
    $oldPath = $uploadDir . '/' . $oldFilename;
    // Only delete if it's actually inside our avatars folder — guards
    // against a malformed old value ever causing a delete elsewhere.
    if ($oldFilename && is_file($oldPath) && dirname(realpath($oldPath)) === realpath($uploadDir)) {
        @unlink($oldPath);
    }
}

respond(['success' => true, 'avatar' => $avatarUrl]);