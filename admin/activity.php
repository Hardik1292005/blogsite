<?php
require_once __DIR__ . '/../config/database.php';
$admin_page  = 'activity';
$admin_title = 'All Activity';

if (!isAuthor()) { header('Location: ' . SITE_URL . '/admin/'); exit; }

$uid = (int)$_SESSION['user_id'];

// Ensure seen table exists
$conn->query("CREATE TABLE IF NOT EXISTS admin_notif_seen (
    user_id INT PRIMARY KEY,
    seen_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
)");

// ── Get last_seen BEFORE updating ────────────────────────────────────────────
// We read last_seen first so items created since the user's previous visit
// are correctly flagged as "new" on THIS visit.
$seen_row  = $conn->query("SELECT seen_at FROM admin_notif_seen WHERE user_id=$uid")->fetch_assoc();
$last_seen = $seen_row ? $seen_row['seen_at'] : '1970-01-01 00:00:00';

// ── isNew() — timezone-safe comparison ───────────────────────────────────────
//
// WHY strtotime() instead of string comparison:
//   Both $time and $last_seen are stored as IST strings (produced by PHP's
//   date() after the notify.php fix). strtotime() converts them to Unix UTC
//   integers, making the comparison immune to any formatting differences.
//   String comparison (e.g. '2024-04-08 21:00:00' > '2024-04-08 20:00:00')
//   works too for Y-m-d H:i:s format, but strtotime is more explicit.
//
function isNew($time, $last_seen) {
    if (!$time || $time === '0000-00-00 00:00:00') return false;
    $t = strtotime($time);
    $l = strtotime($last_seen);
    return ($t !== false && $l !== false && $t > $l);
}

