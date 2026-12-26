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
    riit_redirect('teacher_signup.php');
}

$departments = [
    'Computer Applications',
    'Information Technology',
    'Management Studies',
    'Mathematics & Science',
    'Administration',
];
$designations = [
    'Assistant Professor',
    'Associate Professor',
    'Professor',
    'Head of Department',
    'Lecturer',
    'Lab Instructor',
];

$error = '';
$form = [
    'full_name' => '',
    'emp_id' => '',
    'email' => '',
    'phone' => '',
    'department' => $departments[0],
    'designation' => $designations[0],
    'joined_date' => date('Y-m-d'),
];
$fieldErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
    $form['emp_id'] = strtoupper(trim((string) ($_POST['emp_id'] ?? '')));
    $form['email'] = trim((string) ($_POST['email'] ?? ''));
    $form['phone'] = trim((string) ($_POST['phone'] ?? ''));
    $form['department'] = trim((string) ($_POST['department'] ?? ''));
    $form['designation'] = trim((string) ($_POST['designation'] ?? ''));
    $form['joined_date'] = trim((string) ($_POST['joined_date'] ?? date('Y-m-d')));

    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
    $captcha = trim((string) ($_POST['captcha'] ?? ''));
    $csrf = (string) ($_POST['csrf_token'] ?? '');

    if (!riit_verify_csrf($csrf)) {
        $error = 'Your session expired. Please refresh and try again.';
    } elseif ($form['full_name'] === '' || strlen($form['full_name']) < 2) {
        $error = 'Please enter your full name.';
        $fieldErrors['full_name'] = true;
    } elseif ($form['emp_id'] === '' || !preg_match('/^[A-Z0-9][A-Z0-9_-]{2,29}$/', $form['emp_id'])) {
        $error = 'Please enter a valid Employee ID (e.g. FAC-106).';
        $fieldErrors['emp_id'] = true;
    } elseif ($form['email'] === '' || !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid official email address.';
        $fieldErrors['email'] = true;
    } elseif ($form['phone'] !== '' && !preg_match('/^[0-9+\-\s]{7,15}$/', $form['phone'])) {
        $error = 'Please enter a valid phone number.';
        $fieldErrors['phone'] = true;
    } elseif (!in_array($form['department'], $departments, true)) {
        $error = 'Please select a valid department.';
        $fieldErrors['department'] = true;
    } elseif (!in_array($form['designation'], $designations, true)) {
        $error = 'Please select a valid designation.';
        $fieldErrors['designation'] = true;
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $form['joined_date'])) {
        $error = 'Please enter a valid joining date.';
        $fieldErrors['joined_date'] = true;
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
        $pdo = riit_db();
        $pdo->beginTransaction();
        try {
            $userStmt = $pdo->prepare(
                'INSERT INTO users (username, full_name, email, role, password_hash)
                 VALUES (:username, :full_name, :email, :role, :password_hash)'
            );
            $userStmt->execute([
                ':username' => $form['emp_id'],
                ':full_name' => $form['full_name'],
                ':email' => $form['email'],
                ':role' => 'faculty',
                ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);

            $facStmt = $pdo->prepare(
                'INSERT INTO faculty (emp_id, full_name, email, phone, department, designation, status, joined_date)
                 VALUES (:emp_id, :full_name, :email, :phone, :department, :designation, :status, :joined_date)'
            );
            $facStmt->execute([
                ':emp_id' => $form['emp_id'],
                ':full_name' => $form['full_name'],
                ':email' => $form['email'],
                ':phone' => $form['phone'],
                ':department' => $form['department'],
                ':designation' => $form['designation'],
                ':status' => 'Active',
                ':joined_date' => $form['joined_date'],
            ]);

            $pdo->commit();
            unset($_SESSION['riit_captcha']);
            riit_redirect('index.php?registered=1&role=teacher&user=' . urlencode($form['emp_id']));
        } catch (PDOException $ex) {
            $pdo->rollBack();
            if (str_contains($ex->getMessage(), 'UNIQUE')) {
                $error = 'A teacher account with this Employee ID or Email already exists.';
                $fieldErrors['emp_id'] = true;
                $fieldErrors['email'] = true;
            } else {
                $error = 'Could not complete teacher registration. Please try again.';
            }
            riit_generate_captcha();
        }
    }
}

$captchaVer = riit_captcha_version();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Teacher Registration — <?= e(RIIT_SHORT_NAME) ?> CMS</title>
  <?= riit_favicon_tag() ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Lora:wght@600;700&display=swap" rel="stylesheet">
  <?php riit_login_styles(); ?>
