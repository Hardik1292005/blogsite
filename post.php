<?php
require_once 'config/database.php';

/** Format comment body: HTML-escape, @mention highlight, nl2br. */
function blog_comment_format_display($text) {
    $escaped = htmlspecialchars($text ?? '', ENT_QUOTES, 'UTF-8');
    // At most one space-separated word after @first (typical "First Last"); avoids coloring the rest of the sentence.
    $escaped = preg_replace(
        '/(^|\s)(@[^\s@]+(?:\s+[^\s@]+)?)/u',
        '$1<span class="comment-mention">$2</span>',
        $escaped
    );
    return nl2br($escaped);
}

/** When replying to a reply, prepend @Name so the thread stays flat (one indent). */
function blog_comment_prepend_mention($text, $display_name) {
    $t = trim($text);
    $name = trim($display_name);
    if ($name === '') {
        return $text;
    }
    if (preg_match('/^@\s*' . preg_quote($name, '/') . '(\s|$)/u', $t)) {
        return $text;
    }
    return '@' . $name . ' ' . $text;
}

/** Top-level comment id for this thread (walks up parent_id chain). */
function blog_comment_thread_root_id($conn, $comment_id) {
    $id = (int)$comment_id;
    for ($i = 0; $i < 40; $i++) {
        $r = $conn->query("SELECT id, parent_id FROM comments WHERE id=$id")->fetch_assoc();
        if (!$r) {
            return 0;
        }
        if (empty($r['parent_id'])) {
            return (int)$r['id'];
        }
        $id = (int)$r['parent_id'];
    }
    return 0;
}

// ── AJAX COMMENT SUBMISSION ──────────────────────────────────────────────────
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
) {
    header('Content-Type: application/json');

    $token = $_POST['csrf_token'] ?? '';
    if (!verifyCsrf($token)) {
        echo json_encode(['success' => false, 'message' => 'Security token expired. Please refresh the page.']); exit;
    }

    $post_id      = (int)($_POST['post_id'] ?? 0);
    $parent_id    = (int)($_POST['parent_id'] ?? 0);
    $comment_text = trim($_POST['comment'] ?? '');

    if (!$post_id) { echo json_encode(['success' => false, 'message' => 'Invalid post.']); exit; }
    if (strlen($comment_text) < 1) { echo json_encode(['success' => false, 'message' => 'Comment cannot be empty.']); exit; }

    $post_row = $conn->query("SELECT id, author_id FROM posts WHERE id=$post_id AND status='published'")->fetch_assoc();
    if (!$post_row) { echo json_encode(['success' => false, 'message' => 'Post not found.']); exit; }

    $db_parent_id   = 0;
    $thread_root_id = 0;
    $parent_row     = null;

    if ($parent_id > 0) {
        $parent_row = $conn->query("SELECT id, user_id, parent_id, guest_name, post_id FROM comments WHERE id=$parent_id")->fetch_assoc();
        if (!$parent_row) {
            echo json_encode(['success' => false, 'message' => 'Comment not found.']); exit;
        }
        if ((int)$parent_row['post_id'] !== $post_id) {
            echo json_encode(['success' => false, 'message' => 'Invalid comment.']); exit;
        }
        $root_id = blog_comment_thread_root_id($conn, $parent_id);
        if ($root_id < 1) {
            echo json_encode(['success' => false, 'message' => 'Invalid comment thread.']); exit;
        }
        $db_parent_id = $root_id;
        if ((int)$parent_id !== $root_id) {
            $mention_name = '';
            if (!empty($parent_row['user_id'])) {
                $mn = $conn->query("SELECT name FROM users WHERE id=" . (int)$parent_row['user_id'])->fetch_assoc();
                $mention_name = $mn['name'] ?? '';
            } else {
                $mention_name = trim((string)($parent_row['guest_name'] ?? ''));
            }
            if ($mention_name !== '') {
                $comment_text = blog_comment_prepend_mention($comment_text, $mention_name);
            }
        }
        $thread_root_id = $db_parent_id;
    }

    $safe = $conn->real_escape_string($comment_text);
    $par  = $db_parent_id ? (string)(int)$db_parent_id : 'NULL';

    if (isLoggedIn()) {
        $uid = (int)$_SESSION['user_id'];
        $conn->query("INSERT INTO comments (post_id, user_id, comment, parent_id, status, created_at) VALUES ($post_id, $uid, '$safe', $par, 'approved', NOW())");
        $new_id = $conn->insert_id;
        $row    = $conn->query("SELECT u.name as uname, u.profile_image as uimg FROM comments cm LEFT JOIN users u ON cm.user_id=u.id WHERE cm.id=$new_id")->fetch_assoc();
        $author  = htmlspecialchars($row['uname'] ?? 'Anonymous');
        $initial = strtoupper(substr($author, 0, 1));
        $avatar  = !empty($row['uimg']) ? UPLOADS_URL . $row['uimg'] : null;
    } else {
        $gname  = $conn->real_escape_string(trim($_POST['guest_name'] ?? '') ?: 'Anonymous');
        $gemail = $conn->real_escape_string(trim($_POST['guest_email'] ?? ''));
        $conn->query("INSERT INTO comments (post_id, guest_name, guest_email, comment, parent_id, status, created_at) VALUES ($post_id, '$gname', '$gemail', '$safe', $par, 'approved', NOW())");
        $new_id  = $conn->insert_id;
        $author  = htmlspecialchars($gname);
        $initial = strtoupper(substr($author, 0, 1));
        $avatar  = null;
    }

    try {
        require_once __DIR__ . '/includes/notify.php';
        $post_info      = $conn->query("SELECT p.title, p.slug, p.author_id FROM posts p WHERE p.id=$post_id")->fetch_assoc();
        $commenter_name = isLoggedIn() ? ($conn->query("SELECT name FROM users WHERE id=".(int)$_SESSION['user_id'])->fetch_assoc()['name'] ?? 'Someone') : ($gname ?? 'Guest');
        $preview        = mb_substr(strip_tags($comment_text), 0, 60);
        $post_link      = SITE_URL . '/post.php?slug=' . urlencode($post_info['slug'] ?? '') . '#comment-' . $new_id;
        $pt             = mb_substr($post_info['title'] ?? '', 0, 50);
        if ($post_info && (int)$post_info['author_id'] !== (isLoggedIn() ? (int)$_SESSION['user_id'] : 0)) {
            notify($conn, (int)$post_info['author_id'], 'new_comment', '💬 New Comment on "' . $pt . '"', $commenter_name . ': "' . $preview . '"', $post_link);
        }
        if ($parent_id && $parent_row) {
            $cur_uid = isLoggedIn() ? (int)$_SESSION['user_id'] : 0;
            $pt_uid  = !empty($parent_row['user_id']) ? (int)$parent_row['user_id'] : 0;
            $author_uid = (int)($post_info['author_id'] ?? 0);
            if ($pt_uid && $pt_uid !== $cur_uid && $pt_uid !== $author_uid) {
                notify($conn, $pt_uid, 'new_comment', '↩️ Reply to your comment', $commenter_name . ' replied: "' . $preview . '"', $post_link);
            }
        }
    } catch (Exception $e) {}

    $avatar_html = $avatar
        ? '<img src="'.htmlspecialchars($avatar).'" style="width:44px;height:44px;min-width:44px;object-fit:cover;object-position:center;border-radius:50%;display:block">'
        : $initial;

    $is_moderator = isLoggedIn() && (isAdmin() || isEditor() || (int)$post_row['author_id'] === (int)($_SESSION['user_id'] ?? 0));
    $is_own       = isLoggedIn();
    $hide_btn   = $is_moderator ? '<button class="comment-action-btn comment-block-btn" data-comment-id="'.$new_id.'" style="color:var(--brown-dark)"><i class="fa-solid fa-eye-slash"></i> Hide</button>' : '';
    $delete_btn = ($is_moderator || $is_own) ? '<button class="comment-delete-btn comment-action-btn" data-comment-id="'.$new_id.'" style="color:#c0392b"><i class="fa-solid fa-trash"></i> Delete</button>' : '';
    $mod = $hide_btn . $delete_btn;
    $reply_cls   = $db_parent_id ? 'reply' : '';
    $reply_style = $db_parent_id ? 'margin-top:16px;' : '';
    $member_badge_html = '';
    if (isLoggedIn()) {
        $uid_check       = (int)$_SESSION['user_id'];
        $author_id_check = (int)$post_row['author_id'];
        $mem_check = $conn->query("SELECT id FROM membership_subscriptions WHERE author_id=$author_id_check AND subscriber_id=$uid_check AND status='active'");
        if ($mem_check && $mem_check->num_rows > 0) {
            $member_badge_html = '<span class="member-badge" title="Member" style="display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;min-width:20px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 2px 6px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;border:2px solid #fff;"><i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff;line-height:1;"></i></span>';
        }
    }
    $html = '
<div class="comment-item '.$reply_cls.'" id="comment-'.$new_id.'" style="'.$reply_style.'opacity:0;transform:translateY(12px);transition:opacity .4s,transform .4s">
  <div class="comment-avatar">'.$avatar_html.'</div>
  <div class="comment-body">
    <div class="comment-header">
      <span class="comment-author">'.$author.'</span>
      '.$member_badge_html.'
      <span class="comment-date">just now</span>
    </div>
    <p class="comment-text">'.blog_comment_format_display($comment_text).'</p>
    <div class="comment-actions">
      <button class="comment-action-btn reply-btn" data-comment-id="'.$new_id.'" data-author-name="'.$author.'"><i class="fa-solid fa-reply"></i> Reply</button>
      <button type="button" class="comment-like-btn comment-action-btn" data-comment-id="'.$new_id.'" aria-pressed="false"><i class="fa-regular fa-thumbs-up"></i> <span class="comment-like-count">0</span></button>
      '.$mod.'
    </div>
    <div class="comment-replies"></div>
  </div>
</div>';
    echo json_encode(['success' => true, 'message' => 'Your comment has been posted!', 'html' => $html, 'comment_id' => $new_id, 'parent_id' => $parent_id, 'thread_root_id' => $thread_root_id, 'new_token' => csrfToken()]);
    exit;
}
// ── END AJAX HANDLER ─────────────────────────────────────────────────────────

