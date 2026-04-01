<?php
/**
 * Payment Status Poll — called by checkout page every 5s
 * Returns JSON: { status, message, redirect? }
 */
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json');

if (!isLoggedIn()) {
    echo json_encode(['status' => 'error', 'message' => 'Not logged in']);
    exit;
}

$uid       = (int)$_SESSION['user_id'];
$author_id = (int)($_GET['author'] ?? 0);

if (!$author_id) {
    echo json_encode(['status' => 'error', 'message' => 'Missing author']);
    exit;
}

$sub = $conn->query("
    SELECT status, expires_at FROM membership_subscriptions
    WHERE subscriber_id = $uid AND author_id = $author_id
    LIMIT 1
")->fetch_assoc();

if (!$sub) {
    echo json_encode(['status' => 'none']);
    exit;
}

echo json_encode([
    'status'     => $sub['status'],
    'expires_at' => $sub['expires_at'],
    'redirect'   => $sub['status'] === 'active'
        ? SITE_URL . '/author.php?id=' . $author_id . '&membership=activated'
        : null,
]);
