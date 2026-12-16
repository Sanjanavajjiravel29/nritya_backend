<?php
// adavus/adavu_helper.php - Shared helpers for Guided Adavu Learning, Teacher Criteria & Progression

/**
 * Verifies that a reference_videos row exists, is marked Active, and has a readable media file on disk.
 */
function verifyActiveReferenceVideo($conn, $referenceId) {
    $refId = (int)$referenceId;
    if ($refId <= 0) {
        return null;
    }

    $stmt = $conn->prepare(
        "SELECT id, title, category, description, sollukattu, difficulty_level,
                video_path, video_filename, file_size, mime_type,
                reference_type, batch_id, created_by, status
         FROM reference_videos
         WHERE id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param("i", $refId);
    $stmt->execute();
    $ref = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$ref || strcasecmp((string)$ref["status"], "Active") !== 0) {
        return null;
    }

    $relPath = ltrim(str_replace("\\", "/", (string)($ref["video_path"] ?? "")), "/");
    $absPath = realpath(__DIR__ . "/..") . DIRECTORY_SEPARATOR . str_replace("/", DIRECTORY_SEPARATOR, $relPath);
    if ($relPath === "" || !is_file($absPath)) {
        return null;
    }

    $fileSize = (int)($ref["file_size"] ?? 0);
    return [
        "id" => (int)$ref["id"],
        "title" => $ref["title"],
        "category" => $ref["category"],
        "description" => $ref["description"],
        "sollukattu" => $ref["sollukattu"],
        "difficulty_level" => $ref["difficulty_level"],
        "video_path" => $ref["video_path"],
        "video_full_url" => formatMediaUrl($ref["video_path"]),
        "video_filename" => $ref["video_filename"],
        "file_size" => $fileSize,
        "file_size_formatted" => $fileSize > 0 ? round($fileSize / (1024 * 1024), 1) . " MB" : "",
        "mime_type" => $ref["mime_type"],
        "reference_type" => $ref["reference_type"],
        "batch_id" => $ref["batch_id"] !== null ? (int)$ref["batch_id"] : null,
        "status" => $ref["status"]
    ];
}

/**
 * Fetches teacher-approved evaluation criteria for an Adavu.
 */
function getApprovedCriteriaForAdavu($conn, $adavuId) {
    $stmt = $conn->prepare(
        "SELECT id, adavu_id, criterion_key, criterion_name, metric_unit,
                min_value, max_value, target_value, weight, display_order,
                positive_feedback, corrective_feedback, suggested_next_action,
                uncertain_feedback, approval_status, approved_by, approved_at
         FROM adavu_evaluation_criteria
         WHERE adavu_id = ? AND approval_status = 'APPROVED'
         ORDER BY display_order ASC, id ASC"
    );
    $stmt->bind_param("i", $adavuId);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[] = normalizeCriterionRow($row);
    }
    $stmt->close();
    return $rows;
}

/**
 * Fetches all evaluation criteria (for Instructor/Admin review).
 */
function getAllCriteriaForAdavu($conn, $adavuId) {
    $stmt = $conn->prepare(
        "SELECT c.id, c.adavu_id, c.criterion_key, c.criterion_name, c.metric_unit,
                c.min_value, c.max_value, c.target_value, c.weight, c.display_order,
                c.positive_feedback, c.corrective_feedback, c.suggested_next_action,
                c.uncertain_feedback, c.approval_status, c.approved_by, c.approved_at,
                u.full_name AS approved_by_name
         FROM adavu_evaluation_criteria c
         LEFT JOIN users u ON c.approved_by = u.id
         WHERE c.adavu_id = ?
         ORDER BY c.display_order ASC, c.id ASC"
    );
    $stmt->bind_param("i", $adavuId);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $norm = normalizeCriterionRow($row);
        $norm["approved_by_name"] = $row["approved_by_name"] ?? null;
        $rows[] = $norm;
    }
    $stmt->close();
    return $rows;
}

