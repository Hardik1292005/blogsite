<?php
require_once 'config/database.php';

// Ensure unsubscribe_token column exists
$conn->query("ALTER TABLE newsletter ADD COLUMN IF NOT EXISTS unsubscribe_token VARCHAR(64) DEFAULT NULL");
$conn->query("ALTER TABLE newsletter ADD COLUMN IF NOT EXISTS unsubscribed_at DATETIME DEFAULT NULL");

// Generate tokens for any rows missing one
$conn->query("UPDATE newsletter SET unsubscribe_token = MD5(CONCAT(email, id, 'blogsite_unsub')) WHERE unsubscribe_token IS NULL");

$token   = trim($_GET['token'] ?? '');
$done    = false;
$error   = false;
$email   = '';

if ($token) {
    $safe = $conn->real_escape_string($token);
    $row  = $conn->query("SELECT id, email FROM newsletter WHERE unsubscribe_token='$safe' AND unsubscribed_at IS NULL")->fetch_assoc();

    if ($row) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['confirm'] ?? '') === '1') {
            $conn->query("DELETE FROM newsletter WHERE id=" . (int)$row['id']);
            $done  = true;
            $email = $row['email'];
        } else {
            $email = $row['email'];
        }
    } else {
        // Already unsubscribed or invalid token
        $already = $conn->query("SELECT email FROM newsletter WHERE unsubscribe_token='$safe'")->fetch_assoc();
        if ($already) {
            $done  = true;
            $email = $already['email'];
        } else {
            $error = true;
        }
    }
} else {
    $error = true;
}

$page_title = 'Unsubscribe';
require_once 'includes/header.php';
?>

<section style="min-height:60vh;display:flex;align-items:center;justify-content:center;padding:60px 16px">
  <div style="max-width:480px;width:100%;text-align:center">

    <?php if ($done): ?>
      <!-- Success -->
      <div style="font-size:3rem;margin-bottom:16px">✅</div>
      <h1 style="font-size:1.6rem;font-weight:700;margin-bottom:12px">You've been unsubscribed</h1>
      <p style="color:var(--ink-muted);margin-bottom:28px">
        <strong><?= htmlspecialchars($email) ?></strong> has been removed from our newsletter.<br>
        You won't receive any more emails from us.
      </p>
      <a href="<?= SITE_URL ?>/" class="btn btn-primary">← Back to <?= siteName() ?></a>

    <?php elseif ($error): ?>
      <!-- Invalid link -->
      <div style="font-size:3rem;margin-bottom:16px">❌</div>
      <h1 style="font-size:1.6rem;font-weight:700;margin-bottom:12px">Invalid link</h1>
      <p style="color:var(--ink-muted);margin-bottom:28px">This unsubscribe link is invalid or has already been used.</p>
      <a href="<?= SITE_URL ?>/" class="btn btn-outline">← Go Home</a>

    <?php else: ?>
      <!-- Confirmation step -->
      <div style="font-size:3rem;margin-bottom:16px">📧</div>
      <h1 style="font-size:1.6rem;font-weight:700;margin-bottom:12px">Unsubscribe from newsletter?</h1>
      <p style="color:var(--ink-muted);margin-bottom:8px">
        You're about to unsubscribe <strong><?= htmlspecialchars($email) ?></strong> from<br>
        <strong><?= siteName() ?></strong> newsletter emails.
      </p>
      <p style="color:var(--ink-muted);font-size:0.88rem;margin-bottom:32px">You can always resubscribe from the website.</p>
      <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
        <form method="POST">
          <input type="hidden" name="confirm" value="1">
          <button type="submit" class="btn btn-danger">Yes, unsubscribe me</button>
        </form>
        <a href="<?= SITE_URL ?>/" class="btn btn-outline">No, keep me subscribed</a>
      </div>
    <?php endif; ?>

  </div>
</section>

<?php require_once 'includes/footer.php'; ?>