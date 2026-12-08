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

require_once __DIR__ . '/notification_helper.php';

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
 * Returns the active billing period key ('Y-m', e.g. '2026-12') in Asia/Kolkata.
 */
function getCurrentBillingPeriod() {
    return date('Y-m');
}

/**
 * Formats a 'Y-m' billing period string as 'December 2026', or 'All Periods'.
 */
function formatBillingPeriodLabel($period) {
    if ($period === 'all') {
        return 'All Periods';
    }
    if (preg_match('/^(\d{4})-(\d{2})$/', (string)$period, $m)) {
        $ts = mktime(0, 0, 0, (int)$m[2], 1, (int)$m[1]);
        if ($ts !== false) {
            return date('F Y', $ts);
        }
    }
    return date('F Y');
}

/**
 * Resolves a requested period filter ('YYYY-MM', 'current', or 'all').
 */
function resolveBillingPeriodFilter($rawPeriod = null) {
    $val = strtolower(trim((string)($rawPeriod ?? '')));
    if ($val === 'all') {
        return 'all';
    }
    if (preg_match('/^\d{4}-\d{2}$/', $val)) {
        return $val;
    }
    return getCurrentBillingPeriod();
}

/**
 * Infers a 'Y-m' billing period from freeform due_date / title strings when explicit period is omitted.
 */
function inferBillingPeriodFromInput($dueDate = null, $title = null) {
    foreach ([$dueDate, $title] as $candidate) {
        $text = trim((string)($candidate ?? ''));
        if ($text !== '' && preg_match('/\b(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+(\d{4})\b/i', $text, $m)) {
            $ts = strtotime("1 " . $m[1] . " " . $m[2]);
            if ($ts !== false) {
                return date('Y-m', $ts);
            }
        }
    }
    return getCurrentBillingPeriod();
}

/**
 * Returns default due date string (e.g. '10 Dec 2026' or '31 Dec 2026') for a YYYY-MM period.
 */
function getPeriodDueDate($period, $endOfMonth = false) {
    if (!preg_match('/^(\d{4})-(\d{2})$/', (string)$period, $m)) {
        $period = getCurrentBillingPeriod();
        preg_match('/^(\d{4})-(\d{2})$/', $period, $m);
    }
    $year = (int)$m[1];
    $month = (int)$m[2];
    $firstDayTs = mktime(0, 0, 0, $month, 1, $year);
    if ($endOfMonth) {
        return date('t M Y', $firstDayTs);
    }
    $dueTs = mktime(0, 0, 0, $month, 10, $year);
    return date('d M Y', $dueTs);
}

/**
 * Idempotently generates monthly tuition invoices for eligible active enrolled students
 * and pending salary stubs for active instructors for the specified YYYY-MM billing period.
 * Never duplicates existing records, never alters historical months, and never auto-marks Paid.
 */
