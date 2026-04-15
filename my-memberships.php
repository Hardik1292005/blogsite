<?php
require_once 'config/database.php';
if (!isLoggedIn()) {
    redirect(SITE_URL . '/login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
}

$uid = (int)$_SESSION['user_id'];

// ── Migrations ────────────────────────────────────────────────────────────────
$conn->query("ALTER TABLE membership_subscriptions ADD COLUMN IF NOT EXISTS approve_token VARCHAR(64) DEFAULT NULL");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS qr_mode VARCHAR(10) DEFAULT 'auto'");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS upi_qr_image VARCHAR(255) DEFAULT NULL");

// ── Handle cancel POST ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_membership') {
    $author_id = (int)($_POST['author_id'] ?? 0);
    if ($author_id) {
        $conn->query("UPDATE membership_subscriptions
            SET status='cancelled', expires_at=NOW()
            WHERE author_id=$author_id AND subscriber_id=$uid AND status='active'");
        require_once __DIR__ . '/includes/notify.php';

        $author_name = $conn->query("SELECT name FROM users WHERE id=$author_id")->fetch_assoc()['name'] ?? 'Author';
        $member_name = $_SESSION['name'] ?? 'A member';

        // Notify the author directly
        notify(
            $conn,
            $author_id,
            'membership_cancelled',
            'Membership Cancelled',
            $member_name . ' has cancelled their membership.',
            SITE_URL . '/admin/membership_admin.php?tab=members'
        );

        // Notify admins/editors site-wide (so admin bell shows it)
        notifyAdmins(
            $conn,
            'membership_cancelled',
            'Membership Cancelled',
            $member_name . ' cancelled their membership with ' . $author_name,
            SITE_URL . '/admin/membership_admin.php?tab=members',
            $author_id // exclude author (already notified directly)
        );
    }
    header('Location: ' . SITE_URL . '/my-memberships.php?cancelled=1');
    exit;
}

