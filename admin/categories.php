<?php
require_once __DIR__ . '/../config/database.php';
$admin_page = 'categories';
$admin_title = 'Categories';
if(!isEditor()) { echo '<div class="alert alert-error">Access denied.</div>'; require_once __DIR__.'/footer.php'; exit; }

$error = ''; $success = '';
$edit_cat = null;

if(isset($_GET['delete'])) {
    if(!isAdmin()) { frameRedirect('categories.php?msg=denied'); }
    $did = (int)$_GET['delete'];
    $conn->query("UPDATE posts SET category_id=NULL WHERE category_id=$did");
    $conn->query("DELETE FROM categories WHERE id=$did");
    frameRedirect('categories.php?msg=deleted');
}

if($_SERVER['REQUEST_METHOD']==='POST') {
    if(!verifyCsrf($_POST['csrf_token']??'')) { $error='CSRF mismatch.'; }
    else {
        $name  = $conn->real_escape_string(trim(strip_tags($_POST['name']??'')));
        $slug  = $conn->real_escape_string(trim(strip_tags($_POST['slug']??''))) ?: generateSlug(trim($_POST['name']??''));
        $desc  = $conn->real_escape_string(trim(strip_tags($_POST['description']??'')));
        if(mb_strlen($desc) > 100) { $error = 'Description must be 100 characters or fewer.'; }
        $color = $conn->real_escape_string(trim($_POST['color']??'#87AE73'));
        $raw_icon = trim($_POST['icon'] ?? '');
        if (empty($raw_icon)) { $raw_icon = '📁'; }
        $chars = preg_split('//u', $raw_icon, -1, PREG_SPLIT_NO_EMPTY);
        $raw_icon = $chars[0] ?? '📁';
        $raw_icon = mb_convert_encoding($raw_icon, 'UTF-8', 'UTF-8');
        $icon  = $conn->real_escape_string($raw_icon);
        $eid   = (int)($_POST['edit_id']??0);
        if(!$name) { $error='Category name is required.'; }
          elseif(mb_strlen(trim($_POST['name']??'')) > 30) { $error='Category name must be 30 characters or fewer.'; }
          elseif(mb_strlen(trim($_POST['slug']??'')) > 30) { $error='Slug must be 30 characters or fewer.'; }
        else {
            if($eid) {
                $conn->query("UPDATE categories SET name='$name',slug='$slug',description='$desc',color='$color',icon='$icon' WHERE id=$eid");
            } else {
                if($conn->query("SELECT id FROM categories WHERE slug='$slug'")->num_rows>0) $slug.='-'.time();
                $conn->query("INSERT INTO categories (name,slug,description,color,icon) VALUES ('$name','$slug','$desc','$color','$icon')");
            }
            frameRedirect('categories.php?msg=saved');
        }
    }
}

// ── Clean up any HTML-encoded data ───────────────────────────────────────────
$cats_check = $conn->query("SELECT id, name, slug, description, icon FROM categories");
if ($cats_check) {
    while ($cc = $cats_check->fetch_assoc()) {
        $needs_fix = false; $fix = [];
        foreach (['name','slug','description','icon'] as $field) {
            $decoded = html_entity_decode($cc[$field] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded !== $cc[$field]) { $fix[$field] = $conn->real_escape_string($decoded); $needs_fix = true; }
        }
        if ($needs_fix) {
            $sets = implode(',', array_map(fn($k,$v) => "$k='$v'", array_keys($fix), $fix));
            $conn->query("UPDATE categories SET $sets WHERE id={$cc['id']}");
        }
    }
}