function normalizeCriterionRow($row) {
    return [
        "id" => (int)$row["id"],
        "adavu_id" => (int)$row["adavu_id"],
        "criterion_key" => $row["criterion_key"],
        "criterion_name" => $row["criterion_name"],
        "metric_unit" => $row["metric_unit"],
        "min_value" => $row["min_value"] !== null ? (float)$row["min_value"] : null,
        "max_value" => $row["max_value"] !== null ? (float)$row["max_value"] : null,
        "target_value" => $row["target_value"] !== null ? (float)$row["target_value"] : null,
        "weight" => (float)$row["weight"],
        "display_order" => (int)$row["display_order"],
        "positive_feedback" => $row["positive_feedback"],
        "corrective_feedback" => $row["corrective_feedback"],
        "suggested_next_action" => $row["suggested_next_action"],
        "uncertain_feedback" => $row["uncertain_feedback"],
        "approval_status" => $row["approval_status"],
        "approved_by" => $row["approved_by"] !== null ? (int)$row["approved_by"] : null,
        "approved_at" => $row["approved_at"]
    ];
}

/**
 * Fetches ordered steps for an Adavu.
 */
function getAdavuSteps($conn, $adavuId) {
    $stmt = $conn->prepare(
        "SELECT id, adavu_id, step_number, title, instruction, sollukattu,
                ref_start_sec, ref_end_sec, practice_guidance
         FROM adavu_steps
         WHERE adavu_id = ?
         ORDER BY step_number ASC, id ASC"
    );
    $stmt->bind_param("i", $adavuId);
    $stmt->execute();
    $res = $stmt->get_result();
    $steps = [];
    while ($row = $res->fetch_assoc()) {
        $steps[] = [
            "id" => (int)$row["id"],
            "adavu_id" => (int)$row["adavu_id"],
            "step_number" => (int)$row["step_number"],
            "title" => $row["title"],
            "instruction" => $row["instruction"],
            "sollukattu" => $row["sollukattu"],
            "ref_start_sec" => $row["ref_start_sec"] !== null ? (float)$row["ref_start_sec"] : null,
            "ref_end_sec" => $row["ref_end_sec"] !== null ? (float)$row["ref_end_sec"] : null,
            "practice_guidance" => $row["practice_guidance"]
        ];
    }
    $stmt->close();
    return $steps;
}

/**
 * Synchronizes activation readiness for an Adavu.
 * Strictly prevents activation when either an active valid reference video OR teacher-approved criteria is missing.
 */
function syncAdavuActivation($conn, $adavuId, $requestActivate = null, $approverUserId = null) {
    $stmt = $conn->prepare("SELECT * FROM adavus WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $adavuId);
    $stmt->execute();
    $adavu = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$adavu) {
        return [false, "Adavu not found.", null];
    }

    $ref = !empty($adavu["reference_id"]) ? verifyActiveReferenceVideo($conn, $adavu["reference_id"]) : null;
    $approvedCriteria = getApprovedCriteriaForAdavu($conn, $adavuId);
    $hasValidRef = ($ref !== null);
    $hasApprovedCriteria = count($approvedCriteria) > 0;

    $wantActive = ($requestActivate === null) ? ((int)$adavu["is_active"] === 1) : (bool)$requestActivate;
    $newIsActive = 0;
    $newStatus = "DRAFT";
    $message = "Adavu updated.";

    if (!$hasValidRef) {
        $newIsActive = 0;
        $newStatus = "AWAITING_REFERENCE";
        $message = "A valid Active reference video is required before activating this Adavu.";
    } elseif (!$hasApprovedCriteria) {
        $newIsActive = 0;
        $newStatus = "AWAITING_CRITERIA";
        $message = "Teacher-approved evaluation criteria are required before activating this Adavu.";
    } elseif ($wantActive) {
        $newIsActive = 1;
        $newStatus = "ACTIVE";
        $message = "Adavu is active and ready for guided student practice.";
    } else {
        $newIsActive = 0;
        $newStatus = "INACTIVE";
        $message = "Adavu saved as inactive.";
    }

    if ($newIsActive === 1 && $approverUserId !== null) {
        $upStmt = $conn->prepare(
            "UPDATE adavus
             SET is_active = ?, activation_status = ?, approved_by = ?, approved_at = NOW()
             WHERE id = ?"
        );
        $upStmt->bind_param("isii", $newIsActive, $newStatus, $approverUserId, $adavuId);
    } else {
        $upStmt = $conn->prepare(
            "UPDATE adavus
             SET is_active = ?, activation_status = ?
             WHERE id = ?"
        );
        $upStmt->bind_param("isi", $newIsActive, $newStatus, $adavuId);
    }
    $upStmt->execute();
    $upStmt->close();

    $canActivate = ($hasValidRef && $hasApprovedCriteria);
    if ($requestActivate === true && !$canActivate) {
        return [false, $message, ["is_active" => 0, "activation_status" => $newStatus]];
    }

    return [true, $message, ["is_active" => $newIsActive, "activation_status" => $newStatus]];
}

