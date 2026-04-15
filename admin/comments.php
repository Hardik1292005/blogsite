<?php
require_once __DIR__ . '/../config/database.php';
$admin_page  = 'comments';
$admin_title = 'Comments';
$is_author_only = isAuthor() && !isEditor() && !isAdmin();
$uid = (int)$_SESSION['user_id'];

function canManageComment($conn, $comment_id, $uid) {
    $res = $conn->query("SELECT p.author_id FROM comments cm JOIN posts p ON cm.post_id=p.id WHERE cm.id=$comment_id");
    $row = $res ? $res->fetch_assoc() : null;
    return $row && (int)$row['author_id'] === $uid;
}

// Bulk delete (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete'])) {
    header('Content-Type: application/json');
    $ids = array_filter(array_map('intval', explode(',', $_POST['ids'] ?? '')));
    $deleted = 0;
    foreach ($ids as $cid) {
        if (!$is_author_only || canManageComment($conn, $cid, $uid)) {
            $conn->query("DELETE FROM comments WHERE id=$cid");
            $deleted += $conn->affected_rows;
        }
    }
    echo json_encode(['ok' => true, 'deleted' => $deleted]);
    exit;
}

if (isset($_GET['approve'])) {
    $cid = (int)$_GET['approve'];
    if (!$is_author_only || canManageComment($conn, $cid, $uid))
        $conn->query("UPDATE comments SET status='approved' WHERE id=$cid");
    frameRedirect('comments.php?tab='.($_GET['tab']??'all').'&status='.($_GET['status']??'approved').'&msg=approved');
}
if (isset($_GET['reject'])) {
    $cid = (int)$_GET['reject'];
    if (!$is_author_only || canManageComment($conn, $cid, $uid))
        $conn->query("UPDATE comments SET status='rejected' WHERE id=$cid");
    frameRedirect('comments.php?tab='.($_GET['tab']??'mine').'&status='.($_GET['status']??'approved').'&msg=rejected');
}
if (isset($_GET['delete'])) {
    $cid = (int)$_GET['delete'];
    if (!$is_author_only || canManageComment($conn, $cid, $uid))
        $conn->query("DELETE FROM comments WHERE id=$cid");
    frameRedirect('comments.php?tab='.($_GET['tab']??'mine').'&status='.($_GET['status']??'approved').'&msg=deleted');
}

require_once __DIR__ . '/header.php';

$msg           = $_GET['msg'] ?? '';
$active_tab    = $is_author_only ? 'mine' : (($_GET['tab'] ?? 'all') === 'mine' ? 'mine' : 'all');
$status_filter = in_array($_GET['status'] ?? '', ['approved','rejected']) ? $_GET['status'] : 'approved';
$per_page = 20; $page = max(1,(int)($_GET['page']??1)); $offset = ($page-1)*$per_page;

$all_total    = $conn->query("SELECT COUNT(*) as c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='$status_filter'")->fetch_assoc()['c'];
$all_pages    = ceil($all_total / $per_page);
$all_comments = $conn->query("SELECT cm.*, p.title as post_title, p.slug, p.author_id as post_author_id, u.name as user_name, u.profile_image as user_img FROM comments cm INNER JOIN posts p ON cm.post_id=p.id LEFT JOIN users u ON cm.user_id=u.id WHERE cm.status='$status_filter' ORDER BY cm.created_at DESC LIMIT $per_page OFFSET $offset");

$mine_join     = "INNER JOIN posts p ON cm.post_id=p.id AND p.author_id=$uid";
$mine_total    = $conn->query("SELECT COUNT(*) as c FROM comments cm $mine_join WHERE cm.status='$status_filter'")->fetch_assoc()['c'];
$mine_pages    = ceil($mine_total / $per_page);
$mine_comments = $conn->query("SELECT cm.*, p.title as post_title, p.slug, p.author_id as post_author_id, u.name as user_name, u.profile_image as user_img FROM comments cm $mine_join LEFT JOIN users u ON cm.user_id=u.id WHERE cm.status='$status_filter' ORDER BY cm.created_at DESC LIMIT $per_page OFFSET $offset");

