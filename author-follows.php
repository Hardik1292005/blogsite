<?php
require_once 'config/database.php';

$author_id = (int)($_GET['id'] ?? 0);
$tab       = ($_GET['tab'] ?? 'followers') === 'following' ? 'following' : 'followers';

if (!$author_id) { header('Location: ' . SITE_URL . '/blog.php'); exit; }

// Validate author exists
$author = $conn->query("SELECT id, name, profile_image, role FROM users WHERE id=$author_id AND is_blocked=0")->fetch_assoc();
if (!$author || !in_array($author['role'], ['admin','editor','author'])) {
    header('Location: ' . SITE_URL . '/blog.php'); exit;
}

// Followers = people who follow this author
// Following = people this author follows
if ($tab === 'followers') {
    $users_q = $conn->query("
        SELECT u.id, u.name, u.profile_image, u.role, u.bio,
               COUNT(p.id) as post_count
        FROM author_follows af
        JOIN users u ON u.id = af.follower_id
        LEFT JOIN posts p ON p.author_id = u.id AND p.status = 'published'
        WHERE af.following_id = $author_id AND u.is_blocked = 0
        GROUP BY u.id
        ORDER BY u.name ASC
    ");
} else {
    $users_q = $conn->query("
        SELECT u.id, u.name, u.profile_image, u.role, u.bio,
               COUNT(p.id) as post_count
        FROM author_follows af
        JOIN users u ON u.id = af.following_id
        LEFT JOIN posts p ON p.author_id = u.id AND p.status = 'published'
        WHERE af.follower_id = $author_id AND u.is_blocked = 0
        GROUP BY u.id
        ORDER BY u.name ASC
    ");
}
$users = [];
if ($users_q) while ($r = $users_q->fetch_assoc()) $users[] = $r;

$followers_count = (int)$conn->query("SELECT COUNT(*) as c FROM author_follows WHERE following_id=$author_id")->fetch_assoc()['c'];
$following_count = (int)$conn->query("SELECT COUNT(*) as c FROM author_follows WHERE follower_id=$author_id")->fetch_assoc()['c'];

// Check if current user follows each person (for follow buttons)
$my_following = [];
if (isLoggedIn()) {
    $uid = (int)$_SESSION['user_id'];
    $mfq = $conn->query("SELECT following_id FROM author_follows WHERE follower_id=$uid");
    while ($r = $mfq->fetch_assoc()) $my_following[] = (int)$r['following_id'];
}

// Handle AJAX follow/unfollow
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    if (!isLoggedIn()) { echo json_encode(['error'=>'Login required']); exit; }
    $target  = (int)($_POST['author_id'] ?? 0);
    $current = (int)$_SESSION['user_id'];
    if ($target === $current || $target <= 0) { echo json_encode(['error'=>'Invalid']); exit; }
    if ($_POST['action'] === 'follow') {
        $conn->query("INSERT IGNORE INTO author_follows (follower_id, following_id) VALUES ($current, $target)");
        echo json_encode(['success'=>true,'following'=>true]);
    } else {
        $conn->query("DELETE FROM author_follows WHERE follower_id=$current AND following_id=$target");
        echo json_encode(['success'=>true,'following'=>false]);
    }
    exit;
}

$page_title = ($tab === 'followers' ? 'Followers' : 'Following') . ' — ' . $author['name'];
$extra_head = '<style>
.afl-page { max-width:900px; margin:0 auto; padding:40px 24px 80px; }
.afl-wrap { background:var(--white); border:1.5px solid var(--border); border-radius:18px; padding:28px 28px 24px; box-shadow:0 2px 16px rgba(0,0,0,0.06); }
.afl-topbar { display:flex; align-items:center; gap:14px; margin-bottom:28px; }
.afl-back { width:38px; height:38px; border-radius:50%; border:1.5px solid var(--border); display:flex; align-items:center; justify-content:center; color:var(--ink-muted); text-decoration:none; transition:all .15s; flex-shrink:0; font-size:0.88rem; }
.afl-back:hover { border-color:var(--pistachio-dark); color:var(--pistachio-dark); }
.afl-author-mini { display:flex; align-items:center; gap:10px; }
.afl-author-mini-avatar { width:40px; height:40px; border-radius:50%; background:var(--pistachio); color:#fff; display:flex; align-items:center; justify-content:center; font-weight:700; font-size:1rem; overflow:hidden; flex-shrink:0; text-decoration:none; }
.afl-author-mini-avatar img { width:100%; height:100%; object-fit:cover; }
.afl-author-mini-name { font-weight:700; font-size:0.97rem; color:var(--ink); }
.afl-author-mini-sub  { font-size:0.76rem; color:var(--ink-muted); }
.afl-tabs { display:flex; border-bottom:2px solid var(--border); margin-bottom:24px; }
.afl-tab { flex:1; text-align:center; padding:13px 0; font-size:0.9rem; font-weight:600; text-decoration:none; color:var(--ink-muted); border-bottom:2px solid transparent; margin-bottom:-2px; transition:all .15s; }
.afl-tab:hover { color:var(--ink); }
.afl-tab.active { color:var(--ink); border-bottom-color:var(--pistachio-dark); }
.afl-tab-count { display:inline-block; background:var(--cream); padding:1px 8px; border-radius:20px; font-size:0.75rem; margin-left:5px; font-weight:700; }
.afl-tab.active .afl-tab-count { background:var(--pistachio-pale); color:var(--pistachio-dark); }
.afl-user { display:flex; align-items:center; gap:14px; padding:14px 0; border-bottom:1px solid var(--border); }
.afl-user:last-child { border-bottom:none; }
.afl-user-avatar { width:52px; height:52px; border-radius:50%; background:var(--pistachio); color:#fff; flex-shrink:0; display:flex; align-items:center; justify-content:center; font-size:1.3rem; font-weight:700; overflow:hidden; font-family:var(--font-display); text-decoration:none; }
.afl-user-avatar img { width:100%; height:100%; object-fit:cover; }
.afl-user-info { flex:1; min-width:0; }
.afl-user-name { font-weight:700; font-size:0.95rem; color:var(--ink); text-decoration:none; display:block; }
.afl-user-name:hover { color:var(--pistachio-dark); }
.afl-user-meta { font-size:0.78rem; color:var(--ink-muted); margin:2px 0 4px; text-transform:capitalize; }
.afl-user-bio  { font-size:0.82rem; color:var(--ink-light); line-height:1.4; overflow:hidden; white-space:nowrap; text-overflow:ellipsis; }
.afl-follow-btn { flex-shrink:0; padding:7px 20px; border-radius:50px; font-size:0.82rem; font-weight:600; border:1.5px solid transparent; cursor:pointer; font-family:var(--font-body); transition:all .15s; white-space:nowrap; }
.afl-follow-btn.do-follow { background:var(--pistachio-dark); color:#fff; border-color:var(--pistachio-dark); }
.afl-follow-btn.do-follow:hover { background:var(--pistachio); }
.afl-follow-btn.do-unfollow { background:transparent; color:var(--pistachio-dark); border-color:var(--pistachio-dark); }
.afl-follow-btn.do-unfollow:hover { background:#fff5f5; color:#c0392b; border-color:#e74c3c; }
.afl-empty { text-align:center; padding:60px 0; color:var(--ink-muted); }
.afl-empty-icon { font-size:2.8rem; margin-bottom:12px; }
</style>';
require_once 'includes/header.php';
?>


<div class="afl-page">
<div class="afl-wrap">

  <!-- Top bar: back arrow + author mini info -->
  <div class="afl-topbar">
    <a href="<?= SITE_URL ?>/author.php?id=<?= $author_id ?>" class="afl-back" title="Back to profile">
      <i class="fa-solid fa-arrow-left"></i>
    </a>
    <div class="afl-author-mini">
      <a href="<?= SITE_URL ?>/author.php?id=<?= $author_id ?>" class="afl-author-mini-avatar">
        <?php if(!empty($author['profile_image'])): ?>
          <img src="<?= UPLOADS_URL.$author['profile_image'] ?>" alt="">
        <?php else: ?>
          <?= strtoupper(substr($author['name'],0,1)) ?>
        <?php endif; ?>
      </a>
      <div>
        <div class="afl-author-mini-name"><?= htmlspecialchars($author['name']) ?></div>
        <div class="afl-author-mini-sub"><?= htmlspecialchars(ucfirst($author['role'])) ?></div>
      </div>
    </div>
  </div>

  <!-- Tabs -->
  <div class="afl-tabs">
    <a href="?id=<?= $author_id ?>&tab=followers"
       class="afl-tab <?= $tab==='followers'?'active':'' ?>">
      Followers
      <span class="afl-tab-count"><?= number_format($followers_count) ?></span>
    </a>
    <a href="?id=<?= $author_id ?>&tab=following"
       class="afl-tab <?= $tab==='following'?'active':'' ?>">
      Following
      <span class="afl-tab-count"><?= number_format($following_count) ?></span>
    </a>
  </div>

  <!-- User list -->
  <?php if(empty($users)): ?>
  <div class="afl-empty">
    <div class="afl-empty-icon"><?= $tab==='followers' ? '👥' : '🔍' ?></div>
    <p style="font-size:1rem">
      <?php if($tab==='followers'): ?>
        <?= htmlspecialchars($author['name']) ?> has no followers yet.
      <?php else: ?>
        <?= htmlspecialchars($author['name']) ?> isn't following anyone yet.
      <?php endif; ?>
    </p>
  </div>

  <?php else: ?>
  <div id="userList">
    <?php foreach($users as $u):
      $uid_u      = (int)$u['id'];
      $is_me      = isLoggedIn() && (int)$_SESSION['user_id'] === $uid_u;
      $i_follow   = in_array($uid_u, $my_following);
      $can_follow = isLoggedIn() && !$is_me;
      $is_author_role = in_array($u['role'], ['admin','editor','author']);
      $profile_url = $is_author_role ? SITE_URL.'/author.php?id='.$uid_u : '#';
    ?>
    <div class="afl-user" id="user-<?= $uid_u ?>">

      <!-- Avatar -->
      <a href="<?= $profile_url ?>" class="afl-user-avatar">
        <?php if(!empty($u['profile_image'])): ?>
          <img src="<?= UPLOADS_URL.$u['profile_image'] ?>" alt="<?= htmlspecialchars($u['name']) ?>">
        <?php else: ?>
          <?= strtoupper(substr($u['name'],0,1)) ?>
        <?php endif; ?>
      </a>

      <!-- Info -->
      <div class="afl-user-info">
        <a href="<?= $profile_url ?>" class="afl-user-name"><?= htmlspecialchars($u['name']) ?></a>
        <div class="afl-user-meta">
          <?= htmlspecialchars(ucfirst($u['role'])) ?>
          <?php if($u['post_count'] > 0): ?>
            &middot; <?= (int)$u['post_count'] ?> post<?= $u['post_count']!=1?'s':'' ?>
          <?php endif; ?>
        </div>
        <?php if(!empty($u['bio'])): ?>
        <div class="afl-user-bio"><?= htmlspecialchars(strip_tags($u['bio'])) ?></div>
        <?php endif; ?>
      </div>

      <!-- Follow button -->
      <?php if($can_follow): ?>
      <button class="afl-follow-btn <?= $i_follow ? 'do-unfollow' : 'do-follow' ?>"
              data-uid="<?= $uid_u ?>"
              data-following="<?= $i_follow ? '1' : '0' ?>">
        <?= $i_follow ? 'Following' : 'Follow' ?>
      </button>
      <?php endif; ?>

    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

</div>

<script>
document.querySelectorAll('.afl-follow-btn').forEach(btn => {
  // Hover swap text for Following→Unfollow
  btn.addEventListener('mouseenter', function() {
    if (this.dataset.following === '1') this.textContent = 'Unfollow';
  });
  btn.addEventListener('mouseleave', function() {
    if (this.dataset.following === '1') this.textContent = 'Following';
  });

  btn.addEventListener('click', async function() {
    const uid       = this.dataset.uid;
    const following = this.dataset.following === '1';
    const action    = following ? 'unfollow' : 'follow';

    this.disabled = true; this.style.opacity = '0.6';
    try {
      const fd = new FormData();
      fd.append('action', action);
      fd.append('author_id', uid);
      const res  = await fetch(window.location.href, { method:'POST', body: fd });
      const data = await res.json();
      if (data.success) {
        const now = data.following;
        this.dataset.following = now ? '1' : '0';
        this.className = 'afl-follow-btn ' + (now ? 'do-unfollow' : 'do-follow');
        this.textContent = now ? 'Following' : 'Follow';
      }
    } catch(e) { console.error(e); }
    this.disabled = false; this.style.opacity = '1';
  });
});
</script>

</div><!-- /.afl-wrap -->
</div><!-- /.afl-page -->
<?php require_once 'includes/footer.php'; ?>