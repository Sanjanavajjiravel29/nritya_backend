<?php
// announcements/update_announcement.php - Admin updates or publishes/unpublishes a program announcement

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

$adminUser = requireRole('admin');
$data = getRequestData();

$annId = !empty($data["id"]) ? (int)$data["id"] : (!empty($data["announcement_id"]) ? (int)$data["announcement_id"] : null);
if (!$annId || $annId < 1) {
    respond(false, "A valid program announcement ID is required.", 400);
}

$chkStmt = $conn->prepare("SELECT * FROM announcements WHERE id = ? LIMIT 1");
$chkStmt->bind_param("i", $annId);
$chkStmt->execute();
$existing = $chkStmt->get_result()->fetch_assoc();
$chkStmt->close();

if (!$existing) {
    respond(false, "Program announcement not found.", 404);
}

$title = isset($data["title"]) ? trim($data["title"]) : $existing["title"];
$body = isset($data["body"]) ? trim($data["body"]) : $existing["body"];
$category = isset($data["category"]) ? trim($data["category"]) : ($existing["category"] ?? "Program");
$eventDate = isset($data["event_date"]) ? trim($data["event_date"]) : $existing["event_date"];
$startTime = isset($data["start_time"]) ? trim($data["start_time"]) : $existing["start_time"];
$endTime = isset($data["end_time"]) ? trim($data["end_time"]) : $existing["end_time"];
$venue = isset($data["venue"]) ? trim($data["venue"]) : $existing["venue"];
$targetBatches = isset($data["target_batches"])
    ? (is_array($data["target_batches"]) ? implode(", ", $data["target_batches"]) : trim((string)$data["target_batches"]))
    : ($existing["target_batches"] ?? "All Batches");
$additionalInfo = isset($data["additional_info"]) ? trim($data["additional_info"]) : $existing["additional_info"];
$status = isset($data["status"]) ? ucfirst(strtolower(trim($data["status"]))) : ($existing["status"] ?? "Published");

if (!in_array($status, ["Published", "Draft", "Inactive", "Archived"], true)) {
    respond(false, "Invalid status. Allowed: Published, Draft, Inactive, Archived.", 400);
}

if ($title === "" || $body === "") {
    respond(false, "Program title and description cannot be empty.", 400);
}

$stmt = $conn->prepare(
    "UPDATE announcements
     SET title = ?, body = ?, category = ?, event_date = ?, start_time = ?, end_time = ?,
         venue = ?, target_batches = ?, additional_info = ?, status = ?
     WHERE id = ?"
);
$stmt->bind_param(
    "ssssssssssi",
    $title,
    $body,
    $category,
    $eventDate,
    $startTime,
    $endTime,
    $venue,
    $targetBatches,
    $additionalInfo,
    $status,
    $annId
);

if (!$stmt->execute()) {
    $err = $stmt->error;
    $stmt->close();
    respond(false, "Could not update program: " . $err, 500);
}
$stmt->close();

if ($status === "Published") {
    notifyAnnouncementAudience($conn, [
        "id" => $annId,
        "title" => $title,
        "body" => $body,
        "category" => $category,
        "event_date" => $eventDate,
        "venue" => $venue,
        "target_batches" => $targetBatches,
        "status" => $status
    ]);
}

respond(true, "Program updated to status: {$status}.", 200, [
    "announcement" => [
        "id" => $annId,
        "title" => $title,
        "body" => $body,
        "category" => $category,
        "event_date" => $eventDate,
        "start_time" => $startTime,
        "end_time" => $endTime,
        "venue" => $venue,
        "target_batches" => $targetBatches,
        "additional_info" => $additionalInfo,
        "status" => $status,
        "is_published" => ($status === "Published")
    ]
]);
?>
