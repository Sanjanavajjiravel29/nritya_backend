<?php
// homework/retry_ai_analysis.php - Re-triggers queued or failed AI movement analysis for authorized users

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

$authUser = authenticate();
$data = getRequestData();
$submissionId = !empty($data["submission_id"]) ? (int)$data["submission_id"] : (!empty($data["id"]) ? (int)$data["id"] : null);

if (!$submissionId || $submissionId < 1) {
    respond(false, "A valid submission_id is required.", 400);
}

$stmt = $conn->prepare(
    "SELECT s.id, s.student_id, s.batch_id, s.homework_id, s.topic, s.video_url,
            h.is_ai_evaluable, h.reference_id,
            r.video_path AS ref_video_path,
            a.status AS ai_status
     FROM homework_submissions s
     JOIN homework h ON s.homework_id = h.id
     LEFT JOIN reference_videos r ON h.reference_id = r.id
     LEFT JOIN ai_movement_analyses a ON a.submission_id = s.id
     WHERE s.id = ?
     LIMIT 1"
);
$stmt->bind_param("i", $submissionId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    respond(false, "Submission not found.", 404);
}

// Role authorization
if ($authUser["role"] === "student") {
    if ((int)$row["student_id"] !== (int)$authUser["id"]) {
        respond(false, "Access denied. You can only retry AI analysis for your own submission.", 403);
    }
} elseif ($authUser["role"] === "instructor") {
    if (!isBatchAssignedToInstructor($conn, (int)$row["batch_id"], (int)$authUser["id"])) {
        respond(false, "Access denied. You are not assigned to the batch for this submission.", 403);
    }
} elseif ($authUser["role"] !== "admin") {
    respond(false, "Access denied.", 403);
}

if (empty($row["is_ai_evaluable"]) || empty($row["reference_id"]) || empty($row["ref_video_path"])) {
    respond(false, "This homework assignment does not have an approved AI-evaluable reference video.", 400);
}

$currentAiStatus = strtoupper(trim((string)($row["ai_status"] ?? "")));
if ($currentAiStatus === "PROCESSING") {
    respond(true, "AI analysis is already in progress for this submission.", 200, [
        "submission_id" => $submissionId,
        "status" => "PROCESSING"
    ]);
}

$refId = (int)$row["reference_id"];
$upStmt = $conn->prepare(
    "INSERT INTO ai_movement_analyses (submission_id, reference_id, status, error_message, completed_at)
     VALUES (?, ?, 'QUEUED', NULL, NULL)
     ON DUPLICATE KEY UPDATE
       reference_id = VALUES(reference_id),
       status = 'QUEUED',
       error_message = NULL,
       completed_at = NULL"
);
$upStmt->bind_param("ii", $submissionId, $refId);
$upStmt->execute();
$upStmt->close();

$triggered = triggerAiMovementAnalysis($submissionId, $refId, (string)$row["video_url"], (string)$row["ref_video_path"], (string)$row["topic"]);

respond($triggered, $triggered ? "AI movement analysis queued for processing." : "AI worker could not be started.", $triggered ? 200 : 500, [
    "submission_id" => $submissionId,
    "status" => $triggered ? "QUEUED" : "FAILED"
]);
?>
