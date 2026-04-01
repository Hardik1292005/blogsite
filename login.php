<?php
require_once 'config/database.php';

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
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch. Please try again.';
    } elseif ($_POST['action'] === 'login') {
        $email = sanitize($conn, $_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $user = $conn->query("SELECT * FROM users WHERE email='$email' AND is_blocked=0")->fetch_assoc();
        if ($user && password_verify($password, $user['password'])) {
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['name'] = $user['name'];
            $_SESSION['email'] = $user['email'];
            $_SESSION['role'] = $user['role'];
            // Use explicit redirect, or role-based default
            if ($redirect_to) {
                redirect(SITE_URL . '/' . ltrim($redirect_to, '/'));
            } elseif (in_array($user['role'], ['admin','editor','author'])) {
                redirect(SITE_URL . '/admin/');
            } else {
                redirect(SITE_URL);
            }
        } else {
            $error = 'Invalid email or password. Please try again.';
        }
    } elseif ($_POST['action'] === 'register') {
        $name     = trim($_POST['name'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';

        // ── Name validation ────────────────────────────────────────
        $name_clean = $conn->real_escape_string(strip_tags($name));
        if (strlen($name) < 2) {
            $error = 'Full name must be at least 2 characters.';
        } elseif (strlen($name) > 50) {
            $error = 'Full name must not exceed 50 characters.';
        } elseif (!preg_match('/^[a-zA-Z0-9]+([ ][a-zA-Z0-9]+)*$/', $name)) {
            $error = 'Name may only contain letters, numbers, and single spaces between words. Special characters are not allowed.';
        } elseif ($conn->query("SELECT id FROM users WHERE LOWER(name)=LOWER('$name_clean')")->num_rows > 0) {
            $error = 'This name is already taken. Please choose a different name or add a number (e.g. John Smith2).';
        // ── Email validation ───────────────────────────────────────
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address (e.g. you@example.com).';
        } elseif (strlen($email) > 150) {
            $error = 'Email address is too long.';
        } elseif ($conn->query("SELECT id FROM users WHERE email='" . $conn->real_escape_string($email) . "'")->num_rows > 0) {
            $error = 'An account with this email already exists. Try signing in instead.';
        // ── Password validation ────────────────────────────────────
        } elseif (strlen($password) < 8) {
            $error = 'Password must be at least 8 characters.';
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $name_esc  = $conn->real_escape_string($name);
            $email_esc = $conn->real_escape_string($email);
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS phone VARCHAR(20) DEFAULT NULL");
            $hashed = password_hash($password, PASSWORD_BCRYPT);
            $conn->query("INSERT INTO users (name, email, password, role) VALUES ('$name_esc', '$email_esc', '$hashed', 'subscriber')");
            $_SESSION['user_id'] = $conn->insert_id;
            $_SESSION['name']    = $name;
            $_SESSION['email']   = $email;
            $_SESSION['role']    = 'subscriber';
            // Notify admins about new user
            try {
                require_once __DIR__ . '/includes/notify.php';
                notifyAdmins($conn, 'new_user',
                    '👤 New User Registered',
                    $name . ' (' . $email . ') just joined',
                    SITE_URL . '/admin/users.php'
                );
            } catch (Exception $e) {}
            // Send new user to phone verification step
            redirect(SITE_URL . '/verify-phone.php');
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
</head>
<body>
<div class="auth-page">
  <div class="auth-card">
    <div class="auth-logo">
      <a href="<?= SITE_URL ?>">📝 <?= siteName() ?></a>
    </div>

    <?php if($mode === 'login'): ?>
    <h1 class="auth-title">Welcome Back</h1>
    <p class="auth-subtitle">Sign in to your account to continue</p>

    <?php if($error): ?><div class="flash flash-error"><?= $error ?></div><?php endif; ?>
    <?php if($success): ?><div class="flash flash-success"><?= $success ?></div><?php endif; ?>

    <form method="POST">
      <input type="hidden" name="action" value="login">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect_to) ?>">
      <div class="form-group">
        <label class="form-label">Email Address</label>
        <input type="email" name="email" class="form-input" placeholder="your@email.com" required autofocus value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" />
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
               placeholder="John Smith" required autofocus
               maxlength="50"
               value="<?= htmlspecialchars($_POST['name'] ?? '') ?>" />
        <div class="field-hint" id="hint_name" style="font-size:0.78rem;margin-top:5px;min-height:18px"></div>
      </div>

      <!-- Email -->
      <div class="form-group">
        <label class="form-label">Email Address <span style="color:#e53e3e">*</span></label>
        <input type="text" name="email" id="reg_email" class="form-input"
               placeholder="your@email.com" required
               maxlength="150"
               value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" />
        <div class="field-hint" id="hint_email" style="font-size:0.78rem;margin-top:5px;min-height:18px"></div>
      </div>

      <!-- Password -->
      <div class="form-group">
        <label class="form-label">Password <span style="color:#e53e3e">*</span></label>
        <div class="password-toggle">
          <input type="password" name="password" id="reg_pass" class="form-input" placeholder="Min. 8 characters" required />
          <button type="button" class="password-toggle-btn" aria-label="Toggle password visibility"><i class="fa-regular fa-eye"></i></button>
        </div>
      </div>

      <!-- Confirm Password -->
      <div class="form-group">
        <label class="form-label">Confirm Password <span style="color:#e53e3e">*</span></label>
        <div class="password-toggle">
          <input type="password" name="confirm_password" id="reg_confirm" class="form-input" placeholder="Repeat password" required />
          <button type="button" class="password-toggle-btn" aria-label="Toggle password visibility"><i class="fa-regular fa-eye"></i></button>
        </div>
        <div class="field-hint" id="hint_confirm" style="font-size:0.78rem;margin-top:5px;min-height:18px"></div>
      </div>

      <div class="form-check form-group">
        <input type="checkbox" id="terms" name="terms" required />
        <label for="terms" style="font-size:0.88rem;cursor:pointer">I agree to the <a href="<?= SITE_URL ?>/terms-of-use.php" target="_blank" style="color:var(--pistachio-dark)">Terms of Service</a> and <a href="<?= SITE_URL ?>/privacy-policy.php" target="_blank" style="color:var(--pistachio-dark)">Privacy Policy</a></label>
      </div>

      <button type="submit" class="btn btn-primary" style="width:100%">
        <i class="fa-solid fa-user-plus"></i> Create Account
      </button>
    </form>

    <script>
    (function() {
      var nameInput    = document.getElementById('reg_name');
      var emailInput   = document.getElementById('reg_email');
      var passInput    = document.getElementById('reg_pass');
      var confirmInput = document.getElementById('reg_confirm');
      var form         = document.getElementById('registerForm');

      function showHint(id, msg, isError) {
        var el = document.getElementById(id);
        if (!el) return;
        el.textContent = msg;
        el.style.color = isError ? '#e53e3e' : '#16a34a';
      }
      function clearHint(id) {
        var el = document.getElementById(id);
        if (el) { el.textContent = ''; }
      }
      function setInputState(input, isError) {
        input.style.borderColor = isError ? '#e53e3e' : (isError === false ? '#16a34a' : '');
        input.style.boxShadow   = isError ? '0 0 0 3px rgba(229,62,62,0.12)' : (isError === false ? '0 0 0 3px rgba(22,163,74,0.12)' : '');
      }

      // ── Name validation ──────────────────────────────────────────
      function validateName() {
        var val = nameInput.value.trim();
        if (!val) { clearHint('hint_name'); setInputState(nameInput, null); return false; }
        if (val.length < 2) {
          showHint('hint_name', 'Name must be at least 2 characters.', true);
          setInputState(nameInput, true); return false;
        }
        if (val.length > 50) {
          showHint('hint_name', 'Name must not exceed 50 characters.', true);
          setInputState(nameInput, true); return false;
        }
        // Only letters, numbers, single spaces between words
        if (!/^[a-zA-Z0-9]+( [a-zA-Z0-9]+)*$/.test(val)) {
          showHint('hint_name', 'Only letters, numbers, and single spaces allowed. No special characters.', true);
          setInputState(nameInput, true); return false;
        }
        // Count words: at least first name required
        var words = val.split(' ').filter(Boolean);
        if (words.length < 1) {
          showHint('hint_name', 'Please enter at least a first name.', true);
          setInputState(nameInput, true); return false;
        }
        showHint('hint_name', '✓ Name looks good', false);
        setInputState(nameInput, false);
        return true;
      }

      // ── Email validation ─────────────────────────────────────────
      function validateEmail() {
        var val = emailInput.value.trim();
        if (!val) { clearHint('hint_email'); setInputState(emailInput, null); return false; }
        // Basic format check
        var emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
        if (!emailRegex.test(val)) {
          showHint('hint_email', 'Please enter a valid email (e.g. you@example.com).', true);
          setInputState(emailInput, true); return false;
        }
        if (val.length > 150) {
          showHint('hint_email', 'Email address is too long.', true);
          setInputState(emailInput, true); return false;
        }
        showHint('hint_email', '✓ Email format is valid', false);
        setInputState(emailInput, false);
        return true;
      }

      // ── Confirm password ──────────────────────────────────────────
      function validateConfirm() {
        var pass    = passInput.value;
        var confirm = confirmInput.value;
        if (!confirm) { clearHint('hint_confirm'); setInputState(confirmInput, null); return false; }
        if (confirm !== pass) {
          showHint('hint_confirm', 'Passwords do not match.', true);
          setInputState(confirmInput, true); return false;
        }
        showHint('hint_confirm', '✓ Passwords match', false);
        setInputState(confirmInput, false);
        return true;
      }

      // ── Block special chars while typing in name ─────────────────
      nameInput.addEventListener('keypress', function(e) {
        // Allow: letters a-z A-Z, digits 0-9, space, backspace, arrows
        var char = String.fromCharCode(e.which || e.keyCode);
        if (!/[a-zA-Z0-9 ]/.test(char)) {
          e.preventDefault();
          showHint('hint_name', 'Special characters are not allowed in names.', true);
          setTimeout(function() { if (nameInput.value.trim() && validateName) validateName(); }, 1200);
        }
      });

      // Block paste of special chars in name
      nameInput.addEventListener('paste', function(e) {
        setTimeout(function() {
          nameInput.value = nameInput.value.replace(/[^a-zA-Z0-9 ]/g, '').replace(/  +/g, ' ');
          validateName();
        }, 10);
      });

      // Live validation events
      nameInput.addEventListener('input', validateName);
      nameInput.addEventListener('blur',  validateName);
      emailInput.addEventListener('input', validateEmail);
      emailInput.addEventListener('blur',  validateEmail);
      passInput.addEventListener('input',  validateConfirm);
      confirmInput.addEventListener('input', validateConfirm);
      confirmInput.addEventListener('blur',  validateConfirm);

      // ── Form submit guard ─────────────────────────────────────────
      form.addEventListener('submit', function(e) {
        var nameOk    = validateName();
        var emailOk   = validateEmail();
        var passLen   = passInput.value.length >= 8;
        var confirmOk = validateConfirm();
        var termsOk   = document.getElementById('terms').checked;

        if (!nameOk || !emailOk || !passLen || !confirmOk || !termsOk) {
          e.preventDefault();
          if (!nameOk)    nameInput.focus();
          else if (!emailOk) emailInput.focus();
          else if (!passLen) passInput.focus();
          else if (!confirmOk) confirmInput.focus();
          else if (!termsOk) showHint('hint_confirm', 'Please agree to the Terms of Service.', true);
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
setTimeout(() => { document.querySelectorAll('.flash').forEach(a => { a.style.transition='all .5s'; a.style.opacity='0'; setTimeout(()=>a.remove(),500); }); }, 4000);
</script>
</body>
</html>