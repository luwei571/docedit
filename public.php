<?php
/**
 * 只读分享页：/public.php?t=<32位token>
 * 不需要登录，只能看，不能编辑。
 * 支持：有效期、访问次数上限、访问密码、随时吊销。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/share.php';
require_once __DIR__ . '/lib/comments.php';
require_once __DIR__ . '/lib/ratelimit.php';
require_once __DIR__ . '/lib/media.php';

boot_session();

$t = (string)($_GET['t'] ?? '');
$link = null;
$doc  = null;

if (preg_match('/^[a-f0-9]{32}$/', $t)) {
    $stmt = db()->prepare(
        'SELECT l.id AS link_id, l.token, l.role, l.password_hash, l.expires_at, l.max_views, l.views, l.revoked_at,
                d.id AS doc_id, d.title, d.content, d.updated_at
         FROM share_links l
         JOIN documents d ON d.id = l.doc_id AND d.deleted_at IS NULL
         WHERE l.token = ?'
    );
    $stmt->execute([$t]);
    $row = $stmt->fetch();
    if ($row) {
        $link = $row;
        $doc  = $row;
    }
}

/** 统一的提示页 */
function share_notice(string $title, string $text, string $extraHtml = ''): void
{
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title><?= e($title) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>"></head>
    <body><div class="auth-wrap"><div class="auth-card">
        <div class="auth-brand"><span class="brand-mark">文</span><span class="name"><?= e(site_name()) ?></span></div>
        <h1 class="auth-title"><?= e($title) ?></h1>
        <p class="auth-sub"><?= e($text) ?></p>
        <?= $extraHtml ?>
    </div></div></body></html>
    <?php
    exit;
}

if (!$link) {
    http_response_code(404);
    share_notice('链接已失效', '这条链接不存在，或者作者已经删除了文档。');
}

switch (share_link_status($link)) {
    case 'revoked':
        http_response_code(410);
        share_notice('链接已被吊销', '作者关闭了这条分享链接，请向对方要新的。');
        break;
    case 'expired':
        http_response_code(410);
        share_notice('链接已过期', '这条分享链接已经超过有效期，请向作者要新的。');
        break;
    case 'exhausted':
        http_response_code(410);
        share_notice('访问次数已用完', '这条链接设了访问次数上限，现在已经看不了了。');
        break;
}

/* ---- 访问密码 ---- */
$needPassword = !empty($link['password_hash']);
$passError = '';
$sessionKey = 'share_pass_' . $t;
$csrf = csrf_token();

if ($needPassword && empty($_SESSION[$sessionKey])) {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $passRate = rate_limit_hit('share-password:' . $t . ':' . $ip, 5, 600);
    if (!$passRate['allowed']) {
        http_response_code(429);
        share_notice(
            '密码尝试次数过多',
            '为了安全，请 ' . max(1, (int)ceil($passRate['retry_after'] / 60)) . ' 分钟后再试。'
        );
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        if (!csrf_verify($_POST['_csrf'] ?? null)) {
            $passError = '页面已失效，请刷新后重试。';
        } elseif (password_verify((string)$_POST['password'], $link['password_hash'])) {
            $_SESSION[$sessionKey] = true;
            header('Location: public.php?t=' . $t);
            exit;
        } else {
            $passError = '密码不对，再试一次。';
        }
    }

    $errHtml = $passError !== '' ? '<p class="form-err">' . e($passError) . '</p>' : '';
    share_notice('需要访问密码', '作者给这条链接设了密码。', '
        <form method="post" action="public.php?t=' . e($t) . '" class="auth-form">
            ' . $errHtml . '
            <input type="hidden" name="_csrf" value="' . e($csrf) . '">
            <label class="field"><span>访问密码</span>
                <input type="password" name="password" autofocus required>
            </label>
            <button class="btn btn-primary auth-submit" type="submit">查看文档</button>
        </form>');
}

/* ---- 记一次访问：条件更新，避免并发超过 max_views ---- */
$pdo = db();
$upd = $pdo->prepare(
    'UPDATE share_links
     SET views = views + 1, last_viewed_at = NOW()
     WHERE id = ?
       AND revoked_at IS NULL
       AND (expires_at IS NULL OR expires_at > NOW())
       AND (max_views IS NULL OR views < max_views)'
);
$upd->execute([(int)$link['link_id']]);
if ($upd->rowCount() === 0) {
    http_response_code(410);
    share_notice('访问次数已用完', '这条链接设了访问次数上限，现在已经看不了了。');
}
$viewStmt = $pdo->prepare('SELECT views FROM share_links WHERE id = ?');
$viewStmt->execute([(int)$link['link_id']]);
$viewsNow = (int)$viewStmt->fetchColumn();

try {
    $pdo->prepare(
        'INSERT INTO share_views (link_id, doc_id, ip, user_agent, referer, created_at)
         VALUES (?, ?, ?, ?, ?, NOW())'
    )->execute([
        (int)$link['link_id'],
        (int)($doc['doc_id'] ?? 0) ?: 0,
        $_SERVER['REMOTE_ADDR'] ?? null,
        mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255, 'UTF-8'),
        mb_substr((string)($_SERVER['HTTP_REFERER'] ?? ''), 0, 255, 'UTF-8'),
    ]);
} catch (Throwable $e) {
    // 访问日志失败不影响看文档
}

