<?php
$admin_page  = 'analytics';
$admin_title = 'Analytics';

$extra_head = ''; // styles output inline for AJAX nav compatibility

require_once __DIR__ . '/header.php';

?><style data-page-style="analytics">
.chart-skeleton {
  position:relative; overflow:hidden;
  background: var(--cream, #f5f5f0);
  border-radius: 10px; height: 200px;
}
.chart-skeleton::after {
  content:""; position:absolute; inset:0;
  background: linear-gradient(90deg,transparent 25%,rgba(255,255,255,0.6) 50%,transparent 75%);
  background-size: 200% 100%;
  animation: shimmer 1.4s infinite;
}
@keyframes shimmer { 0%{background-position:200% 0} 100%{background-position:-200% 0} }
[data-theme="dark"] .chart-skeleton { background: #252830; }
[data-theme="dark"] .chart-skeleton::after {
  background: linear-gradient(90deg,transparent 25%,rgba(255,255,255,0.06) 50%,transparent 75%);
  background-size:200% 100%; animation:shimmer 1.4s infinite;
}
canvas.chart-ready { animation: fadeIn .4s ease; }
@keyframes fadeIn { from{opacity:0;transform:translateY(6px)} to{opacity:1;transform:none} }
</style><?php

// Authors see only their own data; admin/editor see site-wide
$is_author_only = isAuthor() && !isEditor() && !isAdmin();
$author_id      = (int)$_SESSION['user_id'];
$post_scope2    = $is_author_only ? "AND author_id = $author_id" : "";
$post_scope     = $is_author_only ? "AND p.author_id = $author_id" : "";

// ── KPI stats ────────────────────────────────────────────────────────────────
$total_views  = $conn->query("SELECT COALESCE(SUM(views),0) as c FROM posts WHERE 1=1 $post_scope2")->fetch_assoc()['c'];
$total_posts  = $conn->query("SELECT COUNT(*) as c FROM posts WHERE status='published' $post_scope2")->fetch_assoc()['c'];
$total_drafts = $conn->query("SELECT COUNT(*) as c FROM posts WHERE status='draft' $post_scope2")->fetch_assoc()['c'];
$total_likes  = $conn->query("SELECT COALESCE(SUM(likes),0) as c FROM posts WHERE 1=1 $post_scope2")->fetch_assoc()['c'];
$avg_views_pp = $total_posts > 0 ? round($total_views / $total_posts) : 0;
$avg_words    = $conn->query("SELECT AVG(LENGTH(content)-LENGTH(REPLACE(content,' ',''))) as w FROM posts WHERE status='published' $post_scope2")->fetch_assoc()['w'];
$avg_read     = $avg_words ? ceil($avg_words / 200) : 0;

if ($is_author_only) {
    $total_comments = $conn->query("SELECT COUNT(*) as c FROM comments cm JOIN posts p ON cm.post_id=p.id WHERE cm.status='approved' AND p.author_id=$author_id")->fetch_assoc()['c'];
} else {
    $total_comments    = $conn->query("SELECT COUNT(*) as c FROM comments WHERE status='approved'")->fetch_assoc()['c'];
    $total_subscribers = $conn->query("SELECT COUNT(*) as c FROM newsletter")->fetch_assoc()['c'];
    $total_users       = $conn->query("SELECT COUNT(*) as c FROM users")->fetch_assoc()['c'];
}

// ── Charts data ───────────────────────────────────────────────────────────────
$r = $conn->query("SELECT DATE_FORMAT(created_at,'%Y-%m') as m, COALESCE(SUM(views),0) as v FROM posts WHERE created_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) $post_scope2 GROUP BY m ORDER BY m");
$vm_labels=[]; $vm_data=[];
while($x=$r->fetch_assoc()){$vm_labels[]=date('M Y',strtotime($x['m'].'-01'));$vm_data[]=(int)$x['v'];}

$r = $conn->query("SELECT DATE_FORMAT(created_at,'%Y-%m') as m, COUNT(*) as c FROM posts WHERE created_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) $post_scope2 GROUP BY m ORDER BY m");
$pm_labels=[]; $pm_data=[];
while($x=$r->fetch_assoc()){$pm_labels[]=date('M Y',strtotime($x['m'].'-01'));$pm_data[]=(int)$x['c'];}

if ($is_author_only) {
    $r = $conn->query("SELECT DATE_FORMAT(cm.created_at,'%Y-%m') as m, COUNT(*) as c FROM comments cm JOIN posts p ON cm.post_id=p.id WHERE cm.status='approved' AND p.author_id=$author_id AND cm.created_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) GROUP BY m ORDER BY m");
} else {
    $r = $conn->query("SELECT DATE_FORMAT(created_at,'%Y-%m') as m, COUNT(*) as c FROM comments WHERE status='approved' AND created_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) GROUP BY m ORDER BY m");
}
$cm_labels=[]; $cm_data=[];
while($x=$r->fetch_assoc()){$cm_labels[]=date('M Y',strtotime($x['m'].'-01'));$cm_data[]=(int)$x['c'];}

$by_cat = $conn->query("SELECT c.name, COUNT(p.id) as count FROM categories c LEFT JOIN posts p ON c.id=p.category_id AND p.status='published' $post_scope GROUP BY c.id HAVING count>0 ORDER BY count DESC");
$cat_labels=[]; $cat_data=[]; $cat_colors=[];
$palette=['#87AE73','#C8A882','#7BA3C8','#B87BA3','#C8B87B','#82AE87','#AE8782','#87AEC8'];
$i=0;
while($x=$by_cat->fetch_assoc()){$cat_labels[]=$x['name'];$cat_data[]=(int)$x['count'];$cat_colors[]=$palette[$i++%count($palette)];}

$top_posts = $conn->query("SELECT p.title,p.slug,p.views,p.likes,p.id,p.created_at,p.is_members_only,u.name as author_name,c.name as cat_name FROM posts p LEFT JOIN users u ON p.author_id=u.id LEFT JOIN categories c ON p.category_id=c.id WHERE p.status='published' $post_scope ORDER BY p.views DESC LIMIT 10");

if (!$is_author_only) {
    $r=$conn->query("SELECT DATE_FORMAT(subscribed_at,'%Y-%m') as m,COUNT(*) as c FROM newsletter WHERE subscribed_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) GROUP BY m ORDER BY m");
    $sm_labels=[]; $sm_data=[];
    while($x=$r->fetch_assoc()){$sm_labels[]=date('M Y',strtotime($x['m'].'-01'));$sm_data[]=(int)$x['c'];}
    $r=$conn->query("SELECT DATE_FORMAT(created_at,'%Y-%m') as m,COUNT(*) as c FROM users WHERE created_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) GROUP BY m ORDER BY m");
    $um_labels=[]; $um_data=[];
    while($x=$r->fetch_assoc()){$um_labels[]=date('M Y',strtotime($x['m'].'-01'));$um_data[]=(int)$x['c'];}
    $r=$conn->query("SELECT role,COUNT(*) as c FROM users GROUP BY role ORDER BY c DESC");
    $role_labels=[]; $role_data=[];
    while($x=$r->fetch_assoc()){$role_labels[]=ucfirst($x['role']);$role_data[]=(int)$x['c'];}

    // Site-wide membership charts
    $r=$conn->query("SELECT DATE_FORMAT(started_at,'%Y-%m') as m, COUNT(*) as c FROM membership_subscriptions WHERE status IN ('active','cancelled','expired') AND started_at IS NOT NULL AND started_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) GROUP BY m ORDER BY m");
    $adm_mem_labels=[]; $adm_mem_data=[];
    while($x=$r->fetch_assoc()){$adm_mem_labels[]=date('M Y',strtotime($x['m'].'-01'));$adm_mem_data[]=(int)$x['c'];}

    $r=$conn->query("SELECT DATE_FORMAT(started_at,'%Y-%m') as m, SUM(amount_paid) as rev FROM membership_subscriptions WHERE status IN ('active','cancelled') AND started_at IS NOT NULL AND started_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) GROUP BY m ORDER BY m");
    $adm_rev_labels=[]; $adm_rev_data=[];
    while($x=$r->fetch_assoc()){$adm_rev_labels[]=date('M Y',strtotime($x['m'].'-01'));$adm_rev_data[]=(float)$x['rev'];}

    $r=$conn->query("SELECT status, COUNT(*) as c FROM membership_subscriptions GROUP BY status");
    $adm_ms_labels=[]; $adm_ms_data=[]; $adm_ms_colors=[];
    $status_color_map=['active'=>'#87AE73','pending'=>'#C8B87B','cancelled'=>'#C8A882','expired'=>'#7BA3C8'];
    while($x=$r->fetch_assoc()){$adm_ms_labels[]=ucfirst($x['status']);$adm_ms_data[]=(int)$x['c'];$adm_ms_colors[]=$status_color_map[$x['status']]??'#aaa';}

    // Top earning authors by membership
    $top_authors_mem = $conn->query("SELECT u.name, SUM(ms.amount_paid) as total, COUNT(ms.id) as members FROM membership_subscriptions ms JOIN users u ON ms.author_id=u.id WHERE ms.status IN ('active','cancelled') GROUP BY ms.author_id ORDER BY total DESC LIMIT 5");

    // Active plans across the site
    $r = $conn->query("SELECT u.name as author, mp.title, mp.price FROM membership_plans mp JOIN users u ON mp.author_id=u.id WHERE mp.is_active=1 ORDER BY mp.price DESC");
    $aplan_labels=[]; $aplan_data=[];
    while($x=$r->fetch_assoc()){
        $aplan_labels[]=$x['author'].' — '.$x['title'];
        $aplan_data[]=(float)$x['price'];
    }
    $total_active_plan_count = count($aplan_data);
}

// Membership chart data (author only)
if ($is_author_only) {
    // Members joined per month
    $r = $conn->query("SELECT DATE_FORMAT(started_at,'%Y-%m') as m, COUNT(*) as c FROM membership_subscriptions WHERE author_id=$author_id AND status IN ('active','cancelled','expired') AND started_at IS NOT NULL AND started_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) GROUP BY m ORDER BY m");
    $mem_labels=[]; $mem_data=[];
    while($x=$r->fetch_assoc()){$mem_labels[]=date('M Y',strtotime($x['m'].'-01'));$mem_data[]=(int)$x['c'];}

    // Revenue per month
    $r = $conn->query("SELECT DATE_FORMAT(started_at,'%Y-%m') as m, SUM(amount_paid) as rev FROM membership_subscriptions WHERE author_id=$author_id AND status IN ('active','cancelled') AND started_at IS NOT NULL AND started_at>=DATE_SUB(NOW(),INTERVAL 12 MONTH) GROUP BY m ORDER BY m");
    $rev_labels=[]; $rev_data=[];
    while($x=$r->fetch_assoc()){$rev_labels[]=date('M Y',strtotime($x['m'].'-01'));$rev_data[]=(float)$x['rev'];}

    // Membership status breakdown
    $r = $conn->query("SELECT status, COUNT(*) as c FROM membership_subscriptions WHERE author_id=$author_id GROUP BY status");
    $mem_status_labels=[]; $mem_status_data=[]; $mem_status_colors=[];
    $status_color_map=['active'=>'#87AE73','pending'=>'#C8B87B','cancelled'=>'#C8A882','expired'=>'#7BA3C8'];
    while($x=$r->fetch_assoc()){$mem_status_labels[]=ucfirst($x['status']);$mem_status_data[]=(int)$x['c'];$mem_status_colors[]=$status_color_map[$x['status']]??'#aaa';}
}
?>

<div class="admin-page-header">
  <div>
    <h1 class="admin-page-title"><?= $is_author_only ? 'My Post Analytics' : 'Analytics Overview' ?></h1>
    <p class="admin-page-subtitle">
      <?php if($is_author_only): ?>Showing stats for <strong><?= htmlspecialchars($_SESSION['name']) ?></strong>'s posts only
      <?php else: ?>Site-wide data for all published content on <?= siteName() ?><?php endif; ?>
    </p>
  </div>
  <div style="font-size:0.82rem;color:var(--ink-muted)">Last updated: <?= date('M j, Y H:i') ?></div>
</div>

<?php if($is_author_only): ?>
<div style="background:var(--pistachio-pale);border:1px solid var(--pistachio-light);border-radius:var(--radius-sm);padding:14px 20px;margin-bottom:24px;display:flex;align-items:center;gap:12px">
  <span style="font-size:1.3rem">✏️</span>
  <div>
    <strong style="color:var(--pistachio-dark)">Author View</strong>
    <span style="color:var(--ink-muted);font-size:0.88rem;margin-left:8px">You are viewing analytics for your own posts only.</span>
  </div>
</div>
<?php endif; ?>

<!-- KPI Cards -->
<?php if(false): // No KPI cards needed ?>
<?php endif; ?>

<!-- Row 1: Views + Posts -->
<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-bottom:24px">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">📈 <?= $is_author_only ? 'My Views by Month' : 'Views by Month' ?></div></div>
    <div class="admin-card-body chart-skeleton"><canvas id="viewsChart" height="200"></canvas></div>
  </div>
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">📝 <?= $is_author_only ? 'My Posts by Month' : 'Posts Published by Month' ?></div></div>
    <div class="admin-card-body chart-skeleton"><canvas id="postsChart" height="200"></canvas></div>
  </div>
</div>

<!-- Row 2: Comments + (Category for author / Subscribers for admin) -->
<div style="display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-bottom:24px">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">💬 <?= $is_author_only ? 'Comments on My Posts' : 'Comments by Month' ?></div></div>
    <div class="admin-card-body chart-skeleton"><canvas id="commentsChart" height="200"></canvas></div>
  </div>
  <?php if($is_author_only): ?>
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">📂 My Posts by Category</div></div>
    <div class="admin-card-body" style="display:flex;align-items:center;justify-content:center">
      <?php if(empty($cat_data)): ?>
      <p style="color:var(--ink-muted)">No categorised posts yet.</p>
      <?php else: ?>
      <canvas id="catChart" style="max-height:240px"></canvas>
      <?php endif; ?>
    </div>
  </div>
  <?php else: ?>
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">✉️ New Subscribers by Month</div></div>
    <div class="admin-card-body chart-skeleton"><canvas id="subsChart" height="200"></canvas></div>
  </div>
  <?php endif; ?>
</div>

<?php if(!$is_author_only): ?>
<!-- Row 3: Category + Roles + Users (admin/editor only) -->
<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:24px;margin-bottom:24px">
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">📂 Posts by Category</div></div>
    <div class="admin-card-body chart-skeleton" style="display:flex;align-items:center;justify-content:center">
      <canvas id="catChart" style="max-height:220px"></canvas>
    </div>
  </div>
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">👥 Users by Role</div></div>
    <div class="admin-card-body chart-skeleton" style="display:flex;align-items:center;justify-content:center">
      <canvas id="roleChart" style="max-height:220px"></canvas>
    </div>
  </div>
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">👤 New Users by Month</div></div>
    <div class="admin-card-body chart-skeleton"><canvas id="usersChart" height="220"></canvas></div>
  </div>
</div>
<?php endif; ?>

<?php if($is_author_only): ?>
<!-- Membership Analytics (author only) -->
<div style="margin-bottom:12px">
  <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px">
    <span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);"><i class="fa-solid fa-star" style="font-size:0.7rem;color:#fff;"></i></span>
    <h2 style="font-size:1.15rem;font-weight:800;color:var(--ink);margin:0">Membership Analytics</h2>
  </div>
  <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:24px;margin-bottom:24px">
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">👥 New Members by Month</div></div>
      <div class="admin-card-body chart-skeleton"><canvas id="memChart" height="200"></canvas></div>
    </div>
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">₹ Revenue by Month</div></div>
      <div class="admin-card-body chart-skeleton"><canvas id="revChart" height="200"></canvas></div>
    </div>
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">📊 Membership Status</div></div>
      <div class="admin-card-body" style="display:flex;align-items:center;justify-content:center">
        <canvas id="memStatusChart" style="max-height:220px"></canvas>
      </div>
    </div>
  </div>
</div>
<?php else: ?>
<!-- Membership Analytics (admin/editor site-wide) -->
<div style="margin-bottom:24px">
  <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px">
    <span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);"><i class="fa-solid fa-star" style="font-size:0.7rem;color:#fff;"></i></span>
    <h2 style="font-size:1.15rem;font-weight:800;color:var(--ink);margin:0">Site-wide Membership Overview</h2>
  </div>
  <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:24px;margin-bottom:24px">
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">👥 New Members by Month</div></div>
      <div class="admin-card-body chart-skeleton"><canvas id="admMemChart" height="200"></canvas></div>
    </div>
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">₹ Total Revenue by Month</div></div>
      <div class="admin-card-body chart-skeleton"><canvas id="admRevChart" height="200"></canvas></div>
    </div>
    <div class="admin-card">
      <div class="admin-card-header"><div class="admin-card-title">📊 Membership Status Breakdown</div></div>
      <div class="admin-card-body" style="display:flex;align-items:center;justify-content:center">
        <canvas id="admMsChart" style="max-height:220px"></canvas>
      </div>
    </div>
    <div class="admin-card">
      <div class="admin-card-header">
        <div class="admin-card-title">👑 Active Membership Plans</div>
        <span style="background:#d1fae5;color:#065f46;font-size:0.75rem;font-weight:700;padding:3px 10px;border-radius:100px"><?= $total_active_plan_count ?> Active</span>
      </div>
      <div class="admin-card-body chart-skeleton"><canvas id="admPlanChart" height="200"></canvas></div>
    </div>
  </div>
  <?php if($top_authors_mem && $top_authors_mem->num_rows > 0): ?>
  <div class="admin-card">
    <div class="admin-card-header"><div class="admin-card-title">🏆 Top Earning Authors (Membership)</div></div>
    <div style="overflow-x:auto">
      <table class="admin-table">
        <thead><tr><th>#</th><th>Author</th><th>Members</th><th>Total Earned</th></tr></thead>
        <tbody>
          <?php $ri=1; while($ta=$top_authors_mem->fetch_assoc()): ?>
          <tr>
            <td style="font-family:var(--font-display);font-size:1.1rem;color:var(--pistachio-light);font-weight:700"><?= $ri++ ?></td>
            <td style="font-weight:600"><?= htmlspecialchars($ta['name']) ?></td>
            <td><?= number_format($ta['members']) ?></td>
            <td style="font-weight:700;color:#d97706">₹<?= number_format($ta['total'], 0) ?></td>
          </tr>
          <?php endwhile; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Top Posts Table -->
