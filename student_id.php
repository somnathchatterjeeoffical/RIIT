<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
if (!riit_is_student($user)) {
    riit_flash('error', 'Access restricted: My Student ID is available only on the Student Dashboard.');
    riit_redirect('dashboard.php');
}

$pdo = riit_db();
$student = riit_student_record($pdo, $user);

$regStmt = $pdo->prepare(
    'SELECT permanent_reg_no, reg_status, dob, guardian_name, guardian_phone, address, details_json
     FROM student_registrations
     WHERE user_id = ?
     LIMIT 1'
);
$regStmt->execute([(int) ($user['id'] ?? 0)]);
$reg = $regStmt->fetch() ?: null;

$details = [];
if ($reg && !empty($reg['details_json'])) {
    $decoded = json_decode((string) $reg['details_json'], true);
    if (is_array($decoded)) {
        $details = $decoded;
    }
}

$collegeName = riit_college_setting('college_name', RIIT_FULL_NAME);
$collegeShort = riit_college_setting('short_name', RIIT_SHORT_NAME);
$collegeAddress = riit_college_setting('college_address', 'Raniganj, Paschim Bardhaman, West Bengal – 713347');
$collegePhone = riit_college_setting('college_phone', '+91 341-000-0000');
$collegeEmail = riit_college_setting('college_email', 'office@riit.edu.in');
$affiliatedUniv = riit_college_setting('affiliated_university', 'Kazi Nazrul University (KNU)');
$principalName = riit_college_setting('principal_name', 'Dr. Subrata Sengupta');

$rollNo = (string) ($student['roll_no'] ?? $user['username']);
$fullName = (string) ($student['full_name'] ?? $user['full_name']);
$permRegNo = (string) ($reg['permanent_reg_no'] ?? '');
$admDate = (string) ($student['admission_date'] ?? date('Y-m-d'));
$admYear = (int) date('Y', strtotime($admDate));
$durYears = max(1, (int) ($student['duration_years'] ?? 3));
$validThru = '30 Jun ' . ($admYear + $durYears);
$photoUrl = ($student && !empty($student['profile_photo']))
    ? 'view_upload.php?type=student_photo&sid=' . (int) $student['id']
    : null;
$qrUrl = $permRegNo !== ''
    ? 'qr.php?reg=' . urlencode($permRegNo) . '&sig=' . urlencode(riit_slip_signature($permRegNo, $rollNo))
    : null;

$dob = (string) ($reg['dob'] ?? '');
$bloodGroup = (string) ($details['blood_group'] ?? '');
$guardianName = (string) ($reg['guardian_name'] ?? ($details['father_name'] ?? ''));
$guardianPhone = (string) ($reg['guardian_phone'] ?? '');
$address = (string) ($reg['address'] ?? '');

