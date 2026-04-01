<?php
$admin_page = 'settings';
$admin_title = 'Site Settings';
require_once __DIR__ . '/../config/database.php';
if(!isAdmin()) { header('Location: ' . SITE_URL . '/admin/'); exit; }

// ── Danger zone GET actions — must run BEFORE any HTML output ─────────────────
if (isset($_GET['action'])) {
    if ($_GET['action'] === 'clear_subs') {
        $conn->query("DELETE FROM newsletter");
        frameRedirect('settings.php?msg=subs_cleared');
    }
}

require_once __DIR__ . '/header.php';
$success = '';
if($_SERVER['REQUEST_METHOD']==='POST') {
    if(!verifyCsrf($_POST['csrf_token']??'')) { $error='CSRF mismatch.'; }
    else {
        $section = $_POST['form_section'] ?? 'general';

        if ($section === 'smtp') {
            // SMTP — only save SMTP keys, never touch other settings
            $smtp_keys = ['smtp_host','smtp_port','smtp_user','smtp_pass','smtp_from_name','smtp_from_email','smtp_encryption'];
            foreach ($smtp_keys as $sk) {
                $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
                $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
            }
            // Checkbox: JS sends '0' when unchecked, '1' when checked — check the value not isset
            $auto = (($_POST['newsletter_auto_send'] ?? '0') === '1') ? '1' : '0';
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('newsletter_auto_send','$auto') ON DUPLICATE KEY UPDATE `value`='$auto'");
            $success = 'Email / SMTP settings saved!';

        } elseif ($section === 'sms') {
            $sms_keys = ['firebase_api_key', 'firebase_project_id', 'firebase_app_id', 'fast2sms_api_key'];
            foreach ($sms_keys as $sk) {
                $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
                $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
            }
            $success = 'SMS / OTP settings saved!';

        } elseif ($section === 'contact_info') {
            foreach (['contact_email','contact_phone','contact_location','contact_response_time'] as $sk) {
                $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
                $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
            }
            $success = 'Contact information saved!';

        } elseif ($section === 'tags_widget') {
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('tags_widget_max','" . (int)($_POST['tags_widget_max'] ?? 10) . "') ON DUPLICATE KEY UPDATE `value`='" . (int)($_POST['tags_widget_max'] ?? 10) . "'");
            $hidden = implode(',', array_map(fn($id) => (int)$id, (array)($_POST['tags_hidden'] ?? [])));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('tags_widget_hidden','$hidden') ON DUPLICATE KEY UPDATE `value`='$hidden'");
            $success = 'Tags widget settings saved!';

        } else {
            // General settings
            if ($section === 'general') {
                foreach (['site_name','site_url','tagline','hero_desc','per_page'] as $sk) {
                    $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
                    $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
                }
                $success = 'General settings saved!';
            } elseif ($section === 'seo') {
                foreach (['meta_title','meta_desc','ga_id'] as $sk) {
                    $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
                    $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
                }
                $success = 'SEO settings saved!';
            } else {
                // Social
                foreach (['social_twitter','social_linkedin','social_github','social_instagram','social_youtube','social_rss'] as $sk) {
                    $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
                    $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
                }
                $success = 'Social settings saved!';
            }
        }
    }
}
?>

<?php if(isset($success) && $success): ?><div class="alert alert-success" id="settingsTopAlert">✅ <?= $success ?></div><?php endif; ?>
<?php if(($_GET['msg']??'')==='subs_cleared'): ?><script>document.addEventListener('DOMContentLoaded',function(){showSettingsToast('Newsletter subscriber list cleared!', true);});</script><?php endif; ?>

<!-- Toast container -->
<div id="settingsToast" style="display:none;position:fixed;bottom:28px;right:28px;z-index:99999;
  min-width:260px;max-width:380px;padding:14px 18px;border-radius:14px;font-size:0.88rem;font-weight:600;
  box-shadow:0 8px 28px rgba(0,0,0,.15);align-items:center;gap:10px;
  transition:all .3s">
</div>
<style>
@keyframes toastIn { from{opacity:0;transform:translateY(12px)} to{opacity:1;transform:none} }
.settings-btn-saving { opacity:.7; pointer-events:none; }
.settings-btn-saving::after { content:' …'; }
</style>


<!-- ── Settings Tabs ─────────────────────────────────────────────────── -->
<style>
.stab-bar { display:flex; gap:4px; border-bottom:2px solid var(--border); margin-bottom:28px; flex-wrap:wrap; }
.stab { padding:10px 18px; font-size:0.88rem; font-weight:600; color:var(--ink-muted); cursor:pointer; border:none; background:none; border-bottom:2px solid transparent; margin-bottom:-2px; transition:all .15s; border-radius:6px 6px 0 0; white-space:nowrap; }
.stab:hover { color:var(--ink); background:var(--cream); }
.stab.active { color:var(--pistachio-dark); border-bottom-color:var(--pistachio-dark); background:transparent; }
.stab-panel { display:none; }
.stab-panel.active { display:block; }
.settings-grid-2 { display:grid; grid-template-columns:1fr 1fr; gap:16px; }
@media(max-width:640px){ .settings-grid-2 { grid-template-columns:1fr; } }
</style>

