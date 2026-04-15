<?php
ob_start();
require_once __DIR__ . '/../config/database.php';
ob_end_clean();

header('Content-Type: application/json');

set_error_handler(function($errno, $errstr) {
    if ($errno & (E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING | E_USER_NOTICE)) {
        return true;
    }
    return false;
});

if (!isLoggedIn()) { echo json_encode(['count' => 0, 'items' => []]); exit; }

$uid   = (int)$_SESSION['user_id'];
$role  = $_SESSION['role'] ?? 'subscriber';
$base  = SITE_URL;
$is_staff = in_array($role, ['admin', 'editor', 'author']);

$conn->query("ALTER TABLE user_notifications ADD COLUMN IF NOT EXISTS link VARCHAR(500) DEFAULT NULL");

$unread = (int)$conn->query("SELECT COUNT(*) c FROM user_notifications WHERE user_id=$uid AND is_read=0")->fetch_assoc()['c'];
if (!empty($_GET['count_only'])) { echo json_encode(['count' => $unread]); exit; }

function notifTimeAgo($dt) {
    $stored = strtotime($dt);
    if ($stored === false) return '';
    $s = max(0, time() - $stored);
    if ($s < 60)     return 'just now';
    if ($s < 3600)   return floor($s / 60)   . ' min ago';
    if ($s < 86400)  return floor($s / 3600)  . ' hr ago';
    if ($s < 604800) return floor($s / 86400) . ' days ago';
    return date('d M', $stored);
}

$icons = [
    'role_promoted'         => '🎉',
    'role_rejected'         => '❌',
    'role_demoted'          => '⚠️',
    'membership_approved'   => '⭐',
    'membership_cancelled'  => '🚫',
    'membership_request'    => '💳',
    'new_payment'           => '💰',
    'new_follower'          => '👤',
    'new_comment'           => '💬',
    'comment_reply'         => '↩️',
    'post_liked'            => '❤️',
    // New types
    'new_like'              => '❤️',
    'new_user'              => '👤',
    'new_newsletter'        => '📧',
    'new_message'           => '✉️',
    'new_application'       => '✦',
    'new_membership'        => '⭐',
];

$r = $conn->query("
    SELECT id, type, title, message, is_read, created_at, link,
           UNIX_TIMESTAMP(created_at) AS ut
    FROM user_notifications
    WHERE user_id = $uid AND is_read = 0
    ORDER BY id DESC LIMIT 15
");

$items = [];
if ($r) {
    while ($row = $r->fetch_assoc()) {
        $type = $row['type'];

        // Staff → admin activity page | Subscribers → /notifications.php
        $link = $is_staff
            ? $base . '/admin/activity.php'
            : $base . '/notifications.php';

        $items[] = [
            'id'      => (int)$row['id'],
            'type'    => $type,
            'icon'    => $icons[$type] ?? '📢',
            'title'   => htmlspecialchars($row['title']),
            'message' => htmlspecialchars(trim(preg_replace('/\|uid:\d+$/', '', $row['message']))),
            'is_read' => (bool)$row['is_read'],
            'time_ago'=> notifTimeAgo($row['created_at']),
            'link'    => $link,
        ];
    }
}

// Deduplicate: keep only the newest item per type+message combo
$seen_keys = [];
$deduped = [];
foreach ($items as $it) {
    $key = $it['type'] . '|' . $it['message'];
    if (isset($seen_keys[$key])) continue;
    $seen_keys[$key] = true;
    $deduped[] = $it;
}
$items = $deduped;

echo json_encode(['count' => $unread, 'items' => $items]);