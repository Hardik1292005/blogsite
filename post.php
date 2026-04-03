<?php
require_once 'config/database.php';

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

    if (!$post_id) {
        echo json_encode(['success' => false, 'message' => 'Invalid post.']); exit;
    }
    if (strlen($comment_text) < 1) {
        echo json_encode(['success' => false, 'message' => 'Comment cannot be empty.']); exit;
    }

    $post_row = $conn->query("SELECT id, author_id FROM posts WHERE id=$post_id AND status='published'")->fetch_assoc();
    if (!$post_row) {
        echo json_encode(['success' => false, 'message' => 'Post not found.']); exit;
    }

    $safe = $conn->real_escape_string($comment_text);
    $par  = $parent_id ?: 'NULL';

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

    // ── Notify post author about new comment ──────────────────────────────────
    try {
        require_once __DIR__ . '/includes/notify.php';
        $post_info      = $conn->query("SELECT p.title, p.slug, p.author_id FROM posts p WHERE p.id=$post_id")->fetch_assoc();
        $commenter_name = isLoggedIn() ? ($conn->query("SELECT name FROM users WHERE id=".(int)$_SESSION['user_id'])->fetch_assoc()['name'] ?? 'Someone') : ($gname ?? 'Guest');
        $preview        = mb_substr(strip_tags($comment_text), 0, 60);
        $post_link      = SITE_URL . '/post.php?slug=' . urlencode($post_info['slug'] ?? '') . '#comments';
        $pt             = mb_substr($post_info['title'] ?? '', 0, 50);

        if ($post_info && (int)$post_info['author_id'] !== (isLoggedIn() ? (int)$_SESSION['user_id'] : 0)) {
            notify($conn, (int)$post_info['author_id'], 'new_comment',
                '💬 New Comment on "' . $pt . '"',
                $commenter_name . ': "' . $preview . '"',
                $post_link
            );
        }
        if ($parent_id) {
            $parent_author = $conn->query("SELECT user_id FROM comments WHERE id=$parent_id")->fetch_assoc();
            $cur_uid = isLoggedIn() ? (int)$_SESSION['user_id'] : 0;
            if ($parent_author && $parent_author['user_id']
                && (int)$parent_author['user_id'] !== ($post_info['author_id'] ?? 0)
                && (int)$parent_author['user_id'] !== $cur_uid) {
                notify($conn, (int)$parent_author['user_id'], 'new_comment',
                    '↩️ Reply to your comment',
                    $commenter_name . ' replied: "' . $preview . '"',
                    $post_link
                );
            }
        }
    } catch (Exception $e) {}

    // FIX: Avatar size matches .comment-avatar container (44px)
    $avatar_html = $avatar
        ? '<img src="'.htmlspecialchars($avatar).'" style="width:44px;height:44px;min-width:44px;object-fit:cover;object-position:center;border-radius:50%;display:block">'
        : $initial;

    $is_moderator = isLoggedIn() && (isAdmin() || isEditor() || (int)$post_row['author_id'] === (int)($_SESSION['user_id'] ?? 0));
    $is_own       = isLoggedIn();

    $hide_btn   = $is_moderator ? '<button class="comment-action-btn comment-block-btn" data-comment-id="'.$new_id.'" style="color:var(--brown-dark)"><i class="fa-solid fa-eye-slash"></i> Hide</button>' : '';
    $delete_btn = ($is_moderator || $is_own) ? '<button class="comment-delete-btn comment-action-btn" data-comment-id="'.$new_id.'" style="color:#c0392b"><i class="fa-solid fa-trash"></i> Delete</button>' : '';
    $mod = $hide_btn . $delete_btn;

    $reply_cls   = $parent_id ? 'reply' : '';
    $reply_style = $parent_id ? 'margin-top:16px;' : '';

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
    <p class="comment-text">'.nl2br(htmlspecialchars($comment_text)).'</p>
    <div class="comment-actions">
      <button class="comment-action-btn reply-btn" data-comment-id="'.$new_id.'" data-author-name="'.$author.'"><i class="fa-solid fa-reply"></i> Reply</button>
      <button class="comment-like-btn comment-action-btn" data-comment-id="'.$new_id.'"><i class="fa-regular fa-thumbs-up"></i> <span class="comment-like-count">0</span></button>
      '.$mod.'
    </div>
    <div class="comment-replies"></div>
  </div>
</div>';

    echo json_encode([
        'success'    => true,
        'message'    => 'Your comment has been posted!',
        'html'       => $html,
        'comment_id' => $new_id,
        'parent_id'  => $parent_id,
        'new_token'  => csrfToken(),
    ]);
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

// ── Membership paywall check ──────────────────────────────────────────────────
$post_author_id   = (int)$post['author_id'];
$is_members_only  = !empty($post['is_members_only']);
$viewer_is_member = false;
$membership_plan  = null;

