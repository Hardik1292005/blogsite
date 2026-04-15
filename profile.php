<?php
require_once 'config/database.php';

if(!isLoggedIn()) { redirect(SITE_URL . '/login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'])); }

// Define $uid_p BEFORE header.php so it's available everywhere
$uid_p = (int)$_SESSION['user_id'];
$page_title = 'My Profile';

$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS cover_image VARCHAR(255) DEFAULT NULL");
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS phone VARCHAR(20) DEFAULT NULL");
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS phone_verified TINYINT(1) DEFAULT 0");
$user = $conn->query("SELECT * FROM users WHERE id=$uid_p")->fetch_assoc();

// Show prompt if redirected here because username is missing
$username_required_notice = '';
if (!empty($_SESSION['flash_set_username'])) {
    unset($_SESSION['flash_set_username']);
    $username_required_notice = true;
}

// Decode any HTML entities previously stored by old sanitize() double-encoding
if ($user) {
    foreach (['name', 'bio'] as $f) {
        if (isset($user[$f])) {
            $user[$f] = html_entity_decode($user[$f], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
}

$success = '';
$error = '';

// ── Remove profile photo ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_photo') {
    if (verifyCsrf($_POST['csrf_token'] ?? '')) {
        if (!empty($user['profile_image'])) { @unlink(UPLOADS_DIR . $user['profile_image']); }
        $conn->query("UPDATE users SET profile_image=NULL WHERE id=$uid_p");
        $success = 'Profile photo removed successfully.';
        $user = $conn->query("SELECT * FROM users WHERE id=$uid_p")->fetch_assoc();
    } else { $error = 'Security token mismatch.'; }
}

// ── Remove cover image ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_cover') {
    if (verifyCsrf($_POST['csrf_token'] ?? '')) {
        if (!empty($user['cover_image'])) { @unlink(UPLOADS_DIR . $user['cover_image']); }
        $conn->query("UPDATE users SET cover_image=NULL WHERE id=$uid_p");
        $success = 'Cover image removed successfully.';
        $user = $conn->query("SELECT * FROM users WHERE id=$uid_p")->fetch_assoc();
    } else { $error = 'Security token mismatch.'; }
}

// ── ALL POST PROCESSING BEFORE header.php (so redirect() can still send headers) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch.';
    } elseif ($_POST['action'] === 'update_profile') {
        $name     = sanitize($conn, $_POST['name'] ?? '');
        $username = strtolower(trim($_POST['username'] ?? ''));
        $bio      = sanitize($conn, $_POST['bio'] ?? '');
 
        $raw_phone   = $_POST['phone'] ?? '';
        $digits_only = preg_replace('/\D/', '', $raw_phone);
        $local_digits = strlen($digits_only) >= 10
                        ? substr($digits_only, -10)
                        : $digits_only;
 
        $phone = sanitize($conn, $raw_phone);
        // Username validation (mandatory if not yet set; optional change if already set)
        $username_esc = $conn->real_escape_string($username);
        $must_set = empty($user['username']);
        if ($must_set && $username === '') {
            $error = 'A username is required. Please choose one to continue.';
        } elseif ($username !== '' && strlen($username) < 3) {
            $error = 'Username must be at least 3 characters.';
        } elseif ($username !== '' && !preg_match('/^[a-z][a-z]*[0-9!@#$%^&*_.\-]*$/', $username)) {
            $error = 'Username must start with a lowercase letter, followed by lowercase letters, then optionally numbers or special characters.';
        } elseif ($username !== '' && $conn->query("SELECT id FROM users WHERE username='$username_esc' AND id != $uid_p")->num_rows > 0) {
            $error = 'This username is already taken. Please choose a different one.';
        } elseif (strlen($name) < 2) {
            $error = 'Name too short.';
        } elseif ($digits_only === '') {
            $error = 'Mobile number is required.';
        } elseif (strlen($local_digits) !== 10) {
            $error = 'Mobile number must be exactly 10 digits.';
        } else {
            // Uniqueness check — phone must not belong to another account
            $safe_phone_chk = $conn->real_escape_string($phone);
            $digits_chk     = preg_replace('/\D/', '', $phone);
            $ten_chk        = strlen($digits_chk) >= 10 ? substr($digits_chk, -10) : $digits_chk;
            $dup = $conn->query(
                "SELECT id FROM users
                  WHERE id != $uid_p
                    AND phone IS NOT NULL AND phone != ''
                    AND RIGHT(REGEXP_REPLACE(phone,'[^0-9]',''), 10) = '$ten_chk'
                  LIMIT 1"
            )->fetch_assoc();
            if ($dup) {
                $error = 'This mobile number is already linked to another account. Please use a different number.';
            }
        }
        if (!$error) {
            // Handle image upload
            $img_sql = '';
            if (isset($_FILES['profile_image']) && $_FILES['profile_image']['size'] > 0) {
                $allowed = ['image/jpeg','image/png','image/gif','image/webp'];
                if (!in_array($_FILES['profile_image']['type'], $allowed)) {
                    $error = 'Invalid image type.';
                } elseif ($_FILES['profile_image']['size'] > 2*1024*1024) {
                    $error = 'Image must be under 2MB.';
                } else {
                    $ext = pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION);
                    $fname = 'avatar_' . $uid_p . '_' . time() . '.' . $ext;
                    if (move_uploaded_file($_FILES['profile_image']['tmp_name'], UPLOADS_DIR . $fname)) {
                        $img_sql = ", profile_image='$fname'";
                    }
                }
            }
            // Handle cover image upload
            $cover_sql = '';
            if (isset($_FILES['cover_image']) && $_FILES['cover_image']['size'] > 0) {
                $allowed_c = ['image/jpeg','image/png','image/webp'];
                if (!in_array($_FILES['cover_image']['type'], $allowed_c)) {
                    $error = 'Invalid cover image type. Use JPG, PNG or WebP.';
                } elseif ($_FILES['cover_image']['size'] > 4*1024*1024) {
                    $error = 'Cover image must be under 4MB.';
                } else {
                    $ext_c = pathinfo($_FILES['cover_image']['name'], PATHINFO_EXTENSION);
                    $fname_c = 'cover_' . $uid_p . '_' . time() . '.' . $ext_c;
                    if (move_uploaded_file($_FILES['cover_image']['tmp_name'], UPLOADS_DIR . $fname_c)) {
                        $cover_sql = ", cover_image='$fname_c'";
                    }
                }
            }
            if (!$error) {
                // Detect if phone number has changed
                $current_ten = preg_replace('/\D/', '', $user['phone'] ?? '');
                $current_ten = strlen($current_ten) >= 10 ? substr($current_ten, -10) : $current_ten;
                $new_ten     = preg_replace('/\D/', '', $phone);
                $new_ten     = strlen($new_ten) >= 10 ? substr($new_ten, -10) : $new_ten;
                $phone_changed = ($new_ten !== $current_ten);
                $safe_new_phone = $conn->real_escape_string($phone);

                if ($phone_changed) {
                    // Save all profile fields + mark phone unverified
                    $conn->query("UPDATE users SET name='$name', username=IF('$username_esc'='',NULL,'$username_esc'), bio='$bio', phone='$safe_new_phone', phone_verified=0 $img_sql $cover_sql WHERE id=$uid_p");
                    $_SESSION['name'] = $name;
                    // Generate OTP and redirect to verify-phone
                    require_once __DIR__ . '/includes/sms.php';
                    $digits_new = preg_replace('/\D/', '', $phone);
                    $ten_new    = strlen($digits_new) >= 10 ? substr($digits_new, -10) : $digits_new;
                    $safe_otp_p = $conn->real_escape_string($ten_new);
                    $otp_new    = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                    $exp_new    = date('Y-m-d H:i:s', strtotime('+10 minutes'));
                    $conn->query("UPDATE password_reset_otp SET used=1 WHERE phone='$safe_otp_p'");
                    $conn->query("INSERT INTO password_reset_otp (phone, otp, expires_at) VALUES ('$safe_otp_p','$otp_new','$exp_new')");
                    $sms_result = smsSendOtp($conn, $phone, $otp_new, siteName());
                    $masked = str_repeat('*', max(0, strlen($ten_new) - 4)) . substr($ten_new, -4);
                    $_SESSION['vp_phone']  = $ten_new;
                    $_SESSION['vp_raw']    = $phone;
                    $_SESSION['vp_masked'] = $masked;
                    $_SESSION['vp_step']   = 'verify';
                    $_SESSION['vp_from']   = 'profile';
                    if (!$sms_result['ok']) {
                        $_SESSION['vp_demo_otp']  = $otp_new;
                        $_SESSION['vp_sms_error'] = strip_tags($sms_result['error'] ?? 'SMS could not be sent.');
                    }
                    redirect(SITE_URL . '/verify-phone.php');
                } else {
                    // Phone unchanged — save normally
                    $conn->query("UPDATE users SET name='$name', username=IF('$username_esc'='',NULL,'$username_esc'), bio='$bio', phone='$safe_new_phone'$img_sql$cover_sql WHERE id=$uid_p");
                    $_SESSION['name'] = $name;
                    $success = 'Profile updated successfully!';
                    $user = $conn->query("SELECT * FROM users WHERE id=$uid_p")->fetch_assoc();
                }
            }
        }
    } elseif ($_POST['action'] === 'change_password') {
        $current  = $_POST['current_password'] ?? '';
        $new_pass = $_POST['new_password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';
        if (!password_verify($current, $user['password'])) {
            $error = 'Current password is incorrect.';
        } elseif (strlen($new_pass) < 8) {
            $error = 'New password must be at least 8 characters.';
        } elseif ($new_pass !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $hashed = password_hash($new_pass, PASSWORD_BCRYPT);
            $conn->query("UPDATE users SET password='$hashed' WHERE id=$uid_p");
            $success = 'Password changed successfully!';
        }
    }
}

