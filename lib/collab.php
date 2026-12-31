<?php
/**
 * 协同编辑令牌：PHP 在页面鉴权后签发，Node WebSocket 服务用同一密钥验签。
 */

require_once __DIR__ . '/../config.php';

function collab_b64url(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function collab_token(int $docId, array $user, bool $writable = false, string $docHash = ''): string
{
    $payload = [
        'd' => $docId,
        'u' => (int)$user['id'],
        'w' => $writable ? 1 : 0,
        'e' => time() + COLLAB_TOKEN_TTL,
    ];
    if ($writable && preg_match('/^[0-9a-f]{16}$/', $docHash)) {
        $payload['h'] = $docHash;
    }
    $encoded = collab_b64url(json_encode($payload, JSON_UNESCAPED_SLASHES));

    $sig = collab_b64url(hash_hmac('sha256', $encoded, COLLAB_SECRET, true));
    return $encoded . '.' . $sig;
}

/** 数据库内容指纹：Node 用它判断落盘房间是否已经落后于数据库。 */
function collab_doc_hash(array $doc): string
{
    $raw = (string)($doc['doc_format'] ?? 'html') . "\0"
        . (string)($doc['content'] ?? '') . "\0"
        . (string)($doc['content_json'] ?? '');
    return substr(hash('sha256', $raw), 0, 16);
}

/** PHP 内部访问 Node 用的 HTTP 地址；浏览器用的 wss 不参与这里。 */
function collab_http_base(): string
{
    return defined('COLLAB_INTERNAL_URL') ? (string)COLLAB_INTERNAL_URL : 'http://127.0.0.1:8083';
}

/** 通过本机 Node 的受保护接口清掉内存房间与落盘快照。 */
function collab_reset_room(int $docId): array
{
    $room = 'doc-' . $docId;
    $base = collab_http_base();
    $url = rtrim((string)$base, '/') . '/reset-room';
    $payload = json_encode(['room' => $room], JSON_UNESCAPED_SLASHES);
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Collab-Secret: " . COLLAB_SECRET . "\r\n",
            'content' => $payload,
            'timeout' => 4,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        return ['ok' => false, 'error' => '协同服务没有响应，请确认 8083 正在运行'];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => '协同服务返回了无法解析的内容'];
    }
    return $data;
}

/** 文档被标成“已通过”时，强制关闭该房间并丢弃内存/落盘协同状态；旧令牌也由 Node 闸门拒绝。 */
function collab_lock_room(int $docId): array
{
    $room = 'doc-' . $docId;
    $base = collab_http_base();
    $url = rtrim((string)$base, '/') . '/lock-room';
    $payload = json_encode(['room' => $room], JSON_UNESCAPED_SLASHES);
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Collab-Secret: " . COLLAB_SECRET . "\r\n",
            'content' => $payload,
            'timeout' => 4,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        return ['ok' => false, 'error' => '协同服务没有响应，旧协同会话可能仍在新服务重启前保持'];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => '协同服务返回了无法解析的内容'];
    }
    return $data;
}

function collab_health(): array
{
    $base = collab_http_base();
    $raw = @file_get_contents(rtrim((string)$base, '/') . '/health', false, stream_context_create([
        'http' => ['timeout' => 3, 'ignore_errors' => true],
    ]));
    if ($raw === false) {
        return ['ok' => false, 'error' => '协同服务没有响应'];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => '协同服务返回异常'];
    }
    return $data;
}

function collab_color_for(int $userId): string
{
    $colors = ['#12715f', '#2f6fb2', '#a35b2a', '#7a4fa3', '#b4423a', '#4c7a34', '#8a6a12', '#2a7f8c'];
    return $colors[($userId - 1) % count($colors)];
}

function collab_client_config(int $docId, array $user, bool $writable = false, string $docHash = ''): array
{
    return [
        'url'   => COLLAB_WS_URL,
        'room'  => 'doc-' . $docId,
        'token' => collab_token($docId, $user, $writable, $docHash),
        'user'  => [
            'name'  => (string)$user['username'],
            'color' => collab_color_for((int)$user['id']),
        ],
    ];
}