// ── Load all subscription rows ────────────────────────────────────────────────
$all_subs_q = $conn->query("
    SELECT
        ms.*,
        u.name          AS author_name,
        u.profile_image AS author_avatar,
        u.bio           AS author_bio,
        mp.title        AS plan_title,
        mp.description  AS plan_desc,
        mp.price        AS plan_price,
        mp.benefits     AS plan_benefits,
        mp.is_active    AS plan_active,
        (SELECT COUNT(*) FROM posts p WHERE p.author_id = u.id AND p.is_members_only = 1 AND p.status='published') AS exclusive_posts
    FROM membership_subscriptions ms
    JOIN users u  ON u.id  = ms.author_id
    JOIN membership_plans mp ON mp.author_id = ms.author_id
    WHERE ms.subscriber_id = $uid
    ORDER BY ms.created_at DESC
");
$all_subs_raw = [];
while ($r = $all_subs_q->fetch_assoc()) $all_subs_raw[] = $r;

$filter  = $_GET['filter'] ?? 'all';
$allowed = ['all','active','pending','cancelled','expired'];
if (!in_array($filter, $allowed)) $filter = 'all';

$latest_per_author = [];
foreach ($all_subs_raw as $row) {
    $aid = $row['author_id'];
    if (!isset($latest_per_author[$aid])) {
        $latest_per_author[$aid] = $row;
    }
}

$subs = array_values(array_filter($latest_per_author, function($s) use ($filter) {
    return $filter === 'all' || $s['status'] === $filter;
}));

$history_rows = [];
foreach ($all_subs_raw as $row) {
    $aid = $row['author_id'];
    if ($row['id'] !== ($latest_per_author[$aid]['id'] ?? null)) {
        $history_rows[] = $row;
    }
}

$total_spent  = array_sum(array_column(
    array_filter($all_subs_raw, fn($s) => in_array($s['status'], ['active','cancelled','expired'])),
    'amount_paid'
));
$active_count = count(array_filter($latest_per_author, fn($s) => $s['status'] === 'active'));
$monthly_spend = array_sum(array_column(
    array_filter($latest_per_author, fn($s) => $s['status'] === 'active'),
    'amount_paid'
));
$stats = [
    'total'         => count($latest_per_author),
    'active_count'  => $active_count,
    'pending_count' => count(array_filter($latest_per_author, fn($s) => $s['status'] === 'pending')),
    'total_spent'   => $total_spent,
    'monthly_spend' => $monthly_spend,
];

$counts = ['all' => count($latest_per_author), 'active' => 0, 'pending' => 0, 'cancelled' => 0, 'expired' => 0];
foreach ($latest_per_author as $s) {
    if (isset($counts[$s['status']])) $counts[$s['status']]++;
}

$page_title = 'My Memberships';
require_once 'includes/header.php';

function daysLeft(string $expires): int {
    $now = new DateTime();
    $exp = new DateTime($expires);
    return max(0, (int)$now->diff($exp)->days * ($exp > $now ? 1 : -1));
}
function daysProgress(string $started, string $expires): int {
    $s   = strtotime($started);
    $e   = strtotime($expires);
    $now = time();
    if ($e <= $s) return 100;
    return min(100, max(0, (int)(($now - $s) / ($e - $s) * 100)));
}
?>

<style>
.mem-page { max-width: 900px; margin: 0 auto; padding: 36px 20px 80px; }

.mem-hero { background: linear-gradient(135deg, #1e3a1e 0%, #2d5a2d 60%, #3d7a3d 100%);
  border-radius: 24px; padding: 36px 36px 32px; margin-bottom: 32px;
  position: relative; overflow: hidden; }
.mem-hero::before { content:''; position:absolute; top:-60px; right:-60px; width:220px; height:220px;
  border-radius:50%; background:rgba(255,255,255,.05); pointer-events:none; }
.mem-hero::after  { content:''; position:absolute; bottom:-40px; left:30%; width:160px; height:160px;
  border-radius:50%; background:rgba(134,239,172,.07); pointer-events:none; }

.mem-hero-top { display:flex; align-items:flex-start; justify-content:space-between; gap:20px; margin-bottom:28px; flex-wrap:wrap; }
.mem-hero-title { font-family: var(--font-display); font-size:1.7rem; font-weight:800; color:#fff; margin:0 0 5px; }
.mem-hero-sub { font-size:0.88rem; color:rgba(255,255,255,.6); }

.mem-stats { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; }
.mem-stat { background:rgba(255,255,255,.08); border:1px solid rgba(255,255,255,.12);
  border-radius:16px; padding:16px; text-align:center; transition:background .2s; }
.mem-stat:hover { background:rgba(255,255,255,.13); }
.mem-stat-val { font-size:1.5rem; font-weight:800; color:#fff; font-family:var(--font-display); line-height:1; margin-bottom:4px; }
.mem-stat-lbl { font-size:0.72rem; color:rgba(255,255,255,.55); font-weight:600; text-transform:uppercase; letter-spacing:.06em; }

.mem-filters { display:flex; gap:8px; margin-bottom:24px; flex-wrap:wrap; }
.mem-filter { display:inline-flex; align-items:center; gap:7px; padding:8px 18px; border-radius:100px;
  font-size:0.82rem; font-weight:700; cursor:pointer; border:1.5px solid var(--border);
  background:#fff; color:var(--ink-muted); text-decoration:none; transition:all .18s; }
.mem-filter:hover { border-color:var(--pistachio); color:var(--pistachio-dark); background:var(--pistachio-pale); }
.mem-filter.active { background:var(--pistachio-dark); border-color:var(--pistachio-dark); color:#fff; }
.mem-filter-count { background:rgba(255,255,255,.25); border-radius:100px; padding:1px 7px; font-size:0.7rem; }
.mem-filter.active .mem-filter-count { background:rgba(255,255,255,.25); }
.mem-filter:not(.active) .mem-filter-count { background:var(--pistachio-pale); color:var(--pistachio-dark); }

.mem-card { background:#fff; border:1.5px solid var(--border); border-radius:22px; margin-bottom:16px;
  overflow:hidden; transition:box-shadow .2s, transform .18s; }
.mem-card:hover { box-shadow:0 8px 28px rgba(0,0,0,.08); transform:translateY(-1px); }
.mem-card.status-active  { border-color:#bbf7d0; }
.mem-card.status-pending { border-color:#fde68a; }
.mem-card.status-cancelled, .mem-card.status-expired { opacity:.75; }

.mem-card-bar { height:4px; }
.status-active  .mem-card-bar { background:linear-gradient(90deg,#22c55e,#86efac); }
.status-pending .mem-card-bar { background:linear-gradient(90deg,#f59e0b,#fcd34d); }
.status-cancelled .mem-card-bar, .status-expired .mem-card-bar { background:linear-gradient(90deg,#d1d5db,#9ca3af); }

.mem-card-body { padding:22px 24px; }
.mem-card-header { display:flex; align-items:center; gap:14px; margin-bottom:18px; }
.mem-author-avatar { width:52px; height:52px; border-radius:14px; object-fit:cover;
  border:2px solid var(--border); flex-shrink:0; background:var(--pistachio-pale); }
.mem-author-initials { width:52px; height:52px; border-radius:14px; background:linear-gradient(135deg,var(--pistachio),var(--pistachio-dark));
  display:flex; align-items:center; justify-content:center; font-size:1.2rem; font-weight:800; color:#fff; flex-shrink:0; }
.mem-author-name { font-size:1rem; font-weight:800; color:var(--ink); font-family:var(--font-display); }
.mem-plan-name   { font-size:0.82rem; color:var(--ink-muted); margin-top:2px; }

.mem-badge { display:inline-flex; align-items:center; gap:5px; padding:4px 12px; border-radius:100px; font-size:0.73rem; font-weight:700; }
.mem-badge.active    { background:#dcfce7; color:#166534; }
.mem-badge.pending   { background:#fef3c7; color:#92400e; }
.mem-badge.cancelled { background:#f3f4f6; color:#6b7280; }
.mem-badge.expired   { background:#fef2f2; color:#991b1b; }
.mem-badge-dot { width:6px; height:6px; border-radius:50%; }
.mem-badge.active    .mem-badge-dot { background:#22c55e; }
.mem-badge.pending   .mem-badge-dot { background:#f59e0b; animation:pulseDot 1.5s ease-in-out infinite; }
.mem-badge.cancelled .mem-badge-dot { background:#9ca3af; }
.mem-badge.expired   .mem-badge-dot { background:#f87171; }
@keyframes pulseDot { 0%,100%{opacity:1} 50%{opacity:.3} }

.mem-meta { display:flex; gap:20px; flex-wrap:wrap; margin-bottom:16px; }
.mem-meta-item { display:flex; align-items:center; gap:6px; font-size:0.82rem; color:var(--ink-muted); }
.mem-meta-item i { width:14px; text-align:center; color:var(--pistachio-dark); opacity:.7; }
.mem-meta-item.is-alert { color:#dc2626; font-weight:700; }
.mem-meta-item.is-alert i { color:#dc2626; opacity:1; }

/* ── Payment Ref Code ── fixed for dark mode ─────────────────────────── */
.mem-meta-code {
  font-size:0.78rem;
  background:#f0f0ec;
  padding:2px 8px;
  border-radius:6px;
  border:1px solid rgba(15,23,42,.09);
  color:#1a1a2e;
  font-family: monospace;
  display:inline-block;
}

/* ── History table payment ref code ─────────────────────────────────── */
.mem-history-code {
  background: #f0f0ec;
  padding: 3px 8px;
  border-radius: 6px;
  border: 1px solid #ddd8d0;
  color: #1a1a2e;
  font-size: 0.78rem;
  font-family: monospace;
  display: inline-block;
  letter-spacing: 0.01em;
}

.mem-progress-wrap { margin-bottom:18px; }
.mem-progress-label { display:flex; justify-content:space-between; font-size:0.74rem; color:var(--ink-muted); margin-bottom:6px; }
.mem-progress-alert { color:#dc2626; font-weight:700; }
.mem-progress-track { background:#f3f4f6; border-radius:100px; height:7px; overflow:hidden; }
.mem-progress-bar   { height:100%; border-radius:100px; background:linear-gradient(90deg,var(--pistachio),var(--pistachio-dark)); transition:width .6s ease; }
.mem-progress-bar.danger { background:linear-gradient(90deg,#fca5a5,#ef4444); }

.mem-note { border-radius:14px; padding:12px 15px; margin-bottom:16px; display:flex; align-items:flex-start; gap:10px; }
.mem-note-icon { font-size:0.9rem; margin-top:2px; flex-shrink:0; }
.mem-note-title { font-size:0.82rem; font-weight:700; margin-bottom:2px; }
.mem-note-desc { font-size:0.78rem; line-height:1.55; }
.mem-note.pending { background:#fffbeb; border:1px solid #fde68a; }
.mem-note.pending .mem-note-icon { color:#d97706; }
.mem-note.pending .mem-note-title { color:#92400e; }
.mem-note.pending .mem-note-desc { color:#b45309; }
.mem-note.ended { background:#f8fafc; border:1px solid #e5e7eb; color:var(--ink-muted); }
.mem-note.ended .mem-note-icon { color:#9ca3af; }
.mem-note.ended.is-expired .mem-note-icon { color:#f87171; }

.mem-benefits { display:flex; flex-wrap:wrap; gap:7px; margin-bottom:18px; }
.mem-benefit-tag { display:inline-flex; align-items:center; gap:5px; padding:4px 11px;
  background:var(--pistachio-pale); border:1px solid var(--pistachio-light); border-radius:100px;
  font-size:0.76rem; color:var(--pistachio-dark); font-weight:600; }
.mem-benefit-tag.mem-benefit-tag-more { background:var(--cream); color:var(--ink-muted); border-color:var(--border); }

.mem-card-footer { display:flex; align-items:center; justify-content:space-between; gap:12px;
  padding:14px 24px 18px; flex-wrap:wrap; border-top:1px solid #f3f4f6;
  background:linear-gradient(180deg,rgba(249,250,251,.75),rgba(255,255,255,0)); }
.mem-action-group { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
.btn-view-author { display:inline-flex; align-items:center; gap:6px; padding:9px 18px;
  border-radius:12px; background:linear-gradient(135deg,var(--pistachio-dark),var(--pistachio));
  color:#fff; font-size:0.82rem; font-weight:700; text-decoration:none; transition:all .18s; box-shadow:0 3px 10px rgba(106,145,88,.25); }
.btn-view-author:hover { transform:translateY(-1px); box-shadow:0 5px 16px rgba(106,145,88,.35); color:#fff; }
.btn-cancel-mem { display:inline-flex; align-items:center; gap:6px; padding:9px 16px;
  border-radius:12px; border:1.5px solid var(--border); background:#fff; color:var(--ink-muted);
  font-size:0.8rem; font-weight:600; cursor:pointer; transition:all .18s; font-family:inherit; }
.btn-cancel-mem:hover { border-color:#fca5a5; color:#ef4444; background:#fef2f2; }
.btn-rejoin { display:inline-flex; align-items:center; gap:6px; padding:9px 18px;
  border-radius:12px; background:var(--cream); border:1.5px solid var(--border);
  color:var(--pistachio-dark); font-size:0.82rem; font-weight:700; text-decoration:none; transition:all .18s; }
.btn-rejoin:hover { border-color:var(--pistachio); background:var(--pistachio-pale); }
.mem-footer-status { font-size:0.75rem; color:var(--ink-faint); }

.mem-excl-badge { display:inline-flex; align-items:center; gap:5px; padding:4px 11px;
  border-radius:100px; background:linear-gradient(135deg,#fef3c7,#fde68a); color:#92400e;
  font-size:0.74rem; font-weight:700; }

.mem-empty { text-align:center; padding:72px 24px; }
.mem-empty-icon { font-size:3.5rem; margin-bottom:16px; display:block; }
.mem-empty-title { font-family:var(--font-display); font-size:1.4rem; font-weight:800; color:var(--ink); margin-bottom:8px; }
.mem-empty-desc  { font-size:0.9rem; color:var(--ink-muted); max-width:340px; margin:0 auto 24px; line-height:1.7; }

.mem-modal-bg { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:99999;
  align-items:center; justify-content:center;
  padding:70px 16px 16px; backdrop-filter:blur(4px); }
.mem-modal-bg.open { display:flex; }
.mem-modal {
  background:#fff; border-radius:22px; max-width:400px; width:100%;
  display:flex; flex-direction:column;
  box-shadow:0 30px 80px rgba(0,0,0,.2);
  overflow:hidden; animation:memModalIn .22s ease;
}
@keyframes memModalIn { from{opacity:0;transform:translateY(16px) scale(.97)} to{opacity:1;transform:none} }
.mem-modal-head { background:linear-gradient(135deg,#dc2626,#b91c1c); padding:18px 22px 15px; text-align:center; flex-shrink:0; }
.mem-modal-head-icon { width:40px; height:40px; border-radius:50%; background:rgba(255,255,255,.15);
  display:flex; align-items:center; justify-content:center; margin:0 auto 8px; font-size:1.2rem; }
.mem-modal-body { padding:16px 20px 0; }
.mem-modal-loss { background:#fafafa; border:1px solid #f3f4f6; border-radius:12px; padding:10px 13px; margin-bottom:10px; }
.mem-modal-loss-item { display:flex; align-items:center; gap:8px; padding:5px 0; font-size:0.82rem; color:#374151; border-bottom:1px solid #f3f4f6; }
.mem-modal-loss-item:last-child { border-bottom:none; }
.mem-modal-warn { display:flex; align-items:flex-start; gap:8px; background:#fef2f2; border:1px solid #fecaca; border-radius:10px; padding:9px 12px; margin-bottom:0; }
.mem-modal-footer { padding:12px 20px 18px; flex-shrink:0; background:#fff; border-top:1px solid #f3f4f6; }
.mem-modal-btns { display:flex; gap:9px; }
.btn-keep { flex:1; padding:11px; border-radius:12px; border:1.5px solid var(--border); background:#fff; font-size:0.85rem; font-weight:700; color:#374151; cursor:pointer; font-family:inherit; transition:background .15s; }
.btn-keep:hover { background:#f9fafb; }
.btn-confirm-cancel { flex:1; padding:11px; border-radius:12px; border:none; background:linear-gradient(135deg,#dc2626,#b91c1c); color:#fff; font-size:0.85rem; font-weight:700; cursor:pointer; font-family:inherit; box-shadow:0 3px 10px rgba(220,38,38,.25); transition:all .15s; }
.btn-confirm-cancel:hover { transform:translateY(-1px); }

.mem-flash { display:flex; align-items:center; gap:10px; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:14px; padding:13px 18px; margin-bottom:20px; font-size:0.88rem; color:#166534; font-weight:600; }

.mem-history { background:var(--white); border-radius:var(--radius-md); border:1px solid var(--border); overflow:hidden; box-shadow:0 12px 30px rgba(0,0,0,.06); }
.mem-history-head { padding:20px 24px; border-bottom:1px solid var(--border); display:flex; align-items:center; justify-content:space-between; gap:16px; }
.mem-history-title { font-size:1rem; font-weight:700; margin:0; color:var(--ink); display:flex; align-items:center; gap:8px; }
.mem-history-title i { color:var(--pistachio-dark); }
.mem-history-sub { font-size:0.8rem; color:var(--ink-muted); margin:3px 0 0; }
.mem-history-count { background:var(--cream); border:1px solid var(--border); border-radius:100px; padding:3px 12px; font-size:0.78rem; font-weight:600; color:var(--ink-muted); white-space:nowrap; }
.mem-history-table-wrap { overflow-x:auto; }
.mem-history-table { width:100%; border-collapse:collapse; }
.mem-history-table thead tr { background:var(--cream); font-size:0.75rem; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--ink-muted); }
.mem-history-table th { padding:10px 16px; text-align:left; }
.mem-history-table td { padding:12px 16px; }
.mem-history-table th:first-child,
.mem-history-table td:first-child { padding-left:20px; }
.mem-history-row { border-top:1px solid var(--border); transition:background .18s; }
.mem-history-row:hover { background:rgba(106,145,88,.05); }
.mem-history-creator { font-weight:600; font-size:0.88rem; color:var(--ink); }
.mem-history-plan { font-size:0.75rem; color:var(--ink-muted); }
.mem-history-amount { font-weight:700; color:var(--ink-muted); }
.mem-history-amount.is-paid { color:var(--pistachio-dark); }
.mem-history-status { display:inline-flex; align-items:center; padding:3px 10px; border-radius:100px; font-size:0.75rem; font-weight:700; border:1px solid transparent; }
.mem-history-status.status-active { background:#dcfce7; color:#166534; border-color:#bbf7d0; }
.mem-history-status.status-cancelled { background:#fef3c7; color:#b45309; border-color:#fcd34d; }
.mem-history-status.status-expired { background:#f1f5f9; color:#64748b; border-color:#cbd5e1; }
.mem-history-status.status-pending { background:#fef9c3; color:#ca8a04; border-color:#fde68a; }
.mem-history-date { font-size:0.82rem; color:var(--ink-muted); white-space:nowrap; }

/* ════════════════════════════════════════════════
   DARK MODE
════════════════════════════════════════════════ */
[data-theme="dark"] .mem-page { color:var(--ink); }
[data-theme="dark"] .mem-filter { background:#151922; border-color:#2a313c; color:#c3cad3; }
[data-theme="dark"] .mem-filter:hover { background:#1b2a1a; border-color:#426144; color:#d8edca; }
[data-theme="dark"] .mem-filter:not(.active) .mem-filter-count { background:#0f1117; color:#cde6bd; }
[data-theme="dark"] .mem-card { background:linear-gradient(180deg,#181c26 0%,#151922 100%); border-color:#2a313c; box-shadow:0 18px 40px rgba(0,0,0,.22); }
[data-theme="dark"] .mem-card.status-active { border-color:#285437; }
[data-theme="dark"] .mem-card.status-pending { border-color:#6b561f; }
[data-theme="dark"] .mem-card.status-cancelled,
[data-theme="dark"] .mem-card.status-expired { opacity:1; border-color:#303641; }
[data-theme="dark"] .mem-card:hover { box-shadow:0 22px 50px rgba(0,0,0,.3); }
[data-theme="dark"] .mem-author-avatar { border-color:#303744; }
[data-theme="dark"] .mem-plan-name { color:#c3c9d3; }
[data-theme="dark"] .mem-badge.cancelled { background:#1c2129; color:#cfd6de; }
[data-theme="dark"] .mem-badge.expired { background:rgba(220,38,38,.12); color:#fda4af; }
[data-theme="dark"] .mem-meta-item { color:#bcc4cf; }
[data-theme="dark"] .mem-meta-item i { color:#8fbc74; opacity:1; }

/* ── Payment Ref code dark mode ─────────────────────────── */
[data-theme="dark"] .mem-meta-code {
  background: #0f1117;
  border-color: #2d3440;
  color: #e2e8f0;
}

/* ── History table payment ref code dark mode ───────────── */
[data-theme="dark"] .mem-history-code {
  background: #0f1117;
  border-color: #2a313c;
  color: #e2e8f0;
}

[data-theme="dark"] .mem-progress-label { color:#a9b1bc; }
[data-theme="dark"] .mem-progress-track { background:#0f1117; border:1px solid #252b35; }
[data-theme="dark"] .mem-note.pending { background:rgba(245,158,11,.12); border-color:rgba(245,158,11,.28); }
[data-theme="dark"] .mem-note.pending .mem-note-title { color:#f7c86b; }
[data-theme="dark"] .mem-note.pending .mem-note-desc { color:#efc57b; }
[data-theme="dark"] .mem-note.ended { background:#12161d; border-color:#2a313c; color:#b6bfca; }
[data-theme="dark"] .mem-benefit-tag { background:rgba(143,188,116,.12); border-color:rgba(143,188,116,.28); color:#d6eac8; }
[data-theme="dark"] .mem-benefit-tag.mem-benefit-tag-more { background:#12161d; border-color:#2a313c; color:#b3bcc6; }
[data-theme="dark"] .mem-card-footer { border-top-color:#252b35; background:linear-gradient(180deg,rgba(255,255,255,.02),rgba(15,17,23,.22)); }
[data-theme="dark"] .btn-cancel-mem { background:#12161d; border-color:#313844; color:#d0d5db; }
[data-theme="dark"] .btn-cancel-mem:hover { background:#2a1518; border-color:#7f1d1d; color:#fca5a5; }
[data-theme="dark"] .btn-rejoin { background:#12161d; border-color:#303744; color:#c8e8b5; }
[data-theme="dark"] .btn-rejoin:hover { background:#1b2a1a; border-color:#3d6a3f; color:#e1f4d6; }
[data-theme="dark"] .mem-footer-status { color:#98a4b2; }
[data-theme="dark"] .mem-excl-badge { background:linear-gradient(135deg,rgba(251,191,36,.16),rgba(245,158,11,.24)); color:#f7cf6b; border:1px solid rgba(251,191,36,.2); }
[data-theme="dark"] .mem-modal { background:#181c26; border:1px solid #2a313c; box-shadow:0 24px 60px rgba(0,0,0,.45); }
[data-theme="dark"] .mem-modal-loss { background:#10141b; border-color:#2a313c; }
[data-theme="dark"] .mem-modal-loss-item { color:#d0d5dd; border-bottom-color:#252b35; }
[data-theme="dark"] .mem-modal-footer { background:#181c26; border-top-color:#252b35; }
[data-theme="dark"] .btn-keep { background:#12161d; border-color:#313844; color:#d1d7df; }
[data-theme="dark"] .btn-keep:hover { background:#1a1f28; }
[data-theme="dark"] .mem-flash { background:rgba(34,197,94,.12); border-color:rgba(34,197,94,.22); color:#98e1ae; }
[data-theme="dark"] .mem-history { background:linear-gradient(180deg,#181c26 0%,#151922 100%); border-color:#2a313c; box-shadow:0 18px 40px rgba(0,0,0,.24); }
[data-theme="dark"] .mem-history-count { background:#0f1117; border-color:#2a313c; color:#b6bfca; }
[data-theme="dark"] .mem-history-table thead tr { background:#10141b; color:#a8b1bc; }
[data-theme="dark"] .mem-history-row:hover { background:rgba(143,188,116,.06); }
[data-theme="dark"] .mem-history-status.status-active { background:rgba(34,197,94,.14); color:#9ee3b1; border-color:rgba(34,197,94,.26); }
[data-theme="dark"] .mem-history-status.status-cancelled { background:rgba(245,158,11,.14); color:#f7c86b; border-color:rgba(245,158,11,.26); }
[data-theme="dark"] .mem-history-status.status-expired { background:rgba(148,163,184,.14); color:#cbd5e1; border-color:rgba(148,163,184,.22); }
[data-theme="dark"] .mem-history-status.status-pending { background:rgba(250,204,21,.14); color:#fde68a; border-color:rgba(250,204,21,.24); }

@media(max-width:600px) {
  .mem-stats { grid-template-columns:repeat(2,1fr); }
  .mem-hero  { padding:24px 20px; }
  .mem-card-body { padding:16px 18px; }
  .mem-card-footer { padding:12px 18px 16px; }
  .mem-meta { gap:12px; }
  .mem-history-head { padding:18px; align-items:flex-start; flex-direction:column; }
  .mem-history-count { align-self:flex-start; }
}
</style>

<div class="mem-page">

  <?php if (isset($_GET['cancelled'])): ?>
  <div class="mem-flash"><i class="fa-solid fa-circle-check"></i> Membership cancelled successfully.</div>
  <?php endif; ?>

  <!-- ── Hero ──────────────────────────────────────────────────────────────── -->
  <div class="mem-hero">
    <div class="mem-hero-top">
      <div>
        <div class="mem-hero-title">My Memberships</div>
        <div class="mem-hero-sub">Manage all your creator subscriptions in one place</div>
      </div>
      <a href="<?= SITE_URL ?>/blog.php" style="display:inline-flex;align-items:center;gap:7px;padding:10px 20px;border-radius:12px;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.2);color:#fff;font-size:0.82rem;font-weight:700;text-decoration:none;transition:background .18s;white-space:nowrap" onmouseover="this.style.background='rgba(255,255,255,.2)'" onmouseout="this.style.background='rgba(255,255,255,.12)'">
        <i class="fa-solid fa-compass"></i> Discover Creators
      </a>
    </div>
    <div class="mem-stats">
      <div class="mem-stat"><div class="mem-stat-val"><?= $counts['active'] ?></div><div class="mem-stat-lbl">Active</div></div>
      <div class="mem-stat"><div class="mem-stat-val"><?= $counts['all'] ?></div><div class="mem-stat-lbl">Total Joined</div></div>
      <div class="mem-stat"><div class="mem-stat-val">₹<?= number_format((float)($stats['monthly_spend'] ?? 0), 0) ?></div><div class="mem-stat-lbl">Monthly</div></div>
      <div class="mem-stat"><div class="mem-stat-val">₹<?= number_format((float)($stats['total_spent'] ?? 0), 0) ?></div><div class="mem-stat-lbl">Total Spent</div></div>
    </div>
  </div>

  <!-- ── Filter Tabs ────────────────────────────────────────────────────────── -->
  <div class="mem-filters">
    <?php
    $filters = [
      'all'       => ['All', 'fa-layer-group'],
      'active'    => ['Active', 'fa-circle-check'],
      'pending'   => ['Pending', 'fa-clock'],
      'cancelled' => ['Cancelled', 'fa-ban'],
      'expired'   => ['Expired', 'fa-calendar-xmark'],
    ];
    foreach ($filters as $key => [$label, $icon]):
      if ($key !== 'all' && $counts[$key] === 0) continue;
    ?>
    <a href="?filter=<?= $key ?>" class="mem-filter <?= $filter === $key ? 'active' : '' ?>">
      <i class="fa-solid <?= $icon ?>" style="font-size:0.75rem"></i> <?= $label ?>
      <span class="mem-filter-count"><?= $counts[$key] ?></span>
    </a>
    <?php endforeach; ?>
  </div>

  <!-- ── Cards ─────────────────────────────────────────────────────────────── -->
  <?php if (empty($subs)): ?>
  <div class="mem-empty">
    <span class="mem-empty-icon">🌿</span>
    <div class="mem-empty-title">
      <?= $filter === 'all' ? 'No memberships yet' : 'No ' . ucfirst($filter) . ' memberships' ?>
    </div>
    <div class="mem-empty-desc">
      <?php if ($filter === 'all'): ?>
        Support your favourite creators and unlock exclusive content — find authors you love and join their membership.
      <?php else: ?>
        You don't have any <?= $filter ?> memberships right now.
      <?php endif; ?>
    </div>
    <?php if ($filter === 'all'): ?>
    <a href="<?= SITE_URL ?>/blog.php" class="btn-view-author" style="display:inline-flex">
      <i class="fa-solid fa-compass"></i> Explore Creators
    </a>
    <?php else: ?>
    <a href="?filter=all" class="btn-view-author" style="display:inline-flex">← View All</a>
    <?php endif; ?>
  </div>

  <?php else: ?>
  <?php foreach ($subs as $sub):
    $status      = $sub['status'];
    $days_left   = ($sub['expires_at'] && $sub['started_at']) ? daysLeft($sub['expires_at']) : null;
    $progress    = ($sub['expires_at'] && $sub['started_at']) ? daysProgress($sub['started_at'], $sub['expires_at']) : 0;
    $is_expiring = ($status === 'active' && $days_left !== null && $days_left <= 5);
    $benefits    = array_filter(array_map('trim', explode("\n", $sub['plan_benefits'] ?? '')));
    $initials    = strtoupper(substr($sub['author_name'], 0, 1));
    $modal_id    = 'cancelModal_' . $sub['id'];
  ?>
  <div class="mem-card status-<?= $status ?>">
    <div class="mem-card-bar"></div>
    <div class="mem-card-body">

      <div class="mem-card-header">
        <?php if ($sub['author_avatar']): ?>
        <img src="<?= SITE_URL ?>/uploads/<?= htmlspecialchars($sub['author_avatar']) ?>" class="mem-author-avatar" alt="">
        <?php else: ?>
        <div class="mem-author-initials"><?= $initials ?></div>
        <?php endif; ?>
        <div style="flex:1">
          <div class="mem-author-name"><?= htmlspecialchars($sub['author_name']) ?></div>
          <div class="mem-plan-name"><i class="fa-solid fa-crown" style="color:#d97706;font-size:0.7rem;margin-right:3px"></i><?= htmlspecialchars($sub['plan_title']) ?></div>
        </div>
        <div style="display:flex;flex-direction:column;align-items:flex-end;gap:7px">
          <span class="mem-badge <?= $status ?>">
            <span class="mem-badge-dot"></span>
            <?= ucfirst($status) ?>
          </span>
          <?php if ($sub['exclusive_posts'] > 0): ?>
          <span class="mem-excl-badge">
            <i class="fa-solid fa-star" style="font-size:0.65rem"></i>
            <?= $sub['exclusive_posts'] ?> exclusive post<?= $sub['exclusive_posts'] !== '1' ? 's' : '' ?>
          </span>
          <?php endif; ?>
        </div>
      </div>

      <!-- Meta info row — payment ref uses .mem-meta-code for dark mode -->
      <div class="mem-meta">
        <div class="mem-meta-item">
          <i class="fa-solid fa-indian-rupee-sign"></i>
          <span>₹<?= number_format((float)$sub['amount_paid'], 0) ?>/month</span>
        </div>
        <?php if ($sub['payment_method']): ?>
        <div class="mem-meta-item">
          <i class="fa-solid fa-credit-card"></i>
          <span><?= htmlspecialchars(ucwords(str_replace('_',' ',$sub['payment_method']))) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($sub['payment_ref']): ?>
        <div class="mem-meta-item">
          <i class="fa-solid fa-receipt"></i>
          <!-- .mem-meta-code applies correct bg/color in both light and dark mode -->
          <code class="mem-meta-code"><?= htmlspecialchars(substr($sub['payment_ref'], 0, 20)) ?></code>
        </div>
        <?php endif; ?>
        <div class="mem-meta-item">
          <i class="fa-solid fa-calendar-plus"></i>
          <span>Joined <?= date('d M Y', strtotime($sub['created_at'])) ?></span>
        </div>
        <?php if ($status === 'active' && $sub['expires_at']): ?>
        <div class="mem-meta-item" style="<?= $is_expiring ? 'color:#dc2626;font-weight:700' : '' ?>">
          <i class="fa-solid fa-calendar-check" style="<?= $is_expiring ? 'color:#dc2626' : '' ?>"></i>
          <span><?= $is_expiring ? '⚠ ' : '' ?>Renews <?= date('d M Y', strtotime($sub['expires_at'])) ?></span>
        </div>
        <?php endif; ?>
      </div>

      <?php if ($status === 'active' && $sub['started_at'] && $sub['expires_at']): ?>
      <div class="mem-progress-wrap">
        <div class="mem-progress-label">
          <span><?= $is_expiring ? '<span style="color:#dc2626;font-weight:700">Expiring soon!</span>' : 'Membership period' ?></span>
          <span><?= $days_left ?> day<?= $days_left !== 1 ? 's' : '' ?> remaining</span>
        </div>
        <div class="mem-progress-track">
          <div class="mem-progress-bar <?= $is_expiring ? 'danger' : '' ?>" style="width:<?= $progress ?>%"></div>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($status === 'pending'): ?>
      <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:12px;padding:12px 15px;margin-bottom:16px;display:flex;align-items:flex-start;gap:9px">
        <i class="fa-solid fa-clock" style="color:#d97706;font-size:0.85rem;margin-top:2px;flex-shrink:0"></i>
        <div>
          <div style="font-size:0.82rem;font-weight:700;color:#92400e;margin-bottom:2px">Awaiting Author Approval</div>
          <div style="font-size:0.78rem;color:#b45309;line-height:1.5">Your payment has been submitted and is being reviewed. You'll receive a notification once approved.</div>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($status === 'cancelled' || $status === 'expired'): ?>
      <div style="background:#f9fafb;border:1px solid #f3f4f6;border-radius:12px;padding:11px 14px;margin-bottom:16px;font-size:0.82rem;color:var(--ink-muted)">
        <?php if ($status === 'cancelled'): ?>
          <i class="fa-solid fa-ban" style="color:#9ca3af;margin-right:6px"></i>Membership cancelled<?= $sub['expires_at'] ? ' on ' . date('d M Y', strtotime($sub['expires_at'])) : '' ?>.
        <?php else: ?>
          <i class="fa-solid fa-calendar-xmark" style="color:#f87171;margin-right:6px"></i>Membership expired<?= $sub['expires_at'] ? ' on ' . date('d M Y', strtotime($sub['expires_at'])) : '' ?>.
        <?php endif; ?>
        Re-join to restore access to exclusive content.
      </div>
      <?php endif; ?>

      <?php if (!empty($benefits)): ?>
      <div class="mem-benefits">
        <?php foreach (array_slice($benefits, 0, 5) as $benefit): ?>
        <span class="mem-benefit-tag">
          <i class="fa-solid fa-check" style="font-size:0.6rem"></i>
          <?= htmlspecialchars($benefit) ?>
        </span>
        <?php endforeach; ?>
        <?php if (count($benefits) > 5): ?>
        <span class="mem-benefit-tag" style="background:var(--cream);color:var(--ink-muted);border-color:var(--border)">
          +<?= count($benefits) - 5 ?> more
        </span>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="mem-card-footer">
      <div class="mem-action-group">
        <a href="<?= SITE_URL ?>/author.php?id=<?= $sub['author_id'] ?>" class="btn-view-author">
          <i class="fa-solid fa-user-pen" style="font-size:0.75rem"></i>
          Visit <?= htmlspecialchars(explode(' ', $sub['author_name'])[0]) ?>'s Page
        </a>
        <?php if ($status === 'active'): ?>
        <button type="button" class="btn-cancel-mem" onclick="openCancelModal('<?= $modal_id ?>', <?= htmlspecialchars(json_encode($sub['author_name'])) ?>, '<?= htmlspecialchars($sub['plan_title']) ?>')">
          <i class="fa-solid fa-circle-xmark" style="font-size:0.78rem"></i> Cancel
        </button>
        <?php elseif ($status === 'cancelled' || $status === 'expired'): ?>
        <a href="<?= SITE_URL ?>/membership-checkout.php?author=<?= $sub['author_id'] ?>" class="btn-rejoin">
          <i class="fa-solid fa-rotate-right" style="font-size:0.75rem"></i> Re-join
        </a>
        <?php endif; ?>
      </div>
      <div style="font-size:0.75rem;color:var(--ink-faint)">
        <?php if ($status === 'active'): ?>
          <i class="fa-solid fa-shield-halved" style="color:var(--pistachio);margin-right:4px"></i>Secured payment
        <?php elseif ($status === 'pending'): ?>
          <i class="fa-solid fa-hourglass-half" style="color:#d97706;margin-right:4px"></i>Review in progress
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>

</div>

<?php foreach ($subs as $sub):
  if ($sub['status'] !== 'active') continue;
  $modal_id  = 'cancelModal_' . $sub['id'];
  $days_left = ($sub['expires_at'] && $sub['started_at']) ? daysLeft($sub['expires_at']) : null;
?>
<div class="mem-modal-bg" id="<?= $modal_id ?>">
  <div class="mem-modal">
    <div class="mem-modal-head">
      <div class="mem-modal-head-icon">🚫</div>
      <div style="font-size:1.1rem;font-weight:800;color:#fff;margin-bottom:3px">Cancel Membership?</div>
      <div style="font-size:0.78rem;color:rgba(255,255,255,.7)">
        <?= htmlspecialchars($sub['plan_title']) ?> · <?= htmlspecialchars($sub['author_name']) ?>
      </div>
    </div>
    <div class="mem-modal-body">
      <div class="mem-modal-loss">
        <div style="font-size:0.7rem;font-weight:700;color:#9ca3af;text-transform:uppercase;letter-spacing:.07em;margin-bottom:10px">You'll immediately lose</div>
        <?php foreach (['Access to all exclusive members-only posts','Priority author support','Early access to new content'] as $loss): ?>
        <div class="mem-modal-loss-item">
          <i class="fa-solid fa-xmark" style="color:#dc2626;font-size:0.73rem;flex-shrink:0"></i>
          <span><?= $loss ?></span>
        </div>
        <?php endforeach; ?>
        <?php if ($days_left !== null && $days_left > 0): ?>
        <div class="mem-modal-loss-item">
          <i class="fa-solid fa-xmark" style="color:#dc2626;font-size:0.73rem;flex-shrink:0"></i>
          <span><?= $days_left ?> remaining day<?= $days_left !== 1 ? 's' : '' ?> of access</span>
        </div>
        <?php endif; ?>
      </div>
      <div class="mem-modal-warn">
        <i class="fa-solid fa-triangle-exclamation" style="color:#dc2626;font-size:0.85rem;margin-top:2px;flex-shrink:0"></i>
        <div style="font-size:0.81rem;color:#991b1b;line-height:1.5">
          <strong>No refund</strong> for the remaining period. You can re-join anytime.
        </div>
      </div>
    </div>
    <div class="mem-modal-footer">
      <div class="mem-modal-btns">
        <button type="button" class="btn-keep" onclick="closeCancelModal('<?= $modal_id ?>')">Keep Membership</button>
        <form method="POST" style="flex:1">
          <input type="hidden" name="action" value="cancel_membership">
          <input type="hidden" name="author_id" value="<?= $sub['author_id'] ?>">
          <button type="submit" class="btn-confirm-cancel" style="width:100%">Yes, Cancel Now</button>
        </form>
      </div>
    </div>
  </div>
</div>
<?php endforeach; ?>

<script>
function openCancelModal(id) {
  document.getElementById(id).classList.add('open');
  document.body.style.overflow = 'hidden';
}
function closeCancelModal(id) {
  document.getElementById(id).classList.remove('open');
  document.body.style.overflow = '';
}
document.querySelectorAll('.mem-modal-bg').forEach(function(bg) {
  bg.addEventListener('click', function(e) {
    if (e.target === bg) { bg.classList.remove('open'); document.body.style.overflow = ''; }
  });
});
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    document.querySelectorAll('.mem-modal-bg.open').forEach(function(m) {
      m.classList.remove('open'); document.body.style.overflow = '';
    });
  }
});
</script>

<?php if (!empty($history_rows)): ?>
<section class="section" style="padding-top:0">
  <div class="container" style="max-width:900px">
    <div style="background:var(--white);border-radius:var(--radius-md);border:1px solid var(--border);overflow:hidden">
      <div style="padding:20px 24px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between">
        <div>
          <h3 style="font-size:1rem;font-weight:700;margin:0">📋 Payment History</h3>
          <p style="font-size:0.8rem;color:var(--ink-muted);margin:3px 0 0">Previous memberships — all payments are non-refundable and kept with the creator</p>
        </div>
        <span style="background:var(--cream);border:1px solid var(--border);border-radius:100px;padding:3px 12px;font-size:0.78rem;font-weight:600;color:var(--ink-muted)"><?= count($history_rows) ?> record<?= count($history_rows)>1?'s':'' ?></span>
      </div>
      <div style="overflow-x:auto">
        <table style="width:100%;border-collapse:collapse">
          <thead>
            <tr style="background:var(--cream);font-size:0.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--ink-muted)">
              <th style="padding:10px 20px;text-align:left">Creator</th>
              <th style="padding:10px 16px;text-align:left">Amount</th>
              <th style="padding:10px 16px;text-align:left">Payment Ref</th>
              <th style="padding:10px 16px;text-align:left">Status</th>
              <th style="padding:10px 16px;text-align:left">Joined</th>
              <th style="padding:10px 16px;text-align:left">Ended</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($history_rows as $hr): ?>
            <tr style="border-top:1px solid var(--border)">
              <td style="padding:12px 20px">
                <div style="font-weight:600;font-size:0.88rem"><?= htmlspecialchars($hr['author_name']) ?></div>
                <div style="font-size:0.75rem;color:var(--ink-muted)"><?= htmlspecialchars($hr['plan_title'] ?? 'Member') ?></div>
              </td>
              <td style="padding:12px 16px;font-weight:700;color:<?= in_array($hr['status'],['active','cancelled','expired'])?'var(--pistachio-dark)':'var(--ink-muted)' ?>">
                <?= in_array($hr['status'],['active','cancelled','expired']) ? '₹'.number_format($hr['amount_paid'],0) : '—' ?>
              </td>
              <td style="padding:12px 16px">
                <?php if ($hr['payment_ref']): ?>
                <!-- .mem-history-code handles dark mode via CSS — no inline background -->
                <code class="mem-history-code"><?= htmlspecialchars(substr($hr['payment_ref'],0,20)) ?></code>
                <?php else: ?><span style="color:var(--ink-muted)">—</span><?php endif; ?>
              </td>
              <td style="padding:12px 16px">
                <?php
                $sc = [
                  'active'    => 'background:#dcfce7;color:#16a34a',
                  'cancelled' => 'background:#fef3c7;color:#b45309',
                  'expired'   => 'background:#f1f5f9;color:#64748b',
                  'pending'   => 'background:#fef9c3;color:#ca8a04',
                ];
                $sty = $sc[$hr['status']] ?? 'background:#f3f4f6;color:#6b7280';
                ?>
                <span style="<?= $sty ?>;padding:3px 10px;border-radius:100px;font-size:0.75rem;font-weight:700;display:inline-block"><?= ucfirst($hr['status']) ?></span>
              </td>
              <td style="padding:12px 16px;font-size:0.82rem;color:var(--ink-muted)"><?= date('M j, Y', strtotime($hr['created_at'])) ?></td>
              <td style="padding:12px 16px;font-size:0.82rem;color:var(--ink-muted)">
                <?= $hr['expires_at'] ? date('M j, Y', strtotime($hr['expires_at'])) : '—' ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</section>
<?php endif; ?>

<?php require_once 'includes/footer.php'; ?>