$all_counts  = ['approved'=>$conn->query("SELECT COUNT(*) as c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='approved'")->fetch_assoc()['c'],'rejected'=>$conn->query("SELECT COUNT(*) as c FROM comments cm INNER JOIN posts p ON cm.post_id=p.id WHERE cm.status='rejected'")->fetch_assoc()['c']];
$mine_counts = ['approved'=>$conn->query("SELECT COUNT(*) as c FROM comments cm $mine_join WHERE cm.status='approved'")->fetch_assoc()['c'],'rejected'=>$conn->query("SELECT COUNT(*) as c FROM comments cm $mine_join WHERE cm.status='rejected'")->fetch_assoc()['c']];

$show_comments = ($active_tab==='mine') ? $mine_comments : $all_comments;
$show_total    = ($active_tab==='mine') ? $mine_total    : $all_total;
$show_pages    = ($active_tab==='mine') ? $mine_pages    : $all_pages;
$counts        = ($active_tab==='mine') ? $mine_counts   : $all_counts;
?>


<?php if($msg): ?><div class="alert alert-success">✅ Comment <?= $msg ?> successfully.</div><?php endif; ?>

<div class="admin-page-header">
  <h1 class="admin-page-title">Comments</h1>
</div>

<?php if(!$is_author_only): ?>
<div style="display:flex;gap:0;border-bottom:2px solid var(--border);margin-bottom:24px">
  <a href="?tab=all&status=<?= $status_filter ?>" style="padding:10px 24px;font-size:0.9rem;font-weight:600;border-bottom:3px solid <?= $active_tab==='all'?'var(--pistachio)':'transparent' ?>;color:<?= $active_tab==='all'?'var(--pistachio-dark)':'var(--ink-muted)' ?>;text-decoration:none;margin-bottom:-2px">💬 All Comments</a>
  <a href="?tab=mine&status=<?= $status_filter ?>" style="padding:10px 24px;font-size:0.9rem;font-weight:600;border-bottom:3px solid <?= $active_tab==='mine'?'var(--pistachio)':'transparent' ?>;color:<?= $active_tab==='mine'?'var(--pistachio-dark)':'var(--ink-muted)' ?>;text-decoration:none;margin-bottom:-2px">✏️ My Posts' Comments</a>
</div>
<?php endif; ?>

<div style="display:flex;gap:8px;margin-bottom:16px">
  <a href="?tab=<?= $active_tab ?>&status=approved" class="btn <?= $status_filter==='approved'?'btn-primary':'btn-ghost' ?> btn-sm">Approved (<?= $counts['approved'] ?>)</a>
  <a href="?tab=<?= $active_tab ?>&status=rejected" class="btn <?= $status_filter==='rejected'?'btn-primary':'btn-ghost' ?> btn-sm">Rejected (<?= $counts['rejected'] ?>)</a>
</div>

<!-- Bulk bar -->
<div class="bulk-bar" id="bulkBar">
  <span class="bulk-count"><span id="selCount">0</span> selected</span>
  <button class="bulk-cancel" onclick="clearSel()">✕ Cancel</button>
  <button class="bulk-del-btn" id="bulkBtn" onclick="bulkDelete()">
    <i class="fa-solid fa-trash"></i> Delete Selected
  </button>
</div>

<div class="admin-card">
<?php if($show_total === 0): ?>
  <div class="empty-state">
    <div class="empty-state-icon">💬</div>
    <h3>No <?= $status_filter ?> comments</h3>
    <p><?= $active_tab==='mine'?'No comments on your posts.':'Nothing here yet.' ?></p>
  </div>
