<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';

$user = riit_require_auth();
if (!riit_is_student($user)) {
    riit_flash('error', 'Payment verification is only available for student registrations.');
    riit_redirect('student_registration.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    riit_redirect('student_registration.php?step=25');
}

if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
    riit_flash('error', 'Security token expired. Please try verifying again.');
    riit_redirect('student_registration.php?step=25');
}

$orderId = trim((string) ($_POST['razorpay_order_id'] ?? ''));
$paymentId = trim((string) ($_POST['razorpay_payment_id'] ?? ''));
$signature = trim((string) ($_POST['razorpay_signature'] ?? ''));

$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);

$regStmt = $pdo->prepare('SELECT * FROM student_registrations WHERE user_id = ? LIMIT 1');
$regStmt->execute([$userId]);
$reg = $regStmt->fetch();

if (!$reg) {
    riit_flash('error', 'No registration record found for your account.');
    riit_redirect('student_registration.php?step=1');
}

// Match against the exact server-stored Razorpay order ID for this student
if ($orderId === '' || $reg['razorpay_order_id'] === '' || !hash_equals((string) $reg['razorpay_order_id'], $orderId)) {
    riit_flash('error', 'Payment order mismatch. Please initiate a fresh Razorpay payment.');
    riit_redirect('student_registration.php?step=25');
}

if (!riit_razorpay_verify_signature($orderId, $paymentId, $signature)) {
    riit_flash('error', 'Razorpay payment signature verification failed.');
    riit_redirect('student_registration.php?step=25');
}

$amountPaise = max(100, ((int) $reg['fee_amount']) * 100);

$pdo->beginTransaction();
try {
    $payStmt = $pdo->prepare(
        'INSERT OR IGNORE INTO payments (user_id, registration_id, order_id, payment_id, signature, amount_paise, currency, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $payStmt->execute([$userId, (int) $reg['id'], $orderId, $paymentId, $signature, $amountPaise, 'INR', 'paid']);

    $permNo = riit_generate_permanent_reg_no($pdo, (int) $reg['id']);

    $updStmt = $pdo->prepare(
        "UPDATE student_registrations
         SET payment_status = 'Paid',
             razorpay_payment_id = ?,
             permanent_reg_no = ?,
             reg_status = CASE WHEN reg_status = 'Approved' THEN 'Approved' ELSE 'Paid' END,
             current_step = 25,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ? AND user_id = ?"
    );
    $updStmt->execute([$paymentId, $permNo, (int) $reg['id'], $userId]);

    $pdo->commit();
    riit_set_payment_success_popup(
        'Student Registration Fee Paid',
        $amountPaise / 100,
        $paymentId,
        $orderId,
        'Permanent Reg No: ' . $permNo
    );
    riit_flash('success', 'Payment verified! Permanent Registration Number issued: ' . $permNo);
    riit_redirect('student_registration.php?paid=1#payment-section');
} catch (Throwable $e) {
    $pdo->rollBack();
    riit_flash('error', 'Could not record payment verification. Please contact the RIIT office.');
    riit_redirect('student_registration.php?step=25');
}
