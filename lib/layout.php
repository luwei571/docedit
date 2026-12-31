<?php
/**
 * 登录后的统一顶栏。
 *
 * 所有前台页面都使用同一组主导航：文档 / 工作台 / 模板 / 文件 / 回收站，
 * 管理员额外显示后台入口；通知固定在右上角，账号入口固定为用户菜单。
 */

function site_topbar(array $user, string $csrf = '', string $active = '', array $opts = []): void
{
    $trashCount = max(0, (int)($opts['trash'] ?? 0));
    $todoCount = max(0, (int)($opts['todo'] ?? 0));
    $unread = max(0, (int)($opts['unread'] ?? 0));
    $csrf = $csrf !== '' ? $csrf : csrf_token();
    $username = (string)($user['username'] ?? '');
    $initial = $username !== '' ? mb_substr($username, 0, 1, 'UTF-8') : '?';
    $isAdmin = is_admin($user);
    $docsActive = in_array($active, ['docs', 'doc', 'history', 'timeline', 'review'], true);
    ?>
<header class="topbar">
    <a class="brand" href="index.php"><span class="brand-mark">文</span><?= e(site_name()) ?></a>
    <nav class="topnav" aria-label="主导航">
        <a href="index.php"<?= $docsActive ? ' class="is-current" aria-current="page"' : '' ?>>文档</a>
        <a href="workbench.php"<?= $active === 'workbench' ? ' class="is-current" aria-current="page"' : '' ?>>工作台<?php if ($todoCount > 0): ?><span class="nav-badge"><?= $todoCount > 99 ? '99+' : $todoCount ?></span><?php endif; ?></a>
        <a href="templates.php"<?= $active === 'templates' ? ' class="is-current" aria-current="page"' : '' ?>>模板</a>
        <a href="files.php"<?= $active === 'files' ? ' class="is-current" aria-current="page"' : '' ?>>文件</a>
        <a href="trash.php"<?= $active === 'trash' ? ' class="is-current" aria-current="page"' : '' ?>>回收站<?php if ($trashCount > 0): ?><span class="nav-badge"><?= $trashCount > 99 ? '99+' : $trashCount ?></span><?php endif; ?></a>
        <?php if ($isAdmin): ?><a class="topnav-admin" href="admin/index.php">后台</a><?php endif; ?>
    </nav>
    <div class="spacer"></div>
    <a class="notification-bell<?= $active === 'notifications' ? ' is-current' : '' ?>" href="notifications.php" title="通知">
        <span class="bell-icon">🔔</span>
        <?php if ($unread > 0): ?><span class="bell-dot"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?>
    </a>
    <a class="user-chip<?= $active === 'account' ? ' is-current' : '' ?>" href="account.php" title="账号设置">
        <span class="avatar"><?= e($initial) ?></span>
        <span><?= e($username) ?></span>
    </a>
    <form method="post" action="logout.php" style="margin:0">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <button class="linkish" type="submit">退出</button>
    </form>
</header>
    <?php
}
