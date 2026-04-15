<?php
require_once __DIR__ . '/../config/database.php';
$admin_page  = 'membership';
$admin_title = 'Membership';
if (!isAuthor()) { header('Location: ' . SITE_URL . '/login.php'); exit; }

$uid = (int)$_SESSION['user_id'];

// Allow admin to view another author's plan via ?as=
if (isAdmin() && !empty($_GET['as'])) {
    $uid = (int)$_GET['as'];
    $viewing_as = $conn->query("SELECT name FROM users WHERE id=$uid")->fetch_assoc();
    $viewing_as_name = $viewing_as ? $viewing_as['name'] : null;
} else {
    $viewing_as_name = null;
}

// ── Auto-create tables ────────────────────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS membership_plans (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    author_id    INT NOT NULL UNIQUE,
    title        VARCHAR(200) DEFAULT 'Member',
    description  TEXT,
    price        DECIMAL(10,2) DEFAULT 0.00,
    currency     VARCHAR(10) DEFAULT 'INR',
    upi_id       VARCHAR(200) DEFAULT '',
    benefits     TEXT DEFAULT '',
    is_active    TINYINT(1) DEFAULT 0,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

$conn->query("CREATE TABLE IF NOT EXISTS membership_subscriptions (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    author_id    INT NOT NULL,
    subscriber_id INT NOT NULL,
    plan_id      INT NOT NULL,
    status       ENUM('pending','active','expired','cancelled') DEFAULT 'pending',
    amount_paid  DECIMAL(10,2),
    payment_ref  VARCHAR(300),
    payment_method VARCHAR(100),
    started_at   DATETIME DEFAULT NULL,
    expires_at   DATETIME DEFAULT NULL,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_author_sub (author_id, subscriber_id)
)");

$conn->query("ALTER TABLE posts ADD COLUMN IF NOT EXISTS is_members_only TINYINT(1) DEFAULT 0");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");

// ── Migration: drop UNIQUE KEY uniq_sub to allow payment history per user ───
if (!$conn->query("SELECT 1 FROM _migrations WHERE name='drop_uniq_sub_membership'")->num_rows) {
    // Drop the unique key if it exists (ignore error if already removed)
    $conn->query("ALTER TABLE membership_subscriptions DROP INDEX uniq_sub");
    // Add a regular index for query performance
    $conn->query("ALTER TABLE membership_subscriptions ADD INDEX IF NOT EXISTS idx_author_sub (author_id, subscriber_id)");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('drop_uniq_sub_membership')");
}
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS upi_qr_image VARCHAR(255) DEFAULT NULL");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS razorpay_key_id VARCHAR(200) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS razorpay_key_secret VARCHAR(200) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS bank_account VARCHAR(100) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS bank_ifsc VARCHAR(30) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS bank_name VARCHAR(100) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS bank_holder VARCHAR(100) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS accept_upi TINYINT(1) DEFAULT 1");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS accept_card TINYINT(1) DEFAULT 0");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS accept_netbanking TINYINT(1) DEFAULT 0");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS accept_bank TINYINT(1) DEFAULT 0");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS qr_mode VARCHAR(10) DEFAULT 'auto'");
$conn->query("ALTER TABLE membership_subscriptions ADD COLUMN IF NOT EXISTS approve_token VARCHAR(64) DEFAULT NULL");

// ── Handle form submissions ───────────────────────────────────────────────────
$success = $error = '';

