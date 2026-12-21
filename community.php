<?php
/**
 * community.php
 * -------------
 * Real, persisted community feed.
 *
 * Actions:
 *   GET  community.php?action=list_posts&user_id=1&tab=Hot|My Posts|Saved&search=
 *   POST community.php?action=create_post   { user_id, text, image_base64? }
 *   POST community.php?action=toggle_like    { user_id, post_id }
 *   POST community.php?action=add_comment    { user_id, post_id, text }
 *   POST community.php?action=toggle_save     { user_id, post_id }
 *   POST community.php?action=delete_post     { user_id, post_id }
 */

require_once 'config.php';
$pdo = getDB();

// ✅ Force this connection to Malaysia time (UTC+8), so every NOW() /
// CURRENT_TIMESTAMP write from here on is correct, regardless of what
// timezone the underlying MySQL server itself is configured with
// (XAMPP usually defaults to UTC).
$pdo->exec("SET time_zone = '+08:00'");

$action = $_GET['action'] ?? '';

function fail($message, $code = 400) {
  http_response_code($code);
  echo json_encode(["success" => false, "message" => $message]);
  exit;
}

// Turns "100M" / "2M" / "512K" from php.ini into bytes.
function iniBytes($val) {
  $val = trim((string)$val);
  if ($val === '') return 0;
  $n = (float)$val;
  switch (strtolower(substr($val, -1))) {
    case 'g': $n *= 1024;
    case 'm': $n *= 1024;
    case 'k': $n *= 1024;
  }
  return (int)$n;
}

function displayName($row) {
  return $row['name'] && trim($row['name']) !== '' ? $row['name'] : explode('@', $row['email'])[0];
}

