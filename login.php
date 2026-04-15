<?php
require_once 'config/database.php';
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS is_verified TINYINT(1) DEFAULT 0");
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS verify_token VARCHAR(64) DEFAULT NULL");
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS verify_token_expires DATETIME DEFAULT NULL");
// ── Gibberish domain detector ─────────────────────────────────────────────
function _isGibberishEmailDomain(string $domain): bool {
    // Extract the main domain name part (before the last dot)
    $parts = explode('.', $domain);
    $sld   = $parts[0]; // e.g. "ljsgfjshgjsf" from "ljsgfjshgjsf.com"

    if (strlen($sld) < 2) return true;

    $lower = strtolower($sld);

    // 1. Vowel ratio — real words always have vowels
    $vowels     = preg_match_all('/[aeiou]/', $lower);
    $vowelRatio = strlen($lower) > 0 ? $vowels / strlen($lower) : 0;
    if (strlen($lower) >= 6 && $vowelRatio < 0.15) return true;

    // 2. Max consecutive consonants — 5+ = gibberish
    $maxRun = 0;
    $run    = 0;
    for ($i = 0; $i < strlen($lower); $i++) {
        if (preg_match('/[bcdfghjklmnpqrstvwxyz]/', $lower[$i])) {
            $run++;
            if ($run > $maxRun) $maxRun = $run;
        } else {
            $run = 0;
        }
    }
    if ($maxRun >= 5) return true;

    // 3. Same character repeated 4+ times in a row
    if (preg_match('/(.)\1{3,}/', $lower)) return true;

    // 4. Local part starting with a digit is suspicious
    if (preg_match('/^\d/', $sld)) return true;

    // 5. Domain too short (1–2 chars before dot = not real)
    if (strlen($sld) <= 2) return true;

    return false;
}
// Ensure username column exists before any query uses it
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS username VARCHAR(50) DEFAULT NULL");

// Grab redirect destination early (from GET or POST hidden field)
$redirect_to = $_GET['redirect'] ?? $_POST['redirect'] ?? '';
// Sanitize: only allow relative paths within the site
if ($redirect_to && (strpos($redirect_to, '//') !== false || strpos($redirect_to, 'http') === 0)) {
    $redirect_to = '';
}

// Already logged in — send to redirect destination or default
if (isLoggedIn()) {
    redirect($redirect_to ? SITE_URL . '/' . ltrim($redirect_to, '/') : SITE_URL);
}

