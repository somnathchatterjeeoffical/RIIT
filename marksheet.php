<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$isStudent = riit_is_student($user);
$isGuardian = riit_is_guardian($user);
$isTeacher = riit_is_teacher($user);
$isAdminOrPrin = riit_is_admin($user) || riit_is_principal($user);
$canManage = $isTeacher; // Full marksheet CRUD control belongs strictly to Teacher
$isReadOnlyViewer = ($isStudent || $isGuardian);

$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);

// Grading Scale with Minimum 70% Passing Criteria (above 70% auto-highlighted & blinking)
function riit_knu_grade(float $pct, bool $isAbsent = false): array
{
    if ($isAbsent) return ['Ab', 0];
    if ($pct >= 90) return ['O', 10];
    if ($pct >= 80) return ['A+', 9];
    if ($pct >= 70) return ['A', 8];
    return ['F', 0];
}

function riit_ms_paper_vals(array $s): array
{
    $theory = array_key_exists('theory', $s)
        ? ($s['theory'] === null ? null : (int) $s['theory'])
        : ((($s['theory_ca'] ?? null) !== null || ($s['theory_ese'] ?? null) !== null)
            ? ((int) ($s['theory_ca'] ?? 0) + (int) ($s['theory_ese'] ?? 0)) : null);
    $practical = array_key_exists('practical', $s)
        ? ($s['practical'] === null ? null : (int) $s['practical'])
        : ((($s['prac_ca'] ?? null) !== null || ($s['prac_ese'] ?? null) !== null)
            ? ((int) ($s['prac_ca'] ?? 0) + (int) ($s['prac_ese'] ?? 0)) : null);
    $assignment = ($s['assignment'] ?? null) !== null ? (int) $s['assignment'] : null;
    $pracExam = array_key_exists('prac_exam', $s)
        ? ($s['prac_exam'] === null ? null : (int) $s['prac_exam'])
        : (($s['project'] ?? null) !== null ? (int) $s['project'] : null);
    $viva = ($s['viva'] ?? null) !== null ? (int) $s['viva'] : null;
    return [
        'theory' => $theory,
        'practical' => $practical,
        'assignment' => $assignment,
        'prac_exam' => $pracExam,
        'viva' => $viva,
    ];
}

function riit_roman_sem(int $sem): string
{
    return match ($sem) {
        1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV',
        5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII',
        default => (string) $sem,
    };
}

function riit_ms_photo_url(PDO $pdo, array $ms): string
{
    $regId = (int) ($ms['registration_id'] ?? 0);
    if ($regId <= 0 && !empty($ms['roll_no'])) {
        $q = $pdo->prepare('SELECT id FROM student_registrations WHERE LOWER(roll_no) = LOWER(?) LIMIT 1');
        $q->execute([(string) $ms['roll_no']]);
        $regId = (int) ($q->fetchColumn() ?: 0);
    }
    if ($regId > 0) {
        $q2 = $pdo->prepare('SELECT documents_json FROM student_registrations WHERE id = ? LIMIT 1');
        $q2->execute([$regId]);
        $d = json_decode((string) ($q2->fetchColumn() ?: '{}'), true);
        if (is_array($d) && !empty($d['profile_photo']['path'])) {
            return 'view_upload.php?type=doc&field=profile_photo&reg_id=' . $regId;
        }
    }
    if (!empty($ms['student_id'])) {
        $q3 = $pdo->prepare('SELECT profile_photo FROM students WHERE id = ? LIMIT 1');
        $q3->execute([(int) $ms['student_id']]);
        if ((string) ($q3->fetchColumn() ?: '') !== '') {
            return 'view_upload.php?type=student_photo&sid=' . (int) $ms['student_id'];
        }
    }
    return '';
}

function riit_ms_qr_url(string $permReg, string $rollNo): string
{
    $permReg = trim($permReg);
    $rollNo = trim($rollNo);
    if ($permReg === '' || $rollNo === '') return '';
    return 'qr.php?reg=' . urlencode($permReg) . '&sig=' . urlencode(riit_slip_signature($permReg, $rollNo));
}

function riit_compute_student_cgpa(PDO $pdo, string $rollNo): ?array
{
    $q = $pdo->prepare('SELECT semester, sgpa, subjects_marks_json FROM marksheets WHERE LOWER(roll_no) = LOWER(?) ORDER BY semester ASC, id DESC');
    $q->execute([$rollNo]);
    $all = $q->fetchAll();
    if (empty($all)) return null;
    $seen = []; $sumW = 0.0; $sumC = 0.0;
    foreach ($all as $row) {
        $sm = (int) $row['semester'];
        if (isset($seen[$sm])) continue;
        $seen[$sm] = true;
        $subs = json_decode((string) ($row['subjects_marks_json'] ?? '[]'), true);
        $cr = 0.0;
        if (is_array($subs)) {
            foreach ($subs as $sx) $cr += (float) ($sx['credit'] ?? 4);
        }
        if ($cr <= 0) $cr = 20.0;
        $sumW += $cr * (float) $row['sgpa'];
        $sumC += $cr;
    }
    if ($sumC <= 0) return null;
    return ['cgpa' => round($sumW / $sumC, 2), 'total_credits' => $sumC, 'semesters' => count($seen)];
}

function riit_compute_rank_map(PDO $pdo): array
{
    $rows = $pdo->query('SELECT id, course_code, semester, sgpa, percentage FROM marksheets ORDER BY course_code ASC, semester ASC, sgpa DESC, percentage DESC, id ASC')->fetchAll();
    $groups = [];
    foreach ($rows as $r) {
        $k = strtoupper((string) $r['course_code']) . '|' . (int) $r['semester'];
        $groups[$k][] = $r;
    }
    $rankMap = [];
    foreach ($groups as $items) {
        $total = count($items);
        $pos = 0; $lastScore = ''; $rank = 0;
        foreach ($items as $it) {
            $pos++;
            $score = number_format((float) $it['sgpa'], 2) . '|' . number_format((float) $it['percentage'], 2);
            if ($score !== $lastScore) { $rank = $pos; $lastScore = $score; }
            $rankMap[(int) $it['id']] = ['rank' => $rank, 'of' => $total];
        }
    }
    return $rankMap;
}

function riit_ms_qr_svg(string $payload): string
{
    $hash = hash('sha256', $payload);
    $n = 17; $rects = '';
    for ($r = 0; $r < $n; $r++) {
        for ($c = 0; $c < $n; $c++) {
            $tl = ($r < 5 && $c < 5); $tr = ($r < 5 && $c >= $n - 5); $bl = ($r >= $n - 5 && $c < 5);
            if ($tl || $tr || $bl) {
                $lr = $bl ? $r - ($n - 5) : $r; $lc = $tr ? $c - ($n - 5) : $c;
                $draw = ($lr === 0 || $lr === 4 || $lc === 0 || $lc === 4 || ($lr === 2 && $lc === 2));
            } else {
                $draw = (hexdec($hash[($r * $n + $c) % 64]) + $r + $c) % 2 === 0;
            }
            if ($draw) {
                $x = 6 + ($c * 6); $y = 6 + ($r * 6);
                $rects .= "<rect x=\"{$x}\" y=\"{$y}\" width=\"5.4\" height=\"5.4\" fill=\"#000\"/>";
            }
        }
    }
    return '<svg viewBox="0 0 114 114" class="knu-ms-qr-svg" role="img" aria-label="QR Code"><rect width="114" height="114" fill="#fff"/>' . $rects . '</svg>';
}

function riit_ms_component_totals(array $subs): array
{
    $th = 0; $pr = 0; $as = 0; $pe = 0; $vv = 0;
    foreach ($subs as $s) {
        $v = riit_ms_paper_vals(is_array($s) ? $s : []);
        $th += (int) ($v['theory'] ?? 0);
        $pr += (int) ($v['practical'] ?? 0);
        $as += (int) ($v['assignment'] ?? 0);
        $pe += (int) ($v['prac_exam'] ?? 0);
        $vv += (int) ($v['viva'] ?? 0);
    }
    return ['theory' => $th, 'practical' => $pr, 'assignment' => $as, 'prac_exam' => $pe, 'viva' => $vv];
}

