<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$pdo = riit_db();

// Strict role-based dispatch to each role's dedicated dashboard
if (riit_is_student($user)) {
    require __DIR__ . '/dashboards/student_dashboard.php';
} elseif (riit_is_guardian($user)) {
    require __DIR__ . '/dashboards/guardian_dashboard.php';
} elseif (riit_is_teacher($user)) {
    require __DIR__ . '/dashboards/teacher_dashboard.php';
} elseif (riit_is_principal($user)) {
    require __DIR__ . '/dashboards/principal_dashboard.php';
} else {
    require __DIR__ . '/dashboards/admin_dashboard.php';
}
