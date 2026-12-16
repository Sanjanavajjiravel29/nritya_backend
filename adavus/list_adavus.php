<?php
// adavus/list_adavus.php - List guided Adavu curriculum and server-enforced student unlock status

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../config/auth_middleware.php';
require_once __DIR__ . '/adavu_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    respond(false, "Only GET requests are allowed.", 405);
}

$authUser = authenticate();
$role = strtolower(trim((string)$authUser["role"]));

// Staff can optionally inspect draft/awaiting-criteria Adavus; students strictly see active Adavus only
$includeInactive = ($role === "admin" || $role === "instructor")
    && isset($_GET["include_inactive"])
    && ($_GET["include_inactive"] === "1" || strtolower($_GET["include_inactive"]) === "true");

$targetStudentId = (int)$authUser["id"];
if (($role === "admin" || $role === "instructor") && !empty($_GET["student_id"])) {
    $targetStudentId = (int)$_GET["student_id"];
}

$progression = computeStudentAdavuProgression($conn, $targetStudentId, $includeInactive);
$adavus = $progression["adavus"];
$awaiting = $progression["awaiting_activation"];

$totalActive = 0;
$unlockedCount = 0;
$masteredCount = 0;
$totalStars = 0;
$maxStars = 0;

foreach ($adavus as $item) {
    if (!empty($item["is_active"])) {
        $totalActive++;
        $maxStars += 5;
        $totalStars += (int)$item["best_stars"];
        if (!empty($item["is_unlocked"])) {
            $unlockedCount++;
        }
        if (!empty($item["is_mastered"])) {
            $masteredCount++;
        }
    }
}

$curriculumNotice = null;
if ($totalActive === 0) {
    $curriculumNotice = "Guided Adavus are awaiting teacher-approved criteria and reference linking before student practice activates.";
}

respond(true, "Adavu curriculum retrieved successfully.", 200, [
    "count" => count($adavus),
    "summary" => [
        "total_active" => $totalActive,
        "unlocked_count" => $unlockedCount,
        "mastered_count" => $masteredCount,
        "total_stars_earned" => $totalStars,
        "max_possible_stars" => $maxStars,
        "awaiting_activation_count" => count($awaiting),
        "curriculum_notice" => $curriculumNotice
    ],
    "adavus" => $adavus,
    "awaiting_activation" => ($role === "admin" || $role === "instructor") ? $awaiting : []
]);
?>
