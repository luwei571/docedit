<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/review.php';

$user = require_login();
$docId = (int)($_GET['doc'] ?? 0);
$versionId = (int)($_GET['version'] ?? 0);
$page = max(1, (int)($_GET['p'] ?? 1));
$per = 20;
$offset = ($page - 1) * $per;
$isAdmin = is_admin($user);

$doc = doc_get_for_user($docId, $user);
if (!$doc) {
    http_response_code(404);
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>文档不存在</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/style.css?v=<?= e(ASSET_VERSION) ?>"></head>
    <body><div class="auth-wrap"><div class="auth-card">
        <h1 class="auth-title">文档不存在</h1>
        <p class="auth-sub">它可能已被删除，或者当前账号没有查看权限。</p>
        <a class="btn btn-primary auth-submit" href="index.php">返回我的文档</a>
    </div></div></body></html>
    <?php
    exit;
}
$canEdit = doc_can_edit($doc['role']);
$canManage = doc_can_manage($doc['role']);
$locked = doc_review_is_approved($doc['review_status'] ?? '');
$canWrite = $canEdit && !$locked;
$ownerName = (string)($doc['owner_name'] ?? '');

$pdo = db();
$countSt = $pdo->prepare('SELECT COUNT(*) FROM doc_versions WHERE doc_id = ?');
$countSt->execute([$docId]);
$total = (int)$countSt->fetchColumn();
$pages = max(1, (int)ceil($total / $per));

$listSt = $pdo->prepare(
    'SELECT id, name, editor_name, title, chars, doc_format, created_at
     FROM doc_versions WHERE doc_id = ? ORDER BY id DESC LIMIT ' . $per . ' OFFSET ' . $offset
);
$listSt->execute([$docId]);
$versions = $listSt->fetchAll();

$preview = null;
if ($versionId > 0) {
    $pv = $pdo->prepare('SELECT * FROM doc_versions WHERE id = ? AND doc_id = ?');
    $pv->execute([$versionId, $docId]);
    $preview = $pv->fetch() ?: null;
}

