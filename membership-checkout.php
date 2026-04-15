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
if (!$conn->query("SELECT 1 FROM _migrations WHERE name='drop_uniq_sub_membership'")->num_rows) {
    $conn->query("ALTER TABLE membership_subscriptions DROP INDEX uniq_sub");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('drop_uniq_sub_membership')");
}
$conn->query("ALTER TABLE membership_subscriptions ADD COLUMN IF NOT EXISTS approve_token VARCHAR(64) DEFAULT NULL");
$conn->query("ALTER TABLE user_notifications ADD COLUMN IF NOT EXISTS link VARCHAR(500) DEFAULT NULL");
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

$author_id = (int)($_GET['author'] ?? 0);
if (!$author_id) { header('Location: ' . SITE_URL . '/blog.php'); exit; }

$author = $conn->query("SELECT * FROM users WHERE id=$author_id AND is_blocked=0")->fetch_assoc();
$plan   = $conn->query("SELECT * FROM membership_plans WHERE author_id=$author_id AND is_active=1")->fetch_assoc();
if (!$author || !$plan) { header('Location: ' . SITE_URL . '/author.php?id=' . $author_id); exit; }

$step = $_GET['step'] ?? 'plan';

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
        $member_name     = $conn->real_escape_string($_SESSION['name'] ?? 'A member');
        $author_name_esc = $conn->real_escape_string($author['name'] ?? 'Author');
        $conn->query("INSERT INTO user_notifications (user_id,type,title,message,is_read,created_at)
            VALUES ($author_id,'membership_cancelled','🚫 Membership Cancelled',
            '{$member_name} has cancelled their membership.',0,NOW())");
        require_once __DIR__ . '/includes/notify.php';
        notifyAdmins($conn, 'membership_cancelled',
            '🚫 Membership Cancelled',
            $member_name . ' cancelled their membership with ' . $author_name_esc,
            SITE_URL . '/admin/membership_admin.php?tab=members',
            $author_id // exclude author — already notified directly
        );
        header('Location: ' . SITE_URL . '/author.php?id=' . $author_id); exit;
    } else {
        $payment_ref    = $conn->real_escape_string(trim($_POST['payment_ref'] ?? ''));
        $payment_method = $conn->real_escape_string(trim($_POST['payment_method'] ?? ''));
        if (!$payment_ref) {
    $error = 'Please enter your UTR / Reference number.';
    $step  = 'pay';
} elseif (!preg_match('/^[A-Za-z0-9]{12,22}$/', $payment_ref)) {
    $error = 'Invalid UTR — must be 12 to 22 alphanumeric characters (letters and numbers only, no spaces or symbols).';
    $step  = 'pay';
} elseif (!$payment_method) {
    $error = 'Please select your payment method.';
    $step  = 'pay';
}
        else {
            $amount  = (float)$plan['price'];
            $plan_id = (int)$plan['id'];

            // ── Card & Net Banking via Razorpay → INSTANT auto-activation ──
            $is_razorpay = in_array($payment_method, ['razorpay_card', 'razorpay_netbanking']);

            $approve_token = bin2hex(random_bytes(24));
            $token_esc     = $conn->real_escape_string($approve_token);

            if ($is_razorpay) {
                // Cancel any existing pending row
                $conn->query("UPDATE membership_subscriptions SET status='cancelled'
                    WHERE author_id=$author_id AND subscriber_id=$uid AND status='pending'");

                // Insert as immediately ACTIVE — no author approval needed
                $conn->query("INSERT INTO membership_subscriptions
                    (author_id, subscriber_id, plan_id, status, amount_paid, payment_ref, payment_method, approve_token, started_at, expires_at, created_at)
                    VALUES ($author_id, $uid, $plan_id, 'active', $amount, '$payment_ref', '$payment_method', '$token_esc', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), NOW())");

                $sub_name   = $conn->real_escape_string($_SESSION['name'] ?? 'Someone');
                $amount_fmt = '₹' . number_format($amount, 0);
                $method_lbl = $payment_method === 'razorpay_card' ? 'Card (Razorpay)' : 'Net Banking (Razorpay)';
                $method_esc = $conn->real_escape_string($method_lbl);
                $ref_short  = $conn->real_escape_string(substr(trim($_POST['payment_ref'] ?? ''), 0, 20));

                // Notify author (info only — already active)
                $conn->query("INSERT INTO user_notifications (user_id,type,title,message,is_read,created_at)
                    VALUES ($author_id,'membership_activated','✅ New Member — $sub_name',
                    '{$sub_name} paid {$amount_fmt} via {$method_esc} (Ref: {$ref_short}). Payment verified by Razorpay — membership auto-activated.',
                    0,NOW())");

                // Notify admins
                require_once __DIR__ . '/includes/notify.php';
                notifyAdmins($conn, 'membership_activated',
                    '✅ Razorpay Payment — Auto-Activated',
                    $sub_name . ' paid ' . $amount_fmt . ' via ' . $method_lbl . ' to ' . $conn->real_escape_string($author['name'] ?? 'Author') . ' (auto-activated)',
                    SITE_URL . '/admin/membership_admin.php?tab=members',
                    $author_id // exclude author — already notified directly
                );

                $success  = 'activated';
                $existing = $conn->query("SELECT * FROM membership_subscriptions WHERE author_id=$author_id AND subscriber_id=$uid ORDER BY id DESC LIMIT 1")->fetch_assoc();
                $step     = 'razorpay_activated'; // ← dedicated instant-success screen

            } else {
                // ── UPI / Bank Transfer: pending approval flow (unchanged) ──
                $existing_pending = $conn->query("SELECT id FROM membership_subscriptions
                    WHERE author_id=$author_id AND subscriber_id=$uid AND status='pending' LIMIT 1")->fetch_assoc();

                if ($existing_pending) {
                    $conn->query("UPDATE membership_subscriptions
                        SET payment_ref='$payment_ref', payment_method='$payment_method',
                            amount_paid=$amount, approve_token='$token_esc', created_at=NOW()
                        WHERE id={$existing_pending['id']}");
                } else {
                    $conn->query("INSERT INTO membership_subscriptions
                        (author_id, subscriber_id, plan_id, status, amount_paid, payment_ref, payment_method, approve_token, created_at)
                        VALUES ($author_id, $uid, $plan_id, 'pending', $amount, '$payment_ref', '$payment_method', '$token_esc', NOW())");
                }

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

                require_once __DIR__ . '/includes/notify.php';
                notifyAdmins($conn, 'new_payment',
                    '💰 New Membership Payment',
                    $sub_name . ' paid ' . $amount_fmt . ' to ' . $conn->real_escape_string($author['name'] ?? 'Author'),
                    SITE_URL . '/admin/membership_admin.php?tab=members',
                    $author_id // exclude author — already notified directly
                );

                $success  = 'submitted';
                $existing = $conn->query("SELECT * FROM membership_subscriptions WHERE author_id=$author_id AND subscriber_id=$uid")->fetch_assoc();
                $step     = 'done';
            }
        }
    }
}

$benefits_list = array_filter(array_map('trim', explode("\n", $plan['benefits'] ?? '')));
$price_fmt     = '₹' . number_format($plan['price'], 0);
$page_title    = 'Join ' . $author['name'] . "'s Membership";

$rzp_key    = htmlspecialchars($plan['razorpay_key_id'] ?? '', ENT_QUOTES);
$rzp_amount = (int)(floatval($plan['price']) * 100);
$rzp_name   = htmlspecialchars($author['name'] ?? '', ENT_QUOTES);
$rzp_desc   = htmlspecialchars($plan['title'] ?? '', ENT_QUOTES);
$rzp_user   = htmlspecialchars($_SESSION['name'] ?? '', ENT_QUOTES);
$rzp_email  = htmlspecialchars($_SESSION['email'] ?? '', ENT_QUOTES);

$extra_head = '<style>
:root { --green-deep:#1e3a1e; --green-mid:#2d5a2d; --green-light:#4a8c4a; --gold:#d97706; --gold-light:#fef3c7; }
.mc-wrap { max-width:520px; margin:0 auto; padding:32px 20px 80px; }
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
.pay-header { display:flex;align-items:center;gap:14px;margin-bottom:28px;padding-bottom:20px;border-bottom:1px solid var(--border) }
.pay-author-avatar { width:52px;height:52px;border-radius:50%;overflow:hidden;background:var(--pistachio-light);display:flex;align-items:center;justify-content:center;font-size:1.3rem;font-weight:700;color:var(--pistachio-dark);flex-shrink:0 }
.pay-author-avatar img { width:100%;height:100%;object-fit:cover }
.pay-amount-pill { margin-left:auto;background:var(--green-deep);color:#fff;border-radius:100px;padding:7px 18px;font-weight:800;font-size:1rem;white-space:nowrap }
.meth-tabs { display:flex;gap:8px;margin-bottom:24px;flex-wrap:wrap }
.meth-tab { flex:1;min-width:80px;padding:10px 8px;border-radius:12px;border:2px solid var(--border);background:#fff;cursor:pointer;text-align:center;transition:all .15s;font-family:inherit }
.meth-tab-icon { font-size:1.4rem;margin-bottom:4px }
.meth-tab-lbl  { font-size:0.72rem;font-weight:600;color:var(--ink-muted) }
.meth-tab.active { border-color:var(--pistachio-dark);background:#f0fdf4 }
.meth-tab.active .meth-tab-lbl { color:var(--pistachio-dark) }
.upi-box { background:linear-gradient(135deg,#f0fdf4,#dcfce7);border:2px solid #86efac;border-radius:18px;padding:24px;text-align:center;margin-bottom:16px }
.upi-id-display { font-size:1.25rem;font-weight:800;color:#14532d;background:#fff;padding:12px 20px;border-radius:12px;border:2px dashed #22c55e;cursor:pointer;display:inline-block;transition:all .15s;letter-spacing:.01em;word-break:break-all }
.upi-id-display:hover { background:#f0fdf4;transform:scale(1.01) }
.upi-apps { display:flex;justify-content:center;gap:6px;flex-wrap:wrap;margin-top:12px }
.upi-app-chip { display:inline-flex;align-items:center;gap:5px;background:#fff;border:1px solid #bbf7d0;border-radius:100px;padding:4px 12px;font-size:0.75rem;font-weight:600;color:#166534 }
.meth-panel { display:none }
.meth-panel.active { display:block }
.info-box { background:#f8fafc;border:1px solid #e5e7eb;border-radius:14px;padding:16px;margin-bottom:16px;display:flex;gap:12px;align-items:flex-start }
.info-icon { width:36px;height:36px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:1rem;flex-shrink:0 }
.app-grid { display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:20px }
.app-opt input { display:none }
.app-lbl { display:flex;flex-direction:column;align-items:center;gap:8px;padding:14px 8px;border:2px solid var(--border);border-radius:12px;cursor:pointer;font-size:0.78rem;font-weight:600;color:var(--ink-muted);transition:all .15s;text-align:center }
.app-lbl .app-icon { font-size:1.5rem;width:36px;height:36px;display:flex;align-items:center;justify-content:center }
.app-lbl .app-icon img { width:100%;height:100%;object-fit:contain }
.app-opt input:checked + .app-lbl { border-color:var(--pistachio-dark);background:#f0fdf4;color:var(--pistachio-dark) }
.app-lbl:hover { border-color:var(--pistachio-dark) }
.utr-input { width:100%;padding:14px 16px;border:2px solid var(--border);border-radius:12px;font-size:1rem;font-family:monospace;outline:none;transition:border-color .15s;background:#fafafa }
.utr-input:focus { border-color:var(--pistachio-dark);background:#fff }
.submit-btn { width:100%;padding:16px;border-radius:14px;border:none;background:linear-gradient(135deg,var(--green-mid),var(--green-light));color:#fff;font-weight:800;font-size:1rem;cursor:pointer;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:10px;transition:all .2s;box-shadow:0 4px 16px rgba(45,90,45,.35);margin-top:20px }
.submit-btn:hover { transform:translateY(-2px);box-shadow:0 8px 24px rgba(45,90,45,.45) }

/* ── Instant payment button (card / net banking) ── */
.rzp-pay-btn { width:100%;padding:18px;border-radius:16px;border:none;color:#fff;font-weight:800;font-size:1.05rem;cursor:pointer;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:12px;transition:all .22s;letter-spacing:.01em }
.rzp-pay-btn:hover { transform:translateY(-3px) }
.rzp-pay-btn:active { transform:translateY(0) }

/* ── Instant-activation badge ── */
.instant-badge { display:inline-flex;align-items:center;gap:6px;background:linear-gradient(135deg,#d1fae5,#a7f3d0);color:#065f46;font-size:0.72rem;font-weight:800;padding:5px 14px;border-radius:100px;border:1.5px solid #6ee7b7;letter-spacing:.04em;text-transform:uppercase }

/* ── Processing overlay ── */
#rzpProcessing { display:none;position:fixed;inset:0;background:rgba(0,0,0,.65);z-index:99999;align-items:center;justify-content:center;backdrop-filter:blur(4px) }
.rzp-proc-card { background:#fff;border-radius:24px;padding:44px 36px;max-width:380px;width:90%;text-align:center;animation:modalIn .25s ease }
.rzp-proc-spinner { width:72px;height:72px;border-radius:50%;border:5px solid #e8f5e9;border-top-color:#22c55e;animation:spin 0.9s linear infinite;margin:0 auto 22px }

/* ── Razorpay success state ── */
.rzp-success-screen { text-align:center;padding:16px 0 }
.rzp-success-icon { width:96px;height:96px;border-radius:50%;background:linear-gradient(135deg,#d1fae5,#a7f3d0);display:flex;align-items:center;justify-content:center;margin:0 auto 20px;font-size:2.6rem;box-shadow:0 12px 32px rgba(52,199,89,.3);animation:popIn .4s cubic-bezier(.34,1.56,.64,1) }
/* ── Instant activation badge ───────────────────── */
.instant-badge { display:inline-flex;align-items:center;gap:6px;background:linear-gradient(135deg,#d1fae5,#a7f3d0);color:#065f46;font-size:0.75rem;font-weight:700;padding:5px 14px;border-radius:100px;border:1px solid #6ee7b7 }
[data-theme="dark"] .instant-badge { background:linear-gradient(135deg,#0d2818,#132d20) !important;color:#6ee7a0 !important;border-color:#2a6b3a !important }
@keyframes popIn { from{opacity:0;transform:scale(.5)} to{opacity:1;transform:scale(1)} }

.status-card { border-radius:20px;padding:32px;text-align:center }
.status-pending { background:#fef3c7;border:2px solid #fde68a }
.status-active  { background:#d1fae5;border:2px solid #6ee7b7 }
.modal-overlay { display:none;position:fixed;inset:0;background:rgba(0,0,0,0.55);z-index:99999;align-items:center;justify-content:center;padding:20px;backdrop-filter:blur(3px) }
.modal-box { background:#fff;border-radius:22px;padding:36px 28px;max-width:420px;width:100%;box-shadow:0 30px 80px rgba(0,0,0,0.25);text-align:center;animation:modalIn .2s ease }
@keyframes modalIn { from{opacity:0;transform:translateY(20px) scale(.95)} to{opacity:1;transform:none} }
@keyframes spin { from{transform:rotate(0deg)} to{transform:rotate(360deg)} }
@keyframes pulseWidth { 0%{width:5%} 50%{width:80%} 100%{width:5%} }

/* ── Dark Mode ── */
[data-theme="dark"] .mc-wrap { color:var(--ink); }
[data-theme="dark"] .meth-tab { background:#181c26!important;border-color:var(--border)!important; }
[data-theme="dark"] .meth-tab.active { border-color:var(--pistachio-dark)!important;background:#1a2e1a!important; }
[data-theme="dark"] .meth-tab.active .meth-tab-lbl { color:var(--pistachio-dark)!important; }
[data-theme="dark"] .upi-box { background:linear-gradient(135deg,#0d2010,#102518)!important;border-color:#2a6b3a!important; }
[data-theme="dark"] .upi-id-display { background:#181c26!important;color:#6ee7a0!important;border-color:#2a6b3a!important; }
[data-theme="dark"] .upi-id-display:hover { background:#1a2e1a!important; }
[data-theme="dark"] .upi-app-chip { background:#181c26!important;border-color:#2a6b3a!important;color:#6ee7a0!important; }
[data-theme="dark"] .qr-img { background:#181c26!important;border-color:#2a6b3a!important; }
[data-theme="dark"] .info-box { background:#181c26!important;border-color:var(--border)!important;color:var(--ink)!important; }
[data-theme="dark"] .info-icon { background:#1a2e1a!important; }
[data-theme="dark"] .app-lbl { background:#181c26!important;border-color:var(--border)!important;color:var(--ink-muted)!important; }
[data-theme="dark"] .app-opt input:checked + .app-lbl { border-color:var(--pistachio-dark)!important;background:#1a2e1a!important;color:var(--pistachio-dark)!important; }
[data-theme="dark"] .utr-input { background:#181c26!important;border-color:var(--border)!important;color:var(--ink)!important; }
[data-theme="dark"] .utr-input:focus { border-color:var(--pistachio-dark)!important;background:#0f1117!important; }
[data-theme="dark"] .utr-input::placeholder { color:var(--ink-faint)!important; }
[data-theme="dark"] .status-pending { background:#2a2008!important;border-color:#6b5a1f!important; }
[data-theme="dark"] .status-active  { background:#0d2818!important;border-color:#2a6b3a!important; }
[data-theme="dark"] .modal-box { background:#181c26!important;color:var(--ink)!important; }
[data-theme="dark"] .rzp-proc-card { background:#181c26!important;color:var(--ink)!important; }
[data-theme="dark"] .rzp-proc-spinner { border-color:#2a6b3a;border-top-color:#22c55e; }
[data-theme="dark"] .instant-badge { background:linear-gradient(135deg,#0d2818,#102820)!important;color:#6ee7a0!important;border-color:#2a6b3a!important; }
[data-theme="dark"] .dm-bg-white  { background:#181c26!important; }
[data-theme="dark"] .dm-bg-green  { background:linear-gradient(135deg,#0d2010,#102518)!important;border-color:#2a6b3a!important; }
[data-theme="dark"] .dm-green-text { color:#6ee7a0!important; }
[data-theme="dark"] .dm-amber-text { color:#fbbf24!important; }
[data-theme="dark"] .dm-border-green { border-color:#2a6b3a!important; }
[data-theme="dark"] .dm-chip { background:#181c26!important;border-color:#2a6b3a!important;color:#6ee7a0!important; }
[data-theme="dark"] .dm-divider-lbl { background:#181c26!important;border-color:var(--border)!important;color:var(--ink-muted)!important; }
[data-theme="dark"] .dm-summary-row { border-bottom-color:var(--border)!important; }
[data-theme="dark"] .dm-code { background:var(--cream)!important;color:var(--ink)!important; }
[data-theme="dark"] .dm-next-steps { background:#0d2010!important;border-color:#2a6b3a!important; }
[data-theme="dark"] .dm-modal-warn { background:#2a2008!important;border-color:#6b5a1f!important; }
[data-theme="dark"] .dm-modal-cancel { background:var(--cream)!important;border-color:var(--border)!important;color:var(--ink-muted)!important; }
[data-theme="dark"] .dm-author-name { color:var(--ink)!important; }
[data-theme="dark"] .dm-author-bio  { color:var(--ink-muted)!important; }
[data-theme="dark"] .dm-blue-text  { color:#60a5fa!important; }
[data-theme="dark"] .dm-blue-text-light { color:#93c5fd!important; }
[data-theme="dark"] .dm-purple-text { color:#a78bfa!important; }
[data-theme="dark"] .dm-purple-text-light { color:#c4b5fd!important; }
[data-theme="dark"] .dm-card-info-blue { background:#0d1628!important;border-color:#1e3a60!important; }
[data-theme="dark"] .dm-card-info-blue .info-icon { background:#132d5a!important; }
[data-theme="dark"] .dm-card-info-purple { background:#1a0d28!important;border-color:#3b1e60!important; }
[data-theme="dark"] .dm-card-info-purple .info-icon { background:#2d1a5a!important; }
[data-theme="dark"] #qrLoader { background:#181c26!important;border-color:#2a6b3a!important; }
[data-theme="dark"] #qrLoader span { color:var(--ink-muted)!important; }
[data-theme="dark"] #upiQrImg { background:#fff!important; }
/* ── UTR Input Validation States ── */
.utr-input.utr-valid {
  border-color: #22c55e !important;
  background: #f0fdf4 !important;
  box-shadow: 0 0 0 3px rgba(34,197,94,0.12);
}
.utr-input.utr-error {
  border-color: #ef4444 !important;
  background: #fff5f5 !important;
  box-shadow: 0 0 0 3px rgba(239,68,68,0.10);
}
.utr-feedback {
  display: flex;
  align-items: flex-start;
  gap: 6px;
  font-size: 0.78rem;
  font-weight: 500;
  margin-top: 6px;
  min-height: 1.2em;
  transition: all 0.2s;
}
.utr-feedback.utr-feedback-error { color: #dc2626; }
.utr-feedback.utr-feedback-ok    { color: #16a34a; }
.utr-feedback.utr-feedback-hint  { color: var(--ink-muted); }
.utr-char-counter {
  margin-left: auto;
  font-size: 0.72rem;
  font-weight: 600;
  white-space: nowrap;
  color: var(--ink-faint);
  padding-top: 1px;
}
.utr-char-counter.warn  { color: #f59e0b; }
.utr-char-counter.valid { color: #16a34a; }
.utr-char-counter.error { color: #dc2626; }
[data-theme="dark"] .utr-input.utr-valid  { background:#0d2818!important; border-color:#22c55e!important; }
[data-theme="dark"] .utr-input.utr-error  { background:#2a0808!important; border-color:#ef4444!important; }
[data-theme="dark"] .utr-feedback.utr-feedback-ok    { color:#6ee7a0; }
[data-theme="dark"] .utr-feedback.utr-feedback-error { color:#f87171; }
[data-theme="dark"] .status-pending .dm-amber-text { color:#fbbf24!important; }
[data-theme="dark"] .status-pending code { background:rgba(255,255,255,.1)!important;color:var(--ink)!important; }
[data-theme="dark"] .rzp-success-icon { background:linear-gradient(135deg,#0d2818,#133d22)!important; }
</style>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>';
require_once 'includes/header.php';
?>

<!-- ── Processing overlay (shown while auto-submitting Razorpay payment) ── -->
<div id="rzpProcessing" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.65);z-index:99999;align-items:center;justify-content:center;backdrop-filter:blur(4px)">
  <div class="rzp-proc-card">
    <div class="rzp-proc-spinner"></div>
    <div style="font-size:1.2rem;font-weight:800;color:var(--ink);margin-bottom:8px">Activating Membership…</div>
    <div style="font-size:0.88rem;color:var(--ink-muted);line-height:1.6">Payment confirmed by Razorpay.<br>Setting up your access — just a moment.</div>
  </div>
</div>

<div class="mc-wrap">

  <a href="author.php?id=<?= $author_id ?>" style="display:inline-flex;align-items:center;gap:6px;color:var(--ink-muted);text-decoration:none;font-size:0.85rem;font-weight:500;margin-bottom:24px">
    <i class="fa-solid fa-arrow-left" style="font-size:0.75rem"></i> Back to <?= htmlspecialchars($author['name']) ?>
  </a>

<?php if ($step === 'razorpay_activated'): ?>
  <!-- ══ INSTANT SUCCESS SCREEN (Card / Net Banking) ══════════════════ -->
  <div class="rzp-success-screen">

    <div class="rzp-success-icon">🎉</div>

    <h2 style="font-size:1.6rem;font-weight:800;color:#16a34a;margin-bottom:8px">Membership Activated!</h2>
    <p style="color:var(--ink-muted);font-size:0.92rem;line-height:1.7;max-width:360px;margin:0 auto 28px">
      Your payment was verified instantly by Razorpay.<br>
      You are now an active member of <strong><?= htmlspecialchars($author['name']) ?></strong>'s community. 🌟
    </p>

    <!-- Activation summary -->
    <div class="dm-bg-white" style="background:#fff;border:1.5px solid #d1fae5;border-radius:18px;padding:20px;margin-bottom:24px;text-align:left">
      <div style="font-size:0.72rem;font-weight:700;color:var(--ink-muted);text-transform:uppercase;letter-spacing:.07em;margin-bottom:14px">Membership Details</div>
      <?php
      $rzp_method_label = $existing['payment_method'] === 'razorpay_card' ? '💳 Card (Razorpay)' : '🏦 Net Banking (Razorpay)';
      $details = [
        ['Plan',         htmlspecialchars($plan['title'])],
        ['Amount Paid',  $price_fmt . '/month'],
        ['Payment Via',  $rzp_method_label],
        ['Transaction',  '<code class="dm-code" style="background:#f3f4f6;padding:2px 8px;border-radius:6px;font-size:0.82rem">' . htmlspecialchars($existing['payment_ref'] ?? '—') . '</code>'],
        ['Valid Until',  date('d M Y', strtotime($existing['expires_at'] ?? '+30 days'))],
        ['Status',       '<span style="background:#d1fae5;color:#065f46;font-weight:700;padding:2px 10px;border-radius:100px;font-size:0.8rem">✓ Active</span>'],
      ];
      foreach ($details as [$lbl, $val]): ?>
      <div class="dm-summary-row" style="display:flex;justify-content:space-between;align-items:center;padding:9px 0;border-bottom:1px solid #f0fdf4;font-size:0.88rem">
        <span style="color:var(--ink-muted);font-weight:500"><?= $lbl ?></span>
        <span style="font-weight:700;color:var(--ink)"><?= $val ?></span>
      </div>
      <?php endforeach; ?>
    </div>

    <!-- CTA -->
    <a href="<?= SITE_URL ?>/author.php?id=<?= $author_id ?>" style="display:inline-flex;align-items:center;gap:10px;padding:15px 32px;border-radius:16px;background:linear-gradient(135deg,var(--green-mid),var(--green-light));color:#fff;font-weight:800;font-size:1rem;text-decoration:none;box-shadow:0 6px 20px rgba(45,90,45,.35);transition:all .2s" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='none'">
      <i class="fa-solid fa-star" style="color:#fbbf24"></i> Explore Membership Benefits →
    </a>

    <div style="margin-top:16px;font-size:0.78rem;color:var(--ink-muted)">
      A confirmation notification has been sent to the author.
    </div>
  </div>
  <script>
    // Auto-redirect after 6 seconds
    setTimeout(function() {
      window.location.href = '<?= SITE_URL ?>/author.php?id=<?= $author_id ?>';
    }, 6000);
  </script>

<?php elseif ($step === 'done'): ?>
  <!-- ── VERIFICATION SCREEN (UPI/Bank — live polling for author approval) ── -->
  <div id="verifyScreen" style="text-align:center;padding:20px 0">
    <div id="verifyIcon" style="width:88px;height:88px;border-radius:50%;background:linear-gradient(135deg,#fef3c7,#fde68a);display:flex;align-items:center;justify-content:center;margin:0 auto 20px;font-size:2.2rem;box-shadow:0 8px 24px rgba(217,119,6,.25);transition:all .5s">⏳</div>
    <h2 id="verifyTitle" style="font-size:1.4rem;font-weight:800;color:var(--ink);margin-bottom:8px">Verifying Your Payment…</h2>
    <p id="verifyMsg" style="color:var(--ink-muted);line-height:1.7;max-width:380px;margin:0 auto 24px;font-size:0.92rem">
      Your payment details have been sent to <strong><?= htmlspecialchars($author['name']) ?></strong>.<br>
      Checking for approval every few seconds…
    </p>
    <div id="verifyPulse" style="max-width:320px;margin:0 auto 28px;background:#f3f4f6;border-radius:100px;height:6px;overflow:hidden">
      <div id="verifyPulseBar" style="height:100%;width:0%;background:linear-gradient(90deg,#86efac,#22c55e);border-radius:100px;transition:width .4s ease;animation:pulseWidth 3s ease-in-out infinite"></div>
    </div>
    <div class="dm-bg-white" style="background:#fff;border:1.5px solid var(--border);border-radius:18px;padding:20px;margin-bottom:24px;text-align:left">
      <div style="font-size:0.75rem;font-weight:700;color:var(--ink-muted);text-transform:uppercase;letter-spacing:.07em;margin-bottom:14px">Payment Submitted</div>
      <?php
      $details = [
        ['Plan',      htmlspecialchars($plan['title'])],
        ['Amount',    $price_fmt . '/month'],
        ['Ref / UTR', '<code class="dm-code" style="background:#f3f4f6;padding:2px 8px;border-radius:6px;font-size:0.85rem">' . htmlspecialchars($existing['payment_ref'] ?? '—') . '</code>'],
        ['Method',    ucwords(str_replace('_',' ', $existing['payment_method'] ?? '—'))],
        ['Submitted', date('d M Y, h:i A')],
      ];
      foreach ($details as [$lbl, $val]): ?>
      <div class="dm-summary-row" style="display:flex;justify-content:space-between;align-items:center;padding:9px 0;border-bottom:1px solid #f3f4f6;font-size:0.88rem">
        <span style="color:var(--ink-muted);font-weight:500"><?= $lbl ?></span>
        <span style="font-weight:700;color:var(--ink)"><?= $val ?></span>
      </div>
      <?php endforeach; ?>
    </div>
    <div id="nextSteps" class="dm-next-steps" style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:16px;padding:18px 20px;margin-bottom:24px;text-align:left">
      <div class="dm-green-text" style="font-size:0.75rem;font-weight:700;color:#166534;text-transform:uppercase;letter-spacing:.07em;margin-bottom:12px">What happens next</div>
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
  <script>
  var _pollInterval = null, _pollCount = 0;
  var _statusUrl = '<?= SITE_URL ?>/actions/payment_status.php?author=<?= $author_id ?>';
  function pollStatus() {
    _pollCount++;
    document.getElementById('pollStatus').textContent = 'Checking status… (' + _pollCount + ')';
    fetch(_statusUrl).then(function(r){ return r.json(); }).then(function(data) {
      if (data.status === 'active') activationSuccess();
      else if (data.status === 'cancelled') activationRejected();
    }).catch(function(){ document.getElementById('pollStatus').textContent = 'Network error — retrying…'; });
  }
  function activationSuccess() {
    clearInterval(_pollInterval);
    var icon = document.getElementById('verifyIcon');
    icon.innerHTML = '🎉'; icon.style.background = 'linear-gradient(135deg,#d1fae5,#a7f3d0)'; icon.style.boxShadow = '0 8px 28px rgba(52,199,89,.3)';
    document.getElementById('verifyTitle').textContent = 'Membership Activated!'; document.getElementById('verifyTitle').style.color = '#16a34a';
    document.getElementById('verifyMsg').innerHTML = 'Your membership with <strong><?= htmlspecialchars($author['name']) ?></strong> is now <strong style="color:#16a34a">active</strong>! Welcome aboard 🌟';
    [1,2,3].forEach(function(n){ var dot = document.getElementById('step'+n+'dot'); dot.textContent='✓'; dot.style.background='var(--green-mid)'; dot.style.color='#fff'; });
    document.getElementById('verifyPulseBar').style.animation='none'; document.getElementById('verifyPulseBar').style.width='100%'; document.getElementById('verifyPulseBar').style.background='#22c55e';
    document.getElementById('spinIcon').style.animation='none'; document.getElementById('pollStatus').textContent='✓ Verified';
    document.getElementById('verifyFooter').innerHTML='<a href="<?= SITE_URL ?>/author.php?id=<?= $author_id ?>" style="display:inline-flex;align-items:center;gap:8px;padding:13px 28px;border-radius:14px;background:linear-gradient(135deg,var(--green-mid),var(--green-light));color:#fff;font-weight:800;font-size:0.95rem;text-decoration:none;box-shadow:0 4px 16px rgba(45,90,45,.35);margin-top:8px"><i class="fa-solid fa-star" style="color:#fbbf24"></i> View Your Membership →</a>';
    setTimeout(function(){ window.location.href='<?= SITE_URL ?>/author.php?id=<?= $author_id ?>'; }, 4000);
  }
  function activationRejected() {
    clearInterval(_pollInterval);
    document.getElementById('verifyIcon').innerHTML='❌'; document.getElementById('verifyIcon').style.background='linear-gradient(135deg,#fee2e2,#fecaca)';
    document.getElementById('verifyTitle').textContent='Payment Not Approved'; document.getElementById('verifyTitle').style.color='#dc2626';
    document.getElementById('verifyMsg').textContent='Your payment was not approved. Please contact the author or try again.';
    document.getElementById('spinIcon').style.animation='none';
  }
  _pollInterval = setInterval(pollStatus, 5000);
  setTimeout(pollStatus, 3000);
  </script>

<?php elseif ($existing && $existing['status'] === 'active'): ?>
  <!-- ── ACTIVE MEMBER VIEW ── -->
  <div class="status-card status-active" style="margin-bottom:20px">
    <div style="width:60px;height:60px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);display:flex;align-items:center;justify-content:center;margin:0 auto 14px;font-size:1.4rem;box-shadow:0 4px 14px rgba(217,119,6,.4)">⭐</div>
    <div class="dm-green-text" style="font-size:1.3rem;font-weight:800;color:#065f46;margin-bottom:6px">You're an Active Member!</div>
    <div class="dm-green-text" style="font-size:0.88rem;color:#047857;margin-bottom:16px">Expires: <?= date('M j, Y', strtotime($existing['expires_at'])) ?></div>
    <button onclick="document.getElementById('cancelModal').style.display='flex'" style="display:inline-flex;align-items:center;gap:7px;background:#fff;color:#dc2626;border:1.5px solid #fca5a5;border-radius:10px;padding:9px 20px;font-size:0.85rem;font-weight:600;cursor:pointer">
      <i class="fa-solid fa-ban"></i> Cancel Membership
    </button>
  </div>
  <div id="cancelModal" class="modal-overlay">
    <div class="modal-box">
      <div style="font-size:2.5rem;margin-bottom:14px">🚫</div>
      <div style="font-size:1.2rem;font-weight:800;margin-bottom:8px">Cancel Membership?</div>
      <p style="font-size:0.88rem;color:#6b7280;line-height:1.65;margin-bottom:16px">Your access ends immediately. <strong style="color:#dc2626">No refund</strong> for remaining days.</p>
      <div style="display:flex;gap:10px">
        <button class="dm-modal-cancel" onclick="document.getElementById('cancelModal').style.display='none'" style="flex:1;padding:12px;border-radius:10px;border:1.5px solid #e5e7eb;background:#fff;font-weight:600;color:#6b7280;cursor:pointer;font-family:inherit">Keep It</button>
        <form method="POST" style="flex:2">
          <input type="hidden" name="action" value="cancel_membership">
          <button type="submit" style="width:100%;padding:12px;border-radius:10px;border:none;background:#dc2626;color:#fff;font-weight:700;cursor:pointer;font-family:inherit">Yes, Cancel</button>
        </form>
      </div>
    </div>
  </div>

<?php elseif ($existing && $existing['status'] === 'pending'): ?>
  <!-- ── PENDING VIEW ── -->
  <div class="status-card status-pending">
    <div style="font-size:3rem;margin-bottom:12px">⏳</div>
    <div class="dm-amber-text" style="font-size:1.2rem;font-weight:800;color:#92400e;margin-bottom:8px">Payment Under Review</div>
    <div class="dm-amber-text" style="font-size:0.88rem;color:#b45309">Ref: <code class="dm-code" style="background:rgba(0,0,0,.07);padding:2px 8px;border-radius:6px"><?= htmlspecialchars($existing['payment_ref']) ?></code></div>
    <div class="dm-amber-text" style="font-size:0.82rem;color:#b45309;margin-top:8px">The author will verify and activate your membership shortly.</div>
  </div>

<?php elseif ($step === 'pay' && isLoggedIn()): ?>
  <!-- ══ STEP 2: PAYMENT PAGE ═════════════════════════════════════════ -->
  <?php if ($error): ?>
  <div style="background:#fef2f2;border:1.5px solid #fecaca;border-radius:12px;padding:14px 16px;margin-bottom:20px;color:#dc2626;font-size:0.88rem;font-weight:500;display:flex;gap:10px">
    <i class="fa-solid fa-circle-exclamation"></i><?= $error ?>
  </div>
  <?php endif; ?>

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
      <div class="meth-tab-icon">📱</div><div class="meth-tab-lbl">UPI</div>
    </button>
    <?php endif; ?>
    <?php if ($has_card): ?>
    <button type="button" class="meth-tab <?= $first_method==='card'?'active':'' ?>" onclick="switchMethod('card')">
      <div class="meth-tab-icon">💳</div><div class="meth-tab-lbl">Card</div>
    </button>
    <?php endif; ?>
    <?php if ($has_nb): ?>
    <button type="button" class="meth-tab <?= $first_method==='nb'?'active':'' ?>" onclick="switchMethod('nb')">
      <div class="meth-tab-icon">🏦</div><div class="meth-tab-lbl">Net Banking</div>
    </button>
    <?php endif; ?>
    <?php if ($has_bank): ?>
    <button type="button" class="meth-tab <?= $first_method==='bank'?'active':'' ?>" onclick="switchMethod('bank')">
      <div class="meth-tab-icon">🏛️</div><div class="meth-tab-lbl">Bank Transfer</div>
    </button>
    <?php endif; ?>
  </div>

  <!-- Hidden form — only used for UPI and Bank Transfer submissions -->
  <form id="payForm" method="POST">
    <input type="hidden" name="payment_method" id="finalMethod" value="">

    <!-- ── UPI Panel ── -->
    <?php if ($has_upi): ?>
    <div class="meth-panel <?= $first_method==='upi'?'active':'' ?>" id="panel-upi">
      <?php
        $upi_pa      = rawurlencode($plan['upi_id']);
        $upi_pn      = rawurlencode($author['name'] ?? 'Author');
        $upi_am      = number_format((float)$plan['price'], 2, '.', '');
        $upi_tn      = rawurlencode('Membership - ' . ($plan['title'] ?? 'Plan'));
        $upi_link    = "upi://pay?pa={$upi_pa}&pn={$upi_pn}&am={$upi_am}&cu=INR&tn={$upi_tn}";
        $auto_qr_url = 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&margin=14&ecc=M&data=' . rawurlencode($upi_link);
        $has_custom_qr = !empty($plan['upi_qr_image']);
        $qr_mode       = $plan['qr_mode'] ?? 'auto';
        $show_custom   = ($qr_mode === 'custom' && $has_custom_qr);
      ?>
      <div class="dm-bg-green" style="background:linear-gradient(135deg,#f0fdf4,#dcfce7);border:2px solid #86efac;border-radius:22px;padding:28px 24px;margin-bottom:20px;text-align:center">
        <div style="display:inline-flex;align-items:center;gap:8px;background:linear-gradient(135deg,#1e3a1e,#2d5a2d);color:#fff;padding:7px 20px;border-radius:100px;font-size:0.88rem;font-weight:800;margin-bottom:20px;box-shadow:0 4px 12px rgba(30,58,30,.35)">
          <i class="fa-solid fa-lock" style="font-size:0.75rem;opacity:.8"></i>
          <?= $show_custom ? 'Pay exact amount:' : 'Amount locked:' ?> <?= $price_fmt ?>/month
        </div>
        <?php if ($show_custom): ?>
        <div style="position:relative;display:inline-block">
          <div class="dm-bg-white dm-border-green" style="background:#fff;border-radius:18px;padding:14px;border:2px solid #86efac;box-shadow:0 8px 28px rgba(0,0,0,.12);display:inline-block">
            <img src="<?= SITE_URL ?>/uploads/qr/<?= htmlspecialchars($plan['upi_qr_image']) ?>" style="display:block;width:230px;height:230px;object-fit:contain;border-radius:10px" alt="UPI QR Code">
          </div>
          <div style="position:absolute;bottom:-14px;left:50%;transform:translateX(-50%);background:#16a34a;color:#fff;font-size:0.72rem;font-weight:700;padding:5px 18px;border-radius:100px;white-space:nowrap;box-shadow:0 3px 10px rgba(22,163,74,.4)">📷 Scan to pay <?= $price_fmt ?></div>
        </div>
        <div class="dm-amber-text" style="margin-top:26px;display:inline-flex;align-items:center;gap:6px;background:rgba(217,119,6,.12);border-radius:100px;padding:7px 16px">
          <i class="fa-solid fa-triangle-exclamation" style="color:#d97706;font-size:0.78rem"></i>
          <span style="font-size:0.78rem;color:#92400e;font-weight:700">Enter <strong><?= $price_fmt ?></strong> manually — amount is not pre-filled</span>
        </div>
        <?php else: ?>
        <div style="position:relative;display:inline-block">
          <div id="qrLoader" style="width:260px;height:260px;background:#fff;border-radius:18px;border:2px solid #86efac;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;box-shadow:0 8px 28px rgba(0,0,0,0.1)">
            <i class="fa-solid fa-spinner fa-spin" style="font-size:1.5rem;color:#86efac"></i>
            <span style="font-size:0.78rem;color:#6b7280">Generating QR...</span>
          </div>
          <img id="upiQrImg" src="<?= $auto_qr_url ?>" alt="UPI QR" style="display:none;width:260px;height:260px;object-fit:contain;background:#fff;border-radius:18px;border:2px solid #86efac;box-shadow:0 8px 28px rgba(0,0,0,0.1)"
               onload="document.getElementById('qrLoader').style.display='none';this.style.display='block'"
               onerror="document.getElementById('qrLoader').innerHTML='<span style=\'font-size:0.8rem;color:#dc2626;padding:16px;text-align:center;display:block\'>⚠ QR unavailable.<br>Use UPI ID below.</span>'">
          <div style="position:absolute;bottom:-14px;left:50%;transform:translateX(-50%);background:#16a34a;color:#fff;font-size:0.72rem;font-weight:700;padding:5px 18px;border-radius:100px;white-space:nowrap;box-shadow:0 3px 10px rgba(22,163,74,.4)">📷 Scan to pay <?= $price_fmt ?></div>
        </div>
        <div class="dm-green-text" style="margin-top:26px;display:inline-flex;align-items:center;gap:6px;background:rgba(22,101,52,.1);border-radius:100px;padding:7px 18px">
          <i class="fa-solid fa-circle-check" style="color:#16a34a;font-size:0.8rem"></i>
          <span style="font-size:0.78rem;color:#166534;font-weight:700">Scan → Amount <?= $price_fmt ?> auto-fills → Cannot be changed</span>
        </div>
        <?php endif; ?>
        <div style="display:flex;justify-content:center;align-items:center;gap:8px;margin-top:16px;flex-wrap:wrap">
          <?php
$qr_chips = [
    ['Google Pay',  SITE_URL . '/assets/images/payments/icons8-google-pay-480.svg'],
    ['PhonePe',     SITE_URL . '/assets/images/payments/icons8-phone-pe-480.svg'],
    ['Paytm',       SITE_URL . '/assets/images/payments/icons8-paytm-480.svg'],
    ['Amazon Pay',  SITE_URL . '/assets/images/payments/icons8-amazon-shopping-app-480.svg'],
];

          foreach ($qr_chips as [$chip_lbl, $chip_logo]): ?>
<span class="dm-chip" style="display:inline-flex;align-items:center;gap:6px;background:#fff;border:1px solid #bbf7d0;border-radius:100px;padding:5px 14px;font-size:0.73rem;font-weight:600;color:#166534">
  <?php if ($chip_logo): ?>
  <img src="<?= htmlspecialchars($chip_logo) ?>"
       alt="<?= htmlspecialchars($chip_lbl) ?>"
       width="18" height="18"
       style="object-fit:contain;display:block"
       loading="lazy"
       onerror="this.style.display='none';this.nextElementSibling.style.display='inline'">
  <i class="fa-solid fa-wallet" style="display:none;font-size:0.85rem;color:#166534"></i>
  <?php else: ?>
  <i class="fa-solid fa-wallet" style="font-size:0.85rem;color:#166534"></i>
  <?php endif; ?>
  <?= htmlspecialchars($chip_lbl) ?>
</span>
<?php endforeach; ?>
        </div>
      </div>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:18px">
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
        <span class="dm-divider-lbl" style="font-size:0.74rem;color:var(--ink-muted);font-weight:700;white-space:nowrap;background:#f9fafb;padding:4px 10px;border-radius:100px;border:1px solid var(--border)">OR ENTER UPI ID MANUALLY</span>
        <hr style="flex:1;border:none;border-top:1px solid var(--border)">
      </div>
      <div class="upi-box">
        <div class="dm-green-text" style="font-size:0.78rem;font-weight:700;color:#166534;text-transform:uppercase;letter-spacing:.07em;margin-bottom:8px">UPI ID — Tap to Copy</div>
        <div class="upi-id-display" id="upiIdEl" onclick="copyUPI()"><?= htmlspecialchars($plan['upi_id']) ?></div>
        <div id="upiCopyMsg" class="dm-green-text" style="font-size:0.75rem;color:#166534;margin-top:8px;min-height:1em;font-weight:600"></div>
        <div class="dm-green-text" style="margin-top:12px;background:rgba(22,101,52,.08);border-radius:10px;padding:9px 12px;font-size:0.78rem;color:#166534;display:flex;align-items:center;gap:7px">
          <i class="fa-solid fa-triangle-exclamation" style="color:#d97706"></i>
          <span>When entering manually, type exactly <strong><?= $price_fmt ?></strong> as the amount in your UPI app.</span>
        </div>
      </div>
      <div class="info-box" style="margin-top:16px">
        <div class="info-icon" style="background:#f0fdf4">💡</div>
        <div style="font-size:0.83rem;color:var(--ink);line-height:1.6">After paying, save the <strong>UTR / Reference Number</strong> shown in your UPI app's transaction history — you'll need it below.</div>
      </div>
      <div style="font-size:0.85rem;font-weight:700;color:var(--ink);margin:18px 0 10px">Which app did you use?</div>
      <div class="app-grid">
        <?php
$upi_apps = [
    ['google_pay',  'Google Pay',  SITE_URL . '/assets/images/payments/icons8-google-pay-480.svg', ''],
    ['phonepe',     'PhonePe',     SITE_URL . '/assets/images/payments/icons8-phone-pe-480.svg',   ''],
    ['paytm',       'Paytm',       SITE_URL . '/assets/images/payments/icons8-paytm-480.svg',     ''],
    ['amazon_pay',  'Amazon Pay',  SITE_URL . '/assets/images/payments/icons8-amazon-shopping-app-480.svg',    ''],
    ['other_upi',   'Other UPI',    SITE_URL . '/assets/images/payments/icons8-bhim-480.svg',                                              '#f3f4f6'],
];
        foreach ($upi_apps as [$v, $lbl, $logo, $iconBg]): ?>
<label class="app-opt">
  <input type="radio" name="payment_method_upi" value="<?= $v ?>">
  <span class="app-lbl">
    <span class="app-icon"
          style="width:44px;height:44px;border-radius:12px;background:<?= htmlspecialchars($iconBg) ?>;display:flex;align-items:center;justify-content:center;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,.08)">
      <?php if ($logo): ?>
      <img src="<?= htmlspecialchars($logo) ?>"
           alt="<?= htmlspecialchars($lbl) ?>"
           width="28" height="28"
           style="object-fit:contain;display:block"
           loading="lazy"
           onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
      <i class="fa-solid fa-wallet" style="display:none;font-size:1.2rem;color:var(--pistachio-dark)"></i>
      <?php else: ?>
      <i class="fa-solid fa-wallet" style="font-size:1.2rem;color:var(--pistachio-dark)"></i>
      <?php endif; ?>
    </span>
    <?= htmlspecialchars($lbl) ?>
  </span>
</label>
<?php endforeach; ?>
      </div>
      <div style="font-size:0.85rem;font-weight:700;color:var(--ink);margin-bottom:8px">
  UTR / Reference Number <span style="color:#dc2626">*</span>
</div>
<input type="text" name="payment_ref_upi" class="utr-input" id="utrUpi"
  placeholder="e.g. 425617839012 or UTR123456789"
  maxlength="22" autocomplete="off" spellcheck="false">
<div class="utr-feedback utr-feedback-hint" id="utrUpiFeedback">
  <i class="fa-solid fa-circle-info" style="color:var(--pistachio-dark);margin-top:1px;flex-shrink:0"></i>
  <span id="utrUpiMsg">12–22 alphanumeric characters · Found in Transaction History of your UPI app</span>
  <span class="utr-char-counter" id="utrUpiCounter">0/22</span>
</div>
    </div>
    <?php endif; ?>

    <!-- ── Card Panel ── -->
    <?php if ($has_card): ?>
    <div class="meth-panel <?= $first_method==='card'?'active':'' ?>" id="panel-card">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
        <span class="instant-badge"><i class="fa-solid fa-bolt"></i> Instant Activation</span>
        <span style="font-size:0.75rem;color:var(--ink-muted)">No author approval needed</span>
      </div>
      <div class="info-box dm-card-info-blue" style="background:#eff6ff;border-color:#bfdbfe">
        <div class="info-icon" style="background:#dbeafe;color:#1d4ed8;font-size:1.1rem">💳</div>
        <div>
          <div class="dm-blue-text" style="font-weight:700;font-size:0.88rem;color:#1e40af;margin-bottom:3px">Secure Card Payment via Razorpay</div>
          <div class="dm-blue-text-light" style="font-size:0.8rem;color:#3b82f6">Visa · Mastercard · RuPay · Amex — all cards accepted</div>
        </div>
      </div>
      <div id="cardPaySection" style="text-align:center;padding:20px 0">
        <button type="button" id="cardPayBtn" onclick="openRazorpay('card')" style="display:inline-flex;align-items:center;gap:10px;padding:15px 32px;border-radius:14px;border:none;background:linear-gradient(135deg,#1d4ed8,#2563eb);color:#fff;font-weight:700;font-size:1rem;cursor:pointer;font-family:inherit;box-shadow:0 4px 16px rgba(37,99,235,.4);transition:all .2s" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='none'">
          <i class="fa-solid fa-credit-card"></i> Pay <?= $price_fmt ?> with Card
        </button>
        <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:10px;display:flex;align-items:center;justify-content:center;gap:5px"><i class="fa-solid fa-lock" style="color:var(--pistachio-dark)"></i> 256-bit SSL encrypted • PCI DSS compliant</div>
      </div>
      <div id="cardSuccessState" style="display:none;text-align:center;padding:24px 0">
        <div style="width:64px;height:64px;border-radius:50%;background:linear-gradient(135deg,#d1fae5,#a7f3d0);display:flex;align-items:center;justify-content:center;margin:0 auto 16px;font-size:1.6rem;box-shadow:0 4px 16px rgba(34,197,94,.3);animation:popIn .3s ease">✅</div>
        <div style="font-size:1.1rem;font-weight:800;color:var(--ink);margin-bottom:6px">Payment Successful!</div>
        <div style="font-size:0.85rem;color:var(--ink-muted);margin-bottom:16px">Activating your membership automatically…</div>
        <div style="display:inline-flex;align-items:center;gap:8px;background:#f3f4f6;border-radius:100px;padding:8px 20px;font-size:0.82rem;color:var(--ink-muted)">
          <i class="fa-solid fa-spinner fa-spin" style="color:var(--pistachio-dark)"></i> Processing…
        </div>
      </div>
      <input type="hidden" name="payment_ref_card" id="utrCard" value="">
    </div>
    <?php endif; ?>

    <!-- ── Net Banking Panel ── -->
    <?php if ($has_nb): ?>
    <div class="meth-panel <?= $first_method==='nb'?'active':'' ?>" id="panel-nb">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
        <span class="instant-badge"><i class="fa-solid fa-bolt"></i> Instant Activation</span>
        <span style="font-size:0.75rem;color:var(--ink-muted)">No author approval needed</span>
      </div>
      <div class="info-box dm-card-info-purple" style="background:#faf5ff;border-color:#d8b4fe">
        <div class="info-icon" style="background:#ede9fe;color:#7c3aed;font-size:1.1rem">🏦</div>
        <div>
          <div class="dm-purple-text" style="font-weight:700;font-size:0.88rem;color:#5b21b6;margin-bottom:3px">Net Banking via Razorpay</div>
          <div class="dm-purple-text-light" style="font-size:0.8rem;color:#7c3aed">SBI · HDFC · ICICI · Axis · 50+ banks supported</div>
        </div>
      </div>
      <div id="nbPaySection" style="text-align:center;padding:20px 0">
        <button type="button" id="nbPayBtn" onclick="openRazorpay('netbanking')" style="display:inline-flex;align-items:center;gap:10px;padding:15px 32px;border-radius:14px;border:none;background:linear-gradient(135deg,#5b21b6,#7c3aed);color:#fff;font-weight:700;font-size:1rem;cursor:pointer;font-family:inherit;box-shadow:0 4px 16px rgba(124,58,237,.4);transition:all .2s" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='none'">
          <i class="fa-solid fa-building-columns"></i> Pay <?= $price_fmt ?> via Net Banking
        </button>
        <div style="font-size:0.75rem;color:var(--ink-muted);margin-top:10px;display:flex;align-items:center;justify-content:center;gap:5px"><i class="fa-solid fa-lock" style="color:var(--pistachio-dark)"></i> 256-bit SSL encrypted</div>
      </div>
      <div id="nbSuccessState" style="display:none;text-align:center;padding:24px 0">
        <div style="width:64px;height:64px;border-radius:50%;background:linear-gradient(135deg,#ede9fe,#ddd6fe);display:flex;align-items:center;justify-content:center;margin:0 auto 16px;font-size:1.6rem;box-shadow:0 4px 16px rgba(124,58,237,.3);animation:popIn .3s ease">✅</div>
        <div style="font-size:1.1rem;font-weight:800;color:var(--ink);margin-bottom:6px">Payment Successful!</div>
        <div style="font-size:0.85rem;color:var(--ink-muted);margin-bottom:16px">Activating your membership automatically…</div>
        <div style="display:inline-flex;align-items:center;gap:8px;background:#f3f4f6;border-radius:100px;padding:8px 20px;font-size:0.82rem;color:var(--ink-muted)">
          <i class="fa-solid fa-spinner fa-spin" style="color:#7c3aed"></i> Processing…
        </div>
      </div>
      <input type="hidden" name="payment_ref_nb" id="utrNb" value="">
    </div>
    <?php endif; ?>

    <!-- ── Bank Transfer Panel ── -->
    <?php if ($has_bank): ?>
    <div class="meth-panel <?= $first_method==='bank'?'active':'' ?>" id="panel-bank">
      <div class="dm-bg-green" style="background:#f0fdf4;border:2px solid #86efac;border-radius:16px;padding:20px;margin-bottom:16px">
        <div class="dm-green-text" style="font-size:0.78rem;font-weight:700;color:#166534;text-transform:uppercase;letter-spacing:.07em;margin-bottom:14px">Bank Account Details</div>
        <?php foreach ([['Account Holder',$plan['bank_holder']??''],['Account Number',$plan['bank_account']??''],['IFSC Code',$plan['bank_ifsc']??''],['Bank Name',$plan['bank_name']??'']] as [$lbl,$val]): if (!$val) continue; ?>
        <div class="dm-summary-row" style="display:flex;justify-content:space-between;align-items:center;padding:9px 0;border-bottom:1px solid #bbf7d0;font-size:0.88rem">
          <span class="dm-green-text" style="color:#166534;font-weight:600"><?= $lbl ?></span>
          <span class="dm-green-text" style="font-family:monospace;font-weight:700;color:#14532d;cursor:pointer" onclick="copyText(this)" title="Click to copy"><?= htmlspecialchars($val) ?></span>
        </div>
        <?php endforeach; ?>
        <div class="dm-green-text" style="font-size:0.75rem;color:#166534;margin-top:10px;display:flex;gap:5px"><i class="fa-solid fa-circle-info"></i> Click any value to copy</div>
      </div>
      <div class="info-box">
        <div class="info-icon" style="background:#f0fdf4">💡</div>
        <div style="font-size:0.83rem;color:var(--ink);line-height:1.6">Transfer <strong><?= $price_fmt ?></strong> via NEFT / IMPS / RTGS. Note the <strong>UTR number</strong> after transfer.</div>
      </div>
      <div style="font-size:0.85rem;font-weight:700;color:var(--ink);margin-bottom:8px">
  UTR Number <span style="color:#dc2626">*</span>
</div>
<input type="text" name="payment_ref_bank" class="utr-input" id="utrBank"
  placeholder="e.g. SBIN0123456789"
  maxlength="22" autocomplete="off" spellcheck="false">
<div class="utr-feedback utr-feedback-hint" id="utrBankFeedback">
  <i class="fa-solid fa-circle-info" style="color:var(--pistachio-dark);margin-top:1px;flex-shrink:0"></i>
  <span id="utrBankMsg">12–22 alphanumeric characters · Shown in your bank's transfer confirmation</span>
  <span class="utr-char-counter" id="utrBankCounter">0/22</span>
</div>
    </div>
    <?php endif; ?>

    <!-- Submit button — only shown for UPI and Bank Transfer -->
    <div id="manualSubmitWrap" style="display:<?= ($first_method === 'card' || $first_method === 'nb') ? 'none' : 'block' ?>">
      <button type="button" onclick="prepareAndConfirm()" class="submit-btn">
        <i class="fa-solid fa-paper-plane"></i> Submit Payment for Approval
      </button>
      <div style="text-align:center;font-size:0.75rem;color:var(--ink-muted);margin-top:12px;display:flex;align-items:center;justify-content:center;gap:5px">
        <i class="fa-solid fa-lock" style="color:var(--pistachio-dark)"></i> Your payment info is secure and only shared with the author
      </div>
    </div>
  </form>

  <!-- Confirm Modal -->
  <div id="confirmModal" class="modal-overlay">
    <div class="modal-box">
      <div style="width:60px;height:60px;border-radius:50%;background:#fef3c7;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;font-size:1.8rem">⚠️</div>
      <div style="font-size:1.15rem;font-weight:800;margin-bottom:10px">Confirm Payment Submission</div>
      <div class="dm-modal-warn" style="background:#fef9ec;border:1px solid #fde68a;border-radius:12px;padding:14px;text-align:left;margin-bottom:20px">
        <div style="display:flex;gap:8px;margin-bottom:8px;font-size:0.85rem;color:#92400e;font-weight:600"><span>🚫</span> Payments are <u>non-refundable</u>.</div>
        <div style="display:flex;gap:8px;font-size:0.85rem;color:#92400e"><span>✅</span> Membership activates <span id="modalMethodText">after the author verifies payment</span>.</div>
      </div>
      <div style="display:flex;gap:10px">
        <button class="dm-modal-cancel" onclick="document.getElementById('confirmModal').style.display='none'" style="flex:1;padding:12px;border-radius:10px;border:1.5px solid #e5e7eb;background:#fff;font-weight:600;color:#6b7280;cursor:pointer;font-family:inherit">Cancel</button>
        <button onclick="document.getElementById('confirmModal').style.display='none';document.getElementById('payForm').submit()" style="flex:2;padding:12px;border-radius:10px;border:none;background:linear-gradient(135deg,var(--green-mid),var(--green-light));color:#fff;font-weight:700;cursor:pointer;font-family:inherit">I Understand — Submit</button>
      </div>
    </div>
  </div>

  <script>
  var _activeMethod = '<?= $first_method ?>';
  var _rzpKey    = '<?= $rzp_key ?>';
  var _rzpAmount = <?= $rzp_amount ?>;
  var _rzpName   = '<?= $rzp_name ?>';
  var _rzpDesc   = '<?= $rzp_desc ?> Membership';
  var _rzpUser   = '<?= $rzp_user ?>';
  var _rzpEmail  = '<?= $rzp_email ?>';

  function switchMethod(m) {
    _activeMethod = m;
    document.querySelectorAll('.meth-tab').forEach(function(t){ t.classList.remove('active'); });
    document.querySelectorAll('.meth-panel').forEach(function(p){ p.classList.remove('active'); });
    var panel = document.getElementById('panel-' + m);
    var tab   = document.querySelector('[onclick="switchMethod(\''+m+'\')"]');
    if (panel) panel.classList.add('active');
    if (tab)   tab.classList.add('active');

    var submitWrap = document.getElementById('manualSubmitWrap');
    if (submitWrap) {
      submitWrap.style.display = (m === 'card' || m === 'nb') ? 'none' : 'block';
    }
  }

  function openRazorpay(method) {
    if (!_rzpKey) {
      alert('Razorpay is not configured. Please ask the author to add their Razorpay key in membership settings.');
      return;
    }

    // Build method-specific display config
    var methodConfig = {};
    if (method === 'card') {
      methodConfig = { card: 1, upi: 0, netbanking: 0, wallet: 0 };
    } else if (method === 'netbanking') {
      methodConfig = { netbanking: 1, card: 0, upi: 0, wallet: 0 };
    }

    var options = {
      key         : _rzpKey,
      amount      : _rzpAmount,
      currency    : 'INR',
      name        : _rzpName,
      description : _rzpDesc,
      prefill     : { name: _rzpUser, email: _rzpEmail },
      config      : {
        display: {
          blocks: {
            banks: {
              name: 'Pay via ' + (method === 'card' ? 'Card' : 'Net Banking'),
              instruments: [{ method: method }]
            }
          },
          sequence: ['block.banks'],
          preferences: { show_default_blocks: false }
        }
      },
      theme: { color: '#2d5a2d' },

      // On successful payment — show success state and auto-submit
      handler: function(response) {
        var paymentId = response.razorpay_payment_id;

        // Show the success state, hide the pay button
        if (method === 'card') {
          document.getElementById('utrCard').value = paymentId;
          document.getElementById('cardPaySection').style.display = 'none';
          document.getElementById('cardSuccessState').style.display = 'block';
        } else if (method === 'netbanking') {
          document.getElementById('utrNb').value = paymentId;
          document.getElementById('nbPaySection').style.display = 'none';
          document.getElementById('nbSuccessState').style.display = 'block';
        }

        // Set payment method
        document.getElementById('finalMethod').value =
          (method === 'card') ? 'razorpay_card' : 'razorpay_netbanking';

        // Set payment reference
        var refInput = document.querySelector('[name="payment_ref"]');
        if (!refInput) {
          refInput = document.createElement('input');
          refInput.type = 'hidden';
          refInput.name = 'payment_ref';
          document.getElementById('payForm').appendChild(refInput);
        }
        refInput.value = paymentId;

        // Brief delay for user to see the success feedback, then auto-submit
        showToast('✅ Payment successful! Activating your membership…');
        setTimeout(function() {
          document.getElementById('payForm').submit();
        }, 1200);
      },

      modal: {
        ondismiss: function() {
          // User closed Razorpay modal without paying — do nothing
        }
      }
    };

    var rzp = new Razorpay(options);

    rzp.on('payment.failed', function(response) {
      showToast('❌ Payment failed: ' + (response.error.description || 'Please try again.'), true);
    });

    rzp.open();
  }

  // ── Manual submit (UPI / Bank Transfer only) ─────────────────────
  // ── UTR Validation ────────────────────────────────────────────────────
var UTR_REGEX   = /^[A-Za-z0-9]+$/;
var UTR_MIN     = 12;
var UTR_MAX     = 22;

function validateUTR(value) {
  var v = value.trim();
  if (!v)              return { ok: false, msg: 'Required — enter your UTR / Reference number.' };
  if (!UTR_REGEX.test(v)) return { ok: false, msg: 'Only letters and numbers allowed — no spaces, dashes or symbols.' };
  if (v.length < UTR_MIN)  return { ok: false, msg: 'Too short — must be at least ' + UTR_MIN + ' characters (' + v.length + ' entered).' };
  if (v.length > UTR_MAX)  return { ok: false, msg: 'Too long — maximum ' + UTR_MAX + ' characters (' + v.length + ' entered).' };
  return { ok: true,  msg: '✓ Looks good!' };
}

function applyUTRFeedback(inputEl, feedbackEl, msgEl, counterEl, value) {
  var len    = value.replace(/\s/g, '').length;
  var result = validateUTR(value);

  // Counter colour
  counterEl.textContent = len + '/' + UTR_MAX;
  counterEl.className   = 'utr-char-counter' +
    (len === 0 ? '' : len < UTR_MIN ? ' warn' : len <= UTR_MAX ? ' valid' : ' error');

  if (len === 0) {
    // Reset to neutral hint
    inputEl.classList.remove('utr-valid', 'utr-error');
    feedbackEl.className = 'utr-feedback utr-feedback-hint';
    msgEl.innerHTML      = '<i class="fa-solid fa-circle-info" style="color:var(--pistachio-dark);margin-right:4px"></i>12–22 alphanumeric characters';
    return;
  }

  if (result.ok) {
    inputEl.classList.remove('utr-error');
    inputEl.classList.add('utr-valid');
    feedbackEl.className = 'utr-feedback utr-feedback-ok';
    msgEl.innerHTML      = '<i class="fa-solid fa-circle-check" style="margin-right:4px"></i>' + result.msg;
  } else {
    inputEl.classList.remove('utr-valid');
    inputEl.classList.add('utr-error');
    feedbackEl.className = 'utr-feedback utr-feedback-error';
    msgEl.innerHTML      = '<i class="fa-solid fa-triangle-exclamation" style="margin-right:4px"></i>' + result.msg;
  }
}

// ── Attach real-time listeners ────────────────────────────────────────
(function () {
  // UPI field
  var utrUpi      = document.getElementById('utrUpi');
  var utrUpiFB    = document.getElementById('utrUpiFeedback');
  var utrUpiMsg   = document.getElementById('utrUpiMsg');
  var utrUpiCtr   = document.getElementById('utrUpiCounter');
  if (utrUpi) {
    utrUpi.addEventListener('input', function () {
      // Strip non-alphanumeric silently (allow only valid chars to be typed)
      var cleaned = this.value.replace(/[^A-Za-z0-9]/g, '');
      if (this.value !== cleaned) this.value = cleaned;
      applyUTRFeedback(this, utrUpiFB, utrUpiMsg, utrUpiCtr, this.value);
    });
    utrUpi.addEventListener('blur', function () {
      if (this.value.trim()) applyUTRFeedback(this, utrUpiFB, utrUpiMsg, utrUpiCtr, this.value);
    });
  }

  // Bank field
  var utrBank     = document.getElementById('utrBank');
  var utrBankFB   = document.getElementById('utrBankFeedback');
  var utrBankMsg  = document.getElementById('utrBankMsg');
  var utrBankCtr  = document.getElementById('utrBankCounter');
  if (utrBank) {
    utrBank.addEventListener('input', function () {
      var cleaned = this.value.replace(/[^A-Za-z0-9]/g, '');
      if (this.value !== cleaned) this.value = cleaned;
      applyUTRFeedback(this, utrBankFB, utrBankMsg, utrBankCtr, this.value);
    });
    utrBank.addEventListener('blur', function () {
      if (this.value.trim()) applyUTRFeedback(this, utrBankFB, utrBankMsg, utrBankCtr, this.value);
    });
  }
})();

// ── Submit handler ────────────────────────────────────────────────────
function prepareAndConfirm() {
  var ref = '', method = '';

  if (_activeMethod === 'upi') {
    ref    = (document.getElementById('utrUpi') || {}).value || '';
    ref    = ref.trim();
    method = (document.querySelector('[name="payment_method_upi"]:checked') || {}).value || '';

    // UPI-specific checks
    if (!method) {
      showToast('⚠️ Please select the UPI app you used.', true);
      return;
    }

    var utrResult = validateUTR(ref);
    if (!utrResult.ok) {
      var el = document.getElementById('utrUpi');
      if (el) { el.focus(); el.classList.add('utr-error'); el.classList.remove('utr-valid'); }
      var fb  = document.getElementById('utrUpiFeedback');
      var msg = document.getElementById('utrUpiMsg');
      var ctr = document.getElementById('utrUpiCounter');
      if (fb && msg && ctr) applyUTRFeedback(el, fb, msg, ctr, ref);
      showToast('⚠️ ' + utrResult.msg, true);
      return;
    }

  } else if (_activeMethod === 'bank') {
    ref    = (document.getElementById('utrBank') || {}).value || '';
    ref    = ref.trim();
    method = 'bank_transfer';

    var utrResult = validateUTR(ref);
    if (!utrResult.ok) {
      var el = document.getElementById('utrBank');
      if (el) { el.focus(); el.classList.add('utr-error'); el.classList.remove('utr-valid'); }
      var fb  = document.getElementById('utrBankFeedback');
      var msg = document.getElementById('utrBankMsg');
      var ctr = document.getElementById('utrBankCounter');
      if (fb && msg && ctr) applyUTRFeedback(el, fb, msg, ctr, ref);
      showToast('⚠️ ' + utrResult.msg, true);
      return;
    }
  }

  // All valid — set hidden fields and show confirm modal
  document.getElementById('finalMethod').value = method;
  var existing = document.querySelector('[name="payment_ref"]');
  if (existing) {
    existing.value = ref;
  } else {
    var ri = document.createElement('input');
    ri.type = 'hidden'; ri.name = 'payment_ref'; ri.value = ref;
    document.getElementById('payForm').appendChild(ri);
  }
  document.getElementById('confirmModal').style.display = 'flex';
}

  // ── Utility: copy UPI ID ─────────────────────────────────────────
  function copyUPI() {
    var text = document.getElementById('upiIdEl').textContent.trim();
    var msg  = document.getElementById('upiCopyMsg');
    navigator.clipboard.writeText(text).then(function(){
      msg.textContent = '✓ Copied to clipboard!';
      document.getElementById('upiIdEl').style.background = '#dcfce7';
      setTimeout(function(){ msg.textContent=''; document.getElementById('upiIdEl').style.background='#fff'; }, 2500);
    }).catch(function(){
      var ta = document.createElement('textarea');
      ta.value = text; document.body.appendChild(ta); ta.select();
      document.execCommand('copy'); document.body.removeChild(ta);
      msg.textContent = '✓ Copied!';
      setTimeout(function(){ msg.textContent=''; }, 2000);
    });
  }

  function copyText(el) {
    var text = el.textContent.trim();
    navigator.clipboard.writeText(text).then(function(){
      var orig = el.textContent;
      el.textContent = '✓ Copied!'; el.style.color = '#16a34a';
      setTimeout(function(){ el.textContent=orig; el.style.color=''; }, 2000);
    }).catch(function(){});
  }

  function showToast(msg, isError) {
    var t = document.createElement('div');
    t.textContent = msg;
    t.style.cssText = 'position:fixed;bottom:24px;left:50%;transform:translateX(-50%);background:'+(isError?'#dc2626':'#16a34a')+';color:#fff;padding:13px 22px;border-radius:12px;font-size:0.88rem;font-weight:600;z-index:999999;box-shadow:0 8px 24px rgba(0,0,0,.25);max-width:90vw;text-align:center';
    document.body.appendChild(t);
    setTimeout(function(){ t.remove(); }, 5000);
  }

  document.getElementById('confirmModal').addEventListener('click', function(e){ if(e.target===this) this.style.display='none'; });
  </script>

<?php elseif (!isLoggedIn()): ?>
  <div class="dm-bg-white" style="text-align:center;background:#fff;border:1px solid var(--border);border-radius:20px;padding:48px 32px">
    <div style="font-size:2.5rem;margin-bottom:14px">🔐</div>
    <div style="font-size:1.2rem;font-weight:700;margin-bottom:8px">Login Required</div>
    <p style="color:var(--ink-muted);margin-bottom:24px">Please log in to subscribe to this membership.</p>
    <a href="<?= SITE_URL ?>/login.php?redirect=<?= urlencode('membership-checkout.php?author='.$author_id) ?>" class="btn btn-primary">Login to Continue →</a>
  </div>

<?php else: ?>
  <!-- ── STEP 1: PLAN CARD ── -->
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
  <div class="dm-bg-white" style="display:flex;align-items:center;gap:14px;margin-top:20px;padding:18px 20px;background:#fff;border:1.5px solid #e8e4de;border-radius:16px;box-shadow:0 2px 10px rgba(0,0,0,0.06)">
    <div style="width:48px;height:48px;border-radius:50%;overflow:hidden;background:#d4e8c8;display:flex;align-items:center;justify-content:center;font-size:1.25rem;font-weight:700;color:#3a6b3a;flex-shrink:0;border:2px solid #b8d9a8">
      <?php if ($author['profile_image']): ?><img src="<?= UPLOADS_URL . htmlspecialchars($author['profile_image']) ?>" style="width:100%;height:100%;object-fit:cover"><?php else: ?><?= strtoupper(substr($author['name'],0,1)) ?><?php endif; ?>
    </div>
    <div style="min-width:0">
      <div class="dm-author-name" style="font-weight:700;font-size:0.95rem;color:#1a1a1a;margin-bottom:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= htmlspecialchars($author['name']) ?></div>
      <div class="dm-author-bio" style="font-size:0.78rem;color:#6b6b6b;line-height:1.5;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical"><?= htmlspecialchars(substr($author['bio'] ?? 'Content Creator', 0, 80)) ?></div>
    </div>
  </div>
<?php endif; ?>

</div>
<?php require_once 'includes/footer.php'; ?>