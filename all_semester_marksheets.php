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
$isStaff = ($isTeacher || riit_is_admin($user) || riit_is_principal($user));

$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);

function riit_asm_roman(int $num): string
{
    $map = [
        16 => 'XVI', 15 => 'XV', 14 => 'XIV', 13 => 'XIII', 12 => 'XII', 11 => 'XI',
        10 => 'X', 9 => 'IX', 8 => 'VIII', 7 => 'VII', 6 => 'VI', 5 => 'V',
        4 => 'IV', 3 => 'III', 2 => 'II', 1 => 'I',
    ];
    return $map[$num] ?? (string) $num;
}

// Resolve target student strictly by RBAC
$targetStu = null;
$targetReg = null;
$allStudents = [];
$selectedQuery = trim((string) ($_GET['reg'] ?? ''));

if ($isStudent) {
    $targetStu = riit_student_record($pdo, $user);
    $rq = $pdo->prepare('SELECT * FROM student_registrations WHERE user_id = ? ORDER BY id DESC LIMIT 1');
    $rq->execute([$userId]);
    $targetReg = $rq->fetch() ?: null;
} elseif ($isGuardian) {
    $targetStu = riit_guardian_ward($pdo, $user);
    if ($targetStu && !empty($targetStu['roll_no'])) {
        $rq = $pdo->prepare('SELECT * FROM student_registrations WHERE LOWER(roll_no)=LOWER(?) ORDER BY id DESC LIMIT 1');
        $rq->execute([(string) $targetStu['roll_no']]);
        $targetReg = $rq->fetch() ?: null;
    }
} else {
    $allStudents = $pdo->query(
        "SELECT s.id, s.roll_no, s.full_name, s.semester, s.profile_photo, c.code AS course_code,
                (SELECT permanent_reg_no FROM student_registrations r WHERE LOWER(r.roll_no)=LOWER(s.roll_no) LIMIT 1) AS perm_reg_no
         FROM students s LEFT JOIN courses c ON c.id = s.course_id
         WHERE s.status = 'Active'
         ORDER BY s.roll_no ASC"
    )->fetchAll();
    if ($selectedQuery !== '') {
        $sq = $pdo->prepare(
            "SELECT s.*, c.code AS course_code FROM students s LEFT JOIN courses c ON c.id = s.course_id
             WHERE LOWER(s.roll_no)=LOWER(?) OR LOWER(s.roll_no) IN (SELECT LOWER(roll_no) FROM student_registrations WHERE LOWER(permanent_reg_no)=LOWER(?)) LIMIT 1"
        );
        $sq->execute([$selectedQuery, $selectedQuery]);
        $targetStu = $sq->fetch() ?: null;
        $rq = $pdo->prepare('SELECT * FROM student_registrations WHERE LOWER(permanent_reg_no)=LOWER(?) OR LOWER(roll_no)=LOWER(?) ORDER BY id DESC LIMIT 1');
        $rq->execute([$selectedQuery, (string) ($targetStu['roll_no'] ?? $selectedQuery)]);
        $targetReg = $rq->fetch() ?: null;
    } elseif (!empty($allStudents)) {
        $firstRoll = (string) $allStudents[0]['roll_no'];
        $sq = $pdo->prepare('SELECT s.*, c.code AS course_code FROM students s LEFT JOIN courses c ON c.id = s.course_id WHERE LOWER(s.roll_no)=LOWER(?) LIMIT 1');
        $sq->execute([$firstRoll]);
        $targetStu = $sq->fetch() ?: null;
        $rq = $pdo->prepare('SELECT * FROM student_registrations WHERE LOWER(roll_no)=LOWER(?) ORDER BY id DESC LIMIT 1');
        $rq->execute([$firstRoll]);
        $targetReg = $rq->fetch() ?: null;
    }
}

$stuName = (string) ($targetStu['full_name'] ?? ($targetReg['full_name'] ?? ($user['full_name'] ?? 'Student')));
$rollNo = trim((string) ($targetStu['roll_no'] ?? ($targetReg['roll_no'] ?? ($isStudent ? (string) ($user['username'] ?? '') : ''))));
$permReg = trim((string) ($targetReg['permanent_reg_no'] ?? ''));
$courseCode = strtoupper((string) ($targetStu['course_code'] ?? ($targetReg['course_code'] ?? 'BCA')));
$curSem = (int) ($targetStu['semester'] ?? ($targetReg['semester'] ?? 1));
$maxSem = max(8, riit_max_semester($pdo, $courseCode));

