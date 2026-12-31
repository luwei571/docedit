<?php
/**
 * 分享链接管理：全站链接、状态、访问次数、有效期、吊销。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';
require_once __DIR__ . '/../lib/share.php';

$user = require_admin();
$pdo  = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_ok();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'create') {
        $docId = (int)($_POST['doc'] ?? 0);
        $st = $pdo->prepare('SELECT id, title, deleted_at FROM documents WHERE id = ?');
        $st->execute([$docId]);
        $doc = $st->fetch();
        $days = (int)($_POST['days'] ?? 7);
        $maxViews = (int)($_POST['max_views'] ?? 0);
        $password = (string)($_POST['password'] ?? '');
        $role = (string)($_POST['role'] ?? 'view');
        if (!in_array($role, ['view', 'comment'], true)) {
            $role = 'view';
        }
        if (!in_array($days, [0, 1, 7, 30, 90], true)) {
            $days = 7;
        }
        $maxViews = max(0, min(10000, $maxViews));
        if (!$doc || !empty($doc['deleted_at'])) {
            admin_flash_set('文档不存在或在回收站，不能新建分享链接。', 'err');
        } elseif ($password !== '' && mb_strlen($password, 'UTF-8') < 4) {
            admin_flash_set('访问密码至少 4 位，或留空表示无密码。', 'err');
        } else {
            $link = share_create_link($docId, [
                'label'     => (string)($_POST['label'] ?? ''),
                'role'      => $role,
                'days'      => $days,
                'max_views' => $maxViews,
                'password'  => $password,
            ]);
            admin_log('新建分享', 'share', (int)$link['id'], 'doc#' . $docId . ' / ' . ($link['label'] ?: '无备注'));
            admin_flash_set('分享链接已创建：' . $link['url'] . ($password !== '' ? '（有访问密码）' : ''));
        }
        redirect('shares.php?doc=' . $docId);
    }
    if ($action === 'revoke') {
        $linkId = (int)($_POST['link_id'] ?? 0);
        $docId  = (int)($_POST['doc_id'] ?? 0);
        $st = $pdo->prepare('SELECT doc_id, token FROM share_links WHERE id = ?');
        $st->execute([$linkId]);
        $link = $st->fetch();
        if ($link && share_revoke_link((int)$link['doc_id'], $linkId)) {
            admin_log('吊销分享', 'share', $linkId, 'doc#' . (int)$link['doc_id'] . ' / ' . substr((string)$link['token'], 0, 8));
            admin_flash_set('分享链接已吊销。');
        } else {
            admin_flash_set('链接不存在或已经吊销。', 'err');
        }
    }
    redirect('shares.php' . (!empty($_POST['doc']) ? '?doc=' . (int)$_POST['doc'] : ''));
}

$q      = trim((string)($_GET['q'] ?? ''));
$status = (string)($_GET['status'] ?? '');
$docId  = (int)($_GET['doc'] ?? 0);

$sql = 'SELECT s.id, s.doc_id, s.token, s.label, s.role, s.password_hash IS NOT NULL AS has_password,
               s.expires_at, s.max_views, s.views, s.last_viewed_at, s.created_at, s.revoked_at,
               d.title, d.deleted_at, u.username
        FROM share_links s
        JOIN documents d ON d.id = s.doc_id
        JOIN users u ON u.id = d.user_id
        WHERE 1=1';
$params = [];
if ($q !== '') {
    $sql .= ' AND (d.title LIKE ? OR u.username LIKE ? OR s.label LIKE ? OR s.token LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($docId > 0) {
    $sql .= ' AND s.doc_id = ?';
    $params[] = $docId;
}
if (in_array($status, ['active', 'revoked', 'expired', 'exhausted'], true)) {
    if ($status === 'revoked') {
        $sql .= ' AND s.revoked_at IS NOT NULL';
    } elseif ($status === 'expired') {
        $sql .= ' AND s.revoked_at IS NULL AND s.expires_at IS NOT NULL AND s.expires_at <= NOW()';
    } elseif ($status === 'exhausted') {
        $sql .= ' AND s.revoked_at IS NULL AND (s.expires_at IS NULL OR s.expires_at > NOW())
                  AND s.max_views IS NOT NULL AND s.max_views > 0 AND s.views >= s.max_views';
    } else {
        $sql .= ' AND s.revoked_at IS NULL AND (s.expires_at IS NULL OR s.expires_at > NOW())
                  AND NOT (s.max_views IS NOT NULL AND s.max_views > 0 AND s.views >= s.max_views)';
    }
}
$countSql = preg_replace('/^SELECT .*? FROM share_links/s', 'SELECT COUNT(*) FROM share_links', $sql);
$countSql = preg_replace('/ ORDER BY .*$/s', '', $countSql);
$st = $pdo->prepare($countSql);
$st->execute($params);
$total = (int)$st->fetchColumn();
$page = max(1, (int)($_GET['p'] ?? 1));
$per = 60;
$pages = max(1, (int)ceil($total / $per));
$page = min($page, $pages);
$sql .= ' ORDER BY s.id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per);
$st = $pdo->prepare($sql);
$st->execute($params);
$links = $st->fetchAll();

$docTitle = '';
$docDeleted = false;
if ($docId > 0) {
    $st = $pdo->prepare('SELECT title, deleted_at FROM documents WHERE id = ?');
    $st->execute([$docId]);
    $doc = $st->fetch();
    $docTitle = (string)($doc['title'] ?? '');
    $docDeleted = !empty($doc['deleted_at']);
}

admin_header('分享链接', 'shares', $docId > 0 ? '文档 #' . $docId : '全站');
?>

<div class="adm-toolbar">
    <form class="adm-search" method="get" action="shares.php">
        <?php if ($docId > 0): ?><input type="hidden" name="doc" value="<?= (int)$docId ?>"><?php endif; ?>
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="搜索文档标题 / 作者 / 备注 / token…">
        <button class="adm-btn adm-btn-sm" type="submit">搜索</button>
    </form>
    <form method="get" action="shares.php">
        <?php if ($docId > 0): ?><input type="hidden" name="doc" value="<?= (int)$docId ?>"><?php endif; ?>
        <input type="hidden" name="q" value="<?= e($q) ?>">
        <select class="adm-select" name="status" onchange="this.form.submit()">
            <option value="">全部状态</option>
            <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>生效中</option>
            <option value="revoked"<?= $status === 'revoked' ? ' selected' : '' ?>>已吊销</option>
            <option value="expired"<?= $status === 'expired' ? ' selected' : '' ?>>已过期</option>
            <option value="exhausted"<?= $status === 'exhausted' ? ' selected' : '' ?>>次数用完</option>
        </select>
    </form>
    <?php if ($docId > 0): ?>
        <span class="adm-badge is-info">文档 #<?= (int)$docId ?>：<?= e($docTitle ?: '已删除') ?></span>
        <a class="adm-btn adm-btn-sm" href="shares.php">看全部链接</a>
    <?php endif; ?>
    <span class="adm-badge is-info">共 <?= (int)$total ?> 条</span>
</div>

<?php if ($docId > 0): ?>
<section class="adm-card">
    <div class="adm-card-head">
        <div><h2>新建分享链接</h2><p><?= $docDeleted ? '这篇文档在回收站，先还原后才能分享。' : '为《' . e($docTitle ?: '未命名文档') . '》生成一条新的只读链接' ?></p></div>
    </div>
    <?php if (!$docDeleted): ?>
    <div class="adm-card-body">
        <form method="post" class="adm-form" style="max-width:none">
            <?= admin_csrf_input() ?>
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="doc" value="<?= (int)$docId ?>">
            <div class="adm-form-row">
                <div class="adm-field">
                    <label>用途备注</label>
                    <input name="label" maxlength="40" placeholder="例：发给客户 A">
                </div>
                <div class="adm-field">
                    <label>链接权限</label>
                    <select name="role">
                        <option value="view" selected>只读</option>
                        <option value="comment">可评论</option>
                    </select>
                </div>
                <div class="adm-field">
                    <label>有效期</label>
                    <select name="days">
                        <option value="7" selected>7 天</option>
                        <option value="1">1 天</option>
                        <option value="30">30 天</option>
                        <option value="90">90 天</option>
                        <option value="0">永久</option>
                    </select>
                </div>
            </div>
            <div class="adm-form-row">
                <div class="adm-field">
                    <label>访问次数上限</label>
                    <input type="number" name="max_views" min="0" max="10000" value="0" placeholder="0 表示不限">
                    <p class="hint">0 表示不限次数。</p>
                </div>
                <div class="adm-field">
                    <label>访问密码（可选）</label>
                    <input name="password" maxlength="64" placeholder="至少 4 位，留空表示无密码">
                </div>
            </div>
            <button class="adm-btn adm-btn-primary" type="submit">创建分享链接</button>
        </form>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<section class="adm-card">
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead><tr><th>文档 / 备注</th><th class="col-sm-hide">作者</th><th>状态</th><th>访问</th><th>有效期</th><th class="col-sm-hide">最近访问</th><th style="text-align:right">操作</th></tr></thead>
            <tbody>
            <?php foreach ($links as $l): ?>
                <?php $stt = share_link_status($l); ?>
                <tr>
                    <td class="title-cell">
                        <strong><?= e($l['title'] ?: '未命名文档') ?></strong>
                        <small>#<?= (int)$l['doc_id'] ?> · <?= e($l['label'] ?: '无备注') ?> · <?= ($l['role'] ?? 'view') === 'comment' ? '可评论' : '只读' ?> · token <?= e(substr($l['token'], 0, 10)) ?>…<?= $l['has_password'] ? ' · 有密码' : '' ?></small>
                    </td>
                    <td class="col-sm-hide"><?= e($l['username']) ?></td>
                    <td>
                        <?php
                        $tone = $stt === 'active' ? 'ok' : ($stt === 'revoked' ? 'err' : 'warn');
                        echo admin_badge(share_status_label($stt), $tone);
                        if (!empty($l['deleted_at'])) echo ' ' . admin_badge('文档在回收站', 'warn');
                        ?>
                    </td>
                    <td class="num"><?= (int)$l['views'] ?><?= $l['max_views'] ? ' / ' . (int)$l['max_views'] : '' ?></td>
                    <td class="muted date-nowrap"><?= $l['expires_at'] ? e(date('Y-m-d H:i', strtotime($l['expires_at']))) : '永久' ?></td>
                    <td class="muted col-sm-hide"><?= $l['last_viewed_at'] ? e(human_time($l['last_viewed_at'])) : '还没人看' ?></td>
                    <td>
                        <div class="actions">
                            <a class="adm-btn adm-btn-sm" href="<?= e('../public.php?t=' . $l['token']) ?>" target="_blank" rel="noopener">打开</a>
                            <a class="adm-btn adm-btn-sm" href="share_views.php?link=<?= (int)$l['id'] ?>" title="查看这条链接的访问记录">记录 <?= (int)$l['views'] ?></a>
                            <?php if (empty($l['revoked_at'])): ?>
                                <form method="post" style="margin:0" onsubmit="return confirm('吊销这条分享链接？对方手里的地址会立刻失效。');"><?= admin_csrf_input() ?>
                                    <input type="hidden" name="action" value="revoke">
                                    <input type="hidden" name="link_id" value="<?= (int)$l['id'] ?>">
                                    <input type="hidden" name="doc" value="<?= (int)$l['doc_id'] ?>">
                                    <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">吊销</button>
                                </form>
                            <?php else: ?>
                                <span class="adm-badge">已吊销</span>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$links): ?><tr><td colspan="7" class="adm-empty"><span class="mark">链</span>没有匹配的分享链接</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pages > 1): ?>
        <div class="adm-pager" style="margin-top:16px">
            <span>第 <?= (int)$page ?> / <?= (int)$pages ?> 页</span>
            <?php
            $baseQuery = ['q' => $q, 'status' => $status];
            if ($docId > 0) $baseQuery['doc'] = $docId;
            if ($page > 1): ?><a class="adm-btn adm-btn-sm" href="shares.php?<?= e(http_build_query($baseQuery + ['p' => $page - 1])) ?>">上一页</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="adm-btn adm-btn-sm" href="shares.php?<?= e(http_build_query($baseQuery + ['p' => $page + 1])) ?>">下一页</a><?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
