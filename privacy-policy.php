<?php
require_once 'includes/header.php';
$page_title = 'Privacy Policy';
$meta_desc  = 'Read our Privacy Policy to understand how we collect, use, and protect your personal information.';
?>

<div style="background:var(--white);padding:80px 0 50px;border-bottom:1px solid var(--border)">
  <div class="container-sm" style="text-align:center">
    <div style="font-size:3rem;margin-bottom:20px">🔒</div>
    <h1 style="font-size:3rem;margin-bottom:16px">Privacy Policy</h1>
    <p style="color:var(--ink-muted);font-size:0.95rem">Last updated: <?= date('F d, Y') ?></p>
  </div>
</div>

<section class="section">
  <div class="container-sm" style="max-width:780px">

    <div style="background:var(--cream);border-left:4px solid var(--pistachio-dark);padding:16px 20px;border-radius:0 8px 8px 0;margin-bottom:40px;font-size:0.95rem;color:var(--ink-muted)">
      Your privacy is important to us. This policy explains what information we collect, how we use it, and your rights regarding your data.
    </div>

    <?php
    $sections = [
      ['icon'=>'📋','title'=>'1. Information We Collect','content'=>'
        <p>We may collect the following types of information when you use <strong><?= siteName() ?></strong>:</p>
        <ul>
          <li><strong>Account Information:</strong> When you register, we collect your name, email address, and password (stored securely as a hash).</li>
          <li><strong>Profile Information:</strong> Optional details such as your bio, profile picture, and website URL.</li>
          <li><strong>Usage Data:</strong> Pages visited, time spent, links clicked, and browser/device information collected automatically via server logs.</li>
          <li><strong>Communications:</strong> Messages you send through our contact form or comments you post on articles.</li>
          <li><strong>Newsletter:</strong> Your email address if you subscribe to our newsletter.</li>
        </ul>
      '],
      ['icon'=>'🎯','title'=>'2. How We Use Your Information','content'=>'
        <p>We use the collected information to:</p>
        <ul>
          <li>Provide, operate, and improve our website and services.</li>
          <li>Personalize your experience and show content relevant to your interests.</li>
          <li>Send newsletters and updates (only if you have subscribed).</li>
          <li>Respond to your comments, questions, and support requests.</li>
          <li>Detect and prevent spam, abuse, or fraudulent activity.</li>
          <li>Analyze usage trends to improve website performance.</li>
        </ul>
      '],
      ['icon'=>'🍪','title'=>'3. Cookies & Tracking','content'=>'
        <p>We use cookies and similar technologies to enhance your browsing experience. These include:</p>
        <ul>
          <li><strong>Session Cookies:</strong> Used to keep you logged in during your visit. Deleted when you close your browser.</li>
          <li><strong>Preference Cookies:</strong> Store your settings such as theme or language preferences.</li>
          <li><strong>Analytics Cookies:</strong> Help us understand how visitors interact with our website (e.g., Google Analytics).</li>
        </ul>
        <p>You can control cookies through your browser settings. Disabling cookies may affect some features of this website. See our <a href="<?= SITE_URL ?>/cookie-policy.php" style="color:var(--pistachio-dark)">Cookie Policy</a> for more details.</p>
      '],
      ['icon'=>'🤝','title'=>'4. Information Sharing','content'=>'
        <p>We do <strong>not</strong> sell, trade, or rent your personal information to third parties. We may share data only in the following cases:</p>
        <ul>
          <li><strong>Service Providers:</strong> Trusted third-party services that help us operate the website (e.g., hosting, email delivery), bound by confidentiality agreements.</li>
          <li><strong>Legal Requirements:</strong> If required by law, court order, or governmental authority.</li>
          <li><strong>Protection of Rights:</strong> To protect the rights, property, or safety of <?= siteName() ?>, our users, or the public.</li>
        </ul>
      '],
      ['icon'=>'🔐','title'=>'5. Data Security','content'=>'
        <p>We take reasonable measures to protect your personal information, including:</p>
        <ul>
          <li>Passwords are hashed using industry-standard bcrypt encryption — we never store plain-text passwords.</li>
          <li>CSRF tokens to protect form submissions from cross-site request forgery.</li>
          <li>Regular security reviews and software updates.</li>
        </ul>
        <p>However, no method of transmission over the Internet is 100% secure. We encourage you to use a strong, unique password and keep it confidential.</p>
      '],
      ['icon'=>'👤','title'=>'6. Your Rights','content'=>'
        <p>You have the following rights regarding your personal data:</p>
        <ul>
          <li><strong>Access:</strong> Request a copy of the personal data we hold about you.</li>
          <li><strong>Correction:</strong> Update or correct inaccurate information via your profile settings.</li>
          <li><strong>Deletion:</strong> Request deletion of your account and associated data.</li>
          <li><strong>Opt-out:</strong> Unsubscribe from newsletters at any time via the unsubscribe link in any email.</li>
        </ul>
        <p>To exercise any of these rights, please contact us via our <a href="<?= SITE_URL ?>/contact.php" style="color:var(--pistachio-dark)">Contact Page</a>.</p>
      '],
      ['icon'=>'🧒','title'=>'7. Children\'s Privacy','content'=>'
        <p><?= siteName() ?> is not intended for children under the age of 13. We do not knowingly collect personal information from children. If you believe we have inadvertently collected such information, please contact us immediately and we will delete it.</p>
      '],
      ['icon'=>'🔄','title'=>'8. Changes to This Policy','content'=>'
        <p>We may update this Privacy Policy from time to time. When we do, we will revise the "Last updated" date at the top of this page. We encourage you to review this policy periodically. Continued use of the website after changes constitutes your acceptance of the updated policy.</p>
      '],
      ['icon'=>'📬','title'=>'9. Contact Us','content'=>'
        <p>If you have questions or concerns about this Privacy Policy, please reach out to us:</p>
        <ul>
          <li><strong>Website:</strong> <a href="<?= SITE_URL ?>/contact.php" style="color:var(--pistachio-dark)"><?= SITE_URL ?>/contact.php</a></li>
          <li><strong>Email:</strong> Use the contact form on our website.</li>
        </ul>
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
      <p style="color:var(--ink-muted);margin-bottom:12px">Have questions about your privacy?</p>
      <a href="<?= SITE_URL ?>/contact.php" class="btn btn-primary">Contact Us</a>
    </div>

  </div>
</section>

<?php require_once 'includes/footer.php'; ?>