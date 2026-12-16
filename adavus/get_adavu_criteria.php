<?php
// adavus/get_adavu_criteria.php - Retrieve teacher-approved evaluation criteria for an Adavu

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/adavu_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    respond(false, "Only GET requests are allowed.", 405);
}

$authUser = authenticate();
$role = strtolower(trim((string)$authUser["role"]));
$adavuId = isset($_GET["adavu_id"]) ? (int)$_GET["adavu_id"] : (isset($_GET["id"]) ? (int)$_GET["id"] : 0);

if ($adavuId <= 0) {
    respond(false, "A valid adavu_id is required.", 400);
}

if ($role === "student") {
    $progression = computeStudentAdavuProgression($conn, (int)$authUser["id"], false);
    $found = null;
    foreach ($progression["adavus"] as $item) {
        if ((int)$item["id"] === $adavuId) {
            $found = $item;
            break;
        }
    }
    if (!$found) {
        respond(false, "Adavu not found or not yet activated for practice.", 404);
    }
    if (empty($found["is_unlocked"])) {
        respond(false, $found["unlock_reason"] ?: "This Adavu is locked. Earn at least 4 stars on the previous Adavu to unlock it.", 403);
    }
    $criteria = getApprovedCriteriaForAdavu($conn, $adavuId);
} else {
    $chk = $conn->prepare("SELECT id FROM adavus WHERE id = ? LIMIT 1");
    $chk->bind_param("i", $adavuId);
    $chk->execute();
    $exists = $chk->get_result()->fetch_assoc();
    $chk->close();
    if (!$exists) {
        respond(false, "Adavu not found.", 404);
    }
    $criteria = getAllCriteriaForAdavu($conn, $adavuId);
}

respond(true, "Adavu evaluation criteria retrieved successfully.", 200, [
    "adavu_id" => $adavuId,
    "count" => count($criteria),
    "criteria" => $criteria
]);
?>
