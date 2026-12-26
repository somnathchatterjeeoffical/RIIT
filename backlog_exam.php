<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$isStudent = riit_is_student($user);
if (!$isStudent) {
    riit_redirect('backlog_management.php');
}

$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);
$stu = riit_student_record($pdo, $user);
$reg = $pdo->prepare('SELECT * FROM student_registrations WHERE user_id=? ORDER BY id DESC LIMIT 1');
$reg->execute([$userId]);
$regRow = $reg->fetch() ?: null;

$rollNo = trim((string) ($stu['roll_no'] ?? ($regRow['roll_no'] ?? ($user['username'] ?? ''))));
$permReg = trim((string) ($regRow['permanent_reg_no'] ?? ''));
$stuName = (string) ($stu['full_name'] ?? ($user['full_name'] ?? 'Student'));
$stuPhone = trim((string) ($stu['phone'] ?? ($regRow['phone'] ?? '')));
$courseCode = strtoupper((string) ($stu['course_code'] ?? ($regRow['course_code'] ?? 'BCA')));
$curSem = (int) ($stu['semester'] ?? ($regRow['semester'] ?? 1));
$maxSem = riit_max_semester($pdo, $courseCode);
$FEE_PER_PAPER = 350;
$PLATFORM_FEE = 25;

// Auto-sync this student's Published BACKLOG/FAIL marksheets & semester_promotions into backlog_enrollments
if ($rollNo !== '' || $permReg !== '') {
    $msStmt = $pdo->prepare(
        "SELECT * FROM marksheets
         WHERE status = 'Published'
           AND UPPER(result_status) != 'PASS'
           AND (
             (:roll != '' AND LOWER(roll_no) = LOWER(:roll))
             OR (:perm != '' AND LOWER(permanent_reg_no) = LOWER(:perm))
           )
         ORDER BY semester ASC, id DESC"
    );
    $msStmt->execute([':roll' => $rollNo, ':perm' => $permReg]);
    $failedMarksheets = $msStmt->fetchAll();

    foreach ($failedMarksheets as $ms) {
        $msSem = max(1, (int) ($ms['semester'] ?? 1));
        $msRoll = trim((string) ($ms['roll_no'] ?: $rollNo));
        $msPerm = trim((string) ($ms['permanent_reg_no'] ?: $permReg));
        $chk = $pdo->prepare("SELECT id FROM backlog_enrollments WHERE LOWER(roll_no)=LOWER(?) AND semester=? AND status != 'Cleared' LIMIT 1");
        $chk->execute([$msRoll, $msSem]);
        if ($chk->fetchColumn()) {
            continue;
        }
        $subs = json_decode((string) ($ms['subjects_marks_json'] ?? '[]'), true);
        $failedPapers = [];
        if (is_array($subs)) {
            foreach ($subs as $s) {
                if (!is_array($s)) continue;
                if (strtoupper(trim((string) ($s['pf'] ?? 'P'))) !== 'P') {
                    $failedPapers[] = trim((string) ($s['code'] ?? '') . ' ' . (string) ($s['name'] ?? 'Paper'));
                }
            }
        }
        if (empty($failedPapers)) {
            $failedPapers[] = 'Backlog Paper (Sem ' . $msSem . ' - ' . (string) $ms['marksheet_no'] . ')';
        }
        $cnt = count($failedPapers);
        $fee = ($cnt * $FEE_PER_PAPER) + $PLATFORM_FEE;
        $ref = 'RIIT/BL/' . date('Y') . '/' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $baseTs = !empty($ms['published_at']) && strtotime((string) $ms['published_at']) !== false
            ? strtotime((string) $ms['published_at'])
            : time();
        $reDate = date('Y-m-d', strtotime('+6 months', $baseTs));

        $pdo->prepare(
            'INSERT INTO backlog_enrollments (enrollment_ref, user_id, roll_no, permanent_reg_no, student_name, course_code, semester, subjects_json, paper_count, fee_amount, re_exam_date, payment_status, status, remarks, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $ref, $userId, $msRoll, $msPerm, (string) ($ms['student_name'] ?: $stuName),
            strtoupper((string) ($ms['course_code'] ?: $courseCode)), $msSem,
            json_encode($failedPapers, JSON_UNESCAPED_UNICODE), $cnt, $fee, $reDate,
            'Unpaid', 'Open', 'Auto-imported from Published Marksheet ' . (string) $ms['marksheet_no'], 'System',
        ]);
    }
} else {
    $failedMarksheets = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please try again.');
        riit_redirect('backlog_exam.php');
    }
    $act = (string) ($_POST['form_action'] ?? '');

    if (!riit_razorpay_configured()) {
        riit_flash('error', 'Razorpay API keys are not configured in .env. Please contact the RIIT office.');
        riit_redirect('backlog_exam.php');
    }

    // Pay existing Teacher-assigned or auto-synced Backlog Record via Razorpay
    if ($act === 'pay_existing') {
        $bid = (int) ($_POST['backlog_id'] ?? 0);
        $q = $pdo->prepare(
            'SELECT * FROM backlog_enrollments
             WHERE id = ? AND (user_id = ? OR (? != "" AND LOWER(roll_no) = LOWER(?)) OR (? != "" AND LOWER(permanent_reg_no) = LOWER(?)))
             LIMIT 1'
        );
        $q->execute([$bid, $userId, $rollNo, $rollNo, $permReg, $permReg]);
        $row = $q->fetch();
        if (!$row || $row['payment_status'] === 'Paid') {
            riit_flash('error', 'Backlog record not found or already paid.');
            riit_redirect('backlog_exam.php');
        }
        $amountPaise = max(100, ((int) $row['fee_amount']) * 100);
        $receipt = 'BLE-' . preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $row['enrollment_ref'])) . '-' . time();
        $res = riit_razorpay_create_order($amountPaise, $receipt, [
            'type' => 'backlog_exam',
            'ref' => (string) $row['enrollment_ref'],
            'roll_no' => (string) $row['roll_no'],
        ]);
        if (empty($res['ok']) || empty($res['order_id'])) {
            riit_flash('error', 'Razorpay error: ' . ($res['error'] ?? 'Could not create payment order.'));
            riit_redirect('backlog_exam.php');
        }
        $pdo->prepare("UPDATE backlog_enrollments SET razorpay_order_id=?, status='Pending Payment', updated_at=CURRENT_TIMESTAMP WHERE id=?")
            ->execute([(string) $res['order_id'], $bid]);
        $_SESSION['riit_backlog_order'] = [
            'user_id' => $userId,
            'backlog_id' => $bid,
            'enrollment_ref' => (string) $row['enrollment_ref'],
            'order_id' => (string) $res['order_id'],
            'amount_paise' => $amountPaise,
            'label' => 'Backlog Exam Enrollment — ' . $row['course_code'] . ' Sem ' . $row['semester'] . ' (' . $row['enrollment_ref'] . ')',
        ];
        riit_redirect('backlog_exam.php?pay=1#rzp-backlog-box');
    }

    // Create fresh Backlog Exam Enrollment & Pay via Razorpay
    if ($act === 'create_and_pay') {
        $selSem = max(1, min($maxSem, (int) ($_POST['semester'] ?? $curSem)));
        $papersRaw = trim((string) ($_POST['papers'] ?? ''));
        $papers = array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', $papersRaw) ?: [])));
        if (empty($papers)) {
            riit_flash('error', 'Please enter at least one backlog subject/paper name.');
            riit_redirect('backlog_exam.php');
        }
        $cnt = count($papers);
        $feeInr = ($cnt * $FEE_PER_PAPER) + $PLATFORM_FEE;
        $amountPaise = $feeInr * 100;
        $ref = 'RIIT/BL/' . date('Y') . '/' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $reDate = date('Y-m-d', strtotime('+6 months'));

        $receipt = 'BLE-' . preg_replace('/[^A-Z0-9]/', '', strtoupper($ref)) . '-' . time();
        $res = riit_razorpay_create_order($amountPaise, $receipt, [
            'type' => 'backlog_exam',
            'ref' => $ref,
            'roll_no' => $rollNo,
        ]);
        if (empty($res['ok']) || empty($res['order_id'])) {
            riit_flash('error', 'Razorpay error: ' . ($res['error'] ?? 'Could not create payment order.'));
            riit_redirect('backlog_exam.php');
        }

        $pdo->prepare(
            'INSERT INTO backlog_enrollments (enrollment_ref, user_id, roll_no, permanent_reg_no, student_name, course_code, semester, subjects_json, paper_count, fee_amount, re_exam_date, payment_status, razorpay_order_id, status, remarks, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $ref, $userId, $rollNo, $permReg, $stuName, $courseCode, $selSem,
            json_encode($papers, JSON_UNESCAPED_UNICODE), $cnt, $feeInr, $reDate,
            'Unpaid', (string) $res['order_id'], 'Pending Payment', 'Submitted by student via Exam Enrollment for Backlog.', $stuName,
        ]);
        $bid = (int) $pdo->lastInsertId();
        $_SESSION['riit_backlog_order'] = [
            'user_id' => $userId,
            'backlog_id' => $bid,
            'enrollment_ref' => $ref,
            'order_id' => (string) $res['order_id'],
            'amount_paise' => $amountPaise,
            'label' => 'Backlog Exam Enrollment — ' . $courseCode . ' Sem ' . $selSem . ' (' . $cnt . ' paper' . ($cnt > 1 ? 's' : '') . ')',
        ];
        riit_redirect('backlog_exam.php?pay=1#rzp-backlog-box');
    }
}

