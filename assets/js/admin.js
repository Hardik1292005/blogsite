// BlogSite — Admin Panel JavaScript

// ─── Custom confirm modal ─────────────────────────────────────────────────
function showAdminConfirm(title, msg, icon, okLabel, onOk, okColor) {
  // Remove any existing modal
  var old = document.getElementById('_adminConfirmModal');
  if (old) old.remove();

  var isDanger = !okColor && ['Delete','Remove','Reject','Revoke','Block','Clear'].some(function(w){ return (okLabel||'').indexOf(w)!==-1; });
  var btnColor = okColor || (isDanger ? '#e53e3e' : 'var(--pistachio-dark,#4a7c59)');

  var el = document.createElement('div');
  el.id = '_adminConfirmModal';
  el.style.cssText = 'position:fixed;inset:0;z-index:99999;display:flex;align-items:center;justify-content:center;background:rgba(0,0,0,0.45);backdrop-filter:blur(3px)';
  el.innerHTML =
    '<div id="_adminConfirmBox" style="background:var(--white,#fff);border-radius:20px;padding:36px 32px 28px;max-width:400px;width:90%;box-shadow:0 24px 64px rgba(0,0,0,0.22);text-align:center;transform:scale(0.88);opacity:0;transition:transform .22s cubic-bezier(.34,1.56,.64,1),opacity .18s">'
    + '<div style="font-size:2.6rem;margin-bottom:14px">' + (icon||'⚠️') + '</div>'
    + '<div style="font-size:1.12rem;font-weight:800;color:var(--ink,#2d2a26);margin-bottom:8px">' + title + '</div>'
    + '<div style="font-size:0.875rem;color:var(--ink-muted,#8a8580);line-height:1.6;margin-bottom:28px">' + msg + '</div>'
    + '<div style="display:flex;gap:10px">'
    + '<button id="_adminConfirmCancel" style="flex:1;padding:12px;border-radius:10px;border:1.5px solid var(--border,#e8e3da);background:transparent;color:var(--ink,#2d2a26);font-weight:600;font-size:0.9rem;cursor:pointer;font-family:inherit;transition:background .15s">Cancel</button>'
    + '<button id="_adminConfirmOk" style="flex:1;padding:12px;border-radius:10px;border:none;background:' + btnColor + ';color:#fff;font-weight:700;font-size:0.9rem;cursor:pointer;font-family:inherit;transition:background .15s">' + (okLabel||'Confirm') + '</button>'
    + '</div></div>';
  document.body.appendChild(el);

  // Animate in
  requestAnimationFrame(function(){
    requestAnimationFrame(function(){
      var box = document.getElementById('_adminConfirmBox');
      if (box) { box.style.transform='scale(1)'; box.style.opacity='1'; }
    });
  });

  function close(confirmed) {
    var box = document.getElementById('_adminConfirmBox');
    if (box) { box.style.transform='scale(0.88)'; box.style.opacity='0'; }
    setTimeout(function(){ if(el.parentNode) el.parentNode.removeChild(el); }, 200);
    document.removeEventListener('keydown', keyHandler);
    if (confirmed && onOk) onOk();
  }

  document.getElementById('_adminConfirmOk').onclick     = function(){ close(true);  };
  document.getElementById('_adminConfirmCancel').onclick = function(){ close(false); };
  el.addEventListener('click', function(e){ if(e.target===el) close(false); });

  function keyHandler(e){
    if(e.key==='Enter')  { close(true);  }
    if(e.key==='Escape') { close(false); }
  }
  document.addEventListener('keydown', keyHandler);
}
window.showAdminConfirm = showAdminConfirm;


// ── Media delete confirmation — global helper ──────────────────────────────
function confirmDeleteMedia(encodedFile, filename) {
  showAdminConfirm(
    'Delete this file?',
    '"' + filename + '" will be permanently removed from your server and cannot be recovered.',
    '🗑️',
    'Delete',
    function() { window.location.href = 'media.php?delete=' + encodedFile; }
  );
}
window.confirmDeleteMedia = confirmDeleteMedia;

// ── Logout confirmation ──────────────────────────────────────────────────────
document.addEventListener('click', function(e) {
  var btn = e.target.closest('#sidebarLogoutBtn, .sidebar-logout');
  if (!btn) return;
  e.preventDefault();
  e.stopImmediatePropagation();
  var url = btn.getAttribute('href');
  showAdminConfirm(
    'Log out?',
    'You will be signed out and redirected to the login page.',
    '🔐',
    'Log Out',
    function() { window.location.href = url; },
    '#e74c3c'
  );
}, true); // capture phase — fires before any other handler


