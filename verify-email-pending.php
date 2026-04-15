<?php
require_once 'config/database.php';

// ── Handle email CHANGE first (before reading session email) ──────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_email'])) {
    $current_email = $_SESSION['pending_verify_email'] ?? '';
    $new_email     = trim($_POST['new_email'] ?? '');

    $change_error = '';

    if (!$current_email) {
        // Session expired — send back to login
        redirect(SITE_URL . '/login.php');
    }

    // ── Validation ─────────────────────────────────────────────────────────────
    if ($new_email === '') {
        $change_error = 'Please enter your new email address.';

    } elseif (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        $change_error = 'Please enter a valid email address (e.g. john@gmail.com).';

    } elseif (strtolower($new_email) === strtolower($current_email)) {
        $change_error = 'This is the same email you registered with. Please enter a different one.';

    } elseif (
        !checkdnsrr(substr($new_email, strpos($new_email, '@') + 1), 'MX') &&
        !checkdnsrr(substr($new_email, strpos($new_email, '@') + 1), 'A')
    ) {
        $change_error = 'This email domain does not exist. Please use a real email address (e.g. gmail.com, yahoo.com).';

    } elseif ($conn->query(
        "SELECT id FROM users WHERE email='" . $conn->real_escape_string($new_email) . "' AND is_verified=1"
    )->num_rows > 0) {
        $change_error = 'This email address is already registered and verified. Please sign in instead.';

    } elseif ($conn->query(
        "SELECT id FROM users
         WHERE email='" . $conn->real_escape_string($new_email) . "'
           AND is_verified=0
           AND email != '" . $conn->real_escape_string($current_email) . "'"
    )->num_rows > 0) {
        $change_error = 'This email is already awaiting verification by another account. Please use a different email.';
    }

    if ($change_error) {
        // Store error in session and redirect back with flag
        $_SESSION['change_email_error'] = $change_error;
        $_SESSION['change_email_open']  = true;
        redirect(SITE_URL . '/verify-email-pending.php?change=1');
    }

    // ── Find the unverified user ────────────────────────────────────────────────
    $current_esc = $conn->real_escape_string($current_email);
    $user = $conn->query(
        "SELECT * FROM users WHERE email='$current_esc' AND is_verified=0 LIMIT 1"
    )->fetch_assoc();

    if (!$user) {
        $_SESSION['change_email_error'] = 'Could not find your pending registration. Please register again.';
        $_SESSION['change_email_open']  = true;
        redirect(SITE_URL . '/verify-email-pending.php?change=1');
    }

    // ── Update email + generate new token ──────────────────────────────────────
    $new_email_esc = $conn->real_escape_string($new_email);
    $new_token     = bin2hex(random_bytes(32));
    $new_token_esc = $conn->real_escape_string($new_token);
    $token_expires = date('Y-m-d H:i:s', strtotime('+24 hours'));

    $conn->query("UPDATE users
        SET email              = '$new_email_esc',
            verify_token       = '$new_token_esc',
            verify_token_expires = '$token_expires'
        WHERE id = {$user['id']}");

    // ── Send verification email to the NEW address ─────────────────────────────
    $verify_link   = SITE_URL . '/verify-email.php?token=' . $new_token;
    $site_name     = siteName();
    $email_subject = "✅ Verify your new email — {$site_name}";
    $email_body    = "
    <div style='font-family:Arial,sans-serif;max-width:560px;margin:0 auto;background:#f9f9f9;padding:32px;border-radius:12px'>
      <div style='text-align:center;margin-bottom:24px'>
        <h2 style='color:#1a3a1a;margin:0'>✉️ Verify Your New Email</h2>
      </div>
      <div style='background:#fff;border-radius:10px;padding:28px;border:1px solid #e0e0e0'>
        <p style='color:#333;font-size:1rem;margin-top:0'>Hi <strong>" . htmlspecialchars($user['name']) . "</strong>,</p>
        <p style='color:#555;line-height:1.6'>
          Your email address has been updated on <strong>{$site_name}</strong>.<br>
          Please verify your new email by clicking the button below.
        </p>
        <div style='text-align:center;margin:32px 0'>
          <a href='{$verify_link}'
             style='background:#4a7a4a;color:#fff;padding:14px 36px;border-radius:100px;
                    text-decoration:none;font-weight:700;font-size:1rem;display:inline-block;
                    box-shadow:0 4px 14px rgba(74,122,74,0.35)'>
            ✅ Verify My Email Address
          </a>
        </div>
        <p style='color:#888;font-size:0.82rem;margin-bottom:0'>This link expires in <strong>24 hours</strong>.</p>
      </div>
    </div>";

    try {
        require_once __DIR__ . '/includes/mailer.php';
        sendMail($new_email, $email_subject, $email_body);
    } catch (Exception $e) {}

    // ── Update session to new email and redirect ───────────────────────────────
    $_SESSION['pending_verify_email'] = $new_email;
    $_SESSION['change_email_success'] = 'Email updated successfully! A verification link has been sent to ' . $new_email . '.';
    redirect(SITE_URL . '/verify-email-pending.php?changed=1');
}

