<?php
// =============================================================================
// includes/mailer.php  —  Lightweight SMTP mailer (no external libraries)
// =============================================================================

function sendMail($to, $subject, $body) {
    global $conn;

    $result = smtpSendEmail($conn, $to, '', $subject, $body);

    if (!$result['ok']) {
        die("Email Error: " . $result['error']); // DEBUG
    }

    return true;
}

function getSmtpConfig($conn) {
    $keys = ['smtp_host','smtp_port','smtp_user','smtp_pass','smtp_from_name','smtp_from_email','smtp_encryption'];
    $cfg  = [];
    foreach ($keys as $k) {
        $r = $conn->query("SELECT value FROM settings WHERE `key`='$k'");
        $cfg[$k] = ($r && $row = $r->fetch_assoc()) ? $row['value'] : '';
    }
    $cfg['smtp_port']       = $cfg['smtp_port']       ?: '587';
    $cfg['smtp_encryption'] = $cfg['smtp_encryption'] ?: 'tls';
    return $cfg;
}

function smtpSendEmail($conn, $to_email, $to_name, $subject, $html_body, $plain_body = '') {
    $cfg = getSmtpConfig($conn);
    if (empty($cfg['smtp_host']) || empty($cfg['smtp_user']) || empty($cfg['smtp_pass'])) {
        return ['ok' => false, 'error' => 'SMTP not configured. Go to Admin → Settings → Email/SMTP.'];
    }

    $host       = $cfg['smtp_host'];
    $port       = (int)$cfg['smtp_port'];
    $user       = $cfg['smtp_user'];
    $pass       = $cfg['smtp_pass'];
    $from_email = $cfg['smtp_from_email'] ?: $user;
    $from_name  = $cfg['smtp_from_name']  ?: (function_exists('siteName') ? siteName() : (defined('SITE_NAME') ? siteName() : 'BlogSite'));
    $enc        = strtolower($cfg['smtp_encryption']);

    if (!$plain_body) $plain_body = strip_tags(str_replace(['<br>','<br/>','</p>'], "\n", $html_body));

    $boundary = 'bp_' . md5(uniqid());
    $headers  = "From: " . _mimeEncode($from_name) . " <$from_email>\r\n"
              . "To: "   . _mimeEncode($to_name)   . " <$to_email>\r\n"
              . "Subject: " . _mimeEncodeSubject($subject) . "\r\n"
              . "MIME-Version: 1.0\r\n"
              . "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n"
              . "X-Mailer: BlogSite-Mailer/1.0\r\n"
              . "Date: " . date('r') . "\r\n";

    $body = "--$boundary\r\n"
          . "Content-Type: text/plain; charset=UTF-8\r\n"
          . "Content-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($plain_body)) . "\r\n"
          . "--$boundary\r\n"
          . "Content-Type: text/html; charset=UTF-8\r\n"
          . "Content-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($html_body)) . "\r\n"
          . "--$boundary--\r\n";

    $raw = $headers . "\r\n" . $body;

    try {
        // SSL context: disable peer verification for local/dev environments
        // where XAMPP doesn't have a CA bundle configured (safe for SMTP AUTH)
        $ssl_ctx = stream_context_create([
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true,
            ]
        ]);

        if ($enc === 'ssl') {
            $socket = @stream_socket_client("ssl://$host:$port", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ssl_ctx);
        } else {
            $socket = @stream_socket_client("tcp://$host:$port", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ssl_ctx);
        }
        if (!$socket) return ['ok'=>false,'error'=>"Connect failed: $errstr ($errno)"];
        stream_set_timeout($socket, 15);

        $r = _smtpRead($socket);
        if (!_smtpCode($r, 220)) return ['ok'=>false,'error'=>"SMTP greeting: $r"];

        _smtpWrite($socket, "EHLO " . gethostname());
        _smtpRead($socket);

        if ($enc === 'tls') {
            _smtpWrite($socket, "STARTTLS");
            $r = _smtpRead($socket);
            if (!_smtpCode($r, 220)) return ['ok'=>false,'error'=>"STARTTLS: $r"];
            stream_context_set_option($socket, 'ssl', 'verify_peer', false);
            stream_context_set_option($socket, 'ssl', 'verify_peer_name', false);
            stream_context_set_option($socket, 'ssl', 'allow_self_signed', true);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT))
                return ['ok'=>false,'error'=>'TLS handshake failed'];
            _smtpWrite($socket, "EHLO " . gethostname());
            _smtpRead($socket);
        }

        _smtpWrite($socket, "AUTH LOGIN");
        $r = _smtpRead($socket);
        if (!_smtpCode($r, 334)) return ['ok'=>false,'error'=>"AUTH LOGIN: $r"];

        _smtpWrite($socket, base64_encode($user));
        $r = _smtpRead($socket);
        if (!_smtpCode($r, 334)) return ['ok'=>false,'error'=>"AUTH username: $r"];

        _smtpWrite($socket, base64_encode($pass));
        $r = _smtpRead($socket);
        if (!_smtpCode($r, 235)) return ['ok'=>false,'error'=>"AUTH password: $r"];

        _smtpWrite($socket, "MAIL FROM:<$from_email>");
        $r = _smtpRead($socket);
        if (!_smtpCode($r, 250)) return ['ok'=>false,'error'=>"MAIL FROM: $r"];

        _smtpWrite($socket, "RCPT TO:<$to_email>");
        $r = _smtpRead($socket);
        if (!_smtpCode($r, 250) && !_smtpCode($r, 251)) return ['ok'=>false,'error'=>"RCPT TO: $r"];

        _smtpWrite($socket, "DATA");
        $r = _smtpRead($socket);
        if (!_smtpCode($r, 354)) return ['ok'=>false,'error'=>"DATA: $r"];

        $escaped = str_replace("\n.", "\n..", $raw);
        _smtpWrite($socket, $escaped . "\r\n.");
        $r = _smtpRead($socket);
        if (!_smtpCode($r, 250)) return ['ok'=>false,'error'=>"Message: $r"];

        _smtpWrite($socket, "QUIT");
        fclose($socket);
        return ['ok'=>true];

    } catch (Exception $e) {
        return ['ok'=>false,'error'=>$e->getMessage()];
    }
}

