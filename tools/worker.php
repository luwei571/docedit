<?php
/**
 * 低配版后台 worker：消费 webhook_jobs（Webhook / SMTP 邮件）与 doc_jobs（mPDF / 交付包）。
 *   php tools/worker.php          持续消费
 *   php tools/worker.php --once   只处理一条，便于测试
 *
 * 生产环境由 systemd 常驻，见 deploy/docedit-worker.service。
 * 浏览器打印模式不会产生 PDF 任务，但 Webhook / 邮件仍依赖此 worker。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/lib/db.php';
require_once dirname(__DIR__) . '/lib/settings.php';
require_once dirname(__DIR__) . '/lib/pdf.php';
require_once dirname(__DIR__) . '/lib/jobs.php';
require_once dirname(__DIR__) . '/lib/webhook.php';
require_once dirname(__DIR__) . '/lib/bundle.php';

$once = in_array('--once', $argv ?? [], true);
$tmp = DATA_DIR . '/tmp';
if (!is_dir($tmp) && !mkdir($tmp, 0775, true) && !is_dir($tmp)) {
    fwrite(STDERR, "无法创建临时目录\n");
    exit(1);
}
$pidFile = $tmp . '/worker.pid';
$logFile = $tmp . '/worker.log';
$stale = doc_job_reset_stale();
$staleHooks = webhook_job_reset_stale();
file_put_contents($pidFile, (string)getmypid());
file_put_contents(
    $logFile,
    date('Y-m-d H:i:s') . " worker start pid=" . getmypid() . " pdf_engine=" . pdf_engine()
    . " stale_reset=" . $stale . " webhook_stale=" . $staleHooks . "\n",
    FILE_APPEND
);
register_shutdown_function(static function () use ($pidFile, $logFile): void {
    @file_put_contents($logFile, date('Y-m-d H:i:s') . " worker stop pid=" . getmypid() . "\n", FILE_APPEND);
    @unlink($pidFile);
});

$running = true;
$job = null;
while ($running) {
    try {
        $hook = webhook_job_claim();
        if ($hook) {
            $res = webhook_job_deliver($hook);
            $ok = !empty($res['ok']);
            file_put_contents(
                $logFile,
                date('Y-m-d H:i:s') . " webhook=" . $hook['id'] . " channel=" . $hook['channel']
                . " ok=" . ($ok ? '1' : '0') . " " . ($res['error'] ?? '') . "\n",
                FILE_APPEND
            );
            webhook_job_finish((int)$hook['id'], $ok, (string)($res['error'] ?? ''));
            if ($once) break;
            continue;
        }

        $job = doc_job_claim();
        if (!$job) {
            if ($once) break;
            sleep(2);
            continue;
        }
        $kind = (string)($job['kind'] ?? 'pdf');
        if ($kind === 'bundle') {
            $res = bundle_build((int)$job['doc_id'], (int)$job['user_id']);
        } elseif ($kind !== 'pdf') {
            $res = ['ok' => false, 'error' => '低配版 worker 不支持任务类型：' . $kind];
        } elseif (pdf_engine() !== 'mpdf') {
            $res = ['ok' => false, 'error' => '当前 PDF_ENGINE=browser，不执行服务端 PDF 任务；请改用浏览器打印。'];
        } else {
            $res = pdf_for_document((int)$job['doc_id'], (int)$job['user_id']);
        }
        $ok = !empty($res['ok']);
        $resultPath = $ok ? (string)($res['path'] ?? '') : '';
        file_put_contents(
            $logFile,
            date('Y-m-d H:i:s') . " job=" . $job['id'] . " doc=" . $job['doc_id']
            . " ok=" . ($ok ? '1' : '0') . " " . ($res['error'] ?? '') . "\n",
            FILE_APPEND
        );
        doc_job_finish(
            (int)$job['id'],
            $ok,
            (string)($res['error'] ?? ''),
            $resultPath
        );
        $job = null;
        if ($once) break;
    } catch (Throwable $e) {
        if ($job) {
            try {
                doc_job_finish((int)$job['id'], false, 'worker 异常：' . $e->getMessage());
            } catch (Throwable $inner) {
                // 数据库也失败时只能留给下次启动的 stale reset。
            }
            $job = null;
        }
        file_put_contents($logFile, date('Y-m-d H:i:s') . " worker error: " . $e->getMessage() . "\n", FILE_APPEND);
        error_log('worker: ' . $e->getMessage());
        if ($once) {
            fwrite(STDERR, $e->getMessage() . "\n");
            exit(1);
        }
        sleep(3);
    }
}
