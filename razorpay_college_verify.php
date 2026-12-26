<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';

$user = riit_require_staff();
if (riit_is_teacher($user)) {
    riit_flash('error', 'Only administrators can submit College Setup payments.');
    riit_redirect('college_setup.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    riit_redirect('college_setup.php#section-20');
}

if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
    riit_flash('error', 'Security token mismatch. Please try again.');
    riit_redirect('college_setup.php#section-20');
}

$orderId = trim((string) ($_POST['razorpay_order_id'] ?? ''));
$paymentId = trim((string) ($_POST['razorpay_payment_id'] ?? ''));
$signature = trim((string) ($_POST['razorpay_signature'] ?? ''));

$pdo = riit_db();
$raw = [];
foreach ($pdo->query('SELECT setting_key, setting_value FROM college_settings')->fetchAll() as $r) {
    $raw[(string) $r['setting_key']] = (string) $r['setting_value'];
}

$storedOrderId = (string) ($raw['setup_razorpay_order_id'] ?? '');
$feeInr = max(1, (int) ($raw['setup_fee_inr'] ?? 0));

if ($orderId === '' || $storedOrderId === '' || !hash_equals($storedOrderId, $orderId)) {
    riit_flash('error', 'Razorpay order ID mismatch. Please create a fresh order.');
    riit_redirect('college_setup.php#section-20');
}

if (!riit_razorpay_verify_signature($orderId, $paymentId, $signature)) {
    riit_flash('error', 'Razorpay signature verification failed.');
    riit_redirect('college_setup.php#section-20');
}

$upsert = $pdo->prepare(
    'INSERT INTO college_settings (setting_key, setting_value, updated_at)
     VALUES (?, ?, CURRENT_TIMESTAMP)
     ON CONFLICT(setting_key) DO UPDATE SET
       setting_value = excluded.setting_value,
       updated_at = CURRENT_TIMESTAMP'
);

$pdo->beginTransaction();
try {
    $payStmt = $pdo->prepare(
        'INSERT OR IGNORE INTO payments (user_id, registration_id, payment_type, payer_label, order_id, payment_id, signature, amount_paise, currency, status)
         VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $payStmt->execute([
        (int) $user['id'],
        'college_setup',
        (string) ($raw['college_name'] ?? RIIT_FULL_NAME) . ' (College Setup)',
        $orderId,
        $paymentId,
        $signature,
        $feeInr * 100,
        'INR',
        'paid',
    ]);

    $upsert->execute(['setup_payment_status', 'Paid']);
    $upsert->execute(['setup_razorpay_payment_id', $paymentId]);
    $upsert->execute(['setup_status', 'Pending Teacher Verification']);
    $upsert->execute(['setup_submitted_by', (string) ($user['full_name'] ?? 'Admin')]);
    $upsert->execute(['setup_updated_at', date('Y-m-d H:i:s')]);
    $pdo->commit();
    riit_set_payment_success_popup(
        'College Setup Fee Paid',
        (float) $feeInr,
        $paymentId,
        $orderId,
        (string) ($raw['college_name'] ?? RIIT_FULL_NAME)
    );
    riit_flash('success', 'College Setup payment verified (ID: ' . $paymentId . ') and sent to Teachers for verification!');
    riit_redirect('college_setup.php#section-20');
} catch (Throwable $e) {
    $pdo->rollBack();
    riit_flash('error', 'Could not record college setup payment.');
    riit_redirect('college_setup.php#section-20');
}
