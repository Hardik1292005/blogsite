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

$viewer_role = isLoggedIn() ? ($_SESSION['role'] ?? '') : '';
$viewer_is_staff = in_array($viewer_role, ['admin','editor','author'], true);
$is_owner_viewing = isLoggedIn() && (int)$_SESSION['user_id'] === $author_id;

// Followers = people who follow this author
// Following = people this author follows
if ($tab === 'followers') {
    $users_q = $conn->query("
        SELECT u.id, u.name, u.profile_image, u.role, u.bio,
               COUNT(DISTINCT p.id) as post_count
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
               COUNT(DISTINCT p.id) as post_count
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

$followers_count = (int)$conn->query("
    SELECT COUNT(DISTINCT af.follower_id) as c
    FROM author_follows af
    JOIN users u ON u.id = af.follower_id
    WHERE af.following_id = $author_id AND u.is_blocked = 0
")->fetch_assoc()['c'];
$following_count = (int)$conn->query("
    SELECT COUNT(DISTINCT af.following_id) as c
    FROM author_follows af
    JOIN users u ON u.id = af.following_id
    WHERE af.follower_id = $author_id AND u.is_blocked = 0
")->fetch_assoc()['c'];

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
    $action  = $_POST['action'] ?? '';
    $current = (int)$_SESSION['user_id'];

    if ($action === 'remove_follower') {
        if ($current !== $author_id) {
            echo json_encode(['error' => 'Unauthorized']); exit;
        }

        $follower_id = (int)($_POST['follower_id'] ?? 0);
        if ($follower_id <= 0 || $follower_id === $author_id) {
            echo json_encode(['error' => 'Invalid follower']); exit;
        }

        $conn->query("DELETE FROM author_follows WHERE follower_id=$follower_id AND following_id=$author_id");
        $removed = $conn->affected_rows > 0;

        // Clean up stale unread follower notifications for the removed follower.
        if ($removed) {
            $conn->query("DELETE FROM user_notifications
                WHERE user_id=$author_id AND type='new_follower' AND is_read=0
                AND message LIKE '%|uid:$follower_id'");
        }

        $new_followers_count = (int)$conn->query("
            SELECT COUNT(DISTINCT af.follower_id) as c
            FROM author_follows af
            JOIN users u ON u.id = af.follower_id
            WHERE af.following_id = $author_id AND u.is_blocked = 0
        ")->fetch_assoc()['c'];

        echo json_encode([
            'success' => true,
            'removed' => $removed,
            'follower_id' => $follower_id,
            'followers_count' => $new_followers_count
        ]);
        exit;
    }

    $target  = (int)($_POST['author_id'] ?? 0);
    if ($target === $current || $target <= 0) { echo json_encode(['error'=>'Invalid']); exit; }
    $target_row = $conn->query("SELECT role, is_blocked FROM users WHERE id=$target")->fetch_assoc();
    if (!$target_row || (int)$target_row['is_blocked'] === 1) {
        echo json_encode(['error' => 'User not found']); exit;
    }

    if ($action === 'follow') {
        $current_role = $_SESSION['role'] ?? '';
        $is_current_staff = in_array($current_role, ['admin','editor','author'], true);
        if ($is_current_staff && $target_row['role'] === 'subscriber') {
            echo json_encode(['error' => 'Staff accounts cannot follow subscribers']); exit;
        }

        $conn->query("INSERT IGNORE INTO author_follows (follower_id, following_id) VALUES ($current, $target)");

        // On re-follow, always generate a fresh unread notification for the target user.
        if ($conn->affected_rows > 0) {
            $follower_name = $conn->query("SELECT name FROM users WHERE id=$current")->fetch_assoc()['name'] ?? 'Someone';
            $follower_name_esc = $conn->real_escape_string($follower_name);

            $conn->query("DELETE FROM user_notifications
                WHERE user_id=$target AND type='new_follower' AND is_read=0
                AND message LIKE '%|uid:$current'");

            $conn->query("INSERT INTO user_notifications (user_id, type, title, message, is_read, created_at)
                VALUES ($target, 'new_follower',
                        'New Follower',
                        '$follower_name_esc started following you|uid:$current',
                        0, NOW())");
        }

        echo json_encode(['success'=>true,'following'=>true]);
        exit;
    }

    if ($action === 'unfollow') {
        $conn->query("DELETE FROM author_follows WHERE follower_id=$current AND following_id=$target");
        echo json_encode(['success'=>true,'following'=>false]);
        exit;
    }

    echo json_encode(['error' => 'Invalid action']);
    exit;
}

$page_title = ($tab === 'followers' ? 'Followers' : 'Following') . ' - ' . $author['name'];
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
.afl-search-row { display:flex; align-items:center; gap:12px; margin-bottom:16px; }
.afl-search-field { position:relative; flex:1; min-width:0; }
.afl-search-icon { position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--ink-muted); font-size:0.84rem; pointer-events:none; }
.afl-search-input { width:100%; padding:10px 12px 10px 36px; border:1.5px solid var(--border); border-radius:10px; font-size:0.86rem; background:#fff; color:var(--ink); transition:border-color .15s, box-shadow .15s; }
.afl-search-input:focus { outline:none; border-color:var(--pistachio-dark); box-shadow:0 0 0 3px rgba(106,145,88,0.15); }
.afl-search-input:disabled { background:#f8f8f8; color:var(--ink-muted); cursor:not-allowed; }
.afl-search-count { font-size:0.8rem; color:var(--ink-muted); white-space:nowrap; min-width:96px; text-align:right; }
.afl-list-scroller { max-height:830px; overflow-y:auto; border-top:1px solid var(--border); border-bottom:1px solid var(--border); padding-right:4px; scrollbar-width:thin; scrollbar-color:var(--pistachio-light) transparent; }
.afl-list-scroller::-webkit-scrollbar { width:8px; }
.afl-list-scroller::-webkit-scrollbar-thumb { background:var(--pistachio-light); border-radius:20px; }
.afl-list-scroller::-webkit-scrollbar-track { background:transparent; }
.afl-user { display:flex; align-items:center; gap:14px; padding:14px 0; border-bottom:1px solid var(--border); min-height:82px; }
.afl-user:last-child { border-bottom:none; }
.afl-user-avatar { width:52px; height:52px; border-radius:50%; background:var(--pistachio); color:#fff; flex-shrink:0; display:flex; align-items:center; justify-content:center; font-size:1.3rem; font-weight:700; overflow:hidden; font-family:var(--font-display); text-decoration:none; }
.afl-user-avatar img { width:100%; height:100%; object-fit:cover; }
.afl-user-info { flex:1; min-width:0; }
.afl-user-name { font-weight:700; font-size:0.95rem; color:var(--ink); text-decoration:none; display:block; }
.afl-user-name:hover { color:var(--pistachio-dark); }
.afl-user-meta { font-size:0.78rem; color:var(--ink-muted); margin:2px 0 4px; text-transform:capitalize; }
.afl-user-bio  { font-size:0.82rem; color:var(--ink-light); line-height:1.4; overflow:hidden; white-space:nowrap; text-overflow:ellipsis; }
.afl-user-actions { display:flex; align-items:center; gap:8px; flex-shrink:0; }
.afl-follow-btn { flex-shrink:0; padding:7px 20px; border-radius:50px; font-size:0.82rem; font-weight:600; border:1.5px solid transparent; cursor:pointer; font-family:var(--font-body); transition:all .15s; white-space:nowrap; }
.afl-follow-btn.do-follow { background:var(--pistachio-dark); color:#fff; border-color:var(--pistachio-dark); }
.afl-follow-btn.do-follow:hover { background:var(--pistachio); }
.afl-follow-btn.do-unfollow { background:transparent; color:var(--pistachio-dark); border-color:var(--pistachio-dark); }
.afl-follow-btn.do-unfollow:hover { background:#fff5f5; color:#c0392b; border-color:#e74c3c; }
.afl-remove-btn { width:34px; height:34px; border-radius:50%; border:1.5px solid var(--border); background:transparent; color:var(--ink-muted); cursor:pointer; display:inline-flex; align-items:center; justify-content:center; transition:all .15s; }
.afl-remove-btn:hover { border-color:#e74c3c; color:#e74c3c; background:#fff5f5; }
.afl-remove-btn:disabled { opacity:.5; cursor:not-allowed; }
.afl-empty { text-align:center; padding:60px 0; color:var(--ink-muted); }
.afl-empty-icon { font-size:2.8rem; margin-bottom:12px; }
.afl-no-results { display:none; padding:36px 0 34px; }
@media(max-width:760px) {
  .afl-wrap { padding:22px 16px 18px; }
  .afl-tabs { margin-bottom:16px; }
  .afl-search-row { flex-direction:column; align-items:stretch; gap:8px; }
  .afl-search-count { text-align:left; min-width:0; }
}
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
      <span class="afl-tab-count" id="followersTabCount"><?= number_format($followers_count) ?></span>
    </a>
    <a href="?id=<?= $author_id ?>&tab=following"
       class="afl-tab <?= $tab==='following'?'active':'' ?>">
      Following
      <span class="afl-tab-count"><?= number_format($following_count) ?></span>
    </a>
  </div>

  <!-- Live search -->
  <div class="afl-search-row">
    <div class="afl-search-field">
      <i class="fa-solid fa-magnifying-glass afl-search-icon" aria-hidden="true"></i>
      <input type="text"
             id="aflSearchInput"
             class="search-input afl-search-input"
             placeholder="Search <?= $tab === 'followers' ? 'followers' : 'following' ?> by name, role, or bio..."
             autocomplete="off"
             <?= empty($users) ? 'disabled' : '' ?>>
    </div>
    <span id="aflSearchCount" class="afl-search-count"></span>
  </div>

  <!-- User list -->
  <div id="aflEmptyState" class="afl-empty" style="<?= empty($users) ? '' : 'display:none' ?>">
    <div class="afl-empty-icon"><i class="fa-solid <?= $tab==='followers' ? 'fa-user-group' : 'fa-magnifying-glass' ?>"></i></div>
    <p style="font-size:1rem">
      <?php if($tab==='followers'): ?>
        <?= htmlspecialchars($author['name']) ?> has no followers yet.
      <?php else: ?>
        <?= htmlspecialchars($author['name']) ?> isn't following anyone yet.
      <?php endif; ?>
    </p>
  </div>

  <?php if(!empty($users)): ?>
  <div class="afl-list-scroller" id="aflListScroller">
  <div id="userList">
    <?php foreach($users as $u):
      $uid_u      = (int)$u['id'];
      $is_me      = isLoggedIn() && (int)$_SESSION['user_id'] === $uid_u;
      $i_follow   = in_array($uid_u, $my_following);
      $is_author_role = in_array($u['role'], ['admin','editor','author']);
      $is_subscriber = $u['role'] === 'subscriber';
      $follow_restricted = $viewer_is_staff && $is_subscriber;
      // Staff cannot create new follows to subscribers, but may still unfollow old rows.
      $can_follow = isLoggedIn() && !$is_me && (!$follow_restricted || $i_follow);
      $profile_url = $is_author_role ? SITE_URL.'/author.php?id='.$uid_u : SITE_URL.'/subscriber-profile.php?id='.$uid_u;
      $search_haystack = strtolower(trim(($u['name'] ?? '') . ' ' . ($u['role'] ?? '') . ' ' . strip_tags($u['bio'] ?? '')));
    ?>
    <div class="afl-user" id="user-<?= $uid_u ?>" data-user="<?= htmlspecialchars($search_haystack, ENT_QUOTES) ?>">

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

      <!-- Actions -->
      <?php if($can_follow || ($is_owner_viewing && $tab === 'followers')): ?>
      <div class="afl-user-actions">
        <?php if($can_follow): ?>
        <button class="afl-follow-btn <?= $i_follow ? 'do-unfollow' : 'do-follow' ?>"
                data-uid="<?= $uid_u ?>"
                data-following="<?= $i_follow ? '1' : '0' ?>">
          <?= $i_follow ? 'Following' : 'Follow' ?>
        </button>
        <?php endif; ?>

        <?php if($is_owner_viewing && $tab === 'followers'): ?>
        <button class="afl-remove-btn"
                type="button"
                data-remove-follower-id="<?= $uid_u ?>"
                title="Remove follower"
                aria-label="Remove follower <?= htmlspecialchars($u['name']) ?>">
          <i class="fa-solid fa-xmark"></i>
        </button>
        <?php endif; ?>
      </div>
      <?php endif; ?>

    </div>
    <?php endforeach; ?>
  </div>
  <div id="aflNoResults" class="afl-empty afl-no-results">
    <div class="afl-empty-icon"><i class="fa-solid fa-magnifying-glass"></i></div>
    <p style="font-size:1rem">No <?= $tab === 'followers' ? 'followers' : 'following profiles' ?> match your search.</p>
  </div>
  </div>
  <?php endif; ?>

</div>

<script>
(function() {
  const searchInput = document.getElementById('aflSearchInput');
  const searchCount = document.getElementById('aflSearchCount');
  const list = document.getElementById('userList');
  const noResults = document.getElementById('aflNoResults');
  const listScroller = document.getElementById('aflListScroller');
  const emptyState = document.getElementById('aflEmptyState');
  const rowSelector = '.afl-user[data-user]';

  function updateListContainerState() {
    if (!list || !emptyState) return;
    const hasRows = !!list.querySelector(rowSelector);
    emptyState.style.display = hasRows ? 'none' : '';
    if (listScroller) listScroller.style.display = hasRows ? '' : 'none';

    if (searchInput) {
      searchInput.disabled = !hasRows;
      if (!hasRows) searchInput.value = '';
    }

    if (!hasRows) {
      if (searchCount) searchCount.textContent = '';
      if (noResults) noResults.style.display = 'none';
    }
  }

  function runLiveSearch() {
    if (!searchInput || !list) return;
    const query = searchInput.value.trim().toLowerCase();
    const rows = list.querySelectorAll(rowSelector);
    let visible = 0;

    rows.forEach(function(row) {
      const haystack = row.getAttribute('data-user') || '';
      const match = !query || haystack.indexOf(query) !== -1;
      row.style.display = match ? '' : 'none';
      if (match) visible++;
    });

    if (query) {
      if (searchCount) searchCount.textContent = visible + ' result' + (visible !== 1 ? 's' : '') + ' found';
      if (noResults) noResults.style.display = visible === 0 ? 'block' : 'none';
      return;
    }

    if (searchCount) searchCount.textContent = '';
    if (noResults) noResults.style.display = 'none';
  }

  if (searchInput && list) {
    searchInput.addEventListener('input', runLiveSearch);
    searchInput.focus();
  }

  document.querySelectorAll('.afl-follow-btn').forEach(function(btn) {
    // Hover swap text for Following -> Unfollow
    btn.addEventListener('mouseenter', function() {
      if (this.dataset.following === '1') this.textContent = 'Unfollow';
    });
    btn.addEventListener('mouseleave', function() {
      if (this.dataset.following === '1') this.textContent = 'Following';
    });

    btn.addEventListener('click', async function() {
      const uid = this.dataset.uid;
      const following = this.dataset.following === '1';
      const action = following ? 'unfollow' : 'follow';

      this.disabled = true;
      this.style.opacity = '0.6';
      try {
        const fd = new FormData();
        fd.append('action', action);
        fd.append('author_id', uid);
        const res = await fetch(window.location.href, { method: 'POST', body: fd });
        const data = await res.json();
        if (data.success) {
          const now = data.following;
          this.dataset.following = now ? '1' : '0';
          this.className = 'afl-follow-btn ' + (now ? 'do-unfollow' : 'do-follow');
          this.textContent = now ? 'Following' : 'Follow';
        }
      } catch (e) {
        console.error(e);
      }
      this.disabled = false;
      this.style.opacity = '1';
    });
  });

  document.querySelectorAll('.afl-remove-btn[data-remove-follower-id]').forEach(function(btn) {
    btn.addEventListener('click', async function() {
      const followerId = this.dataset.removeFollowerId;
      const row = document.getElementById('user-' + followerId);
      if (!followerId || !row) return;

      const nameEl = row.querySelector('.afl-user-name');
      const followerName = nameEl ? nameEl.textContent.trim() : 'this follower';
      if (!confirm('Remove ' + followerName + ' from your followers?')) return;

      this.disabled = true;
      try {
        const fd = new FormData();
        fd.append('action', 'remove_follower');
        fd.append('follower_id', followerId);
        const res = await fetch(window.location.href, { method: 'POST', body: fd });
        const data = await res.json();

        if (data.success) {
          row.style.transition = 'opacity .2s, transform .2s, max-height .25s .1s, margin .25s .1s, padding .25s .1s';
          row.style.overflow = 'hidden';
          row.style.maxHeight = row.offsetHeight + 'px';
          row.style.opacity = '0';
          row.style.transform = 'translateX(18px)';
          requestAnimationFrame(function() {
            row.style.maxHeight = '0';
            row.style.paddingTop = '0';
            row.style.paddingBottom = '0';
            row.style.marginTop = '0';
            row.style.marginBottom = '0';
          });
          setTimeout(function() {
            row.remove();

            const followersCountEl = document.getElementById('followersTabCount');
            if (followersCountEl && typeof data.followers_count !== 'undefined') {
              followersCountEl.textContent = Number(data.followers_count).toLocaleString();
            }

            updateListContainerState();
            runLiveSearch();
          }, 280);
        } else {
          this.disabled = false;
        }
      } catch (e) {
        console.error(e);
        this.disabled = false;
      }
    });
  });

  updateListContainerState();
  runLiveSearch();
})();
</script>

</div><!-- /.afl-wrap -->
</div><!-- /.afl-page -->
<?php require_once 'includes/footer.php'; ?>

