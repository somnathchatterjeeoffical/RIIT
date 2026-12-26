<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

// Accessible & editable by BOTH Admin and Teacher dashboards
$user = riit_require_auth();
$isAdmin = riit_is_admin($user);
$isTeacher = riit_is_teacher($user);

if (!$isAdmin && !$isTeacher) {
    riit_flash('error', 'Access restricted: Fee Structure Management is available to Admin and Teacher dashboards only.');
    riit_redirect('dashboard.php');
}

$pdo = riit_db();

$courses = $pdo->query(
    "SELECT id, code, name, department, duration_years, total_semesters
     FROM courses
     ORDER BY CASE UPPER(code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, code ASC"
)->fetchAll();

$courseById = [];
foreach ($courses as $c) {
    $courseById[(int) $c['id']] = $c;
}

$filterCourseId = (int) ($_GET['course_id'] ?? 0);
if ($filterCourseId > 0 && !isset($courseById[$filterCourseId])) {
    $filterCourseId = 0;
}

// Handle CSV Export (Download icon button)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $expSql = "SELECT f.*, c.code AS course_code, c.name AS course_name
               FROM fee_structures f
               INNER JOIN courses c ON c.id = f.course_id";
    $expParams = [];
    if ($filterCourseId > 0) {
        $expSql .= ' WHERE f.course_id = :cid';
        $expParams[':cid'] = $filterCourseId;
    }
    $expSql .= " ORDER BY CASE UPPER(c.code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, c.code ASC, f.semester ASC";
    $eStmt = $pdo->prepare($expSql);
    $eStmt->execute($expParams);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_Fee_Structure_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Course', 'Program Name', 'Semester', 'Tuition Fee', 'Registration Fee', 'Exam Fee', 'Lab Fee', 'Portal & Library', 'ID Card Fee', 'Total Mandatory', 'Hostel Deposit', 'Bus Transport', 'Updated By', 'Updated At']);
    foreach ($eStmt->fetchAll() as $er) {
        $mand = (int) $er['registration_fee'] + (int) $er['tuition_fee'] + (int) $er['exam_fee'] + (int) $er['lab_fee'] + (int) $er['portal_library_fee'] + (int) $er['id_card_fee'];
        fputcsv($out, [
            $er['course_code'], $er['course_name'], 'Sem ' . $er['semester'],
            $er['tuition_fee'], $er['registration_fee'], $er['exam_fee'], $er['lab_fee'],
            $er['portal_library_fee'], $er['id_card_fee'], $mand,
            $er['hostel_deposit'], $er['transport_fee'], $er['updated_by'], $er['updated_at'],
        ]);
    }
    fclose($out);
    exit;
}