$mode = $_GET['mode'] ?? 'login';
$error = '';
$error_type = ''; // 'blocked' | 'deleted' | 'invalid'
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch. Please try again.';
        $error_type = 'invalid';
    } elseif ($_POST['action'] === 'login') {
        $identifier = sanitize($conn, trim($_POST['email'] ?? ''));
        $password   = $_POST['password'] ?? '';

        // Ensure username column exists (safe for fresh installs)
        $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS username VARCHAR(50) DEFAULT NULL");

        $id_esc = $conn->real_escape_string($identifier);

        // ── Step 1: Check if account exists at all (no is_blocked filter) ──
        $user_any = $conn->query(
            "SELECT * FROM users WHERE (email='$id_esc' OR username='$id_esc') LIMIT 1"
        )->fetch_assoc();

        if (!$user_any) {
            // No account found with this email/username at all
            // Could be wrong credentials OR a deleted account — we show a helpful message
            $error = 'No account was found with this email or username. It may have been removed or never existed.';
            $error_type = 'deleted';

        } elseif ((int)$user_any['is_blocked'] === 1) {
            // ── Account is BLOCKED ──
            $error = 'Your account has been suspended due to a violation of our community guidelines or reports from other users. If you believe this is a mistake, please contact our support team to appeal.';
            $error_type = 'blocked';

        } elseif (!password_verify($password, $user_any['password'])) {
            // ── Wrong password ──
            $error = 'Invalid email/username or password. Please try again.';
            $error_type = 'invalid';
        } elseif ((int)$user_any['is_verified'] === 0) {
    $_SESSION['pending_verify_email'] = $user_any['email'];
    $_SESSION['pending_verify_name']  = $user_any['name'];
    $error = 'Please verify your email address before signing in.';
    $error_type = 'unverified';
    // Add a resend link in the error display
        } else {
            // ── All good — log the user in ──
            $_SESSION['user_id'] = $user_any['id'];
            $_SESSION['name']    = $user_any['name'];
            $_SESSION['email']   = $user_any['email'];
           $_SESSION['role']    = $user_any['role'];
            // Notify user to verify phone if not yet done
            if (empty($user_any['phone']) || empty($user_any['phone_verified'])) {
                $_SESSION['notify_verify_phone'] = true;
            }
            if ($redirect_to) {
                redirect(SITE_URL . '/' . ltrim($redirect_to, '/'));
            } elseif (in_array($user_any['role'], ['admin','editor','author'])) {
                redirect(SITE_URL . '/admin/');
            } else {
                redirect(SITE_URL);
            }
        }

    } elseif ($_POST['action'] === 'register') {
        $name     = trim($_POST['name'] ?? '');
        $username = trim(strtolower($_POST['username'] ?? ''));
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';

        // ── Full Name validation ────────────────────────────────────
        $name_esc = $conn->real_escape_string($name);
        if (strlen($name) < 2) {
            $error = 'Full name must be at least 2 characters.';
        } elseif (strlen($name) > 50) {
            $error = 'Full name must not exceed 50 characters.';
        } elseif (!preg_match('/^[A-Z][a-z]+( [A-Z][a-z]*)*$/', $name)) {
            $error = 'Full name must start with a capital letter and contain only letters (e.g. John, John Smith, John Michael Smith).';
        }
        // ── Username validation (mandatory, unique) ────────────────
        elseif ($username === '') {
            $error = 'Username is required. Please choose a username.';
        } elseif (strlen($username) < 3) {
            $error = 'Username must be at least 3 characters.';
        } elseif (strlen($username) > 30) {
            $error = 'Username must not exceed 30 characters.';
        } elseif (!preg_match('/^[a-z][a-z]*[0-9!@#$%^&*_\.\-]*$/', $username)) {
            $error = 'Username must start with a lowercase letter, followed by lowercase letters, then optionally numbers or special characters.';
        } elseif ($conn->query("SELECT id FROM users WHERE username='" . $conn->real_escape_string($username) . "'")->num_rows > 0) {
            $error = 'This username is already taken. Please choose a different one.';
        }
        // ── Email validation — TLD capped at 15 chars ──
        elseif (strlen($email) > 150) {
            $error = 'Email address is too long.';// ── Clean up expired unverified registrations so user can re-register ──
$email_esc_pre = $conn->real_escape_string($email);
$old_unverified = $conn->query(
    "SELECT id FROM users 
     WHERE email='$email_esc_pre' 
     AND is_verified=0 
     AND (verify_token_expires IS NULL OR verify_token_expires < NOW())"
)->fetch_assoc();

if ($old_unverified) {
    $conn->query("DELETE FROM users WHERE id=" . (int)$old_unverified['id']);
}
// ─────────────────────────────────────────────────────────────────────
        } elseif (
            !preg_match('/^[^@]+@[^@]+\.([a-zA-Z]{2,15})$/', $email, $m) ||
            !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            $error = 'Please enter a valid email address (e.g. john@example.com).';
       } elseif ($conn->query("SELECT id FROM users WHERE email='" . $conn->real_escape_string($email) . "' AND is_verified=1")->num_rows > 0) 
       {
            $error = 'An account with this email already exists. Try signing in instead.';
        } elseif (preg_match('/^[^a-zA-Z]/', substr($email, 0, strpos($email, '@')))) {
            $error = 'Email address must start with a letter (e.g. john@gmail.com).';
        } elseif (_isGibberishEmailDomain(strtolower(substr($email, strpos($email, '@') + 1)))) {
            $error = 'This email domain does not look real. Please use a trusted provider like Gmail, Outlook, or Yahoo.';
        } elseif (!checkdnsrr(substr($email, strpos($email, '@') + 1), 'MX') && !checkdnsrr(substr($email, strpos($email, '@') + 1), 'A')) {
            $error = 'This email domain does not exist. Please use a valid email address (e.g. gmail.com, yahoo.com).';
        }
        // ── Password validation ──────────────────────────────────────
        elseif (strlen($password) < 6) {
            $error = 'Password must be at least 6 characters.';
        } elseif (!preg_match('/^[A-Z][a-z]+[^a-zA-Z]+$/', $password)) {
            $error = 'Password must start with a capital letter, followed by lowercase letters, then numbers or special characters (e.g. John@123).';
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
       } else {
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS phone VARCHAR(20) DEFAULT NULL");
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS username VARCHAR(50) DEFAULT NULL");
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS is_verified TINYINT(1) DEFAULT 0");
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS verify_token VARCHAR(64) DEFAULT NULL");
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS verify_token_expires DATETIME DEFAULT NULL");

            $hashed    = password_hash($password, PASSWORD_BCRYPT);
            $name_esc  = $conn->real_escape_string($name);
            $email_esc = $conn->real_escape_string($email);
            $uname_esc = $username !== '' ? "'" . $conn->real_escape_string($username) . "'" : 'NULL';

            // Generate secure verification token
            $token         = bin2hex(random_bytes(32));
            $token_esc     = $conn->real_escape_string($token);
            $token_expires = date('Y-m-d H:i:s', strtotime('+24 hours'));

            $conn->query("INSERT INTO users (name, username, email, password, role, is_verified, verify_token, verify_token_expires)
                          VALUES ('$name_esc', $uname_esc, '$email_esc', '$hashed', 'subscriber', 0, '$token_esc', '$token_expires')");
            $new_user_id = $conn->insert_id;

            // Send verification email
            $verify_link = SITE_URL . '/verify-email.php?token=' . $token;
            $site_name   = siteName();

            $email_subject = "✅ Verify your email — {$site_name}";
            $email_body    = "
            <div style='font-family:Arial,sans-serif;max-width:560px;margin:0 auto;background:#f9f9f9;padding:32px;border-radius:12px'>
              <div style='text-align:center;margin-bottom:24px'>
                <h2 style='color:#1a3a1a;margin:0'>✉️ Verify Your Email</h2>
              </div>
              <div style='background:#fff;border-radius:10px;padding:28px;border:1px solid #e0e0e0'>
                <p style='color:#333;font-size:1rem;margin-top:0'>Hi <strong>" . htmlspecialchars($name) . "</strong>,</p>
                <p style='color:#555;line-height:1.6'>
                  Thanks for signing up at <strong>{$site_name}</strong>!
                  Please verify your email address by clicking the button below.
                </p>
                <div style='text-align:center;margin:32px 0'>
                  <a href='{$verify_link}'
                     style='background:#4a7a4a;color:#fff;padding:14px 36px;border-radius:100px;
                            text-decoration:none;font-weight:700;font-size:1rem;display:inline-block;
                            box-shadow:0 4px 14px rgba(74,122,74,0.35)'>
                    ✅ Verify My Email Address
                  </a>
                </div>
                <p style='color:#888;font-size:0.82rem;margin-bottom:0;line-height:1.6'>
                  This link expires in <strong>24 hours</strong>.<br>
                  If you didn't create this account, you can safely ignore this email.
                </p>
                <div style='margin-top:16px;padding:12px 16px;background:#f5f5f5;border-radius:8px;word-break:break-all'>
                  <span style='font-size:0.75rem;color:#888'>Or copy this link: </span><br>
                  <a href='{$verify_link}' style='font-size:0.75rem;color:#4a7a4a'>{$verify_link}</a>
                </div>
              </div>
              <p style='text-align:center;color:#aaa;font-size:0.75rem;margin-top:20px'>
                © " . date('Y') . " {$site_name}. All rights reserved.
              </p>
            </div>";

            // Send using your mailer
            $email_sent = false;
            try {
                require_once __DIR__ . '/includes/mailer.php';
                $email_sent = sendMail($email, $email_subject, $email_body);
            } catch (Exception $e) {
                $email_sent = false;
            }

            // Notify admins
            try {
                require_once __DIR__ . '/includes/notify.php';
                notifyAdmins($conn, 'new_user',
                    '👤 New User Registered',
                    $name . ' (' . $email . ') just joined — awaiting email verification',
                    SITE_URL . '/admin/users.php'
                );
            } catch (Exception $e) {}

            // Store email in session for the pending page
            $_SESSION['pending_verify_email'] = $email;
            $_SESSION['pending_verify_name']  = $name;

            redirect(SITE_URL . '/verify-email-pending.php' . ($email_sent ? '' : '?resend=1'));
        }
        $mode = 'register';
    }
}

