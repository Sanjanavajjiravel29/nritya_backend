<?php
// notifications/mark_read.php - Marks a single notification owned by caller as read

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/../config/notification_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

$authUser = authenticate();
$uid = (int)$authUser["id"];
$data = getRequestData();

$notifId = !empty($data["id"]) ? (int)$data["id"] : (!empty($data["notification_id"]) ? (int)$data["notification_id"] : 0);
if ($notifId <= 0) {
    respond(false, "A valid notification ID is required.", 400);
}

ensureNotificationTables($conn);

// Enforce recipient ownership
$chk = $conn->prepare("SELECT id, recipient_user_id FROM notifications WHERE id = ? LIMIT 1");
$chk->bind_param("i", $notifId);
$chk->execute();
$existing = $chk->get_result()->fetch_assoc();
$chk->close();

if (!$existing) {
    respond(false, "Notification not found.", 404);
}
if ((int)$existing["recipient_user_id"] !== $uid) {
    respond(false, "Access denied. You cannot modify another user's notification.", 403);
}

$stmt = $conn->prepare("UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ? AND recipient_user_id = ?");
$stmt->bind_param("ii", $notifId, $uid);
$stmt->execute();
$stmt->close();

$unreadCount = getUnreadNotificationCount($conn, $uid);

respond(true, "Notification marked as read.", 200, [
    "id" => $notifId,
    "unread_count" => $unreadCount
]);
?>
