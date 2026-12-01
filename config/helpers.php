<?php
// helpers.php - Shared API Utilities, CORS, and Response Formatter

// CORS headers
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER["REQUEST_METHOD"] ?? "") === "OPTIONS") {
    http_response_code(200);
    exit;
}

header("Content-Type: application/json; charset=UTF-8");

/**
 * Parse an integer currency value from strings like "₹2,400", "?45,000 / mo", or "3000".
 */
function parseMoneyAmount($raw) {
    $clean = preg_replace('/[^0-9]/', '', (string)($raw ?? ''));
    return ($clean !== '') ? (int)$clean : 0;
}

/**
 * Format an integer amount using the Indian Rupee symbol in UTF-8.
 */
function formatRupeeAmount($amount) {
    return "₹" . number_format((int)$amount);
}

/**
 * Normalize monetary strings so corrupted leading '?' or missing '₹' always render with '₹'.
 */
function normalizeCurrencyString($raw) {
    $trimmed = trim((string)($raw ?? ''));
    if ($trimmed === '') {
        return $trimmed;
    }
    if (str_starts_with($trimmed, '?')) {
        $trimmed = "₹" . ltrim(substr($trimmed, 1));
    } elseif (!str_contains($trimmed, '₹') && preg_match('/^[0-9][0-9,]*(\s*\/\s*mo)?$/i', $trimmed)) {
        $trimmed = "₹" . $trimmed;
    }
    return $trimmed;
}

/**
 * Compute consistent academy counts, student fee totals, batch summaries, and staff salary summaries.
 * Used by both admin/dashboard_stats.php and fees/list_fees.php as a single source of truth.
 */
