<?php
require_once 'config/database.php';
require_once 'includes/sms.php';

// Must be logged in (just registered)
if (!isLoggedIn()) redirect(SITE_URL . '/login.php');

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
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS phone_verified TINYINT(1) DEFAULT 0");

$uid       = (int)$_SESSION['user_id'];
$user      = $conn->query("SELECT name, phone, phone_verified FROM users WHERE id=$uid")->fetch_assoc();
$site_name = defined('SITE_NAME') ? siteName() : 'BlogSite';
$error     = '';
$success   = '';

// ── Already verified — nothing to do ────────────────────────────────────────
if (!empty($user['phone_verified'])) {
    redirect(SITE_URL);
}

$step = $_SESSION['vp_step'] ?? 'enter';   // enter → verify → done

// ── STEP 1: User submits phone number ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_otp') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security token expired. Please try again.';
    } else {
        $raw    = trim($_POST['phone_full'] ?? '');
        $digits = preg_replace('/\D/', '', $raw);
        // Normalize to last 10 digits for uniqueness check
        $ten    = strlen($digits) >= 10 ? substr($digits, -10) : $digits;
        $safe   = $conn->real_escape_string($ten);
        $raw_s  = $conn->real_escape_string($raw);

        if (strlen($ten) !== 10) {
            $error = 'Please enter a valid 10-digit mobile number.';
        } else {
            // Uniqueness check — is this number already used by someone else?
            $dup = $conn->query("SELECT id FROM users WHERE id != $uid AND phone IS NOT NULL AND phone != ''
                AND RIGHT(REGEXP_REPLACE(phone,'[^0-9]',''), 10) = '$safe' LIMIT 1")->fetch_assoc();

            if ($dup) {
                $error = 'This mobile number is already linked to another account. Please use a different number.';
            } else {
                // Generate OTP and save
                $otp     = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $expires = date('Y-m-d H:i:s', strtotime('+10 minutes'));
                $conn->query("UPDATE password_reset_otp SET used=1 WHERE phone='$safe'");
                $conn->query("INSERT INTO password_reset_otp (phone, otp, expires_at) VALUES ('$safe','$otp','$expires')");

                // Save phone to user record immediately (unverified for now)
                $conn->query("UPDATE users SET phone='$raw_s', phone_verified=0 WHERE id=$uid");

                // Try sending SMS
                $sms = smsSendOtp($conn, $raw, $otp, $site_name);
                if (!$sms['ok']) {
                    $_SESSION['vp_demo_otp']  = $otp;
                    $_SESSION['vp_sms_error'] = strip_tags($sms['error'] ?? 'SMS could not be sent.');
                }

                $masked = str_repeat('*', max(0, strlen($ten) - 4)) . substr($ten, -4);
                $_SESSION['vp_phone']   = $ten;
                $_SESSION['vp_raw']     = $raw;
                $_SESSION['vp_masked']  = $masked;
                $_SESSION['vp_step']    = 'verify';
                $step = 'verify';
            }
        }
    }
}

// ── STEP 2: Verify OTP ───────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'verify_otp') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security token expired.';
    } else {
        $otp_input = preg_replace('/\D/', '', $_POST['otp'] ?? '');
        $phone_ten = $_SESSION['vp_phone'] ?? '';
        $safe      = $conn->real_escape_string($phone_ten);

        if (!$phone_ten || strlen($otp_input) !== 6) {
            $error = 'Please enter the 6-digit OTP.';
        } else {
            $row = $conn->query("SELECT id FROM password_reset_otp
                WHERE phone='$safe' AND otp='$otp_input' AND used=0
                AND expires_at > NOW() ORDER BY id DESC LIMIT 1")->fetch_assoc();

            if (!$row) {
                $error = 'Invalid or expired OTP. Please try again.';
            } else {
                $conn->query("UPDATE password_reset_otp SET used=1 WHERE id={$row['id']}");
                // Mark phone as verified on user record
                $conn->query("UPDATE users SET phone_verified=1 WHERE id=$uid");
                $from_profile = !empty($_SESSION['vp_from']) && $_SESSION['vp_from'] === 'profile';
                unset($_SESSION['vp_step'], $_SESSION['vp_phone'], $_SESSION['vp_raw'],
                      $_SESSION['vp_masked'], $_SESSION['vp_demo_otp'], $_SESSION['vp_sms_error'],
                      $_SESSION['vp_from']);
                $step = 'done';
                $_SESSION['vp_done_from_profile'] = $from_profile;
            }
        }
    }
    if ($step !== 'done' && $step !== 'enter') $step = 'verify';
}