if(isset($_GET['edit'])) {
    $edit_cat = $conn->query("SELECT * FROM categories WHERE id=".(int)$_GET['edit'])->fetch_assoc();
    if ($edit_cat) {
        foreach (['name','description'] as $f) {
            if (isset($edit_cat[$f])) $edit_cat[$f] = html_entity_decode($edit_cat[$f], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
}

require_once __DIR__ . '/header.php';

$msg = $_GET['msg']??'';
$categories = $conn->query("SELECT c.*, COUNT(p.id) as post_count FROM categories c LEFT JOIN posts p ON c.id=p.category_id GROUP BY c.id ORDER BY c.name");
?>

<?php if($msg==='saved'): ?><div class="alert alert-success">✅ Category saved.</div><?php endif; ?>
<?php if($msg==='deleted'): ?><div class="alert alert-success">✅ Category deleted.</div><?php endif; ?>
<?php if($error): ?><div class="alert alert-error"><?= $error ?></div><?php endif; ?>

<div class="admin-page-header">
  <h1 class="admin-page-title">Categories</h1>
</div>

<div style="display:grid;grid-template-columns:1fr 360px;gap:24px;align-items:start">
  <!-- List -->
  <div class="admin-card">
    <div style="padding:16px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
      <div style="position:relative;flex:1">
        <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.85rem;pointer-events:none"></i>
        <input type="text" id="catSearch" class="search-input"
               placeholder="Search categories by name, slug or description..."
               style="width:100%;padding-left:36px;font-size:0.88rem"
               autocomplete="off" />
      </div>
      <span id="catSearchCount" style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap"></span>
    </div>
    <div style="overflow-x:auto">
      <table class="admin-table">
        <thead><tr><th>Name</th><th>Slug</th><th>Description</th><th>Posts</th><th>Icon</th><th>Color</th><th>Actions</th></tr></thead>
        <tbody id="catTableBody">
          <?php while($cat = $categories->fetch_assoc()): ?>
          <tr data-category="<?= htmlspecialchars(strtolower($cat['name'] . ' ' . $cat['slug'] . ' ' . ($cat['description'] ?? ''))) ?>">
            <td class="td-name"><?= htmlspecialchars($cat['name']) ?></td>
            <td class="td-slug"><code><?= htmlspecialchars($cat['slug']) ?></code></td>
            <td class="td-desc"><?= htmlspecialchars($cat['description'] ?? '') ?></td>
            <td><span class="status-badge status-published"><?= $cat['post_count'] ?></span></td>
            <td style="font-size:1.6rem;text-align:center"><?= htmlspecialchars($cat['icon'] ?? '📁') ?></td>
            <td><span style="display:inline-block;width:24px;height:24px;border-radius:50%;background:<?= $cat['color'] ?>;border:2px solid var(--border-dark)"></span></td>
            <td>
              <div class="table-actions">
                <a href="categories.php?edit=<?= $cat['id'] ?>" class="action-btn" title="Edit"><i class="fa-solid fa-pencil"></i></a>
                <a href="<?= SITE_URL ?>/category.php?slug=<?= $cat['slug'] ?>" target="_blank" class="action-btn" title="View"><i class="fa-solid fa-eye"></i></a>
                <?php if(isAdmin()): ?>
                <a href="?delete=<?= $cat['id'] ?>"
                   class="action-btn delete"
                   title="Delete category"
                   onclick="return confirm('<?= $cat['post_count'] > 0 ? "This category has {$cat['post_count']} post(s). They will be moved to Uncategorized. Delete anyway?" : "Delete category '{$cat['name']}'?" ?>')">
                  <i class="fa-solid fa-trash"></i>
                </a>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endwhile; ?>
        </tbody>
      </table>
      <div id="catNoResults" style="display:none;text-align:center;padding:48px;color:var(--ink-muted)">
        <div style="font-size:2rem;margin-bottom:8px">📂</div>
        <div style="font-weight:600">No categories match your search</div>
      </div>
    </div>
  </div>

  <!-- Add/Edit Form -->
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title"><?= $edit_cat ? 'Edit Category' : 'Add New Category' ?></div></div>
    <div class="admin-card-body">
      <form method="POST" action="categories.php" accept-charset="UTF-8">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="edit_id" value="<?= $edit_cat['id']??0 ?>">

        <!-- Name -->
        <div class="form-group">
          <label class="form-label">Name *</label>
          <input type="text" name="name" id="catName" class="form-input"
                 required placeholder="e.g. Technology"
                 value="<?= htmlspecialchars($edit_cat['name']??'') ?>"
                 maxlength="30" />
          <div style="display:flex;justify-content:space-between;margin-top:5px">
            <span style="font-size:0.75rem;color:var(--ink-muted)">Max 30 characters</span>
            <span id="catNameCounter" style="font-size:0.75rem;color:var(--ink-muted)">
              <span id="catNameCount">0</span>/30
            </span>
          </div>
        </div>

        <!-- Slug -->
        <div class="form-group">
          <label class="form-label">Slug</label>
          <input type="text" name="slug" id="catSlug" class="form-input"
                 placeholder="auto-generated"
                 value="<?= htmlspecialchars($edit_cat['slug']??'') ?>"
                 maxlength="30" />
          <div style="display:flex;justify-content:flex-end;margin-top:5px">
            <span id="catSlugCounter" style="font-size:0.75rem;color:var(--ink-muted)">
              <span id="catSlugCount">0</span>/30
            </span>
          </div>
        </div>

        <!-- Description -->
        <div class="form-group">
          <label class="form-label">Description</label>
          <textarea name="description" id="catDesc" class="form-textarea"
                    rows="3" placeholder="Short category description..."
                    maxlength="100"><?= htmlspecialchars($edit_cat['description']??'') ?></textarea>
          <div style="display:flex;justify-content:space-between;margin-top:5px">
            <span style="font-size:0.75rem;color:var(--ink-muted)">Max 100 characters</span>
            <span id="catDescCounter" style="font-size:0.75rem;color:var(--ink-muted)">
              <span id="catDescCount">0</span>/100
            </span>
          </div>
        </div>

        <!-- Category Icon -->
        <div class="form-group">
          <label class="form-label">Category Icon</label>
          <div style="margin-bottom:10px">
            <div class="icon-card">
              <div class="icon-preview">
                <span id="iconPreview"><?= $edit_cat['icon']??'📁' ?></span>
              </div>
              <div class="icon-content">
                <label class="icon-title">Custom Icon</label>
                <input type="text" name="icon" id="iconInput" class="form-input icon-input"
                       value="<?= $edit_cat['icon']??'📁' ?>"
                       placeholder="Type or paste emoji" />
                <div class="icon-hint">Paste from keyboard, WhatsApp, or choose below</div>
                <div class="icon-warning">⚠ Only one emoji or character allowed</div>
              </div>
            </div>
            <!-- Category tabs -->
            <div id="emojiTabBar" style="display:flex;gap:4px;flex-wrap:wrap;margin-bottom:8px;margin-top:10px">
              <?php
              $emoji_tabs = [
                'recent'  => ['⏱️','Recent'],
                'general' => ['📁','General'],
                'writing' => ['✍️','Writing'],
                'tech'    => ['💻','Tech'],
                'business'=> ['💼','Business'],
                'food'    => ['🍕','Food'],
                'travel'  => ['✈️','Travel'],
                'health'  => ['💪','Health'],
                'nature'  => ['🌿','Nature'],
                'art'     => ['🎨','Art & Media'],
                'people'  => ['😀','People'],
                'symbols' => ['⭐','Symbols'],
              ];
              foreach($emoji_tabs as $tid => [$ticon,$tlabel]): ?>
              <button type="button" class="emoji-tab-btn" data-tab="<?= $tid ?>"
                style="font-size:0.78rem;font-weight:600;padding:5px 10px;border-radius:100px;border:1.5px solid var(--border);background:var(--white);color:var(--ink-muted);cursor:pointer;transition:all .15s;white-space:nowrap"
              ><?= $ticon ?> <?= $tlabel ?></button>
              <?php endforeach; ?>
            </div>
            <!-- Emoji grid -->
            <div id="iconGrid" style="display:flex;flex-wrap:wrap;gap:5px;background:var(--cream);padding:10px;border-radius:10px;border:1.5px solid var(--border);min-height:120px;max-height:260px;overflow-y:auto;scrollbar-width:thin;scrollbar-color:var(--pistachio-dark) var(--cream)">
              <?php
              $emoji_sets = [
                'general' => ['📁','📂','📝','📖','📰','🗞️','📚','📜','🗂️','🗃️','📋','📌','📍','🔖','🏷️','📎','🖇️','📏','📐','✂️','🗑️','🔒','🔓','🔑','🗝️','🔨','⚙️','🔧','🔩','🗜️','⚗️','🔮'],
                'writing'  => ['✏️','🖊️','🖋️','📝','📒','📓','📔','📕','📗','📘','📙','📚','📖','📰','🗞️','📜','📄','📃','📑','🗒️','🗓️','📆','📅','🗃️','🗂️','📊','📈','📉','🗺️','🌐'],
                'tech'     => ['💻','🖥️','🖨️','⌨️','🖱️','💾','💿','📀','📱','☎️','📞','📟','📠','📡','🔌','🔋','🔦','🕹️','🎮','👾','🤖','🧬','🔬','🔭','📡','🛰️','🚀','💡','🔭'],
                'business' => ['💼','📊','📈','📉','💰','💵','💴','💶','💷','💸','💳','🏦','🏢','🏗️','🏭','🤝','📣','📢','🎯','📌','✅','❌','⚡','🔑','🗝️','📋','📅','⏰','⌚','🎓'],
                'food'     => ['🍕','🍔','🍟','🌭','🌮','🌯','🥙','🥗','🥘','🍲','🍜','🍝','🍛','🍣','🍱','🍤','🍗','🍖','🥩','🥚','🍳','🧀','🥞','🧆','🥓','🥦','🥕','🌽','🍅','🥑','🍇','🍓'],
                'travel'   => ['✈️','🚀','🛸','🚁','⛵','🚢','🛳️','🚂','🚃','🚄','🚅','🚇','🚌','🚍','🚎','🚐','🚑','🚒','🚓','🚕','🚗','🚙','🚜','🏎️','🏍️','🛵','🚲','🛴','🛺','🏖️','🏝️','🏔️'],
                'health'   => ['💪','🧘','🏃','🚴','🏋️','⚽','🏀','🏈','⚾','🎾','🏐','🏉','🎱','🏓','🏸','🥊','🥋','⛷️','🏄','🧗','🚵','🤸','🧬','🔬','💊','💉','🏥','🩺','🩹','🧪','🧫','🧠'],
                'nature'   => ['🌿','🌱','🌲','🌳','🌴','🌵','🎋','🎍','🍀','🌾','🌺','🌸','🌹','🌷','💐','🍁','🍂','🍃','🍄','🌰','🐚','🪸','🪨','🌊','💧','🔥','🌪️','🌈','☀️','🌙','⭐','❄️'],
                'art'      => ['🎨','🖌️','🖼️','🎭','🎬','🎥','📷','📸','📹','🎞️','🎤','🎧','🎸','🎹','🎺','🥁','🎻','🎵','🎶','🎼','🎤','🎙️','📻','📺','📡','🎡','🎢','🎪','🎠','🎯','🎮','🕹️'],
                'people'   => ['😀','😃','😄','😁','😆','🥹','😊','😇','🙂','🤩','😍','🥰','😘','😎','🧐','🤓','🥸','🤔','😑','😐','🫥','🙃','🤗','🫡','🤭','🫢','🤫','😶','😏','😒','🙄','😬'],
                'symbols'  => ['⭐','🌟','✨','💫','⚡','🔥','💥','❄️','🌊','💧','🎯','✅','❌','⚠️','🚫','💯','🆕','🆓','🔴','🟠','🟡','🟢','🔵','🟣','⚫','⚪','🔶','🔷','🔸','🔹','🔺','🔻'],
              ];
              foreach($emoji_sets['general'] as $em): ?>
              <button type="button" class="emoji-btn" data-emoji="<?= htmlspecialchars($em) ?>"
                style="font-size:1.5rem;background:var(--white);border:1.5px solid transparent;border-radius:8px;padding:5px;cursor:pointer;transition:all 0.15s;line-height:1;min-width:38px;text-align:center"
                onmouseover="this.style.borderColor='var(--pistachio-dark)';this.style.background='var(--pistachio-pale)'"
                onmouseout="this.style.borderColor=this.classList.contains('emoji-selected')?'var(--pistachio-dark)':'transparent';this.style.background=this.classList.contains('emoji-selected')?'var(--pistachio-pale)':'var(--white)'"
              ><?= $em ?></button>
              <?php endforeach; ?>
            </div>
            <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:6px;text-align:center">💡 Tip: You can also paste any emoji directly into the input above.</div>
          </div>
        </div>

        <!-- Color -->
        <div class="form-group">
          <label class="form-label">Accent Color</label>
          <div style="display:flex;gap:10px;align-items:center">
            <input type="color" name="color" value="<?= $edit_cat['color']??'#87AE73' ?>"
                   style="width:48px;height:40px;border:1.5px solid var(--border-dark);border-radius:8px;cursor:pointer;padding:2px" />
            <span style="font-size:0.85rem;color:var(--ink-muted)">Category accent color</span>
          </div>
        </div>

        <div style="display:flex;gap:10px">
          <button type="submit" class="btn btn-primary"><?= $edit_cat ? 'Update Category' : 'Add Category' ?></button>
          <?php if($edit_cat): ?><a href="categories.php" class="btn btn-ghost">Cancel</a><?php endif; ?>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
(function () {
  'use strict';

  /* ══════════════════════════════════════════════════════════════
     CHARACTER COUNTERS
     Two bugs fixed from the old code:
     1. Duplicate `var desc` declaration caused a JS syntax error
        that silently prevented ALL counter listeners from running.
     2. No initialisation on page load — counters only updated on
        `input` events so edit-mode pre-filled values showed "0".
     Fix: single clean block + initCounters() called immediately.
  ══════════════════════════════════════════════════════════════ */

  var NAME_MAX = 30, SLUG_MAX = 30, DESC_MAX = 100;

  var elName        = document.getElementById('catName');
  var elSlug        = document.getElementById('catSlug');
  var elDesc        = document.getElementById('catDesc');
  var elNameCount   = document.getElementById('catNameCount');
  var elSlugCount   = document.getElementById('catSlugCount');
  var elDescCount   = document.getElementById('catDescCount');
  var elNameCounter = document.getElementById('catNameCounter');
  var elSlugCounter = document.getElementById('catSlugCounter');
  var elDescCounter = document.getElementById('catDescCounter');

  /* Colour: amber at 75 %, red at 90 % of limit */
  function counterColor(len, max) {
    if (len >= Math.floor(max * 0.90)) return '#dc2626';
    if (len >= Math.floor(max * 0.75)) return '#d97706';
    return 'var(--ink-muted)';
  }

  function updateCounter(countEl, counterEl, len, max) {
    if (countEl)   countEl.textContent   = len;
    if (counterEl) counterEl.style.color = counterColor(len, max);
  }

  /* ── Initialise from current field values on page load ── */
  function initCounters() {
    if (elName) updateCounter(elNameCount, elNameCounter, elName.value.length, NAME_MAX);
    if (elSlug) updateCounter(elSlugCount, elSlugCounter, elSlug.value.length, SLUG_MAX);
    if (elDesc) updateCounter(elDescCount, elDescCounter, elDesc.value.length, DESC_MAX);
  }

  var slugManual = !!(elSlug && elSlug.value.length > 0);

  /* ── Name input ── */
  if (elName) {
    elName.addEventListener('input', function () {
      if (this.value.length > NAME_MAX) this.value = this.value.slice(0, NAME_MAX);
      updateCounter(elNameCount, elNameCounter, this.value.length, NAME_MAX);
      if (!slugManual && elSlug) {
        elSlug.value = this.value.toLowerCase()
          .replace(/[^a-z0-9\s]/g, '').trim().replace(/\s+/g, '-');
        updateCounter(elSlugCount, elSlugCounter, elSlug.value.length, SLUG_MAX);
      }
    });
  }

  /* ── Slug input ── */
  if (elSlug) {
    elSlug.addEventListener('input', function () {
      slugManual = true;
      if (this.value.length > SLUG_MAX) this.value = this.value.slice(0, SLUG_MAX);
      updateCounter(elSlugCount, elSlugCounter, this.value.length, SLUG_MAX);
    });
  }

  /* ── Description input ── */
  if (elDesc) {
    elDesc.addEventListener('input', function () {
      this.value = this.value.replace(/^\s+/, '').replace(/\s+/g, ' ');
      if (this.value.length > DESC_MAX) this.value = this.value.slice(0, DESC_MAX);
      updateCounter(elDescCount, elDescCounter, this.value.length, DESC_MAX);
    });
  }

  /* Run init — script is at bottom of body so DOM is ready */
  initCounters();

  /* ══════════════════════════════════════════════════════════════
     EMOJI PICKER
  ══════════════════════════════════════════════════════════════ */
  var _emojiSets    = <?php echo json_encode($emoji_sets); ?>;
  var _recentEmojis = JSON.parse(localStorage.getItem('cat_recent_emojis') || '[]');
  _emojiSets['recent'] = _recentEmojis.length ? _recentEmojis : ['📁'];

  function renderEmojiTab(tab) {
    var grid    = document.getElementById('iconGrid');
    var current = document.getElementById('iconInput').value;
    var emojis  = _emojiSets[tab] || [];
    grid.innerHTML = emojis.map(function (em) {
      var sel = em === current;
      return '<button type="button" class="emoji-btn' + (sel ? ' emoji-selected' : '') + '" data-emoji="' + em.replace(/"/g, '&quot;') + '"'
        + ' style="font-size:1.5rem;background:' + (sel ? 'var(--pistachio-pale)' : 'var(--white)') + ';border:1.5px solid ' + (sel ? 'var(--pistachio-dark)' : 'transparent') + ';border-radius:8px;padding:5px;cursor:pointer;transition:all .15s;line-height:1;min-width:38px;text-align:center"'
        + ' onmouseover="this.style.borderColor=\'var(--pistachio-dark)\';this.style.background=\'var(--pistachio-pale)\'"'
        + ' onmouseout="this.style.borderColor=this.classList.contains(\'emoji-selected\')?\'var(--pistachio-dark)\':\'transparent\';this.style.background=this.classList.contains(\'emoji-selected\')?\'var(--pistachio-pale)\':\'var(--white)\'">'
        + em + '</button>';
    }).join('');
    attachEmojiHandlers();
    document.querySelectorAll('.emoji-tab-btn').forEach(function (b) {
      var active = b.dataset.tab === tab;
      b.classList.toggle('etab-active', active);
      b.style.background  = active ? 'var(--pistachio-dark)' : 'var(--white)';
      b.style.color       = active ? '#fff' : 'var(--ink-muted)';
      b.style.borderColor = active ? 'var(--pistachio-dark)' : 'var(--border)';
    });
  }

  function attachEmojiHandlers() {
    document.querySelectorAll('.emoji-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var em = btn.dataset.emoji || btn.textContent.trim();
        document.getElementById('iconInput').value = em;
        document.getElementById('iconPreview').textContent = em;
        _recentEmojis = [em].concat(_recentEmojis.filter(function (e) { return e !== em; })).slice(0, 20);
        _emojiSets['recent'] = _recentEmojis;
        localStorage.setItem('cat_recent_emojis', JSON.stringify(_recentEmojis));
        document.querySelectorAll('.emoji-btn').forEach(function (b) {
          b.classList.remove('emoji-selected');
          b.style.background = 'var(--white)'; b.style.borderColor = 'transparent';
        });
        btn.classList.add('emoji-selected');
        btn.style.background = 'var(--pistachio-pale)';
        btn.style.borderColor = 'var(--pistachio-dark)';
      });
    });
  }

  document.querySelectorAll('.emoji-tab-btn').forEach(function (btn) {
    btn.addEventListener('click', function () { renderEmojiTab(btn.dataset.tab); });
  });

  var iconInput = document.getElementById('iconInput');
  if (iconInput) {
    iconInput.addEventListener('keydown', function (e) {
      var allowed = ['Backspace','Delete','ArrowLeft','ArrowRight','Tab'];
      if (allowed.includes(e.key)) return;
      if (Array.from(this.value).length >= 1 && this.selectionStart === this.selectionEnd) e.preventDefault();
    });
    iconInput.addEventListener('input', function () {
      var chars = Array.from(this.value.trim());
      this.value = chars[0] || '📁';
      document.getElementById('iconPreview').textContent = this.value;
    });
    iconInput.addEventListener('paste', function () {
      setTimeout(function () {
        var chars = Array.from(iconInput.value.trim());
        iconInput.value = chars[0] || '📁';
        document.getElementById('iconPreview').textContent = iconInput.value;
      }, 50);
    });
  }

  /* Highlight current icon in grid on load + activate general tab */
  var initIcon = iconInput ? iconInput.value : '';
  document.querySelectorAll('.emoji-btn').forEach(function (b) {
    if ((b.dataset.emoji || b.textContent.trim()) === initIcon) {
      b.classList.add('emoji-selected');
      b.style.background = 'var(--pistachio-pale)'; b.style.borderColor = 'var(--pistachio-dark)';
    }
  });
  document.querySelectorAll('.emoji-tab-btn').forEach(function (b) {
    if (b.dataset.tab === 'general') {
      b.classList.add('etab-active');
      b.style.background = 'var(--pistachio-dark)'; b.style.color = '#fff'; b.style.borderColor = 'var(--pistachio-dark)';
    }
  });
  attachEmojiHandlers();

  /* Sanitise icon on submit */
  var form = document.querySelector('form');
  if (form && iconInput) {
    form.addEventListener('submit', function () {
      var chars = Array.from(iconInput.value.trim());
      iconInput.value = chars[0] || '📁';
    });
  }

  /* ══════════════════════════════════════════════════════════════
     LIVE CATEGORY SEARCH
  ══════════════════════════════════════════════════════════════ */
  var searchInput = document.getElementById('catSearch');
  var tbody       = document.getElementById('catTableBody');
  var noRes       = document.getElementById('catNoResults');
  var countEl     = document.getElementById('catSearchCount');
  if (searchInput && tbody) {
    searchInput.addEventListener('input', function () {
      var q = searchInput.value.trim().toLowerCase();
      var rows = tbody.querySelectorAll('tr[data-category]');
      var visible = 0;
      rows.forEach(function (row) {
        var match = !q || (row.getAttribute('data-category') || '').indexOf(q) !== -1;
        row.style.display = match ? '' : 'none';
        if (match) visible++;
      });
      countEl.textContent = q ? (visible + ' categor' + (visible !== 1 ? 'ies' : 'y') + ' found') : '';
      noRes.style.display = (q && visible === 0) ? 'block' : 'none';
    });
    searchInput.focus();
  }

})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>