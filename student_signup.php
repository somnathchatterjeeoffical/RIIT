<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/theme.php';

riit_start_session();

if (riit_is_logged_in()) {
    riit_redirect('dashboard.php');
}

if (isset($_GET['refresh_captcha'])) {
    riit_generate_captcha();
    riit_redirect('student_signup.php');
}

$pdo = riit_db();
$courses = $pdo->query(
    'SELECT id, code, name, department, duration_years, total_semesters, intake_capacity
     FROM courses
     ORDER BY department ASC, code ASC'
)->fetchAll();

$coursesByDept = [];
$selectedCourseObj = null;
foreach ($courses as $courseRow) {
    $deptName = (string) ($courseRow['department'] ?: 'General Programs');
    $coursesByDept[$deptName][] = $courseRow;
}

$error = '';
$form = [
    'full_name' => '',
    'roll_no' => '',
    'email' => '',
    'phone' => '',
    'course_id' => '',
    'semester' => '1',
];
$fieldErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
    $form['roll_no'] = strtoupper(trim((string) ($_POST['roll_no'] ?? '')));
    $form['email'] = trim((string) ($_POST['email'] ?? ''));
    $form['phone'] = trim((string) ($_POST['phone'] ?? ''));
    $form['course_id'] = trim((string) ($_POST['course_id'] ?? ''));
    $form['semester'] = (string) max(1, min(8, (int) ($_POST['semester'] ?? 1)));

    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
    $captcha = trim((string) ($_POST['captcha'] ?? ''));
    $csrf = (string) ($_POST['csrf_token'] ?? '');

    if (!riit_verify_csrf($csrf)) {
        $error = 'Your session expired. Please refresh and try again.';
    } elseif ($form['full_name'] === '' || strlen($form['full_name']) < 2) {
        $error = 'Please enter your full name.';
        $fieldErrors['full_name'] = true;
    } elseif ($form['roll_no'] === '' || !preg_match('/^[A-Z0-9][A-Z0-9_-]{2,29}$/', $form['roll_no'])) {
        $error = 'Please enter a valid Roll Number / Student ID (letters, numbers, hyphens, 3–30 chars).';
        $fieldErrors['roll_no'] = true;
    } elseif ($form['email'] === '' || !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
        $fieldErrors['email'] = true;
    } elseif ($form['phone'] !== '' && !preg_match('/^[0-9+\-\s]{7,15}$/', $form['phone'])) {
        $error = 'Please enter a valid phone number.';
        $fieldErrors['phone'] = true;
    } elseif ($form['course_id'] === '' || (int) $form['course_id'] <= 0) {
        $error = 'Please select your course / academic program.';
        $fieldErrors['course_id'] = true;
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
        $fieldErrors['password'] = true;
    } elseif ($password !== $confirmPassword) {
        $error = 'Password and Confirm Password do not match.';
        $fieldErrors['confirm_password'] = true;
    } elseif (!riit_verify_captcha($captcha)) {
        $error = 'Security verification code did not match. A new code has been generated.';
        $fieldErrors['captcha'] = true;
        riit_generate_captcha();
    } else {
        $courseId = (int) $form['course_id'];
        $courseCheck = $pdo->prepare('SELECT id FROM courses WHERE id = ? LIMIT 1');
        $courseCheck->execute([$courseId]);

        if (!$courseCheck->fetchColumn()) {
            $error = 'Selected course could not be found.';
            $fieldErrors['course_id'] = true;
        } else {
            $pdo->beginTransaction();
            try {
                $userStmt = $pdo->prepare(
                    'INSERT INTO users (username, full_name, email, role, password_hash)
                     VALUES (:username, :full_name, :email, :role, :password_hash)'
                );
                $userStmt->execute([
                    ':username' => $form['roll_no'],
                    ':full_name' => $form['full_name'],
                    ':email' => $form['email'],
                    ':role' => 'student',
                    ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
                ]);

                $studentStmt = $pdo->prepare(
                    'INSERT INTO students (roll_no, full_name, email, phone, course_id, semester, status, admission_date)
                     VALUES (:roll_no, :full_name, :email, :phone, :course_id, :semester, :status, :admission_date)'
                );
                $studentStmt->execute([
                    ':roll_no' => $form['roll_no'],
                    ':full_name' => $form['full_name'],
                    ':email' => $form['email'],
                    ':phone' => $form['phone'],
                    ':course_id' => $courseId,
                    ':semester' => (int) $form['semester'],
                    ':status' => 'Active',
                    ':admission_date' => date('Y-m-d'),
                ]);

                $pdo->commit();
                unset($_SESSION['riit_captcha']);
                riit_redirect('index.php?registered=1&user=' . urlencode($form['roll_no']));
            } catch (PDOException $ex) {
                $pdo->rollBack();
                if (str_contains($ex->getMessage(), 'UNIQUE')) {
                    $error = 'A student account with this Roll Number or Email already exists.';
                    $fieldErrors['roll_no'] = true;
                    $fieldErrors['email'] = true;
                } else {
                    $error = 'Could not complete registration. Please try again.';
                }
                riit_generate_captcha();
            }
        }
    }
}

