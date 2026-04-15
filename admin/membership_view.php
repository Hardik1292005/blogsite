<?php
require_once __DIR__ . '/../config/database.php';
$admin_page  = 'membership_overview';
$admin_title = 'View Membership Plan';
if (!isAdmin()) { header('Location: ' . SITE_URL . '/admin/'); exit; }

$author_id = (int)($_GET['author'] ?? 0);
if (!$author_id) { header('Location: ' . SITE_URL . '/admin/membership_overview.php'); exit; }

$author = $conn->query("SELECT id, name, email, profile_image FROM users WHERE id=$author_id")->fetch_assoc();
if (!$author) { header('Location: ' . SITE_URL . '/admin/membership_overview.php'); exit; }

$plan = $conn->query("SELECT * FROM membership_plans WHERE author_id=$author_id")->fetch_assoc();
$benefits_list = $plan && $plan['benefits']
    ? array_filter(array_map('trim', explode("\n", $plan['benefits'])))
    : [];

// ════════════════════════════════════════════════════════════════════════════
// STATS — load ALL subscription rows then compute in PHP.
//
// WHY NOT SQL subqueries:
//   The previous approach used correlated subqueries like:
//     WHERE ms.id = (SELECT id … ORDER BY created_at DESC, id DESC LIMIT 1)
//   On XAMPP MySQL 5.7 / MariaDB, when two rows share the same created_at
//   timestamp the tie-breaking ORDER BY id DESC is sometimes ignored, so the
//   subquery can return a stale row.  This made active_count = 6 while the
//   actual active subscribers = 5.
//
//   The PHP approach below is identical to what membership_admin.php uses —
//   both pages now share the same counting logic so the numbers always match.
//
// HOW IT WORKS:
//   1. Load every subscription row for this author (ordered newest-first).
//   2. Build $latest_per_sub: first occurrence per subscriber_id = the latest row.
//   3. Compute stats exclusively from $latest_per_sub (current status per person).
//   4. $total_earned sums ALL payment rows (active + cancelled + expired) because
//      every row represents real money received regardless of current status.
// ════════════════════════════════════════════════════════════════════════════