// Save plan
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_plan') {
    $title    = $conn->real_escape_string(trim($_POST['plan_title'] ?? 'Member'));
    $desc     = $conn->real_escape_string(trim($_POST['plan_desc'] ?? ''));
    $price    = number_format((float)($_POST['price'] ?? 0), 2, '.', '');
    $upi      = $conn->real_escape_string(trim($_POST['upi_id'] ?? ''));
    $benefits = $conn->real_escape_string(trim($_POST['benefits'] ?? ''));
    $active   = isset($_POST['is_active']) ? 1 : 0;
    $acc_upi  = isset($_POST['accept_upi'])       ? 1 : 0;
    $acc_card = isset($_POST['accept_card'])       ? 1 : 0;
    $acc_nb   = isset($_POST['accept_netbanking']) ? 1 : 0;
    $acc_bank = isset($_POST['accept_bank'])       ? 1 : 0;
    $qr_mode  = ($_POST['qr_mode'] ?? 'auto') === 'custom' ? 'custom' : 'auto';
    $rz_key   = $conn->real_escape_string(trim($_POST['razorpay_key_id'] ?? ''));
    $rz_sec   = $conn->real_escape_string(trim($_POST['razorpay_key_secret'] ?? ''));
    $b_acct   = $conn->real_escape_string(trim($_POST['bank_account'] ?? ''));
    $b_ifsc   = $conn->real_escape_string(strtoupper(trim($_POST['bank_ifsc'] ?? '')));
    $b_name   = $conn->real_escape_string(trim($_POST['bank_name'] ?? ''));
    $b_hold   = $conn->real_escape_string(trim($_POST['bank_holder'] ?? ''));

    // ── Server-side validation ────────────────────────────────────────
    $v_errors = [];
     $raw_title    = trim($_POST['plan_title'] ?? '');
    $raw_desc     = trim($_POST['plan_desc'] ?? '');
    $raw_benefits = $_POST['benefits'] ?? '';
    $benefit_lines = array_filter(explode("\n", $raw_benefits), fn($l) => trim($l) !== '');

    if (empty($raw_title))         $v_errors[] = 'Plan Name is required.';
    if (strlen($raw_title) > 30)   $v_errors[] = 'Plan Name must be 30 characters or less.';
    if (strlen($raw_desc) > 200)   $v_errors[] = 'Description must be 200 characters or less.';
    if (count($benefit_lines) > 10) $v_errors[] = 'Benefits cannot exceed 10 lines.';
    foreach ($benefit_lines as $bl) {
        if (strlen(trim($bl)) > 50) {
            $v_errors[] = 'Each benefit line must be 50 characters or less.';
            break;
        }
    }
    if ((float)($_POST['price'] ?? 0) < 1)       $v_errors[] = 'Monthly Price must be at least ₹1.';
    if (!$acc_upi && !$acc_card && !$acc_nb && !$acc_bank) $v_errors[] = 'Enable at least one Payment Method.';
    if ($acc_upi  && empty(trim($_POST['upi_id'] ?? '')))              $v_errors[] = 'UPI ID is required when UPI payment is enabled.';
    if ($acc_card && empty(trim($_POST['razorpay_key_id'] ?? '')))     $v_errors[] = 'Razorpay Key ID is required for Card payments.';
    if ($acc_card && empty(trim($_POST['razorpay_key_secret'] ?? ''))) $v_errors[] = 'Razorpay Key Secret is required for Card payments.';
    if ($acc_bank && empty(trim($_POST['bank_holder'] ?? '')))         $v_errors[] = 'Account Holder Name is required for Bank Transfer.';
    if ($acc_bank && empty(trim($_POST['bank_account'] ?? '')))        $v_errors[] = 'Account Number is required for Bank Transfer.';
    if ($acc_bank && empty(trim($_POST['bank_ifsc'] ?? ''))) {
        $v_errors[] = 'IFSC Code is required for Bank Transfer.';
    } elseif ($acc_bank && !empty(trim($_POST['bank_ifsc'] ?? ''))) {
        $ifsc_val = strtoupper(trim($_POST['bank_ifsc'] ?? ''));
        if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc_val))
            $v_errors[] = 'Invalid IFSC Code format. Must be 4 letters + 0 + 6 alphanumeric (e.g. SBIN0001234).';
    }
    if ($acc_bank && !empty(trim($_POST['bank_account'] ?? ''))) {
        $acct_val = trim($_POST['bank_account'] ?? '');
        if (!preg_match('/^\d{9,18}$/', $acct_val))
            $v_errors[] = 'Account Number must be 9–18 digits (numbers only).';
    }
    if (!empty($v_errors)) { $error = implode(' &bull; ', $v_errors); goto skip_save; }

    // QR code upload — either file upload or cropped base64 data
    $qr_update_sql = '';
    $qr_cropped = $_POST['qr_cropped_data'] ?? '';
    if (!empty($qr_cropped) && strpos($qr_cropped, 'data:image/') === 0) {
        // Save base64 cropped image
        $qr_dir = __DIR__ . '/../uploads/qr/';
        if (!is_dir($qr_dir)) mkdir($qr_dir, 0755, true);
        $img_data = base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', $qr_cropped));
        if ($img_data) {
            $qr_name = 'qr_' . $uid . '_' . time() . '.png';
            file_put_contents($qr_dir . $qr_name, $img_data);
            $qr_esc = $conn->real_escape_string($qr_name);
            $qr_update_sql = ",upi_qr_image='$qr_esc'";
        }
    } elseif (!empty($_FILES['upi_qr_image']['tmp_name']) && $_FILES['upi_qr_image']['error'] === UPLOAD_ERR_OK) {
        $qr_dir = __DIR__ . '/../uploads/qr/';
        if (!is_dir($qr_dir)) mkdir($qr_dir, 0755, true);
        $ext = strtolower(pathinfo($_FILES['upi_qr_image']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg','jpeg','png','gif','webp'])) {
            $qr_name = 'qr_' . $uid . '_' . time() . '.' . $ext;
            if (move_uploaded_file($_FILES['upi_qr_image']['tmp_name'], $qr_dir . $qr_name)) {
                $qr_esc = $conn->real_escape_string($qr_name);
                $qr_update_sql = ",upi_qr_image='$qr_esc'";
            }
        }
    }

    $conn->query("INSERT INTO membership_plans
        (author_id,title,description,price,upi_id,benefits,is_active,
         accept_upi,accept_card,accept_netbanking,accept_bank,
         razorpay_key_id,razorpay_key_secret,bank_account,bank_ifsc,bank_name,bank_holder)
        VALUES ($uid,'$title','$desc',$price,'$upi','$benefits',$active,
         $acc_upi,$acc_card,$acc_nb,$acc_bank,'$rz_key','$rz_sec','$b_acct','$b_ifsc','$b_name','$b_hold')
        ON DUPLICATE KEY UPDATE
         title='$title',description='$desc',price=$price,upi_id='$upi',benefits='$benefits',
         is_active=$active,accept_upi=$acc_upi,accept_card=$acc_card,
         accept_netbanking=$acc_nb,accept_bank=$acc_bank,
         razorpay_key_id='$rz_key',razorpay_key_secret='$rz_sec',
         bank_account='$b_acct',bank_ifsc='$b_ifsc',bank_name='$b_name',bank_holder='$b_hold',
         qr_mode='$qr_mode'
         $qr_update_sql, updated_at=NOW()");
    $success = 'Membership plan saved successfully!';
    skip_save:;
}

// Approve / reject subscription
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['approve','reject'])) {
    $sub_id = (int)($_POST['sub_id'] ?? 0);
    $action = $_POST['action'];
    if ($action === 'approve') {
        // First, expire any currently active subscription for this user-author pair
        $pending_row = $conn->query("SELECT subscriber_id FROM membership_subscriptions WHERE id=$sub_id AND author_id=$uid")->fetch_assoc();
        if ($pending_row) {
            $sid_for_approve = (int)$pending_row['subscriber_id'];
            $conn->query("UPDATE membership_subscriptions SET status='expired', expires_at=NOW()
                WHERE author_id=$uid AND subscriber_id=$sid_for_approve AND status='active' AND id != $sub_id");
        }
        $conn->query("UPDATE membership_subscriptions SET status='active',
            started_at=NOW(), expires_at=DATE_ADD(NOW(), INTERVAL 30 DAY)
            WHERE id=$sub_id AND author_id=$uid");
        // Notify subscriber
        $sub = $conn->query("SELECT * FROM membership_subscriptions WHERE id=$sub_id")->fetch_assoc();
        if ($sub) {
            $author_name = $conn->real_escape_string($_SESSION['name'] ?? 'Author');
            $conn->query("INSERT INTO user_notifications (user_id,type,title,message,is_read,created_at)
                VALUES ({$sub['subscriber_id']},'membership_approved','Membership Approved! 🌟',
                'Your membership with $author_name has been approved! Enjoy exclusive content.',0,NOW())");
        }
        $success = 'Membership approved! Member notified.';
    } else {
        $conn->query("UPDATE membership_subscriptions SET status='cancelled'
            WHERE id=$sub_id AND author_id=$uid");
        $success = 'Subscription rejected.';
    }
}

// Revoke active membership
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revoke') {
    $sub_id = (int)($_POST['sub_id'] ?? 0);
    $conn->query("UPDATE membership_subscriptions SET status='cancelled', expires_at=NOW()
        WHERE id=$sub_id AND author_id=$uid AND status='active'");
    $sub = $conn->query("SELECT * FROM membership_subscriptions WHERE id=$sub_id")->fetch_assoc();
    if ($sub) {
        $author_name = $conn->real_escape_string($_SESSION['name'] ?? 'Author');
        $sid = (int)$sub['subscriber_id'];
        // Remove previous revoke notifications to avoid duplicates
        $conn->query("DELETE FROM user_notifications WHERE user_id=$sid AND type='membership_cancelled'");
        $conn->query("INSERT INTO user_notifications (user_id,type,title,message,is_read,created_at)
            VALUES ($sid,'membership_cancelled','Membership Revoked',
            'Your membership with $author_name has been cancelled by the author.',0,NOW())");
    }
    $success = 'Membership revoked successfully.';
}

// Load data
$plan = $conn->query("SELECT * FROM membership_plans WHERE author_id=$uid")->fetch_assoc();
$benefits_list = $plan ? array_filter(array_map('trim', explode("\n", $plan['benefits'] ?? ''))) : [];

$tab = $_GET['tab'] ?? 'plan';

// ── All subscription rows (for history & earnings) ────────────────────────────
$all_subs_q = $conn->query("
    SELECT ms.*, u.name as sub_name, u.email as sub_email, u.profile_image as sub_img
    FROM membership_subscriptions ms
    JOIN users u ON ms.subscriber_id = u.id
    WHERE ms.author_id = $uid
    ORDER BY ms.created_at DESC, ms.id DESC
");
$all_subs = [];
while ($r = $all_subs_q->fetch_assoc()) $all_subs[] = $r;

// ── Latest subscription per subscriber (for Members tab current status) ───────
$latest_per_sub = [];
foreach ($all_subs as $row) {
    $sid = $row['subscriber_id'];
    if (!isset($latest_per_sub[$sid])) {
        $latest_per_sub[$sid] = $row; // already ordered DESC, so first = latest
    }
}
$subscribers = array_values($latest_per_sub);

// ── Correct earnings: sum ALL paid rows (active + cancelled + expired) ────────
$active_count    = count(array_filter($subscribers, fn($s) => $s['status'] === 'active'));
$pending_count   = count(array_filter($all_subs,    fn($s) => $s['status'] === 'pending'));
$cancelled_count = count(array_filter($subscribers, fn($s) => in_array($s['status'], ['cancelled','expired'])));
$total_earned  = array_sum(array_column(
    array_filter($all_subs, fn($s) => in_array($s['status'], ['active','cancelled','expired'])),
    'amount_paid'
));

// Member-only posts
$exclusive_posts_q = $conn->query("
    SELECT id, title, created_at, views, status FROM posts
    WHERE author_id=$uid AND is_members_only=1
    ORDER BY created_at DESC LIMIT 20
");

require_once __DIR__ . '/header.php';
?>


<?php if ($success): ?><div class="alert alert-success">✅ <?= $success ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error">❌ <?= $error ?></div><?php endif; ?>

<?php if ($viewing_as_name): ?>
<div style="background:#fef9ec;border:1px solid #fcd34d;border-radius:10px;padding:10px 18px;margin-bottom:20px;display:flex;align-items:center;justify-content:space-between;gap:12px">
  <span style="font-size:0.88rem;font-weight:600;color:#92400e"><i class="fa-solid fa-eye" style="margin-right:6px"></i>Viewing membership plan of <strong><?= htmlspecialchars($viewing_as_name) ?></strong> — read-only mode</span>
  <a href="membership_overview.php" class="btn btn-ghost btn-sm">← Back to Overview</a>
</div>
<?php endif; ?>

<div class="admin-page-header">
  <div>
    <h1 class="admin-page-title"><span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;min-width:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;flex-shrink:0;" title="Member"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span> <?= $viewing_as_name ? htmlspecialchars($viewing_as_name)."'s Membership" : 'Membership' ?></h1>
    <p class="admin-page-subtitle">Charge followers for exclusive content</p>
  </div>
  <?php if ($plan && $plan['is_active']): ?>
  <div class="badge-preview"><span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;min-width:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;flex-shrink:0;" title="Member"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span> Plan Active — ₹<?= number_format($plan['price'], 0) ?>/month</div>
  <?php endif; ?>
</div>

<!-- Stats -->
<div class="stat-grid">
  <div class="stat-box">
    <div class="stat-num"><?= $active_count ?></div>
    <div class="stat-lbl">Active Members</div>
  </div>
  <div class="stat-box">
    <div class="stat-num"><?= $pending_count ?></div>
    <div class="stat-lbl">Pending Approvals</div>
  </div>
  <div class="stat-box">
  <div class="stat-num" style="color:#dc2626"><?= $cancelled_count ?></div>
  <div class="stat-lbl">Cancelled</div>
</div>
  <div class="stat-box">
    <div class="stat-num">₹<?= number_format($total_earned, 0) ?></div>
    <div class="stat-lbl">Earned This Period</div>
  </div>
  <div class="stat-box">
    <div class="stat-num"><?= $exclusive_posts_q ? $exclusive_posts_q->num_rows : 0 ?></div>
    <div class="stat-lbl">Exclusive Posts</div>
  </div>
</div>

<?php
$as_param = ($viewing_as_name && isAdmin()) ? '&as='.$uid : '';
?>
<!-- Tabs -->
<div class="mem-tabs">
  <a href="?tab=plan<?= $as_param ?>"      class="mem-tab <?= $tab==='plan'?'active':'' ?>">⚙️ Plan Setup</a>
  <a href="?tab=members<?= $as_param ?>"   class="mem-tab <?= $tab==='members'?'active':'' ?>">
    👥 Members <?php if ($pending_count > 0): ?><span style="background:#ef4444;color:#fff;padding:1px 7px;border-radius:100px;font-size:0.73rem;margin-left:4px"><?= $pending_count ?></span><?php endif; ?>
  </a>
  <a href="?tab=history<?= $as_param ?>"   class="mem-tab <?= $tab==='history'?'active':'' ?>">📋 Payment History</a>
  <a href="?tab=posts<?= $as_param ?>"     class="mem-tab <?= $tab==='posts'?'active':'' ?>">🔒 Exclusive Posts</a>
  <a href="?tab=howto<?= $as_param ?>"     class="mem-tab <?= $tab==='howto'?'active':'' ?>">📖 How It Works</a>
</div>

<!-- ══ Plan Setup ══════════════════════════════════════════════════════════ -->
<?php if ($tab === 'plan'): ?>
<div class="admin-card">
  <div class="admin-card-header"><div class="admin-card-title">⚙️ Your Membership Plan</div></div>
  <div class="admin-card-body">
    <form method="POST" enctype="multipart/form-data" id="membershipForm" novalidate>
      <input type="hidden" name="action" value="save_plan">

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:20px">
       <div class="form-group">
          <label class="form-label" style="display:flex;align-items:center;justify-content:space-between">
            <span>Plan Name / Title <span style="color:#e53e3e">*</span></span>
            <span id="cnt_plan_title" style="font-size:0.76rem;font-weight:600;color:var(--ink-muted);font-family:var(--font-mono)">
              <?= strlen($plan['title'] ?? 'Premium Member') ?>/30
            </span>
          </label>
          <input type="text" name="plan_title" id="f_plan_title" class="form-input"
            placeholder="e.g. Premium Member, Supporter"
            maxlength="30"
            value="<?= htmlspecialchars($plan['title'] ?? 'Premium Member') ?>"
            oninput="liveCount(this,'cnt_plan_title',30)">
          <div class="field-error" id="err_plan_title"></div>
        </div>
        <div class="form-group">
          <label class="form-label">Monthly Price (₹ INR) <span style="color:#e53e3e">*</span></label>
          <div style="position:relative">
            <span style="position:absolute;left:14px;top:50%;transform:translateY(-50%);font-weight:600;color:var(--ink-muted)">₹</span>
            <input type="number" name="price" id="f_price" class="form-input" placeholder="99" min="1" step="1" style="padding-left:30px"
              value="<?= $plan['price'] ?? '' ?>">
          </div>
          <div class="field-error" id="err_price"></div>
        </div>
      </div>

        <div class="form-group" style="margin-bottom:20px">
        <label class="form-label" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px">
          <span>Description <span style="font-weight:400;color:var(--ink-muted)">(shown to potential members)</span></span>
          <span id="cnt_desc" style="font-size:0.76rem;font-weight:600;color:var(--ink-muted);font-family:var(--font-mono)">
            <?= strlen($plan['description'] ?? '') ?>/200
          </span>
        </label>
        <textarea name="plan_desc" id="f_plan_desc" class="form-textarea" rows="3"
          maxlength="200"
          placeholder="Tell followers what they get by becoming a member..."
          oninput="liveCount(this,'cnt_desc',200)"><?= htmlspecialchars($plan['description'] ?? '') ?></textarea>
        <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:4px">Max 200 characters</div>
      </div>
      <div class="form-group" style="margin-bottom:20px">
        <label class="form-label" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px">
          <span>Benefits <span style="font-weight:400;color:var(--ink-muted)">(one per line)</span></span>
          <span id="cnt_benefits" style="font-size:0.76rem;font-weight:600;color:var(--ink-muted);font-family:var(--font-mono)">
            <?= min(10, max(0, count(array_filter(explode("\n", trim($plan['benefits'] ?? '')))))) ?>/10 lines
          </span>
        </label>
        <textarea name="benefits" id="f_benefits" class="form-textarea" rows="5"
          placeholder="Access to exclusive posts&#10;Early access to new content&#10;Direct message support&#10;Monthly Q&amp;A session"
          oninput="liveLineCount(this,'cnt_benefits',10)"><?= htmlspecialchars($plan['benefits'] ?? '') ?></textarea>
        <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:4px">Max 10 benefits — one per line</div>
      </div>

      <!-- ══ Payment Methods ══════════════════════════════════════════ -->
      <div style="margin-bottom:24px">
        <label class="form-label" style="margin-bottom:14px;display:block">💳 Payment Methods <span style="font-weight:400;color:var(--ink-muted);font-size:0.85rem">— enable what you want to accept</span></label>

        <!-- Method Toggles -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-bottom:20px">
          <?php
          $methods = [
            ['accept_upi',        'fa-solid fa-mobile-screen-button', 'UPI',         '#4f46e5'],
            ['accept_card',       'fa-solid fa-credit-card',          'Card',        '#0ea5e9'],
            ['accept_netbanking', 'fa-solid fa-building-columns',     'Net Banking', '#8b5cf6'],
            ['accept_bank',       'fa-solid fa-landmark',             'Bank Transfer','#059669'],
          ];
          foreach ($methods as [$field, $icon, $label, $color]):
            $checked = ($plan[$field] ?? ($field==='accept_upi' ? 1 : 0)) ? true : false;
          ?>
          <label style="display:flex;align-items:center;gap:10px;padding:14px;border:2px solid var(--border);border-radius:12px;cursor:pointer;transition:all .2s;background:var(--white)"
                 id="lbl_<?= $field ?>" onclick="toggleMethod('<?= $field ?>','<?= $color ?>')" data-checked="<?= $checked ? 'true' : 'false' ?>" data-color="<?= $color ?>">
            <input type="checkbox" name="<?= $field ?>" value="1" <?= $checked ? 'checked' : '' ?>
                   id="cb_<?= $field ?>" style="display:none">
            <span style="width:36px;height:36px;border-radius:10px;background:<?= $color ?>22;display:flex;align-items:center;justify-content:center;color:<?= $color ?>;font-size:1rem;flex-shrink:0">
              <i class="<?= $icon ?>"></i>
            </span>
            <span style="font-weight:600;font-size:0.88rem;color:var(--ink)"><?= $label ?></span>
            <span id="dot_<?= $field ?>" style="margin-left:auto;width:10px;height:10px;border-radius:50%;background:<?= $checked ? $color : 'var(--border-dark)' ?>;flex-shrink:0;transition:background .2s"></span>
          </label>
          <?php endforeach; ?>
        </div>

        <!-- UPI Panel -->
        <div id="panel_accept_upi" style="display:<?= ($plan['accept_upi'] ?? 1) ? 'block' : 'none' ?>;margin-bottom:16px">
          <div style="background:linear-gradient(135deg,#1e3a1e,#2d5a2d);border-radius:16px;padding:24px">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:6px">
              <span style="font-size:1.2rem">📱</span>
              <div>
                <div style="font-size:0.72rem;letter-spacing:.08em;text-transform:uppercase;opacity:.7;color:#fff">UPI Payment</div>
                <div style="font-size:1rem;font-weight:700;color:#fff">UPI ID & QR Code</div>
              </div>
            </div>
            <p style="font-size:0.83rem;opacity:.75;color:#fff;margin:10px 0 20px">Members pay directly to your UPI. They submit a reference number for your approval.</p>

            <!-- ── UPI ID ── -->
            <div style="display:grid;grid-template-columns:1fr auto;gap:20px;align-items:start;margin-bottom:20px">
              <div>
                <label style="font-size:0.78rem;font-weight:600;color:rgba(255,255,255,.7);display:block;margin-bottom:6px">UPI ID</label>
                <input type="text" name="upi_id" id="adminUpiId"
                  placeholder="yourname@upi / 9876543210@paytm"
                  value="<?= htmlspecialchars($plan['upi_id'] ?? '') ?>"
                  oninput="scheduleAutoQR()"
                  style="width:100%;background:rgba(255,255,255,.15);border:1px solid rgba(255,255,255,.3);color:#fff;border-radius:10px;padding:10px 14px;font-size:0.9rem;outline:none;font-family:inherit">
                <p style="font-size:0.74rem;opacity:.6;margin-top:6px;color:#fff">Works with: Google Pay, PhonePe, Paytm, BHIM, any UPI app</p>
              </div>
              <!-- Live auto-QR preview (always shown as reference) -->
              <div style="text-align:center;flex-shrink:0">
                <div style="position:relative;display:inline-block">
                  <div id="autoQrLoader" style="width:120px;height:120px;background:rgba(255,255,255,.1);border:2px dashed rgba(255,255,255,.3);border-radius:12px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:5px;color:rgba(255,255,255,.4)">
                    <i class="fa-solid fa-qrcode" style="font-size:1.8rem"></i>
                    <span style="font-size:0.6rem">Type UPI ID</span>
                  </div>
                  <img id="autoQrImg" src="" alt="Auto QR"
                    style="display:none;width:120px;height:120px;object-fit:contain;background:#fff;border-radius:12px;padding:5px;border:2px solid rgba(255,255,255,.3);box-shadow:0 4px 14px rgba(0,0,0,.22)"
                    onload="onAutoQrLoad()" onerror="onAutoQrError()">
                  <div id="autoQrSpin" style="display:none;position:absolute;inset:0;background:rgba(255,255,255,.55);border-radius:12px;align-items:center;justify-content:center">
                    <i class="fa-solid fa-spinner fa-spin" style="font-size:1.3rem;color:#2d5a2d"></i>
                  </div>
                  <div id="autoQrBadge" style="display:none;position:absolute;top:-8px;left:50%;transform:translateX(-50%);background:#22c55e;color:#fff;font-size:0.58rem;font-weight:700;padding:2px 9px;border-radius:100px;white-space:nowrap">AUTO</div>
                </div>
                <button type="button" id="autoQrDownloadBtn" onclick="downloadAutoQR()" style="display:none;margin-top:6px;width:120px;align-items:center;justify-content:center;gap:4px;padding:5px 8px;background:rgba(255,255,255,.13);border:1px solid rgba(255,255,255,.25);border-radius:7px;color:#fff;font-size:0.68rem;font-weight:600;cursor:pointer;font-family:inherit" onmouseover="this.style.background='rgba(255,255,255,.22)'" onmouseout="this.style.background='rgba(255,255,255,.13)'">
                  <i class="fa-solid fa-download"></i> Download QR
                </button>
              </div>
            </div>

            <!-- ── QR Mode Selector ── -->
            <div style="border-top:1px solid rgba(255,255,255,.15);padding-top:18px">
              <label style="font-size:0.78rem;font-weight:700;color:rgba(255,255,255,.85);display:block;margin-bottom:12px;display:flex;align-items:center;gap:7px">
                <i class="fa-solid fa-qrcode" style="opacity:.7"></i> QR Code shown to members on checkout
              </label>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px" id="qrModeGrid">

                <!-- Option A: Auto-Generated -->
                <label id="qrModeAutoCard" style="cursor:pointer;display:block">
                  <input type="radio" name="qr_mode" value="auto" id="qrModeAuto"
                    <?= ($plan['qr_mode'] ?? 'auto') !== 'custom' ? 'checked' : '' ?>
                    onchange="switchQrMode('auto')" style="display:none">
                  <div id="qrModeAutoBox" style="border-radius:14px;padding:14px 16px;border:2px solid rgba(255,255,255,.15);background:rgba(255,255,255,.07);transition:all .2s;position:relative">
                    <div style="display:flex;align-items:flex-start;gap:10px">
                      <div id="qrModeDotAuto" style="width:18px;height:18px;border-radius:50%;border:2px solid rgba(255,255,255,.4);flex-shrink:0;margin-top:2px;display:flex;align-items:center;justify-content:center;transition:all .2s"></div>
                      <div>
                        <div style="font-size:0.85rem;font-weight:700;color:#fff;display:flex;align-items:center;gap:7px">
                          Auto-Generated
                          <span style="background:#22c55e;color:#fff;font-size:0.6rem;font-weight:700;padding:2px 8px;border-radius:100px">RECOMMENDED</span>
                        </div>
                        <div style="font-size:0.75rem;color:rgba(255,255,255,.6);margin-top:4px;line-height:1.5">
                          QR is built from your UPI ID. Amount is <strong style="color:#86efac">auto-filled and locked</strong> — members can't change it.
                        </div>
                      </div>
                    </div>
                  </div>
                </label>

                <!-- Option B: Custom Upload -->
                <label id="qrModeCustomCard" style="cursor:pointer;display:block">
                  <input type="radio" name="qr_mode" value="custom" id="qrModeCustom"
                    <?= ($plan['qr_mode'] ?? 'auto') === 'custom' ? 'checked' : '' ?>
                    onchange="switchQrMode('custom')" style="display:none">
                  <div id="qrModeCustomBox" style="border-radius:14px;padding:14px 16px;border:2px solid rgba(255,255,255,.15);background:rgba(255,255,255,.07);transition:all .2s;position:relative">
                    <div style="display:flex;align-items:flex-start;gap:10px">
                      <div id="qrModeDotCustom" style="width:18px;height:18px;border-radius:50%;border:2px solid rgba(255,255,255,.4);flex-shrink:0;margin-top:2px;display:flex;align-items:center;justify-content:center;transition:all .2s"></div>
                      <div>
                        <div style="font-size:0.85rem;font-weight:700;color:#fff">Custom Upload</div>
                        <div style="font-size:0.75rem;color:rgba(255,255,255,.6);margin-top:4px;line-height:1.5">
                          Your own branded QR image. Members must enter the amount <strong style="color:#fbbf24">manually</strong>.
                        </div>
                      </div>
                    </div>
                  </div>
                </label>
              </div>

              <!-- Custom Upload Section (shown only when Custom is selected) -->
              <div id="customQrUploadSection" style="display:<?= ($plan['qr_mode'] ?? 'auto') === 'custom' ? 'block' : 'none' ?>;margin-top:14px;background:rgba(255,255,255,.06);border-radius:12px;padding:14px 16px;border:1px solid rgba(255,255,255,.12)">
                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                  <label for="upi_qr_upload" style="display:inline-flex;align-items:center;gap:7px;padding:8px 15px;background:rgba(255,255,255,.14);border:1.5px dashed rgba(255,255,255,.35);border-radius:10px;cursor:pointer;font-size:0.8rem;color:#fff;font-weight:600;transition:background .15s" onmouseover="this.style.background='rgba(255,255,255,.22)'" onmouseout="this.style.background='rgba(255,255,255,.14)'">
                    <i class="fa-solid fa-arrow-up-from-bracket"></i> Upload Custom QR
                  </label>
                  <button type="button" id="qr_edit_btn" onclick="openQREditor()" style="display:none;align-items:center;gap:6px;padding:8px 13px;background:rgba(255,193,7,.18);border:1.5px solid rgba(255,193,7,.4);border-radius:10px;cursor:pointer;font-size:0.8rem;color:#ffc107;font-weight:600;font-family:inherit">
                    <i class="fa-solid fa-crop-simple"></i> Crop & Edit
                  </button>
                  <button type="button" id="qr_remove_btn" onclick="removeQR()" style="display:none;align-items:center;gap:6px;padding:8px 12px;background:rgba(239,68,68,.18);border:1.5px solid rgba(239,68,68,.35);border-radius:10px;cursor:pointer;font-size:0.8rem;color:#f87171;font-weight:600;font-family:inherit" title="Remove">
                    <i class="fa-solid fa-trash"></i>
                  </button>
                  <span id="qr_filename" style="font-size:0.72rem;color:rgba(255,255,255,.5)"></span>
                </div>
                <input type="file" id="upi_qr_upload" name="upi_qr_image" accept="image/*" style="display:none" onchange="previewQR(this)">
                <input type="hidden" id="qr_cropped_data" name="qr_cropped_data">

                <!-- Custom QR Preview -->
                <div id="qr_preview_wrap" style="margin-top:12px">
                  <?php if (!empty($plan['upi_qr_image'])): ?>
                  <div id="qr_preview_box" style="display:inline-flex;align-items:center;gap:12px;background:rgba(255,255,255,.07);border-radius:10px;padding:10px 13px">
                    <div style="position:relative">
                      <img id="qr_preview_img" src="<?= SITE_URL ?>/uploads/qr/<?= htmlspecialchars($plan['upi_qr_image']) ?>" style="width:72px;height:72px;object-fit:contain;background:#fff;border-radius:9px;padding:4px;border:2px solid rgba(255,255,255,.25);display:block">
                      <div style="position:absolute;top:-5px;right:-5px;width:18px;height:18px;background:#ffc107;border-radius:50%;display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:0.55rem;color:#000" onclick="openQREditor()" title="Edit">
                        <i class="fa-solid fa-pen"></i>
                      </div>
                    </div>
                    <div>
                      <div style="font-size:0.75rem;font-weight:700;color:#fff">Custom QR active</div>
                      <div style="font-size:0.68rem;color:rgba(255,255,255,.5);margin-top:2px">Shown on checkout page</div>
                    </div>
                  </div>
                  <?php
                  echo "<script>(function(){
                    var editBtn = document.getElementById('qr_edit_btn');
                    var removeBtn = document.getElementById('qr_remove_btn');
                    if (editBtn) editBtn.style.display='inline-flex';
                    if (removeBtn) removeBtn.style.display='inline-flex';
                    window._qrCurrentSrc = '" . SITE_URL . "/uploads/qr/" . htmlspecialchars($plan['upi_qr_image']) . "';
                  })();</script>";
                  ?>
                  <?php else: ?>
                  <div id="qr_preview_box" style="display:none">
                    <div style="display:inline-flex;align-items:center;gap:12px;background:rgba(255,255,255,.07);border-radius:10px;padding:10px 13px">
                      <div style="position:relative">
                        <img id="qr_preview_img" src="" style="width:72px;height:72px;object-fit:contain;background:#fff;border-radius:9px;padding:4px;border:2px solid rgba(255,255,255,.25);display:block">
                        <div style="position:absolute;top:-5px;right:-5px;width:18px;height:18px;background:#ffc107;border-radius:50%;display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:0.55rem;color:#000" onclick="openQREditor()" title="Edit">
                          <i class="fa-solid fa-pen"></i>
                        </div>
                      </div>
                      <div>
                        <div style="font-size:0.75rem;font-weight:700;color:#fff">Custom QR uploaded</div>
                        <div style="font-size:0.68rem;color:rgba(255,255,255,.5);margin-top:2px">Will be shown on checkout</div>
                      </div>
                    </div>
                  </div>
                  <?php endif; ?>
                </div>

                <!-- Warning: custom QR doesn't lock amount -->
                <div style="margin-top:12px;display:flex;align-items:flex-start;gap:8px;background:rgba(251,191,36,.12);border:1px solid rgba(251,191,36,.3);border-radius:10px;padding:10px 13px">
                  <i class="fa-solid fa-triangle-exclamation" style="color:#fbbf24;margin-top:2px;font-size:0.8rem;flex-shrink:0"></i>
                  <span style="font-size:0.76rem;color:rgba(255,255,255,.75);line-height:1.5">Custom QR images do <strong style="color:#fbbf24">not</strong> auto-fill the amount — members must enter the price manually in their UPI app.</span>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Card / Net Banking Panel (Razorpay) -->
        <?php foreach ([
          ['accept_card',       '💳', '#0ea5e9', 'Credit & Debit Card',  'Accept Visa, Mastercard, RuPay, Amex via Razorpay gateway.'],
          ['accept_netbanking', '🏦', '#8b5cf6', 'Net Banking',          'Accept payments from 50+ banks via Razorpay.'],
        ] as [$field, $emoji, $color, $title, $desc]): ?>
        <div id="panel_<?= $field ?>" style="display:<?= ($plan[$field] ?? 0) ? 'block' : 'none' ?>;margin-bottom:16px">
          <div style="background:var(--pm-panel-bg,#fff);border:2px solid <?= $color ?>33;border-radius:16px;padding:22px">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:4px">
              <span style="font-size:1.3rem"><?= $emoji ?></span>
              <div>
                <div style="font-weight:700;font-size:1rem;color:var(--ink)"><?= $title ?></div>
                <div style="font-size:0.8rem;color:var(--ink-muted)"><?= $desc ?></div>
              </div>
            </div>
            <div style="background:var(--pm-info-bg, <?= $color ?>0d);border:1px solid var(--pm-info-border, <?= $color ?>33);border-radius:10px;padding:12px 14px;margin:14px 0;font-size:0.8rem;color:var(--ink-muted);display:flex;align-items:center;gap:8px">
              <i class="fa-solid fa-circle-info" style="color:<?= $color ?>"></i>
              Powered by <strong>Razorpay</strong>. Enter your Razorpay API keys below. Members pay securely via the Razorpay checkout.
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
              <div>
                <label style="font-size:0.78rem;font-weight:600;color:var(--ink-muted);display:block;margin-bottom:5px">Razorpay Key ID <span style="color:#e74c3c">*</span></label>
                <input type="text" name="razorpay_key_id"
                  placeholder="rzp_live_xxxxxxxxxxxx"
                  value="<?= htmlspecialchars($plan['razorpay_key_id'] ?? '') ?>"
                  style="width:100%;border:1.5px solid var(--border);border-radius:9px;padding:9px 13px;font-size:0.88rem;outline:none;font-family:monospace;color:var(--ink);background:var(--pm-input-bg,#fafafa)">
              </div>
              <div>
                <label style="font-size:0.78rem;font-weight:600;color:var(--ink-muted);display:block;margin-bottom:5px">Razorpay Key Secret <span style="color:#e74c3c">*</span></label>
                <div style="position:relative">
                  <input type="password" name="razorpay_key_secret" id="rz_secret_<?= $field ?>"
                    placeholder="••••••••••••••••"
                    value="<?= htmlspecialchars($plan['razorpay_key_secret'] ?? '') ?>"
                    style="width:100%;border:1.5px solid var(--border);border-radius:9px;padding:9px 38px 9px 13px;font-size:0.88rem;outline:none;font-family:monospace;color:var(--ink);background:var(--pm-input-bg,#fafafa)">
                  <button type="button" onclick="toggleSecret('rz_secret_<?= $field ?>')" style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--ink-muted);font-size:0.85rem"><i class="fa-solid fa-eye"></i></button>
                </div>
              </div>
            </div>
            <p style="font-size:0.74rem;color:var(--ink-muted);margin-top:10px">
              Get your API keys from <a href="https://dashboard.razorpay.com/app/keys" target="_blank" style="color:<?= $color ?>;font-weight:600">Razorpay Dashboard →</a>
              &nbsp;|&nbsp; Use <code style="background:var(--pm-code-bg,#f3f4f6);padding:1px 5px;border-radius:4px">rzp_test_</code> for testing.
            </p>
          </div>
        </div>
        <?php endforeach; ?>

        <!-- Bank Transfer Panel -->
        <div id="panel_accept_bank" style="display:<?= ($plan['accept_bank'] ?? 0) ? 'block' : 'none' ?>;margin-bottom:16px">
          <div style="background:var(--pm-panel-bg,#fff);border:2px solid #05966933;border-radius:16px;padding:22px">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
              <span style="font-size:1.3rem">🏛️</span>
              <div>
                <div style="font-weight:700;font-size:1rem;color:var(--ink)">Bank Transfer (NEFT / RTGS / IMPS)</div>
                <div style="font-size:0.8rem;color:var(--ink-muted)">Members transfer directly to your bank account and submit UTR for approval.</div>
              </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">

              <!-- Account Holder Name -->
              <div>
                <label style="font-size:0.78rem;font-weight:600;color:var(--ink-muted);display:block;margin-bottom:5px">Account Holder Name <span style="color:#e74c3c">*</span></label>
                <input type="text" name="bank_holder" id="f_bank_holder"
                  placeholder="Full name on account"
                  value="<?= htmlspecialchars($plan['bank_holder'] ?? '') ?>"
                  style="width:100%;border:1.5px solid var(--border);border-radius:9px;padding:9px 13px;font-size:0.88rem;outline:none;font-family:inherit;color:var(--ink);background:var(--pm-input-bg,#fafafa);transition:border-color .15s">
                <div id="err_bank_holder" style="color:#e53e3e;font-size:0.75rem;margin-top:4px;display:none"></div>
              </div>

              <!-- Account Number -->
              <div>
                <label style="font-size:0.78rem;font-weight:600;color:var(--ink-muted);display:block;margin-bottom:5px">
                  Account Number <span style="color:#e74c3c">*</span>
                  <span id="cnt_bank_acct" style="float:right;font-weight:600;font-family:monospace;font-size:0.72rem;color:var(--ink-muted)">0/18</span>
                </label>
                <input type="text" name="bank_account" id="f_bank_account"
                  placeholder="9 – 18 digit account number"
                  value="<?= htmlspecialchars($plan['bank_account'] ?? '') ?>"
                  maxlength="18" inputmode="numeric"
                  oninput="bankAcctInput(this)"
                  style="width:100%;border:1.5px solid var(--border);border-radius:9px;padding:9px 13px;font-size:0.88rem;outline:none;font-family:monospace;color:var(--ink);background:var(--pm-input-bg,#fafafa);transition:border-color .15s;letter-spacing:0.06em">
                <div id="err_bank_account" style="color:#e53e3e;font-size:0.75rem;margin-top:4px;display:none"></div>
                <div style="font-size:0.72rem;color:var(--ink-muted);margin-top:3px">Numbers only · 9 to 18 digits</div>
              </div>

              <!-- IFSC Code -->
              <div>
                <label style="font-size:0.78rem;font-weight:600;color:var(--ink-muted);display:block;margin-bottom:5px">
                  IFSC Code <span style="color:#e74c3c">*</span>
                  <span id="cnt_bank_ifsc" style="float:right;font-weight:600;font-family:monospace;font-size:0.72rem;color:var(--ink-muted)"><?= strlen($plan['bank_ifsc'] ?? '') ?>/11</span>
                </label>
                <input type="text" name="bank_ifsc" id="f_bank_ifsc"
                  placeholder="e.g. SBIN0001234"
                  value="<?= htmlspecialchars($plan['bank_ifsc'] ?? '') ?>"
                  maxlength="11"
                  oninput="bankIfscInput(this)"
                  style="width:100%;border:1.5px solid var(--border);border-radius:9px;padding:9px 13px;font-size:0.88rem;outline:none;font-family:monospace;color:var(--ink);background:var(--pm-input-bg,#fafafa);transition:border-color .15s;text-transform:uppercase;letter-spacing:0.08em">
                <div id="err_bank_ifsc" style="color:#e53e3e;font-size:0.75rem;margin-top:4px;display:none"></div>
                <div style="font-size:0.72rem;color:var(--ink-muted);margin-top:3px">11 chars · 4 letters + 0 + 6 alphanumeric (e.g. SBIN0001234)</div>
              </div>

              <!-- Bank Name — full Indian bank dropdown -->
              <div>
                <label style="font-size:0.78rem;font-weight:600;color:var(--ink-muted);display:block;margin-bottom:5px">Bank Name <span style="color:#e74c3c">*</span></label>
                <select name="bank_name" id="f_bank_name"
                  style="width:100%;border:1.5px solid var(--border);border-radius:9px;padding:9px 13px;font-size:0.88rem;outline:none;font-family:inherit;color:var(--ink);background:var(--pm-input-bg,#fafafa);cursor:pointer;transition:border-color .15s;appearance:none;-webkit-appearance:none;background-image:url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%236b7280' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E\");background-repeat:no-repeat;background-position:right 12px center;padding-right:36px">
                  <option value="">— Select your bank —</option>
                  <?php
                  $indian_banks = [
                    // Public Sector Banks
                    'Bank of Baroda','Bank of India','Bank of Maharashtra',
                    'Canara Bank','Central Bank of India','Indian Bank',
                    'Indian Overseas Bank','Punjab & Sind Bank',
                    'Punjab National Bank','State Bank of India',
                    'UCO Bank','Union Bank of India',
                    // Private Sector Banks
                    'Axis Bank','Bandhan Bank','City Union Bank',
                    'CSB Bank (Catholic Syrian Bank)','DCB Bank',
                    'Dhanlaxmi Bank','Federal Bank','HDFC Bank',
                    'ICICI Bank','IDBI Bank','IDFC First Bank',
                    'IndusInd Bank','Jammu & Kashmir Bank','Karnataka Bank',
                    'Karur Vysya Bank','Kotak Mahindra Bank','Lakshmi Vilas Bank',
                    'Nainital Bank','RBL Bank','South Indian Bank',
                    'Tamilnad Mercantile Bank','YES Bank',
                    // Small Finance Banks
                    'AU Small Finance Bank','Capital Small Finance Bank',
                    'Equitas Small Finance Bank','ESAF Small Finance Bank',
                    'Fincare Small Finance Bank','Jana Small Finance Bank',
                    'North East Small Finance Bank','Shivalik Small Finance Bank',
                    'Suryoday Small Finance Bank','Ujjivan Small Finance Bank',
                    'Unity Small Finance Bank','Utkarsh Small Finance Bank',
                    // Payment Banks
                    'Airtel Payments Bank','India Post Payments Bank',
                    'Fino Payments Bank','Jio Payments Bank',
                    'NSDL Payments Bank','Paytm Payments Bank',
                    // Regional Rural Banks
                    'Andhra Pradesh Grameena Vikas Bank','Andhra Pragathi Grameena Bank',
                    'Arunachal Pradesh Rural Bank','Aryavart Bank',
                    'Assam Gramin Vikash Bank','Bangiya Gramin Vikas Bank',
                    'Baroda Gujarat Gramin Bank','Baroda Rajasthan Kshetriya Gramin Bank',
                    'Baroda UP Bank','Chaitanya Godavari Grameena Bank',
                    'Chhattisgarh Rajya Gramin Bank','Dakshin Bihar Gramin Bank',
                    'Ellaquai Dehati Bank','Himachal Pradesh Gramin Bank',
                    'J&K Grameen Bank','Jharkhand Rajya Gramin Bank',
                    'Karnataka Gramin Bank','Karnataka Vikas Grameena Bank',
                    'Kaveri Grameena Bank','Kerala Gramin Bank',
                    'Madhya Pradesh Gramin Bank','Madhyanchal Gramin Bank',
                    'Maharashtra Gramin Bank','Manipur Rural Bank',
                    'Meghalaya Rural Bank','Mizoram Rural Bank',
                    'Nagaland Rural Bank','Narmada Jhabua Gramin Bank',
                    'Odisha Gramya Bank','Paschim Banga Gramin Bank',
                    'Prathama UP Gramin Bank','Puduvai Bharathiar Grama Bank',
                    'Punjab Gramin Bank','Rajasthan Marudhara Gramin Bank',
                    'Saptagiri Grameena Bank','Sarva Haryana Gramin Bank',
                    'Saurashtra Gramin Bank','Sutlej Gramin Bank',
                    'Telangana Grameena Bank','Tripura Gramin Bank',
                    'Utkal Grameen Bank','Uttar Bihar Gramin Bank',
                    'Uttarakhand Gramin Bank','Uttarbanga Kshetriya Gramin Bank',
                    'Vidharbha Konkan Gramin Bank',
                    // Co-operative Banks
                    'Abhyudaya Co-operative Bank','Ahmedabad District Co-operative Bank',
                    'Bassein Catholic Co-operative Bank','Bombay Mercantile Co-operative Bank',
                    'Citizen Credit Co-operative Bank','Cosmos Co-operative Bank',
                    'Delhi State Co-operative Bank','Gujarat State Co-operative Bank',
                    'Janata Co-operative Bank','Kalyan Janata Co-operative Bank',
                    'Karnataka State Co-operative Apex Bank','Kerala State Co-operative Bank',
                    'Mahanagar Co-operative Bank','Maharashtra State Co-operative Bank',
                    'Model Co-operative Bank','NKGSB Co-operative Bank',
                    'Punjab & Maharashtra Co-operative Bank','Rajkot Nagrik Sahakari Bank',
                    'Saraswat Co-operative Bank','Shamrao Vithal Co-operative Bank',
                    'Surat National Co-operative Bank','The Akola Urban Co-operative Bank',
                    'The Karad Urban Co-operative Bank','The Nasik Merchants Co-operative Bank',
                    'The Surat People Co-operative Bank','Zoroastrian Co-operative Bank',
                    // Foreign Banks (India)
                    'ABN AMRO Bank','American Express Bank',
                    'Bank of America','Bank of Bahrain and Kuwait',
                    'Bank of Ceylon','Bank of Nova Scotia',
                    'Barclays Bank','BNP Paribas',
                    'Citibank','DBS Bank India',
                    'Deutsche Bank','Emirates NBD',
                    'First Abu Dhabi Bank','HSBC India',
                    'JP Morgan Chase Bank','Mashreq Bank',
                    'Mizuho Bank','MUFG Bank',
                    'Qatar National Bank','Royal Bank of Scotland',
                    'Shinhan Bank','Societe Generale',
                    'Standard Chartered Bank India',
                    'Sumitomo Mitsui Banking Corporation',
                    'United Overseas Bank','Westpac Banking Corporation',
                    // Others
                    'ECGC (Export Credit Guarantee Corporation)','EXIM Bank',
                    'NABARD','NHB (National Housing Bank)',
                    'SIDBI','Other',
                  ];
                  sort($indian_banks);
                  $saved_bank = $plan['bank_name'] ?? '';
                  foreach ($indian_banks as $bank):
                  ?>
                  <option value="<?= htmlspecialchars($bank) ?>" <?= $saved_bank === $bank ? 'selected' : '' ?>>
                    <?= htmlspecialchars($bank) ?>
                  </option>
                  <?php endforeach; ?>
                </select>
                <div id="err_bank_name" style="color:#e53e3e;font-size:0.75rem;margin-top:4px;display:none"></div>
              </div>

            </div><!-- /grid -->
          </div>
        </div>

        <script>
        // ── Account Number: digits only, 9–18 chars ──────────────────────────
        function bankAcctInput(el) {
          // Strip non-digits
          el.value = el.value.replace(/\D/g, '').slice(0, 18);
          var len = el.value.length;
          var cnt = document.getElementById('cnt_bank_acct');
          var err = document.getElementById('err_bank_account');
          if (cnt) cnt.textContent = len + '/18';
          if (len === 0) {
            setBankField(el, err, '', '');
          } else if (len < 9) {
            setBankField(el, err, 'error', 'Account number must be at least 9 digits.');
          } else {
            setBankField(el, err, 'ok', '');
          }
        }

        // ── IFSC Code: 4 letters + 0 + 6 alphanumeric, total 11 ─────────────
        function bankIfscInput(el) {
          // Uppercase, strip invalid chars (only A-Z, 0-9)
          el.value = el.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 11);
          var val = el.value;
          var len = val.length;
          var cnt = document.getElementById('cnt_bank_ifsc');
          var err = document.getElementById('err_bank_ifsc');
          if (cnt) cnt.textContent = len + '/11';
          if (len === 0) {
            setBankField(el, err, '', '');
          } else if (len < 11) {
            setBankField(el, err, 'warn', 'IFSC must be exactly 11 characters.');
          } else if (!/^[A-Z]{4}0[A-Z0-9]{6}$/.test(val)) {
            setBankField(el, err, 'error', 'Invalid IFSC format. Must be 4 letters + 0 + 6 alphanumeric (e.g. SBIN0001234).');
          } else {
            setBankField(el, err, 'ok', '');
          }
        }

        // ── Field state helper ────────────────────────────────────────────────
        function setBankField(input, errEl, state, msg) {
          if (!input) return;
          if (state === 'error') {
            input.style.borderColor = '#e53e3e';
            input.style.boxShadow   = '0 0 0 3px rgba(229,62,62,0.12)';
          } else if (state === 'warn') {
            input.style.borderColor = '#d97706';
            input.style.boxShadow   = '0 0 0 3px rgba(217,119,6,0.12)';
          } else if (state === 'ok') {
            input.style.borderColor = '#16a34a';
            input.style.boxShadow   = '0 0 0 3px rgba(22,163,74,0.12)';
          } else {
            input.style.borderColor = 'var(--border)';
            input.style.boxShadow   = 'none';
          }
          if (errEl) {
            errEl.textContent = msg;
            errEl.style.display = msg ? 'block' : 'none';
          }
        }

        // ── Init counters on page load ────────────────────────────────────────
        (function() {
          var acct = document.getElementById('f_bank_account');
          var ifsc = document.getElementById('f_bank_ifsc');
          if (acct && acct.value) bankAcctInput(acct);
          if (ifsc && ifsc.value) bankIfscInput(ifsc);

          // Trigger counter display even without validation
          var cntAcct = document.getElementById('cnt_bank_acct');
          if (acct && cntAcct) cntAcct.textContent = acct.value.length + '/18';
        })();

        // ── Keypress guard for account number (no letters/symbols) ───────────
        document.getElementById('f_bank_account').addEventListener('keypress', function(e) {
          if (!/\d/.test(e.key) && !e.ctrlKey && !e.metaKey) e.preventDefault();
        });

        // ── Paste guard for account number ────────────────────────────────────
        document.getElementById('f_bank_account').addEventListener('paste', function(e) {
          e.preventDefault();
          var pasted = (e.clipboardData || window.clipboardData).getData('text');
          var digits = pasted.replace(/\D/g, '').slice(0, 18);
          this.value = digits;
          bankAcctInput(this);
        });

        // ── Paste guard for IFSC ──────────────────────────────────────────────
        document.getElementById('f_bank_ifsc').addEventListener('paste', function(e) {
          e.preventDefault();
          var pasted = (e.clipboardData || window.clipboardData).getData('text');
          var clean  = pasted.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 11);
          this.value = clean;
          bankIfscInput(this);
        });
        </script>

      </div><!-- /Payment Methods -->

      <script>
      // ── Apply card style based on checked + dark mode ─────────
      function applyCardStyle(lbl, dot, checked, color) {
        var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        if (checked) {
          lbl.style.borderColor = color;
          lbl.style.background  = isDark ? color + '35' : color + '18';
          lbl.style.boxShadow   = isDark ? '0 0 0 1px ' + color + '80' : 'none';
          dot.style.background  = color;
        } else {
          lbl.style.borderColor = 'var(--border)';
          lbl.style.background  = 'var(--white)';
          lbl.style.boxShadow   = 'none';
          dot.style.background  = 'var(--border-dark)';
        }
      }

      function toggleMethod(field, color) {
        var cb    = document.getElementById('cb_' + field);
        var lbl   = document.getElementById('lbl_' + field);
        var dot   = document.getElementById('dot_' + field);
        var panel = document.getElementById('panel_' + field);
        cb.checked = !cb.checked;
        applyCardStyle(lbl, dot, cb.checked, color);
        if (panel) {
          if (cb.checked) { panel.style.display = 'block'; panel.scrollIntoView({behavior:'smooth',block:'nearest'}); }
          else            { panel.style.display = 'none'; }
        }
      }

      // ── Init all cards on page load ──────────────────────────
      var _pmMethods = [
        ['accept_upi',        '#4f46e5'],
        ['accept_card',       '#0ea5e9'],
        ['accept_netbanking', '#8b5cf6'],
        ['accept_bank',       '#059669']
      ];

      function initPaymentCards() {
        _pmMethods.forEach(function(m) {
          var field = m[0], color = m[1];
          var cb  = document.getElementById('cb_' + field);
          var lbl = document.getElementById('lbl_' + field);
          var dot = document.getElementById('dot_' + field);
          if (!cb || !lbl || !dot) return;
          applyCardStyle(lbl, dot, cb.checked, color);
        });
      }

      // Run on page load
      initPaymentCards();

      // Re-run whenever dark mode is toggled (MutationObserver watches data-theme)
      (function() {
        var observer = new MutationObserver(function(mutations) {
          mutations.forEach(function(m) {
            if (m.attributeName === 'data-theme') {
              initPaymentCards();
            }
          });
        });
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
      })();

      // ── QR Mode toggle ───────────────────────────────────────
      function switchQrMode(mode) {
        var autoBox    = document.getElementById('qrModeAutoBox');
        var customBox  = document.getElementById('qrModeCustomBox');
        var dotAuto    = document.getElementById('qrModeDotAuto');
        var dotCustom  = document.getElementById('qrModeDotCustom');
        var uploadSec  = document.getElementById('customQrUploadSection');

        var activeStyle   = 'border:2px solid #22c55e;background:rgba(34,197,94,.12)';
        var inactiveStyle = 'border:2px solid rgba(255,255,255,.15);background:rgba(255,255,255,.07)';
        var dotOn  = 'background:#22c55e;border-color:#22c55e';
        var dotOff = 'background:transparent;border-color:rgba(255,255,255,.4)';

        if (mode === 'auto') {
          autoBox.style.cssText   += ';' + activeStyle;
          customBox.style.cssText += ';' + inactiveStyle;
          dotAuto.style.cssText   += ';' + dotOn;
          dotCustom.style.cssText += ';' + dotOff;
          dotAuto.innerHTML   = '<i class="fa-solid fa-check" style="font-size:0.5rem;color:#fff"></i>';
          dotCustom.innerHTML = '';
          uploadSec.style.display = 'none';
        } else {
          customBox.style.cssText += ';' + activeStyle;
          autoBox.style.cssText   += ';' + inactiveStyle;
          dotCustom.style.cssText += ';' + dotOn;
          dotAuto.style.cssText   += ';' + dotOff;
          dotCustom.innerHTML = '<i class="fa-solid fa-check" style="font-size:0.5rem;color:#fff"></i>';
          dotAuto.innerHTML   = '';
          uploadSec.style.display = 'block';
        }
      }

      // ── Auto-QR live preview ─────────────────────────────────
      var _autoQrTimer = null;
      var _autoQrCurrentUrl = '';

      function scheduleAutoQR() {
        clearTimeout(_autoQrTimer);
        var upiId = document.getElementById('adminUpiId').value.trim();
        if (!upiId) {
          resetAutoQrState();
          return;
        }
        // Show spinner over loader
        document.getElementById('autoQrLoader').style.display = 'flex';
        document.getElementById('autoQrImg').style.display    = 'none';
        document.getElementById('autoQrBadge').style.display  = 'none';
        document.getElementById('autoQrDownloadBtn').style.display = 'none';
        _autoQrTimer = setTimeout(function(){ renderAutoQR(upiId); }, 600);
      }

      function renderAutoQR(upiId) {
        var upiLink = 'upi://pay?pa=' + encodeURIComponent(upiId) + '&pn=UPI+Payment';
        var url = 'https://api.qrserver.com/v1/create-qr-code/?size=260x260&margin=10&ecc=M&data=' + encodeURIComponent(upiLink);
        _autoQrCurrentUrl = url;
        var spin = document.getElementById('autoQrSpin');
        var loader = document.getElementById('autoQrLoader');
        spin.style.display = 'flex';
        loader.style.display = 'flex';
        var img = document.getElementById('autoQrImg');
        img.src = url;
      }

      function onAutoQrLoad() {
        document.getElementById('autoQrLoader').style.display    = 'none';
        document.getElementById('autoQrSpin').style.display      = 'none';
        document.getElementById('autoQrImg').style.display       = 'block';
        document.getElementById('autoQrBadge').style.display     = 'block';
        document.getElementById('autoQrDownloadBtn').style.display = 'flex';
      }

      function onAutoQrError() {
        document.getElementById('autoQrSpin').style.display = 'none';
        document.getElementById('autoQrLoader').innerHTML = '<span style="font-size:0.7rem;color:rgba(255,255,255,.5);text-align:center;padding:8px">QR preview<br>unavailable</span>';
      }

      function resetAutoQrState() {
        document.getElementById('autoQrLoader').style.display    = 'flex';
        document.getElementById('autoQrLoader').innerHTML        = '<i class="fa-solid fa-qrcode" style="font-size:2rem"></i><span style="font-size:0.62rem">Type UPI ID</span>';
        document.getElementById('autoQrImg').style.display       = 'none';
        document.getElementById('autoQrBadge').style.display     = 'none';
        document.getElementById('autoQrSpin').style.display      = 'none';
        document.getElementById('autoQrDownloadBtn').style.display = 'none';
      }

      function downloadAutoQR() {
        var upiId = document.getElementById('adminUpiId').value.trim();
        if (!upiId) return;
        var btn = document.getElementById('autoQrDownloadBtn');
        var origHtml = btn ? btn.innerHTML : '';
        if (btn) { btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Downloading…'; btn.disabled = true; }
        // PHP proxy fetches QR server-side — bypasses browser CORS restriction
        var proxyUrl = '<?= SITE_URL ?>/actions/qr_download.php?upi=' + encodeURIComponent(upiId);
        var link = document.createElement('a');
        link.href = proxyUrl;
        link.download = 'upi-qr-' + upiId.replace(/[^a-z0-9]/gi,'_') + '.png';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        setTimeout(function() { if (btn) { btn.innerHTML = origHtml; btn.disabled = false; } }, 2000);
      }

      // Init auto QR and mode on page load
      (function initQRAndMode() {
        var upiId = document.getElementById('adminUpiId') ? document.getElementById('adminUpiId').value.trim() : '';
        if (upiId) renderAutoQR(upiId);
        // Init mode visuals
        var modeEl = document.querySelector('[name="qr_mode"]:checked');
        var mode = modeEl ? modeEl.value : 'auto';
        switchQrMode(mode);
      })();

      // ── Custom QR upload ──────────────────────────────────────
      function previewQR(input) {
        if (!input.files[0]) return;
        document.getElementById('qr_filename').textContent = input.files[0].name;
        var reader = new FileReader();
        reader.onload = function(e) {
          window._qrCurrentSrc = e.target.result;
          var img = document.getElementById('qr_preview_img');
          var box = document.getElementById('qr_preview_box');
          img.src = e.target.result;
          box.style.display = 'block';
          document.getElementById('qr_edit_btn').style.display   = 'inline-flex';
          document.getElementById('qr_remove_btn').style.display = 'inline-flex';
          setTimeout(openQREditor, 150);
        };
        reader.readAsDataURL(input.files[0]);
      }

      function removeQR() {
        if (!confirm('Remove the custom QR code?')) return;
        document.getElementById('qr_preview_img').src = '';
        document.getElementById('qr_preview_box').style.display  = 'none';
        document.getElementById('qr_edit_btn').style.display     = 'none';
        document.getElementById('qr_remove_btn').style.display   = 'none';
        document.getElementById('qr_filename').textContent       = '';
        document.getElementById('qr_cropped_data').value         = '';
        document.getElementById('upi_qr_upload').value           = '';
        window._qrCurrentSrc = null;
      }

      function toggleSecret(id) {
        var el = document.getElementById(id);
        el.type = el.type === 'password' ? 'text' : 'password';
      }

      // ── Benefits textarea: block typing past 50 chars on the current line ────
(function() {
  var ta = document.getElementById('f_benefits');
  if (!ta) return;

  ta.addEventListener('keydown', function(e) {
    // Always allow control keys: Backspace, Delete, Arrows, Home, End, Tab, Enter
    var allowedKeys = [
      'Backspace','Delete','ArrowLeft','ArrowRight','ArrowUp','ArrowDown',
      'Home','End','Tab','Enter','Escape'
    ];
    if (allowedKeys.indexOf(e.key) !== -1) return;
    // Allow Ctrl/Cmd combos (select all, copy, paste, undo etc.)
    if (e.ctrlKey || e.metaKey) return;

    // Find the current line
    var val   = ta.value;
    var caret = ta.selectionStart;
    var lineStart = val.lastIndexOf('\n', caret - 1) + 1;
    var lineEnd   = val.indexOf('\n', caret);
    if (lineEnd === -1) lineEnd = val.length;
    var currentLineLen = lineEnd - lineStart;

    // Block if current line already has 50 characters
    if (currentLineLen >= 50) {
      e.preventDefault();
    }
  });

  // Also catch paste — clamp each pasted line to 50 chars
  ta.addEventListener('paste', function(e) {
    e.preventDefault();
    var pasted = (e.clipboardData || window.clipboardData).getData('text');
    var lines  = ta.value.split('\n');
    var maxLines = 10;

    // Split pasted text into lines, clamp each to 50 chars
    var pastedLines = pasted.split('\n').map(function(l) {
      return l.substring(0, 50);
    });

    // Insert at cursor
    var start = ta.selectionStart;
    var end   = ta.selectionEnd;
    var before = ta.value.substring(0, start);
    var after  = ta.value.substring(end);
    var merged = (before + pastedLines.join('\n') + after).split('\n');

    // Clamp merged lines: max 10 lines, each max 50 chars
    merged = merged.slice(0, maxLines).map(function(l) {
      return l.substring(0, 50);
    });

    ta.value = merged.join('\n');
    // Move cursor to end of pasted content
    var newPos = (before + pastedLines.join('\n')).length;
    ta.setSelectionRange(newPos, newPos);
    liveLineCount(ta, 'cnt_benefits', 10);
  });
})();

      // ── Live character / line counters ───────────────────────────────────────
function liveCount(el, cntId, max) {
  var len = el.value.length;
  var cnt = document.getElementById(cntId);
  if (!cnt) return;
  cnt.textContent = len + '/' + max;
  cnt.style.color = len >= max ? '#e53e3e' : len >= max * 0.85 ? '#e65100' : 'var(--ink-muted)';
  cnt.style.fontWeight = len >= max ? '800' : '600';
}

function liveLineCount(el, cntId, max) {
  var lines = el.value === '' ? [] : el.value.split('\n');

  // Enforce max lines
  if (lines.length > max) {
    el.value = lines.slice(0, max).join('\n');
    lines = lines.slice(0, max);
  }

  // Enforce max 50 chars per line — trim silently
  var clamped = lines.map(function(l) {
    return l.length > 50 ? l.substring(0, 50) : l;
  });
  if (clamped.join('\n') !== lines.join('\n')) {
    var pos = el.selectionStart;
    el.value = clamped.join('\n');
    el.setSelectionRange(pos, pos);
    lines = clamped;
  }

  var nonEmpty = lines.filter(function(l){ return l.trim() !== ''; }).length;
  var cnt = document.getElementById(cntId);
  if (!cnt) return;
  cnt.textContent = nonEmpty + '/' + max + ' lines';
  cnt.style.color = nonEmpty >= max ? '#e53e3e' : nonEmpty >= max * 0.8 ? '#e65100' : 'var(--ink-muted)';
  cnt.style.fontWeight = nonEmpty >= max ? '800' : '600';
}
      </script>

      <!-- ── QR Editor Modal ──────────────────────────────────────── -->
      <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.css">
      <script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.js"></script>

      <div id="qrEditorModal" style="display:none;position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,0.75);backdrop-filter:blur(4px);padding:20px;overflow-y:auto">
        <div style="max-width:760px;margin:0 auto;background:#fff;border-radius:20px;overflow:hidden;box-shadow:0 30px 80px rgba(0,0,0,0.4)">

          <!-- Header -->
          <div style="display:flex;align-items:center;justify-content:space-between;padding:18px 24px;background:linear-gradient(135deg,#1e3a1e,#2d5a2d);color:#fff">
            <div style="display:flex;align-items:center;gap:12px">
              <div style="width:38px;height:38px;background:rgba(255,255,255,.15);border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:1.1rem"><i class="fa-solid fa-crop-simple"></i></div>
              <div>
                <div style="font-weight:700;font-size:1rem">QR Code Editor</div>
                <div style="font-size:0.75rem;opacity:.7">Crop, rotate and adjust your QR image</div>
              </div>
            </div>
            <button onclick="closeQREditor()" style="background:rgba(255,255,255,.15);border:none;color:#fff;width:36px;height:36px;border-radius:50%;cursor:pointer;font-size:1.2rem;display:flex;align-items:center;justify-content:center;transition:background .15s" onmouseover="this.style.background='rgba(255,255,255,.3)'" onmouseout="this.style.background='rgba(255,255,255,.15)'">&times;</button>
          </div>

          <!-- Toolbar -->
          <div style="display:flex;align-items:center;flex-wrap:wrap;gap:6px;padding:14px 20px;background:#f8fafc;border-bottom:1px solid #e5e7eb">
            <!-- Aspect Ratio -->
            <div style="display:flex;gap:4px;margin-right:6px">
              <button type="button" onclick="setAspect(1)" class="qr-tool-btn" title="Square (1:1)"><i class="fa-solid fa-square"></i> 1:1</button>
              <button type="button" onclick="setAspect(NaN)" class="qr-tool-btn" title="Free crop"><i class="fa-solid fa-expand"></i> Free</button>
            </div>
            <div style="width:1px;height:28px;background:#e5e7eb;margin:0 4px"></div>
            <!-- Rotate -->
            <button type="button" onclick="rotateCrop(-90)" class="qr-tool-btn" title="Rotate left 90°"><i class="fa-solid fa-rotate-left"></i></button>
            <button type="button" onclick="rotateCrop(90)"  class="qr-tool-btn" title="Rotate right 90°"><i class="fa-solid fa-rotate-right"></i></button>
            <div style="width:1px;height:28px;background:#e5e7eb;margin:0 4px"></div>
            <!-- Flip -->
            <button type="button" onclick="flipCrop('x')" class="qr-tool-btn" title="Flip horizontal"><i class="fa-solid fa-arrows-left-right"></i></button>
            <button type="button" onclick="flipCrop('y')" class="qr-tool-btn" title="Flip vertical"><i class="fa-solid fa-arrows-up-down"></i></button>
            <div style="width:1px;height:28px;background:#e5e7eb;margin:0 4px"></div>
            <!-- Zoom -->
            <button type="button" onclick="zoomCrop(0.1)"  class="qr-tool-btn" title="Zoom in"><i class="fa-solid fa-magnifying-glass-plus"></i></button>
            <button type="button" onclick="zoomCrop(-0.1)" class="qr-tool-btn" title="Zoom out"><i class="fa-solid fa-magnifying-glass-minus"></i></button>
            <div style="width:1px;height:28px;background:#e5e7eb;margin:0 4px"></div>
            <!-- Reset -->
            <button type="button" onclick="resetCrop()" class="qr-tool-btn" title="Reset to original"><i class="fa-solid fa-arrow-rotate-left"></i> Reset</button>
            <!-- Move/Crop mode -->
            <div style="margin-left:auto;display:flex;gap:4px">
              <button type="button" onclick="setCropMode('move')" id="btn_mode_move" class="qr-tool-btn active" title="Move mode"><i class="fa-solid fa-hand"></i></button>
              <button type="button" onclick="setCropMode('crop')" id="btn_mode_crop" class="qr-tool-btn" title="Crop mode"><i class="fa-solid fa-crop"></i></button>
            </div>
          </div>

          <!-- Canvas -->
          <div style="background:#1a1a1a;padding:24px;min-height:340px;display:flex;align-items:center;justify-content:center">
            <div style="max-width:100%;max-height:400px;overflow:hidden">
              <img id="qrEditorImg" src="" style="max-width:100%;display:block">
            </div>
          </div>

          <!-- Preview strip + Actions -->
          <div style="padding:18px 24px;border-top:1px solid #e5e7eb;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:14px;background:#fafafa">
            <div style="display:flex;align-items:center;gap:14px">
              <div>
                <div style="font-size:0.72rem;font-weight:600;color:#6b7280;margin-bottom:6px;text-transform:uppercase;letter-spacing:.05em">Preview</div>
                <div style="display:flex;gap:8px;align-items:center">
                  <div style="border:2px solid #e5e7eb;border-radius:10px;overflow:hidden;background:#fff;width:80px;height:80px;display:flex;align-items:center;justify-content:center">
                    <div class="cropper-preview" style="width:76px;height:76px;overflow:hidden"></div>
                  </div>
                  <div style="border:2px solid #e5e7eb;border-radius:50%;overflow:hidden;background:#fff;width:60px;height:60px;display:flex;align-items:center;justify-content:center">
                    <div class="cropper-preview" style="width:56px;height:56px;overflow:hidden;border-radius:50%"></div>
                  </div>
                </div>
              </div>
            </div>
            <div style="display:flex;gap:10px">
              <button type="button" onclick="closeQREditor()" style="padding:10px 22px;border-radius:10px;border:1.5px solid #e5e7eb;background:#fff;color:#374151;font-weight:600;font-size:0.88rem;cursor:pointer;font-family:inherit;transition:all .15s" onmouseover="this.style.background='#f3f4f6'" onmouseout="this.style.background='#fff'">Cancel</button>
              <button type="button" onclick="applyCrop()" style="padding:10px 24px;border-radius:10px;border:none;background:linear-gradient(135deg,#2d5a2d,#4a8c4a);color:#fff;font-weight:700;font-size:0.88rem;cursor:pointer;font-family:inherit;display:flex;align-items:center;gap:8px;transition:all .15s;box-shadow:0 4px 14px rgba(45,90,45,.35)" onmouseover="this.style.transform='translateY(-1px)'" onmouseout="this.style.transform='none'">
                <i class="fa-solid fa-check"></i> Apply & Save
              </button>
            </div>
          </div>
        </div>
      </div>

      <style>
      .qr-tool-btn { display:inline-flex;align-items:center;gap:5px;padding:6px 12px;border-radius:8px;border:1.5px solid var(--border);background:var(--white);color:var(--ink);font-size:0.8rem;font-weight:600;cursor:pointer;transition:all .15s;font-family:inherit; }
      .qr-tool-btn:hover  { background:var(--cream);border-color:var(--border-dark); }
      .qr-tool-btn.active { background:#1e3a1e;color:#fff;border-color:#1e3a1e; }
      </style>

      <script>
      var _cropper = null;
      var _flipX = 1, _flipY = 1;

      function openQREditor() {
        var src = window._qrCurrentSrc || document.getElementById('qr_preview_img')?.src;
        if (!src || src === window.location.href) { alert('Please upload a QR image first.'); return; }
        var modal = document.getElementById('qrEditorModal');
        var img   = document.getElementById('qrEditorImg');
        img.src = src;
        modal.style.display = 'block';
        document.body.style.overflow = 'hidden';
        _flipX = 1; _flipY = 1;
        setTimeout(function() {
          if (_cropper) { _cropper.destroy(); _cropper = null; }
          _cropper = new Cropper(img, {
            aspectRatio: 1,
            viewMode: 1,
            dragMode: 'move',
            autoCropArea: 0.9,
            restore: false,
            guides: true,
            center: true,
            highlight: false,
            cropBoxMovable: true,
            cropBoxResizable: true,
            toggleDragModeOnDblclick: true,
            preview: '.cropper-preview',
          });
        }, 100);
      }

      function closeQREditor() {
        document.getElementById('qrEditorModal').style.display = 'none';
        document.body.style.overflow = '';
        if (_cropper) { _cropper.destroy(); _cropper = null; }
      }

      function applyCrop() {
        if (!_cropper) return;
        var canvas = _cropper.getCroppedCanvas({ width:800, height:800, imageSmoothingQuality:'high' });
        var dataURL = canvas.toDataURL('image/png');
        // Update preview
        var img = document.getElementById('qr_preview_img');
        var box = document.getElementById('qr_preview_box');
        var ph  = document.getElementById('qr_placeholder');
        img.src = dataURL;
        if (box) box.style.display = 'block';
        if (ph)  ph.style.display  = 'none';
        window._qrCurrentSrc = dataURL;
        // Store cropped data for form submission
        document.getElementById('qr_cropped_data').value = dataURL;
        // Clear the file input since we're using cropped data
        document.getElementById('upi_qr_upload').value = '';
        document.getElementById('qr_filename').textContent = '✓ Edited';
        closeQREditor();
      }

      function rotateCrop(deg) { if (_cropper) _cropper.rotate(deg); }
      function zoomCrop(ratio) { if (_cropper) _cropper.zoom(ratio); }
      function resetCrop()     { if (_cropper) { _cropper.reset(); _flipX=1; _flipY=1; } }
      function setAspect(r)   { if (_cropper) _cropper.setAspectRatio(r); }
      function flipCrop(axis) {
        if (!_cropper) return;
        if (axis === 'x') { _flipX *= -1; _cropper.scaleX(_flipX); }
        else              { _flipY *= -1; _cropper.scaleY(_flipY); }
      }
      function setCropMode(mode) {
        if (!_cropper) return;
        _cropper.setDragMode(mode);
        document.getElementById('btn_mode_move').classList.toggle('active', mode==='move');
        document.getElementById('btn_mode_crop').classList.toggle('active', mode==='crop');
      }
      // Close modal on backdrop click
      document.getElementById('qrEditorModal').addEventListener('click', function(e) {
        if (e.target === this) closeQREditor();
      });
      </script>

      <style>
        .field-error { color:#e53e3e; font-size:0.8rem; margin-top:5px; min-height:16px; display:none; }
        .field-error.visible { display:block; }
        .form-input.input-error, .mem-pm-inner input.input-error { border-color:#e53e3e !important; box-shadow:0 0 0 3px rgba(229,62,62,0.12) !important; }
        .form-input.input-ok { border-color:#68d391 !important; }
        #membershipForm .val-banner { display:none; background:#fff0f0; border:1px solid #feb2b2; border-radius:10px; padding:12px 18px; margin-bottom:20px; color:#c53030; font-size:0.88rem; }
        #membershipForm .val-banner.visible { display:flex; align-items:flex-start; gap:10px; }
      </style>

      <div class="val-banner" id="valBanner">
        <span style="font-size:1.1rem;flex-shrink:0">⚠️</span>
        <div id="valBannerText"></div>
      </div>

      <div style="display:flex;align-items:center;gap:16px;margin-bottom:20px">
        <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-weight:500">
          <input type="checkbox" name="is_active" value="1" <?= ($plan['is_active'] ?? 0) ? 'checked' : '' ?>
            style="width:18px;height:18px;accent-color:var(--pistachio-dark)">
          Activate membership plan (make it visible to followers)
        </label>
      </div>

      <button type="submit" class="btn btn-primary">💾 Save Membership Plan</button>
    </form>

<script>
(function () {
  var form = document.getElementById('membershipForm');
  if (!form) return;

  function showErr(id, msg) {
    var el = document.getElementById(id);
    if (!el) return;
    el.textContent = msg;
    el.style.cssText = 'color:#e53e3e;font-size:0.8rem;margin-top:4px;display:block;font-weight:500';
  }
  function clearErr(id) {
    var el = document.getElementById(id);
    if (el) { el.textContent = ''; el.style.display = 'none'; }
  }
  function fieldErr(input, errId, msg) {
    input.style.borderColor = '#e53e3e';
    input.style.boxShadow   = '0 0 0 3px rgba(229,62,62,0.15)';
    showErr(errId, msg);
    if (!firstBad) firstBad = input;
  }
  function fieldOk(input, errId) {
    input.style.borderColor = '';
    input.style.boxShadow   = '';
    clearErr(errId);
  }
  function ensureErr(afterEl, id) {
    if (document.getElementById(id)) return;
    var d = document.createElement('div');
    d.id = id;
    d.style.display = 'none';
    afterEl.parentNode.insertBefore(d, afterEl.nextSibling);
  }

  var firstBad;

  form.addEventListener('submit', function (e) {
    firstBad = null;
    var ok = true;

    /* 1. Plan title */
    var title = document.getElementById('f_plan_title');
    if (title) {
      if (!title.value.trim()) { fieldErr(title, 'err_plan_title', 'Plan name is required.'); ok = false; }
      else fieldOk(title, 'err_plan_title');
    }

    /* 2. Price */
    var price = document.getElementById('f_price');
    if (price) {
      var pv = parseFloat(price.value);
      if (price.value.trim() === '' || isNaN(pv) || pv < 0) {
        fieldErr(price, 'err_price', 'Enter a valid price (0 for free plan).');
        ok = false;
      } else fieldOk(price, 'err_price');
    }

    /* 3. UPI ID */
    var upiPanel = document.getElementById('panel_accept_upi');
    if (upiPanel && upiPanel.style.display !== 'none') {
      var upiInput = document.getElementById('adminUpiId');
      if (upiInput) {
        ensureErr(upiInput, 'err_upi_id');
        var uv = upiInput.value.trim();
        if (!uv) {
          fieldErr(upiInput, 'err_upi_id', 'UPI ID is required when UPI is enabled.'); ok = false;
        } else if (!/^[a-zA-Z0-9.\-_]{2,256}@[a-zA-Z]{2,64}$/.test(uv)) {
          fieldErr(upiInput, 'err_upi_id', 'Enter a valid UPI ID (e.g. yourname@upi).'); ok = false;
        } else fieldOk(upiInput, 'err_upi_id');
      }
    }

    /* 4. Razorpay (Card + Net Banking) */
    ['panel_accept_card', 'panel_accept_netbanking'].forEach(function (pid) {
      var panel = document.getElementById(pid);
      if (!panel || panel.style.display === 'none') return;

      var keyId = panel.querySelector('input[placeholder*="rzp_live"], input[placeholder*="rzp_"]');
      if (keyId) {
        var kid = 'err_rzp_key_' + pid;
        ensureErr(keyId, kid);
        if (!keyId.value.trim()) { fieldErr(keyId, kid, 'Razorpay Key ID is required.'); ok = false; }
        else fieldOk(keyId, kid);
      }

      var sec = panel.querySelector('input[type="password"]');
      if (sec) {
        var sid = 'err_rzp_sec_' + pid;
        ensureErr(sec, sid);
        if (!sec.value.trim()) { fieldErr(sec, sid, 'Razorpay Key Secret is required.'); ok = false; }
        else fieldOk(sec, sid);
      }
    });

    /* 5. Bank Transfer */
    var bankPanel = document.getElementById('panel_accept_bank');
    if (bankPanel && bankPanel.style.display !== 'none') {
      [
        { name: 'bank_holder',  label: 'Account holder name' },
        { name: 'bank_account', label: 'Account number' },
        { name: 'bank_ifsc',    label: 'IFSC code' },
        { name: 'bank_name',    label: 'Bank name' }
      ].forEach(function (bf) {
        var inp = bankPanel.querySelector('input[name="' + bf.name + '"]');
        if (!inp) return;
        var eid = 'err_' + bf.name;
        ensureErr(inp, eid);
        if (!inp.value.trim()) {
          fieldErr(inp, eid, bf.label + ' is required.'); ok = false;
        } else {
          if (bf.name === 'bank_ifsc' && !/^[A-Z]{4}0[A-Z0-9]{6}$/i.test(inp.value.trim())) {
            fieldErr(inp, eid, 'Enter a valid IFSC code (e.g. SBIN0001234).'); ok = false;
          } else fieldOk(inp, eid);
        }
      });
    }

    /* 6. At least one payment method */
    var anyEnabled = form.querySelector(
      'input[name="accept_upi"]:checked,input[name="accept_card"]:checked,' +
      'input[name="accept_netbanking"]:checked,input[name="accept_bank"]:checked'
    );
    var pmErr = document.getElementById('err_payment_method');
    if (!anyEnabled) {
      if (!pmErr) {
        pmErr = document.createElement('div');
        pmErr.id = 'err_payment_method';
        var pmRef = form.querySelector('[id^="panel_accept"]');
        if (pmRef) pmRef.parentNode.insertBefore(pmErr, pmRef);
      }
      if (pmErr) {
        pmErr.textContent = '⚠️ Please enable at least one payment method.';
        pmErr.style.cssText = 'color:#e53e3e;font-size:0.85rem;font-weight:600;padding:10px 14px;background:rgba(229,62,62,0.08);border-radius:8px;margin-bottom:14px;border:1px solid rgba(229,62,62,0.2);display:block';
      }
      if (!firstBad) firstBad = pmErr;
      ok = false;
    } else {
      if (pmErr) { pmErr.textContent = ''; pmErr.style.display = 'none'; }
    }

    if (!ok) {
      e.preventDefault();
      if (firstBad) { firstBad.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
      if (firstBad && firstBad.focus) firstBad.focus();
    }
  });

  /* Clear red border on typing */
  form.addEventListener('input', function (e) {
    var inp = e.target;
    if (inp.style && inp.style.borderColor === 'rgb(229, 62, 62)') {
      inp.style.borderColor = '';
      inp.style.boxShadow   = '';
    }
  });
})();
</script>

    <script>
    (function() {
      var form = document.getElementById('membershipForm');
      if (!form) return;

      function setError(inputId, errId, msg) {
        var inp = document.getElementById(inputId);
        var err = document.getElementById(errId);
        if (!inp || !err) return;
        inp.classList.add('input-error');
        inp.classList.remove('input-ok');
        err.textContent = msg;
        err.classList.add('visible');
      }
      function clearError(inputId, errId) {
        var inp = document.getElementById(inputId);
        var err = document.getElementById(errId);
        if (!inp || !err) return;
        inp.classList.remove('input-error');
        inp.classList.add('input-ok');
        err.textContent = '';
        err.classList.remove('visible');
      }

      // Live validation on blur
      var planTitle = document.getElementById('f_plan_title');
      var price     = document.getElementById('f_price');
      if (planTitle) planTitle.addEventListener('blur', function() {
        if (!this.value.trim()) setError('f_plan_title','err_plan_title','Plan name is required.');
        else clearError('f_plan_title','err_plan_title');
      });
      if (price) price.addEventListener('blur', function() {
        if (!this.value || parseFloat(this.value) < 1) setError('f_price','err_price','Enter a valid price (min ₹1).');
        else clearError('f_price','err_price');
      });

      form.addEventListener('submit', function(e) {
        var errors = [];
        var firstFocus = null;

        // Plan Title
        if (!planTitle || !planTitle.value.trim()) {
          setError('f_plan_title','err_plan_title','Plan name is required.');
          errors.push('Plan Name is required.');
          if (!firstFocus) firstFocus = planTitle;
        } else { clearError('f_plan_title','err_plan_title'); }

        // Price
        if (!price || !price.value || parseFloat(price.value) < 1) {
          setError('f_price','err_price','Enter a valid price (min ₹1).');
          errors.push('Monthly Price must be at least ₹1.');
          if (!firstFocus) firstFocus = price;
        } else { clearError('f_price','err_price'); }

        // At least one payment method enabled
        var pmChecks = form.querySelectorAll('input[name="accept_upi"], input[name="accept_card"], input[name="accept_netbanking"], input[name="accept_bank"]');
        var anyPM = false;
        pmChecks.forEach(function(cb){ if(cb.checked) anyPM = true; });
        if (!anyPM) {
          errors.push('Enable at least one Payment Method.');
        }

        // UPI validation
        var upiCb  = form.querySelector('input[name="accept_upi"]');
        var upiId  = form.querySelector('input[name="upi_id"]');
        if (upiCb && upiCb.checked && upiId && !upiId.value.trim()) {
          upiId.classList.add('input-error');
          errors.push('UPI ID is required when UPI payment is enabled.');
          if (!firstFocus) firstFocus = upiId;
        }

        // Razorpay (card) validation
        var cardCb  = form.querySelector('input[name="accept_card"]');
        var rzKeyId = form.querySelector('input[name="razorpay_key_id"]');
        var rzSec   = form.querySelector('input[name="razorpay_key_secret"]');
        if (cardCb && cardCb.checked) {
          if (rzKeyId && !rzKeyId.value.trim()) {
            rzKeyId.classList.add('input-error');
            errors.push('Razorpay Key ID is required for Card/UPI payments.');
            if (!firstFocus) firstFocus = rzKeyId;
          }
          if (rzSec && !rzSec.value.trim()) {
            rzSec.classList.add('input-error');
            errors.push('Razorpay Key Secret is required for Card/UPI payments.');
            if (!firstFocus) firstFocus = rzSec;
          }
        }

        // Netbanking (same Razorpay keys, different panel)
        var nbCb   = form.querySelector('input[name="accept_netbanking"]');
        var nbKeyId = form.querySelectorAll('input[name="razorpay_key_id"]')[1];
        var nbSec   = form.querySelectorAll('input[name="razorpay_key_secret"]')[1];
        if (nbCb && nbCb.checked) {
          if (nbKeyId && !nbKeyId.value.trim()) {
            nbKeyId.classList.add('input-error');
            errors.push('Razorpay Key ID is required for Net Banking.');
            if (!firstFocus) firstFocus = nbKeyId;
          }
        }

        // Bank Transfer validation
        var bankCb   = form.querySelector('input[name="accept_bank"]');
        var bankHold = form.querySelector('input[name="bank_holder"]');
        var bankAcct = form.querySelector('input[name="bank_account"]');
        var bankIfsc = form.querySelector('input[name="bank_ifsc"]');
        if (bankCb && bankCb.checked) {
          if (bankHold && !bankHold.value.trim()) {
            bankHold.classList.add('input-error');
            errors.push('Account Holder Name is required for Bank Transfer.');
            if (!firstFocus) firstFocus = bankHold;
          }
          if (bankAcct && !bankAcct.value.trim()) {
            bankAcct.classList.add('input-error');
            errors.push('Account Number is required for Bank Transfer.');
            if (!firstFocus) firstFocus = bankAcct;
          }
          if (bankIfsc && !bankIfsc.value.trim()) {
            bankIfsc.classList.add('input-error');
            errors.push('IFSC Code is required for Bank Transfer.');
            if (!firstFocus) firstFocus = bankIfsc;
          }
        }

        if (errors.length) {
          e.preventDefault();
          var banner = document.getElementById('valBanner');
          var bannerText = document.getElementById('valBannerText');
          bannerText.innerHTML = '<strong>Please fix the following:</strong><ul style="margin:6px 0 0 16px;padding:0">' +
            errors.map(function(er){ return '<li>' + er + '</li>'; }).join('') + '</ul>';
          banner.classList.add('visible');
          banner.scrollIntoView({ behavior:'smooth', block:'center' });
          if (firstFocus) setTimeout(function(){ firstFocus.focus(); }, 400);
        } else {
          var banner = document.getElementById('valBanner');
          banner.classList.remove('visible');
        }
      });
    })();
    </script>
  </div>
</div>

<?php if ($plan && $plan['upi_id']): ?>
<!-- Preview Card -->
<div class="admin-card" style="margin-top:24px">
  <div class="admin-card-header"><div class="admin-card-title">👁️ Preview — How it looks to followers</div></div>
  <div class="admin-card-body">
    <div style="max-width:380px;border:2px solid var(--border);border-radius:20px;overflow:hidden">
      <div style="background:linear-gradient(135deg,#1e3a1e,#3d7a3d);padding:28px;color:#fff;text-align:center">
        <div style="display:flex;align-items:center;justify-content:center;width:52px;height:52px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 3px 12px rgba(217,119,6,.5);border:3px solid #fff;margin:0 auto 8px;"><i class="fa-solid fa-star" style="font-size:1.1rem;color:#fff;"></i></div>
        <div style="font-size:1.3rem;font-weight:700"><?= htmlspecialchars($plan['title'] ?? 'Premium Member') ?></div>
        <div style="font-size:2.2rem;font-weight:800;margin-top:12px">₹<?= number_format($plan['price'],0) ?><span style="font-size:0.9rem;font-weight:400">/month</span></div>
      </div>
      <div style="padding:20px;background:var(--white)">
        <?php if ($benefits_list): foreach ($benefits_list as $b): ?>
        <div style="display:flex;align-items:center;gap:8px;padding:6px 0;font-size:0.88rem;color:var(--ink)">
          <span style="color:#16a34a;font-weight:700">✓</span> <?= htmlspecialchars($b) ?>
        </div>
        <?php endforeach; endif; ?>
        <button style="width:100%;margin-top:16px;padding:12px;background:linear-gradient(135deg,#1e3a1e,#3d7a3d);color:#fff;border:none;border-radius:10px;font-weight:700;font-size:1rem;cursor:pointer">
          <span style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;min-width:14px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);vertical-align:middle;position:relative;top:-1px;flex-shrink:0;" title="Member"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span> Become a Member
        </button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ══ Members List ══════════════════════════════════════════════════════ -->
<?php elseif ($tab === 'members'): ?>
<div class="admin-card">
  <div class="admin-card-header">
    <div class="admin-card-title">👥 Members & Pending Requests</div>
  </div>
  <!-- Search bar -->
  <div style="padding:16px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
    <div style="position:relative;flex:1">
      <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.85rem;pointer-events:none"></i>
      <input type="text" id="memSearch" class="search-input"
             placeholder="Search members by name, email, status or payment ref..."
             style="width:100%;padding-left:36px;font-size:0.88rem"
             autocomplete="off" />
    </div>
    <span id="memSearchCount" style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap"></span>
  </div>
  <div class="admin-card-body" style="padding:0">
    <?php if (empty($subscribers)): ?>
    <div style="text-align:center;padding:60px;color:var(--ink-muted)">
      <div style="font-size:3rem;margin-bottom:12px">👥</div>
      <div style="font-weight:600">No members yet</div>
      <div style="font-size:0.88rem;margin-top:4px">Activate your plan so followers can subscribe</div>
    </div>
    <?php else: ?>
    <div style="padding:0 20px">
      <?php
$active_subs    = array_filter($subscribers, fn($s) => in_array($s['status'], ['active','pending']));
$cancelled_subs = array_filter($subscribers, fn($s) => in_array($s['status'], ['cancelled','expired']));
?>

<?php if (empty($active_subs) && empty($cancelled_subs)): ?>
<div style="text-align:center;padding:60px;color:var(--ink-muted)">
  <div style="font-size:3rem;margin-bottom:12px">👥</div>
  <div style="font-weight:600">No members yet</div>
  <div style="font-size:0.88rem;margin-top:4px">Activate your plan so followers can subscribe</div>
</div>
<?php else: ?>

<!-- Cancelled members -->
<?php if (!empty($cancelled_subs)): ?>
<div style="padding:16px 20px 0;border-top:1px solid var(--border);margin-top:8px">
  <div style="font-size:0.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.07em;color:#dc2626;margin-bottom:12px;display:flex;align-items:center;gap:8px">
    <i class="fa-solid fa-ban"></i> Cancelled Members (<?= count($cancelled_subs) ?>)
  </div>
  <?php foreach ($cancelled_subs as $sub): ?>
  <div class="member-row" style="opacity:0.72" data-member="<?= htmlspecialchars(strtolower(
        ($sub['sub_name'] ?? '') . ' ' .
        ($sub['sub_email'] ?? '') . ' ' .
        ($sub['status'] ?? 'cancelled') . ' ' .
        ($sub['payment_ref'] ?? '')
  )) ?>">
    <div class="member-avatar" style="background:#f3f4f6;color:#6b7280">
      <?php if ($sub['sub_img']): ?>
        <img src="<?= UPLOADS_URL . htmlspecialchars($sub['sub_img']) ?>" style="width:100%;height:100%;object-fit:cover">
      <?php else: ?>
        <?= strtoupper(substr($sub['sub_name'] ?? 'U', 0, 1)) ?>
      <?php endif; ?>
    </div>
    <div style="flex:1;min-width:0">
      <div style="font-weight:600;font-size:0.95rem"><?= htmlspecialchars($sub['sub_name']) ?></div>
      <div style="font-size:0.82rem;color:var(--ink-muted)"><?= htmlspecialchars($sub['sub_email']) ?></div>
      <?php if ($sub['payment_ref']): ?>
      <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:2px">
        Ref: <code style="background:var(--cream);color:var(--ink);padding:1px 6px;border-radius:4px"><?= htmlspecialchars($sub['payment_ref']) ?></code>
      </div>
      <?php endif; ?>
    </div>
    <div style="text-align:right;flex-shrink:0">
      <span class="status-badge status-cancelled">Cancelled</span>
      <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:4px">
        ₹<?= number_format($sub['amount_paid'],0) ?> · <?= timeAgo($sub['created_at']) ?>
      </div>
      <?php if ($sub['expires_at']): ?>
      <div style="font-size:0.75rem;color:#dc2626;margin-top:2px">Cancelled <?= date('M j, Y', strtotime($sub['expires_at'])) ?></div>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php endif; ?>

<?php if (!empty($active_subs)): ?>
<div style="padding:0 20px">
  <?php foreach ($active_subs as $sub): ?>
      <div class="member-row" data-member="<?= htmlspecialchars(strtolower(
            ($sub['sub_name'] ?? '') . ' ' .
            ($sub['sub_email'] ?? '') . ' ' .
            ($sub['status'] ?? '') . ' ' .
            ($sub['payment_ref'] ?? '') . ' ' .
            ($sub['payment_method'] ?? '')
      )) ?>">
        <div class="member-avatar">
          <?php if ($sub['sub_img']): ?>
            <img src="<?= UPLOADS_URL . htmlspecialchars($sub['sub_img']) ?>" style="width:100%;height:100%;object-fit:cover">
          <?php else: ?>
            <?= strtoupper(substr($sub['sub_name'] ?? 'U', 0, 1)) ?>
          <?php endif; ?>
        </div>
        <div style="flex:1;min-width:0">
          <div style="font-weight:600;font-size:0.95rem"><?= htmlspecialchars($sub['sub_name']) ?></div>
          <div style="font-size:0.82rem;color:var(--ink-muted)"><?= htmlspecialchars($sub['sub_email']) ?></div>
          <?php if ($sub['payment_ref']): ?>
          <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:2px">
            Ref: <code style="background:var(--cream);color:var(--ink);padding:1px 6px;border-radius:4px"><?= htmlspecialchars($sub['payment_ref']) ?></code>
            · <?= htmlspecialchars($sub['payment_method'] ?? '') ?>
          </div>
          <?php endif; ?>
        </div>
        <div style="text-align:right;flex-shrink:0">
          <span class="status-badge status-<?= $sub['status'] ?>"><?= ucfirst($sub['status']) ?></span>
          <div style="font-size:0.78rem;color:var(--ink-muted);margin-top:4px">
            ₹<?= number_format($sub['amount_paid'],0) ?>
            · <?= timeAgo($sub['created_at']) ?>
          </div>
          <?php if ($sub['expires_at'] && $sub['status'] === 'active'): ?>
          <div style="font-size:0.75rem;color:var(--pistachio-dark);margin-top:2px">Expires <?= date('M j, Y', strtotime($sub['expires_at'])) ?></div>
          <?php endif; ?>
        </div>
        <?php if ($sub['status'] === 'pending'): ?>
        <div style="display:flex;gap:8px;margin-left:12px;flex-direction:column;align-items:flex-end">
          <?php if (!empty($sub['approve_token'])): ?>
          <a href="<?= SITE_URL ?>/actions/quick_approve.php?token=<?= urlencode($sub['approve_token']) ?>"
             style="display:inline-flex;align-items:center;justify-content:center;gap:6px;width:130px;padding:7px 14px;border-radius:9px;background:linear-gradient(135deg,#16a34a,#22c55e);color:#fff;font-size:0.8rem;font-weight:700;text-decoration:none;box-shadow:0 3px 10px rgba(22,163,74,.35);transition:all .15s"
             onmouseover="this.style.transform='translateY(-1px)'" onmouseout="this.style.transform='none'"
             title="One-click approval via secure link">
            ⚡ Approve
          </a>
          <?php endif; ?>
          <form method="POST" style="display:inline">
            <input type="hidden" name="action" value="reject">
            <input type="hidden" name="sub_id" value="<?= $sub['id'] ?>">
            <button type="submit" title="Reject"
              style="display:inline-flex;align-items:center;justify-content:center;gap:6px;width:130px;padding:7px 14px;border-radius:9px;background:linear-gradient(135deg,#dc2626,#ef4444);color:#fff;font-size:0.8rem;font-weight:700;border:none;cursor:pointer;box-shadow:0 3px 10px rgba(220,38,38,.35);transition:all .15s"
              onmouseover="this.style.transform='translateY(-1px)'" onmouseout="this.style.transform='none'">
              ✕ Reject
            </button>
          </form>
        </div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<script>
// ── Live Member Search (filters member rows) ────────────────────────────────
(function(){
  var input   = document.getElementById('memSearch');
  var countEl = document.getElementById('memSearchCount');
  if (!input) return;

  input.addEventListener('input', function(){
    var q = input.value.trim().toLowerCase();
    var rows = document.querySelectorAll('.member-row[data-member]');
    var visible = 0;
    rows.forEach(function(r){
      var hay = r.getAttribute('data-member') || '';
      var match = !q || hay.indexOf(q) !== -1;
      r.style.display = match ? '' : 'none';
      if (match) visible++;
    });
    if (q) countEl.textContent = visible + ' result' + (visible !== 1 ? 's' : '') + ' found';
    else countEl.textContent = '';
  });
})();
</script>

<!-- ══ Payment History ═══════════════════════════════════════════════════════ -->
<?php elseif ($tab === 'history'): ?>
<div class="admin-card">
  <div class="admin-card-header">
    <div class="admin-card-title">📋 Full Payment History</div>
    <div style="font-size:0.82rem;color:var(--ink-muted)">All payments ever received — cancelled payments are non-refundable and kept in your earnings</div>
  </div>
  <!-- Search bar -->
  <div style="padding:16px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
    <div style="position:relative;flex:1">
      <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.85rem;pointer-events:none"></i>
      <input type="text" id="histSearch" class="search-input"
             placeholder="Search member, email, ref, method or status..."
             style="width:100%;padding-left:36px;font-size:0.88rem"
             autocomplete="off" />
    </div>
    <span id="histSearchCount" style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap"></span>
  </div>
  <div class="admin-card-body" style="padding:0">
    <?php if (empty($all_subs)): ?>
    <div style="text-align:center;padding:60px;color:var(--ink-muted)">
      <div style="font-size:3rem;margin-bottom:12px">📋</div>
      <div style="font-weight:600">No payment history yet</div>
    </div>
    <?php else: ?>
    <table class="admin-table">
      <thead>
        <tr>
          <th>Member</th>
          <th>Amount</th>
          <th>Payment Ref</th>
          <th>Method</th>
          <th>Status</th>
          <th>Date</th>
          <th>Expires / Cancelled</th>
        </tr>
      </thead>
      <tbody id="histTableBody">
        <?php foreach ($all_subs as $row): ?>
        <tr data-hist="<?= htmlspecialchars(strtolower(
            ($row['sub_name'] ?? '') . ' ' .
            ($row['sub_email'] ?? '') . ' ' .
            ($row['payment_ref'] ?? '') . ' ' .
            ($row['payment_method'] ?? '') . ' ' .
            ($row['status'] ?? '')
        )) ?>">
          <td>
            <div style="font-weight:600;font-size:0.9rem"><?= htmlspecialchars($row['sub_name']) ?></div>
            <div style="font-size:0.78rem;color:var(--ink-muted)"><?= htmlspecialchars($row['sub_email']) ?></div>
          </td>
          <td style="font-weight:700;color:<?= in_array($row['status'],['active','cancelled','expired']) ? '#16a34a' : 'var(--ink-muted)' ?>">
            <?= in_array($row['status'],['active','cancelled','expired']) ? '₹'.number_format($row['amount_paid'],0) : '—' ?>
          </td>
          <td style="font-size:0.8rem">
            <?php if ($row['payment_ref']): ?>
            <code style="background:var(--cream);color:var(--ink);padding:2px 7px;border-radius:4px;font-size:0.75rem"><?= htmlspecialchars($row['payment_ref']) ?></code>
            <?php else: ?>—<?php endif; ?>
          </td>
          <td style="font-size:0.82rem"><?= htmlspecialchars($row['payment_method'] ?? '—') ?></td>
          <td>
            <span class="status-badge status-<?= $row['status'] ?>"><?= ucfirst($row['status']) ?></span>
            <?php if ($row['status'] === 'cancelled'): ?>
            <div style="font-size:0.72rem;color:#e65100;margin-top:3px">Non-refundable ✓</div>
            <?php endif; ?>
          </td>
          <!-- Created — three states:
           1. status='scheduled' + scheduled_at set  → orange "Publishes on" (pending)
           2. status='published' + scheduled_at set  → muted "Scheduled" label (auto-published)
           3. scheduled_at is NULL                   → plain created_at (normal publish/draft)
      -->
      <?php
        $ep_has_scheduled   = !empty($ep['scheduled_at']);
        $ep_still_scheduled = ($ep['status'] === 'scheduled' && $ep_has_scheduled);
        $ep_auto_published  = ($ep['status'] === 'published'  && $ep_has_scheduled);
        $ep_display_ts      = $ep_has_scheduled
            ? strtotime($ep['scheduled_at'])
            : ($ep_created ? strtotime($ep_created) : null);
      ?>
      <td style="font-size:0.82rem;white-space:nowrap">
        <?php if ($ep_still_scheduled): ?>
          <div style="font-size:0.65rem;font-weight:700;color:#e65100;text-transform:uppercase;letter-spacing:.05em;margin-bottom:2px">
            <i class="fa-regular fa-clock" style="margin-right:2px"></i> Publishes on
          </div>
          <?php if ($ep_display_ts): ?>
          <span style="font-weight:600;color:#e65100"><?= date('M j, Y', $ep_display_ts) ?></span>
          <div style="font-size:0.72rem;color:#e65100"><?= date('h:i A', $ep_display_ts) ?></div>
          <?php endif; ?>
        <?php elseif ($ep_auto_published): ?>
          <div style="font-size:0.65rem;font-weight:600;color:var(--ink-faint);text-transform:uppercase;letter-spacing:.04em;margin-bottom:2px">
            <i class="fa-regular fa-clock" style="margin-right:2px"></i> Scheduled
          </div>
          <?php if ($ep_display_ts): ?>
          <span style="color:var(--ink-muted)"><?= date('M j, Y', $ep_display_ts) ?></span>
          <div style="font-size:0.72rem;color:var(--ink-faint)"><?= date('h:i A', $ep_display_ts) ?></div>
          <?php endif; ?>
        <?php else: ?>
          <?php if ($ep_display_ts): ?>
          <span style="color:var(--ink-muted)"><?= date('M j, Y', $ep_display_ts) ?></span>
          <div style="font-size:0.72rem;color:var(--ink-faint)"><?= date('h:i A', $ep_display_ts) ?></div>
          <?php else: ?>
          <span style="color:var(--ink-faint)">—</span>
          <?php endif; ?>
        <?php endif; ?>
      </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <div id="histNoResults" style="display:none;text-align:center;padding:48px;color:var(--ink-muted)">
      <div style="font-size:2rem;margin-bottom:8px">📋</div>
      <div style="font-weight:600">No payments match your search</div>
    </div>
    <div style="padding:14px 20px;background:#f9fafb;border-top:1px solid var(--border);display:flex;justify-content:flex-end;align-items:center;gap:12px">
      <span style="font-size:0.85rem;color:var(--ink-muted)">Total lifetime earnings:</span>
      <span style="font-size:1.1rem;font-weight:800;color:#16a34a">₹<?= number_format($total_earned, 0) ?></span>
    </div>
    <?php endif; ?>
  </div>
</div>

<!-- ══ Exclusive Posts ══════════════════════════════════════════════════════ -->
<?php elseif ($tab === 'posts'): ?>
<div class="admin-card">
  <div class="admin-card-header">
    <div class="admin-card-title">🔒 Members-Only Posts</div>
    <a href="<?= SITE_URL ?>/admin/create-post.php" class="btn btn-primary btn-sm">+ New Exclusive Post</a>
  </div>
  <!-- Search bar -->
  <div style="padding:16px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px">
    <div style="position:relative;flex:1">
      <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--ink-muted);font-size:0.85rem;pointer-events:none"></i>
      <input type="text" id="postSearch" class="search-input"
             placeholder="Search exclusive posts by title or status..."
             style="width:100%;padding-left:36px;font-size:0.88rem"
             autocomplete="off" />
    </div>
    <span id="postSearchCount" style="font-size:0.82rem;color:var(--ink-muted);white-space:nowrap"></span>
  </div>
  <div style="overflow-x:auto">
    <table class="admin-table">
  <thead>
    <tr>
      <th>Title</th>
      <th>Status</th>
      <th style="text-align:right">Views</th>
      <th>Created</th>
      <th>Updated</th>
      <th>Edit</th>
    </tr>
  </thead>
  <tbody id="postTableBody">
    <?php
    $ep_q = $conn->query("SELECT id,slug,title,status,views,created_at,updated_at,scheduled_at FROM posts WHERE author_id=$uid AND is_members_only=1 ORDER BY created_at DESC");
    $ep_count = 0;
    if ($ep_q) while ($ep = $ep_q->fetch_assoc()):
      $ep_count++;
      $ep_created  = $ep['created_at'] ?? '';
      $ep_updated  = $ep['updated_at'] ?? '';
      $was_updated = $ep_updated
                     && $ep_updated !== $ep_created
                     && strtotime($ep_updated) > strtotime($ep_created) + 60;
 
      // ── Created column logic (mirrors posts.php) ─────────────────────────
      // $ep_is_scheduled  : still pending its scheduled time
      // $ep_was_scheduled : had a scheduled_at but is now published
      //                     → show scheduled_at as "Published on"
      $ep_is_scheduled  = ($ep['status'] === 'scheduled' && !empty($ep['scheduled_at']));
      $ep_was_scheduled = ($ep['status'] === 'published'  && !empty($ep['scheduled_at']));
 
      $ep_display_ts = ($ep_is_scheduled || $ep_was_scheduled)
          ? strtotime($ep['scheduled_at'])
          : ($ep_created ? strtotime($ep_created) : null);
    ?>
    <tr data-post="<?= htmlspecialchars(strtolower(($ep['title'] ?? '') . ' ' . ($ep['status'] ?? ''))) ?>">
 
      <!-- Title -->
      <td style="font-weight:600;min-width:180px">
        <div style="display:flex;align-items:center;gap:6px">
          <span style="color:#d97706;flex-shrink:0">🔒</span>
          <a href="<?= SITE_URL ?>/post.php?slug=<?= urlencode($ep['slug']) ?>"
             target="_blank"
             title="View: <?= htmlspecialchars($ep['title']) ?>"
             style="color:inherit;text-decoration:none;transition:color .18s;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;word-break:break-word;"
             onmouseover="this.style.color='var(--pistachio-dark)';this.style.textDecoration=''"
             onmouseout="this.style.color='inherit';this.style.textDecoration='none'">
            <?= htmlspecialchars($ep['title']) ?>
          </a>
        </div>
      </td>
 
      <!-- Status -->
      <td>
        <span class="status-badge <?= $ep['status']==='published' ? 'status-active' : 'status-pending' ?>">
          <?= ucfirst($ep['status']) ?>
        </span>
      </td>
 
      <!-- Views -->
      <td style="font-size:0.85rem;text-align:right"><?= number_format($ep['views']) ?></td>
 
      <!-- Created column ────────────────────────────────────────────────────
           • status=scheduled + scheduled_at  → orange  "Publishes on"
           • status=published + scheduled_at  → green   "Published on"
           • all others                       → grey    created_at
      ──────────────────────────────────────────────────────────────────────── -->
      <td style="font-size:0.82rem;white-space:nowrap;color:<?= $ep_is_scheduled ? '#e65100' : ($ep_was_scheduled ? 'var(--pistachio-dark)' : 'var(--ink-muted)') ?>">
        <?php if ($ep_is_scheduled): ?>
          <div style="font-size:0.68rem;font-weight:700;color:#e65100;text-transform:uppercase;letter-spacing:.04em;margin-bottom:2px">Publishes on</div>
        <?php elseif ($ep_was_scheduled): ?>
          <div style="font-size:0.68rem;font-weight:700;color:var(--pistachio-dark);text-transform:uppercase;letter-spacing:.04em;margin-bottom:2px">Published on</div>
        <?php endif; ?>
        <?php if ($ep_display_ts): ?>
          <span style="<?= ($ep_is_scheduled || $ep_was_scheduled) ? 'font-weight:600' : '' ?>">
            <?= date('M j, Y', $ep_display_ts) ?>
          </span>
          <div style="font-size:0.72rem;color:<?= $ep_is_scheduled ? '#e65100' : ($ep_was_scheduled ? 'var(--pistachio-dark)' : 'var(--ink-faint)') ?>">
            <?= date('h:i A', $ep_display_ts) ?>
          </div>
        <?php else: ?>
          <span style="color:var(--ink-faint)">—</span>
        <?php endif; ?>
      </td>
 
      <!-- Updated -->
      <td style="font-size:0.82rem;white-space:nowrap">
        <?php if ($was_updated): ?>
          <span style="color:var(--pistachio-dark);font-weight:600"><?= date('M j, Y', strtotime($ep_updated)) ?></span>
          <div style="font-size:0.72rem;color:var(--ink-muted)"><?= date('h:i A', strtotime($ep_updated)) ?></div>
        <?php else: ?>
          <span style="color:var(--ink-faint)">—</span>
        <?php endif; ?>
      </td>
 
      <!-- Edit -->
      <td>
        <a href="create-post.php?edit=<?= $ep['id'] ?>" class="action-link" title="Edit post">
          <i class="fa-solid fa-pen"></i>
        </a>
      </td>
 
    </tr>
    <?php endwhile; ?>
        <?php if (!$ep_count): ?>
        <tr><td colspan="5" style="text-align:center;padding:40px;color:var(--ink-muted)">
          🔒 No exclusive posts yet.<br>
          <a href="create-post.php" style="color:var(--pistachio-dark)">Create your first exclusive post →</a>
        </td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <div id="postNoResults" style="display:none;text-align:center;padding:48px;color:var(--ink-muted)">
      <div style="font-size:2rem;margin-bottom:8px">🔒</div>
      <div style="font-weight:600">No posts match your search</div>
    </div>
  </div>
