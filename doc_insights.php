<?php
/** 阅读回执 / 分享访问分析：只有文档所有者或管理员能看。 */
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/views.php';

$user = require_login();
$id = (int)($_GET['id'] ?? 0);
$doc = doc_get_for_user($id, $user);
if (!$doc) {
    http_response_code(404);
    exit('文档不存在或你没有访问权限。');
}
if (!doc_can_manage((string)$doc['role'])) {
    http_response_code(403);
    exit('只有文档所有者可以查看阅读回执。');
}

$days = max(1, min(365, (int)($_GET['days'] ?? 30)));
$internalViews = doc_view_count($id, $days);
$uniqueUsers = doc_view_unique_users($id, $days);
$shareStats = doc_share_view_stats($id, $days);
$recent = doc_view_recent($id, 40);
$stmt = db()->prepare(
    'SELECT l.id, l.token,
            (l.revoked_at IS NULL AND (l.expires_at IS NULL OR l.expires_at > NOW())) AS is_active,
            l.expires_at,
            COUNT(v.id) AS views, COUNT(DISTINCT v.ip) AS ips,
            MAX(v.created_at) AS last_view
     FROM share_links l LEFT JOIN share_views v ON v.link_id = l.id
     WHERE l.doc_id = ? GROUP BY l.id ORDER BY l.id DESC'
);
$stmt->execute([$id]);
$links = $stmt->fetchAll();
$csrf = csrf_token();
$initial = mb_substr((string)$user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(site_name()) ?> · 阅读回执</title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>
<main class="page">
    <div class="page-head">
        <div>
            <a class="back-link" href="editor.php?id=<?= (int)$id ?>">← 返回文档</a>
            <h1 class="page-title">阅读回执 · <?= e($doc['title']) ?></h1>
            <p class="page-sub">统计最近 <?= (int)$days ?> 天；编辑器打开按「同一账号 30 分钟内只记一次」去重，公开分享按访问链接记录。</p>
        </div>
        <form method="get" class="inline-form">
            <input type="hidden" name="id" value="<?= (int)$id ?>">
            <select name="days" onchange="this.form.submit()">
                <?php foreach ([7 => '近 7 天', 30 => '近 30 天', 90 => '近 90 天'] as $k => $label): ?>
                    <option value="<?= $k ?>"<?= $days === $k ? ' selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <div class="stat-grid">
        <div class="stat-card"><span class="stat-num"><?= (int)$internalViews ?></span><span class="stat-label">站内阅读次数</span></div>
        <div class="stat-card"><span class="stat-num"><?= (int)$uniqueUsers ?></span><span class="stat-label">站内阅读人数</span></div>
        <div class="stat-card"><span class="stat-num"><?= (int)$shareStats['views'] ?></span><span class="stat-label">公开分享访问</span></div>
        <div class="stat-card"><span class="stat-num"><?= (int)$shareStats['unique_ips'] ?></span><span class="stat-label">公开分享独立 IP</span></div>
    </div>

    <section class="panel">
        <div class="panel-head"><h2>最近站内阅读</h2><span class="hint">只显示已登录账号；同一账号 30 分钟内不重复记。</span></div>
        <?php if (!$recent): ?>
            <div class="empty compact"><p>还没有站内阅读记录。同事打开编辑器后会出现在这里。</p></div>
        <?php else: ?>
            <div class="table-wrap"><table class="data-table">
                <thead><tr><th>账号</th><th>时间</th><th>IP</th><th>浏览器</th></tr></thead>
                <tbody>
                <?php foreach ($recent as $r): ?>
                    <tr>
                        <td><?= e((string)($r['username'] ?? '（已删除账号）')) ?></td>
                        <td><?= e(full_time((string)$r['created_at'])) ?></td>
                        <td class="mono"><?= e((string)($r['ip'] ?? '')) ?></td>
                        <td class="muted ellipsis" title="<?= e((string)($r['user_agent'] ?? '')) ?>"><?= e(mb_substr((string)($r['user_agent'] ?? ''), 0, 80, 'UTF-8')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <div class="panel-head"><h2>分享链接访问</h2><?php if (is_admin($user)): ?><a class="btn btn-ghost btn-sm" href="admin/shares.php">后台分享管理</a><?php endif; ?></div>
        <?php if (!$links): ?>
            <div class="empty compact"><p>还没有创建分享链接。</p></div>
        <?php else: ?>
            <div class="table-wrap"><table class="data-table">
                <thead><tr><th>链接</th><th>状态</th><th>访问次数</th><th>独立 IP</th><th>最近访问</th><th>到期</th></tr></thead>
                <tbody>
                <?php foreach ($links as $l): ?>
                    <tr>
                        <td><a href="public.php?t=<?= e((string)$l['token']) ?>" target="_blank" rel="noopener"><?= e(substr((string)$l['token'], 0, 10)) ?>…</a></td>
                        <td><?= !empty($l['is_active']) ? '<span class="badge ok">有效</span>' : '<span class="badge">停用</span>' ?></td>
                        <td><?= (int)$l['views'] ?></td>
                        <td><?= (int)$l['ips'] ?></td>
                        <td><?= $l['last_view'] ? e(full_time((string)$l['last_view'])) : '—' ?></td>
                        <td><?= $l['expires_at'] ? e(full_time((string)$l['expires_at'])) : '永久' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
