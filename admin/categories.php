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
    // Set posts in this category to NULL category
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
        $color = $conn->real_escape_string(trim($_POST['color']??'#87AE73'));
        // Icon: get raw POST value, ensure it's valid UTF-8, escape for SQL
        $raw_icon = trim($_POST['icon']??'');
        if (empty($raw_icon)) $raw_icon = '📁';
        // Force utf8mb4 encoding so emoji survives the round-trip
        $raw_icon = mb_convert_encoding($raw_icon, 'UTF-8', 'UTF-8');
        $icon  = $conn->real_escape_string($raw_icon);
        $eid   = (int)($_POST['edit_id']??0);
        if(!$name) { $error='Category name is required.'; }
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


// ── Clean up any HTML-encoded data saved by old sanitize() function ──────────
$cats_check = $conn->query("SELECT id, name, slug, description, icon FROM categories");
if ($cats_check) {
    while ($cc = $cats_check->fetch_assoc()) {
        $needs_fix = false;
        $fix = [];
        foreach (['name','slug','description','icon'] as $field) {
            $decoded = html_entity_decode($cc[$field] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded !== $cc[$field]) {
                $fix[$field] = $conn->real_escape_string($decoded);
                $needs_fix = true;
            }
        }
        if ($needs_fix) {
            $sets = implode(',', array_map(fn($k,$v) => "$k='$v'", array_keys($fix), $fix));
            $conn->query("UPDATE categories SET $sets WHERE id={$cc['id']}");
        }
    }
}

