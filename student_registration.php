<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';
require_once __DIR__ . '/config/registration_steps.php';
require_once __DIR__ . '/config/uploads.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
if (riit_is_guardian($user)) {
    riit_flash('error', 'Registration forms are managed by students and college administrators.');
    riit_redirect('dashboard.php');
}
$pdo = riit_db();
$isStudent = riit_is_student($user);

$courses = $pdo->query(
    'SELECT id, code, name, department, duration_years, total_semesters FROM courses ORDER BY department ASC, code ASC'
)->fetchAll();
$courseById = [];
foreach ($courses as $c) {
    $courseById[(int) $c['id']] = $c;
}

// =========================================================================
// STAFF VIEW: Review Registrations, Permanent Reg Nos & Razorpay Payments
// =========================================================================
if (!$isStudent) {
    $canApproveRegs = riit_is_admin($user) || riit_is_principal($user);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$canApproveRegs) {
            riit_flash('error', 'Access restricted: only Admin or Principal can approve or modify student registrations.');
            riit_redirect('student_registration.php');
        }
        if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
            riit_flash('error', 'Security token mismatch. Please try again.');
            riit_redirect('student_registration.php');
        }
        $regId = (int) ($_POST['id'] ?? 0);
        $newStatus = (string) ($_POST['reg_status'] ?? '');
        if ($regId > 0 && in_array($newStatus, ['Pending', 'Paid', 'Approved', 'Needs Update'], true)) {
            $stmt = $pdo->prepare(
                'UPDATE student_registrations SET reg_status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            );
            $stmt->execute([$newStatus, $regId]);
            if ($newStatus === 'Approved') {
                $permNo = riit_generate_permanent_reg_no($pdo, $regId);
                $rStmt = $pdo->prepare('SELECT roll_no FROM student_registrations WHERE id = ? LIMIT 1');
                $rStmt->execute([$regId]);
                $roll = (string) ($rStmt->fetchColumn() ?: '');
                if ($roll !== '') {
                    $pdo->prepare("UPDATE students SET status = 'Active' WHERE LOWER(roll_no) = LOWER(?)")->execute([$roll]);
                }
                riit_flash('success', "Registration approved! Student is now Active with Permanent Reg. No: {$permNo}");
            } else {
                riit_flash('success', "Registration status updated to \"{$newStatus}\".");
            }
        }
        riit_redirect('student_registration.php');
    }

    $registrations = $pdo->query(
        'SELECT r.*, c.code AS course_code, c.name AS course_name
         FROM student_registrations r
         LEFT JOIN courses c ON c.id = r.course_id
         ORDER BY r.updated_at DESC, r.id DESC'
    )->fetchAll();

    riit_render_header('Student Registrations', 'registration', $user, $canApproveRegs ? 'Permanent registration numbers & Razorpay payments' : 'View student registrations and slips (read-only for faculty)');
    ?>
    <section class="card">
      <div class="card-head">
        <h2 class="card-title">All Student Registrations (<?= e((string) count($registrations)) ?>)</h2>
        <?php if ($canApproveRegs): ?>
          <span class="badge <?= riit_razorpay_configured() ? 'badge-green' : 'badge-amber' ?>">
            Razorpay: <?= riit_razorpay_configured() ? (riit_razorpay_is_test_mode() ? 'Test Mode (.env)' : 'Live Mode (.env)') : 'Not Configured' ?>
          </span>
        <?php else: ?>
          <span class="badge badge-slate">Faculty Read-Only</span>
        <?php endif; ?>
      </div>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Permanent Reg. No</th>
              <th>Roll / Student</th>
              <th>Program</th>
              <th>Uploads</th>
              <th>Fee / Payment</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($registrations)): ?>
              <tr><td colspan="7" class="empty-state">No student registration forms have been submitted yet.</td></tr>
            <?php else: ?>
              <?php foreach ($registrations as $r):
                $sCls = match ($r['reg_status']) {
                    'Approved' => 'badge-green',
                    'Paid' => 'badge-blue',
                    'Needs Update' => 'badge-red',
                    'Pending' => 'badge-amber',
                    default => 'badge-slate',
                };
                $pCls = ($r['payment_status'] ?? 'Unpaid') === 'Paid' ? 'badge-green' : 'badge-amber';
                $rDocs = json_decode((string) ($r['documents_json'] ?? '{}'), true);
                if (!is_array($rDocs)) {
                    $rDocs = [];
                }
              ?>
                <tr>
                  <td>
                    <?php if (!empty($r['permanent_reg_no'])): ?>
                      <code style="font-weight:700;color:#0f766e;"><?= e($r['permanent_reg_no']) ?></code>
                    <?php else: ?>
                      <span class="badge badge-slate">Pending Issue</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div><strong><?= e($r['roll_no']) ?></strong> &mdash; <?= e($r['full_name']) ?></div>
                    <div style="font-size:0.75rem;color:#64748b;"><?= e($r['email']) ?></div>
                  </td>
                  <td>
                    <span class="badge badge-blue"><?= e($r['course_code'] ?? 'N/A') ?></span>
                    <span style="font-size:0.78rem;color:#475569;"> Sem <?= e((string) $r['semester']) ?></span>
                  </td>
                  <td>
                    <?php if (empty($rDocs)): ?>
                      <span style="font-size:0.76rem;color:#94a3b8;">None yet</span>
                    <?php else: ?>
                      <div class="actions-row" style="gap:4px;">
                        <?php foreach ($rDocs as $fKey => $fMeta): if (!isset(RIIT_DOC_FIELDS[$fKey])) continue; ?>
                          <a href="view_upload.php?type=doc&amp;reg_id=<?= e((string) $r['id']) ?>&amp;field=<?= e($fKey) ?>" target="_blank" class="badge badge-blue" style="text-decoration:none;"><?= e($fKey === 'profile_photo' ? 'Photo' : str_replace(['doc_', '_'], ['', ' '], ucwords($fKey, '_'))) ?></a>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div><strong>&#8377;<?= e(number_format((int) ($r['fee_amount'] ?? 0))) ?></strong> <span class="badge <?= e($pCls) ?>"><?= e($r['payment_status'] ?? 'Unpaid') ?></span></div>
                    <?php if (!empty($r['razorpay_payment_id'])): ?>
                      <div style="font-size:0.72rem;color:#64748b;"><?= e($r['razorpay_payment_id']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td><span class="badge <?= e($sCls) ?>"><?= e($r['reg_status']) ?></span></td>
                  <td>
                    <div class="actions-row" style="margin:0;gap:6px;">
                      <a href="confirmation_slip.php?reg_id=<?= e((string) $r['id']) ?>" target="_blank" class="btn btn-secondary btn-sm">Slip</a>
                      <?php if ($canApproveRegs): ?>
                        <form method="post" action="student_registration.php" class="actions-row" style="margin:0;gap:6px;">
                          <?= riit_csrf_field() ?>
                          <input type="hidden" name="id" value="<?= e((string) $r['id']) ?>">
                          <button type="submit" name="reg_status" value="Approved" class="btn btn-primary btn-sm">Approve</button>
                          <button type="submit" name="reg_status" value="Needs Update" class="btn btn-secondary btn-sm">Request Update</button>
                        </form>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
    <?php
    riit_render_footer();
    exit;
}

