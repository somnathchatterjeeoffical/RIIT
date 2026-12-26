<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$isTeacher = riit_is_teacher($user);
$isAdminOrPrin = riit_is_admin($user) || riit_is_principal($user);

if (!$isTeacher && !$isAdminOrPrin) {
    riit_flash('error', 'Access restricted: Student ID Card Management is reserved for Teachers (full control) and Admin/Principal (read-only).');
    riit_redirect('dashboard.php');
}

$canManage = $isTeacher;
$pdo = riit_db();

$collegeName = riit_college_setting('college_name', RIIT_FULL_NAME);
$collegeShort = riit_college_setting('short_name', RIIT_SHORT_NAME);
$collegeAddress = riit_college_setting('college_address', 'Raniganj, Paschim Bardhaman, West Bengal – 713347');
$collegePhone = riit_college_setting('college_phone', '+91 341-000-0000');
$collegeEmail = riit_college_setting('college_email', 'office@riit.edu.in');
$affiliatedUniv = riit_college_setting('affiliated_university', 'Kazi Nazrul University (KNU)');
$principalName = riit_college_setting('principal_name', 'Dr. Subrata Sengupta');

function riit_id_load_records(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT s.*, c.code AS course_code, c.name AS course_name, c.duration_years,
                r.id AS reg_id, r.permanent_reg_no, r.dob, r.guardian_name, r.guardian_phone,
                r.address, r.details_json, r.documents_json, r.reg_status
         FROM students s
         LEFT JOIN courses c ON c.id = s.course_id
         LEFT JOIN student_registrations r ON LOWER(r.roll_no) = LOWER(s.roll_no)
         WHERE s.status = 'Active'
         ORDER BY c.code ASC, s.semester ASC, s.roll_no ASC"
    )->fetchAll();

    $out = [];
    foreach ($rows as $row) {
        $det = json_decode((string) ($row['details_json'] ?? '{}'), true);
        if (!is_array($det)) $det = [];
        $docs = json_decode((string) ($row['documents_json'] ?? '{}'), true);
        if (!is_array($docs)) $docs = [];
        $photoUrl = '';
        if (!empty($docs['profile_photo']['path']) && !empty($row['reg_id'])) {
            $photoUrl = 'view_upload.php?type=doc&field=profile_photo&reg_id=' . (int) $row['reg_id'];
        } elseif (!empty($row['profile_photo'])) {
            $photoUrl = 'view_upload.php?type=student_photo&sid=' . (int) $row['id'];
        }
        $rollNo = trim((string) $row['roll_no']);
        $permReg = trim((string) ($row['permanent_reg_no'] ?? ''));
        $qrKey = $permReg !== '' ? $permReg : $rollNo;
        $qrUrl = ($qrKey !== '' && $rollNo !== '')
            ? ('qr.php?reg=' . urlencode($qrKey) . '&sig=' . urlencode(riit_slip_signature($qrKey, $rollNo)))
            : '';
        $admDate = (string) ($row['admission_date'] ?? date('Y-m-d'));
        $admYr = (int) date('Y', strtotime($admDate) ?: time());
        $durYrs = max(1, (int) ($row['duration_years'] ?? 4));
        $out[] = [
            'id' => (int) $row['id'],
            'roll_no' => $rollNo,
            'permanent_reg_no' => $permReg,
            'full_name' => (string) $row['full_name'],
            'course_code' => strtoupper((string) ($row['course_code'] ?? 'BCA')),
            'course_name' => (string) ($row['course_name'] ?? 'Bachelor of Computer Applications'),
            'semester' => (int) ($row['semester'] ?? 1),
            'phone' => (string) ($row['phone'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'dob' => (string) ($row['dob'] ?? ''),
            'blood_group' => (string) ($det['blood_group'] ?? ''),
            'guardian_name' => !empty($det['father_name']) ? (string) $det['father_name'] : (string) ($row['guardian_name'] ?? ''),
            'guardian_phone' => (string) ($row['guardian_phone'] ?? ''),
            'address' => (string) ($row['address'] ?? ''),
            'admission_date' => $admDate,
            'valid_thru' => '30 Jun ' . ($admYr + $durYrs),
            'photo_url' => $photoUrl,
            'qr_url' => $qrUrl,
            'source' => 'DB',
        ];
    }
    return $out;
}

$allCards = riit_id_load_records($pdo);
$cardById = [];
foreach ($allCards as $c) { $cardById[$c['id']] = $c; }

// Sample CSV Template Download
if (isset($_GET['export']) && $_GET['export'] === 'template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_Student_ID_Bulk_Template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Roll No', 'Reg No', 'Full Name', 'Course', 'Semester', 'Parent Name', 'Phone', 'Email', 'DOB', 'Blood Group', 'Address', 'Valid Thru']);
    fputcsv($out, ['21124410099', 'RIIT/REG/2026/00099', 'Sample Student', 'BCA', '1', 'Parent Name', '9876543210', 'sample@riit.edu.in', '2006-05-10', 'O+', 'Raniganj, West Bengal', '30 Jun 2030']);
    fclose($out);
    exit;
}

// Export Excel CSV of all active students
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_Student_ID_Cards_Excel.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['S No', 'Roll No', 'Reg No', 'Full Name', 'Course', 'Semester', 'Parent Name', 'Phone', 'Email', 'DOB', 'Blood Group', 'Address', 'Admission Date', 'Valid Thru']);
    foreach ($allCards as $i => $c) {
        fputcsv($out, [
            $i + 1, $c['roll_no'], $c['permanent_reg_no'], $c['full_name'], $c['course_code'],
            'Sem ' . $c['semester'], $c['guardian_name'], $c['phone'], $c['email'],
            $c['dob'], $c['blood_group'], $c['address'], $c['admission_date'], $c['valid_thru'],
        ]);
    }
    fclose($out);
    exit;
}

