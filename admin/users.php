<?php
require_once __DIR__ . '/../config/database.php';
$admin_page = 'users';
$admin_title = 'Users';
if(!isAdmin()) { echo '<div class="alert alert-error">Admin access required.</div>'; require_once __DIR__.'/footer.php'; exit; }

// Handle actions
if(isset($_GET['block'])) {
    $uid = (int)$_GET['block'];
    if($uid !== (int)$_SESSION['user_id']) {
        $cur = $conn->query("SELECT is_blocked FROM users WHERE id=$uid")->fetch_assoc()['is_blocked'];
        $conn->query("UPDATE users SET is_blocked=" . ($cur ? 0 : 1) . " WHERE id=$uid");
    }
    frameRedirect('users.php');
}
if(isset($_GET['role_change']) && isset($_GET['id'])) {
    $uid  = (int)$_GET['id'];
    $role = in_array($_GET['role_change']??'', ['admin','editor','author','subscriber']) ? $_GET['role_change'] : 'subscriber';
    if ($uid !== (int)$_SESSION['user_id']) {
        // Get previous role before changing
        $prev_role = $conn->query("SELECT role FROM users WHERE id=$uid")->fetch_assoc()['role'] ?? '';
        $conn->query("UPDATE users SET role='$role' WHERE id=$uid");

        // Ensure notifications table exists
        $conn->query("CREATE TABLE IF NOT EXISTS user_notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            type VARCHAR(50) NOT NULL,
            title VARCHAR(200) NOT NULL,
            message TEXT NOT NULL,
            is_read TINYINT(1) DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user (user_id)
        )");

        // Notify user if demoted to subscriber
        if ($role === 'subscriber' && in_array($prev_role, ['author','editor','admin'])) {
            $prev_label = ucfirst($prev_role);
            $conn->query("INSERT INTO user_notifications (user_id, type, title, message, created_at) VALUES ($uid, 'role_demoted',
                'Your creator access has been removed',
                'Your account role has been changed from $prev_label to Subscriber. If you believe this was a mistake or would like to reapply for creator access, you can submit a new application.', UTC_TIMESTAMP())");
            // Reset their creator application so they can reapply
            $conn->query("DELETE FROM creator_applications WHERE user_id=$uid");
        }

        // Notify user if promoted
        if (in_array($role, ['author','editor']) && $prev_role === 'subscriber') {
            $new_label = ucfirst($role);
            $conn->query("INSERT INTO user_notifications (user_id, type, title, message, created_at) VALUES ($uid, 'role_promoted',
                'Congratulations! Your creator application was approved 🎉',
                'You are now a $new_label on BlogSite. Head to your dashboard to write your first post and start building your audience.', UTC_TIMESTAMP())");
        }
    }
    frameRedirect('users.php?msg=role_updated');
}
if(isset($_GET['delete'])) {
    $uid = (int)$_GET['delete'];
    if($uid !== (int)$_SESSION['user_id']) {
        $conn->query("UPDATE posts SET author_id=1 WHERE author_id=$uid");
        $conn->query("DELETE FROM users WHERE id=$uid");
    }
    frameRedirect('users.php?msg=deleted');
}


// ── Safe to output HTML now ──────────────────────────────────────────────
require_once __DIR__ . '/header.php';

$msg = $_GET['msg']??'';
$search = sanitize($conn,$_GET['search']??'');
$role_filter = in_array($_GET['role']??'',['admin','editor','author','subscriber'])?$_GET['role']:'';
$per_page=20; $page=max(1,(int)($_GET['page']??1)); $offset=($page-1)*$per_page;

$where = "1=1";
if($search) $where .= " AND (name LIKE '%$search%' OR email LIKE '%$search%')";
if($role_filter) $where .= " AND role='$role_filter'";

$total = $conn->query("SELECT COUNT(*) as c FROM users WHERE $where")->fetch_assoc()['c'];
$total_pages = ceil($total/$per_page);
$users = $conn->query("SELECT * FROM users WHERE $where ORDER BY created_at DESC LIMIT $per_page OFFSET $offset");
?>

<?php if($msg==='role_updated'): ?><div class="alert alert-success">✅ Role updated.</div><?php endif; ?>
<?php if($msg==='deleted'): ?><div class="alert alert-success">✅ User deleted.</div><?php endif; ?>

<div class="admin-page-header">
  <div>
    <h1 class="admin-page-title">Users</h1>
    <p class="admin-page-subtitle"><?= number_format($total) ?> user<?= $total!==1?'s':'' ?></p>
  </div>
</div>

