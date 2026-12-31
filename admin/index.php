<?php
/**
 * 后台概览：全站数字、最近文档、最近用户、最近操作。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/trash.php';
require_once __DIR__ . '/../lib/media.php';
require_once __DIR__ . '/../lib/files.php';

$user = require_admin();

$purged = trash_purge_expired_all();

$pdo = db();
$stat = [
    'docs'   => (int)$pdo->query('SELECT COUNT(*) FROM documents WHERE deleted_at IS NULL')->fetchColumn(),
    'trash'  => (int)$pdo->query('SELECT COUNT(*) FROM documents WHERE deleted_at IS NOT NULL')->fetchColumn(),
    'users'  => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    'admins' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn(),
    'files'  => (int)$pdo->query('SELECT COUNT(*) FROM files')->fetchColumn(),
    'file_bytes' => (int)$pdo->query('SELECT COALESCE(SUM(size),0) FROM files')->fetchColumn(),
    'shares_active' => (int)$pdo->query('SELECT COUNT(*) FROM share_links WHERE revoked_at IS NULL')->fetchColumn(),
    'shares_all'    => (int)$pdo->query('SELECT COUNT(*) FROM share_links')->fetchColumn(),
];
$media = media_totals();

$recentDocs = $pdo->query(
    'SELECT d.id, d.title, d.doc_format, d.updated_at, d.deleted_at, u.username
     FROM documents d JOIN users u ON u.id = d.user_id
     WHERE d.deleted_at IS NULL
     ORDER BY d.updated_at DESC, d.id DESC LIMIT 8'
)->fetchAll();

$recentUsers = $pdo->query(
    'SELECT id, username, role, disabled_at, created_at, last_login_at
     FROM users ORDER BY id DESC LIMIT 6'
)->fetchAll();

$recentLogs = $pdo->query(
    'SELECT l.id, l.action, l.target_type, l.target_id, l.detail, l.created_at, u.username
     FROM admin_logs l LEFT JOIN users u ON u.id = l.admin_id
     ORDER BY l.id DESC LIMIT 8'
)->fetchAll();

admin_header('概览', 'index', '全站');
?>

<?php if ($purged > 0): ?>
    <div class="adm-flash">已自动清理 <?= (int)$purged ?> 篇超过 <?= (int)trash_days() ?> 天的回收站文档。</div>
<?php endif; ?>

<section class="adm-stats">
    <article class="adm-stat">
        <div class="adm-stat-label">文档（正常）</div>
        <div class="adm-stat-value"><?= (int)$stat['docs'] ?></div>
        <div class="adm-stat-foot">回收站还有 <?= (int)$stat['trash'] ?> 篇 · <a href="docs.php">管理文档</a></div>
    </article>
    <article class="adm-stat">
        <div class="adm-stat-label">注册用户</div>
        <div class="adm-stat-value"><?= (int)$stat['users'] ?></div>
        <div class="adm-stat-foot">其中管理员 <?= (int)$stat['admins'] ?> 人 · <a href="users.php">管理用户</a></div>
    </article>
    <article class="adm-stat">
        <div class="adm-stat-label">文件库原件</div>
        <div class="adm-stat-value"><?= (int)$stat['files'] ?></div>
        <div class="adm-stat-foot">共 <?= e(human_size((int)$stat['file_bytes'])) ?> · <a href="files.php">管理文件</a></div>
    </article>
    <article class="adm-stat">
        <div class="adm-stat-label">分享链接</div>
        <div class="adm-stat-value"><?= (int)$stat['shares_active'] ?></div>
        <div class="adm-stat-foot">累计 <?= (int)$stat['shares_all'] ?> 条 · <a href="shares.php">查看全部</a></div>
    </article>
    <article class="adm-stat">
        <div class="adm-stat-label">正文图片</div>
        <div class="adm-stat-value"><?= (int)$media['count'] ?></div>
        <div class="adm-stat-foot">占 <?= e(human_size((int)$media['bytes'])) ?> · <a href="media.php">媒体库</a></div>
    </article>
</section>

<div class="adm-dash-grid">
    <section class="adm-card">
        <div class="adm-card-head">
            <div>
                <h2>最近更新的文档</h2>
                <p>全站最近 8 篇，含其他账号的文档</p>
            </div>
            <a class="adm-btn adm-btn-sm" href="docs.php">全部文档</a>
        </div>
        <div class="adm-table-wrap">
            <table class="adm-table">
                <thead><tr><th>文档</th><th>作者</th><th>格式</th><th>更新时间</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($recentDocs as $d): ?>
                    <tr>
                        <td class="title-cell"><strong><?= e($d['title'] ?: '未命名文档') ?></strong><small>#<?= (int)$d['id'] ?></small></td>
                        <td><?= e($d['username']) ?></td>
                        <td><?= admin_badge($d['doc_format'] === 'json' ? 'JSON' : 'HTML', 'info') ?></td>
                        <td class="muted"><?= e(human_time($d['updated_at'])) ?></td>
                        <td><div class="actions"><a class="adm-btn adm-btn-sm" href="doc.php?id=<?= (int)$d['id'] ?>">查看</a></div></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$recentDocs): ?><tr><td colspan="5" class="adm-empty">还没有文档</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div style="display:grid; gap:18px; align-content:start">
        <section class="adm-card">
            <div class="adm-card-head">
                <div><h2>最近注册</h2><p>新账号与状态</p></div>
                <a class="adm-btn adm-btn-sm" href="users.php">用户管理</a>
            </div>
            <div class="adm-table-wrap">
                <table class="adm-table">
                    <tbody>
                    <?php foreach ($recentUsers as $u): ?>
                        <tr>
                            <td class="strong"><?= e($u['username']) ?></td>
                            <td><?= $u['role'] === 'admin' ? admin_badge('管理员', 'ok') : admin_badge('普通用户') ?></td>
                            <td class="muted"><?= e(human_time($u['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="adm-card">
            <div class="adm-card-head">
                <div><h2>最近操作</h2><p>后台动作留痕</p></div>
                <a class="adm-btn adm-btn-sm" href="logs.php">全部日志</a>
            </div>
            <div class="adm-table-wrap">
                <table class="adm-table">
                    <tbody>
                    <?php foreach ($recentLogs as $l): ?>
                        <tr>
                            <td class="strong"><?= e($l['username'] ?: '系统') ?></td>
                            <td><?= e($l['action']) ?><?= $l['target_type'] ? ' · ' . e($l['target_type']) . '#' . (int)$l['target_id'] : '' ?></td>
                            <td class="muted"><?= e(human_time($l['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$recentLogs): ?><tr><td colspan="3" class="adm-empty">还没有后台操作</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>

<?php admin_footer(); ?>
