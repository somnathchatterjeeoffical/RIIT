<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$pdo = riit_db();
$isStudent = riit_is_student($user) || riit_is_guardian($user);

$categories = ['General', 'Exam', 'Academic', 'Event', 'Urgent'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isStudent) {
        riit_flash('error', 'Access restricted: students cannot publish or modify notices.');
        riit_redirect('notices.php');
    }
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('notices.php');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        $title = trim((string) ($_POST['title'] ?? ''));
        $category = (string) ($_POST['category'] ?? 'General');
        $body = trim((string) ($_POST['body'] ?? ''));
        $isPinned = isset($_POST['is_pinned']) ? 1 : 0;

        if (!in_array($category, $categories, true)) {
            $category = 'General';
        }
        if ($title === '' || $body === '') {
            riit_flash('error', 'Notice title and description are required.');
            riit_redirect('notices.php');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO notices (title, category, body, is_pinned, posted_by) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$title, $category, $body, $isPinned, (string) $user['full_name']]);
        riit_flash('success', 'Notice published to the campus board.');
        riit_redirect('notices.php');
    }

    if ($action === 'toggle_pin') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE notices SET is_pinned = CASE WHEN is_pinned = 1 THEN 0 ELSE 1 END WHERE id = ?');
            $stmt->execute([$id]);
            riit_flash('success', 'Notice pin state updated.');
        }
        riit_redirect('notices.php');
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare('DELETE FROM notices WHERE id = ?');
            $stmt->execute([$id]);
            riit_flash('success', 'Notice deleted.');
        }
        riit_redirect('notices.php');
    }
}

$notices = $pdo->query('SELECT * FROM notices ORDER BY is_pinned DESC, id DESC')->fetchAll();

riit_render_header('Campus Notices', 'notices', $user, $isStudent ? 'Official announcements and exam schedules' : 'Publish announcements, exam schedules, and campus alerts');
?>
<?php if (!$isStudent): ?>
<section class="card">
  <div class="card-head">
    <h2 class="card-title">Publish New Notice</h2>
  </div>
  <form method="post" action="notices.php">
    <?= riit_csrf_field() ?>
    <input type="hidden" name="action" value="create">

    <div class="form-grid">
      <div class="form-field" style="grid-column: span 2;">
        <label for="title">Notice Title *</label>
        <input id="title" name="title" type="text" required placeholder="e.g. Semester Exam Timetable Published">
      </div>
      <div class="form-field">
        <label for="category">Category</label>
        <select id="category" name="category">
          <?php foreach ($categories as $cat): ?>
            <option value="<?= e($cat) ?>"><?= e($cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-field full">
        <label for="body">Announcement Details *</label>
        <textarea id="body" name="body" required placeholder="Write the full campus notice here..."></textarea>
      </div>
    </div>

    <div class="actions-row" style="margin-top:14px;justify-content:space-between;">
      <label style="display:inline-flex;align-items:center;gap:7px;font-size:0.86rem;cursor:pointer;">
        <input type="checkbox" name="is_pinned" value="1">
        <span>Pin this notice to the top</span>
      </label>
      <button type="submit" class="btn btn-primary">Publish Notice</button>
    </div>
  </form>
</section>
<?php endif; ?>

<section class="card">
  <div class="card-head">
    <h2 class="card-title">All Notices (<?= e((string) count($notices)) ?>)</h2>
  </div>

  <?php if (empty($notices)): ?>
    <p class="empty-state">No notices published yet.</p>
  <?php else: ?>
    <?php foreach ($notices as $n): ?>
      <article class="notice-item<?= (int) $n['is_pinned'] === 1 ? ' is-pinned' : '' ?>">
        <div class="notice-head">
          <div>
            <h3 class="notice-title"><?= (int) $n['is_pinned'] === 1 ? '📌 ' : '' ?><?= e($n['title']) ?></h3>
            <div class="notice-meta">Posted by <?= e($n['posted_by']) ?> &bull; <?= e(date('d M Y, h:i A', strtotime((string) $n['created_at']))) ?></div>
          </div>
          <div class="actions-row">
            <?php
              $catCls = match ($n['category']) {
                  'Urgent' => 'badge-red',
                  'Exam' => 'badge-amber',
                  'Event' => 'badge-green',
                  default => 'badge-blue',
              };
            ?>
            <span class="badge <?= e($catCls) ?>"><?= e($n['category']) ?></span>
            <?php if (!$isStudent): ?>
              <form method="post" action="notices.php" style="margin:0;">
                <?= riit_csrf_field() ?>
                <input type="hidden" name="action" value="toggle_pin">
                <input type="hidden" name="id" value="<?= e((string) $n['id']) ?>">
                <button type="submit" class="btn btn-secondary btn-sm"><?= (int) $n['is_pinned'] === 1 ? 'Unpin' : 'Pin' ?></button>
              </form>
              <form method="post" action="notices.php" style="margin:0;">
                <?= riit_csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= e((string) $n['id']) ?>">
                <button type="submit" class="btn btn-danger" onclick="return confirm('Delete this notice?');">Delete</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
        <p class="notice-body"><?= nl2br(e($n['body'])) ?></p>
      </article>
    <?php endforeach; ?>
  <?php endif; ?>
</section>
<?php
riit_render_footer();