<div class="stab-bar">
  <button class="stab active" data-tab="general">⚙️ General</button>
  <button class="stab" data-tab="seo">🔍 SEO</button>
  <button class="stab" data-tab="social">🔗 Social</button>
  <button class="stab" data-tab="contact">📬 Contact</button>
  <button class="stab" data-tab="tags">🏷️ Tags</button>
  <button class="stab" data-tab="smtp">📧 Email / SMTP</button>
  <button class="stab" data-tab="sms">📱 SMS / OTP</button>
  <button class="stab" data-tab="system">📊 System</button>
</div>

<!-- ── GENERAL ── -->
<div class="stab-panel active" id="tab-general">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">⚙️ General Settings</div></div>
    <div class="admin-card-body">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="form_section" value="general">
        <!-- Row 1: Site Name + Site URL -->
        <div class="settings-grid-2" style="margin-bottom:0">
          <div class="form-group">
            <label class="form-label">Site Name</label>
            <input type="text" name="site_name" class="form-input" value="<?= htmlspecialchars(getSetting($conn,'site_name',siteName())) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">Site URL</label>
            <input type="text" name="site_url" class="form-input" value="<?= htmlspecialchars(getSetting($conn,'site_url',SITE_URL)) ?>">
          </div>
        </div>
        <!-- Row 2: Hero Tagline (full width) -->
        <div class="form-group">
          <label class="form-label">Hero Tagline <span style="font-weight:400;font-size:0.82rem;color:var(--ink-muted)">— big heading on homepage (leave blank for default styled heading)</span></label>
          <input type="text" name="tagline" class="form-input" placeholder="e.g. Share Knowledge, Build Your Brand" value="<?= htmlspecialchars(getSetting($conn,'tagline','')) ?>">
          <div class="form-hint">Shown as the main H1 headline. Leave empty to use the default styled heading with italic accent.</div>
        </div>
        <!-- Row 3: Hero Description (full width) -->
        <div class="form-group">
          <label class="form-label">Hero Description <span style="font-weight:400;font-size:0.82rem;color:var(--ink-muted)">— subtitle shown below the tagline</span></label>
          <textarea name="hero_desc" class="form-textarea" rows="2" placeholder="Discover insightful articles on technology, marketing, design, and business."><?= htmlspecialchars(getSetting($conn,'hero_desc','')) ?></textarea>
          <div class="form-hint">Short description shown under the headline. Leave empty for default text.</div>
        </div>
        <!-- Row 4: Posts per Page (half width) -->
        <div class="settings-grid-2">
          <div class="form-group" style="margin-bottom:0">
            <label class="form-label">Posts per Page</label>
            <input type="number" name="per_page" class="form-input" value="<?= (int)getSetting($conn,'per_page',9) ?>" min="3" max="30">
          </div>
        </div>
        <button type="submit" class="btn btn-primary" style="margin-top:16px">Save General Settings</button>
      </form>
    </div>
  </div>
</div>

<!-- ── SEO ── -->
<div class="stab-panel" id="tab-seo">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">🔍 SEO Settings</div></div>
    <div class="admin-card-body">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="form_section" value="seo">
        <div class="form-group">
          <label class="form-label">Default Meta Title</label>
          <input type="text" name="meta_title" class="form-input" placeholder="<?= siteName() ?> - Share Knowledge" value="<?= htmlspecialchars(getSetting($conn,'meta_title','')) ?>">
        </div>
        <div class="form-group">
          <label class="form-label">Default Meta Description</label>
          <textarea name="meta_desc" class="form-textarea" rows="3" placeholder="A professional blog for sharing knowledge..."><?= htmlspecialchars(getSetting($conn,'meta_desc','')) ?></textarea>
        </div>
        <div class="form-group">
          <label class="form-label">Google Analytics ID</label>
          <input type="text" name="ga_id" class="form-input" placeholder="G-XXXXXXXXXX" value="<?= htmlspecialchars(getSetting($conn,'ga_id','')) ?>">
        </div>
        <button type="submit" class="btn btn-primary" style="margin-top:8px">Save SEO Settings</button>
      </form>
    </div>
  </div>
</div>

