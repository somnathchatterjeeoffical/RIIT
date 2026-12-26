<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/uploads.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$pdo = riit_db();

if (riit_is_guardian($user)) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        riit_flash('error', 'Access restricted: guardians have read-only access to their ward\'s profile.');
        riit_redirect('students.php');
    }
    $ward = riit_guardian_ward($pdo, $user);
    riit_render_header('Ward Profile', 'students', $user, 'Read-only profile of your linked student');
    ?>
    <section class="card">
      <div class="card-head">
        <h2 class="card-title">Ward Student Profile</h2>
        <?php if ($ward !== null): ?>
          <span class="badge <?= $ward['status'] === 'Active' ? 'badge-green' : 'badge-amber' ?>"><?= e($ward['status']) ?></span>
        <?php endif; ?>
      </div>
      <?php if ($ward === null): ?>
        <p class="empty-state">No student record is linked to your guardian account.</p>
      <?php else: ?>
        <div class="profile-hero">
          <div class="profile-photo-frame">
            <?php if (!empty($ward['profile_photo'])): ?>
              <img src="view_upload.php?type=student_photo&amp;sid=<?= e((string) $ward['id']) ?>" alt="Ward photo">
            <?php else: ?>
              <?= e(strtoupper(substr((string) $ward['full_name'], 0, 1))) ?>
            <?php endif; ?>
          </div>
          <div>
            <div style="font-size:1.25rem;font-weight:700;color:#0f172a;"><?= e($ward['full_name']) ?></div>
            <div style="font-size:0.86rem;color:#475569;"><?= e($ward['roll_no']) ?> &bull; <?= e($ward['course_code'] ?? 'N/A') ?> &bull; Semester <?= e((string) $ward['semester']) ?></div>
          </div>
        </div>
        <div class="table-wrap">
          <table>
            <tbody>
              <tr><th style="width:28%;">Roll Number</th><td><strong><?= e($ward['roll_no']) ?></strong></td></tr>
              <tr><th>Full Name</th><td><?= e($ward['full_name']) ?></td></tr>
              <tr><th>Email</th><td><?= e($ward['email']) ?></td></tr>
              <tr><th>Phone</th><td><?= e($ward['phone'] !== '' ? $ward['phone'] : 'Not provided') ?></td></tr>
              <tr><th>Course</th><td><?= e(($ward['course_code'] ?? '') . ' — ' . ($ward['course_name'] ?? 'N/A')) ?></td></tr>
              <tr><th>Department</th><td><?= e($ward['course_department'] ?? 'N/A') ?></td></tr>
              <tr><th>Admission Date</th><td><?= e(date('d M Y', strtotime((string) $ward['admission_date']))) ?></td></tr>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
    <?php
    riit_render_footer();
    exit;
}

