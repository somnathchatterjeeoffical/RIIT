<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';

$user = riit_require_auth();
if (!riit_is_student($user) && !riit_is_guardian($user)) {
    riit_flash('error', 'Access restricted: semester fee verification is for students and guardians only.');
    riit_redirect('dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
    riit_flash('error', 'Security token mismatch. Please try verifying again.');
    riit_redirect('student_fees.php');
}

$pending = $_SESSION['riit_sem_order'] ?? null;
$userId = (int) ($user['id'] ?? 0);
if (!is_array($pending) || (int) ($pending['user_id'] ?? 0) !== $userId) {
    riit_flash('error', 'No active semester fee order found.');
    riit_redirect('student_fees.php');
}

$orderId = trim((string) ($_POST['razorpay_order_id'] ?? ''));
$paymentId = trim((string) ($_POST['razorpay_payment_id'] ?? ''));
$signature = trim((string) ($_POST['razorpay_signature'] ?? ''));

if ($orderId === '' || !hash_equals((string) $pending['order_id'], $orderId)) {
    riit_flash('error', 'Order ID mismatch. Payment verification failed.');
    riit_redirect('student_fees.php');
}

if (!riit_razorpay_verify_signature($orderId, $paymentId, $signature)) {
    riit_flash('error', 'Razorpay payment signature verification failed.');
    riit_redirect('student_fees.php');
}

$pdo = riit_db();
$label = sprintf('%s Sem %d — %s', $pending['course_code'], (int) $pending['semester'], $pending['roll_no']);

try {
    $stmt = $pdo->prepare(
        'INSERT OR IGNORE INTO payments
           (user_id, registration_id, payment_type, payer_label, order_id, payment_id, signature, amount_paise, currency, status)
         VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId,
        'semester_fee',
        $label,
        $orderId,
        $paymentId,
        $signature,
        (int) $pending['amount_paise'],
        'INR',
        'paid',
    ]);
    unset($_SESSION['riit_sem_order']);
    riit_set_payment_success_popup(
        'Semester Fee Paid',
        ((int) $pending['amount_paise']) / 100,
        $paymentId,
        $orderId,
        $label
    );
    riit_flash('success', "Payment successful! {$pending['course_code']} Semester {$pending['semester']} fee paid (ID: {$paymentId}).");
    riit_redirect('student_fees.php?receipt=' . urlencode($paymentId));
} catch (Throwable $e) {
    riit_flash('error', 'Could not record payment. Please contact the RIIT office.');
    riit_redirect('student_fees.php');
}
