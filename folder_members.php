<?php
/**
 * 文件夹成员接口：POST JSON { action:list/add/remove, folder, _csrf, username, role, member_id }
 * 只有文件夹创建者可以管理；文档权限按“显式文档成员优先，否则继承文件夹角色”解析。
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

$folderId = (int)($data['folder'] ?? 0);
$folder = folder_get($folderId, (int)$user['id']);
if (!$folder) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '文件夹不存在，或你不是创建者']);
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
        } else {
            $r = folder_member_set($folderId, (int)$target['id'], $role, (int)$user['id']);
            if (empty($r['ok'])) {
                $error = (string)($r['error'] ?? '添加失败');
            } else {
                notification_add(
                    (int)$target['id'],
                    (int)$user['id'],
                    'member',
                    null,
                    null,
                    $user['username'] . ' 把文件夹「' . $folder['name'] . '」共享给你（' . doc_role_label($role) . '）'
                );
                $extra['username'] = (string)$target['username'];
            }
        }
    }
} elseif ($action === 'remove') {
    $memberId = (int)($data['member_id'] ?? 0);
    db()->prepare('DELETE FROM folder_members WHERE id = ? AND folder_id = ?')->execute([$memberId, $folderId]);
}

echo json_encode([
    'ok' => $error === '',
    'error' => $error,
    'members' => folder_members_for_folder($folderId),
] + $extra, JSON_UNESCAPED_UNICODE);
