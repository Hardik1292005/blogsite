<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/mailer.php';

$admin_page  = 'newsletter';
$admin_title = 'Newsletter';
if (!isAdmin()) { header('Location: ' . SITE_URL . '/admin/'); exit; }

$extra_head = ''; // styles output inline for AJAX nav compatibility


if (isset($_GET['export'])) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="subscribers_' . date('Y-m-d') . '.csv"');
    echo "Email,Subscribed At\n";
    $all = $conn->query("SELECT email, subscribed_at FROM newsletter ORDER BY subscribed_at DESC");
    while ($s = $all->fetch_assoc()) echo '"' . $s['email'] . '","' . $s['subscribed_at'] . '"' . "\n";
    exit;
}

if (isset($_GET['delete'])) {
    $conn->query("DELETE FROM newsletter WHERE id=" . (int)$_GET['delete']);
    frameRedirect('newsletter.php?tab=subscribers&msg=deleted');
}

if (isset($_GET['delete_send'])) {
    $conn->query("DELETE FROM newsletter_sends WHERE id=" . (int)$_GET['delete_send']);
    frameRedirect('newsletter.php?tab=history&msg=send_deleted');
}

$send_result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_newsletter') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $send_result = ['ok'=>false,'error'=>'Security token mismatch.'];
    } else {
        $nl_subject = trim($_POST['nl_subject'] ?? '');
        $nl_body    = $_POST['nl_body'] ?? '';
        if (!$nl_subject || !$nl_body) {
            $send_result = ['ok'=>false,'error'=>'Subject and body are required.'];
        } else {
            // Initialise counters BEFORE passing by reference so they are
            // always valid integers even if newsletterBroadcast() fails early.
            $sent   = 0;
            $failed = 0;

            $html_email = emailTemplate($nl_subject, $nl_body);
            newsletterBroadcast($conn, $nl_subject, $html_email, $sent, $failed);

            // Ensure table exists (safe on every environment).
            $conn->query("CREATE TABLE IF NOT EXISTS newsletter_sends (
                id           INT AUTO_INCREMENT PRIMARY KEY,
                post_id      INT          DEFAULT NULL,
                subject      VARCHAR(255) NOT NULL,
                sent_count   INT          DEFAULT 0,
                failed_count INT          DEFAULT 0,
                sent_at      DATETIME     DEFAULT CURRENT_TIMESTAMP
            )");

            // Use a prepared statement to log the manual send with post_id = NULL.
            // This distinguishes manual sends from auto-sends (which supply a post_id).
            $stmt = $conn->prepare(
                "INSERT INTO newsletter_sends (post_id, subject, sent_count, failed_count)
                 VALUES (NULL, ?, ?, ?)"
            );

            $log_error = null;
            if ($stmt) {
                $stmt->bind_param('sii', $nl_subject, $sent, $failed);
                if (!$stmt->execute()) {
                    $log_error = $stmt->error;
                }
                $stmt->close();
            } else {
                // Fallback: raw query (older MySQL / missing prepare support).
                $subj_e  = $conn->real_escape_string($nl_subject);
                $log_ok  = $conn->query(
                    "INSERT INTO newsletter_sends (post_id, subject, sent_count, failed_count)
                     VALUES (NULL, '$subj_e', $sent, $failed)"
                );
                $log_error = $log_ok ? null : $conn->error;
            }

            $send_result = [
                'ok'        => true,
                'sent'      => $sent,
                'failed'    => $failed,
                'log_error' => $log_error,
            ];
        }
    }
}

$conn->query("CREATE TABLE IF NOT EXISTS newsletter_sends (id INT AUTO_INCREMENT PRIMARY KEY, post_id INT DEFAULT NULL, subject VARCHAR(255), sent_count INT DEFAULT 0, failed_count INT DEFAULT 0, sent_at DATETIME DEFAULT CURRENT_TIMESTAMP)");

$per_page = 25; $page = max(1,(int)($_GET['page']??1)); $offset = ($page-1)*$per_page;
$total = (int)$conn->query("SELECT COUNT(*) c FROM newsletter")->fetch_assoc()['c'];
$pages = max(1,ceil($total/$per_page));
$subs  = $conn->query("SELECT * FROM newsletter ORDER BY subscribed_at DESC LIMIT $per_page OFFSET $offset");
$tab   = in_array($_GET['tab']??'',['subscribers','compose','history']) ? $_GET['tab'] : 'subscribers';
$msg   = $_GET['msg'] ?? '';
$sends = $conn->query("SELECT * FROM newsletter_sends ORDER BY sent_at DESC LIMIT 30");
$smtp_ok = (bool)getSetting($conn,'smtp_host');