$all_subs_q = $conn->query("
    SELECT ms.*, u.name as sub_name, u.email as sub_email, u.profile_image as sub_img
    FROM membership_subscriptions ms
    JOIN users u ON ms.subscriber_id = u.id
    WHERE ms.author_id = $author_id
    ORDER BY ms.created_at DESC, ms.id DESC
");
$all_subs = [];
while ($r = $all_subs_q->fetch_assoc()) $all_subs[] = $r;

// Latest row per subscriber (first row in DESC order = most recent)
$latest_per_sub = [];
foreach ($all_subs as $row) {
    $sid = $row['subscriber_id'];
    if (!isset($latest_per_sub[$sid])) {
        $latest_per_sub[$sid] = $row;
    }
}
$subscribers = array_values($latest_per_sub);

// ── Correct stat derivation (matches membership_admin.php exactly) ──────────
$active_count    = count(array_filter($subscribers, fn($s) => $s['status'] === 'active'));
$pending_count   = count(array_filter($all_subs,    fn($s) => $s['status'] === 'pending'));
$cancelled_count = count(array_filter($subscribers, fn($s) => in_array($s['status'], ['cancelled','expired'])));

// total_earned = ALL rows that represent a real payment (active + cancelled + expired)
// This matches the membership_admin.php calculation exactly.
$total_earned = array_sum(array_column(
    array_filter($all_subs, fn($s) => in_array($s['status'], ['active','cancelled','expired'])),
    'amount_paid'
));

// Exclusive posts
$posts = $conn->query("
    SELECT id, title, status, views, created_at
    FROM posts WHERE author_id=$author_id AND is_members_only=1
    ORDER BY created_at DESC
");

// Split subscribers for display
$active_subs    = array_filter($subscribers, fn($s) => in_array($s['status'], ['active','pending']));
$cancelled_subs = array_filter($subscribers, fn($s) => in_array($s['status'], ['cancelled','expired']));

// Sort active_subs: pending first, then active; within each group newest first
usort($active_subs, function($a, $b) {
    $order = ['pending' => 0, 'active' => 1];
    $oa = $order[$a['status']] ?? 2;
    $ob = $order[$b['status']] ?? 2;
    if ($oa !== $ob) return $oa - $ob;
    return strtotime($b['created_at']) - strtotime($a['created_at']);
});

$tab = $_GET['tab'] ?? 'plan';

require_once __DIR__ . '/header.php';
?>

<!-- Back bar -->
<div style="background:#fef9ec;border-bottom:1px solid #fcd34d;padding:10px 0;margin-bottom:0">
  <div style="max-width:1200px;margin:0 auto;padding:0 24px;display:flex;align-items:center;justify-content:space-between">
    <span style="font-size:0.88rem;font-weight:600;color:#92400e">
      <i class="fa-solid fa-eye" style="margin-right:6px"></i>
      Viewing membership plan of <strong><?= htmlspecialchars($author['name']) ?></strong> — read-only mode
    </span>
    <a href="membership_overview.php" class="btn btn-ghost btn-sm">← Back to Overview</a>
  </div>
</div>

<!-- Page header -->
<div class="admin-page-header" style="margin-top:24px">
  <div style="display:flex;align-items:center;gap:14px">
    <div style="width:48px;height:48px;border-radius:50%;overflow:hidden;background:var(--pistachio-light);display:flex;align-items:center;justify-content:center;font-size:1.3rem;font-weight:700;color:var(--pistachio-dark);flex-shrink:0">
      <?php if($author['profile_image']): ?>
        <img src="<?= UPLOADS_URL . htmlspecialchars($author['profile_image']) ?>" style="width:100%;height:100%;object-fit:cover">
      <?php else: ?>
        <?= strtoupper(substr($author['name'], 0, 1)) ?>
      <?php endif; ?>
    </div>
    <div>
      <h1 class="admin-page-title" style="margin:0">
        <span style="display:inline-flex;align-items:center;justify-content:center;width:16px;height:16px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);vertical-align:middle;margin-right:6px;position:relative;top:-1px">
          <i class="fa-solid fa-star" style="font-size:0.4rem;color:#fff"></i>
        </span>
        <?= htmlspecialchars($author['name']) ?>'s Membership
      </h1>
      <p style="font-size:0.83rem;color:var(--ink-muted);margin:2px 0 0"><?= htmlspecialchars($author['email']) ?></p>
    </div>
  </div>
  <?php if ($plan && $plan['is_active']): ?>
  <div style="background:linear-gradient(135deg,#d97706,#f59e0b);color:#fff;padding:8px 18px;border-radius:100px;font-size:0.85rem;font-weight:700;display:flex;align-items:center;gap:7px">
    <i class="fa-solid fa-star" style="font-size:0.7rem"></i> Plan Active — ₹<?= number_format($plan['price'],0) ?>/month
  </div>
  <?php else: ?>
  <div style="background:#f3f4f6;color:#6b7280;padding:8px 18px;border-radius:100px;font-size:0.85rem;font-weight:600">Plan Inactive</div>
  <?php endif; ?>
</div>

<!-- Stats — values now match membership_admin.php exactly -->
<div class="stats-grid" style="margin-bottom:28px">
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#d1fae5"><i class="fa-solid fa-users" style="color:#065f46"></i></div></div>
    <div class="stat-value" style="color:#065f46"><?= $active_count ?></div>
    <div class="stat-label">Active Members</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#fef2f2"><i class="fa-solid fa-ban" style="color:#dc2626"></i></div></div>
    <div class="stat-value" style="color:#dc2626"><?= $cancelled_count ?></div>
    <div class="stat-label">Cancelled</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#fef3c7"><i class="fa-solid fa-clock" style="color:#92400e"></i></div></div>
    <div class="stat-value" style="color:#92400e"><?= $pending_count ?></div>
    <div class="stat-label">Pending Approvals</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#ecfdf5"><i class="fa-solid fa-indian-rupee-sign" style="color:#059669"></i></div></div>
    <div class="stat-value" style="color:#059669">₹<?= number_format($total_earned, 0) ?></div>
    <div class="stat-label">Total Earned</div>
  </div>
  <div class="stat-card">
    <div class="stat-card-header"><div class="stat-card-icon" style="background:#fef9ec"><i class="fa-solid fa-lock" style="color:#d97706"></i></div></div>
    <div class="stat-value" style="color:#d97706"><?= $posts ? $posts->num_rows : 0 ?></div>
    <div class="stat-label">Exclusive Posts</div>
  </div>
</div>

<!-- Tabs -->
<div class="mem-tabs" style="margin-bottom:24px">
  <a href="?author=<?= $author_id ?>&tab=plan"    class="mem-tab <?= $tab==='plan'?'active':'' ?>">⚙️ Plan Details</a>
  <a href="?author=<?= $author_id ?>&tab=members" class="mem-tab <?= $tab==='members'?'active':'' ?>">
    👥 Members <?php if($pending_count>0): ?><span style="background:#ef4444;color:#fff;padding:1px 7px;border-radius:100px;font-size:0.73rem;margin-left:4px"><?= $pending_count ?></span><?php endif; ?>
  </a>
  <a href="?author=<?= $author_id ?>&tab=posts"   class="mem-tab <?= $tab==='posts'?'active':'' ?>">🔒 Exclusive Posts</a>
</div>

<!-- ══ Plan Details ════════════════════════════════════════════════════════ -->
<?php if ($tab === 'plan'): ?>
<?php if (!$plan): ?>
<div class="admin-card">
  <div class="admin-card-body" style="text-align:center;padding:60px;color:var(--ink-muted)">
    <div style="font-size:3rem;margin-bottom:12px">👑</div>
    <div style="font-weight:600">No membership plan created yet</div>
    <div style="font-size:0.88rem;margin-top:4px"><?= htmlspecialchars($author['name']) ?> hasn't set up a plan</div>
  </div>
</div>
<?php else: ?>
<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px">
  <!-- Plan Info -->
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">📋 Plan Information</div></div>
    <div class="admin-card-body">
      <div style="display:flex;flex-direction:column;gap:16px">
        <div>
          <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.06em;color:var(--ink-muted);margin-bottom:4px">Plan Name</div>
          <div style="font-size:1.05rem;font-weight:700"><?= htmlspecialchars($plan['title']) ?></div>
        </div>
        <div>
          <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.06em;color:var(--ink-muted);margin-bottom:4px">Monthly Price</div>
          <div style="font-size:1.4rem;font-weight:800;color:var(--pistachio-dark)">₹<?= number_format($plan['price'], 0) ?><span style="font-size:0.85rem;font-weight:400;color:var(--ink-muted)">/month</span></div>
        </div>
        <div>
          <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.06em;color:var(--ink-muted);margin-bottom:4px">Status</div>
          <span class="status-badge <?= $plan['is_active'] ? 'status-active' : 'status-cancelled' ?>">
            <?= $plan['is_active'] ? '✓ Active' : '✕ Inactive' ?>
          </span>
        </div>
        <?php if($plan['description']): ?>
        <div>
          <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.06em;color:var(--ink-muted);margin-bottom:4px">Description</div>
          <div style="font-size:0.9rem;color:var(--ink);line-height:1.6"><?= nl2br(htmlspecialchars($plan['description'])) ?></div>
        </div>
        <?php endif; ?>
        <div>
          <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.06em;color:var(--ink-muted);margin-bottom:4px">UPI ID</div>
          <code style="background:#f3f4f6;padding:6px 12px;border-radius:8px;font-size:0.88rem;display:block"><?= htmlspecialchars($plan['upi_id'] ?: '—') ?></code>
        </div>
        <div>
          <div style="font-size:0.75rem;text-transform:uppercase;letter-spacing:.06em;color:var(--ink-muted);margin-bottom:4px">Created</div>
          <div style="font-size:0.88rem"><?= date('M j, Y', strtotime($plan['created_at'])) ?></div>
        </div>
      </div>
    </div>
  </div>

  <!-- Benefits + Preview -->
  <div style="display:flex;flex-direction:column;gap:24px">
    <?php if ($benefits_list): ?>
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">✅ Member Benefits</div></div>
      <div class="admin-card-body">
        <div style="display:flex;flex-direction:column;gap:10px">
          <?php foreach ($benefits_list as $b): ?>
          <div style="display:flex;align-items:flex-start;gap:10px;padding:8px 12px;background:#f0fdf4;border-radius:8px;font-size:0.9rem">
            <span style="color:#16a34a;font-weight:700;margin-top:1px">✓</span>
            <span><?= htmlspecialchars($b) ?></span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <!-- Membership card preview — matches membership_admin.php exactly -->
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">👁️ Member Card Preview</div></div>
      <div class="admin-card-body" style="display:flex;justify-content:center">
        <div style="width:100%;max-width:380px;border:2px solid var(--border);border-radius:20px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,0.10)">

          <!-- Green header -->
          <div style="background:linear-gradient(135deg,#1e3a1e,#3d7a3d);padding:28px 24px;color:#fff;text-align:center">

            <!-- Gold star badge — identical to membership_admin.php -->
            <div style="display:flex;align-items:center;justify-content:center;
                        width:56px;height:56px;border-radius:50%;
                        background:linear-gradient(135deg,#f6c90e,#d97706);
                        box-shadow:0 4px 16px rgba(217,119,6,.55);
                        border:3px solid rgba(255,255,255,0.9);
                        margin:0 auto 14px">
              <i class="fa-solid fa-star" style="font-size:1.2rem;color:#fff"></i>
            </div>

            <!-- Plan name -->
            <div style="font-size:1.35rem;font-weight:700;letter-spacing:-0.01em">
              <?= htmlspecialchars($plan['title'] ?? 'Premium Member') ?>
            </div>

            <!-- Price -->
            <div style="font-size:2.4rem;font-weight:800;margin-top:14px;line-height:1">
              ₹<?= number_format($plan['price'], 0) ?>
              <span style="font-size:0.9rem;font-weight:400;opacity:0.8">/month</span>
            </div>
          </div>

          <!-- White body: benefits + button -->
          <div style="padding:20px 24px;background:var(--white)">

            <?php if ($benefits_list): ?>
            <div style="margin-bottom:18px">
              <?php foreach ($benefits_list as $b): ?>
              <div style="display:flex;align-items:center;gap:10px;padding:7px 0;font-size:0.88rem;color:var(--ink);border-bottom:1px solid var(--border)">
                <span style="color:#16a34a;font-weight:800;font-size:1rem;flex-shrink:0">✓</span>
                <?= htmlspecialchars($b) ?>
              </div>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- Become a Member button — identical icon to membership_admin.php -->
            <button style="width:100%;padding:13px 16px;
                           background:linear-gradient(135deg,#1e3a1e,#3d7a3d);
                           color:#fff;border:none;border-radius:12px;
                           font-weight:700;font-size:1rem;cursor:pointer;
                           display:flex;align-items:center;justify-content:center;gap:10px;
                           font-family:inherit;
                           box-shadow:0 4px 14px rgba(30,58,30,0.35);
                           transition:opacity .15s"
                    onmouseover="this.style.opacity='0.88'"
                    onmouseout="this.style.opacity='1'">
              <span style="display:inline-flex;align-items:center;justify-content:center;
                           width:18px;height:18px;min-width:18px;border-radius:50%;
                           background:linear-gradient(135deg,#f6c90e,#d97706);
                           box-shadow:0 1px 4px rgba(217,119,6,.5);flex-shrink:0">
                <i class="fa-solid fa-star" style="font-size:0.45rem;color:#fff;line-height:1"></i>
              </span>
              Become a Member
            </button>

          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php elseif ($tab === 'members'): ?>
<!-- ── Active & Pending Members ─────────────────────────────────────────── -->
<div class="admin-card">
  <div class="admin-card-header">
    <div class="admin-card-title">👥 Members & Requests</div>
    <?php if ($active_count > 0): ?>
    <span style="background:#d1fae5;color:#065f46;font-size:0.8rem;padding:3px 12px;border-radius:100px;font-weight:600"><?= $active_count ?> active</span>
    <?php endif; ?>
  </div>
  <!-- Search bar -->
  <div style="padding:16px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
    <div style="position:relative;flex:1">
      <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.85rem;pointer-events:none"></i>
      <input type="text" id="memberSearch" class="search-input"
             placeholder="Search subscribers by name, email or payment ref..."
             style="width:100%;padding-left:36px;font-size:0.88rem"
             autocomplete="off" />
    </div>
    <span id="memberSearchCount" style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap"></span>
  </div>
  <?php if (empty($active_subs)): ?>
  <div class="admin-card-body" style="text-align:center;padding:60px;color:var(--ink-muted)">
    <div style="font-size:3rem;margin-bottom:12px">👥</div>
    <div style="font-weight:600">No active members</div>
  </div>
  <?php else: ?>
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead>
        <tr>
          <th>Subscriber</th>
          <th>Status</th>
          <th>Amount Paid</th>
          <th>Payment Ref</th>
          <th>Joined</th>
          <th>Expires</th>
        </tr>
      </thead>
      <tbody id="memberTableBody">
        <?php foreach ($active_subs as $s): ?>
        <tr data-member="<?= htmlspecialchars(strtolower(
            ($s['sub_name'] ?? '') . ' ' .
            ($s['sub_email'] ?? '') . ' ' .
            ($s['status'] ?? '') . ' ' .
            ($s['payment_ref'] ?? '')
        )) ?>">
          <td>
            <div style="display:flex;align-items:center;gap:10px">
              <div style="width:34px;height:34px;border-radius:50%;overflow:hidden;background:var(--pistachio-light);display:flex;align-items:center;justify-content:center;font-size:0.85rem;font-weight:700;color:var(--pistachio-dark);flex-shrink:0">
                <?php if ($s['sub_img']): ?>
                  <img src="<?= UPLOADS_URL . htmlspecialchars($s['sub_img']) ?>" style="width:100%;height:100%;object-fit:cover">
                <?php else: ?>
                  <?= strtoupper(substr($s['sub_name'] ?? 'U', 0, 1)) ?>
                <?php endif; ?>
              </div>
              <div>
                <div style="font-weight:600;font-size:0.88rem"><?= htmlspecialchars($s['sub_name']) ?></div>
                <div style="font-size:0.76rem;color:var(--ink-muted)"><?= htmlspecialchars($s['sub_email']) ?></div>
              </div>
            </div>
          </td>
          <td><span class="status-badge status-<?= $s['status'] ?>"><?= ucfirst($s['status']) ?></span></td>
          <td style="font-weight:700">₹<?= number_format($s['amount_paid'], 0) ?></td>
          <td>
            <code style="background:var(--cream);color:var(--ink);padding:2px 8px;border-radius:5px;font-size:0.78rem">
              <?= htmlspecialchars($s['payment_ref'] ?? '—') ?>
            </code>
          </td>
          <td style="font-size:0.8rem;color:var(--ink-muted)"><?= date('M j, Y', strtotime($s['created_at'])) ?></td>
          <td style="font-size:0.8rem;color:#16a34a;font-weight:600">
            <?= $s['expires_at'] ? date('M j, Y', strtotime($s['expires_at'])) : '—' ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <div id="memberNoResults" style="display:none;text-align:center;padding:48px;color:var(--ink-muted)">
      <div style="font-size:2rem;margin-bottom:8px">👤</div>
      <div style="font-weight:600">No members match your search</div>
    </div>
  </div>
  <?php endif; ?>
</div>

<!-- ── Cancelled Members ─────────────────────────────────────────────────── -->
<?php if (!empty($cancelled_subs)): ?>
<div class="admin-card" style="margin-top:20px">
  <div class="admin-card-header">
    <div class="admin-card-title" style="color:#dc2626">🚫 Cancelled Memberships</div>
    <span style="background:#fef2f2;color:#dc2626;font-size:0.8rem;padding:3px 12px;border-radius:100px;font-weight:600"><?= count($cancelled_subs) ?> cancelled</span>
  </div>
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead>
        <tr>
          <th>Subscriber</th>
          <th>Status</th>
          <th>Amount Paid</th>
          <th>Payment Ref</th>
          <th>Joined</th>
          <th>Cancelled On</th>
        </tr>
      </thead>
      <tbody id="cancelledTableBody">
        <?php foreach ($cancelled_subs as $s): ?>
        <tr style="opacity:0.8" data-cancelled="<?= htmlspecialchars(strtolower(
            ($s['sub_name'] ?? '') . ' ' .
            ($s['sub_email'] ?? '') . ' ' .
            ($s['status'] ?? '') . ' ' .
            ($s['payment_ref'] ?? '')
        )) ?>">
          <td>
            <div style="display:flex;align-items:center;gap:10px">
              <div style="width:34px;height:34px;border-radius:50%;overflow:hidden;background:#f3f4f6;display:flex;align-items:center;justify-content:center;font-size:0.85rem;font-weight:700;color:#6b7280;flex-shrink:0">
                <?php if ($s['sub_img']): ?>
                  <img src="<?= UPLOADS_URL . htmlspecialchars($s['sub_img']) ?>" style="width:100%;height:100%;object-fit:cover">
                <?php else: ?>
                  <?= strtoupper(substr($s['sub_name'] ?? 'U', 0, 1)) ?>
                <?php endif; ?>
              </div>
              <div>
                <div style="font-weight:600;font-size:0.88rem"><?= htmlspecialchars($s['sub_name']) ?></div>
                <div style="font-size:0.76rem;color:var(--ink-muted)"><?= htmlspecialchars($s['sub_email']) ?></div>
              </div>
            </div>
          </td>
          <td><span class="status-badge status-cancelled"><?= ucfirst($s['status']) ?></span></td>
          <td style="font-weight:700;color:var(--ink-muted)">₹<?= number_format($s['amount_paid'], 0) ?></td>
          <td>
            <code style="background:var(--cream);color:var(--ink);padding:2px 8px;border-radius:5px;font-size:0.78rem">
              <?= htmlspecialchars($s['payment_ref'] ?? '—') ?>
            </code>
          </td>
          <td style="font-size:0.8rem;color:var(--ink-muted)"><?= date('M j, Y', strtotime($s['created_at'])) ?></td>
          <td style="font-size:0.8rem;color:#dc2626">
            <?= $s['expires_at'] ? date('M j, Y', strtotime($s['expires_at'])) : '—' ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <div id="cancelledNoResults" style="display:none;text-align:center;padding:48px;color:var(--ink-muted)">
      <div style="font-size:2rem;margin-bottom:8px">🚫</div>
      <div style="font-weight:600">No cancelled members match your search</div>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
// ── Live Member Search (filters both tables) ───────────────────────────────
(function(){
  var input   = document.getElementById('memberSearch');
  var countEl = document.getElementById('memberSearchCount');
  if (!input) return;

  function filterTbody(tbodyId, attr, noId, q) {
    var tbody = document.getElementById(tbodyId);
    var noRes = document.getElementById(noId);
    if (!tbody) return { visible: 0, total: 0 };
    var rows = tbody.querySelectorAll('tr[' + attr + ']');
    var visible = 0;
    rows.forEach(function(r){
      var hay = r.getAttribute(attr) || '';
      var match = !q || hay.indexOf(q) !== -1;
      r.style.display = match ? '' : 'none';
      if (match) visible++;
    });
    if (noRes) noRes.style.display = q && visible === 0 ? 'block' : 'none';
    return { visible: visible, total: rows.length };
  }

  input.addEventListener('input', function(){
    var q = input.value.trim().toLowerCase();
    var a = filterTbody('memberTableBody', 'data-member', 'memberNoResults', q);
    var b = filterTbody('cancelledTableBody', 'data-cancelled', 'cancelledNoResults', q);
    var visible = a.visible + b.visible;
    if (q) countEl.textContent = visible + ' result' + (visible !== 1 ? 's' : '') + ' found';
    else countEl.textContent = '';
  });
})();
</script>

<!-- ══ Exclusive Posts ════════════════════════════════════════════════════ -->
<?php elseif ($tab === 'posts'): ?>
<div class="admin-card">
  <div class="admin-card-header">
    <div class="admin-card-title">🔒 Members-Only Posts</div>
    <?php if ($posts && $posts->num_rows > 0): ?>
    <span style="background:#f3f4f6;color:var(--ink-muted);font-size:0.8rem;padding:3px 12px;border-radius:100px;font-weight:600"><?= $posts->num_rows ?> posts</span>
    <?php endif; ?>
  </div>
  <div style="overflow-x:auto">
    <?php if (!$posts || $posts->num_rows === 0): ?>
    <div style="text-align:center;padding:60px;color:var(--ink-muted)">
      <div style="font-size:3rem;margin-bottom:12px">🔒</div>
      <div style="font-weight:600">No exclusive posts yet</div>
    </div>
    <?php else: ?>
    <table class="admin-table">
      <thead>
        <tr><th>Title</th><th>Status</th><th>Views</th><th>Published</th></tr>
      </thead>
      <tbody>
        <?php while($p = $posts->fetch_assoc()): ?>
        <tr>
          <td style="font-weight:600">
            <span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);vertical-align:middle;margin-right:6px">
              <i class="fa-solid fa-star" style="font-size:0.35rem;color:#fff"></i>
            </span>
            <?= htmlspecialchars($p['title']) ?>
          </td>
          <td>
            <span class="status-badge <?= $p['status']==='published'?'status-active':'status-pending' ?>">
              <?= ucfirst($p['status']) ?>
            </span>
          </td>
          <td><?= number_format($p['views']) ?></td>
          <td style="font-size:0.82rem;color:var(--ink-muted)"><?= date('M j, Y', strtotime($p['created_at'])) ?></td>
        </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>