<?php
require_once 'config/database.php';

$author_id = (int)($_GET['author'] ?? 0);
if (!$author_id) { header('Location: ' . SITE_URL . '/blog.php'); exit; }

$author = $conn->query("SELECT * FROM users WHERE id=$author_id AND is_blocked=0")->fetch_assoc();
if (!$author || !in_array($author['role'], ['admin','editor','author'])) {
    header('Location: ' . SITE_URL . '/blog.php'); exit;
}

// ── Access check ──────────────────────────────────────────────────────────────
$is_active_member = false;
$viewer_membership = null;

if (!isLoggedIn()) {
    // Redirect to login, then back here
    header('Location: ' . SITE_URL . '/login.php?redirect=' . urlencode('member-exclusive.php?author=' . $author_id));
    exit;
}

$uid = (int)$_SESSION['user_id'];
$is_own_profile = ($uid === $author_id);

if ($is_own_profile || isAdmin() || isEditor()) {
    // Author themselves + admins/editors can always see exclusive posts
    $is_active_member = true;
} else {
    $viewer_membership = $conn->query("SELECT * FROM membership_subscriptions
        WHERE author_id=$author_id AND subscriber_id=$uid AND status='active'
        LIMIT 1")->fetch_assoc();
    $is_active_member = (bool)$viewer_membership;
}

// ── Membership plan info ──────────────────────────────────────────────────────
$membership_plan = $conn->query("SELECT * FROM membership_plans WHERE author_id=$author_id AND is_active=1")->fetch_assoc();

// ── Load exclusive posts ──────────────────────────────────────────────────────
$filter   = $_GET['filter'] ?? 'latest';
$page_num = max(1, (int)($_GET['page'] ?? 1));
$per_page = 9;
$offset   = ($page_num - 1) * $per_page;

$order = match($filter) {
    'popular' => 'p.views DESC',
    'oldest'  => 'p.created_at ASC',
    default   => 'p.created_at DESC',
};

$exclusive_total = 0;
$posts = [];
$total_pages = 1;

if ($is_active_member) {
    $exclusive_total = (int)$conn->query("
        SELECT COUNT(*) as c FROM posts p
        WHERE p.author_id=$author_id AND p.status='published' AND p.is_members_only=1
    ")->fetch_assoc()['c'];

    $total_pages = max(1, ceil($exclusive_total / $per_page));
    $page_num    = min($page_num, $total_pages);
    $offset      = ($page_num - 1) * $per_page;

    $posts_q = $conn->query("
        SELECT p.*, c.name as cat_name, c.slug as cat_slug, c.icon as cat_icon
        FROM posts p
        LEFT JOIN categories c ON p.category_id = c.id
        WHERE p.author_id=$author_id AND p.status='published' AND p.is_members_only=1
        ORDER BY $order
        LIMIT $per_page OFFSET $offset
    ");
    while ($r = $posts_q->fetch_assoc()) $posts[] = $r;
}

// ── Author stats ──────────────────────────────────────────────────────────────
$plan_benefits = $membership_plan
    ? array_filter(array_map('trim', explode("\n", $membership_plan['benefits'] ?? '')))
    : [];

$page_title = 'Exclusive Content · ' . $author['name'];
require_once 'includes/header.php';
?>

<style>
/* ── Page layout ─────────────────────────────────────────────────────── */
.excl-wrap { max-width: 1100px; margin: 0 auto; padding: 0 20px 80px; }

/* ── Hero banner ─────────────────────────────────────────────────────── */
.excl-hero {
  background: linear-gradient(135deg, #1e3a1e 0%, #2d5a2d 55%, #3a7a3a 100%);
  padding: 48px 0 0;
  position: relative;
  overflow: hidden;
  margin-bottom: 0;
}
.excl-hero::before {
  content: '';
  position: absolute;
  inset: 0;
  background-image: radial-gradient(circle, rgba(255,255,255,.06) 1.5px, transparent 1.5px);
  background-size: 28px 28px;
}
.excl-hero::after {
  content: '';
  position: absolute;
  top: -80px; right: -80px;
  width: 320px; height: 320px;
  border-radius: 50%;
  background: rgba(255,255,255,.04);
  pointer-events: none;
}

.excl-hero-inner {
  position: relative;
  z-index: 1;
  max-width: 1100px;
  margin: 0 auto;
  padding: 0 20px 36px;
}

.excl-hero-top {
  display: flex;
  align-items: center;
  gap: 20px;
  margin-bottom: 28px;
  flex-wrap: wrap;
}

.excl-author-avatar {
  width: 64px; height: 64px;
  border-radius: 50%;
  border: 3px solid rgba(255,255,255,.3);
  overflow: hidden;
  background: #3a7a3a;
  display: flex; align-items: center; justify-content: center;
  font-size: 1.6rem; font-weight: 700; color: #fff;
  flex-shrink: 0;
}
.excl-author-avatar img { width: 100%; height: 100%; object-fit: cover; }

.excl-hero-title {
  font-size: clamp(1.6rem, 4vw, 2.4rem);
  font-weight: 800;
  color: #fff;
  margin: 0 0 4px;
  font-family: var(--font-display);
}
.excl-hero-sub {
  font-size: 0.9rem;
  color: rgba(255,255,255,.65);
}

/* ── Gold member badge ───────────────────────────────────────────────── */
.excl-member-badge {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  background: linear-gradient(135deg, #d97706, #f59e0b);
  color: #fff;
  font-size: 0.78rem;
  font-weight: 800;
  padding: 5px 14px;
  border-radius: 100px;
  text-transform: uppercase;
  letter-spacing: .06em;
  box-shadow: 0 3px 12px rgba(217,119,6,.45);
}
.excl-member-badge-star {
  width: 16px; height: 16px;
  border-radius: 50%;
  background: rgba(255,255,255,.25);
  display: flex; align-items: center; justify-content: center;
  font-size: 0.5rem;
}

/* ── Stats strip ─────────────────────────────────────────────────────── */
.excl-stats-strip {
  display: flex;
  gap: 0;
  background: rgba(255,255,255,.08);
  border: 1px solid rgba(255,255,255,.12);
  border-radius: 16px;
  overflow: hidden;
  width: fit-content;
}
.excl-stat {
  padding: 14px 24px;
  text-align: center;
  border-right: 1px solid rgba(255,255,255,.1);
}
.excl-stat:last-child { border-right: none; }
.excl-stat-num   { font-size: 1.4rem; font-weight: 800; color: #fff; display: block; line-height: 1; font-family: var(--font-display); }
.excl-stat-label { font-size: 0.68rem; color: rgba(255,255,255,.55); text-transform: uppercase; letter-spacing: .06em; margin-top: 3px; display: block; }

/* ── Tab bar (sticky) ────────────────────────────────────────────────── */
.excl-tabbar {
  background: #fff;
  border-bottom: 1px solid var(--border);
  position: sticky;
  top: 0;
  z-index: 50;
  box-shadow: 0 2px 12px rgba(0,0,0,.06);
}
.excl-tabbar-inner {
  max-width: 1100px;
  margin: 0 auto;
  padding: 0 20px;
  display: flex;
  align-items: center;
  gap: 4px;
  overflow-x: auto;
  scrollbar-width: none;
}
.excl-tabbar-inner::-webkit-scrollbar { display: none; }
.excl-tab {
  display: inline-flex; align-items: center; gap: 6px;
  padding: 14px 18px;
  font-size: 0.85rem; font-weight: 600;
  color: var(--ink-muted);
  text-decoration: none;
  border-bottom: 2.5px solid transparent;
  white-space: nowrap;
  transition: all .15s;
}
.excl-tab:hover  { color: var(--ink); border-bottom-color: var(--border); }
.excl-tab.active { color: var(--pistachio-dark); border-bottom-color: var(--pistachio-dark); }
.excl-tabbar-author-link {
  margin-left: auto;
  display: inline-flex; align-items: center; gap: 6px;
  padding: 8px 16px;
  border-radius: 100px;
  font-size: 0.8rem; font-weight: 600;
  color: var(--pistachio-dark);
  text-decoration: none;
  border: 1.5px solid var(--pistachio-light);
  transition: all .15s;
  white-space: nowrap;
  flex-shrink: 0;
}
.excl-tabbar-author-link:hover { background: var(--pistachio-pale); }

/* ── Posts grid ──────────────────────────────────────────────────────── */
.excl-posts-section { padding: 36px 0 0; }

/* ── Empty state ─────────────────────────────────────────────────────── */
.excl-empty {
  text-align: center;
  padding: 80px 24px;
  background: var(--cream);
  border-radius: 24px;
  border: 1.5px dashed var(--border);
  margin-top: 32px;
}
.excl-empty-icon { font-size: 3.5rem; margin-bottom: 16px; }
.excl-empty-title { font-size: 1.3rem; font-weight: 700; color: var(--ink); margin-bottom: 8px; }
.excl-empty-desc  { font-size: 0.9rem; color: var(--ink-muted); max-width: 380px; margin: 0 auto 24px; line-height: 1.6; }

/* ── Paywall (non-members) ───────────────────────────────────────────── */
.excl-paywall {
  max-width: 560px;
  margin: 60px auto;
  text-align: center;
  background: #fff;
  border-radius: 28px;
  border: 1.5px solid var(--border);
  overflow: hidden;
  box-shadow: 0 12px 40px rgba(0,0,0,.08);
}
.excl-paywall-top {
  background: linear-gradient(135deg, #1e3a1e, #3a7a3a);
  padding: 40px 36px 36px;
}
.excl-paywall-icon {
  width: 72px; height: 72px;
  border-radius: 50%;
  background: rgba(255,255,255,.12);
  display: flex; align-items: center; justify-content: center;
  margin: 0 auto 16px;
  font-size: 1.8rem;
  border: 2px solid rgba(255,255,255,.2);
}
.excl-paywall-title { font-size: 1.5rem; font-weight: 800; color: #fff; margin-bottom: 8px; }
.excl-paywall-sub   { font-size: 0.9rem; color: rgba(255,255,255,.7); line-height: 1.6; }
.excl-paywall-body  { padding: 28px 32px 32px; }
.excl-paywall-price {
  font-size: 2.4rem; font-weight: 900;
  color: var(--ink);
  font-family: var(--font-display);
  margin-bottom: 4px;
  line-height: 1;
}
.excl-paywall-price span { font-size: 1rem; font-weight: 500; color: var(--ink-muted); }
.excl-paywall-benefits {
  text-align: left;
  margin: 20px 0 24px;
}
.excl-paywall-benefit {
  display: flex; align-items: flex-start; gap: 10px;
  padding: 8px 0;
  font-size: 0.88rem; color: var(--ink);
  border-bottom: 1px solid var(--border);
}
.excl-paywall-benefit:last-child { border-bottom: none; }
.excl-paywall-benefit-check {
  width: 20px; height: 20px;
  border-radius: 50%;
  background: var(--pistachio-pale);
  color: var(--pistachio-dark);
  display: flex; align-items: center; justify-content: center;
  font-size: 0.6rem; flex-shrink: 0; margin-top: 1px;
}
.excl-join-btn {
  display: flex; align-items: center; justify-content: center; gap: 8px;
  width: 100%; padding: 15px;
  border-radius: 16px; border: none;
  background: linear-gradient(135deg, #1e3a1e, #3a7a3a);
  color: #fff; font-size: 1rem; font-weight: 800;
  text-decoration: none; cursor: pointer;
  transition: all .2s;
  box-shadow: 0 4px 16px rgba(30,58,30,.3);
}
.excl-join-btn:hover {
  transform: translateY(-2px);
  box-shadow: 0 8px 24px rgba(30,58,30,.4);
  color: #fff;
}

/* ── Post card enhanced ──────────────────────────────────────────────── */
.excl-post-card {
  background: #fff;
  border: 1.5px solid var(--border);
  border-radius: 20px;
  overflow: hidden;
  transition: transform .2s, box-shadow .2s;
  display: flex;
  flex-direction: column;
}
.excl-post-card:hover {
  transform: translateY(-3px);
  box-shadow: 0 12px 32px rgba(0,0,0,.1);
  border-color: var(--pistachio-light);
}
.excl-card-img {
  height: 180px;
  overflow: hidden;
  background: var(--pistachio-pale);
  position: relative;
}
.excl-card-img img { width: 100%; height: 100%; object-fit: cover; transition: transform .4s; }
.excl-post-card:hover .excl-card-img img { transform: scale(1.04); }
.excl-card-img-placeholder {
  width: 100%; height: 100%;
  display: flex; align-items: center; justify-content: center;
  font-size: 2.5rem;
  background: linear-gradient(135deg, var(--pistachio-pale), #e8f5e9);
}
.excl-members-ribbon {
  position: absolute;
  top: 12px; right: 12px;
  display: inline-flex; align-items: center; gap: 5px;
  background: linear-gradient(135deg, #d97706, #f59e0b);
  color: #fff;
  font-size: 0.7rem; font-weight: 800;
  padding: 4px 10px 4px 7px;
  border-radius: 100px;
  box-shadow: 0 3px 10px rgba(217,119,6,.4);
  letter-spacing: .03em;
}

.excl-card-body { padding: 18px 20px 20px; flex: 1; display: flex; flex-direction: column; }
.excl-card-cat  {
  display: inline-flex; align-items: center; gap: 5px;
  font-size: 0.72rem; font-weight: 700;
  color: var(--pistachio-dark);
  text-transform: uppercase; letter-spacing: .06em;
  margin-bottom: 8px;
}
.excl-card-title {
  font-size: 1rem; font-weight: 700; color: var(--ink);
  line-height: 1.4; margin-bottom: 8px;
  font-family: var(--font-display);
}
.excl-card-title a { text-decoration: none; color: inherit; }
.excl-card-title a:hover { color: var(--pistachio-dark); }
.excl-card-excerpt { font-size: 0.83rem; color: var(--ink-muted); line-height: 1.6; flex: 1; }
.excl-card-footer {
  display: flex; justify-content: space-between; align-items: center;
  margin-top: 14px;
  padding-top: 12px;
  border-top: 1px solid var(--border);
  font-size: 0.78rem; color: var(--ink-muted);
}

/* ── Pagination ──────────────────────────────────────────────────────── */
.excl-pagination {
  display: flex; justify-content: center; gap: 6px;
  margin-top: 52px;
}
.excl-pagination a, .excl-pagination span {
  width: 40px; height: 40px;
  display: flex; align-items: center; justify-content: center;
  border-radius: 50%; font-size: 0.88rem; font-weight: 600;
  border: 1.5px solid var(--border);
  color: var(--ink-muted); text-decoration: none;
  transition: all .15s;
}
.excl-pagination a:hover { border-color: var(--pistachio-dark); color: var(--pistachio-dark); background: var(--pistachio-pale); }
.excl-pagination span.cur { background: var(--pistachio-dark); color: #fff; border-color: var(--pistachio-dark); }

/* ── Dark mode ───────────────────────────────────────────────────────── */
[data-theme="dark"] .excl-tabbar { background: #181c26; border-bottom-color: #252b35; }
[data-theme="dark"] .excl-tab { color: #8a94a6; }
[data-theme="dark"] .excl-tab.active { color: #8fbc74; border-bottom-color: #8fbc74; }
[data-theme="dark"] .excl-tabbar-author-link { color: #8fbc74; border-color: rgba(143,188,116,.3); }
[data-theme="dark"] .excl-tabbar-author-link:hover { background: rgba(143,188,116,.1); }
[data-theme="dark"] .excl-post-card { background: #181c26; border-color: #252b35; }
[data-theme="dark"] .excl-post-card:hover { border-color: rgba(143,188,116,.4); box-shadow: 0 12px 32px rgba(0,0,0,.3); }
[data-theme="dark"] .excl-card-title { color: #e2e8f0; }
[data-theme="dark"] .excl-card-excerpt { color: #8a94a6; }
[data-theme="dark"] .excl-card-footer { border-top-color: #252b35; color: #5e6878; }
[data-theme="dark"] .excl-card-img-placeholder { background: linear-gradient(135deg, #0d2010, #132d1a); }
[data-theme="dark"] .excl-empty { background: #10141b; border-color: #252b35; }
[data-theme="dark"] .excl-paywall { background: #181c26; border-color: #252b35; }
[data-theme="dark"] .excl-paywall-body { background: #181c26; }
[data-theme="dark"] .excl-paywall-benefit { color: #d0d7e2; border-bottom-color: #252b35; }
[data-theme="dark"] .excl-paywall-benefit-check { background: rgba(143,188,116,.12); color: #8fbc74; }
[data-theme="dark"] .excl-paywall-price { color: #e2e8f0; }

@media (max-width: 640px) {
  .excl-hero-inner { padding: 0 16px 28px; }
  .excl-stats-strip { width: 100%; }
  .excl-stat { padding: 12px 16px; flex: 1; }
  .excl-paywall-top { padding: 28px 20px 24px; }
  .excl-paywall-body { padding: 20px; }
}
</style>

<!-- ── Hero ───────────────────────────────────────────────────────────── -->
<div class="excl-hero">
  <div class="excl-hero-inner">

    <a href="<?= SITE_URL ?>/author.php?id=<?= $author_id ?>"
       style="display:inline-flex;align-items:center;gap:6px;color:rgba(255,255,255,.6);text-decoration:none;font-size:0.82rem;font-weight:500;margin-bottom:20px;transition:color .15s"
       onmouseover="this.style.color='rgba(255,255,255,.9)'" onmouseout="this.style.color='rgba(255,255,255,.6)'">
      <i class="fa-solid fa-arrow-left" style="font-size:0.72rem"></i> Back to <?= htmlspecialchars($author['name']) ?>'s profile
    </a>

    <div class="excl-hero-top">
      <div class="excl-author-avatar">
        <?php if (!empty($author['profile_image'])): ?>
          <img src="<?= UPLOADS_URL . htmlspecialchars($author['profile_image']) ?>" alt="">
        <?php else: ?>
          <?= strtoupper(substr($author['name'], 0, 1)) ?>
        <?php endif; ?>
      </div>
      <div>
        <div class="excl-hero-title">Exclusive Content</div>
        <div class="excl-hero-sub">
          Members-only posts by <strong style="color:rgba(255,255,255,.9)"><?= htmlspecialchars($author['name']) ?></strong>
        </div>
      </div>
      <?php if ($is_active_member && !$is_own_profile): ?>
      <div class="excl-member-badge">
        <span class="excl-member-badge-star"><i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff"></i></span>
        Active Member
      </div>
      <?php endif; ?>
    </div>

    <?php if ($is_active_member): ?>
    <div class="excl-stats-strip">
      <div class="excl-stat">
        <span class="excl-stat-num"><?= $exclusive_total ?></span>
        <span class="excl-stat-label">Exclusive Posts</span>
      </div>
      <?php if ($membership_plan): ?>
      <div class="excl-stat">
        <span class="excl-stat-num">₹<?= number_format($membership_plan['price'], 0) ?></span>
        <span class="excl-stat-label">Monthly</span>
      </div>
      <?php endif; ?>
      <?php if ($viewer_membership && $viewer_membership['expires_at']): ?>
      <div class="excl-stat">
        <span class="excl-stat-num"><?= date('d M', strtotime($viewer_membership['expires_at'])) ?></span>
        <span class="excl-stat-label">Renews On</span>
      </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

  </div>
</div>

<!-- ── Sticky Tab Bar ─────────────────────────────────────────────────── -->
<?php if ($is_active_member): ?>
<div class="excl-tabbar">
  <div class="excl-tabbar-inner">
    <?php
    $base_url = SITE_URL . '/member-exclusive.php?author=' . $author_id;
    ?>
    <a href="<?= $base_url ?>"                       class="excl-tab <?= $filter==='latest' ?'active':'' ?>">🕐 Latest</a>
    <a href="<?= $base_url ?>&filter=popular"        class="excl-tab <?= $filter==='popular'?'active':'' ?>">🔥 Popular</a>
    <a href="<?= $base_url ?>&filter=oldest"         class="excl-tab <?= $filter==='oldest' ?'active':'' ?>">📅 Oldest</a>
    <a href="<?= SITE_URL ?>/author.php?id=<?= $author_id ?>" class="excl-tabbar-author-link">
      <i class="fa-solid fa-user" style="font-size:0.75rem"></i> View Full Profile
    </a>
  </div>
</div>
<?php endif; ?>

<!-- ── Content ────────────────────────────────────────────────────────── -->
<div class="excl-wrap">

  <?php if (!$is_active_member): ?>
  <!-- ── PAYWALL ── -->
  <div class="excl-paywall">
    <div class="excl-paywall-top">
      <div class="excl-paywall-icon">🔒</div>
      <div class="excl-paywall-title">Members Only</div>
      <div class="excl-paywall-sub">
        Join <?= htmlspecialchars($author['name']) ?>'s membership to unlock exclusive posts and premium content.
      </div>
    </div>
    <div class="excl-paywall-body">
      <?php if ($membership_plan): ?>
      <div class="excl-paywall-price">
        ₹<?= number_format($membership_plan['price'], 0) ?>
        <span>/month</span>
      </div>
      <?php if ($membership_plan['title']): ?>
      <div style="font-size:0.82rem;color:var(--ink-muted);margin-bottom:16px"><?= htmlspecialchars($membership_plan['title']) ?></div>
      <?php endif; ?>
      <?php if (!empty($plan_benefits)): ?>
      <div class="excl-paywall-benefits">
        <?php foreach ($plan_benefits as $benefit): ?>
        <div class="excl-paywall-benefit">
          <div class="excl-paywall-benefit-check">
            <i class="fa-solid fa-check" style="font-size:0.55rem"></i>
          </div>
          <?= htmlspecialchars($benefit) ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php $checkout_url = SITE_URL . '/membership-checkout.php?author=' . $author_id; ?>
      <a href="<?= $checkout_url ?>" class="excl-join-btn">
        <i class="fa-solid fa-star" style="color:#fbbf24;font-size:0.9rem"></i>
        Join for ₹<?= number_format($membership_plan['price'], 0) ?>/month
      </a>
      <?php else: ?>
      <div style="text-align:center;padding:24px 0;color:var(--ink-muted);font-size:0.9rem">
        <div style="font-size:2rem;margin-bottom:12px">🚫</div>
        This author hasn't set up a membership plan yet.
      </div>
      <?php endif; ?>
      <div style="text-align:center;margin-top:16px;font-size:0.78rem;color:var(--ink-muted)">
        <i class="fa-solid fa-lock" style="color:var(--pistachio-dark);margin-right:4px"></i>
        Cancel anytime · Secure payment
      </div>
    </div>
  </div>

  <?php elseif (empty($posts)): ?>
  <!-- ── EMPTY (member but no exclusive posts yet) ── -->
  <div class="excl-empty excl-posts-section">
    <div class="excl-empty-icon">✍️</div>
    <div class="excl-empty-title">No exclusive posts yet</div>
    <div class="excl-empty-desc">
      <?= htmlspecialchars($author['name']) ?> hasn't published any members-only posts yet. Check back soon!
    </div>
    <a href="<?= SITE_URL ?>/author.php?id=<?= $author_id ?>" class="btn btn-primary" style="display:inline-flex;gap:6px">
      <i class="fa-solid fa-arrow-left" style="font-size:0.8rem"></i> View All Posts
    </a>
  </div>

  <?php else: ?>
  <!-- ── POSTS GRID ── -->
  <div class="excl-posts-section">

    <!-- Section heading -->
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:24px;flex-wrap:wrap;gap:12px">
      <div>
        <h2 style="font-size:1.2rem;font-weight:800;color:var(--ink);margin:0 0 3px">
          🔒 Exclusive Posts
          <span style="font-size:0.8rem;font-weight:500;color:var(--ink-muted);margin-left:8px"><?= $exclusive_total ?> total</span>
        </h2>
        <div style="font-size:0.82rem;color:var(--ink-muted)">Only visible to active members like you</div>
      </div>
      <!-- Member status pill -->
      <?php if ($viewer_membership): ?>
      <div style="display:inline-flex;align-items:center;gap:8px;background:linear-gradient(135deg,#d1fae5,#a7f3d0);color:#065f46;padding:7px 16px;border-radius:100px;font-size:0.8rem;font-weight:700;border:1px solid #6ee7b7">
        <i class="fa-solid fa-circle-check" style="font-size:0.85rem"></i>
        Member since <?= date('M Y', strtotime($viewer_membership['started_at'] ?? $viewer_membership['created_at'])) ?>
        · Expires <?= date('d M Y', strtotime($viewer_membership['expires_at'])) ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- Grid -->
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:22px">
      <?php foreach ($posts as $post): ?>
      <article class="excl-post-card">

        <div class="excl-card-img">
          <?php if (!empty($post['featured_image'])): ?>
            <img src="<?= UPLOADS_URL . htmlspecialchars($post['featured_image']) ?>"
                 alt="<?= htmlspecialchars($post['title']) ?>" loading="lazy">
          <?php else: ?>
            <div class="excl-card-img-placeholder"><?= htmlspecialchars($post['cat_icon'] ?? '📄') ?></div>
          <?php endif; ?>
          <!-- Members ribbon always shown on exclusive posts -->
          <div class="excl-members-ribbon">
            <i class="fa-solid fa-star" style="font-size:0.55rem"></i> Members
          </div>
        </div>

        <div class="excl-card-body">
          <?php if (!empty($post['cat_name'])): ?>
          <div class="excl-card-cat">
            <?= htmlspecialchars($post['cat_icon'] ?? '') ?>
            <?= htmlspecialchars($post['cat_name']) ?>
          </div>
          <?php endif; ?>

          <h3 class="excl-card-title">
            <a href="<?= SITE_URL ?>/post.php?slug=<?= urlencode($post['slug']) ?>">
              <?= htmlspecialchars($post['title']) ?>
            </a>
          </h3>

          <?php if (!empty($post['excerpt']) || !empty($post['content'])): ?>
          <p class="excl-card-excerpt">
            <?= htmlspecialchars(substr(strip_tags($post['excerpt'] ?? $post['content']), 0, 110)) ?>…
          </p>
          <?php endif; ?>

          <div class="excl-card-footer">
            <span><?= date('d M Y', strtotime($post['created_at'])) ?></span>
            <span style="display:flex;align-items:center;gap:10px">
              <span>👁 <?= number_format($post['views']) ?></span>
              <span><?= readingTime($post['content']) ?></span>
            </span>
          </div>
        </div>

      </article>
      <?php endforeach; ?>
    </div>

    <!-- Pagination -->
    <?php if ($total_pages > 1): ?>
    <div class="excl-pagination">
      <?php
      $pp = SITE_URL . '/member-exclusive.php?author=' . $author_id . '&filter=' . $filter;
      for ($i = 1; $i <= $total_pages; $i++):
      ?>
        <?php if ($i === $page_num): ?>
          <span class="cur"><?= $i ?></span>
        <?php else: ?>
          <a href="<?= $pp . '&page=' . $i ?>"><?= $i ?></a>
        <?php endif; ?>
      <?php endfor; ?>
    </div>
    <?php endif; ?>

  </div><!-- /.excl-posts-section -->
  <?php endif; ?>

</div><!-- /.excl-wrap -->

<?php require_once 'includes/footer.php'; ?>
