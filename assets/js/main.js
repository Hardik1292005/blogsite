/* ===============================================
   BlogSite - Main JS
   =============================================== */
/* Dark mode is handled entirely by dark-mode.js */
/* ── Newsletter AJAX — handles ALL .newsletter-form-js forms ──────────────
   Works for sidebar widgets on blog.php, post.php, and any other page.
   No page refresh. Shows inline success/error message with animation.
─────────────────────────────────────────────────────────────────────────── */
(function () {
  'use strict';

  function initNewsletterForms() {
    document.querySelectorAll('.newsletter-form-js').forEach(function (form) {
      if (form.dataset.nlInit) return; // prevent double-binding
      form.dataset.nlInit = '1';

      var btn = form.querySelector('button[type="submit"]');
      var msg = form.querySelector('.nl-msg');
      var inp = form.querySelector('input[type="email"]');

      form.addEventListener('submit', function (e) {
        e.preventDefault();

        var email = inp ? inp.value.trim() : '';
        if (!email) {
          showMsg(msg, '⚠ Please enter your email address.', 'error');
          if (inp) inp.focus();
          return;
        }

        /* Loading state */
        var origText = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = 'Subscribing…'; }
        showMsg(msg, '', '');

        var fd = new FormData(form);
        var base = (typeof SITE_URL !== 'undefined') ? SITE_URL : '';

        fetch(base + '/actions/newsletter.php', {
          method: 'POST',
          body: fd
        })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (data.success) {
              showMsg(msg, data.message || '✅ Subscribed successfully!', 'success');
              if (inp) inp.value = '';
              /* Hide subscribe button, show only message */
              if (btn) btn.style.display = 'none';
            } else if (data.login_required) {
              /* Redirect to login page */
              showMsg(msg, '🔐 Please log in to subscribe…', 'error');
              setTimeout(function () {
                window.location.href = (typeof SITE_URL !== 'undefined' ? SITE_URL : '') + '/login.php';
              }, 1200);
              if (btn) { btn.disabled = false; btn.textContent = origText; }
            } else {
              showMsg(msg, data.message || '⚠ Something went wrong.', 'error');
              if (btn) { btn.disabled = false; btn.textContent = origText; }
            }
          })
          .catch(function () {
            showMsg(msg, '⚠ Network error. Please try again.', 'error');
            if (btn) { btn.disabled = false; btn.textContent = origText; }
          });
      });
    });
  }

  function showMsg(el, text, type) {
    if (!el) return;
    el.textContent = text;
    el.style.color      = type === 'success' ? 'var(--pistachio-dark, #5a8a4a)'
                        : type === 'error'   ? '#e74c3c'
                        : 'inherit';
    el.style.fontWeight = type === 'success' ? '600' : '400';
    el.style.opacity    = '0';
    el.style.transition = 'opacity .3s';
    requestAnimationFrame(function () {
      requestAnimationFrame(function () { el.style.opacity = '1'; });
    });
  }

  /* Init on DOM ready + re-init if new forms are injected dynamically */
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initNewsletterForms);
  } else {
    initNewsletterForms();
  }
})();