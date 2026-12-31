<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/admin.php';
require_once __DIR__ . '/lib/util.php';

$user = require_login();
$pdo  = db();
$error = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old = (string)($_POST['old_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');

    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } elseif ($old === '' || $new === '') {
        $error = '请填写当前密码和新密码。';
    } elseif (mb_strlen($new, 'UTF-8') < 6) {
        $error = '新密码至少 6 位。';
    } elseif (mb_strlen($new, 'UTF-8') > 72) {
        $error = '新密码不能超过 72 位。';
    } elseif ($new !== $confirm) {
        $error = '两次输入的新密码不一致。';
    } else {
        $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $st->execute([(int)$user['id']]);
        $hash = (string)($st->fetchColumn() ?: '');
        if (!password_verify($old, $hash)) {
            $error = '当前密码不正确。';
        } else {
            $up = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $up->execute([password_hash($new, PASSWORD_DEFAULT), (int)$user['id']]);
            // 改密后让之前批准但尚未使用的重置令牌一并失效
            $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
                ->execute([(int)$user['id']]);
            admin_log('自助改密', 'user', (int)$user['id'], '用户 ' . $user['username'] . ' 修改了自己的密码');
            $notice = '密码已更新。下次登录请使用新密码。';
        }
    }
}

$csrf = csrf_token();
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
$roleText = is_admin($user) ? '管理员' : '普通用户';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>账号设置 · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= e(ASSET_VERSION) ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'account'); ?>

<main class="page">
    <div class="page-head">
        <div>
            <h1 class="page-title">账号设置</h1>
            <p class="page-sub">这里只改自己的登录密码，不影响文档和分享链接。</p>
        </div>
        <div class="head-actions"><a class="btn btn-ghost" href="index.php">返回文档</a></div>
    </div>

    <section class="account-card">
        <div class="account-meta">
            <div><span>用户名</span><strong><?= e($user['username']) ?></strong></div>
            <div><span>角色</span><strong><?= e($roleText) ?></strong></div>
            <div><span>注册时间</span><strong><?= e(full_time($user['created_at'])) ?></strong></div>
            <div><span>最近登录</span><strong><?= e(full_time($user['last_login_at']) ?: '暂无记录') ?></strong></div>
        </div>
    </section>

    <section class="account-card">
        <h2 class="account-card-title">修改密码</h2>
        <p class="account-card-sub">密码至少 6 位。改完后当前登录仍然有效，其他已发出的重置链接会立即作废。</p>

        <?php if ($error !== ''): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
        <?php if ($notice !== ''): ?><div class="alert alert-ok"><?= e($notice) ?></div><?php endif; ?>

        <form method="post" class="account-form" novalidate>
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <div class="field">
                <label for="old_password">当前密码</label>
                <input id="old_password" name="old_password" type="password" autocomplete="current-password" required>
            </div>
            <div class="field">
                <label for="new_password">新密码</label>
                <input id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="6" required>
            </div>
            <div class="field">
                <label for="confirm_password">确认新密码</label>
                <input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="6" required>
            </div>
            <button class="btn btn-primary" type="submit">保存新密码</button>
        </form>
    </section>

    <p class="account-foot">忘记密码时，可在 <a href="forgot.php">找回密码</a> 提交申请，再由管理员生成一次性重置链接。</p>
</main>
</body>
</html>