// ── Go back (reset to enter step) ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'go_back') {
    unset($_SESSION['vp_step'], $_SESSION['vp_phone'], $_SESSION['vp_raw'],
          $_SESSION['vp_masked'], $_SESSION['vp_demo_otp'], $_SESSION['vp_sms_error']);
    redirect('verify-phone.php');
}

// ── Resend OTP ────────────────────────────────────────────────────────────────
if (isset($_GET['resend']) && !empty($_SESSION['vp_phone'])) {
    $ten_r   = $_SESSION['vp_phone'];
    $raw_r   = $_SESSION['vp_raw'] ?? $ten_r;
    $safe_r  = $conn->real_escape_string($ten_r);
    $otp_r   = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $exp_r   = date('Y-m-d H:i:s', strtotime('+10 minutes'));
    $conn->query("UPDATE password_reset_otp SET used=1 WHERE phone='$safe_r'");
    $conn->query("INSERT INTO password_reset_otp (phone, otp, expires_at) VALUES ('$safe_r','$otp_r','$exp_r')");
    $sms_r = smsSendOtp($conn, $raw_r, $otp_r, $site_name);
    if (!$sms_r['ok']) {
        $_SESSION['vp_demo_otp']  = $otp_r;
        $_SESSION['vp_sms_error'] = strip_tags($sms_r['error'] ?? 'SMS could not be sent.');
    }
    redirect('verify-phone.php');
}

