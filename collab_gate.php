<?php
/**
 * 协同服务内部闸门：Node 在建立 WebSocket 前查这篇文档是否已被审阅通过，
 * 并按 token 里的用户 ID / 写权限重新校验当前角色。
 * 只接受带 X-Collab-Secret 的内部请求。
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/doc_access.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$secret = (string)($_SERVER['HTTP_X_COLLAB_SECRET'] ?? '');
if ($secret === '' || !hash_equals(COLLAB_SECRET, $secret)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

$docId = (int)($_GET['doc'] ?? 0);
$uid = (int)($_GET['uid'] ?? 0);
$writable = (int)($_GET['w'] ?? 0) === 1;

if ($docId <= 0 || $uid <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'bad doc or user'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $userStmt = db()->prepare('SELECT id, username, role, disabled_at FROM users WHERE id = ? LIMIT 1');
    $userStmt->execute([$uid]);
    $userRow = $userStmt->fetch();

    // 账号被删除/停用时返回 allowed=false，而不是暴露文档是否存在。
    if (!$userRow || !empty($userRow['disabled_at'])) {
        echo json_encode([
            'ok' => true,
            'doc' => $docId,
            'allowed' => false,
            'locked' => false,
            'role' => 'none',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $user = [
        'id' => (int)$userRow['id'],
        'username' => (string)$userRow['username'],
        'role' => (string)$userRow['role'],
        'disabled_at' => $userRow['disabled_at'],
    ];
    $doc = doc_get_for_user($docId, $user);
    if (!$doc) {
        echo json_encode([
            'ok' => true,
            'doc' => $docId,
            'allowed' => false,
            'locked' => false,
            'role' => 'none',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $role = (string)($doc['role'] ?? 'none');
    $allowed = $writable ? doc_can_edit($role) : $role !== 'none';
    $status = (string)($doc['review_status'] ?? 'draft');

    echo json_encode([
        'ok' => true,
        'doc' => $docId,
        'allowed' => $allowed,
        'review_status' => $status,
        'locked' => $status === 'approved',
        'role' => $role,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'database unavailable'], JSON_UNESCAPED_UNICODE);
    exit;
}
