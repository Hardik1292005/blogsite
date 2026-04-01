<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');
if (!isLoggedIn()) { echo json_encode(['ok'=>false]); exit; }
$uid = (int)$_SESSION['user_id'];

if (!empty($_POST['notif_id'])) {
    // Mark single notification as read
    $id = (int)$_POST['notif_id'];
    $conn->query("UPDATE user_notifications SET is_read=1 WHERE id=$id AND user_id=$uid");
} else {
    // Mark ALL as read
    $conn->query("UPDATE user_notifications SET is_read=1 WHERE user_id=$uid AND is_read=0");
    // Also update admin bell seen_at for staff
    if (isAuthor()) {
        $conn->query("CREATE TABLE IF NOT EXISTS admin_notif_seen (
            user_id INT PRIMARY KEY,
            seen_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
        )");
        $conn->query("INSERT INTO admin_notif_seen (user_id, seen_at) VALUES ($uid, NOW())
            ON DUPLICATE KEY UPDATE seen_at = NOW()");
    }
}
echo json_encode(['ok'=>true]);