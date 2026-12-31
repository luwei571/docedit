<?php
/**
 * 媒体读取代理：/media.php?p=uploads/202611/xxxx.jpg
 * 原图与缩略图都在 Web 根目录之外，这里只放行上传时生成的哈希文件名。
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/media.php';

$rel = str_replace('\\', '/', (string)($_GET['p'] ?? ''));
$rel = ltrim($rel, '/');
if (!media_rel_is_valid($rel)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo '图片不存在';
    exit;
}

/* 登录用户可直接访问；公开分享页必须带短时签名，避免哈希 URL 泄露后永久可读。 */
if (!current_user()) {
    $token = (string)($_GET['t'] ?? '');
    $exp = (int)($_GET['e'] ?? 0);
    $sig = (string)($_GET['s'] ?? '');
    if (!media_signed_url_valid($rel, $token, $exp, $sig)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo '图片无权访问';
        exit;
    }
}

$abs = UPLOAD_DIR . '/' . preg_replace('#^uploads/#', '', $rel);
$real = realpath($abs);
$base = realpath(UPLOAD_DIR);
if (!$real || !$base || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo '图片不存在';
    exit;
}

$types = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
];
$ext = strtolower((string)pathinfo($real, PATHINFO_EXTENSION));
$type = $types[$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $type);
header('Content-Length: ' . filesize($real));
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
    readfile($real);
}
