<?php
// Always buffer ALL output — guarantees valid JSON no matter what PHP outputs
ob_start();
require_once __DIR__ . '/../config/database.php';
ob_end_clean(); // discard anything output during config load

header('Content-Type: application/json');

// Global error handler — convert any PHP error into a JSON error response
set_error_handler(function($errno, $errstr) {
    // Only intercept non-fatal errors (warnings, notices)
    if ($errno & (E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING | E_USER_NOTICE)) {
        return true; // suppress — don't output anything
    }
    return false;
});

if (!isLoggedIn() || !isAuthor()) {
    echo json_encode(['count' => 0, 'items' => []]);
    exit;
}

$uid = (int)$_SESSION['user_id'];

// ── Ensure tables exist ───────────────────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS admin_notif_seen (
    user_id INT PRIMARY KEY,
    seen_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
)");

// ── Helpers ───────────────────────────────────────────────────────────────────
function safeCount($conn, $sql) {
    $r = $conn->query($sql);
    if (!$r || $r === true) return 0;
    $row = $r->fetch_assoc();
    return $row ? (int)$row['c'] : 0;
}
function safeRows($conn, $sql) {
    $r = $conn->query($sql);
    if (!$r || $r === true) return [];
    $rows = [];
    while ($row = $r->fetch_assoc()) $rows[] = $row;
    return $rows;
}

// ── Get MySQL NOW() unix — single source of truth for all time math ───────────
global $_GLOBALS_MYSQL_UNIXNOW;
$now_unix = $_GLOBALS_MYSQL_UNIXNOW
          ?: (int)$conn->query("SELECT UNIX_TIMESTAMP() ut")->fetch_assoc()['ut'];

// ── Get last-seen unix timestamp for this user ────────────────────────────────
$seen_row  = $conn->query("SELECT UNIX_TIMESTAMP(seen_at) AS su FROM admin_notif_seen WHERE user_id=$uid");
$seen_data = ($seen_row && $seen_row !== true) ? $seen_row->fetch_assoc() : null;

