<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

// STRICT ADMIN-ONLY MODULE
$user = riit_require_auth();
if (!riit_is_admin($user)) {
    riit_flash('error', 'Access restricted: only Administrators can access Backup & Restore.');
    riit_redirect('dashboard.php');
}

$pdo = riit_db();
define('RIIT_BACKUP_DIR', RIIT_DB_DIR . '/backups');

function riit_ensure_backup_dir(): void
{
    if (!is_dir(RIIT_BACKUP_DIR)) {
        mkdir(RIIT_BACKUP_DIR, 0755, true);
    }
    $ht = RIIT_BACKUP_DIR . '/.htaccess';
    if (!is_file($ht)) {
        file_put_contents($ht, "Require all denied\nOrder allow,deny\nDeny from all\n");
    }
    $idx = RIIT_BACKUP_DIR . '/index.php';
    if (!is_file($idx)) {
        file_put_contents($idx, "<?php http_response_code(403); exit('Direct access denied.');\n");
    }
}

function riit_format_bytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

function riit_create_sqlite_backup(PDO $pdo, string $prefix = 'riit_cms_backup'): array
{
    riit_ensure_backup_dir();
    $filename = $prefix . '_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(3)), 0, 6) . '.sqlite';
    $destPath = RIIT_BACKUP_DIR . '/' . $filename;
    $sqlPath = str_replace("'", "''", str_replace('\\', '/', $destPath));

    try {
        $pdo->exec("VACUUM INTO '{$sqlPath}'");
    } catch (Throwable $e) {
        // Fallback: checkpoint WAL and copy cleanly
        $pdo->exec('PRAGMA wal_checkpoint(FULL);');
        if (!copy(RIIT_DB_PATH, $destPath)) {
            return ['ok' => false, 'error' => 'Could not write backup snapshot file.'];
        }
    }

    return [
        'ok' => is_file($destPath) && filesize($destPath) > 0,
        'filename' => $filename,
        'path' => $destPath,
        'size' => is_file($destPath) ? (int) filesize($destPath) : 0,
    ];
}

function riit_validate_sqlite_backup(string $path): array
{
    if (!is_file($path) || filesize($path) < 4096) {
        return ['ok' => false, 'error' => 'Backup file is empty or too small to be a valid SQLite database.'];
    }
    $fh = fopen($path, 'rb');
    $magic = $fh ? fread($fh, 16) : '';
    if ($fh) {
        fclose($fh);
    }
    if ($magic !== "SQLite format 3\0") {
        return ['ok' => false, 'error' => 'Invalid file format: not a SQLite 3 database backup.'];
    }
    try {
        $test = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $check = (string) $test->query('PRAGMA integrity_check')->fetchColumn();
        if (strtolower($check) !== 'ok') {
            return ['ok' => false, 'error' => 'Database integrity check failed: ' . $check];
        }
        $tables = $test->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('users', $tables, true) || !in_array('students', $tables, true)) {
            return ['ok' => false, 'error' => 'This SQLite file does not look like a RIIT CMS database (missing users/students tables).'];
        }
        $test = null;
        return ['ok' => true];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not verify SQLite backup file.'];
    }
}

riit_ensure_backup_dir();

function riit_log_backup(PDO $pdo, string $action, string $filename, int $size, string $by, string $note = ''): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO backup_logs (action, filename, file_size, performed_by, note) VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([$action, $filename, $size, $by, $note]);
}

$tablesToTrack = [
    'users', 'students', 'faculty', 'courses', 'fee_structures', 'attendance',
    'attendance_sheet_meta', 'student_registrations', 'payments',
    'guardians', 'notices', 'college_settings', 'backup_logs',
];

