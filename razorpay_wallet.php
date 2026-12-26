<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_admin_or_principal();
$pdo = riit_db();

$totals = $pdo->query(
    "SELECT
       COALESCE(SUM(CASE WHEN status = 'paid' THEN amount_paise ELSE 0 END), 0) AS total_paise,
       COALESCE(SUM(CASE WHEN status = 'paid' AND payment_type = 'student_registration' THEN amount_paise ELSE 0 END), 0) AS student_paise,
       COALESCE(SUM(CASE WHEN status = 'paid' AND payment_type = 'college_setup' THEN amount_paise ELSE 0 END), 0) AS setup_paise,
       COUNT(*) AS tx_count
     FROM payments"
)->fetch() ?: ['total_paise' => 0, 'student_paise' => 0, 'setup_paise' => 0, 'tx_count' => 0];

$totalInr = ((int) $totals['total_paise']) / 100;
$studentInr = ((int) $totals['student_paise']) / 100;
$setupInr = ((int) $totals['setup_paise']) / 100;
$txCount = (int) $totals['tx_count'];

$filterType = trim((string) ($_GET['type'] ?? ''));
$where = '';
$params = [];
if (in_array($filterType, ['student_registration', 'college_setup'], true)) {
    $where = ' WHERE p.payment_type = ?';
    $params[] = $filterType;
}

$txStmt = $pdo->prepare(
    'SELECT p.*, u.full_name AS user_name, u.username, r.roll_no, r.permanent_reg_no
     FROM payments p
     LEFT JOIN users u ON u.id = p.user_id
     LEFT JOIN student_registrations r ON r.id = p.registration_id'
    . $where
    . ' ORDER BY p.id DESC'
);
$txStmt->execute($params);
$transactions = $txStmt->fetchAll();

$unpaidRegs = (int) $pdo->query("SELECT COUNT(*) FROM student_registrations WHERE payment_status != 'Paid'")->fetchColumn();

riit_render_header('Razorpay Wallet', 'wallet', $user, 'Verified online fee ledger & Razorpay gateway summary');
?>
<section class="stats-grid" aria-label="Wallet balance summary">
  <div class="stat-card">
    <div>
      <div class="stat-label">Total Wallet Balance</div>
      <div class="stat-value">&#8377;<?= e(number_format($totalInr, 2)) ?></div>
      <div class="stat-note"><?= e((string) $txCount) ?> verified transaction(s)</div>
    </div>
    <div class="stat-icon" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/>
      </svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-label">Student Reg. Fees</div>
      <div class="stat-value">&#8377;<?= e(number_format($studentInr, 2)) ?></div>
      <div class="stat-note"><?= e((string) $unpaidRegs) ?> pending payment(s)</div>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-label">College Setup Fees</div>
      <div class="stat-value">&#8377;<?= e(number_format($setupInr, 2)) ?></div>
      <div class="stat-note">Onboarding &amp; setup payments</div>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-label">Gateway Status</div>
      <div class="stat-value" style="font-size:1.3rem;">
        <?= riit_razorpay_configured() ? (riit_razorpay_is_test_mode() ? 'Test Mode' : 'Live Mode') : 'Unconfigured' ?>
      </div>
      <div class="stat-note">Keys loaded from <code>.env</code></div>
    </div>
  </div>
</section>

<section class="card">
  <div class="card-head">
    <h2 class="card-title">Payment Transactions Ledger (<?= e((string) count($transactions)) ?>)</h2>
    <div class="actions-row">
      <a href="razorpay_wallet.php" class="btn <?= $filterType === '' ? 'btn-primary' : 'btn-secondary' ?> btn-sm">All</a>
      <a href="razorpay_wallet.php?type=student_registration" class="btn <?= $filterType === 'student_registration' ? 'btn-primary' : 'btn-secondary' ?> btn-sm">Student Fees</a>
      <a href="razorpay_wallet.php?type=college_setup" class="btn <?= $filterType === 'college_setup' ? 'btn-primary' : 'btn-secondary' ?> btn-sm">College Setup</a>
    </div>
  </div>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Date</th>
          <th>Payer / Source</th>
          <th>Type</th>
          <th>Order ID</th>
          <th>Payment ID</th>
          <th>Amount (INR)</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($transactions)): ?>
          <tr>
            <td colspan="7" class="empty-state">
              No verified Razorpay transactions recorded yet. Payments made in <strong>Registration for Student</strong> and <strong>Setup the College</strong> appear here automatically.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($transactions as $tx): ?>
            <tr>
              <td><?= e(date('d M Y, h:i A', strtotime((string) $tx['created_at']))) ?></td>
              <td>
                <strong><?= e($tx['payer_label'] !== '' ? $tx['payer_label'] : ($tx['user_name'] ?? $tx['username'] ?? 'User')) ?></strong>
                <?php if (!empty($tx['permanent_reg_no'])): ?>
                  <div style="font-size:0.74rem;color:#0f766e;font-family:monospace;"><?= e($tx['permanent_reg_no']) ?></div>
                <?php elseif (!empty($tx['roll_no'])): ?>
                  <div style="font-size:0.74rem;color:#536b6a;"><?= e($tx['roll_no']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge <?= $tx['payment_type'] === 'college_setup' ? 'badge-red' : 'badge-blue' ?>">
                  <?= $tx['payment_type'] === 'college_setup' ? 'College Setup' : 'Student Reg.' ?>
                </span>
              </td>
              <td><code style="font-size:0.76rem;"><?= e($tx['order_id']) ?></code></td>
              <td><code style="font-size:0.76rem;"><?= e($tx['payment_id']) ?></code></td>
              <td><strong>&#8377;<?= e(number_format(((int) $tx['amount_paise']) / 100, 2)) ?></strong></td>
              <td><span class="badge badge-green"><?= e(strtoupper((string) $tx['status'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php
riit_render_footer();
