<?php
// sitemap.xml
require_once __DIR__ . '/config/database.php';
header('Content-Type: application/xml; charset=utf-8');

$posts = $conn->query("SELECT slug, updated_at, created_at FROM posts WHERE status='published' ORDER BY updated_at DESC");
$cats  = $conn->query("SELECT slug FROM categories");
?>
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url><loc><?= SITE_URL ?></loc><changefreq>daily</changefreq><priority>1.0</priority></url>
  <url><loc><?= SITE_URL ?>/blog.php</loc><changefreq>daily</changefreq><priority>0.9</priority></url>
  <url><loc><?= SITE_URL ?>/contact.php</loc><changefreq>monthly</changefreq><priority>0.5</priority></url>
  <url><loc><?= SITE_URL ?>/about.php</loc><changefreq>monthly</changefreq><priority>0.5</priority></url>
  <url><loc><?= SITE_URL ?>/privacy-policy.php</loc><changefreq>yearly</changefreq><priority>0.3</priority></url>
  <url><loc><?= SITE_URL ?>/terms-of-use.php</loc><changefreq>yearly</changefreq><priority>0.3</priority></url>
  <url><loc><?= SITE_URL ?>/cookie-policy.php</loc><changefreq>yearly</changefreq><priority>0.3</priority></url>
  <?php while($p = $posts->fetch_assoc()): ?>
  <url>
    <loc><?= SITE_URL ?>/post.php?slug=<?= $p['slug'] ?></loc>
    <lastmod><?= date('Y-m-d', strtotime($p['updated_at']??$p['created_at'])) ?></lastmod>
    <changefreq>weekly</changefreq>
    <priority>0.8</priority>
  </url>
  <?php endwhile; ?>
  <?php while($c = $cats->fetch_assoc()): ?>
  <url>
    <loc><?= SITE_URL ?>/category.php?slug=<?= $c['slug'] ?></loc>
    <changefreq>weekly</changefreq>
    <priority>0.6</priority>
  </url>
  <?php endwhile; ?>
</urlset>