$slug = sanitize($conn, $_GET['slug'] ?? '');
if (!$slug) { header('Location: blog.php'); exit; }

$post = $conn->query("
  SELECT p.*, u.name as author_name, u.bio as author_bio, u.profile_image as author_image,
         c.name as cat_name, c.slug as cat_slug, c.id as cat_id
  FROM posts p
  LEFT JOIN users u ON p.author_id = u.id
  LEFT JOIN categories c ON p.category_id = c.id
  WHERE p.slug='$slug' AND p.status='published'
")->fetch_assoc();

if (!$post) {
    http_response_code(404);
    include 'includes/header.php';
    echo '<div class="container" style="padding:100px 0;text-align:center"><div style="font-size:4rem">🔍</div><h1>Post Not Found</h1><p>The article you\'re looking for doesn\'t exist.</p><a href="blog.php" class="btn btn-primary mt-4">Browse Articles</a></div>';
    include 'includes/footer.php';
    exit;
}

$conn->query("UPDATE posts SET views=views+1 WHERE id={$post['id']}");

// ── Guest content gate ────────────────────────────────────────────────────────
// Featured posts (featured=1) are fully readable by everyone.
// All other posts show only a teaser to non-logged-in users.
$is_featured       = !empty($post['featured']);
$guest_gated       = !isLoggedIn() && !$is_featured;

// Total user count for the gate CTA
$gate_member_count = (int)$conn->query("SELECT COUNT(*) as c FROM users")->fetch_assoc()['c'];

// ── Membership paywall check ──────────────────────────────────────────────────
$post_author_id   = (int)$post['author_id'];
$is_members_only  = !empty($post['is_members_only']);
$viewer_is_member = false;
$membership_plan  = null;

if ($is_members_only) {
    $conn->query("CREATE TABLE IF NOT EXISTS membership_plans (id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL UNIQUE, title VARCHAR(200), description TEXT, price DECIMAL(10,2), currency VARCHAR(10) DEFAULT 'INR', upi_id VARCHAR(200), benefits TEXT, is_active TINYINT(1) DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
    $conn->query("CREATE TABLE IF NOT EXISTS membership_subscriptions (id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL, subscriber_id INT NOT NULL, plan_id INT NOT NULL, status ENUM('pending','active','expired','cancelled') DEFAULT 'pending', amount_paid DECIMAL(10,2), payment_ref VARCHAR(300), payment_method VARCHAR(100), started_at DATETIME, expires_at DATETIME, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uniq_sub (author_id, subscriber_id))");
    $membership_plan = $conn->query("SELECT * FROM membership_plans WHERE author_id=$post_author_id AND is_active=1")->fetch_assoc();
    if (isLoggedIn()) {
        $viewer_uid = (int)$_SESSION['user_id'];
        if ($viewer_uid === $post_author_id || isAdmin() || isEditor()) {
            $viewer_is_member = true;
        } else {
            $sub = $conn->query("SELECT status FROM membership_subscriptions WHERE author_id=$post_author_id AND subscriber_id=$viewer_uid AND status='active'")->fetch_assoc();
            $viewer_is_member = (bool)$sub;
        }
    }
}

$tags_q    = $conn->query("SELECT t.* FROM tags t JOIN post_tags pt ON t.id=pt.tag_id WHERE pt.post_id={$post['id']}");
$post_tags = [];
while ($t = $tags_q->fetch_assoc()) $post_tags[] = $t;

$all_comments_q = $conn->query("SELECT cm.*, u.name as user_name, u.profile_image as user_img FROM comments cm LEFT JOIN users u ON cm.user_id=u.id WHERE cm.post_id={$post['id']} AND cm.status='approved' ORDER BY cm.created_at ASC");
$comments_by_id = [];
while ($row = $all_comments_q->fetch_assoc()) {
    $comments_by_id[(int)$row['id']] = $row;
}
$comment_thread_root = function ($cid) use (&$comments_by_id) {
    $id = (int)$cid;
    for ($i = 0; $i < 40; $i++) {
        if (!isset($comments_by_id[$id])) {
            return 0;
        }
        $pid = $comments_by_id[$id]['parent_id'];
        if ($pid === null || $pid === '' || (int)$pid < 1) {
            return $id;
        }
        $id = (int)$pid;
    }
    return 0;
};
$comments = [];
foreach ($comments_by_id as $id => $row) {
    $pp = $row['parent_id'];
    if ($pp === null || $pp === '' || (int)$pp < 1) {
        $comments[] = $row;
    }
}
usort($comments, function ($a, $b) {
    return strtotime($b['created_at']) <=> strtotime($a['created_at']);
});
foreach ($comments as &$c) {
    $rid = (int)$c['id'];
    $c['replies'] = [];
    foreach ($comments_by_id as $oid => $row) {
        if ($oid === $rid) {
            continue;
        }
        if ($comment_thread_root($oid) === $rid) {
            $c['replies'][] = $row;
        }
    }
    usort($c['replies'], function ($a, $b) {
        return strtotime($a['created_at']) <=> strtotime($b['created_at']);
    });
}
unset($c);

$active_member_ids = [];
$_mem_q = $conn->query("SELECT subscriber_id FROM membership_subscriptions WHERE author_id={$post['author_id']} AND status='active'");
if ($_mem_q) while ($_m = $_mem_q->fetch_assoc()) $active_member_ids[] = (int)$_m['subscriber_id'];

$comment_count = $conn->query("SELECT COUNT(*) as c FROM comments WHERE post_id={$post['id']} AND status='approved'")->fetch_assoc()['c'];

$cat_id_for_related = (int)($post['category_id'] ?? 0);
$related_where = $cat_id_for_related ? "p.status='published' AND p.id<>{$post['id']} AND p.category_id=$cat_id_for_related" : "p.status='published' AND p.id<>{$post['id']}";
$related = $conn->query("SELECT p.id, p.title, p.slug, p.excerpt, p.content, p.featured_image, p.created_at, p.views, u.name as author_name, c.name as cat_name FROM posts p LEFT JOIN users u ON p.author_id=u.id LEFT JOIN categories c ON p.category_id=c.id WHERE $related_where ORDER BY p.views DESC LIMIT 3");
$related_posts = [];
while ($r = $related->fetch_assoc()) $related_posts[] = $r;

$user_liked = false;
if (isLoggedIn()) {
    $check = $conn->query("SELECT 1 FROM post_likes WHERE user_id={$_SESSION['user_id']} AND post_id={$post['id']}")->num_rows;
    $user_liked = $check > 0;
}
$user_saved = false;
if (isLoggedIn()) {
    $check_save = $conn->query("SELECT 1 FROM saved_posts WHERE user_id={$_SESSION['user_id']} AND post_id={$post['id']}")->num_rows;
    $user_saved = $check_save > 0;
}

$meta_title = $post['meta_title'] ?: $post['title'];
$meta_desc  = $post['meta_description'] ?: substr(strip_tags($post['excerpt'] ?? $post['content']), 0, 160);
$og_image   = $post['featured_image'] ? UPLOADS_URL . $post['featured_image'] : '';

require_once 'includes/header.php';
?>

<!-- POST COVER HERO -->
<div class="post-cover-hero" style="position:relative;min-height:520px;max-height:92vh;display:flex;flex-direction:column;justify-content:flex-end;overflow:hidden;background:#0d1117">
  <?php if($post['featured_image']): ?>
  <div style="position:absolute;inset:0;background:url('<?= UPLOADS_URL . htmlspecialchars($post['featured_image']) ?>') center/cover no-repeat;z-index:0"></div>
  <div style="position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,0.18) 0%,rgba(0,0,0,0.35) 40%,rgba(0,0,0,0.82) 85%,rgba(0,0,0,0.92) 100%);z-index:1"></div>
  <?php else: ?>
  <div style="position:absolute;inset:0;background:linear-gradient(135deg,#1a2e1a 0%,#2d4a2d 50%,#1e3a1e 100%);z-index:0"></div>
  <?php endif; ?>
  <div style="position:relative;z-index:2;padding:60px 0 48px">
    <div class="container-sm">
      <a href="blog.php" style="display:inline-flex;align-items:center;gap:7px;background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.22);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);color:rgba(255,255,255,0.88);font-size:0.82rem;font-weight:600;padding:7px 16px;border-radius:100px;text-decoration:none;transition:background .15s;margin-bottom:28px" onmouseover="this.style.background='rgba(255,255,255,0.2)'" onmouseout="this.style.background='rgba(255,255,255,0.12)'">← Back to all articles</a>
      <div style="display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:16px">
        <?php if($post['cat_name']): ?>
        <a href="category.php?slug=<?= $post['cat_slug'] ?>" style="display:inline-flex;align-items:center;gap:5px;background:var(--pistachio-dark);color:#fff;font-size:0.72rem;font-weight:700;letter-spacing:0.07em;text-transform:uppercase;padding:5px 14px;border-radius:100px;text-decoration:none;transition:opacity .15s"><?= htmlspecialchars($post['cat_icon'] ?? '') ?> <?= htmlspecialchars($post['cat_name']) ?></a>
        <?php endif; ?>
        <span style="color:rgba(255,255,255,0.65);font-size:0.82rem">📖 <?= readingTime($post['content']) ?></span>
        <?php if($is_members_only): ?>
        <span style="display:inline-flex;align-items:center;gap:5px;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:4px 12px 4px 8px;border-radius:100px;font-size:0.75rem;font-weight:700"><i class="fa-solid fa-star" style="font-size:0.65rem"></i> Members Only</span>
        <?php endif; ?>
        <?php if($is_featured): ?>
        <span style="display:inline-flex;align-items:center;gap:5px;background:rgba(255,255,255,0.15);border:1px solid rgba(255,255,255,0.3);color:#fff;padding:4px 12px;border-radius:100px;font-size:0.75rem;font-weight:600">⭐ Featured — Free to Read</span>
        <?php endif; ?>
      </div>
     <h1 style="font-family:var(--font-display);font-size:clamp(1.8rem,4.5vw,3rem);font-weight:800;color:#fff;line-height:1.2;margin:0 0 14px;text-shadow:0 2px 12px rgba(0,0,0,0.4);max-width:780px;word-break:break-word;overflow-wrap:anywhere"><?= htmlspecialchars($post['title']) ?></h1>
      <?php
        $hero_excerpt = strip_tags($post['excerpt'] ?? '');
        if (!$hero_excerpt || strlen($hero_excerpt) > 300) $hero_excerpt = substr(strip_tags($post['content'] ?? ''), 0, 160);
        else $hero_excerpt = substr($hero_excerpt, 0, 160);
        $hero_excerpt = rtrim($hero_excerpt, ' .,;');
        if (strlen(strip_tags($post['excerpt'] ?? '')) > 160 || !$post['excerpt']) $hero_excerpt .= '…';
      ?>
      <?php if($hero_excerpt): ?>
      <p style="color:rgba(255,255,255,0.75);font-size:1rem;line-height:1.6;margin:0 0 24px;max-width:620px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;word-break:break-word;overflow-wrap:anywhere"><?= htmlspecialchars($hero_excerpt) ?></p>
      <?php endif; ?>
      <div style="display:flex;align-items:center;flex-wrap:wrap;gap:16px">
        <a href="author.php?id=<?= $post['author_id'] ?>" style="display:flex;align-items:center;gap:10px;text-decoration:none">
          <div style="width:40px;height:40px;min-width:40px;border-radius:50%;overflow:hidden;border:2px solid rgba(255,255,255,0.5);flex-shrink:0;background:var(--pistachio);display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700">
            <?php if($post['author_image']): ?><img src="<?= UPLOADS_URL . htmlspecialchars($post['author_image']) ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block" alt="" /><?php else: ?><?= strtoupper(substr($post['author_name'] ?? 'A', 0, 1)) ?><?php endif; ?>
          </div>
          <div>
            <div style="color:#fff;font-weight:600;font-size:0.9rem"><?= htmlspecialchars($post['author_name'] ?? 'Admin') ?></div>
            <div style="color:rgba(255,255,255,0.6);font-size:0.75rem"><?= date('F j, Y', strtotime($post['created_at'])) ?></div>
          </div>
        </a>
        <div style="display:flex;align-items:center;gap:10px;margin-left:auto;flex-wrap:wrap">
          <span style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.2);backdrop-filter:blur(6px);color:rgba(255,255,255,0.88);padding:5px 14px;border-radius:100px;font-size:0.8rem;font-weight:600">👁️ <?= number_format($post['views']) ?> views</span>
          <button id="postLikeBtn" class="like-btn <?= $user_liked ? 'liked' : '' ?>" data-post-id="<?= $post['id'] ?>" data-liked="<?= $user_liked ? '1' : '0' ?>" style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.2);backdrop-filter:blur(6px);color:rgba(255,255,255,0.88);padding:5px 14px;border-radius:100px;font-size:0.8rem;font-weight:600;cursor:pointer;transition:all .15s;<?= $user_liked ? 'background:rgba(231,76,124,0.3);border-color:rgba(231,76,124,0.6);color:#ff8fb3' : '' ?>">
            <i id="likeIcon" class="fa-<?= $user_liked ? 'solid' : 'regular' ?> fa-heart" style="<?= $user_liked ? 'color:#ff8fb3' : '' ?>"></i>
            <span id="likeCount"><?= $post['likes'] ?></span> likes
          </button>
          <button id="postSaveBtn" class="like-btn <?= $user_saved ? 'saved' : '' ?>" data-post-id="<?= $post['id'] ?>" data-saved="<?= $user_saved ? '1' : '0' ?>" title="<?= $user_saved ? 'Unsave post' : 'Save post' ?>" style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.2);backdrop-filter:blur(6px);color:rgba(255,255,255,0.88);padding:5px 14px;border-radius:100px;font-size:0.8rem;font-weight:600;cursor:pointer;transition:all .15s;<?= $user_saved ? 'background:rgba(87,173,87,0.3);border-color:rgba(87,173,87,0.6);color:#7dd87d' : '' ?>">
            <i id="saveIcon" class="fa-<?= $user_saved ? 'solid' : 'regular' ?> fa-bookmark" style="<?= $user_saved ? 'color:#7dd87d' : '' ?>"></i>
            <?= $user_saved ? 'Saved' : 'Save' ?>
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- POST CONTENT -->
<div class="container-sm" style="padding-top:0">

