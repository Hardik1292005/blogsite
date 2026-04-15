<?php
require_once 'config/database.php';
if (!isLoggedIn()) {
    redirect(SITE_URL . '/login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
}

// Only subscribers see this page — staff use admin panel
if (isAdmin() || isEditor() || isAuthor()) {
    redirect(SITE_URL . '/admin/activity.php');
}

$uid        = (int)$_SESSION['user_id'];
$page_title = 'Notifications';

$conn->query("CREATE TABLE IF NOT EXISTS user_notifications (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
    type VARCHAR(50) NOT NULL, title VARCHAR(200) NOT NULL,
    message TEXT NOT NULL, is_read TINYINT(1) DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user (user_id)
)");
$conn->query("ALTER TABLE user_notifications ADD COLUMN IF NOT EXISTS link VARCHAR(500) DEFAULT NULL");

// ── Handle mark-all-read via POST ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_all_read') {
    $conn->query("UPDATE user_notifications SET is_read=1 WHERE user_id=$uid AND is_read=0");
    header('Location: ' . SITE_URL . '/notifications.php');
    exit;
}

// ── Filter ────────────────────────────────────────────────────────────────────
$filter      = $_GET['filter'] ?? 'all';
$allowed     = ['all', 'unread'];
if (!in_array($filter, $allowed)) $filter = 'all';
$where_extra = $filter === 'unread' ? ' AND is_read = 0' : '';