require_once __DIR__ . '/header.php';
?>

<style data-page-style="newsletter">
/* ── Newsletter: warn banner ── */
.nl-warn-banner {
  display:flex; align-items:center; gap:14px;
  padding:14px 20px; border-radius:10px; margin-bottom:24px;
  background: #fffbeb; border: 1px solid #f59e0b;
  color: #78350f; font-size:0.9rem;
}
.nl-warn-link { color:#92400e; font-weight:700; margin-left:6px; text-decoration:underline; }
[data-theme="dark"] .nl-warn-banner { background: #2a1f08; border-color: #854d0e; color: #fde68a; }
[data-theme="dark"] .nl-warn-link { color: #fcd34d; }
/* ── Newsletter: tabs ── */
.nl-tab-bar { display:flex; gap:4px; margin-bottom:24px; border-bottom:2px solid var(--border); }
.nl-tab {
  padding:10px 20px; font-weight:600; font-size:0.9rem;
  text-decoration:none; border-bottom:2px solid transparent;
  margin-bottom:-2px; color:var(--ink-muted); transition:color .15s;
  border-radius:6px 6px 0 0;
}
.nl-tab:hover { color:var(--ink); background:var(--pistachio-pale); }
.nl-tab-active { color:var(--pistachio-dark) !important; border-bottom-color:var(--pistachio-dark) !important; }
[data-theme="dark"] .nl-tab { color: #8f8b84; }
[data-theme="dark"] .nl-tab:hover { color: #e8e6e1; }
[data-theme="dark"] .nl-tab-active { color: #8fbc74 !important; border-bottom-color: #8fbc74 !important; }
/* ── Newsletter: send result banners ── */
.nl-banner { padding:18px 22px; border-radius:10px; margin-bottom:24px; font-size:0.92rem; }
.nl-banner-success { background:#f0fdf4; border:1px solid #bbf7d0; color:#14532d; }
.nl-banner-error   { background:#fef2f2; border:1px solid #fecaca; color:#991b1b; }
.nl-failed { color:#dc2626; margin-left:8px; font-weight:600; }
[data-theme="dark"] .nl-banner-success { background:#0d2010; border-color:#166534; color:#6ee7a0; }
[data-theme="dark"] .nl-banner-error   { background:#200d0d; border-color:#991b1b; color:#fca5a5; }
[data-theme="dark"] .nl-failed { color:#f87171; }
</style>

<div class="admin-page-header">
  <div>
    <h1 class="admin-page-title">📧 Newsletter</h1>
    <p class="admin-page-subtitle"><?= number_format($total) ?> subscribers</p>
  </div>
  <div style="display:flex;gap:10px">
    <a href="newsletter.php?export=1" class="btn btn-outline btn-sm"><i class="fa-solid fa-download"></i> Export CSV</a>
    <a href="?tab=compose" class="btn btn-primary btn-sm"><i class="fa-solid fa-paper-plane"></i> Compose &amp; Send</a>
  </div>
</div>

<?php if ($msg === 'deleted'): ?>
<div class="alert alert-success" style="margin-bottom:16px">✅ Subscriber removed.</div>
<?php endif; ?>

<?php if (!$smtp_ok): ?>
<div class="nl-warn-banner">
  <span style="font-size:1.3rem;flex-shrink:0">⚠️</span>
  <div><strong>SMTP not configured.</strong> Emails won't send until you configure your mail server.
    <a href="settings.php" class="nl-warn-link">Configure SMTP in Settings →</a>
  </div>
</div>
<?php endif; ?>

<!-- Tabs -->
<div class="nl-tab-bar">
  <?php foreach(['subscribers'=>'👥 Subscribers','compose'=>'✏️ Compose &amp; Send','history'=>'📋 Send History'] as $t=>$label): ?>
  <a href="?tab=<?= $t ?>" class="nl-tab <?= $tab===$t?'nl-tab-active':'' ?>"><?= $label ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'subscribers'): ?>
<div class="admin-card">
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead><tr><th>#</th><th>Email Address</th><th>Subscribed At</th><th>Actions</th></tr></thead>
      <tbody>
        <?php $num=$offset+1; while($s=$subs->fetch_assoc()): ?>
        <tr>
          <td style="color:var(--ink-muted);font-size:0.82rem"><?= $num++ ?></td>
          <td style="color:var(--ink)"><?= htmlspecialchars($s['email']) ?></td>
          <td style="font-size:0.85rem;color:var(--ink-muted)"><?= date('M j, Y H:i', strtotime($s['subscribed_at'])) ?></td>
          <td><a href="?delete=<?= $s['id'] ?>" style="display:inline-flex;align-items:center;justify-content:center;padding:5px 14px;border-radius:7px;border:1.5px solid #e53e3e;color:#e53e3e;font-size:0.82rem;font-weight:600;text-decoration:none;white-space:nowrap;transition:background .15s,color .15s" onmouseover="this.style.background='#e53e3e';this.style.color='#fff'" onmouseout="this.style.background='transparent';this.style.color='#e53e3e'" data-confirm="Remove this subscriber?">Remove</a></td>
        </tr>
        <?php endwhile; ?>
        <?php if($total===0): ?><tr><td colspan="4" style="text-align:center;padding:48px;color:var(--ink-muted)">No subscribers yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if($pages>1): ?>
  <div style="padding:16px 24px;border-top:1px solid var(--border);display:flex;justify-content:center;gap:8px">
    <?php if($page>1): ?><a href="?tab=subscribers&page=<?=$page-1?>" class="btn btn-ghost btn-sm">‹ Prev</a><?php endif; ?>
    <span style="padding:6px 14px;font-size:0.88rem;color:var(--ink-muted)">Page <?=$page?>/<?=$pages?></span>
    <?php if($page<$pages): ?><a href="?tab=subscribers&page=<?=$page+1?>" class="btn btn-ghost btn-sm">Next ›</a><?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<?php elseif ($tab === 'compose'): ?>
<?php if ($send_result): ?>
  <?php if ($send_result['ok']): ?>
  <div class="nl-banner nl-banner-success">
    <div style="font-size:1.1rem;font-weight:700;margin-bottom:4px">✅ Newsletter Sent!</div>
    <div>Delivered to <strong><?= $send_result['sent'] ?></strong> subscriber<?= $send_result['sent']!=1?'s':'' ?>.
    <?= $send_result['failed']>0 ? '<span class="nl-failed">'.$send_result['failed'].' failed.</span>' : '' ?>
    </div>
    <?php if (!empty($send_result['log_error'])): ?>
    <div style="margin-top:8px;font-size:0.82rem;color:#92400e;background:#fffbeb;border:1px solid #f59e0b;border-radius:6px;padding:8px 12px">
      ⚠️ <strong>Send history not saved:</strong> <?= htmlspecialchars($send_result['log_error']) ?>
    </div>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <div class="nl-banner nl-banner-error">
    <strong>❌ Error:</strong> <?= htmlspecialchars($send_result['error']) ?>
  </div>
  <?php endif; ?>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 380px;gap:24px;align-items:start">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">✏️ Compose Email</div></div>
    <div class="admin-card-body">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="action" value="send_newsletter">
         <div class="form-group">
          <label class="form-label" style="display:flex;align-items:center;justify-content:space-between">
            <span>Subject Line</span>
            <span id="cnt_subject" style="font-size:0.76rem;font-weight:600;color:var(--ink-muted);font-family:var(--font-mono)">0/100</span>
          </label>
          <input type="text" name="nl_subject" id="nl_subject" class="form-input"
            placeholder="e.g. 📰 New post: Our latest article"
            maxlength="100" required
            oninput="
              var l=this.value.length,c=document.getElementById('cnt_subject');
              c.textContent=l+'/100';
              c.style.color=l>=100?'#e53e3e':l>=85?'#e65100':'var(--ink-muted)';
              c.style.fontWeight=l>=100?'800':'600';
            ">
          <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:4px">Max 100 characters</div>
        </div>
        <div class="form-group">
          <label class="form-label">Email Body</label>
          <textarea name="nl_body" id="nl_body" class="form-textarea" rows="14"
            placeholder="Write your newsletter here. HTML is supported.&#10;&#10;Example:&#10;<h2>New this week</h2>&#10;<p>Here are our latest posts...</p>"></textarea>
          <div style="font-size:0.8rem;color:var(--ink-muted);margin-top:4px">HTML supported. Content is automatically wrapped in a branded email template.</div>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap">
          <button type="submit" class="btn btn-primary" <?= !$smtp_ok?'disabled title="Configure SMTP first"':'' ?>
            onclick="return confirm('Send to all <?= number_format($total) ?> subscriber<?= $total!=1?'s':'' ?>?')">
            <i class="fa-solid fa-paper-plane"></i> Send to <?= number_format($total) ?> subscriber<?= $total!=1?'s':'' ?>
          </button>
          <button type="button" onclick="previewEmail()" class="btn btn-outline btn-sm">👁 Preview</button>
        </div>
      </form>
    </div>
  </div>

  <div style="display:flex;flex-direction:column;gap:16px">
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">⚡ Insert Recent Post</div></div>
      <div class="admin-card-body" style="display:flex;flex-direction:column;gap:8px">
        <?php $recent=$conn->query("SELECT title,slug,excerpt FROM posts WHERE status='published' ORDER BY created_at DESC LIMIT 6");
        $has=false; while($rp=$recent->fetch_assoc()): $has=true; ?>
       <button type="button" onclick='insertPost(<?= json_encode($rp,JSON_HEX_APOS) ?>)'
          style="text-align:left;background:var(--cream);border:1px solid var(--border);
                 border-radius:8px;padding:10px 14px;cursor:pointer;font-size:0.82rem;
                 color:var(--ink);transition:background .15s;width:100%;
                 white-space:normal;word-break:break-word;overflow-wrap:anywhere;
                 line-height:1.45;display:block"
           onmouseover="this.style.background='var(--pistachio-pale)';this.style.borderColor='var(--pistachio)'"
          onmouseout="this.style.background='var(--cream)';this.style.borderColor='var(--border)'">          📄 <?= htmlspecialchars($rp['title']) ?>
        </button>
        <?php endwhile; if(!$has): ?>
        <div style="color:var(--ink-muted);font-size:0.85rem">No published posts yet.</div>
        <?php endif; ?>
        <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:4px">Click to insert a post block into the email body.</div>
      </div>
    </div>

    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">📊 Status</div></div>
      <div class="admin-card-body" style="font-size:0.88rem;line-height:2">
        <div>📬 Subscribers: <strong><?= number_format($total) ?></strong></div>
        <div>⚙️ SMTP: <strong style="color:<?= $smtp_ok?'#16a34a':'#dc2626' ?>"><?= $smtp_ok?'✅ Ready':'❌ Not configured' ?></strong></div>
        <div>🤖 Auto-send: <strong><?= getSetting($conn,'newsletter_auto_send')==='1'?'✅ On':'⭕ Off' ?></strong></div>
        <?php if(!$smtp_ok): ?>
        <a href="settings.php" class="btn btn-outline btn-sm" style="margin-top:8px">Configure SMTP →</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php elseif ($tab === 'history'): ?>
<div class="admin-card">
  <?php if ($msg === 'send_deleted'): ?>
  <div style="margin-bottom:16px;padding:12px 16px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;color:#15803d;font-size:0.88rem;font-weight:600">✓ Send history entry deleted.</div>
  <?php endif; ?>
  <table class="admin-table">
    <thead><tr><th>Subject</th><th style="text-align:center">Sent</th><th style="text-align:center">Failed</th><th>Date</th><th style="text-align:center;width:60px">Delete</th></tr></thead>
    <tbody>
      <?php $has=false; while($s=$sends->fetch_assoc()): $has=true; ?>
      <tr>
        <td style="font-weight:600"><?= htmlspecialchars($s['subject']) ?></td>
        <td style="text-align:center;color:#16a34a;font-weight:600"><?= number_format($s['sent_count']) ?></td>
        <td style="text-align:center;color:<?= $s['failed_count']>0?'#dc2626':'var(--ink-muted)' ?>"><?= $s['failed_count'] ?></td>
        <td style="color:var(--ink-muted);font-size:0.85rem"><?= date('M j, Y H:i', strtotime($s['sent_at'])) ?></td>
        <td style="text-align:center">
          <a href="newsletter.php?tab=history&delete_send=<?= $s['id'] ?>"
             onclick="return confirm('Delete this send history entry?\nThis cannot be undone.')"
             title="Delete"
             style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:8px;background:#fff0f0;border:1px solid #fecaca;color:#dc2626;text-decoration:none;font-size:0.85rem;transition:all .15s"
             onmouseover="this.style.background='#fee2e2'" onmouseout="this.style.background='#fff0f0'">
            <i class="fa-solid fa-trash-can"></i>
          </a>
        </td>
      </tr>
      <?php endwhile; if(!$has): ?>
      <tr><td colspan="5" style="text-align:center;padding:48px;color:var(--ink-muted)">No emails sent yet.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- Preview modal -->
<div id="previewModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.55);z-index:9999;padding:40px 16px;overflow-y:auto">
  <div style="max-width:660px;margin:0 auto;background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 20px 60px rgba(0,0,0,0.3)">
    <div style="padding:16px 24px;border-bottom:1px solid #e5e7eb;display:flex;justify-content:space-between;align-items:center">
      <strong>📧 Email Preview</strong>
      <button onclick="document.getElementById('previewModal').style.display='none'" style="background:none;border:none;font-size:1.4rem;cursor:pointer;color:#6b7280;line-height:1">×</button>
    </div>
     <iframe id="previewFrame" style="width:100%;height:620px;border:none;overflow-x:hidden"></iframe>  </div>
</div>

<script>
function insertPost(post) {
  var ta  = document.getElementById('nl_body');
  var url = '<?= SITE_URL ?>/post.php?slug=' + encodeURIComponent(post.slug);
  /*
   * href is kept so the button looks realistic in the preview,
   * but onclick="return false" blocks any navigation attempt.
   */
  ta.value +=
    '\n<h2 style="font-size:20px;color:#111;margin:24px 0 8px">' + post.title + '</h2>'
    + (post.excerpt
        ? '<p style="color:#6b7280;font-size:14px;line-height:1.7;margin:0 0 12px">' + post.excerpt + '</p>'
        : '')
    + '<a href="' + url + '" onclick="return false"'
    + ' style="display:inline-block;background:#4a7a4a;color:#fff;padding:10px 24px;'
    + 'border-radius:100px;font-size:14px;font-weight:600;text-decoration:none;cursor:default">'
    + 'Read More \u2192</a>\n'
    + '<hr style="border:none;border-top:1px solid #e5e7eb;margin:20px 0">\n';
  ta.focus();
}

function previewEmail() {
  var body = document.getElementById('nl_body').value;

  /*
   * guardScript is injected into the iframe's <head>.
   * It captures ALL click and submit events at the document level (capture phase),
   * calling preventDefault() + stopImmediatePropagation() before any handler runs.
   * This makes every link and button in the preview completely inert —
   * visual-only, no navigation, no form submission.
   * A small injected <style> also sets cursor:default on interactive elements
   * so they don't show a pointer hand that implies clickability.
   */
  var guardScript = [
    '<script>',
    '(function(){',
    '  function lock(e){e.preventDefault();e.stopImmediatePropagation();}',
    '  document.addEventListener("click",  lock, true);',
    '  document.addEventListener("submit", lock, true);',
    '  document.addEventListener("DOMContentLoaded",function(){',
    '    var s=document.createElement("style");',
     '    s.textContent="a,button,input[type=submit],input[type=button]"',
    '      +"{cursor:default!important;pointer-events:auto!important}"',
    '      +"body,td,p,div{word-break:break-word!important;overflow-wrap:anywhere!important;white-space:pre-wrap!important}";',
    '    document.head.appendChild(s);',
    '  });',
    '})();',
    '<\/script>'
  ].join('');

  var html =
    '<!DOCTYPE html><html><head><meta charset="UTF-8">'
    + guardScript
    + '</head>'
    + '<body style="margin:0;padding:0;background:#f0f2f0;font-family:Helvetica,Arial,sans-serif">'
    + '<table width="100%" cellpadding="0" cellspacing="0" style="background:#f0f2f0;padding:40px 0">'
    + '<tr><td align="center" style="padding:0 16px">'
    + '<table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%">'

    /* ── Header ── */
    + '<tr><td style="background:#1e3a1e;border-radius:12px 12px 0 0;padding:32px 40px;text-align:center">'
    + '<span style="color:#fff;font-size:22px;font-weight:700">\u25cf <?= addslashes(siteName()) ?></span>'
    + '</td></tr>'

    /* ── Body ── */
    + '<tr><td style="background:#fff;padding:44px 48px;border:1px solid #e2e8e2;border-top:none;'
    + 'word-break:break-word;overflow-wrap:anywhere;white-space:pre-wrap;'
    + 'font-size:15px;line-height:1.7;color:#1a1a1a;max-width:600px">'
    + body
    + '</td></tr>'

    /* ── Footer ── */
    + '<tr><td style="background:#f8faf8;padding:24px 48px;border:1px solid #e2e8e2;border-top:none;'
    + 'border-radius:0 0 12px 12px;text-align:center">'
    + '<p style="margin:0;font-size:13px;color:#6b7280">'
    + '\u00a9 <?= date('Y') ?> <?= addslashes(siteName()) ?>. All rights reserved.</p>'
    + '<p style="margin:8px 0 0;font-size:12px;color:#9ca3af">'
    + "Don\u2019t want these emails? "
    + '<a href="#" style="color:#6b7280">Unsubscribe</a>'
    + '</p></td></tr>'

    + '</table></td></tr></table>'
    + '</body></html>';

  document.getElementById('previewFrame').srcdoc = html;
  document.getElementById('previewModal').style.display = 'block';
}
</script>

<?php require_once __DIR__ . '/footer.php'; ?>