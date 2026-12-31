<?php
/**
 * 外部通知队列：站内通知只负责写库，外部 webhook 由 worker 异步发送。
 * 支持 generic / feishu / wecom 三种 payload；只允许公网 HTTPS，避免 SSRF。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/smtp.php';

function webhook_channel(): string
{
    $channel = strtolower(trim((string)setting('notify_webhook_channel', 'generic')));
    return in_array($channel, ['generic', 'feishu', 'wecom'], true) ? $channel : 'generic';
}

/** 解析并校验 webhook URL；不安全时返回 null。 */
function webhook_url_parts(string $url): ?array
{
    $url = trim($url);
    if ($url === '' || !preg_match('~^https://~i', $url)) {
        return null;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])) {
        return null;
    }
    $host = strtolower((string)$parts['host']);
    if ($host === 'localhost' || $host === 'localhost.localdomain' || str_ends_with($host, '.local')) {
        return null;
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips = [$host];
    } else {
        $ips = @gethostbynamel($host);
        if ($ips === false) {
            $ips = [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
                if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
            }
        }
    }
    if (!$ips) {
        return null;
    }
    foreach ($ips as $ip) {
        if (!webhook_ip_is_public((string)$ip)) {
            return null;
        }
    }
    $port = isset($parts['port']) ? (int)$parts['port'] : 443;
    if ($port < 1 || $port > 65535) {
        return null;
    }
    return [
        'host' => $host,
        'ip'   => (string)$ips[0],
        'port' => $port,
        'url'  => $url,
    ];
}

function webhook_ip_is_public(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $long = ip2long($ip);
        if ($long === false) return false;
        $ranges = [
            ['0.0.0.0', '0.255.255.255'],
            ['10.0.0.0', '10.255.255.255'],
            ['100.64.0.0', '100.127.255.255'],
            ['127.0.0.0', '127.255.255.255'],
            ['169.254.0.0', '169.254.255.255'],
            ['172.16.0.0', '172.31.255.255'],
            ['192.0.0.0', '192.0.2.255'],
            ['192.168.0.0', '192.168.255.255'],
            ['198.18.0.0', '198.19.255.255'],
            ['198.51.100.0', '198.51.100.255'],
            ['203.0.113.0', '203.0.113.255'],
            ['224.0.0.0', '255.255.255.255'],
        ];
        foreach ($ranges as [$from, $to]) {
            if ($long >= ip2long($from) && $long <= ip2long($to)) return false;
        }
        return true;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $lower = strtolower($ip);
        return !($lower === '::1' || str_starts_with($lower, 'fc') || str_starts_with($lower, 'fd')
            || str_starts_with($lower, 'fe80:') || str_starts_with($lower, 'ff'));
    }
    return false;
}

/** 把站内通知格式化成不同机器人的文本消息。 */
function webhook_payload_for_channel(array $payload, string $channel): array
{
    $message = (string)($payload['message'] ?? '');
    if ($channel === 'feishu') {
        $text = '【文稿】' . $message;
        $out = [
            'msg_type' => 'text',
            'content'  => ['text' => $text],
        ];
        $secret = trim((string)setting('notify_webhook_secret', ''));
        if ($secret !== '') {
            $timestamp = time();
            $out['timestamp'] = $timestamp;
            $out['sign'] = base64_encode(hash_hmac('sha256', $timestamp . "\n" . $secret, $secret, true));
        }
        return $out;
    }
    if ($channel === 'wecom') {
        return [
            'msgtype' => 'markdown',
            'markdown' => ['content' => '**文稿** · ' . $message],
        ];
    }
    $payload['channel'] = 'generic';
    return $payload;
}

/** 入队；返回 job id，未配置或 URL 不安全返回 0。 */
function webhook_job_add(array $payload): int
{
    $parts = webhook_url_parts((string)setting('notify_webhook_url', ''));
    if (!$parts) {
        return 0;
    }
    $channel = webhook_channel();
    $json = json_encode(webhook_payload_for_channel($payload, $channel), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return 0;
    }
    $signature = null;
    $secret = trim((string)setting('notify_webhook_secret', ''));
    if ($channel === 'generic' && $secret !== '') {
        $signature = hash_hmac('sha256', $json, $secret);
    }
    $pdo = db();
    $pdo->prepare(
        "INSERT INTO webhook_jobs (channel, url, payload, signature, status, attempts, created_at)
         VALUES (?, ?, ?, ?, 'queued', 0, NOW())"
    )->execute([$channel, $parts['url'], $json, $signature]);
    return (int)$pdo->lastInsertId();
}

function webhook_job_reset_stale(int $minutes = 10): int
{
    $minutes = max(1, min(120, $minutes));
    $stmt = db()->prepare(
        "UPDATE webhook_jobs SET status = 'failed', error = 'worker 中断，通知未确认送达', finished_at = NOW()
         WHERE status = 'running' AND started_at < NOW() - INTERVAL " . $minutes . ' MINUTE'
    );
    $stmt->execute();
    return $stmt->rowCount();
}

function webhook_job_claim(): ?array{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->query(
            "SELECT * FROM webhook_jobs WHERE status = 'queued'
             ORDER BY id ASC LIMIT 1 FOR UPDATE /* SKIP LOCKED dropped for MySQL 5.7 */"
        );
        $job = $stmt->fetch();
        if (!$job) {
            $pdo->commit();
            return null;
        }
        $pdo->prepare(
            "UPDATE webhook_jobs SET status = 'running', attempts = attempts + 1, started_at = NOW() WHERE id = ?"
        )->execute([(int)$job['id']]);
        $pdo->commit();
        $job['status'] = 'running';
        return $job;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function webhook_job_finish(int $jobId, bool $ok, string $error = ''): void
{
    db()->prepare(
        'UPDATE webhook_jobs SET status = ?, error = ?, finished_at = NOW() WHERE id = ?'
    )->execute([$ok ? 'done' : 'failed', $ok ? null : mb_substr($error, 0, 500, 'UTF-8'), $jobId]);
}

/** 单个队列任务：校验 URL 后 POST；禁止重定向，只允许 HTTPS。 */
function webhook_job_deliver(array $job): array
{
    if (($job['channel'] ?? '') === 'email') {
        return email_job_deliver($job);
    }
    $parts = webhook_url_parts((string)$job['url']);
    if (!$parts) {
        return ['ok' => false, 'error' => 'webhook URL 不是公网 HTTPS'];
    }
    $json = (string)$job['payload'];
    $headers = ['Content-Type: application/json; charset=utf-8'];
    if (!empty($job['signature'])) {
        $headers[] = 'X-DocEdit-Signature: ' . (string)$job['signature'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => '服务器没有 curl 扩展'];
    }
    $ch = curl_init($parts['url']);
    $resolve = [$parts['host'] . ':' . $parts['port'] . ':' . $parts['ip']];
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_NOSIGNAL => 1,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => $resolve,
    ]);
    $body = @curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    @curl_close($ch);
    if ($body === false || $err !== '' || $code < 200 || $code >= 300) {
        return ['ok' => false, 'error' => $err !== '' ? $err : ('HTTP ' . $code)];
    }
    return ['ok' => true, 'body' => (string)$body];
}
