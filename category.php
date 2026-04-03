<?php
require_once 'includes/header.php';

$slug = sanitize($conn, $_GET['slug'] ?? '');
$cat = $conn->query("SELECT * FROM categories WHERE slug='$slug'")->fetch_assoc();
if(!$cat) { header('Location: blog.php'); exit; }

$page_title = $cat['name'] . ' Articles';
$per_page = 9;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $per_page;

$total = $conn->query("SELECT COUNT(*) as c FROM posts WHERE status='published' AND category_id={$cat['id']}")->fetch_assoc()['c'];
$total_pages = ceil($total / $per_page);

$posts_q = $conn->query("
  SELECT p.*, u.name as author_name, u.profile_image as author_img
  FROM posts p LEFT JOIN users u ON p.author_id=u.id
  WHERE p.status='published' AND p.category_id={$cat['id']}
  ORDER BY p.created_at DESC LIMIT $per_page OFFSET $offset
");
$posts = [];
while ($r = $posts_q->fetch_assoc()) $posts[] = $r;

$icon = !empty($cat['icon']) ? $cat['icon'] : '📁';
?>

<div style="background:linear-gradient(135deg,var(--pistachio-pale),var(--cream));padding:60px 0;border-bottom:1px solid var(--border)">
  <div class="container">
    <div class="breadcrumb"><a href="<?= SITE_URL ?>">Home</a><span class="breadcrumb-sep">/</span><a href="blog.php">Blog</a><span class="breadcrumb-sep">/</span><span><?= htmlspecialchars($cat['name']) ?></span></div>
    <div style="font-size:3.5rem;margin-bottom:16px"><?= $icon ?></div>
    <h1 style="font-size:2.5rem;margin-bottom:12px"><?= htmlspecialchars($cat['name']) ?></h1>
    <?php if($cat['description']): ?><p style="color:var(--ink-muted);font-size:1.05rem;max-width:500px"><?= htmlspecialchars($cat['description']) ?></p><?php endif; ?>
    <div style="margin-top:16px"><span class="badge badge-green"><?= number_format($total) ?> Article<?= $total!==1?'s':'' ?></span></div>
  </div>
</div>

<section class="section">
  <div class="container">
    <?php if(!empty($posts)): ?>
    <div class="posts-grid">
      <?php foreach($posts as $p): ?>
      <article class="post-card animate-fade-up">
        <div class="post-card-image">
          <?php if($p['featured_image']): ?><img src="<?= UPLOADS_URL . $p['featured_image'] ?>" alt="" loading="lazy"/>
          <?php else: ?><div class="post-card-image-placeholder"><?= $icon ?></div><?php endif; ?>
        </div>
        <div class="post-card-body">
          <div class="post-card-meta"><span class="post-card-cat"><?= htmlspecialchars($cat['name']) ?></span><span><?= readingTime($p['content']) ?></span></div>
          <h3 class="post-card-title"><a href="post.php?slug=<?= $p['slug'] ?>"><?= htmlspecialchars($p['title']) ?></a></h3>
          <p class="post-card-excerpt"><?= htmlspecialchars(substr(strip_tags($p['excerpt']??$p['content']),0,120)) ?>...</p>
          <div class="post-card-footer">
            <div class="post-card-author">
              <div class="author-avatar-sm" style="overflow:hidden;flex-shrink:0">
                <?php if (!empty($p['author_img'])): ?>
                  <img src="<?= UPLOADS_URL . htmlspecialchars($p['author_img']) ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block" alt="" />
                <?php else: ?>
                  <?= strtoupper(substr($p['author_name'] ?? 'A', 0, 1)) ?>
                <?php endif; ?>
              </div>
              <span><?= htmlspecialchars($p['author_name'] ?? 'Admin') ?></span>
              <span>·</span>
              <span><?= timeAgo($p['created_at']) ?></span>
            </div>
            <span style="font-size:0.82rem;color:var(--ink-faint)">👁 <?= number_format($p['views']) ?></span>
          </div>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <?php if($total_pages > 1): ?>
    <nav class="pagination">
      <?php if($page>1): ?><a href="?slug=<?= $slug ?>&page=<?= $page-1 ?>" class="page-link">‹</a><?php endif; ?>
      <?php for($i=max(1,$page-2);$i<=min($total_pages,$page+2);$i++): ?>
      <a href="?slug=<?= $slug ?>&page=<?= $i ?>" class="page-link <?= $i===$page?'active':'' ?>"><?= $i ?></a>
      <?php endfor; ?>
      <?php if($page<$total_pages): ?><a href="?slug=<?= $slug ?>&page=<?= $page+1 ?>" class="page-link">›</a><?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php else: ?>
    <div class="empty-state"><div class="empty-state-icon"><?= $icon ?></div><h3>No posts in this category yet</h3><p>Check back soon!</p><a href="blog.php" class="btn btn-primary mt-4">Browse All Posts</a></div>
    <?php endif; ?>
  </div>
</section>

<?php require_once 'includes/footer.php'; ?>