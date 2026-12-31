<?php
/**
 * mPDF 任务页：PDF_ENGINE=mpdf 时，pdf_export.php 入队后跳到这里。
 * 页面轮询 doc_jobs，任务完成后跳到 pdf_download.php。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/jobs.php';
require_once __DIR__ . '/lib/pdf.php';

$user = require_login();
$jobId = (int)($_GET['job'] ?? 0);
$job = doc_job_get_for_user($jobId, (int)$user['id']);
if (!$job) {
    http_response_code(404);
    exit('任务不存在或不属于当前账号。');
}

$download = 'pdf_download.php?job=' . $jobId . (!empty($_GET['dl']) ? '&dl=1' : '');

if (!empty($_GET['json'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'ok' => true,
        'status' => (string)$job['status'],
        'error' => (string)($job['error'] ?? ''),
        'download' => (string)$job['status'] === 'done' ? $download : '',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$status = (string)$job['status'];
$failed = $status === 'failed';
$done = $status === 'done';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>生成 PDF · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= e(ASSET_VERSION) ?>">
<style>
.pdf-job-wrap { max-width: 620px; margin: 80px auto; padding: 28px 32px; background: #fff; border: 1px solid #e5e2dc; border-radius: 14px; box-shadow: 0 8px 30px rgba(28,32,35,.06); }
.pdf-job-wrap h1 { margin: 0 0 10px; font-size: 22px; }
.pdf-job-tip { color: #6d757a; font-size: 14px; line-height: 1.8; }
.pdf-job-state { display: inline-flex; align-items: center; gap: 8px; margin: 16px 0; padding: 8px 12px; border-radius: 999px; background: #f3f5f4; color: #315b52; font-size: 13px; }
.pdf-job-dot { width: 9px; height: 9px; border-radius: 50%; background: #12715f; animation: pdf-pulse 1.1s infinite ease-in-out; }
@keyframes pdf-pulse { 0%,100% { opacity: .3; transform: scale(.8); } 50% { opacity: 1; transform: scale(1); } }
.pdf-job-error { margin: 14px 0; padding: 12px 14px; border-radius: 10px; background: #fff5f2; color: #8a2f20; font-size: 13px; line-height: 1.7; white-space: pre-wrap; }
.pdf-job-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 18px; }
</style>
</head>
<body>
<main class="pdf-job-wrap">
    <h1>正在生成 PDF</h1>
    <p class="pdf-job-tip">任务已交给服务器后台的 mPDF worker。生成完成后会自动开始下载；也可以留在本页等待。</p>
    <div class="pdf-job-state" id="pdf-job-state"><span class="pdf-job-dot"></span><span id="pdf-job-text">排队中…</span></div>
    <div id="pdf-job-error" class="pdf-job-error" <?= $failed ? '' : 'hidden' ?>><?= e((string)($job['error'] ?? '')) ?></div>
    <div class="pdf-job-actions">
        <a class="btn btn-ghost btn-sm" href="editor.php?id=<?= (int)$job['doc_id'] ?>">返回编辑器</a>
        <a class="btn btn-ghost btn-sm" href="print.php?id=<?= (int)$job['doc_id'] ?>">改用浏览器打印</a>
    </div>
</main>
<script>
(function () {
    const jobId = <?= (int)$jobId ?>;
    const downloadUrl = <?= json_for_script($download) ?>;
    const stateText = document.getElementById('pdf-job-text');
    const errorBox = document.getElementById('pdf-job-error');
    let tries = 0;
    let done = <?= $done ? 'true' : 'false' ?>;
    let failed = <?= $failed ? 'true' : 'false' ?>;

    if (done) {
        location.replace(downloadUrl);
        return;
    }
    if (failed) {
        stateText.textContent = '生成失败';
        errorBox.hidden = false;
        return;
    }

    async function poll() {
        tries++;
        try {
            const res = await fetch('pdf_job.php?job=' + jobId + '&json=1', {cache: 'no-store'});
            const data = await res.json();
            if (data.status === 'done') {
                stateText.textContent = '生成完成，正在下载…';
                location.replace(downloadUrl);
                return;
            }
            if (data.status === 'failed') {
                stateText.textContent = '生成失败';
                errorBox.textContent = data.error || 'mPDF 没有返回具体原因。';
                errorBox.hidden = false;
                return;
            }
            stateText.textContent = data.status === 'running' ? 'mPDF 正在排版…' : '排队中…';
            if (tries >= 90) {
                stateText.textContent = '任务仍在排队；请检查 docedit-worker 是否运行';
                return;
            }
        } catch (e) {
            stateText.textContent = '网络抖动，正在重试…';
            if (tries >= 90) return;
        }
        setTimeout(poll, 2000);
    }
    setTimeout(poll, 1000);
})();
</script>
</body>
</html>
