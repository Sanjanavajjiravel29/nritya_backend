<?php
// adavus/list_attempts.php - Retrieve student practice attempt history and best stars independently of homework

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/adavu_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    respond(false, "Only GET requests are allowed.", 405);
}

$authUser = authenticate();
$role = strtolower(trim((string)$authUser["role"]));

$studentId = (int)$authUser["id"];
if ($role === "student" && !empty($_GET["student_id"]) && (int)$_GET["student_id"] !== $studentId) {
    respond(false, "Access denied. Students can only view their own practice history.", 403);
}
if (($role === "admin" || $role === "instructor") && !empty($_GET["student_id"])) {
    $studentId = (int)$_GET["student_id"];
}

$adavuId = isset($_GET["adavu_id"]) ? (int)$_GET["adavu_id"] : null;
if ($adavuId !== null && $adavuId <= 0) {
    respond(false, "Invalid adavu_id filter.", 400);
}

$sql = "
    SELECT a.id, a.student_id, a.adavu_id, adv.name AS adavu_name, adv.sequence_order,
           a.reference_id, a.attempt_number, a.source_mode, a.assessment_status,
           a.stars_awarded, a.overall_score, a.detection_confidence, a.confidence_status,
           a.overall_feedback, a.suggested_next_action, a.unlocked_next_adavu, a.created_at
    FROM adavu_practice_attempts a
    JOIN adavus adv ON adv.id = a.adavu_id
    WHERE a.student_id = ?
";
$params = [$studentId];
$types = "i";

if ($adavuId !== null) {
    $sql .= " AND a.adavu_id = ?";
    $params[] = $adavuId;
    $types .= "i";
}

$sql .= " ORDER BY a.id DESC LIMIT 50";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();

$attempts = [];
while ($row = $res->fetch_assoc()) {
    $attemptId = (int)$row["id"];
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
        "adavu_id" => (int)$row["adavu_id"],
        "adavu_name" => $row["adavu_name"],
        "sequence_order" => (int)$row["sequence_order"],
        "reference_id" => $row["reference_id"] !== null ? (int)$row["reference_id"] : null,
        "attempt_number" => (int)$row["attempt_number"],
        "source_mode" => $row["source_mode"],
        "assessment_status" => $row["assessment_status"],
        "stars_awarded" => $row["stars_awarded"] !== null ? (int)$row["stars_awarded"] : null,
        "overall_score" => $row["overall_score"] !== null ? (float)$row["overall_score"] : null,
        "detection_confidence" => $row["detection_confidence"] !== null ? (float)$row["detection_confidence"] : null,
        "confidence_status" => $row["confidence_status"],
        "overall_feedback" => $row["overall_feedback"],
        "suggested_next_action" => $row["suggested_next_action"],
        "unlocked_next_adavu" => ((int)$row["unlocked_next_adavu"] === 1),
        "created_at" => $row["created_at"],
        "criteria_results" => $crItems
    ];
}
$stmt->close();

$progressMap = computeStudentAdavuProgression($conn, $studentId, false)["adavus"];
$bestStars = null;
if ($adavuId !== null) {
    foreach ($progressMap as $p) {
        if ((int)$p["id"] === $adavuId) {
            $bestStars = (int)$p["best_stars"];
            break;
        }
    }
}

respond(true, "Adavu practice attempts retrieved successfully.", 200, [
    "count" => count($attempts),
    "best_stars" => $bestStars,
    "attempts" => $attempts
]);
?>
