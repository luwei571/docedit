<?php
/** 后台系统状态：只读检查，不执行任何修改。 */
require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/settings.php';
require_once __DIR__ . '/../lib/pdf.php';
require_once __DIR__ . '/../lib/files.php';
require_once __DIR__ . '/../lib/smtp.php';

$user = require_admin();
$pdo = db();

$checks = [];
$checks[] = ['项目' => 'PHP 版本', '值' => PHP_VERSION . ' / ' . PHP_SAPI, '状态' => version_compare(PHP_VERSION, '8.0.0', '>=') ? '正常' : '偏低'];
$checks[] = ['项目' => 'PDO MySQL', '值' => extension_loaded('pdo_mysql') ? '已启用' : '未启用', '状态' => extension_loaded('pdo_mysql') ? '正常' : '异常'];
foreach (['zip', 'curl', 'mbstring', 'gd', 'openssl'] as $ext) {
    $checks[] = ['项目' => '扩展 ' . $ext, '值' => extension_loaded($ext) ? '已启用' : '未启用', '状态' => extension_loaded($ext) ? '正常' : '异常'];
}
$checks[] = ['项目' => 'opcache', '值' => function_exists('opcache_get_status') ? '可用' : '未安装', '状态' => function_exists('opcache_get_status') ? '正常' : '可选'];
$checks[] = ['项目' => '数据目录可写', '值' => is_writable(DATA_DIR) ? DATA_DIR : '不可写', '状态' => is_writable(DATA_DIR) ? '正常' : '异常'];
$checks[] = ['项目' => '上传目录可写', '值' => is_dir(UPLOAD_DIR) ? (is_writable(UPLOAD_DIR) ? '可写' : '不可写') : '不存在', '状态' => is_dir(UPLOAD_DIR) && is_writable(UPLOAD_DIR) ? '正常' : '异常'];
$checks[] = ['项目' => '临时目录', '值' => is_dir(DATA_DIR . '/tmp') ? (is_writable(DATA_DIR . '/tmp') ? '可写' : '不可写') : '不存在', '状态' => is_dir(DATA_DIR . '/tmp') && is_writable(DATA_DIR . '/tmp') ? '正常' : '异常'];
$checks[] = ['项目' => 'PDF 引擎', '值' => PDF_ENGINE, '状态' => PDF_ENGINE === 'mpdf' ? '服务端' : '浏览器打印'];
$checks[] = ['项目' => '注册开关', '值' => setting('register_open', '0') === '1' ? '开放' : '关闭', '状态' => setting('register_open', '0') === '1' ? '注意' : '正常'];
$checks[] = ['项目' => '对外地址', '值' => setting('site_base_url', '') ?: '未配置（自动按 Host）', '状态' => '提示'];
$checks[] = ['项目' => '外部 Webhook', '值' => setting('notify_webhook_url', '') ?: '未配置', '状态' => '提示'];
$checks[] = ['项目' => '邮件通知', '值' => smtp_configured() ? ('已配置 · ' . count(smtp_recipients(setting('notify_email_to', ''))) . ' 个收件人') : '未配置', '状态' => smtp_configured() ? '正常' : '提示'];

$mysqlVersion = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
$schemaVersion = (string)$pdo->query("SELECT svalue FROM schema_meta WHERE skey = 'version'")->fetchColumn();
$tableCount = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
$dbBytes = (int)$pdo->query(
    'SELECT COALESCE(SUM(data_length + index_length),0) FROM information_schema.tables WHERE table_schema = DATABASE()'
)->fetchColumn();
$diskFree = @disk_free_space(DATA_DIR);
$diskTotal = @disk_total_space(DATA_DIR);
$queue = [
    'pdf_queued' => (int)$pdo->query("SELECT COUNT(*) FROM doc_jobs WHERE status = 'queued'")->fetchColumn(),
    'pdf_running' => (int)$pdo->query("SELECT COUNT(*) FROM doc_jobs WHERE status = 'running'")->fetchColumn(),
    'pdf_failed' => (int)$pdo->query("SELECT COUNT(*) FROM doc_jobs WHERE status = 'failed'")->fetchColumn(),
    'webhook_queued' => (int)$pdo->query("SELECT COUNT(*) FROM webhook_jobs WHERE status = 'queued'")->fetchColumn(),
    'webhook_failed' => (int)$pdo->query("SELECT COUNT(*) FROM webhook_jobs WHERE status = 'failed'")->fetchColumn(),
];
$workerLog = '';
$logPath = DATA_DIR . '/tmp/worker.log';
if (is_file($logPath)) {
    $lines = array_slice(file($logPath, FILE_IGNORE_NEW_LINES) ?: [], -8);
    $workerLog = implode("\n", $lines);
}
$backupRoot = getenv('DOCEDIT_BACKUP_DIR') ?: (dirname(__DIR__, 2) . '/docedit-backups');
$backups = [];
if (is_dir($backupRoot)) {
    foreach (glob($backupRoot . '/auto-*', GLOB_ONLYDIR) ?: [] as $dir) {
        $backups[] = ['name' => basename($dir), 'time' => date('Y-m-d H:i:s', filemtime($dir)), 'bytes' => 0];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) $backups[count($backups) - 1]['bytes'] += $f->getSize();
        }
    }
}
usort($backups, static fn($a, $b) => strcmp($b['name'], $a['name']));
$backups = array_slice($backups, 0, 8);

