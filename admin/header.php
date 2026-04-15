<?php
require_once __DIR__ . '/../config/database.php';

if (function_exists('publishScheduledPosts')) {
    publishScheduledPosts($conn);
}

// Auth check
if (!isLoggedIn() || !isAuthor()) {
    redirect(SITE_URL . '/login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
}

define('IS_FRAME', false); // shell architecture removed

$admin_page  = $admin_page  ?? 'dashboard';
$admin_title = $admin_title ?? 'Dashboard';
$uid = (int)$_SESSION['user_id'];

// ── Admin notification bell setup ────────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS admin_notif_seen (
    user_id INT PRIMARY KEY,
    seen_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
)");
$conn->query("CREATE TABLE IF NOT EXISTS user_notifications (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
    type VARCHAR(50), title VARCHAR(200), message TEXT,
    is_read TINYINT(1) DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user(user_id)
)");
$conn->query("CREATE TABLE IF NOT EXISTS creator_applications (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
    display_name VARCHAR(120), tagline VARCHAR(200), topics TEXT,
    why_create TEXT, writing_sample TEXT, social_instagram VARCHAR(120),
    social_twitter VARCHAR(120), social_website VARCHAR(255),
    status ENUM('pending','approved','rejected') DEFAULT 'pending',
    admin_note TEXT, applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME, UNIQUE KEY unique_user (user_id)
)");

$seen_row  = $conn->query("SELECT seen_at FROM admin_notif_seen WHERE user_id=$uid")->fetch_assoc();
if ($seen_row && $seen_row['seen_at'] !== '1970-01-01 00:00:00') {
    $diff = $conn->query("SELECT TIMESTAMPDIFF(MINUTE, '{$seen_row['seen_at']}', NOW()) AS diff")->fetch_assoc()['diff'];
    if ($diff > 60) {
        $conn->query("UPDATE admin_notif_seen SET seen_at=NOW() WHERE user_id=$uid");
        $seen_row['seen_at'] = date('Y-m-d H:i:s');
    }
}
$last_seen = $conn->real_escape_string($seen_row ? $seen_row['seen_at'] : '1970-01-01 00:00:00');
$ls = "'$last_seen'";