document.addEventListener('DOMContentLoaded', () => {

  // ─── SIDEBAR TOGGLE (mobile) ─────────────────────────────────────────────
  const toggle  = document.getElementById('sidebarToggle');
  const sidebar = document.getElementById('adminSidebar');
  const overlay = document.getElementById('sidebarOverlay');

  function openSidebar()  { sidebar?.classList.add('open');  overlay?.classList.add('active'); }
  function closeSidebar() { sidebar?.classList.remove('open'); overlay?.classList.remove('active'); }

  toggle?.addEventListener('click', () => sidebar?.classList.contains('open') ? closeSidebar() : openSidebar());
  overlay?.addEventListener('click', closeSidebar);

  if (window.innerWidth <= 900 && toggle) toggle.style.display = 'block';
  window.addEventListener('resize', () => {
    if (window.innerWidth > 900) closeSidebar();
    if (toggle) toggle.style.display = window.innerWidth <= 900 ? 'block' : 'none';
  });

  // ─── AUTO-DISMISS ALERTS ─────────────────────────────────────────────────
  document.querySelectorAll('.alert').forEach(el => {
    setTimeout(() => {
      el.style.transition = 'all .5s ease';
      el.style.opacity    = '0';
      el.style.transform  = 'translateY(-8px)';
      setTimeout(() => el.remove(), 500);
    }, 4500);
  });

  // ─── CONFIRM LINKS (data-confirm attribute) — delegated, catches all elements
  // including those loaded via AJAX navigation ────────────────────────────────
  function bindConfirmLinks(root) {
    // No-op: delegation handles everything. Kept for compatibility.
  }
  bindConfirmLinks(document);

  // Single delegated listener on document — catches ALL [data-confirm] clicks
  // regardless of when the element was added to the DOM
  document.addEventListener('click', function(e) {
    var el = e.target.closest('[data-confirm]');
    if (!el) return;
    // Don't double-fire if element is currently navigating
    if (el._confirming) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    var msg   = el.dataset.confirm || 'Are you sure? This cannot be undone.';
    var label = el.dataset.confirmOk || 'Delete';
    var icon  = el.dataset.confirmIcon || '🗑️';
    var title = el.dataset.confirmTitle || 'Are you sure?';
    showAdminConfirm(title, msg, icon, label, function() {
      el._confirming = true;
      if (el.tagName === 'FORM') { el.submit(); }
      else if (el.tagName === 'BUTTON' && el.dataset.href) { window.location.href = el.dataset.href; }
      else if (el.href) { window.location.href = el.href; }
      else { el.click(); }
      setTimeout(function() { el._confirming = false; }, 1000);
    });
  }, true); // capture phase — fires before any other handler

  // ─── TABLE ROW CLICK → first link ────────────────────────────────────────
  document.querySelectorAll('.admin-table tbody tr[data-href]').forEach(row => {
    row.style.cursor = 'pointer';
    row.addEventListener('click', e => {
      if (!e.target.closest('a, button, select, input')) window.location = row.dataset.href;
    });
  });

  // ─── SEARCH INPUT: submit on Enter ───────────────────────────────────────
  document.querySelectorAll('.search-input[data-auto-submit]').forEach(input => {
    let timer;
    input.addEventListener('input', () => {
      clearTimeout(timer);
      timer = setTimeout(() => input.closest('form')?.submit(), 600);
    });
  });

  // ─── CHAR COUNTER for textareas with data-max ─────────────────────────────
  document.querySelectorAll('textarea[data-max], input[data-max]').forEach(el => {
    const max     = parseInt(el.dataset.max, 10);
    const counter = document.createElement('div');
    counter.style.cssText = 'font-size:.75rem;color:var(--ink-muted);text-align:right;margin-top:4px';
    el.parentNode.insertBefore(counter, el.nextSibling);
    const update = () => {
      const left = max - el.value.length;
      counter.textContent = `${el.value.length} / ${max}`;
      counter.style.color = left < 20 ? '#e74c3c' : 'var(--ink-muted)';
    };
    el.addEventListener('input', update);
    update();
  });

  // ─── IMAGE PREVIEW on file input change ─────────────────────────────────
  document.querySelectorAll('input[type="file"][data-preview]').forEach(input => {
    input.addEventListener('change', () => {
      const file = input.files[0];
      if (!file) return;
      const preview = document.getElementById(input.dataset.preview);
      if (!preview) return;
      const reader = new FileReader();
      reader.onload = e => { preview.src = e.target.result; preview.style.display = 'block'; };
      reader.readAsDataURL(file);
    });
  });

  // ─── BULK SELECT in tables ────────────────────────────────────────────────
  const selectAll = document.getElementById('selectAll');
  if (selectAll) {
    selectAll.addEventListener('change', () => {
      document.querySelectorAll('.row-check').forEach(cb => cb.checked = selectAll.checked);
      updateBulkBar();
    });
    document.querySelectorAll('.row-check').forEach(cb => {
      cb.addEventListener('change', updateBulkBar);
    });
  }
  function updateBulkBar() {
    const checked = document.querySelectorAll('.row-check:checked').length;
    const bar     = document.getElementById('bulkBar');
    if (bar) {
      bar.style.display = checked > 0 ? 'flex' : 'none';
      const label = bar.querySelector('.bulk-count');
      if (label) label.textContent = `${checked} selected`;
    }
  }

  // ─── COPY TEXT utility ────────────────────────────────────────────────────
  document.querySelectorAll('[data-copy]').forEach(btn => {
    btn.addEventListener('click', () => {
      navigator.clipboard.writeText(btn.dataset.copy).then(() => {
        const orig = btn.textContent;
        btn.textContent = '✓ Copied!';
        setTimeout(() => btn.textContent = orig, 2000);
      });
    });
  });

  // ─── SLUG PREVIEW update ──────────────────────────────────────────────────
  const titleField  = document.getElementById('postTitle');
  const slugField   = document.getElementById('postSlug');
  const slugPreview = document.getElementById('slugPreview');
  if (titleField && slugField && slugPreview) {
    const update = () => {
      slugPreview.textContent = slugField.value || titleField.value.toLowerCase()
        .replace(/[^a-z0-9\s-]/g, '').trim().replace(/\s+/g, '-');
    };
    titleField.addEventListener('input', update);
    slugField.addEventListener('input', update);
    update();
  }

  // ─── TOOLTIP on action buttons ────────────────────────────────────────────
  document.querySelectorAll('.action-btn[title], .action-link[title]').forEach(el => {
    el.addEventListener('mouseenter', () => {
      const tip = document.createElement('div');
      tip.className = 'admin-tooltip';
      tip.textContent = el.title;
      tip.style.cssText = `
        position:fixed;z-index:9999;background:#1a1a1a;color:#fff;padding:4px 10px;
        border-radius:6px;font-size:0.75rem;pointer-events:none;white-space:nowrap;
        transform:translateX(-50%);
      `;
      document.body.appendChild(tip);
      const rect = el.getBoundingClientRect();
      tip.style.left = (rect.left + rect.width / 2) + 'px';
      tip.style.top  = (rect.top - 32 + window.scrollY) + 'px';
      el._tip = tip;
    });
    el.addEventListener('mouseleave', () => { el._tip?.remove(); });
  });

  // ─── DARK MODE TOGGLE ────────────────────────────────────────────────────
  // Handled by /assets/js/dark-mode.js which is loaded in admin/footer.php
  // dark-mode.js binds all .dark-mode-toggle buttons including #darkModeToggle

  // ─── KEYBOARD SHORTCUTS ───────────────────────────────────────────────────
  document.addEventListener('keydown', e => {
    // Ctrl/Cmd + Shift + P → New Post
    if ((e.ctrlKey || e.metaKey) && e.shiftKey && e.key === 'P') {
      e.preventDefault();
      window.location.href = '/blogsite/admin/create-post.php';
    }
    // Escape → close any open modal/overlay
    if (e.key === 'Escape') {
      document.querySelectorAll('.admin-modal.active').forEach(m => m.classList.remove('active'));
    }
  });

});

