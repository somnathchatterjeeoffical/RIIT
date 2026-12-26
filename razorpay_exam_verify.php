<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';

$user = riit_require_auth();
if (!riit_is_student($user)) {
    riit_flash('error', 'Access restricted: exam enrollment payment verification is for students only.');
    riit_redirect('dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
    riit_flash('error', 'Security token mismatch. Please try verifying again.');
    riit_redirect('exam_enrollment.php');
}

$pending = $_SESSION['riit_exam_order'] ?? null;
$userId = (int) ($user['id'] ?? 0);
if (!is_array($pending) || (int) ($pending['user_id'] ?? 0) !== $userId) {
    riit_flash('error', 'No active exam enrollment order found.');
    riit_redirect('exam_enrollment.php');
}

$orderId = trim((string) ($_POST['razorpay_order_id'] ?? ''));
$paymentId = trim((string) ($_POST['razorpay_payment_id'] ?? ''));
$signature = trim((string) ($_POST['razorpay_signature'] ?? ''));

if ($orderId === '' || !hash_equals((string) $pending['order_id'], $orderId)) {
    riit_flash('error', 'Order ID mismatch. Payment verification failed.');
    riit_redirect('exam_enrollment.php');
}

if (!riit_razorpay_verify_signature($orderId, $paymentId, $signature)) {
    riit_flash('error', 'Razorpay payment signature verification failed.');
    riit_redirect('exam_enrollment.php');
}

$pdo = riit_db();
$enrollId = (int) ($pending['enrollment_id'] ?? 0);
$enrollRef = (string) ($pending['enrollment_ref'] ?? '');
$label = sprintf(
    'EXAM %s Sem %d — %s (ABC: %s)',
    $pending['course_code'],
    (int) $pending['semester'],
    $pending['permanent_reg_no'],
    $pending['abc_id']
);

$pdo->beginTransaction();
try {
    $pdo->prepare(
        'INSERT OR IGNORE INTO payments
           (user_id, registration_id, payment_type, payer_label, order_id, payment_id, signature, amount_paise, currency, status)
         VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $userId,
        'exam_enrollment',
        $label,
        $orderId,
        $paymentId,
        $signature,
        (int) $pending['amount_paise'],
        'INR',
        'paid',
    ]);

    $pdo->prepare(
        "UPDATE exam_enrollments
         SET payment_status = 'Paid',
             status = 'Submitted',
             razorpay_payment_id = ?,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ? AND user_id = ?"
    )->execute([$paymentId, $enrollId, $userId]);

    $pdo->commit();
    unset($_SESSION['riit_exam_order']);
    riit_set_payment_success_popup(
        'Exam Enrollment Fee Paid',
        ((int) $pending['amount_paise']) / 100,
        $paymentId,
        $orderId,
        $label
    );
    riit_flash('success', "Exam Enrollment Submitted & Paid! Ref: {$enrollRef} (Payment ID: {$paymentId}).");
    riit_redirect('exam_enrollment.php?slip=' . urlencode($enrollRef));
} catch (Throwable $e) {
    $pdo->rollBack();
    riit_flash('error', 'Could not record exam payment. Please contact the RIIT examination cell.');
    riit_redirect('exam_enrollment.php');
}