$content = sanitize_html($doc['content']);
$content = media_public_content($content, $t, !empty($link['expires_at']) ? (int)strtotime((string)$link['expires_at']) : 0);
$title   = $doc['title'] !== '' ? $doc['title'] : '未命名文档';
$chars   = mb_strlen(trim(strip_tags($content)), 'UTF-8');
$linkRole = (($link['role'] ?? 'view') === 'comment') ? 'comment' : 'view';
$publicComments = $linkRole === 'comment' ? comment_list((int)$doc['doc_id'], true) : [];

$viewsText = '已查看 ' . $viewsNow . ' 次';
if (!empty($link['max_views'])) {
    $viewsText = '已查看 ' . $viewsNow . ' / ' . (int)$link['max_views'] . ' 次';
}
$expireText = '';
if (!empty($link['expires_at'])) {
    $expireText = ' · ' . date('Y-m-d H:i', strtotime($link['expires_at'])) . ' 到期';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body class="editor-body public-page">
<header class="editor-topbar">
    <div class="brand"><span class="brand-mark">文</span><?= e(site_name()) ?></div>
    <div class="spacer"></div>
    <span class="readonly-badge"><?= $linkRole === 'comment' ? '可评论分享' : '只读分享' ?></span>
    <a class="btn btn-ghost btn-sm" href="login.php">我也要写</a>
</header>

<div class="share-watermark" aria-hidden="true">
    <?php for ($i = 0; $i < 9; $i++): ?><span><?= e(site_name()) ?> · <?= $linkRole === 'comment' ? '可评论分享' : '只读分享' ?></span><?php endfor; ?>
</div>

<div class="paper-wrap">
    <div class="paper">
        <div class="doc-meta">
            <span>更新于 <?= e(full_time($doc['updated_at'])) ?></span>
            <span><?= (int)$chars ?> 字</span>
        </div>
        <h1 class="pub-title"><?= e($title) ?></h1>
        <div id="reader"><?= $content ?></div>
        <p class="pub-foot"><?= $linkRole === 'comment' ? '此页面可评论，内容归文档作者所有' : '此页面为只读分享，内容归文档作者所有' ?> · <?= e($viewsText . $expireText) ?></p>
    </div>

    <?php if ($linkRole === 'comment'): ?>
    <section class="public-comments" id="public-comments">
        <div class="public-comments-head">
            <h2>评论 <span id="public-comment-count"><?= count($publicComments) ?></span></h2>
            <p>这里只显示对外公开的评论；站内讨论默认不会出现在此页。访客留言会同步到作者的编辑器评论面板。</p>
        </div>
        <div class="comment-list" id="public-comment-list">
            <?php foreach ($publicComments as $c): ?>
                <article class="comment-item<?= $c['resolved'] ? ' is-resolved' : '' ?>">
                    <div class="comment-head">
                        <strong><?= e($c['author']) ?></strong>
                        <?php if ($c['guest']): ?><span class="comment-guest">访客</span><?php endif; ?>
                        <span><?= e($c['time_label']) ?></span>
                        <?php if ($c['resolved']): ?><span class="comment-resolved">已解决</span><?php endif; ?>
                    </div>
                    <?php if ($c['quote'] !== ''): ?><blockquote class="comment-quote"><?= e($c['quote']) ?></blockquote><?php endif; ?>
                    <p class="comment-body"><?= nl2br(e($c['body'])) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
        <div class="comment-empty" id="public-comment-empty"<?= count($publicComments) ? ' hidden' : '' ?>>还没有公开评论，写下第一条。</div>
        <form class="public-comment-form" id="public-comment-form">
            <label class="field">
                <span>你的称呼</span>
                <input id="public-guest-name" maxlength="20" placeholder="例如：客户 A" required>
            </label>
            <label class="field">
                <span>评论内容</span>
                <textarea id="public-comment-body" rows="3" maxlength="1000" placeholder="写下你的意见…" required></textarea>
            </label>
            <div class="composer-foot">
                <button class="btn btn-primary btn-sm" type="submit">发表评论</button>
                <span class="modal-tip" id="public-comment-tip"></span>
            </div>
        </form>
    </section>
    <?php endif; ?>
</div>

<?php if ($linkRole === 'comment'): ?>
<script>
window.PUBLIC_DOC = {
    id: <?= (int)$doc['doc_id'] ?>,
    token: <?= json_for_script($t) ?>,
    csrf: <?= json_for_script($csrf) ?>,
    commentsUrl: 'comments.php'
};
</script>
<script src="assets/public-comments.js?v=<?= ASSET_VERSION ?>"></script>
<?php endif; ?>
</body>
</html>
