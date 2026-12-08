<?php
// fees/create_fee.php - Admin records student fee structure or staff salary payout

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

// Strictly restricted to authenticated Admin accounts only
$adminUser = requireRole('admin');

$data = getRequestData();

$recordType = trim($data["record_type"] ?? "student_fee");
if (!in_array($recordType, ["student_fee", "staff_salary"], true)) {
    respond(false, "Invalid record type. Allowed values: student_fee, staff_salary.", 400);
}

$userId = !empty($data["user_id"]) ? (int)$data["user_id"] : (!empty($data["student_id"]) ? (int)$data["student_id"] : (!empty($data["staff_id"]) ? (int)$data["staff_id"] : null));
$userIdentifier = trim($data["user_identifier"] ?? (!empty($data["student_identifier"]) ? $data["student_identifier"] : ""));
$userName = trim($data["user_name"] ?? (!empty($data["student_name"]) ? $data["student_name"] : ""));
$batchId = !empty($data["batch_id"]) ? (int)$data["batch_id"] : null;
$billingPeriod = !empty($data["billing_period"]) && preg_match('/^\d{4}-\d{2}$/', trim($data["billing_period"]))
    ? trim($data["billing_period"])
    : inferBillingPeriodFromInput($data["due_date"] ?? null, $data["title"] ?? null);
$periodLabel = !empty($data["period_label"]) ? trim($data["period_label"]) : formatBillingPeriodLabel($billingPeriod);
$defaultTitle = ($recordType === "staff_salary") ? ($periodLabel . " Salary Stub") : ($periodLabel . " Tuition Fee");
$title = trim($data["title"] ?? $defaultTitle);
$amount = trim($data["amount"] ?? "₹2,400");
$dueDate = trim($data["due_date"] ?? getPeriodDueDate($billingPeriod, $recordType === "staff_salary"));
$status = ucwords(strtolower(trim($data["status"] ?? "Pending")));

$validStatuses = ["Paid", "Pending", "Overdue", "Calculated", "Partially Paid"];
if (!in_array($status, $validStatuses, true)) {
    respond(false, "Invalid status. Allowed values: Paid, Pending, Overdue, Calculated, Partially Paid.", 400);
}

$baseAmount = parseMoneyAmount($amount);
if (empty($amount) || $baseAmount <= 0) {
    respond(false, "A valid positive fee amount is required.", 400);
}
$allowanceAmount = max(0, (int)($data["allowance_amount"] ?? 0));
$deductionAmount = max(0, (int)($data["discount_or_deduction"] ?? ($data["deduction_amount"] ?? ($data["discount_amount"] ?? 0))));
$netAmount = ($recordType === "staff_salary")
    ? max(0, $baseAmount + $allowanceAmount - $deductionAmount)
    : max(0, $baseAmount - $deductionAmount);
$amount = formatRupeeAmount($netAmount);
$paidAmount = ($status === "Paid")
    ? $netAmount
    : (($status === "Partially Paid") ? min($netAmount, max(0, (int)($data["paid_amount"] ?? 0))) : 0);
$paymentDate = ($status === "Paid" || $status === "Partially Paid")
    ? (!empty($data["payment_date"]) ? trim($data["payment_date"]) : date("d M Y"))
    : null;

// If userId is missing, try looking up via identifier or name
if (!$userId && $userIdentifier !== "") {
    $uStmt = $conn->prepare("SELECT id FROM users WHERE email = ? OR username = ? LIMIT 1");
    $uStmt->bind_param("ss", $userIdentifier, $userIdentifier);
    $uStmt->execute();
    $found = $uStmt->get_result()->fetch_assoc();
    $uStmt->close();
    if ($found) {
        $userId = (int)$found["id"];
    }
}

if (!$userId && $userName !== "") {
    $uStmt = $conn->prepare("SELECT id FROM users WHERE full_name LIKE ? LIMIT 1");
    $like = "%" . $userName . "%";
    $uStmt->bind_param("s", $like);
    $uStmt->execute();
    $found = $uStmt->get_result()->fetch_assoc();
    $uStmt->close();
    if ($found) {
        $userId = (int)$found["id"];
    }
}

