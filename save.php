<?php
/**
 * 自动保存接口：AJAX POST JSON
 * 请求体：{ "id": 12, "title": "...", "json": {ProseMirror 文档}, "_csrf": "..." }
 * 兼容老格式：没有 json 时按 html 处理。
 *
 * 存储口径：content_json 是 TipTap/ProseMirror 的 JSON（真源），
 *          content 是服务端由 JSON 渲染出来的 HTML（读页面/搜索/导出都用它）。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/pmjson.php';
require_once __DIR__ . '/lib/versions.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/review.php';

header('Content-Type: application/json; charset=utf-8');

$user = require_login_api();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '只接受 POST']);
    exit;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);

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

$id    = (int)($data['id'] ?? 0);
$title = trim((string)($data['title'] ?? ''));

if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '缺少文档 ID']);
    exit;
}

if (array_key_exists('json', $data) && is_array($data['json'])) {
    $docJson = $data['json'];
    $jsonText = json_encode($docJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $format = 'json';
    $htmlRaw = pmjson_to_html($docJson);
} else {
    $docJson = null;
    $jsonText = null;
    $format = 'html';
    $htmlRaw = (string)($data['html'] ?? '');
}

if ($jsonText !== null && strlen($jsonText) > CONTENT_MAX * 2) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => '内容过大，单篇上限约 200 万字符']);
    exit;
}
if ($htmlRaw !== '' && mb_strlen($htmlRaw, 'UTF-8') > CONTENT_MAX) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => '内容过大，单篇上限约 200 万字符']);
    exit;
}

$title = $title === '' ? '未命名文档' : $title;
$title = mb_substr($title, 0, TITLE_MAX, 'UTF-8');
$html  = sanitize_html($htmlRaw);

$current = doc_get_for_user($id, $user);
if (!$current || !doc_can_edit($current['role'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '文档不存在或无权编辑']);
    exit;
}
if (doc_review_is_approved($current['review_status'] ?? '')) {
    http_response_code(409);
    echo json_encode([
        'ok'     => false,
        'error'  => '这篇文档已通过审阅，正文已锁定。请所有者先把审阅状态改为“审阅中”或“草稿”再编辑。',
        'locked' => true,
        'status' => 'approved',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 乐观锁：客户端带上打开页面时的 updated_at；被其他窗口/协同覆盖过就拒绝整篇覆盖。
$baseUpdatedAt = trim((string)($data['base_updated_at'] ?? ''));

// 覆盖前留一份旧状态；节流与去重由 version_snapshot 负责。。
// 用行锁把“检查 base_updated_at + 写新正文”做在一个事务里，避免两个窗口同时覆盖。
$pdo = db();
$pdo->beginTransaction();
try {
    $lock = $pdo->prepare('SELECT updated_at, review_status FROM documents WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
    $lock->execute([$id]);
    $locked = $lock->fetch();
    if (!$locked) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => '文档不存在或已被删除'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($baseUpdatedAt !== '' && (string)$locked['updated_at'] !== $baseUpdatedAt) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode([
            'ok' => false,
            'conflict' => true,
            'error' => '这篇文档已被其他窗口更新。请刷新后再保存；如果是协同编辑，请让 leader 窗口保存。',
            'updated_at' => (string)$locked['updated_at'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (doc_review_is_approved((string)$locked['review_status'])) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode([
            'ok' => false,
            'error' => '这篇文档已通过审阅，正文已锁定。请所有者先把审阅状态改为“审阅中”或“草稿”再编辑。',
            'locked' => true,
            'status' => 'approved',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        version_snapshot($current, $user);
    } catch (Throwable $e) {
        // 版本留档失败不能挡住正文保存
        error_log('version snapshot failed for doc ' . $id . ': ' . $e->getMessage());
    }

    $pdo->prepare(
        'UPDATE documents SET title = ?, content = ?, content_json = ?, doc_format = ?, updated_at = NOW()
         WHERE id = ?'
    )->execute([$title, $html, $jsonText, $format, $id]);

    $row = $pdo->prepare('SELECT updated_at FROM documents WHERE id = ?');
    $row->execute([$id]);
    $updatedAt = (string)($row->fetchColumn() ?: date('Y-m-d H:i:s'));
    $chars = mb_strlen(trim(strip_tags($html)), 'UTF-8');

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('save failed for doc ' . $id . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => '保存失败，请稍后重试'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'ok'         => true,
    'id'         => $id,
    'title'      => $title,
    'format'     => $format,
    'updated_at' => $updatedAt,
    'time_label' => full_time($updatedAt),
    'chars'      => $chars,
]);
