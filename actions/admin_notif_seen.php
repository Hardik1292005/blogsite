<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');
if (!isLoggedIn() || !isAuthor()) { echo json_encode(['ok'=>false]); exit; }
$uid = (int)$_SESSION['user_id'];

// Simple table — only seen_at DATETIME, MySQL 5.7 compatible
$conn->query("CREATE TABLE IF NOT EXISTS admin_notif_seen (
    user_id INT PRIMARY KEY,
    seen_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
)");

// Update seen_at to MySQL's NOW() — single source of truth
$conn->query("INSERT INTO admin_notif_seen (user_id, seen_at) VALUES ($uid, NOW())
    ON DUPLICATE KEY UPDATE seen_at = NOW()");

// Mark ALL user_notifications as read — syncs public bell
$conn->query("UPDATE user_notifications SET is_read=1 WHERE user_id=$uid AND is_read=0");

echo json_encode(['ok'=>true]);