function generateMonthlyFinancialCycle($conn, $targetPeriod = null, $includeSalary = true) {
    $period = ($targetPeriod && preg_match('/^\d{4}-\d{2}$/', $targetPeriod))
        ? $targetPeriod
        : getCurrentBillingPeriod();
    $periodLabel = formatBillingPeriodLabel($period);
    $studentDueDate = getPeriodDueDate($period, false);
    $salaryPeriodDate = getPeriodDueDate($period, true);
    $feeTitle = $periodLabel . " Monthly Tuition";
    $salaryTitle = $periodLabel . " Salary Stub";

    $createdFees = 0;
    $skippedFees = 0;
    $createdSalaries = 0;
    $skippedSalaries = 0;

    // 1. Collect eligible active student-batch enrollments (active students in active batches only)
    $enrollments = [];
    $bsSql = "
        SELECT bs.student_id, bs.batch_id, b.monthly_tuition
        FROM batch_students bs
        JOIN users u ON bs.student_id = u.id
        JOIN batches b ON bs.batch_id = b.id
        WHERE LOWER(bs.status) = 'active'
          AND u.role = 'student'
          AND LOWER(COALESCE(u.status, 'active')) = 'active'
          AND LOWER(COALESCE(b.status, 'Active')) IN ('active', 'full')
    ";
    $bsRes = $conn->query($bsSql);
    if ($bsRes) {
        while ($row = $bsRes->fetch_assoc()) {
            $key = $row["student_id"] . ":" . $row["batch_id"];
            $enrollments[$key] = [
                "student_id" => (int)$row["student_id"],
                "batch_id" => (int)$row["batch_id"],
                "monthly_tuition" => $row["monthly_tuition"]
            ];
        }
    }

    // Fallback: students having users.batch_id pointing to an active batch without a batch_students row
    $fbSql = "
        SELECT u.id AS student_id, u.batch_id, b.monthly_tuition
        FROM users u
        JOIN batches b ON u.batch_id = b.id
        WHERE u.role = 'student'
          AND LOWER(COALESCE(u.status, 'active')) = 'active'
          AND u.batch_id IS NOT NULL
          AND LOWER(COALESCE(b.status, 'Active')) IN ('active', 'full')
    ";
    $fbRes = $conn->query($fbSql);
    if ($fbRes) {
        while ($row = $fbRes->fetch_assoc()) {
            $key = $row["student_id"] . ":" . $row["batch_id"];
            if (!isset($enrollments[$key])) {
                $enrollments[$key] = [
                    "student_id" => (int)$row["student_id"],
                    "batch_id" => (int)$row["batch_id"],
                    "monthly_tuition" => $row["monthly_tuition"]
                ];
            }
        }
    }

    $chkFeeStmt = $conn->prepare(
        "SELECT id FROM fees_records
         WHERE record_type = 'student_fee' AND user_id = ? AND batch_id = ? AND billing_period = ?
         LIMIT 1"
    );
    $insFeeStmt = $conn->prepare(
        "INSERT INTO fees_records
            (record_type, user_id, batch_id, billing_period, period_label, title, amount, base_amount, allowance_amount, discount_or_deduction, paid_amount, due_date, status)
         VALUES ('student_fee', ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, 'Pending')"
    );

    foreach ($enrollments as $enr) {
        $sid = $enr["student_id"];
        $bid = $enr["batch_id"];
        $tuitionInt = parseMoneyAmount($enr["monthly_tuition"]);
        if ($tuitionInt <= 0) {
            continue;
        }
        $chkFeeStmt->bind_param("iis", $sid, $bid, $period);
        $chkFeeStmt->execute();
        $exists = $chkFeeStmt->get_result()->fetch_assoc();
        if ($exists) {
            $skippedFees++;
            continue;
        }
        $amtStr = formatRupeeAmount($tuitionInt);
        $insFeeStmt->bind_param("iissssis", $sid, $bid, $period, $periodLabel, $feeTitle, $amtStr, $tuitionInt, $studentDueDate);
        if ($insFeeStmt->execute()) {
            $newFeeId = $conn->insert_id;
            $createdFees++;
            createUserNotification(
                $conn,
                $sid,
                'student',
                'fee_due',
                'FEES',
                "New Tuition Invoice: {$feeTitle}",
                "{$amtStr} · Due {$studentDueDate}",
                'fee',
                $newFeeId,
                $bid,
                "fee_{$newFeeId}_Pending_u{$sid}"
            );
        }
    }
    $chkFeeStmt->close();
    $insFeeStmt->close();

    if ($createdFees > 0) {
        notifyAdmins(
            $conn,
            'fee_cycle_generated',
            'FEES',
            "{$periodLabel} Fee Cycle Generated",
            "Generated {$createdFees} student fee invoice(s) for {$periodLabel}.",
            'fee',
            null,
            null,
            "fee_cycle_{$period}_{$createdFees}"
        );
    }

    // 2. Active Instructor Salary Stubs for $period (Pending until payroll paid)
    if ($includeSalary) {
        $instRes = $conn->query(
            "SELECT u.id, u.monthly_salary, u.batch_id
             FROM users u
             WHERE u.role = 'instructor' AND LOWER(COALESCE(u.status, 'active')) = 'active'
             ORDER BY u.id ASC"
        );
        $chkSalStmt = $conn->prepare(
            "SELECT id FROM fees_records
             WHERE record_type = 'staff_salary' AND user_id = ? AND billing_period = ?
             LIMIT 1"
        );
        $insSalStmt = $conn->prepare(
            "INSERT INTO fees_records
                (record_type, user_id, batch_id, billing_period, period_label, title, amount, base_amount, allowance_amount, discount_or_deduction, paid_amount, due_date, status)
             VALUES ('staff_salary', ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, 'Pending')"
        );

        if ($instRes) {
            while ($inst = $instRes->fetch_assoc()) {
                $iid = (int)$inst["id"];
                $salInt = parseMoneyAmount($inst["monthly_salary"]);
                if ($salInt <= 0) {
                    continue;
                }
                $chkSalStmt->bind_param("is", $iid, $period);
                $chkSalStmt->execute();
                $exists = $chkSalStmt->get_result()->fetch_assoc();
                if ($exists) {
                    $skippedSalaries++;
                    continue;
                }
                $primaryBatchId = !empty($inst["batch_id"]) ? (int)$inst["batch_id"] : null;
                if (!$primaryBatchId) {
                    $bLookup = $conn->prepare("SELECT id FROM batches WHERE instructor_id = ? ORDER BY id ASC LIMIT 1");
                    $bLookup->bind_param("i", $iid);
                    $bLookup->execute();
                    $bRow = $bLookup->get_result()->fetch_assoc();
                    $bLookup->close();
                    if ($bRow) {
                        $primaryBatchId = (int)$bRow["id"];
                    }
                }
                $amtStr = formatRupeeAmount($salInt);
                $insSalStmt->bind_param("iissssis", $iid, $primaryBatchId, $period, $periodLabel, $salaryTitle, $amtStr, $salInt, $salaryPeriodDate);
                if ($insSalStmt->execute()) {
                    $createdSalaries++;
                }
            }
        }
        $chkSalStmt->close();
        $insSalStmt->close();
    }

    return [
        "billing_period" => $period,
        "period_label" => $periodLabel,
        "created_fees" => $createdFees,
        "skipped_fees" => $skippedFees,
        "created_salaries" => $createdSalaries,
        "skipped_salaries" => $skippedSalaries
    ];
}

