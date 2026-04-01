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
    <div style="overflow-x:auto">
      <table class="admin-table">
        <thead><tr><th>Tag Name</th><th>Slug</th><th>Usage</th><th>Actions</th></tr></thead>
        <tbody>
          <?php while($t = $tags->fetch_assoc()): ?>
          <tr>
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

<?php require_once __DIR__ . '/footer.php'; ?>