// Profile photo with fallback
$photoUrl = '';
$photoFb = '';
if ($targetReg) {
    $docs = json_decode((string) ($targetReg['documents_json'] ?? '{}'), true);
    if (is_array($docs) && !empty($docs['profile_photo']['path'])) {
        $photoUrl = 'view_upload.php?type=doc&field=profile_photo&reg_id=' . (int) $targetReg['id'];
    }
}
if ($targetStu && !empty($targetStu['profile_photo'])) {
    $photoFb = 'view_upload.php?type=student_photo&sid=' . (int) $targetStu['id'];
    if ($photoUrl === '') {
        $photoUrl = $photoFb;
        $photoFb = '';
    }
}

// Fetch marksheets for target student (Students & Guardians strictly see Published only)
$msBySem = [];
if ($rollNo !== '' || $permReg !== '') {
    $statusClause = ($isStudent || $isGuardian) ? "AND status = 'Published'" : '';
    $mq = $pdo->prepare(
        "SELECT * FROM marksheets
         WHERE ((? != '' AND LOWER(roll_no)=LOWER(?)) OR (? != '' AND LOWER(permanent_reg_no)=LOWER(?)))
         {$statusClause}
         ORDER BY semester ASC, CASE WHEN status='Published' THEN 0 ELSE 1 END, id DESC"
    );
    $mq->execute([$rollNo, $rollNo, $permReg, $permReg]);
    foreach ($mq->fetchAll() as $row) {
        $sm = max(1, (int) ($row['semester'] ?? 1));
        if (!isset($msBySem[$sm])) {
            $msBySem[$sm] = $row;
        }
    }
}

// Promotion records per semester
$promoBySem = [];
if ($rollNo !== '') {
    try {
        $pq = $pdo->prepare('SELECT * FROM semester_promotions WHERE LOWER(roll_no)=LOWER(?) ORDER BY id DESC');
        $pq->execute([$rollNo]);
        foreach ($pq->fetchAll() as $pr) {
            $sm = (int) ($pr['from_semester'] ?? 0);
            if ($sm >= 1 && !isset($promoBySem[$sm])) {
                $promoBySem[$sm] = $pr;
            }
        }
    } catch (Throwable $e) {
        $promoBySem = [];
    }
}

// CSV Export of Sem 1..maxSem summary
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_All_Semester_Marksheets_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $rollNo ?: 'Student') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Semester', 'Marksheet No', 'Status', 'Total Marks', 'Obtained', 'Percentage', 'SGPA', 'Result', 'Published At']);
    for ($s = 1; $s <= $maxSem; $s++) {
        $m = $msBySem[$s] ?? null;
        fputcsv($out, [
            'Semester ' . $s,
            $m ? $m['marksheet_no'] : 'Not Published',
            $m ? $m['status'] : 'Pending',
            $m ? ($m['total_full'] ?? '') : '',
            $m ? ($m['total_obtained'] ?? '') : '',
            $m ? ($m['percentage'] . '%') : '',
            $m ? number_format((float) $m['sgpa'], 2) : '',
            $m ? $m['result_status'] : '—',
            $m ? ($m['published_at'] ?? '') : '',
        ]);
    }
    fclose($out);
    exit;
}

// Cumulative KPI calculations
$pubCount = 0; $sgpaSum = 0.0; $pctSum = 0.0; $backlogCount = 0; $passCount = 0;
for ($s = 1; $s <= $maxSem; $s++) {
    $m = $msBySem[$s] ?? null;
    if ($m && (string) $m['status'] === 'Published') {
        $pubCount++;
        $sgpaSum += (float) ($m['sgpa'] ?? 0);
        $pctSum += (float) ($m['percentage'] ?? 0);
        if (strtoupper((string) ($m['result_status'] ?? '')) === 'PASS') $passCount++;
        else $backlogCount++;
    }
}
$avgCgpa = $pubCount > 0 ? round($sgpaSum / $pubCount, 2) : 0.0;
$avgPct = $pubCount > 0 ? round($pctSum / $pubCount, 1) : 0.0;