$conn->query("CREATE TABLE IF NOT EXISTS contact_messages (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120), email VARCHAR(200), subject VARCHAR(200), message TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
$conn->query("ALTER TABLE post_likes ADD COLUMN IF NOT EXISTS liked_at DATETIME DEFAULT NULL");

if (!function_exists('adminSafeCount')) {
function adminSafeCount($conn, $sql) {
    $r = $conn->query($sql);
    if (!$r || $r === true) return 0;
    $row = $r->fetch_assoc();
    return $row ? (int)$row['c'] : 0;
}
}

$notif_types_to_skip = ['post_liked', 'new_like', 'new_comment', 'comment_reply', 'new_newsletter'];
if (isAdmin()) {
    // These are sourced from dedicated tables for admins, so skip them in generic unread count.
    $notif_types_to_skip[] = 'new_message';
    $notif_types_to_skip[] = 'new_application';
    $notif_types_to_skip[] = 'new_user';
}
$skip_esc = implode("','", array_map([$conn, 'real_escape_string'], $notif_types_to_skip));
$notif_not_in = $skip_esc ? "AND type NOT IN ('$skip_esc')" : '';

$bell_count = 0;
if (isAdmin() || isEditor()) {
    $bell_count += adminSafeCount($conn, "SELECT COUNT(*) c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='approved' AND cm.created_at>$ls");
    $bell_count += adminSafeCount($conn, "SELECT COUNT(*) c FROM post_likes WHERE liked_at IS NOT NULL AND liked_at>$ls");
    if (isAdmin()) {
        $bell_count += adminSafeCount($conn, "SELECT COUNT(*) c FROM contact_messages WHERE created_at>$ls");
        $bell_count += adminSafeCount($conn, "SELECT COUNT(*) c FROM creator_applications WHERE applied_at>$ls");
        $bell_count += adminSafeCount($conn, "SELECT COUNT(*) c FROM users WHERE created_at>$ls AND role='subscriber'");
        $bell_count += adminSafeCount($conn, "SELECT COUNT(*) c FROM newsletter WHERE subscribed_at>$ls");
    }
} else {
    $bell_count += adminSafeCount($conn, "SELECT COUNT(*) c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id AND p.author_id=$uid WHERE cm.status='approved' AND cm.created_at>$ls");
    $bell_count += adminSafeCount($conn, "SELECT COUNT(*) c FROM post_likes pl INNER JOIN posts p ON pl.post_id=p.id AND p.author_id=$uid WHERE pl.liked_at IS NOT NULL AND pl.liked_at>$ls");
}

// Include unread system notifications (comment likes, account/system events, membership, followers, etc.).
$bell_count += adminSafeCount($conn, "SELECT COUNT(*) c FROM user_notifications WHERE user_id=$uid AND is_read=0 $notif_not_in");

$pending_comments = 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($admin_title) ?> | Admin | <?= siteName() ?></title>
    <!-- Dark mode: apply before page renders to prevent flash -->
  <script>
    (function(){
      try {
        var uid = '<?= (int)$_SESSION["user_id"] ?>';
        var THEME_KEY = 'blogsite-theme-' + uid;
        var t = localStorage.getItem(THEME_KEY);
        if (!t) { var _old = localStorage.getItem('blogsite-theme'); if (_old) { localStorage.setItem(THEME_KEY, _old); t = _old; } }
        if (t === "dark") document.documentElement.setAttribute("data-theme","dark");
        else if (!t && window.matchMedia("(prefers-color-scheme: dark)").matches)
          document.documentElement.setAttribute("data-theme","dark");
        window.BLOGSITE_THEME_KEY = THEME_KEY;
      } catch(e){}
    })();
  </script>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" />
  <link rel="stylesheet" href="../assets/css/admin.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin.css') ?>" />
  <link rel="stylesheet" href="../assets/css/dark-mode-admin.css?v=<?= filemtime(__DIR__ . '/../assets/css/dark-mode-admin.css') ?>" />
  <!-- Chart.js preloaded globally so Analytics page renders instantly -->
  <link rel="preload" href="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js" as="script" crossorigin="anonymous">
  <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js" crossorigin="anonymous" defer></script>
  <?php if(isset($extra_head)) echo $extra_head; ?>
  <style>
  /* ── Custom select arrow — overrides all browser native arrows ───────────── */
  .admin-sidebar ~ .admin-main select,
  body select.form-input,
  body select.form-select,
  body .admin-content select {
    -webkit-appearance: none !important;
    -moz-appearance: none !important;
    appearance: none !important;
    background-color: var(--white, #fff) !important;
    background-image: url("data:image/svg+xml;charset=utf-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%236b7280' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E") !important;
    background-repeat: no-repeat !important;
    background-position: right 14px center !important;
    background-size: 16px 16px !important;
    padding-right: 42px !important;
  }
  /* Wrapper pattern for selects that need extra reliability */
  .select-wrap { position: relative; display: block; }
  .select-wrap select { padding-right: 42px !important; }
  .select-wrap .select-chevron {
    position: absolute; right: 14px; top: 50%;
    transform: translateY(-50%); pointer-events: none;
    color: var(--ink-muted, #6b7280); line-height: 1;
  }
  </style>
<body>

<!-- SIDEBAR -->
<aside class="admin-sidebar" id="adminSidebar">
  <div class="sidebar-logo">
    <div class="sidebar-logo-inner">
      <div class="sidebar-logo-text" id="adminSiteName">
        <span class="dot"></span>
        <?= siteName() ?>
      </div>
      <div class="sidebar-badge">
        <?php
          if (isAdmin())       echo 'Admin Panel';
          elseif (isEditor())  echo 'Editor Panel';
          else                 echo 'Author Panel';
        ?>
      </div>
    </div>
    <!-- Close button — only visible on mobile when sidebar is open -->
    <button id="sidebarClose" class="sidebar-close-btn" aria-label="Close sidebar" title="Close menu">
      <i class="fa-solid fa-xmark"></i>
    </button>
  </div>

  <!-- Main Navigation -->
  <div class="sidebar-section">
    <div class="sidebar-section-label">Main</div>
    <a href="<?= SITE_URL ?>/admin/" class="sidebar-link <?= $admin_page==='dashboard'?'active':'' ?>">
      <i class="fa-solid fa-gauge"></i> Dashboard
    </a>
    <a href="<?= SITE_URL ?>/admin/analytics.php" class="sidebar-link <?= $admin_page==='analytics'?'active':'' ?>">
      <i class="fa-solid fa-chart-line"></i> Analytics
    </a>
    <a href="<?= SITE_URL ?>/admin/activity.php" class="sidebar-link <?= $admin_page==='activity'?'active':'' ?>">
      <i class="fa-solid fa-bell"></i> Activity
      <?php if ($bell_count > 0 && $admin_page !== 'activity'): ?>
      <span class="sidebar-link-badge"><?= $bell_count ?></span>
      <?php endif; ?>
    </a>
    <a href="<?= SITE_URL ?>/admin/posts.php" class="sidebar-link <?= $admin_page==='posts'?'active':'' ?>">
      <i class="fa-solid fa-file-lines"></i> Posts
    </a>
    <a href="<?= SITE_URL ?>/admin/create-post.php" class="sidebar-link <?= $admin_page==='create-post'?'active':'' ?>">
      <i class="fa-solid fa-plus"></i> New Post
    </a>
    <a href="<?= SITE_URL ?>/admin/comments.php" class="sidebar-link <?= $admin_page==='comments'?'active':'' ?>">
      <i class="fa-solid fa-comments"></i> Comments
      <?php if($pending_comments > 0): ?><span class="sidebar-link-badge"><?= $pending_comments ?></span><?php endif; ?>
    </a>
    <?php if (isAuthor()): ?>
    <?php
      $uid_h = (int)$_SESSION['user_id'];
      $mem_pending_main = (int)($conn->query("SELECT COUNT(*) c FROM membership_subscriptions WHERE author_id=$uid_h AND status='pending'")->fetch_assoc()['c'] ?? 0);
    ?>
    <a href="<?= SITE_URL ?>/admin/membership_admin.php" class="sidebar-link <?= $admin_page==='membership'?'active':'' ?>">
      <i class="fa-solid fa-crown"></i> Membership
      <?php if ($mem_pending_main > 0): ?><span class="sidebar-link-badge"><?= $mem_pending_main ?></span><?php endif; ?>
    </a>
    <?php endif; ?>
  </div>

  <?php if(isAdmin() || isEditor()): ?>
  <div class="sidebar-section">
    <div class="sidebar-section-label">Content</div>
    <a href="<?= SITE_URL ?>/admin/categories.php" class="sidebar-link <?= $admin_page==='categories'?'active':'' ?>">
      <i class="fa-solid fa-folder"></i> Categories
    </a>
    <a href="<?= SITE_URL ?>/admin/tags.php" class="sidebar-link <?= $admin_page==='tags'?'active':'' ?>">
      <i class="fa-solid fa-tags"></i> Tags
    </a>
    <a href="<?= SITE_URL ?>/admin/media.php" class="sidebar-link <?= $admin_page==='media'?'active':'' ?>">
      <i class="fa-solid fa-images"></i> Media
    </a>
  </div>
  <?php endif; ?>

  <?php if(isAdmin()): ?>
  <div class="sidebar-section">
    <div class="sidebar-section-label">Admin</div>
    <a href="<?= SITE_URL ?>/admin/users.php" class="sidebar-link <?= $admin_page==='users'?'active':'' ?>">
      <i class="fa-solid fa-users"></i> Users
    </a>
    <?php
    $pending_apps = (int)$conn->query("SELECT COUNT(*) as c FROM creator_applications ca INNER JOIN users u ON ca.user_id=u.id WHERE ca.status='pending'")->fetch_assoc()['c'] ?? 0;
    ?>
    <a href="<?= SITE_URL ?>/admin/creator-applications.php" class="sidebar-link <?= $admin_page==='creator-applications'?'active':'' ?>">
      <i class="fa-solid fa-star"></i> Creator Apps
      <?php if($pending_apps > 0): ?><span class="sidebar-link-badge"><?= $pending_apps ?></span><?php endif; ?>
    </a>
    <a href="<?= SITE_URL ?>/admin/newsletter.php" class="sidebar-link <?= $admin_page==='newsletter'?'active':'' ?>">
      <i class="fa-solid fa-envelope"></i> Newsletter
    </a>
    <a href="<?= SITE_URL ?>/admin/membership_overview.php" class="sidebar-link <?= $admin_page==='membership_overview'?'active':'' ?>">
      <i class="fa-solid fa-crown"></i> Membership Overview
    </a>
    <a href="<?= SITE_URL ?>/admin/messages.php" class="sidebar-link <?= $admin_page==='messages'?'active':'' ?>">
      <i class="fa-solid fa-message"></i> Messages
    </a>
    <a href="<?= SITE_URL ?>/admin/settings.php" class="sidebar-link <?= $admin_page==='settings'?'active':'' ?>">
      <i class="fa-solid fa-gear"></i> Settings
    </a>
  </div>
  <?php endif; ?>

  <div class="sidebar-section" style="margin-top:auto">
    <a href="<?= SITE_URL ?>" target="_blank" class="sidebar-link">
      <i class="fa-solid fa-arrow-up-right-from-square"></i> View Site
    </a>
  </div>

  <!-- Sidebar User -->
  <div class="sidebar-user">
    <div class="sidebar-avatar">
      <?php
      $su = $conn->query("SELECT profile_image FROM users WHERE id={$_SESSION['user_id']}")->fetch_assoc();
      if($su && $su['profile_image']): ?>
      <img src="<?= UPLOADS_URL . $su['profile_image'] ?>" style="width:100%;height:100%;object-fit:cover" />
      <?php else: ?>
      <?= strtoupper(substr($_SESSION['name'] ?? 'A', 0, 1)) ?>
      <?php endif; ?>
    </div>
    <div>
      <div class="sidebar-user-name"><?= htmlspecialchars($_SESSION['name'] ?? 'Admin') ?></div>
      <div class="sidebar-user-role"><?= ucfirst($_SESSION['role'] ?? 'admin') ?></div>
    </div>
    <a href="<?= SITE_URL ?>/logout.php" class="sidebar-logout" title="Logout" id="sidebarLogoutBtn">
      <i class="fa-solid fa-power-off"></i>
    </a>
  </div>
</aside>

<!-- Sidebar overlay (click to close on mobile) -->
<div id="sidebarOverlay" class="sidebar-overlay"></div>

<script>
document.addEventListener('DOMContentLoaded', function() {
  var sidebar   = document.getElementById('adminSidebar');
  var toggle    = document.getElementById('sidebarToggle');
  var closeBtn  = document.getElementById('sidebarClose');
  var overlay   = document.getElementById('sidebarOverlay');
  if (!sidebar || !toggle) return;

  function openSidebar() {
    sidebar.classList.add('open');
    if (overlay) overlay.classList.add('visible');
    document.body.style.overflow = 'hidden';
  }

  function closeSidebar() {
    sidebar.classList.remove('open');
    if (overlay) overlay.classList.remove('visible');
    document.body.style.overflow = '';
  }

  toggle.addEventListener('click', function() {
    sidebar.classList.contains('open') ? closeSidebar() : openSidebar();
  });

  if (closeBtn) closeBtn.addEventListener('click', closeSidebar);
  if (overlay)  overlay.addEventListener('click', closeSidebar);

  document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && sidebar.classList.contains('open')) closeSidebar();
  });

  sidebar.querySelectorAll('.sidebar-link').forEach(function(link) {
    link.addEventListener('click', function() {
      if (window.innerWidth <= 900) closeSidebar();
    });
  });
});
</script>

