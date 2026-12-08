<?php
// notifications/list_notifications.php - Fetch persisted, role-scoped notifications for authenticated user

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

// Generate idempotent due/overdue/deadline reminders for caller
syncDynamicRemindersForUser($conn, $authUser);

$category = isset($_GET["category"]) ? strtoupper(trim((string)$_GET["category"])) : "ALL";
$unreadOnly = isset($_GET["unread_only"]) && ($_GET["unread_only"] === "1" || strtolower($_GET["unread_only"]) === "true");
$limit = isset($_GET["limit"]) ? max(1, min(200, (int)$_GET["limit"])) : 100;

$query = "SELECT id, recipient_user_id, recipient_role, batch_id, type, category, title, body,
                 reference_type, reference_id, is_read, read_at, created_at
          FROM notifications
          WHERE recipient_user_id = ? AND recipient_role = ?";
$params = [$uid, $role];
$types = "is";

if ($category !== "" && $category !== "ALL") {
    $query .= " AND category = ?";
    $params[] = normalizeNotificationCategory($category);
    $types .= "s";
}

if ($unreadOnly) {
    $query .= " AND is_read = 0";
}

$query .= " ORDER BY is_read ASC, id DESC LIMIT ?";
$params[] = $limit;
$types .= "i";

$stmt = $conn->prepare($query);
if (!$stmt) {
    respond(false, "Database error: " . $conn->error, 500);
}
$stmt->bind_param($types, ...$params);
$stmt->execute();
$result = $stmt->get_result();

$items = [];
while ($row = $result->fetch_assoc()) {
    $isRead = ((int)$row["is_read"] === 1);
    $createdTs = !empty($row["created_at"]) ? strtotime($row["created_at"]) : time();
    $timeDisplay = date("j M, g:i A", $createdTs) . " · " . ($isRead ? "Read" : "Unread");

    $items[] = [
        "id" => (int)$row["id"],
        "recipient_user_id" => (int)$row["recipient_user_id"],
        "recipient_role" => $row["recipient_role"],
        "batch_id" => $row["batch_id"] !== null ? (int)$row["batch_id"] : null,
        "type" => $row["type"],
        "category" => $row["category"],
        "title" => $row["title"],
        "body" => $row["body"],
        "reference_type" => $row["reference_type"],
        "reference_id" => $row["reference_id"] !== null ? (int)$row["reference_id"] : null,
        "is_read" => $isRead,
        "is_unread" => !$isRead,
        "read_at" => $row["read_at"],
        "created_at" => $row["created_at"],
        "timestamp_text" => $timeDisplay
    ];
}
$stmt->close();

$unreadCount = getUnreadNotificationCount($conn, $uid);

respond(true, "Notifications retrieved successfully.", 200, [
    "unread_count" => $unreadCount,
    "count" => count($items),
    "notifications" => $items
]);
?>
