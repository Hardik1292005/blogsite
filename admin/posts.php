<?php
$admin_page  = 'posts';
$admin_title = 'Manage Posts';

// ── ALL ACTIONS FIRST — before header.php outputs any HTML ──────────────────
require_once __DIR__ . '/../config/database.php';

// Handle delete
if (isset($_GET['delete']) && isLoggedIn()) {
    $del_id = (int)$_GET['delete'];
    if (isAdmin() || isEditor()) {
        $conn->query("DELETE FROM posts WHERE id=$del_id");
    } else {
        $conn->query("DELETE FROM posts WHERE id=$del_id AND author_id={$_SESSION['user_id']}");
    }
    $conn->query("DELETE FROM post_tags  WHERE post_id=$del_id");
    $conn->query("DELETE FROM comments   WHERE post_id=$del_id");
    $conn->query("DELETE FROM post_likes WHERE post_id=$del_id");
    $conn->query("DELETE FROM saved_posts WHERE post_id=$del_id");
    frameRedirect('posts.php?msg=deleted');
}

// Handle toggle status
if (isset($_GET['toggle']) && isEditor()) {
    $tid = (int)$_GET['toggle'];
    $cur = $conn->query("SELECT status FROM posts WHERE id=$tid")->fetch_assoc()['status'];
    $new = $cur === 'published' ? 'draft' : 'published';
    $conn->query("UPDATE posts SET status='$new' WHERE id=$tid");
    frameRedirect('posts.php');
}

// Handle feature toggle
if (isset($_GET['feature']) && isAdmin()) {
    $fid   = (int)$_GET['feature'];
    $cur_f = $conn->query("SELECT featured FROM posts WHERE id=$fid")->fetch_assoc()['featured'];
    $conn->query("UPDATE posts SET featured=" . ($cur_f ? 0 : 1) . " WHERE id=$fid");
    frameRedirect('posts.php');
}

// Handle bulk delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete'])) {
    $ids = array_map('intval', $_POST['selected_ids'] ?? []);
    foreach ($ids as $did) {
        $owned = $conn->query("SELECT author_id FROM posts WHERE id=$did")->fetch_assoc();
        if (!$owned) continue;
        if (!isAdmin() && !isEditor() && (int)$owned['author_id'] !== (int)$_SESSION['user_id']) continue;
        $conn->query("DELETE FROM posts       WHERE id=$did");
        $conn->query("DELETE FROM post_tags   WHERE post_id=$did");
        $conn->query("DELETE FROM comments    WHERE post_id=$did");
        $conn->query("DELETE FROM post_likes  WHERE post_id=$did");
        $conn->query("DELETE FROM saved_posts WHERE post_id=$did");
    }
    $count = count($ids);
    frameRedirect("posts.php?msg=bulk_deleted&count=$count");
}

// ── NOW safe to output HTML ──────────────────────────────────────────────────
require_once __DIR__ . '/header.php';

$msg = $_GET['msg'] ?? '';
$search = sanitize($conn, $_GET['search'] ?? '');
$status_filter = in_array($_GET['status'] ?? '', ['published','draft','scheduled']) ? $_GET['status'] : '';

$searching = ($search !== '');
$per_page  = $searching ? 9999 : 15;
$page      = $searching ? 1 : max(1, (int)($_GET['page'] ?? 1));
$offset    = ($page - 1) * $per_page;

$where = (isAdmin() || isEditor()) ? "1=1" : "p.author_id={$_SESSION['user_id']}";
if ($search) $where .= " AND (p.title LIKE '%$search%' OR u.name LIKE '%$search%' OR c.name LIKE '%$search%')";
if ($status_filter) $where .= " AND p.status='$status_filter'";