<!-- MAIN -->
<div class="admin-main">
  <!-- TOPBAR -->
  <div class="admin-topbar">
    <div style="display:flex;align-items:center;gap:16px">
      <button id="sidebarToggle" class="sidebar-toggle-btn" aria-label="Toggle sidebar" title="Toggle menu">
        <i class="fa-solid fa-bars"></i>
      </button>
      <div class="topbar-title"><?= htmlspecialchars($admin_title) ?></div>
    </div>
    <div class="topbar-actions">
      <a href="<?= SITE_URL ?>/admin/create-post.php" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> New Post</a>
      <!-- Dark mode toggle -->
      <button type="button" class="dark-mode-toggle" id="darkModeToggle" aria-label="Toggle dark mode" title="Toggle dark mode">
        <div class="dm-track"><span class="dm-sun">☀️</span><span class="dm-moon">🌙</span></div>
        <span class="dm-knob"></span>
      </button>
      <script>
      (function(){
        var KEY = window.BLOGSITE_THEME_KEY || ('blogsite-theme-' + '<?= (int)$_SESSION["user_id"] ?>');
        var el  = document.getElementById('darkModeToggle');
        if (!el || el._dm) return;
        el._dm = true;
        // Apply current state visually
        el.setAttribute('aria-pressed', document.documentElement.getAttribute('data-theme') === 'dark' ? 'true' : 'false');
        el.onclick = function(e) {
          e.preventDefault();
          e.stopPropagation();
          var dark = document.documentElement.getAttribute('data-theme') === 'dark';
          if (dark) {
            document.documentElement.removeAttribute('data-theme');
            localStorage.setItem(KEY, 'light');
            el.setAttribute('aria-pressed', 'false');
          } else {
            document.documentElement.setAttribute('data-theme', 'dark');
            localStorage.setItem(KEY, 'dark');
            el.setAttribute('aria-pressed', 'true');
          }
        };
      })();
      </script>
      <!-- ── Admin Notification Bell ─────────────────────── -->
      <?php

      ?>
      <div class="admin-notif-wrap" id="adminNotifWrap">
        <button type="button" class="topbar-notification <?= $bell_count > 0 ? 'bell-active' : '' ?>"
          id="adminBellBtn" title="Notifications">
          <i class="fa-solid fa-bell"></i>
          <span id="adminBellBadge" class="bell-badge" style="display:<?= $bell_count > 0 ? 'flex' : 'none' ?>"><?= $bell_count > 9 ? '9+' : $bell_count ?></span>
        </button>
        <div class="admin-notif-dropdown" id="adminNotifDropdown">
          <div class="admin-notif-header">
            <span class="admin-notif-title">🔔 Notifications</span>
            <button type="button" class="admin-notif-seen-btn" id="adminMarkSeen">Mark all seen</button>
          </div>
          <div class="admin-notif-list" id="adminNotifList">
        <div class="admin-notif-loading"><i class="fa-solid fa-spinner fa-spin"></i> Loading...</div>
      </div>
          <div class="admin-notif-footer">
            <a href="<?= SITE_URL ?>/admin/activity.php" id="adminViewAllLink">View all activity →</a>
          </div>
        </div>
      </div>


      <script>
      (function() {
        var wrap     = document.getElementById('adminNotifWrap');
        var btn      = document.getElementById('adminBellBtn');
        var dropdown = document.getElementById('adminNotifDropdown');
        var list     = document.getElementById('adminNotifList');
        var badge    = document.getElementById('adminBellBadge');
        var markBtn  = document.getElementById('adminMarkSeen');
        var BASE_URL = '<?= SITE_URL ?>/actions/admin_notif_fetch.php';
        var SEEN_URL = '<?= SITE_URL ?>/actions/admin_notif_seen.php';
        var prevCount = <?= (int)$bell_count ?>;

        // ── Shake bell ──────────────────────────────────────────────────────
        function shake() {
          btn.classList.remove('bell-shake');
          void btn.offsetWidth;
          btn.classList.add('bell-shake');
          btn.addEventListener('animationend', function(){ btn.classList.remove('bell-shake'); }, {once:true});
        }

        // ── Badge ───────────────────────────────────────────────────────────
        function setBadge(n) {
          if (n > 0) {
            badge.textContent = n > 9 ? '9+' : n;
            badge.style.display = 'flex';
            btn.classList.add('bell-active');
          } else {
            badge.style.display = 'none';
            btn.classList.remove('bell-active');
          }
        }

        // ── Time ago ────────────────────────────────────────────────────────
        // Server sends UTC timestamps; browser's Date.now() is also UTC-based.
        // Remove the 'Z' suffix assumption — let the server offset correct it.
        var _serverNow = Math.floor(Date.now() / 1000);
       function jsTimeAgo(ts) {
  var now  = Math.floor(Date.now() / 1000); // fresh UTC seconds every call
  var diff = Math.max(0, now - ts);
 
  if (diff < 10)          return 'just now';
  if (diff < 60)          return diff + ' sec ago';
  if (diff < 3600)        return Math.floor(diff / 60)    + ' min ago';
  if (diff < 86400)       return Math.floor(diff / 3600)  + ' hr ago';
  if (diff < 172800)      return 'yesterday';
  if (diff < 604800)      return Math.floor(diff / 86400)  + ' days ago';
  if (diff < 2592000)     return Math.floor(diff / 604800) + ' weeks ago';
  return Math.floor(diff / 2592000) + ' months ago';
}

        // ── Render one item ─────────────────────────────────────────────────
        function renderItem(n) {
  var bgMap = {
    comment:'#eef2ff', like:'#fff0f0', comment_like:'#fef3c7', message:'#ecfeff',
    application:'#fffbeb', user:'#f5f3ff', new_follower:'#f0fdf4'
  };
  var bg = bgMap[n.type] || '#f9fafb';
  // Bell dropdown items should always route to Activity first.
  var href = '<?= SITE_URL ?>/admin/activity.php';
 
  // time_ago from PHP is always accurate (UTC-based, computed at fetch time).
  // unix_ts lets us refresh the displayed time on subsequent poll cycles.
  var timeStr = n.time_ago || (n.unix_ts ? jsTimeAgo(n.unix_ts) : '');
 
  return '<a href="' + href + '" class="admin-notif-item admin-notif-type-' + n.type + '"'
       + ' data-notif-href="' + href + '"'
       + (n.unix_ts ? ' data-ts="' + n.unix_ts + '"' : '') + '>'
       + '<div class="admin-notif-icon" style="background:' + bg + '">' + (n.icon || '📢') + '</div>'
       + '<div class="admin-notif-body">'
       + '<div class="admin-notif-item-title" style="color:' + (n.color || '#374151') + '">'
       + (n.title || '') + '</div>'
       + '<div class="admin-notif-item-msg">' + (n.msg || n.message || '') + '</div>'
       + '<div class="admin-notif-item-time" data-ts="' + (n.unix_ts || 0) + '">' + timeStr + '</div>'
       + '</div></a>';
}
 
// ── Live-refresh displayed times every 30 s (no server call needed) ─────────
setInterval(function () {
  document.querySelectorAll('#adminNotifList .admin-notif-item-time[data-ts]').forEach(function (el) {
    var ts = parseInt(el.getAttribute('data-ts'), 10);
    if (ts > 0) el.textContent = jsTimeAgo(ts);
  });
}, 30000);

        // Mark seen then navigate — WAIT for fetch to finish before navigating
        list.addEventListener('click', function(e) {
          var item = e.target.closest('[data-notif-href]');
          if (!item) return;
          e.preventDefault();
          var href = item.getAttribute('data-notif-href');
          userMarkedSeen = true;
          setBadge(0);
          prevCount = 0;
          fetch(SEEN_URL, { method: 'POST' })
            .catch(function(){})
            .finally(function(){ window.location.href = href; });
        });

        // "View all activity" link — mark seen before navigating
        var viewAllLink = document.getElementById('adminViewAllLink');
        if (viewAllLink) {
          viewAllLink.addEventListener('click', function(e) {
            e.preventDefault();
            var href = viewAllLink.getAttribute('href');
            userMarkedSeen = true;
            setBadge(0);
            prevCount = 0;
            fetch(SEEN_URL, { method: 'POST' })
              .catch(function(){})
              .finally(function(){ window.location.href = href; });
          });
        }

        // ── Fetch fresh items from server ───────────────────────────────────
        function loadItems() {
          list.innerHTML = '<div class="admin-notif-loading"><i class="fa-solid fa-spinner fa-spin"></i> Loading...</div>';
          fetch(BASE_URL, { cache: 'no-store' })
            .then(function(r) {
              if (!r.ok) throw new Error('HTTP ' + r.status);
              return r.json();
            })
            .then(function(d) {
              setBadge(d.count || 0);
              prevCount = d.count || 0;
              if (d.items && d.items.length > 0) {
                list.innerHTML = d.items.map(renderItem).join('');
              } else {
                list.innerHTML = '<div class="admin-notif-empty">🔔 All caught up! No new notifications.</div>';
              }
            })
            .catch(function(err) {
              list.innerHTML = '<div class="admin-notif-empty" style="color:#e74c3c">⚠ Could not load: ' + err.message + '</div>';
            });
        }

        // ── Toggle: open = load fresh items ────────────────────────────────
        btn.addEventListener('click', function(e) {
          e.stopPropagation();
          if (dropdown.style.display === 'block') {
            dropdown.style.display = 'none';
          } else {
            dropdown.style.display = 'block';
            loadItems();
          }
        });

        document.addEventListener('click', function(e) {
          if (wrap && !wrap.contains(e.target)) dropdown.style.display = 'none';
        });

        // ── Mark all seen ───────────────────────────────────────────────────
        if (markBtn) {
          markBtn.addEventListener('click', function() {
            list.innerHTML = '<div class="admin-notif-loading"><i class="fa-solid fa-spinner fa-spin"></i> Clearing…</div>';
            setBadge(0);
            prevCount = 0;
            userMarkedSeen = true;
            fetch(SEEN_URL, { method: 'POST' })
              .then(function(r) { return r.json(); })
              .then(function() {
                // Reload from server to confirm everything is cleared
                return fetch(BASE_URL, { cache: 'no-store' });
              })
              .then(function(r) { return r.json(); })
              .then(function(d) {
                setBadge(d.count || 0);
                if (!d.items || d.items.length === 0) {
                  list.innerHTML = '<div class="admin-notif-empty">🔔 All caught up! No new notifications.</div>';
                } else {
                  list.innerHTML = d.items.map(renderItem).join('');
                }
              })
              .catch(function() {
                list.innerHTML = '<div class="admin-notif-empty">🔔 All caught up! No new notifications.</div>';
              });
          });
        }

        var userMarkedSeen = false; // track if user manually cleared

        // ── Poll count-only every 8s ────────────────────────────────────────
        function poll() {
          fetch(BASE_URL + '?count_only=1', { cache: 'no-store' })
            .then(function(r) { return r.json(); })
            .then(function(d) {
              var c = d.count || 0;
              if (c > prevCount && !userMarkedSeen) {
                shake();
                setBadge(c);
                if (dropdown.style.display === 'block') loadItems();
              } else if (c > 0 && !userMarkedSeen) {
                setBadge(c);
              } else if (c === 0) {
                setBadge(0);
                userMarkedSeen = false; // safe to reset flag
              }
              prevCount = c;
            })
            .catch(function(){});
        }

        if (prevCount > 0) setTimeout(shake, 700);
        setTimeout(poll, 3000);
        setInterval(poll, 8000);
      })();
      </script>
      <a href="<?= SITE_URL ?>/author.php?id=<?= (int)$_SESSION['user_id'] ?>" class="topbar-user">
        <div style="width:34px;height:34px;min-width:34px;border-radius:50%;overflow:hidden;
                    background:var(--pistachio-pale);color:var(--pistachio-dark);
                    display:flex;align-items:center;justify-content:center;
                    font-weight:700;font-size:0.9rem;flex-shrink:0;
                    border:2px solid var(--border)">
          <?php if($su && $su['profile_image']): ?>
          <img src="<?= UPLOADS_URL . htmlspecialchars($su['profile_image']) ?>"
               style="width:100%;height:100%;object-fit:cover;object-position:center;border-radius:50%;display:block" />
          <?php else: ?>
          <?= strtoupper(substr($_SESSION['name'] ?? 'A', 0, 1)) ?>
          <?php endif; ?>
        </div>
        <span style="font-weight:500"><?= htmlspecialchars($_SESSION['name'] ?? '') ?></span>
      </a>
    </div>
  </div>

  <!-- CONTENT AREA -->
  <div class="admin-content" data-page-title="<?= htmlspecialchars($admin_title) ?> | Admin | <?= htmlspecialchars(siteName()) ?>" data-topbar-title="<?= htmlspecialchars($admin_title) ?>">
