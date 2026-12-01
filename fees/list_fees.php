<?php
// fees/list_fees.php - Admin / Student list fees & staff salary payouts

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    respond(false, "Only GET requests are allowed.", 405);
}

$authUser = authenticate();

$recordType = isset($_GET["type"]) ? trim($_GET["type"]) : (isset($_GET["record_type"]) ? trim($_GET["record_type"]) : null);
$userId = isset($_GET["user_id"]) ? (int)$_GET["user_id"] : null;
$status = isset($_GET["status"]) ? trim($_GET["status"]) : null;
$period = isset($_GET["period"]) ? trim($_GET["period"]) : null;

// Enforce ownership and role security
if ($authUser["role"] === "student") {
    if ($userId && $userId !== (int)$authUser["id"]) {
        respond(false, "Access denied. Students can only view their own fee records.", 403);
    }
    if ($recordType === "staff_salary") {
        respond(false, "Access denied. Students cannot view staff salary information.", 403);
    }
    $userId = (int)$authUser["id"];
    $recordType = "student_fee";
} elseif ($authUser["role"] === "instructor") {
    respond(false, "Access denied. Instructors are not authorized to access fee or salary records.", 403);
} elseif ($authUser["role"] !== "admin") {
    respond(false, "Access denied. Unauthorized role.", 403);
}

// When no user/status filters are set (standard Admin view), return period-scoped academy summary + normalized lists
if ($authUser["role"] === "admin" && !$userId && !$status) {
    $summary = getAcademyFinancialSummary($conn, $period);
    $studentFeeRecords = ($recordType === "staff_salary") ? [] : $summary["student_fees"];
    $staffSalaryRecords = ($recordType === "student_fee") ? [] : $summary["staff_salaries"];
    $allRecords = array_merge($studentFeeRecords, $staffSalaryRecords);

    respond(true, "Fee records retrieved successfully.", 200, [
        "billing_period" => $summary["billing_period"],
        "period_label" => $summary["period_label"],
        "available_periods" => $summary["available_periods"],
        "payroll_generated" => $summary["payroll_generated"],
        "total_records" => count($allRecords),
        "student_fees" => $studentFeeRecords,
        "staff_salaries" => $staffSalaryRecords,
        "records" => $allRecords,
        "fee_summary" => $summary["fee_summary"],
        "salary_summary" => $summary["salary_summary"]
    ]);
}

// Filtered query path (student self-view or admin filtered query)
$query = "
    SELECT f.*, 
           u.full_name as user_name, u.username, u.email, u.role as user_role, u.staff_role,
           b.batch_name, b.dance_style, b.level
    FROM fees_records f
    JOIN users u ON f.user_id = u.id
    LEFT JOIN batches b ON f.batch_id = b.id
    WHERE 1=1
";

$params = [];
$types = "";

if ($recordType) {
    $query .= " AND f.record_type = ?";
    $params[] = $recordType;
    $types .= "s";
}

if ($userId) {
    $query .= " AND f.user_id = ?";
    $params[] = $userId;
    $types .= "i";
}

if ($status) {
    $query .= " AND f.status = ?";
    $params[] = ucwords(strtolower($status));
    $types .= "s";
}

if ($period && strtolower($period) !== "all") {
    $resolvedP = resolveBillingPeriodFilter($period);
    $query .= " AND COALESCE(f.billing_period, '') = ?";
    $params[] = $resolvedP;
    $types .= "s";
}

$query .= " ORDER BY COALESCE(f.billing_period, '') DESC, f.id DESC";

$stmt = $conn->prepare($query);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$studentFeeRecords = [];
$staffSalaryRecords = [];
$allRecords = [];
$currentPeriod = getCurrentBillingPeriod();
$currentPeriodLabel = formatBillingPeriodLabel($currentPeriod);

while ($row = $result->fetch_assoc()) {
    $rawAmt = parseMoneyAmount($row["amount"]);
    $baseAmt = ($row["base_amount"] !== null && (int)$row["base_amount"] > 0) ? (int)$row["base_amount"] : $rawAmt;
    $allowanceAmt = (int)($row["allowance_amount"] ?? 0);
    $deductionAmt = (int)($row["discount_or_deduction"] ?? 0);
    $netAmt = ($row["record_type"] === "staff_salary")
        ? max(0, $baseAmt + $allowanceAmt - $deductionAmt)
        : max(0, $baseAmt - $deductionAmt);
    if ($netAmt <= 0) {
        $netAmt = $rawAmt;
    }

    $statusNorm = ucwords(strtolower(trim($row["status"] ?? "Pending")));
    $isPaid = (strtolower($statusNorm) === "paid");
    $paidAmt = (int)($row["paid_amount"] ?? 0);
    if ($isPaid && $paidAmt <= 0) {
        $paidAmt = $netAmt;
    } elseif (!$isPaid && strtolower($statusNorm) !== "partially paid") {
        $paidAmt = 0;
    }
    $paidAmt = min($netAmt, max(0, $paidAmt));
    $outstandingAmt = max(0, $netAmt - $paidAmt);

    $rowPeriod = $row["billing_period"] ?: inferBillingPeriodFromInput($row["due_date"], $row["title"]);
    $rowPeriodLabel = $row["period_label"] ?: formatBillingPeriodLabel($rowPeriod);

    $item = [
        "id" => (int)$row["id"],
        "record_type" => $row["record_type"],
        "user_id" => (int)$row["user_id"],
        "user_name" => $row["user_name"],
        "user_role" => $row["user_role"],
        "staff_role" => $row["staff_role"],
        "batch_id" => $row["batch_id"] ? (int)$row["batch_id"] : null,
        "batch_name" => $row["batch_name"],
        "billing_period" => $rowPeriod,
        "period_label" => $rowPeriodLabel,
        "title" => $row["title"],
        "amount" => ($netAmt > 0) ? formatRupeeAmount($netAmt) : normalizeCurrencyString($row["amount"]),
        "amount_numeric" => $netAmt,
        "base_amount" => $baseAmt,
        "allowance_amount" => $allowanceAmt,
        "deduction_amount" => $deductionAmt,
        "discount_amount" => $deductionAmt,
        "net_salary" => $netAmt,
        "basic_salary_display" => formatRupeeAmount($baseAmt),
        "allowance_display" => formatRupeeAmount($allowanceAmt),
        "deduction_display" => formatRupeeAmount($deductionAmt),
        "net_salary_display" => formatRupeeAmount($netAmt),
        "paid_amount" => $paidAmt,
        "outstanding_amount" => $outstandingAmt,
        "due_date" => $row["due_date"] ?? "Due upon receipt",
        "payment_date" => $row["payment_date"],
        "status" => $statusNorm,
        "is_paid" => $isPaid,
        "created_at" => $row["created_at"]
    ];

    if ($row["record_type"] === "student_fee") {
        $studentFeeRecords[] = $item;
    } else {
        $staffSalaryRecords[] = $item;
    }
    $allRecords[] = $item;
}
$stmt->close();

respond(true, "Fee records retrieved successfully.", 200, [
    "billing_period" => $currentPeriod,
    "period_label" => $currentPeriodLabel,
    "total_records" => count($allRecords),
    "student_fees" => $studentFeeRecords,
    "staff_salaries" => $staffSalaryRecords,
    "records" => $allRecords
]);
?>
