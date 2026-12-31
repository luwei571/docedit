<?php
/**
 * 媒体库：正文图片的浏览、体积统计、引用检查、删除。
 * 体积优先读 media_images 索引；列表仍按 uploads 目录分页扫描。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';
require_once __DIR__ . '/../lib/files.php';
require_once __DIR__ . '/../lib/image.php';
require_once __DIR__ . '/../lib/media.php';

$user = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_ok();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'upload') {
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            admin_flash_set('没有收到图片，或上传失败。', 'err');
        } else {
            $f = $_FILES['file'];
            if ((int)$f['size'] > image_max_mb() * 1024 * 1024) {
                admin_flash_set('图片不能超过 ' . image_max_mb() . 'MB。', 'err');
            } else {
                $res = image_store($f);
                if ($res['ok']) {
                    admin_log(!empty($res['dedup']) ? '复用图片' : '上传图片', 'media', null, $res['url']);
                    admin_flash_set((!empty($res['dedup']) ? '内容相同，已复用已有图片：' : '图片已上传：') . $res['url']);
                } else {
                    admin_flash_set($res['error'], 'err');
                }
            }
        }
    } elseif ($action === 'delete') {
        $rel = (string)($_POST['rel'] ?? '');
        $res = media_delete($rel);
        if ($res['ok']) {
            admin_log('删除图片', 'media', null, $rel);
            admin_flash_set('已删除图片 ' . $rel);
        } else {
            admin_flash_set($res['error'], 'err');
        }
    } elseif ($action === 'cleanup') {
        $res = media_cleanup_orphans();
        admin_log('清理孤儿图片', 'media', null, '删除 ' . $res['deleted'] . ' 张 / ' . $res['failed'] . ' 张失败');
        admin_flash_set('已清理 ' . $res['deleted'] . ' 张未引用图片，释放 ' . human_size($res['bytes']) . ($res['failed'] ? '，' . $res['failed'] . ' 张删除失败' : '') . '。');
    }
    redirect('media.php');
}

$checkRefs = !empty($_GET['refs']);
$page  = max(1, (int)($_GET['p'] ?? 1));
$per   = 60;
$all   = media_scan();
$totals = media_totals();
$total = $totals['count'] ?: count($all);
$pages = max(1, (int)ceil($total / $per));
$rows  = array_slice($all, ($page - 1) * $per, $per);
$bytes = $totals['bytes'];
$refCounts = $checkRefs ? media_ref_counts(array_column($rows, 'rel')) : [];

admin_header('媒体库', 'media', '图片');
?>

<div class="adm-toolbar">
    <span class="adm-badge is-info"><?= (int)$total ?> 张 · <?= e(human_size($bytes)) ?></span>
    <?php if (!$checkRefs): ?>
        <a class="adm-btn adm-btn-sm" href="media.php?refs=1">检查引用情况</a>
    <?php else: ?>
        <span class="adm-badge is-warn">已按批检查本页图片引用（每 40 张一次查询）</span>
        <a class="adm-btn adm-btn-sm" href="media.php">关闭检查</a>
    <?php endif; ?>
    <span class="muted" style="font-size:12px;color:var(--muted)">删除前会再查一次引用（含回收站文档），正文还在用的图不会被删。</span>
    <form method="post" style="margin:0" onsubmit="return confirm('删除所有没有被正文或回收站文档引用的图片？此操作不可恢复。');">
        <?= admin_csrf_input() ?>
        <input type="hidden" name="action" value="cleanup">
        <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">清理孤儿图片</button>
    </form>
</div>

<section class="adm-card">
    <div class="adm-card-head">
        <div><h2>上传图片</h2><p>走和编辑器相同的重编码与缩略图流程，单张不超过 <?= (int)image_max_mb() ?>MB；上传后可在正文里引用</p></div>
    </div>
    <div class="adm-card-body">
        <form method="post" enctype="multipart/form-data" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <?= admin_csrf_input() ?>
            <input type="hidden" name="action" value="upload">
            <input type="file" name="file" accept="image/jpeg,image/png,image/gif,image/webp" required>
            <button class="adm-btn adm-btn-primary" type="submit">上传到媒体库</button>
        </form>
    </div>
</section>

<?php if (!$rows): ?>
    <section class="adm-card"><div class="adm-empty"><span class="mark">图</span>还没有上传过图片</div></section>
<?php else: ?>
    <div class="adm-media-grid">
        <?php foreach ($rows as $m): ?>
            <?php $refs = $checkRefs ? ($refCounts[$m['rel']] ?? 0) : null; ?>
            <article class="adm-media-card">
                <a class="adm-media-thumb" href="../<?= e($m['url']) ?>" target="_blank" rel="noopener">
                    <img src="../<?= e($m['thumb_url']) ?>" alt="" loading="lazy">
                </a>
                <div class="adm-media-body">
                    <div class="adm-media-name"><?= e($m['name']) ?></div>
                    <div class="adm-media-meta">
                        <span><?= e(human_size($m['size'])) ?> · <?= e(date('m-d H:i', $m['mtime'])) ?></span>
                        <?php if ($refs !== null): ?>
                            <?= $refs > 0 ? admin_badge('引用 ' . $refs, 'ok') : admin_badge('未引用', 'warn') ?>
                        <?php endif; ?>
                    </div>
                    <div style="display:flex;gap:6px;margin-top:8px">
                        <a class="adm-btn adm-btn-sm" href="../<?= e($m['url']) ?>" target="_blank" rel="noopener">原图</a>
                        <form method="post" style="margin:0" onsubmit="return confirm('删除这张图片？确认它没被正文引用。');">
                            <?= admin_csrf_input() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="rel" value="<?= e($m['rel']) ?>">
                            <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">删除</button>
                        </form>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <?php if ($pages > 1): ?>
        <div class="adm-pager" style="margin-top:16px">
            <span>第 <?= (int)$page ?> / <?= (int)$pages ?> 页</span>
            <?php if ($page > 1): ?><a class="adm-btn adm-btn-sm" href="media.php?<?= e(http_build_query(['p' => $page - 1, 'refs' => $checkRefs ? 1 : null])) ?>">上一页</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="adm-btn adm-btn-sm" href="media.php?<?= e(http_build_query(['p' => $page + 1, 'refs' => $checkRefs ? 1 : null])) ?>">下一页</a><?php endif; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php admin_footer(); ?>
