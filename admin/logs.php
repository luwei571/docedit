<?php
/**
 * 操作日志：后台所有写操作留痕，按时间倒序，可按动作 / 管理员 / 关键词筛。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';

$user = require_admin();
$pdo  = db();

$q     = trim((string)($_GET['q'] ?? ''));
$action = (string)($_GET['action'] ?? '');
$adminId = (int)($_GET['admin'] ?? 0);
$page  = max(1, (int)($_GET['p'] ?? 1));
$per   = 50;
$offset = ($page - 1) * $per;

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(l.detail LIKE ? OR l.action LIKE ? OR u.username LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    array_push($params, $like, $like, $like);
}
if ($action !== '') {
    $where[] = 'l.action = ?';
    $params[] = $action;
}
if ($adminId > 0) {
    $where[] = 'l.admin_id = ?';
    $params[] = $adminId;
}
$whereSql = implode(' AND ', $where);

$countSt = $pdo->prepare('SELECT COUNT(*) FROM admin_logs l LEFT JOIN users u ON u.id = l.admin_id WHERE ' . $whereSql);
$countSt->execute($params);
$total = (int)$countSt->fetchColumn();
$pages = max(1, (int)ceil($total / $per));

$listSt = $pdo->prepare(
    'SELECT l.id, l.action, l.target_type, l.target_id, l.detail, l.ip, l.created_at, u.username
     FROM admin_logs l LEFT JOIN users u ON u.id = l.admin_id
     WHERE ' . $whereSql . '
     ORDER BY l.id DESC LIMIT ' . $per . ' OFFSET ' . $offset
);
$listSt->execute($params);
$logs = $listSt->fetchAll();

$actions = $pdo->query('SELECT action, COUNT(*) AS n FROM admin_logs GROUP BY action ORDER BY n DESC')->fetchAll();
$admins = $pdo->query("SELECT DISTINCT u.id, u.username FROM admin_logs l JOIN users u ON u.id = l.admin_id ORDER BY u.username")->fetchAll();

admin_header('操作日志', 'logs', '审计');
?>

<div class="adm-toolbar">
    <form class="adm-search" method="get" action="logs.php">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="搜索动作 / 对象 / 管理员…">
        <button class="adm-btn adm-btn-sm" type="submit">搜索</button>
    </form>
    <form method="get" action="logs.php" style="display:flex;gap:8px">
        <input type="hidden" name="q" value="<?= e($q) ?>">
        <select class="adm-select" name="action" onchange="this.form.submit()">
            <option value="">全部动作</option>
            <?php foreach ($actions as $a): ?>
                <option value="<?= e($a['action']) ?>"<?= $action === $a['action'] ? ' selected' : '' ?>><?= e($a['action']) ?>（<?= (int)$a['n'] ?>）</option>
            <?php endforeach; ?>
        </select>
        <select class="adm-select" name="admin" onchange="this.form.submit()">
            <option value="0">全部管理员</option>
            <?php foreach ($admins as $a): ?>
                <option value="<?= (int)$a['id'] ?>"<?= $adminId === (int)$a['id'] ? ' selected' : '' ?>><?= e($a['username']) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
    <span class="adm-badge is-info"><?= (int)$total ?> 条记录</span>
</div>

<section class="adm-card">
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead><tr><th>时间</th><th>管理员</th><th>动作</th><th>对象</th><th>详情</th><th>IP</th></tr></thead>
            <tbody>
            <?php foreach ($logs as $l): ?>
                <tr>
                    <td class="muted" style="white-space:nowrap"><?= e(full_time($l['created_at'])) ?></td>
                    <td class="strong"><?= e($l['username'] ?: '系统 / 已删除账号') ?></td>
                    <td><?= admin_badge($l['action'], 'info') ?></td>
                    <td class="muted"><?= $l['target_type'] ? e($l['target_type']) . ' #' . (int)$l['target_id'] : '—' ?></td>
                    <td><?= e($l['detail'] ?: '—') ?></td>
                    <td class="muted"><?= e($l['ip'] ?: '—') ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$logs): ?><tr><td colspan="6" class="adm-empty"><span class="mark">记</span>还没有匹配的日志</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pages > 1): ?>
        <div class="adm-pager">
            <span>第 <?= (int)$page ?> / <?= (int)$pages ?> 页</span>
            <?php if ($page > 1): ?><a class="adm-btn adm-btn-sm" href="logs.php?<?= e(http_build_query(['q' => $q, 'action' => $action, 'admin' => $adminId ?: null, 'p' => $page - 1])) ?>">上一页</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="adm-btn adm-btn-sm" href="logs.php?<?= e(http_build_query(['q' => $q, 'action' => $action, 'admin' => $adminId ?: null, 'p' => $page + 1])) ?>">下一页</a><?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
