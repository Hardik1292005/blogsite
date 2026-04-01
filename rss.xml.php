<?php
require_once __DIR__ . '/config/database.php';
header('Content-Type: application/rss+xml; charset=utf-8');
$posts = $conn->query("SELECT p.*, u.name as author_name FROM posts p LEFT JOIN users u ON p.author_id=u.id WHERE p.status='published' ORDER BY p.created_at DESC LIMIT 20");
?>
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
  <channel>
    <title><?= siteName() ?></title>
    <link><?= SITE_URL ?></link>
    <description>A professional blog for sharing knowledge and building brands.</description>
    <language>en-us</language>
    <atom:link href="<?= SITE_URL ?>/rss.xml" rel="self" type="application/rss+xml" />
    <?php while($p = $posts->fetch_assoc()): ?>
    <item>
      <title><?= htmlspecialchars($p['title']) ?></title>
      <link><?= SITE_URL ?>/post.php?slug=<?= $p['slug'] ?></link>
      <description><![CDATA[<?= htmlspecialchars(substr(strip_tags($p['excerpt']??$p['content']),0,300)) ?>...]]></description>
      <author><?= htmlspecialchars($p['author_name']??'Admin') ?></author>
      <pubDate><?= date('r', strtotime($p['created_at'])) ?></pubDate>
      <guid><?= SITE_URL ?>/post.php?slug=<?= $p['slug'] ?></guid>
    </item>
    <?php endwhile; ?>
  </channel>
</rss>