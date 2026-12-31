<?php
/**
 * 图片上传接口（登录用户）
 * multipart POST：file=图片, _csrf=令牌
 * 返回 JSON：{ ok, url, thumb, width, height, bytes_before, bytes_after }
 *
 * 上传后统一重编码（长边 1600、JPEG 82），并生成 480px 缩略图。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/image.php';
require_once __DIR__ . '/lib/settings.php';

header('Content-Type: application/json; charset=utf-8');

$user = require_login_api();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '只接受 POST']);
    exit;
}

if (!csrf_verify($_POST['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => '页面已失效，请刷新后重试']);
    exit;
}

if (!isset($_FILES['file'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '没有收到文件']);
    exit;
}

$f = $_FILES['file'];

if ($f['error'] !== UPLOAD_ERR_OK) {
    $msg = $f['error'] === UPLOAD_ERR_INI_SIZE
        ? '图片超过服务器允许的大小（php.ini 的 upload_max_filesize）'
        : '上传失败（错误码 ' . $f['error'] . '）';
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

$maxBytes = image_max_mb() * 1024 * 1024;
if ($f['size'] > $maxBytes) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => '图片不能超过 ' . image_max_mb() . 'MB']);
    exit;
}

$result = image_store($f);
if (!$result['ok']) {
    http_response_code(415);
    echo json_encode($result);
    exit;
}

echo json_encode([
    'ok'           => true,
    'url'          => $result['url'],
    'thumb'        => $result['thumb'],
    'width'        => $result['width'],
    'height'       => $result['height'],
    'bytes_before' => $result['bytes_before'],
    'bytes_after'  => $result['bytes_after'],
]);