admin_header('系统状态', 'status', '只读');
?>
<section class="adm-stats">
    <article class="adm-stat"><div class="adm-stat-label">MySQL</div><div class="adm-stat-value"><?= e($mysqlVersion) ?></div><div class="adm-stat-foot">库 <?= e(DB_NAME) ?> · <?= (int)$tableCount ?> 张表 · <?= e(human_size($dbBytes)) ?></div></article>
    <article class="adm-stat"><div class="adm-stat-label">Schema 版本</div><div class="adm-stat-value"><?= e($schemaVersion ?: '未记录') ?></div><div class="adm-stat-foot">代码常量 <?= e((string)DOCEDIT_SCHEMA_VERSION) ?></div></article>
    <article class="adm-stat"><div class="adm-stat-label">数据盘</div><div class="adm-stat-value"><?= $diskFree !== false ? e(human_size((int)$diskFree)) : '未知' ?></div><div class="adm-stat-foot">可用<?= $diskTotal !== false ? ' / 共 ' . e(human_size((int)$diskTotal)) : '' ?></div></article>
    <article class="adm-stat"><div class="adm-stat-label">队列</div><div class="adm-stat-value"><?= (int)($queue['pdf_queued'] + $queue['webhook_queued']) ?></div><div class="adm-stat-foot">PDF 失败 <?= (int)$queue['pdf_failed'] ?> · Webhook/邮件失败 <?= (int)$queue['webhook_failed'] ?></div></article>
</section>

<section class="panel">
    <div class="panel-head"><h2>环境检查</h2><span class="hint">异常项需要处理后重启 PHP 生效。</span></div>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>项目</th><th>值</th><th>状态</th></tr></thead><tbody>
    <?php foreach ($checks as $c): ?>
        <tr><td><?= e($c['项目']) ?></td><td class="mono"><?= e((string)$c['值']) ?></td><td><?= $c['状态'] === '正常' ? '<span class="badge ok">正常</span>' : '<span class="badge">' . e($c['状态']) . '</span>' ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>

<section class="panel">
    <div class="panel-head"><h2>队列与 worker</h2><span class="hint">worker 由系统计划任务或手动启动；失败任务需看日志。</span></div>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>队列</th><th>排队</th><th>运行中</th><th>失败</th></tr></thead><tbody>
        <tr><td>PDF / 交付包</td><td><?= (int)$queue['pdf_queued'] ?></td><td><?= (int)$queue['pdf_running'] ?></td><td><?= (int)$queue['pdf_failed'] ?></td></tr>
        <tr><td>外部通知 / 邮件</td><td><?= (int)$queue['webhook_queued'] ?></td><td>—</td><td><?= (int)$queue['webhook_failed'] ?></td></tr>
    </tbody></table></div>
    <?php if ($workerLog !== ''): ?><pre class="status-log"><?= e($workerLog) ?></pre><?php endif; ?>
</section>

<section class="panel">
    <div class="panel-head"><h2>最近备份</h2><span class="hint">异地备份在 tools/backup.ps1 配置 DOCEDIT_BACKUP_REMOTE 后由 rclone 上传。</span></div>
    <?php if (!$backups): ?><div class="empty compact"><p>还没发现本机备份目录。</p></div><?php else: ?>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>备份</th><th>时间</th><th>大小</th></tr></thead><tbody>
        <?php foreach ($backups as $b): ?><tr><td class="mono"><?= e($b['name']) ?></td><td><?= e($b['time']) ?></td><td><?= e(human_size((int)$b['bytes'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>
<?php admin_footer(); ?>
