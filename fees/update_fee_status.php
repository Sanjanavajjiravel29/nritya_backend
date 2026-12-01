<?php
// fees/update_fee_status.php - Update payment/payout status of fee record

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

// Strictly restricted to authenticated Admin accounts only
$adminUser = requireRole('admin');

$data = getRequestData();

$feeId = !empty($data["id"]) ? (int)$data["id"] : (!empty($data["fee_id"]) ? (int)$data["fee_id"] : null);
$status = ucwords(strtolower(trim($data["status"] ?? "Paid")));

if (!$feeId || $feeId < 1) {
    respond(false, "A valid fee ID is required.", 400);
}

$validStatuses = ["Paid", "Pending", "Overdue", "Calculated", "Partially Paid"];
if (!in_array($status, $validStatuses, true)) {
    respond(false, "Invalid status. Allowed values: Paid, Pending, Overdue, Calculated, Partially Paid.", 400);
}

// Fetch existing record to compute accurate net / paid amounts
$chkStmt = $conn->prepare("SELECT id, record_type, amount, base_amount, allowance_amount, discount_or_deduction FROM fees_records WHERE id = ? LIMIT 1");
$chkStmt->bind_param("i", $feeId);
$chkStmt->execute();
$found = $chkStmt->get_result()->fetch_assoc();
$chkStmt->close();

if (!$found) {
    respond(false, "Fee record not found.", 404);
}

$baseAmt = ($found["base_amount"] !== null && (int)$found["base_amount"] > 0)
    ? (int)$found["base_amount"]
    : parseMoneyAmount($found["amount"]);
$allowanceAmt = isset($data["allowance_amount"]) ? max(0, (int)$data["allowance_amount"]) : (int)($found["allowance_amount"] ?? 0);
$deductionAmt = isset($data["discount_or_deduction"])
    ? max(0, (int)$data["discount_or_deduction"])
    : (int)($found["discount_or_deduction"] ?? 0);
$netAmt = ($found["record_type"] === "staff_salary")
    ? max(0, $baseAmt + $allowanceAmt - $deductionAmt)
    : max(0, $baseAmt - $deductionAmt);
$amtDisplay = formatRupeeAmount($netAmt);

if ($status === "Paid") {
    $paidAmt = $netAmt;
    $paymentDate = !empty($data["payment_date"]) ? trim($data["payment_date"]) : date("d M Y");
} elseif ($status === "Partially Paid") {
    $paidAmt = min($netAmt, max(0, (int)($data["paid_amount"] ?? 0)));
    $paymentDate = !empty($data["payment_date"]) ? trim($data["payment_date"]) : date("d M Y");
} else {
    $paidAmt = 0;
    $paymentDate = null;
}

$stmt = $conn->prepare(
    "UPDATE fees_records
     SET status = ?, amount = ?, base_amount = ?, allowance_amount = ?, discount_or_deduction = ?, paid_amount = ?, payment_date = ?
     WHERE id = ?"
);
$stmt->bind_param("ssiiiisi", $status, $amtDisplay, $baseAmt, $allowanceAmt, $deductionAmt, $paidAmt, $paymentDate, $feeId);

if ($stmt->execute()) {
    $stmt->close();
    respond(true, "Fee status updated to {$status}.", 200, [
        "fee_id" => $feeId,
        "status" => $status,
        "paid_amount" => $paidAmt,
        "payment_date" => $paymentDate
    ]);
}

$err = $stmt->error;
$stmt->close();
respond(false, "Could not update fee status: " . $err, 500);
?>

