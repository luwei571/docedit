<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/textdiff.php';

$user = require_login();
$docId = (int)($_GET['doc'] ?? 0);
$aId = (int)($_GET['a'] ?? 0);
$bId = (int)($_GET['b'] ?? 0);

$doc = doc_get_for_user($docId, $user);
if (!$doc) {
    http_response_code(404);
    echo '文档不存在或没有查看权限。';
    exit;
}

$pdo = db();
$allSt = $pdo->prepare('SELECT id, name, title, content, chars, created_at FROM doc_versions WHERE doc_id = ? ORDER BY id ASC');
$allSt->execute([$docId]);
$allVersions = $allSt->fetchAll();
$byId = [];
foreach ($allVersions as $v) {
    $byId[(int)$v['id']] = $v;
}

function diff_pick_version(int $id, array $doc, array $byId, array $user): array
{
    if ($id > 0) {
        if (!isset($byId[$id])) return [];
        $v = $byId[$id];
        return [
            'label' => ($v['name'] !== null && $v['name'] !== '') ? $v['name'] : ('#' . $id),
            'time'  => (string)$v['created_at'],
            'title' => (string)$v['title'],
            'content' => (string)$v['content'],
            'chars' => (int)$v['chars'],
        ];
    }
    return [
        'label' => '当前版本',
        'time'  => (string)$doc['updated_at'],
        'title' => (string)$doc['title'],
        'content' => (string)$doc['content'],
        'chars' => mb_strlen(trim(strip_tags((string)$doc['content'])), 'UTF-8'),
    ];
}

if ($aId === 0 && $bId === 0) {
    $bId = $allVersions ? (int)end($allVersions)['id'] : 0;
}
$left = diff_pick_version($aId, $doc, $byId, $user);
$right = diff_pick_version($bId, $doc, $byId, $user);
if (!$left || !$right) {
    http_response_code(404);
    echo '版本不存在。';
    exit;
}

$leftText = diff_html_to_text($left['content']);
$rightText = diff_html_to_text($right['content']);
$ops = text_diff_ops($leftText, $rightText);
$pairs = text_diff_pairs($ops);

$added = 0; $removed = 0; $changed = 0;
foreach ($ops as $op) {
    if ($op['type'] === 'add') $added++;
    if ($op['type'] === 'del') $removed++;
}
foreach ($pairs as $p) {
    if ($p['type'] === 'change' && $p['left'] !== null && $p['right'] !== null) $changed++;
}
$csrf = csrf_token();
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>版本对比 · <?= e($doc['title']) ?> · <?= e(site_name()) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>

<main class="page diff-page">
    <div class="page-head">
        <div>
            <h1 class="page-title">版本对比</h1>
            <p class="page-sub"><?= e($doc['title']) ?> · 逐行对照，红底是删除、绿底是新增，词级差异会单独标出。</p>
        </div>
        <div class="head-actions">
            <a class="btn btn-ghost" href="history.php?doc=<?= (int)$docId ?>">版本历史</a>
            <a class="btn btn-ghost" href="editor.php?id=<?= (int)$docId ?>">返回文档</a>
        </div>
    </div>

    <form class="diff-picker" method="get" action="version_diff.php">
        <input type="hidden" name="doc" value="<?= (int)$docId ?>">
        <label class="field">
            <span>左侧（旧）</span>
            <select name="a">
                <option value="0"<?= $aId === 0 ? ' selected' : '' ?>>当前版本（<?= e(full_time($doc['updated_at'])) ?>）</option>
                <?php foreach ($allVersions as $v): ?>
                    <option value="<?= (int)$v['id'] ?>"<?= $aId === (int)$v['id'] ? ' selected' : '' ?>><?= e($v['name'] ?: ('#' . $v['id'])) ?> · <?= e(full_time($v['created_at'])) ?> · <?= (int)$v['chars'] ?> 字</option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="field">
            <span>右侧（新）</span>
            <select name="b">
                <option value="0"<?= $bId === 0 ? ' selected' : '' ?>>当前版本（<?= e(full_time($doc['updated_at'])) ?>）</option>
                <?php foreach ($allVersions as $v): ?>
                    <option value="<?= (int)$v['id'] ?>"<?= $bId === (int)$v['id'] ? ' selected' : '' ?>><?= e($v['name'] ?: ('#' . $v['id'])) ?> · <?= e(full_time($v['created_at'])) ?> · <?= (int)$v['chars'] ?> 字</option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn btn-primary" type="submit">对比</button>
    </form>

    <?php if ($leftText === $rightText): ?>
        <div class="alert alert-ok">两个版本正文完全相同。</div>
    <?php endif; ?>

    <section class="diff-summary">
        <span class="diff-stat add">+<?= $added ?> 行</span>
        <span class="diff-stat del">−<?= $removed ?> 行</span>
        <span class="diff-stat"><?= $changed ?> 行有词级改动</span>
        <span class="muted">左 <?= (int)$left['chars'] ?> 字 / 右 <?= (int)$right['chars'] ?> 字</span>
    </section>

    <section class="diff-card">
        <div class="diff-heads">
            <div>
                <h2><?= e($left['label']) ?></h2>
                <p><?= e($left['time']) ?> · <?= e($left['title']) ?></p>
            </div>
            <div>
                <h2><?= e($right['label']) ?></h2>
                <p><?= e($right['time']) ?> · <?= e($right['title']) ?></p>
            </div>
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
                <div class="diff-cell left">
                    <span class="ln"><?= $pair['left'] !== null ? $lnL++ : '' ?></span>
                    <span class="line"><?= $inlineLeft ?></span>
                </div>
                <div class="diff-cell right">
                    <span class="ln"><?= $pair['right'] !== null ? $lnR++ : '' ?></span>
                    <span class="line"><?= $inlineRight ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
</main>
</body>
</html>
