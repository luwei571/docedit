<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/settings.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/ratelimit.php';

boot_session();
if (current_user()) {
    redirect('index.php');
}

$error = '';
$username = '';

if (!register_open()) {
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">
    <title>注册已关闭 · <?= e(site_name()) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/auth.css?v=<?= e(ASSET_VERSION) ?>"></head>
    <body><div class="auth-wrap"><div class="auth-card">
        <div class="auth-brand"><span class="brand-mark">文</span><span class="name"><?= e(site_name()) ?></span></div>
        <h1 class="auth-title">注册暂未开放</h1>
        <p class="auth-sub">管理员关闭了自助注册，需要账号请联系站点管理员开通。</p>
        <a class="btn btn-primary auth-submit" href="login.php">去登录</a>
    </div></div></body></html>
    <?php
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $regLimit = rate_limit_hit('register-ip:' . $ip, 3, 3600);

    if (!$regLimit['allowed']) {
        $minutes = max(1, (int)ceil($regLimit['retry_after'] / 60));
        $error = '这个 IP 注册次数过多，请约 ' . $minutes . ' 分钟后再试，或联系管理员开通账号。';
    } elseif (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } elseif (!preg_match('/^[\p{Han}A-Za-z0-9_]{2,20}$/u', $username)) {
        $error = '用户名限 2–20 位，可用中文、字母、数字、下划线。';
    } elseif (mb_strlen($password, 'UTF-8') < 8) {
        $error = '密码至少 8 位。';
    } elseif (strlen($password) > 72) {
        $error = '密码不能超过 72 字节。';
    } else {
        $stmt = db()->prepare('SELECT id FROM users WHERE username = ?');
        $stmt->execute([$username]);

        if ($stmt->fetch()) {
            $error = '这个用户名已经被注册了。';
        } else {
            // 公开注册只创建普通账号；管理员必须用 tools/create-admin.php 初始化，
            // 避免空库首次部署时被抢注 admin。
            $pdo = db();
            $ins = $pdo->prepare('INSERT INTO users (username, password_hash, role, created_at) VALUES (?, ?, ?, NOW())');
            $ins->execute([$username, password_hash($password, PASSWORD_DEFAULT), 'user']);
            login_user((int)$pdo->lastInsertId());
            redirect('index.php');
        }
    }
}

$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>注册 · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/auth.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<div class="auth-wrap">
    <div class="auth-card">
        <div class="auth-brand">
            <span class="brand-mark">文</span>
            <span class="name"><?= e(site_name()) ?></span>
        </div>
        <h1 class="auth-title">注册</h1>
        <p class="auth-sub">一分钟建个账号，文档都存在你自己的库里。</p>

        <?php if ($error !== ''): ?>
            <div class="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" novalidate>
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <div class="field">
                <label for="username">用户名</label>
                <input id="username" name="username" value="<?= e($username) ?>" autocomplete="username" autofocus required>
            </div>
            <div class="field">
                <label for="password">密码（至少 8 位）</label>
                <input id="password" name="password" type="password" autocomplete="new-password" required>
            </div>
            <button class="btn btn-primary auth-submit" type="submit">注册并进入</button>
        </form>

        <p class="auth-alt">已经有账号？<a href="login.php">去登录</a></p>
    </div>
</div>
</body>
</html>

