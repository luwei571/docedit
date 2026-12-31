<?php
/**
 * 创建管理员账号（只允许 CLI 执行）。
 *
 * 用法：php tools/create-admin.php <用户名> <密码>
 * 说明：公开注册不再自动把首个用户提升为管理员，避免空库被抢注。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';

$username = trim((string)($argv[1] ?? ''));
$password = (string)($argv[2] ?? '');

if ($username === '' || $password === '') {
    fwrite(STDERR, "用法：php tools/create-admin.php <用户名> <密码>\n");
    exit(1);
}
if (!preg_match('/^[\p{Han}A-Za-z0-9_]{2,20}$/u', $username)) {
    fwrite(STDERR, "用户名限 2–20 位，可用中文、字母、数字、下划线。\n");
    exit(1);
}
$passLen = strlen($password);
if ($passLen < 8 || $passLen > 72) {
    fwrite(STDERR, "密码必须为 8–72 字节（bcrypt 上限 72 字节）。\n");
    exit(1);
}

try {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    if ($stmt->fetchColumn()) {
        fwrite(STDERR, "用户名已存在；本命令只创建新管理员，不覆盖现有账号。\n");
        exit(1);
    }
    $pdo->prepare(
        'INSERT INTO users (username, password_hash, role, created_at) VALUES (?, ?, ?, NOW())'
    )->execute([$username, password_hash($password, PASSWORD_DEFAULT), 'admin']);
    echo '已创建管理员：' . $username . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '创建失败：' . $e->getMessage() . "\n");
    exit(1);
}