<div class="admin-card">
  <div class="admin-card-header">
    <div class="table-toolbar">
      <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap">
        <div style="position:relative">
          <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.85rem;pointer-events:none"></i>
          <input type="text" name="search" id="userLiveSearch" class="search-input"
            placeholder="Search name or email..."
            value="<?= htmlspecialchars($search) ?>"
            style="padding-left:34px;min-width:220px"
            autocomplete="off" />
          <span id="userSearchSpinner" style="display:none;position:absolute;right:10px;top:50%;transform:translateY(-50%)">
            <i class="fa-solid fa-circle-notch fa-spin" style="color:var(--pistachio-dark);font-size:0.8rem"></i>
          </span>
        </div>
        <select name="role" class="search-input" style="width:auto" onchange="this.form.submit()">
          <option value="">All Roles</option>
          <option value="admin" <?= $role_filter==='admin'?'selected':'' ?>>Admin</option>
          <option value="editor" <?= $role_filter==='editor'?'selected':'' ?>>Editor</option>
          <option value="author" <?= $role_filter==='author'?'selected':'' ?>>Author</option>
          <option value="subscriber" <?= $role_filter==='subscriber'?'selected':'' ?>>Subscriber</option>
        </select>
        <button type="submit" class="btn btn-ghost btn-sm"><i class="fa-solid fa-magnifying-glass"></i></button>
        <?php if($search||$role_filter): ?><a href="users.php" class="btn btn-ghost btn-sm">✕ Clear</a><?php endif; ?>
      </form>
    </div>
  </div>
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead>
        <tr><th>User</th><th>Email</th><th>Mobile</th><th>Role</th><th>Status</th><th>Joined</th><th>Actions</th></tr>
      </thead>
      <tbody id="userTableBody">
        <?php while($u = $users->fetch_assoc()): ?>
        <tr data-search="<?= strtolower(htmlspecialchars($u['name'] . ' ' . $u['email'] . ' ' . $u['role'] . ' ' . ($u['phone'] ?? ''))) ?>">
          <td>
            <div class="user-cell">
              <div class="user-cell-avatar" style="background:<?= $u['is_blocked']?'#e74c3c':'var(--pistachio)' ?>;flex-shrink:0">
                <?php if($u['profile_image']): ?>
                  <img src="<?= UPLOADS_URL.$u['profile_image'] ?>" style="width:100%;height:100%;object-fit:cover"/>
                <?php else: ?>
                  <?= strtoupper(substr($u['name'],0,1)) ?>
                <?php endif; ?>
              </div>
              <div style="min-width:0;flex:1">
                <?php
                  $is_author_role = in_array($u['role'], ['admin','editor','author']);
                  $profile_href   = $is_author_role
                    ? SITE_URL . '/author.php?id=' . $u['id']
                    : SITE_URL . '/subscriber-profile.php?id=' . $u['id'];
                ?>
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                  <a href="<?= $profile_href ?>" target="_self"
                     style="font-weight:600;font-size:0.9rem;color:var(--ink);text-decoration:none;
                            border-bottom:1px var(--pistachio-dark);white-space:nowrap"
                     title="View profile">
                    <?= htmlspecialchars($u['name']) ?>
                  </a>
                  <?php if($u['id']===$_SESSION['user_id']): ?>
                    <span style="font-size:0.7rem;color:var(--pistachio-dark);font-weight:600">(You)</span>
                  <?php endif; ?>
                </div>
                <?php if(!empty($u['username'])): ?>
                <div style="margin-top:3px">
                  <span style="display:inline-flex;align-items:center;gap:3px;
                               background:var(--pistachio-pale);color:var(--pistachio-dark);
                               font-size:0.72rem;font-weight:600;padding:2px 8px;
                               border-radius:100px;letter-spacing:0.01em;
                               border:1px solid var(--pistachio-light,#d4e8c8)">
                    <span style="opacity:0.7;font-size:0.65rem">@</span><?= htmlspecialchars($u['username']) ?>
                  </span>
                </div>
                <?php else: ?>
                <div style="margin-top:3px">
                  <span style="font-size:0.72rem;color:var(--ink-faint,#bbb);font-style:italic">no username</span>
                </div>
                <?php endif; ?>
              </div>
            </div>
          </td>
          <td style="font-size:0.85rem"><?= htmlspecialchars($u['email']) ?></td>
          <td style="font-size:0.85rem;white-space:nowrap">
            <?php if (!empty($u['phone'])): ?>
              <span style="display:inline-flex;align-items:center;gap:5px">
                <i class="fa-solid fa-mobile-screen" style="color:var(--pistachio-dark);font-size:0.78rem"></i>
                <?= htmlspecialchars($u['phone']) ?>
              </span>
            <?php else: ?>
              <span style="color:var(--ink-faint,#bbb);font-size:0.8rem;font-style:italic">—</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if($u['id']!==(int)$_SESSION['user_id']): ?>
            <form method="GET" style="display:inline"><input type="hidden" name="id" value="<?= $u['id'] ?>">
              <select name="role_change" class="search-input" style="width:auto;padding:4px 8px;font-size:0.78rem" onchange="this.form.submit()">
                <option value="admin" <?= $u['role']==='admin'?'selected':'' ?>>Admin</option>
                <option value="editor" <?= $u['role']==='editor'?'selected':'' ?>>Editor</option>
                <option value="author" <?= $u['role']==='author'?'selected':'' ?>>Author</option>
                <option value="subscriber" <?= $u['role']==='subscriber'?'selected':'' ?>>Subscriber</option>
              </select>
            </form>
            <?php else: ?>
            <span class="status-badge status-<?= $u['role'] ?>"><?= ucfirst($u['role']) ?></span>
            <?php endif; ?>
          </td>
          <td>
            <?php if($u['is_blocked']): ?>
            <span class="status-badge" style="background:#ffebee;color:#c62828">Blocked</span>
            <?php else: ?>
            <span class="status-badge status-approved">Active</span>
            <?php endif; ?>
          </td>
          <td style="font-size:0.82rem;color:var(--ink-muted)"><?= date('M j, Y', strtotime($u['created_at'])) ?></td>
          <td>
            <div class="table-actions">
              <?php if($u['id']!==(int)$_SESSION['user_id']): ?>
              <a href="?block=<?= $u['id'] ?>" class="action-btn" title="<?= $u['is_blocked']?'Unblock':'Block' ?>"
                style="<?= $u['is_blocked']?'color:#2e7d32':'color:#e65100' ?>">
                <i class="fa-solid fa-<?= $u['is_blocked']?'lock-open':'lock' ?>"></i>
              </a>
              <a href="?delete=<?= $u['id'] ?>" class="action-btn delete" data-confirm="Delete user '<?= addslashes($u['name']) ?>'? Their posts will be kept." title="Delete">
                <i class="fa-solid fa-trash"></i>
              </a>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
  </div>
  <?php if($total_pages>1): ?>
  <div style="padding:16px 24px;border-top:1px solid var(--border);display:flex;justify-content:center;gap:8px">
    <?php if($page>1): ?><a href="?page=<?=$page-1?>&search=<?=$search?>&role=<?=$role_filter?>" class="btn btn-ghost btn-sm">‹ Prev</a><?php endif; ?>
    <span style="padding:6px 14px;font-size:0.88rem;color:var(--ink-muted)">Page <?=$page?> / <?=$total_pages?></span>
    <?php if($page<$total_pages): ?><a href="?page=<?=$page+1?>&search=<?=$search?>&role=<?=$role_filter?>" class="btn btn-ghost btn-sm">Next ›</a><?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<script>
(function() {
  var input   = document.getElementById('userLiveSearch');
  var tbody   = document.getElementById('userTableBody');
  var spinner = document.getElementById('userSearchSpinner');
  var noResultsRow = null;
  if (!input || !tbody) return;

  input.addEventListener('input', function() {
    var q = input.value.trim().toLowerCase();
    spinner.style.display = q.length ? 'inline-block' : 'none';

    // Remove existing no-results row
    if (noResultsRow) { noResultsRow.remove(); noResultsRow = null; }

    var rows = tbody.querySelectorAll('tr[data-search]');
    var visible = 0;

    rows.forEach(function(row) {
      var haystack = row.getAttribute('data-search') || '';
      var match = !q || haystack.indexOf(q) !== -1;
      row.style.display = match ? '' : 'none';
      if (match) visible++;
    });

    spinner.style.display = 'none';

    // Show no-results message if nothing matches
    if (q && visible === 0) {
      noResultsRow = document.createElement('tr');
      noResultsRow.innerHTML = '<td colspan="7" style="text-align:center;padding:32px;color:var(--ink-muted)">'
        + '<div style="font-size:1.6rem;margin-bottom:8px">👤</div>'
        + '<div style="font-weight:600;margin-bottom:4px">No users match "' + escHtml(q) + '"</div>'
        + '<div style="font-size:0.85rem">Try a different name, email, or role</div>'
        + '</td>';
      tbody.appendChild(noResultsRow);
    }

    // Update visible count in header if present
    var countEl = document.querySelector('.admin-page-subtitle');
    if (countEl) {
      countEl.textContent = q
        ? visible + ' user' + (visible !== 1 ? 's' : '') + ' matched'
        : countEl.getAttribute('data-original') || countEl.textContent;
      if (!countEl.getAttribute('data-original')) countEl.setAttribute('data-original', countEl.textContent);
    }
  });

  function escHtml(s) { return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>