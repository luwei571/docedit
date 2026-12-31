<?php
/**
 * 轻量清理：限流窗口、分享访问日志、通知、回收站、自动版本、临时文件、过期队列。
 * 用法：php tools/cleanup.php [--dry-run]
 * 建议每天低峰跑一次（cron / Windows 任务计划）。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/trash.php';
require_once __DIR__ . '/../lib/versions.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);
$pdo = db_connect();

$sqlJobs = [
    'rate_limits' => [
        'sql' => 'DELETE FROM rate_limits WHERE updated_at < NOW() - INTERVAL 1 DAY',
        'label' => '限流窗口（1 天前）',
    ],
    'share_views' => [
        'sql' => 'DELETE FROM share_views WHERE created_at < NOW() - INTERVAL 180 DAY',
        'label' => '分享访问日志（180 天前）',
    ],
    'notifications' => [
        'sql' => 'DELETE FROM notifications
                  WHERE (read_at IS NOT NULL AND read_at < NOW() - INTERVAL 90 DAY)
                     OR created_at < NOW() - INTERVAL 365 DAY',
        'label' => '已读/过期通知（90 天 / 365 天）',
    ],
    'doc_jobs' => [
        'sql' => "DELETE FROM doc_jobs
                  WHERE status IN ('done','failed') AND finished_at < NOW() - INTERVAL 30 DAY",
        'label' => '已完成/失败任务（30 天前）',
    ],
    'webhook_jobs' => [
        'sql' => "DELETE FROM webhook_jobs
                  WHERE status IN ('done','failed') AND finished_at < NOW() - INTERVAL 30 DAY",
        'label' => '外部通知队列（30 天前）',
    ],
    'doc_views' => [
        'sql' => 'DELETE FROM doc_views WHERE created_at < NOW() - INTERVAL 365 DAY',
        'label' => '阅读回执（365 天前）',
    ],
];

foreach ($sqlJobs as $name => $job) {
    try {
        if ($dryRun) {
            $countSql = preg_replace('/^DELETE FROM [^ ]+/', 'SELECT COUNT(*) FROM ' . $name, $job['sql']);
            $stmt = $pdo->query($countSql);
            $count = (int)$stmt->fetchColumn();
            echo '[dry-run] ' . $job['label'] . '：将删除 ' . $count . " 行\n";
            continue;
        }
        $count = (int)$pdo->exec($job['sql']);
        echo $job['label'] . '：删除 ' . $count . " 行\n";
    } catch (Throwable $e) {
        fwrite(STDERR, $name . ' 清理失败：' . $e->getMessage() . "\n");
        exit(1);
    }
}

/* 回收站：按后台设置的保留天数彻底删除。 */
try {
    $days = trash_days();
    if ($dryRun) {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM documents
             WHERE deleted_at IS NOT NULL AND deleted_at < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)'
        );
        $stmt->execute();
        echo '[dry-run] 回收站过期文档（' . $days . ' 天）：将删除 ' . (int)$stmt->fetchColumn() . " 行\n";
    } else {
        echo '回收站过期文档（' . $days . ' 天）：删除 ' . trash_purge_expired_all() . " 行\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'trash 清理失败：' . $e->getMessage() . "\n");
    exit(1);
}

/* 自动版本：命名版本永久保留，未命名自动版本每篇最多 DOC_VERSION_KEEP 个。 */
try {
    if ($dryRun) {
        echo '[dry-run] 自动版本：按每篇保留最近 ' . DOC_VERSION_KEEP . " 个未命名版本裁剪\n";
    } else {
        $pruned = version_prune_all();
        echo '自动版本：删除 ' . $pruned . " 行\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'version 清理失败：' . $e->getMessage() . "\n");
    exit(1);
}

/* 临时 PDF / 交付包：只清理明确位于 DATA_DIR/tmp 下、超过 24 小时的文件。 */
try {
    $tmpRoot = DATA_DIR . '/tmp';
    $cutoff = time() - 86400;
    $count = 0;
    if (is_dir($tmpRoot)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getMTime() >= $cutoff) {
                continue;
            }
            $count++;
            if (!$dryRun) {
                @unlink($file->getPathname());
            }
        }
    }
    echo ($dryRun ? '[dry-run] ' : '') . '临时文件（24 小时前）：' . ($dryRun ? '将删除 ' : '删除 ') . $count . " 个\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'tmp 清理失败：' . $e->getMessage() . "\n");
    exit(1);
}
