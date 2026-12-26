<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$isAdmin = riit_is_admin($user);         // MAIN / MASTER CONTROL
$isPrincipal = riit_is_principal($user); // Read-only oversight
$isTeacher = riit_is_teacher($user);     // Controlled issuance (Yes -> Publish, No -> Admin Approval)
$isStudent = riit_is_student($user);     // Strict View & Download ONLY (by Reg No)
$isGuardian = riit_is_guardian($user);   // Strict Ward View & Download ONLY

$canIssue = ($isAdmin || $isTeacher);
$canMaster = $isAdmin; // Only Admin can Approve/Reject/Delete/Override Pending Approvals
$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);
$actorName = (string) ($user['full_name'] ?? $user['username'] ?? 'User');
$maxSem = riit_max_semester($pdo);

function riit_ac_roman(int $num): string
{
    $map = [
        16 => 'XVI', 15 => 'XV', 14 => 'XIV', 13 => 'XIII', 12 => 'XII', 11 => 'XI',
        10 => 'X', 9 => 'IX', 8 => 'VIII', 7 => 'VII', 6 => 'VI', 5 => 'V',
        4 => 'IV', 3 => 'III', 2 => 'II', 1 => 'I',
    ];
    return $map[$num] ?? (string) $num;
}

function riit_ac_course_full(string $courseCode): string
{
    return strtoupper(trim($courseCode)) === 'BBA'
        ? 'Bachelor of Business Administration (Honours)'
        : 'Bachelor of Computer Applications (Honours)';
}

function riit_ac_default_subjects(string $courseCode, int $sem): array
{
    $c = strtoupper(trim($courseCode));
    $s = max(1, min(16, $sem));
    $base = $s * 100;
    $mjStart = max(1, ($s - 1) * 2 + 1);
    if ($c === 'BBA') {
        return [
            ['type' => 'MJC-' . $mjStart,       'code' => 'BBAMJ' . ($base + 1), 'name' => 'Management Principles & Organisational Behaviour'],
            ['type' => 'MJC-' . ($mjStart + 1), 'code' => 'BBAMJ' . ($base + 2), 'name' => 'Financial & Cost Accounting'],
            ['type' => 'MJC-' . ($mjStart + 2), 'code' => 'BBAMJ' . ($base + 3), 'name' => 'Marketing & Strategic Management'],
            ['type' => 'MNC-' . $s,             'code' => 'BBAMN' . ($base + 1), 'name' => 'Business Economics & Quantitative Statistics'],
        ];
    }
    if ($s === 5) {
        return [
            ['type' => 'MJC-7', 'code' => 'BCAMJ501', 'name' => 'Microprocessor and Computer Architecture'],
            ['type' => 'MJC-8', 'code' => 'BCAMJ502', 'name' => 'Computer Networks'],
            ['type' => 'MJC-9', 'code' => 'BCAMJ503', 'name' => 'Core Java'],
            ['type' => 'MNC-5', 'code' => 'BCAMN501', 'name' => 'Introduction to Geometry and Probability-Statistics'],
        ];
    }
    return [
        ['type' => 'MJC-' . $mjStart,       'code' => 'BCAMJ' . ($base + 1), 'name' => "Core Computer Science Theory (Sem {$s})"],
        ['type' => 'MJC-' . ($mjStart + 1), 'code' => 'BCAMJ' . ($base + 2), 'name' => "Programming & Data Structures (Sem {$s})"],
        ['type' => 'MJC-' . ($mjStart + 2), 'code' => 'BCAMJ' . ($base + 3), 'name' => "Database & Operating Systems (Sem {$s})"],
        ['type' => 'MNC-' . $s,             'code' => 'BCAMN' . ($base + 1), 'name' => "Applied Mathematics & Statistics (Sem {$s})"],
    ];
}

// Staff AJAX Lookup by Reg No or Roll No (Photo + Fallback + Signature + ABC ID + Subjects)
if (isset($_GET['action']) && $_GET['action'] === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$canIssue && !$isPrincipal) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        exit;
    }
    $q = trim((string) ($_GET['reg'] ?? ''));
    if ($q === '') {
        echo json_encode(['ok' => false, 'error' => 'Enter a Registration No or Roll No.']);
        exit;
    }
    $regQ = $pdo->prepare('SELECT * FROM student_registrations WHERE LOWER(permanent_reg_no)=LOWER(?) OR LOWER(roll_no)=LOWER(?) ORDER BY id DESC LIMIT 1');
    $regQ->execute([$q, $q]);
    $reg = $regQ->fetch() ?: null;

    $stuQ = $pdo->prepare(
        'SELECT s.*, c.code AS course_code FROM students s LEFT JOIN courses c ON c.id = s.course_id
         WHERE LOWER(s.roll_no)=LOWER(?) OR LOWER(s.roll_no)=LOWER(?) LIMIT 1'
    );
    $stuQ->execute([$q, (string) ($reg['roll_no'] ?? $q)]);
    $stu = $stuQ->fetch() ?: null;

    if (!$reg && !$stu) {
        echo json_encode(['ok' => false, 'error' => 'No student found matching "' . $q . '".']);
        exit;
    }

    $photoUrl = '';
    $photoFallback = '';
    $sigUrl = '';
    $parentName = '';
    $gender = 'MALE';
    $abcId = '';
    $session = (date('Y') - 1) . '-' . date('Y');

    if ($reg) {
        $det = json_decode((string) ($reg['details_json'] ?? '{}'), true);
        if (!is_array($det)) $det = [];
        if (!empty($det['father_name'])) $parentName = (string) $det['father_name'];
        elseif (!empty($reg['guardian_name'])) $parentName = (string) $reg['guardian_name'];
        if (!empty($det['gender'])) $gender = strtoupper((string) $det['gender']);
        elseif (!empty($reg['gender'])) $gender = strtoupper((string) $reg['gender']);
        if (!empty($det['abc_id'])) $abcId = (string) $det['abc_id'];
        if (!empty($det['academic_session'])) $session = (string) $det['academic_session'];
        elseif (!empty($reg['admission_year'])) {
            $ay = (int) $reg['admission_year'];
            if ($ay > 2000) $session = $ay . '-' . ($ay + 1);
        }
        $docs = json_decode((string) ($reg['documents_json'] ?? '{}'), true);
        if (is_array($docs)) {
            if (!empty($docs['profile_photo']['path'])) {
                $photoUrl = 'view_upload.php?type=doc&field=profile_photo&reg_id=' . (int) $reg['id'];
            }
            if (!empty($docs['signature']['path'])) {
                $sigUrl = 'view_upload.php?type=doc&field=signature&reg_id=' . (int) $reg['id'];
            } elseif (!empty($docs['student_signature']['path'])) {
                $sigUrl = 'view_upload.php?type=doc&field=student_signature&reg_id=' . (int) $reg['id'];
            }
        }
    }
    if ($stu) {
        if (!empty($stu['gender']) && $gender === 'MALE') $gender = strtoupper((string) $stu['gender']);
        if (!empty($stu['profile_photo'])) {
            $photoFallback = 'view_upload.php?type=student_photo&sid=' . (int) $stu['id'];
            if ($photoUrl === '') {
                $photoUrl = $photoFallback;
                $photoFallback = '';
            }
        }
    }

    $rollNo = $stu ? (string) $stu['roll_no'] : (string) $reg['roll_no'];
    $permReg = $reg ? (string) ($reg['permanent_reg_no'] ?? '') : '';
    $stuName = $stu ? (string) $stu['full_name'] : (string) $reg['full_name'];
    $courseCode = strtoupper((string) ($stu['course_code'] ?? ($reg['course_code'] ?? 'BCA')));
    $semester = (int) ($stu['semester'] ?? ($reg['semester'] ?? 1));

    if ($abcId === '') {
        try {
            $eq = $pdo->prepare("SELECT abc_id FROM exam_enrollments WHERE (LOWER(roll_no)=LOWER(?) OR (? != '' AND LOWER(permanent_reg_no)=LOWER(?))) AND abc_id != '' ORDER BY id DESC LIMIT 1");
            $eq->execute([$rollNo, $permReg, $permReg]);
            $abcId = (string) ($eq->fetchColumn() ?: '');
        } catch (Throwable $e) {
            $abcId = '';
        }
    }
    if ($abcId === '') {
        try {
            $aq = $pdo->prepare("SELECT abc_id FROM academic_enrollments WHERE (LOWER(roll_no)=LOWER(?) OR (? != '' AND LOWER(permanent_reg_no)=LOWER(?))) AND abc_id != '' ORDER BY id DESC LIMIT 1");
            $aq->execute([$rollNo, $permReg, $permReg]);
            $abcId = (string) ($aq->fetchColumn() ?: '');
        } catch (Throwable $e) {
            $abcId = '';
        }
    }

    $blQ = $pdo->prepare("SELECT subjects_json FROM backlog_enrollments WHERE LOWER(roll_no)=LOWER(?) AND status IN ('Open','Pending Payment','Enrolled') ORDER BY id DESC LIMIT 1");
    $blQ->execute([$rollNo]);
    $blRow = $blQ->fetch();
    $blPapers = $blRow ? (json_decode((string) ($blRow['subjects_json'] ?? '[]'), true) ?: []) : [];

    echo json_encode([
        'ok' => true,
        'user_id' => $reg ? (int) ($reg['user_id'] ?? 0) : 0,
        'student_name' => strtoupper($stuName),
        'parent_name' => strtoupper($parentName),
        'gender' => $gender,
        'abc_id' => $abcId,
        'roll_no' => $rollNo,
        'permanent_reg_no' => $permReg,
        'course_code' => $courseCode,
        'semester' => $semester,
        'academic_session' => $session,
        'photo_url' => $photoUrl,
        'photo_fallback' => $photoFallback,
        'signature_url' => $sigUrl,
        'default_subjects' => riit_ac_default_subjects($courseCode, $semester),
        'backlog_papers' => $blPapers,
    ]);
    exit;
}

