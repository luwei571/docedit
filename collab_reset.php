<?php
/**
 * 重置协同房间：POST JSON { doc_id, _csrf }
 * 只有文档所有者/管理员可调用。会清掉 Node 内存房间和落盘快照，
 * 下一次打开编辑器时由浏览器把数据库里的正文重新带进 Yjs 房间。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/collab.php';
require_once __DIR__ . '/lib/doc_access.php';

header('Content-Type: application/json; charset=utf-8');
$user = require_login_api();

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
    echo json_encode(['ok' => false, 'error' => '页面已过期，请刷新后重试']);
    exit;
}

$docId = (int)($data['doc_id'] ?? 0);
$doc = doc_get_for_user($docId, $user);
if (!$doc) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '文档不存在']);
    exit;
}
if (!doc_can_manage((string)$doc['role'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '只有文档所有者可以重置协同房间']);
    exit;
}

$result = collab_reset_room($docId);
if (empty($result['ok'])) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => (string)($result['error'] ?? '协同房间重置失败')], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'ok' => true,
    'removed' => !empty($result['removed']),
    'message' => !empty($result['removed'])
        ? '房间快照已删除，重新打开编辑器会载入数据库正文'
        : '当前没有活动房间，重新打开编辑器会从数据库载入',
], JSON_UNESCAPED_UNICODE);