// ── Load notifications ────────────────────────────────────────────────────────
$notifs_q = $conn->query("
    SELECT * FROM user_notifications
    WHERE user_id = $uid $where_extra
    ORDER BY id DESC
    LIMIT 100
");
$notifs = [];
while ($n = $notifs_q->fetch_assoc()) $notifs[] = $n;

$unread_count = (int)$conn->query("SELECT COUNT(*) c FROM user_notifications WHERE user_id=$uid AND is_read=0")->fetch_assoc()['c'];
$total_count  = (int)$conn->query("SELECT COUNT(*) c FROM user_notifications WHERE user_id=$uid")->fetch_assoc()['c'];

// Mark all as read on page load
$conn->query("UPDATE user_notifications SET is_read=1 WHERE user_id=$uid AND is_read=0");

// ── timezone-safe timeAgoLocal() ─────────────────────────────────────────────
//
// PREVIOUS BUG: the old version appended ' UTC' to every stored datetime string.
//   strtotime('16:00:00 UTC') treats a CORRECTLY STORED IST value as UTC,
//   making it appear 5 h 30 min OLDER than it is — the same "5 hr ago" symptom.
//
// FIX: use the same DateTime/IST approach as the global timeAgo() in database.php.
//   After the fix_all_utc_notifs_v1 migration, all stored strings are IST.
//   new DateTime($string, IST_tz) → correct binding.
//   getTimestamp() → UTC-epoch int → correct arithmetic.
//
function timeAgoLocal(string $datetime): string
{
    if (!$datetime || $datetime === '0000-00-00 00:00:00') return '';
    try {
        $tz   = new DateTimeZone('Asia/Kolkata');
        $now  = new DateTime('now', $tz);
        $past = new DateTime($datetime, $tz);
        $diff = max(0, $now->getTimestamp() - $past->getTimestamp());
    } catch (Exception $e) {
        return '';
    }

    if ($diff < 10)         return 'just now';
    if ($diff < 60)         return $diff . ' sec ago';
    if ($diff < 3600)       return floor($diff / 60)    . ' min ago';
    if ($diff < 86400)      return floor($diff / 3600)  . ' hr ago';
    if ($diff < 172800)     return 'yesterday';
    if ($diff < 604800)     return floor($diff / 86400)  . ' days ago';
    if ($diff < 2592000)    return floor($diff / 604800) . ' weeks ago';
    if ($diff < 31536000)   return floor($diff / 2592000) . ' months ago';
    return floor($diff / 31536000) . ' yr ago';
}

// ── tsFromIstString() — converts stored IST datetime string to Unix timestamp ─
//
// PREVIOUS BUG: old tsFromUtcString() did strtotime($datetime . ' UTC').
//   After the migration, data is stored as IST. Appending ' UTC' made PHP
//   add another 5 h 30 min on top, breaking the date grouping (Today/Yesterday).
//
// FIX: parse as IST explicitly via DateTimeZone.
//   The resulting Unix timestamp is used for:
//     • date grouping (Today / Yesterday / dd MMM yyyy)
//     • the data-timestamp attribute for JS live-update
//
function tsFromIstString(string $datetime): int
{
    if (!$datetime || $datetime === '0000-00-00 00:00:00') return 0;
    try {
        $tz = new DateTimeZone('Asia/Kolkata');
        $dt = new DateTime($datetime, $tz);
        return $dt->getTimestamp();
    } catch (Exception $e) {
        return 0;
    }
}

// ── Icon / colour map ─────────────────────────────────────────────────────────
function notifMeta($type) {
    $map = [
        'role_promoted'        => ['🎉', '#d1fae5', '#065f46', '#10b981'],
        'role_rejected'        => ['❌', '#fee2e2', '#991b1b', '#ef4444'],
        'role_demoted'         => ['⚠️', '#fef3c7', '#92400e', '#f59e0b'],
        'membership_approved'  => ['⭐', '#fef3c7', '#92400e', '#f59e0b'],
        'membership_cancelled' => ['🚫', '#fee2e2', '#991b1b', '#ef4444'],
        'membership_request'   => ['💳', '#ede9fe', '#4c1d95', '#8b5cf6'],
        'new_payment'          => ['💰', '#d1fae5', '#065f46', '#10b981'],
        'new_follower'         => ['👤', '#dbeafe', '#1e40af', '#3b82f6'],
        'new_comment'          => ['💬', '#f0fdf4', '#14532d', '#22c55e'],
        'comment_reply'        => ['↩️', '#f0fdf4', '#14532d', '#22c55e'],
        'comment_like'         => ['👍', '#fef3c7', '#92400e', '#f59e0b'],
        'post_liked'           => ['❤️', '#fce7f3', '#9d174d', '#ec4899'],
    ];
    return $map[$type] ?? ['📢', '#f8fafc', '#1e293b', '#64748b'];
}

function notifActionBtn($type) {
    switch ($type) {
        case 'role_promoted':
            return ['✍️ Write Your First Post', SITE_URL . '/admin/create-post.php'];
        case 'role_rejected':
        case 'role_demoted':
            return ['✦ Re-apply for Creator Access', SITE_URL . '/become-creator.php'];
        case 'membership_approved':
        case 'membership_cancelled':
            return ['👑 View My Memberships', SITE_URL . '/my-memberships.php'];
        default:
            return null;
    }
}

require_once 'includes/header.php';
?>

<style>
.notif-page { max-width: 760px; margin: 0 auto; padding: 40px 20px 80px; }

.notif-page-header {
  display: flex; align-items: center; justify-content: space-between;
  flex-wrap: wrap; gap: 16px; margin-bottom: 32px;
}
.notif-page-title { display: flex; align-items: center; gap: 14px; }
.notif-page-title h1 { font-size: 1.75rem; font-weight: 800; margin: 0; }
.notif-badge-count {
  display: inline-flex; align-items: center; justify-content: center;
  background: #e53e3e; color: #fff; font-size: 0.72rem;
  font-weight: 700; padding: 3px 9px; border-radius: 100px; min-width: 24px; line-height: 1.4;
}

.notif-filters { display: flex; gap: 8px; margin-bottom: 24px; }
.notif-filter-btn {
  padding: 7px 18px; border-radius: 100px; font-size: 0.85rem;
  font-weight: 600; cursor: pointer; text-decoration: none;
  border: 1.5px solid var(--border, #e8e3da);
  color: var(--ink-muted, #8a8580); background: var(--white, #fff); transition: all .18s;
}
.notif-filter-btn:hover  { border-color: #87ae73; color: #4a7c59; }
.notif-filter-btn.active { background: #87ae73; border-color: #87ae73; color: #fff; box-shadow: 0 2px 8px rgba(135,174,115,.35); }

.btn-mark-all {
  display: inline-flex; align-items: center; gap: 7px;
  padding: 8px 18px; border-radius: 100px; font-size: 0.83rem;
  font-weight: 600; cursor: pointer; border: 1.5px solid var(--border, #e8e3da);
  background: var(--white, #fff); color: var(--ink-muted, #8a8580); transition: all .18s;
}
.btn-mark-all:hover { border-color: #87ae73; color: #4a7c59; }

.notif-card {
  display: flex; align-items: flex-start; gap: 16px;
  padding: 20px 22px; border-radius: 16px;
  border: 1.5px solid var(--border, #e8e3da);
  background: var(--white, #fff); margin-bottom: 12px;
  transition: box-shadow .18s, transform .12s; position: relative;
}
.notif-card:hover       { box-shadow: 0 4px 20px rgba(0,0,0,.08); transform: translateY(-1px); }
.notif-card.unread      { border-left: 4px solid #87ae73; }
.notif-icon-wrap        { width: 46px; height: 46px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.25rem; flex-shrink: 0; }
.notif-body             { flex: 1; min-width: 0; }
.notif-title-row        { display: flex; align-items: center; gap: 10px; margin-bottom: 5px; flex-wrap: wrap; }
.notif-title            { font-weight: 700; font-size: 0.95rem; color: var(--ink, #2d2a26); }
.notif-unread-pill      { font-size: 0.68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; background: #87ae73; color: #fff; padding: 2px 8px; border-radius: 100px; }
.notif-message          { font-size: 0.875rem; color: var(--ink-muted, #6b6762); line-height: 1.6; margin-bottom: 8px; }
.notif-meta             { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.notif-time             { font-size: 0.78rem; color: var(--ink-faint, #b8b4ae); display: flex; align-items: center; gap: 4px; }
.notif-action-link      { display: inline-flex; align-items: center; gap: 5px; font-size: 0.8rem; font-weight: 600; text-decoration: none; color: #4a7c59; transition: color .15s; }
.notif-action-link:hover{ color: #87ae73; }
.notif-delete-btn       { flex-shrink: 0; background: none; border: none; cursor: pointer; color: var(--border, #d1cdc7); font-size: 1rem; padding: 6px; border-radius: 8px; transition: color .15s, background .15s; line-height: 1; }
.notif-delete-btn:hover { color: #e53e3e; background: #fee2e2; }

.notif-empty            { text-align: center; padding: 80px 24px; background: var(--white, #fff); border-radius: 20px; border: 1.5px dashed var(--border, #e8e3da); }
.notif-empty-icon       { font-size: 3.5rem; margin-bottom: 16px; }
.notif-empty h2         { font-size: 1.3rem; font-weight: 700; margin-bottom: 8px; color: var(--ink, #2d2a26); }
.notif-empty p          { color: var(--ink-muted, #8a8580); font-size: 0.9rem; }

.notif-date-group {
  font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: .08em;
  color: var(--ink-muted, #8a8580); margin: 24px 0 10px;
  padding-bottom: 8px; border-bottom: 1px solid var(--border, #e8e3da);
}
.notif-date-group:first-child { margin-top: 0; }

[data-theme="dark"] .notif-card         { background: #181c26; border-color: #252830; }
[data-theme="dark"] .notif-card:hover   { box-shadow: 0 4px 20px rgba(0,0,0,.35); }
[data-theme="dark"] .notif-title        { color: #e8e4dc; }
[data-theme="dark"] .notif-message      { color: #8f8b84; }
[data-theme="dark"] .notif-filter-btn   { background: #181c26; border-color: #252830; color: #8f8b84; }
[data-theme="dark"] .btn-mark-all       { background: #181c26; border-color: #252830; color: #8f8b84; }
[data-theme="dark"] .notif-empty        { background: #181c26; border-color: #252830; }
[data-theme="dark"] .notif-empty h2     { color: #e8e4dc; }
</style>

<div class="notif-page">

  <!-- Page header -->
  <div class="notif-page-header">
    <div class="notif-page-title">
      <h1>🔔 Notifications</h1>
      <?php if ($unread_count > 0): ?>
      <span class="notif-badge-count"><?= $unread_count ?> unread</span>
      <?php endif; ?>
    </div>
    <?php if ($total_count > 0): ?>
    <form method="POST" style="display:inline">
      <input type="hidden" name="action" value="mark_all_read">
      <button type="submit" class="btn-mark-all">
        <i class="fa-solid fa-check-double"></i> Mark all as read
      </button>
    </form>
    <?php endif; ?>
  </div>

  <!-- Filter tabs -->
  <div class="notif-filters">
    <a href="?filter=all"    class="notif-filter-btn <?= $filter === 'all'    ? 'active' : '' ?>">All <span style="opacity:.65">(<?= $total_count ?>)</span></a>
    <a href="?filter=unread" class="notif-filter-btn <?= $filter === 'unread' ? 'active' : '' ?>">Unread <?php if ($unread_count > 0): ?><span style="opacity:.65">(<?= $unread_count ?>)</span><?php endif; ?></a>
  </div>

  <!-- Notifications list -->
  <?php if (empty($notifs)): ?>
  <div class="notif-empty">
    <div class="notif-empty-icon"><?= $filter === 'unread' ? '✅' : '🔔' ?></div>
    <h2><?= $filter === 'unread' ? 'All caught up!' : 'No notifications yet' ?></h2>
    <p><?= $filter === 'unread' ? 'You have no unread notifications.' : "You'll be notified about important account updates here." ?></p>
    <?php if ($filter === 'unread' && $total_count > 0): ?>
    <a href="?filter=all" class="btn btn-primary" style="margin-top:16px;display:inline-flex">View all notifications</a>
    <?php endif; ?>
  </div>

  <?php else:
    $last_group = null;

    // Reference dates in IST (matches stored timestamps after migration)
    $today_ist = date('Y-m-d');
    $yest_ist  = date('Y-m-d', time() - 86400);

    foreach ($notifs as $n):

      // Parse stored IST string → Unix timestamp (IST-aware)
      $ts    = tsFromIstString($n['created_at']);
      $ndate = date('Y-m-d', $ts);  // IST date string for grouping

      if ($ndate === $today_ist)     $group = 'Today';
      elseif ($ndate === $yest_ist)  $group = 'Yesterday';
      else                           $group = date('d F Y', $ts);  // IST calendar

      if ($group !== $last_group):
        $last_group = $group;
  ?>
  <div class="notif-date-group"><?= $group ?></div>
  <?php endif;

      [$icon, $bg, $text_color, $accent] = notifMeta($n['type']);
      $action_btn = notifActionBtn($n['type']);
      $was_unread = !$n['is_read'];
      $clean_msg  = preg_replace('/\|uid:\d+$/', '', $n['message']);
  ?>
  <div class="notif-card <?= $was_unread ? 'unread' : '' ?>" id="notif-<?= $n['id'] ?>">

    <div class="notif-icon-wrap" style="background:<?= $bg ?>">
      <span style="font-size:1.3rem"><?= $icon ?></span>
    </div>

    <div class="notif-body">
      <div class="notif-title-row">
        <span class="notif-title"><?= htmlspecialchars($n['title']) ?></span>
        <?php if ($was_unread): ?>
        <span class="notif-unread-pill">New</span>
        <?php endif; ?>
      </div>
      <p class="notif-message"><?= nl2br(htmlspecialchars($clean_msg)) ?></p>
      <div class="notif-meta">
        <span class="notif-time">
          <i class="fa-regular fa-clock"></i>
          <!--
            data-timestamp = Unix integer derived from the IST-stored datetime.
            The JS live-updater (below) uses this to recompute "X min ago"
            without any timezone conversion — pure integer arithmetic.
          -->
          <span class="live-time"
                data-timestamp="<?= $ts ?>"
                title="<?= date('d M Y, h:i A', $ts) ?> IST">
            <?= timeAgoLocal($n['created_at']) ?>
          </span>
        </span>
        <?php if ($action_btn): ?>
        <a href="<?= $action_btn[1] ?>" class="notif-action-link">
          <?= $action_btn[0] ?> <i class="fa-solid fa-arrow-right" style="font-size:.7rem"></i>
        </a>
        <?php elseif (!empty($n['link'])): ?>
        <a href="<?= htmlspecialchars($n['link']) ?>" class="notif-action-link">
          View details <i class="fa-solid fa-arrow-right" style="font-size:.7rem"></i>
        </a>
        <?php endif; ?>
      </div>
    </div>

    <button class="notif-delete-btn" onclick="deleteNotif(<?= $n['id'] ?>)" title="Delete notification">
      <i class="fa-solid fa-xmark"></i>
    </button>

  </div>
  <?php endforeach; endif; ?>

</div>

<script>
// ── JS live time updater (timezone-safe) ──────────────────────────────────────
//
// Uses the Unix timestamp from data-timestamp (server-computed IST-aware int).
// Date.now() / 1000 is always UTC seconds, and so is the Unix timestamp → the
// subtraction is purely integer arithmetic with no timezone risk whatsoever.
//
function jsTimeAgo(ts) {
    var diff = Math.max(0, Math.floor(Date.now() / 1000) - ts);
    if (diff < 10)          return 'just now';
    if (diff < 60)          return diff + ' sec ago';
    if (diff < 3600)        return Math.floor(diff / 60)    + ' min ago';
    if (diff < 86400)       return Math.floor(diff / 3600)  + ' hr ago';
    if (diff < 172800)      return 'yesterday';
    if (diff < 604800)      return Math.floor(diff / 86400)  + ' days ago';
    if (diff < 2592000)     return Math.floor(diff / 604800) + ' weeks ago';
    if (diff < 31536000)    return Math.floor(diff / 2592000) + ' months ago';
    return Math.floor(diff / 31536000) + ' yr ago';
}

function updateLiveTimes() {
    document.querySelectorAll('.live-time[data-timestamp]').forEach(function(el) {
        var ts = parseInt(el.getAttribute('data-timestamp'), 10);
        if (!isNaN(ts)) el.textContent = jsTimeAgo(ts);
    });
}

// Run immediately on load, then every 30 s so times stay fresh
updateLiveTimes();
setInterval(updateLiveTimes, 30000);

// ── Delete notification ───────────────────────────────────────────────────────
async function deleteNotif(id) {
    const el = document.getElementById('notif-' + id);
    if (!el || el.dataset.deleting) return;
    el.dataset.deleting = '1';

    const fd = new FormData();
    fd.append('id', id);

    try {
        const r = await fetch('<?= SITE_URL ?>/actions/notif_delete.php', { method: 'POST', body: fd });
        const d = await r.json();
        if (d.ok) {
            el.style.transition     = 'opacity .2s, transform .2s, max-height .3s .15s, margin-bottom .3s .15s, padding .3s .15s';
            el.style.overflow       = 'hidden';
            el.style.maxHeight      = el.offsetHeight + 'px';
            el.style.opacity        = '0';
            el.style.transform      = 'translateX(20px)';
            requestAnimationFrame(() => {
                el.style.maxHeight     = '0';
                el.style.marginBottom  = '0';
                el.style.paddingTop    = '0';
                el.style.paddingBottom = '0';
            });
            setTimeout(() => {
                el.remove();
                // Clean up orphan date-group headers
                document.querySelectorAll('.notif-date-group').forEach(g => {
                    const next = g.nextElementSibling;
                    if (!next || next.classList.contains('notif-date-group') || !next.classList.contains('notif-card')) {
                        g.remove();
                    }
                });
                // Show empty state if all cards removed
                if (!document.querySelector('.notif-card')) {
                    const page = document.querySelector('.notif-page');
                    page.querySelectorAll('.notif-date-group, .notif-filters, form').forEach(e => e.remove());
                    page.querySelector('.notif-badge-count')?.remove();
                    page.insertAdjacentHTML('beforeend',
                        '<div class="notif-empty">' +
                        '<div class="notif-empty-icon">🔔</div>' +
                        '<h2>No notifications yet</h2>' +
                        '<p>You\'ll be notified about important account updates here.</p>' +
                        '</div>');
                }
            }, 500);
        }
    } catch(e) {}
}
</script>

<?php require_once 'includes/footer.php'; ?>