<?php
/**
 * 站点设置：后台可改的运行参数，存 settings 表，读一次缓存一次。
 * 没写过的键用 settings_defaults() 里的默认值。
 */

require_once __DIR__ . '/db.php';

function settings_defaults(): array
{
    return [
        'site_name'          => '文稿',
        'site_tagline'       => '一个够用的在线文档编辑器',
        'site_base_url'      => '',
        'register_open'      => '0',
        'page_size'          => '12',
        'trash_days'         => '30',
        'file_max_mb'        => '24',
        'file_quota_mb'      => '1024',
        'image_max_mb'       => '5',
        'share_default_days' => '7',
        'notify_webhook_url' => '',
        'notify_webhook_secret' => '',
        'notify_webhook_channel' => 'generic',
        'notify_email_to' => '',
        'notify_smtp_host' => '',
        'notify_smtp_port' => '587',
        'notify_smtp_secure' => 'tls',
        'notify_smtp_user' => '',
        'notify_smtp_pass' => '',
        'notify_smtp_from' => '',
        'notify_smtp_from_name' => '',
    ];
}

/** 全部设置（默认值 + 库里覆盖） */
function settings_all(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }
    $cache = settings_defaults();
    try {
        foreach (db()->query('SELECT skey, svalue FROM settings') as $row) {
            $cache[$row['skey']] = $row['svalue'];
        }
    } catch (Throwable $e) {
        // 表还没建好时用默认值，不影响首屏
    }
    return $cache;
}

function setting(string $key, ?string $default = null): string
{
    $all = settings_all();
    if (array_key_exists($key, $all)) {
        return (string)$all[$key];
    }
    return $default ?? '';
}

function setting_int(string $key, ?int $default = null): int
{
    $v = setting($key, $default === null ? null : (string)$default);
    return is_numeric($v) ? (int)$v : (int)$default;
}

function setting_bool(string $key): bool
{
    return setting($key) === '1';
}

function setting_set(string $key, string $value): void
{
    $stmt = db()->prepare(
        'INSERT INTO settings (skey, svalue, updated_at) VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), updated_at = NOW()'
    );
    $stmt->execute([$key, $value]);
}

/* ---- 常用读取，页面上少写 key ---- */
function site_name(): string
{
    $v = trim(setting('site_name'));
    return $v !== '' ? $v : '文稿';
}

function site_tagline(): string
{
    return setting('site_tagline');
}

/** 对外访问地址（分享链接 / 二维码用）；留空则按当前请求的 host 拼 */
function site_base_url(): string
{
    return rtrim(trim(setting('site_base_url', '')), '/');
}

function register_open(): bool
{
    return setting_bool('register_open');
}

function trash_days(): int
{
    return max(1, min(365, setting_int('trash_days', 30)));
}

function page_size(): int
{
    return max(1, min(100, setting_int('page_size', 12)));
}

function file_max_mb(): int
{
    return max(1, min(200, setting_int('file_max_mb', 24)));
}

/** 单个账号的文件库累计配额（MB）；0 表示不限制 */
function file_quota_mb(): int
{
    return max(0, min(102400, setting_int('file_quota_mb', 1024)));
}

function image_max_mb(): int
{
    return max(1, min(50, setting_int('image_max_mb', 5)));
}

function share_default_days(): int
{
    $v = setting_int('share_default_days', 7);
    return in_array($v, [1, 7, 30, 90, 0], true) ? $v : 7;
}
