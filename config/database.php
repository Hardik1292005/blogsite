<?php
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_USER', getenv('DB_USERNAME') ?: 'root');
define('DB_PASS', getenv('DB_PASSWORD') ?: '');
define('DB_NAME', getenv('DB_NAME') ?: 'blogsite');

define('SITE_URL', getenv('SITE_URL') ?: 'http://localhost/blogsite');
define('SITE_PATH', dirname(__DIR__));
define('SITE_NAME', 'BlogSite');
define('UPLOADS_DIR', dirname(__DIR__) . '/uploads/');
define('UPLOADS_URL', SITE_URL . '/uploads/');

$conn = new mysqli(
    DB_HOST,
    DB_USER,
    DB_PASS,
    DB_NAME,
    (int)(getenv('DB_PORT') ?: 3306)
);
if ($conn->connect_error) {
    die(json_encode(['error' => 'Database connection failed: ' . $conn->connect_error]));
}
$conn->set_charset("utf8mb4");
mb_internal_encoding('UTF-8');

date_default_timezone_set('Asia/Kolkata');

try {
    $__tz     = new DateTimeZone(date_default_timezone_get());
    $__dt     = new DateTime('now', $__tz);
    $__offset = $__dt->format('P');
    $conn->query("SET time_zone = '" . $conn->real_escape_string($__offset) . "'");
    unset($__tz, $__dt, $__offset);
} catch (Exception $__e) { unset($__e); }

$conn->query("CREATE TABLE IF NOT EXISTS _migrations (name VARCHAR(100) PRIMARY KEY)");

if (!$conn->query("SELECT 1 FROM _migrations WHERE name='fix_liked_at_utc'")->num_rows) {
    $conn->query("UPDATE post_likes SET liked_at = DATE_ADD(liked_at, INTERVAL 330 MINUTE)
                  WHERE liked_at IS NOT NULL AND liked_at < DATE_SUB(NOW(), INTERVAL 4 HOUR)
                    AND liked_at > '2020-01-01 00:00:00'");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('fix_liked_at_utc')");
}

if (!$conn->query("SELECT 1 FROM _migrations WHERE name='remove_dup_new_application_notifs'")->num_rows) {
    $conn->query("DELETE FROM user_notifications WHERE type='new_application'");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('remove_dup_new_application_notifs')");
}

