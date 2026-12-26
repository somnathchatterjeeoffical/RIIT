<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$isTeacher = riit_is_teacher($user);
$isAdminOrPrin = riit_is_admin($user) || riit_is_principal($user);

if (riit_is_student($user)) {
    riit_redirect('backlog_exam.php');
}
if (!$isTeacher && !$isAdminOrPrin) {
    riit_flash('error', 'Access restricted: Backlog Management is for Teachers (full control) and Admin/Principal (read-only).');
    riit_redirect('dashboard.php');
}

$canManage = $isTeacher;
$pdo = riit_db();
$actorName = (string) ($user['full_name'] ?? $user['username'] ?? 'Teacher');
$maxSem = riit_max_semester($pdo);
$FEE_PER_PAPER = 350;
$PLATFORM_FEE = 25;

// AJAX Student Lookup by Reg No or Roll No (with photo fallback + QR)
if (isset($_GET['action']) && $_GET['action'] === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string) ($_GET['reg'] ?? ''));
    if ($q === '') {
        echo json_encode(['ok' => false, 'error' => 'Please enter a Registration No or Roll No.']);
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
    if ($reg) {
        $docs = json_decode((string) ($reg['documents_json'] ?? '{}'), true);
        if (is_array($docs) && !empty($docs['profile_photo']['path'])) {
            $photoUrl = 'view_upload.php?type=doc&field=profile_photo&reg_id=' . (int) $reg['id'];
        }
    }
    if ($stu && !empty($stu['profile_photo'])) {
        $photoFallback = 'view_upload.php?type=student_photo&sid=' . (int) $stu['id'];
        if ($photoUrl === '') {
            $photoUrl = $photoFallback;
            $photoFallback = '';
        }
    }
    $rollNo = $stu ? (string) $stu['roll_no'] : (string) $reg['roll_no'];
    $permReg = $reg ? (string) ($reg['permanent_reg_no'] ?? '') : '';
    $stuName = $stu ? (string) $stu['full_name'] : (string) $reg['full_name'];
    $courseCode = strtoupper((string) ($stu['course_code'] ?? ($reg['course_code'] ?? 'BCA')));
    $semester = (int) ($stu['semester'] ?? ($reg['semester'] ?? 1));
    $qrUrl = $permReg !== ''
        ? 'qr.php?reg=' . urlencode($permReg) . '&sig=' . urlencode(substr(hash_hmac('sha256', $permReg . '|' . $rollNo, 'RIIT_QR_KEY_2026'), 0, 20))
        : '';

    echo json_encode([
        'ok' => true,
        'student_id' => $stu ? (int) $stu['id'] : 0,
        'user_id' => $reg ? (int) ($reg['user_id'] ?? 0) : 0,
        'student_name' => $stuName,
        'roll_no' => $rollNo,
        'permanent_reg_no' => $permReg,
        'course_code' => $courseCode,
        'semester' => $semester,
        'photo_url' => $photoUrl,
        'photo_fallback' => $photoFallback,
        'qr_url' => $qrUrl,
    ]);
    exit;
}

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_Backlog_Management.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Ref', 'Roll No', 'Reg No', 'Student Name', 'Course', 'Semester', 'Backlog Papers', 'Paper Count', 'Fee (INR)', 'Re-Exam Date', 'Payment', 'Status', 'Payment ID', 'Updated At']);
    foreach ($pdo->query('SELECT * FROM backlog_enrollments ORDER BY id DESC')->fetchAll() as $r) {
        $subs = json_decode((string) ($r['subjects_json'] ?? '[]'), true);
        fputcsv($out, [
            $r['enrollment_ref'], $r['roll_no'], $r['permanent_reg_no'], $r['student_name'],
            $r['course_code'], 'Sem ' . $r['semester'],
            is_array($subs) ? implode('; ', $subs) : '',
            $r['paper_count'], $r['fee_amount'], $r['re_exam_date'] ?: 'N/A',
            $r['payment_status'], $r['status'], $r['razorpay_payment_id'], $r['updated_at'],
        ]);
    }
    fclose($out);
    exit;
}

