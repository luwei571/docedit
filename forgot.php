<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';

boot_session();
if (current_user()) {
    redirect('account.php');
}

$done = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');

    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } elseif ($username === '') {
        $error = '请输入要找回的用户名。';
    } else {
        $pdo = db();
        // 同一 IP 每小时最多提交 10 次，避免被刷
        $st = $pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE request_ip = ? AND requested_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)');
        $st->execute([$ip]);
        if ((int)$st->fetchColumn() >= 10) {
            $error = '提交过于频繁，请稍后再试。';
        } else {
            $st = $pdo->prepare('SELECT id, disabled_at FROM users WHERE username = ?');
            $st->execute([$username]);
            $row = $st->fetch();
            if ($row && empty($row['disabled_at'])) {
                // 同一账号只保留一条待处理申请
                $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND token_hash IS NULL AND used_at IS NULL')
                    ->execute([(int)$row['id']]);
                $ins = $pdo->prepare('INSERT INTO password_resets (user_id, request_ip, requested_at) VALUES (?, ?, NOW())');
                $ins->execute([(int)$row['id'], $ip]);
            }
            // 不论账号是否存在都显示同一结果，避免枚举用户名
            $done = true;
        }
    }
}

$csrf = csrf_token();
$siteName = site_name();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>找回密码 · <?= e($siteName) ?></title>
<link rel="stylesheet" href="assets/auth.css?v=<?= e(ASSET_VERSION) ?>">
</head>
<body>
<div class="auth-wrap">
    <div class="auth-card">
        <div class="auth-brand">
            <span class="brand-mark">文</span>
            <span class="name"><?= e($siteName) ?></span>
        </div>

        <?php if ($done): ?>
            <h1 class="auth-title">申请已提交</h1>
            <p class="auth-sub" style="line-height:1.7">如果这个用户名存在且账号正常，管理员会在后台看到一条重置申请。请找管理员生成一次性链接，链接 30 分钟内有效，且只能使用一次。</p>
            <div class="alert alert-ok">站点没有邮件或短信通道，所以重置需要管理员人工确认。</div>
            <p class="auth-alt"><a href="login.php">返回登录</a></p>
        <?php else: ?>
            <h1 class="auth-title">找回密码</h1>
            <p class="auth-sub">提交用户名后，由管理员在「用户管理」里批准并生成一次性重置链接。</p>

            <?php if ($error !== ''): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>

            <form method="post" novalidate>
                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                <div class="field">
                    <label for="username">用户名</label>
                    <input id="username" name="username" autocomplete="username" autofocus required>
                </div>
                <button class="btn btn-primary auth-submit" type="submit">提交重置申请</button>
            </form>
            <p class="auth-alt"><a href="login.php">想起密码了，返回登录</a></p>
        <?php endif; ?>
    </div>
</div>
</body>
</html>

