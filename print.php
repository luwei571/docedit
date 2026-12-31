<?php
/**
 * A4 打印 / 另存为 PDF 页：用浏览器打印能力导出 PDF，不依赖服务端排版引擎。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/pmjson.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/pdf.php';

$id = (int)($_GET['id'] ?? 0);
$user = require_login();
$doc = doc_get_for_user($id, $user);
if (!$doc) {
    http_response_code(404);
    exit('文档不存在或无权查看。');
}
if ((string)($doc['kind'] ?? 'note') === 'file' && (int)($doc['primary_file_id'] ?? 0) > 0) {
    redirect('file.php?id=' . (int)$doc['primary_file_id']);
}

$html = ($doc['doc_format'] ?? '') === 'json' && !empty($doc['content_json'])
    ? pmjson_to_html($doc['content_json'])
    : (string)$doc['content'];
$content = sanitize_html($html);
$owner = (string)($doc['owner_name'] ?? $user['username']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>打印 · <?= e($doc['title']) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= e(ASSET_VERSION) ?>">
<style>
@page { size: A4; margin: 18mm 16mm 20mm; }
.print-toolbar { position: sticky; top: 0; z-index: 10; display: flex; align-items: center; gap: 10px; padding: 10px 18px; background: #fff; border-bottom: 1px solid #e5e2dc; }
.print-toolbar .spacer { flex: 1; }
.print-tip { font-size: 12px; color: #6d757a; }
.print-sheet { width: 210mm; min-height: 297mm; margin: 20px auto 50px; padding: 18mm 16mm 20mm; background: #fff; box-shadow: 0 8px 30px rgba(28,32,35,.12); }
.print-title { font-size: 26px; line-height: 1.45; margin: 0 0 8px; font-weight: 680; }
.print-meta { font-size: 12px; color: #6d757a; border-bottom: 1px solid #eee; padding-bottom: 12px; margin-bottom: 22px; }
.print-sheet h2, .print-sheet h3 { break-after: avoid; page-break-after: avoid; }
.print-sheet img, .print-sheet table { max-width: 100%; }
.print-sheet tr, .print-sheet td, .print-sheet th { break-inside: avoid; page-break-inside: avoid; }
.print-sheet a { color: #12715f; text-decoration: underline; }
@media print {
    body { background: #fff !important; }
    .print-toolbar { display: none !important; }
    .print-sheet { width: auto; min-height: 0; margin: 0; padding: 0; box-shadow: none; }
    .print-meta { color: #777; }
}
@media (max-width: 900px) {
    .print-sheet { width: auto; min-height: 0; margin: 12px; padding: 22px; }
}
</style>
</head>
<body>
<div class="print-toolbar no-print">
    <a class="btn btn-ghost btn-sm" href="editor.php?id=<?= (int)$doc['id'] ?>">← 返回编辑器</a>
    <div class="spacer"></div>
    <span class="print-tip">在打印对话框里选「另存为 PDF」；勾选「页眉和页脚」可带页码。</span>
    <button class="btn btn-primary btn-sm" type="button" onclick="window.print()">打印 / 另存为 PDF</button>
</div>
<article class="print-sheet">
    <h1 class="print-title"><?= e($doc['title']) ?></h1>
    <p class="print-meta">作者 <?= e($owner) ?> · 最近保存 <?= e(full_time($doc['updated_at'])) ?></p>
    <div id="reader"><?= $content ?></div>
</article>
</body>
</html>
