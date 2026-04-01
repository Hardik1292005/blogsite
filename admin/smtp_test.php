<?php
require_once __DIR__ . '/../config/database.php';
if (!isAdmin()) { echo "Admin only."; exit; }
require_once __DIR__ . '/../includes/mailer.php';

$cfg = getSmtpConfig($conn);
$test_to = $cfg['smtp_user'] ?: $cfg['smtp_from_email'];

echo "<pre style='font-family:monospace;font-size:14px;padding:24px;background:#1e1e2e;color:#cdd6f4;border-radius:12px;margin:32px auto;max-width:700px'>";
echo "🔌 BlogSite SMTP Connection Test\n";
echo str_repeat("─", 40) . "\n";
echo "Host       : " . ($cfg['smtp_host'] ?: '(not set)') . "\n";
echo "Port       : " . ($cfg['smtp_port'] ?: '587') . "\n";
echo "Encryption : " . ($cfg['smtp_encryption'] ?: 'tls') . "\n";
echo "User       : " . ($cfg['smtp_user'] ?: '(not set)') . "\n";
echo "From       : " . ($cfg['smtp_from_name'] ?: siteName()) . " <" . ($cfg['smtp_from_email'] ?: $cfg['smtp_user']) . ">\n";
echo str_repeat("─", 40) . "\n";

if (!$test_to) {
    echo "❌ No SMTP credentials configured.\n   Go to Admin → Settings → Email/SMTP\n";
} else {
    echo "Sending test email to: $test_to\n\n";
    $html = emailTemplate(
        "SMTP Test",
        "Your SMTP is working!",
        "<h2 style='color:#2d4a2d;margin:0 0 16px'>✅ SMTP is working!</h2>
         <p style='color:#4b5563;font-size:15px'>Your BlogSite email settings are correctly configured.<br>Newsletter emails will be delivered successfully.</p>"
    );
    $result = smtpSendEmail($conn, $test_to, 'Admin', '✅ BlogSite SMTP Test', $html);
    if ($result['ok']) {
        echo "✅ SUCCESS! Test email sent to $test_to\n";
        echo "   Check your inbox.\n";
    } else {
        echo "❌ FAILED: " . $result['error'] . "\n";
        echo "\n💡 Common fixes:\n";
        echo "   • Gmail: use App Password, not your account password\n";
        echo "   • Gmail: enable 2FA first, then create App Password at myaccount.google.com/apppasswords\n";
        echo "   • Port 587 + TLS is the most reliable setting\n";
    }
}
echo "\n" . str_repeat("─", 40) . "\n";
echo "</pre>";