<script>
(function() {
  const LIKE_URL  = '<?= SITE_URL ?>/actions/like.php';
  const SAVE_URL  = '<?= SITE_URL ?>/actions/save.php';
  const LOGIN_URL = '<?= SITE_URL ?>/login.php';
  const likeBtn   = document.getElementById('postLikeBtn');
  const likeIcon  = document.getElementById('likeIcon');
  const likeCount = document.getElementById('likeCount');
  if (likeBtn) {
    likeBtn.addEventListener('click', async () => {
      const postId   = likeBtn.dataset.postId;
      const wasLiked = likeBtn.dataset.liked === '1';
      const setLike  = (liked) => { likeBtn.dataset.liked = liked ? '1' : '0'; likeIcon.className = liked ? 'fa-solid fa-heart' : 'fa-regular fa-heart'; likeBtn.style.background = liked ? 'rgba(231,76,124,0.3)' : 'rgba(255,255,255,0.12)'; likeBtn.style.borderColor = liked ? 'rgba(231,76,124,0.6)' : 'rgba(255,255,255,0.2)'; likeBtn.style.color = liked ? '#ff8fb3' : 'rgba(255,255,255,0.88)'; likeIcon.style.color = liked ? '#ff8fb3' : ''; };
      setLike(!wasLiked); likeBtn.style.transform = 'scale(1.12)'; setTimeout(() => likeBtn.style.transform = 'scale(1)', 180);
      try { const fd = new FormData(); fd.append('post_id', postId); fd.append('action', 'like'); const res = await fetch(LIKE_URL, { method: 'POST', body: fd }); const data = await res.json(); if (data.success) { setLike(data.liked); if (likeCount) likeCount.textContent = data.likes; } else if (data.login) { setLike(wasLiked); window.location.href = LOGIN_URL; } else setLike(wasLiked); } catch (e) { setLike(wasLiked); }
    });
  }
  const saveBtn  = document.getElementById('postSaveBtn');
  const saveIcon = document.getElementById('saveIcon');
  if (saveBtn) {
    saveBtn.addEventListener('click', async () => {
      const postId   = saveBtn.dataset.postId;
      const wasSaved = saveBtn.dataset.saved === '1';
      const setSave  = (saved) => { saveBtn.dataset.saved = saved ? '1' : '0'; saveIcon.className = saved ? 'fa-solid fa-bookmark' : 'fa-regular fa-bookmark'; saveBtn.title = saved ? 'Unsave post' : 'Save post'; saveBtn.style.background = saved ? 'rgba(87,173,87,0.3)' : 'rgba(255,255,255,0.12)'; saveBtn.style.borderColor = saved ? 'rgba(87,173,87,0.6)' : 'rgba(255,255,255,0.2)'; saveBtn.style.color = saved ? '#7dd87d' : 'rgba(255,255,255,0.88)'; saveIcon.style.color = saved ? '#7dd87d' : ''; saveBtn.textContent = ''; saveBtn.insertAdjacentHTML('afterbegin', '<i id="saveIcon" class="fa-' + (saved ? 'solid' : 'regular') + ' fa-bookmark" style="color:' + (saved ? '#7dd87d' : '') + '"></i> ' + (saved ? 'Saved' : 'Save')); };
      setSave(!wasSaved); saveBtn.style.transform = 'scale(1.12)'; setTimeout(() => saveBtn.style.transform = 'scale(1)', 180);
      try { const fd = new FormData(); fd.append('post_id', postId); fd.append('action', 'save'); const res = await fetch(SAVE_URL, { method: 'POST', body: fd }); const data = await res.json(); if (data.success) setSave(data.saved); else if (data.login) { setSave(wasSaved); window.location.href = LOGIN_URL; } else setSave(wasSaved); } catch (e) { setSave(wasSaved); }
    });
  }
})();
</script>

  <div class="post-content">
    <?php if ($is_members_only && !$viewer_is_member): ?>
    <?php
      /* ── HTML-preserving 25% teaser (same as guest gate) ── */
      $html_content = $post['content'];

      $total_visible = 0;
      $in_tag        = false;
      $html_len      = mb_strlen($html_content);
      for ($i = 0; $i < $html_len; $i++) {
          $ch = mb_substr($html_content, $i, 1);
          if ($ch === '<')       { $in_tag = true; }
          elseif ($ch === '>')   { $in_tag = false; }
          elseif (!$in_tag)      { $total_visible++; }
      }

      $target  = (int)max(200, $total_visible * 0.25);
      $counted = 0;
      $cut_pos = $html_len;
      $in_tag  = false;
      for ($i = 0; $i < $html_len; $i++) {
          $ch = mb_substr($html_content, $i, 1);
          if ($ch === '<')     { $in_tag = true; }
          elseif ($ch === '>') { $in_tag = false; }
          elseif (!$in_tag)    {
              $counted++;
              if ($counted >= $target) {
                  $j = $i + 1;
                  while ($j < $html_len) {
                      $nc = mb_substr($html_content, $j, 1);
                      if ($nc === ' ' || $nc === "\n" || $nc === '<') break;
                      $j++;
                  }
                  $cut_pos = $j;
                  break;
              }
          }
      }

      $teaser_html = mb_substr($html_content, 0, $cut_pos);
      $void_tags   = ['br','hr','img','input','meta','link','area','base',
                      'col','embed','param','source','track','wbr'];
      $open_stack  = [];
      preg_match_all(
          '/<\/?([a-zA-Z][a-zA-Z0-9]*)[^>]*>/i',
          $teaser_html, $tag_matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE
      );
      foreach ($tag_matches as $m) {
          $full = $m[0][0];
          $tag  = strtolower($m[1][0]);
          if (in_array($tag, $void_tags)) continue;
          if (mb_substr($full, 0, 2) === '</') {
              for ($k = count($open_stack) - 1; $k >= 0; $k--) {
                  if ($open_stack[$k] === $tag) { array_splice($open_stack, $k, 1); break; }
              }
          } elseif (mb_substr($full, -2) !== '/>') {
              $open_stack[] = $tag;
          }
      }
      $closing_tags = '';
      foreach (array_reverse($open_stack) as $tag) { $closing_tags .= "</$tag>"; }
      $teaser_html .= $closing_tags;
    ?>

    <!-- Teaser: rendered with full HTML formatting, fades out at the bottom -->
    <div style="position:relative;overflow:hidden">
      <div class="post-content" style="pointer-events:none;user-select:none">
        <?= $teaser_html ?>
      </div>
      <!-- Gradient fade -->
      <div style="position:absolute;bottom:0;left:0;right:0;height:260px;
                  background:linear-gradient(to bottom,transparent 0%,var(--cream,#faf8f4) 72%);
                  pointer-events:none"></div>
    </div>

    <div style="position:relative;margin:0 -8px;margin-top:-20px">
      <!-- Fade overlay — uses the actual page background so it blends in both light & dark -->
      <div style="height:100px;background:linear-gradient(to bottom, transparent 0%, var(--cream, #faf8f4) 100%);margin-bottom:0;position:relative;z-index:1;pointer-events:none"></div>
      <!-- Membership CTA card -->
      <div style="background:linear-gradient(160deg,#0f2710 0%,#1e4a1e 50%,#2d6a2d 100%);border-radius:24px;padding:48px 36px;text-align:center;color:#fff;position:relative;overflow:hidden;margin-top:-20px">
        <div style="position:absolute;top:-40px;right:-40px;width:180px;height:180px;border-radius:50%;background:rgba(255,255,255,.05)"></div>
        <div style="position:absolute;bottom:-30px;left:-30px;width:120px;height:120px;border-radius:50%;background:rgba(255,255,255,.05)"></div>
        <div style="display:flex;align-items:center;justify-content:center;width:56px;height:56px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 4px 14px rgba(217,119,6,.5);border:3px solid #fff;margin:0 auto 12px"><i class="fa-solid fa-star" style="font-size:1.2rem;color:#fff"></i></div>
        <h3 style="font-size:1.5rem;font-weight:800;margin:0 0 10px;color:#fff">This is a Members-Only Post</h3>
        <p style="opacity:.8;font-size:0.95rem;margin:0 0 24px;max-width:400px;margin-left:auto;margin-right:auto;line-height:1.6">Join <?= htmlspecialchars($post['author_name']) ?>'s membership to read the full article and get access to all exclusive content.</p>
        <?php if ($membership_plan): ?>
        <div style="display:inline-block;background:rgba(255,255,255,.12);border-radius:14px;padding:14px 28px;margin-bottom:28px">
          <div style="font-size:0.8rem;opacity:.7;text-transform:uppercase;letter-spacing:.08em">Membership Plan</div>
          <div style="font-size:1.6rem;font-weight:800;margin-top:4px">₹<?= number_format($membership_plan['price'],0) ?><span style="font-size:0.9rem;font-weight:400;opacity:.8">/month</span></div>
          <?php if ($membership_plan['title']): ?><div style="font-size:0.85rem;opacity:.8;margin-top:2px"><?= htmlspecialchars($membership_plan['title']) ?></div><?php endif; ?>
        </div><br>
        <?php endif; ?>
        <?php if (!isLoggedIn()): ?>
          <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
            <a href="<?= SITE_URL ?>/login.php?redirect=<?= urlencode(SITE_URL.'/post.php?slug='.$post['slug']) ?>" style="background:#fff;color:#1e3a1e;padding:13px 28px;border-radius:100px;font-weight:700;text-decoration:none;font-size:0.95rem">Login to Continue</a>
            <?php if ($membership_plan): ?><a href="<?= SITE_URL ?>/membership-checkout.php?author=<?= $post_author_id ?>" style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:13px 28px;border-radius:100px;font-weight:700;text-decoration:none;font-size:0.95rem"><i class="fa-solid fa-star" style="font-size:0.75rem"></i> Become a Member</a><?php endif; ?>
          </div>
        <?php else: ?>
          <?php if ($membership_plan): ?>
          <a href="<?= SITE_URL ?>/membership-checkout.php?author=<?= $post_author_id ?>" style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:14px 32px;border-radius:100px;font-weight:700;text-decoration:none;font-size:1rem;display:inline-block"><i class="fa-solid fa-star" style="font-size:0.75rem"></i> Join for ₹<?= number_format($membership_plan['price'],0) ?>/month →</a>
          <?php else: ?><p style="opacity:.7">Contact the author to request access.</p><?php endif; ?>
        <?php endif; ?>
      </div>
    </div>

    <?php elseif ($guest_gated): ?>
    <?php
      /*
       * Guest content gate — show 25% of the post with full HTML formatting
       * preserved (headings, paragraphs, lists, bold etc.) so the teaser
       * looks identical to the full article layout.
       *
       * Algorithm:
       *  1. Count total visible characters (text outside tags).
       *  2. Walk the HTML again and collect characters + tags until we have
       *     accumulated 25% of visible text.
       *  3. Close any HTML tags that were opened but not yet closed so the
       *     DOM stays valid and the browser renders correctly.
       */

      $html_content = $post['content'];

      /* ── Step 1: count total visible chars ── */
      $total_visible = 0;
      $in_tag        = false;
      $html_len      = mb_strlen($html_content);
      for ($i = 0; $i < $html_len; $i++) {
          $ch = mb_substr($html_content, $i, 1);
          if ($ch === '<')       { $in_tag = true; }
          elseif ($ch === '>')   { $in_tag = false; }
          elseif (!$in_tag)      { $total_visible++; }
      }

      /* ── Step 2: find cut position at 25% of visible text ── */
      $target   = (int)max(200, $total_visible * 0.25);
      $counted  = 0;
      $cut_pos  = $html_len;
      $in_tag   = false;
      for ($i = 0; $i < $html_len; $i++) {
          $ch = mb_substr($html_content, $i, 1);
          if ($ch === '<')     { $in_tag = true; }
          elseif ($ch === '>') { $in_tag = false; }
          elseif (!$in_tag)    {
              $counted++;
              if ($counted >= $target) {
                  /* advance to end of current word */
                  $j = $i + 1;
                  while ($j < $html_len) {
                      $nc = mb_substr($html_content, $j, 1);
                      if ($nc === ' ' || $nc === "\n" || $nc === '<') break;
                      $j++;
                  }
                  $cut_pos = $j;
                  break;
              }
          }
      }

      /* ── Step 3: extract teaser HTML and close open tags ── */
      $teaser_html = mb_substr($html_content, 0, $cut_pos);

      /* track open/close tags to find what needs closing */
      $void_tags  = ['br','hr','img','input','meta','link','area','base',
                     'col','embed','param','source','track','wbr'];
      $open_stack = [];
      preg_match_all(
          '/<\/?([a-zA-Z][a-zA-Z0-9]*)[^>]*>/i',
          $teaser_html,
          $tag_matches,
          PREG_SET_ORDER | PREG_OFFSET_CAPTURE
      );
      foreach ($tag_matches as $m) {
          $full = $m[0][0];
          $tag  = strtolower($m[1][0]);
          if (in_array($tag, $void_tags)) continue;
          if (mb_substr($full, 0, 2) === '</') {
              /* closing tag — pop matching open from stack */
              for ($k = count($open_stack) - 1; $k >= 0; $k--) {
                  if ($open_stack[$k] === $tag) {
                      array_splice($open_stack, $k, 1);
                      break;
                  }
              }
          } elseif (mb_substr($full, -2) !== '/>') {
              /* opening tag (not self-closing) */
              $open_stack[] = $tag;
          }
      }

      /* close remaining open tags in reverse order */
      $closing_tags = '';
      foreach (array_reverse($open_stack) as $tag) {
          $closing_tags .= "</$tag>";
      }
      $teaser_html .= $closing_tags;

      $redirect_url = urlencode(SITE_URL . '/post.php?slug=' . $post['slug']);
    ?>

    <!-- Teaser: rendered with full HTML formatting, fades out at the bottom -->
    <div style="position:relative;overflow:hidden">
      <div class="post-content" style="pointer-events:none;user-select:none">
        <?= $teaser_html ?>
      </div>

      <!-- Gradient fade — smoothly conceals the cut-off point -->
      <div style="position:absolute;bottom:0;left:0;right:0;height:260px;
                  background:linear-gradient(to bottom,transparent 0%,var(--cream,#faf8f4) 72%);
                  pointer-events:none"></div>
    </div>

    <!-- Gate CTA card -->
    <div style="position:relative;z-index:2;margin-top:-40px;
                background:var(--white);
                border:1.5px solid var(--border);
                border-radius:24px;
                padding:48px 40px;
                text-align:center;
                box-shadow:0 8px 40px rgba(0,0,0,0.07)">

      <!-- Decorative circles -->
      <div style="position:absolute;top:-28px;left:50%;transform:translateX(-50%);
                  width:56px;height:56px;border-radius:50%;
                  background:var(--pistachio-dark);
                  display:flex;align-items:center;justify-content:center;
                  box-shadow:0 4px 16px rgba(74,124,89,.35);
                  border:4px solid var(--white)">
        <i class="fa-solid fa-book-open" style="color:#fff;font-size:1.1rem"></i>
      </div>

      <h3 style="font-family:var(--font-display);font-size:1.55rem;font-weight:700;
                 color:var(--ink);margin:16px 0 10px;line-height:1.3">
        Create a free account to keep reading
      </h3>
      <p style="color:var(--ink-muted);font-size:0.95rem;line-height:1.6;
                max-width:440px;margin:0 auto 8px">
        Join <strong><?= number_format($gate_member_count) ?>+</strong> readers on <?= siteName() ?>.
        Unlimited access to all articles, comments, and exclusive content — completely free.
      </p>

      <!-- Perks row -->
      <div style="display:flex;justify-content:center;gap:24px;
                  flex-wrap:wrap;margin:20px 0 28px;font-size:0.85rem;color:var(--ink-muted)">
        <span style="display:flex;align-items:center;gap:6px">
          <span style="color:var(--pistachio-dark);font-size:1rem">✓</span> Unlimited articles
        </span>
        <span style="display:flex;align-items:center;gap:6px">
          <span style="color:var(--pistachio-dark);font-size:1rem">✓</span> Save &amp; bookmark posts
        </span>
        <span style="display:flex;align-items:center;gap:6px">
          <span style="color:var(--pistachio-dark);font-size:1rem">✓</span> Join discussions
        </span>
        <span style="display:flex;align-items:center;gap:6px">
          <span style="color:var(--pistachio-dark);font-size:1rem">✓</span> Newsletter access
        </span>
      </div>

      <!-- CTA buttons -->
      <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap;margin-bottom:18px">
        <a href="<?= SITE_URL ?>/login.php?mode=register&redirect=<?= $redirect_url ?>"
           style="display:inline-flex;align-items:center;gap:8px;
                  background:var(--pistachio-dark);color:#fff;
                  padding:14px 32px;border-radius:100px;
                  font-weight:700;text-decoration:none;font-size:0.97rem;
                  transition:background .15s,transform .15s;
                  box-shadow:0 4px 16px rgba(74,124,89,.35)"
           onmouseover="this.style.background='var(--pistachio)';this.style.transform='translateY(-1px)'"
           onmouseout="this.style.background='var(--pistachio-dark)';this.style.transform=''">
          <i class="fa-solid fa-user-plus"></i> Create Free Account
        </a>
        <a href="<?= SITE_URL ?>/login.php?redirect=<?= $redirect_url ?>"
           style="display:inline-flex;align-items:center;gap:8px;
                  background:transparent;color:var(--ink);
                  border:1.5px solid var(--border-dark);
                  padding:14px 28px;border-radius:100px;
                  font-weight:600;text-decoration:none;font-size:0.97rem;
                  transition:border-color .15s,color .15s"
           onmouseover="this.style.borderColor='var(--pistachio-dark)';this.style.color='var(--pistachio-dark)'"
           onmouseout="this.style.borderColor='var(--border-dark)';this.style.color='var(--ink)'">
          <i class="fa-solid fa-right-to-bracket"></i> Login
        </a>
      </div>

      <p style="font-size:0.78rem;color:var(--ink-faint)">
        ⭐ Featured articles are always free to read without an account.
      </p>
    </div>

    <?php else: ?>
    <?= $post['content'] ?>
    <?php endif; ?>
  </div>

  <!-- Tags & Share -->
  <div class="post-footer-actions">
    <?php if(!empty($post_tags)): ?>
    <div class="post-tags-list">
      <?php foreach($post_tags as $t): ?>
      <a href="blog.php?tag=<?= $t['slug'] ?>" class="post-tag"># <?= htmlspecialchars($t['name']) ?></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="share-buttons">
      <span style="font-size:0.82rem;color:var(--ink-faint)">Share:</span>
      <?php $share_url = urlencode(SITE_URL . '/post.php?slug=' . $post['slug']); $share_title = urlencode($post['title']); ?>
      <a href="https://twitter.com/intent/tweet?url=<?= $share_url ?>&text=<?= $share_title ?>" target="_blank" class="share-btn" title="Share on X"><i class="fab fa-x-twitter"></i></a>
      <a href="https://www.linkedin.com/shareArticle?url=<?= $share_url ?>&title=<?= $share_title ?>" target="_blank" class="share-btn" title="Share on LinkedIn"><i class="fab fa-linkedin-in"></i></a>
      <a href="https://www.facebook.com/sharer/sharer.php?u=<?= $share_url ?>" target="_blank" class="share-btn" title="Share on Facebook"><i class="fab fa-facebook-f"></i></a>
      <button class="share-btn" id="copyLinkBtn" title="Copy link"><i class="fa-solid fa-link" id="copyLinkIcon"></i></button>
      <script>
      document.getElementById('copyLinkBtn').addEventListener('click', function() {
        var btn = this, icon = document.getElementById('copyLinkIcon');
        navigator.clipboard.writeText(window.location.href).then(function() {
          // Change icon to checkmark
          icon.className = 'fa-solid fa-check';
          btn.style.background = 'var(--pistachio-dark)';
          btn.style.color = '#fff';
          btn.style.borderColor = 'var(--pistachio-dark)';
          btn.style.transform = 'scale(1.15)';
          setTimeout(function(){ btn.style.transform = 'scale(1)'; }, 150);

          // Show floating toast
          var toast = document.createElement('div');
          toast.textContent = '✓ Link copied!';
          toast.style.cssText = 'position:fixed;bottom:32px;left:50%;transform:translateX(-50%) translateY(20px);background:var(--pistachio-dark,#4a7c59);color:#fff;padding:12px 28px;border-radius:100px;font-size:0.88rem;font-weight:600;box-shadow:0 8px 32px rgba(0,0,0,0.25);z-index:99999;opacity:0;transition:opacity .3s,transform .3s;pointer-events:none;';
          document.body.appendChild(toast);
          requestAnimationFrame(function(){ toast.style.opacity='1'; toast.style.transform='translateX(-50%) translateY(0)'; });
          setTimeout(function(){ toast.style.opacity='0'; toast.style.transform='translateX(-50%) translateY(-10px)'; }, 2200);
          setTimeout(function(){ toast.remove(); }, 2600);

          // Revert button after delay
          setTimeout(function(){
            icon.className = 'fa-solid fa-link';
            btn.style.background = '';
            btn.style.color = '';
            btn.style.borderColor = '';
          }, 2500);
        });
      });
      </script>
    </div>
  </div>

  <!-- Author Bio -->
  <div style="background:var(--pistachio-pale);border-radius:var(--radius-md);padding:32px;display:flex;gap:20px;align-items:flex-start;margin-bottom:60px">
    <div class="author-avatar" style="width:64px;height:64px;min-width:64px;border-radius:50%;overflow:hidden;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-size:1.5rem">
      <?php if($post['author_image']): ?><img src="<?= UPLOADS_URL . $post['author_image'] ?>" alt="<?= htmlspecialchars($post['author_name']) ?>" style="width:64px;height:64px;min-width:64px;object-fit:cover;object-position:center;border-radius:50%;display:block" /><?php else: ?><?= strtoupper(substr($post['author_name'] ?? 'A', 0, 1)) ?><?php endif; ?>
    </div>
    <div>
      <div style="font-size:0.78rem;color:var(--pistachio-dark);font-weight:700;text-transform:uppercase;letter-spacing:0.06em;margin-bottom:4px">Written by</div>
      <a href="<?= SITE_URL ?>/author.php?id=<?= $post['author_id'] ?>" style="font-family:var(--font-display);font-size:1.1rem;font-weight:700;margin-bottom:8px;display:block;color:var(--ink);text-decoration:none" onmouseover="this.style.color='var(--pistachio-dark)'" onmouseout="this.style.color='var(--ink)'"><?= htmlspecialchars($post['author_name'] ?? 'Admin') ?> →</a>
      <p style="font-size:0.9rem;color:var(--ink-muted)"><?= htmlspecialchars($post['author_bio'] ?? 'Content writer and blogger passionate about sharing knowledge.') ?></p>
    </div>
  </div>

  <!-- COMMENTS SECTION -->
  <div class="comments-section">
    <h2 class="comments-title">💬 <span class="comment-count-display"><?= $comment_count ?></span> <span class="comment-word"><?= $comment_count !== 1 ? "Comments" : "Comment" ?></span></h2>
    <div class="comment-form" id="commentFormWrap">
      <div id="replyIndicator" style="display:none;align-items:center;gap:10px;background:var(--pistachio-pale);padding:8px 16px;border-radius:var(--radius-sm);margin-bottom:16px;font-size:0.88rem;color:var(--pistachio-dark)"><span></span><button id="cancelReply" style="background:none;border:none;cursor:pointer;color:var(--ink-faint);margin-left:auto;font-size:1rem">✕</button></div>
      <h3 class="comment-form-title">Leave a Comment</h3>
      <?php if(!isLoggedIn()): ?><div class="alert alert-info" style="margin-bottom:20px;font-size:0.9rem">💡 <a href="login.php" style="color:var(--pistachio-dark);font-weight:600">Login</a> to comment with your profile, or fill in your details below.</div><?php endif; ?>
      <div id="commentError" style="display:none;margin-bottom:16px" class="flash flash-error"></div>
      <form id="commentForm">
        <input type="hidden" name="action" value="comment">
        <input type="hidden" name="csrf_token" id="csrfToken" value="<?= csrfToken() ?>">
        <input type="hidden" name="parent_id" id="parentCommentId" value="">
        <input type="hidden" name="post_id" value="<?= $post['id'] ?>">
        <?php if(!isLoggedIn()): ?>
        <div class="form-grid">
          <div class="form-group"><label class="form-label">Name *</label><input type="text" name="guest_name" class="form-input" placeholder="Your name" required /></div>
          <div class="form-group"><label class="form-label">Email</label><input type="email" name="guest_email" class="form-input" placeholder="your@email.com" /></div>
        </div>
        <?php endif; ?>
        <div class="form-group"><label class="form-label">Comment *</label><textarea id="commentText" name="comment" class="form-textarea" placeholder="Share your thoughts..." required></textarea></div>
        <button type="submit" id="commentSubmitBtn" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Post Comment</button>
      </form>
    </div>
    <div style="border-top:2px solid var(--border);margin:28px 0 20px"></div>
    <div id="commentsScroll" style="max-height:520px;overflow-y:auto;padding-right:6px">
    <div id="commentsList">
    <?php foreach($comments as $c): ?>
    <div class="comment-item" id="comment-<?= $c['id'] ?>">
      <div class="comment-avatar">
        <?php if(isset($c['user_img']) && $c['user_img']): ?><img src="<?= UPLOADS_URL . $c['user_img'] ?>" alt="" style="width:44px;height:44px;min-width:44px;object-fit:cover;object-position:center;border-radius:50%;display:block" /><?php else: ?><?= strtoupper(substr($c['user_name'] ?? $c['guest_name'] ?? 'A', 0, 1)) ?><?php endif; ?>
      </div>
      <div class="comment-body">
        <div class="comment-header">
          <span class="comment-author"><?= htmlspecialchars($c['user_name'] ?? $c['guest_name'] ?? 'Anonymous') ?></span>
          <?php if (isset($c['user_id']) && in_array((int)$c['user_id'], $active_member_ids)): ?><span class="member-badge" title="Member" style="display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;min-width:20px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 2px 6px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;border:2px solid #fff;"><i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff;line-height:1;"></i></span><?php endif; ?>
          <span class="comment-date"><?= timeAgo($c['created_at']) ?></span>
        </div>
        <p class="comment-text"><?= blog_comment_format_display($c['comment']) ?></p>
        <div class="comment-actions">
          <button class="comment-action-btn reply-btn" data-comment-id="<?= $c['id'] ?>" data-author-name="<?= htmlspecialchars($c['user_name'] ?? $c['guest_name'] ?? 'them') ?>"><i class="fa-solid fa-reply"></i> Reply</button>
          <?php $c_liked = commentViewerHasLiked($conn, (int)$c['id']); ?>
          <button type="button" class="comment-like-btn comment-action-btn<?= $c_liked ? ' comment-liked' : '' ?>" data-comment-id="<?= $c['id'] ?>" aria-pressed="<?= $c_liked ? 'true' : 'false' ?>"><i class="<?= $c_liked ? 'fa-solid' : 'fa-regular' ?> fa-thumbs-up"></i> <span class="comment-like-count"><?= $c['likes'] ?></span></button>
          <?php $is_moderator = isLoggedIn() && (isAdmin() || isEditor() || (int)$post['author_id'] === (int)$_SESSION['user_id']); $is_comment_owner = isLoggedIn() && isset($c['user_id']) && (int)$c['user_id'] === (int)$_SESSION['user_id']; ?>
          <?php if($is_moderator): ?><button class="comment-action-btn comment-block-btn" data-comment-id="<?= $c['id'] ?>" style="color:var(--brown-dark)" title="Hide comment"><i class="fa-solid fa-eye-slash"></i> Hide</button><?php endif; ?>
          <?php if($is_moderator || $is_comment_owner): ?><button class="comment-delete-btn comment-action-btn" data-comment-id="<?= $c['id'] ?>" style="color:#c0392b" title="Delete comment"><i class="fa-solid fa-trash"></i> Delete</button><?php endif; ?>
        </div>
        <div class="comment-replies">
        <?php foreach($c['replies'] as $r): ?>
        <div class="comment-item reply" id="comment-<?= $r['id'] ?>" style="margin-top:16px;padding-left:0">
          <div class="comment-avatar" style="background:var(--brown-light);color:var(--brown-dark)"><?php if(!empty($r['user_img'])): ?><img src="<?= UPLOADS_URL . htmlspecialchars($r['user_img']) ?>" alt="" style="width:44px;height:44px;min-width:44px;object-fit:cover;object-position:center;border-radius:50%;display:block" /><?php else: ?><?= strtoupper(substr($r['user_name'] ?? 'A', 0, 1)) ?><?php endif; ?></div>
          <div class="comment-body">
            <div class="comment-header">
              <span class="comment-author"><?= htmlspecialchars($r['user_name'] ?? 'Anonymous') ?></span>
              <?php if (isset($r['user_id']) && in_array((int)$r['user_id'], $active_member_ids)): ?><span class="member-badge" title="Member" style="display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;min-width:20px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 2px 6px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;border:2px solid #fff;"><i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff;line-height:1;"></i></span><?php endif; ?>
              <span class="comment-date"><?= timeAgo($r['created_at']) ?></span>
            </div>
            <p class="comment-text"><?= blog_comment_format_display($r['comment']) ?></p>
            <div class="comment-actions">
              <button class="comment-action-btn reply-btn" data-comment-id="<?= $r['id'] ?>" data-author-name="<?= htmlspecialchars($r['user_name'] ?? 'them') ?>"><i class="fa-solid fa-reply"></i> Reply</button>
              <?php $r_liked = commentViewerHasLiked($conn, (int)$r['id']); ?>
              <button type="button" class="comment-like-btn comment-action-btn<?= $r_liked ? ' comment-liked' : '' ?>" data-comment-id="<?= $r['id'] ?>" aria-pressed="<?= $r_liked ? 'true' : 'false' ?>"><i class="<?= $r_liked ? 'fa-solid' : 'fa-regular' ?> fa-thumbs-up"></i> <span class="comment-like-count"><?= (int)($r['likes'] ?? 0) ?></span></button>
              <?php $r_is_mod = isLoggedIn() && (isAdmin() || isEditor() || (int)$post['author_id'] === (int)$_SESSION['user_id']); $r_is_owner = isLoggedIn() && isset($r['user_id']) && (int)$r['user_id'] === (int)$_SESSION['user_id']; ?>
              <?php if ($r_is_mod): ?><button class="comment-action-btn comment-block-btn" data-comment-id="<?= $r['id'] ?>" style="color:var(--brown-dark)" title="Hide reply"><i class="fa-solid fa-eye-slash"></i> Hide</button><?php endif; ?>
              <?php if ($r_is_mod || $r_is_owner): ?><button class="comment-delete-btn comment-action-btn" data-comment-id="<?= $r['id'] ?>" style="color:#c0392b" title="Delete reply"><i class="fa-solid fa-trash"></i> Delete</button><?php endif; ?>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
    </div>
    <?php if(empty($comments)): ?>
    <div id="commentsEmptyState" style="text-align:center;padding:40px;color:var(--ink-muted);background:var(--cream);border-radius:var(--radius-md)"><div style="font-size:2.5rem;margin-bottom:12px">💭</div><p>No comments yet. Be the first to share your thoughts!</p></div>
    <?php endif; ?>
    </div>
  </div>
</div>

<script>
(function() {
  const form        = document.getElementById('commentForm');
  const submitBtn   = document.getElementById('commentSubmitBtn');
  const errorBox    = document.getElementById('commentError');
  const commentList = document.getElementById('commentsList');
  const emptyState  = document.getElementById('commentsEmptyState');
  if (!form) return;
  const cancelReply = document.getElementById('cancelReply');
  if (cancelReply) { cancelReply.addEventListener('click', () => { document.getElementById('parentCommentId').value = ''; document.getElementById('replyIndicator').style.display = 'none'; }); }
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = form.querySelector('#commentText').value.trim();
    if (text.length < 1) { showMsg(errorBox, '⚠️ Comment cannot be empty.', 'error'); return; }
    submitBtn.disabled = true; submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Posting…'; errorBox.style.display = 'none';
    try {
      const fd = new FormData(form);
      const res = await fetch('post.php?slug=<?= urlencode($post['slug']) ?>', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd });
      const data = await res.json();
      if (data.success) {
        document.getElementById('csrfToken').value = data.new_token;
        const parentId = parseInt(form.querySelector('#parentCommentId').value) || 0;
        const threadRoot = (data.thread_root_id && data.thread_root_id > 0) ? data.thread_root_id : parentId;
        if (threadRoot) { const parentEl = document.getElementById('comment-' + threadRoot); if (parentEl) { let rw = parentEl.querySelector('.comment-replies'); if (!rw) { rw = document.createElement('div'); rw.className = 'comment-replies'; parentEl.querySelector('.comment-body').appendChild(rw); } rw.insertAdjacentHTML('beforeend', data.html); } else { commentList.insertAdjacentHTML('afterbegin', data.html); } } else { if (emptyState) emptyState.style.display = 'none'; commentList.insertAdjacentHTML('afterbegin', data.html); }
        const nc = document.getElementById('comment-' + data.comment_id);
        if (nc) { requestAnimationFrame(() => { nc.style.opacity = '1'; nc.style.transform = 'translateY(0)'; }); attachCommentHandlers(nc); setTimeout(() => { const sw = document.getElementById('commentsScroll'); if (sw) sw.scrollTo({ top: 0, behavior: 'smooth' }); else nc.scrollIntoView({ behavior: 'smooth', block: 'center' }); }, 100); }
        updateCommentCount(+1); form.querySelector('#commentText').value = ''; form.querySelector('#parentCommentId').value = ''; document.getElementById('replyIndicator').style.display = 'none';
      } else { showMsg(errorBox, '⚠️ ' + (data.message || 'Could not post comment.'), 'error'); }
    } catch (err) { showMsg(errorBox, '⚠️ Network error. Please try again.', 'error'); }
    submitBtn.disabled = false; submitBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Post Comment';
  });
  function showMsg(el, msg, type) { el.innerHTML = msg; el.style.display = 'block'; setTimeout(() => { el.style.transition = 'opacity .5s'; el.style.opacity = '0'; setTimeout(() => { el.style.display = 'none'; el.style.opacity = '1'; }, 500); }, 4000); }
  function updateCommentCount(delta) { document.querySelectorAll('.comment-count-display').forEach(el => { el.textContent = Math.max(0, (parseInt(el.textContent) || 0) + delta); }); const wordEl = document.querySelector('.comment-word'); if (wordEl) { const total = parseInt(document.querySelector('.comment-count-display')?.textContent) || 0; wordEl.textContent = total === 1 ? 'Comment' : 'Comments'; } }
  function showCommentModal(message, confirmLabel, confirmColor, onConfirm) {
    const old = document.getElementById('commentActionModal'); if (old) old.remove();
    const modal = document.createElement('div'); modal.id = 'commentActionModal';
    modal.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,0.45);backdrop-filter:blur(3px);display:flex;align-items:center;justify-content:center';
    modal.innerHTML = `<div style="background:var(--white,#fff);border-radius:18px;padding:36px 32px;max-width:380px;width:90%;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.2);animation:cmIn .18s ease"><div style="font-size:2.2rem;margin-bottom:14px">${confirmLabel==='Delete'?'🗑️':'🙈'}</div><div style="font-size:1rem;font-weight:700;color:var(--ink,#1a1a1a);margin-bottom:8px">Are you sure?</div><div style="font-size:0.88rem;color:var(--ink-muted,#666);margin-bottom:24px;line-height:1.5">${message}</div><div style="display:flex;gap:10px;justify-content:center"><button id="cmCancel" style="padding:10px 24px;border-radius:10px;border:1.5px solid var(--border-dark,#ccc);background:transparent;font-size:0.9rem;font-weight:600;cursor:pointer;color:var(--ink,#1a1a1a)">Cancel</button><button id="cmConfirm" style="padding:10px 24px;border-radius:10px;border:none;background:${confirmColor};color:#fff;font-size:0.9rem;font-weight:700;cursor:pointer">${confirmLabel}</button></div></div>`;
    document.body.appendChild(modal);
    if (!document.getElementById('cmKeyframes')) { const s = document.createElement('style'); s.id = 'cmKeyframes'; s.textContent = '@keyframes cmIn{from{opacity:0;transform:scale(.93)}to{opacity:1;transform:scale(1)}}'; document.head.appendChild(s); }
    const close = () => modal.remove();
    modal.querySelector('#cmCancel').addEventListener('click', close); modal.addEventListener('click', e => { if (e.target === modal) close(); }); document.addEventListener('keydown', function esc(e) { if (e.key === 'Escape') { close(); document.removeEventListener('keydown', esc); } }); modal.querySelector('#cmConfirm').addEventListener('click', async () => { close(); await onConfirm(); });
  }
  function attachCommentHandlers(root) {
    root.querySelectorAll('.reply-btn').forEach(btn => { btn.addEventListener('click', () => { const cid = btn.dataset.commentId; const name = btn.dataset.authorName; document.getElementById('parentCommentId').value = cid; const ind = document.getElementById('replyIndicator'); ind.querySelector('span').textContent = '↩ Replying to ' + name; ind.style.display = 'flex'; document.getElementById('commentText').focus(); }); });
    root.querySelectorAll('.comment-like-btn').forEach(btn => {
      btn.addEventListener('click', async () => {
        if (btn.dataset.likePending === '1') return;
        btn.dataset.likePending = '1';

        try {
          const fd = new FormData();
          fd.append('action', 'like_comment');
          fd.append('comment_id', btn.dataset.commentId);

          const r = await fetch('<?= SITE_URL ?>/actions/comment.php', { method: 'POST', body: fd });
          const d = await r.json();

          if (d.success) {
            const count = btn.querySelector('.comment-like-count');
            if (count) count.textContent = d.likes;

            const isLiked = !!d.liked;
            btn.classList.toggle('comment-liked', isLiked);
            btn.setAttribute('aria-pressed', isLiked ? 'true' : 'false');

            const ic = btn.querySelector('i');
            if (ic) {
              ic.classList.toggle('fa-solid', isLiked);
              ic.classList.toggle('fa-regular', !isLiked);
            }
          } else if (d.message) {
            showMsg(errorBox, d.message, 'error');
          }
        } catch (err) {
          showMsg(errorBox, 'Could not update the reaction. Please try again.', 'error');
        } finally {
          delete btn.dataset.likePending;
        }
      });
    });
    root.querySelectorAll('.comment-block-btn').forEach(btn => { btn.addEventListener('click', () => { showCommentModal('Hide this comment from all visitors?', 'Hide', '#92400e', async () => { const fd = new FormData(); fd.append('action', 'block_comment'); fd.append('comment_id', btn.dataset.commentId); fd.append('csrf_token', document.getElementById('csrfToken')?.value || ''); const r = await fetch('<?= SITE_URL ?>/actions/comment.php', { method: 'POST', body: fd }); const d = await r.json(); if (d.success) { const item = btn.closest('.comment-item'); item.style.transition = 'all .4s'; item.style.opacity = '0'; setTimeout(() => { item.remove(); updateCommentCount(-1); }, 400); } }); }); });
    root.querySelectorAll('.comment-delete-btn').forEach(btn => { btn.addEventListener('click', () => { showCommentModal('Delete this comment permanently? This cannot be undone.', 'Delete', '#e74c3c', async () => { const fd = new FormData(); fd.append('action', 'delete_comment'); fd.append('comment_id', btn.dataset.commentId); fd.append('csrf_token', document.getElementById('csrfToken')?.value || ''); const r = await fetch('<?= SITE_URL ?>/actions/comment.php', { method: 'POST', body: fd }); const d = await r.json(); if (d.success) { const item = btn.closest('.comment-item'); item.style.transition = 'all .4s'; item.style.opacity = '0'; setTimeout(() => { item.remove(); updateCommentCount(-1); }, 400); } }); }); });
  }
  attachCommentHandlers(document);
})();
</script>

