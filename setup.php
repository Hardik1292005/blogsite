<?php
// Run this file once to set up the database
// Access: http://localhost/blogsite/setup.php
// Then DELETE this file for security

$host = 'localhost';
$user = 'root';
$pass = '';
$dbname = 'blogsite';

$conn = new mysqli($host, $user, $pass);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$sql = "
CREATE DATABASE IF NOT EXISTS `$dbname` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `$dbname`;

CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `email` varchar(150) NOT NULL UNIQUE,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','editor','author','subscriber') DEFAULT 'subscriber',
  `profile_image` varchar(255) DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `bio` text DEFAULT NULL,
  `is_blocked` tinyint(1) DEFAULT 0,
  `email_verified` tinyint(1) DEFAULT 0,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `categories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `slug` varchar(100) NOT NULL UNIQUE,
  `description` text DEFAULT NULL,
  `color` varchar(7) DEFAULT '#87AE73',
  `icon` varchar(20) DEFAULT '📁',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `posts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL UNIQUE,
  `content` longtext NOT NULL,
  `excerpt` text DEFAULT NULL,
  `author_id` int(11) NOT NULL,
  `category_id` int(11) DEFAULT NULL,
  `featured_image` varchar(255) DEFAULT NULL,
  `views` int(11) DEFAULT 0,
  `likes` int(11) DEFAULT 0,
  `status` enum('draft','published','scheduled') DEFAULT 'draft',
  `featured` tinyint(1) DEFAULT 0,
  `is_members_only` tinyint(1) DEFAULT 0,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` text DEFAULT NULL,
  `scheduled_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `author_id` (`author_id`),
  KEY `category_id` (`category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `tags` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `slug` varchar(100) NOT NULL UNIQUE,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `post_tags` (
  `post_id` int(11) NOT NULL,
  `tag_id` int(11) NOT NULL,
  PRIMARY KEY (`post_id`, `tag_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `comments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `post_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `guest_name` varchar(100) DEFAULT NULL,
  `guest_email` varchar(150) DEFAULT NULL,
  `comment` text NOT NULL,
  `parent_id` int(11) DEFAULT NULL,
  `status` enum('pending','approved','rejected') DEFAULT 'pending',
  `likes` int(11) DEFAULT 0,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `post_id` (`post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `newsletter` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(150) NOT NULL UNIQUE,
  `subscribed_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `unsubscribe_token` varchar(64) DEFAULT NULL,
  `unsubscribed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `saved_posts` (
  `user_id` int(11) NOT NULL,
  `post_id` int(11) NOT NULL,
  `saved_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `post_likes` (
  `user_id` int(11) NOT NULL,
  `post_id` int(11) NOT NULL,
  `liked_at` datetime DEFAULT NULL,
  PRIMARY KEY (`user_id`, `post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `contact_messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `email` varchar(200) NOT NULL,
  `subject` varchar(200) NOT NULL,
  `message` text NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `settings` (
  `key` varchar(100) NOT NULL,
  `value` text DEFAULT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `author_follows` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `follower_id` INT NOT NULL,
  `following_id` INT NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `unique_follow` (`follower_id`, `following_id`),
  INDEX idx_follower (`follower_id`),
  INDEX idx_following (`following_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `user_notifications` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `type` VARCHAR(50) NOT NULL,
  `title` VARCHAR(200) NOT NULL,
  `message` TEXT NOT NULL,
  `is_read` TINYINT(1) DEFAULT 0,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_user (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `creator_applications` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `display_name` VARCHAR(120),
  `tagline` VARCHAR(200),
  `topics` TEXT,
  `why_create` TEXT,
  `writing_sample` TEXT,
  `social_instagram` VARCHAR(120),
  `social_twitter` VARCHAR(120),
  `social_website` VARCHAR(255),
  `status` ENUM('pending','approved','rejected') DEFAULT 'pending',
  `admin_note` TEXT,
  `applied_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `reviewed_at` DATETIME,
  UNIQUE KEY `unique_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `admin_notif_seen` (
  `user_id` INT PRIMARY KEY,
  `seen_at` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `user_comment_seen` (
  `user_id` INT PRIMARY KEY,
  `seen_at` DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `activity_dismissed` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `item_key` VARCHAR(200) NOT NULL,
  `dismissed_at` DATETIME DEFAULT NULL,
  UNIQUE KEY `uq_user_item` (`user_id`, `item_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `newsletter_sends` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `post_id` INT DEFAULT NULL,
  `subject` VARCHAR(255),
  `sent_count` INT DEFAULT 0,
  `failed_count` INT DEFAULT 0,
  `sent_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `message_replies` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `msg_id` INT DEFAULT 0,
  `to_email` VARCHAR(200),
  `to_name` VARCHAR(150),
  `subject` VARCHAR(300),
  `body` TEXT,
  `sent_by` VARCHAR(150),
  `sent_at` DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `membership_plans` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `author_id` INT NOT NULL UNIQUE,
  `title` VARCHAR(200) DEFAULT 'Member',
  `description` TEXT,
  `price` DECIMAL(10,2) DEFAULT 0.00,
  `currency` VARCHAR(10) DEFAULT 'INR',
  `upi_id` VARCHAR(200) DEFAULT '',
  `benefits` TEXT DEFAULT '',
  `is_active` TINYINT(1) DEFAULT 0,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `membership_subscriptions` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `author_id` INT NOT NULL,
  `subscriber_id` INT NOT NULL,
  `plan_id` INT NOT NULL,
  `status` ENUM('pending','active','expired','cancelled') DEFAULT 'pending',
  `amount_paid` DECIMAL(10,2),
  `payment_ref` VARCHAR(300),
  `payment_method` VARCHAR(100),
  `started_at` DATETIME DEFAULT NULL,
  `expires_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_sub` (`author_id`, `subscriber_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Insert default admin user (password: Admin@123)
INSERT INTO `users` (`name`, `email`, `password`, `role`, `bio`, `email_verified`) VALUES
('Admin User', 'admin@blogsite.com', '\$2y\$12\$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin', 'Site Administrator', 1);

-- Insert sample categories
INSERT INTO `categories` (`name`, `slug`, `description`, `color`) VALUES
('Technology', 'technology', 'Latest tech news and tutorials', '#87AE73'),
('Marketing', 'marketing', 'Digital marketing strategies', '#C8A882'),
('Design', 'design', 'UI/UX and graphic design tips', '#7BA3C8'),
('Business', 'business', 'Business growth and entrepreneurship', '#B87BA3'),
('Lifestyle', 'lifestyle', 'Health, wellness and life tips', '#C8B87B');

-- Insert sample tags
INSERT INTO `tags` (`name`, `slug`) VALUES
('PHP', 'php'), ('JavaScript', 'javascript'), ('SEO', 'seo'),
('Productivity', 'productivity'), ('Tutorial', 'tutorial'),
('Tips', 'tips'), ('React', 'react'), ('Design', 'design');

-- Insert sample posts
INSERT INTO `posts` (`title`, `slug`, `content`, `excerpt`, `author_id`, `category_id`, `featured_image`, `views`, `likes`, `status`, `featured`, `meta_title`, `meta_description`) VALUES
('Getting Started with PHP in 2024', 'getting-started-with-php-2024', '<h2>Introduction to PHP</h2><p>PHP remains one of the most widely used server-side scripting languages in the world. With modern PHP (8.x), the language has evolved significantly with features like named arguments, attributes, match expressions, and fibers.</p><h2>Why PHP Still Matters</h2><p>Despite the rise of Node.js and Python, PHP powers over 77% of all websites. WordPress, Laravel, and Symfony continue to dominate the CMS and framework landscape.</p><h2>Setting Up Your Environment</h2><p>To get started with PHP, you need to install a local development environment. Options include XAMPP, WAMP, MAMP, or Laragon for Windows users. Laravel Valet is popular on macOS.</p><p>Once installed, you can create your first PHP file:</p><pre><code>&lt;?php\necho \"Hello, World!\";\n?&gt;</code></pre><h2>Modern PHP Features</h2><p>PHP 8.x introduced many exciting features that make the language more expressive and powerful. From union types to constructor property promotion, modern PHP feels like a completely different language.</p>', 'A comprehensive guide to getting started with PHP development in 2024, covering modern features and best practices.', 1, 1, NULL, 1240, 89, 'published', 1, 'Getting Started with PHP 2024 - Complete Guide', 'Learn PHP from scratch with this comprehensive 2024 guide covering installation, modern features, and best practices.'),
('10 SEO Strategies That Actually Work', 'seo-strategies-that-work', '<h2>Why SEO Still Matters</h2><p>Search engine optimization remains one of the most cost-effective ways to drive organic traffic to your blog. Unlike paid advertising, good SEO compounds over time.</p><h2>Strategy 1: Focus on Search Intent</h2><p>Understanding what users actually want when they search for a term is crucial. Google classifies intent as informational, navigational, commercial, or transactional.</p><h2>Strategy 2: Build Topical Authority</h2><p>Instead of targeting individual keywords, build clusters of content around topics. This establishes your site as an authority in specific niches.</p><h2>Strategy 3: Optimize Core Web Vitals</h2><p>Google uses Core Web Vitals (LCP, FID, CLS) as ranking factors. Make sure your site loads fast and provides a good user experience.</p><h2>Strategy 4: Earn Quality Backlinks</h2><p>Backlinks remain one of the strongest ranking signals. Focus on creating linkable assets like original research, comprehensive guides, and useful tools.</p>', 'Discover 10 proven SEO strategies that drive real organic traffic to your blog or website.', 1, 2, NULL, 3560, 245, 'published', 1, '10 SEO Strategies That Actually Work in 2024', 'Proven SEO strategies to drive organic traffic. Learn how to optimize your content and build authority.'),
('The Art of Minimal Web Design', 'art-of-minimal-web-design', '<h2>Less is More</h2><p>Minimal web design is not about removing things — it is about keeping only what is essential. Every element on the page should serve a purpose.</p><h2>White Space as a Design Element</h2><p>White space (or negative space) is one of the most powerful tools in a designer s arsenal. It gives content room to breathe and guides the user s eye.</p><h2>Typography First</h2><p>In minimal design, typography carries the visual weight. Choosing the right typeface combination can make or break a minimal design.</p><h2>Color Restraint</h2><p>Minimal designs typically use a limited color palette — often just two or three colors. This creates visual harmony and makes accents more impactful.</p>', 'Explore the principles of minimal web design and learn how restraint creates more impactful user experiences.', 1, 3, NULL, 891, 67, 'published', 0, 'The Art of Minimal Web Design', 'Learn the principles of minimal web design and create more impactful user experiences.'),
('Building a Personal Brand Online', 'building-personal-brand-online', '<h2>Why Personal Branding Matters</h2><p>In today s digital age, your personal brand is your most valuable professional asset. It determines how others perceive you, your expertise, and your unique value proposition.</p><h2>Define Your Niche</h2><p>The biggest mistake people make is trying to appeal to everyone. Successful personal brands are laser-focused on a specific niche.</p><h2>Content Strategy</h2><p>Consistent, valuable content is the foundation of any strong personal brand. Whether it is blog posts, videos, podcasts, or social media, you need to show up regularly.</p><h2>Building Your Platform</h2><p>Your blog or website is your home base. Social media platforms can change their algorithms, get acquired, or shut down. But your own website is always under your control.</p>', 'Learn how to build a powerful personal brand online that attracts opportunities and builds credibility.', 1, 4, NULL, 2100, 156, 'published', 1, 'Building a Personal Brand Online - Complete Guide', 'Discover proven strategies to build a powerful personal brand online and attract more opportunities.');
";

// Execute multi-query
if ($conn->multi_query($sql)) {
    do {
        if ($result = $conn->store_result()) {
            $result->free();
        }
    } while ($conn->next_result());
    echo "<div style='font-family:sans-serif;max-width:600px;margin:50px auto;padding:30px;background:#f0f7ed;border-radius:12px;border:2px solid #87AE73'>";
    echo "<h2 style='color:#4a7c59'>✅ Database Setup Complete!</h2>";
    echo "<p><strong>Database:</strong> $dbname created successfully</p>";
    echo "<p><strong>Tables Created:</strong> users, categories, posts, tags, post_tags, comments, newsletter, saved_posts, post_likes, contact_messages, settings, author_follows, user_notifications, creator_applications, admin_notif_seen, user_comment_seen, activity_dismissed, newsletter_sends, message_replies, membership_plans, membership_subscriptions</p>";
    echo "<p><strong>Sample Data:</strong> 1 admin user, 5 categories, 8 tags, 4 sample posts inserted</p>";
    echo "<hr style='border-color:#87AE73'>";
    echo "<h3>Default Admin Credentials:</h3>";
    echo "<p>📧 Email: <strong>admin@blogsite.com</strong></p>";
    echo "<p>🔑 Password: <strong>Admin@123</strong></p>";
    echo "<hr style='border-color:#87AE73'>";
    echo "<p style='color:red'><strong>⚠️ IMPORTANT:</strong> Delete this setup.php file after setup!</p>";
    $site_url = 'http://' . $_SERVER['HTTP_HOST'] . '/' . basename(__DIR__);
    echo "<a href='" . $site_url . "' style='display:inline-block;background:#87AE73;color:white;padding:10px 20px;border-radius:8px;text-decoration:none;margin-top:10px'>🏠 Go to Homepage</a>";
    echo "</div>";
} else {
    echo "Error: " . $conn->error;
}
$conn->close();
?>