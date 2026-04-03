<?php
// ── ALL PHP LOGIC FIRST — zero output before this block ends ────────────────
require_once __DIR__ . '/../config/database.php';

$edit_id    = (int)($_GET['edit'] ?? 0);
$admin_page = 'create-post';
$admin_title = $edit_id ? 'Edit Post' : 'New Post';

$post = null;
$post_tags_str = '';
if ($edit_id) {
    $cond = isAdmin() ? "id=$edit_id" : "id=$edit_id AND author_id={$_SESSION['user_id']}";
    $post = $conn->query("SELECT * FROM posts WHERE $cond")->fetch_assoc();
    if ($post) {
        // Decode HTML entities that were double-encoded by the old sanitize() function
        foreach (['title', 'excerpt', 'meta_title', 'meta_description'] as $field) {
            if (isset($post[$field])) {
                $post[$field] = html_entity_decode($post[$field], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        $tags_r = $conn->query("SELECT t.name FROM tags t JOIN post_tags pt ON t.id=pt.tag_id WHERE pt.post_id=$edit_id");
        $tnames = [];
        while ($tr = $tags_r->fetch_assoc()) $tnames[] = $tr['name'];
        $post_tags_str = implode(', ', $tnames);
    }
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch.';
    // ── Remove featured image ─────────────────────────────────────────
    } elseif (($_POST['action'] ?? '') === 'remove_featured_image' && $edit_id) {
        $cond = isAdmin() ? "id=$edit_id" : "id=$edit_id AND author_id={$_SESSION['user_id']}";
        $prow = $conn->query("SELECT featured_image FROM posts WHERE $cond")->fetch_assoc();
        if ($prow) {
            if (!empty($prow['featured_image'])) {
                @unlink(UPLOADS_DIR . $prow['featured_image']);
            }
            $conn->query("UPDATE posts SET featured_image=NULL WHERE $cond");
            $post['featured_image'] = null;
            $success = 'Featured image removed.';
            // Refresh post data
            $post = $conn->query("SELECT * FROM posts WHERE $cond")->fetch_assoc();
        }
    } else {
        $title        = sanitize($conn, $_POST['title'] ?? '');
        $content      = $_POST['content'] ?? '';
        $excerpt      = sanitize($conn, $_POST['excerpt'] ?? '');
        $cat_id       = (int)($_POST['category_id'] ?? 0);
        $status       = in_array($_POST['status'] ?? '', ['draft','published','scheduled']) ? $_POST['status'] : 'draft';
        $featured     = isset($_POST['featured']) ? 1 : 0;
        $members_only = isset($_POST['is_members_only']) ? 1 : 0;
        $meta_t       = sanitize($conn, $_POST['meta_title'] ?? '');
        $meta_d       = sanitize($conn, $_POST['meta_description'] ?? '');
        $tags_raw     = $_POST['tags'] ?? '';
        $slug         = sanitize($conn, $_POST['slug'] ?? '') ?: generateSlug($title);
        $scheduled_at = $status === 'scheduled' ? sanitize($conn, $_POST['scheduled_at'] ?? '') : null;

        // Unique slug
        $slug_check = $conn->query("SELECT id FROM posts WHERE slug='$slug'" . ($edit_id ? " AND id!=$edit_id" : ""))->num_rows;
        if ($slug_check > 0) $slug = $slug . '-' . time();

        if (!$title) {
            $error = 'Title is required.';
        } elseif (!$content || strlen(strip_tags($content)) < 10) {
            $error = 'Content is required (minimum 10 characters).';
        } else {
            $img_sql = $post['featured_image'] ?? '';
            if (isset($_FILES['featured_image']) && $_FILES['featured_image']['size'] > 0) {
                $allowed = ['image/jpeg','image/png','image/gif','image/webp'];
                if (!in_array($_FILES['featured_image']['type'], $allowed)) {
                    $error = 'Invalid image type.';
                } elseif ($_FILES['featured_image']['size'] > 5*1024*1024) {
                    $error = 'Image must be under 5MB.';
                } else {
                    $ext   = pathinfo($_FILES['featured_image']['name'], PATHINFO_EXTENSION);
                    $fname = 'post_' . time() . '_' . rand(1000,9999) . '.' . $ext;
                    if (move_uploaded_file($_FILES['featured_image']['tmp_name'], UPLOADS_DIR . $fname))
                        $img_sql = $fname;
                    else
                        $error = 'Failed to upload image.';
                }
            }

            if (!$error) {
                $safe_content = $conn->real_escape_string($content);
                $sched_val    = $scheduled_at ? "'$scheduled_at'" : 'NULL';
                $cat_val      = $cat_id ?: 'NULL';
                $img_val      = $img_sql ? "'$img_sql'" : 'NULL';
                $edit_id_was_existing = (bool)$edit_id; // true = editing existing post

                if ($edit_id) {
                    $conn->query("UPDATE posts SET
                        title='$title', slug='$slug', content='$safe_content', excerpt='$excerpt',
                        category_id=$cat_val, featured_image=$img_val,
                        status='$status', featured=$featured, is_members_only=$members_only,
                        meta_title='$meta_t', meta_description='$meta_d', scheduled_at=$sched_val
                        WHERE id=$edit_id");
                    $conn->query("DELETE FROM post_tags WHERE post_id=$edit_id");
                } else {
                    $author_id = (int)$_SESSION['user_id'];
                    $conn->query("INSERT INTO posts
                        (title,slug,content,excerpt,author_id,category_id,featured_image,status,featured,is_members_only,meta_title,meta_description,scheduled_at)
                        VALUES ('$title','$slug','$safe_content','$excerpt',$author_id,$cat_val,$img_val,'$status',$featured,$members_only,'$meta_t','$meta_d',$sched_val)");
                    $edit_id = $conn->insert_id;
                }

                // Tags
                if ($tags_raw) {
                    foreach (array_map('trim', explode(',', $tags_raw)) as $tn) {
                        if (!$tn) continue;
                        $ts = generateSlug($tn);
                        $te = sanitize($conn, $tn);
                        $conn->query("INSERT IGNORE INTO tags (name, slug) VALUES ('$te', '$ts')");
                        $tag_id = $conn->query("SELECT id FROM tags WHERE slug='$ts'")->fetch_assoc()['id'] ?? 0;
                        if ($tag_id) $conn->query("INSERT IGNORE INTO post_tags (post_id, tag_id) VALUES ($edit_id, $tag_id)");
                    }
                }

                // ── Auto-send newsletter if post is published and setting enabled ──
                if ($status === 'published' && !$edit_id_was_existing && getSetting($conn,'newsletter_auto_send') === '1') {
                    require_once __DIR__ . '/../includes/mailer.php';
                    $sub_count = (int)$conn->query("SELECT COUNT(*) c FROM newsletter")->fetch_assoc()['c'];
                    if ($sub_count > 0) {
                        $new_post = $conn->query("SELECT p.*, u.name as author_name, c.name as cat_name
                            FROM posts p
                            LEFT JOIN users u ON p.author_id=u.id
                            LEFT JOIN categories c ON p.category_id=c.id
                            WHERE p.id=$edit_id")->fetch_assoc();
                        if ($new_post) {
                            $html_email = newPostEmailHtml($new_post, $new_post['author_name'], $new_post['cat_name'], $new_post['excerpt']);
                            newsletterBroadcast($conn, '📰 New post: ' . $new_post['title'], $html_email, $sent, $failed);
                            // Log send
                            $conn->query("CREATE TABLE IF NOT EXISTS newsletter_sends (
                                id INT AUTO_INCREMENT PRIMARY KEY,
                                post_id INT, subject VARCHAR(255), sent_count INT DEFAULT 0,
                                failed_count INT DEFAULT 0, sent_at DATETIME DEFAULT CURRENT_TIMESTAMP
                            )");
                            $subj_e = $conn->real_escape_string('📰 New post: ' . $new_post['title']);
                            $conn->query("INSERT INTO newsletter_sends (post_id, subject, sent_count, failed_count) VALUES ($edit_id, '$subj_e', $sent, $failed)");
                        }
                    }
                }

                // ── Redirect BEFORE any HTML output ──────────────────────
                frameRedirect('posts.php?msg=saved');
            }
        }
    } // end main else block
}

$categories = $conn->query("SELECT id, name FROM categories ORDER BY name");
// ── END PHP LOGIC — now safe to output HTML ─────────────────────────────────

$extra_head = ''; // loaded inline for AJAX nav compatibility

require_once __DIR__ . '/header.php';

?><?php

if ($edit_id && !$post) {
    echo '<div class="alert alert-error">Post not found or access denied.</div>';
    require_once __DIR__ . '/footer.php'; exit;
}
?>

<?php if($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<div class="admin-page-header">
  <div>
    <h1 class="admin-page-title"><?= $edit_id ? 'Edit Post' : 'Create New Post' ?></h1>
    <?php if($edit_id && $post): ?>
    <p class="admin-page-subtitle"><a href="<?= SITE_URL ?>/post.php?slug=<?= $post['slug'] ?>" target="_blank" style="color:var(--pistachio-dark)">View post →</a></p>
    <?php endif; ?>
  </div>
  <div style="display:flex;gap:10px">
    <a href="posts.php" class="btn btn-ghost">← Back</a>
    <button type="submit" form="postForm" name="status_action" value="draft" class="btn btn-ghost">Save Draft</button>
    <button type="submit" form="postForm" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> <?= $edit_id ? 'Update Post' : 'Publish Post' ?></button>
  </div>
</div>

<form method="POST" enctype="multipart/form-data" id="postForm">
  <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
  <input type="hidden" name="content" id="hiddenContent">

  <div style="display:grid;grid-template-columns:1fr 320px;gap:24px;align-items:start">
    <!-- Left: Main Content -->
    <div>
      <div class="admin-card" style="margin-bottom:24px">
        <div class="admin-card-body">
          <div class="form-group">
            <label class="form-label" style="font-size:0.78rem">Post Title *</label>
            <input type="text" name="title" id="postTitle" class="form-input" style="font-size:1.2rem;font-family:var(--font-display)"
              placeholder="Enter a compelling title..." required
              value="<?= htmlspecialchars($post['title'] ?? '') ?>" />
          </div>
          <div class="form-group">
            <label class="form-label" style="font-size:0.78rem">URL Slug</label>
            <div style="display:flex;gap:8px">
              <span style="padding:11px 14px;background:var(--cream);border:1.5px solid var(--border-dark);border-right:none;border-radius:8px 0 0 8px;font-size:0.82rem;color:var(--ink-muted);white-space:nowrap">/post.php?slug=</span>
              <input type="text" name="slug" id="postSlug" class="form-input" style="border-radius:0 8px 8px 0"
                placeholder="auto-generated-from-title"
                value="<?= htmlspecialchars($post['slug'] ?? '') ?>" />
            </div>
          </div>
        </div>
      </div>

      <!-- Rich Text Editor -->
      <div class="admin-card" style="margin-bottom:24px">
        <div class="admin-card-header"><div class="admin-card-title">Content *</div></div>
        <div class="admin-card-body">
          <!-- Loading placeholder shown until Quill is ready -->
          <div id="quillPlaceholder" style="display:flex;align-items:center;justify-content:center;min-height:460px;border:1.5px solid var(--border-dark);border-radius:8px;background:var(--bg);gap:10px;color:var(--ink-muted);font-size:0.9rem">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="animation:quill-spin 0.8s linear infinite"><circle cx="12" cy="12" r="10" stroke-opacity="0.25"/><path d="M12 2a10 10 0 0 1 10 10" stroke-opacity="1"/></svg>
            Loading editor…
          </div>
          <div id="quillWrap" style="display:none;border:1.5px solid var(--border-dark);border-radius:8px;overflow:visible;position:relative">
            <div id="quillEditor" style="min-height:400px;border-radius:0 0 8px 8px"><?= $post['content'] ?? '' ?></div>
          </div>
        </div>
      </div>

      <!-- Excerpt -->
      <div class="admin-card" style="margin-bottom:24px">
        <div class="admin-card-header"><div class="admin-card-title">Excerpt</div></div>
        <div class="admin-card-body">
          <textarea name="excerpt" class="form-textarea" rows="3" placeholder="Short description shown in post listings..."><?= htmlspecialchars($post['excerpt'] ?? '') ?></textarea>
        </div>
      </div>

      <!-- SEO -->
      <div class="admin-card">
        <div class="admin-card-header"><div class="admin-card-title">🔍 SEO Settings</div></div>
        <div class="admin-card-body">
          <div class="form-group">
            <label class="form-label">Meta Title</label>
            <input type="text" name="meta_title" class="form-input" placeholder="SEO title (defaults to post title)"
              value="<?= htmlspecialchars($post['meta_title'] ?? '') ?>" />
          </div>
          <div class="form-group" style="margin-bottom:0">
            <label class="form-label">Meta Description</label>
            <textarea name="meta_description" class="form-textarea" rows="2" placeholder="Brief description for search results..."><?= htmlspecialchars($post['meta_description'] ?? '') ?></textarea>
          </div>
        </div>
      </div>
    </div>

    <!-- Right: Sidebar -->
    <div>
      <div class="admin-card" style="margin-bottom:20px">
        <div class="admin-card-header"><div class="admin-card-title">Publish</div></div>
        <div class="admin-card-body">
          <div class="form-group">
            <label class="form-label">Status</label>
            <select name="status" id="statusSelect" class="form-select">
              <option value="draft"      <?= ($post['status']??'')==='draft'?'selected':'' ?>>Draft</option>
              <option value="published"  <?= ($post['status']??'')==='published'?'selected':'' ?>>Published</option>
              <option value="scheduled"  <?= ($post['status']??'')==='scheduled'?'selected':'' ?>>Scheduled</option>
            </select>
          </div>
          <div class="form-group" id="scheduleGroup" style="<?= ($post['status']??'')==='scheduled'?'':'display:none' ?>">
            <label class="form-label">Scheduled Date &amp; Time</label>
            <input type="datetime-local" name="scheduled_at" class="form-input"
              value="<?= $post['scheduled_at'] ? date('Y-m-d\TH:i', strtotime($post['scheduled_at'])) : '' ?>" />
          </div>
          <div class="form-check form-group" style="margin-bottom:0">
            <input type="checkbox" name="featured" id="featuredCheck" value="1" <?= ($post['featured']??0)?'checked':'' ?> />
            <label for="featuredCheck">⭐ Mark as Featured</label>
          </div>
          <?php if (isAuthor()): ?>
          <?php
            // Check author has active membership plan
            $author_plan_check = $conn->query("SELECT id FROM membership_plans WHERE author_id=".(int)$_SESSION['user_id']." AND is_active=1")->fetch_assoc();
          ?>
          <?php if ($author_plan_check): ?>
          <div class="form-check form-group" style="margin-bottom:0;margin-top:12px;padding:12px 14px;background:linear-gradient(135deg,#fef3c7,#fde68a);border-radius:10px;border:1px solid #f59e0b">
            <input type="checkbox" name="is_members_only" id="membersOnlyCheck" value="1"
              <?= ($post['is_members_only']??0)?'checked':'' ?> />
            <label for="membersOnlyCheck" style="font-weight:600;color:#92400e"><span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;min-width:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;flex-shrink:0;" title="Member"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span> Members Only — restrict to paying members</label>
          </div>
          <?php else: ?>
          <div style="margin-top:12px;padding:10px 14px;background:var(--pistachio-pale);border-radius:10px;border:1px solid var(--border);font-size:0.82rem;color:var(--ink-muted)">
            🔒 <a href="membership_admin.php" style="color:var(--pistachio-dark);font-weight:600">Set up your membership plan</a> to enable exclusive posts
          </div>
          <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>

      <div class="admin-card" style="margin-bottom:20px">
        <div class="admin-card-header"><div class="admin-card-title">Category</div></div>
        <div class="admin-card-body">
          <select name="category_id" class="form-select">
            <option value="">— No Category —</option>
            <?php while($cat = $categories->fetch_assoc()): ?>
            <option value="<?= $cat['id'] ?>" <?= ($post['category_id']??0)==$cat['id']?'selected':'' ?>><?= htmlspecialchars($cat['name']) ?></option>
            <?php endwhile; ?>
          </select>
          <?php if(isEditor() || isAdmin()): ?>
          <a href="categories.php" style="font-size:0.8rem;color:var(--pistachio-dark);display:inline-block;margin-top:8px">+ Add new category</a>
          <?php endif; ?>
        </div>
      </div>

      <div class="admin-card" style="margin-bottom:20px">
        <div class="admin-card-header"><div class="admin-card-title">Tags</div></div>
        <div class="admin-card-body">
          <input type="text" name="tags" class="form-input" placeholder="PHP, Tutorial, Tips (comma separated)"
            value="<?= htmlspecialchars($post_tags_str) ?>" />
          <div class="form-hint">Separate tags with commas. New tags will be created automatically.</div>
          <div style="margin-top:12px;display:flex;flex-wrap:wrap;gap:6px">
            <?php $all_tags = $conn->query("SELECT name FROM tags ORDER BY name LIMIT 20");
            while ($at = $all_tags->fetch_assoc()): ?>
            <button type="button" class="tag-suggestion"
              style="background:var(--cream);border:1px solid var(--border);padding:3px 10px;border-radius:100px;font-size:0.75rem;cursor:pointer;transition:all .2s"
              data-tag="<?= htmlspecialchars($at['name']) ?>"><?= htmlspecialchars($at['name']) ?></button>
            <?php endwhile; ?>
          </div>
        </div>
      </div>

      <div class="admin-card">
        <div class="admin-card-header"><div class="admin-card-title">Featured Image</div></div>
        <div class="admin-card-body">
          <?php if($success): ?>
          <div style="display:flex;align-items:center;gap:8px;background:#f0fdf4;border:1.5px solid #86efac;border-radius:8px;padding:10px 14px;margin-bottom:12px;font-size:0.85rem;color:#166534">
            <i class="fa-solid fa-circle-check" style="color:#16a34a"></i> <?= htmlspecialchars($success) ?>
          </div>
          <?php endif; ?>
          <?php if(!empty($post['featured_image'])): ?>
          <div style="position:relative;margin-bottom:10px">
            <img src="<?= UPLOADS_URL . $post['featured_image'] ?>" style="width:100%;border-radius:8px;display:block" alt="Current image" />
            <!-- Remove button — button with name/value inside main form, no nesting needed -->
            <button type="submit" name="action" value="remove_featured_image"
              onclick="return confirm('Remove the featured image from this post?')"
              style="position:absolute;top:8px;right:8px;display:inline-flex;align-items:center;gap:5px;background:rgba(220,38,38,0.88);border:none;color:#fff;padding:6px 12px;border-radius:8px;font-size:0.78rem;font-weight:600;cursor:pointer;transition:background .15s;box-shadow:0 2px 8px rgba(0,0,0,0.25)"
              onmouseover="this.style.background='rgba(220,38,38,1)'" onmouseout="this.style.background='rgba(220,38,38,0.88)'">
              <i class="fa-solid fa-trash-can" style="font-size:0.72rem"></i> Remove
            </button>
          </div>
          <p style="font-size:0.8rem;color:var(--ink-muted);margin-bottom:12px">Upload new to replace.</p>
          <?php endif; ?>
          <input type="file" name="featured_image" class="form-input" accept="image/*" id="featuredImageInput" style="display:none" />
          <label for="featuredImageInput"
            style="display:inline-flex;align-items:center;gap:8px;padding:8px 16px;border:1.5px dashed var(--border-dark);border-radius:10px;cursor:pointer;font-size:0.85rem;color:var(--ink-muted);transition:all .15s;width:100%;justify-content:center"
            onmouseover="this.style.borderColor='var(--pistachio)';this.style.color='var(--pistachio-dark)'"
            onmouseout="this.style.borderColor='var(--border-dark)';this.style.color='var(--ink-muted)'">
            <i class="fa-solid fa-arrow-up-from-bracket"></i>
            <span id="featuredImageLabelText"><?= !empty($post['featured_image']) ? 'Upload new image' : 'Upload image' ?></span>
          </label>
          <div class="form-hint" style="text-align:center;margin-top:6px">JPG, PNG, GIF, WEBP. Max 5MB.</div>
          <div id="featuredImagePreview" style="display:none;margin-top:10px">
            <img id="featuredImageThumb" style="width:100%;border-radius:8px;display:block;border:2px solid var(--pistachio)" alt="" />
            <div style="font-size:0.75rem;color:var(--pistachio-dark);margin-top:4px;text-align:center">✓ Ready to upload — click Save / Publish below</div>
          </div>
          <script>
          document.getElementById('featuredImageInput').addEventListener('change', function() {
            var f = this.files[0]; if (!f) return;
            document.getElementById('featuredImageLabelText').textContent = f.name.length > 24 ? f.name.slice(0,24)+'…' : f.name;
            var r = new FileReader();
            r.onload = function(e) {
              document.getElementById('featuredImageThumb').src = e.target.result;
              document.getElementById('featuredImagePreview').style.display = 'block';
            };
            r.readAsDataURL(f);
          });
          </script>
        </div>
      </div>
    </div>
  </div>
</form>

<style>
@keyframes quill-spin {
  to { transform: rotate(360deg); }
}
/* Quill Snow overrides — styled to match card textarea layout */
.ql-toolbar.ql-snow {
  border: none !important;
  border-bottom: 1.5px solid var(--border-dark) !important;
  border-radius: 8px 8px 0 0 !important;
  background: var(--cream);
  padding: 10px 14px;
}
.ql-container.ql-snow {
  border: none !important;
  border-radius: 0 0 8px 8px !important;
  font-family: var(--font-body);
  font-size: 1rem;
}
.ql-editor {
  min-height: 400px;
  padding: 18px 20px;
  line-height: 1.75;
}

/* FIX 1: Placeholder must align exactly with editor padding so the
   blinking cursor never overlaps the placeholder text */
.ql-editor.ql-blank::before {
  content: attr(data-placeholder);
  position: absolute;
  left: 20px;      /* match .ql-editor padding-left */
  top: 18px;       /* match .ql-editor padding-top  */
  color: var(--ink-muted);
  font-style: normal;
  font-size: 0.95rem;
  pointer-events: none;
  user-select: none;
}

/* Tooltip styles injected by JS after Quill CSS loads — see initEditor() */
</style>
<script>
(function () {
  'use strict';

  var QUILL_CSS = 'https://cdnjs.cloudflare.com/ajax/libs/quill/1.3.7/quill.snow.min.css';
  var QUILL_JS  = 'https://cdnjs.cloudflare.com/ajax/libs/quill/1.3.7/quill.min.js';

  /* ── helpers ─────────────────────────────────────────────── */
  function loadCSS(href) {
    return new Promise(function (resolve) {
      /* avoid double-load */
      if (document.querySelector('link[href="' + href + '"]')) { resolve(); return; }
      var link = document.createElement('link');
      link.rel  = 'stylesheet';
      link.href = href;
      link.onload  = resolve;
      link.onerror = resolve; // still try to init even if CDN fails
      document.head.appendChild(link);
    });
  }

  function loadJS(src) {
    return new Promise(function (resolve, reject) {
      if (window.Quill) { resolve(); return; }
      var s = document.createElement('script');
      s.src = src;
      s.onload  = resolve;
      s.onerror = reject;
      document.head.appendChild(s);
    });
  }

  /* ── main init ───────────────────────────────────────────── */
  function initEditor() {
    var placeholder = document.getElementById('quillPlaceholder');
    var wrap        = document.getElementById('quillWrap');

    /* Show editor, hide placeholder */
    if (placeholder) placeholder.style.display = 'none';
    if (wrap)        wrap.style.display = 'block';

    var quill = new Quill('#quillEditor', {
      theme: 'snow',
      placeholder: 'Start writing your post…',
      modules: {
        toolbar: [
          [{ header: [1, 2, 3, false] }],
          ['bold', 'italic', 'underline', 'strike'],
          [{ color: [] }, { background: [] }],
          [{ list: 'ordered' }, { list: 'bullet' }],
          ['blockquote', 'code-block'],
          ['link', 'image'],
          [{ align: [] }],
          ['clean']
        ]
      }
    });

    /* ── Inject tooltip overrides AFTER Quill CSS — guaranteed last, always wins ── */
    (function () {
      var s = document.createElement('style');
      s.id  = 'ql-tooltip-override';
      s.textContent = [
        /* Toolbar: clip its own corners, allow tooltips to escape upward */
        '.ql-toolbar.ql-snow {',
        '  border-radius:8px 8px 0 0!important;border:none!important;',
        '  border-bottom:1.5px solid var(--border-dark)!important;',
        '  background:var(--cream,#faf8f4);overflow:visible!important;position:relative;',
        '}',
        '.ql-container.ql-snow {',
        '  border:none!important;border-radius:0 0 8px 8px!important;',
        '}',
        /* 1. Kill ::after on ALL toolbar elements completely */
        '.ql-toolbar button::after,',
        '.ql-toolbar .ql-picker-label::after {',
        '  content:none!important;display:none!important;',
        '}',
        /* 2. Re-enable only when data-tooltip is set */
        '.ql-toolbar button[data-tooltip]::after,',
        '.ql-toolbar .ql-picker-label[data-tooltip]::after {',
        '  content:attr(data-tooltip)!important;display:block!important;',
        '  position:absolute!important;bottom:calc(100% + 6px)!important;',
        '  left:50%!important;transform:translateX(-50%)!important;',
        '  background:#2d3436!important;color:#fff!important;',
        '  font-size:.68rem!important;white-space:nowrap!important;',
        '  padding:3px 8px!important;border-radius:4px!important;',
        '  pointer-events:none!important;opacity:0!important;',
        '  transition:opacity .15s!important;z-index:99999!important;',
        '}',
        /* 3. Show on hover */
        '.ql-toolbar button[data-tooltip]:hover::after,',
        '.ql-toolbar .ql-picker-label[data-tooltip]:hover::after {',
        '  opacity:1!important;',
        '}',
        /* 4. Remove Quill Snow black border on picker label */
        '.ql-toolbar button,.ql-toolbar .ql-picker-label { position:relative!important; }',
        '.ql-toolbar .ql-picker-label {',
        '  border:1px solid transparent!important;border-radius:4px!important;outline:none!important;',
        '}',
        '.ql-toolbar .ql-picker-label:hover,',
        '.ql-toolbar .ql-picker.ql-expanded .ql-picker-label {',
        '  border-color:var(--pistachio,#87AE73)!important;',
        '}'
      ].join('\n');
      document.head.appendChild(s);
    })();

    /* Tooltip labels — assign data-tooltip to every toolbar control */
    var tooltips = {
      'ql-bold'        : 'Bold',
      'ql-italic'      : 'Italic',
      'ql-underline'   : 'Underline',
      'ql-strike'      : 'Strikethrough',
      'ql-color'       : 'Text Color',
      'ql-background'  : 'Highlight',
      'ql-list'        : { 'ordered': 'Numbered List', 'bullet': 'Bullet List' },
      'ql-blockquote'  : 'Blockquote',
      'ql-code-block'  : 'Code Block',
      'ql-link'        : 'Insert Link',
      'ql-image'       : 'Insert Image',
      'ql-align'       : { '': 'Align Left', 'center': 'Align Center', 'right': 'Align Right', 'justify': 'Justify' },
      'ql-header'      : 'Heading',
      'ql-clean'       : 'Clear Formatting'
    };

    /* Assign to buttons */
    document.querySelectorAll('.ql-toolbar button').forEach(function (el) {
      for (var i = 0; i < el.classList.length; i++) {
        var cls = el.classList[i];
        if (tooltips[cls] !== undefined) {
          var val = el.value || el.dataset.value || '';
          var tip = typeof tooltips[cls] === 'object'
            ? (tooltips[cls][val] !== undefined ? tooltips[cls][val] : Object.values(tooltips[cls])[0])
            : tooltips[cls];
          el.setAttribute('data-tooltip', tip);
          break;
        }
      }
    });

    /* Assign to picker labels (the visible dropdown trigger) */
    document.querySelectorAll('.ql-toolbar .ql-picker').forEach(function (picker) {
      for (var i = 0; i < picker.classList.length; i++) {
        var cls = picker.classList[i];
        if (tooltips[cls] !== undefined) {
          var label = picker.querySelector('.ql-picker-label');
          var tip   = typeof tooltips[cls] === 'object' ? 'Heading' : tooltips[cls];
          if (label) label.setAttribute('data-tooltip', tip);
          break;
        }
      }
    });

    /* Sync editor content to hidden input on submit */
    var form   = document.getElementById('postForm');
    var hidden = document.getElementById('hiddenContent');
    if (form && hidden) {
      form.addEventListener('submit', function () {
        hidden.value = quill.root.innerHTML;
      });
    }

    /* ── Floating inline toolbar (MS Word style) ─────────────────────────
       Shows near the selected text with the most common formatting actions.
    ──────────────────────────────────────────────────────────────────────*/
    var floatBar = document.createElement('div');
    floatBar.id  = 'ql-float-bar';
    floatBar.innerHTML = [
      btn('bold',       'B',  '<strong style="color:#fff">B</strong>', 'Bold'),
      btn('italic',     'I',  '<em style="color:#fff">I</em>',         'Italic'),
      btn('underline',  'U',  '<u style="color:#fff">U</u>',           'Underline'),
      btn('strike',     'S',  '<s style="color:#fff">S</s>',           'Strikethrough'),
      '<span class="ql-fb-sep"></span>',
      btn('header-1',   'H1', '<span style="color:#fff">H1</span>',    'Heading 1'),
      btn('header-2',   'H2', '<span style="color:#fff">H2</span>',    'Heading 2'),
      '<span class="ql-fb-sep"></span>',
      btn('list-bullet', 'UL', '<span style="color:#fff">&#8226;&#8226;</span>', 'Bullet List'),
      btn('list-ordered','OL', '<span style="color:#fff">1.</span>',             'Numbered List'),
      '<span class="ql-fb-sep"></span>',
      btn('blockquote',  'BQ', '<span style="color:#fff">&#8220;&#8221;</span>', 'Blockquote'),
      btn('code-block',  'CB', '<span style="color:#fff">&lt;/&gt;</span>',      'Code Block'),
      btn('link',        'LK', '<span style="color:#fff">&#128279;</span>',      'Insert Link'),
      '<span class="ql-fb-sep"></span>',
      btn('clean',       'CL', '<span style="color:#fff">&#10006;</span>',       'Clear Format')
    ].join('');
    document.body.appendChild(floatBar);

    function btn(action, key, html, tip) {
      return '<button type="button" class="ql-fb-btn" data-action="' + action +
             '" title="' + tip + '">' + html + '</button>';
    }

    /* Inject float bar styles */
    var fs = document.createElement('style');
    fs.textContent = [
      '#ql-float-bar {',
      '  display:none;position:fixed;z-index:999999;',
      '  background:#1e1e1e;border-radius:8px;',
      '  padding:5px 6px;gap:2px;align-items:center;',
      '  box-shadow:0 4px 20px rgba(0,0,0,.35);',
      '  white-space:nowrap;',
      '}',
      '#ql-float-bar.ql-fb-show { display:flex; }',
      '.ql-fb-btn {',
      '  background:none;border:none;cursor:pointer;',
      '  color:#fff;font-size:.8rem;font-weight:600;',
      '  padding:4px 7px;border-radius:5px;',
      '  line-height:1;transition:background .15s,color .15s;',
      '  font-family:inherit;min-width:24px;text-align:center;',
      '}',
      '.ql-fb-btn:hover { background:rgba(255,255,255,.15);color:#fff; }',
      '.ql-fb-btn.ql-fb-active { background:var(--pistachio,#87AE73);color:#fff; }',
      '.ql-fb-sep { width:1px;height:18px;background:rgba(255,255,255,.2);margin:0 3px;display:inline-block; }'
    ].join('\n');
    document.head.appendChild(fs);

    /* Position & show/hide */
    function positionFloatBar() {
      var sel = window.getSelection();
      if (!sel || sel.isCollapsed || sel.rangeCount === 0) {
        floatBar.classList.remove('ql-fb-show');
        return;
      }
      /* Only show inside quill editor */
      var editorEl = document.getElementById('quillEditor');
      if (!editorEl) return;
      var node = sel.anchorNode;
      var inside = false;
      while (node) { if (node === editorEl) { inside = true; break; } node = node.parentNode; }
      if (!inside) { floatBar.classList.remove('ql-fb-show'); return; }

      var range = sel.getRangeAt(0).getBoundingClientRect();
      if (range.width === 0) { floatBar.classList.remove('ql-fb-show'); return; }

      floatBar.classList.add('ql-fb-show');
      updateActiveStates();

      /* Position above selection, centred, clamped to viewport */
      var bw = floatBar.offsetWidth  || 320;
      var bh = floatBar.offsetHeight || 42;
      var left = range.left + (range.width / 2) - (bw / 2);
      var top  = range.top  - bh - 10 + window.scrollY;

      /* Clamp horizontally */
      left = Math.max(8, Math.min(left, window.innerWidth - bw - 8));
      /* If not enough room above, show below */
      if (range.top - bh - 10 < 8) top = range.bottom + 10 + window.scrollY;

      floatBar.style.left = left + 'px';
      floatBar.style.top  = top  + 'px';
    }

    function updateActiveStates() {
      var fmt = quill.getFormat();
      floatBar.querySelectorAll('.ql-fb-btn').forEach(function (b) {
        var a = b.dataset.action;
        var active = false;
        if (a === 'bold'         && fmt.bold)               active = true;
        if (a === 'italic'       && fmt.italic)             active = true;
        if (a === 'underline'    && fmt.underline)          active = true;
        if (a === 'strike'       && fmt.strike)             active = true;
        if (a === 'header-1'     && fmt.header === 1)       active = true;
        if (a === 'header-2'     && fmt.header === 2)       active = true;
        if (a === 'list-bullet'  && fmt.list === 'bullet')  active = true;
        if (a === 'list-ordered' && fmt.list === 'ordered') active = true;
        if (a === 'blockquote'   && fmt.blockquote)         active = true;
        if (a === 'code-block'   && fmt['code-block'])      active = true;
        b.classList.toggle('ql-fb-active', active);
      });
    }

    /* Save last known selection so clean always has it even after focus loss */
    var lastSel = null;
    quill.on('selection-change', function (range) {
      if (range && range.length > 0) lastSel = range;
    });

    /* Button actions */
    floatBar.addEventListener('mousedown', function (e) {
      e.preventDefault();
      e.stopPropagation(); /* prevent document mousedown from hiding bar first */
      var btn = e.target.closest('.ql-fb-btn');
      if (!btn) return;
      var a   = btn.dataset.action;
      var sel = quill.getSelection() || lastSel; /* fallback to saved selection */
      if (!sel) return;
      var fmt = quill.getFormat(sel.index, sel.length);
      if (a === 'bold')          quill.format('bold',        !fmt.bold);
      if (a === 'italic')        quill.format('italic',      !fmt.italic);
      if (a === 'underline')     quill.format('underline',   !fmt.underline);
      if (a === 'strike')        quill.format('strike',      !fmt.strike);
      if (a === 'header-1')      quill.format('header',      fmt.header === 1 ? false : 1);
      if (a === 'header-2')      quill.format('header',      fmt.header === 2 ? false : 2);
      if (a === 'list-bullet')   quill.format('list',        fmt.list === 'bullet'  ? false : 'bullet');
      if (a === 'list-ordered')  quill.format('list',        fmt.list === 'ordered' ? false : 'ordered');
      if (a === 'blockquote')    quill.format('blockquote',  !fmt.blockquote);
      if (a === 'code-block')    quill.format('code-block',  !fmt['code-block']);
      if (a === 'clean') {
        quill.setSelection(sel.index, sel.length); /* restore selection first */
        quill.removeFormat(sel.index, sel.length);
        floatBar.classList.remove('ql-fb-show');
        lastSel = null;
        return;
      }
      if (a === 'link') {
        var url = prompt('Enter URL:');
        if (url) quill.format('link', url);
      }
      updateActiveStates();
    });

    /* Show on selection-change, hide on click outside */
    quill.on('selection-change', function (range) {
      if (range && range.length > 0) {
        setTimeout(positionFloatBar, 10);
      } else {
        floatBar.classList.remove('ql-fb-show');
      }
    });
    document.addEventListener('mouseup', function () {
      setTimeout(positionFloatBar, 20);
    });
    document.addEventListener('mousedown', function (e) {
      if (!floatBar.contains(e.target) && e.target.closest('#quillEditor') === null) {
        floatBar.classList.remove('ql-fb-show');
      }
    });
  }

  /* ── boot: load CSS + JS in parallel, init when both ready ── */
  function boot() {
    Promise.all([loadCSS(QUILL_CSS), loadJS(QUILL_JS)])
      .then(function () {
        requestAnimationFrame(function () {
          requestAnimationFrame(initEditor);
        });
      })
      .catch(function (err) {
        console.error('Quill failed to load:', err);
        var pl = document.getElementById('quillPlaceholder');
        if (pl) pl.innerHTML = '<span style="color:#e74c3c">⚠ Editor failed to load. Please refresh.</span>';
      });
  }

  /* ── slug, schedule, tags — runs immediately, no DOMContentLoaded needed ── */
  function initPageControls() {
    var titleInput = document.getElementById('postTitle');
    var slugInput  = document.getElementById('postSlug');
    if (!titleInput || !slugInput) return;
    var slugManual = slugInput.value.length > 0;

    titleInput.addEventListener('input', function () {
      if (!slugManual)
        slugInput.value = titleInput.value.toLowerCase()
          .replace(/[^a-z0-9\s-]/g, '').trim().replace(/\s+/g, '-').replace(/-+/g, '-');
    });
    slugInput.addEventListener('input', function () { slugManual = true; });

    var statusSel = document.getElementById('statusSelect');
    var schedGrp  = document.getElementById('scheduleGroup');
    if (statusSel && schedGrp) {
      statusSel.addEventListener('change', function () {
        schedGrp.style.display = this.value === 'scheduled' ? '' : 'none';
      });
    }

    document.querySelectorAll('.tag-suggestion').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var inp = document.querySelector('[name="tags"]');
        if (!inp) return;
        var cur = inp.value.split(',').map(function (t) { return t.trim(); }).filter(Boolean);
        if (!cur.includes(btn.dataset.tag)) {
          cur.push(btn.dataset.tag);
          inp.value = cur.join(', ');
          btn.style.background  = 'var(--pistachio-pale)';
          btn.style.borderColor = 'var(--pistachio)';
          btn.style.color       = 'var(--pistachio-dark)';
        }
      });
    });
  }

  /* Run both immediately — script is placed after DOM elements so they already exist */
  boot();
  initPageControls();

})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>