<!-- ── SOCIAL ── -->
<div class="stab-panel" id="tab-social">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">🔗 Social Media Links</div></div>
    <div class="admin-card-body">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="form_section" value="social">
        <div class="settings-grid-2">
          <div class="form-group">
            <label class="form-label"><i class="fab fa-x-twitter" style="margin-right:6px"></i>X (Twitter) URL</label>
            <input type="url" name="social_twitter" class="form-input" placeholder="https://x.com/yourhandle" value="<?= htmlspecialchars(getSetting($conn,'social_twitter')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label"><i class="fab fa-linkedin-in" style="margin-right:6px"></i>LinkedIn URL</label>
            <input type="url" name="social_linkedin" class="form-input" placeholder="https://linkedin.com/in/yourprofile" value="<?= htmlspecialchars(getSetting($conn,'social_linkedin')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label"><i class="fab fa-github" style="margin-right:6px"></i>GitHub URL</label>
            <input type="url" name="social_github" class="form-input" placeholder="https://github.com/yourprofile" value="<?= htmlspecialchars(getSetting($conn,'social_github')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label"><i class="fab fa-instagram" style="margin-right:6px"></i>Instagram URL</label>
            <input type="url" name="social_instagram" class="form-input" placeholder="https://instagram.com/yourhandle" value="<?= htmlspecialchars(getSetting($conn,'social_instagram')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label"><i class="fab fa-youtube" style="margin-right:6px"></i>YouTube URL</label>
            <input type="url" name="social_youtube" class="form-input" placeholder="https://youtube.com/@yourchannel" value="<?= htmlspecialchars(getSetting($conn,'social_youtube')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label"><i class="fas fa-rss" style="margin-right:6px"></i>RSS Feed URL</label>
            <input type="url" name="social_rss" class="form-input" placeholder="<?= SITE_URL ?>/rss.xml" value="<?= htmlspecialchars(getSetting($conn,'social_rss') ?: SITE_URL.'/rss.xml') ?>">
          </div>
        </div>
        <button type="submit" class="btn btn-primary" style="margin-top:8px">Save Social Links</button>
      </form>
    </div>
  </div>
</div>

<!-- ── CONTACT ── -->
<div class="stab-panel" id="tab-contact">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">📬 Contact Page Information</div></div>
    <div class="admin-card-body">
      <p style="font-size:0.88rem;color:var(--ink-muted);margin-bottom:20px">These details appear on the public Contact page.</p>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="form_section" value="contact_info">
        <div class="settings-grid-2">
          <div class="form-group">
            <label class="form-label">✉️ Email Address</label>
            <input type="email" name="contact_email" class="form-input" placeholder="hello@yourdomain.com" value="<?= htmlspecialchars(getSetting($conn,'contact_email','hello@blogsite.com')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">📞 Phone Number</label>
            <input type="text" name="contact_phone" class="form-input" placeholder="+1 (555) 000-0000" value="<?= htmlspecialchars(getSetting($conn,'contact_phone','+1 (555) 000-0000')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">📍 Location</label>
            <input type="text" name="contact_location" class="form-input" placeholder="City, Country" value="<?= htmlspecialchars(getSetting($conn,'contact_location','San Francisco, CA, USA')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">⏱️ Response Time</label>
            <input type="text" name="contact_response_time" class="form-input" placeholder="Within 24-48 hours" value="<?= htmlspecialchars(getSetting($conn,'contact_response_time','Within 24-48 hours')) ?>">
          </div>
        </div>
        <button type="submit" class="btn btn-primary" style="margin-top:8px">Save Contact Info</button>
      </form>
    </div>
  </div>
</div>

<!-- ── TAGS WIDGET ── -->
<div class="stab-panel" id="tab-tags">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">🏷️ Sidebar Tags Widget</div></div>
    <div class="admin-card-body">
      <p style="font-size:0.88rem;color:var(--ink-muted);margin-bottom:20px">Choose how many tags appear in the sidebar and hide specific tags you don't want shown.</p>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="form_section" value="tags_widget">
        <div class="form-group" style="max-width:200px;margin-bottom:24px">
          <label class="form-label">Max tags to show</label>
          <input type="number" name="tags_widget_max" class="form-input" min="1" max="50" value="<?= (int)getSetting($conn,'tags_widget_max', 10) ?>">
        </div>
        <div class="form-group">
          <label class="form-label" style="margin-bottom:12px">Hide specific tags</label>
          <?php
            $all_tags   = $conn->query("SELECT t.id, t.name, COUNT(pt.post_id) as cnt FROM tags t LEFT JOIN post_tags pt ON t.id=pt.tag_id GROUP BY t.id ORDER BY t.name");
            $hidden_ids = array_filter(explode(',', getSetting($conn,'tags_widget_hidden','')));
          ?>
          <div style="display:flex;flex-wrap:wrap;gap:10px">
            <?php while ($tg = $all_tags->fetch_assoc()): ?>
            <?php $is_hidden = in_array($tg['id'], $hidden_ids); ?>
            <label style="display:inline-flex;align-items:center;gap:7px;background:<?= $is_hidden ? '#fef2f2' : 'var(--cream)' ?>;border:1px solid <?= $is_hidden ? '#fecaca' : 'var(--border)' ?>;border-radius:100px;padding:6px 14px;cursor:pointer;font-size:0.85rem;transition:all .15s">
              <input type="checkbox" name="tags_hidden[]" value="<?= $tg['id'] ?>" <?= $is_hidden ? 'checked' : '' ?> style="accent-color:#dc2626;width:14px;height:14px">
              <?= htmlspecialchars($tg['name']) ?>
              <span style="color:var(--ink-muted);font-size:0.75rem">(<?= $tg['cnt'] ?>)</span>
            </label>
            <?php endwhile; ?>
          </div>
          <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:10px">✅ Checked = hidden from sidebar. Unchecked = visible.</div>
        </div>
        <button type="submit" class="btn btn-primary" style="margin-top:8px">Save Tags Settings</button>
      </form>
    </div>
  </div>
