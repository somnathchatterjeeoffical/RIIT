<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';
require_once __DIR__ . '/config/registration_steps.php';
require_once __DIR__ . '/includes/layout.php';

// Available strictly in 3 dashboards: Student, Teacher, and Guardian
$user = riit_require_auth();
$isStudent = riit_is_student($user);
$isGuardian = riit_is_guardian($user);
$isTeacher = riit_is_teacher($user);

if (!$isStudent && !$isGuardian && !$isTeacher) {
    riit_flash('error', 'Access restricted: Student Fees Management is available on Student, Teacher, and Guardian Dashboards only.');
    riit_redirect('dashboard.php');
}

$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);

// Helper: parse semester_fee payer_label formatted as "COURSE Sem N — ROLL_NO"
function riit_parse_sem_payment_label(string $label): ?array
{
    if (preg_match('/^([A-Z0-9-]+)\s+Sem\s+(\d+)\s*(?:—|-)\s*(.+)$/iu', trim($label), $m)) {
        return [
            'course_code' => strtoupper(trim($m[1])),
            'semester' => (int) $m[2],
            'roll_no' => strtoupper(trim($m[3])),
        ];
    }
    if (preg_match('/^([A-Z0-9-]+)\s+Sem\s+(\d+)/iu', trim($label), $m)) {
        return [
            'course_code' => strtoupper(trim($m[1])),
            'semester' => (int) $m[2],
            'roll_no' => '',
        ];
    }
    return null;
}

$courses = $pdo->query(
    "SELECT * FROM courses ORDER BY CASE UPPER(code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, code ASC"
)->fetchAll();
$courseById = [];
$courseByCode = [];
foreach ($courses as $c) {
    $courseById[(int) $c['id']] = $c;
    $courseByCode[strtoupper((string) $c['code'])] = $c;
}

// Resolve authorized target student (Student = self, Guardian = linked ward, Teacher = all students)
$targetStudent = null;
$targetRollNo = '';
$targetPermRegNo = '';
$myPayments = [];
$paidSemMap = [];
$totalPaidInr = 0;

if ($isStudent) {
    $targetStudent = riit_student_record($pdo, $user);
    $targetRollNo = (string) ($targetStudent['roll_no'] ?? $user['username'] ?? '');
} elseif ($isGuardian) {
    $targetStudent = riit_guardian_ward($pdo, $user);
    $targetRollNo = (string) ($targetStudent['roll_no'] ?? '');
}

if (($isStudent || $isGuardian) && $targetRollNo !== '') {
    $rStmt = $pdo->prepare('SELECT permanent_reg_no FROM student_registrations WHERE LOWER(roll_no) = LOWER(?) LIMIT 1');
    $rStmt->execute([$targetRollNo]);
    $targetPermRegNo = (string) ($rStmt->fetchColumn() ?: '');
    if ($targetPermRegNo === '' && $isStudent) {
        $rStmt2 = $pdo->prepare('SELECT permanent_reg_no FROM student_registrations WHERE user_id = ? LIMIT 1');
        $rStmt2->execute([$userId]);
        $targetPermRegNo = (string) ($rStmt2->fetchColumn() ?: '');
    }

    // Load all verified payments belonging to this student/ward (whether paid by student or guardian)
    $allPaidRows = $pdo->query(
        "SELECT id, user_id, payment_type, payer_label, order_id, payment_id, amount_paise, status, created_at
         FROM payments WHERE status = 'paid' ORDER BY id DESC"
    )->fetchAll();

    foreach ($allPaidRows as $p) {
        $parsed = riit_parse_sem_payment_label((string) ($p['payer_label'] ?? ''));
        $isOwnerUser = ((int) $p['user_id'] === $userId);
        $isMatchingRoll = ($parsed !== null && $parsed['roll_no'] !== '' && strcasecmp($parsed['roll_no'], $targetRollNo) === 0);

        if (!$isOwnerUser && !$isMatchingRoll) {
            continue;
        }
        $myPayments[] = $p;
        $totalPaidInr += (int) round(((int) $p['amount_paise']) / 100);
        if (($p['payment_type'] ?? '') === 'semester_fee' && $parsed !== null) {
            $paidSemMap[$parsed['course_code'] . '|' . $parsed['semester']] = $p;
        }
    }
}

// Live catalog for all courses & semesters (auto-calculates ₹10/day penalty + ₹25/day RZP charge)
$liveCatalog = [];
foreach ($courses as $c) {
    $cid = (int) $c['id'];
    $cc = strtoupper((string) $c['code']);
    $maxS = max(8, min(12, (int) ($c['total_semesters'] ?? 8)));
    $liveCatalog[(string) $cid] = [];
    for ($s = 1; $s <= $maxS; $s++) {
        $calc = riit_calculate_semester_checkout_fee($pdo, $c, $s);
        $calc['paid'] = (!$isTeacher && isset($paidSemMap[$cc . '|' . $s]));
        $liveCatalog[(string) $cid][(string) $s] = $calc;
    }
}

// Build Table Data + KPI Metrics
$tableRows = [];
$paidCount = 0;
$unpaidCount = 0;
$overdueCount = 0;
$overdueChargesInr = 0;
$totalSems = 8;
$ledgerCourse = null;
$ledgerCourseCode = 'BCA';
$teacherPaidMap = [];
$teacherReceipts = [];

