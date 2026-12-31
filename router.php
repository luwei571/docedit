<?php
/**
 * PHP 内置服务器路由：上传目录在 Web 根之外，/uploads/... 交给 media.php 流式读取；
 * 同时阻断 storage、logs、lib、tools、collab-server、配置和数据库脚本的直接访问。
 */

$uri = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = rawurldecode($uri);

if (preg_match('#^/uploads/#', $path)) {
    $_GET['p'] = ltrim($path, '/');
    require __DIR__ . '/media.php';
    return true;
}

if (preg_match('#^/(storage|logs|lib|tools|collab-server|gateway-server|\.git)(/|$)#i', $path)
    || preg_match('#^/(config\.php|schema\.sql|README\.md|router\.php)$#i', $path)
    || preg_match('#\.(sql|md|log|ini|bak|env|json|lock|ps1|sh)$#i', $path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    return true;
}

return false;
