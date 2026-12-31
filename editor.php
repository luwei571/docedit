<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/share.php';
require_once __DIR__ . '/lib/collab.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/comments.php';
require_once __DIR__ . '/lib/review.php';
require_once __DIR__ . '/lib/pdf.php';
require_once __DIR__ . '/lib/views.php';
require_once __DIR__ . '/lib/suggestions.php';

$user = require_login();
$id   = (int)($_GET['id'] ?? 0);
$isAdmin = is_admin($user);

$doc = doc_get_for_user($id, $user);
if (!$doc) {
    http_response_code(404);
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>文档不存在</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>"></head>
    <body><div class="auth-wrap"><div class="auth-card">
        <h1 class="auth-title">文档不存在</h1>
        <p class="auth-sub">它可能已被删除，或者当前账号没有被邀请协作。</p>
        <a class="btn btn-primary auth-submit" href="index.php">返回我的文档</a>
    </div></div></body></html>
    <?php
    exit;
}

if ((string)($doc['kind'] ?? 'note') === 'file' && (int)($doc['primary_file_id'] ?? 0) > 0) {
    redirect('file.php?id=' . (int)$doc['primary_file_id']);
}
$suggestionMeta = suggestion_for_draft($id);

doc_touch_visit($id, (int)$user['id']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    doc_view_log($id, (int)$user['id']);
}
$role = (string)$doc['role'];
$ownerUserId = (int)($doc['user_id'] ?? 0);
$canEdit = doc_can_edit($role);
$canComment = doc_can_comment($role);
$canManage = doc_can_manage($role);
$reviewStatus = (string)($doc['review_status'] ?? 'draft');
$reviewLabel = doc_review_status_label($reviewStatus);
$reviewTone = doc_review_status_tone($reviewStatus);
$reviewAt = (string)($doc['review_status_at'] ?? '');
$reviewStatuses = doc_review_statuses();
$reviewAssignee = doc_review_assignee((int)$doc['id']);
$assigneeId = (int)($doc['review_assignee_id'] ?? 0);
$assigneeName = (string)($reviewAssignee['username'] ?? '');
$reviewDueAt = (string)($doc['review_due_at'] ?? '');
$isAssignee = $assigneeId > 0 && $assigneeId === (int)$user['id'];
$locked = doc_review_is_approved($reviewStatus);
$canWrite = $canEdit && !$locked;
$docTags = (string)($doc['tags'] ?? '');
$coverTones = [
    'sand' => '沙色', 'mint' => '薄荷', 'sky' => '天蓝', 'rose' => '玫瑰', 'slate' => '石板', 'amber' => '琥珀',
];
$coverTone = (string)($doc['cover_tone'] ?? 'sand');
if (!isset($coverTones[$coverTone])) $coverTone = 'sand';
$isPinned = !empty($doc['pinned_at']);

// 权限摘要：所有者看成员构成与有效分享；其他角色只看到自己的权限，不泄露成员名单。
$memberRows = $canManage ? doc_members_for_doc((int)$doc['id']) : [];
$stmt = db()->prepare('SELECT COUNT(*) FROM doc_attachments WHERE doc_id = ?');
$stmt->execute([(int)$doc['id']]);
$attachmentCount = (int)$stmt->fetchColumn();
$suggestionCount = 0;
if ($canManage) {
    $stmt = db()->prepare("SELECT COUNT(*) FROM doc_suggestions WHERE source_doc_id = ? AND status = 'open'");
    $stmt->execute([(int)$doc['id']]);
    $suggestionCount = (int)$stmt->fetchColumn();
}
$assignableUsers = [];
if ($canManage) {
    $stmt = db()->prepare('SELECT id, username FROM users WHERE disabled_at IS NULL ORDER BY username LIMIT 100');
    $stmt->execute();
    $assignableUsers = $stmt->fetchAll();
}
$memberCounts = ['editor' => 0, 'commenter' => 0, 'viewer' => 0];
foreach ($memberRows as $m) {
    $r = (string)($m['role'] ?? '');
    if (isset($memberCounts[$r])) {
        $memberCounts[$r]++;
    }
}
$memberBreakdownParts = [];
foreach (['editor' => '可编辑', 'commenter' => '可评论', 'viewer' => '只读'] as $r => $label) {
    if ($memberCounts[$r] > 0) {
        $memberBreakdownParts[] = $memberCounts[$r] . ' ' . $label;
    }
}
$memberBreakdown = implode(' / ', $memberBreakdownParts);
$permissionSummary = ($isAdmin && $ownerUserId !== (int)$user['id'])
    ? '你是管理员：按所有者权限处理，可编辑正文、管理成员、创建分享链接'
    : doc_role_summary($role);

