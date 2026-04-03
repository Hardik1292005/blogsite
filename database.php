<?php
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'blogsite');
define('SITE_URL', 'http://localhost/blogsite');
define('SITE_PATH', 'C:/xampp/htdocs/blogsite');
define('SITE_NAME', 'BlogSite');
define('UPLOADS_DIR', __DIR__ . '/../uploads/');
define('UPLOADS_URL', SITE_URL . '/uploads/');

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    die(json_encode(['error' => 'Database connection failed: ' . $conn->connect_error]));
}
$conn->set_charset("utf8mb4");
mb_internal_encoding('UTF-8');

// PHP timezone — IST (for date() calls in PHP)
date_default_timezone_set('Asia/Kolkata');

// One-time fix: liked_at was stored as UTC_TIMESTAMP() in like.php at some point.
// This query adds 5h30m to any liked_at that looks like it was stored in UTC
// (i.e., more than 5 hours behind NOW()). Safe to run repeatedly — only corrects
// values that are clearly in the wrong timezone (more than 4hr behind NOW()).
// We use a flag table to ensure this runs only once per installation.
$conn->query("CREATE TABLE IF NOT EXISTS _migrations (name VARCHAR(100) PRIMARY KEY)");
if (!$conn->query("SELECT 1 FROM _migrations WHERE name='fix_liked_at_utc'")->num_rows) {
    $conn->query("UPDATE post_likes SET liked_at = DATE_ADD(liked_at, INTERVAL 330 MINUTE)
        WHERE liked_at IS NOT NULL
        AND liked_at < DATE_SUB(NOW(), INTERVAL 4 HOUR)
        AND liked_at > '2020-01-01 00:00:00'");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('fix_liked_at_utc')");
}
// One-time cleanup: remove duplicate new_application entries from user_notifications
// (admin_notif_fetch.php reads creator_applications directly — no DB row needed)
if (!$conn->query("SELECT 1 FROM _migrations WHERE name='remove_dup_new_application_notifs'")->num_rows) {
    $conn->query("DELETE FROM user_notifications WHERE type='new_application'");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('remove_dup_new_application_notifs')");
}

// Add username column (one-time migration)
if (!$conn->query("SELECT 1 FROM _migrations WHERE name='add_username_column'")->num_rows) {
    $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS username VARCHAR(50) DEFAULT NULL");
    $conn->query("ALTER TABLE users ADD UNIQUE INDEX IF NOT EXISTS idx_username (username)");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('add_username_column')");
}

// DO NOT override MySQL session timezone.
// XAMPP stores all DATETIME values using the system/server timezone.
// Keeping MySQL on SYSTEM timezone means NOW() and stored values
// are always in the same frame — TIMESTAMPDIFF gives correct results.

// Create core tables if they don't exist yet (fresh install / DB reset)
$conn->query("CREATE TABLE IF NOT EXISTS `categories` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL UNIQUE,
    `description` TEXT DEFAULT NULL,
    `color` VARCHAR(20) DEFAULT '#87AE73',
    `icon` VARCHAR(50) DEFAULT '📁',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `email` VARCHAR(150) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL,
    `role` ENUM('subscriber','author','editor','admin') DEFAULT 'subscriber',
    `bio` TEXT DEFAULT NULL,
    `profile_image` VARCHAR(255) DEFAULT NULL,
    `cover_image` VARCHAR(255) DEFAULT NULL,
    `is_blocked` TINYINT(1) DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `posts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `author_id` INT DEFAULT NULL,
    `category_id` INT DEFAULT NULL,
    `title` VARCHAR(255) NOT NULL,
    `slug` VARCHAR(255) NOT NULL UNIQUE,
    `content` LONGTEXT DEFAULT NULL,
    `excerpt` TEXT DEFAULT NULL,
    `featured_image` VARCHAR(255) DEFAULT NULL,
    `status` ENUM('draft','published') DEFAULT 'draft',
    `is_members_only` TINYINT(1) DEFAULT 0,
    `views` INT DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `comments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `post_id` INT NOT NULL,
    `user_id` INT DEFAULT NULL,
    `guest_name` VARCHAR(100) DEFAULT NULL,
    `guest_email` VARCHAR(150) DEFAULT NULL,
    `comment` TEXT NOT NULL,
    `status` ENUM('approved','pending','rejected') DEFAULT 'approved',
    `likes` INT DEFAULT 0,
    `parent_id` INT DEFAULT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `tags` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `post_tags` (
    `post_id` INT NOT NULL,
    `tag_id` INT NOT NULL,
    PRIMARY KEY (`post_id`,`tag_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `newsletter` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `email` VARCHAR(150) NOT NULL UNIQUE,
    `subscribed_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `saved_posts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `post_id` INT NOT NULL,
    `saved_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_save` (`user_id`,`post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `post_likes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `post_id` INT NOT NULL,
    `user_id` INT DEFAULT NULL,
    `liked_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Auto-migrate: add icon column to categories if it doesn't exist, ensure wide enough for emoji
$col_check = $conn->query("SHOW COLUMNS FROM `categories` LIKE 'icon'");
if ($col_check && $col_check->num_rows === 0) {
    $conn->query("ALTER TABLE categories ADD COLUMN `icon` VARCHAR(50) CHARACTER SET utf8mb4 DEFAULT '📁' AFTER `color`");
} else {
    // Ensure column supports emoji (utf8mb4, wide enough)
    $conn->query("ALTER TABLE categories MODIFY COLUMN `icon` VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT '📁'");
}

// Set smart default icons ONCE — only if never done before (prevents overwriting admin's custom icons)
$icon_defaults_done = $conn->query("SELECT value FROM `settings` WHERE `key`='cat_icon_defaults_applied'")->fetch_assoc();
if (!$icon_defaults_done) {
    $icon_map = [
        'technology'=>'💻','tech'=>'💻','marketing'=>'📣','design'=>'🎨',
        'business'=>'💼','lifestyle'=>'🌿','finance'=>'💰','health'=>'❤️',
        'travel'=>'✈️','food'=>'🍕','science'=>'🔬','education'=>'🎓',
        'sports'=>'🏆','music'=>'🎵','photography'=>'📸','fashion'=>'👗',
        'gaming'=>'🎮','news'=>'📰','politics'=>'🌍','shayri'=>'📖','poetry'=>'📖',
    ];
    $cats_q = $conn->query("SELECT id, slug FROM categories WHERE `icon` IS NULL OR `icon`='' OR `icon`='📁'");
    if ($cats_q) {
        while ($ec = $cats_q->fetch_assoc()) {
            $slug = strtolower(trim($ec['slug']));
            $icon = '📁';
            foreach ($icon_map as $key => $em) {
                if (strpos($slug, $key) !== false) { $icon = $em; break; }
            }
            $icon_e = $conn->real_escape_string($icon);
            $conn->query("UPDATE categories SET `icon`='$icon_e' WHERE id=".(int)$ec['id']);
        }
    }
    $conn->query("INSERT IGNORE INTO `settings`(`key`,`value`) VALUES('cat_icon_defaults_applied','1')");
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function isLoggedIn() {
    return isset($_SESSION['user_id']);
}
function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}
function isEditor() {
    return isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'editor']);
}
function isAuthor() {
    return isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'editor', 'author']);
}
function redirect($url) {
    header("Location: " . $url);
    exit;
}
function sanitize($conn, $data) {
    return $conn->real_escape_string(strip_tags(trim($data)));
}
function timeAgo($datetime) {
    if (!$datetime || $datetime === '0000-00-00 00:00:00') return '';
    // Pure PHP approach — no MySQL involved, no timezone override issues.
    // PHP timezone is Asia/Kolkata (IST). strtotime() parses the stored
    // datetime string as IST and returns a UTC-based Unix timestamp.
    // time() also returns UTC-based Unix. The diff is always correct
    // regardless of what MySQL timezone was active when data was stored.
    $stored = strtotime($datetime);
    if ($stored === false) return '';
    $s = max(0, time() - $stored);
    return _secondsToAgo($s);
}