// =========================================================================
// STUDENT VIEW: Single-Page Form Organized by Divisions & 25 Sections
//               + Permanent Registration Number + Razorpay Payment (.env)
// =========================================================================
$userId = (int) ($user['id'] ?? 0);
$studentProfile = riit_student_record($pdo, $user);

$regStmt = $pdo->prepare('SELECT * FROM student_registrations WHERE user_id = ? LIMIT 1');
$regStmt->execute([$userId]);
$existing = $regStmt->fetch() ?: null;

$details = [];
if ($existing && !empty($existing['details_json'])) {
    $decoded = json_decode((string) $existing['details_json'], true);
    if (is_array($decoded)) {
        $details = $decoded;
    }
}

$documents = [];
if ($existing && !empty($existing['documents_json'])) {
    $decodedDocs = json_decode((string) $existing['documents_json'], true);
    if (is_array($decodedDocs)) {
        $documents = $decodedDocs;
    }
}

$core = [
    'roll_no' => (string) ($existing['roll_no'] ?? $studentProfile['roll_no'] ?? $user['username']),
    'full_name' => (string) ($existing['full_name'] ?? $studentProfile['full_name'] ?? $user['full_name']),
    'email' => (string) ($existing['email'] ?? $studentProfile['email'] ?? $user['email']),
    'phone' => (string) ($existing['phone'] ?? $studentProfile['phone'] ?? ''),
    'dob' => (string) ($existing['dob'] ?? ''),
    'gender' => (string) ($existing['gender'] ?? 'Male'),
    'guardian_name' => (string) ($existing['guardian_name'] ?? ''),
    'guardian_phone' => (string) ($existing['guardian_phone'] ?? ''),
    'address' => (string) ($existing['address'] ?? ''),
    'course_id' => (string) ($existing['course_id'] ?? $studentProfile['course_id'] ?? ''),
    'semester' => (string) ($existing['semester'] ?? $studentProfile['semester'] ?? '1'),
    'previous_qualification' => (string) ($existing['previous_qualification'] ?? 'Higher Secondary (10+2)'),
    'board_university' => (string) ($existing['board_university'] ?? ''),
    'passing_year' => (string) ($existing['passing_year'] ?? date('Y')),
    'percentage' => (string) ($existing['percentage'] ?? ''),
];

