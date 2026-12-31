<?php
/**
 * 命令行清理孤儿图片。
 *   php tools/media_cleanup.php            只列出，不删除
 *   php tools/media_cleanup.php --delete   真正删除
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('只允许命令行运行');
}

require_once __DIR__ . '/../lib/media.php';
require_once __DIR__ . '/../lib/files.php';
require_once __DIR__ . '/../lib/util.php';

$delete = in_array('--delete', $argv, true);
$list = media_orphans();
$bytes = 0;
foreach ($list as $m) {
    $bytes += (int)$m['size'];
    echo ($delete ? '删除 ' : '孤儿 ') . $m['rel'] . '  ' . human_size((int)$m['size']) . PHP_EOL;
}

if (!$list) {
    echo "没有孤儿图片。" . PHP_EOL;
    exit(0);
}

echo '共 ' . count($list) . ' 张 / ' . human_size($bytes) . PHP_EOL;
if (!$delete) {
    echo '只列出，未删除。加 --delete 才会真正清理。' . PHP_EOL;
    exit(0);
}

$ok = 0;
$fail = 0;
foreach ($list as $m) {
    $res = media_delete($m['rel']);
    if ($res['ok']) {
        $ok++;
    } else {
        $fail++;
        echo '失败：' . $m['rel'] . ' / ' . $res['error'] . PHP_EOL;
    }
}
echo '完成：删除 ' . $ok . ' 张' . ($fail ? '，失败 ' . $fail . ' 张' : '') . PHP_EOL;
