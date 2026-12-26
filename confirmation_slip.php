<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/registration_steps.php';
require_once __DIR__ . '/config/uploads.php';
require_once __DIR__ . '/includes/theme.php';

$user = riit_require_auth();
$pdo = riit_db();
$isStudent = riit_is_student($user);

if ($isStudent) {
    $stmt = $pdo->prepare(
        'SELECT r.*, c.code AS course_code, c.name AS course_name, c.department AS course_department,
                c.duration_years, c.total_semesters, s.id AS stu_id, s.profile_photo, s.admission_date
         FROM student_registrations r
         LEFT JOIN courses c ON c.id = r.course_id
         LEFT JOIN students s ON LOWER(s.roll_no) = LOWER(r.roll_no)
         WHERE r.user_id = ?
         LIMIT 1'
    );
    $stmt->execute([(int) $user['id']]);
} elseif (riit_is_guardian($user)) {
    $ward = riit_guardian_ward($pdo, $user);
    if (!$ward) {
        riit_flash('error', 'No ward linked to this guardian account.');
        riit_redirect('dashboard.php');
    }
    $stmt = $pdo->prepare(
        'SELECT r.*, c.code AS course_code, c.name AS course_name, c.department AS course_department,
                c.duration_years, c.total_semesters, s.id AS stu_id, s.profile_photo, s.admission_date
         FROM student_registrations r
         LEFT JOIN courses c ON c.id = r.course_id
         LEFT JOIN students s ON LOWER(s.roll_no) = LOWER(r.roll_no)
         WHERE LOWER(r.roll_no) = LOWER(?)
         LIMIT 1'
    );
    $stmt->execute([(string) $ward['roll_no']]);
} else {
    $regId = (int) ($_GET['reg_id'] ?? 0);
    $stmt = $pdo->prepare(
        'SELECT r.*, c.code AS course_code, c.name AS course_name, c.department AS course_department,
                c.duration_years, c.total_semesters, s.id AS stu_id, s.profile_photo, s.admission_date
         FROM student_registrations r
         LEFT JOIN courses c ON c.id = r.course_id
         LEFT JOIN students s ON LOWER(s.roll_no) = LOWER(r.roll_no)
         WHERE r.id = ?
         LIMIT 1'
    );
    $stmt->execute([$regId]);
}

$reg = $stmt->fetch();
if (!$reg) {
    riit_flash('error', 'Confirmation slip is not available yet. Complete registration and payment first.');
    riit_redirect('student_registration.php');
}

if (empty($reg['permanent_reg_no']) && (($reg['payment_status'] ?? '') === 'Paid' || ($reg['reg_status'] ?? '') === 'Approved')) {
    $reg['permanent_reg_no'] = riit_generate_permanent_reg_no($pdo, (int) $reg['id']);
}

$details = json_decode((string) ($reg['details_json'] ?? '{}'), true);
if (!is_array($details)) {
    $details = [];
}
$docs = json_decode((string) ($reg['documents_json'] ?? '{}'), true);
if (!is_array($docs)) {
    $docs = [];
}

$courseInfo = !empty($reg['course_code']) ? [
    'code' => (string) $reg['course_code'],
    'name' => (string) $reg['course_name'],
] : null;
$subPack = riit_subjects_for_course($courseInfo);
$majorSubs = is_array($details['major_subjects'] ?? null) ? $details['major_subjects'] : $subPack['major'];
$minorSubs = is_array($details['minor_subjects'] ?? null) ? $details['minor_subjects'] : $subPack['minor'];
$supportSubs = is_array($details['supporting_subjects'] ?? null) ? $details['supporting_subjects'] : [];
$fee = riit_calculate_fee_breakdown($details, $courseInfo);

$permRegNo = (string) ($reg['permanent_reg_no'] ?? '');
$sig = $permRegNo !== '' ? riit_slip_signature($permRegNo, (string) $reg['roll_no']) : '';
$qrUrl = $permRegNo !== '' ? 'qr.php?reg=' . urlencode($permRegNo) . '&sig=' . urlencode($sig) : '';
$verifyUrl = $permRegNo !== '' ? riit_slip_verify_url($permRegNo, (string) $reg['roll_no']) : '';