function getAcademyFinancialSummary($conn) {
    // 1. Academy Counts (unique active student accounts + distinct active batch enrollments + staff/instructors)
    $studRes = $conn->query("SELECT COUNT(*) as cnt FROM users WHERE role = 'student' AND status = 'active'");
    $enrolledStudentsCount = (int)($studRes ? $studRes->fetch_assoc()["cnt"] : 0);

    $enrollSeatsRes = $conn->query(
        "SELECT COUNT(*) as cnt
         FROM batch_students bs
         JOIN users su ON bs.student_id = su.id
         JOIN batches b ON bs.batch_id = b.id
         WHERE bs.status = 'Active' AND su.role = 'student' AND su.status = 'active'"
    );
    $batchEnrollmentsCount = (int)($enrollSeatsRes ? $enrollSeatsRes->fetch_assoc()["cnt"] : 0);

    $instRes = $conn->query("SELECT COUNT(*) as cnt FROM users WHERE role = 'instructor' AND status = 'active'");
    $activeInstructorsCount = (int)($instRes ? $instRes->fetch_assoc()["cnt"] : 0);

    $adminCntRes = $conn->query("SELECT COUNT(*) as cnt FROM users WHERE role = 'admin' AND status = 'active'");
    $activeAdminsCount = (int)($adminCntRes ? $adminCntRes->fetch_assoc()["cnt"] : 0);

    $activeStaffCount = $activeInstructorsCount + $activeAdminsCount;

    $batchRes = $conn->query("SELECT COUNT(*) as cnt FROM batches WHERE status = 'Active'");
    $activeBatchesCount = (int)($batchRes ? $batchRes->fetch_assoc()["cnt"] : 0);

    // 2. Student Fee Metrics (ONLY valid student records joined to existing users)
    $feeQuery = "
        SELECT f.id, f.user_id, f.batch_id, f.title, f.amount, f.due_date, f.status, f.created_at,
               u.full_name as user_name, u.username, u.email, u.role as user_role, u.staff_role,
               b.batch_name
        FROM fees_records f
        JOIN users u ON f.user_id = u.id
        LEFT JOIN batches b ON f.batch_id = b.id
        WHERE f.record_type = 'student_fee' AND u.role = 'student'
        ORDER BY f.id DESC
    ";
    $feeRes = $conn->query($feeQuery);

    $studentFeeRecords = [];
    $collectedTotal = 0;
    $pendingTotal = 0;
    $overdueTotal = 0;
    $totalBilled = 0;
    $paidCount = 0;
    $pendingCount = 0;
    $overdueCount = 0;
    $batchSummaryMap = [];

    if ($feeRes) {
        while ($row = $feeRes->fetch_assoc()) {
            $amtInt = parseMoneyAmount($row["amount"]);
            $normalizedAmount = formatRupeeAmount($amtInt);
            $statusNorm = ucfirst(strtolower(trim($row["status"] ?? "Pending")));
            $isPaid = (strtolower($statusNorm) === "paid");

            $totalBilled += $amtInt;
            if ($statusNorm === "Paid") {
                $collectedTotal += $amtInt;
                $paidCount++;
            } elseif ($statusNorm === "Overdue") {
                $overdueTotal += $amtInt;
                $overdueCount++;
            } else {
                $pendingTotal += $amtInt;
                $pendingCount++;
            }

            $bKey = $row["batch_id"] ? (string)$row["batch_id"] : "unassigned";
            $bName = !empty($row["batch_name"]) ? $row["batch_name"] : "General / Academy";
            if (!isset($batchSummaryMap[$bKey])) {
                $batchSummaryMap[$bKey] = [
                    "batch_id" => $row["batch_id"] ? (int)$row["batch_id"] : null,
                    "batch_name" => $bName,
                    "total_billed" => 0,
                    "total_collected" => 0,
                    "outstanding_amount" => 0,
                    "invoice_count" => 0,
                    "paid_count" => 0,
                    "unpaid_count" => 0
                ];
            }
            $batchSummaryMap[$bKey]["total_billed"] += $amtInt;
            $batchSummaryMap[$bKey]["invoice_count"]++;
            if ($isPaid) {
                $batchSummaryMap[$bKey]["total_collected"] += $amtInt;
                $batchSummaryMap[$bKey]["paid_count"]++;
            } else {
                $batchSummaryMap[$bKey]["outstanding_amount"] += $amtInt;
                $batchSummaryMap[$bKey]["unpaid_count"]++;
            }

            $studentFeeRecords[] = [
                "id" => (int)$row["id"],
                "record_type" => "student_fee",
                "user_id" => (int)$row["user_id"],
                "user_name" => $row["user_name"],
                "user_role" => $row["user_role"],
                "staff_role" => $row["staff_role"],
                "batch_id" => $row["batch_id"] ? (int)$row["batch_id"] : null,
                "batch_name" => $row["batch_name"],
                "title" => $row["title"],
                "amount" => $normalizedAmount,
                "amount_numeric" => $amtInt,
                "due_date" => $row["due_date"] ?: "Due upon receipt",
                "status" => $statusNorm,
                "is_paid" => $isPaid,
                "created_at" => $row["created_at"]
            ];
        }
    }

    $invoiceCount = count($studentFeeRecords);
    $outstandingFeesTotal = $pendingTotal + $overdueTotal;
    $collectionPct = ($totalBilled > 0) ? (int)round(($collectedTotal / $totalBilled) * 100) : 0;
    $collectionProgress = ($totalBilled > 0) ? round($collectedTotal / $totalBilled, 2) : 0.0;

    $batchSummaries = [];
    foreach ($batchSummaryMap as $bs) {
        $batchSummaries[] = [
            "batch_id" => $bs["batch_id"],
            "batch_name" => $bs["batch_name"],
            "total_billed" => $bs["total_billed"],
            "total_billed_text" => formatRupeeAmount($bs["total_billed"]),
            "total_collected" => $bs["total_collected"],
            "total_collected_text" => formatRupeeAmount($bs["total_collected"]),
            "outstanding_amount" => $bs["outstanding_amount"],
            "outstanding_amount_text" => formatRupeeAmount($bs["outstanding_amount"]),
            "invoice_count" => $bs["invoice_count"],
            "paid_count" => $bs["paid_count"],
            "unpaid_count" => $bs["unpaid_count"]
        ];
    }

    // 3. Staff Salary Records & Summary (single source of truth combining fees_records + active instructors)
    $assignedBatchesByInstructor = [];
    $bAssignRes = $conn->query("SELECT instructor_id, batch_name FROM batches WHERE instructor_id IS NOT NULL ORDER BY id ASC");
    if ($bAssignRes) {
        while ($br = $bAssignRes->fetch_assoc()) {
            $iid = (int)$br["instructor_id"];
            if (!isset($assignedBatchesByInstructor[$iid])) {
                $assignedBatchesByInstructor[$iid] = [];
            }
            $assignedBatchesByInstructor[$iid][] = $br["batch_name"];
        }
    }

    $salaryQuery = "
        SELECT f.id, f.user_id, f.batch_id, f.title, f.amount, f.due_date, f.status, f.created_at,
               u.full_name as user_name, u.username, u.email, u.role as user_role, u.staff_role, u.monthly_salary,
               b.batch_name
        FROM fees_records f
        JOIN users u ON f.user_id = u.id
        LEFT JOIN batches b ON f.batch_id = b.id
        WHERE f.record_type = 'staff_salary' AND u.status = 'active'
        ORDER BY f.id DESC
    ";
    $salLedgerRes = $conn->query($salaryQuery);

    $staffSalaryRecords = [];
    $seenSalaryUserIds = [];
    $salaryPayableTotal = 0;
    $salaryPaidTotal = 0;
    $salaryPaidCount = 0;
    $salaryPendingCount = 0;

    if ($salLedgerRes) {
        while ($row = $salLedgerRes->fetch_assoc()) {
            $uid = (int)$row["user_id"];
            $seenSalaryUserIds[$uid] = true;
            $amtInt = parseMoneyAmount($row["amount"]);
            if ($amtInt <= 0 && !empty($row["monthly_salary"])) {
                $amtInt = parseMoneyAmount($row["monthly_salary"]);
            }
            $statusNorm = ucfirst(strtolower(trim($row["status"] ?? "Calculated")));
            $isPaid = (strtolower($statusNorm) === "paid");

            $salaryPayableTotal += $amtInt;
            if ($isPaid) {
                $salaryPaidTotal += $amtInt;
                $salaryPaidCount++;
            } else {
                $salaryPendingCount++;
            }

            $batchLabel = !empty($assignedBatchesByInstructor[$uid])
                ? implode(", ", $assignedBatchesByInstructor[$uid])
                : (!empty($row["batch_name"]) ? $row["batch_name"] : $row["title"]);

            $staffSalaryRecords[] = [
                "id" => (int)$row["id"],
                "record_type" => "staff_salary",
                "user_id" => $uid,
                "user_name" => $row["user_name"],
                "user_role" => $row["user_role"],
                "staff_role" => $row["staff_role"],
                "batch_id" => $row["batch_id"] ? (int)$row["batch_id"] : null,
                "batch_name" => $batchLabel,
                "title" => $row["title"],
                "amount" => formatRupeeAmount($amtInt),
                "amount_numeric" => $amtInt,
                "due_date" => $row["due_date"] ?: date("M Y") . " Cycle",
                "status" => $statusNorm,
                "is_paid" => $isPaid,
                "created_at" => $row["created_at"]
            ];
        }
    }

    // Include any active instructors who have a monthly_salary assigned in users but no ledger row yet
    $instSalRes = $conn->query(
        "SELECT u.id, u.full_name, u.username, u.role, u.staff_role, u.monthly_salary, u.batch_id, b.batch_name
         FROM users u
         LEFT JOIN batches b ON u.batch_id = b.id
         WHERE u.role = 'instructor' AND u.status = 'active'
         ORDER BY u.id ASC"
    );
    if ($instSalRes) {
        while ($uRow = $instSalRes->fetch_assoc()) {
            $uid = (int)$uRow["id"];
            if (isset($seenSalaryUserIds[$uid])) {
                continue;
            }
            $amtInt = parseMoneyAmount($uRow["monthly_salary"]);
            if ($amtInt <= 0) {
                continue;
            }
            $salaryPayableTotal += $amtInt;
            $salaryPendingCount++;

            $batchLabel = !empty($assignedBatchesByInstructor[$uid])
                ? implode(", ", $assignedBatchesByInstructor[$uid])
                : (!empty($uRow["batch_name"]) ? $uRow["batch_name"] : "Assigned Instructor");

            $staffSalaryRecords[] = [
                // Negative synthetic ledger key avoids collision while keeping user_id intact for creating ledger row on payout
                "id" => -$uid,
                "record_type" => "staff_salary",
                "user_id" => $uid,
                "user_name" => $uRow["full_name"],
                "user_role" => $uRow["role"],
                "staff_role" => $uRow["staff_role"],
                "batch_id" => $uRow["batch_id"] ? (int)$uRow["batch_id"] : null,
                "batch_name" => $batchLabel,
                "title" => "Monthly Instructor Salary",
                "amount" => formatRupeeAmount($amtInt),
                "amount_numeric" => $amtInt,
                "due_date" => date("M Y") . " Cycle",
                "status" => "Calculated",
                "is_paid" => false,
                "created_at" => null
            ];
        }
    }

    $outstandingSalaryTotal = max(0, $salaryPayableTotal - $salaryPaidTotal);

    return [
        "counts" => [
            "enrolled_students_count" => $enrolledStudentsCount,
            "batch_enrollments_count" => $batchEnrollmentsCount,
            "active_instructors_count" => $activeInstructorsCount,
            "active_admins_count" => $activeAdminsCount,
            "active_staff_count" => $activeStaffCount,
            "active_batches_count" => $activeBatchesCount
        ],
        "student_fees" => $studentFeeRecords,
        "staff_salaries" => $staffSalaryRecords,
        "fee_summary" => [
            "total_billed" => $totalBilled,
            "total_billed_display" => formatRupeeAmount($totalBilled),
            "total_collected" => $collectedTotal,
            "total_collected_display" => formatRupeeAmount($collectedTotal),
            "pending_amount" => $pendingTotal,
            "pending_amount_display" => formatRupeeAmount($pendingTotal),
            "overdue_amount" => $overdueTotal,
            "overdue_amount_display" => formatRupeeAmount($overdueTotal),
            "outstanding_amount" => $outstandingFeesTotal,
            "outstanding_amount_display" => formatRupeeAmount($outstandingFeesTotal),
            "total_invoices" => $invoiceCount,
            "paid_count" => $paidCount,
            "pending_count" => $pendingCount,
            "overdue_count" => $overdueCount,
            "collection_pct" => $collectionPct,
            "collection_progress" => $collectionProgress,
            "batch_summaries" => $batchSummaries
        ],
        "salary_summary" => [
            "total_payable" => $salaryPayableTotal,
            "total_payable_display" => formatRupeeAmount($salaryPayableTotal),
            "total_paid" => $salaryPaidTotal,
            "total_paid_display" => formatRupeeAmount($salaryPaidTotal),
            "outstanding_salary" => $outstandingSalaryTotal,
            "outstanding_salary_display" => formatRupeeAmount($outstandingSalaryTotal),
            "staff_count" => count($staffSalaryRecords),
            "paid_count" => $salaryPaidCount,
            "pending_count" => $salaryPendingCount
        ]
    ];
}

