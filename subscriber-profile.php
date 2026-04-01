<?php
require_once 'config/database.php';

$id  = (int)($_GET['id'] ?? 0);
if (!$id) { header('Location: ' . SITE_URL . '/'); exit; }

$user = $conn->query("SELECT id, name, email, profile_image, role, created_at FROM users WHERE id=$id")->fetch_assoc();
if (!$user) { header('Location: ' . SITE_URL . '/404.php'); exit; }

// Only show this page for subscribers — authors/admins have author.php
if (in_array($user['role'], ['admin','editor','author'])) {
    header('Location: ' . SITE_URL . '/author.php?id=' . $id);
    exit;
}

$page_title = htmlspecialchars($user['name']) . ' — Profile';
require_once 'includes/header.php';
?>

<div style="min-height:60vh;display:flex;align-items:center;justify-content:center;padding:60px 16px">
  <div style="max-width:420px;width:100%;text-align:center">

    <!-- Avatar -->
    <div style="margin-bottom:24px">
      <?php if ($user['profile_image']): ?>
        <img src="<?= UPLOADS_URL . htmlspecialchars($user['profile_image']) ?>"
             alt="<?= htmlspecialchars($user['name']) ?>"
             style="width:100px;height:100px;border-radius:50%;object-fit:cover;border:3px solid #e2e8e2;box-shadow:0 4px 16px rgba(0,0,0,0.1)">
      <?php else: ?>
        <div style="width:100px;height:100px;border-radius:50%;background:var(--pistachio);display:inline-flex;align-items:center;justify-content:center;font-size:2.4rem;font-weight:700;color:#fff;box-shadow:0 4px 16px rgba(0,0,0,0.1)">
          <?= strtoupper(substr($user['name'], 0, 1)) ?>
        </div>
      <?php endif; ?>
    </div>

    <!-- Name -->
    <h1 style="font-size:1.8rem;font-weight:700;margin:0 0 8px;color:var(--ink)">
      <?= htmlspecialchars($user['name']) ?>
    </h1>

    <!-- Role badge -->
    <span style="display:inline-block;background:#f0f7f0;color:#2d5a2d;padding:4px 14px;border-radius:100px;font-size:11px;font-weight:700;letter-spacing:1px;text-transform:uppercase;margin-bottom:24px">
      Subscriber
    </span>

    <!-- Divider -->
    <div style="border-top:1px solid var(--border);margin:0 0 24px"></div>

    <!-- Joined date -->
    <div style="display:inline-flex;align-items:center;gap:8px;color:var(--ink-muted);font-size:0.9rem">
      <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
        <rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>
      </svg>
      Member since <strong style="color:var(--ink)"><?= date('F j, Y', strtotime($user['created_at'])) ?></strong>
    </div>

    <!-- Back link -->
    <div style="margin-top:36px">
      <?php if (isLoggedIn() && isAdmin()): ?>
        <a href="<?= SITE_URL ?>/admin/users.php"
           style="display:inline-flex;align-items:center;gap:6px;color:var(--pistachio-dark);font-size:0.88rem;text-decoration:none;font-weight:600">
          <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
          Back to Users
        </a>
      <?php else: ?>
        <button onclick="window.history.length > 1 ? history.back() : window.location='<?= SITE_URL ?>'"
          style="display:inline-flex;align-items:center;gap:6px;background:none;border:none;color:var(--pistachio-dark);font-size:0.88rem;font-weight:600;cursor:pointer;padding:0">
          <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
          Back to <?= siteName() ?>
        </button>
      <?php endif; ?>
    </div>

  </div>
</div>

<?php require_once 'includes/footer.php'; ?>