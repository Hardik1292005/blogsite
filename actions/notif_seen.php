<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if (!isLoggedIn()) { echo json_encode(['ok' => false]); exit; }

$uid = (int)$_SESSION['user_id'];

$conn->query("CREATE TABLE IF NOT EXISTS user_comment_seen (
    user_id INT PRIMARY KEY,
    seen_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
)");

$conn->query("INSERT INTO user_comment_seen (user_id, seen_at) VALUES ($uid, UTC_TIMESTAMP())
              ON DUPLICATE KEY UPDATE seen_at = UTC_TIMESTAMP()");

echo json_encode(['ok' => true]);
