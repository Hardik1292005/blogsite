<?php
require_once 'includes/header.php';
$q = sanitize($conn, $_GET['q'] ?? '');
$page_title = $q ? 'Search: ' . htmlspecialchars($q) : 'Search';

$post_results   = [];
$author_results = [];
$total_posts    = 0;

if (strlen($q) >= 2) {
    $like = "%$q%";

    $total_q = $conn->query("
        SELECT COUNT(*) as c FROM posts p
        LEFT JOIN users u ON p.author_id = u.id
        WHERE p.status='published'
          AND (p.title LIKE '$like' OR p.content LIKE '$like' OR p.excerpt LIKE '$like' OR u.name LIKE '$like')
    ")->fetch_assoc();
    $total_posts = (int)$total_q['c'];

    $rq = $conn->query("
        SELECT p.*, u.name as author_name, u.id as author_uid, u.profile_image as author_img,
               c.name as cat_name, c.icon as cat_icon
        FROM posts p
        LEFT JOIN users u ON p.author_id = u.id
        LEFT JOIN categories c ON p.category_id = c.id
        WHERE p.status='published'
          AND (p.title LIKE '$like' OR p.content LIKE '$like' OR p.excerpt LIKE '$like' OR u.name LIKE '$like')
        ORDER BY p.views DESC LIMIT 20
    ");
    while ($r = $rq->fetch_assoc()) $post_results[] = $r;

    $aq = $conn->query("
        SELECT u.id, u.name, u.username, u.bio, u.profile_image, u.role, COUNT(p.id) as post_count
        FROM users u
        LEFT JOIN posts p ON p.author_id = u.id AND p.status='published'
        WHERE u.is_blocked=0 AND u.role IN ('admin','editor','author')
          AND (u.name LIKE '$like' OR u.username LIKE '$like' OR u.bio LIKE '$like')
        GROUP BY u.id ORDER BY post_count DESC LIMIT 6
    ");
    while ($r = $aq->fetch_assoc()) $author_results[] = $r;
}
?>

<!-- Page header -->
<div style="background:var(--white);border-bottom:1px solid var(--border);padding:44px 0 36px">
  <div class="container">
    <h1 style="font-size:1.9rem;font-family:var(--font-display);margin:0 0 6px">
      <?php if($q): ?>
        Results for "<em style="color:var(--pistachio-dark);font-style:italic"><?= htmlspecialchars($q) ?></em>"
      <?php else: ?>
        Search
      <?php endif; ?>
    </h1>
    <?php if($q && ($total_posts > 0 || !empty($author_results))): ?>
    <p style="color:var(--ink-muted);font-size:0.92rem;margin:0">
      <?php
        $parts = [];
        if ($total_posts > 0) $parts[] = number_format($total_posts) . ' article' . ($total_posts != 1 ? 's' : '');
        if (!empty($author_results)) $parts[] = count($author_results) . ' author' . (count($author_results) != 1 ? 's' : '');
        echo implode(' &middot; ', $parts) . ' found';
      ?>
    </p>
    <?php endif; ?>
  </div>
</div>

<section class="section">
  <div class="container">

    <!-- Search form -->
    <form method="GET" action="search.php"
          style="max-width:580px;margin:0 auto 52px;display:flex;gap:10px;position:relative" id="searchPageForm">
      <div style="flex:1;position:relative">
        <input type="text" name="q" class="form-input" id="searchPageInput"
               placeholder="Search articles, topics, authors..."
               value="<?= htmlspecialchars($q) ?>" style="flex:1;font-size:0.95rem;width:100%;padding-right:36px" autocomplete="off" autofocus>
        <span id="searchPageSpinner" style="display:none;position:absolute;right:12px;top:50%;transform:translateY(-50%)">
          <i class="fa-solid fa-circle-notch fa-spin" style="color:var(--pistachio-dark);font-size:0.9rem"></i>
        </span>
        <!-- Live results dropdown -->
        <div id="searchPageResults" style="display:none;position:absolute;top:calc(100% + 6px);left:0;right:0;background:var(--white);border:1.5px solid var(--border);border-radius:14px;box-shadow:0 12px 40px rgba(0,0,0,.12);z-index:999;overflow:hidden;max-height:420px;overflow-y:auto;text-align:left"></div>
      </div>
      <button type="submit" class="btn btn-primary" style="flex-shrink:0">
        <i class="fa-solid fa-magnifying-glass"></i> Search
      </button>
    </form>

    <?php if($q && empty($post_results) && empty($author_results)): ?>
    <!-- No results -->
    <div class="empty-state">
      <div class="empty-state-icon">🔎</div>
      <h3>No results for "<?= htmlspecialchars($q) ?>"</h3>
      <p>Try different keywords or browse all posts.</p>
      <a href="blog.php" class="btn btn-primary" style="margin-top:16px">Browse All Posts</a>
    </div>

    <?php elseif($q): ?>

      <!-- ══ AUTHORS ══════════════════════════════════════════ -->
      <?php if(!empty($author_results)): ?>
      <div style="margin-bottom:52px">

        <!-- Section label -->
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:20px">
          <span style="background:var(--pistachio-pale);color:var(--pistachio-dark);
                       padding:5px 15px;border-radius:50px;font-size:0.82rem;font-weight:700;
                       display:inline-flex;align-items:center;gap:5px">
            👤 Authors
          </span>
          <span style="color:var(--ink-faint);font-size:0.83rem">
            <?= count($author_results) ?> found
          </span>
        </div>

        <!-- Author cards grid -->
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:12px">
          <?php foreach($author_results as $a): ?>
          <a href="<?= SITE_URL ?>/author.php?id=<?= (int)$a['id'] ?>"
             style="display:flex;align-items:center;gap:14px;
                    padding:16px 18px;
                    background:var(--white);
                    border:1.5px solid var(--border);
                    border-radius:14px;
                    text-decoration:none;
                    transition:border-color .15s,box-shadow .15s"
             onmouseover="this.style.borderColor='var(--pistachio-dark)';this.style.boxShadow='0 4px 16px rgba(0,0,0,0.08)'"
             onmouseout="this.style.borderColor='var(--border)';this.style.boxShadow='none'">

            <!-- Avatar -->
            <?php if(!empty($a['profile_image'])): ?>
            <img src="<?= UPLOADS_URL . $a['profile_image'] ?>"
                 alt="<?= htmlspecialchars($a['name']) ?>"
                 style="width:52px;height:52px;border-radius:50%;object-fit:cover;
                        border:2px solid var(--pistachio-pale);flex-shrink:0">
            <?php else: ?>
            <div style="width:52px;height:52px;border-radius:50%;
                        background:var(--pistachio);color:#fff;
                        display:flex;align-items:center;justify-content:center;
                        font-size:1.3rem;font-weight:700;flex-shrink:0;
                        font-family:var(--font-display)">
              <?= strtoupper(substr($a['name'], 0, 1)) ?>
            </div>
            <?php endif; ?>

            <!-- Info -->
            <div style="min-width:0;flex:1">
              <div style="font-weight:700;font-size:0.95rem;color:var(--ink);
                          white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                <?= htmlspecialchars($a['name']) ?>
              </div>
              <?php if(!empty($a['username'])): ?>
              <div style="font-size:0.78rem;color:var(--pistachio-dark);font-weight:600;margin:1px 0 2px">
                @<?= htmlspecialchars($a['username']) ?>
              </div>
              <?php endif; ?>
              <div style="font-size:0.78rem;color:var(--ink-muted);
                          text-transform:capitalize;margin:2px 0 5px">
                <?= htmlspecialchars($a['role']) ?> &middot;
                <?= (int)$a['post_count'] ?> post<?= $a['post_count'] != 1 ? 's' : '' ?>
              </div>
              <?php if(!empty($a['bio'])): ?>
              <div style="font-size:0.8rem;color:var(--ink-light);line-height:1.45;
                          overflow:hidden;display:-webkit-box;
                          -webkit-line-clamp:2;-webkit-box-orient:vertical">
                <?= htmlspecialchars(strip_tags($a['bio'])) ?>
              </div>
              <?php endif; ?>
            </div>

          </a><!-- end author card -->
          <?php endforeach; ?>
        </div>

      </div>
      <?php endif; ?>

      <!-- ══ ARTICLES ═════════════════════════════════════════ -->
      <?php if(!empty($post_results)): ?>

        <!-- Section label -->
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:20px">
          <span style="background:var(--pistachio-pale);color:var(--pistachio-dark);
                       padding:5px 15px;border-radius:50px;font-size:0.82rem;font-weight:700;
                       display:inline-flex;align-items:center;gap:5px">
            📄 Articles
          </span>
          <span style="color:var(--ink-faint);font-size:0.83rem">
            <?= number_format($total_posts) ?> found
          </span>
        </div>

        <!-- Structured list layout -->
        <div style="display:flex;flex-direction:column;gap:0;border:1.5px solid var(--border);border-radius:16px;overflow:hidden;background:var(--white)">
          <?php foreach($post_results as $i => $post): ?>
          <a href="post.php?slug=<?= $post['slug'] ?>"
             style="display:flex;gap:16px;align-items:center;padding:16px 20px;text-decoration:none;
                    background:var(--white);transition:background .15s;
                    <?= $i > 0 ? 'border-top:1px solid var(--border)' : '' ?>"
             onmouseover="this.style.background='var(--cream)'"
             onmouseout="this.style.background='var(--white)'">

            <!-- Thumbnail -->
            <div style="width:88px;height:66px;border-radius:10px;overflow:hidden;flex-shrink:0;background:var(--pistachio-pale)">
              <?php if(!empty($post['featured_image'])): ?>
              <img src="<?= UPLOADS_URL . $post['featured_image'] ?>"
                   alt="<?= htmlspecialchars($post['title']) ?>"
                   loading="lazy"
                   style="width:100%;height:100%;object-fit:cover">
              <?php else: ?>
              <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;font-size:1.5rem">
                <?= htmlspecialchars($post['cat_icon'] ?? '📄') ?>
              </div>
              <?php endif; ?>
            </div>

            <!-- Content -->
            <div style="flex:1;min-width:0">
              <!-- Category + reading time -->
              <div style="display:flex;align-items:center;gap:8px;margin-bottom:5px">
                <?php if(!empty($post['cat_name'])): ?>
                <span style="font-size:0.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--pistachio-dark)">
                  <?= htmlspecialchars($post['cat_icon'] ?? '') ?> <?= htmlspecialchars($post['cat_name']) ?>
                </span>
                <span style="color:var(--border-dark)">·</span>
                <?php endif; ?>
                <span style="font-size:0.72rem;color:var(--ink-muted)"><?= readingTime($post['content']) ?></span>
              </div>

              <!-- Title -->
              <div style="font-size:0.97rem;font-weight:700;color:var(--ink);line-height:1.35;
                           margin-bottom:5px;overflow:hidden;display:-webkit-box;
                           -webkit-line-clamp:1;-webkit-box-orient:vertical">
                <?= htmlspecialchars($post['title']) ?>
              </div>

              <!-- Excerpt -->
              <div style="font-size:0.82rem;color:var(--ink-muted);line-height:1.5;
                           overflow:hidden;display:-webkit-box;
                           -webkit-line-clamp:1;-webkit-box-orient:vertical;margin-bottom:8px">
                <?= htmlspecialchars(substr(strip_tags($post['excerpt'] ?? $post['content']), 0, 160)) ?>
              </div>

              <!-- Author + date + views -->
              <div style="display:flex;align-items:center;gap:8px;font-size:0.78rem;color:var(--ink-muted)">
                <?php if(!empty($post['author_img'])): ?>
                <img src="<?= UPLOADS_URL . $post['author_img'] ?>"
                     style="width:20px;height:20px;border-radius:50%;object-fit:cover;flex-shrink:0">
                <?php else: ?>
                <div style="width:20px;height:20px;border-radius:50%;background:var(--pistachio);color:#fff;
                             display:flex;align-items:center;justify-content:center;font-size:0.65rem;
                             font-weight:700;flex-shrink:0">
                  <?= strtoupper(substr($post['author_name'] ?? 'A', 0, 1)) ?>
                </div>
                <?php endif; ?>
                <span style="font-weight:500;color:var(--ink)"><?= htmlspecialchars($post['author_name'] ?? 'Admin') ?></span>
                <span>·</span>
                <span><?= timeAgo($post['created_at']) ?></span>
                <span>·</span>
                <span>👁 <?= number_format($post['views']) ?></span>
              </div>
            </div>

            <!-- Arrow -->
            <i class="fa-solid fa-chevron-right" style="color:var(--border-dark);font-size:0.8rem;flex-shrink:0"></i>

          </a>
          <?php endforeach; ?>
        </div>

        <?php if($total_posts > 20): ?>
        <div style="text-align:center;margin-top:20px">
          <a href="blog.php" class="btn btn-outline btn-sm">Browse all articles →</a>
        </div>
        <?php endif; ?>

      <?php endif; ?>

    <?php endif; ?>
  </div>
</section>

<script>
(function() {
  var input   = document.getElementById('searchPageInput');
  var results = document.getElementById('searchPageResults');
  var spinner = document.getElementById('searchPageSpinner');
  var timer   = null, lastQ = '';

  if (!input) return;

  input.addEventListener('input', function() {
    var q = input.value.trim();
    if (q.length < 2) {
      results.style.display = 'none';
      spinner.style.display = 'none';
      lastQ = ''; return;
    }
    if (q === lastQ) return;
    spinner.style.display = 'inline-block';
    clearTimeout(timer);
    timer = setTimeout(function() { doSearch(q); }, 280);
  });

  // Close on outside click
  document.addEventListener('click', function(e) {
    if (!input.contains(e.target) && !results.contains(e.target)) results.style.display = 'none';
  });

  function doSearch(q) {
    lastQ = q;
    fetch('<?= SITE_URL ?>/actions/live_search.php?q=' + encodeURIComponent(q))
      .then(function(r) { return r.json(); })
      .then(function(data) { spinner.style.display = 'none'; renderResults(data, q); })
      .catch(function() { spinner.style.display = 'none'; });
  }

  function hl(text, q) {
    return text.replace(new RegExp('(' + q.replace(/[.*+?^${}()|[\]\\]/g,'\\$&') + ')', 'gi'),
      '<mark style="background:rgba(135,174,115,.38);color:inherit;border-radius:3px;padding:0 2px">$1</mark>');
  }
  function escHtml(s) { return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

  function renderResults(data, q) {
    if (!data.results || data.results.length === 0) {
      results.innerHTML = '<div style="padding:24px;text-align:center;color:var(--ink-muted)">'
        + '<div style="font-size:1.6rem;margin-bottom:8px">🔍</div>'
        + '<div style="font-weight:600;color:var(--ink);margin-bottom:4px">No results for "' + escHtml(q) + '"</div>'
        + '<div style="font-size:0.82rem">Try different keywords</div></div>';
      results.style.display = 'block'; return;
    }
    var html = '';
    data.results.forEach(function(r) {
      html += '<a href="' + r.url + '" style="display:flex;gap:12px;align-items:center;padding:11px 14px;text-decoration:none;border-bottom:1px solid var(--border);transition:background .12s" '
        + 'onmouseover="this.style.background=\'var(--cream)\'" onmouseout="this.style.background=\'transparent\'">';
      html += '<div style="width:44px;height:34px;border-radius:6px;overflow:hidden;flex-shrink:0;background:var(--pistachio-pale)">';
      html += r.image ? '<img src="' + r.image + '" style="width:100%;height:100%;object-fit:cover">'
        : '<div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;font-size:1.1rem">' + (r.cat_icon||'📄') + '</div>';
      html += '</div><div style="flex:1;min-width:0">';
      html += '<div style="font-size:0.88rem;font-weight:700;color:var(--ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' + hl(r.title, q) + '</div>';
      html += '<div style="font-size:0.73rem;color:var(--ink-muted);margin-top:2px">';
      if (r.cat_name) html += '<span style="color:var(--pistachio-dark)">' + r.cat_icon + ' ' + r.cat_name + '</span> · ';
      html += r.author + ' · ' + r.date + '</div></div>';
      html += '<i class="fa-solid fa-arrow-right" style="color:var(--ink-muted);font-size:0.72rem;flex-shrink:0"></i></a>';
    });
    html += '<a href="search.php?q=' + encodeURIComponent(q) + '" style="display:block;padding:10px 14px;text-align:center;font-size:0.82rem;font-weight:600;color:var(--pistachio-dark);text-decoration:none;background:var(--cream);transition:background .12s" '
      + 'onmouseover="this.style.background=\'var(--pistachio-pale)\'" onmouseout="this.style.background=\'var(--cream)\'">'
      + 'Search all ' + data.total + ' result' + (data.total !== 1 ? 's' : '') + ' for "' + escHtml(q) + '" →</a>';
    results.innerHTML = html;
    results.style.display = 'block';
  }
})();
</script>

<?php require_once 'includes/footer.php'; ?>