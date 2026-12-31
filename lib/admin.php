<?php
/**
 * 后台公共层：管理员校验、操作日志、统一布局、flash 提示。
 * 所有 /admin/*.php 页面在输出前先 require 本文件。
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/settings.php';

/** 后台页面入口：未登录去登录，非管理员直接 403 页面 */
function require_admin(): array
{
    $user = current_user();
    if (!$user) {
        $_SESSION['after_login'] = $_SERVER['REQUEST_URI'] ?? '/admin/index.php';
        redirect('../login.php');
    }
    if (!is_admin($user)) {
        http_response_code(403);
        admin_forbidden_page($user);
        exit;
    }
    return $user;
}

function admin_forbidden_page(array $user): void
{
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">
    <title>无权访问 · <?= e(site_name()) ?>后台</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="../assets/admin.css?v=<?= e(ASSET_VERSION) ?>"></head>
    <body class="adm-body">
    <div class="adm-forbidden">
        <div class="adm-forbidden-card">
            <div class="adm-forbidden-code">403</div>
            <h1>这个账号没有后台权限</h1>
            <p>当前登录的是 <strong><?= e($user['username']) ?></strong>。后台只对管理员开放，需要管理员在「用户管理」里把账号角色改成 admin。</p>
            <div class="adm-forbidden-actions">
                <a class="adm-btn adm-btn-primary" href="../index.php">回到前台</a>
                <form method="post" action="../logout.php" style="margin:0;display:inline">
                    <?= admin_csrf_input() ?>
                    <button class="adm-btn" type="submit">换个账号登录</button>
                </form>
            </div>
        </div>
    </div>
    </body></html>
    <?php
}

