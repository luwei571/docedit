<?php
/**
 * 文件读取（登录 + 归属校验）
 * file_raw.php?id=12                原件（默认）
 * file_raw.php?id=12&mode=view      归一化预览 PDF（老格式）
 * file_raw.php?id=12&mode=edit      归一化可编辑 docx（老格式）
 * file_raw.php?id=12&dl=1           作为附件下载
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/files.php';

$user = require_login();
$id   = (int)($_GET['id'] ?? 0);
$row  = file_get_for_user($id, $user);

if (!$row) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo '文件不存在';
    exit;
}

$mode = (string)($_GET['mode'] ?? 'raw');
if ($mode === 'view') {
    if (!file_has_normalized_view($row)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo '这个文件没有归一化预览';
        exit;
    }
    $abs = file_view_abs($row);
} elseif ($mode === 'edit') {
    if (!file_can_edit_doc($row)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo '这个文件没有可编辑版本';
        exit;
    }
    $abs = file_edit_abs($row);
} else {
    $mode = 'raw';
    $abs = file_abs($row);
}

if (!is_file($abs)) {
    http_response_code(410);
    header('Content-Type: text/plain; charset=utf-8');
    echo '文件已被移走';
    exit;
}

$types = [
    'pdf'  => 'application/pdf',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'doc'  => 'application/msword',
    'docm' => 'application/vnd.ms-word.document.macroEnabled.12',
    'dotx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.template',
    'wps'  => 'application/vnd.ms-works',
    'rtf'  => 'application/rtf',
];
if ($mode === 'view') {
    $type = 'application/pdf';
    $display = (string)pathinfo((string)$row['name'], PATHINFO_FILENAME) . '.pdf';
} elseif ($mode === 'edit') {
    $type = $types['docx'];
    $display = (string)pathinfo((string)$row['name'], PATHINFO_FILENAME) . '.docx';
} else {
    $type = $types[(string)$row['ext']] ?? 'application/octet-stream';
    $display = (string)$row['name'];
}

$dl = !empty($_GET['dl']);
$size = (int)filesize($abs);

header('Content-Type: ' . $type);
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0, no-store');
$ascii = preg_replace('/[^\x20-\x7E]/', '_', $display) ?: ('file.' . pathinfo($display, PATHINFO_EXTENSION));
header(
    'Content-Disposition: ' . ($dl ? 'attachment' : 'inline') .
    '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($display)
);

// PDF.js / 浏览器播放器需要 Range 才能按页懒加载；只支持单段 Range，多段回退 200 整文件。
$range = (string)($_SERVER['HTTP_RANGE'] ?? '');
$start = 0;
$end = $size - 1;
$partial = false;
if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/i', trim($range), $m)) {
    if ($m[1] === '' && $m[2] === '') {
        $range = '';
    } elseif ($m[1] === '') {
        $suffix = (int)$m[2];
        if ($suffix > 0) {
            $start = max(0, $size - $suffix);
            $partial = true;
        }
    } else {
        $start = (int)$m[1];
        $end = $m[2] === '' ? $size - 1 : min((int)$m[2], $size - 1);
        $partial = true;
    }
}
if ($partial && ($start > $end || $start >= $size)) {
    http_response_code(416);
    header('Content-Range: bytes */' . $size);
    exit;
}

if ($partial) {
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    header('Content-Length: ' . ($end - $start + 1));
} else {
    header('Content-Length: ' . $size);
}

if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
    exit;
}

$fh = fopen($abs, 'rb');
if (!$fh) {
    http_response_code(500);
    exit;
}
if ($start > 0) {
    fseek($fh, $start);
}
$left = $end - $start + 1;
while ($left > 0 && !feof($fh)) {
    $chunk = fread($fh, min(8192, $left));
    if ($chunk === false || $chunk === '') {
        break;
    }
    echo $chunk;
    $left -= strlen($chunk);
}
fclose($fh);
