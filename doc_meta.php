<?php
/**
 * 文档元信息：标签、封面色、置顶。
 * POST JSON { id, _csrf, action:meta|pin, tags, cover_tone, pinned }
 * 标签/封面：可编辑者；置顶：仅所有者/管理员。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/doc_access.php';

header('Content-Type: application/json; charset=utf-8');
$user = require_login_api();

$data = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($data) || !csrf_verify($data['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => '页面已失效，请刷新后重试'], JSON_UNESCAPED_UNICODE);
    exit;
}
$id = (int)($data['id'] ?? 0);
$doc = doc_get_for_user($id, $user);
if (!$doc) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '文档不存在或你没有访问权限'], JSON_UNESCAPED_UNICODE);
    exit;
}
$action = (string)($data['action'] ?? 'meta');
$canEdit = doc_can_edit((string)$doc['role']);
$canManage = doc_can_manage((string)$doc['role']);

if ($action === 'pin') {
    if (!$canManage) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '只有文档所有者可以置顶'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $pinned = !empty($data['pinned']);
    db()->prepare('UPDATE documents SET pinned_at = ? WHERE id = ?')
        ->execute([$pinned ? date('Y-m-d H:i:s') : null, $id]);
    echo json_encode(['ok' => true, 'pinned' => $pinned], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$canEdit) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '只有可编辑者可以修改标签和封面'], JSON_UNESCAPED_UNICODE);
    exit;
}

$tagsRaw = (string)($data['tags'] ?? '');
$tags = [];
foreach (explode(',', $tagsRaw) as $tag) {
    $tag = trim(str_replace(['#', '，'], ['', ','], $tag));
    if ($tag === '') continue;
    $tag = mb_substr($tag, 0, 16, 'UTF-8');
    $tags[$tag] = true;
    if (count($tags) >= 12) break;
}
$tags = implode(',', array_keys($tags));
$tags = mb_substr($tags, 0, 200, 'UTF-8');

$cover = (string)($data['cover_tone'] ?? 'sand');
$covers = ['sand', 'mint', 'sky', 'rose', 'slate', 'amber'];
if (!in_array($cover, $covers, true)) {
    $cover = 'sand';
}

db()->prepare('UPDATE documents SET tags = ?, cover_tone = ? WHERE id = ?')
    ->execute([$tags, $cover, $id]);

echo json_encode([
    'ok' => true,
    'tags' => $tags,
    'cover_tone' => $cover,
], JSON_UNESCAPED_UNICODE);
