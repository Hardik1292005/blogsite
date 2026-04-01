<?php
require_once 'includes/header.php';
$conn->query("ALTER TABLE posts ADD COLUMN IF NOT EXISTS is_members_only TINYINT(1) DEFAULT 0");
$page_title = 'All Blog Posts';

// Pagination
$per_page = max(1, (int)getSetting($conn, 'per_page', 9));
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $per_page;

// Filters
$cat_slug = isset($_GET['cat']) ? sanitize($conn, $_GET['cat']) : '';
$tag_slug = isset($_GET['tag']) ? sanitize($conn, $_GET['tag']) : '';
$sort = in_array($_GET['sort'] ?? '', ['popular', 'newest', 'oldest']) ? $_GET['sort'] : 'newest';

// Build WHERE
$where = ["p.status='published'"];
if ($cat_slug) {
    $cat_row = $conn->query("SELECT id, name FROM categories WHERE slug='$cat_slug'")->fetch_assoc();
    if ($cat_row) $where[] = "p.category_id={$cat_row['id']}";
}
if ($tag_slug) {
    $tag_row = $conn->query("SELECT id, name FROM tags WHERE slug='$tag_slug'")->fetch_assoc();
    if ($tag_row) $where[] = "p.id IN (SELECT post_id FROM post_tags WHERE tag_id={$tag_row['id']})";
}
$where_sql = implode(' AND ', $where);

// Sort
$order = match($sort) {
    'popular' => 'p.views DESC',
    'oldest' => 'p.created_at ASC',
    default => 'p.created_at DESC'
};

// Count total
$total = $conn->query("SELECT COUNT(*) as c FROM posts p WHERE $where_sql")->fetch_assoc()['c'];
$total_pages = ceil($total / $per_page);