riit_render_header(
    'All Semester Marksheet Management',
    'all_semester_marksheets',
    $user,
    $isStaff
        ? 'Separate Semester 1–' . $maxSem . ' Marksheet Vault & Cumulative CGPA Tracker'
        : 'Your Separate Semester 1–' . $maxSem . ' Marksheets & Official 2-Page PDF Downloads'
);
?>
<style>
  .asm-wrap{display:flex;flex-direction:column;gap:14px;width:100%;max-width:100%;min-width:0;overflow-x:clip;}
  .asm-hero{background:linear-gradient(125deg,#163d3b 0%,#205856 65%,#29706d 100%);color:#fff;border-radius:18px;padding:18px 20px;display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;box-shadow:0 10px 26px rgba(22,61,59,0.2);min-width:0;max-width:100%;box-sizing:border-box;}
  .asm-id{display:flex;align-items:center;gap:14px;min-width:0;flex:1 1 260px;}
  .asm-id > div{min-width:0;overflow-wrap:anywhere;}
  .asm-ph{width:62px;height:68px;border-radius:12px;border:2px solid #c8f57b;background:#0f2a29;color:#c8f57b;font-weight:800;font-size:1.5rem;display:flex;align-items:center;justify-content:center;overflow:hidden;flex-shrink:0;}
  .asm-ph img{width:100%;height:100%;object-fit:cover;display:block;}
  .asm-logos{display:flex;align-items:center;gap:8px;background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.25);padding:6px 10px;border-radius:12px;flex-shrink:0;}
  .asm-logos img{width:34px;height:34px;object-fit:contain;background:#fff;border-radius:6px;padding:2px;flex-shrink:0;}
  .asm-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;width:100%;min-width:0;}
  .asm-kpi{background:#fff;border:1px solid #e2e8e7;border-radius:13px;padding:13px 15px;min-width:0;overflow:hidden;box-sizing:border-box;}
  .asm-kpi-l{font-size:0.71rem;color:#647574;font-weight:700;line-height:1.25;}
  .asm-kpi-v{font-size:clamp(1.15rem,1.6vw,1.46rem);font-weight:800;color:#132625;margin-top:4px;display:flex;align-items:center;gap:6px;flex-wrap:wrap;min-width:0;}
  .asm-toolbar{background:#fff;border:1px solid #e2e8e7;border-radius:13px;padding:12px 15px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;min-width:0;max-width:100%;box-sizing:border-box;}
  .asm-btn{height:34px;padding:0 13px;border:0;border-radius:9px;background:#205856;color:#c8f57b;font-family:inherit;font-size:0.76rem;font-weight:800;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px;white-space:nowrap;box-sizing:border-box;}
  .asm-btn:hover{background:#163d3b;}
  .asm-out{height:32px;padding:0 11px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;color:#334155;font-family:inherit;font-size:0.74rem;font-weight:600;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:5px;white-space:nowrap;box-sizing:border-box;}
  .asm-out:hover{border-color:#205856;color:#205856;background:#f4f8f7;}
  /* 8 Separate Semester Cards — auto-fit prevents narrow card squishing/overlap */
  .asm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px;width:100%;min-width:0;}
  .asm-card{background:#fff;border:1.5px solid #e2e8e7;border-radius:15px;padding:14px;display:flex;flex-direction:column;gap:9px;min-width:0;max-width:100%;overflow:hidden;box-sizing:border-box;transition:transform 0.16s ease,box-shadow 0.16s ease,border-color 0.16s ease;}
  .asm-card:hover{transform:translateY(-2px);box-shadow:0 10px 22px rgba(22,61,59,0.09);border-color:#8ec7c0;}
  .asm-card.is-pass{border-top:4px solid #16a34a;}
  .asm-card.is-fail{border-top:4px solid #dc2626;}
  .asm-card.is-draft{border-top:4px solid #f59e0b;}
  .asm-card.is-empty{border-style:dashed;background:#f8fafc;}
  .asm-chd{display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap;min-width:0;}
  .asm-sem-tag{font-size:0.84rem;font-weight:800;color:#163d3b;line-height:1.25;}
  .asm-pill{display:inline-flex;padding:2px 8px;border-radius:999px;font-size:0.64rem;font-weight:700;white-space:nowrap;flex-shrink:0;}
  .asm-ok{background:#dcfce7;color:#166534;}
  .asm-red{background:#fee2e2;color:#991b1b;}
  .asm-warn{background:#fef3c7;color:#92400e;}
  .asm-slate{background:#e2e8f0;color:#475569;}
  .asm-stats{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;background:#eef3f2;border-radius:9px;padding:8px 9px;font-size:0.72rem;min-width:0;box-sizing:border-box;}
  .asm-stats > div{min-width:0;}
  .asm-stats .lbl{color:#647574;font-size:0.61rem;font-weight:700;text-transform:uppercase;margin-bottom:2px;}
  .asm-stats .val{font-size:0.9rem;font-weight:800;color:#0f2a29;display:flex;align-items:center;flex-wrap:wrap;min-width:0;line-height:1.25;}
  /* Highlight & Blink rules matching Marksheet (>=70% pass & >=10.00 GPA) */
  @keyframes asmBlinkGreen{0%,100%{background:#dcfce7;color:#14532d;}50%{background:#bbf7d0;color:#052e16;}}
  @keyframes asmBlinkGold{0%,100%{background:#fef08a;color:#713f12;}50%{background:#fde047;color:#422006;}}
  .asm-pass-blink{display:inline-block;padding:1px 6px;border-radius:6px;max-width:100%;animation:asmBlinkGreen 1.3s ease-in-out infinite;}
  .asm-gpa-blink{display:inline-block;padding:1px 6px;border-radius:6px;max-width:100%;animation:asmBlinkGold 1.1s ease-in-out infinite;}
  .asm-panel{background:#fff;border:1px solid #e2e8e7;border-radius:15px;padding:16px 18px;min-width:0;max-width:100%;overflow:hidden;box-sizing:border-box;}
  .asm-ptitle{margin:0 0 10px;font-size:0.94rem;font-weight:800;color:#132625;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;}
  @media(max-width:1100px){.asm-kpis{grid-template-columns:repeat(2,minmax(0,1fr));}}
  @media(max-width:520px){.asm-kpis{grid-template-columns:1fr;}.asm-grid{grid-template-columns:1fr;}}
  @media print{
    .sidebar,.topbar,.app-footer,.asm-no-print,.flash{display:none !important;}
    .app-shell,.main-area,.content,.asm-wrap{display:block !important;padding:0 !important;margin:0 !important;background:#fff !important;}
    .asm-card,.asm-panel,.asm-hero{box-shadow:none !important;page-break-inside:avoid;}
    *{-webkit-print-color-adjust:exact !important;print-color-adjust:exact !important;}
  }
</style>

<div class="asm-wrap">
  <!-- Student Identity & Dual-Logo Banner -->
  <section class="asm-hero">
    <div class="asm-id">
      <div class="asm-ph">
        <?php if ($photoUrl !== ''): ?>
          <img src="<?= e($photoUrl) ?>" alt="Photo" onerror="if('<?= e($photoFb) ?>' && !this.dataset.fb){this.dataset.fb='1';this.src='<?= e($photoFb) ?>&t='+Date.now();return;}this.style.display='none';this.nextElementSibling.style.display='inline';">
          <span style="display:none;"><?= e(strtoupper(substr($stuName, 0, 1))) ?></span>
        <?php else: ?>
          <?= e(strtoupper(substr($stuName, 0, 1))) ?>
        <?php endif; ?>
      </div>
      <div>
        <div style="font-size:0.7rem;color:#c8f57b;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;">All Semester Marksheet Vault (Sem 1&ndash;<?= e((string) $maxSem) ?>)</div>
        <h2 style="margin:2px 0;font-size:1.3rem;font-weight:800;"><?= e($stuName) ?></h2>
        <div style="font-size:0.78rem;opacity:0.9;">
          Roll: <strong><?= e($rollNo ?: '—') ?></strong>
          <?php if ($permReg !== ''): ?> &bull; Reg: <strong><?= e($permReg) ?></strong><?php endif; ?>
          &bull; <strong><?= e($courseCode) ?></strong> &bull; Current Sem <?= e((string) $curSem) ?>
        </div>
      </div>
    </div>
    <div class="asm-logos">
      <img src="<?= e(RIIT_KNU_LOGO_PATH) ?>" alt="KNU Logo">
      <img src="<?= e(RIIT_LOGO_PATH) ?>" alt="RIIT Logo">
      <div style="font-size:0.65rem;line-height:1.25;">
        <strong><?= e(RIIT_SHORT_NAME) ?></strong><br>
        <span>KNU Affiliated</span>
      </div>
    </div>
  </section>

  <!-- Staff Student Selector / Toolbar -->
  <section class="asm-toolbar asm-no-print">
    <?php if ($isStaff): ?>
      <form method="get" action="all_semester_marksheets.php" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;flex:1 1 280px;min-width:0;">
        <select name="reg" onchange="this.form.submit()" style="height:34px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font-size:0.78rem;flex:1 1 220px;min-width:0;max-width:100%;">
          <?php foreach ($allStudents as $sOpt):
            $sel = strcasecmp((string) $sOpt['roll_no'], $rollNo) === 0;
          ?>
            <option value="<?= e($sOpt['roll_no']) ?>" <?= $sel ? 'selected' : '' ?>>
              <?= e($sOpt['roll_no'] . ' — ' . $sOpt['full_name'] . ' (' . ($sOpt['course_code'] ?? 'BCA') . ' Sem ' . $sOpt['semester'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
        <input type="text" name="reg" placeholder="Or enter Reg No / Roll No..." style="height:34px;border:1px solid #cbd5e1;border-radius:8px;padding:0 10px;font-size:0.78rem;width:200px;">
        <button type="submit" class="asm-btn">Load</button>
      </form>
    <?php else: ?>
      <div style="font-size:0.8rem;color:#334155;">
        <strong style="color:#205856;">Separate Semester Documents:</strong>
        Click any published semester card below to view and download its official <strong>2-Page KNU Marksheet PDF</strong>.
      </div>
    <?php endif; ?>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a href="all_semester_marksheets.php?export=csv<?= $isStaff && $rollNo !== '' ? '&reg=' . urlencode($rollNo) : '' ?>" class="asm-out">&#8681; Export CSV</a>
      <button type="button" onclick="window.print()" class="asm-out">&#128424; Print Summary</button>
      <?php if ($isTeacher): ?>
        <a href="marksheet.php" class="asm-btn">+ Open Marks Entry</a>
      <?php endif; ?>
    </div>
  </section>

  <!-- Cumulative KPIs -->
  <section class="asm-kpis">
    <article class="asm-kpi">
      <div class="asm-kpi-l">Cumulative CGPA</div>
      <div class="asm-kpi-v">
        <span class="<?= $avgCgpa >= 10.0 ? 'asm-gpa-blink' : '' ?>"><?= e(number_format($avgCgpa, 2)) ?></span>
        <span style="font-size:0.7rem;color:#647574;font-weight:600;">/ 10.00</span>
      </div>
    </article>
    <article class="asm-kpi">
      <div class="asm-kpi-l">Average Percentage</div>
      <div class="asm-kpi-v">
        <span class="<?= $avgPct > 70.0 ? 'asm-pass-blink' : '' ?>"><?= e(number_format($avgPct, 1)) ?>%</span>
      </div>
    </article>
    <article class="asm-kpi">
      <div class="asm-kpi-l">Published Marksheets</div>
      <div class="asm-kpi-v" style="color:#205856;"><?= e((string) $pubCount) ?> <span style="font-size:0.76rem;color:#647574;">/ <?= e((string) $maxSem) ?></span></div>
    </article>
    <article class="asm-kpi">
      <div class="asm-kpi-l">Passed / Backlog Semesters</div>
      <div class="asm-kpi-v">
        <span style="color:#15803d;"><?= e((string) $passCount) ?></span>
        <span style="font-size:0.85rem;color:#94a3b8;">/</span>
        <span style="color:#b91c1c;"><?= e((string) $backlogCount) ?></span>
      </div>
    </article>
  </section>

  <!-- SVG Semester-by-Semester SGPA Progress Chart -->
  <section class="asm-panel">
    <div class="asm-ptitle">
      <span>&#128200; Semester 1&ndash;<?= e((string) $maxSem) ?> SGPA Progress Graph</span>
      <span style="font-size:0.7rem;color:#647574;font-weight:600;">Passing Threshold: 70% (7.0 SGPA)</span>
    </div>
    <div style="width:100%;overflow-x:auto;">
    <svg viewBox="0 0 760 192" preserveAspectRatio="xMidYMid meet" style="width:100%;min-width:520px;height:auto;display:block;" role="img" aria-label="Semester SGPA Chart">
      <line x1="42" y1="30" x2="740" y2="30" stroke="#e2e8f0" stroke-dasharray="3 3"/>
      <line x1="42" y1="69" x2="740" y2="69" stroke="#f59e0b" stroke-dasharray="5 4" stroke-width="1.4"/>
      <line x1="42" y1="158" x2="740" y2="158" stroke="#94a3b8" stroke-width="1.2"/>
      <text x="8" y="34" font-size="10" fill="#647574" font-weight="700">10</text>
      <text x="8" y="73" font-size="10" fill="#b45309" font-weight="700">7.0</text>
      <text x="14" y="161" font-size="10" fill="#647574" font-weight="700">0</text>
      <?php
      $slotW = 680 / max(1, $maxSem);
      for ($s = 1; $s <= $maxSem; $s++):
          $m = $msBySem[$s] ?? null;
          $has = ($m && (string) $m['status'] === 'Published');
          $sgpa = $has ? max(0.0, min(10.0, (float) ($m['sgpa'] ?? 0))) : 0.0;
          $pct = $has ? (float) ($m['percentage'] ?? 0) : 0.0;
          $cx = 48 + ($s - 0.5) * $slotW;
          $bw = min(46, $slotW * 0.54);
          $bh = ($sgpa / 10.0) * 128;
          $fill = !$has ? '#e2e8f0' : (strtoupper((string) $m['result_status']) === 'PASS' ? '#205856' : '#dc2626');
          $showH = $has ? max(4, $bh) : 6;
          $showY = 158 - $showH;
      ?>
        <rect x="<?= e(number_format($cx - $bw / 2, 1)) ?>" y="<?= e(number_format($showY, 1)) ?>" width="<?= e(number_format($bw, 1)) ?>" height="<?= e(number_format($showH, 1)) ?>" rx="6" fill="<?= e($fill) ?>"/>
        <text x="<?= e(number_format($cx, 1)) ?>" y="<?= e(number_format(max(16, $showY - 6), 1)) ?>" text-anchor="middle" font-size="10" font-weight="800" fill="<?= $has ? '#132625' : '#94a3b8' ?>"><?= $has ? e(number_format($sgpa, 2)) : '—' ?></text>
        <text x="<?= e(number_format($cx, 1)) ?>" y="177" text-anchor="middle" font-size="10.5" font-weight="700" fill="#334155">Sem <?= e((string) $s) ?></text>
        <?php if ($has): ?>
          <title>Semester <?= e((string) $s) ?>: SGPA <?= e(number_format($sgpa, 2)) ?> (<?= e((string) $pct) ?>%)</title>
        <?php endif; ?>
      <?php endfor; ?>
    </svg>
    </div>
  </section>

  <!-- Separate Semester 1-8 Marksheet Cards -->
  <section class="asm-grid" aria-label="Semester 1 to 8 marksheets">
    <?php for ($s = 1; $s <= $maxSem; $s++):
      $m = $msBySem[$s] ?? null;
      $pr = $promoBySem[$s] ?? null;
      $isPub = ($m && (string) $m['status'] === 'Published');
      $isPass = ($m && strtoupper((string) ($m['result_status'] ?? '')) === 'PASS');
      $cardCls = !$m ? 'is-empty' : ($isPub ? ($isPass ? 'is-pass' : 'is-fail') : 'is-draft');
      $sgpa = $m ? (float) ($m['sgpa'] ?? 0) : 0.0;
      $pct = $m ? (float) ($m['percentage'] ?? 0) : 0.0;
    ?>
      <article class="asm-card <?= e($cardCls) ?>">
        <div class="asm-chd">
          <span class="asm-sem-tag">Semester <?= e(riit_asm_roman($s)) ?> (Sem <?= e((string) $s) ?>)</span>
          <?php if ($isPub): ?>
            <span class="asm-pill <?= $isPass ? 'asm-ok' : 'asm-red' ?>"><?= e((string) $m['result_status']) ?></span>
          <?php elseif ($m): ?>
            <span class="asm-pill asm-warn"><?= e((string) $m['status']) ?></span>
          <?php else: ?>
            <span class="asm-pill asm-slate">Pending</span>
          <?php endif; ?>
        </div>

        <?php if ($m): ?>
          <div style="font-size:0.68rem;color:#647574;">
            Marksheet No: <strong style="color:#132625;"><?= e((string) $m['marksheet_no']) ?></strong>
          </div>
          <div class="asm-stats">
            <div>
              <div class="lbl">SGPA</div>
              <div class="val"><span class="<?= $sgpa >= 10.0 ? 'asm-gpa-blink' : '' ?>"><?= e(number_format($sgpa, 2)) ?></span></div>
            </div>
            <div>
              <div class="lbl">Percentage</div>
              <div class="val"><span class="<?= $pct > 70.0 ? 'asm-pass-blink' : '' ?>"><?= e(number_format($pct, 1)) ?>%</span></div>
            </div>
          </div>
          <div style="font-size:0.68rem;color:#475569;flex:1;">
            <?php if ($pr): ?>
              Progression: <strong><?= e((string) $pr['action_type']) ?></strong>
              <?php if (!empty($pr['next_exam_date'])): ?><br><span style="color:#b91c1c;">Re-Exam: <?= e((string) $pr['next_exam_date']) ?></span><?php endif; ?>
            <?php else: ?>
              Issued: <?= e(substr((string) ($m['published_at'] ?: $m['updated_at'] ?: ''), 0, 10) ?: '—') ?>
            <?php endif; ?>
          </div>
          <a href="marksheet.php?view=<?= e((string) $m['id']) ?>" class="asm-btn" style="justify-content:center;width:100%;margin-top:2px;">View / Download PDF &rarr;</a>
        <?php else: ?>
          <div style="font-size:0.75rem;color:#64748b;padding:14px 0;text-align:center;flex:1;">
            Semester <?= e((string) $s) ?> marksheet not published yet.
          </div>
          <?php if ($isTeacher): ?>
            <a href="marksheet.php" class="asm-out" style="justify-content:center;width:100%;">+ Generate Sem <?= e((string) $s) ?></a>
          <?php else: ?>
            <span class="asm-out" style="justify-content:center;width:100%;opacity:0.55;cursor:default;">Awaiting Publish</span>
          <?php endif; ?>
        <?php endif; ?>
      </article>
    <?php endfor; ?>
  </section>

  <!-- Consolidated Table (Sem 1..8) -->
  <section class="asm-panel">
    <h3 class="asm-ptitle"><span>&#128203; Consolidated Semester 1&ndash;<?= e((string) $maxSem) ?> Transcript Table</span></h3>
    <div class="table-wrap">
      <table>
        <thead>
          <tr><th>Semester</th><th>Marksheet No</th><th>Result</th><th>Percentage</th><th>SGPA</th><th>Progression</th><th style="text-align:right;" class="asm-no-print">PDF</th></tr>
        </thead>
        <tbody>
          <?php for ($s = 1; $s <= $maxSem; $s++):
            $m = $msBySem[$s] ?? null;
            $pr = $promoBySem[$s] ?? null;
            $sgpa = $m ? (float) ($m['sgpa'] ?? 0) : 0.0;
            $pct = $m ? (float) ($m['percentage'] ?? 0) : 0.0;
          ?>
            <tr>
              <td><strong>Semester <?= e((string) $s) ?></strong> (<?= e(riit_asm_roman($s)) ?>)</td>
              <td><?= $m ? e((string) $m['marksheet_no']) : '<span style="color:#94a3b8;">—</span>' ?></td>
              <td>
                <?php if ($m): ?>
                  <span class="asm-pill <?= strtoupper((string) $m['result_status']) === 'PASS' ? 'asm-ok' : 'asm-red' ?>"><?= e((string) $m['result_status']) ?></span>
                <?php else: ?>
                  <span class="asm-pill asm-slate">Pending</span>
                <?php endif; ?>
              </td>
              <td><?= $m ? ('<span class="' . ($pct > 70.0 ? 'asm-pass-blink' : '') . '"><strong>' . e(number_format($pct, 1)) . '%</strong></span>') : '—' ?></td>
              <td><?= $m ? ('<span class="' . ($sgpa >= 10.0 ? 'asm-gpa-blink' : '') . '"><strong>' . e(number_format($sgpa, 2)) . '</strong></span>') : '—' ?></td>
              <td style="font-size:0.74rem;"><?= $pr ? e((string) $pr['action_type']) : ($m ? e((string) $m['status']) : '—') ?></td>
              <td style="text-align:right;" class="asm-no-print">
                <?php if ($m): ?>
                  <a href="marksheet.php?view=<?= e((string) $m['id']) ?>" class="asm-out" style="height:26px;font-size:0.7rem;">Download PDF &#8599;</a>
                <?php else: ?>
                  <span style="font-size:0.7rem;color:#94a3b8;">—</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endfor; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
<?php riit_render_footer();
