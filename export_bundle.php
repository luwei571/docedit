<?php
/**
 * 交付包：GET export_bundle.php?id=12
 * mPDF 模式下只入队，worker 生成后再回到本页下载；浏览器打印模式可直接同步打包。
 * 只有所有者/管理员可以生成，避免把别人的内部文档打包带走。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/jobs.php';
require_once __DIR__ . '/lib/bundle.php';
require_once __DIR__ . '/lib/pdf.php';

$user = require_login();
$id = (int)($_GET['id'] ?? 0);
$jobId = (int)($_GET['job'] ?? 0);
$doc = doc_get_for_user($id, $user);
if (!$doc) {
    http_response_code(404);
    exit('文档不存在或你没有访问权限。');
}
if (!doc_can_manage((string)$doc['role'])) {
    http_response_code(403);
    exit('只有文档所有者可以生成交付包。');
}
$title = trim((string)$doc['title']) ?: '未命名文档';
$safeTitle = mb_substr(preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '', $title) ?: '未命名文档', 0, 60, 'UTF-8');
$filename = $safeTitle . '-交付包.zip';

if ($jobId > 0) {
    $job = doc_job_get_for_user($jobId, (int)$user['id']);
    if (!$job || (int)$job['doc_id'] !== $id) {
        http_response_code(404);
        exit('任务不存在。');
    }
    if ($job['status'] === 'done' && is_file((string)$job['result_path'])) {
        bundle_stream(['path' => (string)$job['result_path'], 'filename' => $filename]);
        exit;
    }
    $initial = mb_substr((string)$user['username'], 0, 1, 'UTF-8');
    $status = (string)$job['status'];
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(site_name()) ?> · 交付包生成中</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>"></head>
    <body><main class="page">
        <div class="page-head"><div><a class="back-link" href="editor.php?id=<?= (int)$id ?>">← 返回文档</a>
        <h1 class="page-title">交付包</h1><p class="page-sub"><?= e($title) ?> · 任务 #<?= (int)$jobId ?></p></div></div>
        <?php if ($status === 'failed'): ?>
            <div class="alert">生成失败：<?= e((string)($job['error'] ?? '未知原因')) ?></div>
            <p><a class="btn btn-primary" href="export_bundle.php?id=<?= (int)$id ?>">重新提交</a></p>
        <?php elseif ($status === 'done'): ?>
            <div class="alert">任务已完成，但结果文件已被清理。请重新提交。</div>
            <p><a class="btn btn-primary" href="export_bundle.php?id=<?= (int)$id ?>">重新提交</a></p>
        <?php else: ?>
            <div class="alert alert-ok"><?= $status === 'running' ? 'worker 正在生成 DOCX / Markdown / PDF 并打包。' : '任务已排队，等待 worker 处理。' ?></div>
            <p class="muted">本页每 5 秒自动刷新；如果长时间没有变化，请管理员查看后台「系统状态」里的 worker 日志。</p>
            <script>setTimeout(function () { location.reload(); }, 5000);</script>
        <?php endif; ?>
    </main></body></html>
    <?php
    exit;
}

if (pdf_engine() === 'mpdf') {
    $queued = doc_job_add_bundle($id, (int)$user['id']);
    if ($queued <= 0) {
        http_response_code(500);
        exit('无法创建交付包任务。');
    }
    redirect('export_bundle.php?id=' . $id . '&job=' . $queued);
}

$bundle = bundle_build($id, (int)$user['id']);
if (empty($bundle['ok'])) {
    http_response_code(500);
    exit((string)($bundle['error'] ?? '生成交付包失败。'));
}
bundle_stream($bundle);
@unlink((string)$bundle['path']);
@rmdir((string)$bundle['tmp_dir']);