// Handle POST (Create / Update / Delete) — allowed for BOTH Admin & Teacher
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('fee_structure.php');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        $courseId = (int) ($_POST['course_id'] ?? 0);
        $semester = max(1, min(12, (int) ($_POST['semester'] ?? 1)));
        if (!isset($courseById[$courseId])) {
            riit_flash('error', 'Please select a valid Course / Program.');
            riit_redirect('fee_structure.php');
        }

        $num = static fn(string $k): int => max(0, (int) ($_POST[$k] ?? 0));
        $regFee = $num('registration_fee');
        $tuitionFee = $num('tuition_fee');
        $examFee = $num('exam_fee');
        $labFee = $num('lab_fee');
        $portalFee = $num('portal_library_fee');
        $idCardFee = $num('id_card_fee');
        $hostelDep = $num('hostel_deposit');
        $transportFee = $num('transport_fee');
        $dueDate = trim((string) ($_POST['due_date'] ?? ''));
        if ($dueDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
            $dueDate = '';
        }
        $notes = trim((string) ($_POST['notes'] ?? ''));

        $upsert = $pdo->prepare(
            'INSERT INTO fee_structures
               (course_id, semester, registration_fee, tuition_fee, exam_fee, lab_fee, portal_library_fee, id_card_fee, hostel_deposit, transport_fee, due_date, notes, updated_by, updated_at)
             VALUES
               (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT(course_id, semester) DO UPDATE SET
               registration_fee = excluded.registration_fee,
               tuition_fee = excluded.tuition_fee,
               exam_fee = excluded.exam_fee,
               lab_fee = excluded.lab_fee,
               portal_library_fee = excluded.portal_library_fee,
               id_card_fee = excluded.id_card_fee,
               hostel_deposit = excluded.hostel_deposit,
               transport_fee = excluded.transport_fee,
               due_date = excluded.due_date,
               notes = excluded.notes,
               updated_by = excluded.updated_by,
               updated_at = CURRENT_TIMESTAMP'
        );
        $upsert->execute([
            $courseId, $semester, $regFee, $tuitionFee, $examFee, $labFee,
            $portalFee, $idCardFee, $hostelDep, $transportFee, $dueDate, $notes,
            (string) ($user['username'] ?? 'staff'),
        ]);

        $cCode = (string) $courseById[$courseId]['code'];
        $totalMand = $regFee + $tuitionFee + $examFee + $labFee + $portalFee + $idCardFee;
        riit_flash('success', "Saved {$cCode} Semester {$semester} fee structure (₹" . number_format($totalMand) . "). Applied live to student checkout.");
        riit_redirect('fee_structure.php?course_id=' . $courseId);
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare('DELETE FROM fee_structures WHERE id = ?')->execute([$id]);
            riit_flash('success', 'Fee structure entry deleted.');
        }
        riit_redirect('fee_structure.php' . ($filterCourseId > 0 ? '?course_id=' . $filterCourseId : ''));
    }
}

$editing = null;
$editId = (int) ($_GET['edit'] ?? 0);
if ($editId > 0) {
    $eStmt = $pdo->prepare('SELECT * FROM fee_structures WHERE id = ? LIMIT 1');
    $eStmt->execute([$editId]);
    $editing = $eStmt->fetch() ?: null;
}

$params = [];
$sql = 'SELECT f.*, c.code AS course_code, c.name AS course_name, c.duration_years, c.total_semesters
        FROM fee_structures f
        INNER JOIN courses c ON c.id = f.course_id';
if ($filterCourseId > 0) {
    $sql .= ' WHERE f.course_id = :cid';
    $params[':cid'] = $filterCourseId;
}
$sql .= " ORDER BY CASE UPPER(c.code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, c.code ASC, f.semester ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

