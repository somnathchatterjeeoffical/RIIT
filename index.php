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

// Pure server-side CAPTCHA refresh (works with zero JavaScript)
if (isset($_GET['refresh_captcha'])) {
    riit_generate_captcha();
    $rk = trim((string) ($_GET['role'] ?? ''));
    riit_redirect($rk !== '' ? ('index.php?role=' . urlencode($rk)) : 'index.php');
}

$error = '';
$usernameVal = '';
$fieldErrors = ['username' => false, 'password' => false, 'captcha' => false];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usernameVal = trim((string) ($_POST['username'] ?? ''));
    $passwordVal = (string) ($_POST['password'] ?? '');
    $captchaVal = trim((string) ($_POST['captcha'] ?? ''));
    $csrfVal = (string) ($_POST['csrf_token'] ?? '');

    if (!riit_verify_csrf($csrfVal)) {
        $error = 'Your session expired. Please try signing in again.';
    } elseif ($usernameVal === '') {
        $error = 'Please enter your Username / User ID.';
        $fieldErrors['username'] = true;
    } elseif ($passwordVal === '') {
        $error = 'Please enter your password.';
        $fieldErrors['password'] = true;
    } elseif (!riit_verify_captcha($captchaVal)) {
        $error = 'Security verification code did not match. A new code has been generated.';
        $fieldErrors['captcha'] = true;
        riit_generate_captcha();
    } else {
        $pdo = riit_db();
        $stmt = $pdo->prepare(
            'SELECT id, username, full_name, email, role, password_hash FROM users WHERE username = :u OR email = :u LIMIT 1'
        );
        $stmt->execute([':u' => $usernameVal]);
        $user = $stmt->fetch();

        if ($user && password_verify($passwordVal, (string) $user['password_hash'])) {
            session_regenerate_id(true);
            unset($_SESSION['riit_captcha']);
            $_SESSION['riit_user'] = [
                'id' => (int) $user['id'],
                'username' => (string) $user['username'],
                'full_name' => (string) $user['full_name'],
                'email' => (string) $user['email'],
                'role' => (string) $user['role'],
            ];
            riit_flash('success', 'Welcome back, ' . $user['full_name'] . '!');
            riit_redirect('dashboard.php');
        }

        $error = 'Invalid username or password. Please try again.';
        $fieldErrors['username'] = true;
        $fieldErrors['password'] = true;
        riit_generate_captcha();
    }
}

$captchaVer = riit_captcha_version();
$notice = '';
if (isset($_GET['logged_out'])) {
    $notice = 'You have been signed out securely.';
} elseif (isset($_GET['registered'])) {
    $regUser = trim((string) ($_GET['user'] ?? ''));
    $regRole = trim((string) ($_GET['role'] ?? 'student'));
    $notice = match ($regRole) {
        'teacher' => 'Teacher / Faculty account created successfully! Please sign in with your Employee ID or email.',
        'principal' => 'Principal account created successfully! Please sign in with your username or email.',
        'admin' => 'Administrator account created successfully! Please sign in with your username or email.',
        'guardian' => 'Guardian account created successfully! Sign in to monitor your ward\'s academic progress.',
        default => 'Student account created successfully! Please sign in with your Roll Number or email.',
    };
    if ($usernameVal === '' && $regUser !== '') {
        $usernameVal = $regUser;
    }
}

$initialRole = strtolower(trim((string) ($_GET['role'] ?? $_POST['ui_role'] ?? 'student')));
$validRoles = ['student', 'teacher', 'principal', 'admin', 'guardian'];
if (!in_array($initialRole, $validRoles, true)) {
    $initialRole = 'student';
}

$initialTab = (strtolower(trim((string) ($_GET['tab'] ?? 'login'))) === 'signup') ? 'signup' : 'login';

