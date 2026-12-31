<?php
/**
 * 版式提示接口：file_layout.php?id=12
 * 返回 {ok, paragraphs:[{t,jc,ind}], tables:[{w,rows,first}]}
 * 只给查看器「转成可编辑」时用，把 mammoth 丢掉的居中/缩进/列宽补回去。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/files.php';
require_once __DIR__ . '/lib/docx_layout.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=0, no-store');

$user = require_login();
$id   = (int)($_GET['id'] ?? 0);
$row  = file_get($id, (int)$user['id']);

if (!$row) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '文件不存在'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!file_can_edit_doc($row)) {
    echo json_encode(['ok' => false, 'error' => '这个文件没有可读取的 Word 版本'], JSON_UNESCAPED_UNICODE);
    exit;
}

$abs = file_edit_abs($row);
if (!is_file($abs)) {
    http_response_code(410);
    echo json_encode(['ok' => false, 'error' => '文件已被移走'], JSON_UNESCAPED_UNICODE);
    exit;
}

$layout = docx_layout($abs);
echo json_encode(['ok' => true] + $layout, JSON_UNESCAPED_UNICODE);
