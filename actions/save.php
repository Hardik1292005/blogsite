<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if (!isLoggedIn()) { echo json_encode(['success'=>false,'login'=>true]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['success'=>false]); exit; }

$post_id = (int)($_POST['post_id'] ?? 0);
$user_id = (int)$_SESSION['user_id'];
if (!$post_id) { echo json_encode(['success'=>false]); exit; }

$exists = $conn->query("SELECT 1 FROM saved_posts WHERE user_id=$user_id AND post_id=$post_id")->num_rows;
if ($exists) {
    $conn->query("DELETE FROM saved_posts WHERE user_id=$user_id AND post_id=$post_id");
    echo json_encode(['success'=>true,'saved'=>false]);
} else {
    $conn->query("INSERT IGNORE INTO saved_posts (user_id,post_id) VALUES ($user_id,$post_id)");
    echo json_encode(['success'=>true,'saved'=>true]);
}