</div>

<!-- ── SMTP ── -->
<div class="stab-panel" id="tab-smtp">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">📧 Email / SMTP Settings</div></div>
    <div class="admin-card-body">
      <p style="font-size:0.88rem;color:var(--ink-muted);margin-bottom:20px">
        Configure your outgoing email server so BlogSite can send newsletter emails to subscribers.<br>
        <strong>Gmail tip:</strong> Use <code>smtp.gmail.com</code>, port <code>587</code>, encryption <code>TLS</code>, and an <a href="https://myaccount.google.com/apppasswords" target="_blank" style="color:var(--pistachio-dark)">App Password</a> (not your regular password).
      </p>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="form_section" value="smtp">
        <div class="settings-grid-2">
          <div class="form-group">
            <label class="form-label">SMTP Host</label>
            <input type="text" name="smtp_host" class="form-input" placeholder="smtp.gmail.com" value="<?= htmlspecialchars(getSetting($conn,'smtp_host')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">SMTP Port</label>
            <input type="number" name="smtp_port" class="form-input" placeholder="587" value="<?= htmlspecialchars(getSetting($conn,'smtp_port','587')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">SMTP Username (your email)</label>
            <input type="text" name="smtp_user" class="form-input" placeholder="you@gmail.com" value="<?= htmlspecialchars(getSetting($conn,'smtp_user')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">SMTP Password / App Password</label>
            <input type="password" name="smtp_pass" class="form-input" placeholder="••••••••••••" value="<?= htmlspecialchars(getSetting($conn,'smtp_pass')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">From Name</label>
            <input type="text" name="smtp_from_name" class="form-input" placeholder="<?= siteName() ?>" value="<?= htmlspecialchars(getSetting($conn,'smtp_from_name',siteName())) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">From Email Address</label>
            <input type="email" name="smtp_from_email" class="form-input" placeholder="noreply@yourdomain.com" value="<?= htmlspecialchars(getSetting($conn,'smtp_from_email')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">Encryption</label>
            <?php
              $enc_val = getSetting($conn,'smtp_encryption','tls');
              $enc_options = [
                'tls'  => 'TLS / STARTTLS (port 587) — Recommended',
                'ssl'  => 'SSL (port 465)',
                'none' => 'None (port 25)',
              ];
            ?>
            <input type="hidden" name="smtp_encryption" id="smtpEncInput" value="<?= htmlspecialchars($enc_val) ?>">
            <div id="smtpEncDropdown" style="position:relative;user-select:none">
              <!-- Trigger -->
              <div id="smtpEncTrigger"
                style="display:flex;align-items:center;justify-content:space-between;padding:11px 16px;border:1.5px solid var(--border-dark);border-radius:var(--radius-sm);background:var(--white);color:var(--ink);font-size:0.92rem;font-family:var(--font-body);cursor:pointer;transition:border-color .15s,box-shadow .15s">
                <span id="smtpEncLabel"><?= htmlspecialchars($enc_options[$enc_val] ?? $enc_val) ?></span>
                <svg id="smtpEncArrow" xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24"
                  fill="none" stroke="#6b7280" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"
                  style="flex-shrink:0;transition:transform .15s">
                  <polyline points="6 9 12 15 18 9"/>
                </svg>
              </div>
              <!-- Menu — appended to body via JS to escape overflow:hidden parents -->
              <div id="smtpEncMenu"
                style="display:none;position:fixed;background:var(--white,#fff);border:1px solid var(--border-dark,#b0b8c1);border-radius:4px;box-shadow:0 4px 12px rgba(0,0,0,0.15);z-index:99999;overflow:hidden;padding:2px 0">
                <?php foreach ($enc_options as $val => $label): ?>
                <div class="smtpEncOption" data-value="<?= $val ?>"
                  style="padding:9px 14px;font-size:0.92rem;cursor:pointer;color:<?= $val === $enc_val ? '#fff' : 'var(--ink,#1a1a1a)' ?>;background:<?= $val === $enc_val ? '#0078d4' : 'transparent' ?>;font-family:var(--font-body);white-space:nowrap">
                  <?= htmlspecialchars($label) ?>
                </div>
                <?php endforeach; ?>
              </div>
            </div>
            <script>
            (function(){
              var trigger  = document.getElementById('smtpEncTrigger');
              var menu     = document.getElementById('smtpEncMenu');
              var input    = document.getElementById('smtpEncInput');
              var labelEl  = document.getElementById('smtpEncLabel');
              var arrow    = document.getElementById('smtpEncArrow');
              var opts     = document.querySelectorAll('.smtpEncOption');
              var isOpen   = false;
              var enc_opts = <?= json_encode($enc_options) ?>;

              // Move menu to body so it escapes all overflow:hidden parents
              document.body.appendChild(menu);

              function positionMenu() {
                var r = trigger.getBoundingClientRect();
                menu.style.top   = (r.bottom + 2) + 'px';
                menu.style.left  = r.left + 'px';
                menu.style.width = r.width + 'px';
              }

              function open() {
                positionMenu();
                menu.style.display = 'block';
                trigger.style.borderColor = '#0078d4';
                trigger.style.boxShadow   = '0 0 0 2px rgba(0,120,212,0.2)';
                arrow.style.transform     = 'rotate(180deg)';
                arrow.setAttribute('stroke','#0078d4');
                isOpen = true;
              }
              function close() {
                menu.style.display = 'none';
                trigger.style.borderColor = 'var(--border-dark)';
                trigger.style.boxShadow   = 'none';
                arrow.style.transform     = 'rotate(0deg)';
                arrow.setAttribute('stroke','#6b7280');
                isOpen = false;
              }

              trigger.addEventListener('click', function(e){ e.stopPropagation(); isOpen ? close() : open(); });

              // Reposition on scroll/resize
              window.addEventListener('scroll', function(){ if(isOpen) positionMenu(); }, true);
              window.addEventListener('resize', function(){ if(isOpen) positionMenu(); });

              opts.forEach(function(opt) {
                opt.addEventListener('mouseenter', function(){
                  if (opt.getAttribute('data-value') !== input.value) {
                    opt.style.background = '#e5f0fb';
                    opt.style.color      = 'var(--ink,#1a1a1a)';
                  }
                });
                opt.addEventListener('mouseleave', function(){
                  if (opt.getAttribute('data-value') !== input.value) {
                    opt.style.background = 'transparent';
                    opt.style.color      = 'var(--ink,#1a1a1a)';
                  }
                });
                opt.addEventListener('click', function(e){
                  e.stopPropagation();
                  var val = opt.getAttribute('data-value');
                  input.value         = val;
                  labelEl.textContent = enc_opts[val] || val;
                  opts.forEach(function(o){
                    o.style.background = 'transparent';
                    o.style.color      = 'var(--ink,#1a1a1a)';
                  });
                  opt.style.background = '#0078d4';
                  opt.style.color      = '#fff';
                  close();
                });
              });

              document.addEventListener('click', function(){ if(isOpen) close(); });
              document.addEventListener('keydown', function(e){ if(e.key === 'Escape' && isOpen) close(); });
            })();
            </script>
          </div>
          <div class="form-group" style="display:flex;align-items:center;gap:12px;padding-top:28px">
            <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:0.9rem;font-weight:600">
              <input type="checkbox" name="newsletter_auto_send" value="1" <?= getSetting($conn,'newsletter_auto_send')==='1'?'checked':'' ?> style="width:18px;height:18px;accent-color:var(--pistachio-dark)">
              Auto-send newsletter when a post is published
            </label>
          </div>
        </div>
        <div style="display:flex;gap:12px;align-items:center;margin-top:16px">
          <button type="submit" class="btn btn-primary">Save Email Settings</button>
          <a href="<?= SITE_URL ?>/admin/smtp_test.php" class="btn btn-outline btn-sm" target="_blank">🔌 Test Connection</a>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ── SMS / OTP ── -->
