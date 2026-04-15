<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}

// ── Login required — guests cannot subscribe ─────────────────────────
if (!isLoggedIn()) {
    echo json_encode([
        'success'  => false,
        'message'  => 'Please log in to subscribe to the newsletter.',
        'login_required' => true,
    ]);
    exit;
}

// Force registered email — no substitution allowed
$user_row   = $conn->query("SELECT email FROM users WHERE id=".(int)$_SESSION['user_id'])->fetch_assoc();
$user_email = $user_row['email'] ?? '';
$submitted  = trim($_POST['email'] ?? '');

// Reject if a different email was somehow submitted
if ($submitted !== '' && strtolower($submitted) !== strtolower($user_email)) {
    echo json_encode(['success' => false, 'message' => 'You can only subscribe with your registered email address.']);
    exit;
}

$email = filter_var($user_email, FILTER_VALIDATE_EMAIL);

if (!$email) {
    echo json_encode(['success' => false, 'message' => 'Please enter a valid email address.']);
    exit;
}

$safe   = $conn->real_escape_string($email);
$exists = $conn->query("SELECT id FROM newsletter WHERE email='$safe'")->num_rows;
if ($exists) {
    echo json_encode(['success' => false, 'message' => 'You\'re already subscribed! 🎉']);
    exit;
}

$conn->query("INSERT INTO newsletter (email) VALUES ('$safe')");

// Notify all admins about new newsletter subscriber
try {
    require_once __DIR__ . '/../includes/notify.php';
    notifyAdmins($conn, 'new_newsletter',
        '📧 New Newsletter Subscriber',
        $email . ' just subscribed to the newsletter',
        SITE_URL . '/admin/newsletter.php'
    );
} catch (Exception $e) {}

echo json_encode(['success' => true, 'message' => 'Thank you for subscribing! 🌿 Welcome aboard.']);