// CSV Export (Admin / Teacher / Principal)
if (isset($_GET['export']) && $_GET['export'] === 'csv' && ($canIssue || $isPrincipal)) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_Admit_Cards.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Admit No', 'Roll No', 'Reg No', 'ABC ID', 'Student Name', 'Sex', 'Course', 'Semester', 'Exam Type', 'Session', 'Status', 'Created By', 'Approved By', 'Issued Date']);
    foreach ($pdo->query('SELECT * FROM admit_cards ORDER BY id DESC')->fetchAll() as $r) {
        fputcsv($out, [
            $r['admit_no'], $r['roll_no'], $r['permanent_reg_no'], $r['abc_id'] ?? '',
            $r['student_name'], $r['gender'] ?? '', $r['course_code'], 'Sem ' . $r['semester'],
            $r['exam_type'], $r['academic_session'] ?: $r['exam_session'],
            $r['status'], $r['created_by'], $r['approved_by'] ?? '', $r['issued_date'],
        ]);
    }
    fclose($out);
    exit;
}

// POST Handlers (Admin Master + Teacher Yes/No Controlled Workflow)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canIssue) {
        riit_flash('error', 'Access denied: Students can only view and download issued Admit Cards.');
        riit_redirect('admit_card.php');
    }
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please try again.');
        riit_redirect('admit_card.php');
    }
    $act = (string) ($_POST['form_action'] ?? '');

    if ($act === 'create_admit') {
        $rollNo = trim((string) ($_POST['roll_no'] ?? ''));
        $stuName = strtoupper(trim((string) ($_POST['student_name'] ?? '')));
        $parentName = strtoupper(trim((string) ($_POST['parent_name'] ?? '')));
        $gender = strtoupper(trim((string) ($_POST['gender'] ?? 'MALE')));
        $abcId = trim((string) ($_POST['abc_id'] ?? ''));
        $permReg = trim((string) ($_POST['permanent_reg_no'] ?? ''));
        $course = strtoupper(trim((string) ($_POST['course_code'] ?? 'BCA')));
        $sem = max(1, min($maxSem, (int) ($_POST['semester'] ?? 1)));
        $examType = (string) ($_POST['exam_type'] ?? 'Regular');
        if (!in_array($examType, ['Regular', 'Backlog', 'Supplementary'], true)) $examType = 'Regular';
        $examSession = trim((string) ($_POST['exam_session'] ?? '')) ?: ('EXAMINATION ' . date('Y'));
        $acadSession = trim((string) ($_POST['academic_session'] ?? '')) ?: ((date('Y') - 1) . '-' . date('Y'));
        $centre = trim((string) ($_POST['exam_centre'] ?? '')) ?: '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY';
        $centreCode = trim((string) ($_POST['exam_centre_code'] ?? '')) ?: '211';
        $photoUrl = trim((string) ($_POST['photo_url'] ?? ''));
        $sigUrl = trim((string) ($_POST['signature_url'] ?? ''));
        $uid = (int) ($_POST['user_id'] ?? 0);
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $decision = strtolower(trim((string) ($_POST['teacher_decision'] ?? 'yes')));
        $issuedDate = date('Y-m-d');

        if ($rollNo === '' || $stuName === '') {
            riit_flash('error', 'Please fetch valid student details using Registration No or Roll No first.');
            riit_redirect('admit_card.php');
        }

        // Core workflow:
        // Teacher clicks YES -> Auto-Issue & Publish immediately
        // Teacher clicks NO  -> Sends straight to Admin for Review & Approval!
        // Admin creates directly -> Respects Admin status selector (default Published)
        if ($decision === 'no') {
            $status = 'Pending Admin Approval';
            $approvedBy = '';
            $reviewNote = 'Teacher selected NO — sent to Admin for verification and approval.';
        } elseif ($isAdmin) {
            $reqStatus = (string) ($_POST['status'] ?? 'Published');
            $status = in_array($reqStatus, ['Draft', 'Pending Admin Approval', 'Published', 'Withheld', 'Rejected'], true) ? $reqStatus : 'Published';
            $approvedBy = $status === 'Published' ? $actorName : '';
            $reviewNote = $notes;
        } else {
            // Teacher clicked YES -> auto-issue & publish immediately
            $status = 'Published';
            $approvedBy = $actorName . ' (Teacher)';
            $reviewNote = 'Teacher confirmed YES — Admit Card auto-issued & published.';
        }

        $subRaw = trim((string) ($_POST['subjects_text'] ?? ''));
        $subjects = [];
        if ($subRaw !== '') {
            foreach (preg_split('/\r?\n/', $subRaw) ?: [] as $idx => $ln) {
                $ln = trim($ln);
                if ($ln === '') continue;
                $parts = array_map('trim', explode('|', $ln));
                if (count($parts) >= 3) {
                    $subjects[] = ['type' => $parts[0], 'code' => $parts[1], 'name' => $parts[2]];
                } elseif (count($parts) === 2) {
                    $subjects[] = ['type' => 'MJC-' . ($idx + 1), 'code' => $parts[0], 'name' => $parts[1]];
                } else {
                    $subjects[] = ['type' => 'BL-' . ($idx + 1), 'code' => 'PAPER-' . ($idx + 1), 'name' => $parts[0]];
                }
            }
        }
        if (empty($subjects)) {
            $subjects = riit_ac_default_subjects($course, $sem);
        }

        $admitNo = 'RIIT/ADM/' . date('Y') . '/' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $pdo->prepare(
            'INSERT INTO admit_cards (admit_no, user_id, roll_no, permanent_reg_no, student_name, parent_name, gender, abc_id, course_code, semester, exam_type, exam_session, academic_session, exam_centre, exam_centre_code, subjects_json, photo_url, signature_url, status, review_note, approved_by, issued_date, notes, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $admitNo, $uid > 0 ? $uid : null, $rollNo, $permReg, $stuName, $parentName,
            $gender, $abcId, $course, $sem, $examType, $examSession, $acadSession,
            $centre, $centreCode, json_encode($subjects, JSON_UNESCAPED_UNICODE),
            $photoUrl, $sigUrl, $status, $reviewNote, $approvedBy, $issuedDate, $notes, $actorName,
        ]);

        if ($status === 'Pending Admin Approval') {
            riit_flash('success', "Request sent to Admin for Approval ({$admitNo}) — {$stuName}. Admin will check and approve/reject.");
        } else {
            riit_flash('success', "Official 2-Page KNU Admit Card issued ({$admitNo}) for {$stuName} — Status: {$status}.");
        }
        riit_redirect('admit_card.php');
    }

    // ADMIN MASTER ACTIONS: Approve & Publish, Reject, Withhold, Set Status, Delete
    if (in_array($act, ['admin_approve', 'admin_reject', 'delete_admit'], true)) {
        if (!$canMaster) {
            riit_flash('error', 'Admin privileges required for approval, rejection, or deletion.');
            riit_redirect('admit_card.php');
        }
        $aid = (int) ($_POST['admit_id'] ?? 0);
        if ($act === 'admin_approve') {
            $note = trim((string) ($_POST['review_note'] ?? '')) ?: 'Checked & approved by Admin.';
            $pdo->prepare("UPDATE admit_cards SET status='Published', approved_by=?, review_note=?, updated_at=CURRENT_TIMESTAMP WHERE id=?")
                ->execute([$actorName, $note, $aid]);
            riit_flash('success', 'Admit Card APPROVED & Published by Admin. Student can now view & download it.');
        } elseif ($act === 'admin_reject') {
            $note = trim((string) ($_POST['review_note'] ?? '')) ?: 'Rejected by Admin after verification.';
            $pdo->prepare("UPDATE admit_cards SET status='Rejected', approved_by=?, review_note=?, updated_at=CURRENT_TIMESTAMP WHERE id=?")
                ->execute([$actorName, $note, $aid]);
            riit_flash('success', 'Admit Card marked Rejected by Admin.');
        } else {
            $pdo->prepare('DELETE FROM admit_cards WHERE id=?')->execute([$aid]);
            riit_flash('success', 'Admit Card deleted by Admin.');
        }
        riit_redirect('admit_card.php');
    }

    if ($act === 'set_status') {
        $aid = (int) ($_POST['admit_id'] ?? 0);
        $newSt = (string) ($_POST['new_status'] ?? 'Published');
        $allowedSt = $canMaster
            ? ['Published', 'Pending Admin Approval', 'Draft', 'Withheld', 'Rejected']
            : ['Published', 'Pending Admin Approval', 'Draft'];
        if (!in_array($newSt, $allowedSt, true)) {
            riit_flash('error', 'Only Admin can assign that status.');
            riit_redirect('admit_card.php');
        }
        $pdo->prepare('UPDATE admit_cards SET status=?, approved_by=CASE WHEN ?=\'Published\' THEN ? ELSE approved_by END, updated_at=CURRENT_TIMESTAMP WHERE id=?')
            ->execute([$newSt, $newSt, $actorName, $aid]);
        riit_flash('success', "Admit Card status updated to {$newSt}.");
        riit_redirect('admit_card.php');
    }
}