<div class="stab-panel" id="tab-sms">

  <!-- ── Fast2SMS (India) ── -->
  <div class="admin-card" style="margin-bottom:24px">
    <div class="admin-card-header">
      <div class="admin-card-title">📱 SMS / OTP — Fast2SMS <span style="font-size:0.75rem;font-weight:400;color:var(--pistachio-dark);background:var(--pistachio-pale);padding:3px 8px;border-radius:20px;margin-left:8px">Recommended for India</span></div>
    </div>
    <div class="admin-card-body">

      <?php $f2s_ok = (bool)getSetting($conn,'fast2sms_api_key'); ?>

      <!-- Status banner -->
      <div id="f2sStatusBanner" style="display:flex;align-items:center;gap:12px;padding:14px 18px;border-radius:10px;margin-bottom:24px;
        background:<?= $f2s_ok ? '#f0fdf4' : '#fffbeb' ?>;
        border:1px solid <?= $f2s_ok ? '#bbf7d0' : '#fde68a' ?>">
        <span class="f2s-banner-icon" style="font-size:1.4rem"><?= $f2s_ok ? '✅' : '⚠️' ?></span>
        <div>
          <div class="f2s-banner-title" style="font-weight:700;font-size:0.9rem;color:<?= $f2s_ok ? '#166534' : '#92400e' ?>">
            <?= $f2s_ok ? 'Fast2SMS configured — mobile OTP is active' : 'Fast2SMS not configured — mobile OTP is disabled' ?>
          </div>
          <div class="f2s-banner-sub" style="font-size:0.8rem;color:var(--ink-muted);margin-top:2px">
            <?= $f2s_ok ? 'OTPs will be sent via Fast2SMS to Indian mobile numbers.' : 'Add your Fast2SMS API key below to enable phone OTP.' ?>
          </div>
        </div>
      </div>

      <!-- Setup guide -->
      <div style="background:var(--cream);border-radius:10px;padding:16px 20px;margin-bottom:24px;font-size:0.85rem;color:var(--ink-muted);line-height:1.8">
        <strong style="color:var(--ink)">🔑 How to get your Fast2SMS API key:</strong><br>
        1. Sign up at <a href="https://www.fast2sms.com" target="_blank" style="color:var(--pistachio-dark);font-weight:600">fast2sms.com</a><br>
        2. Go to <strong>Dev API</strong> → copy your <strong>Authorization key</strong><br>
        3. Paste it below and save.<br>
        <div style="margin-top:10px;padding:10px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;color:#92400e">
          <strong>⚠️ Important:</strong> Fast2SMS requires a minimum recharge of <strong>₹100</strong> before API routes work. Without recharge, OTPs will be shown on screen (demo mode) instead of being sent via SMS. <a href="https://www.fast2sms.com/dashboard/recharge" target="_blank" style="color:#92400e;font-weight:700;text-decoration:underline">Recharge here →</a>
        </div>
      </div>

      <form method="POST" id="smsSettingsForm">
        <input type="hidden" name="form_section" value="sms">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <!-- Keep firebase fields as hidden so they don't get wiped -->
        <input type="hidden" name="firebase_api_key"    value="<?= htmlspecialchars(getSetting($conn,'firebase_api_key')) ?>">
        <input type="hidden" name="firebase_project_id" value="<?= htmlspecialchars(getSetting($conn,'firebase_project_id')) ?>">
        <input type="hidden" name="firebase_app_id"     value="<?= htmlspecialchars(getSetting($conn,'firebase_app_id')) ?>">

        <div class="form-group">
          <label class="form-label">Fast2SMS Authorization Key <span style="color:#e74c3c">*</span></label>
          <div style="position:relative">
            <input type="password" name="fast2sms_api_key" id="f2sKeyInput" class="form-input"
              placeholder="Your Fast2SMS API key"
              style="padding-right:44px"
              value="<?= htmlspecialchars(getSetting($conn,'fast2sms_api_key')) ?>" />
            <button type="button" aria-label="Toggle visibility" onclick="var i=document.getElementById('f2sKeyInput');i.type=i.type==='password'?'text':'password';this.innerHTML=i.type==='text'?'<i class=&quot;fa-regular fa-eye-slash&quot;></i>':'<i class=&quot;fa-regular fa-eye&quot;></i>'"
              style="position:absolute;right:12px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--ink-muted);font-size:.95rem;padding:6px;display:flex;align-items:center;border-radius:4px;transition:color .15s">
              <i class="fa-regular fa-eye"></i>
            </button>
          </div>
          <p class="form-hint">Found in Fast2SMS Dashboard → Dev API. Keep this secret.</p>
        </div>

        <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
          <button type="submit" class="btn btn-primary">
            <i class="fa-solid fa-floppy-disk"></i> Save SMS Settings
          </button>
          <span id="f2sStatusDot" style="font-size:0.82rem;color:<?= $f2s_ok ? '#16a34a' : '#d97706' ?>">
            <?= $f2s_ok ? '<i class="fa-solid fa-circle-check"></i> Fast2SMS configured' : '<i class="fa-solid fa-triangle-exclamation"></i> Not configured' ?>
          </span>
        </div>
      </form>

    </div>
  </div>

  <!-- ── Firebase Web Config (optional — for future use) ── -->
  <div class="admin-card">
    <div class="admin-card-header">
      <div class="admin-card-title" style="display:flex;align-items:center;gap:10px">
        🔥 Firebase Web Config
        <span style="font-size:0.75rem;font-weight:400;color:var(--ink-muted);background:var(--cream);padding:3px 8px;border-radius:20px">Optional</span>
      </div>
    </div>
    <div class="admin-card-body">
      <p style="font-size:0.88rem;color:var(--ink-muted);margin-bottom:20px">
        Firebase config is optional. It can be used for future features (push notifications, real-time sync, etc.).<br>
        <strong style="color:var(--ink)">Note:</strong> Firebase Phone Auth requires the <strong>Blaze (paid) plan</strong> — use Fast2SMS above for free SMS in India.
      </p>
      <form method="POST">
        <input type="hidden" name="form_section" value="sms">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="fast2sms_api_key" value="<?= htmlspecialchars(getSetting($conn,'fast2sms_api_key')) ?>">
        <div class="settings-grid-2">
          <div class="form-group">
            <label class="form-label">API Key</label>
            <input type="text" name="firebase_api_key" class="form-input" placeholder="AIzaSy..."
              value="<?= htmlspecialchars(getSetting($conn,'firebase_api_key')) ?>" />
            <p class="form-hint">Firebase Console → Project Settings → Web API Key.</p>
          </div>
          <div class="form-group">
            <label class="form-label">Project ID</label>
            <input type="text" name="firebase_project_id" class="form-input" placeholder="my-project-abc12"
              value="<?= htmlspecialchars(getSetting($conn,'firebase_project_id')) ?>" />
            <p class="form-hint">Firebase Console → Project Settings → General.</p>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">App ID</label>
          <input type="text" name="firebase_app_id" class="form-input" placeholder="1:123456789:web:abcdef123456"
            value="<?= htmlspecialchars(getSetting($conn,'firebase_app_id')) ?>" />
          <p class="form-hint">Firebase Console → Project Settings → Your apps → App ID.</p>
        </div>
        <button type="submit" class="btn btn-outline btn-sm">
          <i class="fa-solid fa-floppy-disk"></i> Save Firebase Config
        </button>
      </form>
    </div>
  </div>

