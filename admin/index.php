<?php
$admin_page = 'dashboard';
$admin_title = 'Dashboard';
require_once __DIR__ . '/header.php';

$uid = (int)$_SESSION['user_id'];
$is_admin_view = isAdmin() || isEditor();
$scope_posts   = $is_admin_view ? "" : "AND author_id=$uid";
$scope_posts_w = $is_admin_view ? "" : "WHERE author_id=$uid";

$total_posts      = $conn->query("SELECT COUNT(*) as c FROM posts WHERE status='published' $scope_posts")->fetch_assoc()['c'];
$total_drafts     = $conn->query("SELECT COUNT(*) as c FROM posts WHERE status='draft' $scope_posts")->fetch_assoc()['c'];
$total_users      = $is_admin_view ? $conn->query("SELECT COUNT(*) as c FROM users")->fetch_assoc()['c'] : null;
$total_views      = $conn->query("SELECT SUM(views) as c FROM posts $scope_posts_w")->fetch_assoc()['c'] ?? 0;
$total_likes      = $conn->query("SELECT SUM(likes) as c FROM posts $scope_posts_w")->fetch_assoc()['c'] ?? 0;
$total_subscribers= $is_admin_view ? $conn->query("SELECT COUNT(*) as c FROM newsletter")->fetch_assoc()['c'] : null;

$comment_join      = $is_admin_view ? "" : "AND p.author_id=$uid";
$total_comments    = $conn->query("SELECT COUNT(*) as c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='approved' $comment_join")->fetch_assoc()['c'];
$rejected_comments = $conn->query("SELECT COUNT(*) as c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='rejected' $comment_join")->fetch_assoc()['c'];

$avg_views = $total_posts > 0 ? round($total_views / $total_posts, 1) : 0;
$avg_words = $conn->query("SELECT AVG(LENGTH(content)-LENGTH(REPLACE(content,' ',''))) as w FROM posts WHERE status='published' $scope_posts")->fetch_assoc()['w'];
$avg_read  = $avg_words ? ceil($avg_words / 200) : 0;

if ($is_admin_view) {
    $total_saved = (int)($conn->query("SELECT COUNT(*) as c FROM saved_posts")->fetch_assoc()['c'] ?? 0);
} else {
    $total_saved = (int)($conn->query("SELECT COUNT(*) as c FROM saved_posts sp INNER JOIN posts p ON sp.post_id=p.id WHERE p.author_id=$uid")->fetch_assoc()['c'] ?? 0);
}

if ($is_admin_view) {
    $total_active_plans = (int)$conn->query("SELECT COUNT(*) as c FROM membership_plans WHERE is_active=1")->fetch_assoc()['c'];
    $all_subs_site_q = $conn->query("SELECT ms.author_id, ms.subscriber_id, ms.status FROM membership_subscriptions ms JOIN users u_sub ON ms.subscriber_id=u_sub.id JOIN users u_auth ON ms.author_id=u_auth.id ORDER BY ms.created_at DESC, ms.id DESC");
    $total_active_members = 0; $total_cancelled_members = 0; $seen_pairs = [];
    if ($all_subs_site_q) {
        while ($row = $all_subs_site_q->fetch_assoc()) {
            $key = ($row['author_id']??'').'_'.($row['subscriber_id']??'');
            if (isset($seen_pairs[$key])) continue;
            $seen_pairs[$key] = true;
            if (($row['status']??'') === 'active') $total_active_members++;
            elseif (in_array(($row['status']??''), ['cancelled','expired'], true)) $total_cancelled_members++;
        }
    }
}

$membership_earned = null;
if (!$is_admin_view) {
    $r = $conn->query("SELECT SUM(amount_paid) as c FROM membership_subscriptions WHERE author_id=$uid AND status IN ('active','cancelled')");
    $membership_earned = $r ? ($r->fetch_assoc()['c'] ?? 0) : 0;
    $active_members = (int)$conn->query("SELECT COUNT(*) as c FROM membership_subscriptions WHERE author_id=$uid AND status='active'")->fetch_assoc()['c'];
}

