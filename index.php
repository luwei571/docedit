<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/search.php';
require_once __DIR__ . '/lib/trash.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/comments.php';
require_once __DIR__ . '/lib/review.php';

$user = require_login();
$pdo  = db();
$error = '';

$trashCount    = trash_count((int)$user['id']);
$unread        = notification_unread_count((int)$user['id']);
$csrf          = csrf_token();

$view = (string)($_GET['view'] ?? 'all');
if (!in_array($view, ['all', 'recent', 'favorites', 'shared'], true)) {
    $view = 'all';
}
$folderId = (int)($_GET['folder'] ?? 0);
$currentFolder = null;
if ($folderId > 0) {
    $currentFolder = folder_get_for_user($folderId, (int)$user['id']);
    if (!$currentFolder) {
        redirect('index.php');
    }
    $view = 'folder';
}

function index_back_url(string $view, int $folderId, string $q = '', int $page = 1, array $filters = []): string
{
    $params = [];
    if ($view === 'folder') {
        $params['folder'] = $folderId;
    } elseif ($view !== 'all') {
        $params['view'] = $view;
    }
    if ($q !== '') {
        $params['q'] = $q;
    }
    if ($page > 1) {
        $params['p'] = $page;
    }
    foreach (['scope', 'kind', 'status', 'tag', 'time', 'sort', 'fav'] as $key) {
        $value = (string)($filters[$key] ?? '');
        if ($value !== '' && !($key === 'scope' && $value === 'all')) {
            $params[$key] = $value;
        }
    }
    return 'index.php' . ($params ? '?' . http_build_query($params) : '');
}

