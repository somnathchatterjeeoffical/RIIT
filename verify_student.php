<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/uploads.php';
require_once __DIR__ . '/includes/theme.php';

$permRegNo = trim((string) ($_GET['reg'] ?? ''));
$sig = trim((string) ($_GET['sig'] ?? ''));

$pdo = riit_db();
$record = null;
$verified = false;

if ($permRegNo !== '' && $sig !== '') {
    $stmt = $pdo->prepare(
        'SELECT r.*, c.code AS course_code, c.name AS course_name, c.department AS course_department,
                s.profile_photo, s.id AS stu_id, s.status AS stu_status
         FROM student_registrations r
         LEFT JOIN courses c ON c.id = r.course_id
         LEFT JOIN students s ON LOWER(s.roll_no) = LOWER(r.roll_no)
         WHERE r.permanent_reg_no = ?
         LIMIT 1'
    );
    $stmt->execute([$permRegNo]);
    $row = $stmt->fetch();
    if ($row && hash_equals(riit_slip_signature($permRegNo, (string) $row['roll_no']), $sig)) {
        $record = $row;
        $verified = true;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Student Verification — <?= e(RIIT_SHORT_NAME) ?> CMS</title>
  <?= riit_favicon_tag() ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Lora:wght@600;700&display=swap" rel="stylesheet">
  <?php riit_app_styles(); ?>
</head>
<body style="background:#edf2f7;padding:28px 16px;">
  <main style="max-width:640px;margin:0 auto;">
    <div class="card" style="padding:26px;">
      <div style="display:flex;align-items:center;gap:14px;padding-bottom:16px;margin-bottom:18px;border-bottom:1px solid #e2e8f0;">
        <div style="width:54px;height:54px;border-radius:13px;overflow:hidden;border:1.5px solid #cbd5e1;background:#ed1c24;flex-shrink:0;">
          <?= riit_logo_markup() ?>
        </div>
        <div>
          <div style="font-family:var(--font-serif);font-size:1.2rem;font-weight:700;color:#091c38;"><?= e(RIIT_FULL_NAME) ?></div>
          <div style="font-size:0.8rem;color:#64748b;">Official QR Confirmation Slip Verification</div>
        </div>
      </div>

      <?php if (!$verified || !$record): ?>
        <div class="flash flash-error">
          <strong>Verification Failed:</strong> This QR code or Permanent Registration Number is invalid or could not be verified.
        </div>
        <a href="index.php" class="btn btn-primary btn-sm">Go to RIIT Portal</a>
      <?php else: ?>
        <?php $isApproved = ($record['reg_status'] ?? '') === 'Approved'; ?>
        <div class="flash <?= $isApproved ? 'flash-success' : '' ?>" style="<?= $isApproved ? '' : 'background:#eff6ff;border:1px solid #93c5fd;color:#1e40af;' ?>">
          <strong><?= $isApproved ? '✓ VERIFIED &amp; ACTIVE STUDENT' : '✓ PAYMENT VERIFIED (PENDING FINAL APPROVAL)' ?></strong>
          &mdash; Official RIIT record matched.
        </div>

        <div class="table-wrap">
          <table>
            <tbody>
              <tr><th style="width:38%;">Permanent Registration No</th><td><strong style="color:#0f766e;font-family:monospace;font-size:1rem;"><?= e($record['permanent_reg_no']) ?></strong></td></tr>
              <tr><th>Roll Number</th><td><strong><?= e($record['roll_no']) ?></strong></td></tr>
              <tr><th>Student Name</th><td><strong><?= e($record['full_name']) ?></strong></td></tr>
              <tr><th>Course / Program</th><td><?= e(($record['course_code'] ?? '') . ' — ' . ($record['course_name'] ?? 'N/A')) ?></td></tr>
              <tr><th>Semester</th><td>Semester <?= e((string) $record['semester']) ?></td></tr>
              <tr><th>Fee Payment Status</th><td><span class="badge <?= ($record['payment_status'] ?? '') === 'Paid' ? 'badge-green' : 'badge-amber' ?>"><?= e($record['payment_status'] ?? 'Unpaid') ?></span> (&#8377;<?= e(number_format((int) ($record['fee_amount'] ?? 0))) ?>)</td></tr>
              <tr><th>Razorpay Payment ID</th><td><code><?= e($record['razorpay_payment_id'] ?: '—') ?></code></td></tr>
              <tr><th>Registration Status</th><td><span class="badge <?= $isApproved ? 'badge-green' : 'badge-blue' ?>"><?= e($record['reg_status']) ?></span></td></tr>
            </tbody>
          </table>
        </div>

        <div class="actions-row" style="margin-top:18px;justify-content:space-between;">
          <span style="font-size:0.75rem;color:#64748b;">Verified on <?= e(date('d M Y, h:i A')) ?></span>
          <a href="index.php" class="btn btn-secondary btn-sm">Portal Sign In</a>
        </div>
      <?php endif; ?>
    </div>
  </main>
</body>
</html>
