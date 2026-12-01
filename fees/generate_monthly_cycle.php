<?php
// fees/generate_monthly_cycle.php - Admin idempotent monthly fee & salary stub generator

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(false, "Only POST requests are allowed.", 405);
}

$adminUser = requireRole('admin');
$data = getRequestData();

$targetPeriod = !empty($data["billing_period"]) ? trim($data["billing_period"]) : getCurrentBillingPeriod();
if (!preg_match('/^\d{4}-\d{2}$/', $targetPeriod)) {
    respond(false, "Invalid billing_period format. Expected YYYY-MM.", 400);
}

$includeSalary = isset($data["include_salary"]) ? (bool)$data["include_salary"] : true;
$result = generateMonthlyFinancialCycle($conn, $targetPeriod, $includeSalary);
$summary = getAcademyFinancialSummary($conn, $targetPeriod);

respond(true, "{$result['period_label']} financial cycle synchronized successfully.", 200, [
    "generation" => $result,
    "fee_summary" => $summary["fee_summary"],
    "salary_summary" => $summary["salary_summary"]
]);
?>
