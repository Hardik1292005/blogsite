<?php
require_once 'config/database.php';
$page_title = 'Categories';
$page_description = 'Browse all article categories on ' . siteName();
require_once 'includes/header.php';

// Fetch all categories with post count
$cats_q = $conn->query("
  SELECT c.*, COUNT(p.id) as post_count
  FROM categories c
  LEFT JOIN posts p ON p.category_id = c.id AND p.status = 'published'
  GROUP BY c.id
  ORDER BY post_count DESC, c.name ASC
");
$categories = [];
while ($row = $cats_q->fetch_assoc()) $categories[] = $row;

$total_cats  = count($categories);
$total_posts = array_sum(array_column($categories, 'post_count'));
?>

<!-- Page Hero -->
<div style="background:linear-gradient(135deg,var(--pistachio-pale),var(--cream));padding:60px 0 48px;border-bottom:1px solid var(--border)">
  <div class="container">
    <div class="breadcrumb">
      <a href="<?= SITE_URL ?>">Home</a>
      <span class="breadcrumb-sep">/</span>
      <span>Categories</span>
    </div>
    <h1 style="font-size:2.6rem;margin:16px 0 10px">Browse Categories</h1>
    <p style="color:var(--ink-muted);font-size:1.05rem;max-width:520px">
      Explore articles by topic — <?= number_format($total_posts) ?> articles across <?= $total_cats ?> categories.
    </p>
  </div>
</div>

<!-- Categories Grid -->
<section class="section">
  <div class="container">

    <?php if (!empty($categories)): ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:24px">
      <?php foreach ($categories as $cat):
        $icon  = !empty($cat['icon']) ? $cat['icon'] : '📁';
        $count = (int)$cat['post_count'];
      ?>
      <a href="<?= SITE_URL ?>/category.php?slug=<?= urlencode($cat['slug']) ?>"
         style="display:block;background:var(--white);border:1px solid var(--border);
                border-radius:var(--radius-md);padding:28px 24px;text-decoration:none;
                transition:transform 0.2s,box-shadow 0.2s,border-color 0.2s;
                /* Prevent card from being blown open by long unbroken text */
                min-width:0;overflow:hidden;"
         onmouseover="this.style.transform='translateY(-4px)';this.style.boxShadow='var(--shadow-md)';this.style.borderColor='var(--pistachio)'"
         onmouseout="this.style.transform='';this.style.boxShadow='';this.style.borderColor='var(--border)'">

        <!-- Icon -->
        <div style="font-size:2.4rem;margin-bottom:14px;line-height:1"><?= $icon ?></div>

        <!-- Name — wraps on unbroken strings instead of overflowing -->
        <h3 style="font-size:1.1rem;color:var(--ink);margin-bottom:6px;
                   font-family:var(--font-display);
                   word-break:break-word;overflow-wrap:break-word;">
          <?= htmlspecialchars($cat['name']) ?>
        </h3>

        <!-- Description — clamp to 2 lines, still word-wraps -->
        <?php if (!empty($cat['description'])): ?>
        <p style="font-size:0.85rem;color:var(--ink-muted);line-height:1.5;margin-bottom:14px;
                  display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;
                  word-break:break-word;overflow-wrap:break-word;">
          <?= htmlspecialchars($cat['description']) ?>
        </p>
        <?php else: ?>
        <div style="margin-bottom:14px"></div>
        <?php endif; ?>

        <!-- Post count badge -->
        <span style="display:inline-flex;align-items:center;gap:5px;
                     background:var(--pistachio-pale);color:var(--pistachio-dark);
                     font-size:0.78rem;font-weight:600;padding:4px 12px;border-radius:100px">
          📄 <?= $count ?> Article<?= $count !== 1 ? 's' : '' ?>
        </span>
      </a>
      <?php endforeach; ?>
    </div>

    <?php else: ?>
    <div class="empty-state">
      <div class="empty-state-icon">📂</div>
      <h3>No categories yet</h3>
      <p>Categories will appear here once they've been created.</p>
      <a href="<?= SITE_URL ?>/blog.php" class="btn btn-primary mt-4">Browse All Articles</a>
    </div>
    <?php endif; ?>

  </div>
</section>

<?php require_once 'includes/footer.php'; ?>