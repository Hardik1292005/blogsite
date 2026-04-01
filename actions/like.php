<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if (!isLoggedIn()) {
    echo json_encode(['success' => false, 'login' => true]);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false]);
    exit;
}

$post_id = (int)($_POST['post_id'] ?? 0);
$user_id = (int)$_SESSION['user_id'];
if (!$post_id) { echo json_encode(['success' => false]); exit; }

// Add liked_at column if not exists (runs once, safe to repeat)
$conn->query("ALTER TABLE post_likes ADD COLUMN IF NOT EXISTS liked_at DATETIME DEFAULT NULL");

$exists = $conn->query("SELECT 1 FROM post_likes WHERE user_id=$user_id AND post_id=$post_id")->num_rows;
if ($exists) {
    $conn->query("DELETE FROM post_likes WHERE user_id=$user_id AND post_id=$post_id");
    $conn->query("UPDATE posts SET likes=GREATEST(likes-1,0) WHERE id=$post_id");
    $liked = false;
} else {
    $conn->query("INSERT IGNORE INTO post_likes (user_id, post_id, liked_at) VALUES ($user_id, $post_id, NOW())");
    $conn->query("UPDATE posts SET likes=likes+1 WHERE id=$post_id");
    $liked = true;

    // Notify post author
    require_once __DIR__ . '/../includes/notify.php';
    $post_row = $conn->query("SELECT author_id, title, slug FROM posts WHERE id=$post_id")->fetch_assoc();
    $liker    = $conn->query("SELECT name FROM users WHERE id=$user_id")->fetch_assoc();
    if ($post_row && $post_row['author_id'] != $user_id) {
        $pt   = mb_substr($post_row['title'], 0, 50);
        $name = $liker['name'] ?? 'Someone';
        notify($conn, $post_row['author_id'], 'new_like',
            '❤️ New Like',
            $conn->real_escape_string($name) . ' liked your post "' . $conn->real_escape_string($pt) . '"',
            SITE_URL . '/post.php?slug=' . urlencode($post_row['slug'])
        );
    }
}
$likes = $conn->query("SELECT likes FROM posts WHERE id=$post_id")->fetch_assoc()['likes'];
echo json_encode(['success' => true, 'liked' => $liked, 'likes' => (int)$likes]);