if ($isTeacher) {
    $allSemPays = $pdo->query(
        "SELECT id, user_id, payment_type, payer_label, order_id, payment_id, amount_paise, status, created_at
         FROM payments WHERE payment_type = 'semester_fee' AND status = 'paid' ORDER BY id DESC"
    )->fetchAll();

    $activeStudents = $pdo->query(
        "SELECT s.id, s.roll_no, s.full_name, s.course_id, s.semester, s.email, s.phone,
                c.code AS course_code, c.name AS course_name, c.total_semesters
         FROM students s
         LEFT JOIN courses c ON c.id = s.course_id
         WHERE s.status = 'Active'
         ORDER BY s.roll_no ASC"
    )->fetchAll();
    $stuByRoll = [];
    foreach ($activeStudents as $st) {
        $stuByRoll[strtoupper((string) $st['roll_no'])] = $st;
    }

    foreach ($allSemPays as $p) {
        $teacherReceipts[(string) $p['payment_id']] = $p;
        $totalPaidInr += (int) round(((int) $p['amount_paise']) / 100);
        $parsed = riit_parse_sem_payment_label((string) ($p['payer_label'] ?? ''));
        $cc = $parsed['course_code'] ?? 'BCA';
        $sem = $parsed['semester'] ?? 1;
        $rn = $parsed['roll_no'] ?? '';
        if ($rn !== '') {
            $teacherPaidMap[$rn . '|' . $cc . '|' . $sem] = $p;
        }
        $stuInfo = $stuByRoll[$rn] ?? null;
        $paidCount++;
        $tableRows[] = [
            'ref' => '#PAY-' . (int) $p['id'],
            'date_label' => date('d M, Y', strtotime((string) $p['created_at'])),
            'student_name' => (string) ($stuInfo['full_name'] ?? ($rn !== '' ? $rn : 'Student')),
            'roll_no' => $rn !== '' ? $rn : 'N/A',
            'course_code' => $cc,
            'course_id' => (int) ($courseByCode[$cc]['id'] ?? 0),
            'sem' => $sem,
            'base_inr' => (int) round(((int) $p['amount_paise']) / 100),
            'late_sum' => 0,
            'overdue_days' => 0,
            'total_inr' => (int) round(((int) $p['amount_paise']) / 100),
            'mode' => 'paid',
            'payment' => $p,
        ];
    }

    foreach ($activeStudents as $st) {
        $cc = strtoupper((string) ($st['course_code'] ?? ''));
        $cid = (int) ($st['course_id'] ?? 0);
        $sem = max(1, (int) ($st['semester'] ?? 1));
        $rn = strtoupper((string) $st['roll_no']);
        if ($cid <= 0 || !isset($courseById[$cid])) {
            continue;
        }
        if (isset($teacherPaidMap[$rn . '|' . $cc . '|' . $sem])) {
            continue;
        }
        $calc = riit_calculate_semester_checkout_fee($pdo, $courseById[$cid], $sem);
        $isOv = $calc['overdue_days'] > 0;
        $lateSum = (int) $calc['late_penalty_inr'] + (int) $calc['platform_charge_inr'];
        if ($isOv) {
            $overdueCount++;
            $overdueChargesInr += $lateSum;
        } else {
            $unpaidCount++;
        }
        $tableRows[] = [
            'ref' => '#DUE-S' . $sem,
            'date_label' => $calc['due_date'] !== '' ? date('d M, Y', strtotime($calc['due_date'])) : 'Not set',
            'student_name' => (string) $st['full_name'],
            'roll_no' => (string) $st['roll_no'],
            'course_code' => $cc,
            'course_id' => $cid,
            'sem' => $sem,
            'base_inr' => (int) $calc['base_total_inr'],
            'late_sum' => $lateSum,
            'overdue_days' => (int) $calc['overdue_days'],
            'total_inr' => (int) $calc['total_inr'],
            'mode' => $isOv ? 'overdue' : 'unpaid',
            'payment' => null,
        ];
    }
    $totalSems = count($tableRows);
} else {
    $ledgerCourseId = (int) ($targetStudent['course_id'] ?? ($courses[0]['id'] ?? 0));
    $ledgerCourse = $courseById[$ledgerCourseId] ?? ($courses[0] ?? null);
    $ledgerCourseCode = strtoupper((string) ($ledgerCourse['code'] ?? 'BCA'));
    $totalSems = max(8, min(12, (int) ($ledgerCourse['total_semesters'] ?? 8)));

    if ($targetStudent !== null || $isStudent) {
        for ($s = 1; $s <= $totalSems; $s++) {
            $calc = riit_calculate_semester_checkout_fee($pdo, $ledgerCourse, $s);
            $payRec = $paidSemMap[$ledgerCourseCode . '|' . $s] ?? null;
            $isPaid = $payRec !== null;
            $isOv = !$isPaid && $calc['overdue_days'] > 0;
            $lateSum = (int) $calc['late_penalty_inr'] + (int) $calc['platform_charge_inr'];
            if ($isPaid) {
                $paidCount++;
            } elseif ($isOv) {
                $overdueCount++;
                $overdueChargesInr += $lateSum;
            } else {
                $unpaidCount++;
            }
            $tableRows[] = [
                'ref' => '#SEM-' . $s,
                'date_label' => $calc['due_date'] !== '' ? date('d M, Y', strtotime($calc['due_date'])) : 'Not set',
                'student_name' => (string) ($targetStudent['full_name'] ?? $user['full_name']),
                'roll_no' => $targetRollNo,
                'course_code' => $ledgerCourseCode,
                'course_id' => (int) ($ledgerCourse['id'] ?? 0),
                'sem' => $s,
                'base_inr' => (int) $calc['base_total_inr'],
                'late_sum' => $lateSum,
                'overdue_days' => (int) $calc['overdue_days'],
                'total_inr' => (int) $calc['total_inr'],
                'mode' => $isPaid ? 'paid' : ($isOv ? 'overdue' : 'unpaid'),
                'payment' => $payRec,
            ];
        }
    }
}

// Handle CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    $fname = $isTeacher ? 'RIIT_All_Student_Fees.csv' : ('RIIT_Fees_' . $ledgerCourseCode . '_' . preg_replace('/[^A-Za-z0-9_-]/', '', $targetRollNo) . '.csv');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Ref', 'Date / Due Date', 'Student', 'Roll No', 'Course', 'Semester', 'Base Fee (INR)', 'Late + RZP Charge (INR)', 'Total (INR)', 'Status']);
    foreach ($tableRows as $tr) {
        fputcsv($out, [
            $tr['ref'], $tr['date_label'], $tr['student_name'], $tr['roll_no'],
            $tr['course_code'], 'Sem ' . $tr['sem'], $tr['base_inr'], $tr['late_sum'],
            $tr['total_inr'], ucfirst($tr['mode']),
        ]);
    }
    fclose($out);
    exit;
}