// ── NOW safe to output HTML ───────────────────────────────────────────────────
// Calculate banner AFTER $user is loaded — phone_verified field now exists
$show_phone_banner = !empty($_SESSION['notify_verify_phone'])
    || (empty($user['phone_verified']) && empty($user['phone']));
if (!empty($_SESSION['notify_verify_phone'])) {
    unset($_SESSION['notify_verify_phone']);
}
 
require_once 'includes/header.php';
 
// ── Phone verification banner (shown only when phone is missing OR unverified) ──
if ($show_phone_banner): ?>
<div id="phoneVerifyBanner" style="background:linear-gradient(135deg,#fffbeb,#fef3c7);border-bottom:2px solid #fcd34d;padding:0">
  <div class="container">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:14px 0;gap:16px;flex-wrap:wrap">
      <div style="display:flex;align-items:center;gap:12px">
        <div style="width:40px;height:40px;background:#f59e0b;border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0">
          <i class="fa-solid fa-mobile-screen-button" style="color:#fff;font-size:1rem"></i>
        </div>
        <div>
          <div style="font-weight:700;font-size:0.92rem;color:#92400e">Verify Your Mobile Number</div>
          <div style="font-size:0.82rem;color:#b45309;margin-top:1px">Add &amp; verify a phone number to enable SMS-based password reset — it takes 30 seconds.</div>
        </div>
      </div>
      <div style="display:flex;align-items:center;gap:10px;flex-shrink:0">
        <a href="<?= SITE_URL ?>/verify-phone.php"
           style="display:inline-flex;align-items:center;gap:7px;background:#f59e0b;color:#fff;padding:9px 20px;border-radius:100px;font-size:0.85rem;font-weight:700;text-decoration:none;transition:background .15s"
           onmouseover="this.style.background='#d97706'" onmouseout="this.style.background='#f59e0b'">
          <i class="fa-solid fa-shield-halved"></i> Verify Now
        </a>
        <button onclick="document.getElementById('phoneVerifyBanner').style.display='none'"
                style="background:none;border:none;cursor:pointer;color:#b45309;font-size:1.2rem;padding:4px;line-height:1;opacity:0.7"
                title="Dismiss">×</button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>
