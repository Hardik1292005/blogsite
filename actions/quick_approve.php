<?php
/**
 * Quick Approve — secure one-click membership approval via signed token
 * URL: /actions/quick_approve.php?token=XXXX
 */
require_once __DIR__ . '/../config/database.php';

$token  = trim($_GET['token'] ?? '');
$output = $_GET['output'] ?? 'html'; // html or json

if (!$token) {
    respond('error', 'Invalid link.');
}

// Look up token
$t = $conn->real_escape_string($token);
$row = $conn->query("
    SELECT ms.*, mp.author_id, u.name AS subscriber_name, a.name AS author_name
    FROM membership_subscriptions ms
    JOIN membership_plans mp ON mp.author_id = ms.author_id
    JOIN users u ON u.id = ms.subscriber_id
    JOIN users a ON a.id = ms.author_id
    WHERE ms.approve_token = '$t'
    LIMIT 1
")->fetch_assoc();

if (!$row) {
    respond('error', 'This approval link is invalid or has already been used.');
}
if ($row['status'] === 'active') {
    respond('already', 'This membership was already approved.', $row);
}
if (!in_array($row['status'], ['pending'])) {
    respond('error', 'This subscription is ' . $row['status'] . ' — cannot approve.');
}

// ── Approve ──────────────────────────────────────────────────────────────────
$sub_id      = (int)$row['id'];
$sub_uid     = (int)$row['subscriber_id'];
$author_uid  = (int)$row['author_id'];
$author_name = $conn->real_escape_string($row['author_name']);
$sub_name    = $conn->real_escape_string($row['subscriber_name']);

// Expire any currently active subscription for this user-author pair
$conn->query("UPDATE membership_subscriptions SET status='expired', expires_at=NOW()
    WHERE author_id=$author_uid AND subscriber_id=$sub_uid AND status='active' AND id != $sub_id");

$conn->query("
    UPDATE membership_subscriptions
    SET status='active',
        started_at = NOW(),
        expires_at = DATE_ADD(NOW(), INTERVAL 30 DAY),
        approve_token = NULL
    WHERE id = $sub_id
");

// Notify subscriber
$conn->query("
    INSERT INTO user_notifications (user_id, type, title, message, is_read, created_at)
    VALUES ($sub_uid, 'membership_approved', 'Membership Approved! 🌟',
        'Your membership with $author_name has been approved! Enjoy exclusive content.', 0, NOW())
");

respond('success', 'Membership approved successfully!', $row);

// ── Helper ───────────────────────────────────────────────────────────────────
function respond(string $status, string $message, array $row = []) {
    global $output;
    if ($output === 'json') {
        header('Content-Type: application/json');
        echo json_encode(['status' => $status, 'message' => $message]);
        exit;
    }
    // HTML response page
    $icon  = $status === 'success' ? '✅' : ($status === 'already' ? '⭐' : '❌');
    $color = $status === 'error'   ? '#dc2626' : '#16a34a';
    $sub_name   = htmlspecialchars($row['subscriber_name'] ?? '');
    $author_name = htmlspecialchars($row['author_name'] ?? '');
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Quick Approve — <?= defined('SITE_NAME') ? siteName() : 'BlogSite' ?></title>
  <link rel="stylesheet" href="<?= defined('SITE_URL') ? SITE_URL : '' ?>/assets/css/style.css">
  <style>
    body { background:#f3f4f6; display:flex; align-items:center; justify-content:center; min-height:100vh; padding:20px; }
    .card { background:#fff; border-radius:24px; padding:48px 36px; max-width:440px; width:100%; text-align:center; box-shadow:0 20px 60px rgba(0,0,0,0.1); }
    .icon { font-size:3.5rem; margin-bottom:16px; display:block; }
    .title { font-size:1.4rem; font-weight:800; color:#1a1a1a; margin-bottom:8px; }
    .msg { font-size:0.95rem; color:#6b7280; line-height:1.6; margin-bottom:24px; }
    .info-row { display:flex; justify-content:space-between; padding:10px 0; border-bottom:1px solid #f3f4f6; font-size:0.88rem; }
    .info-row:last-child { border-bottom:none; }
    .info-label { color:#6b7280; font-weight:500; }
    .info-val { font-weight:700; color:#1a1a1a; }
    .btn { display:inline-block; margin-top:24px; padding:12px 28px; border-radius:12px; background:#2d5a2d; color:#fff; font-weight:700; text-decoration:none; font-size:0.95rem; }
  </style>
</head>
<body>
  <div class="card">
    <span class="icon"><?= $icon ?></span>
    <div class="title" style="color:<?= $color ?>"><?= $message ?></div>
    <?php if ($sub_name && $author_name): ?>
    <div class="msg">
      <?php if ($status === 'success'): ?>
        <strong><?= $sub_name ?></strong> is now an active member of <strong><?= $author_name ?></strong>'s plan.<br>They have been notified automatically.
      <?php elseif ($status === 'already'): ?>
        <strong><?= $sub_name ?></strong>'s membership was already active.
      <?php endif; ?>
    </div>
    <?php if (!empty($row['payment_ref'])): ?>
    <div style="background:#f9fafb;border-radius:14px;padding:16px;text-align:left;margin-bottom:8px">
      <div class="info-row"><span class="info-label">Member</span><span class="info-val"><?= $sub_name ?></span></div>
      <div class="info-row"><span class="info-label">Amount</span><span class="info-val">₹<?= number_format((float)($row['amount_paid']??0),0) ?></span></div>
      <div class="info-row"><span class="info-label">UTR / Ref</span><span class="info-val" style="font-family:monospace"><?= htmlspecialchars($row['payment_ref']) ?></span></div>
      <div class="info-row"><span class="info-label">Method</span><span class="info-val"><?= htmlspecialchars($row['payment_method'] ?? '—') ?></span></div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    <a href="<?= defined('SITE_URL') ? SITE_URL : '' ?>/admin/membership_admin.php" class="btn">→ Go to Membership Admin</a>
  </div>
</body>
</html><?php
    exit;
}