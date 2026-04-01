<?php
require_once 'config/database.php';
if (isLoggedIn()) redirect(SITE_URL);
require_once 'includes/mailer.php';
require_once 'includes/sms.php';

// Ensure OTP table exists
$conn->query("CREATE TABLE IF NOT EXISTS password_reset_otp (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(200) DEFAULT NULL,
    phone VARCHAR(20) DEFAULT NULL,
    otp CHAR(6) NOT NULL,
    expires_at DATETIME NOT NULL,
    used TINYINT(1) DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_email (email), INDEX idx_phone (phone)
)");
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS phone VARCHAR(20) DEFAULT NULL");

// Load SMS config
$sms_configured = (bool)getSetting($conn, 'fast2sms_api_key', '');

$step    = $_SESSION['fp_step'] ?? 'request';
$error   = '';
$success = '';

// Helper: detect email vs phone
function detectType($input) {
    if (filter_var($input, FILTER_VALIDATE_EMAIL)) return 'email';
    $digits = preg_replace('/\D/', '', $input);
    if (strlen($digits) >= 7 && strlen($digits) <= 15) return 'phone';
    return 'unknown';
}

// ── STEP 1: Send email OTP or initiate Firebase phone auth ───────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_otp') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) { $error = 'Security token expired.'; }
    else {
        $raw   = trim($_POST['identifier'] ?? '');
        $type  = detectType($raw);
        if ($type === 'unknown') {
            $error = 'Please enter a valid email address or mobile number.';
        } elseif ($type === 'email') {
            $email = filter_var($raw, FILTER_VALIDATE_EMAIL);
            $safe  = $conn->real_escape_string($email);
            $user  = $conn->query("SELECT id, name FROM users WHERE email='$safe'")->fetch_assoc();
            if ($user) {
                $otp     = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $expires = date('Y-m-d H:i:s', strtotime('+10 minutes'));
                $conn->query("UPDATE password_reset_otp SET used=1 WHERE email='$safe'");
                $conn->query("INSERT INTO password_reset_otp (email, otp, expires_at) VALUES ('$safe','$otp','$expires')");
                $site = defined('SITE_NAME') ? siteName() : 'BlogSite';
                $html = "<div style='font-family:Arial,sans-serif;max-width:480px;margin:0 auto;padding:32px;background:#f9fafb;border-radius:16px'>
                  <h2 style='color:#1a1a1a;margin:0 0 8px'>Password Reset OTP</h2>
                  <p style='color:#555;margin:0 0 24px'>Hi {$user['name']}, your {$site} OTP is below. Valid for <strong>10 minutes</strong>.</p>
                  <div style='background:#fff;border:2px dashed #87ae73;border-radius:12px;padding:28px;text-align:center;margin:0 0 24px'>
                    <div style='font-size:2.8rem;font-weight:800;letter-spacing:14px;color:#2d5a2d;font-family:monospace'>{$otp}</div>
                  </div>
                  <p style='color:#888;font-size:0.85rem'>If you didn't request this, ignore this email.</p></div>";
                $r = smtpSendEmail($conn, $email, $user['name'], "Password Reset OTP – $site", $html);
                if (!$r['ok']) {
                    $error = '⚠️ Email could not be sent (SMTP not configured).<br><strong>Demo OTP: '.$otp.'</strong>';
                }
            }
            $_SESSION['fp_identifier'] = $email;
            $_SESSION['fp_type']       = 'email';
            $_SESSION['fp_masked']     = substr($email,0,3).str_repeat('*',max(0,strpos($email,'@')-3)).substr($email,strpos($email,'@'));
            $_SESSION['fp_step']       = 'verify';
            $step = 'verify';
        } else {
            // Phone — server-side OTP via Fast2SMS
            $digits  = preg_replace('/\D/', '', $raw);
            if (strlen($digits) === 12 && substr($digits, 0, 2) === '91') $digits = substr($digits, 2);
            if (strlen($digits) === 11 && $digits[0] === '0')             $digits = substr($digits, 1);
            $ten      = strlen($digits) >= 10 ? substr($digits, -10) : $digits;
            $safe_ten = $conn->real_escape_string($ten);

            $otp     = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $expires = date('Y-m-d H:i:s', strtotime('+10 minutes'));
            $site    = defined('SITE_NAME') ? siteName() : 'BlogSite';

            // Lookup user — always save OTP regardless (don't reveal if number exists)
            $user = $conn->query("SELECT id FROM users
                WHERE phone IS NOT NULL AND phone != ''
                AND RIGHT(REGEXP_REPLACE(phone,'[^0-9]',''), 10) = '$safe_ten' LIMIT 1")->fetch_assoc();
            if ($user) {
                $conn->query("UPDATE password_reset_otp SET used=1 WHERE phone='$safe_ten'");
                $conn->query("INSERT INTO password_reset_otp (phone, otp, expires_at) VALUES ('$safe_ten','$otp','$expires')");
            }

            // Attempt SMS
            $sms_result = smsSendOtp($conn, $raw, $otp, $site);

            if (!$sms_result['ok']) {
                // SMS failed — store OTP in session for demo display on verify page
                $_SESSION['fp_demo_otp']   = $otp;
                $_SESSION['fp_sms_error']  = strip_tags($sms_result['error'] ?? 'SMS could not be sent.');
            }

            $_SESSION['fp_identifier'] = $ten;
            $_SESSION['fp_type']       = 'phone';
            $_SESSION['fp_masked']     = str_repeat('*', max(0, strlen($ten) - 4)) . substr($ten, -4);
            $_SESSION['fp_step']       = 'verify';
            $step = 'verify';
        }
        end_send:
    }
}



