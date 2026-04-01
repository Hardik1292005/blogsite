<?php
$admin_page = 'dashboard';
$admin_title = 'Dashboard';
require_once __DIR__ . '/header.php';

// Scope filter — admins see all, authors see only their own
$uid = (int)$_SESSION['user_id'];
$is_admin_view = isAdmin() || isEditor();
$scope_posts   = $is_admin_view ? "" : "AND author_id=$uid";
$scope_posts_w = $is_admin_view ? "" : "WHERE author_id=$uid";

// Stats
$total_posts      = $conn->query("SELECT COUNT(*) as c FROM posts WHERE status='published' $scope_posts")->fetch_assoc()['c'];
$total_drafts     = $conn->query("SELECT COUNT(*) as c FROM posts WHERE status='draft' $scope_posts")->fetch_assoc()['c'];
$total_users      = $is_admin_view ? $conn->query("SELECT COUNT(*) as c FROM users")->fetch_assoc()['c'] : null;
$total_views      = $conn->query("SELECT SUM(views) as c FROM posts $scope_posts_w")->fetch_assoc()['c'] ?? 0;
$total_likes      = $conn->query("SELECT SUM(likes) as c FROM posts $scope_posts_w")->fetch_assoc()['c'] ?? 0;
$total_subscribers= $is_admin_view ? $conn->query("SELECT COUNT(*) as c FROM newsletter")->fetch_assoc()['c'] : null;

// Comments scoped to author's posts
$comment_join  = $is_admin_view ? "" : "AND p.author_id=$uid";
$total_comments    = $conn->query("SELECT COUNT(*) as c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='approved' $comment_join")->fetch_assoc()['c'];
$rejected_comments = $conn->query("SELECT COUNT(*) as c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='rejected' $comment_join")->fetch_assoc()['c'];

// Avg views per post
$avg_views = $total_posts > 0 ? round($total_views / $total_posts, 1) : 0;

// Avg reading time
$avg_words = $conn->query("SELECT AVG(LENGTH(content)-LENGTH(REPLACE(content,' ',''))) as w FROM posts WHERE status='published' $scope_posts")->fetch_assoc()['w'];
$avg_read  = $avg_words ? ceil($avg_words / 200) : 0;

// Saved posts count (site-wide for admin, own posts for author)
if ($is_admin_view) {
    $total_saved = (int)($conn->query("SELECT COUNT(*) as c FROM saved_posts")->fetch_assoc()['c'] ?? 0);
} else {
    $total_saved = (int)($conn->query("SELECT COUNT(*) as c FROM saved_posts sp INNER JOIN posts p ON sp.post_id=p.id WHERE p.author_id=$uid")->fetch_assoc()['c'] ?? 0);
}

// Active membership plans site-wide (admin only)
if ($is_admin_view) {
    $total_active_plans   = (int)$conn->query("SELECT COUNT(*) as c FROM membership_plans WHERE is_active=1")->fetch_assoc()['c'];
    $total_active_members = (int)$conn->query("SELECT COUNT(*) as c FROM membership_subscriptions WHERE status='active'")->fetch_assoc()['c'];
}

// Membership earnings (authors only)
$membership_earned = null;
if (!$is_admin_view) {
    $r = $conn->query("SELECT SUM(amount_paid) as c FROM membership_subscriptions WHERE author_id=$uid AND status IN ('active','cancelled')");
    $membership_earned = $r ? ($r->fetch_assoc()['c'] ?? 0) : 0;
    $active_members = (int)$conn->query("SELECT COUNT(*) as c FROM membership_subscriptions WHERE author_id=$uid AND status='active'")->fetch_assoc()['c'];
}

