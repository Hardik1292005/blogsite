/* BlogSite — Dark Mode (apply saved theme on load only)
   Uses user-specific localStorage key (blogsite-theme-{uid}) so each
   user's preference is independent even on a shared browser.
   The toggle button in admin/header.php and profile.php have their own handlers.
   This file just ensures the theme is re-applied after every page load. */
(function () {
  // BLOGSITE_THEME_KEY is set by the inline script in header.php before this runs
  var STORAGE_KEY = window.BLOGSITE_THEME_KEY || 'blogsite-theme-guest';
  var html = document.documentElement;
  var saved = localStorage.getItem(STORAGE_KEY);
  if (saved === 'dark') {
    html.setAttribute('data-theme', 'dark');
  } else if (saved === 'light') {
    html.removeAttribute('data-theme');
  }
})();