<?php if(!empty($related_posts)): ?>
<section class="section section-alt">
  <div class="container">
    <div class="section-header">
      <div><div class="section-label">Keep Reading</div><h2 class="section-title">Related Articles</h2></div>
    </div>
    <div class="related-posts-grid">
      <?php foreach($related_posts as $rp): ?>
      <article class="post-card">
        <div class="post-card-image">
          <?php if($rp['featured_image']): ?><img src="<?= UPLOADS_URL . $rp['featured_image'] ?>" alt="<?= htmlspecialchars($rp['title']) ?>" loading="lazy" /><?php else: ?><div class="post-card-image-placeholder">📄</div><?php endif; ?>
        </div>
        <div class="post-card-body">
          <div class="post-card-meta">
            <?php if($rp['cat_name']): ?><span class="post-card-cat"><?= htmlspecialchars($rp['cat_name']) ?></span><?php endif; ?>
            <span><?= readingTime($rp['content']) ?></span>
          </div>
          <h3 class="post-card-title"><a href="post.php?slug=<?= $rp['slug'] ?>"><?= htmlspecialchars($rp['title']) ?></a></h3>
          <p class="post-card-excerpt"><?= htmlspecialchars(substr(strip_tags($rp['excerpt'] ?? $rp['content']), 0, 100)) ?>...</p>
          <div class="post-card-footer">
            <span style="font-size:0.82rem;color:var(--ink-muted)"><?= timeAgo($rp['created_at']) ?></span>
            <span style="font-size:0.82rem;color:var(--ink-faint)">👁️ <?= number_format($rp['views']) ?></span>
          </div>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>
