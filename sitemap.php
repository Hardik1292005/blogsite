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

<style>
/* ── Sitemap-specific styles ───────────────────────────── */
.sitemap-hero {
  background: var(--white);
  padding: 72px 0 52px;
  border-bottom: 1px solid var(--border);
}

.sitemap-hero-inner {
  text-align: center;
  max-width: 560px;
  margin: 0 auto;
  padding: 0 24px;
}

.sitemap-hero-icon {
  font-size: 2.8rem;
  margin-bottom: 14px;
  line-height: 1;
}

.sitemap-hero h1 {
  font-size: 2.4rem;
  font-weight: 800;
  letter-spacing: -0.5px;
  margin: 0 0 10px;
  color: var(--ink);
}

.sitemap-hero p {
  color: var(--ink-muted);
  font-size: 0.95rem;
  margin: 0;
  line-height: 1.6;
}

.sitemap-xml-link {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  color: var(--pistachio-dark);
  font-size: 0.85rem;
  font-weight: 500;
  margin-top: 12px;
  text-decoration: none;
  padding: 5px 12px;
  border: 1px solid var(--pistachio-dark);
  border-radius: 20px;
  transition: background 0.15s, color 0.15s;
}

.sitemap-xml-link:hover {
  background: var(--pistachio-dark);
  color: #fff;
}

/* Grid layout */
.sitemap-grid {
  display: grid;
  grid-template-columns: 380px 1fr;
  gap: 28px;
  align-items: start;
}

@media (max-width: 860px) {
  .sitemap-grid { grid-template-columns: 1fr; }
}

/* Shared card */
.sm-card {
  background: var(--white);
  border: 1px solid var(--border);
  border-radius: 12px;
  overflow: hidden;
  box-shadow: 0 1px 4px rgba(0,0,0,.04);
}