if (!$userId) {
    respond(false, "A valid user ID or username/email is required.", 400);
}

// Fetch user name and batch if not set
$uStmt = $conn->prepare("SELECT full_name, batch_id FROM users WHERE id = ? LIMIT 1");
$uStmt->bind_param("i", $userId);
$uStmt->execute();
$uRow = $uStmt->get_result()->fetch_assoc();
$uStmt->close();

if (!$uRow) {
    respond(false, "Target user not found.", 404);
}

if (!$batchId && !empty($uRow["batch_id"])) {
    $batchId = (int)$uRow["batch_id"];
}

$stmt = $conn->prepare(
    "INSERT INTO fees_records
        (record_type, user_id, batch_id, billing_period, period_label, title, amount, base_amount, allowance_amount, discount_or_deduction, paid_amount, due_date, payment_date, status)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);

if (!$stmt) {
    respond(false, "Database error: " . $conn->error, 500);
}

$stmt->bind_param(
    "siissssiiiisss",
    $recordType,
    $userId,
    $batchId,
    $billingPeriod,
    $periodLabel,
    $title,
    $amount,
    $baseAmount,
    $allowanceAmount,
    $deductionAmount,
    $paidAmount,
    $dueDate,
    $paymentDate,
    $status
);

if ($stmt->execute()) {
    $feeId = $conn->insert_id;
    $stmt->close();

    if ($recordType === "student_fee") {
        if ($status === "Paid" || $status === "Partially Paid") {
            createUserNotification(
                $conn,
                $userId,
                'student',
                'payment_confirmation',
                'FEES',
                "Payment Recorded: {$title}",
                "Payment of {$amount} ({$status}) has been recorded for your account.",
                'fee',
                $feeId,
                $batchId,
                "fee_{$feeId}_{$status}_u{$userId}"
            );
            notifyAdmins(
                $conn,
                'fee_payment_confirmed',
                'FEES',
                "Fee Payment Recorded: {$uRow['full_name']}",
                "{$title} · {$amount} ({$status}).",
                'fee',
                $feeId,
                $batchId,
                "adm_fee_{$feeId}_{$status}"
            );
        } else {
            $isOverdue = ($status === "Overdue");
            createUserNotification(
                $conn,
                $userId,
                'student',
                $isOverdue ? 'fee_overdue' : 'fee_due',
                'FEES',
                $isOverdue ? "Overdue Fee Alert: {$title}" : "New Fee Invoice: {$title}",
                "{$amount} · Due {$dueDate}",
                'fee',
                $feeId,
                $batchId,
                "fee_{$feeId}_{$status}_u{$userId}"
            );
            notifyAdmins(
                $conn,
                $isOverdue ? 'fee_overdue_alert' : 'fee_alert',
                'FEES',
                $isOverdue ? "Overdue Fee: {$uRow['full_name']}" : "Pending Fee Invoice: {$uRow['full_name']}",
                "{$title} ({$amount}) · Due {$dueDate}",
                'fee',
                $feeId,
                $batchId,
                "adm_fee_{$feeId}_{$status}"
            );
        }
    }

    respond(true, "Fee record created successfully.", 201, [
        "fee_record" => [
            "id" => $feeId,
            "record_type" => $recordType,
            "user_id" => $userId,
            "user_name" => $uRow["full_name"],
            "batch_id" => $batchId,
            "billing_period" => $billingPeriod,
            "period_label" => $periodLabel,
            "title" => $title,
            "amount" => $amount,
            "amount_numeric" => $netAmount,
            "base_amount" => $baseAmount,
            "allowance_amount" => $allowanceAmount,
            "deduction_amount" => $deductionAmount,
            "paid_amount" => $paidAmount,
            "due_date" => $dueDate,
            "payment_date" => $paymentDate,
            "status" => $status,
            "is_paid" => ($status === "Paid")
        ]
    ]);
}

$err = $stmt->error;
$stmt->close();
respond(false, "Could not create fee record: " . $err, 500);
?>