// Teacher AJAX Auto-Lookup Endpoint by Registration No / Roll No (returns Photo + QR Code URL!)
if ($canManage && isset($_GET['action']) && $_GET['action'] === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string) ($_GET['reg'] ?? ''));
    if ($q === '') {
        echo json_encode(['ok' => false, 'error' => 'Please enter a Registration No or Roll No.']);
        exit;
    }
    $stmt = $pdo->prepare(
        'SELECT r.*, c.code AS course_code, c.name AS course_name
         FROM student_registrations r
         LEFT JOIN courses c ON c.id = r.course_id
         WHERE LOWER(r.permanent_reg_no) = LOWER(:q) OR LOWER(r.roll_no) = LOWER(:q)
         LIMIT 1'
    );
    $stmt->execute([':q' => $q]);
    $reg = $stmt->fetch();
    if ($reg) {
        $det = json_decode((string) ($reg['details_json'] ?? '{}'), true);
        if (!is_array($det)) $det = [];
        $docs = json_decode((string) ($reg['documents_json'] ?? '{}'), true);
        $photoUrl = (is_array($docs) && !empty($docs['profile_photo']['path']))
            ? ('view_upload.php?type=doc&field=profile_photo&reg_id=' . (int) $reg['id']) : '';
        if ($photoUrl === '') {
            $fs = $pdo->prepare('SELECT id, profile_photo FROM students WHERE LOWER(roll_no)=LOWER(?) LIMIT 1');
            $fs->execute([(string) ($reg['roll_no'] ?? '')]);
            if ($fsRow = $fs->fetch()) {
                if (!empty($fsRow['profile_photo'])) {
                    $photoUrl = 'view_upload.php?type=student_photo&sid=' . (int) $fsRow['id'];
                }
            }
        }
        $permReg = trim((string) ($reg['permanent_reg_no'] ?? ''));
        $rollNo = trim((string) ($reg['roll_no'] ?? ''));
        $qrUrl = riit_ms_qr_url($permReg, $rollNo);
        echo json_encode([
            'ok' => true,
            'registration_id' => (int) $reg['id'],
            'student_name' => (string) $reg['full_name'],
            'parent_name' => !empty($det['father_name']) ? (string) $det['father_name'] : (string) $reg['guardian_name'],
            'roll_no' => $rollNo,
            'permanent_reg_no' => $permReg,
            'course_id' => (int) ($reg['course_id'] ?? 0),
            'course_code' => (string) ($reg['course_code'] ?? 'BCA'),
            'semester' => (int) ($reg['semester'] ?? 1),
            'abc_id' => (string) ($det['abc_id'] ?? ''),
            'reg_status' => (string) ($reg['status'] ?? 'Verified'),
            'photo_url' => $photoUrl,
            'qr_url' => $qrUrl,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // Fallback to students table
    $st2 = $pdo->prepare('SELECT s.*, c.code AS course_code FROM students s LEFT JOIN courses c ON c.id = s.course_id WHERE LOWER(s.roll_no) = LOWER(?) LIMIT 1');
    $st2->execute([$q]);
    $stu = $st2->fetch();
    if (!$stu) {
        echo json_encode(['ok' => false, 'error' => 'No student found for "' . $q . '".']);
        exit;
    }
    $rollNo = trim((string) $stu['roll_no']);
    $photoUrl = !empty($stu['profile_photo']) ? ('view_upload.php?type=student_photo&sid=' . (int) $stu['id']) : '';
    echo json_encode([
        'ok' => true,
        'registration_id' => 0,
        'student_name' => (string) $stu['full_name'],
        'parent_name' => '',
        'roll_no' => $rollNo,
        'permanent_reg_no' => $rollNo,
        'course_id' => (int) ($stu['course_id'] ?? 0),
        'course_code' => (string) ($stu['course_code'] ?? 'BCA'),
        'semester' => (int) ($stu['semester'] ?? 1),
        'abc_id' => '',
        'reg_status' => 'Enrolled',
        'photo_url' => $photoUrl,
        'qr_url' => riit_ms_qr_url($rollNo, $rollNo),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$courses = $pdo->query(
    "SELECT * FROM courses ORDER BY CASE UPPER(code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, code ASC"
)->fetchAll();
$courseById = [];
foreach ($courses as $c) { $courseById[(int) $c['id']] = $c; }

$rankMap = riit_compute_rank_map($pdo);

// Staff CSV Export (Teacher, Admin, Principal) — includes Theory, Practical, Assignment, Project & Viva totals
if (!$isReadOnlyViewer && isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_KNU_Marksheets.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Serial No', 'Student', 'Roll No', 'Reg No', 'Course', 'Semester', 'Rank',
        'Theory Paper', 'Practical Paper', 'Assignment Paper', 'Practical Exam', 'Viva Exam',
        'Obtained', 'Full Marks', 'Percentage', 'SGPA', 'CGPA (Sem 8)', 'Result', 'Status',
    ]);
    foreach ($pdo->query('SELECT * FROM marksheets ORDER BY id DESC')->fetchAll() as $r) {
        $rk = $rankMap[(int) $r['id']] ?? ['rank' => '-', 'of' => '-'];
        $cg = ((int) $r['semester'] === 8) ? (riit_compute_student_cgpa($pdo, (string) $r['roll_no'])['cgpa'] ?? '') : '';
        $subs = json_decode((string) ($r['subjects_marks_json'] ?? '[]'), true);
        $ct = riit_ms_component_totals(is_array($subs) ? $subs : []);
        fputcsv($out, [
            $r['marksheet_no'], $r['student_name'], $r['roll_no'], $r['permanent_reg_no'],
            $r['course_code'], 'Sem ' . $r['semester'], $rk['rank'] . '/' . $rk['of'],
            $ct['theory'], $ct['practical'], $ct['assignment'], $ct['prac_exam'], $ct['viva'],
            $r['total_obtained'], $r['total_full_marks'], $r['percentage'],
            number_format((float) $r['sgpa'], 2), $cg !== '' ? number_format((float) $cg, 2) : 'N/A',
            $r['result_status'], $r['status'],
        ]);
    }
    fclose($out);
    exit;
}

// TEACHER-ONLY POST CRUD Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        riit_flash('error', 'Access denied: full marksheet management control is reserved for Teachers.');
        riit_redirect('marksheet.php');
    }
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please try again.');
        riit_redirect('marksheet.php');
    }
    $action = (string) ($_POST['form_action'] ?? 'save');

    if (in_array($action, ['publish', 'hold', 'draft'], true)) {
        $mid = (int) ($_POST['ms_id'] ?? 0);
        $newStatus = match ($action) { 'publish' => 'Published', 'hold' => 'On Hold', default => 'Draft' };
        if ($mid > 0) {
            if ($newStatus === 'Published') {
                $pdo->prepare("UPDATE marksheets SET status='Published', published_by=?, published_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP WHERE id=?")
                    ->execute([(string) ($user['full_name'] ?? $user['username']), $mid]);
                $prog = riit_process_semester_progression($pdo, $mid, (string) ($user['full_name'] ?? $user['username']));
                $progNote = '';
                if ($prog !== null) {
                    $progNote = match ($prog['action_type']) {
                        'Promoted' => " • Auto-promoted Sem {$prog['from_semester']} → Sem {$prog['to_semester']}!",
                        'Graduated' => " • Final Sem 8 PASS — Student GRADUATED!",
                        default => " • BACKLOG ({$prog['backlog_count']} paper(s)) — Held in Sem {$prog['from_semester']} for 6-month re-exam (Due: {$prog['next_exam_date']}).",
                    };
                }
                riit_flash('success', "Marksheet published{$progNote}");
            } else {
                $pdo->prepare('UPDATE marksheets SET status=?, updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$newStatus, $mid]);
                riit_flash('success', "Marksheet status updated to {$newStatus}.");
            }
        }
        riit_redirect('marksheet.php');
    }

    if ($action === 'delete') {
        $mid = (int) ($_POST['ms_id'] ?? 0);
        if ($mid > 0) {
            $pdo->prepare('DELETE FROM marksheets WHERE id=?')->execute([$mid]);
            riit_flash('success', 'Marksheet deleted successfully.');
        }
        riit_redirect('marksheet.php');
    }

    if ($action === 'save') {
        $msId = (int) ($_POST['ms_id'] ?? 0);
        $regId = (int) ($_POST['registration_id'] ?? 0);
        $stuName = trim((string) ($_POST['student_name'] ?? ''));
        $parentName = trim((string) ($_POST['parent_name'] ?? ''));
        $rollNo = trim((string) ($_POST['roll_no'] ?? ''));
        $permReg = trim((string) ($_POST['permanent_reg_no'] ?? ''));
        $msNoIn = trim((string) ($_POST['marksheet_no'] ?? ''));
        $courseId = (int) ($_POST['course_id'] ?? 0);
        $semester = max(1, min(8, (int) ($_POST['semester'] ?? 1)));
        $examSession = trim((string) ($_POST['exam_session'] ?? '2024-2025'));
        $examYear = trim((string) ($_POST['remarks'] ?? date('Y')));
        $abcId = preg_replace('/\D+/', '', trim((string) ($_POST['abc_id'] ?? '')));
        $status = (string) ($_POST['status'] ?? 'Published');
        if (!in_array($status, ['Draft', 'Published', 'On Hold'], true)) $status = 'Draft';
        $uniName = trim((string) ($_POST['university_name'] ?? 'KAZI NAZRUL UNIVERSITY')) ?: 'KAZI NAZRUL UNIVERSITY';
        $colText = trim((string) ($_POST['college_text'] ?? '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY')) ?: '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY';

        if ($stuName === '' || $rollNo === '') {
            riit_flash('error', 'Student Name and Roll Number are required.');
            riit_redirect('marksheet.php');
        }

        // Collect 15-division / 24-category teacher metadata safely into meta_json
        $meta = [
            'attendance_pct' => max(0, min(100, (float) ($_POST['meta_attendance_pct'] ?? 0))),
            'eligibility_status' => in_array((string) ($_POST['meta_eligibility_status'] ?? 'Eligible'), ['Eligible', 'Conditional', 'Detained'], true)
                ? (string) ($_POST['meta_eligibility_status'] ?? 'Eligible') : 'Eligible',
            'pub_date' => trim((string) ($_POST['meta_pub_date'] ?? date('Y-m-d'))),
            'internal_examiner' => trim((string) ($_POST['meta_internal_examiner'] ?? ($user['full_name'] ?? ''))),
            'external_examiner' => trim((string) ($_POST['meta_external_examiner'] ?? '')),
            'moderation_marks' => trim((string) ($_POST['meta_moderation_marks'] ?? '0')),
            'audit_note' => trim((string) ($_POST['meta_audit_note'] ?? '')),
            'divisions_count' => 15,
            'categories_count' => 24,
        ];
        $metaJson = json_encode($meta, JSON_UNESCAPED_UNICODE);

        $course = $courseById[$courseId] ?? ($courses[0] ?? null);
        $courseCode = strtoupper((string) ($course['code'] ?? 'BCA'));
        $courseName = (string) ($course['name'] ?? 'Bachelor of Computer Applications (Honours)');

        $cTypes = $_POST['sub_type'] ?? [];
        $cDets = $_POST['sub_detail'] ?? [];
        $codes = $_POST['sub_code'] ?? [];
        $names = $_POST['sub_name'] ?? [];
        $thPapers = $_POST['sub_theory'] ?? [];
        $prPapers = $_POST['sub_practical'] ?? [];
        $asns = $_POST['sub_assign'] ?? [];
        $prExams = $_POST['sub_prac_exam'] ?? [];
        $vivas = $_POST['sub_viva'] ?? [];
        $fulls = $_POST['sub_full'] ?? [];
        $creds = $_POST['sub_credit'] ?? [];

        $subjects = []; $sumFull = 0; $sumObt = 0; $sumCred = 0.0; $sumWeighted = 0.0; $failed = 0;
        $cnt = is_array($names) ? count($names) : 0;
        for ($i = 0; $i < $cnt; $i++) {
            $sn = trim((string) ($names[$i] ?? ''));
            if ($sn === '') continue;
            $ct = strtoupper(trim((string) ($cTypes[$i] ?? 'MJC')));
            $cd = trim((string) ($cDets[$i] ?? ($ct . '-1')));
            $sc = trim((string) ($codes[$i] ?? ''));

            $parseOpt = static function (string $raw, string $label, string $paperName): ?int {
                $v = trim($raw);
                if ($v === '') return null;
                $n = (int) $v;
                if ($n < 0) {
                    riit_flash('error', "Invalid negative {$label} marks in \"{$paperName}\". Please check your entry.");
                    riit_redirect('marksheet.php');
                }
                return $n;
            };

            $th = $parseOpt((string) ($thPapers[$i] ?? ''), 'Theory Paper', $sn);
            $pr = $parseOpt((string) ($prPapers[$i] ?? ''), 'Practical Paper', $sn);
            $asn = $parseOpt((string) ($asns[$i] ?? ''), 'Assignment Paper', $sn);
            $pEx = $parseOpt((string) ($prExams[$i] ?? ''), 'Practical Exam', $sn);
            $viva = $parseOpt((string) ($vivas[$i] ?? ''), 'Viva Exam', $sn);

            $tot = ($th ?? 0) + ($pr ?? 0) + ($asn ?? 0) + ($pEx ?? 0) + ($viva ?? 0);
            $fm = max(1, (int) ($fulls[$i] ?? 100));
            if ($tot > $fm) {
                riit_flash('error', "Marks entry error in \"{$sn}\": Total ({$tot}) exceeds Full Marks ({$fm}). Please correct before saving.");
                riit_redirect('marksheet.php');
            }
            $cr = max(1.0, (float) ($creds[$i] ?? 4));
            $pct = ($tot / $fm) * 100.0;
            $isAb = ($th === null && $pr === null && $asn === null && $pEx === null && $viva === null);
            [$grade, $gp] = riit_knu_grade($pct, $isAb);
            $pf = $isAb ? 'AB' : ($pct < 70.0 ? 'F' : 'P');
            if ($pf !== 'P') $failed++;

            $sumFull += $fm; $sumObt += $tot; $sumCred += $cr; $sumWeighted += ($cr * $gp);
            $subjects[] = [
                'course_type' => $ct, 'course_detail' => $cd, 'code' => $sc, 'name' => $sn,
                'theory' => $th, 'practical' => $pr, 'assignment' => $asn, 'prac_exam' => $pEx, 'viva' => $viva,
                'full_marks' => $fm, 'total' => $tot, 'pct' => round($pct, 2),
                'pf' => $pf, 'credit' => $cr, 'point' => $gp, 'grade' => $grade,
            ];
        }

        if (empty($subjects)) {
            riit_flash('error', 'Please add at least one course row.');
            riit_redirect('marksheet.php');
        }

        $overallPct = $sumFull > 0 ? round(($sumObt / $sumFull) * 100, 2) : 0.0;
        $sgpa = $sumCred > 0 ? round($sumWeighted / $sumCred, 2) : 0.0;
        $resultStatus = $failed === 0 ? 'PASS' : ($failed <= 2 ? 'BACKLOG' : 'FAIL');

        $linkedUid = null; $linkedSid = null;
        if ($regId > 0) {
            $rq = $pdo->prepare('SELECT user_id, permanent_reg_no FROM student_registrations WHERE id=? LIMIT 1');
            $rq->execute([$regId]);
            if ($rr = $rq->fetch()) {
                $linkedUid = (int) $rr['user_id'];
                if ($permReg === '') $permReg = (string) $rr['permanent_reg_no'];
            }
        }
        $sq = $pdo->prepare('SELECT id FROM students WHERE LOWER(roll_no)=LOWER(?) LIMIT 1');
        $sq->execute([$rollNo]);
        if ($sf = $sq->fetchColumn()) $linkedSid = (int) $sf;
        if ($linkedUid === null) {
            $uq = $pdo->prepare('SELECT id FROM users WHERE LOWER(username)=LOWER(?) LIMIT 1');
            $uq->execute([$rollNo]);
            if ($uf = $uq->fetchColumn()) $linkedUid = (int) $uf;
        }

        $pubBy = $status === 'Published' ? (string) ($user['full_name'] ?? $user['username']) : '';
        $pubAt = $status === 'Published' ? ($meta['pub_date'] !== '' ? ($meta['pub_date'] . ' ' . date('H:i:s')) : date('Y-m-d H:i:s')) : '';
        $jsonSub = json_encode($subjects, JSON_UNESCAPED_UNICODE);

        try {
            if ($msId > 0) {
                $pdo->prepare(
                    'UPDATE marksheets
                     SET user_id=?, student_id=?, registration_id=?, roll_no=?, permanent_reg_no=?,
                         student_name=?, parent_name=?, course_id=?, course_code=?, course_name=?,
                         semester=?, exam_session=?, college_text=?, university_name=?, abc_id=?,
                         subjects_marks_json=?, total_full_marks=?, total_obtained=?, percentage=?, sgpa=?,
                         result_status=?, status=?, remarks=?, meta_json=?,
                         published_by = CASE WHEN ? != "" THEN ? ELSE published_by END,
                         published_at = CASE WHEN ? != "" THEN ? ELSE published_at END,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id=?'
                )->execute([
                    $linkedUid, $linkedSid, $regId > 0 ? $regId : null, $rollNo, $permReg,
                    $stuName, $parentName, $course ? (int) $course['id'] : null, $courseCode, $courseName,
                    $semester, $examSession, $colText, $uniName, $abcId,
                    $jsonSub, $sumFull, $sumObt, $overallPct, $sgpa,
                    $resultStatus, $status, $examYear, $metaJson,
                    $pubBy, $pubBy, $pubAt, $pubAt, $msId,
                ]);
                $progNote = '';
                if ($status === 'Published') {
                    $prog = riit_process_semester_progression($pdo, $msId, $pubBy);
                    if ($prog !== null) {
                        $progNote = match ($prog['action_type']) {
                            'Promoted' => " • Auto-promoted Sem {$prog['from_semester']} → Sem {$prog['to_semester']}!",
                            'Graduated' => ' • Final Sem 8 PASS — Graduated!',
                            default => " • BACKLOG — Held in Sem {$prog['from_semester']} (6-month re-exam: {$prog['next_exam_date']})",
                        };
                    }
                }
                riit_flash('success', "Marksheet updated ({$status}) — Total: {$sumObt}/{$sumFull} ({$overallPct}%), SGPA: " . number_format($sgpa, 2) . $progNote);
            } else {
                $tmpNo = $msNoIn !== '' ? $msNoIn : ('TMP-' . bin2hex(random_bytes(5)));
                $pdo->prepare(
                    'INSERT INTO marksheets
                       (marksheet_no, user_id, student_id, registration_id, roll_no, permanent_reg_no,
                        student_name, parent_name, course_id, course_code, course_name,
                        semester, exam_session, college_text, university_name, abc_id,
                        subjects_marks_json, total_full_marks, total_obtained, percentage, sgpa,
                        result_status, status, remarks, meta_json, published_by, published_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
                )->execute([
                    $tmpNo, $linkedUid, $linkedSid, $regId > 0 ? $regId : null, $rollNo, $permReg,
                    $stuName, $parentName, $course ? (int) $course['id'] : null, $courseCode, $courseName,
                    $semester, $examSession, $colText, $uniName, $abcId,
                    $jsonSub, $sumFull, $sumObt, $overallPct, $sgpa,
                    $resultStatus, $status, $examYear, $metaJson, $pubBy, $pubAt,
                ]);
                $newId = (int) $pdo->lastInsertId();
                $msNo = $msNoIn !== '' ? $msNoIn : sprintf('UG/%s/%s/%05d', riit_roman_sem($semester), date('Y'), $newId);
                if ($msNoIn === '') {
                    $pdo->prepare('UPDATE marksheets SET marksheet_no=? WHERE id=?')->execute([$msNo, $newId]);
                }
                $progNote = '';
                if ($status === 'Published') {
                    $prog = riit_process_semester_progression($pdo, $newId, $pubBy);
                    if ($prog !== null) {
                        $progNote = match ($prog['action_type']) {
                            'Promoted' => " • Auto-promoted Sem {$prog['from_semester']} → Sem {$prog['to_semester']}!",
                            'Graduated' => ' • Final Sem 8 PASS — Graduated!',
                            default => " • BACKLOG — Held in Sem {$prog['from_semester']} (6-month re-exam: {$prog['next_exam_date']})",
                        };
                    }
                }
                riit_flash('success', "Marksheet {$msNo} saved ({$status}) — Total: {$sumObt}/{$sumFull} ({$overallPct}%), SGPA: " . number_format($sgpa, 2) . $progNote);
            }
        } catch (Throwable $e) {
            riit_flash('error', 'Could not save marksheet. Ensure Serial No is unique.');
        }
        riit_redirect('marksheet.php');
    }
}

// Fetch Data with STRICT Role Isolation
$marksheets = [];
$viewMs = null;
$ward = null;

if ($isStudent) {
    $ownRoll = (string) ($user['username'] ?? '');
    $stuRec = riit_student_record($pdo, $user);
    if ($stuRec && !empty($stuRec['roll_no'])) $ownRoll = (string) $stuRec['roll_no'];
    $msStmt = $pdo->prepare("SELECT * FROM marksheets WHERE status='Published' AND (user_id=? OR LOWER(roll_no)=LOWER(?)) ORDER BY semester DESC, id DESC");
    $msStmt->execute([$userId, $ownRoll]);
    $marksheets = $msStmt->fetchAll();
} elseif ($isGuardian) {
    $ward = riit_guardian_ward($pdo, $user);
    if ($ward !== null) {
        $msStmt = $pdo->prepare("SELECT * FROM marksheets WHERE status='Published' AND LOWER(roll_no)=LOWER(?) ORDER BY semester DESC, id DESC");
        $msStmt->execute([(string) $ward['roll_no']]);
        $marksheets = $msStmt->fetchAll();
    }
} else {
    $marksheets = $pdo->query('SELECT * FROM marksheets ORDER BY id DESC')->fetchAll();
}

$vid = (int) ($_GET['view'] ?? 0);
if ($vid > 0) {
    foreach ($marksheets as $m) { if ((int) $m['id'] === $vid) { $viewMs = $m; break; } }
} elseif ($isReadOnlyViewer && !empty($marksheets)) {
    $viewMs = $marksheets[0];
}

$kpiTotal = count($marksheets);
$kpiPub = 0; $kpiDraft = 0; $kpiPass = 0; $sumSgpaAll = 0.0;
foreach ($marksheets as $m) {
    if ($m['status'] === 'Published') $kpiPub++; else $kpiDraft++;
    if ($m['result_status'] === 'PASS') $kpiPass++;
    $sumSgpaAll += (float) ($m['sgpa'] ?? 0);
}
$passRate = $kpiTotal > 0 ? round(($kpiPass / $kpiTotal) * 100, 1) : 0.0;
$avgSgpaAll = $kpiTotal > 0 ? number_format($sumSgpaAll / $kpiTotal, 2) : '0.00';

$title = $isStudent ? 'Mark Sheet cum Grade Card' : ($isGuardian ? 'Ward Mark Sheet cum Grade Card' : 'Marksheet Excel Management');
$sub = $isReadOnlyViewer
    ? 'Official 2-page KNU Mark Sheet cum Grade Card (Theory, Practical, Assignment, Practical Exam & Viva • Min 70% Pass)'
    : ($canManage ? 'Excel-Style 15-Division / 24-Category Marksheet Entry: Theory, Practical, Assignment, Practical Exam & Viva • Min 70% Pass' : 'Read-only Excel directory of all student marksheets (Min 70% Pass Rule)');

riit_render_header($title, 'marksheet', $user, $sub);
?>
<style>
  .ms-wrap { display: flex; flex-direction: column; gap: 11px; }
  .ms-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 9px; }
  .ms-kpi { background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; padding: 10px 13px; }
  .ms-kpi-lbl { font-size: 0.7rem; color: #64748b; font-weight: 600; }
  .ms-kpi-val { font-size: 1.3rem; font-weight: 800; color: #0f172a; margin-top: 2px; }
  .ms-panel { background: #fff; border: 1px solid #e5e7eb; border-radius: 14px; padding: 16px 18px; }
  .ms-btn-pri {
    height: 36px; padding: 0 15px; border-radius: 8px; border: 0; background: #205856; color: #fff;
    font-family: inherit; font-size: 0.79rem; font-weight: 700; cursor: pointer; text-decoration: none;
    display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 4px 12px rgba(32, 88, 86, 0.22);
  }
  .ms-btn-pri:hover { background: #991b1b; }
  .ms-btn-out {
    height: 33px; padding: 0 11px; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff;
    color: #334155; font-family: inherit; font-size: 0.76rem; font-weight: 600; cursor: pointer;
    text-decoration: none; display: inline-flex; align-items: center; gap: 5px;
  }
  .ms-btn-out:hover { border-color: #205856; color: #205856; background: #f4f8f7; }
  .ms-pill { display: inline-flex; padding: 2px 8px; border-radius: 999px; font-size: 0.67rem; font-weight: 700; }
  .ms-ok { background: #dcfce7; color: #166534; }
  .ms-pen { background: #fef3c7; color: #92400e; }
  .ms-red { background: #fee2e2; color: #991b1b; }
  .ms-blue { background: #dbeafe; color: #1e40af; }

  /* Auto-highlight & Blink when marks exceed 70% passing threshold */
  @keyframes msBlinkGlow {
    0%, 100% { background-color: #bbf7d0; color: #14532d; box-shadow: inset 0 0 0 2px #16a34a; }
    50% { background-color: #fef08a; color: #713f12; box-shadow: inset 0 0 0 2px #ca8a04; }
  }
  .ms-pass-blink {
    animation: msBlinkGlow 1.05s ease-in-out infinite !important;
    font-weight: 900 !important;
    border-radius: 4px;
  }
  .ms-pass-solid { background: #dcfce7 !important; color: #166534 !important; font-weight: 800 !important; }
  /* Auto-highlight & Blink when SGPA / CGPA reaches or exceeds 10 */
  @keyframes msGpaBlinkGlow {
    0%, 100% { background-color: #fde68a; color: #78350f; box-shadow: inset 0 0 0 2px #d97706; }
    50% { background-color: #a7f3d0; color: #064e3b; box-shadow: inset 0 0 0 2px #059669; }
  }
  .ms-gpa-blink {
    animation: msGpaBlinkGlow 0.9s ease-in-out infinite !important;
    font-weight: 900 !important;
    border-radius: 4px;
    padding: 1px 5px;
  }
  @media print {
    .ms-pass-blink, .ms-gpa-blink { animation: none !important; background: #dcfce7 !important; color: #14532d !important; box-shadow: none !important; }
  }

  /* ======== AUTHENTIC EXCEL WORKBOOK CHROME ======== */
  .xl-window {
    border: 1.5px solid #9ca3af; border-radius: 8px; overflow: hidden;
    background: #fff; box-shadow: 0 6px 20px rgba(15, 23, 42, 0.08);
    font-family: "Segoe UI", Arial, sans-serif;
  }
  .xl-titlebar {
    background: #205856; color: #fff; padding: 6px 12px;
    display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;
    font-size: 0.78rem; font-weight: 700;
  }
  .xl-titlebar .xl-badge {
    background: rgba(255,255,255,0.18); border: 1px solid rgba(255,255,255,0.28);
    padding: 2px 8px; border-radius: 999px; font-size: 0.67rem; font-weight: 600;
  }
  .xl-toolbar {
    background: #f3f4f6; border-bottom: 1px solid #cbd5e1; padding: 6px 10px;
    display: flex; align-items: center; gap: 8px; flex-wrap: wrap;
  }
  .xl-toolbar input, .xl-toolbar select {
    height: 28px; border: 1px solid #cbd5e1; border-radius: 4px; padding: 0 8px;
    font-size: 0.75rem; font-family: inherit; background: #fff; color: #0f172a;
  }
  .xl-formulabar {
    display: flex; align-items: stretch; border-bottom: 1px solid #cbd5e1;
    background: #fff; font-size: 0.74rem; min-height: 26px;
  }
  .xl-cellref {
    width: 68px; flex-shrink: 0; border-right: 1px solid #cbd5e1;
    background: #f8fafc; color: #1e293b; font-weight: 700;
    display: flex; align-items: center; justify-content: center;
  }
  .xl-fx {
    width: 32px; flex-shrink: 0; border-right: 1px solid #cbd5e1;
    color: #205856; font-style: italic; font-weight: 800;
    display: flex; align-items: center; justify-content: center; background: #f4f8f7;
  }
  .xl-fval {
    flex: 1; padding: 4px 10px; color: #334155; font-family: Consolas, "Courier New", monospace;
    display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;
  }
  .xl-scroll { width: 100%; overflow-x: auto; max-height: 380px; overflow-y: auto; }
  table.xl-grid {
    width: 100%; min-width: 960px; border-collapse: collapse; font-size: 0.73rem; color: #0f172a;
    background: #fff; table-layout: auto;
  }
  table.xl-grid th, table.xl-grid td {
    border: 1px solid #d0d7de; padding: 5px 6px; vertical-align: middle;
  }
  table.xl-grid thead tr.xl-colhdr th {
    background: #e5e7eb; color: #374151; font-weight: 700; font-size: 0.66rem;
    text-align: center; padding: 3px 4px; position: sticky; top: 0; z-index: 4;
    border-bottom: 1px solid #9ca3af; height: 21px; box-sizing: border-box;
  }
  table.xl-grid thead tr.xl-colhdr th.is-active-col { background: #b8ddd9; color: #205856; }
  table.xl-grid thead tr.xl-lblhdr th {
    background: #f8fafc; color: #163d3b; font-weight: 800; font-size: 0.66rem;
    text-align: center; padding: 5px 5px; white-space: nowrap;
    border-bottom: 2px solid #205856; position: sticky; top: 21px; z-index: 3;
  }
  table.xl-grid td.xl-rn, table.xl-grid th.xl-rn {
    width: 30px; min-width: 30px; background: #e5e7eb; color: #475569;
    font-weight: 700; font-size: 0.67rem; text-align: center; padding: 3px 2px;
    border-right: 1px solid #9ca3af;
  }
  table.xl-grid tr.is-active-row td.xl-rn { background: #b8ddd9; color: #205856; }
  table.xl-grid tbody tr:nth-child(even) td:not(.xl-rn) { background: #fafafa; }
  table.xl-grid tbody tr:hover td:not(.xl-rn) { background: #f0f7f6; }
  table.xl-grid tbody tr.xl-row-err td:not(.xl-rn) { background: #dff3f0 !important; }
  table.xl-grid td.xl-cell-in { padding: 0; }
  table.xl-grid td.xl-cell-in input, table.xl-grid td.xl-cell-in select {
    width: 100%; height: 28px; border: 0; outline: 0; background: transparent;
    padding: 0 5px; font-family: inherit; font-size: 0.73rem; color: #0f172a;
    box-sizing: border-box; text-align: center;
  }
  table.xl-grid td.xl-cell-in input.left { text-align: left; }
  table.xl-grid td.xl-cell-in input:focus, table.xl-grid td.xl-cell-in select:focus {
    background: #fff; box-shadow: inset 0 0 0 2px #205856; position: relative; z-index: 2;
  }
  table.xl-grid tfoot td {
    background: #f0f7f6; font-weight: 800; color: #163d3b; border-top: 2px solid #205856;
    text-align: center; font-size: 0.72rem;
  }
  .xl-statusbar {
    background: #f3f4f6; border-top: 1px solid #cbd5e1; padding: 4px 12px;
    display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;
    font-size: 0.69rem; color: #475569; font-weight: 600;
  }
  .xl-sheet-tabs { display: flex; gap: 4px; align-items: center; }
  .xl-sheet-tab {
    padding: 2px 10px; border: 1px solid #cbd5e1; border-bottom: 2px solid #205856;
    background: #fff; color: #205856; font-weight: 700; font-size: 0.68rem; border-radius: 3px 3px 0 0;
  }

  /* 15-Division / 24-Category Compact Excel Grid inside Modal */
  .xl-div-grid {
    display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; padding: 10px;
    background: #f8fafc; border-bottom: 1px solid #cbd5e1;
  }
  .xl-div-card {
    background: #fff; border: 1px solid #cbd5e1; border-radius: 5px; overflow: hidden;
  }
  .xl-div-hdr {
    background: #f1f5f9; border-bottom: 1px solid #cbd5e1; padding: 3px 7px;
    display: flex; justify-content: space-between; align-items: center;
    font-size: 0.63rem; font-weight: 800; color: #205856; text-transform: uppercase; letter-spacing: 0.02em;
  }
  .xl-div-body { padding: 5px 6px; display: grid; grid-template-columns: 1fr 1fr; gap: 5px; }
  .xl-div-body.cols-1 { grid-template-columns: 1fr; }
  .xl-div-body.cols-3 { grid-template-columns: 1fr 1fr 1fr; }
  .xl-cat label {
    display: block; font-size: 0.6rem; font-weight: 700; color: #475569; margin-bottom: 2px;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
  }
  .xl-cat label .cat-tag { color: #205856; }
  .xl-cat input, .xl-cat select {
    width: 100%; height: 25px; border: 1px solid #cbd5e1; border-radius: 3px;
    padding: 0 5px; font-size: 0.72rem; font-family: inherit; box-sizing: border-box;
    background: #fff; color: #0f172a;
  }
  .xl-cat input[readonly] { background: #f1f5f9; color: #334155; font-weight: 600; cursor: not-allowed; }
  .xl-cat input:focus:not([readonly]), .xl-cat select:focus { border-color: #205856; outline: none; box-shadow: 0 0 0 1px #205856; }

  /* Auto-Fetch Identity Strip with Photo + QR Code */
  .ms-lookup-bar {
    display: flex; gap: 10px; align-items: center; flex-wrap: wrap;
    background: #f4f8f7; border-bottom: 1.5px solid #dce6e5; padding: 9px 12px;
  }
  .ms-id-preview {
    display: none; align-items: center; gap: 10px; padding: 8px 12px;
    background: #f0fdf4; border-bottom: 1.5px solid #86efac; flex-wrap: wrap;
  }
  .ms-id-preview.is-visible { display: flex; }
  .ms-live-photo {
    width: 48px; height: 58px; border-radius: 4px; border: 1.5px solid #205856;
    overflow: hidden; background: #fff; display: flex; align-items: center; justify-content: center;
    font-weight: 800; color: #205856; flex-shrink: 0; font-size: 1rem;
  }
  .ms-live-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .ms-live-qr {
    width: 58px; height: 58px; border: 1.5px solid #1e293b; border-radius: 4px;
    background: #fff; overflow: hidden; flex-shrink: 0; padding: 2px; box-sizing: border-box;
    display: flex; align-items: center; justify-content: center;
  }
  .ms-live-qr img, .ms-live-qr svg { width: 100%; height: 100%; object-fit: contain; display: block; }
  .ms-id-meta { flex: 1; min-width: 240px; font-size: 0.74rem; line-height: 1.45; color: #0f172a; }
  .ms-id-meta strong { color: #166534; }
  .ms-jump-bar {
    display: flex; gap: 4px; flex-wrap: wrap; padding: 5px 10px;
    background: #e5e7eb; border-bottom: 1px solid #cbd5e1; align-items: center;
  }
  .ms-jump-chip {
    font-size: 0.62rem; font-weight: 700; padding: 2px 6px; border-radius: 3px;
    background: #fff; border: 1px solid #cbd5e1; color: #334155; text-decoration: none;
  }
  .ms-jump-chip:hover { border-color: #205856; color: #205856; }
  .ms-err-banner {
    display: none; background: #dff3f0; border-top: 1px solid #ef4444; border-bottom: 1px solid #ef4444;
    color: #276a68; padding: 6px 12px; font-size: 0.75rem; font-weight: 700;
  }
  .ms-err-banner.is-visible { display: block; }

  /* Exact 2-Page KNU A4 Landscape Mark Sheet cum Grade Card */
  .knu-page-outer { width: 100%; overflow-x: auto; }
  .knu-page {
    width: 100%; max-width: 1080px; min-width: 860px; margin: 0 auto 18px;
    background: #fff; color: #000; border: 1.5px solid #cbd5e1;
    padding: 22px 24px 18px; box-sizing: border-box;
    font-family: Arial, Helvetica, sans-serif;
    box-shadow: 0 12px 34px rgba(15, 23, 42, 0.12);
  }
  .knu-ms-top { display: grid; grid-template-columns: 112px 1fr 180px; align-items: start; gap: 10px; }
  .knu-ms-qr { width: 92px; height: 92px; }
  .knu-ms-qr img, .knu-ms-qr-svg { width: 100%; height: 100%; object-fit: contain; display: block; }
  .knu-ms-center-logos { display: flex; justify-content: center; align-items: center; gap: 14px; }
  .knu-ms-emblem { width: 90px; height: 90px; object-fit: contain; mix-blend-mode: multiply; }
  .knu-ms-riit-sm { width: 56px; height: 56px; object-fit: contain; border: 1px solid #d4d4d8; border-radius: 8px; padding: 3px; background: #fff; }
  .knu-right-top { display: flex; align-items: center; justify-content: flex-end; gap: 8px; }
  .knu-ms-photo { width: 54px; height: 66px; border: 1.5px solid #1f2937; overflow: hidden; background: #f8fafc; display: flex; align-items: center; justify-content: center; font-weight: 800; color: #205856; flex-shrink: 0; }
  .knu-ms-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .knu-serial-box { border: 1px solid #94a3b8; padding: 7px 9px; text-align: center; font-size: 0.7rem; font-weight: 700; color: #0f172a; background: #fff; }
  .knu-serial-micro { font-size: 0.54rem; color: #64748b; display: block; margin-bottom: 2px; }
  .knu-ms-head { text-align: center; margin-top: 2px; }
  .knu-ms-uni { margin: 0; font-size: 1.65rem; font-weight: 900; letter-spacing: 0.02em; color: #000; }
  .knu-ms-loc { font-size: 0.94rem; font-weight: 800; color: #000; margin-top: 2px; }
  .knu-ms-title { font-size: 1.02rem; font-weight: 900; color: #000; margin-top: 5px; }
  .knu-ms-sem { font-size: 0.85rem; font-weight: 800; color: #000; margin-top: 4px; }
  .knu-ms-prog { font-size: 0.85rem; font-weight: 800; color: #000; margin-top: 2px; }
  .knu-ms-intro { text-align: center; font-size: 0.82rem; line-height: 1.46; margin: 9px 0; color: #000; }

  table.knu-tbl { width: 100%; border-collapse: collapse; font-size: 0.67rem; color: #000; }
  table.knu-tbl th, table.knu-tbl td { border: 1px solid #000; padding: 5px 3px; text-align: center; vertical-align: middle; }
  table.knu-tbl th { font-size: 0.6rem; font-weight: 800; background: #fff; }
  table.knu-tbl td.left { text-align: left; padding-left: 6px; }
  table.knu-tbl tr.knu-pass-row td { font-weight: 700; font-size: 0.72rem; padding: 6px 5px; }
  .knu-college-line { font-size: 0.73rem; font-weight: 900; color: #000; margin: 7px 0 9px; display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
  .knu-comp-strip { font-size: 0.68rem; color: #1e293b; border: 1px solid #cbd5e1; background: #f8fafc; padding: 4px 8px; margin-bottom: 8px; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px; }
  .knu-bottom-grid { display: grid; grid-template-columns: 1fr 1fr 1fr; align-items: end; gap: 12px; margin-top: 8px; }
  .knu-legend { font-size: 0.7rem; line-height: 1.4; color: #000; }
  .knu-coe { text-align: center; justify-self: end; min-width: 170px; }
  .knu-coe-line { height: 40px; border-bottom: 1px solid #64748b; margin-bottom: 4px; }
  .knu-coe-lbl { font-size: 0.76rem; font-weight: 800; color: #000; }
  .knu-pub-line { font-size: 0.74rem; font-weight: 800; color: #000; }
  .knu-page-no { text-align: center; font-size: 0.74rem; font-weight: 600; color: #000; }

  .knu-p2-title { text-align: center; font-size: 1.06rem; font-weight: 900; text-decoration: underline; margin: 0 0 10px; }
  .knu-p2-rules { margin: 0 0 14px; padding-left: 18px; font-size: 0.75rem; line-height: 1.48; color: #000; }
  .knu-p2-mid { display: grid; grid-template-columns: 300px 1fr; gap: 20px; align-items: start; margin-bottom: 14px; }
  table.knu-g-tbl { width: 100%; border-collapse: collapse; font-size: 0.72rem; }
  table.knu-g-tbl th, table.knu-g-tbl td { border: 1px solid #000; padding: 4px 6px; text-align: center; }
  table.knu-g-tbl th { font-weight: 800; }

  /* Teacher Excel Workbench Modal — Crisp Fixed-Viewport Shell (Zero Vertical Overflow!) */
  .ms-modal {
    position: fixed; inset: 0; z-index: 98; display: none; align-items: center; justify-content: center;
    padding: 8px; background: rgba(15, 23, 42, 0.64); backdrop-filter: blur(4px);
  }
  .ms-modal.is-open { display: flex; }
  .ms-modal-card {
    width: 98vw; max-width: 1380px; height: 92vh; max-height: 92vh;
    display: flex; flex-direction: column; overflow: hidden;
    background: #fff; border-radius: 10px; box-shadow: 0 28px 64px rgba(15, 23, 42, 0.38);
    border: 1.5px solid #205856;
  }
  .ms-modal-form { flex: 1; display: flex; flex-direction: column; min-height: 0; overflow: hidden; }
  .ms-modal-tabs {
    display: flex; gap: 4px; align-items: center; padding: 5px 12px 0;
    background: #e5e7eb; border-bottom: 1.5px solid #205856; flex-shrink: 0;
  }
  .ms-modal-tab {
    height: 30px; padding: 0 14px; border: 1px solid #cbd5e1; border-bottom: 0;
    border-radius: 6px 6px 0 0; background: #f3f4f6; color: #475569;
    font-family: inherit; font-size: 0.74rem; font-weight: 700; cursor: pointer;
    display: inline-flex; align-items: center; gap: 5px;
  }
  .ms-modal-tab.is-active {
    background: #fff; color: #205856; border-color: #205856;
    position: relative; top: 1.5px; padding-bottom: 1.5px;
  }
  .ms-modal-body { flex: 1; overflow-y: auto; min-height: 0; background: #fff; }
  .ms-tab-pane { display: none; }
  .ms-tab-pane.is-active { display: block; }
  .ms-modal-foot {
    flex-shrink: 0; display: flex; justify-content: space-between; align-items: center;
    gap: 10px; padding: 8px 14px; background: #f3f4f6; border-top: 1.5px solid #cbd5e1; flex-wrap: wrap;
  }
  .ms-live-summary {
    display: grid; grid-template-columns: repeat(8, minmax(0, 1fr)); gap: 5px;
    background: #f4f8f7; border-top: 1px solid #cbd5e1; padding: 7px 10px; text-align: center;
  }
  .ms-live-summary div { border: 1px solid #dce6e5; background: #fff; border-radius: 4px; padding: 5px 4px; }
  .ms-live-summary span { display: block; font-size: 0.59rem; font-weight: 700; text-transform: uppercase; color: #64748b; }
  .ms-live-summary strong { font-size: 0.9rem; color: #163d3b; font-weight: 800; }

  @media (max-width: 1040px) {
    .xl-div-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .ms-live-summary { grid-template-columns: repeat(4, minmax(0, 1fr)); }
  }
  @media (max-width: 720px) {
    .ms-kpi-grid, .xl-div-grid, .ms-live-summary { grid-template-columns: 1fr; }
    .knu-p2-mid { grid-template-columns: 1fr; }
  }
  @page { size: A4 landscape; margin: 8mm; }
  @media print {
    html, body {
      display: block !important; width: 100% !important; height: auto !important;
      min-height: 0 !important; margin: 0 !important; padding: 0 !important;
      background: #fff !important; overflow: visible !important;
      -webkit-print-color-adjust: exact; print-color-adjust: exact;
    }
    .sidebar, .topbar, .app-footer, .no-print, .flash, .ms-modal, .overlay, .nav-toggle {
      display: none !important;
    }
    .app-shell, .main-area, .content, .ms-wrap, .knu-page-outer {
      display: block !important; position: static !important;
      width: 100% !important; max-width: none !important; min-width: 0 !important;
      height: auto !important; min-height: 0 !important;
      margin: 0 !important; padding: 0 !important;
      background: #fff !important; overflow: visible !important;
      border: 0 !important; box-shadow: none !important;
    }
    .knu-page {
      display: block !important; position: static !important;
      width: 100% !important; max-width: none !important; min-width: 0 !important;
      height: auto !important; min-height: 0 !important;
      margin: 0 !important; padding: 8px 14px !important;
      border: 1px solid #cbd5e1 !important; box-shadow: none !important;
      background: #fff !important; box-sizing: border-box !important;
      page-break-inside: avoid !important; break-inside: avoid !important;
      page-break-after: always !important; break-after: page !important;
    }
    .knu-page.knu-page-2 {
      page-break-before: always !important; break-before: page !important;
      page-break-after: auto !important; break-after: auto !important;
      margin-top: 0 !important;
      padding: 14px 18px !important;
    }
    .knu-page:last-of-type {
      page-break-after: auto !important; break-after: auto !important;
    }
    .knu-page table, .knu-page tr, .knu-page .knu-p2-mid, .knu-page .knu-bottom-grid {
      page-break-inside: avoid !important; break-inside: avoid !important;
    }
    .knu-ms-uni { font-size: 1.45rem !important; }
    .knu-ms-emblem { width: 74px !important; height: 74px !important; }
    .knu-ms-riit-sm { width: 48px !important; height: 48px !important; }
    .knu-ms-qr { width: 78px !important; height: 78px !important; }
    .knu-ms-intro { font-size: 0.78rem !important; margin: 6px 0 !important; }
    table.knu-tbl th, table.knu-tbl td { padding: 4px 3px !important; font-size: 0.64rem !important; }
    .knu-p2-title { font-size: 1rem !important; margin-bottom: 8px !important; }
    .knu-p2-rules { font-size: 0.72rem !important; line-height: 1.42 !important; margin-bottom: 10px !important; }
    .knu-p2-mid {
      display: table !important; width: 100% !important; table-layout: fixed !important;
      margin-bottom: 12px !important; border-spacing: 0 !important;
    }
    .knu-p2-mid > div, .knu-p2-mid > table {
      display: table-cell !important; vertical-align: top !important;
    }
    .knu-p2-mid > .knu-p2-col-l { display: table-cell !important; width: 39% !important; padding-right: 14px !important; vertical-align: top !important; }
    .knu-p2-mid > .knu-p2-col-r { display: table-cell !important; width: 61% !important; padding-left: 14px !important; vertical-align: top !important; }
    table.knu-g-tbl th, table.knu-g-tbl td { padding: 4px 5px !important; font-size: 0.69rem !important; }
  }
</style>

<div class="ms-wrap">
  <?php if ($isGuardian && $ward === null): ?>
    <section class="ms-panel" style="text-align:center;padding:30px;">
      <p class="empty-state" style="margin:0;">No student record is linked to this guardian account yet.</p>
    </section>
  <?php endif; ?>

  <?php if ($viewMs !== null):
    $subs = json_decode((string) ($viewMs['subjects_marks_json'] ?? '[]'), true);
    if (!is_array($subs)) $subs = [];
    $compTot = riit_ms_component_totals($subs);
    $rowCount = max(1, count($subs));
    $semNum = (int) $viewMs['semester'];
    $isFinalSem = ($semNum === 8);
    $romanSem = riit_roman_sem($semNum);
    $examYr = trim((string) ($viewMs['remarks'] !== '' ? $viewMs['remarks'] : date('Y')));
    $permReg = trim((string) ($viewMs['permanent_reg_no'] ?? ''));
    $qrUrl = riit_ms_qr_url($permReg, (string) $viewMs['roll_no']);
    $photo = riit_ms_photo_url($pdo, $viewMs);
    $rk = $rankMap[(int) $viewMs['id']] ?? ['rank' => 1, 'of' => 1];
    $cgpaData = $isFinalSem ? riit_compute_student_cgpa($pdo, (string) $viewMs['roll_no']) : null;
    $clearedLabels = [];
    foreach ($subs as $sx) {
        if (($sx['pf'] ?? 'P') === 'P') $clearedLabels[] = (string) ($sx['course_detail'] ?? $sx['code'] ?? '');
    }
    $pubDate = !empty($viewMs['published_at']) ? date('d-m-Y', strtotime((string) $viewMs['published_at'])) : date('d-m-Y');
  ?>
    <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;max-width:1080px;margin:0 auto;width:100%;">
      <strong style="color:#163d3b;">
        <?= e($viewMs['marksheet_no']) ?> &bull; Sem <?= e((string) $semNum) ?> &bull;
        Rank #<?= e((string) $rk['rank']) ?>/<?= e((string) $rk['of']) ?> &bull;
        <?= $isFinalSem && $cgpaData ? ('CGPA: ' . e(number_format((float) $cgpaData['cgpa'], 2))) : ('SGPA: ' . e(number_format((float) $viewMs['sgpa'], 2))) ?>
      </strong>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php if (!$isReadOnlyViewer): ?>
          <a href="#msMgmtTop" class="ms-btn-out">&darr; Marksheet List</a>
          <a href="marksheet.php" class="ms-btn-out">Close Preview</a>
        <?php endif; ?>
        <button type="button" onclick="window.print();" class="ms-btn-pri">&#128424; Print / Save 2-Page PDF</button>
      </div>
    </div>

    <div class="knu-page-outer">
      <!-- ==================== PAGE 1: MARK SHEET CUM GRADE CARD ==================== -->
      <article class="knu-page knu-page-1" aria-label="Mark Sheet Page 1">
        <div class="knu-ms-top">
          <div class="knu-ms-qr">
            <?php if ($qrUrl !== ''): ?>
              <img src="<?= e($qrUrl) ?>" alt="Verification QR">
            <?php else: ?>
              <?= riit_ms_qr_svg($viewMs['marksheet_no'] . '|' . $viewMs['roll_no'] . '|' . $viewMs['student_name']) ?>
            <?php endif; ?>
          </div>
          <div class="knu-ms-center-logos">
            <?= riit_knu_logo_markup('knu-ms-emblem') ?>
            <?= riit_logo_markup('knu-ms-riit-sm') ?>
          </div>
          <div class="knu-right-top">
            <div class="knu-serial-box">
              <span class="knu-serial-micro"><?= e($viewMs['student_name']) ?></span>
              <?= e($viewMs['marksheet_no']) ?>
            </div>
            <div class="knu-ms-photo">
              <?= $photo !== '' ? ('<img src="' . e($photo) . '" alt="Photo">') : e(strtoupper(substr((string) $viewMs['student_name'], 0, 1))) ?>
            </div>
          </div>
        </div>

        <header class="knu-ms-head">
          <h2 class="knu-ms-uni"><?= e($viewMs['university_name'] ?: 'KAZI NAZRUL UNIVERSITY') ?></h2>
          <div class="knu-ms-loc">ASANSOL, WEST BENGAL</div>
          <div class="knu-ms-title">MARK SHEET CUM GRADE CARD</div>
          <div class="knu-ms-sem">SEMESTER - <?= e($romanSem) ?> EXAMINATION, <?= e($examYr) ?></div>
          <div class="knu-ms-prog"><?= e($viewMs['course_name']) ?></div>
        </header>

        <div class="knu-ms-intro">
          The following is the statement of marks and grades obtained by <strong><?= e($viewMs['student_name']) ?></strong><br>
          bearing Roll No. <strong><?= e($viewMs['roll_no']) ?></strong> and Registration No. <strong><?= e($permReg !== '' ? $permReg : $viewMs['roll_no']) ?></strong> of <strong><?= e($viewMs['exam_session']) ?></strong> in <strong>SEMESTER - <?= e($romanSem) ?> EXAMINATION, <?= e($examYr) ?></strong>.
        </div>

        <table class="knu-tbl">
          <thead>
            <tr>
              <th style="width:46px;">COURSE<br>TYPE</th>
              <th style="width:50px;">COURSE<br>DETAILS</th>
              <th style="width:68px;">COURSE<br>CODE</th>
              <th>COURSE NAME</th>
              <th style="width:58px;">THEORY<br>PAPER</th>
              <th style="width:64px;">PRACTICAL<br>PAPER</th>
              <th style="width:68px;">ASSIGNMENT<br>PAPER</th>
              <th style="width:64px;">PRACTICAL<br>EXAM</th>
              <th style="width:54px;">VIVA<br>EXAM</th>
              <th style="width:46px;">TOTAL</th>
              <th style="width:42px;">P/F/<br>AB</th>
              <th style="width:44px;">CREDIT</th>
              <th style="width:42px;">GRADE<br>POINT</th>
              <th style="width:42px;">GRADE</th>
              <th style="width:56px;"><?= $isFinalSem ? 'SGPA /<br>CGPA' : 'SGPA' ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($subs as $idx => $s):
              $sv = riit_ms_paper_vals(is_array($s) ? $s : []);
              $sfm = max(1, (int) ($s['full_marks'] ?? 100));
              $spct = ((float) ($s['total'] ?? 0) / $sfm) * 100.0;
              $totCls = $spct > 70.0 ? 'ms-pass-blink' : ($spct >= 70.0 ? 'ms-pass-solid' : '');
            ?>
              <tr>
                <td><?= e((string) ($s['course_type'] ?? $s['type'] ?? 'MJC')) ?></td>
                <td><?= e((string) ($s['course_detail'] ?? '')) ?></td>
                <td><?= e((string) ($s['code'] ?? '')) ?></td>
                <td class="left"><?= e((string) ($s['name'] ?? '')) ?></td>
                <td><?= $sv['theory'] !== null ? e((string) $sv['theory']) : '' ?></td>
                <td><?= $sv['practical'] !== null ? e((string) $sv['practical']) : '' ?></td>
                <td><?= $sv['assignment'] !== null ? e((string) $sv['assignment']) : '' ?></td>
                <td><?= $sv['prac_exam'] !== null ? e((string) $sv['prac_exam']) : '' ?></td>
                <td><?= $sv['viva'] !== null ? e((string) $sv['viva']) : '' ?></td>
                <td class="<?= e($totCls) ?>"><strong><?= e((string) ($s['total'] ?? 0)) ?></strong></td>
                <td><?= e((string) ($s['pf'] ?? 'P')) ?></td>
                <td><?= e((string) ($s['credit'] ?? 4)) ?></td>
                <td><?= e((string) ($s['point'] ?? 0)) ?></td>
                <td><?= e((string) ($s['grade'] ?? 'P')) ?></td>
                <?php if ($idx === 0):
                  $gpaBlinkCls = (((float) $viewMs['sgpa'] >= 10.0) || ($isFinalSem && $cgpaData !== null && (float) $cgpaData['cgpa'] >= 10.0)) ? 'ms-gpa-blink' : '';
                ?>
                  <td rowspan="<?= e((string) $rowCount) ?>" class="<?= e($gpaBlinkCls) ?>">
                    <strong><?= e(number_format((float) $viewMs['sgpa'], 2)) ?></strong>
                    <?php if ($isFinalSem && $cgpaData !== null): ?>
                      <div style="margin-top:6px;padding-top:4px;border-top:1px solid #000;font-size:0.62rem;">
                        CGPA<br><strong style="font-size:0.75rem;"><?= e(number_format((float) $cgpaData['cgpa'], 2)) ?></strong>
                      </div>
                    <?php endif; ?>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
            <tr class="knu-pass-row">
              <td colspan="7"><?= $viewMs['result_status'] === 'PASS' ? 'Promoted &amp; Course(s) Cleared (Min 70% Pass)' : ('Result Status: ' . e($viewMs['result_status']) . ' (Min 70% Pass Required)') ?></td>
              <td colspan="8"><?= e(implode(' , ', array_filter($clearedLabels))) ?></td>
            </tr>
          </tbody>
        </table>

        <div class="knu-comp-strip">
          <span><strong>Theory Paper:</strong> <?= e((string) $compTot['theory']) ?></span>
          <span><strong>Practical Paper:</strong> <?= e((string) $compTot['practical']) ?></span>
          <span><strong>Assignment:</strong> <?= e((string) $compTot['assignment']) ?></span>
          <span><strong>Practical Exam:</strong> <?= e((string) $compTot['prac_exam']) ?></span>
          <span><strong>Viva Exam:</strong> <?= e((string) $compTot['viva']) ?></span>
          <span class="<?= ((float) $viewMs['percentage'] > 70.0) ? 'ms-pass-blink' : '' ?>" style="padding:1px 6px;"><strong>Grand Total:</strong> <?= e((string) $viewMs['total_obtained']) ?> / <?= e((string) $viewMs['total_full_marks']) ?> (<?= e(number_format((float) $viewMs['percentage'], 2)) ?>%)</span>
        </div>

        <div class="knu-college-line">
          <span>UNIVERSITY / COLLEGE: <?= e(strtoupper((string) ($viewMs['college_text'] ?: RIIT_FULL_NAME))) ?></span>
          <span>Rank: #<?= e((string) $rk['rank']) ?>/<?= e((string) $rk['of']) ?></span>
        </div>

        <div class="knu-bottom-grid">
          <div class="knu-pub-line">Date of Publication : <?= e($pubDate) ?></div>
          <div>
            <div class="knu-legend" style="margin-bottom:8px;">
              MJC : MAJOR COURSE &bull; MNC : MINOR COURSE<br>
              MDC : MULTIDISCIPLINARY &bull; AEC : ABILITY ENHANCEMENT<br>
              SEC : SKILL ENHANCEMENT &bull; ASSIGN. : ASSIGNMENT
            </div>
            <div class="knu-page-no">Page 1 of 2</div>
          </div>
          <div class="knu-coe">
            <div class="knu-coe-line"></div>
            <div class="knu-coe-lbl">Controller of Examinations</div>
          </div>
        </div>
      </article>

      <!-- ==================== PAGE 2: GRADING SYSTEM ==================== -->
      <article class="knu-page knu-page-2" aria-label="Grading System Page 2">
        <h3 class="knu-p2-title">GRADING SYSTEM</h3>
        <ol class="knu-p2-rules">
          <li>The Semester Grade Point Average (SGPA) will be computed in each semester as per the following formula:<br>
            <div style="text-align:center;font-weight:700;margin:2px 0;">SGPA (S<sub>i</sub>) = &Sigma;(C<sub>i</sub> &times; G<sub>i</sub>) / &Sigma; C<sub>i</sub></div>
            C<sub>i</sub> = The number of credits allotted to a particular course, G<sub>i</sub> = Grade points corresponding to the grade awarded for the course.
          </li>
          <li>The Cumulative Grade Point Average (CGPA) will be computed automatically at the end of Semester VIII as per the following formula:<br>
            <div style="text-align:center;font-weight:700;margin:2px 0;">CGPA = &Sigma;(*C<sub>i</sub> &times; S<sub>i</sub>) / &Sigma; *C<sub>i</sub></div>
            *C<sub>i</sub> = Total credits of the corresponding semesters, S<sub>i</sub> = SGPA of the corresponding semesters.
          </li>
          <li>The SGPA and CGPA shall be rounded off to 2 decimal points and reported in the transcripts (Illustration A and Illustration B).</li>
          <li>Conversion of SGPA / CGPA into Percentage of Marks: Ten (10) times of SGPA / CGPA.</li>
          <li>The letter grades and the corresponding grade points are as follows:</li>
        </ol>

        <div class="knu-p2-mid">
          <div class="knu-p2-col-l">
            <table class="knu-g-tbl">
              <thead><tr><th>Letter Grade</th><th>Percentage of Marks</th><th>Grade Point</th></tr></thead>
              <tbody>
                <tr><td class="left">O (Outstanding)</td><td>90 - 100</td><td>10</td></tr>
                <tr><td class="left">A+ (Excellent)</td><td>80 - Below 90</td><td>9</td></tr>
                <tr><td class="left">A (Minimum Pass: 70%)</td><td>70 - Below 80</td><td>8</td></tr>
                <tr><td class="left" style="color:#b91c1c;font-weight:700;">F (Fail &mdash; Below 70%)</td><td>Below 70</td><td>0</td></tr>
                <tr><td class="left">Ab (Absent)</td><td>0</td><td>0</td></tr>
              </tbody>
            </table>
          </div>

          <div class="knu-p2-col-r">
            <div style="text-align:center;font-size:0.78rem;font-weight:800;margin-bottom:5px;">Illustration A: Semester Grade Point Average (SGPA)</div>
            <table class="knu-g-tbl">
              <thead>
                <tr><th rowspan="2"></th><th rowspan="2">Course</th><th>Credit</th><th>Letter Grade</th><th>Grade Point</th><th>Credit Point</th></tr>
                <tr><th>(C<sub>i</sub>)</th><th>Grade</th><th>(G<sub>i</sub>)</th><th>(C<sub>i</sub> &times; G<sub>i</sub>)</th></tr>
              </thead>
              <tbody>
                <tr><td rowspan="5"><strong>Semester-1</strong></td><td>Course -1</td><td>5</td><td>O</td><td>10</td><td>50</td></tr>
                <tr><td>Course -2</td><td>5</td><td>A</td><td>8</td><td>40</td></tr>
                <tr><td>Course -3</td><td>4</td><td>B</td><td>6</td><td>24</td></tr>
                <tr><td>Course -4</td><td>2</td><td>C</td><td>5</td><td>10</td></tr>
                <tr><td><strong>Total</strong></td><td><strong>16</strong></td><td></td><td></td><td><strong>124</strong></td></tr>
              </tbody>
            </table>
            <div style="text-align:center;font-size:0.72rem;margin-top:6px;">Thus, SGPA (S<sub>i</sub>) = &Sigma;(C<sub>i</sub> &times; G<sub>i</sub>) / &Sigma; C<sub>i</sub> = 124 / 16 = <strong>7.75</strong></div>
          </div>
        </div>

        <div style="text-align:center;font-size:0.78rem;font-weight:800;margin-bottom:5px;">Illustration B: Cumulative Grade Point Average [CGPA]</div>
        <table class="knu-g-tbl" style="margin-bottom:14px;">
          <thead><tr><th>Semester 1</th><th>Semester 2</th><th>Semester 3</th><th>Semester 4</th><th>Semester 5</th><th>Semester 6</th><th>Semester 7</th><th>Semester 8</th></tr></thead>
          <tbody>
            <tr><td><strong>Credit 20</strong></td><td><strong>Credit 22</strong></td><td><strong>Credit 20</strong></td><td><strong>Credit 24</strong></td><td><strong>Credit 20</strong></td><td><strong>Credit 22</strong></td><td><strong>Credit 26</strong></td><td><strong>Credit 20</strong></td></tr>
            <tr><td>SGPA</td><td>SGPA</td><td>SGPA</td><td>SGPA</td><td>SGPA</td><td>SGPA</td><td>SGPA</td><td>SGPA</td></tr>
            <tr><td>8.36</td><td>7.00</td><td>6.36</td><td>7.36</td><td>8.36</td><td>6.00</td><td>6.35</td><td>6.00</td></tr>
            <tr><td colspan="8" style="font-size:0.7rem;">CGPA = &Sigma;(*C<sub>i</sub> &times; S<sub>i</sub>) / &Sigma; *C<sub>i</sub> = 1209.34 / 174 = <strong>6.95</strong></td></tr>
          </tbody>
        </table>
        <div class="knu-page-no">Page 2 of 2</div>
      </article>
    </div>
  <?php endif; ?>

  <?php if ($isReadOnlyViewer): ?>
    <?php if (empty($marksheets) && !($isGuardian && $ward === null)): ?>
      <section class="ms-panel" style="text-align:center;padding:34px 20px;">
        <h3 style="margin:0 0 6px;color:#163d3b;">No Published Marksheets Yet</h3>
        <p class="empty-state" style="margin:0;">Official published marksheets will appear here automatically once released by the Teacher.</p>
      </section>
    <?php elseif (!empty($marksheets)): ?>
      <section class="xl-window no-print">
        <div class="xl-titlebar">
          <span>&#128202; <?= $isGuardian ? "Ward's Published Marksheets" : 'My Published Semester Marksheets' ?></span>
          <span class="xl-badge"><?= e((string) count($marksheets)) ?> Record(s)</span>
        </div>
        <div class="xl-scroll">
          <table class="xl-grid">
            <thead>
              <tr class="xl-colhdr"><th></th><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th><th>G</th><th>H</th><th>I</th></tr>
              <tr class="xl-lblhdr"><th class="xl-rn">#</th><th>Serial No</th><th>Course / Sem</th><th>Rank</th><th>Theory Paper</th><th>Prac. Paper</th><th>Assign / Prac.Exam / Viva</th><th>Total / %</th><th>SGPA / CGPA</th><th>Action</th></tr>
            </thead>
            <tbody>
              <?php $rn = 1; foreach ($marksheets as $m):
                $rk = $rankMap[(int) $m['id']] ?? ['rank' => 1, 'of' => 1];
                $is8 = ((int) $m['semester'] === 8);
                $cg = $is8 ? riit_compute_student_cgpa($pdo, (string) $m['roll_no']) : null;
                $subsRow = json_decode((string) ($m['subjects_marks_json'] ?? '[]'), true);
                $ct = riit_ms_component_totals(is_array($subsRow) ? $subsRow : []);
                $rowTotCls = ((float) $m['percentage'] > 70.0) ? 'ms-pass-blink' : (((float) $m['percentage'] >= 70.0) ? 'ms-pass-solid' : '');
              ?>
                <tr>
                  <td class="xl-rn"><?= e((string) $rn++) ?></td>
                  <td><strong><?= e($m['marksheet_no']) ?></strong></td>
                  <td style="text-align:center;"><?= e($m['course_code']) ?> &bull; Sem <?= e((string) $m['semester']) ?></td>
                  <td style="text-align:center;">#<?= e((string) $rk['rank']) ?>/<?= e((string) $rk['of']) ?></td>
                  <td style="text-align:center;"><?= e((string) $ct['theory']) ?></td>
                  <td style="text-align:center;"><?= e((string) $ct['practical']) ?></td>
                  <td style="text-align:center;"><?= e((string) $ct['assignment']) ?> / <?= e((string) $ct['prac_exam']) ?> / <?= e((string) $ct['viva']) ?></td>
                  <td class="<?= e($rowTotCls) ?>" style="text-align:center;"><strong><?= e((string) $m['total_obtained']) ?>/<?= e((string) $m['total_full_marks']) ?></strong> (<?= e((string) $m['percentage']) ?>%)</td>
                  <?php $gpaCellCls = (((float) $m['sgpa'] >= 10.0) || ($cg && (float) $cg['cgpa'] >= 10.0)) ? 'ms-gpa-blink' : ''; ?>
                  <td class="<?= e($gpaCellCls) ?>" style="text-align:center;"><strong><?= e(number_format((float) $m['sgpa'], 2)) ?></strong><?= $cg ? ('<div style="font-size:0.65rem;color:#15803d;font-weight:700;">CGPA ' . e(number_format((float) $cg['cgpa'], 2)) . '</div>') : '' ?></td>
                  <td style="text-align:center;"><a href="marksheet.php?view=<?= e((string) $m['id']) ?>" class="ms-btn-pri" style="height:26px;padding:0 9px;font-size:0.7rem;">View / Print</a></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endif; ?>
  <?php else: ?>
    <!-- TEACHER (FULL CONTROL) / ADMIN & PRINCIPAL (VIEW ALL READ-ONLY) -->
    <div id="msMgmtTop" class="no-print" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
      <span style="font-size:0.81rem;color:#64748b;">
        <?= $canManage ? 'Teacher Excel Workbench: Theory Paper, Practical Paper, Assignment Paper, Practical Exam &amp; Viva Exam &bull; Min 70% Pass (Auto Blink &gt;70%).' : 'Read-Only Excel Directory: Admin &amp; Principal can inspect, print &amp; export all marksheets. Min 70% Pass Rule.' ?>
      </span>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="marksheet.php?export=csv" class="ms-btn-out">&#8681; Export CSV</a>
        <?php if ($canManage): ?>
          <button type="button" id="msNewBtn" class="ms-btn-pri">+ Excel Marksheet Entry (15 Div / 24 Cat)</button>
        <?php endif; ?>
      </div>
    </div>

    <section class="ms-kpi-grid no-print">
      <article class="ms-kpi"><div class="ms-kpi-lbl">Total Marksheets Entered</div><div class="ms-kpi-val"><?= e((string) $kpiTotal) ?></div></article>
      <article class="ms-kpi"><div class="ms-kpi-lbl">Published (Visible)</div><div class="ms-kpi-val" style="color:#15803d;"><?= e((string) $kpiPub) ?></div></article>
      <article class="ms-kpi"><div class="ms-kpi-lbl">Draft / On Hold</div><div class="ms-kpi-val" style="color:#b45309;"><?= e((string) $kpiDraft) ?></div></article>
      <article class="ms-kpi"><div class="ms-kpi-lbl">Pass Rate / Avg SGPA</div><div class="ms-kpi-val" style="color:#205856;"><?= e((string) $passRate) ?>% <span style="font-size:0.85rem;color:#64748b;">(<?= e($avgSgpaAll) ?>)</span></div></article>
    </section>

    <!-- ======== EXCEL WORKSHEET 1: ALL ENTERED MARKSHEETS DATA TABLE ======== -->
    <section class="xl-window no-print">
      <div class="xl-titlebar">
        <span>&#128203; RIIT_KNU_Marksheets_Master.xlsx &mdash; Entry Data Table</span>
        <div style="display:flex;gap:6px;align-items:center;">
          <span class="xl-badge">Theory | Prac. Paper | Assign. | Prac. Exam | Viva</span>
          <span class="xl-badge">Min 70% Pass</span>
        </div>
      </div>

      <div class="xl-toolbar">
        <input type="text" id="dtSearch" placeholder="Search Name / Roll / Reg / Serial..." style="min-width:210px;flex:1;">
        <select id="dtCourse">
          <option value="">All Courses</option>
          <?php foreach ($courses as $c): ?><option value="<?= e(strtoupper((string) $c['code'])) ?>"><?= e($c['code']) ?></option><?php endforeach; ?>
        </select>
        <select id="dtSem">
          <option value="">All Semesters</option>
          <?php for ($s = 1; $s <= 8; $s++): ?><option value="<?= e((string) $s) ?>">Sem <?= e((string) $s) ?></option><?php endfor; ?>
        </select>
        <select id="dtStatus">
          <option value="">All Status</option>
          <option value="Published">Published</option>
          <option value="Draft">Draft</option>
          <option value="On Hold">On Hold</option>
        </select>
      </div>

      <div class="xl-formulabar">
        <div class="xl-cellref">A1:M<?= e((string) max(2, $kpiTotal + 1)) ?></div>
        <div class="xl-fx">fx</div>
        <div class="xl-fval">
          <span id="dtFormula">=COUNTA(B2:B<?= e((string) max(2, $kpiTotal + 1)) ?>) &nbsp;&rarr;&nbsp; <?= e((string) $kpiTotal) ?> marksheet record(s)</span>
          <span style="color:#64748b;font-size:0.68rem;">Excel Grid View &bull; Click Edit to open 15-Div / 24-Cat Entry Sheet</span>
        </div>
      </div>

      <div class="xl-scroll">
        <table class="xl-grid" id="dtTable">
          <thead>
            <tr class="xl-colhdr">
              <th class="xl-rn"></th>
              <th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th>
              <th>G</th><th>H</th><th>I</th><th>J</th><th>K</th><th>L</th><th>M</th>
            </tr>
            <tr class="xl-lblhdr">
              <th class="xl-rn">1</th>
              <th>Serial No</th>
              <th>Student Name</th>
              <th>Roll No</th>
              <th>Reg No</th>
              <th>Course</th>
              <th>Sem</th>
              <th>Theory Paper</th>
              <th>Prac. Paper</th>
              <th>Assign.</th>
              <th>Prac. Exam</th>
              <th>Viva</th>
              <th>Total / % / Rank / SGPA</th>
              <th>Status &amp; Action</th>
            </tr>
          </thead>
          <tbody id="dtBody">
            <?php if (empty($marksheets)): ?>
              <tr><td class="xl-rn">2</td><td colspan="13" class="empty-state" style="text-align:center;padding:24px;">No marksheets entered yet. Click <strong>+ Excel Marksheet Entry</strong> above to start.</td></tr>
            <?php else: ?>
              <?php $rNum = 2; foreach ($marksheets as $m):
                $rk = $rankMap[(int) $m['id']] ?? ['rank' => 1, 'of' => 1];
                $is8 = ((int) $m['semester'] === 8);
                $cg = $is8 ? riit_compute_student_cgpa($pdo, (string) $m['roll_no']) : null;
                $subsArr = json_decode((string) ($m['subjects_marks_json'] ?? '[]'), true);
                if (!is_array($subsArr)) $subsArr = [];
                $ct = riit_ms_component_totals($subsArr);
                $metaArr = json_decode((string) ($m['meta_json'] ?? '{}'), true);
                if (!is_array($metaArr)) $metaArr = [];
                $photoUrlRow = riit_ms_photo_url($pdo, $m);
                $qrUrlRow = riit_ms_qr_url((string) $m['permanent_reg_no'], (string) $m['roll_no']);
                $editPayload = htmlspecialchars(json_encode([
                    'id' => (int) $m['id'], 'registration_id' => (int) ($m['registration_id'] ?? 0),
                    'marksheet_no' => (string) $m['marksheet_no'], 'student_name' => (string) $m['student_name'],
                    'parent_name' => (string) $m['parent_name'], 'roll_no' => (string) $m['roll_no'],
                    'permanent_reg_no' => (string) $m['permanent_reg_no'], 'abc_id' => (string) $m['abc_id'],
                    'course_id' => (int) ($m['course_id'] ?? 0), 'semester' => (int) $m['semester'],
                    'exam_session' => (string) $m['exam_session'], 'remarks' => (string) $m['remarks'],
                    'university_name' => (string) ($m['university_name'] ?: 'KAZI NAZRUL UNIVERSITY'),
                    'college_text' => (string) ($m['college_text'] ?: '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY'),
                    'status' => (string) $m['status'],
                    'photo_url' => $photoUrlRow, 'qr_url' => $qrUrlRow,
                    'meta' => $metaArr,
                    'subjects' => $subsArr,
                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                $searchBlob = strtolower($m['marksheet_no'] . ' ' . $m['student_name'] . ' ' . $m['roll_no'] . ' ' . $m['permanent_reg_no'] . ' ' . $m['course_code']);
              ?>
                <tr class="js-dt-row"
                    data-search="<?= e($searchBlob) ?>"
                    data-course="<?= e(strtoupper((string) $m['course_code'])) ?>"
                    data-sem="<?= e((string) $m['semester']) ?>"
                    data-status="<?= e((string) $m['status']) ?>">
                  <td class="xl-rn"><?= e((string) $rNum++) ?></td>
                  <td style="white-space:nowrap;"><strong><?= e($m['marksheet_no']) ?></strong></td>
                  <td><strong><?= e($m['student_name']) ?></strong></td>
                  <td style="white-space:nowrap;text-align:center;"><?= e($m['roll_no']) ?></td>
                  <td style="white-space:nowrap;text-align:center;font-size:0.69rem;"><?= e($m['permanent_reg_no'] ?: '—') ?></td>
                  <td style="text-align:center;font-weight:700;"><?= e($m['course_code']) ?></td>
                  <td style="text-align:center;">S<?= e((string) $m['semester']) ?></td>
                  <td style="text-align:center;"><?= e((string) $ct['theory']) ?></td>
                  <td style="text-align:center;"><?= e((string) $ct['practical']) ?></td>
                  <td style="text-align:center;font-weight:700;color:#205856;"><?= e((string) $ct['assignment']) ?></td>
                  <td style="text-align:center;font-weight:700;color:#1e40af;"><?= e((string) $ct['prac_exam']) ?></td>
                  <td style="text-align:center;font-weight:700;color:#166534;"><?= e((string) $ct['viva']) ?></td>
                  <td class="<?= ((float) $m['percentage'] > 70.0) ? 'ms-pass-blink' : (((float) $m['percentage'] >= 70.0) ? 'ms-pass-solid' : '') ?>" style="text-align:center;white-space:nowrap;">
                    <strong><?= e((string) $m['total_obtained']) ?>/<?= e((string) $m['total_full_marks']) ?></strong> (<?= e((string) $m['percentage']) ?>%)
                    <div style="font-size:0.66rem;color:#334155;">
                      #<?= e((string) $rk['rank']) ?>/<?= e((string) $rk['of']) ?> &bull;
                      <span class="<?= (((float) $m['sgpa'] >= 10.0) || ($cg && (float) $cg['cgpa'] >= 10.0)) ? 'ms-gpa-blink' : '' ?>">
                        SGPA <strong><?= e(number_format((float) $m['sgpa'], 2)) ?></strong>
                        <?= $cg ? (' &bull; CGPA <strong>' . e(number_format((float) $cg['cgpa'], 2)) . '</strong>') : '' ?>
                      </span>
                    </div>
                  </td>
                  <td style="text-align:right;white-space:nowrap;">
                    <div style="display:flex;gap:3px;justify-content:flex-end;align-items:center;margin-bottom:3px;">
                      <span class="ms-pill <?= $m['result_status'] === 'PASS' ? 'ms-ok' : 'ms-red' ?>"><?= e($m['result_status']) ?></span>
                      <span class="ms-pill <?= $m['status'] === 'Published' ? 'ms-ok' : 'ms-pen' ?>"><?= e($m['status']) ?></span>
                    </div>
                    <div style="display:inline-flex;gap:3px;">
                      <a href="marksheet.php?view=<?= e((string) $m['id']) ?>" class="ms-btn-out" style="height:24px;padding:0 6px;font-size:0.67rem;">View</a>
                      <?php if ($canManage): ?>
                        <button type="button" class="ms-btn-out js-ms-edit" data-ms="<?= $editPayload ?>" style="height:24px;padding:0 6px;font-size:0.67rem;">Edit</button>
                        <?php if ($m['status'] !== 'Published'): ?>
                          <form method="post" action="marksheet.php" style="display:inline;"><?= riit_csrf_field() ?><input type="hidden" name="form_action" value="publish"><input type="hidden" name="ms_id" value="<?= e((string) $m['id']) ?>"><button type="submit" class="ms-btn-pri" style="height:24px;padding:0 6px;font-size:0.67rem;background:#15803d;">Pub</button></form>
                        <?php else: ?>
                          <form method="post" action="marksheet.php" style="display:inline;"><?= riit_csrf_field() ?><input type="hidden" name="form_action" value="hold"><input type="hidden" name="ms_id" value="<?= e((string) $m['id']) ?>"><button type="submit" class="ms-btn-out" style="height:24px;padding:0 6px;font-size:0.67rem;color:#b45309;">Hold</button></form>
                        <?php endif; ?>
                        <form method="post" action="marksheet.php" style="display:inline;" onsubmit="return confirm('Delete this marksheet?');"><?= riit_csrf_field() ?><input type="hidden" name="form_action" value="delete"><input type="hidden" name="ms_id" value="<?= e((string) $m['id']) ?>"><button type="submit" class="ms-btn-out" style="height:24px;padding:0 6px;font-size:0.67rem;color:#b91c1c;">Del</button></form>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

      <div class="xl-statusbar">
        <div class="xl-sheet-tabs">
          <span class="xl-sheet-tab">Sheet1: Marksheets</span>
          <span style="font-size:0.66rem;color:#64748b;">Ready</span>
        </div>
        <span>Count: <strong id="dtVisCount"><?= e((string) $kpiTotal) ?></strong> &nbsp;|&nbsp; Published: <strong><?= e((string) $kpiPub) ?></strong> &nbsp;|&nbsp; Avg SGPA: <strong><?= e($avgSgpaAll) ?></strong></span>
      </div>
    </section>

    <!-- ======== EXCEL WORKSHEET 2: SUMMARY DATA REPORT (COURSE & SEM 1-8 COUNTS) ======== -->
    <?php
      $byCourse = [];
      $bySem = array_fill(1, 8, 0);
      foreach ($marksheets as $mRow) {
          $ccKey = strtoupper((string) ($mRow['course_code'] ?: 'OTHER'));
          if (!isset($byCourse[$ccKey])) {
              $byCourse[$ccKey] = ['total' => 0, 'published' => 0, 'draft' => 0, 'pass' => 0, 'fail' => 0, 'sem' => array_fill(1, 8, 0)];
          }
          $byCourse[$ccKey]['total']++;
          if ($mRow['status'] === 'Published') $byCourse[$ccKey]['published']++; else $byCourse[$ccKey]['draft']++;
          if ($mRow['result_status'] === 'PASS') $byCourse[$ccKey]['pass']++; else $byCourse[$ccKey]['fail']++;
          $sm = (int) $mRow['semester'];
          if ($sm >= 1 && $sm <= 8) { $bySem[$sm]++; $byCourse[$ccKey]['sem'][$sm]++; }
      }
    ?>
    <section class="xl-window no-print">
      <div class="xl-titlebar" style="background:#334155;">
        <span>&#128200; Marksheet Entry Summary Data Report &mdash; Course &amp; Semester Matrix</span>
        <span class="xl-badge">Total Entered: <?= e((string) $kpiTotal) ?></span>
      </div>
      <div class="xl-formulabar">
        <div class="xl-cellref">B2:I<?= e((string) max(2, count($byCourse) + 1)) ?></div>
        <div class="xl-fx">fx</div>
        <div class="xl-fval">=SUM(B2:I<?= e((string) max(2, count($byCourse) + 1)) ?>) &nbsp;&rarr;&nbsp; <?= e((string) $kpiTotal) ?> total marksheets across BCA, BBA &amp; Semesters 1&ndash;8</div>
      </div>
      <div class="xl-scroll">
        <table class="xl-grid">
          <thead>
            <tr class="xl-colhdr">
              <th class="xl-rn"></th><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th><th>G</th><th>H</th><th>I</th><th>J</th><th>K</th><th>L</th><th>M</th>
            </tr>
            <tr class="xl-lblhdr">
              <th class="xl-rn">1</th><th>Course</th>
              <?php for ($s = 1; $s <= 8; $s++): ?><th>Sem <?= e((string) $s) ?></th><?php endfor; ?>
              <th>Total</th><th>Published</th><th>Pass</th><th>Back/Fail</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($byCourse)): ?>
              <tr><td class="xl-rn">2</td><td colspan="13" class="empty-state" style="text-align:center;padding:16px;">No marksheet summary data yet.</td></tr>
            <?php else: ?>
              <?php $sr = 2; foreach ($byCourse as $ccKey => $st): ?>
                <tr>
                  <td class="xl-rn"><?= e((string) $sr++) ?></td>
                  <td><strong><?= e($ccKey) ?></strong></td>
                  <?php for ($s = 1; $s <= 8; $s++): ?><td style="text-align:center;"><?= e((string) $st['sem'][$s]) ?></td><?php endfor; ?>
                  <td style="text-align:center;font-weight:800;color:#163d3b;"><?= e((string) $st['total']) ?></td>
                  <td style="text-align:center;font-weight:700;color:#15803d;"><?= e((string) $st['published']) ?></td>
                  <td style="text-align:center;font-weight:700;color:#166534;"><?= e((string) $st['pass']) ?></td>
                  <td style="text-align:center;font-weight:700;color:#b91c1c;"><?= e((string) $st['fail']) ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
          <tfoot>
            <tr>
              <td class="xl-rn">&Sigma;</td>
              <td>TOTAL</td>
              <?php for ($s = 1; $s <= 8; $s++): ?><td><?= e((string) $bySem[$s]) ?></td><?php endfor; ?>
              <td><?= e((string) $kpiTotal) ?></td>
              <td><?= e((string) $kpiPub) ?></td>
              <td><?= e((string) $kpiPass) ?></td>
              <td><?= e((string) max(0, $kpiTotal - $kpiPass)) ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
      <div class="xl-statusbar">
        <div class="xl-sheet-tabs"><span class="xl-sheet-tab" style="border-bottom-color:#334155;color:#334155;">Sheet2: Summary</span></div>
        <span>Sem 1&ndash;8 Aggregate Live Matrix</span>
      </div>
    </section>

    <?php if ($canManage): ?>
    <!-- ==================== TEACHER EXCEL-STYLE 15-DIVISION / 24-CATEGORY MARKSHEET MODAL ==================== -->
    <div id="msModal" class="ms-modal" role="dialog" aria-modal="true" aria-label="Excel Marksheet Workbench">
      <div class="ms-modal-card">
        <div class="xl-titlebar">
          <span id="msModalTitle">&#128218; Excel Marksheet Workbench &mdash; 15 Divisions &amp; 24 Categories</span>
          <div style="display:flex;align-items:center;gap:8px;">
            <span class="xl-badge">Arrow / Tab / Enter Navigation</span>
            <button type="button" id="msCloseBtn" style="border:0;background:rgba(255,255,255,0.2);color:#fff;width:28px;height:28px;border-radius:5px;font-size:1.15rem;cursor:pointer;line-height:1;">&times;</button>
          </div>
        </div>

        <!-- Auto-Fetch Student Bar (always pinned at top of modal) -->
        <div class="ms-lookup-bar" style="flex-shrink:0;padding:7px 12px;">
          <strong style="font-size:0.74rem;color:#205856;">&#128269; Reg No / Roll No:</strong>
          <input id="msLookupIn" type="text" placeholder="Enter Student Reg No or Roll No (Press Enter or Click Fetch)..." style="flex:1;min-width:220px;height:30px;border:1.5px solid #cddbd9;border-radius:5px;padding:0 10px;font-family:inherit;font-size:0.78rem;">
          <button type="button" id="msLookupBtn" class="ms-btn-pri" style="height:30px;font-size:0.74rem;">Auto-Fetch Photo, QR &amp; Details</button>
          <button type="button" id="msUnlockBtn" class="ms-btn-out" style="height:30px;font-size:0.7rem;display:none;">Unlock Identity</button>
          <span id="msLookupStatus" style="font-size:0.72rem;color:#64748b;font-weight:600;"></span>
        </div>

        <!-- Compact Tab Switcher: keeps Marks Sheet on ONE screen with zero scrolling -->
        <div class="ms-modal-tabs" role="tablist">
          <button type="button" class="ms-modal-tab is-active" data-mstab="marks" role="tab">&#128202; Marks Entry Sheet (Excel)</button>
          <button type="button" class="ms-modal-tab" data-mstab="meta" role="tab">&#128450; 15 Divisions &amp; 24 Categories</button>
          <span style="margin-left:auto;font-size:0.66rem;color:#475569;font-weight:600;padding-right:4px;">Min 70% Pass &bull; Blink &gt;70% &amp; SGPA/CGPA &ge;10</span>
        </div>

        <form method="post" action="marksheet.php" id="msForm" class="ms-modal-form">
          <?= riit_csrf_field() ?>
          <input type="hidden" name="form_action" value="save">
          <input type="hidden" name="ms_id" id="ms_id" value="0">
          <input type="hidden" name="registration_id" id="ms_reg_id" value="0">

          <div class="ms-modal-body">
            <!-- TAB 1 (DEFAULT): Compact Photo/QR Strip + Excel 5-Category Marks Sheet + Live Summary -->
            <div class="ms-tab-pane is-active" data-mspane="marks">
              <!-- Auto-Fetched Locked Identity Strip: Photo + QR Code + Student Summary -->
              <div id="msIdPreview" class="ms-id-preview" style="padding:6px 12px;">
                <div class="ms-live-photo" id="msLivePhoto" style="width:42px;height:50px;"><span id="msLivePhotoFallback">?</span><img id="msLivePhotoImg" src="" alt="Student Photo" style="display:none;"></div>
                <div class="ms-live-qr" id="msLiveQr" style="width:50px;height:50px;"><span style="font-size:0.55rem;color:#64748b;">QR</span></div>
                <div class="ms-id-meta" id="msIdMeta">
                  <strong>Verified Student Profile Loaded</strong> &mdash; Identity fields are locked so the Teacher only enters marks below.
                </div>
              </div>

          <!-- ========== EXCEL FORMULA BAR FOR MARKS GRID (SIMPLIFIED 5-CATEGORY ENTRY) ========== -->
          <div class="xl-formulabar" id="msDiv7">
            <div class="xl-cellref" id="xlActiveRef">E2</div>
            <div class="xl-fx">fx</div>
            <div class="xl-fval">
              <span id="xlFormulaText">Formula: =SUM(E:I) [Theory Paper + Practical Paper + Assignment Paper + Practical Exam + Viva Exam] &bull; Min 70% Pass (Blinks &gt;70%)</span>
              <span style="display:inline-flex;gap:5px;align-items:center;">
                <button type="button" id="msUndoBtn" class="ms-btn-out" style="height:22px;padding:0 7px;font-size:0.67rem;" title="Undo (Ctrl+Z)" disabled>&#8630; Undo</button>
                <button type="button" id="msRedoBtn" class="ms-btn-out" style="height:22px;padding:0 7px;font-size:0.67rem;" title="Redo (Ctrl+Y)" disabled>&#8631; Redo</button>
                <button type="button" id="msAddRow" class="ms-btn-out" style="height:22px;padding:0 8px;font-size:0.68rem;">+ Add Paper Row</button>
              </span>
            </div>
          </div>

          <!-- Validation Error Banner (blocks accidental over-marks / negative mistakes) -->
          <div id="msErrBanner" class="ms-err-banner"></div>

          <!-- Authentic Excel Marks Entry Grid (Clean & Simple 5 Exam Categories) -->
          <div class="xl-scroll" style="max-height:360px;">
            <table class="xl-grid" id="msExcelTbl">
              <thead>
                <tr class="xl-colhdr">
                  <th class="xl-rn"></th>
                  <th data-col="A">A</th><th data-col="B">B</th><th data-col="C">C</th><th data-col="D">D</th>
                  <th data-col="E">E</th><th data-col="F">F</th><th data-col="G">G</th><th data-col="H">H</th><th data-col="I">I</th>
                  <th data-col="J">J</th><th data-col="K">K</th><th data-col="L">L</th><th data-col="M">M</th><th data-col="N">N</th>
                </tr>
                <tr class="xl-lblhdr">
                  <th class="xl-rn">1</th>
                  <th title="Div 07 / Cat 14">Type<br><small>D7·C14</small></th>
                  <th title="Div 07 / Cat 15">Detail<br><small>D7·C15</small></th>
                  <th title="Div 07 / Cat 15">Code<br><small>D7·C15</small></th>
                  <th style="min-width:190px;" title="Div 07 / Cat 15">Course Name<br><small>D7·C15</small></th>
                  <th style="width:74px;background:#f8fafc;" id="msDiv8" title="Div 08 / Cat 16">Theory Paper<br><small>D8·C16</small></th>
                  <th style="width:82px;background:#f8fafc;" id="msDiv9" title="Div 09 / Cat 17">Practical Paper<br><small>D9·C17</small></th>
                  <th style="width:82px;background:#f0f7f6;" id="msDiv10" title="Div 10 / Cat 18">Assignment Paper<br><small>D10·C18</small></th>
                  <th style="width:80px;background:#eff6ff;" id="msDiv11" title="Div 11 / Cat 19">Practical Exam<br><small>D11·C19</small></th>
                  <th style="width:70px;background:#f0fdf4;" id="msDiv12" title="Div 12 / Cat 20">Viva Exam<br><small>D12·C20</small></th>
                  <th style="width:54px;" id="msDiv13" title="Div 13 / Cat 21">Full<br><small>D13·C21</small></th>
                  <th style="width:46px;" title="Div 13 / Cat 21">Cr<br><small>D13·C21</small></th>
                  <th style="width:74px;" title="Auto Total (Blinks > 70%)">Total<br><small>&gt;70% Blink</small></th>
                  <th style="width:72px;" title="Auto P/F/GP/Grade">Gr / GP<br><small>Min 70%</small></th>
                  <th style="width:32px;">Del</th>
                </tr>
              </thead>
              <tbody id="msRows"></tbody>
              <tfoot>
                <tr>
                  <td class="xl-rn">&Sigma;</td>
                  <td colspan="4" style="text-align:right;padding-right:8px;">SHEET COLUMN TOTALS:</td>
                  <td id="ftTH">0</td>
                  <td id="ftPR">0</td>
                  <td id="ftASN" style="color:#205856;">0</td>
                  <td id="ftPEX" style="color:#1e40af;">0</td>
                  <td id="ftVIVA" style="color:#166534;">0</td>
                  <td id="ftFull">0</td>
                  <td id="ftCr">0</td>
                  <td id="ftTot">0</td>
                  <td id="ftPct">0%</td>
                  <td></td>
                </tr>
              </tfoot>
            </table>
          </div>

          <!-- ========== DIV 14 (CAT 22): LIVE SGPA / CGPA / RANK & RESULT SUMMARY ========== -->
          <div class="ms-live-summary" id="msDiv14">
            <div><span>Theory Paper</span><strong id="lvTh">0</strong></div>
            <div><span>Practical Paper</span><strong id="lvPr">0</strong></div>
            <div><span>Assignment</span><strong id="lvAs" style="color:#205856;">0</strong></div>
            <div><span>Practical Exam</span><strong id="lvPex" style="color:#1e40af;">0</strong></div>
            <div><span>Viva Exam</span><strong id="lvVv" style="color:#166534;">0</strong></div>
            <div id="lvTotCard"><span>Grand Total / %</span><strong id="lvTot">0 / 0</strong> <small id="lvPct" style="display:block;font-size:0.65rem;color:#64748b;">0.00%</small></div>
            <div id="lvSgpaCard"><span id="lvGpaLbl">SGPA (Sem 1–7)</span><strong id="lvSgpa">0.00</strong> <small id="lvCgpa" style="display:block;font-size:0.62rem;color:#64748b;">Sem 8 Only</small></div>
            <div><span>D14&middot;C22 Result (Min 70%)</span><strong id="lvRes" style="color:#15803d;">PASS</strong></div>
          </div>
            </div> <!-- /TAB 1: Marks Entry Sheet -->

            <!-- TAB 2: ALL 15 DIVISIONS & 24 CATEGORIES METADATA -->
            <div class="ms-tab-pane" data-mspane="meta">
              <div class="ms-jump-bar">
                <span style="font-size:0.62rem;font-weight:800;color:#163d3b;margin-right:3px;">15 DIVISIONS:</span>
                <?php
                  $divLabels = [
                    1=>'D1:Identity', 2=>'D2:ABC/Family', 3=>'D3:Inst.', 4=>'D4:Prog/Sem', 5=>'D5:Session',
                    6=>'D6:Attend.', 7=>'D7:Paper', 8=>'D8:Theory', 9=>'D9:Prac.Paper', 10=>'D10:Assign.',
                    11=>'D11:Prac.Exam', 12=>'D12:Viva', 13=>'D13:Max/Cr', 14=>'D14:GPA/Rank', 15=>'D15:Audit/Pub',
                  ];
                  foreach ($divLabels as $dn => $dl):
                ?>
                  <span class="ms-jump-chip"><?= e($dl) ?></span>
                <?php endforeach; ?>
              </div>

              <div class="xl-div-grid">
                <div class="xl-div-card" id="msDiv1">
                  <div class="xl-div-hdr"><span>Division 01 &mdash; Student Identity</span><span>Cat 01&ndash;03</span></div>
                  <div class="xl-div-body cols-3">
                    <div class="xl-cat"><label><span class="cat-tag">C01</span> Perm. Reg No</label><input id="ms_perm" name="permanent_reg_no" placeholder="RIIT/REG/..."></div>
                    <div class="xl-cat"><label><span class="cat-tag">C02</span> Roll No *</label><input id="ms_roll" name="roll_no" required placeholder="21124410010"></div>
                    <div class="xl-cat"><label><span class="cat-tag">C03</span> Full Name *</label><input id="ms_name" name="student_name" required></div>
                  </div>
                </div>
                <div class="xl-div-card" id="msDiv2">
                  <div class="xl-div-hdr"><span>Division 02 &mdash; Family &amp; ABC ID</span><span>Cat 04&ndash;05</span></div>
                  <div class="xl-div-body">
                    <div class="xl-cat"><label><span class="cat-tag">C04</span> Father / Guardian</label><input id="ms_parent" name="parent_name"></div>
                    <div class="xl-cat"><label><span class="cat-tag">C05</span> ABC / APAAR (12-digit)</label><input id="ms_abc" name="abc_id" maxlength="12" placeholder="123456789012"></div>
                  </div>
                </div>
                <div class="xl-div-card" id="msDiv3">
                  <div class="xl-div-hdr"><span>Division 03 &mdash; University &amp; College</span><span>Cat 06&ndash;07</span></div>
                  <div class="xl-div-body">
                    <div class="xl-cat"><label><span class="cat-tag">C06</span> University</label><input id="ms_uni" name="university_name" value="KAZI NAZRUL UNIVERSITY"></div>
                    <div class="xl-cat"><label><span class="cat-tag">C07</span> College Code &amp; Name</label><input id="ms_col" name="college_text" value="211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY"></div>
                  </div>
                </div>
                <div class="xl-div-card" id="msDiv4">
                  <div class="xl-div-hdr"><span>Division 04 &mdash; Program &amp; Semester</span><span>Cat 08&ndash;09</span></div>
                  <div class="xl-div-body">
                    <div class="xl-cat"><label><span class="cat-tag">C08</span> Course / Program</label><select id="ms_course" name="course_id"><?php foreach ($courses as $c): ?><option value="<?= e((string) $c['id']) ?>"><?= e($c['code']) ?></option><?php endforeach; ?></select></div>
                    <div class="xl-cat"><label><span class="cat-tag">C09</span> Semester (Auto Subjects)</label><select id="ms_sem" name="semester"><?php for ($s = 1; $s <= 8; $s++): ?><option value="<?= e((string) $s) ?>">Sem <?= e((string) $s) ?><?= $s === 8 ? ' (CGPA Auto)' : ' (SGPA)' ?></option><?php endfor; ?></select></div>
                  </div>
                </div>
                <div class="xl-div-card" id="msDiv5">
                  <div class="xl-div-hdr"><span>Division 05 &mdash; Session &amp; Serial</span><span>Cat 10&ndash;12</span></div>
                  <div class="xl-div-body cols-3">
                    <div class="xl-cat"><label><span class="cat-tag">C10</span> Serial No</label><input id="ms_no" name="marksheet_no" placeholder="Auto / UG/..."></div>
                    <div class="xl-cat"><label><span class="cat-tag">C11</span> Session</label><input id="ms_sess" name="exam_session" value="2024-2025"></div>
                    <div class="xl-cat"><label><span class="cat-tag">C12</span> Exam Year</label><input id="ms_yr" name="remarks" value="<?= e(date('Y')) ?>"></div>
                  </div>
                </div>
                <div class="xl-div-card" id="msDiv6">
                  <div class="xl-div-hdr"><span>Division 06 &mdash; Attendance &amp; Eligibility</span><span>Cat 13</span></div>
                  <div class="xl-div-body">
                    <div class="xl-cat"><label><span class="cat-tag">C13a</span> Attendance %</label><input id="ms_att" name="meta_attendance_pct" type="number" min="0" max="100" step="0.1" value="85"></div>
                    <div class="xl-cat"><label><span class="cat-tag">C13b</span> Eligibility</label><select id="ms_elig" name="meta_eligibility_status"><option value="Eligible">Eligible</option><option value="Conditional">Conditional</option><option value="Detained">Detained</option></select></div>
                  </div>
                </div>
              </div>

              <div class="xl-div-grid" id="msDiv15" style="grid-template-columns:1fr 2fr;">
                <div class="xl-div-card">
                  <div class="xl-div-hdr"><span>Division 15 &mdash; Publication Control</span><span>Cat 23</span></div>
                  <div class="xl-div-body">
                    <div class="xl-cat">
                      <label><span class="cat-tag">C23a</span> Status</label>
                      <select id="ms_status" name="status">
                        <option value="Published">Published (Student &amp; Guardian)</option>
                        <option value="Draft">Draft (Hidden)</option>
                        <option value="On Hold">On Hold</option>
                      </select>
                    </div>
                    <div class="xl-cat">
                      <label><span class="cat-tag">C23b</span> Pub. Date</label>
                      <input id="ms_pub_date" name="meta_pub_date" type="date" value="<?= e(date('Y-m-d')) ?>">
                    </div>
                  </div>
                </div>
                <div class="xl-div-card">
                  <div class="xl-div-hdr"><span>Division 15 &mdash; Signatory, Moderation &amp; Audit Note</span><span>Cat 24</span></div>
                  <div class="xl-div-body" style="grid-template-columns:1fr 1fr 0.7fr 1.4fr;">
                    <div class="xl-cat"><label><span class="cat-tag">C24a</span> Internal Examiner</label><input id="ms_int_ex" name="meta_internal_examiner" value="<?= e((string) ($user['full_name'] ?? '')) ?>"></div>
                    <div class="xl-cat"><label><span class="cat-tag">C24b</span> External Examiner</label><input id="ms_ext_ex" name="meta_external_examiner" placeholder="Name / Univ."></div>
                    <div class="xl-cat"><label><span class="cat-tag">C24c</span> Moderation</label><input id="ms_mod" name="meta_moderation_marks" value="0"></div>
                    <div class="xl-cat"><label><span class="cat-tag">C24d</span> Audit / Remarks</label><input id="ms_audit" name="meta_audit_note" placeholder="Verified pie-to-pie"></div>
                  </div>
                </div>
              </div>
            </div> <!-- /TAB 2: 15 Divisions & 24 Categories -->
          </div> <!-- /ms-modal-body -->

          <div class="ms-modal-foot">
            <span style="font-size:0.71rem;color:#475569;"><strong>Tip:</strong> Press <strong>Enter</strong> to jump down, <strong>Tab / Arrow keys</strong> to move like Excel. Red rows block over-marks.</span>
            <div style="display:flex;gap:8px;">
              <button type="button" id="msCancelBtn" class="ms-btn-out">Cancel</button>
              <button type="submit" id="msSaveBtn" class="ms-btn-pri">&#128190; Save &amp; Publish Marksheet</button>
            </div>
          </div>
        </form>
      </div>
    </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<script>
(function () {
  // ===== Bottom Excel Data Table Live Filtering (visible to Teacher, Admin, Principal) =====
  var dtSearch = document.getElementById('dtSearch');
  var dtCourse = document.getElementById('dtCourse');
  var dtSem = document.getElementById('dtSem');
  var dtStatus = document.getElementById('dtStatus');
  function applyDtFilter() {
    var rows = document.querySelectorAll('.js-dt-row');
    if (!rows.length) return;
    var q = (dtSearch ? dtSearch.value : '').trim().toLowerCase();
    var c = dtCourse ? dtCourse.value : '';
    var s = dtSem ? dtSem.value : '';
    var st = dtStatus ? dtStatus.value : '';
    var vis = 0;
    rows.forEach(function (tr) {
      var ok = true;
      if (q && (tr.getAttribute('data-search') || '').indexOf(q) === -1) ok = false;
      if (c && tr.getAttribute('data-course') !== c) ok = false;
      if (s && tr.getAttribute('data-sem') !== s) ok = false;
      if (st && tr.getAttribute('data-status') !== st) ok = false;
      tr.style.display = ok ? '' : 'none';
      if (ok) vis++;
    });
    var vc = document.getElementById('dtVisCount');
    if (vc) vc.textContent = String(vis);
    var fm = document.getElementById('dtFormula');
    if (fm) fm.textContent = '=COUNTA(B2:B' + (vis + 1) + ')  →  ' + vis + ' matching marksheet record(s)';
  }
  [dtSearch, dtCourse, dtSem, dtStatus].forEach(function (el) {
    if (el) el.addEventListener(el.tagName === 'INPUT' ? 'input' : 'change', applyDtFilter);
  });

  // ===== Teacher Excel-Style 15-Division / 24-Category Marksheet Workbench =====
  var modal = document.getElementById('msModal');
  if (!modal) return;
  var rowsWrap = document.getElementById('msRows');
  var semSel = document.getElementById('ms_sem');
  var courseSel = document.getElementById('ms_course');
  var lockedIds = ['ms_perm', 'ms_roll', 'ms_name', 'ms_parent', 'ms_abc'];

  function setIdentityLocked(lock) {
    lockedIds.forEach(function (id) {
      var el = document.getElementById(id);
      if (el) el.readOnly = !!lock;
    });
    var ub = document.getElementById('msUnlockBtn');
    if (ub) ub.style.display = lock ? 'inline-flex' : 'none';
  }

  function showIdentityCard(d) {
    var box = document.getElementById('msIdPreview');
    var pImg = document.getElementById('msLivePhotoImg');
    var pFb = document.getElementById('msLivePhotoFallback');
    var qrBox = document.getElementById('msLiveQr');
    var metaEl = document.getElementById('msIdMeta');
    if (d.photo_url) {
      pImg.onerror = function () { pImg.style.display = 'none'; pFb.style.display = 'inline'; pFb.textContent = String(d.student_name || '?').trim().charAt(0).toUpperCase() || '?'; };
      pImg.src = d.photo_url + (d.photo_url.indexOf('?') !== -1 ? '&' : '?') + 't=' + Date.now();
      pImg.style.display = 'block';
      pFb.style.display = 'none';
    } else {
      pImg.style.display = 'none'; pFb.style.display = 'inline';
      pFb.textContent = String(d.student_name || '?').trim().charAt(0).toUpperCase() || '?';
    }
    if (d.qr_url) {
      qrBox.innerHTML = '<img src="' + d.qr_url + '" alt="Verification QR">';
    } else {
      qrBox.innerHTML = '<span style="font-size:0.55rem;color:#64748b;text-align:center;">QR<br>Auto</span>';
    }
    metaEl.innerHTML =
      '<strong>&#10004; ' + escHtml(d.student_name || '') + '</strong> ' +
      '<span class="ms-pill ms-ok">' + escHtml(d.reg_status || 'Verified') + '</span><br>' +
      'Roll: <b>' + escHtml(d.roll_no || '—') + '</b> &bull; Reg No: <b>' + escHtml(d.permanent_reg_no || '—') + '</b> &bull; ' +
      'Parent: <b>' + escHtml(d.parent_name || '—') + '</b> &bull; ' +
      'Course: <b>' + escHtml(d.course_code || '') + ' (Sem ' + escHtml(String(d.semester || 1)) + ')</b>' +
      (d.abc_id ? (' &bull; ABC ID: <b>' + escHtml(d.abc_id) + '</b>') : '') +
      '<div style="font-size:0.66rem;color:#166534;margin-top:2px;">Identity locked — Teacher only needs to enter Theory Paper / Practical Paper / Assignment Paper / Practical Exam / Viva Exam marks below.</div>';
    box.classList.add('is-visible');
  }

  function escHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }

  // Dynamic BCA & BBA 8-Semester Subject Matrix (MJC / MNC / MDC / AEC / SEC)
  function subjectsFor(courseCode, sem) {
    var c = String(courseCode || '').toUpperCase();
    var s = Math.max(1, Math.min(8, Number(sem) || 1));
    if (c === 'BBA') {
      var bba = {
        1: [['MJC','MJC-1','BBAMJ101','Principles of Management',100,5],['MNC','MNC-1','BBAMN101','Financial Accounting I',100,5],['MDC','MDC-1','MDC101','Business Economics',50,3],['AEC','AEC-1','AECE101','Business Communication',50,4],['SEC','SEC-1','BBASE101','Excel for Business Lab',50,3]],
        2: [['MJC','MJC-2','BBAMJ201','Organizational Behaviour',100,5],['MNC','MNC-2','BBAMN201','Cost & Management Accounting',100,5],['MDC','MDC-2','MDC201','Macroeconomics & Policy',50,3],['AEC','AEC-2','AECE201','Environmental Studies',50,4],['SEC','SEC-2','BBASE201','Business Maths Lab',50,3]],
        3: [['MJC','MJC-3','BBAMJ301','Marketing Management',100,5],['MNC','MNC-3','BBAMN301','Human Resource Management',100,5],['MDC','MDC-3','MDC301','Business Law & Ethics',50,3],['AEC','AEC-3','AECE301','Corporate Communication',50,4],['SEC','SEC-3','BBASE301','Tally Prime & GST Lab',50,3]],
        4: [['MJC','MJC-4','BBAMJ401','Financial Management',100,5],['MNC','MNC-4','BBAMN401','Operations Management',100,5],['MDC','MDC-4','MDC401','Business Statistics',50,3],['AEC','AEC-4','AECE401','Digital Marketing Basics',50,4],['SEC','SEC-4','BBASE401','E-Commerce Lab',50,3]],
        5: [['MJC','MJC-5','BBAMJ501','Consumer Behaviour & Sales',100,5],['MNC','MNC-5','BBAMN501','Income Tax Law & Practice',100,5],['MDC','MDC-5','MDC501','Strategic Management',50,3],['AEC','AEC-5','AECE501','HR Analytics',50,4],['SEC','SEC-5','BBASE501','Entrepreneurship Lab',50,3]],
        6: [['MJC','MJC-6','BBAMJ601','International Business Mgmt',100,5],['MNC','MNC-6','BBAMN601','Investment & Portfolio Mgmt',100,5],['MDC','MDC-6','MDC601','Supply Chain & Logistics',50,3],['AEC','AEC-6','AECE601','Business Research Methods',50,4],['SEC','SEC-6','BBASE601','Case Study Seminar',50,3]],
        7: [['MJC','MJC-7','BBAMJ701','Corporate Governance & CSR',100,5],['MNC','MNC-7','BBAMN701','Financial Derivatives',100,5],['MDC','MDC-7','MDC701','Retail & Brand Management',50,3],['AEC','AEC-7','AECE701','Business Intelligence',50,4],['SEC','SEC-7','BBASE701','Internship Project I',50,3]],
        8: [['MJC','MJC-8','BBAMJ801','Global Strategic Leadership',100,5],['MNC','MNC-8','BBAMN801','New Venture Creation',100,5],['MDC','MDC-8','MDC801','Banking & Insurance',50,3],['AEC','AEC-8','AECE801','Placement Readiness',50,4],['SEC','SEC-8','BBASE801','Final Project Dissertation',50,3]]
      };
      return bba[s] || bba[1];
    }
    var bca = {
      1: [['MJC','MJC-1','BCAMJ101','Introduction to Programming using C',100,5],['MNC','MNC-1','BCAMN101','Financial Accounting',100,5],['MDC','MDC-1','MDC102','E-Commerce',50,3],['AEC','AEC-1','AECE101','English Communication',50,4],['SEC','SEC-1','BCASE101','Office Automation Software Lab',50,3]],
      2: [['MJC','MJC-2','BCAMJ201','Data Structures & Algorithms',100,5],['MNC','MNC-2','BCAMN201','Computer Organization & Arch.',100,5],['MDC','MDC-2','MDC202','Statistical Methods',50,3],['AEC','AEC-2','AECE201','Environmental Studies',50,4],['SEC','SEC-2','BCASE201','Data Structures Lab',50,3]],
      3: [['MJC','MJC-3','BCAMJ301','OOP using Java',100,5],['MNC','MNC-3','BCAMN301','Database Management Systems',100,5],['MDC','MDC-3','MDC302','Operating Systems',50,3],['AEC','AEC-3','AECE301','Indian Knowledge System',50,4],['SEC','SEC-3','BCASE301','Web Technologies Lab',50,3]],
      4: [['MJC','MJC-4','BCAMJ401','Software Engineering & Agile',100,5],['MNC','MNC-4','BCAMN401','Computer Networks',100,5],['MDC','MDC-4','MDC402','Python Programming',50,3],['AEC','AEC-4','AECE401','Quantitative Aptitude',50,4],['SEC','SEC-4','BCASE401','PHP & MySQL Lab',50,3]],
      5: [['MJC','MJC-5','BCAMJ501','Artificial Intelligence Basics',100,5],['MNC','MNC-5','BCAMN501','Cloud Computing',100,5],['MDC','MDC-5','MDC502','Cyber Security Basics',50,3],['AEC','AEC-5','AECE501','Soft Skills & Interviews',50,4],['SEC','SEC-5','BCASE501','Data Analytics Lab',50,3]],
      6: [['MJC','MJC-6','BCAMJ601','Full-Stack Web Engineering',100,5],['MNC','MNC-6','BCAMN601','Machine Learning Foundations',100,5],['MDC','MDC-6','MDC602','Mobile App Development',50,3],['AEC','AEC-6','AECE601','Research Methodology',50,4],['SEC','SEC-6','BCASE601','DevOps & Git Lab',50,3]],
      7: [['MJC','MJC-7','BCAMJ701','Big Data & Distributed Systems',100,5],['MNC','MNC-7','BCAMN701','Enterprise Java Microservices',100,5],['MDC','MDC-7','MDC702','Internet of Things (IoT)',50,3],['AEC','AEC-7','AECE701','Cloud Compliance',50,4],['SEC','SEC-7','BCASE701','Major Project Phase I',50,3]],
      8: [['MJC','MJC-8','BCAMJ801','Advanced AI & Deep Learning',100,5],['MNC','MNC-8','BCAMN801','Capstone Architecture',100,5],['MDC','MDC-8','MDC802','IT Governance & Mgmt',50,3],['AEC','AEC-8','AECE801','Industry Internship Viva',50,4],['SEC','SEC-8','BCASE801','Major Project Dissertation',50,3]]
    };
    return bca[s] || bca[1];
  }

  function populateCourseSubjects() {
    if (!courseSel || !semSel) return;
    var opt = courseSel.options[courseSel.selectedIndex];
    var code = opt ? opt.textContent.trim() : 'BCA';
    rowsWrap.innerHTML = '';
    subjectsFor(code, semSel.value).forEach(function (p) {
      addRow(p[0], p[1], p[2], p[3], '', '', '', '', '', p[4], p[5]);
    });
    recalc();
  }

  function gradeOf(pct, ab) {
    if (ab) return ['Ab', 0];
    if (pct >= 90) return ['O', 10];
    if (pct >= 80) return ['A+', 9];
    if (pct >= 70) return ['A', 8];
    return ['F', 0];
  }

  var colLetters = ['A','B','C','D','E','F','G','H','I','J','K'];
  var colNames = ['Course Type','Detail','Code','Course Name','Theory Paper','Practical Paper','Assignment Paper','Practical Exam','Viva Exam','Full Marks','Credit'];

  function updateRowNumbers() {
    rowsWrap.querySelectorAll('tr').forEach(function (tr, idx) {
      var rn = tr.querySelector('.xl-rn');
      if (rn) rn.textContent = String(idx + 2);
    });
  }

  function recalc() {
    var rows = rowsWrap.querySelectorAll('tr.js-xl-row');
    var sFull = 0, sObt = 0, sCr = 0, sW = 0, fails = 0;
    var cTH = 0, cPR = 0, cASN = 0, cPEX = 0, cVIVA = 0;
    var errors = [];
    rows.forEach(function (r, idx) {
      var controls = r.querySelectorAll('select, input');
      // 0:type, 1:det, 2:code, 3:name, 4:theory, 5:practical, 6:assign, 7:prac_exam, 8:viva, 9:full, 10:cr
      var pName = (controls[3].value || ('Row ' + (idx + 2))).trim();
      var vals = [4,5,6,7,8].map(function (i) { return controls[i].value.trim(); });
      var nums = vals.map(function (v) { return v === '' ? 0 : (parseInt(v, 10) || 0); });
      var hasNeg = nums.some(function (n) { return n < 0; });
      var full = Math.max(1, parseInt(controls[9].value, 10) || 100);
      var cr = Math.max(1, parseFloat(controls[10].value) || 4);
      var ab = vals.every(function (v) { return v === ''; });
      var tot = nums.reduce(function (a, b) { return a + b; }, 0);
      var over = tot > full;

      r.classList.toggle('xl-row-err', hasNeg || over);
      if (hasNeg) errors.push('Row ' + (idx + 2) + ' (' + pName + '): Negative marks not allowed.');
      if (over) errors.push('Row ' + (idx + 2) + ' (' + pName + '): Total ' + tot + ' exceeds Full Marks ' + full + '.');

      cTH += nums[0]; cPR += nums[1]; cASN += nums[2]; cPEX += nums[3]; cVIVA += nums[4];

      var pct = (tot / full) * 100;
      var gg = gradeOf(pct, ab);
      if (ab || pct < 70) fails++;
      sFull += full; sObt += tot; sCr += cr; sW += (cr * gg[1]);

      var totCell = r.querySelector('.js-row-tot');
      var grCell = r.querySelector('.js-row-gr');
      if (totCell) {
        totCell.classList.remove('ms-pass-blink', 'ms-pass-solid');
        if (over) {
          totCell.innerHTML = '<span style="color:#b91c1c;">&#9888; ' + tot + '</span>';
        } else {
          totCell.textContent = tot + ' (' + pct.toFixed(0) + '%)';
          if (pct > 70) totCell.classList.add('ms-pass-blink');
          else if (pct >= 70) totCell.classList.add('ms-pass-solid');
        }
      }
      if (grCell) grCell.textContent = (ab ? 'AB' : (pct < 70 ? 'F' : 'P')) + ' / ' + gg[0] + '(' + gg[1] + ')';
    });

    var oPct = sFull > 0 ? (sObt / sFull) * 100 : 0;
    var sgpa = sCr > 0 ? (sW / sCr) : 0;

    document.getElementById('ftTH').textContent = String(cTH);
    document.getElementById('ftPR').textContent = String(cPR);
    document.getElementById('ftASN').textContent = String(cASN);
    document.getElementById('ftPEX').textContent = String(cPEX);
    document.getElementById('ftVIVA').textContent = String(cVIVA);
    document.getElementById('ftFull').textContent = String(sFull);
    document.getElementById('ftCr').textContent = String(sCr);
    var ftTotEl = document.getElementById('ftTot');
    ftTotEl.textContent = String(sObt);
    ftTotEl.classList.toggle('ms-pass-blink', oPct > 70);
    document.getElementById('ftPct').textContent = oPct.toFixed(1) + '%';

    document.getElementById('lvTh').textContent = String(cTH);
    document.getElementById('lvPr').textContent = String(cPR);
    document.getElementById('lvAs').textContent = String(cASN);
    document.getElementById('lvPex').textContent = String(cPEX);
    document.getElementById('lvVv').textContent = String(cVIVA);
    document.getElementById('lvTot').textContent = sObt + ' / ' + sFull;
    document.getElementById('lvPct').textContent = oPct.toFixed(2) + '%';
    var lvCard = document.getElementById('lvTotCard');
    if (lvCard) {
      lvCard.classList.remove('ms-pass-blink', 'ms-pass-solid');
      if (oPct > 70) lvCard.classList.add('ms-pass-blink');
      else if (oPct >= 70) lvCard.classList.add('ms-pass-solid');
    }
    document.getElementById('lvSgpa').textContent = sgpa.toFixed(2);
    var lvSgpaCard = document.getElementById('lvSgpaCard');
    if (lvSgpaCard) lvSgpaCard.classList.toggle('ms-gpa-blink', sgpa >= 10);

    var is8 = semSel && Number(semSel.value) === 8;
    document.getElementById('lvGpaLbl').textContent = is8 ? 'SGPA (Sem 8)' : 'SGPA (Sem 1–7)';
    document.getElementById('lvCgpa').textContent = is8 ? 'CGPA Auto-Calc!' : 'Sem 8 Only';
    document.getElementById('lvCgpa').style.color = is8 ? '#15803d' : '#64748b';
    var resEl = document.getElementById('lvRes');
    resEl.textContent = fails === 0 ? 'PASS' : (fails <= 2 ? 'BACKLOG' : 'FAIL');
    resEl.style.color = fails === 0 ? '#15803d' : '#b91c1c';

    var errBanner = document.getElementById('msErrBanner');
    var saveBtn = document.getElementById('msSaveBtn');
    if (errors.length) {
      errBanner.innerHTML = '&#9888; Please fix before saving: ' + errors.map(escHtml).join(' | ');
      errBanner.classList.add('is-visible');
      if (saveBtn) saveBtn.disabled = true;
    } else {
      errBanner.classList.remove('is-visible');
      errBanner.textContent = '';
      if (saveBtn) saveBtn.disabled = false;
    }
  }

  function highlightActive(el) {
    rowsWrap.querySelectorAll('tr').forEach(function (tr) { tr.classList.remove('is-active-row'); });
    document.querySelectorAll('#msExcelTbl thead tr.xl-colhdr th').forEach(function (th) { th.classList.remove('is-active-col'); });
    var tr = el.closest('tr');
    if (!tr) return;
    tr.classList.add('is-active-row');
    var controls = Array.prototype.slice.call(tr.querySelectorAll('select, input'));
    var cIdx = controls.indexOf(el);
    var rIdx = Array.prototype.slice.call(rowsWrap.querySelectorAll('tr')).indexOf(tr) + 2;
    var letter = colLetters[cIdx] || 'A';
    document.getElementById('xlActiveRef').textContent = letter + rIdx;
    document.getElementById('xlFormulaText').textContent =
      (colNames[cIdx] || 'Cell') + '  |  Value: ' + (el.value || '(blank)') + '  |  Row Total: =SUM(E' + rIdx + ':I' + rIdx + ')  [Min 70% Pass • Blinks >70%]';
    var th = document.querySelector('#msExcelTbl thead tr.xl-colhdr th[data-col="' + letter + '"]');
    if (th) th.classList.add('is-active-col');
  }

  function handleGridNav(e) {
    var key = e.key;
    if (key !== 'Enter' && key !== 'ArrowDown' && key !== 'ArrowUp' && key !== 'ArrowLeft' && key !== 'ArrowRight') return;
    var el = e.target;
    var tr = el.closest('tr');
    if (!tr) return;
    var allRows = Array.prototype.slice.call(rowsWrap.querySelectorAll('tr.js-xl-row'));
    var rIdx = allRows.indexOf(tr);
    var rowControls = Array.prototype.slice.call(tr.querySelectorAll('select, input'));
    var cIdx = rowControls.indexOf(el);
    if (cIdx < 0) return;

    if (key === 'Enter' || key === 'ArrowDown') {
      if (el.tagName === 'SELECT' && key === 'ArrowDown') return;
      e.preventDefault();
      var nextRow = allRows[rIdx + 1];
      if (nextRow) { var t = nextRow.querySelectorAll('select, input')[cIdx]; if (t) { t.focus(); if (t.select) t.select(); } }
    } else if (key === 'ArrowUp') {
      if (el.tagName === 'SELECT') return;
      e.preventDefault();
      var prevRow = allRows[rIdx - 1];
      if (prevRow) { var p = prevRow.querySelectorAll('select, input')[cIdx]; if (p) { p.focus(); if (p.select) p.select(); } }
    } else if (key === 'ArrowRight' && el.type !== 'text') {
      var nr = rowControls[cIdx + 1]; if (nr) { e.preventDefault(); nr.focus(); if (nr.select) nr.select(); }
    } else if (key === 'ArrowLeft' && el.type !== 'text') {
      var nl = rowControls[cIdx - 1]; if (nl) { e.preventDefault(); nl.focus(); if (nl.select) nl.select(); }
    }
  }

  function valOrEmpty(v) { return (v === null || v === undefined) ? '' : v; }

  function addRow(t, det, code, name, th, pr, asn, pEx, viva, full, cr) {
    var tr = document.createElement('tr');
    tr.className = 'js-xl-row';
    tr.innerHTML =
      '<td class="xl-rn"></td>' +
      '<td class="xl-cell-in"><select name="sub_type[]"><option'+(t==='MJC'?' selected':'')+'>MJC</option><option'+(t==='MNC'?' selected':'')+'>MNC</option><option'+(t==='MDC'?' selected':'')+'>MDC</option><option'+(t==='AEC'?' selected':'')+'>AEC</option><option'+(t==='SEC'?' selected':'')+'>SEC</option></select></td>' +
      '<td class="xl-cell-in"><input class="left" name="sub_detail[]" value="'+escHtml(det||'')+'" placeholder="MJC-1"></td>' +
      '<td class="xl-cell-in"><input class="left" name="sub_code[]" value="'+escHtml(code||'')+'" placeholder="Code"></td>' +
      '<td class="xl-cell-in"><input class="left" name="sub_name[]" value="'+escHtml(name||'')+'" placeholder="Course Name" required></td>' +
      '<td class="xl-cell-in"><input name="sub_theory[]" type="number" min="0" value="'+escHtml(valOrEmpty(th))+'" placeholder="-"></td>' +
      '<td class="xl-cell-in"><input name="sub_practical[]" type="number" min="0" value="'+escHtml(valOrEmpty(pr))+'" placeholder="-"></td>' +
      '<td class="xl-cell-in" style="background:#f4f8f7;"><input name="sub_assign[]" type="number" min="0" value="'+escHtml(valOrEmpty(asn))+'" placeholder="-"></td>' +
      '<td class="xl-cell-in" style="background:#f8fbff;"><input name="sub_prac_exam[]" type="number" min="0" value="'+escHtml(valOrEmpty(pEx))+'" placeholder="-"></td>' +
      '<td class="xl-cell-in" style="background:#f7fef9;"><input name="sub_viva[]" type="number" min="0" value="'+escHtml(valOrEmpty(viva))+'" placeholder="-"></td>' +
      '<td class="xl-cell-in"><input name="sub_full[]" type="number" min="1" value="'+escHtml(full||100)+'"></td>' +
      '<td class="xl-cell-in"><input name="sub_credit[]" type="number" min="1" step="0.5" value="'+escHtml(cr||4)+'"></td>' +
      '<td class="js-row-tot" style="text-align:center;font-weight:800;background:#f8fafc;white-space:nowrap;">0</td>' +
      '<td class="js-row-gr" style="text-align:center;font-size:0.65rem;font-weight:700;color:#163d3b;background:#f8fafc;white-space:nowrap;">AB</td>' +
      '<td style="text-align:center;padding:2px;"><button type="button" title="Delete Row" style="border:0;background:#fee2e2;color:#b91c1c;border-radius:3px;width:22px;height:22px;cursor:pointer;font-weight:800;">&times;</button></td>';
    tr.querySelectorAll('input, select').forEach(function (inp) {
      inp.addEventListener('input', function () { recalc(); highlightActive(inp); });
      inp.addEventListener('focus', function () { highlightActive(inp); });
      inp.addEventListener('keydown', handleGridNav);
    });
    tr.querySelector('button').addEventListener('click', function () { tr.remove(); updateRowNumbers(); recalc(); });
    rowsWrap.appendChild(tr);
    updateRowNumbers();
    recalc();
  }

  document.getElementById('msNewBtn').addEventListener('click', function () {
    document.getElementById('msModalTitle').innerHTML = '&#128218; New Excel Marksheet Entry &mdash; 15 Divisions &amp; 24 Categories';
    document.getElementById('ms_id').value = '0';
    document.getElementById('ms_reg_id').value = '0';
    document.getElementById('msIdPreview').classList.remove('is-visible');
    document.getElementById('msLookupIn').value = '';
    document.getElementById('msLookupStatus').textContent = '';
    ['ms_name','ms_roll','ms_perm','ms_no','ms_parent','ms_abc','ms_ext_ex','ms_audit'].forEach(function (i) { document.getElementById(i).value = ''; });
    document.getElementById('ms_mod').value = '0';
    document.getElementById('ms_att').value = '85';
    document.getElementById('ms_elig').value = 'Eligible';
    document.getElementById('ms_uni').value = 'KAZI NAZRUL UNIVERSITY';
    document.getElementById('ms_col').value = '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY';
    setIdentityLocked(false);
    rowsWrap.innerHTML = '';
    populateCourseSubjects();
    modal.classList.add('is-open');
    document.getElementById('msLookupIn').focus();
  });

  document.querySelectorAll('.js-ms-edit').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var m = JSON.parse(btn.getAttribute('data-ms') || '{}');
      var meta = m.meta || {};
      document.getElementById('msModalTitle').innerHTML = '&#9998; Edit Excel Marksheet &mdash; ' + escHtml(m.marksheet_no || '');
      document.getElementById('ms_id').value = String(m.id || 0);
      document.getElementById('ms_reg_id').value = String(m.registration_id || 0);
      document.getElementById('ms_name').value = m.student_name || '';
      document.getElementById('ms_roll').value = m.roll_no || '';
      document.getElementById('ms_perm').value = m.permanent_reg_no || '';
      document.getElementById('ms_no').value = m.marksheet_no || '';
      document.getElementById('ms_parent').value = m.parent_name || '';
      document.getElementById('ms_abc').value = m.abc_id || '';
      document.getElementById('ms_sess').value = m.exam_session || '2024-2025';
      document.getElementById('ms_yr').value = m.remarks || '';
      document.getElementById('ms_uni').value = m.university_name || 'KAZI NAZRUL UNIVERSITY';
      document.getElementById('ms_col').value = m.college_text || '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY';
      document.getElementById('ms_status').value = m.status || 'Draft';
      document.getElementById('ms_att').value = (meta.attendance_pct !== undefined) ? String(meta.attendance_pct) : '85';
      document.getElementById('ms_elig').value = meta.eligibility_status || 'Eligible';
      if (meta.pub_date) document.getElementById('ms_pub_date').value = meta.pub_date;
      if (meta.internal_examiner) document.getElementById('ms_int_ex').value = meta.internal_examiner;
      document.getElementById('ms_ext_ex').value = meta.external_examiner || '';
      document.getElementById('ms_mod').value = meta.moderation_marks || '0';
      document.getElementById('ms_audit').value = meta.audit_note || '';
      if (m.course_id) courseSel.value = String(m.course_id);
      if (m.semester) semSel.value = String(m.semester);
      showIdentityCard({
        student_name: m.student_name, roll_no: m.roll_no, permanent_reg_no: m.permanent_reg_no,
        parent_name: m.parent_name, abc_id: m.abc_id, course_code: (courseSel.options[courseSel.selectedIndex] || {}).textContent || '',
        semester: m.semester, reg_status: 'Loaded', photo_url: m.photo_url || '', qr_url: m.qr_url || ''
      });
      setIdentityLocked(true);
      rowsWrap.innerHTML = '';
      (m.subjects || []).forEach(function (s) {
        var th = (s.theory !== undefined && s.theory !== null) ? s.theory
          : ((s.theory_ca != null || s.theory_ese != null) ? ((parseInt(s.theory_ca,10)||0) + (parseInt(s.theory_ese,10)||0)) : '');
        var pr = (s.practical !== undefined && s.practical !== null) ? s.practical
          : ((s.prac_ca != null || s.prac_ese != null) ? ((parseInt(s.prac_ca,10)||0) + (parseInt(s.prac_ese,10)||0)) : '');
        var pEx = (s.prac_exam !== undefined && s.prac_exam !== null) ? s.prac_exam : (s.project != null ? s.project : '');
        addRow(s.course_type || 'MJC', s.course_detail || '', s.code || '', s.name || '',
               th, pr, s.assignment, pEx, s.viva, s.full_marks || 100, s.credit || 4);
      });
      modal.classList.add('is-open');
    });
  });

  function doLookup() {
    var q = (document.getElementById('msLookupIn').value || '').trim();
    var st = document.getElementById('msLookupStatus');
    if (!q) { st.textContent = 'Enter Reg No first.'; st.style.color = '#b91c1c'; return; }
    st.textContent = 'Fetching...'; st.style.color = '#475569';
    fetch('marksheet.php?action=lookup&reg=' + encodeURIComponent(q), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) { st.textContent = (d && d.error) || 'Not found'; st.style.color = '#b91c1c'; return; }
        document.getElementById('ms_reg_id').value = String(d.registration_id || 0);
        document.getElementById('ms_name').value = d.student_name || '';
        document.getElementById('ms_parent').value = d.parent_name || '';
        document.getElementById('ms_roll').value = d.roll_no || '';
        document.getElementById('ms_perm').value = d.permanent_reg_no || '';
        document.getElementById('ms_abc').value = d.abc_id || '';
        if (d.course_id) courseSel.value = String(d.course_id);
        if (d.semester) semSel.value = String(d.semester);
        showIdentityCard(d);
        setIdentityLocked(true);
        st.textContent = '✓ Auto-fetched Photo, QR & Details for ' + d.student_name;
        st.style.color = '#15803d';
        populateCourseSubjects();
      })
      .catch(function () {
        st.textContent = 'Lookup failed. Check connection.'; st.style.color = '#b91c1c';
      });
  }

  document.getElementById('msLookupBtn').addEventListener('click', doLookup);
  document.getElementById('msLookupIn').addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { e.preventDefault(); doLookup(); }
  });
  document.getElementById('msUnlockBtn').addEventListener('click', function () {
    setIdentityLocked(false);
    document.getElementById('msLookupStatus').textContent = 'Identity unlocked for manual override.';
  });

  if (semSel) semSel.addEventListener('change', function () {
    if (document.getElementById('ms_id').value === '0') populateCourseSubjects();
    else recalc();
  });
  if (courseSel) courseSel.addEventListener('change', function () {
    if (document.getElementById('ms_id').value === '0') populateCourseSubjects();
  });
  document.getElementById('msAddRow').addEventListener('click', function () { addRow('MJC', '', '', '', '', '', '', '', '', 100, 4); });
  document.getElementById('msCloseBtn').addEventListener('click', function () { modal.classList.remove('is-open'); });
  document.getElementById('msCancelBtn').addEventListener('click', function () { modal.classList.remove('is-open'); });
  modal.addEventListener('click', function (e) { if (e.target === modal) modal.classList.remove('is-open'); });

  // Modal tab switching (default Marks Entry Sheet fits on one screen!)
  function switchMsTab(name) {
    document.querySelectorAll('.ms-modal-tab').forEach(function (b) {
      b.classList.toggle('is-active', b.getAttribute('data-mstab') === name);
    });
    document.querySelectorAll('.ms-tab-pane').forEach(function (p) {
      p.classList.toggle('is-active', p.getAttribute('data-mspane') === name);
    });
  }
  document.querySelectorAll('.ms-modal-tab').forEach(function (b) {
    b.addEventListener('click', function () { switchMsTab(b.getAttribute('data-mstab')); });
  });
  var msFormEl = document.getElementById('msForm');
  if (msFormEl) {
    msFormEl.addEventListener('submit', function (e) {
      if (!document.getElementById('ms_name').value.trim() || !document.getElementById('ms_roll').value.trim()) {
        e.preventDefault();
        switchMsTab('meta');
        document.getElementById('ms_roll').focus();
        document.getElementById('msLookupStatus').textContent = 'Enter Reg No & Fetch student first (or fill Name & Roll No).';
        document.getElementById('msLookupStatus').style.color = '#b91c1c';
      }
    });
  }

  // Excel Undo / Redo (Ctrl+Z / Ctrl+Y) inside Marksheet Marks Grid
  var mUndo = document.getElementById('msUndoBtn'), mRedo = document.getElementById('msRedoBtn');
  var mU = [], mR = [], mApplying = false;
  function mSnap() {
    var arr = [];
    rowsWrap.querySelectorAll('tr.js-xl-row').forEach(function (tr) {
      var c = tr.querySelectorAll('select, input');
      arr.push([c[0].value,c[1].value,c[2].value,c[3].value,c[4].value,c[5].value,c[6].value,c[7].value,c[8].value,c[9].value,c[10].value]);
    });
    return JSON.stringify(arr);
  }
  function mApply(str) {
    mApplying = true;
    var arr = JSON.parse(str || '[]');
    rowsWrap.innerHTML = '';
    arr.forEach(function (p) { addRow(p[0],p[1],p[2],p[3],p[4],p[5],p[6],p[7],p[8],p[9],p[10]); });
    recalc(); mApplying = false; mSync();
  }
  function mSync() { if (mUndo) mUndo.disabled = mU.length <= 1; if (mRedo) mRedo.disabled = mR.length === 0; }
  function mPush() { if (mApplying) return; var c = mSnap(); if (mU.length && mU[mU.length-1]===c) return; mU.push(c); if (mU.length>40) mU.shift(); mR=[]; mSync(); }
  function mDoUndo() { if (mU.length <= 1) return; mR.push(mU.pop()); mApply(mU[mU.length - 1]); }
  function mDoRedo() { if (!mR.length) return; var n = mR.pop(); mU.push(n); mApply(n); }
  rowsWrap.addEventListener('change', mPush);
  rowsWrap.addEventListener('focusout', mPush);
  document.getElementById('msAddRow').addEventListener('click', function () { setTimeout(mPush, 0); });
  document.getElementById('msNewBtn').addEventListener('click', function () { mU=[]; mR=[]; setTimeout(mPush, 20); });
  document.querySelectorAll('.js-ms-edit').forEach(function (b) { b.addEventListener('click', function () { mU=[]; mR=[]; setTimeout(mPush, 20); }); });
  if (mUndo) mUndo.addEventListener('click', mDoUndo);
  if (mRedo) mRedo.addEventListener('click', mDoRedo);
  modal.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z' && !e.shiftKey) { e.preventDefault(); mDoUndo(); }
    else if ((e.ctrlKey || e.metaKey) && (e.key.toLowerCase() === 'y' || (e.shiftKey && e.key.toLowerCase() === 'z'))) { e.preventDefault(); mDoRedo(); }
  });
})();
</script>
<?php
riit_render_footer();
