<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/uploads.php';
require_once __DIR__ . '/includes/layout.php';

// STRICT RBAC: Student (View & Download own ONLY) & Teacher (Full Management)
$user = riit_require_auth();
$isStudent = riit_is_student($user);
$isTeacher = riit_is_teacher($user);

if (!$isStudent && !$isTeacher) {
    riit_flash('error', 'Access restricted: Registration Card is available for Students (view/download) and Teachers (full management) only.');
    riit_redirect('dashboard.php');
}

$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);

// Helper: secure upload for registration card PDF / Registrar signature
function riit_upload_rc_file(array $file, array $allowedMimes, int $maxBytes, string $label, string $oldRel = ''): array
{
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'empty' => true, 'error' => ''];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => "{$label} upload failed (code {$err})."];
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        $mb = round($maxBytes / 1048576);
        return ['ok' => false, 'error' => "{$label} must be smaller than {$mb} MB."];
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    if (!is_uploaded_file($tmp) && !is_file($tmp)) {
        return ['ok' => false, 'error' => "Invalid {$label} upload."];
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) ($finfo->file($tmp) ?: '');
    if (!isset($allowedMimes[$mime])) {
        $types = strtoupper(implode(', ', array_unique(array_values($allowedMimes))));
        return ['ok' => false, 'error' => "{$label} must be {$types}."];
    }
    $dir = riit_ensure_upload_dir('reg_cards');
    $safeName = bin2hex(random_bytes(16)) . '.' . $allowedMimes[$mime];
    $dest = $dir . '/' . $safeName;
    $rel = 'reg_cards/' . $safeName;
    $moved = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dest) : copy($tmp, $dest);
    if (!$moved) {
        return ['ok' => false, 'error' => "Could not save {$label}."];
    }
    if ($oldRel !== '') {
        riit_delete_upload($oldRel);
    }
    $orig = preg_replace('/[^A-Za-z0-9._\-\s]/', '_', basename((string) ($file['name'] ?? $safeName)));
    return ['ok' => true, 'path' => $rel, 'name' => substr((string) $orig, 0, 120)];
}

// Helper: resolve student photo & signature URLs for a registration card
function riit_rc_media(PDO $pdo, array $rc): array
{
    $photoUrl = '';
    $sigUrl = '';
    $regId = (int) ($rc['registration_id'] ?? 0);
    if ($regId <= 0 && !empty($rc['roll_no'])) {
        $q = $pdo->prepare('SELECT id FROM student_registrations WHERE LOWER(roll_no) = LOWER(?) LIMIT 1');
        $q->execute([(string) $rc['roll_no']]);
        $regId = (int) ($q->fetchColumn() ?: 0);
    }
    if ($regId > 0) {
        $q2 = $pdo->prepare('SELECT documents_json FROM student_registrations WHERE id = ? LIMIT 1');
        $q2->execute([$regId]);
        $docs = json_decode((string) ($q2->fetchColumn() ?: '{}'), true);
        if (is_array($docs)) {
            if (!empty($docs['profile_photo']['path'])) {
                $photoUrl = 'view_upload.php?type=doc&field=profile_photo&reg_id=' . $regId;
            }
            if (!empty($docs['doc_signature']['path'])) {
                $sigUrl = 'view_upload.php?type=doc&field=doc_signature&reg_id=' . $regId;
            }
        }
    }
    if ($photoUrl === '' && !empty($rc['student_id'])) {
        $q3 = $pdo->prepare('SELECT profile_photo FROM students WHERE id = ? LIMIT 1');
        $q3->execute([(int) $rc['student_id']]);
        if ((string) ($q3->fetchColumn() ?: '') !== '') {
            $photoUrl = 'view_upload.php?type=student_photo&sid=' . (int) $rc['student_id'];
        }
    }
    $regSigUrl = !empty($rc['registrar_sig_path'])
        ? ('view_upload.php?type=reg_card_sig&rc_id=' . (int) $rc['id'])
        : '';

    return [
        'photo_url' => $photoUrl,
        'sig_url' => $sigUrl,
        'registrar_sig_url' => $regSigUrl,
    ];
}

// Helper: deterministic inline SVG QR code fallback (matches top-left KNU QR position)
function riit_rc_qr_svg(string $payload): string
{
    $hash = hash('sha256', $payload);
    $n = 17;
    $rects = '';
    for ($r = 0; $r < $n; $r++) {
        for ($c = 0; $c < $n; $c++) {
            $tl = ($r < 5 && $c < 5);
            $tr = ($r < 5 && $c >= $n - 5);
            $bl = ($r >= $n - 5 && $c < 5);
            $draw = false;
            if ($tl || $tr || $bl) {
                $lr = $bl ? $r - ($n - 5) : $r;
                $lc = $tr ? $c - ($n - 5) : $c;
                $draw = ($lr === 0 || $lr === 4 || $lc === 0 || $lc === 4 || ($lr === 2 && $lc === 2));
            } else {
                $idx = ($r * $n + $c) % 64;
                $draw = (hexdec($hash[$idx]) + $r + $c) % 2 === 0;
            }
            if ($draw) {
                $x = 6 + ($c * 6);
                $y = 6 + ($r * 6);
                $rects .= "<rect x=\"{$x}\" y=\"{$y}\" width=\"5.4\" height=\"5.4\" fill=\"#0f172a\"/>";
            }
        }
    }
    return '<svg viewBox="0 0 114 114" class="knu-qr-svg" role="img" aria-label="Verification QR Code"><rect width="114" height="114" fill="#fff"/>' . $rects . '</svg>';
}

// Helper: crisp circular academic emblem SVG (red seal matching PDF layout)
function riit_rc_emblem_svg(string $class = 'knu-emblem-svg'): string
{
    if (is_file(__DIR__ . '/assets/knu-logo.png')) {
        return riit_knu_logo_markup($class . ' knu-logo-blend');
    }
    return '<svg viewBox="0 0 120 120" class="' . e($class) . '" role="img" aria-label="University Emblem">'
        . '<circle cx="60" cy="60" r="55" fill="#ffffff" stroke="#b91c1c" stroke-width="4"/>'
        . '<circle cx="60" cy="60" r="46" fill="none" stroke="#b91c1c" stroke-width="1.6" stroke-dasharray="3 2.5"/>'
        . '<circle cx="60" cy="60" r="32" fill="#f0f7f6" stroke="#b91c1c" stroke-width="2"/>'
        . '<path d="M60 28 C48 40, 44 54, 60 72 C76 54, 72 40, 60 28 Z" fill="#dc2626"/>'
        . '<path d="M36 74 Q60 66 84 74 L80 82 Q60 75 40 82 Z" fill="#276a68"/>'
        . '<text x="60" y="21" text-anchor="middle" font-family="Georgia,serif" font-size="8.2" font-weight="700" fill="#276a68" letter-spacing="0.8">KAZI NAZRUL</text>'
        . '<text x="60" y="106" text-anchor="middle" font-family="Georgia,serif" font-size="7.8" font-weight="700" fill="#276a68" letter-spacing="0.8">UNIVERSITY</text>'
        . '</svg>';
}