// ── Handle RESEND request ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['change_email'])) {
    $email = $_SESSION['pending_verify_email'] ?? '';
    if (!empty($email)) {
        $email_esc = $conn->real_escape_string($email);
        $user = $conn->query(
            "SELECT * FROM users WHERE email='$email_esc' AND is_verified=0 LIMIT 1"
        )->fetch_assoc();

        if ($user) {
            $token         = bin2hex(random_bytes(32));
            $token_esc     = $conn->real_escape_string($token);
            $token_expires = date('Y-m-d H:i:s', strtotime('+24 hours'));
            $conn->query("UPDATE users SET verify_token='$token_esc', verify_token_expires='$token_expires' WHERE id={$user['id']}");

            $verify_link   = SITE_URL . '/verify-email.php?token=' . $token;
            $site_name     = siteName();
            $email_subject = "✅ Verify your email — {$site_name}";
            $email_body    = "
            <div style='font-family:Arial,sans-serif;max-width:560px;margin:0 auto;background:#f9f9f9;padding:32px;border-radius:12px'>
              <div style='text-align:center;margin-bottom:24px'>
                <h2 style='color:#1a3a1a;margin:0'>✉️ Verify Your Email</h2>
              </div>
              <div style='background:#fff;border-radius:10px;padding:28px;border:1px solid #e0e0e0'>
                <p style='color:#333;font-size:1rem;margin-top:0'>Hi <strong>" . htmlspecialchars($user['name']) . "</strong>,</p>
                <p style='color:#555;line-height:1.6'>Here is your new verification link for <strong>{$site_name}</strong>.</p>
                <div style='text-align:center;margin:32px 0'>
                  <a href='{$verify_link}'
                     style='background:#4a7a4a;color:#fff;padding:14px 36px;border-radius:100px;
                            text-decoration:none;font-weight:700;font-size:1rem;display:inline-block'>
                    ✅ Verify My Email Address
                  </a>
                </div>
                <p style='color:#888;font-size:0.82rem;margin-bottom:0'>This link expires in <strong>24 hours</strong>.</p>
              </div>
            </div>";

            try {
                require_once __DIR__ . '/includes/mailer.php';
                sendMail($email, $email_subject, $email_body);
            } catch (Exception $e) {}
        }
    }
    redirect(SITE_URL . '/verify-email-pending.php?resent=1');
}

// ── Read session AFTER all POST handlers (so it's always fresh) ───────────────
$email  = $_SESSION['pending_verify_email'] ?? '';
$name   = $_SESSION['pending_verify_name']  ?? 'there';
$resent = $_GET['resent'] ?? '';

if (!$email) redirect(SITE_URL . '/login.php');

// ── Pull session messages set by redirect ──────────────────────────────────────
$change_success = $_SESSION['change_email_success'] ?? '';
$change_error   = $_SESSION['change_email_error']   ?? '';
$change_open    = !empty($_SESSION['change_email_open']) || isset($_GET['change']) || isset($_GET['changed']);

