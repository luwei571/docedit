<?php
/**
 * 统一文档时间线：一页看完创建、文件、版本、评论、审阅、分享。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/timeline.php';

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

$role = (string)$doc['role'];
$canManage = doc_can_manage($role);
$canEdit = doc_can_edit($role);
$events = doc_timeline($doc, $canManage, 160);
$groups = timeline_group_by_day($events);
$reviewStatus = (string)($doc['review_status'] ?? 'draft');
$reviewLabel = doc_review_status_label($reviewStatus);
$reviewTone = doc_review_status_tone($reviewStatus);
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
$csrf = csrf_token();
$kindLabels = [
    'doc' => '文档',
    'file' => '文件',
    'version' => '版本',
    'comment' => '评论',
    'review' => '审阅',
    'share' => '分享',
];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>时间线 · <?= e($doc['title']) ?> · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>

<main class="page history-page">
    <div class="page-head">
        <div>
            <h1 class="page-title">文档时间线</h1>
            <p class="page-sub">
                <?= e($doc['title']) ?> · 作者 <?= e((string)($doc['owner_name'] ?? '')) ?> ·
                当前 <span class="review-badge is-<?= e($reviewTone) ?>"><span class="review-dot"></span><?= e($reviewLabel) ?></span>
            </p>
        </div>
        <div class="head-actions">
            <a class="btn btn-ghost" href="index.php">我的文档</a>
            <a class="btn btn-ghost" href="review_log.php?doc=<?= (int)$doc['id'] ?>">审阅记录</a>
            <a class="btn <?= $canEdit ? 'btn-primary' : 'btn-ghost' ?>" href="editor.php?id=<?= (int)$doc['id'] ?>">返回文档</a>
        </div>
    </div>

    <div class="history-note">
        这里把文档创建、文件上传与转换、正文版本、评论、审阅状态变更、分享链接合成一条时间线；数据直接来自现有表，没有另造事件记录。
        <?php if (!$canManage): ?>
            分享链接与访问统计只对所有者展示，你当前看到的是文档协作部分。
        <?php endif; ?>
    </div>

    <?php if (!$events): ?>
        <div class="empty">
            <div class="big">◷</div>
            <p>还没有可展示的事件。编辑、评论或改审阅状态后，这里会自动出现记录。</p>
        </div>
    <?php else: ?>
        <div class="timeline-summary">
            <span>共 <strong><?= count($events) ?></strong> 条事件</span>
            <span class="muted">最新在前 · 分享访问不展示 IP / UA</span>
        </div>
        <div class="timeline">
            <?php foreach ($groups as $day => $dayEvents): ?>
                <section class="timeline-day">
                    <h2 class="timeline-day-title">
                        <?= e($day) ?>
                        <span><?= e($day !== '未知日期' ? '周' . (['日','一','二','三','四','五','六'][(int)date('w', strtotime($day))] ?? '') . ' · ' : '') ?><?= count($dayEvents) ?> 条</span>
                    </h2>
                    <div class="timeline-list">
                        <?php foreach ($dayEvents as $ev): ?>
                            <article class="timeline-item is-<?= e((string)$ev['kind']) ?> is-tone-<?= e((string)$ev['tone']) ?>">
                                <span class="timeline-dot" aria-hidden="true"></span>
                                <time class="timeline-time" datetime="<?= e((string)$ev['at']) ?>" title="<?= e(full_time((string)$ev['at'])) ?>"><?= e(substr((string)$ev['at'], 11, 5)) ?></time>
                                <div class="timeline-card">
                                    <div class="timeline-card-head">
                                        <strong><?= e((string)$ev['title']) ?></strong>
                                        <span class="timeline-kind"><?= e($kindLabels[(string)$ev['kind']] ?? (string)$ev['kind']) ?></span>
                                    </div>
                                    <?php if (trim((string)$ev['detail']) !== ''): ?>
                                        <p class="timeline-detail"><?= e((string)$ev['detail']) ?></p>
                                    <?php endif; ?>
                                    <div class="timeline-meta">
                                        <?php if (trim((string)$ev['actor']) !== ''): ?><span><?= e((string)$ev['actor']) ?></span><?php endif; ?>
                                        <?php if (trim((string)$ev['link']) !== ''): ?><a href="<?= e((string)$ev['link']) ?>">查看</a><?php endif; ?>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
