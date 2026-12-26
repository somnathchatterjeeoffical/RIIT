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
    riit_flash('error', 'Access restricted: Academic-cum-Enrollment is available for Students and authorized Staff only.');
    riit_redirect('dashboard.php');
}

$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);

// Complete 8-Semester Course & Subject Matrix for BCA & BBA (Major, Minor, and EXACTLY 2 Supporting Courses per semester!)
function riit_semester_curriculum(string $courseCode, int $semester): array
{
    $code = strtoupper(trim($courseCode));
    $sem = max(1, min(8, $semester));

    $bca = [
        1 => [
            'major' => ['Problem Solving using C Programming', 'Digital Logic & Computer Fundamentals'],
            'minor' => ['Discrete Mathematics I'],
            'supporting' => ['Communicative English (AECC)', 'Environmental Studies (AECC)'],
        ],
        2 => [
            'major' => ['Data Structures & Algorithms', 'Computer Organization & Architecture'],
            'minor' => ['Statistical Methods & Probability'],
            'supporting' => ['Office Automation & Productivity Tools', 'Professional Ethics & Values'],
        ],
        3 => [
            'major' => ['Object-Oriented Programming (Java)', 'Database Management Systems (DBMS)'],
            'minor' => ['Operating Systems Fundamentals'],
            'supporting' => ['Web Technologies (HTML/CSS/JS)', 'Indian Knowledge System'],
        ],
        4 => [
            'major' => ['Software Engineering & Agile', 'Computer Networks & Data Comm.'],
            'minor' => ['Python Programming'],
            'supporting' => ['PHP & MySQL Backend Lab', 'Quantitative Aptitude & Reasoning'],
        ],
        5 => [
            'major' => ['Artificial Intelligence Basics', 'Cloud Computing & Virtualization'],
            'minor' => ['Cyber Security & Cryptography'],
            'supporting' => ['Data Analytics with Python', 'Soft Skills & Interview Prep'],
        ],
        6 => [
            'major' => ['Full-Stack Web Engineering', 'Machine Learning Foundations'],
            'minor' => ['Mobile Application Development'],
            'supporting' => ['DevOps & Git Workflows', 'Research Methodology & Seminar'],
        ],
        7 => [
            'major' => ['Big Data & Distributed Systems', 'Enterprise Java / Microservices'],
            'minor' => ['Internet of Things (IoT)'],
            'supporting' => ['Cloud Security Compliance', 'Major Project Phase I'],
        ],
        8 => [
            'major' => ['Advanced AI & Deep Learning', 'Capstone Software Architecture'],
            'minor' => ['IT Governance & Project Mgmt'],
            'supporting' => ['Industry Internship Viva', 'Major Project Dissertation'],
        ],
    ];

    $bba = [
        1 => [
            'major' => ['Principles of Management', 'Financial Accounting I'],
            'minor' => ['Business Economics (Micro)'],
            'supporting' => ['Business Communication (AECC)', 'Environmental Studies (AECC)'],
        ],
        2 => [
            'major' => ['Organizational Behaviour', 'Cost & Management Accounting'],
            'minor' => ['Macroeconomics & Policy'],
            'supporting' => ['Business Mathematics & Excel', 'Indian Heritage & Values'],
        ],
        3 => [
            'major' => ['Marketing Management', 'Human Resource Management'],
            'minor' => ['Business Law & Corporate Ethics'],
            'supporting' => ['Digital Marketing Essentials', 'Tally Prime & GST Basics'],
        ],
        4 => [
            'major' => ['Financial Management', 'Production & Operations Mgmt'],
            'minor' => ['Business Statistics'],
            'supporting' => ['E-Commerce Fundamentals', 'Corporate Communication Lab'],
        ],
        5 => [
            'major' => ['Consumer Behaviour & Sales', 'Income Tax Law & Practice'],
            'minor' => ['Strategic Management'],
            'supporting' => ['HR Analytics Fundamentals', 'Entrepreneurship Development'],
        ],
        6 => [
            'major' => ['International Business Mgmt', 'Investment & Portfolio Mgmt'],
            'minor' => ['Supply Chain & Logistics'],
            'supporting' => ['Business Research Methods', 'Soft Skills & Case Study Lab'],
        ],
        7 => [
            'major' => ['Corporate Governance & CSR', 'Advanced Financial Derivatives'],
            'minor' => ['Retail & Brand Management'],
            'supporting' => ['Business Intelligence Tools', 'Summer Internship Project I'],
        ],
        8 => [
            'major' => ['Global Strategic Leadership', 'New Venture Creation'],
            'minor' => ['Banking & Insurance Systems'],
            'supporting' => ['Industry Placement Readiness', 'Final Project Dissertation'],
        ],
    ];

    if ($code === 'BCA') {
        return $bca[$sem];
    }
    if ($code === 'BBA') {
        return $bba[$sem];
    }

    // Safe fallback for other programs (also strictly 2 supporting courses)
    $fb = riit_subjects_for_course(['code' => $code]);
    return [
        'major' => array_slice($fb['major'] ?? ['Core Subject I', 'Core Subject II'], 0, 2),
        'minor' => array_slice($fb['minor'] ?? ['Minor Subject I'], 0, 1),
        'supporting' => array_slice($fb['supporting'] ?? ['Communicative English', 'Environmental Studies'], 0, 2),
    ];
}

$courses = $pdo->query(
    "SELECT * FROM courses ORDER BY CASE UPPER(code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, code ASC"
)->fetchAll();
$courseById = [];
$semCurriculumMatrix = [];
$semFeeMatrix = [];

foreach ($courses as $c) {
    $cid = (int) $c['id'];
    $code = strtoupper((string) $c['code']);
    $maxS = max(8, min(12, (int) ($c['total_semesters'] ?? 8)));
    $courseById[$cid] = $c;
    $semCurriculumMatrix[(string) $cid] = [];
    $semFeeMatrix[(string) $cid] = [];
    for ($s = 1; $s <= $maxS; $s++) {
        $semCurriculumMatrix[(string) $cid][(string) $s] = riit_semester_curriculum($code, $s);
        $semFeeMatrix[(string) $cid][(string) $s] = riit_calculate_semester_checkout_fee($pdo, $c, $s);
    }
}

$vacOptions = [
    'Communication & Soft Skills',
    'AI & Productivity Tools',
    'Tally Prime & GST Fundamentals',
    'Cyber Hygiene & Digital Safety',
    'Data Analytics with Excel',
    'Entrepreneurship & Startup Lab',
];

$docCheckItems = [
    'chk_reg_card' => 'KNU Registration Certificate / Card',
    'chk_prev_marksheet' => 'Previous Semester / Qualifying Marksheet',
    'chk_abc_proof' => 'ABC / APAAR ID Proof (DigiLocker)',
    'chk_fee_receipt' => 'Current Semester Fee Receipt',
    'chk_photo_sig' => 'Recent Passport Photo & Signature',
    'chk_id_proof' => 'Government Photo ID (Masked Ref.)',
];