</div>

<!-- ── SYSTEM ── -->
<div class="stab-panel" id="tab-system">
  <!-- System Info -->
  <div class="admin-card" style="margin-bottom:24px">
    <div class="admin-card-header"><div class="admin-card-title">📊 System Info</div></div>
    <div class="admin-card-body">
      <table style="width:100%;font-size:0.9rem">
        <tr style="border-bottom:1px solid var(--border)"><td style="padding:12px 0;color:var(--ink-muted)">PHP Version</td><td style="text-align:right;font-weight:600"><?= phpversion() ?></td></tr>
        <tr style="border-bottom:1px solid var(--border)"><td style="padding:12px 0;color:var(--ink-muted)">Server</td><td style="text-align:right;font-weight:600"><?= $_SERVER['SERVER_SOFTWARE'] ?? 'Unknown' ?></td></tr>
        <tr style="border-bottom:1px solid var(--border)"><td style="padding:12px 0;color:var(--ink-muted)">MySQL</td><td style="text-align:right;font-weight:600"><?= $conn->server_info ?></td></tr>
        <tr style="border-bottom:1px solid var(--border)"><td style="padding:12px 0;color:var(--ink-muted)">Uploads Folder</td><td style="text-align:right"><span class="status-badge <?= is_writable(UPLOADS_DIR)?'status-approved':'status-rejected' ?>"><?= is_writable(UPLOADS_DIR)?'Writable':'Not Writable' ?></span></td></tr>
        <tr><td style="padding:12px 0;color:var(--ink-muted)">Sessions</td><td style="text-align:right"><span class="status-badge status-approved">Active</span></td></tr>
      </table>
    </div>
  </div>
  <!-- Danger Zone -->
  <div class="admin-card" style="border-color:#ffcdd2">
    <div class="admin-card-header" style="border-color:#ffcdd2"><div class="admin-card-title" style="color:#c62828">⚠️ Danger Zone</div></div>
    <div class="admin-card-body">
      <p style="font-size:0.9rem;color:var(--ink-muted);margin-bottom:16px">These actions are irreversible. Proceed with extreme caution.</p>
      <div style="display:flex;flex-direction:column;gap:10px">
        <button class="btn btn-ghost btn-sm" style="justify-content:flex-start;color:#c62828" onclick="document.getElementById('clearSubsModal').style.display='flex'">📧 Clear Newsletter List</button>
      </div>
    </div>
  </div>
