<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/mailer.php';
$admin_page = 'messages';
$admin_title = 'Contact Messages';
if(!isAdmin()) { echo '<div class="alert alert-error">Admin access required.</div>'; require_once __DIR__.'/footer.php'; exit; }

// Create reply history table if not exists
$conn->query("CREATE TABLE IF NOT EXISTS message_replies (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    msg_id      INT DEFAULT 0,
    to_email    VARCHAR(200),
    to_name     VARCHAR(150),
    subject     VARCHAR(300),
    body        TEXT,
    sent_by     VARCHAR(150),
    sent_at     DATETIME DEFAULT CURRENT_TIMESTAMP
)");

if(isset($_GET['delete'])) {
    $conn->query("DELETE FROM contact_messages WHERE id=".(int)$_GET['delete']);
    frameRedirect('messages.php?msg=deleted');
}

// Delete reply history entry
if(isset($_GET['delete_reply'])) {
    $conn->query("DELETE FROM message_replies WHERE id=".(int)$_GET['delete_reply']);
    frameRedirect('messages.php?tab=replies&msg=reply_deleted');
}

// ── Handle SMTP reply POST ───────────────────────────────────────────────────
$reply_result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reply_to_email'])) {
    $to_email  = trim($_POST['reply_to_email'] ?? '');
    $to_name   = trim($_POST['reply_to_name'] ?? '');
    $subject   = trim($_POST['reply_subject'] ?? '');
    $body_text = trim($_POST['reply_body'] ?? '');
    $msg_id    = (int)($_POST['msg_id'] ?? 0);

    if ($to_email && $subject && $body_text) {
        $html_body = '<div style="font-family:sans-serif;font-size:15px;line-height:1.7;color:#333">'
            . nl2br(htmlspecialchars($body_text)) . '</div>';
        $sent = smtpSendEmail($conn, $to_email, $to_name, $subject, emailTemplate($subject, $html_body));
        if (is_array($sent) ? $sent['ok'] : $sent === true) {
            // Save to reply history
            $se = $conn->real_escape_string($to_email);
            $sn = $conn->real_escape_string($to_name);
            $ss = $conn->real_escape_string($subject);
            $sb = $conn->real_escape_string($body_text);
            $sender = $conn->real_escape_string($_SESSION['name'] ?? 'Admin');
            $conn->query("INSERT INTO message_replies (msg_id,to_email,to_name,subject,body,sent_by) VALUES ($msg_id,'$se','$sn','$ss','$sb','$sender')");
            $reply_result = ['ok' => true];
        } else {
            $error_detail = is_array($sent) ? ($sent['error'] ?? 'Unknown error') : (string)$sent;
            $reply_result = ['ok' => false, 'msg' => $error_detail];
        }
    } else {
        $reply_result = ['ok' => false, 'msg' => 'Please fill in all fields.'];
    }
    if ($msg_id) header("Location: messages.php?view=$msg_id&reply_sent=" . ($reply_result['ok'] ? '1' : '0') . (!$reply_result['ok'] ? '&err='.urlencode($reply_result['msg']??'') : ''));
    else         header("Location: messages.php?reply_sent=" . ($reply_result['ok'] ? '1' : '0'));
    exit;
}

// ── Safe to output HTML now ──────────────────────────────────────────────
require_once __DIR__ . '/header.php';

$msg      = $_GET['msg'] ?? '';
$tab      = $_GET['tab'] ?? 'inbox';
$view     = isset($_GET['view']) ? $conn->query("SELECT * FROM contact_messages WHERE id=".(int)$_GET['view'])->fetch_assoc() : null;
if ($view) {
    foreach (['name','subject','message'] as $f) {
        if (isset($view[$f])) $view[$f] = html_entity_decode($view[$f], ENT_QUOTES|ENT_HTML5, 'UTF-8');
    }
}
$per_page = 20; $page = max(1,(int)($_GET['page']??1)); $offset = ($page-1)*$per_page;
$total    = $conn->query("SELECT COUNT(*) as c FROM contact_messages")->fetch_assoc()['c'];
$total_pages = ceil($total/$per_page);
$messages = $conn->query("SELECT * FROM contact_messages ORDER BY created_at DESC LIMIT $per_page OFFSET $offset");