</div>

<!-- Live search wiring is included globally at the end of the page -->

<!-- ══ How It Works ═══════════════════════════════════════════════════════ -->
<?php elseif ($tab === 'howto'): ?>
<div class="admin-card">
  <div class="admin-card-header"><div class="admin-card-title">📖 How the Membership System Works</div></div>
  <div class="admin-card-body">
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:24px">
      <?php
      $steps = [
        ['1', 'Set Up Your Plan', 'Go to Plan Setup → set your monthly price, UPI ID, and benefits. Toggle "Activate" to make it live.', '#1e3a1e'],
        ['2', 'Followers Subscribe', 'Visitors on your author profile see the "Become a Member" button and your price. They click it to start.', '#1d4ed8'],
        ['3', 'Payment via UPI', 'The user pays your UPI ID directly through Google Pay, PhonePe, Paytm, etc. and submits the reference number.', '#7c3aed'],
        ['4', 'You Approve', 'You see the request in the Members tab. Verify payment in your UPI app, then click Approve. Member gets notified.', '#065f46'],
        ['5', 'Members get a Badge', 'Approved members see a gold ⭐ badge on your posts and profile — showing they are a valued member.', '#b45309'],
        ['6', 'Exclusive Content', 'Mark any post as "Members Only" when writing. Non-members see a paywall and prompt to subscribe.', '#dc2626'],
      ];
      foreach ($steps as [$n, $title, $desc, $color]):
      ?>
      <div style="display:flex;gap:14px;padding:16px;background:var(--cream);border-radius:12px">
        <div style="width:36px;height:36px;border-radius:50%;background:<?= $color ?>;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:1rem;flex-shrink:0"><?= $n ?></div>
        <div>
          <div style="font-weight:700;margin-bottom:4px"><?= $title ?></div>
          <div style="font-size:0.86rem;color:var(--ink-muted);line-height:1.5"><?= $desc ?></div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>

    <div style="margin-top:24px;padding:20px;background:#fef3c7;border-radius:12px;border:1px solid #fde68a">
      <div style="font-weight:700;color:#92400e;margin-bottom:8px">💡 Tips for Success</div>
      <ul style="margin:0;padding-left:20px;font-size:0.88rem;color:#78350f;line-height:1.8">
        <li>Set a fair price — ₹49–₹199/month works well for most creators</li>
        <li>Offer at least 2–3 exclusive posts per month to justify the subscription</li>
        <li>Describe clear benefits so followers know exactly what they're paying for</li>
        <li>Check your Members tab daily to approve new payment requests quickly</li>
        <li>Always verify the payment reference in your UPI app before approving</li>
      </ul>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