</div>

<!-- Modal -->
<div id="clearSubsModal" style="display:none;position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,0.45);align-items:center;justify-content:center">
  <div style="background:var(--white);border-radius:16px;padding:32px 28px;max-width:420px;width:90%;box-shadow:0 20px 60px rgba(0,0,0,0.2);text-align:center">
    <div style="font-size:2.5rem;margin-bottom:12px">🗑️</div>
    <h3 style="font-size:1.15rem;font-weight:700;color:#c62828;margin-bottom:10px">Clear Newsletter List?</h3>
    <p style="font-size:0.9rem;color:var(--ink-muted);margin-bottom:24px;line-height:1.6">This will <strong>permanently delete ALL newsletter subscribers</strong>.<br>This action cannot be undone.</p>
    <div style="display:flex;gap:12px;justify-content:center">
      <button onclick="document.getElementById('clearSubsModal').style.display='none'" style="padding:10px 24px;border-radius:8px;border:1.5px solid var(--border);background:var(--cream);font-size:0.9rem;font-weight:600;cursor:pointer;color:var(--ink)">Cancel</button>
      <a href="?action=clear_subs" style="padding:10px 24px;border-radius:8px;background:#c62828;color:#fff;font-size:0.9rem;font-weight:600;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px">✅ Yes, Clear All</a>
    </div>
  </div>
</div>

<script>
// Tab switching
document.querySelectorAll('.stab').forEach(function(btn) {
  btn.addEventListener('click', function() {
    document.querySelectorAll('.stab').forEach(function(b){ b.classList.remove('active'); });
    document.querySelectorAll('.stab-panel').forEach(function(p){ p.classList.remove('active'); });
    btn.classList.add('active');
    document.getElementById('tab-' + btn.dataset.tab).classList.add('active');
  });
});
</script>

