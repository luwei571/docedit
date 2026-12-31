<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/comments.php';

$user = require_login();
$folderId = (int)($_GET['folder'] ?? 0);
$folder = folder_get($folderId, (int)$user['id']);
if (!$folder) {
    http_response_code(404);
    exit('文件夹不存在，或你不是创建者。');
}

$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'add') {
            $username = trim((string)($_POST['username'] ?? ''));
            $role = (string)($_POST['role'] ?? 'viewer');
            $stmt = db()->prepare('SELECT id, username, disabled_at FROM users WHERE username = ?');
            $stmt->execute([$username]);
            $target = $stmt->fetch();
            if (!$target || !empty($target['disabled_at'])) {
                $error = '账号不存在或已停用。';
            } else {
                $r = folder_member_set($folderId, (int)$target['id'], $role, (int)$user['id']);
                if (empty($r['ok'])) {
                    $error = (string)($r['error'] ?? '添加失败');
                } else {
                    notification_add((int)$target['id'], (int)$user['id'], 'member', null, null,
                        $user['username'] . ' 把文件夹「' . $folder['name'] . '」共享给你（' . doc_role_label($role) . '）');
                    $notice = '已把「' . (string)$target['username'] . '」加入文件夹。';
                }
            }
        } elseif ($action === 'remove') {
            $memberId = (int)($_POST['member_id'] ?? 0);
            db()->prepare('DELETE FROM folder_members WHERE id = ? AND folder_id = ?')->execute([$memberId, $folderId]);
            $notice = '已移除文件夹成员。';
        }
    }
}

$members = folder_members_for_folder($folderId);
$csrf = csrf_token();
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>共享文件夹 · <?= e($folder['name']) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>

<main class="page narrow-page">
    <div class="page-head">
        <div>
            <h1 class="page-title">共享文件夹</h1>
            <p class="page-sub">文件夹里的文档会自动继承这里的角色；单篇文档单独邀请的角色优先。</p>
        </div>
        <div class="head-actions">
            <a class="btn btn-ghost btn-sm" href="index.php?folder=<?= (int)$folderId ?>">返回文件夹</a>
        </div>
    </div>

    <?php if ($error !== ''): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="alert alert-ok"><?= e($notice) ?></div><?php endif; ?>

    <section class="share-card">
        <div class="share-card-head">
            <div>
                <h2><?= e($folder['name']) ?></h2>
                <p><?= count($members) ?> 位成员 · 你是创建者</p>
            </div>
            <a class="btn btn-ghost btn-sm" href="index.php?folder=<?= (int)$folderId ?>">打开文件夹</a>
        </div>
        <div class="member-list">
            <?php if (!$members): ?>
                <div class="empty compact"><p>还没有共享给其他人。添加成员后，他们能在“全部文档”和左侧文件夹树里看到这里的文档。</p></div>
            <?php endif; ?>
            <?php foreach ($members as $m): ?>
                <div class="member-row">
                    <div class="member-main">
                        <span class="avatar small"><?= e(mb_substr((string)$m['username'], 0, 1, 'UTF-8')) ?></span>
                        <div>
                            <strong><?= e($m['username']) ?></strong>
                            <span class="role-badge role-<?= e((string)$m['role']) ?>"><?= e(doc_role_label((string)$m['role'])) ?></span>
                        </div>
                    </div>
                    <form method="post" style="margin:0">
                        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="remove">
                        <input type="hidden" name="member_id" value="<?= (int)$m['id'] ?>">
                        <button class="btn btn-ghost btn-sm" type="submit">移除</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
        <form class="member-form" method="post">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="add">
            <label class="share-field">
                <span>用户名</span>
                <input name="username" maxlength="20" placeholder="例如 reviewer" required>
            </label>
            <label class="share-field">
                <span>角色</span>
                <select name="role">
                    <option value="viewer">只读</option>
                    <option value="commenter">可评论</option>
                    <option value="editor" selected>可编辑</option>
                </select>
            </label>
            <button class="btn btn-primary btn-sm" type="submit">加入文件夹</button>
        </form>
    </section>
</main>
</body>
</html>