$csrf    = csrf_token();
$content = sanitize_html($doc['content']);
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
$ownerName = (string)($doc['owner_name'] ?? '');
$unread = notification_unread_count((int)$user['id']);
$myFolders = folder_list((int)$user['id']);
$commentRows = $canComment ? comment_list((int)$doc['id']) : [];
$commentCount = count(array_filter($commentRows, static fn(array $c): bool => empty($c['resolved'])));

// 新文档存 JSON（真源），老文档仍是 HTML：两种都能交给编辑器
$docJson = null;
if (($doc['doc_format'] ?? '') === 'json' && !empty($doc['content_json'])) {
    $decoded = json_decode($doc['content_json'], true);
    if (is_array($decoded) && isset($decoded['type'])) {
        $docJson = $decoded;
    }
}
$initialContent = $docJson ?? $content;

$shareLinks  = [];
foreach (share_links_for_doc((int)$doc['id']) as $row) {
    $shareLinks[] = share_link_view($row);
}
$activeLinks = array_values(array_filter($shareLinks, function ($l) { return $l['status'] === 'active'; }));
$shareEnabled = count($activeLinks) > 0;

// 「转成可编辑」时的来源 docx：还在的话，导出可以拿它当模板
$sourceFileId = (int)($doc['source_file_id'] ?? 0);
$templateName = '';
$templateAnchor = '';
if ($sourceFileId > 0) {
    require_once __DIR__ . '/lib/files.php';
    $srcFile = file_get($sourceFileId, (int)$doc['user_id']);
    if (!$srcFile && $isAdmin) {
        $srcFile = file_get_any($sourceFileId);
    }
    if ($srcFile && file_can_edit_doc($srcFile) && is_file(file_edit_abs($srcFile))) {
        $templateName = (string)$srcFile['name'];
        require_once __DIR__ . '/lib/docx.php';
        $templateAnchor = docx_template_anchor(file_edit_abs($srcFile));
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($doc['title']) ?> · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body class="editor-body" data-role="<?= e($role) ?>">
<?php site_topbar($user, $csrf, 'docs', ['unread' => $unread]); ?>
<header class="editor-topbar">
    <a class="back-link" href="index.php">← 我的文档</a>
    <?php if ($isAdmin && $ownerUserId !== (int)$user['id']): ?>
        <span class="admin-doc-badge" title="管理员正在打开其他账号的文档">管理员 · 作者 <?= e($ownerName) ?></span>
    <?php elseif ($role !== 'owner'): ?>
        <span class="role-badge role-<?= e($role) ?>" title="你在这篇文档里的角色"><?= e($doc['role_label']) ?> · 作者 <?= e($ownerName) ?></span>
    <?php endif; ?>
    <input class="title-input" id="doc-title" value="<?= e($doc['title']) ?>" maxlength="<?= (int)TITLE_MAX ?>" placeholder="无标题"<?= $canWrite ? '' : ' readonly' ?>>
    <details class="doc-properties" id="doc-properties">
    <summary class="doc-properties-summary" aria-controls="doc-properties-body">
        <span class="doc-properties-title">文档信息</span>
        <span class="menu-caret">▾</span>
    </summary>
    <div class="doc-properties-body" id="doc-properties-body">
        <div class="doc-prop-status-row">
            <div class="doc-prop-status">
                <span>创建于 <?= e(full_time($doc['created_at'])) ?></span>
                <span id="meta-updated">更新于 <?= e(full_time($doc['updated_at'])) ?></span>
                <?php if ($suggestionMeta): ?>
                    <span class="review-badge is-warn" title="这是《<?= e((string)$suggestionMeta['source_title']) ?>》的建议稿">建议稿 · 源文档 #<?= (int)$suggestionMeta['source_doc_id'] ?></span>
                <?php endif; ?>
                <span class="review-badge is-<?= e($reviewTone) ?>" id="review-badge" title="审阅状态：<?= e($reviewLabel) ?><?= $reviewAt !== '' ? '，更新于 ' . e(full_time($reviewAt)) : '' ?>"><span class="review-dot"></span><span id="review-badge-text"><?= e($reviewLabel) ?></span></span>
                <?php if ($canManage): ?>
                <label class="review-pick" title="修改审阅状态；只有所有者可以改">
                    <span>审阅</span>
                    <select id="review-status" data-current="<?= e($reviewStatus) ?>" data-tone="<?= e($reviewTone) ?>">
                        <?php foreach ($reviewStatuses as $key => $label): ?>
                            <option value="<?= e($key) ?>"<?= $reviewStatus === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="review-time" id="review-status-time"><?= $reviewAt !== '' ? e(human_time($reviewAt)) : '尚未变更' ?></span>
                </label>
                <?php endif; ?>
            </div>
            <?php if ($canManage || $isAssignee): ?>
            <label class="review-note-wrap" title="审批意见会跟这次状态变更一起写进审阅记录">
                <span>意见</span>
                <input type="text" id="review-note" class="review-note-input" maxlength="1000" placeholder="<?= $isAssignee && !$canManage ? '通过/驳回时附一句意见（可选）' : '审批意见（可选，随状态一起记录）' ?>">
            </label>
            <?php endif; ?>
            <?php if ($canManage): ?>
            <div class="review-assign" title="把文档指派给一位同事审批，并设置截止时间">
                <span class="review-assign-label">指派</span>
                <select id="review-assignee">
                    <option value="0">选择审批人</option>
                    <?php foreach ($assignableUsers as $u): ?>
                        <option value="<?= (int)$u['id'] ?>"<?= $assigneeId === (int)$u['id'] ? ' selected' : '' ?>><?= e($u['username']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="date" id="review-due" value="<?= e(substr($reviewDueAt, 0, 10)) ?>" title="截止日期（可选）">
                <button class="btn btn-ghost btn-sm" type="button" id="review-assign-btn">指派</button>
                <?php if ($assigneeName !== ''): ?>
                    <span class="review-assign-current">当前：<?= e($assigneeName) ?><?= $reviewDueAt !== '' ? ' · 截止 ' . e(substr($reviewDueAt, 0, 16)) : '' ?></span>
                <?php endif; ?>
                <a class="btn btn-ghost btn-sm" href="doc_approval.php?id=<?= (int)$doc['id'] ?>">审批链</a>
            </div>
            <?php elseif ($isAssignee): ?>
            <div class="review-approve" title="你是这篇文档的审批人">
                <span class="review-approve-label">待你审批<?= $reviewDueAt !== '' ? ' · 截止 ' . e(substr($reviewDueAt, 0, 16)) : '' ?></span>
                <button class="btn btn-primary btn-sm" type="button" data-review-approve="approved">通过</button>
                <button class="btn btn-ghost btn-sm" type="button" data-review-approve="rejected">驳回</button>
            </div>
            <?php endif; ?>
        </div>
        <div class="doc-prop-org-row">
            <?php if ($canManage): ?>
            <form class="doc-folder-form" method="post" action="folders.php" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="move_doc">
                <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
                <select name="folder_id" onchange="this.form.submit()" title="移动到文件夹">
                    <option value="0"<?= empty($doc['folder_id']) ? ' selected' : '' ?>>未分类</option>
                    <?php foreach ($myFolders as $f): ?>
                        <option value="<?= (int)$f['id'] ?>"<?= (int)$doc['folder_id'] === (int)$f['id'] ? ' selected' : '' ?>><?= e($f['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php endif; ?>
            <?php if ($canEdit): ?>
            <div class="doc-meta-extra">
                <label class="doc-tag-field" title="逗号分隔，最多 12 个；用于列表筛选">
                    <span>标签</span>
                    <input type="text" id="doc-tags" value="<?= e($docTags) ?>" maxlength="200" placeholder="项目, 会议, 定稿">
                </label>
                <label class="doc-cover-field" title="列表卡片的封面色">
                    <span>封面</span>
                    <select id="doc-cover">
                        <?php foreach ($coverTones as $key => $label): ?>
                            <option value="<?= e($key) ?>"<?= $coverTone === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="btn btn-ghost btn-sm" type="button" id="doc-meta-save">保存标签</button>
                <?php if ($canManage): ?>
                <label class="doc-pin-field" title="置顶后排在文档列表最前面">
                    <input type="checkbox" id="doc-pinned"<?= $isPinned ? ' checked' : '' ?>>
                    <span>置顶</span>
                </label>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="permission-strip">
            <span class="perm-label">权限</span>
            <span><?= e($permissionSummary) ?></span>
            <?php if ($canManage): ?>
                <span class="perm-sep">·</span>
                <span>协作 <?= count($memberRows) ?> 人<?= count($memberRows) > 0 ? '（' . e($memberBreakdown) . '）' : '' ?></span>
                <span class="perm-sep">·</span>
                <span>有效分享 <?= count($activeLinks) ?> 条</span>
            <?php endif; ?>
            <a class="perm-log-link" href="review_log.php?doc=<?= (int)$doc['id'] ?>">审阅记录 →</a>
        </div>
    </div>
</details>
<span class="collab-state" id="collab-state" data-state="<?= $canWrite ? 'connecting' : 'readonly' ?>" title="<?= $canWrite ? '协同编辑连接状态' : ($locked ? '已通过审阅，正文锁定' : '只读浏览，不连接协同写通道') ?>"><?= $canWrite ? '协同连接中' : ($locked ? '已通过锁定' : '只读浏览') ?></span>
    <span class="save-state" id="save-state" data-state="saved"><span class="save-dot"></span><span id="save-text"><?= $canWrite ? '已保存' : ($locked ? '已通过锁定' : '只读') ?></span></span>
    <?php if ($templateName !== '' && $canEdit): ?>
    <label class="tpl-toggle" title="用原文件「<?= e($templateName) ?>」的页眉页脚、页面设置当模板，只替换 <?= $templateAnchor === '' ? '整篇正文' : '{{正文}} 锚点' ?>">
        <input type="checkbox" id="export-tpl" checked>
        <span>套原模板</span>
    </label>
    <?php if ($templateAnchor === ''): ?>
    <span class="tpl-hint" title="在模板正文里单独放一段 {{正文}}，导出时只替换这一段，封面、目录、落款就能保留">未找到 {{正文}} 锚点，将整篇替换</span>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($canComment): ?>
    <button class="btn btn-ghost btn-sm panel-toggle" id="comments-toggle" type="button" title="评论">评论 <span class="panel-count" id="comment-count"><?= (int)$commentCount ?></span></button>
    <?php endif; ?>
    <button class="btn btn-ghost btn-sm panel-toggle" id="outline-toggle" type="button" title="文档大纲">大纲</button>
    <button class="btn btn-ghost btn-sm panel-toggle" id="find-toggle" type="button" title="查找替换（Ctrl+F）">查找</button>

    <?php if ($canManage || $canComment): ?>
    <details class="action-menu" data-menu="collab">
        <summary class="btn btn-ghost btn-sm">协作 <span class="menu-caret">▾</span></summary>
        <div class="action-menu-list">
            <?php if ($canManage): ?>
            <button class="menu-item" id="members-btn" type="button">协作成员</button>
            <a class="menu-item" href="doc_suggestions.php?id=<?= (int)$doc['id'] ?>" title="查看协作者提交的建议稿">建议稿<?= $suggestionCount > 0 ? ' · ' . (int)$suggestionCount : '' ?></a>
            <a class="menu-item" href="doc_insights.php?id=<?= (int)$doc['id'] ?>" title="谁看过、公开分享访问统计">阅读回执</a>
            <?php elseif ($canComment): ?>
            <form method="post" action="suggestion_create.php">
                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
                <button class="menu-item" type="submit" title="复制当前正文为你的草稿，改完由所有者接受或驳回">提交建议稿</button>
            </form>
            <?php endif; ?>
        </div>
    </details>
    <?php endif; ?>

    <details class="action-menu" data-menu="export">
        <summary class="btn btn-ghost btn-sm">导出 <span class="menu-caret">▾</span></summary>
        <div class="action-menu-list">
            <button class="menu-item" id="export-btn" type="button" title="按当前内容导出 .docx，不用先保存">导出 Word</button>
            <button class="menu-item" id="export-md-btn" type="button" title="按当前内容导出 Markdown">导出 Markdown</button>
            <?php if (pdf_engine() === 'mpdf' && pdf_mpdf_available()): ?>
            <a class="menu-item" href="pdf_export.php?id=<?= (int)$doc['id'] ?>" title="服务器端 mPDF 生成 A4 PDF">下载 PDF</a>
            <?php endif; ?>
            <a class="menu-item" href="print.php?id=<?= (int)$doc['id'] ?>" target="_blank" rel="noopener" title="浏览器打印 / 另存为 PDF">打印 / 另存为 PDF</a>
            <?php if ($canManage): ?>
            <a class="menu-item" href="export_bundle.php?id=<?= (int)$doc['id'] ?>" title="Word + Markdown + 打印页/PDF 打包">交付包</a>
            <?php endif; ?>
        </div>
    </details>

    <details class="action-menu" data-menu="more">
        <summary class="btn btn-ghost btn-sm">更多 <span class="menu-caret">▾</span></summary>
        <div class="action-menu-list">
            <a class="menu-item" href="attachments.php?doc=<?= (int)$doc['id'] ?>" title="来源材料 / 参考文件">附件<?= $attachmentCount > 0 ? ' · ' . (int)$attachmentCount : '' ?></a>
            <a class="menu-item" href="history.php?doc=<?= (int)$doc['id'] ?>" title="查看自动留档的历史版本">版本历史</a>
            <a class="menu-item" href="timeline.php?doc=<?= (int)$doc['id'] ?>" title="创建、文件、版本、评论、审阅与分享的统一时间线">时间线</a>
            <?php if ($canEdit): ?>
            <button class="menu-item" id="save-template-btn" type="button" title="把当前正文存成模板">存为模板</button>
            <?php endif; ?>
        </div>
    </details>

    <?php if ($canManage): ?><button class="btn btn-primary btn-sm share-btn" id="share-btn" type="button">分享</button><?php endif; ?>
</header>

<?php if ($canWrite): ?>
<nav class="toolbar" id="toolbar">
    <button class="tb" data-act="undo" title="撤销">↶</button>
    <button class="tb" data-act="redo" title="重做">↷</button>
    <span class="tb-sep"></span>
    <button class="tb" data-act="bold" title="加粗"><b>B</b></button>
    <button class="tb" data-act="italic" title="斜体"><i>I</i></button>
    <button class="tb" data-act="underline" title="下划线"><u>U</u></button>
    <button class="tb" data-act="strike" title="删除线"><s>S</s></button>
    <span class="tb-sep"></span>
    <select class="tb-select" id="format-select" title="段落样式">
        <option value="p">正文</option>
        <option value="h1">标题 1</option>
        <option value="h2">标题 2</option>
        <option value="h3">标题 3</option>
        <option value="quote">引用</option>
        <option value="code">代码块</option>
    </select>
    <span class="tb-sep"></span>
    <button class="tb" data-act="bulletList" title="无序列表">• 列表</button>
    <button class="tb" data-act="orderedList" title="有序列表">1. 列表</button>
    <button class="tb" data-act="blockquote" title="引用">❝</button>
    <span class="tb-sep"></span>
    <button class="tb" data-act="alignLeft" title="左对齐">⇤</button>
    <button class="tb" data-act="alignCenter" title="居中">≡</button>
    <button class="tb" data-act="alignRight" title="右对齐">⇥</button>
    <button class="tb" data-act="alignJustify" title="两端对齐">☰</button>
    <button class="tb tb-indent" data-act="indentMore" title="增加一级缩进">＋缩进</button>
    <button class="tb tb-indent" data-act="indentLess" title="减少一级缩进">－缩进</button>
    <span class="tb-sep"></span>
    <button class="tb" data-act="table" title="插入 3×3 表格">▦ 表格</button>
    <button class="tb tb-table" data-act="addRow" title="在下方插入一行">＋行</button>
    <button class="tb tb-table" data-act="addCol" title="在右侧插入一列">＋列</button>
    <button class="tb tb-table" data-act="delTable" title="删除整个表格">删表</button>
    <span class="tb-sep"></span>
    <button class="tb" data-act="link" title="插入链接（Ctrl+K）">🔗 链接</button>
    <button class="tb" data-act="image" id="image-btn" title="上传图片，也可以直接粘贴">🖼 图片</button>
    <button class="tb" data-act="highlight" title="高亮">高亮</button>
    <button class="tb" data-act="clear" title="清除格式">清格式</button>
    <span class="tb-sep"></span>
    <button class="tb" data-act="hr" title="分隔线">—</button>
</nav>
<?php else: ?>
<div class="readonly-strip<?= $locked ? ' is-locked' : '' ?>">
    <?php if ($locked): ?>
        已通过审阅，正文、标题和版本恢复都已锁定<?= $canManage ? '；把上方审阅状态改为“审阅中”或“草稿”后刷新即可继续编辑' : '，如需修改请联系文档所有者' ?>。
    <?php else: ?>
        <?= $role === 'commenter' ? '你可以评论，但不能修改正文' : '你以只读身份打开这篇文档' ?>
    <?php endif; ?>
</div>
<?php endif; ?>



<div class="editor-workbench">
    <aside class="outline-panel" id="outline-panel" hidden>
        <div class="side-head">
            <div>
                <h3>文档大纲</h3>
                <p>点标题跳到对应段落</p>
            </div>
            <button class="icon-btn" type="button" data-close-panel="outline">✕</button>
        </div>
        <nav class="outline-list" id="outline-list"></nav>
        <div class="outline-empty" id="outline-empty">正文里出现「标题 1/2/3」后，大纲会自动生成。</div>
    </aside>

    <div class="paper-wrap">
        <div class="paper">
            <div id="editor" spellcheck="true"></div>
        </div>
    </div>

    <?php if ($canComment): ?>
    <aside class="comment-panel" id="comment-panel" hidden>
        <div class="side-head">
            <div>
                <h3>评论</h3>
                <p>选中正文后点「评论」，或用 @用户名 提醒</p>
            </div>
            <button class="icon-btn" type="button" data-close-panel="comments">✕</button>
        </div>
        <div class="comment-composer">
            <div class="composer-quote" id="composer-quote" hidden>
                <span id="composer-quote-text"></span>
                <button class="icon-btn" type="button" id="composer-clear-quote" title="取消选中">✕</button>
            </div>
            <form id="comment-form">
                <textarea id="comment-body" rows="3" maxlength="1000" placeholder="写下评论… 用 @用户名 提醒对方"></textarea>
                <div class="composer-foot">
                    <button class="btn btn-primary btn-sm" type="submit">发表评论</button>
                    <span class="modal-tip" id="comment-tip"></span>
                </div>
            </form>
        </div>
        <div class="comment-list" id="comment-list"></div>
        <div class="comment-empty" id="comment-empty">还没有评论。选中一段正文，写下第一条。</div>
    </aside>
    <?php endif; ?>
</div>

<div class="find-bar" id="find-bar" hidden>
    <input id="find-input" type="search" placeholder="查找…" aria-label="查找">
    <span class="find-count" id="find-count">0/0</span>
    <button class="tb" type="button" id="find-prev" title="上一个">↑</button>
    <button class="tb" type="button" id="find-next" title="下一个">↓</button>
    <span class="tb-sep"></span>
    <input id="replace-input" type="text" placeholder="替换为…" aria-label="替换">
    <button class="btn btn-ghost btn-sm" type="button" id="replace-one"<?= $canWrite ? '' : ' disabled' ?>>替换</button>
    <button class="btn btn-ghost btn-sm" type="button" id="replace-all"<?= $canWrite ? '' : ' disabled' ?>>全部替换</button>
    <button class="icon-btn" type="button" id="find-close" title="关闭">✕</button>
</div>

<div class="word-count" id="word-count">0 字</div>

<input type="file" id="image-file" accept="image/jpeg,image/png,image/gif,image/webp" hidden>

<div class="modal" id="members-modal" hidden>
    <div class="modal-mask" data-close-members></div>
    <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="members-title">
        <h3 id="members-title">协作成员</h3>
        <p class="modal-sub">邀请站内账号一起看或一起写；作者本人始终是所有者。</p>
        <div class="member-list" id="member-list"></div>
        <form class="member-form" id="member-form">
            <label class="share-field">
                <span>用户名</span>
                <input name="username" maxlength="20" placeholder="例如 demo" required>
            </label>
            <label class="share-field">
                <span>角色</span>
                <select name="role">
                    <option value="viewer">只读</option>
                    <option value="commenter">可评论</option>
                    <option value="editor" selected>可编辑</option>
                </select>
            </label>
            <button class="btn btn-primary btn-sm" type="submit">邀请</button>
            <span class="modal-tip" id="member-tip"></span>
        </form>
        <div class="modal-foot">
            <a class="btn btn-ghost btn-sm" href="collab_admin.php?doc=<?= (int)$doc['id'] ?>" target="_blank" rel="noopener" title="查看协同服务状态或重置房间">协同诊断</a>
            <button class="btn btn-ghost btn-sm" id="members-close" type="button">完成</button>
        </div>
    </div>
</div>

<div class="modal" id="share-modal" hidden>
    <div class="modal-mask" data-close-share></div>
    <div class="modal-card modal-wide" role="dialog" aria-modal="true" aria-labelledby="share-title">
        <h3 id="share-title">分享这篇文档</h3>
        <p class="modal-sub">拿到链接的人默认<strong>只读</strong>查看，不需要登录。可以选「可评论」，让访客留下意见。<br>可以开多条链接，各自设有效期、访问次数和密码。</p>

        <div class="share-list" id="share-list">
            <!-- 由 editor.js 渲染 -->
        </div>

        <div class="share-create" id="share-create">
            <button class="linkish" id="share-new" type="button">＋ 新建分享链接</button>
            <form class="share-form" id="share-form" hidden>
                <label class="share-field">
                    <span>用途备注</span>
                    <input name="label" maxlength="40" placeholder="例如：给客户 A（可不填）">
                </label>
                <div class="share-form-row">
                    <label class="share-field">
                        <span>链接权限</span>
                        <select name="role">
                            <option value="view">只读</option>
                            <option value="comment">可评论</option>
                        </select>
                    </label>
                    <label class="share-field">
                        <span>有效期</span>
                        <select name="days">
                            <?php foreach ([1 => '1 天', 7 => '7 天', 30 => '30 天', 90 => '90 天', 0 => '永久'] as $d => $label): ?>
                                <option value="<?= (int)$d ?>"<?= share_default_days() === $d ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="share-field">
                        <span>次数上限</span>
                        <input name="max_views" type="number" min="0" max="9999" placeholder="0 = 不限">
                    </label>
                </div>
                <label class="share-field">
                    <span>访问密码</span>
                    <input name="password" type="password" autocomplete="new-password" placeholder="留空 = 不需要密码">
                </label>
                <div class="share-form-foot">
                    <button class="btn btn-primary btn-sm" id="share-create-submit" type="submit">生成链接</button>
                    <span class="modal-tip" id="share-tip"></span>
                </div>
            </form>
        </div>

        <div class="modal-foot">
            <button class="btn btn-ghost btn-sm" id="share-close" type="button">完成</button>
        </div>
    </div>
</div>

<script>
window.DOC = {
    id: <?= (int)$doc['id'] ?>,
    docUpdatedAt: <?= json_for_script((string)($doc['updated_at'] ?? '')) ?>,
    imageMaxMb: <?= (int)image_max_mb() ?>,
    csrf: <?= json_for_script($csrf) ?>,
    saveUrl: 'save.php',
    shareUrl: 'share.php',
    uploadUrl: 'upload.php',
    commentsUrl: 'comments.php',
    membersUrl: 'doc_members.php',
    collabResetUrl: 'collab_reset.php',
    templateSaveUrl: 'template_save.php',
    exportUrl: 'export_docx.php',
    exportMdUrl: 'export_markdown.php',
    reviewUrl: 'doc_review.php',
    reviewStatus: <?= json_for_script($reviewStatus) ?>,
    reviewStatusLabel: <?= json_for_script($reviewLabel) ?>,
    sourceFileId: <?= (int)$sourceFileId ?>,
    role: <?= json_for_script($role) ?>,
    roleLabel: <?= json_for_script($doc['role_label']) ?>,
    canEdit: <?= $canWrite ? 'true' : 'false' ?>,
    roleCanEdit: <?= $canEdit ? 'true' : 'false' ?>,
    locked: <?= $locked ? 'true' : 'false' ?>,
    canComment: <?= $canComment ? 'true' : 'false' ?>,
    canManage: <?= $canManage ? 'true' : 'false' ?>,
    currentUserId: <?= (int)$user['id'] ?>,
    currentUserName: <?= json_for_script($user['username']) ?>,
    collab: <?= json_for_script($canWrite ? collab_client_config((int)$doc['id'], $user, true, collab_doc_hash($doc)) : null) ?>,
    templateName: <?= json_for_script($templateName) ?>,
    shareLinks: <?= json_for_script($shareLinks) ?>,
    content: <?= json_for_script($initialContent) ?>
};
</script>
<script src="assets/qrcode.bundle.js?v=<?= ASSET_VERSION ?>"></script>
<script src="assets/tiptap.bundle.js?v=<?= ASSET_VERSION ?>"></script>
<script src="assets/editor.js?v=<?= ASSET_VERSION ?>"></script>
<script>
(function () {
    const props = document.getElementById('doc-properties');
    if (props && window.matchMedia('(max-width: 760px)').matches) props.open = false;
    const sel = document.getElementById('review-status');
    const noteEl = document.getElementById('review-note');
    const badge = document.getElementById('review-badge');
    const badgeText = document.getElementById('review-badge-text');
    const timeEl = document.getElementById('review-status-time');
    const assignBtn = document.getElementById('review-assign-btn');
    const assigneeSel = document.getElementById('review-assignee');
    const dueEl = document.getElementById('review-due');

    async function postReview(params) {
        const body = new URLSearchParams({ _csrf: window.DOC.csrf, id: String(window.DOC.id), ...params });
        const res = await fetch(window.DOC.reviewUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body,
            credentials: 'same-origin'
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.ok) throw new Error(data.error || '审阅状态更新失败');
        return data;
    }

    function applyBadge(data) {
        if (!badge || !badgeText) return;
        badge.className = 'review-badge is-' + data.tone;
        badge.title = '审阅状态：' + data.label;
        badgeText.textContent = data.label;
        if (timeEl && data.at) timeEl.textContent = data.at.slice(5, 16);
    }

    if (sel) {
        sel.addEventListener('change', async function () {
            const prev = sel.dataset.current || 'draft';
            const next = sel.value;
            const note = noteEl ? noteEl.value.trim() : '';
            sel.disabled = true;
            try {
                const data = await postReview({ action: 'status', status: next, note });
                sel.dataset.current = data.status;
                sel.dataset.tone = data.tone;
                applyBadge(data);
                if (noteEl) noteEl.value = '';
                if (data.collab_lock && data.collab_lock.ok === false) {
                    alert('协同房间关闭失败：' + (data.collab_lock.error || '未知原因'));
                }
                if (prev !== data.status && (data.status === 'approved' || prev === 'approved')) {
                    window.location.reload();
                } else if (data.noted && timeEl) {
                    timeEl.textContent = '刚刚 · 已记录意见';
                }
            } catch (err) {
                sel.value = prev;
                alert(err.message || '审阅状态更新失败');
            } finally {
                sel.disabled = false;
            }
        });

        if (noteEl) {
            noteEl.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' || !noteEl.value.trim()) return;
                e.preventDefault();
                sel.dispatchEvent(new Event('change'));
            });
        }
    }

    if (assignBtn && assigneeSel) {
        assignBtn.addEventListener('click', async function () {
            const assigneeId = assigneeSel.value;
            if (!assigneeId || assigneeId === '0') {
                alert('请选择审批人');
                return;
            }
            assignBtn.disabled = true;
            try {
                await postReview({
                    action: 'assign',
                    assignee_id: assigneeId,
                    due_at: dueEl ? dueEl.value : '',
                    note: noteEl ? noteEl.value.trim() : ''
                });
                window.location.reload();
            } catch (err) {
                alert(err.message || '指派失败');
            } finally {
                assignBtn.disabled = false;
            }
        });
    }

    document.querySelectorAll('[data-review-approve]').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const status = btn.dataset.reviewApprove;
            const label = status === 'approved' ? '通过' : '驳回';
            if (!confirm('确认' + label + '这篇文档？')) return;
            btn.disabled = true;
            try {
                await postReview({
                    action: 'status',
                    status,
                    note: noteEl ? noteEl.value.trim() : ''
                });
                window.location.reload();
            } catch (err) {
                alert(err.message || '审批失败');
                btn.disabled = false;
            }
        });
    });
})();
</script>
<script>
(function () {
    const tagsEl = document.getElementById('doc-tags');
    const coverEl = document.getElementById('doc-cover');
    const saveBtn = document.getElementById('doc-meta-save');
    const pinEl = document.getElementById('doc-pinned');
    if (!tagsEl || !coverEl || !saveBtn) return;

    async function saveMeta(payload) {
        const body = JSON.stringify({ id: window.DOC.id, _csrf: window.DOC.csrf, ...payload });
        const res = await fetch('doc_meta.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json;charset=UTF-8' },
            body,
            credentials: 'same-origin'
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.ok) throw new Error(data.error || '保存失败');
        return data;
    }

    saveBtn.addEventListener('click', async function () {
        saveBtn.disabled = true;
        try {
            await saveMeta({ action: 'meta', tags: tagsEl.value, cover_tone: coverEl.value });
            const old = saveBtn.textContent;
            saveBtn.textContent = '已保存';
            setTimeout(function () { saveBtn.textContent = old; }, 1200);
        } catch (err) {
            alert(err.message || '保存失败');
        } finally {
            saveBtn.disabled = false;
        }
    });

    if (pinEl) {
        pinEl.addEventListener('change', async function () {
            pinEl.disabled = true;
            try {
                await saveMeta({ action: 'pin', pinned: pinEl.checked });
            } catch (err) {
                pinEl.checked = !pinEl.checked;
                alert(err.message || '置顶失败');
            } finally {
                pinEl.disabled = false;
            }
        });
    }
})();
</script>
<script>
(function () {
    var menus = Array.prototype.slice.call(document.querySelectorAll('.action-menu'));
    var propMenu = document.getElementById('doc-properties');
    menus.forEach(function (menu) {
        menu.addEventListener('toggle', function () {
            if (!menu.open) return;
            menus.forEach(function (other) {
                if (other !== menu) other.open = false;
            });
            if (propMenu) propMenu.open = false;
        });
    });
    if (propMenu) {
        propMenu.addEventListener('toggle', function () {
            if (!propMenu.open) return;
            menus.forEach(function (menu) { menu.open = false; });
        });
    }
    document.addEventListener('click', function (e) {
        if (e.target.closest('.action-menu') || e.target.closest('#doc-properties')) return;
        menus.forEach(function (menu) { menu.open = false; });
        if (propMenu) propMenu.open = false;
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        menus.forEach(function (menu) { menu.open = false; });
        if (propMenu) propMenu.open = false;
    });
    document.querySelectorAll('.action-menu-list .menu-item').forEach(function (item) {
        item.addEventListener('click', function () {
            var menu = item.closest('.action-menu');
            if (menu) menu.open = false;
        });
    });
})();
</script>
</body>
</html>