<?php else: ?>
  <div style="overflow-x:auto">
    <table class="admin-table" id="cTable">
      <thead>
        <tr>
          <th style="width:40px;padding-left:16px"><input type="checkbox" id="chkAll" title="Select all" onchange="toggleAll(this)"></th>
          <th>Author</th><th>Comment</th><th>Post</th><th>Date</th><th style="width:120px">Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php while($c = $show_comments->fetch_assoc()):
        $can_manage = !$is_author_only || ($active_tab==='mine' && (int)$c['post_author_id']===$uid);
      ?>
        <tr id="row-<?= $c['id'] ?>">
          <td style="padding-left:16px">
            <?php if($can_manage): ?>
            <input type="checkbox" class="cmt-chk" value="<?= $c['id'] ?>" onchange="onChk(this)">
            <?php endif; ?>
          </td>
          <td>
            <div class="user-cell">
              <div class="user-cell-avatar" style="overflow:hidden;flex-shrink:0">
                <?php if (!empty($c['user_img'])): ?>
                  <img src="<?= UPLOADS_URL . htmlspecialchars($c['user_img']) ?>"
                       style="width:100%;height:100%;object-fit:cover;object-position:center;border-radius:50%;display:block" />
                <?php else: ?>
                  <?= strtoupper(substr($c['user_name'] ?? $c['guest_name'] ?? 'G', 0, 1)) ?>
                <?php endif; ?>
              </div>
              <div>
                <div style="font-weight:600;font-size:0.88rem"><?= htmlspecialchars($c['user_name']??$c['guest_name']??'Guest') ?></div>
                <?php if($c['guest_email']): ?><div style="font-size:0.75rem;color:var(--ink-muted)"><?= htmlspecialchars($c['guest_email']) ?></div><?php endif; ?>
                <?php if($c['parent_id']): ?><div class="status-badge status-scheduled" style="margin-top:4px">↩ Reply</div><?php endif; ?>
              </div>
            </div>
          </td>
          <td style="max-width:260px;word-break:break-word;overflow-wrap:anywhere">
  <p style="font-size:0.9rem;color:var(--ink);margin-bottom:0;line-height:1.5;word-break:break-word;overflow-wrap:anywhere;display:-webkit-box;-webkit-line-clamp:4;-webkit-box-orient:vertical;overflow:hidden" title="<?= htmlspecialchars($c['comment']) ?>">
    <?= nl2br(htmlspecialchars($c['comment'])) ?>
  </p>
</td>
          <td>
            <?php if($c['slug']&&$c['post_title']): ?>
            <a href="<?= SITE_URL ?>/post.php?slug=<?= $c['slug'] ?>" target="_blank" style="font-size:0.85rem;color:var(--pistachio-dark);max-width:160px;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= htmlspecialchars($c['post_title']) ?></a>
            <?php else: ?><span style="color:var(--ink-faint)">—</span><?php endif; ?>
          </td>
          <td style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap"><?= timeAgo($c['created_at']) ?></td>
          <td>
            <div class="table-actions">
              <?php if($can_manage): ?>
                <?php if($c['status']!=='approved'): ?><a href="?approve=<?= $c['id'] ?>&tab=<?= $active_tab ?>&status=<?= $status_filter ?>" class="action-btn approve" title="Approve"><i class="fa-solid fa-check"></i></a><?php endif; ?>
                <?php if($c['status']!=='rejected'): ?><a href="?reject=<?= $c['id'] ?>&tab=<?= $active_tab ?>&status=<?= $status_filter ?>" class="action-btn reject" title="Hide"><i class="fa-solid fa-ban"></i></a><?php endif; ?>
                <button type="button" class="action-btn delete cmt-single-delete" data-href="?delete=<?= $c['id'] ?>&tab=<?= $active_tab ?>&status=<?= $status_filter ?>" title="Delete"><i class="fa-solid fa-trash"></i></button>
              <?php else: ?><span style="font-size:0.75rem;color:var(--ink-faint)">view only</span><?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endwhile; ?>
      </tbody>
    </table>
  </div>
  <?php if($show_pages>1): ?>
  <div style="padding:16px 24px;border-top:1px solid var(--border);display:flex;justify-content:center;gap:8px">
    <?php if($page>1): ?><a href="?tab=<?=$active_tab?>&status=<?=$status_filter?>&page=<?=$page-1?>" class="btn btn-ghost btn-sm">‹ Prev</a><?php endif; ?>
    <span style="padding:6px 14px;font-size:0.88rem;color:var(--ink-muted)">Page <?=$page?> / <?=$show_pages?></span>
    <?php if($page<$show_pages): ?><a href="?tab=<?=$active_tab?>&status=<?=$status_filter?>&page=<?=$page+1?>" class="btn btn-ghost btn-sm">Next ›</a><?php endif; ?>
  </div>
  <?php endif; ?>
<?php endif; ?>
</div>

<script>
const bulkBar  = document.getElementById('bulkBar');
const selCount = document.getElementById('selCount');
const chkAll   = document.getElementById('chkAll');
const bulkBtn  = document.getElementById('bulkBtn');

function getChecked() { return [...document.querySelectorAll('.cmt-chk:checked')]; }
function getAllChk()   { return [...document.querySelectorAll('.cmt-chk')]; }

function syncBar() {
  const checked = getChecked(), all = getAllChk();
  selCount.textContent = checked.length;
  bulkBar.classList.toggle('visible', checked.length > 0);
  if (chkAll) {
    chkAll.indeterminate = checked.length > 0 && checked.length < all.length;
    chkAll.checked = all.length > 0 && checked.length === all.length;
  }
}