$photoUrl = null;
if (!empty($reg['profile_photo']) && !empty($reg['stu_id'])) {
    $photoUrl = 'view_upload.php?type=student_photo&sid=' . (int) $reg['stu_id'];
} elseif (!empty($docs['profile_photo']['path'])) {
    $photoUrl = $isStudent
        ? 'view_upload.php?type=doc&field=profile_photo'
        : 'view_upload.php?type=doc&reg_id=' . (int) $reg['id'] . '&field=profile_photo';
}

$isApproved = ($reg['reg_status'] ?? '') === 'Approved';
$isPaid = ($reg['payment_status'] ?? '') === 'Paid';
$initials = strtoupper(substr((string) ($reg['full_name'] ?? 'S'), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Confirmation Slip — <?= e($permRegNo !== '' ? $permRegNo : $reg['roll_no']) ?></title>
  <?= riit_favicon_tag() ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Lora:wght@600;700&display=swap" rel="stylesheet">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    body {
      margin: 0;
      padding: 24px 16px 40px;
      font-family: "Inter", Arial, sans-serif;
      background: #e9eff6;
      color: #0f172a;
      -webkit-font-smoothing: antialiased;
    }
    .toolbar {
      max-width: 860px;
      margin: 0 auto 14px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
    }
    .tb-btn {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 9px 16px;
      border-radius: 10px;
      border: 1.5px solid #cbd5e1;
      background: #fff;
      color: #0f172a;
      font-family: inherit;
      font-size: 0.86rem;
      font-weight: 600;
      text-decoration: none;
      cursor: pointer;
    }
    .tb-btn-primary {
      background: linear-gradient(135deg, #0c52b3, #093e8e);
      border-color: #093e8e;
      color: #fff;
    }
    .slip {
      max-width: 860px;
      margin: 0 auto;
      background: #ffffff;
      border-radius: 14px;
      border: 2px solid #205856;
      box-shadow: 0 18px 42px rgba(22, 61, 59, 0.14);
      overflow: hidden;
    }
    .slip-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 18px;
      padding: 22px 26px;
      background: #205856;
      color: #ffffff;
      border-bottom: 4px solid #163d3b;
    }
    .slip-brand {
      display: flex;
      align-items: center;
      gap: 16px;
      min-width: 0;
    }
    .slip-logo {
      width: 66px;
      height: 66px;
      border-radius: 14px;
      overflow: hidden;
      flex-shrink: 0;
      border: 2px solid #fff;
      background: #ed1c24;
    }
    .slip-logo img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }
    .slip-inst {
      margin: 0;
      font-family: "Lora", Georgia, serif;
      font-size: 1.32rem;
      font-weight: 700;
      line-height: 1.2;
      color: #fff;
    }
    .slip-doc-title {
      margin: 4px 0 0;
      font-size: 0.78rem;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      color: #dff3f0;
      font-weight: 600;
    }
    .verified-stamp {
      padding: 7px 14px;
      border-radius: 10px;
      border: 2px solid #5eead4;
      background: rgba(15, 118, 110, 0.25);
      color: #ccfbf1;
      font-size: 0.76rem;
      font-weight: 800;
      letter-spacing: 0.07em;
      text-transform: uppercase;
      text-align: center;
      white-space: nowrap;
    }
    .slip-body { padding: 22px 26px 26px; }
    .top-summary {
      display: grid;
      grid-template-columns: 112px 1fr 144px;
      gap: 18px;
      align-items: center;
      padding: 16px;
      border-radius: 12px;
      background: #f8fafc;
      border: 1px solid #dce4ef;
      margin-bottom: 18px;
    }
    .slip-photo {
      width: 112px;
      height: 126px;
      border-radius: 10px;
      overflow: hidden;
      border: 2px solid #0d2547;
      background: #e2e8f0;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 2.2rem;
      font-weight: 800;
      color: #0d2547;
    }
    .slip-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .reg-no-pill {
      display: inline-block;
      margin-top: 6px;
      padding: 5px 11px;
      border-radius: 8px;
      background: #f0fdfa;
      border: 1.5px solid #5eead4;
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 0.98rem;
      font-weight: 800;
      color: #0f766e;
    }
    .qr-box {
      text-align: center;
      padding: 8px;
      border-radius: 10px;
      background: #fff;
      border: 1px solid #cbd5e1;
    }
    .qr-box img {
      width: 118px;
      height: 118px;
      display: block;
      margin: 0 auto;
    }
    .qr-caption {
      margin-top: 4px;
      font-size: 0.64rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: #475569;
    }
    .sec-title {
      margin: 16px 0 8px;
      padding: 6px 10px;
      border-left: 4px solid #0c52b3;
      background: #eff6ff;
      font-size: 0.78rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.06em;
      color: #0d2547;
    }
    table { width: 100%; border-collapse: collapse; font-size: 0.84rem; }
    th, td {
      padding: 7px 10px;
      border: 1px solid #e2e8f0;
      text-align: left;
      vertical-align: top;
    }
    th {
      width: 24%;
      background: #f8fafc;
      color: #475569;
      font-weight: 600;
      font-size: 0.79rem;
    }
    .chip {
      display: inline-block;
      padding: 2px 8px;
      margin: 2px 4px 2px 0;
      border-radius: 999px;
      font-size: 0.72rem;
      font-weight: 600;
      background: #dbeafe;
      color: #1e40af;
    }
    .chip-green { background: #ccfbf1; color: #0f766e; }
    .chip-slate { background: #e2e8f0; color: #334155; }
    .sign-row {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 20px;
      margin-top: 30px;
      padding-top: 10px;
    }
    .sign-box {
      text-align: center;
      padding-top: 34px;
      border-top: 1.5px solid #475569;
      font-size: 0.75rem;
      font-weight: 600;
      color: #334155;
    }
    .slip-foot {
      margin-top: 18px;
      padding-top: 10px;
      border-top: 1px dashed #cbd5e1;
      display: flex;
      justify-content: space-between;
      font-size: 0.72rem;
      color: #64748b;
      flex-wrap: wrap;
      gap: 8px;
    }
    @media (max-width: 680px) {
      .top-summary { grid-template-columns: 1fr; text-align: center; }
      .slip-photo { margin: 0 auto; }
      .sign-row { grid-template-columns: 1fr; }
    }
    @media print {
      body { background: #fff; padding: 0; }
      .toolbar { display: none !important; }
      .slip { border: 1.5px solid #0d2547; box-shadow: none; border-radius: 0; max-width: 100%; }
      .slip-header { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
      .sec-title, th, .chip, .verified-stamp, .reg-no-pill { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <a href="student_registration.php" class="tb-btn">&larr; Back to Registration</a>
    <div style="display:flex;gap:8px;">
      <a href="dashboard.php" class="tb-btn">Dashboard</a>
      <button type="button" class="tb-btn tb-btn-primary" onclick="window.print();">Print / Save PDF Confirmation Slip</button>
    </div>
  </div>

  <article class="slip">
    <header class="slip-header">
      <div class="slip-brand">
        <div class="slip-logo"><?= riit_logo_markup() ?></div>
        <div class="slip-logo" style="background:#fff;padding:3px;"><?= riit_knu_logo_markup() ?></div>
        <div>
          <h1 class="slip-inst"><?= e(RIIT_FULL_NAME) ?></h1>
          <p class="slip-doc-title">Official Registration Confirmation Slip &amp; Fee Receipt</p>
        </div>
      </div>
      <div class="verified-stamp">
        <?= $isApproved ? '&#10003; VERIFIED &amp; ACTIVE' : ($isPaid ? '&#10003; PAYMENT VERIFIED' : 'DRAFT SLIP') ?>
      </div>
    </header>

    <div class="slip-body">
      <div class="top-summary">
        <div class="slip-photo">
          <?php if ($photoUrl !== null): ?>
            <img src="<?= e($photoUrl) ?>" alt="Student Profile Photo">
          <?php else: ?>
            <?= e($initials) ?>
          <?php endif; ?>
        </div>
        <div>
          <div style="font-size:1.28rem;font-weight:800;color:#091c38;"><?= e($reg['full_name']) ?></div>
          <div style="font-size:0.86rem;color:#475569;margin-top:2px;">
            Roll No: <strong><?= e($reg['roll_no']) ?></strong> &bull;
            <?= e(($reg['course_code'] ?? 'N/A') . ' — Semester ' . (string) $reg['semester']) ?>
          </div>
          <div class="reg-no-pill">
            <?= e($permRegNo !== '' ? $permRegNo : 'PENDING PAYMENT') ?>
          </div>
          <div style="font-size:0.74rem;color:#64748b;margin-top:5px;">
            Present this printed slip at the RIIT office for physical verification.
          </div>
        </div>
        <div class="qr-box">
          <?php if ($qrUrl !== ''): ?>
            <img src="<?= e($qrUrl) ?>" alt="Student Verification QR Code">
            <div class="qr-caption">Scan to Verify</div>
          <?php else: ?>
            <div style="padding:36px 8px;font-size:0.72rem;color:#64748b;">QR generated after payment</div>
          <?php endif; ?>
        </div>
      </div>

      <h2 class="sec-title">1. Personal &amp; Contact Information</h2>
      <table>
        <tr>
          <th>Full Name</th><td><strong><?= e($reg['full_name']) ?></strong></td>
          <th>Roll Number</th><td><strong><?= e($reg['roll_no']) ?></strong></td>
        </tr>
        <tr>
          <th>Date of Birth</th><td><?= e($reg['dob'] ?: '—') ?></td>
          <th>Gender / Blood</th><td><?= e($reg['gender']) ?> &bull; <?= e((string) ($details['blood_group'] ?? '—')) ?></td>
        </tr>
        <tr>
          <th>Category / Nationality</th><td><?= e((string) ($details['category'] ?? 'General')) ?> &bull; <?= e((string) ($details['nationality'] ?? 'Indian')) ?></td>
          <th>Religion / Language</th><td><?= e((string) ($details['religion'] ?? '—')) ?> &bull; <?= e((string) ($details['mother_tongue'] ?? '—')) ?></td>
        </tr>
        <tr>
          <th>Email Address</th><td><?= e($reg['email']) ?></td>
          <th>Mobile / WhatsApp</th><td><?= e($reg['phone'] ?: '—') ?><?= !empty($details['whatsapp']) ? ' / ' . e((string) $details['whatsapp']) : '' ?></td>
        </tr>
        <tr>
          <th>Present Address</th><td colspan="3"><?= e($reg['address'] ?: '—') ?></td>
        </tr>
        <tr>
          <th>Father / Mother</th><td><?= e((string) ($details['father_name'] ?? '—')) ?> / <?= e((string) ($details['mother_name'] ?? '—')) ?></td>
          <th>Guardian &amp; Phone</th><td><?= e($reg['guardian_name'] ?: '—') ?><?= !empty($reg['guardian_phone']) ? ' (' . e($reg['guardian_phone']) . ')' : '' ?></td>
        </tr>
      </table>

      <h2 class="sec-title">2. Academic Program &amp; Subject Allocation</h2>
      <table>
        <tr>
          <th>Program</th><td colspan="3"><strong><?= e(($reg['course_code'] ?? '') . ' — ' . ($reg['course_name'] ?? 'Not Assigned')) ?></strong> (<?= e($reg['course_department'] ?? 'RIIT') ?>)</td>
        </tr>
        <tr>
          <th>Semester / Session</th><td>Semester <?= e((string) $reg['semester']) ?> &bull; <?= e((string) ($details['batch_year'] ?? date('Y'))) ?></td>
          <th>Admission Mode</th><td><?= e((string) ($details['admission_type'] ?? 'Regular')) ?></td>
        </tr>
        <tr>
          <th>Major (Auto)</th>
          <td colspan="3"><?php foreach ($majorSubs as $m): ?><span class="chip"><?= e($m) ?></span><?php endforeach; ?></td>
        </tr>
        <tr>
          <th>Minor (Auto)</th>
          <td colspan="3"><?php foreach ($minorSubs as $mn): ?><span class="chip chip-green"><?= e($mn) ?></span><?php endforeach; ?></td>
        </tr>
        <tr>
          <th>Supporting (Chosen)</th>
          <td colspan="3">
            <?php if (empty($supportSubs)): ?>
              <span style="color:#64748b;">None selected</span>
            <?php else: ?>
              <?php foreach ($supportSubs as $sp): ?><span class="chip chip-slate"><?= e($sp) ?></span><?php endforeach; ?>
            <?php endif; ?>
          </td>
        </tr>
        <tr>
          <th>Class 10 (Secondary)</th><td><?= e((string) ($details['x_board'] ?? '—')) ?> (<?= e((string) ($details['x_year'] ?? '—')) ?>) &bull; <?= e((string) ($details['x_percent'] ?? '—')) ?></td>
          <th>Class 12 / Prev. Qual.</th><td><?= e($reg['board_university'] ?: '—') ?> (<?= e((string) ($reg['passing_year'] ?? '—')) ?>) &bull; <?= e($reg['percentage'] ?: '—') ?></td>
        </tr>
        <tr>
          <th>Campus Services</th>
          <td colspan="3">
            Hostel: <strong><?= e((string) ($details['hostel_required'] ?? 'No')) ?></strong> &bull;
            Bus Transport: <strong><?= e((string) ($details['transport_required'] ?? 'No')) ?></strong> &bull;
            Library: <strong><?= e((string) ($details['library_access'] ?? 'Yes')) ?></strong> &bull;
            ID Ref: <strong><?= e((string) ($details['govt_id_type'] ?? 'Aadhaar')) ?></strong> <?= !empty($details['govt_id_last4']) ? '****' . e((string) $details['govt_id_last4']) : '' ?>
          </td>
        </tr>
      </table>

      <h2 class="sec-title">3. Fee Payment Verification (Razorpay)</h2>
      <table>
        <?php foreach ($fee['items'] as $item): ?>
          <tr>
            <th colspan="3" style="width:75%;font-weight:500;"><?= e($item['label']) ?></th>
            <td style="text-align:right;"><strong>&#8377;<?= e(number_format((int) $item['amount'])) ?>.00</strong></td>
          </tr>
        <?php endforeach; ?>
        <tr>
          <th colspan="3" style="background:#eff6ff;color:#091c38;font-weight:800;">TOTAL AMOUNT <?= $isPaid ? 'PAID' : 'PAYABLE' ?> (INR)</th>
          <td style="text-align:right;background:#eff6ff;color:#093e8e;font-size:1rem;"><strong>&#8377;<?= e(number_format((int) ($reg['fee_amount'] ?: $fee['total_inr']))) ?>.00</strong></td>
        </tr>
        <tr>
          <th>Payment Status</th><td><strong><?= e($reg['payment_status'] ?? 'Unpaid') ?></strong></td>
          <th>Razorpay Payment ID</th><td><code><?= e($reg['razorpay_payment_id'] ?: '—') ?></code></td>
        </tr>
        <tr>
          <th>Razorpay Order ID</th><td colspan="3"><code><?= e($reg['razorpay_order_id'] ?: '—') ?></code></td>
        </tr>
      </table>

      <div class="sign-row">
        <div class="sign-box">Student Signature</div>
        <div class="sign-box">Verified By (Office Clerk)</div>
        <div class="sign-box">Registrar / Authorised Signatory</div>
      </div>

      <div class="slip-foot">
        <span>Issued on: <?= e(date('d M Y, h:i A')) ?> &bull; System-generated official confirmation slip</span>
        <?php if ($verifyUrl !== ''): ?>
          <span>Verify URL: <code><?= e($verifyUrl) ?></code></span>
        <?php endif; ?>
      </div>
    </div>
  </article>
</body>
</html>
