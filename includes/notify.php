<?php
/**
 * notify.php — Centralized notification creator
 * Usage: notify($conn, $user_id, $type, $title, $message, $link = '')
 * 
 * Types: new_like, new_comment, new_follower, new_user, new_newsletter,
 *        new_message, new_application, new_membership, new_payment,
 *        membership_approved, membership_cancelled, role_promoted,
 *        role_rejected, role_demoted
 */

if (!function_exists('notify')) {
    function notify($conn, $user_id, $type, $title, $message, $link = '') {
        if (!$user_id || !$conn) return;
        $uid  = (int)$user_id;
        $t    = $conn->real_escape_string($type);
        $ti   = $conn->real_escape_string($title);
        $msg  = $conn->real_escape_string($message);
        $lnk  = $conn->real_escape_string($link);
        $conn->query("INSERT INTO user_notifications
            (user_id, type, title, message, is_read, created_at, link)
            VALUES ($uid, '$t', '$ti', '$msg', 0, NOW(), '$lnk')");
    }
}

// Notify all admins about a site-level event (new message, new application, new user, new newsletter)
if (!function_exists('notifyAdmins')) {
    function notifyAdmins($conn, $type, $title, $message, $link = '') {
        $admins = $conn->query("SELECT id FROM users WHERE role IN ('admin','editor') AND is_blocked=0");
        if (!$admins) return;
        while ($a = $admins->fetch_assoc()) {
            notify($conn, $a['id'], $type, $title, $message, $link);
        }
    }
}
