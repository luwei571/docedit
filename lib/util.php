<?php
/**
 * 小工具：时间格式化、HTML 转义
 */

if (!function_exists('e')) {
    function e(?string $s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

/** 把数组安全地写进 <script> 上下文，避免文件名/备注里的 </script> 提前闭合。 */
function json_for_script($data): string
{
    return json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_HEX_TAG
        | JSON_HEX_AMP
        | JSON_HEX_APOS
        | JSON_HEX_QUOT
    ) ?: 'null';
}

/** 当前请求是否走 HTTPS（兼容 Nginx 的 X-Forwarded-Proto）。 */
function request_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    $proto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    return $proto === 'https';
}

/** 只接受合法 Host，避免分享链接/重置链接被 Host 头污染。 */
function request_host(): string
{
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '' && preg_match('/^[A-Za-z0-9._\-:\[\]]+$/', $host)) {
        return $host;
    }
    return '127.0.0.1';
}

function human_time(?string $datetime): string
{
    if (!$datetime) {
        return '';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '';
    }
    $diff = time() - $ts;

    if ($diff < 60) {
        return '刚刚';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' 分钟前';
    }
    if ($diff < 86400 && date('Y-m-d', $ts) === date('Y-m-d')) {
        return '今天 ' . date('H:i', $ts);
    }
    if ($diff < 172800) {
        return '昨天 ' . date('H:i', $ts);
    }
    if (date('Y', $ts) === date('Y')) {
        return date('n 月 j 日 H:i', $ts);
    }
    return date('Y 年 n 月 j 日', $ts);
}

function full_time(?string $datetime): string
{
    if (!$datetime) {
        return '';
    }
    $ts = strtotime($datetime);
    return $ts ? date('Y-m-d H:i', $ts) : '';
}

/** 以当前请求的协议与主机拼绝对地址（站点按根目录部署） */
function absolute_url(string $path): string
{
    if (function_exists('site_base_url')) {
        $base = site_base_url();
        if ($base !== '') {
            return rtrim($base, '/') . '/' . ltrim($path, '/');
        }
    }
    $host = request_host();
    return (request_is_https() ? 'https://' : 'http://') . $host . '/' . ltrim($path, '/');
}