$page_title = $mode === 'register' ? 'Create Account' : 'Sign In';
?>
<!DOCTYPE html>
<html lang="en" data-theme="">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $page_title ?> | <?= siteName() ?></title>
  <script>
    (function(){
      try {
        var t = localStorage.getItem('blogsite-theme-guest') || localStorage.getItem('blogsite-theme');
        if (t === 'dark') document.documentElement.setAttribute('data-theme','dark');
        else if (!t && window.matchMedia('(prefers-color-scheme: dark)').matches)
          document.documentElement.setAttribute('data-theme','dark');
      } catch(e){}
    })();
  </script>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" />
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css" />
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/dark-mode.css" />
  <style>
    /* ── Custom alert styles for blocked / deleted states ── */
    .flash-blocked {
      background: linear-gradient(135deg, #fff3cd, #ffeaa7);
      border: 1.5px solid #f6c90e;
      border-left: 5px solid #d97706;
      color: #7c4a00;
      border-radius: 12px;
      padding: 16px 18px;
      margin-bottom: 20px;
      font-size: 0.9rem;
      line-height: 1.6;
      display: flex;
      gap: 12px;
      align-items: flex-start;
    }
    .flash-blocked-icon {
      font-size: 1.5rem;
      flex-shrink: 0;
      margin-top: 1px;
    }
    .flash-deleted {
      background: linear-gradient(135deg, #fce4ec, #f8d7da);
      border: 1.5px solid #f48fb1;
      border-left: 5px solid #c62828;
      color: #7f0000;
      border-radius: 12px;
      padding: 16px 18px;
      margin-bottom: 20px;
      font-size: 0.9rem;
      line-height: 1.6;
      display: flex;
      gap: 12px;
      align-items: flex-start;
    }
    .flash-deleted-icon {
      font-size: 1.5rem;
      flex-shrink: 0;
      margin-top: 1px;
    }
    .flash-alert-title {
      font-weight: 700;
      font-size: 0.95rem;
      margin-bottom: 4px;
      display: block;
    }
    .flash-alert-body {
      display: block;
      opacity: 0.9;
    }
    .flash-alert-action {
      display: inline-block;
      margin-top: 10px;
      font-size: 0.82rem;
      font-weight: 600;
      padding: 5px 14px;
      border-radius: 100px;
      text-decoration: none;
      transition: opacity .15s;
    }
    .flash-alert-action:hover { opacity: 0.8; }
    .flash-blocked .flash-alert-action {
      background: #d97706;
      color: #fff;
    }
    .flash-deleted .flash-alert-action {
      background: #c62828;
      color: #fff;
    }
    [data-theme="dark"] .flash-blocked {
      background: linear-gradient(135deg, #2a1f00, #362800);
      border-color: #d97706;
      color: #fbbf24;
    }
    [data-theme="dark"] .flash-deleted {
      background: linear-gradient(135deg, #2a0000, #3d0000);
      border-color: #c62828;
      color: #fca5a5;
    }
  </style>
</head>
<body>
<div class="auth-page">
  <!-- Back to home link -->
  <a href="<?= SITE_URL ?>" class="auth-back-link">
    <i class="fa-solid fa-arrow-left"></i> Back to <?= siteName() ?>
  </a>
  <div class="auth-card">
    <div class="auth-logo">
      <a href="<?= SITE_URL ?>">📝 <?= siteName() ?></a>
    </div>

    <?php if($mode === 'login'): ?>
    <h1 class="auth-title">Welcome Back</h1>
    <p class="auth-subtitle">Sign in to your account to continue</p>

    <?php if($error && $error_type === 'blocked'): ?>
    <!-- ── BLOCKED account alert ── -->
    <div class="flash-blocked">
      <span class="flash-blocked-icon">🚫</span>
      <div>
        <span class="flash-alert-title">Account Suspended</span>
        <span class="flash-alert-body"><?= htmlspecialchars($error) ?></span>
        <a href="<?= SITE_URL ?>/contact.php" class="flash-alert-action">
          <i class="fa-solid fa-envelope" style="font-size:0.75rem"></i> Contact Support
        </a>
      </div>
    </div>

    <?php elseif($error && $error_type === 'deleted'): ?>
    <!-- ── DELETED account alert ── -->
    <div class="flash-deleted">
      <span class="flash-deleted-icon">⚠️</span>
      <div>
        <span class="flash-alert-title">Account Not Found</span>
        <span class="flash-alert-body"><?= htmlspecialchars($error) ?></span>
        <a href="login.php?mode=register" class="flash-alert-action">
          <i class="fa-solid fa-user-plus" style="font-size:0.75rem"></i> Create New Account
        </a>
      </div>
    </div>

    <?php elseif($error && $error_type === 'unverified'): ?>
    <!-- ── UNVERIFIED email alert ── -->
    <div style="background:linear-gradient(135deg,#eff6ff,#dbeafe);border:1.5px solid #93c5fd;border-left:5px solid #2563eb;color:#1e3a8a;border-radius:12px;padding:16px 18px;margin-bottom:20px;font-size:0.9rem;line-height:1.6;display:flex;gap:12px;align-items:flex-start">
      <span style="font-size:1.5rem;flex-shrink:0;margin-top:1px">✉️</span>
      <div>
        <span style="font-weight:700;font-size:0.95rem;margin-bottom:4px;display:block">Email Not Verified</span>
        <span style="display:block;opacity:0.9">Please verify your email address before signing in. Check your inbox for the verification link.</span>
        <?php if (!empty($_SESSION['pending_verify_email'])): ?>
        <a href="<?= SITE_URL ?>/verify-email-pending.php" style="display:inline-block;margin-top:10px;font-size:0.82rem;font-weight:600;padding:5px 14px;border-radius:100px;text-decoration:none;background:#2563eb;color:#fff;transition:opacity .15s">
          <i class="fa-solid fa-rotate-right" style="font-size:0.75rem"></i> Resend Verification Email
        </a>
        <?php endif; ?>
      </div>
    </div>

    <?php elseif($error): ?>
    <!-- ── Standard error (wrong password etc.) ── -->
    <div class="flash flash-error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if($success): ?><div class="flash flash-success"><?= $success ?></div><?php endif; ?>

    <form method="POST">
      <input type="hidden" name="action" value="login">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect_to) ?>">
      <div class="form-group">
        <label class="form-label">Email or Username</label>
        <input type="text" name="email" class="form-input" placeholder="your@email.com or @username" required autofocus value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" autocomplete="username" />
      </div>
      <div class="form-group">
        <label class="form-label" style="display:flex;justify-content:space-between">
          Password <a href="forgot-password.php" style="font-weight:400;color:var(--pistachio-dark);font-size:0.82rem">Forgot password?</a>
        </label>
        <div class="password-toggle">
          <input type="password" name="password" class="form-input" placeholder="Your password" required />
          <button type="button" class="password-toggle-btn" aria-label="Toggle password visibility"><i class="fa-regular fa-eye"></i></button>
        </div>
      </div>
      <div class="form-check form-group">
        <input type="checkbox" id="remember" name="remember" />
        <label for="remember" style="font-size:0.9rem;cursor:pointer">Remember me for 30 days</label>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%">
        <i class="fa-solid fa-sign-in-alt"></i> Sign In
      </button>
    </form>

    <div class="auth-switch">
      Don't have an account? <a href="login.php?mode=register<?= $redirect_to ? '&redirect='.urlencode($redirect_to) : '' ?>">Create one free →</a>
    </div>

    <?php else: // REGISTER ?>
    <h1 class="auth-title">Create Account</h1>
    <p class="auth-subtitle">Join our community of writers and readers</p>

    <?php if($error): ?><div class="flash flash-error"><?= $error ?></div><?php endif; ?>

    <form method="POST" id="registerForm" novalidate>
      <input type="hidden" name="action" value="register">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect_to) ?>">

      <!-- Full Name -->
      <div class="form-group">
        <label class="form-label">Full Name <span style="color:#e53e3e">*</span></label>
        <input type="text" name="name" id="reg_name" class="form-input"
               placeholder="John Smith" required autofocus maxlength="50"
               value="<?= htmlspecialchars($_POST['name'] ?? '') ?>" />
        <div class="field-hint" id="hint_name" style="font-size:0.78rem;margin-top:5px;min-height:18px"></div>
      </div>

      <!-- Username (required) -->
      <div class="form-group">
        <label class="form-label">Username <span style="color:#e53e3e">*</span></label>
        <div style="position:relative">
          <span style="position:absolute;left:13px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.9rem;pointer-events:none">@</span>
          <input type="text" name="username" id="reg_username" class="form-input"
                 placeholder="johnsmith" maxlength="30" required
                 style="padding-left:30px"
                 value="<?= htmlspecialchars(strtolower($_POST['username'] ?? '')) ?>" />
        </div>
        <div class="field-hint" id="hint_username" style="font-size:0.78rem;margin-top:5px;min-height:18px"></div>
      </div>

      <!-- Email -->
      <div class="form-group">
        <label class="form-label">Email Address <span style="color:#e53e3e">*</span></label>
        <input type="text" name="email" id="reg_email" class="form-input"
               placeholder="john@example.com" required maxlength="150"
               value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" />
        <div class="field-hint" id="hint_email" style="font-size:0.78rem;margin-top:5px;min-height:18px"></div>
      </div>

      <!-- Password -->
      <div class="form-group">
        <label class="form-label">Password <span style="color:#e53e3e">*</span></label>
        <div class="password-toggle">
          <input type="password" name="password" id="reg_pass" class="form-input"
                 placeholder="e.g. John@123" required />
          <button type="button" class="password-toggle-btn" aria-label="Toggle password visibility">
            <i class="fa-regular fa-eye"></i>
          </button>
        </div>
        <div class="field-hint" id="hint_pass" style="font-size:0.78rem;margin-top:5px;min-height:18px"></div>
      </div>

      <!-- Confirm Password -->
      <div class="form-group">
        <label class="form-label">Confirm Password <span style="color:#e53e3e">*</span></label>
        <div class="password-toggle">
          <input type="password" name="confirm_password" id="reg_confirm" class="form-input"
                 placeholder="Repeat password" required />
          <button type="button" class="password-toggle-btn" aria-label="Toggle password visibility">
            <i class="fa-regular fa-eye"></i>
          </button>
        </div>
        <div class="field-hint" id="hint_confirm" style="font-size:0.78rem;margin-top:5px;min-height:18px"></div>
      </div>

      <div class="form-check form-group">
        <input type="checkbox" id="terms" name="terms" required />
        <label for="terms" style="font-size:0.88rem;cursor:pointer">
          I agree to the
          <a href="<?= SITE_URL ?>/terms-of-use.php" target="_blank" style="color:var(--pistachio-dark)">Terms of Service</a>
          and
          <a href="<?= SITE_URL ?>/privacy-policy.php" target="_blank" style="color:var(--pistachio-dark)">Privacy Policy</a>
        </label>
      </div>

      <button type="submit" class="btn btn-primary" style="width:100%">
        <i class="fa-solid fa-user-plus"></i> Create Account
      </button>
    </form>

    <script>
    (function() {
      var nameInput     = document.getElementById('reg_name');
      var usernameInput = document.getElementById('reg_username');
      var emailInput    = document.getElementById('reg_email');
      var passInput     = document.getElementById('reg_pass');
      var confirmInput  = document.getElementById('reg_confirm');
      var form          = document.getElementById('registerForm');

      // ── Helpers ───────────────────────────────────────────────────
      function showHint(id, msg, isError) {
        var el = document.getElementById(id);
        if (!el) return;
        el.textContent = msg;
        el.style.color = isError ? '#e53e3e' : '#16a34a';
      }
      function clearHint(id) {
        var el = document.getElementById(id);
        if (el) el.textContent = '';
      }
      function setState(input, isError) {
        if (isError === null) {
          input.style.borderColor = '';
          input.style.boxShadow   = '';
        } else if (isError) {
          input.style.borderColor = '#e53e3e';
          input.style.boxShadow   = '0 0 0 3px rgba(229,62,62,0.12)';
        } else {
          input.style.borderColor = '#16a34a';
          input.style.boxShadow   = '0 0 0 3px rgba(22,163,74,0.12)';
        }
      }

      // ── Full Name ─────────────────────────────────────────────────
      function validateName() {
        var v = nameInput.value.trim();
        if (!v) { clearHint('hint_name'); setState(nameInput, null); return false; }
        if (v.length < 2) {
          showHint('hint_name', 'Name must be at least 2 characters.', true);
          return setState(nameInput, true), false;
        }
        if (v.length > 50) {
          showHint('hint_name', 'Name must not exceed 50 characters.', true);
          return setState(nameInput, true), false;
        }
        if (!/^[A-Z][a-z]+( [A-Z][a-z]*)*$/.test(v)) {
          showHint('hint_name', 'Start with a capital letter, use letters only. E.g. "John" or "John Smith".', true);
          return setState(nameInput, true), false;
        }
        showHint('hint_name', '✓ Name looks good', false);
        setState(nameInput, false);
        return true;
      }

      nameInput.addEventListener('input', function() {
        var raw   = nameInput.value;
        var clean = raw.replace(/[^a-zA-Z ]/g, '').replace(/  +/g, ' ');
        clean = clean.replace(/(^| )([a-zA-Z])/g, function(m, sp, ch) {
          return sp + ch.toUpperCase();
        });
        clean = clean.replace(/([A-Z][A-Z]+)/g, function(m) {
          return m.charAt(0) + m.slice(1).toLowerCase();
        });
        if (clean !== raw) nameInput.value = clean;
        validateName();
      });
      nameInput.addEventListener('blur', validateName);

      // ── Username ──────────────────────────────────────────────────
      function validateUsername() {
        var v = usernameInput.value.trim().toLowerCase();
        usernameInput.value = v;
        if (!v) {
          showHint('hint_username', 'Username is required.', true);
          setState(usernameInput, true); return false;
        }
        if (v.length < 3) {
          showHint('hint_username', 'Username must be at least 3 characters.', true);
          return setState(usernameInput, true), false;
        }
        if (v.length > 30) {
          showHint('hint_username', 'Username must not exceed 30 characters.', true);
          return setState(usernameInput, true), false;
        }
        if (!/^[a-z][a-z]*[0-9!@#$%^&*_\.\-]*$/.test(v)) {
          if (/[A-Z]/.test(v)) {
            showHint('hint_username', 'Username must be all lowercase.', true);
          } else if (!/^[a-z]/.test(v)) {
            showHint('hint_username', 'Username must start with a lowercase letter (a–z).', true);
          } else {
            showHint('hint_username', 'After letters, only numbers or special characters allowed.', true);
          }
          return setState(usernameInput, true), false;
        }
        showHint('hint_username', '✓ Username format is valid', false);
        setState(usernameInput, false);
        return true;
      }

      usernameInput.addEventListener('input', function() {
        usernameInput.value = usernameInput.value.toLowerCase();
        validateUsername();
      });
      usernameInput.addEventListener('blur', validateUsername);

      // ── Email validation ──────────────────────────────────────────
var EMAIL_RE = /^[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,15}$/;

// ── Strict whitelist: ONLY these domains are accepted ────────
var TRUSTED_DOMAINS = [
  // Google
  'gmail.com','googlemail.com',
  // Microsoft
  'outlook.com','hotmail.com','hotmail.in','hotmail.co.uk',
  'live.com','live.in','live.co.uk','msn.com','windowslive.com',
  // Yahoo
  'yahoo.com','yahoo.in','yahoo.co.in','yahoo.co.uk','yahoo.com.au',
  'yahoo.ca','yahoo.fr','yahoo.de','yahoo.es','yahoo.it',
  'ymail.com','rocketmail.com',
  // Apple
  'icloud.com','me.com','mac.com',
  // Privacy / Secure
  'protonmail.com','proton.me','tutanota.com','tutanota.de',
  'protonmail.ch','pm.me',
  // Business / Other trusted
  'zoho.com','fastmail.com','fastmail.fm','fastmail.net',
  'mail.com','gmx.com','gmx.net','gmx.de','gmx.at','gmx.ch',
  'aol.com','aol.in','aim.com',
  'inbox.com','yandex.com','yandex.ru','yandex.ua',
  // Indian providers
  'rediffmail.com','indiatimes.com','sify.com',
  // Regional / Carrier
  'comcast.net','verizon.net','att.net','sbcglobal.net',
  'bellsouth.net','cox.net','charter.net','earthlink.net',
  'btinternet.com','virginmedia.com','sky.com',
  'orange.fr','sfr.fr','free.fr','laposte.net',
  't-online.de','web.de','freenet.de',
  // Education (.edu handled separately)
  // Tech companies
  'amazon.com','apple.com','facebook.com','twitter.com',
  'linkedin.com','salesforce.com','ibm.com','intel.com',
  'cisco.com','oracle.com','sap.com','adobe.com','paypal.com',
];

// ── Disposable / fake domain patterns ───────────────────────
var FAKE_PATTERNS = [
  /mailinator/i, /guerrillamail/i, /sharklasers/i, /grr\.la/i,
  /yopmail/i, /10minutemail/i, /tempmail/i, /throwam/i,
  /trashmail/i, /dispostable/i, /maildrop/i, /spamgourmet/i,
  /fakeinbox/i, /mailnesia/i, /mailnull/i, /spamcorner/i,
  /getairmail/i, /filzmail/i, /throwam/i, /discard\.email/i,
  /mintemail/i, /discardmail/i, /mailscrap/i, /tempr\.email/i,
  /spamfree/i, /nospamfor/i, /trashmail/i, /spaml\.com/i,
];

// ── Gibberish domain detector ────────────────────────────────
function isGibberishDomain(domain) {
  var sld = domain.split('.').slice(0, -1).join('.');  // everything before last dot
  if (sld.length < 2) return true;

  var lower = sld.toLowerCase();

  // 1. Check vowel ratio — real domains have vowels
  var vowels = (lower.match(/[aeiou]/g) || []).length;
  var vowelRatio = vowels / lower.length;
  if (lower.length >= 6 && vowelRatio < 0.15) return true;  // < 15% vowels = gibberish

  // 2. Check max consecutive consonants
  var maxConsecutiveConsonants = 0;
  var currentRun = 0;
  for (var i = 0; i < lower.length; i++) {
    var ch = lower[i];
    if (/[bcdfghjklmnpqrstvwxyz]/.test(ch)) {
      currentRun++;
      if (currentRun > maxConsecutiveConsonants) maxConsecutiveConsonants = currentRun;
    } else {
      currentRun = 0;
    }
  }
  if (maxConsecutiveConsonants >= 5) return true;  // 5+ consonants in a row = gibberish

  // 3. Check for repeating character patterns (e.g. "aaaaa", "abababab")
  if (/(.)\1{3,}/.test(lower)) return true;  // same char 4+ times in a row
  if (/^([a-z]{1,3})\1{2,}$/.test(lower)) return true;  // repeating pattern

  // 4. Check entropy — too many unique characters in a short string
  var unique = new Set(lower.split('')).size;
  if (lower.length <= 8 && unique >= lower.length - 1 && vowelRatio < 0.2) return true;

  return false;
}

// ── Check if domain is a real edu/org/gov ───────────────────
function isInstitutionalDomain(domain) {
  var tld = domain.split('.').pop().toLowerCase();
  // For educational, government, and org domains, do a lighter check
  if (['edu','gov','mil','ac'].indexOf(tld) >= 0) return !isGibberishDomain(domain);
  // For country-code .ac domains (e.g. ac.in, ac.uk)
  if (domain.match(/\.ac\.(in|uk|jp|nz|za|id|th|ke|tz|ug|zw)$/)) return !isGibberishDomain(domain);
  return false;
}

// ── Check if it's a believable company/business domain ──────
function isCredibleBusinessDomain(domain) {
  var parts  = domain.split('.');
  var tld    = parts[parts.length - 1].toLowerCase();
  var sld    = parts[parts.length - 2] ? parts[parts.length - 2].toLowerCase() : '';

  // Must be a business TLD
  var bizTlds = ['com','net','org','io','co','in','uk','us','ca','au','de',
                 'fr','jp','nl','se','no','dk','fi','be','ch','at','pl',
                 'info','biz','app','dev','ai','tech','online','digital',
                 'cloud','email','media','agency','studio','company'];
  if (bizTlds.indexOf(tld) < 0) return false;

  // Domain name must be readable (not gibberish)
  if (isGibberishDomain(domain)) return false;

  // Must be at least 3 chars for the SLD
  if (sld.length < 3) return false;

  return true;
}

var _emailCheckTimer = null;

function validateEmail() {
  var v = emailInput.value.trim();
  if (!v) { clearHint('hint_email'); setState(emailInput, null); return false; }

  // ── Length ──
  if (v.length > 150) {
    showHint('hint_email', 'Email address is too long.', true);
    return setState(emailInput, true), false;
  }

  // ── Format ──
  if (!EMAIL_RE.test(v)) {
    showHint('hint_email', 'Enter a valid email address (e.g. john@gmail.com).', true);
    return setState(emailInput, true), false;
  }

  var atParts = v.split('@');
  var local   = atParts[0];
  var domain  = atParts[1].toLowerCase();

  // ── Local part ──
  if (/\.\./.test(local) || local.startsWith('.') || local.endsWith('.')) {
    showHint('hint_email', 'Invalid format before @.', true);
    return setState(emailInput, true), false;
  }

  // ── Local part must start with a letter (not number/symbol) ──
  if (!/^[a-zA-Z]/.test(local)) {
    showHint('hint_email', 'Email must start with a letter before @ (e.g. john@gmail.com).', true);
    return setState(emailInput, true), false;
  }

  // ── Domain structure ──
  if (!domain.includes('.') || domain.startsWith('.') || domain.endsWith('.')) {
    showHint('hint_email', 'Invalid email domain (e.g. @gmail.com).', true);
    return setState(emailInput, true), false;
  }

  // ── Fake/disposable check ──
  for (var i = 0; i < FAKE_PATTERNS.length; i++) {
    if (FAKE_PATTERNS[i].test(domain)) {
      showHint('hint_email', '⚠️ Disposable or temporary emails are not allowed.', true);
      return setState(emailInput, true), false;
    }
  }

  // ── Check trusted domain first (fastest path) ──
  var domainLower = domain.toLowerCase();
  if (TRUSTED_DOMAINS.indexOf(domainLower) >= 0) {
    showHint('hint_email', '✓ Valid email address', false);
    setState(emailInput, false);
    return true;
  }

  // ── Check institutional (edu/gov) ──
  if (isInstitutionalDomain(domainLower)) {
    showHint('hint_email', '✓ Valid institutional email', false);
    setState(emailInput, false);
    return true;
  }

  // ── Check credible business domain ──
  if (isCredibleBusinessDomain(domainLower)) {
    showHint('hint_email', '✓ Valid email address', false);
    setState(emailInput, false);
    return true;
  }

  // ── Gibberish / unknown domain ──
  showHint('hint_email',
    '⚠️ This email domain doesn\'t look real. Use a trusted provider like Gmail, Outlook, Yahoo, or your company email.',
    true
  );
  return setState(emailInput, true), false;
}

emailInput.addEventListener('input', function() {
  clearTimeout(_emailCheckTimer);
  _emailCheckTimer = setTimeout(validateEmail, 350);
});
emailInput.addEventListener('blur', validateEmail);

      // ── Password ──────────────────────────────────────────────────
      function validatePass() {
        var v = passInput.value;
        if (!v) { clearHint('hint_pass'); setState(passInput, null); return false; }
        if (v.length < 6) {
          showHint('hint_pass', 'Password must be at least 6 characters.', true);
          return setState(passInput, true), false;
        }
        if (!/^[A-Z]/.test(v)) {
          showHint('hint_pass', 'Password must start with a capital letter (A–Z).', true);
          return setState(passInput, true), false;
        }
        if (!/^[A-Z][a-z]+[^a-zA-Z]+$/.test(v)) {
          if (/^[A-Z][^a-z]/.test(v)) {
            showHint('hint_pass', 'After the capital letter, use lowercase letters next.', true);
          } else if (/^[A-Z][a-z]+$/.test(v)) {
            showHint('hint_pass', 'Add at least one number or special character at the end.', true);
          } else if (/[A-Z]/.test(v.slice(1))) {
            showHint('hint_pass', 'Only the 1st character should be uppercase.', true);
          } else {
            showHint('hint_pass', 'Format: Capital letter + lowercase letters + numbers/symbols. E.g. John@123', true);
          }
          return setState(passInput, true), false;
        }
        showHint('hint_pass', '✓ Password format is valid', false);
        setState(passInput, false);
        validateConfirm();
        return true;
      }

      // ── Confirm Password ──────────────────────────────────────────
      function validateConfirm() {
        var p = passInput.value, c = confirmInput.value;
        if (!c) { clearHint('hint_confirm'); setState(confirmInput, null); return false; }
        if (c !== p) {
          showHint('hint_confirm', 'Passwords do not match.', true);
          return setState(confirmInput, true), false;
        }
        showHint('hint_confirm', '✓ Passwords match', false);
        setState(confirmInput, false);
        return true;
      }

      passInput.addEventListener('input', function() { validatePass(); });
      confirmInput.addEventListener('input', validateConfirm);
      confirmInput.addEventListener('blur',  validateConfirm);

      // ── Submit guard ──────────────────────────────────────────────
      form.addEventListener('submit', function(e) {
        var nameOk     = validateName();
        var usernameOk = validateUsername();
        var emailOk    = validateEmail();
        var passOk     = validatePass();
        var confirmOk  = validateConfirm();
        var termsOk    = document.getElementById('terms').checked;

        if (!nameOk || !usernameOk || !emailOk || !passOk || !confirmOk || !termsOk) {
          e.preventDefault();
          if (!nameOk)          nameInput.focus();
          else if (!usernameOk) usernameInput.focus();
          else if (!emailOk)    emailInput.focus();
          else if (!passOk)     passInput.focus();
          else if (!confirmOk)  confirmInput.focus();
          else if (!termsOk)    showHint('hint_confirm', 'Please agree to the Terms of Service.', true);
        }
      });
    })();
    </script>

    <div class="auth-switch">
      Already have an account? <a href="login.php<?= $redirect_to ? '?redirect='.urlencode($redirect_to) : '' ?>">Sign in →</a>
    </div>
    <?php endif; ?>

  </div>
</div>
<script>
document.querySelectorAll('.password-toggle-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    const input = btn.previousElementSibling;
    input.type = input.type === 'password' ? 'text' : 'password';
    btn.innerHTML = input.type === 'text' ? '<i class="fa-regular fa-eye-slash"></i>' : '<i class="fa-regular fa-eye"></i>';
  });
});
// Only auto-dismiss the generic error flash — not blocked/deleted alerts (those are important)
setTimeout(() => {
  document.querySelectorAll('.flash.flash-error, .flash.flash-success').forEach(a => {
    a.style.transition = 'all .5s';
    a.style.opacity = '0';
    setTimeout(() => a.remove(), 500);
  });
}, 4000);
</script>
</body>
</html>