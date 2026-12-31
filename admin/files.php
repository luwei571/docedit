<?php
/**
 * 文件库管理：全站原件、后台代传、查看器 / 打印 / 转可编辑入口、下载、删除。
 */

require_once __DIR__ . '/../lib/admin.php';
require_once __DIR__ . '/../lib/util.php';
require_once __DIR__ . '/../lib/files.php';

$user = require_admin();
$pdo  = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    admin_ok();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'upload') {
        if (!isset($_FILES['file'])) {
            admin_flash_set('没有收到文件。', 'err');
        } else {
            $res = file_store($_FILES['file'], (int)$user['id']);
            if ($res['ok']) {
                admin_log('上传文件', 'file', (int)$res['row']['id'], $res['row']['name']);
                admin_flash_set('已上传「' . $res['row']['name'] . '」，可直接打开查看器。');
            } else {
                admin_flash_set($res['error'], 'err');
            }
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $row = file_get_any($id);
        if ($row && file_delete_any($id)) {
            admin_log('删除文件', 'file', $id, $row['name']);
            admin_flash_set('已删除「' . $row['name'] . '」。');
        } else {
            admin_flash_set('文件不存在或已删除。', 'err');
        }
    }
    redirect('files.php');
}

$q   = trim((string)($_GET['q'] ?? ''));
$ext = (string)($_GET['ext'] ?? '');
$status = (string)($_GET['status'] ?? '');
$page = max(1, (int)($_GET['p'] ?? 1));
$per  = 60;
$total = file_count_all($q, $ext, $status);
$pages = max(1, (int)ceil($total / $per));
$page = min($page, $pages);
$rows = file_list_all_page($q, $ext, $status, $per, ($page - 1) * $per);
$totalBytes = file_sum_bytes_all($q, $ext, $status);

admin_header('文件库', 'files', '原件');
?>

<div class="adm-toolbar">
    <form class="adm-search" method="get" action="files.php">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="搜索文件名…">
        <button class="adm-btn adm-btn-sm" type="submit">搜索</button>
    </form>
    <form method="get" action="files.php">
        <input type="hidden" name="q" value="<?= e($q) ?>">
        <select class="adm-select" name="ext" onchange="this.form.submit()">
            <option value="">全部类型</option>
            <?php foreach (FILE_ALLOWED as $e): ?>
                <option value="<?= e($e) ?>"<?= $ext === $e ? ' selected' : '' ?>><?= e(strtoupper($e)) ?></option>
            <?php endforeach; ?>
        </select>
        <select class="adm-select" name="status" onchange="this.form.submit()">
            <option value="">全部状态</option>
            <option value="ready"<?= $status === 'ready' ? ' selected' : '' ?>>正常 / 可查看</option>
            <option value="failed"<?= $status === 'failed' ? ' selected' : '' ?>>转换失败</option>
        </select>
    </form>
    <span class="adm-badge is-info">共 <?= (int)$total ?> 个 · <?= e(human_size($totalBytes)) ?></span>
</div>

<section class="adm-card" style="margin-bottom:18px">
    <div class="adm-card-head">
        <div><h2>后台代传文件</h2><p>只接收 PDF / .docx / .xlsx / .pptx；.doc / .wps / .rtf / .docm / .dotx 请先另存为 .docx，低配版不安装 LibreOffice、不做后台转换 · 单份不超过 <?= (int)file_max_mb() ?>MB</p></div>
    </div>
    <div class="adm-card-body">
        <form method="post" enctype="multipart/form-data" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
            <?= admin_csrf_input() ?>
            <input type="hidden" name="action" value="upload">
            <input type="file" name="file" accept=".pdf,.docx,.xlsx,.pptx" required>
            <button class="adm-btn adm-btn-primary" type="submit">上传到文件库</button>
        </form>
    </div>
</section>

<section class="adm-card">
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead><tr><th>文件</th><th>状态</th><th>类型</th><th>大小</th><th>归属</th><th>上传时间</th><th style="text-align:right">操作</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td class="title-cell"><strong><?= e($r['name']) ?></strong><small>文件 #<?= (int)$r['id'] ?></small></td>
                    <td><?= admin_badge(file_status_text($r), file_status_tone($r)) ?></td>
                    <td><?= admin_badge(file_kind_label($r), 'info') ?></td>
                    <td class="num"><?= e(human_size((int)$r['size'])) ?></td>
                    <td><?= e($r['username']) ?></td>
                    <td class="muted"><?= e(human_time($r['created_at'])) ?></td>
                    <td>
                        <div class="actions">
                            <a class="adm-btn adm-btn-sm" href="../file.php?id=<?= (int)$r['id'] ?>">打开查看器</a>
                            <a class="adm-btn adm-btn-sm" href="../file_raw.php?id=<?= (int)$r['id'] ?>&dl=1">下载</a>
                            <form method="post" style="margin:0" onsubmit="return confirm('删除原件「<?= e(addslashes($r['name'])) ?>」？不可恢复。');"><?= admin_csrf_input() ?>
                                <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <button class="adm-btn adm-btn-sm adm-btn-danger" type="submit">删除</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="7" class="adm-empty"><span class="mark">档</span>没有符合条件的文件</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pages > 1): ?>
        <div class="adm-pager" style="margin-top:16px">
            <span>第 <?= (int)$page ?> / <?= (int)$pages ?> 页</span>
            <?php
            $baseQuery = ['q' => $q, 'ext' => $ext, 'status' => $status];
            if ($page > 1): ?><a class="adm-btn adm-btn-sm" href="files.php?<?= e(http_build_query($baseQuery + ['p' => $page - 1])) ?>">上一页</a><?php endif; ?>
            <?php if ($page < $pages): ?><a class="adm-btn adm-btn-sm" href="files.php?<?= e(http_build_query($baseQuery + ['p' => $page + 1])) ?>">下一页</a><?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<?php admin_footer(); ?>
