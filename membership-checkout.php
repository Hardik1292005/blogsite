<?php
require_once 'config/database.php';

$conn->query("CREATE TABLE IF NOT EXISTS membership_plans (
    id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL UNIQUE,
    title VARCHAR(200), description TEXT, price DECIMAL(10,2), currency VARCHAR(10) DEFAULT 'INR',
    upi_id VARCHAR(200), benefits TEXT, is_active TINYINT(1) DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");
$conn->query("CREATE TABLE IF NOT EXISTS membership_subscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL, subscriber_id INT NOT NULL,
    plan_id INT NOT NULL, status ENUM('pending','active','expired','cancelled') DEFAULT 'pending',
    amount_paid DECIMAL(10,2), payment_ref VARCHAR(300), payment_method VARCHAR(100),
    started_at DATETIME, expires_at DATETIME, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_author_sub (author_id, subscriber_id)
)");
// Migration: drop old UNIQUE KEY to allow payment history rows
if (!$conn->query("SELECT 1 FROM _migrations WHERE name='drop_uniq_sub_membership'")->num_rows) {
    $conn->query("ALTER TABLE membership_subscriptions DROP INDEX uniq_sub");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('drop_uniq_sub_membership')");
}
$conn->query("ALTER TABLE membership_subscriptions ADD COLUMN IF NOT EXISTS approve_token VARCHAR(64) DEFAULT NULL");
$conn->query("ALTER TABLE user_notifications ADD COLUMN IF NOT EXISTS link VARCHAR(500) DEFAULT NULL");
// Add new columns if not exist
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS upi_qr_image VARCHAR(255) DEFAULT NULL");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS razorpay_key_id VARCHAR(200) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS bank_account VARCHAR(100) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS bank_ifsc VARCHAR(30) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS bank_name VARCHAR(100) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS bank_holder VARCHAR(100) DEFAULT ''");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS accept_upi TINYINT(1) DEFAULT 1");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS accept_card TINYINT(1) DEFAULT 0");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS accept_netbanking TINYINT(1) DEFAULT 0");
$conn->query("ALTER TABLE membership_plans ADD COLUMN IF NOT EXISTS accept_bank TINYINT(1) DEFAULT 0");

$author_id = (int)($_GET['author'] ?? 0);
if (!$author_id) { header('Location: ' . SITE_URL . '/blog.php'); exit; }

$author = $conn->query("SELECT * FROM users WHERE id=$author_id AND is_blocked=0")->fetch_assoc();
$plan   = $conn->query("SELECT * FROM membership_plans WHERE author_id=$author_id AND is_active=1")->fetch_assoc();
if (!$author || !$plan) { header('Location: ' . SITE_URL . '/author.php?id=' . $author_id); exit; }

$step = $_GET['step'] ?? 'plan'; // 'plan' or 'pay'

$existing = null;
if (isLoggedIn()) {
    $uid = (int)$_SESSION['user_id'];
    $existing = $conn->query("SELECT * FROM membership_subscriptions WHERE author_id=$author_id AND subscriber_id=$uid")->fetch_assoc();
}