// Reply history
$replies_total = $conn->query("SELECT COUNT(*) as c FROM message_replies")->fetch_assoc()['c'];
$replies       = $conn->query("SELECT r.*, cm.subject as orig_subject FROM message_replies r LEFT JOIN contact_messages cm ON r.msg_id=cm.id ORDER BY r.sent_at DESC LIMIT 50");
?>

<?php if($msg==='deleted'): ?><div class="alert alert-success">✅ Message deleted.</div><?php endif; ?>
<?php if($msg==='reply_deleted'): ?><div class="alert alert-success">✅ Reply history entry deleted.</div><?php endif; ?>
<?php if(($_GET['reply_sent']??'')==='1'): ?><div class="alert alert-success">✅ Reply sent and saved to history!</div><?php endif; ?>
<?php if(($_GET['reply_sent']??'')==='0'): ?><div class="alert alert-error">❌ Failed to send reply. <?= htmlspecialchars($_GET['err'] ?? 'Check SMTP settings.') ?></div><?php endif; ?>

<div class="admin-page-header">
  <div>
    <h1 class="admin-page-title">Contact Messages</h1>
    <p class="admin-page-subtitle"><?= number_format($total) ?> message<?= $total!=1?'s':'' ?> · <?= number_format($replies_total) ?> repl<?= $replies_total!=1?'ies':'y'?> sent</p>
  </div>
</div>

<!-- Tabs -->
<div style="display:flex;gap:8px;margin-bottom:20px">
  <a href="messages.php" class="btn <?= $tab==='inbox'?'btn-primary':'btn-ghost' ?>" style="<?= $tab==='inbox'?'':'border:1px solid var(--border)' ?>">
    📥 Inbox <span style="background:<?= $tab==='inbox'?'rgba(255,255,255,.25)':'var(--pistachio-light)' ?>;color:<?= $tab==='inbox'?'#fff':'var(--pistachio-dark)' ?>;padding:1px 8px;border-radius:100px;font-size:0.78rem;margin-left:4px"><?= $total ?></span>
  </a>
  <a href="messages.php?tab=replies" class="btn <?= $tab==='replies'?'btn-primary':'btn-ghost' ?>" style="<?= $tab==='replies'?'':'border:1px solid var(--border)' ?>">
    📤 Reply History <span style="background:<?= $tab==='replies'?'rgba(255,255,255,.25)':'var(--pistachio-light)' ?>;color:<?= $tab==='replies'?'#fff':'var(--pistachio-dark)' ?>;padding:1px 8px;border-radius:100px;font-size:0.78rem;margin-left:4px"><?= $replies_total ?></span>
  </a>
</div>

<?php if($view): ?>
<div class="admin-card" style="margin-bottom:24px">
  <div class="admin-card-header">
    <div class="admin-card-title">📨 <?= htmlspecialchars($view['subject']) ?></div>
    <a href="messages.php" class="btn btn-ghost btn-sm">← Back to list</a>
  </div>
  <div class="admin-card-body">
    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:24px;padding-bottom:20px;border-bottom:1px solid var(--border)">
      <div><div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ink-muted);margin-bottom:4px">From</div><div style="font-weight:600"><?= htmlspecialchars($view['name']) ?></div></div>
      <div><div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ink-muted);margin-bottom:4px">Email</div><a href="mailto:<?= htmlspecialchars($view['email']) ?>" style="color:var(--pistachio-dark)"><?= htmlspecialchars($view['email']) ?></a></div>
      <div><div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ink-muted);margin-bottom:4px">Date</div><div><?= date('M j, Y H:i', strtotime($view['created_at'])) ?></div></div>
    </div>
    <p style="line-height:1.8;font-size:1rem;white-space:pre-wrap"><?= htmlspecialchars($view['message']) ?></p>
    <div style="margin-top:24px;display:flex;gap:10px">
      <button type="button" class="btn btn-primary" onclick="openReplyModal(
        '<?= addslashes(htmlspecialchars($view['email'])) ?>',
        '<?= addslashes(htmlspecialchars($view['name'])) ?>',
        'Re: <?= addslashes(htmlspecialchars($view['subject'])) ?>',
        <?= $view['id'] ?>
      )"><i class="fa-solid fa-reply"></i> Reply via Email</button>
      <a href="?delete=<?= $view['id'] ?>&_frame=1" class="btn btn-danger btn-sm" data-confirm="Delete this message?">Delete</a>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if($tab === 'inbox'): ?>