// POST: validate manual 3-step inputs & create Razorpay Order (Student & Guardian ONLY)
$activeOrder = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isTeacher) {
        riit_flash('error', 'Semester fee checkout is available for Students and Guardians. Teachers can calculate fees or edit slabs in Fee Structure.');
        riit_redirect('student_fees.php');
    }
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Session expired. Please try again.');
        riit_redirect('student_fees.php');
    }
    if ($targetStudent === null && $isGuardian) {
        riit_flash('error', 'No student record is linked to this guardian account.');
        riit_redirect('student_fees.php');
    }

    $postRollOrReg = trim((string) ($_POST['roll_or_reg'] ?? ''));
    $postCourseId = (int) ($_POST['course_id'] ?? 0);
    $postSem = (int) ($_POST['semester'] ?? 0);

    if ($postRollOrReg === '' || $postCourseId <= 0 || !isset($courseById[$postCourseId]) || $postSem < 1) {
        riit_flash('error', 'Please manually enter Roll/Registration No, select a Course, and choose a Semester (1–8).');
        riit_redirect('student_fees.php');
    }

    $matchesRoll = ($targetRollNo !== '' && strcasecmp($postRollOrReg, $targetRollNo) === 0);
    $matchesPerm = ($targetPermRegNo !== '' && strcasecmp($postRollOrReg, $targetPermRegNo) === 0);
    if (!$matchesRoll && !$matchesPerm) {
        $who = $isGuardian ? "your linked ward's" : 'your own';
        $hint = $targetRollNo . ($targetPermRegNo !== '' ? ' or ' . $targetPermRegNo : '');
        riit_flash('error', "Please enter {$who} Roll Number or Registration Number ({$hint}).");
        riit_redirect('student_fees.php');
    }

    $postCourse = $courseById[$postCourseId];
    $postCourseCode = strtoupper((string) $postCourse['code']);
    $maxS = max(8, min(12, (int) ($postCourse['total_semesters'] ?? 8)));
    if ($postSem > $maxS) {
        riit_flash('error', "Invalid semester selected for {$postCourseCode}.");
        riit_redirect('student_fees.php');
    }

    if (isset($paidSemMap[$postCourseCode . '|' . $postSem])) {
        riit_flash('success', "{$postCourseCode} Semester {$postSem} is already paid!");
        riit_redirect('student_fees.php');
    }

    $postCalc = riit_calculate_semester_checkout_fee($pdo, $postCourse, $postSem);
    $receipt = 'SEM' . $postSem . '-' . preg_replace('/[^A-Z0-9]/', '', strtoupper($targetRollNo)) . '-' . time();
    $order = riit_razorpay_create_order((int) $postCalc['total_paise'], $receipt, [
        'roll_no' => $targetRollNo,
        'reg_no' => $targetPermRegNo,
        'course' => $postCourseCode,
        'semester' => 'Semester ' . $postSem,
        'paid_by_role' => (string) ($user['role'] ?? 'student'),
        'overdue_days' => (string) $postCalc['overdue_days'],
        'late_penalty' => (string) $postCalc['late_penalty_inr'],
        'platform_charge' => (string) $postCalc['platform_charge_inr'],
        'payment_type' => 'semester_fee',
    ]);

    if (!empty($order['ok'])) {
        $_SESSION['riit_sem_order'] = [
            'user_id' => $userId,
            'role' => (string) ($user['role'] ?? 'student'),
            'semester' => $postSem,
            'course_code' => $postCourseCode,
            'roll_no' => $targetRollNo,
            'order_id' => (string) $order['order_id'],
            'amount_paise' => (int) $postCalc['total_paise'],
            'amount_inr' => (int) $postCalc['total_inr'],
            'overdue_days' => (int) $postCalc['overdue_days'],
            'late_penalty_inr' => (int) $postCalc['late_penalty_inr'],
            'platform_charge_inr' => (int) $postCalc['platform_charge_inr'],
        ];
        $activeOrder = $_SESSION['riit_sem_order'];
    } else {
        riit_flash('error', (string) ($order['error'] ?? 'Could not connect to Razorpay. Please try again.'));
        riit_redirect('student_fees.php');
    }
}

// Receipt lookup (strictly authorized per role)
$receiptRow = null;
$receiptParam = trim((string) ($_GET['receipt'] ?? ''));
if ($receiptParam !== '') {
    if ($isTeacher) {
        $receiptRow = $teacherReceipts[$receiptParam] ?? null;
    } else {
        foreach ($myPayments as $p) {
            if ((string) $p['payment_id'] === $receiptParam) {
                $receiptRow = $p;
                break;
            }
        }
    }
}

$rzpKeyId = riit_razorpay_key_id();
$rzpConfigured = riit_razorpay_configured();

$pageTitle = $isStudent ? 'My Semester Fees' : ($isGuardian ? 'Ward Semester Fees' : 'Student Semester Fees');
$pageSubtitle = $isTeacher
    ? 'Live fee payment tracker & manual student fee calculator (₹10/day penalty + ₹25/day RZP charge)'
    : ($isGuardian ? 'View ward semester dues & pay online securely via Razorpay' : 'Clean 3-step manual fee lookup & PhonePe / GPay / Razorpay checkout');