/** 记一条后台操作，失败不影响主流程 */
function admin_log(string $action, ?string $targetType = null, ?int $targetId = null, string $detail = ''): void
{
    try {
        $user = current_user();
        $stmt = db()->prepare(
            'INSERT INTO admin_logs (admin_id, action, target_type, target_id, detail, ip, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([
            (int)($user['id'] ?? 0),
            mb_substr($action, 0, 40, 'UTF-8'),
            $targetType,
            $targetId,
            mb_substr($detail, 0, 255, 'UTF-8'),
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        // 日志失败不阻断操作
    }
}

function admin_flash_set(string $msg, string $type = 'ok'): void
{
    $_SESSION['admin_flash'] = ['msg' => $msg, 'type' => $type];
}

function admin_flash_get(): ?array
{
    if (empty($_SESSION['admin_flash'])) {
        return null;
    }
    $f = $_SESSION['admin_flash'];
    unset($_SESSION['admin_flash']);
    return $f;
}

/** 后台导航角标用的计数（每次请求算一次） */
function admin_nav_counts(): array
{
    static $c = null;
    if (is_array($c)) {
        return $c;
    }
    $c = ['docs' => 0, 'trash' => 0, 'users' => 0, 'files' => 0, 'shares' => 0];
    try {
        $c['docs']   = (int)db()->query('SELECT COUNT(*) FROM documents WHERE deleted_at IS NULL')->fetchColumn();
        $c['trash']  = (int)db()->query('SELECT COUNT(*) FROM documents WHERE deleted_at IS NOT NULL')->fetchColumn();
        $c['users']  = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $c['files']  = (int)db()->query('SELECT COUNT(*) FROM files')->fetchColumn();
        $c['shares'] = (int)db()->query('SELECT COUNT(*) FROM share_links WHERE revoked_at IS NULL')->fetchColumn();
    } catch (Throwable $e) {
        // 统计失败就显示 0
    }
    return $c;
}

function admin_nav_items(): array
{
    return [
        'index'    => ['label' => '概览',     'href' => 'index.php',    'mark' => '▦', 'count' => null],
        'users'    => ['label' => '用户',     'href' => 'users.php',    'mark' => '人', 'count' => 'users'],
        'docs'     => ['label' => '文档',     'href' => 'docs.php',     'mark' => '文', 'count' => 'docs'],
        'trash'    => ['label' => '回收站',   'href' => 'trash.php',    'mark' => '♻', 'count' => 'trash'],
        'files'    => ['label' => '文件库',   'href' => 'files.php',    'mark' => '档', 'count' => 'files'],
        'shares'   => ['label' => '分享链接', 'href' => 'shares.php',   'mark' => '链', 'count' => 'shares'],
        'media'    => ['label' => '媒体库',   'href' => 'media.php',    'mark' => '图', 'count' => null],
        'settings' => ['label' => '站点设置', 'href' => 'settings.php', 'mark' => '⚙', 'count' => null],
        'status'   => ['label' => '系统状态', 'href' => 'status.php',   'mark' => '◉', 'count' => null],
        'logs'     => ['label' => '操作日志', 'href' => 'logs.php',     'mark' => '记', 'count' => null],
    ];
}

function admin_header(string $title, string $active = '', string $sub = ''): void
{
    $user   = current_user();
    $counts = admin_nav_counts();
    $nav    = admin_nav_items();
    $initial = mb_substr((string)($user['username'] ?? 'A'), 0, 1, 'UTF-8');
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · <?= e(site_name()) ?>后台</title>
<link rel="stylesheet" href="../assets/admin.css?v=<?= e(ASSET_VERSION) ?>">
</head>
<body class="adm-body">
<div class="adm-shell">
    <aside class="adm-side">
        <a class="adm-brand" href="index.php">
            <span class="adm-brand-mark">文</span>
            <span>
                <strong><?= e(site_name()) ?></strong>
                <small>管理后台</small>
            </span>
        </a>
        <nav class="adm-nav">
            <?php foreach ($nav as $key => $item): ?>
                <?php $n = $item['count'] ? ($counts[$item['count']] ?? 0) : null; ?>
                <a href="<?= e($item['href']) ?>" class="adm-nav-item<?= $active === $key ? ' is-active' : '' ?>">
                    <span class="adm-nav-mark"><?= e($item['mark']) ?></span>
                    <span class="adm-nav-label"><?= e($item['label']) ?></span>
                    <?php if ($n !== null): ?><span class="adm-nav-count"><?= (int)$n ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <div class="adm-side-foot">
            <a href="../index.php">← 返回前台</a>
            <form method="post" action="../logout.php" style="margin:0;display:inline">
                <?= admin_csrf_input() ?>
                <button class="adm-foot-link" type="submit">退出登录</button>
            </form>
        </div>
    </aside>

    <div class="adm-content">
        <header class="adm-topbar">
            <div>
                <p class="adm-breadcrumb">管理后台<?= $sub !== '' ? ' / ' . e($sub) : '' ?></p>
                <h1 class="adm-page-title"><?= e($title) ?></h1>
            </div>
            <a class="adm-who" href="../account.php" title="账号设置">
                <span class="adm-avatar"><?= e($initial) ?></span>
                <span>
                    <strong><?= e($user['username'] ?? '') ?></strong>
                    <small>管理员</small>
                </span>
            </a>
        </header>
        <main class="adm-main">
            <?php $flash = admin_flash_get(); ?>
            <?php if ($flash): ?>
                <div class="adm-flash <?= $flash['type'] === 'err' ? 'is-err' : '' ?>"><?= e($flash['msg']) ?></div>
            <?php endif; ?>
    <?php
}

function admin_footer(): void
{
    ?>
        </main>
    </div>
</div>
</body>
</html>
    <?php
}

/** 表格里的状态小标签 */
function admin_badge(string $text, string $tone = 'muted'): string
{
    return '<span class="adm-badge is-' . e($tone) . '">' . e($text) . '</span>';
}

/** 后台表单里的 CSRF hidden input */
function admin_csrf_input(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function admin_ok(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify($_POST['_csrf'] ?? null)) {
        admin_flash_set('页面已失效，请刷新后重试。', 'err');
        redirect($_SERVER['PHP_SELF'] ?? 'index.php');
    }
}
