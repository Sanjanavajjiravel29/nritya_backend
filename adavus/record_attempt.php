<?php
// adavus/record_attempt.php - Record and evaluate an Adavu practice attempt against teacher-approved criteria

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/adavu_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

$authUser = authenticate();
$role = strtolower(trim((string)$authUser["role"]));
$data = getRequestData();

$adavuId = isset($data["adavu_id"]) ? (int)$data["adavu_id"] : 0;
if ($adavuId <= 0) {
    respond(false, "A valid adavu_id is required.", 400);
}

$studentId = (int)$authUser["id"];
if ($role === "student" && !empty($data["student_id"]) && (int)$data["student_id"] !== $studentId) {
    respond(false, "Access denied. Students can only record their own practice attempts.", 403);
}
if (($role === "admin" || $role === "instructor") && !empty($data["student_id"])) {
    $studentId = (int)$data["student_id"];
}

$allowedModes = ["GUIDED_CAMERA", "VIDEO_REVIEW", "MANUAL_TEST"];
$sourceMode = strtoupper(trim((string)($data["source_mode"] ?? "GUIDED_CAMERA")));
if (!in_array($sourceMode, $allowedModes, true)) {
    $sourceMode = "GUIDED_CAMERA";
}

// Compute authoritative progression and unlock status on the server
$progressionBefore = computeStudentAdavuProgression($conn, $studentId, false);
$targetAdavu = null;
foreach ($progressionBefore["adavus"] as $item) {
    if ((int)$item["id"] === $adavuId) {
        $targetAdavu = $item;
        break;
    }
}

if (!$targetAdavu) {
    respond(false, "This Adavu is not active or is awaiting an approved reference video and teacher criteria.", 403);
}

if (empty($targetAdavu["is_unlocked"])) {
    respond(false, $targetAdavu["unlock_reason"] ?: "This Adavu is locked. Complete the previous Adavu with at least 4 stars first.", 403);
}

$referenceId = !empty($targetAdavu["reference"]["id"]) ? (int)$targetAdavu["reference"]["id"] : null;
if (!$referenceId || !verifyActiveReferenceVideo($conn, $referenceId)) {
    respond(false, "The linked reference video for this Adavu is unavailable or inactive.", 422);
}

// Strictly load only APPROVED criteria from database (never award stars on unapproved criteria)
$approvedCriteria = getApprovedCriteriaForAdavu($conn, $adavuId);
if (empty($approvedCriteria)) {
    respond(false, "No teacher-approved evaluation criteria exist for this Adavu. Practice cannot be scored yet.", 422);
}

$observations = $data["observations"] ?? ($data["criteria_observations"] ?? []);
$overallConfidence = $data["detection_confidence"] ?? null;
$clientConfidenceStatus = $data["confidence_status"] ?? null;
$minStarsToUnlock = (int)($targetAdavu["min_stars_to_unlock"] ?? 4);

$eval = evaluateAttemptAgainstApprovedCriteria(
    $approvedCriteria,
    $observations,
    $overallConfidence,
    $clientConfidenceStatus,
    $minStarsToUnlock
);

if (empty($eval["valid"])) {
    respond(false, $eval["error"] ?? "Could not evaluate attempt against approved criteria.", 422);
}

// Determine next attempt number for this student + adavu
$cntStmt = $conn->prepare("SELECT COALESCE(MAX(attempt_number), 0) AS max_num FROM adavu_practice_attempts WHERE student_id = ? AND adavu_id = ?");
$cntStmt->bind_param("ii", $studentId, $adavuId);
$cntStmt->execute();
$cntRow = $cntStmt->get_result()->fetch_assoc();
$cntStmt->close();
$attemptNumber = ((int)($cntRow["max_num"] ?? 0)) + 1;

$rawMetricsJson = json_encode([
    "detection_confidence" => $eval["detection_confidence"],
    "confidence_status" => $eval["confidence_status"],
    "observations" => $observations
], JSON_UNESCAPED_UNICODE);

