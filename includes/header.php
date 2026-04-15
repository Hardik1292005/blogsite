<?php
require_once __DIR__ . '/../config/database.php';


$page_title  = $page_title ?? siteName();
$current_page = basename($_SERVER['PHP_SELF'], '.php');

// ── Enforce username for existing users ──────────────────────────────
if (isLoggedIn() && !in_array($current_page, ['profile','login','logout','verify-phone','forgot-password'])) {
    $uid_check = (int)$_SESSION['user_id'];
    $urow = $conn->query("SELECT username FROM users WHERE id=$uid_check")->fetch_assoc();
    if ($urow && empty($urow['username'])) {
        $_SESSION['flash_set_username'] = true;
        header('Location: ' . SITE_URL . '/profile.php');
        exit;
    }
}

// Notification bell for logged-in users
$user_bell_count = 0;
if (isLoggedIn()) {
    $uid = (int)$_SESSION['user_id'];
    $conn->query("CREATE TABLE IF NOT EXISTS user_notifications (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
        type VARCHAR(50), title VARCHAR(200), message TEXT,
        is_read TINYINT(1) DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user(user_id)
    )");
    $nb = $conn->query("SELECT COUNT(*) c FROM user_notifications WHERE user_id=$uid AND is_read=0");
    if ($nb) $user_bell_count = (int)$nb->fetch_assoc()['c'];
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($page_title) ?> | <?= siteName() ?></title>
  <meta name="description" content="<?= htmlspecialchars($page_description ?? 'A community of passionate writers and creators.') ?>">

  <!-- Dark mode: apply saved preference before page renders to prevent flash -->
  <script>
    (function(){
      try {
        var uid = '<?= isLoggedIn() ? (int)$_SESSION["user_id"] : "guest" ?>';
        var THEME_KEY = 'blogsite-theme-' + uid;
        var t = localStorage.getItem(THEME_KEY);
        if (!t) { var _old = localStorage.getItem('blogsite-theme'); if (_old) { localStorage.setItem(THEME_KEY, _old); t = _old; } }
        if (t === 'dark') {
          document.documentElement.setAttribute('data-theme','dark');
        } else if (!t && window.matchMedia('(prefers-color-scheme: dark)').matches) {
          document.documentElement.setAttribute('data-theme','dark');
        }
        window.BLOGSITE_THEME_KEY = THEME_KEY;
      } catch(e){}
    })();
  </script>

  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css">
  <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/dark-mode.css">
  <script>var SITE_URL = '<?= SITE_URL ?>';</script>
  <?php if (isset($extra_head)) echo $extra_head; ?>

  <style>
    [data-theme="dark"] .notif-bell-btn { color: #c3cad3; }
    [data-theme="dark"] .notif-bell-btn:hover,
    [data-theme="dark"] .notif-bell-btn.active { background: rgba(143,188,116,.12); color: #8fbc74; }
    [data-theme="dark"] .notif-bell-badge { background: #ef4444; color: #fff; box-shadow: 0 0 0 2px #0f1117; }
    [data-theme="dark"] .bell-dropdown { background: #181c26; border: 1px solid #2a313c; box-shadow: 0 24px 64px rgba(0,0,0,.6); }
    [data-theme="dark"] .bell-dropdown-header { background: #10141b; border-bottom: 1px solid #252b35; }
    [data-theme="dark"] .bell-dropdown-title { color: #e2e8f0; font-weight: 700; }
    [data-theme="dark"] .bell-dropdown-title i { color: #8fbc74; }
    [data-theme="dark"] .bell-dropdown-mark-btn { color: #8fbc74; background: rgba(143,188,116,.1); border: 1px solid rgba(143,188,116,.28); border-radius: 100px; padding: 3px 12px; }
    [data-theme="dark"] .bell-dropdown-mark-btn:hover { background: rgba(143,188,116,.2); color: #b3d9a0; }
    [data-theme="dark"] .bell-dropdown-list { background: #181c26; }
    [data-theme="dark"] .bell-dropdown-empty { background: #181c26; }
    [data-theme="dark"] .bell-dropdown-empty-icon { filter: brightness(0.9); }
    [data-theme="dark"] .bell-dropdown-empty-txt { color: #8a94a6; }
    [data-theme="dark"] .bell-dropdown-footer { background: #10141b; border-top: 1px solid #252b35; }
    [data-theme="dark"] .bell-dropdown-footer a { color: #8fbc74; font-weight: 600; }
    [data-theme="dark"] .bell-dropdown-footer a:hover { color: #b3d9a0; }
    [data-theme="dark"] .notif-item { background: #181c26; border-bottom: 1px solid #252b35; color: #cfd7e3; }
    [data-theme="dark"] .notif-item:hover { background: #1d2235; }
    [data-theme="dark"] .notif-item.unread { background: rgba(143,188,116,.08); border-left: 3px solid #8fbc74; }
    [data-theme="dark"] .notif-item.unread:hover { background: rgba(143,188,116,.15); }
    [data-theme="dark"] .notif-item-icon { background: #10141b; border: 1px solid #252b35; color: #8fbc74; }
    [data-theme="dark"] .notif-item-title { color: #e2e8f0; font-weight: 600; }
    [data-theme="dark"] .notif-item-msg { color: #8a94a6; }
    [data-theme="dark"] .notif-item-time { color: #5e6878; }
    [data-theme="dark"] .notif-item-dot { background: #8fbc74; box-shadow: 0 0 0 3px rgba(143,188,116,.22); }
  </style>

</head>
<body>

<!-- Reading Progress Bar -->
<div class="reading-progress" id="readingProgress"></div>

<!-- ══════════════════════════════════════════
     HEADER / NAVBAR
══════════════════════════════════════════ -->
<header class="site-header">
  <div class="container">
    <nav class="navbar">

      <!-- Brand -->
      <a href="<?= SITE_URL ?>" class="navbar-brand">
        <span class="brand-dot"></span>
        <?= siteName() ?>
      </a>

      <!-- Desktop Nav Links -->
      <div class="navbar-nav">
        <a href="<?= SITE_URL ?>" class="<?= $current_page === 'index' ? 'active' : '' ?>">Home</a>
        <a href="<?= SITE_URL ?>/blog.php" class="<?= $current_page === 'blog' ? 'active' : '' ?>">Blog</a>
        <a href="<?= SITE_URL ?>/categories.php" class="<?= $current_page === 'categories' ? 'active' : '' ?>">Categories</a>
        <a href="<?= SITE_URL ?>/about.php" class="<?= $current_page === 'about' ? 'active' : '' ?>">About</a>
        <a href="<?= SITE_URL ?>/contact.php" class="<?= $current_page === 'contact' ? 'active' : '' ?>">Contact</a>
      </div>

      <!-- Actions -->
      <div class="navbar-actions">

        <!-- Search -->
        <button class="navbar-search-btn" id="searchToggle" aria-label="Search">
          <i class="fa-solid fa-magnifying-glass"></i>
        </button>

        <?php if (isLoggedIn()): ?>

          <!-- Notification Bell -->
          <div class="notif-bell-wrap" id="notifBellWrap">
            <button type="button"
                    class="notif-bell-btn <?= $user_bell_count > 0 ? 'has-notif' : '' ?>"
                    id="notifBellBtn" title="Notifications">
              <i class="fa-solid fa-bell"></i>
              <?php if ($user_bell_count > 0): ?>
              <span class="notif-bell-badge"><?= $user_bell_count > 9 ? '9+' : $user_bell_count ?></span>
              <?php endif; ?>
            </button>
            <div class="bell-dropdown" id="notifDropdown">
              <div class="bell-dropdown-header">
                <div class="bell-dropdown-title"><i class="fa-solid fa-bell"></i> Notifications</div>
                <button class="bell-dropdown-mark-btn" id="markAllReadBtn">Mark all read</button>
              </div>
              <div class="bell-dropdown-list" id="notifList">
                <div class="bell-dropdown-empty">
                  <div class="bell-dropdown-empty-icon">🔔</div>
                  <div class="bell-dropdown-empty-txt">Loading...</div>
                </div>
              </div>
              <div class="bell-dropdown-footer">
                <a href="<?= (isAdmin() || isEditor() || isAuthor()) ? SITE_URL . '/admin/activity.php' : SITE_URL . '/notifications.php' ?>">View all notifications →</a>
              </div>
            </div>
          </div>

          <!-- User Menu -->
          <div style="position:relative" id="userMenuWrap">
            <button id="userMenuBtn" style="background:none;border:none;cursor:pointer;display:flex;align-items:center;gap:8px;padding:4px 8px;border-radius:var(--radius-sm);color:var(--ink-light);font-family:var(--font-body);font-size:0.88rem;font-weight:500;transition:var(--transition)">
              <div class="author-avatar-sm">
                <?php
                $urow = $conn->query("SELECT profile_image FROM users WHERE id=" . (int)$_SESSION['user_id'])->fetch_assoc();
                if ($urow && $urow['profile_image']): ?>
                  <img src="<?= UPLOADS_URL . $urow['profile_image'] ?>" alt="avatar" style="width:100%;height:100%;object-fit:cover">
                <?php else: ?>
                  <?= strtoupper(substr($_SESSION['name'] ?? 'U', 0, 1)) ?>
                <?php endif; ?>
              </div>
              <?= htmlspecialchars($_SESSION['name'] ?? '') ?>
              <i class="fa-solid fa-chevron-down" style="font-size:0.65rem;opacity:0.6"></i>
            </button>
            <div id="userMenuDropdown" style="display:none;position:absolute;top:calc(100% + 8px);right:0;background:var(--white);border:1px solid var(--border);border-radius:var(--radius-md);box-shadow:var(--shadow-md);min-width:180px;z-index:999;overflow:hidden">
              <?php $profile_url = (isAdmin() || isEditor() || isAuthor()) ? SITE_URL . '/author.php?id=' . (int)$_SESSION['user_id'] : SITE_URL . '/profile.php'; ?>
              <a href="<?= $profile_url ?>" style="display:block;padding:11px 16px;font-size:0.88rem;color:var(--ink-light);transition:var(--transition)"><i class="fa-regular fa-user" style="width:16px"></i> My Profile</a>
              <a href="<?= SITE_URL ?>/my-memberships.php" style="display:block;padding:11px 16px;font-size:0.88rem;color:var(--ink-light);transition:var(--transition)"><i class="fa-solid fa-crown" style="width:16px;color:#d97706"></i> My Membership</a>
              <?php if (isAdmin() || isEditor() || isAuthor()): ?>
              <a href="<?= SITE_URL ?>/admin/" style="display:block;padding:11px 16px;font-size:0.88rem;color:var(--ink-light);transition:var(--transition)"><i class="fa-solid fa-gauge" style="width:16px"></i> Dashboard</a>
              <?php endif; ?>
              <div style="border-top:1px solid var(--border)"></div>
              <a href="<?= SITE_URL ?>/logout.php" style="display:block;padding:11px 16px;font-size:0.88rem;color:#e74c3c;transition:var(--transition)"><i class="fa-solid fa-right-from-bracket" style="width:16px"></i> Logout</a>
            </div>
          </div>

        <?php else: ?>
          <a href="<?= SITE_URL ?>/login.php" class="btn btn-outline btn-sm">Login</a>
          <a href="<?= SITE_URL ?>/login.php?mode=register" class="btn btn-primary btn-sm">Sign Up</a>
        <?php endif; ?>

        <!-- Burger (mobile) -->
        <button class="burger-btn" id="burgerBtn" aria-label="Menu">
          <span></span><span></span><span></span>
        </button>

      </div>
    </nav>
  </div>
</header>

<!-- ══════════════════════════════════════════
     MOBILE MENU
══════════════════════════════════════════ -->
<div class="mobile-menu" id="mobileMenu">
  <nav class="mobile-menu-nav">
    <a href="<?= SITE_URL ?>">Home</a>
    <a href="<?= SITE_URL ?>/blog.php">Blog</a>
    <a href="<?= SITE_URL ?>/categories.php">Categories</a>
    <a href="<?= SITE_URL ?>/about.php">About</a>
    <a href="<?= SITE_URL ?>/contact.php">Contact</a>
    <?php if (isLoggedIn()): ?>
    <a href="<?= (isAdmin() || isEditor() || isAuthor()) ? SITE_URL . '/author.php?id=' . (int)$_SESSION['user_id'] : SITE_URL . '/profile.php' ?>">My Profile</a>
    <a href="<?= SITE_URL ?>/my-memberships.php">👑 My Membership</a>
    <?php if (isAdmin() || isEditor() || isAuthor()): ?>
    <a href="<?= SITE_URL ?>/admin/">Dashboard</a>
    <?php endif; ?>
    <a href="<?= SITE_URL ?>/logout.php" style="color:#e74c3c">Logout</a>
    <?php else: ?>
    <a href="<?= SITE_URL ?>/login.php">Login</a>
    <a href="<?= SITE_URL ?>/login.php?mode=register">Sign Up</a>
    <?php endif; ?>
  </nav>
</div>

<!-- ══════════════════════════════════════════
     SEARCH OVERLAY
══════════════════════════════════════════ -->
<div class="search-overlay" id="searchOverlay">
  <button class="search-close" id="searchClose" aria-label="Close search">✕</button>
  <div class="search-box">
    <form action="<?= SITE_URL ?>/search.php" method="GET">
      <div class="search-input-wrap">
        <input type="text" name="q" class="search-input"
               placeholder="Search articles, topics, authors…"
               id="searchInput" autocomplete="off">
        <span id="headerSearchSpinner" style="display:none;position:absolute;right:52px;top:50%;transform:translateY(-50%)">
          <i class="fa-solid fa-circle-notch fa-spin" style="color:var(--pistachio-dark,#4a7c59);font-size:1rem"></i>
        </span>
        <button type="submit" class="search-submit-btn" aria-label="Search">
          <i class="fa-solid fa-magnifying-glass"></i>
        </button>
      </div>
    </form>

    <div id="headerSearchResults" style="display:none;margin-top:12px;background:var(--white,#fff);border-radius:16px;border:1.5px solid var(--border,#e8e3da);box-shadow:0 12px 40px rgba(0,0,0,.12);overflow:hidden;max-height:460px;overflow-y:auto;text-align:left"></div>
    <div id="headerSearchHint" style="margin-top:14px;font-size:0.82rem;color:rgba(255,255,255,.55);text-align:center">Type at least 2 characters to search</div>
  </div>
</div>

<script>
(function() {
  var input    = document.getElementById('searchInput');
  var results  = document.getElementById('headerSearchResults');
  var spinner  = document.getElementById('headerSearchSpinner');
  var hint     = document.getElementById('headerSearchHint');
  var timer    = null;
  var lastQ    = '';

  if (!input) return;

  input.addEventListener('input', function() {
    var q = input.value.trim();
    if (q.length < 2) {
      results.style.display = 'none';
      spinner.style.display = 'none';
      hint.style.display    = 'block';
      lastQ = '';
      return;
    }
    if (q === lastQ) return;
    hint.style.display    = 'none';
    spinner.style.display = 'inline-block';
    clearTimeout(timer);
    timer = setTimeout(function() { doSearch(q); }, 280);
  });

  function doSearch(q) {
    lastQ = q;
    fetch('<?= SITE_URL ?>/actions/live_search.php?q=' + encodeURIComponent(q))
      .then(function(r) { return r.json(); })
      .then(function(data) { spinner.style.display = 'none'; renderResults(data, q); })
      .catch(function() { spinner.style.display = 'none'; });
  }

  function hl(text, q) {
    var re = new RegExp('(' + q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi');
    return text.replace(re, '<mark style="background:rgba(135,174,115,.4);color:inherit;border-radius:3px;padding:0 2px">$1</mark>');
  }
  function escHtml(s) {
    return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }

  function renderResults(data, q) {
    var hasResults = data.results && data.results.length > 0;
    var hasAuthors = data.authors && data.authors.length > 0;

    if (!hasResults && !hasAuthors) {
      results.innerHTML = '<div style="padding:28px;text-align:center;color:var(--ink-muted)">'
        + '<div style="font-size:1.8rem;margin-bottom:8px">🔍</div>'
        + '<div style="font-weight:600;margin-bottom:4px;color:var(--ink)">No results for &ldquo;' + escHtml(q) + '&rdquo;</div>'
        + '<div style="font-size:0.82rem">Try different keywords or '
        + '<a href="<?= SITE_URL ?>/search.php?q=' + encodeURIComponent(q) + '" style="color:var(--pistachio-dark)">search full site</a>'
        + '</div></div>';
      results.style.display = 'block';
      return;
    }

    var html = '';

    if (hasAuthors) {
      html += '<div style="padding:8px 16px 4px;font-size:0.7rem;font-weight:700;text-transform:uppercase;letter-spacing:0.09em;color:var(--ink-muted);border-bottom:1px solid var(--border)">Authors</div>';
      data.authors.forEach(function(a) {
        html += '<a href="' + a.url + '" style="display:flex;gap:12px;align-items:center;padding:10px 16px;text-decoration:none;border-bottom:1px solid var(--border);transition:background .12s" onmouseover="this.style.background=\'var(--cream)\'" onmouseout="this.style.background=\'transparent\'">';
        html += '<div style="width:38px;height:38px;border-radius:50%;overflow:hidden;flex-shrink:0;background:var(--pistachio);display:flex;align-items:center;justify-content:center;font-weight:700;color:#fff;font-size:1rem">';
        if (a.image) { html += '<img src="' + a.image + '" style="width:100%;height:100%;object-fit:cover" alt="">'; }
        else { html += escHtml(a.name.charAt(0).toUpperCase()); }
        html += '</div>';
        html += '<div style="flex:1;min-width:0">';
        html += '<div style="font-size:0.88rem;font-weight:700;color:var(--ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + hl(escHtml(a.name), q) + '</div>';
        html += '<div style="font-size:0.73rem;margin-top:1px">';
        if (a.username) { html += '<span style="color:var(--pistachio-dark);font-weight:600">@' + hl(escHtml(a.username), q) + '</span> · '; }
        html += '<span style="color:var(--ink-muted)">' + a.role + ' · ' + a.posts + ' post' + (a.posts !== 1 ? 's' : '') + '</span>';
        html += '</div></div>';
        html += '<i class="fa-solid fa-arrow-right" style="color:var(--ink-muted);font-size:0.75rem;flex-shrink:0"></i>';
        html += '</a>';
      });
    }

    if (hasResults) {
      html += '<div style="padding:8px 16px 4px;font-size:0.7rem;font-weight:700;text-transform:uppercase;letter-spacing:0.09em;color:var(--ink-muted);border-bottom:1px solid var(--border)' + (hasAuthors ? ';margin-top:2px' : '') + '">Articles</div>';
      data.results.forEach(function(r) {
        html += '<a href="' + r.url + '" style="display:flex;gap:12px;align-items:center;padding:12px 16px;text-decoration:none;border-bottom:1px solid var(--border);transition:background .12s" onmouseover="this.style.background=\'var(--cream)\'" onmouseout="this.style.background=\'transparent\'">';
        html += '<div style="width:48px;height:38px;border-radius:7px;overflow:hidden;flex-shrink:0;background:var(--pistachio-pale)">';
        if (r.image) { html += '<img src="' + r.image + '" style="width:100%;height:100%;object-fit:cover">'; }
        else { html += '<div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;font-size:1.2rem">' + (r.cat_icon || '📄') + '</div>'; }
        html += '</div>';
        html += '<div style="flex:1;min-width:0">';
        html += '<div style="font-size:0.88rem;font-weight:700;color:var(--ink);overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + hl(r.title, q) + '</div>';
        html += '<div style="font-size:0.73rem;color:var(--ink-muted);margin-top:2px">';
        if (r.cat_name) html += '<span style="color:var(--pistachio-dark)">' + r.cat_icon + ' ' + r.cat_name + '</span> · ';
        html += r.author + ' · ' + r.date;
        html += '</div></div>';
        html += '<i class="fa-solid fa-arrow-right" style="color:var(--ink-muted);font-size:0.75rem;flex-shrink:0"></i>';
        html += '</a>';
      });
    }

    html += '<a href="<?= SITE_URL ?>/search.php?q=' + encodeURIComponent(q) + '" style="display:block;padding:11px 16px;text-align:center;font-size:0.83rem;font-weight:600;color:var(--pistachio-dark);text-decoration:none;background:var(--cream);transition:background .12s" onmouseover="this.style.background=\'var(--pistachio-pale)\'" onmouseout="this.style.background=\'var(--cream)\'">See all results for &ldquo;' + escHtml(q) + '&rdquo; →</a>';

    results.innerHTML = html;
    results.style.display = 'block';
  }

  document.getElementById('searchClose')?.addEventListener('click', function() {
    results.style.display = 'none';
    hint.style.display = 'block';
    lastQ = '';
  });
})();
</script>

<!-- Page content starts here -->