<div class="admin-card">
  <div class="admin-card-header">
    <div class="admin-card-title">🔥 <?= $is_author_only ? 'My Top 10 Posts' : 'Top 10 Most Viewed Posts' ?></div>
    <a href="posts.php" class="btn btn-ghost btn-sm">View All</a>
  </div>
  <div style="overflow-x:auto">
    <table class="admin-table">
      <thead>
        <tr>
          <th>#</th><th>Title</th><th>Category</th>
          <?php if(!$is_author_only): ?><th>Author</th><?php endif; ?>
          <th>Views</th><th>Likes</th><th>Comments</th><th>Date</th><th></th>
        </tr>
      </thead>
      <tbody>
        <?php $rank=1; while($p=$top_posts->fetch_assoc()):
          $cc=$conn->query("SELECT COUNT(*) as c FROM comments WHERE post_id={$p['id']} AND status='approved'")->fetch_assoc()['c'];
        ?>
        <tr>
          <td style="font-family:var(--font-display);font-size:1.1rem;color:var(--pistachio-light);font-weight:700"><?= $rank++ ?></td>
          <td class="td-title" style="max-width:240px">
            <a href="<?= SITE_URL ?>/post.php?slug=<?= $p['slug'] ?>" target="_blank"><?= htmlspecialchars($p['title']) ?></a><?php if(!empty($p['is_members_only'])): ?><span style="display:inline-flex;align-items:center;justify-content:center;width:16px;height:16px;min-width:16px;border-radius:50%;background:linear-gradient(135deg,#f6c90e,#d97706);box-shadow:0 1px 4px rgba(217,119,6,.5);margin-left:6px;vertical-align:middle;" title="Members Only"><i class="fa-solid fa-star" style="font-size:0.38rem;color:#fff;line-height:1;"></i></span><?php endif; ?>
          </td>
          <td><?php if($p['cat_name']): ?><span class="status-badge status-author"><?= htmlspecialchars($p['cat_name']) ?></span><?php else: ?>—<?php endif; ?></td>
          <?php if(!$is_author_only): ?><td style="font-size:0.85rem"><?= htmlspecialchars($p['author_name']??'—') ?></td><?php endif; ?>
          <td>
            <div style="display:flex;align-items:center;gap:8px">
              <div style="flex:1;background:var(--cream);border-radius:4px;height:6px;min-width:50px">
                <div style="background:var(--pistachio);height:100%;border-radius:4px;width:<?= $total_views>0?min(100,round($p['views']/$total_views*800)):0 ?>%"></div>
              </div>
              <span style="font-weight:600;font-size:0.9rem"><?= number_format($p['views']) ?></span>
            </div>
          </td>
          <td style="font-size:0.88rem">❤️ <?= number_format($p['likes']) ?></td>
          <td style="font-size:0.88rem">💬 <?= $cc ?></td>
          <td style="font-size:0.82rem;color:var(--ink-muted)"><?= date('M j, Y',strtotime($p['created_at'])) ?></td>
          <td>
            <div class="table-actions">
              <a href="create-post.php?edit=<?= $p['id'] ?>" class="action-link edit" title="Edit"><i class="fa-solid fa-pencil"></i></a>
              <a href="<?= SITE_URL ?>/post.php?slug=<?= $p['slug'] ?>" target="_blank" class="action-link" title="View"><i class="fa-solid fa-eye"></i></a>
            </div>
          </td>
        </tr>
        <?php endwhile; ?>
        <?php if($total_posts==0): ?>
        <tr><td colspan="9" style="text-align:center;padding:48px;color:var(--ink-muted)">
          <div style="font-size:2rem;margin-bottom:8px">📭</div>
          <?= $is_author_only ? "You haven't published any posts yet." : "No published posts found." ?>
          <a href="create-post.php" style="color:var(--pistachio-dark);margin-left:8px">Write your first post →</a>
        </td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