/**
 * Computes authoritative sequential unlock state and student progress across the Adavu curriculum.
 * Never trusts client-submitted unlock flags.
 */
function computeStudentAdavuProgression($conn, $studentId, $includeInactive = false) {
    $sql = "
        SELECT a.*,
               sap.best_stars, sap.latest_stars, sap.attempts_count,
               sap.last_assessment_status, sap.first_unlocked_at,
               sap.mastered_at, sap.last_practiced_at,
               (SELECT COUNT(*) FROM adavu_steps st WHERE st.adavu_id = a.id) AS steps_count,
               (SELECT COUNT(*) FROM adavu_evaluation_criteria c WHERE c.adavu_id = a.id AND c.approval_status = 'APPROVED') AS approved_criteria_count
        FROM adavus a
        LEFT JOIN student_adavu_progress sap
               ON sap.adavu_id = a.id AND sap.student_id = ?
        ORDER BY a.sequence_order ASC, a.id ASC
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $studentId);
    $stmt->execute();
    $res = $stmt->get_result();

    $rawRows = [];
    while ($row = $res->fetch_assoc()) {
        $rawRows[] = $row;
    }
    $stmt->close();

    $items = [];
    $awaitingList = [];
    $activePrevAdavu = null;
    $activePrevUnlockedNext = true;

    foreach ($rawRows as $row) {
        $adavuId = (int)$row["id"];
        $ref = !empty($row["reference_id"]) ? verifyActiveReferenceVideo($conn, $row["reference_id"]) : null;
        $approvedCount = (int)$row["approved_criteria_count"];
        $isEligibleActive = ((int)$row["is_active"] === 1) && ($ref !== null) && ($approvedCount > 0);

        if (!$isEligibleActive) {
            $awaitingList[] = [
                "id" => $adavuId,
                "sequence_order" => (int)$row["sequence_order"],
                "name" => $row["name"],
                "activation_status" => $ref === null ? "AWAITING_REFERENCE" : ($approvedCount === 0 ? "AWAITING_CRITERIA" : $row["activation_status"]),
                "has_active_reference" => ($ref !== null),
                "approved_criteria_count" => $approvedCount
            ];
            if (!$includeInactive) {
                continue;
            }
        }

        $minStarsToUnlock = max(1, min(5, (int)$row["min_stars_to_unlock"]));
        $bestStars = $row["best_stars"] !== null ? (int)$row["best_stars"] : 0;
        $latestStars = $row["latest_stars"] !== null ? (int)$row["latest_stars"] : null;
        $attemptsCount = $row["attempts_count"] !== null ? (int)$row["attempts_count"] : 0;

        if (!$isEligibleActive) {
            $isUnlocked = false;
            $unlockReason = "Awaiting instructor-approved reference and evaluation criteria.";
        } elseif ($activePrevAdavu === null) {
            // First active Adavu in the sequence is unlocked automatically when activated
            $isUnlocked = true;
            $unlockReason = "Starting Adavu — Unlocked for practice.";
        } elseif ($activePrevUnlockedNext) {
            $isUnlocked = true;
            $unlockReason = "Unlocked after earning {$activePrevAdavu['min_stars_to_unlock']}+ stars on {$activePrevAdavu['name']}.";
        } else {
            $isUnlocked = false;
            $unlockReason = "Earn {$activePrevAdavu['min_stars_to_unlock']}+ stars on {$activePrevAdavu['name']} to unlock.";
        }

        $isMastered = $isEligibleActive && ($bestStars >= $minStarsToUnlock);

        $item = [
            "id" => $adavuId,
            "sequence_order" => (int)$row["sequence_order"],
            "slug" => $row["slug"],
            "name" => $row["name"],
            "description" => $isUnlocked || $includeInactive ? $row["description"] : null,
            "min_stars_to_unlock" => $minStarsToUnlock,
            "is_active" => $isEligibleActive,
            "activation_status" => $isEligibleActive ? "ACTIVE" : ($ref === null ? "AWAITING_REFERENCE" : ($approvedCount === 0 ? "AWAITING_CRITERIA" : $row["activation_status"])),
            "is_unlocked" => $isUnlocked,
            "unlock_reason" => $unlockReason,
            "best_stars" => $bestStars,
            "latest_stars" => $latestStars,
            "attempts_count" => $attemptsCount,
            "is_mastered" => $isMastered,
            "last_assessment_status" => $row["last_assessment_status"] ?? "NOT_STARTED",
            "last_practiced_at" => $row["last_practiced_at"],
            "steps_count" => ($isUnlocked || $includeInactive) ? (int)$row["steps_count"] : 0,
            "approved_criteria_count" => ($isUnlocked || $includeInactive) ? $approvedCount : 0,
            // Redact video/reference details when locked for a student
            "reference" => ($isUnlocked || $includeInactive) ? $ref : null
        ];

        $items[] = $item;

        if ($isEligibleActive) {
            $activePrevAdavu = [
                "id" => $adavuId,
                "name" => $row["name"],
                "min_stars_to_unlock" => $minStarsToUnlock
            ];
            $activePrevUnlockedNext = $isMastered;
        }
    }

    return [
        "adavus" => $items,
        "awaiting_activation" => $awaitingList
    ];
}