$isPaid = $existing !== null && ($existing['payment_status'] ?? '') === 'Paid';
$isApproved = $existing !== null && ($existing['reg_status'] ?? '') === 'Approved';
$isLocked = $isPaid || $isApproved;
$permRegNo = (string) ($existing['permanent_reg_no'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('student_registration.php');
    }

    if ($isLocked) {
        riit_flash('error', 'Your registration is already finalized and locked.');
        riit_redirect('student_registration.php#payment-section');
    }

    $action = (string) ($_POST['action'] ?? 'save_all');
    $str = static fn(string $k, string $default = ''): string => trim((string) ($_POST[$k] ?? $default));

    // Read all 24 sections from the single form
    $core['full_name'] = $str('full_name', $core['full_name']);
    $core['email'] = $str('email', $core['email']);
    $core['phone'] = $str('phone', $core['phone']);
    $core['dob'] = $str('dob');
    $details['birthplace'] = $str('birthplace');
    $core['gender'] = $str('gender', 'Male');
    $details['marital_status'] = $str('marital_status', 'Single');
    $details['blood_group'] = $str('blood_group');
    $details['nationality'] = $str('nationality', 'Indian');
    $details['category'] = $str('category', 'General');
    $details['religion'] = $str('religion');
    $details['mother_tongue'] = $str('mother_tongue', 'Bengali');

    $details['alt_phone'] = $str('alt_phone');
    $details['whatsapp'] = $str('whatsapp', $core['phone']);
    $details['pres_street'] = $str('pres_street');
    $details['pres_city'] = $str('pres_city', 'Raniganj');
    $details['pres_district'] = $str('pres_district', 'Paschim Bardhaman');
    $details['pres_state'] = $str('pres_state', 'West Bengal');
    $details['pres_pin'] = $str('pres_pin');
    $core['address'] = trim(implode(', ', array_filter([
        $details['pres_street'],
        $details['pres_city'],
        $details['pres_district'],
        $details['pres_state'],
        $details['pres_pin'] !== '' ? 'PIN ' . $details['pres_pin'] : '',
    ])));
    $details['perm_same'] = isset($_POST['perm_same']) ? 'Yes' : 'No';
    $details['perm_address'] = $details['perm_same'] === 'Yes' ? $core['address'] : $str('perm_address');
    $details['father_name'] = $str('father_name');
    $details['father_occ'] = $str('father_occ');
    $details['mother_name'] = $str('mother_name');
    $details['mother_occ'] = $str('mother_occ');
    $core['guardian_name'] = $str('guardian_name', $details['father_name']);
    $details['guardian_relation'] = $str('guardian_relation', 'Parent');
    $core['guardian_phone'] = $str('guardian_phone');

    $cid = (int) ($_POST['course_id'] ?? 0);
    if ($cid > 0 && isset($courseById[$cid])) {
        $core['course_id'] = (string) $cid;
    }
    $selCourseForSub = $courseById[(int) $core['course_id']] ?? null;
    $subPack = riit_subjects_for_course($selCourseForSub);
    // Major & Minor are auto-assigned by program; Supporting courses are freely selected by student
    $details['major_subjects'] = $subPack['major'];
    $details['minor_subjects'] = $subPack['minor'];
    $rawSupporting = $_POST['supporting_subjects'] ?? [];
    if (!is_array($rawSupporting)) {
        $rawSupporting = [];
    }
    $details['supporting_subjects'] = array_values(array_intersect(
        array_map('strval', $rawSupporting),
        $subPack['supporting']
    ));
    $core['semester'] = (string) max(1, min(8, (int) ($_POST['semester'] ?? 1)));
    $details['batch_year'] = $str('batch_year', date('Y') . '–' . (date('Y') + 4));
    $details['admission_type'] = $str('admission_type', 'Regular');
    $details['x_board'] = $str('x_board');
    $details['x_year'] = $str('x_year');
    $details['x_percent'] = $str('x_percent');
    $core['previous_qualification'] = $str('previous_qualification', 'Higher Secondary (10+2)');
    $core['board_university'] = $str('board_university');
    $details['xii_stream'] = $str('xii_stream', 'Science');
    $core['passing_year'] = $str('passing_year');
    $core['percentage'] = $str('percentage');
    $details['ug_degree'] = $str('ug_degree');
    $details['ug_university'] = $str('ug_university');
    $details['entrance_exam'] = $str('entrance_exam');
    $details['entrance_score'] = $str('entrance_score');

    $details['abc_id'] = $str('abc_id');
    $details['govt_id_type'] = $str('govt_id_type', 'Aadhaar');
    $details['govt_id_last4'] = substr(preg_replace('/[^0-9A-Za-z]/', '', $str('govt_id_last4')), 0, 4);
    $details['hostel_required'] = $str('hostel_required', 'No');
    $details['hostel_type'] = $str('hostel_type', 'Shared');
    $details['transport_required'] = $str('transport_required', 'No');
    $details['boarding_stop'] = $str('boarding_stop');
    $details['library_access'] = isset($_POST['library_access']) ? 'Yes' : 'No';
    $details['lab_access'] = isset($_POST['lab_access']) ? 'Yes' : 'No';
    $details['medical_notes'] = $str('medical_notes');
    $details['doc_photo'] = isset($_POST['doc_photo']) ? 'Yes' : 'No';
    $details['doc_signature'] = isset($_POST['doc_signature']) ? 'Yes' : 'No';
    $details['doc_marksheet'] = isset($_POST['doc_marksheet']) ? 'Yes' : 'No';
    $details['doc_idproof'] = isset($_POST['doc_idproof']) ? 'Yes' : 'No';
    $details['doc_transfer'] = isset($_POST['doc_transfer']) ? 'Yes' : 'No';

    $details['fee_acknowledged'] = isset($_POST['fee_acknowledged']) ? 'Yes' : 'No';
    $details['scholarship_apply'] = $str('scholarship_apply', 'No');
    $details['scholarship_type'] = $str('scholarship_type');
    $details['scholarship_note'] = $str('scholarship_note');
    $details['consent_student'] = isset($_POST['consent_student']) ? 'Yes' : 'No';
    $details['consent_rules'] = isset($_POST['consent_rules']) ? 'Yes' : 'No';
    $details['final_reviewed'] = 'Yes';

    $selectedCourse = $courseById[(int) $core['course_id']] ?? null;
    $fee = riit_calculate_fee_breakdown($details, $selectedCourse, (int) $core['semester'], $pdo);

    // Handle Profile Photo & Document file uploads securely
    $uploadErrors = [];
    foreach (RIIT_DOC_FIELDS as $fieldKey => $spec) {
        if (!isset($_FILES[$fieldKey]) || !is_array($_FILES[$fieldKey])) {
            continue;
        }
        $oldPath = isset($documents[$fieldKey]['path']) ? (string) $documents[$fieldKey]['path'] : null;
        $res = riit_handle_upload($_FILES[$fieldKey], $fieldKey, $oldPath);
        if (!empty($res['ok'])) {
            $documents[$fieldKey] = $res['meta'];
            // Permanently save profile photo to students table immediately
            if ($fieldKey === 'profile_photo' && $studentProfile !== null) {
                $pdo->prepare('UPDATE students SET profile_photo = ? WHERE id = ?')
                    ->execute([$res['meta']['path'], (int) $studentProfile['id']]);
            }
        } elseif (empty($res['empty']) && !empty($res['error'])) {
            $uploadErrors[] = $res['error'];
        }
    }

    $json = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $docsJson = json_encode($documents, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $courseIdDb = ((int) $core['course_id']) > 0 ? (int) $core['course_id'] : null;
    $passYearDb = ((int) $core['passing_year']) > 0 ? (int) $core['passing_year'] : null;

    $upsert = $pdo->prepare(
        'INSERT INTO student_registrations
           (user_id, roll_no, full_name, email, phone, dob, gender, guardian_name, guardian_phone,
            address, course_id, semester, previous_qualification, board_university, passing_year,
            percentage, current_step, details_json, documents_json, fee_amount, reg_status, submitted_at, updated_at)
         VALUES
           (:user_id, :roll_no, :full_name, :email, :phone, :dob, :gender, :guardian_name, :guardian_phone,
            :address, :course_id, :semester, :prev_qual, :board, :passing_year,
            :percentage, 24, :details_json, :documents_json, :fee_amount, \'Draft\', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
         ON CONFLICT(user_id) DO UPDATE SET
           full_name = excluded.full_name,
           email = excluded.email,
           phone = excluded.phone,
           dob = excluded.dob,
           gender = excluded.gender,
           guardian_name = excluded.guardian_name,
           guardian_phone = excluded.guardian_phone,
           address = excluded.address,
           course_id = excluded.course_id,
           semester = excluded.semester,
           previous_qualification = excluded.previous_qualification,
           board_university = excluded.board_university,
           passing_year = excluded.passing_year,
           percentage = excluded.percentage,
           current_step = 24,
           details_json = excluded.details_json,
           documents_json = excluded.documents_json,
           fee_amount = excluded.fee_amount,
           updated_at = CURRENT_TIMESTAMP'
    );
    $upsert->execute([
        ':user_id' => $userId,
        ':roll_no' => $core['roll_no'],
        ':full_name' => $core['full_name'],
        ':email' => $core['email'],
        ':phone' => $core['phone'],
        ':dob' => $core['dob'],
        ':gender' => $core['gender'],
        ':guardian_name' => $core['guardian_name'],
        ':guardian_phone' => $core['guardian_phone'],
        ':address' => $core['address'],
        ':course_id' => $courseIdDb,
        ':semester' => (int) $core['semester'],
        ':prev_qual' => $core['previous_qualification'],
        ':board' => $core['board_university'],
        ':passing_year' => $passYearDb,
        ':percentage' => $core['percentage'],
        ':details_json' => $json,
        ':documents_json' => $docsJson,
        ':fee_amount' => $fee['total_inr'],
    ]);

    if (!empty($uploadErrors)) {
        riit_flash('error', implode(' ', $uploadErrors));
        riit_redirect('student_registration.php#division-d');
    }

    $regId = $existing ? (int) $existing['id'] : (int) $pdo->lastInsertId();

    if ($action === 'create_order') {
        if ($core['full_name'] === '' || $core['dob'] === '' || $core['phone'] === '' || $details['pres_street'] === '' || $core['guardian_name'] === '' || !$courseIdDb) {
            riit_flash('error', 'Please complete required (*) fields in Divisions A, B, and C before proceeding to payment.');
            riit_redirect('student_registration.php#division-a');
        }
        if ($details['consent_student'] !== 'Yes' || $details['consent_rules'] !== 'Yes') {
            riit_flash('error', 'Please tick both declaration checkboxes in Section 23 before paying.');
            riit_redirect('student_registration.php#division-e');
        }

        $receipt = 'RIIT-' . preg_replace('/[^A-Z0-9]/', '', strtoupper($core['roll_no'])) . '-' . time();
        $order = riit_razorpay_create_order($fee['total_paise'], $receipt, [
            'roll_no' => $core['roll_no'],
            'student_name' => $core['full_name'],
            'course' => (string) ($selectedCourse['code'] ?? 'RIIT'),
        ]);

        if (!empty($order['ok'])) {
            $updOrder = $pdo->prepare(
                'UPDATE student_registrations SET razorpay_order_id = ?, fee_amount = ?, current_step = 25, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?'
            );
            $updOrder->execute([$order['order_id'], $fee['total_inr'], $regId, $userId]);
            riit_flash('success', 'Form saved and Razorpay order created! Click "Pay Now with Razorpay" below.');
            riit_redirect('student_registration.php#payment-section');
        }

        riit_flash('error', (string) ($order['error'] ?? 'Could not create Razorpay order.'));
        riit_redirect('student_registration.php#payment-section');
    }

    riit_flash('success', 'Your registration form draft has been saved.');
    riit_redirect('student_registration.php#payment-section');
}

$selectedCourse = $courseById[(int) $core['course_id']] ?? null;
$fee = riit_calculate_fee_breakdown($details, $selectedCourse, (int) $core['semester'], $pdo);
$activeSubjects = riit_subjects_for_course($selectedCourse);
$chosenSupporting = is_array($details['supporting_subjects'] ?? null) ? $details['supporting_subjects'] : [];
$subjectCatalogJson = [];
foreach ($courses as $cItem) {
    $subjectCatalogJson[(string) $cItem['id']] = riit_subjects_for_course($cItem);
}
$activeOrderId = (string) ($existing['razorpay_order_id'] ?? '');
$savedPaymentId = (string) ($existing['razorpay_payment_id'] ?? '');
$rzpKeyId = riit_razorpay_key_id();
$rzpConfigured = riit_razorpay_configured();

$statusLabel = $isApproved ? 'Approved' : ($isPaid ? 'Paid & Registered' : ($existing ? 'Draft Saved' : 'Not Submitted'));
$statusCls = $isApproved ? 'badge-green' : ($isPaid ? 'badge-blue' : ($existing ? 'badge-amber' : 'badge-slate'));

riit_render_header('Registration for Student', 'registration', $user, 'Single-page official form by Divisions & Sections (25 Sections + Razorpay)');
?>
<div class="card no-print" style="padding:16px 20px;margin-bottom:14px;">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
    <div>
      <strong style="font-size:0.96rem;color:#091c38;">New Admission Permanent Registration Form</strong>
      <div style="font-size:0.8rem;color:#64748b;margin-top:2px;">
        Roll No: <strong><?= e($core['roll_no']) ?></strong> &bull; 5 Divisions &bull; 25 Numbered Sections &bull; Razorpay Checkout
      </div>
    </div>
    <span class="badge <?= e($statusCls) ?>"><?= e($statusLabel) ?></span>
  </div>
</div>

<?php if ($isPaid || $permRegNo !== ''): ?>
  <section class="perm-no-banner" id="payment-section">
    <div>
      <div style="font-size:0.75rem;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:#0f766e;">Permanent Registration Number Issued</div>
      <div class="perm-no-code"><?= e($permRegNo !== '' ? $permRegNo : 'Pending Generation') ?></div>
      <div style="font-size:0.82rem;color:#334155;margin-top:2px;">Official record verified for <strong><?= e($core['full_name']) ?></strong> (<?= e($core['roll_no']) ?>)</div>
    </div>
    <div class="actions-row no-print">
      <a href="confirmation_slip.php" class="btn btn-primary btn-sm">Open Printable Confirmation Slip (with Photo &amp; QR)</a>
      <a href="dashboard.php" class="btn btn-secondary btn-sm">My Dashboard</a>
    </div>
  </section>

  <section class="receipt-box">
    <div class="receipt-head">
      <div style="display:flex;align-items:center;gap:12px;">
        <div style="width:52px;height:52px;border-radius:12px;overflow:hidden;border:1.5px solid #cbd5e1;background:#ed1c24;flex-shrink:0;">
          <?= riit_logo_markup() ?>
        </div>
        <div>
          <div style="font-weight:800;font-size:1.05rem;color:#091c38;"><?= e(RIIT_FULL_NAME) ?></div>
          <div style="font-size:0.8rem;color:#64748b;">Permanent Student Registration &amp; Fee Receipt</div>
        </div>
      </div>
      <span class="badge badge-green">VERIFIED &bull; PAID</span>
    </div>
    <div class="table-wrap">
      <table>
        <tbody>
          <tr><th style="width:32%;">Permanent Registration No</th><td><strong style="color:#0f766e;font-size:1rem;"><?= e($permRegNo) ?></strong></td></tr>
          <tr><th>Roll Number</th><td><strong><?= e($core['roll_no']) ?></strong></td></tr>
          <tr><th>Student Name</th><td><?= e($core['full_name']) ?></td></tr>
          <tr><th>Course / Semester</th><td><?= e($selectedCourse ? ($selectedCourse['code'] . ' — ' . $selectedCourse['name']) : 'N/A') ?> &bull; Semester <?= e($core['semester']) ?></td></tr>
          <tr><th>Total Paid</th><td><strong>&#8377;<?= e(number_format((int) ($existing['fee_amount'] ?? $fee['total_inr']))) ?>.00 INR</strong></td></tr>
          <tr><th>Razorpay Order ID</th><td><code><?= e($activeOrderId) ?></code></td></tr>
          <tr><th>Razorpay Payment ID</th><td><code><?= e($savedPaymentId) ?></code></td></tr>
          <tr><th>Date &amp; Status</th><td><?= e(date('d M Y, h:i A', strtotime((string) ($existing['updated_at'] ?? 'now')))) ?> &bull; <span class="badge <?= e($statusCls) ?>"><?= e($statusLabel) ?></span></td></tr>
        </tbody>
      </table>
    </div>
  </section>
<?php else: ?>
  <nav class="division-nav no-print" aria-label="Jump to division">
    <a href="#division-a" class="division-pill">Div A: Personal (1–5)</a>
    <a href="#division-b" class="division-pill">Div B: Contact &amp; Guardian (6–10)</a>
    <a href="#division-c" class="division-pill">Div C: Academic (11–15)</a>
    <a href="#division-d" class="division-pill">Div D: Campus &amp; Docs (16–20)</a>
    <a href="#division-e" class="division-pill">Div E: Fee &amp; Declaration (21–24)</a>
    <a href="#payment-section" class="division-pill is-pay">Step 25: Razorpay Payment</a>
  </nav>

  <form method="post" action="student_registration.php" enctype="multipart/form-data">
    <?= riit_csrf_field() ?>

    <!-- DIVISION A: PERSONAL IDENTITY (SECTIONS 1–5) -->
    <section class="division-card" id="division-a">
      <div class="division-head">
        <h2 class="division-head-title">Division A &mdash; Personal Identity</h2>
        <span class="division-head-badge">Sections 1 &ndash; 5</span>
      </div>
      <div class="division-body">
        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">01</span> Student Identity Confirmation</h3>
          <div class="form-grid">
            <div class="form-field"><label for="roll_no">Roll Number / Student ID</label><input id="roll_no" type="text" value="<?= e($core['roll_no']) ?>" readonly style="background:#f8fafc;color:#475569;"></div>
            <div class="form-field"><label for="full_name">Full Name *</label><input id="full_name" name="full_name" type="text" required value="<?= e($core['full_name']) ?>"></div>
            <div class="form-field"><label for="email">Email Address *</label><input id="email" name="email" type="email" required value="<?= e($core['email']) ?>"></div>
            <div class="form-field"><label for="phone">Primary Mobile Number *</label><input id="phone" name="phone" type="tel" required value="<?= e($core['phone']) ?>" placeholder="10-digit mobile"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">02</span> Date of Birth &amp; Birthplace</h3>
          <div class="form-grid">
            <div class="form-field"><label for="dob">Date of Birth *</label><input id="dob" name="dob" type="date" required value="<?= e($core['dob']) ?>"></div>
            <div class="form-field"><label for="birthplace">Place of Birth</label><input id="birthplace" name="birthplace" type="text" value="<?= e((string) ($details['birthplace'] ?? '')) ?>" placeholder="City / Town"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">03</span> Gender &amp; Marital Status</h3>
          <div class="form-grid">
            <div class="form-field"><label for="gender">Gender *</label><select id="gender" name="gender"><?php foreach (['Male', 'Female', 'Other', 'Prefer not to say'] as $g): ?><option value="<?= e($g) ?>"<?= $core['gender'] === $g ? ' selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?></select></div>
            <div class="form-field"><label for="marital_status">Marital Status</label><select id="marital_status" name="marital_status"><?php foreach (['Single', 'Married', 'Prefer not to say'] as $m): ?><option value="<?= e($m) ?>"<?= ($details['marital_status'] ?? 'Single') === $m ? ' selected' : '' ?>><?= e($m) ?></option><?php endforeach; ?></select></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">04</span> Blood Group &amp; Nationality</h3>
          <div class="form-grid">
            <div class="form-field"><label for="blood_group">Blood Group</label><select id="blood_group" name="blood_group"><option value="">-- Select --</option><?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $bg): ?><option value="<?= e($bg) ?>"<?= ($details['blood_group'] ?? '') === $bg ? ' selected' : '' ?>><?= e($bg) ?></option><?php endforeach; ?></select></div>
            <div class="form-field"><label for="nationality">Nationality</label><input id="nationality" name="nationality" type="text" value="<?= e((string) ($details['nationality'] ?? 'Indian')) ?>"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">05</span> Category, Religion &amp; Mother Tongue</h3>
          <div class="form-grid">
            <div class="form-field"><label for="category">Category</label><select id="category" name="category"><?php foreach (['General', 'SC', 'ST', 'OBC-A', 'OBC-B', 'EWS'] as $cat): ?><option value="<?= e($cat) ?>"<?= ($details['category'] ?? 'General') === $cat ? ' selected' : '' ?>><?= e($cat) ?></option><?php endforeach; ?></select></div>
            <div class="form-field"><label for="religion">Religion</label><input id="religion" name="religion" type="text" value="<?= e((string) ($details['religion'] ?? '')) ?>" placeholder="Optional"></div>
            <div class="form-field"><label for="mother_tongue">Mother Tongue</label><input id="mother_tongue" name="mother_tongue" type="text" value="<?= e((string) ($details['mother_tongue'] ?? 'Bengali')) ?>"></div>
          </div>
        </div>
      </div>
    </section>

    <!-- DIVISION B: CONTACT & GUARDIAN (SECTIONS 6–10) -->
    <section class="division-card" id="division-b">
      <div class="division-head">
        <h2 class="division-head-title">Division B &mdash; Contact &amp; Guardian Details</h2>
        <span class="division-head-badge">Sections 6 &ndash; 10</span>
      </div>
      <div class="division-body">
        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">06</span> Alternate &amp; WhatsApp Contact</h3>
          <div class="form-grid">
            <div class="form-field"><label for="alt_phone">Alternate Phone</label><input id="alt_phone" name="alt_phone" type="tel" value="<?= e((string) ($details['alt_phone'] ?? '')) ?>" placeholder="Backup contact number"></div>
            <div class="form-field"><label for="whatsapp">WhatsApp Number</label><input id="whatsapp" name="whatsapp" type="tel" value="<?= e((string) ($details['whatsapp'] ?? $core['phone'])) ?>"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">07</span> Present Residential Address</h3>
          <div class="form-grid">
            <div class="form-field full"><label for="pres_street">Street / House / Locality *</label><input id="pres_street" name="pres_street" type="text" required value="<?= e((string) ($details['pres_street'] ?? '')) ?>" placeholder="House no, road, locality"></div>
            <div class="form-field"><label for="pres_city">City / Town *</label><input id="pres_city" name="pres_city" type="text" value="<?= e((string) ($details['pres_city'] ?? 'Raniganj')) ?>"></div>
            <div class="form-field"><label for="pres_district">District *</label><input id="pres_district" name="pres_district" type="text" value="<?= e((string) ($details['pres_district'] ?? 'Paschim Bardhaman')) ?>"></div>
            <div class="form-field"><label for="pres_state">State *</label><input id="pres_state" name="pres_state" type="text" value="<?= e((string) ($details['pres_state'] ?? 'West Bengal')) ?>"></div>
            <div class="form-field"><label for="pres_pin">PIN Code *</label><input id="pres_pin" name="pres_pin" type="text" maxlength="6" value="<?= e((string) ($details['pres_pin'] ?? '713347')) ?>"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">08</span> Permanent Address</h3>
          <label class="check-card" style="margin-bottom:10px;">
            <input type="checkbox" name="perm_same" value="1"<?= ($details['perm_same'] ?? 'Yes') === 'Yes' ? ' checked' : '' ?>>
            <span>Same as present residential address</span>
          </label>
          <div class="form-field"><label for="perm_address">Permanent Address (if different)</label><textarea id="perm_address" name="perm_address" placeholder="Leave blank if same as present address"><?= e((string) ($details['perm_address'] ?? '')) ?></textarea></div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">09</span> Parent Details</h3>
          <div class="form-grid">
            <div class="form-field"><label for="father_name">Father's Full Name</label><input id="father_name" name="father_name" type="text" value="<?= e((string) ($details['father_name'] ?? '')) ?>"></div>
            <div class="form-field"><label for="father_occ">Father's Occupation</label><input id="father_occ" name="father_occ" type="text" value="<?= e((string) ($details['father_occ'] ?? '')) ?>"></div>
            <div class="form-field"><label for="mother_name">Mother's Full Name</label><input id="mother_name" name="mother_name" type="text" value="<?= e((string) ($details['mother_name'] ?? '')) ?>"></div>
            <div class="form-field"><label for="mother_occ">Mother's Occupation</label><input id="mother_occ" name="mother_occ" type="text" value="<?= e((string) ($details['mother_occ'] ?? '')) ?>"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">10</span> Local Guardian &amp; Emergency Contact</h3>
          <div class="form-grid">
            <div class="form-field"><label for="guardian_name">Guardian Full Name *</label><input id="guardian_name" name="guardian_name" type="text" required value="<?= e($core['guardian_name']) ?>"></div>
            <div class="form-field"><label for="guardian_relation">Relationship</label><input id="guardian_relation" name="guardian_relation" type="text" value="<?= e((string) ($details['guardian_relation'] ?? 'Parent')) ?>"></div>
            <div class="form-field"><label for="guardian_phone">Guardian Mobile *</label><input id="guardian_phone" name="guardian_phone" type="tel" value="<?= e($core['guardian_phone']) ?>" placeholder="Emergency contact"></div>
          </div>
        </div>
      </div>
    </section>

    <!-- DIVISION C: ACADEMIC PROFILE (SECTIONS 11–15) -->
    <section class="division-card" id="division-c">
      <div class="division-head">
        <h2 class="division-head-title">Division C &mdash; Academic Profile &amp; Qualifications</h2>
        <span class="division-head-badge">Sections 11 &ndash; 15</span>
      </div>
      <div class="division-body">
        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">11</span> Course / Program &amp; Subject Selection</h3>
          <div class="form-field" style="margin-bottom:14px;">
            <label for="course_id">Select Course / Academic Program *</label>
            <select id="course_id" name="course_id" required>
              <option value="">-- Choose your program (e.g. BCA / BBA) --</option>
              <?php foreach ($courses as $c): ?>
                <option value="<?= e((string) $c['id']) ?>"<?= (int) $core['course_id'] === (int) $c['id'] ? ' selected' : '' ?>>
                  <?= e($c['code'] . ' — ' . $c['name'] . ' (' . $c['department'] . ' • ' . $c['duration_years'] . ' yrs)') ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-grid" style="margin-bottom:12px;">
            <div style="border:1.5px solid #bfdbfe;background:#eff6ff;border-radius:12px;padding:12px 14px;">
              <div style="font-size:0.72rem;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#1e40af;margin-bottom:8px;">
                Major Courses (Auto-Assigned)
              </div>
              <div id="majorSubjectsBox" style="display:flex;flex-wrap:wrap;gap:6px;">
                <?php foreach ($activeSubjects['major'] as $ms): ?>
                  <span class="badge badge-blue"><?= e($ms) ?></span>
                <?php endforeach; ?>
              </div>
            </div>

            <div style="border:1.5px solid #99f6e4;background:#f0fdfa;border-radius:12px;padding:12px 14px;">
              <div style="font-size:0.72rem;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#0f766e;margin-bottom:8px;">
                Minor Courses (Auto-Assigned)
              </div>
              <div id="minorSubjectsBox" style="display:flex;flex-wrap:wrap;gap:6px;">
                <?php foreach ($activeSubjects['minor'] as $mn): ?>
                  <span class="badge badge-green"><?= e($mn) ?></span>
                <?php endforeach; ?>
              </div>
            </div>
          </div>

          <div>
            <div style="font-size:0.74rem;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#475569;margin-bottom:8px;">
              Supporting / Elective Courses (Choose Your Subjects)
            </div>
            <div id="supportingSubjectsBox" class="check-grid">
              <?php foreach ($activeSubjects['supporting'] as $sup):
                $supChecked = in_array($sup, $chosenSupporting, true);
              ?>
                <label class="check-card">
                  <input type="checkbox" name="supporting_subjects[]" value="<?= e($sup) ?>"<?= $supChecked ? ' checked' : '' ?>>
                  <span><?= e($sup) ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          </div>

          <script>
          (function () {
            var sel = document.getElementById('course_id');
            var catalog = <?= json_encode($subjectCatalogJson, JSON_UNESCAPED_UNICODE) ?>;
            var majorBox = document.getElementById('majorSubjectsBox');
            var minorBox = document.getElementById('minorSubjectsBox');
            var supBox = document.getElementById('supportingSubjectsBox');
            if (!sel || !majorBox || !minorBox || !supBox) return;

            function makeBadge(text, cls) {
              var s = document.createElement('span');
              s.className = 'badge ' + cls;
              s.textContent = text;
              return s;
            }
            sel.addEventListener('change', function () {
              var pack = catalog[sel.value];
              if (!pack) return;
              majorBox.innerHTML = '';
              pack.major.forEach(function (t) { majorBox.appendChild(makeBadge(t, 'badge-blue')); });
              minorBox.innerHTML = '';
              pack.minor.forEach(function (t) { minorBox.appendChild(makeBadge(t, 'badge-green')); });
              supBox.innerHTML = '';
              pack.supporting.forEach(function (t) {
                var lbl = document.createElement('label');
                lbl.className = 'check-card';
                var cb = document.createElement('input');
                cb.type = 'checkbox';
                cb.name = 'supporting_subjects[]';
                cb.value = t;
                var sp = document.createElement('span');
                sp.textContent = t;
                lbl.appendChild(cb);
                lbl.appendChild(sp);
                supBox.appendChild(lbl);
              });
            });
          })();
          </script>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">12</span> Semester, Batch &amp; Admission Type</h3>
          <div class="form-grid">
            <div class="form-field"><label for="semester">Semester *</label><select id="semester" name="semester"><?php for ($s = 1; $s <= 8; $s++): ?><option value="<?= $s ?>"<?= (int) $core['semester'] === $s ? ' selected' : '' ?>>Semester <?= $s ?></option><?php endfor; ?></select></div>
            <div class="form-field"><label for="batch_year">Academic Session / Batch</label><input id="batch_year" name="batch_year" type="text" value="<?= e((string) ($details['batch_year'] ?? date('Y') . '–' . (date('Y') + 4))) ?>"></div>
            <div class="form-field"><label for="admission_type">Admission Mode</label><select id="admission_type" name="admission_type"><?php foreach (['Regular', 'Lateral Entry', 'Transfer'] as $at): ?><option value="<?= e($at) ?>"<?= ($details['admission_type'] ?? 'Regular') === $at ? ' selected' : '' ?>><?= e($at) ?></option><?php endforeach; ?></select></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">13</span> Class 10 (Secondary / Madhyamik) Details</h3>
          <div class="form-grid">
            <div class="form-field"><label for="x_board">Board</label><input id="x_board" name="x_board" type="text" value="<?= e((string) ($details['x_board'] ?? '')) ?>" placeholder="e.g. WBBSE / CBSE / ICSE"></div>
            <div class="form-field"><label for="x_year">Passing Year</label><input id="x_year" name="x_year" type="number" min="1990" max="<?= e(date('Y')) ?>" value="<?= e((string) ($details['x_year'] ?? '')) ?>"></div>
            <div class="form-field"><label for="x_percent">Percentage / Grade</label><input id="x_percent" name="x_percent" type="text" value="<?= e((string) ($details['x_percent'] ?? '')) ?>" placeholder="e.g. 84%"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">14</span> Class 12 (Higher Secondary / Diploma) Details</h3>
          <div class="form-grid">
            <div class="form-field"><label for="previous_qualification">Qualification Level</label><select id="previous_qualification" name="previous_qualification"><?php foreach (['Higher Secondary (10+2)', 'Diploma', 'Graduation (UG)', 'Other'] as $q): ?><option value="<?= e($q) ?>"<?= $core['previous_qualification'] === $q ? ' selected' : '' ?>><?= e($q) ?></option><?php endforeach; ?></select></div>
            <div class="form-field"><label for="board_university">Board / University</label><input id="board_university" name="board_university" type="text" value="<?= e($core['board_university']) ?>" placeholder="e.g. WBCHSE / CBSE"></div>
            <div class="form-field"><label for="xii_stream">Stream</label><select id="xii_stream" name="xii_stream"><?php foreach (['Science', 'Commerce', 'Arts / Humanities', 'Computer / Vocational'] as $st): ?><option value="<?= e($st) ?>"<?= ($details['xii_stream'] ?? 'Science') === $st ? ' selected' : '' ?>><?= e($st) ?></option><?php endforeach; ?></select></div>
            <div class="form-field"><label for="passing_year">Passing Year</label><input id="passing_year" name="passing_year" type="number" min="1990" max="<?= e(date('Y')) ?>" value="<?= e($core['passing_year']) ?>"></div>
            <div class="form-field"><label for="percentage">Percentage / CGPA</label><input id="percentage" name="percentage" type="text" value="<?= e($core['percentage']) ?>" placeholder="e.g. 82.5%"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">15</span> Graduation / Entrance Exam (Optional)</h3>
          <div class="form-grid">
            <div class="form-field"><label for="ug_degree">Prior Degree (for PG)</label><input id="ug_degree" name="ug_degree" type="text" value="<?= e((string) ($details['ug_degree'] ?? '')) ?>" placeholder="e.g. BCA / B.Sc"></div>
            <div class="form-field"><label for="ug_university">University</label><input id="ug_university" name="ug_university" type="text" value="<?= e((string) ($details['ug_university'] ?? '')) ?>"></div>
            <div class="form-field"><label for="entrance_exam">Entrance Exam</label><input id="entrance_exam" name="entrance_exam" type="text" value="<?= e((string) ($details['entrance_exam'] ?? '')) ?>" placeholder="e.g. JECA / CET"></div>
            <div class="form-field"><label for="entrance_score">Rank / Score</label><input id="entrance_score" name="entrance_score" type="text" value="<?= e((string) ($details['entrance_score'] ?? '')) ?>"></div>
          </div>
        </div>
      </div>
    </section>

    <!-- DIVISION D: CAMPUS SERVICES & DOCUMENTS (SECTIONS 16–20) -->
    <section class="division-card" id="division-d">
      <div class="division-head">
        <h2 class="division-head-title">Division D &mdash; Campus Services &amp; Document Checklist</h2>
        <span class="division-head-badge">Sections 16 &ndash; 20</span>
      </div>
      <div class="division-body">
        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">16</span> Academic &amp; Government ID Reference</h3>
          <div class="form-grid">
            <div class="form-field"><label for="abc_id">ABC / APAAR ID (Optional)</label><input id="abc_id" name="abc_id" type="text" value="<?= e((string) ($details['abc_id'] ?? '')) ?>" placeholder="12-digit Academic Bank ID"></div>
            <div class="form-field"><label for="govt_id_type">Govt ID Type</label><select id="govt_id_type" name="govt_id_type"><?php foreach (['Aadhaar', 'Voter ID', 'Passport', 'Driving License'] as $idt): ?><option value="<?= e($idt) ?>"<?= ($details['govt_id_type'] ?? 'Aadhaar') === $idt ? ' selected' : '' ?>><?= e($idt) ?></option><?php endforeach; ?></select></div>
            <div class="form-field"><label for="govt_id_last4">Last 4 Digits Only</label><input id="govt_id_last4" name="govt_id_last4" type="text" maxlength="4" value="<?= e((string) ($details['govt_id_last4'] ?? '')) ?>" placeholder="e.g. 4821"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">17</span> Hostel &amp; Accommodation</h3>
          <div class="form-grid">
            <div class="form-field"><label for="hostel_required">Need College Hostel?</label><select id="hostel_required" name="hostel_required"><option value="No"<?= ($details['hostel_required'] ?? 'No') === 'No' ? ' selected' : '' ?>>No, Day Scholar</option><option value="Yes"<?= ($details['hostel_required'] ?? 'No') === 'Yes' ? ' selected' : '' ?>>Yes, Hostel Seat (+&#8377;<?= e(number_format((int) ($fee['hostel_amt'] ?? 500))) ?> deposit)</option></select></div>
            <div class="form-field"><label for="hostel_type">Room Preference</label><select id="hostel_type" name="hostel_type"><?php foreach (['Shared', 'Double', 'Single'] as $ht): ?><option value="<?= e($ht) ?>"<?= ($details['hostel_type'] ?? 'Shared') === $ht ? ' selected' : '' ?>><?= e($ht) ?></option><?php endforeach; ?></select></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">18</span> College Transport / Bus Service</h3>
          <div class="form-grid">
            <div class="form-field"><label for="transport_required">Need College Bus Pass?</label><select id="transport_required" name="transport_required"><option value="No"<?= ($details['transport_required'] ?? 'No') === 'No' ? ' selected' : '' ?>>No, Own Commute</option><option value="Yes"<?= ($details['transport_required'] ?? 'No') === 'Yes' ? ' selected' : '' ?>>Yes, Bus Pass (+&#8377;<?= e(number_format((int) ($fee['transport_amt'] ?? 300))) ?>)</option></select></div>
            <div class="form-field"><label for="boarding_stop">Preferred Boarding Stop</label><input id="boarding_stop" name="boarding_stop" type="text" value="<?= e((string) ($details['boarding_stop'] ?? '')) ?>" placeholder="e.g. Raniganj Bus Stand"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">19</span> Library, Lab &amp; Health Notes</h3>
          <div class="check-grid" style="margin-bottom:10px;">
            <label class="check-card"><input type="checkbox" name="library_access" value="1"<?= ($details['library_access'] ?? 'Yes') === 'Yes' ? ' checked' : '' ?>><span>Activate Digital Library Card</span></label>
            <label class="check-card"><input type="checkbox" name="lab_access" value="1"<?= ($details['lab_access'] ?? 'Yes') === 'Yes' ? ' checked' : '' ?>><span>Request Computer Lab Access</span></label>
          </div>
          <div class="form-field"><label for="medical_notes">Medical Conditions / Allergies (Optional)</label><input id="medical_notes" name="medical_notes" type="text" value="<?= e((string) ($details['medical_notes'] ?? '')) ?>" placeholder="Leave blank if none"></div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">20</span> Profile Photo &amp; Document Uploads</h3>
          <p style="margin:0 0 12px;font-size:0.82rem;color:#64748b;">
            Upload your <strong>Profile Photograph</strong> (JPG/PNG/WEBP, max 2 MB — saved permanently to <em>My Profile</em>) and supporting documents (PDF/JPG/PNG/WEBP, max 5 MB).
          </p>
          <div class="upload-grid">
            <?php foreach (RIIT_DOC_FIELDS as $fKey => $spec):
              $uploaded = $documents[$fKey] ?? null;
              $hasFile = is_array($uploaded) && !empty($uploaded['path']);
              $acceptAttr = $spec['photo'] ? '.jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp' : '.pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp';
              $hintText = $spec['photo'] ? 'JPG/PNG/WEBP • Max 2 MB' : 'PDF/JPG/PNG/WEBP • Max 5 MB';
            ?>
              <div class="upload-card<?= $hasFile ? ' has-file' : '' ?>">
                <div class="upload-card-head">
                  <span class="upload-card-title"><?= e($spec['label']) ?></span>
                  <span class="badge <?= $hasFile ? 'badge-green' : 'badge-slate' ?>"><?= $hasFile ? 'Uploaded ✓' : 'Optional' ?></span>
                </div>
                <?php if ($hasFile): ?>
                  <div class="upload-preview-row">
                    <?php if (str_starts_with((string) ($uploaded['mime'] ?? ''), 'image/')): ?>
                      <img src="view_upload.php?type=doc&amp;field=<?= e($fKey) ?>&amp;v=<?= e((string) strtotime((string) ($uploaded['uploaded_at'] ?? 'now'))) ?>" alt="<?= e($spec['label']) ?>" class="upload-thumb">
                    <?php endif; ?>
                    <div style="min-width:0;flex:1;">
                      <div style="font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= e((string) ($uploaded['name'] ?? $fKey)) ?></div>
                      <div style="font-size:0.72rem;color:#64748b;"><?= e(riit_format_bytes((int) ($uploaded['size'] ?? 0))) ?> &bull; <a href="view_upload.php?type=doc&amp;field=<?= e($fKey) ?>" target="_blank" style="color:#093e8e;font-weight:600;text-decoration:none;">View File</a></div>
                    </div>
                  </div>
                <?php endif; ?>
                <input type="file" id="<?= e($fKey) ?>" name="<?= e($fKey) ?>" accept="<?= e($acceptAttr) ?>">
                <div style="font-size:0.71rem;color:#64748b;"><?= e($hintText) ?></div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </section>

    <!-- DIVISION E: FEE BREAKDOWN, SCHOLARSHIP & DECLARATION (SECTIONS 21–24) -->
    <section class="division-card" id="division-e">
      <div class="division-head">
        <h2 class="division-head-title">Division E &mdash; Fee Breakdown, Scholarship &amp; Declaration</h2>
        <span class="division-head-badge">Sections 21 &ndash; 24</span>
      </div>
      <div class="division-body">
        <div class="reg-subsection">
          <h3 class="reg-sub-title" style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
            <span><span class="sec-num">21</span> Itemized Registration &amp; Semester Fee Summary</span>
            <?php if (($fee['source'] ?? '') === 'admin_structure'): ?>
              <span class="badge badge-green">Admin Fee Structure &bull; <?= e(($fee['course_code'] ?: 'Course') . ' Sem ' . (string) $fee['semester']) ?></span>
            <?php endif; ?>
          </h3>
          <div class="fee-box">
            <?php foreach ($fee['items'] as $item): ?>
              <div class="fee-row"><span><?= e($item['label']) ?></span><strong>&#8377;<?= e(number_format((int) $item['amount'])) ?>.00</strong></div>
            <?php endforeach; ?>
            <div class="fee-row fee-total"><span>Total Payable Amount</span><span>&#8377;<?= e(number_format($fee['total_inr'])) ?>.00</span></div>
          </div>
          <label class="check-card" style="margin-top:10px;">
            <input type="checkbox" name="fee_acknowledged" value="1"<?= ($details['fee_acknowledged'] ?? 'No') === 'Yes' ? ' checked' : '' ?>>
            <span>I acknowledge the registration fee breakdown above. (Totals recalculate automatically if Course/Hostel/Transport changes.)</span>
          </label>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">22</span> Scholarship / Fee Concession Request</h3>
          <div class="form-grid">
            <div class="form-field"><label for="scholarship_apply">Applying for Scholarship?</label><select id="scholarship_apply" name="scholarship_apply"><option value="No"<?= ($details['scholarship_apply'] ?? 'No') === 'No' ? ' selected' : '' ?>>No</option><option value="Yes"<?= ($details['scholarship_apply'] ?? 'No') === 'Yes' ? ' selected' : '' ?>>Yes</option></select></div>
            <div class="form-field"><label for="scholarship_type">Scheme Name</label><input id="scholarship_type" name="scholarship_type" type="text" value="<?= e((string) ($details['scholarship_type'] ?? '')) ?>" placeholder="e.g. Swami Vivekananda / Merit"></div>
            <div class="form-field full"><label for="scholarship_note">Remarks / Ref No.</label><input id="scholarship_note" name="scholarship_note" type="text" value="<?= e((string) ($details['scholarship_note'] ?? '')) ?>"></div>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">23</span> Student Declaration &amp; Consent</h3>
          <div class="check-grid" style="grid-template-columns:1fr;">
            <label class="check-card"><input type="checkbox" name="consent_student" value="1"<?= ($details['consent_student'] ?? 'No') === 'Yes' ? ' checked' : '' ?>><span>I declare that all personal, guardian, and academic details entered above are true and accurate.</span></label>
            <label class="check-card"><input type="checkbox" name="consent_rules" value="1"<?= ($details['consent_rules'] ?? 'No') === 'Yes' ? ' checked' : '' ?>><span>I agree to abide by the academic policies and code of conduct of <?= e(RIIT_FULL_NAME) ?>.</span></label>
          </div>
        </div>

        <div class="reg-subsection">
          <h3 class="reg-sub-title"><span class="sec-num">24</span> Save Draft or Proceed to Razorpay Payment</h3>
          <div class="actions-row" style="justify-content:flex-end;">
            <button type="submit" name="action" value="save_all" class="btn btn-secondary">Save Form Draft</button>
            <button type="submit" name="action" value="create_order" class="btn btn-primary">Save Form &amp; Generate Razorpay Order &rarr;</button>
          </div>
        </div>
      </div>
    </section>
  </form>

  <!-- DIVISION F / SECTION 25: RAZORPAY PAYMENT GATEWAY -->
  <section class="division-card" id="payment-section">
    <div class="division-head">
      <h2 class="division-head-title">Division F &mdash; Online Fee Payment (Razorpay)</h2>
      <span class="division-head-badge">Section 25 &bull; Permanent Reg. No Issued on Payment</span>
    </div>
    <div class="division-body" style="padding-bottom:20px;">
      <div class="rzp-pay-card">
        <div class="rzp-badge">Razorpay Secure Gateway &bull; <?= riit_razorpay_is_test_mode() ? 'TEST MODE (.env)' : 'LIVE MODE (.env)' ?></div>
        <div class="rzp-amount">&#8377;<?= e(number_format($fee['total_inr'])) ?>.00</div>
        <p style="margin:0 0 18px;font-size:0.86rem;color:#64748b;">
          Upon verified payment, your <strong>Permanent Registration Number</strong> (<code>RIIT/REG/<?= e(date('Y')) ?>/XXXXX</code>) is issued automatically.
        </p>

        <?php if (!$rzpConfigured): ?>
          <div class="flash flash-error" style="text-align:left;">
            Razorpay keys are missing in <code>.env</code>. Please add <code>RAZORPAY_KEY_ID</code> and <code>RAZORPAY_KEY_SECRET</code>.
          </div>
        <?php elseif ($activeOrderId === '' || (int) ($existing['fee_amount'] ?? 0) !== $fee['total_inr']): ?>
          <p style="font-size:0.86rem;color:#475569;margin:0;">
            Click <strong>"Save Form &amp; Generate Razorpay Order"</strong> in Section 24 above to launch secure checkout.
          </p>
        <?php else: ?>
          <div style="font-size:0.8rem;color:#475569;margin-bottom:14px;">Active Order ID: <code><?= e($activeOrderId) ?></code></div>
          <button type="button" id="rzpPayBtn" class="btn-rzp">Pay &#8377;<?= e(number_format($fee['total_inr'])) ?> Now with Razorpay</button>

          <form id="rzpVerifyForm" method="post" action="razorpay_verify.php" style="display:none;">
            <?= riit_csrf_field() ?>
            <input type="hidden" name="razorpay_order_id" id="rzpOrderId">
            <input type="hidden" name="razorpay_payment_id" id="rzpPaymentId">
            <input type="hidden" name="razorpay_signature" id="rzpSignature">
          </form>

          <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
          <script>
          (function () {
            var btn = document.getElementById('rzpPayBtn');
            if (!btn || typeof Razorpay === 'undefined') return;
            var options = {
              key: <?= json_encode($rzpKeyId) ?>,
              amount: <?= json_encode($fee['total_paise']) ?>,
              currency: 'INR',
              name: <?= json_encode(RIIT_SHORT_NAME . ' CMS') ?>,
              description: <?= json_encode('Permanent Registration Fee — ' . $core['roll_no']) ?>,
              image: <?= json_encode(RIIT_LOGO_PATH) ?>,
              order_id: <?= json_encode($activeOrderId) ?>,
              prefill: {
                name: <?= json_encode($core['full_name']) ?>,
                email: <?= json_encode($core['email']) ?>,
                contact: <?= json_encode($core['phone']) ?>
              },
              theme: { color: '#0c52b3' },
              handler: function (response) {
                document.getElementById('rzpOrderId').value = response.razorpay_order_id;
                document.getElementById('rzpPaymentId').value = response.razorpay_payment_id;
                document.getElementById('rzpSignature').value = response.razorpay_signature;
                document.getElementById('rzpVerifyForm').submit();
              }
            };
            var rzp = new Razorpay(options);
            btn.addEventListener('click', function () { rzp.open(); });
          })();
          </script>
        <?php endif; ?>
      </div>
    </div>
  </section>
<?php endif; ?>
<?php
riit_render_footer();
