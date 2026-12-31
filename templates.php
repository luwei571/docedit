<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';

$user = require_login();
$pdo = db();
$csrf = csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_verify($_POST['_csrf'] ?? null)) {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'delete') {
        $pdo->prepare('DELETE FROM templates WHERE id = ? AND user_id = ?')->execute([$id, $user['id']]);
    } elseif ($action === 'toggle_public') {
        $pdo->prepare(
            'UPDATE templates SET is_public = 1 - is_public, updated_at = NOW()
             WHERE id = ? AND user_id = ? AND user_id IS NOT NULL'
        )->execute([$id, $user['id']]);
    }
    redirect('templates.php');
}

$rows = $pdo->prepare(
    'SELECT id, user_id, name, description, category, content, is_public, created_at
     FROM templates
     WHERE user_id IS NULL OR is_public = 1 OR user_id = ?
     ORDER BY user_id IS NULL DESC, category ASC, id ASC'
);
$rows->execute([$user['id']]);
$templates = $rows->fetchAll();

$categories = [];
foreach ($templates as $t) {
    $categories[(string)$t['category']][] = $t;
}
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>模板中心 · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'templates'); ?>

<main class="page">
    <div class="page-head">
        <div>
            <h1 class="page-title">模板中心</h1>
            <p class="page-sub">从现成结构开始写，少从空白页开始。编辑器顶栏「存为模板」可以把当前正文存成自己的模板。</p>
        </div>
        <div class="head-actions">
            <a class="btn btn-ghost" href="index.php">返回文档</a>
        </div>
    </div>

    <?php if (!$templates): ?>
        <div class="empty"><div class="big">▤</div><p>还没有模板。打开一篇文档，点顶栏「存为模板」。</p></div>
    <?php endif; ?>

    <?php foreach ($categories as $category => $items): ?>
        <section class="template-section">
            <div class="template-section-head">
                <h2><?= e($category) ?></h2>
                <span><?= count($items) ?> 个</span>
            </div>
            <div class="template-grid">
                <?php foreach ($items as $t): ?>
                    <?php
                        $mine = (int)$t['user_id'] === (int)$user['id'];
                        $system = $t['user_id'] === null;
                        $shared = !$mine && !$system && !empty($t['is_public']);
                    ?>
                    <article class="template-card">
                        <div class="template-preview">
                            <div class="template-paper">
                                <?= sanitize_html((string)$t['content']) ?>
                            </div>
                        </div>
                        <div class="template-info">
                            <div class="template-title-row">
                                <h3><?= e($t['name']) ?></h3>
                                <?php if ($mine): ?><span class="template-mine">我的</span><?php endif; ?>
                                <?php if ($shared): ?><span class="template-mine">共享</span><?php endif; ?>
                                <?php if ($mine && !empty($t['is_public'])): ?><span class="template-mine">已共享</span><?php endif; ?>
                            </div>
                            <p><?= e($t['description'] ?: '自定义模板') ?></p>
                            <div class="template-actions">
                                <form method="post" action="template_use.php" style="margin:0">
                                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit">使用模板</button>
                                </form>
                                <?php if ($mine): ?>
                                <form method="post" style="margin:0">
                                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="toggle_public">
                                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit" title="共享给本站其他账号使用"><?= !empty($t['is_public']) ? '取消共享' : '共享' ?></button>
                                </form>
                                <form method="post" style="margin:0" onsubmit="return confirm('删除这个模板？已创建的文档不受影响。');">
                                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                    <button class="btn btn-ghost btn-sm danger" type="submit">删除</button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</main>
</body>
</html>