<div class="admin-card">
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead><tr><th>Name</th><th>Email</th><th>Subject</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        <?php while($m=$messages->fetch_assoc()):
    foreach (['name','subject','message'] as $_f) {
        if (isset($m[$_f])) $m[$_f] = html_entity_decode($m[$_f], ENT_QUOTES|ENT_HTML5, 'UTF-8');
    }
?>
        <tr>
          <td style="font-weight:600;font-size:0.9rem"><?= htmlspecialchars($m['name']) ?></td>
          <td style="font-size:0.85rem"><a href="mailto:<?= htmlspecialchars($m['email']) ?>" style="color:var(--pistachio-dark)"><?= htmlspecialchars($m['email']) ?></a></td>
          <td style="font-size:0.88rem"><?= htmlspecialchars($m['subject']) ?></td>
          <td style="font-size:0.82rem;color:var(--ink-muted)"><span class="live-time" data-time="<?= $m['created_at'] ?>"><?= timeAgo($m['created_at']) ?></span></td>
          <td>
            <div class="table-actions">
              <a href="?view=<?= $m['id'] ?>&_frame=1" class="action-link" title="Read"><i class="fa-solid fa-eye"></i></a>
              <button type="button" class="action-link" title="Reply" onclick="openReplyModal('<?= addslashes(htmlspecialchars($m['email'])) ?>','<?= addslashes(htmlspecialchars($m['name'])) ?>','Re: <?= addslashes(htmlspecialchars($m['subject'])) ?>',<?= $m['id'] ?>)" style="background:none;border:none;cursor:pointer;padding:0"><i class="fa-solid fa-reply"></i></button>
              <a href="?delete=<?= $m['id'] ?>&_frame=1" class="action-link delete-link" data-confirm="Delete message from <?= addslashes($m['name']) ?>?" title="Delete"><i class="fa-solid fa-trash"></i></a>
            </div>
          </td>
        </tr>
        <?php endwhile; ?>
        <?php if($total===0): ?><tr><td colspan="5" style="text-align:center;padding:48px;color:var(--ink-muted)">📭 No messages yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if($total_pages>1): ?>
  <div style="padding:16px 24px;border-top:1px solid var(--border);display:flex;justify-content:center;gap:8px">
    <?php if($page>1): ?><a href="?page=<?=$page-1?>&_frame=1" class="btn btn-ghost btn-sm">‹ Prev</a><?php endif; ?>
    <span style="padding:6px 14px;font-size:0.88rem;color:var(--ink-muted)">Page <?=$page?>/<?=$total_pages?></span>
    <?php if($page<$total_pages): ?><a href="?page=<?=$page+1?>&_frame=1" class="btn btn-ghost btn-sm">Next ›</a><?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<?php elseif($tab === 'replies'): ?>
