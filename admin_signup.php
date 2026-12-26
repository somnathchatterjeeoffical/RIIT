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
    riit_redirect('admin_signup.php');
}

$offices = [
    'Principal Office',
    'IT Cell & Systems',
    'Examination Cell',
    'Admissions Office',
    'Accounts & Registrar',
];

$error = '';
$form = [
    'full_name' => '',
    'username' => '',
    'email' => '',
    'office' => $offices[0],
];
$fieldErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
    $form['username'] = trim((string) ($_POST['username'] ?? ''));
    $form['email'] = trim((string) ($_POST['email'] ?? ''));
    $form['office'] = trim((string) ($_POST['office'] ?? $offices[0]));

    $setupCode = trim((string) ($_POST['setup_code'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
    $captcha = trim((string) ($_POST['captcha'] ?? ''));
    $csrf = (string) ($_POST['csrf_token'] ?? '');

    if (!riit_verify_csrf($csrf)) {
        $error = 'Your session expired. Please refresh and try again.';
    } elseif ($form['full_name'] === '' || strlen($form['full_name']) < 2) {
        $error = 'Please enter the administrator full name.';
        $fieldErrors['full_name'] = true;
    } elseif ($form['username'] === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,29}$/', $form['username'])) {
        $error = 'Please enter a valid admin username (3–30 chars, letters/numbers/._-).';
        $fieldErrors['username'] = true;
    } elseif ($form['email'] === '' || !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid official email address.';
        $fieldErrors['email'] = true;
    } elseif (!hash_equals(RIIT_ADMIN_SETUP_CODE, $setupCode)) {
        $error = 'Invalid Admin Authorization Code. Contact the system administrator.';
        $fieldErrors['setup_code'] = true;
    } elseif (strlen($password) < 8) {
        $error = 'Admin password must be at least 8 characters long.';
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
        try {
            $displayTitle = in_array($form['office'], $offices, true)
                ? $form['full_name'] . ' (' . $form['office'] . ')'
                : $form['full_name'];

            $stmt = $pdo->prepare(
                'INSERT INTO users (username, full_name, email, role, password_hash)
                 VALUES (:username, :full_name, :email, :role, :password_hash)'
            );
            $stmt->execute([
                ':username' => $form['username'],
                ':full_name' => $displayTitle,
                ':email' => $form['email'],
                ':role' => 'admin',
                ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);

            unset($_SESSION['riit_captcha']);
            riit_redirect('index.php?registered=1&role=admin&user=' . urlencode($form['username']));
        } catch (PDOException $ex) {
            if (str_contains($ex->getMessage(), 'UNIQUE')) {
                $error = 'An account with this Username or Email already exists.';
                $fieldErrors['username'] = true;
                $fieldErrors['email'] = true;
            } else {
                $error = 'Could not create administrator account. Please try again.';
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
  <title>Admin Registration — <?= e(RIIT_SHORT_NAME) ?> CMS</title>
  <?= riit_favicon_tag() ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Lora:wght@600;700&display=swap" rel="stylesheet">
  <?php riit_login_styles(); ?>
</head>
<body>
  <main class="portal-shell">
    <aside class="portal-aside aside-admin" aria-label="<?= e(RIIT_FULL_NAME) ?>">
      <div class="aside-inner">
        <div class="brand-banner">
          <div class="logo-circle"><?= riit_logo_markup() ?></div>
          <div class="banner-copy">
            <div class="banner-code"><?= e(RIIT_SHORT_NAME) ?> &bull; Administration Portal</div>
            <div class="banner-name"><?= e(RIIT_FULL_NAME) ?></div>
          </div>
        </div>

        <div class="aside-center">
          <div class="aside-kicker">Restricted Admin Setup</div>
          <h2 class="aside-headline">Create an Administrator Account</h2>
          <p class="aside-desc">
            Authorized institute officers may register an administrator account using the official RIIT authorization code. Full CMS permissions are granted upon sign-in.
          </p>

          <div class="feature-grid">
            <div class="feature-pill">
              <span class="feature-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>
                </svg>
              </span>
              <div>
                <div class="feature-title">Code Protected</div>
                <div class="feature-sub">Authorization required</div>
              </div>
            </div>
            <div class="feature-pill">
              <span class="feature-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/>
                  <rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>
                </svg>
              </span>
              <div>
                <div class="feature-title">Full CMS Access</div>
                <div class="feature-sub">Students, faculty &amp; courses</div>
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

    <section class="portal-main" aria-label="Administrator registration workspace">
      <div class="auth-panel auth-panel-wide">
        <div class="hero" style="margin-bottom:18px;">
          <div class="hero-badge badge-admin" aria-hidden="true" style="width:52px;height:52px;margin-bottom:10px;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="width:24px;height:24px;">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>
            </svg>
          </div>
          <h1 class="hero-title" style="font-size:1.85rem;">Admin Sign Up</h1>
          <p class="hero-subtitle">Authorized administration account registration</p>
        </div>

        <div class="login-card" style="padding:26px 26px 22px;">
          <?php if ($error !== ''): ?>
            <div class="alert alert-error" role="alert"><?= e($error) ?></div>
          <?php endif; ?>

          <form method="post" action="admin_signup.php" autocomplete="on">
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
                  <input id="full_name" name="full_name" type="text" value="<?= e($form['full_name']) ?>" placeholder="Administrator name" required>
                </div>
              </div>

              <div class="field-group" style="margin-bottom:14px;">
                <label for="username" class="field-label">Admin Username *</label>
                <div class="input-wrap<?= !empty($fieldErrors['username']) ? ' is-invalid' : '' ?>">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <rect x="3" y="4" width="18" height="16" rx="2"/><line x1="7" y1="9" x2="17" y2="9"/><line x1="7" y1="13" x2="13" y2="13"/>
                    </svg>
                  </span>
                  <input id="username" name="username" type="text" value="<?= e($form['username']) ?>" placeholder="e.g. registrar_riit" required>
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
                  <input id="email" name="email" type="email" value="<?= e($form['email']) ?>" placeholder="office@riit.edu.in" required>
                </div>
              </div>

              <div class="field-group" style="margin-bottom:14px;">
                <label for="office" class="field-label">Office / Unit *</label>
                <div class="input-wrap">
                  <span class="input-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M3 21h18"/><path d="M5 21V7l7-4 7 4v14"/><path d="M9 21v-6h6v6"/>
                    </svg>
                  </span>
                  <select id="office" name="office" required>
                    <?php foreach ($offices as $off): ?>
                      <option value="<?= e($off) ?>"<?= $form['office'] === $off ? ' selected' : '' ?>><?= e($off) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
            </div>

            <div class="field-group" style="margin-bottom:14px;">
              <label for="setup_code" class="field-label">Admin Authorization Code *</label>
              <div class="input-wrap<?= !empty($fieldErrors['setup_code']) ? ' is-invalid' : '' ?>">
                <span class="input-icon" aria-hidden="true">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                  </svg>
                </span>
                <input id="setup_code" name="setup_code" type="password" placeholder="Enter official authorization code" autocomplete="off" required>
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
                  <input id="password" name="password" type="password" placeholder="Min. 8 characters" autocomplete="new-password" required>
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
                <a href="admin_signup.php?refresh_captcha=1" class="refresh-btn" title="Refresh captcha" aria-label="Refresh security captcha">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>
                    <path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/>
                  </svg>
                </a>
              </div>
            </div>

            <button type="submit" class="submit-btn btn-admin">
              <span>Create Admin Account</span>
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
              <a href="teacher_signup.php">Teacher</a>
              <span>&bull;</span>
              <a href="principal_signup.php">Principal</a>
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
