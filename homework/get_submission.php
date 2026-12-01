<?php
// homework/get_submission.php - Get single submission details for Review Practice screen

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    respond(false, "Only GET requests are allowed.", 405);
}

// Authenticate caller
$authUser = authenticate();

$submissionId = isset($_GET["id"]) ? (int)$_GET["id"] : (isset($_GET["submission_id"]) ? (int)$_GET["submission_id"] : null);

if (!$submissionId || $submissionId < 1) {
    respond(false, "A valid submission ID is required.", 400);
}

$stmt = $conn->prepare(
    "SELECT s.*,
            u.full_name as student_name, u.email as student_email, u.profile_image as student_image,
            b.batch_name, b.level as batch_level,
            r.id as review_id, r.instructor_id, r.feedback, r.next_step, r.checklist,
            r.status as review_status, r.reviewed_at, r.is_ai_validated,
            inst.full_name as reviewer_name
     FROM homework_submissions s
     JOIN users u ON s.student_id = u.id
     LEFT JOIN batches b ON s.batch_id = b.id
     LEFT JOIN homework_reviews r ON r.submission_id = s.id
     LEFT JOIN users inst ON r.instructor_id = inst.id
     WHERE s.id = ?
     LIMIT 1"
);

$stmt->bind_param("i", $submissionId);
$stmt->execute();
$sub = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$sub) {
    respond(false, "Submission not found.", 404);
}

// Resource ownership and role-based authorization
if ($authUser["role"] === "student") {
    if ((int)$sub["student_id"] !== (int)$authUser["id"]) {
        respond(false, "Access denied. You can only view your own submissions.", 403);
    }
} elseif ($authUser["role"] === "instructor") {
    $batchId = (int)$sub["batch_id"];
    if (!isBatchAssignedToInstructor($conn, $batchId, (int)$authUser["id"])) {
        respond(false, "Access denied. You are not assigned to the batch for this submission.", 403);
    }
}

$sub["video_full_url"] = formatMediaUrl($sub["video_url"]);
$sub["student_image_url"] = formatMediaUrl($sub["student_image"]);

$nameParts = explode(" ", trim($sub["student_name"]));
$initials = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ""));
$sub["student_initials"] = $initials;
$sub["student_name_and_batch"] = "{$sub['student_name']} · {$sub['batch_name']}";

// Format submission details string matching UI
$dateTimeStr = date("j M, g:i A", strtotime($sub["submitted_at"]));
$sub["submission_details_formatted"] = "{$sub['topic']} · Submitted to instructor on {$dateTimeStr} · {$sub['file_details']}";

// Draft reviews must remain private to staff and never leak to students
$isPublishedReview = !empty($sub["review_id"]) && strtolower((string)($sub["review_status"] ?? "")) === "published";
if ($authUser["role"] === "student" && !$isPublishedReview) {
    $sub["review_id"] = null;
    $sub["feedback"] = null;
    $sub["next_step"] = null;
    $sub["reviewed_at"] = null;
    $sub["reviewer_name"] = null;
    $sub["checklist_items"] = [];
    $sub["has_review"] = false;
    $isAiValidatedForStudent = false;
} else {
    // Evaluation checklist default templates
    $defaultChecklist = [
        ["id" => "1", "title" => "Anga Shuddham", "description" => "Body posture and clarity of form", "isChecked" => true],
        ["id" => "2", "title" => "Aramandi", "description" => "Proper half-sitting stance maintenance", "isChecked" => true],
        ["id" => "3", "title" => "Mudras Clarity", "description" => "Hand gesture accuracy and precision", "isChecked" => true],
        ["id" => "4", "title" => "Bhavam", "description" => "Expressive facial and emotional engagement", "isChecked" => false],
        ["id" => "5", "title" => "Steps", "description" => "Correct execution of adavu steps", "isChecked" => true],
        ["id" => "6", "title" => "Tala", "description" => "Rhythm and time cycle synchronization", "isChecked" => true],
        ["id" => "7", "title" => "Leg Posture", "description" => "Foot placement and leg positioning", "isChecked" => true],
        ["id" => "8", "title" => "Neatness", "description" => "Cleanliness of movements and execution", "isChecked" => true],
        ["id" => "9", "title" => "Body Stiffness", "description" => "Flexibility and absence of unwanted tension", "isChecked" => false],
        ["id" => "10", "title" => "Back Position", "description" => "Straight spine and torso alignment", "isChecked" => true]
    ];

    if (!empty($sub["checklist"])) {
        $decoded = json_decode($sub["checklist"], true);
        $sub["checklist_items"] = is_array($decoded) ? $decoded : $defaultChecklist;
    } else {
        $sub["checklist_items"] = $defaultChecklist;
    }

    $sub["has_review"] = !empty($sub["review_id"]);
    $isAiValidatedForStudent = $isPublishedReview || !empty($sub["is_ai_validated"]);
}