function _smtpWrite($sock, $cmd) { fwrite($sock, $cmd . "\r\n"); }
function _smtpRead($sock) {
    $resp = '';
    while (!feof($sock)) {
        $line = fgets($sock, 512);
        $resp .= $line;
        if (isset($line[3]) && $line[3] === ' ') break;
    }
    return $resp;
}
function _smtpCode($resp, $code) { return strpos($resp, (string)$code) === 0; }
function _mimeEncode($str) {
    if (preg_match('/[^\x20-\x7E]/', $str)) return '=?UTF-8?B?' . base64_encode($str) . '?=';
    return $str;
}
function _mimeEncodeSubject($str) { return '=?UTF-8?B?' . base64_encode($str) . '?='; }

// ── Broadcast to all subscribers ─────────────────────────────────────────────
function newsletterBroadcast($conn, $subject, $html_body, &$sent, &$failed) {
    $conn->query("ALTER TABLE newsletter ADD COLUMN IF NOT EXISTS unsubscribe_token VARCHAR(64) DEFAULT NULL");
    $conn->query("UPDATE newsletter SET unsubscribe_token = MD5(CONCAT(email, id, 'blogsite_unsub')) WHERE unsubscribe_token IS NULL");

    $subs = $conn->query("SELECT email, unsubscribe_token FROM newsletter ORDER BY id");
    if (!$subs) return;
    $sent = 0; $failed = 0;
    $site_url = defined('SITE_URL') ? SITE_URL : '';

    while ($row = $subs->fetch_assoc()) {
        $unsub_url  = $site_url . '/unsubscribe.php?token=' . urlencode($row['unsubscribe_token']);
        // html_body is already a complete email — just inject unsubscribe link before closing </body>
        $final_html = _injectUnsubscribe($html_body, $unsub_url, $row['email']);
        $result = smtpSendEmail($conn, $row['email'], '', $subject, $final_html);
        if ($result['ok']) $sent++; else $failed++;
        usleep(100000);
    }
}

function _injectUnsubscribe($html, $unsub_url, $email) {
    $link = "<table width='100%' cellpadding='0' cellspacing='0' style='margin-top:0'>"
          . "<tr><td align='center' style='padding:16px;background:#f3f4f6;border-top:1px solid #e5e7eb'>"
          . "<p style='margin:0;font-size:12px;color:#9ca3af;font-family:Arial,sans-serif'>"
          . "You're receiving this because you subscribed at " . (function_exists('siteName') ? siteName() : (defined('SITE_NAME') ? siteName() : 'BlogSite')) . ".<br>"
          . "Don't want these emails? <a href='$unsub_url' style='color:#6b7280;text-decoration:underline'>Unsubscribe</a>"
          . "</p></td></tr></table>";
    return str_replace('</body>', $link . '</body>', $html);
}

