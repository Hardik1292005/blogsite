<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

$q = trim($_GET['q'] ?? '');
if (strlen($q) < 2) { echo json_encode(['results' => [], 'authors' => [], 'total' => 0]); exit; }

$like = '%' . $conn->real_escape_string($q) . '%';

// ── Post results ─────────────────────────────────────────────────────
$rq = $conn->query("
    SELECT p.title, p.slug, p.excerpt, p.featured_image, p.views, p.created_at,
           u.name AS author_name,
           c.name AS cat_name, c.icon AS cat_icon, c.slug AS cat_slug
    FROM posts p
    LEFT JOIN users u ON p.author_id = u.id
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.status = 'published'
      AND p.is_members_only = 0
      AND (p.title LIKE '$like'
           OR p.excerpt LIKE '$like'
           OR u.name LIKE '$like'
           OR u.username LIKE '$like'
           OR c.name LIKE '$like')
    ORDER BY
      (p.title LIKE '$like') DESC,
      p.views DESC
    LIMIT 6
");

$results = [];
if ($rq) {
    while ($r = $rq->fetch_assoc()) {
        $results[] = [
            'title'    => htmlspecialchars($r['title']),
            'slug'     => $r['slug'],
            'excerpt'  => htmlspecialchars(substr(strip_tags($r['excerpt'] ?: ''), 0, 100)),
            'image'    => $r['featured_image'] ? UPLOADS_URL . $r['featured_image'] : null,
            'author'   => $r['author_name'] ?? '',
            'cat_name' => $r['cat_name'] ?? '',
            'cat_icon' => $r['cat_icon'] ?? '',
            'cat_slug' => $r['cat_slug'] ?? '',
            'views'    => (int)$r['views'],
            'date'     => date('M Y', strtotime($r['created_at'])),
            'url'      => SITE_URL . '/post.php?slug=' . urlencode($r['slug']),
        ];
    }
}

// ── Author results ───────────────────────────────────────────────────
$aq = $conn->query("
    SELECT u.id, u.name, u.username, u.bio, u.profile_image, u.role,
           COUNT(p.id) AS post_count
    FROM users u
    LEFT JOIN posts p ON p.author_id = u.id AND p.status = 'published'
    WHERE u.is_blocked = 0
      AND u.role IN ('admin','editor','author')
      AND (u.name LIKE '$like' OR u.username LIKE '$like' OR u.bio LIKE '$like')
    GROUP BY u.id
    ORDER BY
      (u.username LIKE '$like') DESC,
      (u.name LIKE '$like') DESC,
      post_count DESC
    LIMIT 4
");

$authors = [];
if ($aq) {
    while ($a = $aq->fetch_assoc()) {
        $authors[] = [
            'id'       => (int)$a['id'],
            'name'     => htmlspecialchars($a['name']),
            'username' => $a['username'] ? htmlspecialchars($a['username']) : '',
            'bio'      => htmlspecialchars(substr(strip_tags($a['bio'] ?: ''), 0, 80)),
            'image'    => $a['profile_image'] ? UPLOADS_URL . $a['profile_image'] : null,
            'role'     => htmlspecialchars(ucfirst($a['role'])),
            'posts'    => (int)$a['post_count'],
            'url'      => SITE_URL . '/author.php?id=' . (int)$a['id'],
        ];
    }
}

// ── Total post count ─────────────────────────────────────────────────
$total_q = $conn->query("
    SELECT COUNT(*) c FROM posts p
    LEFT JOIN users u ON p.author_id = u.id
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.status='published' AND p.is_members_only=0
      AND (p.title LIKE '$like' OR p.excerpt LIKE '$like'
           OR u.name LIKE '$like' OR u.username LIKE '$like' OR c.name LIKE '$like')
");
$total = $total_q ? (int)$total_q->fetch_assoc()['c'] : 0;

echo json_encode([
    'results' => $results,
    'authors' => $authors,
    'total'   => $total,
    'q'       => htmlspecialchars($q),
]);
