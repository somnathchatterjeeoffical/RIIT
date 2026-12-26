<?php
declare(strict_types=1);

define('RIIT_CMS', true);
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/theme.php';

riit_start_session();

$message = '';
$error = '';
$identifier = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $csrf = (string) ($_POST['csrf_token'] ?? '');

    if (!riit_verify_csrf($csrf)) {
        $error = 'Invalid session token. Please try again.';
    } elseif ($identifier === '') {
        $error = 'Please enter your Username / User ID or registered email.';
    } else {
        $pdo = riit_db();
        $stmt = $pdo->prepare('INSERT INTO password_resets (identifier, ip_address) VALUES (?, ?)');
        $stmt->execute([$identifier, (string) ($_SERVER['REMOTE_ADDR'] ?? '')]);
        $message = 'Your password reset request has been logged for review by the RIIT IT Cell. If the account exists, instructions will be shared shortly.';
        $identifier = '';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Reset Password — <?= e(RIIT_SHORT_NAME) ?> CMS</title>
  <?= riit_favicon_tag() ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Lora:wght@600;700&display=swap" rel="stylesheet">
  <?php riit_login_styles(); ?>
</head>
<body>
  <main class="portal-shell">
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
        <div class="aside-kicker">Account Recovery</div>
        <h2 class="aside-headline">Need Help Signing In?</h2>
        <p class="aside-desc">
          Submit your registered Username, User ID, or college email address. The RIIT IT Cell will review the request and help restore access securely.
        </p>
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

    <section class="portal-main">
      <div class="auth-panel">
        <div class="hero">
          <h1 class="hero-title">Reset Password</h1>
          <p class="hero-subtitle">Submit a recovery request to the college IT cell</p>
        </div>

        <div class="login-card">
          <?php if ($error !== ''): ?>
            <div class="alert alert-error" role="alert"><?= e($error) ?></div>
          <?php endif; ?>
          <?php if ($message !== ''): ?>
            <div class="alert alert-success" role="status"><?= e($message) ?></div>
          <?php endif; ?>

          <form method="post" action="forgot_password.php">
            <?= riit_csrf_field() ?>
            <div class="field-group">
              <label for="identifier" class="field-label">Username or Registered Email</label>
              <div class="input-wrap">
                <span class="input-icon" aria-hidden="true">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="2" y="4" width="20" height="16" rx="2"/>
                    <path d="m22 7-10 6L2 7"/>
                  </svg>
                </span>
                <input
                  id="identifier"
                  name="identifier"
                  type="text"
                  value="<?= e($identifier) ?>"
                  placeholder="e.g. admin or name@riit.edu.in"
                  required
                >
              </div>
            </div>

            <button type="submit" class="submit-btn">
              <span>Submit Reset Request</span>
            </button>

            <div class="card-footer" style="justify-content:center;">
              <a href="index.php" class="forgot-link">&larr; Back to Sign In</a>
            </div>
          </form>
        </div>
      </div>
    </section>
  </main>
</body>
</html>