// ── Live Search: Payment History + Exclusive Posts ───────────────────────────
// NOTE: This must be loaded on ALL tabs; otherwise the search inputs exist but
// the listeners never attach (e.g. when opening ?tab=history directly).
(function(){
  function wire(inputId, tbodyId, attr, countId, noId, singular, plural) {
    var input = document.getElementById(inputId);
    var tbody = document.getElementById(tbodyId);
    var count = document.getElementById(countId);
    var noRes = document.getElementById(noId);
    if (!input || !tbody) return;

    input.addEventListener('input', function(){
      var q = input.value.trim().toLowerCase();
      var rows = tbody.querySelectorAll('tr[' + attr + ']');
      var visible = 0;
      rows.forEach(function(r){
        var hay = r.getAttribute(attr) || '';
        var match = !q || hay.indexOf(q) !== -1;
        r.style.display = match ? '' : 'none';
        if (match) visible++;
      });
      if (q) {
        if (count) count.textContent = visible + ' ' + (visible === 1 ? singular : plural) + ' found';
        if (noRes) noRes.style.display = visible === 0 ? 'block' : 'none';
      } else {
        if (count) count.textContent = '';
        if (noRes) noRes.style.display = 'none';
      }
    });
  }

  wire('histSearch','histTableBody','data-hist','histSearchCount','histNoResults','payment','payments');
  wire('postSearch','postTableBody','data-post','postSearchCount','postNoResults','post','posts');
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
