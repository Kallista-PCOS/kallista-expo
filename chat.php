<?php
/**
 * chat.php
 * --------
 * The Node.js socket server handles real-time text message delivery.
 * Image messages go through this file instead (same pattern as
 * community.php's photo uploads) since they need to be saved as real
 * files served over HTTP — after a successful upload here, the app emits
 * a socket event to relay it live to everyone else in the room.
 *
 * Actions:
 *   GET  chat.php?action=list_conversations&user_id=1
 *   GET  chat.php?action=get_messages&room_id=5&user_id=1
 *   GET  chat.php?action=get_room&room_id=5&user_id=1     (is it a DM or a group? who's the other person?)
 *   POST chat.php?action=start_or_get_dm   { user_id, other_user_id }
 *   POST chat.php?action=create_group      { user_id, name, participant_ids: [2,3,4] }
 *   POST chat.php?action=send_image        { user_id, room_id, image_base64, reply_to_text, reply_to_image }
 *   POST chat.php?action=send_message      { user_id, room_id, text, reply_to_text, reply_to_image }
 *   GET  chat.php?action=list_users&user_id=1&search=so[&exclude_room_id=5]
 *   POST chat.php?action=add_participants  { user_id, room_id, participant_ids: [5,6] }   (admins only)
 *   POST chat.php?action=remove_participant { user_id, room_id, target_user_id }          (admins only)
 *   POST chat.php?action=set_admin          { user_id, room_id, target_user_id, is_admin }  (admins only; only the creator can demote)
 */

require_once 'config.php';
$pdo = getDB();
$pdo->exec("SET time_zone = '+08:00'");

