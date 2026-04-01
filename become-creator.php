<?php
require_once __DIR__ . '/config/database.php';

if (!isLoggedIn()) {
    redirect(SITE_URL . '/login.php?redirect=become-creator.php');
}

$uid  = (int)$_SESSION['user_id'];
$user = $conn->query("SELECT * FROM users WHERE id=$uid")->fetch_assoc();

// Already an author/editor/admin
if (in_array($user['role'], ['author','editor','admin'])) {
    redirect(SITE_URL . '/profile.php');
}

// Ensure applications table exists
$conn->query("CREATE TABLE IF NOT EXISTS creator_applications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    tagline VARCHAR(200),
    topics TEXT,
    why_create TEXT NOT NULL,
    writing_sample TEXT,
    social_instagram VARCHAR(120),
    social_twitter VARCHAR(120),
    social_website VARCHAR(255),
    status ENUM('pending','approved','rejected') DEFAULT 'pending',
    admin_note TEXT,
    applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME,
    UNIQUE KEY unique_user (user_id)
)");

$existing = $conn->query("SELECT *, applied_at AS applied_at_local FROM creator_applications WHERE user_id=$uid")->fetch_assoc();
if ($existing) {
    foreach (['display_name','tagline','topics','why_create','writing_sample'] as $f) {
        if (isset($existing[$f])) $existing[$f] = html_entity_decode($existing[$f], ENT_QUOTES|ENT_HTML5, 'UTF-8');
    }
}

// Auto-clear rejected applications — user can always reapply
if ($existing && $existing['status'] === 'rejected') {
    $conn->query("DELETE FROM creator_applications WHERE user_id=$uid");
    $existing = null;
}

$error = ''; $success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$existing) {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) { $error = 'Security token mismatch.'; }
    else {
        $display_name   = sanitize($conn, trim($_POST['display_name'] ?? ''));
        $tagline        = sanitize($conn, trim($_POST['tagline'] ?? ''));
        $topics         = sanitize($conn, trim($_POST['topics'] ?? ''));
        $why_create     = sanitize($conn, trim($_POST['why_create'] ?? ''));
        $writing_sample = sanitize($conn, trim($_POST['writing_sample'] ?? ''));
        $social_ig      = sanitize($conn, trim($_POST['social_instagram'] ?? ''));
        $social_tw      = sanitize($conn, trim($_POST['social_twitter'] ?? ''));
        $social_web     = sanitize($conn, trim($_POST['social_website'] ?? ''));

        if (!$display_name) $error = 'Display name is required.';
        elseif (strlen($why_create) < 30) $error = 'Please write at least 30 characters explaining why you want to create.';
        else {
            $conn->query("INSERT INTO creator_applications
                (user_id, display_name, tagline, topics, why_create, writing_sample, social_instagram, social_twitter, social_website, applied_at)
                VALUES ($uid, '$display_name', '$tagline', '$topics', '$why_create', '$writing_sample', '$social_ig', '$social_tw', '$social_web', NOW())");
            $existing = $conn->query("SELECT *, applied_at AS applied_at_local FROM creator_applications WHERE user_id=$uid")->fetch_assoc();
if ($existing) {
    foreach (['display_name','tagline','topics','why_create','writing_sample'] as $f) {
        if (isset($existing[$f])) $existing[$f] = html_entity_decode($existing[$f], ENT_QUOTES|ENT_HTML5, 'UTF-8');
    }
}
            // admin_notif_fetch.php already surfaces this from creator_applications directly — no extra DB notification needed
        }
    }
}

