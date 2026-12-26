<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/attendance_helper.php';
require_once __DIR__ . '/includes/layout.php';

// STRICT TEACHER-ONLY MODULE: inaccessible to Students, Guardians, Admins, and Principals
$user = riit_require_auth();
if (!riit_is_teacher($user)) {
    riit_flash('error', 'Access restricted: the Attendance Sheet is exclusive to the Teacher Dashboard.');
    riit_redirect('dashboard.php');
}

$pdo = riit_db();

// Teacher AJAX Auto-Lookup Endpoint (exact marksheet.php logic — returns Photo + QR + Attendance Summary + Current Week!)
if (isset($_GET['action']) && $_GET['action'] === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string) ($_GET['reg'] ?? ''));
    if ($q === '') {
        echo json_encode(['ok' => false, 'error' => 'Please enter a Registration No or Roll No.']);
        exit;
    }
    $regStmt = $pdo->prepare(
        'SELECT r.*, c.code AS course_code
         FROM student_registrations r
         LEFT JOIN courses c ON c.id = r.course_id
         WHERE LOWER(r.permanent_reg_no) = LOWER(:q) OR LOWER(r.roll_no) = LOWER(:q)
         LIMIT 1'
    );
    $regStmt->execute([':q' => $q]);
    $reg = $regStmt->fetch() ?: null;

    $stu = null;
    $rollSearch = $reg ? (string) $reg['roll_no'] : $q;
    $stStmt = $pdo->prepare('SELECT s.*, c.code AS course_code FROM students s LEFT JOIN courses c ON c.id = s.course_id WHERE LOWER(s.roll_no) = LOWER(?) LIMIT 1');
    $stStmt->execute([$rollSearch]);
    $stu = $stStmt->fetch() ?: null;

    if (!$reg && !$stu) {
        echo json_encode(['ok' => false, 'error' => 'No student found for "' . $q . '".']);
        exit;
    }

    $photoUrl = '';
    $photoFallback = '';
    $parentName = '';
    $permReg = '';
    $regStatus = 'Enrolled';
    if ($reg) {
        $det = json_decode((string) ($reg['details_json'] ?? '{}'), true);
        if (!is_array($det)) $det = [];
        $docs = json_decode((string) ($reg['documents_json'] ?? '{}'), true);
        if (is_array($docs) && !empty($docs['profile_photo']['path'])) {
            $photoUrl = 'view_upload.php?type=doc&field=profile_photo&reg_id=' . (int) $reg['id'];
        }
        $parentName = !empty($det['father_name']) ? (string) $det['father_name'] : (string) ($reg['guardian_name'] ?? '');
        $permReg = trim((string) ($reg['permanent_reg_no'] ?? ''));
        $regStatus = (string) ($reg['reg_status'] ?? 'Verified');
    }
    if ($stu && !empty($stu['profile_photo'])) {
        $photoFallback = 'view_upload.php?type=student_photo&sid=' . (int) $stu['id'];
        if ($photoUrl === '') {
            $photoUrl = $photoFallback;
            $photoFallback = '';
        }
    }

    $rollNo = $stu ? trim((string) $stu['roll_no']) : trim((string) $reg['roll_no']);
    $stuName = $stu ? (string) $stu['full_name'] : (string) $reg['full_name'];
    $courseCode = $stu ? (string) ($stu['course_code'] ?? 'BCA') : (string) ($reg['course_code'] ?? 'BCA');
    $semester = $stu ? (int) ($stu['semester'] ?? 1) : (int) ($reg['semester'] ?? 1);
    $qrKey = $permReg !== '' ? $permReg : $rollNo;
    $qrUrl = ($qrKey !== '' && $rollNo !== '')
        ? ('qr.php?reg=' . urlencode($qrKey) . '&sig=' . urlencode(riit_slip_signature($qrKey, $rollNo)))
        : '';

    $sum = ['total' => 0, 'present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'percentage' => 0.0];
    $yearPct = 0.0;
    $weekDays = riit_week_bounds(date('Y-m-d'))['days'];
    $weekMap = [];
    if ($stu) {
        $fullSum = riit_student_attendance_summary($pdo, (int) $stu['id']);
        $sum = $fullSum['totals'];
        $yrCur = date('Y'); $yt = 0; $yc = 0.0;
        $byDate = [];
        foreach ($fullSum['records'] as $ar) {
            $d = (string) $ar['attendance_date'];
            $byDate[$d] = (string) $ar['status'];
            if (substr($d, 0, 4) === $yrCur) {
                $yt++; $yc += riit_attendance_weight((string) $ar['status']);
            }
        }
        $yearPct = $yt > 0 ? round(($yc / $yt) * 100, 1) : 0.0;
        foreach ($weekDays as $wd) {
            $weekMap[] = [
                'date' => $wd['date'],
                'short' => date('D', strtotime($wd['date'])),
                'label' => date('d M', strtotime($wd['date'])),
                'is_sunday' => $wd['is_sunday'],
                'status' => $byDate[$wd['date']] ?? '',
            ];
        }
    }

    echo json_encode([
        'ok' => true,
        'student_id' => $stu ? (int) $stu['id'] : 0,
        'student_name' => $stuName,
        'parent_name' => $parentName,
        'roll_no' => $rollNo,
        'permanent_reg_no' => $permReg,
        'course_code' => $courseCode,
        'semester' => $semester,
        'reg_status' => $regStatus,
        'photo_url' => $photoUrl,
        'photo_fallback' => $photoFallback,
        'qr_url' => $qrUrl,
        'totals' => $sum,
        'year_pct' => $yearPct,
        'today_date' => date('Y-m-d'),
        'week' => $weekMap,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$courses = $pdo->query("SELECT id, code, name FROM courses ORDER BY CASE UPPER(code) WHEN 'BCA' THEN 1 WHEN 'BBA' THEN 2 ELSE 3 END, code ASC")->fetchAll();

$monthNames = [
    1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April',
    5 => 'May', 6 => 'June', 7 => 'July', 8 => 'August',
    9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
];

$view = (string) ($_GET['view'] ?? $_POST['view'] ?? 'week');
if (!in_array($view, ['week', 'month', 'year'], true)) {
    $view = 'week';
}

$selectedCourse = (int) ($_GET['course_id'] ?? $_POST['course_id'] ?? 0);
$monthNum = max(1, min(12, (int) ($_GET['month'] ?? $_POST['month'] ?? date('n'))));
$yearNum = max(2024, min(2035, (int) ($_GET['year'] ?? $_POST['year'] ?? date('Y'))));
$monthYear = sprintf('%04d-%02d', $yearNum, $monthNum);
$daysInMonth = (int) date('t', strtotime($monthYear . '-01'));
$monthStart = $monthYear . '-01';
$monthEnd = sprintf('%04d-%02d-%02d', $yearNum, $monthNum, $daysInMonth);
$monthLabel = $monthNames[$monthNum];
$sheetKey = $selectedCourse . '|' . $monthYear;

// Build Monday–Sunday weeks covering the selected Month & Year
$weeksInMonth = [];
$cursorTs = strtotime(riit_week_bounds($monthStart)['start']);
$wIdx = 1;
while (date('Y-m-d', $cursorTs) <= $monthEnd) {
    $wb = riit_week_bounds(date('Y-m-d', $cursorTs));
    $weeksInMonth[$wIdx] = [
        'num' => $wIdx,
        'start' => $wb['start'],
        'end' => $wb['end'],
        'days' => $wb['days'],
        'label' => 'Week ' . $wIdx . ' (' . date('d M', strtotime($wb['start'])) . ' – ' . date('d M Y', strtotime($wb['end'])) . ')',
        'short_label' => 'W' . $wIdx . ': ' . date('d M', strtotime($wb['start'])) . '–' . date('d M', strtotime($wb['end'])),
    ];
    $cursorTs = strtotime('+7 days', $cursorTs);
    $wIdx++;
}

$selectedWeekNum = (int) ($_GET['week_num'] ?? $_POST['week_num'] ?? 0);
if ($selectedWeekNum < 1 || !isset($weeksInMonth[$selectedWeekNum])) {
    $today = date('Y-m-d');
    $selectedWeekNum = 1;
    foreach ($weeksInMonth as $num => $wkObj) {
        if ($today >= $wkObj['start'] && $today <= $wkObj['end']) {
            $selectedWeekNum = $num;
            break;
        }
    }
}
$activeWeek = $weeksInMonth[$selectedWeekNum];

$rangeStart = $view === 'week' ? $activeWeek['start'] : $monthStart;
$rangeEnd = $view === 'week' ? $activeWeek['end'] : $monthEnd;

// Build columns
$columns = [];
if ($view === 'week') {
    foreach ($activeWeek['days'] as $d) {
        $columns[] = [
            'date' => $d['date'],
            'day_name' => date('l', strtotime($d['date'])),
            'short' => date('D', strtotime($d['date'])),
            'num' => date('d M', strtotime($d['date'])),
            'is_sunday' => $d['is_sunday'],
            'in_month' => substr($d['date'], 0, 7) === $monthYear,
        ];
    }
} else {
    for ($day = 1; $day <= $daysInMonth; $day++) {
        $dStr = sprintf('%04d-%02d-%02d', $yearNum, $monthNum, $day);
        $columns[] = [
            'date' => $dStr,
            'day_name' => date('D', strtotime($dStr)),
            'short' => date('D', strtotime($dStr))[0],
            'num' => (string) $day,
            'is_sunday' => (int) date('N', strtotime($dStr)) === 7,
            'in_month' => true,
        ];
    }
}

$backQs = http_build_query([
    'view' => $view,
    'course_id' => $selectedCourse,
    'month' => $monthNum,
    'year' => $yearNum,
    'week_num' => $selectedWeekNum,
]);

// CSV Export (download only — NO upload/import)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $params = [];
    $sql = "SELECT s.id, s.roll_no, s.full_name, c.code AS course_code
            FROM students s LEFT JOIN courses c ON c.id = s.course_id
            WHERE s.status = 'Active'";
    if ($selectedCourse > 0) {
        $sql .= ' AND s.course_id = :cid';
        $params[':cid'] = $selectedCourse;
    }
    $sql .= ' ORDER BY s.roll_no ASC';
    $stStmt = $pdo->prepare($sql);
    $stStmt->execute($params);
    $stuList = $stStmt->fetchAll();

    $attMap = [];
    if ($view === 'year') {
        $yStmt = $pdo->prepare('SELECT student_id, attendance_date, status FROM attendance WHERE attendance_date BETWEEN ? AND ?');
        $yStmt->execute([$yearNum . '-01-01', $yearNum . '-12-31']);
        foreach ($yStmt->fetchAll() as $ar) {
            $mKey = (int) substr((string) $ar['attendance_date'], 5, 2);
            $attMap[(int) $ar['student_id']][$mKey][] = (string) $ar['status'];
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="RIIT_Attendance_Year_' . $yearNum . '.csv"');
        $out = fopen('php://output', 'w');
        $hdr = ['S No', 'Roll No', 'Student Name', 'Course', 'Year'];
        for ($m = 1; $m <= 12; $m++) $hdr[] = substr($monthNames[$m], 0, 3) . ' %';
        array_push($hdr, 'Present', 'Late', 'Half Day', 'Absent', 'Total Days', 'Yearly %');
        fputcsv($out, $hdr);
        foreach ($stuList as $idx => $s) {
            $sid = (int) $s['id'];
            $row = [$idx + 1, $s['roll_no'], $s['full_name'], $s['course_code'] ?? 'N/A', $yearNum];
            $p = $l = $h = $a = $tot = 0; $cr = 0.0;
            for ($m = 1; $m <= 12; $m++) {
                $list = $attMap[$sid][$m] ?? [];
                $mt = count($list); $mc = 0.0;
                foreach ($list as $st) {
                    $mc += riit_attendance_weight($st); $cr += riit_attendance_weight($st); $tot++;
                    if ($st === 'Present') $p++; elseif ($st === 'Late') $l++; elseif ($st === 'Half Day') $h++; else $a++;
                }
                $row[] = $mt > 0 ? round(($mc / $mt) * 100, 1) . '%' : '-';
            }
            array_push($row, $p, $l, $h, $a, $tot, ($tot > 0 ? round(($cr / $tot) * 100, 1) . '%' : '0%'));
            fputcsv($out, $row);
        }
        fclose($out);
        exit;
    }

    $aStmt = $pdo->prepare('SELECT student_id, attendance_date, status FROM attendance WHERE attendance_date BETWEEN ? AND ?');
    $aStmt->execute([$rangeStart, $rangeEnd]);
    foreach ($aStmt->fetchAll() as $ar) {
        $attMap[(int) $ar['student_id']][(string) $ar['attendance_date']] = (string) $ar['status'];
    }

    $fname = $view === 'week' ? "RIIT_Attendance_{$monthYear}_W{$selectedWeekNum}.csv" : "RIIT_Attendance_{$monthYear}.csv";
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    $out = fopen('php://output', 'w');
    $header = ['S No', 'Roll No', 'Student Name', 'Class', 'Month', 'Year'];
    foreach ($columns as $col) {
        $header[] = $view === 'week' ? ($col['short'] . ' ' . $col['num']) : $col['date'];
    }
    array_push($header, 'Present', 'Late', 'Half Day', 'Absent', 'Total Present', 'Attendance %');
    fputcsv($out, $header);
    foreach ($stuList as $idx => $s) {
        $sid = (int) $s['id'];
        $row = [$idx + 1, $s['roll_no'], $s['full_name'], $s['course_code'] ?? 'N/A', $monthLabel, $yearNum];
        $p = $l = $h = $a = $tot = 0;
        $credits = 0.0;
        foreach ($columns as $col) {
            $st = $attMap[$sid][$col['date']] ?? '';
            $row[] = $st !== '' ? riit_attendance_status_meta($st)['code'] : '';
            if ($st !== '') {
                $tot++;
                $credits += riit_attendance_weight($st);
                if ($st === 'Present') {
                    $p++;
                } elseif ($st === 'Late') {
                    $l++;
                } elseif ($st === 'Half Day') {
                    $h++;
                } else {
                    $a++;
                }
            }
        }
        array_push($row, $p, $l, $h, $a, $credits, ($tot > 0 ? round(($credits / $tot) * 100, 1) . '%' : '0%'));
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

// POST: save sheet meta + matrix
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token mismatch. Please try again.');
        riit_redirect('attendance_sheet.php?' . $backQs);
    }

    // Quick Attendance Entry by Registration No (Marksheet-style live sync to Student & Guardian Dashboards!)
    if ((string) ($_POST['form_action'] ?? '') === 'quick_attendance') {
        $sid = (int) ($_POST['quick_student_id'] ?? 0);
        $stQ = $pdo->prepare('SELECT id, full_name, roll_no, course_id FROM students WHERE id = ? LIMIT 1');
        $stQ->execute([$sid]);
        $stu = $stQ->fetch();
        if (!$stu) {
            riit_flash('error', 'Student not found in active roster. Please Auto-Fetch by Registration No first.');
            riit_redirect('attendance_sheet.php?' . $backQs);
        }
        $upsert = $pdo->prepare(
            'INSERT INTO attendance (student_id, course_id, attendance_date, status, marked_by)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(student_id, attendance_date)
             DO UPDATE SET status = excluded.status, course_id = excluded.course_id, marked_by = excluded.marked_by'
        );
        $saved = 0;
        $cid = $stu['course_id'] ?: null;
        $singleDate = trim((string) ($_POST['quick_date'] ?? ''));
        $singleStat = trim((string) ($_POST['quick_status'] ?? ''));
        if ($singleDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $singleDate) && in_array($singleStat, RIIT_ATTENDANCE_STATUSES, true)) {
            $upsert->execute([$sid, $cid, $singleDate, $singleStat, (string) $user['username']]);
            $saved++;
        }
        $wkMap = $_POST['quick_week'] ?? [];
        if (is_array($wkMap)) {
            foreach ($wkMap as $dStr => $sVal) {
                $d = trim((string) $dStr);
                $v = trim((string) $sVal);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
                if ($v === '' || !in_array($v, RIIT_ATTENDANCE_STATUSES, true)) continue;
                $upsert->execute([$sid, $cid, $d, $v, (string) $user['username']]);
                $saved++;
            }
        }
        $newSum = riit_student_attendance_summary($pdo, $sid)['totals'];
        riit_flash(
            'success',
            "Attendance saved for {$stu['full_name']} ({$stu['roll_no']}) — {$saved} entry(ies) updated! Student & Guardian dashboards synced live (Overall: {$newSum['percentage']}%)."
        );
        riit_redirect('attendance_sheet.php?' . $backQs);
    }

    $metaTeacher = trim((string) ($_POST['meta_teacher'] ?? $user['full_name']));
    $metaSubject = trim((string) ($_POST['meta_subject'] ?? ''));
    $metaSign = trim((string) ($_POST['meta_signature'] ?? $user['full_name']));
    $matrix = $_POST['sheet'] ?? [];

    $courseLookup = $pdo->prepare('SELECT course_id FROM students WHERE id = ? LIMIT 1');
    $upsert = $pdo->prepare(
        'INSERT INTO attendance (student_id, course_id, attendance_date, status, marked_by)
         VALUES (?, ?, ?, ?, ?)
         ON CONFLICT(student_id, attendance_date)
         DO UPDATE SET status = excluded.status, course_id = excluded.course_id, marked_by = excluded.marked_by'
    );
    $delete = $pdo->prepare('DELETE FROM attendance WHERE student_id = ? AND attendance_date = ?');
    $metaUpsert = $pdo->prepare(
        'INSERT INTO attendance_sheet_meta (sheet_key, course_id, month_year, subject, teacher_name, signature_text, updated_by, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
         ON CONFLICT(sheet_key) DO UPDATE SET
           subject = excluded.subject, teacher_name = excluded.teacher_name,
           signature_text = excluded.signature_text, updated_by = excluded.updated_by, updated_at = CURRENT_TIMESTAMP'
    );

    $saved = 0;
    $pdo->beginTransaction();
    try {
        $metaUpsert->execute([$sheetKey, $selectedCourse, $monthYear, $metaSubject, $metaTeacher, $metaSign, (string) $user['username']]);
        if (is_array($matrix)) {
            foreach ($matrix as $studentId => $daysMap) {
                $sid = (int) $studentId;
                if ($sid <= 0 || !is_array($daysMap)) {
                    continue;
                }
                $courseLookup->execute([$sid]);
                $cid = $courseLookup->fetchColumn();
                foreach ($daysMap as $attDate => $val) {
                    $d = trim((string) $attDate);
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                        continue;
                    }
                    $statusStr = trim((string) $val);
                    if ($statusStr === '') {
                        $delete->execute([$sid, $d]);
                        continue;
                    }
                    if (!in_array($statusStr, RIIT_ATTENDANCE_STATUSES, true)) {
                        continue;
                    }
                    $upsert->execute([$sid, $cid ?: null, $d, $statusStr, (string) $user['username']]);
                    $saved++;
                }
            }
        }
        $pdo->commit();
        riit_flash('success', "Attendance saved for {$monthLabel} {$yearNum} ({$saved} entries). Student & Guardian dashboards updated live!");
    } catch (Throwable $e) {
        $pdo->rollBack();
        riit_flash('error', 'Could not save attendance sheet.');
    }
    riit_redirect('attendance_sheet.php?' . $backQs);
}

$metaStmt = $pdo->prepare('SELECT * FROM attendance_sheet_meta WHERE sheet_key = ? LIMIT 1');
$metaStmt->execute([$sheetKey]);
$metaRow = $metaStmt->fetch() ?: [];
$teacherName = (string) ($metaRow['teacher_name'] ?? $user['full_name']);
$subjectName = (string) ($metaRow['subject'] ?? '');
$signatureText = (string) ($metaRow['signature_text'] ?? $user['full_name']);

$params = [];
$sql = "SELECT s.id, s.roll_no, s.full_name, s.semester, c.code AS course_code
        FROM students s LEFT JOIN courses c ON c.id = s.course_id
        WHERE s.status = 'Active'";
if ($selectedCourse > 0) {
    $sql .= ' AND s.course_id = :cid';
    $params[':cid'] = $selectedCourse;
}
$sql .= ' ORDER BY s.roll_no ASC';
$stStmt = $pdo->prepare($sql);
$stStmt->execute($params);
$students = $stStmt->fetchAll();

$attMap = [];
$aStmt = $pdo->prepare('SELECT student_id, attendance_date, status FROM attendance WHERE attendance_date BETWEEN ? AND ?');
$aStmt->execute([$rangeStart, $rangeEnd]);
foreach ($aStmt->fetchAll() as $ar) {
    $attMap[(int) $ar['student_id']][(string) $ar['attendance_date']] = (string) $ar['status'];
}

$monthPctMap = [];
$mStmt = $pdo->prepare(
    "SELECT student_id, COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN status IN ('Present', 'Late') THEN 1 WHEN status = 'Half Day' THEN 0.5 ELSE 0 END), 0) AS credits
     FROM attendance WHERE attendance_date BETWEEN ? AND ? GROUP BY student_id"
);
$mStmt->execute([$monthStart, $monthEnd]);
foreach ($mStmt->fetchAll() as $mr) {
    $tot = (int) $mr['total'];
    $monthPctMap[(int) $mr['student_id']] = [
        'total' => $tot,
        'credits' => (float) $mr['credits'],
        'pct' => $tot > 0 ? round(((float) $mr['credits'] / $tot) * 100, 1) : 0.0,
    ];
}

riit_render_header('Attendance Sheet', 'attendance_sheet', $user, "Teacher Exclusive • {$monthLabel} {$yearNum} • Orders-Style Register");
?>
<style>
  /* Orders Screen Frame (RIIT Dark Red & Clean White Palette) */
  .ord-top-row {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 14px;
  }
  .ord-search-pill {
    display: flex;
    align-items: center;
    background: #ffffff;
    border: 1.5px solid #cfd8e3;
    border-radius: 999px;
    overflow: hidden;
    height: 38px;
    min-width: 240px;
  }
  .ord-search-pill input {
    border: 0;
    background: transparent;
    padding: 0 14px;
    font-family: inherit;
    font-size: 0.83rem;
    color: #0f172a;
    flex: 1;
    outline: 0;
  }
  .ord-search-pill .ord-s-ico {
    width: 38px;
    height: 100%;
    border-left: 1px solid #e2e8f0;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #475569;
    background: #f8fafc;
  }
  .ord-pill-btn {
    height: 36px;
    padding: 0 13px;
    border-radius: 999px;
    border: 1px solid #d9e1ea;
    background: #ffffff;
    color: #334155;
    font-family: inherit;
    font-size: 0.78rem;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    transition: all 0.14s ease;
  }
  .ord-pill-btn:hover { border-color: #205856; color: #205856; background: #fef2f2; }

  .ord-card {
    background: #ffffff;
    border: 1px solid #e3e8ee;
    border-radius: 16px;
    padding: 20px 22px 16px;
    box-shadow: 0 6px 22px rgba(15, 23, 42, 0.05);
  }
  .ord-card-title {
    margin: 0 0 12px;
    font-size: 1.08rem;
    font-weight: 700;
    color: #132625;
  }
  .ord-filter-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
    margin-bottom: 14px;
  }
  .ord-tabs {
    display: flex;
    align-items: center;
    gap: 18px;
    flex-wrap: wrap;
  }
  .ord-tab {
    border: 0;
    background: transparent;
    padding: 6px 0;
    font-family: inherit;
    font-size: 0.82rem;
    font-weight: 600;
    color: #94a3b8;
    cursor: pointer;
    text-decoration: none;
    border-bottom: 2px solid transparent;
    transition: color 0.14s ease, border-color 0.14s ease;
  }
  .ord-tab:hover { color: #163d3b; }
  .ord-tab.is-active {
    color: #205856;
    border-bottom-color: #205856;
    font-weight: 700;
  }
  .ord-date-range {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
  }
  .ord-date-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1px solid #d5dde7;
    border-radius: 999px;
    padding: 4px 10px 4px 8px;
    background: #ffffff;
    font-size: 0.77rem;
    font-weight: 600;
    color: #334155;
  }
  .ord-date-pill select {
    border: 0;
    background: transparent;
    font-family: inherit;
    font-size: 0.77rem;
    font-weight: 700;
    color: #132625;
    cursor: pointer;
    outline: 0;
  }
  .ord-date-ico {
    width: 22px;
    height: 22px;
    border-radius: 6px;
    background: #205856;
    color: #ffffff;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 0.68rem;
  }

  /* Week Pills & Meta Strip */
  .ord-meta-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    padding: 8px 12px;
    background: #f8fafc;
    border: 1px solid #e7edf3;
    border-radius: 10px;
    margin-bottom: 12px;
    font-size: 0.78rem;
  }
  .ord-meta-input {
    border: 0;
    border-bottom: 1px solid #cbd5e1;
    background: transparent;
    padding: 2px 6px;
    font-family: inherit;
    font-size: 0.78rem;
    font-weight: 600;
    color: #132625;
    width: 145px;
  }
  .ord-meta-input:focus { outline: 0; border-bottom-color: #205856; }
  .ord-wpills { display: flex; gap: 5px; flex-wrap: wrap; align-items: center; }
  .ord-wpill {
    padding: 3px 9px;
    border-radius: 999px;
    border: 1px solid #dce3ec;
    background: #ffffff;
    color: #475569;
    font-size: 0.71rem;
    font-weight: 600;
    text-decoration: none;
  }
  .ord-wpill:hover { border-color: #205856; color: #205856; }
  .ord-wpill.is-active { background: #205856; border-color: #205856; color: #ffffff; }

  /* Orders-Style Table with Medium Excel-Size Cells */
  .ord-table-wrap { overflow-x: auto; }
  table.ord-table {
    width: 100%;
    border-collapse: collapse;
    min-width: <?= $view === 'month' ? '1140px' : '880px' ?>;
    font-size: 0.78rem;
  }
  table.ord-table thead th {
    background: #e8f1f0;
    color: #163d3b;
    font-size: 0.72rem;
    font-weight: 700;
    text-align: center;
    padding: 9px 4px;
    border-bottom: 1px solid #dccad0;
    white-space: nowrap;
  }
  table.ord-table thead th:first-child { border-radius: 7px 0 0 7px; width: 42px; }
  table.ord-table thead th:last-child  { border-radius: 0 7px 7px 0; }
  table.ord-table thead th.left { text-align: left; padding-left: 10px; }
  table.ord-table thead th.is-sun { background: #f8dfe4; color: #205856; }
  table.ord-table tbody td {
    border-bottom: 1px solid #eff2f6;
    padding: 0 3px;
    height: 36px;
    text-align: center;
    vertical-align: middle;
    color: #334155;
  }
  table.ord-table tbody tr:hover td { background: #fafbfd; }
  table.ord-table tbody td.left { text-align: left; padding: 0 10px; white-space: nowrap; }
  .ord-qbtn {
    border: 1px solid #d5bcc3;
    background: #ffffff;
    color: #163d3b;
    border-radius: 3px;
    font-size: 0.56rem;
    font-weight: 700;
    padding: 0 3px;
    cursor: pointer;
    margin: 2px 1px 0;
  }
  .ord-qbtn:hover { background: #205856; color: #ffffff; border-color: #205856; }
  .ord-cell-sel {
    width: <?= $view === 'week' ? '56px' : '27px' ?>;
    height: 27px;
    padding: 0;
    border: 1px solid #e2e8f0;
    border-radius: 5px;
    font-family: inherit;
    font-size: 0.72rem;
    font-weight: 800;
    text-align: center;
    text-align-last: center;
    cursor: cell;
    background: #f8fafc;
    color: #94a3b8;
    appearance: none;
    -webkit-appearance: none;
  }
  .ord-cell-sel:focus { outline: 2px solid #205856; outline-offset: -1px; }
  .ord-cell-sel[data-st="Present"]  { background: #dcfce7; border-color: #86efac; color: #166534; }
  .ord-cell-sel[data-st="Absent"]   { background: #fee2e2; border-color: #fca5a5; color: #b91c1c; }
  .ord-cell-sel[data-st="Late"]     { background: #fef3c7; border-color: #fcd34d; color: #92400e; }
  .ord-cell-sel[data-st="Half Day"] { background: #dbeafe; border-color: #93c5fd; color: #1d4ed8; }
  .ord-status-txt { font-weight: 700; font-size: 0.75rem; }
  .ord-st-good { color: #15803d; }
  .ord-st-low  { color: #dc2626; }
  .ord-st-mid  { color: #b45309; }
  .ord-foot-strip {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 14px;
    padding-top: 12px;
    border-top: 1px solid #eef2f6;
    font-size: 0.76rem;
    color: #475569;
  }
  .ord-pagination {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: 6px;
    margin-top: 14px;
  }
  .ord-pg-btn {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    border: 1px solid #dce3ec;
    background: #ffffff;
    color: #475569;
    font-size: 0.74rem;
    font-weight: 700;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
  }
  .ord-pg-btn.is-active { background: #163d3b; border-color: #163d3b; color: #ffffff; }
  .ord-fx-hint { font-size: 0.73rem; color: #64748b; font-family: ui-monospace, monospace; }
  @media print {
    @page { size: A4 landscape; margin: 7mm; }
    .sidebar, .topbar, .app-footer, .no-print, .flash, .ord-top-row, .ord-pagination { display: none !important; }
    .main-area, .content { margin: 0 !important; padding: 0 !important; background: #fff !important; }
    .ord-card { border: 1.5px solid #163d3b !important; box-shadow: none !important; }
    .ord-qbtn { display: none !important; }
  }
</style>

<!-- Orders Screen Top Search & Utility Row -->
<div class="ord-top-row no-print">
  <button type="button" id="qaOpenBtn" class="btn btn-primary btn-sm" style="height:36px;padding:0 14px;border-radius:999px;font-weight:700;">+ Mark Attendance by Reg No</button>
  <button type="button" id="attUndoBtn" class="ord-pill-btn" title="Undo (Ctrl+Z)" disabled>&#8630; Undo</button>
  <button type="button" id="attRedoBtn" class="ord-pill-btn" title="Redo (Ctrl+Y)" disabled>&#8631; Redo</button>
  <div class="ord-search-pill">
    <input id="ordSearch" type="search" placeholder="Search student or roll no...">
    <span class="ord-s-ico" aria-hidden="true">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
    </span>
  </div>
  <button type="button" onclick="window.print();" class="ord-pill-btn">Print A4</button>
  <a href="attendance_sheet.php?<?= e($backQs) ?>&amp;export=csv" class="ord-pill-btn">Export CSV</a>
</div>

<form method="post" action="attendance_sheet.php" id="attendanceRecordForm">
  <?= riit_csrf_field() ?>
  <input type="hidden" name="view" value="<?= e($view) ?>">
  <input type="hidden" name="course_id" value="<?= e((string) $selectedCourse) ?>">
  <input type="hidden" name="month" value="<?= e((string) $monthNum) ?>">
  <input type="hidden" name="year" value="<?= e((string) $yearNum) ?>">
  <input type="hidden" name="week_num" value="<?= e((string) $selectedWeekNum) ?>">

  <section class="ord-card">
    <div style="display:flex;justify-content:space-between;align-items:baseline;gap:10px;flex-wrap:wrap;">
      <h2 class="ord-card-title">Attendance History &mdash; <?= e($monthLabel . ' ' . $yearNum) ?></h2>
      <span class="ord-fx-hint no-print" id="ordFxBar">Click cell or Arrow keys &bull; Shortcuts: P / A / L / H / Del</span>
    </div>

    <!-- Orders-Style Filter Tabs + Date Pill Selectors -->
    <div class="ord-filter-row no-print">
      <div class="ord-tabs">
        <a href="attendance_sheet.php?view=week&amp;course_id=<?= e((string) $selectedCourse) ?>&amp;month=<?= e((string) $monthNum) ?>&amp;year=<?= e((string) $yearNum) ?>&amp;week_num=<?= e((string) $selectedWeekNum) ?>" class="ord-tab<?= $view === 'week' ? ' is-active' : '' ?>">Weekly (Mon&ndash;Sun)</a>
        <a href="attendance_sheet.php?view=month&amp;course_id=<?= e((string) $selectedCourse) ?>&amp;month=<?= e((string) $monthNum) ?>&amp;year=<?= e((string) $yearNum) ?>" class="ord-tab<?= $view === 'month' ? ' is-active' : '' ?>">Monthly (1&ndash;<?= e((string) $daysInMonth) ?>)</a>
        <a href="attendance_sheet.php?view=year&amp;course_id=<?= e((string) $selectedCourse) ?>&amp;year=<?= e((string) $yearNum) ?>" class="ord-tab<?= $view === 'year' ? ' is-active' : '' ?>">Yearly (Jan&ndash;Dec <?= e((string) $yearNum) ?>)</a>
        <button type="button" class="ord-tab js-band-tab is-active" data-band="all">All Students</button>
        <button type="button" class="ord-tab js-band-tab" data-band="good">Regular (&ge;75%)</button>
        <button type="button" class="ord-tab js-band-tab" data-band="low">Low (&lt;75%)</button>
      </div>

      <div class="ord-date-range">
        <span class="ord-date-pill">
          <span class="ord-date-ico">&#128197;</span>
          <select aria-label="Course" onchange="location.href='attendance_sheet.php?view=<?= e($view) ?>&month=<?= e((string) $monthNum) ?>&year=<?= e((string) $yearNum) ?>&week_num=<?= e((string) $selectedWeekNum) ?>&course_id='+this.value">
            <option value="0">All Courses</option>
            <?php foreach ($courses as $c): ?>
              <option value="<?= e((string) $c['id']) ?>"<?= $selectedCourse === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['code']) ?></option>
            <?php endforeach; ?>
          </select>
        </span>
        <span class="ord-date-pill">
          <span class="ord-date-ico">&#128197;</span>
          <select aria-label="Month" onchange="location.href='attendance_sheet.php?view=<?= e($view) ?>&course_id=<?= e((string) $selectedCourse) ?>&year=<?= e((string) $yearNum) ?>&month='+this.value">
            <?php foreach ($monthNames as $mIdx => $mName): ?>
              <option value="<?= $mIdx ?>"<?= $monthNum === $mIdx ? ' selected' : '' ?>><?= e($mName) ?></option>
            <?php endforeach; ?>
          </select>
        </span>
        <span style="font-size:0.74rem;color:#64748b;font-weight:700;">Year</span>
        <span class="ord-date-pill">
          <select aria-label="Year" onchange="location.href='attendance_sheet.php?view=<?= e($view) ?>&course_id=<?= e((string) $selectedCourse) ?>&month=<?= e((string) $monthNum) ?>&year='+this.value">
            <?php for ($y = 2024; $y <= 2035; $y++): ?>
              <option value="<?= $y ?>"<?= $yearNum === $y ? ' selected' : '' ?>><?= $y ?></option>
            <?php endfor; ?>
          </select>
        </span>
      </div>
    </div>

    <!-- Meta + Week Pills -->
    <div class="ord-meta-bar">
      <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
        <label>Teacher: <input name="meta_teacher" type="text" class="ord-meta-input" value="<?= e($teacherName) ?>"></label>
        <label>Subject: <input name="meta_subject" type="text" class="ord-meta-input" value="<?= e($subjectName) ?>" placeholder="e.g. DBMS"></label>
      </div>
      <?php if ($view === 'week'): ?>
        <div class="ord-wpills no-print">
          <?php foreach ($weeksInMonth as $wNum => $wkObj): ?>
            <a href="attendance_sheet.php?view=week&amp;course_id=<?= e((string) $selectedCourse) ?>&amp;month=<?= e((string) $monthNum) ?>&amp;year=<?= e((string) $yearNum) ?>&amp;week_num=<?= e((string) $wNum) ?>" class="ord-wpill<?= $selectedWeekNum === $wNum ? ' is-active' : '' ?>"><?= e($wkObj['short_label']) ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <!-- Orders-Style Table with Medium Excel-Range Cells -->
    <?php if ($view === 'year'):
      $yrMap = [];
      $yStmt = $pdo->prepare('SELECT student_id, attendance_date, status FROM attendance WHERE attendance_date BETWEEN ? AND ?');
      $yStmt->execute([$yearNum . '-01-01', $yearNum . '-12-31']);
      foreach ($yStmt->fetchAll() as $yrRow) {
          $mIdx = (int) substr((string) $yrRow['attendance_date'], 5, 2);
          $yrMap[(int) $yrRow['student_id']][$mIdx][] = (string) $yrRow['status'];
      }
    ?>
    <style>
      @keyframes attBlink { 0%,100%{background:#bbf7d0;color:#14532d;} 50%{background:#fef08a;color:#713f12;} }
      .att-yr-blink { animation: attBlink 1.1s ease-in-out infinite; font-weight: 800; }
      .att-xl-fx { display:flex; border:1px solid #cbd5e1; border-bottom:0; background:#f8fafc; font-size:0.72rem; }
      .att-xl-fx .ref { width:72px; border-right:1px solid #cbd5e1; font-weight:700; padding:4px 6px; text-align:center; background:#e5e7eb; }
      .att-xl-fx .fx { width:28px; border-right:1px solid #cbd5e1; color:#205856; font-style:italic; font-weight:800; text-align:center; padding:4px 0; }
      .att-xl-fx .val { flex:1; padding:4px 10px; font-family:Consolas,monospace; color:#334155; }
      table.att-yr-tbl { width:100%; min-width:1060px; border-collapse:collapse; font-size:0.72rem; }
      table.att-yr-tbl th, table.att-yr-tbl td { border:1px solid #d0d7de; padding:5px 4px; text-align:center; }
      table.att-yr-tbl tr.ch th { background:#e5e7eb; font-size:0.63rem; color:#374151; padding:2px 4px; }
      table.att-yr-tbl tr.lh th { background:#f0f7f6; color:#163d3b; font-weight:800; border-bottom:2px solid #205856; }
      table.att-yr-tbl td.left { text-align:left; padding-left:7px; }
    </style>
    <div class="att-xl-fx">
      <div class="ref">D2:O<?= e((string) max(2, count($students) + 1)) ?></div>
      <div class="fx">fx</div>
      <div class="val">=AVERAGE(D2:O<?= e((string) max(2, count($students) + 1)) ?>) &nbsp;&rarr;&nbsp; Yearly Attendance Matrix (<?= e((string) $yearNum) ?>) &bull; &ge;75% Regular (Highlighted), &lt;75% Low Warning</div>
    </div>
    <div class="ord-table-wrap">
      <table class="att-yr-tbl">
        <thead>
          <tr class="ch"><th></th><th>A</th><th>B</th><th>C</th><?php foreach (range('D','O') as $cl): ?><th><?= $cl ?></th><?php endforeach; ?><th>P</th><th>Q</th></tr>
          <tr class="lh">
            <th>#</th><th class="left">Roll No</th><th class="left">Student Name</th><th>Course</th>
            <?php for ($m = 1; $m <= 12; $m++): ?><th><?= e(substr($monthNames[$m], 0, 3)) ?></th><?php endfor; ?>
            <th>P/L/H/A</th><th>Year %</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($students)): ?>
            <tr><td>2</td><td colspan="17" style="padding:20px;color:#64748b;">No active students found.</td></tr>
          <?php else: ?>
            <?php foreach ($students as $idx => $st):
              $sid = (int) $st['id']; $p=$l=$h=$a=$tot=0; $cr=0.0;
              $blob = strtolower($st['roll_no'].' '.$st['full_name'].' '.($st['course_code']??''));
            ?>
              <tr class="js-ord-row" data-idx="<?= e((string) $idx) ?>" data-search="<?= e($blob) ?>" data-band="all">
                <td style="background:#e5e7eb;font-weight:700;color:#475569;"><?= $idx + 2 ?></td>
                <td class="left" style="font-weight:700;color:#163d3b;"><?= e($st['roll_no']) ?></td>
                <td class="left"><strong><?= e($st['full_name']) ?></strong></td>
                <td><?= e($st['course_code'] ?? 'N/A') ?></td>
                <?php for ($m = 1; $m <= 12; $m++):
                  $list = $yrMap[$sid][$m] ?? [];
                  $mt = count($list); $mc = 0.0;
                  foreach ($list as $sv) {
                      $mc += riit_attendance_weight($sv); $cr += riit_attendance_weight($sv); $tot++;
                      if ($sv === 'Present') $p++; elseif ($sv === 'Late') $l++; elseif ($sv === 'Half Day') $h++; else $a++;
                  }
                  $mp = $mt > 0 ? round(($mc / $mt) * 100, 1) : null;
                ?>
                  <td style="font-weight:700;color:<?= $mp === null ? '#cbd5e1' : ($mp >= 75 ? '#15803d' : '#b91c1c') ?>;"><?= $mp === null ? '—' : ($mp . '%') ?></td>
                <?php endfor;
                  $yPct = $tot > 0 ? round(($cr / $tot) * 100, 1) : 0.0;
                ?>
                <td style="font-size:0.66rem;white-space:nowrap;">P:<?= $p ?> L:<?= $l ?> H:<?= $h ?> A:<?= $a ?></td>
                <td class="<?= ($tot > 0 && $yPct >= 75) ? 'att-yr-blink' : '' ?>" style="font-weight:800;color:<?= $tot === 0 ? '#64748b' : ($yPct >= 75 ? '#14532d' : '#b91c1c') ?>;"><?= $tot === 0 ? '—' : ($yPct . '%') ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php else: ?>
    <div class="ord-table-wrap">
      <table class="ord-table">
        <thead>
          <tr>
            <th>S No</th>
            <th class="left">Roll No</th>
            <th class="left">Student Name</th>
            <?php foreach ($columns as $cIdx => $col): ?>
              <th class="<?= $col['is_sunday'] ? 'is-sun' : '' ?>" title="<?= e($col['date']) ?>">
                <div><?= e($view === 'week' ? $col['short'] : $col['num']) ?></div>
                <div style="font-size:0.62rem;font-weight:500;opacity:0.8;"><?= e($view === 'week' ? $col['num'] : $col['short']) ?></div>
                <?php if ($view === 'week'): ?>
                  <div class="no-print">
                    <button type="button" class="ord-qbtn" data-col="<?= e((string) $cIdx) ?>" data-val="Present">P</button>
                    <button type="button" class="ord-qbtn" data-col="<?= e((string) $cIdx) ?>" data-val="Absent">A</button>
                    <button type="button" class="ord-qbtn" data-col="<?= e((string) $cIdx) ?>" data-val="">&times;</button>
                  </div>
                <?php endif; ?>
              </th>
            <?php endforeach; ?>
            <th>Total</th>
            <th>Status</th>
            <?php if ($view === 'week'): ?>
              <th>Mo %</th>
            <?php endif; ?>
          </tr>
        </thead>
        <tbody id="ordTbody">
          <?php if (empty($students)): ?>
            <tr><td colspan="<?= e((string) (count($columns) + 6)) ?>" class="empty-state" style="height:56px;">No active students found for this filter.</td></tr>
          <?php else: ?>
            <?php foreach ($students as $idx => $st):
              $sid = (int) $st['id'];
              $marked = 0;
              $credits = 0.0;
              $mStat = $monthPctMap[$sid] ?? ['total' => 0, 'credits' => 0.0, 'pct' => 0.0];
              $blob = strtolower($st['roll_no'] . ' ' . $st['full_name'] . ' ' . ($st['course_code'] ?? ''));
            ?>
              <?php
                // pre-calc row status for tab filtering
                foreach ($columns as $c0) {
                    $v0 = $attMap[$sid][$c0['date']] ?? '';
                    if ($v0 !== '') {
                        $marked++;
                        $credits += riit_attendance_weight($v0);
                    }
                }
                $pct = $marked > 0 ? round(($credits / $marked) * 100, 1) : 0.0;
                $band = $pct >= 75 ? 'good' : 'low';
                $stTxtCls = $marked === 0 ? '' : ($pct >= 75 ? 'ord-st-good' : ($pct >= 50 ? 'ord-st-mid' : 'ord-st-low'));
                $stTxtLbl = $marked === 0 ? 'Unmarked' : ($pct >= 75 ? 'Regular (' . $pct . '%)' : 'Low (' . $pct . '%)');
              ?>
              <tr class="js-ord-row" data-idx="<?= e((string) $idx) ?>" data-band="<?= e($band) ?>" data-search="<?= e($blob) ?>">
                <td style="font-weight:600;color:#64748b;"><?= $idx + 1 ?></td>
                <td class="left" style="font-weight:700;color:#163d3b;"><?= e($st['roll_no']) ?></td>
                <td class="left"><strong style="color:#0f172a;"><?= e($st['full_name']) ?></strong> <span style="font-size:0.68rem;color:#94a3b8;"><?= e($st['course_code'] ?? '') ?></span></td>
                <?php foreach ($columns as $cIdx => $col):
                  $cur = $attMap[$sid][$col['date']] ?? '';
                ?>
                  <td>
                    <select
                      name="sheet[<?= e((string) $sid) ?>][<?= e($col['date']) ?>]"
                      class="ord-cell-sel"
                      data-row="<?= e((string) $idx) ?>"
                      data-col="<?= e((string) $cIdx) ?>"
                      data-info="<?= e($st['roll_no'] . ' • ' . $st['full_name'] . ' • ' . $col['date']) ?>"
                      data-st="<?= e($cur) ?>"
                      aria-label="<?= e($st['full_name'] . ' ' . $col['date']) ?>"
                    >
                      <option value=""<?= $cur === '' ? ' selected' : '' ?>></option>
                      <option value="Present"<?= $cur === 'Present' ? ' selected' : '' ?>>P</option>
                      <option value="Absent"<?= $cur === 'Absent' ? ' selected' : '' ?>>A</option>
                      <option value="Late"<?= $cur === 'Late' ? ' selected' : '' ?>>L</option>
                      <option value="Half Day"<?= $cur === 'Half Day' ? ' selected' : '' ?>>H</option>
                    </select>
                  </td>
                <?php endforeach; ?>
                <td style="font-weight:700;" class="js-row-total"><?= e((string) $credits) ?> / <?= e((string) $marked) ?></td>
                <td class="ord-status-txt js-row-status <?= e($stTxtCls) ?>"><?= e($stTxtLbl) ?></td>
                <?php if ($view === 'week'): ?>
                  <td style="font-weight:700;color:#163d3b;"><?= e((string) $mStat['pct']) ?>%</td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <!-- Footer Legend, Signature & Save Button -->
    <div class="ord-foot-strip">
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <strong>KEY:</strong>
        <span class="badge badge-green">P = Present (1)</span>
        <span class="badge badge-amber">L = Late (1)</span>
        <span class="badge badge-blue">H = Half Day (0.5)</span>
        <span class="badge badge-red">A = Absent (0)</span>
      </div>
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
        <?php if ($view !== 'year'): ?>
          <label style="font-weight:700;color:#163d3b;">Signature: <input name="meta_signature" type="text" class="ord-meta-input" value="<?= e($signatureText) ?>" style="font-family:'Lora',Georgia,serif;font-style:italic;"></label>
          <button type="submit" class="btn btn-primary btn-sm no-print">Save Attendance Sheet</button>
        <?php else: ?>
          <span class="badge badge-green">Yearly Excel Summary &bull; <?= e((string) $yearNum) ?></span>
          <a href="attendance_sheet.php?view=year&amp;course_id=<?= e((string) $selectedCourse) ?>&amp;year=<?= e((string) $yearNum) ?>&amp;export=csv" class="btn btn-primary btn-sm no-print" style="text-decoration:none;">&#8681; Export Yearly CSV</a>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- Orders-Style Circular Pagination Footer -->
  <div class="ord-pagination no-print" id="ordPager" aria-label="Pagination"></div>
</form>

<!-- ======== MARKSHEET-STYLE QUICK ATTENDANCE MODAL (AUTO-FETCH BY REG NO, PHOTO + QR, LIVE SYNC) ======== -->
<style>
  .qa-modal { position:fixed; inset:0; z-index:99; display:none; align-items:center; justify-content:center; padding:12px; background:rgba(15,23,42,0.62); backdrop-filter:blur(4px); }
  .qa-modal.is-open { display:flex; }
  .qa-card { width:100%; max-width:900px; max-height:92vh; overflow-y:auto; background:#fff; border-radius:10px; border:1.5px solid #205856; box-shadow:0 24px 56px rgba(15,23,42,0.34); }
  .qa-bar { background:#205856; color:#fff; padding:8px 14px; display:flex; justify-content:space-between; align-items:center; font-size:0.84rem; font-weight:700; }
  .qa-lookup { display:flex; gap:8px; align-items:center; flex-wrap:wrap; padding:10px 14px; background:#f4f8f7; border-bottom:1px solid #dce6e5; }
  .qa-id { display:none; align-items:center; gap:12px; padding:10px 14px; background:#f0fdf4; border-bottom:1px solid #86efac; flex-wrap:wrap; }
  .qa-id.is-visible { display:flex; }
  .qa-photo { width:52px; height:62px; border:1.5px solid #205856; border-radius:5px; overflow:hidden; background:#fff; display:flex; align-items:center; justify-content:center; font-weight:800; color:#205856; flex-shrink:0; }
  .qa-photo img { width:100%; height:100%; object-fit:cover; display:block; }
  .qa-qr { width:62px; height:62px; border:1.5px solid #1e293b; border-radius:5px; background:#fff; padding:2px; flex-shrink:0; display:flex; align-items:center; justify-content:center; }
  .qa-qr img { width:100%; height:100%; object-fit:contain; display:block; }
  .qa-body { padding:14px; display:flex; flex-direction:column; gap:12px; }
  .qa-grid { display:grid; grid-template-columns:repeat(7, minmax(0,1fr)); gap:6px; }
  .qa-day { border:1px solid #cbd5e1; border-radius:6px; padding:6px 5px; text-align:center; background:#f8fafc; font-size:0.7rem; }
  .qa-day.is-sun { background:#f0f7f6; border-color:#b8ddd9; }
  .qa-day select { width:100%; margin-top:4px; height:26px; border:1px solid #cbd5e1; border-radius:4px; font-size:0.68rem; background:#fff; }
  .qa-stats { display:grid; grid-template-columns:repeat(6, minmax(0,1fr)); gap:6px; text-align:center; }
  .qa-stats div { border:1px solid #dce6e5; background:#f4f8f7; border-radius:6px; padding:6px 4px; }
  .qa-stats span { display:block; font-size:0.6rem; font-weight:700; color:#64748b; text-transform:uppercase; }
  .qa-stats strong { font-size:0.95rem; color:#163d3b; font-weight:800; }
  @media (max-width:760px){ .qa-grid{grid-template-columns:repeat(2,1fr);} .qa-stats{grid-template-columns:repeat(3,1fr);} }
</style>
<div id="qaModal" class="qa-modal" role="dialog" aria-modal="true" aria-label="Quick Attendance by Reg No">
  <div class="qa-card">
    <div class="qa-bar">
      <span>&#128203; Quick Student Attendance Entry (By Registration No &mdash; Live Sync)</span>
      <button type="button" id="qaCloseBtn" style="border:0;background:rgba(255,255,255,0.2);color:#fff;width:28px;height:28px;border-radius:5px;font-size:1.15rem;cursor:pointer;">&times;</button>
    </div>
    <div class="qa-lookup">
      <strong style="font-size:0.76rem;color:#205856;">&#128269; Reg No / Roll No:</strong>
      <input id="qaLookupIn" type="text" placeholder="Enter Student Registration No or Roll No (Press Enter or Click Fetch)..." style="flex:1;min-width:220px;height:32px;border:1.5px solid #cddbd9;border-radius:6px;padding:0 10px;font-size:0.8rem;">
      <button type="button" id="qaLookupBtn" class="btn btn-primary btn-sm" style="height:32px;">Auto-Fetch Student</button>
      <span id="qaLookupMsg" style="font-size:0.74rem;font-weight:600;color:#64748b;"></span>
    </div>
    <div id="qaIdCard" class="qa-id">
      <div class="qa-photo"><span id="qaPhotoFb">?</span><img id="qaPhotoImg" src="" alt="Photo" style="display:none;"></div>
      <div class="qa-qr" id="qaQrBox"><span style="font-size:0.55rem;color:#64748b;">QR</span></div>
      <div id="qaIdMeta" style="flex:1;min-width:220px;font-size:0.76rem;line-height:1.45;color:#0f172a;"></div>
    </div>
    <form method="post" action="attendance_sheet.php" id="qaForm">
      <?= riit_csrf_field() ?>
      <input type="hidden" name="form_action" value="quick_attendance">
      <input type="hidden" name="quick_student_id" id="qaStudentId" value="0">
      <input type="hidden" name="view" value="<?= e($view) ?>">
      <input type="hidden" name="course_id" value="<?= e((string) $selectedCourse) ?>">
      <input type="hidden" name="month" value="<?= e((string) $monthNum) ?>">
      <input type="hidden" name="year" value="<?= e((string) $yearNum) ?>">
      <input type="hidden" name="week_num" value="<?= e((string) $selectedWeekNum) ?>">
      <div class="qa-body">
        <div class="qa-stats">
          <div><span>Present</span><strong id="qaStP" style="color:#15803d;">0</strong></div>
          <div><span>Late</span><strong id="qaStL" style="color:#b45309;">0</strong></div>
          <div><span>Half Day</span><strong id="qaStH" style="color:#1d4ed8;">0</strong></div>
          <div><span>Absent</span><strong id="qaStA" style="color:#b91c1c;">0</strong></div>
          <div><span>Year %</span><strong id="qaStY">0%</strong></div>
          <div><span>Overall %</span><strong id="qaStO">0%</strong></div>
        </div>
        <div style="display:flex;gap:12px;align-items:end;flex-wrap:wrap;background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;padding:10px 12px;">
          <label style="font-size:0.74rem;font-weight:700;color:#163d3b;">Today / Single Date
            <input type="date" name="quick_date" id="qaDate" value="<?= e(date('Y-m-d')) ?>" style="display:block;height:32px;border:1px solid #cbd5e1;border-radius:6px;padding:0 8px;margin-top:3px;">
          </label>
          <label style="font-size:0.74rem;font-weight:700;color:#163d3b;flex:1;min-width:180px;">Mark Attendance Status (Only Attendance — No Marks)
            <select name="quick_status" id="qaStatus" style="display:block;width:100%;height:32px;border:1px solid #cbd5e1;border-radius:6px;padding:0 8px;margin-top:3px;">
              <option value="Present">Present (P - 1.0)</option>
              <option value="Late">Late / Tardy (L - 1.0)</option>
              <option value="Half Day">Half Day (H - 0.5)</option>
              <option value="Absent">Absent (A - 0.0)</option>
            </select>
          </label>
        </div>
        <div>
          <strong style="font-size:0.75rem;color:#163d3b;display:block;margin-bottom:6px;">Current Week Excel Row (Mon &ndash; Sun &mdash; optional bulk update):</strong>
          <div class="qa-grid" id="qaWeekGrid">
            <div style="grid-column:1/-1;font-size:0.75rem;color:#64748b;text-align:center;padding:8px;">Fetch a student above to load their photo, QR &amp; current week attendance row.</div>
          </div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:8px;border-top:1px solid #e2e8f0;padding-top:10px;">
          <button type="button" id="qaCancelBtn" class="btn btn-secondary btn-sm">Cancel</button>
          <button type="submit" id="qaSaveBtn" class="btn btn-primary btn-sm" disabled>&#128190; Save &amp; Sync Attendance to Student Dashboard</button>
        </div>
      </div>
    </form>
  </div>
</div>

<script>
(function () {
  var weight = { 'Present': 1, 'Late': 1, 'Half Day': 0.5, 'Absent': 0 };
  var fxBar = document.getElementById('ordFxBar');
  var rows = Array.prototype.slice.call(document.querySelectorAll('.js-ord-row'));
  var searchBox = document.getElementById('ordSearch');
  var bandTabs = document.querySelectorAll('.js-band-tab');
  var activeBand = 'all';
  var pageSize = 20;
  var curPage = 1;

  function recalcRow(tr) {
    var marked = 0, credits = 0;
    tr.querySelectorAll('.ord-cell-sel').forEach(function (s) {
      var v = s.value;
      s.setAttribute('data-st', v);
      if (v && Object.prototype.hasOwnProperty.call(weight, v)) {
        marked++;
        credits += weight[v];
      }
    });
    var pct = marked > 0 ? Math.round((credits / marked) * 1000) / 10 : 0;
    tr.setAttribute('data-band', pct >= 75 ? 'good' : 'low');
    var totEl = tr.querySelector('.js-row-total');
    var stEl = tr.querySelector('.js-row-status');
    if (totEl) totEl.textContent = (Number.isInteger(credits) ? credits : credits.toFixed(1)) + ' / ' + marked;
    if (stEl) {
      stEl.className = 'ord-status-txt js-row-status ' + (marked === 0 ? '' : (pct >= 75 ? 'ord-st-good' : (pct >= 50 ? 'ord-st-mid' : 'ord-st-low')));
      stEl.textContent = marked === 0 ? 'Unmarked' : (pct >= 75 ? 'Regular (' + pct + '%)' : 'Low (' + pct + '%)');
    }
  }

  function renderFilterAndPage() {
    var q = (searchBox ? searchBox.value : '').trim().toLowerCase();
    var matched = rows.filter(function (tr) {
      var okQ = !q || (tr.getAttribute('data-search') || '').indexOf(q) !== -1;
      var okB = activeBand === 'all' || tr.getAttribute('data-band') === activeBand;
      return okQ && okB;
    });
    var totalPages = Math.max(1, Math.ceil(matched.length / pageSize));
    if (curPage > totalPages) curPage = totalPages;
    var start = (curPage - 1) * pageSize;
    var end = start + pageSize;
    rows.forEach(function (tr) { tr.style.display = 'none'; });
    matched.slice(start, end).forEach(function (tr) { tr.style.display = ''; });

    var pager = document.getElementById('ordPager');
    if (!pager) return;
    pager.innerHTML = '';
    if (totalPages <= 1) return;
    for (var i = 1; i <= totalPages; i++) {
      (function (pNum) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'ord-pg-btn' + (pNum === curPage ? ' is-active' : '');
        b.textContent = String(pNum);
        b.addEventListener('click', function () { curPage = pNum; renderFilterAndPage(); });
        pager.appendChild(b);
      })(i);
    }
  }

  document.querySelectorAll('.ord-cell-sel').forEach(function (sel) {
    sel.addEventListener('focus', function () {
      if (fxBar) fxBar.textContent = (sel.getAttribute('data-info') || '') + ' = ' + (sel.value || '(Empty)');
    });
    sel.addEventListener('change', function () {
      var tr = sel.closest('tr');
      if (tr) recalcRow(tr);
      if (fxBar) fxBar.textContent = (sel.getAttribute('data-info') || '') + ' = ' + (sel.value || '(Empty)');
    });
    sel.addEventListener('keydown', function (e) {
      var r = parseInt(sel.getAttribute('data-row'), 10);
      var c = parseInt(sel.getAttribute('data-col'), 10);
      var k = e.key.toLowerCase();
      var map = { p: 'Present', a: 'Absent', l: 'Late', t: 'Late', h: 'Half Day' };
      if (Object.prototype.hasOwnProperty.call(map, k)) {
        e.preventDefault();
        sel.value = map[k];
        sel.dispatchEvent(new Event('change'));
        var nxt = document.querySelector('.ord-cell-sel[data-row="' + (r + 1) + '"][data-col="' + c + '"]');
        if (nxt) nxt.focus();
        return;
      }
      if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); sel.value = ''; sel.dispatchEvent(new Event('change')); return; }
      var t = null;
      if (e.key === 'ArrowRight') t = document.querySelector('.ord-cell-sel[data-row="' + r + '"][data-col="' + (c + 1) + '"]');
      else if (e.key === 'ArrowLeft') t = document.querySelector('.ord-cell-sel[data-row="' + r + '"][data-col="' + (c - 1) + '"]');
      else if (e.key === 'ArrowDown' || e.key === 'Enter') t = document.querySelector('.ord-cell-sel[data-row="' + (r + 1) + '"][data-col="' + c + '"]');
      else if (e.key === 'ArrowUp') t = document.querySelector('.ord-cell-sel[data-row="' + (r - 1) + '"][data-col="' + c + '"]');
      if (t) { e.preventDefault(); t.focus(); }
    });
  });

  document.querySelectorAll('.ord-qbtn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var cIdx = btn.getAttribute('data-col');
      var val = btn.getAttribute('data-val');
      rows.forEach(function (tr) {
        if (tr.style.display === 'none') return;
        var sel = tr.querySelector('.ord-cell-sel[data-col="' + cIdx + '"]');
        if (sel) { sel.value = val; recalcRow(tr); }
      });
    });
  });

  bandTabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      activeBand = tab.getAttribute('data-band') || 'all';
      bandTabs.forEach(function (t) { t.classList.remove('is-active'); });
      tab.classList.add('is-active');
      curPage = 1;
      renderFilterAndPage();
    });
  });
  if (searchBox) searchBox.addEventListener('input', function () { curPage = 1; renderFilterAndPage(); });
  renderFilterAndPage();

  // ===== Quick Attendance by Reg No (Marksheet-style Auto-Fetch + Live Sync!) =====
  var qaModal = document.getElementById('qaModal');
  var qaOpen = document.getElementById('qaOpenBtn');
  var qaIn = document.getElementById('qaLookupIn');
  var qaMsg = document.getElementById('qaLookupMsg');
  var qaSave = document.getElementById('qaSaveBtn');
  function escQa(s){ return String(s||'').replace(/[&<>"']/g,function(c){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];}); }
  function fetchQa() {
    var q = (qaIn.value || '').trim();
    if (!q) { qaMsg.textContent = 'Enter Reg No first.'; qaMsg.style.color = '#b91c1c'; return; }
    qaMsg.textContent = 'Fetching...'; qaMsg.style.color = '#475569';
    fetch('attendance_sheet.php?action=lookup&reg=' + encodeURIComponent(q), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) { qaMsg.textContent = (d && d.error) || 'Not found'; qaMsg.style.color = '#b91c1c'; qaSave.disabled = true; return; }
        document.getElementById('qaStudentId').value = String(d.student_id || 0);
        document.getElementById('qaIdCard').classList.add('is-visible');
        var pi = document.getElementById('qaPhotoImg'), pf = document.getElementById('qaPhotoFb');
        var qaInit = (d.student_name||'?').charAt(0).toUpperCase();
        pf.textContent = qaInit;
        pi.onerror = function() {
          if (d.photo_fallback && !pi.dataset.triedFb) {
            pi.dataset.triedFb = '1';
            pi.src = d.photo_fallback + (d.photo_fallback.indexOf('?') >= 0 ? '&' : '?') + 't=' + Date.now();
            return;
          }
          pi.style.display = 'none';
          pf.style.display = 'inline';
        };
        if (d.photo_url) {
          delete pi.dataset.triedFb;
          pi.src = d.photo_url + (d.photo_url.indexOf('?') >= 0 ? '&' : '?') + 't=' + Date.now();
          pi.style.display = 'block';
          pf.style.display = 'none';
        } else if (d.photo_fallback) {
          pi.dataset.triedFb = '1';
          pi.src = d.photo_fallback + (d.photo_fallback.indexOf('?') >= 0 ? '&' : '?') + 't=' + Date.now();
          pi.style.display = 'block';
          pf.style.display = 'none';
        } else {
          pi.style.display = 'none';
          pf.style.display = 'inline';
        }
        document.getElementById('qaQrBox').innerHTML = d.qr_url ? '<img src="'+d.qr_url+'" alt="QR">' : 'QR';
        document.getElementById('qaIdMeta').innerHTML =
          '<strong style="color:#166534;">&#10004; ' + escQa(d.student_name) + '</strong> <span class="badge badge-green">' + escQa(d.reg_status) + '</span><br>' +
          'Roll: <b>' + escQa(d.roll_no) + '</b> &bull; Reg No: <b>' + escQa(d.permanent_reg_no || '—') + '</b> &bull; Parent: <b>' + escQa(d.parent_name || '—') + '</b><br>' +
          'Course: <b>' + escQa(d.course_code) + ' (Sem ' + escQa(d.semester) + ')</b> &bull; Ready to save attendance only.';
        var t = d.totals || {};
        document.getElementById('qaStP').textContent = String(t.present || 0);
        document.getElementById('qaStL').textContent = String(t.late || 0);
        document.getElementById('qaStH').textContent = String(t.half_day || 0);
        document.getElementById('qaStA').textContent = String(t.absent || 0);
        document.getElementById('qaStY').textContent = String(d.year_pct || 0) + '%';
        document.getElementById('qaStO').textContent = String(t.percentage || 0) + '%';
        var wg = document.getElementById('qaWeekGrid');
        wg.innerHTML = '';
        (d.week || []).forEach(function (wd) {
          var div = document.createElement('div');
          div.className = 'qa-day' + (wd.is_sunday ? ' is-sun' : '');
          div.innerHTML = '<strong>'+escQa(wd.short)+'</strong><div style="font-size:0.62rem;color:#64748b;">'+escQa(wd.label)+'</div>' +
            '<select name="quick_week['+escQa(wd.date)+']">' +
            '<option value="">—</option>' +
            '<option value="Present"'+(wd.status==='Present'?' selected':'')+'>P</option>' +
            '<option value="Late"'+(wd.status==='Late'?' selected':'')+'>L</option>' +
            '<option value="Half Day"'+(wd.status==='Half Day'?' selected':'')+'>H</option>' +
            '<option value="Absent"'+(wd.status==='Absent'?' selected':'')+'>A</option>' +
            '</select>';
          wg.appendChild(div);
        });
        qaSave.disabled = !(d.student_id > 0);
        qaMsg.textContent = d.student_id > 0 ? ('✓ Loaded ' + d.student_name) : 'Student registration found, not in active students roster yet.';
        qaMsg.style.color = d.student_id > 0 ? '#15803d' : '#b45309';
      });
  }
  if (qaOpen) qaOpen.addEventListener('click', function () { qaModal.classList.add('is-open'); qaIn.focus(); });
  document.getElementById('qaCloseBtn').addEventListener('click', function () { qaModal.classList.remove('is-open'); });
  document.getElementById('qaCancelBtn').addEventListener('click', function () { qaModal.classList.remove('is-open'); });
  qaModal.addEventListener('click', function (e) { if (e.target === qaModal) qaModal.classList.remove('is-open'); });
  document.getElementById('qaLookupBtn').addEventListener('click', fetchQa);
  qaIn.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); fetchQa(); } });

  // Excel Undo / Redo (Ctrl+Z / Ctrl+Y) for Attendance cells & quick-fill buttons
  var aUndo = document.getElementById('attUndoBtn'), aRedo = document.getElementById('attRedoBtn');
  var aU = [], aR = [], aApplying = false;
  function aSnap() {
    var m = {};
    document.querySelectorAll('.ord-cell-sel').forEach(function (s) { if (s.name) m[s.name] = s.value; });
    return JSON.stringify(m);
  }
  function aApply(str) {
    aApplying = true;
    var m = JSON.parse(str || '{}');
    document.querySelectorAll('.ord-cell-sel').forEach(function (s) {
      if (!s.name) return;
      s.value = m[s.name] || '';
      s.setAttribute('data-st', s.value);
    });
    rows.forEach(function (tr) { recalcRow(tr); });
    aApplying = false; aSync();
  }
  function aSync() { if (aUndo) aUndo.disabled = aU.length <= 1; if (aRedo) aRedo.disabled = aR.length === 0; }
  function aPush() { if (aApplying) return; var c = aSnap(); if (aU.length && aU[aU.length-1]===c) return; aU.push(c); if (aU.length>40) aU.shift(); aR=[]; aSync(); }
  function aDoUndo() { if (aU.length <= 1) return; aR.push(aU.pop()); aApply(aU[aU.length - 1]); }
  function aDoRedo() { if (!aR.length) return; var n = aR.pop(); aU.push(n); aApply(n); }
  aPush();
  document.querySelectorAll('.ord-cell-sel').forEach(function (s) { s.addEventListener('change', aPush); });
  document.querySelectorAll('.ord-qbtn').forEach(function (b) { b.addEventListener('click', function () { setTimeout(aPush, 0); }); });
  if (aUndo) aUndo.addEventListener('click', aDoUndo);
  if (aRedo) aRedo.addEventListener('click', aDoRedo);
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z' && !e.shiftKey) { e.preventDefault(); aDoUndo(); }
    else if ((e.ctrlKey || e.metaKey) && (e.key.toLowerCase() === 'y' || (e.shiftKey && e.key.toLowerCase() === 'z'))) { e.preventDefault(); aDoRedo(); }
  });
})();
</script>
<?php
riit_render_footer();
