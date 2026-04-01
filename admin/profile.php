<?php
require_once 'config/database.php';
if(!isLoggedIn()) { redirect(SITE_URL . '/login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'])); }

// Define $uid_p BEFORE header.php so it's available everywhere
$uid_p = (int)$_SESSION['user_id'];
$page_title = 'My Profile';

$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS cover_image VARCHAR(255) DEFAULT NULL");
$user = $conn->query("SELECT * FROM users WHERE id=$uid_p")->fetch_assoc();
if ($user) {
    foreach (['name','bio'] as $f) {
        if (isset($user[$f])) $user[$f] = html_entity_decode($user[$f], ENT_QUOTES|ENT_HTML5, 'UTF-8');
    }
}

// Notifications moved to /notifications.php

require_once 'includes/header.php';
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

$success = '';
$error = '';

if($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch.';
    } elseif ($_POST['action'] === 'update_profile') {
        $name = sanitize($conn, $_POST['name'] ?? '');
        $bio = sanitize($conn, $_POST['bio'] ?? '');
        if (strlen($name) < 2) { $error = 'Name too short.'; }
        else {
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
                $conn->query("UPDATE users SET name='$name', bio='$bio'$img_sql$cover_sql WHERE id=$uid_p");
                $_SESSION['name'] = $name;
                $success = 'Profile updated successfully!';
                $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS cover_image VARCHAR(255) DEFAULT NULL");
$user = $conn->query("SELECT * FROM users WHERE id=$uid_p")->fetch_assoc();
            }
        }
    } elseif ($_POST['action'] === 'change_password') {
        $current = $_POST['current_password'] ?? '';
        $new_pass = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';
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
?>

<div class="profile-header">
  <div class="container">
    <?php if($success): ?><div class="flash flash-success" style="margin-bottom:20px"><?= $success ?></div><?php endif; ?>
    <?php if($error): ?><div class="flash flash-error" style="margin-bottom:20px"><?= $error ?></div><?php endif; ?>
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
        <span class="profile-role"><?= ucfirst($user['role']) ?></span>
        <?php if($user['bio']): ?><p class="profile-bio"><?= nl2br(htmlspecialchars($user['bio'])) ?></p><?php endif; ?>
        <?php if($user['role'] === 'subscriber'):
          $profile_uid = (int)$uid_p;
          $conn->query("CREATE TABLE IF NOT EXISTS creator_applications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, display_name VARCHAR(120), tagline VARCHAR(200), topics TEXT, why_create TEXT, writing_sample TEXT, social_instagram VARCHAR(120), social_twitter VARCHAR(120), social_website VARCHAR(255), status ENUM('pending','approved','rejected') DEFAULT 'pending', admin_note TEXT, applied_at DATETIME DEFAULT CURRENT_TIMESTAMP, reviewed_at DATETIME, UNIQUE KEY unique_user (user_id))");
          $app_status = $conn->query("SELECT status FROM creator_applications WHERE user_id=$profile_uid")->fetch_assoc();
          // Auto-clear rejected apps so user sees fresh Apply button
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
          <div><div class="profile-stat-num"><?= date('M Y', strtotime($user['created_at'])) ?></div><div class="profile-stat-lbl">Joined</div></div>
        </div>
      </div>
    </div>
  </div>
</div>

<section class="section">
  <div class="container">
    <div style="display:grid;grid-template-columns:1fr 1.5fr;gap:48px;align-items:start">
      <!-- Edit Profile -->
      <div>
        <div style="background:var(--white);border-radius:var(--radius-md);padding:32px;border:1px solid var(--border);margin-bottom:24px">
          <h2 style="font-size:1.3rem;margin-bottom:24px">Edit Profile</h2>
          <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="update_profile">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <div class="form-group">
              <label class="form-label">Profile Photo</label>
              <input type="file" name="profile_image" class="form-input" accept="image/*" />
              <div style="font-size:0.8rem;color:var(--ink-muted);margin-top:4px">JPG, PNG, GIF up to 2MB</div>
            </div>
            <div class="form-group" id="cover">
              <label class="form-label">Profile Cover Image</label>
              <?php if(!empty($user['cover_image'])): ?>
              <div style="margin-bottom:10px;border-radius:10px;overflow:hidden;height:100px;position:relative">
                <img src="<?= UPLOADS_URL . $user['cover_image'] ?>" style="width:100%;height:100%;object-fit:cover">
                <span style="position:absolute;bottom:6px;right:8px;background:rgba(0,0,0,0.5);color:#fff;font-size:0.72rem;padding:2px 10px;border-radius:100px">Current cover</span>
              </div>
              <?php endif; ?>
              <input type="file" name="cover_image" class="form-input" accept="image/jpeg,image/png,image/webp" />
              <div style="font-size:0.8rem;color:var(--ink-muted);margin-top:4px">JPG, PNG, WebP up to 4MB. Recommended: 1200×300px</div>
            </div>
            <div class="form-group">
              <label class="form-label">Full Name</label>
              <input type="text" name="name" class="form-input" value="<?= htmlspecialchars($user['name']) ?>" required />
            </div>
            <div class="form-group">
              <label class="form-label">Email</label>
              <input type="email" class="form-input" value="<?= htmlspecialchars($user['email']) ?>" disabled style="background:var(--cream)" />
              <div style="font-size:0.8rem;color:var(--ink-muted);margin-top:4px">Email cannot be changed</div>
            </div>
            <div class="form-group">
              <label class="form-label">Bio</label>
              <textarea name="bio" class="form-textarea" rows="4" placeholder="Tell readers about yourself..."><?= htmlspecialchars($user['bio'] ?? '') ?></textarea>
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%">Save Changes</button>
          </form>
        </div>

        <!-- Change Password -->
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

      <!-- Notifications + Saved Posts -->
      <div>

        <!-- Saved Posts -->