// Clear one-time session messages
unset($_SESSION['change_email_success'], $_SESSION['change_email_error'], $_SESSION['change_email_open']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Verify Your Email | <?= siteName() ?></title>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" />
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css" />
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/dark-mode.css" />
</head>
<body>
<div class="auth-page">
  <a href="<?= SITE_URL ?>" class="auth-back-link">
    <i class="fa-solid fa-arrow-left"></i> Back to <?= siteName() ?>
  </a>

  <div class="auth-card" style="text-align:center;max-width:520px">

    <!-- Envelope icon -->
    <div style="width:80px;height:80px;background:linear-gradient(135deg,#e8f5e9,#c8e6c9);
                border-radius:50%;display:flex;align-items:center;justify-content:center;
                margin:0 auto 24px;font-size:2.5rem;
                box-shadow:0 8px 32px rgba(74,122,74,0.2)">
      ✉️
    </div>

    <h1 class="auth-title" style="margin-bottom:8px">Check Your Email</h1>
    <p style="color:var(--ink-muted);font-size:0.95rem;line-height:1.6;margin-bottom:8px">
      Hi <strong><?= htmlspecialchars($name) ?></strong>! We've sent a verification link to:
    </p>

    <!-- ── Current email display (always shows fresh value from session) ── -->
    <div id="currentEmailDisplay"
         style="background:var(--pistachio-pale);border:1.5px solid var(--pistachio-light);
                border-radius:10px;padding:12px 20px;margin:16px 0 24px;
                font-weight:700;color:var(--pistachio-dark);font-size:1rem;
                word-break:break-all">
      <?= htmlspecialchars($email) ?>
    </div>

    <!-- Success: email changed -->
    <?php if ($change_success): ?>
    <div style="background:#e8f5e9;border:1px solid #c8e6c9;border-radius:10px;
                padding:14px 18px;margin-bottom:20px;color:#2e7d32;font-size:0.9rem;
                display:flex;align-items:center;gap:10px;text-align:left">
      <i class="fa-solid fa-circle-check" style="font-size:1.1rem;flex-shrink:0"></i>
      <div>
        <strong style="display:block;margin-bottom:2px">Email Updated!</strong>
        <?= htmlspecialchars($change_success) ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- Success: resent -->
    <?php if ($resent === '1'): ?>
    <div style="background:#e8f5e9;border:1px solid #c8e6c9;border-radius:10px;
                padding:12px 16px;margin-bottom:20px;color:#2e7d32;font-size:0.9rem;
                display:flex;align-items:center;gap:10px">
      <i class="fa-solid fa-circle-check"></i>
      A new verification email has been sent!
    </div>
    <?php endif; ?>

    <!-- Steps -->
    <div style="background:var(--cream);border-radius:12px;padding:20px 24px;
                margin-bottom:24px;text-align:left">
      <div style="font-size:0.88rem;color:var(--ink-muted);line-height:1.9">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:6px">
          <span style="color:var(--pistachio-dark);font-weight:700">1.</span>
          Open your email inbox (check spam/junk too)
        </div>
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:6px">
          <span style="color:var(--pistachio-dark);font-weight:700">2.</span>
          Find the email from <strong><?= siteName() ?></strong>
        </div>
        <div style="display:flex;align-items:center;gap:10px">
          <span style="color:var(--pistachio-dark);font-weight:700">3.</span>
          Click <strong>"Verify My Email Address"</strong>
        </div>
      </div>
    </div>

    <p style="color:var(--ink-muted);font-size:0.85rem;margin-bottom:16px">
      Didn't receive the email? Check your spam folder, or:
    </p>

    <!-- Resend button -->
    <form method="POST">
      <button type="submit" class="btn btn-outline" style="width:100%;margin-bottom:16px">
        <i class="fa-solid fa-rotate-right"></i> Resend Verification Email
      </button>
    </form>

    <a href="<?= SITE_URL ?>/login.php" style="font-size:0.85rem;color:var(--ink-muted)">
      ← Back to Sign In
    </a>

    <p style="margin-top:20px;font-size:0.78rem;color:var(--ink-faint)">
      The link expires in 24 hours.
    </p>

    <!-- ── Change Email Section ───────────────────────────────────────────── -->
    <div style="margin-top:28px;border-top:1px solid var(--border);padding-top:24px">

      <button type="button" id="changeEmailToggle"
        style="background:none;border:none;cursor:pointer;color:var(--ink-muted);font-size:0.85rem;
               font-family:inherit;display:flex;align-items:center;gap:6px;margin:0 auto;
               padding:6px 12px;border-radius:8px;transition:color .15s,background .15s"
        onmouseover="this.style.color='var(--pistachio-dark)';this.style.background='var(--pistachio-pale)'"
        onmouseout="this.style.color='var(--ink-muted)';this.style.background='none'">
        <i class="fa-solid fa-pen-to-square" style="font-size:0.8rem"></i>
        Entered wrong email? Change it here
      </button>

      <div id="changeEmailPanel" style="display:<?= $change_open ? 'block' : 'none' ?>;margin-top:18px">

        <!-- Error message -->
        <?php if ($change_error): ?>
        <div style="background:#ffebee;border:1px solid #ffcdd2;border-radius:10px;
                    padding:12px 16px;margin-bottom:16px;color:#c62828;font-size:0.88rem;
                    display:flex;align-items:flex-start;gap:10px;text-align:left">
          <i class="fa-solid fa-circle-xmark" style="flex-shrink:0;margin-top:2px"></i>
          <span><?= htmlspecialchars($change_error) ?></span>
        </div>
        <?php endif; ?>

        <div style="background:var(--cream);border:1.5px solid var(--border);
                    border-radius:12px;padding:20px">

          <p style="font-size:0.85rem;color:var(--ink-muted);margin-bottom:6px;
                    text-align:left;line-height:1.5">
            <strong style="color:var(--ink)">Current email:</strong>
            <span style="color:var(--pistachio-dark);font-weight:600">
              <?= htmlspecialchars($email) ?>
            </span>
          </p>
          <p style="font-size:0.82rem;color:var(--ink-muted);margin-bottom:14px;text-align:left">
            Enter your correct email below. We'll update your account and send a new verification link.
          </p>

          <form method="POST" id="changeEmailForm" novalidate>
            <input type="hidden" name="change_email" value="1">

            <div style="margin-bottom:10px">
              <input type="email" name="new_email" id="newEmailInput" required
                autocomplete="email"
                placeholder="your.correct@email.com"
                value="<?= $change_error ? htmlspecialchars($_POST['new_email'] ?? '') : '' ?>"
                style="width:100%;padding:11px 14px;border:1.5px solid var(--border-dark);
                       border-radius:var(--radius-sm);font-size:0.92rem;font-family:inherit;
                       background:var(--white);color:var(--ink);outline:none;
                       transition:border-color .15s,box-shadow .15s;box-sizing:border-box"
                onfocus="this.style.borderColor='var(--pistachio-dark)';this.style.boxShadow='0 0 0 3px rgba(74,145,88,0.12)'"
                onblur="this.style.borderColor='var(--border-dark)';this.style.boxShadow='none'" />
              <div id="emailHint" style="font-size:0.78rem;margin-top:5px;min-height:16px;text-align:left"></div>
            </div>

            <button type="submit"
              style="width:100%;padding:11px 18px;background:var(--pistachio-dark);color:#fff;
                     border:none;border-radius:var(--radius-sm);font-size:0.92rem;
                     font-weight:600;font-family:inherit;cursor:pointer;
                     display:flex;align-items:center;justify-content:center;gap:8px;
                     transition:background .15s"
              onmouseover="this.style.background='var(--pistachio)'"
              onmouseout="this.style.background='var(--pistachio-dark)'">
              <i class="fa-solid fa-paper-plane"></i> Update Email & Resend Verification
            </button>
          </form>
        </div>
      </div>
    </div>
    <!-- ── End Change Email Section ──────────────────────────────────────── -->

  </div>
</div>

<script>
(function() {
  // ── Toggle open/close ─────────────────────────────────────────────────────
  var toggle = document.getElementById('changeEmailToggle');
  var panel  = document.getElementById('changeEmailPanel');

  <?php if ($change_open): ?>
  // Auto-open: there was an error or success on previous submit
  toggle.style.display = 'none';
  <?php endif; ?>

  toggle.addEventListener('click', function() {
    var isOpen = panel.style.display !== 'none';
    panel.style.display = isOpen ? 'none' : 'block';
    toggle.innerHTML = isOpen
      ? '<i class="fa-solid fa-pen-to-square" style="font-size:0.8rem"></i> Entered wrong email? Change it here'
      : '<i class="fa-solid fa-chevron-up" style="font-size:0.8rem"></i> Hide';
    if (!isOpen) document.getElementById('newEmailInput').focus();
  });

  // ── Client-side validation ────────────────────────────────────────────────
  var input  = document.getElementById('newEmailInput');
  var hint   = document.getElementById('emailHint');
  var form   = document.getElementById('changeEmailForm');
  var EMAIL_RE = /^[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,15}$/;

  function validateNewEmail() {
    var v = input.value.trim();
    if (!v) {
      hint.textContent = '';
      input.style.borderColor = 'var(--border-dark)';
      return false;
    }
    if (!EMAIL_RE.test(v)) {
      hint.textContent = '⚠️ Enter a valid email (e.g. john@gmail.com)';
      hint.style.color = '#e53e3e';
      input.style.borderColor = '#e53e3e';
      return false;
    }
    hint.textContent = '✓ Email format looks good';
    hint.style.color = '#16a34a';
    input.style.borderColor = '#16a34a';
    return true;
  }

  input.addEventListener('input', validateNewEmail);
  input.addEventListener('blur',  validateNewEmail);

  form.addEventListener('submit', function(e) {
    if (!validateNewEmail()) {
      e.preventDefault();
      input.focus();
    }
  });
})();
</script>
</body>
</html>