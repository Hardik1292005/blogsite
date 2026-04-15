<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/mailer.php';
$admin_page = 'messages';
$admin_title = 'Contact Messages';
if(!isAdmin()) { echo '<div class="alert alert-error">Admin access required.</div>'; require_once __DIR__.'/footer.php'; exit; }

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
if(isset($_GET['delete_reply'])) {
    $conn->query("DELETE FROM message_replies WHERE id=".(int)$_GET['delete_reply']);
    frameRedirect('messages.php?tab=replies&msg=reply_deleted');
}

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

$replies_total = $conn->query("SELECT COUNT(*) as c FROM message_replies")->fetch_assoc()['c'];
$replies       = $conn->query("SELECT r.*, cm.subject as orig_subject FROM message_replies r LEFT JOIN contact_messages cm ON r.msg_id=cm.id ORDER BY r.sent_at DESC LIMIT 50");
?>

<style>
/* ══════════════════════════════════════════════════════════════════
   TEXT OVERFLOW FIX — applied globally to this page
   All long content (subject, message body, email, preview) wraps
   into multiple lines instead of expanding the table horizontally.
═══════════════════════════════════════════════════════════════════ */
.msg-wrap-cell {
    word-break: break-word;
    overflow-wrap: anywhere;
    white-space: normal;
    max-width: 0;       /* works with table-layout:fixed to enforce width */
    min-width: 80px;
}

/* Subject column — truncate at 2 lines in the inbox table */
.msg-subject-cell {
    word-break: break-word;
    overflow-wrap: anywhere;
    white-space: normal;
    max-width: 280px;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    line-height: 1.45;
}

/* Message body in the detail card — full wrap, no horizontal scroll */
.msg-body-text {
    line-height: 1.8;
    font-size: 1rem;
    white-space: pre-wrap;
    word-break: break-word;
    overflow-wrap: anywhere;
    color: var(--ink);
    max-width: 100%;
}

