<?php
http_response_code(404);
require_once __DIR__ . '/config/database.php';
$page_title = 'Page Not Found';
require_once 'includes/header.php';
?>

<section style="min-height:70vh;display:flex;align-items:center;justify-content:center;text-align:center;padding:80px 24px">
  <div class="container-sm">
    <div style="font-size:6rem;margin-bottom:24px;line-height:1">🔍</div>
    <div style="font-family:var(--font-display);font-size:7rem;font-weight:700;color:var(--pistachio-light);line-height:1;margin-bottom:8px">404</div>
    <h1 style="font-size:2rem;margin-bottom:16px">Page Not Found</h1>
    <p style="color:var(--ink-muted);font-size:1.05rem;max-width:440px;margin:0 auto 40px;line-height:1.8">
      Oops! The page you're looking for doesn't exist or may have been moved.
      Let's get you back on track.
    </p>
    <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
      <a href="<?= SITE_URL ?>" class="btn btn-primary btn-lg"><i class="fa-solid fa-house"></i> Go Home</a>
      <a href="<?= SITE_URL ?>/blog.php" class="btn btn-outline btn-lg"><i class="fa-solid fa-book-open"></i> Browse Articles</a>
    </div>

    <!-- Quick links -->
    <div style="margin-top:60px;padding-top:40px;border-top:1px solid var(--border)">
      <p style="font-size:0.85rem;color:var(--ink-faint);margin-bottom:20px">Or try one of these popular sections:</p>
      <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
        <?php
        $pop = $conn->query("SELECT title, slug FROM posts WHERE status='published' ORDER BY views DESC LIMIT 4");
        while ($p = $pop->fetch_assoc()):
        ?>
        <a href="<?= SITE_URL ?>/post.php?slug=<?= $p['slug'] ?>" class="btn btn-ghost btn-sm">
          <?= htmlspecialchars(substr($p['title'], 0, 32)) ?>…
        </a>
        <?php endwhile; ?>
      </div>
    </div>

    <!-- Search -->
    <form action="<?= SITE_URL ?>/search.php" method="GET" style="max-width:400px;margin:32px auto 0;display:flex;gap:10px">
      <input type="text" name="q" class="form-input" placeholder="Search for something..." />
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i></button>
    </form>
  </div>
</section>

<?php require_once 'includes/footer.php'; ?>
