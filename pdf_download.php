<?php
/**
 * 下载 mPDF 队列结果；只允许任务所属账号，文件必须位于数据目录的 tmp/pdf 下。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/jobs.php';

$user = require_login();
$jobId = (int)($_GET['job'] ?? 0);
$job = doc_job_get_for_user($jobId, (int)$user['id']);
if (!$job) {
    http_response_code(404);
    exit('任务不存在或不属于当前账号。');
}
if ((string)$job['status'] !== 'done') {
    http_response_code(409);
    exit('PDF 还没有生成完成。');
}

$path = (string)($job['result_path'] ?? '');
$root = realpath(DATA_DIR . '/tmp/pdf');
$real = $path !== '' ? realpath($path) : false;
if ($root === false || $real === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) {
    http_response_code(410);
    exit('PDF 文件已被清理，请重新生成。');
}

$title = '文档';
try {
    $stmt = db()->prepare('SELECT title FROM documents WHERE id = ?');
    $stmt->execute([(int)$job['doc_id']]);
    $title = (string)($stmt->fetchColumn() ?: $title);
} catch (Throwable $e) {
    // 标题只影响文件名，失败不阻塞下载。
}
$file = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '', $title) ?: '文档';
$file = mb_substr($file, 0, 60, 'UTF-8') . '.pdf';
$ascii = preg_replace('/[^\x20-\x7E]/', '_', $file);
$attachment = !empty($_GET['dl']);

header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($real));
header('Content-Disposition: ' . ($attachment ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file));
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
readfile($real);

@unlink($real);
try {
    db()->prepare('DELETE FROM doc_jobs WHERE id = ?')->execute([$jobId]);
} catch (Throwable $e) {
    // 清理失败不影响已经发送的文件。
}