/* ── Shared modal shell ──────────────────────────────────────────── */
.msg-modal-shell {
    background: #ffffff;
    border-radius: 16px;
    box-shadow: 0 20px 60px rgba(0,0,0,.2);
}
.msg-modal-header {
    padding: 20px 24px;
    border-bottom: 1px solid #e5e7eb;
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.msg-modal-header h3 { margin:0; font-size:1.1rem; color:#111827; }
.msg-modal-close { background:none; border:none; font-size:1.4rem; cursor:pointer; color:#6b7280; line-height:1; padding:0 4px; transition:color .15s; }
.msg-modal-close:hover { color:#111827; }

/* ── Form labels ─────────────────────────────────────────────────── */
.msg-field-label {
    display: block;
    font-size: 0.78rem;
    font-weight: 700;
    letter-spacing: .06em;
    text-transform: uppercase;
    margin-bottom: 5px;
    color: #6b7280;
}

/* ── Text inputs inside modal ────────────────────────────────────── */
.msg-input {
    width: 100%;
    padding: 9px 12px;
    border: 1.5px solid #e5e7eb;
    border-radius: 8px;
    font-size: 0.92rem;
    box-sizing: border-box;
    background: #f9fafb;
    color: #111827;
    transition: border-color .15s, background .15s;
    font-family: inherit;
    /* KEY: allow typed/pasted long strings to wrap inside the input */
    word-break: break-word;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}
.msg-input:focus { outline:none; border-color:var(--pistachio-dark,#3a6b3a); background:#fff; }
.msg-input[readonly] { background:#f3f4f6; color:#374151; cursor:default; }
textarea.msg-input { resize: vertical; }

/* ── View-reply info grid ────────────────────────────────────────── */
.msg-meta-grid {
    display: grid;
    grid-template-columns: 1fr 1fr 1fr;
    gap: 12px;
    margin-bottom: 20px;
    padding-bottom: 16px;
    border-bottom: 1px solid #e5e7eb;
}
.msg-meta-label { font-size:0.75rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#6b7280; margin-bottom:3px; }
.msg-meta-value      { font-weight:600; color:#111827; word-break:break-word; overflow-wrap:anywhere; }
.msg-meta-value-link { color:#4a7c4a; word-break:break-all; }
.msg-meta-value-date { color:#374151; }

/* ── Message body preview box in modal ───────────────────────────── */
.msg-body-box {
    background: #f9fafb;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    padding: 16px;
    line-height: 1.8;
    /* *** FIX: was white-space:pre-wrap with no break — now wraps *** */
    white-space: pre-wrap;
    word-break: break-word;
    overflow-wrap: anywhere;
    font-size: 0.92rem;
    color: #111827;
    max-width: 100%;
    overflow-x: hidden;   /* never spill horizontally */
}

/* ── Subject value line in modal ─────────────────────────────────── */
.vr-subject-value {
    margin-bottom: 16px;
    font-weight: 500;
    color: inherit;
    word-break: break-word;
    overflow-wrap: anywhere;
    white-space: normal;
}

/* ── Cancel button in modal ──────────────────────────────────────── */
.msg-cancel-btn {
    padding: 9px 20px;
    border: 1.5px solid #e5e7eb;
    border-radius: 8px;
    background: #fff;
    color: #374151;
    font-size: 0.92rem;
    font-family: inherit;
    cursor: pointer;
    transition: background .15s, border-color .15s;
}
.msg-cancel-btn:hover { background:#f3f4f6; border-color:#d1d5db; }

/* ══════════════════════════════════════════════════════════════════
   DARK MODE OVERRIDES
═══════════════════════════════════════════════════════════════════ */
[data-theme="dark"] .msg-modal-shell   { background:#1e2330 !important; box-shadow:0 20px 60px rgba(0,0,0,.55) !important; }
[data-theme="dark"] .msg-modal-header  { border-bottom-color:var(--border,#2e3447) !important; }
[data-theme="dark"] .msg-modal-header h3 { color:var(--ink,#e8ecf0) !important; }
[data-theme="dark"] .msg-modal-close   { color:var(--ink-muted,#8a99ab) !important; }
[data-theme="dark"] .msg-modal-close:hover { color:var(--ink,#e8ecf0) !important; }
[data-theme="dark"] .msg-field-label   { color:var(--ink-muted,#8a99ab) !important; }
[data-theme="dark"] .msg-meta-label    { color:var(--ink-muted,#8a99ab) !important; }
[data-theme="dark"] .msg-meta-value    { color:var(--ink,#e8ecf0) !important; }
[data-theme="dark"] .msg-meta-value-link { color:#6ee7a0 !important; }
[data-theme="dark"] .msg-meta-value-date { color:var(--ink-muted,#8a99ab) !important; }
[data-theme="dark"] .msg-meta-grid     { border-bottom-color:var(--border,#2e3447) !important; }
[data-theme="dark"] .msg-input         { background:#151822 !important; border-color:var(--border,#2e3447) !important; color:var(--ink,#e8ecf0) !important; }
[data-theme="dark"] .msg-input:focus   { border-color:var(--pistachio-dark,#4a8c4a) !important; background:#0f1117 !important; }
[data-theme="dark"] .msg-input[readonly] { background:#181c26 !important; color:var(--ink-muted,#8a99ab) !important; }
[data-theme="dark"] .msg-input::placeholder { color:var(--ink-faint,#4b5563) !important; }
[data-theme="dark"] .msg-body-box       { background:#151822 !important; border-color:var(--border,#2e3447) !important; color:var(--ink,#e8ecf0) !important; }
[data-theme="dark"] .msg-body-text      { color:var(--ink,#e8ecf0); }
[data-theme="dark"] .msg-cancel-btn     { background:#1e2330 !important; border-color:var(--border,#2e3447) !important; color:var(--ink-muted,#8a99ab) !important; }
[data-theme="dark"] .msg-cancel-btn:hover { background:#151822 !important; border-color:#4b5563 !important; color:var(--ink,#e8ecf0) !important; }
[data-theme="dark"] .vr-section-label  { color:var(--ink-muted,#8a99ab) !important; }
[data-theme="dark"] .vr-subject-value  { color:var(--ink,#e8ecf0) !important; }
</style>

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
    <!-- Subject in card header also needs word-break -->
    <div class="admin-card-title" style="word-break:break-word;overflow-wrap:anywhere;white-space:normal;min-width:0;flex:1">
      📨 <?= htmlspecialchars($view['subject']) ?>
    </div>
    <a href="messages.php" class="btn btn-ghost btn-sm" style="flex-shrink:0">← Back to list</a>
  </div>
  <div class="admin-card-body">
    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:24px;padding-bottom:20px;border-bottom:1px solid var(--border)">
      <div>
        <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ink-muted);margin-bottom:4px">From</div>
        <div style="font-weight:600;color:var(--ink);word-break:break-word;overflow-wrap:anywhere"><?= htmlspecialchars($view['name']) ?></div>
      </div>
      <div>
        <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ink-muted);margin-bottom:4px">Email</div>
        <a href="mailto:<?= htmlspecialchars($view['email']) ?>" style="color:var(--pistachio-dark);word-break:break-all;overflow-wrap:anywhere"><?= htmlspecialchars($view['email']) ?></a>
      </div>
      <div>
        <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.08em;color:var(--ink-muted);margin-bottom:4px">Date</div>
        <div style="color:var(--ink)"><?= date('M j, Y H:i', strtotime($view['created_at'])) ?></div>
      </div>
    </div>
    <!-- Message body: pre-wrap + word-break so long strings wrap naturally -->
    <p class="msg-body-text"><?= htmlspecialchars($view['message']) ?></p>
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
    <!--
      TABLE LAYOUT FIX:
      table-layout:fixed + explicit column widths prevent any cell from
      expanding the table. All text cells use word-break/overflow-wrap
      so long unspaced strings wrap instead of pushing other columns out.
    -->
    <table class="admin-table" style="table-layout:fixed;width:100%;min-width:unset">
  <colgroup>
    <col style="width:15%">  <!-- Name -->
    <col style="width:20%">  <!-- Email -->
    <col style="width:35%">  <!-- Subject -->
    <col style="width:13%">  <!-- Date -->
    <col style="width:17%">  <!-- Actions -->
  </colgroup>
      <thead>
        <tr>
          <th>Name</th>
          <th>Email</th>
          <th>Subject</th>
          <th>Date</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php while($m=$messages->fetch_assoc()):
          foreach (['name','subject','message'] as $_f) {
              if (isset($m[$_f])) $m[$_f] = html_entity_decode($m[$_f], ENT_QUOTES|ENT_HTML5, 'UTF-8');
          }
        ?>
        <tr>
          <!-- Name: wrap on space boundaries -->
          <td style="font-weight:600;font-size:0.9rem;word-break:break-word;overflow-wrap:anywhere;white-space:normal;vertical-align:middle">
            <?= htmlspecialchars($m['name']) ?>
          </td>
          <!-- Email: break on @ / . characters -->
          <td style="font-size:0.85rem;word-break:break-all;overflow-wrap:anywhere;white-space:normal;vertical-align:middle">
            <a href="mailto:<?= htmlspecialchars($m['email']) ?>" style="color:var(--pistachio-dark)"><?= htmlspecialchars($m['email']) ?></a>
          </td>
          <!-- Subject: hard-clamp to 2 lines, force-break any unspaced string -->
<td style="font-size:0.88rem;vertical-align:middle;max-width:0">
  <div style="
    word-break: break-all;
    overflow-wrap: anywhere;
    white-space: normal;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    line-height: 1.5;
    max-width: 100%;
  "><?= htmlspecialchars($m['subject']) ?></div>
</td>
          <!-- Date -->
          <td style="font-size:0.82rem;color:var(--ink-muted);vertical-align:middle">
    <span class="live-time" data-time="<?= $m['created_at'] ?>"><?= timeAgo($m['created_at']) ?></span><br>
    <span style="font-size:0.72rem"><?= date('M j, Y H:i', strtotime($m['created_at'])) ?></span>
</td>
          <!-- Actions -->
          <td style="vertical-align:middle">
            <div class="table-actions">
              <a href="?view=<?= $m['id'] ?>&_frame=1" class="action-link" title="Read"><i class="fa-solid fa-eye"></i></a>
              <button type="button" class="action-link" title="Reply"
                onclick="openReplyModal('<?= addslashes(htmlspecialchars($m['email'])) ?>','<?= addslashes(htmlspecialchars($m['name'])) ?>','Re: <?= addslashes(htmlspecialchars($m['subject'])) ?>',<?= $m['id'] ?>)"
                style="background:none;border:none;cursor:pointer;padding:0">
                <i class="fa-solid fa-reply"></i>
              </button>
              <a href="?delete=<?= $m['id'] ?>&_frame=1" class="action-link delete-link"
                data-confirm="Delete message from <?= addslashes($m['name']) ?>?" title="Delete">
                <i class="fa-solid fa-trash"></i>
              </a>
            </div>
          </td>
        </tr>
        <?php endwhile; ?>
        <?php if($total===0): ?>
        <tr><td colspan="5" style="text-align:center;padding:48px;color:var(--ink-muted)">📭 No messages yet.</td></tr>
        <?php endif; ?>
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
<div class="admin-card">
  <div style="overflow-x:auto">
    <table class="admin-table" style="table-layout:fixed;width:100%;min-width:unset">
  <colgroup>
    <col style="width:12%">  <!-- Sent To -->
    <col style="width:17%">  <!-- Email -->
    <col style="width:18%">  <!-- Subject -->
    <col style="width:18%">  <!-- Preview -->
    <col style="width:12%">  <!-- Sent By -->
    <col style="width:13%">  <!-- Date -->
    <col style="width:10%">  <!-- Actions -->
  </colgroup>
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
          <!-- Sent To -->
          <td style="font-weight:600;font-size:0.9rem;word-break:break-word;overflow-wrap:anywhere;white-space:normal;vertical-align:middle">
            <?= htmlspecialchars($r['to_name']) ?>
          </td>
          <!-- Email -->
          <td style="font-size:0.85rem;word-break:break-all;overflow-wrap:anywhere;white-space:normal;vertical-align:middle">
            <span style="color:var(--pistachio-dark)"><?= htmlspecialchars($r['to_email']) ?></span>
          </td>
          <!-- Subject: clamp to 3 lines -->
          <!-- Subject: hard-clamp 2 lines, break-all for unspaced strings -->
<td style="font-size:0.88rem;vertical-align:middle;max-width:0">
  <div style="
    word-break: break-all;
    overflow-wrap: anywhere;
    white-space: normal;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    line-height: 1.5;
    max-width: 100%;
  "><?= htmlspecialchars($r['subject']) ?></div>
</td>
<!-- Preview: hard-clamp 2 lines, truncate at 80 chars server-side too -->
<td style="font-size:0.82rem;color:var(--ink-muted);vertical-align:middle;max-width:0">
  <div style="
    word-break: break-all;
    overflow-wrap: anywhere;
    white-space: normal;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    line-height: 1.5;
    max-width: 100%;
  "><?= htmlspecialchars(mb_substr($r['body'], 0, 80)) ?>…</div>
</td>
          <!-- Sent By -->
          <td style="font-size:0.82rem;vertical-align:middle">
            <span style="background:var(--pistachio-light);color:var(--pistachio-dark);padding:2px 10px;border-radius:100px;font-size:0.78rem;word-break:break-word;white-space:normal">
              <?= htmlspecialchars($r['sent_by']) ?>
            </span>
          </td>
          <!-- Date -->
          <td style="font-size:0.82rem;color:var(--ink-muted);vertical-align:middle">
            <span class="live-time" data-time="<?= $r['sent_at'] ?>"><?= timeAgo($r['sent_at']) ?></span><br>
            <span style="font-size:0.72rem"><?= date('M j, Y H:i', strtotime($r['sent_at'])) ?></span>
          </td>
          <!-- Actions -->
          <td style="vertical-align:middle">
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

<!-- ── View Reply Modal ─────────────────────────────────────────── -->
<div id="viewReplyModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center">
  <div class="msg-modal-shell" style="width:100%;max-width:620px;margin:20px;max-height:85vh;overflow-y:auto;overflow-x:hidden">
    <div class="msg-modal-header" style="position:sticky;top:0;z-index:1">
      <h3>📤 Sent Reply</h3>
      <button class="msg-modal-close" onclick="closeViewReply()">×</button>
    </div>
    <div id="viewReplyBody" style="padding:24px;max-width:100%;overflow-x:hidden"></div>
  </div>
</div>

<!-- ── Reply Modal ──────────────────────────────────────────────── -->
<div id="replyModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center">
  <div class="msg-modal-shell" style="width:100%;max-width:560px;margin:20px">
    <div class="msg-modal-header">
      <h3>✉️ Reply to Message</h3>
      <button class="msg-modal-close" onclick="closeReplyModal()">×</button>
    </div>
    <form method="POST" style="padding:24px">
      <input type="hidden" name="msg_id" id="replyMsgId">
      <input type="hidden" name="reply_to_name" id="replyToName">

      <div style="margin-bottom:14px">
        <label class="msg-field-label">To</label>
        <input type="email" name="reply_to_email" id="replyToEmail" readonly class="msg-input">
      </div>

      <div style="margin-bottom:14px">
        <label class="msg-field-label">Subject</label>
        <input type="text" name="reply_subject" id="replySubject" class="msg-input">
      </div>

      <div style="margin-bottom:20px">
        <label class="msg-field-label">Message</label>
        <textarea name="reply_body" id="replyBody" rows="6" class="msg-input"></textarea>
      </div>

      <div style="display:flex;gap:10px;justify-content:flex-end">
        <button type="button" class="msg-cancel-btn" onclick="closeReplyModal()">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Send Reply</button>
      </div>
    </form>
  </div>
</div>

<script>
// ── Live relative time ──────────────────────────────────────────────────────
function jsTimeAgo(dateStr) {
  var s = Math.floor((Date.now() - new Date(dateStr.replace(' ','T'))) / 1000);
  if (s < 5)       return 'just now';
  if (s < 60)      return s + ' sec ago';
  if (s < 3600)    return Math.floor(s/60) + ' min ago';
  if (s < 86400)   return Math.floor(s/3600) + ' hr ago';
  if (s < 172800)  return 'yesterday';
  if (s < 604800)  return Math.floor(s/86400) + ' days ago';
  if (s < 2592000) return Math.floor(s/604800) + ' weeks ago';
  return Math.floor(s/2592000) + ' months ago';
}
function updateLiveTimes() {
  document.querySelectorAll('.live-time[data-time]').forEach(function(el) {
    el.textContent = jsTimeAgo(el.getAttribute('data-time'));
  });
}
updateLiveTimes();
setInterval(updateLiveTimes, 30000);

// ── View Reply Modal ────────────────────────────────────────────────────────
// All injected content uses escHtml() + CSS word-break so no overflow occurs.
function viewReply(name, email, subject, body, date) {
  var html = '<div class="msg-meta-grid">'
    + '<div><div class="msg-meta-label">To</div><div class="msg-meta-value">' + escHtml(name) + '</div></div>'
    + '<div><div class="msg-meta-label">Email</div><div class="msg-meta-value msg-meta-value-link">' + escHtml(email) + '</div></div>'
    + '<div><div class="msg-meta-label">Date</div><div class="msg-meta-value msg-meta-value-date">' + escHtml(date) + '</div></div>'
    + '</div>'
    + '<div class="msg-meta-label vr-section-label" style="margin-bottom:6px">Subject</div>'
    + '<div class="vr-subject-value">' + escHtml(subject) + '</div>'
    + '<div class="msg-meta-label vr-section-label" style="margin-bottom:8px">Message</div>'
    + '<div class="msg-body-box">' + escHtml(body) + '</div>';

  document.getElementById('viewReplyBody').innerHTML = html;
  document.getElementById('viewReplyModal').style.display = 'flex';
}
function closeViewReply() { document.getElementById('viewReplyModal').style.display = 'none'; }
document.getElementById('viewReplyModal').addEventListener('click', function(e){ if(e.target===this) closeViewReply(); });

// ── Reply Modal ─────────────────────────────────────────────────────────────
function openReplyModal(email, name, subject, msgId) {
  document.getElementById('replyToEmail').value = email;
  document.getElementById('replyToName').value  = name;
  document.getElementById('replySubject').value = subject;
  document.getElementById('replyMsgId').value   = msgId;
  document.getElementById('replyBody').value    = '';
  var modal = document.getElementById('replyModal');
  modal.style.display = 'flex';
  setTimeout(function(){ document.getElementById('replyBody').focus(); }, 100);
}
function closeReplyModal() { document.getElementById('replyModal').style.display = 'none'; }
document.getElementById('replyModal').addEventListener('click', function(e) { if(e.target===this) closeReplyModal(); });

// ── HTML escape ─────────────────────────────────────────────────────────────
function escHtml(str) {
  return String(str)
    .replace(/&/g,'&amp;')
    .replace(/</g,'&lt;')
    .replace(/>/g,'&gt;')
    .replace(/"/g,'&quot;')
    .replace(/'/g,'&#039;');
}
</script>

<?php require_once __DIR__ . '/footer.php'; ?>