<!-- ── Reply History Tab ─────────────────────────────────────────────────── -->
<div class="admin-card">
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead>
        <tr>
          <th>Sent To</th>
          <th>Email</th>
          <th>Subject</th>
          <th>Preview</th>
          <th>Sent By</th>
          <th>Date</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if($replies_total === 0): ?>
        <tr><td colspan="7" style="text-align:center;padding:48px;color:var(--ink-muted)">📤 No replies sent yet.</td></tr>
        <?php else: ?>
        <?php while($r = $replies->fetch_assoc()): ?>
        <tr>
          <td style="font-weight:600;font-size:0.9rem"><?= htmlspecialchars($r['to_name']) ?></td>
          <td style="font-size:0.85rem"><span style="color:var(--pistachio-dark)"><?= htmlspecialchars($r['to_email']) ?></span></td>
          <td style="font-size:0.88rem"><?= htmlspecialchars(mb_substr($r['subject'], 0, 40)) ?><?= strlen($r['subject'])>40?'…':'' ?></td>
          <td style="font-size:0.82rem;color:var(--ink-muted);max-width:220px">
            <span style="display:block;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;max-width:220px">
              <?= htmlspecialchars(mb_substr($r['body'], 0, 80)) ?>…
            </span>
          </td>
          <td style="font-size:0.82rem">
            <span style="background:var(--pistachio-light);color:var(--pistachio-dark);padding:2px 10px;border-radius:100px;font-size:0.78rem">
              <?= htmlspecialchars($r['sent_by']) ?>
            </span>
          </td>
          <td style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap">
            <span class="live-time" data-time="<?= $r['sent_at'] ?>"><?= timeAgo($r['sent_at']) ?></span><br>
            <span style="font-size:0.75rem"><?= date('M j, Y H:i', strtotime($r['sent_at'])) ?></span>
          </td>
          <td>
            <div class="table-actions" style="display:flex;gap:8px;align-items:center">
              <button type="button" class="action-link" title="View full reply"
                onclick="viewReply(<?= htmlspecialchars(json_encode($r['to_name'])) ?>,<?= htmlspecialchars(json_encode($r['to_email'])) ?>,<?= htmlspecialchars(json_encode($r['subject'])) ?>,<?= htmlspecialchars(json_encode($r['body'])) ?>,<?= htmlspecialchars(json_encode(date('M j, Y H:i', strtotime($r['sent_at'])))) ?>)"
                style="background:none;border:none;cursor:pointer;padding:0">
                <i class="fa-solid fa-eye"></i>
              </button>
              <a href="?tab=replies&delete_reply=<?= $r['id'] ?>&_frame=1" class="action-link delete-link" data-confirm="Delete this reply record?" title="Delete">
                <i class="fa-solid fa-trash"></i>
              </a>
            </div>
          </td>
        </tr>
        <?php endwhile; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- ── View Reply Modal ─────────────────────────────────────────────────── -->
<div id="viewReplyModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:9999;align-items:center;justify-content:center">
  <div style="background:#fff;border-radius:16px;width:100%;max-width:620px;margin:20px;box-shadow:0 20px 60px rgba(0,0,0,.2);max-height:85vh;overflow-y:auto">
    <div style="padding:18px 24px;border-bottom:1px solid #eee;display:flex;justify-content:space-between;align-items:center;position:sticky;top:0;background:#fff;z-index:1">
      <h3 style="margin:0;font-size:1.05rem">📤 Sent Reply</h3>
      <button onclick="closeViewReply()" style="background:none;border:none;font-size:1.4rem;cursor:pointer;color:#888">×</button>
    </div>
    <div id="viewReplyBody"></div>
  </div>
</div>

<!-- ── Reply Modal ──────────────────────────────────────────────────────── -->
<div id="replyModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:9999;align-items:center;justify-content:center">
  <div style="background:#fff;border-radius:16px;width:100%;max-width:560px;margin:20px;box-shadow:0 20px 60px rgba(0,0,0,.2)">
    <div style="padding:20px 24px;border-bottom:1px solid #eee;display:flex;justify-content:space-between;align-items:center">
      <h3 style="margin:0;font-size:1.1rem">✉️ Reply to Message</h3>
      <button onclick="closeReplyModal()" style="background:none;border:none;font-size:1.4rem;cursor:pointer;color:#888">×</button>
    </div>
    <form method="POST" style="padding:24px">
      <input type="hidden" name="msg_id" id="replyMsgId">
      <input type="hidden" name="reply_to_name" id="replyToName">

      <div style="margin-bottom:14px">
        <label style="display:block;font-size:0.82rem;font-weight:600;margin-bottom:5px;color:#555">TO</label>
        <input type="email" name="reply_to_email" id="replyToEmail" readonly
          style="width:100%;padding:9px 12px;border:1px solid #ddd;border-radius:8px;background:#f9f9f9;font-size:0.92rem;box-sizing:border-box">
      </div>

      <div style="margin-bottom:14px">
        <label style="display:block;font-size:0.82rem;font-weight:600;margin-bottom:5px;color:#555">SUBJECT</label>
        <input type="text" name="reply_subject" id="replySubject"
          style="width:100%;padding:9px 12px;border:1px solid #ddd;border-radius:8px;font-size:0.92rem;box-sizing:border-box">
      </div>

      <div style="margin-bottom:20px">
        <label style="display:block;font-size:0.82rem;font-weight:600;margin-bottom:5px;color:#555">MESSAGE</label>
        <textarea name="reply_body" id="replyBody" rows="6"
          style="width:100%;padding:9px 12px;border:1px solid #ddd;border-radius:8px;font-size:0.92rem;resize:vertical;box-sizing:border-box"></textarea>
      </div>

      <div style="display:flex;gap:10px;justify-content:flex-end">
        <button type="button" onclick="closeReplyModal()" style="padding:9px 20px;border:1px solid #ddd;border-radius:8px;background:#fff;cursor:pointer">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Send Reply</button>
      </div>
    </form>
  </div>
