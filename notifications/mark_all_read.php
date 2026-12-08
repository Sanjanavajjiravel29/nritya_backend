<?php
// notifications/mark_all_read.php - Marks all notifications for the authenticated user as read

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/../config/notification_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

$authUser = authenticate();
$uid = (int)$authUser["id"];

ensureNotificationTables($conn);

$stmt = $conn->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE recipient_user_id = ? AND is_read = 0");
$stmt->bind_param("i", $uid);
$stmt->execute();
$updatedCount = $stmt->affected_rows;
$stmt->close();

respond(true, "All notifications marked as read.", 200, [
    "updated_count" => max(0, (int)$updatedCount),
    "unread_count" => 0
]);
?>
