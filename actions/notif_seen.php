<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');
if (!isLoggedIn() || !isAuthor()) { echo json_encode(['ok'=>false]); exit; }
$uid = (int)$_SESSION['user_id'];

$conn->query("CREATE TABLE IF NOT EXISTS admin_notif_seen (
    user_id INT PRIMARY KEY,
    seen_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
)");

// FIX: was NOW() — if MySQL session tz is UTC, NOW() stores UTC.
// PHP date() is always Asia/Kolkata (set in database.php).
$now_ist = date('Y-m-d H:i:s');
$conn->query("INSERT INTO admin_notif_seen (user_id, seen_at) VALUES ($uid, '$now_ist')
    ON DUPLICATE KEY UPDATE seen_at = '$now_ist'");

// Mark ALL user_notifications as read — syncs the public bell count
$conn->query("UPDATE user_notifications SET is_read=1 WHERE user_id=$uid AND is_read=0");

echo json_encode(['ok'=>true]);