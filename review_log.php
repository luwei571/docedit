<?php
/**
 * 审阅记录：独立于正文版本，记录每次手动改状态和自动回退。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/review.php';

$user = require_login();
$docId = (int)($_GET['doc'] ?? 0);
$doc = doc_get_for_user($docId, $user);
if (!$doc) {
    http_response_code(404);
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>文档不存在</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/style.css?v=<?= e(ASSET_VERSION) ?>"></head>
    <body><div class="auth-wrap"><div class="auth-card">
        <h1 class="auth-title">文档不存在</h1>
        <p class="auth-sub">它可能已被删除，或者当前账号没有查看权限。</p>
        <a class="btn btn-primary auth-submit" href="index.php">返回我的文档</a>
    </div></div></body></html>
    <?php
    exit;
}

$logs = doc_review_logs($docId, 200);
$reviewStatus = (string)($doc['review_status'] ?? 'draft');
$reviewLabel = doc_review_status_label($reviewStatus);
$reviewTone = doc_review_status_tone($reviewStatus);
$ownerName = (string)($doc['owner_name'] ?? '');
$canEdit = doc_can_edit($doc['role']);
$csrf = csrf_token();
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>审阅记录 · <?= e($doc['title']) ?> · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>

<main class="page history-page">
    <div class="page-head">
        <div>
            <h1 class="page-title">审阅记录</h1>
            <p class="page-sub">
                <?= e($doc['title']) ?><?= $ownerName !== '' ? ' · 作者 ' . e($ownerName) : '' ?> ·
                当前 <span class="review-badge is-<?= e($reviewTone) ?>"><span class="review-dot"></span><?= e($reviewLabel) ?></span>
            </p>
        </div>
        <div class="head-actions">
            <a class="btn btn-ghost" href="index.php">我的文档</a>
            <a class="btn btn-ghost" href="timeline.php?doc=<?= (int)$doc['id'] ?>">时间线</a>
            <a class="btn <?= $canEdit ? 'btn-primary' : 'btn-ghost' ?>" href="editor.php?id=<?= (int)$doc['id'] ?>">返回文档</a>
        </div>
    </div>

    <div class="history-note">
        这里只记审阅状态变化，不混在正文版本里。手动设置会留一条；新增未解决评论、重新打开评论、正文产生新版本或恢复历史版本时，
        如果文档原来是“已通过”，会自动退回并单独记一条。
    </div>

    <section class="history-card">
        <div class="history-card-head">
            <h2>状态变更</h2>
            <span class="muted">最近 <?= count($logs) ?> 条</span>
        </div>
        <div class="history-table-wrap">
            <table class="history-table review-log-table">
                <thead><tr><th>时间</th><th>变更</th><th>原因</th><th>操作人</th><th>审批意见</th><th>说明</th></tr></thead>
                <tbody>
                <?php foreach ($logs as $row): ?>
                    <tr>
                        <td class="muted"><?= e(full_time($row['created_at'])) ?></td>
                        <td>
                            <span class="review-log-from"><?= e($row['from_label']) ?></span>
                            <span class="review-log-arrow">→</span>
                            <span class="review-badge is-<?= e(doc_review_status_tone($row['to_status'])) ?>"><span class="review-dot"></span><?= e($row['to_label']) ?></span>
                        </td>
                        <td><?= e($row['reason_label']) ?></td>
                        <td><?= e($row['actor_name'] ?: '访客 / 系统') ?></td>
                        <td class="review-log-note"><?= trim((string)($row['note'] ?? '')) !== '' ? e((string)$row['note']) : '<span class="muted">—</span>' ?></td>
                        <td class="muted"><?= e((string)($row['detail'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$logs): ?><tr><td colspan="6" class="history-empty muted">还没有审阅状态变更记录。</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
</body>
</html>
