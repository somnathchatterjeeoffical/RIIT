<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$isTeacher = riit_is_teacher($user);
$isAdminOrPrin = riit_is_admin($user) || riit_is_principal($user);

// STRICT RBAC: Student & Guardian cannot access Semester Management
if (!$isTeacher && !$isAdminOrPrin) {
    riit_flash('error', 'Access restricted: Semester Management is available to Teachers (full control) and Admin/Principal (read-only).');
    riit_redirect('dashboard.php');
}

$canManage = $isTeacher;
$pdo = riit_db();
$actorName = (string) ($user['full_name'] ?? $user['username'] ?? 'Teacher');
$maxSem = riit_max_semester($pdo);

// CSV Export (Teacher, Admin, Principal)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_Semester_Management_Log.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Log ID', 'Student Name', 'Roll No', 'Reg No', 'Course', 'From Sem', 'To Sem', 'Result', 'Action', '6-Mo Re-Exam Date', 'Backlog Papers', 'Processed By', 'Notes', 'Updated At']);
    foreach ($pdo->query('SELECT * FROM semester_promotions ORDER BY id DESC')->fetchAll() as $r) {
        $bl = json_decode((string) ($r['backlog_subjects_json'] ?? '[]'), true);
        fputcsv($out, [
            $r['id'], $r['student_name'], $r['roll_no'], $r['permanent_reg_no'], $r['course_code'],
            'Sem ' . $r['from_semester'], 'Sem ' . $r['to_semester'], $r['result_status'],
            $r['action_type'], $r['next_exam_date'] ?: 'N/A',
            is_array($bl) ? implode('; ', $bl) : '',
            $r['processed_by'], $r['notes'], $r['updated_at'],
        ]);
    }
    fclose($out);
    exit;
}

