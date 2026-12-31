<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/comments.php';
require_once __DIR__ . '/lib/doc_access.php';

$user = require_login();
$pdo = db();
$csrf = csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_verify($_POST['_csrf'] ?? null)) {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'readall') {
        notification_mark_all((int)$user['id']);
    } elseif ($action === 'read') {
        notification_mark((int)$user['id'], (int)($_POST['id'] ?? 0));
    } elseif ($action === 'readopen') {
        $nid = (int)($_POST['id'] ?? 0);
        notification_mark((int)$user['id'], $nid);
        $st = $pdo->prepare('SELECT doc_id, comment_id FROM notifications WHERE id = ? AND user_id = ?');
        $st->execute([$nid, (int)$user['id']]);
        $n = $st->fetch();
        $target = 'notifications.php';
        if ($n && !empty($n['doc_id'])) {
            $doc = doc_get_for_user((int)$n['doc_id'], $user);
            if ($doc) {
                $target = 'editor.php?id=' . (int)$doc['id'];
                if (!empty($n['comment_id'])) {
                    $target .= '&comment=' . (int)$n['comment_id'];
                }
            }
        }
        redirect($target);
    }
    redirect('notifications.php');
}

$rows = notification_list((int)$user['id'], 100);
$unread = notification_unread_count((int)$user['id']);
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>通知 · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'notifications', ['unread' => $unread]); ?>

<main class="page notice-page">
    <div class="page-head">
        <div>
            <h1 class="page-title">通知</h1>
            <p class="page-sub"><?= $unread > 0 ? '有 ' . (int)$unread . ' 条未读' : '全部已读' ?></p>
        </div>
        <div class="head-actions">
            <?php if ($unread > 0): ?>
            <form method="post" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="readall">
                <button class="btn btn-ghost btn-sm" type="submit">全部标为已读</button>
            </form>
            <?php endif; ?>
            <a class="btn btn-ghost btn-sm" href="index.php">返回文档</a>
        </div>
    </div>

    <div class="notice-list">
        <?php foreach ($rows as $n): ?>
            <?php
                $unreadOne = empty($n['read_at']);
                $href = 'notifications.php';
                if (!empty($n['doc_id']) && empty($n['deleted_at'])) {
                    $href = 'editor.php?id=' . (int)$n['doc_id'] . '&comment=' . (int)($n['comment_id'] ?? 0);
                }
                $icons = ['mention' => '@', 'member' => '＋', 'review' => '✓', 'share' => '↗'];
                $icon = $icons[$n['type']] ?? '💬';
            ?>
            <article class="notice-item<?= $unreadOne ? ' is-unread' : '' ?>">
                <span class="notice-icon"><?= $icon ?></span>
                <div class="notice-main">
                    <?php if ($unreadOne): ?>
                    <form class="notice-open" method="post">
                        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="readopen">
                        <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                        <button class="notice-link" type="submit"><?= e($n['message']) ?></button>
                    </form>
                    <?php else: ?>
                    <a href="<?= e($href) ?>"><?= e($n['message']) ?></a>
                    <?php endif; ?>
                    <p>
                        <?= e($n['doc_title'] ?: '文档已删除') ?>
                        · <?= e(human_time($n['created_at'])) ?>
                    </p>
                </div>
                <?php if ($unreadOne): ?>
                <form method="post" style="margin:0">
                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="read">
                    <input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                    <button class="icon-btn" type="submit" title="标为已读">✓</button>
                </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
        <?php if (!$rows): ?>
            <div class="empty"><div class="big">🔔</div><p>还没有通知。有人评论、@你或邀请你协作时会出现在这里。</p></div>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
