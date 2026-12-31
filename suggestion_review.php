<?php
/** 建议稿差异：源文档当前正文 vs 建议稿草稿。 */
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/pmjson.php';
require_once __DIR__ . '/lib/textdiff.php';
require_once __DIR__ . '/lib/suggestions.php';

$user = require_login();
$suggestionId = (int)($_GET['id'] ?? 0);
$stmt = db()->prepare('SELECT * FROM doc_suggestions WHERE id = ?');
$stmt->execute([$suggestionId]);
$s = $stmt->fetch();
if (!$s) { http_response_code(404); exit('建议稿不存在。'); }
$stmt = db()->prepare('SELECT username FROM users WHERE id = ?');
$stmt->execute([(int)$s['user_id']]);
$authorName = (string)($stmt->fetchColumn() ?: '同事');
$source = doc_get_for_user((int)$s['source_doc_id'], $user);
$draft = doc_get_for_user((int)$s['draft_doc_id'], $user);
if (!$source || !$draft) { http_response_code(404); exit('源文档或草稿不存在。'); }
if (!doc_can_manage((string)$source['role'])) { http_response_code(403); exit('只有源文档所有者可以查看建议稿差异。'); }

function suggestion_doc_html(array $doc): string
{
    $html = ($doc['doc_format'] ?? '') === 'json' && !empty($doc['content_json'])
        ? pmjson_to_html((string)$doc['content_json'])
        : (string)($doc['content'] ?? '');
    return sanitize_html($html);
}

$leftHtml = suggestion_doc_html($source);
$rightHtml = suggestion_doc_html($draft);
$leftText = diff_html_to_text($leftHtml);
$rightText = diff_html_to_text($rightHtml);
$ops = text_diff_ops($leftText, $rightText);
$pairs = text_diff_pairs($ops);
$added = 0; $removed = 0;
foreach ($ops as $op) {
    if ($op['type'] === 'add') $added++;
    if ($op['type'] === 'del') $removed++;
}
$statusLabels = ['open' => '待处理', 'accepted' => '已接受', 'rejected' => '已驳回'];
$csrf = csrf_token();
$initial = mb_substr((string)$user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>建议稿差异 · <?= e($source['title']) ?> · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>
<main class="page diff-page">
    <div class="page-head">
        <div>
            <a class="back-link" href="doc_suggestions.php?id=<?= (int)$s['source_doc_id'] ?>">← 返回建议稿列表</a>
            <h1 class="page-title">建议稿差异</h1>
            <p class="page-sub"><?= e($source['title']) ?> · <span class="badge<?= $s['status'] === 'open' ? ' warn' : '' ?>"><?= e($statusLabels[(string)$s['status']] ?? (string)$s['status']) ?></span></p>
        </div>
        <div class="head-actions">
            <a class="btn btn-ghost" href="editor.php?id=<?= (int)$s['draft_doc_id'] ?>">打开草稿</a>
            <a class="btn btn-ghost" href="editor.php?id=<?= (int)$s['source_doc_id'] ?>">返回源文档</a>
        </div>
    </div>

    <?php if ($leftText === $rightText): ?><div class="alert alert-ok">建议稿正文与源文档当前正文完全相同。</div><?php endif; ?>
    <section class="diff-summary">
        <span class="diff-stat add">+<?= $added ?> 行</span>
        <span class="diff-stat del">−<?= $removed ?> 行</span>
        <span class="muted">左 <?= mb_strlen($leftText, 'UTF-8') ?> 字 / 右 <?= mb_strlen($rightText, 'UTF-8') ?> 字</span>
    </section>

    <?php if ($s['status'] === 'open'): ?>
    <form method="post" action="doc_suggestions.php?id=<?= (int)$s['source_doc_id'] ?>" class="suggest-actions panel">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="suggestion_id" value="<?= (int)$s['id'] ?>">
        <input type="text" name="note" maxlength="500" placeholder="处理意见（可选）">
        <button class="btn btn-primary" name="decision" value="accepted" type="submit">接受并写回源文档</button>
        <button class="btn btn-ghost" name="decision" value="rejected" type="submit">驳回</button>
    </form>
    <?php endif; ?>

    <section class="diff-card">
        <div class="diff-heads">
            <div><h2>源文档当前正文</h2><p><?= e(full_time((string)$source['updated_at'])) ?></p></div>
            <div><h2>建议稿</h2><p><?= e(full_time((string)$draft['updated_at'])) ?> · <?= e($authorName) ?></p></div>
        </div>
        <div class="diff-table">
            <?php
            $lnL = 1; $lnR = 1;
            foreach ($pairs as $pair):
                $inlineLeft = ''; $inlineRight = '';
                if ($pair['type'] === 'same') {
                    $text = htmlspecialchars($pair['left'], ENT_QUOTES, 'UTF-8');
                    $inlineLeft = $inlineRight = $text;
                } elseif ($pair['left'] !== null && $pair['right'] !== null) {
                    [$inlineLeft, $inlineRight] = diff_inline_html($pair['left'], $pair['right']);
                } else {
                    $inlineLeft = $pair['left'] !== null ? htmlspecialchars($pair['left'], ENT_QUOTES, 'UTF-8') : '';
                    $inlineRight = $pair['right'] !== null ? htmlspecialchars($pair['right'], ENT_QUOTES, 'UTF-8') : '';
                }
                $rowClass = $pair['type'] === 'change' ? ($pair['left'] === null ? 'add-row' : ($pair['right'] === null ? 'del-row' : 'change-row')) : 'same-row';
            ?>
            <div class="diff-row <?= $rowClass ?>">
                <div class="diff-cell left"><span class="ln"><?= $pair['left'] !== null ? $lnL++ : '' ?></span><span class="line"><?= $inlineLeft ?></span></div>
                <div class="diff-cell right"><span class="ln"><?= $pair['right'] !== null ? $lnR++ : '' ?></span><span class="line"><?= $inlineRight ?></span></div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
</main>
</body>
</html>
