<?php
// announcements/create_announcement.php - Admin creates and publishes academy program or announcement

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

// Strictly restricted to authenticated Admin accounts only
$adminUser = requireRole('admin');
$createdBy = (int)$adminUser["id"];

$data = getRequestData();

$title = trim($data["title"] ?? "");
$body = trim($data["body"] ?? "");
$category = trim($data["category"] ?? "Program");
$eventDate = trim($data["event_date"] ?? date("d M Y", strtotime("+14 days")));
$startTime = trim($data["start_time"] ?? "");
$endTime = trim($data["end_time"] ?? "");
$venue = trim($data["venue"] ?? "");
$targetBatches = $data["target_batches"] ?? "All Batches";
if (is_array($targetBatches)) {
    $targetBatches = implode(", ", array_filter(array_map('trim', $targetBatches)));
}
$targetBatches = trim((string)$targetBatches);
if ($targetBatches === "") {
    $targetBatches = "All Batches";
}
$additionalInfo = trim($data["additional_info"] ?? "");
$status = ucfirst(strtolower(trim($data["status"] ?? "Published")));
if (!in_array($status, ["Published", "Draft", "Inactive", "Archived"], true)) {
    respond(false, "Invalid program status. Allowed: Published, Draft, Inactive, Archived.", 400);
}

if ($title === "" || $body === "") {
    respond(false, "Program title and description are required.", 400);
}

$stmt = $conn->prepare(
    "INSERT INTO announcements (title, body, category, event_date, start_time, end_time, venue, target_batches, additional_info, status, created_by)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);

if (!$stmt) {
    respond(false, "Database error: " . $conn->error, 500);
}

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
    $createdBy
);

if ($stmt->execute()) {
    $annId = $conn->insert_id;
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

    respond(true, "Program saved successfully.", 201, [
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
            "is_published" => ($status === "Published"),
            "registration_info" => $additionalInfo !== "" ? $additionalInfo : null,
            "created_by" => $createdBy,
            "author_name" => $adminUser["full_name"] ?? "Admin",
            "author_role" => $adminUser["staff_role"] ?? "Administrator",
            "created_at" => date("Y-m-d H:i:s")
        ]
    ]);
}

$err = $stmt->error;
$stmt->close();
respond(false, "Could not save program: " . $err, 500);
?>
