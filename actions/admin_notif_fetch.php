<?php
ob_start();
set_error_handler(function($errno,$errstr){ return true; });
set_exception_handler(function($e){ ob_end_clean(); header('Content-Type: application/json'); echo json_encode(['count'=>0,'items'=>[],'_error'=>$e->getMessage()]); exit; });
require_once __DIR__ . '/../config/database.php';
ob_end_clean();
ob_start();
header('Content-Type: application/json');

if(!isLoggedIn()){ ob_end_clean(); echo json_encode(['count'=>0,'items'=>[]]); exit; }

$uid       = (int)$_SESSION['user_id'];
$role      = $_SESSION['role'] ?? 'subscriber';
$base      = SITE_URL;
$is_admin  = ($role === 'admin');
$is_editor = ($role === 'editor');
$is_staff  = in_array($role, ['admin','editor','author']);

$conn->query("ALTER TABLE user_notifications ADD COLUMN IF NOT EXISTS link VARCHAR(500) DEFAULT NULL");
$conn->query("ALTER TABLE post_likes ADD COLUMN IF NOT EXISTS liked_at DATETIME DEFAULT NULL");

$seen_row  = $conn->query("SELECT seen_at FROM admin_notif_seen WHERE user_id=$uid")->fetch_assoc();
$last_seen = ($seen_row && $seen_row['seen_at'] !== '1970-01-01 00:00:00') ? $seen_row['seen_at'] : '1970-01-01 00:00:00';
$ls        = "'" . $conn->real_escape_string($last_seen) . "'";

// ── Helpers ───────────────────────────────────────────────────────────────────
function _tago(string $dt): string {
    if (!$dt || $dt === '0000-00-00 00:00:00') return '';
    try {
        $u = new DateTimeZone('UTC');
        $s = max(0,(new DateTime('now',$u))->getTimestamp()-(new DateTime($dt,$u))->getTimestamp());
    } catch(Exception $e){ return ''; }
    if($s<10)  return 'just now';
    if($s<60)  return $s.' sec ago';
    if($s<3600)return floor($s/60).' min ago';
    if($s<86400)return floor($s/3600).' hr ago';
    if($s<604800)return floor($s/86400).' days ago';
    if($s<2592000)return floor($s/604800).' weeks ago';
    return (new DateTime($dt,new DateTimeZone('UTC')))->format('d M');
}
function _unix(string $dt):int{
    try{return(int)(new DateTime($dt,new DateTimeZone('UTC')))->getTimestamp();}catch(Exception $e){return 0;}
}
function _q($c,string $s){
    try{$r=@$c->query($s);return($r&&$r!==true)?$r:null;}catch(Exception $e){return null;}
}
function _item(string $type,string $icon,string $color,string $title,string $msg,string $dt,string $link):array{
    return['type'=>$type,'icon'=>$icon,'color'=>$color,'title'=>$title,'msg'=>$msg,
           'time_ago'=>_tago($dt),'unix_ts'=>_unix($dt),'link'=>$link];
}
function _notif_skip_types(bool $is_admin): array {
    $skip = ['post_liked', 'new_like', 'new_comment', 'comment_reply', 'new_newsletter'];
    if ($is_admin) {
        // For admins, these are sourced from dedicated tables.
        $skip[] = 'new_message';
        $skip[] = 'new_application';
        $skip[] = 'new_user';
    }
    return $skip;
}
function _notif_not_in_clause($conn, array $skip): string {
    if (empty($skip)) return '';
    $skipEsc = implode("','", array_map(fn($t) => $conn->real_escape_string($t), $skip));
    return $skipEsc ? "AND type NOT IN ('$skipEsc')" : '';
}

// ── count_only — mirrors header.php $bell_count EXACTLY ──────────────────────
// FIX: newsletter count added here so polling badge matches activity page
if(!empty($_GET['count_only'])){
    $c = 0;
    $count_not_in = _notif_not_in_clause($conn, _notif_skip_types($is_admin));

    if($is_admin||$is_editor){
        $r=_q($conn,"SELECT COUNT(*) c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='approved' AND cm.created_at>$ls");
        $c+=$r?(int)$r->fetch_assoc()['c']:0;
        $r=_q($conn,"SELECT COUNT(*) c FROM post_likes WHERE liked_at IS NOT NULL AND liked_at>$ls");
        $c+=$r?(int)$r->fetch_assoc()['c']:0;
        if($is_admin){
            $r=_q($conn,"SELECT COUNT(*) c FROM contact_messages WHERE created_at>$ls");
            $c+=$r?(int)$r->fetch_assoc()['c']:0;
            $r=_q($conn,"SELECT COUNT(*) c FROM creator_applications WHERE applied_at>$ls");
            $c+=$r?(int)$r->fetch_assoc()['c']:0;
            $r=_q($conn,"SELECT COUNT(*) c FROM users WHERE created_at>$ls AND role='subscriber'");
            $c+=$r?(int)$r->fetch_assoc()['c']:0;
            $r=_q($conn,"SELECT COUNT(*) c FROM newsletter WHERE subscribed_at>$ls");
            $c+=$r?(int)$r->fetch_assoc()['c']:0;
        }
    }else{
        $r=_q($conn,"SELECT COUNT(*) c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id AND p.author_id=$uid WHERE cm.status='approved' AND cm.created_at>$ls");
        $c+=$r?(int)$r->fetch_assoc()['c']:0;
        $r=_q($conn,"SELECT COUNT(*) c FROM post_likes pl INNER JOIN posts p ON pl.post_id=p.id AND p.author_id=$uid WHERE pl.liked_at IS NOT NULL AND pl.liked_at>$ls");
        $c+=$r?(int)$r->fetch_assoc()['c']:0;
    }

    // Include unread system/user_notifications (comment likes, account, membership, followers, etc.).
    $r=_q($conn,"SELECT COUNT(*) c FROM user_notifications WHERE user_id=$uid AND is_read=0 $count_not_in");
    $c+=$r?(int)$r->fetch_assoc()['c']:0;

    ob_end_clean(); echo json_encode(['count'=>$c]); exit;
}

