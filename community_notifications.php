<?php
/**
 * community_notifications.php
 * Handles community interaction notifications (likes, comments, saves on user's posts).
 *
 * Actions:
 *   GET  ?user_id=X              → fetch unread + recent notifications for user
 *   POST action=add              → insert a new notification
 *   POST action=mark_read        → mark one or all notifications as read
 */

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type");

require_once "config.php";
$pdo = getDB();

// ✅ Same Malaysia-time fix as community.php — without this, notification
// timestamps would be off by 8 hours from what actually happened.
$pdo->exec("SET time_zone = '+08:00'");

$method = $_SERVER["REQUEST_METHOD"];

/* ── GET: fetch notifications for a user ── */
if ($method === "GET") {
    $user_id = intval($_GET["user_id"] ?? 0);
    if (!$user_id) { echo json_encode(["success"=>false,"message"=>"user_id required"]); exit; }

    $stmt = $pdo->prepare(
        "SELECT id, actor_name, action_type, post_preview, is_read, created_at
         FROM community_notifications
         WHERE post_owner_id = ?
         ORDER BY created_at DESC
         LIMIT 50"
    );
    $stmt->execute([$user_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ✅ Simplified — the previous version compared two arrays with === in
    // a ternary that could never be true (comparing raw DB values against
    // booleans), meaning it always silently fell through to this same
    // calculation anyway. This does the same thing, just directly.
    $unread = count(array_filter($rows, fn($r) => intval($r["is_read"]) === 0));

    echo json_encode(["success"=>true, "notifications"=>$rows, "unread_count"=>$unread]);
    exit;
}

/* ── POST ── */
$body = json_decode(file_get_contents("php://input"), true) ?? [];
$action = $body["action"] ?? "";

/* Add a notification (called server-side when someone likes/comments/saves) */
if ($action === "add") {
    $post_owner_id = intval($body["post_owner_id"] ?? 0);
    $actor_name    = trim($body["actor_name"] ?? "Someone");
    $action_type   = trim($body["action_type"] ?? "liked");   // liked | commented | saved
    $post_preview  = substr(trim($body["post_preview"] ?? ""), 0, 80);

    if (!$post_owner_id) { echo json_encode(["success"=>false,"message"=>"post_owner_id required"]); exit; }

    $stmt = $pdo->prepare(
        "INSERT INTO community_notifications (post_owner_id, actor_name, action_type, post_preview)
         VALUES (?, ?, ?, ?)"
    );
    $stmt->execute([$post_owner_id, $actor_name, $action_type, $post_preview]);
    $notifId = $pdo->lastInsertId();

    // Return the connection's own NOW() (already forced to Malaysia time
    // above) rather than just an id, so the caller has everything it needs
    // to push this straight to the recipient over the socket without a
    // second round trip.
    $nowStmt = $pdo->query("SELECT NOW() AS now");
    $now = $nowStmt->fetch()["now"];

    echo json_encode([
        "success" => true,
        "notification" => [
            "id" => intval($notifId),
            "post_owner_id" => $post_owner_id,
            "actor_name" => $actor_name,
            "action_type" => $action_type,
            "post_preview" => $post_preview,
            "is_read" => 0,
            "created_at" => $now,
        ],
    ]);
    exit;
}

/* Mark notifications as read */
if ($action === "mark_read") {
    $user_id = intval($body["user_id"] ?? 0);
    $notif_id = intval($body["notif_id"] ?? 0); // 0 = mark all

    if (!$user_id) { echo json_encode(["success"=>false,"message"=>"user_id required"]); exit; }

    if ($notif_id) {
        $stmt = $pdo->prepare("UPDATE community_notifications SET is_read=1 WHERE id=? AND post_owner_id=?");
        $stmt->execute([$notif_id, $user_id]);
    } else {
        $stmt = $pdo->prepare("UPDATE community_notifications SET is_read=1 WHERE post_owner_id=?");
        $stmt->execute([$user_id]);
    }

    echo json_encode(["success"=>true]);
    exit;
}

echo json_encode(["success"=>false,"message"=>"Unknown action"]);