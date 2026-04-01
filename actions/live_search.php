<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

$q = trim($_GET['q'] ?? '');
if (strlen($q) < 2) { echo json_encode(['results' => [], 'total' => 0]); exit; }

$like = '%' . $conn->real_escape_string($q) . '%';

$rq = $conn->query("
    SELECT p.title, p.slug, p.excerpt, p.featured_image, p.views, p.created_at,
           u.name AS author_name,
           c.name AS cat_name, c.icon AS cat_icon, c.slug AS cat_slug
    FROM posts p
    LEFT JOIN users u ON p.author_id = u.id
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.status = 'published'
      AND p.is_members_only = 0
      AND (p.title LIKE '$like' OR p.excerpt LIKE '$like' OR u.name LIKE '$like' OR c.name LIKE '$like')
    ORDER BY
      (p.title LIKE '$like') DESC,
      p.views DESC
    LIMIT 8
");

$results = [];
if ($rq) {
    while ($r = $rq->fetch_assoc()) {
        // Highlight matched term in title
        $title = htmlspecialchars($r['title']);
        $excerpt = htmlspecialchars(substr(strip_tags($r['excerpt'] ?: ''), 0, 100));

        $results[] = [
            'title'       => $title,
            'slug'        => $r['slug'],
            'excerpt'     => $excerpt,
            'image'       => $r['featured_image'] ? UPLOADS_URL . $r['featured_image'] : null,
            'author'      => $r['author_name'] ?? '',
            'cat_name'    => $r['cat_name'] ?? '',
            'cat_icon'    => $r['cat_icon'] ?? '',
            'cat_slug'    => $r['cat_slug'] ?? '',
            'views'       => (int)$r['views'],
            'date'        => date('M Y', strtotime($r['created_at'])),
            'url'         => SITE_URL . '/post.php?slug=' . urlencode($r['slug']),
        ];
    }
}

$total_q = $conn->query("
    SELECT COUNT(*) c FROM posts p
    LEFT JOIN users u ON p.author_id = u.id
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.status='published' AND p.is_members_only=0
      AND (p.title LIKE '$like' OR p.excerpt LIKE '$like' OR u.name LIKE '$like' OR c.name LIKE '$like')
");
$total = $total_q ? (int)$total_q->fetch_assoc()['c'] : 0;

echo json_encode(['results' => $results, 'total' => $total, 'q' => htmlspecialchars($q)]);
