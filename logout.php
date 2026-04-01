<?php
// logout.php
require_once 'config/database.php';
$uid_logout = (int)($_SESSION['user_id'] ?? 0);
session_destroy();
?><!DOCTYPE html>
<html>
<head>
<script>
// On logout: do NOT clear user-specific key (preserves their preference for next login)
// Just remove the old shared generic key to prevent cross-user bleed
try { localStorage.removeItem('blogsite-theme'); } catch(e){}
window.location.replace('<?= SITE_URL ?>/login.php');
</script>
</head>
<body></body>
</html>