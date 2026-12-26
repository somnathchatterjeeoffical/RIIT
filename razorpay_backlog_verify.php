<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';

$user = riit_require_auth();
if (!riit_is_student($user)) {
    riit_flash('error', 'Access restricted: backlog exam payment verification is for students.');
    riit_redirect('backlog_management.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
    riit_flash('error', 'Security token mismatch. Please try verifying again.');
    riit_redirect('backlog_exam.php');
}

$pending = $_SESSION['riit_backlog_order'] ?? null;
$userId = (int) ($user['id'] ?? 0);
if (!is_array($pending) || (int) ($pending['user_id'] ?? 0) !== $userId) {
    riit_flash('error', 'No active backlog exam payment order found.');
    riit_redirect('backlog_exam.php');
}

$orderId = trim((string) ($_POST['razorpay_order_id'] ?? ''));
$paymentId = trim((string) ($_POST['razorpay_payment_id'] ?? ''));
$signature = trim((string) ($_POST['razorpay_signature'] ?? ''));

if (empty($pending['order_id']) || $orderId === '' || !hash_equals((string) $pending['order_id'], $orderId)) {
    unset($_SESSION['riit_backlog_order']);
    riit_flash('error', 'Order ID mismatch. Please click Pay Now again to create a fresh Razorpay order.');
    riit_redirect('backlog_exam.php');
}

if (!riit_razorpay_verify_signature($orderId, $paymentId, $signature)) {
    riit_flash('error', 'Razorpay payment signature verification failed.');
    riit_redirect('backlog_exam.php');
}

$pdo = riit_db();
$bid = (int) ($pending['backlog_id'] ?? 0);
$amountPaise = (int) ($pending['amount_paise'] ?? 0);
$label = (string) ($pending['label'] ?? 'Backlog Exam Enrollment');
$ref = (string) ($pending['enrollment_ref'] ?? '');

$pdo->beginTransaction();
try {
    $pdo->prepare(
        'INSERT OR IGNORE INTO payments
           (user_id, registration_id, payment_type, payer_label, order_id, payment_id, signature, amount_paise, currency, status)
         VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $userId,
        'backlog_exam',
        $label,
        $orderId,
        $paymentId,
        $signature,
        $amountPaise,
        'INR',
        'paid',
    ]);

    $pdo->prepare(
        "UPDATE backlog_enrollments
         SET payment_status = 'Paid',
             status = 'Enrolled',
             razorpay_payment_id = ?,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?"
    )->execute([$paymentId, $bid]);

    $pdo->commit();
    unset($_SESSION['riit_backlog_order']);
    riit_set_payment_success_popup(
        'Backlog Exam Enrolled & Paid',
        $amountPaise / 100,
        $paymentId,
        $orderId,
        $label
    );
    riit_flash('success', "Backlog exam enrollment paid! Ref: {$ref} (Payment ID: {$paymentId}).");
} catch (Throwable $e) {
    $pdo->rollBack();
    riit_flash('error', 'Could not record backlog exam payment.');
}
riit_redirect('backlog_exam.php');