if (!$seen_data || (int)$seen_data['su'] <= 0) {
    // First time — init seen_at to NOW() so old history never floods in
    $conn->query("INSERT INTO admin_notif_seen (user_id, seen_at) VALUES ($uid, NOW())
        ON DUPLICATE KEY UPDATE seen_at = NOW()");
    $seen_unix = $now_unix;
} else {
    $seen_unix = (int)$seen_data['su'];
}

// Escape for use in SQL string comparisons
$seen_safe = $conn->real_escape_string(date('Y-m-d H:i:s', $seen_unix));

// ── Human-readable time ago ───────────────────────────────────────────────────
function unixAgo($dt, $unused = 0) {
    $stored = strtotime($dt);
    if ($stored === false) return '';
    $s = max(0, time() - $stored);
    if ($s < 60)    return 'just now';
    if ($s < 3600)  return floor($s/60)   . ' min ago';
    if ($s < 86400) return floor($s/3600)  . ' hr ago';
    $d = floor($s/86400);
    if ($d === 1)   return 'yesterday';
    if ($d < 7)     return $d . ' days ago';
    if ($d < 30)    return floor($d/7) . ' weeks ago';
    return floor($d/30) . ' months ago';
}

// =============================================================================
// COUNT-ONLY MODE
// =============================================================================
if (!empty($_GET['count_only'])) {
    $count = 0;

    if (isAdmin() || isEditor()) {
        $count += safeCount($conn, "SELECT COUNT(*) c FROM comments cm
            INNER JOIN posts p ON cm.post_id=p.id
            WHERE cm.status='approved'
            AND UNIX_TIMESTAMP(cm.created_at) > $seen_unix");
        $count += safeCount($conn, "SELECT COUNT(*) c FROM post_likes
            WHERE liked_at IS NOT NULL
            AND UNIX_TIMESTAMP(liked_at) > $seen_unix");
        if (isAdmin()) {
            $count += safeCount($conn, "SELECT COUNT(*) c FROM contact_messages
                WHERE UNIX_TIMESTAMP(created_at) > $seen_unix");
            $count += safeCount($conn, "SELECT COUNT(*) c FROM creator_applications
                WHERE UNIX_TIMESTAMP(applied_at) > $seen_unix");
            $count += safeCount($conn, "SELECT COUNT(*) c FROM users
                WHERE role='subscriber' AND UNIX_TIMESTAMP(created_at) > $seen_unix");
        }
    } else {
        $count += safeCount($conn, "SELECT COUNT(*) c FROM comments cm
            INNER JOIN posts p ON cm.post_id=p.id AND p.author_id=$uid
            WHERE cm.status='approved'
            AND UNIX_TIMESTAMP(cm.created_at) > $seen_unix");
        $count += safeCount($conn, "SELECT COUNT(*) c FROM post_likes pl
            INNER JOIN posts p ON pl.post_id=p.id AND p.author_id=$uid
            WHERE pl.liked_at IS NOT NULL
            AND UNIX_TIMESTAMP(pl.liked_at) > $seen_unix");
    }
    // All roles: unread user_notifications
    $count += safeCount($conn, "SELECT COUNT(*) c FROM user_notifications
        WHERE user_id=$uid AND is_read=0");

    echo json_encode(['count' => $count]);
    exit;
}

// =============================================================================
// FULL ITEMS MODE
// =============================================================================
$items = [];

if (isAdmin() || isEditor()) {

    foreach (safeRows($conn, "
        SELECT cm.created_at, p.title AS pt, p.slug,
               COALESCE(u.name, cm.guest_name,'Guest') AS who,
               UNIX_TIMESTAMP(cm.created_at) AS ut
        FROM comments cm
        INNER JOIN posts p ON cm.post_id=p.id
        LEFT  JOIN users u ON cm.user_id=u.id
        WHERE cm.status='approved'
        AND UNIX_TIMESTAMP(cm.created_at) > $seen_unix
        ORDER BY cm.created_at DESC LIMIT 6
    ") as $row) {
        $items[] = ['type'=>'comment','icon'=>'💬','color'=>'#6366f1',
            'title'=>'New comment on "'.htmlspecialchars(mb_substr($row['pt'],0,38)).'"',
            'msg'=>htmlspecialchars($row['who']).' left a comment',
            'link'=>SITE_URL.'/admin/activity.php',
            'time'=>$row['created_at'],'ut'=>(int)$row['ut']];
    }

    foreach (safeRows($conn, "
        SELECT pl.liked_at, p.title AS pt, p.slug,
               COALESCE(u.name,'Someone') AS who,
               (SELECT COUNT(*) FROM post_likes WHERE post_id=p.id) AS tot,
               UNIX_TIMESTAMP(pl.liked_at) AS ut
        FROM post_likes pl
        INNER JOIN posts p ON pl.post_id=p.id
        LEFT  JOIN users u ON pl.user_id=u.id
        WHERE pl.liked_at IS NOT NULL
        AND UNIX_TIMESTAMP(pl.liked_at) > $seen_unix
        ORDER BY pl.liked_at DESC LIMIT 6
    ") as $row) {
        $items[] = ['type'=>'like','icon'=>'❤️','color'=>'#e74c3c',
            'title'=>'"'.htmlspecialchars(mb_substr($row['pt'],0,38)).'" got a like',
            'msg'=>htmlspecialchars($row['who']).' liked · '.$row['tot'].' total',
            'link'=>SITE_URL.'/admin/activity.php',
            'time'=>$row['liked_at'],'ut'=>(int)$row['ut']];
    }

    if (isAdmin()) {
        foreach (safeRows($conn, "
            SELECT name, subject, created_at, UNIX_TIMESTAMP(created_at) AS ut
            FROM contact_messages
            WHERE UNIX_TIMESTAMP(created_at) > $seen_unix
            ORDER BY created_at DESC LIMIT 5
        ") as $row) {
            $items[] = ['type'=>'message','icon'=>'✉️','color'=>'#0891b2',
                'title'=>'New message: "'.htmlspecialchars(mb_substr($row['subject']??'No subject',0,38)).'"',
                'msg'=>'From '.htmlspecialchars($row['name']),
                'link'=>SITE_URL.'/admin/activity.php',
                'time'=>$row['created_at'],'ut'=>(int)$row['ut']];
        }
        foreach (safeRows($conn, "
            SELECT ca.applied_at, u.name, UNIX_TIMESTAMP(ca.applied_at) AS ut
            FROM creator_applications ca
            INNER JOIN users u ON ca.user_id=u.id
            WHERE UNIX_TIMESTAMP(ca.applied_at) > $seen_unix
            ORDER BY ca.applied_at DESC LIMIT 5
        ") as $row) {
            $items[] = ['type'=>'application','icon'=>'✦','color'=>'#d97706',
                'title'=>'New creator application',
                'msg'=>htmlspecialchars($row['name']).' applied to become a creator',
                'link'=>SITE_URL.'/admin/activity.php',
                'time'=>$row['applied_at'],'ut'=>(int)$row['ut']];
        }
        foreach (safeRows($conn, "
            SELECT name, created_at, UNIX_TIMESTAMP(created_at) AS ut
            FROM users WHERE role='subscriber'
            AND UNIX_TIMESTAMP(created_at) > $seen_unix
            ORDER BY created_at DESC LIMIT 4
        ") as $row) {
            $items[] = ['type'=>'user','icon'=>'👤','color'=>'#7c3aed',
                'title'=>'New user registered',
                'msg'=>htmlspecialchars($row['name']).' just joined BlogSite',
                'link'=>SITE_URL.'/admin/activity.php',
                'time'=>$row['created_at'],'ut'=>(int)$row['ut']];
        }
    }

} else {
    // Author only
    foreach (safeRows($conn, "
        SELECT cm.created_at, p.title AS pt, p.slug,
               COALESCE(u.name, cm.guest_name,'Guest') AS who,
               UNIX_TIMESTAMP(cm.created_at) AS ut
        FROM comments cm
        INNER JOIN posts p ON cm.post_id=p.id AND p.author_id=$uid
        LEFT  JOIN users u ON cm.user_id=u.id
        WHERE cm.status='approved'
        AND UNIX_TIMESTAMP(cm.created_at) > $seen_unix
        ORDER BY cm.created_at DESC LIMIT 6
    ") as $row) {
        $items[] = ['type'=>'comment','icon'=>'💬','color'=>'#6366f1',
            'title'=>'New comment on "'.htmlspecialchars(mb_substr($row['pt'],0,38)).'"',
            'msg'=>htmlspecialchars($row['who']).' left a comment',
            'link'=>SITE_URL.'/admin/activity.php',
            'time'=>$row['created_at'],'ut'=>(int)$row['ut']];
    }
    foreach (safeRows($conn, "
        SELECT pl.liked_at, p.title AS pt, p.slug,
               COALESCE(u.name,'Someone') AS who,
               (SELECT COUNT(*) FROM post_likes WHERE post_id=p.id) AS tot,
               UNIX_TIMESTAMP(pl.liked_at) AS ut
        FROM post_likes pl
        INNER JOIN posts p ON pl.post_id=p.id AND p.author_id=$uid
        LEFT  JOIN users u ON pl.user_id=u.id
        WHERE pl.liked_at IS NOT NULL
        AND UNIX_TIMESTAMP(pl.liked_at) > $seen_unix
        ORDER BY pl.liked_at DESC LIMIT 6
    ") as $row) {
        $items[] = ['type'=>'like','icon'=>'❤️','color'=>'#e74c3c',
            'title'=>'"'.htmlspecialchars(mb_substr($row['pt'],0,38)).'" got a like',
            'msg'=>htmlspecialchars($row['who']).' liked your post · '.$row['tot'].' total',
            'link'=>SITE_URL.'/admin/activity.php',
            'time'=>$row['liked_at'],'ut'=>(int)$row['ut']];
    }
}

// ── All roles: unread user_notifications ──────────────────────────────────────
$iconMap  = [
    'role_promoted'       => '🎉', 'role_rejected'  => '❌', 'role_demoted'   => '⚠️',
    'new_follower'        => '👤', 'new_comment'    => '💬', 'post_liked'     => '❤️',
    'membership_approved' => '⭐', 'new_payment'    => '💰', 'membership_cancelled' => '🚫',
    'membership_request'  => '💳', 'new_like'       => '❤️', 'new_user'       => '👤',
    'new_newsletter'      => '📧', 'new_message'    => '✉️', 'new_application'=> '✦',
    'new_membership'      => '⭐', 'new_comment'    => '💬',
];
$colorMap = [
    'role_promoted'       => '#16a34a', 'role_rejected'  => '#dc2626', 'role_demoted'   => '#d97706',
    'new_follower'        => '#5b7e5b', 'new_comment'    => '#6366f1', 'post_liked'     => '#e74c3c',
    'new_like'            => '#e74c3c', 'new_user'       => '#7c3aed', 'new_newsletter' => '#0891b2',
    'new_message'         => '#0891b2', 'new_application'=> '#d97706', 'membership_cancelled' => '#e74c3c',
    'new_payment'         => '#16a34a', 'membership_approved' => '#16a34a',
];

foreach (safeRows($conn, "
    SELECT id, type, title, message, created_at, link,
           UNIX_TIMESTAMP(created_at) AS ut
    FROM user_notifications
    WHERE user_id=$uid AND is_read=0
    ORDER BY id DESC LIMIT 10
") as $row) {
    $parts = explode('|uid:', $row['message']);
    $msg   = htmlspecialchars(trim($parts[0]));
    // In the admin bell, ALL notifications always link to activity page
    $link  = SITE_URL . '/admin/activity.php';
    $items[] = ['type'=>$row['type'],
        'icon'=>$iconMap[$row['type']]??'📢',
        'color'=>$colorMap[$row['type']]??'#555',
        'title'=>htmlspecialchars($row['title']),
        'msg'=>$msg,'link'=>$link,
        'time'=>$row['created_at'],'ut'=>(int)$row['ut'],
        'notif_id'=>(int)$row['id']];
}

// ── Sort newest first, cap at 12, add time_ago ───────────────────────────────
usort($items, function($a, $b) { return ($b['ut'] ?? 0) - ($a['ut'] ?? 0); });
$items = array_slice($items, 0, 12);
foreach ($items as &$it) {
    $it['time_ago'] = unixAgo($it['ut']??0, $now_unix);
}
unset($it);

// ── Recount ───────────────────────────────────────────────────────────────────
$total_count = 0;
if (isAdmin() || isEditor()) {
    $total_count += safeCount($conn,"SELECT COUNT(*) c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='approved' AND UNIX_TIMESTAMP(cm.created_at)>$seen_unix");
    $total_count += safeCount($conn,"SELECT COUNT(*) c FROM post_likes WHERE liked_at IS NOT NULL AND UNIX_TIMESTAMP(liked_at)>$seen_unix");
    if (isAdmin()) {
        $total_count += safeCount($conn,"SELECT COUNT(*) c FROM contact_messages WHERE UNIX_TIMESTAMP(created_at)>$seen_unix");
        $total_count += safeCount($conn,"SELECT COUNT(*) c FROM creator_applications WHERE UNIX_TIMESTAMP(applied_at)>$seen_unix");
        $total_count += safeCount($conn,"SELECT COUNT(*) c FROM users WHERE role='subscriber' AND UNIX_TIMESTAMP(created_at)>$seen_unix");
    }
} else {
    $total_count += safeCount($conn,"SELECT COUNT(*) c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id AND p.author_id=$uid WHERE cm.status='approved' AND UNIX_TIMESTAMP(cm.created_at)>$seen_unix");
    $total_count += safeCount($conn,"SELECT COUNT(*) c FROM post_likes pl INNER JOIN posts p ON pl.post_id=p.id AND p.author_id=$uid WHERE pl.liked_at IS NOT NULL AND UNIX_TIMESTAMP(pl.liked_at)>$seen_unix");
}
$total_count += safeCount($conn,"SELECT COUNT(*) c FROM user_notifications WHERE user_id=$uid AND is_read=0");

ob_start();
$json = json_encode(['count' => $total_count, 'items' => $items]);
ob_end_clean();
echo $json;