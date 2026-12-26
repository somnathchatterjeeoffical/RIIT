<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';
require_once __DIR__ . '/config/uploads.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_staff();
$pdo = riit_db();
$isTeacher = riit_is_teacher($user);

$defaults = [
    // Div 1–4: Identity, Affiliation, Legal, Leadership
    'college_name' => RIIT_FULL_NAME,
    'short_name' => RIIT_SHORT_NAME,
    'motto' => 'Excellence in Technology & Management Education',
    'affiliated_university' => 'Kazi Nazrul University (KNU)',
    'college_code' => 'RIIT-KNU',
    'aishe_code' => '',
    'registration_no' => '',
    'trust_name' => '',
    'estd_year' => '2004',
    'college_type' => 'Private Self-Financed',
    'principal_name' => 'Dr. Subrata Sengupta',
    'principal_email' => 'principal@riit.edu.in',
    'vice_principal_name' => '',
    'registrar_name' => '',
    // Div 5–8: Academics, Intake, Address, Contact
    'academic_session' => date('Y') . '–' . (date('Y') + 1),
    'departments_count' => '4',
    'departments_list' => 'Computer Applications, Information Technology, Management Studies, Mathematics & Science',
    'total_intake' => '255',
    'programs_offered' => 'BCA, BBA, B.Sc IT, MCA',
    'campus_area' => '',
    'college_address' => 'Raniganj, Paschim Bardhaman, West Bengal – 713347',
    'city' => 'Raniganj',
    'district' => 'Paschim Bardhaman',
    'state' => 'West Bengal',
    'pin_code' => '713347',
    'college_email' => 'office@riit.edu.in',
    'college_phone' => '+91 341-000-0000',
    'college_website' => 'https://riit.edu.in',
    // Div 9–14: Facilities, Fees, Scholarship, Exam, Attendance
    'library_books' => '12000',
    'computer_labs' => '4',
    'digital_library' => 'Yes',
    'hostel_available' => 'Yes',
    'transport_available' => 'Yes',
    'wifi_campus' => 'Yes',
    'reg_fee_base' => '1000',
    'portal_fee' => '200',
    'id_card_fee' => '150',
    'hostel_deposit' => '500',
    'transport_fee' => '300',
    'scholarship_schemes' => 'Swami Vivekananda Merit-cum-Means, Institutional Merit Grant',
    'fee_refund_policy' => 'Standard university refund rules apply.',
    'exam_pattern' => 'Semester CBCS Pattern',
    'passing_marks' => '40%',
    'grading_scale' => '10-Point CGPA',
    'min_attendance' => '75',
    'biometric_attendance' => 'No',
    // Div 15–19: Compliance, Declaration & Setup Modules
    'anti_ragging_cell' => 'Active',
    'placement_cell' => 'Active',
    'setup_module_sms' => 'No',
    'setup_module_hostel' => 'Yes',
    'setup_module_transport' => 'Yes',
    'setup_module_library' => 'Yes',
    'admin_declaration' => 'Yes',
];

function riit_setup_fee_calc(array $s): array
{
    $depts = max(1, (int) ($s['departments_count'] ?? 1));
    $items = [
        ['label' => 'RIIT Core CMS Onboarding & Setup License', 'amount' => 1500],
        ['label' => 'Department Configuration (' . $depts . ' dept × ₹200)', 'amount' => $depts * 200],
    ];
    if (($s['setup_module_library'] ?? 'No') === 'Yes') {
        $items[] = ['label' => 'Digital Library Module Activation', 'amount' => 250];
    }
    if (($s['setup_module_hostel'] ?? 'No') === 'Yes') {
        $items[] = ['label' => 'Hostel & Accommodation Module', 'amount' => 250];
    }
    if (($s['setup_module_transport'] ?? 'No') === 'Yes') {
        $items[] = ['label' => 'Bus Transport Module', 'amount' => 200];
    }
    if (($s['setup_module_sms'] ?? 'No') === 'Yes') {
        $items[] = ['label' => 'SMS / Alert Gateway Module', 'amount' => 300];
    }
    $total = 0;
    foreach ($items as $it) {
        $total += (int) $it['amount'];
    }
    return ['items' => $items, 'total_inr' => $total, 'total_paise' => $total * 100];
}

function riit_load_college_state(PDO $pdo, array $defaults): array
{
    $settings = $defaults;
    $raw = [];
    foreach ($pdo->query('SELECT setting_key, setting_value FROM college_settings')->fetchAll() as $row) {
        $k = (string) $row['setting_key'];
        $v = (string) $row['setting_value'];
        $raw[$k] = $v;
        if (array_key_exists($k, $settings)) {
            $settings[$k] = $v;
        }
    }
    $files = json_decode((string) ($raw['college_files_json'] ?? '{}'), true);
    if (!is_array($files)) {
        $files = [];
    }
    return [
        'settings' => $settings,
        'files' => $files,
        'status' => (string) ($raw['setup_status'] ?? 'Draft'),
        'payment_status' => (string) ($raw['setup_payment_status'] ?? 'Unpaid'),
        'order_id' => (string) ($raw['setup_razorpay_order_id'] ?? ''),
        'payment_id' => (string) ($raw['setup_razorpay_payment_id'] ?? ''),
        'fee_inr' => (int) ($raw['setup_fee_inr'] ?? 0),
        'submitted_by' => (string) ($raw['setup_submitted_by'] ?? ''),
        'reviewed_by' => (string) ($raw['setup_reviewed_by'] ?? ''),
        'review_note' => (string) ($raw['setup_review_note'] ?? ''),
        'updated_at' => (string) ($raw['setup_updated_at'] ?? ''),
    ];
}

