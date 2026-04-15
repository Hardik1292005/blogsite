<?php
/**
 * notify.php — Centralized notification creator
 *
 * ROOT CAUSE OF "5 hr ago" BUG (now fixed):
 *   notify() previously used MySQL's NOW() which depends on MySQL's SESSION
 *   timezone. database.php sets it with  SET time_zone = '+05:30'  but
 *   mysqli::query() returns false on failure — it does NOT throw — so the
 *   try/catch in database.php cannot detect a failed SET. If MySQL silently
 *   ignores the SET (e.g., old XAMPP build, missing tz tables), NOW() returns
 *   UTC while PHP + timeAgo() treat the stored string as IST → exactly
 *   5 h 30 min wrong ("just now" shows as "5 hr ago").
 *
 * FIX:
 *   Use PHP's  date('Y-m-d H:i:s')  which ALWAYS produces a string in the
 *   PHP-configured timezone (Asia/Kolkata, set in database.php). This makes
 *   the timestamp completely independent of MySQL's session timezone.
 */

if (!function_exists('notify')) {
    function notify($conn, $user_id, $type, $title, $message, $link = '') {
        if (!$user_id || !$conn) return;

        $uid = (int)$user_id;
        $t   = $conn->real_escape_string($type);
        $ti  = $conn->real_escape_string($title);
        $msg = $conn->real_escape_string($message);
        $lnk = $conn->real_escape_string($link);

        // ── KEY FIX ────────────────────────────────────────────────────────────
        // date() uses PHP's configured timezone (Asia/Kolkata via database.php).
        // This is reliable regardless of whether MySQL's SET time_zone succeeded.
        // Using NOW() here caused the "5 hr ago" bug because NOW() depended on
        // MySQL's session timezone which could silently remain at UTC.
        // ──────────────────────────────────────────────────────────────────────
        $now = date('Y-m-d H:i:s');

        // Ensure the link column exists before every insert (safe to call repeatedly)
        $conn->query("ALTER TABLE user_notifications ADD COLUMN IF NOT EXISTS link VARCHAR(500) DEFAULT NULL");

        $conn->query("INSERT INTO user_notifications
            (user_id, type, title, message, is_read, created_at, link)
            VALUES ($uid, '$t', '$ti', '$msg', 0, '$now', '$lnk')");
    }
}

// ── Notify all admins about a site-level event ────────────────────────────────
// $exclude_uid — skip this user to avoid duplicates when they already got
// a direct notification via notify().
if (!function_exists('notifyAdmins')) {
    function notifyAdmins($conn, $type, $title, $message, $link = '', $exclude_uid = 0) {
        $admins = $conn->query("SELECT id FROM users WHERE role IN ('admin','editor') AND is_blocked=0");
        if (!$admins) return;
        $skip = (int)$exclude_uid;
        while ($a = $admins->fetch_assoc()) {
            if ($skip && (int)$a['id'] === $skip) continue;
            notify($conn, $a['id'], $type, $title, $message, $link);
        }
    }
}