// Fetch posts
$posts_q = $conn->query("
  SELECT p.*, u.name as author_name, u.profile_image as author_img, c.name as cat_name, c.slug as cat_slug
  FROM posts p
  LEFT JOIN users u ON p.author_id = u.id
  LEFT JOIN categories c ON p.category_id = c.id
  WHERE $where_sql
  ORDER BY $order
  LIMIT $per_page OFFSET $offset
");
$posts = [];
while ($r = $posts_q->fetch_assoc()) $posts[] = $r;

// Sidebar data
$all_cats = $conn->query("SELECT c.*, COUNT(p.id) as cnt FROM categories c INNER JOIN posts p ON c.id=p.category_id AND p.status='published' GROUP BY c.id ORDER BY RAND() LIMIT 6");
$popular = $conn->query("SELECT id, title, slug, views FROM posts WHERE status='published' ORDER BY views DESC LIMIT 5");
// Tags widget — respect admin settings
$tags_max    = max(1, (int)getSetting($conn, 'tags_widget_max', 10));
$tags_hidden = array_filter(explode(',', getSetting($conn, 'tags_widget_hidden', '')));
$hidden_sql  = count($tags_hidden) ? 'AND t.id NOT IN (' . implode(',', array_map('intval', $tags_hidden)) . ')' : '';
$tags_q      = $conn->query("SELECT t.*, COUNT(pt.post_id) as usage_count FROM tags t LEFT JOIN post_tags pt ON t.id=pt.tag_id WHERE 1 $hidden_sql GROUP BY t.id ORDER BY usage_count DESC LIMIT $tags_max");
$tags_arr = [];
while ($r = $tags_q->fetch_assoc()) $tags_arr[] = $r;
?>

<!-- Page Header -->
<div style="background:var(--white);padding:48px 0 40px;border-bottom:1px solid var(--border)">
  <div class="container">
    <div class="breadcrumb">
      <a href="<?= SITE_URL ?>">Home</a>
      <span class="breadcrumb-sep">/</span>
      <span>Blog</span>
      <?php if($cat_slug && isset($cat_row)): ?>
      <span class="breadcrumb-sep">/</span>
      <span><?= htmlspecialchars($cat_row['name']) ?></span>
      <?php elseif($tag_slug && isset($tag_row)): ?>
      <span class="breadcrumb-sep">/</span>
      <span>#<?= htmlspecialchars($tag_row['name']) ?></span>
      <?php endif; ?>
    </div>
    <h1 style="font-size:2.5rem;margin-bottom:8px">
      <?php if($cat_slug && isset($cat_row)): ?>
      <?= htmlspecialchars($cat_row['name']) ?> Articles
      <?php elseif($tag_slug && isset($tag_row)): ?>
      #<?= htmlspecialchars($tag_row['name']) ?>
      <?php else: ?>
      All Articles
      <?php endif; ?>
    </h1>
    <p style="color:var(--ink-muted)"><?= number_format($total) ?> article<?= $total !== 1 ? 's' : '' ?> found</p>
  </div>
</div>

<section class="section">
  <div class="container">
    <div class="layout-with-sidebar">
      <div>
        <!-- Filter Bar -->
        <div class="filter-bar">
          <!-- Category chips wrapper — overflow hidden clips chips only, not the dropdown -->
          <div style="display:flex;align-items:center;gap:12px;overflow:hidden;flex:1;min-width:0">
            <a href="blog.php" class="filter-btn <?= !$cat_slug && !$tag_slug ? 'active' : '' ?>" style="flex-shrink:0;white-space:nowrap">All</a>
            <?php
            $fc_all = $conn->query("SELECT name, slug FROM categories WHERE EXISTS (SELECT 1 FROM posts p WHERE p.category_id=categories.id AND p.status='published') ORDER BY name");
            $fc_list = [];
            while ($r = $fc_all->fetch_assoc()) $fc_list[] = $r;
            $max_visible = 5;
            $active_item = null;
            $pool = [];
            foreach ($fc_list as $item) {
              if ($cat_slug && $item['slug'] === $cat_slug) { $active_item = $item; }
              else { $pool[] = $item; }
            }
            shuffle($pool);
            $shown = array_slice($pool, 0, $active_item ? $max_visible - 1 : $max_visible);
            if ($active_item) array_unshift($shown, $active_item);
            foreach ($shown as $fc_r):
            ?>
            <a href="blog.php?cat=<?= $fc_r['slug'] ?>" class="filter-btn <?= $cat_slug===$fc_r['slug'] ? 'active' : '' ?>" style="flex-shrink:0;white-space:nowrap">
              <?= htmlspecialchars($fc_r['name']) ?>
            </a>
            <?php endforeach; ?>
            <a href="<?= SITE_URL ?>/categories.php" class="filter-btn" style="opacity:0.6;flex-shrink:0;white-space:nowrap" title="Browse all categories">More →</a>
          </div>
          <!-- Sort dropdown — outside the overflow:hidden wrapper so menu renders freely -->
          <div style="position:relative;flex-shrink:0" id="sortDropWrap">
            <button type="button" id="sortDropBtn" style="display:flex;align-items:center;gap:8px;padding:8px 16px;border:1.5px solid var(--border-dark);border-radius:100px;background:var(--white);font-size:0.875rem;font-family:var(--font-body);cursor:pointer;color:var(--ink);white-space:nowrap;transition:border-color .2s">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M7 12h10M11 18h2"/></svg>
              <span id="sortDropLabel"><?= $sort==='popular' ? 'Most Popular' : ($sort==='oldest' ? 'Oldest First' : 'Newest First') ?></span>
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" id="sortDropArrow" style="transition:transform .2s"><path d="M6 9l6 6 6-6"/></svg>
            </button>
            <div id="sortDropMenu" style="display:none;position:absolute;top:calc(100% + 6px);right:0;min-width:160px;background:var(--white);border:1.5px solid var(--border-dark);border-radius:12px;box-shadow:0 8px 24px rgba(0,0,0,.1);overflow:hidden;z-index:999">
              <?php
              $sort_opts = ['newest'=>'Newest First','popular'=>'Most Popular','oldest'=>'Oldest First'];
              foreach($sort_opts as $val=>$label):
                $params = array_filter(['cat'=>$cat_slug,'tag'=>$tag_slug,'sort'=>$val==='newest'?'':$val]);
                $href = 'blog.php?' . http_build_query($params);
              ?>
              <a href="<?= $href ?>" style="display:flex;align-items:center;justify-content:space-between;padding:10px 16px;font-size:0.875rem;color:<?= $sort===$val ? 'var(--pistachio-dark)' : 'var(--ink)' ?>;background:<?= $sort===$val ? 'var(--pistachio-pale,#f0f7ec)' : 'transparent' ?>;text-decoration:none;transition:background .15s;font-weight:<?= $sort===$val ? '600' : '400' ?>">
                <?= $label ?>
                <?php if($sort===$val): ?>
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 13l4 4L19 7"/></svg>
                <?php endif; ?>
              </a>
              <?php endforeach; ?>
            </div>
          </div>
          <script>
          (function(){
            var wrap  = document.getElementById('sortDropWrap');
            var btn   = document.getElementById('sortDropBtn');
            var menu  = document.getElementById('sortDropMenu');
            var arrow = document.getElementById('sortDropArrow');
            var open  = false;
            btn.addEventListener('click', function(e){
              e.stopPropagation();
              open = !open;
              menu.style.display  = open ? 'block' : 'none';
              arrow.style.transform = open ? 'rotate(180deg)' : '';
              btn.style.borderColor = open ? 'var(--pistachio)' : '';
            });
            document.addEventListener('click', function(){
              open = false;
              menu.style.display = 'none';
              arrow.style.transform = '';
              btn.style.borderColor = '';
            });
            /* Hover highlight on items */
            menu.querySelectorAll('a').forEach(function(a){
              a.addEventListener('mouseenter', function(){ if(this.style.background==='transparent'||!this.style.background) this.style.background='var(--cream,#faf8f4)'; });
              a.addEventListener('mouseleave', function(){ if(this.getAttribute('style').indexOf('pistachio')===-1) this.style.background='transparent'; });
            });
          })();
          </script>
        </div>

        <!-- Posts Grid -->
        <?php if(!empty($posts)): ?>
        <div class="posts-grid">
          <?php foreach($posts as $post): ?>
          <article class="post-card animate-fade-up">
            <div class="post-card-image">
              <?php if($post['featured_image']): ?>
              <img src="<?= UPLOADS_URL . $post['featured_image'] ?>" alt="<?= htmlspecialchars($post['title']) ?>" loading="lazy" />
              <?php else: ?>
              <div class="post-card-image-placeholder">📝</div>
              <?php endif; ?>
            </div>
            <div class="post-card-body">
              <div class="post-card-meta">
                <?php if($post['cat_name']): ?>
                <a href="blog.php?cat=<?= $post['cat_slug'] ?>" class="post-card-cat"><?= htmlspecialchars($post['cat_name']) ?></a>
                <?php endif; ?>
                <span><?= readingTime($post['content']) ?></span>
              </div>
              <h3 class="post-card-title">
                <a href="post.php?slug=<?= $post['slug'] ?>"><?= htmlspecialchars($post['title']) ?></a>
                <?php if (!empty($post['is_members_only'])): ?>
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
                  <span><i class="fa-regular fa-heart"></i> <?= $post['likes'] ?></span>
                </div>
              </div>
            </div>
          </article>
          <?php endforeach; ?>
        </div>

        <!-- Pagination -->
        <?php if($total_pages > 1): ?>
        <nav class="pagination">
          <?php if($page > 1): ?>
          <a href="?page=<?= $page-1 ?>&<?= http_build_query(array_filter(['cat'=>$cat_slug,'tag'=>$tag_slug,'sort'=>$sort!=='newest'?$sort:''])) ?>" class="page-link">‹</a>
          <?php endif; ?>
          <?php for($i = max(1,$page-2); $i <= min($total_pages,$page+2); $i++): ?>
          <a href="?page=<?= $i ?>&<?= http_build_query(array_filter(['cat'=>$cat_slug,'tag'=>$tag_slug,'sort'=>$sort!=='newest'?$sort:''])) ?>" class="page-link <?= $i===$page?'active':'' ?>"><?= $i ?></a>
          <?php endfor; ?>
          <?php if($page < $total_pages): ?>
          <a href="?page=<?= $page+1 ?>&<?= http_build_query(array_filter(['cat'=>$cat_slug,'tag'=>$tag_slug,'sort'=>$sort!=='newest'?$sort:''])) ?>" class="page-link">›</a>
          <?php endif; ?>
        </nav>
        <?php endif; ?>

        <?php else: ?>
        <div class="empty-state">
          <div class="empty-state-icon">📭</div>
          <h3>No articles found</h3>
          <p>Try a different filter or check back later.</p>
          <a href="blog.php" class="btn btn-primary mt-4">View All Posts</a>
        </div>
        <?php endif; ?>
      </div>

      <!-- SIDEBAR -->
      <aside class="sidebar">
        <div class="sidebar-widget">
          <div class="sidebar-widget-title">🔥 Popular</div>
          <?php $i=1; while ($pop = $popular->fetch_assoc()): ?>
          <div class="sidebar-post-item">
            <div class="sidebar-post-num">0<?= $i++ ?></div>
            <div>
              <div class="sidebar-post-title"><a href="post.php?slug=<?= $pop['slug'] ?>"><?= htmlspecialchars($pop['title']) ?></a></div>
              <div class="sidebar-post-meta"><?= number_format($pop['views']) ?> views</div>
            </div>
          </div>
          <?php endwhile; ?>
        </div>
        <div class="sidebar-widget">
          <div class="sidebar-widget-title">📂 Categories</div>
          <?php while ($cr = $all_cats->fetch_assoc()): ?>
          <div class="cat-list-item">
            <a href="blog.php?cat=<?= $cr['slug'] ?>"><?= htmlspecialchars($cr['name']) ?></a>
            <span class="cat-count"><?= $cr['cnt'] ?></span>
          </div>
          <?php endwhile; ?>
          <a href="<?= SITE_URL ?>/categories.php" style="display:block;margin-top:12px;font-size:0.82rem;color:var(--pistachio-dark);font-weight:600;text-decoration:none;text-align:center;padding:8px;border:1.5px solid var(--border);border-radius:8px;transition:background .15s" onmouseover="this.style.background='var(--pistachio-pale)'" onmouseout="this.style.background=''">View All Categories →</a>
        </div>
        <div class="sidebar-widget">
          <div class="sidebar-widget-title">🏷️ Tags</div>
          <div class="tag-cloud">
            <?php foreach($tags_arr as $t): ?>
            <a href="blog.php?tag=<?= $t['slug'] ?>" class="tag-item <?= $tag_slug===$t['slug']?'badge-green':'' ?>"><?= htmlspecialchars($t['name']) ?></a>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="sidebar-widget newsletter-widget">
          <div class="sidebar-widget-title">✉️ Newsletter</div>
          <form class="newsletter-form-js" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <?php if (isLoggedIn()): ?>
            <div style="position:relative">
              <input type="email" name="email" class="form-input"
                value="<?= htmlspecialchars($_SESSION['email'] ?? '') ?>"
                readonly
                style="background:var(--cream);color:var(--ink-muted);cursor:not-allowed;padding-right:36px" />
              <span style="position:absolute;right:12px;top:50%;transform:translateY(-50%);font-size:0.8rem" title="Your registered email">🔒</span>
            </div>
            <p style="font-size:0.75rem;color:var(--ink-faint);margin:6px 0 0">Subscribing as your registered account email.</p>
            <?php else: ?>
            <input type="email" name="email" class="form-input" placeholder="your@email.com" required />
            <?php endif; ?>
            <button type="submit" class="btn btn-primary" style="width:100%;margin-top:10px">Subscribe</button>
            <p class="nl-msg" style="font-size:0.8rem;margin-top:8px"></p>
          </form>
        </div>
      </aside>
    </div>
  </div>
</section>

<?php require_once 'includes/footer.php'; ?>