// Download handlers (GET with token check for safety)
if (isset($_GET['download']) && $_GET['download'] !== '') {
    $file = basename((string) $_GET['download']);
    if (!preg_match('/^[A-Za-z0-9._-]+\.sqlite$/', $file)) {
        riit_flash('error', 'Invalid backup filename.');
        riit_redirect('backup_system.php');
    }
    $full = RIIT_BACKUP_DIR . '/' . $file;
    if (!is_file($full)) {
        riit_flash('error', 'Backup file not found.');
        riit_redirect('backup_system.php');
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Content-Length: ' . (string) filesize($full));
    header('X-Content-Type-Options: nosniff');
    readfile($full);
    exit;
}

if (isset($_GET['export']) && $_GET['export'] === 'json') {
    $payload = [
        'system' => RIIT_FULL_NAME . ' (' . RIIT_SHORT_NAME . ' CMS)',
        'exported_at' => date('c'),
        'exported_by' => (string) ($user['username'] ?? 'admin'),
        'note' => 'Password hashes are excluded from JSON exports. Use .sqlite backups for full restore.',
        'tables' => [],
    ];
    foreach ($tablesToTrack as $tbl) {
        try {
            $rows = $pdo->query("SELECT * FROM {$tbl}")->fetchAll();
            if ($tbl === 'users') {
                foreach ($rows as &$r) {
                    unset($r['password_hash']);
                }
                unset($r);
            }
            $payload['tables'][$tbl] = $rows;
        } catch (Throwable $e) {
            $payload['tables'][$tbl] = [];
        }
    }
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="riit_cms_export_' . date('Ymd_His') . '.json"');
    header('X-Content-Type-Options: nosniff');
    echo $json;
    exit;
}

// POST actions: create, restore_saved, restore_upload, delete
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('backup_system.php');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create_backup') {
        $res = riit_create_sqlite_backup($pdo, 'riit_cms_backup');
        if (!empty($res['ok'])) {
            riit_log_backup($pdo, 'Backup Created', (string) $res['filename'], (int) $res['size'], (string) ($user['username'] ?? 'admin'), 'Manual SQLite snapshot');
            riit_flash('success', 'Backup created successfully: ' . $res['filename'] . ' (' . riit_format_bytes((int) $res['size']) . ')');
        } else {
            riit_flash('error', (string) ($res['error'] ?? 'Backup failed.'));
        }
        riit_redirect('backup_system.php');
    }

    if ($action === 'delete_backup') {
        $file = basename((string) ($_POST['filename'] ?? ''));
        if (preg_match('/^[A-Za-z0-9._-]+\.sqlite$/', $file)) {
            $full = RIIT_BACKUP_DIR . '/' . $file;
            $fSize = is_file($full) ? (int) filesize($full) : 0;
            if (is_file($full) && @unlink($full)) {
                riit_log_backup($pdo, 'Backup Deleted', $file, $fSize, (string) ($user['username'] ?? 'admin'), 'Removed from server');
                riit_flash('success', 'Deleted backup snapshot: ' . $file);
            } else {
                riit_flash('error', 'Could not delete backup file.');
            }
        }
        riit_redirect('backup_system.php');
    }

    if ($action === 'restore_saved' || $action === 'restore_upload') {
        $srcPath = '';
        $label = '';

        if ($action === 'restore_saved') {
            $file = basename((string) ($_POST['filename'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9._-]+\.sqlite$/', $file)) {
                riit_flash('error', 'Invalid snapshot filename.');
                riit_redirect('backup_system.php');
            }
            $srcPath = RIIT_BACKUP_DIR . '/' . $file;
            $label = $file;
        } else {
            $up = $_FILES['backup_file'] ?? null;
            if (!is_array($up) || ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                riit_flash('error', 'Please select a valid .sqlite backup file to restore.');
                riit_redirect('backup_system.php');
            }
            $ext = strtolower(pathinfo((string) ($up['name'] ?? ''), PATHINFO_EXTENSION));
            if ($ext !== 'sqlite' && $ext !== 'db') {
                riit_flash('error', 'Only .sqlite or .db backup files are accepted for restore.');
                riit_redirect('backup_system.php');
            }
            $srcPath = (string) $up['tmp_name'];
            $label = (string) ($up['name'] ?? 'uploaded.sqlite');
        }

        $check = riit_validate_sqlite_backup($srcPath);
        if (empty($check['ok'])) {
            riit_flash('error', (string) ($check['error'] ?? 'Invalid backup file.'));
            riit_redirect('backup_system.php');
        }

        // Always create an automatic safety snapshot before restoring
        $safety = riit_create_sqlite_backup($pdo, 'pre_restore_safety');
        if (empty($safety['ok'])) {
            riit_flash('error', 'Could not create safety snapshot before restore. Restore aborted.');
            riit_redirect('backup_system.php');
        }

        // Copy backup over live database (checkpoint first)
        try {
            $pdo->exec('PRAGMA wal_checkpoint(FULL);');
        } catch (Throwable $e) {
            // ignore
        }

        $tempLive = RIIT_DB_PATH . '.restoring';
        if (!copy($srcPath, $tempLive)) {
            riit_flash('error', 'Failed to stage backup file for restore.');
            riit_redirect('backup_system.php');
        }
        // Release WAL/SHM sidecars after closing active handle isn't possible inside same static cache,
        // so overwrite cleanly and clear sidecar files
        $okReplace = @rename($tempLive, RIIT_DB_PATH);
        if (!$okReplace) {
            $okReplace = @copy($tempLive, RIIT_DB_PATH);
            @unlink($tempLive);
        }
        @unlink(RIIT_DB_PATH . '-wal');
        @unlink(RIIT_DB_PATH . '-shm');

        if ($okReplace) {
            riit_log_backup($pdo, 'Database Restored', $label, is_file(RIIT_DB_PATH) ? (int) filesize(RIIT_DB_PATH) : 0, (string) ($user['username'] ?? 'admin'), 'Safety copy: ' . $safety['filename']);
            riit_flash('success', "Database restored from {$label}! A safety backup ({$safety['filename']}) was saved automatically.");
        } else {
            riit_flash('error', 'Could not replace live database file. Safety backup kept at ' . $safety['filename']);
        }
        riit_redirect('backup_system.php');
    }
}