$csrf = csrf_token();
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
$restored = isset($_GET['restored']);
$renamed = isset($_GET['renamed']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>版本历史 · <?= e($doc['title']) ?> · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>

<main class="page history-page">
    <div class="page-head">
        <div>
            <h1 class="page-title">版本历史</h1>
            <p class="page-sub"><?= e($doc['title']) ?><?= $ownerName !== '' ? ' · 作者 ' . e($ownerName) : '' ?> · 最近保存 <?= e(full_time($doc['updated_at'])) ?></p>
        </div>
        <div class="head-actions">
            <a class="btn btn-ghost" href="index.php">我的文档</a>
            <a class="btn <?= $canEdit ? 'btn-primary' : 'btn-ghost' ?>" href="editor.php?id=<?= (int)$doc['id'] ?>"><?= $canEdit ? '继续编辑' : '返回文档' ?></a>
        </div>
    </div>

    <?php if ($restored): ?><div class="alert alert-ok">已恢复到所选版本，恢复前的状态也已留档。</div><?php endif; ?>
    <?php if ($renamed): ?><div class="alert alert-ok">版本名称已更新。</div><?php endif; ?>
    <?php if ($locked): ?><div class="alert alert-warn">这篇文档已通过审阅，正文已锁定，暂时不能恢复版本。请所有者先把审阅状态改为“审阅中”或“草稿”。</div><?php endif; ?>
    <div class="history-note">保存前会自动留一份旧状态；5 分钟内最多一个版本，内容完全相同不重复记。每篇保留最近 50 个版本，恢复前也会先留档当前内容。版本可以命名，也可以两两对比。</div>

    <?php if ($preview): ?>
    <section class="history-preview-card">
        <div class="history-preview-head">
            <div>
                <h2>版本预览 · <?= e($preview['name'] ?: ('#' . (int)$preview['id'])) ?></h2>
                <p><?= e(full_time($preview['created_at'])) ?> · <?= e($preview['editor_name'] ?: '未知编辑者') ?> · <?= (int)$preview['chars'] ?> 字 · <?= e($preview['title']) ?></p>
            </div>
            <div class="head-actions">
                <a class="btn btn-ghost btn-sm" href="history.php?doc=<?= (int)$docId ?>">收起预览</a>
                <a class="btn btn-ghost btn-sm" href="version_diff.php?doc=<?= (int)$docId ?>&a=<?= (int)$preview['id'] ?>&b=0">与当前版本对比</a>
                <?php if ($canWrite): ?>
                <form method="post" action="restore_version.php" style="margin:0" onsubmit="return confirm('用这个版本覆盖当前文档？恢复前会自动保留当前状态。');">
                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="doc" value="<?= (int)$docId ?>">
                    <input type="hidden" name="version" value="<?= (int)$preview['id'] ?>">
                    <button class="btn btn-primary btn-sm" type="submit">恢复此版本</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <div class="paper history-paper">
            <h1 class="pub-title"><?= e($preview['title']) ?></h1>
            <div id="reader"><?= sanitize_html($preview['content']) ?></div>
        </div>
    </section>
    <?php endif; ?>

    <section class="history-card">
        <div class="history-card-head">
            <h2>全部版本</h2>
            <span class="muted">共 <?= $total ?> 个</span>
        </div>
        <div class="history-table-wrap">
            <table class="history-table">
                <thead><tr><th>版本</th><th>留档时间</th><th>编辑者</th><th>字数</th><th style="text-align:right">操作</th></tr></thead>
                <tbody>
                <?php foreach ($versions as $i => $v): ?>
                    <?php
                        $no = $total - $offset - $i;
                        $displayName = $v['name'] !== null && $v['name'] !== '' ? $v['name'] : ('#' . $no);
                        $prevId = 0;
                        if ($i + 1 < count($versions)) {
                            $prevId = (int)$versions[$i + 1]['id'];
                        }
                    ?>
                    <tr<?= $preview && (int)$preview['id'] === (int)$v['id'] ? ' class="is-current"' : '' ?>>
                        <td>
                            <strong><?= e($displayName) ?></strong>
                            <small class="muted"><?= e($v['title']) ?></small>
                            <?php if ($canManage): ?>
                            <form class="version-rename" method="post" action="version_name.php">
                                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                <input type="hidden" name="doc" value="<?= (int)$docId ?>">
                                <input type="hidden" name="version" value="<?= (int)$v['id'] ?>">
                                <input type="text" name="name" maxlength="60" value="<?= e((string)$v['name']) ?>" placeholder="命名此版本">
                                <button class="icon-btn" type="submit" title="保存名称">✓</button>
                            </form>
                            <?php endif; ?>
                        </td>
                        <td class="muted"><?= e(full_time($v['created_at'])) ?></td>
                        <td><?= e($v['editor_name'] ?: '—') ?></td>
                        <td class="muted"><?= (int)$v['chars'] ?> 字</td>
                        <td>
                            <div class="actions">
                                <a class="btn btn-ghost btn-sm" href="history.php?doc=<?= (int)$docId ?>&version=<?= (int)$v['id'] ?>">预览</a>
                                <a class="btn btn-ghost btn-sm" href="version_diff.php?doc=<?= (int)$docId ?>&a=<?= (int)$v['id'] ?>&b=0">与当前对比</a>
                                <?php if ($prevId): ?><a class="btn btn-ghost btn-sm" href="version_diff.php?doc=<?= (int)$docId ?>&a=<?= (int)$prevId ?>&b=<?= (int)$v['id'] ?>">与上一版</a><?php endif; ?>
                                <?php if ($canEdit): ?>
                                <form method="post" action="restore_version.php" style="margin:0" onsubmit="return confirm('用这个版本覆盖当前文档？恢复前会自动保留当前状态。');">
                                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="doc" value="<?= (int)$docId ?>">
                                    <input type="hidden" name="version" value="<?= (int)$v['id'] ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit">恢复</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$versions): ?><tr><td colspan="5" class="history-empty">还没有版本。保存一次文档后，旧的正文会在这里留档。</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($pages > 1): ?>
            <div class="history-pager">
                <span>第 <?= $page ?> / <?= $pages ?> 页</span>
                <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="history.php?doc=<?= (int)$docId ?>&p=<?= $page - 1 ?>">上一页</a><?php endif; ?>
                <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="history.php?doc=<?= (int)$docId ?>&p=<?= $page + 1 ?>">下一页</a><?php endif; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
