</div><!-- end admin-content -->
</div><!-- end admin-main -->

<script src="../assets/js/dark-mode.js?v=<?= filemtime(__DIR__.'/../assets/js/dark-mode.js') ?>"></script>
<script src="../assets/js/admin.js?v=<?= filemtime(__DIR__.'/../assets/js/admin.js') ?>"></script>
<script>
const sidebarToggle = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('adminSidebar');
sidebarToggle?.addEventListener('click', () => sidebar.classList.toggle('open'));
if (window.innerWidth <= 900) {
  sidebarToggle && (sidebarToggle.style.display = 'block');
}
document.querySelectorAll('.alert').forEach(a => {
  setTimeout(() => { a.style.transition='all .5s'; a.style.opacity='0'; setTimeout(()=>a.remove(),500); }, 4000);
});
<?php if(isset($extra_script)) echo $extra_script; ?>
</script>
</body>
</html>