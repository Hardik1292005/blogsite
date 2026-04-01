<?php
$admin_page = 'media';
$admin_title = 'Media Library';
$extra_head = ''; // styles output inline for AJAX nav compatibility
require_once __DIR__ . '/header.php';
if(!isEditor()) { echo '<div class="alert alert-error">Access denied.</div>'; require_once __DIR__.'/footer.php'; exit; }

$error = ''; $success = '';

// Handle delete
if(isset($_GET['delete'])) {
    $file = sanitize($conn, basename($_GET['delete']));
    $path = UPLOADS_DIR . $file;
    if(file_exists($path) && !in_array($file, ['.', '..'])) {
        unlink($path);
        $success = 'File deleted.';
    }
}

// Handle upload
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_FILES['media'])) {
    $allowed = ['image/jpeg','image/png','image/gif','image/webp'];
    $uploaded = 0; $failed = 0;
    $files = $_FILES['media'];
    $count = is_array($files['name']) ? count($files['name']) : 1;
    for($i=0; $i<$count; $i++) {
        $type = is_array($files['type']) ? $files['type'][$i] : $files['type'];
        $tmp  = is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'];
        $size = is_array($files['size']) ? $files['size'][$i] : $files['size'];
        $name = is_array($files['name']) ? $files['name'][$i] : $files['name'];
        if(!in_array($type,$allowed) || $size>5*1024*1024) { $failed++; continue; }
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $fname = 'media_' . time() . '_' . rand(1000,9999) . '.' . $ext;
        if(move_uploaded_file($tmp, UPLOADS_DIR.$fname)) $uploaded++;
        else $failed++;
    }
    if($uploaded > 0) $success = "$uploaded file(s) uploaded successfully.";
    if($failed > 0) $error .= " $failed file(s) failed.";
}

// Get all files
$files = array_diff(scandir(UPLOADS_DIR), ['.','..']);
rsort($files);
$image_files = array_filter($files, fn($f) => in_array(strtolower(pathinfo($f,PATHINFO_EXTENSION)), ['jpg','jpeg','png','gif','webp']));
$total_size = 0;
foreach($image_files as $f) $total_size += filesize(UPLOADS_DIR.$f);
?>

<?php if($success): ?><div class="alert alert-success">✅ <?= $success ?></div><?php endif; ?>
<?php if($error): ?><div class="alert alert-error"><?= $error ?></div><?php endif; ?>

<div class="admin-page-header">
  <div>
    <h1 class="admin-page-title">Media Library</h1>
    <p class="admin-page-subtitle"><?= count($image_files) ?> files · <?= number_format($total_size/1024/1024, 2) ?> MB used</p>
  </div>
</div>

<!-- Upload Area -->
<div class="admin-card" style="margin-bottom:24px">
  <div class="admin-card-header"><div class="admin-card-title">📤 Upload Files</div></div>
  <div class="admin-card-body">
    <form method="POST" enctype="multipart/form-data" id="uploadForm">
      <!-- Hidden file input — NOT covering the drop zone -->
      <input type="file" name="media[]" id="fileInput" multiple accept="image/*" style="display:none" />

      <div class="image-upload-area" id="dropZone">
        <div style="font-size:2.5rem;margin-bottom:12px;pointer-events:none">🖼️</div>
        <p style="font-weight:600;margin-bottom:4px;pointer-events:none">Drag & drop images here</p>
        <p style="font-size:0.85rem;color:var(--ink-muted);pointer-events:none">or click to browse</p>
      </div>

      <div id="fileList" style="margin-top:10px;font-size:0.85rem;color:var(--ink-muted);min-height:20px"></div>

      <div style="margin-top:12px;display:flex;gap:10px;align-items:center">
        <p style="font-size:0.82rem;color:var(--ink-muted)">JPG, PNG, GIF, WEBP. Max 5MB each.</p>
        <button type="submit" class="btn btn-primary btn-sm" style="margin-left:auto">Upload Selected</button>
      </div>
    </form>
  </div>
