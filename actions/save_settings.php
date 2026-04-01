<?php
/**
 * Async settings save — returns JSON, no page reload needed
 */
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if (!isAdmin()) {
    echo json_encode(['ok' => false, 'msg' => 'Unauthorized']); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['ok' => false, 'msg' => 'Method not allowed']); exit;
}
if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
    echo json_encode(['ok' => false, 'msg' => 'Security token mismatch — please refresh the page.']); exit;
}

$section = $_POST['form_section'] ?? 'general';

try {
    if ($section === 'general') {
        foreach (['site_name','site_url','tagline','hero_desc','per_page'] as $sk) {
            $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
        }
        echo json_encode(['ok' => true, 'msg' => 'General settings saved!']);

    } elseif ($section === 'seo') {
        foreach (['meta_title','meta_desc','ga_id'] as $sk) {
            $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
        }
        echo json_encode(['ok' => true, 'msg' => 'SEO settings saved!']);

    } elseif ($section === 'social') {
        foreach (['social_twitter','social_linkedin','social_github','social_instagram','social_youtube','social_rss'] as $sk) {
            $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
        }
        echo json_encode(['ok' => true, 'msg' => 'Social links saved!']);

    } elseif ($section === 'smtp') {
        $smtp_keys = ['smtp_host','smtp_port','smtp_user','smtp_pass','smtp_from_name','smtp_from_email','smtp_encryption'];
        foreach ($smtp_keys as $sk) {
            $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
        }
        $auto = (($_POST['newsletter_auto_send'] ?? '0') === '1') ? '1' : '0';
        $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('newsletter_auto_send','$auto') ON DUPLICATE KEY UPDATE `value`='$auto'");
        echo json_encode(['ok' => true, 'msg' => 'Email / SMTP settings saved!']);

    } elseif ($section === 'contact_info') {
        foreach (['contact_email','contact_phone','contact_location','contact_response_time'] as $sk) {
            $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
        }
        echo json_encode(['ok' => true, 'msg' => 'Contact information saved!']);

    } elseif ($section === 'tags_widget') {
        $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('tags_widget_max','" . (int)($_POST['tags_widget_max'] ?? 10) . "') ON DUPLICATE KEY UPDATE `value`='" . (int)($_POST['tags_widget_max'] ?? 10) . "'");
        $hidden = implode(',', array_map(fn($id) => (int)$id, (array)($_POST['tags_hidden'] ?? [])));
        $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('tags_widget_hidden','$hidden') ON DUPLICATE KEY UPDATE `value`='$hidden'");
        echo json_encode(['ok' => true, 'msg' => 'Tags widget settings saved!']);

    } elseif ($section === 'sms') {
        foreach (['firebase_api_key', 'firebase_project_id', 'firebase_app_id', 'fast2sms_api_key'] as $sk) {
            $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
        }
        echo json_encode(['ok' => true, 'msg' => 'SMS / OTP settings saved!']);

    } elseif ($section === 'nav') {
        foreach (['nav_show_home','nav_show_blog','nav_show_contact','nav_show_about'] as $ck) {
            $_POST[$ck] = (($_POST[$ck] ?? '0') === '1') ? '1' : '0';
        }
        $nav_keys = ['nav_show_home','nav_show_blog','nav_show_contact','nav_show_about',
                     'nav_max_categories','nav_cat_order','nav_custom_links','nav_cat_hidden'];
        foreach ($nav_keys as $sk) {
            $sv = $conn->real_escape_string(trim($_POST[$sk] ?? ''));
            $conn->query("INSERT INTO `settings`(`key`,`value`) VALUES('$sk','$sv') ON DUPLICATE KEY UPDATE `value`='$sv'");
        }
        echo json_encode(['ok' => true, 'msg' => 'Navigation settings saved!']);

    } else {
        echo json_encode(['ok' => false, 'msg' => 'Unknown section.']);
    }

} catch (Exception $e) {
    echo json_encode(['ok' => false, 'msg' => 'Error: ' . $e->getMessage()]);
}