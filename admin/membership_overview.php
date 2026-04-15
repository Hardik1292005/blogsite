<?php
require_once __DIR__ . '/../config/database.php';
$admin_page  = 'membership_overview';
$admin_title = 'Membership Overview';
if (!isAdmin()) { header('Location: ' . SITE_URL . '/admin/'); exit; }

// ════════════════════════════════════════════════════════════════════════════
// Load ALL subscription rows then compute stats in PHP — same approach as
// membership_admin.php and membership_view.php so numbers always match.
// ════════════════════════════════════════════════════════════════════════════
$all_subs_q = $conn->query("
    SELECT ms.*, u_sub.name as sub_name, u_sub.email as sub_email,
           u_sub.profile_image as sub_img, u_auth.name as auth_name
    FROM membership_subscriptions ms
    JOIN users u_sub  ON ms.subscriber_id = u_sub.id
    JOIN users u_auth ON ms.author_id     = u_auth.id
    ORDER BY ms.created_at DESC, ms.id DESC
");
$all_subs_raw = [];
while ($r = $all_subs_q->fetch_assoc()) $all_subs_raw[] = $r;

// Latest row per (author_id, subscriber_id) pair
$latest_per_pair = [];
foreach ($all_subs_raw as $row) {
    $key = $row['author_id'] . '_' . $row['subscriber_id'];
    if (!isset($latest_per_pair[$key])) {
        $latest_per_pair[$key] = $row;
    }
}
$latest_rows = array_values($latest_per_pair);

// ── Site-wide stats ───────────────────────────────────────────────────────
$total_active    = count(array_filter($latest_rows, fn($s) => $s['status'] === 'active'));
$total_pending   = count(array_filter($all_subs_raw, fn($s) => $s['status'] === 'pending'));
$total_cancelled = count(array_filter($latest_rows, fn($s) => in_array($s['status'], ['cancelled','expired'])));
$total_revenue   = array_sum(array_column(
    array_filter($all_subs_raw, fn($s) => in_array($s['status'], ['active','cancelled','expired'])),
    'amount_paid'
));
$total_plans = (int)$conn->query("SELECT COUNT(*) c FROM membership_plans WHERE is_active=1")->fetch_assoc()['c'];

// ── Per-plan stats (computed in PHP, matching membership_view.php logic) ──
// Step 1: sum earnings from ALL paid rows per author
$plan_stats = [];
foreach ($all_subs_raw as $row) {
    $aid = $row['author_id'];
    if (!isset($plan_stats[$aid])) {
        $plan_stats[$aid] = ['earned' => 0, 'active' => 0, 'cancelled' => 0];
    }
    if (in_array($row['status'], ['active','cancelled','expired'])) {
        $plan_stats[$aid]['earned'] += (float)$row['amount_paid'];
    }
}
// Step 2: active/cancelled counts from latest row per pair per author
foreach ($latest_rows as $row) {
    $aid = $row['author_id'];
    if (!isset($plan_stats[$aid])) {
        $plan_stats[$aid] = ['earned' => 0, 'active' => 0, 'cancelled' => 0];
    }
    if ($row['status'] === 'active') {
        $plan_stats[$aid]['active']++;
    } elseif (in_array($row['status'], ['cancelled','expired'])) {
        $plan_stats[$aid]['cancelled']++;
    }
}

// ── Load active plans ─────────────────────────────────────────────────────
$plans_q = $conn->query("
    SELECT mp.*, u.name as author_name
    FROM membership_plans mp
    JOIN users u ON mp.author_id = u.id
    WHERE mp.is_active = 1
    ORDER BY mp.price DESC
");
$plans = [];
while ($p = $plans_q->fetch_assoc()) $plans[] = $p;

// ── Tab-filtered subscriptions for the table ──────────────────────────────
$tab = $_GET['tab'] ?? 'all';
if ($tab === 'active') {
    $table_rows = array_filter($latest_rows, fn($s) => $s['status'] === 'active');
} elseif ($tab === 'cancelled') {
    $table_rows = array_filter($latest_rows, fn($s) => in_array($s['status'], ['cancelled','expired']));
} elseif ($tab === 'pending') {
    $table_rows = array_filter($all_subs_raw, fn($s) => $s['status'] === 'pending');
} else {
    // All: latest row per pair, sorted pending-first then active, then by date
    $table_rows = $latest_rows;
    usort($table_rows, function($a, $b) {
        $order = ['pending'=>0, 'active'=>1, 'cancelled'=>2, 'expired'=>3];
        $oa = $order[$a['status']] ?? 4;
        $ob = $order[$b['status']] ?? 4;
        if ($oa !== $ob) return $oa - $ob;
        return strtotime($b['created_at']) - strtotime($a['created_at']);
    });
}

require_once __DIR__ . '/header.php';
?>

<div class="admin-page-header">
  <div>
    <h1 class="admin-page-title">👑 Membership Overview</h1>
    <p class="admin-page-subtitle">Manage all membership plans and subscribers across the site</p>
  </div>
</div>

<!-- Stats -->
<div class="stats-grid" style="margin-bottom:28px">
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:var(--pistachio-pale)"><i class="fa-solid fa-crown" style="color:#d97706"></i></div></div>
    <div class="stat-value" style="color:#d97706"><?= $total_plans ?></div>
    <div class="stat-label">Active Plans</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:var(--pistachio-pale)"><i class="fa-solid fa-users" style="color:#065f46"></i></div></div>
    <div class="stat-value" style="color:var(--pistachio-dark)"><?= $total_active ?></div>
    <div class="stat-label">Active Members</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#fef2f2"><i class="fa-solid fa-ban" style="color:#dc2626"></i></div></div>
    <div class="stat-value" style="color:#dc2626"><?= $total_cancelled ?></div>
    <div class="stat-label">Cancelled</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:rgba(217,119,6,0.12)"><i class="fa-solid fa-clock" style="color:#92400e"></i></div></div>
    <div class="stat-value" style="color:#d97706"><?= $total_pending ?></div>
    <div class="stat-label">Pending Approvals</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:var(--pistachio-pale)"><i class="fa-solid fa-indian-rupee-sign" style="color:#059669"></i></div></div>
    <div class="stat-value" style="color:var(--pistachio-dark)">₹<?= number_format($total_revenue, 0) ?></div>
    <div class="stat-label">Total Revenue</div>
  </div>
</div>

<!-- Active Plans Table -->
<div class="admin-card" style="margin-bottom:28px">
  <div class="admin-card-header">
    <div class="admin-card-title">📋 Active Membership Plans</div>
  </div>
  <!-- Search bar -->
  <div style="padding:16px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
    <div style="position:relative;flex:1">
      <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.85rem;pointer-events:none"></i>
      <input type="text" id="planSearch" class="search-input"
             placeholder="Search plans by author or plan name..."
             style="width:100%;padding-left:36px;font-size:0.88rem"
             autocomplete="off" />
    </div>
    <span id="planSearchCount" style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap"></span>
  </div>
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead>
        <tr><th>Author</th><th>Plan</th><th>Price</th><th>Active Members</th><th>Cancelled</th><th>Total Earned</th><th>Action</th></tr>
      </thead>
      <tbody id="planTableBody">
        <?php foreach ($plans as $p):
          $ps = $plan_stats[$p['author_id']] ?? ['active'=>0,'cancelled'=>0,'earned'=>0];
        ?>
        <tr data-plan="<?= htmlspecialchars(strtolower(($p['author_name'] ?? '') . ' ' . ($p['title'] ?? ''))) ?>">
          <td style="font-weight:600"><?= htmlspecialchars($p['author_name']) ?></td>
          <td>
            <span style="display:inline-flex;align-items:center;gap:5px">
              <span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706)"><i class="fa-solid fa-star" style="font-size:0.35rem;color:#fff"></i></span>
              <?= htmlspecialchars($p['title']) ?>
            </span>
          </td>
          <td style="font-weight:700">₹<?= number_format($p['price'], 0) ?>/mo</td>
          <td>
            <span class="status-badge status-active"><?= $ps['active'] ?> active</span>
          </td>
          <td>
            <?php if ($ps['cancelled'] > 0): ?>
            <span class="status-badge status-cancelled"><?= $ps['cancelled'] ?> cancelled</span>
            <?php else: ?>
            <span style="color:var(--ink-faint);font-size:0.82rem">—</span>
            <?php endif; ?>
          </td>
          <td style="font-weight:700;color:var(--pistachio-dark)">₹<?= number_format($ps['earned'], 0) ?></td>
          <td><a href="membership_view.php?author=<?= $p['author_id'] ?>" class="btn btn-ghost btn-sm">View Plan →</a></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($plans)): ?>
        <tr><td colspan="7" style="text-align:center;padding:40px;color:var(--ink-muted)">No active plans yet.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="planNoResults" style="display:none;text-align:center;padding:48px;color:var(--ink-muted)">
      <div style="font-size:2rem;margin-bottom:8px">👑</div>
      <div style="font-weight:600">No plans match your search</div>
    </div>
  </div>