riit_render_header($pageTitle, 'student_fees', $user, $pageSubtitle);
?>
<style>
  /* ShopZen Modern Fee Management UI (100% matched structure, RIIT Dark Red & Crisp White) */
  .sz-wrap { display: flex; flex-direction: column; gap: 15px; }
  .sz-wrap .brand-logo-svg, .sz-wrap .knu-logo-img { width: 100%; height: 100%; object-fit: contain; display: block; }
  .sz-head-row {
    display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;
  }
  .sz-date-chip {
    display: inline-flex; align-items: center; gap: 7px; padding: 6px 12px;
    border-radius: 9px; border: 1px solid #e2e8f0; background: #ffffff;
    font-size: 0.78rem; font-weight: 600; color: #334155;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
  }
  .sz-head-acts { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .sz-btn-out {
    height: 35px; padding: 0 13px; border-radius: 9px; border: 1px solid #e2e8f0;
    background: #ffffff; color: #334155; font-family: inherit; font-size: 0.8rem; font-weight: 600;
    text-decoration: none; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;
    transition: all 0.14s ease;
  }
  .sz-btn-out:hover { border-color: #205856; color: #205856; background: #fef2f2; }
  .sz-btn-pri {
    height: 35px; padding: 0 15px; border-radius: 9px; border: 0;
    background: #205856; color: #ffffff; font-family: inherit; font-size: 0.8rem; font-weight: 700;
    cursor: pointer; display: inline-flex; align-items: center; gap: 6px; text-decoration: none;
    box-shadow: 0 4px 12px rgba(32, 88, 86, 0.24);
    transition: background 0.14s ease, transform 0.14s ease;
  }
  .sz-btn-pri:hover { background: #163d3b; transform: translateY(-1px); }
  .sz-btn-pri:disabled { background: #cbd5e1; color: #64748b; box-shadow: none; cursor: not-allowed; transform: none; }

  /* 4 ShopZen Sparkline KPI Cards */
  .sz-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 13px; }
  .sz-kpi {
    background: #ffffff; border: 1px solid #eceef2; border-radius: 13px; padding: 15px 16px;
    box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);
    transition: transform 0.16s ease, box-shadow 0.16s ease;
  }
  .sz-kpi:hover { transform: translateY(-2px); box-shadow: 0 8px 18px rgba(15, 23, 42, 0.06); }
  .sz-kpi-lbl { font-size: 0.75rem; color: #64748b; font-weight: 500; }
  .sz-kpi-val { font-size: 1.52rem; font-weight: 800; color: #0f172a; margin: 5px 0 9px; letter-spacing: -0.02em; }
  .sz-kpi-foot { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
  .sz-trend { font-size: 0.71rem; font-weight: 600; color: #475569; }
  .sz-spark { width: 68px; height: 22px; flex-shrink: 0; }

  /* Table Container & Tabs */
  .sz-panel {
    background: #ffffff; border: 1px solid #eceef2; border-radius: 14px;
    padding: 16px 18px 8px; box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
  }
  .sz-toolbar {
    display: flex; justify-content: space-between; align-items: center; gap: 12px;
    flex-wrap: wrap; margin-bottom: 14px;
  }
  .sz-tabs {
    display: inline-flex; align-items: center; gap: 2px;
    background: #f3f4f6; padding: 3px; border-radius: 10px;
  }
  .sz-tab {
    border: 0; background: transparent; padding: 6px 13px; border-radius: 7px;
    font-family: inherit; font-size: 0.78rem; font-weight: 600; color: #64748b;
    cursor: pointer; transition: all 0.14s ease;
  }
  .sz-tab.is-active { background: #ffffff; color: #0f172a; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08); }
  .sz-filter-grp { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .sz-search, .sz-select {
    height: 34px; border: 1px solid #e2e8f0; border-radius: 9px; padding: 0 11px;
    font-family: inherit; font-size: 0.8rem; background: #f8fafc; color: #0f172a;
  }
  .sz-search { width: 210px; }
  .sz-search:focus, .sz-select:focus { outline: 0; border-color: #205856; background: #ffffff; }

  .sz-table-wrap { overflow-x: auto; }
  table.sz-table { width: 100%; border-collapse: collapse; min-width: 820px; font-size: 0.82rem; }
  table.sz-table thead th {
    background: #f8fafc; color: #64748b; font-size: 0.73rem; font-weight: 600; text-align: left;
    padding: 10px 12px; border-bottom: 1px solid #eef2f6; white-space: nowrap;
  }
  table.sz-table tbody td {
    padding: 12px; border-bottom: 1px solid #f1f5f9; color: #334155; vertical-align: middle;
  }
  table.sz-table tbody tr:last-child td { border-bottom: 0; }
  table.sz-table tbody tr:hover td { background: #fafbfc; }
  .sz-chk { width: 15px; height: 15px; accent-color: #205856; cursor: pointer; }
  .sz-pill {
    display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px;
    border-radius: 999px; font-size: 0.71rem; font-weight: 700; white-space: nowrap;
  }
  .sz-dot { width: 6px; height: 6px; border-radius: 50%; display: inline-block; }
  .sz-pill-ok  { background: #dcfce7; color: #166534; }
  .sz-pill-ok .sz-dot { background: #16a34a; }
  .sz-pill-pen { background: #fef3c7; color: #92400e; }
  .sz-pill-pen .sz-dot { background: #d97706; }
  .sz-pill-ov  { background: #dff3f0; color: #276a68; }
  .sz-pill-ov .sz-dot { background: #dc2626; }
  .sz-pill-info { background: #f1f5f9; color: #475569; }
  .sz-pill-info .sz-dot { background: #64748b; }

  /* 3-Step Manual Payment / Lookup Modal */
  .sz-modal {
    position: fixed; inset: 0; z-index: 95; display: none; align-items: center;
    justify-content: center; padding: 18px; background: rgba(15, 23, 42, 0.52); backdrop-filter: blur(4px);
  }
  .sz-modal.is-open { display: flex; }
  .sz-modal-card {
    width: 100%; max-width: 590px; max-height: 92vh; overflow-y: auto;
    background: #ffffff; border-radius: 18px; padding: 22px 24px;
    box-shadow: 0 28px 60px rgba(15, 23, 42, 0.28);
  }
  .sz-step-box {
    display: flex; align-items: center; gap: 12px; padding: 11px 14px;
    border-radius: 12px; border: 1.5px solid #dce6e5; background: #f4f8f7; margin-bottom: 10px;
    transition: border-color 0.14s ease, background 0.14s ease;
  }
  .sz-step-box:focus-within { border-color: #205856; background: #ffffff; }
  .sz-snum {
    width: 28px; height: 28px; border-radius: 50%; background: #205856; color: #fff;
    font-size: 0.78rem; font-weight: 800; display: flex; align-items: center; justify-content: center; flex-shrink: 0;
  }
  .sz-sbody { flex: 1; min-width: 0; }
  .sz-sbody label { display: block; font-size: 0.69rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #205856; margin-bottom: 2px; }
  .sz-sbody input, .sz-sbody select { width: 100%; border: 0; background: transparent; font-family: inherit; font-size: 0.92rem; font-weight: 700; color: #132625; outline: 0; }
  .sz-sbody input::placeholder { color: #94a3b8; font-weight: 500; }
  .sz-sem-pills { display: grid; grid-template-columns: repeat(4, 1fr); gap: 6px; margin-top: 6px; }
  .sz-sem-btn {
    padding: 8px 4px; border-radius: 9px; border: 1.5px solid #dce6e5; background: #fff;
    font-family: inherit; font-size: 0.76rem; font-weight: 700; color: #3f2d2d; cursor: pointer;
    transition: all 0.14s ease;
  }
  .sz-sem-btn:hover { border-color: #205856; background: #fef2f2; }
  .sz-sem-btn.is-active { background: #205856; border-color: #205856; color: #fff; }
  .sz-sem-btn.is-paid { background: #f0fdf4; border-color: #86efac; color: #166534; }
  .sz-sem-btn.is-paid.is-active { background: #166534; border-color: #166534; color: #fff; }
  .sz-bill { background: #f4f8f7; border: 1.5px solid #cddbd9; border-radius: 13px; padding: 14px 16px; margin-top: 12px; }
  .sz-brow { display: flex; justify-content: space-between; padding: 5px 0; font-size: 0.82rem; color: #334155; border-bottom: 1px dashed #dce6e5; }
  .sz-brow.is-late { color: #b91c1c; font-weight: 600; }
  .sz-btot { display: flex; justify-content: space-between; align-items: baseline; padding-top: 9px; margin-top: 6px; border-top: 2px solid #205856; font-weight: 800; color: #163d3b; }
  .sz-btot span:last-child { font-size: 1.38rem; color: #205856; }
  .sz-hint {
    font-size: 0.78rem; color: #64748b; background: #f8fafc; border: 1px dashed #cbd5e1;
    border-radius: 9px; padding: 9px 12px; margin: 4px 0 6px;
  }
  @media (max-width: 960px) { .sz-kpi-grid { grid-template-columns: repeat(2, 1fr); } }
  @media (max-width: 520px) { .sz-kpi-grid { grid-template-columns: 1fr; } .sz-sem-pills { grid-template-columns: repeat(2, 1fr); } }
  @media print {
    .sidebar, .topbar, .app-footer, .no-print, .flash { display: none !important; }
    .main-area, .content { margin: 0 !important; padding: 0 !important; background: #fff !important; }
  }
</style>

<div class="sz-wrap">
  <?php if ($isGuardian && $targetStudent === null): ?>
    <section class="sz-panel" style="padding:28px;text-align:center;">
      <p class="empty-state" style="margin:0;">No student record is linked to this guardian account yet. Please contact the RIIT office.</p>
    </section>
  <?php else: ?>

  <?php if ($receiptRow !== null): ?>
    <section class="sz-panel" style="border:2px solid #205856;padding:18px 20px;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;border-bottom:1.5px solid #dce6e5;padding-bottom:10px;margin-bottom:10px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <div style="width:40px;height:40px;border-radius:9px;border:1px solid #cddbd9;overflow:hidden;background:#fff;"><?= riit_logo_markup() ?></div>
          <div style="width:40px;height:40px;border-radius:9px;border:1px solid #cddbd9;overflow:hidden;background:#fff;padding:2px;"><?= riit_knu_logo_markup() ?></div>
          <div><div style="font-weight:800;color:#163d3b;"><?= e(RIIT_FULL_NAME) ?></div><div style="font-size:0.75rem;color:#64748b;">Official Semester Fee Receipt</div></div>
        </div>
        <span class="sz-pill sz-pill-ok"><i class="sz-dot"></i>Paid</span>
      </div>
      <div class="table-wrap"><table><tbody>
        <tr><th style="width:34%;">Purpose / Student</th><td><strong><?= e($receiptRow['payer_label']) ?></strong></td></tr>
        <tr><th>Amount Paid</th><td><strong style="color:#15803d;">&#8377;<?= e(number_format(((int) $receiptRow['amount_paise']) / 100, 2)) ?> INR</strong></td></tr>
        <tr><th>Payment ID</th><td><code><?= e($receiptRow['payment_id']) ?></code></td></tr>
        <tr><th>Order ID</th><td><code><?= e($receiptRow['order_id']) ?></code></td></tr>
        <tr><th>Date</th><td><?= e(date('d M Y, h:i A', strtotime((string) $receiptRow['created_at']))) ?></td></tr>
      </tbody></table></div>
      <div class="actions-row no-print" style="margin-top:12px;justify-content:flex-end;">
        <a href="student_fees.php" class="sz-btn-out">Close Receipt</a>
        <button type="button" onclick="window.print();" class="sz-btn-pri">Print Receipt</button>
      </div>
    </section>
  <?php endif; ?>

  <?php if ($activeOrder !== null && $rzpConfigured && !$isTeacher): ?>
    <section class="sz-panel no-print" style="border:2px solid #205856;background:#f4f8f7;padding:16px 18px;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div>
          <div style="font-size:0.71rem;font-weight:700;text-transform:uppercase;color:#205856;">Ready for Razorpay Checkout</div>
          <div style="font-size:1.08rem;font-weight:800;color:#163d3b;"><?= e($activeOrder['course_code']) ?> Semester <?= e((string) $activeOrder['semester']) ?> (<?= e($activeOrder['roll_no']) ?>) &mdash; &#8377;<?= e(number_format((int) $activeOrder['amount_inr'])) ?></div>
        </div>
        <button type="button" id="rzpLaunchBtn" class="sz-btn-pri">Pay with PhonePe / GPay / Card &rarr;</button>
      </div>
    </section>
    <form id="rzpVerifyForm" method="post" action="razorpay_semester_verify.php" style="display:none;">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="razorpay_order_id" id="rzp_order_id">
      <input type="hidden" name="razorpay_payment_id" id="rzp_payment_id">
      <input type="hidden" name="razorpay_signature" id="rzp_signature">
    </form>
    <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
    <script>
    (function () {
      var btn = document.getElementById('rzpLaunchBtn');
      if (typeof Razorpay === 'undefined') return;
      var rzp = new Razorpay({
        key: <?= json_encode($rzpKeyId) ?>,
        amount: <?= (int) $activeOrder['amount_paise'] ?>,
        currency: 'INR',
        name: <?= json_encode(RIIT_FULL_NAME) ?>,
        description: <?= json_encode($activeOrder['course_code'] . ' Semester ' . $activeOrder['semester'] . ' Fee — ' . $activeOrder['roll_no']) ?>,
        order_id: <?= json_encode($activeOrder['order_id']) ?>,
        prefill: {
          name: <?= json_encode((string) ($user['full_name'] ?? '')) ?>,
          email: <?= json_encode((string) ($user['email'] ?? '')) ?>,
          contact: <?= json_encode((string) ($targetStudent['phone'] ?? '')) ?>
        },
        theme: { color: '#205856' },
        handler: function (resp) {
          document.getElementById('rzp_order_id').value = resp.razorpay_order_id;
          document.getElementById('rzp_payment_id').value = resp.razorpay_payment_id;
          document.getElementById('rzp_signature').value = resp.razorpay_signature;
          document.getElementById('rzpVerifyForm').submit();
        }
      });
      if (btn) btn.addEventListener('click', function () { rzp.open(); });
      setTimeout(function () { rzp.open(); }, 300);
    })();
    </script>
  <?php endif; ?>

  <!-- ShopZen Top Toolbar Row -->
  <div class="sz-head-row no-print">
    <span class="sz-date-chip">
      &#128197; <?= e(date('M 1')) ?> &ndash; <?= e(date('M t, Y')) ?>
      &bull; <?= $isTeacher ? 'All Active Students' : (e($ledgerCourseCode) . ' &bull; ' . ($isGuardian ? 'Ward Monitor' : 'Student Fee Ledger')) ?>
    </span>
    <div class="sz-head-acts">
      <a href="student_fees.php?export=csv" class="sz-btn-out">&#8681; Export</a>
      <?php if ($isTeacher): ?>
        <a href="fee_structure.php" class="sz-btn-out">Edit Fee Structure (&#8377;)</a>
        <button type="button" id="openPayModalBtn" class="sz-btn-pri">+ Fee Calculator</button>
      <?php else: ?>
        <button type="button" id="openPayModalBtn" class="sz-btn-pri">+ Pay Semester Fee</button>
      <?php endif; ?>
    </div>
  </div>

  <!-- 4 ShopZen Sparkline KPI Cards -->
  <section class="sz-kpi-grid no-print">
    <article class="sz-kpi">
      <div class="sz-kpi-lbl"><?= $isTeacher ? 'Total Fee Entries' : 'Total Semesters' ?></div>
      <div class="sz-kpi-val"><?= e((string) $totalSems) ?> <span style="font-size:0.9rem;color:#94a3b8;">&ndash;</span></div>
      <div class="sz-kpi-foot">
        <span class="sz-trend">&#9650; <?= $isTeacher ? 'Active + Paid records' : e($ledgerCourseCode . ' (4 Yrs)') ?></span>
        <svg class="sz-spark" viewBox="0 0 68 22"><polyline points="2,18 15,14 28,15 41,9 54,11 66,4" fill="none" stroke="#16a34a" stroke-width="2" stroke-linecap="round"/></svg>
      </div>
    </article>
    <article class="sz-kpi">
      <div class="sz-kpi-lbl"><?= $isTeacher ? 'Paid Transactions' : 'Paid Semesters' ?></div>
      <div class="sz-kpi-val"><?= e((string) $paidCount) ?> <span style="font-size:0.9rem;color:#94a3b8;">&ndash;</span></div>
      <div class="sz-kpi-foot">
        <span class="sz-trend">&#9650; <?= e((string) ($unpaidCount + $overdueCount)) ?> pending</span>
        <svg class="sz-spark" viewBox="0 0 68 22"><polyline points="2,19 18,16 34,13 50,10 66,5" fill="none" stroke="#0d9488" stroke-width="2" stroke-linecap="round"/></svg>
      </div>
    </article>
    <article class="sz-kpi">
      <div class="sz-kpi-lbl">Overdue Charges (&#8377;10+&#8377;25/day)</div>
      <div class="sz-kpi-val">&#8377;<?= e(number_format($overdueChargesInr)) ?></div>
      <div class="sz-kpi-foot">
        <span class="sz-trend" style="color:<?= $overdueCount > 0 ? '#dc2626' : '#16a34a' ?>;"><?= e((string) $overdueCount) ?> overdue</span>
        <svg class="sz-spark" viewBox="0 0 68 22"><polyline points="2,<?= $overdueCount > 0 ? '17 22,14 44,9 66,4' : '15 22,15 44,15 66,15' ?>" fill="none" stroke="<?= $overdueCount > 0 ? '#dc2626' : '#94a3b8' ?>" stroke-width="2" stroke-linecap="round"/></svg>
      </div>
    </article>
    <article class="sz-kpi">
      <div class="sz-kpi-lbl"><?= $isTeacher ? 'Total Collected' : 'Total Paid Amount' ?></div>
      <div class="sz-kpi-val">&#8377;<?= e(number_format($totalPaidInr)) ?></div>
      <div class="sz-kpi-foot">
        <span class="sz-trend">&#9650; Razorpay Verified</span>
        <svg class="sz-spark" viewBox="0 0 68 22"><polyline points="2,19 20,17 36,11 52,12 66,4" fill="none" stroke="#205856" stroke-width="2" stroke-linecap="round"/></svg>
      </div>
    </article>
  </section>

  <!-- ShopZen Interactive Semester Fee Table -->
  <section class="sz-panel no-print">
    <div class="sz-toolbar">
      <div class="sz-tabs" role="tablist">
        <button type="button" class="sz-tab js-sz-tab is-active" data-mode="all">All</button>
        <button type="button" class="sz-tab js-sz-tab" data-mode="paid">Paid</button>
        <button type="button" class="sz-tab js-sz-tab" data-mode="unpaid">Unpaid</button>
        <button type="button" class="sz-tab js-sz-tab" data-mode="overdue">Overdue</button>
      </div>
      <div class="sz-filter-grp">
        <?php if ($isTeacher): ?>
          <select id="szCourseFilter" class="sz-select" aria-label="Filter by course">
            <option value="">All Courses</option>
            <?php foreach ($courses as $c): ?>
              <option value="<?= e(strtoupper((string) $c['code'])) ?>"><?= e($c['code']) ?></option>
            <?php endforeach; ?>
          </select>
        <?php endif; ?>
        <input id="szSearch" type="search" class="sz-search" placeholder="<?= $isTeacher ? 'Search student, roll, course...' : 'Search semester, date...' ?>">
      </div>
    </div>

    <div class="sz-table-wrap">
      <table class="sz-table">
        <thead>
          <tr>
            <th style="width:32px;"><input type="checkbox" class="sz-chk" aria-label="Select all" disabled></th>
            <th>Ref</th>
            <th><?= $isTeacher ? 'Date / Due Date' : 'Due Date' ?></th>
            <th><?= $isTeacher ? 'Student' : 'Course' ?></th>
            <th>Semester</th>
            <th>Payment</th>
            <th>Base Fee</th>
            <th>Late / RZP Charge</th>
            <th>Total</th>
            <th>Status</th>
            <th style="text-align:right;">Action</th>
          </tr>
        </thead>
        <tbody id="szBody">
          <?php if (empty($tableRows)): ?>
            <tr><td colspan="11" class="empty-state" style="text-align:center;padding:26px;">No semester fee records found yet.</td></tr>
          <?php else: ?>
            <?php foreach ($tableRows as $tr):
              $mode = $tr['mode'];
              $lateSum = (int) $tr['late_sum'];
              $blob = strtolower($tr['ref'] . ' ' . $tr['student_name'] . ' ' . $tr['roll_no'] . ' semester ' . $tr['sem'] . ' ' . $tr['course_code'] . ' ' . $tr['date_label'] . ' ' . $mode);
            ?>
              <tr data-mode="<?= e($mode) ?>" data-course="<?= e($tr['course_code']) ?>" data-search="<?= e($blob) ?>">
                <td><input type="checkbox" class="sz-chk" aria-label="Select row"></td>
                <td><strong><?= e($tr['ref']) ?></strong></td>
                <td><?= e($tr['date_label']) ?></td>
                <td>
                  <?php if ($isTeacher): ?>
                    <strong style="color:#0f172a;"><?= e($tr['student_name']) ?></strong>
                    <div style="font-size:0.71rem;color:#64748b;"><?= e($tr['roll_no']) ?></div>
                  <?php else: ?>
                    <?= e($tr['course_code']) ?>
                  <?php endif; ?>
                </td>
                <td><?= e($tr['course_code']) ?> &bull; Sem <?= e((string) $tr['sem']) ?></td>
                <td>
                  <?php if ($mode === 'paid'): ?>
                    <span class="sz-pill sz-pill-ok"><i class="sz-dot"></i>Success</span>
                  <?php else: ?>
                    <span class="sz-pill sz-pill-pen"><i class="sz-dot"></i>Pending</span>
                  <?php endif; ?>
                </td>
                <td>&#8377;<?= e(number_format((int) $tr['base_inr'])) ?></td>
                <td style="color:<?= $lateSum > 0 ? '#dc2626;font-weight:700;' : '#94a3b8;' ?>">
                  <?= $lateSum > 0 ? '+₹' . e(number_format($lateSum)) . ' (' . e((string) $tr['overdue_days']) . 'd)' : '₹0' ?>
                </td>
                <td><strong style="color:#0f172a;">&#8377;<?= e(number_format((int) $tr['total_inr'])) ?></strong></td>
                <td>
                  <?php if ($mode === 'paid'): ?>
                    <span class="sz-pill sz-pill-ok"><i class="sz-dot"></i>Cleared</span>
                  <?php elseif ($mode === 'overdue'): ?>
                    <span class="sz-pill sz-pill-ov"><i class="sz-dot"></i>Overdue</span>
                  <?php else: ?>
                    <span class="sz-pill sz-pill-pen"><i class="sz-dot"></i>Unpaid</span>
                  <?php endif; ?>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                  <?php if ($mode === 'paid' && $tr['payment'] !== null): ?>
                    <a href="student_fees.php?receipt=<?= e(urlencode((string) $tr['payment']['payment_id'])) ?>" class="sz-btn-out" style="height:29px;padding:0 10px;font-size:0.73rem;">Receipt</a>
                  <?php elseif ($isTeacher): ?>
                    <button type="button" class="sz-btn-out js-open-blank" style="height:29px;padding:0 10px;font-size:0.73rem;">Calculate</button>
                  <?php else: ?>
                    <button type="button" class="sz-btn-pri js-open-blank" style="height:29px;padding:0 11px;font-size:0.73rem;">Pay Now</button>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
  <?php endif; ?>
</div>

<!-- 3-Step MANUAL Fee Entry Modal (NO Auto-Fill on Roll/Reg, Course, or Semester) -->
<div id="szPayModal" class="sz-modal" role="dialog" aria-modal="true" aria-labelledby="szModalTitle">
  <div class="sz-modal-card">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
      <div>
        <h2 id="szModalTitle" style="margin:0;font-size:1.12rem;color:#163d3b;">
          <?= $isTeacher ? 'Manual Student Fee Calculator' : ($isGuardian ? 'Pay Ward Semester Fee' : 'Pay Semester Fee') ?>
        </h2>
        <div style="font-size:0.75rem;color:#64748b;">Fill Steps 1&ndash;3 manually. Fee breakdown, &#8377;10/day penalty &amp; &#8377;25/day RZP charge calculate automatically.</div>
      </div>
      <button type="button" id="closePayModalBtn" style="border:0;background:#f1f5f9;width:32px;height:32px;border-radius:8px;font-size:1.2rem;cursor:pointer;" aria-label="Close">&times;</button>
    </div>

    <form method="post" action="student_fees.php" id="szManualForm" autocomplete="off">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="semester" id="mSemInput" value="">

      <div class="sz-step-box">
        <div class="sz-snum">1</div>
        <div class="sz-sbody">
          <label for="m_roll">
            <?= $isTeacher ? 'Enter Student Roll Number / Registration Number' : ($isGuardian ? "Enter Ward's Roll Number / Registration Number" : 'Enter Your Roll Number / Registration Number') ?>
          </label>
          <input id="m_roll" name="roll_or_reg" type="text" value="" placeholder="e.g. RIIT-BCA-001 or RIIT/REG/2026/00001" autocomplete="off" required>
        </div>
      </div>

      <div class="sz-step-box">
        <div class="sz-snum">2</div>
        <div class="sz-sbody">
          <label for="m_course">Choose Your Course</label>
          <select id="m_course" name="course_id" required>
            <option value="">-- Select Course --</option>
            <?php foreach ($courses as $c): ?>
              <option value="<?= e((string) $c['id']) ?>"><?= e($c['code'] . ' — ' . $c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="sz-step-box" style="align-items:flex-start;">
        <div class="sz-snum" style="margin-top:2px;">3</div>
        <div class="sz-sbody">
          <label>Choose Your Semester (Semester 1 to 8)</label>
          <div class="sz-sem-pills" id="mSemPills">
            <?php for ($s = 1; $s <= 8; $s++): ?>
              <button type="button" class="sz-sem-btn" data-sem="<?= e((string) $s) ?>">Sem <?= e((string) $s) ?></button>
            <?php endfor; ?>
          </div>
        </div>
      </div>

      <div class="sz-bill">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;gap:8px;flex-wrap:wrap;">
          <strong id="mBillTitle" style="color:#163d3b;font-size:0.88rem;">Automatic Fee Summary</strong>
          <span id="mDueBadge" class="sz-pill sz-pill-info"><i class="sz-dot"></i>Awaiting selection</span>
        </div>
        <div id="mBillRows">
          <div class="sz-hint">Enter Roll/Registration No, choose your Course, and click Semester 1&ndash;8 to automatically calculate the exact payable amount, due date, late penalty (&#8377;10/day), and Razorpay charge (&#8377;25/day).</div>
        </div>
        <div class="sz-btot">
          <span>Total Payable</span>
          <span id="mBillTotal">&#8377;0</span>
        </div>
      </div>

      <?php if ($isTeacher): ?>
        <div style="display:flex;gap:8px;margin-top:14px;">
          <a href="fee_structure.php" class="sz-btn-out" style="flex:1;height:42px;justify-content:center;">Edit Fee Structure (&#8377;)</a>
          <button type="button" id="mResetBtn" class="sz-btn-pri" style="flex:1;height:42px;justify-content:center;">Reset Fields</button>
        </div>
      <?php else: ?>
        <button type="submit" id="mPayBtn" class="sz-btn-pri" style="width:100%;height:44px;justify-content:center;font-size:0.94rem;margin-top:14px;" disabled>Complete Steps 1&ndash;3 to Pay &rarr;</button>
      <?php endif; ?>
    </form>
  </div>
</div>

<script>
(function () {
  var isTeacher = <?= $isTeacher ? 'true' : 'false' ?>;
  var catalog = <?= json_encode($liveCatalog, JSON_UNESCAPED_UNICODE) ?>;
  var modal = document.getElementById('szPayModal');
  var rollInput = document.getElementById('m_roll');
  var courseSel = document.getElementById('m_course');
  var pillsWrap = document.getElementById('mSemPills');
  var semInput = document.getElementById('mSemInput');
  var billTitle = document.getElementById('mBillTitle');
  var dueBadge = document.getElementById('mDueBadge');
  var billRows = document.getElementById('mBillRows');
  var billTotal = document.getElementById('mBillTotal');
  var payBtn = document.getElementById('mPayBtn');
  var resetBtn = document.getElementById('mResetBtn');

  function inr(n) { return '₹' + (Number(n) || 0).toLocaleString('en-IN'); }

  function showPrompt(msg) {
    billTitle.textContent = 'Automatic Fee Summary';
    dueBadge.className = 'sz-pill sz-pill-info';
    dueBadge.innerHTML = '<i class="sz-dot"></i>Awaiting selection';
    billRows.innerHTML = '';
    var h = document.createElement('div');
    h.className = 'sz-hint';
    h.textContent = msg;
    billRows.appendChild(h);
    billTotal.textContent = '₹0';
    if (payBtn) {
      payBtn.disabled = true;
      payBtn.textContent = 'Complete Steps 1–3 to Pay →';
    }
  }

  function updatePayButtonState(info) {
    if (!payBtn) return;
    if (!info) {
      payBtn.disabled = true;
      payBtn.textContent = 'Complete Steps 1–3 to Pay →';
      return;
    }
    if (info.paid) {
      payBtn.disabled = true;
      payBtn.textContent = '✓ Already Paid';
      return;
    }
    var hasRoll = (rollInput.value || '').trim().length > 0;
    if (!hasRoll) {
      payBtn.disabled = true;
      payBtn.textContent = 'Enter Roll / Reg No (Step 1) →';
      return;
    }
    payBtn.disabled = false;
    payBtn.textContent = 'Pay Now — ' + inr(info.total_inr) + ' →';
  }

  function renderFee(cid, sem) {
    if (!cid) {
      showPrompt('Please choose a Course in Step 2 first, then click Semester 1–8.');
      return;
    }
    if (!sem) {
      showPrompt('Now click a Semester (1 to 8) in Step 3 to calculate your fee automatically.');
      return;
    }
    var cd = catalog[String(cid)] || {};
    var info = cd[String(sem)];
    if (!info) {
      showPrompt('No fee slab configured for this selection yet.');
      return;
    }
    semInput.value = String(sem);
    billTitle.textContent = (info.course_code || '') + ' — Semester ' + sem;
    dueBadge.innerHTML = '';
    var dot = document.createElement('i'); dot.className = 'sz-dot';
    dueBadge.appendChild(dot);
    if (info.overdue_days > 0) {
      dueBadge.className = 'sz-pill sz-pill-ov';
      dueBadge.appendChild(document.createTextNode('Overdue ' + info.overdue_days + 'd • Due ' + info.due_date));
    } else if (info.due_date) {
      dueBadge.className = 'sz-pill sz-pill-ok';
      dueBadge.appendChild(document.createTextNode('On Time • Due ' + info.due_date));
    } else {
      dueBadge.className = 'sz-pill sz-pill-ok';
      dueBadge.appendChild(document.createTextNode('On Time'));
    }

    billRows.innerHTML = '';
    (info.items || []).forEach(function (it) {
      var d = document.createElement('div');
      var late = it.label.indexOf('Late Payment Penalty') !== -1 || it.label.indexOf('Platform Charge') !== -1;
      d.className = 'sz-brow' + (late ? ' is-late' : '');
      var s1 = document.createElement('span'); s1.textContent = it.label;
      var s2 = document.createElement('strong'); s2.textContent = inr(it.amount);
      d.appendChild(s1); d.appendChild(s2);
      billRows.appendChild(d);
    });
    billTotal.textContent = inr(info.total_inr);
    updatePayButtonState(info);
  }

  function rebuildPills(cid) {
    pillsWrap.innerHTML = '';
    var cd = cid ? (catalog[String(cid)] || {}) : {};
    var keys = cid ? Object.keys(cd).map(Number).sort(function (a, b) { return a - b; }) : [1, 2, 3, 4, 5, 6, 7, 8];
    keys.forEach(function (s) {
      var b = document.createElement('button');
      b.type = 'button';
      var paid = !isTeacher && cid && cd[String(s)] && !!cd[String(s)].paid;
      b.className = 'sz-sem-btn' + (paid ? ' is-paid' : '');
      b.setAttribute('data-sem', String(s));
      b.textContent = 'Sem ' + s + (paid ? ' ✓' : '');
      b.addEventListener('click', function () {
        if (!courseSel.value) {
          showPrompt('Please select a Course in Step 2 before choosing a Semester.');
          courseSel.focus();
          return;
        }
        pillsWrap.querySelectorAll('.sz-sem-btn').forEach(function (x) { x.classList.remove('is-active'); });
        b.classList.add('is-active');
        renderFee(courseSel.value, s);
      });
      pillsWrap.appendChild(b);
    });
  }

  function resetManualModal() {
    rollInput.value = '';
    courseSel.value = '';
    semInput.value = '';
    rebuildPills('');
    showPrompt('Enter Roll/Registration No, choose your Course, and click Semester 1–8 to automatically calculate the exact payable amount, due date, late penalty (₹10/day), and Razorpay charge (₹25/day).');
  }

  function openBlankModal() {
    resetManualModal();
    modal.classList.add('is-open');
    setTimeout(function () { rollInput.focus(); }, 60);
  }

  // Wire buttons — ALWAYS open blank (zero auto-fill)
  var openBtn = document.getElementById('openPayModalBtn');
  if (openBtn) openBtn.addEventListener('click', openBlankModal);
  document.querySelectorAll('.js-open-blank').forEach(function (b) {
    b.addEventListener('click', openBlankModal);
  });
  if (resetBtn) resetBtn.addEventListener('click', resetManualModal);

  var closeBtn = document.getElementById('closePayModalBtn');
  if (closeBtn) closeBtn.addEventListener('click', function () { modal.classList.remove('is-open'); });
  modal.addEventListener('click', function (e) { if (e.target === modal) modal.classList.remove('is-open'); });

  courseSel.addEventListener('change', function () {
    // Keep semester unselected when course changes so user picks explicitly
    semInput.value = '';
    rebuildPills(courseSel.value);
    renderFee(courseSel.value, 0);
  });

  rollInput.addEventListener('input', function () {
    if (courseSel.value && semInput.value) {
      var info = (catalog[String(courseSel.value)] || {})[String(semInput.value)] || null;
      updatePayButtonState(info);
    }
  });

  // Initial clean state (unselected)
  rebuildPills('');

  // Table filter tabs + search + course dropdown
  var tabs = document.querySelectorAll('.js-sz-tab');
  var rows = document.querySelectorAll('#szBody tr[data-mode]');
  var searchEl = document.getElementById('szSearch');
  var courseFilterEl = document.getElementById('szCourseFilter');
  var curMode = 'all';
  function filterTable() {
    var q = (searchEl ? searchEl.value : '').trim().toLowerCase();
    var cf = (courseFilterEl ? courseFilterEl.value : '').trim().toUpperCase();
    rows.forEach(function (tr) {
      var m = tr.getAttribute('data-mode');
      var okM = curMode === 'all' || m === curMode || (curMode === 'unpaid' && m === 'overdue');
      var okQ = !q || (tr.getAttribute('data-search') || '').indexOf(q) !== -1;
      var okC = !cf || tr.getAttribute('data-course') === cf;
      tr.style.display = (okM && okQ && okC) ? '' : 'none';
    });
  }
  tabs.forEach(function (t) {
    t.addEventListener('click', function () {
      curMode = t.getAttribute('data-mode') || 'all';
      tabs.forEach(function (x) { x.classList.remove('is-active'); });
      t.classList.add('is-active');
      filterTable();
    });
  });
  if (searchEl) searchEl.addEventListener('input', filterTable);
  if (courseFilterEl) courseFilterEl.addEventListener('change', filterTable);
})();
</script>
<?php
riit_render_footer();