/* ---- 写操作：新建 / 收藏 / 移动 ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } elseif ($action === 'create') {
        $title = trim((string)($_POST['title'] ?? ''));
        $title = $title === '' ? '未命名文档' : $title;
        $title = mb_substr($title, 0, TITLE_MAX, 'UTF-8');
        $postFolder = (int)($_POST['folder_id'] ?? 0);
        if ($postFolder > 0 && !folder_get($postFolder, (int)$user['id'])) {
            $postFolder = 0;
        }
        $stmt = $pdo->prepare(
            'INSERT INTO documents (user_id, folder_id, title, content, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())'
        );
        $stmt->execute([$user['id'], $postFolder ?: null, $title, '']);
        redirect('editor.php?id=' . (int)$pdo->lastInsertId());
    } elseif ($action === 'favorite') {
        $docId = (int)($_POST['doc_id'] ?? 0);
        $doc = doc_get_for_user($docId, $user);
        if (!$doc) {
            $error = '文档不存在或无权访问。';
        } else {
            doc_favorite_set($docId, (int)$user['id'], !$doc['is_fav']);
            $back = (string)($_POST['back'] ?? 'index.php');
            redirect(str_starts_with($back, 'index.php') ? $back : 'index.php');
        }
    } elseif ($action === 'move') {
        $docId = (int)($_POST['doc_id'] ?? 0);
        $doc = doc_get_for_user($docId, $user);
        if (!$doc || $doc['role'] !== 'owner') {
            $error = '只有文档所有者可以移动。';
        } else {
            $newFolder = (int)($_POST['folder_id'] ?? 0);
            if ($newFolder > 0 && !folder_get($newFolder, (int)$user['id'])) {
                $error = '目标文件夹不存在。';
            } else {
                $pdo->prepare('UPDATE documents SET folder_id = ? WHERE id = ?')
                    ->execute([$newFolder ?: null, $docId]);
                $back = (string)($_POST['back'] ?? 'index.php');
                redirect(str_starts_with($back, 'index.php') ? $back : 'index.php');
            }
        }
    }
}

$q    = trim((string)($_GET['q'] ?? ''));
$q    = mb_substr($q, 0, 50, 'UTF-8');
$page = max(1, (int)($_GET['p'] ?? 1));
$mode = $view === 'folder' ? 'folder' : $view;
$filters = [
    'scope'  => (string)($_GET['scope'] ?? 'all'),
    'kind'   => (string)($_GET['kind'] ?? ''),
    'status' => (string)($_GET['status'] ?? ''),
    'tag'    => trim((string)($_GET['tag'] ?? '')),
    'time'   => (int)($_GET['time'] ?? 0),
    'sort'   => (string)($_GET['sort'] ?? ''),
    'fav'    => !empty($_GET['fav']) ? '1' : '',
];
$res  = docs_list((int)$user['id'], $mode, $folderId, $q, $page, 0, $filters);
$docs = $res['rows'];
$total = $res['total'];
$folders = folder_list_visible((int)$user['id']);
$folderRows = folder_tree_rows($folders);
$backUrl = index_back_url($view, $folderId, $q, $res['page'], $filters);
$hasFilters = $q !== '' || $filters['kind'] !== '' || $filters['status'] !== ''
    || $filters['tag'] !== '' || $filters['time'] > 0 || $filters['fav'] === '1'
    || ($view === 'all' && $filters['scope'] !== 'all');

$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
$pageTitle = $view === 'all' ? '全部文档' : '我的文档';
if ($view === 'recent') $pageTitle = '最近打开';
if ($view === 'favorites') $pageTitle = '我的收藏';
if ($view === 'shared') $pageTitle = '共享给我';
if ($view === 'folder') $pageTitle = '文件夹 · ' . $currentFolder['name'];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle) ?> · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs', ['trash' => $trashCount, 'unread' => $unread]); ?>

<div class="home-shell">
    <aside class="folder-rail">
        <div class="rail-head">
            <span>我的空间</span>
            <span class="rail-count"><?= count($folders) ?></span>
        </div>
        <nav class="folder-nav">
            <a class="folder-link <?= $view === 'all' ? 'is-current' : '' ?>" href="index.php">
                <span>全部文档</span>
            </a>
            <a class="folder-link <?= $view === 'recent' ? 'is-current' : '' ?>" href="index.php?view=recent">
                <span>最近打开</span>
            </a>
            <a class="folder-link <?= $view === 'favorites' ? 'is-current' : '' ?>" href="index.php?view=favorites">
                <span>我的收藏</span>
            </a>
            <a class="folder-link <?= $view === 'shared' ? 'is-current' : '' ?>" href="index.php?view=shared">
                <span>共享给我</span>
            </a>
            <div class="rail-sep"></div>
            <a class="folder-link <?= $view === 'folder' && $folderId === 0 ? 'is-current' : '' ?>" href="index.php?folder=0">
                <span>未分类</span>
            </a>
            <?php foreach ($folderRows as $f): ?>
                <a class="folder-link folder-depth-<?= min(3, (int)$f['depth']) ?> <?= $view === 'folder' && $folderId === (int)$f['id'] ? 'is-current' : '' ?>" href="index.php?folder=<?= (int)$f['id'] ?>" style="--folder-depth:<?= (int)$f['depth'] ?>">
                    <span class="folder-name"><?= $f['depth'] > 0 ? '↳ ' : '' ?><?= e($f['name']) ?></span>
                    <?php if (empty($f['is_owner'])): ?><span class="folder-shared">共享</span><?php endif; ?>
                    <span class="folder-num"><?= (int)$f['doc_count'] ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <?php if ($view !== 'folder' || ($currentFolder && $currentFolder['is_owner'])): ?>
        <form class="folder-create" method="post" action="folders.php">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="parent_id" value="<?= $view === 'folder' ? (int)$folderId : 0 ?>">
            <input name="name" maxlength="60" placeholder="<?= $view === 'folder' ? '在此新建子文件夹…' : '新建文件夹…' ?>">
            <button type="submit" title="<?= $view === 'folder' ? '新建子文件夹' : '新建文件夹' ?>">＋</button>
        </form>
        <?php endif; ?>
    </aside>

    <main class="home-main">
        <div class="page-head">
            <div>
                <h1 class="page-title"><?= e($pageTitle) ?></h1>
                <p class="page-sub">
                    <?php if ($q !== ''): ?>
                        找到 <?= (int)$total ?> 篇匹配「<?= e($q) ?>」的文档
                        <?php if ($hasFilters): ?> · 已叠加筛选<?php endif; ?>
                        · <a class="clear-search" href="<?= e(index_back_url($view, $folderId)) ?>">清空</a>
                    <?php elseif ($hasFilters): ?>
                        筛选出 <?= (int)$total ?> 篇文档 · <a class="clear-search" href="<?= e(index_back_url($view, $folderId)) ?>">清空筛选</a>
                    <?php else: ?>
                        共 <?= (int)$total ?> 篇
                        <?= $view === 'shared' ? ' · 别人邀请你协作的文档' : ($view === 'all' ? ' · 自己的和共享给你的都在这里' : ' · 写下的每一篇都会自动保存') ?>
                    <?php endif; ?>
                </p>
            </div>
            <div class="head-actions">
                <form class="search" method="get" action="index.php" role="search">
                    <?php if ($view === 'folder'): ?><input type="hidden" name="folder" value="<?= (int)$folderId ?>"><?php elseif ($view !== 'all'): ?><input type="hidden" name="view" value="<?= e($view) ?>"><?php endif; ?>
                    <?php foreach ($filters as $fk => $fv): ?>
                        <?php if ((string)$fv !== '' && !($fk === 'scope' && (string)$fv === 'all')): ?><input type="hidden" name="<?= e($fk) ?>" value="<?= e((string)$fv) ?>"><?php endif; ?>
                    <?php endforeach; ?>
                    <input type="search" name="q" value="<?= e($q) ?>" placeholder="搜索标题或正文…" aria-label="搜索文档">
                    <?php if ($q !== ''): ?>
                        <a class="search-clear" href="<?= e(index_back_url($view, $folderId, '', 1, $filters)) ?>" title="清空搜索">✕</a>
                    <?php endif; ?>
                </form>
                <?php if ($view === 'all' || $view === 'folder'): ?>
                <form method="post" style="margin:0">
                    <input type="hidden" name="action" value="create">
                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="folder_id" value="<?= (int)$folderId ?>">
                    <button class="btn btn-primary" type="submit">＋ 新建文档</button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="view-tabs">
            <a class="<?= $view === 'all' ? 'is-current' : '' ?>" href="index.php">全部</a>
            <a class="<?= $view === 'recent' ? 'is-current' : '' ?>" href="index.php?view=recent">最近</a>
            <a class="<?= $view === 'favorites' ? 'is-current' : '' ?>" href="index.php?view=favorites">收藏</a>
            <a class="<?= $view === 'shared' ? 'is-current' : '' ?>" href="index.php?view=shared">共享给我</a>
            <span class="tabs-spacer"></span>
            <a href="templates.php">从模板新建 →</a>
        </div>

        <details class="filter-panel"<?= $hasFilters ? ' open' : '' ?>>
            <summary class="filter-toggle">筛选<?= $hasFilters ? ' · 已启用' : '' ?> <span class="menu-caret">▾</span></summary>
            <form class="filter-bar" method="get" action="index.php">
            <?php if ($view === 'folder'): ?><input type="hidden" name="folder" value="<?= (int)$folderId ?>"><?php elseif ($view !== 'all'): ?><input type="hidden" name="view" value="<?= e($view) ?>"><?php endif; ?>
            <input type="hidden" name="q" value="<?= e($q) ?>">
            <?php if ($view === 'all'): ?>
            <label>范围
                <select name="scope" onchange="this.form.submit()">
                    <option value="all"<?= $filters['scope'] === 'all' ? ' selected' : '' ?>>全部（含共享）</option>
                    <option value="mine"<?= $filters['scope'] === 'mine' ? ' selected' : '' ?>>只看我的</option>
                    <option value="shared"<?= $filters['scope'] === 'shared' ? ' selected' : '' ?>>只看共享</option>
                </select>
            </label>
            <?php endif; ?>
            <label>类型
                <select name="kind" onchange="this.form.submit()">
                    <option value="">全部</option>
                    <option value="note"<?= $filters['kind'] === 'note' ? ' selected' : '' ?>>笔记</option>
                    <option value="file"<?= $filters['kind'] === 'file' ? ' selected' : '' ?>>文件</option>
                    <option value="imported"<?= $filters['kind'] === 'imported' ? ' selected' : '' ?>>导入稿</option>
                </select>
            </label>
            <label>审阅
                <select name="status" onchange="this.form.submit()">
                    <option value="">全部</option>
                    <option value="draft"<?= $filters['status'] === 'draft' ? ' selected' : '' ?>>草稿</option>
                    <option value="in_review"<?= $filters['status'] === 'in_review' ? ' selected' : '' ?>>审阅中</option>
                    <option value="approved"<?= $filters['status'] === 'approved' ? ' selected' : '' ?>>已通过</option>
                    <option value="rejected"<?= $filters['status'] === 'rejected' ? ' selected' : '' ?>>已驳回</option>
                    <option value="archived"<?= $filters['status'] === 'archived' ? ' selected' : '' ?>>已归档</option>
                </select>
            </label>
            <label>标签<input type="search" name="tag" value="<?= e($filters['tag']) ?>" placeholder="标签" maxlength="30"></label>
            <label>更新
                <select name="time" onchange="this.form.submit()">
                    <option value="0">不限</option>
                    <option value="7"<?= (int)$filters['time'] === 7 ? ' selected' : '' ?>>7 天内</option>
                    <option value="30"<?= (int)$filters['time'] === 30 ? ' selected' : '' ?>>30 天内</option>
                    <option value="90"<?= (int)$filters['time'] === 90 ? ' selected' : '' ?>>90 天内</option>
                </select>
            </label>
            <label>排序
                <select name="sort" onchange="this.form.submit()">
                    <option value="">默认</option>
                    <option value="updated"<?= $filters['sort'] === 'updated' ? ' selected' : '' ?>>最近更新</option>
                    <option value="created"<?= $filters['sort'] === 'created' ? ' selected' : '' ?>>创建时间</option>
                    <option value="title"<?= $filters['sort'] === 'title' ? ' selected' : '' ?>>标题</option>
                    <option value="pinned"<?= $filters['sort'] === 'pinned' ? ' selected' : '' ?>>置顶优先</option>
                </select>
            </label>
            <label class="filter-check"><input type="checkbox" name="fav" value="1"<?= $filters['fav'] === '1' ? ' checked' : '' ?> onchange="this.form.submit()"> 只看收藏</label>
            <button class="btn btn-ghost btn-sm" type="submit">应用筛选</button>
            <?php if ($hasFilters): ?><a class="clear-search" href="<?= e(index_back_url($view, $folderId)) ?>">清空</a><?php endif; ?>
        </form>
        </details>

        <?php if ($view === 'folder' && $currentFolder): ?>
        <div class="folder-tools">
            <div class="folder-tools-title">
                <strong><?= e($currentFolder['name']) ?></strong>
                <span><?= $currentFolder['is_owner'] ? '你创建的文件夹' : '共享文件夹 · ' . e(doc_role_label((string)($currentFolder['folder_role'] ?? 'viewer'))) ?></span>
            </div>
            <?php if ($currentFolder['is_owner']): ?>
            <a class="btn btn-ghost btn-sm" href="folder_share.php?folder=<?= (int)$currentFolder['id'] ?>">共享文件夹</a>
            <form method="post" action="folders.php" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="rename">
                <input type="hidden" name="id" value="<?= (int)$currentFolder['id'] ?>">
                <input name="name" value="<?= e($currentFolder['name']) ?>" maxlength="60">
                <button class="btn btn-ghost btn-sm" type="submit">重命名</button>
            </form>
            <form method="post" action="folders.php" onsubmit="return confirm('删除这个文件夹？里面的文档会回到「未分类」，不会删除文档。');" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$currentFolder['id'] ?>">
                <button class="btn btn-ghost btn-sm danger" type="submit">删除文件夹</button>
            </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if (isset($_GET['deleted'])): ?>
            <div class="alert alert-ok">已移入回收站，<?= (int)trash_days() ?> 天内可以还原 · <a class="clear-search" href="trash.php">打开回收站</a></div>
        <?php endif; ?>

        <?php if (isset($_GET['batch']) || isset($_GET['batch_error'])): ?>
            <div class="alert<?= isset($_GET['batch_error']) ? '' : ' alert-ok' ?>">
                <?= isset($_GET['batch_error']) ? e((string)$_GET['batch_error']) : '已处理 ' . (int)($_GET['batch'] ?? 0) . ' 篇' . ((int)($_GET['batch_skip'] ?? 0) > 0 ? '，跳过 ' . (int)$_GET['batch_skip'] . ' 篇' : '') . '。' ?>
            </div>
        <?php endif; ?>

        <div class="list-head">
            <label class="batch-check-all"><input type="checkbox" id="batch-doc-all"> 本页全选</label>
            <span class="list-summary">本页 <?= count($docs) ?> 篇 · 共 <?= (int)$total ?> 篇</span>
        </div>

        <form id="batch-doc-form" class="batch-bar batch-bar-context" method="post" action="batch.php" hidden>
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="return" value="index.php">
            <span class="batch-summary"><strong id="batch-doc-count">0</strong> 篇已选</span>
            <select name="action" id="batch-doc-action">
                <option value="move">移动到文件夹</option>
                <option value="tag_add">添加标签</option>
                <option value="tag_remove">移除标签</option>
                <option value="delete">移入回收站</option>
            </select>
            <select name="folder_id" title="目标文件夹">
                <option value="0">未分类</option>
                <?php foreach ($folderRows as $f): if (empty($f['is_owner'])) continue; ?>
                    <option value="<?= (int)$f['id'] ?>"><?= str_repeat('— ', min(3, (int)$f['depth'])) ?><?= e($f['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="tag" maxlength="20" placeholder="标签（添加/移除时用）">
            <button class="btn btn-ghost btn-sm" type="submit" onclick="return confirm('对选中的文档执行批量操作？');">执行</button>
            <button class="btn btn-ghost btn-sm" type="button" id="batch-doc-cancel">取消选择</button>
            <span class="hint">只处理你自己的文档；回收站文档 30 天内可还原。</span>
        </form>

        <div class="grid">
            <?php if (($view === 'all' || ($view === 'folder' && $currentFolder && $currentFolder['is_owner'])) && $q === '' && $res['page'] === 1): ?>
                <form method="post" style="margin:0;display:contents">
                    <input type="hidden" name="action" value="create">
                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="folder_id" value="<?= (int)$folderId ?>">
                    <button class="new-card" type="submit">
                        <span class="plus">＋</span>
                        <span>新建文档</span>
                    </button>
                </form>
            <?php endif; ?>

            <?php foreach ($docs as $doc): ?>
                <?php
                    $title = $doc['title'] !== '' ? $doc['title'] : '未命名文档';
                    $isFileDoc = (string)($doc['kind'] ?? 'note') === 'file' && (int)($doc['primary_file_id'] ?? 0) > 0;
                    $docHref = $isFileDoc ? 'file.php?id=' . (int)$doc['primary_file_id'] : 'editor.php?id=' . (int)$doc['id'];
                    if ($isFileDoc) {
                        $excerptHtml = '已上传原始文件，点开预览或转成可编辑。';
                    } elseif ($q !== '') {
                        $ex = search_excerpt($doc['content'], $q);
                        $excerptHtml = $ex['html'] !== '' ? $ex['html'] : '还没有内容，点开开始写。';
                    } else {
                        $ex = html_excerpt($doc['content']);
                        $excerptHtml = $ex !== '' ? e($ex) : '还没有内容，点开开始写。';
                    }
                    $isOwner = (int)$doc['user_id'] === (int)$user['id'] || is_admin($user);
                    $shared = (int)$doc['user_id'] !== (int)$user['id'] && !is_admin($user);
                    $reviewStatus = (string)($doc['review_status'] ?? 'draft');
                    $reviewLabel = doc_review_status_label($reviewStatus);
                    $reviewTone = doc_review_status_tone($reviewStatus);
                    $tags = array_values(array_filter(array_map('trim', explode(',', (string)($doc['tags'] ?? '')))));
                ?>
                <article class="doc-card cover-<?= e((string)($doc['cover_tone'] ?? 'sand')) ?>">
                    <?php if ($isOwner): ?>
                        <input class="batch-check" type="checkbox" name="ids[]" value="<?= (int)$doc['id'] ?>" form="batch-doc-form" aria-label="选择《<?= e($title) ?>》">
                    <?php endif; ?>
                    <a href="<?= e($docHref) ?>">
                        <div class="doc-card-top">
                            <h3><?= $q !== '' ? highlight_title($title, $q) : e($title) ?></h3>
                            <?php if (!empty($doc['pinned_at'])): ?><span class="pin-badge" title="已置顶">置顶</span><?php endif; ?>
                            <?php if ($isFileDoc): ?><span class="file-badge">文件</span><?php endif; ?>
                            <?php if (!$isFileDoc): ?><span class="review-badge is-<?= e($reviewTone) ?>" title="审阅状态：<?= e($reviewLabel) ?>"><span class="review-dot"></span><?= e($reviewLabel) ?></span><?php endif; ?>
                            <?php if ($shared): ?><span class="share-badge">共享</span><?php endif; ?>
                            <?php if (!empty($doc['is_fav'])): ?><span class="fav-mark" title="已收藏">★</span><?php endif; ?>
                        </div>
                        <p class="doc-excerpt"><?= $excerptHtml ?></p>
                        <?php if ($tags): ?>
                        <div class="doc-tags">
                            <?php foreach (array_slice($tags, 0, 4) as $t): ?><span class="doc-tag">#<?= e($t) ?></span><?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </a>
                    <div class="doc-foot">
                        <span class="doc-meta-line">
                            <?= e(human_time($doc['updated_at'])) ?>
                            <?php if ($shared): ?>
                                · 作者 <?= e($doc['owner_name']) ?> · <?= e(doc_role_label(doc_role($doc, $user))) ?>
                            <?php elseif (!empty($doc['folder_name'])): ?>
                                · <?= e($doc['folder_name']) ?>
                            <?php endif; ?>
                        </span>
                        <div class="doc-actions">
                            <form method="post" style="margin:0">
                                <input type="hidden" name="action" value="favorite">
                                <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
                                <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                <input type="hidden" name="back" value="<?= e($backUrl) ?>">
                                <button class="icon-btn <?= !empty($doc['is_fav']) ? 'is-fav' : '' ?>" type="submit" title="<?= !empty($doc['is_fav']) ? '取消收藏' : '收藏' ?>">★</button>
                            </form>
                            <?php if ($isOwner): ?>
                                <details class="card-more">
                                    <summary class="icon-btn" title="更多操作" aria-label="更多操作">⋯</summary>
                                    <div class="card-more-menu card-more-menu-wide">
                                        <form method="post" class="menu-move-form">
                                            <input type="hidden" name="action" value="move">
                                            <input type="hidden" name="doc_id" value="<?= (int)$doc['id'] ?>">
                                            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                            <input type="hidden" name="back" value="<?= e($backUrl) ?>">
                                            <label class="menu-label">移动到文件夹</label>
                                            <select name="folder_id" onchange="this.form.submit()">
                                                <option value="0"<?= empty($doc['folder_id']) ? ' selected' : '' ?>>未分类</option>
                                                <?php foreach ($folderRows as $f): ?>
                                                    <?php if (empty($f['is_owner'])) continue; ?>
                                                    <option value="<?= (int)$f['id'] ?>"<?= (int)$doc['folder_id'] === (int)$f['id'] ? ' selected' : '' ?>><?= str_repeat('— ', min(3, (int)$f['depth'])) ?><?= e($f['name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </form>
                                        <form method="post" action="delete.php" onsubmit="return confirm('把《<?= e(addslashes($doc['title'])) ?>》移入回收站？<?= (int)trash_days() ?> 天内可以还原。');">
                                            <input type="hidden" name="id" value="<?= (int)$doc['id'] ?>">
                                            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                            <button class="menu-item menu-danger" type="submit">移入回收站</button>
                                        </form>
                                    </div>
                                </details>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <?php if ($res['pages'] > 1): ?>
            <?php
                $pageUrl = function (int $p) use ($view, $folderId, $q, $filters): string {
                    return index_back_url($view, $folderId, $q, $p, $filters);
                };
            ?>
            <nav class="pager">
                <?php if ($res['page'] > 1): ?>
                    <a class="btn btn-ghost btn-sm" href="<?= e($pageUrl($res['page'] - 1)) ?>">← 上一页</a>
                <?php else: ?>
                    <span class="btn btn-ghost btn-sm is-disabled">← 上一页</span>
                <?php endif; ?>
                <span class="pager-info">第 <?= (int)$res['page'] ?> / <?= (int)$res['pages'] ?> 页</span>
                <?php if ($res['page'] < $res['pages']): ?>
                    <a class="btn btn-ghost btn-sm" href="<?= e($pageUrl($res['page'] + 1)) ?>">下一页 →</a>
                <?php else: ?>
                    <span class="btn btn-ghost btn-sm is-disabled">下一页 →</span>
                <?php endif; ?>
            </nav>
        <?php endif; ?>

        <?php if (count($docs) === 0): ?>
            <div class="empty">
                <div class="big"><?= $q !== '' ? '⌕' : '✎' ?></div>
                <?php if ($q !== ''): ?>
                    <p>没有匹配「<?= e($q) ?>」的文档，换个词试试，或者 <a class="clear-search" href="<?= e(index_back_url($view, $folderId)) ?>">清空搜索</a>。</p>
                <?php elseif ($view === 'recent'): ?>
                    <p>还没有最近打开的文档。打开一篇文档后，它会出现在这里。</p>
                <?php elseif ($view === 'favorites'): ?>
                    <p>还没有收藏。点文档卡片右下角的 ★ 收藏。</p>
                <?php elseif ($view === 'shared'): ?>
                    <p>还没有人把文档共享给你。让文档所有者在编辑器的「协作」面板里邀请你。</p>
                <?php else: ?>
                    <p>这个文件夹还没有文档，点上面的「新建文档」写第一篇。</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </main>
</div>
<script>
(function () {
  var all = document.getElementById('batch-doc-all');
  var form = document.getElementById('batch-doc-form');
  var count = document.getElementById('batch-doc-count');
  var cancel = document.getElementById('batch-doc-cancel');
  if (!all || !form) return;
  var boxes = function () { return Array.prototype.slice.call(document.querySelectorAll('.batch-check')); };
  var action = document.getElementById('batch-doc-action');
  var folder = form.querySelector('select[name="folder_id"]');
  var tag = form.querySelector('input[name="tag"]');
  var submit = form.querySelector('button[type="submit"]');

  function syncFields() {
    if (!action) return;
    var value = action.value;
    if (folder) folder.hidden = value !== 'move';
    if (tag) tag.hidden = value !== 'tag_add' && value !== 'tag_remove';
    if (submit) {
      submit.classList.toggle('btn-danger', value === 'delete');
      submit.classList.toggle('btn-ghost', value !== 'delete');
    }
  }

  function update() {
    var checked = boxes().filter(function (b) { return b.checked; }).length;
    if (count) count.textContent = checked;
    form.hidden = checked === 0;
    all.checked = boxes().length > 0 && checked === boxes().length;
    all.indeterminate = checked > 0 && checked < boxes().length;
  }

  all.addEventListener('change', function () {
    boxes().forEach(function (b) { b.checked = all.checked; });
    update();
  });
  boxes().forEach(function (b) { b.addEventListener('change', update); });
  if (cancel) cancel.addEventListener('click', function () {
    boxes().forEach(function (b) { b.checked = false; });
    update();
  });
  if (action) action.addEventListener('change', syncFields);
  syncFields();
  update();

  document.querySelectorAll('.card-more').forEach(function (d) {
    d.addEventListener('toggle', function () {
      if (!d.open) return;
      document.querySelectorAll('.card-more').forEach(function (other) {
        if (other !== d) other.open = false;
      });
    });
  });
  document.addEventListener('click', function (e) {
    if (e.target.closest('.card-more')) return;
    document.querySelectorAll('.card-more').forEach(function (d) { d.open = false; });
  });
})();
</script>
</body>
</html>
