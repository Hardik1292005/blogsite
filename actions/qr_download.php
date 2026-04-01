<?php
require_once __DIR__ . '/../config/database.php';
if (!isLoggedIn()) { http_response_code(403); exit; }

$upi_id = trim($_GET['upi'] ?? '');
if (!$upi_id) { http_response_code(400); echo 'Missing UPI ID'; exit; }

// Build the same QR URL used by the frontend
$qr_data = 'upi://pay?pa=' . urlencode($upi_id) . '&pn=' . urlencode('UPI Payment');
$qr_url  = 'https://api.qrserver.com/v1/create-qr-code/?size=600x600&margin=10&ecc=M&data=' . urlencode($qr_data) . '&format=png';

// Fetch server-side (no CORS restriction)
$ch = curl_init($qr_url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_USERAGENT      => 'Mozilla/5.0',
]);
$img  = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!$img || $code !== 200) {
    http_response_code(502);
    echo 'Could not fetch QR image. Please try again.';
    exit;
}

$filename = 'upi-qr-' . preg_replace('/[^a-z0-9_\-]/i', '_', $upi_id) . '.png';
header('Content-Type: image/png');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($img));
header('Cache-Control: no-store');
echo $img;
