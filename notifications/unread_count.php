<?php
// notifications/unread_count.php - Lightweight endpoint returning unread count & newest unread alerts

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/../config/notification_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    respond(false, "Only GET requests are allowed.", 405);
}

$authUser = authenticate();
$uid = (int)$authUser["id"];
$role = strtolower(trim((string)$authUser["role"]));

syncDynamicRemindersForUser($conn, $authUser);

$unreadCount = getUnreadNotificationCount($conn, $uid);

$sinceId = isset($_GET["since_id"]) ? (int)$_GET["since_id"] : 0;
$newItems = [];
$nStmt = $conn->prepare(
    "SELECT id, batch_id, type, category, title, body, reference_type, reference_id, created_at
     FROM notifications
     WHERE recipient_user_id = ? AND recipient_role = ? AND is_read = 0 AND id > ?
     ORDER BY id DESC
     LIMIT 10"
);
if ($nStmt) {
    $nStmt->bind_param("isi", $uid, $role, $sinceId);
    $nStmt->execute();
    $res = $nStmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $newItems[] = [
            "id" => (int)$row["id"],
            "batch_id" => $row["batch_id"] !== null ? (int)$row["batch_id"] : null,
            "type" => $row["type"],
            "category" => $row["category"],
            "title" => $row["title"],
            "body" => $row["body"],
            "reference_type" => $row["reference_type"],
            "reference_id" => $row["reference_id"] !== null ? (int)$row["reference_id"] : null,
            "is_read" => false,
            "is_unread" => true,
            "created_at" => $row["created_at"]
        ];
    }
    $nStmt->close();
}

respond(true, "Unread notification count fetched.", 200, [
    "unread_count" => $unreadCount,
    "latest_id" => !empty($newItems) ? $newItems[0]["id"] : $sinceId,
    "recent_unread" => $newItems
]);
?>
