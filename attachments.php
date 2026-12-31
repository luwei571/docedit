<?php
/**
 * 文档附件 / 来源材料：文件挂在文档上，不单独生成文档对象。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/files.php';

$user = require_login();
$docId = (int)($_GET['doc'] ?? 0);
$doc = doc_get_for_user($docId, $user);
if (!$doc) {
    http_response_code(404);
    exit('文档不存在或你没有访问权限。');
}
$canUpload = doc_can_edit((string)$doc['role']);

$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } else {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'upload' && $canUpload) {
            $uploaded = 0;
            $errors = [];
            if (isset($_FILES['files']) && is_array($_FILES['files']['name'])) {
                for ($i = 0; $i < count($_FILES['files']['name']); $i++) {
                    $f = [
                        'name' => $_FILES['files']['name'][$i],
                        'type' => $_FILES['files']['type'][$i] ?? '',
                        'tmp_name' => $_FILES['files']['tmp_name'][$i] ?? '',
                        'error' => $_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                        'size' => $_FILES['files']['size'][$i] ?? 0,
                    ];
                    $res = file_store($f, (int)$user['id'], false);
                    if (empty($res['ok'])) {
                        $errors[] = (string)$f['name'] . '：' . (string)($res['error'] ?? '上传失败');
                        continue;
                    }
                    $fileId = (int)$res['row']['id'];
                    $stmt = db()->prepare(
                        'INSERT INTO doc_attachments (doc_id, file_id, created_by, created_at)
                         VALUES (?, ?, ?, NOW())
                         ON DUPLICATE KEY UPDATE created_at = created_at'
                    );
                    $stmt->execute([$docId, $fileId, (int)$user['id']]);
                    $uploaded++;
                }
            }
            if ($uploaded > 0) {
                $notice = '已添加 ' . $uploaded . ' 个附件' . ($errors ? '，' . count($errors) . ' 个失败' : '') . '。';
            }
            if ($errors) $error = implode("\n", $errors);
        } elseif ($action === 'detach' && $canUpload) {
            $fileId = (int)($_POST['file_id'] ?? 0);
            db()->prepare('DELETE FROM doc_attachments WHERE doc_id = ? AND file_id = ?')->execute([$docId, $fileId]);
            $notice = '已从这篇文档移除附件（文件仍保留在文件库）。';
        }
    }
}

$stmt = db()->prepare(
    'SELECT da.id, da.created_at, f.*
     FROM doc_attachments da JOIN files f ON f.id = da.file_id
     WHERE da.doc_id = ? ORDER BY da.id DESC'
);
$stmt->execute([$docId]);
$attachments = $stmt->fetchAll();
$csrf = csrf_token();
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>附件 · <?= e($doc['title']) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'docs'); ?>

<main class="page narrow-page">
    <div class="page-head">
        <div>
            <h1 class="page-title">文档附件</h1>
            <p class="page-sub">来源材料、参考文件、会议录音等都可以挂在这篇文档上；附件不单独生成文档。</p>
        </div>
        <a class="btn btn-ghost btn-sm" href="editor.php?id=<?= (int)$docId ?>">回编辑器</a>
    </div>

    <?php if ($error !== ''): ?><div class="alert"><?= nl2br(e($error)) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="alert alert-ok"><?= e($notice) ?></div><?php endif; ?>

    <?php if ($canUpload): ?>
    <form class="upload-box" method="post" enctype="multipart/form-data">
        <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="upload">
        <div class="upload-copy">
            <strong>添加附件</strong>
            <span>可一次选多份；只接收 PDF / .docx / .xlsx / .pptx，旧格式请先另存为 .docx。单份不超过 <?= (int)file_max_mb() ?>MB。</span>
        </div>
        <input class="file-input" type="file" name="files[]" multiple required>
        <button class="btn btn-primary" type="submit">上传附件</button>
    </form>
    <?php endif; ?>

    <section class="attachment-list">
        <?php if (!$attachments): ?>
            <div class="empty compact"><p>还没有附件。<?= $canUpload ? '上传来源材料后，协作者都能在这里下载。' : '上传权限属于可编辑者。' ?></p></div>
        <?php else: ?>
            <?php foreach ($attachments as $a): ?>
                <article class="attachment-row">
                    <div class="attachment-main">
                        <a class="attachment-name" href="file_raw.php?id=<?= (int)$a['id'] ?>&dl=1"><?= e($a['name']) ?></a>
                        <span class="attachment-meta"><?= e(human_size((int)$a['size'])) ?> · <?= e(file_status_text($a)) ?> · 添加于 <?= e(human_time((string)$a['created_at'])) ?></span>
                    </div>
                    <div class="attachment-actions">
                        <?php if (file_has_normalized_view($a)): ?>
                            <a class="linkish" href="file_raw.php?id=<?= (int)$a['id'] ?>&mode=view" target="_blank" rel="noopener">预览</a>
                        <?php endif; ?>
                        <a class="linkish" href="file_raw.php?id=<?= (int)$a['id'] ?>&dl=1" download>下载</a>
                        <?php if ($canUpload): ?>
                        <form method="post" style="margin:0" onsubmit="return confirm('从这篇文档移除这个附件？');">
                            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="detach">
                            <input type="hidden" name="file_id" value="<?= (int)$a['id'] ?>">
                            <button class="linkish danger" type="submit">移除</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
