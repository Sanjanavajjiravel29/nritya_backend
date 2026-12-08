<?php
// config/notification_helper.php - Persistent role-based notification engine & device token registry

/**
 * Ensures notifications and user_notification_devices tables exist in nritya_hub.
 */
function ensureNotificationTables($conn) {
    static $initialized = false;
    if ($initialized) {
        return;
    }

    $conn->query(
        "CREATE TABLE IF NOT EXISTS notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            recipient_user_id INT NOT NULL,
            recipient_role ENUM('admin', 'instructor', 'student') NOT NULL,
            batch_id INT NULL,
            type VARCHAR(60) NOT NULL,
            category ENUM('CLASSES', 'PRACTICE', 'FEES', 'PROGRAMS', 'SYSTEM') NOT NULL DEFAULT 'SYSTEM',
            title VARCHAR(200) NOT NULL,
            body TEXT NOT NULL,
            reference_type VARCHAR(50) NULL,
            reference_id INT NULL,
            event_key VARCHAR(160) NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            read_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_recipient_event (recipient_user_id, event_key),
            INDEX idx_notif_user_read (recipient_user_id, is_read, id),
            INDEX idx_notif_role_created (recipient_role, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $conn->query(
        "CREATE TABLE IF NOT EXISTS user_notification_devices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            auth_token_hash VARCHAR(64) NULL,
            device_token VARCHAR(255) NOT NULL,
            platform VARCHAR(20) NOT NULL DEFAULT 'android',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_device_token (device_token),
            INDEX idx_user_active (user_id, is_active),
            INDEX idx_auth_hash (auth_token_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $initialized = true;
}

/**
 * Normalize notification category into allowed ENUM values.
 */
function normalizeNotificationCategory($category) {
    $upper = strtoupper(trim((string)$category));
    $allowed = ['CLASSES', 'PRACTICE', 'FEES', 'PROGRAMS', 'SYSTEM'];
    return in_array($upper, $allowed, true) ? $upper : 'SYSTEM';
}

/**
 * Persist a notification for one specific recipient.
 * When $eventKey is supplied, database unique constraint prevents duplicate alerts.
 */
function createUserNotification(
    $conn,
    $recipientUserId,
    $recipientRole,
    $type,
    $category,
    $title,
    $body,
    $referenceType = null,
    $referenceId = null,
    $batchId = null,
    $eventKey = null
) {
    ensureNotificationTables($conn);

    $uid = (int)$recipientUserId;
    if ($uid <= 0) {
        return false;
    }

    $role = strtolower(trim((string)$recipientRole));
    if (!in_array($role, ['admin', 'instructor', 'student'], true)) {
        return false;
    }

    $cat = normalizeNotificationCategory($category);
    $cleanType = substr(trim((string)$type), 0, 60);
    $cleanTitle = substr(trim((string)$title), 0, 200);
    $cleanBody = trim((string)$body);
    if ($cleanTitle === '' || $cleanBody === '') {
        return false;
    }

    $refType = ($referenceType !== null && trim((string)$referenceType) !== '') ? substr(trim((string)$referenceType), 0, 50) : null;
    $refId = ($referenceId !== null && (int)$referenceId > 0) ? (int)$referenceId : null;
    $bId = ($batchId !== null && (int)$batchId > 0) ? (int)$batchId : null;
    $eKey = ($eventKey !== null && trim((string)$eventKey) !== '') ? substr(trim((string)$eventKey), 0, 160) : null;

    $stmt = $conn->prepare(
        "INSERT IGNORE INTO notifications
            (recipient_user_id, recipient_role, batch_id, type, category, title, body, reference_type, reference_id, event_key)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param(
        "isisssssis",
        $uid,
        $role,
        $bId,
        $cleanType,
        $cat,
        $cleanTitle,
        $cleanBody,
        $refType,
        $refId,
        $eKey
    );
    $ok = $stmt->execute();
    $inserted = $ok && $stmt->affected_rows > 0;
    $stmt->close();

    return $inserted;
}

/**
 * Notify all active administrators.
 */
function notifyAdmins(
    $conn,
    $type,
    $category,
    $title,
    $body,
    $referenceType = null,
    $referenceId = null,
    $batchId = null,
    $eventKeyPrefix = null
) {
    ensureNotificationTables($conn);
    $res = $conn->query("SELECT id FROM users WHERE role = 'admin' AND LOWER(COALESCE(status, 'active')) = 'active'");
    if (!$res) {
        return 0;
    }

    $count = 0;
    while ($row = $res->fetch_assoc()) {
        $adminId = (int)$row['id'];
        $eKey = $eventKeyPrefix ? ($eventKeyPrefix . "_u" . $adminId) : null;
        if (createUserNotification($conn, $adminId, 'admin', $type, $category, $title, $body, $referenceType, $referenceId, $batchId, $eKey)) {
            $count++;
        }
    }
    return $count;
}

/**
 * Notify only the assigned instructor of a specific batch.
 */
function notifyBatchInstructor(
    $conn,
    $batchId,
    $type,
    $category,
    $title,
    $body,
    $referenceType = null,
    $referenceId = null,
    $eventKeyPrefix = null
) {
    ensureNotificationTables($conn);
    $bid = (int)$batchId;
    if ($bid <= 0) {
        return 0;
    }

    $stmt = $conn->prepare(
        "SELECT b.instructor_id, u.role
         FROM batches b
         JOIN users u ON b.instructor_id = u.id
         WHERE b.id = ? AND LOWER(COALESCE(u.status, 'active')) = 'active'
         LIMIT 1"
    );
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param("i", $bid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || empty($row['instructor_id'])) {
        return 0;
    }

    $instId = (int)$row['instructor_id'];
    $instRole = in_array(strtolower((string)$row['role']), ['admin', 'instructor'], true)
        ? strtolower((string)$row['role'])
        : 'instructor';
    $eKey = $eventKeyPrefix ? ($eventKeyPrefix . "_u" . $instId) : null;

    return createUserNotification($conn, $instId, $instRole, $type, $category, $title, $body, $referenceType, $referenceId, $bid, $eKey) ? 1 : 0;
}

/**
 * Notify ONLY active students currently enrolled in the given batch.
 */
function notifyBatchStudents(
    $conn,
    $batchId,
    $type,
    $category,
    $title,
    $body,
    $referenceType = null,
    $referenceId = null,
    $eventKeyPrefix = null
) {
    ensureNotificationTables($conn);
    $bid = (int)$batchId;
    if ($bid <= 0) {
        return 0;
    }

    $stmt = $conn->prepare(
        "SELECT DISTINCT bs.student_id
         FROM batch_students bs
         JOIN users u ON bs.student_id = u.id
         WHERE bs.batch_id = ?
           AND bs.status = 'Active'
           AND u.role = 'student'
           AND LOWER(COALESCE(u.status, 'active')) = 'active'"
    );
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param("i", $bid);
    $stmt->execute();
    $res = $stmt->get_result();

    $studentIds = [];
    while ($row = $res->fetch_assoc()) {
        $studentIds[] = (int)$row['student_id'];
    }
    $stmt->close();

    // Also include students whose primary users.batch_id matches in case batch_students wasn't backfilled
    $uStmt = $conn->prepare(
        "SELECT id FROM users WHERE batch_id = ? AND role = 'student' AND LOWER(COALESCE(status, 'active')) = 'active'"
    );
    if ($uStmt) {
        $uStmt->bind_param("i", $bid);
        $uStmt->execute();
        $uRes = $uStmt->get_result();
        while ($ur = $uRes->fetch_assoc()) {
            $sid = (int)$ur['id'];
            if (!in_array($sid, $studentIds, true)) {
                $studentIds[] = $sid;
            }
        }
        $uStmt->close();
    }

    $count = 0;
    foreach ($studentIds as $sid) {
        $eKey = $eventKeyPrefix ? ($eventKeyPrefix . "_u" . $sid) : null;
        if (createUserNotification($conn, $sid, 'student', $type, $category, $title, $body, $referenceType, $referenceId, $bid, $eKey)) {
            $count++;
        }
    }
    return $count;
}

/**
 * Resolve target batches of a published academy programme announcement and notify ONLY matching recipients.
 */
function notifyAnnouncementAudience($conn, array $announcement) {
    ensureNotificationTables($conn);
    $status = ucfirst(strtolower(trim((string)($announcement['status'] ?? 'Published'))));
    if ($status !== 'Published') {
        return 0;
    }

    $annId = (int)($announcement['id'] ?? 0);
    if ($annId <= 0) {
        return 0;
    }

    $title = trim((string)($announcement['title'] ?? 'Academy Programme'));
    $categoryLabel = trim((string)($announcement['category'] ?? 'Program'));
    $eventDate = trim((string)($announcement['event_date'] ?? ''));
    $venue = trim((string)($announcement['venue'] ?? ''));
    $targetBatchesRaw = trim((string)($announcement['target_batches'] ?? 'All Batches'));

    $detailsParts = array_filter([$categoryLabel, $eventDate, $venue]);
    $notifTitle = "Programme Announcement: " . $title;
    $notifBody = trim((string)($announcement['body'] ?? ''));
    if (!empty($detailsParts)) {
        $notifBody = implode(" · ", $detailsParts) . ($notifBody !== '' ? "\n" . $notifBody : '');
    }

    // Include content signature in event_key so re-publishing with updated schedule notifies cleanly without spamming identical retries
    $sig = substr(md5($title . '|' . $eventDate . '|' . $venue . '|' . $targetBatchesRaw), 0, 10);
    $keyPrefix = "ann_{$annId}_{$sig}";

    $sent = 0;
    // Notify admins of published programme confirmation
    $sent += notifyAdmins(
        $conn,
        'program_announcement',
        'PROGRAMS',
        "Published: " . $title,
        $notifBody,
        'announcement',
        $annId,
        null,
        $keyPrefix
    );

    $isAllBatches = ($targetBatchesRaw === '' || stripos($targetBatchesRaw, 'all batch') !== false);
    if ($isAllBatches) {
        // Notify all active instructors
        $iRes = $conn->query("SELECT id FROM users WHERE role = 'instructor' AND LOWER(COALESCE(status, 'active')) = 'active'");
        if ($iRes) {
            while ($ir = $iRes->fetch_assoc()) {
                $uid = (int)$ir['id'];
                if (createUserNotification($conn, $uid, 'instructor', 'program_announcement', 'PROGRAMS', $notifTitle, $notifBody, 'announcement', $annId, null, "{$keyPrefix}_u{$uid}")) {
                    $sent++;
                }
            }
        }
        // Notify all active students
        $sRes = $conn->query("SELECT id FROM users WHERE role = 'student' AND LOWER(COALESCE(status, 'active')) = 'active'");
        if ($sRes) {
            while ($sr = $sRes->fetch_assoc()) {
                $uid = (int)$sr['id'];
                if (createUserNotification($conn, $uid, 'student', 'program_announcement', 'PROGRAMS', $notifTitle, $notifBody, 'announcement', $annId, null, "{$keyPrefix}_u{$uid}")) {
                    $sent++;
                }
            }
        }
        return $sent;
    }

    // Resolve targeted batch IDs strictly from $targetBatchesRaw (no unrelated batches receive it)
    $names = array_values(array_filter(array_map('trim', explode(',', $targetBatchesRaw))));
    $targetBatchIds = [];
    if (!empty($names)) {
        $bStmt = $conn->prepare("SELECT id, batch_name FROM batches");
        if ($bStmt) {
            $bStmt->execute();
            $bRes = $bStmt->get_result();
            while ($br = $bRes->fetch_assoc()) {
                foreach ($names as $needle) {
                    if (strcasecmp($br['batch_name'], $needle) === 0 || stripos($br['batch_name'], $needle) !== false) {
                        $targetBatchIds[] = (int)$br['id'];
                        break;
                    }
                }
            }
            $bStmt->close();
        }
    }

    $targetBatchIds = array_values(array_unique($targetBatchIds));
    foreach ($targetBatchIds as $bid) {
        $sent += notifyBatchInstructor($conn, $bid, 'program_announcement', 'PROGRAMS', $notifTitle, $notifBody, 'announcement', $annId, $keyPrefix);
        $sent += notifyBatchStudents($conn, $bid, 'program_announcement', 'PROGRAMS', $notifTitle, $notifBody, 'announcement', $annId, $keyPrefix);
    }

    return $sent;
}

/**
 * Generates idempotent deadline/overdue notifications on-demand for the signed-in user.
 * Duplicate prevention is guaranteed via UNIQUE KEY (recipient_user_id, event_key).
 */
function syncDynamicRemindersForUser($conn, array $authUser) {
    ensureNotificationTables($conn);
    $uid = (int)($authUser['id'] ?? 0);
    $role = strtolower(trim((string)($authUser['role'] ?? '')));
    if ($uid <= 0) {
        return;
    }

    if ($role === 'student') {
        // 1. Upcoming homework deadlines within next 2 days (not yet submitted by this student)
        $hwStmt = $conn->prepare(
            "SELECT DISTINCT h.id, h.batch_id, h.title, h.due_date, b.batch_name
             FROM homework h
             JOIN batches b ON h.batch_id = b.id
             WHERE h.due_date IS NOT NULL
               AND h.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 2 DAY)
               AND (
                 EXISTS (SELECT 1 FROM batch_students bs WHERE bs.batch_id = h.batch_id AND bs.student_id = ? AND bs.status = 'Active')
                 OR EXISTS (SELECT 1 FROM users u WHERE u.id = ? AND u.batch_id = h.batch_id)
               )
               AND NOT EXISTS (
                 SELECT 1 FROM homework_submissions s WHERE s.homework_id = h.id AND s.student_id = ?
               )"
        );
        if ($hwStmt) {
            $hwStmt->bind_param("iii", $uid, $uid, $uid);
            $hwStmt->execute();
            $hwRes = $hwStmt->get_result();
            while ($hw = $hwRes->fetch_assoc()) {
                $hwId = (int)$hw['id'];
                $due = $hw['due_date'];
                $eventKey = "hw_due_{$hwId}_{$due}_u{$uid}";
                createUserNotification(
                    $conn,
                    $uid,
                    'student',
                    'homework_deadline',
                    'PRACTICE',
                    "Upcoming Deadline: " . $hw['title'],
                    "Practice assignment for " . $hw['batch_name'] . " is due on " . $due . ". Submit your recording before the deadline.",
                    'homework',
                    $hwId,
                    (int)$hw['batch_id'],
                    $eventKey
                );
            }
            $hwStmt->close();
        }

        // 2. Unpaid / Overdue fees belonging strictly to this student
        $feeStmt = $conn->prepare(
            "SELECT id, batch_id, title, amount, due_date, status
             FROM fees_records
             WHERE user_id = ? AND record_type = 'student_fee' AND status IN ('Pending', 'Overdue')"
        );
        if ($feeStmt) {
            $feeStmt->bind_param("i", $uid);
            $feeStmt->execute();
            $fRes = $feeStmt->get_result();
            while ($fee = $fRes->fetch_assoc()) {
                $fid = (int)$fee['id'];
                $st = $fee['status'];
                $isOverdue = (strcasecmp($st, 'Overdue') === 0);
                $type = $isOverdue ? 'fee_overdue' : 'fee_due';
                $eKey = "fee_{$fid}_{$st}_u{$uid}";
                $title = $isOverdue
                    ? ("Overdue Fee Alert: " . ($fee['title'] ?: 'Tuition Fee'))
                    : ("Fee Due Reminder: " . ($fee['title'] ?: 'Tuition Fee'));
                $body = $fee['amount'] . (!empty($fee['due_date']) ? (" · Due " . $fee['due_date']) : '');
                createUserNotification(
                    $conn,
                    $uid,
                    'student',
                    $type,
                    'FEES',
                    $title,
                    $body,
                    'fee',
                    $fid,
                    $fee['batch_id'] ? (int)$fee['batch_id'] : null,
                    $eKey
                );
            }
            $feeStmt->close();
        }
    } elseif ($role === 'admin') {
        // 1. Active Overdue student fee summary (excludes deleted/inactive users)
        $ovRes = $conn->query(
            "SELECT f.id, f.user_id, f.amount, f.base_amount, f.discount_or_deduction, f.paid_amount
             FROM fees_records f
             JOIN users u ON f.user_id = u.id
             WHERE f.record_type = 'student_fee'
               AND f.status = 'Overdue'
               AND LOWER(COALESCE(u.status, 'active')) = 'active'
               AND u.role = 'student'
             ORDER BY f.id DESC"
        );
        if ($ovRes) {
            $ovCount = 0;
            $ovSum = 0;
            $ovMaxId = 0;
            $ovUsers = [];
            while ($r = $ovRes->fetch_assoc()) {
                $fid = (int)$r['id'];
                $net = ($r['base_amount'] !== null && (int)$r['base_amount'] > 0)
                    ? max(0, (int)$r['base_amount'] - (int)($r['discount_or_deduction'] ?? 0))
                    : parseMoneyAmount($r['amount']);
                $rem = max(0, $net - (int)($r['paid_amount'] ?? 0));
                $ovCount++;
                $ovSum += $rem;
                if ($fid > $ovMaxId) $ovMaxId = $fid;
                $ovUsers[(int)$r['user_id']] = true;
            }
            if ($ovCount > 0) {
                $ovDisplay = function_exists('formatRupeeAmount') ? formatRupeeAmount($ovSum) : ("₹" . number_format($ovSum));
                createUserNotification(
                    $conn,
                    $uid,
                    'admin',
                    'fee_overdue_alert',
                    'FEES',
                    "Overdue Student Fees ({$ovCount} invoice" . ($ovCount === 1 ? "" : "s") . ")",
                    count($ovUsers) . " active student(s) have {$ovDisplay} overdue for collection.",
                    'fee',
                    $ovMaxId,
                    null,
                    "adm_overdue_sum_{$ovMaxId}_{$ovCount}_u{$uid}"
                );
            }
        }

        // 2. Active Pending student fee summary (excludes deleted/inactive users; avoids flooding)
        $pendRes = $conn->query(
            "SELECT f.id, f.user_id, f.amount, f.base_amount, f.discount_or_deduction, f.paid_amount
             FROM fees_records f
             JOIN users u ON f.user_id = u.id
             WHERE f.record_type = 'student_fee'
               AND f.status = 'Pending'
               AND LOWER(COALESCE(u.status, 'active')) = 'active'
               AND u.role = 'student'
             ORDER BY f.id DESC"
        );
        if ($pendRes) {
            $pCount = 0;
            $pSum = 0;
            $pMaxId = 0;
            $pUsers = [];
            while ($r = $pendRes->fetch_assoc()) {
                $fid = (int)$r['id'];
                $net = ($r['base_amount'] !== null && (int)$r['base_amount'] > 0)
                    ? max(0, (int)$r['base_amount'] - (int)($r['discount_or_deduction'] ?? 0))
                    : parseMoneyAmount($r['amount']);
                $rem = max(0, $net - (int)($r['paid_amount'] ?? 0));
                $pCount++;
                $pSum += $rem;
                if ($fid > $pMaxId) $pMaxId = $fid;
                $pUsers[(int)$r['user_id']] = true;
            }
            if ($pCount > 0) {
                $pDisplay = function_exists('formatRupeeAmount') ? formatRupeeAmount($pSum) : ("₹" . number_format($pSum));
                createUserNotification(
                    $conn,
                    $uid,
                    'admin',
                    'fee_alert',
                    'FEES',
                    "Pending Student Fees ({$pCount} invoice" . ($pCount === 1 ? "" : "s") . ")",
                    count($pUsers) . " active student(s) have {$pDisplay} in pending tuition fees.",
                    'fee',
                    $pMaxId,
                    null,
                    "adm_pending_sum_{$pMaxId}_{$pCount}_u{$uid}"
                );
            }
        }

        // 3. Latest active published programme announcement (sync once without flooding historical notices)
        $annRes = $conn->query(
            "SELECT id, title, body, category, event_date, venue
             FROM announcements
             WHERE COALESCE(status, 'Published') = 'Published'
             ORDER BY id DESC
             LIMIT 1"
        );
        if ($annRes && ($ann = $annRes->fetch_assoc())) {
            $annId = (int)$ann['id'];
            $chkAnn = $conn->prepare("SELECT id FROM notifications WHERE recipient_user_id = ? AND reference_type = 'announcement' AND reference_id = ? LIMIT 1");
            $alreadyNotified = false;
            if ($chkAnn) {
                $chkAnn->bind_param("ii", $uid, $annId);
                $chkAnn->execute();
                $alreadyNotified = (bool)$chkAnn->get_result()->fetch_assoc();
                $chkAnn->close();
            }
            if (!$alreadyNotified) {
                $parts = array_filter([trim((string)($ann['category'] ?? '')), trim((string)($ann['event_date'] ?? '')), trim((string)($ann['venue'] ?? ''))]);
                $annBody = !empty($parts) ? implode(" · ", $parts) : trim((string)($ann['body'] ?? 'Published academy programme'));
                createUserNotification(
                    $conn,
                    $uid,
                    'admin',
                    'program_announcement',
                    'PROGRAMS',
                    "Published Programme: " . $ann['title'],
                    $annBody,
                    'announcement',
                    $annId,
                    null,
                    "ann_adm_sync_{$annId}_u{$uid}"
                );
            }
        }
    } elseif ($role === 'instructor') {
        // Resolve batches strictly assigned to this instructor
        $instBatches = [];
        $bStmt = $conn->prepare("SELECT id, batch_name FROM batches WHERE instructor_id = ? AND LOWER(COALESCE(status, 'Active')) IN ('active', 'full')");
        if ($bStmt) {
            $bStmt->bind_param("i", $uid);
            $bStmt->execute();
            $bRes = $bStmt->get_result();
            while ($br = $bRes->fetch_assoc()) {
                $instBatches[(int)$br['id']] = $br['batch_name'];
            }
            $bStmt->close();
        }

        if (!empty($instBatches)) {
            // 1. Existing Pending homework submissions awaiting instructor review (top 3 + backlog count)
            $subStmt = $conn->prepare(
                "SELECT s.id, s.batch_id, s.topic, s.file_details, stu.full_name AS student_name, b.batch_name
                 FROM homework_submissions s
                 JOIN batches b ON s.batch_id = b.id
                 JOIN users stu ON s.student_id = stu.id
                 WHERE b.instructor_id = ?
                   AND s.status = 'Pending'
                   AND LOWER(COALESCE(stu.status, 'active')) = 'active'
                 ORDER BY s.id DESC"
            );
            if ($subStmt) {
                $subStmt->bind_param("i", $uid);
                $subStmt->execute();
                $sRes = $subStmt->get_result();
                $pendingSubs = [];
                while ($sr = $sRes->fetch_assoc()) {
                    $pendingSubs[] = $sr;
                }
                $subStmt->close();

                foreach (array_slice($pendingSubs, 0, 3) as $sr) {
                    $subId = (int)$sr['id'];
                    $bId = (int)$sr['batch_id'];
                    createUserNotification(
                        $conn,
                        $uid,
                        'instructor',
                        'homework_submitted',
                        'PRACTICE',
                        "Pending Review: " . $sr['topic'],
                        $sr['student_name'] . " (" . $sr['batch_name'] . ") is awaiting your feedback" . (!empty($sr['file_details']) ? " · " . $sr['file_details'] : "."),
                        'submission',
                        $subId,
                        $bId,
                        "sub_uploaded_{$subId}_u{$uid}"
                    );
                }
                $totalPendingSubs = count($pendingSubs);
                if ($totalPendingSubs > 3) {
                    $topSub = $pendingSubs[0];
                    $topSubId = (int)$topSub['id'];
                    createUserNotification(
                        $conn,
                        $uid,
                        'instructor',
                        'homework_submitted',
                        'PRACTICE',
                        "{$totalPendingSubs} Practice Submissions Awaiting Review",
                        "You have {$totalPendingSubs} pending student recordings across your assigned batches.",
                        'submission',
                        $topSubId,
                        (int)$topSub['batch_id'],
                        "inst_pending_sub_sum_{$topSubId}_{$totalPendingSubs}_u{$uid}"
                    );
                }
            }

            // 2. Completed / Failed AI movement evaluations ready for instructor review (never sent to students!)
            $aiStmt = $conn->prepare(
                "SELECT a.submission_id, a.status, a.overall_score, s.batch_id, s.topic, stu.full_name AS student_name, b.batch_name
                 FROM ai_movement_analyses a
                 JOIN homework_submissions s ON a.submission_id = s.id
                 JOIN batches b ON s.batch_id = b.id
                 JOIN users stu ON s.student_id = stu.id
                 WHERE b.instructor_id = ?
                   AND s.status = 'Pending'
                   AND LOWER(COALESCE(stu.status, 'active')) = 'active'
                   AND a.status IN ('COMPLETED', 'FAILED')
                 ORDER BY a.id DESC
                 LIMIT 3"
            );
            if ($aiStmt) {
                $aiStmt->bind_param("i", $uid);
                $aiStmt->execute();
                $aRes = $aiStmt->get_result();
                while ($ar = $aRes->fetch_assoc()) {
                    $subId = (int)$ar['submission_id'];
                    $aiSt = $ar['status'];
                    $bId = (int)$ar['batch_id'];
                    if ($aiSt === 'COMPLETED') {
                        $scoreStr = $ar['overall_score'] !== null ? number_format((float)$ar['overall_score'], 1) . "%" : "ready";
                        $aiTitle = "AI Evaluation Ready for Review: " . $ar['topic'];
                        $aiBody = "AI posture analysis for " . $ar['student_name'] . " (" . $ar['batch_name'] . ") scored {$scoreStr} and is ready for your approval.";
                        $aiType = "ai_completed";
                    } else {
                        $aiTitle = "AI Evaluation Needs Manual Review: " . $ar['topic'];
                        $aiBody = "Automated AI evaluation for " . $ar['student_name'] . " (" . $ar['batch_name'] . ") could not complete automatically.";
                        $aiType = "ai_failed";
                    }
                    createUserNotification(
                        $conn,
                        $uid,
                        'instructor',
                        $aiType,
                        'PRACTICE',
                        $aiTitle,
                        $aiBody,
                        'submission',
                        $subId,
                        $bId,
                        "ai_done_{$subId}_{$aiSt}_u{$uid}"
                    );
                }
                $aiStmt->close();
            }
        }

        // 3. Relevant published announcements (All Batches or matching this instructor's batches only)
        $annRes = $conn->query(
            "SELECT id, title, body, category, event_date, venue, target_batches
             FROM announcements
             WHERE COALESCE(status, 'Published') = 'Published'
             ORDER BY id DESC
             LIMIT 2"
        );
        if ($annRes) {
            while ($ann = $annRes->fetch_assoc()) {
                $annId = (int)$ann['id'];
                $targetRaw = trim((string)($ann['target_batches'] ?? 'All Batches'));
                $isAll = ($targetRaw === '' || stripos($targetRaw, 'all batch') !== false);
                $matchesBatch = $isAll;
                if (!$matchesBatch && !empty($instBatches)) {
                    foreach (array_filter(array_map('trim', explode(',', $targetRaw))) as $needle) {
                        foreach ($instBatches as $bName) {
                            if (strcasecmp($bName, $needle) === 0 || stripos($bName, $needle) !== false) {
                                $matchesBatch = true;
                                break 2;
                            }
                        }
                    }
                }
                if (!$matchesBatch) {
                    continue;
                }

                $chkAnn = $conn->prepare("SELECT id FROM notifications WHERE recipient_user_id = ? AND reference_type = 'announcement' AND reference_id = ? LIMIT 1");
                $alreadyNotified = false;
                if ($chkAnn) {
                    $chkAnn->bind_param("ii", $uid, $annId);
                    $chkAnn->execute();
                    $alreadyNotified = (bool)$chkAnn->get_result()->fetch_assoc();
                    $chkAnn->close();
                }
                if (!$alreadyNotified) {
                    $parts = array_filter([trim((string)($ann['category'] ?? '')), trim((string)($ann['event_date'] ?? '')), trim((string)($ann['venue'] ?? ''))]);
                    $annBody = !empty($parts) ? implode(" · ", $parts) . "\n" . trim((string)($ann['body'] ?? '')) : trim((string)($ann['body'] ?? 'Academy announcement'));
                    createUserNotification(
                        $conn,
                        $uid,
                        'instructor',
                        'program_announcement',
                        'PROGRAMS',
                        "Programme Announcement: " . $ann['title'],
                        $annBody,
                        'announcement',
                        $annId,
                        null,
                        "ann_inst_sync_{$annId}_u{$uid}"
                    );
                }
            }
        }
    }
}

/**
 * Helper to fetch unread notification count for a user.
 */
function getUnreadNotificationCount($conn, $userId) {
    ensureNotificationTables($conn);
    $uid = (int)$userId;
    if ($uid <= 0) {
        return 0;
    }
    $stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM notifications WHERE recipient_user_id = ? AND is_read = 0");
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int)($row['cnt'] ?? 0);
}
?>