</div>

<!-- All Subscriptions -->
<div class="admin-card">
  <div class="admin-card-header">
    <div class="admin-card-title">👥 All Subscriptions</div>
    <div style="display:flex;gap:8px">
      <?php foreach(['all'=>'All','active'=>'Active','pending'=>'Pending','cancelled'=>'Cancelled'] as $k=>$v): ?>
      <a href="?tab=<?= $k ?>" class="btn btn-sm <?= $tab===$k?'btn-primary':'btn-ghost' ?>"><?= $v ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <!-- Search bar -->
  <div style="padding:16px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
    <div style="position:relative;flex:1">
      <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.85rem;pointer-events:none"></i>
      <input type="text" id="subSearch" class="search-input"
             placeholder="Search subscribers, authors, email or payment ref..."
             style="width:100%;padding-left:36px;font-size:0.88rem"
             autocomplete="off" />
    </div>
    <span id="subSearchCount" style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap"></span>
  </div>
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead>
        <tr><th>Subscriber</th><th>Author</th><th>Status</th><th>Amount</th><th>Payment Ref</th><th>Date</th><th>Expires</th></tr>
      </thead>
      <tbody id="subTableBody">
        <?php if (!empty($table_rows)): foreach ($table_rows as $s): ?>
        <tr data-sub="<?= htmlspecialchars(strtolower(
            ($s['sub_name'] ?? '') . ' ' .
            ($s['sub_email'] ?? '') . ' ' .
            ($s['auth_name'] ?? '') . ' ' .
            ($s['status'] ?? '') . ' ' .
            ($s['payment_ref'] ?? '')
        )) ?>">
          <td>
            <div style="font-weight:600;font-size:0.88rem"><?= htmlspecialchars($s['sub_name']) ?></div>
            <div style="font-size:0.76rem;color:var(--ink-muted)"><?= htmlspecialchars($s['sub_email']) ?></div>
          </td>
          <td style="font-size:0.85rem;font-weight:600"><?= htmlspecialchars($s['auth_name']) ?></td>
          <td><span class="status-badge status-<?= $s['status'] ?>"><?= ucfirst($s['status']) ?></span></td>
          <td style="font-weight:700">₹<?= number_format($s['amount_paid'], 0) ?></td>
          <td>
            <code style="background:var(--cream);color:var(--ink);padding:2px 6px;border-radius:4px;font-size:0.75rem">
              <?= htmlspecialchars($s['payment_ref'] ?? '—') ?>
            </code>
          </td>
          <td style="font-size:0.8rem;color:var(--ink-muted)"><?= date('M j, Y', strtotime($s['created_at'])) ?></td>
          <td style="font-size:0.8rem;color:<?= $s['status']==='active'?'var(--pistachio-dark)':'var(--ink-muted)' ?>">
            <?= $s['expires_at'] ? date('M j, Y', strtotime($s['expires_at'])) : '—' ?>
          </td>
        </tr>
        <?php endforeach; else: ?>
        <tr><td colspan="7" style="text-align:center;padding:40px;color:var(--ink-muted)">No subscriptions found.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="subNoResults" style="display:none;text-align:center;padding:48px;color:var(--ink-muted)">
      <div style="font-size:2rem;margin-bottom:8px">👥</div>
      <div style="font-weight:600">No subscriptions match your search</div>
    </div>
  </div>
