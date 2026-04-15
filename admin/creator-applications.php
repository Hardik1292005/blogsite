<?php
require_once __DIR__ . '/../config/database.php';
$admin_page  = 'creator-applications';
$admin_title = 'Creator Applications';

// Only admins and editors can review
if (!isAdmin() && !isEditor()) {
    header('Location: ' . SITE_URL . '/admin/?msg=no_access'); exit;
}

// Ensure table exists
$conn->query("CREATE TABLE IF NOT EXISTS creator_applications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    tagline VARCHAR(200),
    topics TEXT,
    why_create TEXT NOT NULL,
    writing_sample TEXT,
    social_instagram VARCHAR(120),
    social_twitter VARCHAR(120),
    social_website VARCHAR(255),
    status ENUM('pending','approved','rejected') DEFAULT 'pending',
    admin_note TEXT,
    applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME,
    UNIQUE KEY unique_user (user_id)
)");

// Handle approve
if (isset($_GET['approve'])) {
    $aid = (int)$_GET['approve'];
    $app = $conn->query("SELECT * FROM creator_applications WHERE id=$aid")->fetch_assoc();
    if ($app) {
        $conn->query("UPDATE creator_applications SET status='approved', reviewed_at=NOW() WHERE id=$aid");
        $conn->query("UPDATE users SET role='author' WHERE id={$app['user_id']}");
        // Notify the user
        $conn->query("CREATE TABLE IF NOT EXISTS user_notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, type VARCHAR(50) NOT NULL, title VARCHAR(200) NOT NULL, message TEXT NOT NULL, is_read TINYINT(1) DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_user (user_id))");
        $conn->query("INSERT INTO user_notifications (user_id, type, title, message, created_at) VALUES ({$app['user_id']}, 'role_promoted', 'Congratulations! Your creator application was approved 🎉', 'You are now an Author on BlogSite. Head to your dashboard to write your first post and start building your audience.', UTC_TIMESTAMP())");
    }
    frameRedirect('creator-applications.php?msg=approved');
}

// Handle reject with note
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reject_id'])) {
    $aid  = (int)$_POST['reject_id'];
    $note = $conn->real_escape_string(trim($_POST['admin_note'] ?? ''));
    $app  = $conn->query("SELECT user_id FROM creator_applications WHERE id=$aid")->fetch_assoc();
    $conn->query("UPDATE creator_applications SET status='rejected', admin_note='$note', reviewed_at=NOW() WHERE id=$aid");
    // Notify the user
    if ($app) {
        $feedback_part = $note ? " Feedback from our team: \"$note\"." : " Unfortunately no specific feedback was provided this time.";
        $notif_msg = $conn->real_escape_string("Your creator application was reviewed and was not approved.$feedback_part You're welcome to improve your profile and reapply anytime.");
        $conn->query("INSERT INTO user_notifications (user_id, type, title, message, created_at) VALUES ({$app['user_id']}, 'role_rejected',
            'Your creator application was not approved',
            '$notif_msg', UTC_TIMESTAMP())");
    }
    frameRedirect('creator-applications.php?msg=rejected');
}

$status_filter = in_array($_GET['status'] ?? '', ['pending','approved','rejected']) ? $_GET['status'] : 'pending';

// JOIN users so deleted users' applications are excluded from counts
$counts = [
    'pending'  => $conn->query("SELECT COUNT(*) as c FROM creator_applications ca INNER JOIN users u ON ca.user_id=u.id WHERE ca.status='pending'")->fetch_assoc()['c'],
    'approved' => $conn->query("SELECT COUNT(*) as c FROM creator_applications ca INNER JOIN users u ON ca.user_id=u.id WHERE ca.status='approved'")->fetch_assoc()['c'],
    'rejected' => $conn->query("SELECT COUNT(*) as c FROM creator_applications ca INNER JOIN users u ON ca.user_id=u.id WHERE ca.status='rejected'")->fetch_assoc()['c'],
];

