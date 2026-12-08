<?php
// notifications/register_device.php - Register or deactivate a client notification device token

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/../config/notification_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

$authUser = authenticate();
$uid = (int)$authUser["id"];
$rawToken = getBearerToken();
$authTokenHash = $rawToken ? hash('sha256', $rawToken) : null;

$data = getRequestData();
$deviceToken = trim((string)($data["device_token"] ?? ""));
$platform = strtolower(trim((string)($data["platform"] ?? "android")));
$action = strtolower(trim((string)($data["action"] ?? "register")));

if (!in_array($platform, ["android", "web"], true)) {
    $platform = "android";
}

ensureNotificationTables($conn);

if ($action === "unregister") {
    if ($deviceToken !== "") {
        $stmt = $conn->prepare("UPDATE user_notification_devices SET is_active = 0 WHERE device_token = ? AND user_id = ?");
        $stmt->bind_param("si", $deviceToken, $uid);
        $stmt->execute();
        $stmt->close();
    } elseif ($authTokenHash) {
        $stmt = $conn->prepare("UPDATE user_notification_devices SET is_active = 0 WHERE auth_token_hash = ? AND user_id = ?");
        $stmt->bind_param("si", $authTokenHash, $uid);
        $stmt->execute();
        $stmt->close();
    }
    respond(true, "Notification device unregistered.", 200, ["registered" => false]);
}

if ($deviceToken === "") {
    respond(false, "device_token is required.", 400);
}

$stmt = $conn->prepare(
    "INSERT INTO user_notification_devices (user_id, auth_token_hash, device_token, platform, is_active)
     VALUES (?, ?, ?, ?, 1)
     ON DUPLICATE KEY UPDATE
        user_id = VALUES(user_id),
        auth_token_hash = VALUES(auth_token_hash),
        platform = VALUES(platform),
        is_active = 1,
        last_seen_at = CURRENT_TIMESTAMP"
);
$stmt->bind_param("isss", $uid, $authTokenHash, $deviceToken, $platform);
$stmt->execute();
$stmt->close();

respond(true, "Notification device registered.", 200, [
    "registered" => true,
    "user_id" => $uid,
    "platform" => $platform
]);
?>