// Helper: render the exact KNU-style Landscape Registration Certificate card
function riit_render_knu_certificate(PDO $pdo, array $rc, bool $isPreview = false): void
{
    $media = riit_rc_media($pdo, $rc);
    $status = (string) ($rc['status'] ?? 'Draft');
    $permReg = trim((string) ($rc['permanent_reg_no'] ?? ''));
    $hasQrPhp = ($permReg !== '' && !empty($rc['roll_no']));
    $qrPayload = $rc['reg_number'] . '|' . $rc['session_year'] . '|' . $rc['student_name'] . '|' . $rc['college_text'];
    $watermarkSvg = "data:image/svg+xml;utf8," . rawurlencode(
        '<svg xmlns="http://www.w3.org/2000/svg" width="170" height="22">'
        . '<text x="2" y="14" font-family="Georgia,serif" font-size="11.5" fill="#9f1239" fill-opacity="0.16" letter-spacing="0.2">Kazi Nazrul University</text>'
        . '</svg>'
    );
    $initials = strtoupper(substr((string) ($rc['student_name'] ?? 'S'), 0, 1));
    ?>
    <div class="knu-cert-outer">
      <article class="knu-cert" style="background-image:url('<?= e($watermarkSvg) ?>');" aria-label="Registration Certificate">
        <?php if ($status !== 'Issued' && $isPreview): ?>
          <div class="knu-status-ribbon"><?= e(strtoupper($status)) ?> PREVIEW</div>
        <?php endif; ?>

        <!-- Faint Center Crest Watermark -->
        <div class="knu-watermark-crest" aria-hidden="true"><?= riit_rc_emblem_svg('knu-wm-svg') ?></div>

        <!-- Top Row: QR (Left) + KNU Emblem (Center) + RIIT College Logo (Right) -->
        <div class="knu-top-row">
          <div class="knu-qr-box">
            <?php if ($hasQrPhp): ?>
              <img src="qr.php?reg=<?= e(urlencode($permReg)) ?>&amp;sig=<?= e(urlencode(riit_slip_signature($permReg, (string) $rc['roll_no']))) ?>" alt="Verification QR" class="knu-qr-img">
            <?php else: ?>
              <?= riit_rc_qr_svg($qrPayload) ?>
            <?php endif; ?>
          </div>
          <div class="knu-top-emblem"><?= riit_rc_emblem_svg('knu-emblem-svg') ?></div>
          <div class="knu-top-spacer">
            <div class="knu-riit-badge"><?= riit_logo_markup('knu-riit-img') ?></div>
          </div>
        </div>

        <!-- University Title & Heading -->
        <header class="knu-header">
          <h2 class="knu-uni"><?= e($rc['university_name'] !== '' ? $rc['university_name'] : 'KAZI NAZRUL UNIVERSITY') ?></h2>
          <div class="knu-loc"><?= e($rc['university_location'] !== '' ? $rc['university_location'] : 'Asansol, Paschim Bardhaman, West Bengal') ?></div>
          <div class="knu-title">REGISTRATION CERTIFICATE</div>
        </header>

        <!-- Main Body + Right Photo/Signature Column -->
        <div class="knu-main-grid">
          <div class="knu-body-copy">
            <p>This is to certify that <strong><?= e($rc['student_name']) ?></strong></p>
            <p>Son/Daughter of <strong><?= e($rc['parent_name'] !== '' ? $rc['parent_name'] : '________________________') ?></strong></p>
            <p>of <strong><?= e($rc['college_text'] !== '' ? $rc['college_text'] : '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY') ?></strong></p>
            <p>is registered as a student of this university,</p>
            <p>His/Her registration number is <strong><?= e($rc['reg_number']) ?></strong> of <strong><?= e($rc['session_year']) ?></strong></p>
          </div>

          <aside class="knu-photo-col">
            <div class="knu-photo-frame">
              <?php if ($media['photo_url'] !== ''): ?>
                <img src="<?= e($media['photo_url']) ?>" alt="Student Photo">
              <?php else: ?>
                <span><?= e($initials) ?></span>
              <?php endif; ?>
            </div>
            <div class="knu-cand-sig">
              <?php if ($media['sig_url'] !== ''): ?>
                <img src="<?= e($media['sig_url']) ?>" alt="Candidate Signature">
              <?php else: ?>
                <span>Signature</span>
              <?php endif; ?>
            </div>
          </aside>
        </div>

        <!-- Bottom Row: Registrar Signature -->
        <footer class="knu-footer">
          <div class="knu-reg-sign">
            <div class="knu-reg-sign-img">
              <?php if ($media['registrar_sig_url'] !== ''): ?>
                <img src="<?= e($media['registrar_sig_url']) ?>" alt="Registrar Signature">
              <?php endif; ?>
            </div>
            <div class="knu-reg-sign-lbl"><?= e($rc['registrar_label'] !== '' ? $rc['registrar_label'] : 'Registrar') ?></div>
          </div>
        </footer>
      </article>
    </div>
    <?php
}

// Teacher CSV Export
if ($isTeacher && isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_Registration_Cards.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Reg Number', 'Roll No', 'Student Name', 'Parent Name', 'College', 'Session', 'Status', 'Issued By', 'Issued At']);
    foreach ($pdo->query('SELECT * FROM registration_cards ORDER BY id DESC')->fetchAll() as $r) {
        fputcsv($out, [
            $r['reg_number'], $r['roll_no'], $r['student_name'], $r['parent_name'],
            $r['college_text'], $r['session_year'], $r['status'],
            $r['issued_by'], $r['issued_at'],
        ]);
    }
    fclose($out);
    exit;
}

