<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';
require_once __DIR__ . '/config/registration_steps.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$isStudent = riit_is_student($user);
$isGuardian = riit_is_guardian($user);
$isStaff = !$isStudent && !$isGuardian;

if ($isGuardian) {
    riit_flash('error', 'Access restricted: Exam Enrollment is available for Students and authorized Staff only.');
    riit_redirect('dashboard.php');
}

$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);

// Helper: detect current exam session label from semester number
function riit_exam_session_for_sem(int $sem): string
{
    $year = (int) date('Y');
    return ($sem % 2 === 1) ? ("Odd {$year}") : ("Even {$year}");
}

// Helper: extract subjects from student_registrations.details_json with safe fallback
function riit_detect_student_subjects(?array $course, array $details): array
{
    $fallback = riit_subjects_for_course($course);
    $normList = static function ($raw, array $fb): array {
        if (is_array($raw)) {
            $clean = array_values(array_filter(array_map(static fn($v): string => trim((string) $v), $raw), static fn($v): bool => $v !== ''));
            if (!empty($clean)) {
                return $clean;
            }
        }
        return $fb;
    };
    return [
        'major' => $normList($details['major_subjects'] ?? null, $fallback['major'] ?? []),
        'minor' => $normList($details['minor_subjects'] ?? null, $fallback['minor'] ?? []),
        'supporting' => $normList($details['supporting_subjects'] ?? null, $fallback['supporting'] ?? []),
    ];
}

// Helper: calculate exam enrollment fee from fee_structures.exam_fee (plus overdue late charges if due_date passed)
function riit_calculate_exam_fee(PDO $pdo, ?array $course, int $semester): array
{
    $courseId = (int) ($course['id'] ?? 0);
    $code = strtoupper((string) ($course['code'] ?? ''));
    $cfg = riit_lookup_fee_structure($pdo, $courseId, $semester);

    $baseExamFee = ($cfg !== null && (int) ($cfg['exam_fee'] ?? 0) > 0)
        ? (int) $cfg['exam_fee']
        : match ($code) {
            'MCA' => 1200,
            'BBA' => 900,
            'BSC-IT' => 1000,
            default => 1000,
        };

    $dueDate = trim((string) ($cfg['due_date'] ?? ''));
    $todayStr = date('Y-m-d');
    $overdueDays = 0;
    if ($dueDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate) && $todayStr > $dueDate) {
        $dtDue = new DateTimeImmutable($dueDate);
        $dtNow = new DateTimeImmutable($todayStr);
        $overdueDays = max(0, (int) $dtDue->diff($dtNow)->days);
    }
    $latePenalty = $overdueDays * 10;     // ₹10 / day
    $rzpCharge = $overdueDays * 25;       // ₹25 / day
    $totalInr = $baseExamFee + $latePenalty + $rzpCharge;

    $items = [
        ['label' => "KNU Exam Enrollment Fee ({$code} • Sem {$semester})", 'amount' => $baseExamFee],
    ];
    if ($overdueDays > 0) {
        $items[] = ['label' => "Late Penalty ({$overdueDays}d × ₹10/day)", 'amount' => $latePenalty];
        $items[] = ['label' => "Razorpay Platform Charge ({$overdueDays}d × ₹25/day)", 'amount' => $rzpCharge];
    }

    return [
        'base_exam_fee' => $baseExamFee,
        'due_date' => $dueDate,
        'overdue_days' => $overdueDays,
        'late_penalty' => $latePenalty,
        'rzp_charge' => $rzpCharge,
        'total_inr' => $totalInr,
        'total_paise' => $totalInr * 100,
        'items' => $items,
    ];
}

// Helper: find authorized registration record by Permanent Reg No or Roll No
function riit_find_exam_registration(PDO $pdo, string $regInput, array $user, bool $isStudent): array
{
    $regInput = trim($regInput);
    if ($regInput === '') {
        return ['ok' => false, 'error' => 'Please enter your Permanent Registration Number.'];
    }

    $stmt = $pdo->prepare(
        'SELECT r.*, c.code AS course_code, c.name AS course_name, c.department AS course_department,
                c.duration_years, c.total_semesters
         FROM student_registrations r
         LEFT JOIN courses c ON c.id = r.course_id
         WHERE LOWER(r.permanent_reg_no) = LOWER(:q) OR LOWER(r.roll_no) = LOWER(:q)
         LIMIT 1'
    );
    $stmt->execute([':q' => $regInput]);
    $reg = $stmt->fetch();

    if (!$reg) {
        return ['ok' => false, 'error' => 'No registration record found for "' . $regInput . '". Please complete Student Registration first or check your Registration Number.'];
    }

    // Strict student isolation: students can ONLY enroll using their own registration record
    if ($isStudent) {
        $uid = (int) ($user['id'] ?? 0);
        $ownUsername = (string) ($user['username'] ?? '');
        $ownEmail = (string) ($user['email'] ?? '');
        $ownsByUser = ((int) $reg['user_id'] === $uid);
        $ownsByRoll = ($ownUsername !== '' && strcasecmp((string) $reg['roll_no'], $ownUsername) === 0);
        $ownsByEmail = ($ownEmail !== '' && strcasecmp((string) $reg['email'], $ownEmail) === 0);
        if (!$ownsByUser && !$ownsByRoll && !$ownsByEmail) {
            return ['ok' => false, 'error' => 'Access denied: you can only enroll for examination using your own Registration Number.'];
        }
    }

    $course = [
        'id' => (int) ($reg['course_id'] ?? 0),
        'code' => (string) ($reg['course_code'] ?? 'BCA'),
        'name' => (string) ($reg['course_name'] ?? 'Bachelor of Computer Applications'),
        'department' => (string) ($reg['course_department'] ?? 'Computer Applications'),
        'duration_years' => (int) ($reg['duration_years'] ?? 4),
        'total_semesters' => (int) ($reg['total_semesters'] ?? 8),
    ];
    $details = json_decode((string) ($reg['details_json'] ?? '{}'), true);
    if (!is_array($details)) {
        $details = [];
    }
    $docs = json_decode((string) ($reg['documents_json'] ?? '{}'), true);
    if (!is_array($docs)) {
        $docs = [];
    }

    $stuStmt = $pdo->prepare('SELECT id, semester, profile_photo FROM students WHERE LOWER(roll_no) = LOWER(?) LIMIT 1');
    $stuStmt->execute([(string) $reg['roll_no']]);
    $stuRow = $stuStmt->fetch() ?: null;

    // Resolve secure photo & signature URLs via view_upload.php
    $regId = (int) $reg['id'];
    $photoUrl = '';
    if (!empty($docs['profile_photo']['path'])) {
        $photoUrl = 'view_upload.php?type=doc&field=profile_photo&reg_id=' . $regId;
    } elseif ($stuRow && !empty($stuRow['profile_photo'])) {
        $photoUrl = 'view_upload.php?type=student_photo&sid=' . (int) $stuRow['id'];
    }
    $signatureUrl = '';
    if (!empty($docs['doc_signature']['path'])) {
        $signatureUrl = 'view_upload.php?type=doc&field=doc_signature&reg_id=' . $regId;
    }

    $sem = max(1, (int) ($reg['semester'] ?? ($stuRow['semester'] ?? 1)));
    $examSession = riit_exam_session_for_sem($sem);
    $subjects = riit_detect_student_subjects($course, $details);
    $fee = riit_calculate_exam_fee($pdo, $course, $sem);

    $permReg = trim((string) ($reg['permanent_reg_no'] ?? ''));
    if ($permReg === '') {
        $permReg = riit_generate_permanent_reg_no($pdo, $regId);
    }

    // Check existing enrollment for this semester + exam session
    $exStmt = $pdo->prepare(
        'SELECT enrollment_ref, status, payment_status, razorpay_payment_id, abc_id
         FROM exam_enrollments
         WHERE LOWER(permanent_reg_no) = LOWER(?) AND semester = ? AND exam_session = ?
         LIMIT 1'
    );
    $exStmt->execute([$permReg, $sem, $examSession]);
    $existing = $exStmt->fetch() ?: null;

    $presAddress = trim((string) ($reg['address'] ?? ''));
    if ($presAddress === '') {
        $parts = array_filter([
            (string) ($details['pres_street'] ?? ''),
            (string) ($details['pres_city'] ?? ''),
            (string) ($details['pres_district'] ?? ''),
            (string) ($details['pres_state'] ?? ''),
            (string) ($details['pres_pin'] ?? ''),
        ]);
        $presAddress = implode(', ', $parts);
    }

    return [
        'ok' => true,
        'reg' => $reg,
        'details' => $details,
        'student_id' => $stuRow ? (int) $stuRow['id'] : null,
        'course' => $course,
        'semester' => $sem,
        'exam_session' => $examSession,
        'permanent_reg_no' => $permReg,
        'subjects' => $subjects,
        'fee' => $fee,
        'existing' => $existing,
        'photo_url' => $photoUrl,
        'signature_url' => $signatureUrl,
        'address' => $presAddress,
    ];
}