// ── Build notification items ──────────────────────────────────────────────────
$items = [];

// Types already fetched from their source tables — excluded from
// user_notifications query below to prevent duplicates.
$notif_types_to_skip = _notif_skip_types($is_admin);

if($is_admin||$is_editor){

    // ── Approved comments ─────────────────────────────────────────────────────
    $r=_q($conn,"SELECT cm.id,cm.comment,cm.created_at,p.title AS pt,p.slug
                 FROM comments cm INNER JOIN posts p ON cm.post_id=p.id
                 WHERE cm.status='approved' AND cm.created_at>$ls
                 ORDER BY cm.created_at DESC LIMIT 6");
    if($r) while($row=$r->fetch_assoc())
        $items[]=_item('comment','💬','#1d4ed8',
            'New comment on "'.htmlspecialchars(mb_substr($row['pt'],0,32)).'"',
            htmlspecialchars(mb_substr(strip_tags($row['comment']),0,72)).'…',
            $row['created_at'],$base.'/admin/comments.php');

    // ── Post likes ────────────────────────────────────────────────────────────
    $r=_q($conn,"SELECT pl.liked_at,p.title AS pt,p.slug,COALESCE(u.name,'Someone') AS ln
                 FROM post_likes pl INNER JOIN posts p ON pl.post_id=p.id
                 LEFT JOIN users u ON pl.user_id=u.id
                 WHERE pl.liked_at IS NOT NULL AND pl.liked_at>$ls
                 ORDER BY pl.liked_at DESC LIMIT 6");
    if($r) while($row=$r->fetch_assoc())
        $items[]=_item('like','❤️','#be185d',
            'New like on "'.htmlspecialchars(mb_substr($row['pt'],0,32)).'"',
            htmlspecialchars($row['ln']).' liked this post.',
            $row['liked_at'],$base.'/post.php?slug='.rawurlencode($row['slug']));

    if($is_admin){

        // ── Contact messages ──────────────────────────────────────────────────
        $r=_q($conn,"SELECT id,name,subject,created_at FROM contact_messages
                     WHERE created_at>$ls ORDER BY created_at DESC LIMIT 5");
        if($r) while($row=$r->fetch_assoc())
            $items[]=_item('message','✉️','#0891b2',
                'Message from '.htmlspecialchars($row['name']),
                htmlspecialchars(mb_substr($row['subject'],0,72)),
                $row['created_at'],$base.'/admin/messages.php?view='.(int)$row['id']);

        // ── Creator applications ──────────────────────────────────────────────
        $r=_q($conn,"SELECT ca.id,ca.applied_at,u.name
                     FROM creator_applications ca INNER JOIN users u ON ca.user_id=u.id
                     WHERE ca.applied_at>$ls ORDER BY ca.applied_at DESC LIMIT 5");
        if($r) while($row=$r->fetch_assoc())
            $items[]=_item('application','✦','#d97706',
                'New creator application',
                htmlspecialchars($row['name']).' applied for creator access.',
                $row['applied_at'],$base.'/admin/creator-applications.php');

        // ── New registered users ──────────────────────────────────────────────
        $r=_q($conn,"SELECT id,name,created_at FROM users
                     WHERE created_at>$ls AND role='subscriber'
                     ORDER BY created_at DESC LIMIT 5");
        if($r) while($row=$r->fetch_assoc())
            $items[]=_item('user','👤','#4f46e5',
                'New user signed up',
                htmlspecialchars($row['name']).' just registered.',
                $row['created_at'],$base.'/admin/users.php');

        // ── Newsletter subscribers ────────────────────────────────────────────
        // FIX: was completely missing — newsletter never appeared in bell dropdown
        // Queried directly from the newsletter table (same as activity.php).
        // 'new_newsletter' is in $notif_types_to_skip to prevent double-counting
        // if a user_notifications row of that type also exists.
        $r=_q($conn,"SELECT id,email,subscribed_at FROM newsletter
                     WHERE subscribed_at>$ls
                     ORDER BY subscribed_at DESC LIMIT 5");
        if($r) while($row=$r->fetch_assoc())
            $items[]=_item('newsletter','📧','#0891b2',
                'New Newsletter Subscriber',
                htmlspecialchars($row['email']).' subscribed to the newsletter.',
                $row['subscribed_at'],$base.'/admin/newsletter.php');
    }

}else{
    // ── Author: own post comments ─────────────────────────────────────────────
    $r=_q($conn,"SELECT cm.id,cm.comment,cm.created_at,p.title AS pt,p.slug
                 FROM comments cm INNER JOIN posts p ON cm.post_id=p.id AND p.author_id=$uid
                 WHERE cm.status='approved' AND cm.created_at>$ls
                 ORDER BY cm.created_at DESC LIMIT 6");
    if($r) while($row=$r->fetch_assoc())
        $items[]=_item('comment','💬','#1d4ed8',
            'New comment on "'.htmlspecialchars(mb_substr($row['pt'],0,32)).'"',
            htmlspecialchars(mb_substr(strip_tags($row['comment']),0,72)).'…',
            $row['created_at'],$base.'/post.php?slug='.rawurlencode($row['slug']).'#comment-'.(int)$row['id']);

    // ── Author: own post likes ────────────────────────────────────────────────
    $r=_q($conn,"SELECT pl.liked_at,p.title AS pt,p.slug,COALESCE(u.name,'Someone') AS ln
                 FROM post_likes pl INNER JOIN posts p ON pl.post_id=p.id AND p.author_id=$uid
                 LEFT JOIN users u ON pl.user_id=u.id
                 WHERE pl.liked_at IS NOT NULL AND pl.liked_at>$ls
                 ORDER BY pl.liked_at DESC LIMIT 6");
    if($r) while($row=$r->fetch_assoc())
        $items[]=_item('like','❤️','#be185d',
            'New like on "'.htmlspecialchars(mb_substr($row['pt'],0,32)).'"',
            htmlspecialchars($row['ln']).' liked this post.',
            $row['liked_at'],$base.'/post.php?slug='.rawurlencode($row['slug']));
}

// ── user_notifications — skip types already fetched from source tables ────────
$iconMap=[
    'role_promoted'=>['🎉','#065f46'],'role_rejected'=>['❌','#991b1b'],
    'role_demoted'=>['⚠️','#92400e'],'membership_approved'=>['⭐','#92400e'],
    'membership_cancelled'=>['🚫','#991b1b'],'membership_request'=>['💳','#4c1d95'],
    'new_payment'=>['💰','#065f46'],'membership_activated'=>['✅','#065f46'],
    'new_follower'=>['👤','#1e40af'],'new_comment'=>['💬','#14532d'],
    'creator_approved'=>['🎉','#065f46'],'creator_rejected'=>['❌','#991b1b'],
];

$skip_esc = implode("','",array_map(fn($t)=>$conn->real_escape_string($t),$notif_types_to_skip));
$not_in   = $skip_esc ? "AND type NOT IN ('$skip_esc')" : '';

$r=_q($conn,"SELECT id,type,title,message,created_at,link
             FROM user_notifications
             WHERE user_id=$uid AND is_read=0 $not_in
             ORDER BY id DESC LIMIT 10");
if($r) while($row=$r->fetch_assoc()){
    $t = $row['type'];
    $displayType = $t;
    $ic = $iconMap[$t] ?? ['&#128226;', '#374151'];
    $msg = htmlspecialchars(trim(preg_replace('/\|uid:\d+$/', '', $row['message'])));
    $link = !empty($row['link']) ? $row['link'] : ($is_staff ? $base.'/admin/activity.php' : $base.'/notifications.php');

    if ($t === 'comment_like') {
        $displayType = 'like';
        $ic = ['&#128077;', '#b45309'];
    }

    $title = trim((string)$row['title']) !== '' ? htmlspecialchars($row['title']) : 'System Notification';
    $items[] = _item($displayType, $ic[0], $ic[1], $title, $msg, $row['created_at'], $link);
}

// ── Sort newest-first, deduplicate, cap at 12 ─────────────────────────────────
usort($items,fn($a,$b)=>($b['unix_ts']??0)<=>($a['unix_ts']??0));
$seen=[];$deduped=[];
foreach($items as $it){
    $key=$it['type'].'|'.mb_strtolower(trim($it['msg']??''));
    if(isset($seen[$key]))continue;
    $seen[$key]=true;
    $deduped[]=$it;
}
$items=array_slice($deduped,0,12);

ob_end_clean();
echo json_encode(['count'=>count($deduped),'items'=>$items]);

