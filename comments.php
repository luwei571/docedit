<?php
/**
 * 评论接口：POST JSON
 *   action=list / add / resolve / reopen / delete
 * 登录用户按文档角色鉴权；公开分享页用 token + share_links.role=comment 鉴权。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/comments.php';
require_once __DIR__ . '/lib/share.php';
require_once __DIR__ . '/lib/ratelimit.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '只接受 POST']);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '请求格式不正确']);
    exit;
}
if (!csrf_verify($data['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => '页面已失效，请刷新后重试']);
    exit;
}

$action = (string)($data['action'] ?? 'list');
$user = current_user();
$docId = (int)($data['id'] ?? 0);
$token = (string)($data['token'] ?? '');
$role = 'none';
$doc = null;
$isGuest = false;

if ($user) {
    $doc = doc_get_for_user($docId, $user);
    if (!$doc) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => '文档不存在或无权访问']);
        exit;
    }
    $role = $doc['role'];
} else {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => '请先登录']);
        exit;
    }
    $stmt = db()->prepare(
        'SELECT l.id AS link_id, l.role, l.password_hash, l.expires_at, l.max_views, l.views, l.revoked_at,
                d.id AS doc_id, d.user_id, d.title
         FROM share_links l JOIN documents d ON d.id = l.doc_id AND d.deleted_at IS NULL
         WHERE l.token = ?'
    );
    $stmt->execute([$token]);
    $link = $stmt->fetch();
    if (!$link || share_link_status($link) !== 'active') {
        http_response_code(410);
        echo json_encode(['ok' => false, 'error' => '分享链接已失效']);
        exit;
    }
    if (!empty($link['password_hash']) && empty($_SESSION['share_pass_' . $token])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '需要先输入访问密码']);
        exit;
    }
    if (($link['role'] ?? 'view') !== 'comment') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '这条链接只允许查看，不能评论']);
        exit;
    }
    $docId = (int)$link['doc_id'];
    $doc = ['id' => $docId, 'user_id' => (int)$link['user_id'], 'title' => $link['title']];
    $role = 'commenter';
    $isGuest = true;
}

if ($action === 'add' && !doc_can_comment($role)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '你没有评论权限']);
    exit;
}
if ($action === 'list' && !doc_can_comment($role)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '你没有查看评论的权限']);
    exit;
}
if ($action === 'add') {
    $rateKey = $isGuest
        ? 'public-comment:' . $token . ':' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
        : 'comment-user:' . (int)$user['id'];
    $rate = rate_limit_hit($rateKey, 5, 60);
    if (!$rate['allowed']) {
        http_response_code(429);
        header('Retry-After: ' . max(1, (int)$rate['retry_after']));
        echo json_encode(['ok' => false, 'error' => '评论太频繁，请 ' . max(1, (int)ceil($rate['retry_after'])) . ' 秒后再试']);
        exit;
    }
}

$error = '';
$result = [];

switch ($action) {
    case 'add':
        $guestName = $isGuest ? (string)($data['guest_name'] ?? '') : null;
        $r = comment_add(
            $docId,
            $isGuest ? null : (int)$user['id'],
            $guestName,
            (string)($data['body'] ?? ''),
            (string)($data['quote'] ?? ''),
            isset($data['anchor_from']) ? (int)$data['anchor_from'] : null,
            isset($data['anchor_to']) ? (int)$data['anchor_to'] : null,
            isset($data['parent_id']) && (int)$data['parent_id'] > 0 ? (int)$data['parent_id'] : null,
            isset($data['anchor_block']) ? (int)$data['anchor_block'] : null,
            (string)($data['anchor_block_text'] ?? '')
        );
        if (!$r['ok']) {
            $error = $r['error'];
        } else {
            $result['id'] = $r['id'];
            $result['notified'] = $r['notified'] ?? [];
            $result['ignored'] = $r['ignored'] ?? [];
        }
        break;

    case 'resolve':
    case 'reopen':
        $cid = (int)($data['comment_id'] ?? 0);
        $stmt = db()->prepare('SELECT id, user_id, parent_id, resolved_at FROM doc_comments WHERE id = ? AND doc_id = ?');
        $stmt->execute([$cid, $docId]);
        $c = $stmt->fetch();
        if (!$c) {
            $error = '评论不存在';
            break;
        }
        $can = doc_can_manage($role) || (!$isGuest && (int)$c['user_id'] === (int)$user['id']);
        if (!$can) {
            $error = '只有作者或文档所有者可以解决评论';
            break;
        }
        db()->prepare('UPDATE doc_comments SET resolved_at = ' . ($action === 'resolve' ? 'NOW()' : 'NULL') . ' WHERE id = ?')
            ->execute([$cid]);
        if ($action === 'reopen') {
            $reviewRevert = doc_review_auto_revert(
                $docId,
                'reopened_comment',
                $isGuest ? null : (int)$user['id'],
                '重新打开评论 #' . $cid
            );
            if (!empty($reviewRevert['changed'])) {
                $result['review_reverted'] = $reviewRevert;
            }
        }
        break;

    case 'delete':
        $cid = (int)($data['comment_id'] ?? 0);
        $stmt = db()->prepare('SELECT id, user_id, parent_id FROM doc_comments WHERE id = ? AND doc_id = ?');
        $stmt->execute([$cid, $docId]);
        $c = $stmt->fetch();
        if (!$c) {
            $error = '评论不存在';
            break;
        }
        $can = doc_can_manage($role) || (!$isGuest && (int)$c['user_id'] === (int)$user['id']);
        if (!$can) {
            $error = '只有作者或文档所有者可以删除评论';
            break;
        }
        db()->prepare('DELETE FROM doc_comments WHERE id = ? OR parent_id = ?')->execute([$cid, $cid]);
        break;

    case 'visibility':
        $cid = (int)($data['comment_id'] ?? 0);
        $visibility = (string)($data['visibility'] ?? '');
        if (!in_array($visibility, ['internal', 'public'], true)) {
            $error = '可见性参数不正确';
            break;
        }
        if (!doc_can_manage($role)) {
            http_response_code(403);
            $error = '只有文档所有者可以调整公开范围';
            break;
        }
        $stmt = db()->prepare('SELECT id, parent_id FROM doc_comments WHERE id = ? AND doc_id = ?');
        $stmt->execute([$cid, $docId]);
        $c = $stmt->fetch();
        if (!$c) {
            $error = '评论不存在';
            break;
        }
        if ($c['parent_id'] !== null) {
            $error = '请调整这条回复所属的根评论';
            break;
        }
        // 根评论与它的回复一起切换，避免公开页出现没有上下文的回复。
        db()->prepare('UPDATE doc_comments SET visibility = ? WHERE doc_id = ? AND (id = ? OR parent_id = ?)')
            ->execute([$visibility, $docId, $cid, $cid]);
        break;

    case 'list':
    default:
        break;
}

echo json_encode([
    'ok' => $error === '',
    'error' => $error,
    'comments' => comment_list($docId, $isGuest),
    'result' => $result,
]);
