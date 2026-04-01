<?php
require_once 'includes/header.php';
$page_title = 'RSS Feed';
$meta_desc  = 'Subscribe to ' . siteName() . ' RSS feed to get the latest articles delivered to your feed reader.';

$posts = $conn->query("SELECT p.*, u.name as author_name, c.name as cat_name, c.slug as cat_slug, c.icon as cat_icon
    FROM posts p 
    LEFT JOIN users u ON p.author_id = u.id 
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.status='published' 
    ORDER BY p.created_at DESC LIMIT 20");

$all_posts = [];
while ($r = $posts->fetch_assoc()) $all_posts[] = $r;
?>

<div style="background:var(--white);padding:70px 0 50px;border-bottom:1px solid var(--border)">
  <div class="container-sm" style="text-align:center">
    <div style="font-size:3rem;margin-bottom:16px">📡</div>
    <h1 style="font-size:2.8rem;margin-bottom:16px">RSS Feed</h1>
    <p style="color:var(--ink-muted);line-height:1.8;max-width:520px;margin:0 auto 24px">
      Subscribe to stay updated with the latest articles from <?= siteName() ?>. Copy the feed URL into your favourite RSS reader.
    </p>
    <!-- Feed URL copy box -->
    <div style="display:inline-flex;align-items:center;gap:0;background:var(--cream);border:1.5px solid var(--border-dark);border-radius:10px;overflow:hidden;max-width:480px;width:100%">
      <input type="text" id="rssUrl" value="<?= SITE_URL ?>/rss.xml" readonly
             style="flex:1;border:none;background:transparent;padding:12px 16px;font-size:0.88rem;color:var(--ink);outline:none;min-width:0" />
      <button onclick="copyRss()" id="copyBtn"
              style="background:var(--pistachio-dark);color:white;border:none;padding:12px 18px;cursor:pointer;font-size:0.85rem;font-weight:600;white-space:nowrap;transition:background 0.2s"
              onmouseover="this.style.background='var(--ink)'" onmouseout="this.style.background='var(--pistachio-dark)'">
        <i class="fas fa-copy" style="margin-right:6px"></i>Copy
      </button>
    </div>
    <div id="copiedMsg" style="display:none;color:var(--pistachio-dark);font-size:0.85rem;margin-top:8px;font-weight:600">
      ✅ Copied to clipboard!
    </div>

    <!-- Popular readers -->
    <div style="margin-top:28px;display:flex;justify-content:center;flex-wrap:wrap;gap:10px">
      <?php
      $readers = [
        ['Feedly',       'https://feedly.com/i/subscription/feed/' . urlencode(SITE_URL . '/rss.xml'),       '🟢'],
        ['Inoreader',    'https://www.inoreader.com/feed/' . urlencode(SITE_URL . '/rss.xml'),               '🔵'],
        ['NewsBlur',     'https://newsblur.com/?url=' . urlencode(SITE_URL . '/rss.xml'),                    '🟡'],
        ['The Old Reader','https://theoldreader.com/feeds/subscribe?url=' . urlencode(SITE_URL . '/rss.xml'),'🔴'],
      ];
      foreach ($readers as $r): ?>
      <a href="<?= $r[1] ?>" target="_blank" rel="noopener"
         style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;background:var(--white);border:1.5px solid var(--border-dark);border-radius:8px;text-decoration:none;color:var(--ink);font-size:0.85rem;font-weight:500;transition:border-color 0.2s"
         onmouseover="this.style.borderColor='var(--pistachio-dark)'" onmouseout="this.style.borderColor='var(--border-dark)'">
        <span><?= $r[0] ?></span>
        <i class="fas fa-external-link-alt" style="font-size:0.7rem;color:var(--ink-muted)"></i>
      </a>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<section class="section">
  <div class="container-sm" style="max-width:820px">

    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:24px">
      <h2 style="font-size:1.4rem;margin:0">Latest <?= count($all_posts) ?> Articles</h2>
      <a href="<?= SITE_URL ?>/rss.xml" target="_blank"
         style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;background:var(--cream);border:1.5px solid var(--border-dark);border-radius:8px;text-decoration:none;color:var(--ink-muted);font-size:0.82rem">
        <i class="fas fa-rss" style="color:#f26522"></i> Raw XML Feed
      </a>
    </div>

    <div style="display:flex;flex-direction:column;gap:0;border:1px solid var(--border);border-radius:12px;overflow:hidden;background:var(--white)">
      <?php if (empty($all_posts)): ?>
      <div style="padding:48px;text-align:center;color:var(--ink-muted)">
        <div style="font-size:2.5rem;margin-bottom:12px">📭</div>
        <p>No published posts yet.</p>
      </div>
      <?php else: ?>
      <?php foreach ($all_posts as $i => $p): ?>
      <a href="<?= SITE_URL ?>/post.php?slug=<?= urlencode($p['slug']) ?>"
         style="display:flex;gap:16px;padding:20px 24px;text-decoration:none;color:var(--ink);<?= $i > 0 ? 'border-top:1px solid var(--border)' : '' ?>;transition:background 0.15s"
         onmouseover="this.style.background='var(--cream)'" onmouseout="this.style.background='transparent'">

        <!-- Date badge -->
        <div style="flex-shrink:0;width:44px;text-align:center;padding-top:2px">
          <div style="font-size:1.1rem;font-weight:800;color:var(--pistachio-dark);line-height:1"><?= date('d', strtotime($p['created_at'])) ?></div>
          <div style="font-size:0.68rem;text-transform:uppercase;color:var(--ink-muted);letter-spacing:0.05em"><?= date('M', strtotime($p['created_at'])) ?></div>
          <div style="font-size:0.68rem;color:var(--ink-muted)"><?= date('Y', strtotime($p['created_at'])) ?></div>
        </div>

        <!-- Content -->
        <div style="flex:1;min-width:0">
          <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;flex-wrap:wrap">
            <?php if ($p['cat_name']): ?>
            <span style="font-size:0.75rem;font-weight:600;color:var(--pistachio-dark);background:var(--pistachio-light);padding:2px 10px;border-radius:20px">
              <?= htmlspecialchars($p['cat_icon'] ?? '📁') ?> <?= htmlspecialchars($p['cat_name']) ?>
            </span>
            <?php endif; ?>
            <span style="font-size:0.75rem;color:var(--ink-muted)">by <?= htmlspecialchars($p['author_name'] ?? 'Admin') ?></span>
          </div>
          <h3 style="font-size:1rem;font-weight:700;margin:0 0 6px;line-height:1.4"><?= htmlspecialchars($p['title']) ?></h3>
          <p style="font-size:0.85rem;color:var(--ink-muted);margin:0;line-height:1.6;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden">
            <?= htmlspecialchars(substr(strip_tags($p['excerpt'] ?? $p['content'] ?? ''), 0, 160)) ?>...
          </p>
        </div>

        <i class="fas fa-arrow-right" style="flex-shrink:0;color:var(--ink-muted);font-size:0.75rem;margin-top:4px;opacity:0.4;align-self:center"></i>
      </a>
      <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div style="text-align:center;margin-top:32px">
      <a href="<?= SITE_URL ?>/blog.php" class="btn btn-primary">View All Articles</a>
    </div>

  </div>
</section>

<script>
function copyRss() {
  const input = document.getElementById('rssUrl');
  input.select();
  input.setSelectionRange(0, 99999);
  navigator.clipboard.writeText(input.value).then(() => {
    const msg = document.getElementById('copiedMsg');
    const btn = document.getElementById('copyBtn');
    msg.style.display = 'block';
    btn.innerHTML = '<i class="fas fa-check" style="margin-right:6px"></i>Copied!';
    setTimeout(() => {
      msg.style.display = 'none';
      btn.innerHTML = '<i class="fas fa-copy" style="margin-right:6px"></i>Copy';
    }, 2500);
  });
}
</script>

<?php require_once 'includes/footer.php'; ?>