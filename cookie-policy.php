<?php
require_once 'includes/header.php';
$page_title = 'Cookie Policy';
$meta_desc  = 'Learn how we use cookies and similar technologies on our website.';
?>

<div style="background:var(--white);padding:80px 0 50px;border-bottom:1px solid var(--border)">
  <div class="container-sm" style="text-align:center">
    <div style="font-size:3rem;margin-bottom:20px">🍪</div>
    <h1 style="font-size:3rem;margin-bottom:16px">Cookie Policy</h1>
    <p style="color:var(--ink-muted);font-size:0.95rem">Last updated: <?= date('F d, Y') ?></p>
  </div>
</div>

<section class="section">
  <div class="container-sm" style="max-width:780px">

    <div style="background:var(--cream);border-left:4px solid var(--pistachio-dark);padding:16px 20px;border-radius:0 8px 8px 0;margin-bottom:40px;font-size:0.95rem;color:var(--ink-muted)">
      This Cookie Policy explains what cookies are, how <strong><?= siteName() ?></strong> uses them, and the choices you have regarding their use.
    </div>

    <!-- What are cookies -->
    <div style="margin-bottom:40px">
      <h2 style="font-size:1.4rem;margin-bottom:14px;display:flex;align-items:center;gap:10px">
        <span>🤔</span> 1. What Are Cookies?
      </h2>
      <div style="color:var(--ink-muted);line-height:1.9;font-size:0.97rem">
        <p>Cookies are small text files that are placed on your device (computer, tablet, or phone) when you visit a website. They are widely used to make websites work more efficiently, remember your preferences, and provide analytical information to site owners.</p>
        <p>Cookies cannot access other files on your device and do not contain personally identifiable information on their own.</p>
      </div>
    </div>

    <!-- Types of cookies -->
    <div style="margin-bottom:40px">
      <h2 style="font-size:1.4rem;margin-bottom:14px;display:flex;align-items:center;gap:10px">
        <span>📂</span> 2. Types of Cookies We Use
      </h2>
      <div style="display:flex;flex-direction:column;gap:16px">

        <div style="background:var(--white);border:1px solid var(--border);border-radius:12px;padding:20px">
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">
            <span style="background:#e8f5e9;color:#2e7d32;font-size:0.78rem;font-weight:700;padding:3px 10px;border-radius:20px">ESSENTIAL</span>
            <strong style="font-size:1rem">Session Cookies</strong>
          </div>
          <p style="color:var(--ink-muted);font-size:0.92rem;line-height:1.7;margin:0">Required for the website to function. They keep you logged in as you navigate between pages and expire when you close your browser. <strong>Cannot be disabled.</strong></p>
          <div style="margin-top:10px;font-size:0.82rem;color:var(--ink-muted)">
            <strong>Examples:</strong> <code style="background:var(--cream);padding:2px 6px;border-radius:4px">PHPSESSID</code>
          </div>
        </div>

        <div style="background:var(--white);border:1px solid var(--border);border-radius:12px;padding:20px">
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">
            <span style="background:#e3f2fd;color:#1565c0;font-size:0.78rem;font-weight:700;padding:3px 10px;border-radius:20px">FUNCTIONAL</span>
            <strong style="font-size:1rem">Preference Cookies</strong>
          </div>
          <p style="color:var(--ink-muted);font-size:0.92rem;line-height:1.7;margin:0">Remember your choices and settings to improve your experience. For example, remembering your login status so you don't have to sign in every time you visit.</p>
          <div style="margin-top:10px;font-size:0.82rem;color:var(--ink-muted)">
            <strong>Duration:</strong> Up to 30 days
          </div>
        </div>

        <div style="background:var(--white);border:1px solid var(--border);border-radius:12px;padding:20px">
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">
            <span style="background:#fff8e1;color:#f57f17;font-size:0.78rem;font-weight:700;padding:3px 10px;border-radius:20px">ANALYTICS</span>
            <strong style="font-size:1rem">Analytics Cookies</strong>
          </div>
          <p style="color:var(--ink-muted);font-size:0.92rem;line-height:1.7;margin:0">Help us understand how visitors interact with our website by collecting and reporting information anonymously. This helps us improve the website's structure and content.</p>
          <div style="margin-top:10px;font-size:0.82rem;color:var(--ink-muted)">
            <strong>Examples:</strong> <code style="background:var(--cream);padding:2px 6px;border-radius:4px">_ga</code>, <code style="background:var(--cream);padding:2px 6px;border-radius:4px">_gid</code> (Google Analytics)
          </div>
        </div>

      </div>
    </div>

    <!-- Third party -->
    <div style="margin-bottom:40px">
      <h2 style="font-size:1.4rem;margin-bottom:14px;display:flex;align-items:center;gap:10px">
        <span>🌐</span> 3. Third-Party Cookies
      </h2>
      <div style="color:var(--ink-muted);line-height:1.9;font-size:0.97rem">
        <p>Some cookies on our website are set by third-party services. These may include:</p>
        <ul>
          <li><strong>Google Analytics:</strong> Used to track website usage statistics. <a href="https://policies.google.com/privacy" target="_blank" rel="noopener" style="color:var(--pistachio-dark)">Google's Privacy Policy →</a></li>
          <li><strong>Embedded Content:</strong> If we embed videos or social media content, those platforms may set their own cookies.</li>
        </ul>
        <p>We do not control third-party cookies. Please refer to each provider's privacy policy for more information.</p>
      </div>
    </div>

    <!-- Managing cookies -->
    <div style="margin-bottom:40px">
      <h2 style="font-size:1.4rem;margin-bottom:14px;display:flex;align-items:center;gap:10px">
        <span>⚙️</span> 4. Managing Your Cookie Preferences
      </h2>
      <div style="color:var(--ink-muted);line-height:1.9;font-size:0.97rem">
        <p>You can control and manage cookies in the following ways:</p>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:16px 0">
          <?php
          $browsers = [
            ['🌐','Chrome','https://support.google.com/chrome/answer/95647'],
            ['🦊','Firefox','https://support.mozilla.org/en-US/kb/cookies-information-websites-store-on-your-computer'],
            ['🧭','Safari','https://support.apple.com/en-us/HT201265'],
            ['🔵','Edge','https://support.microsoft.com/en-us/microsoft-edge/delete-cookies-in-microsoft-edge-63947406'],
          ];
          foreach($browsers as $b): ?>
          <a href="<?= $b[2] ?>" target="_blank" rel="noopener"
             style="display:flex;align-items:center;gap:10px;padding:12px 16px;background:var(--white);border:1px solid var(--border);border-radius:8px;text-decoration:none;color:var(--ink);font-size:0.9rem;transition:border-color 0.2s"
             onmouseover="this.style.borderColor='var(--pistachio-dark)'"
             onmouseout="this.style.borderColor='var(--border)'">
            <span style="font-size:1.3rem"><?= $b[0] ?></span>
            <span>Manage cookies in <?= $b[1] ?> →</span>
          </a>
          <?php endforeach; ?>
        </div>

        <p><strong>Please note:</strong> Disabling essential cookies may prevent you from logging in or using core features of this website.</p>
      </div>
    </div>

    <!-- Updates -->
    <div style="margin-bottom:40px">
      <h2 style="font-size:1.4rem;margin-bottom:14px;display:flex;align-items:center;gap:10px">
        <span>🔄</span> 5. Changes to This Cookie Policy
      </h2>
      <div style="color:var(--ink-muted);line-height:1.9;font-size:0.97rem">
        <p>We may update this Cookie Policy from time to time to reflect changes in technology or legal requirements. We will update the "Last updated" date at the top of this page whenever we make changes. We encourage you to review this page periodically.</p>
      </div>
    </div>

    <!-- Contact -->
    <div style="margin-bottom:40px">
      <h2 style="font-size:1.4rem;margin-bottom:14px;display:flex;align-items:center;gap:10px">
        <span>📬</span> 6. Contact Us
      </h2>
      <div style="color:var(--ink-muted);line-height:1.9;font-size:0.97rem">
        <p>If you have any questions about our use of cookies, please contact us via our <a href="<?= SITE_URL ?>/contact.php" style="color:var(--pistachio-dark)">Contact Page</a>.</p>
      </div>
    </div>

    <!-- Related policies -->
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-top:40px">
      <a href="<?= SITE_URL ?>/privacy-policy.php" style="display:flex;align-items:center;gap:12px;padding:20px;background:var(--cream);border-radius:12px;text-decoration:none;color:var(--ink);border:1px solid var(--border)">
        <span style="font-size:2rem">🔒</span>
        <div>
          <div style="font-weight:700;margin-bottom:4px">Privacy Policy</div>
          <div style="font-size:0.85rem;color:var(--ink-muted)">How we handle your data</div>
        </div>
      </a>
      <a href="<?= SITE_URL ?>/terms-of-use.php" style="display:flex;align-items:center;gap:12px;padding:20px;background:var(--cream);border-radius:12px;text-decoration:none;color:var(--ink);border:1px solid var(--border)">
        <span style="font-size:2rem">📜</span>
        <div>
          <div style="font-weight:700;margin-bottom:4px">Terms of Use</div>
          <div style="font-size:0.85rem;color:var(--ink-muted)">Rules for using our website</div>
        </div>
      </a>
    </div>

  </div>
</section>

<?php require_once 'includes/footer.php'; ?>