// Teacher-Only POST Handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        riit_flash('error', 'Access denied: only Teachers can manage backlog records.');
        riit_redirect('backlog_management.php');
    }
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please try again.');
        riit_redirect('backlog_management.php');
    }
    $act = (string) ($_POST['form_action'] ?? '');

    if ($act === 'sync_from_marksheets') {
        $rows = $pdo->query("SELECT * FROM semester_promotions WHERE action_type LIKE 'Backlog%' ORDER BY id DESC")->fetchAll();
        $added = 0;
        foreach ($rows as $p) {
            $roll = (string) $p['roll_no'];
            $sem = (int) $p['from_semester'];
            $chk = $pdo->prepare("SELECT id FROM backlog_enrollments WHERE LOWER(roll_no)=LOWER(?) AND semester=? AND status != 'Cleared' LIMIT 1");
            $chk->execute([$roll, $sem]);
            if ($chk->fetchColumn()) continue;

            $blArr = json_decode((string) ($p['backlog_subjects_json'] ?? '[]'), true);
            if (!is_array($blArr) || empty($blArr)) $blArr = ['Backlog Paper (Sem ' . $sem . ')'];
            $cnt = max(1, count($blArr));
            $fee = ($cnt * $FEE_PER_PAPER) + $PLATFORM_FEE;
            $ref = 'RIIT/BL/' . date('Y') . '/' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $uQ = $pdo->prepare('SELECT user_id FROM student_registrations WHERE LOWER(roll_no)=LOWER(?) LIMIT 1');
            $uQ->execute([$roll]);
            $uid = (int) ($uQ->fetchColumn() ?: 0);

            $pdo->prepare(
                'INSERT INTO backlog_enrollments (enrollment_ref, user_id, roll_no, permanent_reg_no, student_name, course_code, semester, subjects_json, paper_count, fee_amount, re_exam_date, payment_status, status, remarks, created_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $ref, $uid ?: null, $roll, (string) $p['permanent_reg_no'], (string) $p['student_name'],
                (string) $p['course_code'], $sem, json_encode($blArr, JSON_UNESCAPED_UNICODE), $cnt, $fee,
                (string) ($p['next_exam_date'] ?: date('Y-m-d', strtotime('+6 months'))),
                'Unpaid', 'Open', 'Synced from published backlog marksheet.', $actorName,
            ]);
            $added++;
        }
        riit_flash('success', "Backlog Sync complete: {$added} new backlog record(s) imported from marksheets.");
        riit_redirect('backlog_management.php');
    }

    if ($act === 'add_backlog') {
        $regInput = trim((string) ($_POST['reg_no'] ?? ''));
        $stuName = trim((string) ($_POST['student_name'] ?? ''));
        $rollNo = trim((string) ($_POST['roll_no'] ?? $regInput));
        $permReg = trim((string) ($_POST['permanent_reg_no'] ?? ''));
        $course = strtoupper(trim((string) ($_POST['course_code'] ?? 'BCA')));
        $sem = max(1, min($maxSem, (int) ($_POST['semester'] ?? 1)));
        $papersRaw = trim((string) ($_POST['papers'] ?? ''));
        $reDate = trim((string) ($_POST['re_exam_date'] ?? '')) ?: date('Y-m-d', strtotime('+6 months'));
        $remarks = trim((string) ($_POST['remarks'] ?? ''));
        $uid = (int) ($_POST['user_id'] ?? 0);

        $papers = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $papersRaw) ?: [])));
        if ($rollNo === '' || $stuName === '' || empty($papers)) {
            riit_flash('error', 'Please look up a valid student and enter at least one backlog paper.');
            riit_redirect('backlog_management.php');
        }
        $cnt = count($papers);
        $fee = ($cnt * $FEE_PER_PAPER) + $PLATFORM_FEE;
        $ref = 'RIIT/BL/' . date('Y') . '/' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));

        $pdo->prepare(
            'INSERT INTO backlog_enrollments (enrollment_ref, user_id, roll_no, permanent_reg_no, student_name, course_code, semester, subjects_json, paper_count, fee_amount, re_exam_date, payment_status, status, remarks, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $ref, $uid > 0 ? $uid : null, $rollNo, $permReg, $stuName, $course, $sem,
            json_encode($papers, JSON_UNESCAPED_UNICODE), $cnt, $fee, $reDate, 'Unpaid', 'Open', $remarks, $actorName,
        ]);
        riit_flash('success', "Backlog record {$ref} created for {$stuName} ({$cnt} paper(s), ₹{$fee}).");
        riit_redirect('backlog_management.php');
    }

    if ($act === 'update_status') {
        $bid = (int) ($_POST['backlog_id'] ?? 0);
        $newSt = (string) ($_POST['new_status'] ?? '');
        if (!in_array($newSt, ['Open', 'Enrolled', 'Cleared', 'Rejected'], true)) {
            riit_redirect('backlog_management.php');
        }
        $bq = $pdo->prepare('SELECT * FROM backlog_enrollments WHERE id=? LIMIT 1');
        $bq->execute([$bid]);
        $row = $bq->fetch();
        if ($row) {
            $pdo->prepare('UPDATE backlog_enrollments SET status=?, updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$newSt, $bid]);
            if ($newSt === 'Cleared') {
                $pdo->prepare(
                    'INSERT INTO semester_promotions (marksheet_id, roll_no, permanent_reg_no, student_name, course_code, from_semester, to_semester, result_status, action_type, next_exam_date, backlog_subjects_json, processed_by, notes)
                     VALUES (NULL,?,?,?,?,?,?,?,?,?,?,?,?)'
                )->execute([
                    $row['roll_no'], $row['permanent_reg_no'], $row['student_name'], $row['course_code'],
                    (int) $row['semester'], (int) $row['semester'], 'PASS', 'Backlog Cleared', '', '[]',
                    $actorName, "Backlog {$row['enrollment_ref']} marked Cleared by {$actorName}.",
                ]);
            }
            riit_flash('success', "Backlog {$row['enrollment_ref']} updated to {$newSt}.");
        }
        riit_redirect('backlog_management.php');
    }

    if ($act === 'delete_backlog') {
        $bid = (int) ($_POST['backlog_id'] ?? 0);
        $pdo->prepare('DELETE FROM backlog_enrollments WHERE id=?')->execute([$bid]);
        riit_flash('success', 'Backlog record removed.');
        riit_redirect('backlog_management.php');
    }
}