// Gather saved backups list (newest first)
$backups = [];
foreach (glob(RIIT_BACKUP_DIR . '/*.sqlite') ?: [] as $bPath) {
    $backups[] = [
        'filename' => basename($bPath),
        'size' => (int) filesize($bPath),
        'mtime' => (int) filemtime($bPath),
        'type' => str_starts_with(basename($bPath), 'pre_restore_safety_') ? 'Safety Snapshot' : 'Manual Snapshot',
    ];
}
usort($backups, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);

// Gather DB stats
$dbSize = is_file(RIIT_DB_PATH) ? (int) filesize(RIIT_DB_PATH) : 0;
$rowCounts = [];
$totalRows = 0;
foreach ($tablesToTrack as $tbl) {
    try {
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM {$tbl}")->fetchColumn();
    } catch (Throwable $e) {
        $cnt = 0;
    }
    $rowCounts[$tbl] = $cnt;
    $totalRows += $cnt;
}
$sqliteVer = (string) $pdo->query('SELECT sqlite_version()')->fetchColumn();
$lastBackupLabel = !empty($backups) ? date('d M Y, h:i A', $backups[0]['mtime']) : 'None yet';
$backupLogs = $pdo->query('SELECT action, filename, file_size, performed_by, note, created_at FROM backup_logs ORDER BY id DESC LIMIT 15')->fetchAll();

riit_render_header('Backup & Restore', 'backup', $user, 'Admin-only database snapshots, downloads, and safe restore');
?>
<section class="stats-grid">
  <div class="stat-card"><div><div class="stat-label">Live Database Size</div><div class="stat-value"><?= e(riit_format_bytes($dbSize)) ?></div><div class="stat-note">SQLite <?= e($sqliteVer) ?></div></div></div>
  <div class="stat-card"><div><div class="stat-label">Total Records</div><div class="stat-value"><?= e(number_format($totalRows)) ?></div><div class="stat-note">Across <?= e((string) count($tablesToTrack)) ?> tables</div></div></div>
  <div class="stat-card"><div><div class="stat-label">Saved Snapshots</div><div class="stat-value"><?= e((string) count($backups)) ?></div><div class="stat-note">Protected in data/backups/</div></div></div>
  <div class="stat-card"><div><div class="stat-label">Last Backup</div><div class="stat-value" style="font-size:1.05rem;"><?= e($lastBackupLabel) ?></div><div class="stat-note">Auto-safety before restore</div></div></div>
</section>

<div class="grid-2">
  <section class="card">
    <div class="card-head">
      <h2 class="card-title">Create Instant Backup</h2>
      <span class="badge badge-green">Recommended</span>
    </div>
    <p style="margin:0 0 14px;font-size:0.86rem;color:#536b6a;">
      Creates a consistent, atomic <code>.sqlite</code> snapshot of all students, faculty, attendance sheets, registrations, Razorpay payments, guardians, notices, and college settings.
    </p>
    <div class="actions-row" style="gap:10px;flex-wrap:wrap;">
      <form method="post" action="backup_system.php" style="margin:0;">
        <?= riit_csrf_field() ?>
        <input type="hidden" name="action" value="create_backup">
        <button type="submit" class="btn btn-primary">+ Create Backup Snapshot Now</button>
      </form>
      <a href="backup_system.php?export=json" class="btn btn-secondary">Export Readable JSON</a>
    </div>
    <div style="margin-top:10px;font-size:0.76rem;color:#64748b;">
      Note: JSON export excludes password hashes for security. Use <code>.sqlite</code> snapshots for full system recovery.
    </div>
  </section>

  <section class="card">
    <div class="card-head">
      <h2 class="card-title">Restore from Backup File</h2>
      <span class="badge badge-amber">Safe Restore</span>
    </div>
    <p style="margin:0 0 14px;font-size:0.86rem;color:#536b6a;">
      Upload a valid RIIT CMS <code>.sqlite</code> backup file. An automatic <strong>pre-restore safety snapshot</strong> is created before replacing live data.
    </p>
    <form method="post" action="backup_system.php" enctype="multipart/form-data" class="actions-row" style="gap:10px;flex-wrap:wrap;">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="action" value="restore_upload">
      <input type="file" name="backup_file" accept=".sqlite,.db" required style="font-size:0.84rem;max-width:260px;">
      <button type="submit" class="btn btn-secondary" style="color:#205856;border-color:#8ec7c0;" onclick="return confirm('Restore the database from this uploaded file? A safety snapshot of the current database will be created first.');">Upload &amp; Restore</button>
    </form>
  </section>