// TEACHER-ONLY POST Actions (Sync All Published Marksheets, Manual Promote +1, Hold 6-Mo Re-Exam, Reset Sem)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        riit_flash('error', 'Access denied: only Teachers can modify semester progression.');
        riit_redirect('semester_management.php');
    }
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please try again.');
        riit_redirect('semester_management.php');
    }
    $action = (string) ($_POST['form_action'] ?? '');

    if ($action === 'sync_all') {
        $ids = $pdo->query("SELECT id FROM marksheets WHERE status='Published' ORDER BY semester ASC, id ASC")->fetchAll(PDO::FETCH_COLUMN);
        $promoted = 0; $held = 0; $grad = 0;
        foreach ($ids as $mid) {
            $res = riit_process_semester_progression($pdo, (int) $mid, $actorName);
            if ($res === null) continue;
            if ($res['action_type'] === 'Promoted') $promoted++;
            elseif ($res['action_type'] === 'Graduated') $grad++;
            else $held++;
        }
        riit_flash('success', "Dynamic Sync complete: {$promoted} promoted, {$held} backlog (6-month re-exam), {$grad} graduated.");
        riit_redirect('semester_management.php');
    }

    // TEACHER-ONLY: Add New Semester
    if ($action === 'add_semester') {
        $semNo = (int) ($_POST['sem_number'] ?? 0);
        $cCodeNew = strtoupper(trim((string) ($_POST['course_code'] ?? 'ALL')));
        if ($cCodeNew === '') $cCodeNew = 'ALL';
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '' && $semNo >= 1) $title = "Semester {$semNo}";
        $sessionTxt = trim((string) ($_POST['academic_session'] ?? ''));
        $startDate = trim((string) ($_POST['start_date'] ?? ''));
        $endDate = trim((string) ($_POST['end_date'] ?? ''));
        $statusTxt = (string) ($_POST['status'] ?? 'Active');
        if (!in_array($statusTxt, ['Active', 'Upcoming', 'Completed', 'Archived'], true)) {
            $statusTxt = 'Active';
        }
        $notesTxt = trim((string) ($_POST['notes'] ?? ''));

        if ($semNo < 1 || $semNo > 16) {
            riit_flash('error', 'Semester number must be between 1 and 16.');
            riit_redirect('semester_management.php');
        }
        if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
            riit_flash('error', 'End date cannot be earlier than start date.');
            riit_redirect('semester_management.php');
        }

        try {
            $dup = $pdo->prepare('SELECT id FROM semesters WHERE UPPER(course_code) = UPPER(?) AND sem_number = ? LIMIT 1');
            $dup->execute([$cCodeNew, $semNo]);
            if ($dup->fetchColumn()) {
                riit_flash('error', "Semester {$semNo} already exists for {$cCodeNew}.");
                riit_redirect('semester_management.php');
            }
            $pdo->prepare(
                'INSERT INTO semesters (course_code, sem_number, title, academic_session, start_date, end_date, status, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$cCodeNew, $semNo, $title, $sessionTxt, $startDate, $endDate, $statusTxt, $notesTxt, $actorName]);

            if ($cCodeNew === 'ALL') {
                $pdo->prepare('UPDATE courses SET total_semesters = MAX(total_semesters, ?), duration_years = MAX(duration_years, ?) WHERE UPPER(code) IN (\'BCA\', \'BBA\')')
                    ->execute([$semNo, (int) ceil($semNo / 2)]);
            } else {
                $pdo->prepare('UPDATE courses SET total_semesters = MAX(total_semesters, ?), duration_years = MAX(duration_years, ?) WHERE UPPER(code) = UPPER(?)')
                    ->execute([$semNo, (int) ceil($semNo / 2), $cCodeNew]);
            }
            riit_flash('success', "New semester added: {$title} (Sem {$semNo} • {$cCodeNew}) by {$actorName}.");
        } catch (Throwable $e) {
            riit_flash('error', 'Could not add new semester. Please check the fields and try again.');
        }
        riit_redirect('semester_management.php');
    }

    // TEACHER-ONLY: Update Semester Status
    if ($action === 'update_sem_status') {
        $semId = (int) ($_POST['sem_id'] ?? 0);
        $newStatus = (string) ($_POST['new_status'] ?? 'Active');
        if (!in_array($newStatus, ['Active', 'Upcoming', 'Completed', 'Archived'], true)) {
            $newStatus = 'Active';
        }
        $pdo->prepare('UPDATE semesters SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$newStatus, $semId]);
        riit_flash('success', "Semester status updated to {$newStatus}.");
        riit_redirect('semester_management.php');
    }

    // TEACHER-ONLY: Delete Custom Semester (Sem > 8 only, and only if empty)
    if ($action === 'delete_semester') {
        $semId = (int) ($_POST['sem_id'] ?? 0);
        $sq = $pdo->prepare('SELECT * FROM semesters WHERE id = ? LIMIT 1');
        $sq->execute([$semId]);
        $sr = $sq->fetch();
        if (!$sr) {
            riit_flash('error', 'Semester record not found.');
            riit_redirect('semester_management.php');
        }
        $sn = (int) $sr['sem_number'];
        if ($sn <= 8) {
            riit_flash('error', 'Core NEP Semesters 1–8 cannot be deleted. You can update their status instead.');
            riit_redirect('semester_management.php');
        }
        $stuCntQ = $pdo->prepare("SELECT COUNT(*) FROM students WHERE semester = ? AND status = 'Active'");
        $stuCntQ->execute([$sn]);
        if ((int) $stuCntQ->fetchColumn() > 0) {
            riit_flash('error', "Cannot delete Semester {$sn}: active students are currently assigned to it.");
            riit_redirect('semester_management.php');
        }
        $pdo->prepare('DELETE FROM semesters WHERE id = ?')->execute([$semId]);
        riit_flash('success', "Deleted custom semester: {$sr['title']} (Sem {$sn}).");
        riit_redirect('semester_management.php');
    }

    $stuId = (int) ($_POST['student_id'] ?? 0);
    $stQ = $pdo->prepare('SELECT s.*, c.code AS course_code FROM students s LEFT JOIN courses c ON c.id = s.course_id WHERE s.id = ? LIMIT 1');
    $stQ->execute([$stuId]);
    $stu = $stQ->fetch();
    if (!$stu) {
        riit_flash('error', 'Student record not found.');
        riit_redirect('semester_management.php');
    }
    $stuCourseCode = strtoupper((string) ($stu['course_code'] ?? 'BCA'));
    $stuMaxSem = riit_max_semester($pdo, $stuCourseCode);
    $curSem = max(1, min($stuMaxSem, (int) ($stu['semester'] ?? 1)));
    $rollNo = (string) $stu['roll_no'];
    $stuName = (string) $stu['full_name'];
    $cCode = $stuCourseCode;
    $permQ = $pdo->prepare('SELECT permanent_reg_no FROM student_registrations WHERE LOWER(roll_no)=LOWER(?) LIMIT 1');
    $permQ->execute([$rollNo]);
    $permReg = (string) ($permQ->fetchColumn() ?: '');

    if ($action === 'promote') {
        $toSem = min($stuMaxSem, $curSem + 1);
        $actType = ($curSem >= $stuMaxSem) ? 'Graduated' : 'Promoted';
        $note = $actType === 'Graduated'
            ? "Manually marked Graduated (Final Sem {$stuMaxSem} complete)."
            : "Manually promoted Sem {$curSem} → Sem {$toSem} by {$actorName}.";
        $pdo->prepare('UPDATE students SET semester = ? WHERE id = ?')->execute([$toSem, $stuId]);
        $pdo->prepare('UPDATE student_registrations SET semester = ?, updated_at = CURRENT_TIMESTAMP WHERE LOWER(roll_no) = LOWER(?)')->execute([$toSem, $rollNo]);
        $pdo->prepare(
            'INSERT INTO semester_promotions (marksheet_id, roll_no, permanent_reg_no, student_name, course_code, from_semester, to_semester, result_status, action_type, next_exam_date, backlog_subjects_json, processed_by, notes)
             VALUES (NULL,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([$rollNo, $permReg, $stuName, $cCode, $curSem, $toSem, 'PASS', $actType, '', '[]', $actorName, $note]);
        riit_flash('success', "{$stuName}: {$note}");
        riit_redirect('semester_management.php');
    }

    if ($action === 'hold_backlog') {
        $due = date('Y-m-d', strtotime('+6 months'));
        $note = "Held in Sem {$curSem} for 6-month backlog re-exam (Due: {$due}) by {$actorName}.";
        $pdo->prepare(
            'INSERT INTO semester_promotions (marksheet_id, roll_no, permanent_reg_no, student_name, course_code, from_semester, to_semester, result_status, action_type, next_exam_date, backlog_subjects_json, processed_by, notes)
             VALUES (NULL,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([$rollNo, $permReg, $stuName, $cCode, $curSem, $curSem, 'BACKLOG', 'Backlog - 6 Month Re-Exam', $due, '[]', $actorName, $note]);
        riit_flash('success', "{$stuName}: {$note}");
        riit_redirect('semester_management.php');
    }

    if ($action === 'set_sem') {
        $targetSem = max(1, min($stuMaxSem, (int) ($_POST['target_sem'] ?? $curSem)));
        $note = "Manual semester set: Sem {$curSem} → Sem {$targetSem} by {$actorName}.";
        $pdo->prepare('UPDATE students SET semester = ? WHERE id = ?')->execute([$targetSem, $stuId]);
        $pdo->prepare('UPDATE student_registrations SET semester = ?, updated_at = CURRENT_TIMESTAMP WHERE LOWER(roll_no) = LOWER(?)')->execute([$targetSem, $rollNo]);
        $pdo->prepare(
            'INSERT INTO semester_promotions (marksheet_id, roll_no, permanent_reg_no, student_name, course_code, from_semester, to_semester, result_status, action_type, next_exam_date, backlog_subjects_json, processed_by, notes)
             VALUES (NULL,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([$rollNo, $permReg, $stuName, $cCode, $curSem, $targetSem, 'PASS', 'Manual Set', '', '[]', $actorName, $note]);
        riit_flash('success', "{$stuName}: {$note}");
        riit_redirect('semester_management.php');
    }
}

$courses = $pdo->query("SELECT id, code, name FROM courses ORDER BY CASE UPPER(code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, code ASC")->fetchAll();
$students = $pdo->query(
    "SELECT s.id, s.roll_no, s.full_name, s.semester, s.status, c.code AS course_code,
            (SELECT permanent_reg_no FROM student_registrations r WHERE LOWER(r.roll_no) = LOWER(s.roll_no) LIMIT 1) AS perm_reg_no
     FROM students s
     LEFT JOIN courses c ON c.id = s.course_id
     WHERE s.status = 'Active'
     ORDER BY s.semester ASC, s.roll_no ASC"
)->fetchAll();

// Map latest published marksheet & latest promotion record per roll_no
$latestMs = [];
foreach ($pdo->query("SELECT * FROM marksheets WHERE status='Published' ORDER BY semester DESC, id DESC")->fetchAll() as $m) {
    $k = strtolower((string) $m['roll_no']);
    if (!isset($latestMs[$k])) $latestMs[$k] = $m;
}

$latestPromo = [];
$promoLogs = $pdo->query('SELECT * FROM semester_promotions ORDER BY id DESC LIMIT 100')->fetchAll();
foreach ($promoLogs as $pl) {
    $k = strtolower((string) $pl['roll_no']);
    if (!isset($latestPromo[$k])) $latestPromo[$k] = $pl;
}

$semDirectory = $pdo->query('SELECT * FROM semesters ORDER BY sem_number ASC, course_code ASC')->fetchAll();
$semCounts = array_fill(1, $maxSem, 0);
$kpiPromoted = 0; $kpiBacklog = 0; $kpiGrad = 0;
foreach ($students as $st) {
    $sm = max(1, min($maxSem, (int) ($st['semester'] ?? 1)));
    $semCounts[$sm]++;
    $rk = strtolower((string) $st['roll_no']);
    $lp = $latestPromo[$rk] ?? null;
    if ($lp) {
        if ($lp['action_type'] === 'Promoted') $kpiPromoted++;
        elseif ($lp['action_type'] === 'Graduated') $kpiGrad++;
        elseif (str_contains((string) $lp['action_type'], 'Backlog')) $kpiBacklog++;
    }
}
$kpiTotal = count($students);

riit_render_header(
    'Semester Management',
    'semester_management',
    $user,
    $canManage
        ? 'Dynamic Auto-Promotion on Marksheet Publish (PASS → Next Sem • BACKLOG/FAIL → Held 6-Month Re-Exam)'
        : 'Read-Only Semester Progression & Backlog Re-Exam Monitor'
);
?>
<style>
  .sm-wrap { display: flex; flex-direction: column; gap: 14px; }
  .sm-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
  .sm-kpi { background: #fff; border: 1px solid #e5e7eb; border-radius: 11px; padding: 12px 15px; }
  .sm-kpi-lbl { font-size: 0.71rem; color: #64748b; font-weight: 600; }
  .sm-kpi-val { font-size: 1.4rem; font-weight: 800; color: #0f172a; margin-top: 3px; }
  .sm-rule-bar {
    background: #f4f8f7; border: 1.5px solid #dce6e5; border-left: 4px solid #205856;
    border-radius: 10px; padding: 10px 14px; display: flex; justify-content: space-between;
    align-items: center; gap: 12px; flex-wrap: wrap; font-size: 0.79rem; color: #334155;
  }
  .sm-sem-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(92px, 1fr)); gap: 7px; }
  .sm-modal-ov {
    position: fixed; inset: 0; z-index: 9999; background: rgba(15, 38, 37, 0.58);
    backdrop-filter: blur(4px); display: none; align-items: center; justify-content: center; padding: 16px;
  }
  .sm-modal-ov.is-open { display: flex; }
  .sm-modal {
    width: 100%; max-width: 520px; background: #fff; border-radius: 16px;
    border: 1px solid #d5e2df; box-shadow: 0 24px 60px rgba(15, 38, 37, 0.28); overflow: hidden;
  }
  .sm-modal-hd {
    background: #205856; color: #fff; padding: 13px 18px; display: flex;
    justify-content: space-between; align-items: center; font-weight: 700; font-size: 0.92rem;
  }
  .sm-modal-bd { padding: 16px 18px; display: grid; grid-template-columns: 1fr 1fr; gap: 11px; }
  .sm-f { display: flex; flex-direction: column; gap: 4px; font-size: 0.72rem; font-weight: 700; color: #334155; }
  .sm-f.full { grid-column: 1 / -1; }
  .sm-f input, .sm-f select, .sm-f textarea {
    border: 1px solid #cbd5e1; border-radius: 8px; padding: 7px 10px; font-family: inherit; font-size: 0.78rem;
  }
  .sm-f input:focus, .sm-f select:focus, .sm-f textarea:focus { outline: 0; border-color: #205856; }
  .sm-modal-ft { padding: 12px 18px; background: #f8fafc; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 8px; }
  @media (max-width: 540px) { .sm-modal-bd { grid-template-columns: 1fr; } }
  .sm-sem-box {
    background: #fff; border: 1px solid #e5e7eb; border-radius: 9px; padding: 8px 6px;
    text-align: center;
  }
  .sm-sem-box .lbl { font-size: 0.65rem; font-weight: 700; color: #64748b; text-transform: uppercase; }
  .sm-sem-box .num { font-size: 1.25rem; font-weight: 800; color: #205856; line-height: 1.2; }
  .sm-btn {
    height: 33px; padding: 0 13px; border-radius: 8px; border: 0; background: #205856; color: #fff;
    font-family: inherit; font-size: 0.76rem; font-weight: 700; cursor: pointer; text-decoration: none;
    display: inline-flex; align-items: center; gap: 6px;
  }
  .sm-btn-out {
    height: 31px; padding: 0 10px; border-radius: 7px; border: 1px solid #cbd5e1; background: #fff;
    color: #334155; font-family: inherit; font-size: 0.74rem; font-weight: 600; cursor: pointer;
    text-decoration: none; display: inline-flex; align-items: center; gap: 5px;
  }
  .sm-btn-out:hover { border-color: #205856; color: #205856; background: #f4f8f7; }
  .sm-pill { display: inline-flex; padding: 2px 8px; border-radius: 999px; font-size: 0.66rem; font-weight: 700; }
  .sm-ok { background: #dcfce7; color: #166534; }
  .sm-warn { background: #fef3c7; color: #92400e; }
  .sm-red { background: #fee2e2; color: #991b1b; }
  .sm-blue { background: #dbeafe; color: #1e40af; }
  .xl-win { border: 1.5px solid #9ca3af; border-radius: 8px; overflow: hidden; background: #fff; }
  .xl-bar { background: #205856; color: #fff; padding: 6px 12px; display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 0.78rem; font-weight: 700; }
  .xl-tools { background: #f3f4f6; border-bottom: 1px solid #cbd5e1; padding: 6px 10px; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  .xl-tools input, .xl-tools select { height: 28px; border: 1px solid #cbd5e1; border-radius: 4px; padding: 0 8px; font-size: 0.74rem; background: #fff; }
  .xl-fxbar { display: flex; border-bottom: 1px solid #cbd5e1; background: #fff; font-size: 0.72rem; }
  .xl-ref { width: 72px; border-right: 1px solid #cbd5e1; background: #f8fafc; font-weight: 700; display: flex; align-items: center; justify-content: center; }
  .xl-fx { width: 28px; border-right: 1px solid #cbd5e1; color: #205856; font-style: italic; font-weight: 800; display: flex; align-items: center; justify-content: center; }
  .xl-fv { flex: 1; padding: 4px 10px; font-family: Consolas, monospace; color: #334155; }
  .xl-sc { width: 100%; overflow-x: auto; max-height: 400px; overflow-y: auto; }
  table.xl-t { width: 100%; min-width: 960px; border-collapse: collapse; font-size: 0.73rem; }
  table.xl-t th, table.xl-t td { border: 1px solid #d0d7de; padding: 5px 6px; vertical-align: middle; }
  table.xl-t thead tr.ch th { background: #e5e7eb; font-size: 0.65rem; font-weight: 700; text-align: center; position: sticky; top: 0; z-index: 3; }
  table.xl-t thead tr.lh th { background: #f8fafc; font-size: 0.66rem; font-weight: 800; color: #163d3b; border-bottom: 2px solid #205856; text-align: center; position: sticky; top: 20px; z-index: 2; }
  table.xl-t td.rn { width: 30px; text-align: center; background: #e5e7eb; font-weight: 700; font-size: 0.66rem; color: #475569; }
  @media (max-width: 900px) { .sm-kpis { grid-template-columns: repeat(2, 1fr); } .sm-sem-grid { grid-template-columns: repeat(4, 1fr); } }
</style>

<div class="sm-wrap">
  <div class="sm-rule-bar">
    <div>
      <strong style="color:#205856;">Dynamic Rule Active:</strong>
      When a marksheet is <strong>Published</strong> &rarr;
      <span class="sm-pill sm-ok">PASS (Sem 1&ndash;7)</span> auto-promotes to <strong>Next Semester</strong> &bull;
      <span class="sm-pill sm-blue">PASS (Sem 8)</span> marks <strong>Graduated</strong> &bull;
      <span class="sm-pill sm-red">BACKLOG / FAIL (&lt;70%)</span> holds in the <strong>same semester</strong> for a <strong>6-Month Re-Exam</strong>.
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a href="semester_management.php?export=csv" class="sm-btn-out">&#8681; Export Log CSV</a>
      <?php if ($canManage): ?>
        <button type="button" id="smOpenAddBtn" class="sm-btn" style="background:#163d3b;">+ Add New Semester</button>
        <form method="post" action="semester_management.php" style="display:inline;">
          <?= riit_csrf_field() ?>
          <input type="hidden" name="form_action" value="sync_all">
          <button type="submit" class="sm-btn">&#8635; Sync All Published Marksheets</button>
        </form>
      <?php endif; ?>
    </div>
  </div>

  <section class="sm-kpis">
    <article class="sm-kpi"><div class="sm-kpi-lbl">Active Students</div><div class="sm-kpi-val"><?= e((string) $kpiTotal) ?></div></article>
    <article class="sm-kpi"><div class="sm-kpi-lbl">Auto-Promoted</div><div class="sm-kpi-val" style="color:#15803d;"><?= e((string) $kpiPromoted) ?></div></article>
    <article class="sm-kpi"><div class="sm-kpi-lbl">Backlog (6-Mo Re-Exam)</div><div class="sm-kpi-val" style="color:#b91c1c;"><?= e((string) $kpiBacklog) ?></div></article>
    <article class="sm-kpi"><div class="sm-kpi-lbl">Graduated (Sem <?= e((string) $maxSem) ?> Pass)</div><div class="sm-kpi-val" style="color:#1e40af;"><?= e((string) $kpiGrad) ?></div></article>
  </section>

  <!-- Live Sem 1-N Distribution -->
  <section class="sm-sem-grid" aria-label="Semester student counts">
    <?php for ($s = 1; $s <= $maxSem; $s++): ?>
      <div class="sm-sem-box">
        <div class="lbl">Sem <?= e((string) $s) ?></div>
        <div class="num"><?= e((string) ($semCounts[$s] ?? 0)) ?></div>
      </div>
    <?php endfor; ?>
  </section>

  <!-- Semester Directory & Add/Manage Registry -->
  <section class="xl-win">
    <div class="xl-bar">
      <span>&#128197; Semester Directory (Sem 1&ndash;<?= e((string) $maxSem) ?>)</span>
      <span style="font-size:0.69rem;opacity:0.9;"><?= e((string) count($semDirectory)) ?> configured semester(s)</span>
    </div>
    <div class="xl-sc" style="max-height:240px;">
      <table class="xl-t">
        <thead>
          <tr class="ch"><th class="rn"></th><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th><th>G</th></tr>
          <tr class="lh"><th class="rn">1</th><th>Sem #</th><th>Title</th><th>Course Scope</th><th>Session</th><th>Dates</th><th>Students / Status</th><th>Teacher Control</th></tr>
        </thead>
        <tbody>
          <?php $snRow = 2; foreach ($semDirectory as $sd):
            $sdNum = (int) $sd['sem_number'];
            $sdSt = (string) ($sd['status'] ?? 'Active');
            $sdCls = $sdSt === 'Active' ? 'sm-ok' : ($sdSt === 'Upcoming' ? 'sm-blue' : ($sdSt === 'Completed' ? 'sm-warn' : 'sm-red'));
            $sdDates = trim(($sd['start_date'] ?: '') . (($sd['start_date'] && $sd['end_date']) ? ' → ' : '') . ($sd['end_date'] ?: ''));
          ?>
            <tr>
              <td class="rn"><?= e((string) $snRow++) ?></td>
              <td style="text-align:center;font-weight:800;color:#205856;">Sem <?= e((string) $sdNum) ?></td>
              <td><strong><?= e($sd['title']) ?></strong><?php if (!empty($sd['notes'])): ?><div style="font-size:0.63rem;color:#64748b;"><?= e($sd['notes']) ?></div><?php endif; ?></td>
              <td style="text-align:center;font-weight:700;"><?= e($sd['course_code']) ?></td>
              <td style="text-align:center;"><?= e($sd['academic_session'] ?: '—') ?></td>
              <td style="text-align:center;font-size:0.67rem;"><?= e($sdDates ?: '—') ?></td>
              <td style="text-align:center;">
                <span class="sm-pill <?= e($sdCls) ?>"><?= e($sdSt) ?></span>
                <div style="font-size:0.62rem;color:#64748b;margin-top:2px;"><?= e((string) ($semCounts[$sdNum] ?? 0)) ?> active</div>
              </td>
              <td style="text-align:right;white-space:nowrap;">
                <?php if ($canManage): ?>
                  <form method="post" action="semester_management.php" style="display:inline;">
                    <?= riit_csrf_field() ?>
                    <input type="hidden" name="form_action" value="update_sem_status">
                    <input type="hidden" name="sem_id" value="<?= e((string) $sd['id']) ?>">
                    <select name="new_status" onchange="this.form.submit()" style="height:24px;border:1px solid #cbd5e1;border-radius:4px;font-size:0.65rem;">
                      <?php foreach (['Active', 'Upcoming', 'Completed', 'Archived'] as $opt): ?>
                        <option value="<?= e($opt) ?>" <?= $sdSt === $opt ? 'selected' : '' ?>><?= e($opt) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </form>
                  <?php if ($sdNum > 8): ?>
                    <form method="post" action="semester_management.php" style="display:inline;" onsubmit="return confirm('Delete custom Semester <?= e((string) $sdNum) ?>?');">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="form_action" value="delete_semester">
                      <input type="hidden" name="sem_id" value="<?= e((string) $sd['id']) ?>">
                      <button type="submit" class="sm-btn-out" style="height:24px;padding:0 6px;font-size:0.65rem;color:#b91c1c;">Delete</button>
                    </form>
                  <?php endif; ?>
                <?php else: ?>
                  <span style="font-size:0.66rem;color:#64748b;">Read-only</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Excel-Style Student Progression & Backlog Roster -->
  <section class="xl-win">
    <div class="xl-bar">
      <span>&#127891; Student Semester Progression &amp; Backlog Roster</span>
      <span style="font-size:0.69rem;opacity:0.9;">Live linked to Marksheet Publish &amp; Students DB</span>
    </div>
    <div class="xl-tools">
      <input type="text" id="smSearch" placeholder="Search Name / Roll / Reg No..." style="flex:1;min-width:200px;">
      <select id="smCourse">
        <option value="">All Courses</option>
        <?php foreach ($courses as $c): ?><option value="<?= e(strtoupper((string) $c['code'])) ?>"><?= e($c['code']) ?></option><?php endforeach; ?>
      </select>
      <select id="smSem">
        <option value="">All Semesters</option>
        <?php for ($s = 1; $s <= $maxSem; $s++): ?><option value="<?= e((string) $s) ?>">Sem <?= e((string) $s) ?></option><?php endfor; ?>
      </select>
      <select id="smState">
        <option value="">All States</option>
        <option value="Promoted">Promoted</option>
        <option value="Backlog">Backlog (6-Mo Re-Exam)</option>
        <option value="Graduated">Graduated</option>
        <option value="Pending">Awaiting Result</option>
      </select>
    </div>
    <div class="xl-fxbar">
      <div class="xl-ref">A1:I<?= e((string) max(2, $kpiTotal + 1)) ?></div>
      <div class="xl-fx">fx</div>
      <div class="xl-fv" id="smFx">=COUNTA(B2:B<?= e((string) max(2, $kpiTotal + 1)) ?>) &rarr; <?= e((string) $kpiTotal) ?> active student(s)</div>
    </div>
    <div class="xl-sc">
      <table class="xl-t">
        <thead>
          <tr class="ch"><th class="rn"></th><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th><th>G</th><th>H</th><th>I</th></tr>
          <tr class="lh"><th class="rn">1</th><th>Roll / Reg No</th><th>Student Name</th><th>Course</th><th>Current Sem</th><th>Latest Marksheet</th><th>Result / SGPA</th><th>Auto Progression</th><th>6-Mo Re-Exam / Backlog</th><th>Teacher Control</th></tr>
        </thead>
        <tbody>
          <?php if (empty($students)): ?>
            <tr><td class="rn">2</td><td colspan="9" style="text-align:center;padding:22px;color:#64748b;">No active students found.</td></tr>
          <?php else: ?>
            <?php $rNo = 2; foreach ($students as $st):
              $rk = strtolower((string) $st['roll_no']);
              $ms = $latestMs[$rk] ?? null;
              $lp = $latestPromo[$rk] ?? null;
              $act = (string) ($lp['action_type'] ?? 'Pending');
              $stBucket = str_contains($act, 'Backlog') ? 'Backlog' : ($act === 'Promoted' ? 'Promoted' : ($act === 'Graduated' ? 'Graduated' : 'Pending'));
              $blArr = $lp ? (json_decode((string) ($lp['backlog_subjects_json'] ?? '[]'), true) ?: []) : [];
              $pillCls = match ($stBucket) { 'Promoted' => 'sm-ok', 'Graduated' => 'sm-blue', 'Backlog' => 'sm-red', default => 'sm-warn' };
              $blob = strtolower($st['full_name'] . ' ' . $st['roll_no'] . ' ' . ($st['perm_reg_no'] ?? '') . ' ' . ($st['course_code'] ?? ''));
            ?>
              <tr class="js-sm-row"
                  data-search="<?= e($blob) ?>"
                  data-course="<?= e(strtoupper((string) ($st['course_code'] ?? ''))) ?>"
                  data-sem="<?= e((string) $st['semester']) ?>"
                  data-state="<?= e($stBucket) ?>">
                <td class="rn"><?= e((string) $rNo++) ?></td>
                <td style="white-space:nowrap;"><strong><?= e($st['roll_no']) ?></strong><div style="font-size:0.64rem;color:#64748b;"><?= e($st['perm_reg_no'] ?: '—') ?></div></td>
                <td><strong><?= e($st['full_name']) ?></strong></td>
                <td style="text-align:center;font-weight:700;"><?= e($st['course_code'] ?? 'N/A') ?></td>
                <td style="text-align:center;"><span class="sm-pill sm-blue">Sem <?= e((string) $st['semester']) ?></span></td>
                <td style="text-align:center;font-size:0.69rem;"><?= $ms ? ('<a href="marksheet.php?view=' . e((string) $ms['id']) . '" style="color:#205856;font-weight:700;">' . e($ms['marksheet_no']) . '</a><div style="color:#64748b;">Sem ' . e((string) $ms['semester']) . '</div>') : '—' ?></td>
                <td style="text-align:center;"><?= $ms ? ('<strong>' . e($ms['result_status']) . '</strong><div style="font-size:0.65rem;color:#475569;">' . e(number_format((float) $ms['sgpa'], 2)) . ' SGPA (' . e((string) $ms['percentage']) . '%)</div>') : '—' ?></td>
                <td style="text-align:center;"><span class="sm-pill <?= e($pillCls) ?>"><?= e($act) ?></span><?= $lp && $act === 'Promoted' ? ('<div style="font-size:0.63rem;color:#166534;">Sem ' . e((string) $lp['from_semester']) . ' &rarr; ' . e((string) $lp['to_semester']) . '</div>') : '' ?></td>
                <td style="font-size:0.67rem;color:#205856;">
                  <?php if ($stBucket === 'Backlog'): ?>
                    <strong>Re-Exam: <?= e($lp['next_exam_date'] ?: date('Y-m-d', strtotime('+6 months'))) ?></strong>
                    <?php if (!empty($blArr)): ?><div><?= e(implode(', ', array_slice($blArr, 0, 3))) ?></div><?php endif; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8;">None</span>
                  <?php endif; ?>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                  <?php if ($canManage): ?>
                    <form method="post" action="semester_management.php" style="display:inline;">
                      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="promote"><input type="hidden" name="student_id" value="<?= e((string) $st['id']) ?>">
                      <button type="submit" class="sm-btn-out" style="height:24px;padding:0 6px;font-size:0.65rem;color:#15803d;">+1 Sem</button>
                    </form>
                    <form method="post" action="semester_management.php" style="display:inline;">
                      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="hold_backlog"><input type="hidden" name="student_id" value="<?= e((string) $st['id']) ?>">
                      <button type="submit" class="sm-btn-out" style="height:24px;padding:0 6px;font-size:0.65rem;color:#b91c1c;">6-Mo Hold</button>
                    </form>
                    <form method="post" action="semester_management.php" style="display:inline;">
                      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="set_sem"><input type="hidden" name="student_id" value="<?= e((string) $st['id']) ?>">
                      <select name="target_sem" onchange="this.form.submit()" style="height:24px;border:1px solid #cbd5e1;border-radius:4px;font-size:0.65rem;">
                        <option value="">Set..</option>
                        <?php for ($s = 1; $s <= $maxSem; $s++): ?><option value="<?= e((string) $s) ?>">S<?= e((string) $s) ?></option><?php endfor; ?>
                      </select>
                    </form>
                  <?php else: ?>
                    <span style="font-size:0.66rem;color:#64748b;">Read-only</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>

  <!-- Promotion & 6-Month Re-Exam Audit History -->
  <section class="xl-win">
    <div class="xl-bar" style="background:#334155;">
      <span>&#128220; Promotion &amp; Backlog Re-Exam Audit Log</span>
      <span style="font-size:0.69rem;"><?= e((string) count($promoLogs)) ?> recent event(s)</span>
    </div>
    <div class="xl-sc" style="max-height:280px;">
      <table class="xl-t">
        <thead>
          <tr class="ch"><th class="rn"></th><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th><th>G</th></tr>
          <tr class="lh"><th class="rn">1</th><th>Date</th><th>Student / Roll</th><th>Course</th><th>From &rarr; To</th><th>Result / Action</th><th>Re-Exam Date</th><th>Notes / By</th></tr>
        </thead>
        <tbody>
          <?php if (empty($promoLogs)): ?>
            <tr><td class="rn">2</td><td colspan="7" style="text-align:center;padding:18px;color:#64748b;">No promotion events recorded yet. Publish a marksheet or click <strong>Sync All Published Marksheets</strong>.</td></tr>
          <?php else: ?>
            <?php $ln = 2; foreach ($promoLogs as $pl):
              $pCls = str_contains((string) $pl['action_type'], 'Backlog') ? 'sm-red' : ($pl['action_type'] === 'Graduated' ? 'sm-blue' : 'sm-ok');
            ?>
              <tr>
                <td class="rn"><?= e((string) $ln++) ?></td>
                <td style="white-space:nowrap;font-size:0.67rem;"><?= e(substr((string) $pl['updated_at'], 0, 16)) ?></td>
                <td><strong><?= e($pl['student_name']) ?></strong><div style="font-size:0.64rem;color:#64748b;"><?= e($pl['roll_no']) ?></div></td>
                <td style="text-align:center;font-weight:700;"><?= e($pl['course_code']) ?></td>
                <td style="text-align:center;">Sem <?= e((string) $pl['from_semester']) ?> &rarr; <strong>Sem <?= e((string) $pl['to_semester']) ?></strong></td>
                <td style="text-align:center;"><span class="sm-pill <?= e($pCls) ?>"><?= e($pl['action_type']) ?></span></td>
                <td style="text-align:center;font-weight:700;color:#b91c1c;"><?= e($pl['next_exam_date'] ?: '—') ?></td>
                <td style="font-size:0.68rem;"><?= e($pl['notes']) ?><div style="color:#64748b;font-size:0.63rem;">By: <?= e($pl['processed_by']) ?></div></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<?php if ($canManage): ?>
  <div id="smAddSemModal" class="sm-modal-ov" role="dialog" aria-modal="true" aria-labelledby="smAddSemTitle">
    <form class="sm-modal" method="post" action="semester_management.php">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="form_action" value="add_semester">
      <div class="sm-modal-hd">
        <span id="smAddSemTitle">+ Add New Semester (Teacher Control)</span>
        <button type="button" id="smCloseAddBtn" style="background:none;border:0;color:#fff;font-size:1.25rem;cursor:pointer;line-height:1;">&times;</button>
      </div>
      <div class="sm-modal-bd">
        <label class="sm-f">Semester Number (1&ndash;16)
          <input type="number" name="sem_number" id="smNewNum" min="1" max="16" value="<?= e((string) min(16, $maxSem + 1)) ?>" required>
        </label>
        <label class="sm-f">Course Scope
          <select name="course_code">
            <option value="ALL">All Courses (BCA &amp; BBA)</option>
            <?php foreach ($courses as $c): ?>
              <option value="<?= e(strtoupper((string) $c['code'])) ?>"><?= e($c['code']) ?> &mdash; <?= e($c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="sm-f full">Semester Title
          <input type="text" name="title" id="smNewTitle" value="Semester <?= e((string) min(16, $maxSem + 1)) ?>" placeholder="e.g. Semester 9 / PG Bridge Sem" required>
        </label>
        <label class="sm-f">Academic Session
          <input type="text" name="academic_session" value="<?= e(date('Y') . '-' . substr((string) ((int) date('Y') + 1), -2)) ?>" placeholder="2026-27">
        </label>
        <label class="sm-f">Status
          <select name="status">
            <option value="Active">Active</option>
            <option value="Upcoming">Upcoming</option>
            <option value="Completed">Completed</option>
            <option value="Archived">Archived</option>
          </select>
        </label>
        <label class="sm-f">Start Date
          <input type="date" name="start_date">
        </label>
        <label class="sm-f">End Date
          <input type="date" name="end_date">
        </label>
        <label class="sm-f full">Notes / Description
          <textarea name="notes" rows="2" placeholder="Optional notes about curriculum or eligibility..."></textarea>
        </label>
      </div>
      <div class="sm-modal-ft">
        <button type="button" id="smCancelAddBtn" class="sm-btn-out">Cancel</button>
        <button type="submit" class="sm-btn">+ Save New Semester</button>
      </div>
    </form>
  </div>
<?php endif; ?>

<script>
(function () {
  var q = document.getElementById('smSearch');
  var c = document.getElementById('smCourse');
  var s = document.getElementById('smSem');
  var st = document.getElementById('smState');
  function run() {
    var qv = (q.value || '').trim().toLowerCase();
    var cv = c.value, sv = s.value, stv = st.value, vis = 0;
    document.querySelectorAll('.js-sm-row').forEach(function (tr) {
      var ok = (!qv || (tr.getAttribute('data-search') || '').indexOf(qv) !== -1)
            && (!cv || tr.getAttribute('data-course') === cv)
            && (!sv || tr.getAttribute('data-sem') === sv)
            && (!stv || tr.getAttribute('data-state') === stv);
      tr.style.display = ok ? '' : 'none';
      if (ok) vis++;
    });
    document.getElementById('smFx').textContent = '=COUNTA(B2:B' + (vis + 1) + ') → ' + vis + ' matching student(s)';
  }
  [q, c, s, st].forEach(function (el) { if (el) el.addEventListener(el.tagName === 'INPUT' ? 'input' : 'change', run); });

  var ov = document.getElementById('smAddSemModal');
  var openBtn = document.getElementById('smOpenAddBtn');
  var closeBtn = document.getElementById('smCloseAddBtn');
  var cancelBtn = document.getElementById('smCancelAddBtn');
  var numInp = document.getElementById('smNewNum');
  var ttlInp = document.getElementById('smNewTitle');
  if (openBtn && ov) openBtn.addEventListener('click', function () { ov.classList.add('is-open'); });
  if (closeBtn && ov) closeBtn.addEventListener('click', function () { ov.classList.remove('is-open'); });
  if (cancelBtn && ov) cancelBtn.addEventListener('click', function () { ov.classList.remove('is-open'); });
  if (ov) ov.addEventListener('click', function (e) { if (e.target === ov) ov.classList.remove('is-open'); });
  if (numInp && ttlInp) {
    numInp.addEventListener('input', function () {
      if (/^Semester\s+\d*$/i.test(ttlInp.value.trim()) || ttlInp.value.trim() === '') {
        ttlInp.value = 'Semester ' + (numInp.value || '');
      }
    });
  }
})();
</script>
<?php
riit_render_footer();
