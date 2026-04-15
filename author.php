<?php
require_once 'config/database.php';

// Auto-create follows table
$conn->query("CREATE TABLE IF NOT EXISTS `author_follows` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `follower_id` INT NOT NULL,
  `following_id` INT NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_follow` (`follower_id`, `following_id`),
  INDEX idx_follower (`follower_id`),
  INDEX idx_following (`following_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Handle follow/unfollow AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    if (!isLoggedIn()) { echo json_encode(['error' => 'Login required']); exit; }
    $target_id  = (int)($_POST['author_id'] ?? 0);
    $current_id = (int)$_SESSION['user_id'];
    if ($target_id === $current_id || $target_id <= 0) { echo json_encode(['error' => 'Invalid']); exit; }
    $target_row = $conn->query("SELECT role, is_blocked FROM users WHERE id=$target_id")->fetch_assoc();
    if (!$target_row || (int)$target_row['is_blocked'] === 1) {
        echo json_encode(['error' => 'User not found']); exit;
    }
    if ($_POST['action'] === 'follow') {
        $current_role = $_SESSION['role'] ?? '';
        $is_current_staff = in_array($current_role, ['admin','editor','author'], true);
        if ($is_current_staff && $target_row['role'] === 'subscriber') {
            echo json_encode(['error' => 'Staff accounts cannot follow subscribers']); exit;
        }
    }

    if ($_POST['action'] === 'follow') {
        $result = $conn->query("INSERT IGNORE INTO author_follows (follower_id, following_id) VALUES ($current_id, $target_id)");
        $following = true;

        // Notify the followed author (only if this was a new follow, not a duplicate)
        if ($conn->affected_rows > 0) {
            $follower_name = $conn->query("SELECT name FROM users WHERE id=$current_id")->fetch_assoc()['name'] ?? 'Someone';
            $follower_name_esc = $conn->real_escape_string($follower_name);

            // Prevent duplicate: remove any existing unread new_follower notification from this same follower
            $conn->query("DELETE FROM user_notifications
                WHERE user_id=$target_id AND type='new_follower' AND is_read=0
                AND message LIKE '%|uid:$current_id'");

            $conn->query("INSERT INTO user_notifications (user_id, type, title, message, is_read, created_at)
                VALUES ($target_id, 'new_follower',
                        'New Follower',
                        '$follower_name_esc started following you|uid:$current_id',
                        0, NOW())");
        }
    } else {
        $conn->query("DELETE FROM author_follows WHERE follower_id=$current_id AND following_id=$target_id");
        $following = false;
    }
    $count = (int)$conn->query("
        SELECT COUNT(DISTINCT af.follower_id) as c
        FROM author_follows af
        JOIN users u ON u.id = af.follower_id
        WHERE af.following_id = $target_id AND u.is_blocked = 0
    ")->fetch_assoc()['c'];
    echo json_encode(['success' => true, 'following' => $following, 'followers' => (int)$count]);
    exit;
}

// Load author
$author_id = (int)($_GET['id'] ?? 0);
if (!$author_id) { header('Location: ' . SITE_URL . '/blog.php'); exit; }

// Ensure cover_image column exists
$conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS cover_image VARCHAR(255) DEFAULT NULL");

$author = $conn->query("SELECT * FROM users WHERE id=$author_id AND is_blocked=0")->fetch_assoc();
if (!$author || !in_array($author['role'], ['admin','editor','author'])) {
    header('Location: ' . SITE_URL . '/blog.php'); exit;
}

// Stats (use DISTINCT + active users so badges match follow lists)
$followers_count  = (int)$conn->query("
    SELECT COUNT(DISTINCT af.follower_id) as c
    FROM author_follows af
    JOIN users u ON u.id = af.follower_id
    WHERE af.following_id = $author_id AND u.is_blocked = 0
")->fetch_assoc()['c'];
$following_count  = (int)$conn->query("
    SELECT COUNT(DISTINCT af.following_id) as c
    FROM author_follows af
    JOIN users u ON u.id = af.following_id
    WHERE af.follower_id = $author_id AND u.is_blocked = 0
")->fetch_assoc()['c'];
$posts_count      = (int)$conn->query("SELECT COUNT(*) as c FROM posts WHERE author_id=$author_id AND status='published'")->fetch_assoc()['c'];
$total_views      = (int)($conn->query("SELECT COALESCE(SUM(views),0) as v FROM posts WHERE author_id=$author_id AND status='published'")->fetch_assoc()['v'] ?? 0);

// Is current user following this author?
$is_following = false;
$is_own_profile = isLoggedIn() && (int)$_SESSION['user_id'] === $author_id;
if (isLoggedIn() && !$is_own_profile) {
    $uid = (int)$_SESSION['user_id'];
    $chk = $conn->query("SELECT id FROM author_follows WHERE follower_id=$uid AND following_id=$author_id");
    $is_following = $chk && $chk->num_rows > 0;
}

// Membership data
$conn->query("CREATE TABLE IF NOT EXISTS membership_plans (
    id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL UNIQUE,
    title VARCHAR(200) DEFAULT 'Member', description TEXT, price DECIMAL(10,2) DEFAULT 0.00,
    currency VARCHAR(10) DEFAULT 'INR', upi_id VARCHAR(200) DEFAULT '',
    benefits TEXT DEFAULT '', is_active TINYINT(1) DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");
$conn->query("CREATE TABLE IF NOT EXISTS membership_subscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL, subscriber_id INT NOT NULL,
    plan_id INT NOT NULL, status ENUM('pending','active','expired','cancelled') DEFAULT 'pending',
    amount_paid DECIMAL(10,2), payment_ref VARCHAR(300), payment_method VARCHAR(100),
    started_at DATETIME DEFAULT NULL, expires_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_sub (author_id, subscriber_id)
)");
$membership_plan = $conn->query("SELECT * FROM membership_plans WHERE author_id=$author_id AND is_active=1")->fetch_assoc();
$viewer_membership = null;
if (isLoggedIn() && !$is_own_profile) {
    // Prioritise active > pending > other, then most recent
    $viewer_membership = $conn->query("SELECT * FROM membership_subscriptions
        WHERE author_id=$author_id AND subscriber_id=$uid
        ORDER BY FIELD(status,'active','pending','expired','cancelled'), created_at DESC
        LIMIT 1")->fetch_assoc();
}
$is_active_member = $viewer_membership && $viewer_membership['status'] === 'active';

// Filter & pagination
$filter   = $_GET['filter'] ?? 'latest';
$cat_filter = (int)($_GET['cat'] ?? 0);
$page_num  = max(1, (int)($_GET['page'] ?? 1));
$per_page  = 9;
$offset    = ($page_num - 1) * $per_page;

$where = "p.author_id=$author_id AND p.status='published'";
if ($cat_filter) $where .= " AND p.category_id=$cat_filter";
$order = match($filter) {
    'popular' => 'p.views DESC',
    'oldest'  => 'p.created_at ASC',
    default   => 'p.created_at DESC',
};

$total_filtered = (int)$conn->query("SELECT COUNT(*) as c FROM posts p WHERE $where")->fetch_assoc()['c'];
$total_pages    = ceil($total_filtered / $per_page);

$posts_q = $conn->query("
    SELECT p.*, c.name as cat_name, c.slug as cat_slug, c.icon as cat_icon
    FROM posts p
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE $where
    ORDER BY $order
    LIMIT $per_page OFFSET $offset
");
$posts = [];
while ($r = $posts_q->fetch_assoc()) $posts[] = $r;

// All categories this author has written in
$author_cats_q = $conn->query("
    SELECT DISTINCT c.id, c.name, c.slug, c.icon, COUNT(p.id) as cnt
    FROM posts p JOIN categories c ON p.category_id = c.id
    WHERE p.author_id=$author_id AND p.status='published'
    GROUP BY c.id ORDER BY cnt DESC
");
$author_cats = [];
while ($r = $author_cats_q->fetch_assoc()) $author_cats[] = $r;

$page_title = $author['name'] . ' — Author Profile';
$show_back_btn = true;
$extra_head = '<style>
/* ── Cover ───────────────────────────────────────────────── */
.ap-cover { height:220px; background:linear-gradient(135deg,#d4e8c8 0%,#b8d9a8 40%,#9cc88a 100%); position:relative; overflow:hidden; }
.ap-cover-img { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; }
.ap-cover-edit { position:absolute; bottom:16px; right:20px; background:rgba(0,0,0,0.45); color:#fff; border:none; border-radius:100px; padding:9px 20px; font-size:0.82rem; font-weight:600; cursor:pointer; display:flex; align-items:center; gap:6px; backdrop-filter:blur(4px); transition:background .2s; text-decoration:none; }
.ap-cover-edit:hover { background:rgba(0,0,0,0.65); color:#fff; }
.ap-cover-dots { position:absolute; inset:0; opacity:0.07; background-image:radial-gradient(circle,var(--pistachio-dark) 1.5px,transparent 1.5px); background-size:28px 28px; }
.ap-cover-glow { position:absolute; inset:0; background:radial-gradient(ellipse at 70% 50%,rgba(255,255,255,0.25) 0%,transparent 60%); }
/* ── Profile Header ──────────────────────────────────────── */
.ap-header-wrap { background:#fff; border-bottom:1px solid var(--border); }
.ap-header-row { display:flex; align-items:flex-end; gap:24px; padding-bottom:24px; }
/* ── Avatar ──────────────────────────────────────────────── */
.ap-avatar-col { flex-shrink:0; margin-top:-60px; position:relative; z-index:2; }
.ap-avatar-ring { width:120px; height:120px; border-radius:50%; border:4px solid #fff; box-shadow:0 4px 20px rgba(0,0,0,0.15); background:var(--pistachio); overflow:hidden; display:flex; align-items:center; justify-content:center; font-family:var(--font-display); font-size:2.8rem; font-weight:700; color:#fff; }
.ap-avatar-ring img { width:100%; height:100%; object-fit:cover; }
/* ── Info ────────────────────────────────────────────────── */
.ap-info-col { flex:1; min-width:0; padding-top:16px; }
.ap-name-row { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:6px; }
.ap-name { font-family:var(--font-display); font-size:1.7rem; font-weight:700; color:var(--ink); line-height:1.15; margin:0; }
.ap-role { display:inline-block; background:var(--pistachio-dark); color:#fff; font-size:0.68rem; font-weight:700; padding:3px 10px; border-radius:20px; text-transform:capitalize; letter-spacing:0.03em; }
.ap-bio { font-size:0.9rem; color:var(--ink-light); line-height:1.6; margin:0 0 14px; max-width:520px; }
/* ── Stats ───────────────────────────────────────────────── */
.ap-stats-row { display:flex; gap:28px; margin-bottom:16px; }
.ap-stat-num { font-family:var(--font-display); font-size:1.25rem; font-weight:700; color:var(--ink); display:block; line-height:1; }
.ap-stat-label { font-size:0.73rem; color:var(--ink-muted); margin-top:3px; display:block; }
/* ── Follow button ───────────────────────────────────────── */
.ap-follow-btn { display:inline-flex; align-items:center; gap:8px; padding:9px 24px; border-radius:50px; font-size:0.88rem; font-weight:600; cursor:pointer; transition:all .18s; font-family:var(--font-body); line-height:1; border:2px solid transparent; }
.ap-follow-btn.state-follow { background:var(--pistachio-dark); color:#fff; border-color:var(--pistachio-dark); }
.ap-follow-btn.state-follow:hover { background:var(--pistachio); border-color:var(--pistachio); box-shadow:0 4px 14px rgba(106,145,88,.35); transform:translateY(-1px); }
.ap-follow-btn.state-following { background:transparent; color:var(--pistachio-dark); border-color:var(--pistachio-dark); }
.ap-follow-btn.state-following:hover { background:#fff5f5; color:#c0392b; border-color:#e74c3c; }
/* ── Posts section ───────────────────────────────────────── */
.ap-posts-section { padding:32px 0 60px; }
.ap-filter-bar { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-bottom:28px; }
.ap-sort-tabs { display:flex; gap:4px; }
.ap-sort-tab { padding:8px 18px; border-radius:50px; font-size:0.85rem; font-weight:500; color:var(--ink-muted); text-decoration:none; border:1.5px solid transparent; transition:all .15s; }
.ap-sort-tab:hover { background:var(--cream); color:var(--ink); }
.ap-sort-tab.active { background:var(--pistachio-pale); color:var(--pistachio-dark); border-color:var(--pistachio-light); font-weight:600; }
.ap-cat-chips { display:flex; gap:6px; flex-wrap:wrap; }
.ap-cat-chip { display:inline-flex; align-items:center; gap:5px; padding:6px 14px; border-radius:50px; font-size:0.8rem; font-weight:500; text-decoration:none; transition:all .15s; border:1.5px solid var(--border); color:var(--ink-muted); }
.ap-cat-chip:hover { border-color:var(--pistachio-dark); color:var(--pistachio-dark); }
.ap-cat-chip.active { background:var(--pistachio-dark); color:#fff; border-color:var(--pistachio-dark); }
/* ── Empty / Pagination ──────────────────────────────────── */
.ap-empty { text-align:center; padding:60px 0; color:var(--ink-muted); }
.ap-empty-icon { font-size:3rem; margin-bottom:12px; }
.ap-pagination { display:flex; justify-content:center; gap:6px; margin-top:48px; }
.ap-pagination a, .ap-pagination span { width:38px; height:38px; display:flex; align-items:center; justify-content:center; border-radius:50%; font-size:0.88rem; font-weight:500; border:1.5px solid var(--border); color:var(--ink-muted); text-decoration:none; transition:all .15s; }
.ap-pagination a:hover { border-color:var(--pistachio-dark); color:var(--pistachio-dark); }
.ap-pagination span.cur { background:var(--pistachio-dark); color:#fff; border-color:var(--pistachio-dark); }
/* ── Responsive ──────────────────────────────────────────── */
@media(max-width:640px) {
  .ap-cover { height:140px; }
  .ap-avatar-col { margin-top:-44px; }
  .ap-avatar-ring { width:84px; height:84px; font-size:2rem; border-width:3px; }
  .ap-name { font-size:1.3rem; }
  .ap-stats-row { gap:18px; }
  .ap-header-row { gap:14px; }
}
</style>';
require_once 'includes/header.php';
?>

<!-- ── Cover ─────────────────────────────────────────── -->
<div class="ap-cover" style="width:100%;margin-left:0;margin-right:0;">
  <?php if (!empty($author['cover_image'])): ?>
    <img src="<?= UPLOADS_URL . htmlspecialchars($author['cover_image']) ?>" class="ap-cover-img" alt="Cover">
  <?php else: ?>
  <div class="ap-cover-dots"></div>
  <div class="ap-cover-glow"></div>
  <?php endif; ?>
  <?php if ($is_own_profile): ?>
    <a href="<?= SITE_URL ?>/profile.php#cover" class="ap-cover-edit">📷 Edit Cover</a>
  <?php endif; ?>
</div>

<!-- ── Profile Header ─────────────────────────────────── -->
<div class="ap-header-wrap">
  <div class="container">
    <div class="ap-header-row">

      <!-- Avatar -->
      <div class="ap-avatar-col">
        <div class="ap-avatar-ring">
          <?php if(!empty($author['profile_image'])): ?>
            <img src="<?= UPLOADS_URL.$author['profile_image'] ?>" alt="<?= htmlspecialchars($author['name']) ?>">
          <?php else: ?>
            <?= strtoupper(substr($author['name'],0,1)) ?>
          <?php endif; ?>
        </div>
      </div>

      <!-- Info -->
      <div class="ap-info-col">

        <!-- Name + role badge -->
        <div class="ap-name-row">
          <h1 class="ap-name"><?= htmlspecialchars($author['name']) ?></h1>
          <span class="ap-role"><?= htmlspecialchars($author['role']) ?></span>
        </div>
        <?php if(!empty($author['username'])): ?>
        <div style="font-size:0.88rem;color:var(--pistachio);font-weight:600;margin-bottom:10px;opacity:0.9">@<?= htmlspecialchars($author['username']) ?></div>
        <?php endif; ?>

        <!-- Bio -->
        <?php if(!empty($author['bio'])): ?>
        <p class="ap-bio"><?= nl2br(htmlspecialchars(strip_tags($author['bio']))) ?></p>
        <?php endif; ?>

        <!-- Stats -->
        <div class="ap-stats-row">
          <div class="ap-stat">
            <span class="ap-stat-num"><?= number_format($posts_count) ?></span>
            <span class="ap-stat-label">Posts</span>
          </div>
          <a class="ap-stat" href="<?= SITE_URL ?>/author-follows.php?id=<?= $author_id ?>&tab=followers"
             style="text-decoration:none;cursor:pointer"
             onmouseover="this.querySelector('.ap-stat-num').style.color='var(--pistachio-dark)'"
             onmouseout="this.querySelector('.ap-stat-num').style.color='var(--ink)'">
            <span class="ap-stat-num" id="followersCount"><?= number_format($followers_count) ?></span>
            <span class="ap-stat-label">Followers</span>
          </a>
          <a class="ap-stat" href="<?= SITE_URL ?>/author-follows.php?id=<?= $author_id ?>&tab=following"
             style="text-decoration:none;cursor:pointer"
             onmouseover="this.querySelector('.ap-stat-num').style.color='var(--pistachio-dark)'"
             onmouseout="this.querySelector('.ap-stat-num').style.color='var(--ink)'">
            <span class="ap-stat-num"><?= number_format($following_count) ?></span>
            <span class="ap-stat-label">Following</span>
          </a>
          <div class="ap-stat">
            <span class="ap-stat-num"><?= $total_views>=1000 ? round($total_views/1000,1).'K' : number_format($total_views) ?></span>
            <span class="ap-stat-label">Total Views</span>
          </div>
        </div>

        <!-- Action buttons -->
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
          <?php if($is_own_profile): ?>
            <a href="<?= SITE_URL ?>/profile.php" class="btn btn-outline btn-sm">✏️ Edit Profile</a>
            <a href="<?= SITE_URL ?>/admin/create-post.php" class="btn btn-primary btn-sm">✍️ New Post</a>
            <?php if ($membership_plan): ?>
            <a href="<?= SITE_URL ?>/admin/membership_admin.php" class="btn btn-sm"
               style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;border:none"><span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;min-width:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;flex-shrink:0;" title="Member"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span> My Membership</a>
            <?php endif; ?>
          <?php elseif(isLoggedIn()): ?>
            <button class="ap-follow-btn <?= $is_following ? 'state-following' : 'state-follow' ?>"
                    id="followBtn"
                    data-author="<?= $author_id ?>"
                    data-following="<?= $is_following ? '1' : '0' ?>">
              <span id="followIcon"><?= $is_following ? '✓' : '+' ?></span>
              <span id="followLabel"><?= $is_following ? 'Following' : 'Follow' ?></span>
            </button>
             <?php if ($is_active_member): ?>
                <a href="<?= SITE_URL ?>/member-exclusive.php?author=<?= $author_id ?>"
                  title="View exclusive members-only posts"
                  style="display:inline-flex;align-items:center;gap:6px;background:linear-gradient(135deg,#f59e0b,#d97706);
                          color:#fff;padding:8px 16px;border-radius:100px;font-size:0.85rem;font-weight:700;
                          text-decoration:none;transition:all .18s;box-shadow:0 3px 10px rgba(217,119,6,.3)"
                  onmouseover="this.style.transform='translateY(-1px)';this.style.boxShadow='0 6px 18px rgba(217,119,6,.45)'"
                  onmouseout="this.style.transform='none';this.style.boxShadow='0 3px 10px rgba(217,119,6,.3)'">
                  <span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;min-width:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;flex-shrink:0;" title="Member"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span>
                  Member <i class="fa-solid fa-arrow-right" style="font-size:0.65rem;opacity:.7;margin-left:2px"></i>
                </a>
              <button type="button" onclick="document.getElementById('cancelMemModalAuthor').style.display='flex'"
                style="display:inline-flex;align-items:center;gap:6px;background:transparent;color:#9ca3af;border:1.5px solid #e5e7eb;border-radius:100px;padding:8px 16px;font-size:0.8rem;font-weight:600;cursor:pointer;transition:all .2s;font-family:inherit;letter-spacing:.01em"
                onmouseover="this.style.background='#fef2f2';this.style.borderColor='#fca5a5';this.style.color='#ef4444'"
                onmouseout="this.style.background='transparent';this.style.borderColor='#e5e7eb';this.style.color='#9ca3af'">
                <i class="fa-solid fa-circle-xmark" style="font-size:0.82rem"></i> Cancel
              </button>

              <!-- Cancel Membership Modal — professional redesign -->
              <div id="cancelMemModalAuthor" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:99999;align-items:center;justify-content:center;padding:20px;backdrop-filter:blur(4px)">
                <div style="background:#fff;border-radius:24px;max-width:420px;width:100%;box-shadow:0 30px 80px rgba(0,0,0,0.2);overflow:hidden;animation:cancelModalIn .22s ease">

                  <!-- Red header -->
                  <div style="background:linear-gradient(135deg,#dc2626,#b91c1c);padding:28px 28px 22px;text-align:center">
                    <div style="width:52px;height:52px;border-radius:50%;background:rgba(255,255,255,.15);display:flex;align-items:center;justify-content:center;margin:0 auto 10px;font-size:1.5rem">🚫</div>
                    <div style="font-size:1.15rem;font-weight:800;color:#fff;margin-bottom:3px">Cancel Membership?</div>
                    <div style="font-size:0.78rem;color:rgba(255,255,255,.75)">This action cannot be undone</div>
                  </div>

                  <!-- Body -->
                  <div style="padding:22px 24px">
                    <!-- What you lose -->
                    <div style="background:#fafafa;border:1px solid #f3f4f6;border-radius:14px;padding:14px 16px;margin-bottom:14px">
                      <div style="font-size:0.7rem;font-weight:700;color:#9ca3af;text-transform:uppercase;letter-spacing:.07em;margin-bottom:10px">What you'll lose immediately</div>
                      <?php foreach (['Access to all exclusive members-only posts','Priority support from the author','Early access to new content'] as $loss): ?>
                      <div style="display:flex;align-items:center;gap:8px;padding:6px 0;font-size:0.84rem;color:#374151;border-bottom:1px solid #f3f4f6">
                        <i class="fa-solid fa-xmark" style="color:#dc2626;font-size:0.75rem;flex-shrink:0"></i><?= $loss ?>
                      </div>
                      <?php endforeach; ?>
                    </div>
                    <!-- No refund -->
                    <div style="display:flex;align-items:flex-start;gap:9px;background:#fef2f2;border:1px solid #fecaca;border-radius:12px;padding:11px 13px;margin-bottom:20px">
                      <i class="fa-solid fa-triangle-exclamation" style="color:#dc2626;font-size:0.85rem;margin-top:2px;flex-shrink:0"></i>
                      <div style="font-size:0.81rem;color:#991b1b;line-height:1.5"><strong>No refund</strong> for the remaining period. You can re-join anytime by making a new payment.</div>
                    </div>
                    <!-- Actions -->
                    <div style="display:flex;gap:10px">
                      <button type="button" onclick="document.getElementById('cancelMemModalAuthor').style.display='none'"
                        style="flex:1;padding:12px;border-radius:12px;border:1.5px solid #e5e7eb;background:#fff;font-size:0.88rem;font-weight:700;color:#374151;cursor:pointer;font-family:inherit;transition:all .15s"
                        onmouseover="this.style.background='#f9fafb'" onmouseout="this.style.background='#fff'">
                        Keep Membership
                      </button>
                      <form method="POST" action="<?= SITE_URL ?>/membership-checkout.php?author=<?= $author_id ?>" style="flex:1">
                        <input type="hidden" name="action" value="cancel_membership">
                        <button type="submit"
                          style="width:100%;padding:12px;border-radius:12px;border:none;background:linear-gradient(135deg,#dc2626,#b91c1c);color:#fff;font-size:0.88rem;font-weight:700;cursor:pointer;font-family:inherit;box-shadow:0 4px 12px rgba(220,38,38,.3);transition:all .15s"
                          onmouseover="this.style.transform='translateY(-1px)'" onmouseout="this.style.transform='none'">
                          Yes, Cancel Now
                        </button>
                      </form>
                    </div>
                  </div>
                </div>
              </div>
              <style>@keyframes cancelModalIn{from{opacity:0;transform:translateY(18px) scale(.96)}to{opacity:1;transform:none}}</style>
            <?php elseif ($viewer_membership && $viewer_membership['status'] === 'pending'): ?>
              <span style="display:inline-flex;align-items:center;gap:6px;background:#fef3c7;
                           color:#92400e;padding:8px 16px;border-radius:100px;font-size:0.85rem;font-weight:600;
                           border:1px solid #fde68a">
                ⏳ Pending
              </span>
            <?php elseif ($membership_plan): ?>
              <a id="joinBtn"
                 href="<?= SITE_URL ?>/membership-checkout.php?author=<?= $author_id ?>"
                 style="display:<?= $is_following ? 'inline-flex' : 'none' ?>;align-items:center;gap:6px;
                        background:linear-gradient(135deg,#1e3a1e,#3d7a3d);
                        color:#fff;padding:8px 18px;border-radius:100px;font-size:0.85rem;font-weight:700;
                        text-decoration:none;transition:opacity .15s,transform .2s"
                 onmouseover="this.style.opacity='.85'" onmouseout="this.style.opacity='1'">
                <span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;min-width:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;flex-shrink:0;" title="Member"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span> Join · ₹<?= number_format($membership_plan['price'],0) ?>/mo
              </a>
            <?php endif; ?>
          <?php else: ?>
            <a href="<?= SITE_URL ?>/login.php?redirect=<?= urlencode(SITE_URL.'/author.php?id='.$author_id) ?>"
               class="ap-follow-btn state-follow">
              <span>+</span><span>Follow</span>
            </a>
            <?php /* Join button hidden for guests — follow the author first to unlock membership */ ?>
          <?php endif; ?>
        </div>

      </div><!-- /.ap-info-col -->
    </div><!-- /.ap-header-row -->
  </div>
</div>

<!-- ── Posts Section ──────────────────────────────────── -->
<div class="ap-posts-section">
  <div class="container">

    <!-- Filter bar -->
    <div class="ap-filter-bar">
      <!-- Sort tabs -->
      <div class="ap-sort-tabs">
        <?php
        $base = SITE_URL.'/author.php?id='.$author_id;
        $cparam = $cat_filter ? '&cat='.$cat_filter : '';
        ?>
        <a href="<?= $base.$cparam ?>"                               class="ap-sort-tab <?= $filter==='latest' ?'active':'' ?>">🕐 Latest</a>
        <a href="<?= $base.'&filter=popular'.$cparam ?>"             class="ap-sort-tab <?= $filter==='popular'?'active':'' ?>">🔥 Popular</a>
        <a href="<?= $base.'&filter=oldest'.$cparam ?>"              class="ap-sort-tab <?= $filter==='oldest' ?'active':'' ?>">📅 Oldest</a>
      </div>

      <!-- Category chips -->
      <?php if(!empty($author_cats)):
        $max_chips  = 6;
        $active_cat = null;
        $pool       = [];
        foreach ($author_cats as $ac) {
          if ($cat_filter && $ac['id'] === $ac['id'] && $cat_filter === $ac['id']) { $active_cat = $ac; }
          else { $pool[] = $ac; }
        }
        // Recalculate active correctly
        $active_cat = null;
        $pool = [];
        foreach ($author_cats as $ac) {
          if ($cat_filter && (int)$ac['id'] === (int)$cat_filter) { $active_cat = $ac; }
          else { $pool[] = $ac; }
        }
        $slots   = $active_cat ? $max_chips - 1 : $max_chips;
        $visible = array_slice($pool, 0, $slots);
        if ($active_cat) array_unshift($visible, $active_cat);
        $hidden  = array_slice($pool, $slots); // categories not in $visible
        $hidden_count = count($hidden);
      ?>
      <div class="ap-cat-chips" id="apCatChips">
        <a href="<?= $base.'&filter='.$filter ?>" class="ap-cat-chip <?= !$cat_filter?'active':'' ?>">All</a>
        <?php foreach($visible as $ac): ?>
        <a href="<?= $base.'&filter='.$filter.'&cat='.$ac['id'] ?>"
           class="ap-cat-chip <?= $cat_filter===$ac['id']?'active':'' ?>">
          <?= htmlspecialchars($ac['icon']??'') ?> <?= htmlspecialchars($ac['name']) ?>
          <span style="opacity:.55">(<?= $ac['cnt'] ?>)</span>
        </a>
        <?php endforeach; ?>
        <?php foreach($hidden as $ac): ?>
        <a href="<?= $base.'&filter='.$filter.'&cat='.$ac['id'] ?>"
           class="ap-cat-chip ap-cat-extra <?= $cat_filter===$ac['id']?'active':'' ?>"
           style="display:none">
          <?= htmlspecialchars($ac['icon']??'') ?> <?= htmlspecialchars($ac['name']) ?>
          <span style="opacity:.55">(<?= $ac['cnt'] ?>)</span>
        </a>
        <?php endforeach; ?>
        <?php if($hidden_count > 0): ?>
        <button type="button" id="apCatMoreBtn" class="ap-cat-chip"
          style="flex-shrink:0;cursor:pointer;border-style:dashed;background:none;font-family:inherit"
          onclick="
            var extras = document.querySelectorAll('.ap-cat-extra');
            var chips  = document.getElementById('apCatChips');
            var btn    = document.getElementById('apCatMoreBtn');
            var expanded = btn.dataset.expanded === '1';
            extras.forEach(function(el){ el.style.display = expanded ? 'none' : 'inline-flex'; });
            chips.style.flexWrap  = expanded ? 'nowrap' : 'wrap';
            chips.style.overflow  = expanded ? 'hidden' : 'visible';
            btn.textContent       = expanded ? '+<?= $hidden_count ?> more' : 'Show less';
            btn.dataset.expanded  = expanded ? '0' : '1';
          "
          data-expanded="0">+<?= $hidden_count ?> more</button>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- Posts grid -->
    <?php if(empty($posts)): ?>
    <div class="ap-empty">
      <div class="ap-empty-icon">📝</div>
      <p>No posts found<?= $cat_filter?' in this category':'' ?>.</p>
    </div>
    <?php else: ?>
    <div class="posts-grid">
      <?php foreach($posts as $post): ?>
      <article class="post-card animate-fade-up">
        <div class="post-card-image">
          <?php if(!empty($post['featured_image'])): ?>
            <img src="<?= UPLOADS_URL.$post['featured_image'] ?>" alt="<?= htmlspecialchars($post['title']) ?>" loading="lazy">
          <?php else: ?>
            <div class="post-card-image-placeholder"><?= htmlspecialchars($post['cat_icon']??'📄') ?></div>
          <?php endif; ?>
        </div>
        <div class="post-card-body">
          <div class="post-card-meta">
            <?php if(!empty($post['cat_name'])): ?>
              <span class="post-card-cat"><?= htmlspecialchars($post['cat_icon']??'') ?> <?= htmlspecialchars($post['cat_name']) ?></span>
            <?php endif; ?>
            <span><?= readingTime($post['content']) ?></span>
          </div>
          <h3 class="post-card-title">
            <a href="<?= SITE_URL ?>/post.php?slug=<?= $post['slug'] ?>"><?= htmlspecialchars($post['title']) ?></a>
          </h3>
          <?php if(!empty($post['is_members_only'])): ?>
          <div style="margin-bottom:6px;">
          <span style="display:inline-flex;align-items:center;gap:5px;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:4px 12px 4px 8px;border-radius:100px;font-size:0.78rem;font-weight:700;"><span style="display:inline-flex;align-items:center;justify-content:center;width:16px;height:16px;min-width:16px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);flex-shrink:0;box-shadow:0 1px 3px rgba(0,0,0,0.15);"><i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff;line-height:1;"></i></span> Members</span>
          </div>
          <?php endif; ?>
          <p class="post-card-excerpt">
            <?= htmlspecialchars(substr(strip_tags($post['excerpt']??$post['content']),0,115)) ?>...
          </p>
          <div class="post-card-footer">
            <span style="font-size:0.82rem;color:var(--ink-muted)"><?= date('M j, Y', strtotime($post['created_at'])) ?></span>
            <span style="font-size:0.82rem;color:var(--ink-faint)">👁 <?= number_format($post['views']) ?></span>
          </div>
        </div>
      </article>
      <?php endforeach; ?>
    </div>

    <!-- Pagination -->
    <?php if($total_pages > 1): ?>
    <div class="ap-pagination">
      <?php
      $pp = $base.'&filter='.$filter.($cat_filter?'&cat='.$cat_filter:'');
      for($i=1;$i<=$total_pages;$i++):
      ?>
        <?php if($i===$page_num): ?><span class="cur"><?= $i ?></span>
        <?php else: ?><a href="<?= $pp.'&page='.$i ?>"><?= $i ?></a><?php endif; ?>
      <?php endfor; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

  </div>
</div>

<script>
(function(){
  const btn = document.getElementById('followBtn');
  if (!btn) return;

  // Hover: show "Unfollow" text when currently following
  btn.addEventListener('mouseenter', function() {
    if (this.dataset.following === '1') {
      document.getElementById('followIcon').textContent  = '✕';
      document.getElementById('followLabel').textContent = 'Unfollow';
    }
  });
  btn.addEventListener('mouseleave', function() {
    if (this.dataset.following === '1') {
      document.getElementById('followIcon').textContent  = '✓';
      document.getElementById('followLabel').textContent = 'Following';
    }
  });

  btn.addEventListener('click', async function() {
    const authorId  = this.dataset.author;
    const following = this.dataset.following === '1';
    const action    = following ? 'unfollow' : 'follow';

    btn.disabled = true; btn.style.opacity = '0.65';
    try {
      const fd = new FormData();
      fd.append('action', action);
      fd.append('author_id', authorId);
      const res  = await fetch(window.location.href, { method:'POST', body:fd });
      const data = await res.json();
      if (data.success) {
        const now = data.following;
        btn.dataset.following = now ? '1' : '0';
        btn.className = 'ap-follow-btn ' + (now ? 'state-following' : 'state-follow');
        document.getElementById('followIcon').textContent  = now ? '✓' : '+';
        document.getElementById('followLabel').textContent = now ? 'Following' : 'Follow';
        document.getElementById('followersCount').textContent = data.followers.toLocaleString();

        // Instantly show/hide Join button
        const joinBtn = document.getElementById('joinBtn');
        if (joinBtn) {
          if (now) {
            joinBtn.style.display = 'inline-flex';
            joinBtn.style.transform = 'scale(1.05)';
            setTimeout(() => joinBtn.style.transform = 'scale(1)', 200);
          } else {
            joinBtn.style.transform = 'scale(0.9)';
            joinBtn.style.opacity = '0';
            setTimeout(() => { joinBtn.style.display = 'none'; joinBtn.style.opacity = '1'; joinBtn.style.transform = 'scale(1)'; }, 200);
          }
        }
      }
    } catch(e) { console.error(e); }
    btn.disabled = false; btn.style.opacity = '1';
  });
})();
</script>

<?php require_once 'includes/footer.php'; ?>
