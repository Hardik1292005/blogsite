<?php
require_once 'config/database.php';

$token = trim($_GET['token'] ?? '');

if (!$token) {
    redirect(SITE_URL . '/login.php');
}

$token_esc = $conn->real_escape_string($token);
$user = $conn->query("
    SELECT * FROM users
    WHERE verify_token = '$token_esc'
      AND is_verified = 0
      AND verify_token_expires > NOW()
    LIMIT 1
")->fetch_assoc();

$status = 'invalid'; // default

if ($user) {
    // Mark as verified, clear token
    $conn->query("
        UPDATE users
        SET is_verified = 1,
            verify_token = NULL,
            verify_token_expires = NULL
        WHERE id = {$user['id']}
    ");

    // Log the user in automatically
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['name']    = $user['name'];
    $_SESSION['email']   = $user['email'];
    $_SESSION['role']    = $user['role'];

    // Prompt phone verification if not yet done
    if (empty($user['phone']) || empty($user['phone_verified'])) {
        $_SESSION['notify_verify_phone'] = true;
    }

    // Clear pending session vars
    unset($_SESSION['pending_verify_email']);
    unset($_SESSION['pending_verify_name']);

    $status = 'success';

} else {
    // Check if token exists but expired
    $expired = $conn->query("
        SELECT id FROM users
        WHERE verify_token = '$token_esc'
          AND is_verified = 0
          AND verify_token_expires <= NOW()
        LIMIT 1
    ")->fetch_assoc();

    if ($expired) {
        $status = 'expired';
    }

    // Check if already verified
    $already = $conn->query("
        SELECT id FROM users
        WHERE verify_token = '$token_esc'
          AND is_verified = 1
        LIMIT 1
    ")->fetch_assoc();
    if ($already) {
        $status = 'already';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Email Verification | <?= siteName() ?></title>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" />
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css" />
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/dark-mode.css" />
</head>
<body>
<div class="auth-page">
  <a href="<?= SITE_URL ?>" class="auth-back-link">
    <i class="fa-solid fa-arrow-left"></i> Back to <?= siteName() ?>
  </a>

  <div class="auth-card" style="text-align:center;max-width:480px">

    <?php if ($status === 'success'): ?>
    <!-- ── SUCCESS ── -->
    <div style="width:80px;height:80px;background:linear-gradient(135deg,#e8f5e9,#c8e6c9);
                border-radius:50%;display:flex;align-items:center;justify-content:center;
                margin:0 auto 24px;font-size:2.5rem;
                box-shadow:0 8px 32px rgba(74,122,74,0.25);
                animation:popIn .5s cubic-bezier(0.175,0.885,0.32,1.275) both">
      ✅
    </div>
    <h1 class="auth-title" style="color:#2e7d32;margin-bottom:8px">Email Verified!</h1>
    <p style="color:var(--ink-muted);line-height:1.6;margin-bottom:28px">
      Welcome, <strong><?= htmlspecialchars($user['name']) ?></strong>!<br>
      Your email has been verified and your account is now active.
    </p>
    <a href="<?= SITE_URL ?>/profile.php" class="btn btn-primary" style="width:100%;margin-bottom:12px">
      <i class="fa-solid fa-user"></i> Go to My Profile
    </a>
    <a href="<?= SITE_URL ?>" class="btn btn-outline" style="width:100%;margin-bottom:12px">
      <i class="fa-solid fa-house"></i> Go to Homepage
    </a>
    <?php if (in_array($user['role'], ['admin','editor','author'])): ?>
    <a href="<?= SITE_URL ?>/admin/" class="btn btn-ghost" style="width:100%">
      <i class="fa-solid fa-gauge"></i> Go to Dashboard
    </a>
    <?php endif; ?>

    <?php elseif ($status === 'expired'): ?>
    <!-- ── EXPIRED ── -->
    <div style="width:80px;height:80px;background:linear-gradient(135deg,#fff3e0,#ffe0b2);
                border-radius:50%;display:flex;align-items:center;justify-content:center;
                margin:0 auto 24px;font-size:2.5rem">
      ⏰
    </div>
    <h1 class="auth-title" style="margin-bottom:8px">Link Expired</h1>
    <p style="color:var(--ink-muted);line-height:1.6;margin-bottom:28px">
      This verification link has expired (links are valid for 24 hours).<br>
      Please request a new one.
    </p>
    <a href="<?= SITE_URL ?>/verify-email-pending.php" class="btn btn-primary" style="width:100%">
      <i class="fa-solid fa-rotate-right"></i> Resend Verification Email
    </a>

    <?php elseif ($status === 'already'): ?>
    <!-- ── ALREADY VERIFIED ── -->
    <div style="width:80px;height:80px;background:linear-gradient(135deg,#e3f2fd,#bbdefb);
                border-radius:50%;display:flex;align-items:center;justify-content:center;
                margin:0 auto 24px;font-size:2.5rem">
      ✔️
    </div>
    <h1 class="auth-title" style="margin-bottom:8px">Already Verified</h1>
    <p style="color:var(--ink-muted);line-height:1.6;margin-bottom:28px">
      This email address has already been verified.<br>
      You can sign in to your account.
    </p>
    <a href="<?= SITE_URL ?>/login.php" class="btn btn-primary" style="width:100%">
      <i class="fa-solid fa-sign-in-alt"></i> Sign In
    </a>

    <?php else: ?>
    <!-- ── INVALID ── -->
    <div style="width:80px;height:80px;background:linear-gradient(135deg,#fce4ec,#f8d7da);
                border-radius:50%;display:flex;align-items:center;justify-content:center;
                margin:0 auto 24px;font-size:2.5rem">
      ❌
    </div>
    <h1 class="auth-title" style="margin-bottom:8px">Invalid Link</h1>
    <p style="color:var(--ink-muted);line-height:1.6;margin-bottom:28px">
      This verification link is invalid or has already been used.<br>
      Please register again or contact support.
    </p>
    <a href="<?= SITE_URL ?>/login.php?mode=register" class="btn btn-primary"
       style="width:100%;margin-bottom:12px">
      <i class="fa-solid fa-user-plus"></i> Register Again
    </a>
    <a href="<?= SITE_URL ?>/contact.php" class="btn btn-ghost" style="width:100%">
      <i class="fa-solid fa-envelope"></i> Contact Support
    </a>
    <?php endif; ?>

  </div>
</div>

<style>
@keyframes popIn {
  from { transform: scale(0) rotate(-10deg); opacity: 0; }
  to   { transform: scale(1) rotate(0deg);  opacity: 1; }
}
</style>

<?php if ($status === 'success'): ?>
<script>
  // Auto-redirect after 4 seconds
  setTimeout(function() {
    window.location.href = '<?= SITE_URL ?>/profile.php';
  }, 4000);
</script>
<?php endif; ?>

</body>
</html>