<script>
(function() {
  var SAVE_URL = '<?= SITE_URL ?>/actions/save_settings.php';
  var toastTimer = null;

  function showToast(msg, ok) {
    var t = document.getElementById('settingsToast');
    t.style.display = 'flex';
    t.style.background  = ok ? '#f0fdf4' : '#fef2f2';
    t.style.border      = '1.5px solid ' + (ok ? '#bbf7d0' : '#fecaca');
    t.style.color       = ok ? '#166534' : '#991b1b';
    t.innerHTML = '<i class="fa-solid ' + (ok ? 'fa-circle-check' : 'fa-circle-xmark') +
      '" style="font-size:1rem;flex-shrink:0"></i><span>' + msg + '</span>';
    // Reset animation
    t.style.animation = 'none';
    void t.offsetWidth;
    t.style.animation = 'toastIn .25s ease';
    if (toastTimer) clearTimeout(toastTimer);
    toastTimer = setTimeout(function() {
      t.style.opacity = '0';
      t.style.transform = 'translateY(8px)';
      setTimeout(function() { t.style.display = 'none'; t.style.opacity = '1'; t.style.transform = ''; }, 300);
    }, 3000);
  }

  // Expose globally so inline scripts (e.g. subs_cleared) can call it
  window.showSettingsToast = showToast;

  function asyncForm(form) {
    form.addEventListener('submit', function(e) {
      e.preventDefault();
      var btn = form.querySelector('button[type="submit"]');
      var origText = btn ? btn.textContent : '';
      if (btn) { btn.classList.add('settings-btn-saving'); btn.textContent = 'Saving'; }

      var data = new FormData(form);
      // Handle unchecked checkboxes (not included in FormData by default)
      form.querySelectorAll('input[type="checkbox"]').forEach(function(cb) {
        if (!cb.checked) data.set(cb.name, '0');
      });

      fetch(SAVE_URL, { method: 'POST', body: data })
        .then(function(r) { return r.json(); })
        .then(function(res) {
          showToast(res.msg, res.ok);
          if (btn) { btn.classList.remove('settings-btn-saving'); btn.textContent = origText; }

          // If general settings saved, update live site name in sidebar + title without reload
          if (res.ok && form.querySelector('input[name="form_section"]').value === 'general') {
            var newName = (form.querySelector('[name="site_name"]').value || '').trim();
            if (newName) {
              // Update sidebar brand name (keep the dot span, only replace the last text node)
              var brandEl = document.getElementById('adminSiteName');
              if (brandEl) {
                var nodes = brandEl.childNodes;
                for (var i = nodes.length - 1; i >= 0; i--) {
                  if (nodes[i].nodeType === 3 && nodes[i].textContent.trim() !== '') {
                    nodes[i].textContent = ' ' + newName;
                    break;
                  }
                }
              }
              // Update page <title>
              var t = document.title;
              document.title = t.replace(/\|\s*[^|]+$/, '| ' + newName);
            }
          }

          // If SMS settings saved, update the Fast2SMS status banner live
          if (res.ok && form.querySelector('input[name="form_section"]').value === 'sms') {
            var f2sKeyEl  = form.querySelector('[name="fast2sms_api_key"]');
            var f2sKey    = f2sKeyEl ? (f2sKeyEl.value || '').trim() : '';
            var isOk      = f2sKey.length > 0;
            var banner    = document.getElementById('f2sStatusBanner');
            var statusDot = document.getElementById('f2sStatusDot');
            if (banner) {
              banner.style.background  = isOk ? '#f0fdf4' : '#fffbeb';
              banner.style.borderColor = isOk ? '#bbf7d0' : '#fde68a';
              var icon  = banner.querySelector('.f2s-banner-icon');
              var title = banner.querySelector('.f2s-banner-title');
              var sub   = banner.querySelector('.f2s-banner-sub');
              if (icon)  icon.textContent  = isOk ? '✅' : '⚠️';
              if (title) { title.style.color = isOk ? '#166534' : '#92400e';
                           title.textContent = isOk ? 'Fast2SMS configured — mobile OTP is active' : 'Fast2SMS not configured — mobile OTP is disabled'; }
              if (sub)   sub.textContent   = isOk ? 'OTPs will be sent via Fast2SMS to Indian mobile numbers.' : 'Add your Fast2SMS API key below to enable phone OTP.';
            }
            if (statusDot) {
              statusDot.style.color = isOk ? '#16a34a' : '#d97706';
              statusDot.innerHTML   = isOk
                ? '<i class="fa-solid fa-circle-check"></i> Fast2SMS configured'
                : '<i class="fa-solid fa-triangle-exclamation"></i> Not configured';
            }
          }
        })
        .catch(function() {
          showToast('Network error — please try again.', false);
          if (btn) { btn.classList.remove('settings-btn-saving'); btn.textContent = origText; }
        });
    });
  }

  // Attach to all settings forms on the page
  document.querySelectorAll('form[method="POST"]').forEach(function(f) {
    // Skip forms that don't have form_section (e.g. danger zone)
    if (f.querySelector('input[name="form_section"]')) asyncForm(f);
  });
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>