switch ($action) {

  case 'list_posts': {
    $userId = intval($_GET['user_id'] ?? 0);
    $tab    = $_GET['tab'] ?? 'Hot';
    $search = trim($_GET['search'] ?? '');
    if (!$userId) fail("Missing user_id");

    $where = [];
    $params = [];

    if ($tab === 'My Posts') {
      $where[] = "p.user_id = ?";
      $params[] = $userId;
    } elseif ($tab === 'Saved') {
      $where[] = "ps.user_id IS NOT NULL";
    }
    if ($search !== '') {
      $where[] = "(p.text LIKE ? OR u.name LIKE ?)";
      $like = "%$search%";
      $params[] = $like;
      $params[] = $like;
    }
    $whereSql = $where ? ("WHERE " . implode(" AND ", $where)) : "";

    $sql = "
      SELECT
        p.id, p.user_id, p.text, p.image_path, p.video_path, p.created_at,
        u.name, u.email, u.avatar,
        (SELECT COUNT(*) FROM post_likes WHERE post_id = p.id) AS like_count,
        (SELECT COUNT(*) FROM post_comments WHERE post_id = p.id) AS comment_count,
        EXISTS(SELECT 1 FROM post_likes WHERE post_id = p.id AND user_id = ?) AS liked,
        EXISTS(SELECT 1 FROM post_saves WHERE post_id = p.id AND user_id = ?) AS saved
      FROM posts p
      JOIN users u ON u.id = p.user_id
      LEFT JOIN post_saves ps ON ps.post_id = p.id AND ps.user_id = ?
      $whereSql
      ORDER BY p.created_at DESC
      LIMIT 100
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$userId, $userId, $userId], $params));
    $posts = $stmt->fetchAll();

    $commentStmt = $pdo->prepare("
      SELECT c.id, c.user_id, c.text, c.created_at, u.name, u.email, u.avatar
      FROM post_comments c
      JOIN users u ON u.id = c.user_id
      WHERE c.post_id = ?
      ORDER BY c.created_at ASC
    ");
    foreach ($posts as &$post) {
      $post['author'] = displayName($post);
      $post['is_mine'] = intval($post['user_id']) === $userId;
      $post['like_count'] = intval($post['like_count']);
      $post['comment_count'] = intval($post['comment_count']);
      $post['liked'] = boolval($post['liked']);
      $post['saved'] = boolval($post['saved']);

      $commentStmt->execute([$post['id']]);
      $post['comments'] = array_map(function ($c) use ($userId) {
        $c['author'] = displayName($c);
        $c['is_mine'] = intval($c['user_id']) === $userId;
        unset($c['name'], $c['email']);
        return $c;
      }, $commentStmt->fetchAll());

      unset($post['name'], $post['email']);
    }

    respond(["success" => true, "posts" => $posts]);
    break;
  }

  case 'create_post': {
    // Photos still arrive as JSON + base64 (unchanged). Videos arrive as a
    // real multipart/form-data upload instead — ImagePicker doesn't hand
    // back base64 for video assets the way it does for photos, and base64
    // would bloat a video far past what's practical to hold in memory/JSON
    // anyway. Branch on content type so both flows share this one action.
    $isMultipart = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') !== false;

    $imagePath = null;
    $videoPath = null;

    if ($isMultipart) {
      // If the whole request is bigger than post_max_size, PHP throws away the
      // body entirely ($_POST and $_FILES both come up empty). Say so clearly
      // instead of failing with a confusing "Missing user_id".
      $contentLength = intval($_SERVER['CONTENT_LENGTH'] ?? 0);
      if (empty($_POST) && empty($_FILES) && $contentLength > 0) {
        fail("That video is too large for the server (limit " . ini_get('post_max_size') . "). Try a shorter video.", 413);
      }

      // The file arrived but PHP refused it (e.g. bigger than upload_max_filesize).
      if (isset($_FILES['video']) && $_FILES['video']['error'] !== UPLOAD_ERR_OK && $_FILES['video']['error'] !== UPLOAD_ERR_NO_FILE) {
        switch ($_FILES['video']['error']) {
          case UPLOAD_ERR_INI_SIZE:
          case UPLOAD_ERR_FORM_SIZE:
            fail("That video is too large for the server (limit " . ini_get('upload_max_filesize') . "). Try a shorter video.", 413);
          case UPLOAD_ERR_PARTIAL:
            fail("The video upload was interrupted. Please try again.");
          case UPLOAD_ERR_NO_TMP_DIR:
          case UPLOAD_ERR_CANT_WRITE:
            fail("The server couldn't store the video (temp folder problem).", 500);
          default:
            fail("The video upload failed (code " . $_FILES['video']['error'] . ").", 500);
        }
      }

      $userId = intval($_POST['user_id'] ?? 0);
      $text   = trim($_POST['text'] ?? '');
      if (!$userId) fail("Missing user_id");
      if ($text === '' && empty($_FILES['video']['tmp_name'])) fail("Post needs text or a video");

      if (!empty($_FILES['video']['tmp_name'])) {
        if (!is_uploaded_file($_FILES['video']['tmp_name'])) fail("Invalid video upload");

        $uploadDir = __DIR__ . '/uploads/community';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

        $originalName = $_FILES['video']['name'] ?? 'video.mp4';
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['mp4', 'mov', 'm4v', 'webm'], true)) $ext = 'mp4';

        $filename = uniqid('post_', true) . '.' . $ext;
        if (!move_uploaded_file($_FILES['video']['tmp_name'], "$uploadDir/$filename")) {
          fail("Could not save video", 500);
        }
        $videoPath = "uploads/community/$filename";
      }
    } else {
      $input = getBody();
      $userId = intval($input['user_id'] ?? 0);
      $text   = trim($input['text'] ?? '');
      $imageBase64 = $input['image_base64'] ?? null;

      if (!$userId) fail("Missing user_id");
      if ($text === '' && !$imageBase64) fail("Post needs text or an image");

      if ($imageBase64) {
        $uploadDir = __DIR__ . '/uploads/community';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

        $clean = preg_replace('#^data:image/\w+;base64,#', '', $imageBase64);
        $binary = base64_decode($clean);
        if ($binary === false) fail("Invalid image data");

        $filename = uniqid('post_', true) . '.jpg';
        file_put_contents("$uploadDir/$filename", $binary);
        $imagePath = "uploads/community/$filename";
      }
    }

    $stmt = $pdo->prepare("INSERT INTO posts (user_id, text, image_path, video_path) VALUES (?, ?, ?, ?)");
    $stmt->execute([$userId, $text, $imagePath, $videoPath]);
    $postId = $pdo->lastInsertId();

    $stmt = $pdo->prepare("SELECT name, email, avatar FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    // Use the connection's own NOW() (now correctly Malaysia time) rather
    // than PHP's date('Y-m-d H:i:s'), which would use the server's OS
    // timezone and could disagree with what was just written to MySQL.
    $nowStmt = $pdo->query("SELECT NOW() AS now");
    $now = $nowStmt->fetch()['now'];

    respond(["success" => true, "post" => [
      "id" => intval($postId),
      "user_id" => $userId,
      "text" => $text,
      "image_path" => $imagePath,
      "video_path" => $videoPath,
      "created_at" => $now,
      "author" => displayName($user),
      "avatar" => $user['avatar'],
      "is_mine" => true,
      "like_count" => 0,
      "comment_count" => 0,
      "liked" => false,
      "saved" => false,
      "comments" => [],
    ]]);
    break;
  }

  case 'toggle_like': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $postId = intval($input['post_id'] ?? 0);
    if (!$userId || !$postId) fail("Missing user_id or post_id");

    $check = $pdo->prepare("SELECT 1 FROM post_likes WHERE post_id = ? AND user_id = ?");
    $check->execute([$postId, $userId]);

    if ($check->fetch()) {
      $pdo->prepare("DELETE FROM post_likes WHERE post_id = ? AND user_id = ?")->execute([$postId, $userId]);
      $liked = false;
    } else {
      $pdo->prepare("INSERT INTO post_likes (post_id, user_id) VALUES (?, ?)")->execute([$postId, $userId]);
      $liked = true;
    }

    $count = $pdo->prepare("SELECT COUNT(*) FROM post_likes WHERE post_id = ?");
    $count->execute([$postId]);
    $likeCount = intval($count->fetchColumn());

    respond(["success" => true, "liked" => $liked, "like_count" => $likeCount]);
    break;
  }

  case 'add_comment': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $postId = intval($input['post_id'] ?? 0);
    $text   = trim($input['text'] ?? '');
    if (!$userId || !$postId || $text === '') fail("Missing fields");

    $stmt = $pdo->prepare("INSERT INTO post_comments (post_id, user_id, text) VALUES (?, ?, ?)");
    $stmt->execute([$postId, $userId, $text]);
    $commentId = $pdo->lastInsertId();

    $userStmt = $pdo->prepare("SELECT name, email, avatar FROM users WHERE id = ?");
    $userStmt->execute([$userId]);
    $user = $userStmt->fetch();

    $nowStmt = $pdo->query("SELECT NOW() AS now");
    $now = $nowStmt->fetch()['now'];

    respond(["success" => true, "comment" => [
      "id" => intval($commentId),
      "post_id" => $postId,
      "user_id" => $userId,
      "text" => $text,
      "created_at" => $now,
      "author" => displayName($user),
      "avatar" => $user['avatar'],
      "is_mine" => true,
    ]]);
    break;
  }

  case 'toggle_save': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $postId = intval($input['post_id'] ?? 0);
    if (!$userId || !$postId) fail("Missing user_id or post_id");

    $check = $pdo->prepare("SELECT 1 FROM post_saves WHERE post_id = ? AND user_id = ?");
    $check->execute([$postId, $userId]);

    if ($check->fetch()) {
      $pdo->prepare("DELETE FROM post_saves WHERE post_id = ? AND user_id = ?")->execute([$postId, $userId]);
      $saved = false;
    } else {
      $pdo->prepare("INSERT INTO post_saves (post_id, user_id) VALUES (?, ?)")->execute([$postId, $userId]);
      $saved = true;
    }

    respond(["success" => true, "saved" => $saved]);
    break;
  }

  case 'delete_post': {
    $input = getBody();
    $userId = intval($input['user_id'] ?? 0);
    $postId = intval($input['post_id'] ?? 0);
    if (!$userId || !$postId) fail("Missing user_id or post_id");

    $stmt = $pdo->prepare("DELETE FROM posts WHERE id = ? AND user_id = ?");
    $stmt->execute([$postId, $userId]);

    if ($stmt->rowCount() === 0) fail("Post not found or not yours to delete", 404);
    respond(["success" => true]);
    break;
  }

  default:
    fail("Unknown action", 404);
}