// Resolve Student / Guardian scope
$stuRoll = '';
$stuPerm = '';
$stuLookupInput = trim((string) ($_GET['reg'] ?? ''));
if ($isStudent) {
    $sr = riit_student_record($pdo, $user);
    $rq = $pdo->prepare('SELECT roll_no, permanent_reg_no FROM student_registrations WHERE user_id=? ORDER BY id DESC LIMIT 1');
    $rq->execute([$userId]);
    $rr = $rq->fetch() ?: null;
    $stuRoll = trim((string) ($sr['roll_no'] ?? ($rr['roll_no'] ?? ($user['username'] ?? ''))));
    $stuPerm = trim((string) ($rr['permanent_reg_no'] ?? ''));
} elseif ($isGuardian) {
    $wr = riit_guardian_ward($pdo, $user);
    $stuRoll = trim((string) ($wr['roll_no'] ?? ''));
}

// Single Official 2-Page KNU Admit Card View
$viewId = (int) ($_GET['view'] ?? 0);
$viewCard = null;
if ($viewId > 0) {
    $vq = $pdo->prepare('SELECT * FROM admit_cards WHERE id=? LIMIT 1');
    $vq->execute([$viewId]);
    $vc = $vq->fetch();
    if ($vc) {
        if ($isStudent || $isGuardian) {
            $ownMatch = ((int) ($vc['user_id'] ?? 0) === $userId && $isStudent)
                || ($stuRoll !== '' && strcasecmp((string) $vc['roll_no'], $stuRoll) === 0)
                || ($stuPerm !== '' && strcasecmp((string) $vc['permanent_reg_no'], $stuPerm) === 0);
            if ($ownMatch && (string) $vc['status'] === 'Published') {
                $viewCard = $vc;
            } else {
                riit_flash('error', 'Access denied: this Admit Card is not published for your account.');
                riit_redirect('admit_card.php');
            }
        } else {
            $viewCard = $vc;
        }
    }
}

// Fetch cards according to RBAC
$stuSearchMsg = '';
if ($isStudent || $isGuardian) {
    $lq = $pdo->prepare(
        "SELECT * FROM admit_cards
         WHERE status = 'Published'
           AND ((? != '' AND user_id = ?) OR (? != '' AND LOWER(roll_no)=LOWER(?)) OR (? != '' AND LOWER(permanent_reg_no)=LOWER(?)))
         ORDER BY semester DESC, id DESC"
    );
    $lq->execute([$isStudent ? '1' : '', $userId, $stuRoll, $stuRoll, $stuPerm, $stuPerm]);
    $allOwn = $lq->fetchAll();

    if ($stuLookupInput !== '') {
        // Student entered their Registration No / Roll No to check issuance
        $matchedOwn = array_values(array_filter($allOwn, static function (array $r) use ($stuLookupInput): bool {
            return strcasecmp((string) $r['permanent_reg_no'], $stuLookupInput) === 0
                || strcasecmp((string) $r['roll_no'], $stuLookupInput) === 0;
        }));
        if (!empty($matchedOwn)) {
            $cards = $matchedOwn;
            $stuSearchMsg = 'Found ' . count($matchedOwn) . ' published Admit Card(s) for "' . $stuLookupInput . '".';
        } else {
            $cards = [];
            // Check if it is pending approval
            $pq = $pdo->prepare("SELECT status FROM admit_cards WHERE (LOWER(permanent_reg_no)=LOWER(?) OR LOWER(roll_no)=LOWER(?)) ORDER BY id DESC LIMIT 1");
            $pq->execute([$stuLookupInput, $stuLookupInput]);
            $pSt = (string) ($pq->fetchColumn() ?: '');
            $stuSearchMsg = $pSt === 'Pending Admin Approval'
                ? 'Your Admit Card request is currently Pending Admin Approval. Please check back soon.'
                : 'No published Admit Card found yet for "' . $stuLookupInput . '". Please wait until your Teacher/Admin issues it.';
        }
    } else {
        $cards = $allOwn;
    }
} else {
    $cards = $pdo->query('SELECT * FROM admit_cards ORDER BY CASE WHEN status = \'Pending Admin Approval\' THEN 0 ELSE 1 END, id DESC')->fetchAll();
}

$courses = $pdo->query("SELECT code, name FROM courses ORDER BY CASE UPPER(code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, code ASC")->fetchAll();

$kpiPub = 0; $kpiPending = 0; $kpiOther = 0;
$pendingQueue = [];
foreach ($cards as $c) {
    if ($c['status'] === 'Published') $kpiPub++;
    elseif ($c['status'] === 'Pending Admin Approval') {
        $kpiPending++;
        $pendingQueue[] = $c;
    } else {
        $kpiOther++;
    }
}

$wmSvg = rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="150" height="20"><text x="0" y="14" fill="#9cc5ab" font-family="Georgia,serif" font-size="10.5" font-weight="600" opacity="0.46">Kazi Nazrul University</text></svg>');