// AJAX Live Lookup Endpoint: academic_enrollment.php?action=lookup&reg=...
if (isset($_GET['action']) && $_GET['action'] === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string) ($_GET['reg'] ?? ''));
    if ($q === '') {
        echo json_encode(['ok' => false, 'error' => 'Please enter your Permanent Registration Number.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $stmt = $pdo->prepare(
        'SELECT r.*, c.code AS course_code, c.name AS course_name, c.department AS course_department,
                c.duration_years, c.total_semesters
         FROM student_registrations r
         LEFT JOIN courses c ON c.id = r.course_id
         WHERE LOWER(r.permanent_reg_no) = LOWER(:q) OR LOWER(r.roll_no) = LOWER(:q)
         LIMIT 1'
    );
    $stmt->execute([':q' => $q]);
    $reg = $stmt->fetch();
    if (!$reg) {
        echo json_encode(['ok' => false, 'error' => 'No registration record found for "' . $q . '".'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Strict Student Isolation
    if ($isStudent) {
        $ownsByUser = ((int) $reg['user_id'] === $userId);
        $ownsByRoll = (strcasecmp((string) $reg['roll_no'], (string) ($user['username'] ?? '')) === 0);
        $ownsByEmail = (strcasecmp((string) $reg['email'], (string) ($user['email'] ?? '')) === 0);
        if (!$ownsByUser && !$ownsByRoll && !$ownsByEmail) {
            echo json_encode(['ok' => false, 'error' => 'Access denied: you can only fetch your own Permanent Registration Number.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $det = json_decode((string) ($reg['details_json'] ?? '{}'), true);
    if (!is_array($det)) {
        $det = [];
    }
    $docs = json_decode((string) ($reg['documents_json'] ?? '{}'), true);
    if (!is_array($docs)) {
        $docs = [];
    }
    $stuStmt = $pdo->prepare('SELECT id, profile_photo FROM students WHERE LOWER(roll_no) = LOWER(?) LIMIT 1');
    $stuStmt->execute([(string) $reg['roll_no']]);
    $stuRow = $stuStmt->fetch() ?: null;

    $regId = (int) $reg['id'];
    $photoUrl = !empty($docs['profile_photo']['path'])
        ? ('view_upload.php?type=doc&field=profile_photo&reg_id=' . $regId)
        : (($stuRow && !empty($stuRow['profile_photo'])) ? ('view_upload.php?type=student_photo&sid=' . (int) $stuRow['id']) : '');
    $sigUrl = !empty($docs['doc_signature']['path'])
        ? ('view_upload.php?type=doc&field=doc_signature&reg_id=' . $regId)
        : '';

    $cid = (int) ($reg['course_id'] ?? 0);
    $cc = strtoupper((string) ($reg['course_code'] ?? 'BCA'));
    $sem = max(1, min(8, (int) ($reg['semester'] ?? 1)));
    $courseArr = $courseById[$cid] ?? ['id' => $cid, 'code' => $cc, 'total_semesters' => 8];
    $curriculum = riit_semester_curriculum($cc, $sem);
    $fee = riit_calculate_semester_checkout_fee($pdo, $courseArr, $sem);

    echo json_encode([
        'ok' => true,
        'student_name' => (string) $reg['full_name'],
        'roll_no' => (string) $reg['roll_no'],
        'permanent_reg_no' => (string) $reg['permanent_reg_no'],
        'knu_reg_no' => (string) $reg['roll_no'],
        'reg_status' => (string) $reg['reg_status'],
        'course_id' => $cid,
        'course_code' => $cc,
        'course_name' => (string) ($reg['course_name'] ?? ''),
        'department' => (string) ($reg['course_department'] ?? ''),
        'semester' => $sem,
        'batch_year' => (string) ($det['batch_year'] ?? ''),
        'admission_type' => (string) ($det['admission_type'] ?? 'Regular'),
        'dob' => (string) ($reg['dob'] ?? ''),
        'gender' => (string) ($reg['gender'] ?? ''),
        'nationality' => (string) ($det['nationality'] ?? 'Indian'),
        'blood_group' => (string) ($det['blood_group'] ?? ''),
        'category' => (string) ($det['category'] ?? ''),
        'religion' => (string) ($det['religion'] ?? ''),
        'email' => (string) ($reg['email'] ?? ''),
        'phone' => (string) ($reg['phone'] ?? ''),
        'alt_phone' => (string) ($det['alt_phone'] ?? ''),
        'whatsapp' => (string) ($det['whatsapp'] ?? ''),
        'address' => (string) ($reg['address'] ?? ''),
        'district' => (string) ($det['pres_district'] ?? 'Paschim Bardhaman'),
        'state' => (string) ($det['pres_state'] ?? 'West Bengal'),
        'pin_code' => (string) ($det['pres_pin'] ?? ''),
        'permanent_address' => (string) ($det['perm_address'] ?? $reg['address'] ?? ''),
        'father_name' => (string) ($det['father_name'] ?? ''),
        'father_occ' => (string) ($det['father_occ'] ?? ''),
        'mother_name' => (string) ($det['mother_name'] ?? ''),
        'mother_occ' => (string) ($det['mother_occ'] ?? ''),
        'guardian_name' => (string) ($reg['guardian_name'] ?? ''),
        'guardian_phone' => (string) ($reg['guardian_phone'] ?? ''),
        'last_exam' => (string) ($reg['previous_qualification'] ?? ''),
        'board_univ' => (string) ($reg['board_university'] ?? ''),
        'passing_year' => (string) ($reg['passing_year'] ?? ''),
        'score_sgpa' => (string) ($reg['percentage'] ?? ''),
        'photo_url' => $photoUrl,
        'signature_url' => $sigUrl,
        'curriculum' => $curriculum,
        'fee' => $fee,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Staff CSV Export
if ($isStaff && isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_Academic_Enrollments.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Enrollment Ref', 'Student Name', 'Roll No', 'Perm Reg No', 'Course', 'Semester', 'Academic Session', 'ABC/APAAR ID', 'Fee (INR)', 'Payment Status', 'Razorpay Payment ID', 'Status', 'Submitted At']);
    foreach ($pdo->query('SELECT * FROM academic_enrollments ORDER BY id DESC')->fetchAll() as $r) {
        fputcsv($out, [
            $r['enrollment_ref'], $r['student_name'], $r['roll_no'], $r['permanent_reg_no'],
            $r['course_code'], 'Sem ' . $r['semester'], $r['academic_session'], $r['abc_id'],
            $r['fee_amount'], $r['payment_status'], $r['razorpay_payment_id'], $r['status'], $r['created_at'],
        ]);
    }
    fclose($out);
    exit;
}

$activeOrder = null;

// POST Handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please try again.');
        riit_redirect('academic_enrollment.php');
    }
    $formAction = (string) ($_POST['form_action'] ?? 'submit');

    // Staff Review Actions
    if ($isStaff && in_array($formAction, ['approve', 'reject', 'needs_update'], true)) {
        $eid = (int) ($_POST['enrollment_id'] ?? 0);
        $remarks = trim((string) ($_POST['remarks'] ?? ''));
        $newStatus = match ($formAction) {
            'approve' => 'Approved',
            'needs_update' => 'Needs Update',
            default => 'Rejected',
        };
        if ($eid > 0) {
            $pdo->prepare(
                'UPDATE academic_enrollments
                 SET status = ?, remarks = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            )->execute([$newStatus, $remarks, (string) ($user['full_name'] ?? $user['username']), $eid]);
            riit_flash('success', "Academic-cum-Enrollment marked as {$newStatus}.");
        }
        riit_redirect('academic_enrollment.php');
    }

    // Student Resume Razorpay Checkout for Pending Academic Enrollment
    if ($isStudent && $formAction === 'pay_existing') {
        $eid = (int) ($_POST['enrollment_id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM academic_enrollments WHERE id = ? AND user_id = ? LIMIT 1');
        $st->execute([$eid, $userId]);
        $exRow = $st->fetch();
        if (!$exRow) {
            riit_flash('error', 'Enrollment record not found.');
            riit_redirect('academic_enrollment.php');
        }
        if (($exRow['payment_status'] ?? '') === 'Paid') {
            riit_flash('success', 'Already paid!');
            riit_redirect('academic_enrollment.php?slip=' . urlencode((string) $exRow['enrollment_ref']));
        }
        $amountPaise = ((int) $exRow['fee_amount']) * 100;
        $receipt = 'ACE-' . preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $exRow['enrollment_ref'])) . '-' . time();
        $order = riit_razorpay_create_order($amountPaise, $receipt, [
            'enrollment_ref' => (string) $exRow['enrollment_ref'],
            'permanent_reg_no' => (string) $exRow['permanent_reg_no'],
            'course' => (string) $exRow['course_code'],
            'semester' => 'Semester ' . (int) $exRow['semester'],
            'payment_type' => 'academic_enrollment',
        ]);
        if (!empty($order['ok'])) {
            $pdo->prepare('UPDATE academic_enrollments SET razorpay_order_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([(string) $order['order_id'], $eid]);
            $_SESSION['riit_ace_order'] = [
                'user_id' => $userId,
                'enrollment_id' => $eid,
                'enrollment_ref' => (string) $exRow['enrollment_ref'],
                'permanent_reg_no' => (string) $exRow['permanent_reg_no'],
                'roll_no' => (string) $exRow['roll_no'],
                'course_code' => (string) $exRow['course_code'],
                'semester' => (int) $exRow['semester'],
                'abc_id' => (string) $exRow['abc_id'],
                'order_id' => (string) $order['order_id'],
                'amount_paise' => $amountPaise,
                'amount_inr' => (int) $exRow['fee_amount'],
            ];
            $activeOrder = $_SESSION['riit_ace_order'];
        } else {
            riit_flash('error', (string) ($order['error'] ?? 'Could not connect to Razorpay.'));
            riit_redirect('academic_enrollment.php');
        }
    }

    // Student 20-Division Single-Page Submission + Razorpay Order Creation
    if ($isStudent && $formAction === 'submit') {
        $stuName = trim((string) ($_POST['student_name'] ?? ''));
        $rollNo = trim((string) ($_POST['roll_no'] ?? ''));
        $permRegNo = trim((string) ($_POST['permanent_reg_no'] ?? ''));
        $knuRegNo = trim((string) ($_POST['knu_reg_no'] ?? ''));
        $courseId = (int) ($_POST['course_id'] ?? 0);
        $semester = max(1, min(8, (int) ($_POST['semester'] ?? 1)));
        $acadSession = trim((string) ($_POST['academic_session'] ?? (date('Y') . '-' . ((int) date('Y') + 1))));
        $abcId = preg_replace('/[\s-]+/', '', trim((string) ($_POST['abc_id'] ?? '')));

        if ($stuName === '' || $rollNo === '' || $courseId <= 0 || !isset($courseById[$courseId])) {
            riit_flash('error', 'Please enter your Permanent Registration Number (Division 1) and select Course / Program (Division 2).');
            riit_redirect('academic_enrollment.php');
        }
        if (!preg_match('/^\d{12}$/', (string) $abcId)) {
            riit_flash('error', 'Division 4 (KNU Mandatory): Please enter a valid 12-digit numeric ABC / APAAR ID.');
            riit_redirect('academic_enrollment.php');
        }
        if (!isset($_POST['decl_consent']) || $_POST['decl_consent'] !== '1') {
            riit_flash('error', 'Division 20: Please accept the academic enrollment declaration before proceeding to payment.');
            riit_redirect('academic_enrollment.php');
        }

        $course = $courseById[$courseId];
        $courseCode = strtoupper((string) $course['code']);

        // Auto-authoritative Major, Minor & 2 Supporting Courses for selected Course + Semester!
        $autoCurr = riit_semester_curriculum($courseCode, $semester);

        // Server-side auto fee calculation (Base Fee from fee_structures + Late ₹10/day + Razorpay ₹25/day if overdue)
        $feeCalc = riit_calculate_semester_checkout_fee($pdo, $course, $semester);
        $totalInr = (int) $feeCalc['total_inr'];
        $totalPaise = (int) $feeCalc['total_paise'];

        $vacPicked = (isset($_POST['vac_courses']) && is_array($_POST['vac_courses']))
            ? array_values(array_filter(array_map('trim', $_POST['vac_courses'])))
            : [];
        $docsReady = [];
        foreach ($docCheckItems as $dk => $dl) {
            if (!empty($_POST[$dk])) {
                $docsReady[] = $dl;
            }
        }

        $divisions = [
            'div1_identity' => ['student_name' => $stuName, 'roll_no' => $rollNo, 'permanent_reg_no' => $permRegNo, 'knu_reg_no' => $knuRegNo],
            'div2_program' => ['course_code' => $courseCode, 'course_name' => (string) $course['name'], 'department' => (string) $course['department'], 'duration_years' => (int) $course['duration_years'], 'total_semesters' => (int) $course['total_semesters']],
            'div3_session' => ['academic_session' => $acadSession, 'semester' => $semester, 'batch_year' => trim((string) ($_POST['batch_year'] ?? '')), 'admission_type' => trim((string) ($_POST['admission_type'] ?? 'Regular'))],
            'div4_abc' => ['abc_id' => $abcId, 'digilocker_verified' => trim((string) ($_POST['digilocker_verified'] ?? 'Yes'))],
            'div5_personal' => ['dob' => trim((string) ($_POST['dob'] ?? '')), 'gender' => trim((string) ($_POST['gender'] ?? '')), 'nationality' => trim((string) ($_POST['nationality'] ?? 'Indian')), 'blood_group' => trim((string) ($_POST['blood_group'] ?? '')), 'category' => trim((string) ($_POST['category'] ?? '')), 'religion' => trim((string) ($_POST['religion'] ?? ''))],
            'div6_contact' => ['email' => trim((string) ($_POST['email'] ?? '')), 'phone' => trim((string) ($_POST['phone'] ?? '')), 'alt_phone' => trim((string) ($_POST['alt_phone'] ?? '')), 'whatsapp' => trim((string) ($_POST['whatsapp'] ?? ''))],
            'div7_address' => ['present_address' => trim((string) ($_POST['present_address'] ?? '')), 'district' => trim((string) ($_POST['district'] ?? '')), 'state' => trim((string) ($_POST['state'] ?? 'West Bengal')), 'pin_code' => trim((string) ($_POST['pin_code'] ?? '')), 'permanent_address' => trim((string) ($_POST['permanent_address'] ?? ''))],
            'div8_parents' => ['father_name' => trim((string) ($_POST['father_name'] ?? '')), 'father_occ' => trim((string) ($_POST['father_occ'] ?? '')), 'mother_name' => trim((string) ($_POST['mother_name'] ?? '')), 'mother_occ' => trim((string) ($_POST['mother_occ'] ?? '')), 'guardian_name' => trim((string) ($_POST['guardian_name'] ?? '')), 'guardian_phone' => trim((string) ($_POST['guardian_phone'] ?? ''))],
            'div9_major' => $autoCurr['major'],
            'div10_minor' => $autoCurr['minor'],
            'div11_supporting' => $autoCurr['supporting'],
            'div12_vac_sec' => $vacPicked,
            'div13_prev_exam' => ['last_exam' => trim((string) ($_POST['last_exam'] ?? '')), 'board_univ' => trim((string) ($_POST['board_univ'] ?? '')), 'passing_year' => trim((string) ($_POST['passing_year'] ?? '')), 'score_sgpa' => trim((string) ($_POST['score_sgpa'] ?? ''))],
            'div14_backlog' => ['has_backlog' => trim((string) ($_POST['has_backlog'] ?? 'No')), 'backlog_papers' => trim((string) ($_POST['backlog_papers'] ?? '')), 'attempt_no' => trim((string) ($_POST['attempt_no'] ?? ''))],
            'div15_lab' => ['lab_group' => trim((string) ($_POST['lab_group'] ?? 'Group A')), 'project_track' => trim((string) ($_POST['project_track'] ?? '')), 'seminar_topic' => trim((string) ($_POST['seminar_topic'] ?? ''))],
            'div16_facilities' => ['digital_library' => trim((string) ($_POST['digital_library'] ?? 'Yes')), 'hostel_required' => trim((string) ($_POST['hostel_required'] ?? 'No')), 'transport_required' => trim((string) ($_POST['transport_required'] ?? 'No')), 'boarding_stop' => trim((string) ($_POST['boarding_stop'] ?? ''))],
            'div17_scholarship' => ['scholarship_scheme' => trim((string) ($_POST['scholarship_scheme'] ?? 'None')), 'app_ref' => trim((string) ($_POST['scholarship_ref'] ?? '')), 'bank_name' => trim((string) ($_POST['bank_name'] ?? '')), 'acct_last4' => substr(preg_replace('/\D+/', '', trim((string) ($_POST['acct_last4'] ?? ''))), -4)],
            'div18_cocurricular' => ['nss_ncc' => trim((string) ($_POST['nss_ncc'] ?? 'None')), 'club_interest' => trim((string) ($_POST['club_interest'] ?? '')), 'achievements' => trim((string) ($_POST['achievements'] ?? ''))],
            'div19_documents' => $docsReady,
            'div20_declaration' => [
                'anti_ragging' => isset($_POST['decl_antiragging']) ? 'Accepted' : 'No',
                'attendance_pledge' => isset($_POST['decl_attendance']) ? 'Accepted' : 'No',
                'fee_total_inr' => $totalInr,
                'overdue_days' => (int) $feeCalc['overdue_days'],
                'late_penalty_inr' => (int) $feeCalc['late_penalty_inr'],
                'rzp_charge_inr' => (int) $feeCalc['platform_charge_inr'],
                'student_consent' => 'Accepted',
                'submitted_at' => date('Y-m-d H:i:s'),
            ],
        ];

        $stuRec = riit_student_record($pdo, $user);
        $regStmt = $pdo->prepare('SELECT id FROM student_registrations WHERE user_id = ? LIMIT 1');
        $regStmt->execute([$userId]);
        $regIdFound = $regStmt->fetchColumn();

        $tempRef = 'TMP-' . bin2hex(random_bytes(5));
        $ins = $pdo->prepare(
            'INSERT INTO academic_enrollments
               (enrollment_ref, user_id, student_id, registration_id, roll_no, permanent_reg_no,
                student_name, course_id, course_code, semester, academic_session, abc_id,
                divisions_json, fee_amount, payment_status, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $tempRef, $userId, $stuRec ? (int) $stuRec['id'] : null, $regIdFound ? (int) $regIdFound : null,
            $rollNo, $permRegNo, $stuName, $courseId, $courseCode, $semester, $acadSession, $abcId,
            json_encode($divisions, JSON_UNESCAPED_UNICODE), $totalInr, 'Unpaid', 'Pending Payment',
        ]);
        $eid = (int) $pdo->lastInsertId();
        $ref = riit_generate_academic_ref($pdo, $eid);

        // Create Razorpay Order
        $receipt = 'ACE-' . preg_replace('/[^A-Z0-9]/', '', strtoupper($ref)) . '-' . time();
        $order = riit_razorpay_create_order($totalPaise, $receipt, [
            'enrollment_ref' => $ref,
            'permanent_reg_no' => $permRegNo,
            'abc_id' => $abcId,
            'course' => $courseCode,
            'semester' => 'Semester ' . $semester,
            'overdue_days' => (string) $feeCalc['overdue_days'],
            'late_penalty' => (string) $feeCalc['late_penalty_inr'],
            'platform_charge' => (string) $feeCalc['platform_charge_inr'],
            'payment_type' => 'academic_enrollment',
        ]);

        if (!empty($order['ok'])) {
            $pdo->prepare('UPDATE academic_enrollments SET razorpay_order_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([(string) $order['order_id'], $eid]);
            $_SESSION['riit_ace_order'] = [
                'user_id' => $userId,
                'enrollment_id' => $eid,
                'enrollment_ref' => $ref,
                'permanent_reg_no' => $permRegNo,
                'roll_no' => $rollNo,
                'course_code' => $courseCode,
                'semester' => $semester,
                'abc_id' => $abcId,
                'order_id' => (string) $order['order_id'],
                'amount_paise' => $totalPaise,
                'amount_inr' => $totalInr,
            ];
            $activeOrder = $_SESSION['riit_ace_order'];
        } else {
            riit_flash('error', "Form saved ({$ref}), but Razorpay order failed: " . (string) ($order['error'] ?? 'Please try Pay Now from your list below.'));
            riit_redirect('academic_enrollment.php');
        }
    }
}

// Fetch printable slip + photo/sig
$slipRow = null;
$slipPhoto = '';
$slipSig = '';
$slipRef = trim((string) ($_GET['slip'] ?? ''));
if ($slipRef !== '') {
    if ($isStudent) {
        $ss = $pdo->prepare('SELECT * FROM academic_enrollments WHERE enrollment_ref = ? AND user_id = ? LIMIT 1');
        $ss->execute([$slipRef, $userId]);
    } else {
        $ss = $pdo->prepare('SELECT * FROM academic_enrollments WHERE enrollment_ref = ? LIMIT 1');
        $ss->execute([$slipRef]);
    }
    $slipRow = $ss->fetch() ?: null;
    if ($slipRow && !empty($slipRow['registration_id'])) {
        $dq = $pdo->prepare('SELECT documents_json FROM student_registrations WHERE id = ? LIMIT 1');
        $dq->execute([(int) $slipRow['registration_id']]);
        $dd = json_decode((string) ($dq->fetchColumn() ?: '{}'), true);
        if (is_array($dd)) {
            if (!empty($dd['profile_photo']['path'])) {
                $slipPhoto = 'view_upload.php?type=doc&field=profile_photo&reg_id=' . (int) $slipRow['registration_id'];
            }
            if (!empty($dd['doc_signature']['path'])) {
                $slipSig = 'view_upload.php?type=doc&field=doc_signature&reg_id=' . (int) $slipRow['registration_id'];
            }
        }
    }
}

// Fetch list rows
if ($isStudent) {
    $ls = $pdo->prepare('SELECT * FROM academic_enrollments WHERE user_id = ? ORDER BY id DESC');
    $ls->execute([$userId]);
    $rows = $ls->fetchAll();
} else {
    $rows = $pdo->query('SELECT * FROM academic_enrollments ORDER BY id DESC')->fetchAll();
}

$kpiTotal = count($rows);
$kpiPaid = 0;
$kpiApp = 0;
$kpiOther = 0;
foreach ($rows as $r) {
    if (($r['payment_status'] ?? '') === 'Paid') {
        $kpiPaid++;
    }
    if ($r['status'] === 'Approved') {
        $kpiApp++;
    } elseif ($r['status'] !== 'Approved') {
        $kpiOther++;
    }
}

$rzpKeyId = riit_razorpay_key_id();
$rzpConfigured = riit_razorpay_configured();

$title = $isStudent ? 'Academic-cum-Enrollment Form' : 'Academic-cum-Enrollment Records';
$sub = $isStudent
    ? '20-division single-page form • Auto-fetch by Reg No • Auto Major/Minor/2 Supporting • Razorpay Checkout'
    : 'Review, approve & export 20-division student academic enrollments & Razorpay payments';

riit_render_header($title, 'academic_enrollment', $user, $sub);

$divisionTitles = [
    1 => 'Reg No & Auto-Fetch',
    2 => 'Program & Course',
    3 => 'Session & Semester',
    4 => 'ABC / APAAR ID',
    5 => 'Personal Profile',
    6 => 'Contact Details',
    7 => 'Addresses',
    8 => 'Parents & Guardian',
    9 => 'Major (Auto)',
    10 => 'Minor (Auto)',
    11 => '2 Supporting (Auto)',
    12 => 'VAC / SEC Courses',
    13 => 'Previous Qual.',
    14 => 'Backlog Decl.',
    15 => 'Lab / Project',
    16 => 'Campus Facilities',
    17 => 'Scholarship & Bank',
    18 => 'Co-Curricular',
    19 => 'Document Check',
    20 => 'Fee, Pay & Submit',
];
?>
<style>
  .ace-wrap { display: flex; flex-direction: column; gap: 15px; }
  .ace-wrap .brand-logo-svg, .ace-wrap .knu-logo-img { width: 100%; height: 100%; object-fit: contain; display: block; }
  .ace-hero {
    display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap;
    background: #205856; color: #fff; border-radius: 15px; padding: 16px 20px; border-bottom: 4px solid #163d3b;
  }
  .ace-hero-brand { display: flex; align-items: center; gap: 12px; }
  .ace-logo { width: 46px; height: 46px; border-radius: 10px; background: #fff; padding: 3px; overflow: hidden; flex-shrink: 0; }
  /* Strict Multi-Step Professional Wizard */
  .ace-wizard-head {
    background: #fff; border: 1.5px solid #dce6e5; border-radius: 15px; padding: 16px 20px;
    box-shadow: 0 4px 16px rgba(22, 61, 59, 0.06);
  }
  .ace-wiz-meta {
    display: flex; justify-content: space-between; align-items: center; gap: 10px;
    margin-bottom: 10px; flex-wrap: wrap;
  }
  .ace-wiz-meta strong { font-size: 0.9rem; color: #163d3b; }
  .ace-wiz-pct { font-size: 0.76rem; font-weight: 800; color: #205856; background: #f0f7f6; padding: 3px 10px; border-radius: 999px; border: 1px solid #b8ddd9; }
  .ace-prog-track { width: 100%; height: 7px; background: #e8f1f0; border-radius: 999px; overflow: hidden; margin-bottom: 14px; }
  .ace-prog-fill { height: 100%; width: 20%; background: linear-gradient(90deg, #205856, #b91c1c); border-radius: 999px; transition: width 0.28s ease; }
  .ace-stepper { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 8px; }
  .ace-st-btn {
    border: 1.5px solid #e5d5d5; background: #f8fafc; border-radius: 11px; padding: 9px 10px;
    display: flex; align-items: center; gap: 8px; text-align: left; font-family: inherit;
    cursor: not-allowed; opacity: 0.6; transition: all 0.18s ease;
  }
  .ace-st-btn.is-done { background: #f0fdf4; border-color: #86efac; opacity: 1; cursor: pointer; }
  .ace-st-btn.is-active { background: #205856; border-color: #205856; color: #fff; opacity: 1; cursor: pointer; box-shadow: 0 6px 14px rgba(32, 88, 86, 0.22); }
  .ace-st-num {
    width: 26px; height: 26px; border-radius: 50%; background: #cbd5e1; color: #334155;
    font-size: 0.74rem; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
  }
  .ace-st-btn.is-done .ace-st-num { background: #16a34a; color: #fff; }
  .ace-st-btn.is-active .ace-st-num { background: #fff; color: #205856; }
  .ace-st-lbl { font-size: 0.72rem; font-weight: 700; line-height: 1.2; color: #334155; }
  .ace-st-btn.is-done .ace-st-lbl { color: #166534; }
  .ace-st-btn.is-active .ace-st-lbl { color: #fff; }
  .ace-st-sub { font-size: 0.64rem; opacity: 0.8; display: block; font-weight: 500; margin-top: 1px; }

  .ace-step-pane { display: none; flex-direction: column; gap: 14px; animation: aceFadeUp 0.22s ease; }
  .ace-step-pane.is-active { display: flex; }
  @keyframes aceFadeUp { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: translateY(0); } }
  .ace-step-nav {
    display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;
    background: #fff; border: 1.5px solid #dce6e5; border-radius: 13px; padding: 13px 18px;
  }
  .ace-step-err {
    display: none; padding: 10px 14px; border-radius: 10px; background: #f0f7f6;
    border: 1.5px solid #8ec7c0; color: #276a68; font-size: 0.82rem; font-weight: 600;
  }
  .ace-step-err.is-show { display: block; }
  .ace-invalid { border-color: #dc2626 !important; box-shadow: 0 0 0 3px rgba(220, 38, 38, 0.14) !important; background: #f0f7f6 !important; }
  .ace-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
  .ace-kpi { background: #fff; border: 1px solid #eceef2; border-radius: 13px; padding: 14px 16px; }
  .ace-kpi-lbl { font-size: 0.74rem; color: #64748b; }
  .ace-kpi-val { font-size: 1.48rem; font-weight: 800; color: #0f172a; margin-top: 4px; }
  .ace-div {
    background: #fff; border: 1.5px solid #dce6e5; border-radius: 14px; padding: 16px 18px;
    scroll-margin-top: 76px; box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03);
  }
  .ace-div-hd {
    display: flex; align-items: center; gap: 10px; padding-bottom: 10px; margin-bottom: 12px; border-bottom: 1px solid #e8f1f0;
  }
  .ace-num {
    width: 30px; height: 30px; border-radius: 9px; background: #205856; color: #fff;
    font-size: 0.78rem; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
  }
  .ace-div-hd h3 { margin: 0; font-size: 0.96rem; color: #163d3b; font-weight: 800; }
  .ace-div-hd span { font-size: 0.73rem; color: #64748b; display: block; }
  .ace-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 11px; }
  .ace-grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 11px; }
  .ace-f label { display: block; font-size: 0.71rem; font-weight: 700; color: #163d3b; text-transform: uppercase; letter-spacing: 0.03em; margin-bottom: 4px; }
  .ace-f input, .ace-f select {
    width: 100%; border: 1.5px solid #dce6e5; border-radius: 9px; padding: 8px 10px;
    font-family: inherit; font-size: 0.86rem; color: #0f172a; background: #fff; box-sizing: border-box;
  }
  .ace-f input:focus, .ace-f select:focus { outline: 0; border-color: #205856; background: #f4f8f7; }
  .ace-auto-chip {
    display: inline-flex; align-items: center; gap: 6px; padding: 8px 12px; border-radius: 10px;
    background: #f0f7f6; border: 1.5px solid #b8ddd9; color: #163d3b; font-size: 0.82rem; font-weight: 700;
  }
  .ace-auto-chip-minor { background: #f8fafc; border-color: #cbd5e1; color: #1e293b; }
  .ace-auto-chip-sup { background: #f0fdf4; border-color: #86efac; color: #166534; }
  .ace-auto-wrap { display: flex; flex-wrap: wrap; gap: 8px; }
  .ace-photo-card {
    display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap;
    padding: 12px 14px; border-radius: 12px; border: 1.5px solid #dce6e5; background: #f4f8f7; margin-top: 12px;
  }
  .ace-pbox {
    width: 80px; height: 96px; border-radius: 10px; border: 2px solid #205856; background: #fff;
    overflow: hidden; display: flex; align-items: center; justify-content: center; font-weight: 800; color: #205856; font-size: 1.6rem; flex-shrink: 0;
  }
  .ace-pbox img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .ace-sbox {
    width: 150px; height: 52px; border-radius: 9px; border: 1.5px dashed #b91c1c; background: #fff;
    display: flex; align-items: center; justify-content: center; overflow: hidden; padding: 3px; font-size: 0.7rem; color: #94a3b8;
  }
  .ace-sbox img { max-width: 100%; max-height: 100%; object-fit: contain; display: block; }
  .ace-fee-box {
    background: #fff; border: 1.5px solid #205856; border-radius: 12px; padding: 14px 16px; margin-bottom: 12px;
  }
  .ace-frow { display: flex; justify-content: space-between; padding: 4px 0; font-size: 0.83rem; color: #334155; border-bottom: 1px dashed #dce6e5; }
  .ace-frow.is-late { color: #b91c1c; font-weight: 600; }
  .ace-ftot { display: flex; justify-content: space-between; align-items: baseline; padding-top: 9px; margin-top: 6px; border-top: 2px solid #205856; font-weight: 800; color: #163d3b; }
  .ace-ftot span:last-child { font-size: 1.38rem; color: #205856; }
  .ace-chk-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 7px; }
  .ace-chk {
    display: flex; align-items: center; gap: 8px; padding: 8px 10px; border-radius: 9px;
    border: 1px solid #dce6e5; background: #f4f8f7; font-size: 0.8rem; color: #132625; cursor: pointer;
  }
  .ace-chk input { width: 15px; height: 15px; accent-color: #205856; flex-shrink: 0; }
  .ace-btn-pri {
    height: 40px; padding: 0 20px; border-radius: 10px; border: 0; background: #205856; color: #fff;
    font-family: inherit; font-size: 0.85rem; font-weight: 700; cursor: pointer; text-decoration: none;
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    box-shadow: 0 4px 12px rgba(32, 88, 86, 0.24);
  }
  .ace-btn-pri:hover { background: #163d3b; }
  .ace-btn-out {
    height: 34px; padding: 0 12px; border-radius: 9px; border: 1px solid #cddbd9; background: #fff;
    color: #163d3b; font-family: inherit; font-size: 0.78rem; font-weight: 600; cursor: pointer;
    text-decoration: none; display: inline-flex; align-items: center; gap: 5px;
  }
  .ace-pill { display: inline-flex; padding: 3px 9px; border-radius: 999px; font-size: 0.7rem; font-weight: 700; white-space: nowrap; }
  .ace-ok { background: #dcfce7; color: #166534; }
  .ace-pen { background: #fef3c7; color: #92400e; }
  .ace-blue { background: #dbeafe; color: #1e40af; }
  .ace-red { background: #dff3f0; color: #276a68; }
  .ace-msg { margin-top: 8px; padding: 9px 12px; border-radius: 9px; font-size: 0.81rem; font-weight: 600; }
  .ace-msg-err { background: #f0f7f6; border: 1px solid #8ec7c0; color: #276a68; }
  .ace-msg-ok { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }

  @media (max-width: 860px) {
    .ace-kpi-grid { grid-template-columns: repeat(2, 1fr); }
    .ace-grid, .ace-grid-3, .ace-chk-grid { grid-template-columns: 1fr; }
    .ace-stepper { grid-template-columns: 1fr; }
  }
  @media print {
    .sidebar, .topbar, .app-footer, .no-print, .flash, .ace-wizard-head, .ace-step-nav { display: none !important; }
    .main-area, .content { margin: 0 !important; padding: 0 !important; background: #fff !important; }
  }
</style>

<div class="ace-wrap">
  <?php if ($activeOrder !== null && $rzpConfigured && $isStudent): ?>
    <section class="ace-div no-print" style="border:2px solid #205856;background:#f4f8f7;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div>
          <div style="font-size:0.71rem;font-weight:700;text-transform:uppercase;color:#205856;">Ready for Razorpay Checkout</div>
          <div style="font-size:1.08rem;font-weight:800;color:#163d3b;">
            <?= e($activeOrder['enrollment_ref']) ?> &bull; <?= e($activeOrder['course_code']) ?> Sem <?= e((string) $activeOrder['semester']) ?> &mdash; &#8377;<?= e(number_format((int) $activeOrder['amount_inr'])) ?>
          </div>
        </div>
        <button type="button" id="rzpAceLaunchBtn" class="ace-btn-pri">Pay with PhonePe / GPay / Card &rarr;</button>
      </div>
    </section>
    <form id="rzpAceVerifyForm" method="post" action="razorpay_academic_verify.php" style="display:none;">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="razorpay_order_id" id="rzp_ace_order_id">
      <input type="hidden" name="razorpay_payment_id" id="rzp_ace_payment_id">
      <input type="hidden" name="razorpay_signature" id="rzp_ace_signature">
    </form>
    <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
    <script>
    (function () {
      var btn = document.getElementById('rzpAceLaunchBtn');
      if (typeof Razorpay === 'undefined') return;
      var rzp = new Razorpay({
        key: <?= json_encode($rzpKeyId) ?>,
        amount: <?= (int) $activeOrder['amount_paise'] ?>,
        currency: 'INR',
        name: <?= json_encode(RIIT_FULL_NAME) ?>,
        description: <?= json_encode('Academic-cum-Enrollment — ' . $activeOrder['course_code'] . ' Sem ' . $activeOrder['semester']) ?>,
        order_id: <?= json_encode($activeOrder['order_id']) ?>,
        prefill: {
          name: <?= json_encode((string) ($user['full_name'] ?? '')) ?>,
          email: <?= json_encode((string) ($user['email'] ?? '')) ?>
        },
        theme: { color: '#205856' },
        handler: function (resp) {
          document.getElementById('rzp_ace_order_id').value = resp.razorpay_order_id;
          document.getElementById('rzp_ace_payment_id').value = resp.razorpay_payment_id;
          document.getElementById('rzp_ace_signature').value = resp.razorpay_signature;
          document.getElementById('rzpAceVerifyForm').submit();
        }
      });
      if (btn) btn.addEventListener('click', function () { rzp.open(); });
      setTimeout(function () { rzp.open(); }, 300);
    })();
    </script>
  <?php endif; ?>

  <?php if ($slipRow !== null):
    $sDivs = json_decode((string) ($slipRow['divisions_json'] ?? '{}'), true);
    if (!is_array($sDivs)) {
        $sDivs = [];
    }
  ?>
    <section class="ace-div" style="border:2px solid #205856;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;border-bottom:2px solid #205856;padding-bottom:12px;margin-bottom:12px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <div class="ace-logo" style="border:1px solid #dce6e5;"><?= riit_logo_markup() ?></div>
          <div class="ace-logo" style="border:1px solid #dce6e5;"><?= riit_knu_logo_markup() ?></div>
          <div>
            <div style="font-weight:800;font-size:1.05rem;color:#163d3b;"><?= e(RIIT_FULL_NAME) ?></div>
            <div style="font-size:0.75rem;color:#64748b;">Official 20-Division Academic-cum-Enrollment &amp; Payment Slip</div>
          </div>
        </div>
        <span class="ace-pill <?= $slipRow['status'] === 'Approved' ? 'ace-ok' : ($slipRow['status'] === 'Rejected' ? 'ace-red' : 'ace-blue') ?>"><?= e($slipRow['status']) ?></span>
      </div>

      <div class="ace-photo-card" style="margin:0 0 12px;">
        <div style="display:flex;align-items:center;gap:14px;">
          <div class="ace-pbox"><?= $slipPhoto !== '' ? ('<img src="' . e($slipPhoto) . '" alt="Student Photo">') : e(strtoupper(substr((string) $slipRow['student_name'], 0, 1))) ?></div>
          <div>
            <div style="font-size:1.08rem;font-weight:800;color:#163d3b;"><?= e($slipRow['student_name']) ?></div>
            <div style="font-size:0.8rem;color:#334155;">Roll: <strong><?= e($slipRow['roll_no']) ?></strong> &bull; Perm. Reg: <strong><?= e($slipRow['permanent_reg_no'] !== '' ? $slipRow['permanent_reg_no'] : 'N/A') ?></strong></div>
            <div style="margin-top:5px;display:flex;gap:6px;flex-wrap:wrap;">
              <span class="ace-pill ace-red"><?= e($slipRow['course_code']) ?> &bull; Sem <?= e((string) $slipRow['semester']) ?></span>
              <span class="ace-pill ace-ok">Fee: &#8377;<?= e(number_format((int) ($slipRow['fee_amount'] ?? 0))) ?> (<?= e((string) ($slipRow['payment_status'] ?? 'Unpaid')) ?>)</span>
            </div>
          </div>
        </div>
        <div style="text-align:center;">
          <div class="ace-sbox"><?= $slipSig !== '' ? ('<img src="' . e($slipSig) . '" alt="Signature">') : 'No signature' ?></div>
          <div style="font-size:0.67rem;font-weight:700;color:#205856;margin-top:3px;text-transform:uppercase;">Candidate Signature</div>
        </div>
      </div>

      <div class="table-wrap">
        <table>
          <tbody>
            <tr><th style="width:28%;">Enrollment Reference</th><td><code><?= e($slipRow['enrollment_ref']) ?></code></td></tr>
            <tr><th>Razorpay Payment ID</th><td><code><?= e(($slipRow['razorpay_payment_id'] ?? '') !== '' ? $slipRow['razorpay_payment_id'] : 'Pending') ?></code></td></tr>
            <tr><th>ABC / APAAR ID (KNU)</th><td><strong style="color:#205856;"><?= e($slipRow['abc_id']) ?></strong></td></tr>
            <?php foreach ($sDivs as $dk => $dv):
              $lbl = ucwords(str_replace(['div', '_'], ['Div ', ' '], (string) $dk));
              $val = is_array($dv) ? implode(' | ', array_filter(array_map(static fn($k, $v) => is_int($k) ? (string) $v : (is_array($v) ? implode(', ', $v) : ($v !== '' ? ucwords(str_replace('_', ' ', (string) $k)) . ': ' . $v : '')), array_keys($dv), $dv))) : (string) $dv;
            ?>
              <tr><th><?= e($lbl) ?></th><td style="font-size:0.78rem;"><?= e($val !== '' ? $val : '—') ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="no-print" style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <a href="academic_enrollment.php" class="ace-btn-out">Close Slip</a>
        <button type="button" onclick="window.print();" class="ace-btn-pri" style="height:34px;font-size:0.8rem;">Print / Save PDF</button>
      </div>
    </section>
  <?php endif; ?>

  <?php if ($isStudent): ?>
    <section class="ace-hero no-print">
      <div class="ace-hero-brand">
        <div class="ace-logo"><?= riit_logo_markup() ?></div>
        <div class="ace-logo"><?= riit_knu_logo_markup() ?></div>
        <div>
          <div style="font-weight:800;font-size:1.06rem;">Academic-cum-Enrollment Form (20 Divisions)</div>
          <div style="font-size:0.77rem;opacity:0.9;">Enter Permanent Reg No to auto-fetch photo, details, Major, Minor &amp; 2 Supporting Courses + Razorpay Fee</div>
        </div>
      </div>
      <span class="ace-pill" style="background:#fff;color:#205856;">BCA &amp; BBA • Sem 1–8</span>
    </section>

    <section class="ace-wizard-head no-print" aria-label="Enrollment progress">
      <div class="ace-wiz-meta">
        <strong id="aceStepLabel">Step 1 of 5 &mdash; Identity, Program &amp; ABC Verification (Divisions 01&ndash;04)</strong>
        <span class="ace-wiz-pct" id="acePctBadge">20% Complete</span>
      </div>
      <div class="ace-prog-track"><div class="ace-prog-fill" id="aceProgFill"></div></div>
      <div class="ace-stepper" id="aceStepper">
        <button type="button" class="ace-st-btn is-active" data-step="1"><span class="ace-st-num">1</span><span class="ace-st-lbl">Identity &amp; ABC<span class="ace-st-sub">Div 01&ndash;04</span></span></button>
        <button type="button" class="ace-st-btn" data-step="2" disabled><span class="ace-st-num">2</span><span class="ace-st-lbl">Personal &amp; Family<span class="ace-st-sub">Div 05&ndash;08</span></span></button>
        <button type="button" class="ace-st-btn" data-step="3" disabled><span class="ace-st-num">3</span><span class="ace-st-lbl">Courses &amp; Subjects<span class="ace-st-sub">Div 09&ndash;12</span></span></button>
        <button type="button" class="ace-st-btn" data-step="4" disabled><span class="ace-st-num">4</span><span class="ace-st-lbl">Records &amp; Docs<span class="ace-st-sub">Div 13&ndash;19</span></span></button>
        <button type="button" class="ace-st-btn" data-step="5" disabled><span class="ace-st-num">5</span><span class="ace-st-lbl">Fee &amp; Razorpay<span class="ace-st-sub">Div 20</span></span></button>
      </div>
    </section>

    <div id="aceStepErr" class="ace-step-err no-print" role="alert"></div>

    <form method="post" action="academic_enrollment.php" class="no-print" id="aceForm" autocomplete="off" novalidate style="display:flex;flex-direction:column;gap:14px;">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="form_action" value="submit">

      <!-- ==================== STEP 1: Divisions 01–04 ==================== -->
      <div class="ace-step-pane is-active" data-step="1">

      <!-- Division 1: Manual Permanent Reg No -> Auto-Fetch Name, Photo, Signature & Details -->
      <section class="ace-div" id="div-1">
        <div class="ace-div-hd"><span class="ace-num">01</span><div><h3>Permanent Registration Number &amp; Auto-Fetch Details</h3><span>Enter your Permanent Reg No to automatically fetch your photo, signature, details &amp; subjects</span></div></div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:10px;">
          <div class="ace-f" style="flex:1;min-width:240px;">
            <label for="ace_perm_reg">Enter Your Permanent Registration Number *</label>
            <input id="ace_perm_reg" name="permanent_reg_no" value="" placeholder="e.g. RIIT/REG/2026/00001" autocomplete="off" required>
          </div>
          <button type="button" id="aceFetchBtn" class="ace-btn-pri">Fetch Details &amp; Subjects</button>
        </div>
        <div id="aceFetchMsg"></div>

        <div id="acePhotoPreview" class="ace-photo-card" style="display:none;">
          <div style="display:flex;align-items:center;gap:14px;">
            <div class="ace-pbox" id="acePhotoBox">S</div>
            <div>
              <div id="acePrevName" style="font-size:1.05rem;font-weight:800;color:#163d3b;">Student</div>
              <div id="acePrevMeta" style="font-size:0.79rem;color:#475569;"></div>
            </div>
          </div>
          <div style="text-align:center;">
            <div class="ace-sbox" id="aceSigBox">Signature</div>
            <div style="font-size:0.67rem;font-weight:700;color:#205856;margin-top:3px;text-transform:uppercase;">Candidate Signature</div>
          </div>
        </div>

        <div class="ace-grid" style="margin-top:12px;">
          <div class="ace-f"><label>Student Full Name *</label><input id="ace_student_name" name="student_name" value="" required></div>
          <div class="ace-f"><label>College Roll Number *</label><input id="ace_roll_no" name="roll_no" value="" required></div>
          <div class="ace-f" style="grid-column:1 / -1;"><label>KNU University Registration No</label><input id="ace_knu_reg" name="knu_reg_no" value=""></div>
        </div>
      </section>

      <!-- Division 2 -->
      <section class="ace-div" id="div-2">
        <div class="ace-div-hd"><span class="ace-num">02</span><div><h3>Academic Program &amp; Enrolled Course</h3><span>Auto-updates Major, Minor, 2 Supporting Courses &amp; live Razorpay Fee</span></div></div>
        <div class="ace-f">
          <label for="aceCourseSel">Course / Program *</label>
          <select id="aceCourseSel" name="course_id" required>
            <option value="">-- Select Course (BCA / BBA / Others) --</option>
            <?php foreach ($courses as $c): ?>
              <option value="<?= e((string) $c['id']) ?>"><?= e($c['code'] . ' — ' . $c['name'] . ' (' . $c['duration_years'] . ' Yrs / ' . $c['total_semesters'] . ' Sems)') ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </section>

      <!-- Division 3 -->
      <section class="ace-div" id="div-3">
        <div class="ace-div-hd"><span class="ace-num">03</span><div><h3>Session, Semester &amp; Batch Details</h3><span>Changing Semester (1–8) automatically updates subjects &amp; fee</span></div></div>
        <div class="ace-grid-3">
          <div class="ace-f"><label>Academic Session *</label><input id="ace_session" name="academic_session" value="<?= e(date('Y') . '-' . ((int) date('Y') + 1)) ?>" required></div>
          <div class="ace-f">
            <label for="aceSemSel">Current Semester (1 to 8) *</label>
            <select id="aceSemSel" name="semester" required>
              <option value="">-- Select Semester --</option>
              <?php for ($s = 1; $s <= 8; $s++): ?>
                <option value="<?= e((string) $s) ?>">Semester <?= e((string) $s) ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <div class="ace-f"><label>Batch Year</label><input id="ace_batch" name="batch_year" value=""></div>
          <div class="ace-f"><label>Admission Type</label><select id="ace_adm_type" name="admission_type"><option>Regular</option><option>Lateral Entry</option><option>Transfer</option></select></div>
        </div>
      </section>

      <!-- Division 4 -->
      <section class="ace-div" id="div-4">
        <div class="ace-div-hd"><span class="ace-num">04</span><div><h3>ABC / APAAR ID (Kazi Nazrul University Mandatory)</h3><span>12-digit Academic Bank of Credits ID required by KNU notice</span></div></div>
        <div class="ace-grid">
          <div class="ace-f"><label>12-Digit ABC / APAAR ID *</label><input id="aceAbc" name="abc_id" inputmode="numeric" maxlength="12" pattern="\d{12}" value="" placeholder="Enter 12-digit numeric ABC / APAAR ID" required></div>
          <div class="ace-f"><label>DigiLocker Verification</label><select name="digilocker_verified"><option>Yes — Linked to DigiLocker</option><option>Pending Verification</option></select></div>
        </div>
      </section>
      <div class="ace-step-nav">
        <span style="font-size:0.78rem;color:#64748b;">Complete Divisions 01&ndash;04 (incl. 12-digit ABC ID) to unlock Step 2.</span>
        <button type="button" class="ace-btn-pri js-ace-next" data-next="2">Save &amp; Continue to Step 2 &rarr;</button>
      </div>
      </div>

      <!-- ==================== STEP 2: Divisions 05–08 ==================== -->
      <div class="ace-step-pane" data-step="2">

      <!-- Division 5 -->
      <section class="ace-div" id="div-5">
        <div class="ace-div-hd"><span class="ace-num">05</span><div><h3>Personal Profile &amp; Demographics</h3><span>Auto-filled from your registration record</span></div></div>
        <div class="ace-grid-3">
          <div class="ace-f"><label>Date of Birth</label><input id="ace_dob" type="date" name="dob"></div>
          <div class="ace-f"><label>Gender</label><input id="ace_gender" name="gender"></div>
          <div class="ace-f"><label>Nationality</label><input id="ace_nationality" name="nationality" value="Indian"></div>
          <div class="ace-f"><label>Blood Group</label><input id="ace_blood" name="blood_group"></div>
          <div class="ace-f"><label>Category</label><input id="ace_category" name="category"></div>
          <div class="ace-f"><label>Religion</label><input id="ace_religion" name="religion"></div>
        </div>
      </section>

      <!-- Division 6 -->
      <section class="ace-div" id="div-6">
        <div class="ace-div-hd"><span class="ace-num">06</span><div><h3>Contact &amp; Communication Details</h3><span>Email, phone &amp; WhatsApp alerts</span></div></div>
        <div class="ace-grid">
          <div class="ace-f"><label>Email Address</label><input id="ace_email" type="email" name="email"></div>
          <div class="ace-f"><label>Primary Mobile</label><input id="ace_phone" name="phone"></div>
          <div class="ace-f"><label>Alternate Mobile</label><input id="ace_alt_phone" name="alt_phone"></div>
          <div class="ace-f"><label>WhatsApp Number</label><input id="ace_whatsapp" name="whatsapp"></div>
        </div>
      </section>

      <!-- Division 7 -->
      <section class="ace-div" id="div-7">
        <div class="ace-div-hd"><span class="ace-num">07</span><div><h3>Residential &amp; Permanent Address</h3><span>Current &amp; permanent home details</span></div></div>
        <div class="ace-grid">
          <div class="ace-f" style="grid-column:1 / -1;"><label>Present Address</label><input id="ace_pres_addr" name="present_address"></div>
          <div class="ace-f"><label>District</label><input id="ace_dist" name="district"></div>
          <div class="ace-f"><label>State</label><input id="ace_state" name="state" value="West Bengal"></div>
          <div class="ace-f"><label>PIN Code</label><input id="ace_pin" name="pin_code"></div>
          <div class="ace-f"><label>Permanent Address</label><input id="ace_perm_addr" name="permanent_address"></div>
        </div>
      </section>

      <!-- Division 8 -->
      <section class="ace-div" id="div-8">
        <div class="ace-div-hd"><span class="ace-num">08</span><div><h3>Parents &amp; Guardian Information</h3><span>Auto-filled from your registration record</span></div></div>
        <div class="ace-grid-3">
          <div class="ace-f"><label>Father's Name</label><input id="ace_father" name="father_name"></div>
          <div class="ace-f"><label>Father's Occupation</label><input id="ace_father_occ" name="father_occ"></div>
          <div class="ace-f"><label>Mother's Name</label><input id="ace_mother" name="mother_name"></div>
          <div class="ace-f"><label>Mother's Occupation</label><input id="ace_mother_occ" name="mother_occ"></div>
          <div class="ace-f"><label>Guardian Name</label><input id="ace_gname" name="guardian_name"></div>
          <div class="ace-f"><label>Guardian Phone</label><input id="ace_gphone" name="guardian_phone"></div>
        </div>
      </section>
      <div class="ace-step-nav">
        <button type="button" class="ace-btn-out js-ace-prev" data-prev="1">&larr; Back to Step 1</button>
        <button type="button" class="ace-btn-pri js-ace-next" data-next="3">Save &amp; Continue to Step 3 &rarr;</button>
      </div>
      </div>

      <!-- ==================== STEP 3: Divisions 09–12 ==================== -->
      <div class="ace-step-pane" data-step="3">

      <!-- Division 9: AUTO Major Courses -->
      <section class="ace-div" id="div-9">
        <div class="ace-div-hd"><span class="ace-num">09</span><div><h3>Major / Core Courses (Auto-Assigned)</h3><span id="aceMajorSub">Automatically updated by Course &amp; Semester (BCA / BBA)</span></div></div>
        <div class="ace-auto-wrap" id="aceMajorBox"><span style="font-size:0.8rem;color:#64748b;">Enter Permanent Reg No or choose Course &amp; Semester (1&ndash;8) to auto-load Major courses.</span></div>
      </section>

      <!-- Division 10: AUTO Minor Courses -->
      <section class="ace-div" id="div-10">
        <div class="ace-div-hd"><span class="ace-num">10</span><div><h3>Minor / Allied Courses (Auto-Assigned)</h3><span id="aceMinorSub">Automatically updated by Course &amp; Semester (BCA / BBA)</span></div></div>
        <div class="ace-auto-wrap" id="aceMinorBox"><span style="font-size:0.8rem;color:#64748b;">Enter Permanent Reg No or choose Course &amp; Semester (1&ndash;8) to auto-load Minor courses.</span></div>
      </section>

      <!-- Division 11: AUTO EXACTLY 2 Supporting Courses -->
      <section class="ace-div" id="div-11">
        <div class="ace-div-hd"><span class="ace-num">11</span><div><h3>Supporting Courses — 2 Mandatory Papers (Auto-Assigned)</h3><span id="aceSupSub">Exactly 2 supporting courses auto-assigned for your BCA / BBA semester</span></div></div>
        <div class="ace-auto-wrap" id="aceSupBox"><span style="font-size:0.8rem;color:#64748b;">Enter Permanent Reg No or choose Course &amp; Semester (1&ndash;8) to auto-load your 2 Supporting courses.</span></div>
      </section>

      <!-- Division 12 -->
      <section class="ace-div" id="div-12">
        <div class="ace-div-hd"><span class="ace-num">12</span><div><h3>Value-Added &amp; Skill Enhancement Courses (VAC / SEC)</h3><span>Optional skill modules for this academic term</span></div></div>
        <div class="ace-chk-grid">
          <?php foreach ($vacOptions as $vo): ?>
            <label class="ace-chk"><input type="checkbox" name="vac_courses[]" value="<?= e($vo) ?>"><span><?= e($vo) ?></span></label>
          <?php endforeach; ?>
        </div>
      </section>
      <div class="ace-step-nav">
        <button type="button" class="ace-btn-out js-ace-prev" data-prev="2">&larr; Back to Step 2</button>
        <button type="button" class="ace-btn-pri js-ace-next" data-next="4">Save &amp; Continue to Step 4 &rarr;</button>
      </div>
      </div>

      <!-- ==================== STEP 4: Divisions 13–19 ==================== -->
      <div class="ace-step-pane" data-step="4">

      <!-- Division 13 -->
      <section class="ace-div" id="div-13">
        <div class="ace-div-hd"><span class="ace-num">13</span><div><h3>Previous Semester / Qualification Record</h3><span>Last completed exam details</span></div></div>
        <div class="ace-grid">
          <div class="ace-f"><label>Last Exam Passed</label><input id="ace_last_exam" name="last_exam"></div>
          <div class="ace-f"><label>Board / University</label><input id="ace_board" name="board_univ" value="Kazi Nazrul University"></div>
          <div class="ace-f"><label>Passing Year</label><input id="ace_pass_yr" name="passing_year"></div>
          <div class="ace-f"><label>SGPA / CGPA / %</label><input id="ace_score" name="score_sgpa"></div>
        </div>
      </section>

      <!-- Division 14 -->
      <section class="ace-div" id="div-14">
        <div class="ace-div-hd"><span class="ace-num">14</span><div><h3>Backlog / Supplementary Paper Declaration</h3><span>Declare any pending papers</span></div></div>
        <div class="ace-grid-3">
          <div class="ace-f"><label>Any Active Backlog?</label><select name="has_backlog"><option>No</option><option>Yes</option></select></div>
          <div class="ace-f"><label>Paper Code / Subject</label><input name="backlog_papers" placeholder="None"></div>
          <div class="ace-f"><label>Attempt No</label><input name="attempt_no" placeholder="N/A"></div>
        </div>
      </section>

      <!-- Division 15 -->
      <section class="ace-div" id="div-15">
        <div class="ace-div-hd"><span class="ace-num">15</span><div><h3>Internal Assessment &amp; Practical Lab Readiness</h3><span>Lab group &amp; project track</span></div></div>
        <div class="ace-grid-3">
          <div class="ace-f"><label>Preferred Lab Group</label><select name="lab_group"><option>Group A</option><option>Group B</option><option>Group C</option></select></div>
          <div class="ace-f"><label>Project / Internship Track</label><input name="project_track" placeholder="e.g. Web Dev / Finance"></div>
          <div class="ace-f"><label>Seminar Topic</label><input name="seminar_topic" placeholder="Optional"></div>
        </div>
      </section>

      <!-- Division 16 -->
      <section class="ace-div" id="div-16">
        <div class="ace-div-hd"><span class="ace-num">16</span><div><h3>Digital Library, ERP &amp; Campus Facilities</h3><span>Hostel, bus &amp; library options</span></div></div>
        <div class="ace-grid">
          <div class="ace-f"><label>Digital Library</label><select name="digital_library"><option>Yes</option><option>No</option></select></div>
          <div class="ace-f"><label>Hostel Required?</label><select name="hostel_required"><option>No</option><option>Yes</option></select></div>
          <div class="ace-f"><label>College Transport?</label><select name="transport_required"><option>No</option><option>Yes</option></select></div>
          <div class="ace-f"><label>Boarding Stop</label><input name="boarding_stop" placeholder="Optional"></div>
        </div>
      </section>

      <!-- Division 17 -->
      <section class="ace-div" id="div-17">
        <div class="ace-div-hd"><span class="ace-num">17</span><div><h3>Scholarship, Concession &amp; Bank Reference</h3><span>Swami Vivekananda / Oasis / Institutional aid</span></div></div>
        <div class="ace-grid">
          <div class="ace-f"><label>Scholarship Scheme</label><select name="scholarship_scheme"><option>None</option><option>SVMCM (Swami Vivekananda)</option><option>OASIS Scholarship</option><option>Kanyashree</option><option>RIIT Merit Concession</option></select></div>
          <div class="ace-f"><label>Application Ref ID</label><input name="scholarship_ref" placeholder="Optional"></div>
          <div class="ace-f"><label>Bank Name</label><input name="bank_name" placeholder="Optional"></div>
          <div class="ace-f"><label>Account Last 4 Digits</label><input name="acct_last4" maxlength="4" inputmode="numeric" placeholder="e.g. 4821"></div>
        </div>
      </section>

      <!-- Division 18 -->
      <section class="ace-div" id="div-18">
        <div class="ace-div-hd"><span class="ace-num">18</span><div><h3>Co-Curricular, NSS / NCC &amp; Sports Profile</h3><span>Campus activity &amp; club enrollment</span></div></div>
        <div class="ace-grid-3">
          <div class="ace-f"><label>NSS / NCC Unit</label><select name="nss_ncc"><option>None</option><option>NSS Volunteer</option><option>NCC Cadet</option></select></div>
          <div class="ace-f"><label>Club / Sports Interest</label><input name="club_interest" placeholder="e.g. Coding Club"></div>
          <div class="ace-f"><label>Achievements</label><input name="achievements" placeholder="Optional"></div>
        </div>
      </section>

      <!-- Division 19 -->
      <section class="ace-div" id="div-19">
        <div class="ace-div-hd"><span class="ace-num">19</span><div><h3>Document Readiness &amp; Verification Checklist</h3><span>Tick all documents ready for verification</span></div></div>
        <div class="ace-chk-grid">
          <?php foreach ($docCheckItems as $dk => $dl): ?>
            <label class="ace-chk"><input type="checkbox" name="<?= e($dk) ?>" value="1"><span><?= e($dl) ?></span></label>
          <?php endforeach; ?>
        </div>
      </section>
      <div class="ace-step-nav">
        <button type="button" class="ace-btn-out js-ace-prev" data-prev="3">&larr; Back to Step 3</button>
        <button type="button" class="ace-btn-pri js-ace-next" data-next="5">Save &amp; Continue to Step 5 (Payment) &rarr;</button>
      </div>
      </div>

      <!-- ==================== STEP 5: Division 20 ==================== -->
      <div class="ace-step-pane" data-step="5">

      <!-- Division 20: Automatic Fee Calculation + Razorpay Payment + Final Declaration -->
      <section class="ace-div" id="div-20" style="border:2px solid #205856;background:#f4f8f7;">
        <div class="ace-div-hd"><span class="ace-num">20</span><div><h3>Automatic Fee Calculation, Declaration &amp; Razorpay Payment</h3><span>Exact fee auto-calculated from Fee Structure (incl. ₹10/day penalty + ₹25/day RZP charge if overdue)</span></div></div>

        <div class="ace-fee-box" id="aceFeeBox">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;gap:8px;flex-wrap:wrap;">
            <strong id="aceFeeTitle" style="color:#163d3b;">Automatic Fee Breakdown</strong>
            <span id="aceFeeBadge" class="ace-pill ace-blue">Awaiting Course &amp; Semester</span>
          </div>
          <div id="aceFeeRows" style="font-size:0.82rem;color:#64748b;">Enter Permanent Reg No or select Course &amp; Semester (1&ndash;8) above to calculate your exact payable fee automatically.</div>
          <div class="ace-ftot">
            <span>Total Payable Amount</span>
            <span id="aceFeeTotal">&#8377;0</span>
          </div>
        </div>

        <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
          <label class="ace-chk"><input type="checkbox" name="decl_antiragging" value="1" required><span>I pledge to abide by Anti-Ragging &amp; campus discipline rules of RIIT and KNU.</span></label>
          <label class="ace-chk"><input type="checkbox" name="decl_attendance" value="1" required><span>I understand that 75% attendance is mandatory for university examination eligibility.</span></label>
          <label class="ace-chk"><input type="checkbox" name="decl_consent" value="1" required><span>I declare that all details across Divisions 1&ndash;19, my 12-digit ABC/APAAR ID, and auto-assigned courses are correct.</span></label>
        </div>

        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
          <button type="button" class="ace-btn-out js-ace-prev" data-prev="4">&larr; Back to Step 4</button>
          <button type="submit" id="acePaySubmitBtn" class="ace-btn-pri" style="height:46px;padding:0 26px;font-size:0.95rem;">Proceed to Razorpay Payment &rarr;</button>
        </div>
      </section>
      </div>
    </form>
  <?php else: ?>
    <!-- STAFF KPI CARDS -->
    <section class="ace-kpi-grid no-print">
      <article class="ace-kpi"><div class="ace-kpi-lbl">Total Submissions</div><div class="ace-kpi-val"><?= e((string) $kpiTotal) ?></div></article>
      <article class="ace-kpi"><div class="ace-kpi-lbl">Paid via Razorpay</div><div class="ace-kpi-val" style="color:#15803d;"><?= e((string) $kpiPaid) ?></div></article>
      <article class="ace-kpi"><div class="ace-kpi-lbl">Approved</div><div class="ace-kpi-val" style="color:#1e40af;"><?= e((string) $kpiApp) ?></div></article>
      <article class="ace-kpi"><div class="ace-kpi-lbl">Pending / Other</div><div class="ace-kpi-val" style="color:#b45309;"><?= e((string) $kpiOther) ?></div></article>
    </section>
  <?php endif; ?>

  <!-- Records Table -->
  <section class="ace-div no-print">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
      <strong style="color:#163d3b;font-size:0.96rem;"><?= $isStudent ? 'My Academic-cum-Enrollment History' : 'All Academic-cum-Enrollment Submissions' ?></strong>
      <?php if ($isStaff): ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <input id="aceSearch" type="search" placeholder="Search name, roll, ref, ABC..." style="height:34px;border:1px solid #cddbd9;border-radius:9px;padding:0 10px;font-family:inherit;font-size:0.8rem;width:210px;">
          <a href="academic_enrollment.php?export=csv" class="ace-btn-out">&#8681; Export CSV</a>
        </div>
      <?php endif; ?>
    </div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Ref</th><th>Student / Roll</th><th>Course / Sem</th><th>ABC ID</th><th>Fee / Pay</th><th>Status</th><th style="text-align:right;">Action</th></tr></thead>
        <tbody id="aceTblBody">
          <?php if (empty($rows)): ?>
            <tr><td colspan="7" class="empty-state" style="text-align:center;padding:22px;">No Academic-cum-Enrollment forms submitted yet.</td></tr>
          <?php else: ?>
            <?php foreach ($rows as $r):
              $pCls = match ((string) $r['status']) {
                  'Approved' => 'ace-ok',
                  'Submitted' => 'ace-blue',
                  'Rejected' => 'ace-red',
                  default => 'ace-pen',
              };
              $blob = strtolower($r['enrollment_ref'] . ' ' . $r['student_name'] . ' ' . $r['roll_no'] . ' ' . $r['abc_id'] . ' ' . $r['course_code']);
            ?>
              <tr data-search="<?= e($blob) ?>">
                <td><strong><?= e($r['enrollment_ref']) ?></strong></td>
                <td><strong><?= e($r['student_name']) ?></strong><div style="font-size:0.71rem;color:#64748b;"><?= e($r['roll_no']) ?></div></td>
                <td><?= e($r['course_code']) ?> &bull; Sem <?= e((string) $r['semester']) ?></td>
                <td><code><?= e($r['abc_id']) ?></code></td>
                <td><strong>&#8377;<?= e(number_format((int) ($r['fee_amount'] ?? 0))) ?></strong><div style="font-size:0.69rem;color:<?= ($r['payment_status'] ?? '') === 'Paid' ? '#15803d' : '#b45309' ?>;font-weight:700;"><?= e((string) ($r['payment_status'] ?? 'Unpaid')) ?></div></td>
                <td><span class="ace-pill <?= e($pCls) ?>"><?= e($r['status']) ?></span></td>
                <td style="text-align:right;white-space:nowrap;">
                  <a href="academic_enrollment.php?slip=<?= e(urlencode((string) $r['enrollment_ref'])) ?>" class="ace-btn-out" style="height:28px;padding:0 9px;font-size:0.72rem;">Slip</a>
                  <?php if ($isStudent && ($r['payment_status'] ?? '') !== 'Paid'): ?>
                    <form method="post" action="academic_enrollment.php" style="display:inline;">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="form_action" value="pay_existing">
                      <input type="hidden" name="enrollment_id" value="<?= e((string) $r['id']) ?>">
                      <button type="submit" class="ace-btn-pri" style="height:28px;padding:0 10px;font-size:0.72rem;">Pay Now</button>
                    </form>
                  <?php endif; ?>
                  <?php if ($isStaff && $r['status'] !== 'Approved'): ?>
                    <form method="post" action="academic_enrollment.php" style="display:inline;">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="form_action" value="approve">
                      <input type="hidden" name="enrollment_id" value="<?= e((string) $r['id']) ?>">
                      <button type="submit" class="ace-btn-pri" style="height:28px;padding:0 9px;font-size:0.72rem;background:#15803d;">Approve</button>
                    </form>
                  <?php endif; ?>
                  <?php if ($isStaff && $r['status'] !== 'Rejected' && $r['status'] !== 'Approved'): ?>
                    <form method="post" action="academic_enrollment.php" style="display:inline;">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="form_action" value="reject">
                      <input type="hidden" name="enrollment_id" value="<?= e((string) $r['id']) ?>">
                      <button type="submit" class="ace-btn-out" style="height:28px;padding:0 9px;font-size:0.72rem;color:#b91c1c;border-color:#8ec7c0;">Reject</button>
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
  var curriculumMatrix = <?= json_encode($semCurriculumMatrix, JSON_UNESCAPED_UNICODE) ?>;
  var feeMatrix = <?= json_encode($semFeeMatrix, JSON_UNESCAPED_UNICODE) ?>;

  var regIn = document.getElementById('ace_perm_reg');
  var fetchBtn = document.getElementById('aceFetchBtn');
  var fetchMsg = document.getElementById('aceFetchMsg');
  var photoPreview = document.getElementById('acePhotoPreview');
  var photoBox = document.getElementById('acePhotoBox');
  var sigBox = document.getElementById('aceSigBox');
  var prevName = document.getElementById('acePrevName');
  var prevMeta = document.getElementById('acePrevMeta');

  var courseSel = document.getElementById('aceCourseSel');
  var semSel = document.getElementById('aceSemSel');
  var majorBox = document.getElementById('aceMajorBox');
  var minorBox = document.getElementById('aceMinorBox');
  var supBox = document.getElementById('aceSupBox');
  var feeTitle = document.getElementById('aceFeeTitle');
  var feeBadge = document.getElementById('aceFeeBadge');
  var feeRows = document.getElementById('aceFeeRows');
  var feeTotal = document.getElementById('aceFeeTotal');
  var payBtn = document.getElementById('acePaySubmitBtn');
  var abcEl = document.getElementById('aceAbc');

  function inr(n) { return '₹' + (Number(n) || 0).toLocaleString('en-IN'); }
  function esc(s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; }
  function setVal(id, v) { var el = document.getElementById(id); if (el && v != null && v !== '') el.value = String(v); }

  function renderChips(el, arr, cls) {
    if (!el) return;
    el.innerHTML = '';
    (arr || []).forEach(function (txt) {
      var sp = document.createElement('span');
      sp.className = 'ace-auto-chip ' + cls;
      sp.textContent = txt;
      el.appendChild(sp);
    });
  }

  function syncCurriculumAndFee() {
    if (!courseSel || !semSel) return;
    var cid = String(courseSel.value || '');
    var sem = String(semSel.value || '');
    if (!cid || !sem) return;

    var curr = (curriculumMatrix[cid] || {})[sem];
    if (curr) {
      renderChips(majorBox, curr.major, '');
      renderChips(minorBox, curr.minor, 'ace-auto-chip-minor');
      renderChips(supBox, curr.supporting, 'ace-auto-chip-sup');
    }

    var fee = (feeMatrix[cid] || {})[sem];
    if (fee && feeRows && feeTotal) {
      feeTitle.textContent = (fee.course_code || '') + ' — Semester ' + sem + ' Fee Breakdown';
      if (fee.overdue_days > 0) {
        feeBadge.className = 'ace-pill ace-red';
        feeBadge.textContent = 'Overdue ' + fee.overdue_days + 'd • Due ' + fee.due_date;
      } else {
        feeBadge.className = 'ace-pill ace-ok';
        feeBadge.textContent = fee.due_date ? ('On Time • Due ' + fee.due_date) : 'On Time';
      }
      feeRows.innerHTML = '';
      (fee.items || []).forEach(function (it) {
        var d = document.createElement('div');
        var late = it.label.indexOf('Late Payment Penalty') !== -1 || it.label.indexOf('Platform Charge') !== -1;
        d.className = 'ace-frow' + (late ? ' is-late' : '');
        var s1 = document.createElement('span'); s1.textContent = it.label;
        var s2 = document.createElement('strong'); s2.textContent = inr(it.amount);
        d.appendChild(s1); d.appendChild(s2);
        feeRows.appendChild(d);
      });
      feeTotal.textContent = inr(fee.total_inr);
      if (payBtn) payBtn.textContent = 'Proceed to Razorpay Payment (' + inr(fee.total_inr) + ') →';
    }
  }

  function runFetch() {
    if (!regIn || !fetchMsg) return;
    var q = (regIn.value || '').trim();
    if (!q) {
      fetchMsg.innerHTML = '<div class="ace-msg ace-msg-err">Please enter your Permanent Registration Number first.</div>';
      return;
    }
    fetchBtn.disabled = true;
    fetchBtn.textContent = 'Fetching...';
    fetch('academic_enrollment.php?action=lookup&reg=' + encodeURIComponent(q), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        fetchBtn.disabled = false;
        fetchBtn.textContent = 'Fetch Details & Subjects';
        if (!d || !d.ok) {
          fetchMsg.innerHTML = '<div class="ace-msg ace-msg-err">' + esc((d && d.error) || 'Could not find registration record.') + '</div>';
          if (photoPreview) photoPreview.style.display = 'none';
          return;
        }
        fetchMsg.innerHTML = '<div class="ace-msg ace-msg-ok">Auto-fetched profile, photo, signature, Major/Minor/2 Supporting courses &amp; exact fee for ' + esc(d.course_code) + ' Semester ' + esc(d.semester) + '!</div>';

        // Photo & Signature preview
        if (photoPreview) {
          photoBox.innerHTML = d.photo_url ? ('<img src="' + esc(d.photo_url) + '" alt="Student Photo">') : esc((d.student_name || 'S').charAt(0).toUpperCase());
          sigBox.innerHTML = d.signature_url ? ('<img src="' + esc(d.signature_url) + '" alt="Signature">') : 'No signature';
          prevName.textContent = d.student_name || '';
          prevMeta.textContent = 'Roll: ' + (d.roll_no || '') + ' • Reg: ' + (d.permanent_reg_no || '') + ' • ' + (d.course_code || '') + ' Sem ' + (d.semester || '');
          photoPreview.style.display = 'flex';
        }

        setVal('ace_student_name', d.student_name);
        setVal('ace_roll_no', d.roll_no);
        setVal('ace_knu_reg', d.knu_reg_no);
        setVal('ace_perm_reg', d.permanent_reg_no);
        if (courseSel && d.course_id) courseSel.value = String(d.course_id);
        if (semSel && d.semester) semSel.value = String(d.semester);
        setVal('ace_batch', d.batch_year);
        setVal('ace_dob', d.dob);
        setVal('ace_gender', d.gender);
        setVal('ace_nationality', d.nationality);
        setVal('ace_blood', d.blood_group);
        setVal('ace_category', d.category);
        setVal('ace_religion', d.religion);
        setVal('ace_email', d.email);
        setVal('ace_phone', d.phone);
        setVal('ace_alt_phone', d.alt_phone);
        setVal('ace_whatsapp', d.whatsapp);
        setVal('ace_pres_addr', d.address);
        setVal('ace_dist', d.district);
        setVal('ace_state', d.state);
        setVal('ace_pin', d.pin_code);
        setVal('ace_perm_addr', d.permanent_address);
        setVal('ace_father', d.father_name);
        setVal('ace_father_occ', d.father_occ);
        setVal('ace_mother', d.mother_name);
        setVal('ace_mother_occ', d.mother_occ);
        setVal('ace_gname', d.guardian_name);
        setVal('ace_gphone', d.guardian_phone);
        setVal('ace_last_exam', d.last_exam);
        setVal('ace_board', d.board_univ);
        setVal('ace_pass_yr', d.passing_year);
        setVal('ace_score', d.score_sgpa);

        syncCurriculumAndFee();
      })
      .catch(function () {
        fetchBtn.disabled = false;
        fetchBtn.textContent = 'Fetch Details & Subjects';
        fetchMsg.innerHTML = '<div class="ace-msg ace-msg-err">Network error while fetching details.</div>';
      });
  }

  if (fetchBtn) fetchBtn.addEventListener('click', runFetch);
  if (regIn) regIn.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); runFetch(); } });
  if (courseSel) courseSel.addEventListener('change', syncCurriculumAndFee);
  if (semSel) semSel.addEventListener('change', syncCurriculumAndFee);
  if (abcEl) abcEl.addEventListener('input', function () { abcEl.value = abcEl.value.replace(/\D+/g, '').slice(0, 12); });

  // Strict Multi-Step Gated Wizard Controller (Step 1 -> 5)
  var stepTitles = {
    1: 'Step 1 of 5 — Identity, Program & ABC Verification (Divisions 01–04)',
    2: 'Step 2 of 5 — Personal, Contact, Address & Parents (Divisions 05–08)',
    3: 'Step 3 of 5 — Major, Minor, 2 Supporting & VAC Courses (Divisions 09–12)',
    4: 'Step 4 of 5 — Qualification, Labs, Facilities & Documents (Divisions 13–19)',
    5: 'Step 5 of 5 — Auto Fee Breakdown, Declaration & Razorpay Payment (Division 20)'
  };
  var panes = document.querySelectorAll('.ace-step-pane');
  var stBtns = document.querySelectorAll('.ace-st-btn');
  var errBox = document.getElementById('aceStepErr');
  var stepLbl = document.getElementById('aceStepLabel');
  var pctBadge = document.getElementById('acePctBadge');
  var progFill = document.getElementById('aceProgFill');
  var maxUnlocked = 1;
  var activeStep = 1;

  function clearErr() {
    if (errBox) { errBox.textContent = ''; errBox.classList.remove('is-show'); }
    document.querySelectorAll('.ace-invalid').forEach(function (el) { el.classList.remove('ace-invalid'); });
  }
  function showErr(msg, el) {
    if (errBox) { errBox.textContent = msg; errBox.classList.add('is-show'); errBox.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
    if (el) { el.classList.add('ace-invalid'); try { el.focus(); } catch (e) {} }
  }
  function val(id) { var el = document.getElementById(id); return el ? (el.value || '').trim() : ''; }

  function validateStep(n) {
    clearErr();
    if (n === 1) {
      if (!val('ace_perm_reg')) { showErr('Step 1: Please enter your Permanent Registration Number.', document.getElementById('ace_perm_reg')); return false; }
      if (!val('ace_student_name')) { showErr('Step 1: Student Full Name is required (click "Fetch Details & Subjects").', document.getElementById('ace_student_name')); return false; }
      if (!val('ace_roll_no')) { showErr('Step 1: College Roll Number is required.', document.getElementById('ace_roll_no')); return false; }
      if (!val('aceCourseSel')) { showErr('Step 1: Please choose your Course / Program (Division 02).', document.getElementById('aceCourseSel')); return false; }
      if (!val('ace_session')) { showErr('Step 1: Academic Session is required (Division 03).', document.getElementById('ace_session')); return false; }
      if (!val('aceSemSel')) { showErr('Step 1: Please select your Current Semester 1–8 (Division 03).', document.getElementById('aceSemSel')); return false; }
      if (!/^\d{12}$/.test(val('aceAbc'))) { showErr('Step 1 (Division 04 — KNU Mandatory): Please enter an exact 12-digit numeric ABC / APAAR ID.', document.getElementById('aceAbc')); return false; }
      return true;
    }
    if (n === 2) {
      if (!val('ace_dob')) { showErr('Step 2: Please enter your Date of Birth (Division 05).', document.getElementById('ace_dob')); return false; }
      if (!val('ace_email')) { showErr('Step 2: Please enter your Email Address (Division 06).', document.getElementById('ace_email')); return false; }
      if (!val('ace_phone')) { showErr('Step 2: Please enter your Primary Mobile Number (Division 06).', document.getElementById('ace_phone')); return false; }
      if (!val('ace_pres_addr')) { showErr('Step 2: Please enter your Present Address (Division 07).', document.getElementById('ace_pres_addr')); return false; }
      if (!val('ace_father') && !val('ace_gname')) { showErr('Step 2: Please enter Father\'s Name or Guardian Name (Division 08).', document.getElementById('ace_father')); return false; }
      return true;
    }
    if (n === 3) {
      if (!val('aceCourseSel') || !val('aceSemSel')) { showErr('Step 3: Course & Semester must be selected to load Major, Minor & 2 Supporting Courses.'); return false; }
      syncCurriculumAndFee();
      return true;
    }
    if (n === 4) {
      if (!val('ace_last_exam')) { showErr('Step 4: Please enter your Last Exam Passed (Division 13).', document.getElementById('ace_last_exam')); return false; }
      var docChecks = document.querySelectorAll('#div-19 input[type="checkbox"]:checked');
      if (!docChecks.length) { showErr('Step 4: Please tick at least one ready document in Division 19 (Document Checklist).'); return false; }
      return true;
    }
    return true;
  }

  function goToStep(step) {
    if (step < 1 || step > 5 || step > maxUnlocked) return;
    activeStep = step;
    panes.forEach(function (p) { p.classList.toggle('is-active', Number(p.getAttribute('data-step')) === step); });
    stBtns.forEach(function (b) {
      var bn = Number(b.getAttribute('data-step'));
      var num = b.querySelector('.ace-st-num');
      b.classList.toggle('is-active', bn === step);
      b.classList.toggle('is-done', bn < maxUnlocked && bn !== step);
      b.disabled = bn > maxUnlocked;
      if (num) num.textContent = (bn < maxUnlocked && bn !== step) ? '✓' : String(bn);
    });
    if (stepLbl) stepLbl.textContent = stepTitles[step] || '';
    var pct = Math.round((step / 5) * 100);
    if (pctBadge) pctBadge.textContent = pct + '% Complete';
    if (progFill) progFill.style.width = pct + '%';
    if (step === 3 || step === 5) syncCurriculumAndFee();
    clearErr();
    var wh = document.querySelector('.ace-wizard-head');
    if (wh) wh.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  document.querySelectorAll('.js-ace-next').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var nxt = Number(btn.getAttribute('data-next'));
      if (validateStep(activeStep)) {
        if (nxt > maxUnlocked) maxUnlocked = nxt;
        goToStep(nxt);
      }
    });
  });
  document.querySelectorAll('.js-ace-prev').forEach(function (btn) {
    btn.addEventListener('click', function () {
      goToStep(Number(btn.getAttribute('data-prev')));
    });
  });
  stBtns.forEach(function (b) {
    b.addEventListener('click', function () {
      var target = Number(b.getAttribute('data-step'));
      if (target <= maxUnlocked) {
        if (target > activeStep && !validateStep(activeStep)) return;
        goToStep(target);
      }
    });
  });

  var aceFormEl = document.getElementById('aceForm');
  if (aceFormEl) {
    aceFormEl.addEventListener('submit', function (e) {
      for (var s = 1; s <= 4; s++) {
        if (!validateStep(s)) { e.preventDefault(); goToStep(s); return false; }
      }
      var d1 = aceFormEl.querySelector('input[name="decl_antiragging"]');
      var d2 = aceFormEl.querySelector('input[name="decl_attendance"]');
      var d3 = aceFormEl.querySelector('input[name="decl_consent"]');
      if (!d1 || !d1.checked || !d2 || !d2.checked || !d3 || !d3.checked) {
        e.preventDefault();
        showErr('Step 5 (Division 20): Please accept all 3 declarations before proceeding to Razorpay payment.');
        return false;
      }
    });
  }

  var sEl = document.getElementById('aceSearch');
  var rows = document.querySelectorAll('#aceTblBody tr[data-search]');
  if (sEl) {
    sEl.addEventListener('input', function () {
      var q = sEl.value.trim().toLowerCase();
      rows.forEach(function (tr) {
        tr.style.display = (!q || (tr.getAttribute('data-search') || '').indexOf(q) !== -1) ? '' : 'none';
      });
    });
  }
})();
</script>
<?php
riit_render_footer();
