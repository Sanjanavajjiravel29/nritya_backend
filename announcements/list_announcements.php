<?php
// announcements/list_announcements.php - List academy events, programs & announcements

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    respond(false, "Only GET requests are allowed.", 405);
}

$authUser = authenticate();
$statusFilter = isset($_GET["status"]) ? trim($_GET["status"]) : null;

$query = "
    SELECT a.*, u.full_name as author_name, u.staff_role as author_role
    FROM announcements a
    LEFT JOIN users u ON a.created_by = u.id
    WHERE 1=1
";
$params = [];
$types = "";

// Non-admin roles only see published announcements
if ($authUser["role"] !== "admin") {
    $query .= " AND COALESCE(a.status, 'Published') = 'Published'";
} elseif ($statusFilter) {
    $query .= " AND a.status = ?";
    $params[] = ucfirst(strtolower($statusFilter));
    $types .= "s";
}

$query .= " ORDER BY a.id DESC";

$stmt = $conn->prepare($query);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$items = [];
while ($row = $result->fetch_assoc()) {
    $st = $row["status"] ?? "Published";
    $row["status"] = $st;
    $row["is_published"] = (strtolower($st) === "published");
    if (empty($row["registration_info"]) && !empty($row["additional_info"])) {
        $row["registration_info"] = $row["additional_info"];
    }
    $items[] = $row;
}
$stmt->close();

respond(true, "Announcements fetched successfully.", 200, [
    "count" => count($items),
    "announcements" => $items
]);
?>
