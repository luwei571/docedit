<?php
/**
 * 把当前编辑器内容存成“我的模板”：POST JSON
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/pmjson.php';
require_once __DIR__ . '/lib/doc_access.php';

header('Content-Type: application/json; charset=utf-8');
$user = require_login_api();

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data) || !csrf_verify($data['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => '页面已失效，请刷新后重试']);
    exit;
}
$docId = (int)($data['id'] ?? 0);
$doc = doc_get_for_user($docId, $user);
if (!$doc || !doc_can_edit($doc['role'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '没有编辑权限，不能存为模板']);
    exit;
}
$name = trim((string)($data['name'] ?? ''));
$name = $name === '' ? $doc['title'] : $name;
$name = mb_substr($name, 0, 80, 'UTF-8');
$desc = mb_substr(trim((string)($data['description'] ?? '')), 0, 160, 'UTF-8');
$category = mb_substr(trim((string)($data['category'] ?? '通用')), 0, 20, 'UTF-8');
if ($category === '') $category = '通用';
$isPublic = !empty($data['is_public']) ? 1 : 0;

$jsonText = null;
$format = 'html';
$html = '';
if (isset($data['json']) && is_array($data['json'])) {
    $jsonText = json_encode($data['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $html = sanitize_html(pmjson_to_html($data['json']));
    $format = 'json';
} else {
    $html = sanitize_html((string)($data['html'] ?? ''));
}

$pdo = db();
$pdo->prepare(
    'INSERT INTO templates (user_id, name, description, category, content, content_json, doc_format, is_public, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
)->execute([$user['id'], $name, $desc, $category, $html, $jsonText, $format, $isPublic]);

echo json_encode(['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'name' => $name, 'is_public' => (bool)$isPublic]);
