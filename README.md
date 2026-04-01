# 📝 BlogSite — Professional PHP Blog Website

A fully-featured, production-ready PHP blog website with admin panel, authentication, SEO, and more.

---

## 🚀 Quick Installation

### Requirements
- PHP 8.0+
- MySQL 5.7+ / MariaDB
- Apache with mod_rewrite (XAMPP, WAMP, Laragon, etc.)
- Web server (Apache/Nginx)

---

### Step 1: Copy Files
Place the `blogsite/` folder inside your web root:
- XAMPP: `C:/xampp/htdocs/blogsite/`
- WAMP: `C:/wamp64/www/blogsite/`
- Linux: `/var/www/html/blogsite/`

---

### Step 2: Configure Database
Edit `config/database.php`:
```php
define('DB_HOST', 'localhost');
define('DB_USER', 'your_db_user');
define('DB_PASS', 'your_db_password');
define('DB_NAME', 'blogsite');
define('SITE_URL', 'http://localhost/blogsite');
```

---

### Step 3: Run Setup
Open your browser and visit:
```
http://localhost/blogsite/setup.php
```
This will create all database tables and insert sample data.

> ⚠️ **Delete `setup.php` after setup for security!**

---

### Step 4: Create Uploads Directory
Make sure the `uploads/` folder exists and is writable:
```bash
mkdir uploads
chmod 755 uploads
```

---

### Step 5: Login
Visit: `http://localhost/blogsite/login.php`

**Default Admin Credentials:**
- 📧 Email: `admin@blogsite.com`
- 🔑 Password: `Admin@123`

> ⚠️ **Change your password after first login!**

---

## 📁 File Structure

```
blogsite/
├── config/
│   └── database.php          # DB config + helper functions
├── includes/
│   ├── header.php             # Site header / navbar
│   └── footer.php             # Site footer
├── admin/
│   ├── index.php              # Dashboard
│   ├── posts.php              # Manage posts
│   ├── create-post.php        # Create / edit post
│   ├── comments.php           # Comment moderation
│   ├── categories.php         # Manage categories
│   ├── tags.php               # Manage tags
│   ├── users.php              # Manage users
│   ├── media.php              # Media library
│   ├── newsletter.php         # Newsletter subscribers
│   ├── messages.php           # Contact messages
│   ├── settings.php           # Site settings
│   ├── header.php             # Admin header
│   └── footer.php             # Admin footer
├── actions/
│   ├── newsletter.php         # Subscribe handler (AJAX)
│   ├── like.php               # Like post handler (AJAX)
│   └── save.php               # Save post handler (AJAX)
├── assets/
│   ├── css/
│   │   ├── style.css          # Frontend styles
│   │   └── admin.css          # Admin panel styles
│   └── js/
│       └── main.js            # Frontend JavaScript
├── uploads/                   # User uploaded images
├── index.php                  # Homepage
├── blog.php                   # Blog listing page
├── post.php                   # Single post page
├── category.php               # Category listing
├── search.php                 # Search results
├── login.php                  # Login + Register
├── logout.php                 # Logout
├── profile.php                # User profile
├── contact.php                # Contact page
├── about.php                  # About page
├── sitemap.xml.php            # Auto-generated sitemap
├── rss.xml.php                # RSS feed
├── robots.txt                 # SEO robots file
├── .htaccess                  # Apache config
└── setup.php                  # One-time database setup
```

---

## ✅ Features Included

### Frontend
- 🏠 Homepage with hero, featured posts, categories
- 📰 Blog listing with filtering & pagination
- 📄 Single post with reading progress, likes, save
- 💬 Comment system with nested replies
- 🔍 Full-text search
- 📂 Category & tag browsing
- 👤 User registration & login
- 🧑 User profile with saved posts
- ✉️ Newsletter subscription (AJAX)
- 📱 Fully responsive design
- ♿ SEO-friendly URLs & meta tags

### Admin Panel
- 📊 Dashboard with stats
- ✍️ Rich text editor (Quill.js) for posts
- 🗂️ Category & tag management
- 💬 Comment moderation
- 👥 User management with roles
- 🖼️ Media library
- 📧 Newsletter subscriber list + CSV export
- 📨 Contact message inbox
- ⚙️ Site settings

### Security
- 🔐 BCrypt password hashing
- 🛡️ CSRF token protection
- 🧹 Input sanitization
- 🚫 Role-based access control (admin/editor/author/subscriber)
- 📁 Protected config directory

---

## 🎨 Design Theme
- **Primary:** Pistachio Green (`#87AE73`)
- **Secondary:** Light Brown (`#C8A882`)
- **Background:** Warm Cream (`#FAF8F4`)
- **Typography:** Playfair Display + DM Sans

---

## 🔧 Customization

### Change Colors
Edit `assets/css/style.css` CSS variables:
```css
:root {
  --pistachio: #87AE73;
  --brown: #C8A882;
  --cream: #FAF8F4;
}
```

### Add Google Analytics
Add your tracking code to `includes/footer.php`.

---

## 📬 Support
For questions or issues, use the Contact page or open a GitHub issue.

---

**Built with ❤️ using PHP, MySQL, HTML/CSS, and Vanilla JS**
