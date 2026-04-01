<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');
if (!isLoggedIn()) { echo json_encode(['ok'=>false]); exit; }
$uid = (int)$_SESSION['user_id'];
$nid = (int)($_POST['id'] ?? 0);
if ($nid) {
    // Only delete own notifications
    $conn->query("DELETE FROM user_notifications WHERE id=$nid AND user_id=$uid");
    echo json_encode(['ok' => $conn->affected_rows > 0]);
} else {
    echo json_encode(['ok'=>false]);
}