$captchaVer = riit_captcha_version();
foreach ($courses as $courseRow) {
    if ((int) $form['course_id'] === (int) $courseRow['id']) {
        $selectedCourseObj = $courseRow;
        break;
    }
}
$maxSem = $selectedCourseObj ? max(1, (int) $selectedCourseObj['total_semesters']) : 8;
if ((int) $form['semester'] > $maxSem) {
    $form['semester'] = '1';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Student Registration — <?= e(RIIT_SHORT_NAME) ?> CMS</title>
  <?= riit_favicon_tag() ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Lora:wght@600;700&display=swap" rel="stylesheet">
  <?php riit_login_styles(); ?>
</head>
<body>
  <main class="portal-shell">
    <!-- Left Branding Panel -->
    <aside class="portal-aside" aria-label="<?= e(RIIT_FULL_NAME) ?>">
      <div class="aside-inner">
        <div class="brand-banner">
          <div class="logo-circle"><?= riit_logo_markup() ?></div>
          <div class="banner-copy">
            <div class="banner-code"><?= e(RIIT_SHORT_NAME) ?> &bull; Official College Portal</div>
            <div class="banner-name"><?= e(RIIT_FULL_NAME) ?></div>
          </div>
        </div>

        <div class="aside-center">
          <div class="aside-kicker">Student Self-Registration</div>
          <h2 class="aside-headline">Create Your RIIT Student Account</h2>
          <p class="aside-desc">
            Register once with your Roll Number and college details to access your student portal profile, program updates, attendance records, and official notices.
          </p>

          <div class="feature-grid">
            <div class="feature-pill">
              <span class="feature-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>
                </svg>
              </span>
              <div>
                <div class="feature-title">Instant Activation</div>
                <div class="feature-sub">Single-step registration</div>
              </div>
            </div>
            <div class="feature-pill">
              <span class="feature-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                </svg>
              </span>
              <div>
                <div class="feature-title">Program Linked</div>
                <div class="feature-sub">Course &amp; semester mapped</div>
              </div>
            </div>
          </div>
        </div>

        <footer class="portal-footer">
          <div class="footer-brand">
            <?= riit_logo_markup('footer-brand-logo') ?>
            <div class="footer-brand-text">
              <span class="footer-brand-name"><?= e(RIIT_SHORT_NAME) ?> CMS</span>
              <span class="footer-brand-tagline"><?= e(RIIT_FULL_NAME) ?></span>
            </div>
          </div>
          <p class="powered-label">Powered by <?= e(RIIT_SHORT_NAME) ?> IT Cell</p>
        </footer>
      </div>
    </aside>

    <!-- Right Single-Page Student Registration Form -->
    <section class="portal-main" aria-label="Student registration workspace">
      <div class="auth-panel auth-panel-wide">
        <div class="hero" style="margin-bottom:18px;">
          <div class="hero-badge" aria-hidden="true" style="width:52px;height:52px;margin-bottom:10px;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="width:24px;height:24px;">
              <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
              <circle cx="9" cy="7" r="4"/>
              <line x1="19" y1="8" x2="19" y2="14"/>
              <line x1="22" y1="11" x2="16" y2="11"/>
            </svg>
          </div>
          <h1 class="hero-title" style="font-size:1.85rem;">Student Sign Up</h1>
          <p class="hero-subtitle">Fill out all details below on this single page to register</p>
        </div>

        <div class="login-card" style="padding:26px 26px 22px;">
          <?php if ($error !== ''): ?>
            <div class="alert alert-error" role="alert"><?= e($error) ?></div>
          <?php endif; ?>

          <form method="post" action="student_signup.php" autocomplete="on">
            <?= riit_csrf_field() ?>

            <div class="form-row-2">
              <div class="field-group" style="margin-bottom:14px;">
                <label for="full_name" class="field-label">Full Name *</label>
                <div class="input-wrap<?= !empty($fieldErrors['full_name']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M20 21a8 8 0 0 0-16 0"/><circle cx="12" cy="7" r="4"/>
                    </svg>
                  </span>
                  <input id="full_name" name="full_name" type="text" value="<?= e($form['full_name']) ?>" placeholder="Enter full name" required>
                </div>
              </div>

              <div class="field-group" style="margin-bottom:14px;">
                <label for="roll_no" class="field-label">Roll No / User ID *</label>
                <div class="input-wrap<?= !empty($fieldErrors['roll_no']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <rect x="3" y="4" width="18" height="16" rx="2"/><line x1="7" y1="9" x2="17" y2="9"/><line x1="7" y1="13" x2="13" y2="13"/>
                    </svg>
                  </span>
                  <input id="roll_no" name="roll_no" type="text" value="<?= e($form['roll_no']) ?>" placeholder="e.g. RIIT-BCA-025" required>
                </div>
              </div>
            </div>

            <div class="form-row-2">
              <div class="field-group" style="margin-bottom:14px;">
                <label for="email" class="field-label">Email Address *</label>
                <div class="input-wrap<?= !empty($fieldErrors['email']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>
                    </svg>
                  </span>
                  <input id="email" name="email" type="email" value="<?= e($form['email']) ?>" placeholder="student@riit.edu.in" required>
                </div>
              </div>

              <div class="field-group" style="margin-bottom:14px;">
                <label for="phone" class="field-label">Phone Number</label>
                <div class="input-wrap<?= !empty($fieldErrors['phone']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.12.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.58 2.81.7A2 2 0 0 1 22 16.92z"/>
                    </svg>
                  </span>
                  <input id="phone" name="phone" type="tel" value="<?= e($form['phone']) ?>" placeholder="10-digit mobile">
                </div>
              </div>
            </div>

            <div class="form-row-2">
              <div class="field-group" style="margin-bottom:14px;">
                <label for="course_trigger" class="field-label">Course / Program *</label>
                <div class="dd-wrap<?= !empty($fieldErrors['course_id']) ? ' is-invalid' : '' ?>" id="courseDropdown">
                  <input type="hidden" id="course_id" name="course_id" value="<?= e($form['course_id']) ?>" required>
                  <button
                    type="button"
                    id="course_trigger"
                    class="dd-trigger"
                    aria-haspopup="listbox"
                    aria-expanded="false"
                    aria-controls="courseListbox"
                  >
                    <span class="input-icon" aria-hidden="true">
                      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/>
                      </svg>
                    </span>
                    <span class="dd-trigger-body" id="courseTriggerLabel">
                      <?php if ($selectedCourseObj): ?>
                        <span class="dd-selected-code"><?= e($selectedCourseObj['code']) ?></span>
                        <span class="dd-selected-name"><?= e($selectedCourseObj['name']) ?></span>
                      <?php else: ?>
                        <span class="dd-placeholder">Select course / program</span>
                      <?php endif; ?>
                    </span>
                    <svg class="dd-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                      <polyline points="6 9 12 15 18 9"/>
                    </svg>
                  </button>

                  <div class="dd-menu" role="dialog" aria-label="Choose course or program">
                    <div class="dd-search-box">
                      <input type="search" id="courseSearch" class="dd-search" placeholder="Search course, code, or dept..." autocomplete="off">
                    </div>
                    <div class="dd-list" id="courseListbox" role="listbox">
                      <?php if (empty($coursesByDept)): ?>
                        <div class="dd-empty">No courses available right now.</div>
                      <?php else: ?>
                        <?php foreach ($coursesByDept as $deptName => $deptCourses): ?>
                          <div class="dd-group" data-group="<?= e(strtolower($deptName)) ?>">
                            <div class="dd-group-label"><?= e($deptName) ?></div>
                            <?php foreach ($deptCourses as $c):
                              $isSel = (int) $form['course_id'] === (int) $c['id'];
                              $searchBlob = strtolower($c['code'] . ' ' . $c['name'] . ' ' . $c['department']);
                            ?>
                              <button
                                type="button"
                                class="dd-option<?= $isSel ? ' is-selected' : '' ?>"
                                role="option"
                                aria-selected="<?= $isSel ? 'true' : 'false' ?>"
                                data-id="<?= e((string) $c['id']) ?>"
                                data-code="<?= e($c['code']) ?>"
                                data-name="<?= e($c['name']) ?>"
                                data-semesters="<?= e((string) $c['total_semesters']) ?>"
                                data-search="<?= e($searchBlob) ?>"
                              >
                                <span class="dd-opt-code"><?= e($c['code']) ?></span>
                                <span class="dd-opt-info">
                                  <div class="dd-opt-name"><?= e($c['name']) ?></div>
                                  <div class="dd-opt-meta"><?= e((string) $c['duration_years']) ?> yrs &bull; <?= e((string) $c['total_semesters']) ?> semesters &bull; <?= e((string) $c['intake_capacity']) ?> seats</div>
                                </span>
                                <svg class="dd-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                  <polyline points="20 6 9 17 4 12"/>
                                </svg>
                              </button>
                            <?php endforeach; ?>
                          </div>
                        <?php endforeach; ?>
                        <div class="dd-empty" id="courseEmpty" style="display:none;">No matching courses found.</div>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
              </div>

              <div class="field-group" style="margin-bottom:14px;">
                <label for="semester" class="field-label">Semester *</label>
                <div class="input-wrap">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                    </svg>
                  </span>
                  <select id="semester" name="semester" required>
                    <?php for ($s = 1; $s <= $maxSem; $s++): ?>
                      <option value="<?= $s ?>"<?= (int) $form['semester'] === $s ? ' selected' : '' ?>>Semester <?= $s ?></option>
                    <?php endfor; ?>
                  </select>
                </div>
              </div>
            </div>

            <div class="form-row-2">
              <div class="field-group" style="margin-bottom:14px;">
                <label for="password" class="field-label">Password *</label>
                <div class="input-wrap<?= !empty($fieldErrors['password']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <circle cx="7.5" cy="15.5" r="4.5"/><path d="m10.8 12.2 8.7-8.7"/><path d="m15 8 2.5 2.5"/>
                    </svg>
                  </span>
                  <input id="password" name="password" type="password" placeholder="Min. 6 characters" autocomplete="new-password" required>
                  <button
                    type="button"
                    class="icon-btn"
                    aria-label="Show password"
                    onclick="var p=document.getElementById('password'),h=p.type==='password';p.type=h?'text':'password';this.setAttribute('aria-label',h?'Hide password':'Show password');this.querySelector('.eo').style.display=h?'block':'none';this.querySelector('.ef').style.display=h?'none':'block';"
                  >
                    <svg class="ef" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a21.8 21.8 0 0 1 5.06-5.94"/>
                      <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a21.8 21.8 0 0 1-2.16 3.19"/>
                      <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/>
                      <line x1="1" y1="1" x2="23" y2="23"/>
                    </svg>
                    <svg class="eo" style="display:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>
                    </svg>
                  </button>
                </div>
              </div>

              <div class="field-group" style="margin-bottom:14px;">
                <label for="confirm_password" class="field-label">Confirm Password *</label>
                <div class="input-wrap<?= !empty($fieldErrors['confirm_password']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                    </svg>
                  </span>
                  <input id="confirm_password" name="confirm_password" type="password" placeholder="Re-enter password" autocomplete="new-password" required>
                </div>
              </div>
            </div>

            <div class="field-group" style="margin-bottom:14px;">
              <label for="captcha" class="field-label">Security Verification *</label>
              <div class="captcha-row">
                <div class="captcha-display">
                  <img src="captcha.php?v=<?= e((string) $captchaVer) ?>" alt="Security captcha">
                </div>
                <div class="input-wrap captcha-input-wrap<?= !empty($fieldErrors['captcha']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>
                    </svg>
                  </span>
                  <input id="captcha" name="captcha" type="text" maxlength="6" placeholder="Enter captcha" autocomplete="off" required>
                </div>
                <a href="student_signup.php?refresh_captcha=1" class="refresh-btn" title="Refresh captcha" aria-label="Refresh security captcha">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>
                    <path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/>
                  </svg>
                </a>
              </div>
            </div>

            <button type="submit" class="submit-btn">
              <span>Create Student Account</span>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>
              </svg>
            </button>

            <div class="card-footer" style="justify-content:center;">
              <span class="signup-cta">Already registered? <a href="index.php">Sign In to Portal</a></span>
            </div>
            <div class="role-switch-links">
              <span>Other role?</span>
              <a href="teacher_signup.php">Teacher</a>
              <span>&bull;</span>
              <a href="principal_signup.php">Principal</a>
              <span>&bull;</span>
              <a href="admin_signup.php">Admin</a>
              <span>&bull;</span>
              <a href="guardian_signup.php">Guardian</a>
            </div>
          </form>
        </div>

        <p class="auth-legal">&copy; <?= e(date('Y')) ?> <?= e(RIIT_FULL_NAME) ?>. All rights reserved.</p>
      </div>
    </section>
  </main>

  <script>
  (function () {
    var wrap = document.getElementById('courseDropdown');
    if (!wrap) return;
    var trigger = document.getElementById('course_trigger');
    var hidden = document.getElementById('course_id');
    var label = document.getElementById('courseTriggerLabel');
    var search = document.getElementById('courseSearch');
    var emptyEl = document.getElementById('courseEmpty');
    var semSelect = document.getElementById('semester');
    var options = Array.prototype.slice.call(wrap.querySelectorAll('.dd-option'));
    var groups = Array.prototype.slice.call(wrap.querySelectorAll('.dd-group'));
    var focusIdx = -1;

    function visibleOptions() {
      return options.filter(function (o) { return o.style.display !== 'none'; });
    }
    function clearFocus() {
      options.forEach(function (o) { o.classList.remove('is-focused'); });
      focusIdx = -1;
    }
    function openMenu() {
      wrap.classList.add('is-open');
      trigger.setAttribute('aria-expanded', 'true');
      if (search) {
        search.value = '';
        filterOptions('');
        setTimeout(function () { search.focus(); }, 10);
      }
    }
    function closeMenu() {
      wrap.classList.remove('is-open');
      trigger.setAttribute('aria-expanded', 'false');
      clearFocus();
    }
    function syncSemesters(total) {
      var max = Math.max(1, Math.min(12, parseInt(total, 10) || 6));
      var current = parseInt(semSelect.value, 10) || 1;
      semSelect.innerHTML = '';
      for (var i = 1; i <= max; i++) {
        var opt = document.createElement('option');
        opt.value = String(i);
        opt.textContent = 'Semester ' + i;
        if (i === (current <= max ? current : 1)) opt.selected = true;
        semSelect.appendChild(opt);
      }
    }
    function selectOption(opt) {
      options.forEach(function (o) {
        o.classList.remove('is-selected');
        o.setAttribute('aria-selected', 'false');
      });
      opt.classList.add('is-selected');
      opt.setAttribute('aria-selected', 'true');
      hidden.value = opt.getAttribute('data-id');
      wrap.classList.remove('is-invalid');

      label.innerHTML = '';
      var codeSpan = document.createElement('span');
      codeSpan.className = 'dd-selected-code';
      codeSpan.textContent = opt.getAttribute('data-code');
      var nameSpan = document.createElement('span');
      nameSpan.className = 'dd-selected-name';
      nameSpan.textContent = opt.getAttribute('data-name');
      label.appendChild(codeSpan);
      label.appendChild(nameSpan);

      syncSemesters(opt.getAttribute('data-semesters'));
      closeMenu();
      trigger.focus();
    }
    function filterOptions(q) {
      var term = q.trim().toLowerCase();
      var totalVisible = 0;
      groups.forEach(function (g) {
        var grpOpts = Array.prototype.slice.call(g.querySelectorAll('.dd-option'));
        var grpVisible = 0;
        grpOpts.forEach(function (o) {
          var match = !term || (o.getAttribute('data-search') || '').indexOf(term) !== -1;
          o.style.display = match ? '' : 'none';
          if (match) { grpVisible++; totalVisible++; }
        });
        g.style.display = grpVisible > 0 ? '' : 'none';
      });
      if (emptyEl) emptyEl.style.display = totalVisible === 0 ? '' : 'none';
      clearFocus();
    }
    function handleKeys(e) {
      var vis = visibleOptions();
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (!wrap.classList.contains('is-open')) { openMenu(); return; }
        if (!vis.length) return;
        focusIdx = (focusIdx + 1) % vis.length;
        options.forEach(function (o) { o.classList.remove('is-focused'); });
        vis[focusIdx].classList.add('is-focused');
        vis[focusIdx].scrollIntoView({ block: 'nearest' });
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (!vis.length) return;
        focusIdx = focusIdx <= 0 ? vis.length - 1 : focusIdx - 1;
        options.forEach(function (o) { o.classList.remove('is-focused'); });
        vis[focusIdx].classList.add('is-focused');
        vis[focusIdx].scrollIntoView({ block: 'nearest' });
      } else if (e.key === 'Enter' && wrap.classList.contains('is-open')) {
        if (focusIdx >= 0 && vis[focusIdx]) {
          e.preventDefault();
          selectOption(vis[focusIdx]);
        }
      } else if (e.key === 'Escape' && wrap.classList.contains('is-open')) {
        e.preventDefault();
        closeMenu();
        trigger.focus();
      }
    }

    trigger.addEventListener('click', function () {
      if (wrap.classList.contains('is-open')) closeMenu(); else openMenu();
    });
    trigger.addEventListener('keydown', handleKeys);
    if (search) {
      search.addEventListener('input', function () { filterOptions(search.value); });
      search.addEventListener('keydown', handleKeys);
    }
    options.forEach(function (o) {
      o.addEventListener('click', function () { selectOption(o); });
    });
    document.addEventListener('click', function (e) {
      if (!wrap.contains(e.target)) closeMenu();
    });
  })();
  </script>
</body>
</html>
