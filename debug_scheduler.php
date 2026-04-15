<?php
require_once 'config/database.php';

echo "<h2>Scheduler Debug</h2>";
echo "<p><strong>PHP time:</strong> " . date('Y-m-d H:i:s') . " (" . date_default_timezone_get() . ")</p>";

$mysql_now = $conn->query("SELECT NOW() as n")->fetch_assoc()['n'];
echo "<p><strong>MySQL NOW():</strong> $mysql_now</p>";

$tz = $conn->query("SELECT @@session.time_zone as tz")->fetch_assoc()['tz'];
echo "<p><strong>MySQL timezone:</strong> $tz</p>";

$scheduled = $conn->query("SELECT id, title, status, scheduled_at FROM posts WHERE status='scheduled'");
echo "<h3>Scheduled Posts:</h3>";
if ($scheduled->num_rows === 0) {
    echo "<p>No scheduled posts found.</p>";
} else {
    while ($r = $scheduled->fetch_assoc()) {
        $php_now = date('Y-m-d H:i:s');
        $is_due  = ($r['scheduled_at'] <= $php_now) ? '✅ DUE NOW' : '⏳ Not yet';
        echo "<p>ID: {$r['id']} | Title: {$r['title']} | scheduled_at: {$r['scheduled_at']} | $is_due</p>";
    }
}

echo "<hr><h3>Running publishScheduledPosts() now...</h3>";
publishScheduledPosts($conn);
echo "<p>Done. Check posts table now.</p>";

$after = $conn->query("SELECT id, title, status FROM posts ORDER BY id DESC LIMIT 10");
echo "<h3>Recent Posts Status:</h3>";
while ($r = $after->fetch_assoc()) {
    echo "<p>ID: {$r['id']} | {$r['title']} | Status: <strong>{$r['status']}</strong></p>";
}