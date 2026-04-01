<?php
require_once 'includes/header.php';
$page_title = 'About Us';
?>

<div style="background:var(--white);padding:80px 0 60px;border-bottom:1px solid var(--border)">
  <div class="container-sm" style="text-align:center">
    <div style="font-size:3rem;margin-bottom:20px">✍️</div>
    <h1 style="font-size:3rem;margin-bottom:20px">About <?= siteName() ?></h1>
    <p style="font-size:1.1rem;color:var(--ink-muted);line-height:1.9;max-width:600px;margin:0 auto">
      We are a community of passionate writers, thinkers, and creators dedicated to sharing
      knowledge, ideas, and insights that make a difference.
    </p>
  </div>
</div>

<section class="section">
  <div class="container-sm">
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:60px;align-items:center;margin-bottom:80px">
      <div>
        <div class="section-label">Our Mission</div>
        <h2 style="font-size:2rem;margin-bottom:20px">Sharing Knowledge,<br>Building Communities</h2>
        <p style="color:var(--ink-muted);line-height:1.9;margin-bottom:16px">
          <?= siteName() ?> was founded with a simple belief: great ideas deserve to be shared.
          We provide a platform for writers, professionals, and creators to publish their best work
          and connect with curious readers around the world.
        </p>
        <p style="color:var(--ink-muted);line-height:1.9">
          From technology tutorials to marketing strategies, from design principles to business insights —
          we cover topics that help you grow professionally and personally.
        </p>
      </div>
      <div style="background:var(--pistachio-pale);border-radius:var(--radius-lg);padding:40px;text-align:center">
        <div style="font-size:4rem;margin-bottom:16px">🌿</div>
        <h3 style="margin-bottom:12px">Why <?= siteName() ?>?</h3>
        <p style="color:var(--ink-muted);font-size:0.92rem;line-height:1.8">
          Quality over quantity. Every article published on our platform is carefully crafted,
          fact-checked, and designed to provide real value to our readers.
        </p>
      </div>
    </div>

    <!-- Values -->
    <div style="margin-bottom:80px">
      <div style="text-align:center;margin-bottom:40px">
        <div class="section-label">Our Values</div>
        <h2 style="font-size:2rem">What We Stand For</h2>
      </div>
      <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:24px">
        <?php foreach([
          ['🎯','Accuracy','We verify every fact and cite reliable sources.'],
          ['💡','Originality','Fresh perspectives that add genuine value.'],
          ['🤝','Community','Building real connections between readers and writers.'],
          ['📱','Accessibility','Content designed for everyone, on any device.'],
          ['🔒','Privacy','Your data is yours — we never sell or misuse it.'],
          ['⚡','Quality','High editorial standards in every single article.'],
        ] as [$icon,$title,$desc]): ?>
        <div style="background:var(--white);border-radius:var(--radius-md);padding:28px;border:1px solid var(--border);text-align:center">
          <div style="font-size:2rem;margin-bottom:12px"><?= $icon ?></div>
          <h3 style="font-size:1.1rem;margin-bottom:8px"><?= $title ?></h3>
          <p style="font-size:0.88rem;color:var(--ink-muted)"><?= $desc ?></p>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- CTA -->
    <div style="background:linear-gradient(135deg,var(--pistachio),var(--pistachio-dark));border-radius:var(--radius-lg);padding:60px;text-align:center;color:white">
      <h2 style="font-size:2rem;margin-bottom:16px;color:white">Ready to Join Us?</h2>
      <p style="color:rgba(255,255,255,0.85);margin-bottom:32px;font-size:1.05rem">
        Start writing, reading, and connecting with our growing community.
      </p>
      <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap">
        <a href="login.php?mode=register" class="btn btn-secondary btn-lg">Create Free Account →</a>
        <a href="blog.php" class="btn" style="background:rgba(255,255,255,0.15);color:white;border-color:rgba(255,255,255,0.3)" >Browse Articles</a>
      </div>
    </div>
  </div>
</section>

<?php require_once 'includes/footer.php'; ?>