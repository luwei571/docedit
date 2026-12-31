<?php
/**
 * 回收站：列出软删除的文档，可还原或彻底删除。
 * 超过 后台设置的天数的会在打开本页时自动清理。
 */
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/trash.php';

$user = require_login();
$csrf = csrf_token();
$msg  = '';
$msgType = 'ok';

$purgedExpired = trash_purge_expired((int)$user['id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $msg = '页面已失效，请刷新后重试。';
        $msgType = 'err';
    } else {
        $id     = (int)($_POST['id'] ?? 0);
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'restore' && $id > 0) {
            $msg = trash_restore($id, (int)$user['id'])
                ? '已还原，回到「我的文档」。'
                : '这篇文档不在回收站，或者已经被彻底删除。';
            $msgType = 'ok';
        } elseif ($action === 'purge' && $id > 0) {
            $msg = trash_purge($id, (int)$user['id'])
                ? '已彻底删除，不可恢复。'
                : '这篇文档不在回收站，或者已经被删除。';
            $msgType = 'ok';
        } else {
            $msg = '未知操作。';
            $msgType = 'err';
        }
    }
}

$docs  = trash_docs((int)$user['id']);
$count = count($docs);
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(site_name()) ?> · 回收站</title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'trash', ['trash' => $count]); ?>

<main class="page">
    <div class="page-head">
        <div>
            <h1 class="page-title">回收站</h1>
            <p class="page-sub">
                <?php if ($count > 0): ?>
                    共 <?= (int)$count ?> 篇 · 删除后保留 <?= (int)trash_days() ?> 天，期间随时可以还原
                <?php else: ?>
                    回收站是空的 · 删除的文档会先放这里 <?= (int)trash_days() ?> 天
                <?php endif; ?>
            </p>
        </div>
        <div class="head-actions">
            <a class="btn btn-ghost btn-sm" href="index.php">← 回到我的文档</a>
        </div>
    </div>

    <?php if ($msg !== ''): ?>
        <div class="alert<?= $msgType === 'err' ? '' : ' alert-ok' ?>"><?= e($msg) ?></div>
    <?php elseif ($purgedExpired > 0): ?>
        <div class="alert alert-ok">已自动清理 <?= (int)$purgedExpired ?> 篇超过 <?= (int)trash_days() ?> 天的文档。</div>
    <?php endif; ?>

    <?php if ($count === 0): ?>
        <div class="empty">
            <div class="big">🗑</div>
            <p>这里还没有文档。删除文档时会先移到这里，<?= (int)trash_days() ?> 天内可以还原。</p>
        </div>
    <?php else: ?>
        <div class="grid">
            <?php foreach ($docs as $doc): ?>
                <?php
                    $title = $doc['title'] !== '' ? $doc['title'] : '未命名文档';
                    $ex    = html_excerpt($doc['content']);
                    $left  = trash_days_left($doc['deleted_at']);
                ?>
                <article class="doc-card trash-card">
                    <div class="trash-body">
                        <h3><?= e($title) ?></h3>
                        <p class="doc-excerpt"><?= $ex !== '' ? e($ex) : '空文档（没有任何内容）' ?></p>
                    </div>
                    <div class="doc-foot">
                        <span class="trash-meta">
                            删除于 <?= e(human_time($doc['deleted_at'])) ?>
                            <?php if ($left <= 0): ?>
                                · <em class="trash-warn">今天将被清理</em>
                            <?php else: ?>
                                · 还剩 <?= (int)$left ?> 天
                            <?php endif; ?>
                        </span>
                        <div class="doc-actions">
                            <form method="post" style="margin:0">
                                <input type="hidden" name="action" value="restore">
                                <input type="hidden" name="id" value="<?= (int)$doc['id'] ?>">
                                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                <button class="btn btn-ghost btn-sm" type="submit">还原</button>
                            </form>
                            <form method="post" onsubmit="return confirm('彻底删除《<?= e(addslashes($title)) ?>》？删除后不可恢复。');" style="margin:0">
                                <input type="hidden" name="action" value="purge">
                                <input type="hidden" name="id" value="<?= (int)$doc['id'] ?>">
                                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                <button class="btn btn-ghost btn-sm btn-danger" type="submit">彻底删除</button>
                            </form>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
