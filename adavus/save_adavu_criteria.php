<?php
// adavus/save_adavu_criteria.php - Instructor/Admin authors and approves evaluation criteria & feedback templates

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

$adavuId = isset($data["adavu_id"]) ? (int)$data["adavu_id"] : 0;
$criteriaList = $data["criteria"] ?? null;
$activateIfReady = !empty($data["activate"]);

if ($adavuId <= 0 || !is_array($criteriaList) || empty($criteriaList)) {
    respond(false, "Valid adavu_id and non-empty criteria array are required.", 400);
}

$chk = $conn->prepare("SELECT id FROM adavus WHERE id = ? LIMIT 1");
$chk->bind_param("i", $adavuId);
$chk->execute();
$exists = $chk->get_result()->fetch_assoc();
$chk->close();
if (!$exists) {
    respond(false, "Adavu not found.", 404);
}

foreach ($criteriaList as $idx => $c) {
    if (
        !is_array($c)
        || empty(trim((string)($c["criterion_key"] ?? "")))
        || empty(trim((string)($c["criterion_name"] ?? "")))
        || empty(trim((string)($c["positive_feedback"] ?? "")))
        || empty(trim((string)($c["corrective_feedback"] ?? "")))
    ) {
        respond(false, "Criterion #{$idx} must include criterion_key, criterion_name, positive_feedback, and corrective_feedback.", 400);
    }
}

$conn->begin_transaction();
try {
    $upsert = $conn->prepare(
        "INSERT INTO adavu_evaluation_criteria
            (adavu_id, criterion_key, criterion_name, metric_unit, min_value, max_value, target_value,
             weight, display_order, positive_feedback, corrective_feedback, suggested_next_action,
             uncertain_feedback, approval_status, approved_by, approved_at, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? = 'APPROVED', NOW(), NULL), ?)
         ON DUPLICATE KEY UPDATE
            criterion_name = VALUES(criterion_name),
            metric_unit = VALUES(metric_unit),
            min_value = VALUES(min_value),
            max_value = VALUES(max_value),
            target_value = VALUES(target_value),
            weight = VALUES(weight),
            display_order = VALUES(display_order),
            positive_feedback = VALUES(positive_feedback),
            corrective_feedback = VALUES(corrective_feedback),
            suggested_next_action = VALUES(suggested_next_action),
            uncertain_feedback = VALUES(uncertain_feedback),
            approval_status = VALUES(approval_status),
            approved_by = VALUES(approved_by),
            approved_at = IF(VALUES(approval_status) = 'APPROVED', NOW(), NULL)"
    );

    foreach ($criteriaList as $idx => $c) {
        $key = trim((string)$c["criterion_key"]);
        $name = trim((string)$c["criterion_name"]);
        $unit = isset($c["metric_unit"]) ? trim((string)$c["metric_unit"]) : null;
        $minVal = (isset($c["min_value"]) && is_numeric($c["min_value"])) ? (float)$c["min_value"] : null;
        $maxVal = (isset($c["max_value"]) && is_numeric($c["max_value"])) ? (float)$c["max_value"] : null;
        $targetVal = (isset($c["target_value"]) && is_numeric($c["target_value"])) ? (float)$c["target_value"] : null;
        $weight = (isset($c["weight"]) && is_numeric($c["weight"])) ? max(0.1, (float)$c["weight"]) : 1.0;
        $order = isset($c["display_order"]) ? (int)$c["display_order"] : ($idx + 1);
        $posFb = trim((string)$c["positive_feedback"]);
        $corrFb = trim((string)$c["corrective_feedback"]);
        $nextAct = isset($c["suggested_next_action"]) ? trim((string)$c["suggested_next_action"]) : null;
        $uncFb = isset($c["uncertain_feedback"]) ? trim((string)$c["uncertain_feedback"]) : null;

        $statusReq = strtoupper(trim((string)($c["approval_status"] ?? "PENDING")));
        if (!in_array($statusReq, ["PENDING", "APPROVED", "ARCHIVED"], true)) {
            $statusReq = "PENDING";
        }
        $approvedBy = ($statusReq === "APPROVED") ? $userId : null;

        $upsert->bind_param(
            "isssddddisssssisi",
            $adavuId,
            $key,
            $name,
            $unit,
            $minVal,
            $maxVal,
            $targetVal,
            $weight,
            $order,
            $posFb,
            $corrFb,
            $nextAct,
            $uncFb,
            $statusReq,
            $approvedBy,
            $statusReq,
            $userId
        );
        if (!$upsert->execute()) {
            throw new Exception("Failed saving criterion '{$key}': " . $upsert->error);
        }
    }
    $upsert->close();
    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    respond(false, $e->getMessage(), 500);
}

[$syncOk, $syncMsg, $syncState] = syncAdavuActivation($conn, $adavuId, $activateIfReady ? true : null, $userId);
if (!$syncOk && $activateIfReady) {
    respond(false, $syncMsg, 422, [
        "adavu_id" => $adavuId,
        "criteria" => getAllCriteriaForAdavu($conn, $adavuId),
        "activation_state" => $syncState
    ]);
}

respond(true, "Evaluation criteria saved. " . $syncMsg, 200, [
    "adavu_id" => $adavuId,
    "criteria" => getAllCriteriaForAdavu($conn, $adavuId),
    "activation_state" => $syncState
]);
?>
