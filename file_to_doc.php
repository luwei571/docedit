<?php
/**
 * 「转成可编辑」：接收查看器已经解析好的正文 HTML，建成一篇可编辑文档
 *
 * POST JSON：{ "file_id": 3, "html": "<p>…", "title": "…", "_csrf": "…" }
 * 返回 JSON：{ "ok": true, "id": 12, "url": "editor.php?id=12" }
 *
 * 解析放在浏览器里做（docx 用 mammoth、PDF 用 PDF.js 抽文字），
 * 服务端只负责修结构、清洗、落库，不引入任何 Office 引擎。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/files.php';
require_once __DIR__ . '/lib/review.php';

header('Content-Type: application/json; charset=utf-8');

$user = require_login_api();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '只接受 POST']);
    exit;
}

$data = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '请求格式不正确']);
    exit;
}

if (!csrf_verify($data['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => '登录状态已变化，请刷新页面']);
    exit;
}

$fileId = (int)($data['file_id'] ?? 0);
$file   = file_get($fileId, (int)$user['id']);
if (!$file && is_admin($user)) {
    $file = file_get_any($fileId);
}
if (!$file) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '文件不存在或不属于当前账号']);
    exit;
}
if (file_is_failed($file)) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => '这个文件没有可用的在线预览；请下载原件，用 Word/WPS 另存为 .docx 后重新上传']);
    exit;
}
if (file_is_legacy((string)$file['ext']) && empty($file['view_path'])) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => '低配版不转换 .' . (string)$file['ext'] . '；请下载原件，另存为 .docx 后重新上传']);
    exit;
}
if (file_ingest_status($file) === 'converting') {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => '这个文件还在转换中，请稍后再试']);
    exit;
}

$html = (string)($data['html'] ?? '');
if (trim(strip_tags($html)) === '' && strpos($html, '<img') === false && strpos($html, '<table') === false) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '这个文件里没有抽到可编辑的文字（扫描版 PDF 需要 OCR）']);
    exit;
}
if (mb_strlen($html, 'UTF-8') > CONTENT_MAX) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => '内容过大，单篇上限约 200 万字符']);
    exit;
}

$html = sanitize_html(html_ensure_blocks($html));

$title = trim((string)($data['title'] ?? ''));
if ($title === '') {
    $title = file_doc_title($file);
}
$title = trim(mb_substr($title, 0, TITLE_MAX, 'UTF-8'));
if ($title === '') {
    $title = '来自 ' . $file['name'];
}

// 统一文档对象：更新文件已经挂靠的那篇文档，不再新建第二篇。
$docId = (int)($file['document_id'] ?? 0);
if ($docId <= 0) {
    $docId = (int)(file_document_ensure($file) ?? 0);
}
if ($docId <= 0) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '无法找到这个文件对应的文档对象']);
    exit;
}

$docStmt = db()->prepare('SELECT id, user_id, kind, content, content_json, review_status FROM documents WHERE id = ? AND deleted_at IS NULL');
$docStmt->execute([$docId]);
$doc = $docStmt->fetch();
if (!$doc) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '文件对应的文档不存在']);
    exit;
}
if (doc_review_is_approved($doc['review_status'] ?? '')) {
    http_response_code(409);
    echo json_encode([
        'ok'    => false,
        'error' => '这篇文档已通过审阅，正文已锁定。请所有者先把审阅状态改为“审阅中”或“草稿”再转换。',
        'locked' => true,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$hasBody = trim(strip_tags((string)($doc['content'] ?? ''))) !== ''
    || trim((string)($doc['content_json'] ?? '')) !== '';
if ((string)$doc['kind'] === 'imported' && $hasBody) {
    echo json_encode([
        'ok'       => true,
        'id'       => $docId,
        'url'      => 'editor.php?id=' . $docId,
        'title'    => $title,
        'existing' => true,
        'chars'    => mb_strlen(trim(strip_tags((string)$doc['content'])), 'UTF-8'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

db()->prepare(
    "UPDATE documents
     SET title = ?, content = ?, content_json = NULL, doc_format = 'html',
         kind = 'imported', primary_file_id = ?, source_file_id = ?, updated_at = NOW()
     WHERE id = ?"
)->execute([
    $title,
    $html,
    (int)$file['id'],
    file_can_edit_doc($file) ? (int)$file['id'] : null,
    $docId,
]);

echo json_encode([
    'ok'    => true,
    'id'    => $docId,
    'url'   => 'editor.php?id=' . $docId,
    'title' => $title,
    'chars' => mb_strlen(trim(strip_tags($html)), 'UTF-8'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