// Teacher POST Management Actions (Full Control)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isTeacher) {
        riit_flash('error', 'Access denied: only Teachers can manage Registration Cards.');
        riit_redirect('registration_card.php');
    }
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please try again.');
        riit_redirect('registration_card.php');
    }

    $action = (string) ($_POST['form_action'] ?? 'save');

    if (in_array($action, ['issue', 'hold', 'revoke', 'draft'], true)) {
        $rcId = (int) ($_POST['rc_id'] ?? 0);
        $newStatus = match ($action) {
            'issue' => 'Issued',
            'hold' => 'On Hold',
            'revoke' => 'Revoked',
            default => 'Draft',
        };
        $issuedBy = $newStatus === 'Issued' ? (string) ($user['full_name'] ?? $user['username']) : '';
        $issuedAt = $newStatus === 'Issued' ? date('Y-m-d H:i:s') : '';
        if ($rcId > 0) {
            if ($newStatus === 'Issued') {
                $pdo->prepare("UPDATE registration_cards SET status = 'Issued', issued_by = ?, issued_at = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([$issuedBy, $issuedAt, $rcId]);
            } else {
                $pdo->prepare('UPDATE registration_cards SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                    ->execute([$newStatus, $rcId]);
            }
            riit_flash('success', "Registration Card status updated to {$newStatus}.");
        }
        riit_redirect('registration_card.php');
    }

    if ($action === 'delete') {
        $rcId = (int) ($_POST['rc_id'] ?? 0);
        if ($rcId > 0) {
            $old = $pdo->prepare('SELECT cert_pdf_path, registrar_sig_path FROM registration_cards WHERE id = ? LIMIT 1');
            $old->execute([$rcId]);
            $row = $old->fetch();
            if ($row) {
                riit_delete_upload((string) ($row['cert_pdf_path'] ?? ''));
                riit_delete_upload((string) ($row['registrar_sig_path'] ?? ''));
                $pdo->prepare('DELETE FROM registration_cards WHERE id = ?')->execute([$rcId]);
                riit_flash('success', 'Registration Card deleted successfully.');
            }
        }
        riit_redirect('registration_card.php');
    }

    if ($action === 'save') {
        $rcId = (int) ($_POST['rc_id'] ?? 0);
        $regId = (int) ($_POST['registration_id'] ?? 0);
        $rollNo = trim((string) ($_POST['roll_no'] ?? ''));
        $permRegNo = trim((string) ($_POST['permanent_reg_no'] ?? ''));
        $uniName = trim((string) ($_POST['university_name'] ?? 'KAZI NAZRUL UNIVERSITY'));
        $uniLoc = trim((string) ($_POST['university_location'] ?? 'Asansol, Paschim Bardhaman, West Bengal'));
        $stuName = trim((string) ($_POST['student_name'] ?? ''));
        $parentName = trim((string) ($_POST['parent_name'] ?? ''));
        $collegeText = trim((string) ($_POST['college_text'] ?? '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY'));
        $regNumber = trim((string) ($_POST['reg_number'] ?? ''));
        $sessionYear = trim((string) ($_POST['session_year'] ?? '2024-2025'));
        $regLabel = trim((string) ($_POST['registrar_label'] ?? 'Registrar'));
        $status = (string) ($_POST['status'] ?? 'Issued');
        $remarks = trim((string) ($_POST['remarks'] ?? ''));

        if (!in_array($status, ['Draft', 'Issued', 'On Hold', 'Revoked'], true)) {
            $status = 'Draft';
        }
        if ($stuName === '' || $regNumber === '') {
            riit_flash('error', 'Student Name and Registration Number are required.');
            riit_redirect('registration_card.php');
        }

        // Resolve linked user_id / student_id / permanent_reg_no
        $linkedUserId = null;
        $linkedStudentId = null;
        if ($regId > 0) {
            $rq = $pdo->prepare('SELECT user_id, roll_no, permanent_reg_no FROM student_registrations WHERE id = ? LIMIT 1');
            $rq->execute([$regId]);
            if ($rr = $rq->fetch()) {
                $linkedUserId = (int) $rr['user_id'];
                if ($rollNo === '') {
                    $rollNo = (string) $rr['roll_no'];
                }
                if ($permRegNo === '') {
                    $permRegNo = (string) $rr['permanent_reg_no'];
                }
            }
        }
        if ($rollNo === '') {
            $rollNo = $regNumber;
        }
        $sq = $pdo->prepare('SELECT id FROM students WHERE LOWER(roll_no) = LOWER(?) LIMIT 1');
        $sq->execute([$rollNo]);
        $sidFound = $sq->fetchColumn();
        if ($sidFound) {
            $linkedStudentId = (int) $sidFound;
        }
        if ($linkedUserId === null) {
            $uq = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1');
            $uq->execute([$rollNo]);
            $uidFound = $uq->fetchColumn();
            if ($uidFound) {
                $linkedUserId = (int) $uidFound;
            }
        }

        $oldSig = '';
        if ($rcId > 0) {
            $oldQ = $pdo->prepare('SELECT registrar_sig_path FROM registration_cards WHERE id = ? LIMIT 1');
            $oldQ->execute([$rcId]);
            if ($or = $oldQ->fetch()) {
                $oldSig = (string) $or['registrar_sig_path'];
            }
        }

        $sigPath = $oldSig;
        if (!empty($_FILES['registrar_sig'])) {
            $upSig = riit_upload_rc_file($_FILES['registrar_sig'], RIIT_PHOTO_MIMES, 2097152, 'Registrar Signature', $oldSig);
            if (!empty($upSig['ok'])) {
                $sigPath = $upSig['path'];
            } elseif (empty($upSig['empty'])) {
                riit_flash('error', (string) $upSig['error']);
                riit_redirect('registration_card.php');
            }
        }

        $issuedBy = $status === 'Issued' ? (string) ($user['full_name'] ?? $user['username']) : '';
        $issuedAt = $status === 'Issued' ? date('Y-m-d H:i:s') : '';

        try {
            if ($rcId > 0) {
                $pdo->prepare(
                    'UPDATE registration_cards
                     SET user_id = ?, student_id = ?, registration_id = ?, roll_no = ?, permanent_reg_no = ?,
                         university_name = ?, university_location = ?, student_name = ?, parent_name = ?,
                         college_text = ?, reg_number = ?, session_year = ?, registrar_label = ?,
                         registrar_sig_path = ?, cert_pdf_path = \'\', cert_pdf_name = \'\',
                         status = ?, remarks = ?,
                         issued_by = CASE WHEN ? != "" THEN ? ELSE issued_by END,
                         issued_at = CASE WHEN ? != "" THEN ? ELSE issued_at END,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?'
                )->execute([
                    $linkedUserId, $linkedStudentId, $regId > 0 ? $regId : null, $rollNo, $permRegNo,
                    $uniName, $uniLoc, $stuName, $parentName,
                    $collegeText, $regNumber, $sessionYear, $regLabel,
                    $sigPath,
                    $status, $remarks,
                    $issuedBy, $issuedBy, $issuedAt, $issuedAt,
                    $rcId,
                ]);
                riit_flash('success', "Registration Card for {$stuName} updated ({$status}).");
            } else {
                $pdo->prepare(
                    'INSERT INTO registration_cards
                       (user_id, student_id, registration_id, roll_no, permanent_reg_no,
                        university_name, university_location, student_name, parent_name,
                        college_text, reg_number, session_year, registrar_label,
                        registrar_sig_path, cert_pdf_path, cert_pdf_name,
                        status, remarks, issued_by, issued_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'\', \'\', ?, ?, ?, ?)'
                )->execute([
                    $linkedUserId, $linkedStudentId, $regId > 0 ? $regId : null, $rollNo, $permRegNo,
                    $uniName, $uniLoc, $stuName, $parentName,
                    $collegeText, $regNumber, $sessionYear, $regLabel,
                    $sigPath,
                    $status, $remarks, $issuedBy, $issuedAt,
                ]);
                riit_flash('success', "Registration Card for {$stuName} created ({$status}).");
            }
        } catch (Throwable $e) {
            riit_flash('error', 'Could not save Registration Card. Make sure the Registration Number is unique.');
        }
        riit_redirect('registration_card.php');
    }
}

// Fetch Data for View
$studentCard = null;
$allCards = [];
$previewCard = null;
$regStudents = [];

if ($isStudent) {
    $ownRoll = (string) ($user['username'] ?? '');
    $stuRec = riit_student_record($pdo, $user);
    if ($stuRec && !empty($stuRec['roll_no'])) {
        $ownRoll = (string) $stuRec['roll_no'];
    }
    $scStmt = $pdo->prepare('SELECT * FROM registration_cards WHERE user_id = ? OR LOWER(roll_no) = LOWER(?) ORDER BY id DESC LIMIT 1');
    $scStmt->execute([$userId, $ownRoll]);
    $studentCard = $scStmt->fetch() ?: null;
} else {
    $allCards = $pdo->query('SELECT * FROM registration_cards ORDER BY id DESC')->fetchAll();
    $previewId = (int) ($_GET['preview'] ?? 0);
    if ($previewId > 0) {
        foreach ($allCards as $c) {
            if ((int) $c['id'] === $previewId) {
                $previewCard = $c;
                break;
            }
        }
    }
    // Load student registrations for quick auto-fill dropdown when Teacher creates a card
    foreach ($pdo->query('SELECT id, user_id, roll_no, full_name, guardian_name, permanent_reg_no, details_json FROM student_registrations ORDER BY id DESC')->fetchAll() as $sr) {
        $det = json_decode((string) ($sr['details_json'] ?? '{}'), true);
        $father = is_array($det) ? trim((string) ($det['father_name'] ?? '')) : '';
        $batch = is_array($det) ? trim((string) ($det['batch_year'] ?? '')) : '';
        $regStudents[] = [
            'id' => (int) $sr['id'],
            'roll_no' => (string) $sr['roll_no'],
            'student_name' => (string) $sr['full_name'],
            'parent_name' => $father !== '' ? $father : (string) $sr['guardian_name'],
            'permanent_reg_no' => (string) $sr['permanent_reg_no'],
            'session_year' => $batch !== '' ? str_replace(['–', '—'], '-', $batch) : (date('Y') . '-' . ((int) date('Y') + 1)),
        ];
    }
}

$kpiTotal = count($allCards);
$kpiIssued = 0;
$kpiHold = 0;
$kpiRevoked = 0;
foreach ($allCards as $ac) {
    if ($ac['status'] === 'Issued') {
        $kpiIssued++;
    } elseif ($ac['status'] === 'Revoked') {
        $kpiRevoked++;
    } else {
        $kpiHold++;
    }
}

$pageTitle = $isStudent ? 'Registration Card' : 'Registration Card Management';
$pageSub = $isStudent
    ? 'View & download your official Kazi Nazrul University Registration Certificate'
    : 'Issue, edit, control status & manage student Registration Cards';

riit_render_header($pageTitle, 'registration_card', $user, $pageSub);
?>
<style>
  .rc-wrap { display: flex; flex-direction: column; gap: 16px; }
  .rc-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 13px; }
  .rc-kpi {
    background: #fff; border: 1px solid #eceef2; border-radius: 13px; padding: 14px 16px;
    box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);
  }
  .rc-kpi-lbl { font-size: 0.74rem; color: #64748b; font-weight: 500; }
  .rc-kpi-val { font-size: 1.48rem; font-weight: 800; color: #0f172a; margin-top: 4px; }
  .rc-panel {
    background: #fff; border: 1px solid #eceef2; border-radius: 15px; padding: 18px 20px;
    box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
  }
  .rc-btn-pri {
    height: 36px; padding: 0 15px; border-radius: 9px; border: 0; background: #205856; color: #fff;
    font-family: inherit; font-size: 0.81rem; font-weight: 700; cursor: pointer; text-decoration: none;
    display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 4px 12px rgba(32, 88, 86, 0.22);
  }
  .rc-btn-pri:hover { background: #163d3b; }
  .rc-btn-out {
    height: 34px; padding: 0 12px; border-radius: 9px; border: 1px solid #cddbd9; background: #fff;
    color: #163d3b; font-family: inherit; font-size: 0.79rem; font-weight: 600; cursor: pointer;
    text-decoration: none; display: inline-flex; align-items: center; gap: 5px;
  }
  .rc-btn-out:hover { border-color: #205856; background: #fef2f2; color: #205856; }
  .rc-tabs { display: inline-flex; gap: 2px; background: #f3f4f6; padding: 3px; border-radius: 10px; }
  .rc-tab {
    border: 0; background: transparent; padding: 5px 12px; border-radius: 7px;
    font-family: inherit; font-size: 0.77rem; font-weight: 600; color: #64748b; cursor: pointer;
  }
  .rc-tab.is-active { background: #fff; color: #0f172a; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08); }
  .rc-pill {
    display: inline-flex; align-items: center; gap: 4px; padding: 3px 9px; border-radius: 999px;
    font-size: 0.7rem; font-weight: 700; white-space: nowrap;
  }
  .rc-pill-ok { background: #dcfce7; color: #166534; }
  .rc-pill-pen { background: #fef3c7; color: #92400e; }
  .rc-pill-red { background: #dff3f0; color: #276a68; }
  .rc-pill-slate { background: #f1f5f9; color: #475569; }

  /* Exact KNU Registration Certificate (A4 Landscape Reference PDF Match) */
  .knu-cert-outer { width: 100%; overflow-x: auto; padding: 4px 0; }
  .knu-cert {
    position: relative; width: 100%; max-width: 980px; min-width: 720px; margin: 0 auto;
    aspect-ratio: 297 / 210; background-color: #ffffff; background-repeat: repeat;
    border: 2px solid #222222; padding: 28px 42px 26px; box-sizing: border-box;
    display: flex; flex-direction: column; justify-content: space-between;
    color: #09090b; font-family: Arial, Helvetica, sans-serif;
    box-shadow: 0 16px 40px rgba(15, 23, 42, 0.14); overflow: hidden;
    -webkit-print-color-adjust: exact; print-color-adjust: exact;
  }
  .knu-status-ribbon {
    position: absolute; top: 18px; right: -42px; transform: rotate(35deg);
    background: rgba(185, 28, 28, 0.9); color: #fff; font-size: 0.72rem; font-weight: 800;
    letter-spacing: 0.1em; padding: 5px 52px; z-index: 6;
  }
  .knu-watermark-crest {
    position: absolute; left: 50%; top: 58%; transform: translate(-50%, -50%);
    width: 145px; height: 145px; opacity: 0.22; pointer-events: none; z-index: 1;
  }
  .knu-wm-svg { width: 100%; height: 100%; display: block; object-fit: contain; }
  .knu-logo-blend { mix-blend-mode: multiply; object-fit: contain; }
  .knu-top-row {
    position: relative; z-index: 2; display: grid; grid-template-columns: 140px 1fr 140px;
    align-items: start;
  }
  .knu-qr-box { width: 118px; height: 118px; background: #fff; padding: 2px; border: 1px solid #d4d4d8; }
  .knu-qr-img, .knu-qr-svg { width: 100%; height: 100%; object-fit: contain; display: block; }
  .knu-top-emblem { display: flex; justify-content: center; padding-top: 2px; }
  .knu-emblem-svg { width: 112px; height: 112px; display: block; object-fit: contain; }
  .knu-top-spacer { display: flex; justify-content: flex-end; align-items: flex-start; }
  .knu-riit-badge {
    width: 82px; height: 82px; border-radius: 12px; border: 1.5px solid #d4d4d8;
    background: #fff; padding: 4px; overflow: hidden; display: flex; align-items: center; justify-content: center;
  }
  .knu-riit-img { width: 100%; height: 100%; object-fit: contain; display: block; }
  .knu-header { position: relative; z-index: 2; text-align: center; margin-top: -12px; }
  .knu-uni {
    margin: 0; font-size: clamp(1.55rem, 2.9vw, 2.25rem); font-weight: 900;
    letter-spacing: 0.02em; color: #050505; line-height: 1.1;
  }
  .knu-loc { font-size: 1.02rem; font-weight: 500; color: #111827; margin-top: 4px; }
  .knu-title {
    font-size: clamp(1.25rem, 2.2vw, 1.72rem); font-weight: 900;
    letter-spacing: 0.03em; color: #050505; margin-top: 10px;
  }
  .knu-main-grid {
    position: relative; z-index: 2; display: grid; grid-template-columns: 1fr 148px;
    gap: 24px; align-items: center; margin: 14px 0 8px;
  }
  .knu-body-copy p {
    margin: 14px 0; font-size: clamp(1.02rem, 1.55vw, 1.24rem); line-height: 1.4;
    color: #09090b; font-weight: 400;
  }
  .knu-body-copy strong { font-weight: 800; color: #000000; }
  .knu-photo-col { display: flex; flex-direction: column; align-items: center; gap: 10px; }
  .knu-photo-frame {
    width: 126px; height: 146px; border: 1.8px solid #1f2937; background: #ffffff;
    overflow: hidden; display: flex; align-items: center; justify-content: center;
    font-size: 2.2rem; font-weight: 800; color: #205856;
  }
  .knu-photo-frame img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .knu-cand-sig {
    width: 126px; height: 42px; border: 1.5px solid #1f2937; background: #ffffff;
    overflow: hidden; display: flex; align-items: center; justify-content: center;
    font-size: 0.7rem; color: #64748b; padding: 2px;
  }
  .knu-cand-sig img { max-width: 100%; max-height: 100%; object-fit: contain; display: block; }
  .knu-footer { position: relative; z-index: 2; display: flex; justify-content: flex-end; padding-right: 14px; }
  .knu-reg-sign { text-align: center; min-width: 155px; }
  .knu-reg-sign-img { height: 50px; display: flex; align-items: flex-end; justify-content: center; }
  .knu-reg-sign-img img { max-height: 48px; max-width: 150px; object-fit: contain; display: block; }
  .knu-reg-sign-lbl { font-size: 1.15rem; font-weight: 800; color: #050505; border-top: 1px solid rgba(0, 0, 0, 0.25); padding-top: 4px; }

  /* Teacher Create/Edit Modal */
  .rc-modal {
    position: fixed; inset: 0; z-index: 98; display: none; align-items: center; justify-content: center;
    padding: 18px; background: rgba(15, 23, 42, 0.52); backdrop-filter: blur(4px);
  }
  .rc-modal.is-open { display: flex; }
  .rc-modal-card {
    width: 100%; max-width: 720px; max-height: 92vh; overflow-y: auto;
    background: #fff; border-radius: 16px; padding: 22px 24px;
    box-shadow: 0 28px 60px rgba(15, 23, 42, 0.28);
  }
  .rc-fgrid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
  .rc-field label { display: block; font-size: 0.72rem; font-weight: 700; color: #163d3b; margin-bottom: 4px; text-transform: uppercase; letter-spacing: 0.03em; }
  .rc-field input, .rc-field select, .rc-field textarea {
    width: 100%; border: 1.5px solid #dce6e5; border-radius: 9px; padding: 8px 10px;
    font-family: inherit; font-size: 0.85rem; color: #0f172a; background: #fff; box-sizing: border-box;
  }
  .rc-field input:focus, .rc-field select:focus, .rc-field textarea:focus { outline: 0; border-color: #205856; }

  @media (max-width: 820px) {
    .rc-kpi-grid { grid-template-columns: repeat(2, 1fr); }
    .rc-fgrid { grid-template-columns: 1fr; }
  }
  @page { size: A4 landscape; margin: 6mm; }
  @media print {
    .sidebar, .topbar, .app-footer, .no-print, .flash, .rc-modal { display: none !important; }
    .main-area, .content, .rc-panel { margin: 0 !important; padding: 0 !important; border: 0 !important; box-shadow: none !important; background: #fff !important; }
    .knu-cert-outer { overflow: visible !important; padding: 0 !important; }
    .knu-cert { max-width: none !important; min-width: 0 !important; width: 100% !important; box-shadow: none !important; }
  }
</style>

<div class="rc-wrap">
  <?php if ($isStudent): ?>
    <!-- STUDENT VIEW: VIEW & DOWNLOAD ONLY -->
    <?php if ($studentCard === null): ?>
      <section class="rc-panel" style="text-align:center;padding:34px 24px;">
        <h3 style="margin:0 0 8px;color:#163d3b;">Registration Card Not Issued Yet</h3>
        <p class="empty-state" style="margin:0;">Your official KNU Registration Certificate has not been published by your teacher yet. Please check back once it is issued.</p>
      </section>
    <?php elseif ((string) $studentCard['status'] !== 'Issued'): ?>
      <section class="rc-panel" style="border:1.5px solid #fcd34d;background:#fffbeb;padding:24px;">
        <h3 style="margin:0 0 6px;color:#92400e;">Registration Card Status: <?= e($studentCard['status']) ?></h3>
        <p style="margin:0;font-size:0.86rem;color:#78350f;">Your Registration Certificate (Reg No: <strong><?= e($studentCard['reg_number']) ?></strong>) is currently marked <strong><?= e($studentCard['status']) ?></strong> by the faculty.<?= $studentCard['remarks'] !== '' ? (' Note: ' . e($studentCard['remarks'])) : '' ?></p>
      </section>
    <?php else: ?>
      <section class="rc-panel no-print" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div>
          <div style="font-weight:800;color:#163d3b;font-size:1rem;">Official Registration Certificate &bull; <?= e($studentCard['reg_number']) ?></div>
          <div style="font-size:0.78rem;color:#64748b;">Session: <?= e($studentCard['session_year']) ?> &bull; Status: <strong style="color:#15803d;">Issued</strong></div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <button type="button" onclick="window.print();" class="rc-btn-pri">&#128424; Print / Save as PDF</button>
        </div>
      </section>

      <?php riit_render_knu_certificate($pdo, $studentCard, false); ?>
    <?php endif; ?>

  <?php else: ?>
    <!-- TEACHER VIEW: FULL CONTROL & MANAGEMENT -->
    <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
      <div style="font-size:0.82rem;color:#64748b;">Full Teacher Control: issue, edit, upload Registrar signature, hold, revoke &amp; print A4 landscape certificates.</div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a href="registration_card.php?export=csv" class="rc-btn-out">&#8681; Export CSV</a>
        <button type="button" id="rcNewBtn" class="rc-btn-pri">+ Create / Issue Registration Card</button>
      </div>
    </div>

    <section class="rc-kpi-grid no-print">
      <article class="rc-kpi"><div class="rc-kpi-lbl">Total Registration Cards</div><div class="rc-kpi-val"><?= e((string) $kpiTotal) ?></div></article>
      <article class="rc-kpi"><div class="rc-kpi-lbl">Issued (Visible to Students)</div><div class="rc-kpi-val" style="color:#15803d;"><?= e((string) $kpiIssued) ?></div></article>
      <article class="rc-kpi"><div class="rc-kpi-lbl">Draft / On Hold</div><div class="rc-kpi-val" style="color:#b45309;"><?= e((string) $kpiHold) ?></div></article>
      <article class="rc-kpi"><div class="rc-kpi-lbl">Revoked</div><div class="rc-kpi-val" style="color:#b91c1c;"><?= e((string) $kpiRevoked) ?></div></article>
    </section>

    <?php if ($previewCard !== null): ?>
      <section class="rc-panel">
        <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
          <strong style="color:#163d3b;">Certificate Preview: <?= e($previewCard['student_name']) ?> (<?= e($previewCard['reg_number']) ?>)</strong>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" onclick="window.print();" class="rc-btn-pri">Print / Save PDF</button>
            <a href="registration_card.php" class="rc-btn-out">Close Preview</a>
          </div>
        </div>
        <?php riit_render_knu_certificate($pdo, $previewCard, true); ?>
      </section>
    <?php endif; ?>

    <section class="rc-panel no-print">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;">
        <div class="rc-tabs">
          <button type="button" class="rc-tab js-rc-tab is-active" data-st="all">All</button>
          <button type="button" class="rc-tab js-rc-tab" data-st="Issued">Issued</button>
          <button type="button" class="rc-tab js-rc-tab" data-st="Draft">Draft</button>
          <button type="button" class="rc-tab js-rc-tab" data-st="On Hold">On Hold</button>
          <button type="button" class="rc-tab js-rc-tab" data-st="Revoked">Revoked</button>
        </div>
        <input id="rcSearch" type="search" placeholder="Search name, reg no, session..." style="height:34px;border:1px solid #cddbd9;border-radius:9px;padding:0 11px;font-family:inherit;font-size:0.8rem;width:230px;">
      </div>

      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Reg Number</th>
              <th>Student</th>
              <th>Father / Guardian</th>
              <th>Session</th>
              <th>Status</th>
              <th style="text-align:right;">Controls</th>
            </tr>
          </thead>
          <tbody id="rcTableBody">
            <?php if (empty($allCards)): ?>
              <tr><td colspan="6" class="empty-state" style="text-align:center;padding:24px;">No Registration Cards created yet. Click <strong>+ Create / Issue Registration Card</strong> above.</td></tr>
            <?php else: ?>
              <?php foreach ($allCards as $ac):
                $pCls = match ((string) $ac['status']) {
                    'Issued' => 'rc-pill-ok',
                    'On Hold', 'Draft' => 'rc-pill-pen',
                    'Revoked' => 'rc-pill-red',
                    default => 'rc-pill-slate',
                };
                $blob = strtolower($ac['reg_number'] . ' ' . $ac['student_name'] . ' ' . $ac['parent_name'] . ' ' . $ac['roll_no'] . ' ' . $ac['session_year']);
                $payload = htmlspecialchars(json_encode([
                    'id' => (int) $ac['id'],
                    'registration_id' => (int) ($ac['registration_id'] ?? 0),
                    'roll_no' => (string) $ac['roll_no'],
                    'permanent_reg_no' => (string) $ac['permanent_reg_no'],
                    'university_name' => (string) $ac['university_name'],
                    'university_location' => (string) $ac['university_location'],
                    'student_name' => (string) $ac['student_name'],
                    'parent_name' => (string) $ac['parent_name'],
                    'college_text' => (string) $ac['college_text'],
                    'reg_number' => (string) $ac['reg_number'],
                    'session_year' => (string) $ac['session_year'],
                    'registrar_label' => (string) $ac['registrar_label'],
                    'status' => (string) $ac['status'],
                    'remarks' => (string) $ac['remarks'],
                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
              ?>
                <tr data-st="<?= e((string) $ac['status']) ?>" data-search="<?= e($blob) ?>">
                  <td><strong><?= e($ac['reg_number']) ?></strong><div style="font-size:0.71rem;color:#64748b;">Roll: <?= e($ac['roll_no']) ?></div></td>
                  <td><strong><?= e($ac['student_name']) ?></strong></td>
                  <td><?= e($ac['parent_name'] !== '' ? $ac['parent_name'] : '—') ?></td>
                  <td><?= e($ac['session_year']) ?></td>
                  <td><span class="rc-pill <?= e($pCls) ?>"><?= e($ac['status']) ?></span></td>
                  <td style="text-align:right;white-space:nowrap;">
                    <a href="registration_card.php?preview=<?= e((string) $ac['id']) ?>" class="rc-btn-out" style="height:28px;padding:0 8px;font-size:0.72rem;">Preview</a>
                    <button type="button" class="rc-btn-out js-rc-edit" data-card="<?= $payload ?>" style="height:28px;padding:0 8px;font-size:0.72rem;">Edit</button>
                    <?php if ($ac['status'] !== 'Issued'): ?>
                      <form method="post" action="registration_card.php" style="display:inline;">
                        <?= riit_csrf_field() ?>
                        <input type="hidden" name="form_action" value="issue">
                        <input type="hidden" name="rc_id" value="<?= e((string) $ac['id']) ?>">
                        <button type="submit" class="rc-btn-pri" style="height:28px;padding:0 9px;font-size:0.72rem;background:#15803d;">Issue</button>
                      </form>
                    <?php else: ?>
                      <form method="post" action="registration_card.php" style="display:inline;">
                        <?= riit_csrf_field() ?>
                        <input type="hidden" name="form_action" value="hold">
                        <input type="hidden" name="rc_id" value="<?= e((string) $ac['id']) ?>">
                        <button type="submit" class="rc-btn-out" style="height:28px;padding:0 8px;font-size:0.72rem;color:#b45309;">Hold</button>
                      </form>
                    <?php endif; ?>
                    <form method="post" action="registration_card.php" style="display:inline;" onsubmit="return confirm('Delete this Registration Card?');">
                      <?= riit_csrf_field() ?>
                      <input type="hidden" name="form_action" value="delete">
                      <input type="hidden" name="rc_id" value="<?= e((string) $ac['id']) ?>">
                      <button type="submit" class="rc-btn-out" style="height:28px;padding:0 8px;font-size:0.72rem;color:#b91c1c;border-color:#fca5a5;">Del</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>

    <!-- Teacher Create / Edit Modal -->
    <div id="rcModal" class="rc-modal" role="dialog" aria-modal="true" aria-labelledby="rcModalTitle">
      <div class="rc-modal-card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
          <h2 id="rcModalTitle" style="margin:0;font-size:1.1rem;color:#163d3b;">Create / Issue Registration Card</h2>
          <button type="button" id="rcCloseBtn" style="border:0;background:#f1f5f9;width:32px;height:32px;border-radius:8px;font-size:1.2rem;cursor:pointer;">&times;</button>
        </div>
        <form method="post" action="registration_card.php" enctype="multipart/form-data" id="rcForm">
          <?= riit_csrf_field() ?>
          <input type="hidden" name="form_action" value="save">
          <input type="hidden" name="rc_id" id="rc_id" value="0">
          <input type="hidden" name="permanent_reg_no" id="rc_perm_reg" value="">

          <div class="rc-field" style="margin-bottom:12px;">
            <label for="rc_pick_stu">Quick Fill from Student Registration (Optional)</label>
            <select id="rc_pick_stu" name="registration_id">
              <option value="0">-- Choose registered student to auto-fill --</option>
              <?php foreach ($regStudents as $rs): ?>
                <option value="<?= e((string) $rs['id']) ?>" data-stu="<?= e(json_encode($rs, JSON_UNESCAPED_UNICODE)) ?>">
                  <?= e($rs['student_name'] . ' (' . $rs['roll_no'] . ' • ' . $rs['permanent_reg_no'] . ')') ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="rc-fgrid">
            <div class="rc-field"><label for="rc_student_name">Student Full Name *</label><input id="rc_student_name" name="student_name" required></div>
            <div class="rc-field"><label for="rc_parent_name">Son/Daughter of (Father/Guardian)</label><input id="rc_parent_name" name="parent_name"></div>
            <div class="rc-field"><label for="rc_reg_number">KNU Registration Number *</label><input id="rc_reg_number" name="reg_number" required placeholder="e.g. 21124410010"></div>
            <div class="rc-field"><label for="rc_roll_no">College Roll Number</label><input id="rc_roll_no" name="roll_no" placeholder="e.g. 21124410010"></div>
            <div class="rc-field"><label for="rc_session_year">Academic Session *</label><input id="rc_session_year" name="session_year" value="2024-2025" required></div>
            <div class="rc-field">
              <label for="rc_status">Card Status</label>
              <select id="rc_status" name="status">
                <option value="Issued">Issued (Visible to Student)</option>
                <option value="Draft">Draft</option>
                <option value="On Hold">On Hold</option>
                <option value="Revoked">Revoked</option>
              </select>
            </div>
            <div class="rc-field" style="grid-column:1 / -1;"><label for="rc_college_text">College Code &amp; Name</label><input id="rc_college_text" name="college_text" value="211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY"></div>
            <div class="rc-field"><label for="rc_uni_name">University Name</label><input id="rc_uni_name" name="university_name" value="KAZI NAZRUL UNIVERSITY"></div>
            <div class="rc-field"><label for="rc_uni_loc">University Location</label><input id="rc_uni_loc" name="university_location" value="Asansol, Paschim Bardhaman, West Bengal"></div>
            <div class="rc-field"><label for="rc_reg_lbl">Signatory Label</label><input id="rc_reg_lbl" name="registrar_label" value="Registrar"></div>
            <div class="rc-field"><label for="rc_remarks">Remarks / Hold Reason</label><input id="rc_remarks" name="remarks" placeholder="Optional note"></div>
            <div class="rc-field" style="grid-column:1 / -1;"><label for="rc_reg_sig">Upload Authorized Registrar Signature (Optional, JPG/PNG)</label><input id="rc_reg_sig" name="registrar_sig" type="file" accept="image/jpeg,image/png,image/webp"></div>
          </div>

          <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px;">
            <button type="button" id="rcCancelBtn" class="rc-btn-out">Cancel</button>
            <button type="submit" class="rc-btn-pri">Save Registration Card</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
</div>

<script>
(function () {
  var modal = document.getElementById('rcModal');
  if (!modal) return;
  var title = document.getElementById('rcModalTitle');
  var fId = document.getElementById('rc_id');
  var fPick = document.getElementById('rc_pick_stu');
  var fPerm = document.getElementById('rc_perm_reg');
  var fName = document.getElementById('rc_student_name');
  var fParent = document.getElementById('rc_parent_name');
  var fRegNo = document.getElementById('rc_reg_number');
  var fRoll = document.getElementById('rc_roll_no');
  var fSess = document.getElementById('rc_session_year');
  var fStat = document.getElementById('rc_status');
  var fCollege = document.getElementById('rc_college_text');
  var fUni = document.getElementById('rc_uni_name');
  var fLoc = document.getElementById('rc_uni_loc');
  var fLbl = document.getElementById('rc_reg_lbl');
  var fRem = document.getElementById('rc_remarks');

  function openNew() {
    title.textContent = 'Create / Issue Registration Card';
    fId.value = '0'; fPick.value = '0'; fPerm.value = '';
    fName.value = ''; fParent.value = ''; fRegNo.value = ''; fRoll.value = '';
    fSess.value = '2024-2025'; fStat.value = 'Issued';
    fCollege.value = '211-RANIGANJ INSTITUTE OF INFORMATION TECHNOLOGY';
    fUni.value = 'KAZI NAZRUL UNIVERSITY';
    fLoc.value = 'Asansol, Paschim Bardhaman, West Bengal';
    fLbl.value = 'Registrar'; fRem.value = '';
    modal.classList.add('is-open');
  }
  document.getElementById('rcNewBtn').addEventListener('click', openNew);
  document.getElementById('rcCloseBtn').addEventListener('click', function () { modal.classList.remove('is-open'); });
  document.getElementById('rcCancelBtn').addEventListener('click', function () { modal.classList.remove('is-open'); });
  modal.addEventListener('click', function (e) { if (e.target === modal) modal.classList.remove('is-open'); });

  fPick.addEventListener('change', function () {
    var opt = fPick.options[fPick.selectedIndex];
    var raw = opt ? opt.getAttribute('data-stu') : '';
    if (!raw) return;
    try {
      var s = JSON.parse(raw);
      fName.value = s.student_name || '';
      fParent.value = s.parent_name || '';
      fRoll.value = s.roll_no || '';
      if (!fRegNo.value) fRegNo.value = s.roll_no || '';
      fPerm.value = s.permanent_reg_no || '';
      if (s.session_year) fSess.value = s.session_year;
    } catch (err) {}
  });

  document.querySelectorAll('.js-rc-edit').forEach(function (btn) {
    btn.addEventListener('click', function () {
      try {
        var c = JSON.parse(btn.getAttribute('data-card') || '{}');
        title.textContent = 'Edit Registration Card — ' + (c.reg_number || '');
        fId.value = String(c.id || 0);
        fPick.value = String(c.registration_id || 0);
        fPerm.value = c.permanent_reg_no || '';
        fName.value = c.student_name || '';
        fParent.value = c.parent_name || '';
        fRegNo.value = c.reg_number || '';
        fRoll.value = c.roll_no || '';
        fSess.value = c.session_year || '2024-2025';
        fStat.value = c.status || 'Draft';
        fCollege.value = c.college_text || '';
        fUni.value = c.university_name || '';
        fLoc.value = c.university_location || '';
        fLbl.value = c.registrar_label || 'Registrar';
        fRem.value = c.remarks || '';
        modal.classList.add('is-open');
      } catch (err) {}
    });
  });

  // Table filter tabs + search
  var tabs = document.querySelectorAll('.js-rc-tab');
  var rows = document.querySelectorAll('#rcTableBody tr[data-st]');
  var searchEl = document.getElementById('rcSearch');
  var curSt = 'all';
  function runFilter() {
    var q = (searchEl ? searchEl.value : '').trim().toLowerCase();
    rows.forEach(function (tr) {
      var st = tr.getAttribute('data-st') || '';
      var okS = curSt === 'all' || st === curSt;
      var okQ = !q || (tr.getAttribute('data-search') || '').indexOf(q) !== -1;
      tr.style.display = (okS && okQ) ? '' : 'none';
    });
  }
  tabs.forEach(function (t) {
    t.addEventListener('click', function () {
      curSt = t.getAttribute('data-st') || 'all';
      tabs.forEach(function (x) { x.classList.remove('is-active'); });
      t.classList.add('is-active');
      runFilter();
    });
  });
  if (searchEl) searchEl.addEventListener('input', runFilter);
})();
</script>
<?php
riit_render_footer();