// ── Load edit category AFTER cleanup so we get fresh decoded data ──────────
if(isset($_GET['edit'])) {
    $edit_cat = $conn->query("SELECT * FROM categories WHERE id=".(int)$_GET['edit'])->fetch_assoc();
    if ($edit_cat) {
        foreach (['name','description'] as $f) {
            if (isset($edit_cat[$f])) $edit_cat[$f] = html_entity_decode($edit_cat[$f], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
}

// ── Safe to output HTML now ──────────────────────────────────────────────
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
    <div style="overflow-x:auto">
      <table class="admin-table">
        <thead><tr><th>Name</th><th>Slug</th><th>Description</th><th>Posts</th><th>Icon</th><th>Color</th><th>Actions</th></tr></thead>
        <tbody>
          <?php while($cat = $categories->fetch_assoc()): ?>
          <tr>
            <td style="font-weight:600"><?= htmlspecialchars($cat['name']) ?></td>
            <td><code style="font-size:0.82rem;background:var(--cream);padding:2px 8px;border-radius:4px"><?= $cat['slug'] ?></code></td>
            <td style="max-width:200px;font-size:0.85rem;color:var(--ink-muted)"><?= htmlspecialchars(substr($cat['description']??'',0,60)) ?></td>
            <td><span class="status-badge status-published"><?= $cat['post_count'] ?></span></td>
            <td style="font-size:1.6rem;text-align:center"><?= htmlspecialchars($cat['icon'] ?? '📁') ?></td>
            <td><span style="display:inline-block;width:24px;height:24px;border-radius:50%;background:<?= $cat['color'] ?>;border:2px solid var(--border-dark)"></span></td>
            <td>
              <div class="table-actions">
                <a href="categories.php?edit=<?= $cat['id'] ?>" class="action-btn" title="Edit" onclick="location.href=this.href;return false;"><i class="fa-solid fa-pencil"></i></a>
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
    </div>
  </div>

  <!-- Add/Edit Form -->
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title"><?= $edit_cat ? 'Edit Category' : 'Add New Category' ?></div></div>
    <div class="admin-card-body">
      <form method="POST" action="categories.php" accept-charset="UTF-8">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="edit_id" value="<?= $edit_cat['id']??0 ?>">
        <div class="form-group">
          <label class="form-label">Name *</label>
          <input type="text" name="name" class="form-input" required placeholder="e.g. Technology" value="<?= htmlspecialchars($edit_cat['name']??'') ?>" id="catName" />
        </div>
        <div class="form-group">
          <label class="form-label">Slug</label>
          <input type="text" name="slug" id="catSlug" class="form-input" placeholder="auto-generated" value="<?= htmlspecialchars($edit_cat['slug']??'') ?>" />
        </div>
        <div class="form-group">
          <label class="form-label">Description</label>
          <textarea name="description" class="form-textarea" rows="3" placeholder="Short category description..."><?= htmlspecialchars($edit_cat['description']??'') ?></textarea>
        </div>
        <div class="form-group">
          <label class="form-label">Category Icon</label>
          <div style="margin-bottom:10px">
            <!-- Preview + custom input -->
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:12px;padding:12px;background:var(--cream);border-radius:10px;border:1.5px solid var(--border)">
              <span id="iconPreview" style="font-size:2.8rem;line-height:1;min-width:48px;text-align:center"><?= $edit_cat['icon']??'📁' ?></span>
              <div style="flex:1">
                <label style="font-size:0.78rem;font-weight:600;color:var(--ink-muted);text-transform:uppercase;letter-spacing:.05em;display:block;margin-bottom:5px">Custom Emoji or Symbol</label>
                <input type="text" name="icon" id="iconInput" class="form-input"
                  value="<?= $edit_cat['icon']??'📁' ?>"
                  maxlength="8" style="font-size:1.4rem;text-align:center;width:100%"
                  placeholder="Type any emoji…" />
                <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:4px">Paste any emoji from your keyboard, WhatsApp, or type below ↓</div>
              </div>
            </div>
            <!-- Category tabs -->
            <div id="emojiTabBar" style="display:flex;gap:4px;flex-wrap:wrap;margin-bottom:8px">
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
                onmouseover="this.style.borderColor='var(--pistachio-dark)';this.style.color='var(--pistachio-dark)'"
                onmouseout="if(!this.classList.contains('etab-active')){this.style.borderColor='var(--border)';this.style.color='var(--ink-muted)'}"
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
                'food'     => ['🍕','🍔','🍟','🌭','🌮','🌯','🥙','🥗','🥘','🍲','🍜','🍝','🍛','🍣','🍱','🍤','🍗','🍖','🥩','🥚','🍳','🧀','🥞','🧆','🥓','🥦','🥕','🌽','🍅','🥑','🍇','🍓','🍑','🥝','🍎','🍊','🍋','🍌','🍉','🍒','🍫','🍰','🎂','🍮','🍭','🍬','🍦','🍧','🍨','☕','🍵','🧃','🥤','🍺','🥂','🍷'],
                'travel'   => ['✈️','🚀','🛸','🚁','⛵','🚢','🛳️','🚂','🚃','🚄','🚅','🚇','🚌','🚍','🚎','🚐','🚑','🚒','🚓','🚕','🚗','🚙','🚜','🏎️','🏍️','🛵','🚲','🛴','🛺','🏖️','🏝️','🏔️','⛰️','🗻','🌋','🏕️','🌅','🌄','🌠','🗼','🗽','🏰','🏯','🌍','🌎','🌏','🗺️','🧭','🌐'],
                'health'   => ['💪','🧘','🏃','🚴','🏋️','⚽','🏀','🏈','⚾','🎾','🏐','🏉','🎱','🏓','🏸','🥊','🥋','⛷️','🏄','🧗','🚵','🤸','🧬','🔬','💊','💉','🏥','🩺','🩹','🧪','🧫','🧠','❤️','💚','💙','🌡️'],
                'nature'   => ['🌿','🌱','🌲','🌳','🌴','🌵','🎋','🎍','🍀','🌾','🌺','🌸','🌹','🌷','💐','🍁','🍂','🍃','🍄','🌰','🐚','🪸','🪨','🌊','💧','🔥','🌪️','🌈','☀️','🌙','⭐','❄️','🌸','🦋','🐝','🐛','🦎','🐢','🦜','🦚','🦩','🦋','🌻','🌼'],
                'art'      => ['🎨','🖌️','🖼️','🎭','🎬','🎥','📷','📸','📹','🎞️','🎤','🎧','🎸','🎹','🎺','🥁','🎻','🎵','🎶','🎼','🎤','🎙️','📻','📺','📡','🎡','🎢','🎪','🎠','🎯','🎮','🕹️','🎲','🧩','♟️','🎴','🃏'],
                'people'   => ['😀','😃','😄','😁','😆','🥹','😊','😇','🙂','🤩','😍','🥰','😘','😎','🧐','🤓','🥸','🤔','😑','😐','🫥','🙃','🤗','🫡','🤭','🫢','🤫','😶','😏','😒','🙄','😬','🤥','😔','😪','🤤','😴','😷','🤒','🤕','🤢','🤮','🥴','🫠','🥵','🥶','🫨','😱','😨','😰','😩','😭','😤','😠','🤬','😈','💀','☠️','🤡','👻','👽','👾','🤖','🫶','👏','🙌','🤲','🫂'],
                'symbols'  => ['⭐','🌟','✨','💫','⚡','🔥','💥','❄️','🌊','💧','🎯','✅','❌','⚠️','🚫','💯','🆕','🆓','🔴','🟠','🟡','🟢','🔵','🟣','⚫','⚪','🔶','🔷','🔸','🔹','🔺','🔻','💠','🔘','🔲','🔳','▪️','▫️','◾','◽','◼️','◻️','⬛','⬜','🟥','🟧','🟨','🟩','🟦','🟪','⬛','♠️','♥️','♦️','♣️','♾️','🔄','🔃','⏭️','⏮️','⏫','⏬','▶️','⏸️','⏹️'],
              ];
              // Flatten to show general by default
              foreach($emoji_sets['general'] as $em): ?>
              <button type="button" class="emoji-btn" data-emoji="<?= htmlspecialchars($em) ?>"
                style="font-size:1.5rem;background:var(--white);border:1.5px solid transparent;border-radius:8px;padding:5px;cursor:pointer;transition:all 0.15s;line-height:1;min-width:38px;text-align:center"
                onmouseover="this.style.borderColor='var(--pistachio-dark)';this.style.background='var(--pistachio-pale)'"
                onmouseout="this.style.borderColor=this.classList.contains('emoji-selected')?'var(--pistachio-dark)':'transparent';this.style.background=this.classList.contains('emoji-selected')?'var(--pistachio-pale)':'var(--white)'"
              ><?= $em ?></button>
              <?php endforeach; ?>
            </div>
            <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:6px;text-align:center">💡 Tip: You can also paste any emoji directly into the input above — from your phone keyboard, WhatsApp, or anywhere.</div>
          </div>
        </div>
        <script>
        var _emojiSets = <?php echo json_encode($emoji_sets); ?>;
        var _currentTab = 'general';
        var _recentEmojis = JSON.parse(localStorage.getItem('cat_recent_emojis')||'[]');
        _emojiSets['recent'] = _recentEmojis.length ? _recentEmojis : ['📁'];

        function renderEmojiTab(tab) {
          _currentTab = tab;
          var grid = document.getElementById('iconGrid');
          var current = document.getElementById('iconInput').value;
          var emojis = _emojiSets[tab] || [];
          grid.innerHTML = emojis.map(function(em) {
            var sel = em === current;
            return '<button type="button" class="emoji-btn' + (sel?' emoji-selected':'') + '" data-emoji="' + em.replace(/"/g,'&quot;') + '"' +
              ' style="font-size:1.5rem;background:' + (sel?'var(--pistachio-pale)':'var(--white)') + ';border:1.5px solid ' + (sel?'var(--pistachio-dark)':'transparent') + ';border-radius:8px;padding:5px;cursor:pointer;transition:all .15s;line-height:1;min-width:38px;text-align:center"' +
              ' onmouseover="this.style.borderColor=\'var(--pistachio-dark)\';this.style.background=\'var(--pistachio-pale)\'"' +
              ' onmouseout="this.style.borderColor=this.classList.contains(\'emoji-selected\')?\' var(--pistachio-dark)\':\'transparent\';this.style.background=this.classList.contains(\'emoji-selected\')?\'var(--pistachio-pale)\':\'var(--white)\'">' +
              em + '</button>';
          }).join('');
          attachEmojiHandlers();
          // Update tab active state
          document.querySelectorAll('.emoji-tab-btn').forEach(function(b){
            var isActive = b.dataset.tab === tab;
            b.classList.toggle('etab-active', isActive);
            b.style.background = isActive ? 'var(--pistachio-dark)' : 'var(--white)';
            b.style.color      = isActive ? '#fff' : 'var(--ink-muted)';
            b.style.borderColor= isActive ? 'var(--pistachio-dark)' : 'var(--border)';
          });
        }

        function attachEmojiHandlers() {
          document.querySelectorAll('.emoji-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
              var em = btn.dataset.emoji || btn.textContent.trim();
              document.getElementById('iconInput').value = em;
              document.getElementById('iconPreview').textContent = em;
              // Save to recent
              _recentEmojis = [em].concat(_recentEmojis.filter(function(e){ return e!==em; })).slice(0,20);
              _emojiSets['recent'] = _recentEmojis;
              localStorage.setItem('cat_recent_emojis', JSON.stringify(_recentEmojis));
              // Highlight selected
              document.querySelectorAll('.emoji-btn').forEach(function(b){
                b.classList.remove('emoji-selected');
                b.style.background='var(--white)'; b.style.borderColor='transparent';
              });
              btn.classList.add('emoji-selected');
              btn.style.background='var(--pistachio-pale)';
              btn.style.borderColor='var(--pistachio-dark)';
            });
          });
        }

        // Tab clicks
        document.querySelectorAll('.emoji-tab-btn').forEach(function(btn){
          btn.addEventListener('click', function(){ renderEmojiTab(btn.dataset.tab); });
        });

        // Live preview on custom type/paste
        document.getElementById('iconInput').addEventListener('input', function(){
          var v = this.value.trim() || '📁';
          document.getElementById('iconPreview').textContent = v;
          // Highlight if matches a grid button
          document.querySelectorAll('.emoji-btn').forEach(function(b){
            var match = (b.dataset.emoji||b.textContent.trim()) === v;
            b.classList.toggle('emoji-selected', match);
            b.style.background = match?'var(--pistachio-pale)':'var(--white)';
            b.style.borderColor= match?'var(--pistachio-dark)':'transparent';
          });
        });

        // Init: render general tab and highlight current icon
        attachEmojiHandlers();
        var _initIcon = document.getElementById('iconInput').value;
        if (_initIcon) document.getElementById('iconPreview').textContent = _initIcon;
        // Highlight if current icon is in grid
        document.querySelectorAll('.emoji-btn').forEach(function(b){
          if ((b.dataset.emoji||b.textContent.trim()) === _initIcon) {
            b.classList.add('emoji-selected');
            b.style.background='var(--pistachio-pale)'; b.style.borderColor='var(--pistachio-dark)';
          }
        });
        // Activate general tab
        document.querySelectorAll('.emoji-tab-btn').forEach(function(b){
          if(b.dataset.tab==='general'){
            b.classList.add('etab-active');
            b.style.background='var(--pistachio-dark)'; b.style.color='#fff'; b.style.borderColor='var(--pistachio-dark)';
          }
        });
        </script>
        <div class="form-group">
          <label class="form-label">Accent Color</label>
          <div style="display:flex;gap:10px;align-items:center">
            <input type="color" name="color" value="<?= $edit_cat['color']??'#87AE73' ?>" style="width:48px;height:40px;border:1.5px solid var(--border-dark);border-radius:8px;cursor:pointer;padding:2px" />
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
const cn = document.getElementById('catName');
const cs = document.getElementById('catSlug');
let manual = cs.value.length > 0;
cn.addEventListener('input', () => { if(!manual) cs.value = cn.value.toLowerCase().replace(/[^a-z0-9\s]/g,'').trim().replace(/\s+/g,'-'); });
cs.addEventListener('input', () => { manual = true; });

// Icon picker handled inline above
</script>

<?php require_once __DIR__ . '/footer.php'; ?>