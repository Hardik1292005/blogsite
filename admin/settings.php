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
            // Save phone code separately
            $phone_code = $conn->real_escape_string(trim($_POST['contact_phone_code'] ?? '+91'));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('contact_phone_code','$phone_code') ON DUPLICATE KEY UPDATE `value`='$phone_code'");

            // Save email (as-is)
            $sv = $conn->real_escape_string(trim($_POST['contact_email'] ?? ''));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('contact_email','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");

            // Save phone — digits only, max 10
            $sv = $conn->real_escape_string(substr(preg_replace('/\D/', '', $_POST['contact_phone'] ?? ''), 0, 10));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('contact_phone','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");

            // Save location — max 100 chars
            $sv = $conn->real_escape_string(mb_substr(trim($_POST['contact_location'] ?? ''), 0, 100));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('contact_location','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");

            // Save response time — max 50 chars
            $sv = $conn->real_escape_string(mb_substr(trim($_POST['contact_response_time'] ?? ''), 0, 50));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('contact_response_time','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");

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
    $sv = trim($_POST[$sk] ?? '');

    // ✅ Apply limits
    if ($sk === 'site_name') $sv = substr($sv, 0, 15);
    if ($sk === 'tagline') $sv = substr($sv, 0, 50);
    if ($sk === 'hero_desc') $sv = substr($sv, 0, 100);

    $sv = $conn->real_escape_string($sv);
                    $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
                }
                $success = 'General settings saved!';
            } elseif ($section === 'seo') {
                foreach (['meta_title','meta_desc','ga_id'] as $sk) {
    $sv = trim($_POST[$sk] ?? '');

    // ✅ Apply limits
    if ($sk === 'meta_title') $sv = substr($sv, 0, 50);
    if ($sk === 'meta_desc') $sv = substr($sv, 0, 100);

    $sv = $conn->real_escape_string($sv);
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
            <input type="text" name="site_name" maxlength="15" class="form-input"
 value="<?= htmlspecialchars(getSetting($conn,'site_name',siteName())) ?>">
          </div>
          <div class="form-group">
            <label class="form-label">Site URL</label>
            <input type="text" name="site_url" class="form-input" value="<?= htmlspecialchars(getSetting($conn,'site_url',SITE_URL)) ?>">
          </div>
        </div>
        <!-- Row 2: Hero Tagline (full width) -->
        <div class="form-group">
          <label class="form-label">Hero Tagline <span style="font-weight:400;font-size:0.82rem;color:var(--ink-muted)">— big heading on homepage (leave blank for default styled heading)</span></label>
          <input type="text" name="tagline" maxlength="50" class="form-input" placeholder="e.g. Share Knowledge, Build Your Brand" value="<?= htmlspecialchars(getSetting($conn,'tagline','')) ?>">
          <div class="form-hint">Shown as the main H1 headline. Leave empty to use the default styled heading with italic accent.</div>
        </div>
        <!-- Row 3: Hero Description (full width) -->
        <div class="form-group">
          <label class="form-label">Hero Description <span style="font-weight:400;font-size:0.82rem;color:var(--ink-muted)">— subtitle shown below the tagline</span></label>
          <textarea name="hero_desc" maxlength="100" class="form-textarea" rows="2" placeholder="Discover insightful articles on technology, marketing, design, and business."><?= htmlspecialchars(getSetting($conn,'hero_desc','')) ?></textarea>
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
          <input type="text" name="meta_title" maxlength="50" class="form-input" placeholder="<?= siteName() ?> - Share Knowledge" value="<?= htmlspecialchars(getSetting($conn,'meta_title','')) ?>">
        </div>
        <div class="form-group">
          <label class="form-label">Default Meta Description</label>
          <textarea name="meta_desc" maxlength="100" class="form-textarea" rows="3" placeholder="A professional blog for sharing knowledge..."><?= htmlspecialchars(getSetting($conn,'meta_desc','')) ?></textarea>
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
  <?php $saved_code = getSetting($conn,'contact_phone_code','+91') ?: '+91'; ?>
  <input type="hidden" name="contact_phone_code" id="phoneCodeInput" value="<?= htmlspecialchars($saved_code) ?>">

  <!-- Phone input row -->
  <div id="phoneWrap" style="display:flex;border:1.5px solid var(--border-dark);border-radius:var(--radius-sm);overflow:visible;background:var(--white);transition:border-color .2s;position:relative">

    <!-- Country trigger button -->
    <button type="button" id="ccTrigger"
      style="display:flex;align-items:center;gap:6px;padding:10px 12px;border:none;border-right:1.5px solid var(--border-dark);background:var(--cream);cursor:pointer;font-size:0.88rem;font-family:var(--font-body);color:var(--ink);white-space:nowrap;flex-shrink:0;border-radius:var(--radius-sm) 0 0 var(--radius-sm);outline:none;transition:background .15s">
      <span id="ccFlag" style="font-size:1.1rem">🇮🇳</span>
      <span id="ccCode" style="font-weight:600"><?= htmlspecialchars($saved_code) ?></span>
      <svg id="ccArrow" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="opacity:.5;transition:transform .15s"><polyline points="6 9 12 15 18 9"/></svg>
    </button>

    <!-- Phone digits input -->
    <input type="tel" name="contact_phone" id="phoneInput"
      value="<?= htmlspecialchars(getSetting($conn,'contact_phone','')) ?>"
      maxlength="10" placeholder="10-digit number"
      style="flex:1;border:none;outline:none;padding:10px 14px;font-size:0.92rem;font-family:var(--font-body);background:transparent;color:var(--ink);min-width:0">

    <!-- Dropdown panel — absolutely positioned below the trigger -->
    <div id="ccDropdown" style="display:none;position:absolute;top:calc(100% + 4px);left:0;width:320px;background:var(--white);border:1.5px solid var(--border-dark);border-radius:12px;box-shadow:0 8px 32px rgba(0,0,0,0.15);z-index:9999;overflow:hidden">
      <!-- Search -->
      <div style="padding:10px 12px;border-bottom:1px solid var(--border)">
        <div style="display:flex;align-items:center;gap:8px;background:var(--cream);border:1px solid var(--border-dark);border-radius:8px;padding:7px 12px">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="text" id="ccSearch" placeholder="Search country or code..." autocomplete="off"
            style="border:none;outline:none;background:transparent;font-size:0.85rem;font-family:var(--font-body);color:var(--ink);width:100%">
        </div>
      </div>
      <!-- Country list -->
      <ul id="ccList" style="max-height:240px;overflow-y:auto;margin:0;padding:4px 0;list-style:none;scrollbar-width:thin;scrollbar-color:var(--border-dark) transparent"></ul>
    </div>
  </div>

  <div id="phoneError" style="display:none;color:#e74c3c;font-size:0.8rem;margin-top:5px">⚠️ Enter exactly 10 digits (numbers only).</div>
  <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:4px"><span id="phoneCount"><?= strlen(getSetting($conn,'contact_phone','')) ?></span>/10 digits</div>

  <script>
  (function() {
    // ── All countries A→Z ─────────────────────────────────────────────────────
    var COUNTRIES = [
      {c:'AF',f:'🇦🇫',n:'Afghanistan',d:'+93'},
      {c:'AL',f:'🇦🇱',n:'Albania',d:'+355'},
      {c:'DZ',f:'🇩🇿',n:'Algeria',d:'+213'},
      {c:'AD',f:'🇦🇩',n:'Andorra',d:'+376'},
      {c:'AO',f:'🇦🇴',n:'Angola',d:'+244'},
      {c:'AG',f:'🇦🇬',n:'Antigua & Barbuda',d:'+1268'},
      {c:'AR',f:'🇦🇷',n:'Argentina',d:'+54'},
      {c:'AM',f:'🇦🇲',n:'Armenia',d:'+374'},
      {c:'AU',f:'🇦🇺',n:'Australia',d:'+61'},
      {c:'AT',f:'🇦🇹',n:'Austria',d:'+43'},
      {c:'AZ',f:'🇦🇿',n:'Azerbaijan',d:'+994'},
      {c:'BS',f:'🇧🇸',n:'Bahamas',d:'+1242'},
      {c:'BH',f:'🇧🇭',n:'Bahrain',d:'+973'},
      {c:'BD',f:'🇧🇩',n:'Bangladesh',d:'+880'},
      {c:'BB',f:'🇧🇧',n:'Barbados',d:'+1246'},
      {c:'BY',f:'🇧🇾',n:'Belarus',d:'+375'},
      {c:'BE',f:'🇧🇪',n:'Belgium',d:'+32'},
      {c:'BZ',f:'🇧🇿',n:'Belize',d:'+501'},
      {c:'BJ',f:'🇧🇯',n:'Benin',d:'+229'},
      {c:'BT',f:'🇧🇹',n:'Bhutan',d:'+975'},
      {c:'BO',f:'🇧🇴',n:'Bolivia',d:'+591'},
      {c:'BA',f:'🇧🇦',n:'Bosnia & Herzegovina',d:'+387'},
      {c:'BW',f:'🇧🇼',n:'Botswana',d:'+267'},
      {c:'BR',f:'🇧🇷',n:'Brazil',d:'+55'},
      {c:'BN',f:'🇧🇳',n:'Brunei',d:'+673'},
      {c:'BG',f:'🇧🇬',n:'Bulgaria',d:'+359'},
      {c:'BF',f:'🇧🇫',n:'Burkina Faso',d:'+226'},
      {c:'BI',f:'🇧🇮',n:'Burundi',d:'+257'},
      {c:'CV',f:'🇨🇻',n:'Cape Verde',d:'+238'},
      {c:'KH',f:'🇰🇭',n:'Cambodia',d:'+855'},
      {c:'CM',f:'🇨🇲',n:'Cameroon',d:'+237'},
      {c:'CA',f:'🇨🇦',n:'Canada',d:'+1'},
      {c:'CF',f:'🇨🇫',n:'Central African Rep.',d:'+236'},
      {c:'TD',f:'🇹🇩',n:'Chad',d:'+235'},
      {c:'CL',f:'🇨🇱',n:'Chile',d:'+56'},
      {c:'CN',f:'🇨🇳',n:'China',d:'+86'},
      {c:'CO',f:'🇨🇴',n:'Colombia',d:'+57'},
      {c:'KM',f:'🇰🇲',n:'Comoros',d:'+269'},
      {c:'CG',f:'🇨🇬',n:'Congo',d:'+242'},
      {c:'CR',f:'🇨🇷',n:'Costa Rica',d:'+506'},
      {c:'HR',f:'🇭🇷',n:'Croatia',d:'+385'},
      {c:'CU',f:'🇨🇺',n:'Cuba',d:'+53'},
      {c:'CY',f:'🇨🇾',n:'Cyprus',d:'+357'},
      {c:'CZ',f:'🇨🇿',n:'Czech Republic',d:'+420'},
      {c:'DK',f:'🇩🇰',n:'Denmark',d:'+45'},
      {c:'DJ',f:'🇩🇯',n:'Djibouti',d:'+253'},
      {c:'DM',f:'🇩🇲',n:'Dominica',d:'+1767'},
      {c:'DO',f:'🇩🇴',n:'Dominican Republic',d:'+1809'},
      {c:'EC',f:'🇪🇨',n:'Ecuador',d:'+593'},
      {c:'EG',f:'🇪🇬',n:'Egypt',d:'+20'},
      {c:'SV',f:'🇸🇻',n:'El Salvador',d:'+503'},
      {c:'GQ',f:'🇬🇶',n:'Equatorial Guinea',d:'+240'},
      {c:'ER',f:'🇪🇷',n:'Eritrea',d:'+291'},
      {c:'EE',f:'🇪🇪',n:'Estonia',d:'+372'},
      {c:'SZ',f:'🇸🇿',n:'Eswatini',d:'+268'},
      {c:'ET',f:'🇪🇹',n:'Ethiopia',d:'+251'},
      {c:'FJ',f:'🇫🇯',n:'Fiji',d:'+679'},
      {c:'FI',f:'🇫🇮',n:'Finland',d:'+358'},
      {c:'FR',f:'🇫🇷',n:'France',d:'+33'},
      {c:'GA',f:'🇬🇦',n:'Gabon',d:'+241'},
      {c:'GM',f:'🇬🇲',n:'Gambia',d:'+220'},
      {c:'GE',f:'🇬🇪',n:'Georgia',d:'+995'},
      {c:'DE',f:'🇩🇪',n:'Germany',d:'+49'},
      {c:'GH',f:'🇬🇭',n:'Ghana',d:'+233'},
      {c:'GR',f:'🇬🇷',n:'Greece',d:'+30'},
      {c:'GD',f:'🇬🇩',n:'Grenada',d:'+1473'},
      {c:'GT',f:'🇬🇹',n:'Guatemala',d:'+502'},
      {c:'GN',f:'🇬🇳',n:'Guinea',d:'+224'},
      {c:'GW',f:'🇬🇼',n:'Guinea-Bissau',d:'+245'},
      {c:'GY',f:'🇬🇾',n:'Guyana',d:'+592'},
      {c:'HT',f:'🇭🇹',n:'Haiti',d:'+509'},
      {c:'HN',f:'🇭🇳',n:'Honduras',d:'+504'},
      {c:'HU',f:'🇭🇺',n:'Hungary',d:'+36'},
      {c:'IS',f:'🇮🇸',n:'Iceland',d:'+354'},
      {c:'IN',f:'🇮🇳',n:'India',d:'+91'},
      {c:'ID',f:'🇮🇩',n:'Indonesia',d:'+62'},
      {c:'IR',f:'🇮🇷',n:'Iran',d:'+98'},
      {c:'IQ',f:'🇮🇶',n:'Iraq',d:'+964'},
      {c:'IE',f:'🇮🇪',n:'Ireland',d:'+353'},
      {c:'IL',f:'🇮🇱',n:'Israel',d:'+972'},
      {c:'IT',f:'🇮🇹',n:'Italy',d:'+39'},
      {c:'JM',f:'🇯🇲',n:'Jamaica',d:'+1876'},
      {c:'JP',f:'🇯🇵',n:'Japan',d:'+81'},
      {c:'JO',f:'🇯🇴',n:'Jordan',d:'+962'},
      {c:'KZ',f:'🇰🇿',n:'Kazakhstan',d:'+7'},
      {c:'KE',f:'🇰🇪',n:'Kenya',d:'+254'},
      {c:'KI',f:'🇰🇮',n:'Kiribati',d:'+686'},
      {c:'KW',f:'🇰🇼',n:'Kuwait',d:'+965'},
      {c:'KG',f:'🇰🇬',n:'Kyrgyzstan',d:'+996'},
      {c:'LA',f:'🇱🇦',n:'Laos',d:'+856'},
      {c:'LV',f:'🇱🇻',n:'Latvia',d:'+371'},
      {c:'LB',f:'🇱🇧',n:'Lebanon',d:'+961'},
      {c:'LS',f:'🇱🇸',n:'Lesotho',d:'+266'},
      {c:'LR',f:'🇱🇷',n:'Liberia',d:'+231'},
      {c:'LY',f:'🇱🇾',n:'Libya',d:'+218'},
      {c:'LI',f:'🇱🇮',n:'Liechtenstein',d:'+423'},
      {c:'LT',f:'🇱🇹',n:'Lithuania',d:'+370'},
      {c:'LU',f:'🇱🇺',n:'Luxembourg',d:'+352'},
      {c:'MG',f:'🇲🇬',n:'Madagascar',d:'+261'},
      {c:'MW',f:'🇲🇼',n:'Malawi',d:'+265'},
      {c:'MY',f:'🇲🇾',n:'Malaysia',d:'+60'},
      {c:'MV',f:'🇲🇻',n:'Maldives',d:'+960'},
      {c:'ML',f:'🇲🇱',n:'Mali',d:'+223'},
      {c:'MT',f:'🇲🇹',n:'Malta',d:'+356'},
      {c:'MH',f:'🇲🇭',n:'Marshall Islands',d:'+692'},
      {c:'MR',f:'🇲🇷',n:'Mauritania',d:'+222'},
      {c:'MU',f:'🇲🇺',n:'Mauritius',d:'+230'},
      {c:'MX',f:'🇲🇽',n:'Mexico',d:'+52'},
      {c:'FM',f:'🇫🇲',n:'Micronesia',d:'+691'},
      {c:'MD',f:'🇲🇩',n:'Moldova',d:'+373'},
      {c:'MC',f:'🇲🇨',n:'Monaco',d:'+377'},
      {c:'MN',f:'🇲🇳',n:'Mongolia',d:'+976'},
      {c:'ME',f:'🇲🇪',n:'Montenegro',d:'+382'},
      {c:'MA',f:'🇲🇦',n:'Morocco',d:'+212'},
      {c:'MZ',f:'🇲🇿',n:'Mozambique',d:'+258'},
      {c:'MM',f:'🇲🇲',n:'Myanmar',d:'+95'},
      {c:'NA',f:'🇳🇦',n:'Namibia',d:'+264'},
      {c:'NR',f:'🇳🇷',n:'Nauru',d:'+674'},
      {c:'NP',f:'🇳🇵',n:'Nepal',d:'+977'},
      {c:'NL',f:'🇳🇱',n:'Netherlands',d:'+31'},
      {c:'NZ',f:'🇳🇿',n:'New Zealand',d:'+64'},
      {c:'NI',f:'🇳🇮',n:'Nicaragua',d:'+505'},
      {c:'NE',f:'🇳🇪',n:'Niger',d:'+227'},
      {c:'NG',f:'🇳🇬',n:'Nigeria',d:'+234'},
      {c:'NO',f:'🇳🇴',n:'Norway',d:'+47'},
      {c:'OM',f:'🇴🇲',n:'Oman',d:'+968'},
      {c:'PK',f:'🇵🇰',n:'Pakistan',d:'+92'},
      {c:'PW',f:'🇵🇼',n:'Palau',d:'+680'},
      {c:'PA',f:'🇵🇦',n:'Panama',d:'+507'},
      {c:'PG',f:'🇵🇬',n:'Papua New Guinea',d:'+675'},
      {c:'PY',f:'🇵🇾',n:'Paraguay',d:'+595'},
      {c:'PE',f:'🇵🇪',n:'Peru',d:'+51'},
      {c:'PH',f:'🇵🇭',n:'Philippines',d:'+63'},
      {c:'PL',f:'🇵🇱',n:'Poland',d:'+48'},
      {c:'PT',f:'🇵🇹',n:'Portugal',d:'+351'},
      {c:'QA',f:'🇶🇦',n:'Qatar',d:'+974'},
      {c:'RO',f:'🇷🇴',n:'Romania',d:'+40'},
      {c:'RU',f:'🇷🇺',n:'Russia',d:'+7'},
      {c:'RW',f:'🇷🇼',n:'Rwanda',d:'+250'},
      {c:'KN',f:'🇰🇳',n:'Saint Kitts & Nevis',d:'+1869'},
      {c:'LC',f:'🇱🇨',n:'Saint Lucia',d:'+1758'},
      {c:'VC',f:'🇻🇨',n:'Saint Vincent',d:'+1784'},
      {c:'WS',f:'🇼🇸',n:'Samoa',d:'+685'},
      {c:'SM',f:'🇸🇲',n:'San Marino',d:'+378'},
      {c:'ST',f:'🇸🇹',n:'São Tomé & Príncipe',d:'+239'},
      {c:'SA',f:'🇸🇦',n:'Saudi Arabia',d:'+966'},
      {c:'SN',f:'🇸🇳',n:'Senegal',d:'+221'},
      {c:'RS',f:'🇷🇸',n:'Serbia',d:'+381'},
      {c:'SC',f:'🇸🇨',n:'Seychelles',d:'+248'},
      {c:'SL',f:'🇸🇱',n:'Sierra Leone',d:'+232'},
      {c:'SG',f:'🇸🇬',n:'Singapore',d:'+65'},
      {c:'SK',f:'🇸🇰',n:'Slovakia',d:'+421'},
      {c:'SI',f:'🇸🇮',n:'Slovenia',d:'+386'},
      {c:'SB',f:'🇸🇧',n:'Solomon Islands',d:'+677'},
      {c:'SO',f:'🇸🇴',n:'Somalia',d:'+252'},
      {c:'ZA',f:'🇿🇦',n:'South Africa',d:'+27'},
      {c:'SS',f:'🇸🇸',n:'South Sudan',d:'+211'},
      {c:'ES',f:'🇪🇸',n:'Spain',d:'+34'},
      {c:'LK',f:'🇱🇰',n:'Sri Lanka',d:'+94'},
      {c:'SD',f:'🇸🇩',n:'Sudan',d:'+249'},
      {c:'SR',f:'🇸🇷',n:'Suriname',d:'+597'},
      {c:'SE',f:'🇸🇪',n:'Sweden',d:'+46'},
      {c:'CH',f:'🇨🇭',n:'Switzerland',d:'+41'},
      {c:'SY',f:'🇸🇾',n:'Syria',d:'+963'},
      {c:'TW',f:'🇹🇼',n:'Taiwan',d:'+886'},
      {c:'TJ',f:'🇹🇯',n:'Tajikistan',d:'+992'},
      {c:'TZ',f:'🇹🇿',n:'Tanzania',d:'+255'},
      {c:'TH',f:'🇹🇭',n:'Thailand',d:'+66'},
      {c:'TL',f:'🇹🇱',n:'Timor-Leste',d:'+670'},
      {c:'TG',f:'🇹🇬',n:'Togo',d:'+228'},
      {c:'TO',f:'🇹🇴',n:'Tonga',d:'+676'},
      {c:'TT',f:'🇹🇹',n:'Trinidad & Tobago',d:'+1868'},
      {c:'TN',f:'🇹🇳',n:'Tunisia',d:'+216'},
      {c:'TR',f:'🇹🇷',n:'Turkey',d:'+90'},
      {c:'TM',f:'🇹🇲',n:'Turkmenistan',d:'+993'},
      {c:'TV',f:'🇹🇻',n:'Tuvalu',d:'+688'},
      {c:'UG',f:'🇺🇬',n:'Uganda',d:'+256'},
      {c:'UA',f:'🇺🇦',n:'Ukraine',d:'+380'},
      {c:'AE',f:'🇦🇪',n:'United Arab Emirates',d:'+971'},
      {c:'GB',f:'🇬🇧',n:'United Kingdom',d:'+44'},
      {c:'US',f:'🇺🇸',n:'United States',d:'+1'},
      {c:'UY',f:'🇺🇾',n:'Uruguay',d:'+598'},
      {c:'UZ',f:'🇺🇿',n:'Uzbekistan',d:'+998'},
      {c:'VU',f:'🇻🇺',n:'Vanuatu',d:'+678'},
      {c:'VA',f:'🇻🇦',n:'Vatican City',d:'+379'},
      {c:'VE',f:'🇻🇪',n:'Venezuela',d:'+58'},
      {c:'VN',f:'🇻🇳',n:'Vietnam',d:'+84'},
      {c:'YE',f:'🇾🇪',n:'Yemen',d:'+967'},
      {c:'ZM',f:'🇿🇲',n:'Zambia',d:'+260'},
      {c:'ZW',f:'🇿🇼',n:'Zimbabwe',d:'+263'},
    ];

    var savedCode = '<?= htmlspecialchars($saved_code) ?>';
    var trigger   = document.getElementById('ccTrigger');
    var dropdown  = document.getElementById('ccDropdown');
    var search    = document.getElementById('ccSearch');
    var list      = document.getElementById('ccList');
    var flagEl    = document.getElementById('ccFlag');
    var codeEl    = document.getElementById('ccCode');
    var arrow     = document.getElementById('ccArrow');
    var codeInput = document.getElementById('phoneCodeInput');
    var phoneWrap = document.getElementById('phoneWrap');
    var isOpen    = false;

    // ── Find saved country
    var active = COUNTRIES.find(function(c){ return c.d === savedCode; }) || COUNTRIES.find(function(c){ return c.c==='IN'; });

    function setCountry(country) {
      active = country;
      flagEl.textContent  = country.f;
      codeEl.textContent  = country.d;
      codeInput.value     = country.d;
    }
    setCountry(active);

    // ── Render list
    function renderList(filter) {
      filter = (filter || '').toLowerCase();
      list.innerHTML = '';
      var shown = 0;
      COUNTRIES.forEach(function(c) {
        if (filter && c.n.toLowerCase().indexOf(filter) < 0 && c.d.indexOf(filter) < 0 && c.c.toLowerCase().indexOf(filter) < 0) return;
        var li = document.createElement('li');
        li.style.cssText = 'display:flex;align-items:center;gap:10px;padding:9px 14px;cursor:pointer;font-size:0.87rem;transition:background .1s;' + (c.d===active.d&&c.c===active.c?'background:var(--pistachio-pale);':'');
        li.innerHTML = '<span style="font-size:1.15rem;flex-shrink:0">'+c.f+'</span>'
          + '<span style="color:var(--ink-muted);font-size:0.75rem;font-weight:700;min-width:24px">'+c.c+'</span>'
          + '<span style="flex:1;color:var(--ink)">'+c.n+'</span>'
          + '<span style="color:var(--pistachio-dark);font-weight:700;font-size:0.85rem">'+c.d+'</span>';
        li.addEventListener('mouseenter', function(){ li.style.background='var(--pistachio-pale)'; });
        li.addEventListener('mouseleave', function(){ li.style.background = (c.d===active.d&&c.c===active.c) ? 'var(--pistachio-pale)' : ''; });
        li.addEventListener('click', function() {
          setCountry(c);
          close();
        });
        list.appendChild(li);
        shown++;
      });
      if (shown === 0) {
        var empty = document.createElement('li');
        empty.style.cssText = 'padding:16px;text-align:center;color:var(--ink-muted);font-size:0.85rem';
        empty.textContent = 'No results found';
        list.appendChild(empty);
      }
    }

    function open() {
      renderList('');
      dropdown.style.display = 'block';
      arrow.style.transform  = 'rotate(180deg)';
      trigger.style.background = 'var(--pistachio-pale)';
      isOpen = true;
      setTimeout(function(){ search.focus(); }, 60);
      // Scroll active into view
      setTimeout(function(){
        var active_li = list.querySelector('li[style*="pistachio-pale"]');
        if (active_li) active_li.scrollIntoView({ block:'nearest' });
      }, 80);
    }
    function close() {
      dropdown.style.display = 'none';
      arrow.style.transform  = 'rotate(0)';
      trigger.style.background = 'var(--cream)';
      search.value = '';
      isOpen = false;
    }

    trigger.addEventListener('click', function(e){ e.stopPropagation(); isOpen ? close() : open(); });
    search.addEventListener('input', function(){ renderList(this.value); });
    document.addEventListener('click', function(e){
      if (!dropdown.contains(e.target) && e.target !== trigger) close();
    });
    document.addEventListener('keydown', function(e){ if (e.key==='Escape' && isOpen) close(); });

    // ── Phone digit validation ─────────────────────────────────────────────
    var phoneInput = document.getElementById('phoneInput');
    var phoneCount = document.getElementById('phoneCount');
    var phoneError = document.getElementById('phoneError');

    phoneInput.addEventListener('input', function() {
      this.value = this.value.replace(/\D/g, '').slice(0, 10);
      phoneCount.textContent = this.value.length;
      var valid = this.value.length === 0 || this.value.length === 10;
      phoneError.style.display   = valid ? 'none' : 'block';
      phoneWrap.style.borderColor = valid ? '' : '#e74c3c';
    });
    phoneInput.addEventListener('keypress', function(e){ if(!/\d/.test(e.key)) e.preventDefault(); });

    var form = phoneInput.closest('form');
    if (form) {
      form.addEventListener('submit', function(e) {
        var v = phoneInput.value;
        if (v.length > 0 && v.length !== 10) {
          e.preventDefault();
          phoneError.style.display    = 'block';
          phoneWrap.style.borderColor = '#e74c3c';
          phoneInput.focus();
        }
      });
    }
  })();
  </script>
</div>
          <div class="form-group">
  <label class="form-label">📍 Location</label>
  <input type="text" name="contact_location" id="locationInput"
    class="form-input"
    value="<?= htmlspecialchars(getSetting($conn,'contact_location','')) ?>"
    maxlength="100"
    placeholder="City, State, Country">
  <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:4px;text-align:right">
    <span id="locationCount"><?= strlen(getSetting($conn,'contact_location','')) ?></span>/100 characters
  </div>
</div>
          <div class="form-group">
  <label class="form-label">⚙️ Response Time</label>
  <input type="text" name="contact_response_time" id="responseInput"
    class="form-input"
    value="<?= htmlspecialchars(getSetting($conn,'contact_response_time','')) ?>"
    maxlength="50"
    placeholder="e.g. Within 24–48 hours">
  <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:4px;text-align:right">
    <span id="responseCount"><?= strlen(getSetting($conn,'contact_response_time','')) ?></span>/50 characters
  </div>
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

<script>
function setupCounter(inputName, max) {
  const input = document.querySelector(`[name="${inputName}"]`);
  if (!input) return;

  const counter = document.createElement('div');
  counter.style.fontSize = '0.75rem';
  counter.style.color = 'var(--ink-muted)';
  counter.style.textAlign = 'right';
  counter.style.marginTop = '4px';

  input.parentNode.appendChild(counter);

  function update() {
    let len = input.value.length;

    if (len > max) {
      input.value = input.value.substring(0, max);
      len = max;
    }

    counter.textContent = `${len}/${max}`;
    counter.style.color = len >= max ? '#e74c3c' : 'var(--ink-muted)';
  }

  input.addEventListener('input', update);
  update();
}

// Initialize
setupCounter('site_name', 15);
setupCounter('tagline', 50);
setupCounter('hero_desc', 100);
setupCounter('meta_title', 50);
setupCounter('meta_desc', 100);
</script>

<?php require_once __DIR__ . '/footer.php'; ?>