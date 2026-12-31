<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';

boot_session();

$token = trim((string)($_POST['token'] ?? ($_GET['token'] ?? '')));
$pdo = db();
$error = '';
$notice = '';
$valid = false;
$row = null;

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    $error = '重置链接不完整，请向管理员重新索取。';
} else {
    $st = $pdo->prepare(
        'SELECT r.id, r.user_id, r.expires_at, r.used_at, u.username, u.disabled_at
         FROM password_resets r JOIN users u ON u.id = r.user_id
         WHERE r.token_hash = ? LIMIT 1'
    );
    $st->execute([hash('sha256', $token)]);
    $row = $st->fetch() ?: null;

    if (!$row) {
        $error = '这个重置链接不存在或已被使用，请向管理员重新索取。';
    } elseif (!empty($row['used_at'])) {
        $error = '这个重置链接已经用过了，请向管理员重新索取。';
    } elseif (empty($row['expires_at']) || strtotime($row['expires_at']) < time()) {
        $error = '这个重置链接已过期，请向管理员重新索取。';
    } elseif (!empty($row['disabled_at'])) {
        $error = '这个账号已被停用，无法自助重置，请联系管理员。';
    } else {
        $valid = true;
    }
}

if ($valid && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $new = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } elseif (mb_strlen($new, 'UTF-8') < 6) {
        $error = '新密码至少 6 位。';
    } elseif (mb_strlen($new, 'UTF-8') > 72) {
        $error = '新密码不能超过 72 位。';
    } elseif ($new !== $confirm) {
        $error = '两次输入的新密码不一致。';
    } else {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), (int)$row['user_id']]);
        $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);
        // 该账号其他未用令牌全部作废
        $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL AND id <> ?')
            ->execute([(int)$row['user_id'], (int)$row['id']]);
        $pdo->prepare('INSERT INTO admin_logs (admin_id, action, target_type, target_id, detail, ip, created_at) VALUES (0, ?, ?, ?, ?, ?, NOW())')
            ->execute(['重置密码', 'user', (int)$row['user_id'], '用户 ' . $row['username'] . ' 通过一次性链接重置了密码', $_SERVER['REMOTE_ADDR'] ?? null]);
        $valid = false;
        $notice = '密码已重置，现在可以用新密码登录。';
    }
}

$csrf = csrf_token();
$siteName = site_name();
$logged = current_user();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>重置密码 · <?= e($siteName) ?></title>
<link rel="stylesheet" href="assets/auth.css?v=<?= e(ASSET_VERSION) ?>">
</head>
<body>
<div class="auth-wrap">
    <div class="auth-card">
        <div class="auth-brand">
            <span class="brand-mark">文</span>
            <span class="name"><?= e($siteName) ?></span>
        </div>

        <?php if ($notice !== ''): ?>
            <h1 class="auth-title">密码已重置</h1>
            <div class="alert alert-ok"><?= e($notice) ?></div>
            <p class="auth-alt"><a class="btn btn-primary" href="<?= $logged ? 'index.php' : 'login.php' ?>"><?= $logged ? '回到文档' : '去登录' ?></a></p>
        <?php elseif (!$valid): ?>
            <h1 class="auth-title">重置链接不可用</h1>
            <div class="alert"><?= e($error ?: '这个重置链接不可用。') ?></div>
            <p class="auth-sub">一次性链接 30 分钟内有效，且只能用一次。请让管理员在「用户管理」中重新生成。</p>
            <p class="auth-alt"><a href="login.php">返回登录</a></p>
        <?php else: ?>
            <h1 class="auth-title">设置新密码</h1>
            <p class="auth-sub">正在为 <strong><?= e($row['username']) ?></strong> 设置新密码。链接使用后立即失效。</p>
            <?php if ($error !== ''): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
            <form method="post" novalidate>
                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <div class="field">
                    <label for="new_password">新密码</label>
                    <input id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="6" autofocus required>
                </div>
                <div class="field">
                    <label for="confirm_password">确认新密码</label>
                    <input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="6" required>
                </div>
                <button class="btn btn-primary auth-submit" type="submit">保存新密码</button>
            </form>
        <?php endif; ?>
    </div>
</div>
</body>
</html>

