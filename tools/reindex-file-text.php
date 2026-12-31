<?php
/**
 * 为文件库里的历史文件补建全文索引（只允许 CLI）。
 *
 *   php tools/reindex-file-text.php            # 只处理还没有记录的文件
 *   php tools/reindex-file-text.php --force    # 全部重新抽取（包括 unsupported/failed）
 *   php tools/reindex-file-text.php --limit=50 # 单次上限，便于分批跑
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/files.php';
require_once __DIR__ . '/../lib/file_text.php';

$force = in_array('--force', $argv, true);
$limit = 0;
foreach ($argv as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, (int)$m[1]);
    }
}

try {
    $rows = db()->query('SELECT id, user_id, name, ext, path, size FROM files ORDER BY id ASC')->fetchAll();
    $done = 0;
    $skip = 0;
    $ready = 0;
    $unsupported = 0;
    $failed = 0;
    foreach ($rows as $row) {
        if ($limit > 0 && $done >= $limit) {
            break;
        }
        $existing = file_text_get((int)$row['id']);
        if ($existing && !$force && in_array((string)$existing['status'], ['ready', 'unsupported'], true)) {
            $skip++;
            continue;
        }
        $done++;
        $res = file_text_extract((int)$row['id'], file_abs($row), (string)$row['ext']);
        $status = (string)($res['status'] ?? 'failed');
        if ($status === 'ready') {
            $ready++;
        } elseif ($status === 'unsupported') {
            $unsupported++;
        } else {
            $failed++;
        }
        echo '#' . (int)$row['id'] . ' ' . (string)$row['name'] . ' => ' . $status
            . (!empty($res['error']) ? '（' . $res['error'] . '）' : '')
            . (!empty($res['chars']) ? ' chars=' . (int)$res['chars'] : '') . "\n";
    }
    echo "完成：处理 $done，跳过 $skip，ready $ready，unsupported $unsupported，failed $failed\n";
    exit($failed > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '补建全文索引失败：' . $e->getMessage() . "\n");
    exit(1);
}
