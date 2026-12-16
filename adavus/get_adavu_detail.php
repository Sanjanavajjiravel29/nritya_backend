<?php
// adavus/get_adavu_detail.php - Retrieve Adavu learning details, reference video, steps & student attempts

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

$targetStudentId = (int)$authUser["id"];
if (($role === "admin" || $role === "instructor") && !empty($_GET["student_id"])) {
    $targetStudentId = (int)$_GET["student_id"];
}

$includeInactive = ($role === "admin" || $role === "instructor");
$progression = computeStudentAdavuProgression($conn, $targetStudentId, $includeInactive);

$matchedAdavu = null;
foreach ($progression["adavus"] as $item) {
    if ((int)$item["id"] === $adavuId) {
        $matchedAdavu = $item;
        break;
    }
}

if (!$matchedAdavu) {
    respond(false, "Adavu not found or not yet activated for practice.", 404);
}

if ($role === "student" && (empty($matchedAdavu["is_active"]) || empty($matchedAdavu["is_unlocked"]))) {
    respond(false, $matchedAdavu["unlock_reason"] ?: "This Adavu is locked. Earn at least 4 stars on the previous Adavu to unlock it.", 403);
}

$steps = getAdavuSteps($conn, $adavuId);
$criteria = ($role === "student")
    ? getApprovedCriteriaForAdavu($conn, $adavuId)
    : getAllCriteriaForAdavu($conn, $adavuId);

// Load recent attempts with criterion-level comments
$attStmt = $conn->prepare(
    "SELECT id, attempt_number, source_mode, assessment_status, stars_awarded,
            overall_score, detection_confidence, confidence_status,
            overall_feedback, suggested_next_action, unlocked_next_adavu, created_at
     FROM adavu_practice_attempts
     WHERE student_id = ? AND adavu_id = ?
     ORDER BY id DESC
     LIMIT 10"
);
$attStmt->bind_param("ii", $targetStudentId, $adavuId);
$attStmt->execute();
$attRes = $attStmt->get_result();
$attempts = [];
while ($aRow = $attRes->fetch_assoc()) {
    $attemptId = (int)$aRow["id"];
    $crStmt = $conn->prepare(
        "SELECT criterion_id, criterion_name, meets_criterion, detection_status,
                confidence_score, observed_value, feedback_type, feedback_comment,
                suggested_next_action
         FROM adavu_attempt_criteria_results
         WHERE attempt_id = ?
         ORDER BY id ASC"
    );
    $crStmt->bind_param("i", $attemptId);
    $crStmt->execute();
    $crRes = $crStmt->get_result();
    $crItems = [];
    while ($cRow = $crRes->fetch_assoc()) {
        $fType = $cRow["feedback_type"];
        $crItems[] = [
            "criterion_id" => (int)$cRow["criterion_id"],
            "criterion_name" => $cRow["criterion_name"],
            "meets_criterion" => $cRow["meets_criterion"] === null ? null : ((int)$cRow["meets_criterion"] === 1),
            "detection_status" => $cRow["detection_status"],
            "confidence_score" => $cRow["confidence_score"] !== null ? (float)$cRow["confidence_score"] : null,
            "observed_value" => $cRow["observed_value"] !== null ? (float)$cRow["observed_value"] : null,
            "feedback_type" => $fType,
            "positive_comment" => $fType === "POSITIVE" ? $cRow["feedback_comment"] : null,
            "corrective_comment" => $fType === "CORRECTIVE" ? $cRow["feedback_comment"] : null,
            "feedback_comment" => $cRow["feedback_comment"],
            "suggested_next_action" => $cRow["suggested_next_action"]
        ];
    }
    $crStmt->close();

    $attempts[] = [
        "id" => $attemptId,
        "attempt_number" => (int)$aRow["attempt_number"],
        "source_mode" => $aRow["source_mode"],
        "assessment_status" => $aRow["assessment_status"],
        "stars_awarded" => $aRow["stars_awarded"] !== null ? (int)$aRow["stars_awarded"] : null,
        "overall_score" => $aRow["overall_score"] !== null ? (float)$aRow["overall_score"] : null,
        "detection_confidence" => $aRow["detection_confidence"] !== null ? (float)$aRow["detection_confidence"] : null,
        "confidence_status" => $aRow["confidence_status"],
        "overall_feedback" => $aRow["overall_feedback"],
        "suggested_next_action" => $aRow["suggested_next_action"],
        "unlocked_next_adavu" => ((int)$aRow["unlocked_next_adavu"] === 1),
        "created_at" => $aRow["created_at"],
        "criteria_results" => $crItems
    ];
}
$attStmt->close();

respond(true, "Adavu details retrieved successfully.", 200, [
    "adavu" => $matchedAdavu,
    "steps" => $steps,
    "criteria" => $criteria,
    "recent_attempts" => $attempts
]);
?>