// Strict student isolation: logged-in students can ONLY view their own profile & update their own photo
if (riit_is_student($user)) {
    $student = riit_student_record($pdo, $user);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'upload_photo' && $student !== null && riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
            $oldPhoto = (string) ($student['profile_photo'] ?? '');
            $res = riit_handle_upload($_FILES['profile_photo'] ?? [], 'profile_photo', $oldPhoto);
            if (!empty($res['ok'])) {
                $pdo->prepare('UPDATE students SET profile_photo = ? WHERE id = ?')
                    ->execute([$res['meta']['path'], (int) $student['id']]);

                // Also sync into student_registrations documents_json if a row exists
                $regRow = $pdo->prepare('SELECT id, documents_json FROM student_registrations WHERE user_id = ? LIMIT 1');
                $regRow->execute([(int) $user['id']]);
                $rr = $regRow->fetch();
                if ($rr) {
                    $docs = json_decode((string) ($rr['documents_json'] ?? '{}'), true);
                    if (!is_array($docs)) {
                        $docs = [];
                    }
                    $docs['profile_photo'] = $res['meta'];
                    $pdo->prepare('UPDATE student_registrations SET documents_json = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([json_encode($docs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (int) $rr['id']]);
                }

                riit_flash('success', 'Your profile photo has been saved permanently.');
            } else {
                riit_flash('error', (string) ($res['error'] ?: 'Please choose a JPG, PNG, or WEBP image.'));
            }
        } else {
            riit_flash('error', 'Access restricted: students can only update their own profile photo.');
        }
        riit_redirect('students.php');
    }

    $regInfoStmt = $pdo->prepare('SELECT permanent_reg_no, reg_status FROM student_registrations WHERE user_id = ? LIMIT 1');
    $regInfoStmt->execute([(int) $user['id']]);
    $regInfo = $regInfoStmt->fetch() ?: null;

    $photoUrl = ($student && !empty($student['profile_photo']))
        ? 'view_upload.php?type=student_photo&sid=' . (int) $student['id'] . '&v=' . time()
        : null;
    $initials = strtoupper(substr((string) ($student['full_name'] ?? $user['full_name'] ?? 'S'), 0, 1));

    riit_render_header('My Profile', 'students', $user, 'Your personal student record at ' . RIIT_SHORT_NAME);
    ?>
    <section class="card">
      <div class="card-head">
        <h2 class="card-title">Student Profile</h2>
        <?php if ($student !== null): ?>
          <?php $cls = $student['status'] === 'Active' ? 'badge-green' : ($student['status'] === 'Graduated' ? 'badge-slate' : 'badge-amber'); ?>
          <span class="badge <?= e($cls) ?>"><?= e($student['status']) ?></span>
        <?php endif; ?>
      </div>

      <?php if ($student === null): ?>
        <p class="empty-state">No student profile is linked to your account yet. Please contact the RIIT administration office.</p>
      <?php else: ?>
        <div class="profile-hero">
          <div class="profile-photo-frame">
            <?php if ($photoUrl !== null): ?>
              <img src="<?= e($photoUrl) ?>" alt="Student Profile Photo">
            <?php else: ?>
              <?= e($initials) ?>
            <?php endif; ?>
          </div>
          <div style="flex:1;min-width:220px;">
            <div style="font-size:1.28rem;font-weight:700;color:#091c38;"><?= e($student['full_name']) ?></div>
            <div style="font-size:0.86rem;color:#475569;margin-top:2px;">
              <strong><?= e($student['roll_no']) ?></strong> &bull; <?= e($student['course_code'] ?? 'Unassigned') ?> &bull; Semester <?= e((string) $student['semester']) ?>
            </div>
            <?php if ($regInfo && !empty($regInfo['permanent_reg_no'])): ?>
              <div style="margin-top:6px;"><span class="badge badge-green">Perm. Reg. No: <?= e($regInfo['permanent_reg_no']) ?></span></div>
            <?php endif; ?>
            <form method="post" action="students.php" enctype="multipart/form-data" class="actions-row" style="margin-top:12px;">
              <?= riit_csrf_field() ?>
              <input type="hidden" name="action" value="upload_photo">
              <input type="file" name="profile_photo" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required style="font-size:0.8rem;max-width:220px;">
              <button type="submit" class="btn btn-primary btn-sm"><?= $photoUrl ? 'Update Photo' : 'Upload Photo' ?></button>
            </form>
          </div>
        </div>

        <div class="table-wrap">
          <table>
            <tbody>
              <tr><th style="width:28%;">Roll Number / User ID</th><td><strong><?= e($student['roll_no']) ?></strong></td></tr>
              <?php if ($regInfo && !empty($regInfo['permanent_reg_no'])): ?>
                <tr><th>Permanent Registration No</th><td><code style="font-weight:700;color:#0f766e;"><?= e($regInfo['permanent_reg_no']) ?></code></td></tr>
              <?php endif; ?>
              <tr><th>Full Name</th><td><?= e($student['full_name']) ?></td></tr>
              <tr><th>Email Address</th><td><?= e($student['email']) ?></td></tr>
              <tr><th>Phone Number</th><td><?= e($student['phone'] !== '' ? $student['phone'] : 'Not provided') ?></td></tr>
              <tr><th>Course / Program</th><td><span class="badge badge-blue"><?= e($student['course_code'] ?? 'Unassigned') ?></span> <?= e($student['course_name'] ?? '') ?></td></tr>
              <tr><th>Department</th><td><?= e($student['course_department'] ?? 'N/A') ?></td></tr>
              <tr><th>Current Semester</th><td>Semester <?= e((string) $student['semester']) ?></td></tr>
              <tr><th>Admission Date</th><td><?= e(date('d M Y', strtotime((string) $student['admission_date']))) ?></td></tr>
            </tbody>
          </table>
        </div>
        <div class="actions-row" style="margin-top:16px;">
          <a href="student_registration.php" class="btn btn-primary btn-sm">Registration &amp; Documents</a>
          <a href="attendance.php" class="btn btn-secondary btn-sm">View My Attendance</a>
          <a href="dashboard.php" class="btn btn-secondary btn-sm">Back to My Dashboard</a>
        </div>
      <?php endif; ?>
    </section>
    <?php
    riit_render_footer();
    exit;
}

