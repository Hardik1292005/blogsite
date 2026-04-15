<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');
if (!isLoggedIn()) { echo json_encode(['ok'=>false]); exit; }
$uid = (int)$_SESSION['user_id'];

$conn->query("CREATE TABLE IF NOT EXISTS user_comment_seen (
    user_id INT PRIMARY KEY,
    seen_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
)");

// FIX: was UTC_TIMESTAMP() — now uses PHP date() which is always IST.
// UTC_TIMESTAMP() stores UTC which is 5h30m behind IST, causing badge
// to re-appear for 5.5 hours after the user has already seen notifications.
$now_ist = date('Y-m-d H:i:s');
$conn->query("INSERT INTO user_comment_seen (user_id, seen_at) VALUES ($uid, '$now_ist')
              ON DUPLICATE KEY UPDATE seen_at = '$now_ist'");

echo json_encode(['ok' => true]);
