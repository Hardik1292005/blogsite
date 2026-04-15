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
elseif(mb_strlen($name) > 30) { $error='Tag name must be 30 characters or less.'; }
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
$tags = $conn->query("
  SELECT t.*, COUNT(pt.post_id) as use_count
  FROM tags t
  LEFT JOIN post_tags pt ON t.id=pt.tag_id
  GROUP BY t.id
  ORDER BY t.name ASC
");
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
            <td>
  <span class="tag-badge-wrap">
    <span class="tag-hash">#</span>
    <?= htmlspecialchars($t['name']) ?>
  </span>
</td>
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
  <input type="text" name="name" id="tagNameInput" class="form-input"
         placeholder="e.g. JavaScript"
         maxlength="30"
         autocomplete="off"
         required />
  <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px">
    <span id="tagNameError" style="font-size:0.78rem;color:#e53e3e;display:none;font-weight:500"></span>
    <span style="flex:1"></span>
    <span id="tagCharCount" style="font-size:0.75rem;color:var(--ink-muted);font-weight:500;transition:color .15s">
      0 / 30
    </span>
  </div>
  <div style="height:3px;border-radius:100px;background:var(--border);margin-top:6px;overflow:hidden">
    <div id="tagCharBar" style="height:100%;width:0%;border-radius:100px;background:var(--pistachio);transition:width .2s,background .2s"></div>
  </div>
</div>
<button type="submit" id="tagSubmitBtn" class="btn btn-primary" style="width:100%">
  <i class="fa-solid fa-plus"></i> Add Tag
</button>

<script>
(function(){
  var inp    = document.getElementById('tagNameInput');
  var count  = document.getElementById('tagCharCount');
  var bar    = document.getElementById('tagCharBar');
  var errEl  = document.getElementById('tagNameError');
  var btn    = document.getElementById('tagSubmitBtn');
  var MAX    = 30;

  function update() {
    var len  = inp.value.length;
    var pct  = Math.min((len / MAX) * 100, 100);
    count.textContent = len + ' / ' + MAX;

    // Progress bar colour
    if (len >= MAX) {
      bar.style.background = '#e53e3e';
      count.style.color    = '#e53e3e';
    } else if (len >= MAX * 0.8) {
      bar.style.background = '#f59e0b';
      count.style.color    = '#f59e0b';
    } else {
      bar.style.background = 'var(--pistachio)';
      count.style.color    = 'var(--ink-muted)';
    }
    bar.style.width = pct + '%';

    // Inline error
    if (len > MAX) {
      errEl.textContent = 'Maximum 30 characters allowed.';
      errEl.style.display = 'inline';
      inp.style.borderColor = '#e53e3e';
      btn.disabled = true;
      btn.style.opacity = '0.6';
    } else {
      errEl.style.display = 'none';
      inp.style.borderColor = '';
      btn.disabled = false;
      btn.style.opacity = '1';
    }
  }

  inp.addEventListener('input', update);

  // Block paste that would exceed limit
  inp.addEventListener('paste', function(e) {
    var pasted = (e.clipboardData || window.clipboardData).getData('text');
    var total  = inp.value.length + pasted.length;
    if (total > MAX) {
      e.preventDefault();
      var allowed = MAX - inp.value.length;
      if (allowed > 0) {
        var sel = inp.selectionStart;
        inp.value = inp.value.slice(0, sel) + pasted.slice(0, allowed) + inp.value.slice(inp.selectionEnd);
        inp.selectionStart = inp.selectionEnd = sel + allowed;
      }
      update();
    }
  });

  // Client-side submit guard
  inp.closest('form').addEventListener('submit', function(e) {
    var v = inp.value.trim();
    if (!v) {
      e.preventDefault();
      errEl.textContent = 'Tag name is required.';
      errEl.style.display = 'inline';
      inp.focus();
      return;
    }
    if (v.length > MAX) {
      e.preventDefault();
      errEl.textContent = 'Maximum 30 characters allowed.';
      errEl.style.display = 'inline';
      inp.focus();
    }
  });
})();
</script>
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