$canManageStudents = riit_is_admin($user) || riit_is_principal($user);
$courses = $pdo->query('SELECT id, code, name FROM courses ORDER BY code ASC')->fetchAll();

// Handle POST actions (Admin / Principal only — Teachers have read-only directory access)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManageStudents) {
        riit_flash('error', 'Access restricted: only Admin or Principal can approve, reject, edit, or delete student records.');
        riit_redirect('students.php');
    }
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('students.php');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $rollNo = trim((string) ($_POST['roll_no'] ?? ''));
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $courseId = (int) ($_POST['course_id'] ?? 0) ?: null;
        $semester = max(1, min(8, (int) ($_POST['semester'] ?? 1)));
        $status = (string) ($_POST['status'] ?? 'Active');
        if (!in_array($status, ['Active', 'Inactive', 'Graduated'], true)) {
            $status = 'Active';
        }
        $admissionDate = trim((string) ($_POST['admission_date'] ?? date('Y-m-d')));

        if ($id <= 0) {
            riit_flash('error', 'New student registration is handled via the Student Sign Up portal.');
            riit_redirect('students.php');
        }

        if ($rollNo === '' || $fullName === '' || $email === '') {
            riit_flash('error', 'Roll Number, Full Name, and Email are required.');
            riit_redirect('students.php?edit=' . $id);
        }

        try {
            $stmt = $pdo->prepare(
                'UPDATE students
                 SET roll_no = ?, full_name = ?, email = ?, phone = ?, course_id = ?, semester = ?, status = ?, admission_date = ?
                 WHERE id = ?'
            );
            $stmt->execute([$rollNo, $fullName, $email, $phone, $courseId, $semester, $status, $admissionDate, $id]);
            riit_flash('success', 'Student record updated successfully.');
        } catch (PDOException $ex) {
            if (str_contains($ex->getMessage(), 'UNIQUE')) {
                riit_flash('error', 'A student with this Roll Number already exists.');
            } else {
                riit_flash('error', 'Could not save student record.');
            }
        }
        riit_redirect('students.php');
    }

    if ($action === 'approve' || $action === 'reject') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $stStmt = $pdo->prepare('SELECT id, roll_no, full_name FROM students WHERE id = ? LIMIT 1');
            $stStmt->execute([$id]);
            $stRow = $stStmt->fetch();
            if ($stRow) {
                $regStmt = $pdo->prepare('SELECT id FROM student_registrations WHERE LOWER(roll_no) = LOWER(?) LIMIT 1');
                $regStmt->execute([(string) $stRow['roll_no']]);
                $regId = (int) ($regStmt->fetchColumn() ?: 0);

                if ($action === 'approve') {
                    $pdo->prepare("UPDATE students SET status = 'Active' WHERE id = ?")->execute([$id]);
                    if ($regId > 0) {
                        $pdo->prepare("UPDATE student_registrations SET reg_status = 'Approved', updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$regId]);
                        $permNo = riit_generate_permanent_reg_no($pdo, $regId);
                        riit_flash('success', $stRow['full_name'] . ' approved! Permanent Reg. No: ' . $permNo);
                    } else {
                        riit_flash('success', $stRow['full_name'] . ' approved and marked Active.');
                    }
                } else {
                    $pdo->prepare("UPDATE students SET status = 'Inactive' WHERE id = ?")->execute([$id]);
                    if ($regId > 0) {
                        $pdo->prepare("UPDATE student_registrations SET reg_status = 'Needs Update', updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$regId]);
                    }
                    riit_flash('success', $stRow['full_name'] . ' rejected and set to Inactive.');
                }
            }
        }
        riit_redirect('students.php');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare('DELETE FROM students WHERE id = ?');
            $stmt->execute([$id]);
            riit_flash('success', 'Student record removed.');
        }
        riit_redirect('students.php');
    }
}

$editing = null;
$editId = (int) ($_GET['edit'] ?? 0);
if ($canManageStudents && $editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM students WHERE id = ?');
    $stmt->execute([$editId]);
    $editing = $stmt->fetch() ?: null;
}

$search = trim((string) ($_GET['q'] ?? ''));
$filterCourse = (int) ($_GET['course_id'] ?? 0);
$filterStatus = trim((string) ($_GET['status'] ?? ''));

