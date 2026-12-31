<?php
/** 源文档所有者查看/处理建议稿。 */
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/suggestions.php';

$user = require_login();
$id = (int)($_GET['id'] ?? 0);
$doc = doc_get_for_user($id, $user);
if (!$doc) {
    http_response_code(404);
    exit('文档不存在或你没有访问权限。');
}
if (!doc_can_manage((string)$doc['role'])) {
    http_response_code(403);
    exit('只有源文档所有者可以处理建议稿。');
}

$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } else {
        $res = suggestion_decide((int)($_POST['suggestion_id'] ?? 0), $user, (string)($_POST['decision'] ?? ''), (string)($_POST['note'] ?? ''));
        if (!empty($res['ok'])) {
            $notice = $res['status'] === 'accepted' ? '已接受建议稿，正文已更新。' : '已驳回建议稿。';
        } else {
            $error = (string)($res['error'] ?? '处理失败');
        }
    }
}

$list = suggestion_list_for_source($id);
$csrf = csrf_token();
$initial = mb_substr((string)$user['username'], 0, 1, 'UTF-8');
$statusLabels = ['open' => '待处理', 'accepted' => '已接受', 'rejected' => '已驳回'];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(site_name()) ?> · 建议稿</title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>
<main class="page">
    <div class="page-head">
        <div>
            <a class="back-link" href="editor.php?id=<?= (int)$id ?>">← 返回文档</a>
            <h1 class="page-title">建议稿 · <?= e($doc['title']) ?></h1>
            <p class="page-sub">协作者基于当前正文另存的草稿。接受后会把草稿正文整体写回本文档，并保留一个历史版本；驳回不会改动正文。</p>
        </div>
    </div>

    <?php if ($error !== ''): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="alert alert-ok"><?= e($notice) ?></div><?php endif; ?>

    <?php if (!$list): ?>
        <div class="empty"><div class="big">✎</div><p>还没有建议稿。协作者在编辑器里点「建议稿」后会出现在这里。</p></div>
    <?php else: ?>
        <div class="suggest-list">
            <?php foreach ($list as $s): ?>
            <section class="panel suggest-card">
                <div class="panel-head">
                    <div>
                        <h2><?= e((string)($s['draft_title'] ?? '建议稿')) ?></h2>
                        <p class="hint"><?= e((string)($s['author_name'] ?? '同事')) ?> · <?= e(full_time((string)$s['created_at'])) ?> · <span class="badge<?= $s['status'] === 'open' ? ' warn' : ($s['status'] === 'accepted' ? ' ok' : '') ?>"><?= e($statusLabels[(string)$s['status']] ?? (string)$s['status']) ?></span></p>
                    </div>
                    <div class="head-actions">
                        <a class="btn btn-ghost btn-sm" href="suggestion_review.php?id=<?= (int)$s['id'] ?>">查看差异</a>
                        <a class="btn btn-ghost btn-sm" href="editor.php?id=<?= (int)$s['draft_doc_id'] ?>">打开草稿</a>
                    </div>
                </div>
                <?php if ($s['status'] === 'open'): ?>
                <form method="post" class="suggest-actions">
                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="suggestion_id" value="<?= (int)$s['id'] ?>">
                    <input type="text" name="note" maxlength="500" placeholder="处理意见（可选）">
                    <button class="btn btn-primary btn-sm" name="decision" value="accepted" type="submit">接受并写回</button>
                    <button class="btn btn-ghost btn-sm" name="decision" value="rejected" type="submit">驳回</button>
                </form>
                <?php elseif ($s['status'] === 'rejected' && !empty($s['note'])): ?>
                    <p class="muted">驳回意见：<?= e((string)$s['note']) ?></p>
                <?php elseif ($s['status'] === 'accepted' && !empty($s['note'])): ?>
                    <p class="muted">接受说明：<?= e((string)$s['note']) ?></p>
                <?php endif; ?>
            </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
