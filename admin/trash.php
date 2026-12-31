<?php
/**
 * 全站回收站：跨账号查看、还原、彻底删除，过期自动清理。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';
require_once __DIR__ . '/../lib/html.php';
require_once __DIR__ . '/../lib/trash.php';

$user = require_admin();
$pdo  = db();

$purged = trash_purge_expired_all();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_ok();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare('SELECT id, title FROM documents WHERE id = ? AND deleted_at IS NOT NULL');
    $st->execute([$id]);
    $doc = $st->fetch();
    if (!$doc) {
        admin_flash_set('这篇文档不在回收站。', 'err');
    } elseif ($action === 'restore') {
        trash_restore_any($id);
        admin_log('还原文档', 'document', $id, $doc['title']);
        admin_flash_set('《' . $doc['title'] . '》已还原。');
    } elseif ($action === 'purge') {
        trash_purge_any($id);
        admin_log('彻底删除文档', 'document', $id, $doc['title']);
        admin_flash_set('《' . $doc['title'] . '》已彻底删除。');
    }
    redirect('trash.php');
}

$q     = trim((string)($_GET['q'] ?? ''));
$page  = max(1, (int)($_GET['p'] ?? 1));
$per   = 30;
$offset = ($page - 1) * $per;

$where = ['d.deleted_at IS NOT NULL'];
$params = [];
if ($q !== '') {
    $where[] = '(d.title LIKE ? OR u.username LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $params[] = $like;
    $params[] = $like;
}
$whereSql = implode(' AND ', $where);

$countSt = $pdo->prepare('SELECT COUNT(*) FROM documents d JOIN users u ON u.id = d.user_id WHERE ' . $whereSql);
$countSt->execute($params);
$total = (int)$countSt->fetchColumn();
$pages = max(1, (int)ceil($total / $per));

$listSt = $pdo->prepare(
    'SELECT d.id, d.title, d.content, d.deleted_at, d.updated_at, u.username
     FROM documents d JOIN users u ON u.id = d.user_id
     WHERE ' . $whereSql . '
     ORDER BY d.deleted_at DESC, d.id DESC
     LIMIT ' . $per . ' OFFSET ' . $offset
);
$listSt->execute($params);
$docs = $listSt->fetchAll();

admin_header('回收站', 'trash', '全站');
?>

<?php if ($purged > 0): ?>
    <div class="adm-flash">已自动清理 <?= (int)$purged ?> 篇超过 <?= (int)trash_days() ?> 天的文档。</div>
<?php endif; ?>

<div class="adm-toolbar">
    <form class="adm-search" method="get" action="trash.php">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="搜索标题或作者…">
        <button class="adm-btn adm-btn-sm" type="submit">搜索</button>
    </form>
    <span class="adm-badge is-warn">共 <?= (int)$total ?> 篇 · 保留 <?= (int)trash_days() ?> 天</span>
</div>

<section class="adm-card">
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead><tr><th>文档</th><th>作者</th><th>摘要</th><th>删除时间</th><th>剩余</th><th style="text-align:right">操作</th></tr></thead>
            <tbody>
            <?php foreach ($docs as $d): ?>
                <?php $left = trash_days_left($d['deleted_at']); $ex = html_excerpt($d['content'], 60); ?>
                <tr>
                    <td class="title-cell"><strong><?= e($d['title'] ?: '未命名文档') ?></strong><small>#<?= (int)$d['id'] ?></small></td>
                    <td><?= e($d['username']) ?></td>
                    <td class="muted"><?= e($ex !== '' ? $ex : '空文档') ?></td>
                    <td class="muted"><?= e(human_time($d['deleted_at'])) ?></td>
                    <td><?= $left <= 0 ? admin_badge('今天清理', 'err') : admin_badge('剩 ' . $left . ' 天', 'warn') ?></td>
                    <td>
                        <div class="actions">
                            <a class="adm-btn adm-btn-sm" href="doc.php?id=<?= (int)$d['id'] ?>">查看</a>
                            <form method="post" style="margin:0"><?= admin_csrf_input() ?>
                                <input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                <button class="adm-btn adm-btn-sm" type="submit">还原</button>
                            </form>
                            <form method="post" style="margin:0" onsubmit="return confirm('彻底删除《<?= e(addslashes($d['title'])) ?>》？不可恢复。');"><?= admin_csrf_input() ?>
                                <input type="hidden" name="action" value="purge"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">彻底删除</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$docs): ?><tr><td colspan="6" class="adm-empty"><span class="mark">♻</span>回收站是空的</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pages > 1): ?>
        <div class="adm-pager">
            <span>第 <?= (int)$page ?> / <?= (int)$pages ?> 页</span>
            <?php if ($page > 1): ?><a class="adm-btn adm-btn-sm" href="trash.php?<?= e(http_build_query(['q' => $q, 'p' => $page - 1])) ?>">上一页</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="adm-btn adm-btn-sm" href="trash.php?<?= e(http_build_query(['q' => $q, 'p' => $page + 1])) ?>">下一页</a><?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