<style>
.profile-3col {
  display: grid;
  grid-template-columns: 1fr 1fr 1.6fr;
  gap: 28px;
  align-items: start;
}
@media (max-width: 1100px) {
  .profile-3col { grid-template-columns: 1fr 1fr; }
  .profile-3col > div:last-child { grid-column: 1 / -1; }
}
@media (max-width: 640px) {
  .profile-3col { grid-template-columns: 1fr; }
  .profile-3col > div:last-child { grid-column: auto; }
}
/* Card titles consistent */
.profile-3col h2 { font-family: var(--font-head); }
/* Scrollbar style for saved posts */
.saved-scroll::-webkit-scrollbar { width: 4px; }
.saved-scroll::-webkit-scrollbar-track { background: transparent; }
.saved-scroll::-webkit-scrollbar-thumb { background: var(--border); border-radius: 4px; }
/* Following section */
.following-grid { display:flex;flex-direction:column;gap:12px;max-height:520px;overflow-y:auto;padding-right:4px }
.following-card { display:flex;gap:14px;align-items:center;padding:14px;border-radius:14px;border:1px solid var(--border);background:var(--cream);transition:all .25s ease }
.following-card:hover { box-shadow:0 4px 16px rgba(0,0,0,.08);transform:translateY(-1px) }
.following-card-avatar { width:52px;height:52px;min-width:52px;border-radius:50%;overflow:hidden;background:var(--pistachio-pale);display:flex;align-items:center;justify-content:center;font-size:1.2rem;font-weight:700;color:var(--pistachio-dark);border:2.5px solid var(--border);flex-shrink:0 }
.following-card-avatar img { width:100%;height:100%;object-fit:cover;border-radius:50%;display:block }
.following-card-info { flex:1;min-width:0 }
.following-card-name { font-size:0.92rem;font-weight:700;color:var(--ink);line-height:1.3;white-space:nowrap;overflow:hidden;text-overflow:ellipsis }
.following-card-meta { font-size:0.78rem;color:var(--ink-muted);margin-top:3px;display:flex;align-items:center;gap:8px;flex-wrap:wrap }
.following-card-bio { font-size:0.78rem;color:var(--ink-faint);margin-top:4px;line-height:1.4;display:-webkit-box;-webkit-line-clamp:1;-webkit-box-orient:vertical;overflow:hidden }
.following-unfollow-btn { display:inline-flex;align-items:center;gap:5px;background:transparent;border:1.5px solid var(--border-dark);color:var(--ink-muted);padding:6px 14px;border-radius:100px;font-size:0.78rem;font-weight:600;cursor:pointer;transition:all .15s;flex-shrink:0;white-space:nowrap }
.following-unfollow-btn:hover { border-color:#e74c3c;color:#e74c3c;background:rgba(231,76,60,.06) }
.following-card.removing { opacity:0;transform:translateX(20px) scale(0.95);max-height:0;margin:0;padding:0;overflow:hidden;border-width:0 }
</style>
<?php
$saved_posts_q = $conn->query("
  SELECT p.*, c.name as cat_name, c.slug as cat_slug
  FROM saved_posts sp
  INNER JOIN posts p ON sp.post_id=p.id
  LEFT JOIN categories c ON p.category_id=c.id
  WHERE sp.user_id=$uid_p
  ORDER BY sp.saved_at DESC LIMIT 100
");
$saved_posts = [];
while ($r = $saved_posts_q->fetch_assoc()) $saved_posts[] = $r;

// Only count comments/saves where the post still exists
$comment_count = $conn->query("SELECT COUNT(*) as c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.user_id=$uid_p")->fetch_assoc()['c'];
$saved_count   = $conn->query("SELECT COUNT(*) as c FROM saved_posts sp INNER JOIN posts p ON sp.post_id=p.id WHERE sp.user_id=$uid_p")->fetch_assoc()['c'];

// Following authors
$conn->query("CREATE TABLE IF NOT EXISTS `author_follows` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `follower_id` INT NOT NULL,
  `following_id` INT NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_follow` (`follower_id`, `following_id`),
  INDEX idx_follower (`follower_id`),
  INDEX idx_following (`following_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$following_q = $conn->query("
  SELECT u.id, u.name, u.username, u.bio, u.profile_image, u.role, af.created_at as followed_at,
         (SELECT COUNT(*) FROM author_follows WHERE following_id=u.id) as follower_count,
         (SELECT COUNT(*) FROM posts WHERE author_id=u.id AND status='published') as post_count
  FROM author_follows af
  INNER JOIN users u ON af.following_id=u.id
  WHERE af.follower_id=$uid_p
  ORDER BY af.created_at DESC
");
$following_list = [];
while ($f = $following_q->fetch_assoc()) $following_list[] = $f;
$following_count = count($following_list);

?>

<div class="profile-header">
  <!-- Cover image banner -->
  <div class="profile-cover-banner" style="<?= !empty($user['cover_image']) ? 'background-image:url(' . UPLOADS_URL . htmlspecialchars($user['cover_image']) . ');background-size:cover;background-position:center' : '' ?>">
  </div>
  <div class="container" style="padding-top:20px">
    <div class="profile-header-inner">
      <div class="profile-avatar-lg">
        <?php if($user['profile_image']): ?>
        <img src="<?= UPLOADS_URL . $user['profile_image'] ?>" alt="" style="width:100%;height:100%;object-fit:cover" />
        <?php else: ?>
        <?= strtoupper(substr($user['name'], 0, 1)) ?>
        <?php endif; ?>
      </div>
      <div>
        <h1 class="profile-name"><?= htmlspecialchars($user['name']) ?></h1>
        <?php if(!empty($user['username'])): ?>
        <div style="font-size:0.88rem;color:var(--pistachio-dark);font-weight:600;margin-bottom:6px">@<?= htmlspecialchars($user['username']) ?></div>
        <?php endif; ?>
        <span class="profile-role"><?= ucfirst($user['role']) ?></span>
        <?php if($user['bio']): ?><p class="profile-bio"><?= nl2br(htmlspecialchars($user['bio'])) ?></p><?php endif; ?>
        <?php if($user['role'] === 'subscriber'):
          $profile_uid = (int)$uid_p;
          $conn->query("CREATE TABLE IF NOT EXISTS creator_applications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, display_name VARCHAR(120), tagline VARCHAR(200), topics TEXT, why_create TEXT, writing_sample TEXT, social_instagram VARCHAR(120), social_twitter VARCHAR(120), social_website VARCHAR(255), status ENUM('pending','approved','rejected') DEFAULT 'pending', admin_note TEXT, applied_at DATETIME DEFAULT CURRENT_TIMESTAMP, reviewed_at DATETIME, UNIQUE KEY unique_user (user_id))");
          $app_status = $conn->query("SELECT status FROM creator_applications WHERE user_id=$profile_uid")->fetch_assoc();
          if ($app_status && $app_status['status'] === 'rejected') {
              $conn->query("DELETE FROM creator_applications WHERE user_id=$profile_uid");
              $app_status = null;
          }
        ?>
        <div style="margin:12px 0 4px">
          <?php if (!$app_status): ?>
          <a href="<?= SITE_URL ?>/become-creator.php"
             style="display:inline-flex;align-items:center;gap:8px;background:linear-gradient(135deg,#2d4a2d,#4a7a4a);color:#fff;padding:8px 20px;border-radius:100px;font-size:0.85rem;font-weight:600;text-decoration:none;transition:transform .2s,box-shadow .2s"
             onmouseover="this.style.transform='translateY(-1px)';this.style.boxShadow='0 6px 20px rgba(45,74,45,0.35)'"
             onmouseout="this.style.transform='';this.style.boxShadow=''">
            ✦ Become a Creator
          </a>
          <?php elseif($app_status['status'] === 'pending'): ?>
          <span style="background:#fff8e1;color:#b45309;padding:6px 16px;border-radius:100px;font-size:0.82rem;font-weight:600">⏳ Application Under Review</span>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="profile-stats">
          <div><div class="profile-stat-num"><?= $saved_count ?></div><div class="profile-stat-lbl">Saved Posts</div></div>
          <div><div class="profile-stat-num"><?= $comment_count ?></div><div class="profile-stat-lbl">Comments</div></div>
          <div><div class="profile-stat-num"><?= $following_count ?></div><div class="profile-stat-lbl">Following</div></div>
          <div><div class="profile-stat-num"><?= date('M Y', strtotime($user['created_at'])) ?></div><div class="profile-stat-lbl">Joined</div></div>
        </div>
      </div>
    </div>
  </div>
</div>

<?php if($success || $error || $username_required_notice): ?>
<div style="background:var(--cream);border-bottom:1px solid var(--border);padding:14px 0">
  <div class="container">
    <?php if($success): ?>
    <div style="display:flex;align-items:center;gap:10px;background:#f0fdf4;border:1.5px solid #86efac;border-radius:10px;padding:13px 18px;color:#166534;font-weight:500">
      <i class="fa-solid fa-circle-check" style="font-size:1.1rem;color:#16a34a;flex-shrink:0"></i>
      <span><?= htmlspecialchars($success) ?></span>
    </div>
    <?php endif; ?>
    <?php if($error): ?>
    <div style="display:flex;align-items:center;gap:10px;background:#fef2f2;border:1.5px solid #fca5a5;border-radius:10px;padding:13px 18px;color:#991b1b;font-weight:500">
      <i class="fa-solid fa-circle-exclamation" style="font-size:1.1rem;color:#dc2626;flex-shrink:0"></i>
      <span><?= htmlspecialchars($error) ?></span>
    </div>
    <?php endif; ?>
    <?php if($username_required_notice): ?>
    <div style="display:flex;align-items:center;gap:10px;background:#fefce8;border:1.5px solid #fde047;border-radius:10px;padding:13px 18px;color:#854d0e">
      <i class="fa-solid fa-triangle-exclamation" style="font-size:1.1rem;color:#ca8a04;flex-shrink:0"></i>
      <div>
        <strong>Username required</strong> — Please set a username in the Edit Profile section below to continue using <?= siteName() ?>.
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<section class="section">
  <div class="container">
    <div class="profile-3col">

      <!-- ── Col 1: Edit Profile ── -->
      <div>
        <div style="background:var(--white);border-radius:var(--radius-md);padding:32px;border:1px solid var(--border)">
          <h2 style="font-size:1.3rem;margin-bottom:24px">Edit Profile</h2>
          <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="update_profile">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <!-- ── Profile Photo ──────────────────────────────── -->
            <div class="form-group">
              <label class="form-label">Profile Photo</label>
              <?php if(!empty($user['profile_image'])): ?>
              <div style="display:flex;align-items:center;gap:14px;margin-bottom:12px;padding:12px;background:var(--cream);border-radius:12px;border:1.5px solid var(--border)">
                <img src="<?= UPLOADS_URL . htmlspecialchars($user['profile_image']) ?>"
                     style="width:56px;height:56px;border-radius:50%;object-fit:cover;flex-shrink:0;border:2px solid var(--white);box-shadow:0 2px 8px rgba(0,0,0,0.1)" alt="Current photo" />
                <div style="flex:1;min-width:0">
                  <div style="font-size:0.82rem;font-weight:600;color:var(--ink);margin-bottom:2px">Current photo</div>
                  <div style="font-size:0.75rem;color:var(--ink-muted)">Upload a new photo below to replace it</div>
                </div>
                <!-- Remove uses formaction — stays inside the main form, no nesting needed -->
                <button type="submit" name="action" value="remove_photo"
                  onclick="return confirm('Remove your profile photo?')"
                  style="display:inline-flex;align-items:center;gap:6px;background:#fff0f0;border:1.5px solid #fca5a5;color:#dc2626;padding:6px 12px;border-radius:8px;font-size:0.8rem;font-weight:600;cursor:pointer;transition:all .15s;flex-shrink:0"
                  onmouseover="this.style.background='#fee2e2'" onmouseout="this.style.background='#fff0f0'">
                  <i class="fa-solid fa-trash-can" style="font-size:0.75rem"></i> Remove
                </button>
              </div>
              <?php endif; ?>
              <input type="file" name="profile_image" accept="image/jpeg,image/png,image/gif,image/webp" id="profilePhotoInput" style="display:none" />
              <label for="profilePhotoInput"
                style="display:inline-flex;align-items:center;gap:8px;padding:8px 18px;border:1.5px dashed var(--border-dark);border-radius:10px;cursor:pointer;font-size:0.85rem;color:var(--ink-muted);transition:all .15s;width:100%;justify-content:center"
                onmouseover="this.style.borderColor='var(--pistachio)';this.style.color='var(--pistachio-dark)'"
                onmouseout="this.style.borderColor='var(--border-dark)';this.style.color='var(--ink-muted)'">
                <i class="fa-solid fa-arrow-up-from-bracket"></i>
                <span id="profilePhotoLabelText"><?= !empty($user['profile_image']) ? 'Upload new photo' : 'Upload photo' ?></span>
              </label>
              <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:6px;text-align:center">JPG, PNG, GIF, WebP — max 2MB</div>
              <div id="profilePhotoPreview" style="display:none;margin-top:10px;text-align:center">
                <img id="profilePhotoThumb" style="width:60px;height:60px;border-radius:50%;object-fit:cover;border:2px solid var(--pistachio)" alt="" />
                <div style="font-size:0.75rem;color:var(--pistachio-dark);margin-top:4px">✓ Ready to upload — click Save Changes below</div>
              </div>
            </div>

            <!-- ── Cover Image ────────────────────────────────── -->
            <div class="form-group">
              <label class="form-label">Profile Cover Image</label>
              <?php if(!empty($user['cover_image'])): ?>
              <div style="margin-bottom:12px;border-radius:12px;overflow:hidden;position:relative;border:1.5px solid var(--border)">
                <img src="<?= UPLOADS_URL . htmlspecialchars($user['cover_image']) ?>"
                     style="width:100%;height:110px;object-fit:cover;display:block" alt="Current cover" />
                <div style="position:absolute;bottom:0;left:0;right:0;background:linear-gradient(transparent,rgba(0,0,0,0.65));padding:8px 12px;display:flex;align-items:center;justify-content:space-between">
                  <span style="color:#fff;font-size:0.75rem;font-weight:600">Current cover</span>
                  <button type="submit" name="action" value="remove_cover"
                    onclick="return confirm('Remove your cover image?')"
                    style="display:inline-flex;align-items:center;gap:5px;background:rgba(220,38,38,0.85);border:none;color:#fff;padding:5px 12px;border-radius:6px;font-size:0.78rem;font-weight:600;cursor:pointer;transition:background .15s"
                    onmouseover="this.style.background='rgba(220,38,38,1)'" onmouseout="this.style.background='rgba(220,38,38,0.85)'">
                    <i class="fa-solid fa-trash-can" style="font-size:0.72rem"></i> Remove
                  </button>
                </div>
              </div>
              <?php endif; ?>
              <input type="file" name="cover_image" accept="image/jpeg,image/png,image/webp" id="coverImageInput" style="display:none" />
              <label for="coverImageInput"
                style="display:inline-flex;align-items:center;gap:8px;padding:8px 18px;border:1.5px dashed var(--border-dark);border-radius:10px;cursor:pointer;font-size:0.85rem;color:var(--ink-muted);transition:all .15s;width:100%;justify-content:center"
                onmouseover="this.style.borderColor='var(--pistachio)';this.style.color='var(--pistachio-dark)'"
                onmouseout="this.style.borderColor='var(--border-dark)';this.style.color='var(--ink-muted)'">
                <i class="fa-solid fa-arrow-up-from-bracket"></i>
                <span id="coverImageLabelText"><?= !empty($user['cover_image']) ? 'Upload new cover' : 'Upload cover image' ?></span>
              </label>
              <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:6px;text-align:center">JPG, PNG, WebP — max 4MB · Recommended: 1200×300px</div>
              <div id="coverImagePreview" style="display:none;margin-top:10px;border-radius:8px;overflow:hidden">
                <img id="coverImageThumb" style="width:100%;height:70px;object-fit:cover;display:block;border:1.5px solid var(--pistachio);border-radius:8px" alt="" />
                <div style="font-size:0.75rem;color:var(--pistachio-dark);margin-top:4px;text-align:center">✓ Ready to upload — click Save Changes below</div>
              </div>
            </div>

            <script>
            document.getElementById('profilePhotoInput').addEventListener('change', function() {
              var f = this.files[0]; if (!f) return;
              document.getElementById('profilePhotoLabelText').textContent = f.name.length > 24 ? f.name.slice(0,24)+'…' : f.name;
              var r = new FileReader();
              r.onload = function(e) {
                document.getElementById('profilePhotoThumb').src = e.target.result;
                document.getElementById('profilePhotoPreview').style.display = 'block';
              };
              r.readAsDataURL(f);
            });
            document.getElementById('coverImageInput').addEventListener('change', function() {
              var f = this.files[0]; if (!f) return;
              document.getElementById('coverImageLabelText').textContent = f.name.length > 24 ? f.name.slice(0,24)+'…' : f.name;
              var r = new FileReader();
              r.onload = function(e) {
                document.getElementById('coverImageThumb').src = e.target.result;
                document.getElementById('coverImagePreview').style.display = 'block';
              }
              ;
              r.readAsDataURL(f);
            });
            </script>
            <div class="form-group">
              <label class="form-label">Full Name</label>
              <input type="text" name="name" class="form-input" value="<?= htmlspecialchars($user['name']) ?>" required />
            </div>
            <div class="form-group">
              <label class="form-label" style="display:flex;align-items:center;justify-content:space-between">
                <span>Email</span>
                <?php if (!empty($user['is_verified'])): ?>
                <span style="display:inline-flex;align-items:center;gap:5px;background:#dcfce7;color:#166534;padding:3px 10px;border-radius:100px;font-size:0.72rem;font-weight:700;letter-spacing:0.04em">
                  <i class="fa-solid fa-circle-check" style="font-size:0.7rem"></i> VERIFIED
                </span>
                <?php else: ?>
                <span style="display:inline-flex;align-items:center;gap:5px;background:#fef9c3;color:#854d0e;padding:3px 10px;border-radius:100px;font-size:0.72rem;font-weight:700;letter-spacing:0.04em">
                  <i class="fa-solid fa-triangle-exclamation" style="font-size:0.7rem"></i> UNVERIFIED
                </span>
                <?php endif; ?>
              </label>
              <div style="position:relative">
                <input type="email" class="form-input" value="<?= htmlspecialchars($user['email']) ?>"
                       disabled style="background:var(--cream);padding-right:44px" />
                <?php if (!empty($user['is_verified'])): ?>
                <span style="position:absolute;right:14px;top:50%;transform:translateY(-50%);color:#16a34a;font-size:1rem" title="Email verified">
                  <i class="fa-solid fa-circle-check"></i>
                </span>
                <?php else: ?>
                <span style="position:absolute;right:14px;top:50%;transform:translateY(-50%);color:#ca8a04;font-size:1rem" title="Email not verified">
                  <i class="fa-solid fa-triangle-exclamation"></i>
                </span>
                <?php endif; ?>
              </div>
              <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:5px">
                Email cannot be changed.
                <?php if (empty($user['is_verified'])): ?>
                <a href="<?= SITE_URL ?>/verify-email-pending.php" style="color:#d97706;font-weight:600">Resend verification email →</a>
                <?php endif; ?>
              </div>
            </div>
            <div class="form-group">
              <label class="form-label" style="display:flex;align-items:center;justify-content:space-between">
                <span>Mobile Number <span style="color:#e53935;font-size:0.85rem">*</span></span>
                <?php if (!empty($user['phone_verified'])): ?>
                <span style="display:inline-flex;align-items:center;gap:5px;background:#dcfce7;color:#166534;padding:3px 10px;border-radius:100px;font-size:0.72rem;font-weight:700;letter-spacing:0.04em">
                  <i class="fa-solid fa-circle-check" style="font-size:0.7rem"></i> VERIFIED
                </span>
                <?php elseif (!empty($user['phone'])): ?>
                <span style="display:inline-flex;align-items:center;gap:5px;background:#fef9c3;color:#854d0e;padding:3px 10px;border-radius:100px;font-size:0.72rem;font-weight:700;letter-spacing:0.04em">
                  <i class="fa-solid fa-triangle-exclamation" style="font-size:0.7rem"></i> UNVERIFIED
                </span>
                <?php else: ?>
                <span style="display:inline-flex;align-items:center;gap:5px;background:#fef2f2;color:#991b1b;padding:3px 10px;border-radius:100px;font-size:0.72rem;font-weight:700;letter-spacing:0.04em">
                  <i class="fa-solid fa-circle-xmark" style="font-size:0.7rem"></i> NOT ADDED
                </span>
                <?php endif; ?>
              </label>
              <?php
                $stored_phone = $user['phone'] ?? '';
                $profile_dial_code = '+91'; $profile_dial_flag = '🇮🇳'; $profile_local = '';
                if ($stored_phone !== '') {
                  $known_codes = ['+971'=>['🇦🇪','AE'],'+966'=>['🇸🇦','SA'],'+880'=>['🇧🇩','BD'],'+977'=>['🇳🇵','NP'],'+960'=>['🇲🇻','MV'],'+961'=>['🇱🇧','LB'],'+962'=>['🇯🇴','JO'],'+963'=>['🇸🇾','SY'],'+964'=>['🇮🇶','IQ'],'+965'=>['🇰🇼','KW'],'+968'=>['🇴🇲','OM'],'+972'=>['🇮🇱','IL'],'+973'=>['🇧🇭','BH'],'+974'=>['🇶🇦','QA'],'+92'=>['🇵🇰','PK'],'+91'=>['🇮🇳','IN'],'+90'=>['🇹🇷','TR'],'+86'=>['🇨🇳','CN'],'+84'=>['🇻🇳','VN'],'+82'=>['🇰🇷','KR'],'+81'=>['🇯🇵','JP'],'+66'=>['🇹🇭','TH'],'+65'=>['🇸🇬','SG'],'+63'=>['🇵🇭','PH'],'+62'=>['🇮🇩','ID'],'+61'=>['🇦🇺','AU'],'+60'=>['🇲🇾','MY'],'+55'=>['🇧🇷','BR'],'+54'=>['🇦🇷','AR'],'+52'=>['🇲🇽','MX'],'+49'=>['🇩🇪','DE'],'+48'=>['🇵🇱','PL'],'+47'=>['🇳🇴','NO'],'+46'=>['🇸🇪','SE'],'+45'=>['🇩🇰','DK'],'+44'=>['🇬🇧','GB'],'+43'=>['🇦🇹','AT'],'+41'=>['🇨🇭','CH'],'+40'=>['🇷🇴','RO'],'+39'=>['🇮🇹','IT'],'+36'=>['🇭🇺','HU'],'+34'=>['🇪🇸','ES'],'+33'=>['🇫🇷','FR'],'+32'=>['🇧🇪','BE'],'+31'=>['🇳🇱','NL'],'+30'=>['🇬🇷','GR'],'+27'=>['🇿🇦','ZA'],'+20'=>['🇪🇬','EG'],'+7'=>['🇷🇺','RU'],'+1'=>['🇺🇸','US']];
                  foreach ($known_codes as $code => $info) {
                    if (strpos($stored_phone, $code) === 0) {
                      $profile_dial_code = $code; $profile_dial_flag = $info[0];
                      $profile_local = substr($stored_phone, strlen($code)); break;
                    }
                  }
                  if ($profile_local === '') $profile_local = $stored_phone;
                }
              ?>
              <div class="phone-cc-wrap" id="phoneCCWrap">
                <div class="cc-selector" id="ccSelector">
                  <button type="button" class="cc-trigger" id="ccTrigger" onclick="toggleCCPanel()">
                    <span class="cc-flag-display" id="ccFlagDisplay"><?= $profile_dial_flag ?></span>
                    <span class="cc-code-display" id="ccCodeDisplay"><?= $profile_dial_code ?></span>
                    <i class="fa-solid fa-chevron-down cc-arrow" id="ccArrow"></i>
                  </button>
                  <div class="cc-panel" id="ccPanel">
                    <div class="cc-search-wrap">
                      <i class="fa-solid fa-magnifying-glass"></i>
                      <input type="text" class="cc-search-input" id="ccSearchInput" placeholder="Search country or code…" oninput="filterCCList(this.value)" autocomplete="off">
                    </div>
                    <ul class="cc-country-list" id="ccCountryList"></ul>
                  </div>
                </div>
                <input type="hidden" id="ccDialCode" value="<?= $profile_dial_code ?>">
                <input type="tel" class="form-input cc-number-input" id="ccNumberInput"
                  placeholder="Enter 10-digit mobile number"
                  value="<?= htmlspecialchars($profile_local) ?>"
                  inputmode="numeric"
                  maxlength="10"
                  pattern="[0-9]{10}"
                  autocomplete="tel-national"
                  oninput="this.value = this.value.replace(/[^0-9]/g, '').slice(0,10)">
                <input type="hidden" name="phone" id="ccPhoneFull">
              </div>
              <div style="font-size:0.8rem;color:var(--ink-muted);margin-top:6px">
                Required for SMS OTP password reset.
                <?php if (!empty($user['phone_verified'])): ?>
                <span style="color:var(--pistachio-dark);font-weight:600">✓ Verified</span>
                <?php else: ?>
                <span style="color:#e65100;font-weight:600">⚠ Not verified — <a href="<?= SITE_URL ?>/verify-phone.php" style="color:#e65100">Verify now</a></span>
                <?php endif; ?>
                — Changing your number will require re-verification via OTP.
              </div>
            </div>
            <div class="form-group">
              <label class="form-label">Username
                <?php if(empty($user['username'])): ?>
                <span style="color:#e53e3e">*</span>
                <span style="font-size:0.78rem;font-weight:400;color:#92400e"> — required</span>
                <?php else: ?>
                <span style="font-size:0.78rem;font-weight:400;color:var(--ink-muted)"> — unique</span>
                <?php endif; ?>
              </label>
              <div style="position:relative">
                <span style="position:absolute;left:13px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.9rem;pointer-events:none">@</span>
                <input type="text" name="username" id="prof_username" class="form-input"
                       placeholder="johnsmith" maxlength="30"
                       <?= empty($user['username']) ? 'required' : '' ?>
                       style="padding-left:30px<?= empty($user['username']) ? ';border-color:#f59e0b;box-shadow:0 0 0 3px rgba(245,158,11,0.12)' : '' ?>"
                       value="<?= htmlspecialchars($user['username'] ?? '') ?>" />
              </div>
              <div class="field-hint" id="prof_hint_username" style="font-size:0.78rem;margin-top:5px;min-height:16px">
                <?php if (!empty($user['username'])): ?>
                <span style="color:var(--pistachio-dark)">✓ Current: @<?= htmlspecialchars($user['username']) ?></span>
                <?php else: ?>
                <span style="color:#92400e;font-weight:600">⚠ Please set a username to access all features.</span>
                <?php endif; ?>
              </div>
            </div>
            <div class="form-group">
              <label class="form-label">Bio</label>
              <textarea name="bio" class="form-textarea" rows="4" placeholder="Tell readers about yourself..."><?= htmlspecialchars($user['bio'] ?? '') ?></textarea>
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%">Save Changes</button>
          </form>
          <script>
          (function() {
            var uInput    = document.getElementById('prof_username');
            var uHint     = document.getElementById('prof_hint_username');
            var mustSet   = <?= empty($user['username']) ? 'true' : 'false' ?>; // required if no username yet
            if (!uInput || !uHint) return;

            function validate() {
              var v = uInput.value.trim().toLowerCase();
              uInput.value = v;

              if (!v) {
                if (mustSet) {
                  uHint.innerHTML = '<span style="color:#e53e3e">Username is required. Please choose one.</span>';
                  uInput.style.borderColor = '#e53e3e'; uInput.style.boxShadow = '0 0 0 3px rgba(229,62,62,0.12)';
                } else {
                  uHint.innerHTML = '<span style="color:var(--ink-muted)">Leave blank to keep your current username.</span>';
                  uInput.style.borderColor = ''; uInput.style.boxShadow = '';
                }
                return;
              }
              if (v.length < 3) {
                uHint.innerHTML = '<span style="color:#e53e3e">Username must be at least 3 characters.</span>';
                uInput.style.borderColor = '#e53e3e'; uInput.style.boxShadow = '0 0 0 3px rgba(229,62,62,0.12)';
              } else if (!/^[a-z][a-z]*[0-9!@#$%^&*_.\-]*$/.test(v)) {
                var msg = !/^[a-z]/.test(v)
                  ? 'Must start with a lowercase letter (a–z).'
                  : 'After letters, only numbers or special characters allowed.';
                uHint.innerHTML = '<span style="color:#e53e3e">' + msg + '</span>';
                uInput.style.borderColor = '#e53e3e'; uInput.style.boxShadow = '0 0 0 3px rgba(229,62,62,0.12)';
              } else {
                uHint.innerHTML = '<span style="color:#16a34a">✓ @' + v + ' — format valid</span>';
                uInput.style.borderColor = '#16a34a'; uInput.style.boxShadow = '0 0 0 3px rgba(22,163,74,0.12)';
              }
            }
            uInput.addEventListener('input', validate);
            uInput.addEventListener('blur', validate);

            // Auto-scroll to username field if required and empty
            if (mustSet && !uInput.value.trim()) {
              setTimeout(function() {
                uInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                uInput.focus();
              }, 400);
            }
          })();
          </script>
        </div>
      </div>

      <!-- ── Col 2: Change Password ── -->
      <div>
        <div style="background:var(--white);border-radius:var(--radius-md);padding:32px;border:1px solid var(--border)">
          <h2 style="font-size:1.3rem;margin-bottom:24px">Change Password</h2>
          <form method="POST">
            <input type="hidden" name="action" value="change_password">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <div class="form-group">
              <label class="form-label">Current Password</label>
              <input type="password" name="current_password" class="form-input" required />
            </div>
            <div class="form-group">
              <label class="form-label">New Password</label>
              <input type="password" name="new_password" class="form-input" required placeholder="Min. 8 chars" />
            </div>
            <div class="form-group">
              <label class="form-label">Confirm New Password</label>
              <input type="password" name="confirm_password" class="form-input" required />
            </div>
            <button type="submit" class="btn btn-secondary" style="width:100%">Update Password</button>
          </form>
        </div>
      </div>

      <!-- ── Col 3: Saved Posts + Settings ── -->
      <div>

        <!-- Saved Posts -->
        <div style="background:var(--white);border-radius:var(--radius-md);padding:32px;border:1px solid var(--border);margin-bottom:24px">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:24px">
            <h2 style="font-size:1.3rem;margin:0">🔖 Saved Posts</h2>
            <span style="background:var(--cream);color:var(--ink-muted);font-size:0.8rem;font-weight:600;padding:4px 12px;border-radius:100px;border:1px solid var(--border)"><?= $saved_count ?> posts</span>
          </div>
          <?php if (!empty($saved_posts)): ?>
          <div class="saved-scroll" style="display:flex;flex-direction:column;gap:14px;max-height:520px;overflow-y:auto;padding-right:4px">
            <?php foreach ($saved_posts as $sp): ?>
            <a href="<?= SITE_URL ?>/post.php?slug=<?= $sp['slug'] ?>" style="display:flex;gap:14px;align-items:flex-start;padding:14px;border-radius:12px;border:1px solid var(--border);background:var(--cream);text-decoration:none;transition:box-shadow .18s,transform .12s" onmouseover="this.style.boxShadow='0 4px 16px rgba(0,0,0,.08)';this.style.transform='translateY(-1px)'" onmouseout="this.style.boxShadow='none';this.style.transform='none'">
              <div style="width:72px;height:56px;border-radius:8px;background:var(--pistachio-pale,#eaf4e5);flex-shrink:0;overflow:hidden;display:flex;align-items:center;justify-content:center;font-size:1.4rem">
                <?php if ($sp['featured_image']): ?>
                <img src="<?= UPLOADS_URL . $sp['featured_image'] ?>" style="width:100%;height:100%;object-fit:cover">
                <?php else: ?>📄<?php endif; ?>
              </div>
              <div style="flex:1;min-width:0">
                <?php if ($sp['cat_name']): ?>
                <div style="font-size:0.7rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#87ae73;margin-bottom:4px"><?= htmlspecialchars($sp['cat_name']) ?></div>
                <?php endif; ?>
                <div style="font-size:0.88rem;font-weight:600;color:var(--ink);line-height:1.4;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical"><?= htmlspecialchars($sp['title']) ?></div>
                <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:5px"><?= readingTime($sp['content']) ?></div>
              </div>
            </a>
            <?php endforeach; ?>
          </div>
          <?php else: ?>
          <div style="text-align:center;padding:40px 20px;background:var(--cream);border-radius:12px;border:1px dashed var(--border)">
            <div style="font-size:2.5rem;margin-bottom:12px">🔖</div>
            <div style="font-weight:600;color:var(--ink);margin-bottom:6px">No saved posts yet</div>
            <div style="font-size:0.85rem;color:var(--ink-muted);margin-bottom:16px">Save articles to read them later.</div>
            <a href="<?= SITE_URL ?>/blog.php" class="btn btn-primary btn-sm">Browse Articles</a>
          </div>
          <?php endif; ?>
        </div>

        <!-- Following Authors -->
        <div style="background:var(--white);border-radius:var(--radius-md);padding:32px;border:1px solid var(--border);margin-bottom:24px">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:24px">
            <h2 style="font-size:1.3rem;margin:0">👥 Following</h2>
            <span style="background:var(--cream);color:var(--ink-muted);font-size:0.8rem;font-weight:600;padding:4px 12px;border-radius:100px;border:1px solid var(--border)" id="followingCountBadge"><?= $following_count ?> author<?= $following_count !== 1 ? 's' : '' ?></span>
          </div>
          <?php if (!empty($following_list)): ?>
          <div class="following-grid saved-scroll" id="followingGrid">
            <?php foreach ($following_list as $fa): ?>
            <div class="following-card" id="follow-card-<?= $fa['id'] ?>">
              <a href="<?= SITE_URL ?>/author.php?id=<?= $fa['id'] ?>" class="following-card-avatar" style="text-decoration:none">
                <?php if ($fa['profile_image']): ?>
                <img src="<?= UPLOADS_URL . htmlspecialchars($fa['profile_image']) ?>" alt="" />
                <?php else: ?>
                <?= strtoupper(substr($fa['name'], 0, 1)) ?>
                <?php endif; ?>
              </a>
              <div class="following-card-info">
                <a href="<?= SITE_URL ?>/author.php?id=<?= $fa['id'] ?>" style="text-decoration:none">
                  <div class="following-card-name"><?= htmlspecialchars($fa['name']) ?></div>
                </a>
                <?php if (!empty($fa['username'])): ?>
                <div style="font-size:0.78rem;color:var(--pistachio-dark);font-weight:600;margin-top:1px">@<?= htmlspecialchars($fa['username']) ?></div>
                <?php endif; ?>
                <div class="following-card-meta">
                  <span>📝 <?= $fa['post_count'] ?> post<?= $fa['post_count'] != 1 ? 's' : '' ?></span>
                  <span>·</span>
                  <span>👥 <?= $fa['follower_count'] ?> follower<?= $fa['follower_count'] != 1 ? 's' : '' ?></span>
                </div>
                <?php if (!empty($fa['bio'])): ?>
                <div class="following-card-bio"><?= htmlspecialchars(mb_substr($fa['bio'], 0, 80)) ?></div>
                <?php endif; ?>
              </div>
              <button class="following-unfollow-btn" data-author-id="<?= $fa['id'] ?>" title="Unfollow <?= htmlspecialchars($fa['name']) ?>">
                <i class="fa-solid fa-user-check" style="font-size:0.7rem"></i>
                Following
              </button>
            </div>
            <?php endforeach; ?>
          </div>
          <?php else: ?>
          <div style="text-align:center;padding:40px 20px;background:var(--cream);border-radius:12px;border:1px dashed var(--border)">
            <div style="font-size:2.5rem;margin-bottom:12px">👥</div>
            <div style="font-weight:600;color:var(--ink);margin-bottom:6px">Not following anyone yet</div>
            <div style="font-size:0.85rem;color:var(--ink-muted);margin-bottom:16px;line-height:1.5">Follow your favourite authors to stay updated with their latest posts.</div>
            <a href="<?= SITE_URL ?>/blog.php" class="btn btn-primary btn-sm">Discover Authors</a>
          </div>
          <?php endif; ?>
        </div>

        <!-- Appearance — only for subscribers -->
        <?php if ($user['role'] === 'subscriber'): ?>
        <div style="background:var(--white);border-radius:var(--radius-md);padding:28px;border:1px solid var(--border);margin-bottom:24px">
          <h2 style="font-size:1.1rem;margin-bottom:20px">🎨 Appearance</h2>
          <div style="display:flex;align-items:center;justify-content:space-between;padding:14px 18px;background:var(--cream);border-radius:10px;border:1px solid var(--border)">
            <div>
              <div style="font-weight:600;font-size:0.92rem;color:var(--ink);margin-bottom:2px">Dark Mode</div>
              <div style="font-size:0.8rem;color:var(--ink-muted)">Switch between light and dark theme</div>
            </div>
            <button class="dark-mode-toggle" id="profileDarkToggle" aria-label="Toggle dark mode" aria-pressed="false" style="margin:0;flex-shrink:0">
              <div class="dm-track"><span class="dm-sun">☀️</span><span class="dm-moon">🌙</span></div>
              <span class="dm-knob"></span>
            </button>
          </div>
        </div>
        <?php endif; ?>

        <!-- Danger Zone -->
        <div style="background:var(--white);border-radius:var(--radius-md);padding:28px;border:1.5px solid #fecaca">
          <h3 style="font-size:1rem;color:#c62828;margin-bottom:8px">⚠️ Danger Zone</h3>
          <p style="font-size:0.85rem;color:var(--ink-muted);margin-bottom:16px">Once you logout, you'll need to sign in again to access your account.</p>
          <a href="<?= SITE_URL ?>/logout.php" class="btn btn-danger btn-sm"><i class="fa-solid fa-sign-out-alt"></i> Logout</a>
        </div>

      </div><!-- end col 3 -->

    </div><!-- end 3col grid -->
  </div>
</section>
<script>
document.getElementById('ccNumberInput').addEventListener('input', function() {
  let val = this.value.replace(/\D/g, '');
  if (val.length > 10) val = val.slice(0, 10);
  this.value = val;

  if (val.length > 0 && val.length < 10) {
    this.style.borderColor = '#e53e3e';
  } else {
    this.style.borderColor = '';
  }
});
</script>
<?php require_once 'includes/footer.php'; ?>
<style>
.phone-cc-wrap{display:flex;gap:0;align-items:stretch;border:1.5px solid var(--border-dark,#d1d5db);border-radius:10px;overflow:visible;background:var(--white,#fff);transition:border-color .15s,box-shadow .15s;position:relative}
.phone-cc-wrap:focus-within{border-color:var(--pistachio,#87ae73);box-shadow:0 0 0 3px rgba(135,174,115,.18)}
.cc-selector{position:relative;flex-shrink:0}
.cc-trigger{display:flex;align-items:center;gap:6px;padding:0 10px 0 12px;height:100%;background:var(--cream,#f8f7f4);border:none;border-right:1.5px solid var(--border-dark,#d1d5db);border-radius:8px 0 0 8px;cursor:pointer;font-size:.88rem;font-weight:600;color:var(--ink,#1a1a1a);min-width:82px;white-space:nowrap;transition:background .15s}
.cc-trigger:hover{background:var(--pistachio-pale,#eaf4e5)}
.cc-flag-display{font-size:1.15rem;line-height:1}
.cc-code-display{font-size:.82rem;font-weight:700;color:var(--ink,#1a1a1a);letter-spacing:.01em}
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
</style>
<script>
(function(){
const COUNTRIES = [
  {f:'🇮🇳',n:'India',c:'+91',top:true},{f:'🇺🇸',n:'United States',c:'+1',top:true},
  {f:'🇬🇧',n:'United Kingdom',c:'+44',top:true},{f:'🇦🇪',n:'UAE',c:'+971',top:true},
  {f:'🇸🇦',n:'Saudi Arabia',c:'+966',top:true},{f:'🇵🇰',n:'Pakistan',c:'+92',top:true},
  {f:'🇧🇩',n:'Bangladesh',c:'+880',top:true},{f:'🇨🇦',n:'Canada',c:'+1',top:true},
  {f:'🇦🇺',n:'Australia',c:'+61',top:true},{f:'🇸🇬',n:'Singapore',c:'+65',top:true},
  {f:'🇦🇫',n:'Afghanistan',c:'+93'},{f:'🇦🇱',n:'Albania',c:'+355'},{f:'🇩🇿',n:'Algeria',c:'+213'},
  {f:'🇦🇷',n:'Argentina',c:'+54'},{f:'🇦🇲',n:'Armenia',c:'+374'},{f:'🇦🇹',n:'Austria',c:'+43'},
  {f:'🇦🇿',n:'Azerbaijan',c:'+994'},{f:'🇧🇭',n:'Bahrain',c:'+973'},{f:'🇧🇾',n:'Belarus',c:'+375'},
  {f:'🇧🇪',n:'Belgium',c:'+32'},{f:'🇧🇹',n:'Bhutan',c:'+975'},{f:'🇧🇦',n:'Bosnia',c:'+387'},
  {f:'🇧🇷',n:'Brazil',c:'+55'},{f:'🇧🇬',n:'Bulgaria',c:'+359'},{f:'🇨🇱',n:'Chile',c:'+56'},
  {f:'🇨🇳',n:'China',c:'+86'},{f:'🇨🇴',n:'Colombia',c:'+57'},{f:'🇭🇷',n:'Croatia',c:'+385'},
  {f:'🇨🇺',n:'Cuba',c:'+53'},{f:'🇨🇾',n:'Cyprus',c:'+357'},{f:'🇨🇿',n:'Czech Republic',c:'+420'},
  {f:'🇩🇰',n:'Denmark',c:'+45'},{f:'🇪🇬',n:'Egypt',c:'+20'},{f:'🇪🇪',n:'Estonia',c:'+372'},
  {f:'🇫🇮',n:'Finland',c:'+358'},{f:'🇫🇷',n:'France',c:'+33'},{f:'🇬🇪',n:'Georgia',c:'+995'},
  {f:'🇩🇪',n:'Germany',c:'+49'},{f:'🇬🇭',n:'Ghana',c:'+233'},{f:'🇬🇷',n:'Greece',c:'+30'},
  {f:'🇭🇰',n:'Hong Kong',c:'+852'},{f:'🇭🇺',n:'Hungary',c:'+36'},{f:'🇮🇸',n:'Iceland',c:'+354'},
  {f:'🇮🇩',n:'Indonesia',c:'+62'},{f:'🇮🇷',n:'Iran',c:'+98'},{f:'🇮🇶',n:'Iraq',c:'+964'},
  {f:'🇮🇪',n:'Ireland',c:'+353'},{f:'🇮🇱',n:'Israel',c:'+972'},{f:'🇮🇹',n:'Italy',c:'+39'},
  {f:'🇯🇵',n:'Japan',c:'+81'},{f:'🇯🇴',n:'Jordan',c:'+962'},{f:'🇰🇿',n:'Kazakhstan',c:'+7'},
  {f:'🇰🇪',n:'Kenya',c:'+254'},{f:'🇰🇼',n:'Kuwait',c:'+965'},{f:'🇱🇧',n:'Lebanon',c:'+961'},
  {f:'🇲🇾',n:'Malaysia',c:'+60'},{f:'🇲🇻',n:'Maldives',c:'+960'},{f:'🇲🇦',n:'Morocco',c:'+212'},
  {f:'🇲🇽',n:'Mexico',c:'+52'},{f:'🇲🇳',n:'Mongolia',c:'+976'},{f:'🇲🇲',n:'Myanmar',c:'+95'},
  {f:'🇳🇵',n:'Nepal',c:'+977'},{f:'🇳🇱',n:'Netherlands',c:'+31'},{f:'🇳🇿',n:'New Zealand',c:'+64'},
  {f:'🇳🇬',n:'Nigeria',c:'+234'},{f:'🇳🇴',n:'Norway',c:'+47'},{f:'🇴🇲',n:'Oman',c:'+968'},
  {f:'🇵🇭',n:'Philippines',c:'+63'},{f:'🇵🇱',n:'Poland',c:'+48'},{f:'🇵🇹',n:'Portugal',c:'+351'},
  {f:'🇶🇦',n:'Qatar',c:'+974'},{f:'🇷🇴',n:'Romania',c:'+40'},{f:'🇷🇺',n:'Russia',c:'+7'},
  {f:'🇷🇸',n:'Serbia',c:'+381'},{f:'🇸🇰',n:'Slovakia',c:'+421'},{f:'🇸🇮',n:'Slovenia',c:'+386'},
  {f:'🇿🇦',n:'South Africa',c:'+27'},{f:'🇰🇷',n:'South Korea',c:'+82'},{f:'🇪🇸',n:'Spain',c:'+34'},
  {f:'🇱🇰',n:'Sri Lanka',c:'+94'},{f:'🇸🇩',n:'Sudan',c:'+249'},{f:'🇸🇪',n:'Sweden',c:'+46'},
  {f:'🇨🇭',n:'Switzerland',c:'+41'},{f:'🇸🇾',n:'Syria',c:'+963'},{f:'🇹🇼',n:'Taiwan',c:'+886'},
  {f:'🇹🇿',n:'Tanzania',c:'+255'},{f:'🇹🇭',n:'Thailand',c:'+66'},{f:'🇹🇳',n:'Tunisia',c:'+216'},
  {f:'🇹🇷',n:'Turkey',c:'+90'},{f:'🇺🇦',n:'Ukraine',c:'+380'},{f:'🇺🇬',n:'Uganda',c:'+256'},
  {f:'🇺🇾',n:'Uruguay',c:'+598'},{f:'🇺🇿',n:'Uzbekistan',c:'+998'},{f:'🇻🇳',n:'Vietnam',c:'+84'},
  {f:'🇾🇪',n:'Yemen',c:'+967'},{f:'🇿🇲',n:'Zambia',c:'+260'},{f:'🇿🇼',n:'Zimbabwe',c:'+263'}
];

let selectedCode = document.getElementById('ccDialCode').value || '+91';
let panelOpen = false;

function buildList(filter) {
  const ul = document.getElementById('ccCountryList');
  ul.innerHTML = '';
  const q = (filter||'').toLowerCase().trim();
  const top = COUNTRIES.filter(c=>c.top);
  const rest = COUNTRIES.filter(c=>!c.top).sort((a,b)=>a.n.localeCompare(b.n));
  function match(c){ return !q || c.n.toLowerCase().includes(q) || c.c.includes(q); }
  function makeItem(c){
    const li = document.createElement('li');
    if (c.c === selectedCode) li.classList.add('selected');
    li.innerHTML = '<span class="li-flag">'+c.f+'</span><span class="li-name">'+c.n+'</span><span class="li-code">'+c.c+'</span>';
    li.onclick = function(){ selectCode(c.c, c.f); };
    return li;
  }
  if (!q) {
    const d1=document.createElement('li');d1.className='cc-divider';d1.textContent='Popular';ul.appendChild(d1);
    top.forEach(c=>ul.appendChild(makeItem(c)));
    const d2=document.createElement('li');d2.className='cc-divider';d2.textContent='All Countries';ul.appendChild(d2);
    rest.forEach(c=>ul.appendChild(makeItem(c)));
  } else {
    const all=[...top,...rest].filter(match);
    if(!all.length){const li=document.createElement('li');li.style.cssText='color:var(--ink-muted);font-style:italic;pointer-events:none';li.textContent='No results';ul.appendChild(li);}
    else all.forEach(c=>ul.appendChild(makeItem(c)));
  }
}

function selectCode(code, flag) {
  selectedCode = code;
  document.getElementById('ccDialCode').value = code;
  document.getElementById('ccFlagDisplay').textContent = flag;
  document.getElementById('ccCodeDisplay').textContent = code;
  closePanel();
  document.getElementById('ccNumberInput').focus();
  updateFull();
}

function updateFull() {
  const num = document.getElementById('ccNumberInput').value.replace(/\s/g,'');
  document.getElementById('ccPhoneFull').value = num ? selectedCode + num : '';
}

window.toggleCCPanel = function() {
  panelOpen = !panelOpen;
  document.getElementById('ccPanel').classList.toggle('open', panelOpen);
  document.getElementById('ccArrow').classList.toggle('open', panelOpen);
  if (panelOpen) { buildList(''); setTimeout(()=>document.getElementById('ccSearchInput').focus(),60); }
};
window.filterCCList = function(v){ buildList(v); };
function closePanel(){ panelOpen=false; document.getElementById('ccPanel').classList.remove('open'); document.getElementById('ccArrow').classList.remove('open'); }

document.addEventListener('click', function(e){
  if (!document.getElementById('phoneCCWrap').contains(e.target)) closePanel();
});

document.getElementById('ccNumberInput').addEventListener('input', updateFull);
document.querySelector('form[enctype]').addEventListener('submit', function(){ updateFull(); });
updateFull();
buildList('');
})();

// ── Profile dark mode toggle (subscriber only) ────────────────────────────────
(function () {
  var btn = document.getElementById('profileDarkToggle');
  if (!btn) return;
  var KEY = window.BLOGSITE_THEME_KEY || ('blogsite-theme-' + '<?= (int)$uid_p ?>');
  var html = document.documentElement;
  function isDark() { return html.getAttribute('data-theme') === 'dark'; }
  function syncBtn() { btn.setAttribute('aria-pressed', isDark() ? 'true' : 'false'); }
  syncBtn();
  btn.addEventListener('click', function () {
    if (isDark()) { html.removeAttribute('data-theme'); localStorage.setItem(KEY, 'light'); }
    else { html.setAttribute('data-theme', 'dark'); localStorage.setItem(KEY, 'dark'); }
    syncBtn();
  });
})();

// ── Following section: Unfollow handler ──────────────────────────────────────
(function() {
  document.querySelectorAll('.following-unfollow-btn').forEach(function(btn) {
    btn.addEventListener('click', async function() {
      var authorId = btn.dataset.authorId;
      var card = document.getElementById('follow-card-' + authorId);
      var name = card ? card.querySelector('.following-card-name')?.textContent || 'this author' : 'this author';

      if (!confirm('Unfollow ' + name + '?')) return;

      btn.disabled = true;
      btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" style="font-size:0.7rem"></i> Unfollowing…';

      try {
        var fd = new FormData();
        fd.append('action', 'toggle_follow');
        fd.append('author_id', authorId);
        var res = await fetch('<?= SITE_URL ?>/author.php?id=' + authorId, { method: 'POST', body: fd });
        var data = await res.json();

        if (card) {
          card.style.maxHeight = card.offsetHeight + 'px';
          card.classList.add('removing');
          setTimeout(function() { card.remove(); updateFollowingCount(); }, 350);
        }
      } catch (e) {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-user-check" style="font-size:0.7rem"></i> Following';
      }
    });
  });

  function updateFollowingCount() {
    var grid = document.getElementById('followingGrid');
    var remaining = grid ? grid.querySelectorAll('.following-card:not(.removing)').length : 0;
    var badge = document.getElementById('followingCountBadge');
    if (badge) badge.textContent = remaining + ' author' + (remaining !== 1 ? 's' : '');
    // Update header stat
    document.querySelectorAll('.profile-stat-lbl').forEach(function(lbl) {
      if (lbl.textContent.trim() === 'Following') {
        var numEl = lbl.previousElementSibling;
        if (numEl) numEl.textContent = remaining;
      }
    });
    // Show empty state if no more following
    if (remaining === 0 && grid) {
      grid.outerHTML = '<div style="text-align:center;padding:40px 20px;background:var(--cream);border-radius:12px;border:1px dashed var(--border)"><div style="font-size:2.5rem;margin-bottom:12px">👥</div><div style="font-weight:600;color:var(--ink);margin-bottom:6px">Not following anyone yet</div><div style="font-size:0.85rem;color:var(--ink-muted);margin-bottom:16px;line-height:1.5">Follow your favourite authors to stay updated with their latest posts.</div><a href="<?= SITE_URL ?>/blog.php" class="btn btn-primary btn-sm">Discover Authors</a></div>';
    }
  }
})();
</script>