$conn->begin_transaction();

try {
    $starsAwarded = $eval["stars_awarded"]; // null when UNCERTAIN
    $overallScore = $eval["overall_score"];
    $detConf = $eval["detection_confidence"];
    $confStatus = $eval["confidence_status"];
    $assessStatus = $eval["assessment_status"];
    $overallFeedback = $eval["overall_feedback"];
    $suggestedAction = $eval["suggested_next_action"];
    $unlockedNextInt = !empty($eval["unlocked_next_adavu"]) ? 1 : 0;

    $insAttempt = $conn->prepare(
        "INSERT INTO adavu_practice_attempts
            (student_id, adavu_id, reference_id, attempt_number, source_mode, assessment_status,
             stars_awarded, overall_score, detection_confidence, confidence_status,
             overall_feedback, suggested_next_action, unlocked_next_adavu, raw_metrics_json)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $insAttempt->bind_param(
        "iiiissiddsssis",
        $studentId,
        $adavuId,
        $referenceId,
        $attemptNumber,
        $sourceMode,
        $assessStatus,
        $starsAwarded,
        $overallScore,
        $detConf,
        $confStatus,
        $overallFeedback,
        $suggestedAction,
        $unlockedNextInt,
        $rawMetricsJson
    );
    if (!$insAttempt->execute()) {
        throw new Exception("Failed to insert practice attempt: " . $insAttempt->error);
    }
    $attemptId = (int)$conn->insert_id;
    $insAttempt->close();

    // Insert criterion-level results
    $insCrit = $conn->prepare(
        "INSERT INTO adavu_attempt_criteria_results
            (attempt_id, criterion_id, criterion_name, meets_criterion, detection_status,
             confidence_score, observed_value, feedback_type, feedback_comment, suggested_next_action)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    foreach ($eval["criteria_results"] as $cr) {
        $criterionIdVar = (int)$cr["criterion_id"];
        $criterionNameVar = (string)$cr["criterion_name"];
        $meetsInt = ($cr["meets_criterion"] === null) ? null : ($cr["meets_criterion"] ? 1 : 0);
        $detStatusVar = (string)$cr["detection_status"];
        $confScoreVar = $cr["confidence_score"] !== null ? (float)$cr["confidence_score"] : null;
        $obsValVar = $cr["observed_value"] !== null ? (float)$cr["observed_value"] : null;
        $fbTypeVar = (string)$cr["feedback_type"];
        $fbCommentVar = (string)$cr["feedback_comment"];
        $nextActVar = $cr["suggested_next_action"] !== null ? (string)$cr["suggested_next_action"] : null;

        $insCrit->bind_param(
            "iisisddsss",
            $attemptId,
            $criterionIdVar,
            $criterionNameVar,
            $meetsInt,
            $detStatusVar,
            $confScoreVar,
            $obsValVar,
            $fbTypeVar,
            $fbCommentVar,
            $nextActVar
        );
        if (!$insCrit->execute()) {
            throw new Exception("Failed to store criterion evaluation: " . $insCrit->error);
        }
    }
    $insCrit->close();

    // Update student_adavu_progress while NEVER reducing best_stars and NEVER penalizing UNCERTAIN
    $prevStmt = $conn->prepare("SELECT * FROM student_adavu_progress WHERE student_id = ? AND adavu_id = ? LIMIT 1");
    $prevStmt->bind_param("ii", $studentId, $adavuId);
    $prevStmt->execute();
    $prevProgress = $prevStmt->get_result()->fetch_assoc();
    $prevStmt->close();

    $oldBestStars = $prevProgress ? (int)$prevProgress["best_stars"] : 0;
    if ($assessStatus === "UNCERTAIN" || $starsAwarded === null) {
        $newBestStars = $oldBestStars; // Preserved
        $latestStarsForRow = $prevProgress && $prevProgress["latest_stars"] !== null ? (int)$prevProgress["latest_stars"] : null;
        $progressStatus = "UNCERTAIN";
        $masteredNow = ($prevProgress && !empty($prevProgress["mastered_at"]));
    } else {
        $newBestStars = max($oldBestStars, (int)$starsAwarded); // Never decreases!
        $latestStarsForRow = (int)$starsAwarded;
        $masteredNow = ($newBestStars >= $minStarsToUnlock);
        $progressStatus = $masteredNow ? "UNLOCKED_NEXT" : "NEEDS_PRACTICE";
    }

    if ($prevProgress) {
        $upProg = $conn->prepare(
            "UPDATE student_adavu_progress
             SET best_stars = ?,
                 latest_stars = ?,
                 attempts_count = attempts_count + 1,
                 last_assessment_status = ?,
                 mastered_at = COALESCE(mastered_at, IF(? = 1, NOW(), NULL)),
                 last_practiced_at = NOW()
             WHERE student_id = ? AND adavu_id = ?"
        );
        $masteredInt = $masteredNow ? 1 : 0;
        $upProg->bind_param("iisiii", $newBestStars, $latestStarsForRow, $progressStatus, $masteredInt, $studentId, $adavuId);
        if (!$upProg->execute()) {
            throw new Exception("Failed to update student progress: " . $upProg->error);
        }
        $upProg->close();
    } else {
        $insProg = $conn->prepare(
            "INSERT INTO student_adavu_progress
                (student_id, adavu_id, best_stars, latest_stars, attempts_count,
                 last_assessment_status, first_unlocked_at, mastered_at, last_practiced_at)
             VALUES (?, ?, ?, ?, 1, ?, NOW(), IF(? = 1, NOW(), NULL), NOW())"
        );
        $masteredInt = $masteredNow ? 1 : 0;
        $insProg->bind_param("iiiisi", $studentId, $adavuId, $newBestStars, $latestStarsForRow, $progressStatus, $masteredInt);
        if (!$insProg->execute()) {
            throw new Exception("Failed to create student progress: " . $insProg->error);
        }
        $insProg->close();
    }

    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    respond(false, $e->getMessage(), 500);
}

// Recompute authoritative unlock progression after saving
$progressionAfter = computeStudentAdavuProgression($conn, $studentId, false);
$updatedCurrent = null;
$nextUnlockedAdavu = null;
$foundCurrent = false;
foreach ($progressionAfter["adavus"] as $item) {
    if ($foundCurrent && $nextUnlockedAdavu === null) {
        if (!empty($item["is_unlocked"])) {
            $nextUnlockedAdavu = [
                "id" => $item["id"],
                "sequence_order" => $item["sequence_order"],
                "name" => $item["name"]
            ];
        }
        break;
    }
    if ((int)$item["id"] === $adavuId) {
        $updatedCurrent = $item;
        $foundCurrent = true;
    }
}

respond(true, "Practice assessment recorded successfully.", 201, [
    "attempt" => [
        "id" => $attemptId,
        "adavu_id" => $adavuId,
        "attempt_number" => $attemptNumber,
        "source_mode" => $sourceMode,
        "assessment_status" => $eval["assessment_status"],
        "stars_awarded" => $eval["stars_awarded"],
        "overall_score" => $eval["overall_score"],
        "detection_confidence" => $eval["detection_confidence"],
        "confidence_status" => $eval["confidence_status"],
        "overall_feedback" => $eval["overall_feedback"],
        "suggested_next_action" => $eval["suggested_next_action"],
        "unlocked_next_adavu" => $eval["unlocked_next_adavu"],
        "positive_comments" => $eval["positive_summary"],
        "corrective_comments" => $eval["corrective_summary"],
        "criteria_results" => $eval["criteria_results"]
    ],
    "progress" => $updatedCurrent,
    "next_unlocked_adavu" => $nextUnlockedAdavu
]);
?>