// Teacher AJAX Auto-Lookup for Single ID Card by Reg No / Roll No
if (isset($_GET['action']) && $_GET['action'] === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string) ($_GET['reg'] ?? ''));
    if ($q === '') {
        echo json_encode(['ok' => false, 'error' => 'Please enter a Registration No or Roll No.']);
        exit;
    }
    foreach ($allCards as $c) {
        if (strcasecmp($c['permanent_reg_no'], $q) === 0 || strcasecmp($c['roll_no'], $q) === 0) {
            echo json_encode(['ok' => true, 'card' => $c], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    echo json_encode(['ok' => false, 'error' => 'No active student found for "' . $q . '".']);
    exit;
}

// Determine which cards to preview (Single, Bulk Selected, All, or Excel CSV Upload)
$previewCards = [];
$previewTitle = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please try again.');
        riit_redirect('student_id_manage.php');
    }
    $mode = (string) ($_POST['id_mode'] ?? '');

    // SERVER-SIDE REAL DB UNDO / REDO FOR BULK EXCEL UPLOADS
    if ($mode === 'undo_batch' && $canManage) {
        $bStmt = $pdo->query("SELECT * FROM id_card_batches WHERE state = 'applied' ORDER BY id DESC LIMIT 1");
        $batch = $bStmt->fetch();
        if (!$batch) {
            riit_flash('error', 'Nothing to undo — no applied bulk upload batches found.');
            riit_redirect('student_id_manage.php');
        }
        $ops = json_decode((string) ($batch['snapshot_json'] ?? '[]'), true);
        if (!is_array($ops)) $ops = [];
        $reverted = 0;
        $pdo->beginTransaction();
        try {
            foreach (array_reverse($ops) as $op) {
                $t = (string) ($op['type'] ?? '');
                $sid = (int) ($op['student_id'] ?? 0);
                if ($t === 'insert') {
                    $rn = (string) ($op['after']['roll_no'] ?? '');
                    if ($sid > 0 && $rn !== '') {
                        $pdo->prepare('DELETE FROM students WHERE id = ? AND LOWER(roll_no) = LOWER(?)')->execute([$sid, $rn]);
                        $reverted++;
                    }
                } elseif ($t === 'update' && !empty($op['before']) && $sid > 0) {
                    $bf = $op['before'];
                    $pdo->prepare('UPDATE students SET full_name=?, email=?, phone=?, course_id=?, semester=? WHERE id=?')
                        ->execute([$bf['full_name'], $bf['email'], $bf['phone'], $bf['course_id'], (int) $bf['semester'], $sid]);
                    $reverted++;
                }
            }
            $pdo->prepare("UPDATE id_card_batches SET state='undone' WHERE id=?")->execute([(int) $batch['id']]);
            $pdo->commit();
            riit_flash('success', "Undo complete: reverted \"{$batch['batch_label']}\" ({$reverted} row(s) restored to previous database state). Click Redo anytime to re-apply.");
        } catch (Throwable $e) {
            $pdo->rollBack();
            riit_flash('error', 'Undo failed. Database unchanged.');
        }
        riit_redirect('student_id_manage.php');
    }

    if ($mode === 'redo_batch' && $canManage) {
        $bStmt = $pdo->query("SELECT * FROM id_card_batches WHERE state = 'undone' ORDER BY id ASC LIMIT 1");
        $batch = $bStmt->fetch();
        if (!$batch) {
            riit_flash('error', 'Nothing to redo — no undone bulk upload batches found.');
            riit_redirect('student_id_manage.php');
        }
        $ops = json_decode((string) ($batch['snapshot_json'] ?? '[]'), true);
        if (!is_array($ops)) $ops = [];
        $reapplied = 0;
        $pdo->beginTransaction();
        try {
            $newOps = [];
            foreach ($ops as $op) {
                $t = (string) ($op['type'] ?? '');
                $af = $op['after'] ?? null;
                if (!$af) continue;
                if ($t === 'insert') {
                    $pdo->prepare('INSERT INTO students (roll_no, full_name, email, phone, course_id, semester, admission_date, status) VALUES (?,?,?,?,?,?,?,?)')
                        ->execute([$af['roll_no'], $af['full_name'], $af['email'], $af['phone'], $af['course_id'], (int) $af['semester'], $af['admission_date'] ?? date('Y-m-d'), 'Active']);
                    $op['student_id'] = (int) $pdo->lastInsertId();
                    $reapplied++;
                } elseif ($t === 'update' && (int) ($op['student_id'] ?? 0) > 0) {
                    $pdo->prepare('UPDATE students SET full_name=?, email=?, phone=?, course_id=?, semester=? WHERE id=?')
                        ->execute([$af['full_name'], $af['email'], $af['phone'], $af['course_id'], (int) $af['semester'], (int) $op['student_id']]);
                    $reapplied++;
                }
                $newOps[] = $op;
            }
            $pdo->prepare("UPDATE id_card_batches SET state='applied', snapshot_json=? WHERE id=?")
                ->execute([json_encode($newOps, JSON_UNESCAPED_UNICODE), (int) $batch['id']]);
            $pdo->commit();
            riit_flash('success', "Redo complete: re-applied \"{$batch['batch_label']}\" ({$reapplied} row(s) restored to system DB).");
        } catch (Throwable $e) {
            $pdo->rollBack();
            riit_flash('error', 'Redo failed. Database unchanged.');
        }
        riit_redirect('student_id_manage.php');
    }

    if ($mode === 'bulk_selected') {
        $ids = $_POST['card_ids'] ?? [];
        if (is_array($ids)) {
            foreach ($ids as $idRaw) {
                $id = (int) $idRaw;
                if (isset($cardById[$id])) $previewCards[] = $cardById[$id];
            }
        }
        $previewTitle = 'Bulk Student ID Cards (' . count($previewCards) . ' Selected)';
        if (empty($previewCards)) {
            riit_flash('error', 'Please select at least one student checkbox for Bulk ID generation.');
            riit_redirect('student_id_manage.php');
        }
    } elseif ($mode === 'bulk_all') {
        $cFilter = strtoupper(trim((string) ($_POST['filter_course'] ?? '')));
        $sFilter = (int) ($_POST['filter_sem'] ?? 0);
        foreach ($allCards as $c) {
            if ($cFilter !== '' && $c['course_code'] !== $cFilter) continue;
            if ($sFilter > 0 && $c['semester'] !== $sFilter) continue;
            $previewCards[] = $c;
        }
        $previewTitle = 'Bulk Student ID Cards (' . count($previewCards) . ' Total)';
    } elseif ($mode === 'csv_bulk' && $canManage) {
        $file = $_FILES['excel_csv'] ?? null;
        $pasteText = trim((string) ($_POST['excel_paste'] ?? ''));
        $saveToDb = ((string) ($_POST['sync_to_db'] ?? '1') === '1');
        $lines = [];
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $file['tmp_name'])) {
            $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
            if (!in_array($ext, ['csv', 'txt', 'tsv'], true)) {
                riit_flash('error', 'Please upload a valid .csv, .tsv, or .txt exported from Excel.');
                riit_redirect('student_id_manage.php');
            }
            $fh = fopen((string) $file['tmp_name'], 'r');
            if ($fh) {
                while (($row = fgetcsv($fh, 0, ',')) !== false) {
                    if (count($row) === 1 && str_contains((string) $row[0], "\t")) {
                        $row = explode("\t", (string) $row[0]);
                    }
                    $lines[] = $row;
                }
                fclose($fh);
            }
        } elseif ($pasteText !== '') {
            foreach (preg_split('/\r\n|\r|\n/', $pasteText) ?: [] as $ln) {
                if (trim($ln) === '') continue;
                $lines[] = str_contains($ln, "\t") ? explode("\t", $ln) : str_getcsv($ln);
            }
        }

        if (empty($lines)) {
            riit_flash('error', 'Please upload an Excel CSV file or paste rows from Excel.');
            riit_redirect('student_id_manage.php');
        }

        // Skip header row if detected
        $firstJoined = strtolower(implode(' ', $lines[0] ?? []));
        if (str_contains($firstJoined, 'roll') || str_contains($firstJoined, 'name')) {
            array_shift($lines);
        }

        $courseLookup = $pdo->query('SELECT id, UPPER(code) AS code FROM courses')->fetchAll();
        $courseIdMap = [];
        foreach ($courseLookup as $cl) $courseIdMap[(string) $cl['code']] = (int) $cl['id'];
        $findStu = $pdo->prepare('SELECT id, roll_no, full_name, email, phone, course_id, semester FROM students WHERE LOWER(roll_no) = LOWER(?) LIMIT 1');
        $insStu = $pdo->prepare('INSERT INTO students (roll_no, full_name, email, phone, course_id, semester, admission_date, status) VALUES (?,?,?,?,?,?,?,?)');
        $updStu = $pdo->prepare('UPDATE students SET full_name=?, phone=CASE WHEN ?!="" THEN ? ELSE phone END, course_id=COALESCE(?, course_id), semester=? WHERE id=?');
        $dbSynced = 0;
        $batchOps = [];

        foreach ($lines as $rIdx => $cols) {
            $rollNo = trim((string) ($cols[0] ?? ''));
            $permReg = trim((string) ($cols[1] ?? ''));
            $fullName = trim((string) ($cols[2] ?? ''));
            if ($rollNo === '' && $fullName === '') continue;
            if ($fullName === '') $fullName = $rollNo;
            $cCode = strtoupper(trim((string) ($cols[3] ?? 'BCA'))) ?: 'BCA';
            $sem = max(1, min(8, (int) preg_replace('/\D+/', '', (string) ($cols[4] ?? '1')) ?: 1));
            $parent = trim((string) ($cols[5] ?? ''));
            $phone = trim((string) ($cols[6] ?? ''));
            $email = trim((string) ($cols[7] ?? ''));
            $dob = trim((string) ($cols[8] ?? ''));
            $blood = trim((string) ($cols[9] ?? ''));
            $addr = trim((string) ($cols[10] ?? ''));
            $validThru = trim((string) ($cols[11] ?? '')) ?: ('30 Jun ' . ((int) date('Y') + 4));

            $stuId = 0;
            if ($saveToDb && $rollNo !== '') {
                $cid = $courseIdMap[$cCode] ?? ($courseIdMap['BCA'] ?? null);
                $findStu->execute([$rollNo]);
                $exRow = $findStu->fetch();
                if ($exRow) {
                    $exId = (int) $exRow['id'];
                    $before = [
                        'roll_no' => (string) $exRow['roll_no'], 'full_name' => (string) $exRow['full_name'],
                        'email' => (string) $exRow['email'], 'phone' => (string) $exRow['phone'],
                        'course_id' => $exRow['course_id'] !== null ? (int) $exRow['course_id'] : null,
                        'semester' => (int) $exRow['semester'],
                    ];
                    $newPhone = $phone !== '' ? $phone : $before['phone'];
                    $newCid = $cid !== null ? $cid : $before['course_id'];
                    $updStu->execute([$fullName, $phone, $phone, $cid, $sem, $exId]);
                    $stuId = $exId;
                    $batchOps[] = [
                        'type' => 'update', 'student_id' => $exId, 'before' => $before,
                        'after' => ['roll_no' => $before['roll_no'], 'full_name' => $fullName, 'email' => $before['email'], 'phone' => $newPhone, 'course_id' => $newCid, 'semester' => $sem],
                    ];
                } else {
                    $safeEmail = $email !== '' ? $email : (strtolower(preg_replace('/[^a-z0-9]/i', '', $rollNo)) . '@riit.edu.in');
                    $admDt = date('Y-m-d');
                    try {
                        $insStu->execute([$rollNo, $fullName, $safeEmail, $phone, $cid, $sem, $admDt, 'Active']);
                        $stuId = (int) $pdo->lastInsertId();
                        $batchOps[] = [
                            'type' => 'insert', 'student_id' => $stuId, 'before' => null,
                            'after' => ['roll_no' => $rollNo, 'full_name' => $fullName, 'email' => $safeEmail, 'phone' => $phone, 'course_id' => $cid, 'semester' => $sem, 'admission_date' => $admDt],
                        ];
                    } catch (Throwable $e) {
                        $stuId = 0;
                    }
                }
                if ($stuId > 0) $dbSynced++;
            }

            // Inherit real photo if Roll No matches existing student!
            $photoUrl = '';
            foreach ($allCards as $ex) {
                if (strcasecmp($ex['roll_no'], $rollNo) === 0 || ($permReg !== '' && strcasecmp($ex['permanent_reg_no'], $permReg) === 0)) {
                    $photoUrl = $ex['photo_url'];
                    if ($permReg === '') $permReg = $ex['permanent_reg_no'];
                    break;
                }
            }
            $qrKey = $permReg !== '' ? $permReg : $rollNo;
            $qrUrl = ($qrKey !== '' && $rollNo !== '')
                ? ('qr.php?reg=' . urlencode($qrKey) . '&sig=' . urlencode(riit_slip_signature($qrKey, $rollNo)))
                : '';

            $previewCards[] = [
                'id' => $stuId, 'roll_no' => $rollNo, 'permanent_reg_no' => $permReg, 'full_name' => $fullName,
                'course_code' => $cCode, 'course_name' => $cCode === 'BBA' ? 'Bachelor of Business Administration' : 'Bachelor of Computer Applications',
                'semester' => $sem, 'guardian_name' => $parent, 'phone' => $phone, 'email' => $email,
                'dob' => $dob, 'blood_group' => $blood, 'address' => $addr, 'admission_date' => date('Y-m-d'),
                'valid_thru' => $validThru, 'photo_url' => $photoUrl, 'qr_url' => $qrUrl, 'source' => 'Excel',
            ];
        }
        if (!empty($batchOps)) {
            $pdo->exec("DELETE FROM id_card_batches WHERE state = 'undone'");
            $lbl = 'Bulk Excel Upload (' . count($batchOps) . ' row' . (count($batchOps) > 1 ? 's' : '') . ' @ ' . date('H:i') . ')';
            $pdo->prepare("INSERT INTO id_card_batches (batch_label, state, snapshot_json, created_by) VALUES (?, 'applied', ?, ?)")
                ->execute([$lbl, json_encode($batchOps, JSON_UNESCAPED_UNICODE), (string) ($user['full_name'] ?? $user['username'])]);
        }
        $allCards = riit_id_load_records($pdo);
        $cardById = [];
        foreach ($allCards as $c) { $cardById[$c['id']] = $c; }
        $totalStudents = count($allCards);
        $withPhoto = count(array_filter($allCards, static fn($c) => $c['photo_url'] !== ''));
        $withQr = count(array_filter($allCards, static fn($c) => $c['qr_url'] !== ''));
        $previewTitle = 'Bulk Excel Data ID Cards (' . count($previewCards) . ' Loaded' . ($dbSynced > 0 ? ", {$dbSynced} Synced to System DB" : '') . ')';
    }
} elseif (isset($_GET['single'])) {
    $sid = (int) $_GET['single'];
    if (isset($cardById[$sid])) {
        $previewCards[] = $cardById[$sid];
        $previewTitle = 'Single ID Card — ' . $cardById[$sid]['full_name'];
    }
}

