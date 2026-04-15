<?php
require_once 'includes/header.php';
// Ensure membership column exists
$conn->query("ALTER TABLE posts ADD COLUMN IF NOT EXISTS is_members_only TINYINT(1) DEFAULT 0");

// Flash message for subscribers who tried to access write pages
if (($_GET['msg'] ?? '') === 'no_write_access'): ?>
<div class="container" style="padding-top:20px">
  <div class="flash flash-error" style="max-width:600px;margin:0 auto">
    ✏️ Writing posts requires an <strong>Author</strong> account. Please contact the admin to upgrade your role.
  </div>
</div>
<?php endif; ?>
<?php

// Featured posts
$featured_query = $conn->query("
  SELECT p.*, u.name as author_name, u.profile_image as author_img, c.name as cat_name, c.slug as cat_slug
  FROM posts p
  LEFT JOIN users u ON p.author_id = u.id
  LEFT JOIN categories c ON p.category_id = c.id
  WHERE p.status='published' AND p.featured=1
  ORDER BY p.created_at DESC
  LIMIT 3
");
$featured = [];
while ($r = $featured_query->fetch_assoc()) $featured[] = $r;

// Latest posts
$latest_query = $conn->query("
  SELECT p.*, u.name as author_name, u.profile_image as author_img, c.name as cat_name, c.slug as cat_slug
  FROM posts p
  LEFT JOIN users u ON p.author_id = u.id
  LEFT JOIN categories c ON p.category_id = c.id
  WHERE p.status='published'
  ORDER BY p.created_at DESC
  LIMIT 6
");
$latest = [];
while ($r = $latest_query->fetch_assoc()) $latest[] = $r;

// Popular posts (sidebar)
$popular = $conn->query("SELECT id, title, slug, views, created_at FROM posts WHERE status='published' ORDER BY views DESC LIMIT 5");

// Stats
$total_posts = $conn->query("SELECT COUNT(*) as c FROM posts WHERE status='published'")->fetch_assoc()['c'];
$total_users = $conn->query("SELECT COUNT(*) as c FROM users")->fetch_assoc()['c'];
$total_views = $conn->query("SELECT SUM(views) as c FROM posts WHERE status='published'")->fetch_assoc()['c'] ?? 0;

// Categories with post count
$cats_with_count = $conn->query("
  SELECT c.*, COUNT(p.id) as post_count
  FROM categories c
  LEFT JOIN posts p ON c.id = p.category_id AND p.status='published'
  GROUP BY c.id ORDER BY post_count DESC LIMIT 6
");
$categories = [];
while ($r = $cats_with_count->fetch_assoc()) $categories[] = $r;

// Tags
$tags_max    = max(1, (int)getSetting($conn, 'tags_widget_max', 10));
$tags_hidden = array_filter(explode(',', getSetting($conn, 'tags_widget_hidden', '')));
$hidden_sql  = count($tags_hidden) ? 'AND t.id NOT IN (' . implode(',', array_map('intval', $tags_hidden)) . ')' : '';
$tags_query  = $conn->query("SELECT t.*, COUNT(pt.post_id) as usage_count FROM tags t LEFT JOIN post_tags pt ON t.id=pt.tag_id WHERE 1 $hidden_sql GROUP BY t.id ORDER BY usage_count DESC LIMIT $tags_max");
$tags = [];
while ($r = $tags_query->fetch_assoc()) $tags[] = $r;
?>

<!-- HERO SECTION -->
<section class="hero">
  <div class="container">
    <div class="hero-inner">
      <div class="animate-fade-up">
        <div class="hero-label">
          <span>✦</span> Welcome to <?= siteName() ?>
        </div>
        <?php $hero_tagline = getSetting($conn, 'tagline', ''); ?>
<h1 class="hero-title">
  <?php if ($hero_tagline): ?>
    <?= htmlspecialchars($hero_tagline) ?>
  <?php else: ?>
    Share Knowledge,<br><em>Build Your</em><br>Brand Online
  <?php endif; ?>
</h1>
        <?php $hero_desc = getSetting($conn, 'hero_desc', ''); ?>
<p class="hero-desc">
  <?php if ($hero_desc): ?>
    <?= htmlspecialchars($hero_desc) ?>
  <?php else: ?>
    Discover insightful articles on technology, marketing, design, and business.
    Join a community of curious minds and passionate creators.
  <?php endif; ?>
</p>
        <div class="hero-actions">
          <a href="blog.php" class="btn btn-primary btn-lg"><i class="fa-solid fa-book-open"></i> Read Articles</a>
          <?php if (isLoggedIn() && in_array($_SESSION['role'] ?? '', ['admin','editor','author'])): ?>
            <a href="<?= SITE_URL ?>/admin/create-post.php" class="btn btn-outline btn-lg"><i class="fa-solid fa-pen"></i> Start Writing</a>
          <?php endif; ?>
        </div>
        <div class="hero-stats">
          <div>
            <div class="hero-stat-value"><?= number_format($total_posts) ?>+</div>
            <div class="hero-stat-label">Articles Published</div>
          </div>
          <div>
            <div class="hero-stat-value"><?= number_format($total_users) ?>+</div>
            <div class="hero-stat-label">Community Members</div>
          </div>
          <div>
            <div class="hero-stat-value"><?= number_format($total_views/1000, 1) ?>K</div>
            <div class="hero-stat-label">Total Reads</div>
          </div>
        </div>
      </div>
      <div class="hero-visual animate-fade-up animate-delay-2">
        <?php foreach(array_slice($featured, 0, 3) as $i => $fp): ?>
        <div class="hero-card" <?= $i===0 ? '' : '' ?>>
          <div class="hero-card-cat"><?= htmlspecialchars($fp['cat_name'] ?? 'General') ?></div>
          <div class="hero-card-title">
            <a href="post.php?slug=<?= $fp['slug'] ?>"><?= htmlspecialchars($fp['title']) ?></a>
          </div>
          <div class="hero-card-meta"><?= $fp['author_name'] ?> · <?= readingTime($fp['content']) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</section>

<!-- MAIN CONTENT -->
<section class="section">
  <div class="container">
    <div class="layout-with-sidebar">
      <!-- POSTS -->
      <div style="min-width:0">
        <!-- Featured Post -->
        <?php if(!empty($featured)): $fp = $featured[0]; ?>
        <div class="section-header">
          <div>
            <div class="section-label">Featured</div>
            <h2 class="section-title">Editor's Pick</h2>
          </div>
        </div>
        <a href="post.php?slug=<?= $fp['slug'] ?>" class="featured-post animate-fade-up">
          <div class="featured-post-image">
            <?php if($fp['featured_image']): ?>
            <img src="<?= UPLOADS_URL . $fp['featured_image'] ?>" alt="<?= htmlspecialchars($fp['title']) ?>" loading="lazy" />
            <?php else: ?>
            📖
            <?php endif; ?>
            <span class="featured-badge">⭐ Featured</span>
          </div>
          <div class="featured-post-body">
            <div class="featured-post-cat"><?= htmlspecialchars($fp['cat_name'] ?? 'General') ?></div>
            <h2 class="featured-post-title"><?= htmlspecialchars($fp['title']) ?></h2>
            <p class="featured-post-excerpt"><?= htmlspecialchars($fp['excerpt'] ?? substr(strip_tags($fp['content']), 0, 160)) ?>...</p>
            <div class="featured-post-footer">
              <div class="post-author-info">
                <div class="author-avatar" style="width:36px;height:36px;min-width:36px;border-radius:50%;overflow:hidden;flex-shrink:0;display:flex;align-items:center;justify-content:center">
                  <?php if (!empty($fp['author_img'])): ?>
                    <img src="<?= UPLOADS_URL . htmlspecialchars($fp['author_img']) ?>" style="width:36px;height:36px;min-width:36px;object-fit:cover;object-position:center;border-radius:50%;display:block;flex-shrink:0">
                  <?php else: ?>
                    <?= strtoupper(substr($fp['author_name'] ?? 'A', 0, 1)) ?>
                  <?php endif; ?>
                </div>
                <span><?= htmlspecialchars($fp['author_name'] ?? 'Admin') ?></span>
              </div>
              <span>·</span>
              <span><?= date('M j, Y', strtotime($fp['created_at'])) ?></span>
              <span>·</span>
              <span><?= readingTime($fp['content']) ?></span>
              <span class="btn btn-primary btn-sm" style="margin-left:auto">Read More →</span>
            </div>
          </div>
        </a>
        <?php endif; ?>

        <!-- Live Search Bar -->
        <div id="liveSearchWrap" style="margin-top:60px;margin-bottom:0;position:relative">
          <div style="display:flex;align-items:center;gap:0;background:var(--white);border:2px solid var(--border);border-radius:100px;padding:6px 6px 6px 22px;box-shadow:0 4px 24px rgba(0,0,0,.06);transition:border-color .2s,box-shadow .2s" id="liveSearchBox">
            <i class="fa-solid fa-magnifying-glass" style="color:var(--ink-muted);font-size:1rem;flex-shrink:0"></i>
            <input type="text" id="liveSearchInput" autocomplete="off" placeholder="Search articles, authors, categories…"
              style="flex:1;border:none;outline:none;background:transparent;font-size:0.97rem;color:var(--ink);padding:6px 14px;font-family:var(--font-body)">
            <span id="liveSearchSpinner" style="display:none;flex-shrink:0;margin-right:8px">
              <i class="fa-solid fa-circle-notch fa-spin" style="color:var(--pistachio-dark);font-size:0.9rem"></i>
            </span>
            <a href="search.php?q=" id="liveSearchFullBtn" style="flex-shrink:0;background:var(--pistachio-dark,#4a7c59);color:#fff;border-radius:100px;padding:9px 22px;font-size:0.85rem;font-weight:700;text-decoration:none;white-space:nowrap;transition:background .15s" onmouseover="this.style.background='#3a6049'" onmouseout="this.style.background='var(--pistachio-dark,#4a7c59)'">Search</a>
          </div>

          <!-- Results dropdown -->
          <div id="liveSearchResults" style="display:none;position:absolute;top:calc(100% + 8px);left:0;right:0;background:var(--white);border:1.5px solid var(--border);border-radius:18px;box-shadow:0 16px 48px rgba(0,0,0,.12);z-index:999;overflow:hidden;max-height:520px;overflow-y:auto">
          </div>
        </div>

        <!-- Latest Posts Grid -->
        <div class="section-header" style="margin-top:40px" id="latestSection">
          <div>
            <div class="section-label">Latest</div>
            <h2 class="section-title">Recent Articles</h2>
          </div>
          <a href="blog.php" class="btn btn-outline btn-sm">View All →</a>
        </div>

        <div class="posts-grid">
          <?php foreach($latest as $post): ?>
          <article class="post-card animate-fade-up">
            <div class="post-card-image">
              <?php if($post['featured_image']): ?>
              <img src="<?= UPLOADS_URL . $post['featured_image'] ?>" alt="<?= htmlspecialchars($post['title']) ?>" loading="lazy" />
              <?php else: ?>
              <div class="post-card-image-placeholder">📄</div>
              <?php endif; ?>
              <?php if (!isLoggedIn() && empty($post['featured'])): ?>
              <div style="position:absolute;bottom:10px;left:10px;display:inline-flex;align-items:center;gap:5px;
                          background:rgba(0,0,0,0.58);backdrop-filter:blur(4px);-webkit-backdrop-filter:blur(4px);
                          color:#fff;padding:4px 11px;border-radius:100px;
                          font-size:0.72rem;font-weight:600;letter-spacing:0.02em;pointer-events:none">
                🔒 Login to read
              </div>
              <?php elseif (!isLoggedIn() && !empty($post['featured'])): ?>
              <div style="position:absolute;bottom:10px;left:10px;display:inline-flex;align-items:center;gap:5px;
                          background:rgba(74,124,89,0.85);backdrop-filter:blur(4px);-webkit-backdrop-filter:blur(4px);
                          color:#fff;padding:4px 11px;border-radius:100px;
                          font-size:0.72rem;font-weight:600;letter-spacing:0.02em;pointer-events:none">
                ⭐ Free to read
              </div>
              <?php endif; ?>
            </div>
            <div class="post-card-body">
              <div class="post-card-meta">
                <?php if($post['cat_name']): ?>
                <a href="category.php?slug=<?= $post['cat_slug'] ?>" class="post-card-cat"><?= htmlspecialchars($post['cat_name']) ?></a>
                <?php endif; ?>
                <span><?= readingTime($post['content']) ?></span>
              </div>
             <h3 class="post-card-title" style="word-break:break-all;overflow-wrap:anywhere;overflow:hidden;max-width:100%">
                <a href="post.php?slug=<?= $post['slug'] ?>" style="word-break:break-all;overflow-wrap:anywhere;display:block;overflow:hidden;max-width:100%"><?= htmlspecialchars($post['title']) ?></a>                <?php if (!empty($post['is_members_only'])): ?>
                <span style="display:inline-flex;align-items:center;gap:5px;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:4px 12px 4px 8px;border-radius:100px;font-size:0.78rem;font-weight:700;vertical-align:middle;"><span style="display:inline-flex;align-items:center;justify-content:center;width:16px;height:16px;min-width:16px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);flex-shrink:0;box-shadow:0 1px 3px rgba(0,0,0,0.15);"><i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff;line-height:1;"></i></span> Members</span>
                <?php endif; ?>
              </h3>
              <p class="post-card-excerpt">
                <?= htmlspecialchars(substr(strip_tags($post['excerpt'] ?? $post['content']), 0, 120)) ?>...
              </p>
              <div class="post-card-footer">
                <div class="post-card-author">
                  <div class="author-avatar-sm" style="width:28px;height:28px;min-width:28px;border-radius:50%;overflow:hidden;flex-shrink:0;display:flex;align-items:center;justify-content:center">
                    <?php if (!empty($post['author_img'])): ?>
                      <img src="<?= UPLOADS_URL . htmlspecialchars($post['author_img']) ?>" style="width:28px;height:28px;min-width:28px;object-fit:cover;object-position:center;border-radius:50%;display:block;flex-shrink:0">
                    <?php else: ?>
                      <?= strtoupper(substr($post['author_name'] ?? 'A', 0, 1)) ?>
                    <?php endif; ?>
                  </div>
                  <span><?= htmlspecialchars($post['author_name'] ?? 'Admin') ?></span>
                  <span>·</span>
                  <span><?= timeAgo($post['created_at']) ?></span>
                </div>
                <div class="post-card-stats">
                  <span><i class="fa-regular fa-eye"></i> <?= number_format($post['views']) ?></span>
                  <span><i class="fa-regular fa-heart"></i> <?= number_format($post['likes']) ?></span>
                </div>
              </div>
            </div>
          </article>
          <?php endforeach; ?>
        </div>

        <?php if(empty($latest)): ?>
        <div class="empty-state">
          <div class="empty-state-icon">📭</div>
          <h3>No posts yet</h3>
          <p>Be the first to publish an article!</p>
          <a href="<?= isAuthor() ? 'admin/create-post.php' : 'login.php?mode=register' ?>" class="btn btn-primary mt-4">Get Started</a>
        </div>
        <?php endif; ?>
      </div>

      <!-- SIDEBAR -->
      <aside class="sidebar">
        <!-- Popular Posts -->
        <div class="sidebar-widget">
          <div class="sidebar-widget-title">🔥 Popular Posts</div>
          <?php
          $i = 1;
          while ($pop = $popular->fetch_assoc()):
          ?>
          <div class="sidebar-post-item">
            <div class="sidebar-post-num"><?= str_pad($i++, 2, '0', STR_PAD_LEFT) ?></div>
            <div>
               <div class="sidebar-post-title" style="word-break:break-all;overflow-wrap:anywhere;overflow:hidden;max-width:100%"><a href="post.php?slug=<?= $pop['slug'] ?>" style="word-break:break-all;overflow-wrap:anywhere"><?= htmlspecialchars($pop['title']) ?></a></div>
              <div class="sidebar-post-meta"><?= number_format($pop['views']) ?> views · <?= date('M Y', strtotime($pop['created_at'])) ?></div>
            </div>
          </div>
          <?php endwhile; ?>
        </div>

        <!-- Categories -->
        <div class="sidebar-widget">
          <div class="sidebar-widget-title">📂 Categories</div>
          <?php foreach($categories as $cat): ?>
          <div class="cat-list-item">
            <a href="category.php?slug=<?= $cat['slug'] ?>"><?= htmlspecialchars($cat['name']) ?></a>
            <span class="cat-count"><?= $cat['post_count'] ?></span>
          </div>
          <?php endforeach; ?>
        </div>

        <!-- Tags -->
        <div class="sidebar-widget">
          <div class="sidebar-widget-title">🏷️ Tags</div>
          <div class="tag-cloud">
            <?php foreach($tags as $tag): ?>
            <a href="blog.php?tag=<?= $tag['slug'] ?>" class="tag-item"><?= htmlspecialchars($tag['name']) ?></a>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- Newsletter Widget -->
        <div class="sidebar-widget newsletter-widget">
          <div class="sidebar-widget-title">✉️ Newsletter</div>
          <p style="font-size:0.88rem;color:var(--ink-muted);margin-bottom:16px">Get weekly articles in your inbox.</p>
          <?php if (isLoggedIn()): ?>
          <form class="newsletter-form-js" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <div style="position:relative">
              <input type="email" name="email" class="form-input"
                value="<?= htmlspecialchars($_SESSION['email'] ?? '') ?>"
                readonly
                style="background:var(--cream);color:var(--ink-muted);cursor:not-allowed;padding-right:36px;user-select:none" />
              <span style="position:absolute;right:12px;top:50%;transform:translateY(-50%);font-size:0.8rem" title="Your registered email">🔒</span>
            </div>
            <p style="font-size:0.75rem;color:var(--ink-faint);margin:6px 0 10px">Subscribing as your registered email.</p>
            <button type="submit" class="btn btn-primary" style="width:100%">Subscribe Free</button>
            <p class="nl-msg" style="font-size:0.8rem;margin-top:8px"></p>
          </form>
          <?php else: ?>
          <div style="text-align:center;padding:8px 0 4px">
            <div style="font-size:2rem;margin-bottom:10px">🔐</div>
            <p style="font-size:0.85rem;color:var(--ink-muted);margin-bottom:14px;line-height:1.5">
              Please log in to subscribe to our newsletter.
            </p>
            <a href="<?= SITE_URL ?>/login.php"
              style="display:block;width:100%;padding:10px 0;background:var(--pistachio-dark);color:#fff;border-radius:var(--radius-full);font-size:0.87rem;font-weight:700;text-decoration:none;text-align:center;transition:background .15s"
              onmouseover="this.style.background='var(--pistachio)'" onmouseout="this.style.background='var(--pistachio-dark)'">
              Login to Subscribe
            </a>
            <p style="font-size:0.73rem;color:var(--ink-faint);margin-top:10px">
              No spam. Unsubscribe anytime.
            </p>
          </div>
          <?php endif; ?>
        </div>
      </aside>
    </div>
  </div>
</section>

<!-- CATEGORIES SECTION -->
<section class="section section-alt">
  <div class="container">
    <div class="section-header">
      <div>
        <div class="section-label">Explore</div>
        <h2 class="section-title">Browse Categories</h2>
      </div>
      <a href="blog.php" class="btn btn-outline btn-sm">All Posts →</a>
    </div>
    <div class="categories-grid">
      <?php foreach($categories as $cat): ?>
      <a href="category.php?slug=<?= $cat['slug'] ?>" class="category-card">
        <div class="category-card-icon"><?= htmlspecialchars(!empty($cat['icon']) ? $cat['icon'] : '📁') ?></div>
        <div class="category-card-name"><?= htmlspecialchars($cat['name']) ?></div>
        <div class="category-card-desc"><?= htmlspecialchars($cat['description'] ?? '') ?></div>
        <div class="category-card-count"><?= $cat['post_count'] ?> Articles →</div>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- NEWSLETTER SECTION -->
<section class="newsletter-section">
  <div class="container" style="position:relative;z-index:1">
    <h2 class="newsletter-title">Stay in the Loop 📬</h2>
    <?php if (isLoggedIn()): ?>
    <p class="newsletter-desc">Get weekly articles delivered straight to your inbox.</p>
    <form class="newsletter-form newsletter-form-js" novalidate data-action="<?= SITE_URL ?>/actions/newsletter.php">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
      <div style="position:relative;display:flex;align-items:center">
        <input type="email" name="email" class="newsletter-input"
          value="<?= htmlspecialchars($_SESSION['email'] ?? '') ?>"
          readonly
          style="cursor:not-allowed;opacity:0.88;padding-right:44px;user-select:none" />
        <span style="position:absolute;right:16px;font-size:0.95rem" title="Your registered email">🔒</span>
      </div>
      <button type="submit" class="newsletter-btn">Subscribe Free →</button>
      <p class="nl-msg" style="color:rgba(255,255,255,0.85);margin-top:14px;font-size:0.88rem;min-height:1.2em;text-align:center"></p>
    </form>
    <p style="color:rgba(255,255,255,0.45);font-size:0.78rem;margin-top:12px">
      Subscribing as <strong style="color:rgba(255,255,255,0.65)"><?= htmlspecialchars($_SESSION['email'] ?? '') ?></strong> 🔒 &nbsp;·&nbsp; No spam. Unsubscribe anytime.
    </p>
    <?php else: ?>
    <p class="newsletter-desc">Join thousands of readers getting weekly insights. Log in to subscribe.</p>
    <div style="display:flex;flex-direction:column;align-items:center;gap:16px;margin-top:8px">
      <div style="display:flex;align-items:center;gap:10px;background:rgba(255,255,255,0.08);border:1.5px solid rgba(255,255,255,0.15);border-radius:14px;padding:14px 24px;max-width:480px;width:100%">
        <span style="font-size:1.5rem;flex-shrink:0">🔐</span>
        <p style="color:rgba(255,255,255,0.75);font-size:0.9rem;line-height:1.5;margin:0;text-align:left">
          You need to be logged in to subscribe to our newsletter.
        </p>
      </div>
      <div style="display:flex;gap:12px;flex-wrap:wrap;justify-content:center">
        <a href="<?= SITE_URL ?>/login.php"
          style="display:inline-flex;align-items:center;gap:8px;background:#fff;color:#1a3a1a;padding:12px 28px;border-radius:100px;font-size:0.92rem;font-weight:700;text-decoration:none;transition:all .15s;box-shadow:0 4px 16px rgba(0,0,0,0.15)"
          onmouseover="this.style.background='#f0fdf0'" onmouseout="this.style.background='#fff'">
          <i class="fa-solid fa-right-to-bracket"></i> Login to Subscribe
        </a>
        <a href="<?= SITE_URL ?>/login.php?mode=register"
          style="display:inline-flex;align-items:center;gap:8px;background:transparent;color:rgba(255,255,255,0.85);border:1.5px solid rgba(255,255,255,0.35);padding:12px 28px;border-radius:100px;font-size:0.92rem;font-weight:700;text-decoration:none;transition:all .15s"
          onmouseover="this.style.borderColor='rgba(255,255,255,0.7)';this.style.color='#fff'" onmouseout="this.style.borderColor='rgba(255,255,255,0.35)';this.style.color='rgba(255,255,255,0.85)'">
          <i class="fa-solid fa-user-plus"></i> Create Account
        </a>
      </div>
      <p style="color:rgba(255,255,255,0.35);font-size:0.75rem;margin-top:4px">No spam. Unsubscribe anytime. 🔒</p>
    </div>
    <?php endif; ?>
  </div>
</section>

<script>
(function() {
  var input    = document.getElementById('liveSearchInput');
  var results  = document.getElementById('liveSearchResults');
  var spinner  = document.getElementById('liveSearchSpinner');
  var box      = document.getElementById('liveSearchBox');
  var fullBtn  = document.getElementById('liveSearchFullBtn');
  var timer    = null;
  var lastQ    = '';

  if (!input) return;

  /* KEY FIX: prevent input blur when the user clicks inside the results panel.
     mousedown fires before blur — preventDefault() stops the focus change,
     so the result link's click event fires normally on the first click. */
  results.addEventListener('mousedown', function(e) { e.preventDefault(); });

  /* Focus styles */
  input.addEventListener('focus', function() {
    box.style.borderColor = 'var(--pistachio-dark,#4a7c59)';
    box.style.boxShadow   = '0 4px 24px rgba(74,124,89,.18)';
    if (input.value.trim().length >= 2) results.style.display = 'block';
  });
  input.addEventListener('blur', function() {
    box.style.borderColor = 'var(--border)';
    box.style.boxShadow   = '0 4px 24px rgba(0,0,0,.06)';
    setTimeout(function() { results.style.display = 'none'; }, 200);
  });

  /* Update full search link */
  input.addEventListener('input', function() {
    var q = input.value.trim();
    fullBtn.href = 'search.php?q=' + encodeURIComponent(q);
    if (q.length < 2) {
      results.style.display = 'none';
      spinner.style.display = 'none';
      lastQ = '';
      return;
    }
    if (q === lastQ) return;
    clearTimeout(timer);
    spinner.style.display = 'inline-block';
    timer = setTimeout(function() { fetchResults(q); }, 280);
  });

  /* Enter → full search page */
  input.addEventListener('keydown', function(e) {
    if (e.key === 'Enter') {
      var q = input.value.trim();
      if (q) window.location.href = 'search.php?q=' + encodeURIComponent(q);
    }
    if (e.key === 'Escape') { results.style.display = 'none'; input.blur(); }
  });

  function fetchResults(q) {
    lastQ = q;
    fetch('<?= SITE_URL ?>/actions/live_search.php?q=' + encodeURIComponent(q))
      .then(function(r) { return r.json(); })
      .then(function(data) { spinner.style.display = 'none'; renderResults(data, q); })
      .catch(function() { spinner.style.display = 'none'; });
  }

  function hl(text, q) {
    if (!q) return text;
    var re = new RegExp('(' + q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi');
    return text.replace(re, '<mark style="background:rgba(135,174,115,0.35);color:inherit;border-radius:3px;padding:0 2px">$1</mark>');
  }

  function escHtml(s) {
    return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }

  function renderResults(data, q) {
    var hasAuthors = data.authors && data.authors.length > 0;
    var hasResults = data.results && data.results.length > 0;

    if (!hasAuthors && !hasResults) {
      results.innerHTML = '<div style="padding:32px;text-align:center;color:var(--ink-muted)">'
        + '<div style="font-size:2rem;margin-bottom:10px">🔍</div>'
        + '<div style="font-weight:600;margin-bottom:4px;color:var(--ink)">No results for &ldquo;' + escHtml(q) + '&rdquo;</div>'
        + '<div style="font-size:0.85rem">Try different keywords or <a href="blog.php" style="color:var(--pistachio-dark)">browse all articles</a></div>'
        + '</div>';
      results.style.display = 'block';
      return;
    }

    var html = '';

    /* ── AUTHORS ──────────────────────────────────────────────── */
    if (hasAuthors) {
      html += '<div style="padding:8px 18px 5px;font-size:0.68rem;font-weight:700;'
            + 'text-transform:uppercase;letter-spacing:0.1em;color:var(--ink-muted);'
            + 'border-bottom:1px solid var(--border)">Authors</div>';

      data.authors.forEach(function(a) {
        html += '<a href="' + a.url + '" style="display:flex;gap:12px;align-items:center;'
              + 'padding:11px 18px;text-decoration:none;border-bottom:1px solid var(--border);'
              + 'transition:background .12s" '
              + 'onmouseover="this.style.background=\'var(--cream)\'" '
              + 'onmouseout="this.style.background=\'transparent\'">';

        /* Avatar */
        html += '<div style="width:40px;height:40px;border-radius:50%;overflow:hidden;flex-shrink:0;'
              + 'background:var(--pistachio);display:flex;align-items:center;justify-content:center;'
              + 'font-weight:700;color:#fff;font-size:1.1rem;border:2px solid var(--pistachio-pale)">';
        if (a.image) {
          html += '<img src="' + a.image + '" style="width:100%;height:100%;object-fit:cover" alt="">';
        } else {
          html += escHtml(a.name.charAt(0).toUpperCase());
        }
        html += '</div>';

        /* Info */
        html += '<div style="flex:1;min-width:0">';
        html += '<div style="font-size:0.92rem;font-weight:700;color:var(--ink);'
              + 'white-space:nowrap;overflow:hidden;text-overflow:ellipsis">'
              + hl(escHtml(a.name), q) + '</div>';
        html += '<div style="font-size:0.75rem;margin-top:2px">';
        if (a.username) {
          html += '<span style="color:var(--pistachio-dark);font-weight:600">'
                + '@' + hl(escHtml(a.username), q) + '</span> &middot; ';
        }
        html += '<span style="color:var(--ink-muted);text-transform:capitalize">'
              + escHtml(a.role) + '</span>'
              + ' &middot; <span style="color:var(--ink-muted)">'
              + a.posts + ' post' + (a.posts !== 1 ? 's' : '') + '</span>';
        html += '</div></div>';
        html += '<i class="fa-solid fa-arrow-right" style="color:var(--ink-muted);font-size:0.75rem;flex-shrink:0"></i>';
        html += '</a>';
      });
    }

    /* ── ARTICLES ─────────────────────────────────────────────── */
    if (hasResults) {
      html += '<div style="padding:8px 18px 5px;font-size:0.68rem;font-weight:700;'
            + 'text-transform:uppercase;letter-spacing:0.1em;color:var(--ink-muted);'
            + 'border-bottom:1px solid var(--border)'
            + (hasAuthors ? ';margin-top:2px' : '') + '">Articles</div>';

      data.results.forEach(function(r) {
        html += '<a href="' + r.url + '" style="display:flex;gap:14px;align-items:center;'
              + 'padding:12px 18px;text-decoration:none;border-bottom:1px solid var(--border);'
              + 'transition:background .12s" '
              + 'onmouseover="this.style.background=\'var(--cream)\'" '
              + 'onmouseout="this.style.background=\'transparent\'">';

        /* Thumbnail */
        html += '<div style="width:54px;height:42px;border-radius:8px;overflow:hidden;'
              + 'flex-shrink:0;background:var(--pistachio-pale)">';
        if (r.image) {
          html += '<img src="' + r.image + '" style="width:100%;height:100%;object-fit:cover">';
        } else {
          html += '<div style="width:100%;height:100%;display:flex;align-items:center;'
                + 'justify-content:center;font-size:1.3rem">' + (r.cat_icon || '📄') + '</div>';
        }
        html += '</div>';

        /* Content */
        html += '<div style="flex:1;min-width:0">';
        html += '<div style="font-size:0.9rem;font-weight:700;color:var(--ink);'
              + 'white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-bottom:2px">'
              + hl(escHtml(r.title), q) + '</div>';
        if (r.excerpt) {
          html += '<div style="font-size:0.78rem;color:var(--ink-muted);overflow:hidden;'
                + 'display:-webkit-box;-webkit-line-clamp:1;-webkit-box-orient:vertical;margin-bottom:3px">'
                + hl(escHtml(r.excerpt), q) + '</div>';
        }
        html += '<div style="font-size:0.72rem;color:var(--ink-faint)">';
        if (r.cat_name) {
          html += '<span style="color:var(--pistachio-dark)">' + r.cat_icon + ' ' + escHtml(r.cat_name) + '</span> &middot; ';
        }
        html += escHtml(r.author) + ' &middot; ' + r.date;
        html += '</div></div>';

        /* Views */
        html += '<div style="flex-shrink:0;font-size:0.72rem;color:var(--ink-muted);'
              + 'text-align:right;white-space:nowrap">' + r.views + ' views</div>';
        html += '</a>';
      });
    }

    /* ── Footer ───────────────────────────────────────────────── */
    html += '<a href="search.php?q=' + encodeURIComponent(q)
          + '" style="display:block;padding:12px 18px;text-align:center;font-size:0.85rem;'
          + 'font-weight:600;color:var(--pistachio-dark);text-decoration:none;'
          + 'background:var(--cream);transition:background .12s" '
          + 'onmouseover="this.style.background=\'var(--pistachio-pale)\'" '
          + 'onmouseout="this.style.background=\'var(--cream)\'">'
          + 'View all ' + data.total + ' result' + (data.total !== 1 ? 's' : '')
          + ' for &ldquo;' + escHtml(q) + '&rdquo; →</a>';

    results.innerHTML = html;
    results.style.display = 'block';
  }

})();
</script>

<?php require_once 'includes/footer.php'; ?>