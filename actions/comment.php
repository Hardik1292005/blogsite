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

// Like a comment (no login required, track via session)
if ($action === 'like_comment') {
    $liked_key = 'liked_comment_' . $comment_id;
    if (!empty($_SESSION[$liked_key])) {
        // Un-like
        $conn->query("UPDATE comments SET likes=GREATEST(likes-1,0) WHERE id=$comment_id AND status='approved'");
        unset($_SESSION[$liked_key]);
        $liked = false;
    } else {
        $conn->query("UPDATE comments SET likes=likes+1 WHERE id=$comment_id AND status='approved'");
        $_SESSION[$liked_key] = true;
        $liked = true;
    }
    $likes = $conn->query("SELECT likes FROM comments WHERE id=$comment_id")->fetch_assoc()['likes'] ?? 0;
    echo json_encode(['success' => true, 'liked' => $liked, 'likes' => (int)$likes]); exit;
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