$success = $error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isLoggedIn()) {
    $uid = (int)$_SESSION['user_id'];
    if (($_POST['action'] ?? '') === 'cancel_membership') {
        $conn->query("UPDATE membership_subscriptions SET status='cancelled', expires_at=NOW()
            WHERE author_id=$author_id AND subscriber_id=$uid AND status='active'");
        $member_name = $conn->real_escape_string($_SESSION['name'] ?? 'A member');
        $author_name_esc = $conn->real_escape_string($author['name'] ?? 'Author');
        // Notify post author
        $conn->query("INSERT INTO user_notifications (user_id,type,title,message,is_read,created_at)
            VALUES ($author_id,'membership_cancelled','🚫 Membership Cancelled',
            '{$member_name} has cancelled their membership.',0,NOW())");
        // Notify admins
        require_once __DIR__ . '/includes/notify.php';
        notifyAdmins($conn, 'membership_cancelled',
            '🚫 Membership Cancelled',
            $member_name . ' cancelled their membership with ' . $author_name_esc,
            SITE_URL . '/admin/membership_admin.php?tab=members'
        );
        header('Location: ' . SITE_URL . '/author.php?id=' . $author_id); exit;
    } else {
        $payment_ref    = $conn->real_escape_string(trim($_POST['payment_ref'] ?? ''));
        $payment_method = $conn->real_escape_string(trim($_POST['payment_method'] ?? ''));
        if (!$payment_ref)   { $error = 'Please enter your payment reference / UTR number.'; $step = 'pay'; }
        elseif (!$payment_method) { $error = 'Please select your payment method.'; $step = 'pay'; }
        else {
            $amount  = (float)$plan['price'];
            $plan_id = (int)$plan['id'];

            // Generate a cryptographically secure approval token
            $approve_token = bin2hex(random_bytes(24)); // 48-char hex token
            $token_esc     = $conn->real_escape_string($approve_token);

            // Check if there's already a PENDING row for this user-author pair
            // (user resubmitting the same pending request — update it, don't add duplicate)
            $existing_pending = $conn->query("SELECT id FROM membership_subscriptions
                WHERE author_id=$author_id AND subscriber_id=$uid AND status='pending' LIMIT 1")->fetch_assoc();

            if ($existing_pending) {
                // Update the existing pending row with new payment details
                $conn->query("UPDATE membership_subscriptions
                    SET payment_ref='$payment_ref', payment_method='$payment_method',
                        amount_paid=$amount, approve_token='$token_esc', created_at=NOW()
                    WHERE id={$existing_pending['id']}");
            } else {
                // New payment (fresh join or re-join after cancellation) — INSERT a new row
                // This preserves the old cancelled row's amount_paid in the author's earnings
                $conn->query("INSERT INTO membership_subscriptions
                    (author_id, subscriber_id, plan_id, status, amount_paid, payment_ref, payment_method, approve_token, created_at)
                    VALUES ($author_id, $uid, $plan_id, 'pending', $amount, '$payment_ref', '$payment_method', '$token_esc', NOW())");
            }

            // Build quick-approve link
            $quick_url  = SITE_URL . '/actions/quick_approve.php?token=' . $approve_token;
            $sub_name   = $conn->real_escape_string($_SESSION['name'] ?? 'Someone');
            $amount_fmt = '₹' . number_format($amount, 0);
            $method_lbl = $conn->real_escape_string(ucwords(str_replace('_', ' ', $_POST['payment_method'] ?? '')));
            $ref_short  = $conn->real_escape_string(substr(trim($_POST['payment_ref'] ?? ''), 0, 20));
            $quick_esc  = $conn->real_escape_string($quick_url);

            $conn->query("INSERT INTO user_notifications (user_id,type,title,message,is_read,created_at)
                VALUES ($author_id,'membership_request','💳 New Payment — $sub_name',
                '{$sub_name} paid {$amount_fmt} via {$method_lbl} (Ref: {$ref_short}). Quick Approve: {$quick_esc}',
                0,NOW())
                ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message),is_read=0,created_at=NOW()");
            $conn->query("UPDATE user_notifications SET link='$quick_esc'
                WHERE user_id=$author_id AND type='membership_request' ORDER BY created_at DESC LIMIT 1");

            // Also notify admins about new membership payment
            require_once __DIR__ . '/includes/notify.php';
            notifyAdmins($conn, 'new_payment',
                '💰 New Membership Payment',
                $sub_name . ' paid ' . $amount_fmt . ' to ' . $conn->real_escape_string($author['name'] ?? 'Author'),
                SITE_URL . '/admin/membership_admin.php?tab=members'
            );

            $success  = 'submitted';
            $existing = $conn->query("SELECT * FROM membership_subscriptions WHERE author_id=$author_id AND subscriber_id=$uid")->fetch_assoc();
            $step     = 'done';
        }
    }
}

$benefits_list = array_filter(array_map('trim', explode("\n", $plan['benefits'] ?? '')));
$price_fmt     = '₹' . number_format($plan['price'], 0);
$page_title    = 'Join ' . $author['name'] . "'s Membership";
$extra_head    = '<style>
:root { --green-deep:#1e3a1e; --green-mid:#2d5a2d; --green-light:#4a8c4a; --gold:#d97706; --gold-light:#fef3c7; }
.mc-wrap { max-width:520px; margin:0 auto; padding:32px 20px 80px; }
/* ── Plan Card ───────────────────────────────────── */
.pc { background:linear-gradient(160deg,var(--green-deep) 0%,var(--green-mid) 55%,#3a7a3a 100%); border-radius:24px; overflow:hidden; box-shadow:0 20px 60px rgba(0,0,0,0.18); }
.pc-head { padding:32px 32px 0; }
.pc-badge { display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.2);color:rgba(255,255,255,.85);font-size:0.7rem;font-weight:700;padding:4px 12px;border-radius:100px;text-transform:uppercase;letter-spacing:.07em;margin-bottom:16px }
.pc-title { font-size:1.6rem;font-weight:800;color:#fff;margin:0 0 4px;display:flex;align-items:center;gap:10px }
.pc-price { font-size:3.2rem;font-weight:900;color:#fff;line-height:1;margin:20px 0 2px }
.pc-per   { font-size:0.9rem;color:rgba(255,255,255,.6);margin-bottom:16px }
.pc-desc  { font-size:0.9rem;color:rgba(255,255,255,.78);line-height:1.7;margin-bottom:20px }
.pc-divider { border:none;border-top:1px solid rgba(255,255,255,.12);margin:0 }
.pc-benefits { padding:20px 32px }
.pc-benefits-label { font-size:0.7rem;text-transform:uppercase;letter-spacing:.1em;color:rgba(255,255,255,.5);margin-bottom:14px }
.pc-benefit { display:flex;align-items:center;gap:12px;padding:9px 0;border-bottom:1px solid rgba(255,255,255,.08);font-size:0.9rem;color:rgba(255,255,255,.9) }
.pc-benefit:last-child { border-bottom:none }
.pc-check { width:22px;height:22px;border-radius:50%;background:rgba(255,255,255,.18);display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:0.65rem;color:#fff }
.pc-footer { padding:20px 32px 28px }
.pc-note { display:flex;align-items:center;gap:8px;background:rgba(255,255,255,.08);border-radius:12px;padding:12px 14px;font-size:0.8rem;color:rgba(255,255,255,.65);margin-bottom:20px }
.pc-join-btn { width:100%;padding:16px;border-radius:14px;border:none;background:linear-gradient(135deg,#fff 0%,#f0fdf4 100%);color:var(--green-deep);font-weight:800;font-size:1.05rem;cursor:pointer;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:10px;transition:all .2s;box-shadow:0 4px 20px rgba(0,0,0,0.2) }
.pc-join-btn:hover { transform:translateY(-2px);box-shadow:0 8px 28px rgba(0,0,0,0.25) }
/* ── Payment Page ────────────────────────────────── */
.pay-header { display:flex;align-items:center;gap:14px;margin-bottom:28px;padding-bottom:20px;border-bottom:1px solid var(--border) }
.pay-author-avatar { width:52px;height:52px;border-radius:50%;overflow:hidden;background:var(--pistachio-light);display:flex;align-items:center;justify-content:center;font-size:1.3rem;font-weight:700;color:var(--pistachio-dark);flex-shrink:0 }
.pay-author-avatar img { width:100%;height:100%;object-fit:cover }
.pay-amount-pill { margin-left:auto;background:var(--green-deep);color:#fff;border-radius:100px;padding:7px 18px;font-weight:800;font-size:1rem;white-space:nowrap }
/* ── Method tabs ─────────────────────────────────── */
.meth-tabs { display:flex;gap:8px;margin-bottom:24px;flex-wrap:wrap }
.meth-tab { flex:1;min-width:80px;padding:10px 8px;border-radius:12px;border:2px solid var(--border);background:#fff;cursor:pointer;text-align:center;transition:all .15s;font-family:inherit }
.meth-tab-icon { font-size:1.4rem;margin-bottom:4px }
.meth-tab-lbl  { font-size:0.72rem;font-weight:600;color:var(--ink-muted) }
.meth-tab.active { border-color:var(--pistachio-dark);background:#f0fdf4 }
.meth-tab.active .meth-tab-lbl { color:var(--pistachio-dark) }
/* ── UPI section ─────────────────────────────────── */
.upi-box { background:linear-gradient(135deg,#f0fdf4,#dcfce7);border:2px solid #86efac;border-radius:18px;padding:24px;text-align:center;margin-bottom:16px }
.upi-id-display { font-size:1.25rem;font-weight:800;color:#14532d;background:#fff;padding:12px 20px;border-radius:12px;border:2px dashed #22c55e;cursor:pointer;display:inline-block;transition:all .15s;letter-spacing:.01em;word-break:break-all }
.upi-id-display:hover { background:#f0fdf4;transform:scale(1.01) }
.qr-wrap { display:flex;justify-content:center;margin:16px 0 }
.qr-img  { width:260px;height:260px;object-fit:contain;background:#fff;border-radius:20px;padding:14px;border:2px solid #86efac;box-shadow:0 8px 28px rgba(0,0,0,0.12) }
.upi-apps { display:flex;justify-content:center;gap:6px;flex-wrap:wrap;margin-top:12px }
.upi-app-chip { display:inline-flex;align-items:center;gap:5px;background:#fff;border:1px solid #bbf7d0;border-radius:100px;padding:4px 12px;font-size:0.75rem;font-weight:600;color:#166534 }
/* ── Method panels ───────────────────────────────── */
.meth-panel { display:none }
.meth-panel.active { display:block }
.info-box { background:#f8fafc;border:1px solid #e5e7eb;border-radius:14px;padding:16px;margin-bottom:16px;display:flex;gap:12px;align-items:flex-start }
.info-icon { width:36px;height:36px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:1rem;flex-shrink:0 }
/* ── Payment apps grid ───────────────────────────── */
.app-grid { display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:20px }
.app-opt input { display:none }
.app-lbl { display:flex;flex-direction:column;align-items:center;gap:5px;padding:12px 8px;border:2px solid var(--border);border-radius:12px;cursor:pointer;font-size:0.78rem;font-weight:600;color:var(--ink-muted);transition:all .15s;text-align:center }
.app-lbl .app-icon { font-size:1.5rem }
.app-opt input:checked + .app-lbl { border-color:var(--pistachio-dark);background:#f0fdf4;color:var(--pistachio-dark) }
.app-lbl:hover { border-color:var(--pistachio-dark) }
/* ── UTR input ───────────────────────────────────── */
.utr-input { width:100%;padding:14px 16px;border:2px solid var(--border);border-radius:12px;font-size:1rem;font-family:monospace;outline:none;transition:border-color .15s;background:#fafafa }
.utr-input:focus { border-color:var(--pistachio-dark);background:#fff }
/* ── Submit btn ──────────────────────────────────── */
.submit-btn { width:100%;padding:16px;border-radius:14px;border:none;background:linear-gradient(135deg,var(--green-mid),var(--green-light));color:#fff;font-weight:800;font-size:1rem;cursor:pointer;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:10px;transition:all .2s;box-shadow:0 4px 16px rgba(45,90,45,.35);margin-top:20px }
.submit-btn:hover { transform:translateY(-2px);box-shadow:0 8px 24px rgba(45,90,45,.45) }
/* ── Status cards ────────────────────────────────── */
.status-card { border-radius:20px;padding:32px;text-align:center }
.status-pending { background:#fef3c7;border:2px solid #fde68a }
.status-active  { background:#d1fae5;border:2px solid #6ee7b7 }
/* ── Confirmation modal ──────────────────────────── */
.modal-overlay { display:none;position:fixed;inset:0;background:rgba(0,0,0,0.55);z-index:99999;align-items:center;justify-content:center;padding:20px;backdrop-filter:blur(3px) }
.modal-box { background:#fff;border-radius:22px;padding:36px 28px;max-width:420px;width:100%;box-shadow:0 30px 80px rgba(0,0,0,0.25);text-align:center;animation:modalIn .2s ease }
@keyframes modalIn { from{opacity:0;transform:translateY(20px) scale(.95)} to{opacity:1;transform:none} }
</style>';
require_once 'includes/header.php';
?>

<div class="mc-wrap">

  <!-- Back link -->
  <a href="author.php?id=<?= $author_id ?>" style="display:inline-flex;align-items:center;gap:6px;color:var(--ink-muted);text-decoration:none;font-size:0.85rem;font-weight:500;margin-bottom:24px">
    <i class="fa-solid fa-arrow-left" style="font-size:0.75rem"></i> Back to <?= htmlspecialchars($author['name']) ?>
  </a>

<?php if ($step === 'done'): ?>
  <!-- ── VERIFICATION SCREEN (live polling) ──────────────────────────── -->
  <div id="verifyScreen" style="text-align:center;padding:20px 0">

    <!-- Animated status indicator -->
    <div id="verifyIcon" style="width:88px;height:88px;border-radius:50%;background:linear-gradient(135deg,#fef3c7,#fde68a);display:flex;align-items:center;justify-content:center;margin:0 auto 20px;font-size:2.2rem;box-shadow:0 8px 24px rgba(217,119,6,.25);transition:all .5s">
      ⏳
    </div>

    <h2 id="verifyTitle" style="font-size:1.4rem;font-weight:800;color:var(--ink);margin-bottom:8px">Verifying Your Payment…</h2>
    <p id="verifyMsg" style="color:var(--ink-muted);line-height:1.7;max-width:380px;margin:0 auto 24px;font-size:0.92rem">
      Your payment details have been sent to <strong><?= htmlspecialchars($author['name']) ?></strong>.<br>
      Checking for approval every few seconds…
    </p>

    <!-- Live pulse bar -->
    <div id="verifyPulse" style="max-width:320px;margin:0 auto 28px;background:#f3f4f6;border-radius:100px;height:6px;overflow:hidden">
      <div id="verifyPulseBar" style="height:100%;width:0%;background:linear-gradient(90deg,#86efac,#22c55e);border-radius:100px;transition:width .4s ease;animation:pulseWidth 3s ease-in-out infinite"></div>
    </div>

    <!-- Payment summary card -->
    <div style="background:#fff;border:1.5px solid var(--border);border-radius:18px;padding:20px;margin-bottom:24px;text-align:left">
      <div style="font-size:0.75rem;font-weight:700;color:var(--ink-muted);text-transform:uppercase;letter-spacing:.07em;margin-bottom:14px">Payment Submitted</div>
      <div style="display:flex;flex-direction:column;gap:0">
        <?php
        $details = [
          ['Plan',   htmlspecialchars($plan['title'])],
          ['Amount', $price_fmt . '/month'],
          ['Ref / UTR', '<code style="background:#f3f4f6;padding:2px 8px;border-radius:6px;font-size:0.85rem">' . htmlspecialchars($existing['payment_ref'] ?? '—') . '</code>'],
          ['Method', ucwords(str_replace('_',' ', $existing['payment_method'] ?? '—'))],
          ['Submitted', date('d M Y, h:i A')],
        ];
        foreach ($details as [$lbl, $val]): ?>
        <div style="display:flex;justify-content:space-between;align-items:center;padding:9px 0;border-bottom:1px solid #f3f4f6;font-size:0.88rem">
          <span style="color:var(--ink-muted);font-weight:500"><?= $lbl ?></span>
          <span style="font-weight:700;color:var(--ink)"><?= $val ?></span>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- What happens next -->
    <div id="nextSteps" style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:16px;padding:18px 20px;margin-bottom:24px;text-align:left">
      <div style="font-size:0.75rem;font-weight:700;color:#166534;text-transform:uppercase;letter-spacing:.07em;margin-bottom:12px">What happens next</div>
      <?php foreach (['Author receives instant notification with payment details','Author verifies and clicks Quick Approve','Your membership activates automatically — no page refresh needed'] as $i => $s): ?>
      <div style="display:flex;gap:12px;align-items:flex-start;<?= $i<2?'margin-bottom:10px':'' ?>">
        <div id="step<?=$i+1?>dot" style="width:24px;height:24px;border-radius:50%;background:<?= $i===0?'var(--green-mid)':'#d1fae5'?>;color:<?= $i===0?'#fff':'#6b7280'?>;display:flex;align-items:center;justify-content:center;font-size:0.68rem;font-weight:700;flex-shrink:0;transition:all .4s"><?= $i===0?'✓':$i+1 ?></div>
        <span style="font-size:0.85rem;color:var(--ink);padding-top:3px"><?= $s ?></span>
      </div>
      <?php endforeach; ?>
    </div>

    <div id="verifyFooter" style="font-size:0.78rem;color:var(--ink-muted);display:flex;align-items:center;justify-content:center;gap:6px">
      <i class="fa-solid fa-rotate" id="spinIcon" style="animation:spin 2s linear infinite;color:var(--pistachio-dark)"></i>
      <span id="pollStatus">Checking status…</span>
    </div>
  </div>

  <style>
  @keyframes pulseWidth { 0%{width:5%} 50%{width:80%} 100%{width:5%} }
  @keyframes spin { from{transform:rotate(0deg)} to{transform:rotate(360deg)} }
  </style>

  <script>
  var _pollInterval = null;
  var _pollCount    = 0;
  var _authorId     = <?= $author_id ?>;
  var _statusUrl    = '<?= SITE_URL ?>/actions/payment_status.php?author=<?= $author_id ?>';

  function pollStatus() {
    _pollCount++;
    document.getElementById('pollStatus').textContent = 'Checking status… (' + _pollCount + ')';

    fetch(_statusUrl)
      .then(function(r){ return r.json(); })
      .then(function(data) {
        if (data.status === 'active') {
          activationSuccess();
        } else if (data.status === 'cancelled') {
          activationRejected();
        }
        // else still pending — keep polling
      })
      .catch(function(){
        document.getElementById('pollStatus').textContent = 'Network error — retrying…';
      });
  }

  function activationSuccess() {
    clearInterval(_pollInterval);

    // Update icon
    var icon = document.getElementById('verifyIcon');
    icon.innerHTML = '🎉';
    icon.style.background = 'linear-gradient(135deg,#d1fae5,#a7f3d0)';
    icon.style.boxShadow  = '0 8px 28px rgba(52,199,89,.3)';

    // Update text
    document.getElementById('verifyTitle').textContent = 'Membership Activated!';
    document.getElementById('verifyTitle').style.color = '#16a34a';
    document.getElementById('verifyMsg').innerHTML =
      'Your membership with <strong><?= htmlspecialchars($author['name']) ?></strong> is now <strong style="color:#16a34a">active</strong>! Welcome aboard 🌟';

    // Mark steps done
    [1,2,3].forEach(function(n) {
      var dot = document.getElementById('step'+n+'dot');
      dot.textContent = '✓';
      dot.style.background = 'var(--green-mid)';
      dot.style.color = '#fff';
    });

    // Stop pulse & spinner
    document.getElementById('verifyPulseBar').style.animation = 'none';
    document.getElementById('verifyPulseBar').style.width = '100%';
    document.getElementById('verifyPulseBar').style.background = '#22c55e';
    document.getElementById('spinIcon').style.animation = 'none';
    document.getElementById('pollStatus').textContent = '✓ Verified';

    // Show go-to-profile button
    document.getElementById('verifyFooter').innerHTML =
      '<a href="<?= SITE_URL ?>/author.php?id=<?= $author_id ?>" style="display:inline-flex;align-items:center;gap:8px;padding:13px 28px;border-radius:14px;background:linear-gradient(135deg,var(--green-mid),var(--green-light));color:#fff;font-weight:800;font-size:0.95rem;text-decoration:none;box-shadow:0 4px 16px rgba(45,90,45,.35);margin-top:8px">' +
      '<i class="fa-solid fa-star" style="color:#fbbf24"></i> View Your Membership →</a>';

    // Auto-redirect after 4s
    setTimeout(function(){
      window.location.href = '<?= SITE_URL ?>/author.php?id=<?= $author_id ?>';
    }, 4000);
  }

  function activationRejected() {
    clearInterval(_pollInterval);
    document.getElementById('verifyIcon').innerHTML = '❌';
    document.getElementById('verifyIcon').style.background = 'linear-gradient(135deg,#fee2e2,#fecaca)';
    document.getElementById('verifyTitle').textContent = 'Payment Not Approved';
    document.getElementById('verifyTitle').style.color = '#dc2626';
    document.getElementById('verifyMsg').textContent = 'Your payment was not approved. Please contact the author or try again.';
    document.getElementById('spinIcon').style.animation = 'none';
    clearInterval(_pollInterval);
  }

  // Start polling every 5 seconds
  _pollInterval = setInterval(pollStatus, 5000);
  // First check after 3s
  setTimeout(pollStatus, 3000);
  </script>

<?php elseif ($existing && $existing['status'] === 'active'): ?>
  <!-- ── ACTIVE MEMBER VIEW ──────────────────────────────── -->
  <div class="status-card status-active" style="margin-bottom:20px">
    <div style="width:60px;height:60px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);display:flex;align-items:center;justify-content:center;margin:0 auto 14px;font-size:1.4rem;box-shadow:0 4px 14px rgba(217,119,6,.4)">⭐</div>
    <div style="font-size:1.3rem;font-weight:800;color:#065f46;margin-bottom:6px">You're an Active Member!</div>
    <div style="font-size:0.88rem;color:#047857;margin-bottom:16px">Expires: <?= date('M j, Y', strtotime($existing['expires_at'])) ?></div>
    <button onclick="document.getElementById('cancelModal').style.display='flex'" style="display:inline-flex;align-items:center;gap:7px;background:#fff;color:#dc2626;border:1.5px solid #fca5a5;border-radius:10px;padding:9px 20px;font-size:0.85rem;font-weight:600;cursor:pointer">
      <i class="fa-solid fa-ban"></i> Cancel Membership
    </button>
  </div>
  <!-- Cancel modal -->
  <div id="cancelModal" class="modal-overlay">
    <div class="modal-box">
      <div style="font-size:2.5rem;margin-bottom:14px">🚫</div>
      <div style="font-size:1.2rem;font-weight:800;margin-bottom:8px">Cancel Membership?</div>
      <p style="font-size:0.88rem;color:#6b7280;line-height:1.65;margin-bottom:16px">Your access ends immediately. <strong style="color:#dc2626">No refund</strong> for remaining days.</p>
      <div style="display:flex;gap:10px">
        <button onclick="document.getElementById('cancelModal').style.display='none'" style="flex:1;padding:12px;border-radius:10px;border:1.5px solid #e5e7eb;background:#fff;font-weight:600;color:#6b7280;cursor:pointer;font-family:inherit">Keep It</button>
        <form method="POST" style="flex:2">
          <input type="hidden" name="action" value="cancel_membership">
          <button type="submit" style="width:100%;padding:12px;border-radius:10px;border:none;background:#dc2626;color:#fff;font-weight:700;cursor:pointer;font-family:inherit">Yes, Cancel</button>
        </form>
      </div>
    </div>
  </div>

<?php elseif ($existing && $existing['status'] === 'pending'): ?>
  <!-- ── PENDING VIEW ────────────────────────────────────── -->
  <div class="status-card status-pending">
    <div style="font-size:3rem;margin-bottom:12px">⏳</div>
    <div style="font-size:1.2rem;font-weight:800;color:#92400e;margin-bottom:8px">Payment Under Review</div>
    <div style="font-size:0.88rem;color:#b45309">Ref: <code style="background:rgba(0,0,0,.07);padding:2px 8px;border-radius:6px"><?= htmlspecialchars($existing['payment_ref']) ?></code></div>
    <div style="font-size:0.82rem;color:#b45309;margin-top:8px">The author will verify and activate your membership shortly.</div>
  </div>

<?php elseif ($step === 'pay' && isLoggedIn()): ?>
  <!-- ── STEP 2: PAYMENT PAGE ────────────────────────────── -->
  <?php if ($error): ?>
  <div style="background:#fef2f2;border:1.5px solid #fecaca;border-radius:12px;padding:14px 16px;margin-bottom:20px;color:#dc2626;font-size:0.88rem;font-weight:500;display:flex;gap:10px">
    <i class="fa-solid fa-circle-exclamation"></i><?= $error ?>
  </div>
  <?php endif; ?>

  <!-- Author + amount pill -->
  <div class="pay-header">
    <div class="pay-author-avatar">
      <?php if ($author['profile_image']): ?>
        <img src="<?= UPLOADS_URL . htmlspecialchars($author['profile_image']) ?>">
      <?php else: ?>
        <?= strtoupper(substr($author['name'], 0, 1)) ?>
      <?php endif; ?>
    </div>
    <div>
      <div style="font-weight:700;font-size:1rem"><?= htmlspecialchars($author['name']) ?></div>
      <div style="font-size:0.8rem;color:var(--ink-muted)"><?= htmlspecialchars($plan['title']) ?></div>
    </div>
    <div class="pay-amount-pill"><?= $price_fmt ?>/mo</div>
  </div>

  <h2 style="font-size:1.2rem;font-weight:800;margin:0 0 20px;color:var(--ink)">Choose Payment Method</h2>

  <?php
  $has_upi  = !empty($plan['upi_id']);
  $has_card = !empty($plan['razorpay_key_id']) && ($plan['accept_card'] ?? 0);
  $has_nb   = !empty($plan['razorpay_key_id']) && ($plan['accept_netbanking'] ?? 0);
  $has_bank = !empty($plan['bank_account']) && ($plan['accept_bank'] ?? 0);
  $first_method = $has_upi ? 'upi' : ($has_card ? 'card' : ($has_nb ? 'nb' : ($has_bank ? 'bank' : 'upi')));
  ?>

  <!-- Method Tabs -->
  <div class="meth-tabs" id="methTabs">
    <?php if ($has_upi): ?>
    <button type="button" class="meth-tab <?= $first_method==='upi'?'active':'' ?>" onclick="switchMethod('upi')">
      <div class="meth-tab-icon">📱</div>
      <div class="meth-tab-lbl">UPI</div>
    </button>
    <?php endif; ?>
    <?php if ($has_card): ?>
    <button type="button" class="meth-tab <?= $first_method==='card'?'active':'' ?>" onclick="switchMethod('card')">
      <div class="meth-tab-icon">💳</div>
      <div class="meth-tab-lbl">Card</div>
    </button>
    <?php endif; ?>
    <?php if ($has_nb): ?>
    <button type="button" class="meth-tab <?= $first_method==='nb'?'active':'' ?>" onclick="switchMethod('nb')">
      <div class="meth-tab-icon">🏦</div>
      <div class="meth-tab-lbl">Net Banking</div>
    </button>
    <?php endif; ?>
    <?php if ($has_bank): ?>
    <button type="button" class="meth-tab <?= $first_method==='bank'?'active':'' ?>" onclick="switchMethod('bank')">
      <div class="meth-tab-icon">🏛️</div>
      <div class="meth-tab-lbl">Bank Transfer</div>
    </button>
    <?php endif; ?>
  </div>

  <form id="payForm" method="POST">
    <input type="hidden" name="payment_method" id="finalMethod" value="">

    <!-- ── UPI Panel ─────────────────────────────────────── -->
    <?php if ($has_upi): ?>
    <div class="meth-panel <?= $first_method==='upi'?'active':'' ?>" id="panel-upi">
      <?php
        $upi_pa   = rawurlencode($plan['upi_id']);
        $upi_pn   = rawurlencode($author['name'] ?? 'Author');
        $upi_am   = number_format((float)$plan['price'], 2, '.', '');
        $upi_tn   = rawurlencode('Membership - ' . ($plan['title'] ?? 'Plan'));
        $upi_link = "upi://pay?pa={$upi_pa}&pn={$upi_pn}&am={$upi_am}&cu=INR&tn={$upi_tn}";
        $auto_qr_url   = 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&margin=14&ecc=M&data=' . rawurlencode($upi_link);
        $has_custom_qr = !empty($plan['upi_qr_image']);
        $qr_mode       = $plan['qr_mode'] ?? 'auto';
        $show_custom   = ($qr_mode === 'custom' && $has_custom_qr);
      ?>

      <!-- ── QR Block ── -->
      <div style="background:linear-gradient(135deg,#f0fdf4,#dcfce7);border:2px solid #86efac;border-radius:22px;padding:28px 24px;margin-bottom:20px;text-align:center">

        <!-- Amount locked badge -->
        <div style="display:inline-flex;align-items:center;gap:8px;background:linear-gradient(135deg,#1e3a1e,#2d5a2d);color:#fff;padding:7px 20px;border-radius:100px;font-size:0.88rem;font-weight:800;margin-bottom:20px;box-shadow:0 4px 12px rgba(30,58,30,.35)">
          <i class="fa-solid fa-lock" style="font-size:0.75rem;opacity:.8"></i>
          <?= $show_custom ? 'Pay exact amount:' : 'Amount locked:' ?> <?= $price_fmt ?>/month
        </div>

        <?php if ($show_custom): ?>
        <!-- Admin chose Custom QR -->
        <div style="position:relative;display:inline-block">
          <div style="background:#fff;border-radius:18px;padding:14px;border:2px solid #86efac;box-shadow:0 8px 28px rgba(0,0,0,.12);display:inline-block">
            <img src="<?= SITE_URL ?>/uploads/qr/<?= htmlspecialchars($plan['upi_qr_image']) ?>"
                 style="display:block;width:230px;height:230px;object-fit:contain;border-radius:10px"
                 alt="UPI QR Code">
          </div>
          <div style="position:absolute;bottom:-14px;left:50%;transform:translateX(-50%);background:#16a34a;color:#fff;font-size:0.72rem;font-weight:700;padding:5px 18px;border-radius:100px;white-space:nowrap;box-shadow:0 3px 10px rgba(22,163,74,.4)">
            📷 Scan to pay <?= $price_fmt ?>
          </div>
        </div>
        <div style="margin-top:26px;display:inline-flex;align-items:center;gap:6px;background:rgba(217,119,6,.12);border-radius:100px;padding:7px 16px">
          <i class="fa-solid fa-triangle-exclamation" style="color:#d97706;font-size:0.78rem"></i>
          <span style="font-size:0.78rem;color:#92400e;font-weight:700">Enter <strong><?= $price_fmt ?></strong> manually — amount is not pre-filled</span>
        </div>

        <?php else: ?>
        <!-- Auto-generated deep-link QR (amount locked) -->
        <div style="position:relative;display:inline-block">
          <div id="qrLoader" style="width:260px;height:260px;background:#fff;border-radius:18px;border:2px solid #86efac;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;box-shadow:0 8px 28px rgba(0,0,0,0.1)">
            <i class="fa-solid fa-spinner fa-spin" style="font-size:1.5rem;color:#86efac"></i>
            <span style="font-size:0.78rem;color:#6b7280">Generating QR...</span>
          </div>
          <img id="upiQrImg"
               src="<?= $auto_qr_url ?>"
               alt="UPI QR — ₹<?= number_format($plan['price'],0) ?> locked"
               style="display:none;width:260px;height:260px;object-fit:contain;background:#fff;border-radius:18px;border:2px solid #86efac;box-shadow:0 8px 28px rgba(0,0,0,0.1)"
               onload="document.getElementById('qrLoader').style.display='none';this.style.display='block'"
               onerror="document.getElementById('qrLoader').innerHTML='<span style=\'font-size:0.8rem;color:#dc2626;padding:16px;text-align:center;display:block\'>⚠ QR unavailable.<br>Use UPI ID below.</span>'">
          <div style="position:absolute;bottom:-14px;left:50%;transform:translateX(-50%);background:#16a34a;color:#fff;font-size:0.72rem;font-weight:700;padding:5px 18px;border-radius:100px;white-space:nowrap;box-shadow:0 3px 10px rgba(22,163,74,.4)">
            📷 Scan to pay <?= $price_fmt ?>
          </div>
        </div>
        <div style="margin-top:26px;display:inline-flex;align-items:center;gap:6px;background:rgba(22,101,52,.1);border-radius:100px;padding:7px 18px">
          <i class="fa-solid fa-circle-check" style="color:#16a34a;font-size:0.8rem"></i>
          <span style="font-size:0.78rem;color:#166534;font-weight:700">Scan → Amount <?= $price_fmt ?> auto-fills → Cannot be changed</span>
        </div>
        <?php endif; ?>

        <!-- UPI app chips -->
        <div style="display:flex;justify-content:center;align-items:center;gap:8px;margin-top:16px;flex-wrap:wrap">
          <?php foreach (['📱 Google Pay','📲 PhonePe','💛 Paytm','🏛️ BHIM','📦 Amazon Pay'] as $app): ?>
          <span style="display:inline-flex;align-items:center;gap:5px;background:#fff;border:1px solid #bbf7d0;border-radius:100px;padding:4px 12px;font-size:0.73rem;font-weight:600;color:#166534"><?= $app ?></span>
          <?php endforeach; ?>
        </div>
      </div>

      <?php if ($has_custom_qr && !$show_custom): ?>
      <?php endif; ?>

      <!-- Divider -->
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:18px">
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
        <span style="font-size:0.74rem;color:var(--ink-muted);font-weight:700;white-space:nowrap;background:#f9fafb;padding:4px 10px;border-radius:100px;border:1px solid var(--border)">OR ENTER UPI ID MANUALLY</span>
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
      </div>

      <!-- UPI ID tap-to-copy -->
      <div class="upi-box">
        <div style="font-size:0.78rem;font-weight:700;color:#166534;text-transform:uppercase;letter-spacing:.07em;margin-bottom:8px">UPI ID — Tap to Copy</div>
        <div class="upi-id-display" id="upiIdEl" onclick="copyUPI()"><?= htmlspecialchars($plan['upi_id']) ?></div>
        <div id="upiCopyMsg" style="font-size:0.75rem;color:#166534;margin-top:8px;min-height:1em;font-weight:600"></div>
        <div style="margin-top:12px;background:rgba(22,101,52,.08);border-radius:10px;padding:9px 12px;font-size:0.78rem;color:#166534;display:flex;align-items:center;gap:7px">
          <i class="fa-solid fa-triangle-exclamation" style="color:#d97706"></i>
          <span>When entering manually, type exactly <strong><?= $price_fmt ?></strong> as the amount in your UPI app.</span>
        </div>
      </div>

      <!-- Instruction -->
      <div class="info-box" style="margin-top:16px">
        <div class="info-icon" style="background:#f0fdf4">💡</div>
        <div style="font-size:0.83rem;color:var(--ink);line-height:1.6">
          After paying, save the <strong>UTR / Reference Number</strong> shown in your UPI app's transaction history — you'll need it below.
        </div>
      </div>

      <!-- App selector -->
      <div style="font-size:0.85rem;font-weight:700;color:var(--ink);margin:18px 0 10px">Which app did you use?</div>
      <div class="app-grid">
        <?php foreach ([['google_pay','📱','Google Pay'],['phonepe','📲','PhonePe'],['paytm','💛','Paytm'],['bhim','🏛️','BHIM'],['amazon_pay','📦','Amazon Pay'],['other_upi','💳','Other UPI']] as [$v,$ico,$lbl]): ?>
        <label class="app-opt">
          <input type="radio" name="payment_method_upi" value="<?= $v ?>">
          <span class="app-lbl"><span class="app-icon"><?= $ico ?></span><?= $lbl ?></span>
        </label>
        <?php endforeach; ?>
      </div>

      <!-- UTR -->
      <div style="font-size:0.85rem;font-weight:700;color:var(--ink);margin-bottom:8px">UTR / Reference Number <span style="color:#dc2626">*</span></div>
      <input type="text" name="payment_ref_upi" class="utr-input" placeholder="e.g. 425617839012 or UTR123456789" id="utrUpi">
      <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:6px;display:flex;align-items:center;gap:5px">
        <i class="fa-solid fa-circle-info" style="color:var(--pistachio-dark)"></i>
        Transaction History → Transaction ID / UTR in your UPI app
      </div>
    </div>
    <?php endif; ?>

    <!-- ── Card Panel ─────────────────────────────────────── -->
    <?php if ($has_card): ?>
    <div class="meth-panel <?= $first_method==='card'?'active':'' ?>" id="panel-card">
      <div class="info-box" style="background:#eff6ff;border-color:#bfdbfe">
        <div class="info-icon" style="background:#dbeafe;color:#1d4ed8;font-size:1.1rem">💳</div>
        <div>
          <div style="font-weight:700;font-size:0.88rem;color:#1e40af;margin-bottom:3px">Secure Card Payment via Razorpay</div>
          <div style="font-size:0.8rem;color:#3b82f6">Visa · Mastercard · RuPay · Amex — all cards accepted</div>
        </div>
      </div>
      <div style="text-align:center;padding:20px 0">
        <button type="button" onclick="openRazorpay('card')" style="display:inline-flex;align-items:center;gap:10px;padding:15px 32px;border-radius:14px;border:none;background:linear-gradient(135deg,#1d4ed8,#2563eb);color:#fff;font-weight:700;font-size:1rem;cursor:pointer;font-family:inherit;box-shadow:0 4px 16px rgba(37,99,235,.4);transition:all .2s" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='none'">
          <i class="fa-solid fa-credit-card"></i> Pay <?= $price_fmt ?> with Card
        </button>
        <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:10px;display:flex;align-items:center;justify-content:center;gap:5px"><i class="fa-solid fa-lock" style="color:var(--pistachio-dark)"></i> 256-bit SSL encrypted • PCI DSS compliant</div>
      </div>
      <input type="text" name="payment_ref_card" class="utr-input" placeholder="Transaction ID (auto-filled after payment)" id="utrCard" style="background:#f3f4f6">
      <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:6px">Will be auto-filled when Razorpay confirms your payment</div>
    </div>
    <?php endif; ?>

    <!-- ── Net Banking Panel ─────────────────────────────── -->
    <?php if ($has_nb): ?>
    <div class="meth-panel <?= $first_method==='nb'?'active':'' ?>" id="panel-nb">
      <div class="info-box" style="background:#faf5ff;border-color:#d8b4fe">
        <div class="info-icon" style="background:#ede9fe;color:#7c3aed;font-size:1.1rem">🏦</div>
        <div>
          <div style="font-weight:700;font-size:0.88rem;color:#5b21b6;margin-bottom:3px">Net Banking via Razorpay</div>
          <div style="font-size:0.8rem;color:#7c3aed">SBI · HDFC · ICICI · Axis · 50+ banks supported</div>
        </div>
      </div>
      <div style="text-align:center;padding:20px 0">
        <button type="button" onclick="openRazorpay('netbanking')" style="display:inline-flex;align-items:center;gap:10px;padding:15px 32px;border-radius:14px;border:none;background:linear-gradient(135deg,#5b21b6,#7c3aed);color:#fff;font-weight:700;font-size:1rem;cursor:pointer;font-family:inherit;box-shadow:0 4px 16px rgba(124,58,237,.4);transition:all .2s" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='none'">
          <i class="fa-solid fa-building-columns"></i> Pay <?= $price_fmt ?> via Net Banking
        </button>
        <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:10px;display:flex;align-items:center;justify-content:center;gap:5px"><i class="fa-solid fa-lock" style="color:var(--pistachio-dark)"></i> 256-bit SSL encrypted</div>
      </div>
      <input type="text" name="payment_ref_nb" class="utr-input" placeholder="Transaction ID (auto-filled after payment)" id="utrNb" style="background:#f3f4f6">
    </div>
    <?php endif; ?>

    <!-- ── Bank Transfer Panel ──────────────────────────── -->
    <?php if ($has_bank): ?>
    <div class="meth-panel <?= $first_method==='bank'?'active':'' ?>" id="panel-bank">
      <div style="background:#f0fdf4;border:2px solid #86efac;border-radius:16px;padding:20px;margin-bottom:16px">
        <div style="font-size:0.78rem;font-weight:700;color:#166534;text-transform:uppercase;letter-spacing:.07em;margin-bottom:14px">Bank Account Details</div>
        <?php foreach ([
          ['Account Holder', $plan['bank_holder'] ?? ''],
          ['Account Number', $plan['bank_account'] ?? ''],
          ['IFSC Code',      $plan['bank_ifsc'] ?? ''],
          ['Bank Name',      $plan['bank_name'] ?? ''],
        ] as [$lbl, $val]): if (!$val) continue; ?>
        <div style="display:flex;justify-content:space-between;align-items:center;padding:9px 0;border-bottom:1px solid #bbf7d0;font-size:0.88rem">
          <span style="color:#166534;font-weight:600"><?= $lbl ?></span>
          <span style="font-family:monospace;font-weight:700;color:#14532d;cursor:pointer" onclick="copyText(this)" title="Click to copy"><?= htmlspecialchars($val) ?></span>
        </div>
        <?php endforeach; ?>
        <div style="font-size:0.75rem;color:#166534;margin-top:10px;display:flex;gap:5px"><i class="fa-solid fa-circle-info"></i> Click any value to copy</div>
      </div>
      <div class="info-box">
        <div class="info-icon" style="background:#f0fdf4">💡</div>
        <div style="font-size:0.83rem;color:var(--ink);line-height:1.6">Transfer <strong><?= $price_fmt ?></strong> via NEFT / IMPS / RTGS. Use your name as payment reference. Note the <strong>UTR number</strong> after transfer.</div>
      </div>
      <div style="font-size:0.85rem;font-weight:700;color:var(--ink);margin-bottom:8px">UTR Number <span style="color:#dc2626">*</span></div>
      <input type="text" name="payment_ref_bank" class="utr-input" placeholder="e.g. SBIN0123456789" id="utrBank">
    </div>
    <?php endif; ?>

    <!-- Submit -->
    <button type="button" onclick="prepareAndConfirm()" class="submit-btn">
      <i class="fa-solid fa-paper-plane"></i> Submit Payment for Approval
    </button>
    <div style="text-align:center;font-size:0.75rem;color:var(--ink-muted);margin-top:12px;display:flex;align-items:center;justify-content:center;gap:5px">
      <i class="fa-solid fa-lock" style="color:var(--pistachio-dark)"></i> Your payment info is secure and only shared with the author
    </div>
  </form>

  <!-- Confirm Modal -->
  <div id="confirmModal" class="modal-overlay">
    <div class="modal-box">
      <div style="width:60px;height:60px;border-radius:50%;background:#fef3c7;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;font-size:1.8rem">⚠️</div>
      <div style="font-size:1.15rem;font-weight:800;margin-bottom:10px">Confirm Payment Submission</div>
      <div style="background:#fef9ec;border:1px solid #fde68a;border-radius:12px;padding:14px;text-align:left;margin-bottom:20px">
        <div style="display:flex;gap:8px;margin-bottom:8px;font-size:0.85rem;color:#92400e;font-weight:600"><span>🚫</span> Payments are <u>non-refundable</u>.</div>
        <div style="display:flex;gap:8px;font-size:0.85rem;color:#92400e"><span>✅</span> Membership activates after the author verifies payment.</div>
      </div>
      <div style="display:flex;gap:10px">
        <button onclick="document.getElementById('confirmModal').style.display='none'" style="flex:1;padding:12px;border-radius:10px;border:1.5px solid #e5e7eb;background:#fff;font-weight:600;color:#6b7280;cursor:pointer;font-family:inherit">Cancel</button>
        <button onclick="document.getElementById('confirmModal').style.display='none';document.getElementById('payForm').submit()" style="flex:2;padding:12px;border-radius:10px;border:none;background:linear-gradient(135deg,var(--green-mid),var(--green-light));color:#fff;font-weight:700;cursor:pointer;font-family:inherit">I Understand — Submit</button>
      </div>
    </div>
  </div>

  <script>
  var _activeMethod = '<?= $first_method ?>';

  function switchMethod(m) {
    _activeMethod = m;
    document.querySelectorAll('.meth-tab').forEach(function(t){ t.classList.remove('active'); });
    document.querySelectorAll('.meth-panel').forEach(function(p){ p.classList.remove('active'); });
    var panel = document.getElementById('panel-' + m);
    var tab   = document.querySelector('[onclick="switchMethod(\''+m+'\')"]');
    if (panel) panel.classList.add('active');
    if (tab)   tab.classList.add('active');
  }

  function prepareAndConfirm() {
    var ref = '', method = '';
    if (_activeMethod === 'upi') {
      ref    = document.getElementById('utrUpi')?.value.trim();
      method = document.querySelector('[name="payment_method_upi"]:checked')?.value || '';
      if (!method) { alert('Please select the UPI app you used.'); return; }
    } else if (_activeMethod === 'card') {
      ref = document.getElementById('utrCard')?.value.trim();
      method = 'razorpay_card';
    } else if (_activeMethod === 'nb') {
      ref = document.getElementById('utrNb')?.value.trim();
      method = 'razorpay_netbanking';
    } else if (_activeMethod === 'bank') {
      ref = document.getElementById('utrBank')?.value.trim();
      method = 'bank_transfer';
    }
    if (!ref) { alert('Please enter your payment reference / UTR number.'); return; }
    document.getElementById('finalMethod').value = method;
    document.querySelector('[name="payment_ref"]') && (document.querySelector('[name="payment_ref"]').value = ref);
    // Add hidden field for ref
    var ri = document.createElement('input');
    ri.type='hidden'; ri.name='payment_ref'; ri.value=ref;
    document.getElementById('payForm').appendChild(ri);
    document.getElementById('confirmModal').style.display = 'flex';
  }

  function copyUPI() {
    var text = document.getElementById('upiIdEl').textContent.trim();
    var msg  = document.getElementById('upiCopyMsg');
    navigator.clipboard.writeText(text).then(function(){
      msg.textContent = '✓ Copied to clipboard!';
      document.getElementById('upiIdEl').style.background = '#dcfce7';
      setTimeout(function(){ msg.textContent=''; document.getElementById('upiIdEl').style.background='#fff'; }, 2500);
    }).catch(function(){
      var ta = document.createElement('textarea');
      ta.value=text; document.body.appendChild(ta); ta.select();
      document.execCommand('copy'); document.body.removeChild(ta);
      msg.textContent='✓ Copied!';
      setTimeout(function(){ msg.textContent=''; }, 2000);
    });
  }

  function copyText(el) {
    var text = el.textContent.trim();
    navigator.clipboard.writeText(text).then(function(){
      var orig = el.textContent;
      el.textContent = '✓ Copied!'; el.style.color='#16a34a';
      setTimeout(function(){ el.textContent=orig; el.style.color=''; }, 2000);
    }).catch(function(){});
  }

  function openRazorpay(method) {
    // Razorpay integration placeholder
    alert('Razorpay integration: configure your key in the admin membership settings.');
  }

  // Close modal on backdrop
  document.getElementById('confirmModal').addEventListener('click', function(e){ if(e.target===this) this.style.display='none'; });
  </script>

<?php elseif (!isLoggedIn()): ?>
  <!-- ── LOGIN REQUIRED ─────────────────────────────────── -->
  <div style="text-align:center;background:#fff;border:1px solid var(--border);border-radius:20px;padding:48px 32px">
    <div style="font-size:2.5rem;margin-bottom:14px">🔐</div>
    <div style="font-size:1.2rem;font-weight:700;margin-bottom:8px">Login Required</div>
    <p style="color:var(--ink-muted);margin-bottom:24px">Please log in to subscribe to this membership.</p>
    <a href="<?= SITE_URL ?>/login.php?redirect=<?= urlencode('membership-checkout.php?author='.$author_id) ?>" class="btn btn-primary">Login to Continue →</a>
  </div>

<?php else: ?>
  <!-- ── STEP 1: PLAN CARD ───────────────────────────────── -->
  <div class="pc">
    <div class="pc-head">
      <div class="pc-badge"><i class="fa-solid fa-star" style="font-size:0.65rem;color:#f6c90e"></i> Membership Plan</div>
      <div class="pc-title"><?= htmlspecialchars($plan['title']) ?></div>
      <div class="pc-price"><?= $price_fmt ?></div>
      <div class="pc-per">per month</div>
      <?php if ($plan['description']): ?>
      <p class="pc-desc"><?= htmlspecialchars($plan['description']) ?></p>
      <?php endif; ?>
    </div>
    <hr class="pc-divider">
    <?php if ($benefits_list): ?>
    <div class="pc-benefits">
      <div class="pc-benefits-label">What you get</div>
      <?php foreach ($benefits_list as $b): ?>
      <div class="pc-benefit"><div class="pc-check"><i class="fa-solid fa-check" style="font-size:0.55rem"></i></div><?= htmlspecialchars($b) ?></div>
      <?php endforeach; ?>
    </div>
    <hr class="pc-divider">
    <?php endif; ?>
    <div class="pc-footer">
      <div class="pc-note"><i class="fa-solid fa-lock" style="color:rgba(255,255,255,.5)"></i> Renews monthly · Cancel anytime by contacting the author</div>
      <a href="membership-checkout.php?author=<?= $author_id ?>&step=pay" class="pc-join-btn" style="text-decoration:none;display:flex">
        <i class="fa-solid fa-star" style="color:#d97706"></i>
        Join for <?= $price_fmt ?>/month
        <i class="fa-solid fa-arrow-right" style="font-size:0.85rem;opacity:.6;margin-left:auto"></i>
      </a>
    </div>
  </div>

  <!-- Author info below -->
  <div style="display:flex;align-items:center;gap:12px;margin-top:20px;padding:16px 20px;background:#fff;border:1px solid var(--border);border-radius:16px">
    <div style="width:44px;height:44px;border-radius:50%;overflow:hidden;background:var(--pistachio-light);display:flex;align-items:center;justify-content:center;font-size:1.2rem;font-weight:700;color:var(--pistachio-dark);flex-shrink:0">
      <?php if ($author['profile_image']): ?><img src="<?= UPLOADS_URL . htmlspecialchars($author['profile_image']) ?>" style="width:100%;height:100%;object-fit:cover"><?php else: ?><?= strtoupper(substr($author['name'],0,1)) ?><?php endif; ?>
    </div>
    <div>
      <div style="font-weight:700;font-size:0.92rem"><?= htmlspecialchars($author['name']) ?></div>
      <div style="font-size:0.78rem;color:var(--ink-muted)"><?= htmlspecialchars(substr($author['bio'] ?? 'Content Creator', 0, 70)) ?></div>
    </div>
  </div>
<?php endif; ?>

</div>
<?php require_once 'includes/footer.php'; ?>