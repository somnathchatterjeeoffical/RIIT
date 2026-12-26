<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/uploads.php';

$user = riit_require_auth();
$pdo = riit_db();
$isStudent = riit_is_student($user);
$isGuardian = riit_is_guardian($user);

$type = (string) ($_GET['type'] ?? 'doc');
$relPath = '';
$downloadName = 'file';

if ($type === 'college_file') {
    $field = (string) ($_GET['field'] ?? '');
    if (!isset(RIIT_COLLEGE_FILE_FIELDS[$field])) {
        http_response_code(400);
        exit('Invalid college file field.');
    }
    // Only staff (admin/teacher/staff) can inspect college setup documents; logos are visible to signed-in users
    if ($field !== 'college_logo' && (riit_is_student($user) || riit_is_guardian($user))) {
        http_response_code(403);
        exit('Access denied.');
    }
    $sStmt = $pdo->prepare('SELECT setting_value FROM college_settings WHERE setting_key = ? LIMIT 1');
    $sStmt->execute(['college_files_json']);
    $files = json_decode((string) ($sStmt->fetchColumn() ?: '{}'), true);
    if (!is_array($files) || empty($files[$field]['path'])) {
        http_response_code(404);
        exit('College file not found.');
    }
    $relPath = (string) $files[$field]['path'];
    $downloadName = (string) ($files[$field]['name'] ?? $field);
} elseif ($type === 'reg_card_sig') {
    $rcId = (int) ($_GET['rc_id'] ?? 0);
    if (!riit_is_student($user) && !riit_is_teacher($user)) {
        http_response_code(403);
        exit('Access denied.');
    }
    $rcStmt = $pdo->prepare('SELECT user_id, roll_no, registrar_sig_path FROM registration_cards WHERE id = ? LIMIT 1');
    $rcStmt->execute([$rcId]);
    $rc = $rcStmt->fetch();
    if (!$rc) {
        http_response_code(404);
        exit('Registration card not found.');
    }
    if ($isStudent) {
        $owns = ((int) ($rc['user_id'] ?? 0) === (int) $user['id'])
            || (strcasecmp((string) $rc['roll_no'], (string) ($user['username'] ?? '')) === 0);
        if (!$owns) {
            http_response_code(403);
            exit('Access denied.');
        }
    }
    $relPath = (string) ($rc['registrar_sig_path'] ?? '');
    $downloadName = 'registrar-signature';
    if ($relPath === '') {
        http_response_code(404);
        exit('File not uploaded.');
    }
} elseif ($type === 'student_photo') {
    $sid = (int) ($_GET['sid'] ?? 0);
    if ($isStudent || $isGuardian) {
        $own = $isGuardian ? riit_guardian_ward($pdo, $user) : riit_student_record($pdo, $user);
        if (!$own || ($sid > 0 && (int) $own['id'] !== $sid)) {
            http_response_code(403);
            exit('Access denied.');
        }
        $relPath = (string) ($own['profile_photo'] ?? '');
        $downloadName = 'profile-photo';
    } else {
        $stmt = $pdo->prepare('SELECT profile_photo FROM students WHERE id = ? LIMIT 1');
        $stmt->execute([$sid]);
        $relPath = (string) ($stmt->fetchColumn() ?: '');
        $downloadName = 'student-' . $sid;
    }
} else {
    $field = (string) ($_GET['field'] ?? '');
    if (!isset(RIIT_DOC_FIELDS[$field])) {
        http_response_code(400);
        exit('Invalid document field.');
    }

    if ($isStudent) {
        $stmt = $pdo->prepare('SELECT user_id, documents_json FROM student_registrations WHERE user_id = ? LIMIT 1');
        $stmt->execute([(int) $user['id']]);
    } elseif ($isGuardian) {
        $ward = riit_guardian_ward($pdo, $user);
        if (!$ward) {
            http_response_code(403);
            exit('Access denied.');
        }
        $stmt = $pdo->prepare('SELECT user_id, documents_json FROM student_registrations WHERE LOWER(roll_no) = LOWER(?) LIMIT 1');
        $stmt->execute([(string) $ward['roll_no']]);
    } else {
        $regId = (int) ($_GET['reg_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT user_id, documents_json FROM student_registrations WHERE id = ? LIMIT 1');
        $stmt->execute([$regId]);
    }

    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(404);
        exit('File not found.');
    }

    $docs = json_decode((string) ($row['documents_json'] ?? '{}'), true);
    if (!is_array($docs) || empty($docs[$field]['path'])) {
        http_response_code(404);
        exit('Document not uploaded.');
    }

    $relPath = (string) $docs[$field]['path'];
    $downloadName = (string) ($docs[$field]['name'] ?? $field);
}

$clean = str_replace(['\\', '..'], ['/', ''], ltrim($relPath, '/'));
$full = RIIT_UPLOAD_ROOT . '/' . $clean;
$realRoot = realpath(RIIT_UPLOAD_ROOT);
$realFile = realpath($full);

if ($clean === '' || $realRoot === false || $realFile === false || !str_starts_with($realFile, $realRoot) || !is_file($realFile)) {
    http_response_code(404);
    exit('File missing on server.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = (string) ($finfo->file($realFile) ?: 'application/octet-stream');
$allowed = array_merge(array_keys(RIIT_DOC_MIMES));
if (!in_array($mime, $allowed, true)) {
    http_response_code(403);
    exit('Unsupported file type.');
}

$disposition = (isset($_GET['dl']) && $_GET['dl'] === '1') ? 'attachment' : 'inline';
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($realFile));
header('Content-Disposition: ' . $disposition . '; filename="' . preg_replace('/[^A-Za-z0-9._\-]/', '_', $downloadName) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($realFile);
exit;
