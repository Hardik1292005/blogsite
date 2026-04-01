<?php
require_once __DIR__ . '/../config/database.php';
if (!isAdmin()) { echo "Admin only."; exit; }

echo "<pre style='font-family:monospace;padding:24px;background:#1e1e2e;color:#cdd6f4;margin:20px auto;max-width:700px;border-radius:12px'>";
echo "=== Settings Table (SMTP keys) ===\n\n";

$r = $conn->query("SELECT `key`, `value` FROM settings WHERE `key` LIKE 'smtp%' OR `key` = 'newsletter_auto_send' ORDER BY `key`");
if ($r && $r->num_rows > 0) {
    while ($row = $r->fetch_assoc()) {
        $val = ($row['key'] === 'smtp_pass') ? str_repeat('*', strlen($row['value'])) : $row['value'];
        echo str_pad($row['key'], 25) . " = " . ($val ?: '(empty)') . "\n";
    }
} else {
    echo "NO SMTP keys found in settings table!\n";
    echo "This means the save is not working.\n";
}

echo "\n=== Last MySQL Error ===\n";
echo $conn->error ?: 'none';

echo "\n\n=== Test Manual INSERT ===\n";
$result = $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('smtp_test_key','test_value') ON DUPLICATE KEY UPDATE `value`='test_value'");
echo "Insert result: " . ($result ? 'SUCCESS' : 'FAILED: ' . $conn->error) . "\n";
$conn->query("DELETE FROM settings WHERE `key`='smtp_test_key'");

echo "</pre>";
