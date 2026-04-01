<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if (!isLoggedIn()) { echo json_encode(['count' => 0]); exit; }

$uid = (int)$_SESSION['user_id'];

// Ensure user_comment_seen table exists
$conn->query("CREATE TABLE IF NOT EXISTS user_comment_seen (
    user_id INT PRIMARY KEY,
    seen_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
)");

// Get last seen time for this user
$row = $conn->query("SELECT seen_at FROM user_comment_seen WHERE user_id=$uid")->fetch_assoc();
$last_seen = $row ? $row['seen_at'] : '1970-01-01 00:00:00';

if (isAdmin() || isEditor()) {
    $count = $conn->query("
        SELECT COUNT(*) as c FROM comments cm
        INNER JOIN posts p ON cm.post_id=p.id
        WHERE cm.status='approved' AND cm.created_at > '$last_seen'
    ")->fetch_assoc()['c'];
} else {
    $count = $conn->query("
        SELECT COUNT(*) as c FROM comments cm
        INNER JOIN posts p ON cm.post_id=p.id AND p.author_id=$uid
        WHERE cm.status='approved' AND cm.created_at > '$last_seen'
    ")->fetch_assoc()['c'];
}

echo json_encode(['count' => (int)$count]);
