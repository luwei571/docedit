<?php
/**
 * 文档成员接口：POST JSON { action:list/add/remove, id, _csrf, username, role, member_id }
 * 只有文档所有者 / 管理员能管理。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/comments.php';

header('Content-Type: application/json; charset=utf-8');
$user = require_login_api();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '只接受 POST']);
    exit;
}
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data) || !csrf_verify($data['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => '页面已失效，请刷新后重试']);
    exit;
}

$docId = (int)($data['id'] ?? 0);
$doc = doc_get_for_user($docId, $user);
if (!$doc) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '文档不存在或无权访问']);
    exit;
}
if ($doc['role'] !== 'owner') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '只有文档所有者可以管理成员']);
    exit;
}

$action = (string)($data['action'] ?? 'list');
$error = '';
$extra = [];

if ($action === 'add') {
    $username = trim((string)($data['username'] ?? ''));
    $role = (string)($data['role'] ?? 'viewer');
    if ($username === '') {
        $error = '请输入用户名';
    } else {
        $stmt = db()->prepare('SELECT id, username, disabled_at FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $target = $stmt->fetch();
        if (!$target || !empty($target['disabled_at'])) {
            $error = '账号不存在或已停用';
        } elseif ((int)$target['id'] === (int)$doc['user_id']) {
            $error = '作者本人已经是所有者，不需要再邀请';
        } else {
            $r = doc_member_set($docId, (int)$target['id'], $role, (int)$user['id']);
            if (!$r['ok']) {
                $error = $r['error'];
            } else {
                notification_add(
                    (int)$target['id'],
                    (int)$user['id'],
                    'member',
                    $docId,
                    null,
                    $user['username'] . ' 邀请你以「' . doc_role_label($role) . '」身份协作《' . $doc['title'] . '》'
                );
                $extra['username'] = $r['username'];
            }
        }
    }
} elseif ($action === 'remove') {
    $memberId = (int)($data['member_id'] ?? 0);
    db()->prepare('DELETE FROM doc_members WHERE id = ? AND doc_id = ?')->execute([$memberId, $docId]);
}

echo json_encode([
    'ok' => $error === '',
    'error' => $error,
    'members' => doc_members_for_doc($docId),
    'result' => $extra,
]);
