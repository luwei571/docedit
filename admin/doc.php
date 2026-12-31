<?php
/**
 * 后台文档详情：只读预览 + 快捷操作。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';
require_once __DIR__ . '/../lib/html.php';
require_once __DIR__ . '/../lib/pmjson.php';
require_once __DIR__ . '/../lib/trash.php';

$user = require_admin();
$pdo  = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_ok();
    $id = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    $st = $pdo->prepare('SELECT id, title, deleted_at FROM documents WHERE id = ?');
    $st->execute([$id]);
    $d = $st->fetch();
    if (!$d) {
        admin_flash_set('文档不存在。', 'err');
        redirect('docs.php');
    }
    if ($action === 'trash') {
        trash_soft_delete_any($id);
        admin_log('移入回收站', 'document', $id, $d['title']);
        admin_flash_set('已移入回收站。');
    } elseif ($action === 'restore') {
        trash_restore_any($id);
        admin_log('还原文档', 'document', $id, $d['title']);
        admin_flash_set('已还原。');
    } elseif ($action === 'purge') {
        trash_purge_any($id);
        admin_log('彻底删除文档', 'document', $id, $d['title']);
        admin_flash_set('已彻底删除。');
        redirect('docs.php?status=trash');
    }
    redirect('doc.php?id=' . $id);
}

$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare(
    'SELECT d.id, d.user_id, d.title, d.content, d.content_json, d.doc_format, d.source_file_id,
            d.created_at, d.updated_at, d.deleted_at, u.username,
            (SELECT COUNT(*) FROM share_links s WHERE s.doc_id = d.id AND s.revoked_at IS NULL) AS share_count
     FROM documents d JOIN users u ON u.id = d.user_id
     WHERE d.id = ?'
);
$st->execute([$id]);
$doc = $st->fetch();

if (!$doc) {
    admin_header('文档不存在', 'docs', '文档');
    echo '<div class="adm-card"><div class="adm-empty"><span class="mark">⌕</span>这篇文档不存在，可能已经被彻底删除。</div></div>';
    admin_footer();
    exit;
}

$html = '';
if (($doc['doc_format'] ?? '') === 'json' && !empty($doc['content_json'])) {
    $json = json_decode((string)$doc['content_json'], true);
    if (is_array($json)) {
        $html = pmjson_to_html($json);
    }
}
if ($html === '') {
    $html = sanitize_html((string)$doc['content']);
}
$isTrash = !empty($doc['deleted_at']);
$chars = mb_strlen(trim(strip_tags($html)), 'UTF-8');

admin_header($doc['title'] ?: '未命名文档', 'docs', '文档 #' . (int)$doc['id']);
?>

<div class="adm-preview-actions">
    <a class="adm-btn adm-btn-sm" href="docs.php">← 文档列表</a>
    <?php if (!$isTrash): ?>
        <a class="adm-btn adm-btn-sm adm-btn-primary" href="../editor.php?id=<?= (int)$doc['id'] ?>">在编辑器中打开</a>
        <a class="adm-btn adm-btn-sm" href="../export_docx.php?id=<?= (int)$doc['id'] ?>&tpl=<?= $doc['source_file_id'] ? 1 : 0 ?>">导出 .docx</a>
        <a class="adm-btn adm-btn-sm" href="shares.php?doc=<?= (int)$doc['id'] ?>">分享链接（<?= (int)$doc['share_count'] ?>）</a>
        <form method="post" style="margin:0" onsubmit="return confirm('把这篇文档移入回收站？');">
            <?= admin_csrf_input() ?><input type="hidden" name="action" value="trash"><input type="hidden" name="id" value="<?= (int)$doc['id'] ?>">
            <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">移入回收站</button>
        </form>
    <?php else: ?>
        <span class="adm-badge is-warn">在回收站中，删除于 <?= e(human_time($doc['deleted_at'])) ?></span>
        <form method="post" style="margin:0"><?= admin_csrf_input() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int)$doc['id'] ?>">
            <button class="adm-btn adm-btn-sm" type="submit">还原</button>
        </form>
        <form method="post" style="margin:0" onsubmit="return confirm('彻底删除这篇文档？不可恢复。');"><?= admin_csrf_input() ?><input type="hidden" name="action" value="purge"><input type="hidden" name="id" value="<?= (int)$doc['id'] ?>">
            <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">彻底删除</button>
        </form>
    <?php endif; ?>
</div>

<div class="adm-doc-meta">
    <span>作者：<strong><?= e($doc['username']) ?></strong></span>
    <span>文档 #<?= (int)$doc['id'] ?></span>
    <span>格式：<?= $doc['doc_format'] === 'json' ? 'ProseMirror JSON' : 'HTML' ?></span>
    <span><?= (int)$chars ?> 字</span>
    <span>创建于 <?= e(full_time($doc['created_at'])) ?></span>
    <span>更新于 <?= e(full_time($doc['updated_at'])) ?></span>
    <?php if ($doc['source_file_id']): ?><span>模板来源：文件 #<?= (int)$doc['source_file_id'] ?></span><?php endif; ?>
</div>

<article class="adm-paper">
    <?= $html !== '' ? $html : '<p style="color:#999">这篇文档还是空的。</p>' ?>
</article>

<?php admin_footer(); ?>
