<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_admin_or_principal();
$pdo = riit_db();

$departments = ['Computer Applications', 'Information Technology', 'Management Studies', 'Mathematics & Science', 'Administration'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('faculty.php');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $empId = trim((string) ($_POST['emp_id'] ?? ''));
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $department = trim((string) ($_POST['department'] ?? ''));
        $designation = trim((string) ($_POST['designation'] ?? 'Assistant Professor'));
        $status = (string) ($_POST['status'] ?? 'Active');
        if (!in_array($status, ['Active', 'On Leave'], true)) {
            $status = 'Active';
        }
        $joinedDate = trim((string) ($_POST['joined_date'] ?? date('Y-m-d')));

        if ($empId === '' || $fullName === '' || $email === '' || $department === '') {
            riit_flash('error', 'Employee ID, Full Name, Email, and Department are required.');
            riit_redirect($id > 0 ? 'faculty.php?edit=' . $id : 'faculty.php');
        }

        try {
            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE faculty
                     SET emp_id = ?, full_name = ?, email = ?, phone = ?, department = ?, designation = ?, status = ?, joined_date = ?
                     WHERE id = ?'
                );
                $stmt->execute([$empId, $fullName, $email, $phone, $department, $designation, $status, $joinedDate, $id]);
                riit_flash('success', 'Faculty record updated.');
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO faculty (emp_id, full_name, email, phone, department, designation, status, joined_date)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$empId, $fullName, $email, $phone, $department, $designation, $status, $joinedDate]);
                riit_flash('success', 'New faculty member added.');
            }
        } catch (PDOException $ex) {
            if (str_contains($ex->getMessage(), 'UNIQUE')) {
                riit_flash('error', 'A faculty member with this Employee ID already exists.');
            } else {
                riit_flash('error', 'Could not save faculty record.');
            }
        }
        riit_redirect('faculty.php');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare('DELETE FROM faculty WHERE id = ?');
            $stmt->execute([$id]);
            riit_flash('success', 'Faculty member removed.');
        }
        riit_redirect('faculty.php');
    }
}

$editing = null;
$editId = (int) ($_GET['edit'] ?? 0);
if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM faculty WHERE id = ?');
    $stmt->execute([$editId]);
    $editing = $stmt->fetch() ?: null;
}

$search = trim((string) ($_GET['q'] ?? ''));
$filterDept = trim((string) ($_GET['department'] ?? ''));

$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(emp_id LIKE :q OR full_name LIKE :q OR email LIKE :q OR designation LIKE :q)';
    $params[':q'] = '%' . $search . '%';
}
if ($filterDept !== '') {
    $where[] = 'department = :dept';
    $params[':dept'] = $filterDept;
}

$sql = 'SELECT * FROM faculty';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY emp_id ASC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$facultyList = $stmt->fetchAll();

riit_render_header('Faculty Directory', 'faculty', $user, 'Manage professors, HODs, and department staff');
?>
<section class="card">
  <div class="card-head">
    <h2 class="card-title"><?= $editing ? 'Edit Faculty Member' : 'Add Faculty Member' ?></h2>
    <?php if ($editing): ?>
      <a href="faculty.php" class="btn btn-secondary btn-sm">Cancel Edit</a>
    <?php endif; ?>
  </div>
  <form method="post" action="faculty.php">
    <?= riit_csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= e((string) ($editing['id'] ?? 0)) ?>">

    <div class="form-grid">
      <div class="form-field">
        <label for="emp_id">Employee ID *</label>
        <input id="emp_id" name="emp_id" type="text" required value="<?= e($editing['emp_id'] ?? '') ?>" placeholder="e.g. FAC-106">
      </div>
      <div class="form-field">
        <label for="full_name">Full Name *</label>
        <input id="full_name" name="full_name" type="text" required value="<?= e($editing['full_name'] ?? '') ?>" placeholder="Prof. Full Name">
      </div>
      <div class="form-field">
        <label for="email">Email *</label>
        <input id="email" name="email" type="email" required value="<?= e($editing['email'] ?? '') ?>" placeholder="name@riit.edu.in">
      </div>
      <div class="form-field">
        <label for="phone">Phone</label>
        <input id="phone" name="phone" type="text" value="<?= e($editing['phone'] ?? '') ?>" placeholder="Contact number">
      </div>
      <div class="form-field">
        <label for="department">Department *</label>
        <select id="department" name="department" required>
          <?php foreach ($departments as $d): ?>
            <option value="<?= e($d) ?>"<?= ($editing['department'] ?? '') === $d ? ' selected' : '' ?>><?= e($d) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field">
        <label for="designation">Designation</label>
        <input id="designation" name="designation" type="text" value="<?= e($editing['designation'] ?? 'Assistant Professor') ?>">
      </div>
      <div class="form-field">
        <label for="status">Status</label>
        <select id="status" name="status">
          <option value="Active"<?= ($editing['status'] ?? 'Active') === 'Active' ? ' selected' : '' ?>>Active</option>
          <option value="On Leave"<?= ($editing['status'] ?? '') === 'On Leave' ? ' selected' : '' ?>>On Leave</option>
        </select>
      </div>
      <div class="form-field">
        <label for="joined_date">Joined Date</label>
        <input id="joined_date" name="joined_date" type="date" value="<?= e($editing['joined_date'] ?? date('Y-m-d')) ?>">
      </div>
    </div>

    <div class="actions-row" style="margin-top:16px;">
      <button type="submit" class="btn btn-primary"><?= $editing ? 'Update Faculty' : '+ Add Faculty' ?></button>
    </div>
  </form>
</section>

<section class="card">
  <div class="card-head">
    <h2 class="card-title">Faculty Members (<?= e((string) count($facultyList)) ?>)</h2>
  </div>

  <form method="get" action="faculty.php" class="filter-bar">
    <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search ID, name, designation..." style="min-width:220px;flex:1;">
    <select name="department">
      <option value="">All Departments</option>
      <?php foreach ($departments as $d): ?>
        <option value="<?= e($d) ?>"<?= $filterDept === $d ? ' selected' : '' ?>><?= e($d) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
    <?php if ($search !== '' || $filterDept !== ''): ?>
      <a href="faculty.php" class="card-link">Clear</a>
    <?php endif; ?>
  </form>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>ID</th>
          <th>Name</th>
          <th>Department</th>
          <th>Designation</th>
          <th>Contact</th>
          <th>Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($facultyList)): ?>
          <tr><td colspan="7" class="empty-state">No faculty records found.</td></tr>
        <?php else: ?>
          <?php foreach ($facultyList as $f): ?>
            <tr>
              <td><strong><?= e($f['emp_id']) ?></strong></td>
              <td><?= e($f['full_name']) ?></td>
              <td><?= e($f['department']) ?></td>
              <td><?= e($f['designation']) ?></td>
              <td>
                <div><?= e($f['email']) ?></div>
                <?php if ($f['phone'] !== ''): ?>
                  <div style="font-size:0.78rem;color:#64748b;"><?= e($f['phone']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge <?= $f['status'] === 'Active' ? 'badge-green' : 'badge-amber' ?>"><?= e($f['status']) ?></span>
              </td>
              <td>
                <div class="actions-row">
                  <a href="faculty.php?edit=<?= e((string) $f['id']) ?>" class="btn btn-secondary btn-sm">Edit</a>
                  <form method="post" action="faculty.php" style="margin:0;">
                    <?= riit_csrf_field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= e((string) $f['id']) ?>">
                    <button type="submit" class="btn btn-danger" onclick="return confirm('Remove this faculty member?');">Delete</button>
                  </form>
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