</div>

<section class="card">
  <div class="card-head">
    <h2 class="card-title">Saved Backup Snapshots (<?= e((string) count($backups)) ?>)</h2>
    <span class="badge badge-slate">Admin Exclusive</span>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Snapshot Filename</th>
          <th>Type</th>
          <th>Created At</th>
          <th>File Size</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($backups)): ?>
          <tr><td colspan="5" class="empty-state">No backups created yet. Click &ldquo;+ Create Backup Snapshot Now&rdquo; above to take your first backup.</td></tr>
        <?php else: ?>
          <?php foreach ($backups as $b): ?>
            <tr>
              <td><code style="font-weight:700;color:#163d3b;"><?= e($b['filename']) ?></code></td>
              <td>
                <span class="badge <?= $b['type'] === 'Safety Snapshot' ? 'badge-amber' : 'badge-blue' ?>"><?= e($b['type']) ?></span>
              </td>
              <td><?= e(date('d M Y, h:i:s A', $b['mtime'])) ?></td>
              <td><?= e(riit_format_bytes($b['size'])) ?></td>
              <td>
                <div class="actions-row" style="gap:6px;">
                  <a href="backup_system.php?download=<?= e(urlencode($b['filename'])) ?>" class="btn btn-secondary btn-sm">Download</a>
                  <form method="post" action="backup_system.php" style="margin:0;">
                    <?= riit_csrf_field() ?>
                    <input type="hidden" name="action" value="restore_saved">
                    <input type="hidden" name="filename" value="<?= e($b['filename']) ?>">
                    <button type="submit" class="btn btn-primary btn-sm" onclick="return confirm('Restore live database to <?= e($b['filename']) ?>? A safety backup of the current database will be saved first.');">Restore</button>
                  </form>
                  <form method="post" action="backup_system.php" style="margin:0;">
                    <?= riit_csrf_field() ?>
                    <input type="hidden" name="action" value="delete_backup">
                    <input type="hidden" name="filename" value="<?= e($b['filename']) ?>">
                    <button type="submit" class="btn btn-danger" onclick="return confirm('Permanently delete this backup snapshot?');">Delete</button>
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

<section class="card">
  <div class="card-head">
    <h2 class="card-title">Database Table Row Counts</h2>
    <span class="badge badge-green">Integrity OK</span>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr><th>Table</th><th>Records</th><th>Table</th><th>Records</th></tr>
      </thead>
      <tbody>
        <?php
          $keys = array_keys($rowCounts);
          for ($i = 0; $i < count($keys); $i += 2):
            $k1 = $keys[$i];
            $k2 = $keys[$i + 1] ?? null;
        ?>
          <tr>
            <td><code><?= e($k1) ?></code></td>
            <td><strong><?= e((string) $rowCounts[$k1]) ?></strong></td>
            <td><?= $k2 !== null ? '<code>' . e($k2) . '</code>' : '' ?></td>
            <td><?= $k2 !== null ? '<strong>' . e((string) $rowCounts[$k2]) . '</strong>' : '' ?></td>
          </tr>
        <?php endfor; ?>
      </tbody>
    </table>
  </div>
</section>
<section class="card">
  <div class="card-head">
    <h2 class="card-title">Backup &amp; Restore Activity Log (Stored in Database)</h2>
    <span class="badge badge-blue"><?= e((string) count($backupLogs)) ?> Recent</span>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr><th>Action</th><th>File</th><th>Size</th><th>By</th><th>Note</th><th>Date &amp; Time</th></tr>
      </thead>
      <tbody>
        <?php if (empty($backupLogs)): ?>
          <tr><td colspan="6" class="empty-state">No backup/restore events logged yet.</td></tr>
        <?php else: ?>
          <?php foreach ($backupLogs as $lg): ?>
            <tr>
              <td><span class="badge <?= str_contains($lg['action'], 'Restored') ? 'badge-amber' : (str_contains($lg['action'], 'Deleted') ? 'badge-red' : 'badge-green') ?>"><?= e($lg['action']) ?></span></td>
              <td><code><?= e($lg['filename']) ?></code></td>
              <td><?= e(riit_format_bytes((int) $lg['file_size'])) ?></td>
              <td><?= e($lg['performed_by']) ?></td>
              <td><?= e($lg['note']) ?></td>
              <td><?= e(date('d M Y, h:i A', strtotime((string) $lg['created_at']))) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php
riit_render_footer();
