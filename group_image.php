<?php
/**
 * group_image.php
 * ---------------
 * Photo for a group chat. Any member can add, change or remove it.
 * Self-contained: creates its own table, so chat.php is not touched.
 *
 *   GET  group_image.php?action=list&user_id=1             -> images for all my groups
 *   GET  group_image.php?action=get&room_id=5&user_id=1    -> image for one group
 *   POST group_image.php?action=set    { user_id, room_id, image_base64 }
 *   POST group_image.php?action=remove { user_id, room_id }
 *
 * Put this file next to chat.php (same folder as config.php).
 */

require_once 'config.php';
$pdo = getDB();

$pdo->exec("
  CREATE TABLE IF NOT EXISTS chat_group_images (
    room_id INT NOT NULL PRIMARY KEY,
    image_path VARCHAR(255) NOT NULL,
    updated_by INT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
  )
");

function gfail($message, $code = 400) {
  http_response_code($code);
  echo json_encode(["success" => false, "message" => $message]);
  exit;
}

function requireGroupMember($pdo, $roomId, $userId) {
  if (!$roomId || !$userId) gfail("Missing room_id or user_id");
  $q = $pdo->prepare("
    SELECT 1 FROM chat_participants cp
    JOIN chat_rooms r ON r.id = cp.room_id
    WHERE cp.room_id = ? AND cp.user_id = ? AND r.is_group = 1
  ");
  $q->execute([$roomId, $userId]);
  if (!$q->fetch()) gfail("Not a member of this group", 403);
}

function deleteOldFile($path) {
  if ($path && strpos($path, 'uploads/groups/') === 0) {
    $full = __DIR__ . '/' . $path;
    if (is_file($full)) @unlink($full);
  }
}

$action = $_GET['action'] ?? '';

switch ($action) {

  case 'list': {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) gfail("Missing user_id");
    $stmt = $pdo->prepare("
      SELECT gi.room_id, gi.image_path
      FROM chat_group_images gi
      JOIN chat_participants cp ON cp.room_id = gi.room_id
      WHERE cp.user_id = ?
    ");
    $stmt->execute([$userId]);
    respond(["success" => true, "images" => $stmt->fetchAll()]);
    break;
  }

  case 'get': {
    $roomId = intval($_GET['room_id'] ?? 0);
    $userId = intval($_GET['user_id'] ?? 0);
    requireGroupMember($pdo, $roomId, $userId);
    $stmt = $pdo->prepare("SELECT image_path FROM chat_group_images WHERE room_id = ?");
    $stmt->execute([$roomId]);
    $row = $stmt->fetch();
    respond(["success" => true, "image_path" => $row ? $row['image_path'] : null]);
    break;
  }

  case 'set': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $roomId = intval($input['room_id'] ?? 0);
    $b64    = $input['image_base64'] ?? null;
    requireGroupMember($pdo, $roomId, $userId);
    if (!$b64) gfail("No image provided");

    $clean  = preg_replace('#^data:image/\w+;base64,#', '', $b64);
    $binary = base64_decode($clean, true);
    if ($binary === false || strlen($binary) === 0) gfail("Invalid image data");
    if (strlen($binary) > 5 * 1024 * 1024) gfail("Image is too large (max 5MB).");

    $info = @getimagesizefromstring($binary);
    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if ($info === false || !isset($types[$info['mime']])) gfail("File must be a JPG, PNG or WEBP image.");

    $dir = __DIR__ . '/uploads/groups';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $filename = 'group' . $roomId . '_' . bin2hex(random_bytes(6)) . '.' . $types[$info['mime']];
    if (file_put_contents("$dir/$filename", $binary) === false) gfail("Could not save the image.", 500);
    $path = "uploads/groups/$filename";

    $old = $pdo->prepare("SELECT image_path FROM chat_group_images WHERE room_id = ?");
    $old->execute([$roomId]);
    $oldRow = $old->fetch();

    $pdo->prepare("
      INSERT INTO chat_group_images (room_id, image_path, updated_by) VALUES (?, ?, ?)
      ON DUPLICATE KEY UPDATE image_path = VALUES(image_path), updated_by = VALUES(updated_by)
    ")->execute([$roomId, $path, $userId]);

    if ($oldRow) deleteOldFile($oldRow['image_path']);
    respond(["success" => true, "image_path" => $path]);
    break;
  }

  case 'remove': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $roomId = intval($input['room_id'] ?? 0);
    requireGroupMember($pdo, $roomId, $userId);
    $old = $pdo->prepare("SELECT image_path FROM chat_group_images WHERE room_id = ?");
    $old->execute([$roomId]);
    $oldRow = $old->fetch();
    $pdo->prepare("DELETE FROM chat_group_images WHERE room_id = ?")->execute([$roomId]);
    if ($oldRow) deleteOldFile($oldRow['image_path']);
    respond(["success" => true, "image_path" => null]);
    break;
  }

  default:
    gfail("Unknown action", 404);
}
