<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';

$user = riit_require_auth();
if (!riit_is_student($user)) {
    riit_flash('error', 'Access restricted: Academic-cum-Enrollment payment verification is for students only.');
    riit_redirect('dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
    riit_flash('error', 'Security token mismatch. Please try verifying again.');
    riit_redirect('academic_enrollment.php');
}

$pending = $_SESSION['riit_ace_order'] ?? null;
$userId = (int) ($user['id'] ?? 0);
if (!is_array($pending) || (int) ($pending['user_id'] ?? 0) !== $userId) {
    riit_flash('error', 'No active Academic-cum-Enrollment payment order found.');
    riit_redirect('academic_enrollment.php');
}

$orderId = trim((string) ($_POST['razorpay_order_id'] ?? ''));
$paymentId = trim((string) ($_POST['razorpay_payment_id'] ?? ''));
$signature = trim((string) ($_POST['razorpay_signature'] ?? ''));

if ($orderId === '' || !hash_equals((string) $pending['order_id'], $orderId)) {
    riit_flash('error', 'Order ID mismatch. Payment verification failed.');
    riit_redirect('academic_enrollment.php');
}

if (!riit_razorpay_verify_signature($orderId, $paymentId, $signature)) {
    riit_flash('error', 'Razorpay payment signature verification failed.');
    riit_redirect('academic_enrollment.php');
}

$pdo = riit_db();
$eid = (int) ($pending['enrollment_id'] ?? 0);
$ref = (string) ($pending['enrollment_ref'] ?? '');
$label = sprintf(
    'ACADEMIC %s Sem %d — %s (%s)',
    $pending['course_code'],
    (int) $pending['semester'],
    $pending['permanent_reg_no'] !== '' ? $pending['permanent_reg_no'] : $pending['roll_no'],
    $ref
);

$pdo->beginTransaction();
try {
    $pdo->prepare(
        'INSERT OR IGNORE INTO payments
           (user_id, registration_id, payment_type, payer_label, order_id, payment_id, signature, amount_paise, currency, status)
         VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $userId,
        'academic_enrollment',
        $label,
        $orderId,
        $paymentId,
        $signature,
        (int) $pending['amount_paise'],
        'INR',
        'paid',
    ]);

    $pdo->prepare(
        "UPDATE academic_enrollments
         SET payment_status = 'Paid',
             status = 'Submitted',
             razorpay_payment_id = ?,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ? AND user_id = ?"
    )->execute([$paymentId, $eid, $userId]);

    $pdo->commit();
    unset($_SESSION['riit_ace_order']);
    riit_set_payment_success_popup(
        'Academic-cum-Enrollment Paid',
        ((int) $pending['amount_paise']) / 100,
        $paymentId,
        $orderId,
        $label
    );
    riit_flash('success', "Academic-cum-Enrollment Submitted & Paid! Ref: {$ref} (Payment ID: {$paymentId}).");
    riit_redirect('academic_enrollment.php?slip=' . urlencode($ref));
} catch (Throwable $e) {
    $pdo->rollBack();
    riit_flash('error', 'Could not record payment. Please contact the RIIT office.');
    riit_redirect('academic_enrollment.php');
}
