<?php
/**
 * 分享访问日志：按链接 / 文档查看每次打开的时间、IP、UA 和来源页。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';
require_once __DIR__ . '/../lib/share.php';

require_admin();
$pdo = db();

$linkId = (int)($_GET['link'] ?? 0);
$docId  = (int)($_GET['doc'] ?? 0);
$page   = max(1, (int)($_GET['p'] ?? 1));
$per    = 50;
$offset = ($page - 1) * $per;

$where = ['1=1'];
$params = [];
if ($linkId > 0) {
    $where[] = 'v.link_id = ?';
    $params[] = $linkId;
}
if ($docId > 0) {
    $where[] = 'v.doc_id = ?';
    $params[] = $docId;
}
$whereSql = implode(' AND ', $where);

$countSt = $pdo->prepare('SELECT COUNT(*) FROM share_views v WHERE ' . $whereSql);
$countSt->execute($params);
$total = (int)$countSt->fetchColumn();
$pages = max(1, (int)ceil($total / $per));

$st = $pdo->prepare(
    'SELECT v.id, v.link_id, v.doc_id, v.ip, v.user_agent, v.referer, v.created_at,
            d.title, d.deleted_at, u.username, s.label, s.token
     FROM share_views v
     JOIN share_links s ON s.id = v.link_id
     JOIN documents d ON d.id = v.doc_id
     JOIN users u ON u.id = d.user_id
     WHERE ' . $whereSql . '
     ORDER BY v.id DESC LIMIT ' . $per . ' OFFSET ' . $offset
);
$st->execute($params);
$views = $st->fetchAll();

$linkInfo = null;
if ($linkId > 0) {
    $ls = $pdo->prepare('SELECT s.id, s.label, s.token, d.title FROM share_links s JOIN documents d ON d.id = s.doc_id WHERE s.id = ?');
    $ls->execute([$linkId]);
    $linkInfo = $ls->fetch() ?: null;
}

$uniqueIps = 0;
if ($total > 0) {
    $ui = $pdo->prepare('SELECT COUNT(DISTINCT ip) FROM share_views v WHERE ' . $whereSql);
    $ui->execute($params);
    $uniqueIps = (int)$ui->fetchColumn();
}

admin_header('访问日志', 'shares', $linkInfo ? '分享 #' . $linkId : ($docId > 0 ? '文档 #' . $docId : '全站'));
?>
<div class="adm-toolbar">
    <a class="adm-btn adm-btn-sm" href="shares.php<?= $docId > 0 ? '?doc=' . (int)$docId : '' ?>">← 返回分享链接</a>
    <?php if ($linkInfo): ?>
        <span class="adm-badge is-info"><?= e($linkInfo['title']) ?> · <?= e($linkInfo['label'] ?: '无备注') ?> · <?= e(substr((string)$linkInfo['token'], 0, 10)) ?>…</span>
    <?php endif; ?>
    <span class="adm-badge is-info"><?= (int)$total ?> 次访问 · <?= (int)$uniqueIps ?> 个 IP</span>
</div>

<section class="adm-card">
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead><tr><th>时间</th><th>文档 / 链接</th><th>IP</th><th>设备 / 浏览器</th><th>来源页</th></tr></thead>
            <tbody>
            <?php foreach ($views as $v): ?>
                <tr>
                    <td class="muted date-nowrap"><?= e(full_time($v['created_at'])) ?></td>
                    <td class="title-cell">
                        <strong><?= e($v['title'] ?: '未命名文档') ?><?= !empty($v['deleted_at']) ? '（回收站）' : '' ?></strong>
                        <small>#<?= (int)$v['doc_id'] ?> · <?= e($v['label'] ?: '无备注') ?> · <?= e($v['username']) ?> · <?= e(substr((string)$v['token'], 0, 8)) ?>…</small>
                    </td>
                    <td><?= e($v['ip'] ?: '—') ?></td>
                    <td class="muted" title="<?= e($v['user_agent'] ?: '') ?>"><?= e(mb_substr((string)($v['user_agent'] ?: '—'), 0, 80, 'UTF-8')) ?></td>
                    <td class="muted" title="<?= e($v['referer'] ?: '') ?>"><?= e(mb_substr((string)($v['referer'] ?: '—'), 0, 60, 'UTF-8')) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$views): ?><tr><td colspan="5" class="adm-empty"><span class="mark">看</span>还没有访问记录</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pages > 1): ?>
        <div class="adm-pager">
            <span>第 <?= (int)$page ?> / <?= (int)$pages ?> 页</span>
            <?php if ($page > 1): ?><a class="adm-btn adm-btn-sm" href="share_views.php?<?= e(http_build_query(['link' => $linkId ?: null, 'doc' => $docId ?: null, 'p' => $page - 1])) ?>">上一页</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="adm-btn adm-btn-sm" href="share_views.php?<?= e(http_build_query(['link' => $linkId ?: null, 'doc' => $docId ?: null, 'p' => $page + 1])) ?>">下一页</a><?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