$records = $pdo->query('SELECT * FROM backlog_enrollments ORDER BY id DESC')->fetchAll();
$courses = $pdo->query("SELECT code, name FROM courses ORDER BY CASE UPPER(code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, code ASC")->fetchAll();

$kpiOpen = 0; $kpiEnrolled = 0; $kpiCleared = 0; $stuSet = [];
foreach ($records as $r) {
    $st = (string) $r['status'];
    if ($st === 'Open' || $st === 'Pending Payment') $kpiOpen++;
    elseif ($st === 'Enrolled') $kpiEnrolled++;
    elseif ($st === 'Cleared') $kpiCleared++;
    $stuSet[strtolower((string) $r['roll_no'])] = true;
}

riit_render_header(
    'Backlog Management',
    'backlog_management',
    $user,
    $canManage
        ? 'Teacher Control Console — Add, Track, Sync & Clear Student Backlogs (Exam Enrollment for Backlog)'
        : 'Read-Only Backlog & Re-Exam Enrollment Monitor'
);
?>
<style>
  .bl-wrap{display:flex;flex-direction:column;gap:14px;width:100%;max-width:100%;min-width:0;}
  .bl-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;}
  .bl-kpi{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:12px 15px;min-width:0;}
  .bl-kpi-l{font-size:0.71rem;color:#64748b;font-weight:600;}
  .bl-kpi-v{font-size:1.4rem;font-weight:800;color:#132625;margin-top:3px;}
  .bl-bar{background:#f4f8f7;border:1.5px solid #dce6e5;border-left:4px solid #205856;border-radius:10px;padding:10px 14px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;font-size:0.79rem;}
  .bl-btn{height:33px;padding:0 13px;border-radius:8px;border:0;background:#205856;color:#fff;font-family:inherit;font-size:0.76rem;font-weight:700;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px;}
  .bl-out{height:31px;padding:0 10px;border-radius:7px;border:1px solid #cbd5e1;background:#fff;color:#334155;font-family:inherit;font-size:0.74rem;font-weight:600;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:5px;}
  .bl-out:hover{border-color:#205856;color:#205856;background:#f4f8f7;}
  .bl-pill{display:inline-flex;padding:2px 8px;border-radius:999px;font-size:0.65rem;font-weight:700;}
  .bl-open{background:#fee2e2;color:#991b1b;}
  .bl-enr{background:#dbeafe;color:#1e40af;}
  .bl-clr{background:#dcfce7;color:#166534;}
  .bl-rej{background:#f1f5f9;color:#475569;}
  .xl-win{border:1.5px solid #9ca3af;border-radius:8px;overflow:hidden;background:#fff;max-width:100%;}
  .xl-bar{background:#205856;color:#fff;padding:7px 12px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;font-size:0.78rem;font-weight:700;}
  .xl-tools{background:#f3f4f6;border-bottom:1px solid #cbd5e1;padding:6px 10px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;}
  .xl-tools input,.xl-tools select{height:28px;border:1px solid #cbd5e1;border-radius:4px;padding:0 8px;font-size:0.74rem;background:#fff;}
  .xl-fxbar{display:flex;border-bottom:1px solid #cbd5e1;background:#fff;font-size:0.72rem;}
  .xl-ref{width:76px;border-right:1px solid #cbd5e1;background:#f8fafc;font-weight:700;display:flex;align-items:center;justify-content:center;}
  .xl-fx{width:28px;border-right:1px solid #cbd5e1;color:#205856;font-style:italic;font-weight:800;display:flex;align-items:center;justify-content:center;}
  .xl-fv{flex:1;padding:4px 10px;font-family:Consolas,monospace;color:#334155;}
  .xl-sc{width:100%;overflow-x:auto;max-height:430px;overflow-y:auto;}
  table.xl-t{width:100%;min-width:960px;border-collapse:collapse;font-size:0.73rem;}
  table.xl-t th,table.xl-t td{border:1px solid #d0d7de;padding:6px;vertical-align:middle;}
  table.xl-t thead tr.ch th{background:#e5e7eb;font-size:0.65rem;font-weight:700;text-align:center;position:sticky;top:0;z-index:3;}
  table.xl-t thead tr.lh th{background:#f8fafc;font-size:0.66rem;font-weight:800;color:#163d3b;border-bottom:2px solid #205856;text-align:center;position:sticky;top:20px;z-index:2;}
  table.xl-t td.rn{width:30px;text-align:center;background:#e5e7eb;font-weight:700;font-size:0.66rem;color:#475569;}
  .bl-ov{position:fixed;inset:0;z-index:9999;background:rgba(15,38,37,0.58);backdrop-filter:blur(4px);display:none;align-items:center;justify-content:center;padding:16px;}
  .bl-ov.is-open{display:flex;}
  .bl-mod{width:100%;max-width:560px;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 24px 60px rgba(15,38,37,0.28);max-height:92vh;display:flex;flex-direction:column;}
  .bl-mhd{background:#205856;color:#fff;padding:12px 18px;display:flex;justify-content:space-between;align-items:center;font-weight:700;font-size:0.9rem;}
  .bl-mbd{padding:14px 18px;display:grid;grid-template-columns:1fr 1fr;gap:10px;overflow-y:auto;}
  .bl-f{display:flex;flex-direction:column;gap:4px;font-size:0.72rem;font-weight:700;color:#334155;}
  .bl-f.full{grid-column:1/-1;}
  .bl-f input,.bl-f select,.bl-f textarea{border:1px solid #cbd5e1;border-radius:8px;padding:7px 9px;font-family:inherit;font-size:0.78rem;}
  .bl-mft{padding:11px 18px;background:#f8fafc;border-top:1px solid #e2e8f0;display:flex;justify-content:flex-end;gap:8px;}
  .bl-id{display:none;grid-column:1/-1;align-items:center;gap:10px;background:#eef3f2;border:1px solid #cbd5e1;border-radius:10px;padding:8px 10px;}
  .bl-id.is-on{display:flex;}
  .bl-ph{width:46px;height:46px;border-radius:10px;background:#205856;color:#c8f57b;font-weight:800;display:flex;align-items:center;justify-content:center;overflow:hidden;flex-shrink:0;}
  .bl-ph img{width:100%;height:100%;object-fit:cover;display:block;}
  @media(max-width:900px){.bl-kpis{grid-template-columns:repeat(2,1fr);}}
  @media(max-width:540px){.bl-mbd{grid-template-columns:1fr;}}
</style>

<div class="bl-wrap">
  <div class="bl-bar">
    <div>
      <strong style="color:#205856;">Backlog Fee Rule:</strong>
      <strong>&#8377;<?= e((string) $FEE_PER_PAPER) ?></strong> / paper + <strong>&#8377;<?= e((string) $PLATFORM_FEE) ?></strong> Razorpay charge &bull; Students enroll via <strong>Exam Enrollment for Backlog</strong>.
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a href="backlog_management.php?export=csv" class="bl-out">&#8681; Export CSV</a>
      <?php if ($canManage): ?>
        <form method="post" action="backlog_management.php" style="display:inline;">
          <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="sync_from_marksheets">
          <button type="submit" class="bl-out">&#8635; Sync from Marksheets</button>
        </form>
        <button type="button" id="blOpenAdd" class="bl-btn">+ Add Backlog Record</button>
      <?php endif; ?>
    </div>
  </div>

  <section class="bl-kpis">
    <article class="bl-kpi"><div class="bl-kpi-l">Open / Pending Backlogs</div><div class="bl-kpi-v" style="color:#b91c1c;"><?= e((string) $kpiOpen) ?></div></article>
    <article class="bl-kpi"><div class="bl-kpi-l">Enrolled (Paid Re-Exam)</div><div class="bl-kpi-v" style="color:#1e40af;"><?= e((string) $kpiEnrolled) ?></div></article>
    <article class="bl-kpi"><div class="bl-kpi-l">Cleared Papers</div><div class="bl-kpi-v" style="color:#15803d;"><?= e((string) $kpiCleared) ?></div></article>
    <article class="bl-kpi"><div class="bl-kpi-l">Students Affected</div><div class="bl-kpi-v"><?= e((string) count($stuSet)) ?></div></article>
  </section>

  <section class="xl-win">
    <div class="xl-bar">
      <span>&#128203; Backlog Management Ledger (Excel View)</span>
      <span style="font-size:0.69rem;opacity:0.9;">Synced with Student Exam Enrollment for Backlog</span>
    </div>
    <div class="xl-tools">
      <input type="text" id="blSearch" placeholder="Search Name / Roll / Reg / Ref / Paper..." style="flex:1;min-width:200px;">
      <select id="blCourse">
        <option value="">All Courses</option>
        <?php foreach ($courses as $c): ?><option value="<?= e(strtoupper((string) $c['code'])) ?>"><?= e($c['code']) ?></option><?php endforeach; ?>
      </select>
      <select id="blStatus">
        <option value="">All Status</option>
        <option value="Open">Open</option>
        <option value="Pending Payment">Pending Payment</option>
        <option value="Enrolled">Enrolled (Paid)</option>
        <option value="Cleared">Cleared</option>
        <option value="Rejected">Rejected</option>
      </select>
    </div>
    <div class="xl-fxbar">
      <div class="xl-ref">A1:I<?= e((string) max(2, count($records) + 1)) ?></div>
      <div class="xl-fx">fx</div>
      <div class="xl-fv" id="blFx">=COUNTA(B2:B<?= e((string) max(2, count($records) + 1)) ?>) &rarr; <?= e((string) count($records)) ?> record(s)</div>
    </div>
    <div class="xl-sc">
      <table class="xl-t">
        <thead>
          <tr class="ch"><th class="rn"></th><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th><th>G</th><th>H</th><th>I</th></tr>
          <tr class="lh"><th class="rn">1</th><th>Ref / Date</th><th>Student / Roll</th><th>Course / Sem</th><th>Backlog Papers</th><th>Fee (&#8377;)</th><th>Re-Exam Date</th><th>Payment</th><th>Status</th><th>Teacher Control</th></tr>
        </thead>
        <tbody>
          <?php if (empty($records)): ?>
            <tr><td class="rn">2</td><td colspan="9" style="text-align:center;padding:24px;color:#64748b;">No backlog records yet. Click <strong>Sync from Marksheets</strong> or <strong>+ Add Backlog Record</strong>.</td></tr>
          <?php else: $rn = 2; foreach ($records as $r):
            $subs = json_decode((string) ($r['subjects_json'] ?? '[]'), true) ?: [];
            $st = (string) $r['status'];
            $pCls = $st === 'Cleared' ? 'bl-clr' : ($st === 'Enrolled' ? 'bl-enr' : ($st === 'Rejected' ? 'bl-rej' : 'bl-open'));
            $blob = strtolower($r['enrollment_ref'] . ' ' . $r['student_name'] . ' ' . $r['roll_no'] . ' ' . $r['permanent_reg_no'] . ' ' . implode(' ', $subs));
          ?>
            <tr class="js-bl-row" data-search="<?= e($blob) ?>" data-course="<?= e(strtoupper((string) $r['course_code'])) ?>" data-status="<?= e($st) ?>">
              <td class="rn"><?= e((string) $rn++) ?></td>
              <td style="white-space:nowrap;"><strong><?= e($r['enrollment_ref']) ?></strong><div style="font-size:0.63rem;color:#64748b;"><?= e(substr((string) $r['created_at'], 0, 10)) ?></div></td>
              <td><strong><?= e($r['student_name']) ?></strong><div style="font-size:0.63rem;color:#64748b;"><?= e($r['roll_no']) ?><?= $r['permanent_reg_no'] ? ' &bull; ' . e($r['permanent_reg_no']) : '' ?></div></td>
              <td style="text-align:center;"><strong><?= e($r['course_code']) ?></strong><div>Sem <?= e((string) $r['semester']) ?></div></td>
              <td style="font-size:0.69rem;"><?= e(implode(', ', $subs)) ?></td>
              <td style="text-align:right;font-weight:700;">&#8377;<?= e(number_format((float) $r['fee_amount'], 0)) ?></td>
              <td style="text-align:center;color:#991b1b;font-weight:700;"><?= e($r['re_exam_date'] ?: '—') ?></td>
              <td style="text-align:center;"><span class="bl-pill <?= $r['payment_status'] === 'Paid' ? 'bl-clr' : 'bl-open' ?>"><?= e($r['payment_status']) ?></span><?php if (!empty($r['razorpay_payment_id'])): ?><div style="font-size:0.59rem;color:#64748b;"><?= e($r['razorpay_payment_id']) ?></div><?php endif; ?></td>
              <td style="text-align:center;"><span class="bl-pill <?= e($pCls) ?>"><?= e($st) ?></span></td>
              <td style="text-align:right;white-space:nowrap;">
                <?php if ($canManage): ?>
                  <form method="post" action="backlog_management.php" style="display:inline;">
                    <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="update_status"><input type="hidden" name="backlog_id" value="<?= e((string) $r['id']) ?>">
                    <select name="new_status" onchange="this.form.submit()" style="height:24px;border:1px solid #cbd5e1;border-radius:4px;font-size:0.65rem;">
                      <option value="">Set..</option>
                      <?php foreach (['Open', 'Enrolled', 'Cleared', 'Rejected'] as $opt): ?><option value="<?= e($opt) ?>"><?= e($opt) ?></option><?php endforeach; ?>
                    </select>
                  </form>
                  <form method="post" action="backlog_management.php" style="display:inline;" onsubmit="return confirm('Delete this backlog record?');">
                    <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="delete_backlog"><input type="hidden" name="backlog_id" value="<?= e((string) $r['id']) ?>">
                    <button type="submit" class="bl-out" style="height:24px;padding:0 6px;font-size:0.64rem;color:#b91c1c;">Del</button>
                  </form>
                <?php else: ?><span style="font-size:0.65rem;color:#64748b;">Read-only</span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<?php if ($canManage): ?>
  <div id="blAddModal" class="bl-ov" role="dialog" aria-modal="true">
    <form class="bl-mod" method="post" action="backlog_management.php">
      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="add_backlog">
      <input type="hidden" name="user_id" id="blUid" value="0">
      <input type="hidden" name="permanent_reg_no" id="blPerm" value="">
      <div class="bl-mhd">
        <span>+ Add Backlog Record (Reg No Auto-Fetch)</span>
        <button type="button" id="blCloseAdd" style="background:none;border:0;color:#fff;font-size:1.25rem;cursor:pointer;">&times;</button>
      </div>
      <div class="bl-mbd">
        <label class="bl-f full">Registration No or Roll No
          <div style="display:flex;gap:7px;">
            <input type="text" name="reg_no" id="blRegInp" placeholder="e.g. RIIT/REG/2026/00001 or 21124410010" style="flex:1;" required>
            <button type="button" id="blFetchBtn" class="bl-btn">Fetch</button>
          </div>
          <span id="blFetchMsg" style="font-size:0.67rem;color:#64748b;font-weight:500;"></span>
        </label>
        <div id="blIdCard" class="bl-id">
          <div class="bl-ph"><span id="blPhFb">?</span><img id="blPhImg" src="" alt="" style="display:none;"></div>
          <div id="blIdMeta" style="font-size:0.74rem;line-height:1.4;color:#0f172a;flex:1;"></div>
        </div>
        <label class="bl-f">Student Name<input type="text" name="student_name" id="blName" required></label>
        <label class="bl-f">Roll No<input type="text" name="roll_no" id="blRoll" required></label>
        <label class="bl-f">Course
          <select name="course_code" id="blCrs">
            <?php foreach ($courses as $c): ?><option value="<?= e(strtoupper((string) $c['code'])) ?>"><?= e($c['code']) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label class="bl-f">Semester
          <select name="semester" id="blSem">
            <?php for ($s = 1; $s <= $maxSem; $s++): ?><option value="<?= e((string) $s) ?>">Semester <?= e((string) $s) ?></option><?php endfor; ?>
          </select>
        </label>
        <label class="bl-f full">Backlog Papers (comma or new-line separated)
          <textarea name="papers" id="blPapers" rows="2" placeholder="e.g. BCA-301 Data Structures, BCA-302 DBMS" required></textarea>
        </label>
        <label class="bl-f">6-Month Re-Exam Date<input type="date" name="re_exam_date" value="<?= e(date('Y-m-d', strtotime('+6 months'))) ?>"></label>
        <label class="bl-f">Remarks<input type="text" name="remarks" placeholder="Optional note"></label>
      </div>
      <div class="bl-mft">
        <button type="button" id="blCancelAdd" class="bl-out">Cancel</button>
        <button type="submit" class="bl-btn">Save Backlog Record</button>
      </div>
    </form>
  </div>
<?php endif; ?>

<script>
(function(){
  var q=document.getElementById('blSearch'), c=document.getElementById('blCourse'), st=document.getElementById('blStatus');
  function filter(){
    var qv=(q.value||'').trim().toLowerCase(), cv=c.value, sv=st.value, vis=0;
    document.querySelectorAll('.js-bl-row').forEach(function(tr){
      var ok=(!qv||(tr.getAttribute('data-search')||'').indexOf(qv)!==-1)&&(!cv||tr.getAttribute('data-course')===cv)&&(!sv||tr.getAttribute('data-status')===sv);
      tr.style.display=ok?'':'none'; if(ok) vis++;
    });
    document.getElementById('blFx').textContent='=COUNTA(B2:B'+(vis+1)+') → '+vis+' record(s)';
  }
  [q,c,st].forEach(function(el){ if(el) el.addEventListener(el.tagName==='INPUT'?'input':'change',filter); });

  var ov=document.getElementById('blAddModal'), op=document.getElementById('blOpenAdd'), cl=document.getElementById('blCloseAdd'), ca=document.getElementById('blCancelAdd');
  if(op&&ov) op.addEventListener('click',function(){ov.classList.add('is-open');});
  if(cl&&ov) cl.addEventListener('click',function(){ov.classList.remove('is-open');});
  if(ca&&ov) ca.addEventListener('click',function(){ov.classList.remove('is-open');});
  if(ov) ov.addEventListener('click',function(e){if(e.target===ov) ov.classList.remove('is-open');});

  var fb=document.getElementById('blFetchBtn');
  if(fb){
    fb.addEventListener('click',function(){
      var reg=(document.getElementById('blRegInp').value||'').trim();
      var msg=document.getElementById('blFetchMsg');
      if(!reg){ msg.textContent='Enter a Reg No or Roll No.'; return; }
      msg.textContent='Looking up...';
      fetch('backlog_management.php?action=lookup&reg='+encodeURIComponent(reg))
        .then(function(r){return r.json();})
        .then(function(d){
          if(!d.ok){ msg.textContent=d.error||'Not found'; msg.style.color='#b91c1c'; return; }
          msg.textContent='Student fetched: '+d.student_name; msg.style.color='#15803d';
          document.getElementById('blUid').value=d.user_id||0;
          document.getElementById('blPerm').value=d.permanent_reg_no||'';
          document.getElementById('blName').value=d.student_name||'';
          document.getElementById('blRoll').value=d.roll_no||'';
          document.getElementById('blCrs').value=d.course_code||'BCA';
          document.getElementById('blSem').value=String(d.semester||1);
          document.getElementById('blIdCard').classList.add('is-on');
          document.getElementById('blIdMeta').innerHTML='<strong>'+d.student_name+'</strong><br>'+d.roll_no+' &bull; '+d.course_code+' Sem '+d.semester;
          var pi=document.getElementById('blPhImg'), pf=document.getElementById('blPhFb');
          pf.textContent=(d.student_name||'?').charAt(0).toUpperCase();
          pi.onerror=function(){
            if(d.photo_fallback && !pi.dataset.fb){ pi.dataset.fb='1'; pi.src=d.photo_fallback+'&t='+Date.now(); return; }
            pi.style.display='none'; pf.style.display='inline';
          };
          if(d.photo_url){ delete pi.dataset.fb; pi.src=d.photo_url+'&t='+Date.now(); pi.style.display='block'; pf.style.display='none'; }
          else { pi.style.display='none'; pf.style.display='inline'; }
        }).catch(function(){ msg.textContent='Lookup failed.'; msg.style.color='#b91c1c'; });
    });
  }
})();
</script>
<?php riit_render_footer();