// AJAX Live Lookup Endpoint: exam_enrollment.php?action=lookup&reg=...
if (isset($_GET['action']) && $_GET['action'] === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $res = riit_find_exam_registration($pdo, (string) ($_GET['reg'] ?? ''), $user, $isStudent);
    if (!$res['ok']) {
        echo json_encode(['ok' => false, 'error' => $res['error']], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $reg = $res['reg'];
    $det = $res['details'];
    $subjTotal = count($res['subjects']['major']) + count($res['subjects']['minor']) + count($res['subjects']['supporting']);
    echo json_encode([
        'ok' => true,
        'student_name' => (string) $reg['full_name'],
        'roll_no' => (string) $reg['roll_no'],
        'permanent_reg_no' => $res['permanent_reg_no'],
        'reg_status' => (string) $reg['reg_status'],
        'photo_url' => $res['photo_url'],
        'signature_url' => $res['signature_url'],
        'course_code' => $res['course']['code'],
        'course_name' => $res['course']['name'],
        'department' => $res['course']['department'],
        'duration_years' => $res['course']['duration_years'],
        'total_semesters' => $res['course']['total_semesters'],
        'enrolled_semester' => $res['semester'],
        'semester' => $res['semester'],
        'exam_session' => $res['exam_session'],
        'batch_year' => (string) ($det['batch_year'] ?? ''),
        'admission_type' => (string) ($det['admission_type'] ?? 'Regular'),
        'dob' => (string) ($reg['dob'] ?? ''),
        'gender' => (string) ($reg['gender'] ?? ''),
        'blood_group' => (string) ($det['blood_group'] ?? ''),
        'category' => (string) ($det['category'] ?? ''),
        'email' => (string) ($reg['email'] ?? ''),
        'phone' => (string) ($reg['phone'] ?? ''),
        'father_name' => (string) ($det['father_name'] ?? ''),
        'mother_name' => (string) ($det['mother_name'] ?? ''),
        'guardian_name' => (string) ($reg['guardian_name'] ?? ''),
        'guardian_phone' => (string) ($reg['guardian_phone'] ?? ''),
        'address' => $res['address'],
        'subjects' => $res['subjects'],
        'total_subjects' => $subjTotal,
        'fee' => $res['fee'],
        'existing' => $res['existing'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Staff CSV Export
if ($isStaff && isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_KNU_Exam_Enrollments.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Enrollment Ref', 'Permanent Reg No', 'Roll No', 'Student Name', 'Course', 'Semester', 'Exam Session', 'ABC/APAAR ID', 'Exam Fee (INR)', 'Payment Status', 'Razorpay Payment ID', 'Status', 'Created At']);
    $allCsv = $pdo->query('SELECT * FROM exam_enrollments ORDER BY id DESC')->fetchAll();
    foreach ($allCsv as $row) {
        fputcsv($out, [
            $row['enrollment_ref'], $row['permanent_reg_no'], $row['roll_no'], $row['student_name'],
            $row['course_code'], 'Sem ' . $row['semester'], $row['exam_session'], $row['abc_id'],
            $row['fee_amount'], $row['payment_status'], $row['razorpay_payment_id'], $row['status'], $row['created_at'],
        ]);
    }
    fclose($out);
    exit;
}

$activeOrder = null;

// POST handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please refresh and try again.');
        riit_redirect('exam_enrollment.php');
    }

    $postAction = (string) ($_POST['form_action'] ?? 'enroll');

    // Staff Approve / Reject
    if ($isStaff && in_array($postAction, ['approve', 'reject'], true)) {
        $eid = (int) ($_POST['enrollment_id'] ?? 0);
        $remarks = trim((string) ($_POST['remarks'] ?? ''));
        $newStatus = $postAction === 'approve' ? 'Approved' : 'Rejected';
        if ($eid > 0) {
            $upd = $pdo->prepare(
                'UPDATE exam_enrollments
                 SET status = ?, remarks = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            );
            $upd->execute([$newStatus, $remarks, (string) ($user['full_name'] ?? $user['username']), $eid]);
            riit_flash('success', "Exam enrollment marked as {$newStatus}.");
        }
        riit_redirect('exam_enrollment.php');
    }

    // Student Resume Razorpay Payment for Pending Enrollment
    if ($isStudent && $postAction === 'pay_existing') {
        $eid = (int) ($_POST['enrollment_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM exam_enrollments WHERE id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$eid, $userId]);
        $exRow = $stmt->fetch();
        if (!$exRow) {
            riit_flash('error', 'Exam enrollment record not found.');
            riit_redirect('exam_enrollment.php');
        }
        if ($exRow['payment_status'] === 'Paid') {
            riit_flash('success', 'This exam enrollment fee is already paid!');
            riit_redirect('exam_enrollment.php?slip=' . urlencode((string) $exRow['enrollment_ref']));
        }
        $amountPaise = ((int) $exRow['fee_amount']) * 100;
        $receipt = 'EXM-' . preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $exRow['enrollment_ref'])) . '-' . time();
        $order = riit_razorpay_create_order($amountPaise, $receipt, [
            'enrollment_ref' => (string) $exRow['enrollment_ref'],
            'permanent_reg_no' => (string) $exRow['permanent_reg_no'],
            'abc_id' => (string) $exRow['abc_id'],
            'course' => (string) $exRow['course_code'],
            'semester' => 'Semester ' . (int) $exRow['semester'],
            'payment_type' => 'exam_enrollment',
        ]);
        if (!empty($order['ok'])) {
            $pdo->prepare('UPDATE exam_enrollments SET razorpay_order_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([(string) $order['order_id'], $eid]);
            $_SESSION['riit_exam_order'] = [
                'user_id' => $userId,
                'enrollment_id' => $eid,
                'enrollment_ref' => (string) $exRow['enrollment_ref'],
                'permanent_reg_no' => (string) $exRow['permanent_reg_no'],
                'roll_no' => (string) $exRow['roll_no'],
                'course_code' => (string) $exRow['course_code'],
                'semester' => (int) $exRow['semester'],
                'exam_session' => (string) $exRow['exam_session'],
                'abc_id' => (string) $exRow['abc_id'],
                'order_id' => (string) $order['order_id'],
                'amount_paise' => $amountPaise,
                'amount_inr' => (int) $exRow['fee_amount'],
            ];
            $activeOrder = $_SESSION['riit_exam_order'];
        } else {
            riit_flash('error', (string) ($order['error'] ?? 'Could not connect to Razorpay. Please try again.'));
            riit_redirect('exam_enrollment.php');
        }
    }

    // Student Submit New Exam Enrollment + Trigger Razorpay Checkout
    if ($isStudent && $postAction === 'enroll') {
        $regNoInput = trim((string) ($_POST['permanent_reg_no'] ?? ''));
        $rawAbcId = preg_replace('/[\s-]+/', '', trim((string) ($_POST['abc_id'] ?? '')));
        $declaration = isset($_POST['declaration']) && $_POST['declaration'] === '1';

        if (!preg_match('/^\d{12}$/', (string) $rawAbcId)) {
            riit_flash('error', 'Mandatory KNU Requirement: Please enter a valid 12-digit numeric ABC / APAAR ID.');
            riit_redirect('exam_enrollment.php');
        }
        if (!$declaration) {
            riit_flash('error', 'Please accept the KNU exam enrollment declaration before proceeding to payment.');
            riit_redirect('exam_enrollment.php');
        }

        $lookup = riit_find_exam_registration($pdo, $regNoInput, $user, true);
        if (!$lookup['ok']) {
            riit_flash('error', (string) $lookup['error']);
            riit_redirect('exam_enrollment.php');
        }

        $reg = $lookup['reg'];
        $permReg = (string) $lookup['permanent_reg_no'];
        $sem = (int) $lookup['semester'];
        $examSession = (string) $lookup['exam_session'];
        $course = $lookup['course'];
        $subjects = $lookup['subjects'];
        $fee = $lookup['fee'];

        // Check existing enrollment
        $chkStmt = $pdo->prepare(
            'SELECT * FROM exam_enrollments WHERE LOWER(permanent_reg_no) = LOWER(?) AND semester = ? AND exam_session = ? LIMIT 1'
        );
        $chkStmt->execute([$permReg, $sem, $examSession]);
        $exRow = $chkStmt->fetch() ?: null;

        if ($exRow && $exRow['payment_status'] === 'Paid') {
            riit_flash('success', "You are already enrolled & paid for {$course['code']} Semester {$sem} ({$examSession}).");
            riit_redirect('exam_enrollment.php?slip=' . urlencode((string) $exRow['enrollment_ref']));
        }

        $subjectsJson = json_encode($subjects, JSON_UNESCAPED_UNICODE);
        if ($exRow) {
            $enrollId = (int) $exRow['id'];
            $enrollRef = (string) $exRow['enrollment_ref'];
            $pdo->prepare(
                'UPDATE exam_enrollments
                 SET abc_id = ?, subjects_json = ?, fee_amount = ?, declaration_accepted = 1, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            )->execute([$rawAbcId, $subjectsJson, (int) $fee['total_inr'], $enrollId]);
        } else {
            $tempRef = 'TMP-' . bin2hex(random_bytes(6));
            $ins = $pdo->prepare(
                'INSERT INTO exam_enrollments
                   (enrollment_ref, user_id, student_id, registration_id, permanent_reg_no, roll_no, student_name,
                    course_id, course_code, semester, exam_session, abc_id, subjects_json, fee_amount,
                    payment_status, declaration_accepted, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)'
            );
            $ins->execute([
                $tempRef, $userId, $lookup['student_id'], (int) $reg['id'], $permReg, (string) $reg['roll_no'],
                (string) $reg['full_name'], (int) $course['id'], (string) $course['code'], $sem, $examSession,
                $rawAbcId, $subjectsJson, (int) $fee['total_inr'], 'Unpaid', 'Pending Payment',
            ]);
            $enrollId = (int) $pdo->lastInsertId();
            $enrollRef = riit_generate_exam_ref($pdo, $enrollId);
        }

        // Create Razorpay Order
        $receipt = 'EXM-' . preg_replace('/[^A-Z0-9]/', '', strtoupper($enrollRef)) . '-' . time();
        $order = riit_razorpay_create_order((int) $fee['total_paise'], $receipt, [
            'enrollment_ref' => $enrollRef,
            'permanent_reg_no' => $permReg,
            'abc_id' => $rawAbcId,
            'course' => (string) $course['code'],
            'semester' => 'Semester ' . $sem,
            'exam_session' => $examSession,
            'payment_type' => 'exam_enrollment',
        ]);

        if (!empty($order['ok'])) {
            $pdo->prepare('UPDATE exam_enrollments SET razorpay_order_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([(string) $order['order_id'], $enrollId]);
            $_SESSION['riit_exam_order'] = [
                'user_id' => $userId,
                'enrollment_id' => $enrollId,
                'enrollment_ref' => $enrollRef,
                'permanent_reg_no' => $permReg,
                'roll_no' => (string) $reg['roll_no'],
                'course_code' => (string) $course['code'],
                'semester' => $sem,
                'exam_session' => $examSession,
                'abc_id' => $rawAbcId,
                'order_id' => (string) $order['order_id'],
                'amount_paise' => (int) $fee['total_paise'],
                'amount_inr' => (int) $fee['total_inr'],
            ];
            $activeOrder = $_SESSION['riit_exam_order'];
        } else {
            riit_flash('error', 'Enrollment saved (' . $enrollRef . '), but Razorpay order failed: ' . (string) ($order['error'] ?? 'Please try again.'));
            riit_redirect('exam_enrollment.php');
        }
    }
}

// Fetch printable slip if requested (authorized per role) + full registration photo/signature/details
$slipRow = null;
$slipMeta = null;
$slipRef = trim((string) ($_GET['slip'] ?? ''));
if ($slipRef !== '') {
    if ($isStudent) {
        $st = $pdo->prepare('SELECT * FROM exam_enrollments WHERE enrollment_ref = ? AND user_id = ? LIMIT 1');
        $st->execute([$slipRef, $userId]);
    } else {
        $st = $pdo->prepare('SELECT * FROM exam_enrollments WHERE enrollment_ref = ? LIMIT 1');
        $st->execute([$slipRef]);
    }
    $slipRow = $st->fetch() ?: null;
    if ($slipRow !== null) {
        $sm = riit_find_exam_registration($pdo, (string) $slipRow['permanent_reg_no'], $user, $isStudent);
        if (!empty($sm['ok'])) {
            $slipMeta = $sm;
        }
    }
}

// Fetch list rows
if ($isStudent) {
    $lStmt = $pdo->prepare('SELECT * FROM exam_enrollments WHERE user_id = ? ORDER BY id DESC');
    $lStmt->execute([$userId]);
    $enrollments = $lStmt->fetchAll();
} else {
    $enrollments = $pdo->query('SELECT * FROM exam_enrollments ORDER BY id DESC')->fetchAll();
}

$kpiTotal = count($enrollments);
$kpiPaid = 0;
$kpiApproved = 0;
$kpiPending = 0;
foreach ($enrollments as $er) {
    if ($er['payment_status'] === 'Paid') {
        $kpiPaid++;
    }
    if ($er['status'] === 'Approved') {
        $kpiApproved++;
    } elseif (in_array($er['status'], ['Submitted', 'Pending Payment'], true)) {
        $kpiPending++;
    }
}

$rzpKeyId = riit_razorpay_key_id();
$rzpConfigured = riit_razorpay_configured();

$title = $isStudent ? 'Student Exam Enrollment' : 'Exam Enrollments (KNU)';
$sub = $isStudent
    ? 'Auto-detect subjects by Registration No, mandatory 12-digit ABC/APAAR ID & Razorpay fee payment'
    : 'Review, approve & track Kazi Nazrul University (KNU) ABC-verified exam enrollments';

riit_render_header($title, 'exam_enrollment', $user, $sub);
?>
<style>
  .ex-wrap { display: flex; flex-direction: column; gap: 16px; }
  .ex-wrap .brand-logo-svg, .ex-wrap .knu-logo-img { width: 100%; height: 100%; object-fit: contain; display: block; }
  .ex-notice {
    display: flex; align-items: flex-start; gap: 12px; padding: 14px 18px;
    border-radius: 13px; background: #f0f7f6; border: 1.5px solid #8ec7c0; color: #163d3b;
  }
  .ex-notice-ico {
    width: 34px; height: 34px; border-radius: 10px; background: #205856; color: #fff;
    display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-weight: 800;
  }
  .ex-notice strong { display: block; font-size: 0.88rem; margin-bottom: 2px; color: #163d3b; }
  .ex-notice p { margin: 0; font-size: 0.8rem; line-height: 1.48; color: #205856; }

  .ex-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 13px; }
  .ex-kpi {
    background: #ffffff; border: 1px solid #eceef2; border-radius: 13px; padding: 15px 16px;
    box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);
  }
  .ex-kpi-lbl { font-size: 0.74rem; color: #64748b; font-weight: 500; }
  .ex-kpi-val { font-size: 1.52rem; font-weight: 800; color: #0f172a; margin-top: 4px; letter-spacing: -0.02em; }

  .ex-card {
    background: #ffffff; border: 1px solid #eceef2; border-radius: 16px;
    padding: 20px 22px; box-shadow: 0 2px 12px rgba(15, 23, 42, 0.04);
  }
  .ex-card-title { margin: 0 0 4px; font-size: 1.05rem; font-weight: 800; color: #163d3b; }
  .ex-card-sub { margin: 0 0 16px; font-size: 0.8rem; color: #64748b; }

  .ex-step {
    border: 1.5px solid #dce6e5; border-radius: 13px; padding: 15px 17px;
    background: #f4f8f7; margin-bottom: 14px;
  }
  .ex-step-hd { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
  .ex-snum {
    width: 27px; height: 27px; border-radius: 50%; background: #205856; color: #fff;
    font-size: 0.78rem; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
  }
  .ex-step-hd strong { font-size: 0.9rem; color: #163d3b; }
  .ex-row-inline { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
  .ex-input {
    flex: 1; min-width: 220px; height: 42px; padding: 0 13px; border-radius: 10px;
    border: 1.5px solid #cddbd9; background: #fff; font-family: inherit; font-size: 0.92rem;
    font-weight: 700; color: #132625; outline: 0;
  }
  .ex-input:focus { border-color: #205856; box-shadow: 0 0 0 3px rgba(32, 88, 86, 0.1); }
  .ex-btn-pri {
    height: 42px; padding: 0 18px; border-radius: 10px; border: 0; background: #205856;
    color: #fff; font-family: inherit; font-size: 0.85rem; font-weight: 700; cursor: pointer;
    display: inline-flex; align-items: center; justify-content: center; gap: 7px; text-decoration: none;
    box-shadow: 0 4px 12px rgba(32, 88, 86, 0.22); transition: background 0.14s ease;
  }
  .ex-btn-pri:hover { background: #163d3b; }
  .ex-btn-pri:disabled { background: #cbd5e1; color: #64748b; box-shadow: none; cursor: not-allowed; }
  .ex-btn-out {
    height: 36px; padding: 0 13px; border-radius: 9px; border: 1px solid #cddbd9;
    background: #fff; color: #163d3b; font-family: inherit; font-size: 0.79rem; font-weight: 600;
    cursor: pointer; display: inline-flex; align-items: center; gap: 6px; text-decoration: none;
  }
  .ex-btn-out:hover { border-color: #205856; background: #fef2f2; color: #205856; }

  .ex-id-banner {
    display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap;
    background: #ffffff; border: 1.5px solid #dce6e5; border-radius: 13px; padding: 14px 16px; margin-bottom: 12px;
  }
  .ex-id-left { display: flex; align-items: center; gap: 14px; min-width: 0; }
  .ex-photo-box {
    width: 88px; height: 106px; border-radius: 11px; border: 2px solid #205856; background: #f0f7f6;
    overflow: hidden; flex-shrink: 0; display: flex; align-items: center; justify-content: center;
    font-size: 1.8rem; font-weight: 800; color: #205856;
  }
  .ex-photo-box img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .ex-sig-wrap { text-align: center; flex-shrink: 0; }
  .ex-sig-box {
    width: 168px; height: 60px; border-radius: 10px; border: 1.5px dashed #b91c1c; background: #f4f8f7;
    display: flex; align-items: center; justify-content: center; overflow: hidden; padding: 4px;
    font-size: 0.72rem; color: #94a3b8;
  }
  .ex-sig-box img { max-width: 100%; max-height: 100%; object-fit: contain; display: block; }
  .ex-sig-lbl { font-size: 0.67rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #205856; margin-top: 4px; }
  .ex-sec-lbl {
    font-size: 0.72rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em;
    color: #205856; margin: 10px 0 6px;
  }
  .ex-profile-grid {
    display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-bottom: 10px;
  }
  .ex-kv {
    background: #ffffff; border: 1px solid #dce6e5; border-radius: 10px; padding: 10px 12px;
  }
  .ex-kv span { display: block; font-size: 0.69rem; text-transform: uppercase; letter-spacing: 0.04em; color: #64748b; font-weight: 700; }
  .ex-kv strong { display: block; font-size: 0.88rem; color: #0f172a; margin-top: 2px; }

  .ex-subj-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-bottom: 12px; }
  .ex-subj-box {
    background: #fff; border: 1px solid #dce6e5; border-radius: 11px; padding: 12px;
  }
  .ex-subj-box h4 {
    margin: 0 0 8px; font-size: 0.74rem; text-transform: uppercase; letter-spacing: 0.04em;
    color: #205856; display: flex; justify-content: space-between;
  }
  .ex-chip {
    display: inline-block; padding: 4px 9px; margin: 0 4px 5px 0; border-radius: 999px;
    background: #f0f7f6; border: 1px solid #b8ddd9; color: #163d3b; font-size: 0.74rem; font-weight: 600;
  }
  .ex-chip-minor { background: #f8fafc; border-color: #cbd5e1; color: #334155; }
  .ex-chip-sup { background: #f0fdf4; border-color: #bbf7d0; color: #166534; }

  .ex-fee-box {
    background: #fff; border: 1.5px solid #205856; border-radius: 12px; padding: 13px 16px;
  }
  .ex-fee-row {
    display: flex; justify-content: space-between; padding: 4px 0; font-size: 0.82rem;
    color: #334155; border-bottom: 1px dashed #dce6e5;
  }
  .ex-fee-tot {
    display: flex; justify-content: space-between; align-items: baseline;
    padding-top: 8px; margin-top: 6px; font-weight: 800; color: #163d3b;
  }
  .ex-fee-tot span:last-child { font-size: 1.32rem; color: #205856; }

  .ex-abc-meta {
    display: flex; justify-content: space-between; align-items: center; margin-top: 7px;
    font-size: 0.76rem; color: #64748b; flex-wrap: wrap; gap: 6px;
  }
  .ex-abc-count { font-weight: 800; color: #b91c1c; }
  .ex-abc-count.is-ok { color: #15803d; }

  .ex-msg { padding: 10px 13px; border-radius: 10px; font-size: 0.82rem; font-weight: 600; margin-top: 10px; }
  .ex-msg-err { background: #f0f7f6; border: 1px solid #8ec7c0; color: #276a68; }
  .ex-msg-ok { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }

  .ex-tabs { display: inline-flex; gap: 2px; background: #f3f4f6; padding: 3px; border-radius: 10px; }
  .ex-tab {
    border: 0; background: transparent; padding: 5px 12px; border-radius: 7px;
    font-family: inherit; font-size: 0.77rem; font-weight: 600; color: #64748b; cursor: pointer;
  }
  .ex-tab.is-active { background: #fff; color: #0f172a; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08); }
  .ex-pill {
    display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px;
    border-radius: 999px; font-size: 0.7rem; font-weight: 700; white-space: nowrap;
  }
  .ex-pill-ok { background: #dcfce7; color: #166534; }
  .ex-pill-pen { background: #fef3c7; color: #92400e; }
  .ex-pill-red { background: #dff3f0; color: #276a68; }
  .ex-pill-blue { background: #dbeafe; color: #1e40af; }

  @media (max-width: 900px) {
    .ex-kpi-grid { grid-template-columns: repeat(2, 1fr); }
    .ex-profile-grid, .ex-subj-grid { grid-template-columns: 1fr; }
  }
  @media print {
    .sidebar, .topbar, .app-footer, .no-print, .flash { display: none !important; }
    .main-area, .content { margin: 0 !important; padding: 0 !important; background: #fff !important; }
  }
</style>

<div class="ex-wrap">
  <?php if ($slipRow !== null):
    $slipSubj = json_decode((string) ($slipRow['subjects_json'] ?? '{}'), true);
    if (!is_array($slipSubj)) {
        $slipSubj = ['major' => [], 'minor' => [], 'supporting' => []];
    }
    $slipReg = $slipMeta['reg'] ?? [];
    $slipDet = $slipMeta['details'] ?? [];
    $slipPhoto = (string) ($slipMeta['photo_url'] ?? '');
    $slipSig = (string) ($slipMeta['signature_url'] ?? '');
    $slipAddr = (string) ($slipMeta['address'] ?? '');
    $slipInitials = strtoupper(substr((string) $slipRow['student_name'], 0, 1));
  ?>
    <section class="ex-card" style="border:2px solid #205856;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;border-bottom:2px solid #205856;padding-bottom:12px;margin-bottom:14px;">
        <div style="display:flex;align-items:center;gap:12px;">
          <div style="width:46px;height:46px;border-radius:10px;border:1px solid #dce6e5;overflow:hidden;background:#fff;"><?= riit_logo_markup() ?></div>
          <div style="width:46px;height:46px;border-radius:10px;border:1px solid #dce6e5;overflow:hidden;background:#fff;padding:2px;"><?= riit_knu_logo_markup() ?></div>
          <div>
            <div style="font-weight:800;font-size:1.05rem;color:#163d3b;"><?= e(RIIT_FULL_NAME) ?></div>
            <div style="font-size:0.77rem;color:#64748b;">Official KNU Examination Enrollment &amp; Payment Acknowledgement Slip</div>
          </div>
        </div>
        <span class="ex-pill <?= $slipRow['status'] === 'Approved' ? 'ex-pill-ok' : ($slipRow['status'] === 'Rejected' ? 'ex-pill-red' : 'ex-pill-blue') ?>"><?= e($slipRow['status']) ?></span>
      </div>

      <!-- Candidate Photo + Identity Strip on Slip -->
      <div class="ex-id-banner" style="background:#f4f8f7;">
        <div class="ex-id-left">
          <div class="ex-photo-box">
            <?php if ($slipPhoto !== ''): ?>
              <img src="<?= e($slipPhoto) ?>" alt="Candidate Photo">
            <?php else: ?>
              <?= e($slipInitials) ?>
            <?php endif; ?>
          </div>
          <div>
            <div style="font-size:1.12rem;font-weight:800;color:#163d3b;"><?= e($slipRow['student_name']) ?></div>
            <div style="font-size:0.8rem;color:#334155;margin-top:2px;">Perm. Reg No: <strong><?= e($slipRow['permanent_reg_no']) ?></strong> &bull; Roll: <strong><?= e($slipRow['roll_no']) ?></strong></div>
            <div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;">
              <span class="ex-pill ex-pill-red">Exam: Semester <?= e((string) $slipRow['semester']) ?> (<?= e($slipRow['exam_session']) ?>)</span>
              <span class="ex-pill ex-pill-blue"><?= e($slipRow['course_code']) ?></span>
              <span class="ex-pill ex-pill-ok">ABC: <?= e($slipRow['abc_id']) ?></span>
            </div>
          </div>
        </div>
        <div class="ex-sig-wrap">
          <div class="ex-sig-box">
            <?php if ($slipSig !== ''): ?>
              <img src="<?= e($slipSig) ?>" alt="Candidate Signature">
            <?php else: ?>
              Signature not uploaded
            <?php endif; ?>
          </div>
          <div class="ex-sig-lbl">Candidate Signature</div>
        </div>
      </div>

      <div class="table-wrap">
        <table>
          <tbody>
            <tr><th style="width:30%;">Enrollment Reference</th><td><code><?= e($slipRow['enrollment_ref']) ?></code></td></tr>
            <tr><th>Enrolled Program &amp; Course</th><td><strong><?= e($slipMeta['course']['name'] ?? $slipRow['course_code']) ?></strong> (<?= e($slipRow['course_code']) ?>, <?= e((string) ($slipMeta['course']['duration_years'] ?? 4)) ?> Yrs / <?= e((string) ($slipMeta['course']['total_semesters'] ?? 8)) ?> Sems)</td></tr>
            <tr><th>Examination Semester &amp; Session</th><td><strong>Semester <?= e((string) $slipRow['semester']) ?></strong> &bull; <?= e($slipRow['exam_session']) ?> Examination</td></tr>
            <tr><th>Batch / Admission Type</th><td><?= e((string) ($slipDet['batch_year'] ?? 'N/A')) ?> &bull; <?= e((string) ($slipDet['admission_type'] ?? 'Regular')) ?></td></tr>
            <tr><th>ABC / APAAR ID (KNU Mandatory)</th><td><strong style="color:#205856;letter-spacing:0.08em;"><?= e($slipRow['abc_id']) ?></strong></td></tr>
            <tr><th>DOB / Gender / Category / Blood</th><td><?= e((string) ($slipReg['dob'] ?? 'N/A')) ?> &bull; <?= e((string) ($slipReg['gender'] ?? 'N/A')) ?> &bull; <?= e((string) ($slipDet['category'] ?? 'N/A')) ?> &bull; <?= e((string) ($slipDet['blood_group'] ?? 'N/A')) ?></td></tr>
            <tr><th>Parents / Guardian</th><td>Father: <?= e((string) ($slipDet['father_name'] ?? 'N/A')) ?> &bull; Mother: <?= e((string) ($slipDet['mother_name'] ?? 'N/A')) ?> &bull; Guardian: <?= e((string) ($slipReg['guardian_name'] ?? 'N/A')) ?> (<?= e((string) ($slipReg['guardian_phone'] ?? '')) ?>)</td></tr>
            <tr><th>Contact / Address</th><td><?= e((string) ($slipReg['email'] ?? '')) ?> &bull; <?= e((string) ($slipReg['phone'] ?? '')) ?><?= $slipAddr !== '' ? (' &bull; ' . e($slipAddr)) : '' ?></td></tr>
            <tr>
              <th>Auto-Detected Subjects</th>
              <td>
                <div style="margin-bottom:4px;"><strong>Major:</strong> <?= e(implode(', ', $slipSubj['major'] ?? [])) ?></div>
                <div style="margin-bottom:4px;"><strong>Minor:</strong> <?= e(implode(', ', $slipSubj['minor'] ?? [])) ?></div>
                <div><strong>Supporting / AECC:</strong> <?= e(implode(', ', $slipSubj['supporting'] ?? [])) ?></div>
              </td>
            </tr>
            <tr><th>Examination Fee Paid</th><td><strong style="color:#15803d;">&#8377;<?= e(number_format((int) $slipRow['fee_amount'])) ?> INR</strong> (<?= e($slipRow['payment_status']) ?>)</td></tr>
            <tr><th>Razorpay Payment ID</th><td><code><?= e($slipRow['razorpay_payment_id'] !== '' ? $slipRow['razorpay_payment_id'] : 'Pending') ?></code></td></tr>
            <tr><th>Submitted On</th><td><?= e(date('d M Y, h:i A', strtotime((string) $slipRow['created_at']))) ?></td></tr>
          </tbody>
        </table>
      </div>
      <div class="actions-row no-print" style="margin-top:14px;justify-content:flex-end;">
        <a href="exam_enrollment.php" class="ex-btn-out">Close Slip</a>
        <button type="button" onclick="window.print();" class="ex-btn-pri">Print Exam Slip</button>
      </div>
    </section>
  <?php endif; ?>

  <?php if ($activeOrder !== null && $rzpConfigured && $isStudent): ?>
    <section class="ex-card no-print" style="border:2px solid #205856;background:#f4f8f7;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div>
          <div style="font-size:0.72rem;font-weight:700;text-transform:uppercase;color:#205856;">Ready for Razorpay Exam Fee Checkout</div>
          <div style="font-size:1.08rem;font-weight:800;color:#163d3b;">
            <?= e($activeOrder['enrollment_ref']) ?> &bull; <?= e($activeOrder['course_code']) ?> Sem <?= e((string) $activeOrder['semester']) ?> &mdash; &#8377;<?= e(number_format((int) $activeOrder['amount_inr'])) ?>
          </div>
          <div style="font-size:0.77rem;color:#64748b;">ABC ID Verified: <strong><?= e($activeOrder['abc_id']) ?></strong></div>
        </div>
        <button type="button" id="rzpExamLaunchBtn" class="ex-btn-pri">Pay Exam Fee via Razorpay &rarr;</button>
      </div>
    </section>
    <form id="rzpExamVerifyForm" method="post" action="razorpay_exam_verify.php" style="display:none;">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="razorpay_order_id" id="rzp_exam_order_id">
      <input type="hidden" name="razorpay_payment_id" id="rzp_exam_payment_id">
      <input type="hidden" name="razorpay_signature" id="rzp_exam_signature">
    </form>
    <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
    <script>
    (function () {
      var btn = document.getElementById('rzpExamLaunchBtn');
      if (typeof Razorpay === 'undefined') return;
      var rzp = new Razorpay({
        key: <?= json_encode($rzpKeyId) ?>,
        amount: <?= (int) $activeOrder['amount_paise'] ?>,
        currency: 'INR',
        name: <?= json_encode(RIIT_FULL_NAME) ?>,
        description: <?= json_encode('KNU Exam Enrollment — ' . $activeOrder['course_code'] . ' Sem ' . $activeOrder['semester']) ?>,
        order_id: <?= json_encode($activeOrder['order_id']) ?>,
        prefill: {
          name: <?= json_encode((string) ($user['full_name'] ?? '')) ?>,
          email: <?= json_encode((string) ($user['email'] ?? '')) ?>
        },
        theme: { color: '#205856' },
        handler: function (resp) {
          document.getElementById('rzp_exam_order_id').value = resp.razorpay_order_id;
          document.getElementById('rzp_exam_payment_id').value = resp.razorpay_payment_id;
          document.getElementById('rzp_exam_signature').value = resp.razorpay_signature;
          document.getElementById('rzpExamVerifyForm').submit();
        }
      });
      if (btn) btn.addEventListener('click', function () { rzp.open(); });
      setTimeout(function () { rzp.open(); }, 300);
    })();
    </script>
  <?php endif; ?>

  <!-- Official KNU Mandatory Notice Banner -->
  <div class="ex-notice no-print">
    <div class="ex-notice-ico">!</div>
    <div>
      <strong>Kazi Nazrul University (KNU) Notice &mdash; Mandatory ABC / APAAR ID</strong>
      <p>As per the official Kazi Nazrul University notice, every student must enter a valid <strong>12-digit ABC (Academic Bank of Credits) / APAAR ID</strong> during Examination Enrollment. Your subjects (Major, Minor &amp; Supporting) will be auto-detected from your Permanent Registration Number, and exam enrollment is confirmed upon Razorpay payment verification.</p>
    </div>
  </div>

  <?php if ($isStudent): ?>
    <!-- STUDENT MANUAL EXAM ENROLLMENT FORM -->
    <section class="ex-card no-print">
      <h2 class="ex-card-title">Examination Enrollment Form</h2>
      <p class="ex-card-sub">Step 1: Enter your Registration Number manually to auto-detect your subjects &amp; exam fee. Step 2: Provide your mandatory 12-digit ABC/APAAR ID &amp; pay via Razorpay.</p>

      <form method="post" action="exam_enrollment.php" id="exEnrollForm" autocomplete="off">
        <?= riit_csrf_field() ?>
        <input type="hidden" name="form_action" value="enroll">

        <!-- Step 1: Registration Number Lookup (NO Auto-Fill) -->
        <div class="ex-step">
          <div class="ex-step-hd">
            <span class="ex-snum">1</span>
            <strong>Enter Your Permanent Registration Number (or Roll Number)</strong>
          </div>
          <div class="ex-row-inline">
            <input id="exRegInput" name="permanent_reg_no" type="text" class="ex-input" value="" placeholder="e.g. RIIT/REG/2026/00001" autocomplete="off" required>
            <button type="button" id="exLookupBtn" class="ex-btn-pri">Verify &amp; Detect Subjects</button>
          </div>
          <div id="exLookupMsg"></div>
        </div>

        <!-- Step 2: Auto-Detected Student Info, Photo, Signature, Subjects & Exam Fee -->
        <div class="ex-step" id="exDetectedWrap" style="display:none;">
          <div class="ex-step-hd">
            <span class="ex-snum">2</span>
            <strong>Auto-Detected Candidate Photo, Signature, Full Details &amp; Enrolled Subjects</strong>
          </div>
          <div id="exIdentityBanner"></div>
          <div class="ex-sec-lbl">Enrolled Course &amp; Examination Semester Details</div>
          <div class="ex-profile-grid" id="exProfileGrid"></div>
          <div class="ex-sec-lbl">Personal, Parent &amp; Contact Details</div>
          <div class="ex-profile-grid" id="exPersonalGrid"></div>
          <div class="ex-sec-lbl" id="exSubjHeading">Auto-Detected Enrolled Subjects</div>
          <div class="ex-subj-grid" id="exSubjGrid"></div>
          <div class="ex-fee-box" id="exFeeBox"></div>
        </div>

        <!-- Step 3: Mandatory 12-Digit ABC / APAAR ID (KNU Notice) -->
        <div class="ex-step" id="exAbcWrap" style="display:none;">
          <div class="ex-step-hd">
            <span class="ex-snum">3</span>
            <strong>Mandatory ABC / APAAR ID <span style="color:#b91c1c;">* (KNU Notice Required)</span></strong>
          </div>
          <input id="exAbcInput" name="abc_id" type="text" inputmode="numeric" maxlength="12" pattern="\d{12}" class="ex-input" style="width:100%;letter-spacing:0.14em;" value="" placeholder="Enter 12-digit ABC / APAAR ID (e.g. 123456789012)" autocomplete="off" required>
          <div class="ex-abc-meta">
            <span>Only exact 12 numeric digits accepted (as per DigiLocker / <code>abc.gov.in</code> &amp; KNU Notice).</span>
            <span id="exAbcCount" class="ex-abc-count">0 / 12 digits</span>
          </div>
        </div>

        <!-- Step 4: Declaration & Razorpay Payment Button -->
        <div class="ex-step" id="exSubmitWrap" style="display:none;">
          <div class="ex-step-hd">
            <span class="ex-snum">4</span>
            <strong>Declaration &amp; Razorpay Exam Fee Payment</strong>
          </div>
          <label style="display:flex;align-items:flex-start;gap:9px;font-size:0.82rem;color:#334155;cursor:pointer;margin-bottom:14px;">
            <input type="checkbox" name="declaration" id="exDeclChk" value="1" style="width:16px;height:16px;margin-top:2px;accent-color:#205856;" required>
            <span>I confirm that my auto-detected subjects and my <strong>12-digit ABC / APAAR ID</strong> are accurate as per Kazi Nazrul University (KNU) examination notice. I agree to proceed with online exam fee payment via Razorpay.</span>
          </label>
          <button type="submit" id="exSubmitBtn" class="ex-btn-pri" style="width:100%;height:46px;font-size:0.95rem;" disabled>Proceed to Exam Fee Payment &rarr;</button>
        </div>
      </form>
    </section>
  <?php else: ?>
    <!-- STAFF KPI STRIP -->
    <section class="ex-kpi-grid no-print">
      <article class="ex-kpi"><div class="ex-kpi-lbl">Total Exam Enrollments</div><div class="ex-kpi-val"><?= e((string) $kpiTotal) ?></div></article>
      <article class="ex-kpi"><div class="ex-kpi-lbl">Paid via Razorpay</div><div class="ex-kpi-val" style="color:#15803d;"><?= e((string) $kpiPaid) ?></div></article>
      <article class="ex-kpi"><div class="ex-kpi-lbl">Approved (KNU Verified)</div><div class="ex-kpi-val" style="color:#1e40af;"><?= e((string) $kpiApproved) ?></div></article>
      <article class="ex-kpi"><div class="ex-kpi-lbl">Pending Review / Payment</div><div class="ex-kpi-val" style="color:#b45309;"><?= e((string) $kpiPending) ?></div></article>
    </section>
  <?php endif; ?>

  <!-- Enrollments Table (Own for Student, All for Staff) -->
  <section class="ex-card no-print">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
      <div>
        <h3 class="ex-card-title" style="margin:0;"><?= $isStudent ? 'My Exam Enrollments' : 'All KNU Exam Enrollments' ?></h3>
        <div style="font-size:0.77rem;color:#64748b;">Verified ABC/APAAR ID &amp; Razorpay payment status</div>
      </div>
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
        <?php if ($isStaff): ?>
          <div class="ex-tabs">
            <button type="button" class="ex-tab js-ex-tab is-active" data-st="all">All</button>
            <button type="button" class="ex-tab js-ex-tab" data-st="Submitted">Submitted</button>
            <button type="button" class="ex-tab js-ex-tab" data-st="Approved">Approved</button>
            <button type="button" class="ex-tab js-ex-tab" data-st="Pending Payment">Unpaid</button>
            <button type="button" class="ex-tab js-ex-tab" data-st="Rejected">Rejected</button>
          </div>
          <input type="search" id="exSearch" class="ex-input" style="height:34px;min-width:190px;font-size:0.8rem;font-weight:500;" placeholder="Search name, reg, ABC ID...">
          <a href="exam_enrollment.php?export=csv" class="ex-btn-out">&#8681; Export CSV</a>
        <?php endif; ?>
      </div>
    </div>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Ref</th>
            <th>Student / Reg No</th>
            <th>Course / Sem</th>
            <th>ABC / APAAR ID</th>
            <th>Fee</th>
            <th>Payment</th>
            <th>Status</th>
            <th style="text-align:right;">Action</th>
          </tr>
        </thead>
        <tbody id="exTableBody">
          <?php if (empty($enrollments)): ?>
            <tr><td colspan="8" class="empty-state" style="text-align:center;padding:24px;">No exam enrollments submitted yet.</td></tr>
          <?php else: ?>
            <?php foreach ($enrollments as $er):
              $stCls = match ((string) $er['status']) {
                  'Approved' => 'ex-pill-ok',
                  'Submitted' => 'ex-pill-blue',
                  'Rejected' => 'ex-pill-red',
                  default => 'ex-pill-pen',
              };
              $blob = strtolower($er['enrollment_ref'] . ' ' . $er['student_name'] . ' ' . $er['permanent_reg_no'] . ' ' . $er['roll_no'] . ' ' . $er['abc_id'] . ' ' . $er['course_code']);
            ?>
              <tr data-st="<?= e((string) $er['status']) ?>" data-search="<?= e($blob) ?>">
                <td><strong><?= e($er['enrollment_ref']) ?></strong></td>
                <td>
                  <strong><?= e($er['student_name']) ?></strong>
                  <div style="font-size:0.72rem;color:#64748b;"><?= e($er['permanent_reg_no']) ?></div>
                </td>
                <td><?= e($er['course_code']) ?> &bull; Sem <?= e((string) $er['semester']) ?><div style="font-size:0.71rem;color:#64748b;"><?= e($er['exam_session']) ?></div></td>
                <td><code style="font-weight:700;color:#205856;"><?= e($er['abc_id']) ?></code></td>
                <td><strong>&#8377;<?= e(number_format((int) $er['fee_amount'])) ?></strong></td>
                <td><span class="ex-pill <?= $er['payment_status'] === 'Paid' ? 'ex-pill-ok' : 'ex-pill-pen' ?>"><?= e($er['payment_status']) ?></span></td>
                <td><span class="ex-pill <?= e($stCls) ?>"><?= e($er['status']) ?></span></td>
                <td style="text-align:right;white-space:nowrap;">
                  <a href="exam_enrollment.php?slip=<?= e(urlencode((string) $er['enrollment_ref'])) ?>" class="ex-btn-out" style="height:29px;padding:0 9px;font-size:0.72rem;">Slip</a>
                  <?php if ($isStudent && $er['payment_status'] !== 'Paid'): ?>
                    <form method="post" action="exam_enrollment.php" style="display:inline;">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="form_action" value="pay_existing">
                      <input type="hidden" name="enrollment_id" value="<?= e((string) $er['id']) ?>">
                      <button type="submit" class="ex-btn-pri" style="height:29px;padding:0 10px;font-size:0.72rem;">Pay Now</button>
                    </form>
                  <?php endif; ?>
                  <?php if ($isStaff && $er['status'] !== 'Approved'): ?>
                    <form method="post" action="exam_enrollment.php" style="display:inline;">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="form_action" value="approve">
                      <input type="hidden" name="enrollment_id" value="<?= e((string) $er['id']) ?>">
                      <button type="submit" class="ex-btn-pri" style="height:29px;padding:0 9px;font-size:0.72rem;background:#15803d;">Approve</button>
                    </form>
                  <?php endif; ?>
                  <?php if ($isStaff && $er['status'] !== 'Rejected' && $er['status'] !== 'Approved'): ?>
                    <form method="post" action="exam_enrollment.php" style="display:inline;">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="form_action" value="reject">
                      <input type="hidden" name="enrollment_id" value="<?= e((string) $er['id']) ?>">
                      <button type="submit" class="ex-btn-out" style="height:29px;padding:0 9px;font-size:0.72rem;color:#b91c1c;border-color:#8ec7c0;">Reject</button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<script>
(function () {
  // Student live Registration lookup + Subject detection + ABC ID validation
  var regInput = document.getElementById('exRegInput');
  var lookupBtn = document.getElementById('exLookupBtn');
  var lookupMsg = document.getElementById('exLookupMsg');
  var detectedWrap = document.getElementById('exDetectedWrap');
  var abcWrap = document.getElementById('exAbcWrap');
  var submitWrap = document.getElementById('exSubmitWrap');
  var idBanner = document.getElementById('exIdentityBanner');
  var profileGrid = document.getElementById('exProfileGrid');
  var personalGrid = document.getElementById('exPersonalGrid');
  var subjHeading = document.getElementById('exSubjHeading');
  var subjGrid = document.getElementById('exSubjGrid');
  var feeBox = document.getElementById('exFeeBox');
  var abcInput = document.getElementById('exAbcInput');
  var abcCount = document.getElementById('exAbcCount');
  var declChk = document.getElementById('exDeclChk');
  var submitBtn = document.getElementById('exSubmitBtn');
  var loadedData = null;

  function inr(n) { return '₹' + (Number(n) || 0).toLocaleString('en-IN'); }
  function esc(s) {
    var d = document.createElement('div');
    d.textContent = String(s == null ? '' : s);
    return d.innerHTML;
  }

  function updateSubmitState() {
    if (!submitBtn || !abcInput || !declChk) return;
    var abcOk = /^\d{12}$/.test(abcInput.value || '');
    if (abcCount) {
      abcCount.textContent = (abcInput.value || '').length + ' / 12 digits' + (abcOk ? ' ✓' : '');
      abcCount.className = 'ex-abc-count' + (abcOk ? ' is-ok' : '');
    }
    var alreadyPaid = loadedData && loadedData.existing && loadedData.existing.payment_status === 'Paid';
    submitBtn.disabled = !loadedData || alreadyPaid || !abcOk || !declChk.checked;
    if (alreadyPaid) {
      submitBtn.textContent = '✓ Already Enrolled & Paid (' + loadedData.existing.enrollment_ref + ')';
    } else if (loadedData && loadedData.fee) {
      submitBtn.textContent = 'Proceed to Exam Fee Payment (' + inr(loadedData.fee.total_inr) + ') →';
    }
  }

  function runLookup() {
    if (!regInput || !lookupMsg) return;
    var q = (regInput.value || '').trim();
    if (!q) {
      lookupMsg.innerHTML = '<div class="ex-msg ex-msg-err">Please enter your Permanent Registration Number first.</div>';
      return;
    }
    lookupBtn.disabled = true;
    lookupBtn.textContent = 'Detecting...';
    lookupMsg.innerHTML = '';

    fetch('exam_enrollment.php?action=lookup&reg=' + encodeURIComponent(q), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        lookupBtn.disabled = false;
        lookupBtn.textContent = 'Verify & Detect Subjects';
        if (!data || !data.ok) {
          loadedData = null;
          detectedWrap.style.display = 'none';
          abcWrap.style.display = 'none';
          submitWrap.style.display = 'none';
          lookupMsg.innerHTML = '<div class="ex-msg ex-msg-err">' + esc((data && data.error) || 'Could not find registration record.') + '</div>';
          updateSubmitState();
          return;
        }
        loadedData = data;
        var ex = data.existing;
        if (ex && ex.payment_status === 'Paid') {
          lookupMsg.innerHTML = '<div class="ex-msg ex-msg-ok">Verified! Already enrolled &amp; paid for ' + esc(data.course_code) + ' Sem ' + esc(data.semester) + ' (Ref: ' + esc(ex.enrollment_ref) + '). <a href="exam_enrollment.php?slip=' + encodeURIComponent(ex.enrollment_ref) + '" style="font-weight:800;color:#14532d;">Open Slip &rarr;</a></div>';
        } else {
          lookupMsg.innerHTML = '<div class="ex-msg ex-msg-ok">Registration verified! Subjects &amp; exam fee auto-detected below. Enter your mandatory 12-digit ABC/APAAR ID to continue.</div>';
        }

        var initials = (data.student_name || 'S').trim().charAt(0).toUpperCase();
        var photoHtml = data.photo_url
          ? '<img src="' + esc(data.photo_url) + '" alt="Candidate Profile Photo">'
          : esc(initials);
        var sigHtml = data.signature_url
          ? '<img src="' + esc(data.signature_url) + '" alt="Candidate Signature">'
          : 'No signature uploaded';

        if (idBanner) {
          idBanner.innerHTML =
            '<div class="ex-id-banner">' +
              '<div class="ex-id-left">' +
                '<div class="ex-photo-box">' + photoHtml + '</div>' +
                '<div>' +
                  '<div style="font-size:1.12rem;font-weight:800;color:#163d3b;">' + esc(data.student_name) + '</div>' +
                  '<div style="font-size:0.8rem;color:#334155;margin-top:2px;">Perm. Reg No: <strong>' + esc(data.permanent_reg_no) + '</strong> &bull; Roll: <strong>' + esc(data.roll_no) + '</strong></div>' +
                  '<div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;">' +
                    '<span class="ex-pill ex-pill-red">Exam Semester: Sem ' + esc(data.semester) + ' (' + esc(data.exam_session) + ')</span>' +
                    '<span class="ex-pill ex-pill-blue">Enrolled: ' + esc(data.course_code) + ' &bull; Sem ' + esc(data.enrolled_semester) + '</span>' +
                    '<span class="ex-pill ex-pill-ok">' + esc(data.reg_status || 'Registered') + '</span>' +
                  '</div>' +
                '</div>' +
              '</div>' +
              '<div class="ex-sig-wrap">' +
                '<div class="ex-sig-box">' + sigHtml + '</div>' +
                '<div class="ex-sig-lbl">Candidate Signature</div>' +
              '</div>' +
            '</div>';
        }

        profileGrid.innerHTML =
          '<div class="ex-kv"><span>Enrolled Program / Course</span><strong>' + esc(data.course_name) + ' (' + esc(data.course_code) + ')</strong></div>' +
          '<div class="ex-kv"><span>Department &amp; Duration</span><strong>' + esc(data.department || 'N/A') + ' &bull; ' + esc(data.duration_years) + ' Yr / ' + esc(data.total_semesters) + ' Sem</strong></div>' +
          '<div class="ex-kv"><span>Examination Semester</span><strong>Semester ' + esc(data.semester) + ' &bull; ' + esc(data.exam_session) + '</strong></div>' +
          '<div class="ex-kv"><span>Course Enrolled Semester</span><strong>Semester ' + esc(data.enrolled_semester) + ' of ' + esc(data.total_semesters) + '</strong></div>' +
          '<div class="ex-kv"><span>Batch / Academic Session</span><strong>' + esc(data.batch_year || 'N/A') + '</strong></div>' +
          '<div class="ex-kv"><span>Admission Type &amp; Status</span><strong>' + esc(data.admission_type || 'Regular') + ' &bull; ' + esc(data.reg_status || 'Verified') + '</strong></div>';

        if (personalGrid) {
          personalGrid.innerHTML =
            '<div class="ex-kv"><span>Date of Birth / Gender</span><strong>' + esc(data.dob || 'N/A') + ' &bull; ' + esc(data.gender || 'N/A') + '</strong></div>' +
            '<div class="ex-kv"><span>Category / Blood Group</span><strong>' + esc(data.category || 'N/A') + ' &bull; ' + esc(data.blood_group || 'N/A') + '</strong></div>' +
            '<div class="ex-kv"><span>Email &amp; Mobile</span><strong>' + esc(data.email || 'N/A') + ' &bull; ' + esc(data.phone || 'N/A') + '</strong></div>' +
            '<div class="ex-kv"><span>Father\'s Name</span><strong>' + esc(data.father_name || 'N/A') + '</strong></div>' +
            '<div class="ex-kv"><span>Mother\'s Name</span><strong>' + esc(data.mother_name || 'N/A') + '</strong></div>' +
            '<div class="ex-kv"><span>Guardian &amp; Contact</span><strong>' + esc(data.guardian_name || 'N/A') + (data.guardian_phone ? (' (' + esc(data.guardian_phone) + ')') : '') + '</strong></div>' +
            '<div class="ex-kv" style="grid-column:1 / -1;"><span>Present Residential Address</span><strong>' + esc(data.address || 'N/A') + '</strong></div>';
        }

        if (subjHeading) {
          subjHeading.textContent = 'Auto-Detected Enrolled Subjects (' + (data.total_subjects || 0) + ' Papers — ' + data.course_code + ' Sem ' + data.semester + ')';
        }

        var mkChips = function (arr, cls) {
          if (!arr || !arr.length) return '<span style="font-size:0.75rem;color:#94a3b8;">None listed</span>';
          return arr.map(function (x) { return '<span class="ex-chip ' + cls + '">' + esc(x) + '</span>'; }).join('');
        };
        subjGrid.innerHTML =
          '<div class="ex-subj-box"><h4>Major Subjects (Core) <span>' + (data.subjects.major || []).length + '</span></h4>' + mkChips(data.subjects.major, '') + '</div>' +
          '<div class="ex-subj-box"><h4>Minor Subjects (Allied) <span>' + (data.subjects.minor || []).length + '</span></h4>' + mkChips(data.subjects.minor, 'ex-chip-minor') + '</div>' +
          '<div class="ex-subj-box"><h4>Supporting / AECC <span>' + (data.subjects.supporting || []).length + '</span></h4>' + mkChips(data.subjects.supporting, 'ex-chip-sup') + '</div>';

        var fRows = (data.fee.items || []).map(function (it) {
          return '<div class="ex-fee-row"><span>' + esc(it.label) + '</span><strong>' + inr(it.amount) + '</strong></div>';
        }).join('');
        feeBox.innerHTML = fRows + '<div class="ex-fee-tot"><span>Total Exam Enrollment Fee</span><span>' + inr(data.fee.total_inr) + '</span></div>';

        detectedWrap.style.display = 'block';
        abcWrap.style.display = 'block';
        submitWrap.style.display = 'block';
        updateSubmitState();
      })
      .catch(function () {
        lookupBtn.disabled = false;
        lookupBtn.textContent = 'Verify & Detect Subjects';
        lookupMsg.innerHTML = '<div class="ex-msg ex-msg-err">Network error while verifying Registration Number. Please try again.</div>';
      });
  }

  if (lookupBtn) lookupBtn.addEventListener('click', runLookup);
  if (regInput) {
    regInput.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); runLookup(); }
    });
  }
  if (abcInput) {
    abcInput.addEventListener('input', function () {
      abcInput.value = abcInput.value.replace(/\D+/g, '').slice(0, 12);
      updateSubmitState();
    });
  }
  if (declChk) declChk.addEventListener('change', updateSubmitState);

  // Staff table filter tabs + search
  var tabs = document.querySelectorAll('.js-ex-tab');
  var rows = document.querySelectorAll('#exTableBody tr[data-st]');
  var searchEl = document.getElementById('exSearch');
  var curSt = 'all';
  function filterRows() {
    var q = (searchEl ? searchEl.value : '').trim().toLowerCase();
    rows.forEach(function (tr) {
      var st = tr.getAttribute('data-st') || '';
      var okS = curSt === 'all' || st === curSt;
      var okQ = !q || (tr.getAttribute('data-search') || '').indexOf(q) !== -1;
      tr.style.display = (okS && okQ) ? '' : 'none';
    });
  }
  tabs.forEach(function (t) {
    t.addEventListener('click', function () {
      curSt = t.getAttribute('data-st') || 'all';
      tabs.forEach(function (x) { x.classList.remove('is-active'); });
      t.classList.add('is-active');
      filterRows();
    });
  });
  if (searchEl) searchEl.addEventListener('input', filterRows);
})();
</script>
<?php
riit_render_footer();