// ── Professional email template ───────────────────────────────────────────────
function emailTemplate($title, $body_html) {
    $site = function_exists('siteName') ? siteName() : (defined('SITE_NAME') ? siteName() : 'BlogSite');
    $url  = defined('SITE_URL')  ? SITE_URL  : '';
    $year = date('Y');

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<title>{$title}</title>
</head>
<body style="margin:0;padding:0;background-color:#f0f2f0;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif">
<table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f0f2f0;padding:40px 0">
<tr><td align="center" style="padding:0 16px">
<table width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%">

  <!-- Header -->
  <tr>
    <td style="background-color:#1e3a1e;border-radius:12px 12px 0 0;padding:32px 40px;text-align:center">
      <a href="{$url}" style="text-decoration:none">
        <span style="color:#ffffff;font-size:11px;font-weight:700;letter-spacing:3px;text-transform:uppercase;opacity:0.6">● </span>
        <span style="color:#ffffff;font-size:22px;font-weight:700;letter-spacing:0.5px">{$site}</span>
      </a>
    </td>
  </tr>

  <!-- Body -->
  <tr>
    <td style="background-color:#ffffff;padding:44px 48px;border-left:1px solid #e2e8e2;border-right:1px solid #e2e8e2">
      {$body_html}
    </td>
  </tr>

  <!-- Footer -->
  <tr>
    <td style="background-color:#f8faf8;padding:24px 48px;border:1px solid #e2e8e2;border-top:none;border-radius:0 0 12px 12px;text-align:center">
      <p style="margin:0;font-size:13px;color:#6b7280;line-height:1.6">
        © {$year} <a href="{$url}" style="color:#3d6b3d;text-decoration:none;font-weight:600">{$site}</a>. All rights reserved.
      </p>
    </td>
  </tr>

  <!-- Spacer -->
  <tr><td style="height:32px"></td></tr>

</table>
</td></tr>
</table>
</body>
</html>
HTML;
}

// ── New post email ────────────────────────────────────────────────────────────
function newPostEmailHtml($post, $author_name, $cat_name, $excerpt) {
    $site     = defined('SITE_NAME')    ? siteName()    : 'BlogSite';
    $url      = defined('SITE_URL')     ? SITE_URL     : '';
    $upl      = defined('UPLOADS_URL')  ? UPLOADS_URL  : $url . '/uploads/';
    $post_url = $url . '/post.php?slug=' . urlencode($post['slug']);

    $img_html = !empty($post['featured_image'])
        ? "<img src='{$upl}" . htmlspecialchars($post['featured_image']) . "' alt='' width='100%' style='display:block;width:100%;max-height:300px;object-fit:cover;border-radius:8px;margin-bottom:28px'>"
        : '';

    $cat_html = $cat_name
        ? "<span style='display:inline-block;background:#f0f7f0;color:#2d5a2d;padding:4px 14px;border-radius:100px;font-size:11px;font-weight:700;letter-spacing:1px;text-transform:uppercase;margin-bottom:20px'>" . htmlspecialchars($cat_name) . "</span><br>"
        : '';

    $excerpt_html = $excerpt
        ? "<p style='margin:0 0 32px;font-size:16px;line-height:1.75;color:#4b5563'>" . htmlspecialchars($excerpt) . "</p>"
        : '';

    $divider = "<table width='100%' cellpadding='0' cellspacing='0' style='margin:32px 0'><tr><td style='border-top:1px solid #e5e7eb;height:1px'></td></tr></table>";

    $body = "
      <p style='margin:0 0 24px;font-size:13px;font-weight:600;color:#9ca3af;letter-spacing:1px;text-transform:uppercase'>New Article</p>
      {$img_html}
      {$cat_html}
      <h1 style='margin:0 0 16px;font-size:28px;font-weight:700;color:#111827;line-height:1.3;font-family:Georgia,serif'>" . htmlspecialchars($post['title']) . "</h1>
      <p style='margin:0 0 28px;font-size:13px;color:#9ca3af'>By <strong style='color:#6b7280'>" . htmlspecialchars($author_name) . "</strong></p>
      {$excerpt_html}
      <table cellpadding='0' cellspacing='0' border='0'><tr><td style='border-radius:100px;background-color:#2d5a2d'>
        <a href='{$post_url}' style='display:inline-block;padding:14px 36px;font-size:15px;font-weight:600;color:#ffffff;text-decoration:none;letter-spacing:0.3px'>Read Full Article →</a>
      </td></tr></table>
      {$divider}
      <p style='margin:0;font-size:13px;color:#9ca3af'>You received this because you subscribed to <strong style='color:#6b7280'>{$site}</strong> newsletter.</p>
    ";

    return emailTemplate($post['title'], $body);
}