</head>
<body>
  <main class="portal-shell">
    <aside class="portal-aside aside-teacher" aria-label="<?= e(RIIT_FULL_NAME) ?>">
      <div class="aside-inner">
        <div class="brand-banner">
          <div class="logo-circle"><?= riit_logo_markup() ?></div>
          <div class="banner-copy">
            <div class="banner-code"><?= e(RIIT_SHORT_NAME) ?> &bull; Faculty Portal</div>
            <div class="banner-name"><?= e(RIIT_FULL_NAME) ?></div>
          </div>
        </div>

        <div class="aside-center">
          <div class="aside-kicker">Teacher / Faculty Registration</div>
          <h2 class="aside-headline">Join the RIIT Academic Portal</h2>
          <p class="aside-desc">
            Create your faculty account using your Employee ID to manage student records, mark daily attendance, review courses, and publish campus notices.
          </p>

          <div class="feature-grid">
            <div class="feature-pill">
              <span class="feature-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="3" y1="10" x2="21" y2="10"/><path d="m9 16 2 2 4-4"/>
                </svg>
              </span>
              <div>
                <div class="feature-title">Attendance Control</div>
                <div class="feature-sub">Mark daily class sheets</div>
              </div>
            </div>
            <div class="feature-pill">
              <span class="feature-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                </svg>
              </span>
              <div>
                <div class="feature-title">Publish Notices</div>
                <div class="feature-sub">Exams &amp; class updates</div>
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

    <section class="portal-main" aria-label="Teacher registration workspace">
      <div class="auth-panel auth-panel-wide">
        <div class="hero" style="margin-bottom:18px;">
          <div class="hero-badge badge-teacher" aria-hidden="true" style="width:52px;height:52px;margin-bottom:10px;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="width:24px;height:24px;">
              <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>
              <path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>
            </svg>
          </div>
          <h1 class="hero-title" style="font-size:1.85rem;">Teacher Sign Up</h1>
          <p class="hero-subtitle">Register as a faculty member at <?= e(RIIT_SHORT_NAME) ?></p>
        </div>

        <div class="login-card" style="padding:26px 26px 22px;">
          <?php if ($error !== ''): ?>
            <div class="alert alert-error" role="alert"><?= e($error) ?></div>
          <?php endif; ?>

          <form method="post" action="teacher_signup.php" autocomplete="on">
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
                  <input id="full_name" name="full_name" type="text" value="<?= e($form['full_name']) ?>" placeholder="e.g. Prof. Anirban Sen" required>
                </div>
              </div>

              <div class="field-group" style="margin-bottom:14px;">
                <label for="emp_id" class="field-label">Employee ID *</label>
                <div class="input-wrap<?= !empty($fieldErrors['emp_id']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <rect x="3" y="4" width="18" height="16" rx="2"/><line x1="7" y1="9" x2="17" y2="9"/><line x1="7" y1="13" x2="13" y2="13"/>
                    </svg>
                  </span>
                  <input id="emp_id" name="emp_id" type="text" value="<?= e($form['emp_id']) ?>" placeholder="e.g. FAC-106" required>
                </div>
              </div>
            </div>

            <div class="form-row-2">
              <div class="field-group" style="margin-bottom:14px;">
                <label for="email" class="field-label">Official Email *</label>
                <div class="input-wrap<?= !empty($fieldErrors['email']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>
                    </svg>
                  </span>
                  <input id="email" name="email" type="email" value="<?= e($form['email']) ?>" placeholder="faculty@riit.edu.in" required>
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
                <label for="department" class="field-label">Department *</label>
                <div class="input-wrap<?= !empty($fieldErrors['department']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                    </svg>
                  </span>
                  <select id="department" name="department" required>
                    <?php foreach ($departments as $d): ?>
                      <option value="<?= e($d) ?>"<?= $form['department'] === $d ? ' selected' : '' ?>><?= e($d) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>

              <div class="field-group" style="margin-bottom:14px;">
                <label for="designation" class="field-label">Designation *</label>
                <div class="input-wrap<?= !empty($fieldErrors['designation']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/>
                    </svg>
                  </span>
                  <select id="designation" name="designation" required>
                    <?php foreach ($designations as $des): ?>
                      <option value="<?= e($des) ?>"<?= $form['designation'] === $des ? ' selected' : '' ?>><?= e($des) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
            </div>

            <div class="field-group" style="margin-bottom:14px;">
              <label for="joined_date" class="field-label">Joining Date *</label>
              <div class="input-wrap<?= !empty($fieldErrors['joined_date']) ? ' is-invalid' : '' ?>">
                <span class="input-icon" aria-hidden="true">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
                  </svg>
                </span>
                <input id="joined_date" name="joined_date" type="date" value="<?= e($form['joined_date']) ?>" required>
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
                      <path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/>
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
                <a href="teacher_signup.php?refresh_captcha=1" class="refresh-btn" title="Refresh captcha" aria-label="Refresh security captcha">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>
                    <path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/>
                  </svg>
                </a>
              </div>
            </div>

            <button type="submit" class="submit-btn btn-teacher">
              <span>Create Teacher Account</span>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>
              </svg>
            </button>

            <div class="card-footer" style="justify-content:center;">
              <span class="signup-cta">Already registered? <a href="index.php">Sign In to Portal</a></span>
            </div>
            <div class="role-switch-links">
              <span>Other role?</span>
              <a href="student_signup.php">Student</a>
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
</body>
</html>
