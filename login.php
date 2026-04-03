<?php
require_once 'config/database.php';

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
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch. Please try again.';
    } elseif ($_POST['action'] === 'login') {
        $identifier = sanitize($conn, trim($_POST['email'] ?? ''));
        $password   = $_POST['password'] ?? '';
        // Ensure username column exists (safe for fresh installs)
        $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS username VARCHAR(50) DEFAULT NULL");
        // Allow login via email OR username
        $id_esc = $conn->real_escape_string($identifier);
        $user = $conn->query(
            "SELECT * FROM users WHERE (email='$id_esc' OR username='$id_esc') AND is_blocked=0 LIMIT 1"
        )->fetch_assoc();
        if ($user && password_verify($password, $user['password'])) {
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['name']    = $user['name'];
            $_SESSION['email']   = $user['email'];
            $_SESSION['role']    = $user['role'];
            if ($redirect_to) {
                redirect(SITE_URL . '/' . ltrim($redirect_to, '/'));
            } elseif (in_array($user['role'], ['admin','editor','author'])) {
                redirect(SITE_URL . '/admin/');
            } else {
                redirect(SITE_URL);
            }
        } else {
            $error = 'Invalid email/username or password. Please try again.';
        }
    } elseif ($_POST['action'] === 'register') {
        $name     = trim($_POST['name'] ?? '');
        $username = trim(strtolower($_POST['username'] ?? ''));
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';

        // ── Full Name validation ────────────────────────────────────
        // Rules: 1st char capital alphabet, rest lowercase alpha only, 1-2 words, NOT unique
        $name_esc = $conn->real_escape_string($name);
        if (strlen($name) < 2) {
            $error = 'Full name must be at least 2 characters.';
        } elseif (strlen($name) > 50) {
            $error = 'Full name must not exceed 50 characters.';
        } elseif (!preg_match('/^[A-Z][a-z]+( [A-Z][a-z]+)?$/', $name)) {
            $error = 'Full name must start with a capital letter, use letters only, and have at most first and last name (e.g. John Smith).';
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
        // ── Email validation ─────────────────────────────────────────
        // Rules: first char alpha, rest alphanumeric before @, only alpha after @, alphanumeric domain after dot
        elseif (!preg_match('/^[a-zA-Z][a-zA-Z0-9]*@[a-zA-Z]+\.[a-zA-Z0-9]+$/', $email)) {
            $error = 'Email must start with a letter, use letters/numbers before @, only letters after @, and a valid domain (e.g. john@example.com).';
        } elseif (strlen($email) > 150) {
            $error = 'Email address is too long.';
        } elseif ($conn->query("SELECT id FROM users WHERE email='" . $conn->real_escape_string($email) . "'")->num_rows > 0) {
            $error = 'An account with this email already exists. Try signing in instead.';
        }
        // ── Password validation ──────────────────────────────────────
        // Rules: 1st char capital alpha, then lowercase alpha, then numbers/special chars, min 6
        elseif (strlen($password) < 6) {
            $error = 'Password must be at least 6 characters.';
        } elseif (!preg_match('/^[A-Z][a-z]+[^a-zA-Z]+$/', $password)) {
            $error = 'Password must start with a capital letter, followed by lowercase letters, then numbers or special characters (e.g. John@123).';
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS phone VARCHAR(20) DEFAULT NULL");
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS username VARCHAR(50) DEFAULT NULL");
            $hashed    = password_hash($password, PASSWORD_BCRYPT);
            $name_esc  = $conn->real_escape_string($name);
            $email_esc = $conn->real_escape_string($email);
            $uname_esc = $username !== '' ? "'" . $conn->real_escape_string($username) . "'" : 'NULL';
            $conn->query("INSERT INTO users (name, username, email, password, role) VALUES ('$name_esc', $uname_esc, '$email_esc', '$hashed', 'subscriber')");
            $_SESSION['user_id'] = $conn->insert_id;
            $_SESSION['name']    = $name;
            $_SESSION['email']   = $email;
            $_SESSION['role']    = 'subscriber';
            try {
                require_once __DIR__ . '/includes/notify.php';
                notifyAdmins($conn, 'new_user',
                    '👤 New User Registered',
                    $name . ' (' . $email . ') just joined',
                    SITE_URL . '/admin/users.php'
                );
            } catch (Exception $e) {}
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

    <?php if($error): ?><div class="flash flash-error"><?= $error ?></div><?php endif; ?>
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
      // Rules: 1st char capital alpha, rest lowercase alpha, max 2 words, NOT unique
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
        // Pattern: Capital + lowercase letters, optional space + Capital + lowercase letters
        if (!/^[A-Z][a-z]+( [A-Z][a-z]+)?$/.test(v)) {
          showHint('hint_name', 'Start with a capital letter, use letters only. E.g. "John" or "John Smith".', true);
          return setState(nameInput, true), false;
        }
        showHint('hint_name', '✓ Name looks good', false);
        setState(nameInput, false);
        return true;
      }

      // Auto-capitalise first letter of each word, strip non-alpha
      nameInput.addEventListener('input', function() {
        var pos   = nameInput.selectionStart;
        var raw   = nameInput.value;
        // Remove anything that is not a letter or space
        var clean = raw.replace(/[^a-zA-Z ]/g, '').replace(/  +/g, ' ');
        // Capitalise first char of each word
        clean = clean.replace(/(^| )([a-zA-Z])/g, function(m, sp, ch) {
          return sp + ch.toUpperCase();
        });
        // Lowercase the rest of each word
        clean = clean.replace(/([A-Z][A-Z]+)/g, function(m) {
          return m.charAt(0) + m.slice(1).toLowerCase();
        });
        if (clean !== raw) nameInput.value = clean;
        validateName();
      });
      nameInput.addEventListener('blur', validateName);

      // ── Username ──────────────────────────────────────────────────
      // Rules: required; start lowercase alpha, then lowercase alpha,
      //        then optionally numbers / special chars; all alpha must be lowercase
      function validateUsername() {
        var v = usernameInput.value.trim().toLowerCase();
        usernameInput.value = v; // force lowercase live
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
        // Must start with lowercase alpha; then more lowercase alpha; then optionally nums/special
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
        // Strip uppercase on the fly
        var pos = usernameInput.selectionStart;
        usernameInput.value = usernameInput.value.toLowerCase();
        validateUsername();
      });
      usernameInput.addEventListener('blur', validateUsername);

      // ── Email ─────────────────────────────────────────────────────
      // Rules: first char alpha, rest alphanumeric before @; only alpha after @; alphanumeric domain
      function validateEmail() {
        var v = emailInput.value.trim();
        if (!v) { clearHint('hint_email'); setState(emailInput, null); return false; }
        if (!/^[a-zA-Z][a-zA-Z0-9]*@[a-zA-Z]+\.[a-zA-Z0-9]+$/.test(v)) {
          if (!/^[a-zA-Z]/.test(v)) {
            showHint('hint_email', 'Email must start with a letter (a–z).', true);
          } else if (!v.includes('@')) {
            showHint('hint_email', 'Email must contain @.', true);
          } else if (!/^[a-zA-Z][a-zA-Z0-9]*@/.test(v)) {
            showHint('hint_email', 'Only letters and numbers allowed before @.', true);
          } else if (!/^[a-zA-Z][a-zA-Z0-9]*@[a-zA-Z]+\./.test(v)) {
            showHint('hint_email', 'Only letters allowed after @ (e.g. gmail, yahoo).', true);
          } else {
            showHint('hint_email', 'Enter a valid email (e.g. john@example.com).', true);
          }
          return setState(emailInput, true), false;
        }
        showHint('hint_email', '✓ Email format is valid', false);
        setState(emailInput, false);
        return true;
      }
      emailInput.addEventListener('input', validateEmail);
      emailInput.addEventListener('blur', validateEmail);

      // ── Password ──────────────────────────────────────────────────
      // Rules: 1st char = capital alpha; then lowercase alpha; then numbers/special; min 6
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
setTimeout(() => { document.querySelectorAll('.flash').forEach(a => { a.style.transition='all .5s'; a.style.opacity='0'; setTimeout(()=>a.remove(),500); }); }, 4000);
</script>
</body>
</html>