<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_staff();
$pdo = riit_db();
$canManageCourses = riit_is_admin($user) || riit_is_principal($user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManageCourses) {
        riit_flash('error', 'Access restricted: only Admin or Principal can add, edit, or delete courses.');
        riit_redirect('courses.php');
    }
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('courses.php');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
        $name = trim((string) ($_POST['name'] ?? ''));
        $department = trim((string) ($_POST['department'] ?? ''));
        $duration = max(1, min(6, (int) ($_POST['duration_years'] ?? 3)));
        $semesters = max(1, min(12, (int) ($_POST['total_semesters'] ?? 6)));
        $intake = max(10, min(500, (int) ($_POST['intake_capacity'] ?? 60)));

        if ($code === '' || $name === '' || $department === '') {
            riit_flash('error', 'Course Code, Name, and Department are required.');
            riit_redirect($id > 0 ? 'courses.php?edit=' . $id : 'courses.php');
        }

        try {
            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE courses SET code = ?, name = ?, department = ?, duration_years = ?, total_semesters = ?, intake_capacity = ? WHERE id = ?'
                );
                $stmt->execute([$code, $name, $department, $duration, $semesters, $intake, $id]);
                riit_flash('success', 'Course updated successfully.');
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO courses (code, name, department, duration_years, total_semesters, intake_capacity) VALUES (?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$code, $name, $department, $duration, $semesters, $intake]);
                riit_flash('success', 'New course added successfully.');
            }
        } catch (PDOException $ex) {
            if (str_contains($ex->getMessage(), 'UNIQUE')) {
                riit_flash('error', 'Course code already exists.');
            } else {
                riit_flash('error', 'Could not save course.');
            }
        }
        riit_redirect('courses.php');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare('DELETE FROM courses WHERE id = ?');
            $stmt->execute([$id]);
            riit_flash('success', 'Course deleted.');
        }
        riit_redirect('courses.php');
    }
}

$editing = null;
$editId = (int) ($_GET['edit'] ?? 0);
if ($canManageCourses && $editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM courses WHERE id = ?');
    $stmt->execute([$editId]);
    $editing = $stmt->fetch() ?: null;
}

$courses = $pdo->query(
    'SELECT c.*, COUNT(s.id) AS student_count
     FROM courses c
     LEFT JOIN students s ON s.course_id = c.id
     GROUP BY c.id
     ORDER BY c.code ASC'
)->fetchAll();

riit_render_header('Courses & Programs', 'courses', $user, $canManageCourses ? 'Manage RIIT academic programs and seat capacity' : 'View RIIT academic programs and seat capacity (read-only for faculty)');
?>
<?php if ($canManageCourses): ?>
<section class="card">
  <div class="card-head">
    <h2 class="card-title"><?= $editing ? 'Edit Course' : 'Add Academic Program' ?></h2>
    <?php if ($editing): ?>
      <a href="courses.php" class="btn btn-secondary btn-sm">Cancel Edit</a>
    <?php endif; ?>
  </div>
  <form method="post" action="courses.php">
    <?= riit_csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= e((string) ($editing['id'] ?? 0)) ?>">

    <div class="form-grid">
      <div class="form-field">
        <label for="code">Course Code *</label>
        <input id="code" name="code" type="text" required value="<?= e($editing['code'] ?? '') ?>" placeholder="e.g. BCA">
      </div>
      <div class="form-field">
        <label for="name">Program Name *</label>
        <input id="name" name="name" type="text" required value="<?= e($editing['name'] ?? '') ?>" placeholder="Full program title">
      </div>
      <div class="form-field">
        <label for="department">Department *</label>
        <input id="department" name="department" type="text" required value="<?= e($editing['department'] ?? '') ?>" placeholder="e.g. Computer Applications">
      </div>
      <div class="form-field">
        <label for="duration_years">Duration (Years)</label>
        <input id="duration_years" name="duration_years" type="number" min="1" max="6" value="<?= e((string) ($editing['duration_years'] ?? 3)) ?>">
      </div>
      <div class="form-field">
        <label for="total_semesters">Total Semesters</label>
        <input id="total_semesters" name="total_semesters" type="number" min="1" max="12" value="<?= e((string) ($editing['total_semesters'] ?? 6)) ?>">
      </div>
      <div class="form-field">
        <label for="intake_capacity">Intake Capacity</label>
        <input id="intake_capacity" name="intake_capacity" type="number" min="10" max="500" value="<?= e((string) ($editing['intake_capacity'] ?? 60)) ?>">
      </div>
    </div>

    <div class="actions-row" style="margin-top:16px;">
      <button type="submit" class="btn btn-primary"><?= $editing ? 'Update Course' : '+ Add Course' ?></button>
    </div>
  </form>
</section>
<?php endif; ?>

<section class="card">
  <div class="card-head">
    <h2 class="card-title">All Programs (<?= e((string) count($courses)) ?>)</h2>
    <?php if (!$canManageCourses): ?>
      <span class="badge badge-slate">Read-Only View</span>
    <?php endif; ?>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Code</th>
          <th>Program Name</th>
          <th>Department</th>
          <th>Duration</th>
          <th>Enrolled / Intake</th>
          <?php if ($canManageCourses): ?>
            <th>Actions</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($courses)): ?>
          <tr><td colspan="<?= $canManageCourses ? '6' : '5' ?>" class="empty-state">No courses configured yet.</td></tr>
        <?php else: ?>
          <?php foreach ($courses as $c): ?>
            <tr>
              <td><span class="badge badge-blue"><?= e($c['code']) ?></span></td>
              <td><strong><?= e($c['name']) ?></strong></td>
              <td><?= e($c['department']) ?></td>
              <td><?= e((string) $c['duration_years']) ?> yrs (<?= e((string) $c['total_semesters']) ?> sem)</td>
              <td><?= e((string) $c['student_count']) ?> / <?= e((string) $c['intake_capacity']) ?></td>
              <?php if ($canManageCourses): ?>
              <td>
                <div class="actions-row">
                  <a href="courses.php?edit=<?= e((string) $c['id']) ?>" class="btn btn-secondary btn-sm">Edit</a>
                  <form method="post" action="courses.php" style="margin:0;">
                    <?= riit_csrf_field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= e((string) $c['id']) ?>">
                    <button type="submit" class="btn btn-danger" onclick="return confirm('Delete this course? Enrolled students will be unassigned.');">Delete</button>
                  </form>
                </div>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php
riit_render_footer();