// ── Mark all as seen using PHP's date() (not MySQL's NOW()) ──────────────────
//
// KEY FIX: activity.php previously used MySQL's NOW() here:
//   INSERT INTO admin_notif_seen ... VALUES ($uid, NOW())
// If MySQL's session timezone was still UTC (SET time_zone failed silently),
// seen_at would be stored 5h30m behind real IST. On the next visit, ALL items
// created in the last 5h30m would appear as "new" even though the user just
// read them — the opposite of the previous bug but equally wrong.
//
// Using PHP's date() guarantees IST, matching how all other timestamps are now
// stored (notify.php was also fixed to use date() instead of NOW()).
//
$now_php = date('Y-m-d H:i:s');  // Asia/Kolkata — guaranteed by database.php
$conn->query("INSERT INTO admin_notif_seen (user_id, seen_at) VALUES ($uid, '$now_php')
    ON DUPLICATE KEY UPDATE seen_at = '$now_php'");

// Mark all unread user_notifications as read
$conn->query("UPDATE user_notifications SET is_read=1 WHERE user_id=$uid AND is_read=0");

$type_filter = in_array($_GET['type'] ?? '', ['comment','message','application','user','role','like','follow','newsletter','membership']) ? $_GET['type'] : '';

function safeQ($conn, $sql) {
    $r = $conn->query($sql);
    if (!$r) return [];
    $rows = [];
    while ($row = $r->fetch_assoc()) $rows[] = $row;
    return $rows;
}

function cleanNotifMessage($message) {
    return trim((string)preg_replace('/\|uid:\d+$/', '', (string)$message));
}

function parseCommentLikeMessage($message) {
    $clean  = cleanNotifMessage($message);
    $actor  = 'Someone';
    $detail = $clean;

    if (preg_match('/^\s*(.+?)\s+liked your comment\s*(.*)$/iu', $clean, $m)) {
        $actor = trim($m[1]);
        $rest  = trim($m[2] ?? '');
        $detail = $rest !== '' ? ('Liked your comment ' . $rest) : 'Liked your comment.';
    }

    return [$actor, $detail];
}

// ── Collect all items ─────────────────────────────────────────────────────────
$items = [];

$per_page = 20;
$page     = max(1, (int)($_GET['page'] ?? 1));

if (isAdmin() || isEditor()) {

    // Comments
    $rows = safeQ($conn, "
        SELECT cm.id, cm.created_at, p.title as post_title, p.slug,
               COALESCE(u.name, cm.guest_name, 'Guest') as actor,
               cm.comment as detail
        FROM comments cm
        INNER JOIN posts p ON cm.post_id = p.id
        LEFT JOIN users u ON cm.user_id = u.id
        WHERE cm.status = 'approved'
        ORDER BY cm.created_at DESC LIMIT 100");
    foreach ($rows as $row) {
        $items[] = ['type'=>'comment','icon'=>'💬','color'=>'#6366f1',
            'bg'=>'#eef2ff','title'=>'New comment on "'.$row['post_title'].'"',
            'actor'=>$row['actor'],'detail'=>substr(strip_tags($row['detail']),0,120),
            'link'=>SITE_URL.'/post.php?slug='.urlencode($row['slug']).'#comments',
            'admin_link'=>SITE_URL.'/admin/comments.php',
            'source_id'=>$row['id'],
            'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Comment'];
    }

    // Post likes
    $likes_r = $conn->query("
        SELECT pl.liked_at, p.title as post_title, p.slug,
               COALESCE(u.name,'Someone') as liker,
               (SELECT COUNT(*) FROM post_likes WHERE post_id=p.id) as total_likes
        FROM post_likes pl
        INNER JOIN posts p ON pl.post_id=p.id
        LEFT JOIN users u ON pl.user_id=u.id
        WHERE pl.liked_at IS NOT NULL
        ORDER BY pl.liked_at DESC LIMIT 100");
    if ($likes_r) while ($row = $likes_r->fetch_assoc()) {
        $items[] = ['type'=>'like','icon'=>'❤️','color'=>'#e74c3c','bg'=>'#fef2f2',
            'title'=>'"'.htmlspecialchars($row['post_title']).'" got a like',
            'actor'=>htmlspecialchars($row['liker']).' · '.$row['total_likes'].' total likes',
            'detail'=>'',
            'link'=>SITE_URL.'/post.php?slug='.urlencode($row['slug']),
            'admin_link'=>SITE_URL.'/post.php?slug='.urlencode($row['slug']),
            'source_id'=>'like_'.$row['liker'].'_'.$row['slug'],
            'time'=>$row['liked_at'],'is_new'=>isNew($row['liked_at'], $last_seen),'label'=>'Like'];
    }

    // Comment-like notifications should also appear under the Likes section.
    $comment_like_rows = safeQ($conn, "SELECT id, title, message, link, created_at FROM user_notifications WHERE user_id=$uid AND type='comment_like' ORDER BY id DESC LIMIT 100");
    foreach ($comment_like_rows as $row) {
        [$like_actor, $like_detail] = parseCommentLikeMessage($row['message'] ?? '');
        $target = !empty($row['link']) ? $row['link'] : SITE_URL . '/admin/activity.php';
        $items[] = ['type'=>'like','icon'=>'👍','color'=>'#b45309','bg'=>'#fef3c7',
            'title'=>trim((string)$row['title']) !== '' ? $row['title'] : 'Like on your comment',
            'actor'=>$like_actor,
            'detail'=>mb_substr($like_detail, 0, 120),
            'link'=>$target,
            'admin_link'=>$target,
            'source_id'=>'comment_like_'.$row['id'],
            'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Like'];
    }

    if (isAdmin()) {
        // Contact messages
        $rows = safeQ($conn, "
            SELECT id, name, email, subject, message, created_at
            FROM contact_messages
            ORDER BY created_at DESC LIMIT 100");
        foreach ($rows as $row) {
            $items[] = ['type'=>'message','icon'=>'✉️','color'=>'#0891b2',
                'bg'=>'#ecfeff','title'=>'Message: "'.($row['subject'] ?? 'No subject').'"',
                'actor'=>$row['name'].' <'.$row['email'].'>',
                'detail'=>substr($row['message'],0,120),
                'link'=>SITE_URL.'/admin/messages.php',
                'admin_link'=>SITE_URL.'/admin/messages.php',
                'source_id'=>$row['id'],
                'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Message'];
        }

        // Creator applications
        $conn->query("CREATE TABLE IF NOT EXISTS creator_applications (
            id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
            display_name VARCHAR(120), tagline VARCHAR(200), topics TEXT,
            why_create TEXT, status ENUM('pending','approved','rejected') DEFAULT 'pending',
            admin_note TEXT, applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            reviewed_at DATETIME, UNIQUE KEY unique_user (user_id))");
        $rows = safeQ($conn, "
            SELECT ca.*, u.name, u.email FROM creator_applications ca
            JOIN users u ON ca.user_id = u.id
            ORDER BY ca.applied_at DESC LIMIT 100");
        foreach ($rows as $row) {
            $s = $row['status'];
            $sicon = $s==='approved'?'✓':($s==='rejected'?'✕':'⏳');
            $scol  = $s==='approved'?'#16a34a':($s==='rejected'?'#dc2626':'#d97706');
            $items[] = ['type'=>'application','icon'=>'✦','color'=>'#d97706',
                'bg'=>'#fffbeb','title'=>'Creator application from '.$row['name'],
                'actor'=>$row['email'],
                'detail'=>substr($row['why_create'] ?? '',0,120),
                'link'=>SITE_URL.'/admin/creator-applications.php',
                'admin_link'=>SITE_URL.'/admin/creator-applications.php',
                'source_id'=>$row['id'],
                'time'=>$row['applied_at'],'is_new'=>isNew($row['applied_at'], $last_seen),'label'=>'Application',
                'status'=>$s,'status_icon'=>$sicon,'status_color'=>$scol];
        }

        // New users
        $rows = safeQ($conn, "
            SELECT id, name, email, role, created_at
            FROM users ORDER BY created_at DESC LIMIT 100");
        foreach ($rows as $row) {
            $items[] = ['type'=>'user','icon'=>'👤','color'=>'#7c3aed',
                'bg'=>'#f5f3ff','title'=>$row['name'].' joined BlogSite',
                'actor'=>$row['email'],'detail'=>'Role: '.ucfirst($row['role']),
                'link'=>SITE_URL.'/admin/users.php',
                'admin_link'=>SITE_URL.'/admin/users.php',
                'source_id'=>$row['id'],
                'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'New User'];
        }
    }

    // Followers
    $conn->query("CREATE TABLE IF NOT EXISTS user_notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, type VARCHAR(50), title VARCHAR(200), message TEXT, is_read TINYINT(1) DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_user(user_id))");
    $frows = safeQ($conn, "SELECT * FROM user_notifications WHERE user_id=$uid AND type='new_follower' ORDER BY id DESC LIMIT 50");
    foreach ($frows as $row) {
        $parts   = explode('|uid:', $row['message']);
        $disp    = $parts[0];
        $fuid    = isset($parts[1]) ? (int)$parts[1] : 0;
        $items[] = ['type'=>'follow','icon'=>'👤','color'=>'#5b7e5b','bg'=>'#f0fdf4',
            'title' => 'New Follower',
            'actor' => $disp,
            'detail'=> '',
            'link'  => $fuid ? SITE_URL.'/author.php?id='.$fuid : SITE_URL.'/author-follows.php?id='.$uid.'&tab=followers',
            'admin_link' => SITE_URL.'/author-follows.php?id='.$uid.'&tab=followers',
            'source_id'  => $row['id'],
            'time'  => $row['created_at'],
            'is_new'=> isNew($row['created_at'], $last_seen),
            'label' => 'Follower'];
    }

    // Newsletter subscribers
    if (isAdmin()) {
        $nrows = safeQ($conn, "SELECT id, email, subscribed_at FROM newsletter ORDER BY subscribed_at DESC LIMIT 100");
        foreach ($nrows as $row) {
            $items[] = ['type'=>'newsletter','icon'=>'📧','color'=>'#0891b2','bg'=>'#ecfeff',
                'title' => 'New Newsletter Subscriber',
                'actor' => $row['email'],
                'detail'=> 'Subscribed to the newsletter',
                'link'  => SITE_URL.'/admin/newsletter.php',
                'admin_link' => SITE_URL.'/admin/newsletter.php',
                'source_id'  => 'nl_'.$row['id'],
                'time'  => $row['subscribed_at'],
                'is_new'=> isNew($row['subscribed_at'], $last_seen),
                'label' => 'Newsletter'];
        }

        // Membership events
        $mrows = safeQ($conn, "SELECT * FROM user_notifications WHERE user_id=$uid AND type IN ('new_payment','membership_cancelled','membership_request','membership_approved','membership_activated') ORDER BY id DESC LIMIT 50");
        foreach ($mrows as $row) {
            $icon  = in_array($row['type'], ['new_payment','membership_request']) ? '💳' : ($row['type']==='membership_approved' ? '⭐' : ($row['type']==='membership_activated' ? '✅' : '🚫'));
            $color = in_array($row['type'], ['new_payment','membership_approved','membership_activated']) ? '#16a34a' : '#e74c3c';
            $bg    = in_array($row['type'], ['new_payment','membership_approved','membership_activated']) ? '#f0fdf4' : '#fef2f2';
            $items[] = ['type'=>'membership','icon'=>$icon,'color'=>$color,'bg'=>$bg,
                'title'  => $row['title'],
                'actor'  => 'Membership',
                'detail' => substr($row['message'], 0, 120),
                'link'   => SITE_URL.'/admin/membership_admin.php?tab=members',
                'admin_link' => SITE_URL.'/admin/membership_admin.php?tab=members',
                'source_id'  => $row['id'],
                'time'   => $row['created_at'],
                'is_new' => isNew($row['created_at'], $last_seen),
                'label'  => 'Membership'];
        }
    }

} else {
    // Author: own post comments
    $rows = safeQ($conn, "
        SELECT cm.id, cm.created_at, p.title as post_title, p.slug,
               COALESCE(u.name, cm.guest_name, 'Guest') as actor, cm.comment as detail
        FROM comments cm
        INNER JOIN posts p ON cm.post_id = p.id AND p.author_id = $uid
        LEFT JOIN users u ON cm.user_id = u.id
        WHERE cm.status = 'approved'
        ORDER BY cm.created_at DESC LIMIT 100");
    foreach ($rows as $row) {
        $items[] = ['type'=>'comment','icon'=>'💬','color'=>'#6366f1',
            'bg'=>'#eef2ff','title'=>'Comment on "'.$row['post_title'].'"',
            'actor'=>$row['actor'],'detail'=>substr(strip_tags($row['detail']),0,120),
            'link'=>SITE_URL.'/post.php?slug='.urlencode($row['slug']).'#comments',
            'admin_link'=>SITE_URL.'/admin/comments.php',
            'source_id'=>$row['id'],
            'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Comment'];
    }

    // Author: likes on own posts
    $alikes = $conn->query("
        SELECT pl.liked_at, p.title as post_title, p.slug,
               COALESCE(u.name,'Someone') as liker,
               (SELECT COUNT(*) FROM post_likes WHERE post_id=p.id) as total_likes
        FROM post_likes pl
        INNER JOIN posts p ON pl.post_id=p.id AND p.author_id=$uid
        LEFT JOIN users u ON pl.user_id=u.id
        WHERE pl.liked_at IS NOT NULL
        ORDER BY pl.liked_at DESC LIMIT 100");
    if ($alikes) while ($row = $alikes->fetch_assoc()) {
        $items[] = ['type'=>'like','icon'=>'❤️','color'=>'#e74c3c','bg'=>'#fef2f2',
            'title'=>'"'.htmlspecialchars($row['post_title']).'" got a like',
            'actor'=>htmlspecialchars($row['liker']).' · '.$row['total_likes'].' total likes',
            'detail'=>'',
            'link'=>SITE_URL.'/post.php?slug='.urlencode($row['slug']),
            'admin_link'=>SITE_URL.'/post.php?slug='.urlencode($row['slug']),
            'source_id'=>'like_'.$row['liker'].'_'.$row['slug'],
            'time'=>$row['liked_at'],'is_new'=>isNew($row['liked_at'], $last_seen),'label'=>'Like'];
    }

    // Role & general user_notifications
    $conn->query("CREATE TABLE IF NOT EXISTS user_notifications (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
        type VARCHAR(50), title VARCHAR(200), message TEXT,
        is_read TINYINT(1) DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user(user_id))");
    $rows = safeQ($conn, "SELECT * FROM user_notifications WHERE user_id=$uid ORDER BY id DESC LIMIT 50");
    foreach ($rows as $row) {
        // Prevent duplicates: likes/comments are already sourced from post_likes/comments tables above.
        if (in_array($row['type'], ['new_like','post_liked','new_comment','comment_reply'], true)) {
            continue;
        }
        if ($row['type'] === 'new_follower') {
            $parts   = explode('|uid:', $row['message']);
            $disp    = $parts[0];
            $fuid    = isset($parts[1]) ? (int)$parts[1] : 0;
            $items[] = ['type'=>'follow','icon'=>'👤','color'=>'#5b7e5b','bg'=>'#f0fdf4',
                'title' => 'New Follower',
                'actor' => $disp,
                'detail'=> '',
                'link'  => $fuid ? SITE_URL.'/author.php?id='.$fuid : SITE_URL.'/author-follows.php?id='.$uid.'&tab=followers',
                'admin_link' => SITE_URL.'/author-follows.php?id='.$uid.'&tab=followers',
                'source_id'  => $row['id'],
                'time'  => $row['created_at'],
                'is_new'=> isNew($row['created_at'], $last_seen),
                'label' => 'Follower'];

        } else if (in_array($row['type'], ['membership_approved','membership_request','membership_cancelled','new_payment','membership_activated'])) {
            $icon  = $row['type']==='membership_approved' ? '⭐' : ($row['type']==='membership_cancelled' ? '🚫' : ($row['type']==='new_payment' ? '💰' : ($row['type']==='membership_activated' ? '✅' : '📩')));
            $color = in_array($row['type'], ['membership_approved','new_payment','membership_activated']) ? '#d97706' : '#e74c3c';
            $bg    = in_array($row['type'], ['membership_approved','new_payment','membership_activated']) ? '#fef3c7' : '#fef2f2';
            $items[] = ['type'=>'membership','icon'=>$icon,'color'=>$color,'bg'=>$bg,
                'title'=>$row['title'],'actor'=>'Membership',
                'detail'=>substr($row['message'],0,120),
                'link'=>SITE_URL.'/admin/membership_admin.php',
                'admin_link'=>SITE_URL.'/admin/membership_admin.php',
                'source_id'=>$row['id'],
                'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Membership'];

        } else if ($row['type'] === 'comment_like') {
            [$like_actor, $like_detail] = parseCommentLikeMessage($row['message'] ?? '');
            $target = !empty($row['link']) ? $row['link'] : SITE_URL . '/admin/activity.php';
            $items[] = ['type'=>'like','icon'=>'👍','color'=>'#b45309','bg'=>'#fef3c7',
                'title'=>trim((string)$row['title']) !== '' ? $row['title'] : 'Like on your comment',
                'actor'=>$like_actor,
                'detail'=>mb_substr($like_detail, 0, 120),
                'link'=>$target,
                'admin_link'=>$target,
                'source_id'=>'comment_like_'.$row['id'],
                'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Like'];

        } else if (in_array($row['type'], ['new_like','post_liked'])) {
            $items[] = ['type'=>'like','icon'=>'❤️','color'=>'#e74c3c','bg'=>'#fef2f2',
                'title'=>$row['title'],
                'actor'=>substr(cleanNotifMessage($row['message'] ?? ''),0,80),
                'detail'=>'',
                'link'=>SITE_URL.'/admin/activity.php',
                'admin_link'=>SITE_URL.'/admin/activity.php',
                'source_id'=>$row['id'],
                'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Like'];

        } else if (in_array($row['type'], ['new_comment','comment_reply'])) {
            $items[] = ['type'=>'comment','icon'=>'💬','color'=>'#6366f1','bg'=>'#eef2ff',
                'title'=>$row['title'],
                'actor'=>substr($row['message'],0,80),
                'detail'=>'',
                'link'=>SITE_URL.'/admin/comments.php',
                'admin_link'=>SITE_URL.'/admin/comments.php',
                'source_id'=>$row['id'],
                'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Comment'];

        } else if (in_array($row['type'], ['role_promoted','role_rejected','role_demoted',
                                    'membership_approved_user','creator_approved','creator_rejected'])) {
            $icon  = $row['type']==='role_promoted'  ? '🎉' :
                    ($row['type']==='role_rejected'   ? '❌' : '⚠️');
            $color = $row['type']==='role_promoted' ? '#16a34a' : '#dc2626';
            $bg    = $row['type']==='role_promoted' ? '#f0fdf4' : '#fef2f2';

            // ── Approved → author page | Rejected/Removed → profile page ──
            $notif_link = in_array($row['type'], ['role_promoted','creator_approved'])
                ? SITE_URL . '/author.php?id=' . $uid
                : SITE_URL . '/profile.php';

            $items[] = ['type'=>'role','icon'=>$icon,'color'=>$color,'bg'=>$bg,
                'title'=>$row['title'],'actor'=>'System',
                'detail'=>substr($row['message'],0,120),
                'link'=>$notif_link,
                'admin_link'=>$notif_link,
                'source_id'=>$row['id'],
                'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Account'];

        } else if (strlen($row['title']) > 0) {
            $isRole = strpos($row['title'],'creator') !== false || strpos($row['title'],'access') !== false
                   || strpos($row['title'],'role') !== false || strpos($row['title'],'approved') !== false;
            $icon  = $isRole ? '🎉' : '📢';
            $color = $isRole ? '#16a34a' : '#555';
            $bg    = $isRole ? '#f0fdf4' : '#f9fafb';
            $items[] = ['type'=>'role','icon'=>$icon,'color'=>$color,'bg'=>$bg,
                'title'=>$row['title'],'actor'=>'System',
                'detail'=>substr($row['message'],0,120),
                'link'=>(strpos($row['title'],'approved') !== false ? SITE_URL.'/author.php?id='.$uid : SITE_URL.'/profile.php'),
                'admin_link'=>(strpos($row['title'],'approved') !== false ? SITE_URL.'/author.php?id='.$uid : SITE_URL.'/profile.php'),
                'source_id'=>$row['id'],
                'time'=>$row['created_at'],'is_new'=>isNew($row['created_at'], $last_seen),'label'=>'Account'];
        }
    }
}

// Sort: NEW items first, then newest-first within each group
usort($items, function($a, $b) {
    $an = !empty($a['is_new']) ? 1 : 0;
    $bn = !empty($b['is_new']) ? 1 : 0;
    if ($an !== $bn) return $bn - $an;
    // Use integer comparison (avoids locale-dependent string sort edge cases)
    return strtotime($b['time']) - strtotime($a['time']);
});

// ── Dismissed activity items ──────────────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS activity_dismissed (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    item_key VARCHAR(200) NOT NULL,
    dismissed_at DATETIME DEFAULT NULL,
    UNIQUE KEY uq_user_item (user_id, item_key)
)");
$dismissed_keys = [];
$dq = $conn->query("SELECT item_key FROM activity_dismissed WHERE user_id=$uid");
while ($dr = $dq->fetch_assoc()) $dismissed_keys[] = $dr['item_key'];

// Build unique key per item
foreach ($items as &$it) {
    $it['_key'] = $it['type'] . '_' . ($it['source_id'] ?? md5(($it['title']??'').($it['time']??'')));
}
unset($it);

// Filter out dismissed
$items = array_values(array_filter($items, function($i) use ($dismissed_keys) {
    return !in_array($i['_key'], $dismissed_keys);
}));

// Auto-trim: if over 100 items, dismiss oldest ones
if (count($items) > 100) {
    usort($items, function($a, $b) { return strtotime($a['time']) - strtotime($b['time']); });
    $to_trim = array_splice($items, 0, count($items) - 100);
    foreach ($to_trim as $old) {
        $k = $conn->real_escape_string($old['_key']);
        $conn->query("INSERT IGNORE INTO activity_dismissed (user_id, item_key, dismissed_at) VALUES ($uid, '$k', '$now_php')");
    }
    // Re-sort after trim
    usort($items, function($a, $b) {
        $an = !empty($a['is_new']) ? 1 : 0;
        $bn = !empty($b['is_new']) ? 1 : 0;
        if ($an !== $bn) return $bn - $an;
        return strtotime($b['time']) - strtotime($a['time']);
    });
}

$type_counts = ['comment'=>0,'message'=>0,'application'=>0,'user'=>0,'role'=>0,'like'=>0,'newsletter'=>0,'membership'=>0,'follow'=>0];
$new_counts  = ['comment'=>0,'message'=>0,'application'=>0,'user'=>0,'role'=>0,'like'=>0,'newsletter'=>0,'membership'=>0,'follow'=>0];
foreach ($items as $it) {
    if (isset($type_counts[$it['type']])) $type_counts[$it['type']]++;
    if (!empty($it['is_new']) && isset($new_counts[$it['type']])) $new_counts[$it['type']]++;
}
$total_all = array_sum($type_counts);
$total_new = array_sum($new_counts);

// Apply type filter
if ($type_filter) $items = array_values(array_filter($items, function($i) use ($type_filter) { return $i['type'] === $type_filter; }));

// Paginate
$total = count($items);
$pages = max(1, ceil($total / $per_page));
$page  = min($page, $pages);
$items = array_slice($items, ($page - 1) * $per_page, $per_page);

require_once __DIR__ . '/header.php';
?>

<div class="admin-page-header" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:24px">
  <h1 class="admin-page-title">🔔 All Activity</h1>
  <span style="font-size:0.82rem;color:var(--ink-muted)"><?= $total_all ?> total</span>
</div>

<!-- Type filter tabs -->
<div class="activity-tabs">
  <a href="activity.php" class="activity-tab <?= !$type_filter?'active':'' ?>">All</a>
  <?php if(($type_counts['comment']??0) > 0): ?>
  <a href="?type=comment" class="activity-tab <?= $type_filter==='comment'?'active':'' ?>">💬 Comments</a>
  <?php endif; ?>
  <?php if(($type_counts['message']??0) > 0): ?>
  <a href="?type=message" class="activity-tab <?= $type_filter==='message'?'active':'' ?>">✉️ Messages</a>
  <?php endif; ?>
  <?php if(($type_counts['application']??0) > 0): ?>
  <a href="?type=application" class="activity-tab <?= $type_filter==='application'?'active':'' ?>">✦ Applications</a>
  <?php endif; ?>
  <?php if(($type_counts['user']??0) > 0): ?>
  <a href="?type=user" class="activity-tab <?= $type_filter==='user'?'active':'' ?>">👤 Users</a>
  <?php endif; ?>
  <?php if(($type_counts['like']??0) > 0): ?>
  <a href="?type=like" class="activity-tab <?= $type_filter==='like'?'active':'' ?>">❤️ Likes</a>
  <?php endif; ?>
  <?php if(($type_counts['newsletter']??0) > 0): ?>
  <a href="?type=newsletter" class="activity-tab <?= $type_filter==='newsletter'?'active':'' ?>">
    📧 Newsletter
    <?php if(($new_counts['newsletter']??0) > 0): ?><span class="activity-tab-badge"><?= $new_counts['newsletter'] ?></span><?php endif; ?>
  </a>
  <?php endif; ?>
  <?php if(($type_counts['membership']??0) > 0): ?>
  <a href="?type=membership" class="activity-tab <?= $type_filter==='membership'?'active':'' ?>">
    💳 Membership
    <?php if(($new_counts['membership']??0) > 0): ?><span class="activity-tab-badge"><?= $new_counts['membership'] ?></span><?php endif; ?>
  </a>
  <?php endif; ?>

  <?php if(($type_counts['follow']??0) > 0): ?>
  <a href="?type=follow" class="activity-tab <?= $type_filter==='follow'?'active':'' ?>">
    👤 Followers
    <?php if(($new_counts['follow']??0) > 0): ?>
    <span class="activity-tab-badge"><?= $new_counts['follow'] ?></span>
    <?php endif; ?>
  </a>
  <?php endif; ?>
 
  <?php if(($type_counts['role']??0) > 0): ?>
  <a href="?type=role" class="activity-tab <?= $type_filter==='role'?'active':'' ?>">
    ⚠️ Account
    <?php if(($new_counts['role']??0) > 0): ?>
    <span class="activity-tab-badge"><?= $new_counts['role'] ?></span>
    <?php endif; ?>
  </a>
  <?php endif; ?>
</div>

<!-- Activity list -->
<?php if(empty($items)): ?>
<div class="admin-card">
  <div class="activity-empty">
    <div class="activity-empty-icon">🔔</div>
    <p>No activity yet<?= $type_filter ? ' for this filter' : '' ?>.</p>
  </div>
</div>
<?php else: ?>
<div class="activity-list">
  <?php foreach($items as $item):
    $card_key = htmlspecialchars($item['_key']);
    $card_id  = 'acard-' . md5($item['_key']);
  ?>
  <div class="activity-card-outer" id="<?= $card_id ?>">
    <a class="activity-card <?= !empty($item['is_new']) ? 'activity-card-new' : '' ?>" href="<?= $item['admin_link'] ?>">
      <div class="activity-card-icon" style="background:<?= $item['bg'] ?>">
        <?= $item['icon'] ?>
      </div>
      <div>
        <div class="activity-card-title"><?= htmlspecialchars($item['title']) ?></div>
        <div class="activity-card-actor">
          <span style="color:<?= $item['color'] ?>;font-weight:600"><?= htmlspecialchars($item['actor']) ?></span>
        </div>
        <?php if($item['detail']): ?>
        <div class="activity-card-detail"><?= htmlspecialchars($item['detail']) ?></div>
        <?php endif; ?>
        <?php if(isset($item['status'])): ?>
        <div class="activity-card-status" style="color:<?= $item['status_color'] ?>">
          <?= $item['status_icon'] ?> <?= ucfirst($item['status']) ?>
        </div>
        <?php endif; ?>
      </div>
      <div class="activity-card-meta">
        <div class="activity-card-time"><?= timeAgo($item['time']) ?></div>
        <div class="activity-card-label" style="background:<?= $item['bg'] ?>;color:<?= $item['color'] ?>"><?= $item['label'] ?></div>
      </div>
    </a>
    <button class="activity-dismiss-btn" onclick="dismissActivity('<?= $card_key ?>','<?= $card_id ?>')" title="Dismiss">✕</button>
  </div>
  <?php endforeach; ?>
</div>

<!-- Pagination -->
<?php if($pages > 1): ?>
<div class="act-pagination">
  <a href="?type=<?= $type_filter ?>&page=<?= $page-1 ?>" class="act-page-btn <?= $page<=1?'disabled':'' ?>">← Prev</a>
  <?php for($p=max(1,$page-2); $p<=min($pages,$page+2); $p++): ?>
  <a href="?type=<?= $type_filter ?>&page=<?= $p ?>" class="act-page-btn <?= $p===$page?'active':'' ?>"><?= $p ?></a>
  <?php endfor; ?>
  <a href="?type=<?= $type_filter ?>&page=<?= $page+1 ?>" class="act-page-btn <?= $page>=$pages?'disabled':'' ?>">Next →</a>
</div>
<?php endif; ?>
<?php endif; ?>

<script>
// Clear the bell badge immediately on page load
document.addEventListener('DOMContentLoaded', function() {
  const badge = document.getElementById('adminBellBadge');
  if (badge) { badge.style.transition='opacity .3s'; badge.style.opacity='0'; setTimeout(()=>badge.remove(),300); }
  const btn = document.getElementById('adminBellBtn');
  if (btn) btn.classList.remove('bell-active','bell-shake');
});

async function dismissActivity(key, cardId) {
  const el = document.getElementById(cardId);
  if (!el) return;
  el.style.transition = 'all 0.25s ease';
  el.style.opacity    = '0';
  el.style.transform  = 'translateX(30px)';
  el.style.maxHeight  = el.offsetHeight + 'px';
  setTimeout(() => {
    el.style.maxHeight    = '0';
    el.style.marginBottom = '0';
    el.style.overflow     = 'hidden';
  }, 240);
  setTimeout(() => el.remove(), 480);
  const fd = new FormData();
  fd.append('key', key);
  await fetch('<?= SITE_URL ?>/actions/activity_dismiss.php', { method:'POST', body:fd });
}
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
