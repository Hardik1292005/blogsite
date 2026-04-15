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
        if ($status === 'scheduled' && !empty($_POST['scheduled_at'])) {
    // Saving a new or updated schedule
    $sched_raw = str_replace('T', ' ', trim($_POST['scheduled_at']));
    if (strlen($sched_raw) === 16) $sched_raw .= ':00';
    $scheduled_at = $conn->real_escape_string($sched_raw);
} elseif ($status === 'published' && $edit_id) {
    // Publishing an existing post — preserve scheduled_at if it had one
    // so the "Published on [scheduled date]" label still shows in the posts list
    $old_sched = $conn->query("SELECT scheduled_at FROM posts WHERE id=$edit_id")->fetch_assoc();
    $scheduled_at = !empty($old_sched['scheduled_at'])
        ? $conn->real_escape_string($old_sched['scheduled_at'])
        : null;
} else {
    $scheduled_at = null;
}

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
    $tags_array = array_map('trim', explode(',', $tags_raw));
    $tags_array = array_filter($tags_array);

    // Limit to 5 tags
    $tags_array = array_slice($tags_array, 0, 5);

    foreach ($tags_array as $tn) {
        // Limit each tag to 30 characters
        $tn = substr($tn, 0, 30);

        if (!$tn) continue;

        $ts = generateSlug($tn);
        $te = sanitize($conn, $tn);

        $conn->query("INSERT IGNORE INTO tags (name, slug) VALUES ('$te', '$ts')");
        $tag_id = $conn->query("SELECT id FROM tags WHERE slug='$ts'")->fetch_assoc()['id'] ?? 0;

        if ($tag_id) {
            $conn->query("INSERT IGNORE INTO post_tags (post_id, tag_id) VALUES ($edit_id, $tag_id)");
        }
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
  placeholder="Enter a compelling title..." required maxlength="100"
  value="<?= htmlspecialchars($post['title'] ?? '') ?>" />
<div style="display:flex;justify-content:space-between;margin-top:5px">
  <span style="font-size:0.75rem;color:var(--ink-muted)">Max 100 characters</span>
  <span id="titleCounter" style="font-size:0.75rem;color:var(--ink-muted)"><span id="titleCharCount"><?= mb_strlen($post['title']??'') ?></span>/100</span>
</div>
          </div>
          <div class="form-group">
            <label class="form-label" style="font-size:0.78rem">URL Slug</label>
            <div style="display:flex;gap:8px">
              <span style="padding:11px 14px;background:var(--cream);border:1.5px solid var(--border-dark);border-right:none;border-radius:8px 0 0 8px;font-size:0.82rem;color:var(--ink-muted);white-space:nowrap">/post.php?slug=</span>
              <input type="text" name="slug" id="postSlug" class="form-input" style="border-radius:0 8px 8px 0"
  placeholder="auto-generated-from-title" maxlength="100"
  value="<?= htmlspecialchars($post['slug'] ?? '') ?>" />
<div style="display:flex;justify-content:flex-end;margin-top:5px;align-items:stretch;gap:8px;
align-items:center;box-shadow:none !important;padding:0 14px;border-left:1.5px solid var(--border-dark);white-space:nowrap">
  <span id="slugCounter" style="font-size:0.75rem;color:var(--ink-muted)"><span id="slugCharCount"><?= mb_strlen($post['slug']??'') ?></span>/100</span>
</div>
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
          <textarea name="excerpt" id="excerptField" class="form-textarea" rows="3" maxlength="200" placeholder="Short description shown in post listings..."><?= htmlspecialchars($post['excerpt'] ?? '') ?></textarea>
<div style="display:flex;justify-content:space-between;margin-top:5px">
  <span style="font-size:0.75rem;color:var(--ink-muted)">Max 200 characters</span>
  <span id="excerptCounter" style="font-size:0.75rem;color:var(--ink-muted)"><span id="excerptCharCount"><?= mb_strlen($post['excerpt']??'') ?></span>/200</span>
</div>
        </div>
      </div>

      <!-- SEO -->
      <div class="admin-card">
        <div class="admin-card-header"><div class="admin-card-title">🔍 SEO Settings</div></div>
        <div class="admin-card-body">
          <div class="form-group">
            <label class="form-label">Meta Title</label>
            <input type="text" name="meta_title" id="metaTitleField" class="form-input" placeholder="SEO title (defaults to post title)"
  maxlength="100" value="<?= htmlspecialchars($post['meta_title'] ?? '') ?>" />
<div style="display:flex;justify-content:space-between;margin-top:5px">
  <span style="font-size:0.75rem;color:var(--ink-muted)">Max 100 characters</span>
  <span id="metaTitleCounter" style="font-size:0.75rem;color:var(--ink-muted)"><span id="metaTitleCount"><?= mb_strlen($post['meta_title']??'') ?></span>/100</span>
</div>
          </div>
          <div class="form-group" style="margin-bottom:0">
            <label class="form-label">Meta Description</label>
            <textarea name="meta_description" id="metaDescField" class="form-textarea" rows="2" maxlength="200" placeholder="Brief description for search results..."><?= htmlspecialchars($post['meta_description'] ?? '') ?></textarea>
<div style="display:flex;justify-content:space-between;margin-top:5px">
  <span style="font-size:0.75rem;color:var(--ink-muted)">Max 200 characters</span>
  <span id="metaDescCounter" style="font-size:0.75rem;color:var(--ink-muted)"><span id="metaDescCount"><?= mb_strlen($post['meta_description']??'') ?></span>/200</span>
</div>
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
          <input type="text" name="tags" id="tagsInput" class="form-input"
            placeholder="Max 5 tags, each up to 30 characters (comma separated)"
            maxlength="160"
            value="<?= htmlspecialchars($post_tags_str) ?>" />

          <div style="display:flex;justify-content:space-between;margin-top:5px">
            <span style="font-size:0.75rem;color:var(--ink-muted)">
              Max 5 tags • 30 chars each
            </span>
            <span id="tagsCounter" style="font-size:0.75rem;color:var(--ink-muted)">0/5</span>
          </div>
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

  function loadCSS(href) {
    return new Promise(function (resolve) {
      if (document.querySelector('link[href="' + href + '"]')) { resolve(); return; }
      var link = document.createElement('link');
      link.rel = 'stylesheet'; link.href = href;
      link.onload = resolve; link.onerror = resolve;
      document.head.appendChild(link);
    });
  }

  function loadJS(src) {
    return new Promise(function (resolve, reject) {
      if (window.Quill) { resolve(); return; }
      var s = document.createElement('script');
      s.src = src; s.onload = resolve; s.onerror = reject;
      document.head.appendChild(s);
    });
  }

  /* ── COLOURS for pickers ──────────────────────────────────────────── */
  var TEXT_COLORS = [
    '#000000','#434343','#666666','#999999','#b7b7b7','#cccccc','#d9d9d9','#ffffff',
    '#ff0000','#ff4500','#ff9900','#ffff00','#00ff00','#00ffff','#4a86e8','#9900ff',
    '#e6194b','#3cb44b','#ffe119','#4363d8','#f58231','#911eb4','#42d4f4','#f032e6',
    '#2d5a2d','#1e3a1e','#4a8c4a','#d97706','#dc2626','#2563eb','#7c3aed','#0f766e'
  ];
  var BG_COLORS = [
    'transparent',
    '#fff9c4','#fde68a','#fca5a5','#bbf7d0','#bfdbfe','#ddd6fe','#fbcfe8','#fed7aa',
    '#fef3c7','#d1fae5','#dbeafe','#ede9fe','#fce7f3','#ffedd5','#dcfce7','#cffafe',
    '#1e3a1e','#2d5a2d','#1e40af','#5b21b6','#991b1b','#92400e','#065f46','#164e63'
  ];

  /* ── inject all custom styles once ───────────────────────────────── */
  function injectStyles() {
    if (document.getElementById('ql-custom-styles')) return;
    var s = document.createElement('style');
    s.id = 'ql-custom-styles';
    s.textContent = `
      /* ── Quill shell ── */
      .ql-toolbar.ql-snow {
        border:none!important; border-bottom:1.5px solid var(--border-dark)!important;
        border-radius:8px 8px 0 0!important; background:var(--cream);
        padding:10px 14px; overflow:visible!important; position:relative; z-index:1;
      }
      .ql-container.ql-snow { border:none!important; border-radius:0 0 8px 8px!important;
        font-family:var(--font-body); font-size:1rem; }
      .ql-editor { min-height:400px; padding:18px 20px; line-height:1.75; }
      .ql-editor.ql-blank::before {
        content:attr(data-placeholder); position:absolute;
        left:20px; top:18px; color:var(--ink-muted);
        font-style:normal; font-size:0.95rem; pointer-events:none;
      }
      /* hide default Quill color/bg pickers — we use our own */
      .ql-color .ql-picker-options,
      .ql-background .ql-picker-options { display:none!important; }

      /* ── Custom colour popover ── */
      .ql-color-popover {
        display:none; position:fixed; z-index:999999;
        background:#fff; border:1.5px solid #e5e7eb;
        border-radius:12px; padding:10px;
        box-shadow:0 8px 32px rgba(0,0,0,0.18);
        width:220px;
      }
      .ql-color-popover.open { display:block; }
      .ql-color-popover-title {
        font-size:0.72rem; font-weight:700; color:#6b7280;
        text-transform:uppercase; letter-spacing:.06em;
        margin-bottom:8px; padding:0 2px;
      }
      .ql-color-grid {
        display:grid; grid-template-columns:repeat(8,1fr); gap:4px;
      }
      .ql-color-swatch {
        width:20px; height:20px; border-radius:4px;
        cursor:pointer; border:1.5px solid rgba(0,0,0,0.08);
        transition:transform .12s, box-shadow .12s;
      }
      .ql-color-swatch:hover { transform:scale(1.25); box-shadow:0 2px 8px rgba(0,0,0,0.2); }
      .ql-color-swatch[data-color="transparent"] {
        background:linear-gradient(135deg,#fff 45%,#e74c3c 45%,#e74c3c 55%,#fff 55%)!important;
        border-color:#e5e7eb!important;
      }

      /* ── Floating format bar ── */
      #ql-float-bar {
        display:none; position:fixed; z-index:999998;
        background:#1a1a2e; border-radius:10px;
        padding:5px 7px; gap:2px; align-items:center;
        box-shadow:0 6px 24px rgba(0,0,0,.4);
        white-space:nowrap; border:1px solid rgba(255,255,255,.1);
      }
      #ql-float-bar.fb-show { display:flex; }
      .fb-btn {
        background:none; border:none; cursor:pointer; color:#e8e8e8;
        font-size:.78rem; font-weight:700; padding:4px 7px; border-radius:6px;
        line-height:1; transition:background .12s; font-family:inherit;
        min-width:22px; text-align:center; position:relative;
      }
      .fb-btn:hover { background:rgba(255,255,255,.14); }
      .fb-btn.fb-active { background:var(--pistachio-dark,#5a8c4a); color:#fff; }
      .fb-btn[data-tip]:hover::after {
        content:attr(data-tip); position:absolute;
        bottom:calc(100% + 6px); left:50%; transform:translateX(-50%);
        background:#000; color:#fff; font-size:.65rem; font-weight:600;
        padding:3px 8px; border-radius:4px; white-space:nowrap;
        pointer-events:none; opacity:.9;
      }
      .fb-sep { width:1px; height:16px; background:rgba(255,255,255,.2);
        margin:0 3px; flex-shrink:0; }
      .fb-color-dot {
        width:14px; height:14px; border-radius:3px; display:inline-block;
        vertical-align:middle; margin-left:3px;
        border:1px solid rgba(255,255,255,.3);
      }
    `;
    document.head.appendChild(s);
  }

  /* ── build colour popover ─────────────────────────────────────────── */
  function buildColorPopover(id, title, colors, onPick) {
    var el = document.createElement('div');
    el.className = 'ql-color-popover';
    el.id = id;
    var titleEl = document.createElement('div');
    titleEl.className = 'ql-color-popover-title';
    titleEl.textContent = title;
    el.appendChild(titleEl);
    var grid = document.createElement('div');
    grid.className = 'ql-color-grid';
    colors.forEach(function (c) {
      var sw = document.createElement('div');
      sw.className = 'ql-color-swatch';
      sw.style.background = c === 'transparent' ? '' : c;
      sw.dataset.color = c;
      sw.title = c;
      sw.addEventListener('mousedown', function (e) {
        e.preventDefault(); e.stopPropagation();
        onPick(c === 'transparent' ? false : c);
        el.classList.remove('open');
      });
      grid.appendChild(sw);
    });
    el.appendChild(grid);
    document.body.appendChild(el);
    return el;
  }

  /* ── position a popover near a button (viewport-safe) ──────────────── */
  function positionPopover(popover, anchorRect) {
    popover.style.visibility = 'hidden';
    popover.style.top = '0px';
    popover.style.left = '0px';
    popover.classList.add('open');
    requestAnimationFrame(function () {
      var pw = popover.offsetWidth || 220;
      var ph = popover.offsetHeight || 160;
      var left = anchorRect.left;
      var top  = anchorRect.bottom + 6; // below anchor by default

      // flip above if not enough room below
      if (top + ph > window.innerHeight - 8) top = anchorRect.top - ph - 6;
      // clamp horizontal
      if (left + pw > window.innerWidth - 8) left = window.innerWidth - pw - 8;
      if (left < 8) left = 8;

      popover.style.left = left + 'px';
      popover.style.top  = top  + 'px';
      popover.style.visibility = 'visible';
    });
  }

  /* ══════════════════════════════════════════════════════════════════
     MAIN EDITOR INIT
  ══════════════════════════════════════════════════════════════════ */
  function initEditor() {
    injectStyles();

    var placeholder = document.getElementById('quillPlaceholder');
    var wrap        = document.getElementById('quillWrap');
    if (placeholder) placeholder.style.display = 'none';
    if (wrap)        wrap.style.display = 'block';

    /* ── init Quill ────────────────────────────────────────────────── */
    var quill = new Quill('#quillEditor', {
      theme: 'snow',
      placeholder: 'Start writing your post…',
      modules: {
        toolbar: {
          container: [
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
      }
    });

    /* ── sync to hidden input on submit ───────────────────────────── */
    var form   = document.getElementById('postForm');
    var hidden = document.getElementById('hiddenContent');
    if (form && hidden) {
      form.addEventListener('submit', function () {
        hidden.value = quill.root.innerHTML;
      });
    }

    /* ── save selection before toolbar focus causes blur ──────────── */
    var savedRange = null;
    quill.on('selection-change', function (range) {
      if (range) savedRange = range;
    });
    quill.root.addEventListener('blur', function () {
      var r = quill.getSelection();
      if (r) savedRange = r;
    });

    function restoreAndGetRange() {
      if (savedRange) quill.setSelection(savedRange.index, savedRange.length, 'silent');
      return quill.getSelection() || savedRange;
    }

    /* ── colour popovers ───────────────────────────────────────────── */
    var textColorDot = null;
    var bgColorDot   = null;
    var currentTextColor = '#000000';
    var currentBgColor   = 'transparent';

    var textPopover = buildColorPopover('ql-text-color-pop', 'Text colour', TEXT_COLORS,
      function (color) {
        var range = restoreAndGetRange();
        if (!range || range.length === 0) return;
        quill.formatText(range.index, range.length, 'color', color || false, 'user');
        currentTextColor = color || '#000000';
        if (textColorDot) textColorDot.style.background = currentTextColor;
      }
    );

    var bgPopover = buildColorPopover('ql-bg-color-pop', 'Highlight colour', BG_COLORS,
      function (color) {
        var range = restoreAndGetRange();
        if (!range || range.length === 0) return;
        quill.formatText(range.index, range.length, 'background', color || false, 'user');
        currentBgColor = color || 'transparent';
        if (bgColorDot) bgColorDot.style.background = currentBgColor === 'transparent'
          ? 'linear-gradient(135deg,#fff 45%,#e74c3c 45%,#e74c3c 55%,#fff 55%)' : currentBgColor;
      }
    );

    /* Wire toolbar colour buttons to our popovers */
    function wireColorBtn(cls, popover) {
      var btn = document.querySelector('.ql-toolbar .' + cls + ' .ql-picker-label');
      if (!btn) return null;
      /* add coloured dot indicator */
      var dot = document.createElement('span');
      dot.className = 'fb-color-dot';
      dot.style.background = cls === 'ql-color' ? '#000000' : 'transparent';
      btn.appendChild(dot);

      btn.addEventListener('mousedown', function (e) {
        e.preventDefault(); e.stopPropagation();
        /* close the other popover */
        var other = (popover === textPopover) ? bgPopover : textPopover;
        other.classList.remove('open');

        if (popover.classList.contains('open')) {
          popover.classList.remove('open');
          return;
        }
        positionPopover(popover, btn.getBoundingClientRect());
      });
      return dot;
    }

    /* Defer wiring until toolbar DOM is painted */
    requestAnimationFrame(function () {
      textColorDot = wireColorBtn('ql-color', textPopover);
      bgColorDot   = wireColorBtn('ql-background', bgPopover);
    });

    /* Close popovers on outside click */
    document.addEventListener('mousedown', function (e) {
      if (!textPopover.contains(e.target) &&
          !e.target.closest('.ql-color')) {
        textPopover.classList.remove('open');
      }
      if (!bgPopover.contains(e.target) &&
          !e.target.closest('.ql-background')) {
        bgPopover.classList.remove('open');
      }
    });

    /* ── Wire header select to apply only to current block ─────────── */
    requestAnimationFrame(function () {
      var headerPicker = document.querySelector('.ql-toolbar .ql-header');
      if (!headerPicker) return;
      var items = headerPicker.querySelectorAll('.ql-picker-item');
      items.forEach(function (item) {
        item.addEventListener('mousedown', function (e) {
          e.preventDefault(); e.stopPropagation();
          var val = item.dataset.value || false;
          var level = val ? parseInt(val) : false;
          var range = restoreAndGetRange();
          if (range) {
            quill.setSelection(range.index, range.length, 'silent');
            quill.format('header', level, 'user');
          }
        });
      });
    });

    /* ══════════════════════════════════════════════════════════════
       FLOATING FORMAT BAR — fixed positioning, viewport-safe
    ══════════════════════════════════════════════════════════════ */
    var floatBar = document.createElement('div');
    floatBar.id = 'ql-float-bar';

    function mkBtn(action, label, tip) {
      return '<button type="button" class="fb-btn" data-action="' + action +
             '" data-tip="' + tip + '">' + label + '</button>';
    }
    function mkSep() { return '<span class="fb-sep"></span>'; }

    floatBar.innerHTML = [
      mkBtn('bold',         '<strong>B</strong>',    'Bold'),
      mkBtn('italic',       '<em>I</em>',            'Italic'),
      mkBtn('underline',    '<u>U</u>',              'Underline'),
      mkBtn('strike',       '<s>S</s>',              'Strikethrough'),
      mkSep(),
      mkBtn('h1',           'H1',                    'Heading 1'),
      mkBtn('h2',           'H2',                    'Heading 2'),
      mkBtn('h3',           'H3',                    'Heading 3'),
      mkSep(),
      mkBtn('list-bullet',  '&#8226;&#8226;',        'Bullet List'),
      mkBtn('list-ordered', '1.',                    'Numbered List'),
      mkSep(),
      mkBtn('blockquote',   '&#8220;&#8221;',        'Blockquote'),
      mkBtn('code-block',   '&lt;/&gt;',             'Code Block'),
      mkBtn('link',         '&#128279;',             'Insert Link'),
      mkSep(),
      mkBtn('color-text',   'A<span class="fb-color-dot" id="fb-text-dot" style="background:#000"></span>', 'Text Colour'),
      mkBtn('color-bg',     '&#9632;<span class="fb-color-dot" id="fb-bg-dot" style="background:linear-gradient(135deg,#fff 45%,#e74c3c 45%,#e74c3c 55%,#fff 55%)"></span>', 'Highlight'),
      mkSep(),
      mkBtn('clean',        '&#10006;',              'Clear Formatting')
    ].join('');
    document.body.appendChild(floatBar);

    /* mini colour popovers wired to float bar buttons */
    var fbTextPop = buildColorPopover('fb-text-color-pop', 'Text colour', TEXT_COLORS,
      function (color) {
        var range = restoreAndGetRange();
        if (!range || range.length === 0) return;
        quill.formatText(range.index, range.length, 'color', color || false, 'user');
        currentTextColor = color || '#000000';
        var dot = document.getElementById('fb-text-dot');
        if (dot) dot.style.background = currentTextColor;
        if (textColorDot) textColorDot.style.background = currentTextColor;
      }
    );
    var fbBgPop = buildColorPopover('fb-bg-color-pop', 'Highlight colour', BG_COLORS,
      function (color) {
        var range = restoreAndGetRange();
        if (!range || range.length === 0) return;
        quill.formatText(range.index, range.length, 'background', color || false, 'user');
        currentBgColor = color || 'transparent';
        var dot = document.getElementById('fb-bg-dot');
        var bg = currentBgColor === 'transparent'
          ? 'linear-gradient(135deg,#fff 45%,#e74c3c 45%,#e74c3c 55%,#fff 55%)'
          : currentBgColor;
        if (dot) dot.style.background = bg;
        if (bgColorDot) bgColorDot.style.background = bg;
      }
    );

    /* ── update active states ──────────────────────────────────────── */
    function updateActive() {
      var fmt = quill.getFormat(savedRange || quill.getSelection() || { index: 0, length: 0 });
      var map = {
        'bold': fmt.bold, 'italic': fmt.italic,
        'underline': fmt.underline, 'strike': fmt.strike,
        'h1': fmt.header === 1, 'h2': fmt.header === 2, 'h3': fmt.header === 3,
        'list-bullet': fmt.list === 'bullet', 'list-ordered': fmt.list === 'ordered',
        'blockquote': fmt.blockquote, 'code-block': fmt['code-block']
      };
      floatBar.querySelectorAll('.fb-btn').forEach(function (b) {
        b.classList.toggle('fb-active', !!map[b.dataset.action]);
      });
    }

    /* ── FIXED positioning — use viewport coords ONLY ──────────────── */
    function showBar(rect) {
      floatBar.style.visibility = 'hidden';
      floatBar.classList.add('fb-show');

      requestAnimationFrame(function () {
        var bw = floatBar.offsetWidth  || 380;
        var bh = floatBar.offsetHeight || 44;

        /* centre horizontally above selection */
        var left = rect.left + rect.width / 2 - bw / 2;
        /* default: above selection */
        var top  = rect.top - bh - 10;

        /* clamp left edge */
        if (left < 8) left = 8;
        if (left + bw > window.innerWidth - 8) left = window.innerWidth - bw - 8;

        /* flip below if too close to top of viewport */
        if (top < 8) top = rect.bottom + 10;

        /* if still off bottom, just sit at 8px from top */
        if (top + bh > window.innerHeight - 8) top = 8;

        floatBar.style.left = left + 'px';
        floatBar.style.top  = top  + 'px';
        floatBar.style.visibility = 'visible';

        updateActive();
      });
    }

    function hideBar() {
      floatBar.classList.remove('fb-show');
    }

    /* ── detect selection and show/hide ───────────────────────────── */
    var _showTimer = null;
    function tryShow() {
      clearTimeout(_showTimer);
      _showTimer = setTimeout(function () {
        var nSel = window.getSelection();
        if (!nSel || nSel.isCollapsed || nSel.rangeCount === 0) { hideBar(); return; }

        /* verify selection is inside Quill editor */
        var edEl = quill.root;
        var node = nSel.anchorNode;
        var inside = false;
        while (node) { if (node === edEl) { inside = true; break; } node = node.parentNode; }
        if (!inside) { hideBar(); return; }

        var r = quill.getSelection();
        if (!r || r.length === 0) { hideBar(); return; }

        savedRange = r;
        var nativeRange = nSel.getRangeAt(0).getBoundingClientRect();
        if (nativeRange.width === 0 && nativeRange.height === 0) { hideBar(); return; }

        showBar(nativeRange);
      }, 25);
    }

    /* ── float bar button actions ──────────────────────────────────── */
    floatBar.addEventListener('mousedown', function (e) {
      e.preventDefault(); e.stopPropagation();

      /* close colour pops on any action */
      fbTextPop.classList.remove('open');
      fbBgPop.classList.remove('open');

      var btn = e.target.closest('.fb-btn');
      if (!btn) return;
      var action = btn.dataset.action;
      var range = restoreAndGetRange();
      if (!range) return;

      /* inline formats — apply only to selection */
      if (action === 'bold') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.formatText(range.index, range.length, 'bold', !fmt.bold, 'user');
      } else if (action === 'italic') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.formatText(range.index, range.length, 'italic', !fmt.italic, 'user');
      } else if (action === 'underline') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.formatText(range.index, range.length, 'underline', !fmt.underline, 'user');
      } else if (action === 'strike') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.formatText(range.index, range.length, 'strike', !fmt.strike, 'user');

      /* block formats — applied via quill.format (affects current block) */
      } else if (action === 'h1') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.setSelection(range.index, range.length, 'silent');
        quill.format('header', fmt.header === 1 ? false : 1, 'user');
      } else if (action === 'h2') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.setSelection(range.index, range.length, 'silent');
        quill.format('header', fmt.header === 2 ? false : 2, 'user');
      } else if (action === 'h3') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.setSelection(range.index, range.length, 'silent');
        quill.format('header', fmt.header === 3 ? false : 3, 'user');
      } else if (action === 'list-bullet') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.setSelection(range.index, range.length, 'silent');
        quill.format('list', fmt.list === 'bullet' ? false : 'bullet', 'user');
      } else if (action === 'list-ordered') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.setSelection(range.index, range.length, 'silent');
        quill.format('list', fmt.list === 'ordered' ? false : 'ordered', 'user');
      } else if (action === 'blockquote') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.setSelection(range.index, range.length, 'silent');
        quill.format('blockquote', !fmt.blockquote, 'user');
      } else if (action === 'code-block') {
        var fmt = quill.getFormat(range.index, range.length);
        quill.setSelection(range.index, range.length, 'silent');
        quill.format('code-block', !fmt['code-block'], 'user');

      /* link */
      } else if (action === 'link') {
        var url = prompt('Enter URL:');
        if (url) quill.formatText(range.index, range.length, 'link', url, 'user');

      /* colour pickers */
      } else if (action === 'color-text') {
        fbBgPop.classList.remove('open');
        positionPopover(fbTextPop, btn.getBoundingClientRect());
        return; /* keep bar open */
      } else if (action === 'color-bg') {
        fbTextPop.classList.remove('open');
        positionPopover(fbBgPop, btn.getBoundingClientRect());
        return; /* keep bar open */

      /* clear */
      } else if (action === 'clean') {
        quill.removeFormat(range.index, range.length, 'user');
        hideBar(); return;
      }

      /* restore selection so bar active states reflect new format */
      quill.setSelection(savedRange.index, savedRange.length, 'silent');
      updateActive();
    });

    /* ── event wiring ──────────────────────────────────────────────── */

    /* 1 — Quill selection-change */
    quill.on('selection-change', function (range) {
      if (range && range.length > 0) { savedRange = range; tryShow(); }
      else hideBar();
    });

    /* 2 — mouseup inside editor (catches cases Quill misses) */
    quill.root.addEventListener('mouseup', function () { tryShow(); });

    /* 3 — keyboard selection */
    quill.root.addEventListener('keyup', function (e) {
      if (e.shiftKey ||
          (e.key === 'a' && (e.ctrlKey || e.metaKey)) ||
          ['ArrowLeft','ArrowRight','ArrowUp','ArrowDown','Home','End'].includes(e.key)) {
        tryShow();
      }
    });

    /* 4 — hide on outside click (but not floatbar or colour pops) */
    document.addEventListener('mousedown', function (e) {
      var inBar  = floatBar.contains(e.target);
      var inPops = fbTextPop.contains(e.target) || fbBgPop.contains(e.target) ||
                   textPopover.contains(e.target) || bgPopover.contains(e.target);
      var inEd   = quill.root.contains(e.target);
      if (!inBar && !inPops && !inEd) {
        hideBar();
        fbTextPop.classList.remove('open');
        fbBgPop.classList.remove('open');
      }
    });

    /* 5 — reposition on scroll/resize */
    window.addEventListener('scroll', function () {
      if (floatBar.classList.contains('fb-show')) tryShow();
    }, { passive: true });
    window.addEventListener('resize', function () {
      if (floatBar.classList.contains('fb-show')) hideBar();
    });
  }

  /* ── boot ──────────────────────────────────────────────────────────── */
  function boot() {
    Promise.all([loadCSS(QUILL_CSS), loadJS(QUILL_JS)])
      .then(function () {
        requestAnimationFrame(function () { requestAnimationFrame(initEditor); });
      })
      .catch(function (err) {
        console.error('Quill load failed:', err);
        var pl = document.getElementById('quillPlaceholder');
        if (pl) pl.innerHTML = '<span style="color:#e74c3c">⚠ Editor failed to load. Please refresh.</span>';
      });
  }

  /* ── slug / schedule / tag controls (unchanged) ─────────────────── */
  function initPageControls() {
    var titleInput = document.getElementById('postTitle');
    var slugInput  = document.getElementById('postSlug');
    if (!titleInput || !slugInput) return;
    var slugManual = slugInput.value.length > 0;

    titleInput.addEventListener('input', function () {
  if (!slugManual) {
    let slug = titleInput.value.toLowerCase()
      .replace(/[^a-z0-9\s-]/g,'')
      .trim()
      .replace(/\s+/g,'-')
      .replace(/-+/g,'-');

    slugInput.value = slug;

    // ✅ UPDATE COUNTER MANUALLY
    var slugCount = document.getElementById('slugCharCount');
    var slugWrap  = document.getElementById('slugCounter');

    if (slugCount) {
      let len = slug.length;
      if (len > 100) {
        slugInput.value = slug.slice(0, 100);
        len = 100;
      }
      slugCount.textContent = len;

      if (slugWrap) {
        slugWrap.style.color =
          len >= 90 ? '#dc2626' :
          len >= 75 ? '#d97706' :
          'var(--ink-muted)';
      }
    }
  }
});
    slugInput.addEventListener('input', function () { slugManual = true; });
    // Live character counters
function initCounter(inputId, countId, counterId, max) {
  var el = document.getElementById(inputId);
  var cnt = document.getElementById(countId);
  var wrap = document.getElementById(counterId);
  if (!el || !cnt) return;
  el.addEventListener('input', function() {
    var len = this.value.length;
    if (len > max) { this.value = this.value.slice(0, max); len = max; }
    cnt.textContent = len;
    if (wrap) wrap.style.color = len >= max * 0.9 ? '#dc2626' : len >= max * 0.75 ? '#d97706' : 'var(--ink-muted)';
  });
}
initCounter('postTitle',     'titleCharCount',    'titleCounter',      100);
initCounter('postSlug',      'slugCharCount',     'slugCounter',       100);
initCounter('excerptField',  'excerptCharCount',  'excerptCounter',    200);
initCounter('metaTitleField','metaTitleCount',    'metaTitleCounter',  100);
initCounter('metaDescField', 'metaDescCount',     'metaDescCounter',   200);

    var statusSel = document.getElementById('statusSelect');
    var schedGrp  = document.getElementById('scheduleGroup');
    if (statusSel && schedGrp) {
      statusSel.addEventListener('change', function () {
        schedGrp.style.display = this.value === 'scheduled' ? '' : 'none';
      });
    }
    
  }

  boot();
  initPageControls();
})();
</script>
<script>
document.addEventListener("DOMContentLoaded", function () {

  const input = document.getElementById("tagsInput");
  const counter = document.getElementById("tagsCounter");

  if (!input || !counter) return;

  function normalizeTags(value) {
    let tags = value.split(',')
      .map(t => t.trim())
      .filter(t => t.length > 0);

    tags = [...new Set(tags)];
    tags = tags.slice(0, 5);
    tags = tags.map(tag => tag.substring(0, 30));

    return tags;
  }

  function updateUI(rewrite = false) {
  let raw = input.value;

  let tags = raw.split(',')
    .map(t => t.trim())
    .filter(t => t.length > 0);

  // 🚫 HARD LIMIT (PREVENT 6th TAG)
  if (tags.length > 5) {
    tags = tags.slice(0, 5);
    rewrite = true; // force correction
  }

  counter.textContent = tags.length + "/5";

  if (rewrite) {
    tags = [...new Set(tags)];
    tags = tags.map(tag => tag.substring(0, 30));
    input.value = tags.join(', ');
  }
}

  // Allow typing freely
input.addEventListener("input", function (e) {

  let cursorPos = input.selectionStart;
  let raw = input.value;

  let parts = raw.split(',');

  let result = [];
  let changed = false;

  for (let i = 0; i < parts.length; i++) {
    let tag = parts[i];

    // Trim only for validation, not typing feel
    let cleanTag = tag.trim();

    // 🚫 HARD LIMIT: 30 CHARACTERS
    if (cleanTag.length > 30) {
      cleanTag = cleanTag.substring(0, 30);
      changed = true;
    }

    if (cleanTag.length > 0) {
      result.push(cleanTag);
    }
  }

  // 🚫 LIMIT TO 5 TAGS
  if (result.length > 5) {
    result = result.slice(0, 5);
    changed = true;

    counter.style.color = "red";
    setTimeout(() => counter.style.color = "", 800);
  }

  // ✅ ONLY rewrite when needed
  if (changed) {
    input.value = result.join(', ');
    input.setSelectionRange(input.value.length, input.value.length);
  }

  counter.textContent = result.length + "/5";
});

// Normalize only when needed
input.addEventListener("blur", function () {
  updateUI(true);
});

input.addEventListener("paste", function () {
  setTimeout(() => updateUI(true), 50);
});

  updateUI();

  document.querySelectorAll(".tag-suggestion").forEach(btn => {
    btn.addEventListener("click", function () {

      let current = normalizeTags(input.value);

      if (current.length >= 5) {
        counter.style.color = "red";
        setTimeout(() => counter.style.color = "", 1200);
        return;
      }

      let tag = this.dataset.tag.trim().substring(0, 30);

      if (!current.includes(tag)) {
        current.push(tag);
      }

      input.value = current.join(', ');
      updateUI(true);

      // UI highlight
      this.style.background  = 'var(--pistachio-pale)';
      this.style.borderColor = 'var(--pistachio)';
      this.style.color       = 'var(--pistachio-dark)';
    });
  });

  const form = document.getElementById("postForm");
  if (form) {
    form.addEventListener("submit", function () {
      const tags = normalizeTags(input.value);
      input.value = tags.join(', ');
    });
  }

});
</script>
<?php require_once __DIR__ . '/footer.php'; ?>