<?php
/** 审批链配置：所有者按顺序添加审批人；审批人在编辑器里逐级通过/驳回。 */
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/approval.php';

$user = require_login();
$id = (int)($_GET['id'] ?? 0);
$doc = doc_get_for_user($id, $user);
if (!$doc) {
    http_response_code(404);
    exit('文档不存在或你没有访问权限。');
}
if (!doc_can_manage((string)$doc['role'])) {
    http_response_code(403);
    exit('只有文档所有者可以配置审批链。');
}

$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'replace') {
            $ids = [];
            $dues = [];
            foreach ((array)($_POST['assignee_ids'] ?? []) as $i => $raw) {
                $uid = (int)$raw;
                if ($uid <= 0) continue;
                $ids[] = $uid;
                $dues[] = (string)($_POST['dues'][$i] ?? '');
            }
            $res = approval_chain_replace($id, $ids, $dues, (int)$user['id'], (string)($_POST['note'] ?? ''));
            if (!empty($res['ok'])) {
                redirect('doc_approval.php?id=' . $id . '&saved=1');
            }
            $error = (string)($res['error'] ?? '保存失败');
        } elseif ($action === 'remind') {
            $res = approval_remind($id, (int)$user['id']);
            if (!empty($res['ok'])) {
                $notice = '已催办：' . (string)($res['assignee'] ?? '当前审批人');
            } else {
                $error = (string)($res['error'] ?? '催办失败');
            }
        }
    }
}
if (!empty($_GET['saved'])) $notice = '审批链已保存，文档进入审阅中。';

$stmt = db()->prepare('SELECT id, username FROM users WHERE disabled_at IS NULL ORDER BY username LIMIT 100');
$stmt->execute();
$users = $stmt->fetchAll();
$steps = approval_steps($id);
$current = approval_current_step($id);
$csrf = csrf_token();
$initial = mb_substr((string)$user['username'], 0, 1, 'UTF-8');
$statusLabels = ['pending' => '待审批', 'approved' => '已通过', 'rejected' => '已驳回', 'skipped' => '已跳过'];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(site_name()) ?> · 审批链</title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>
<main class="page">
    <div class="page-head">
        <div>
            <a class="back-link" href="editor.php?id=<?= (int)$id ?>">← 返回文档</a>
            <h1 class="page-title">审批链 · <?= e($doc['title']) ?></h1>
            <p class="page-sub">按顺序逐级审批：上一级通过后才会通知下一级；任何一级驳回都会结束本次审批。最多 20 级。</p>
        </div>
    </div>

    <?php if ($error !== ''): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="alert alert-ok"><?= e($notice) ?></div><?php endif; ?>

    <section class="panel">
        <div class="panel-head"><h2>当前审批链</h2><?php if ($current): ?>
            <form method="post" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="remind">
                <button class="btn btn-ghost btn-sm" type="submit">催办当前审批人</button>
            </form>
        <?php endif; ?></div>
        <?php if (!$steps): ?>
            <div class="empty compact"><p>还没有配置审批链。用下面的表单添加审批人，文档会自动进入「审阅中」。</p></div>
        <?php else: ?>
            <div class="table-wrap"><table class="data-table">
                <thead><tr><th>顺序</th><th>审批人</th><th>状态</th><th>截止</th><th>意见 / 操作时间</th></tr></thead>
                <tbody>
                <?php foreach ($steps as $s): ?>
                    <tr>
                        <td><?= (int)$s['step_no'] ?></td>
                        <td><?= e((string)($s['username'] ?? '（已删除账号）')) ?><?= (int)($s['assignee_id'] ?? 0) === (int)($current['assignee_id'] ?? 0) && $s['status'] === 'pending' ? ' <span class="badge ok">当前</span>' : '' ?></td>
                        <td><?= e($statusLabels[(string)$s['status']] ?? (string)$s['status']) ?></td>
                        <td><?= $s['due_at'] ? e(full_time((string)$s['due_at'])) : '—' ?></td>
                        <td><?= $s['note'] ? e((string)$s['note']) : '—' ?><?= $s['acted_at'] ? '<br><span class="muted">' . e(full_time((string)$s['acted_at'])) . '</span>' : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <div class="panel-head"><h2>配置 / 替换审批链</h2><span class="hint">保存后会覆盖旧的审批链，并从第一级重新开始。</span></div>
        <form method="post" id="chain-form">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="replace">
            <div id="chain-rows">
                <?php for ($i = 0; $i < 3; $i++): ?>
                <div class="chain-row">
                    <span class="chain-index"><?= $i + 1 ?></span>
                    <select name="assignee_ids[]">
                        <option value="0">选择审批人</option>
                        <?php foreach ($users as $u): ?><option value="<?= (int)$u['id'] ?>"><?= e($u['username']) ?></option><?php endforeach; ?>
                    </select>
                    <input type="date" name="dues[]" title="截止日期（可选）">
                    <button class="btn btn-ghost btn-sm chain-remove" type="button">移除</button>
                </div>
                <?php endfor; ?>
            </div>
            <div class="form-actions">
                <button class="btn btn-ghost btn-sm" type="button" id="chain-add">+ 添加一级</button>
                <button class="btn btn-primary" type="submit">保存审批链</button>
            </div>
            <label class="field"><span>发起说明（可选，会写进审阅记录）</span><textarea name="note" rows="2" maxlength="1000"></textarea></label>
        </form>
    </section>
</main>
<script>
(function () {
  var rows = document.getElementById('chain-rows');
  var add = document.getElementById('chain-add');
  if (!rows || !add) return;
  function renumber() {
    Array.prototype.forEach.call(rows.querySelectorAll('.chain-index'), function (el, i) { el.textContent = i + 1; });
  }
  add.addEventListener('click', function () {
    if (rows.querySelectorAll('.chain-row').length >= 20) return;
    var row = rows.querySelector('.chain-row');
    var clone = row.cloneNode(true);
    clone.querySelector('select').value = '0';
    clone.querySelector('input[type=date]').value = '';
    rows.appendChild(clone);
    renumber();
  });
  rows.addEventListener('click', function (e) {
    if (!e.target.classList.contains('chain-remove')) return;
    if (rows.querySelectorAll('.chain-row').length <= 1) return;
    e.target.closest('.chain-row').remove();
    renumber();
  });
})();
</script>
</body>
</html>
