<?php
require_once 'includes/header.php';
$page_title = 'Contact Us';
$success = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch.';
    } else {
        $name    = sanitize($conn, $_POST['name'] ?? '');
        $subject = sanitize($conn, $_POST['subject'] ?? '');
        $message = sanitize($conn, $_POST['message'] ?? '');

        // Hard-enforce 100-char limit server-side (cannot be bypassed)
        if (mb_strlen($subject) > 100) {
            $subject = mb_substr($subject, 0, 100);
        }

        if (isLoggedIn()) {
            $user_row = $conn->query("SELECT email, name FROM users WHERE id=".(int)$_SESSION['user_id'])->fetch_assoc();
            $email    = sanitize($conn, $user_row['email'] ?? '');
            if (!$name && !empty($user_row['name'])) {
                $name = sanitize($conn, $user_row['name']);
            }
        } else {
            $email = sanitize($conn, $_POST['email'] ?? '');
        }

        if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$subject || strlen($message) < 10) {
            $error = 'Please fill in all fields correctly.';
        } else {
            $conn->query("INSERT INTO contact_messages (name, email, subject, message) VALUES ('$name', '$email', '$subject', '$message')");
            try {
                require_once __DIR__ . '/includes/notify.php';
                notifyAdmins($conn, 'new_message',
                    '✉️ New Contact Message',
                    strip_tags(html_entity_decode($name)) . ': "' . mb_substr(strip_tags(html_entity_decode($_POST['subject'] ?? '')), 0, 60) . '"',
                    SITE_URL . '/admin/messages.php'
                );
            } catch (Exception $e) {}
            $success = "Thank you! Your message has been sent. We'll get back to you within 24-48 hours.";
        }
    }
}
?>

<div style="background:var(--white);padding:60px 0 40px;border-bottom:1px solid var(--border)">
  <div class="container">
    <div class="breadcrumb"><a href="<?= SITE_URL ?>">Home</a><span class="breadcrumb-sep">/</span><span>Contact</span></div>
    <h1 style="font-size:2.5rem;margin-bottom:12px">Get in Touch ✉️</h1>
    <p style="color:var(--ink-muted);font-size:1.05rem">Have a question, suggestion, or collaboration idea? We'd love to hear from you.</p>
  </div>
</div>

