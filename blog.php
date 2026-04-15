<?php
require_once 'includes/header.php';
$conn->query("ALTER TABLE posts ADD COLUMN IF NOT EXISTS is_members_only TINYINT(1) DEFAULT 0");
$page_title = 'All Blog Posts';

$per_page = 9;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $per_page;

$cat_slug = isset($_GET['cat']) ? sanitize($conn, $_GET['cat']) : '';
$tag_slug = isset($_GET['tag']) ? sanitize($conn, $_GET['tag']) : '';
$sort = in_array($_GET['sort'] ?? '', ['popular', 'newest', 'oldest']) ? $_GET['sort'] : 'newest';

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

$order = match($sort) {
    'popular' => 'p.views DESC',
    'oldest'  => 'p.created_at ASC',
    default   => 'p.created_at DESC'
};

$total       = $conn->query("SELECT COUNT(*) as c FROM posts p WHERE $where_sql")->fetch_assoc()['c'];
$total_pages = ceil($total / $per_page);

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

$all_cats = $conn->query("SELECT c.*, COUNT(p.id) as cnt FROM categories c LEFT JOIN posts p ON c.id=p.category_id AND p.status='published' GROUP BY c.id ORDER BY cnt DESC");
$popular  = $conn->query("SELECT id, title, slug, views FROM posts WHERE status='published' ORDER BY views DESC LIMIT 5");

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
    <h1 class="page-title" style="font-size:2.5rem;margin-bottom:8px">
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
      <!-- min-width:0 prevents CSS grid blowout that shifts content off-center -->
      <div style="min-width:0">

        <!-- ── Filter Bar ── -->
        <div class="filter-bar">

          <!-- Visible pills: All + up to 5 categories -->
          <div class="filter-pills-scroll" id="filterPillsScroll">
            <a href="blog.php" class="filter-btn <?= !$cat_slug && !$tag_slug ? 'active' : '' ?>">All</a>
            <?php
            $PILLS_LIMIT = 5;
            $fc_all      = $conn->query("SELECT name, slug FROM categories ORDER BY name");
            $fc_rows     = [];
            while ($r = $fc_all->fetch_assoc()) $fc_rows[] = $r;

            /* If the active category isn't in the first 5, swap it in at position 5 */
            $visible = array_slice($fc_rows, 0, $PILLS_LIMIT);
            $active_in_visible = !$cat_slug;
            foreach ($visible as $v) {
                if ($v['slug'] === $cat_slug) { $active_in_visible = true; break; }
            }
            if (!$active_in_visible && $cat_slug) {
                foreach ($fc_rows as $idx => $r) {
                    if ($r['slug'] === $cat_slug) {
                        $visible[$PILLS_LIMIT - 1] = $r; /* replace last visible pill */
                        break;
                    }
                }
            }
            foreach ($visible as $fc_r):
            ?>
            <a href="blog.php?cat=<?= $fc_r['slug'] ?>"
               class="filter-btn <?= $cat_slug === $fc_r['slug'] ? 'active' : '' ?>">
              <?= htmlspecialchars($fc_r['name']) ?>
            </a>
            <?php endforeach; ?>

            <!-- More → links to the categories page -->
            <a href="<?= SITE_URL ?>/categories.php"
               class="filter-btn filter-btn-more"
               style="display:inline-flex;align-items:center;gap:5px;">
              More
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none"
                   stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                   stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
            </a>
          </div>

          <!-- Sort dropdown — outside scroll wrapper so it is never clipped -->
          <div class="filter-sort-wrap" id="sortDropWrap">
            <button type="button" id="sortDropBtn"
              style="display:flex;align-items:center;gap:8px;padding:8px 16px;
                     border:1.5px solid var(--border-dark);border-radius:100px;
                     background:var(--white);font-size:0.875rem;font-family:var(--font-body);
                     cursor:pointer;color:var(--ink);white-space:nowrap;transition:border-color .2s;
                     line-height:1;">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M7 12h10M11 18h2"/></svg>
              <span id="sortDropLabel"><?= $sort==='popular' ? 'Most Popular' : ($sort==='oldest' ? 'Oldest First' : 'Newest First') ?></span>
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"
                   id="sortDropArrow" style="transition:transform .2s"><path d="M6 9l6 6 6-6"/></svg>
            </button>
            <div id="sortDropMenu"
              style="display:none;position:absolute;top:calc(100% + 6px);right:0;min-width:160px;
                     background:var(--white);border:1.5px solid var(--border-dark);border-radius:12px;
                     box-shadow:0 8px 24px rgba(0,0,0,.1);overflow:hidden;z-index:999">
              <?php
              $sort_opts = ['newest'=>'Newest First','popular'=>'Most Popular','oldest'=>'Oldest First'];
              foreach($sort_opts as $val=>$label):
                $params = array_filter(['cat'=>$cat_slug,'tag'=>$tag_slug,'sort'=>$val==='newest'?'':$val]);
                $href   = 'blog.php?' . http_build_query($params);
              ?>
              <a href="<?= $href ?>"
                style="display:flex;align-items:center;justify-content:space-between;padding:10px 16px;
                       font-size:0.875rem;text-decoration:none;transition:background .15s;
                       color:<?= $sort===$val ? 'var(--pistachio-dark)' : 'var(--ink)' ?>;
                       background:<?= $sort===$val ? 'var(--pistachio-pale,#f0f7ec)' : 'transparent' ?>;
                       font-weight:<?= $sort===$val ? '600' : '400' ?>;">
                <?= $label ?>
                <?php if($sort===$val): ?>
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 13l4 4L19 7"/></svg>
                <?php endif; ?>
              </a>
              <?php endforeach; ?>
            </div>
          </div><!-- /filter-sort-wrap -->

        </div><!-- /filter-bar -->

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
            menu.style.display   = open ? 'block' : 'none';
            arrow.style.transform = open ? 'rotate(180deg)' : '';
            btn.style.borderColor = open ? 'var(--pistachio)' : '';
          });
          document.addEventListener('click', function(){
            open = false;
            menu.style.display   = 'none';
            arrow.style.transform = '';
            btn.style.borderColor = '';
          });
          menu.querySelectorAll('a').forEach(function(a){
            a.addEventListener('mouseenter', function(){
              if(!this.style.background || this.style.background === 'transparent')
                this.style.background = 'var(--cream,#faf8f4)';
            });
            a.addEventListener('mouseleave', function(){
              if(this.getAttribute('style').indexOf('pistachio') === -1)
                this.style.background = 'transparent';
            });
          });

          /* Scroll active pill into view on page load */
          var scroll = document.getElementById('filterPillsScroll');
          var active = scroll ? scroll.querySelector('.filter-btn.active') : null;
          if (active && scroll) {
            setTimeout(function(){
              active.scrollIntoView({ behavior:'smooth', block:'nearest', inline:'center' });
            }, 80);
          }
        })();
        </script>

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
                <a href="blog.php?cat=<?= $post['cat_slug'] ?>" class="post-card-cat"><?= htmlspecialchars($post['cat_name']) ?></a>
                <?php endif; ?>
                <span><?= readingTime($post['content']) ?></span>
              </div>
              <h3 class="post-card-title">
                <a href="post.php?slug=<?= $post['slug'] ?>"><?= htmlspecialchars($post['title']) ?></a>
                <?php if (!empty($post['is_members_only'])): ?>
                <span style="display:inline-flex;align-items:center;gap:5px;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:4px 12px 4px 8px;border-radius:100px;font-size:0.78rem;font-weight:700;vertical-align:middle;">
                  <span style="display:inline-flex;align-items:center;justify-content:center;width:16px;height:16px;min-width:16px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);flex-shrink:0;box-shadow:0 1px 3px rgba(0,0,0,0.15);">
                    <i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff;line-height:1;"></i>
                  </span> Members
                </span>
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
        <div class="sidebar-widget sidebar-widget--cats">
          <div class="sidebar-widget-title">📂 Categories</div>

          <?php
          /* Collect all category rows so we can split above/below the fold */
          $cat_rows = [];
          while ($cr = $all_cats->fetch_assoc()) $cat_rows[] = $cr;
          $CAT_FOLD = 10;
          $above    = array_slice($cat_rows, 0, $CAT_FOLD);
          $below    = array_slice($cat_rows, $CAT_FOLD);
          ?>

          <!-- Always-visible top 10 -->
          <?php foreach ($above as $cr): ?>
          <div class="cat-list-item">
            <a href="blog.php?cat=<?= $cr['slug'] ?>"
               class="<?= $cat_slug === $cr['slug'] ? 'cat-list-active' : '' ?>">
              <?= htmlspecialchars($cr['name']) ?>
            </a>
            <span class="cat-count"><?= $cr['cnt'] ?></span>
          </div>
          <?php endforeach; ?>

          <?php if (!empty($below)): ?>
          <!-- Collapsible wrapper — animates open/closed -->
          <div id="catScrollWrap"
               style="max-height:0;overflow:hidden;transition:max-height .35s cubic-bezier(.4,0,.2,1);">
            <!-- Inner scroll container — fixed height so the page itself never scrolls -->
            <div id="catInnerScroll"
                 style="max-height:280px;overflow-y:auto;
                        border-top:1px solid var(--border);
                        margin-top:2px;padding-top:2px;
                        /* custom scrollbar */
                        scrollbar-width:thin;
                        scrollbar-color:var(--pistachio-light) transparent;">
              <?php foreach ($below as $cr): ?>
              <div class="cat-list-item">
                <a href="blog.php?cat=<?= $cr['slug'] ?>"
                   class="<?= $cat_slug === $cr['slug'] ? 'cat-list-active' : '' ?>">
                  <?= htmlspecialchars($cr['name']) ?>
                </a>
                <span class="cat-count"><?= $cr['cnt'] ?></span>
              </div>
              <?php endforeach; ?>
            </div>
            <!-- Fade mask at the bottom signals more content below -->
            <div id="catScrollFade"
                 style="height:32px;margin-top:-32px;position:relative;pointer-events:none;
                        background:linear-gradient(to bottom,transparent,var(--white));
                        transition:opacity .2s;">
            </div>
          </div>

          <!-- Toggle button -->
          <button id="catToggleBtn" type="button"
            style="display:flex;align-items:center;justify-content:center;gap:6px;
                   width:100%;margin-top:12px;padding:8px 0;border:1.5px solid var(--border-dark);
                   border-radius:100px;background:var(--cream);font-size:0.8rem;font-weight:600;
                   color:var(--ink-muted);cursor:pointer;font-family:var(--font-body);
                   transition:border-color .2s,color .2s,background .2s">
            <span id="catToggleLabel">Show <?= count($below) ?> more</span>
            <svg id="catToggleIcon" width="13" height="13" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor" stroke-width="2.5"
                 stroke-linecap="round" stroke-linejoin="round"
                 style="transition:transform .3s">
              <path d="M6 9l6 6 6-6"/>
            </svg>
          </button>

          <script>
          (function(){
            var wrap   = document.getElementById('catScrollWrap');
            var inner  = document.getElementById('catInnerScroll');
            var fade   = document.getElementById('catScrollFade');
            var btn    = document.getElementById('catToggleBtn');
            var label  = document.getElementById('catToggleLabel');
            var icon   = document.getElementById('catToggleIcon');
            var open   = <?php
              $active_below = false;
              foreach ($below as $cr) {
                if ($cr['slug'] === $cat_slug) { $active_below = true; break; }
              }
              echo $active_below ? 'true' : 'false';
            ?>;
            /* The expanded height = inner scroll container height + border + padding */
            var EXPANDED_H = 296; /* 280px inner + 16px top spacing */
            var MORE_LABEL = 'Show <?= count($below) ?> more';
            var LESS_LABEL = 'Show less';

            /* Hide fade when scrolled to the bottom of the inner list */
            inner.addEventListener('scroll', function(){
              var atBottom = inner.scrollTop + inner.clientHeight >= inner.scrollHeight - 4;
              fade.style.opacity = atBottom ? '0' : '1';
            });

            function apply() {
              if (open) {
                wrap.style.maxHeight  = EXPANDED_H + 'px';
                label.textContent     = LESS_LABEL;
                icon.style.transform  = 'rotate(180deg)';
                btn.style.borderColor = 'var(--pistachio-light)';
                btn.style.color       = 'var(--pistachio-dark)';
                btn.style.background  = 'var(--pistachio-pale)';
                /* reset fade in case scrolled previously */
                fade.style.opacity    = '1';
              } else {
                wrap.style.maxHeight  = '0';
                label.textContent     = MORE_LABEL;
                icon.style.transform  = '';
                btn.style.borderColor = '';
                btn.style.color       = '';
                btn.style.background  = '';
                /* reset inner scroll position when collapsed */
                inner.scrollTop       = 0;
                fade.style.opacity    = '1';
              }
            }

            /* Auto-open without animation when active cat is in overflow */
            if (open) {
              wrap.style.transition = 'none';
              apply();
              requestAnimationFrame(function(){
                requestAnimationFrame(function(){
                  wrap.style.transition = 'max-height .35s cubic-bezier(.4,0,.2,1)';
                });
              });
            }

            btn.addEventListener('click', function(){ open = !open; apply(); });

            btn.addEventListener('mouseenter', function(){
              if (!open) {
                this.style.borderColor = 'var(--pistachio)';
                this.style.color       = 'var(--pistachio-dark)';
              }
            });
            btn.addEventListener('mouseleave', function(){
              if (!open) {
                this.style.borderColor = '';
                this.style.color       = '';
                this.style.background  = '';
              }
            });
          })();
          </script>
          <?php endif; ?>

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
          <?php if (isLoggedIn()): ?>
          <p style="font-size:0.88rem;color:var(--ink-muted);margin-bottom:16px">Get weekly articles in your inbox.</p>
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
            <button type="submit" class="btn btn-primary" style="width:100%">Subscribe</button>
            <p class="nl-msg" style="font-size:0.8rem;margin-top:8px"></p>
          </form>
          <?php else: ?>
          <p style="font-size:0.88rem;color:var(--ink-muted);margin-bottom:14px">Get weekly articles in your inbox.</p>
          <div style="text-align:center;padding:4px 0">
            <div style="font-size:1.8rem;margin-bottom:10px">🔐</div>
            <p style="font-size:0.83rem;color:var(--ink-muted);margin-bottom:14px;line-height:1.5">
              Please log in to subscribe to our newsletter.
            </p>
            <a href="<?= SITE_URL ?>/login.php"
              style="display:block;width:100%;padding:10px 0;background:var(--pistachio-dark);color:#fff;border-radius:var(--radius-full);font-size:0.87rem;font-weight:700;text-decoration:none;text-align:center;transition:background .15s"
              onmouseover="this.style.background='var(--pistachio)'" onmouseout="this.style.background='var(--pistachio-dark)'">
              Login to Subscribe
            </a>
            <p style="font-size:0.72rem;color:var(--ink-faint);margin-top:10px">No spam. Unsubscribe anytime.</p>
          </div>
          <?php endif; ?>
        </div>
      </aside>
    </div>
  </div>
</section>

<?php require_once 'includes/footer.php'; ?>