(function() {
  function initCharts() {
    // Destroy any existing chart instances (handles browser back/forward)
    if (window.Chart && Chart.instances) {
      Object.values(Chart.instances).forEach(ch => { try { ch.destroy(); } catch(e){} });
    }

    function mk(id, cfg) {
      const el = document.getElementById(id);
      if (!el) return;
      el.classList.add('chart-ready');
      const body = el.closest('.admin-card-body');
      if (body) body.classList.remove('chart-skeleton');
      try { new Chart(el, cfg); } catch(e) { console.warn('Chart error:', id, e); }
    }

    const cd = {
      responsive: true,
      plugins: { legend: { display: false } },
      scales: {
        x: { grid: { color: 'rgba(0,0,0,0.04)' }, ticks: { font: { size: 11 } } },
        y: { grid: { color: 'rgba(0,0,0,0.04)' }, ticks: { font: { size: 11 } }, beginAtZero: true }
      }
    };
    const g='#87AE73', ga='rgba(135,174,115,0.15)', br='#C8A882', bra='rgba(200,168,130,0.15)';

    mk('viewsChart',   {type:'line',data:{labels:<?=json_encode($vm_labels)?>,datasets:[{label:'Views',data:<?=json_encode($vm_data)?>,borderColor:g,backgroundColor:ga,fill:true,tension:0.4,pointRadius:4,pointBackgroundColor:g}]},options:cd});
    mk('postsChart',   {type:'bar', data:{labels:<?=json_encode($pm_labels)?>,datasets:[{label:'Posts',data:<?=json_encode($pm_data)?>,backgroundColor:g,borderRadius:6}]},options:cd});
    mk('commentsChart',{type:'line',data:{labels:<?=json_encode($cm_labels)?>,datasets:[{label:'Comments',data:<?=json_encode($cm_data)?>,borderColor:br,backgroundColor:bra,fill:true,tension:0.4,pointRadius:4,pointBackgroundColor:br}]},options:cd});

    <?php if($is_author_only && !empty($cat_data)): ?>
    mk('catChart',{type:'doughnut',data:{labels:<?=json_encode($cat_labels)?>,datasets:[{data:<?=json_encode($cat_data)?>,backgroundColor:<?=json_encode($cat_colors)?>,borderWidth:2,borderColor:'#fff'}]},options:{responsive:true,plugins:{legend:{position:'bottom',labels:{font:{size:11},padding:10}}}}});
    <?php elseif(!$is_author_only): ?>
    mk('subsChart',{type:'bar',data:{labels:<?=json_encode($sm_labels)?>,datasets:[{label:'Subscribers',data:<?=json_encode($sm_data)?>,backgroundColor:'#7BA3C8',borderRadius:6}]},options:cd});
    mk('catChart', {type:'doughnut',data:{labels:<?=json_encode($cat_labels)?>,datasets:[{data:<?=json_encode($cat_data)?>,backgroundColor:<?=json_encode($cat_colors)?>,borderWidth:2,borderColor:'#fff'}]},options:{responsive:true,plugins:{legend:{position:'bottom',labels:{font:{size:11},padding:10}}}}});
    mk('roleChart',{type:'doughnut',data:{labels:<?=json_encode($role_labels)?>,datasets:[{data:<?=json_encode($role_data)?>,backgroundColor:['#87AE73','#7BA3C8','#C8A882','#B87BA3'],borderWidth:2,borderColor:'#fff'}]},options:{responsive:true,plugins:{legend:{position:'bottom',labels:{font:{size:11},padding:10}}}}});
    mk('usersChart',{type:'bar',data:{labels:<?=json_encode($um_labels)?>,datasets:[{label:'Users',data:<?=json_encode($um_data)?>,backgroundColor:'#B87BA3',borderRadius:6}]},options:cd});
    <?php endif; ?>

    <?php if($is_author_only): ?>
    mk('memChart',{type:'bar',data:{labels:<?=json_encode($mem_labels)?>,datasets:[{label:'New Members',data:<?=json_encode($mem_data)?>,backgroundColor:'#f59e0b',borderRadius:6}]},options:cd});
    mk('revChart',{type:'bar',data:{labels:<?=json_encode($rev_labels)?>,datasets:[{label:'Revenue (₹)',data:<?=json_encode($rev_data)?>,backgroundColor:'#87AE73',borderRadius:6}]},options:{responsive:true,plugins:{legend:{display:false}},scales:{x:{grid:{color:'rgba(0,0,0,0.04)'},ticks:{font:{size:11}}},y:{beginAtZero:true,grid:{color:'rgba(0,0,0,0.04)'},ticks:{font:{size:11},callback:function(v){return'₹'+v;}}}}}});
    <?php if(!empty($mem_status_data)): ?>
    mk('memStatusChart',{type:'doughnut',data:{labels:<?=json_encode($mem_status_labels)?>,datasets:[{data:<?=json_encode($mem_status_data)?>,backgroundColor:<?=json_encode($mem_status_colors)?>,borderWidth:2,borderColor:'#fff'}]},options:{responsive:true,plugins:{legend:{position:'bottom',labels:{font:{size:11},padding:10}}}}});
    <?php endif; ?>
    <?php else: ?>
    mk('admMemChart',{type:'bar',data:{labels:<?=json_encode($adm_mem_labels)?>,datasets:[{label:'New Members',data:<?=json_encode($adm_mem_data)?>,backgroundColor:'#f59e0b',borderRadius:6}]},options:cd});
    mk('admRevChart',{type:'bar',data:{labels:<?=json_encode($adm_rev_labels)?>,datasets:[{label:'Revenue (₹)',data:<?=json_encode($adm_rev_data)?>,backgroundColor:'#87AE73',borderRadius:6}]},options:{responsive:true,plugins:{legend:{display:false}},scales:{x:{grid:{color:'rgba(0,0,0,0.04)'},ticks:{font:{size:11}}},y:{beginAtZero:true,grid:{color:'rgba(0,0,0,0.04)'},ticks:{font:{size:11},callback:function(v){return'₹'+v;}}}}}});
    <?php if(!empty($adm_ms_data)): ?>
    mk('admMsChart',{type:'doughnut',data:{labels:<?=json_encode($adm_ms_labels)?>,datasets:[{data:<?=json_encode($adm_ms_data)?>,backgroundColor:<?=json_encode($adm_ms_colors)?>,borderWidth:2,borderColor:'#fff'}]},options:{responsive:true,plugins:{legend:{position:'bottom',labels:{font:{size:11},padding:10}}}}});
    <?php endif; ?>
    <?php if(!empty($aplan_data)): ?>
    mk('admPlanChart',{type:'bar',data:{labels:<?=json_encode($aplan_labels)?>,datasets:[{label:'Plan Price (₹)',data:<?=json_encode($aplan_data)?>,backgroundColor:'#87AE73',borderRadius:6}]},options:{responsive:true,indexAxis:'y',plugins:{legend:{display:false}},scales:{x:{beginAtZero:true,grid:{color:'rgba(0,0,0,0.04)'},ticks:{font:{size:11},callback:function(v){return'₹'+v;}}},y:{grid:{display:false},ticks:{font:{size:11}}}}}});
    <?php endif; ?>
    <?php endif; ?>
  }

  // Chart.js is loaded with `defer` — wait until it's ready
  if (window.Chart) {
    initCharts();
  } else {
    // Poll until Chart.js is available (loaded via defer)
    var poll = setInterval(function() {
      if (window.Chart) {
        clearInterval(poll);
        initCharts();
      }
    }, 50);
  }
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>