$extra_head = '<style>
.creator-hero { background:linear-gradient(135deg,#1a2e1a 0%,#2d4a2d 50%,#1a2e1a 100%); color:#fff; padding:80px 0 60px; text-align:center; position:relative; overflow:hidden; }
.creator-hero::before { content:""; position:absolute; inset:0; background:radial-gradient(ellipse at 70% 50%,rgba(106,153,85,0.3) 0%,transparent 60%); }
.creator-hero-inner { position:relative; z-index:1; }
.creator-hero h1 { font-size:clamp(2rem,5vw,3.5rem); margin-bottom:16px; }
.creator-hero p  { font-size:1.1rem; opacity:0.85; max-width:560px; margin:0 auto 32px; }
.creator-badge { display:inline-flex; align-items:center; gap:8px; background:rgba(106,153,85,0.25); border:1px solid rgba(106,153,85,0.5); color:#a8d5a2; padding:6px 16px; border-radius:100px; font-size:0.82rem; margin-bottom:24px; letter-spacing:0.06em; text-transform:uppercase; font-weight:600; }
.perks-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:20px; margin:40px 0; }
.perk-card { background:var(--white); border:1px solid var(--border); border-radius:16px; padding:28px 24px; text-align:center; transition:transform .2s,box-shadow .2s; }
.perk-card:hover { transform:translateY(-3px); box-shadow:0 8px 30px rgba(0,0,0,0.08); }
.perk-icon  { font-size:2rem; margin-bottom:12px; }
.perk-title { font-weight:700; font-size:1rem; margin-bottom:6px; color:var(--ink); }
.perk-desc  { font-size:0.85rem; color:var(--ink-muted); line-height:1.5; }
.status-card { max-width:560px; margin:60px auto; padding:48px 40px; background:var(--white); border-radius:20px; border:1px solid var(--border); text-align:center; }
.status-icon { font-size:3.5rem; margin-bottom:16px; }
.app-form { max-width:680px; margin:0 auto; }
.app-section-title { font-size:0.72rem; letter-spacing:0.1em; text-transform:uppercase; color:var(--pistachio-dark); font-weight:700; margin:32px 0 16px; padding-bottom:8px; border-bottom:1px solid var(--border); }
.step-dots { display:flex; justify-content:center; gap:8px; margin-bottom:32px; }
.step-dot  { width:8px; height:8px; border-radius:50%; background:var(--pistachio-light); transition:all .3s; }
.step-dot.active { background:var(--pistachio); width:24px; border-radius:4px; }
.topics-pills { display:flex; flex-wrap:wrap; gap:8px; margin-top:10px; }
.topic-pill { padding:5px 14px; border-radius:100px; border:1.5px solid var(--border); font-size:0.82rem; cursor:pointer; transition:all .2s; background:var(--white); user-select:none; }
.topic-pill.selected { background:var(--pistachio-pale); border-color:var(--pistachio); color:var(--pistachio-dark); font-weight:600; }
.char-counter { font-size:0.75rem; color:var(--ink-faint); text-align:right; margin-top:4px; }
.char-counter.warn { color:#e74c3c; }
</style>';
require_once __DIR__ . '/includes/header.php';
?>


<!-- HERO -->
<div class="creator-hero">
  <div class="container creator-hero-inner">
    <div class="creator-badge">✦ Creator Programme</div>
    <h1>Turn Your Ideas Into Impact</h1>
    <p>Join our creator community. Share your expertise, grow your audience, and build your personal brand.</p>
    <?php if (!$existing): ?>
    <a href="#apply" class="btn btn-primary" style="font-size:1rem;padding:14px 32px">
      ✦ Apply to Become a Creator
    </a>
    <?php endif; ?>
  </div>
</div>

<section class="section">
<div class="container">

<?php if ($existing): ?>
  <!-- ── APPLICATION STATUS ──────────────────────────────────── -->
  <div class="status-card">
    <?php if ($existing['status'] === 'pending'): ?>
      <div class="status-icon">⏳</div>
      <h2 style="margin-bottom:10px">Application Under Review</h2>
      <p style="color:var(--ink-muted);margin-bottom:24px">
        We're reviewing your application. This usually takes 1–2 business days. We'll update your role once reviewed.
      </p>
      <div style="background:var(--cream);border-radius:12px;padding:16px 20px;text-align:left;font-size:0.88rem">
        <strong>Submitted name:</strong> <?= htmlspecialchars($existing['display_name']) ?><br>
        <strong>Applied:</strong> <?= date('M j, Y \a\t g:i A', strtotime($existing['applied_at_local'])) ?>
      </div>
      <div style="margin-top:20px;display:flex;gap:12px;justify-content:center">
        <span style="background:#fff8e1;color:#f57f17;padding:6px 16px;border-radius:100px;font-size:0.82rem;font-weight:600">⏳ Pending Review</span>
      </div>

    <?php elseif ($existing['status'] === 'approved'): ?>
      <div class="status-icon">🎉</div>
      <h2 style="margin-bottom:10px;color:var(--pistachio-dark)">Welcome to the Creator Team!</h2>
      <p style="color:var(--ink-muted);margin-bottom:24px">
        Your application was approved. You now have full author access to publish posts and build your audience.
      </p>
      <a href="<?= SITE_URL ?>/admin/create-post.php" class="btn btn-primary" style="margin-right:10px">✦ Write Your First Post</a>
      <a href="<?= SITE_URL ?>/admin/" class="btn btn-ghost">Go to Dashboard →</a>

    <?php elseif ($existing['status'] === 'rejected'): ?>
      <div class="status-icon">😔</div>
      <h2 style="margin-bottom:10px">Application Not Approved</h2>
      <p style="color:var(--ink-muted);margin-bottom:16px">
        Unfortunately your application wasn't approved this time.
      </p>
      <?php if ($existing['admin_note']): ?>
      <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:12px;padding:16px 20px;text-align:left;font-size:0.88rem;color:#991b1b;margin-bottom:20px">
        <strong>Feedback:</strong> <?= htmlspecialchars($existing['admin_note']) ?>
      </div>
      <?php endif; ?>
      <p style="font-size:0.88rem;color:var(--ink-muted)">You may reapply after improving your profile and bio. <a href="<?= SITE_URL ?>/profile.php" style="color:var(--pistachio-dark)">Update your profile →</a></p>
    <?php endif; ?>
  </div>

<?php else: ?>

  <!-- ── PERKS ──────────────────────────────────────────────── -->
  <div class="perks-grid">
    <div class="perk-card">
      <div class="perk-icon">✍️</div>
      <div class="perk-title">Publish Articles</div>
      <div class="perk-desc">Write and publish posts to a growing audience of readers across all topics.</div>
    </div>
    <div class="perk-card">
      <div class="perk-icon">📊</div>
      <div class="perk-title">Track Analytics</div>
      <div class="perk-desc">See views, likes, and engagement metrics for every post you write.</div>
    </div>
    <div class="perk-card">
      <div class="perk-icon">💬</div>
      <div class="perk-title">Manage Comments</div>
      <div class="perk-desc">Moderate and respond to comments on your posts directly.</div>
    </div>
    <div class="perk-card">
      <div class="perk-icon">🏷️</div>
      <div class="perk-title">Author Profile</div>
      <div class="perk-desc">Get a verified Author badge and your own public profile page.</div>
    </div>
  </div>

  <?php if ($error): ?>
  <div class="alert alert-error" style="max-width:680px;margin:0 auto 24px"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>

  <!-- ── APPLICATION FORM ───────────────────────────────────── -->
  <div id="apply" class="app-form">
    <div style="text-align:center;margin-bottom:36px">
      <h2 style="font-size:1.8rem;margin-bottom:8px">Creator Application</h2>
      <p style="color:var(--ink-muted)">Tell us about yourself and why you want to create on BlogSite.</p>
    </div>

    <form method="POST">
      <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">

      <!-- IDENTITY -->
      <div class="app-section-title">✦ Your Creator Identity</div>
      <div class="form-group">
        <label class="form-label">Creator Name *</label>
        <input type="text" name="display_name" class="form-input" placeholder="How should readers know you?"
          value="<?= htmlspecialchars($user['name']) ?>" required maxlength="120" />
        <div style="font-size:0.8rem;color:var(--ink-muted);margin-top:4px">This will appear on all your posts.</div>
      </div>
      <div class="form-group">
        <label class="form-label">Tagline</label>
        <input type="text" name="tagline" class="form-input" placeholder="e.g. &quot;Tech writer & startup enthusiast&quot;"
          maxlength="200" />
        <div style="font-size:0.8rem;color:var(--ink-muted);margin-top:4px">A short line that sums up what you do.</div>
      </div>

      <!-- TOPICS -->
      <div class="app-section-title">📌 Topics You'll Cover</div>
      <input type="hidden" name="topics" id="topicsInput" />
      <div class="topics-pills" id="topicsPills">
        <?php
        $all_topics = ['Technology','Business','Design','Marketing','Health','Finance','Education','Travel','Food','Lifestyle','Science','Entertainment'];
        foreach($all_topics as $t): ?>
        <span class="topic-pill" data-topic="<?= $t ?>"><?= $t ?></span>
        <?php endforeach; ?>
      </div>
      <div style="font-size:0.8rem;color:var(--ink-muted);margin-top:10px">Select all that apply.</div>

      <!-- WHY -->
      <div class="app-section-title">💡 Your Story</div>
      <div class="form-group">
        <label class="form-label">Why do you want to become a creator? *</label>
        <textarea name="why_create" id="whyCreate" class="form-textarea" rows="5"
          placeholder="Tell us your story. What drives you to share your knowledge? What unique perspective do you bring? (min. 30 characters)"
          required minlength="30" maxlength="1000"></textarea>
        <div class="char-counter"><span id="whyCount">0</span>/1000</div>
      </div>
      <div class="form-group">
        <label class="form-label">Writing Sample <span style="color:var(--ink-faint);font-weight:400">(optional but recommended)</span></label>
        <textarea name="writing_sample" id="writingSample" class="form-textarea" rows="4"
          placeholder="Share a short piece you've written — a paragraph, intro to an article, or any sample that shows your style."
          maxlength="2000"></textarea>
        <div class="char-counter"><span id="sampleCount">0</span>/2000</div>
      </div>

      <!-- SOCIAL -->
      <div class="app-section-title">🔗 Social Presence <span style="font-size:0.75rem;color:var(--ink-faint);text-transform:none;letter-spacing:0">(optional)</span></div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
        <div class="form-group">
          <label class="form-label"><i class="fa-brands fa-instagram" style="color:#e1306c"></i> Instagram</label>
          <div style="display:flex;align-items:center;border:1.5px solid var(--border-dark);border-radius:8px;overflow:hidden">
            <span style="padding:10px 12px;background:var(--cream);color:var(--ink-muted);font-size:0.85rem;border-right:1px solid var(--border)">@</span>
            <input type="text" name="social_instagram" class="form-input" style="border:none;border-radius:0" placeholder="username" />
          </div>
        </div>
        <div class="form-group">
          <label class="form-label"><i class="fa-brands fa-x-twitter"></i> X / Twitter</label>
          <div style="display:flex;align-items:center;border:1.5px solid var(--border-dark);border-radius:8px;overflow:hidden">
            <span style="padding:10px 12px;background:var(--cream);color:var(--ink-muted);font-size:0.85rem;border-right:1px solid var(--border)">@</span>
            <input type="text" name="social_twitter" class="form-input" style="border:none;border-radius:0" placeholder="username" />
          </div>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label"><i class="fa-solid fa-globe"></i> Personal Website</label>
        <input type="url" name="social_website" class="form-input" placeholder="https://yoursite.com" />
      </div>

      <div style="border-top:1px solid var(--border);padding-top:28px;margin-top:8px">
        <button type="submit" class="btn btn-primary" style="width:100%;padding:16px;font-size:1rem">
          ✦ Submit Application
        </button>
        <p style="text-align:center;font-size:0.8rem;color:var(--ink-faint);margin-top:12px">
          Applications are reviewed within 1–2 business days. You'll be notified via your account.
        </p>
      </div>
    </form>
  </div>

<?php endif; ?>
</div>
</section>

<script>
// Topic pills toggle
const topicPills = document.querySelectorAll('.topic-pill');
const topicsInput = document.getElementById('topicsInput');
const selected = new Set();
topicPills.forEach(pill => {
  pill.addEventListener('click', () => {
    const t = pill.dataset.topic;
    if (selected.has(t)) { selected.delete(t); pill.classList.remove('selected'); }
    else { selected.add(t); pill.classList.add('selected'); }
    topicsInput.value = [...selected].join(',');
  });
});

// Char counters
function bindCounter(textareaId, countId) {
  const ta = document.getElementById(textareaId);
  const ct = document.getElementById(countId);
  if (!ta || !ct) return;
  ta.addEventListener('input', () => {
    const n = ta.value.length;
    ct.textContent = n;
    ct.parentElement.classList.toggle('warn', n >= parseInt(ta.maxLength) * 0.9);
  });
}
bindCounter('whyCreate', 'whyCount');
bindCounter('writingSample', 'sampleCount');
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>