<section class="section">
  <div class="container">
    <div class="contact-grid">
      <!-- Info -->
      <div>
        <h2 style="font-size:1.6rem;margin-bottom:28px">Contact Information</h2>
        <div class="contact-info-item">
          <div class="contact-icon"><i class="fa-solid fa-envelope"></i></div>
          <div><div class="contact-label">Email</div><div class="contact-value"><?= htmlspecialchars(getSetting($conn,'contact_email','hello@blogsite.com')) ?></div></div>
        </div>
        <div class="contact-info-item">
          <div class="contact-icon"><i class="fa-solid fa-phone"></i></div>
          <div><div class="contact-label">Phone</div><div class="contact-value"><?= htmlspecialchars(getSetting($conn,'contact_phone','+1 (555) 000-0000')) ?></div></div>
        </div>
        <div class="contact-info-item">
          <div class="contact-icon"><i class="fa-solid fa-location-dot"></i></div>
          <div><div class="contact-label">Location</div><div class="contact-value"><?= htmlspecialchars(getSetting($conn,'contact_location','San Francisco, CA, USA')) ?></div></div>
        </div>
        <div class="contact-info-item">
          <div class="contact-icon"><i class="fa-solid fa-clock"></i></div>
          <div><div class="contact-label">Response Time</div><div class="contact-value"><?= htmlspecialchars(getSetting($conn,'contact_response_time','Within 24-48 hours')) ?></div></div>
        </div>
        <div style="margin-top:32px">
          <div class="contact-label" style="margin-bottom:14px">Follow Us</div>
          <?php
          $socials = [
            'social_twitter'   => ['fab fa-x-twitter',   'X (Twitter)',  '#000000'],
            'social_instagram' => ['fab fa-instagram',    'Instagram',    '#E1306C'],
            'social_youtube'   => ['fab fa-youtube',      'YouTube',      '#FF0000'],
            'social_linkedin'  => ['fab fa-linkedin-in',  'LinkedIn',     '#0A66C2'],
            'social_github'    => ['fab fa-github',       'GitHub',       '#333333'],
          ];
          $any = false;
          foreach ($socials as $key => [$icon, $label, $brand_color]):
            $url = getSetting($conn, $key, '');
            if (!$url) continue;
            $any = true;
          ?>
          <a href="<?= htmlspecialchars($url) ?>" target="_blank" rel="noopener noreferrer"
             title="<?= $label ?>"
             style="display:inline-flex;align-items:center;justify-content:center;width:42px;height:42px;border-radius:50%;background:var(--pistachio-pale);color:var(--pistachio-dark);font-size:1.05rem;transition:all .22s;margin-right:8px;margin-bottom:8px;text-decoration:none;border:1.5px solid transparent"
             onmouseover="this.style.background='<?= $brand_color ?>';this.style.color='#fff';this.style.borderColor='<?= $brand_color ?>';this.style.transform='translateY(-2px)';this.style.boxShadow='0 4px 12px rgba(0,0,0,0.18)'"
             onmouseout="this.style.background='var(--pistachio-pale)';this.style.color='var(--pistachio-dark)';this.style.borderColor='transparent';this.style.transform='none';this.style.boxShadow='none'">
            <i class="<?= $icon ?>"></i>
          </a>
          <?php endforeach; ?>
          <?php if (!$any): ?>
          <p style="font-size:0.85rem;color:var(--ink-muted)">Social links not configured yet.</p>
          <?php endif; ?>
        </div>
      </div>

      <!-- Form -->
      <div style="background:var(--white);padding:40px;border-radius:var(--radius-md);border:1px solid var(--border)">
        <h2 style="font-size:1.4rem;margin-bottom:24px">Send a Message</h2>
        <?php if($success): ?><div class="flash flash-success"><?= $success ?></div><?php endif; ?>
        <?php if($error): ?><div class="flash flash-error"><?= $error ?></div><?php endif; ?>
        <form method="POST" id="contactForm">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <?php
            $prefill_name  = isLoggedIn() ? ($_SESSION['name'] ?? '') : ($_POST['name'] ?? '');
            $prefill_email = '';
            if (isLoggedIn()) {
                $ue = $conn->query("SELECT email FROM users WHERE id=".(int)$_SESSION['user_id'])->fetch_assoc();
                $prefill_email = $ue['email'] ?? '';
            } else {
                $prefill_email = $_POST['email'] ?? '';
            }
          ?>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
            <div class="form-group">
              <label class="form-label">Name *</label>
              <input type="text" name="name" class="form-input" placeholder="John Smith" required
                value="<?= htmlspecialchars($prefill_name) ?>"
                <?= isLoggedIn() ? 'readonly style="background:var(--cream);color:var(--ink-muted);cursor:not-allowed"' : '' ?> />
            </div>
            <div class="form-group">
              <label class="form-label">Email *</label>
              <div style="position:relative">
                <input type="email" name="email" class="form-input" placeholder="your@email.com" required
                  value="<?= htmlspecialchars($prefill_email) ?>"
                  <?= isLoggedIn() ? 'readonly style="background:var(--cream);color:var(--ink-muted);cursor:not-allowed;padding-right:38px"' : '' ?> />
                <?php if (isLoggedIn()): ?>
                <span style="position:absolute;right:12px;top:50%;transform:translateY(-50%);font-size:0.8rem;pointer-events:none" title="Your registered email">🔒</span>
                <?php endif; ?>
              </div>
              <?php if (isLoggedIn()): ?>
              <p style="font-size:0.75rem;color:var(--ink-faint);margin:5px 0 0">Sending as your registered account email.</p>
              <?php endif; ?>
            </div>
          </div>

          <!-- Subject with 100-char limit and live counter -->
          <div class="form-group">
            <label class="form-label" for="subjectInput">
              Subject *
              <span style="font-size:0.75rem;font-weight:400;color:var(--ink-faint);margin-left:6px">(max 100 characters)</span>
            </label>
            <input
              type="text"
              id="subjectInput"
              name="subject"
              class="form-input"
              placeholder="What's this about?"
              required
              maxlength="100"
              autocomplete="off"
              value="<?= htmlspecialchars(mb_substr($_POST['subject'] ?? '', 0, 100)) ?>"
              oninput="updateSubjectCounter(this)"
            />
            <!-- Live counter -->
            <div style="display:flex;justify-content:space-between;align-items:center;margin-top:5px">
              <span id="subjectError" style="font-size:0.78rem;color:#e74c3c;display:none">
                ⚠️ Subject cannot exceed 100 characters.
              </span>
              <span style="flex:1"></span>
              <span id="subjectCounter" style="font-size:0.75rem;color:var(--ink-faint);font-variant-numeric:tabular-nums">
                <span id="subjectCount"><?= mb_strlen($_POST['subject'] ?? '') ?></span>/100
              </span>
            </div>
          </div>

          <!-- Message / Description -->
          <div class="form-group">
            <label class="form-label">Message *</label>
            <textarea
              id="messageInput"
              name="message"
              class="form-textarea"
              rows="6"
              placeholder="Tell us more..."
              required
              style="word-break:break-word;overflow-wrap:anywhere;resize:vertical"
            ><?= htmlspecialchars($_POST['message'] ?? '') ?></textarea>
            <p style="font-size:0.75rem;color:var(--ink-faint);margin-top:5px">
              Your full message will be delivered to the admin. Long messages will be displayed in multiple lines.
            </p>
          </div>

          <button type="submit" id="contactSubmitBtn" class="btn btn-primary btn-lg" style="width:100%">
            <i class="fa-solid fa-paper-plane"></i> Send Message
          </button>
        </form>
      </div>
    </div>
  </div>