$myQ2 = $pdo->prepare('SELECT * FROM backlog_enrollments WHERE user_id = ? OR (? != "" AND LOWER(roll_no) = LOWER(?)) OR (? != "" AND LOWER(permanent_reg_no) = LOWER(?)) ORDER BY id DESC');
$myQ2->execute([$userId, $rollNo, $rollNo, $permReg, $permReg]);
$myBacklogs = $myQ2->fetchAll();

// Also fetch ALL published marksheets for this student so result integration is always transparent
$allMsQ = $pdo->prepare('SELECT id, marksheet_no, semester, result_status, sgpa, percentage, published_at FROM marksheets WHERE status = \'Published\' AND ((? != "" AND LOWER(roll_no) = LOWER(?)) OR (? != "" AND LOWER(permanent_reg_no) = LOWER(?))) ORDER BY semester DESC, id DESC');
$allMsQ->execute([$rollNo, $rollNo, $permReg, $permReg]);
$myResults = $allMsQ->fetchAll();

$pendingOrder = (isset($_GET['pay']) && !empty($_SESSION['riit_backlog_order']['order_id']) && (int) ($_SESSION['riit_backlog_order']['user_id'] ?? 0) === $userId)
    ? $_SESSION['riit_backlog_order']
    : null;

$rzpReady = riit_razorpay_configured();