/**
 * Return JSON response and terminate script
 */
function respond($success, $message, $statusCode = 200, $extra = []) {
    global $conn;

    http_response_code($statusCode);

    $response = array_merge([
        "success" => (bool)$success,
        "message" => (string)$message
    ], $extra);

    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if (isset($conn) && $conn instanceof mysqli && $conn->ping()) {
        $conn->close();
    }

    exit;
}

/**
 * Get input data whether sent via application/json, form-data, or url-encoded
 */
function getRequestData() {
    $data = $_POST;

    // Check raw input for JSON body
    $raw = file_get_contents("php://input");
    if (!empty($raw)) {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $data = array_merge($data, $json);
        }
    }

    // Merge GET query params if POST data is empty (useful for flexible endpoints)
    if (empty($data) && !empty($_GET)) {
        $data = $_GET;
    }

    return $data;
}

/**
 * Get Base URL of the backend server
 */
function getBaseUrl() {
    $protocol = "http://";
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || 
        (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')) {
        $protocol = "https://";
    }
    $host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return $protocol . $host . "/nrityahub_backend/";
}

/**
 * Format a media/file path into a complete accessible URL
 */
function formatMediaUrl($path) {
    if (empty($path)) {
        return null;
    }
    if (preg_match('/^https?:\/\//i', $path)) {
        return $path;
    }
    return getBaseUrl() . ltrim($path, '/');
}

