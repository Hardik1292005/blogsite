<?php
// Fetch footer data
$footer_cats = [];
$r = $conn->query("SELECT name, slug FROM categories ORDER BY name LIMIT 5");
if ($r) while ($row = $r->fetch_assoc()) $footer_cats[] = $row;
?>

<!-- ══════════════════════════════════════════
     FOOTER
══════════════════════════════════════════ -->
<footer class="site-footer">
  <div class="container">
    <div class="footer-grid">

      <!-- Brand -->
      <div>
        <div class="footer-brand">
          <span style="color:var(--pistachio)">·</span> <?= siteName() ?>
        </div>
        <p class="footer-desc">
          A community of passionate writers, thinkers, and creators dedicated to sharing
          knowledge and ideas that make a difference.
        </p>
        <div class="footer-social">
          <?php
          $footer_socials = [
            'social_twitter'   => ['fa-brands fa-x-twitter',  'X (Twitter)'],
            'social_instagram' => ['fa-brands fa-instagram',   'Instagram'],
            'social_youtube'   => ['fa-brands fa-youtube',     'YouTube'],
            'social_linkedin'  => ['fa-brands fa-linkedin-in', 'LinkedIn'],
            'social_github'    => ['fa-brands fa-github',      'GitHub'],
          ];
          foreach ($footer_socials as $key => [$icon, $label]):
            $url = getSetting($conn, $key, '');
            if (!$url) continue;
          ?>
          <a href="<?= htmlspecialchars($url) ?>" class="footer-social-link" aria-label="<?= $label ?>" target="_blank" rel="noopener noreferrer"><i class="<?= $icon ?>"></i></a>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Quick Links -->
      <div>
        <div class="footer-heading">Quick Links</div>
        <div class="footer-links">
          <a href="<?= SITE_URL ?>">Home</a>
          <a href="<?= SITE_URL ?>/blog.php">Blog</a>
          <a href="<?= SITE_URL ?>/categories.php">Categories</a>
          <a href="<?= SITE_URL ?>/about.php">About Us</a>
          <a href="<?= SITE_URL ?>/contact.php">Contact</a>
          <a href="<?= SITE_URL ?>/rss-feed.php">RSS Feed</a>
          <a href="<?= SITE_URL ?>/sitemap.php">Sitemap</a>
        </div>
      </div>

      <!-- Categories -->
      <div>
        <div class="footer-heading">Categories</div>
        <div class="footer-links">
          <?php foreach ($footer_cats as $cat): ?>
          <a href="<?= SITE_URL ?>/category.php?slug=<?= htmlspecialchars($cat['slug']) ?>">
            <?= htmlspecialchars($cat['name']) ?>
          </a>
          <?php endforeach; ?>
          <?php if (empty($footer_cats)): ?>
          <a href="<?= SITE_URL ?>/categories.php">Browse All</a>
          <?php endif; ?>
        </div>
      </div>

      <!-- Newsletter -->
      <div>
        <div class="footer-heading">Newsletter</div>
        <p style="font-size:0.88rem;color:rgba(255,255,255,0.55);margin-bottom:16px;line-height:1.7">
          Get the best articles delivered straight to your inbox every week.
        </p>
        <form action="<?= SITE_URL ?>/actions/newsletter.php" method="POST" id="footerNewsletter">
          <input type="email" name="email" class="footer-newsletter-input"
                 placeholder="Your email address" required>
          <button type="submit" class="btn btn-primary" style="width:100%">Subscribe →</button>
        </form>
      </div>

    </div>

    <!-- Footer Bottom -->
    <div class="footer-bottom">
      <span>© <?= date('Y') ?> <?= siteName() ?>. All rights reserved.</span>
      <div class="footer-bottom-links">
        <a href="<?= SITE_URL ?>/privacy-policy.php">Privacy Policy</a>
        <a href="<?= SITE_URL ?>/terms-of-use.php">Terms of Use</a>
      </div>
    </div>
  </div>
</footer>

<!-- Back to Top -->
<button class="back-to-top" id="backToTop" aria-label="Back to top">
  <i class="fa-solid fa-arrow-up"></i>
</button>

<!-- ══════════════════════════════════════════
     SCRIPTS