</div>

<!-- Media Grid -->
<div class="admin-card">
  <div class="admin-card-header"><div class="admin-card-title">All Media</div></div>
  <div class="admin-card-body">
    <?php if(empty($image_files)): ?>
    <div class="empty-state"><div class="empty-state-icon">📷</div><h3>No media yet</h3><p>Upload some images above.</p></div>
    <?php else: ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px">
      <?php foreach($image_files as $file): ?>
      <?php $fsize = filesize(UPLOADS_DIR.$file); ?>
      <div class="media-item" style="position:relative;border-radius:8px;overflow:hidden;border:1px solid var(--border);background:var(--cream);aspect-ratio:1"
           title="<?= htmlspecialchars($file) ?>">
        <img src="<?= UPLOADS_URL.$file ?>" alt="<?= htmlspecialchars($file) ?>" style="width:100%;height:100%;object-fit:cover" loading="lazy" />
        <div style="position:absolute;inset:0;background:rgba(0,0,0,0.6);opacity:0;transition:opacity .2s;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px" class="media-overlay">
          <a href="<?= UPLOADS_URL.$file ?>" target="_blank" style="background:rgba(255,255,255,0.92);padding:6px 14px;border-radius:6px;font-size:0.78rem;font-weight:700;color:#1a1a1a;text-decoration:none;box-shadow:0 1px 4px rgba(0,0,0,0.2)">👁 View</a>
          <button type="button"
            class="media-delete-btn"
            data-file="<?= htmlspecialchars($file) ?>"
            data-url="media.php?delete=<?= urlencode($file) ?>"
            style="background:#e74c3c;padding:6px 14px;border-radius:6px;font-size:0.78rem;font-weight:600;color:white;border:none;cursor:pointer">
            🗑 Delete
          </button>
        </div>
        <div style="position:absolute;bottom:0;left:0;right:0;background:rgba(0,0,0,0.5);padding:4px 8px">
          <div style="font-size:0.7rem;color:rgba(255,255,255,0.8);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= htmlspecialchars($file) ?></div>
          <div style="font-size:0.65rem;color:rgba(255,255,255,0.6)"><?= number_format($fsize/1024, 1) ?> KB</div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</div>

<!-- ── Delete Confirmation Modal ──────────────────────────────────── -->
<div id="mediaDeleteModal" style="display:none;position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,0.5);backdrop-filter:blur(4px);align-items:center;justify-content:center">
  <div style="background:var(--white,#fff);border-radius:20px;padding:40px 36px;max-width:420px;width:90%;text-align:center;box-shadow:0 24px 60px rgba(0,0,0,0.2);animation:mdlIn .2s ease">
    <div style="font-size:3rem;margin-bottom:16px">🗑️</div>
    <div style="font-size:1.25rem;font-weight:800;color:var(--ink,#1a1a1a);margin-bottom:8px">Are you sure?</div>
    <div id="mediaDeleteMsg" style="font-size:0.9rem;color:var(--ink-muted,#666);margin-bottom:28px;word-break:break-all;line-height:1.5"></div>
    <div style="display:flex;gap:12px;justify-content:center">
      <button id="mediaDeleteCancel" type="button"
        style="padding:11px 28px;border-radius:12px;border:1.5px solid var(--border-dark,#ccc);background:var(--white,#fff);font-size:0.95rem;font-weight:600;cursor:pointer;color:var(--ink,#1a1a1a)">
        Cancel
      </button>
      <a id="mediaDeleteConfirm" href="#"
        style="padding:11px 28px;border-radius:12px;background:#e74c3c;color:#fff;font-size:0.95rem;font-weight:700;text-decoration:none;display:inline-block">
        Delete
      </a>
    </div>
  </div>
</div>