riit_render_header(
    $isAdmin ? 'Admit Card Management (Master Control)' : ($isTeacher ? 'Admit Card Management' : 'Admit Card'),
    'admit_card',
    $user,
    $isAdmin
        ? 'Admin Master Control — Approve Pending Requests, Issue, Publish, Withhold & Delete Admit Cards'
        : ($isTeacher
            ? 'Teacher Issuance Console — Fetch by Reg No • YES = Auto-Issue • NO = Send to Admin Approval'
            : 'Enter Your Registration No to View & Download Official 2-Page KNU Admit Card')
);
?>
<style>
  .ac-wrap{display:flex;flex-direction:column;gap:14px;width:100%;max-width:100%;min-width:0;}
  .ac-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;}
  .ac-kpi{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:12px 15px;min-width:0;}
  .ac-kpi-l{font-size:0.71rem;color:#64748b;font-weight:600;}
  .ac-kpi-v{font-size:1.38rem;font-weight:800;color:#132625;margin-top:3px;}
  .ac-bar{background:#f4f8f7;border:1.5px solid #dce6e5;border-left:4px solid #205856;border-radius:10px;padding:10px 14px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;font-size:0.79rem;}
  .ac-btn{height:34px;padding:0 14px;border:0;border-radius:8px;background:#205856;color:#c8f57b;font-family:inherit;font-size:0.77rem;font-weight:800;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px;}
  .ac-btn:hover{background:#163d3b;}
  .ac-btn-yes{background:#15803d;color:#fff;}
  .ac-btn-no{background:#b91c1c;color:#fff;}
  .ac-out{height:31px;padding:0 10px;border:1px solid #cbd5e1;border-radius:7px;background:#fff;color:#334155;font-family:inherit;font-size:0.74rem;font-weight:600;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:5px;}
  .ac-pill{display:inline-flex;padding:2px 8px;border-radius:999px;font-size:0.65rem;font-weight:700;white-space:nowrap;}
  .ac-pub{background:#dcfce7;color:#166534;}
  .ac-pnd{background:#fef3c7;color:#92400e;}
  .ac-wth{background:#fee2e2;color:#991b1b;}
  .ac-reg{background:#dbeafe;color:#1e40af;}
  .xl-win{border:1.5px solid #9ca3af;border-radius:8px;overflow:hidden;background:#fff;max-width:100%;}
  .xl-bar{background:#205856;color:#fff;padding:7px 12px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;font-size:0.78rem;font-weight:700;}
  .xl-tools{background:#f3f4f6;border-bottom:1px solid #cbd5e1;padding:6px 10px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;}
  .xl-tools input,.xl-tools select{height:28px;border:1px solid #cbd5e1;border-radius:4px;padding:0 8px;font-size:0.74rem;background:#fff;}
  .xl-sc{width:100%;overflow-x:auto;max-height:430px;overflow-y:auto;}
  table.xl-t{width:100%;min-width:920px;border-collapse:collapse;font-size:0.73rem;}
  table.xl-t th,table.xl-t td{border:1px solid #d0d7de;padding:6px;vertical-align:middle;}
  table.xl-t thead tr.ch th{background:#e5e7eb;font-size:0.65rem;font-weight:700;text-align:center;}
  table.xl-t thead tr.lh th{background:#f8fafc;font-size:0.66rem;font-weight:800;color:#163d3b;border-bottom:2px solid #205856;text-align:center;}
  table.xl-t td.rn{width:30px;text-align:center;background:#e5e7eb;font-weight:700;font-size:0.66rem;color:#475569;}

  /* ==== EXACT 2-PAGE KNU OFFICIAL A4 LANDSCAPE ADMIT CARD (ZERO OVERLAP, FULL BORDERS) ==== */
  .knu-adm-scroll{width:100%;max-width:100%;overflow-x:auto;padding:4px 2px 8px;box-sizing:border-box;}
  .knu-adm-page{
    width:100%;max-width:1060px;min-width:760px;margin:0 auto 18px;background:#fff;box-sizing:border-box;
    box-shadow:0 10px 30px rgba(15,23,42,0.12);color:#111827;font-family:Arial,Helvetica,sans-serif;
  }
  .knu-adm-p1{
    position:relative;border:2.2px solid #111827 !important;padding:12px 18px 18px;
    background-color:#ffffff;background-image:url("data:image/svg+xml,<?= $wmSvg ?>");
    background-repeat:repeat;box-sizing:border-box;overflow:hidden;
  }
  /* 3-Column Flow Header — ZERO absolute overlap */
  .knu-adm-topgrid{
    display:grid;grid-template-columns:126px minmax(0,1fr) 122px;align-items:start;gap:10px;
    position:relative;z-index:3;margin-bottom:6px;
  }
  .knu-adm-riit-corner{
    display:inline-flex;align-items:center;gap:6px;width:fit-content;
    background:rgba(255,255,255,0.92);border:1px solid #cbd5e1;border-radius:8px;padding:4px 8px;
  }
  .knu-adm-riit-corner img{width:30px;height:30px;object-fit:contain;display:block;flex-shrink:0;}
  .knu-adm-riit-corner span{font-size:0.59rem;font-weight:800;color:#163d3b;line-height:1.18;text-transform:uppercase;}
  .knu-adm-header{text-align:center;min-width:0;}
  .knu-adm-arch{width:390px;max-width:100%;height:102px;display:block;margin:0 auto;}
  .knu-adm-asansol{position:relative;margin-top:-66px;font-size:1.12rem;font-weight:800;color:#0d7a38;letter-spacing:0.06em;line-height:1.1;}
  .knu-adm-seal{width:84px;height:84px;object-fit:contain;display:block;margin:4px auto 2px;border-radius:50%;background:#fff;}
  .knu-adm-word{font-size:1.1rem;font-weight:800;color:#0d7a38;letter-spacing:0.12em;margin:2px 0 2px;}
  .knu-adm-photo-box{width:118px;border:1.5px solid #1f2937;background:#fff;box-sizing:border-box;justify-self:end;margin-top:8px;}
  .knu-adm-photo-img{width:100%;height:124px;display:flex;align-items:center;justify-content:center;overflow:hidden;background:#eef2f7;font-size:2rem;font-weight:800;color:#205856;}
  .knu-adm-photo-img img{width:100%;height:100%;object-fit:cover;display:block;}
  .knu-adm-sig-img{width:100%;height:34px;border-top:1px solid #1f2937;background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;padding:2px 4px;box-sizing:border-box;}
  .knu-adm-sig-img img{max-width:100%;max-height:100%;object-fit:contain;display:block;}
  .knu-adm-sig-txt{font-family:Georgia,serif;font-style:italic;font-size:0.72rem;color:#1e293b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
  .knu-adm-exam-line{text-align:center;font-size:1.14rem;font-weight:800;color:#000;margin:6px 0 3px;line-height:1.28;position:relative;z-index:3;}
  .knu-adm-abc-line{text-align:center;font-size:0.92rem;font-weight:800;color:#000;margin:2px 0 8px;position:relative;z-index:3;}
  .knu-adm-meta-wrap{position:relative;z-index:3;margin-bottom:10px;}
  .knu-adm-mid-wm{position:absolute;left:52%;top:50%;transform:translate(-50%,-50%);width:110px;height:110px;opacity:0.20;pointer-events:none;object-fit:contain;z-index:1;}
  /* Fully isolate .knu-adm-meta from global theme.php table styles */
  table.knu-adm-meta{width:auto !important;border-collapse:collapse !important;border:0 !important;background:transparent !important;font-size:0.84rem !important;line-height:1.5 !important;position:relative;z-index:2;margin:0 !important;}
  table.knu-adm-meta tr,table.knu-adm-meta tr:hover td{background:transparent !important;}
  table.knu-adm-meta td{border:0 !important;border-bottom:0 !important;padding:1.5px 4px 1.5px 0 !important;vertical-align:top !important;background:transparent !important;}
  table.knu-adm-meta td.k{width:146px !important;font-weight:600;color:#111827;white-space:nowrap;}
  table.knu-adm-meta td.cl{width:14px !important;font-weight:800;text-align:center;}
  table.knu-adm-meta td.v{font-weight:800;color:#000;text-transform:uppercase;}
  /* 2-Column Bottom Flow: Courses Table Left + Controller Sign Right — ZERO overlap */
  .knu-adm-bottom{display:flex;align-items:flex-end;gap:18px;position:relative;z-index:3;margin-top:6px;}
  .knu-adm-courses-box{flex:1;min-width:0;}
  /* Fully isolate .knu-adm-courses and FORCE ALL 4 borders including LAST ROW BOTTOM */
  table.knu-adm-courses{
    width:100% !important;border-collapse:collapse !important;table-layout:fixed;
    border:1.5px solid #111827 !important;background:rgba(255,255,255,0.92) !important;
    font-size:0.81rem !important;margin:0 !important;
  }
  table.knu-adm-courses tr:hover td{background:rgba(255,255,255,0.94) !important;}
  table.knu-adm-courses th,
  table.knu-adm-courses td,
  table.knu-adm-courses tbody tr:last-child td,
  table.knu-adm-courses tr:last-child td{
    border:1.3px solid #111827 !important;
    border-bottom:1.3px solid #111827 !important;
    padding:5px 8px !important;text-align:left !important;vertical-align:middle !important;
    background:rgba(255,255,255,0.92) !important;color:#000 !important;
    white-space:normal !important;overflow-wrap:break-word;
    font-size:0.8rem !important;text-transform:none !important;letter-spacing:0 !important;
  }
  table.knu-adm-courses tr.top-hd th{
    text-align:center !important;font-weight:800 !important;font-size:0.88rem !important;
    letter-spacing:0.04em !important;text-transform:uppercase !important;
  }
  table.knu-adm-courses tr.col-hd th{
    font-weight:800 !important;font-size:0.78rem !important;text-transform:uppercase !important;
  }
  .knu-adm-ctrl{width:186px;flex-shrink:0;text-align:center;padding-bottom:2px;}
  .knu-adm-ctrl svg{width:98px;height:42px;display:block;margin:0 auto -4px;}
  .knu-adm-ctrl-lbl{font-size:0.8rem;font-weight:800;color:#000;white-space:nowrap;}
  .knu-adm-p2{padding:28px 40px;border:1px solid #d1d5db;font-family:Arial,Helvetica,sans-serif;color:#111827;font-size:0.81rem;line-height:1.52;box-sizing:border-box;}
  .knu-adm-p2-hd{text-align:center;margin-bottom:14px;}
  .knu-adm-p2-hd .u{font-size:0.96rem;font-weight:700;letter-spacing:0.02em;}
  .knu-adm-p2-hd .t{font-size:0.92rem;font-weight:700;margin-top:2px;}
  .knu-adm-rules{margin:0;padding-left:22px;}
  .knu-adm-rules li{margin-bottom:3px;text-align:justify;}

  /* Modal & Confirmation Prompt */
  .ac-ov{position:fixed;inset:0;z-index:9999;background:rgba(15,38,37,0.62);backdrop-filter:blur(4px);display:none;align-items:center;justify-content:center;padding:16px;}
  .ac-ov.is-open{display:flex;}
  .ac-mod{width:100%;max-width:680px;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 24px 60px rgba(15,38,37,0.3);max-height:92vh;display:flex;flex-direction:column;}
  .ac-mhd{background:#205856;color:#fff;padding:12px 18px;display:flex;justify-content:space-between;align-items:center;font-weight:700;font-size:0.9rem;}
  .ac-mbd{padding:14px 18px;display:grid;grid-template-columns:1fr 1fr;gap:10px;overflow-y:auto;}
  .ac-f{display:flex;flex-direction:column;gap:4px;font-size:0.72rem;font-weight:700;color:#334155;}
  .ac-f.full{grid-column:1/-1;}
  .ac-f input,.ac-f select,.ac-f textarea{border:1px solid #cbd5e1;border-radius:8px;padding:7px 9px;font-family:inherit;font-size:0.78rem;}
  .ac-mft{padding:11px 18px;background:#f8fafc;border-top:1px solid #e2e8f0;display:flex;justify-content:flex-end;gap:8px;flex-wrap:wrap;align-items:center;}
  .ac-preview-box{display:none;grid-column:1/-1;background:#eef3f2;border:1.5px solid #205856;border-radius:12px;padding:10px 12px;gap:12px;align-items:center;flex-wrap:wrap;}
  .ac-preview-box.is-on{display:flex;}
  .ac-prev-ph{width:64px;height:74px;border-radius:8px;background:#205856;color:#c8f57b;font-weight:800;font-size:1.4rem;display:flex;align-items:center;justify-content:center;overflow:hidden;border:1.5px solid #163d3b;flex-shrink:0;}
  .ac-prev-ph img{width:100%;height:100%;object-fit:cover;display:block;}
  .ac-confirm-q{display:none;grid-column:1/-1;background:#fffbeb;border:1.5px solid #f59e0b;border-radius:10px;padding:10px 12px;color:#78350f;font-size:0.82rem;font-weight:700;text-align:center;}
  .ac-confirm-q.is-on{display:block;}

  @media(max-width:860px){.ac-kpis{grid-template-columns:repeat(2,1fr);}}
  @media(max-width:640px){.ac-mbd{grid-template-columns:1fr;}}
  @page { size: A4 landscape; margin: 6mm; }
  @media print{
    html,body{margin:0 !important;padding:0 !important;background:#fff !important;}
    .sidebar,.topbar,.app-footer,.ac-no-print,.flash{display:none !important;}
    .app-shell,.main-area,.content,.ac-wrap,.knu-adm-scroll{display:block !important;padding:0 !important;margin:0 !important;width:100% !important;max-width:100% !important;overflow:visible !important;background:#fff !important;}
    .knu-adm-page{box-shadow:none !important;width:100% !important;min-width:0 !important;max-width:100% !important;margin:0 !important;}
    .knu-adm-p1{page-break-after:always !important;break-after:page !important;page-break-inside:avoid !important;break-inside:avoid !important;border:2px solid #111827 !important;padding:10px 16px 14px !important;overflow:visible !important;}
    .knu-adm-arch{height:94px !important;}
    .knu-adm-asansol{margin-top:-60px !important;}
    .knu-adm-seal{width:76px !important;height:76px !important;}
    .knu-adm-photo-img{height:112px !important;}
    table.knu-adm-courses,table.knu-adm-courses th,table.knu-adm-courses td,table.knu-adm-courses tbody tr:last-child td{border:1.3px solid #111827 !important;border-bottom:1.3px solid #111827 !important;}
    .knu-adm-p2{page-break-before:always !important;break-before:page !important;page-break-inside:avoid !important;break-inside:avoid !important;border:0 !important;padding:14px 26px !important;font-size:11px !important;line-height:1.48 !important;}
    *{-webkit-print-color-adjust:exact !important;print-color-adjust:exact !important;}
  }
</style>

<div class="ac-wrap">
  <?php if ($viewCard !== null):
    $vSubs = json_decode((string) ($viewCard['subjects_json'] ?? '[]'), true) ?: [];
    $vRoman = riit_ac_roman((int) $viewCard['semester']);
    $vCourseFull = riit_ac_course_full((string) $viewCard['course_code']);
    $vExamStr = trim((string) ($viewCard['exam_session'] ?: ('EXAMINATION ' . date('Y'))));
    $vSession = trim((string) ($viewCard['academic_session'] ?: ((date('Y') - 1) . '-' . date('Y'))));
    $vGender = strtoupper(trim((string) ($viewCard['gender'] ?: 'MALE')));
    $vAbc = trim((string) ($viewCard['abc_id'] ?? ''));
    $vCentre = trim((string) ($viewCard['exam_centre'] ?: '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY'));
    if (stripos($vCentre, '211-') === false && stripos($vCentre, 'RIIT') !== false) {
        $vCentre = '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY';
    }
    $vSigUrl = trim((string) ($viewCard['signature_url'] ?? ''));
    $vTypeTag = strtoupper((string) $viewCard['exam_type']) !== 'REGULAR' ? ' (' . strtoupper((string) $viewCard['exam_type']) . ')' : '';
  ?>
    <div class="ac-no-print" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;max-width:1040px;width:100%;margin:0 auto;">
      <a href="admit_card.php" class="ac-out">&larr; Back to Admit Cards</a>
      <button type="button" onclick="window.print()" class="ac-btn">&#128424; Print / Download 2-Page PDF</button>
    </div>

    <!-- ============ PAGE 1: OFFICIAL KNU E-ADMIT CARD ============ -->
    <div class="knu-adm-scroll">
    <article class="knu-adm-page knu-adm-p1">
      <div class="knu-adm-topgrid">
        <div class="knu-adm-riit-corner">
          <img src="<?= e(RIIT_LOGO_PATH) ?>" alt="RIIT Logo">
          <span>RIIT<br>Code 211</span>
        </div>

        <header class="knu-adm-header">
          <svg class="knu-adm-arch" viewBox="0 0 420 112" aria-label="Kazi Nazrul University">
            <defs><path id="knuAdmArc" d="M 55 106 A 155 96 0 0 1 365 106"/></defs>
            <text fill="#0d7a38" font-family="Arial,Helvetica,sans-serif" font-size="25" font-weight="800" letter-spacing="1.4">
              <textPath href="#knuAdmArc" startOffset="50%" text-anchor="middle">KAZI NAZRUL UNIVERSITY</textPath>
            </text>
          </svg>
          <div class="knu-adm-asansol">ASANSOL</div>
          <img src="<?= e(RIIT_KNU_LOGO_PATH) ?>" alt="KNU Seal" class="knu-adm-seal">
          <div class="knu-adm-word">ADMIT</div>
        </header>

        <div class="knu-adm-photo-box">
          <div class="knu-adm-photo-img">
            <?php if (!empty($viewCard['photo_url'])): ?>
              <img src="<?= e((string) $viewCard['photo_url']) ?>" alt="Candidate Photo" onerror="this.style.display='none';this.nextElementSibling.style.display='inline';">
              <span style="display:none;"><?= e(strtoupper(substr((string) $viewCard['student_name'], 0, 1))) ?></span>
            <?php else: ?>
              <?= e(strtoupper(substr((string) $viewCard['student_name'], 0, 1))) ?>
            <?php endif; ?>
          </div>
          <div class="knu-adm-sig-img">
            <?php if ($vSigUrl !== ''): ?>
              <img src="<?= e($vSigUrl) ?>" alt="Signature" onerror="this.style.display='none';this.nextElementSibling.style.display='inline';">
              <span class="knu-adm-sig-txt" style="display:none;"><?= e(ucwords(strtolower((string) $viewCard['student_name']))) ?></span>
            <?php else: ?>
              <span class="knu-adm-sig-txt"><?= e(ucwords(strtolower((string) $viewCard['student_name']))) ?></span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="knu-adm-exam-line">
        <?= e($vCourseFull) ?> &nbsp;Semester - <?= e($vRoman) ?> <?= e(strtoupper($vExamStr)) ?><?= e($vTypeTag) ?>
      </div>
      <div class="knu-adm-abc-line">
        Academic Bank of Credit ID (ABC ID): <?= e($vAbc !== '' ? $vAbc : '—') ?>
      </div>

      <div class="knu-adm-meta-wrap">
        <img src="<?= e(RIIT_KNU_LOGO_PATH) ?>" alt="" class="knu-adm-mid-wm" aria-hidden="true">
        <table class="knu-adm-meta">
          <tr><td class="k">Name</td><td class="cl">:</td><td class="v"><?= e($viewCard['student_name']) ?></td></tr>
          <tr><td class="k">Son / Daughter of</td><td class="cl">:</td><td class="v"><?= e($viewCard['parent_name'] ?: '—') ?></td></tr>
          <tr><td class="k">Sex</td><td class="cl">:</td><td class="v"><?= e($vGender) ?></td></tr>
          <tr><td class="k">Roll No</td><td class="cl">:</td><td class="v"><?= e($viewCard['roll_no']) ?></td></tr>
          <tr><td class="k">Registration No</td><td class="cl">:</td><td class="v"><?= e($viewCard['permanent_reg_no'] ?: '—') ?></td></tr>
          <tr><td class="k">Session</td><td class="cl">:</td><td class="v"><?= e($vSession) ?></td></tr>
          <tr><td class="k">College Name</td><td class="cl">:</td><td class="v"><?= e($vCentre) ?></td></tr>
        </table>
      </div>

      <div class="knu-adm-bottom">
        <div class="knu-adm-courses-box">
          <table class="knu-adm-courses">
            <thead>
              <tr class="top-hd"><th colspan="3">COURSES TAKEN</th></tr>
              <tr class="col-hd"><th style="width:20%;">COURSE TYPE</th><th style="width:21%;">COURSE CODE</th><th style="width:59%;">COURSE NAME</th></tr>
            </thead>
            <tbody>
              <?php foreach ($vSubs as $idx => $sb): ?>
                <tr>
                  <td><?= e((string) ($sb['type'] ?? ('MJC-' . ($idx + 1)))) ?></td>
                  <td><?= e((string) ($sb['code'] ?? '')) ?></td>
                  <td><?= e((string) ($sb['name'] ?? '')) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="knu-adm-ctrl">
          <svg viewBox="0 0 120 46" aria-hidden="true">
            <path d="M16 32 C22 10, 32 8, 30 34 C34 18, 42 12, 46 30 C50 20, 58 14, 62 29 C67 22, 74 20, 82 26 C88 22, 96 18, 106 23" fill="none" stroke="#111827" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M22 36 C48 29, 76 26, 100 31" fill="none" stroke="#111827" stroke-width="1.3" stroke-linecap="round"/>
          </svg>
          <div class="knu-adm-ctrl-lbl">Controller of Examinations</div>
        </div>
      </div>
    </article>
    </div>

    <!-- ============ PAGE 2: RULES FOR GUIDANCE OF THE CANDIDATE ============ -->
    <div class="knu-adm-scroll">
    <article class="knu-adm-page knu-adm-p2">
      <div class="knu-adm-p2-hd">
        <div class="u">KAZI NAZRUL UNIVERSITY</div>
        <div class="t">RULES FOR GUIDANCE OF THE CANDIDATE</div>
      </div>
      <ol class="knu-adm-rules">
        <li>The examination will be held according to the schedule previously notified.</li>
        <li>The doors of the Examination Hall will be opened half an hour on the first day and 15 minutes on subsequent days before the commencement of the examination. A Warning-Bell will be rung Five minutes before the commencement of the examination as a signal for all students to take their seats. All candidates must take their respective allotted seats bearing the roll number given in the eAdmit Card.</li>
        <li>Candidates shall bring print out of their respective e-Admit Card and e-Registration Certificate every day at the Examination Hall and shall produce them for inspection, whenever required.</li>
        <li>Candidate suffering from any form of contagious or infectious diseases, or from any illness or diseases considered to be prejudicial to the general body of students under examination will not be admitted into or allowed to remain in the Examination hall. Special arrangements may however, be made for candidates who are suffering from certain categories of diseases if application is made to the Centre-in-Charge with sufficient notice.</li>
        <li>Before entering the Examination Hall candidates must deposit at a place set aside for the purpose books notes or other incriminating materials which are forbidden for candidates have in their possession. Such articles may be left there only at the candidates own risk. No clipboard, except absolutely blank one, should be used by a candidate as a support of the answer book during writing. Candidates found in possession of any incriminating materials(s) during examination in contravention of these rules shall be liable to penalties including expulsion.</li>
        <li>Under no circumstances will a candidate be allowed to appear at an examination at any place other the one approved by the University.</li>
        <li>Communication of any sort or in any form is strictly forbidden between candidates and other person whether inside or outside the Examination Hall.</li>
        <li>Candidates are required to sign their names and prove their identity as and when required to do so.</li>
        <li>Candidates must not write anything on any question paper, or carry away any writing or scribbling from the Examination Hall.</li>
        <li>No candidate will be allowed to leave the Examination Hall until an hour has elapsed from the commencement of the examination when the papers are given out.</li>
        <li>No candidate will be allowed to finally leave the Examination Hall without submitting the answer book tagged with all the loose sheets. No candidate shall be allowed to re-enter the Examination Hall during the hours of examination once leaving it after submission of the answer book.</li>
        <li>A warning bell will be rung every day fifteen minutes before the time fixed for the close of the examination.</li>
        <li>At the close of the examination a candidate must remain seated until his/her answer book is collected by the invigilator. No candidate will be allowed to remain in the Examination hall after submission of the Answer book to the Invigilator.</li>
        <li>Candidates are warned against any attempt to adopt unfair means at the examination. Any breach or attempted breach of any of these or other examination rules will render them liable to expulsion and to any other penalty as the University may deem it.</li>
        <li>Non programming calculators having no memory safeguard facility may be used during examination for calculation purpose.</li>
        <li>Notwithstanding the issue of the e-ADMIT Card, the University shall have the right for any reasons which may appear to them sufficient, to cancel the examination(s) of any candidate before, during or after the examination. The University may also debar a candidate from appearing at any subsequent University Examination or Examinations. The decision of the University in all such cases shall be final.</li>
        <li>In any case not covered by the foregoing rules, reference shall be made to the Centre - in - Charge for special direction, and his/her decision shall be accepted as final.</li>
        <li>Carrying Mobile Phone in Examination Hall is strictly prohibited.</li>
      </ol>
    </article>
    </div>

  <?php elseif ($isStudent || $isGuardian): ?>
    <!-- STUDENT / GUARDIAN: ENTER REGISTRATION NO -> VIEW & DOWNLOAD ONLY -->
    <div class="ac-bar">
      <div><strong style="color:#205856;">Official KNU E-Admit Card Portal:</strong> Enter your Registration No or Roll No below to view and download your published 2-page Admit Card.</div>
      <span class="ac-pill ac-pub">View &amp; Download Only</span>
    </div>

    <form method="get" action="admit_card.php" style="background:#fff;border:1px solid #d5e2df;border-radius:14px;padding:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
      <input type="text" name="reg" value="<?= e($stuLookupInput) ?>" placeholder="Enter your Registration No or Roll No (e.g. RIIT/REG/2026/00001)" style="flex:1;min-width:230px;height:38px;border:1.5px solid #cbd5e1;border-radius:9px;padding:0 12px;font-family:inherit;font-size:0.84rem;" required>
      <button type="submit" class="ac-btn" style="height:38px;">Check &amp; View Admit Card</button>
      <?php if ($stuLookupInput !== ''): ?><a href="admit_card.php" class="ac-out" style="height:38px;">Show All</a><?php endif; ?>
    </form>
    <?php if ($stuSearchMsg !== ''): ?>
      <div style="font-size:0.8rem;font-weight:600;color:#205856;padding:8px 12px;background:#eef3f2;border-radius:10px;border:1px solid #cbd5e1;"><?= e($stuSearchMsg) ?></div>
    <?php endif; ?>

    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:14px;">
      <?php if (empty($cards)): ?>
        <div style="grid-column:1/-1;background:#fff;border:1px dashed #cbd5e1;border-radius:14px;padding:30px;text-align:center;color:#64748b;">
          <strong>No Published Admit Card Available Yet</strong><br>
          <span style="font-size:0.8rem;">When your Teacher or Admin issues and publishes your Admit Card, it will appear here for viewing and 2-page PDF download.</span>
        </div>
      <?php else: foreach ($cards as $c): ?>
        <article style="background:#fff;border:1px solid #d5e2df;border-radius:14px;padding:16px;display:flex;flex-direction:column;gap:8px;box-shadow:0 3px 12px rgba(17,50,48,0.04);">
          <div style="display:flex;justify-content:space-between;align-items:center;">
            <span class="ac-pill ac-reg"><?= e($c['exam_type']) ?></span>
            <span class="ac-pill ac-pub">Published</span>
          </div>
          <div style="font-weight:800;font-size:0.95rem;color:#132625;"><?= e($c['course_code']) ?> &mdash; Semester <?= e(riit_ac_roman((int) $c['semester'])) ?></div>
          <div style="font-size:0.76rem;color:#475569;">
            Admit No: <strong><?= e($c['admit_no']) ?></strong><br>
            Session: <?= e($c['academic_session'] ?: $c['exam_session']) ?><br>
            Issued By: <?= e($c['approved_by'] ?: $c['created_by']) ?>
          </div>
          <a href="admit_card.php?view=<?= e((string) $c['id']) ?>" class="ac-btn" style="justify-content:center;margin-top:4px;">View &amp; Download 2-Page PDF &rarr;</a>
        </article>
      <?php endforeach; endif; ?>
    </div>

  <?php else: ?>
    <!-- ADMIN (MASTER CONTROL) / TEACHER (YES=ISSUE, NO=ADMIN APPROVAL) / PRINCIPAL (READ-ONLY) -->
    <div class="ac-bar">
      <div>
        <strong style="color:#205856;"><?= $isAdmin ? 'Admin Master Control:' : ($isTeacher ? 'Teacher Issuance Console:' : 'Principal Monitor:') ?></strong>
        <?= $isAdmin
            ? 'Review Teacher-escalated requests, Approve/Publish, Reject, Withhold, Delete, or issue Admit Cards directly.'
            : ($isTeacher
                ? 'Fetch student by Roll/Reg No &rarr; click <strong>YES</strong> to auto-issue, or <strong>NO</strong> to send to Admin for approval.'
                : 'Read-only oversight of all Admit Cards and approval queue.') ?>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="admit_card.php?export=csv" class="ac-out">&#8681; Export CSV</a>
        <?php if ($canIssue): ?>
          <button type="button" id="acOpenAdd" class="ac-btn">+ Create / Request Admit Card</button>
        <?php endif; ?>
      </div>
    </div>

    <section class="ac-kpis">
      <article class="ac-kpi"><div class="ac-kpi-l">Total Records</div><div class="ac-kpi-v"><?= e((string) count($cards)) ?></div></article>
      <article class="ac-kpi"><div class="ac-kpi-l">Published (Student Visible)</div><div class="ac-kpi-v" style="color:#15803d;"><?= e((string) $kpiPub) ?></div></article>
      <article class="ac-kpi"><div class="ac-kpi-l">Pending Admin Approval</div><div class="ac-kpi-v" style="color:#b45309;"><?= e((string) $kpiPending) ?></div></article>
      <article class="ac-kpi"><div class="ac-kpi-l">Draft / Withheld / Rejected</div><div class="ac-kpi-v" style="color:#991b1b;"><?= e((string) $kpiOther) ?></div></article>
    </section>

    <?php if ($isAdmin && !empty($pendingQueue)): ?>
      <section class="xl-win" style="border:2px solid #f59e0b;">
        <div class="xl-bar" style="background:#b45309;">
          <span>&#9888; Admin Approval Queue (Teacher Selected NO &mdash; Needs Verification)</span>
          <span><?= e((string) count($pendingQueue)) ?> pending</span>
        </div>
        <div class="xl-sc">
          <table class="xl-t">
            <thead>
              <tr class="lh"><th class="rn">#</th><th>Admit No</th><th>Student / Roll / Reg</th><th>Course / Sem</th><th>Submitted By</th><th>Note</th><th>Admin Decision</th></tr>
            </thead>
            <tbody>
              <?php foreach ($pendingQueue as $i => $pq): ?>
                <tr>
                  <td class="rn"><?= e((string) ($i + 1)) ?></td>
                  <td><strong><?= e($pq['admit_no']) ?></strong></td>
                  <td><strong><?= e($pq['student_name']) ?></strong><div style="font-size:0.63rem;color:#64748b;"><?= e($pq['roll_no']) ?> &bull; <?= e($pq['permanent_reg_no']) ?></div></td>
                  <td style="text-align:center;"><strong><?= e($pq['course_code']) ?></strong> Sem <?= e(riit_ac_roman((int) $pq['semester'])) ?></td>
                  <td><?= e($pq['created_by']) ?></td>
                  <td style="font-size:0.68rem;"><?= e($pq['review_note']) ?></td>
                  <td style="text-align:right;white-space:nowrap;">
                    <a href="admit_card.php?view=<?= e((string) $pq['id']) ?>" class="ac-out" style="height:26px;font-size:0.66rem;">Check PDF</a>
                    <form method="post" action="admit_card.php" style="display:inline;">
                      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="admin_approve"><input type="hidden" name="admit_id" value="<?= e((string) $pq['id']) ?>">
                      <button type="submit" class="ac-btn ac-btn-yes" style="height:26px;padding:0 10px;font-size:0.67rem;">Approve &amp; Publish</button>
                    </form>
                    <form method="post" action="admit_card.php" style="display:inline;">
                      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="admin_reject"><input type="hidden" name="admit_id" value="<?= e((string) $pq['id']) ?>">
                      <button type="submit" class="ac-btn ac-btn-no" style="height:26px;padding:0 10px;font-size:0.67rem;">Reject</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    <?php endif; ?>

    <section class="xl-win">
      <div class="xl-bar">
        <span>&#127915; Official KNU Admit Card Registry (Excel View)</span>
        <span style="font-size:0.69rem;opacity:0.9;">=COUNTA(B2:B<?= e((string) max(2, count($cards) + 1)) ?>) &rarr; <?= e((string) count($cards)) ?> card(s)</span>
      </div>
      <div class="xl-tools">
        <input type="text" id="acSearch" placeholder="Search Admit No / Name / Roll / Reg / ABC ID..." style="flex:1;min-width:200px;">
        <select id="acCourse">
          <option value="">All Courses</option>
          <?php foreach ($courses as $cr): ?><option value="<?= e(strtoupper((string) $cr['code'])) ?>"><?= e($cr['code']) ?></option><?php endforeach; ?>
        </select>
        <select id="acStatus">
          <option value="">All Status</option>
          <option value="Published">Published</option>
          <option value="Pending Admin Approval">Pending Admin Approval</option>
          <option value="Draft">Draft</option>
          <option value="Withheld">Withheld</option>
          <option value="Rejected">Rejected</option>
        </select>
      </div>
      <div class="xl-sc">
        <table class="xl-t">
          <thead>
            <tr class="ch"><th class="rn"></th><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th><th>G</th></tr>
            <tr class="lh"><th class="rn">1</th><th>Admit No</th><th>Student / Roll / ABC</th><th>Course / Sem</th><th>Exam Type</th><th>By / Approved</th><th>Status</th><th>Control</th></tr>
          </thead>
          <tbody>
            <?php if (empty($cards)): ?>
              <tr><td class="rn">2</td><td colspan="7" style="text-align:center;padding:24px;color:#64748b;">No Admit Cards yet. Click <strong>+ Create / Request Admit Card</strong>.</td></tr>
            <?php else: $rn = 2; foreach ($cards as $c):
              $st = (string) $c['status'];
              $pCls = $st === 'Published' ? 'ac-pub' : ($st === 'Pending Admin Approval' || $st === 'Draft' ? 'ac-pnd' : 'ac-wth');
              $blob = strtolower($c['admit_no'] . ' ' . $c['student_name'] . ' ' . $c['roll_no'] . ' ' . $c['permanent_reg_no'] . ' ' . ($c['abc_id'] ?? ''));
            ?>
              <tr class="js-ac-row" data-search="<?= e($blob) ?>" data-course="<?= e(strtoupper((string) $c['course_code'])) ?>" data-status="<?= e($st) ?>">
                <td class="rn"><?= e((string) $rn++) ?></td>
                <td><strong><?= e($c['admit_no']) ?></strong><div style="font-size:0.62rem;color:#64748b;"><?= e($c['issued_date']) ?></div></td>
                <td><strong><?= e($c['student_name']) ?></strong><div style="font-size:0.63rem;color:#64748b;"><?= e($c['roll_no']) ?><?= $c['permanent_reg_no'] ? ' &bull; ' . e($c['permanent_reg_no']) : '' ?><?= !empty($c['abc_id']) ? ' &bull; ABC: ' . e((string) $c['abc_id']) : '' ?></div></td>
                <td style="text-align:center;"><strong><?= e($c['course_code']) ?></strong> Sem <?= e(riit_ac_roman((int) $c['semester'])) ?></td>
                <td style="text-align:center;"><span class="ac-pill ac-reg"><?= e($c['exam_type']) ?></span></td>
                <td style="font-size:0.66rem;">By: <?= e($c['created_by']) ?><?= !empty($c['approved_by']) ? '<div style="color:#15803d;">OK: ' . e((string) $c['approved_by']) . '</div>' : '' ?></td>
                <td style="text-align:center;"><span class="ac-pill <?= e($pCls) ?>"><?= e($st) ?></span></td>
                <td style="text-align:right;white-space:nowrap;">
                  <a href="admit_card.php?view=<?= e((string) $c['id']) ?>" class="ac-out" style="height:24px;padding:0 7px;font-size:0.65rem;">View / PDF</a>
                  <?php if ($canMaster): ?>
                    <form method="post" action="admit_card.php" style="display:inline;">
                      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="set_status"><input type="hidden" name="admit_id" value="<?= e((string) $c['id']) ?>">
                      <select name="new_status" onchange="this.form.submit()" style="height:24px;border:1px solid #cbd5e1;border-radius:4px;font-size:0.65rem;">
                        <option value="">Status..</option>
                        <?php foreach (['Published', 'Pending Admin Approval', 'Withheld', 'Rejected', 'Draft'] as $opt): ?><option value="<?= e($opt) ?>"><?= e($opt) ?></option><?php endforeach; ?>
                      </select>
                    </form>
                    <form method="post" action="admit_card.php" style="display:inline;" onsubmit="return confirm('Delete this Admit Card permanently?');">
                      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="delete_admit"><input type="hidden" name="admit_id" value="<?= e((string) $c['id']) ?>">
                      <button type="submit" class="ac-out" style="height:24px;padding:0 6px;font-size:0.64rem;color:#b91c1c;">Del</button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <?php if ($canIssue): ?>
      <div id="acAddModal" class="ac-ov" role="dialog" aria-modal="true">
        <form class="ac-mod" id="acIssueForm" method="post" action="admit_card.php">
          <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="create_admit">
          <input type="hidden" name="teacher_decision" id="acDecision" value="yes">
          <input type="hidden" name="user_id" id="acUid" value="0">
          <input type="hidden" name="permanent_reg_no" id="acPerm" value="">
          <input type="hidden" name="photo_url" id="acPhoto" value="">
          <input type="hidden" name="signature_url" id="acSig" value="">
          <div class="ac-mhd">
            <span><?= $isAdmin ? '+ Issue Official 2-Page KNU Admit Card (Admin)' : '+ Create Admit Card (Fetch by Reg No &rarr; YES / NO)' ?></span>
            <button type="button" id="acCloseAdd" style="background:none;border:0;color:#fff;font-size:1.25rem;cursor:pointer;">&times;</button>
          </div>
          <div class="ac-mbd">
            <label class="ac-f full">Enter Student Registration No or Roll No
              <div style="display:flex;gap:7px;">
                <input type="text" name="reg_fetch" id="acRegInp" placeholder="e.g. RIIT/REG/2026/00001 or 21124410010" style="flex:1;">
                <button type="button" id="acFetchBtn" class="ac-btn" style="height:32px;">Fetch Details</button>
              </div>
              <span id="acFetchMsg" style="font-size:0.67rem;color:#64748b;font-weight:500;"></span>
            </label>

            <!-- Auto-Fetched Profile Photo Preview Card -->
            <div id="acPrevBox" class="ac-preview-box">
              <div class="ac-prev-ph"><span id="acPrevFb">?</span><img id="acPrevImg" src="" alt="Photo" style="display:none;"></div>
              <div id="acPrevMeta" style="flex:1;min-width:180px;font-size:0.78rem;line-height:1.45;color:#0f172a;"></div>
            </div>

            <!-- Mandatory Bengali/English Teacher Confirmation Question -->
            <div id="acConfirmQ" class="ac-confirm-q">
              &#10067; আপনি কি এই ছাত্রের জন্য অ্যাডমিট কার্ড তৈরি করতে চান?<br>
              <span style="font-weight:500;font-size:0.72rem;">Do you want to create an Admit Card for this student? &bull; <strong>YES</strong> = Auto-Issue &amp; Publish &bull; <strong>NO</strong> = Send to Admin for Approval</span>
            </div>

            <label class="ac-f">Student Name<input type="text" name="student_name" id="acName" required></label>
            <label class="ac-f">Son / Daughter of<input type="text" name="parent_name" id="acParent"></label>
            <label class="ac-f">Roll No<input type="text" name="roll_no" id="acRoll" required></label>
            <label class="ac-f">Sex
              <select name="gender" id="acGender"><option value="MALE">MALE</option><option value="FEMALE">FEMALE</option><option value="OTHER">OTHER</option></select>
            </label>
            <label class="ac-f">ABC ID<input type="text" name="abc_id" id="acAbc" placeholder="12-digit ABC / APAAR ID"></label>
            <label class="ac-f">Session<input type="text" name="academic_session" id="acSess" value="<?= e((date('Y') - 1) . '-' . date('Y')) ?>"></label>
            <label class="ac-f">Course
              <select name="course_code" id="acCrs"><?php foreach ($courses as $cr): ?><option value="<?= e(strtoupper((string) $cr['code'])) ?>"><?= e($cr['code']) ?></option><?php endforeach; ?></select>
            </label>
            <label class="ac-f">Semester
              <select name="semester" id="acSem"><?php for ($s = 1; $s <= $maxSem; $s++): ?><option value="<?= e((string) $s) ?>">Semester <?= e(riit_ac_roman($s)) ?> (<?= e((string) $s) ?>)</option><?php endfor; ?></select>
            </label>
            <label class="ac-f">Exam Type
              <select name="exam_type" id="acTypeSel"><option value="Regular">Regular</option><option value="Backlog">Backlog</option><option value="Supplementary">Supplementary</option></select>
            </label>
            <label class="ac-f">Exam Title / Year<input type="text" name="exam_session" value="EXAMINATION <?= e(date('Y')) ?>" required></label>
            <label class="ac-f full">College Name<input type="text" name="exam_centre" value="211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY"></label>
            <?php if ($isAdmin): ?>
              <label class="ac-f full">Admin Publish Status
                <select name="status">
                  <option value="Published">Published (Visible to Student)</option>
                  <option value="Pending Admin Approval">Pending Admin Approval</option>
                  <option value="Draft">Draft (Hidden)</option>
                  <option value="Withheld">Withheld</option>
                </select>
              </label>
            <?php endif; ?>
            <label class="ac-f full">COURSES TAKEN (COURSE TYPE | COURSE CODE | COURSE NAME)
              <textarea name="subjects_text" id="acSubs" rows="4" placeholder="MJC-7 | BCAMJ501 | Microprocessor and Computer Architecture"></textarea>
            </label>
          </div>
          <div class="ac-mft">
            <button type="button" id="acCancelAdd" class="ac-out">Cancel</button>
            <?php if ($isAdmin): ?>
              <button type="submit" id="acAdminSubmit" class="ac-btn">Issue Admit Card (Admin)</button>
            <?php else: ?>
              <button type="button" id="acNoBtn" class="ac-btn ac-btn-no">&#10007; No (Send to Admin Approval)</button>
              <button type="button" id="acYesBtn" class="ac-btn ac-btn-yes">&#10003; Yes (Auto-Issue Now)</button>
            <?php endif; ?>
          </div>
        </form>
      </div>
    <?php endif; ?>

    <script>
    (function(){
      var q=document.getElementById('acSearch'), cr=document.getElementById('acCourse'), st=document.getElementById('acStatus');
      function run(){
        var qv=(q&&q.value||'').trim().toLowerCase(), cv=cr?cr.value:'', sv=st?st.value:'';
        document.querySelectorAll('.js-ac-row').forEach(function(tr){
          var ok=(!qv||(tr.getAttribute('data-search')||'').indexOf(qv)!==-1)&&(!cv||tr.getAttribute('data-course')===cv)&&(!sv||tr.getAttribute('data-status')===sv);
          tr.style.display=ok?'':'none';
        });
      }
      [q,cr,st].forEach(function(el){ if(el) el.addEventListener(el.tagName==='INPUT'?'input':'change',run); });

      var ov=document.getElementById('acAddModal'), op=document.getElementById('acOpenAdd'), cl=document.getElementById('acCloseAdd'), ca=document.getElementById('acCancelAdd');
      if(op&&ov) op.addEventListener('click',function(){ov.classList.add('is-open');});
      if(cl&&ov) cl.addEventListener('click',function(){ov.classList.remove('is-open');});
      if(ca&&ov) ca.addEventListener('click',function(){ov.classList.remove('is-open');});
      if(ov) ov.addEventListener('click',function(e){if(e.target===ov) ov.classList.remove('is-open');});

      var form=document.getElementById('acIssueForm'), dec=document.getElementById('acDecision');
      var yesBtn=document.getElementById('acYesBtn'), noBtn=document.getElementById('acNoBtn');
      if(yesBtn&&form){ yesBtn.addEventListener('click',function(){ dec.value='yes'; if(form.reportValidity()) form.submit(); }); }
      if(noBtn&&form){ noBtn.addEventListener('click',function(){ dec.value='no'; if(form.reportValidity()) form.submit(); }); }

      var fb=document.getElementById('acFetchBtn');
      if(fb){
        fb.addEventListener('click',function(){
          var reg=(document.getElementById('acRegInp').value||'').trim();
          var msg=document.getElementById('acFetchMsg');
          if(!reg){ msg.textContent='Enter a Reg No or Roll No.'; return; }
          msg.textContent='Fetching...';
          fetch('admit_card.php?action=lookup&reg='+encodeURIComponent(reg))
            .then(function(r){return r.json();})
            .then(function(d){
              if(!d.ok){ msg.textContent=d.error||'Not found'; msg.style.color='#b91c1c'; return; }
              msg.textContent='Details fetched! Review below and choose Yes or No.'; msg.style.color='#15803d';
              document.getElementById('acUid').value=d.user_id||0;
              document.getElementById('acPerm').value=d.permanent_reg_no||'';
              document.getElementById('acPhoto').value=d.photo_url||d.photo_fallback||'';
              document.getElementById('acSig').value=d.signature_url||'';
              document.getElementById('acName').value=d.student_name||'';
              document.getElementById('acParent').value=d.parent_name||'';
              document.getElementById('acRoll').value=d.roll_no||'';
              document.getElementById('acGender').value=d.gender||'MALE';
              document.getElementById('acAbc').value=d.abc_id||'';
              document.getElementById('acSess').value=d.academic_session||'';
              document.getElementById('acCrs').value=d.course_code||'BCA';
              document.getElementById('acSem').value=String(d.semester||1);

              // Show photo preview + Bengali/English Yes/No prompt
              document.getElementById('acPrevBox').classList.add('is-on');
              document.getElementById('acConfirmQ').classList.add('is-on');
              document.getElementById('acPrevMeta').innerHTML='<strong>'+d.student_name+'</strong><br>Roll: '+d.roll_no+(d.permanent_reg_no?' &bull; Reg: '+d.permanent_reg_no:'')+'<br>'+d.course_code+' Semester '+d.semester+(d.abc_id?' &bull; ABC: '+d.abc_id:'');
              var pi=document.getElementById('acPrevImg'), pf=document.getElementById('acPrevFb');
              pf.textContent=(d.student_name||'?').charAt(0).toUpperCase();
              pi.onerror=function(){
                if(d.photo_fallback && !pi.dataset.fb){ pi.dataset.fb='1'; pi.src=d.photo_fallback+'&t='+Date.now(); return; }
                pi.style.display='none'; pf.style.display='inline';
              };
              if(d.photo_url){ delete pi.dataset.fb; pi.src=d.photo_url+'&t='+Date.now(); pi.style.display='block'; pf.style.display='none'; }
              else if(d.photo_fallback){ pi.dataset.fb='1'; pi.src=d.photo_fallback+'&t='+Date.now(); pi.style.display='block'; pf.style.display='none'; }
              else { pi.style.display='none'; pf.style.display='inline'; }

              var lines=(d.default_subjects||[]).map(function(s){return (s.type||'MJC')+' | '+s.code+' | '+s.name;});
              if(document.getElementById('acTypeSel').value==='Backlog' && d.backlog_papers && d.backlog_papers.length){
                lines=d.backlog_papers.map(function(p,i){return 'BL-'+(i+1)+' | BACKLOG | '+p;});
              }
              document.getElementById('acSubs').value=lines.join('\n');
            }).catch(function(){ msg.textContent='Lookup failed.'; msg.style.color='#b91c1c'; });
        });
      }
    })();
    </script>
  <?php endif; ?>
</div>
<?php riit_render_footer();
