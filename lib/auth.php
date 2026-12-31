<?php
/**
 * 会话与登录态
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/layout.php';

function boot_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('docedit_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => request_is_https(),
        'samesite' => 'Lax',
    ]);
    session_start();
}

function current_user(): ?array
{
    boot_session();
    static $user = false;

    if ($user !== false) {
        return $user;
    }

    $uid = (int)($_SESSION['uid'] ?? 0);
    if ($uid <= 0) {
        $user = null;
        return null;
    }

    $stmt = db()->prepare('SELECT id, username, role, disabled_at, created_at, last_login_at FROM users WHERE id = ?');
    $stmt->execute([$uid]);
    $row = $stmt->fetch();

    if (!$row || !empty($row['disabled_at'])) {
        unset($_SESSION['uid']);
        $user = null;
        return null;
    }

    $user = $row;
    return $user;
}

/** 当前账号是不是管理员（前台页面也用它来显示后台入口） */
function is_admin(?array $user = null): bool
{
    if ($user === null) {
        $user = current_user();
    }
    return !empty($user) && ($user['role'] ?? '') === 'admin' && empty($user['disabled_at']);
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        header('Location: login.php');
        exit;
    }
    return $user;
}

/**
 * 只接受同源 AJAX 请求时用：返回 401 JSON，而不是跳转
 */
function require_login_api(): array
{
    $user = current_user();
    if (!$user) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => '登录已过期，请重新登录']);
        exit;
    }
    return $user;
}

function csrf_token(): string
{
    boot_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function csrf_verify(?string $token): bool
{
    boot_session();
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function login_user(int $uid): void
{
    boot_session();
    session_regenerate_id(true);
    $_SESSION['uid'] = $uid;
}

/** 极简跳转（避免 header 已发送时的报错） */
function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}