riit_render_header('My Student ID', 'student_id', $user, 'Official digital & printable identity card for ' . $rollNo);
?>
<style>
  .id-stage {
    display: flex;
    flex-wrap: wrap;
    gap: 24px;
    justify-content: center;
    padding: 10px 0 18px;
  }
  .id-card {
    width: 340px;
    min-height: 492px;
    background: #ffffff;
    border-radius: 18px;
    border: 2px solid #205856;
    overflow: hidden;
    box-shadow: 0 18px 38px rgba(22, 61, 59, 0.14);
    display: flex;
    flex-direction: column;
    position: relative;
  }
  .id-card-head {
    background: #205856;
    color: #ffffff;
    padding: 16px 16px 14px;
    text-align: center;
    border-bottom: 4px solid #163d3b;
  }
  .id-head-brand {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    margin-bottom: 6px;
  }
  .id-logo-box {
    width: 44px;
    height: 44px;
    border-radius: 10px;
    background: #ffffff;
    border: 1.5px solid rgba(255, 255, 255, 0.9);
    overflow: hidden;
    flex-shrink: 0;
  }
  .id-logo-box img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .id-inst-name {
    font-family: "Lora", Georgia, serif;
    font-size: 0.88rem;
    font-weight: 700;
    line-height: 1.22;
    text-align: left;
  }
  .id-inst-sub {
    font-size: 0.64rem;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    opacity: 0.9;
    margin-top: 2px;
  }
  .id-ribbon {
    display: inline-block;
    margin-top: 6px;
    padding: 3px 14px;
    border-radius: 999px;
    background: #ffffff;
    color: #205856;
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.09em;
    text-transform: uppercase;
  }
  .id-body {
    flex: 1;
    padding: 18px 18px 14px;
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
  }
  .id-photo {
    width: 108px;
    height: 122px;
    border-radius: 12px;
    border: 3px solid #205856;
    background: #f0f7f6;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 2.3rem;
    font-weight: 800;
    color: #205856;
    box-shadow: 0 8px 18px rgba(22, 61, 59, 0.14);
    margin-bottom: 10px;
  }
  .id-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .id-stu-name {
    font-family: "Lora", Georgia, serif;
    font-size: 1.18rem;
    font-weight: 700;
    color: #163d3b;
    line-height: 1.25;
  }
  .id-stu-course {
    margin-top: 3px;
    font-size: 0.78rem;
    font-weight: 700;
    color: #205856;
  }
  .id-code-pill {
    margin-top: 8px;
    padding: 5px 14px;
    border-radius: 8px;
    background: #f0f7f6;
    border: 1.5px solid #b8ddd9;
    font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
    font-size: 0.9rem;
    font-weight: 800;
    color: #163d3b;
    letter-spacing: 0.04em;
  }
  .id-fields {
    width: 100%;
    margin-top: 12px;
    border-top: 1px dashed #cddbd9;
    padding-top: 10px;
    text-align: left;
    font-size: 0.76rem;
    display: grid;
    gap: 5px;
  }
  .id-frow {
    display: flex;
    justify-content: space-between;
    gap: 8px;
  }
  .id-frow span.k { color: #64748b; font-weight: 600; flex-shrink: 0; }
  .id-frow span.v { color: #132625; font-weight: 700; text-align: right; word-break: break-word; }
  .id-foot {
    background: #163d3b;
    color: #ffffff;
    padding: 9px 14px;
    font-size: 0.68rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
  }
  .id-back-body {
    flex: 1;
    padding: 18px 20px;
    font-size: 0.78rem;
    color: #132625;
    display: flex;
    flex-direction: column;
    gap: 12px;
  }
  .id-back-box {
    background: #f4f8f7;
    border: 1px solid #f1d4d4;
    border-radius: 10px;
    padding: 10px 12px;
  }
  .id-back-box h4 {
    margin: 0 0 6px;
    font-size: 0.72rem;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: #205856;
  }
  .id-qr-wrap {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    padding: 8px;
    background: #ffffff;
    border: 1.5px solid #dce6e5;
    border-radius: 12px;
  }
  .id-qr-wrap img { width: 112px; height: 112px; display: block; object-fit: contain; }
  .id-sig-line {
    margin-top: auto;
    padding-top: 22px;
    text-align: center;
  }
  .id-sig-rule {
    border-top: 1.5px solid #163d3b;
    width: 170px;
    margin: 0 auto 4px;
  }
  @media print {
    @page { size: A4 portrait; margin: 12mm; }
    .sidebar, .topbar, .app-footer, .no-print, .flash { display: none !important; }
    .main-area, .content { margin: 0 !important; padding: 0 !important; background: #fff !important; }
    .id-stage { gap: 18px !important; padding-top: 10px !important; }
    .id-card { box-shadow: none !important; break-inside: avoid; page-break-inside: avoid; }
  }
</style>

<div class="card no-print" style="margin-bottom:16px;">
  <div class="card-head" style="margin-bottom:0;">
    <div>
      <h2 class="card-title">Official Student Identity Card</h2>
      <div style="font-size:0.82rem;color:#536b6a;margin-top:2px;">
        Student ID: <strong><?= e($rollNo) ?></strong>
        <?php if ($permRegNo !== ''): ?>
          &bull; Perm. Reg. No: <code><?= e($permRegNo) ?></code>
        <?php endif; ?>
      </div>
    </div>
    <div class="actions-row" style="gap:8px;">
      <button type="button" onclick="window.print();" class="btn btn-primary btn-sm">Print Student ID Card</button>
      <a href="students.php" class="btn btn-secondary btn-sm">Update Photo</a>
      <a href="dashboard.php" class="btn btn-secondary btn-sm">Back to Dashboard</a>
    </div>
  </div>
</div>

<div class="id-stage">
  <!-- FRONT SIDE -->
  <article class="id-card" aria-label="Student ID Card Front">
    <header class="id-card-head">
      <div class="id-head-brand">
        <div class="id-logo-box"><?= riit_logo_markup() ?></div>
        <div style="flex:1;min-width:0;">
          <div class="id-inst-name"><?= e($collegeName) ?></div>
          <div class="id-inst-sub">Affiliated to <?= e($affiliatedUniv) ?></div>
        </div>
        <div class="id-logo-box" style="padding:2px;"><?= riit_knu_logo_markup() ?></div>
      </div>
      <div class="id-ribbon">Student Identity Card</div>
    </header>

    <div class="id-body">
      <div class="id-photo">
        <?php if ($photoUrl !== null): ?>
          <img src="<?= e($photoUrl) ?>" alt="Student Photo">
        <?php else: ?>
          <?= e(strtoupper(substr($fullName, 0, 1))) ?>
        <?php endif; ?>
      </div>

      <div class="id-stu-name"><?= e($fullName) ?></div>
      <div class="id-stu-course">
        <?= e(($student['course_code'] ?? 'RIIT') . ' — Semester ' . (string) ($student['semester'] ?? 1)) ?>
      </div>

      <div class="id-code-pill">ID: <?= e($rollNo) ?></div>

      <div class="id-fields">
        <?php if ($permRegNo !== ''): ?>
          <div class="id-frow"><span class="k">Reg. No</span><span class="v"><?= e($permRegNo) ?></span></div>
        <?php endif; ?>
        <div class="id-frow"><span class="k">Department</span><span class="v"><?= e($student['course_department'] ?? $collegeShort) ?></span></div>
        <?php if ($dob !== ''): ?>
          <div class="id-frow"><span class="k">Date of Birth</span><span class="v"><?= e(date('d M Y', strtotime($dob))) ?></span></div>
        <?php endif; ?>
        <?php if ($bloodGroup !== ''): ?>
          <div class="id-frow"><span class="k">Blood Group</span><span class="v" style="color:#b91c1c;"><?= e($bloodGroup) ?></span></div>
        <?php endif; ?>
        <div class="id-frow"><span class="k">Phone</span><span class="v"><?= e(($student['phone'] ?? '') !== '' ? (string) $student['phone'] : 'Not provided') ?></span></div>
        <div class="id-frow"><span class="k">Email</span><span class="v"><?= e($student['email'] ?? $user['email']) ?></span></div>
        <div class="id-frow"><span class="k">Status</span><span class="v" style="color:#0f766e;"><?= e($student['status'] ?? 'Active') ?></span></div>
      </div>
    </div>

    <footer class="id-foot">
      <span>Issued: <?= e(date('M Y', strtotime($admDate))) ?></span>
      <span>Valid Thru: <strong><?= e($validThru) ?></strong></span>
    </footer>
  </article>

  <!-- BACK SIDE -->
  <article class="id-card" aria-label="Student ID Card Back">
    <header class="id-card-head" style="padding:12px 16px;">
      <div style="font-weight:800;font-size:0.84rem;letter-spacing:0.08em;text-transform:uppercase;">Identity Verification &amp; Info</div>
      <div class="id-inst-sub"><?= e($collegeShort) ?> &bull; Official Campus Card</div>
    </header>

    <div class="id-back-body">
      <div class="id-back-box">
        <h4>Guardian &amp; Emergency Contact</h4>
        <div class="id-fields" style="border-top:0;padding-top:0;margin-top:0;">
          <div class="id-frow"><span class="k">Guardian</span><span class="v"><?= e($guardianName !== '' ? $guardianName : 'Not provided') ?></span></div>
          <div class="id-frow"><span class="k">Emergency No.</span><span class="v"><?= e($guardianPhone !== '' ? $guardianPhone : 'Not provided') ?></span></div>
          <?php if ($address !== ''): ?>
            <div class="id-frow"><span class="k">Address</span><span class="v" style="font-weight:600;"><?= e($address) ?></span></div>
          <?php endif; ?>
        </div>
      </div>

      <div class="id-qr-wrap">
        <?php if ($qrUrl !== null): ?>
          <img src="<?= e($qrUrl) ?>" alt="Student Verification QR">
          <div style="font-size:0.68rem;font-weight:700;color:#0f766e;">Scan to Verify Official Record</div>
        <?php else: ?>
          <div style="padding:14px 8px;text-align:center;font-size:0.74rem;color:#64748b;">
            Complete your Student Registration form to activate the verified QR code on this ID card.
          </div>
          <a href="student_registration.php" class="btn btn-primary btn-sm no-print">Complete Registration</a>
        <?php endif; ?>
      </div>

      <div style="font-size:0.7rem;color:#475569;line-height:1.45;text-align:center;">
        If found, please return this card to:<br>
        <strong style="color:#163d3b;"><?= e($collegeName) ?></strong><br>
        <?= e($collegeAddress) ?><br>
        <?= e($collegePhone) ?> &bull; <?= e($collegeEmail) ?>
      </div>

      <div class="id-sig-line">
        <div style="font-family:'Lora',Georgia,serif;font-style:italic;font-size:0.86rem;color:#163d3b;margin-bottom:2px;"><?= e($principalName) ?></div>
        <div class="id-sig-rule"></div>
        <div style="font-size:0.68rem;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:#64748b;">Principal / Issuing Authority</div>
      </div>
    </div>

    <footer class="id-foot" style="justify-content:center;">
      <span>Property of <?= e($collegeName) ?></span>
    </footer>
  </article>
</div>
<?php
riit_render_footer();