</div>

<script>
// ── Live Membership Search (client-side, matches Tags/Categories behavior) ──
(function(){
  function wire(inputId, tbodyId, rowAttr, countId, noId, labelSingular, labelPlural) {
    var input = document.getElementById(inputId);
    var tbody = document.getElementById(tbodyId);
    var count = document.getElementById(countId);
    var noRes = document.getElementById(noId);
    if (!input || !tbody) return;

    input.addEventListener('input', function(){
      var q = input.value.trim().toLowerCase();
      var rows = tbody.querySelectorAll('tr[' + rowAttr + ']');
      var visible = 0;
      rows.forEach(function(r){
        var hay = (r.getAttribute(rowAttr) || '');
        var match = !q || hay.indexOf(q) !== -1;
        r.style.display = match ? '' : 'none';
        if (match) visible++;
      });
      if (q) {
        var lbl = (visible === 1) ? labelSingular : labelPlural;
        if (count) count.textContent = visible + ' ' + lbl + ' found';
        if (noRes) noRes.style.display = visible === 0 ? 'block' : 'none';
      } else {
        if (count) count.textContent = '';
        if (noRes) noRes.style.display = 'none';
      }
    });
  }

  wire('planSearch','planTableBody','data-plan','planSearchCount','planNoResults','plan','plans');
  wire('subSearch','subTableBody','data-sub','subSearchCount','subNoResults','result','results');
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>