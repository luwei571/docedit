<?php
/**
 * 导出 .docx：把正文（HTML 或 ProseMirror JSON）转成 Word 能打开的 docx
 *
 *   GET  export_docx.php?id=12          从库里读已保存的内容
 *   POST export_docx.php   JSON: { id, title, json, _csrf }
 *                                       导出「此刻编辑器里的内容」，不用先保存
 *
 * 编辑器顶栏的「导出 Word」走 POST，所以最后一秒的改动也不会丢。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/pmjson.php';
require_once __DIR__ . '/lib/docx.php';
require_once __DIR__ . '/lib/files.php';

$user = require_login();
$isAdmin = is_admin($user);

function export_fail(int $code, string $msg): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

$html  = '';
$title = '';
$sourceFileId = 0;
$wantTpl = !empty($_GET['tpl']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($data)) {
        export_fail(400, '请求格式不正确');
    }
    if (!csrf_verify($data['_csrf'] ?? null)) {
        export_fail(419, '登录状态已变化，请刷新页面');
    }

    $title = trim((string)($data['title'] ?? ''));
    $sourceFileId = (int)($data['source_file_id'] ?? 0);
    $wantTpl = !empty($data['tpl']);
    if (is_array($data['json'] ?? null)) {
        $html = pmjson_to_html($data['json']);
    } else {
        $html = (string)($data['html'] ?? '');
    }
    if (mb_strlen($html, 'UTF-8') > CONTENT_MAX) {
        export_fail(413, '内容过大');
    }
} else {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = db()->prepare(
        'SELECT id, title, content, content_json, doc_format, source_file_id FROM documents
         WHERE id = ? AND deleted_at IS NULL' . ($isAdmin ? '' : ' AND user_id = ?')
    );
    $stmt->execute($isAdmin ? [$id] : [$id, $user['id']]);
    $doc = $stmt->fetch();
    if (!$doc) {
        export_fail(404, '文档不存在或不属于当前账号');
    }

    $title = (string)$doc['title'];
    $sourceFileId = (int)($doc['source_file_id'] ?? 0);
    if (($doc['doc_format'] ?? '') === 'json' && !empty($doc['content_json'])) {
        $html = pmjson_to_html($doc['content_json']);
    } else {
        $html = (string)$doc['content'];
    }
}

$html = sanitize_html($html);

$title = trim($title);
$title = $title === '' ? '未命名文档' : $title;
$title = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '', $title) ?? '未命名文档';
$title = trim(mb_substr($title, 0, 60, 'UTF-8')) ?: '未命名文档';

// 套模板：用「转成可编辑」时的来源 docx 当壳，只替换正文，页眉页脚与页面设置保住
$templatePath = null;
if ($wantTpl && $sourceFileId > 0) {
    $src = $isAdmin ? file_get_any($sourceFileId) : file_get($sourceFileId, (int)$user['id']);
    if ($src && file_can_edit_doc($src)) {
        $abs = file_edit_abs($src);
        if (is_file($abs)) {
            $templatePath = $abs;
        }
    }
}

try {
    // 无模板时自动生成目录域与页脚页码；套模板时保留模板自己的目录/页脚
    $bin = docx_from_html($html, $templatePath, ['toc' => true, 'page_numbers' => true]);
} catch (Throwable $e) {
    export_fail(500, '导出失败：' . $e->getMessage());
}

$file  = $title . '.docx';
$ascii = preg_replace('/[^\x20-\x7E]/', '_', $file);
$ascii = str_replace(['"', '\\'], '_', $ascii);

header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
header('Content-Length: ' . strlen($bin));
header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo $bin;
