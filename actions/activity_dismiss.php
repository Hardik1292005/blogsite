<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if (!isLoggedIn() || !isAuthor()) { echo json_encode(['ok'=>false]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['ok'=>false]); exit; }

$uid = (int)$_SESSION['user_id'];
$key = trim($_POST['key'] ?? '');
if (!$key) { echo json_encode(['ok'=>false]); exit; }

$conn->query("CREATE TABLE IF NOT EXISTS activity_dismissed (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    item_key VARCHAR(200) NOT NULL,
    dismissed_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_user_item (user_id, item_key)
)");

// FIX: was UTC_TIMESTAMP() — now uses PHP date() which is always IST
$now_ist  = date('Y-m-d H:i:s');
$safe_key = $conn->real_escape_string($key);
$conn->query("INSERT IGNORE INTO activity_dismissed (user_id, item_key, dismissed_at)
    VALUES ($uid, '$safe_key', '$now_ist')");

// Keep only latest 200 dismissed records per user
$conn->query("DELETE FROM activity_dismissed WHERE user_id=$uid AND id NOT IN (
    SELECT id FROM (SELECT id FROM activity_dismissed WHERE user_id=$uid ORDER BY dismissed_at DESC LIMIT 200) t
)");

echo json_encode(['ok' => true]);