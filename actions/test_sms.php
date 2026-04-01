<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if (!isAdmin()) { echo json_encode(['ok'=>false,'error'=>'Access denied.']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['ok'=>false]); exit; }

$phone = trim($_POST['phone'] ?? '');
if (!$phone) { echo json_encode(['ok'=>false,'error'=>'No phone number provided.']); exit; }

require_once __DIR__ . '/../includes/sms.php';

$otp    = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
$site   = defined('SITE_NAME') ? siteName() : 'BlogSite';
$result = smsSendOtp($conn, $phone, $otp, $site);

if ($result['ok']) {
    echo json_encode(['ok' => true]);
} elseif (!empty($result['demo'])) {
    echo json_encode(['ok' => false, 'error' => 'Twilio not configured. Demo OTP would be: ' . $otp]);
} else {
    echo json_encode(['ok' => false, 'error' => $result['error'] ?? 'Unknown error.']);
}