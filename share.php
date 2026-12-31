<?php
/**
 * 分享链接接口：POST JSON { action, id, _csrf, ... }
 *   action=list   列出这篇文档的所有链接
 *   action=create 新建一条（label / days / max_views / password）
 *   action=revoke 吊销某一条
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/share.php';

header('Content-Type: application/json; charset=utf-8');

$user = require_login_api();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '只接受 POST']);
    exit;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data) || !csrf_verify($data['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => '页面已失效，请刷新后重试']);
    exit;
}

$docId = (int)($data['id'] ?? 0);
$action = (string)($data['action'] ?? 'list');

$isAdmin = is_admin($user);
$stmt = db()->prepare(
    'SELECT id FROM documents WHERE id = ? AND deleted_at IS NULL' . ($isAdmin ? '' : ' AND user_id = ?')
);
$stmt->execute($isAdmin ? [$docId] : [$docId, $user['id']]);
if (!$stmt->fetch()) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '文档不存在或无权分享']);
    exit;
}

$error = '';
$newLink = null;

switch ($action) {
    case 'create':
        $created = share_create_link($docId, [
            'label'     => $data['label'] ?? '',
            'role'      => $data['role'] ?? 'view',
            'days'      => $data['days'] ?? 0,
            'max_views' => $data['max_views'] ?? 0,
            'password'  => $data['password'] ?? '',
        ]);
        foreach (share_links_for_doc($docId) as $row) {
            if ((int)$row['id'] === (int)$created['id']) {
                $newLink = share_link_view($row);
                break;
            }
        }
        break;

    case 'revoke':
        $linkId = (int)($data['link_id'] ?? 0);
        if (share_revoke_link($docId, $linkId)) {
            $newLink = null;
        } else {
            $error = '这条链接不存在，可能已经被吊销';
        }
        break;

    case 'list':
    default:
        break;
}

$links = [];
foreach (share_links_for_doc($docId) as $row) {
    $links[] = share_link_view($row);
}

echo json_encode([
    'ok'        => $error === '',
    'error'     => $error,
    'links'     => $links,
    'new_link'  => $newLink,
]);