/**
 * Compute consistent academy counts, student fee totals, batch summaries, and staff salary summaries.
 * Scoped by `$billingPeriod` (YYYY-MM, defaulting to Asia/Kolkata current month, or 'all').
 */
function getAcademyFinancialSummary($conn, $billingPeriod = null) {
    $resolvedPeriod = resolveBillingPeriodFilter($billingPeriod);
    $periodLabel = formatBillingPeriodLabel($resolvedPeriod);

    // Collect available periods from database + always include current Asia/Kolkata month
    $availablePeriodsMap = [];
    $curPeriod = getCurrentBillingPeriod();
    $availablePeriodsMap[$curPeriod] = formatBillingPeriodLabel($curPeriod);
    $pRes = $conn->query("SELECT DISTINCT billing_period FROM fees_records WHERE billing_period IS NOT NULL AND billing_period <> '' ORDER BY billing_period DESC");
    if ($pRes) {
        while ($pr = $pRes->fetch_assoc()) {
            $bp = trim($pr["billing_period"]);
            if ($bp !== '') {
                $availablePeriodsMap[$bp] = formatBillingPeriodLabel($bp);
            }
        }
    }
    $availablePeriods = [];
    krsort($availablePeriodsMap);
    foreach ($availablePeriodsMap as $code => $lbl) {
        $availablePeriods[] = ["period" => $code, "label" => $lbl];
    }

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

    // 2. Student Fee Metrics (ONLY valid student records joined to existing users, scoped by billing_period unless 'all')
    $feeSql = "
        SELECT f.id, f.user_id, f.batch_id, f.billing_period, f.period_label, f.title, f.amount,
               f.base_amount, f.allowance_amount, f.discount_or_deduction, f.paid_amount, f.due_date,
               f.payment_date, f.status, f.notes, f.created_at,
               u.full_name as user_name, u.username, u.email, u.role as user_role, u.staff_role,
               b.batch_name
        FROM fees_records f
        JOIN users u ON f.user_id = u.id
        LEFT JOIN batches b ON f.batch_id = b.id
        WHERE f.record_type = 'student_fee' AND u.role = 'student'
    ";
    if ($resolvedPeriod !== 'all') {
        $safePeriod = $conn->real_escape_string($resolvedPeriod);
        $feeSql .= " AND COALESCE(f.billing_period, '') = '{$safePeriod}'";
    }
    $feeSql .= " ORDER BY f.id DESC";
    $feeRes = $conn->query($feeSql);

    $studentFeeRecords = [];
    $collectedTotal = 0;
    $pendingTotal = 0;
    $overdueTotal = 0;
    $totalBilled = 0;
    $paidCount = 0;
    $pendingCount = 0;
    $overdueCount = 0;
    $partiallyPaidCount = 0;
    $paidStudentIds = [];
    $unpaidStudentIds = [];
    $batchSummaryMap = [];

    if ($feeRes) {
        while ($row = $feeRes->fetch_assoc()) {
            $rawAmtInt = parseMoneyAmount($row["amount"]);
            $baseAmt = ($row["base_amount"] !== null && (int)$row["base_amount"] > 0) ? (int)$row["base_amount"] : $rawAmtInt;
            $discountAmt = (int)($row["discount_or_deduction"] ?? 0);
            $netAmt = max(0, $baseAmt - $discountAmt);
            if ($netAmt <= 0) {
                $netAmt = $rawAmtInt;
            }
            $normalizedAmount = formatRupeeAmount($netAmt);
            $statusNorm = ucwords(strtolower(trim($row["status"] ?? "Pending")));
            $isPaid = (strtolower($statusNorm) === "paid");

            $paidAmt = (int)($row["paid_amount"] ?? 0);
            if ($isPaid && $paidAmt <= 0) {
                $paidAmt = $netAmt;
            } elseif (!$isPaid && strtolower($statusNorm) !== "partially paid") {
                $paidAmt = 0;
            }
            $paidAmt = min($netAmt, max(0, $paidAmt));
            $outstandingRow = max(0, $netAmt - $paidAmt);

            $totalBilled += $netAmt;
            $collectedTotal += $paidAmt;

            $uid = (int)$row["user_id"];
            if ($statusNorm === "Paid") {
                $paidCount++;
                $paidStudentIds[$uid] = true;
            } elseif ($statusNorm === "Partially Paid") {
                $partiallyPaidCount++;
                $pendingTotal += $outstandingRow;
                $unpaidStudentIds[$uid] = true;
            } elseif ($statusNorm === "Overdue") {
                $overdueTotal += $outstandingRow;
                $overdueCount++;
                $unpaidStudentIds[$uid] = true;
            } else {
                $pendingTotal += $outstandingRow;
                $pendingCount++;
                $unpaidStudentIds[$uid] = true;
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
            $batchSummaryMap[$bKey]["total_billed"] += $netAmt;
            $batchSummaryMap[$bKey]["total_collected"] += $paidAmt;
            $batchSummaryMap[$bKey]["outstanding_amount"] += $outstandingRow;
            $batchSummaryMap[$bKey]["invoice_count"]++;
            if ($isPaid) {
                $batchSummaryMap[$bKey]["paid_count"]++;
            } else {
                $batchSummaryMap[$bKey]["unpaid_count"]++;
            }

            $rowPeriod = $row["billing_period"] ?: inferBillingPeriodFromInput($row["due_date"], $row["title"]);
            $rowPeriodLabel = $row["period_label"] ?: formatBillingPeriodLabel($rowPeriod);

            $studentFeeRecords[] = [
                "id" => (int)$row["id"],
                "record_type" => "student_fee",
                "user_id" => $uid,
                "user_name" => $row["user_name"],
                "user_role" => $row["user_role"],
                "staff_role" => $row["staff_role"],
                "batch_id" => $row["batch_id"] ? (int)$row["batch_id"] : null,
                "batch_name" => $row["batch_name"],
                "billing_period" => $rowPeriod,
                "period_label" => $rowPeriodLabel,
                "title" => $row["title"],
                "amount" => $normalizedAmount,
                "amount_numeric" => $netAmt,
                "base_amount" => $baseAmt,
                "discount_amount" => $discountAmt,
                "paid_amount" => $paidAmt,
                "outstanding_amount" => $outstandingRow,
                "due_date" => $row["due_date"] ?: "Due upon receipt",
                "payment_date" => $row["payment_date"],
                "status" => $statusNorm,
                "is_paid" => $isPaid,
                "created_at" => $row["created_at"]
            ];
        }
    }

    // Remove students from paidStudentIds if they have another unpaid batch invoice in the same period
    foreach ($unpaidStudentIds as $unpaidUid => $_) {
        unset($paidStudentIds[$unpaidUid]);
    }
    $paidStudentsCount = count($paidStudentIds);
    $unpaidStudentsCount = count($unpaidStudentIds);

    $invoiceCount = count($studentFeeRecords);
    $outstandingFeesTotal = max(0, $totalBilled - $collectedTotal);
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

    // 3. Staff Salary Records & Summary (scoped by billing_period unless 'all'; no invented synthetic rows when a specific period is not yet generated)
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
        SELECT f.id, f.user_id, f.batch_id, f.billing_period, f.period_label, f.title, f.amount,
               f.base_amount, f.allowance_amount, f.discount_or_deduction, f.paid_amount, f.due_date,
               f.payment_date, f.status, f.notes, f.created_at,
               u.full_name as user_name, u.username, u.email, u.role as user_role, u.staff_role, u.monthly_salary,
               b.batch_name
        FROM fees_records f
        JOIN users u ON f.user_id = u.id
        LEFT JOIN batches b ON f.batch_id = b.id
        WHERE f.record_type = 'staff_salary' AND LOWER(COALESCE(u.status, 'active')) = 'active'
    ";
    if ($resolvedPeriod !== 'all') {
        $safePeriod = $conn->real_escape_string($resolvedPeriod);
        $salaryQuery .= " AND COALESCE(f.billing_period, '') = '{$safePeriod}'";
    }
    $salaryQuery .= " ORDER BY f.id DESC";
    $salLedgerRes = $conn->query($salaryQuery);

    $staffSalaryRecords = [];
    $salaryPayableTotal = 0;
    $salaryPaidTotal = 0;
    $salaryPaidCount = 0;
    $salaryPendingCount = 0;

    if ($salLedgerRes) {
        while ($row = $salLedgerRes->fetch_assoc()) {
            $uid = (int)$row["user_id"];
            $rawAmt = parseMoneyAmount($row["amount"]);
            $baseAmt = ($row["base_amount"] !== null && (int)$row["base_amount"] > 0) ? (int)$row["base_amount"] : $rawAmt;
            if ($baseAmt <= 0 && !empty($row["monthly_salary"])) {
                $baseAmt = parseMoneyAmount($row["monthly_salary"]);
            }
            $allowanceAmt = (int)($row["allowance_amount"] ?? 0);
            $deductionAmt = (int)($row["discount_or_deduction"] ?? 0);
            $netSalary = max(0, $baseAmt + $allowanceAmt - $deductionAmt);
            if ($netSalary <= 0) {
                $netSalary = $rawAmt;
            }
            $statusNorm = ucwords(strtolower(trim($row["status"] ?? "Pending")));
            $isPaid = (strtolower($statusNorm) === "paid");

            $paidAmt = (int)($row["paid_amount"] ?? 0);
            if ($isPaid && $paidAmt <= 0) {
                $paidAmt = $netSalary;
            }

            $salaryPayableTotal += $netSalary;
            if ($isPaid) {
                $salaryPaidTotal += $paidAmt;
                $salaryPaidCount++;
            } else {
                $salaryPendingCount++;
            }

            $batchLabel = !empty($assignedBatchesByInstructor[$uid])
                ? implode(", ", $assignedBatchesByInstructor[$uid])
                : (!empty($row["batch_name"]) ? $row["batch_name"] : "Assigned Instructor");

            $rowPeriod = $row["billing_period"] ?: inferBillingPeriodFromInput($row["due_date"], $row["title"]);
            $rowPeriodLabel = $row["period_label"] ?: formatBillingPeriodLabel($rowPeriod);

            $staffSalaryRecords[] = [
                "id" => (int)$row["id"],
                "record_type" => "staff_salary",
                "user_id" => $uid,
                "user_name" => $row["user_name"],
                "user_role" => $row["user_role"],
                "staff_role" => $row["staff_role"],
                "batch_id" => $row["batch_id"] ? (int)$row["batch_id"] : null,
                "batch_name" => $batchLabel,
                "billing_period" => $rowPeriod,
                "period_label" => $rowPeriodLabel,
                "title" => $row["title"],
                "amount" => formatRupeeAmount($netSalary),
                "amount_numeric" => $netSalary,
                "base_amount" => $baseAmt,
                "allowance_amount" => $allowanceAmt,
                "deduction_amount" => $deductionAmt,
                "net_salary" => $netSalary,
                "basic_salary_display" => formatRupeeAmount($baseAmt),
                "allowance_display" => formatRupeeAmount($allowanceAmt),
                "deduction_display" => formatRupeeAmount($deductionAmt),
                "net_salary_display" => formatRupeeAmount($netSalary),
                "due_date" => $row["due_date"] ?: $rowPeriodLabel,
                "payment_date" => $row["payment_date"],
                "status" => $statusNorm,
                "is_paid" => $isPaid,
                "created_at" => $row["created_at"]
            ];
        }
    }

    $outstandingSalaryTotal = max(0, $salaryPayableTotal - $salaryPaidTotal);
    $payrollGenerated = count($staffSalaryRecords) > 0;

    return [
        "billing_period" => $resolvedPeriod,
        "period_label" => $periodLabel,
        "available_periods" => $availablePeriods,
        "payroll_generated" => $payrollGenerated,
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
            "billing_period" => $resolvedPeriod,
            "period_label" => $periodLabel,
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
            "partially_paid_count" => $partiallyPaidCount,
            "paid_students_count" => $paidStudentsCount,
            "unpaid_students_count" => $unpaidStudentsCount,
            "collection_pct" => $collectionPct,
            "collection_progress" => $collectionProgress,
            "batch_summaries" => $batchSummaries
        ],
        "salary_summary" => [
            "billing_period" => $resolvedPeriod,
            "period_label" => $periodLabel,
            "payroll_generated" => $payrollGenerated,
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
