<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/razorpay.php';
require_once __DIR__ . '/includes/layout.php';

$user = riit_require_auth();
$isStudent = riit_is_student($user);
$isTeacher = riit_is_teacher($user);
$isAdmin = riit_is_admin($user);
$isPrincipal = riit_is_principal($user);

if (riit_is_guardian($user)) {
    riit_flash('error', 'Library Management is available for Students, Teachers, Admins & Principals.');
    riit_redirect('dashboard.php');
}

$canManage = ($isTeacher || $isAdmin);
$pdo = riit_db();
$userId = (int) ($user['id'] ?? 0);
$actorName = (string) ($user['full_name'] ?? $user['username'] ?? 'Staff');
$FINE_PER_DAY = 25.0; // ₹25 per overdue day (per RIIT policy)
$MEMBERSHIP_FEE = 200.0; // ₹200 annual library membership fee

function riit_lib_compute_fine(string $dueDate, string $returnDate, float $rate): float
{
    $dueTs = strtotime($dueDate);
    if ($dueTs === false) return 0.0;
    $endTs = ($returnDate !== '' && strtotime($returnDate) !== false) ? strtotime($returnDate) : strtotime(date('Y-m-d'));
    $daysLate = (int) floor(($endTs - $dueTs) / 86400);
    return $daysLate > 0 ? round($daysLate * $rate, 2) : 0.0;
}