$step = in_array($step, ['enter','verify','done']) ? $step : ($_SESSION['vp_step'] ?? 'enter');
?>
<!DOCTYPE html>
<html lang="en" data-theme="">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Verify Mobile | <?= siteName() ?></title>
  <script>
    (function(){
      try {
        var t = localStorage.getItem('blogsite-theme-guest') || localStorage.getItem('blogsite-theme');
        if (t === 'dark') document.documentElement.setAttribute('data-theme','dark');
        else if (!t && window.matchMedia('(prefers-color-scheme:dark)').matches)
          document.documentElement.setAttribute('data-theme','dark');
      } catch(e){}
    })();
  </script>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"/>
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css"/>
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/dark-mode.css"/>
  <style>
  /* ── Step indicator ── */
  .step-indicator{display:flex;align-items:center;justify-content:center;gap:8px;margin-bottom:28px}
  .step-dot{width:32px;height:32px;border-radius:50%;display:flex;align-items:center;justify-content:center;
             font-size:.78rem;font-weight:700;border:2px solid var(--border-dark,#d1d5db);color:var(--ink-muted);transition:all .2s}
  .step-dot.active{background:var(--pistachio,#87ae73);border-color:var(--pistachio,#87ae73);color:#fff}
  .step-dot.done{background:var(--pistachio-dark,#4a7c59);border-color:var(--pistachio-dark,#4a7c59);color:#fff}
  .step-line{flex:1;max-width:44px;height:2px;background:var(--border-dark,#d1d5db);border-radius:2px}
  .step-line.done{background:var(--pistachio-dark,#4a7c59)}
  /* ── OTP boxes ── */
  .otp-inputs{display:flex;gap:10px;justify-content:center;margin:16px 0 22px}
  .otp-inputs input{width:50px;height:58px;text-align:center;font-size:1.5rem;font-weight:700;
                     border:2px solid var(--border-dark,#d1d5db);border-radius:10px;
                     background:var(--white,#fff);color:var(--ink,#1a1a1a);
                     font-family:monospace;transition:border-color .15s,box-shadow .15s;outline:none}
  .otp-inputs input:focus{border-color:var(--pistachio,#87ae73);box-shadow:0 0 0 3px rgba(135,174,115,.2)}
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
  /* ── Benefit banner ── */
  .benefit-bar{display:flex;align-items:flex-start;gap:10px;background:var(--pistachio-pale,#eaf4e5);border:1px solid #c6e0b8;border-radius:10px;padding:12px 14px;margin-bottom:20px;font-size:.83rem;color:var(--ink,#1a1a1a)}
  .benefit-bar i{color:var(--pistachio-dark,#4a7c59);font-size:1rem;margin-top:2px;flex-shrink:0}
  /* ── Mobile hint text ── */
  .mobile-hint{font-size:0.78rem;color:var(--ink-muted,#6b7280);margin-top:7px;display:flex;align-items:center;gap:5px;transition:color .2s;min-height:1.2em}
  /* ── Shake animation ── */
  @keyframes shake{0%,100%{transform:translateX(0)}20%{transform:translateX(-6px)}40%{transform:translateX(6px)}60%{transform:translateX(-4px)}80%{transform:translateX(4px)}}
  </style>
</head>
<body>
<div class="auth-page">
  <div class="auth-card">
    <div class="auth-logo"><a href="<?= SITE_URL ?>">📝 <?= siteName() ?></a></div>

    <?php if ($step !== 'done'): ?>
    <!-- Step indicator -->
    <div class="step-indicator">
      <div class="step-dot done"><i class="fa-solid fa-check" style="font-size:.7rem"></i></div>
      <div class="step-line done"></div>
      <div class="step-dot <?= $step === 'verify' ? 'done' : 'active' ?>">
        <?= $step === 'verify' ? '<i class="fa-solid fa-check" style="font-size:.7rem"></i>' : '2' ?>
      </div>
      <div class="step-line <?= $step === 'verify' ? 'done' : '' ?>"></div>
      <div class="step-dot <?= $step === 'verify' ? 'active' : '' ?>">3</div>
    </div>
    <?php endif; ?>

    <?php if ($error): ?>
    <div class="flash flash-error" style="margin-bottom:16px"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if (!empty($_SESSION['vp_sms_error']) || !empty($_SESSION['vp_demo_otp'])): ?>
    <div style="background:#fffbeb;border:1.5px solid #fde68a;border-radius:12px;padding:16px 18px;margin-bottom:16px">
      <div style="font-size:0.85rem;color:#92400e;font-weight:600;margin-bottom:6px">
        ⚠️ SMS could not be sent
        <?php if (!empty($_SESSION['vp_sms_error'])): ?>
        <span style="font-weight:400"> — <?= htmlspecialchars($_SESSION['vp_sms_error']) ?></span>
        <?php endif; ?>
      </div>
      <?php if (!empty($_SESSION['vp_demo_otp'])): ?>
      <div style="font-size:0.82rem;color:#78350f;margin-bottom:8px">Use this OTP to continue:</div>
      <div style="font-size:2rem;font-weight:800;letter-spacing:10px;color:#92400e;font-family:monospace;text-align:center;background:#fff;border:1.5px dashed #fcd34d;border-radius:8px;padding:10px">
        <?= htmlspecialchars($_SESSION['vp_demo_otp']) ?>
      </div>
      <?php endif; ?>
    </div>
    <?php unset($_SESSION['vp_sms_error'], $_SESSION['vp_demo_otp']); ?>
    <?php endif; ?>

    <?php if ($step === 'enter'): ?>
    <!-- ── STEP 2: Enter phone ── -->
    <h1 class="auth-title" style="margin-bottom:6px">Verify Your Mobile</h1>
    <p class="auth-subtitle" style="margin-bottom:18px">Add a mobile number to enable SMS password reset.</p>

    <div class="benefit-bar">
      <i class="fa-solid fa-shield-halved"></i>
      <span>Your number will be used <strong>only</strong> for OTP-based password recovery. It will never be shared or shown publicly.</span>
    </div>

    <form method="POST" id="sendOtpForm">
      <input type="hidden" name="action" value="send_otp">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <div class="form-group">
        <label class="form-label">Mobile Number</label>
        <div class="phone-cc-wrap" id="phoneCCWrap">
          <div class="cc-selector">
            <button type="button" class="cc-trigger" id="ccTrigger" onclick="toggleCC()">
              <span class="cc-flag-display" id="ccFlag">🇮🇳</span>
              <span class="cc-code-display" id="ccCode">+91</span>
              <i class="fa-solid fa-chevron-down cc-arrow" id="ccArrow"></i>
            </button>
            <div class="cc-panel" id="ccPanel">
              <div class="cc-search-wrap">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input type="text" class="cc-search-input" id="ccSearch" placeholder="Search country or code…" oninput="filterCC(this.value)" autocomplete="off">
              </div>
              <ul class="cc-country-list" id="ccList"></ul>
            </div>
          </div>
          <input type="hidden" id="dialCode" value="+91">
          <input type="tel"
                 class="form-input cc-number-input"
                 id="numberInput"
                 placeholder="98765 43210"
                 inputmode="numeric"
                 autocomplete="tel-national"
                 maxlength="10"
                 autofocus>
          <input type="hidden" name="phone_full" id="phoneFull">
        </div>
        <!-- Live hint — changes colour based on input state -->
        <p class="mobile-hint" id="mobileHint">
          <i class="fa-solid fa-lock" style="font-size:.7rem"></i>
          <span id="mobileHintText">Used only for SMS OTP — never shown publicly.</span>
        </p>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%" id="sendOtpBtn">
        <i class="fa-solid fa-paper-plane"></i> Send Verification OTP
      </button>
    </form>

    <?php elseif ($step === 'verify'): ?>
    <!-- ── STEP 3: Enter OTP ── -->
    <h1 class="auth-title">Enter OTP</h1>
    <p class="auth-subtitle" style="margin-bottom:4px">6-digit OTP sent to</p>
    <p style="font-size:.9rem;color:var(--pistachio-dark);font-weight:700;text-align:center;margin-bottom:4px">
      📱 <?= htmlspecialchars($_SESSION['vp_masked'] ?? '') ?>
    </p>
    <p style="font-size:.78rem;color:var(--ink-faint);text-align:center;margin-bottom:4px">Check your SMS · Valid for 10 minutes</p>

    <form method="POST" id="otpForm">
      <input type="hidden" name="action" value="verify_otp">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <input type="hidden" name="otp" id="otpHidden">
      <div class="otp-inputs" id="otpBoxes">
        <?php for ($i = 0; $i < 6; $i++): ?>
        <input type="text" maxlength="1" inputmode="numeric" pattern="[0-9]"
          <?= $i === 0 ? 'autocomplete="one-time-code"' : '' ?> />
        <?php endfor; ?>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%" id="verifyBtn" disabled>
        <i class="fa-solid fa-circle-check"></i> Verify & Continue
      </button>
    </form>

    <div style="font-size:.82rem;color:var(--ink-muted);text-align:center;margin-top:14px">
      Wrong number?
      <form method="POST" style="display:inline;margin:0">
        <input type="hidden" name="action" value="go_back">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <button type="submit" style="background:none;border:none;padding:0;cursor:pointer;color:var(--pistachio-dark);font-weight:600;font-size:.82rem;font-family:inherit">Go back</button>
      </form>
      &nbsp;·&nbsp;
      <a href="verify-phone.php?resend=1" style="color:var(--pistachio-dark);font-weight:600">Resend OTP</a>
    </div>

    <?php else: ?>
    <!-- ── DONE ── -->
    <div style="text-align:center;padding:24px 0 8px">
      <div style="width:72px;height:72px;border-radius:50%;background:var(--pistachio-pale,#eaf4e5);border:3px solid var(--pistachio,#87ae73);display:flex;align-items:center;justify-content:center;margin:0 auto 20px;font-size:2rem">✅</div>
      <h1 class="auth-title" style="color:var(--pistachio-dark)">Mobile Verified!</h1>
      <p class="auth-subtitle">Your number is now linked and verified. You can use it to reset your password via OTP.</p>
      <?php if (!empty($_SESSION['vp_done_from_profile'])): unset($_SESSION['vp_done_from_profile']); ?>
      <a href="<?= SITE_URL ?>/profile.php" class="btn btn-primary" style="width:100%;margin-top:12px">
        <i class="fa-solid fa-user"></i> Back to Profile
      </a>
      <?php else: ?>
      <a href="<?= SITE_URL ?>" class="btn btn-primary" style="width:100%;margin-top:12px">
        <i class="fa-solid fa-house"></i> Go to Homepage
      </a>
      <?php endif; ?>
    </div>
    <?php endif; ?>

  </div>
</div>

<script>
// ── Country code dropdown ─────────────────────────────────────────────────────
(function(){
const COUNTRIES=[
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

let selCode='+91', panelOpen=false;

function buildList(q){
  const ul=document.getElementById('ccList'); if(!ul)return; ul.innerHTML='';
  q=(q||'').toLowerCase().trim();
  const top=COUNTRIES.filter(c=>c.top);
  const rest=COUNTRIES.filter(c=>!c.top).sort((a,b)=>a.n.localeCompare(b.n));
  function match(c){return !q||c.n.toLowerCase().includes(q)||c.c.includes(q);}
  function mk(c){const li=document.createElement('li');if(c.c===selCode)li.classList.add('selected');
    li.innerHTML='<span class="li-flag">'+c.f+'</span><span class="li-name">'+c.n+'</span><span class="li-code">'+c.c+'</span>';
    li.onclick=()=>pick(c.c,c.f);return li;}
  if(!q){
    const d1=document.createElement('li');d1.className='cc-divider';d1.textContent='Popular';ul.appendChild(d1);
    top.forEach(c=>ul.appendChild(mk(c)));
    const d2=document.createElement('li');d2.className='cc-divider';d2.textContent='All Countries';ul.appendChild(d2);
    rest.forEach(c=>ul.appendChild(mk(c)));
  } else {
    const all=[...top,...rest].filter(match);
    if(!all.length){const li=document.createElement('li');li.style.cssText='color:var(--ink-muted);font-style:italic;pointer-events:none';li.textContent='No results';ul.appendChild(li);}
    else all.forEach(c=>ul.appendChild(mk(c)));
  }
}
function pick(code,flag){
  selCode=code;
  document.getElementById('dialCode').value=code;
  document.getElementById('ccFlag').textContent=flag;
  document.getElementById('ccCode').textContent=code;
  closePanel(); document.getElementById('numberInput')?.focus(); upd();
}
function upd(){
  const n=document.getElementById('numberInput')?.value.replace(/\D/g,'')||'';
  const pf=document.getElementById('phoneFull');
  if(pf)pf.value=n?selCode+n:'';
}
window.toggleCC=function(){
  panelOpen=!panelOpen;
  document.getElementById('ccPanel').classList.toggle('open',panelOpen);
  document.getElementById('ccArrow').classList.toggle('open',panelOpen);
  if(panelOpen){buildList('');setTimeout(()=>document.getElementById('ccSearch')?.focus(),60);}
};
window.filterCC=function(v){buildList(v);};
function closePanel(){panelOpen=false;document.getElementById('ccPanel')?.classList.remove('open');document.getElementById('ccArrow')?.classList.remove('open');}
document.addEventListener('click',function(e){
  const w=document.getElementById('phoneCCWrap');
  if(w&&!w.contains(e.target))closePanel();
});
document.getElementById('numberInput')?.addEventListener('input',upd);
document.getElementById('sendOtpForm')?.addEventListener('submit',upd);
buildList('');
})();

// ── Mobile number — 10-digit enforcement ─────────────────────────────────────
(function () {
  var input    = document.getElementById('numberInput');
  var hintEl   = document.getElementById('mobileHintText');
  var hintWrap = document.getElementById('mobileHint');
  var form     = document.getElementById('sendOtpForm');
  if (!input) return;

  var LOCK_ICON = '<i class="fa-solid fa-lock" style="font-size:.7rem"></i>';
  var defaultMsg = 'Used only for SMS OTP — never shown publicly.';

  function setHint(state, msg) {
    if (!hintEl || !hintWrap) return;
    hintEl.textContent = msg;
    // Update the lock icon visibility based on state
    var icon = hintWrap.querySelector('i');
    if (state === 'default') {
      hintWrap.style.color = 'var(--ink-muted, #6b7280)';
      if (icon) icon.style.display = '';
    } else if (state === 'valid') {
      hintWrap.style.color = '#4a8c4a';
      if (icon) icon.style.display = 'none';
    } else if (state === 'warn') {
      hintWrap.style.color = '#d97706';
      if (icon) icon.style.display = 'none';
    } else if (state === 'error') {
      hintWrap.style.color = '#dc2626';
      if (icon) icon.style.display = 'none';
    }
  }

  function enforceDigits() {
    // Strip all non-digits and cap at exactly 10
    var raw    = input.value.replace(/\D/g, '');
    var capped = raw.slice(0, 10);
    if (input.value !== capped) input.value = capped;

    // Also update the hidden phone_full field
    var dialCode = document.getElementById('dialCode');
    var phoneFull = document.getElementById('phoneFull');
    if (phoneFull && dialCode) {
      phoneFull.value = capped ? (dialCode.value + capped) : '';
    }

    // Live feedback
    var len = capped.length;
    if (len === 0) {
      // Reset border and hint
      input.style.borderColor = '';
      setHint('default', defaultMsg);
    } else if (len === 10) {
      input.style.borderColor = '#4a8c4a';
      setHint('valid', '✓ Valid 10-digit mobile number');
    } else {
      input.style.borderColor = '#d97706';
      var rem = 10 - len;
      setHint('warn', rem + ' more digit' + (rem !== 1 ? 's' : '') + ' needed');
    }
  }

  // 1. Real-time digit stripping + cap + hint
  input.addEventListener('input', enforceDigits);

  // 2. Block non-numeric keypresses at the keyboard level
  input.addEventListener('keydown', function (e) {
    var passthrough = [
      'Backspace','Delete','Tab','Escape','Enter',
      'ArrowLeft','ArrowRight','ArrowUp','ArrowDown',
      'Home','End'
    ];
    if (passthrough.includes(e.key)) return;
    if (e.ctrlKey || e.metaKey) return; // allow Ctrl+A, Ctrl+C, Ctrl+V etc.
    if (!/^\d$/.test(e.key)) e.preventDefault();
  });

  // 3. Sanitise paste — strip non-digits, cap at 10
  input.addEventListener('paste', function (e) {
    e.preventDefault();
    var pasted = (e.clipboardData || window.clipboardData).getData('text');
    var digits = pasted.replace(/\D/g, '').slice(0, 10);
    input.value = digits;
    input.dispatchEvent(new Event('input')); // trigger live feedback
  });

  // 4. Form submit guard — block if not exactly 10 digits
  if (form) {
    form.addEventListener('submit', function (e) {
      var digits = input.value.replace(/\D/g, '');
      if (digits.length !== 10) {
        e.preventDefault();
        input.style.borderColor = '#dc2626';
        setHint('error', '⚠ Please enter a valid 10-digit mobile number');
        input.focus();
        // Shake the input wrapper for tactile feedback
        var wrap = document.getElementById('phoneCCWrap');
        if (wrap) {
          wrap.style.animation = 'shake 0.35s ease';
          setTimeout(function () { wrap.style.animation = ''; }, 350);
        }
      }
    });
  }
})();

// ── OTP boxes ─────────────────────────────────────────────────────────────────
(function(){
  const boxes=document.querySelectorAll('#otpBoxes input');
  const hidden=document.getElementById('otpHidden');
  const btn=document.getElementById('verifyBtn');
  if(!boxes.length)return;
  function upd(){
    let v=''; boxes.forEach(b=>v+=b.value);
    if(hidden)hidden.value=v;
    if(btn)btn.disabled=v.length<6;
  }
  boxes.forEach(function(b,i){
    b.addEventListener('input',function(){b.value=b.value.replace(/\D/g,'').slice(-1);upd();if(b.value&&i<boxes.length-1)boxes[i+1].focus();});
    b.addEventListener('keydown',function(e){if(e.key==='Backspace'&&!b.value&&i>0)boxes[i-1].focus();});
    b.addEventListener('paste',function(e){e.preventDefault();var t=(e.clipboardData||window.clipboardData).getData('text').replace(/\D/g,'');boxes.forEach((x,j)=>x.value=t[j]||'');var l=Math.min(t.length,boxes.length)-1;if(l>=0)boxes[l].focus();upd();});
  });
  if(boxes[0])boxes[0].focus();
})();
</script>
</body>
</html>