// Recent posts
$recent_posts = $conn->query("
  SELECT p.*, u.name as author_name, c.name as cat_name
  FROM posts p
  LEFT JOIN users u ON p.author_id=u.id
  LEFT JOIN categories c ON p.category_id=c.id
  " . ($is_admin_view ? "" : "WHERE p.author_id=$uid") . "
  ORDER BY p.created_at DESC LIMIT 6
");

// Recent comments
$recent_comments = $conn->query("
  SELECT cm.*, p.title as post_title, p.slug, p.author_id as post_author_id, u.name as user_name
  FROM comments cm
  INNER JOIN posts p ON cm.post_id=p.id
  LEFT JOIN users u ON cm.user_id=u.id
  WHERE cm.status='approved' $comment_join
  ORDER BY cm.created_at DESC LIMIT 5
");

// Popular posts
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
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-orange"><i class="fa-solid fa-users"></i></div>
    </div>
    <div class="stat-value"><?= number_format($total_users) ?></div>
    <div class="stat-label">Registered Users</div>
  </div>
  <?php else: ?>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-orange"><i class="fa-solid fa-users"></i></div>
    </div>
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
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-brown"><i class="fa-solid fa-heart"></i></div>
    </div>
    <div class="stat-value"><?= number_format($total_likes) ?></div>
    <div class="stat-label"><?= $is_admin_view ? 'Post Likes' : 'My Post Likes' ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon" style="background:#eef2ff"><i class="fa-solid fa-bookmark" style="color:#6366f1"></i></div>
    </div>
    <div class="stat-value" style="color:#6366f1"><?= number_format($total_saved) ?></div>
    <div class="stat-label"><?= $is_admin_view ? 'Total Saved Posts' : 'My Posts Saved' ?></div>
  </div>
  <?php if ($is_admin_view): ?>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-green"><i class="fa-solid fa-envelope"></i></div>
    </div>
    <div class="stat-value"><?= number_format($total_subscribers) ?></div>
    <div class="stat-label">Newsletter Subscribers</div>
  </div>
  <?php else: ?>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-green"><i class="fa-solid fa-indian-rupee-sign"></i></div>
    </div>
    <div class="stat-value">₹<?= number_format($membership_earned, 0) ?></div>
    <div class="stat-label">Membership Earned</div>
  </div>
  <?php endif; ?>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-blue"><i class="fa-solid fa-pen-to-square"></i></div>
    </div>
    <div class="stat-value"><?= number_format($total_drafts) ?></div>
    <div class="stat-label">Draft Posts</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-orange"><i class="fa-solid fa-chart-bar"></i></div>
    </div>
    <div class="stat-value"><?= number_format($avg_views, 1) ?></div>
    <div class="stat-label">Avg. Views per Post</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon stat-icon-blue"><i class="fa-solid fa-clock"></i></div>
    </div>
    <div class="stat-value"><?= $avg_read ?>m</div>
    <div class="stat-label">Avg. Reading Time</div>
  </div>
  <?php if ($is_admin_view): ?>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon" style="background:#fef9ec"><i class="fa-solid fa-crown" style="color:#d97706"></i></div>
    </div>
    <div class="stat-value" style="color:#d97706"><?= number_format($total_active_plans) ?></div>
    <div class="stat-label">Active Membership Plans</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header">
      <div class="stat-card-icon" style="background:#fef3c7"><i class="fa-solid fa-star" style="color:#f59e0b"></i></div>
    </div>
    <div class="stat-value" style="color:#f59e0b"><?= number_format($total_active_members) ?></div>
    <div class="stat-label">Active Members (Site-wide)</div>
  </div>
  <?php endif; ?>
</div>

<div style="display:grid;grid-template-columns:2fr 1fr;gap:24px">
  <!-- Recent Posts Table -->
  <div class="admin-card">
    <div class="admin-card-header">
      <div class="admin-card-title">Recent Posts</div>
      <a href="posts.php" class="btn btn-ghost btn-sm">View All →</a>
    </div>
    <div style="overflow-x:auto">
      <table class="admin-table">
        <thead>
          <tr><th>Title</th><th>Author</th><th>Category</th><th>Status</th><th>Views</th><th>Date</th><th></th></tr>
        </thead>
        <tbody>
          <?php while ($rp = $recent_posts->fetch_assoc()): ?>
          <tr>
            <td class="td-title"><a href="<?= SITE_URL ?>/post.php?slug=<?= $rp['slug'] ?>" target="_blank"><?= htmlspecialchars($rp['title']) ?></a><?php if(!empty($rp['is_members_only'])): ?><span style="display:inline-flex;align-items:center;justify-content:center;width:16px;height:16px;min-width:16px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);margin-left:6px;vertical-align:middle;" title="Members Only"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span><?php endif; ?></td>
            <td><?= htmlspecialchars($rp['author_name'] ?? '-') ?></td>
            <td><?= htmlspecialchars($rp['cat_name'] ?? '-') ?></td>
            <td><span class="status-badge status-<?= $rp['status'] ?>"><?= ucfirst($rp['status']) ?></span></td>
            <td><?= number_format($rp['views']) ?></td>
            <td><?= date('M j', strtotime($rp['created_at'])) ?></td>
            <td>
              <div class="table-actions">
                <?php if (isAdmin() || isEditor() || $rp['author_id'] == $_SESSION['user_id']): ?>
                <a href="create-post.php?edit=<?= $rp['id'] ?>" class="action-link edit" title="Edit"><i class="fa-solid fa-pencil"></i></a>
                <a href="posts.php?delete=<?= $rp['id'] ?>" class="action-link delete-link" data-confirm="Delete this post?" title="Delete"><i class="fa-solid fa-trash"></i></a>
                <?php else: ?>
                <span style="font-size:0.78rem;color:var(--ink-faint);padding:4px 8px">—</span>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endwhile; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Quick Stats / Popular -->
  <div>
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">🔥 Top Posts</div></div>
      <div class="admin-card-body" style="padding:12px 0">
        <?php while ($pp = $popular_posts->fetch_assoc()): ?>
        <div style="padding:12px 20px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center">
          <a href="<?= SITE_URL ?>/post.php?slug=<?= $pp['slug'] ?>" target="_blank" style="font-size:0.88rem;color:var(--ink);max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= htmlspecialchars($pp['title']) ?></a>
          <span style="font-size:0.78rem;color:var(--ink-muted)"><?= number_format($pp['views']) ?> views</span>
        </div>
        <?php endwhile; ?>
      </div>
    </div>

    <!-- Quick Actions -->
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">⚡ Quick Actions</div></div>
      <div class="admin-card-body" style="display:flex;flex-direction:column;gap:10px">
        <a href="create-post.php" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Write New Post</a>
        <?php if(isAuthor()): ?>
        <a href="comments.php" class="btn btn-outline"><i class="fa-solid fa-comments"></i> Moderate Comments <?php if($pending_comments > 0): ?><span style="background:var(--pistachio);color:#fff;border-radius:20px;padding:1px 7px;font-size:0.78rem"><?= $pending_comments ?></span><?php endif; ?></a>
        <?php endif; ?>
        <?php if(isEditor()): ?>
        <a href="categories.php" class="btn btn-ghost"><i class="fa-solid fa-folder"></i> Manage Categories</a>
        <?php endif; ?>
        <?php if(isAdmin()): ?>
        <a href="users.php" class="btn btn-ghost"><i class="fa-solid fa-users"></i> Manage Users</a>
        <?php endif; ?>
        <a href="<?= SITE_URL ?>" target="_blank" class="btn btn-ghost"><i class="fa-solid fa-arrow-up-right-from-square"></i> View Live Site</a>
      </div>
    </div>
  </div>
</div>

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
  <div style="display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;padding:52px 24px;text-align:center">
    <div style="width:60px;height:60px;border-radius:50%;background:var(--pistachio-pale);display:flex;align-items:center;justify-content:center;font-size:1.7rem">💬</div>
    <div style="font-weight:700;font-size:1rem;color:var(--ink)">No comments yet</div>
    <div style="font-size:0.88rem;color:var(--ink-muted);max-width:320px;line-height:1.6">Reader comments will appear here once your posts start getting engagement.</div>
  </div>
  <?php else: ?>
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead>
        <tr><th>Author</th><th>Comment</th><th>Post</th><th>Status</th><th>Date</th><th></th></tr>
      </thead>
      <tbody>
        <?php foreach ($comments_list as $rc): ?>
        <tr>
          <td><?= htmlspecialchars($rc['user_name'] ?? $rc['guest_name'] ?? 'Guest') ?></td>
          <td style="max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= htmlspecialchars($rc['comment']) ?></td>
          <td>
            <?php if($rc['slug'] && $rc['post_title']): ?>
            <a href="<?= SITE_URL ?>/post.php?slug=<?= $rc['slug'] ?>" target="_blank" style="font-size:0.85rem;color:var(--pistachio-dark)"><?= htmlspecialchars(substr($rc['post_title'],0,40)) ?></a>
            <?php elseif($rc['post_title']): ?>
            <span style="font-size:0.85rem;color:var(--ink-muted)"><?= htmlspecialchars(substr($rc['post_title'],0,40)) ?></span>
            <?php else: ?>
            <span style="color:var(--ink-faint);font-size:0.82rem">—</span>
            <?php endif; ?>
          </td>
          <td><span class="status-badge status-<?= $rc['status'] ?>"><?= ucfirst($rc['status']) ?></span></td>
          <td><?= timeAgo($rc['created_at']) ?></td>
          <td>
            <div class="table-actions">
              <?php if(isAdmin() || isEditor() || (int)$rc['post_author_id'] === (int)$_SESSION['user_id']): ?>
                <?php if($rc['status'] !== 'approved'): ?>
                <a href="comments.php?approve=<?= $rc['id'] ?>" class="action-btn approve" title="Approve"><i class="fa-solid fa-check"></i></a>
                <?php endif; ?>
                <a href="comments.php?delete=<?= $rc['id'] ?>" class="action-btn delete" data-confirm="Delete this comment?" title="Delete"><i class="fa-solid fa-trash"></i></a>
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