// Teacher/Admin AJAX Auto-Lookup student by Reg No / Roll No (exact marksheet.php logic!)
if ($canManage && isset($_GET['action']) && $_GET['action'] === 'lookup') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string) ($_GET['reg'] ?? ''));
    if ($q === '') { echo json_encode(['ok' => false, 'error' => 'Enter Reg No or Roll No.']); exit; }
    $rQ = $pdo->prepare('SELECT r.*, c.code AS course_code FROM student_registrations r LEFT JOIN courses c ON c.id = r.course_id WHERE LOWER(r.permanent_reg_no)=LOWER(:q) OR LOWER(r.roll_no)=LOWER(:q) LIMIT 1');
    $rQ->execute([':q' => $q]);
    $reg = $rQ->fetch() ?: null;
    $roll = $reg ? (string) $reg['roll_no'] : $q;
    $sQ = $pdo->prepare('SELECT s.*, c.code AS course_code FROM students s LEFT JOIN courses c ON c.id = s.course_id WHERE LOWER(s.roll_no)=LOWER(?) LIMIT 1');
    $sQ->execute([$roll]);
    $stu = $sQ->fetch() ?: null;
    if (!$reg && !$stu) { echo json_encode(['ok' => false, 'error' => 'No student found for "' . $q . '".']); exit; }
    $photoUrl = '';
    $photoFallback = '';
    if ($reg) {
        $docs = json_decode((string) ($reg['documents_json'] ?? '{}'), true);
        if (is_array($docs) && !empty($docs['profile_photo']['path'])) {
            $photoUrl = 'view_upload.php?type=doc&field=profile_photo&reg_id=' . (int) $reg['id'];
        }
    }
    if ($stu && !empty($stu['profile_photo'])) {
        $photoFallback = 'view_upload.php?type=student_photo&sid=' . (int) $stu['id'];
        if ($photoUrl === '') $photoUrl = $photoFallback;
    }
    $rollNo = $stu ? (string) $stu['roll_no'] : (string) $reg['roll_no'];
    $permReg = $reg ? trim((string) ($reg['permanent_reg_no'] ?? '')) : $rollNo;
    $qrKey = $permReg !== '' ? $permReg : $rollNo;

    // Fetch exact books this student has taken + live ₹25/day overdue fine!
    $tbQ = $pdo->prepare('SELECT i.*, b.title, b.accession_no, b.course_code AS book_course FROM library_issues i JOIN library_books b ON b.id=i.book_id WHERE LOWER(i.roll_no)=LOWER(?) ORDER BY i.id DESC');
    $tbQ->execute([$rollNo]);
    $takenBooks = [];
    foreach ($tbQ->fetchAll() as $tb) {
        $lf = $tb['status'] === 'Issued'
            ? riit_lib_compute_fine((string) $tb['due_date'], '', $FINE_PER_DAY)
            : (float) $tb['fine_amount'];
        $isOverdue = ($tb['status'] === 'Issued' && $lf > 0);
        $takenBooks[] = [
            'id' => (int) $tb['id'],
            'issue_ref' => (string) $tb['issue_ref'],
            'title' => (string) $tb['title'],
            'accession_no' => (string) $tb['accession_no'],
            'issue_date' => (string) $tb['issue_date'],
            'due_date' => (string) $tb['due_date'],
            'status' => (string) $tb['status'],
            'fine' => $lf,
            'fine_status' => (string) $tb['fine_status'],
            'is_overdue' => $isOverdue,
        ];
    }

    echo json_encode([
        'ok' => true,
        'student_id' => $stu ? (int) $stu['id'] : 0,
        'user_id' => $reg ? (int) ($reg['user_id'] ?? 0) : 0,
        'student_name' => $stu ? (string) $stu['full_name'] : (string) $reg['full_name'],
        'roll_no' => $rollNo,
        'permanent_reg_no' => $permReg,
        'course_code' => $stu ? strtoupper((string) ($stu['course_code'] ?? 'BCA')) : strtoupper((string) ($reg['course_code'] ?? 'BCA')),
        'semester' => $stu ? (int) ($stu['semester'] ?? 1) : (int) ($reg['semester'] ?? 1),
        'photo_url' => $photoUrl,
        'photo_fallback' => $photoFallback,
        'qr_url' => 'qr.php?reg=' . urlencode($qrKey) . '&sig=' . urlencode(riit_slip_signature($qrKey, $rollNo)),
        'taken_books' => $takenBooks,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Staff CSV Export
if (!$isStudent && isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="RIIT_Library_Catalog.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Accession No', 'ISBN', 'Title', 'Author', 'Category', 'Publisher', 'Year', 'Shelf', 'Total Copies', 'Available', 'Price (INR)', 'Status']);
    foreach ($pdo->query('SELECT * FROM library_books ORDER BY accession_no ASC')->fetchAll() as $b) {
        fputcsv($out, [$b['accession_no'], $b['isbn'], $b['title'], $b['author'], $b['category'], $b['publisher'], $b['edition_year'], $b['shelf_code'], $b['total_copies'], $b['available_copies'], $b['price'], $b['status']]);
    }
    fclose($out);
    exit;
}

// POST Handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!riit_verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        riit_flash('error', 'Security token expired. Please try again.');
        riit_redirect('library.php');
    }
    $act = (string) ($_POST['form_action'] ?? '');

    // STUDENT: Create Razorpay Order for Library Membership (₹200) or Overdue Late Fine (₹25/day)
    if ($act === 'pay_membership' && $isStudent) {
        $amountPaise = (int) round($MEMBERSHIP_FEE * 100);
        $receipt = 'LIBM-' . $userId . '-' . time();
        $res = riit_razorpay_create_order($amountPaise, $receipt, ['type' => 'library_membership', 'user_id' => $userId]);
        if (empty($res['ok']) || empty($res['order_id'])) {
            riit_flash('error', 'Razorpay error: ' . ($res['error'] ?? 'Could not create payment order.'));
            riit_redirect('library.php');
        }
        $_SESSION['riit_lib_order'] = [
            'user_id' => $userId,
            'kind' => 'membership',
            'issue_id' => 0,
            'order_id' => (string) $res['order_id'],
            'amount_paise' => $amountPaise,
            'label' => 'RIIT Library Membership (' . date('Y') . ') — ' . ($user['full_name'] ?? $user['username']),
        ];
        riit_redirect('library.php?pay=1');
    }

    if ($act === 'pay_fine_online' && $isStudent) {
        $iid = (int) ($_POST['issue_id'] ?? 0);
        $iq = $pdo->prepare('SELECT i.*, b.title FROM library_issues i JOIN library_books b ON b.id=i.book_id WHERE i.id=? AND (i.user_id=? OR LOWER(i.roll_no)=LOWER(?)) LIMIT 1');
        $iq->execute([$iid, $userId, (string) ($user['username'] ?? '')]);
        $iss = $iq->fetch();
        if (!$iss) {
            riit_flash('error', 'Library issue record not found.');
            riit_redirect('library.php');
        }
        $fineRs = $iss['status'] === 'Issued'
            ? riit_lib_compute_fine((string) $iss['due_date'], '', $FINE_PER_DAY)
            : (float) $iss['fine_amount'];
        if ($fineRs <= 0) {
            riit_flash('error', 'No late fine due on this book.');
            riit_redirect('library.php');
        }
        $amountPaise = (int) round($fineRs * 100);
        $receipt = 'LIBF-' . $iid . '-' . time();
        $res = riit_razorpay_create_order($amountPaise, $receipt, ['type' => 'library_fine', 'issue_id' => $iid]);
        if (empty($res['ok']) || empty($res['order_id'])) {
            riit_flash('error', 'Razorpay error: ' . ($res['error'] ?? 'Could not create fine order.'));
            riit_redirect('library.php');
        }
        $_SESSION['riit_lib_order'] = [
            'user_id' => $userId,
            'kind' => 'fine',
            'issue_id' => $iid,
            'order_id' => (string) $res['order_id'],
            'amount_paise' => $amountPaise,
            'label' => 'RIIT Library Late Fine (₹25/day) — ' . $iss['title'] . ' (' . $iss['issue_ref'] . ')',
        ];
        riit_redirect('library.php?pay=1');
    }

    // STUDENT: Request to borrow a book
    if ($act === 'student_request' && $isStudent) {
        $bookId = (int) ($_POST['book_id'] ?? 0);
        $bq = $pdo->prepare('SELECT * FROM library_books WHERE id=? LIMIT 1');
        $bq->execute([$bookId]);
        $book = $bq->fetch();
        if (!$book || (int) $book['available_copies'] <= 0) {
            riit_flash('error', 'This book is currently out of stock.');
            riit_redirect('library.php');
        }
        $stu = riit_student_record($pdo, $user);
        $rollNo = (string) ($stu['roll_no'] ?? $user['username']);
        // Prevent duplicate open request/issue for same book
        $dup = $pdo->prepare("SELECT COUNT(*) FROM library_issues WHERE book_id=? AND LOWER(roll_no)=LOWER(?) AND status IN ('Requested','Issued')");
        $dup->execute([$bookId, $rollNo]);
        if ((int) $dup->fetchColumn() > 0) {
            riit_flash('error', 'You already have an active borrow/request for this book.');
            riit_redirect('library.php');
        }
        $issueRef = 'TMP-' . bin2hex(random_bytes(4));
        $issueDate = date('Y-m-d');
        $dueDate = date('Y-m-d', strtotime('+14 days'));
        $pdo->prepare('INSERT INTO library_issues (issue_ref, book_id, user_id, student_id, roll_no, student_name, issue_date, due_date, status, issued_by, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$issueRef, $bookId, $userId, $stu ? (int) $stu['id'] : null, $rollNo, (string) ($user['full_name'] ?? ''), $issueDate, $dueDate, 'Requested', 'Self-Request', 'Requested from Student Dashboard']);
        $nid = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE library_issues SET issue_ref=? WHERE id=?')->execute([sprintf('RIIT/LIB/%s/%05d', date('Y'), $nid), $nid]);
        riit_flash('success', "Borrow request submitted for \"{$book['title']}\". Collect once approved by Teacher/Librarian.");
        riit_redirect('library.php');
    }

    if (!$canManage) {
        riit_flash('error', 'Access denied: library management actions require Teacher or Admin privileges.');
        riit_redirect('library.php');
    }

    if ($act === 'save_book') {
        $bid = (int) ($_POST['book_id'] ?? 0);
        $acc = trim((string) ($_POST['accession_no'] ?? ''));
        $isbn = trim((string) ($_POST['isbn'] ?? ''));
        $titleIn = trim((string) ($_POST['title'] ?? ''));
        $author = trim((string) ($_POST['author'] ?? ''));
        $cat = trim((string) ($_POST['category'] ?? 'Computer Science'));
        $cCode = strtoupper(trim((string) ($_POST['course_code'] ?? 'BCA')));
        if (!in_array($cCode, ['BCA', 'BBA', 'ALL'], true)) $cCode = 'BCA';
        $pub = trim((string) ($_POST['publisher'] ?? ''));
        $yr = trim((string) ($_POST['edition_year'] ?? date('Y')));
        $shelf = trim((string) ($_POST['shelf_code'] ?? 'A-01'));
        $tot = max(1, (int) ($_POST['total_copies'] ?? 1));
        $avail = max(0, min($tot, (int) ($_POST['available_copies'] ?? $tot)));
        $price = max(0.0, (float) ($_POST['price'] ?? 0));
        $st = $avail > 0 ? 'Available' : 'Out of Stock';
        if ($acc === '' || $titleIn === '' || $author === '') {
            riit_flash('error', 'Accession No, Title & Author are required.');
            riit_redirect('library.php');
        }
        try {
            if ($bid > 0) {
                $pdo->prepare('UPDATE library_books SET accession_no=?, isbn=?, title=?, author=?, category=?, course_code=?, publisher=?, edition_year=?, shelf_code=?, total_copies=?, available_copies=?, price=?, status=? WHERE id=?')
                    ->execute([$acc, $isbn, $titleIn, $author, $cat, $cCode, $pub, $yr, $shelf, $tot, $avail, $price, $st, $bid]);
                riit_flash('success', "Updated book \"{$titleIn}\".");
            } else {
                $pdo->prepare('INSERT INTO library_books (accession_no, isbn, title, author, category, course_code, publisher, edition_year, shelf_code, total_copies, available_copies, price, status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$acc, $isbn, $titleIn, $author, $cat, $cCode, $pub, $yr, $shelf, $tot, $avail, $price, $st]);
                riit_flash('success', "Added book \"{$titleIn}\" ({$acc}) to catalog.");
            }
        } catch (Throwable $e) {
            riit_flash('error', 'Could not save book. Ensure Accession No is unique.');
        }
        riit_redirect('library.php');
    }

    if ($act === 'delete_book') {
        $bid = (int) ($_POST['book_id'] ?? 0);
        if ($bid > 0) {
            $pdo->prepare('DELETE FROM library_books WHERE id=?')->execute([$bid]);
            riit_flash('success', 'Book removed from library catalog.');
        }
        riit_redirect('library.php');
    }

    if ($act === 'issue_book') {
        $bookId = (int) ($_POST['book_id'] ?? 0);
        $sid = (int) ($_POST['student_id'] ?? 0);
        $uid = (int) ($_POST['user_id'] ?? 0);
        $roll = trim((string) ($_POST['roll_no'] ?? ''));
        $sName = trim((string) ($_POST['student_name'] ?? ''));
        $issueDate = trim((string) ($_POST['issue_date'] ?? date('Y-m-d')));
        $dueDate = trim((string) ($_POST['due_date'] ?? date('Y-m-d', strtotime('+14 days'))));
        if ($bookId <= 0 || $roll === '' || $sName === '') {
            riit_flash('error', 'Please Auto-Fetch a student and choose a book.');
            riit_redirect('library.php');
        }
        $bq = $pdo->prepare('SELECT * FROM library_books WHERE id=? LIMIT 1');
        $bq->execute([$bookId]);
        $book = $bq->fetch();
        if (!$book || (int) $book['available_copies'] <= 0) {
            riit_flash('error', 'Selected book has no available copies.');
            riit_redirect('library.php');
        }
        $pdo->beginTransaction();
        try {
            $tmpRef = 'TMP-' . bin2hex(random_bytes(4));
            $pdo->prepare('INSERT INTO library_issues (issue_ref, book_id, user_id, student_id, roll_no, student_name, issue_date, due_date, status, issued_by) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$tmpRef, $bookId, $uid > 0 ? $uid : null, $sid > 0 ? $sid : null, $roll, $sName, $issueDate, $dueDate, 'Issued', $actorName]);
            $nid = (int) $pdo->lastInsertId();
            $ref = sprintf('RIIT/LIB/%s/%05d', date('Y'), $nid);
            $pdo->prepare('UPDATE library_issues SET issue_ref=? WHERE id=?')->execute([$ref, $nid]);
            $newAvail = max(0, (int) $book['available_copies'] - 1);
            $pdo->prepare('UPDATE library_books SET available_copies=?, status=? WHERE id=?')
                ->execute([$newAvail, $newAvail > 0 ? 'Available' : 'Out of Stock', $bookId]);
            $pdo->commit();
            riit_flash('success', "Issued \"{$book['title']}\" to {$sName} ({$ref}) — Due: {$dueDate}.");
        } catch (Throwable $e) {
            $pdo->rollBack();
            riit_flash('error', 'Could not issue book.');
        }
        riit_redirect('library.php');
    }

    if ($act === 'approve_request') {
        $iid = (int) ($_POST['issue_id'] ?? 0);
        $iq = $pdo->prepare('SELECT i.*, b.available_copies, b.title FROM library_issues i JOIN library_books b ON b.id=i.book_id WHERE i.id=? LIMIT 1');
        $iq->execute([$iid]);
        $iss = $iq->fetch();
        if ($iss && $iss['status'] === 'Requested' && (int) $iss['available_copies'] > 0) {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE library_issues SET status='Issued', issue_date=?, due_date=?, issued_by=? WHERE id=?")
                ->execute([date('Y-m-d'), date('Y-m-d', strtotime('+14 days')), $actorName, $iid]);
            $na = max(0, (int) $iss['available_copies'] - 1);
            $pdo->prepare('UPDATE library_books SET available_copies=?, status=? WHERE id=?')
                ->execute([$na, $na > 0 ? 'Available' : 'Out of Stock', (int) $iss['book_id']]);
            $pdo->commit();
            riit_flash('success', "Approved borrow request for \"{$iss['title']}\" ({$iss['student_name']}).");
        }
        riit_redirect('library.php');
    }

    if ($act === 'reject_request') {
        $iid = (int) ($_POST['issue_id'] ?? 0);
        $pdo->prepare("UPDATE library_issues SET status='Rejected' WHERE id=? AND status='Requested'")->execute([$iid]);
        riit_flash('success', 'Borrow request rejected.');
        riit_redirect('library.php');
    }

    if ($act === 'return_book') {
        $iid = (int) ($_POST['issue_id'] ?? 0);
        $iq = $pdo->prepare('SELECT i.*, b.available_copies, b.total_copies, b.title FROM library_issues i JOIN library_books b ON b.id=i.book_id WHERE i.id=? LIMIT 1');
        $iq->execute([$iid]);
        $iss = $iq->fetch();
        if ($iss && $iss['status'] === 'Issued') {
            $retDate = date('Y-m-d');
            $fine = riit_lib_compute_fine((string) $iss['due_date'], $retDate, $FINE_PER_DAY);
            $fStat = $fine > 0 ? 'Pending' : 'None';
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE library_issues SET status='Returned', return_date=?, fine_amount=?, fine_status=? WHERE id=?")
                ->execute([$retDate, $fine, $fStat, $iid]);
            $na = min((int) $iss['total_copies'], (int) $iss['available_copies'] + 1);
            $pdo->prepare("UPDATE library_books SET available_copies=?, status='Available' WHERE id=?")->execute([$na, (int) $iss['book_id']]);
            $pdo->commit();
            riit_flash('success', "Returned \"{$iss['title']}\" from {$iss['student_name']}" . ($fine > 0 ? " — Late Fine: ₹{$fine}" : ' (On Time, ₹0 fine)'));
        }
        riit_redirect('library.php');
    }

    if ($act === 'pay_fine') {
        $iid = (int) ($_POST['issue_id'] ?? 0);
        $pdo->prepare("UPDATE library_issues SET fine_status='Paid' WHERE id=?")->execute([$iid]);
        riit_flash('success', 'Library fine marked as Paid.');
        riit_redirect('library.php');
    }
}

$books = $pdo->query('SELECT * FROM library_books ORDER BY title ASC')->fetchAll();
$categories = array_values(array_unique(array_column($books, 'category')));
sort($categories);

$ownStu = $isStudent ? riit_student_record($pdo, $user) : null;
$ownRoll = $ownStu ? (string) $ownStu['roll_no'] : (string) $user['username'];

if ($isStudent) {
    $isQ = $pdo->prepare('SELECT i.*, b.title, b.accession_no, b.author, b.shelf_code FROM library_issues i JOIN library_books b ON b.id=i.book_id WHERE i.user_id=? OR LOWER(i.roll_no)=LOWER(?) ORDER BY i.id DESC');
    $isQ->execute([$userId, $ownRoll]);
    $issues = $isQ->fetchAll();
} else {
    $issues = $pdo->query('SELECT i.*, b.title, b.accession_no, b.author, b.shelf_code FROM library_issues i JOIN library_books b ON b.id=i.book_id ORDER BY i.id DESC')->fetchAll();
}

$kpiTitles = count($books);
$kpiAvail = 0; $kpiTotalCopies = 0;
foreach ($books as $b) { $kpiAvail += (int) $b['available_copies']; $kpiTotalCopies += (int) $b['total_copies']; }
$kpiIssued = 0; $kpiPendingReq = 0; $kpiFine = 0.0;
foreach ($issues as $ir) {
    if ($ir['status'] === 'Issued') {
        $kpiIssued++;
        $kpiFine += riit_lib_compute_fine((string) $ir['due_date'], '', $FINE_PER_DAY);
    } elseif ($ir['status'] === 'Requested') {
        $kpiPendingReq++;
    } elseif ($ir['fine_status'] === 'Pending') {
        $kpiFine += (float) $ir['fine_amount'];
    }
}

$hasMembership = false;
$membershipPayId = '';
if ($isStudent) {
    $mpQ = $pdo->prepare("SELECT payment_id FROM payments WHERE user_id=? AND payment_type='library_membership' AND status='paid' ORDER BY id DESC LIMIT 1");
    $mpQ->execute([$userId]);
    $mpRow = $mpQ->fetchColumn();
    if ($mpRow) { $hasMembership = true; $membershipPayId = (string) $mpRow; }
}
$pendingLibOrder = ($isStudent && isset($_GET['pay']) && !empty($_SESSION['riit_lib_order']['order_id'])) ? $_SESSION['riit_lib_order'] : null;

riit_render_header(
    'Library Management',
    'library',
    $user,
    $isStudent
        ? 'My borrowed books, annual membership & online fine payment (₹25/day overdue)'
        : 'Advance Library Management: Catalog, Reg No Auto-Fetch Issue, Returns & Fine Tracker (₹25/day)'
);
?>
<style>
  .lib-wrap { display: flex; flex-direction: column; gap: 14px; }
  .lib-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 11px; }
  .lib-kpi { background: #fff; border: 1px solid #e6eceb; border-radius: 14px; padding: 13px 15px; }
  .lib-kpi-lbl { font-size: 0.71rem; color: #647574; font-weight: 600; }
  .lib-kpi-val { font-size: 1.38rem; font-weight: 800; color: #163d3b; margin-top: 2px; }
  .lib-card { background: #fff; border: 1px solid #e6eceb; border-radius: 15px; overflow: hidden; }
  .lib-bar { background: #205856; color: #fff; padding: 8px 14px; display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 0.8rem; font-weight: 700; }
  .lib-tools { background: #f4f8f7; border-bottom: 1px solid #dce6e5; padding: 8px 12px; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  .lib-tools input, .lib-tools select { height: 30px; border: 1px solid #cddbd9; border-radius: 6px; padding: 0 9px; font-size: 0.76rem; background: #fff; color: #132625; }
  .lib-sc { width: 100%; overflow-x: auto; max-height: 400px; overflow-y: auto; }
  table.lib-t { width: 100%; min-width: 820px; border-collapse: collapse; font-size: 0.75rem; }
  table.lib-t th, table.lib-t td { border: 1px solid #e1eae9; padding: 7px 9px; vertical-align: middle; }
  table.lib-t thead th { background: #eef4f3; color: #163d3b; font-weight: 800; font-size: 0.69rem; text-align: left; }
  .lib-btn { height: 31px; padding: 0 12px; border-radius: 8px; border: 0; background: #205856; color: #fff; font-family: inherit; font-size: 0.74rem; font-weight: 700; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; }
  .lib-btn:hover { background: #163d3b; }
  .lib-out { height: 29px; padding: 0 10px; border-radius: 7px; border: 1px solid #cddbd9; background: #fff; color: #205856; font-family: inherit; font-size: 0.72rem; font-weight: 700; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; }
  .lib-pill { display: inline-flex; padding: 2px 8px; border-radius: 999px; font-size: 0.66rem; font-weight: 700; }
  .lib-ok { background: #dcfce7; color: #166534; }
  .lib-warn { background: #fef3c7; color: #92400e; }
  .lib-red { background: #fee2e2; color: #991b1b; }
  .lib-blue { background: #dff3f0; color: #163d3b; }
  .lib-modal { position: fixed; inset: 0; z-index: 99; display: none; align-items: center; justify-content: center; padding: 12px; background: rgba(19, 51, 50, 0.55); backdrop-filter: blur(4px); }
  .lib-modal.is-open { display: flex; }
  .lib-mcard { width: 100%; max-width: 640px; max-height: 92vh; overflow-y: auto; background: #fff; border-radius: 14px; border: 1.5px solid #205856; box-shadow: 0 24px 56px rgba(17,50,48,0.28); }
  .lib-fgrid { display: grid; grid-template-columns: 1fr 1fr; gap: 9px; padding: 14px; }
  .lib-f label { display: block; font-size: 0.68rem; font-weight: 700; color: #163d3b; margin-bottom: 3px; }
  .lib-f input, .lib-f select { width: 100%; height: 32px; border: 1px solid #cddbd9; border-radius: 6px; padding: 0 8px; font-size: 0.78rem; box-sizing: border-box; }
  @media (max-width: 820px) { .lib-kpis { grid-template-columns: repeat(2, 1fr); } .lib-fgrid { grid-template-columns: 1fr; } }
</style>

<div class="lib-wrap">
  <section class="lib-kpis">
    <article class="lib-kpi"><div class="lib-kpi-lbl">Catalog Titles</div><div class="lib-kpi-val"><?= e((string) $kpiTitles) ?></div></article>
    <article class="lib-kpi"><div class="lib-kpi-lbl">Available Copies</div><div class="lib-kpi-val" style="color:#15803d;"><?= e((string) $kpiAvail) ?> <span style="font-size:0.78rem;color:#647574;">/ <?= e((string) $kpiTotalCopies) ?></span></div></article>
    <article class="lib-kpi"><div class="lib-kpi-lbl"><?= $isStudent ? 'My Issued Books' : 'Currently Issued' ?></div><div class="lib-kpi-val"><?= e((string) $kpiIssued) ?><?= $kpiPendingReq > 0 ? (' <span class="lib-pill lib-warn">' . e((string) $kpiPendingReq) . ' req</span>') : '' ?></div></article>
    <article class="lib-kpi"><div class="lib-kpi-lbl">Pending / Live Fine (&#8377;25/day)</div><div class="lib-kpi-val" style="color:<?= $kpiFine > 0 ? '#b91c1c' : '#15803d' ?>;">&#8377;<?= e(number_format($kpiFine, 2)) ?></div></article>
  </section>

  <?php if ($isStudent): ?>
    <!-- Student Library Membership Payment Card (Razorpay Online Integration) -->
    <section class="lib-card" style="border-left:4px solid #205856;">
      <div style="padding:13px 16px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <div>
          <strong style="color:#163d3b;font-size:0.9rem;">&#128179; Library Membership &amp; Late Fine Rule</strong>
          <div style="font-size:0.76rem;color:#536b6a;margin-top:2px;">
            Annual Membership Fee: <strong>&#8377;<?= e(number_format($MEMBERSHIP_FEE, 2)) ?></strong> &bull;
            Overdue Fine after Due Date: <strong style="color:#b91c1c;">&#8377;25 / day</strong> &bull;
            Online Payment via <strong>Razorpay</strong>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <?php if ($hasMembership): ?>
            <span class="lib-pill lib-ok" style="padding:5px 12px;font-size:0.74rem;">&#10004; Membership Paid (<?= e($membershipPayId) ?>)</span>
          <?php else: ?>
            <form method="post" action="library.php" style="display:inline;">
              <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="pay_membership">
              <button type="submit" class="lib-btn">&#128179; Pay Membership &#8377;<?= e(number_format($MEMBERSHIP_FEE, 0)) ?> (Razorpay)</button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <?php if ($pendingLibOrder !== null): ?>
      <section class="lib-card" style="background:#f0fdf4;border:1.5px solid #16a34a;padding:14px 16px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
          <div>
            <strong style="color:#14532d;">Order Ready: <?= e((string) $pendingLibOrder['label']) ?></strong>
            <div style="font-size:0.78rem;color:#166534;">Amount Payable: <strong>&#8377;<?= e(number_format(((int) $pendingLibOrder['amount_paise']) / 100, 2)) ?></strong></div>
          </div>
          <button type="button" id="rzpLibPayBtn" class="lib-btn" style="background:#166534;">Proceed to Razorpay Checkout &rarr;</button>
        </div>
        <form id="rzpLibVerifyForm" method="post" action="razorpay_library_verify.php" style="display:none;">
          <?= riit_csrf_field() ?>
          <input type="hidden" name="razorpay_order_id" id="rl_order">
          <input type="hidden" name="razorpay_payment_id" id="rl_pay">
          <input type="hidden" name="razorpay_signature" id="rl_sig">
        </form>
        <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
        <script>
          (function(){
            var btn=document.getElementById('rzpLibPayBtn'); if(!btn) return;
            function openLibRzp(){
              if(typeof Razorpay==='undefined'){ alert('Razorpay Checkout failed to load. Please check internet connection and refresh.'); return; }
              var rzp=new Razorpay({
                key: <?= json_encode(riit_razorpay_key_id()) ?>,
                amount: <?= (int) $pendingLibOrder['amount_paise'] ?>,
                currency: 'INR',
                name: <?= json_encode(RIIT_SHORT_NAME . ' Library') ?>,
                description: <?= json_encode((string) $pendingLibOrder['label']) ?>,
                order_id: <?= json_encode((string) $pendingLibOrder['order_id']) ?>,
                prefill: { name: <?= json_encode((string) ($user['full_name'] ?? '')) ?>, email: <?= json_encode((string) ($user['email'] ?? '')) ?> },
                theme: { color: '#205856' },
                handler: function(res){
                  document.getElementById('rl_order').value = res.razorpay_order_id || <?= json_encode((string) $pendingLibOrder['order_id']) ?>;
                  document.getElementById('rl_pay').value = res.razorpay_payment_id;
                  document.getElementById('rl_sig').value = res.razorpay_signature;
                  document.getElementById('rzpLibVerifyForm').submit();
                }
              });
              rzp.open();
            }
            btn.addEventListener('click', openLibRzp);
            setTimeout(openLibRzp, 250);
          })();
        </script>
      </section>
    <?php endif; ?>
  <?php endif; ?>

  <!-- Staff Quick Actions -->
  <?php if ($canManage): ?>
    <div style="display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;">
      <a href="library.php?export=csv" class="lib-out">&#8681; Export Catalog CSV</a>
      <button type="button" id="libIssueOpen" class="lib-btn" style="background:#163d3b;">&#128228; Issue Book (By Reg No)</button>
      <button type="button" id="libAddOpen" class="lib-btn">+ Add New Book</button>
    </div>
  <?php endif; ?>

  <!-- Book Catalog Table (Teacher / Admin / Principal full control; hidden for Students so Students only see their taken books!) -->
  <?php if (!$isStudent): ?>
  <section class="lib-card">
    <div class="lib-bar">
      <span>&#128218; Digital Library Book Catalog (Excel View)</span>
      <span style="font-size:0.69rem;opacity:0.9;">=COUNTA(B2:B<?= e((string) max(2, count($books) + 1)) ?>) &rarr; <?= e((string) count($books)) ?> title(s)</span>
    </div>
    <div class="lib-tools">
      <input type="text" id="libSearch" placeholder="Search Title / Author / ISBN / Accession..." style="flex:1;min-width:210px;">
      <select id="libCourse">
        <option value="">All Courses (BCA &amp; BBA)</option>
        <option value="BCA">BCA Books</option>
        <option value="BBA">BBA Books</option>
        <option value="ALL">Common / All</option>
      </select>
      <select id="libCat">
        <option value="">All Categories</option>
        <?php foreach ($categories as $cat): ?><option value="<?= e($cat) ?>"><?= e($cat) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div style="display:flex;border-bottom:1px solid #cddbd9;background:#fff;font-size:0.71rem;">
      <span style="width:62px;background:#e8f1f0;border-right:1px solid #cddbd9;padding:3px 6px;font-weight:700;text-align:center;">A1:H<?= e((string) max(2, count($books) + 1)) ?></span>
      <span style="width:28px;border-right:1px solid #cddbd9;padding:3px 0;text-align:center;color:#205856;font-style:italic;font-weight:800;">fx</span>
      <span style="flex:1;padding:3px 9px;font-family:Consolas,monospace;color:#334155;" id="libFx">=COUNTA(B2:B<?= e((string) max(2, count($books) + 1)) ?>) &rarr; <?= e((string) count($books)) ?> book(s) (Excel Data Form View)</span>
    </div>
    <div class="lib-sc">
      <table class="lib-t">
        <thead>
          <tr style="background:#e5e7eb;font-size:0.63rem;color:#374151;"><th style="text-align:center;"></th><th>A</th><th>B</th><th>C</th><th>D</th><th>E</th><th>F</th><th>G</th><th>H</th></tr>
          <tr><th style="width:28px;text-align:center;">#</th><th>Acc. No</th><th>Book Title &amp; Author</th><th>Course</th><th>Category</th><th>Shelf</th><th>Copies</th><th>Status</th><th style="text-align:right;">Action</th></tr>
        </thead>
        <tbody>
          <?php $lrn = 2; foreach ($books as $b):
            $avail = (int) $b['available_copies'];
            $bc = strtoupper((string) ($b['course_code'] ?? 'BCA'));
            $blob = strtolower($b['accession_no'].' '.$b['title'].' '.$b['author'].' '.$b['isbn'].' '.$b['category'].' '.$bc);
            $bJson = htmlspecialchars(json_encode($b, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
          ?>
            <tr class="js-lib-row" data-search="<?= e($blob) ?>" data-cat="<?= e($b['category']) ?>" data-course="<?= e($bc) ?>">
              <td style="background:#eef4f3;text-align:center;font-weight:700;font-size:0.65rem;color:#536b6a;"><?= e((string) $lrn++) ?></td>
              <td style="white-space:nowrap;"><strong><?= e($b['accession_no']) ?></strong><div style="font-size:0.64rem;color:#647574;"><?= e($b['isbn']) ?></div></td>
              <td><strong><?= e($b['title']) ?></strong><div style="font-size:0.68rem;color:#647574;"><?= e($b['author']) ?> &bull; <?= e($b['publisher']) ?> (<?= e($b['edition_year']) ?>)</div></td>
              <td style="text-align:center;"><span class="lib-pill lib-blue"><?= e($bc) ?></span></td>
              <td><span class="lib-pill lib-blue"><?= e($b['category']) ?></span></td>
              <td style="text-align:center;font-weight:700;"><?= e($b['shelf_code']) ?></td>
              <td style="text-align:center;"><strong><?= e((string) $avail) ?></strong> / <?= e((string) $b['total_copies']) ?></td>
              <td><span class="lib-pill <?= $avail > 0 ? 'lib-ok' : 'lib-red' ?>"><?= $avail > 0 ? 'Available' : 'Out of Stock' ?></span></td>
              <td style="text-align:right;white-space:nowrap;">
                <?php if ($isStudent): ?>
                  <?php if ($avail > 0): ?>
                    <form method="post" action="library.php" style="display:inline;">
                      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="student_request"><input type="hidden" name="book_id" value="<?= e((string) $b['id']) ?>">
                      <button type="submit" class="lib-btn" style="height:25px;padding:0 10px;font-size:0.69rem;">Request Book</button>
                    </form>
                  <?php else: ?>
                    <span style="font-size:0.68rem;color:#94a3b8;">Unavailable</span>
                  <?php endif; ?>
                <?php elseif ($canManage): ?>
                  <button type="button" class="lib-out js-book-edit" data-book="<?= $bJson ?>" style="height:25px;padding:0 8px;font-size:0.68rem;">Edit</button>
                  <form method="post" action="library.php" style="display:inline;" onsubmit="return confirm('Delete this book?');">
                    <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="delete_book"><input type="hidden" name="book_id" value="<?= e((string) $b['id']) ?>">
                    <button type="submit" class="lib-out" style="height:25px;padding:0 7px;font-size:0.68rem;color:#b91c1c;">Del</button>
                  </form>
                <?php else: ?>
                  <span style="font-size:0.68rem;color:#647574;">View Only</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
  <?php endif; ?>

  <!-- Issued Books, Borrow Requests & Auto Fine Tracker -->
  <section class="lib-card">
    <div class="lib-bar" style="background:#163d3b;">
      <span>&#128220; <?= $isStudent ? 'My Taken Library Books (Only Your Books)' : 'Issued Books, Borrow Requests &amp; Fine Ledger (&#8377;25/day Late)' ?></span>
      <span style="font-size:0.69rem;"><?= e((string) count($issues)) ?> record(s)</span>
    </div>
    <div class="lib-sc">
      <table class="lib-t">
        <thead>
          <tr><th>Ref No</th><th>Book</th><?= $isStudent ? '' : '<th>Student</th>' ?><th>Issue / Due</th><th>Return</th><th>Status</th><th>Fine (&#8377;25/day)</th><th style="text-align:right;">Action</th></tr>
        </thead>
        <tbody>
          <?php if (empty($issues)): ?>
            <tr><td colspan="<?= $isStudent ? 7 : 8 ?>" style="text-align:center;padding:20px;color:#647574;"><?= $isStudent ? 'You have not taken any books from the library yet.' : 'No borrow or issue records yet.' ?></td></tr>
          <?php else: ?>
            <?php foreach ($issues as $ir):
              $liveFine = $ir['status'] === 'Issued'
                  ? riit_lib_compute_fine((string) $ir['due_date'], '', $FINE_PER_DAY)
                  : (float) $ir['fine_amount'];
              $pCls = match ((string) $ir['status']) {
                  'Issued' => 'lib-blue', 'Returned' => 'lib-ok', 'Requested' => 'lib-warn', default => 'lib-red',
              };
            ?>
              <tr>
                <td style="white-space:nowrap;"><strong><?= e($ir['issue_ref']) ?></strong></td>
                <td><strong><?= e($ir['title']) ?></strong><div style="font-size:0.64rem;color:#647574;"><?= e($ir['accession_no']) ?> &bull; Shelf <?= e($ir['shelf_code']) ?></div></td>
                <?php if (!$isStudent): ?><td><strong><?= e($ir['student_name']) ?></strong><div style="font-size:0.64rem;color:#647574;"><?= e($ir['roll_no']) ?></div></td><?php endif; ?>
                <td style="white-space:nowrap;font-size:0.7rem;">Issued: <?= e($ir['issue_date']) ?><br><strong>Due: <?= e($ir['due_date']) ?></strong></td>
                <td style="white-space:nowrap;"><?= e($ir['return_date'] ?: '—') ?></td>
                <td><span class="lib-pill <?= e($pCls) ?>"><?= e($ir['status']) ?></span></td>
                <td style="font-weight:700;color:<?= $liveFine > 0 ? '#b91c1c' : '#15803d' ?>;">
                  &#8377;<?= e(number_format($liveFine, 2)) ?>
                  <?php if ($ir['fine_status'] === 'Paid'): ?><div style="font-size:0.62rem;color:#15803d;">Paid</div><?php endif; ?>
                </td>
                <td style="text-align:right;white-space:nowrap;">
                  <?php if ($isStudent): ?>
                    <?php if ($liveFine > 0 && $ir['fine_status'] !== 'Paid'): ?>
                      <form method="post" action="library.php" style="display:inline;"><?= riit_csrf_field() ?><input type="hidden" name="form_action" value="pay_fine_online"><input type="hidden" name="issue_id" value="<?= e((string) $ir['id']) ?>"><button type="submit" class="lib-btn" style="height:24px;padding:0 9px;font-size:0.66rem;">Pay Fine (&#8377;<?= e(number_format($liveFine, 0)) ?>)</button></form>
                    <?php else: ?>
                      <span style="font-size:0.66rem;color:#647574;"><?= $ir['fine_status'] === 'Paid' ? 'Paid' : 'No Due' ?></span>
                    <?php endif; ?>
                  <?php elseif ($canManage): ?>
                    <?php if ($ir['status'] === 'Requested'): ?>
                      <form method="post" action="library.php" style="display:inline;"><?= riit_csrf_field() ?><input type="hidden" name="form_action" value="approve_request"><input type="hidden" name="issue_id" value="<?= e((string) $ir['id']) ?>"><button type="submit" class="lib-btn" style="height:24px;padding:0 8px;font-size:0.66rem;">Approve</button></form>
                      <form method="post" action="library.php" style="display:inline;"><?= riit_csrf_field() ?><input type="hidden" name="form_action" value="reject_request"><input type="hidden" name="issue_id" value="<?= e((string) $ir['id']) ?>"><button type="submit" class="lib-out" style="height:24px;padding:0 7px;font-size:0.66rem;color:#b91c1c;">Reject</button></form>
                    <?php elseif ($ir['status'] === 'Issued'): ?>
                      <form method="post" action="library.php" style="display:inline;"><?= riit_csrf_field() ?><input type="hidden" name="form_action" value="return_book"><input type="hidden" name="issue_id" value="<?= e((string) $ir['id']) ?>"><button type="submit" class="lib-btn" style="height:24px;padding:0 8px;font-size:0.66rem;">Mark Returned</button></form>
                    <?php elseif ($ir['fine_status'] === 'Pending' && (float) $ir['fine_amount'] > 0): ?>
                      <form method="post" action="library.php" style="display:inline;"><?= riit_csrf_field() ?><input type="hidden" name="form_action" value="pay_fine"><input type="hidden" name="issue_id" value="<?= e((string) $ir['id']) ?>"><button type="submit" class="lib-out" style="height:24px;padding:0 8px;font-size:0.66rem;color:#15803d;">Mark Fine Paid</button></form>
                    <?php else: ?>
                      <span style="font-size:0.66rem;color:#94a3b8;">Closed</span>
                    <?php endif; ?>
                  <?php else: ?>
                    <span style="font-size:0.66rem;color:#647574;">View Only</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </section>
</div>

<?php if ($canManage): ?>
<!-- Add / Edit Book Modal -->
<div id="libBookModal" class="lib-modal" role="dialog" aria-modal="true">
  <div class="lib-mcard">
    <div class="lib-bar"><span id="lbTitle">Add New Book</span><button type="button" id="lbClose" style="border:0;background:rgba(255,255,255,0.2);color:#fff;width:26px;height:26px;border-radius:5px;cursor:pointer;">&times;</button></div>
    <form method="post" action="library.php">
      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="save_book"><input type="hidden" name="book_id" id="lb_id" value="0">
      <div class="lib-fgrid">
        <div class="lib-f"><label>Accession No *</label><input name="accession_no" id="lb_acc" required placeholder="ACC-1011"></div>
        <div class="lib-f"><label>ISBN</label><input name="isbn" id="lb_isbn"></div>
        <div class="lib-f" style="grid-column:1/-1;"><label>Book Title *</label><input name="title" id="lb_title" required></div>
        <div class="lib-f"><label>Author *</label><input name="author" id="lb_author" required></div>
        <div class="lib-f"><label>Category</label><input name="category" id="lb_cat" value="Programming"></div>
        <div class="lib-f"><label>Course (BCA / BBA)</label><select name="course_code" id="lb_course"><option value="BCA">BCA</option><option value="BBA">BBA</option><option value="ALL">All Courses</option></select></div>
        <div class="lib-f"><label>Publisher</label><input name="publisher" id="lb_pub"></div>
        <div class="lib-f"><label>Edition Year</label><input name="edition_year" id="lb_yr" value="<?= e(date('Y')) ?>"></div>
        <div class="lib-f"><label>Shelf Code</label><input name="shelf_code" id="lb_shelf" value="A-01"></div>
        <div class="lib-f"><label>Price (&#8377;)</label><input name="price" id="lb_price" type="number" step="0.01" value="0"></div>
        <div class="lib-f"><label>Total Copies</label><input name="total_copies" id="lb_tot" type="number" min="1" value="5"></div>
        <div class="lib-f"><label>Available Copies</label><input name="available_copies" id="lb_avail" type="number" min="0" value="5"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;padding:10px 14px;border-top:1px solid #e1eae9;">
        <button type="button" id="lbCancel" class="lib-out">Cancel</button>
        <button type="submit" class="lib-btn">Save Book</button>
      </div>
    </form>
  </div>
</div>

<!-- Issue Book Modal (Auto-Fetch by Reg No — Photo + QR!) -->
<div id="libIssueModal" class="lib-modal" role="dialog" aria-modal="true">
  <div class="lib-mcard">
    <div class="lib-bar"><span>&#128228; Issue Book by Student Registration No</span><button type="button" id="liClose" style="border:0;background:rgba(255,255,255,0.2);color:#fff;width:26px;height:26px;border-radius:5px;cursor:pointer;">&times;</button></div>
    <div style="display:flex;gap:8px;padding:10px 14px;background:#f4f8f7;border-bottom:1px solid #dce6e5;flex-wrap:wrap;align-items:center;">
      <input id="liLookupIn" type="text" placeholder="Enter Reg No or Roll No..." style="flex:1;min-width:200px;height:32px;border:1px solid #cddbd9;border-radius:6px;padding:0 10px;font-size:0.78rem;">
      <button type="button" id="liLookupBtn" class="lib-btn">Auto-Fetch</button>
      <span id="liMsg" style="font-size:0.72rem;font-weight:600;color:#647574;"></span>
    </div>
    <div id="liPreview" style="display:none;gap:10px;align-items:center;padding:9px 14px;background:#f0fdf4;border-bottom:1px solid #86efac;font-size:0.75rem;"></div>
    <div id="liTakenBox" style="display:none;padding:9px 14px;background:#fff;border-bottom:1px solid #dce6e5;font-size:0.73rem;"></div>
    <form method="post" action="library.php">
      <?= riit_csrf_field() ?><input type="hidden" name="form_action" value="issue_book">
      <input type="hidden" name="student_id" id="li_sid" value="0">
      <input type="hidden" name="user_id" id="li_uid" value="0">
      <div class="lib-fgrid">
        <div class="lib-f"><label>Roll No *</label><input name="roll_no" id="li_roll" required readonly></div>
        <div class="lib-f"><label>Student Name *</label><input name="student_name" id="li_name" required readonly></div>
        <div class="lib-f" style="grid-column:1/-1;">
          <label>Select Available Book (auto-sorted by student course: BCA / BBA) *</label>
          <select name="book_id" id="li_book_sel" required>
            <?php foreach ($books as $b): if ((int) $b['available_copies'] <= 0) continue; ?>
              <option value="<?= e((string) $b['id']) ?>" data-course="<?= e(strtoupper((string) ($b['course_code'] ?? 'BCA'))) ?>">[<?= e(strtoupper((string) ($b['course_code'] ?? 'BCA'))) ?>] <?= e($b['accession_no'] . ' — ' . $b['title'] . ' (' . $b['available_copies'] . ' left)') ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="lib-f"><label>Issue Date</label><input name="issue_date" type="date" value="<?= e(date('Y-m-d')) ?>"></div>
        <div class="lib-f"><label>Due Date (+14 Days)</label><input name="due_date" type="date" value="<?= e(date('Y-m-d', strtotime('+14 days'))) ?>"></div>
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;padding:10px 14px;border-top:1px solid #e1eae9;">
        <button type="button" id="liCancel" class="lib-out">Cancel</button>
        <button type="submit" id="liSave" class="lib-btn" disabled>Issue Book</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
  var q = document.getElementById('libSearch'), c = document.getElementById('libCat'), cr = document.getElementById('libCourse');
  function flt() {
    var qv = (q ? q.value : '').trim().toLowerCase(), cv = c ? c.value : '', crv = cr ? cr.value : '', vis = 0;
    document.querySelectorAll('.js-lib-row').forEach(function (tr) {
      var ok = (!qv || (tr.getAttribute('data-search')||'').indexOf(qv)!==-1)
            && (!cv || tr.getAttribute('data-cat')===cv)
            && (!crv || tr.getAttribute('data-course')===crv || tr.getAttribute('data-course')==='ALL');
      tr.style.display = ok ? '' : 'none';
      if (ok) vis++;
    });
    var fx = document.getElementById('libFx');
    if (fx) fx.textContent = '=COUNTA(B2:B' + (vis + 1) + ') → ' + vis + ' matching book(s)';
  }
  if (q) q.addEventListener('input', flt);
  if (c) c.addEventListener('change', flt);
  if (cr) cr.addEventListener('change', flt);

  var bm = document.getElementById('libBookModal'), im = document.getElementById('libIssueModal');
  if (bm) {
    document.getElementById('libAddOpen').addEventListener('click', function () {
      document.getElementById('lbTitle').textContent = 'Add New Book';
      document.getElementById('lb_id').value = '0';
      ['lb_acc','lb_isbn','lb_title','lb_author','lb_pub'].forEach(function(i){document.getElementById(i).value='';});
      bm.classList.add('is-open');
    });
    document.querySelectorAll('.js-book-edit').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var b = JSON.parse(btn.getAttribute('data-book') || '{}');
        document.getElementById('lbTitle').textContent = 'Edit Book — ' + (b.accession_no || '');
        document.getElementById('lb_id').value = String(b.id || 0);
        document.getElementById('lb_acc').value = b.accession_no || '';
        document.getElementById('lb_isbn').value = b.isbn || '';
        document.getElementById('lb_title').value = b.title || '';
        document.getElementById('lb_author').value = b.author || '';
        document.getElementById('lb_cat').value = b.category || '';
        if (document.getElementById('lb_course')) document.getElementById('lb_course').value = (b.course_code || 'BCA').toUpperCase();
        document.getElementById('lb_pub').value = b.publisher || '';
        document.getElementById('lb_yr').value = b.edition_year || '';
        document.getElementById('lb_shelf').value = b.shelf_code || '';
        document.getElementById('lb_price').value = String(b.price || 0);
        document.getElementById('lb_tot').value = String(b.total_copies || 1);
        document.getElementById('lb_avail').value = String(b.available_copies || 0);
        bm.classList.add('is-open');
      });
    });
    ['lbClose','lbCancel'].forEach(function(id){document.getElementById(id).addEventListener('click',function(){bm.classList.remove('is-open');});});
  }
  if (im) {
    document.getElementById('libIssueOpen').addEventListener('click', function () { im.classList.add('is-open'); document.getElementById('liLookupIn').focus(); });
    ['liClose','liCancel'].forEach(function(id){document.getElementById(id).addEventListener('click',function(){im.classList.remove('is-open');});});
    function doLibFetch() {
      var v = (document.getElementById('liLookupIn').value || '').trim();
      var msg = document.getElementById('liMsg');
      if (!v) { msg.textContent = 'Enter Reg No first.'; msg.style.color = '#b91c1c'; return; }
      fetch('library.php?action=lookup&reg=' + encodeURIComponent(v), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d || !d.ok) { msg.textContent = (d && d.error) || 'Not found'; msg.style.color = '#b91c1c'; document.getElementById('liSave').disabled = true; return; }
          document.getElementById('li_sid').value = String(d.student_id || 0);
          document.getElementById('li_uid').value = String(d.user_id || 0);
          document.getElementById('li_roll').value = d.roll_no || '';
          document.getElementById('li_name').value = d.student_name || '';
          var pv = document.getElementById('liPreview');
          pv.style.display = 'flex';
          var pSrc = d.photo_url ? (d.photo_url + '&t=' + Date.now()) : '';
          var fbSrc = d.photo_fallback ? (d.photo_fallback + '&t=' + Date.now()) : '';
          var imgHtml = pSrc
            ? '<img src="'+pSrc+'" onerror="'+(fbSrc ? "this.onerror=null;this.src='"+fbSrc+"'" : "this.style.display='none'")+'" style="width:44px;height:54px;object-fit:cover;border-radius:5px;border:1.5px solid #205856;display:block;flex-shrink:0;">'
            : '<div style="width:44px;height:54px;border-radius:5px;border:1.5px solid #205856;display:flex;align-items:center;justify-content:center;font-weight:800;color:#205856;background:#fff;flex-shrink:0;">'+(d.student_name||'?').charAt(0).toUpperCase()+'</div>';
          pv.innerHTML = imgHtml +
            '<img src="'+d.qr_url+'" style="width:48px;height:48px;border:1px solid #cbd5e1;border-radius:5px;background:#fff;flex-shrink:0;">' +
            '<div><strong style="color:#166534;">&#10004; '+d.student_name+'</strong><br>'+d.roll_no+' &bull; Reg: '+(d.permanent_reg_no||'—')+' &bull; <b>'+d.course_code+' Sem '+d.semester+'</b></div>';

          // Filter/sort book dropdown to match student's course (BCA/BBA)!
          var bSel = document.getElementById('li_book_sel');
          if (bSel) {
            Array.prototype.slice.call(bSel.options).forEach(function (opt) {
              var oc = opt.getAttribute('data-course') || 'ALL';
              opt.hidden = (oc !== 'ALL' && oc !== (d.course_code || '').toUpperCase());
            });
            for (var i = 0; i < bSel.options.length; i++) {
              if (!bSel.options[i].hidden) { bSel.selectedIndex = i; break; }
            }
          }

          // Display Student's Taken Books + Pay Now / Mark Fine Paid for overdue (₹25/day)!
          var tb = document.getElementById('liTakenBox');
          if (tb) {
            var list = d.taken_books || [];
            if (!list.length) {
              tb.innerHTML = '<strong style="color:#163d3b;">Books Taken by '+d.student_name+':</strong> <span style="color:#647574;">None yet.</span>';
            } else {
              var csrf = <?= json_encode(riit_csrf_token()) ?>;
              var rowsH = list.map(function (bk) {
                var badge = bk.is_overdue
                  ? '<span class="lib-pill lib-red">Overdue ₹'+bk.fine+'</span>'
                  : '<span class="lib-pill '+(bk.status==='Returned'?'lib-ok':'lib-blue')+'">'+bk.status+'</span>';
                var actBtn = (bk.fine > 0 && bk.fine_status !== 'Paid')
                  ? '<form method="post" action="library.php" style="display:inline;"><input type="hidden" name="csrf_token" value="'+csrf+'"><input type="hidden" name="form_action" value="pay_fine"><input type="hidden" name="issue_id" value="'+bk.id+'"><button type="submit" class="lib-btn" style="height:22px;padding:0 8px;font-size:0.65rem;background:#b91c1c;">Pay Now ₹'+bk.fine+'</button></form>'
                  : (bk.status==='Issued' ? '<form method="post" action="library.php" style="display:inline;"><input type="hidden" name="csrf_token" value="'+csrf+'"><input type="hidden" name="form_action" value="return_book"><input type="hidden" name="issue_id" value="'+bk.id+'"><button type="submit" class="lib-out" style="height:22px;padding:0 7px;font-size:0.64rem;">Return</button></form>' : '—');
                return '<tr><td><strong>'+bk.title+'</strong></td><td>Due: '+bk.due_date+'</td><td>'+badge+'</td><td style="text-align:right;">'+actBtn+'</td></tr>';
              }).join('');
              tb.innerHTML = '<strong style="color:#163d3b;display:block;margin-bottom:4px;">&#128214; Books Taken by '+d.student_name+' ('+list.length+'):</strong>' +
                '<table style="width:100%;border-collapse:collapse;font-size:0.7rem;"><tbody>'+rowsH+'</tbody></table>';
            }
            tb.style.display = 'block';
          }
          document.getElementById('liSave').disabled = false;
          msg.textContent = 'Loaded!'; msg.style.color = '#15803d';
        });
    }
    document.getElementById('liLookupBtn').addEventListener('click', doLibFetch);
    document.getElementById('liLookupIn').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); doLibFetch(); } });
  }
})();
</script>
<?php
riit_render_footer();