if ($is_members_only) {
    $conn->query("CREATE TABLE IF NOT EXISTS membership_plans (
        id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL UNIQUE,
        title VARCHAR(200), description TEXT, price DECIMAL(10,2), currency VARCHAR(10) DEFAULT 'INR',
        upi_id VARCHAR(200), benefits TEXT, is_active TINYINT(1) DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    $conn->query("CREATE TABLE IF NOT EXISTS membership_subscriptions (
        id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL, subscriber_id INT NOT NULL,
        plan_id INT NOT NULL, status ENUM('pending','active','expired','cancelled') DEFAULT 'pending',
        amount_paid DECIMAL(10,2), payment_ref VARCHAR(300), payment_method VARCHAR(100),
        started_at DATETIME, expires_at DATETIME, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_sub (author_id, subscriber_id)
    )");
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

$comments_q = $conn->query("
  SELECT cm.*, u.name as user_name, u.profile_image as user_img
  FROM comments cm LEFT JOIN users u ON cm.user_id=u.id
  WHERE cm.post_id={$post['id']} AND cm.status='approved' AND cm.parent_id IS NULL
  ORDER BY cm.created_at DESC
");
$comments = [];
while ($c = $comments_q->fetch_assoc()) {
    $replies_q = $conn->query("
      SELECT cm.*, u.name as user_name FROM comments cm LEFT JOIN users u ON cm.user_id=u.id
      WHERE cm.post_id={$post['id']} AND cm.status='approved' AND cm.parent_id={$c['id']}
      ORDER BY cm.created_at ASC
    ");
    $c['replies'] = [];
    while ($r = $replies_q->fetch_assoc()) $c['replies'][] = $r;
    $comments[] = $c;
}

$active_member_ids = [];
$_mem_q = $conn->query("SELECT subscriber_id FROM membership_subscriptions WHERE author_id={$post['author_id']} AND status='active'");
if ($_mem_q) while ($_m = $_mem_q->fetch_assoc()) $active_member_ids[] = (int)$_m['subscriber_id'];

$comment_count = $conn->query("SELECT COUNT(*) as c FROM comments WHERE post_id={$post['id']} AND status='approved'")->fetch_assoc()['c'];

$cat_id_for_related = (int)($post['category_id'] ?? 0);
$related_where = $cat_id_for_related
    ? "p.status='published' AND p.id<>{$post['id']} AND p.category_id=$cat_id_for_related"
    : "p.status='published' AND p.id<>{$post['id']}";
$related = $conn->query("
  SELECT p.id, p.title, p.slug, p.excerpt, p.content, p.featured_image, p.created_at, p.views,
         u.name as author_name, c.name as cat_name
  FROM posts p
  LEFT JOIN users u ON p.author_id=u.id
  LEFT JOIN categories c ON p.category_id=c.id
  WHERE $related_where
  ORDER BY p.views DESC LIMIT 3
");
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
<div class="post-cover-hero" style="
  position:relative;
  min-height:520px;
  display:flex;
  flex-direction:column;
  justify-content:flex-end;
  overflow:hidden;
  background:#0d1117;
">
  <?php if($post['featured_image']): ?>
  <!-- Full-bleed background image -->
  <div style="
    position:absolute;inset:0;
    background:url('<?= UPLOADS_URL . htmlspecialchars($post['featured_image']) ?>') center/cover no-repeat;
    z-index:0;
  "></div>
  <!-- Dark gradient overlay — heavier at bottom for readability -->
  <div style="
    position:absolute;inset:0;
    background:linear-gradient(
      to bottom,
      rgba(0,0,0,0.18) 0%,
      rgba(0,0,0,0.35) 40%,
      rgba(0,0,0,0.82) 85%,
      rgba(0,0,0,0.92) 100%
    );
    z-index:1;
  "></div>
  <?php else: ?>
  <!-- No image — use brand gradient -->
  <div style="position:absolute;inset:0;background:linear-gradient(135deg,#1a2e1a 0%,#2d4a2d 50%,#1e3a1e 100%);z-index:0"></div>
  <?php endif; ?>

  <!-- Content layer -->
  <div style="position:relative;z-index:2;padding:60px 0 48px">
    <div class="container-sm">

      <!-- Back link -->
      <a href="blog.php" style="
        display:inline-flex;align-items:center;gap:7px;
        background:rgba(255,255,255,0.12);
        border:1px solid rgba(255,255,255,0.22);
        backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);
        color:rgba(255,255,255,0.88);
        font-size:0.82rem;font-weight:600;
        padding:7px 16px;border-radius:100px;
        text-decoration:none;
        transition:background .15s,border-color .15s;
        margin-bottom:28px;
      "
      onmouseover="this.style.background='rgba(255,255,255,0.2)'" onmouseout="this.style.background='rgba(255,255,255,0.12)'">
        ← Back to all articles
      </a>

      <!-- Category + members badge -->
      <div style="display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:16px">
        <?php if($post['cat_name']): ?>
        <a href="category.php?slug=<?= $post['cat_slug'] ?>" style="
          display:inline-flex;align-items:center;gap:5px;
          background:var(--pistachio-dark);color:#fff;
          font-size:0.72rem;font-weight:700;letter-spacing:0.07em;text-transform:uppercase;
          padding:5px 14px;border-radius:100px;text-decoration:none;
          transition:opacity .15s;
        "><?= htmlspecialchars($post['cat_icon'] ?? '') ?> <?= htmlspecialchars($post['cat_name']) ?></a>
        <?php endif; ?>
        <span style="color:rgba(255,255,255,0.65);font-size:0.82rem">📖 <?= readingTime($post['content']) ?></span>
        <?php if($is_members_only): ?>
        <span style="display:inline-flex;align-items:center;gap:5px;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:4px 12px 4px 8px;border-radius:100px;font-size:0.75rem;font-weight:700">
          <i class="fa-solid fa-star" style="font-size:0.65rem"></i> Members Only
        </span>
        <?php endif; ?>
      </div>

      <!-- Title -->
      <h1 style="
        font-family:var(--font-display);
        font-size:clamp(1.8rem,4.5vw,3rem);
        font-weight:800;
        color:#fff;
        line-height:1.2;
        margin:0 0 14px;
        text-shadow:0 2px 12px rgba(0,0,0,0.4);
        max-width:780px;
      "><?= htmlspecialchars($post['title']) ?></h1>

      <!-- Excerpt -->
      <?php if(!empty($post['excerpt'])): ?>
      <p style="
        color:rgba(255,255,255,0.75);
        font-size:1rem;
        line-height:1.6;
        margin:0 0 24px;
        max-width:620px;
      "><?= htmlspecialchars(strip_tags($post['excerpt'])) ?></p>
      <?php endif; ?>

      <!-- Author row + stats -->
      <div style="display:flex;align-items:center;flex-wrap:wrap;gap:16px">
        <!-- Author -->
        <a href="author.php?id=<?= $post['author_id'] ?>" style="display:flex;align-items:center;gap:10px;text-decoration:none">
          <div style="width:40px;height:40px;min-width:40px;border-radius:50%;overflow:hidden;border:2px solid rgba(255,255,255,0.5);flex-shrink:0;background:var(--pistachio);display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700">
            <?php if($post['author_image']): ?>
            <img src="<?= UPLOADS_URL . htmlspecialchars($post['author_image']) ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block" alt="" />
            <?php else: ?>
            <?= strtoupper(substr($post['author_name'] ?? 'A', 0, 1)) ?>
            <?php endif; ?>
          </div>
          <div>
            <div style="color:#fff;font-weight:600;font-size:0.9rem"><?= htmlspecialchars($post['author_name'] ?? 'Admin') ?></div>
            <div style="color:rgba(255,255,255,0.6);font-size:0.75rem"><?= date('F j, Y', strtotime($post['created_at'])) ?></div>
          </div>
        </a>

        <!-- Stats pills -->
        <div style="display:flex;align-items:center;gap:10px;margin-left:auto;flex-wrap:wrap">
          <span style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.2);backdrop-filter:blur(6px);color:rgba(255,255,255,0.88);padding:5px 14px;border-radius:100px;font-size:0.8rem;font-weight:600">
            👁️ <?= number_format($post['views']) ?> views
          </span>
          <!-- Like button -->
          <button id="postLikeBtn" class="like-btn <?= $user_liked ? 'liked' : '' ?>"
            data-post-id="<?= $post['id'] ?>" data-liked="<?= $user_liked ? '1' : '0' ?>"
            style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.2);backdrop-filter:blur(6px);color:rgba(255,255,255,0.88);padding:5px 14px;border-radius:100px;font-size:0.8rem;font-weight:600;cursor:pointer;transition:all .15s;<?= $user_liked ? 'background:rgba(231,76,124,0.3);border-color:rgba(231,76,124,0.6);color:#ff8fb3' : '' ?>">
            <i id="likeIcon" class="fa-<?= $user_liked ? 'solid' : 'regular' ?> fa-heart" style="<?= $user_liked ? 'color:#ff8fb3' : '' ?>"></i>
            <span id="likeCount"><?= $post['likes'] ?></span> likes
          </button>
          <!-- Save button -->
          <button id="postSaveBtn" class="like-btn <?= $user_saved ? 'saved' : '' ?>"
            data-post-id="<?= $post['id'] ?>" data-saved="<?= $user_saved ? '1' : '0' ?>"
            title="<?= $user_saved ? 'Unsave post' : 'Save post' ?>"
            style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.2);backdrop-filter:blur(6px);color:rgba(255,255,255,0.88);padding:5px 14px;border-radius:100px;font-size:0.8rem;font-weight:600;cursor:pointer;transition:all .15s;<?= $user_saved ? 'background:rgba(87,173,87,0.3);border-color:rgba(87,173,87,0.6);color:#7dd87d' : '' ?>">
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
      const setLike  = (liked) => {
        likeBtn.dataset.liked     = liked ? '1' : '0';
        likeIcon.className        = liked ? 'fa-solid fa-heart' : 'fa-regular fa-heart';
        likeBtn.style.background  = liked ? 'rgba(231,76,124,0.3)' : 'rgba(255,255,255,0.12)';
        likeBtn.style.borderColor = liked ? 'rgba(231,76,124,0.6)' : 'rgba(255,255,255,0.2)';
        likeBtn.style.color       = liked ? '#ff8fb3' : 'rgba(255,255,255,0.88)';
        likeIcon.style.color      = liked ? '#ff8fb3' : '';
      };
      setLike(!wasLiked);
      likeBtn.style.transform = 'scale(1.12)';
      setTimeout(() => likeBtn.style.transform = 'scale(1)', 180);
      try {
        const fd = new FormData();
        fd.append('post_id', postId); fd.append('action', 'like');
        const res  = await fetch(LIKE_URL, { method: 'POST', body: fd });
        const data = await res.json();
        if (data.success) { setLike(data.liked); if (likeCount) likeCount.textContent = data.likes; }
        else if (data.login) { setLike(wasLiked); window.location.href = LOGIN_URL; }
        else setLike(wasLiked);
      } catch (e) { setLike(wasLiked); }
    });
  }

  const saveBtn  = document.getElementById('postSaveBtn');
  const saveIcon = document.getElementById('saveIcon');

  if (saveBtn) {
    saveBtn.addEventListener('click', async () => {
      const postId   = saveBtn.dataset.postId;
      const wasSaved = saveBtn.dataset.saved === '1';
      const setSave  = (saved) => {
        saveBtn.dataset.saved     = saved ? '1' : '0';
        saveIcon.className        = saved ? 'fa-solid fa-bookmark' : 'fa-regular fa-bookmark';
        saveBtn.title             = saved ? 'Unsave post' : 'Save post';
        saveBtn.style.background  = saved ? 'rgba(87,173,87,0.3)' : 'rgba(255,255,255,0.12)';
        saveBtn.style.borderColor = saved ? 'rgba(87,173,87,0.6)' : 'rgba(255,255,255,0.2)';
        saveBtn.style.color       = saved ? '#7dd87d' : 'rgba(255,255,255,0.88)';
        saveIcon.style.color      = saved ? '#7dd87d' : '';
        saveBtn.textContent       = '';
        saveBtn.insertAdjacentHTML('afterbegin', '<i id="saveIcon" class="fa-' + (saved ? 'solid' : 'regular') + ' fa-bookmark" style="color:' + (saved ? '#7dd87d' : '') + '"></i> ' + (saved ? 'Saved' : 'Save'));
      };
      setSave(!wasSaved);
      saveBtn.style.transform = 'scale(1.12)';
      setTimeout(() => saveBtn.style.transform = 'scale(1)', 180);
      try {
        const fd = new FormData();
        fd.append('post_id', postId); fd.append('action', 'save');
        const res  = await fetch(SAVE_URL, { method: 'POST', body: fd });
        const data = await res.json();
        if (data.success) setSave(data.saved);
        else if (data.login) { setSave(wasSaved); window.location.href = LOGIN_URL; }
        else setSave(wasSaved);
      } catch (e) { setSave(wasSaved); }
    });
  }
})();
</script>

  <div class="post-content">
    <?php if ($is_members_only && !$viewer_is_member): ?>
    <?php
      $teaser = strip_tags($post['content']);
      $teaser = mb_substr($teaser, 0, 300);
      $teaser = htmlspecialchars($teaser) . '…';
    ?>
    <p style="color:var(--ink-muted);line-height:1.9"><?= $teaser ?></p>
    <div style="position:relative;margin:0 -8px">
      <div style="height:80px;background:linear-gradient(transparent,#fff);margin-bottom:-4px;position:relative;z-index:1"></div>
      <div style="background:linear-gradient(160deg,#0f2710 0%,#1e4a1e 50%,#2d6a2d 100%);border-radius:24px;padding:48px 36px;text-align:center;color:#fff;position:relative;overflow:hidden">
        <div style="position:absolute;top:-40px;right:-40px;width:180px;height:180px;border-radius:50%;background:rgba(255,255,255,.05)"></div>
        <div style="position:absolute;bottom:-30px;left:-30px;width:120px;height:120px;border-radius:50%;background:rgba(255,255,255,.05)"></div>
        <div style="display:flex;align-items:center;justify-content:center;width:56px;height:56px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 4px 14px rgba(217,119,6,.5);border:3px solid #fff;margin:0 auto 12px;"><i class="fa-solid fa-star" style="font-size:1.2rem;color:#fff;"></i></div>
        <h3 style="font-size:1.5rem;font-weight:800;margin:0 0 10px;color:#fff;">This is a Members-Only Post</h3>
        <p style="opacity:.8;font-size:0.95rem;margin:0 0 24px;max-width:400px;margin-left:auto;margin-right:auto;line-height:1.6">
          Join <?= htmlspecialchars($post['author_name']) ?>'s membership to read the full article and get access to all exclusive content.
        </p>
        <?php if ($membership_plan): ?>
        <div style="display:inline-block;background:rgba(255,255,255,.12);border-radius:14px;padding:14px 28px;margin-bottom:28px">
          <div style="font-size:0.8rem;opacity:.7;text-transform:uppercase;letter-spacing:.08em">Membership Plan</div>
          <div style="font-size:1.6rem;font-weight:800;margin-top:4px">₹<?= number_format($membership_plan['price'],0) ?><span style="font-size:0.9rem;font-weight:400;opacity:.8">/month</span></div>
          <?php if ($membership_plan['title']): ?>
          <div style="font-size:0.85rem;opacity:.8;margin-top:2px"><?= htmlspecialchars($membership_plan['title']) ?></div>
          <?php endif; ?>
        </div><br>
        <?php endif; ?>
        <?php if (!isLoggedIn()): ?>
          <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
            <a href="<?= SITE_URL ?>/login.php?redirect=<?= urlencode(SITE_URL.'/post.php?slug='.$post['slug']) ?>" style="background:#fff;color:#1e3a1e;padding:13px 28px;border-radius:100px;font-weight:700;text-decoration:none;font-size:0.95rem">Login to Continue</a>
            <?php if ($membership_plan): ?>
            <a href="<?= SITE_URL ?>/membership-checkout.php?author=<?= $post_author_id ?>" style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:13px 28px;border-radius:100px;font-weight:700;text-decoration:none;font-size:0.95rem"><span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;min-width:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;flex-shrink:0;" title="Member"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span> Become a Member</a>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <?php if ($membership_plan): ?>
          <a href="<?= SITE_URL ?>/membership-checkout.php?author=<?= $post_author_id ?>" style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;padding:14px 32px;border-radius:100px;font-weight:700;text-decoration:none;font-size:1rem;display:inline-block"><span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;min-width:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;flex-shrink:0;" title="Member"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span> Join for ₹<?= number_format($membership_plan['price'],0) ?>/month →</a>
          <?php else: ?>
          <p style="opacity:.7">Contact the author to request access.</p>
          <?php endif; ?>
        <?php endif; ?>
      </div>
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
      <button class="share-btn" onclick="navigator.clipboard.writeText(window.location.href).then(()=>this.title='Copied!')" title="Copy link"><i class="fa-solid fa-link"></i></button>
    </div>
  </div>

  <!-- Author Bio -->
  <div style="background:var(--pistachio-pale);border-radius:var(--radius-md);padding:32px;display:flex;gap:20px;align-items:flex-start;margin-bottom:60px">
    <div class="author-avatar" style="width:64px;height:64px;min-width:64px;border-radius:50%;overflow:hidden;flex-shrink:0;display:flex;align-items:center;justify-content:center;font-size:1.5rem">
      <?php if($post['author_image']): ?>
      <img src="<?= UPLOADS_URL . $post['author_image'] ?>" alt="<?= htmlspecialchars($post['author_name']) ?>" style="width:64px;height:64px;min-width:64px;object-fit:cover;object-position:center;border-radius:50%;display:block" />
      <?php else: ?>
      <?= strtoupper(substr($post['author_name'] ?? 'A', 0, 1)) ?>
      <?php endif; ?>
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
      <div id="replyIndicator" style="display:none;align-items:center;gap:10px;background:var(--pistachio-pale);padding:8px 16px;border-radius:var(--radius-sm);margin-bottom:16px;font-size:0.88rem;color:var(--pistachio-dark)">
        <span></span>
        <button id="cancelReply" style="background:none;border:none;cursor:pointer;color:var(--ink-faint);margin-left:auto;font-size:1rem">✕</button>
      </div>
      <h3 class="comment-form-title">Leave a Comment</h3>
      <?php if(!isLoggedIn()): ?>
      <div class="alert alert-info" style="margin-bottom:20px;font-size:0.9rem">
        💡 <a href="login.php" style="color:var(--pistachio-dark);font-weight:600">Login</a> to comment with your profile, or fill in your details below.
      </div>
      <?php endif; ?>
      <div id="commentError" style="display:none;margin-bottom:16px" class="flash flash-error"></div>
      <form id="commentForm">
        <input type="hidden" name="action"     value="comment">
        <input type="hidden" name="csrf_token" id="csrfToken" value="<?= csrfToken() ?>">
        <input type="hidden" name="parent_id"  id="parentCommentId" value="">
        <input type="hidden" name="post_id"    value="<?= $post['id'] ?>">
        <?php if(!isLoggedIn()): ?>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Name *</label>
            <input type="text" name="guest_name" class="form-input" placeholder="Your name" required />
          </div>
          <div class="form-group">
            <label class="form-label">Email</label>
            <input type="email" name="guest_email" class="form-input" placeholder="your@email.com" />
          </div>
        </div>
        <?php endif; ?>
        <div class="form-group">
          <label class="form-label">Comment *</label>
          <textarea id="commentText" name="comment" class="form-textarea" placeholder="Share your thoughts..." required></textarea>
        </div>
        <button type="submit" id="commentSubmitBtn" class="btn btn-primary">
          <i class="fa-solid fa-paper-plane"></i> Post Comment
        </button>
      </form>
    </div>

    <div style="border-top:2px solid var(--border);margin:28px 0 20px"></div>

    <div id="commentsScroll" style="max-height:520px;overflow-y:auto;padding-right:6px">
    <div id="commentsList">
    <?php foreach($comments as $c): ?>
    <div class="comment-item" id="comment-<?= $c['id'] ?>">
      <div class="comment-avatar">
        <?php if(isset($c['user_img']) && $c['user_img']): ?>
        <img src="<?= UPLOADS_URL . $c['user_img'] ?>" alt="" style="width:44px;height:44px;min-width:44px;object-fit:cover;object-position:center;border-radius:50%;display:block" />
        <?php else: ?>
        <?= strtoupper(substr($c['user_name'] ?? $c['guest_name'] ?? 'A', 0, 1)) ?>
        <?php endif; ?>
      </div>
      <div class="comment-body">
        <div class="comment-header">
          <span class="comment-author"><?= htmlspecialchars($c['user_name'] ?? $c['guest_name'] ?? 'Anonymous') ?></span>
          <?php if (isset($c['user_id']) && in_array((int)$c['user_id'], $active_member_ids)): ?>
          <span class="member-badge" title="Member" style="display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;min-width:20px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 2px 6px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;border:2px solid #fff;"><i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff;line-height:1;"></i></span>
          <?php endif; ?>
          <span class="comment-date"><?= timeAgo($c['created_at']) ?></span>
        </div>
        <p class="comment-text"><?= nl2br(htmlspecialchars($c['comment'])) ?></p>
        <div class="comment-actions">
          <button class="comment-action-btn reply-btn" data-comment-id="<?= $c['id'] ?>" data-author-name="<?= htmlspecialchars($c['user_name'] ?? $c['guest_name'] ?? 'them') ?>">
            <i class="fa-solid fa-reply"></i> Reply
          </button>
          <button class="comment-like-btn comment-action-btn" data-comment-id="<?= $c['id'] ?>">
            <i class="fa-regular fa-thumbs-up"></i> <span class="comment-like-count"><?= $c['likes'] ?></span>
          </button>
          <?php
          $is_moderator     = isLoggedIn() && (isAdmin() || isEditor() || (int)$post['author_id'] === (int)$_SESSION['user_id']);
          $is_comment_owner = isLoggedIn() && isset($c['user_id']) && (int)$c['user_id'] === (int)$_SESSION['user_id'];
          ?>
          <?php if($is_moderator): ?>
          <button class="comment-action-btn comment-block-btn" data-comment-id="<?= $c['id'] ?>" style="color:var(--brown-dark)" title="Hide comment">
            <i class="fa-solid fa-eye-slash"></i> Hide
          </button>
          <?php endif; ?>
          <?php if($is_moderator || $is_comment_owner): ?>
          <button class="comment-delete-btn comment-action-btn" data-comment-id="<?= $c['id'] ?>" style="color:#c0392b" title="Delete comment">
            <i class="fa-solid fa-trash"></i> Delete
          </button>
          <?php endif; ?>
        </div>
        <div class="comment-replies">
        <?php foreach($c['replies'] as $r): ?>
        <div class="comment-item reply" id="comment-<?= $r['id'] ?>" style="margin-top:16px;padding-left:0">
          <div class="comment-avatar" style="background:var(--brown-light);color:var(--brown-dark)">
            <?= strtoupper(substr($r['user_name'] ?? 'A', 0, 1)) ?>
          </div>
          <div class="comment-body">
            <div class="comment-header">
              <span class="comment-author"><?= htmlspecialchars($r['user_name'] ?? 'Anonymous') ?></span>
              <?php if (isset($r['user_id']) && in_array((int)$r['user_id'], $active_member_ids)): ?>
              <span class="member-badge" title="Member" style="display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;min-width:20px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 2px 6px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;border:2px solid #fff;"><i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff;line-height:1;"></i></span>
              <?php endif; ?>
              <span class="comment-date"><?= timeAgo($r['created_at']) ?></span>
            </div>
            <p class="comment-text"><?= nl2br(htmlspecialchars($r['comment'])) ?></p>
            <div class="comment-actions">
              <?php
              $r_is_mod   = isLoggedIn() && (isAdmin() || isEditor() || (int)$post['author_id'] === (int)$_SESSION['user_id']);
              $r_is_owner = isLoggedIn() && isset($r['user_id']) && (int)$r['user_id'] === (int)$_SESSION['user_id'];
              ?>
              <?php if ($r_is_mod): ?>
              <button class="comment-action-btn comment-block-btn" data-comment-id="<?= $r['id'] ?>" style="color:var(--brown-dark)" title="Hide reply">
                <i class="fa-solid fa-eye-slash"></i> Hide
              </button>
              <?php endif; ?>
              <?php if ($r_is_mod || $r_is_owner): ?>
              <button class="comment-delete-btn comment-action-btn" data-comment-id="<?= $r['id'] ?>" style="color:#c0392b" title="Delete reply">
                <i class="fa-solid fa-trash"></i> Delete
              </button>
              <?php endif; ?>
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
    <div id="commentsEmptyState" style="text-align:center;padding:40px;color:var(--ink-muted);background:var(--cream);border-radius:var(--radius-md)">
      <div style="font-size:2.5rem;margin-bottom:12px">💭</div>
      <p>No comments yet. Be the first to share your thoughts!</p>
    </div>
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

  // Cancel reply
  const cancelReply = document.getElementById('cancelReply');
  if (cancelReply) {
    cancelReply.addEventListener('click', () => {
      document.getElementById('parentCommentId').value = '';
      document.getElementById('replyIndicator').style.display = 'none';
    });
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = form.querySelector('#commentText').value.trim();
    if (text.length < 1) { showMsg(errorBox, '⚠️ Comment cannot be empty.', 'error'); return; }

    submitBtn.disabled = true;
    submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Posting…';
    errorBox.style.display = 'none';

    try {
      const fd  = new FormData(form);
      const res = await fetch('post.php?slug=<?= urlencode($post['slug']) ?>', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: fd
      });
      const data = await res.json();

      if (data.success) {
        document.getElementById('csrfToken').value = data.new_token;
        const parentId = parseInt(form.querySelector('#parentCommentId').value) || 0;
        if (parentId) {
          const parentEl = document.getElementById('comment-' + parentId);
          if (parentEl) {
            let repliesWrap = parentEl.querySelector('.comment-replies');
            if (!repliesWrap) {
              repliesWrap = document.createElement('div');
              repliesWrap.className = 'comment-replies';
              parentEl.querySelector('.comment-body').appendChild(repliesWrap);
            }
            repliesWrap.insertAdjacentHTML('beforeend', data.html);
          } else {
            commentList.insertAdjacentHTML('afterbegin', data.html);
          }
        } else {
          if (emptyState) emptyState.style.display = 'none';
          commentList.insertAdjacentHTML('afterbegin', data.html);
        }

        const newComment = document.getElementById('comment-' + data.comment_id);
        if (newComment) {
          requestAnimationFrame(() => { newComment.style.opacity = '1'; newComment.style.transform = 'translateY(0)'; });
          attachCommentHandlers(newComment);
          setTimeout(() => {
            const scrollWrap = document.getElementById('commentsScroll');
            if (scrollWrap) scrollWrap.scrollTo({ top: 0, behavior: 'smooth' });
            else newComment.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }, 100);
        }

        updateCommentCount(+1);
        form.querySelector('#commentText').value = '';
        form.querySelector('#parentCommentId').value = '';
        document.getElementById('replyIndicator').style.display = 'none';
      } else {
        showMsg(errorBox, '⚠️ ' + (data.message || 'Could not post comment.'), 'error');
      }
    } catch (err) {
      showMsg(errorBox, '⚠️ Network error. Please try again.', 'error');
    }

    submitBtn.disabled = false;
    submitBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Post Comment';
  });

  function showMsg(el, msg, type) {
    el.innerHTML = msg;
    el.style.display = 'block';
    setTimeout(() => { el.style.transition = 'opacity .5s'; el.style.opacity = '0'; setTimeout(() => { el.style.display = 'none'; el.style.opacity = '1'; }, 500); }, 4000);
  }

  function updateCommentCount(delta) {
    document.querySelectorAll('.comment-count-display').forEach(el => {
      el.textContent = Math.max(0, (parseInt(el.textContent) || 0) + delta);
    });
    const wordEl = document.querySelector('.comment-word');
    if (wordEl) {
      const total = parseInt(document.querySelector('.comment-count-display')?.textContent) || 0;
      wordEl.textContent = total === 1 ? 'Comment' : 'Comments';
    }
  }

  // ── Custom modal — replaces browser confirm() ─────────────────────────────
  function showCommentModal(message, confirmLabel, confirmColor, onConfirm) {
    const old = document.getElementById('commentActionModal');
    if (old) old.remove();
    const modal = document.createElement('div');
    modal.id = 'commentActionModal';
    modal.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,0.45);backdrop-filter:blur(3px);display:flex;align-items:center;justify-content:center';
    modal.innerHTML = `
      <div style="background:var(--white,#fff);border-radius:18px;padding:36px 32px;max-width:380px;width:90%;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.2);animation:cmIn .18s ease">
        <div style="font-size:2.2rem;margin-bottom:14px">${confirmLabel === 'Delete' ? '🗑️' : '🙈'}</div>
        <div style="font-size:1rem;font-weight:700;color:var(--ink,#1a1a1a);margin-bottom:8px">Are you sure?</div>
        <div style="font-size:0.88rem;color:var(--ink-muted,#666);margin-bottom:24px;line-height:1.5">${message}</div>
        <div style="display:flex;gap:10px;justify-content:center">
          <button id="cmCancel" style="padding:10px 24px;border-radius:10px;border:1.5px solid var(--border-dark,#ccc);background:transparent;font-size:0.9rem;font-weight:600;cursor:pointer;color:var(--ink,#1a1a1a)">Cancel</button>
          <button id="cmConfirm" style="padding:10px 24px;border-radius:10px;border:none;background:${confirmColor};color:#fff;font-size:0.9rem;font-weight:700;cursor:pointer">${confirmLabel}</button>
        </div>
      </div>`;
    document.body.appendChild(modal);
    if (!document.getElementById('cmKeyframes')) {
      const s = document.createElement('style');
      s.id = 'cmKeyframes';
      s.textContent = '@keyframes cmIn{from{opacity:0;transform:scale(.93)}to{opacity:1;transform:scale(1)}}';
      document.head.appendChild(s);
    }
    const close = () => modal.remove();
    modal.querySelector('#cmCancel').addEventListener('click', close);
    modal.addEventListener('click', e => { if (e.target === modal) close(); });
    document.addEventListener('keydown', function esc(e) { if (e.key === 'Escape') { close(); document.removeEventListener('keydown', esc); } });
    modal.querySelector('#cmConfirm').addEventListener('click', async () => { close(); await onConfirm(); });
  }

  // ── Attach handlers to comment buttons ───────────────────────────────────
  function attachCommentHandlers(root) {
    root.querySelectorAll('.reply-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const cid  = btn.dataset.commentId;
        const name = btn.dataset.authorName;
        document.getElementById('parentCommentId').value = cid;
        const ind = document.getElementById('replyIndicator');
        ind.querySelector('span').textContent = '↩ Replying to ' + name;
        ind.style.display = 'flex';
        document.getElementById('commentText').focus();
      });
    });

    root.querySelectorAll('.comment-like-btn').forEach(btn => {
      btn.addEventListener('click', async () => {
        const fd = new FormData();
        fd.append('action', 'like_comment');
        fd.append('comment_id', btn.dataset.commentId);
        const r = await fetch('<?= SITE_URL ?>/actions/comment.php', { method: 'POST', body: fd });
        const d = await r.json();
        if (d.success) {
          btn.querySelector('.comment-like-count').textContent = d.likes;
          btn.classList.toggle('comment-liked', d.liked);
        }
      });
    });

    root.querySelectorAll('.comment-block-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        showCommentModal('Hide this comment from all visitors?', 'Hide', '#92400e', async () => {
          const fd = new FormData();
          fd.append('action', 'block_comment');
          fd.append('comment_id', btn.dataset.commentId);
          fd.append('csrf_token', document.getElementById('csrfToken')?.value || '');
          const r = await fetch('<?= SITE_URL ?>/actions/comment.php', { method: 'POST', body: fd });
          const d = await r.json();
          if (d.success) {
            const item = btn.closest('.comment-item');
            item.style.transition = 'all .4s'; item.style.opacity = '0';
            setTimeout(() => { item.remove(); updateCommentCount(-1); }, 400);
          }
        });
      });
    });

    root.querySelectorAll('.comment-delete-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        showCommentModal('Delete this comment permanently? This cannot be undone.', 'Delete', '#e74c3c', async () => {
          const fd = new FormData();
          fd.append('action', 'delete_comment');
          fd.append('comment_id', btn.dataset.commentId);
          fd.append('csrf_token', document.getElementById('csrfToken')?.value || '');
          const r = await fetch('<?= SITE_URL ?>/actions/comment.php', { method: 'POST', body: fd });
          const d = await r.json();
          if (d.success) {
            const item = btn.closest('.comment-item');
            item.style.transition = 'all .4s'; item.style.opacity = '0';
            setTimeout(() => { item.remove(); updateCommentCount(-1); }, 400);
          }
        });
      });
    });
  }

  // Attach to all existing comments on page load
  attachCommentHandlers(document);
})();
</script>

<!-- RELATED POSTS -->
<?php if(!empty($related_posts)): ?>
<section class="section section-alt">
  <div class="container">
    <div class="section-header">
      <div>
        <div class="section-label">Keep Reading</div>
        <h2 class="section-title">Related Articles</h2>
      </div>
    </div>
    <div class="related-posts-grid">
      <?php foreach($related_posts as $rp): ?>
      <article class="post-card">
        <div class="post-card-image">
          <?php if($rp['featured_image']): ?>
          <img src="<?= UPLOADS_URL . $rp['featured_image'] ?>" alt="<?= htmlspecialchars($rp['title']) ?>" loading="lazy" />
          <?php else: ?>
          <div class="post-card-image-placeholder">📄</div>
          <?php endif; ?>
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