// Group photos live in chat_group_images (see group_image.php).
$pdo->exec("
  CREATE TABLE IF NOT EXISTS chat_group_images (
    room_id INT NOT NULL PRIMARY KEY,
    image_path VARCHAR(255) NOT NULL,
    updated_by INT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
  )
");

// Extra admins of a group. The creator (chat_rooms.created_by) is always an admin
// and doesn't need a row here.
$pdo->exec("
  CREATE TABLE IF NOT EXISTS chat_group_admins (
    room_id INT NOT NULL,
    user_id INT NOT NULL,
    added_by INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (room_id, user_id)
  )
");

$action = $_GET['action'] ?? '';

function fail($message, $code = 400) {
  http_response_code($code);
  echo json_encode(["success" => false, "message" => $message]);
  exit;
}

function isGroupCreator($pdo, $roomId, $userId) {
  $s = $pdo->prepare("SELECT 1 FROM chat_rooms WHERE id = ? AND is_group = 1 AND created_by = ?");
  $s->execute([$roomId, $userId]);
  return (bool)$s->fetch();
}

function isGroupAdmin($pdo, $roomId, $userId) {
  if (isGroupCreator($pdo, $roomId, $userId)) return true;
  $s = $pdo->prepare("SELECT 1 FROM chat_group_admins WHERE room_id = ? AND user_id = ?");
  $s->execute([$roomId, $userId]);
  return (bool)$s->fetch();
}

// "Sabrina52, Kallista52 +2" — who else is in a room, for rooms that have no real name.
function memberNamesLabel($pdo, $roomId, $userId, $show = 3) {
  $s = $pdo->prepare("
    SELECT COALESCE(NULLIF(u.name, ''), SUBSTRING_INDEX(u.email, '@', 1)) AS name
    FROM chat_participants cp JOIN users u ON u.id = cp.user_id
    WHERE cp.room_id = ? AND cp.user_id != ?
    ORDER BY name
  ");
  $s->execute([$roomId, $userId]);
  $names = $s->fetchAll(PDO::FETCH_COLUMN);
  if (!$names) return null;
  $label = implode(', ', array_slice($names, 0, $show));
  if (count($names) > $show) $label .= ' +' . (count($names) - $show);
  return $label;
}

switch ($action) {

  case 'list_conversations': {
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$userId) fail("Missing user_id");

    $stmt = $pdo->prepare("
      SELECT
        r.id AS room_id,
        r.is_group,
        r.name AS group_name,
        (SELECT image_path FROM chat_group_images WHERE room_id = r.id) AS group_image,
        (SELECT text FROM chat_messages WHERE room_id = r.id ORDER BY created_at DESC LIMIT 1) AS last_message,
        (SELECT image_path FROM chat_messages WHERE room_id = r.id ORDER BY created_at DESC LIMIT 1) AS last_image,
        (SELECT created_at FROM chat_messages WHERE room_id = r.id ORDER BY created_at DESC LIMIT 1) AS last_message_at,
        (SELECT sender_id FROM chat_messages WHERE room_id = r.id ORDER BY created_at DESC LIMIT 1) AS last_message_sender_id,
        (SELECT COALESCE(NULLIF(u4.name, ''), SUBSTRING_INDEX(u4.email, '@', 1))
           FROM chat_messages m4 JOIN users u4 ON u4.id = m4.sender_id
           WHERE m4.room_id = r.id ORDER BY m4.created_at DESC LIMIT 1) AS last_message_sender_name
      FROM chat_rooms r
      INNER JOIN chat_participants cp ON cp.room_id = r.id
      WHERE cp.user_id = ?
      ORDER BY last_message_at DESC
    ");
    $stmt->execute([$userId]);
    $rooms = $stmt->fetchAll();

    foreach ($rooms as &$room) {
      $room['is_group'] = intval($room['is_group']);
      if (empty($room['last_message']) && !empty($room['last_image'])) {
        $room['last_message'] = '📷 Photo';
      }
      if (!$room['is_group']) {
        $otherStmt = $pdo->prepare("
          SELECT u.id, COALESCE(NULLIF(u.name, ''), SUBSTRING_INDEX(u.email, '@', 1)) AS name, u.avatar
          FROM chat_participants cp
          JOIN users u ON u.id = cp.user_id
          WHERE cp.room_id = ? AND cp.user_id != ?
          LIMIT 1
        ");
        $otherStmt->execute([$room['room_id'], $userId]);
        $room['other_user'] = $otherStmt->fetch() ?: null;
        $room['participant_count'] = null;
      } else {
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM chat_participants WHERE room_id = ?");
        $countStmt->execute([$room['room_id']]);
        $room['participant_count'] = intval($countStmt->fetchColumn());
        $room['other_user'] = null;
        $room['member_names'] = memberNamesLabel($pdo, $room['room_id'], $userId);
      }
    }

    respond(["success" => true, "conversations" => $rooms]);
    break;
  }

  case 'get_messages': {
    $roomId = intval($_GET['room_id'] ?? 0);
    $userId = intval($_GET['user_id'] ?? 0);
    $limit  = intval($_GET['limit'] ?? 50);
    if (!$roomId || !$userId) fail("Missing room_id or user_id");

    $check = $pdo->prepare("SELECT 1 FROM chat_participants WHERE room_id = ? AND user_id = ?");
    $check->execute([$roomId, $userId]);
    if (!$check->fetch()) fail("Not a participant of this room", 403);

    $stmt = $pdo->prepare("
      SELECT m.id, m.sender_id, COALESCE(NULLIF(u.name, ''), SUBSTRING_INDEX(u.email, '@', 1)) AS sender_name, 
             u.avatar AS sender_avatar,
             m.text, m.image_path, m.reply_to_text, m.reply_to_image, m.created_at
      FROM chat_messages m
      JOIN users u ON u.id = m.sender_id
      WHERE m.room_id = ?
      ORDER BY m.created_at DESC
      LIMIT ?
    ");
    $stmt->bindValue(1, $roomId, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $messages = array_reverse($stmt->fetchAll());

    $mark = $pdo->prepare("UPDATE chat_participants SET last_read_at = NOW() WHERE room_id = ? AND user_id = ?");
    $mark->execute([$roomId, $userId]);

    respond(["success" => true, "messages" => $messages]);
    break;
  }

  case 'start_or_get_dm': {
    $input = getBody();
    $userId      = intval($input['user_id'] ?? 0);
    $otherUserId = intval($input['other_user_id'] ?? 0);
    if (!$userId || !$otherUserId || $userId === $otherUserId) fail("Invalid user_id/other_user_id");

    $find = $pdo->prepare("
      SELECT r.id
      FROM chat_rooms r
      WHERE r.is_group = 0
        AND r.id IN (SELECT room_id FROM chat_participants WHERE user_id = ?)
        AND r.id IN (SELECT room_id FROM chat_participants WHERE user_id = ?)
      LIMIT 1
    ");
    $find->execute([$userId, $otherUserId]);
    $existing = $find->fetch();

    if ($existing) {
      respond(["success" => true, "room_id" => intval($existing['id']), "created" => false]);
    }

    try {
      $pdo->beginTransaction();
      $insertRoom = $pdo->prepare("INSERT INTO chat_rooms (is_group, created_by) VALUES (0, ?)");
      $insertRoom->execute([$userId]);
      $roomId = $pdo->lastInsertId();

      $ins = $pdo->prepare("INSERT INTO chat_participants (room_id, user_id) VALUES (?, ?), (?, ?)");
      $ins->execute([$roomId, $userId, $roomId, $otherUserId]);

      $pdo->commit();
      respond(["success" => true, "room_id" => intval($roomId), "created" => true]);
    } catch (Exception $e) {
      $pdo->rollBack();
      fail("Could not create conversation", 500);
    }
    break;
  }

  case 'create_group': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $name   = trim($input['name'] ?? '');
    $participantIds = array_unique(array_map('intval', $input['participant_ids'] ?? []));

    if (!$userId) fail("Missing user_id");
    if ($name === '') fail("Please give the group a name");
    if (count($participantIds) < 1) fail("Please choose at least one other person to add");

    $participantIds = array_diff($participantIds, [$userId]);

    try {
      $pdo->beginTransaction();

      $insertRoom = $pdo->prepare("INSERT INTO chat_rooms (is_group, name, created_by) VALUES (1, ?, ?)");
      $insertRoom->execute([$name, $userId]);
      $roomId = $pdo->lastInsertId();

      $insertParticipant = $pdo->prepare("INSERT INTO chat_participants (room_id, user_id) VALUES (?, ?)");
      $insertParticipant->execute([$roomId, $userId]);
      foreach ($participantIds as $pid) {
        $insertParticipant->execute([$roomId, $pid]);
      }

      $pdo->commit();
      respond(["success" => true, "room_id" => intval($roomId), "name" => $name]);
    } catch (Exception $e) {
      $pdo->rollBack();
      fail("Could not create group", 500);
    }
    break;
  }

  case 'send_image': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $roomId = intval($input['room_id'] ?? 0);
    $imageBase64 = $input['image_base64'] ?? null;
    $caption = trim($input['caption'] ?? '');
    
    $replyToText  = trim($input['reply_to_text'] ?? '') ?: null;
    $replyToImage = trim($input['reply_to_image'] ?? '') ?: null;

    if (!$userId || !$roomId) fail("Missing user_id or room_id");
    if (!$imageBase64) fail("No image provided");

    $check = $pdo->prepare("SELECT 1 FROM chat_participants WHERE room_id = ? AND user_id = ?");
    $check->execute([$roomId, $userId]);
    if (!$check->fetch()) fail("Not a participant of this room", 403);

    $uploadDir = __DIR__ . '/uploads/chat';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) fail("Could not create upload folder", 500);

    $clean = preg_replace('#^data:image/\w+;base64,#', '', $imageBase64);
    $binary = base64_decode($clean);
    if ($binary === false) fail("Invalid image data");

    $filename = uniqid('chat_', true) . '.jpg';
    if (file_put_contents("$uploadDir/$filename", $binary) === false) fail("Could not save the image", 500);
    $imagePath = "uploads/chat/$filename";

    $stmt = $pdo->prepare("INSERT INTO chat_messages (room_id, sender_id, text, image_path, reply_to_text, reply_to_image) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$roomId, $userId, $caption, $imagePath, $replyToText, $replyToImage]);
    $messageId = $pdo->lastInsertId();

    $userStmt = $pdo->prepare("SELECT COALESCE(NULLIF(name, ''), SUBSTRING_INDEX(email, '@', 1)) AS name, avatar FROM users WHERE id = ?");
    $userStmt->execute([$userId]);
    $senderRow = $userStmt->fetch();
    $senderName = $senderRow['name'] ?? null;
    $senderAvatar = $senderRow['avatar'] ?? null;

    $nowStmt = $pdo->query("SELECT NOW() AS now");
    $now = $nowStmt->fetch()['now'];

    respond(["success" => true, "message" => [
      "id" => intval($messageId),
      "room_id" => $roomId,
      "sender_id" => $userId,
      "sender_name" => $senderName,
      "sender_avatar" => $senderAvatar,
      "text" => $caption,
      "image_path" => $imagePath,
      "reply_to_text" => $replyToText,
      "reply_to_image" => $replyToImage,
      "created_at" => $now,
    ]]);
    break;
  }

  case 'get_room': {
    $roomId = intval($_GET['room_id'] ?? 0);
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$roomId || !$userId) fail("Missing room_id or user_id");

    $check = $pdo->prepare("SELECT 1 FROM chat_participants WHERE room_id = ? AND user_id = ?");
    $check->execute([$roomId, $userId]);
    if (!$check->fetch()) fail("Not a participant of this room", 403);

    $stmt = $pdo->prepare("
      SELECT r.id AS room_id, r.is_group, r.name AS group_name, r.created_by,
             (SELECT image_path FROM chat_group_images WHERE room_id = r.id) AS group_image
      FROM chat_rooms r WHERE r.id = ?
    ");
    $stmt->execute([$roomId]);
    $room = $stmt->fetch();
    if (!$room) fail("Room not found", 404);

    $room['is_group'] = intval($room['is_group']);

    if ($room['is_group']) {
      $countStmt = $pdo->prepare("SELECT COUNT(*) FROM chat_participants WHERE room_id = ?");
      $countStmt->execute([$roomId]);
      $room['participant_count'] = intval($countStmt->fetchColumn());
      $room['other_user'] = null;
      $room['member_names'] = memberNamesLabel($pdo, $roomId, $userId);
      $room['you_are_admin'] = isGroupAdmin($pdo, $roomId, $userId);
      $room['you_are_creator'] = isGroupCreator($pdo, $roomId, $userId);
    } else {
      $otherStmt = $pdo->prepare("
        SELECT u.id, COALESCE(NULLIF(u.name, ''), SUBSTRING_INDEX(u.email, '@', 1)) AS name, u.avatar
        FROM chat_participants cp JOIN users u ON u.id = cp.user_id
        WHERE cp.room_id = ? AND cp.user_id != ? LIMIT 1
      ");
      $otherStmt->execute([$roomId, $userId]);
      $room['other_user'] = $otherStmt->fetch() ?: null;
      $room['participant_count'] = null;
      $room['you_are_admin'] = false;
      $room['you_are_creator'] = false;
    }

    respond(["success" => true, "room" => $room]);
    break;
  }

  case 'get_participants': {
    $roomId = intval($_GET['room_id'] ?? 0);
    $userId = intval($_GET['user_id'] ?? 0);
    if (!$roomId || !$userId) fail("Missing room_id or user_id");

    $check = $pdo->prepare("SELECT 1 FROM chat_participants WHERE room_id = ? AND user_id = ?");
    $check->execute([$roomId, $userId]);
    if (!$check->fetch()) fail("Not a participant of this room", 403);

    $stmt = $pdo->prepare("
      SELECT u.id, COALESCE(NULLIF(u.name, ''), SUBSTRING_INDEX(u.email, '@', 1)) AS name, u.avatar,
             (u.id = r.created_by) AS is_creator,
             (u.id = r.created_by OR EXISTS (
                SELECT 1 FROM chat_group_admins a WHERE a.room_id = cp.room_id AND a.user_id = u.id
             )) AS is_admin
      FROM chat_participants cp
      JOIN users u ON u.id = cp.user_id
      JOIN chat_rooms r ON r.id = cp.room_id
      WHERE cp.room_id = ? AND cp.user_id != ?
      ORDER BY is_admin DESC, name
    ");
    $stmt->execute([$roomId, $userId]);
    $participants = $stmt->fetchAll();
    foreach ($participants as &$pt) {
      $pt['is_admin'] = intval($pt['is_admin']);
      $pt['is_creator'] = intval($pt['is_creator']);
    }
    unset($pt);

    respond([
      "success" => true,
      "participants" => $participants,
      "you_are_admin" => isGroupAdmin($pdo, $roomId, $userId),
      "you_are_creator" => isGroupCreator($pdo, $roomId, $userId),
    ]);
    break;
  }

  case 'edit_message': {
    $input = getBody();
    $messageId = intval($input['message_id'] ?? 0);
    $userId = intval($input['user_id'] ?? 0);
    $newText = trim($input['text'] ?? '');
    if (!$messageId || !$userId) fail("Missing message_id or user_id");
    if ($newText === '') fail("Message can't be empty");

    $stmt = $pdo->prepare("SELECT room_id, sender_id FROM chat_messages WHERE id = ?");
    $stmt->execute([$messageId]);
    $msg = $stmt->fetch();
    if (!$msg) fail("Message not found", 404);
    if (intval($msg['sender_id']) !== $userId) fail("You can only edit your own messages", 403);

    $pdo->prepare("UPDATE chat_messages SET text = ? WHERE id = ?")->execute([$newText, $messageId]);

    respond(["success" => true, "message_id" => $messageId, "room_id" => intval($msg['room_id']), "text" => $newText]);
    break;
  }

  case 'delete_message': {
    $input = getBody();
    $messageId = intval($input['message_id'] ?? 0);
    $userId = intval($input['user_id'] ?? 0);
    if (!$messageId || !$userId) fail("Missing message_id or user_id");

    $stmt = $pdo->prepare("SELECT room_id, sender_id FROM chat_messages WHERE id = ?");
    $stmt->execute([$messageId]);
    $msg = $stmt->fetch();
    if (!$msg) fail("Message not found", 404);
    if (intval($msg['sender_id']) !== $userId) fail("You can only delete your own messages", 403);

    $pdo->prepare("DELETE FROM chat_messages WHERE id = ?")->execute([$messageId]);

    respond(["success" => true, "message_id" => $messageId, "room_id" => intval($msg['room_id'])]);
    break;
  }

  case 'list_users': {
    $userId = intval($_GET['user_id'] ?? 0);
    $search = trim($_GET['search'] ?? '');
    $excludeRoomId = intval($_GET['exclude_room_id'] ?? 0); // hide people already in this room
    if (!$userId) fail("Missing user_id");

    $sql = "SELECT id, COALESCE(NULLIF(name, ''), SUBSTRING_INDEX(email, '@', 1)) AS name, avatar, email FROM users WHERE id != ?";
    $params = [$userId];

    if ($excludeRoomId) {
      $sql .= " AND id NOT IN (SELECT user_id FROM chat_participants WHERE room_id = ?)";
      $params[] = $excludeRoomId;
    }
    if ($search !== '') {
      $sql .= " AND (name LIKE ? OR email LIKE ?)";
      $like = "%$search%";
      $params[] = $like;
      $params[] = $like;
    }
    $sql .= " LIMIT 30";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    respond(["success" => true, "users" => $stmt->fetchAll()]);
    break;
  }

  case 'add_participants': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $roomId = intval($input['room_id'] ?? 0);
    $newIds = array_unique(array_map('intval', $input['participant_ids'] ?? []));
    $newIds = array_values(array_filter($newIds, fn($id) => $id > 0 && $id !== $userId));

    if (!$userId || !$roomId) fail("Missing user_id or room_id");
    if (count($newIds) < 1) fail("Please choose at least one person to add");

    // Only group chats can grow, and only by someone already inside.
    $room = $pdo->prepare("SELECT is_group FROM chat_rooms WHERE id = ?");
    $room->execute([$roomId]);
    $roomRow = $room->fetch();
    if (!$roomRow) fail("Group not found", 404);
    if (!intval($roomRow['is_group'])) fail("You can only add people to a group chat");

    $check = $pdo->prepare("SELECT 1 FROM chat_participants WHERE room_id = ? AND user_id = ?");
    $check->execute([$roomId, $userId]);
    if (!$check->fetch()) fail("Not a participant of this room", 403);
    if (!isGroupAdmin($pdo, $roomId, $userId)) fail("Only group admins can add people", 403);

    try {
      $pdo->beginTransaction();

      $exists = $pdo->prepare("SELECT 1 FROM chat_participants WHERE room_id = ? AND user_id = ?");
      $userExists = $pdo->prepare("SELECT 1 FROM users WHERE id = ?");
      $insert = $pdo->prepare("INSERT INTO chat_participants (room_id, user_id) VALUES (?, ?)");

      $added = 0;
      foreach ($newIds as $pid) {
        $userExists->execute([$pid]);
        if (!$userExists->fetch()) continue;      // unknown user
        $exists->execute([$roomId, $pid]);
        if ($exists->fetch()) continue;           // already in the group
        $insert->execute([$roomId, $pid]);
        $added++;
      }

      $pdo->commit();
    } catch (Exception $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      fail("Could not add people", 500);
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM chat_participants WHERE room_id = ?");
    $countStmt->execute([$roomId]);

    respond([
      "success" => true,
      "added" => $added,
      "participant_count" => intval($countStmt->fetchColumn()),
    ]);
    break;
  }

  case 'remove_participant': {
    $input = getBody();
    $userId   = intval($input['user_id'] ?? 0);
    $roomId   = intval($input['room_id'] ?? 0);
    $targetId = intval($input['target_user_id'] ?? 0);
    if (!$userId || !$roomId || !$targetId) fail("Missing user_id, room_id or target_user_id");
    if ($targetId === $userId) fail("You can't remove yourself here");

    $room = $pdo->prepare("SELECT is_group FROM chat_rooms WHERE id = ?");
    $room->execute([$roomId]);
    $roomRow = $room->fetch();
    if (!$roomRow || !intval($roomRow['is_group'])) fail("Group not found", 404);

    if (!isGroupAdmin($pdo, $roomId, $userId)) fail("Only group admins can remove people", 403);
    if (isGroupCreator($pdo, $roomId, $targetId)) fail("The group creator can't be removed", 403);
    // Admins can remove regular members; only the creator can remove another admin.
    if (isGroupAdmin($pdo, $roomId, $targetId) && !isGroupCreator($pdo, $roomId, $userId)) {
      fail("Only the group creator can remove another admin", 403);
    }

    $pdo->prepare("DELETE FROM chat_participants WHERE room_id = ? AND user_id = ?")->execute([$roomId, $targetId]);
    $pdo->prepare("DELETE FROM chat_group_admins WHERE room_id = ? AND user_id = ?")->execute([$roomId, $targetId]);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM chat_participants WHERE room_id = ?");
    $countStmt->execute([$roomId]);

    respond(["success" => true, "participant_count" => intval($countStmt->fetchColumn())]);
    break;
  }

  case 'set_admin': {
    $input = getBody();
    $userId   = intval($input['user_id'] ?? 0);
    $roomId   = intval($input['room_id'] ?? 0);
    $targetId = intval($input['target_user_id'] ?? 0);
    $makeAdmin = !empty($input['is_admin']);
    if (!$userId || !$roomId || !$targetId) fail("Missing user_id, room_id or target_user_id");

    $room = $pdo->prepare("SELECT is_group FROM chat_rooms WHERE id = ?");
    $room->execute([$roomId]);
    $roomRow = $room->fetch();
    if (!$roomRow || !intval($roomRow['is_group'])) fail("Group not found", 404);

    if (!isGroupAdmin($pdo, $roomId, $userId)) fail("Only group admins can change admins", 403);

    $inRoom = $pdo->prepare("SELECT 1 FROM chat_participants WHERE room_id = ? AND user_id = ?");
    $inRoom->execute([$roomId, $targetId]);
    if (!$inRoom->fetch()) fail("That person isn't in this group", 404);

    if ($makeAdmin) {
      $pdo->prepare("INSERT IGNORE INTO chat_group_admins (room_id, user_id, added_by) VALUES (?, ?, ?)")
          ->execute([$roomId, $targetId, $userId]);
    } else {
      // Only the creator can take admin rights away, and never from themselves.
      if (!isGroupCreator($pdo, $roomId, $userId)) fail("Only the group creator can remove an admin", 403);
      if (isGroupCreator($pdo, $roomId, $targetId)) fail("The group creator is always an admin", 403);
      $pdo->prepare("DELETE FROM chat_group_admins WHERE room_id = ? AND user_id = ?")->execute([$roomId, $targetId]);
    }

    respond(["success" => true, "target_user_id" => $targetId, "is_admin" => $makeAdmin ? 1 : 0]);
    break;
  }

  case 'send_message': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $roomId = intval($input['room_id'] ?? 0);
    $text   = trim($input['text'] ?? '');
    $replyToText  = trim($input['reply_to_text'] ?? '');
    $replyToImage = trim($input['reply_to_image'] ?? '');
    $replyToText  = $replyToText  !== '' ? $replyToText  : null;
    $replyToImage = $replyToImage !== '' ? $replyToImage : null;

    if (!$userId || !$roomId) fail("Missing user_id or room_id");
    if ($text === '') fail("Message can't be empty");

    $check = $pdo->prepare("SELECT 1 FROM chat_participants WHERE room_id = ? AND user_id = ?");
    $check->execute([$roomId, $userId]);
    if (!$check->fetch()) fail("Not a participant of this room", 403);

    $stmt = $pdo->prepare("INSERT INTO chat_messages (room_id, sender_id, text, reply_to_text, reply_to_image) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$roomId, $userId, $text, $replyToText, $replyToImage]);
    $messageId = $pdo->lastInsertId();

    $userStmt = $pdo->prepare("SELECT COALESCE(NULLIF(name, ''), SUBSTRING_INDEX(email, '@', 1)) AS name, avatar FROM users WHERE id = ?");
    $userStmt->execute([$userId]);
    $sender = $userStmt->fetch();

    $now = $pdo->query("SELECT NOW() AS now")->fetch()['now'];

    respond(["success" => true, "message" => [
      "id" => intval($messageId),
      "room_id" => $roomId,
      "sender_id" => $userId,
      "sender_name" => $sender['name'] ?? null,
      "sender_avatar" => $sender['avatar'] ?? null,
      "text" => $text,
      "image_path" => null,
      "reply_to_text" => $replyToText,
      "reply_to_image" => $replyToImage,
      "created_at" => $now,
    ]]);
    break;
  }

  default:
    fail("Unknown action", 404);
}
