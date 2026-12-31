<?php
/**
 * 站点设置：品牌、注册开关、分页、回收站保留、上传上限、分享默认有效期。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';
require_once __DIR__ . '/../lib/files.php';
require_once __DIR__ . '/../lib/media.php';
require_once __DIR__ . '/../lib/webhook.php';
require_once __DIR__ . '/../lib/smtp.php';

$user = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_ok();

    $siteName = trim((string)($_POST['site_name'] ?? ''));
    $tagline  = trim((string)($_POST['site_tagline'] ?? ''));
    $baseUrl  = trim((string)($_POST['site_base_url'] ?? ''));
    $pageSize = (int)($_POST['page_size'] ?? 12);
    $trashDays = (int)($_POST['trash_days'] ?? 30);
    $fileMb   = (int)($_POST['file_max_mb'] ?? 24);
    $fileQuotaMb = (int)($_POST['file_quota_mb'] ?? 1024);
    $imageMb  = (int)($_POST['image_max_mb'] ?? 5);
    $shareDays = (int)($_POST['share_default_days'] ?? 7);
    $register = !empty($_POST['register_open']) ? '1' : '0';
    $webhookUrl = trim((string)($_POST['notify_webhook_url'] ?? ''));
    $webhookSecret = trim((string)($_POST['notify_webhook_secret'] ?? ''));
    $webhookChannel = strtolower(trim((string)($_POST['notify_webhook_channel'] ?? 'generic')));
    if (!in_array($webhookChannel, ['generic', 'feishu', 'wecom'], true)) $webhookChannel = 'generic';
    $emailTo = trim((string)($_POST['notify_email_to'] ?? ''));
    $smtpHost = trim((string)($_POST['notify_smtp_host'] ?? ''));
    $smtpPort = (int)($_POST['notify_smtp_port'] ?? 587);
    $smtpSecure = strtolower(trim((string)($_POST['notify_smtp_secure'] ?? 'tls')));
    $smtpUser = trim((string)($_POST['notify_smtp_user'] ?? ''));
    $smtpPass = (string)($_POST['notify_smtp_pass'] ?? '');
    $smtpFrom = trim((string)($_POST['notify_smtp_from'] ?? ''));
    $smtpFromName = trim((string)($_POST['notify_smtp_from_name'] ?? ''));

    if ($siteName === '' || mb_strlen($siteName, 'UTF-8') > 20) {
        admin_flash_set('站点名称要填，且不超过 20 个字。', 'err');
        redirect('settings.php');
    }
    if (mb_strlen($tagline, 'UTF-8') > 60) {
        admin_flash_set('副标题不超过 60 个字。', 'err');
        redirect('settings.php');
    }
    if ($baseUrl !== '') {
        if (!preg_match('~^https?://~i', $baseUrl)) {
            $baseUrl = 'http://' . $baseUrl;
        }
        $baseUrl = rtrim($baseUrl, '/');
        if (!preg_match('~^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?$~i', $baseUrl)) {
            admin_flash_set('对外访问地址只填协议 + 域名/IP + 端口，例如 http://192.168.1.10:8082，不要带路径。', 'err');
            redirect('settings.php');
        }
    }
    if (!in_array($shareDays, [0, 1, 7, 30, 90], true)) {
        $shareDays = 7;
    }
    if ($webhookUrl !== '' && (!preg_match('~^https://~i', $webhookUrl) || mb_strlen($webhookUrl, 'UTF-8') > 240)) {
        admin_flash_set('Webhook 必须是公网 HTTPS 地址（不接受 http/内网），且不超过 240 个字符。', 'err');
        redirect('settings.php');
    }
    if ($webhookUrl !== '' && !webhook_url_parts($webhookUrl)) {
        admin_flash_set('Webhook 地址无法解析到公网 IP，或指向了内网 / 本机 / 保留地址。请换一个公网 HTTPS 地址。', 'err');
        redirect('settings.php');
    }
    if (mb_strlen($webhookSecret, 'UTF-8') > 120) {
        admin_flash_set('Webhook 签名密钥不超过 120 个字符。', 'err');
        redirect('settings.php');
    }
    if ($emailTo !== '') {
        if (!smtp_recipients($emailTo)) {
            admin_flash_set('邮件收件人格式不正确；多个地址用逗号分隔，最多 10 个。', 'err');
            redirect('settings.php');
        }
        if ($smtpHost === '' || preg_match('/[\r\n]/', $smtpHost)) {
            admin_flash_set('启用邮件通知时必须填写 SMTP 服务器，且不能包含换行符。', 'err');
            redirect('settings.php');
        }
        if ($smtpPort < 1 || $smtpPort > 65535) {
            admin_flash_set('SMTP 端口必须在 1–65535 之间。', 'err');
            redirect('settings.php');
        }
        if (!in_array($smtpSecure, ['tls', 'ssl', 'none'], true)) {
            admin_flash_set('SMTP 加密方式只能是 TLS / SSL / 不加密。', 'err');
            redirect('settings.php');
        }
        if (!smtp_email_valid($smtpFrom)) {
            admin_flash_set('发件人邮箱格式不正确。', 'err');
            redirect('settings.php');
        }
        if (mb_strlen($smtpUser, 'UTF-8') > 120 || mb_strlen($smtpPass, 'UTF-8') > 200) {
            admin_flash_set('SMTP 用户名或密码过长。', 'err');
            redirect('settings.php');
        }
        if (preg_match('/[\r\n]/', $smtpUser . $smtpPass . $smtpFrom . $smtpFromName)) {
            admin_flash_set('SMTP 用户名、密码、发件人里不能包含换行符。', 'err');
            redirect('settings.php');
        }
        if ($smtpUser !== '' && $smtpPass === '') {
            admin_flash_set('填写了 SMTP 用户名，密码不能为空。', 'err');
            redirect('settings.php');
        }
    }

    setting_set('site_name', $siteName);
    setting_set('site_tagline', $tagline);
    setting_set('site_base_url', $baseUrl);
    setting_set('register_open', $register);
    setting_set('page_size', (string)max(1, min(100, $pageSize)));
    setting_set('trash_days', (string)max(1, min(365, $trashDays)));
    setting_set('file_max_mb', (string)max(1, min(200, $fileMb)));
    setting_set('file_quota_mb', (string)max(0, min(102400, $fileQuotaMb)));
    setting_set('image_max_mb', (string)max(1, min(50, $imageMb)));
    setting_set('share_default_days', (string)$shareDays);
    setting_set('notify_webhook_url', $webhookUrl);
    setting_set('notify_webhook_secret', $webhookSecret);
    setting_set('notify_webhook_channel', $webhookChannel);
    setting_set('notify_email_to', $emailTo);
    setting_set('notify_smtp_host', $smtpHost);
    setting_set('notify_smtp_port', (string)$smtpPort);
    setting_set('notify_smtp_secure', $smtpSecure);
    setting_set('notify_smtp_user', $smtpUser);
    setting_set('notify_smtp_pass', $smtpPass);
    setting_set('notify_smtp_from', $smtpFrom);
    setting_set('notify_smtp_from_name', $smtpFromName);

    admin_log('修改站点设置', 'settings', null, $siteName . ' / 注册' . ($register === '1' ? '开放' : '关闭'));
    admin_flash_set('设置已保存，前台与后台都立即生效。');
    redirect('settings.php');
}

$s = settings_all();
$dbName = DB_NAME;
$uploadsBytes = 0;
// 上传体积优先用数据库统计：文件库 files.size + 图片 media_images.bytes。
// 不再在设置页递归扫 uploads；目录里如果有手工放的散文件，不在这里逐盘统计。
try {
    $uploadsBytes = (int)db()->query('SELECT COALESCE(SUM(size), 0) FROM files')->fetchColumn();
    $uploadsBytes += (int)(media_totals()['bytes'] ?? 0);
} catch (Throwable $e) {
    error_log('settings uploads size failed: ' . $e->getMessage());
}
$diskFree = @disk_free_space(dirname(__DIR__));

admin_header('站点设置', 'settings', '系统');
?>

<div class="adm-settings-grid">
    <section class="adm-card">
        <div class="adm-card-head">
            <div><h2>前台运行参数</h2><p>保存后下一次请求立即生效；不需要重启 PHP</p></div>
        </div>
        <div class="adm-card-body">
            <form method="post" class="adm-form" style="max-width:none">
                <?= admin_csrf_input() ?>
                <div class="adm-form-row">
                    <div class="adm-field">
                        <label>站点名称</label>
                        <input name="site_name" value="<?= e($s['site_name']) ?>" maxlength="20" required>
                        <p class="hint">显示在登录页、顶栏、后台侧栏与页面标题。</p>
                    </div>
                    <div class="adm-field">
                        <label>站点副标题</label>
                        <input name="site_tagline" value="<?= e($s['site_tagline']) ?>" maxlength="60">
                        <p class="hint">登录页标题下面一行字。</p>
                    </div>
                </div>

                <div class="adm-form-row">
                    <div class="adm-field">
                        <label>对外访问地址（分享链接 / 二维码）</label>
                        <input name="site_base_url" value="<?= e((string)$s['site_base_url']) ?>" placeholder="http://192.168.1.10:8082" maxlength="120">
                        <p class="hint">留空就按当前浏览器地址拼。手机扫码必须填局域网 IP 或域名，例如 http://192.168.1.10:8082；不要带路径和末尾斜杠。</p>
                    </div>
                </div>

                <div class="adm-form-row">
                    <div class="adm-field">
                        <label>开放自助注册</label>
                        <select name="register_open">
                            <option value="1"<?= $s['register_open'] === '1' ? ' selected' : '' ?>>开放</option>
                            <option value="0"<?= $s['register_open'] !== '1' ? ' selected' : '' ?>>关闭（只能后台建号）</option>
                        </select>
                        <p class="hint">关闭后 register.php 直接显示「注册暂未开放」。</p>
                    </div>
                    <div class="adm-field">
                        <label>文档列表每页条数</label>
                        <input type="number" name="page_size" min="1" max="100" value="<?= (int)$s['page_size'] ?>">
                    </div>
                </div>

                <div class="adm-form-row">
                    <div class="adm-field">
                        <label>回收站保留天数</label>
                        <input type="number" name="trash_days" min="1" max="365" value="<?= (int)$s['trash_days'] ?>">
                        <p class="hint">超过天数的回收站文档在打开列表/回收站时自动彻底删除。</p>
                    </div>
                    <div class="adm-field">
                        <label>分享默认有效期</label>
                        <select name="share_default_days">
                            <?php foreach ([1 => '1 天', 7 => '7 天', 30 => '30 天', 90 => '90 天', 0 => '永久'] as $d => $label): ?>
                                <option value="<?= (int)$d ?>"<?= (int)$s['share_default_days'] === $d ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="hint">编辑器「分享」弹窗里默认选中的有效期。</p>
                    </div>
                </div>

                <div class="adm-form-row">
                    <div class="adm-field">
                        <label>文件库单份上限（MB）</label>
                        <input type="number" name="file_max_mb" min="1" max="200" value="<?= (int)$s['file_max_mb'] ?>">
                        <p class="hint">还要小于 PHP 的 upload_max_filesize（当前 <?= e(ini_get('upload_max_filesize')) ?>）。</p>
                    </div>
                    <div class="adm-field">
                        <label>每账号累计配额（MB）</label>
                        <input type="number" name="file_quota_mb" min="0" max="102400" value="<?= (int)$s['file_quota_mb'] ?>">
                        <p class="hint">按 files.size 累计；填 0 表示不限。删除文件后立即释放。</p>
                    </div>
                </div>

                <div class="adm-form-row">
                    <div class="adm-field">
                        <label>正文图片单张上限（MB）</label>
                        <input type="number" name="image_max_mb" min="1" max="50" value="<?= (int)$s['image_max_mb'] ?>">
                    </div>
                </div>

                <div class="adm-form-row">
                    <div class="adm-field">
                        <label>外部通知渠道</label>
                        <select name="notify_webhook_channel">
                            <?php foreach (['generic' => '通用 JSON', 'feishu' => '飞书群机器人', 'wecom' => '企业微信群机器人'] as $k => $label): ?>
                                <option value="<?= e($k) ?>"<?= (string)($s['notify_webhook_channel'] ?? 'generic') === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="hint">飞书/企微会自动转成对应机器人的 text / markdown 消息；通用模式保留原始 JSON。</p>
                    </div>
                    <div class="adm-field">
                        <label>外部通知 Webhook（可选）</label>
                        <input name="notify_webhook_url" value="<?= e((string)($s['notify_webhook_url'] ?? '')) ?>" placeholder="https://example.com/docedit-hook" maxlength="240">
                        <p class="hint">只接受公网 HTTPS；写进 webhook_jobs 队列，由 worker 异步发送，失效不会阻塞页面。留空关闭。</p>
                    </div>
                    <div class="adm-field">
                        <label>Webhook 签名密钥</label>
                        <input name="notify_webhook_secret" value="<?= e((string)($s['notify_webhook_secret'] ?? '')) ?>" maxlength="120">
                        <p class="hint">通用模式会带 X-DocEdit-Signature；飞书模式会按飞书规范生成 timestamp/sign。企业微信不需要签名。</p>
                    </div>
                </div>

                <div class="adm-form-row">
                    <div class="adm-field">
                        <label>邮件通知收件人（可选）</label>
                        <input name="notify_email_to" value="<?= e((string)($s['notify_email_to'] ?? '')) ?>" placeholder="admin@example.com, ops@example.com" maxlength="300">
                        <p class="hint">多个地址用逗号分隔，最多 10 个；与 Webhook 可同时开启。留空关闭邮件通知。</p>
                    </div>
                    <div class="adm-field">
                        <label>SMTP 服务器</label>
                        <input name="notify_smtp_host" value="<?= e((string)($s['notify_smtp_host'] ?? '')) ?>" placeholder="smtp.example.com" maxlength="120">
                        <p class="hint">只允许管理员配置；不要填协议前缀，SSL 由下面的加密方式选择。</p>
                    </div>
                    <div class="adm-field">
                        <label>SMTP 端口</label>
                        <input type="number" name="notify_smtp_port" min="1" max="65535" value="<?= (int)($s['notify_smtp_port'] ?? 587) ?>">
                    </div>
                    <div class="adm-field">
                        <label>加密方式</label>
                        <select name="notify_smtp_secure">
                            <?php foreach (['tls' => 'STARTTLS（常用 587）', 'ssl' => 'SSL / SMTPS（常用 465）', 'none' => '不加密（仅内网测试）'] as $k => $label): ?>
                                <option value="<?= e($k) ?>"<?= (string)($s['notify_smtp_secure'] ?? 'tls') === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="adm-form-row">
                    <div class="adm-field">
                        <label>SMTP 用户名（可选）</label>
                        <input name="notify_smtp_user" value="<?= e((string)($s['notify_smtp_user'] ?? '')) ?>" autocomplete="off" maxlength="120">
                    </div>
                    <div class="adm-field">
                        <label>SMTP 密码</label>
                        <input type="password" name="notify_smtp_pass" value="<?= e((string)($s['notify_smtp_pass'] ?? '')) ?>" autocomplete="off" maxlength="200">
                        <p class="hint">明文存在 settings 表；请限制数据库权限。留空表示 SMTP 不需要认证。</p>
                    </div>
                    <div class="adm-field">
                        <label>发件人邮箱</label>
                        <input name="notify_smtp_from" value="<?= e((string)($s['notify_smtp_from'] ?? '')) ?>" placeholder="docedit@example.com" maxlength="160">
                    </div>
                    <div class="adm-field">
                        <label>发件人显示名（可选）</label>
                        <input name="notify_smtp_from_name" value="<?= e((string)($s['notify_smtp_from_name'] ?? '')) ?>" placeholder="文稿" maxlength="60">
                    </div>
                </div>

                <div class="adm-form-actions">
                    <button class="adm-btn adm-btn-primary" type="submit">保存设置</button>
                    <a class="adm-btn" href="../index.php" target="_blank" rel="noopener">打开前台看效果</a>
                </div>
            </form>
        </div>
    </section>

    <div style="display:grid;gap:18px;align-content:start">
        <section class="adm-card">
            <div class="adm-card-head"><div><h2>运行环境</h2><p>只读信息</p></div></div>
            <div class="adm-card-body">
                <dl class="adm-kv">
                    <dt>PHP</dt><dd><?= e(PHP_VERSION) ?>（<?= e(PHP_SAPI) ?>）</dd>
                    <dt>数据库</dt><dd><?= e($dbName) ?> @ <?= e(DB_HOST . ':' . DB_PORT) ?></dd>
                    <dt>上传上限</dt><dd>文件 <?= e(ini_get('upload_max_filesize')) ?> · POST <?= e(ini_get('post_max_size')) ?></dd>
                    <dt>uploads 体积</dt><dd><?= e(human_size($uploadsBytes)) ?></dd>
                    <dt>磁盘剩余</dt><dd><?= $diskFree !== false ? e(human_size((int)$diskFree)) : '未知' ?></dd>
                    <dt>资源版本</dt><dd><?= e(ASSET_VERSION) ?></dd>
                </dl>
            </div>
        </section>

        <section class="adm-card">
            <div class="adm-card-head"><div><h2>说明</h2><p>改设置前值得知道的边界</p></div></div>
            <div class="adm-card-body" style="font-size:12.5px;line-height:1.9;color:var(--muted)">
                <p>· 站点名称与副标题实时读库，前台所有页面共用。</p>
                <p>· 上传上限受 PHP 配置硬顶，这里调大也不能超过 <code>upload_max_filesize</code>。</p>
                <p>· 回收站天数只影响之后的自动清理，不会立刻删旧数据。</p>
                <p>· 分享默认有效期只改新建链接的默认选中项，已有链接不受影响。</p>
            </div>
        </section>
    </div>
</div>

<?php admin_footer(); ?>
