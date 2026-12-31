<?php
/**
 * 文档管理：全站文档检索、打开编辑器、预览、导出、移入回收站、还原、彻底删除。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';
require_once __DIR__ . '/../lib/trash.php';
require_once __DIR__ . '/../lib/review.php';

$user = require_admin();
$pdo  = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_ok();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);

    if ($action === 'create') {
        $title = trim((string)($_POST['title'] ?? ''));
        $title = $title === '' ? '未命名文档' : mb_substr($title, 0, TITLE_MAX, 'UTF-8');
        $ins = $pdo->prepare('INSERT INTO documents (user_id, title, content, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())');
        $ins->execute([(int)$user['id'], $title, '']);
        $newId = (int)$pdo->lastInsertId();
        admin_log('新建文档', 'document', $newId, $title);
        redirect('../editor.php?id=' . $newId);
    }

    $st = $pdo->prepare('SELECT id, title, user_id, deleted_at FROM documents WHERE id = ?');
    $st->execute([$id]);
    $doc = $st->fetch();
    if (!$doc) {
        admin_flash_set('文档不存在。', 'err');
        redirect('docs.php');
    }

    if ($action === 'trash') {
        trash_soft_delete_any($id);
        admin_log('移入回收站', 'document', $id, $doc['title']);
        admin_flash_set('《' . $doc['title'] . '》已移入回收站，分享链接已吊销。');
    } elseif ($action === 'restore') {
        trash_restore_any($id);
        admin_log('还原文档', 'document', $id, $doc['title']);
        admin_flash_set('《' . $doc['title'] . '》已还原。');
    } elseif ($action === 'purge') {
        trash_purge_any($id);
        admin_log('彻底删除文档', 'document', $id, $doc['title']);
        admin_flash_set('《' . $doc['title'] . '》已彻底删除。');
    }
    $back = (string)($_POST['back'] ?? '');
    if ($back === '' || !preg_match('/^docs\.php(\?[^\s]*)?$/', $back)) {
        $back = 'docs.php';
    }
    redirect($back);
}

$q      = trim((string)($_GET['q'] ?? ''));
$status = (string)($_GET['status'] ?? 'normal');
$owner  = (int)($_GET['owner'] ?? 0);
$page   = max(1, (int)($_GET['p'] ?? 1));
$per    = 30;
$offset = ($page - 1) * $per;

$where = ['1=1'];
$params = [];
if ($status === 'trash') {
    $where[] = 'd.deleted_at IS NOT NULL';
} elseif ($status === 'all') {
    // 全部
} else {
    $where[] = 'd.deleted_at IS NULL';
}
if ($q !== '') {
    $where[] = '(d.title LIKE ? OR d.content LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $params[] = $like;
    $params[] = $like;
}
if ($owner > 0) {
    $where[] = 'd.user_id = ?';
    $params[] = $owner;
}
$whereSql = implode(' AND ', $where);

$countSt = $pdo->prepare('SELECT COUNT(*) FROM documents d WHERE ' . $whereSql);
$countSt->execute($params);
$total = (int)$countSt->fetchColumn();
$pages = max(1, (int)ceil($total / $per));

$listSt = $pdo->prepare(
    'SELECT d.id, d.title, d.user_id, d.doc_format, d.kind, d.primary_file_id, d.source_file_id, d.review_status, d.created_at, d.updated_at, d.deleted_at,
            u.username,
            (SELECT COUNT(*) FROM share_links s WHERE s.doc_id = d.id AND s.revoked_at IS NULL) AS share_count
     FROM documents d JOIN users u ON u.id = d.user_id
     WHERE ' . $whereSql . '
     ORDER BY d.updated_at DESC, d.id DESC
     LIMIT ' . $per . ' OFFSET ' . $offset
);
$listSt->execute($params);
$docs = $listSt->fetchAll();

$owners = $pdo->query('SELECT id, username FROM users ORDER BY username')->fetchAll();

admin_header('文档管理', 'docs', '内容');
?>

<div class="adm-toolbar">
    <form class="adm-search" method="get" action="docs.php">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="搜索标题或正文…">
        <button class="adm-btn adm-btn-sm" type="submit">搜索</button>
    </form>
    <form method="get" action="docs.php" style="display:flex;gap:8px;align-items:center">
        <input type="hidden" name="q" value="<?= e($q) ?>">
        <select class="adm-select" name="status" onchange="this.form.submit()">
            <option value="normal"<?= $status === 'normal' ? ' selected' : '' ?>>正常文档</option>
            <option value="trash"<?= $status === 'trash' ? ' selected' : '' ?>>回收站</option>
            <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>全部</option>
        </select>
        <select class="adm-select" name="owner" onchange="this.form.submit()">
            <option value="0">全部作者</option>
            <?php foreach ($owners as $o): ?>
                <option value="<?= (int)$o['id'] ?>"<?= $owner === (int)$o['id'] ? ' selected' : '' ?>><?= e($o['username']) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
    <span class="adm-badge is-info">共 <?= (int)$total ?> 篇</span>
    <div style="flex:1"></div>
    <form method="post" style="margin:0;display:flex;gap:8px">
        <?= admin_csrf_input() ?>
        <input type="hidden" name="action" value="create">
        <input class="adm-select" name="title" placeholder="新文档标题（可留空）" style="width:190px">
        <button class="adm-btn adm-btn-primary" type="submit">＋ 新建并编辑</button>
    </form>
</div>

<section class="adm-card">
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead>
            <tr><th>文档</th><th>作者</th><th class="col-sm-hide">格式</th><th class="col-sm-hide">分享</th><th>更新时间</th><th class="col-sm-hide">状态</th><th style="text-align:right">操作</th></tr>
            </thead>
            <tbody>
            <?php foreach ($docs as $d): ?>
                <?php $isTrash = !empty($d['deleted_at']); ?>
                <tr>
                    <td class="title-cell">
                        <strong><?= e($d['title'] ?: '未命名文档') ?></strong>
                        <small>#<?= (int)$d['id'] ?><?= $d['source_file_id'] ? ' · 来源文件 #' . (int)$d['source_file_id'] : '' ?><?= ($d['kind'] ?? 'note') === 'file' ? ' · 文件对象' : '' ?> · 审阅：<?= e(doc_review_status_label($d['review_status'] ?? 'draft')) ?></small>
                    </td>
                    <td><?= e($d['username']) ?></td>
                    <td class="col-sm-hide"><?= admin_badge($d['doc_format'] === 'json' ? 'JSON' : 'HTML', 'info') ?></td>
                    <td class="num col-sm-hide"><?= (int)$d['share_count'] ?></td>
                    <td class="muted"><?= e(human_time($d['updated_at'])) ?></td>
                    <td class="col-sm-hide"><?= $isTrash ? admin_badge('回收站', 'warn') : admin_badge('正常', 'ok') ?></td>
                    <td>
                        <div class="actions">
                            <a class="adm-btn adm-btn-sm" href="doc.php?id=<?= (int)$d['id'] ?>">查看</a>
                            <?php if (!$isTrash): ?>
                                <?php if (($d['kind'] ?? 'note') === 'file' && (int)($d['primary_file_id'] ?? 0) > 0): ?>
                                    <a class="adm-btn adm-btn-sm" href="../file.php?id=<?= (int)$d['primary_file_id'] ?>">打开文件</a>
                                <?php else: ?>
                                    <a class="adm-btn adm-btn-sm" href="../editor.php?id=<?= (int)$d['id'] ?>">编辑</a>
                                <?php endif; ?>
                                <a class="adm-btn adm-btn-sm" href="../export_docx.php?id=<?= (int)$d['id'] ?>&tpl=<?= $d['source_file_id'] ? 1 : 0 ?>">导出</a>
                                <a class="adm-btn adm-btn-sm" href="shares.php?doc=<?= (int)$d['id'] ?>">分享</a>
                                <form method="post" style="margin:0" onsubmit="return confirm('把《<?= e(addslashes($d['title'])) ?>》移入回收站？');"><?= admin_csrf_input() ?>
                                    <input type="hidden" name="action" value="trash">
                                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                    <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">移入回收站</button>
                                </form>
                            <?php else: ?>
                                <form method="post" style="margin:0"><?= admin_csrf_input() ?>
                                    <input type="hidden" name="action" value="restore">
                                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                    <input type="hidden" name="back" value="docs.php?status=trash">
                                    <button class="adm-btn adm-btn-sm" type="submit">还原</button>
                                </form>
                                <form method="post" style="margin:0" onsubmit="return confirm('彻底删除《<?= e(addslashes($d['title'])) ?>》？不可恢复。');"><?= admin_csrf_input() ?>
                                    <input type="hidden" name="action" value="purge">
                                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                    <input type="hidden" name="back" value="docs.php?status=trash">
                                    <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">彻底删除</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$docs): ?><tr><td colspan="7" class="adm-empty"><span class="mark">▤</span>没有匹配的文档</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pages > 1): ?>
        <div class="adm-pager">
            <span>第 <?= (int)$page ?> / <?= (int)$pages ?> 页</span>
            <?php if ($page > 1): ?><a class="adm-btn adm-btn-sm" href="<?= e('docs.php?' . http_build_query(['q' => $q, 'status' => $status, 'owner' => $owner ?: null, 'p' => $page - 1])) ?>">上一页</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="adm-btn adm-btn-sm" href="<?= e('docs.php?' . http_build_query(['q' => $q, 'status' => $status, 'owner' => $owner ?: null, 'p' => $page + 1])) ?>">下一页</a><?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
