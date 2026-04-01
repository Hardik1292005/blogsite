<?php
require_once 'includes/header.php';
$page_title = 'Sitemap';
$meta_desc  = 'Browse all pages, posts, and categories available on ' . siteName();

$posts = $conn->query("SELECT p.title, p.slug, p.created_at, p.excerpt, c.name as cat_name, c.slug as cat_slug 
    FROM posts p 
    LEFT JOIN categories c ON p.category_id = c.id 
    WHERE p.status='published' 
    ORDER BY p.created_at DESC");

$categories = $conn->query("SELECT c.name, c.slug, c.icon, COUNT(p.id) as post_count 
    FROM categories c 
    LEFT JOIN posts p ON c.id = p.category_id AND p.status='published' 
    GROUP BY c.id ORDER BY c.name");

$all_posts = [];
while ($r = $posts->fetch_assoc()) $all_posts[] = $r;

$all_cats = [];
while ($r = $categories->fetch_assoc()) $all_cats[] = $r;

// Group posts by year
$posts_by_year = [];
foreach ($all_posts as $p) {
    $year = date('Y', strtotime($p['created_at']));
    $posts_by_year[$year][] = $p;
}
krsort($posts_by_year);
?>

<div style="background:var(--white);padding:70px 0 50px;border-bottom:1px solid var(--border)">
  <div class="container-sm" style="text-align:center">
    <div style="font-size:3rem;margin-bottom:16px">🗺️</div>
    <h1 style="font-size:2.8rem;margin-bottom:12px">Sitemap</h1>
    <p style="color:var(--ink-muted);font-size:0.95rem">
      Everything on <?= siteName() ?> — all pages, posts, and categories in one place.
      <a href="<?= SITE_URL ?>/sitemap.xml" target="_blank" style="color:var(--pistachio-dark);margin-left:8px;font-size:0.88rem">
        <i class="fas fa-code" style="margin-right:4px"></i>XML Version →
      </a>
    </p>
  </div>
</div>

<section class="section">
  <div class="container" style="max-width:1100px">
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:32px;align-items:start">

      <!-- Left column: Main pages + Categories -->
      <div style="display:flex;flex-direction:column;gap:24px">

        <!-- Main Pages -->
        <div class="admin-card" style="background:var(--white)">
          <div style="padding:20px 24px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
            <span style="font-size:1.3rem">📄</span>
            <h2 style="font-size:1.1rem;font-weight:700;margin:0">Main Pages</h2>
          </div>
          <div style="padding:8px 0">
            <?php
            $pages = [
              ['🏠', 'Home',           SITE_URL . '/'],
              ['📰', 'All Posts',      SITE_URL . '/blog.php'],
              ['👤', 'About Us',       SITE_URL . '/about.php'],
              ['✉️', 'Contact',        SITE_URL . '/contact.php'],
              ['✍️', 'Become Creator', SITE_URL . '/become-creator.php'],
              ['🔒', 'Privacy Policy', SITE_URL . '/privacy-policy.php'],
              ['📜', 'Terms of Use',   SITE_URL . '/terms-of-use.php'],
              ['🍪', 'Cookie Policy',  SITE_URL . '/cookie-policy.php'],
            ];
            foreach ($pages as $pg): ?>
            <a href="<?= $pg[2] ?>" style="display:flex;align-items:center;gap:12px;padding:12px 24px;text-decoration:none;color:var(--ink);border-bottom:1px solid var(--border);transition:background 0.15s"
               onmouseover="this.style.background='var(--cream)'" onmouseout="this.style.background='transparent'">
              <span style="font-size:1.1rem;width:24px;text-align:center"><?= $pg[0] ?></span>
              <span style="font-size:0.95rem"><?= $pg[1] ?></span>
              <i class="fas fa-arrow-right" style="margin-left:auto;color:var(--ink-muted);font-size:0.7rem;opacity:0.5"></i>
            </a>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- Categories -->
        <div class="admin-card" style="background:var(--white)">
          <div style="padding:20px 24px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
            <span style="font-size:1.3rem">📂</span>
            <h2 style="font-size:1.1rem;font-weight:700;margin:0">Categories</h2>
            <span style="margin-left:auto;background:var(--cream);color:var(--ink-muted);font-size:0.78rem;font-weight:600;padding:2px 10px;border-radius:20px"><?= count($all_cats) ?></span>
          </div>
          <div style="padding:8px 0">
            <?php foreach ($all_cats as $cat): ?>
            <a href="<?= SITE_URL ?>/category.php?slug=<?= urlencode($cat['slug']) ?>"
               style="display:flex;align-items:center;gap:12px;padding:12px 24px;text-decoration:none;color:var(--ink);border-bottom:1px solid var(--border);transition:background 0.15s"
               onmouseover="this.style.background='var(--cream)'" onmouseout="this.style.background='transparent'">
              <span style="font-size:1.2rem;width:24px;text-align:center"><?= htmlspecialchars($cat['icon'] ?? '📁') ?></span>
              <span style="font-size:0.95rem"><?= htmlspecialchars($cat['name']) ?></span>
              <span style="margin-left:auto;background:var(--pistachio-light);color:var(--pistachio-dark);font-size:0.78rem;font-weight:600;padding:2px 10px;border-radius:20px"><?= $cat['post_count'] ?> posts</span>
            </a>
            <?php endforeach; ?>
          </div>
        </div>

      </div>

      <!-- Right column: Posts by year -->
      <div style="display:flex;flex-direction:column;gap:24px">
        <?php foreach ($posts_by_year as $year => $year_posts): ?>
        <div class="admin-card" style="background:var(--white)">
          <div style="padding:20px 24px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
            <span style="font-size:1.3rem">📅</span>
            <h2 style="font-size:1.1rem;font-weight:700;margin:0">Posts — <?= $year ?></h2>
            <span style="margin-left:auto;background:var(--cream);color:var(--ink-muted);font-size:0.78rem;font-weight:600;padding:2px 10px;border-radius:20px"><?= count($year_posts) ?></span>
          </div>
          <div style="padding:8px 0">
            <?php foreach ($year_posts as $p): ?>
            <a href="<?= SITE_URL ?>/post.php?slug=<?= urlencode($p['slug']) ?>"
               style="display:flex;align-items:flex-start;gap:12px;padding:12px 24px;text-decoration:none;color:var(--ink);border-bottom:1px solid var(--border);transition:background 0.15s"
               onmouseover="this.style.background='var(--cream)'" onmouseout="this.style.background='transparent'">
              <i class="fas fa-file-alt" style="color:var(--pistachio-dark);margin-top:3px;font-size:0.85rem;flex-shrink:0"></i>
              <div style="flex:1;min-width:0">
                <div style="font-size:0.9rem;font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= htmlspecialchars($p['title']) ?></div>
                <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:2px">
                  <?= date('M d', strtotime($p['created_at'])) ?>
                  <?php if ($p['cat_name']): ?> · <span style="color:var(--pistachio-dark)"><?= htmlspecialchars($p['cat_name']) ?></span><?php endif; ?>
                </div>
              </div>
            </a>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endforeach; ?>

        <?php if (empty($all_posts)): ?>
        <div style="text-align:center;padding:40px;color:var(--ink-muted)">
          <div style="font-size:2.5rem;margin-bottom:12px">📭</div>
          <p>No published posts yet.</p>
        </div>
        <?php endif; ?>
      </div>

    </div>
  </div>
</section>

<?php require_once 'includes/footer.php'; ?>