$apps = $conn->query("
    SELECT ca.*, u.name as user_name, u.email, u.profile_image, u.bio as user_bio, u.created_at as user_joined
    FROM creator_applications ca
    JOIN users u ON ca.user_id=u.id
    WHERE ca.status='$status_filter'
    ORDER BY ca.applied_at DESC
");

require_once __DIR__ . '/header.php';
$msg = $_GET['msg'] ?? '';
?>

<?php if($msg==='approved'): ?><div class="alert alert-success">✅ Application approved — user is now an Author.</div><?php endif; ?>
<?php if($msg==='rejected'): ?><div class="alert alert-success">Application rejected with feedback.</div><?php endif; ?>

<div class="admin-page-header">
  <h1 class="admin-page-title">✦ Creator Applications</h1>
</div>

<!-- Status Tabs -->
<div style="display:flex;gap:8px;margin-bottom:24px">
  <a href="?status=pending&_frame=1" class="btn <?= $status_filter==='pending'?'btn-primary':'btn-ghost' ?> btn-sm">
    Pending <?php if($counts['pending']>0): ?><span style="background:rgba(255,255,255,0.3);border-radius:100px;padding:1px 7px"><?= $counts['pending'] ?></span><?php endif; ?>
  </a>
  <a href="?status=approved&_frame=1" class="btn <?= $status_filter==='approved'?'btn-primary':'btn-ghost' ?> btn-sm">Approved (<?= $counts['approved'] ?>)</a>
  <a href="?status=rejected&_frame=1" class="btn <?= $status_filter==='rejected'?'btn-primary':'btn-ghost' ?> btn-sm">Rejected (<?= $counts['rejected'] ?>)</a>
</div>

<?php if ($apps->num_rows === 0): ?>
<div class="admin-card">
  <div class="empty-state">
    <div class="empty-state-icon">✦</div>
    <h3>No <?= $status_filter ?> applications</h3>
    <p>All caught up!</p>
  </div>
</div>
<?php else: ?>

<?php while ($app = $apps->fetch_assoc()):
    foreach (['display_name','tagline','topics','why_create','writing_sample'] as $_f) {
        if (isset($app[$_f])) $app[$_f] = html_entity_decode($app[$_f], ENT_QUOTES|ENT_HTML5, 'UTF-8');
    }
?>
<div class="admin-card" style="margin-bottom:20px">
  <div style="padding:28px 28px 0">

    <!-- Applicant Header -->
    <div style="display:flex;align-items:center;gap:16px;margin-bottom:20px">
      <div style="width:52px;height:52px;border-radius:50%;background:var(--pistachio-pale);display:flex;align-items:center;justify-content:center;font-size:1.3rem;font-weight:700;color:var(--pistachio-dark);flex-shrink:0">
        <?php if($app['profile_image']): ?>
        <img src="<?= UPLOADS_URL . $app['profile_image'] ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%">
        <?php else: echo strtoupper(substr($app['user_name'],0,1)); endif; ?>
      </div>
      <div style="flex:1">
        <div style="font-weight:700;font-size:1rem"><?= htmlspecialchars($app['display_name']) ?></div>
        <div style="font-size:0.82rem;color:var(--ink-muted)"><?= htmlspecialchars($app['email']) ?> · Joined <?= date('M Y', strtotime($app['user_joined'])) ?></div>
        <?php if($app['tagline']): ?>
        <div style="font-size:0.85rem;color:var(--pistachio-dark);font-style:italic;margin-top:2px">"<?= htmlspecialchars($app['tagline']) ?>"</div>
        <?php endif; ?>
      </div>
      <div style="text-align:right;font-size:0.8rem;color:var(--ink-faint)">
        Applied <?= date('M j, Y', strtotime($app['applied_at'])) ?>
        <?php if($app['status']==='approved'||$app['status']==='rejected'): ?>
        <br>Reviewed <?= date('M j, Y', strtotime($app['reviewed_at'])) ?>
        <?php endif; ?>
      </div>
    </div>

    <!-- Topics -->
    <?php if($app['topics']): ?>
    <div style="margin-bottom:16px">
      <div style="font-size:0.72rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ink-faint);margin-bottom:8px">Topics</div>
      <div style="display:flex;flex-wrap:wrap;gap:6px">
        <?php foreach(explode(',',$app['topics']) as $t): ?>
        <span style="background:var(--pistachio-pale);color:var(--pistachio-dark);padding:3px 12px;border-radius:100px;font-size:0.78rem;font-weight:600"><?= htmlspecialchars(trim($t)) ?></span>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- Why Create -->
    <div style="margin-bottom:16px">
      <div style="font-size:0.72rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ink-faint);margin-bottom:8px">Why They Want to Create</div>
      <div style="background:var(--cream);border-radius:10px;padding:16px;font-size:0.9rem;line-height:1.7;color:var(--ink);word-break:break-word;overflow-wrap:anywhere;white-space:pre-wrap;">
        <?= nl2br(htmlspecialchars($app['why_create'])) ?>
      </div>
    </div>

    <!-- Writing Sample -->
    <?php if($app['writing_sample']): ?>
    <div style="margin-bottom:16px">
      <div style="font-size:0.72rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ink-faint);margin-bottom:8px">Writing Sample</div>
      <div style="border-left:3px solid var(--pistachio);padding:12px 16px;background:var(--pistachio-pale);border-radius:0 10px 10px 0;font-size:0.88rem;line-height:1.7;color:var(--ink);word-break:break-word;overflow-wrap:anywhere;white-space:pre-wrap;">
        <?= nl2br(htmlspecialchars($app['writing_sample'])) ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- Socials -->
    <?php if($app['social_instagram']||$app['social_twitter']||$app['social_website']): ?>
    <div style="margin-bottom:16px;display:flex;gap:12px;flex-wrap:wrap">
      <?php if($app['social_instagram']): ?>
      <a href="https://instagram.com/<?= urlencode($app['social_instagram']) ?>" target="_blank"
         style="font-size:0.82rem;color:var(--ink-muted);text-decoration:none">
        <i class="fa-brands fa-instagram" style="color:#e1306c"></i> @<?= htmlspecialchars($app['social_instagram']) ?>
      </a>
      <?php endif; ?>
      <?php if($app['social_twitter']): ?>
      <a href="https://x.com/<?= urlencode($app['social_twitter']) ?>" target="_blank"
         style="font-size:0.82rem;color:var(--ink-muted);text-decoration:none">
        <i class="fa-brands fa-x-twitter"></i> @<?= htmlspecialchars($app['social_twitter']) ?>
      </a>
      <?php endif; ?>
      <?php if($app['social_website']): ?>
      <a href="<?= htmlspecialchars($app['social_website']) ?>" target="_blank"
         style="font-size:0.82rem;color:var(--ink-muted);text-decoration:none">
        <i class="fa-solid fa-globe"></i> <?= htmlspecialchars($app['social_website']) ?>
      </a>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Existing bio -->
    <?php if($app['user_bio']): ?>
    <div style="margin-bottom:20px;font-size:0.82rem;color:var(--ink-muted);font-style:italic">
      <i class="fa-solid fa-circle-info" style="color:var(--pistachio)"></i> Profile bio: <?= htmlspecialchars($app['user_bio']) ?>
    </div>
    <?php endif; ?>
  </div>

  <!-- Action Bar -->
  <?php if($app['status']==='pending'): ?>
  <div style="border-top:1px solid var(--border);padding:16px 28px;display:flex;align-items:center;gap:12px;background:var(--cream);border-radius:0 0 12px 12px">
    <a href="?approve=<?= $app['id'] ?>" class="btn btn-primary btn-sm"
       onclick="return confirm('Approve this application? The user will become an Author.')">
      ✓ Approve
    </a>
    <button class="btn btn-ghost btn-sm" style="color:#e74c3c;border-color:#e74c3c"
      onclick="document.getElementById('rejectForm<?= $app['id'] ?>').style.display='block';this.style.display='none'">
      ✕ Reject
    </button>
    <div id="rejectForm<?= $app['id'] ?>" style="display:none;flex:1">
      <form method="POST" style="display:flex;gap:8px;align-items:center">
        <input type="hidden" name="reject_id" value="<?= $app['id'] ?>">
        <input type="text" name="admin_note" class="form-input" style="flex:1;padding:8px 12px"
          placeholder="Brief feedback for the applicant (optional)" />
        <button type="submit" class="btn btn-sm" style="background:#e74c3c;color:#fff;border:none">Send Rejection</button>
        <button type="button" class="btn btn-ghost btn-sm" onclick="this.closest('div').style.display='none';document.querySelector('[onclick*=rejectForm<?= $app['id'] ?>]').style.display='inline-flex'">Cancel</button>
      </form>
    </div>
  </div>
  <?php elseif($app['status']==='approved'): ?>
  <div style="border-top:1px solid var(--border);padding:12px 28px;display:flex;align-items:center;gap:8px">
    <span style="background:#d1fae5;color:#065f46;padding:4px 14px;border-radius:100px;font-size:0.8rem;font-weight:600">✓ Approved — User is now an Author</span>
  </div>
  <?php elseif($app['status']==='rejected'): ?>
  <div style="border-top:1px solid var(--border);padding:12px 28px">
    <span style="background:#fef2f2;color:#991b1b;padding:4px 14px;border-radius:100px;font-size:0.8rem;font-weight:600">✕ Rejected</span>
    <?php if($app['admin_note']): ?>
    <span style="font-size:0.82rem;color:var(--ink-muted);margin-left:12px">Feedback: <?= htmlspecialchars($app['admin_note']) ?></span>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php endwhile; ?>

<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>