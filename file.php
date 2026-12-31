<?php
/**
 * 文件查看器：PDF 走 PDF.js，Word(.docx) 走 mammoth，统一 A4 打印
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/files.php';

$user = require_login();
$id   = (int)($_GET['id'] ?? 0);
$row  = file_get_for_user($id, $user);

if (!$row) {
    http_response_code(404);
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">
    <title>文件不存在</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>"></head>
    <body><main class="page"><div class="empty"><div class="big">⌕</div>
    <p>这个文件不存在或已被删除。<a class="clear-search" href="files.php">回文件列表</a></p>
    </div></main></body></html>
    <?php
    exit;
}

$csrf  = csrf_token();
$error = '';
$notice = '';

$fileText = null;
$legacy = file_is_legacy((string)$row['ext']) && empty($row['view_path']);
if ($legacy) {
    $fileText = file_text_get((int)$row['id']);
}
$legacyTextReady = $legacy && $fileText && (string)$fileText['status'] === 'ready' && trim((string)$fileText['text']) !== '';
$legacyUnsupported = $legacy && !$legacyTextReady;
if ($legacyUnsupported) {
    $why = $fileText && !empty($fileText['error']) ? '（' . (string)$fileText['error'] . '）' : '';
    $row['convert_error'] = '这个 .' . (string)$row['ext'] . ' 没有可用的纯文本索引' . $why . '。请下载原件，用 Word/WPS 另存为 .docx（PPT 另存为 .pptx）后再上传，才能在线预览。';
}
$failed = file_is_failed($row) || $legacyUnsupported;
$isOwner = (int)$row['user_id'] === (int)$user['id'] || is_admin($user);
$kind   = $failed ? 'failed' : file_view_kind($row);
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
$viewUrl = $failed ? 'file_raw.php?id=' . (int)$row['id'] : (file_has_normalized_view($row)
    ? 'file_raw.php?id=' . (int)$row['id'] . '&mode=view'
    : 'file_raw.php?id=' . (int)$row['id']);
$editUrl = (!$failed && !empty($row['edit_path']))
    ? 'file_raw.php?id=' . (int)$row['id'] . '&mode=edit'
    : null;
$doc = [
    'id'    => (int)$row['id'],
    'name'  => $row['name'],
    'ext'   => $row['ext'],
    'kind'  => $kind,
    'size'  => (int)$row['size'],
    'sizeText' => human_size((int)$row['size']),
    'raw'   => $viewUrl,
    'editRaw' => $editUrl,
    'converted' => file_has_normalized_view($row),
    'convertEngine' => (string)($row['convert_engine'] ?? ''),
    'status' => file_ingest_status($row),
    'statusText' => file_status_text($row),
    'convertError' => (string)($row['convert_error'] ?? ''),
    'csrf'  => $csrf,
    'convertUrl' => 'file_to_doc.php',
    'uploadUrl'  => 'upload.php',
    'layoutUrl'  => 'file_layout.php',
    'title' => trim(mb_substr((string)pathinfo($row['name'], PATHINFO_FILENAME), 0, TITLE_MAX, 'UTF-8')),
];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($row['name']) ?> · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body class="viewer-body" data-kind="<?= e($kind) ?>">
<?php site_topbar($user, $csrf, 'files'); ?>
<div class="viewer-subbar">
    <a class="back-link" href="files.php">← 我的文件</a>
    <div class="file-title">
        <span class="file-badge is-<?= e($row['ext']) ?>"><?= e(file_kind_label($row)) ?></span>
        <span class="file-name" title="<?= e($row['name']) ?>"><?= e($row['name']) ?></span>
        <span class="file-size"><?= e(human_size((int)$row['size'])) ?></span>
        <span class="file-state is-<?= e(file_status_tone($row)) ?>"><?= e(file_status_text($row)) ?></span>
    </div>
    <div class="spacer"></div>
    <a class="btn btn-ghost btn-sm" href="file_raw.php?id=<?= (int)$row['id'] ?>&dl=1" download>下载原件</a>
    <?php if ($failed): ?>
        <a class="btn btn-ghost btn-sm" href="files.php">回文件列表</a>
    <?php else: ?>
        <button class="btn btn-ghost btn-sm" id="preview-btn" type="button">打印预览</button>
        <?php if ($isOwner && ($kind === 'pdf' || $kind === 'docx')): ?>
        <button class="btn btn-ghost btn-sm" id="convert-btn" type="button" title="抽成一篇可编辑文档（文字、表格、图片进编辑器，原版面不保留）">转成可编辑</button>
        <?php endif; ?>
        <button class="btn btn-ghost btn-sm" id="print-btn" type="button">打印</button>
    <?php endif; ?>
</div>

<?php if ($error !== ''): ?><div class="viewer-notice is-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($notice !== ''): ?><div class="viewer-notice is-ok"><?= e($notice) ?></div><?php endif; ?>

<?php if ($failed): ?>
<main class="viewer">
    <section class="file-fail">
        <div class="file-fail-mark">!</div>
        <h2>这个文件只能下载原件</h2>
        <p class="file-fail-reason"><?= e((string)($row['convert_error'] ?? '低配版不生成服务端 Office 预览。')) ?></p>
        <dl class="file-fail-meta">
            <dt>原件</dt><dd><?= e($row['name']) ?> · <?= e(human_size((int)$row['size'])) ?></dd>
            <dt>状态</dt><dd>原件完整保留；低配版不再安装 LibreOffice，也不做后台转换。</dd>
            <dt>下一步</dt><dd>下载原件，用 Word/WPS 另存为 .docx 后重新上传；或直接上传 PDF。</dd>
        </dl>
        <div class="file-fail-actions">
            <a class="btn btn-primary" href="file_raw.php?id=<?= (int)$row['id'] ?>&dl=1" download>下载原件</a>
            <a class="btn btn-ghost" href="files.php">回文件列表</a>
        </div>
        <p class="file-fail-hint">标准 .docx / .xlsx / .pptx / .pdf 可在线预览；.xls 直接用表格查看器；.doc / .ppt 会自动抽取纯文本，抽取失败时请下载原件，用 Word/WPS 另存为 .docx / .pptx 后重新上传。</p>
    </section>
</main>
<?php elseif ($kind === 'legacy_text'): ?>
<div class="viewer-bar">
    <span class="viewer-label">纯文本预览</span>
    <span class="page-label">旧格式不做版式转换；如需打印/排版请下载原件</span>
    <a class="btn btn-ghost btn-sm" href="file_raw.php?id=<?= (int)$row['id'] ?>&dl=1" download>下载原件</a>
</div>
<main class="viewer legacy-viewer">
    <article class="legacy-text-preview">
        <h1><?= e((string)$row['name']) ?></h1>
        <pre><?= e((string)($fileText['text'] ?? '')) ?></pre>
    </article>
</main>
<?php else: ?>
<div class="viewer-bar" id="viewer-bar">
    <?php if ($kind === 'pdf'): ?>
        <button class="icon-btn" data-zoom="-1" title="缩小">−</button>
        <span class="zoom-label" id="zoom-label">100%</span>
        <button class="icon-btn" data-zoom="1" title="放大">＋</button>
        <span class="viewer-sep"></span>
        <span class="page-label" id="page-label">加载中…</span>
    <?php elseif ($kind === 'xlsx'): ?>
        <span class="viewer-label">工作表</span>
        <div class="sheet-tabs" id="sheet-tabs"></div>
        <span class="page-label" id="page-label"></span>
    <?php elseif ($kind === 'docx'): ?>
        <div class="viewer-tabs" id="docx-tabs" role="tablist" aria-label="Word 预览方式">
            <button class="viewer-tab is-active" type="button" role="tab" aria-selected="true" data-docx-view="semantic">阅读版</button>
            <button class="viewer-tab" type="button" role="tab" aria-selected="false" data-docx-view="original">原版预览</button>
        </div>
        <span class="page-label" id="page-label">正在解析文档…</span>
    <?php else: ?>
        <span class="page-label" id="page-label">正在解析文档…</span>
    <?php endif; ?>
</div>

<main class="viewer" id="viewer">
    <div class="stage" id="stage">
        <div class="viewer-loading" id="loading">正在打开文件…</div>
    </div>
    <div class="viewer-warn" id="warn" hidden></div>
</main>
<?php endif; ?>

<script>
window.FILE = <?= json_for_script($doc) ?>;
</script>
<?php if (!$failed && $kind !== 'legacy_text'): ?>
<?php if ($kind === 'pdf'): ?>
<script src="assets/vendor/pdf.min.js?v=<?= ASSET_VERSION ?>"></script>
<?php elseif ($kind === 'docx'): ?>
<script src="assets/vendor/jszip.min.js?v=<?= ASSET_VERSION ?>"></script>
<script src="assets/vendor/docx-preview.min.js?v=<?= ASSET_VERSION ?>"></script>
<script src="assets/vendor/mammoth.browser.min.js?v=<?= ASSET_VERSION ?>"></script>
<?php elseif ($kind === 'xlsx'): ?>
<script src="assets/vendor/xlsx.full.min.js?v=<?= ASSET_VERSION ?>"></script>
<script src="assets/xlsx-viewer.js?v=<?= ASSET_VERSION ?>"></script>
<?php else: ?>
<script src="assets/vendor/jszip.min.js?v=<?= ASSET_VERSION ?>"></script>
<script src="assets/pptx-viewer.js?v=<?= ASSET_VERSION ?>"></script>
<?php endif; ?>
<?php if ($editUrl !== null): ?>
<script src="assets/vendor/mammoth.browser.min.js?v=<?= ASSET_VERSION ?>"></script>
<?php endif; ?>
<script src="assets/file-viewer.js?v=<?= ASSET_VERSION ?>"></script>
<?php endif; ?>
</body>
</html>