$recent_posts = $conn->query("
  SELECT p.*, u.name as author_name, c.name as cat_name
  FROM posts p
  LEFT JOIN users u ON p.author_id=u.id
  LEFT JOIN categories c ON p.category_id=c.id
  " . ($is_admin_view ? "" : "WHERE p.author_id=$uid") . "
  ORDER BY p.created_at DESC LIMIT 6
");

$recent_comments = $conn->query("
  SELECT cm.*, p.title as post_title, p.slug, p.author_id as post_author_id, u.name as user_name
  FROM comments cm
  INNER JOIN posts p ON cm.post_id=p.id
  LEFT JOIN users u ON cm.user_id=u.id
  WHERE cm.status='approved' $comment_join
  ORDER BY cm.created_at DESC LIMIT 5
");

$popular_posts = $conn->query("SELECT id, title, slug, views, likes FROM posts WHERE status='published' $scope_posts ORDER BY views DESC LIMIT 5");
?>

<!-- STATS GRID -->
<div class="stats-grid">
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-green"><i class="fa-solid fa-file-lines"></i></div>
      <div class="stat-trend trend-up"><i class="fa-solid fa-arrow-trend-up"></i> Published</div>
    </div>
    <div class="stat-value"><?= number_format($total_posts) ?></div>
    <div class="stat-label"><?= $is_admin_view ? 'Published Posts' : 'My Published Posts' ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-blue"><i class="fa-solid fa-eye"></i></div>
      <div class="stat-trend trend-up"><i class="fa-solid fa-arrow-trend-up"></i></div>
    </div>
    <div class="stat-value"><?= number_format($total_views) ?></div>
    <div class="stat-label"><?= $is_admin_view ? 'Total Views' : 'My Total Views' ?></div>
  </div>
  <?php if ($is_admin_view): ?>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon stat-icon-orange"><i class="fa-solid fa-users"></i></div></div>
    <div class="stat-value"><?= number_format($total_users) ?></div>
    <div class="stat-label">Registered Users</div>
  </div>
  <?php else: ?>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon stat-icon-orange"><i class="fa-solid fa-users"></i></div></div>
    <div class="stat-value"><?= number_format($active_members) ?></div>
    <div class="stat-label">Active Members</div>
  </div>
  <?php endif; ?>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-purple"><i class="fa-solid fa-comments"></i></div>
      <div class="stat-trend" style="color:#27ae60;font-size:0.75rem;font-weight:600">✓ Approved</div>
    </div>
    <div class="stat-value"><?= number_format($total_comments) ?></div>
    <div class="stat-label">Approved Comments</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon" style="background:#fdecea"><i class="fa-solid fa-comment-slash" style="color:#e74c3c"></i></div>
      <div class="stat-trend" style="color:#e74c3c;font-size:0.75rem;font-weight:600">✕ Rejected</div>
    </div>
    <div class="stat-value" style="color:#e74c3c"><?= number_format($rejected_comments) ?></div>
    <div class="stat-label">Rejected Comments</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon stat-icon-brown"><i class="fa-solid fa-heart"></i></div></div>
    <div class="stat-value"><?= number_format($total_likes) ?></div>
    <div class="stat-label"><?= $is_admin_view ? 'Post Likes' : 'My Post Likes' ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#eef2ff"><i class="fa-solid fa-bookmark" style="color:#6366f1"></i></div></div>
    <div class="stat-value" style="color:#6366f1"><?= number_format($total_saved) ?></div>
    <div class="stat-label"><?= $is_admin_view ? 'Total Saved Posts' : 'My Posts Saved' ?></div>
  </div>
  <?php if ($is_admin_view): ?>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon stat-icon-green"><i class="fa-solid fa-envelope"></i></div></div>
    <div class="stat-value"><?= number_format($total_subscribers) ?></div>
    <div class="stat-label">Newsletter Subscribers</div>
  </div>
  <?php else: ?>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon stat-icon-green"><i class="fa-solid fa-indian-rupee-sign"></i></div></div>
    <div class="stat-value">₹<?= number_format($membership_earned, 0) ?></div>
    <div class="stat-label">Membership Earned</div>
  </div>
  <?php endif; ?>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon stat-icon-blue"><i class="fa-solid fa-pen-to-square"></i></div></div>
    <div class="stat-value"><?= number_format($total_drafts) ?></div>
    <div class="stat-label">Draft Posts</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon stat-icon-orange"><i class="fa-solid fa-chart-bar"></i></div></div>
    <div class="stat-value"><?= number_format($avg_views, 1) ?></div>
    <div class="stat-label">Avg. Views per Post</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon stat-icon-blue"><i class="fa-solid fa-clock"></i></div></div>
    <div class="stat-value"><?= $avg_read ?>m</div>
    <div class="stat-label">Avg. Reading Time</div>
  </div>
  <?php if ($is_admin_view): ?>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#fef9ec"><i class="fa-solid fa-crown" style="color:#d97706"></i></div></div>
    <div class="stat-value" style="color:#d97706"><?= number_format($total_active_plans) ?></div>
    <div class="stat-label">Active Membership Plans</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#fef3c7"><i class="fa-solid fa-star" style="color:#f59e0b"></i></div></div>
    <div class="stat-value" style="color:#f59e0b"><?= number_format($total_active_members) ?></div>
    <div class="stat-label">Active Members (Site-wide)</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#fef2f2"><i class="fa-solid fa-ban" style="color:#dc2626"></i></div></div>
    <div class="stat-value" style="color:#dc2626"><?= number_format($total_cancelled_members ?? 0) ?></div>
    <div class="stat-label">Cancelled Members (Site-wide)</div>
  </div>
  <?php endif; ?>
</div>

<!-- ══════════════════════════════════════════════════════════════════
     DASHBOARD MAIN GRID — 2 columns on desktop, stacks on mobile
     Uses .dashboard-main-grid class (defined in admin/style.css)
     which collapses to 1fr at ≤1024px via the responsive rules.
══════════════════════════════════════════════════════════════════ -->
<div class="dashboard-main-grid">

  <!-- LEFT: Recent Posts Table -->
  <div class="admin-card">
    <div class="admin-card-header">
      <div class="admin-card-title">Recent Posts</div>
      <a href="posts.php" class="btn btn-ghost btn-sm">View All →</a>
    </div>

    <!-- table-scroll-wrap ensures horizontal scroll on narrow screens -->
    <div class="table-scroll-wrap">
      <table class="admin-table" style="table-layout:fixed;width:100%">
        <colgroup>
          <col style="width:22%">  <!-- Title -->
          <col style="width:15%">  <!-- Author -->
          <col style="width:14%">  <!-- Category -->
          <col style="width:14%">  <!-- Status -->
          <col style="width:10%">  <!-- Views -->
          <col style="width:13%">  <!-- Date -->
          <col style="width:12%">  <!-- Actions -->
        </colgroup>
        <thead>
          <tr>
            <th>Title</th>
            <th>Author</th>
            <th>Category</th>
            <th>Status</th>
            <th>Views</th>
            <th>Date</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php while ($rp = $recent_posts->fetch_assoc()): ?>
          <tr>
            <!-- Title: 2-line clamp, hard-break on unspaced strings -->
            <td class="td-title" style="vertical-align:middle;padding:12px 14px">
              <div style="display:flex;align-items:flex-start;gap:6px">
                <div style="min-width:0;flex:1;overflow:hidden">
                  <a href="<?= SITE_URL ?>/post.php?slug=<?= $rp['slug'] ?>"
                     target="_blank"
                     title="<?= htmlspecialchars($rp['title']) ?>"
                     style="font-weight:600;font-size:0.86rem;line-height:1.4;
                            display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;
                            overflow:hidden;word-break:break-word;overflow-wrap:anywhere;
                            text-decoration:none;max-width:100%">
                    <?= htmlspecialchars($rp['title']) ?>
                  </a>
                </div>
                <?php if (!empty($rp['is_members_only'])): ?>
                <span style="display:inline-flex;align-items:center;justify-content:center;
                             width:14px;height:14px;min-width:14px;border-radius:50%;flex-shrink:0;
                             background:linear-gradient(135deg,#f6c90e,#d97706);
                             box-shadow:0 1px 4px rgba(217,119,6,.5);margin-top:2px"
                      title="Members Only">
                  <i class="fa-solid fa-star" style="font-size:0.35rem;color:#fff;line-height:1"></i>
                </span>
                <?php endif; ?>
              </div>
            </td>

            <!-- Author: single line, ellipsis -->
            <td style="vertical-align:middle;padding:12px 14px;
                       overflow:hidden;text-overflow:ellipsis;white-space:nowrap;
                       font-size:0.84rem;color:var(--ink-muted)">
              <?= htmlspecialchars($rp['author_name'] ?? '—') ?>
            </td>

            <!-- Category: single line, ellipsis -->
            <td style="vertical-align:middle;padding:12px 14px;
                       overflow:hidden;text-overflow:ellipsis;white-space:nowrap;
                       font-size:0.84rem;color:var(--ink-muted)">
              <?= htmlspecialchars($rp['cat_name'] ?? '—') ?>
            </td>

            <!-- Status badge -->
            <td style="vertical-align:middle;padding:12px 14px;text-align:center">
              <span class="status-badge status-<?= $rp['status'] ?>"><?= ucfirst($rp['status']) ?></span>
            </td>

            <!-- Views -->
            <td style="vertical-align:middle;padding:12px 14px;
                       font-size:0.84rem;color:var(--ink-muted);white-space:nowrap">
              <?= number_format($rp['views']) ?>
            </td>

            <!-- Date -->
            <td style="vertical-align:middle;padding:12px 14px;
                       font-size:0.82rem;color:var(--ink-muted);white-space:nowrap">
              <?= date('M j, Y', strtotime($rp['created_at'])) ?>
            </td>

            <!-- Actions -->
            <td style="vertical-align:middle;padding:12px 14px">
              <div class="table-actions">
                <?php if (isAdmin() || isEditor() || $rp['author_id'] == $_SESSION['user_id']): ?>
                <a href="create-post.php?edit=<?= $rp['id'] ?>" class="action-link edit" title="Edit">
                  <i class="fa-solid fa-pencil"></i>
                </a>
                <a href="posts.php?delete=<?= $rp['id'] ?>" class="action-link delete-link"
                   data-confirm="Delete this post?" title="Delete">
                  <i class="fa-solid fa-trash"></i>
                </a>
                <?php else: ?>
                <span style="font-size:0.78rem;color:var(--ink-faint);padding:4px 8px">—</span>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endwhile; ?>
        </tbody>
      </table>
    </div><!-- /table-scroll-wrap -->
  </div>

  <!-- RIGHT: Top Posts + Quick Actions -->
  <div>
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">🔥 Top Posts</div></div>
      <div class="admin-card-body" style="padding:12px 0">
        <?php while ($pp = $popular_posts->fetch_assoc()): ?>
        <div style="padding:12px 20px;border-bottom:1px solid var(--border);
                    display:flex;justify-content:space-between;align-items:center;gap:10px;font-weight:500">
          <a href="<?= SITE_URL ?>/post.php?slug=<?= $pp['slug'] ?>" target="_blank"
             title="<?= htmlspecialchars($pp['title']) ?>"
             style="font-size:0.86rem;color:var(--ink);
                    overflow:hidden;text-overflow:ellipsis;white-space:nowrap;
                    max-width:160px;display:block">
            <?= htmlspecialchars($pp['title']) ?>
          </a>
          <span style="font-size:0.78rem;color:var(--ink-muted);white-space:nowrap;flex-shrink:0">
            <?= number_format($pp['views']) ?> views
          </span>
        </div>
        <?php endwhile; ?>
      </div>
    </div>

    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">⚡ Quick Actions</div></div>
      <div class="admin-card-body" style="display:flex;flex-direction:column;gap:10px">
        <a href="create-post.php" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Write New Post</a>
        <?php if(isAuthor()): ?>
        <a href="comments.php" class="btn btn-outline">
          <i class="fa-solid fa-comments"></i> Moderate Comments
          <?php if(!empty($pending_comments) && $pending_comments > 0): ?>
          <span style="background:var(--pistachio);color:#fff;border-radius:20px;padding:1px 7px;font-size:0.78rem"><?= $pending_comments ?></span>
          <?php endif; ?>
        </a>
        <?php endif; ?>
        <?php if(isEditor()): ?>
        <a href="categories.php" class="btn btn-ghost"><i class="fa-solid fa-folder"></i> Manage Categories</a>
        <?php endif; ?>
        <?php if(isAdmin()): ?>
        <a href="users.php" class="btn btn-ghost"><i class="fa-solid fa-users"></i> Manage Users</a>
        <?php endif; ?>
        <a href="<?= SITE_URL ?>" target="_blank" class="btn btn-ghost">
          <i class="fa-solid fa-arrow-up-right-from-square"></i> View Live Site
        </a>
      </div>
    </div>
  </div>

</div><!-- /dashboard-main-grid -->

<!-- Recent Comments -->
<div class="admin-card" style="margin-top:24px">
  <div class="admin-card-header">
    <div class="admin-card-title">💬 Latest Comments</div>
    <a href="comments.php" class="btn btn-ghost btn-sm">View All →</a>
  </div>
  <?php
  $comments_list = [];
  while ($rc = $recent_comments->fetch_assoc()) $comments_list[] = $rc;
  ?>
  <?php if (empty($comments_list)): ?>
  <div style="display:flex;flex-direction:column;align-items:center;justify-content:center;
              gap:10px;padding:52px 24px;text-align:center">
    <div style="width:60px;height:60px;border-radius:50%;background:var(--pistachio-pale);
                display:flex;align-items:center;justify-content:center;font-size:1.7rem">💬</div>
    <div style="font-weight:700;font-size:1rem;color:var(--ink)">No comments yet</div>
    <div style="font-size:0.88rem;color:var(--ink-muted);max-width:320px;line-height:1.6">
      Reader comments will appear here once your posts start getting engagement.
    </div>
  </div>
  <?php else: ?>
  <div class="table-scroll-wrap">
    <table class="admin-table">
      <thead>
        <tr>
          <th>Author</th>
          <th style="min-width:200px">Comment</th>
          <th style="min-width:140px">Post</th>
          <th>Status</th>
          <th>Date</th>
          <th style="width:80px"></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($comments_list as $rc): ?>
        <tr>
          <td style="white-space:nowrap"><?= htmlspecialchars($rc['user_name'] ?? $rc['guest_name'] ?? 'Guest') ?></td>
          <td style="max-width:260px;word-break:break-word;overflow-wrap:break-word;
                     white-space:normal;font-size:0.88rem;line-height:1.5">
            <?= htmlspecialchars(mb_substr($rc['comment'], 0, 120)) ?><?= mb_strlen($rc['comment']) > 120 ? '…' : '' ?>
          </td>
          <td>
            <?php if($rc['slug'] && $rc['post_title']): ?>
            <a href="<?= SITE_URL ?>/post.php?slug=<?= $rc['slug'] ?>" target="_blank"
               style="font-size:0.85rem;color:var(--pistachio-dark);
                      display:block;overflow:hidden;text-overflow:ellipsis;
                      white-space:nowrap;max-width:160px; font-weight:500">
              <?= htmlspecialchars(substr($rc['post_title'],0,40)) ?>
            </a>
            <?php elseif($rc['post_title']): ?>
            <span style="font-size:0.85rem;color:var(--ink-muted);font: weight 500px;"><?= htmlspecialchars(substr($rc['post_title'],0,40)) ?></span>
            <?php else: ?>
            <span style="color:var(--ink-faint);font-size:0.82rem">—</span>
            <?php endif; ?>
          </td>
          <td><span class="status-badge status-<?= $rc['status'] ?>"><?= ucfirst($rc['status']) ?></span></td>
          <td style="white-space:nowrap"><?= timeAgo($rc['created_at']) ?></td>
          <td>
            <div class="table-actions">
              <?php if(isAdmin() || isEditor() || (int)$rc['post_author_id'] === (int)$_SESSION['user_id']): ?>
                <?php if($rc['status'] !== 'approved'): ?>
                <a href="comments.php?approve=<?= $rc['id'] ?>" class="action-btn approve" title="Approve">
                  <i class="fa-solid fa-check"></i>
                </a>
                <?php endif; ?>
                <a href="comments.php?delete=<?= $rc['id'] ?>" class="action-btn delete"
                   data-confirm="Delete this comment?" title="Delete">
                  <i class="fa-solid fa-trash"></i>
                </a>
              <?php else: ?>
                <span style="font-size:0.78rem;color:var(--ink-faint);padding:4px 8px">—</span>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>