$_mig_now = date('Y-m-d H:i:s');
if (!$conn->query("SELECT 1 FROM _migrations WHERE name='fix_all_utc_notifs_v2'")->num_rows) {
    $conn->query("ALTER TABLE user_notifications ADD COLUMN IF NOT EXISTS link VARCHAR(500) DEFAULT NULL");
    $_mn = $conn->real_escape_string($_mig_now);
    $conn->query("UPDATE user_notifications SET created_at = DATE_ADD(created_at, INTERVAL 330 MINUTE)
        WHERE created_at IS NOT NULL AND created_at > '2020-01-01 00:00:00'
          AND DATE_ADD(created_at, INTERVAL 330 MINUTE) <= '$_mn'");
    $conn->query("UPDATE admin_notif_seen SET seen_at = DATE_ADD(seen_at, INTERVAL 330 MINUTE)
        WHERE seen_at > '1970-01-01 00:00:01'
          AND DATE_ADD(seen_at, INTERVAL 330 MINUTE) <= '$_mn'");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('fix_all_utc_notifs_v2')");
    unset($_mn);
}
unset($_mig_now);

// One-time cleanup: remove legacy staff->subscriber follow relationships.
if (!$conn->query("SELECT 1 FROM _migrations WHERE name='cleanup_staff_following_subscribers_v1'")->num_rows) {
    $_has_users   = $conn->query("SHOW TABLES LIKE 'users'");
    $_has_follows = $conn->query("SHOW TABLES LIKE 'author_follows'");
    if ($_has_users && $_has_users->num_rows > 0 && $_has_follows && $_has_follows->num_rows > 0) {
        $conn->query("
            DELETE af
            FROM author_follows af
            INNER JOIN users follower ON follower.id = af.follower_id
            INNER JOIN users target ON target.id = af.following_id
            WHERE follower.role IN ('admin','editor','author')
              AND target.role = 'subscriber'
        ");
        $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('cleanup_staff_following_subscribers_v1')");
    }
    unset($_has_users, $_has_follows);
}

// ── One-time migration: add scheduled status + columns to posts table ─────────
if (!$conn->query("SELECT 1 FROM _migrations WHERE name='posts_add_scheduled_support_v1'")->num_rows) {
    // Widen the enum to include 'scheduled'
    $conn->query("ALTER TABLE posts
        MODIFY COLUMN status ENUM('draft','published','scheduled') DEFAULT 'draft'");
    // Add scheduled_at if missing
    $conn->query("ALTER TABLE posts
        ADD COLUMN IF NOT EXISTS scheduled_at DATETIME DEFAULT NULL");
    // Add featured if missing
    $conn->query("ALTER TABLE posts
        ADD COLUMN IF NOT EXISTS featured TINYINT(1) DEFAULT 0");
    // Add likes if missing
    $conn->query("ALTER TABLE posts
        ADD COLUMN IF NOT EXISTS likes INT DEFAULT 0");
    $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('posts_add_scheduled_support_v1')");
}

// ════════════════════════════════════════════════════════════════════════════════
// ROLLING UTC→IST CORRECTION
// ════════════════════════════════════════════════════════════════════════════════
$_now_ist = date('Y-m-d H:i:s');

$conn->query("
    UPDATE user_notifications
    SET    created_at = DATE_ADD(created_at, INTERVAL 330 MINUTE)
    WHERE  created_at > DATE_SUB('$_now_ist', INTERVAL 8 HOUR)
      AND  created_at IS NOT NULL
      AND  DATE_ADD(created_at, INTERVAL 330 MINUTE) <= '$_now_ist'
");

$conn->query("
    UPDATE admin_notif_seen
    SET    seen_at = DATE_ADD(seen_at, INTERVAL 330 MINUTE)
    WHERE  seen_at > DATE_SUB('$_now_ist', INTERVAL 8 HOUR)
      AND  seen_at > '1970-01-01 00:00:01'
      AND  DATE_ADD(seen_at, INTERVAL 330 MINUTE) <= '$_now_ist'
");

unset($_now_ist);

// ── Core tables ───────────────────────────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS `categories` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,`name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL UNIQUE,`description` TEXT DEFAULT NULL,
    `color` VARCHAR(20) DEFAULT '#87AE73',`icon` VARCHAR(50) DEFAULT '📁',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,`name` VARCHAR(100) NOT NULL,
    `email` VARCHAR(150) NOT NULL UNIQUE,`password` VARCHAR(255) NOT NULL,
    `role` ENUM('subscriber','author','editor','admin') DEFAULT 'subscriber',
    `bio` TEXT DEFAULT NULL,`profile_image` VARCHAR(255) DEFAULT NULL,
    `cover_image` VARCHAR(255) DEFAULT NULL,`is_blocked` TINYINT(1) DEFAULT 0,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `posts` (
    `id`              INT AUTO_INCREMENT PRIMARY KEY,
    `author_id`       INT          DEFAULT NULL,
    `category_id`     INT          DEFAULT NULL,
    `title`           VARCHAR(255) NOT NULL,
    `slug`            VARCHAR(255) NOT NULL UNIQUE,
    `content`         LONGTEXT     DEFAULT NULL,
    `excerpt`         TEXT         DEFAULT NULL,
    `featured_image`  VARCHAR(255) DEFAULT NULL,
    `status`          ENUM('draft','published','scheduled') DEFAULT 'draft',
    `featured`        TINYINT(1)   DEFAULT 0,
    `is_members_only` TINYINT(1)   DEFAULT 0,
    `views`           INT          DEFAULT 0,
    `likes`           INT          DEFAULT 0,
    `scheduled_at`    DATETIME     DEFAULT NULL,
    `created_at`      DATETIME     DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `comments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,`post_id` INT NOT NULL,
    `user_id` INT DEFAULT NULL,`guest_name` VARCHAR(100) DEFAULT NULL,
    `guest_email` VARCHAR(150) DEFAULT NULL,`comment` TEXT NOT NULL,
    `status` ENUM('approved','pending','rejected') DEFAULT 'approved',
    `likes` INT DEFAULT 0,`parent_id` INT DEFAULT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `tags` (`id` INT AUTO_INCREMENT PRIMARY KEY,`name` VARCHAR(100) NOT NULL,`slug` VARCHAR(100) NOT NULL UNIQUE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS `post_tags` (`post_id` INT NOT NULL,`tag_id` INT NOT NULL,PRIMARY KEY(`post_id`,`tag_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS `newsletter` (`id` INT AUTO_INCREMENT PRIMARY KEY,`email` VARCHAR(150) NOT NULL UNIQUE,`subscribed_at` DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS `saved_posts` (`id` INT AUTO_INCREMENT PRIMARY KEY,`user_id` INT NOT NULL,`post_id` INT NOT NULL,`saved_at` DATETIME DEFAULT CURRENT_TIMESTAMP,UNIQUE KEY `uniq_save`(`user_id`,`post_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS `post_likes` (`id` INT AUTO_INCREMENT PRIMARY KEY,`post_id` INT NOT NULL,`user_id` INT DEFAULT NULL,`liked_at` DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `comment_likes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `comment_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_user_comment` (`comment_id`, `user_id`),
    KEY `idx_comment_id` (`comment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$_col = $conn->query("SHOW COLUMNS FROM `categories` LIKE 'icon'");
if ($_col && $_col->num_rows === 0) {
    $conn->query("ALTER TABLE categories ADD COLUMN `icon` VARCHAR(50) CHARACTER SET utf8mb4 DEFAULT '📁' AFTER `color`");
} else {
    $conn->query("ALTER TABLE categories MODIFY COLUMN `icon` VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT '📁'");
}
unset($_col);

$conn->query("CREATE TABLE IF NOT EXISTS `settings` (`key` VARCHAR(100) NOT NULL,`value` TEXT DEFAULT NULL,PRIMARY KEY(`key`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

if (!$conn->query("SELECT value FROM `settings` WHERE `key`='cat_icon_defaults_applied'")->fetch_assoc()) {
    $icon_map = ['technology'=>'💻','tech'=>'💻','marketing'=>'📣','design'=>'🎨','business'=>'💼','lifestyle'=>'🌿','finance'=>'💰','health'=>'❤️','travel'=>'✈️','food'=>'🍕','science'=>'🔬','education'=>'🎓','sports'=>'🏆','music'=>'🎵','photography'=>'📸','fashion'=>'👗','gaming'=>'🎮','news'=>'📰','politics'=>'🌍','shayri'=>'📖','poetry'=>'📖'];
    $cats_q = $conn->query("SELECT id, slug FROM categories WHERE `icon` IS NULL OR `icon`='' OR `icon`='📁'");
    if ($cats_q) {
        while ($ec = $cats_q->fetch_assoc()) {
            $slug = strtolower(trim($ec['slug'])); $icon = '📁';
            foreach ($icon_map as $key => $em) { if (strpos($slug,$key)!==false){$icon=$em;break;} }
            $conn->query("UPDATE categories SET `icon`='".$conn->real_escape_string($icon)."' WHERE id=".(int)$ec['id']);
        }
    }
    $conn->query("INSERT IGNORE INTO `settings`(`key`,`value`) VALUES('cat_icon_defaults_applied','1')");
}

foreach (['social_twitter'=>'','social_linkedin'=>'','social_github'=>'','social_instagram'=>'','social_youtube'=>'','social_rss'=>'','nav_show_home'=>'1','nav_show_blog'=>'1','nav_show_contact'=>'1','nav_show_about'=>'0','nav_max_categories'=>'4','nav_cat_order'=>'','nav_custom_links'=>'','nav_cat_hidden'=>''] as $k=>$v) {
    $conn->query("INSERT IGNORE INTO `settings`(`key`,`value`) VALUES('".$conn->real_escape_string($k)."','".$conn->real_escape_string($v)."')");
}

if (session_status() === PHP_SESSION_NONE) session_start();

/** Whether the current viewer has already liked this comment */
function commentViewerHasLiked($conn, $comment_id) {
    $cid = (int)$comment_id;
    if ($cid < 1) return false;
    if (isLoggedIn()) {
        $uid = (int)$_SESSION['user_id'];
        $r = $conn->query("SELECT 1 FROM comment_likes WHERE comment_id=$cid AND user_id=$uid LIMIT 1");
        return $r && $r->num_rows > 0;
    }
    return !empty($_SESSION['liked_comment_' . $cid]);
}

function isLoggedIn() { return isset($_SESSION['user_id']); }
function isAdmin()    { return isset($_SESSION['role']) && $_SESSION['role']==='admin'; }
function isEditor()   { return isset($_SESSION['role']) && in_array($_SESSION['role'],['admin','editor']); }
function isAuthor()   { return isset($_SESSION['role']) && in_array($_SESSION['role'],['admin','editor','author']); }
function redirect($url) { header('Location: '.$url); exit; }
function sanitize($conn,$data) { return $conn->real_escape_string(strip_tags(trim($data))); }

function timeAgo($datetime) {
    if (!$datetime || $datetime==='0000-00-00 00:00:00') return '';
    try {
        $tz=new DateTimeZone(date_default_timezone_get());
        $now=new DateTime('now',$tz); $past=new DateTime($datetime,$tz);
        $diff=max(0,$now->getTimestamp()-$past->getTimestamp());
    } catch(Exception $e){return '';}
    return _secondsToAgo($diff);
}

function _secondsToAgo(int $s): string {
    if($s<60)    return 'just now';
    if($s<3600)  return floor($s/60).' min ago';
    if($s<86400) return floor($s/3600).' hr ago';
    $d=floor($s/86400);
    if($d===1)   return 'yesterday';
    if($d<7)     return $d.' days ago';
    if($d<30)    return floor($d/7).' week'.(floor($d/7)===1?'':'s').' ago';
    if($d<365)   return floor($d/30).' month'.(floor($d/30)===1?'':'s').' ago';
    return floor($d/365).' year'.(floor($d/365)===1?'':'s').' ago';
}

function readingTime($content){return ceil(str_word_count(strip_tags($content))/200).' min read';}
function generateSlug($title){return strtolower(trim(preg_replace('/[^a-zA-Z0-9-]+/','-',$title),'-'));}
function csrfToken(){if(!isset($_SESSION['csrf_token']))$_SESSION['csrf_token']=bin2hex(random_bytes(32));return $_SESSION['csrf_token'];}
function verifyCsrf($token){return isset($_SESSION['csrf_token'])&&hash_equals($_SESSION['csrf_token'],$token);}

function getSetting($conn,$key,$default=''){
    $k=$conn->real_escape_string($key);
    $r=$conn->query("SELECT `value` FROM `settings` WHERE `key`='$k'");
    if($r&&$r->num_rows>0)return $r->fetch_assoc()['value'];
    return $default;
}

$_db_site_name=getSetting($conn,'site_name','');
$GLOBALS['_SITE_NAME']=$_db_site_name!==''?$_db_site_name:SITE_NAME;
unset($_db_site_name);

if(!function_exists('siteName')){function siteName(){return $GLOBALS['_SITE_NAME'];}}

if(!function_exists('frameRedirect')){
    function frameRedirect($url){
        $url=preg_replace('/([?&])_frame=1(&|$)/','$1',$url);
        $url=rtrim($url,'?&');
        header('Location: '.$url);exit;
    }
}

// ════════════════════════════════════════════════════════════════════════════════
// AUTO-PUBLISH SCHEDULED POSTS
//
// This function is called on every page load from includes/header.php.
// It finds all posts where:
//   • status = 'scheduled'
//   • scheduled_at <= NOW()  (the scheduled time has passed)
// and publishes them immediately.
//
// Newsletter auto-send is fired once per post, guarded by a _migrations lock
// so a post can never trigger more than one newsletter broadcast even if
// two simultaneous page requests both catch it at the same second.
//
// Why on-request instead of cron?
//   XAMPP / shared hosting often has no cron access. On-request publishing
//   means the post goes live the moment the next visitor loads any page
//   after the scheduled time — typically within seconds on an active site.
//   On XAMPP (local dev) the author themselves trigger it by refreshing.
// ════════════════════════════════════════════════════════════════════════════════
function publishScheduledPosts($conn) {
    // Use PHP time (guaranteed IST from date_default_timezone_set)
    $now = date('Y-m-d H:i:s');

    // Compare using PHP $now string, NOT MySQL NOW() which may be UTC
    $count_q = $conn->query("
        SELECT COUNT(*) AS c FROM posts
        WHERE status = 'scheduled'
          AND scheduled_at IS NOT NULL
          AND scheduled_at <= '$now'
    ");
    if (!$count_q || (int)$count_q->fetch_assoc()['c'] === 0) return;

    // Fetch due posts
    $due = $conn->query("
        SELECT id, title, excerpt
        FROM posts
        WHERE status = 'scheduled'
          AND scheduled_at IS NOT NULL
          AND scheduled_at <= '$now'
    ");

    if (!$due) return;

    // Ensure newsletter_sends table exists
    $conn->query("CREATE TABLE IF NOT EXISTS newsletter_sends (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        post_id      INT          DEFAULT NULL,
        subject      VARCHAR(255) NOT NULL,
        sent_count   INT          DEFAULT 0,
        failed_count INT          DEFAULT 0,
        sent_at      DATETIME     DEFAULT CURRENT_TIMESTAMP
    )");

    while ($post = $due->fetch_assoc()) {
        $id = (int)$post['id'];

        // Atomic publish
        $conn->query("UPDATE posts
                      SET status = 'published', scheduled_at = NULL, updated_at = '$now'
                      WHERE id = $id AND status = 'scheduled'");

        if ($conn->affected_rows < 1) continue;

        // Newsletter auto-send guard
        $nl_lock = 'newsletter_sent_for_post_' . $id;
        $already = $conn->query(
            "SELECT 1 FROM _migrations WHERE name='$nl_lock' LIMIT 1"
        )->num_rows;

        if (!$already && getSetting($conn, 'newsletter_auto_send') === '1') {
            $conn->query("INSERT IGNORE INTO _migrations (name) VALUES ('$nl_lock')");

            try {
                $mailer_path = __DIR__ . '/../includes/mailer.php';
                if (!function_exists('newsletterBroadcast') && file_exists($mailer_path)) {
                    require_once $mailer_path;
                }

                if (function_exists('newsletterBroadcast')) {
                    $sub_count = (int)$conn->query(
                        "SELECT COUNT(*) c FROM newsletter"
                    )->fetch_assoc()['c'];

                    if ($sub_count > 0) {
                        $np = $conn->query("
                            SELECT p.*, u.name AS author_name, c.name AS cat_name
                            FROM posts p
                            LEFT JOIN users u ON p.author_id = u.id
                            LEFT JOIN categories c ON p.category_id = c.id
                            WHERE p.id = $id
                        ")->fetch_assoc();

                        if ($np) {
                            $html_email = newPostEmailHtml(
                                $np, $np['author_name'], $np['cat_name'], $np['excerpt']
                            );
                            $sent = $failed = 0;
                            newsletterBroadcast(
                                $conn,
                                '📰 New post: ' . $np['title'],
                                $html_email,
                                $sent,
                                $failed
                            );
                            $subj_e = $conn->real_escape_string(
                                '📰 New post: ' . $np['title']
                            );
                            $conn->query("
                                INSERT INTO newsletter_sends
                                    (post_id, subject, sent_count, failed_count)
                                VALUES ($id, '$subj_e', $sent, $failed)
                            ");
                        }
                    }
                }
            } catch (Exception $e) {
                error_log('publishScheduledPosts error (post #'.$id.'): '.$e->getMessage());
            }
        }
    }
}