/**
 * Generate a clean unique username from a full name
 */
function generateUsername($conn, $fullName) {
    $base = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $fullName));
    if (empty($base)) {
        $base = "user";
    }

    for ($i = 0; $i < 10; $i++) {
        $candidate = $base . random_int(100, 9999);
        $stmt = $conn->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $stmt->bind_param("s", $candidate);
        $stmt->execute();
        $isTaken = $stmt->get_result()->num_rows > 0;
        $stmt->close();

        if (!$isTaken) {
            return $candidate;
        }
    }

    return $base . time();
}

/**
 * Asynchronously triggers local AI movement analysis microservice (with detached CLI worker fallback)
 */
function triggerAiMovementAnalysis($submissionId, $referenceId, $studentVideoRelPath, $refVideoRelPath, $category = "Tatta Adavu") {
    global $conn;

    $backendDir = realpath(__DIR__ . '/..');
    $studentAbs = $backendDir . '/' . ltrim($studentVideoRelPath, '/');
    $refAbs = $backendDir . '/' . ltrim($refVideoRelPath, '/');

    $payload = json_encode([
        "submission_id" => (int)$submissionId,
        "reference_id" => (int)$referenceId,
        "student_video_path" => str_replace('\\', '/', $studentAbs),
        "reference_video_path" => str_replace('\\', '/', $refAbs),
        "category" => $category
    ]);

    $ch = curl_init("http://127.0.0.1:8000/analyze");
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Content-Length: ' . strlen($payload)
    ]);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 1000);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, 2500);

    $res = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!empty($res) && $httpCode >= 200 && $httpCode < 300) {
        return true;
    }

    // Fallback when FastAPI server on :8000 is offline: run detached background Python worker directly
    $venvPython = $backendDir . '/ai_service/.venv/Scripts/python.exe';
    $runnerScript = $backendDir . '/ai_service/run_queued.py';
    if (file_exists($venvPython) && file_exists($runnerScript)) {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $cmd = 'start /B "" "' . str_replace('/', '\\', $venvPython) . '" "' . str_replace('/', '\\', $runnerScript) . '" ' . (int)$submissionId . ' > NUL 2>&1';
            $handle = @popen($cmd, 'r');
            if ($handle !== false) {
                @pclose($handle);
                return true;
            }
        } else {
            $cmd = escapeshellarg($venvPython) . ' ' . escapeshellarg($runnerScript) . ' ' . (int)$submissionId . ' > /dev/null 2>&1 &';
            @exec($cmd);
            return true;
        }
    }

    if (isset($conn) && $conn instanceof mysqli && $conn->ping()) {
        $errMsg = "AI analysis service is offline and local worker runtime could not be launched.";
        $failStmt = $conn->prepare("UPDATE ai_movement_analyses SET status = 'FAILED', error_message = ? WHERE submission_id = ? AND status = 'QUEUED'");
        if ($failStmt) {
            $subIdInt = (int)$submissionId;
            $failStmt->bind_param("si", $errMsg, $subIdInt);
            $failStmt->execute();
            $failStmt->close();
        }
    }

    return false;
}
?>