</section>

<script>
// ── Subject character counter ────────────────────────────────────────────────
function updateSubjectCounter(input) {
    var len      = input.value.length;
    var counter  = document.getElementById('subjectCount');
    var errMsg   = document.getElementById('subjectError');
    var counterW = document.getElementById('subjectCounter');

    if (counter) counter.textContent = len;

    if (len >= 100) {
        if (counterW) counterW.style.color = '#e74c3c';
        if (errMsg)   errMsg.style.display = 'inline';
        // Enforce hard limit: trim to 100 chars
        if (len > 100) input.value = input.value.substring(0, 100);
    } else if (len >= 80) {
        if (counterW) counterW.style.color = '#f59e0b'; // amber warning
        if (errMsg)   errMsg.style.display = 'none';
    } else {
        if (counterW) counterW.style.color = 'var(--ink-faint)';
        if (errMsg)   errMsg.style.display = 'none';
    }
}

// ── Form submit validation ───────────────────────────────────────────────────
document.getElementById('contactForm').addEventListener('submit', function(e) {
    var subjectInput = document.getElementById('subjectInput');
    if (subjectInput && subjectInput.value.length > 100) {
        subjectInput.value = subjectInput.value.substring(0, 100);
    }

    var messageInput = document.getElementById('messageInput');
    if (messageInput && messageInput.value.trim().length < 10) {
        e.preventDefault();
        messageInput.focus();
        messageInput.style.borderColor = '#e74c3c';
        messageInput.style.boxShadow = '0 0 0 3px rgba(231,62,62,0.15)';
        setTimeout(function() {
            messageInput.style.borderColor = '';
            messageInput.style.boxShadow = '';
        }, 3000);
    }
});

// Run counter on page load (in case of back-navigation with prefilled value)
(function() {
    var s = document.getElementById('subjectInput');
    if (s && s.value) updateSubjectCounter(s);
})();
</script>

<?php require_once 'includes/footer.php'; ?>