</div>

<script>
// ── Live relative time updater ──────────────────────────────────────────────
function jsTimeAgo(dateStr) {
  var s = Math.floor((Date.now() - new Date(dateStr.replace(' ', 'T'))) / 1000);
  if (s < 5)      return 'just now';
  if (s < 60)     return s + ' sec ago';
  if (s < 3600)   return Math.floor(s / 60) + ' min ago';
  if (s < 86400)  return Math.floor(s / 3600) + ' hr ago';
  if (s < 172800) return 'yesterday';
  if (s < 604800) return Math.floor(s / 86400) + ' days ago';
  if (s < 2592000)return Math.floor(s / 604800) + ' weeks ago';
  return Math.floor(s / 2592000) + ' months ago';
}
function updateLiveTimes() {
  document.querySelectorAll('.live-time[data-time]').forEach(function(el) {
    el.textContent = jsTimeAgo(el.getAttribute('data-time'));
  });
}
updateLiveTimes();
setInterval(updateLiveTimes, 30000); // refresh every 30 seconds
</script>

<script>
function viewReply(name, email, subject, body, date) {
  var html = '<div style="padding:24px">'
    + '<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px;margin-bottom:20px;padding-bottom:16px;border-bottom:1px solid #eee">'
    + '<div><div style="font-size:0.75rem;font-weight:600;color:#888;margin-bottom:3px">TO</div><div style="font-weight:600">'+name+'</div></div>'
    + '<div><div style="font-size:0.75rem;font-weight:600;color:#888;margin-bottom:3px">EMAIL</div><div style="color:#5b7e5b">'+email+'</div></div>'
    + '<div><div style="font-size:0.75rem;font-weight:600;color:#888;margin-bottom:3px">DATE</div><div>'+date+'</div></div>'
    + '</div>'
    + '<div style="font-size:0.82rem;font-weight:600;color:#888;margin-bottom:6px">SUBJECT</div>'
    + '<div style="margin-bottom:16px;font-weight:500">'+subject+'</div>'
    + '<div style="font-size:0.82rem;font-weight:600;color:#888;margin-bottom:8px">MESSAGE</div>'
    + '<div style="background:#f9f9f9;border-radius:8px;padding:16px;line-height:1.8;white-space:pre-wrap;font-size:0.92rem">'+body+'</div>'
    + '</div>';
  document.getElementById('viewReplyBody').innerHTML = html;
  document.getElementById('viewReplyModal').style.display = 'flex';
}
function closeViewReply() { document.getElementById('viewReplyModal').style.display = 'none'; }
document.getElementById('viewReplyModal').addEventListener('click', function(e){ if(e.target===this) closeViewReply(); });

function openReplyModal(email, name, subject, msgId) {
  document.getElementById('replyToEmail').value  = email;
  document.getElementById('replyToName').value   = name;
  document.getElementById('replySubject').value  = subject;
  document.getElementById('replyMsgId').value    = msgId;
  document.getElementById('replyBody').value     = '';
  var modal = document.getElementById('replyModal');
  modal.style.display = 'flex';
  setTimeout(function(){ document.getElementById('replyBody').focus(); }, 100);
}
function closeReplyModal() {
  document.getElementById('replyModal').style.display = 'none';
}
document.getElementById('replyModal').addEventListener('click', function(e) {
  if (e.target === this) closeReplyModal();
});
</script>

<?php require_once __DIR__ . '/footer.php'; ?>