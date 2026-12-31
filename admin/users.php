<?php
/**
 * 用户管理：新建、角色、停用/启用、重置密码、删除。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';

$user = require_admin();
$pdo  = db();
$me   = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_ok();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    $reqId  = (int)($_POST['request_id'] ?? 0);

    $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND disabled_at IS NULL")->fetchColumn();
    $target = null;
    if ($id > 0) {
        $st = $pdo->prepare('SELECT id, username, role, disabled_at FROM users WHERE id = ?');
        $st->execute([$id]);
        $target = $st->fetch() ?: null;
    }

    switch ($action) {
        case 'create':
            $username = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $role     = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
            if (!preg_match('/^[\p{Han}A-Za-z0-9_]{2,20}$/u', $username)) {
                admin_flash_set('用户名限 2–20 位，可用中文、字母、数字、下划线。', 'err');
            } elseif (mb_strlen($password, 'UTF-8') < 6) {
                admin_flash_set('密码至少 6 位。', 'err');
            } else {
                $st = $pdo->prepare('SELECT id FROM users WHERE username = ?');
                $st->execute([$username]);
                if ($st->fetch()) {
                    admin_flash_set('用户名「' . $username . '」已存在。', 'err');
                } else {
                    $ins = $pdo->prepare('INSERT INTO users (username, password_hash, role, created_at) VALUES (?, ?, ?, NOW())');
                    $ins->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role]);
                    admin_log('创建用户', 'user', (int)$pdo->lastInsertId(), $username . ' / ' . $role);
                    admin_flash_set('已创建用户「' . $username . '」。');
                }
            }
            break;

        case 'role':
            $role = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
            if (!$target) {
                admin_flash_set('用户不存在。', 'err');
            } elseif ($id === $me && $role !== 'admin') {
                admin_flash_set('不能取消自己的管理员身份。', 'err');
            } elseif ($role === 'user' && $target['role'] === 'admin' && $adminCount <= 1) {
                admin_flash_set('这是最后一个管理员，不能再降级。', 'err');
            } else {
                $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
                admin_log('调整角色', 'user', $id, $target['username'] . ' → ' . $role);
                admin_flash_set('「' . $target['username'] . '」的角色已改为' . ($role === 'admin' ? '管理员' : '普通用户') . '。');
            }
            break;

        case 'disable':
        case 'enable':
            if (!$target) {
                admin_flash_set('用户不存在。', 'err');
            } elseif ($id === $me) {
                admin_flash_set('不能停用自己的账号。', 'err');
            } elseif ($action === 'disable' && $target['role'] === 'admin' && $adminCount <= 1) {
                admin_flash_set('这是最后一个管理员，不能停用。', 'err');
            } else {
                $pdo->prepare('UPDATE users SET disabled_at = ' . ($action === 'disable' ? 'NOW()' : 'NULL') . ' WHERE id = ?')
                    ->execute([$id]);
                admin_log($action === 'disable' ? '停用用户' : '启用用户', 'user', $id, $target['username']);
                admin_flash_set('「' . $target['username'] . '」已' . ($action === 'disable' ? '停用' : '恢复') . '。');
            }
            break;

        case 'resetpw':
            if (!$target) {
                admin_flash_set('用户不存在。', 'err');
            } else {
                $newPassword = bin2hex(random_bytes(5));
                $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                    ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $id]);
                admin_log('重置密码', 'user', $id, $target['username']);
                admin_flash_set('「' . $target['username'] . '」的新密码：' . $newPassword . '（只显示这一次，请转告本人后让其修改）');
            }
            break;

        case 'issue_reset':
            $req = null;
            if ($reqId > 0) {
                $st = $pdo->prepare('SELECT id, user_id, requested_at FROM password_resets WHERE id = ? AND token_hash IS NULL AND used_at IS NULL');
                $st->execute([$reqId]);
                $req = $st->fetch() ?: null;
            }
            if (!$req) {
                admin_flash_set('这条重置申请不存在或已被处理。', 'err');
            } else {
                $st = $pdo->prepare('SELECT id, username, disabled_at FROM users WHERE id = ?');
                $st->execute([(int)$req['user_id']]);
                $u = $st->fetch();
                if (!$u || !empty($u['disabled_at'])) {
                    admin_flash_set('账号不存在或已停用，无法生成链接。', 'err');
                } else {
                    $token = bin2hex(random_bytes(32));
                    $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = ?')->execute([$reqId]);
                    $ins = $pdo->prepare(
                        'INSERT INTO password_resets (user_id, token_hash, request_ip, requested_at, approved_by, issued_at, expires_at)
                         VALUES (?, ?, ?, NOW(), ?, NOW(), DATE_ADD(NOW(), INTERVAL 30 MINUTE))'
                    );
                    $ins->execute([(int)$u['id'], hash('sha256', $token), $_SERVER['REMOTE_ADDR'] ?? null, $me]);
                    $link = absolute_url('reset_password.php?token=' . $token);
                    admin_log('生成重置链接', 'user', (int)$u['id'], $u['username'] . ' / 30 分钟一次性链接');
                    admin_flash_set('「' . $u['username'] . '」的重置链接（30 分钟内有效，仅显示这一次）：' . $link);
                }
            }
            break;

        case 'dismiss_reset':
            if ($reqId > 0) {
                $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = ? AND token_hash IS NULL AND used_at IS NULL')->execute([$reqId]);
                admin_log('忽略重置申请', 'password_reset', $reqId);
                admin_flash_set('已忽略这条重置申请。');
            }
            break;

        case 'delete':
            if (!$target) {
                admin_flash_set('用户不存在。', 'err');
            } elseif ($id === $me) {
                admin_flash_set('不能删除自己的账号。', 'err');
            } elseif ($target['role'] === 'admin' && $adminCount <= 1) {
                admin_flash_set('这是最后一个管理员，不能删除。', 'err');
            } else {
                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
                admin_log('删除用户', 'user', $id, $target['username']);
                admin_flash_set('已删除用户「' . $target['username'] . '」，其文档与文件记录一并删除（图片原件仍留在 uploads）。');
            }
            break;
    }
    redirect('users.php');
}

$q    = trim((string)($_GET['q'] ?? ''));
$role = (string)($_GET['role'] ?? '');
$sql  = 'SELECT u.id, u.username, u.role, u.disabled_at, u.created_at, u.last_login_at,
                (SELECT COUNT(*) FROM documents d WHERE d.user_id = u.id AND d.deleted_at IS NULL) AS doc_count,
                (SELECT COUNT(*) FROM documents d WHERE d.user_id = u.id AND d.deleted_at IS NOT NULL) AS trash_count,
                (SELECT COUNT(*) FROM files f WHERE f.user_id = u.id) AS file_count
         FROM users u WHERE 1=1';
$params = [];
if ($q !== '') {
    $sql .= ' AND u.username LIKE ?';
    $params[] = '%' . addcslashes($q, '%_\\') . '%';
}
if ($role === 'admin' || $role === 'user') {
    $sql .= ' AND u.role = ?';
    $params[] = $role;
}
$sql .= ' ORDER BY u.id DESC LIMIT 200';
$st = $pdo->prepare($sql);
$st->execute($params);
$users = $st->fetchAll();

$pendingResets = $pdo->query(
    "SELECT r.id, r.user_id, r.requested_at, r.request_ip, u.username, u.disabled_at
     FROM password_resets r JOIN users u ON u.id = r.user_id
     WHERE r.token_hash IS NULL AND r.used_at IS NULL
     ORDER BY r.id DESC LIMIT 50"
)->fetchAll();

admin_header('用户管理', 'users', '账号');
?>

<div class="adm-toolbar">
    <form class="adm-search" method="get" action="users.php">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="搜索用户名…">
        <button class="adm-btn adm-btn-sm" type="submit">搜索</button>
    </form>
    <form method="get" action="users.php" style="display:flex;gap:8px;align-items:center">
        <input type="hidden" name="q" value="<?= e($q) ?>">
        <select class="adm-select" name="role" onchange="this.form.submit()">
            <option value="">全部角色</option>
            <option value="admin"<?= $role === 'admin' ? ' selected' : '' ?>>管理员</option>
            <option value="user"<?= $role === 'user' ? ' selected' : '' ?>>普通用户</option>
        </select>
    </form>
    <span class="adm-badge is-info">共 <?= count($users) ?> 个账号</span>
</div>

<section class="adm-card" style="margin-bottom:18px">
    <div class="adm-card-head">
        <div><h2>找回密码申请</h2><p>批准后生成 30 分钟有效的一次性链接，链接只显示一次</p></div>
        <span class="adm-badge <?= $pendingResets ? 'is-warn' : 'is-info' ?>"><?= count($pendingResets) ?> 条待处理</span>
    </div>
    <?php if ($pendingResets): ?>
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead><tr><th>申请账号</th><th>提交时间</th><th>来源 IP</th><th style="text-align:right">操作</th></tr></thead>
            <tbody>
            <?php foreach ($pendingResets as $r): ?>
                <tr>
                    <td class="title-cell"><strong><?= e($r['username']) ?></strong><small>#<?= (int)$r['user_id'] ?><?= !empty($r['disabled_at']) ? ' · 已停用' : '' ?></small></td>
                    <td class="muted"><?= e(full_time($r['requested_at'])) ?></td>
                    <td class="muted"><?= e($r['request_ip'] ?: '—') ?></td>
                    <td>
                        <div class="actions">
                            <form method="post" style="margin:0"><?= admin_csrf_input() ?>
                                <input type="hidden" name="action" value="issue_reset">
                                <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                                <button class="adm-btn adm-btn-sm adm-btn-primary" type="submit">生成一次性链接</button>
                            </form>
                            <form method="post" style="margin:0"><?= admin_csrf_input() ?>
                                <input type="hidden" name="action" value="dismiss_reset">
                                <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                                <button class="adm-btn adm-btn-sm" type="submit">忽略</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
        <div class="adm-card-body"><p class="muted" style="margin:0">暂无待处理的申请。用户可在登录页点「忘记密码」提交。</p></div>
    <?php endif; ?>
</section>

<section class="adm-card" style="margin-bottom:18px">
    <div class="adm-card-head">
        <div><h2>新建账号</h2><p>创建后可直接登录；管理员能进后台</p></div>
    </div>
    <div class="adm-card-body">
        <form method="post" class="adm-form" style="max-width:none">
            <?= admin_csrf_input() ?>
            <input type="hidden" name="action" value="create">
            <div class="adm-form-row">
                <div class="adm-field">
                    <label>用户名</label>
                    <input name="username" required maxlength="20" placeholder="2–20 位中文 / 字母 / 数字 / 下划线">
                </div>
                <div class="adm-field">
                    <label>初始密码</label>
                    <input name="password" required minlength="6" placeholder="至少 6 位">
                </div>
                <div class="adm-field">
                    <label>角色</label>
                    <select name="role">
                        <option value="user">普通用户</option>
                        <option value="admin">管理员</option>
                    </select>
                </div>
            </div>
            <div class="adm-form-actions"><button class="adm-btn adm-btn-primary" type="submit">创建账号</button></div>
        </form>
    </div>
</section>

<section class="adm-card">
    <div class="adm-card-head"><div><h2>账号列表</h2><p>停用后前台无法登录，已有会话立即失效</p></div></div>
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead>
            <tr><th>账号</th><th>角色</th><th>文档</th><th>文件</th><th>状态</th><th>注册 / 最后登录</th><th style="text-align:right">操作</th></tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td class="title-cell"><strong><?= e($u['username']) ?><?= (int)$u['id'] === $me ? '（我）' : '' ?></strong><small>#<?= (int)$u['id'] ?></small></td>
                    <td><?= $u['role'] === 'admin' ? admin_badge('管理员', 'ok') : admin_badge('普通用户') ?></td>
                    <td class="num"><?= (int)$u['doc_count'] ?><?= (int)$u['trash_count'] > 0 ? ' <span class="muted">(+' . (int)$u['trash_count'] . ' 回收站)</span>' : '' ?></td>
                    <td class="num"><?= (int)$u['file_count'] ?></td>
                    <td><?= !empty($u['disabled_at']) ? admin_badge('已停用', 'err') : admin_badge('正常', 'ok') ?></td>
                    <td class="muted"><?= e(date('Y-m-d', strtotime($u['created_at'])) ?: '') ?><br><?= e($u['last_login_at'] ? human_time($u['last_login_at']) : '从未登录') ?></td>
                    <td>
                        <div class="actions">
                            <form method="post" style="margin:0"><?= admin_csrf_input() ?>
                                <input type="hidden" name="action" value="role">
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="role" value="<?= $u['role'] === 'admin' ? 'user' : 'admin' ?>">
                                <button class="adm-btn adm-btn-sm" type="submit"><?= $u['role'] === 'admin' ? '降为普通' : '设为管理员' ?></button>
                            </form>
                            <form method="post" style="margin:0" onsubmit="return confirm('把「<?= e(addslashes($u['username'])) ?>」重置为随机密码？');"><?= admin_csrf_input() ?>
                                <input type="hidden" name="action" value="resetpw">
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <button class="adm-btn adm-btn-sm" type="submit">重置密码</button>
                            </form>
                            <form method="post" style="margin:0"><?= admin_csrf_input() ?>
                                <input type="hidden" name="action" value="<?= !empty($u['disabled_at']) ? 'enable' : 'disable' ?>">
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <button class="adm-btn adm-btn-sm" type="submit"><?= !empty($u['disabled_at']) ? '启用' : '停用' ?></button>
                            </form>
                            <form method="post" style="margin:0" onsubmit="return confirm('删除「<?= e(addslashes($u['username'])) ?>」？其文档、文件记录会一起删除，且不可恢复。');"><?= admin_csrf_input() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">删除</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$users): ?><tr><td colspan="7" class="adm-empty">没有匹配的账号</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php admin_footer(); ?>