$state = riit_load_college_state($pdo, $defaults);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('college_setup.php');
    }

    $upsert = $pdo->prepare(
        'INSERT INTO college_settings (setting_key, setting_value, updated_at)
         VALUES (?, ?, CURRENT_TIMESTAMP)
         ON CONFLICT(setting_key) DO UPDATE SET
           setting_value = excluded.setting_value,
           updated_at = CURRENT_TIMESTAMP'
    );

    $action = (string) ($_POST['action'] ?? 'save_draft');

    // TEACHER VERIFICATION HANDLER
    if ($action === 'teacher_approve' || $action === 'teacher_reject') {
        if (!$isTeacher) {
            riit_flash('error', 'Only a Teacher / Faculty member can verify and approve College Setup.');
            riit_redirect('college_setup.php');
        }
        $note = trim((string) ($_POST['review_note'] ?? ''));
        $pdo->beginTransaction();
        try {
            if ($action === 'teacher_approve') {
                $snapshot = $state['settings'];
                if (!empty($state['files']['college_logo']['path'])) {
                    $snapshot['approved_logo_path'] = (string) $state['files']['college_logo']['path'];
                    $srcLogo = RIIT_UPLOAD_ROOT . '/' . ltrim((string) $state['files']['college_logo']['path'], '/');
                    if (is_file($srcLogo)) {
                        @copy($srcLogo, __DIR__ . '/assets/riit-logo.png');
                    }
                }
                $upsert->execute(['setup_status', 'Approved']);
                $upsert->execute(['approved_snapshot', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
                $upsert->execute(['setup_reviewed_by', (string) ($user['full_name'] ?? 'Faculty')]);
                $upsert->execute(['setup_review_note', $note]);
                $upsert->execute(['setup_updated_at', date('Y-m-d H:i:s')]);
                riit_flash('success', 'College Setup approved! All details and logo are now active across the entire application.');
            } else {
                $upsert->execute(['setup_status', 'Revision Requested']);
                $upsert->execute(['setup_reviewed_by', (string) ($user['full_name'] ?? 'Faculty')]);
                $upsert->execute(['setup_review_note', $note !== '' ? $note : 'Please review and update the college details/documents.']);
                $upsert->execute(['setup_updated_at', date('Y-m-d H:i:s')]);
                riit_flash('success', 'Revision requested. Sent back to Admin.');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            riit_flash('error', 'Could not save verification decision.');
        }
        riit_redirect('college_setup.php');
    }

    if ($isTeacher) {
        riit_flash('error', 'Only administrators can modify the College Setup form.');
        riit_redirect('college_setup.php');
    }

    // Save all 19 Divisions + Uploaded Files
    $newSettings = $state['settings'];
    foreach (array_keys($defaults) as $key) {
        if (str_starts_with($key, 'setup_module_') || $key === 'admin_declaration') {
            $newSettings[$key] = isset($_POST[$key]) ? 'Yes' : 'No';
        } elseif (array_key_exists($key, $_POST)) {
            $newSettings[$key] = trim((string) $_POST[$key]);
        }
    }

    $files = $state['files'];
    $uploadErrors = [];
    foreach (RIIT_COLLEGE_FILE_FIELDS as $fKey => $spec) {
        if (!isset($_FILES[$fKey]) || !is_array($_FILES[$fKey])) {
            continue;
        }
        $oldPath = isset($files[$fKey]['path']) ? (string) $files[$fKey]['path'] : null;
        $res = riit_handle_college_upload($_FILES[$fKey], $fKey, $oldPath);
        if (!empty($res['ok'])) {
            $files[$fKey] = $res['meta'];
        } elseif (empty($res['empty']) && !empty($res['error'])) {
            $uploadErrors[] = $res['error'];
        }
    }

    $fee = riit_setup_fee_calc($newSettings);
    $newStatus = ($action === 'submit_verify') ? 'Pending Teacher Verification' : $state['status'];

    $pdo->beginTransaction();
    try {
        foreach ($newSettings as $k => $v) {
            $upsert->execute([$k, (string) $v]);
        }
        $upsert->execute(['college_files_json', json_encode($files, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        $upsert->execute(['setup_fee_inr', (string) $fee['total_inr']]);
        $upsert->execute(['setup_status', $newStatus]);
        $upsert->execute(['setup_submitted_by', (string) ($user['full_name'] ?? 'Admin')]);
        $upsert->execute(['setup_updated_at', date('Y-m-d H:i:s')]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        riit_flash('error', 'Could not save college setup.');
        riit_redirect('college_setup.php');
    }

    if (!empty($uploadErrors)) {
        riit_flash('error', implode(' ', $uploadErrors));
        riit_redirect('college_setup.php#div-16');
    }

    if ($action === 'create_order') {
        if ($newSettings['admin_declaration'] !== 'Yes') {
            riit_flash('error', 'Please tick the declaration box in Division 19 before creating the Razorpay order.');
            riit_redirect('college_setup.php#div-19');
        }
        $receipt = 'RIITSETUP-' . time();
        $order = riit_razorpay_create_order($fee['total_paise'], $receipt, [
            'purpose' => 'College Setup Fee',
            'college' => (string) $newSettings['short_name'],
        ]);
        if (!empty($order['ok'])) {
            $upsert->execute(['setup_razorpay_order_id', $order['order_id']]);
            $upsert->execute(['setup_fee_inr', (string) $fee['total_inr']]);
            riit_flash('success', 'Form saved and Razorpay order created! Click "Pay Now with Razorpay" in Section 20.');
            riit_redirect('college_setup.php#section-20');
        }
        riit_flash('error', (string) ($order['error'] ?? 'Could not create Razorpay order.'));
        riit_redirect('college_setup.php#section-20');
    }

    if ($action === 'submit_verify') {
        riit_flash('success', 'College Setup submitted for Teacher Verification!');
    } else {
        riit_flash('success', 'All 19 Divisions saved as draft (Auto-Calculated Setup Fee: ₹' . number_format($fee['total_inr']) . ').');
    }
    riit_redirect('college_setup.php#section-20');
}

$settings = $state['settings'];
$files = $state['files'];
$fee = riit_setup_fee_calc($settings);
$status = $state['status'];
$payStatus = $state['payment_status'];
$activeOrderId = $state['order_id'];
$rzpKeyId = riit_razorpay_key_id();
$rzpConfigured = riit_razorpay_configured();

$statusBadge = match ($status) {
    'Approved' => 'badge-green',
    'Pending Teacher Verification' => 'badge-amber',
    'Revision Requested' => 'badge-red',
    default => 'badge-slate',
};

$divisions = [
    1 => 'College Identity',
    2 => 'University Affiliation',
    3 => 'Trust & Legal Registration',
    4 => 'Leadership & Principal',
    5 => 'Academic Departments',
    6 => 'Programs & Seat Intake',
    7 => 'Campus Address',
    8 => 'Contact & Website',
    9 => 'Library & Digital Resources',
    10 => 'Labs & Infrastructure',
    11 => 'Hostel & Transport',
    12 => 'Registration Fee Defaults',
    13 => 'Scholarship & Refund Policy',
    14 => 'Exam & Grading Rules',
    15 => 'Attendance & Biometrics',
    16 => 'College Logo Upload',
    17 => 'Admin Profile Photo Upload',
    18 => 'Official Documents Upload',
    19 => 'Modules & Admin Declaration',
];

riit_render_header(
    'Setup the College',
    'setup',
    $user,
    $isTeacher ? 'Teacher Verification • 19 Divisions & 20 Sections' : 'Single-page form: 19 Divisions + Section 20 Razorpay Payment'
);
?>
<div class="card" style="padding:16px 20px;margin-bottom:14px;">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
    <div>
      <strong style="font-size:0.96rem;color:#163d3b;">Official College Setup &amp; Teacher Verification Workflow</strong>
      <div style="font-size:0.8rem;color:#536b6a;margin-top:2px;">
        19 Divisions &bull; 20 Sections &bull; Auto-Calculated Setup Fee: <strong>&#8377;<?= e(number_format($fee['total_inr'])) ?></strong>
        &bull; Payment: <span class="badge <?= $payStatus === 'Paid' ? 'badge-green' : 'badge-amber' ?>"><?= e($payStatus) ?></span>
      </div>
      <?php if ($state['review_note'] !== ''): ?>
        <div style="font-size:0.8rem;color:#205856;margin-top:4px;"><strong>Teacher Note:</strong> <?= e($state['review_note']) ?></div>
      <?php endif; ?>
    </div>
    <div class="actions-row">
      <a href="razorpay_wallet.php" class="btn btn-secondary btn-sm">Razorpay Wallet</a>
      <span class="badge <?= e($statusBadge) ?>"><?= e($status) ?></span>
    </div>
  </div>
</div>

<?php if ($isTeacher): ?>
  <!-- TEACHER VERIFICATION REVIEW VIEW -->
  <section class="division-card">
    <div class="division-head">
      <h2 class="division-head-title">Teacher Verification Review (19 Divisions &amp; Section 20)</h2>
      <span class="division-head-badge">Submitted by <?= e($state['submitted_by'] ?: 'Admin') ?></span>
    </div>
    <div class="division-body" style="padding-bottom:20px;">
      <div class="table-wrap" style="margin-bottom:16px;">
        <table>
          <tbody>
            <tr><th style="width:28%;">College / Short Name</th><td><strong><?= e($settings['college_name']) ?></strong> (<?= e($settings['short_name']) ?>)</td></tr>
            <tr><th>University &amp; Code</th><td><?= e($settings['affiliated_university']) ?> &bull; Code: <?= e($settings['college_code']) ?> &bull; AISHE: <?= e($settings['aishe_code'] ?: '—') ?></td></tr>
            <tr><th>Trust / Legal / Estd.</th><td><?= e($settings['trust_name'] ?: '—') ?> &bull; Reg: <?= e($settings['registration_no'] ?: '—') ?> &bull; Estd. <?= e($settings['estd_year']) ?></td></tr>
            <tr><th>Leadership</th><td>Principal: <strong><?= e($settings['principal_name']) ?></strong> (<?= e($settings['principal_email']) ?>)</td></tr>
            <tr><th>Academics &amp; Intake</th><td><?= e($settings['departments_count']) ?> Depts: <?= e($settings['departments_list']) ?> &bull; Programs: <?= e($settings['programs_offered']) ?> (<?= e($settings['total_intake']) ?> seats)</td></tr>
            <tr><th>Address &amp; Contact</th><td><?= e($settings['college_address']) ?> &bull; <?= e($settings['college_email']) ?> &bull; <?= e($settings['college_phone']) ?></td></tr>
            <tr><th>Fee Structure (INR)</th><td>Base &#8377;<?= e($settings['reg_fee_base']) ?> &bull; Portal &#8377;<?= e($settings['portal_fee']) ?> &bull; ID &#8377;<?= e($settings['id_card_fee']) ?> &bull; Hostel &#8377;<?= e($settings['hostel_deposit']) ?> &bull; Bus &#8377;<?= e($settings['transport_fee']) ?></td></tr>
            <tr><th>Exam / Attendance</th><td><?= e($settings['exam_pattern']) ?> &bull; Pass: <?= e($settings['passing_marks']) ?> &bull; Min Attendance: <?= e($settings['min_attendance']) ?>%</td></tr>
            <tr><th>Setup Payment (Sec 20)</th><td><strong>&#8377;<?= e(number_format($fee['total_inr'])) ?></strong> &bull; <span class="badge <?= $payStatus === 'Paid' ? 'badge-green' : 'badge-amber' ?>"><?= e($payStatus) ?></span> <?= $state['payment_id'] !== '' ? '<code>' . e($state['payment_id']) . '</code>' : '' ?></td></tr>
          </tbody>
        </table>
      </div>

      <h3 class="reg-sub-title"><span class="sec-num">16–18</span> Uploaded Logo, Profile Photo &amp; Official Documents</h3>
      <div class="upload-grid" style="margin-bottom:18px;">
        <?php foreach (RIIT_COLLEGE_FILE_FIELDS as $fKey => $spec):
          $up = $files[$fKey] ?? null;
          $has = is_array($up) && !empty($up['path']);
        ?>
          <div class="upload-card<?= $has ? ' has-file' : '' ?>">
            <div class="upload-card-head">
              <span class="upload-card-title"><?= e($spec['label']) ?></span>
              <span class="badge <?= $has ? 'badge-green' : 'badge-slate' ?>"><?= $has ? 'Uploaded' : 'None' ?></span>
            </div>
            <?php if ($has): ?>
              <div class="upload-preview-row">
                <?php if (str_starts_with((string) ($up['mime'] ?? ''), 'image/')): ?>
                  <img src="view_upload.php?type=college_file&amp;field=<?= e($fKey) ?>&amp;v=<?= time() ?>" alt="<?= e($spec['label']) ?>" class="upload-thumb">
                <?php endif; ?>
                <a href="view_upload.php?type=college_file&amp;field=<?= e($fKey) ?>" target="_blank" style="color:#205856;font-weight:700;text-decoration:none;font-size:0.8rem;">Open &amp; Verify File &rarr;</a>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <form method="post" action="college_setup.php">
        <?= riit_csrf_field() ?>
        <div class="form-field" style="margin-bottom:14px;">
          <label for="review_note">Teacher Verification Remarks</label>
          <textarea id="review_note" name="review_note" placeholder="Write verification approval note or revision request..."><?= e($state['review_note']) ?></textarea>
        </div>
        <div class="actions-row" style="justify-content:flex-end;">
          <button type="submit" name="action" value="teacher_reject" class="btn btn-secondary">Request Revision</button>
          <button type="submit" name="action" value="teacher_approve" class="btn btn-primary">Approve &amp; Apply Across System</button>
        </div>
      </form>
    </div>
  </section>
<?php else: ?>
  <!-- ADMIN SINGLE-PAGE FORM: 19 DIVISIONS + SECTION 20 RAZORPAY -->
  <nav class="division-nav" aria-label="Jump to division">
    <?php foreach ($divisions as $dNum => $dTitle): ?>
      <a href="#div-<?= $dNum ?>" class="division-pill">D<?= $dNum ?>: <?= e($dTitle) ?></a>
    <?php endforeach; ?>
    <a href="#section-20" class="division-pill is-pay">Sec 20: Razorpay Payment</a>
  </nav>

  <form method="post" action="college_setup.php" enctype="multipart/form-data">
    <?= riit_csrf_field() ?>

    <section class="division-card" id="div-1"><div class="division-head"><h2 class="division-head-title">Division 1 &mdash; College Identity</h2><span class="division-head-badge">Section 01</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field" style="grid-column:span 2;"><label>College Full Name *</label><input name="college_name" type="text" required value="<?= e($settings['college_name']) ?>"></div>
      <div class="form-field"><label>Short Name *</label><input name="short_name" type="text" required value="<?= e($settings['short_name']) ?>"></div>
      <div class="form-field"><label>Institute Motto</label><input name="motto" type="text" value="<?= e($settings['motto']) ?>"></div>
    </div></div></section>

    <section class="division-card" id="div-2"><div class="division-head"><h2 class="division-head-title">Division 2 &mdash; University Affiliation</h2><span class="division-head-badge">Section 02</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Affiliated University</label><input name="affiliated_university" type="text" value="<?= e($settings['affiliated_university']) ?>"></div>
      <div class="form-field"><label>College Code</label><input name="college_code" type="text" value="<?= e($settings['college_code']) ?>"></div>
      <div class="form-field"><label>AISHE Code</label><input name="aishe_code" type="text" value="<?= e($settings['aishe_code']) ?>" placeholder="Optional"></div>
    </div></div></section>

    <section class="division-card" id="div-3"><div class="division-head"><h2 class="division-head-title">Division 3 &mdash; Trust &amp; Legal Registration</h2><span class="division-head-badge">Section 03</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Trust / Society Name</label><input name="trust_name" type="text" value="<?= e($settings['trust_name']) ?>"></div>
      <div class="form-field"><label>Registration No.</label><input name="registration_no" type="text" value="<?= e($settings['registration_no']) ?>"></div>
      <div class="form-field"><label>Established Year</label><input name="estd_year" type="text" value="<?= e($settings['estd_year']) ?>"></div>
      <div class="form-field"><label>Institution Type</label><select name="college_type"><?php foreach (['Private Self-Financed', 'Government Aided', 'Government', 'Autonomous'] as $ct): ?><option value="<?= e($ct) ?>"<?= $settings['college_type'] === $ct ? ' selected' : '' ?>><?= e($ct) ?></option><?php endforeach; ?></select></div>
    </div></div></section>

    <section class="division-card" id="div-4"><div class="division-head"><h2 class="division-head-title">Division 4 &mdash; Leadership &amp; Principal</h2><span class="division-head-badge">Section 04</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Principal Name</label><input name="principal_name" type="text" value="<?= e($settings['principal_name']) ?>"></div>
      <div class="form-field"><label>Principal Email</label><input name="principal_email" type="email" value="<?= e($settings['principal_email']) ?>"></div>
      <div class="form-field"><label>Vice Principal Name</label><input name="vice_principal_name" type="text" value="<?= e($settings['vice_principal_name']) ?>"></div>
      <div class="form-field"><label>Registrar / Officer-in-Charge</label><input name="registrar_name" type="text" value="<?= e($settings['registrar_name']) ?>"></div>
    </div></div></section>

    <section class="division-card" id="div-5"><div class="division-head"><h2 class="division-head-title">Division 5 &mdash; Academic Departments</h2><span class="division-head-badge">Section 05</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Active Academic Session</label><input name="academic_session" type="text" value="<?= e($settings['academic_session']) ?>"></div>
      <div class="form-field"><label>Number of Departments (₹200/dept setup)</label><input name="departments_count" type="number" min="1" max="30" value="<?= e($settings['departments_count']) ?>"></div>
      <div class="form-field full"><label>Department Names</label><input name="departments_list" type="text" value="<?= e($settings['departments_list']) ?>"></div>
    </div></div></section>

    <section class="division-card" id="div-6"><div class="division-head"><h2 class="division-head-title">Division 6 &mdash; Programs &amp; Seat Intake</h2><span class="division-head-badge">Section 06</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Programs Offered</label><input name="programs_offered" type="text" value="<?= e($settings['programs_offered']) ?>"></div>
      <div class="form-field"><label>Total Annual Intake</label><input name="total_intake" type="number" min="10" value="<?= e($settings['total_intake']) ?>"></div>
    </div></div></section>

    <section class="division-card" id="div-7"><div class="division-head"><h2 class="division-head-title">Division 7 &mdash; Campus Address</h2><span class="division-head-badge">Section 07</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field full"><label>Street / Full Address</label><textarea name="college_address"><?= e($settings['college_address']) ?></textarea></div>
      <div class="form-field"><label>City</label><input name="city" type="text" value="<?= e($settings['city']) ?>"></div>
      <div class="form-field"><label>District</label><input name="district" type="text" value="<?= e($settings['district']) ?>"></div>
      <div class="form-field"><label>State</label><input name="state" type="text" value="<?= e($settings['state']) ?>"></div>
      <div class="form-field"><label>PIN Code</label><input name="pin_code" type="text" maxlength="6" value="<?= e($settings['pin_code']) ?>"></div>
    </div></div></section>

    <section class="division-card" id="div-8"><div class="division-head"><h2 class="division-head-title">Division 8 &mdash; Official Contact &amp; Website</h2><span class="division-head-badge">Section 08</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Official Email</label><input name="college_email" type="email" value="<?= e($settings['college_email']) ?>"></div>
      <div class="form-field"><label>Official Phone</label><input name="college_phone" type="text" value="<?= e($settings['college_phone']) ?>"></div>
      <div class="form-field"><label>Website URL</label><input name="college_website" type="text" value="<?= e($settings['college_website']) ?>"></div>
      <div class="form-field"><label>Campus Area</label><input name="campus_area" type="text" value="<?= e($settings['campus_area']) ?>" placeholder="e.g. 5 Acres"></div>
    </div></div></section>

    <section class="division-card" id="div-9"><div class="division-head"><h2 class="division-head-title">Division 9 &mdash; Library &amp; Digital Resources</h2><span class="division-head-badge">Section 09</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Total Library Books</label><input name="library_books" type="number" min="0" value="<?= e($settings['library_books']) ?>"></div>
      <div class="form-field"><label>Digital Library Enabled?</label><select name="digital_library"><option value="Yes"<?= $settings['digital_library'] === 'Yes' ? ' selected' : '' ?>>Yes</option><option value="No"<?= $settings['digital_library'] === 'No' ? ' selected' : '' ?>>No</option></select></div>
    </div></div></section>

    <section class="division-card" id="div-10"><div class="division-head"><h2 class="division-head-title">Division 10 &mdash; Labs &amp; Infrastructure</h2><span class="division-head-badge">Section 10</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Computer Labs Count</label><input name="computer_labs" type="number" min="0" value="<?= e($settings['computer_labs']) ?>"></div>
      <div class="form-field"><label>Wi-Fi Campus?</label><select name="wifi_campus"><option value="Yes"<?= $settings['wifi_campus'] === 'Yes' ? ' selected' : '' ?>>Yes</option><option value="No"<?= $settings['wifi_campus'] === 'No' ? ' selected' : '' ?>>No</option></select></div>
    </div></div></section>

    <section class="division-card" id="div-11"><div class="division-head"><h2 class="division-head-title">Division 11 &mdash; Hostel &amp; Transport Facilities</h2><span class="division-head-badge">Section 11</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Hostel Facility?</label><select name="hostel_available"><option value="Yes"<?= $settings['hostel_available'] === 'Yes' ? ' selected' : '' ?>>Yes</option><option value="No"<?= $settings['hostel_available'] === 'No' ? ' selected' : '' ?>>No</option></select></div>
      <div class="form-field"><label>Bus Transport Facility?</label><select name="transport_available"><option value="Yes"<?= $settings['transport_available'] === 'Yes' ? ' selected' : '' ?>>Yes</option><option value="No"<?= $settings['transport_available'] === 'No' ? ' selected' : '' ?>>No</option></select></div>
    </div></div></section>

    <section class="division-card" id="div-12"><div class="division-head"><h2 class="division-head-title">Division 12 &mdash; Student Registration Fee Defaults (INR)</h2><span class="division-head-badge">Section 12</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Base Reg. Fee (&#8377;)</label><input name="reg_fee_base" type="number" min="0" value="<?= e($settings['reg_fee_base']) ?>"></div>
      <div class="form-field"><label>Portal &amp; Library (&#8377;)</label><input name="portal_fee" type="number" min="0" value="<?= e($settings['portal_fee']) ?>"></div>
      <div class="form-field"><label>ID Card Fee (&#8377;)</label><input name="id_card_fee" type="number" min="0" value="<?= e($settings['id_card_fee']) ?>"></div>
      <div class="form-field"><label>Hostel Deposit (&#8377;)</label><input name="hostel_deposit" type="number" min="0" value="<?= e($settings['hostel_deposit']) ?>"></div>
      <div class="form-field"><label>Transport Fee (&#8377;)</label><input name="transport_fee" type="number" min="0" value="<?= e($settings['transport_fee']) ?>"></div>
    </div></div></section>

    <section class="division-card" id="div-13"><div class="division-head"><h2 class="division-head-title">Division 13 &mdash; Scholarship &amp; Refund Policy</h2><span class="division-head-badge">Section 13</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field full"><label>Scholarship Schemes</label><input name="scholarship_schemes" type="text" value="<?= e($settings['scholarship_schemes']) ?>"></div>
      <div class="form-field full"><label>Fee Refund Policy</label><input name="fee_refund_policy" type="text" value="<?= e($settings['fee_refund_policy']) ?>"></div>
    </div></div></section>

    <section class="division-card" id="div-14"><div class="division-head"><h2 class="division-head-title">Division 14 &mdash; Examination &amp; Grading Rules</h2><span class="division-head-badge">Section 14</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Exam Pattern</label><input name="exam_pattern" type="text" value="<?= e($settings['exam_pattern']) ?>"></div>
      <div class="form-field"><label>Passing Marks</label><input name="passing_marks" type="text" value="<?= e($settings['passing_marks']) ?>"></div>
      <div class="form-field"><label>Grading Scale</label><input name="grading_scale" type="text" value="<?= e($settings['grading_scale']) ?>"></div>
    </div></div></section>

    <section class="division-card" id="div-15"><div class="division-head"><h2 class="division-head-title">Division 15 &mdash; Attendance, Compliance &amp; Campus Cells</h2><span class="division-head-badge">Section 15</span></div><div class="division-body" style="padding-bottom:16px;"><div class="form-grid">
      <div class="form-field"><label>Minimum Attendance (%)</label><input name="min_attendance" type="number" min="0" max="100" value="<?= e($settings['min_attendance']) ?>"></div>
      <div class="form-field"><label>Biometric Attendance</label><select name="biometric_attendance"><option value="No"<?= $settings['biometric_attendance'] === 'No' ? ' selected' : '' ?>>No</option><option value="Yes"<?= $settings['biometric_attendance'] === 'Yes' ? ' selected' : '' ?>>Yes</option></select></div>
      <div class="form-field"><label>Anti-Ragging Cell</label><select name="anti_ragging_cell"><option value="Active"<?= $settings['anti_ragging_cell'] === 'Active' ? ' selected' : '' ?>>Active</option><option value="Pending"<?= $settings['anti_ragging_cell'] === 'Pending' ? ' selected' : '' ?>>Pending</option></select></div>
      <div class="form-field"><label>Placement Cell</label><select name="placement_cell"><option value="Active"<?= $settings['placement_cell'] === 'Active' ? ' selected' : '' ?>>Active</option><option value="Pending"<?= $settings['placement_cell'] === 'Pending' ? ' selected' : '' ?>>Pending</option></select></div>
    </div></div></section>

    <!-- DIVISIONS 16, 17, 18: UPLOADS -->
    <?php foreach (['college_logo' => [16, 'College Logo Upload'], 'admin_profile_photo' => [17, 'Admin / Principal Profile Photo Upload']] as $fKey => [$dNum, $dTitle]):
      $up = $files[$fKey] ?? null; $has = is_array($up) && !empty($up['path']);
    ?>
      <section class="division-card" id="div-<?= $dNum ?>"><div class="division-head"><h2 class="division-head-title">Division <?= $dNum ?> &mdash; <?= e($dTitle) ?></h2><span class="division-head-badge">Section <?= $dNum ?></span></div><div class="division-body" style="padding-bottom:16px;">
        <div class="upload-card<?= $has ? ' has-file' : '' ?>">
          <div class="upload-card-head"><span class="upload-card-title"><?= e(RIIT_COLLEGE_FILE_FIELDS[$fKey]['label']) ?></span><span class="badge <?= $has ? 'badge-green' : 'badge-slate' ?>"><?= $has ? 'Uploaded ✓' : 'Optional' ?></span></div>
          <?php if ($has): ?><div class="upload-preview-row"><img src="view_upload.php?type=college_file&amp;field=<?= e($fKey) ?>&amp;v=<?= time() ?>" alt="" class="upload-thumb"><a href="view_upload.php?type=college_file&amp;field=<?= e($fKey) ?>" target="_blank" style="color:#205856;font-weight:600;text-decoration:none;">View File</a></div><?php endif; ?>
          <input type="file" name="<?= e($fKey) ?>" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
          <div style="font-size:0.72rem;color:#536b6a;">JPG / PNG / WEBP &bull; Max 2 MB</div>
        </div>
      </div></section>
    <?php endforeach; ?>

    <section class="division-card" id="div-18"><div class="division-head"><h2 class="division-head-title">Division 18 &mdash; Official Documents Upload</h2><span class="division-head-badge">Section 18</span></div><div class="division-body" style="padding-bottom:16px;"><div class="upload-grid">
      <?php foreach (['college_affiliation_doc', 'college_recognition_doc'] as $fKey):
        $spec = RIIT_COLLEGE_FILE_FIELDS[$fKey]; $up = $files[$fKey] ?? null; $has = is_array($up) && !empty($up['path']);
      ?>
        <div class="upload-card<?= $has ? ' has-file' : '' ?>">
          <div class="upload-card-head"><span class="upload-card-title"><?= e($spec['label']) ?></span><span class="badge <?= $has ? 'badge-green' : 'badge-slate' ?>"><?= $has ? 'Uploaded ✓' : 'Optional' ?></span></div>
          <?php if ($has): ?><div class="upload-preview-row"><a href="view_upload.php?type=college_file&amp;field=<?= e($fKey) ?>" target="_blank" style="color:#205856;font-weight:600;text-decoration:none;"><?= e((string) ($up['name'] ?? 'View Document')) ?> &rarr;</a></div><?php endif; ?>
          <input type="file" name="<?= e($fKey) ?>" accept=".pdf,.jpg,.jpeg,.png,.webp">
          <div style="font-size:0.72rem;color:#536b6a;">PDF / JPG / PNG / WEBP &bull; Max 5 MB</div>
        </div>
      <?php endforeach; ?>
    </div></div></section>

    <section class="division-card" id="div-19"><div class="division-head"><h2 class="division-head-title">Division 19 &mdash; System Modules &amp; Declaration</h2><span class="division-head-badge">Section 19</span></div><div class="division-body" style="padding-bottom:18px;">
      <div class="check-grid" style="margin-bottom:14px;">
        <label class="check-card"><input type="checkbox" name="setup_module_library" value="1"<?= $settings['setup_module_library'] === 'Yes' ? ' checked' : '' ?>><span>Digital Library Module (+&#8377;250)</span></label>
        <label class="check-card"><input type="checkbox" name="setup_module_hostel" value="1"<?= $settings['setup_module_hostel'] === 'Yes' ? ' checked' : '' ?>><span>Hostel Module (+&#8377;250)</span></label>
        <label class="check-card"><input type="checkbox" name="setup_module_transport" value="1"<?= $settings['setup_module_transport'] === 'Yes' ? ' checked' : '' ?>><span>Bus Transport Module (+&#8377;200)</span></label>
        <label class="check-card"><input type="checkbox" name="setup_module_sms" value="1"<?= $settings['setup_module_sms'] === 'Yes' ? ' checked' : '' ?>><span>SMS Alert Module (+&#8377;300)</span></label>
      </div>
      <label class="check-card" style="margin-bottom:16px;">
        <input type="checkbox" name="admin_declaration" value="1"<?= $settings['admin_declaration'] === 'Yes' ? ' checked' : '' ?>>
        <span>I confirm all 19 divisions of <?= e(RIIT_FULL_NAME) ?> setup details are accurate and ready for Teacher Verification.</span>
      </label>
      <div class="actions-row" style="justify-content:flex-end;">
        <button type="submit" name="action" value="save_draft" class="btn btn-secondary">Save Draft &amp; Recalculate Fee</button>
        <button type="submit" name="action" value="submit_verify" class="btn btn-secondary">Send for Teacher Verification</button>
        <button type="submit" name="action" value="create_order" class="btn btn-primary">Save &amp; Create Razorpay Order &rarr;</button>
      </div>
    </div></section>
  </form>

  <!-- SECTION 20: RAZORPAY SETUP FEE PAYMENT -->
  <section class="division-card" id="section-20">
    <div class="division-head">
      <h2 class="division-head-title">Section 20 &mdash; Auto-Calculated Razorpay Payment &amp; Wallet Sync</h2>
      <span class="division-head-badge">Razorpay (.env)</span>
    </div>
    <div class="division-body" style="padding-bottom:22px;">
      <div class="fee-box" style="margin-bottom:16px;">
        <?php foreach ($fee['items'] as $it): ?>
          <div class="fee-row"><span><?= e($it['label']) ?></span><strong>&#8377;<?= e(number_format((int) $it['amount'])) ?>.00</strong></div>
        <?php endforeach; ?>
        <div class="fee-row fee-total"><span>Total College Setup Fee</span><span>&#8377;<?= e(number_format($fee['total_inr'])) ?>.00</span></div>
      </div>

      <div class="rzp-pay-card">
        <?php if ($payStatus === 'Paid'): ?>
          <div class="rzp-badge" style="background:#dcfce7;color:#166534;">&#10003; PAYMENT VERIFIED &amp; CREDITED TO WALLET</div>
          <div class="rzp-amount">&#8377;<?= e(number_format($state['fee_inr'] ?: $fee['total_inr'])) ?>.00</div>
          <div style="font-size:0.84rem;color:#475569;margin-bottom:14px;">Payment ID: <code><?= e($state['payment_id']) ?></code> &bull; Order: <code><?= e($activeOrderId) ?></code></div>
          <a href="razorpay_wallet.php" class="btn btn-primary">Open Razorpay Wallet &rarr;</a>
        <?php else: ?>
          <div class="rzp-badge">Razorpay Gateway &bull; <?= riit_razorpay_is_test_mode() ? 'TEST MODE (.env)' : 'LIVE MODE (.env)' ?></div>
          <div class="rzp-amount">&#8377;<?= e(number_format($fee['total_inr'])) ?>.00</div>
          <?php if (!$rzpConfigured): ?>
            <p style="color:#b91c1c;font-size:0.86rem;">Add Razorpay keys in <code>.env</code> to enable checkout.</p>
          <?php elseif ($activeOrderId === '' || $state['fee_inr'] !== $fee['total_inr']): ?>
            <p style="color:#536b6a;font-size:0.86rem;margin:0;">Click <strong>"Save &amp; Create Razorpay Order"</strong> in Division 19 above to pay automatically via Razorpay.</p>
          <?php else: ?>
            <div style="font-size:0.8rem;color:#536b6a;margin-bottom:14px;">Active Order ID: <code><?= e($activeOrderId) ?></code></div>
            <button type="button" id="rzpSetupBtn" class="btn-rzp">Pay &#8377;<?= e(number_format($fee['total_inr'])) ?> with Razorpay</button>
            <form id="rzpSetupForm" method="post" action="razorpay_college_verify.php" style="display:none;">
              <?= riit_csrf_field() ?>
              <input type="hidden" name="razorpay_order_id" id="setupOrderId">
              <input type="hidden" name="razorpay_payment_id" id="setupPaymentId">
              <input type="hidden" name="razorpay_signature" id="setupSignature">
            </form>
            <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
            <script>
            (function () {
              var btn = document.getElementById('rzpSetupBtn');
              if (!btn || typeof Razorpay === 'undefined') return;
              var rzp = new Razorpay({
                key: <?= json_encode($rzpKeyId) ?>,
                amount: <?= json_encode($fee['total_paise']) ?>,
                currency: 'INR',
                name: <?= json_encode(RIIT_SHORT_NAME . ' CMS') ?>,
                description: 'College Setup & Module Activation Fee',
                image: <?= json_encode(RIIT_LOGO_PATH) ?>,
                order_id: <?= json_encode($activeOrderId) ?>,
                prefill: { name: <?= json_encode($settings['principal_name']) ?>, email: <?= json_encode($settings['college_email']) ?>, contact: <?= json_encode($settings['college_phone']) ?> },
                theme: { color: '#205856' },
                handler: function (res) {
                  document.getElementById('setupOrderId').value = res.razorpay_order_id;
                  document.getElementById('setupPaymentId').value = res.razorpay_payment_id;
                  document.getElementById('setupSignature').value = res.razorpay_signature;
                  document.getElementById('rzpSetupForm').submit();
                }
              });
              btn.addEventListener('click', function () { rzp.open(); });
            })();
            </script>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </section>
<?php endif; ?>
<?php
riit_render_footer();
