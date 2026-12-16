<?php
// adavus/save_adavu.php - Instructor/Admin manages an Adavu curriculum entry & activation gating

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/adavu_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

$authUser = requireRole(["admin", "instructor"]);
$userId = (int)$authUser["id"];
$data = getRequestData();

$adavuId = !empty($data["id"]) ? (int)$data["id"] : (!empty($data["adavu_id"]) ? (int)$data["adavu_id"] : null);
$name = trim((string)($data["name"] ?? ""));
$sequenceOrder = isset($data["sequence_order"]) ? (int)$data["sequence_order"] : null;
$slug = trim((string)($data["slug"] ?? ""));
$description = isset($data["description"]) ? trim((string)$data["description"]) : null;
$referenceId = isset($data["reference_id"]) && $data["reference_id"] !== "" ? (int)$data["reference_id"] : null;
$minStars = isset($data["min_stars_to_unlock"]) ? max(1, min(5, (int)$data["min_stars_to_unlock"])) : 4;
$requestActivate = array_key_exists("is_active", $data) ? (bool)$data["is_active"] : null;

if ($referenceId !== null) {
    $verifiedRef = verifyActiveReferenceVideo($conn, $referenceId);
    if (!$verifiedRef) {
        respond(false, "Selected reference_id is invalid, inactive, or missing its video file.", 400);
    }
}

if ($adavuId) {
    $chk = $conn->prepare("SELECT * FROM adavus WHERE id = ? LIMIT 1");
    $chk->bind_param("i", $adavuId);
    $chk->execute();
    $existing = $chk->get_result()->fetch_assoc();
    $chk->close();

    if (!$existing) {
        respond(false, "Adavu not found.", 404);
    }

    $finalName = $name !== "" ? $name : $existing["name"];
    $finalSeq = ($sequenceOrder !== null && $sequenceOrder > 0) ? $sequenceOrder : (int)$existing["sequence_order"];
    $finalDesc = ($description !== null) ? $description : $existing["description"];
    $finalRef = array_key_exists("reference_id", $data) ? $referenceId : ($existing["reference_id"] !== null ? (int)$existing["reference_id"] : null);
    $finalMinStars = array_key_exists("min_stars_to_unlock", $data) ? $minStars : (int)$existing["min_stars_to_unlock"];

    $up = $conn->prepare(
        "UPDATE adavus
         SET name = ?, sequence_order = ?, description = ?, reference_id = ?, min_stars_to_unlock = ?
         WHERE id = ?"
    );
    $up->bind_param("sisiii", $finalName, $finalSeq, $finalDesc, $finalRef, $finalMinStars, $adavuId);
    if (!$up->execute()) {
        $err = $up->error;
        $up->close();
        respond(false, "Failed to update Adavu: " . $err, 500);
    }
    $up->close();
} else {
    if ($name === "" || !$sequenceOrder || $sequenceOrder < 1) {
        respond(false, "Adavu name and positive sequence_order are required.", 400);
    }
    if ($slug === "") {
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
    }

    $ins = $conn->prepare(
        "INSERT INTO adavus (sequence_order, slug, name, description, reference_id, min_stars_to_unlock, is_active, activation_status, created_by)
         VALUES (?, ?, ?, ?, ?, ?, 0, 'DRAFT', ?)"
    );
    $ins->bind_param("isssiii", $sequenceOrder, $slug, $name, $description, $referenceId, $minStars, $userId);
    if (!$ins->execute()) {
        $err = $ins->error;
        $ins->close();
        respond(false, "Failed to create Adavu: " . $err, 500);
    }
    $adavuId = (int)$conn->insert_id;
    $ins->close();
}

[$syncOk, $syncMsg, $syncState] = syncAdavuActivation($conn, $adavuId, $requestActivate, $userId);
if (!$syncOk && $requestActivate === true) {
    respond(false, $syncMsg, 422, [
        "adavu_id" => $adavuId,
        "activation_status" => $syncState["activation_status"] ?? "AWAITING_CRITERIA"
    ]);
}

$rowStmt = $conn->prepare("SELECT * FROM adavus WHERE id = ? LIMIT 1");
$rowStmt->bind_param("i", $adavuId);
$rowStmt->execute();
$saved = $rowStmt->get_result()->fetch_assoc();
$rowStmt->close();

respond(true, $syncMsg, 200, [
    "adavu" => [
        "id" => (int)$saved["id"],
        "sequence_order" => (int)$saved["sequence_order"],
        "slug" => $saved["slug"],
        "name" => $saved["name"],
        "description" => $saved["description"],
        "reference_id" => $saved["reference_id"] !== null ? (int)$saved["reference_id"] : null,
        "min_stars_to_unlock" => (int)$saved["min_stars_to_unlock"],
        "is_active" => ((int)$saved["is_active"] === 1),
        "activation_status" => $saved["activation_status"]
    ]
]);
?>