// Attach AI movement analysis if available
$aiStmt = $conn->prepare("SELECT * FROM ai_movement_analyses WHERE submission_id = ? LIMIT 1");
$aiStmt->bind_param("i", $submissionId);
$aiStmt->execute();
$aiRow = $aiStmt->get_result()->fetch_assoc();
$aiStmt->close();

if ($aiRow) {
    $aiStatus = strtoupper(trim((string)$aiRow["status"]));
    $isCompleted = ($aiStatus === "COMPLETED");
    $strengths = !empty($aiRow["detected_strengths"]) ? array_values(array_filter(array_map('trim', explode("\n", $aiRow["detected_strengths"])))) : [];
    $improvements = !empty($aiRow["areas_for_improvement"]) ? array_values(array_filter(array_map('trim', explode("\n", $aiRow["areas_for_improvement"])))) : [];

    // Respect instructor-approval workflow: students only see approved observations/scores after instructor review
    $hideDetailedAiFromStudent = ($authUser["role"] === "student" && !$isAiValidatedForStudent);

    $sub["ai_analysis"] = [
        "id" => (int)$aiRow["id"],
        "submission_id" => $submissionId,
        "reference_id" => (int)$aiRow["reference_id"],
        "status" => $aiStatus,
        "overall_score" => ($isCompleted && !$hideDetailedAiFromStudent && $aiRow["overall_score"] !== null) ? (float)$aiRow["overall_score"] : null,
        "posture_score" => ($isCompleted && !$hideDetailedAiFromStudent && $aiRow["posture_score"] !== null) ? (float)$aiRow["posture_score"] : null,
        "aramandi_score" => ($isCompleted && !$hideDetailedAiFromStudent && $aiRow["aramandi_score"] !== null) ? (float)$aiRow["aramandi_score"] : null,
        "arm_alignment_score" => ($isCompleted && !$hideDetailedAiFromStudent && $aiRow["arm_alignment_score"] !== null) ? (float)$aiRow["arm_alignment_score"] : null,
        "stability_score" => ($isCompleted && !$hideDetailedAiFromStudent && $aiRow["stability_score"] !== null) ? (float)$aiRow["stability_score"] : null,
        "timing_sync_score" => ($isCompleted && !$hideDetailedAiFromStudent && $aiRow["timing_sync_score"] !== null) ? (float)$aiRow["timing_sync_score"] : null,
        "strengths" => $hideDetailedAiFromStudent ? [] : $strengths,
        "areas_for_improvement" => $hideDetailedAiFromStudent ? [] : $improvements,
        "comparison_snapshot_url" => $hideDetailedAiFromStudent ? null : $aiRow["comparison_snapshot_url"],
        "comparison_snapshot_full_url" => (!$hideDetailedAiFromStudent && !empty($aiRow["comparison_snapshot_url"])) ? formatMediaUrl($aiRow["comparison_snapshot_url"]) : null,
        "error_message" => $aiRow["error_message"],
        "completed_at" => $aiRow["completed_at"]
    ];
} else {
    $sub["ai_analysis"] = null;
}

respond(true, "Submission details fetched successfully.", 200, [
    "submission" => $sub
]);
?>