function onChk(chk) {
  chk.closest('tr').classList.toggle('row-selected', chk.checked);
  syncBar();
}

function toggleAll(master) {
  getAllChk().forEach(chk => {
    chk.checked = master.checked;
    chk.closest('tr').classList.toggle('row-selected', master.checked);
  });
  syncBar();
}

function clearSel() {
  getAllChk().forEach(chk => { chk.checked = false; chk.closest('tr').classList.remove('row-selected'); });
  if (chkAll) { chkAll.checked = false; chkAll.indeterminate = false; }
  syncBar();
}

// ── Custom modal (no browser confirm/alert) ──────────────────────────────────
function showModal(message, onConfirm) {
  const old = document.getElementById('cmtModal');
  if (old) old.remove();
  const m = document.createElement('div');
  m.id = 'cmtModal';
  m.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,0.45);backdrop-filter:blur(3px);display:flex;align-items:center;justify-content:center';
  m.innerHTML = `
    <div style="background:#fff;border-radius:20px;padding:36px 32px;max-width:380px;width:90%;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.2);animation:cmtIn .18s ease">
      <div style="font-size:2.4rem;margin-bottom:14px">🗑️</div>
      <div style="font-size:1.05rem;font-weight:800;color:#1a1a1a;margin-bottom:8px">Are you sure?</div>
      <div style="font-size:0.88rem;color:#666;margin-bottom:24px;line-height:1.5">${message}</div>
      <div style="display:flex;gap:10px;justify-content:center">
        <button id="cmtCancel" style="padding:10px 24px;border-radius:10px;border:1.5px solid #ccc;background:#fff;font-size:0.9rem;font-weight:600;cursor:pointer">Cancel</button>
        <button id="cmtConfirm" style="padding:10px 24px;border-radius:10px;border:none;background:#e74c3c;color:#fff;font-size:0.9rem;font-weight:700;cursor:pointer">Delete</button>
      </div>
    </div>`;
  document.body.appendChild(m);
  if (!document.getElementById('cmtKf')) {
    const s = document.createElement('style');
    s.id = 'cmtKf';
    s.textContent = '@keyframes cmtIn{from{opacity:0;transform:scale(.93)}to{opacity:1;transform:scale(1)}}';
    document.head.appendChild(s);
  }
  const close = () => m.remove();
  m.querySelector('#cmtCancel').addEventListener('click', close);
  m.addEventListener('click', e => { if (e.target === m) close(); });
  document.addEventListener('keydown', function esc(e) { if (e.key === 'Escape') { close(); document.removeEventListener('keydown', esc); } });
  m.querySelector('#cmtConfirm').addEventListener('click', () => { close(); onConfirm(); });
}

// Single delete — custom modal then navigate
document.querySelectorAll('.cmt-single-delete').forEach(btn => {
  btn.addEventListener('click', () => {
    showModal('Permanently delete this comment?', () => {
      window.location.href = btn.dataset.href;
    });
  });
});

async function bulkDelete() {
  const checked = getChecked();
  if (!checked.length) return;
  showModal(`Permanently delete ${checked.length} comment(s)? This cannot be undone.`, async () => {
    bulkBtn.disabled = true;
    bulkBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Deleting…';
    const ids = checked.map(c => c.value).join(',');
    try {
      const fd = new FormData();
      fd.append('bulk_delete', '1');
      fd.append('ids', ids);
      const resp = await fetch('comments.php', { method:'POST', body:fd });
      const data = await resp.json();
      if (data.ok) {
        checked.forEach(chk => {
          const row = chk.closest('tr');
          row.style.transition = 'opacity 0.22s ease, transform 0.22s ease';
          row.style.opacity = '0'; row.style.transform = 'translateX(16px)';
          setTimeout(() => row.remove(), 230);
        });
        setTimeout(() => {
          clearSel();
          if (!document.querySelector('.cmt-chk'))
            document.querySelector('.admin-card').innerHTML =
              '<div class="empty-state"><div class="empty-state-icon">💬</div><h3>No comments left</h3><p>All selected comments have been deleted.</p></div>';
        }, 260);
      }
    } catch(e) { /* silent */ }
    bulkBtn.disabled = false;
    bulkBtn.innerHTML = '<i class="fa-solid fa-trash"></i> Delete Selected';
  });
}
</script>

<?php require_once __DIR__ . '/footer.php'; ?>