riit_render_header(
    'Exam Enrollment for Backlog',
    'backlog_exam',
    $user,
    'Auto-Synced with Published Marksheet Results • Razorpay Online Payment (₹' . $FEE_PER_PAPER . '/paper + ₹' . $PLATFORM_FEE . ' charge)'
);
?>
<style>
  .be-wrap{display:flex;flex-direction:column;gap:14px;width:100%;max-width:100%;min-width:0;}
  .be-card{background:#fff;border:1px solid #e2e8e7;border-radius:16px;padding:18px;box-shadow:0 3px 14px rgba(17,50,48,0.04);min-width:0;max-width:100%;}
  .be-title{margin:0 0 10px;font-size:1rem;font-weight:800;color:#132625;display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
  .be-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;}
  .be-f{display:flex;flex-direction:column;gap:4px;font-size:0.74rem;font-weight:700;color:#334155;}
  .be-f.full{grid-column:1/-1;}
  .be-f input,.be-f select,.be-f textarea{border:1.5px solid #d5e2df;border-radius:10px;padding:9px 12px;font-family:inherit;font-size:0.84rem;}
  .be-f input:focus,.be-f select:focus,.be-f textarea:focus{outline:0;border-color:#205856;}
  .be-sum{background:#eef3f2;border:1px solid #cbd5e1;border-radius:12px;padding:12px 14px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;}
  .be-btn{height:38px;padding:0 18px;border:0;border-radius:10px;background:#205856;color:#c8f57b;font-family:inherit;font-size:0.82rem;font-weight:800;cursor:pointer;display:inline-flex;align-items:center;gap:6px;text-decoration:none;}
  .be-btn:hover{background:#163d3b;}
  .be-pill{display:inline-flex;padding:3px 9px;border-radius:999px;font-size:0.67rem;font-weight:700;}
  .be-open{background:#fee2e2;color:#991b1b;}
  .be-enr{background:#dbeafe;color:#1e40af;}
  .be-clr{background:#dcfce7;color:#166534;}
  .be-warn{background:#fef3c7;color:#92400e;}
  .be-err{display:none;margin-top:10px;padding:9px 12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:0.78rem;font-weight:600;}
  @media(max-width:640px){.be-grid{grid-template-columns:1fr;}}
</style>

<div class="be-wrap">
  <?php if ($pendingOrder !== null): ?>
    <section id="rzp-backlog-box" class="be-card" style="background:#f0fdf4;border:2px solid #16a34a;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div>
          <span class="be-pill be-clr" style="margin-bottom:4px;">Razorpay <?= riit_razorpay_is_test_mode() ? 'Test Mode' : 'Live Mode' ?> &bull; Order Ready</span>
          <div style="color:#14532d;font-weight:800;font-size:0.95rem;"><?= e((string) $pendingOrder['label']) ?></div>
          <div style="font-size:0.82rem;color:#166534;margin-top:2px;">
            Amount Payable: <strong>&#8377;<?= e(number_format(((int) $pendingOrder['amount_paise']) / 100, 2)) ?></strong>
            &bull; Order ID: <code style="font-size:0.76rem;"><?= e((string) $pendingOrder['order_id']) ?></code>
          </div>
          <div style="font-size:0.72rem;color:#166534;margin-top:3px;">Launching Razorpay Checkout automatically&hellip; If it does not open, click the button on the right.</div>
        </div>
        <button type="button" id="rzpBlPayBtn" class="be-btn" style="background:#166534;color:#fff;">Proceed to Razorpay Checkout &rarr;</button>
      </div>
      <div id="rzpBlErr" class="be-err" role="alert"></div>
      <form id="rzpBlVerifyForm" method="post" action="razorpay_backlog_verify.php" style="display:none;">
        <?= riit_csrf_field() ?>
        <input type="hidden" name="razorpay_order_id" id="rbl_order">
        <input type="hidden" name="razorpay_payment_id" id="rbl_pay">
        <input type="hidden" name="razorpay_signature" id="rbl_sig">
      </form>
      <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
      <script>
        (function(){
          var btn = document.getElementById('rzpBlPayBtn');
          var errBox = document.getElementById('rzpBlErr');
          function showErr(m){ if(errBox){ errBox.textContent = m; errBox.style.display = 'block'; } }
          function openCheckout(){
            if (typeof Razorpay === 'undefined') {
              showErr('Razorpay Checkout could not load. Please check your internet connection, disable ad-blocker, and click Proceed again.');
              return;
            }
            try {
              var rzp = new Razorpay({
                key: <?= json_encode(riit_razorpay_key_id()) ?>,
                amount: <?= (int) $pendingOrder['amount_paise'] ?>,
                currency: 'INR',
                name: <?= json_encode(RIIT_FULL_NAME) ?>,
                description: <?= json_encode((string) $pendingOrder['label']) ?>,
                order_id: <?= json_encode((string) $pendingOrder['order_id']) ?>,
                prefill: {
                  name: <?= json_encode($stuName) ?>,
                  email: <?= json_encode((string) ($user['email'] ?? '')) ?>,
                  contact: <?= json_encode($stuPhone) ?>
                },
                theme: { color: '#205856' },
                handler: function(res){
                  document.getElementById('rbl_order').value = res.razorpay_order_id || <?= json_encode((string) $pendingOrder['order_id']) ?>;
                  document.getElementById('rbl_pay').value = res.razorpay_payment_id;
                  document.getElementById('rbl_sig').value = res.razorpay_signature;
                  document.getElementById('rzpBlVerifyForm').submit();
                },
                modal: {
                  ondismiss: function(){
                    showErr('Payment window closed before completion. Click "Proceed to Razorpay Checkout" whenever you are ready.');
                  }
                }
              });
              rzp.on('payment.failed', function(resp){
                var msg = (resp && resp.error && resp.error.description) ? resp.error.description : 'Payment failed. Please try again.';
                showErr('Razorpay Error: ' + msg);
              });
              rzp.open();
            } catch (e) {
              showErr('Unable to launch Razorpay Checkout: ' + (e && e.message ? e.message : 'Unknown error'));
            }
          }
          if (btn) btn.addEventListener('click', openCheckout);
          setTimeout(openCheckout, 250);
        })();
      </script>
    </section>
  <?php endif; ?>

  <!-- Published Marksheet Results Integration Panel -->
  <section class="be-card">
    <h2 class="be-title">&#128202; Integrated Marksheet Results &amp; Backlog Eligibility</h2>
    <?php if (empty($myResults)): ?>
      <div style="font-size:0.8rem;color:#64748b;">No published marksheets found for Roll <strong><?= e($rollNo ?: '—') ?></strong> yet. You can still submit a backlog exam request below if assigned by your department.</div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Marksheet No</th><th>Semester</th><th>SGPA</th><th>Percentage</th><th>Result</th><th style="text-align:right;">Action</th></tr></thead>
          <tbody>
            <?php foreach ($myResults as $mr):
              $isPass = strtoupper((string) $mr['result_status']) === 'PASS';
            ?>
              <tr>
                <td><strong><?= e($mr['marksheet_no']) ?></strong></td>
                <td>Sem <?= e((string) $mr['semester']) ?></td>
                <td><?= e(number_format((float) $mr['sgpa'], 2)) ?></td>
                <td><?= e((string) $mr['percentage']) ?>%</td>
                <td><span class="be-pill <?= $isPass ? 'be-clr' : 'be-open' ?>"><?= e($mr['result_status']) ?></span></td>
                <td style="text-align:right;"><a href="marksheet.php?view=<?= e((string) $mr['id']) ?>" style="color:#205856;font-weight:700;font-size:0.78rem;text-decoration:none;">View Result &#8599;</a></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <!-- Backlog Exam Enrollment Form -->
  <section class="be-card">
    <h2 class="be-title">&#128221; Exam Enrollment for Backlog</h2>
    <p style="margin:0 0 14px;font-size:0.79rem;color:#64748b;">
      Student: <strong><?= e($stuName) ?></strong> &bull; Roll: <strong><?= e($rollNo ?: '—') ?></strong>
      <?php if ($permReg !== ''): ?>&bull; Reg No: <strong><?= e($permReg) ?></strong><?php endif; ?>
      &bull; Course: <strong><?= e($courseCode) ?></strong>
      &bull; Gateway: <strong style="color:<?= $rzpReady ? '#15803d' : '#b91c1c' ?>;"><?= $rzpReady ? 'Razorpay Connected' : 'Not Configured' ?></strong>
    </p>
    <form method="post" action="backlog_exam.php">
      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="create_and_pay">
      <div class="be-grid">
        <label class="be-f">Backlog Semester
          <select name="semester" required>
            <?php for ($s = 1; $s <= $maxSem; $s++): ?>
              <option value="<?= e((string) $s) ?>" <?= $s === $curSem ? 'selected' : '' ?>>Semester <?= e((string) $s) ?></option>
            <?php endfor; ?>
          </select>
        </label>
        <label class="be-f">Fee Structure
          <input type="text" value="₹<?= e((string) $FEE_PER_PAPER) ?> / paper + ₹<?= e((string) $PLATFORM_FEE) ?> Razorpay charge" readonly style="background:#f8fafc;">
        </label>
        <label class="be-f full">Backlog Paper / Subject Name(s) (comma or new-line separated)
          <textarea name="papers" id="bePapers" rows="2" placeholder="e.g. BCA-301 Data Structures, BCA-304 Operating Systems" required></textarea>
        </label>
      </div>
      <div class="be-sum" style="margin-top:12px;">
        <div style="font-size:0.82rem;color:#2c4240;">
          Papers: <strong id="beCnt">0</strong> &times; &#8377;<?= e((string) $FEE_PER_PAPER) ?> + &#8377;<?= e((string) $PLATFORM_FEE) ?> charge =
          <strong style="font-size:1.1rem;color:#205856;" id="beTot">&#8377;0</strong>
        </div>
        <button type="submit" class="be-btn">Enroll &amp; Pay Now (Razorpay) &rarr;</button>
      </div>
    </form>
  </section>

  <!-- My Backlog Records -->
  <section class="be-card">
    <h2 class="be-title">&#128196; My Backlog Records &amp; Re-Exam Status</h2>
    <div class="table-wrap">
      <table>
        <thead>
          <tr><th>Ref</th><th>Semester</th><th>Papers</th><th>Re-Exam Date</th><th>Fee</th><th>Payment</th><th>Status</th><th style="text-align:right;">Action</th></tr>
        </thead>
        <tbody>
          <?php if (empty($myBacklogs)): ?>
            <tr><td colspan="8" style="text-align:center;padding:22px;color:#64748b;">No backlog exams found for your account.</td></tr>
          <?php else: foreach ($myBacklogs as $r):
            $subs = json_decode((string) ($r['subjects_json'] ?? '[]'), true) ?: [];
            $st = (string) $r['status'];
            $pCls = $st === 'Cleared' ? 'be-clr' : ($st === 'Enrolled' ? 'be-enr' : ($st === 'Pending Payment' ? 'be-warn' : 'be-open'));
          ?>
            <tr>
              <td><strong><?= e($r['enrollment_ref']) ?></strong></td>
              <td><?= e($r['course_code']) ?> Sem <?= e((string) $r['semester']) ?></td>
              <td><?= e(implode(', ', $subs)) ?></td>
              <td style="color:#991b1b;font-weight:700;"><?= e($r['re_exam_date'] ?: '—') ?></td>
              <td><strong>&#8377;<?= e(number_format((float) $r['fee_amount'], 0)) ?></strong></td>
              <td><span class="be-pill <?= $r['payment_status'] === 'Paid' ? 'be-clr' : 'be-open' ?>"><?= e($r['payment_status']) ?></span></td>
              <td><span class="be-pill <?= e($pCls) ?>"><?= e($st) ?></span></td>
              <td style="text-align:right;">
                <?php if ($r['payment_status'] !== 'Paid' && $st !== 'Cleared' && $st !== 'Rejected'): ?>
                  <form method="post" action="backlog_exam.php" style="display:inline;">
                    <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="pay_existing"><input type="hidden" name="backlog_id" value="<?= e((string) $r['id']) ?>">
                    <button type="submit" class="be-btn" style="height:28px;padding:0 11px;font-size:0.72rem;">Pay Now &#8377;<?= e((string) $r['fee_amount']) ?></button>
                  </form>
                <?php else: ?>
                  <span style="font-size:0.72rem;color:#15803d;font-weight:700;"><?= $r['razorpay_payment_id'] ? e($r['razorpay_payment_id']) : 'Done' ?></span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>
<script>
(function(){
  var ta=document.getElementById('bePapers'), cnt=document.getElementById('beCnt'), tot=document.getElementById('beTot');
  var fee=<?= (int) $FEE_PER_PAPER ?>, pf=<?= (int) $PLATFORM_FEE ?>;
  function calc(){
    var arr=(ta.value||'').split(/[\r\n,;]+/).map(function(s){return s.trim();}).filter(Boolean);
    cnt.textContent=String(arr.length);
    tot.textContent='₹'+(arr.length>0 ? (arr.length*fee + pf) : 0);
  }
  if(ta) ta.addEventListener('input', calc);
})();
</script>
<?php riit_render_footer();
