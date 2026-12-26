<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/attendance_helper.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$pdo = riit_db();

// Strict isolation for both students (own attendance) and guardians (linked ward only)
if (riit_is_student($user) || riit_is_guardian($user)) {
    $isGuardianView = riit_is_guardian($user);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        riit_flash('error', 'Access restricted: attendance records are read-only for your account.');
        riit_redirect('attendance.php');
    }

    $student = $isGuardianView ? riit_guardian_ward($pdo, $user) : riit_student_record($pdo, $user);
    $records = [];
    $stats = ['total' => 0, 'present' => 0, 'absent' => 0, 'late' => 0, 'half_day' => 0, 'credits' => 0.0, 'percentage' => 0.0];
    $weeklyRows = [];

    $fromDate = trim((string) ($_GET['from'] ?? ''));
    $toDate = trim((string) ($_GET['to'] ?? ''));
    if ($fromDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
        $fromDate = '';
    }
    if ($toDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
        $toDate = '';
    }

    $selYear = max(2024, min(2035, (int) ($_GET['year'] ?? date('Y'))));
    $yearlyMonths = [];
    for ($m = 1; $m <= 12; $m++) {
        $yearlyMonths[$m] = ['label' => date('F', mktime(0, 0, 0, $m, 1, $selYear)), 'present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'credits' => 0.0, 'total' => 0, 'pct' => 0.0];
    }
    if ($student !== null) {
        $summary = riit_student_attendance_summary($pdo, (int) $student['id']);
        $stats = $summary['totals'];
        $weeklyRows = $summary['weeks'];
        foreach ($summary['records'] as $yrRec) {
            $dStr = (string) $yrRec['attendance_date'];
            if (substr($dStr, 0, 4) !== (string) $selYear) continue;
            $mIdx = (int) substr($dStr, 5, 2);
            if (!isset($yearlyMonths[$mIdx])) continue;
            $stName = (string) $yrRec['status'];
            $yearlyMonths[$mIdx]['total']++;
            $yearlyMonths[$mIdx]['credits'] += riit_attendance_weight($stName);
            if ($stName === 'Present') $yearlyMonths[$mIdx]['present']++;
            elseif ($stName === 'Late') $yearlyMonths[$mIdx]['late']++;
            elseif ($stName === 'Half Day') $yearlyMonths[$mIdx]['half_day']++;
            else $yearlyMonths[$mIdx]['absent']++;
        }
        foreach ($yearlyMonths as $mIdx => $ym) {
            $yearlyMonths[$mIdx]['pct'] = $ym['total'] > 0 ? round(($ym['credits'] / $ym['total']) * 100, 1) : 0.0;
        }
        $records = array_values(array_filter($summary['records'], static function (array $r) use ($fromDate, $toDate): bool {
            $d = (string) $r['attendance_date'];
            if ($fromDate !== '' && $d < $fromDate) {
                return false;
            }
            if ($toDate !== '' && $d > $toDate) {
                return false;
            }
            return true;
        }));
    }

    $pct = $stats['percentage'];
    $pageTitle = $isGuardianView ? 'Ward Attendance' : 'My Attendance';
    riit_render_header($pageTitle, 'attendance', $user, 'Attendance history & weekly summary for ' . ($student['roll_no'] ?? $user['username']));
    ?>
    <style>
      .oa-top { display: flex; justify-content: flex-end; align-items: center; gap: 10px; margin-bottom: 14px; flex-wrap: wrap; }
      .oa-search-pill {
        display: flex; align-items: center; background: #fff;
        border: 1.5px solid #cfd8e3; border-radius: 999px; overflow: hidden; height: 38px; min-width: 240px;
      }
      .oa-search-pill input { border: 0; background: transparent; padding: 0 14px; font-family: inherit; font-size: 0.83rem; color: #0f172a; flex: 1; outline: 0; }
      .oa-search-ico { width: 38px; height: 100%; border-left: 1px solid #e2e8f0; background: #f8fafc; color: #475569; display: flex; align-items: center; justify-content: center; }
      .oa-card { background: #fff; border: 1px solid #e3e8ee; border-radius: 16px; padding: 20px 22px 16px; box-shadow: 0 6px 20px rgba(15,23,42,0.045); }
      .oa-title { margin: 0 0 12px; font-size: 1.08rem; font-weight: 700; color: #132625; }
      .oa-bar { display: flex; justify-content: space-between; align-items: center; gap: 14px; flex-wrap: wrap; margin-bottom: 14px; }
      .oa-tabs { display: flex; align-items: center; gap: 18px; flex-wrap: wrap; }
      .oa-tab {
        border: 0; background: transparent; padding: 6px 0; font-family: inherit; font-size: 0.82rem; font-weight: 600;
        color: #94a3b8; cursor: pointer; border-bottom: 2px solid transparent; transition: all 0.14s ease;
      }
      .oa-tab:hover { color: #163d3b; }
      .oa-tab.is-active { color: #205856; border-bottom-color: #205856; font-weight: 700; }
      .oa-dates { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
      .oa-date-pill {
        display: inline-flex; align-items: center; gap: 6px; border: 1px solid #d5dde7; border-radius: 999px;
        padding: 4px 10px 4px 7px; background: #fff; font-size: 0.76rem; color: #334155;
      }
      .oa-date-pill input { border: 0; background: transparent; font-family: inherit; font-size: 0.76rem; font-weight: 600; color: #132625; outline: 0; }
      .oa-table-wrap { overflow-x: auto; }
      table.oa-table { width: 100%; border-collapse: collapse; min-width: 640px; font-size: 0.82rem; }
      table.oa-table thead th {
        background: #e8f1f0; color: #163d3b; font-size: 0.74rem; font-weight: 700; text-align: left;
        padding: 10px 14px; border: 0; white-space: nowrap;
      }
      table.oa-table thead th:first-child { border-radius: 7px 0 0 7px; width: 64px; }
      table.oa-table thead th:last-child  { border-radius: 0 7px 7px 0; text-align: right; }
      table.oa-table tbody td { padding: 12px 14px; border-bottom: 1px solid #eff2f6; color: #334155; }
      table.oa-table tbody tr:last-child td { border-bottom: 0; }
      table.oa-table tbody tr:hover td { background: #fafbfd; }
      .oa-st-present { color: #15803d; font-weight: 700; }
      .oa-st-late    { color: #b45309; font-weight: 700; }
      .oa-st-half    { color: #1d4ed8; font-weight: 700; }
      .oa-st-absent  { color: #dc2626; font-weight: 700; }
      .oa-pager { display: flex; justify-content: center; align-items: center; gap: 6px; margin-top: 14px; }
      .oa-pg { width: 28px; height: 28px; border-radius: 50%; border: 1px solid #dce3ec; background: #fff; color: #475569; font-size: 0.74rem; font-weight: 700; cursor: pointer; }
      .oa-pg.is-active { background: #163d3b; border-color: #163d3b; color: #fff; }
      .oa-sum-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 16px; }
      .oa-sum-box { background: #eef3f2; border: 1px solid #dce6e5; border-radius: 12px; padding: 12px 14px; }
      .oa-sum-box div:first-child { font-size: 0.72rem; color: #64748b; font-weight: 600; }
      .oa-sum-box div:last-child { font-size: 1.25rem; color: #163d3b; font-weight: 800; margin-top: 2px; }
    </style>

    <div class="oa-top">
      <div class="oa-search-pill">
        <input id="oaSearch" type="search" placeholder="Search date, status, or teacher...">
        <span class="oa-search-ico" aria-hidden="true">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        </span>
      </div>
    </div>

    <section class="oa-card">
      <h2 class="oa-title">Attendance History</h2>

      <div class="oa-bar">
        <div class="oa-tabs" role="tablist">
          <button type="button" class="oa-tab js-oa-tab is-active" data-mode="all">All Records</button>
          <button type="button" class="oa-tab js-oa-tab" data-mode="summary">Weekly (Excel)</button>
          <button type="button" class="oa-tab js-oa-tab" data-mode="yearly">Yearly (Jan&ndash;Dec <?= e((string) $selYear) ?>)</button>
          <button type="button" class="oa-tab js-oa-tab" data-mode="Present">Present</button>
          <button type="button" class="oa-tab js-oa-tab" data-mode="Late">Late</button>
          <button type="button" class="oa-tab js-oa-tab" data-mode="Half Day">Half Day</button>
          <button type="button" class="oa-tab js-oa-tab" data-mode="Absent">Absent</button>
        </div>

        <form method="get" action="attendance.php" class="oa-dates">
          <span class="oa-date-pill"><input type="date" name="from" value="<?= e($fromDate) ?>" aria-label="From date"></span>
          <span style="font-size:0.76rem;color:#64748b;font-weight:700;">To</span>
          <span class="oa-date-pill"><input type="date" name="to" value="<?= e($toDate) ?>" aria-label="To date"></span>
          <button type="submit" class="btn btn-primary btn-sm" style="height:30px;padding:0 12px;border-radius:999px;">Filter</button>
          <?php if ($fromDate !== '' || $toDate !== ''): ?>
            <a href="attendance.php" style="font-size:0.75rem;color:#205856;font-weight:700;text-decoration:none;">Reset</a>
          <?php endif; ?>
        </form>
      </div>

      <!-- Summary Panel (Weekly Mon–Sun) -->
      <div id="oaSummaryView" style="display:none;">
        <div class="oa-sum-grid">
          <div class="oa-sum-box"><div>Overall Attendance</div><div><?= e((string) $pct) ?>%</div></div>
          <div class="oa-sum-box"><div>Present (1.0)</div><div><?= e((string) $stats['present']) ?></div></div>
          <div class="oa-sum-box"><div>Late / Tardy (1.0)</div><div><?= e((string) $stats['late']) ?></div></div>
          <div class="oa-sum-box"><div>Half Day (0.5)</div><div><?= e((string) $stats['half_day']) ?></div></div>
          <div class="oa-sum-box"><div>Absent (0.0)</div><div><?= e((string) $stats['absent']) ?></div></div>
        </div>
        <div class="oa-table-wrap">
          <table class="oa-table">
            <thead>
              <tr><th>S No</th><th>Week (Mon &ndash; Sun)</th><th>Present</th><th>Late</th><th>Half Day</th><th>Absent</th><th style="text-align:right;">Week %</th></tr>
            </thead>
            <tbody>
              <?php if (empty($weeklyRows)): ?>
                <tr><td colspan="7" class="empty-state">No weekly attendance data recorded yet.</td></tr>
              <?php else: ?>
                <?php foreach ($weeklyRows as $wIdx => $wk): ?>
                  <tr>
                    <td><?= $wIdx + 1 ?></td>
                    <td><strong><?= e($wk['label']) ?></strong><?= !empty($wk['is_current']) ? ' <span class="badge badge-blue" style="font-size:0.65rem;">This Week</span>' : '' ?></td>
                    <td class="oa-st-present"><?= e((string) $wk['present']) ?></td>
                    <td class="oa-st-late"><?= e((string) $wk['late']) ?></td>
                    <td class="oa-st-half"><?= e((string) $wk['half_day']) ?></td>
                    <td class="oa-st-absent"><?= e((string) $wk['absent']) ?></td>
                    <td style="text-align:right;font-weight:800;color:<?= $wk['percentage'] >= 75 ? '#15803d' : '#dc2626' ?>;"><?= e((string) $wk['percentage']) ?>%</td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Yearly Excel Panel (Jan–Dec) -->
      <div id="oaYearlyView" style="display:none;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;padding:7px 12px;font-size:0.78rem;">
          <span style="font-family:Consolas,monospace;color:#334155;"><strong>fx</strong> =AVERAGE(F2:F13) &bull; Yearly Attendance Sheet (<?= e((string) $selYear) ?>)</span>
          <form method="get" action="attendance.php" style="display:flex;gap:6px;align-items:center;">
            <label style="font-weight:700;color:#163d3b;">Year:</label>
            <select name="year" onchange="this.form.submit()" style="height:28px;border:1px solid #cbd5e1;border-radius:6px;padding:0 8px;font-size:0.78rem;">
              <?php for ($y = 2024; $y <= 2035; $y++): ?><option value="<?= $y ?>"<?= $selYear === $y ? ' selected' : '' ?>><?= $y ?></option><?php endfor; ?>
            </select>
          </form>
        </div>
        <div class="oa-table-wrap">
          <table class="oa-table" style="border:1px solid #cbd5e1;">
            <thead>
              <tr><th>#</th><th>Month (<?= e((string) $selYear) ?>)</th><th>Present</th><th>Late</th><th>Half Day</th><th>Absent</th><th>Total Days</th><th style="text-align:right;">Month %</th></tr>
            </thead>
            <tbody>
              <?php $yP=$yL=$yH=$yA=$yT=0; $yCr=0.0; foreach ($yearlyMonths as $mIdx => $ym):
                $yP+=$ym['present']; $yL+=$ym['late']; $yH+=$ym['half_day']; $yA+=$ym['absent']; $yT+=$ym['total']; $yCr+=$ym['credits'];
              ?>
                <tr>
                  <td style="background:#f1f5f9;font-weight:700;color:#475569;"><?= $mIdx ?></td>
                  <td><strong><?= e($ym['label']) ?></strong></td>
                  <td class="oa-st-present"><?= e((string) $ym['present']) ?></td>
                  <td class="oa-st-late"><?= e((string) $ym['late']) ?></td>
                  <td class="oa-st-half"><?= e((string) $ym['half_day']) ?></td>
                  <td class="oa-st-absent"><?= e((string) $ym['absent']) ?></td>
                  <td><?= e((string) $ym['total']) ?></td>
                  <td style="text-align:right;font-weight:800;color:<?= $ym['total'] === 0 ? '#94a3b8' : ($ym['pct'] >= 75 ? '#15803d' : '#dc2626') ?>;"><?= $ym['total'] === 0 ? '—' : ($ym['pct'] . '%') ?></td>
                </tr>
              <?php endforeach; $yPct = $yT > 0 ? round(($yCr / $yT) * 100, 1) : 0.0; ?>
              <tr style="background:#f0f7f6;font-weight:800;border-top:2px solid #205856;">
                <td>&Sigma;</td><td>YEARLY TOTAL</td>
                <td class="oa-st-present"><?= $yP ?></td><td class="oa-st-late"><?= $yL ?></td>
                <td class="oa-st-half"><?= $yH ?></td><td class="oa-st-absent"><?= $yA ?></td>
                <td><?= $yT ?></td>
                <td style="text-align:right;color:<?= $yPct >= 75 ? '#15803d' : '#dc2626' ?>;"><?= $yT > 0 ? ($yPct . '%') : '—' ?></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Daily Records Table (Orders Screen format) -->
      <div id="oaRecordsView">
        <div class="oa-table-wrap">
          <table class="oa-table">
            <thead>
              <tr>
                <th>S No</th>
                <th>Roll No</th>
                <th>Date</th>
                <th>Day</th>
                <th>Marked By</th>
                <th>Credit</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody id="oaTbody">
              <?php if (empty($records)): ?>
                <tr><td colspan="7" class="empty-state" style="padding:26px;">No attendance records match your filter.</td></tr>
              <?php else: ?>
                <?php foreach ($records as $idx => $rec):
                  $stName = (string) $rec['status'];
                  $meta = riit_attendance_status_meta($stName);
                  $stCls = match ($stName) {
                      'Present' => 'oa-st-present',
                      'Late' => 'oa-st-late',
                      'Half Day' => 'oa-st-half',
                      default => 'oa-st-absent',
                  };
                  $dFmt = date('d-m-Y', strtotime((string) $rec['attendance_date']));
                  $dayFmt = date('l', strtotime((string) $rec['attendance_date']));
                  $blob = strtolower($dFmt . ' ' . $dayFmt . ' ' . $stName . ' ' . ($rec['marked_by'] ?? ''));
                ?>
                  <tr class="js-oa-row" data-status="<?= e($stName) ?>" data-search="<?= e($blob) ?>">
                    <td><?= $idx + 1 ?></td>
                    <td><strong><?= e($student['roll_no'] ?? $user['username']) ?></strong></td>
                    <td><?= e($dFmt) ?></td>
                    <td><?= e($dayFmt) ?></td>
                    <td><?= e($rec['marked_by']) ?></td>
                    <td><?= e((string) $meta['weight']) ?></td>
                    <td style="text-align:right;"><span class="<?= e($stCls) ?>"><?= e($stName) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <div class="oa-pager" id="oaPager"></div>
      </div>
    </section>

    <script>
    (function () {
      var tabs = document.querySelectorAll('.js-oa-tab');
      var sumView = document.getElementById('oaSummaryView');
      var yearView = document.getElementById('oaYearlyView');
      var recView = document.getElementById('oaRecordsView');
      var rows = Array.prototype.slice.call(document.querySelectorAll('.js-oa-row'));
      var searchEl = document.getElementById('oaSearch');
      var pager = document.getElementById('oaPager');
      var mode = 'all';
      var pageSize = 10;
      var curPage = 1;

      function draw() {
        if (mode === 'summary') {
          if (sumView) sumView.style.display = '';
          if (yearView) yearView.style.display = 'none';
          if (recView) recView.style.display = 'none';
          return;
        }
        if (mode === 'yearly') {
          if (sumView) sumView.style.display = 'none';
          if (yearView) yearView.style.display = '';
          if (recView) recView.style.display = 'none';
          return;
        }
        if (sumView) sumView.style.display = 'none';
        if (yearView) yearView.style.display = 'none';
        if (recView) recView.style.display = '';
        var q = (searchEl ? searchEl.value : '').trim().toLowerCase();
        var matched = rows.filter(function (tr) {
          var okS = mode === 'all' || tr.getAttribute('data-status') === mode;
          var okQ = !q || (tr.getAttribute('data-search') || '').indexOf(q) !== -1;
          return okS && okQ;
        });
        var totalPages = Math.max(1, Math.ceil(matched.length / pageSize));
        if (curPage > totalPages) curPage = totalPages;
        var st = (curPage - 1) * pageSize;
        rows.forEach(function (tr) { tr.style.display = 'none'; });
        matched.slice(st, st + pageSize).forEach(function (tr) { tr.style.display = ''; });
        if (pager) {
          pager.innerHTML = '';
          if (totalPages > 1) {
            for (var i = 1; i <= totalPages; i++) {
              (function (p) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'oa-pg' + (p === curPage ? ' is-active' : '');
                b.textContent = String(p);
                b.addEventListener('click', function () { curPage = p; draw(); });
                pager.appendChild(b);
              })(i);
            }
          }
        }
      }
      tabs.forEach(function (t) {
        t.addEventListener('click', function () {
          mode = t.getAttribute('data-mode') || 'all';
          tabs.forEach(function (x) { x.classList.remove('is-active'); });
          t.classList.add('is-active');
          curPage = 1;
          draw();
        });
      });
      if (searchEl) searchEl.addEventListener('input', function () { curPage = 1; draw(); });
      draw();
    })();
    </script>
    <?php
    riit_render_footer();
    exit;
}

$courses = $pdo->query('SELECT id, code, name FROM courses ORDER BY code ASC')->fetchAll();

$selectedDate = trim((string) ($_GET['date'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}
$selectedCourse = (int) ($_GET['course_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('attendance.php');
    }

    $attDate = trim((string) ($_POST['attendance_date'] ?? date('Y-m-d')));
    $courseFilter = (int) ($_POST['course_filter'] ?? 0);
    $statuses = $_POST['status'] ?? [];

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $attDate)) {
        riit_flash('error', 'Invalid attendance date.');
        riit_redirect('attendance.php');
    }

    if (is_array($statuses) && !empty($statuses)) {
        $courseLookup = $pdo->prepare('SELECT course_id FROM students WHERE id = ?');
        $upsert = $pdo->prepare(
            'INSERT INTO attendance (student_id, course_id, attendance_date, status, marked_by)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(student_id, attendance_date)
             DO UPDATE SET status = excluded.status, course_id = excluded.course_id, marked_by = excluded.marked_by'
        );
        $pdo->beginTransaction();
        try {
            $saved = 0;
            foreach ($statuses as $studentId => $status) {
                $sid = (int) $studentId;
                $stVal = (string) $status;
                if ($sid <= 0 || !in_array($stVal, RIIT_ATTENDANCE_STATUSES, true)) {
                    continue;
                }
                $courseLookup->execute([$sid]);
                $cid = $courseLookup->fetchColumn();
                $upsert->execute([$sid, $cid ?: null, $attDate, $stVal, (string) $user['username']]);
                $saved++;
            }
            $pdo->commit();
            riit_flash('success', "Attendance saved for {$saved} student(s) on {$attDate}.");
        } catch (Throwable $e) {
            $pdo->rollBack();
            riit_flash('error', 'Could not save attendance.');
        }
    }

    riit_redirect('attendance.php?date=' . urlencode($attDate) . '&course_id=' . $courseFilter);
}

$params = [':d' => $selectedDate];
$sql = 'SELECT s.id, s.roll_no, s.full_name, s.semester, c.code AS course_code,
               a.status AS day_status,
               (SELECT COUNT(*) FROM attendance a2 WHERE a2.student_id = s.id) AS total_days,
               (SELECT COALESCE(SUM(CASE WHEN a3.status IN (\'Present\', \'Late\') THEN 1 WHEN a3.status = \'Half Day\' THEN 0.5 ELSE 0 END), 0) FROM attendance a3 WHERE a3.student_id = s.id) AS present_days
        FROM students s
        LEFT JOIN courses c ON c.id = s.course_id
        LEFT JOIN attendance a ON a.student_id = s.id AND a.attendance_date = :d
        WHERE s.status = \'Active\'';
if ($selectedCourse > 0) {
    $sql .= ' AND s.course_id = :cid';
    $params[':cid'] = $selectedCourse;
}
$sql .= ' ORDER BY s.roll_no ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

riit_render_header('Attendance Tracker', 'attendance', $user, 'Mark daily student attendance and monitor ratios');
?>
<section class="card">
  <div class="card-head">
    <h2 class="card-title">Select Date &amp; Course</h2>
  </div>
  <form method="get" action="attendance.php" class="filter-bar" style="margin-bottom:0;">
    <input type="date" name="date" value="<?= e($selectedDate) ?>">
    <select name="course_id">
      <option value="0">All Courses</option>
      <?php foreach ($courses as $c): ?>
        <option value="<?= e((string) $c['id']) ?>"<?= $selectedCourse === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['code'] . ' — ' . $c['name']) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-primary btn-sm">Load Sheet</button>
    <a href="attendance_sheet.php" class="btn btn-secondary btn-sm">Open Weekly Attendance Sheet &rarr;</a>
  </form>
</section>

<section class="card">
  <div class="card-head">
    <h2 class="card-title">Attendance Sheet &mdash; <?= e(date('d M Y', strtotime($selectedDate))) ?></h2>
    <span class="badge badge-blue"><?= e((string) count($rows)) ?> Active Students</span>
  </div>

  <?php if (empty($rows)): ?>
    <p class="empty-state">No active students found for this filter.</p>
  <?php else: ?>
    <form method="post" action="attendance.php">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="attendance_date" value="<?= e($selectedDate) ?>">
      <input type="hidden" name="course_filter" value="<?= e((string) $selectedCourse) ?>">

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Roll No</th>
              <th>Student Name</th>
              <th>Course</th>
              <th>Mark Status</th>
              <th>Overall %</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $r):
              $cur = (string) ($r['day_status'] ?? 'Present');
              $tot = (int) $r['total_days'];
              $pres = (float) $r['present_days'];
              $pct = $tot > 0 ? round(($pres / $tot) * 100, 1) : 0.0;
              $pctCls = $pct >= 75 ? 'badge-green' : ($pct >= 50 ? 'badge-amber' : 'badge-red');
            ?>
              <tr>
                <td><strong><?= e($r['roll_no']) ?></strong></td>
                <td><?= e($r['full_name']) ?></td>
                <td><span class="badge badge-slate"><?= e($r['course_code'] ?? 'N/A') ?></span></td>
                <td>
                  <div class="actions-row" style="gap:10px;flex-wrap:wrap;">
                    <?php foreach (RIIT_ATTENDANCE_STATUSES as $opt): ?>
                      <label style="display:inline-flex;align-items:center;gap:5px;font-size:0.83rem;cursor:pointer;">
                        <input type="radio" name="status[<?= e((string) $r['id']) ?>]" value="<?= e($opt) ?>"<?= $cur === $opt ? ' checked' : '' ?>>
                        <span><?= e($opt) ?></span>
                      </label>
                    <?php endforeach; ?>
                  </div>
                </td>
                <td>
                  <span class="badge <?= e($pctCls) ?>"><?= e((string) $pct) ?>% (<?= e((string) $pres) ?>/<?= e((string) $tot) ?>)</span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="actions-row" style="margin-top:16px;justify-content:flex-end;">
        <button type="submit" class="btn btn-primary">Save Attendance Sheet</button>
      </div>
    </form>
  <?php endif; ?>
</section>
<?php
riit_render_footer();