/* Card header */
.sm-card-head {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 16px 20px;
  border-bottom: 1px solid var(--border);
  background: var(--cream, #fafaf8);
}

.sm-card-head-icon { font-size: 1.15rem; line-height: 1; }

.sm-card-head h2 {
  font-size: 0.92rem;
  font-weight: 700;
  margin: 0;
  color: var(--ink);
  text-transform: uppercase;
  letter-spacing: 0.4px;
}

/* ── THE KEY FIX: badge must never wrap ───────────────── */
.sm-badge {
  display: inline-flex;       /* not block/inline-block */
  align-items: center;
  white-space: nowrap;        /* ← prevents line-wrap   */
  flex-shrink: 0;             /* ← refuses to compress  */
  margin-left: auto;
  font-size: 0.72rem;
  font-weight: 700;
  padding: 3px 10px;
  border-radius: 20px;
  line-height: 1.5;
}

.sm-badge-muted {
  background: #f0f0ec;
  color: var(--ink-muted);
}

.sm-badge-green {
  background: var(--pistachio-light, #e8f5e9);
  color: var(--pistachio-dark, #2e7d32);
}

/* Row links */
.sm-row {
  display: flex;
  align-items: center;
  gap: 11px;
  padding: 11px 20px;
  text-decoration: none;
  color: var(--ink);
  border-bottom: 1px solid var(--border);
  transition: background 0.12s;
  min-width: 0; /* crucial for children to truncate */
}

.sm-row:last-child { border-bottom: none; }
.sm-row:hover { background: var(--cream, #fafaf8); }

.sm-row-emoji {
  font-size: 1.05rem;
  width: 22px;
  text-align: center;
  flex-shrink: 0;
}

.sm-row-label {
  font-size: 0.9rem;
  font-weight: 500;
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.sm-row-arrow {
  color: var(--ink-muted);
  font-size: 0.65rem;
  opacity: 0.45;
  flex-shrink: 0;
}

/* Post rows (two-line) */
.sm-post-row {
  display: flex;
  align-items: flex-start;
  gap: 11px;
  padding: 11px 20px;
  text-decoration: none;
  color: var(--ink);
  border-bottom: 1px solid var(--border);
  transition: background 0.12s;
}

.sm-post-row:last-child { border-bottom: none; }
.sm-post-row:hover { background: var(--cream, #fafaf8); }

.sm-post-icon {
  color: var(--pistachio-dark, #2e7d32);
  font-size: 0.8rem;
  margin-top: 3px;
  flex-shrink: 0;
}

.sm-post-body { flex: 1; min-width: 0; }

.sm-post-title {
  font-size: 0.88rem;
  font-weight: 500;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  line-height: 1.4;
}

.sm-post-meta {
  font-size: 0.75rem;
  color: var(--ink-muted);
  margin-top: 2px;
}

.sm-post-meta .cat-label {
  color: var(--pistachio-dark, #2e7d32);
  font-weight: 500;
}

/* Empty state */
.sm-empty {
  text-align: center;
  padding: 48px 24px;
  color: var(--ink-muted);
}

.sm-empty-icon { font-size: 2.2rem; margin-bottom: 10px; }
.sm-empty p { font-size: 0.9rem; margin: 0; }

/* ── Search bar inside sm-card ── */
.sm-search-bar {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 14px;
  border-bottom: 1px solid var(--border);
  background: var(--white);
}
.sm-search-inner {
  position: relative;
  flex: 1;
}
.sm-search-icon {
  position: absolute;
  left: 10px;
  top: 50%;
  transform: translateY(-50%);
  color: var(--ink-muted);
  font-size: 0.75rem;
  pointer-events: none;
}
.sm-search-input {
  width: 100%;
  padding: 7px 12px 7px 30px;
  border: 1.5px solid var(--border);
  border-radius: 8px;
  font-size: 0.82rem;
  font-family: var(--font-body, sans-serif);
  background: var(--cream, #fafaf8);
  color: var(--ink);
  outline: none;
  transition: border-color 0.15s, box-shadow 0.15s;
}
.sm-search-input:focus {
  border-color: var(--pistachio);
  box-shadow: 0 0 0 3px rgba(135,174,115,0.12);
  background: var(--white);
}
.sm-search-count {
  font-size: 0.73rem;
  color: var(--ink-muted);
  white-space: nowrap;
  flex-shrink: 0;
  min-width: 60px;
  text-align: right;
}

/* ── Scrollable list wrappers ── */
.sm-scroll-wrap {
  overflow-y: auto;
  scrollbar-width: thin;
  scrollbar-color: var(--pistachio-light, #d4e8c8) transparent;
}
.sm-scroll-wrap::-webkit-scrollbar { width: 4px; }
.sm-scroll-wrap::-webkit-scrollbar-track { background: transparent; }
.sm-scroll-wrap::-webkit-scrollbar-thumb {
  background: var(--pistachio-light, #d4e8c8);
  border-radius: 4px;
}
.sm-scroll-wrap::-webkit-scrollbar-thumb:hover {
  background: var(--pistachio, #87AE73);
}

/* Categories scroll height — ~10 rows visible */
.sm-scroll-cats { max-height: 462px; }

/* Posts scroll height — ~20 rows visible */
.sm-scroll-posts { max-height: 1080px; }

/* Sticky year label inside posts scroll */
.sm-year-divider {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 7px 20px 6px;
  background: var(--cream, #fafaf8);
  border-bottom: 1px solid var(--border);
  font-size: 0.72rem;
  font-weight: 700;
  color: var(--ink-muted);
  text-transform: uppercase;
  letter-spacing: 0.07em;
  position: sticky;
  top: 0;
  z-index: 2;
}
</style>

<!-- Hero -->
<div class="sitemap-hero">
  <div class="sitemap-hero-inner">
    <div class="sitemap-hero-icon">🗺️</div>
    <h1>Sitemap</h1>
    <p>Everything on <?= siteName() ?> — all pages, posts, and categories in one place.</p>
    <a href="<?= SITE_URL ?>/sitemap.xml" target="_blank" class="sitemap-xml-link">
      <i class="fas fa-code"></i> XML Sitemap
    </a>
  </div>
</div>

<section class="section">
  <div class="container" style="max-width:1120px">
    <div class="sitemap-grid">

      <!-- ── Left column: Main Pages + Categories ── -->
      <div style="display:flex;flex-direction:column;gap:20px">

        <!-- Main Pages -->
        <div class="sm-card">
          <div class="sm-card-head">
            <span class="sm-card-head-icon">📄</span>
            <h2>Main Pages</h2>
          </div>
          <?php
          $pages = [
            ['🏠', 'Home',            SITE_URL . '/'],
            ['📰', 'All Posts',       SITE_URL . '/blog.php'],
            ['👤', 'About Us',        SITE_URL . '/about.php'],
            ['✉️', 'Contact',         SITE_URL . '/contact.php'],
            ['✍️', 'Become a Creator',SITE_URL . '/become-creator.php'],
            ['🔒', 'Privacy Policy',  SITE_URL . '/privacy-policy.php'],
            ['📜', 'Terms of Use',    SITE_URL . '/terms-of-use.php'],
            ['🍪', 'Cookie Policy',   SITE_URL . '/cookie-policy.php'],
          ];
          foreach ($pages as $pg): ?>
          <a href="<?= $pg[2] ?>" class="sm-row">
            <span class="sm-row-emoji"><?= $pg[0] ?></span>
            <span class="sm-row-label"><?= $pg[1] ?></span>
            <i class="fas fa-arrow-right sm-row-arrow"></i>
          </a>
          <?php endforeach; ?>
        </div>

        <!-- Categories -->
        <div class="sm-card">
          <div class="sm-card-head">
            <span class="sm-card-head-icon">📂</span>
            <h2>Categories</h2>
            <span class="sm-badge sm-badge-muted" id="catBadgeCount"><?= count($all_cats) ?></span>
          </div>
          <?php if ($all_cats): ?>
          <!-- Category search bar -->
          <div class="sm-search-bar">
            <div class="sm-search-inner">
              <i class="fas fa-magnifying-glass sm-search-icon"></i>
              <input type="text" id="catSearch" class="sm-search-input"
                     placeholder="Search categories…"
                     autocomplete="off" />
            </div>
            <span id="catSearchCount" class="sm-search-count"></span>
          </div>
          <!-- Scrollable category list -->
          <div class="sm-scroll-wrap sm-scroll-cats" id="catScrollWrap">
            <?php foreach ($all_cats as $cat): ?>
            <a href="<?= SITE_URL ?>/category.php?slug=<?= urlencode($cat['slug']) ?>"
               class="sm-row"
               data-search="<?= htmlspecialchars(strtolower($cat['name'] . ' ' . $cat['slug']), ENT_QUOTES) ?>">
              <span class="sm-row-emoji"><?= htmlspecialchars($cat['icon'] ?? '📁') ?></span>
              <span class="sm-row-label"><?= htmlspecialchars($cat['name']) ?></span>
              <span class="sm-badge sm-badge-green"><?= (int)$cat['post_count'] ?> posts</span>
            </a>
            <?php endforeach; ?>
            <div id="catNoResults" style="display:none" class="sm-empty">
              <div class="sm-empty-icon">🔍</div>
              <p>No categories match your search.</p>
            </div>
          </div>
          <?php else: ?>
            <div class="sm-empty">
              <div class="sm-empty-icon">📭</div>
              <p>No categories yet.</p>
            </div>
          <?php endif; ?>
        </div>

      </div><!-- /left col -->

      <!-- ── Right column: All Posts (single scrollable card) ── -->
      <div style="display:flex;flex-direction:column;gap:20px">
        <?php if ($posts_by_year): ?>
        <div class="sm-card">
          <div class="sm-card-head">
            <span class="sm-card-head-icon">📅</span>
            <h2>All Posts</h2>
            <span class="sm-badge sm-badge-muted" id="postBadgeCount"><?= count($all_posts) ?></span>
          </div>
          <!-- Post search bar -->
          <div class="sm-search-bar">
            <div class="sm-search-inner">
              <i class="fas fa-magnifying-glass sm-search-icon"></i>
              <input type="text" id="postSearch" class="sm-search-input"
                     placeholder="Search posts by title or category…"
                     autocomplete="off" />
            </div>
            <span id="postSearchCount" class="sm-search-count"></span>
          </div>
          <!-- Scrollable posts grouped by year -->
          <div class="sm-scroll-wrap sm-scroll-posts" id="postScrollWrap">
            <?php foreach ($posts_by_year as $year => $year_posts): ?>
              <div class="sm-year-divider" data-year="<?= $year ?>">
                <span>📅 <?= $year ?></span>
                <span class="sm-badge sm-badge-muted"><?= count($year_posts) ?></span>
              </div>
              <?php foreach ($year_posts as $p): ?>
              <a href="<?= SITE_URL ?>/post.php?slug=<?= urlencode($p['slug']) ?>"
                 class="sm-post-row"
                 data-search="<?= htmlspecialchars(strtolower($p['title'] . ' ' . ($p['cat_name'] ?? '')), ENT_QUOTES) ?>"
                 data-year="<?= $year ?>">
                <i class="fas fa-file-alt sm-post-icon"></i>
                <div class="sm-post-body">
                  <div class="sm-post-title"><?= htmlspecialchars($p['title']) ?></div>
                  <div class="sm-post-meta">
                    <?= date('M d', strtotime($p['created_at'])) ?>
                    <?php if ($p['cat_name']): ?>
                      &middot; <span class="cat-label"><?= htmlspecialchars($p['cat_name']) ?></span>
                    <?php endif; ?>
                  </div>
                </div>
              </a>
              <?php endforeach; ?>
            <?php endforeach; ?>
            <div id="postNoResults" style="display:none" class="sm-empty">
              <div class="sm-empty-icon">🔍</div>
              <p>No posts match your search.</p>
            </div>
          </div>
        </div>
        <?php else: ?>
          <div class="sm-card">
            <div class="sm-empty">
              <div class="sm-empty-icon">📭</div>
              <p>No published posts yet.</p>
            </div>
          </div>
        <?php endif; ?>
      </div><!-- /right col -->

    </div><!-- /sitemap-grid -->
  </div>
</section>

<script>
/* ════════════════════════════════════════════════
   Sitemap — Categories live search
════════════════════════════════════════════════ */
(function () {
  var inp   = document.getElementById('catSearch');
  var wrap  = document.getElementById('catScrollWrap');
  var noRes = document.getElementById('catNoResults');
  var cntEl = document.getElementById('catSearchCount');
  var badge = document.getElementById('catBadgeCount');
  if (!inp || !wrap) return;

  var allRows = wrap.querySelectorAll('a.sm-row[data-search]');

  inp.addEventListener('input', function () {
    var q   = inp.value.trim().toLowerCase();
    var vis = 0;

    allRows.forEach(function (r) {
      var match = !q || r.getAttribute('data-search').indexOf(q) !== -1;
      r.style.display = match ? '' : 'none';
      if (match) vis++;
    });

    if (q) {
      cntEl.textContent = vis + ' found';
      noRes.style.display = vis === 0 ? 'block' : 'none';
      if (badge) badge.textContent = vis;
    } else {
      cntEl.textContent = '';
      noRes.style.display = 'none';
      if (badge) badge.textContent = allRows.length;
    }
  });
})();

/* ════════════════════════════════════════════════
   Sitemap — Posts live search
════════════════════════════════════════════════ */
(function () {
  var inp   = document.getElementById('postSearch');
  var wrap  = document.getElementById('postScrollWrap');
  var noRes = document.getElementById('postNoResults');
  var cntEl = document.getElementById('postSearchCount');
  var badge = document.getElementById('postBadgeCount');
  if (!inp || !wrap) return;

  var allPosts = wrap.querySelectorAll('a.sm-post-row[data-search]');
  var allDivs  = wrap.querySelectorAll('.sm-year-divider[data-year]');

  inp.addEventListener('input', function () {
    var q   = inp.value.trim().toLowerCase();
    var vis = 0;

    /* 1 — show / hide individual post rows */
    allPosts.forEach(function (r) {
      var match = !q || r.getAttribute('data-search').indexOf(q) !== -1;
      r.style.display = match ? '' : 'none';
      if (match) vis++;
    });

    /* 2 — hide year divider if it has no visible posts */
    allDivs.forEach(function (div) {
      var year      = div.getAttribute('data-year');
      var yearPosts = wrap.querySelectorAll(
        'a.sm-post-row[data-year="' + year + '"]'
      );
      var hasVis = false;
      yearPosts.forEach(function (p) {
        if (p.style.display !== 'none') hasVis = true;
      });
      div.style.display = hasVis ? '' : 'none';
    });

    /* 3 — update count display */
    if (q) {
      cntEl.textContent = vis + ' post' + (vis !== 1 ? 's' : '') + ' found';
      noRes.style.display = vis === 0 ? 'block' : 'none';
      if (badge) badge.textContent = vis;
    } else {
      cntEl.textContent = '';
      noRes.style.display = 'none';
      if (badge) badge.textContent = allPosts.length;
    }
  });
})();
</script>

<?php require_once 'includes/footer.php'; ?>