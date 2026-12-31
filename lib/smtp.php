<?php
/**
 * SMTP 通知：使用 PHPMailer 作为传输层，支持 smtps / STARTTLS / 无加密。
 * 配置只存在 settings 表，邮件正文进入 webhook_jobs 队列，worker 异步发送。
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';

$smtpAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($smtpAutoload)) {
    require_once $smtpAutoload;
}

const SMTP_TIMEOUT = 10;

function smtp_email_valid(string $email): bool
{
    $email = trim($email);
    return $email !== ''
        && !preg_match('/[\r\n]/', $email)
        && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function smtp_recipients(string $raw): array
{
    $parts = preg_split('/[,;\s]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out = [];
    foreach ($parts as $p) {
        $p = trim($p);
        if (smtp_email_valid($p) && !in_array($p, $out, true)) {
            $out[] = $p;
        }
        if (count($out) >= 10) break;
    }
    return $out;
}

function smtp_secure_mode(): string
{
    $mode = strtolower(trim(setting('notify_smtp_secure', 'tls')));
    return in_array($mode, ['tls', 'ssl', 'none'], true) ? $mode : 'tls';
}

function smtp_host(): string
{
    return trim(setting('notify_smtp_host', ''));
}

function smtp_port(): int
{
    $port = setting_int('notify_smtp_port', 587);
    return max(1, min(65535, $port));
}

function smtp_from(): string
{
    $from = trim(setting('notify_smtp_from', ''));
    return smtp_email_valid($from) ? $from : '';
}

function smtp_configured(): bool
{
    return smtp_host() !== '' && smtp_from() !== '' && smtp_recipients(setting('notify_email_to', '')) && smtp_port() > 0;
}

/**
 * 发送一封纯文本 UTF-8 邮件。
 * @param string[] $recipients
 */
function smtp_send(string $subject, string $body, array $recipients): array
{
    if (!smtp_configured()) {
        return ['ok' => false, 'error' => '邮件通知未配置完整'];
    }
    $recipients = array_values(array_filter($recipients, 'smtp_email_valid'));
    if (!$recipients) {
        return ['ok' => false, 'error' => '收件人无效'];
    }

    $host = smtp_host();
    $port = smtp_port();
    $secure = smtp_secure_mode();
    $user = trim(setting('notify_smtp_user', ''));
    $pass = (string)setting('notify_smtp_pass', '');
    $from = smtp_from();
    $fromName = trim((string)setting('notify_smtp_from_name', ''));

    // 先挡住配置里的换行符，PHPMailer 也会校验，但错误信息更明确。
    foreach (['host' => $host, 'user' => $user, 'from' => $from, 'from_name' => $fromName] as $label => $value) {
        if (preg_match('/[\r\n]/', $value)) {
            return ['ok' => false, 'error' => 'SMTP 配置包含换行符：' . $label];
        }
    }
    if ($user !== '' && $pass === '') {
        return ['ok' => false, 'error' => 'SMTP 用户名已填写但密码为空'];
    }
    if (!class_exists(PHPMailer::class)) {
        return ['ok' => false, 'error' => 'PHPMailer 未安装，请先在站点根执行 composer install'];
    }

    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->SMTPDebug = SMTP::DEBUG_OFF;
        $mail->Timeout = SMTP_TIMEOUT;
        $mail->Host = $host;
        $mail->Port = $port;
        $mail->SMTPAuth = $user !== '';
        $mail->Username = $user;
        $mail->Password = $pass;
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        $mail->XMailer = 'DocEdit';

        // 明确指定加密方式，避免“无加密”配置被 PHPMailer 的自动 STARTTLS 改写。
        $mail->SMTPAutoTLS = false;
        if ($secure === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($secure === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPSecure = '';
        }
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
            ],
        ];

        if ($fromName !== '') {
            $mail->setFrom($from, $fromName);
        } else {
            $mail->setFrom($from);
        }
        foreach ($recipients as $to) {
            $mail->addAddress($to);
        }

        $mail->isHTML(false);
        $mail->Subject = str_replace(["\r", "\n"], ' ', $subject);
        $mail->Body = $body;
        $mail->AltBody = $body;
        $mail->send();
        return ['ok' => true];
    } catch (Throwable $e) {
        $message = trim($e->getMessage());
        if ($message === '') $message = '未知 SMTP 错误';
        return ['ok' => false, 'error' => 'SMTP 发送失败：' . mb_substr($message, 0, 500, 'UTF-8')];
    }
}

/** 把站内通知排成邮件任务；返回 job id，未配置返回 0。 */
function email_job_add(array $payload): int
{
    if (!smtp_configured()) return 0;
    $site = site_name();
    $message = trim((string)($payload['message'] ?? ''));
    if ($message === '') return 0;
    $docTitle = trim((string)($payload['doc_title'] ?? ''));
    $docId = (int)($payload['doc_id'] ?? 0);
    $actor = trim((string)($payload['actor_name'] ?? ''));
    $type = trim((string)($payload['type'] ?? 'notification'));
    $subject = '【' . $site . '】' . ($docTitle !== '' ? $docTitle : '新通知');
    $lines = [
        '站点：' . $site,
        '文档：' . ($docTitle !== '' ? $docTitle : '（无）'),
        '操作人：' . ($actor !== '' ? $actor : '系统'),
        '类型：' . $type,
    ];
    $base = site_base_url();
    if ($docId > 0 && $base !== '') {
        $lines[] = '链接：' . $base . '/editor.php?id=' . $docId;
    }
    $lines[] = '';
    $lines[] = $message;
    $lines[] = '';
    $lines[] = '时间：' . date('Y-m-d H:i:s');
    $body = implode("\n", $lines);
    $recipients = smtp_recipients(setting('notify_email_to', ''));
    $json = json_encode([
        'event' => 'email',
        'subject' => $subject,
        'body' => $body,
        'to' => $recipients,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) return 0;
    $pdo = db();
    $pdo->prepare(
        "INSERT INTO webhook_jobs (channel, url, payload, signature, status, attempts, created_at)
         VALUES ('email', ?, ?, NULL, 'queued', 0, NOW())"
    )->execute(['smtp://' . smtp_host() . ':' . smtp_port(), $json]);
    return (int)$pdo->lastInsertId();
}

/** worker 的执行端：payload 里只有收件人和正文，密码始终从 settings 读。 */
function email_job_deliver(array $job): array
{
    $payload = json_decode((string)$job['payload'], true);
    if (!is_array($payload)) return ['ok' => false, 'error' => '邮件任务 JSON 无效'];
    $to = is_array($payload['to'] ?? null) ? $payload['to'] : [];
    return smtp_send((string)($payload['subject'] ?? '文稿通知'), (string)($payload['body'] ?? ''), $to);
}
