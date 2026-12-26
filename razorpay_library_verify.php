<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';

$user = riit_require_auth();
if (!riit_is_student($user)) {
    riit_flash('error', 'Access restricted: online library payment verification is for students.');
    riit_redirect('library.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
    riit_flash('error', 'Security token mismatch. Please try verifying again.');
    riit_redirect('library.php');
}

$pending = $_SESSION['riit_lib_order'] ?? null;
$userId = (int) ($user['id'] ?? 0);
if (!is_array($pending) || (int) ($pending['user_id'] ?? 0) !== $userId) {
    riit_flash('error', 'No active library payment order found.');
    riit_redirect('library.php');
}

$orderId = trim((string) ($_POST['razorpay_order_id'] ?? ''));
$paymentId = trim((string) ($_POST['razorpay_payment_id'] ?? ''));
$signature = trim((string) ($_POST['razorpay_signature'] ?? ''));

if (empty($pending['order_id']) || $orderId === '' || !hash_equals((string) $pending['order_id'], $orderId)) {
    unset($_SESSION['riit_lib_order']);
    riit_flash('error', 'Order ID mismatch. Please click Pay again to create a fresh Razorpay order.');
    riit_redirect('library.php');
}

if (!riit_razorpay_verify_signature($orderId, $paymentId, $signature)) {
    riit_flash('error', 'Razorpay payment signature verification failed.');
    riit_redirect('library.php');
}

$pdo = riit_db();
$kind = (string) ($pending['kind'] ?? 'membership');
$issueId = (int) ($pending['issue_id'] ?? 0);
$amountPaise = (int) ($pending['amount_paise'] ?? 0);
$label = (string) ($pending['label'] ?? 'RIIT Library Payment');

$pdo->beginTransaction();
try {
    $pdo->prepare(
        'INSERT OR IGNORE INTO payments
           (user_id, registration_id, payment_type, payer_label, order_id, payment_id, signature, amount_paise, currency, status)
         VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $userId,
        $kind === 'fine' ? 'library_fine' : 'library_membership',
        $label,
        $orderId,
        $paymentId,
        $signature,
        $amountPaise,
        'INR',
        'paid',
    ]);

    if ($kind === 'fine' && $issueId > 0) {
        $pdo->prepare("UPDATE library_issues SET fine_amount=?, fine_status='Paid' WHERE id=? AND (user_id=? OR LOWER(roll_no)=LOWER(?))")
            ->execute([round($amountPaise / 100, 2), $issueId, $userId, (string) ($user['username'] ?? '')]);
    }

    $pdo->commit();
    unset($_SESSION['riit_lib_order']);
    $rupees = number_format($amountPaise / 100, 2);
    riit_set_payment_success_popup(
        $kind === 'fine' ? 'Library Late Fine Paid' : 'Library Membership Paid',
        $amountPaise / 100,
        $paymentId,
        $orderId,
        $label
    );
    riit_flash('success', "Library payment successful (₹{$rupees})! Payment ID: {$paymentId}. Recorded in Razorpay Wallet.");
} catch (Throwable $e) {
    $pdo->rollBack();
    riit_flash('error', 'Could not record library payment.');
}
riit_redirect('library.php');