$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(s.roll_no LIKE :q OR s.full_name LIKE :q OR s.email LIKE :q)';
    $params[':q'] = '%' . $search . '%';
}
if ($filterCourse > 0) {
    $where[] = 's.course_id = :cid';
    $params[':cid'] = $filterCourse;
}
if (in_array($filterStatus, ['Active', 'Inactive', 'Graduated'], true)) {
    $where[] = 's.status = :st';
    $params[':st'] = $filterStatus;
}

$sql = 'SELECT s.*, c.code AS course_code,
               r.id AS reg_id, r.permanent_reg_no, r.payment_status, r.reg_status
        FROM students s
        LEFT JOIN courses c ON c.id = s.course_id
        LEFT JOIN student_registrations r ON LOWER(r.roll_no) = LOWER(s.roll_no)';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY s.id DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

riit_render_header('Student Directory', 'students', $user, $canManageStudents ? 'Search, filter, approve, and manage registered students' : 'Search and view registered students (read-only for faculty)');
?>
<?php if ($editing): ?>
<section class="card">
  <div class="card-head">
    <h2 class="card-title">Edit Student Record</h2>
    <a href="students.php" class="btn btn-secondary btn-sm">Cancel Edit</a>
  </div>
  <form method="post" action="students.php">
    <?= riit_csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= e((string) ($editing['id'] ?? 0)) ?>">

    <div class="form-grid">
      <div class="form-field">
        <label for="roll_no">Roll Number *</label>
        <input id="roll_no" name="roll_no" type="text" required value="<?= e($editing['roll_no'] ?? '') ?>" placeholder="e.g. RIIT-BCA-009">
      </div>
      <div class="form-field">
        <label for="full_name">Full Name *</label>
        <input id="full_name" name="full_name" type="text" required value="<?= e($editing['full_name'] ?? '') ?>" placeholder="Student full name">
      </div>
      <div class="form-field">
        <label for="email">Email Address *</label>
        <input id="email" name="email" type="email" required value="<?= e($editing['email'] ?? '') ?>" placeholder="student@riit.edu.in">
      </div>
      <div class="form-field">
        <label for="phone">Phone Number</label>
        <input id="phone" name="phone" type="text" value="<?= e($editing['phone'] ?? '') ?>" placeholder="10-digit mobile">
      </div>
      <div class="form-field">
        <label for="course_id">Course</label>
        <select id="course_id" name="course_id">
          <option value="">-- Select Course --</option>
          <?php foreach ($courses as $c): ?>
            <option value="<?= e((string) $c['id']) ?>"<?= (int) ($editing['course_id'] ?? 0) === (int) $c['id'] ? ' selected' : '' ?>>
              <?= e($c['code'] . ' — ' . $c['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="semester">Semester</label>
        <select id="semester" name="semester">
          <?php for ($sem = 1; $sem <= 8; $sem++): ?>
            <option value="<?= $sem ?>"<?= (int) ($editing['semester'] ?? 1) === $sem ? ' selected' : '' ?>>Semester <?= $sem ?></option>
          <?php endfor; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="status">Status</label>
        <select id="status" name="status">
          <?php foreach (['Active', 'Inactive', 'Graduated'] as $stOpt): ?>
            <option value="<?= e($stOpt) ?>"<?= ($editing['status'] ?? 'Active') === $stOpt ? ' selected' : '' ?>><?= e($stOpt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="admission_date">Admission Date</label>
        <input id="admission_date" name="admission_date" type="date" value="<?= e($editing['admission_date'] ?? date('Y-m-d')) ?>">
      </div>
    </div>

    <div class="actions-row" style="margin-top:16px;">
      <button type="submit" class="btn btn-primary">Update Student</button>
      <a href="students.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</section>
<?php endif; ?>

<section class="card">
  <div class="card-head">
    <h2 class="card-title">Student Directory (<?= e((string) count($students)) ?>)</h2>
    <?php if (!$canManageStudents): ?>
      <span class="badge badge-slate">Faculty Read-Only</span>
    <?php endif; ?>
  </div>

  <form method="get" action="students.php" class="filter-bar">
    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search roll no, name, or email..." style="min-width:220px;flex:1;">
    <select name="course_id">
      <option value="0">All Courses</option>
      <?php foreach ($courses as $c): ?>
        <option value="<?= e((string) $c['id']) ?>"<?= $filterCourse === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['code']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="status">
      <option value="">All Statuses</option>
      <?php foreach (['Active', 'Inactive', 'Graduated'] as $stOpt): ?>
        <option value="<?= e($stOpt) ?>"<?= $filterStatus === $stOpt ? ' selected' : '' ?>><?= e($stOpt) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
    <?php if ($search !== '' || $filterCourse > 0 || $filterStatus !== ''): ?>
      <a href="students.php" class="card-link">Clear</a>
    <?php endif; ?>
  </form>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Roll No</th>
          <th>Name</th>
          <th>Contact</th>
          <th>Course</th>
          <th>Registration</th>
          <th>Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($students)): ?>
          <tr><td colspan="7" class="empty-state">No student records match your filter.</td></tr>
        <?php else: ?>
          <?php foreach ($students as $st):
            $regStatus = (string) ($st['reg_status'] ?? '');
            $regBadge = match ($regStatus) {
                'Approved' => ['badge-green', 'Approved'],
                'Paid' => ['badge-blue', 'Paid'],
                'Pending' => ['badge-amber', 'Pending'],
                'Needs Update' => ['badge-red', 'Rejected'],
                'Draft' => ['badge-slate', 'Draft'],
                default => ['badge-slate', 'Not Reg.'],
            };
          ?>
            <tr>
              <td><strong><?= e($st['roll_no']) ?></strong></td>
              <td>
                <?php if (!empty($st['profile_photo'])): ?>
                  <img src="view_upload.php?type=student_photo&amp;sid=<?= e((string) $st['id']) ?>" alt="" class="mini-avatar">
                <?php endif; ?>
                <div><?= e($st['full_name']) ?></div>
                <div style="font-size:0.74rem;color:#64748b;">Sem <?= e((string) $st['semester']) ?></div>
              </td>
              <td>
                <div><?= e($st['email']) ?></div>
                <?php if ($st['phone'] !== ''): ?>
                  <div style="font-size:0.78rem;color:#64748b;"><?= e($st['phone']) ?></div>
                <?php endif; ?>
              </td>
              <td><span class="badge badge-blue"><?= e($st['course_code'] ?? 'N/A') ?></span></td>
              <td>
                <span class="badge <?= e($regBadge[0]) ?>"><?= e($regBadge[1]) ?></span>
                <?php if (!empty($st['permanent_reg_no'])): ?>
                  <div style="font-size:0.72rem;color:#0f766e;font-family:monospace;margin-top:3px;"><?= e($st['permanent_reg_no']) ?></div>
                <?php endif; ?>
                <?php if (!empty($st['payment_status'])): ?>
                  <div style="font-size:0.72rem;color:#64748b;margin-top:2px;">Pay: <?= e($st['payment_status']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <?php $cls = $st['status'] === 'Active' ? 'badge-green' : ($st['status'] === 'Graduated' ? 'badge-slate' : 'badge-red'); ?>
                <span class="badge <?= e($cls) ?>"><?= e($st['status']) ?></span>
              </td>
              <td>
                <div class="actions-row" style="gap:6px;">
                  <?php if ($canManageStudents && ($st['status'] !== 'Active' || $regStatus !== 'Approved')): ?>
                    <form method="post" action="students.php" style="margin:0;">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="action" value="approve">
                      <input type="hidden" name="id" value="<?= e((string) $st['id']) ?>">
                      <button type="submit" class="btn btn-primary btn-sm" style="background:#0f766e;">Approve</button>
                    </form>
                  <?php endif; ?>
                  <?php if ($canManageStudents && ($st['status'] !== 'Inactive' || $regStatus !== 'Needs Update')): ?>
                    <form method="post" action="students.php" style="margin:0;">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="action" value="reject">
                      <input type="hidden" name="id" value="<?= e((string) $st['id']) ?>">
                      <button type="submit" class="btn btn-secondary btn-sm" style="color:#b91c1c;border-color:#fecaca;" onclick="return confirm('Reject this student and set status to Inactive?');">Reject</button>
                    </form>
                  <?php endif; ?>
                  <?php if (!empty($st['reg_id'])): ?>
                    <a href="confirmation_slip.php?reg_id=<?= e((string) $st['reg_id']) ?>" target="_blank" class="btn btn-secondary btn-sm">Slip</a>
                  <?php elseif (!$canManageStudents): ?>
                    <span style="font-size:0.75rem;color:#94a3b8;">View only</span>
                  <?php endif; ?>
                  <?php if ($canManageStudents): ?>
                    <a href="students.php?edit=<?= e((string) $st['id']) ?>" class="btn btn-secondary btn-sm">Edit</a>
                    <form method="post" action="students.php" style="margin:0;">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= e((string) $st['id']) ?>">
                      <button type="submit" class="btn btn-danger" onclick="return confirm('Delete this student record?');">Delete</button>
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