$roleMeta = [
    'student' => [
        'label' => 'Student',
        'sub' => 'Sign in to access your student university portal',
        'placeholder' => 'Roll No / Reg No / Email',
    ],
    'teacher' => [
        'label' => 'Teacher',
        'sub' => 'Sign in to access faculty & marksheet tools',
        'placeholder' => 'Employee ID / Email',
    ],
    'principal' => [
        'label' => 'Principal',
        'sub' => 'Sign in to executive principal portal',
        'placeholder' => 'Principal Username / Email',
    ],
    'admin' => [
        'label' => 'Admin',
        'sub' => 'Sign in to campus administration portal',
        'placeholder' => 'Admin Username / Email',
    ],
    'guardian' => [
        'label' => 'Guardian',
        'sub' => 'Monitor your ward\'s attendance, marks & fees',
        'placeholder' => 'Guardian Username / Email',
    ],
];
$curMeta = $roleMeta[$initialRole];

// Generate crisp radial sunburst-ribbon artwork SVG (matching Dashboard GK Teal & Lime palette!)
function riit_login_sunburst_svg(): string
{
    $palette = ['#133533','#1b4b49','#205856','#2c7874','#469e97','#7fd1c9','#c8f57b','#e7f7f5','#173f3d','#328680','#a5e3dc','#205856'];
    $out = '<svg class="art-svg" viewBox="0 0 420 620" preserveAspectRatio="xMidYMid slice" aria-hidden="true">';
    $out .= '<rect width="420" height="620" fill="#133332"/>';
    $rings = [
        [20, 60, 175, 86, -40, 210],
        [155, 315, 195, 92, 0, 360],
        [295, 560, 180, 88, 130, 370],
    ];
    foreach ($rings as $idx => [$cx, $cy, $rOut, $rIn, $aStart, $aEnd]) {
        $steps = ($idx === 1) ? 92 : 60;
        for ($i = 0; $i < $steps; $i++) {
            $a1 = $aStart + (($aEnd - $aStart) * ($i / $steps));
            $a2 = $aStart + (($aEnd - $aStart) * (($i + 0.92) / $steps));
            $x1o = $cx + $rOut * cos(deg2rad($a1)); $y1o = $cy + $rOut * sin(deg2rad($a1));
            $x2o = $cx + $rOut * cos(deg2rad($a2)); $y2o = $cy + $rOut * sin(deg2rad($a2));
            $x2i = $cx + $rIn  * cos(deg2rad($a2)); $y2i = $cy + $rIn  * sin(deg2rad($a2));
            $x1i = $cx + $rIn  * cos(deg2rad($a1)); $y1i = $cy + $rIn  * sin(deg2rad($a1));
            $col = $palette[($i * 3 + $idx * 5) % count($palette)];
            $out .= sprintf(
                '<path d="M %.1f %.1f L %.1f %.1f L %.1f %.1f L %.1f %.1f Z" fill="%s" opacity="0.94"/>',
                $x1o, $y1o, $x2o, $y2o, $x2i, $y2i, $x1i, $y1i, $col
            );
        }
        $out .= sprintf('<circle cx="%d" cy="%d" r="%d" fill="#133332"/>', $cx, $cy, $rIn - 2);
    }
    $out .= '</svg>';
    return $out;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Raniganj Institute of Information Technology — RIIT College Management System</title>
  <?= function_exists('riit_knu_favicon_tag') ? riit_knu_favicon_tag() : riit_favicon_tag() ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; min-height: 100svh; }
    body {
      font-family: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
      background: #eef3f2;
      color: #132625;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 20px 16px;
      -webkit-font-smoothing: antialiased;
    }

    .auth-shell {
      width: 100%;
      max-width: 980px;
      min-height: 590px;
      background: #ffffff;
      border-radius: 24px;
      overflow: hidden;
      display: grid;
      grid-template-columns: 42% 58%;
      box-shadow: 0 30px 70px rgba(22, 61, 59, 0.16), 0 6px 18px rgba(22, 61, 59, 0.06);
      border: 1px solid #dce6e5;
      position: relative;
    }

    /* LEFT ARTWORK PANEL */
    .auth-art {
      position: relative;
      background: #133332;
      overflow: visible;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      padding: 22px;
      z-index: 2;
    }
    .art-clip {
      position: absolute;
      inset: 0;
      overflow: hidden;
      z-index: 0;
    }
    .art-svg { width: 100%; height: 100%; display: block; }
    .art-scrim {
      position: absolute;
      inset: 0;
      background: linear-gradient(180deg, rgba(19, 51, 50, 0.56) 0%, rgba(19, 51, 50, 0.14) 50%, rgba(19, 51, 50, 0.72) 100%);
    }
    .art-brand {
      position: relative;
      z-index: 2;
      display: flex;
      align-items: center;
      gap: 9px;
      background: rgba(19, 51, 50, 0.72);
      backdrop-filter: blur(8px);
      border: 1px solid rgba(255, 255, 255, 0.22);
      border-radius: 14px;
      padding: 9px 11px;
      color: #ffffff;
    }
    .art-logo {
      width: 34px;
      height: 34px;
      border-radius: 8px;
      background: #ffffff;
      padding: 2px;
      object-fit: contain;
      flex-shrink: 0;
    }
    .art-title { font-size: 0.74rem; font-weight: 800; line-height: 1.2; }
    .art-sub { font-size: 0.62rem; opacity: 0.88; margin-top: 2px; color: #dff3f0; }

    .art-foot {
      position: relative;
      z-index: 2;
      color: #e6f2f1;
      font-size: 0.71rem;
      line-height: 1.45;
      background: rgba(19, 51, 50, 0.76);
      backdrop-filter: blur(8px);
      border: 1px solid rgba(255, 255, 255, 0.18);
      border-radius: 12px;
      padding: 9px 12px;
    }
    .art-foot strong { color: #c8f57b; }

    /* FLOATING NOTCH TABS CROSSING THE SEAM */
    .seam-tabs {
      position: absolute;
      right: -2px;
      top: 50%;
      transform: translateY(-50%);
      display: flex;
      flex-direction: column;
      gap: 4px;
      z-index: 5;
    }
    .seam-btn {
      border: 0;
      padding: 13px 22px 13px 24px;
      font-family: inherit;
      font-size: 0.76rem;
      font-weight: 800;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      cursor: pointer;
      border-radius: 999px 0 0 999px;
      background: rgba(19, 51, 50, 0.68);
      color: #e7f5f4;
      backdrop-filter: blur(6px);
      transition: all 0.18s ease;
      text-align: center;
      min-width: 112px;
    }
    .seam-btn:hover { background: rgba(19, 51, 50, 0.92); color: #c8f57b; }
    .seam-btn.is-active {
      background: #ffffff;
      color: #163d3b;
      box-shadow: -8px 6px 18px rgba(17, 50, 48, 0.18);
    }

    /* RIGHT WHITE FORM PANE */
    .auth-main {
      background: #ffffff;
      padding: 34px 44px 30px;
      display: flex;
      flex-direction: column;
      justify-content: center;
      position: relative;
      z-index: 1;
    }
    .badge-av {
      width: 58px;
      height: 58px;
      border-radius: 50%;
      margin: 0 auto 10px;
      background: radial-gradient(circle at 35% 28%, #469e97 0%, #205856 58%, #163d3b 100%);
      color: #c8f57b;
      display: flex;
      align-items: center;
      justify-content: center;
      box-shadow: 0 12px 24px rgba(32, 88, 86, 0.28);
    }
    .badge-av svg { width: 26px; height: 26px; }
    .auth-heading {
      margin: 0;
      text-align: center;
      font-size: 1.32rem;
      font-weight: 800;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      color: #163d3b;
    }
    .auth-sub {
      margin: 4px 0 14px;
      text-align: center;
      font-size: 0.78rem;
      color: #647574;
    }

    /* 5-Role Pill Switcher */
    .role-strip {
      display: grid;
      grid-template-columns: repeat(5, minmax(0, 1fr));
      gap: 4px;
      background: #f0f5f4;
      border: 1px solid #dce6e5;
      border-radius: 999px;
      padding: 3px;
      margin-bottom: 16px;
    }
    .role-pill {
      border: 0;
      background: transparent;
      color: #536b6a;
      font-family: inherit;
      font-size: 0.69rem;
      font-weight: 700;
      padding: 6px 4px;
      border-radius: 999px;
      cursor: pointer;
      transition: all 0.14s ease;
    }
    .role-pill:hover { color: #163d3b; }
    .role-pill.is-active {
      background: #205856;
      color: #c8f57b;
      box-shadow: 0 4px 12px rgba(32, 88, 86, 0.24);
    }

    .auth-pane { display: none; }
    .auth-pane.is-active {
      display: block;
      animation: authPaneSlide 0.34s cubic-bezier(0.22, 1, 0.36, 1) both;
    }
    @keyframes authPaneSlide {
      from { opacity: 0; transform: translateX(22px) scale(0.985); }
      to   { opacity: 1; transform: translateX(0) scale(1); }
    }
    @keyframes suCardIn {
      from { opacity: 0; transform: translateY(14px) translateX(10px) scale(0.97); }
      to   { opacity: 1; transform: translateY(0) translateX(0) scale(1); }
    }
    .auth-pane.is-active .su-item {
      opacity: 0;
      animation: suCardIn 0.38s cubic-bezier(0.22, 1, 0.36, 1) forwards;
    }
    .auth-pane.is-active .su-item:nth-child(1) { animation-delay: 0.05s; }
    .auth-pane.is-active .su-item:nth-child(2) { animation-delay: 0.11s; }
    .auth-pane.is-active .su-item:nth-child(3) { animation-delay: 0.17s; }
    .auth-pane.is-active .su-item:nth-child(4) { animation-delay: 0.23s; }
    .auth-pane.is-active .su-item:nth-child(5) { animation-delay: 0.29s; }
    .badge-av.is-pop { animation: badgePop 0.34s cubic-bezier(0.34, 1.56, 0.64, 1); }
    @keyframes badgePop {
      0% { transform: scale(0.76) rotate(-8deg); opacity: 0.6; }
      100% { transform: scale(1) rotate(0deg); opacity: 1; }
    }

    .f-group { margin-bottom: 12px; }
    .f-lbl {
      display: flex;
      align-items: center;
      gap: 6px;
      font-size: 0.74rem;
      font-weight: 700;
      color: #163d3b;
      margin-bottom: 5px;
    }
    .f-lbl svg { width: 13px; height: 13px; color: #205856; }
    .f-in-wrap {
      display: flex;
      align-items: center;
      background: #f3f7f6;
      border: 1.5px solid #dce6e5;
      border-radius: 11px;
      padding: 0 12px;
      height: 42px;
      transition: border-color 0.14s ease, background 0.14s ease, box-shadow 0.14s ease;
    }
    .f-in-wrap:focus-within {
      background: #ffffff;
      border-color: #205856;
      box-shadow: 0 0 0 3px rgba(32, 88, 86, 0.12);
    }
    .f-in-wrap.is-invalid { border-color: #dc2626; background: #fef2f2; }
    .f-in-wrap input {
      border: 0;
      outline: 0;
      background: transparent;
      flex: 1;
      font-family: inherit;
      font-size: 0.84rem;
      color: #132625;
      min-width: 0;
    }
    .eye-btn {
      border: 0;
      background: transparent;
      color: #647574;
      cursor: pointer;
      padding: 4px;
      display: inline-flex;
    }

    .cap-row {
      display: grid;
      grid-template-columns: 122px 1fr 38px;
      gap: 7px;
      align-items: center;
    }
    .cap-img {
      height: 42px;
      border: 1.5px solid #dce6e5;
      border-radius: 11px;
      overflow: hidden;
      background: #f3f7f6;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .cap-img img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .cap-ref {
      width: 38px;
      height: 42px;
      border-radius: 11px;
      border: 1.5px solid #dce6e5;
      background: #f3f7f6;
      color: #205856;
      display: flex;
      align-items: center;
      justify-content: center;
      text-decoration: none;
    }
    .cap-ref:hover { background: #dff3f0; }

    .primary-pill-btn {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      width: 198px;
      height: 43px;
      margin: 16px auto 10px;
      border: 0;
      border-radius: 999px;
      background: linear-gradient(135deg, #276a68 0%, #163d3b 100%);
      color: #ffffff;
      font-family: inherit;
      font-size: 0.82rem;
      font-weight: 800;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      cursor: pointer;
      box-shadow: 0 12px 24px rgba(32, 88, 86, 0.3);
      transition: transform 0.14s ease, filter 0.14s ease;
    }
    .primary-pill-btn:hover { filter: brightness(1.06); transform: translateY(-1px); }

    .auth-foot {
      display: flex;
      justify-content: center;
      align-items: center;
      gap: 14px;
      font-size: 0.76rem;
      color: #647574;
      margin-top: 6px;
    }
    .auth-foot a, .auth-foot button {
      border: 0;
      background: transparent;
      color: #205856;
      font-family: inherit;
      font-size: 0.76rem;
      font-weight: 700;
      cursor: pointer;
      text-decoration: none;
      padding: 0;
    }
    .auth-foot a:hover, .auth-foot button:hover { text-decoration: underline; }

    .alert-box {
      padding: 9px 12px;
      border-radius: 10px;
      font-size: 0.78rem;
      font-weight: 600;
      margin-bottom: 12px;
    }
    .alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; }
    .alert-ok { background: #e8f6f2; border: 1px solid #9dd1cb; color: #164f4b; }

    /* Sign Up 5-Role Cards inside same Split Card */
    .su-list { display: flex; flex-direction: column; gap: 9px; margin-top: 8px; }
    .su-item {
      display: flex;
      align-items: center;
      gap: 12px;
      padding: 10px 14px;
      border: 1.5px solid #dce6e5;
      border-radius: 12px;
      background: #f4f8f7;
      text-decoration: none;
      color: #132625;
      transition: all 0.14s ease;
    }
    .su-item:hover {
      background: #ffffff;
      border-color: #205856;
      transform: translateX(6px) scale(1.01);
      box-shadow: 0 10px 22px rgba(32, 88, 86, 0.14);
    }
    .su-item:hover .su-ico { transform: scale(1.1) rotate(-4deg); background: #205856; color: #c8f57b; }
    .su-ico { transition: all 0.2s cubic-bezier(0.34, 1.56, 0.64, 1); }
    .su-item:hover .su-arrow { transform: translateX(4px); }
    .su-arrow { transition: transform 0.18s ease; }
    .su-ico {
      width: 36px;
      height: 36px;
      border-radius: 10px;
      background: #dff3f0;
      color: #205856;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }
    .su-ico svg { width: 18px; height: 18px; }
    .su-title { font-size: 0.84rem; font-weight: 800; color: #163d3b; }
    .su-desc { font-size: 0.71rem; color: #647574; }
    .su-arrow { margin-left: auto; width: 16px; height: 16px; color: #205856; flex-shrink: 0; }

    .mini-footer {
      margin-top: 14px;
      font-size: 0.71rem;
      color: #647574;
      text-align: center;
    }

    @media (max-width: 820px) {
      .auth-shell { grid-template-columns: 1fr; max-width: 460px; min-height: 0; }
      .auth-art { min-height: 155px; padding: 16px; }
      .seam-tabs {
        position: static;
        transform: none;
        flex-direction: row;
        justify-content: center;
        margin-top: 12px;
      }
      .seam-btn { border-radius: 999px; padding: 8px 18px; min-width: 0; }
      .auth-main { padding: 24px 22px 24px; }
      .role-strip { grid-template-columns: repeat(3, 1fr); border-radius: 14px; }
      .cap-row { grid-template-columns: 106px 1fr 36px; }
    }
  </style>
</head>
<body data-role="<?= e($initialRole) ?>">
  <main class="auth-shell" aria-label="RIIT Portal Authentication">
    <!-- Left Geometric Artwork Panel + Dual Logos + Floating Seam Tabs -->
    <aside class="auth-art">
      <div class="art-clip">
        <?= riit_login_sunburst_svg() ?>
        <div class="art-scrim"></div>
      </div>

      <div class="art-brand">
        <?= riit_knu_logo_markup('art-logo') ?>
        <?= riit_logo_markup('art-logo') ?>
        <div style="min-width:0;">
          <div class="art-title"><?= e(RIIT_FULL_NAME) ?></div>
          <div class="art-sub">Affiliated to Kazi Nazrul University (KNU) &bull; Code 211</div>
        </div>
      </div>

      <div class="seam-tabs" role="tablist" aria-label="Login or Sign Up">
        <button type="button" class="seam-btn<?= $initialTab === 'signup' ? ' is-active' : '' ?>" data-authtab="signup" role="tab">Sign Up</button>
        <button type="button" class="seam-btn<?= $initialTab === 'login' ? ' is-active' : '' ?>" data-authtab="login" role="tab">Login</button>
      </div>

      <div class="art-foot">
        <strong>Official Campus Portal</strong> &bull; Unified login for Student, Teacher, Principal, Admin &amp; Guardian accounts.
      </div>
    </aside>

    <!-- Right Clean White Form Pane -->
    <section class="auth-main">
      <div class="badge-av" id="authBadgeIcon" aria-hidden="true">
        <?php if ($initialTab === 'signup'): ?>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
        <?php else: ?>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        <?php endif; ?>
      </div>

      <!-- ===== LOGIN PANE ===== -->
      <div class="auth-pane<?= $initialTab === 'login' ? ' is-active' : '' ?>" data-authpane="login">
        <h1 class="auth-heading">Login</h1>
        <p class="auth-sub" id="roleSubText"><?= e($curMeta['sub']) ?></p>

        <div class="role-strip" role="group" aria-label="Select Role">
          <?php foreach ($roleMeta as $rk => $rm): ?>
            <button type="button" class="role-pill<?= $initialRole === $rk ? ' is-active' : '' ?>" data-role-ui="<?= e($rk) ?>"><?= e($rm['label']) ?></button>
          <?php endforeach; ?>
        </div>

        <?php if ($notice !== ''): ?>
          <div class="alert-box alert-ok" role="status"><?= e($notice) ?></div>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
          <div class="alert-box alert-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="index.php" autocomplete="on">
          <?= riit_csrf_field() ?>
          <input type="hidden" name="ui_role" id="uiRoleInput" value="<?= e($initialRole) ?>">

          <div class="f-group">
            <label for="username" class="f-lbl">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8"/></svg>
              <span>Username / Email</span>
            </label>
            <div class="f-in-wrap<?= $fieldErrors['username'] ? ' is-invalid' : '' ?>">
              <input id="username" name="username" type="text" value="<?= e($usernameVal) ?>" placeholder="<?= e($curMeta['placeholder']) ?>" autocomplete="username" required>
            </div>
          </div>

          <div class="f-group">
            <label for="password" class="f-lbl">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
              <span>Password</span>
            </label>
            <div class="f-in-wrap<?= $fieldErrors['password'] ? ' is-invalid' : '' ?>">
              <input id="password" name="password" type="password" placeholder="••••••••" autocomplete="current-password" required>
              <button type="button" class="eye-btn" id="togglePw" aria-label="Show or hide password">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
              </button>
            </div>
          </div>

          <div class="f-group">
            <label for="captcha" class="f-lbl">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
              <span>Security Verification</span>
            </label>
            <div class="cap-row">
              <div class="cap-img"><img src="captcha.php?v=<?= e((string) $captchaVer) ?>" alt="Security captcha"></div>
              <div class="f-in-wrap<?= $fieldErrors['captcha'] ? ' is-invalid' : '' ?>">
                <input id="captcha" name="captcha" type="text" maxlength="6" placeholder="Enter code" autocomplete="off" required>
              </div>
              <a href="index.php?refresh_captcha=1&amp;role=<?= e(urlencode($initialRole)) ?>" id="capRefreshLink" class="cap-ref" title="Refresh captcha" aria-label="Refresh captcha">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
              </a>
            </div>
          </div>

          <button type="submit" class="primary-pill-btn">Login</button>

          <div class="auth-foot">
            <a href="forgot_password.php">Forgot Password?</a>
            <span>&bull;</span>
            <button type="button" data-authtab="signup">Create Account (Sign Up)</button>
          </div>
        </form>
      </div>

      <!-- ===== SIGN UP PANE (ALL 5 ROLES) ===== -->
      <div class="auth-pane<?= $initialTab === 'signup' ? ' is-active' : '' ?>" data-authpane="signup">
        <h1 class="auth-heading">Sign Up</h1>
        <p class="auth-sub">Select your role to register on the official RIIT portal</p>

        <div class="su-list">
          <a href="student_signup.php" class="su-item">
            <span class="su-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg></span>
            <div><div class="su-title">Student Sign Up</div><div class="su-desc">Roll Number, BCA/BBA course &amp; semester</div></div>
            <svg class="su-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
          </a>
          <a href="teacher_signup.php" class="su-item">
            <span class="su-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg></span>
            <div><div class="su-title">Teacher / Faculty Sign Up</div><div class="su-desc">Employee ID, department &amp; designation</div></div>
            <svg class="su-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
          </a>
          <a href="principal_signup.php" class="su-item">
            <span class="su-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21h18"/><path d="M5 21V7l7-4 7 4v14"/><path d="M9 21v-6h6v6"/></svg></span>
            <div><div class="su-title">Principal Sign Up</div><div class="su-desc">Executive portal with authorization code</div></div>
            <svg class="su-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
          </a>
          <a href="admin_signup.php" class="su-item">
            <span class="su-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg></span>
            <div><div class="su-title">Admin Sign Up</div><div class="su-desc">Administrator account with authorization code</div></div>
            <svg class="su-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
          </a>
          <a href="guardian_signup.php" class="su-item">
            <span class="su-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/></svg></span>
            <div><div class="su-title">Guardian / Parent Sign Up</div><div class="su-desc">Track ward&rsquo;s attendance, marks &amp; fees</div></div>
            <svg class="su-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
          </a>
        </div>

        <div class="auth-foot" style="margin-top:14px;">
          <button type="button" data-authtab="login">&larr; Already have an account? Login</button>
        </div>
      </div>
    </section>
  </main>

  <footer class="mini-footer">
    &copy; <?= e(date('Y')) ?> <strong><?= e(RIIT_FULL_NAME) ?> (<?= e(RIIT_SHORT_NAME) ?>)</strong> &bull; Affiliated to Kazi Nazrul University (KNU)
  </footer>

  <script>
  (function () {
    var meta = <?= json_encode($roleMeta, JSON_UNESCAPED_UNICODE) ?>;
    var roleBtns = document.querySelectorAll('.role-pill[data-role-ui]');
    var roleIn = document.getElementById('uiRoleInput');
    var subEl = document.getElementById('roleSubText');
    var uEl = document.getElementById('username');
    var capRef = document.getElementById('capRefreshLink');

    roleBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var r = btn.getAttribute('data-role-ui');
        if (!meta[r]) return;
        document.body.setAttribute('data-role', r);
        if (roleIn) roleIn.value = r;
        roleBtns.forEach(function (b) { b.classList.toggle('is-active', b === btn); });
        if (subEl) subEl.textContent = meta[r].sub;
        if (uEl) uEl.placeholder = meta[r].placeholder;
        if (capRef) capRef.href = 'index.php?refresh_captcha=1&role=' + encodeURIComponent(r);
      });
    });

    var badgeEl = document.getElementById('authBadgeIcon');
    var iconLogin = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>';
    var iconSignup = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>';
    function switchTab(t) {
      document.querySelectorAll('.seam-btn[data-authtab]').forEach(function (b) {
        b.classList.toggle('is-active', b.getAttribute('data-authtab') === t);
      });
      document.querySelectorAll('.auth-pane[data-authpane]').forEach(function (p) {
        var on = p.getAttribute('data-authpane') === t;
        p.classList.remove('is-active');
        if (on) { void p.offsetWidth; p.classList.add('is-active'); }
      });
      if (badgeEl) {
        badgeEl.innerHTML = (t === 'signup') ? iconSignup : iconLogin;
        badgeEl.classList.remove('is-pop');
        void badgeEl.offsetWidth;
        badgeEl.classList.add('is-pop');
      }
    }
    document.querySelectorAll('[data-authtab]').forEach(function (el) {
      el.addEventListener('click', function () { switchTab(el.getAttribute('data-authtab')); });
    });

    var pw = document.getElementById('password'), tg = document.getElementById('togglePw');
    if (pw && tg) tg.addEventListener('click', function () { pw.type = pw.type === 'password' ? 'text' : 'password'; });
  })();
  </script>
</body>
</html>