// ═══════════════════════════════════════════════════════════════
//  ASYNC SIDEBAR NAVIGATION  (URL param approach — always works)
//  Appends ?_ajax=1 to fetch → server returns only content HTML
//  Sidebar stays static. URL updated cleanly via pushState.
// ═══════════════════════════════════════════════════════════════
(function () {
  var busy = false;

  // Dim content while loading
  function dimContent(on) {
    var c = document.querySelector('.admin-content');
    if (!c) return;
    c.style.transition   = 'opacity 0.15s';
    c.style.opacity      = on ? '0.3' : '1';
    c.style.pointerEvents = on ? 'none' : '';
  }

  // Highlight correct sidebar item
  function syncSidebar(cleanHref) {
    var base = cleanHref.split('?')[0];
    document.querySelectorAll('.sidebar-link').forEach(function (a) {
      var aBase = (a.getAttribute('href') || '').split('?')[0];
      a.classList.toggle('active', aBase === base);
    });
  }

  // Re-execute <script> tags that were injected via innerHTML
  function reExecScripts(container) {
    container.querySelectorAll('script').forEach(function (old) {
      var s = document.createElement('script');
      Array.prototype.slice.call(old.attributes).forEach(function (attr) {
        s.setAttribute(attr.name, attr.value);
      });
      s.textContent = old.textContent;
      old.parentNode.replaceChild(s, old);
    });
  }

  // Re-inject <style> tags from swapped content into <head> (deduplicated by content hash)
  function reInjectStyles(container) {
    // Handle <style data-page-style="..."> blocks
    container.querySelectorAll('style[data-page-style]').forEach(function (st) {
      var id = st.getAttribute('data-page-style');
      var existing = document.getElementById('page-style-' + id);
      if (existing) existing.remove();
      var newSt = document.createElement('style');
      newSt.id = 'page-style-' + id;
      newSt.textContent = st.textContent;
      document.head.appendChild(newSt);
      st.remove();
    });
    // Handle <link data-page-link="..."> stylesheets (e.g. Quill, Cropperjs)
    container.querySelectorAll('link[data-page-link]').forEach(function (lk) {
      var id = lk.getAttribute('data-page-link');
      var href = lk.getAttribute('href');
      if (document.querySelector('link[href="' + href + '"]')) { lk.remove(); return; }
      var existing = document.getElementById('page-link-' + id);
      if (existing) existing.remove();
      var newLk = document.createElement('link');
      newLk.rel = 'stylesheet'; newLk.href = href;
      newLk.id = 'page-link-' + id;
      document.head.appendChild(newLk);
      lk.remove();
    });
  }

  // Re-init common behaviours on newly loaded content
  function reInitContent(container) {
    container.querySelectorAll('.alert').forEach(function (a) {
      setTimeout(function () {
        a.style.transition = 'all .5s';
        a.style.opacity = '0';
        setTimeout(function () { a.remove(); }, 500);
      }, 4000);
    });
    bindConfirmLinks(container);
    // Re-bind dark mode toggle if it appears in AJAX-loaded content
    if (window.darkModeBindToggles) window.darkModeBindToggles();
  }

  function navigate(cleanHref, push) {
    if (busy) return;
    busy = true;
    dimContent(true);

    // Build AJAX URL: append ?_ajax=1 (keep any existing query params)
    var ajaxUrl = cleanHref + (cleanHref.indexOf('?') !== -1 ? '&' : '?') + '_ajax=1';

    fetch(ajaxUrl, { credentials: 'same-origin', cache: 'no-store' })
      .then(function (res) {
        if (res.url && res.url.indexOf('login.php') !== -1) {
          window.location.href = res.url;
          return null;
        }
        if (!res.ok) throw new Error('HTTP ' + res.status);
        return res.text();
      })
      .then(function (html) {
        if (html === null) return;

        // The server returned:
        // <div class="admin-content" data-page-title="..." data-topbar-title="...">
        //   ... page body ...
        // </div>
        var tmp = document.createElement('div');
        tmp.innerHTML = html;
        var incoming = tmp.querySelector('.admin-content');

        if (!incoming) {
          // Not the expected fragment — full reload
          window.location.href = cleanHref;
          return;
        }

        var pageTitle   = incoming.getAttribute('data-page-title')   || document.title;
        var topbarTitle = incoming.getAttribute('data-topbar-title')  || '';

        // Swap content
        var contentEl = document.querySelector('.admin-content');
        contentEl.innerHTML = incoming.innerHTML;

        // Re-inject page-specific styles, re-run scripts, re-init widgets
        reInjectStyles(contentEl);
        reExecScripts(contentEl);
        reInitContent(contentEl);

        // Update meta
        document.title = pageTitle;
        var topbarEl = document.querySelector('.topbar-title');
        if (topbarEl && topbarTitle) topbarEl.textContent = topbarTitle;

        // Sidebar active state
        syncSidebar(cleanHref);

        // Push clean URL (no ?_ajax=1)
        if (push !== false) {
          history.pushState({ href: cleanHref }, pageTitle, cleanHref);
        }

        window.scrollTo(0, 0);
      })
      .catch(function () {
        window.location.href = cleanHref;
      })
      .finally(function () {
        dimContent(false);
        busy = false;
      });
  }

  // ── Intercept sidebar link clicks ──────────────────────────────────────────
  document.addEventListener('click', function (e) {
    var link = e.target.closest('.sidebar-link');
    if (!link) return;
    var href = link.getAttribute('href') || '';
    if (!href) return;
    if (link.getAttribute('target') === '_blank') return;
    if (href.indexOf('logout') !== -1) return;
    // Skip AJAX for links that need full page load (e.g. edit forms with GET params)
    if (link.hasAttribute('data-full-load')) return;
    e.preventDefault();
    navigate(href, true);
  });

  // ── Browser back / forward ─────────────────────────────────────────────────
  window.addEventListener('popstate', function (e) {
    if (e.state && e.state.href) {
      navigate(e.state.href, false);
    }
  });

  // Seed history with current page
  history.replaceState({ href: window.location.href.replace(/[?&]_ajax=1/, '') }, document.title, window.location.href.replace(/[?&]_ajax=1/, ''));

  // Custom confirm modal defined at top level

})();