<?php
require_once 'includes/header.php';
$page_title = 'Terms of Use';
$meta_desc  = 'Read our Terms of Use to understand the rules and guidelines for using our website.';
?>

<div style="background:var(--white);padding:80px 0 50px;border-bottom:1px solid var(--border)">
  <div class="container-sm" style="text-align:center">
    <div style="font-size:3rem;margin-bottom:20px">📜</div>
    <h1 style="font-size:3rem;margin-bottom:16px">Terms of Use</h1>
    <p style="color:var(--ink-muted);font-size:0.95rem">Last updated: <?= date('F d, Y') ?></p>
  </div>
</div>

<section class="section">
  <div class="container-sm" style="max-width:780px">

    <div style="background:var(--cream);border-left:4px solid var(--pistachio-dark);padding:16px 20px;border-radius:0 8px 8px 0;margin-bottom:40px;font-size:0.95rem;color:var(--ink-muted)">
      By accessing or using <strong><?= siteName() ?></strong>, you agree to be bound by these Terms of Use. Please read them carefully before using our website.
    </div>

    <?php
    $sections = [
      ['icon'=>'✅','title'=>'1. Acceptance of Terms','content'=>'
        <p>By accessing and using <?= siteName() ?> ("the Website"), you accept and agree to be bound by these Terms of Use and our <a href="'.SITE_URL.'/privacy-policy.php" style="color:var(--pistachio-dark)">Privacy Policy</a>. If you do not agree to these terms, please do not use this website.</p>
        <p>We reserve the right to modify these terms at any time. Your continued use of the website after changes are posted constitutes your acceptance of the revised terms.</p>
      '],
      ['icon'=>'👥','title'=>'2. User Accounts','content'=>'
        <p>To access certain features, you may need to register for an account. You agree to:</p>
        <ul>
          <li>Provide accurate, current, and complete registration information.</li>
          <li>Maintain the security of your password and account.</li>
          <li>Notify us immediately of any unauthorized use of your account.</li>
          <li>Take responsibility for all activities that occur under your account.</li>
        </ul>
        <p>We reserve the right to suspend or terminate accounts that violate these terms.</p>
      '],
      ['icon'=>'✍️','title'=>'3. User-Generated Content','content'=>'
        <p>When you submit content (posts, comments, profile information) to <?= siteName() ?>, you agree that:</p>
        <ul>
          <li>You own or have the necessary rights to the content you post.</li>
          <li>Your content does not violate any third-party rights including copyright, trademark, or privacy rights.</li>
          <li>You grant us a non-exclusive, worldwide, royalty-free license to display and distribute your content on this platform.</li>
          <li>We may remove any content that violates these terms at our discretion.</li>
        </ul>
      '],
      ['icon'=>'🚫','title'=>'4. Prohibited Conduct','content'=>'
        <p>You agree NOT to use this website to:</p>
        <ul>
          <li>Post content that is illegal, harmful, threatening, abusive, harassing, defamatory, or obscene.</li>
          <li>Impersonate any person or entity or misrepresent your affiliation.</li>
          <li>Distribute spam, unsolicited messages, or malicious code.</li>
          <li>Attempt to gain unauthorized access to any part of the website or its systems.</li>
          <li>Scrape, crawl, or data-mine the website without prior written permission.</li>
          <li>Post content that infringes on any intellectual property rights.</li>
          <li>Engage in any activity that disrupts or interferes with the website\'s functionality.</li>
        </ul>
      '],
      ['icon'=>'©️','title'=>'5. Intellectual Property','content'=>'
        <p>All content on <?= siteName() ?> — including text, graphics, logos, icons, and software — is the property of <?= siteName() ?> or its content creators and is protected by applicable copyright laws.</p>
        <ul>
          <li>You may share our articles with proper attribution and a link back to the original post.</li>
          <li>You may not reproduce, republish, or distribute our content for commercial purposes without written permission.</li>
          <li>The <?= siteName() ?> name and logo may not be used without our prior written consent.</li>
        </ul>
      '],
      ['icon'=>'🔗','title'=>'6. Third-Party Links','content'=>'
        <p>Our website may contain links to third-party websites. These links are provided for your convenience only. We have no control over the content of those sites and accept no responsibility for them or for any loss or damage that may arise from your use of them.</p>
      '],
      ['icon'=>'⚠️','title'=>'7. Disclaimer of Warranties','content'=>'
        <p>The website and its content are provided on an "as is" and "as available" basis without any warranties of any kind, either express or implied. We do not warrant that:</p>
        <ul>
          <li>The website will be uninterrupted, error-free, or secure.</li>
          <li>Any information on the website is accurate, complete, or current.</li>
          <li>The website is free of viruses or other harmful components.</li>
        </ul>
      '],
      ['icon'=>'⚖️','title'=>'8. Limitation of Liability','content'=>'
        <p>To the fullest extent permitted by law, <?= siteName() ?> shall not be liable for any indirect, incidental, special, consequential, or punitive damages arising from your use of (or inability to use) the website or its content, even if we have been advised of the possibility of such damages.</p>
      '],
      ['icon'=>'🌍','title'=>'9. Governing Law','content'=>'
        <p>These Terms of Use shall be governed by and construed in accordance with applicable laws. Any disputes arising under these terms shall be resolved through good-faith negotiation. If unresolved, disputes will be submitted to the competent courts of the applicable jurisdiction.</p>
      '],
      ['icon'=>'📬','title'=>'10. Contact Us','content'=>'
        <p>If you have any questions about these Terms of Use, please contact us through our <a href="'.SITE_URL.'/contact.php" style="color:var(--pistachio-dark)">Contact Page</a>.</p>
      '],
    ];
    foreach($sections as $s): ?>
    <div style="margin-bottom:40px">
      <h2 style="font-size:1.4rem;margin-bottom:14px;display:flex;align-items:center;gap:10px">
        <span><?= $s['icon'] ?></span><?= $s['title'] ?>
      </h2>
      <div style="color:var(--ink-muted);line-height:1.9;font-size:0.97rem">
        <?= $s['content'] ?>
      </div>
    </div>
    <?php endforeach; ?>

    <div style="background:var(--cream);padding:24px;border-radius:12px;text-align:center;margin-top:40px">
      <p style="color:var(--ink-muted);margin-bottom:12px">Have questions about our Terms of Use?</p>
      <a href="<?= SITE_URL ?>/contact.php" class="btn btn-primary">Contact Us</a>
    </div>

  </div>
</section>

<?php require_once 'includes/footer.php'; ?>