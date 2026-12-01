<?php
// admin/dashboard_stats.php - Aggregated metrics and stats for Admin Dashboard

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    respond(false, "Only GET requests are allowed.", 405);
}

// Strictly restricted to authenticated Admin accounts only
$adminUser = requireRole('admin');

$periodFilter = isset($_GET["period"]) ? trim($_GET["period"]) : null;
$summary = getAcademyFinancialSummary($conn, $periodFilter);
$counts = $summary["counts"];
$feeSummary = $summary["fee_summary"];
$salarySummary = $summary["salary_summary"];

// Latest Published Announcement
$annRes = $conn->query(
    "SELECT title, body, event_date, venue
     FROM announcements
     WHERE COALESCE(status, 'Published') = 'Published'
     ORDER BY id DESC LIMIT 1"
);
$ann = $annRes ? $annRes->fetch_assoc() : null;
if ($ann) {
    $datePart = !empty($ann["event_date"]) ? " on " . $ann["event_date"] : "";
    $venuePart = !empty($ann["venue"]) ? " · " . $ann["venue"] : "";
    $recitalNotice = "Latest Program: " . $ann["title"] . $datePart . $venuePart;
} else {
    $recitalNotice = "No published academy programs at the moment.";
}

respond(true, "Admin dashboard statistics retrieved successfully.", 200, [
    "overview_badge" => "",
    "billing_period" => $summary["billing_period"],
    "period_label" => $summary["period_label"],
    "payroll_generated" => $summary["payroll_generated"],
    "enrolled_students_count" => (string)$counts["enrolled_students_count"],
    "batch_enrollments_count" => (string)$counts["batch_enrollments_count"],
    "active_instructors_count" => (string)$counts["active_instructors_count"],
    "active_staff_count" => (string)$counts["active_staff_count"],
    "active_batches_count" => (string)$counts["active_batches_count"],
    "calculated_salary_total" => $salarySummary["total_payable_display"],
    "salary_paid_total" => $salarySummary["total_paid_display"],
    "salary_outstanding_total" => $salarySummary["outstanding_salary_display"],
    "fee_summary" => $feeSummary,
    "salary_summary" => $salarySummary,
    "fee_collection" => [
        "title" => "Fee collection summary · " . $summary["period_label"],
        "billing_period" => $summary["billing_period"],
        "period_label" => $summary["period_label"],
        "fee_percentage_text" => "{$feeSummary['collection_pct']}% collected",
        "total_collected_amount" => $feeSummary["total_collected_display"],
        "total_billed_text" => "of {$feeSummary['total_billed_display']} expected · {$feeSummary['total_invoices']} invoices",
        "collection_progress" => $feeSummary["collection_progress"],
        "pending_amount_text" => "Outstanding {$feeSummary['outstanding_amount_display']}",
        "overdue_amount_text" => "Overdue {$feeSummary['overdue_amount_display']}",
        "paid_students_count" => $feeSummary["paid_students_count"],
        "unpaid_students_count" => $feeSummary["unpaid_students_count"]
    ],
    "quick_controls" => [
        ["title" => "Reference Video Library", "subtitle" => "Foundation Adavu demonstration videos & AI references", "action" => "reference_library"],
        ["title" => "Manage Batches & Name Lists", "subtitle" => "Student & staff rosters", "action" => "nav_page_30"],
        ["title" => "Mark & Review Attendance", "subtitle" => "Batch student attendance records", "action" => "attendance"],
        ["title" => "Fees & Salary Calculation", "subtitle" => "Fee management & staff payout calculations", "action" => "nav_page_31"],
        ["title" => "Publish Program Announcement", "subtitle" => "Create, schedule & publish academy programs", "action" => "add_announcement"],
        ["title" => "View Class Schedule & Timetable", "subtitle" => "Academy class schedule and studio availability", "action" => "nav_schedule"]
    ],
    "recital_notice" => $recitalNotice
]);
?>
