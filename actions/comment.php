<?php
require_once __DIR__ . '/../config/database.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']); exit;
}

$action     = $_POST['action'] ?? '';
$comment_id = (int)($_POST['comment_id'] ?? 0);

// Like doesn't need CSRF (non-destructive, tracked by session)
// All other actions require CSRF + login
if ($action !== 'like_comment') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'Security token expired. Please refresh the page.']); exit;
    }
}

if (!$comment_id) {
    echo json_encode(['success' => false, 'message' => 'Missing comment ID.']); exit;
}

// Block/hide a comment (admin/editor can do any; author only on their own posts)
if ($action === 'block_comment') {
    if (!isAuthor()) {
        echo json_encode(['success' => false, 'message' => 'Permission denied.']); exit;
    }
    // Authors can only block comments on their own posts
    if (!isAdmin() && !isEditor()) {
        $check = $conn->query("SELECT p.author_id FROM comments cm JOIN posts p ON cm.post_id=p.id WHERE cm.id=$comment_id")->fetch_assoc();
        if (!$check || (int)$check['author_id'] !== (int)$_SESSION['user_id']) {
            echo json_encode(['success' => false, 'message' => 'You can only hide comments on your own posts.']); exit;
        }
    }
    $conn->query("UPDATE comments SET status='rejected' WHERE id=$comment_id");
    echo json_encode(['success' => true, 'message' => 'Comment hidden.']); exit;
}

// Toggle like on a comment (one like per viewer per comment)
if ($action === 'like_comment') {
    $liked = false;

    if (isLoggedIn()) {
        $uid = (int)$_SESSION['user_id'];

        // Check if already liked
        $already = $conn->query("SELECT id FROM comment_likes WHERE comment_id=$comment_id AND user_id=$uid")->num_rows;

        if ($already > 0) {
            // ── Unlike ──
            $conn->query("DELETE FROM comment_likes WHERE comment_id=$comment_id AND user_id=$uid");
            $conn->query("UPDATE comments SET likes=GREATEST(0, likes-1) WHERE id=$comment_id AND status='approved'");
            $liked = false;
        } else {
            // ── Like ──
            $conn->query("INSERT IGNORE INTO comment_likes (comment_id, user_id) VALUES ($comment_id, $uid)");
            if ($conn->affected_rows === 1) {
                $conn->query("UPDATE comments SET likes=likes+1 WHERE id=$comment_id AND status='approved'");

                // Notify comment owner
                require_once __DIR__ . '/../includes/notify.php';
                $row = $conn->query("SELECT cm.user_id, p.slug, p.title FROM comments cm JOIN posts p ON cm.post_id=p.id WHERE cm.id=$comment_id AND cm.status='approved'")->fetch_assoc();
                if ($row && !empty($row['user_id'])) {
                    $owner_id = (int)$row['user_id'];
                    $liker_id = (int)$_SESSION['user_id'];
                    if ($owner_id !== $liker_id) {
                        $ln = $conn->query("SELECT name FROM users WHERE id=$liker_id")->fetch_assoc();
                        $liker_name = $ln['name'] ?? 'Someone';
                        $pt = mb_substr($row['title'] ?? '', 0, 50);
                        $post_link = SITE_URL . '/post.php?slug=' . urlencode($row['slug'] ?? '') . '#comment-' . $comment_id;
                        notify($conn, $owner_id, 'comment_like', '👍 Like on your comment', $liker_name . ' liked your comment on "' . $pt . '"', $post_link);
                    }
                }
            }
            $liked = true;
        }

    } else {
        // ── Guest: session-based toggle ──
        $liked_key = 'liked_comment_' . $comment_id;
        if (empty($_SESSION[$liked_key])) {
            $_SESSION[$liked_key] = true;
            $conn->query("UPDATE comments SET likes=likes+1 WHERE id=$comment_id AND status='approved'");
            $liked = true;
        } else {
            unset($_SESSION[$liked_key]);
            $conn->query("UPDATE comments SET likes=GREATEST(0, likes-1) WHERE id=$comment_id AND status='approved'");
            $liked = false;
        }
    }

    $likes = (int)($conn->query("SELECT likes FROM comments WHERE id=$comment_id")->fetch_assoc()['likes'] ?? 0);
    echo json_encode(['success' => true, 'liked' => $liked, 'likes' => $likes]);
    exit;
}

// Delete own comment (must be logged in and own the comment, or admin/editor, or author of the post)
if ($action === 'delete_comment') {
    if (!isLoggedIn()) {
        echo json_encode(['success' => false, 'message' => 'Login required.']); exit;
    }
    $uid = (int)$_SESSION['user_id'];
    $row = $conn->query("SELECT cm.user_id, p.author_id FROM comments cm JOIN posts p ON cm.post_id=p.id WHERE cm.id=$comment_id")->fetch_assoc();
    if (!$row) {
        echo json_encode(['success' => false, 'message' => 'Comment not found.']); exit;
    }
    $isCommentOwner = (int)$row['user_id'] === $uid;
    $isPostOwner    = (int)$row['author_id'] === $uid;
    if (!isAdmin() && !isEditor() && !$isCommentOwner && !$isPostOwner) {
        echo json_encode(['success' => false, 'message' => 'You can only delete your own comments or comments on your posts.']); exit;
    }
    $conn->query("DELETE FROM comments WHERE id=$comment_id");
    echo json_encode(['success' => true, 'message' => 'Comment deleted.']); exit;
}

// Edit own comment
if ($action === 'edit_comment') {
    if (!isLoggedIn()) {
        echo json_encode(['success' => false, 'message' => 'Login required.']); exit;
    }
    $uid     = (int)$_SESSION['user_id'];
    $new_text = trim($_POST['comment'] ?? '');
    if (strlen($new_text) < 3) {
        echo json_encode(['success' => false, 'message' => 'Comment too short.']); exit;
    }
    $comment = $conn->query("SELECT user_id FROM comments WHERE id=$comment_id")->fetch_assoc();
    if (!$comment || ($comment['user_id'] !== $uid && !isAdmin())) {
        echo json_encode(['success' => false, 'message' => 'Permission denied.']); exit;
    }
    $safe = $conn->real_escape_string(htmlspecialchars(strip_tags(trim($new_text))));
    // Reset to pending on edit so admin can re-approve
    $conn->query("UPDATE comments SET comment='$safe', status='pending' WHERE id=$comment_id");
    echo json_encode(['success' => true, 'message' => 'Comment updated. Awaiting re-approval.']); exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action.']);
