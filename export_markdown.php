<?php
/**
 * 导出 Markdown：
 *   GET  export_markdown.php?id=12
 *   POST JSON { id, title, json, _csrf }  导出编辑器里的当前内容
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/pmjson.php';
require_once __DIR__ . '/lib/markdown.php';

$user = require_login();
$isAdmin = is_admin($user);
$html = '';
$title = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($data)) {
        http_response_code(400);
        exit('请求格式不正确');
    }
    if (!csrf_verify($data['_csrf'] ?? null)) {
        http_response_code(419);
        exit('登录状态已变化，请刷新页面');
    }
    $title = trim((string)($data['title'] ?? ''));
    if (is_array($data['json'] ?? null)) {
        $html = pmjson_to_html($data['json']);
    } else {
        $html = (string)($data['html'] ?? '');
    }
} else {
    $id = (int)($_GET['id'] ?? 0);
    $st = db()->prepare(
        'SELECT title, content, content_json, doc_format FROM documents
         WHERE id = ? AND deleted_at IS NULL' . ($isAdmin ? '' : ' AND user_id = ?')
    );
    $st->execute($isAdmin ? [$id] : [$id, $user['id']]);
    $doc = $st->fetch();
    if (!$doc) {
        http_response_code(404);
        exit('文档不存在或不属于当前账号');
    }
    $title = (string)$doc['title'];
    $html = ($doc['doc_format'] ?? '') === 'json' && !empty($doc['content_json'])
        ? pmjson_to_html($doc['content_json'])
        : (string)$doc['content'];
}

$html = sanitize_html($html);
$title = trim($title) === '' ? '未命名文档' : trim($title);
$title = mb_substr($title, 0, 80, 'UTF-8');
$markdown = html_to_markdown($html, $title);

$file = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '', $title) ?: '未命名文档';
$file = mb_substr($file, 0, 60, 'UTF-8') . '.md';
$ascii = preg_replace('/[^\x20-\x7E]/', '_', $file);

header('Content-Type: text/markdown; charset=utf-8');
header('Content-Length: ' . strlen($markdown));
header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo $markdown;