$totalStudents = count($allCards);
$withPhoto = count(array_filter($allCards, static fn($c) => $c['photo_url'] !== ''));
$withQr = count(array_filter($allCards, static fn($c) => $c['qr_url'] !== ''));
$courses = $pdo->query("SELECT code FROM courses ORDER BY CASE UPPER(code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, code ASC")->fetchAll(PDO::FETCH_COLUMN);
$undoBatch = $canManage ? ($pdo->query("SELECT id, batch_label, created_at FROM id_card_batches WHERE state='applied' ORDER BY id DESC LIMIT 1")->fetch() ?: null) : null;
$redoBatch = $canManage ? ($pdo->query("SELECT id, batch_label, created_at FROM id_card_batches WHERE state='undone' ORDER BY id ASC LIMIT 1")->fetch() ?: null) : null;

riit_render_header(
    'Student Identity Card Management',
    'student_id_manage',
    $user,
    $canManage
        ? 'Excel-Style Single (Reg No) & Bulk (Upload Excel Data) Dual-Logo Student ID Cards'
        : 'Read-Only Student Identity Card Directory & Printable View'
);
?>
<style>
  .idm-wrap { display: flex; flex-direction: column; gap: 13px; }
  .idm-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
  .idm-kpi { background: #fff; border: 1px solid #e5e7eb; border-radius: 11px; padding: 11px 14px; }
  .idm-kpi-lbl { font-size: 0.7rem; color: #64748b; font-weight: 600; }
  .idm-kpi-val { font-size: 1.36rem; font-weight: 800; color: #0f172a; margin-top: 2px; }
  .idm-btn {
    height: 33px; padding: 0 13px; border-radius: 8px; border: 0; background: #205856; color: #fff;
    font-family: inherit; font-size: 0.76rem; font-weight: 700; cursor: pointer; text-decoration: none;
    display: inline-flex; align-items: center; gap: 5px;
  }
  .idm-btn:hover { background: #991b1b; }
  .idm-btn-out {
    height: 31px; padding: 0 11px; border-radius: 7px; border: 1px solid #cbd5e1; background: #fff;
    color: #334155; font-family: inherit; font-size: 0.74rem; font-weight: 600; cursor: pointer;
    text-decoration: none; display: inline-flex; align-items: center; gap: 5px;
  }
  .idm-btn-out:hover { border-color: #205856; color: #205856; background: #f4f8f7; }
  .idm-pill { display: inline-flex; padding: 2px 7px; border-radius: 999px; font-size: 0.65rem; font-weight: 700; }
  .idm-ok { background: #dcfce7; color: #166534; }
  .idm-warn { background: #fef3c7; color: #92400e; }

  .xl-win { border: 1.5px solid #9ca3af; border-radius: 8px; overflow: hidden; background: #fff; }
  .xl-bar { background: #205856; color: #fff; padding: 6px 12px; display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 0.78rem; font-weight: 700; }
  .xl-tools { background: #f3f4f6; border-bottom: 1px solid #cbd5e1; padding: 7px 10px; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  .xl-tools input, .xl-tools select { height: 29px; border: 1px solid #cbd5e1; border-radius: 4px; padding: 0 8px; font-size: 0.75rem; background: #fff; }
  .xl-fxbar { display: flex; border-bottom: 1px solid #cbd5e1; background: #fff; font-size: 0.72rem; }
  .xl-ref { width: 72px; border-right: 1px solid #cbd5e1; background: #f8fafc; font-weight: 700; display: flex; align-items: center; justify-content: center; }
  .xl-fx { width: 28px; border-right: 1px solid #cbd5e1; color: #205856; font-style: italic; font-weight: 800; display: flex; align-items: center; justify-content: center; }
  .xl-fv { flex: 1; padding: 4px 10px; font-family: Consolas, monospace; color: #334155; }
  .xl-sc { width: 100%; overflow-x: auto; max-height: 410px; overflow-y: auto; }
  table.xl-t { width: 100%; min-width: 960px; border-collapse: collapse; font-size: 0.73rem; }
  table.xl-t th, table.xl-t td { border: 1px solid #d0d7de; padding: 5px 6px; vertical-align: middle; }
  table.xl-t thead tr.ch th { background: #e5e7eb; font-size: 0.65rem; font-weight: 700; text-align: center; position: sticky; top: 0; z-index: 3; }
  table.xl-t thead tr.lh th { background: #f8fafc; font-size: 0.66rem; font-weight: 800; color: #163d3b; border-bottom: 2px solid #205856; text-align: center; position: sticky; top: 20px; z-index: 2; }
  table.xl-t td.rn { width: 30px; text-align: center; background: #e5e7eb; font-weight: 700; font-size: 0.66rem; color: #475569; }

  /* Dual-Logo Printable Official ID Card Grid (Single & Bulk) */
  .id-sheet { display: grid; grid-template-columns: repeat(auto-fill, minmax(310px, 1fr)); gap: 16px; justify-items: center; }
  .id-card {
    width: 318px; background: #fff; border: 2px solid #205856; border-radius: 14px;
    overflow: hidden; box-shadow: 0 10px 26px rgba(22, 61, 59, 0.12);
    display: flex; flex-direction: column; page-break-inside: avoid; break-inside: avoid;
    font-family: "Inter", Arial, sans-serif; color: #0f172a;
  }
  .id-head {
    background: #205856; color: #fff; padding: 10px 12px; border-bottom: 3px solid #163d3b;
    display: flex; align-items: center; justify-content: space-between; gap: 7px;
  }
  .id-logo { width: 38px; height: 38px; border-radius: 7px; background: #fff; padding: 2px; object-fit: contain; flex-shrink: 0; }
  .id-hmid { text-align: center; flex: 1; min-width: 0; }
  .id-hmid strong { display: block; font-size: 0.72rem; line-height: 1.18; }
  .id-hmid span { display: block; font-size: 0.56rem; opacity: 0.9; text-transform: uppercase; letter-spacing: 0.05em; margin-top: 2px; }
  .id-body { padding: 12px; display: flex; gap: 11px; align-items: flex-start; }
  .id-photo {
    width: 78px; height: 94px; border: 1.8px solid #205856; border-radius: 8px; overflow: hidden;
    background: #f0f7f6; display: flex; align-items: center; justify-content: center;
    font-size: 1.6rem; font-weight: 800; color: #205856; flex-shrink: 0;
  }
  .id-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .id-info { flex: 1; min-width: 0; font-size: 0.68rem; line-height: 1.48; }
  .id-name { font-size: 0.9rem; font-weight: 800; color: #163d3b; margin-bottom: 3px; line-height: 1.2; }
  .id-meta-row b { color: #163d3b; }
  .id-foot {
    border-top: 1px dashed #cddbd9; padding: 8px 12px; background: #f4f8f7;
    display: flex; align-items: center; justify-content: space-between; gap: 8px;
  }
  .id-qr { width: 54px; height: 54px; border: 1px solid #cbd5e1; border-radius: 5px; background: #fff; padding: 2px; flex-shrink: 0; }
  .id-qr img { width: 100%; height: 100%; object-fit: contain; display: block; }
  .id-sign { text-align: right; font-size: 0.6rem; color: #475569; }
  .id-sign strong { display: block; color: #163d3b; font-size: 0.65rem; border-top: 1px solid #64748b; padding-top: 2px; margin-top: 14px; }
  .id-strip { background: #163d3b; color: #fff; font-size: 0.57rem; padding: 4px 10px; text-align: center; }

  /* Two-Panel Control Row (Single Auto-Fetch + Bulk Excel Import) */
  .idm-ctrl-grid { display: grid; grid-template-columns: 1fr 1.25fr; gap: 12px; }
  .idm-box { background: #fff; border: 1.5px solid #e5e7eb; border-radius: 10px; overflow: hidden; }
  .idm-box-h { background: #f8fafc; border-bottom: 1px solid #cbd5e1; padding: 7px 12px; font-size: 0.77rem; font-weight: 800; color: #205856; }
  .idm-box-b { padding: 11px 12px; display: flex; flex-direction: column; gap: 8px; font-size: 0.75rem; }

  @media (max-width: 900px) { .idm-kpis { grid-template-columns: repeat(2, 1fr); } .idm-ctrl-grid { grid-template-columns: 1fr; } }
  @page { size: A4 portrait; margin: 8mm; }
  @media print {
    html, body { display: block !important; width: 100% !important; height: auto !important; margin: 0 !important; padding: 0 !important; background: #fff !important; overflow: visible !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .sidebar, .topbar, .app-footer, .no-print, .flash, .overlay, .nav-toggle { display: none !important; }
    .app-shell, .main-area, .content, .idm-wrap { display: block !important; width: 100% !important; margin: 0 !important; padding: 0 !important; border: 0 !important; box-shadow: none !important; background: #fff !important; }
    .id-sheet { display: grid !important; grid-template-columns: 1fr 1fr !important; gap: 12px !important; }
    .id-card { width: 100% !important; max-width: 340px !important; box-shadow: none !important; page-break-inside: avoid !important; break-inside: avoid !important; }
  }
</style>

<div class="idm-wrap">
  <?php if (!empty($previewCards)): ?>
    <div class="no-print" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;background:#f4f8f7;border:1.5px solid #205856;border-radius:10px;padding:10px 14px;">
      <strong style="color:#163d3b;font-size:0.9rem;">&#128179; <?= e($previewTitle) ?></strong>
      <div style="display:flex;gap:8px;">
        <a href="student_id_manage.php" class="idm-btn-out">&larr; Back to Directory</a>
        <button type="button" onclick="window.print();" class="idm-btn">&#128424; Print / Save ID Cards PDF</button>
      </div>
    </div>

    <section class="id-sheet" aria-label="Printable Student ID Cards">
      <?php foreach ($previewCards as $c): ?>
        <article class="id-card">
          <header class="id-head">
            <?= riit_knu_logo_markup('id-logo') ?>
            <div class="id-hmid">
              <strong><?= e($collegeName) ?></strong>
              <span>Affiliated to <?= e($affiliatedUniv) ?></span>
            </div>
            <?= riit_logo_markup('id-logo') ?>
          </header>
          <div class="id-body">
            <div class="id-photo">
              <?php if ($c['photo_url'] !== ''): ?>
                <img src="<?= e($c['photo_url']) ?>" alt="Photo">
              <?php else: ?>
                <?= e(strtoupper(substr($c['full_name'], 0, 1))) ?>
              <?php endif; ?>
            </div>
            <div class="id-info">
              <div class="id-name"><?= e($c['full_name']) ?></div>
              <div class="id-meta-row"><b>Roll No:</b> <?= e($c['roll_no']) ?></div>
              <?php if ($c['permanent_reg_no'] !== ''): ?><div class="id-meta-row"><b>Reg No:</b> <?= e($c['permanent_reg_no']) ?></div><?php endif; ?>
              <div class="id-meta-row"><b>Course:</b> <?= e($c['course_code']) ?> &bull; Sem <?= e((string) $c['semester']) ?></div>
              <?php if ($c['guardian_name'] !== ''): ?><div class="id-meta-row"><b>Parent:</b> <?= e($c['guardian_name']) ?></div><?php endif; ?>
              <?php if ($c['dob'] !== ''): ?><div class="id-meta-row"><b>DOB:</b> <?= e($c['dob']) ?></div><?php endif; ?>
              <?php if ($c['blood_group'] !== ''): ?><div class="id-meta-row"><b>Blood:</b> <?= e($c['blood_group']) ?></div><?php endif; ?>
              <?php if ($c['phone'] !== ''): ?><div class="id-meta-row"><b>Phone:</b> <?= e($c['phone']) ?></div><?php endif; ?>
              <div class="id-meta-row"><b>Valid Thru:</b> <?= e($c['valid_thru']) ?></div>
            </div>
          </div>
          <footer class="id-foot">
            <div class="id-qr">
              <?php if ($c['qr_url'] !== ''): ?><img src="<?= e($c['qr_url']) ?>" alt="QR"><?php endif; ?>
            </div>
            <div class="id-sign">
              <div><?= e($collegeShort) ?> Official ID Card</div>
              <strong><?= e($principalName) ?> / Principal</strong>
            </div>
          </footer>
          <div class="id-strip"><?= e($collegeAddress) ?> &bull; <?= e($collegePhone) ?></div>
        </article>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>

  <?php if ($canManage): ?>
  <!-- DB-Backed Undo / Redo Batch Control Bar (Reverts/Re-applies applied Bulk Excel Uploads!) -->
  <section class="no-print" style="background:#f4f8f7;border:1.5px solid #dce6e5;border-left:4px solid #205856;border-radius:10px;padding:9px 14px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;font-size:0.77rem;">
    <div>
      <strong style="color:#205856;">&#8634; Undo / Redo History (Database Safe):</strong>
      <?php if ($undoBatch): ?>
        Last applied: <b><?= e((string) $undoBatch['batch_label']) ?></b>
      <?php elseif ($redoBatch): ?>
        Ready to redo: <b><?= e((string) $redoBatch['batch_label']) ?></b>
      <?php else: ?>
        <span style="color:#64748b;">Every Bulk Excel Upload automatically saves a rollback snapshot so you can revert to the previous DB state anytime.</span>
      <?php endif; ?>
    </div>
    <div style="display:flex;gap:7px;flex-wrap:wrap;">
      <form method="post" action="student_id_manage.php" style="display:inline;" onsubmit="return confirm('Revert last Bulk Excel Upload and restore the previous database state?');">
        <?= riit_csrf_field() ?><input type="hidden" name="id_mode" value="undo_batch">
        <button type="submit" class="idm-btn-out" style="height:29px;font-size:0.73rem;<?= $undoBatch ? 'color:#b91c1c;border-color:#8ec7c0;' : 'opacity:0.45;' ?>" <?= $undoBatch ? '' : 'disabled' ?>>&#8630; Undo Last Bulk Apply</button>
      </form>
      <form method="post" action="student_id_manage.php" style="display:inline;">
        <?= riit_csrf_field() ?><input type="hidden" name="id_mode" value="redo_batch">
        <button type="submit" class="idm-btn-out" style="height:29px;font-size:0.73rem;<?= $redoBatch ? 'color:#15803d;border-color:#86efac;' : 'opacity:0.45;' ?>" <?= $redoBatch ? '' : 'disabled' ?>>&#8631; Redo Last Undone</button>
      </form>
      <button type="button" id="idmUiUndo" class="idm-btn-out" style="height:29px;font-size:0.72rem;" title="Undo selection/paste (Ctrl+Z)" disabled>&#8630; Selection Undo</button>
      <button type="button" id="idmUiRedo" class="idm-btn-out" style="height:29px;font-size:0.72rem;" title="Redo selection/paste (Ctrl+Y)" disabled>&#8631; Selection Redo</button>
    </div>
  </section>
  <?php endif; ?>

  <section class="idm-kpis no-print">
    <article class="idm-kpi"><div class="idm-kpi-lbl">Total Active Students</div><div class="idm-kpi-val"><?= e((string) $totalStudents) ?></div></article>
    <article class="idm-kpi"><div class="idm-kpi-lbl">Photos Ready</div><div class="idm-kpi-val" style="color:#15803d;"><?= e((string) $withPhoto) ?></div></article>
    <article class="idm-kpi"><div class="idm-kpi-lbl">QR Verified</div><div class="idm-kpi-val" style="color:#1e40af;"><?= e((string) $withQr) ?></div></article>
    <article class="idm-kpi"><div class="idm-kpi-lbl">Excel Export / Bulk</div><div class="idm-kpi-val" style="font-size:0.95rem;margin-top:6px;"><a href="student_id_manage.php?export=csv" class="idm-btn-out" style="height:28px;">&#8681; Export Excel CSV</a></div></article>
  </section>

  <!-- Single Auto-Fetch + Bulk Excel CSV Import Controls -->
  <section class="idm-ctrl-grid no-print">
    <div class="idm-box">
      <div class="idm-box-h">&#128269; Single Student ID Card (Auto-Fetch by Reg No)</div>
      <div class="idm-box-b">
        <div style="display:flex;gap:7px;">
          <input id="idLookupIn" type="text" placeholder="Enter Reg No or Roll No..." style="flex:1;height:32px;border:1.5px solid #cddbd9;border-radius:6px;padding:0 10px;font-size:0.79rem;">
          <button type="button" id="idLookupBtn" class="idm-btn" style="height:32px;">Generate</button>
        </div>
        <div id="idLookupRes" style="font-size:0.74rem;color:#64748b;">Enter a Registration No (e.g. <code>RIIT/REG/2026/00001</code>) or Roll No to open a single dual-logo printable ID card instantly.</div>
      </div>
    </div>

    <?php if ($canManage): ?>
    <div class="idm-box">
      <div class="idm-box-h">&#128202; Upload Excel Data (Bulk ID Cards &amp; System Import)</div>
      <form method="post" action="student_id_manage.php" enctype="multipart/form-data" class="idm-box-b">
        <?= riit_csrf_field() ?>
        <input type="hidden" name="id_mode" value="csv_bulk">
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
          <input type="file" name="excel_csv" accept=".csv,.tsv,.txt" style="flex:1;font-size:0.72rem;">
          <a href="student_id_manage.php?export=template" class="idm-btn-out" style="height:28px;font-size:0.7rem;">&#8681; Sample CSV</a>
        </div>
        <textarea name="excel_paste" rows="2" placeholder="Or paste Excel rows here (Roll No, Reg No, Full Name, Course, Sem, Parent, Phone, Email, DOB, Blood, Address, Valid Thru)" style="width:100%;border:1px solid #cbd5e1;border-radius:6px;padding:5px 8px;font-size:0.71rem;font-family:Consolas,monospace;"></textarea>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;">
          <label style="font-size:0.7rem;color:#334155;font-weight:600;display:inline-flex;align-items:center;gap:5px;">
            <input type="checkbox" name="sync_to_db" value="1" checked> Save / sync rows into System DB
          </label>
          <button type="submit" class="idm-btn" style="height:30px;font-size:0.74rem;">&#8679; Upload Excel Data &amp; Generate Bulk Cards</button>
        </div>
      </form>
    </div>
    <?php endif; ?>
  </section>

  <!-- Excel-Style Student Directory for Single & Bulk Selection -->
  <form method="post" action="student_id_manage.php" id="bulkForm" class="no-print">
    <?= riit_csrf_field() ?>
    <input type="hidden" name="id_mode" id="bulkModeIn" value="bulk_selected">
    <input type="hidden" name="filter_course" id="fltCourseH" value="">
    <input type="hidden" name="filter_sem" id="fltSemH" value="0">

    <section class="xl-win">
      <div class="xl-bar">
        <span>&#128179; Student ID Card Master Sheet (Single &amp; Bulk Selection)</span>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
          <button type="submit" class="idm-btn-out" style="height:26px;font-size:0.7rem;" onclick="document.getElementById('bulkModeIn').value='bulk_selected';">&#128424; Generate Selected (Bulk)</button>
          <button type="submit" class="idm-btn" style="height:26px;font-size:0.7rem;background:#163d3b;" onclick="document.getElementById('bulkModeIn').value='bulk_all';">&#9889; Generate All Filtered</button>
        </div>
      </div>

      <div class="xl-tools">
        <input type="text" id="idmSearch" placeholder="Search Name / Roll / Reg No..." style="flex:1;min-width:200px;">
        <select id="idmCourse">
          <option value="">All Courses</option>
          <?php foreach ($courses as $cc): ?><option value="<?= e(strtoupper((string) $cc)) ?>"><?= e($cc) ?></option><?php endforeach; ?>
        </select>
        <select id="idmSem">
          <option value="">All Semesters</option>
          <?php for ($s = 1; $s <= 8; $s++): ?><option value="<?= e((string) $s) ?>">Sem <?= e((string) $s) ?></option><?php endfor; ?>
        </select>
      </div>

      <div class="xl-fxbar">
        <div class="xl-ref">A1:I<?= e((string) max(2, $totalStudents + 1)) ?></div>
        <div class="xl-fx">fx</div>
        <div class="xl-fv" id="idmFx">=COUNTA(C2:C<?= e((string) max(2, $totalStudents + 1)) ?>) &rarr; <?= e((string) $totalStudents) ?> student(s) ready for Single / Bulk ID Card generation</div>
      </div>

      <div class="xl-sc">
        <table class="xl-t">
          <thead>
            <tr class="ch"><th class="rn"></th><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th><th>G</th><th>H</th><th>I</th></tr>
            <tr class="lh"><th class="rn">1</th><th><input type="checkbox" id="idmSelAll" title="Select all visible"></th><th>Roll No</th><th>Reg No</th><th>Student Name</th><th>Course / Sem</th><th>Photo</th><th>QR</th><th>Valid Thru</th><th>Single Card</th></tr>
          </thead>
          <tbody>
            <?php if (empty($allCards)): ?>
              <tr><td class="rn">2</td><td colspan="9" style="text-align:center;padding:22px;color:#64748b;">No active students found.</td></tr>
            <?php else: ?>
              <?php $rn = 2; foreach ($allCards as $c):
                $blob = strtolower($c['roll_no'] . ' ' . $c['permanent_reg_no'] . ' ' . $c['full_name'] . ' ' . $c['course_code']);
              ?>
                <tr class="js-idm-row"
                    data-search="<?= e($blob) ?>"
                    data-course="<?= e($c['course_code']) ?>"
                    data-sem="<?= e((string) $c['semester']) ?>">
                  <td class="rn"><?= e((string) $rn++) ?></td>
                  <td style="text-align:center;"><input type="checkbox" class="js-idm-chk" name="card_ids[]" value="<?= e((string) $c['id']) ?>"></td>
                  <td style="white-space:nowrap;"><strong><?= e($c['roll_no']) ?></strong></td>
                  <td style="white-space:nowrap;font-size:0.68rem;"><?= e($c['permanent_reg_no'] ?: '—') ?></td>
                  <td><strong><?= e($c['full_name']) ?></strong></td>
                  <td style="text-align:center;"><?= e($c['course_code']) ?> &bull; Sem <?= e((string) $c['semester']) ?></td>
                  <td style="text-align:center;"><span class="idm-pill <?= $c['photo_url'] !== '' ? 'idm-ok' : 'idm-warn' ?>"><?= $c['photo_url'] !== '' ? 'Ready' : 'Initial' ?></span></td>
                  <td style="text-align:center;"><span class="idm-pill <?= $c['qr_url'] !== '' ? 'idm-ok' : 'idm-warn' ?>"><?= $c['qr_url'] !== '' ? 'Ready' : '—' ?></span></td>
                  <td style="text-align:center;"><?= e($c['valid_thru']) ?></td>
                  <td style="text-align:center;"><a href="student_id_manage.php?single=<?= e((string) $c['id']) ?>" class="idm-btn-out" style="height:24px;padding:0 8px;font-size:0.67rem;">View Card</a></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </form>
</div>

<script>
(function () {
  var q = document.getElementById('idmSearch'), c = document.getElementById('idmCourse'), s = document.getElementById('idmSem');
  var selAll = document.getElementById('idmSelAll');
  function filter() {
    var qv = (q.value || '').trim().toLowerCase(), cv = c.value, sv = s.value, vis = 0;
    document.getElementById('fltCourseH').value = cv;
    document.getElementById('fltSemH').value = sv || '0';
    document.querySelectorAll('.js-idm-row').forEach(function (tr) {
      var ok = (!qv || (tr.getAttribute('data-search') || '').indexOf(qv) !== -1)
            && (!cv || tr.getAttribute('data-course') === cv)
            && (!sv || tr.getAttribute('data-sem') === sv);
      tr.style.display = ok ? '' : 'none';
      if (ok) vis++;
    });
    document.getElementById('idmFx').textContent = '=COUNTA(C2:C' + (vis + 1) + ') → ' + vis + ' matching student(s)';
  }
  [q, c, s].forEach(function (el) { if (el) el.addEventListener(el.tagName === 'INPUT' ? 'input' : 'change', filter); });
  if (selAll) selAll.addEventListener('change', function () {
    document.querySelectorAll('.js-idm-row').forEach(function (tr) {
      if (tr.style.display === 'none') return;
      var cb = tr.querySelector('.js-idm-chk'); if (cb) cb.checked = selAll.checked;
    });
  });

  // Single Auto-Fetch by Reg No
  var lIn = document.getElementById('idLookupIn'), lBtn = document.getElementById('idLookupBtn'), lRes = document.getElementById('idLookupRes');
  function doLookup() {
    var v = (lIn.value || '').trim();
    if (!v) { lRes.textContent = 'Enter a Reg No or Roll No first.'; lRes.style.color = '#b91c1c'; return; }
    lRes.textContent = 'Searching...';
    fetch('student_id_manage.php?action=lookup&reg=' + encodeURIComponent(v), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) { lRes.textContent = (d && d.error) || 'Not found'; lRes.style.color = '#b91c1c'; return; }
        location.href = 'student_id_manage.php?single=' + encodeURIComponent(String(d.card.id));
      });
  }
  if (lBtn) lBtn.addEventListener('click', doLookup);
  if (lIn) lIn.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); doLookup(); } });

  // Client-side Excel Undo/Redo (Ctrl+Z / Ctrl+Y) for checkboxes & Excel paste box
  var uiUndoBtn = document.getElementById('idmUiUndo'), uiRedoBtn = document.getElementById('idmUiRedo');
  var pasteEl = document.querySelector('textarea[name="excel_paste"]');
  var uStack = [], rStack = [], applying = false;
  function snap() {
    var chks = [];
    document.querySelectorAll('.js-idm-chk').forEach(function (cb) { if (cb.checked) chks.push(cb.value); });
    return JSON.stringify({ paste: pasteEl ? pasteEl.value : '', chks: chks });
  }
  function applySnap(s) {
    applying = true;
    var o = JSON.parse(s || '{}');
    if (pasteEl) pasteEl.value = o.paste || '';
    var set = {}; (o.chks || []).forEach(function (v) { set[v] = true; });
    document.querySelectorAll('.js-idm-chk').forEach(function (cb) { cb.checked = !!set[cb.value]; });
    applying = false; syncBtns();
  }
  function syncBtns() {
    if (uiUndoBtn) uiUndoBtn.disabled = uStack.length <= 1;
    if (uiRedoBtn) uiRedoBtn.disabled = rStack.length === 0;
  }
  function pushSnap() {
    if (applying) return;
    var cur = snap();
    if (uStack.length && uStack[uStack.length - 1] === cur) return;
    uStack.push(cur); if (uStack.length > 40) uStack.shift(); rStack = []; syncBtns();
  }
  function doUndo() { if (uStack.length <= 1) return; rStack.push(uStack.pop()); applySnap(uStack[uStack.length - 1]); }
  function doRedo() { if (!rStack.length) return; var n = rStack.pop(); uStack.push(n); applySnap(n); }
  pushSnap();
  if (pasteEl) pasteEl.addEventListener('input', pushSnap);
  document.querySelectorAll('.js-idm-chk').forEach(function (cb) { cb.addEventListener('change', pushSnap); });
  if (selAll) selAll.addEventListener('change', function () { setTimeout(pushSnap, 0); });
  if (uiUndoBtn) uiUndoBtn.addEventListener('click', doUndo);
  if (uiRedoBtn) uiRedoBtn.addEventListener('click', doRedo);
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z' && !e.shiftKey && document.activeElement !== pasteEl) { e.preventDefault(); doUndo(); }
    else if ((e.ctrlKey || e.metaKey) && (e.key.toLowerCase() === 'y' || (e.shiftKey && e.key.toLowerCase() === 'z')) && document.activeElement !== pasteEl) { e.preventDefault(); doRedo(); }
  });
})();
</script>
<?php
riit_render_footer();