riit_render_header(
    'Fee Structure',
    'fee_structure',
    $user,
    'View & manage all semester-wise fee structures (BCA & BBA • 4 Years / 8 Semesters)'
);
?>
<style>
  .fs-shell {
    background: #ffffff;
    border: 1px solid #eceef2;
    border-radius: 16px;
    padding: 20px 22px 12px;
    box-shadow: 0 2px 12px rgba(15, 23, 42, 0.03);
  }
  .fs-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 16px;
  }
  .fs-heading {
    margin: 0;
    font-size: 1.08rem;
    font-weight: 700;
    color: #0f172a;
    letter-spacing: -0.01em;
  }
  .fs-heading-sub {
    font-size: 0.76rem;
    color: #64748b;
    margin-top: 2px;
  }
  .fs-controls {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
  }
  .fs-search-wrap {
    position: relative;
    display: flex;
    align-items: center;
  }
  .fs-search-wrap svg {
    position: absolute;
    left: 11px;
    width: 14px;
    height: 14px;
    color: #94a3b8;
    pointer-events: none;
  }
  .fs-search {
    width: 210px;
    height: 36px;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    padding: 0 12px 0 32px;
    font-family: inherit;
    font-size: 0.82rem;
    color: #0f172a;
    background: #f8fafc;
    transition: border-color 0.15s ease, background 0.15s ease;
  }
  .fs-search:focus {
    outline: 0;
    border-color: #205856;
    background: #ffffff;
    box-shadow: 0 0 0 3px rgba(32, 88, 86, 0.1);
  }
  .fs-icon-btn {
    width: 36px;
    height: 36px;
    border-radius: 9px;
    border: 1px solid #e2e8f0;
    background: #ffffff;
    color: #475569;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    cursor: pointer;
    transition: all 0.14s ease;
  }
  .fs-icon-btn:hover { border-color: #205856; color: #205856; background: #fef2f2; }
  .fs-icon-btn svg { width: 15px; height: 15px; }
  .fs-filter-sel {
    height: 36px;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    padding: 0 10px;
    font-family: inherit;
    font-size: 0.8rem;
    font-weight: 600;
    color: #334155;
    background: #ffffff;
    cursor: pointer;
  }
  .fs-filter-sel:focus { outline: 0; border-color: #205856; }
  .fs-create-btn {
    height: 36px;
    padding: 0 15px;
    border: 0;
    border-radius: 9px;
    background: #205856;
    color: #ffffff;
    font-family: inherit;
    font-size: 0.82rem;
    font-weight: 700;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    box-shadow: 0 4px 12px rgba(32, 88, 86, 0.24);
    transition: background 0.15s ease, transform 0.14s ease;
  }
  .fs-create-btn:hover { background: #163d3b; transform: translateY(-1px); }

  /* Crisp Minimal Cark-Style Data Table */
  .fs-table-wrap { overflow-x: auto; }
  table.fs-table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    min-width: 820px;
  }
  table.fs-table thead th {
    background: #f3f4f6;
    color: #475569;
    font-size: 0.74rem;
    font-weight: 600;
    text-align: left;
    padding: 10px 14px;
    border: 0;
    white-space: nowrap;
  }
  table.fs-table thead th:first-child { border-radius: 8px 0 0 8px; }
  table.fs-table thead th:last-child  { border-radius: 0 8px 8px 0; text-align: right; }
  table.fs-table tbody td {
    padding: 12px 14px;
    border-bottom: 1px solid #f1f5f9;
    font-size: 0.83rem;
    color: #334155;
    vertical-align: middle;
  }
  table.fs-table tbody tr:last-child td { border-bottom: 0; }
  table.fs-table tbody tr:hover td { background: #fafbfc; }
  .fs-course-cell {
    display: flex;
    align-items: center;
    gap: 11px;
  }
  .fs-avatar {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.02em;
    flex-shrink: 0;
  }
  .fs-av-bca { background: #dff3f0; color: #205856; }
  .fs-av-bba { background: #dbeafe; color: #1e40af; }
  .fs-av-oth { background: #f1f5f9; color: #334155; }
  .fs-primary-txt { font-weight: 600; color: #0f172a; line-height: 1.25; }
  .fs-sub-txt { font-size: 0.72rem; color: #94a3b8; margin-top: 1px; }
  .fs-amt { font-weight: 700; color: #0f172a; font-variant-numeric: tabular-nums; }
  .fs-status-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 3px 11px;
    border-radius: 999px;
    font-size: 0.7rem;
    font-weight: 700;
    border: 1.2px solid;
    white-space: nowrap;
  }
  .fs-st-active { color: #15803d; border-color: #86efac; background: #f0fdf4; }
  .fs-st-custom { color: #205856; border-color: #8ec7c0; background: #f0f7f6; }
  .fs-row-acts {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    justify-content: flex-end;
  }
  .fs-act-link {
    padding: 4px 10px;
    border-radius: 999px;
    border: 1px solid #e2e8f0;
    background: #ffffff;
    color: #334155;
    font-size: 0.72rem;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
    font-family: inherit;
    transition: all 0.14s ease;
  }
  .fs-act-link:hover { border-color: #205856; color: #205856; background: #fef2f2; }
  .fs-act-del:hover { border-color: #dc2626; color: #dc2626; background: #fef2f2; }

  /* Sleek Modal for + Create / Edit */
  .fs-modal {
    position: fixed;
    inset: 0;
    z-index: 95;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 18px;
    background: rgba(15, 23, 42, 0.52);
    backdrop-filter: blur(4px);
  }
  .fs-modal.is-open { display: flex; }
  .fs-modal-card {
    width: 100%;
    max-width: 680px;
    max-height: 92vh;
    overflow-y: auto;
    background: #ffffff;
    border-radius: 18px;
    padding: 22px 24px 20px;
    box-shadow: 0 28px 60px rgba(15, 23, 42, 0.28);
    animation: fsPop 0.16s ease-out;
  }
  @keyframes fsPop {
    from { opacity: 0; transform: translateY(-6px) scale(0.985); }
    to { opacity: 1; transform: translateY(0) scale(1); }
  }
  .fs-modal-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 16px;
    padding-bottom: 12px;
    border-bottom: 1px solid #f1f5f9;
  }
  .fs-modal-close {
    width: 32px;
    height: 32px;
    border-radius: 8px;
    border: 0;
    background: #f1f5f9;
    color: #475569;
    font-size: 1.2rem;
    cursor: pointer;
    line-height: 1;
  }
  .fs-modal-close:hover { background: #e2e8f0; color: #0f172a; }
</style>

<section class="fs-shell">
  <div class="fs-toolbar">
    <div>
      <h2 class="fs-heading">Semester Fee Schedules</h2>
      <div class="fs-heading-sub">
        <?= e((string) count($rows)) ?> entries &bull; Editable by Admin &amp; Teacher &bull; Live synced to Student Checkout
      </div>
    </div>

    <div class="fs-controls">
      <div class="fs-search-wrap">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
        </svg>
        <input id="fsSearchInput" type="search" class="fs-search" placeholder="Search course, sem, note...">
      </div>

      <form method="get" action="fee_structure.php" style="margin:0;">
        <select name="course_id" class="fs-filter-sel" aria-label="Filter by course" onchange="this.form.submit()">
          <option value="0">All Courses</option>
          <?php foreach ($courses as $c): ?>
            <option value="<?= e((string) $c['id']) ?>"<?= $filterCourseId === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['code']) ?> (<?= e((string) $c['total_semesters']) ?> Sem)</option>
          <?php endforeach; ?>
        </select>
      </form>

      <a href="fee_structure.php?export=csv<?= $filterCourseId > 0 ? '&amp;course_id=' . e((string) $filterCourseId) : '' ?>" class="fs-icon-btn" title="Export CSV" aria-label="Export fee structure CSV">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
          <polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>
        </svg>
      </a>

      <button type="button" id="openFeeModalBtn" class="fs-create-btn">
        <span style="font-size:1rem;line-height:1;">+</span>
        <span>Create</span>
      </button>
    </div>
  </div>

  <div class="fs-table-wrap">
    <table class="fs-table">
      <thead>
        <tr>
          <th>Program &amp; Semester</th>
          <th>Fee Breakdown</th>
          <th>Total Payable</th>
          <th>Updated</th>
          <th>Optional (H / B)</th>
          <th>Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody id="fsTbody">
        <?php if (empty($rows)): ?>
          <tr><td colspan="7" class="empty-state" style="padding:28px;">No fee structures found. Click <strong>+ Create</strong> to add one.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $r):
            $codeU = strtoupper((string) $r['course_code']);
            $avCls = $codeU === 'BCA' ? 'fs-av-bca' : ($codeU === 'BBA' ? 'fs-av-bba' : 'fs-av-oth');
            $mand = (int) $r['registration_fee'] + (int) $r['tuition_fee'] + (int) $r['exam_fee'] + (int) $r['lab_fee'] + (int) $r['portal_library_fee'] + (int) $r['id_card_fee'];
            $isCustom = strtolower((string) $r['updated_by']) !== 'system';
            $searchBlob = strtolower($r['course_code'] . ' ' . $r['course_name'] . ' sem ' . $r['semester'] . ' ' . $r['notes'] . ' ' . $r['updated_by']);
          ?>
            <tr data-search="<?= e($searchBlob) ?>">
              <td>
                <div class="fs-course-cell">
                  <div class="fs-avatar <?= e($avCls) ?>"><?= e($codeU) ?></div>
                  <div>
                    <div class="fs-primary-txt"><?= e($r['course_code']) ?> &mdash; Semester <?= e((string) $r['semester']) ?></div>
                    <div class="fs-sub-txt"><?= e($r['course_name']) ?> &bull; <?= e((string) $r['duration_years']) ?> yrs</div>
                  </div>
                </div>
              </td>
              <td>
                <div style="font-size:0.78rem;color:#334155;">Tuition <strong>&#8377;<?= e(number_format((int) $r['tuition_fee'])) ?></strong> &bull; Reg <strong>&#8377;<?= e(number_format((int) $r['registration_fee'])) ?></strong></div>
                <div class="fs-sub-txt">Exam &#8377;<?= e(number_format((int) $r['exam_fee'])) ?> &bull; Lab &#8377;<?= e(number_format((int) $r['lab_fee'])) ?> &bull; Lib/ID &#8377;<?= e(number_format((int) $r['portal_library_fee'] + (int) $r['id_card_fee'])) ?></div>
              </td>
              <td>
                <div class="fs-amt">&#8377;<?= e(number_format($mand)) ?></div>
                <div class="fs-sub-txt">Mandatory total</div>
              </td>
              <td>
                <div style="font-size:0.79rem;color:#334155;"><?= !empty($r['due_date']) ? 'Due: <strong>' . e(date('d M, Y', strtotime((string) $r['due_date']))) . '</strong>' : e(date('d M, Y', strtotime((string) $r['updated_at']))) ?></div>
                <div class="fs-sub-txt"><?= !empty($r['due_date']) ? '+₹10 penalty / +₹25 RZP per day' : 'by ' . e($r['updated_by']) ?></div>
              </td>
              <td>
                <div style="font-size:0.79rem;color:#475569;">&#8377;<?= e(number_format((int) $r['hostel_deposit'])) ?> / &#8377;<?= e(number_format((int) $r['transport_fee'])) ?></div>
                <div class="fs-sub-txt">Hostel / Bus</div>
              </td>
              <td>
                <span class="fs-status-pill <?= $isCustom ? 'fs-st-custom' : 'fs-st-active' ?>">
                  <?= $isCustom ? 'Updated' : 'Active' ?>
                </span>
              </td>
              <td style="text-align:right;">
                <div class="fs-row-acts">
                  <button
                    type="button"
                    class="fs-act-link js-edit-fee"
                    data-row="<?= e(json_encode([
                        'course_id' => (int) $r['course_id'],
                        'semester' => (int) $r['semester'],
                        'tuition_fee' => (int) $r['tuition_fee'],
                        'registration_fee' => (int) $r['registration_fee'],
                        'exam_fee' => (int) $r['exam_fee'],
                        'lab_fee' => (int) $r['lab_fee'],
                        'portal_library_fee' => (int) $r['portal_library_fee'],
                        'id_card_fee' => (int) $r['id_card_fee'],
                        'hostel_deposit' => (int) $r['hostel_deposit'],
                        'transport_fee' => (int) $r['transport_fee'],
                        'due_date' => (string) ($r['due_date'] ?? ''),
                        'notes' => (string) $r['notes'],
                    ], JSON_UNESCAPED_UNICODE)) ?>"
                  >Edit</button>
                  <form method="post" action="fee_structure.php<?= $filterCourseId > 0 ? '?course_id=' . e((string) $filterCourseId) : '' ?>" style="margin:0;">
                    <?= riit_csrf_field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= e((string) $r['id']) ?>">
                    <button type="submit" class="fs-act-link fs-act-del" onclick="return confirm('Delete <?= e($r['course_code'] . ' Semester ' . $r['semester']) ?> fee structure?');">Delete</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- + Create / Edit Modal Dialog -->
<div id="feeModal" class="fs-modal<?= $editing ? ' is-open' : '' ?>" role="dialog" aria-modal="true" aria-labelledby="feeModalTitle">
  <div class="fs-modal-card">
    <div class="fs-modal-head">
      <div>
        <h2 id="feeModalTitle" style="margin:0;font-size:1.15rem;color:#0f172a;"><?= $editing ? 'Edit Semester Fee Structure' : 'Create / Update Semester Fee' ?></h2>
        <div style="font-size:0.78rem;color:#64748b;margin-top:2px;">Saved fees apply live to student registration &amp; Razorpay checkout.</div>
      </div>
      <button type="button" id="closeFeeModalBtn" class="fs-modal-close" aria-label="Close modal">&times;</button>
    </div>

    <form method="post" action="fee_structure.php" id="feeForm">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="action" value="save">

      <div class="form-grid">
        <div class="form-field">
          <label for="m_course_id">Course / Program *</label>
          <select id="m_course_id" name="course_id" required>
            <?php foreach ($courses as $c): ?>
              <option value="<?= e((string) $c['id']) ?>"<?= (int) ($editing['course_id'] ?? $filterCourseId) === (int) $c['id'] ? ' selected' : '' ?>>
                <?= e($c['code'] . ' — ' . $c['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-field">
          <label for="m_semester">Semester *</label>
          <select id="m_semester" name="semester" required>
            <?php for ($s = 1; $s <= 8; $s++): ?>
              <option value="<?= $s ?>"<?= (int) ($editing['semester'] ?? 1) === $s ? ' selected' : '' ?>>Semester <?= $s ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div class="form-field">
          <label for="m_tuition_fee">Semester Tuition Fee (&#8377;)</label>
          <input id="m_tuition_fee" name="tuition_fee" type="number" min="0" step="1" class="js-mand-fee" value="<?= e((string) ($editing['tuition_fee'] ?? 14000)) ?>" required>
        </div>
        <div class="form-field">
          <label for="m_registration_fee">Registration Fee (&#8377;)</label>
          <input id="m_registration_fee" name="registration_fee" type="number" min="0" step="1" class="js-mand-fee" value="<?= e((string) ($editing['registration_fee'] ?? 1000)) ?>" required>
        </div>
        <div class="form-field">
          <label for="m_exam_fee">Examination Fee (&#8377;)</label>
          <input id="m_exam_fee" name="exam_fee" type="number" min="0" step="1" class="js-mand-fee" value="<?= e((string) ($editing['exam_fee'] ?? 1000)) ?>" required>
        </div>
        <div class="form-field">
          <label for="m_lab_fee">Lab / Practical Fee (&#8377;)</label>
          <input id="m_lab_fee" name="lab_fee" type="number" min="0" step="1" class="js-mand-fee" value="<?= e((string) ($editing['lab_fee'] ?? 1200)) ?>" required>
        </div>
        <div class="form-field">
          <label for="m_portal_library_fee">Portal &amp; Library Fee (&#8377;)</label>
          <input id="m_portal_library_fee" name="portal_library_fee" type="number" min="0" step="1" class="js-mand-fee" value="<?= e((string) ($editing['portal_library_fee'] ?? 200)) ?>" required>
        </div>
        <div class="form-field">
          <label for="m_id_card_fee">ID Card Fee (&#8377;)</label>
          <input id="m_id_card_fee" name="id_card_fee" type="number" min="0" step="1" class="js-mand-fee" value="<?= e((string) ($editing['id_card_fee'] ?? 150)) ?>" required>
        </div>
        <div class="form-field">
          <label for="m_hostel_deposit">Optional Hostel Deposit (&#8377;)</label>
          <input id="m_hostel_deposit" name="hostel_deposit" type="number" min="0" step="1" value="<?= e((string) ($editing['hostel_deposit'] ?? 500)) ?>" required>
        </div>
        <div class="form-field">
          <label for="m_transport_fee">Optional Bus Transport (&#8377;)</label>
          <input id="m_transport_fee" name="transport_fee" type="number" min="0" step="1" value="<?= e((string) ($editing['transport_fee'] ?? 300)) ?>" required>
        </div>
        <div class="form-field">
          <label for="m_due_date">Payment Due Date (Late: &#8377;10 + &#8377;25/day)</label>
          <input id="m_due_date" name="due_date" type="date" value="<?= e((string) ($editing['due_date'] ?? '')) ?>">
        </div>
        <div class="form-field">
          <label for="m_notes">Note (Optional)</label>
          <input id="m_notes" name="notes" type="text" value="<?= e((string) ($editing['notes'] ?? '')) ?>" placeholder="e.g. Effective from 2026–27 session">
        </div>
      </div>

      <div style="margin-top:16px;padding-top:14px;border-top:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div style="font-size:0.88rem;color:#475569;">
          Mandatory Total: <strong id="liveMandTotal" style="color:#205856;font-size:1.05rem;">&#8377;0</strong>
        </div>
        <div class="actions-row" style="gap:8px;">
          <button type="button" id="cancelFeeModalBtn" class="btn btn-secondary btn-sm">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm">Save Fee Structure</button>
        </div>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  var modal = document.getElementById('feeModal');
  var openBtn = document.getElementById('openFeeModalBtn');
  var closeBtn = document.getElementById('closeFeeModalBtn');
  var cancelBtn = document.getElementById('cancelFeeModalBtn');
  var titleEl = document.getElementById('feeModalTitle');
  var inputs = document.querySelectorAll('.js-mand-fee');
  var out = document.getElementById('liveMandTotal');

  function recalc() {
    var sum = 0;
    inputs.forEach(function (el) { sum += Math.max(0, parseInt(el.value, 10) || 0); });
    if (out) out.textContent = '₹' + sum.toLocaleString('en-IN');
  }
  inputs.forEach(function (el) { el.addEventListener('input', recalc); });
  recalc();

  function openModal(title) {
    if (titleEl && title) titleEl.textContent = title;
    if (modal) modal.classList.add('is-open');
    recalc();
  }
  function closeModal() {
    if (modal) modal.classList.remove('is-open');
  }
  if (openBtn) openBtn.addEventListener('click', function () { openModal('Create / Update Semester Fee'); });
  if (closeBtn) closeBtn.addEventListener('click', closeModal);
  if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
  if (modal) modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && modal && modal.classList.contains('is-open')) closeModal(); });

  document.querySelectorAll('.js-edit-fee').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var data = JSON.parse(btn.getAttribute('data-row') || '{}');
      Object.keys(data).forEach(function (k) {
        var el = document.getElementById('m_' + k);
        if (el) el.value = data[k];
      });
      openModal('Edit Semester Fee Structure');
    });
  });

  // Live table search
  var searchBox = document.getElementById('fsSearchInput');
  var rows = document.querySelectorAll('#fsTbody tr[data-search]');
  if (searchBox && rows.length) {
    searchBox.addEventListener('input', function () {
      var q = searchBox.value.trim().toLowerCase();
      rows.forEach(function (tr) {
        var blob = tr.getAttribute('data-search') || '';
        tr.style.display = (!q || blob.indexOf(q) !== -1) ? '' : 'none';
      });
    });
  }
})();
</script>
<?php
riit_render_footer();
