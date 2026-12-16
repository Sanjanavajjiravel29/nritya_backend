<?php
// adavus/save_adavu_steps.php - Instructor/Admin authors step-by-step instructions & sollukattu timestamps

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
$steps = $data["steps"] ?? null;

if ($adavuId <= 0 || !is_array($steps)) {
    respond(false, "Valid adavu_id and steps array are required.", 400);
}

$chk = $conn->prepare("SELECT id FROM adavus WHERE id = ? LIMIT 1");
$chk->bind_param("i", $adavuId);
$chk->execute();
$exists = $chk->get_result()->fetch_assoc();
$chk->close();
if (!$exists) {
    respond(false, "Adavu not found.", 404);
}

foreach ($steps as $idx => $s) {
    if (!is_array($s) || empty(trim((string)($s["title"] ?? ""))) || empty(trim((string)($s["instruction"] ?? "")))) {
        respond(false, "Each step requires non-empty title and instruction (index {$idx}).", 400);
    }
}

$conn->begin_transaction();
try {
    $del = $conn->prepare("DELETE FROM adavu_steps WHERE adavu_id = ?");
    $del->bind_param("i", $adavuId);
    $del->execute();
    $del->close();

    $ins = $conn->prepare(
        "INSERT INTO adavu_steps
            (adavu_id, step_number, title, instruction, sollukattu, ref_start_sec, ref_end_sec, practice_guidance, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    foreach ($steps as $idx => $s) {
        $stepNum = !empty($s["step_number"]) ? (int)$s["step_number"] : ($idx + 1);
        $title = trim((string)$s["title"]);
        $instruction = trim((string)$s["instruction"]);
        $sollukattu = isset($s["sollukattu"]) ? trim((string)$s["sollukattu"]) : null;
        $startSec = (isset($s["ref_start_sec"]) && is_numeric($s["ref_start_sec"])) ? (float)$s["ref_start_sec"] : null;
        $endSec = (isset($s["ref_end_sec"]) && is_numeric($s["ref_end_sec"])) ? (float)$s["ref_end_sec"] : null;
        $guidance = isset($s["practice_guidance"]) ? trim((string)$s["practice_guidance"]) : null;

        $ins->bind_param("iisssddsi", $adavuId, $stepNum, $title, $instruction, $sollukattu, $startSec, $endSec, $guidance, $userId);
        if (!$ins->execute()) {
            throw new Exception("Failed saving step #{$stepNum}: " . $ins->error);
        }
    }
    $ins->close();
    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    respond(false, $e->getMessage(), 500);
}

$savedSteps = getAdavuSteps($conn, $adavuId);
respond(true, "Adavu steps saved successfully.", 200, [
    "adavu_id" => $adavuId,
    "count" => count($savedSteps),
    "steps" => $savedSteps
]);
?>