══════════════════════════════════════════ -->
<script src="<?= SITE_URL ?>/assets/js/dark-mode.js?v=<?= filemtime(__DIR__.'/../assets/js/dark-mode.js') ?>"></script>
<script src="<?= SITE_URL ?>/assets/js/main.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {

  /* ── Mobile menu ─────────────────────────────── */
  const burger     = document.getElementById('burgerBtn');
  const mobileMenu = document.getElementById('mobileMenu');
  burger?.addEventListener('click', function () {
    mobileMenu.classList.toggle('active');
    burger.classList.toggle('open');
  });

  /* ── Search overlay ──────────────────────────── */
  const searchToggle  = document.getElementById('searchToggle');
  const searchOverlay = document.getElementById('searchOverlay');
  const searchClose   = document.getElementById('searchClose');
  const searchInput   = document.getElementById('searchInput');

  searchToggle?.addEventListener('click', function () {
    searchOverlay.classList.add('active');
    setTimeout(() => searchInput?.focus(), 100);
  });
  searchClose?.addEventListener('click', function () {
    searchOverlay.classList.remove('active');
  });
  searchOverlay?.addEventListener('click', function (e) {
    if (e.target === searchOverlay) searchOverlay.classList.remove('active');
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') searchOverlay.classList.remove('active');
  });

  /* ── Reading progress bar ────────────────────── */
  const bar = document.getElementById('readingProgress');
  if (bar) {
    window.addEventListener('scroll', function () {
      const scrolled = window.scrollY;
      const total    = document.body.scrollHeight - window.innerHeight;
      bar.style.width = total > 0 ? (scrolled / total * 100) + '%' : '0%';
    }, { passive: true });
  }

  /* ── Back to top ─────────────────────────────── */
  const btt = document.getElementById('backToTop');
  if (btt) {
    window.addEventListener('scroll', function () {
      btt.classList.toggle('visible', window.scrollY > 400);
    }, { passive: true });
    btt.addEventListener('click', function () {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });
  }

  /* ── User dropdown menu ──────────────────────── */
  const userBtn  = document.getElementById('userMenuBtn');
  const userMenu = document.getElementById('userMenuDropdown');
  const userWrap = document.getElementById('userMenuWrap');
  userBtn?.addEventListener('click', function (e) {
    e.stopPropagation();
    userMenu.style.display = userMenu.style.display === 'block' ? 'none' : 'block';
  });
  document.addEventListener('click', function (e) {
    if (userWrap && !userWrap.contains(e.target)) userMenu.style.display = 'none';
  });

  /* ── Notification bell ───────────────────────── */
  const bellBtn  = document.getElementById('notifBellBtn');
  const bellDrop = document.getElementById('notifDropdown');
  const bellWrap = document.getElementById('notifBellWrap');
  const notifList = document.getElementById('notifList');
  const markAllBtn = document.getElementById('markAllReadBtn');

  function loadNotifications() {
    if (!notifList) return;
    notifList.innerHTML = '<div class="bell-dropdown-empty"><div class="bell-dropdown-empty-icon">⏳</div><div class="bell-dropdown-empty-txt">Loading…</div></div>';
    fetch('<?= SITE_URL ?>/actions/user_notif_fetch.php', { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.items || d.items.length === 0) {
          notifList.innerHTML = '<div class="bell-dropdown-empty"><div class="bell-dropdown-empty-icon">🔔</div><div class="bell-dropdown-empty-txt">No new notifications</div></div>';
          return;
        }
        notifList.innerHTML = d.items.map(function (n) {
          var href = n.link || '#';
          return '<a href="' + href + '" class="bell-notif-item ' + (n.is_read ? '' : 'unread') + '" data-id="' + n.id + '" style="cursor:pointer;text-decoration:none;display:flex;align-items:flex-start;gap:12px;padding:12px 16px;border-bottom:1px solid var(--border,#e8e3da);transition:background .15s;">'
            + '<div class="bell-notif-icon" style="font-size:1.25rem;flex-shrink:0;margin-top:2px">' + (n.icon || '📢') + '</div>'
            + '<div class="bell-notif-body" style="flex:1;min-width:0;">'
            + '<div class="bell-notif-title" style="font-weight:600;font-size:0.88rem;color:var(--ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + n.title + '</div>'
            + (n.message ? '<div class="bell-notif-msg" style="font-size:0.8rem;color:var(--ink-muted);margin-top:2px;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;">' + n.message + '</div>' : '')
            + '<div class="bell-notif-time" style="font-size:0.75rem;color:var(--ink-muted);margin-top:4px;opacity:.75">' + (n.time_ago || '') + '</div>'
            + '</div>'
            + (n.is_read ? '' : '<div class="bell-notif-unread-dot" style="width:8px;height:8px;border-radius:50%;background:#e53e3e;flex-shrink:0;margin-top:6px;"></div>')
            + '</a>';
        }).join('');

        // Mark individual notification as read on click
        notifList.querySelectorAll('.bell-notif-item').forEach(function(el) {
          el.addEventListener('click', function() {
            var id = this.dataset.id;
            var fd = new FormData(); fd.append('notif_id', id);
            fetch('<?= SITE_URL ?>/actions/notif_read.php', { method:'POST', body:fd }).catch(function(){});
            this.classList.remove('unread');
            var dot = this.querySelector('.bell-notif-unread-dot');
            if (dot) dot.remove();
          });
        });
      })
      .catch(function () {
        notifList.innerHTML = '<div class="bell-dropdown-empty"><div class="bell-dropdown-empty-txt">Could not load notifications</div></div>';
      });
  }

  bellBtn?.addEventListener('click', function (e) {
    e.stopPropagation();
    const isOpen = bellDrop.classList.contains('open');
    bellDrop.classList.toggle('open');
    if (!isOpen) loadNotifications();
  });
  document.addEventListener('click', function (e) {
    if (bellWrap && !bellWrap.contains(e.target)) bellDrop?.classList.remove('open');
  });
  markAllBtn?.addEventListener('click', function () {
    fetch('<?= SITE_URL ?>/actions/notif_read.php', { method: 'POST' }).catch(function(){});
    notifList.innerHTML = '<div class="bell-dropdown-empty"><div class="bell-dropdown-empty-icon">✅</div><div class="bell-dropdown-empty-txt">All marked as read</div></div>';
    document.querySelectorAll('.notif-bell-badge').forEach(function (b) { b.remove(); });
    bellBtn?.classList.remove('has-notif');
  });

  /* ── Footer newsletter ───────────────────────── */
  const footerForm = document.getElementById('footerNewsletter');
  footerForm?.addEventListener('submit', function (e) {
    e.preventDefault();
    const fd = new FormData(footerForm);
    const existingMsg = footerForm.querySelector('.nl-msg');
    if (existingMsg) existingMsg.remove();
    const submitBtn = footerForm.querySelector('button[type="submit"]');
    if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Subscribing…'; }
    fetch('<?= SITE_URL ?>/actions/newsletter.php', { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.success) {
          footerForm.innerHTML = '<p style="display:flex;align-items:center;gap:8px;color:var(--pistachio-light,#a8d48a);font-size:0.92rem;margin-top:8px;font-weight:500">🎉 ' + (d.message || 'Subscribed! Thank you.') + '</p>';
        } else {
          if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Subscribe →'; }
          const msg = document.createElement('p');
          msg.className = 'nl-msg';
          msg.style.cssText = 'display:flex;align-items:flex-start;gap:8px;background:rgba(220,38,38,0.12);border:1px solid rgba(220,38,38,0.35);border-radius:8px;padding:10px 12px;margin-top:10px;font-size:0.83rem;color:#fca5a5;line-height:1.5;font-weight:500';
          msg.innerHTML = '<span style="flex-shrink:0;margin-top:1px">⚠️</span><span>' + (d.message || 'Could not subscribe. Please try again.') + '</span>';
          footerForm.appendChild(msg);
        }
      })
      .catch(function () {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Subscribe →'; }
        const msg = document.createElement('p');
        msg.className = 'nl-msg';
        msg.style.cssText = 'display:flex;align-items:flex-start;gap:8px;background:rgba(220,38,38,0.12);border:1px solid rgba(220,38,38,0.35);border-radius:8px;padding:10px 12px;margin-top:10px;font-size:0.83rem;color:#fca5a5;line-height:1.5;font-weight:500';
        msg.innerHTML = '<span style="flex-shrink:0;margin-top:1px">⚠️</span><span>Could not connect. Please try again later.</span>';
        footerForm.appendChild(msg);
      });
  });

});
</script>
<?php if (isset($extra_script)) echo $extra_script; ?>
</body>
</html>