<style>
@keyframes mdlIn { from { opacity:0; transform:scale(.94) translateY(10px); } to { opacity:1; transform:scale(1) translateY(0); } }
</style>

<script>
// ── Media item hover overlays ────────────────────────────────
document.querySelectorAll('.media-item').forEach(item => {
  const overlay = item.querySelector('.media-overlay');
  item.addEventListener('mouseenter', () => overlay.style.opacity = '1');
  item.addEventListener('mouseleave', () => overlay.style.opacity = '0');
});

// ── Custom delete modal ───────────────────────────────────────
(function () {
  var modal   = document.getElementById('mediaDeleteModal');
  var msg     = document.getElementById('mediaDeleteMsg');
  var confirm = document.getElementById('mediaDeleteConfirm');
  var cancel  = document.getElementById('mediaDeleteCancel');

  function openModal(file, url) {
    msg.textContent = 'Delete ' + file + '? This cannot be undone.';
    confirm.href    = url;
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
  }

  function closeModal() {
    modal.style.display = 'none';
    document.body.style.overflow = '';
  }

  document.querySelectorAll('.media-delete-btn').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      openModal(btn.dataset.file, btn.dataset.url);
    });
  });

  cancel.addEventListener('click', closeModal);

  // Close on backdrop click
  modal.addEventListener('click', function (e) {
    if (e.target === modal) closeModal();
  });

  // Close on Escape key
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeModal();
  });
})();

// ── Upload drop zone ─────────────────────────────────────────
(function () {
  var dropZone  = document.getElementById('dropZone');
  var fileInput = document.getElementById('fileInput');
  var fileList  = document.getElementById('fileList');
  var form      = document.getElementById('uploadForm');
  var dragCount = 0; // counter to handle child-element dragleave

  // Click zone → open file picker
  dropZone.addEventListener('click', function () {
    fileInput.click();
  });
  dropZone.style.cursor = 'pointer';

  // Show chosen files
  fileInput.addEventListener('change', function () {
    showFiles(fileInput.files);
  });

  function showFiles(files) {
    if (!files || !files.length) { fileList.textContent = ''; return; }
    var names = Array.prototype.slice.call(files).map(function(f){
      return f.name + ' (' + (f.size/1024).toFixed(1) + ' KB)';
    });
    fileList.textContent = '📎 ' + names.join('  ·  ');
  }

  // Hover: only add class when cursor is over the zone
  dropZone.addEventListener('mouseenter', function () {
    dropZone.classList.add('dz-hover');
  });
  dropZone.addEventListener('mouseleave', function () {
    dropZone.classList.remove('dz-hover');
  });

  // Drag over — prevent default to allow drop
  dropZone.addEventListener('dragenter', function (e) {
    e.preventDefault();
    dragCount++;
    dropZone.classList.add('dragover');
  });
  dropZone.addEventListener('dragover', function (e) {
    e.preventDefault();
    dropZone.classList.add('dragover');
  });
  dropZone.addEventListener('dragleave', function (e) {
    dragCount--;
    if (dragCount <= 0) {
      dragCount = 0;
      dropZone.classList.remove('dragover');
    }
  });
  dropZone.addEventListener('drop', function (e) {
    e.preventDefault();
    dragCount = 0;
    dropZone.classList.remove('dragover');

    var files = e.dataTransfer.files;
    if (!files.length) return;

    // Assign dropped files to the hidden input via DataTransfer
    try {
      var dt = new DataTransfer();
      Array.prototype.forEach.call(files, function(f){ dt.items.add(f); });
      fileInput.files = dt.files;
      showFiles(dt.files);
    } catch(err) {
      // Fallback: just submit with dropped files
      showFiles(files);
    }
  });

  // Block browser drag-drop on the whole page (outside drop zone)
  document.addEventListener('dragover',  function(e){ e.preventDefault(); });
  document.addEventListener('drop',      function(e){ e.preventDefault(); });
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>