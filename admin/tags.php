<?php
require_once __DIR__ . '/../config/database.php';
$admin_page = 'tags';
$admin_title = 'Tags';
if(!isEditor()) { echo '<div class="alert alert-error">Access denied.</div>'; require_once __DIR__.'/footer.php'; exit; }

if(isset($_GET['delete'])) {
    $did = (int)$_GET['delete'];
    $conn->query("DELETE FROM post_tags WHERE tag_id=$did");
    $conn->query("DELETE FROM tags WHERE id=$did");
    frameRedirect('tags.php?msg=deleted');
}
$error = '';
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['name'])) {
    if(!verifyCsrf($_POST['csrf_token']??'')) { $error='CSRF mismatch.'; }
    else {
        $name = sanitize($conn, $_POST['name']??'');
        $slug = generateSlug($name);
        if(!$name) { $error='Tag name required.'; }
        elseif($conn->query("SELECT id FROM tags WHERE slug='$slug'")->num_rows>0) { $error='Tag already exists.'; }
        else {
            $conn->query("INSERT INTO tags (name,slug) VALUES ('$name','$slug')");
            frameRedirect('tags.php?msg=added');
        }
    }
}

// ── Safe to output HTML now ──────────────────────────────────────────────
require_once __DIR__ . '/header.php';

$msg = $_GET['msg']??'';
$tags = $conn->query("SELECT t.*, COUNT(pt.post_id) as use_count FROM tags t LEFT JOIN post_tags pt ON t.id=pt.tag_id GROUP BY t.id ORDER BY use_count DESC, t.name");
?>

<?php if($msg==='added'): ?><div class="alert alert-success">✅ Tag added.</div><?php endif; ?>
<?php if($msg==='deleted'): ?><div class="alert alert-success">✅ Tag deleted.</div><?php endif; ?>
<?php if($error): ?><div class="alert alert-error"><?= $error ?></div><?php endif; ?>

<div class="admin-page-header">
  <h1 class="admin-page-title">Tags</h1>
</div>

<div style="display:grid;grid-template-columns:1fr 300px;gap:24px;align-items:start">
  <div class="admin-card">
    <!-- Search bar -->
    <div style="padding:16px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
      <div style="position:relative;flex:1">
        <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.85rem;pointer-events:none"></i>
        <input type="text" id="tagSearch" class="search-input"
               placeholder="Search tags by name or slug..."
               style="width:100%;padding-left:36px;font-size:0.88rem"
               autocomplete="off" />
      </div>
      <span id="tagSearchCount" style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap"></span>
    </div>
    <div style="overflow-x:auto">
      <table class="admin-table">
        <thead><tr><th>Tag Name</th><th>Slug</th><th>Usage</th><th>Actions</th></tr></thead>
        <tbody id="tagTableBody">
          <?php while($t = $tags->fetch_assoc()): ?>
          <tr data-tag="<?= htmlspecialchars(strtolower($t['name'] . ' ' . $t['slug'])) ?>">
            <td><span class="status-badge status-author"># <?= htmlspecialchars($t['name']) ?></span></td>
            <td><code style="font-size:0.82rem;background:var(--cream);padding:2px 8px;border-radius:4px"><?= $t['slug'] ?></code></td>
            <td><?= $t['use_count'] ?> post<?= $t['use_count']!=1?'s':'' ?></td>
            <td>
              <div class="table-actions">
                <a href="<?= SITE_URL ?>/blog.php?tag=<?= $t['slug'] ?>" target="_blank" class="action-link" title="View"><i class="fa-solid fa-eye"></i></a>
                <a href="?delete=<?= $t['id'] ?>&_frame=1" class="action-link delete-link" data-confirm="Delete tag '<?= addslashes($t['name']) ?>'?" title="Delete"><i class="fa-solid fa-trash"></i></a>
              </div>
            </td>
          </tr>
          <?php endwhile; ?>
        </tbody>
      </table>
      <div id="tagNoResults" style="display:none;text-align:center;padding:48px;color:var(--ink-muted)">
        <div style="font-size:2rem;margin-bottom:8px">🏷️</div>
        <div style="font-weight:600">No tags match your search</div>
      </div>
    </div>
  </div>

  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">Add New Tag</div></div>
    <div class="admin-card-body">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <div class="form-group">
          <label class="form-label">Tag Name *</label>
          <input type="text" name="name" class="form-input" placeholder="e.g. JavaScript" required />
        </div>
        <button type="submit" class="btn btn-primary" style="width:100%">Add Tag</button>
      </form>
    </div>
  </div>
</div>

<script>
(function() {
  var input    = document.getElementById('tagSearch');
  var tbody    = document.getElementById('tagTableBody');
  var noRes    = document.getElementById('tagNoResults');
  var countEl  = document.getElementById('tagSearchCount');
  if (!input || !tbody) return;

  input.addEventListener('input', function() {
    var q = input.value.trim().toLowerCase();
    var rows = tbody.querySelectorAll('tr[data-tag]');
    var visible = 0;

    rows.forEach(function(row) {
      var hay = row.getAttribute('data-tag') || '';
      var match = !q || hay.indexOf(q) !== -1;
      row.style.display = match ? '' : 'none';
      if (match) visible++;
    });

    if (q) {
      countEl.textContent = visible + ' tag' + (visible !== 1 ? 's' : '') + ' found';
      noRes.style.display = visible === 0 ? 'block' : 'none';
    } else {
      countEl.textContent = '';
      noRes.style.display = 'none';
    }
  });

  // Focus search on page load
  input.focus();
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>