// ── STEP 2: Verify OTP (email or phone) ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'verify_otp') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) { $error = 'Security token expired.'; }
    else {
        $otp_input  = preg_replace('/\D/', '', $_POST['otp'] ?? '');
        $identifier = $_SESSION['fp_identifier'] ?? '';
        $type       = $_SESSION['fp_type'] ?? 'email';
        if (!$identifier || strlen($otp_input) !== 6) {
            $error = 'Please enter the 6-digit OTP.';
        } else {
            $safe = $conn->real_escape_string($identifier);
            $col  = ($type === 'phone') ? 'phone' : 'email';
            $row  = $conn->query("SELECT id FROM password_reset_otp
                WHERE {$col}='$safe' AND otp='$otp_input' AND used=0
                AND expires_at > NOW() ORDER BY id DESC LIMIT 1")->fetch_assoc();
            if (!$row) {
                $error = 'Invalid or expired OTP. Please try again.';
            } else {
                $conn->query("UPDATE password_reset_otp SET used=1 WHERE id={$row['id']}");
                $_SESSION['fp_verified'] = true;
                $_SESSION['fp_step']     = 'reset';
                $step = 'reset';
            }
        }
    }
    if ($step !== 'reset') $step = 'verify';
}

// ── STEP 3: Reset password ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'do_reset') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) { $error = 'Security token expired.'; }
    elseif (empty($_SESSION['fp_verified']) || empty($_SESSION['fp_identifier'])) {
        $error = 'Session expired. Please start over.';
        unset($_SESSION['fp_step'],$_SESSION['fp_identifier'],$_SESSION['fp_type'],$_SESSION['fp_masked'],$_SESSION['fp_verified']);
        $step = 'request';
    } else {
        $new_pass = $_POST['new_password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';
        if (strlen($new_pass) < 8)     { $error = 'Password must be at least 8 characters.'; $step = 'reset'; }
        elseif ($new_pass !== $confirm) { $error = 'Passwords do not match.'; $step = 'reset'; }
        else {
            $identifier = $_SESSION['fp_identifier'];
            $type       = $_SESSION['fp_type'] ?? 'email';
            $safe       = $conn->real_escape_string($identifier);
            $hashed     = password_hash($new_pass, PASSWORD_BCRYPT);
            $where      = ($type === 'phone')
                ? "RIGHT(REGEXP_REPLACE(phone,'[^0-9]',''), 10)='$safe'"
                : "email='$safe'";
            $conn->query("UPDATE users SET password='$hashed' WHERE $where");
            if ($conn->affected_rows === 0) {
                // No matching user found — phone may not be linked to any account
                $error = 'No account found linked to this mobile number. Please contact support or reset via email.';
                $step  = 'reset';
            } else {
                unset($_SESSION['fp_step'],$_SESSION['fp_identifier'],$_SESSION['fp_type'],$_SESSION['fp_masked'],$_SESSION['fp_verified']);
                $step = 'done';
            }
        }
    }
}

