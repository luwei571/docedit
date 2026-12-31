<?php
/**
 * 待办工作台：把“等我审批 / 等别人审批 / 提到我的评论 / 快过期分享”收到一页。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/review.php';
require_once __DIR__ . '/lib/comments.php';

$user = require_login();
$uid = (int)$user['id'];

$assignments = [];
$stmt = db()->prepare(
    'SELECT d.id, d.title, d.review_due_at, d.review_status_at, d.user_id, u.username AS owner_name
     FROM documents d JOIN users u ON u.id = d.user_id
     WHERE d.deleted_at IS NULL AND d.review_status = "in_review" AND d.review_assignee_id = ?
     ORDER BY (d.review_due_at IS NULL), d.review_due_at ASC, d.review_status_at DESC
     LIMIT 20'
);
$stmt->execute([$uid]);
$assignments = $stmt->fetchAll();

$waiting = [];
$stmt = db()->prepare(
    'SELECT d.id, d.title, d.review_due_at, d.review_status_at, d.review_assignee_id, u.username AS assignee_name
     FROM documents d LEFT JOIN users u ON u.id = d.review_assignee_id
     WHERE d.deleted_at IS NULL AND d.review_status = "in_review" AND d.user_id = ?
       AND (d.review_assignee_id IS NULL OR d.review_assignee_id <> ?)
     ORDER BY (d.review_due_at IS NULL), d.review_due_at ASC, d.review_status_at DESC
     LIMIT 20'
);
$stmt->execute([$uid, $uid]);
$waiting = $stmt->fetchAll();

$mentions = [];
$stmt = db()->prepare(
    'SELECT c.id, c.doc_id, c.body, c.created_at, u.username, d.title
     FROM doc_comments c
     JOIN documents d ON d.id = c.doc_id
     JOIN users u ON u.id = c.user_id
     WHERE c.resolved_at IS NULL AND c.user_id <> ? AND c.body LIKE ?
       AND c.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
       AND d.deleted_at IS NULL
     ORDER BY c.id DESC LIMIT 30'
);
$stmt->execute([$uid, '%@' . $user['username'] . '%']);
foreach ($stmt->fetchAll() as $row) {
    if (doc_get_for_user((int)$row['doc_id'], $user)) {
        $mentions[] = $row;
    }
}

$expiring = [];
$stmt = db()->prepare(
    'SELECT s.id, s.doc_id, s.label, s.expires_at, d.title
     FROM share_links s JOIN documents d ON d.id = s.doc_id
     WHERE d.user_id = ? AND d.deleted_at IS NULL AND s.revoked_at IS NULL
       AND s.expires_at IS NOT NULL AND s.expires_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 7 DAY)
     ORDER BY s.expires_at ASC LIMIT 12'
);
$stmt->execute([$uid]);
$expiring = $stmt->fetchAll();

$drafts = [];
$stmt = db()->prepare(
    'SELECT id, title, updated_at FROM documents
     WHERE user_id = ? AND deleted_at IS NULL AND review_status = "draft" AND kind = "note"
     ORDER BY updated_at DESC LIMIT 6'
);
$stmt->execute([$uid]);
$drafts = $stmt->fetchAll();

$shared = docs_list($uid, 'shared', 0, '', 1, 8)['rows'];

$today = date('Y-m-d');
$dueClass = static function (?string $due) use ($today): string {
    if (!$due) return '';
    $date = substr($due, 0, 10);
    if ($date < $today) return ' is-overdue';
    if ($date === $today) return ' is-today';
    return '';
};
$todoCount = count($assignments) + count($waiting);

$unread = notification_unread_count($uid);
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>待办工作台 · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'workbench', ['todo' => $todoCount, 'unread' => $unread]); ?>

<main class="page workbench-page">
    <div class="page-head">
        <div>
            <h1 class="page-title">待办工作台</h1>
            <p class="page-sub">待你审批 <?= count($assignments) ?> 篇，等你推进 <?= count($waiting) ?> 篇，提到你 <?= count($mentions) ?> 条。</p>
        </div>
        <a class="btn btn-ghost btn-sm" href="index.php">回文档列表</a>
    </div>

    <section class="workbench-stats">
        <div class="stat-card"><span class="stat-num"><?= count($assignments) ?></span><span class="stat-label">待我审批</span></div>
        <div class="stat-card"><span class="stat-num"><?= count($waiting) ?></span><span class="stat-label">等别人审批</span></div>
        <div class="stat-card"><span class="stat-num"><?= count($mentions) ?></span><span class="stat-label">提到我的评论</span></div>
        <div class="stat-card"><span class="stat-num"><?= count($expiring) ?></span><span class="stat-label">7 天内到期分享</span></div>
    </section>

    <section class="workbench-section">
        <div class="section-head"><h2>待我审批</h2><span class="section-sub">指派给你、还没给结论的文档</span></div>
        <?php if (!$assignments): ?>
            <div class="empty compact"><p>没有待你审批的文档。别人指派你之后会出现在这里，也会收到通知。</p></div>
        <?php else: ?>
            <div class="todo-list">
                <?php foreach ($assignments as $row): ?>
                    <a class="todo-row" href="editor.php?id=<?= (int)$row['id'] ?>">
                        <div class="todo-main">
                            <strong><?= e($row['title']) ?></strong>
                            <span class="todo-meta">来自 <?= e($row['owner_name']) ?> · <?= e(human_time((string)$row['review_status_at'])) ?>进入审阅</span>
                        </div>
                        <span class="due-badge<?= $dueClass((string)$row['review_due_at']) ?>"><?= $row['review_due_at'] ? '截止 ' . e(substr((string)$row['review_due_at'], 0, 16)) : '未设截止' ?></span>
                        <span class="todo-go">去审批 →</span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="workbench-section">
        <div class="section-head"><h2>等别人审批</h2><span class="section-sub">你推进“审阅中”、但还没拿到结论的文档</span></div>
        <?php if (!$waiting): ?>
            <div class="empty compact"><p>没有等待中的文档。需要同事给结论时，在编辑器里指派审批人。</p></div>
        <?php else: ?>
            <div class="todo-list">
                <?php foreach ($waiting as $row): ?>
                    <a class="todo-row" href="editor.php?id=<?= (int)$row['id'] ?>">
                        <div class="todo-main">
                            <strong><?= e($row['title']) ?></strong>
                            <span class="todo-meta"><?= $row['assignee_name'] ? '审批人 ' . e($row['assignee_name']) : '还没指派审批人' ?> · <?= e(human_time((string)$row['review_status_at'])) ?>进入审阅</span>
                        </div>
                        <span class="due-badge<?= $dueClass((string)$row['review_due_at']) ?>"><?= $row['review_due_at'] ? '截止 ' . e(substr((string)$row['review_due_at'], 0, 16)) : '未设截止' ?></span>
                        <span class="todo-go">查看 →</span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="workbench-section">
        <div class="section-head"><h2>提到我的评论</h2><span class="section-sub">近 30 天未解决、正文里有 @<?= e($user['username']) ?> 的评论</span></div>
        <?php if (!$mentions): ?>
            <div class="empty compact"><p>没有提到你的未解决评论。</p></div>
        <?php else: ?>
            <div class="todo-list">
                <?php foreach ($mentions as $row): ?>
                    <a class="todo-row" href="timeline.php?doc=<?= (int)$row['doc_id'] ?>">
                        <div class="todo-main">
                            <strong><?= e($row['title']) ?></strong>
                            <span class="todo-meta"><?= e($row['username']) ?>：<?= e(mb_substr((string)$row['body'], 0, 80, 'UTF-8')) ?></span>
                        </div>
                        <span class="todo-meta"><?= e(human_time((string)$row['created_at'])) ?></span>
                        <span class="todo-go">看时间线 →</span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <div class="workbench-grid">
        <section class="workbench-section">
            <div class="section-head"><h2>共享给我的最近更新</h2><a class="section-more" href="index.php?scope=shared">全部 →</a></div>
            <?php if (!$shared): ?>
                <div class="empty compact"><p>还没有共享给你的文档。</p></div>
            <?php else: ?>
                <div class="mini-doc-list">
                    <?php foreach ($shared as $row): ?>
                        <a class="mini-doc-row" href="editor.php?id=<?= (int)$row['id'] ?>">
                            <span class="mini-doc-title"><?= e($row['title']) ?></span>
                            <span class="mini-doc-meta"><?= e($row['owner_name']) ?> · <?= e(human_time((string)$row['updated_at'])) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="workbench-section">
            <div class="section-head"><h2>7 天内到期分享</h2></div>
            <?php if (!$expiring): ?>
                <div class="empty compact"><p>没有快到期的外部分享链接。</p></div>
            <?php else: ?>
                <div class="mini-doc-list">
                    <?php foreach ($expiring as $row): ?>
                        <a class="mini-doc-row" href="editor.php?id=<?= (int)$row['doc_id'] ?>">
                            <span class="mini-doc-title"><?= e($row['title']) ?></span>
                            <span class="mini-doc-meta"><?= $row['label'] ? e($row['label']) . ' · ' : '' ?>到期 <?= e(substr((string)$row['expires_at'], 0, 16)) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <section class="workbench-section">
        <div class="section-head"><h2>我的草稿</h2><span class="section-sub">最近更新、还没进入审阅的文档</span></div>
        <?php if (!$drafts): ?>
            <div class="empty compact"><p>没有草稿。</p></div>
        <?php else: ?>
            <div class="mini-doc-list">
                <?php foreach ($drafts as $row): ?>
                    <a class="mini-doc-row" href="editor.php?id=<?= (int)$row['id'] ?>">
                        <span class="mini-doc-title"><?= e($row['title']) ?></span>
                        <span class="mini-doc-meta">更新于 <?= e(human_time((string)$row['updated_at'])) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
