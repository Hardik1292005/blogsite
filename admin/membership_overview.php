<?php
require_once __DIR__ . '/../config/database.php';
$admin_page  = 'membership_overview';
$admin_title = 'Membership Overview';
if (!isAdmin()) { header('Location: ' . SITE_URL . '/admin/'); exit; }

// Stats
$total_plans   = (int)$conn->query("SELECT COUNT(*) c FROM membership_plans WHERE is_active=1")->fetch_assoc()['c'];
$total_active  = (int)$conn->query("SELECT COUNT(*) c FROM membership_subscriptions WHERE status='active'")->fetch_assoc()['c'];
$total_pending = (int)$conn->query("SELECT COUNT(*) c FROM membership_subscriptions WHERE status='pending'")->fetch_assoc()['c'];
$total_revenue = (float)($conn->query("SELECT SUM(amount_paid) c FROM membership_subscriptions WHERE status IN ('active','cancelled')")->fetch_assoc()['c'] ?? 0);

// All subscriptions with author + subscriber info
$tab = $_GET['tab'] ?? 'all';
$where = match($tab) {
    'active'   => "WHERE ms.status='active'",
    'pending'  => "WHERE ms.status='pending'",
    'cancelled'=> "WHERE ms.status='cancelled'",
    default    => ''
};

$subs = $conn->query("
    SELECT ms.*, 
           u_sub.name as sub_name, u_sub.email as sub_email, u_sub.profile_image as sub_img,
           u_auth.name as auth_name
    FROM membership_subscriptions ms
    JOIN users u_sub  ON ms.subscriber_id = u_sub.id
    JOIN users u_auth ON ms.author_id     = u_auth.id
    $where
    ORDER BY ms.created_at DESC
");

// All active plans
$plans = $conn->query("
    SELECT mp.*, u.name as author_name,
           (SELECT COUNT(*) FROM membership_subscriptions ms WHERE ms.author_id=mp.author_id AND ms.status='active') as active_members,
           (SELECT SUM(amount_paid) FROM membership_subscriptions ms WHERE ms.author_id=mp.author_id AND ms.status IN ('active','cancelled')) as earned
    FROM membership_plans mp
    JOIN users u ON mp.author_id=u.id
    WHERE mp.is_active=1
    ORDER BY earned DESC
");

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
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead><tr><th>Author</th><th>Plan</th><th>Price</th><th>Active Members</th><th>Total Earned</th><th>Action</th></tr></thead>
      <tbody>
        <?php while($p=$plans->fetch_assoc()): ?>
        <tr>
          <td style="font-weight:600"><?= htmlspecialchars($p['author_name']) ?></td>
          <td>
            <span style="display:inline-flex;align-items:center;gap:5px">
              <span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);"><i class="fa-solid fa-star" style="font-size:0.35rem;color:#fff"></i></span>
              <?= htmlspecialchars($p['title']) ?>
            </span>
          </td>
          <td style="font-weight:700">₹<?= number_format($p['price'],0) ?>/mo</td>
          <td><span class="status-badge status-active"><?= $p['active_members'] ?> active</span></td>
          <td style="font-weight:700;color:var(--pistachio-dark)">₹<?= number_format($p['earned'] ?? 0, 0) ?></td>
          <td><a href="membership_view.php?author=<?= $p['author_id'] ?>" class="btn btn-ghost btn-sm">View Plan →</a></td>
        </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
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
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead><tr><th>Subscriber</th><th>Author</th><th>Status</th><th>Amount</th><th>Payment Ref</th><th>Date</th><th>Expires</th></tr></thead>
      <tbody>
        <?php if($subs && $subs->num_rows > 0): while($s=$subs->fetch_assoc()): ?>
        <tr>
          <td>
            <div style="font-weight:600;font-size:0.88rem"><?= htmlspecialchars($s['sub_name']) ?></div>
            <div style="font-size:0.76rem;color:var(--ink-muted)"><?= htmlspecialchars($s['sub_email']) ?></div>
          </td>
          <td style="font-size:0.85rem;font-weight:600"><?= htmlspecialchars($s['auth_name']) ?></td>
          <td><span class="status-badge status-<?= $s['status'] ?>"><?= ucfirst($s['status']) ?></span></td>
          <td style="font-weight:700">₹<?= number_format($s['amount_paid'],0) ?></td>
          <td><code style="background:var(--cream);color:var(--ink);padding:2px 6px;border-radius:4px;font-size:0.75rem"><?= htmlspecialchars($s['payment_ref'] ?? '-') ?></code></td>
          <td style="font-size:0.8rem;color:var(--ink-muted)"><?= date('M j, Y', strtotime($s['created_at'])) ?></td>
          <td style="font-size:0.8rem;color:<?= $s['status']==='active'?'var(--pistachio-dark)':'var(--ink-muted)' ?>">
            <?= $s['expires_at'] ? date('M j, Y', strtotime($s['expires_at'])) : '—' ?>
          </td>
        </tr>
        <?php endwhile; else: ?>
        <tr><td colspan="7" style="text-align:center;padding:40px;color:var(--ink-muted)">No subscriptions found.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>