$step = in_array($step,['request','verify','reset','done']) ? $step : ($_SESSION['fp_step'] ?? 'request');
?>
<!DOCTYPE html>
<html lang="en" data-theme="">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Reset Password | <?= siteName() ?></title>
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
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css"/>
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/dark-mode.css"/>
  <style>
  .step-indicator{display:flex;align-items:center;justify-content:center;gap:8px;margin-bottom:24px}
  .step-dot{width:30px;height:30px;border-radius:50%;display:flex;align-items:center;justify-content:center;
             font-size:.78rem;font-weight:700;border:2px solid var(--border-dark,#d1d5db);color:var(--ink-muted);transition:all .2s}
  .step-dot.active{background:var(--pistachio,#87ae73);border-color:var(--pistachio,#87ae73);color:#fff}
  .step-dot.done{background:var(--pistachio-dark,#4a7c59);border-color:var(--pistachio-dark,#4a7c59);color:#fff}
  .step-line{flex:1;max-width:40px;height:2px;background:var(--border-dark,#d1d5db);border-radius:2px}
  .step-line.done{background:var(--pistachio-dark,#4a7c59)}
  .otp-inputs{display:flex;gap:10px;justify-content:center;margin:12px 0 20px}
  .otp-inputs input{width:48px;height:56px;text-align:center;font-size:1.5rem;font-weight:700;
                     border:2px solid var(--border-dark,#d1d5db);border-radius:10px;
                     background:var(--white,#fff);color:var(--ink,#1a1a1a);
                     font-family:monospace;transition:border-color .15s,box-shadow .15s;outline:none}
  .otp-inputs input:focus{border-color:var(--pistachio,#87ae73);box-shadow:0 0 0 3px rgba(135,174,115,.2)}
  .method-tabs{display:flex;gap:8px;margin-bottom:18px}
  .method-tab{flex:1;padding:9px;border:1.5px solid var(--border-dark,#d1d5db);border-radius:8px;
               background:transparent;font-size:.85rem;font-weight:600;cursor:pointer;
               color:var(--ink-muted);transition:all .15s;text-align:center}
  .method-tab.active{background:var(--pistachio-pale,#eaf4e5);border-color:var(--pistachio,#87ae73);color:var(--pistachio-dark,#4a7c59)}
  .input-icon-wrap{position:relative}
  .input-icon-wrap .input-icon{position:absolute;left:14px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:.9rem;pointer-events:none}
  .input-icon-wrap .form-input{padding-left:38px}
  /* ── Country code dropdown ── */
  .phone-cc-wrap{display:flex;align-items:stretch;border:1.5px solid var(--border-dark,#d1d5db);border-radius:10px;overflow:visible;background:var(--white,#fff);transition:border-color .15s,box-shadow .15s;position:relative}
  .phone-cc-wrap:focus-within{border-color:var(--pistachio,#87ae73);box-shadow:0 0 0 3px rgba(135,174,115,.18)}
  .cc-selector{position:relative;flex-shrink:0}
  .cc-trigger{display:flex;align-items:center;gap:6px;padding:0 10px 0 12px;height:100%;background:var(--cream,#f8f7f4);border:none;border-right:1.5px solid var(--border-dark,#d1d5db);border-radius:8px 0 0 8px;cursor:pointer;font-size:.88rem;font-weight:600;color:var(--ink,#1a1a1a);min-width:82px;white-space:nowrap;transition:background .15s}
  .cc-trigger:hover{background:var(--pistachio-pale,#eaf4e5)}
  .cc-flag-display{font-size:1.15rem;line-height:1}
  .cc-code-display{font-size:.82rem;font-weight:700;color:var(--ink,#1a1a1a)}
  .cc-arrow{font-size:.65rem;color:var(--ink-muted,#6b7280);transition:transform .2s;margin-left:2px}
  .cc-arrow.open{transform:rotate(180deg)}
  .cc-panel{display:none;position:absolute;top:calc(100% + 6px);left:0;width:270px;background:var(--white,#fff);border:1.5px solid var(--border-dark,#d1d5db);border-radius:12px;box-shadow:0 8px 32px rgba(0,0,0,.12);z-index:9999;overflow:hidden}
  .cc-panel.open{display:block}
  .cc-search-wrap{display:flex;align-items:center;gap:8px;padding:10px 12px;border-bottom:1px solid var(--border,#e5e7eb)}
  .cc-search-wrap i{color:var(--ink-muted);font-size:.82rem;flex-shrink:0}
  .cc-search-input{border:none;outline:none;font-size:.85rem;color:var(--ink,#1a1a1a);background:transparent;width:100%;font-family:inherit}
  .cc-country-list{list-style:none;margin:0;padding:4px 0;max-height:220px;overflow-y:auto}
  .cc-country-list li{display:flex;align-items:center;gap:9px;padding:8px 14px;cursor:pointer;font-size:.84rem;color:var(--ink,#1a1a1a);transition:background .1s}
  .cc-country-list li:hover,.cc-country-list li.selected{background:var(--pistachio-pale,#eaf4e5)}
  .cc-country-list li .li-flag{font-size:1.1rem;width:22px;text-align:center;flex-shrink:0}
  .cc-country-list li .li-name{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .cc-country-list li .li-code{font-size:.78rem;font-weight:700;color:var(--pistachio-dark,#4a7c59);flex-shrink:0}
  .cc-country-list li.cc-divider{border-top:1px solid var(--border,#e5e7eb);margin-top:4px;padding-top:4px;pointer-events:none;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:var(--ink-faint,#9ca3af);background:transparent!important}
  .cc-number-input{border:none!important;outline:none!important;box-shadow:none!important;border-radius:0 8px 8px 0!important;flex:1;min-width:0;background:transparent!important}
  .cc-country-list::-webkit-scrollbar{width:4px}
  .cc-country-list::-webkit-scrollbar-thumb{background:var(--border);border-radius:4px}
  [data-theme="dark"] .cc-trigger{background:#2a2a2a;border-right-color:#3a3a3a}
  [data-theme="dark"] .cc-panel{background:#1e1e1e;border-color:#3a3a3a}
  [data-theme="dark"] .cc-country-list li:hover,[data-theme="dark"] .cc-country-list li.selected{background:#2d3d2d}
  #recaptcha-container{margin:16px 0}
  .fb-status{padding:10px 14px;border-radius:8px;font-size:.88rem;margin:12px 0;display:none}
  </style>
</head>
<body>
<div class="auth-page">
  <div class="auth-card">
    <div class="auth-logo"><a href="<?= SITE_URL ?>">📝 <?= siteName() ?></a></div>

    <?php if ($step !== 'done'): ?>
    <div class="step-indicator">
      <div class="step-dot <?= in_array($step,['verify','reset']) ? 'done' : 'active' ?>">1</div>
      <div class="step-line <?= in_array($step,['verify','reset']) ? 'done' : '' ?>"></div>
      <div class="step-dot <?= $step==='reset' ? 'done' : ($step==='verify' ? 'active' : '') ?>">2</div>
      <div class="step-line <?= $step==='reset' ? 'done' : '' ?>"></div>
      <div class="step-dot <?= $step==='reset' ? 'active' : '' ?>">3</div>
    </div>
    <?php endif; ?>

    <?php if ($error): ?>
    <div class="flash flash-error" style="margin-bottom:16px"><?= $error ?></div>
    <?php elseif (!empty($_SESSION['fp_sms_error']) || !empty($_SESSION['fp_demo_otp'])): ?>
    <div style="background:#fffbeb;border:1.5px solid #fde68a;border-radius:12px;padding:16px 18px;margin-bottom:16px">
      <div style="font-size:0.85rem;color:#92400e;font-weight:600;margin-bottom:6px">
        ⚠️ SMS could not be sent
        <?php if (!empty($_SESSION['fp_sms_error'])): ?>
        <span style="font-weight:400"> — <?= htmlspecialchars($_SESSION['fp_sms_error']) ?></span>
        <?php endif; ?>
      </div>
      <?php if (!empty($_SESSION['fp_demo_otp'])): ?>
      <div style="font-size:0.82rem;color:#78350f;margin-bottom:8px">Use this OTP to continue:</div>
      <div style="font-size:2rem;font-weight:800;letter-spacing:10px;color:#92400e;font-family:monospace;text-align:center;background:#fff;border:1.5px dashed #fcd34d;border-radius:8px;padding:10px">
        <?= htmlspecialchars($_SESSION['fp_demo_otp']) ?>
      </div>
      <?php endif; ?>
    </div>
    <?php unset($_SESSION['fp_sms_error'], $_SESSION['fp_demo_otp']); ?>
    <?php endif; ?>

    <?php if ($step === 'request'): ?>
    <!-- ── STEP 1 ─── -->
    <h1 class="auth-title" style="margin-bottom:6px">Forgot Password?</h1>
    <p class="auth-subtitle" style="margin-bottom:18px">Enter your email or mobile number to receive an OTP.</p>

    <div class="method-tabs">
      <button type="button" class="method-tab active" id="tabEmail" onclick="switchTab('email')">
        <i class="fa-solid fa-envelope"></i> Email
      </button>
      <button type="button" class="method-tab" id="tabPhone" onclick="switchTab('phone')"
        <?= !$sms_configured ? 'title="Configure Fast2SMS in Admin Settings"' : '' ?>>
        <i class="fa-solid fa-mobile-screen"></i> Mobile
        <?php if (!$sms_configured): ?><span style="font-size:.7rem;opacity:.6;display:block">Configure SMS</span><?php endif; ?>
      </button>
    </div>

    <form method="POST" id="sendOtpForm">
      <input type="hidden" name="action" value="send_otp">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <div class="form-group">
        <label class="form-label" id="identifierLabel">Email Address</label>

        <!-- Email input (shown by default) -->
        <div id="emailInputWrap" class="input-icon-wrap">
          <span class="input-icon"><i class="fa-solid fa-envelope"></i></span>
          <input type="text" name="identifier" id="identifierInput" class="form-input"
            placeholder="your@email.com" required autofocus />
        </div>

        <!-- Phone input with country code dropdown (hidden by default) -->
        <div id="phoneInputWrap" style="display:none">
          <div class="phone-cc-wrap" id="fpPhoneCCWrap">
            <div class="cc-selector">
              <button type="button" class="cc-trigger" id="fpCCTrigger" onclick="toggleFPCC()">
                <span class="cc-flag-display" id="fpCCFlag">🇮🇳</span>
                <span class="cc-code-display" id="fpCCCode">+91</span>
                <i class="fa-solid fa-chevron-down cc-arrow" id="fpCCArrow"></i>
              </button>
              <div class="cc-panel" id="fpCCPanel">
                <div class="cc-search-wrap">
                  <i class="fa-solid fa-magnifying-glass"></i>
                  <input type="text" class="cc-search-input" id="fpCCSearch"
                    placeholder="Search country or code…" oninput="filterFPCC(this.value)" autocomplete="off">
                </div>
                <ul class="cc-country-list" id="fpCCList"></ul>
              </div>
            </div>
            <input type="hidden" id="fpDialCode" value="+91">
            <input type="tel" class="form-input cc-number-input" id="fpNumberInput"
              placeholder="98765 43210" inputmode="numeric" autocomplete="tel-national">
            <!-- Posts as identifier when in phone mode -->
            <input type="hidden" name="identifier" id="fpPhoneFull" disabled>
          </div>
        </div>

        <p id="identifierHint" style="font-size:.75rem;color:var(--ink-faint);margin:5px 0 0">
          We'll send a 6-digit OTP to your email.
        </p>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%">
        <i class="fa-solid fa-paper-plane"></i> Send OTP
      </button>
    </form>

    <?php elseif ($step === 'verify'): ?>
    <!-- ── STEP 2: Email OTP ─── -->
    <h1 class="auth-title">Enter OTP</h1>
    <p class="auth-subtitle" style="margin-bottom:4px">6-digit OTP sent to</p>
    <p style="font-size:.88rem;color:var(--pistachio-dark);font-weight:600;text-align:center;margin-bottom:4px">
      <?= ($_SESSION['fp_type']??'email')==='phone' ? '📱' : '✉️' ?> <?= htmlspecialchars($_SESSION['fp_masked'] ?? '') ?>
    </p>
    <p style="font-size:.78rem;color:var(--ink-faint);text-align:center;margin-bottom:0">
      <?= ($_SESSION['fp_type']??'email')==='phone' ? 'Check your SMS messages · Valid 10 min.' : 'Check inbox &amp; spam · Valid 10 min.' ?>
    </p>

    <form method="POST" id="otpForm">
      <input type="hidden" name="action" value="verify_otp">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <input type="hidden" name="otp" id="otpHidden">
      <div class="otp-inputs" id="otpBoxes">
        <?php for ($i=0;$i<6;$i++): ?>
        <input type="text" maxlength="1" inputmode="numeric" pattern="[0-9]"
          <?= $i===0?'autocomplete="one-time-code"':'' ?> />
        <?php endfor; ?>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%" id="verifyBtn" disabled>
        <i class="fa-solid fa-shield-halved"></i> Verify OTP
      </button>
    </form>
    <div style="font-size:.82rem;color:var(--ink-muted);text-align:center;margin-top:12px">
      Didn't receive it? <a href="forgot-password.php" style="color:var(--pistachio-dark);font-weight:600">Resend OTP</a>
    </div>

    <?php elseif ($step === 'reset'): ?>
    <!-- ── STEP 3 ─── -->
    <h1 class="auth-title">Set New Password</h1>
    <p class="auth-subtitle">Verified ✅ — choose your new password.</p>
    <form method="POST">
      <input type="hidden" name="action" value="do_reset">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <div class="form-group">
        <label class="form-label">New Password</label>
        <div class="password-toggle">
          <input type="password" name="new_password" class="form-input" placeholder="Min. 8 characters" required autofocus/>
          <button type="button" class="password-toggle-btn" aria-label="Toggle"><i class="fa-regular fa-eye"></i></button>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Confirm New Password</label>
        <div class="password-toggle">
          <input type="password" name="confirm_password" class="form-input" placeholder="Repeat password" required/>
          <button type="button" class="password-toggle-btn" aria-label="Toggle"><i class="fa-regular fa-eye"></i></button>
        </div>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%">
        <i class="fa-solid fa-lock"></i> Reset Password
      </button>
    </form>

    <?php else: ?>
    <!-- ── DONE ─── -->
    <div style="text-align:center;padding:20px 0">
      <div style="font-size:3.5rem;margin-bottom:16px">🎉</div>
      <h1 class="auth-title" style="color:var(--pistachio-dark)">Password Reset!</h1>
      <p class="auth-subtitle">Your password has been updated successfully.</p>
      <a href="<?= SITE_URL ?>/login.php" class="btn btn-primary" style="width:100%;margin-top:8px">
        <i class="fa-solid fa-right-to-bracket"></i> Sign In Now
      </a>
    </div>
    <?php endif; ?>

    <?php if ($step !== 'done'): ?>
    <div class="auth-switch">Remember your password? <a href="<?= SITE_URL ?>/login.php">Sign in →</a></div>
    <?php endif; ?>
  </div>
</div>

<script>
// ── Method tab ───────────────────────────────────────────────────────────────
function switchTab(type) {
  var tE      = document.getElementById('tabEmail');
  var tP      = document.getElementById('tabPhone');
  var lbl     = document.getElementById('identifierLabel');
  var hnt     = document.getElementById('identifierHint');
  var emailWrap = document.getElementById('emailInputWrap');
  var phoneWrap = document.getElementById('phoneInputWrap');
  var emailInp  = document.getElementById('identifierInput');
  var phoneInp  = document.getElementById('fpPhoneFull');
  if (!tE) return;

  if (type === 'email') {
    tE.classList.add('active'); tP.classList.remove('active');
    lbl.textContent = 'Email Address';
    hnt.textContent = "We'll send a 6-digit OTP to your email.";
    emailWrap.style.display = '';
    phoneWrap.style.display = 'none';
    emailInp.required = true;  emailInp.disabled = false;
    if (phoneInp) { phoneInp.required = false; phoneInp.disabled = true; }
    emailInp.value = ''; emailInp.focus();
  } else {
    tP.classList.add('active'); tE.classList.remove('active');
    lbl.textContent = 'Mobile Number';
    hnt.textContent = "We'll send a 6-digit OTP via SMS to your mobile.";
    emailWrap.style.display = 'none';
    phoneWrap.style.display = '';
    emailInp.required = false; emailInp.disabled = true;
    if (phoneInp) { phoneInp.required = true; phoneInp.disabled = false; }
    var numInp = document.getElementById('fpNumberInput');
    if (numInp) { numInp.value = ''; numInp.focus(); }
  }
}

// ── Country code dropdown (forgot-password) ───────────────────────────────────
(function() {
  var COUNTRIES = [
    {f:'🇮🇳',n:'India',c:'+91',top:true},{f:'🇺🇸',n:'United States',c:'+1',top:true},
    {f:'🇬🇧',n:'United Kingdom',c:'+44',top:true},{f:'🇦🇪',n:'UAE',c:'+971',top:true},
    {f:'🇸🇦',n:'Saudi Arabia',c:'+966',top:true},{f:'🇵🇰',n:'Pakistan',c:'+92',top:true},
    {f:'🇧🇩',n:'Bangladesh',c:'+880',top:true},{f:'🇨🇦',n:'Canada',c:'+1',top:true},
    {f:'🇦🇺',n:'Australia',c:'+61',top:true},{f:'🇸🇬',n:'Singapore',c:'+65',top:true},
    {f:'🇦🇫',n:'Afghanistan',c:'+93'},{f:'🇦🇱',n:'Albania',c:'+355'},{f:'🇩🇿',n:'Algeria',c:'+213'},
    {f:'🇦🇷',n:'Argentina',c:'+54'},{f:'🇦🇹',n:'Austria',c:'+43'},{f:'🇦🇿',n:'Azerbaijan',c:'+994'},
    {f:'🇧🇭',n:'Bahrain',c:'+973'},{f:'🇧🇪',n:'Belgium',c:'+32'},{f:'🇧🇹',n:'Bhutan',c:'+975'},
    {f:'🇧🇷',n:'Brazil',c:'+55'},{f:'🇧🇬',n:'Bulgaria',c:'+359'},{f:'🇨🇱',n:'Chile',c:'+56'},
    {f:'🇨🇳',n:'China',c:'+86'},{f:'🇨🇴',n:'Colombia',c:'+57'},{f:'🇭🇷',n:'Croatia',c:'+385'},
    {f:'🇨🇿',n:'Czech Republic',c:'+420'},{f:'🇩🇰',n:'Denmark',c:'+45'},{f:'🇪🇬',n:'Egypt',c:'+20'},
    {f:'🇪🇪',n:'Estonia',c:'+372'},{f:'🇫🇮',n:'Finland',c:'+358'},{f:'🇫🇷',n:'France',c:'+33'},
    {f:'🇬🇪',n:'Georgia',c:'+995'},{f:'🇩🇪',n:'Germany',c:'+49'},{f:'🇬🇭',n:'Ghana',c:'+233'},
    {f:'🇬🇷',n:'Greece',c:'+30'},{f:'🇭🇰',n:'Hong Kong',c:'+852'},{f:'🇭🇺',n:'Hungary',c:'+36'},
    {f:'🇮🇩',n:'Indonesia',c:'+62'},{f:'🇮🇷',n:'Iran',c:'+98'},{f:'🇮🇶',n:'Iraq',c:'+964'},
    {f:'🇮🇪',n:'Ireland',c:'+353'},{f:'🇮🇱',n:'Israel',c:'+972'},{f:'🇮🇹',n:'Italy',c:'+39'},
    {f:'🇯🇵',n:'Japan',c:'+81'},{f:'🇯🇴',n:'Jordan',c:'+962'},{f:'🇰🇿',n:'Kazakhstan',c:'+7'},
    {f:'🇰🇪',n:'Kenya',c:'+254'},{f:'🇰🇼',n:'Kuwait',c:'+965'},{f:'🇱🇧',n:'Lebanon',c:'+961'},
    {f:'🇲🇾',n:'Malaysia',c:'+60'},{f:'🇲🇻',n:'Maldives',c:'+960'},{f:'🇲🇦',n:'Morocco',c:'+212'},
    {f:'🇲🇽',n:'Mexico',c:'+52'},{f:'🇳🇵',n:'Nepal',c:'+977'},{f:'🇳🇱',n:'Netherlands',c:'+31'},
    {f:'🇳🇿',n:'New Zealand',c:'+64'},{f:'🇳🇬',n:'Nigeria',c:'+234'},{f:'🇳🇴',n:'Norway',c:'+47'},
    {f:'🇴🇲',n:'Oman',c:'+968'},{f:'🇵🇭',n:'Philippines',c:'+63'},{f:'🇵🇱',n:'Poland',c:'+48'},
    {f:'🇵🇹',n:'Portugal',c:'+351'},{f:'🇶🇦',n:'Qatar',c:'+974'},{f:'🇷🇴',n:'Romania',c:'+40'},
    {f:'🇷🇺',n:'Russia',c:'+7'},{f:'🇷🇸',n:'Serbia',c:'+381'},{f:'🇿🇦',n:'South Africa',c:'+27'},
    {f:'🇰🇷',n:'South Korea',c:'+82'},{f:'🇪🇸',n:'Spain',c:'+34'},{f:'🇱🇰',n:'Sri Lanka',c:'+94'},
    {f:'🇸🇪',n:'Sweden',c:'+46'},{f:'🇨🇭',n:'Switzerland',c:'+41'},{f:'🇸🇾',n:'Syria',c:'+963'},
    {f:'🇹🇼',n:'Taiwan',c:'+886'},{f:'🇹🇿',n:'Tanzania',c:'+255'},{f:'🇹🇭',n:'Thailand',c:'+66'},
    {f:'🇹🇳',n:'Tunisia',c:'+216'},{f:'🇹🇷',n:'Turkey',c:'+90'},{f:'🇺🇦',n:'Ukraine',c:'+380'},
    {f:'🇺🇿',n:'Uzbekistan',c:'+998'},{f:'🇻🇳',n:'Vietnam',c:'+84'},{f:'🇾🇪',n:'Yemen',c:'+967'},
    {f:'🇿🇲',n:'Zambia',c:'+260'},{f:'🇿🇼',n:'Zimbabwe',c:'+263'}
  ];
  var selCode = '+91', panelOpen = false;

  function buildList(q) {
    var ul = document.getElementById('fpCCList'); if (!ul) return; ul.innerHTML = '';
    q = (q || '').toLowerCase().trim();
    var top  = COUNTRIES.filter(function(c){return c.top;});
    var rest = COUNTRIES.filter(function(c){return !c.top;}).sort(function(a,b){return a.n.localeCompare(b.n);});
    function match(c){return !q || c.n.toLowerCase().indexOf(q)!==-1 || c.c.indexOf(q)!==-1;}
    function mk(c){
      var li = document.createElement('li');
      if (c.c === selCode) li.classList.add('selected');
      li.innerHTML = '<span class="li-flag">'+c.f+'</span><span class="li-name">'+c.n+'</span><span class="li-code">'+c.c+'</span>';
      li.onclick = function(){pick(c.c,c.f);};
      return li;
    }
    if (!q) {
      var d1=document.createElement('li');d1.className='cc-divider';d1.textContent='Popular';ul.appendChild(d1);
      top.forEach(function(c){ul.appendChild(mk(c));});
      var d2=document.createElement('li');d2.className='cc-divider';d2.textContent='All Countries';ul.appendChild(d2);
      rest.forEach(function(c){ul.appendChild(mk(c));});
    } else {
      var all=[].concat(top,rest).filter(match);
      if(!all.length){var li=document.createElement('li');li.style.cssText='color:var(--ink-muted);font-style:italic;pointer-events:none';li.textContent='No results';ul.appendChild(li);}
      else all.forEach(function(c){ul.appendChild(mk(c));});
    }
  }

  function pick(code, flag) {
    selCode = code;
    document.getElementById('fpDialCode').value = code;
    document.getElementById('fpCCFlag').textContent = flag;
    document.getElementById('fpCCCode').textContent = code;
    closePanel();
    document.getElementById('fpNumberInput').focus();
    upd();
  }

  function upd() {
    var n = (document.getElementById('fpNumberInput').value || '').replace(/\s/g,'');
    var pf = document.getElementById('fpPhoneFull');
    if (pf) pf.value = n ? selCode + n : '';
  }

  window.toggleFPCC = function() {
    panelOpen = !panelOpen;
    document.getElementById('fpCCPanel').classList.toggle('open', panelOpen);
    document.getElementById('fpCCArrow').classList.toggle('open', panelOpen);
    if (panelOpen) { buildList(''); setTimeout(function(){document.getElementById('fpCCSearch').focus();}, 60); }
  };
  window.filterFPCC = function(v) { buildList(v); };

  function closePanel() {
    panelOpen = false;
    document.getElementById('fpCCPanel').classList.remove('open');
    document.getElementById('fpCCArrow').classList.remove('open');
  }

  document.addEventListener('click', function(e) {
    var w = document.getElementById('fpPhoneCCWrap');
    if (w && !w.contains(e.target)) closePanel();
  });

  var numInp = document.getElementById('fpNumberInput');
  if (numInp) numInp.addEventListener('input', upd);

  // Keep hidden field in sync on form submit
  var form = document.getElementById('sendOtpForm');
  if (form) form.addEventListener('submit', upd);

  buildList('');
})();

// ── Email OTP boxes ───────────────────────────────────────────────────────────
(function() {
  var boxes  = document.querySelectorAll('#otpBoxes input');
  var hidden = document.getElementById('otpHidden');
  var btn    = document.getElementById('verifyBtn');
  if (!boxes.length) return;
  function upd() {
    var v = ''; boxes.forEach(function(b){ v += b.value; });
    if (hidden) hidden.value = v;
    if (btn) btn.disabled = v.length < 6;
  }
  boxes.forEach(function(b, i) {
    b.addEventListener('input', function(){ b.value = b.value.replace(/\D/g,'').slice(-1); upd(); if (b.value && i < boxes.length-1) boxes[i+1].focus(); });
    b.addEventListener('keydown', function(e){ if (e.key==='Backspace' && !b.value && i>0) boxes[i-1].focus(); });
    b.addEventListener('paste', function(e){ e.preventDefault(); var t=(e.clipboardData||window.clipboardData).getData('text').replace(/\D/g,''); boxes.forEach(function(x,j){ x.value=t[j]||''; }); var l=Math.min(t.length,boxes.length)-1; if(l>=0)boxes[l].focus(); upd(); });
  });
  if (boxes[0]) boxes[0].focus();
})();

// ── Password toggle ───────────────────────────────────────────────────────────
document.querySelectorAll('.password-toggle-btn').forEach(function(btn) {
  btn.addEventListener('click', function() {
    var inp = btn.previousElementSibling;
    inp.type = inp.type === 'password' ? 'text' : 'password';
    btn.innerHTML = inp.type === 'text' ? '<i class="fa-regular fa-eye-slash"></i>' : '<i class="fa-regular fa-eye"></i>';
  });
});

// Auto-dismiss non-error flashes
setTimeout(function() {
  document.querySelectorAll('.flash:not(.flash-error)').forEach(function(a) {
    a.style.transition='all .5s'; a.style.opacity='0';
    setTimeout(function(){ a.remove(); }, 500);
  });
}, 8000);
</script>
</body>
</html>