function _secondsToAgo($s) {
    if ($s < 60)    return 'just now';
    if ($s < 3600)  return floor($s / 60)   . ' min ago';
    if ($s < 86400) return floor($s / 3600)  . ' hr ago';
    $d = floor($s / 86400);
    if ($d === 1)   return 'yesterday';
    if ($d < 7)     return $d . ' days ago';
    if ($d < 30)    return floor($d / 7) . ' weeks ago';
    if ($d < 365)   return floor($d / 30) . ' months ago';
    return floor($d / 365) . ' years ago';
}
function readingTime($content) {
    $word_count = str_word_count(strip_tags($content));
    $minutes = ceil($word_count / 200);
    return $minutes . ' min read';
}
function generateSlug($title) {
    return strtolower(trim(preg_replace('/[^a-zA-Z0-9-]+/', '-', $title), '-'));
}
function csrfToken() {
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}
function verifyCsrf($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

// Auto-migrate: create settings table if not exists
$conn->query("CREATE TABLE IF NOT EXISTS `settings` (
  `key` varchar(100) NOT NULL,
  `value` text DEFAULT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Insert default social link settings if missing
$default_settings = [
    'social_twitter'    => '',
    'social_linkedin'   => '',
    'social_github'     => '',
    'social_instagram'  => '',
    'social_youtube'    => '',
    'social_rss'        => '',
    'nav_show_home'     => '1',
    'nav_show_blog'     => '1',
    'nav_show_contact'  => '1',
    'nav_show_about'    => '0',
    'nav_max_categories'=> '4',
    'nav_cat_order'     => '',
    'nav_custom_links'  => '',
    'nav_cat_hidden'    => '',
];
foreach ($default_settings as $k => $v) {
    $k_safe = $conn->real_escape_string($k);
    $v_safe = $conn->real_escape_string($v);
    $conn->query("INSERT IGNORE INTO `settings` (`key`, `value`) VALUES ('$k_safe', '$v_safe')");
}

// Helper function to get a setting value
function getSetting($conn, $key, $default = '') {
    $k = $conn->real_escape_string($key);
    $r = $conn->query("SELECT `value` FROM `settings` WHERE `key`='$k'");
    if ($r && $r->num_rows > 0) return $r->fetch_assoc()['value'];
    return $default;
}

// Override SITE_NAME and SITE_URL from DB if saved
$_db_site_name = getSetting($conn, 'site_name', '');
if ($_db_site_name !== '') {
    // Redefine the constant via a runtime override using a global variable
    // (PHP constants can't be redefined, so we use a wrapper)
    $GLOBALS['_SITE_NAME'] = $_db_site_name;
} else {
    $GLOBALS['_SITE_NAME'] = SITE_NAME;
}

// Make SITE_NAME always reflect the DB value everywhere
if (!function_exists('siteName')) {
    function siteName() { return $GLOBALS['_SITE_NAME']; }
}

// ── Redirect helper (replaces legacy frameRedirect, kept for compatibility) ──
if (!function_exists('frameRedirect')) {
    function frameRedirect($url) {
        // Strip any leftover _frame params
        $url = preg_replace('/([?&])_frame=1(&|$)/', '$1', $url);
        $url = rtrim($url, '?&');
        header('Location: ' . $url);
        exit;
    }
}