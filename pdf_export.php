<?php
/**
 * PDF 导出入口：
 *   PDF_ENGINE=browser  → 302 到 print.php，让用户浏览器「打印 / 另存为 PDF」；
 *   PDF_ENGINE=mpdf     → 创建 doc_jobs 任务，跳到 pdf_job.php 轮询下载。
 *
 * 服务端不启动 Chrome/Edge，也不调用 LibreOffice。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/pdf.php';
require_once __DIR__ . '/lib/jobs.php';

$user = require_login();
$id = (int)($_GET['id'] ?? 0);
$doc = doc_get_for_user($id, $user);
if (!$doc) {
    http_response_code(404);
    exit('文档不存在或你没有访问权限。');
}
if ((string)($doc['kind'] ?? 'note') === 'file' && (int)($doc['primary_file_id'] ?? 0) > 0) {
    redirect('file_raw.php?id=' . (int)$doc['primary_file_id'] . '&mode=view');
}

if (pdf_engine() === 'browser') {
    $suffix = !empty($_GET['dl']) ? '&dl=1' : '';
    redirect('print.php?id=' . $id . $suffix);
}

if (!pdf_mpdf_available()) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>PDF 引擎未安装</title></head><body>';
    echo '<h1>服务端 mPDF 尚未安装</h1>';
    echo '<p>当前配置是 <code>PDF_ENGINE=mpdf</code>，但站点目录下没有 <code>vendor/autoload.php</code>。</p>';
    echo '<p>请在服务器执行 <code>composer install --no-dev --optimize-autoloader</code>，或把环境变量 <code>DOCEDIT_PDF_ENGINE</code> 设为 <code>browser</code> 后重启 PHP-FPM。</p>';
    echo '<p><a href="print.php?id=' . $id . '">改用浏览器打印</a></p>';
    echo '</body></html>';
    exit;
}

$jobId = doc_job_add_pdf($id, (int)$user['id']);
if ($jobId <= 0) {
    http_response_code(500);
    exit('无法创建 PDF 任务。');
}
$suffix = !empty($_GET['dl']) ? '&dl=1' : '';
redirect('pdf_job.php?job=' . $jobId . $suffix);