/**
 * Deterministic server-side movement evaluator strictly gated on teacher-approved criteria
 * and reliable detection confidence. Never invents criteria or awards stars on uncertain input.
 */
function evaluateAttemptAgainstApprovedCriteria($approvedCriteria, $submittedObservations, $overallConfidence, $clientConfidenceStatus, $minStarsToUnlock = 4) {
    if (empty($approvedCriteria)) {
        return [
            "valid" => false,
            "error" => "No teacher-approved evaluation criteria exist for this Adavu."
        ];
    }

    $confVal = is_numeric($overallConfidence) ? max(0.0, min(1.0, (float)$overallConfidence)) : null;
    $clientStatusUpper = strtoupper(trim((string)($clientConfidenceStatus ?? "")));

    $obsByKey = [];
    $obsById = [];
    if (is_array($submittedObservations)) {
        foreach ($submittedObservations as $obs) {
            if (!is_array($obs)) continue;
            if (!empty($obs["criterion_key"])) {
                $obsByKey[trim((string)$obs["criterion_key"])] = $obs;
            }
            if (!empty($obs["criterion_id"])) {
                $obsById[(int)$obs["criterion_id"]] = $obs;
            }
        }
    }

    // Whole-attempt uncertain gate
    $forceAllUncertain = ($clientStatusUpper === "UNCERTAIN") || ($confVal === null) || ($confVal < 0.50);

    $criteriaResults = [];
    $totalWeight = 0.0;
    $detectedWeight = 0.0;
    $passedWeight = 0.0;
    $positiveComments = [];
    $correctiveComments = [];
    $nextActions = [];

    foreach ($approvedCriteria as $c) {
        $weight = max(0.1, (float)$c["weight"]);
        $totalWeight += $weight;
        $cId = (int)$c["id"];
        $cKey = (string)$c["criterion_key"];
        $cName = (string)$c["criterion_name"];
        $obs = $obsById[$cId] ?? ($obsByKey[$cKey] ?? null);

        $critConf = ($obs && isset($obs["confidence_score"]) && is_numeric($obs["confidence_score"]))
            ? max(0.0, min(1.0, (float)$obs["confidence_score"]))
            : $confVal;
        $critStatusReq = strtoupper(trim((string)($obs["detection_status"] ?? "")));

        $isCritUncertain = $forceAllUncertain
            || ($obs === null)
            || ($critStatusReq === "UNCERTAIN")
            || ($critConf === null)
            || ($critConf < 0.45);

        $observedVal = ($obs && isset($obs["observed_value"]) && is_numeric($obs["observed_value"]))
            ? (float)$obs["observed_value"]
            : null;

        $meets = null;
        if (!$isCritUncertain) {
            if ($observedVal !== null && ($c["min_value"] !== null || $c["max_value"] !== null)) {
                $meetsMin = ($c["min_value"] === null) || ($observedVal >= (float)$c["min_value"]);
                $meetsMax = ($c["max_value"] === null) || ($observedVal <= (float)$c["max_value"]);
                $meets = ($meetsMin && $meetsMax);
            } elseif ($obs && array_key_exists("meets_criterion", $obs) && is_bool($obs["meets_criterion"])) {
                $meets = (bool)$obs["meets_criterion"];
            } elseif ($obs && array_key_exists("meets_criterion", $obs) && ($obs["meets_criterion"] === 0 || $obs["meets_criterion"] === 1)) {
                $meets = ((int)$obs["meets_criterion"] === 1);
            } else {
                // Without a verifiable measurement against teacher criteria, treat as uncertain rather than guessing
                $isCritUncertain = true;
            }
        }

        if ($isCritUncertain) {
            $uncertainMsg = !empty($c["uncertain_feedback"])
                ? $c["uncertain_feedback"]
                : "Could not reliably detect {$cName}. Keep your full body clearly visible and retry.";
            $uncertainAction = "Adjust lighting and camera framing so your posture is clearly visible, then repeat this attempt.";
            $criteriaResults[] = [
                "criterion_id" => $cId,
                "criterion_key" => $cKey,
                "criterion_name" => $cName,
                "meets_criterion" => null,
                "detection_status" => "UNCERTAIN",
                "confidence_score" => $critConf,
                "observed_value" => $observedVal,
                "feedback_type" => "UNCERTAIN",
                "positive_comment" => null,
                "corrective_comment" => null,
                "feedback_comment" => $uncertainMsg,
                "suggested_next_action" => $uncertainAction
            ];
            continue;
        }

        $detectedWeight += $weight;
        $detStatus = ($critStatusReq === "PARTIAL" || ($critConf !== null && $critConf < 0.70)) ? "PARTIAL" : "DETECTED";

        if ($meets) {
            $passedWeight += $weight;
            $comment = (string)$c["positive_feedback"];
            $positiveComments[] = $comment;
            $nextAction = "Maintain this form as you repeat the adavu.";
            $criteriaResults[] = [
                "criterion_id" => $cId,
                "criterion_key" => $cKey,
                "criterion_name" => $cName,
                "meets_criterion" => true,
                "detection_status" => $detStatus,
                "confidence_score" => $critConf,
                "observed_value" => $observedVal,
                "feedback_type" => "POSITIVE",
                "positive_comment" => $comment,
                "corrective_comment" => null,
                "feedback_comment" => $comment,
                "suggested_next_action" => $nextAction
            ];
        } else {
            $comment = (string)$c["corrective_feedback"];
            $correctiveComments[] = $comment;
            $nextAction = !empty($c["suggested_next_action"])
                ? (string)$c["suggested_next_action"]
                : "Focus on correcting {$cName} and try another attempt.";
            $nextActions[] = $nextAction;
            $criteriaResults[] = [
                "criterion_id" => $cId,
                "criterion_key" => $cKey,
                "criterion_name" => $cName,
                "meets_criterion" => false,
                "detection_status" => $detStatus,
                "confidence_score" => $critConf,
                "observed_value" => $observedVal,
                "feedback_type" => "CORRECTIVE",
                "positive_comment" => null,
                "corrective_comment" => $comment,
                "feedback_comment" => $comment,
                "suggested_next_action" => $nextAction
            ];
        }
    }

    // If overall detection is uncertain OR fewer than half of criteria weights were reliably detected:
    // Mark entire attempt UNCERTAIN, award NO stars, trigger NO false failure, unlock NOTHING.
    if ($forceAllUncertain || $detectedWeight <= 0.0 || ($detectedWeight / max(0.01, $totalWeight)) < 0.50) {
        // Ensure zero false positive/corrective feedback is leaked on an overall-uncertain attempt
        foreach ($criteriaResults as &$r) {
            $r["meets_criterion"] = null;
            $r["detection_status"] = "UNCERTAIN";
            $r["feedback_type"] = "UNCERTAIN";
            $r["positive_comment"] = null;
            $r["corrective_comment"] = null;
            $r["feedback_comment"] = "Detection was uncertain for {$r['criterion_name']}. Please try again with full-body framing.";
            $r["suggested_next_action"] = "Reposition camera with full-body visibility and steady lighting, then retry.";
        }
        unset($r);

        return [
            "valid" => true,
            "assessment_status" => "UNCERTAIN",
            "confidence_status" => "UNCERTAIN",
            "detection_confidence" => $confVal,
            "stars_awarded" => null,
            "overall_score" => null,
            "unlocked_next_adavu" => false,
            "overall_feedback" => "Movement detection was uncertain, so this attempt was not scored. Ensure your full posture is visible and try again.",
            "suggested_next_action" => "Check lighting and step back so head-to-foot landmarks are clear, then attempt again.",
            "positive_summary" => [],
            "corrective_summary" => [],
            "criteria_results" => $criteriaResults
        ];
    }

    $ratio = max(0.0, min(1.0, $passedWeight / $detectedWeight));
    $overallScore = round($ratio * 100.0, 2);
    $stars = (int)max(0, min(5, round($ratio * 5.0)));
    $confidenceStatus = ($confVal >= 0.75) ? "HIGH" : (($confVal >= 0.55) ? "MEDIUM" : "LOW");
    $unlockedNext = ($stars >= $minStarsToUnlock);

    if ($unlockedNext) {
        $overallFeedback = !empty($positiveComments)
            ? $positiveComments[0] . " Great work earning {$stars} out of 5 stars!"
            : "Strong execution across teacher-approved criteria ({$stars}/5 stars). Next Adavu unlocked!";
        $suggestedAction = !empty($correctiveComments)
            ? "You unlocked the next Adavu! Keep refining: " . $correctiveComments[0]
            : "Proceed to the next Adavu or repeat to aim for 5 stars.";
    } else {
        $overallFeedback = !empty($correctiveComments)
            ? $correctiveComments[0]
            : "Earned {$stars}/5 stars. Keep practising the teacher criteria to reach {$minStarsToUnlock} stars.";
        $suggestedAction = !empty($nextActions)
            ? $nextActions[0]
            : "Review the reference demonstration and aim for at least {$minStarsToUnlock} stars to unlock the next Adavu.";
    }

    return [
        "valid" => true,
        "assessment_status" => "EVALUATED",
        "confidence_status" => $confidenceStatus,
        "detection_confidence" => $confVal,
        "stars_awarded" => $stars,
        "overall_score" => $overallScore,
        "unlocked_next_adavu" => $unlockedNext,
        "overall_feedback" => $overallFeedback,
        "suggested_next_action" => $suggestedAction,
        "positive_summary" => $positiveComments,
        "corrective_summary" => $correctiveComments,
        "criteria_results" => $criteriaResults
    ];
}
?>