$total = $conn->query("SELECT COUNT(*) as c FROM posts p LEFT JOIN users u ON p.author_id=u.id LEFT JOIN categories c ON p.category_id=c.id WHERE $where")->fetch_assoc()['c'];
$total_pages = $searching ? 1 : ceil($total / $per_page);
$posts = $conn->query("
  SELECT p.*, u.name as author_name, c.name as cat_name,
         (SELECT COUNT(*) FROM saved_posts sp WHERE sp.post_id=p.id) as saved_count
  FROM posts p LEFT JOIN users u ON p.author_id=u.id LEFT JOIN categories c ON p.category_id=c.id
  WHERE $where ORDER BY p.created_at DESC" . ($searching ? "" : " LIMIT $per_page OFFSET $offset") . "
");
?>


<?php if($msg==='deleted'): ?><div class="alert alert-success">✅ Post deleted successfully.</div><?php endif; ?>
<?php if($msg==='saved'): ?><div class="alert alert-success">✅ Post saved successfully.</div><?php endif; ?>
<?php if($msg==='bulk_deleted'): ?><div class="alert alert-success">✅ <?= (int)($_GET['count']??0) ?> post(s) deleted successfully.</div><?php endif; ?>

<div class="admin-page-header">
  <div>
    <h1 class="admin-page-title">All Posts</h1>
    <p class="admin-page-subtitle">
      <?php if($searching): ?>
        <?= number_format($total) ?> post<?= $total!==1?'s':'' ?> matched
        <span style="color:var(--ink-faint)">for</span>
        "<strong><?= htmlspecialchars($search) ?></strong>"
        <a href="posts.php<?= $status_filter ? '?status='.$status_filter : '' ?>"
           style="margin-left:8px;font-size:0.82rem;color:var(--ink-muted);text-decoration:underline">✕ Clear</a>
      <?php else: ?>
        <?= number_format($total) ?> post<?= $total!==1?'s':'' ?> total
      <?php endif; ?>
    </p>
  </div>
  <a href="create-post.php" class="btn btn-primary"><i class="fa-solid fa-plus"></i> New Post</a>
</div>

<div class="admin-card">
  <div class="admin-card-header">
    <div class="table-toolbar">
      <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <div style="position:relative">
          <input type="text" name="search" id="postLiveSearch" class="search-input"
            placeholder="Search posts..." value="<?= htmlspecialchars($search) ?>"
            autocomplete="off" />
          <span id="postSearchSpinner" style="display:none;position:absolute;right:10px;top:50%;transform:translateY(-50%)">
            <i class="fa-solid fa-spinner fa-spin" style="color:var(--ink-muted);font-size:0.85rem"></i>
          </span>
        </div>
        <select name="status" class="search-input" style="width:auto" onchange="this.form.submit()">
          <option value="">All Status</option>
          <option value="published" <?= $status_filter==='published'?'selected':'' ?>>Published</option>
          <option value="draft" <?= $status_filter==='draft'?'selected':'' ?>>Draft</option>
          <option value="scheduled" <?= $status_filter==='scheduled'?'selected':'' ?>>Scheduled</option>
        </select>
        <button type="submit" class="btn btn-ghost btn-sm"><i class="fa-solid fa-magnifying-glass"></i></button>
        <?php if($search||$status_filter): ?><a href="posts.php" class="btn btn-ghost btn-sm">✕ Clear</a><?php endif; ?>
      </form>
    </div>
    <div style="font-size:0.82rem;color:var(--ink-muted)">
      <a href="posts.php" style="<?= !$status_filter?'color:var(--pistachio-dark);font-weight:600':'' ?>">All (<?= $conn->query("SELECT COUNT(*) as c FROM posts ".(!isAdmin() && !isEditor() ? "WHERE author_id={$_SESSION['user_id']}" : ""))->fetch_assoc()['c'] ?>)</a> ·
      <a href="posts.php?status=published" style="<?= $status_filter==='published'?'color:var(--pistachio-dark);font-weight:600':'' ?>">Published</a> ·
      <a href="posts.php?status=draft" style="<?= $status_filter==='draft'?'color:var(--pistachio-dark);font-weight:600':'' ?>">Drafts</a>
    </div>
  </div>
  <div style="overflow-x:auto">
  <form method="POST" id="bulkForm">
    <input type="hidden" name="bulk_delete" value="1">

    <div class="bulk-bar" id="bulkBar">
      <span class="bulk-count"><span id="bulkCount">0</span> post(s) selected</span>
      <button type="button" class="bulk-cancel" onclick="clearSelection()">✕ Cancel</button>
      <button type="button" class="bulk-del-btn" id="bulkDeleteBtn" onclick="confirmBulkDelete()">
        <i class="fa-solid fa-trash"></i> Delete Selected
      </button>
    </div>

    <table class="admin-table">
      <thead>
        <tr>
          <th style="width:36px"><input type="checkbox" id="selectAll" class="cmt-chk" title="Select all"></th>
          <th style="width:56px">Image</th>
          <th style="width:180px;max-width:180px">Title</th>
          <?php if(isAdmin() || isEditor()): ?><th>Author</th><?php endif; ?>
          <th style="min-width:120px">Category</th>
          <th style="width:90px">Status</th>
          <th style="width:70px;text-align:center">Featured</th>
          <th style="width:65px;text-align:right">Views</th>
          <th style="width:55px;text-align:right">Likes</th>
          <th style="width:60px;text-align:right">Saved</th>
          <th style="width:90px">Created</th>
          <th style="width:110px">Updated</th>
          <th style="width:100px">Actions</th>
        </tr>
      </thead>
      <tbody id="postTableBody">
        <?php while($p = $posts->fetch_assoc()):
          $can_delete = isAdmin() || isEditor() || (int)$p['author_id'] === (int)$_SESSION['user_id'];
          $search_str = strtolower(implode(' ', [
              $p['title'] ?? '',
              $p['author_name'] ?? '',
              $p['cat_name'] ?? '',
              $p['status'] ?? '',
          ]));

          // ── CREATED column logic ─────────────────────────────────────────
          // $is_scheduled  : post is still pending its schedule (future)
          // $was_scheduled : post had a scheduled_at and is now published
          //                  → show scheduled_at as the "Published on" time
          //                    (i.e. when it actually went live, not when
          //                    the author clicked Save)
          $is_scheduled  = ($p['status'] === 'scheduled' && !empty($p['scheduled_at']));
          $was_scheduled = ($p['status'] === 'published'  && !empty($p['scheduled_at']));

          // Decide which timestamp to display in the Created column
          $created_display_ts = ($is_scheduled || $was_scheduled)
              ? strtotime($p['scheduled_at'])
              : strtotime($p['created_at']);
        ?>
        <tr class="post-row" data-id="<?= $p['id'] ?>" data-search="<?= htmlspecialchars($search_str) ?>">
          <td>
            <?php if($can_delete): ?>
            <input type="checkbox" name="selected_ids[]" value="<?= $p['id'] ?>" class="row-check cmt-chk"
            <?php endif; ?>
          </td>
          <td>
            <?php if($p['featured_image']): ?>
            <img src="<?= UPLOADS_URL . $p['featured_image'] ?>" class="thumbnail-sm" alt="" />
            <?php else: ?>
            <div class="thumbnail-sm" style="display:flex;align-items:center;justify-content:center;font-size:1.2rem">📄</div>
            <?php endif; ?>
          </td>
          <td class="td-title">
            <a href="<?= SITE_URL ?>/post.php?slug=<?= $p['slug'] ?>" target="_blank"><?= htmlspecialchars($p['title']) ?></a>
            <?php if(!empty($p['is_members_only'])): ?>
            <span style="display:inline-flex;align-items:center;justify-content:center;width:18px;height:18px;min-width:18px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);margin-left:6px;vertical-align:middle;" title="Members Only"><i class="fa-solid fa-star" style="font-size:0.4rem;color:#fff;line-height:1;"></i></span>
            <?php endif; ?>
          </td>
          <?php if(isAdmin() || isEditor()): ?>
            <td style="font-size:0.85rem"><?= htmlspecialchars($p['author_name']??'-') ?></td>
            <?php endif; ?>
          <td style="font-size:0.85rem;min-width:110px;padding-left:16px;padding-right:16px;white-space:normal;word-break:break-word;line-height:1.4"><?= htmlspecialchars($p['cat_name']??'-') ?></td>
          <td>
            <span class="status-badge status-<?= $p['status'] ?>"><?= ucfirst($p['status']) ?></span>
          </td>
          <td style="text-align:center;font-size:1.1rem">
            <?= $p['featured'] ? '⭐' : '<span style="color:var(--ink-faint)">☆</span>' ?>
          </td>
          <td style="font-size:0.85rem;text-align:right"><?= number_format($p['views']) ?></td>
          <td style="font-size:0.85rem;text-align:right">
            <?php if ($p['likes'] > 0): ?>
            <span style="color:#e74c3c">❤️ <?= number_format($p['likes']) ?></span>
            <?php else: ?>
            <span style="color:var(--ink-faint)">—</span>
            <?php endif; ?>
          </td>
          <td style="font-size:0.85rem;text-align:right">
            <?php if ($p['saved_count'] > 0): ?>
            <span style="color:#6366f1"><i class="fa-solid fa-bookmark" style="font-size:0.75rem"></i> <?= number_format($p['saved_count']) ?></span>
            <?php else: ?>
            <span style="color:var(--ink-faint)">—</span>
            <?php endif; ?>
          </td>

          <!-- ── Created / Publishes-on / Published-on column ───────────────
               • status=scheduled + scheduled_at  → orange  "Publishes on"
               • status=published + scheduled_at  → green   "Published on"
                 (shows when the post actually went live, not save-time)
               • all other statuses               → grey    created_at
          ──────────────────────────────────────────────────────────────────── -->
          <td style="font-size:0.82rem;color:<?= $is_scheduled ? '#e65100' : ($was_scheduled ? 'var(--pistachio-dark)' : 'var(--ink-muted)') ?>">
            <?php if ($is_scheduled): ?>
              <div style="font-size:0.68rem;font-weight:700;color:#e65100;text-transform:uppercase;letter-spacing:.04em;margin-bottom:2px">Publishes on</div>
            <?php elseif ($was_scheduled): ?>
              <div style="font-size:0.68rem;font-weight:700;color:var(--pistachio-dark);text-transform:uppercase;letter-spacing:.04em;margin-bottom:2px">Published on</div>
            <?php endif; ?>
            <span style="<?= ($is_scheduled || $was_scheduled) ? 'font-weight:600' : '' ?>">
              <?= date('M j, Y', $created_display_ts) ?>
            </span>
            <div style="font-size:0.72rem;color:<?= $is_scheduled ? '#e65100' : ($was_scheduled ? 'var(--pistachio-dark)' : 'var(--ink-faint)') ?>">
              <?= date('h:i A', $created_display_ts) ?>
            </div>
          </td>

          <td style="font-size:0.82rem">
            <?php
              $created = $p['created_at'] ?? '';
              $updated = $p['updated_at'] ?? '';
              $was_updated = $updated && $updated !== $created
                             && strtotime($updated) > strtotime($created) + 60;
            ?>
            <?php if ($was_updated): ?>
              <span style="color:var(--pistachio-dark);font-weight:600"><?= date('M j, Y', strtotime($updated)) ?></span>
              <div style="font-size:0.72rem;color:var(--ink-muted)"><?= date('h:i A', strtotime($updated)) ?></div>
            <?php else: ?>
              <span style="color:var(--ink-faint)">—</span>
            <?php endif; ?>
          </td>

          <td>
            <div class="table-actions">
              <?php if($can_delete): ?>
              <a href="create-post.php?edit=<?= $p['id'] ?>" class="action-btn" title="Edit"><i class="fa-solid fa-pencil"></i></a>
              <?php endif; ?>
              <a href="<?= SITE_URL ?>/post.php?slug=<?= $p['slug'] ?>" target="_blank" class="action-btn" title="View"><i class="fa-solid fa-eye"></i></a>
              <?php if($can_delete): ?>
              <a href="posts.php?delete=<?= $p['id'] ?>"
                 class="action-btn delete"
                 data-confirm="Delete '<?= htmlspecialchars(addslashes($p['title'])) ?>'? This cannot be undone."
                 data-confirm-ok="Delete"
                 title="Delete">
                <i class="fa-solid fa-trash"></i>
              </a>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endwhile; ?>
        <?php if($total === 0): ?>
        <tr><td colspan="13" style="text-align:center;padding:48px;color:var(--ink-muted)">
          <div style="font-size:2.5rem;margin-bottom:12px">📭</div>
          No posts found. <a href="create-post.php" style="color:var(--pistachio-dark)">Create your first post →</a>
        </td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </form>
  </div>
  <?php if($total_pages > 1): ?>
  <div style="padding:20px 24px;border-top:1px solid var(--border);display:flex;justify-content:center;gap:8px">
    <?php if($page>1): ?><a href="?page=<?=$page-1?>&search=<?=$search?>&status=<?=$status_filter?>" class="btn btn-ghost btn-sm">‹ Prev</a><?php endif; ?>
    <span style="padding:6px 14px;font-size:0.88rem;color:var(--ink-muted)">Page <?=$page?> of <?=$total_pages?></span>
    <?php if($page<$total_pages): ?><a href="?page=<?=$page+1?>&search=<?=$search?>&status=<?=$status_filter?>" class="btn btn-ghost btn-sm">Next ›</a><?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<script>
const selectAll = document.getElementById('selectAll');
const bulkBar   = document.getElementById('bulkBar');
const bulkCount = document.getElementById('bulkCount');

function updateBulkBar() {
  const checked = document.querySelectorAll('.row-check:checked');
  const total   = document.querySelectorAll('.row-check').length;
  bulkCount.textContent = checked.length;
  bulkBar.classList.toggle('visible', checked.length > 0);
  selectAll.indeterminate = checked.length > 0 && checked.length < total;
  selectAll.checked = total > 0 && checked.length === total;
}

selectAll.addEventListener('change', () => {
  document.querySelectorAll('.row-check').forEach(cb => {
    cb.checked = selectAll.checked;
    cb.closest('tr').classList.toggle('row-selected', selectAll.checked);
  });
  updateBulkBar();
});

document.querySelectorAll('.row-check').forEach(cb => {
  cb.addEventListener('change', () => {
    cb.closest('tr').classList.toggle('row-selected', cb.checked);
    updateBulkBar();
  });
});

function clearSelection() {
  document.querySelectorAll('.row-check').forEach(cb => {
    cb.checked = false;
    cb.closest('tr').classList.remove('row-selected');
  });
  selectAll.checked = false;
  selectAll.indeterminate = false;
  updateBulkBar();
}

function confirmBulkDelete() {
  var count = document.querySelectorAll('.row-check:checked').length;
  if (!count) return;
  showAdminConfirm(
    'Are you sure?',
    'Permanently delete ' + count + ' post' + (count !== 1 ? 's' : '') + '? This cannot be undone.',
    '🗑️',
    'Delete',
    function() { document.getElementById('bulkForm').submit(); },
    '#e74c3c'
  );
}
</script>

<script>
// ── Posts search: live DOM filter while typing + full server search on Enter ───
(function () {
  var input   = document.getElementById('postLiveSearch');
  var form    = input ? input.closest('form') : null;
  var spinner = document.getElementById('postSearchSpinner');
  var tbody   = document.getElementById('postTableBody');
  var subtitle = document.querySelector('.admin-page-subtitle');
  var originalSubtitle = subtitle ? subtitle.innerHTML : '';
  var noResultRow = null;

  if (!input || !form || !tbody) return;

  function liveFilter(q) {
    q = q.toLowerCase().trim();
    if (noResultRow) { noResultRow.remove(); noResultRow = null; }
    var rows    = tbody.querySelectorAll('tr[data-search]');
    var visible = 0;
    rows.forEach(function (row) {
      var haystack = row.getAttribute('data-search') || '';
      var match    = !q || haystack.indexOf(q) !== -1;
      row.style.display = match ? '' : 'none';
      if (match) visible++;
    });
    if (q && subtitle) {
      if (visible === 0) {
        subtitle.innerHTML = '<span style="color:var(--ink-muted)">No matches on this page —</span> '
          + '<strong>press Enter</strong> to search all posts';
        noResultRow = document.createElement('tr');
        noResultRow.innerHTML = '<td colspan="12" style="text-align:center;padding:48px 20px;color:var(--ink-muted)">'
          + '<div style="font-size:1.8rem;margin-bottom:10px">🔍</div>'
          + '<div style="font-weight:700;font-size:0.95rem;color:var(--ink);margin-bottom:4px">No posts on this page match "' + q.replace(/</g,'&lt;') + '"</div>'
          + '<div style="font-size:0.85rem">Press <kbd style="background:var(--cream);border:1px solid var(--border);border-radius:5px;padding:2px 7px;font-family:monospace">Enter</kbd> to search across all pages</div>'
          + '</td>';
        tbody.appendChild(noResultRow);
      } else {
        subtitle.innerHTML = '<strong>' + visible + '</strong> match' + (visible !== 1 ? 'es' : '')
          + ' on this page — press <kbd style="background:var(--cream);border:1px solid var(--border);border-radius:5px;padding:2px 6px;font-family:monospace;font-size:0.82rem">Enter</kbd> to search all pages';
      }
    } else if (subtitle) {
      subtitle.innerHTML = originalSubtitle;
    }
  }

  input.addEventListener('input', function () { liveFilter(input.value); });

  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') {
      e.preventDefault();
      if (noResultRow) noResultRow.remove();
      spinner.style.display = 'inline-block';
      form.submit();
    }
    if (e.key === 'Escape') { input.value = ''; liveFilter(''); }
  });

  if (input.value.trim()) liveFilter(input.value);
})();
</script>