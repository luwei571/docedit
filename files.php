<?php
/**
 * 我的文件：上传 PDF / Word，只读预览 + A4 打印
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/files.php';

$user  = require_login();
$error = '';
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } elseif ($action === 'upload') {
        $uploaded = 0;
        $errors = [];
        if (isset($_FILES['files']) && is_array($_FILES['files']['name'])) {
            $count = count($_FILES['files']['name']);
            for ($i = 0; $i < $count; $i++) {
                $f = [
                    'name' => $_FILES['files']['name'][$i],
                    'type' => $_FILES['files']['type'][$i] ?? '',
                    'tmp_name' => $_FILES['files']['tmp_name'][$i] ?? '',
                    'error' => $_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $_FILES['files']['size'][$i] ?? 0,
                ];
                $res = file_store($f, (int)$user['id']);
                if (!empty($res['ok'])) {
                    $uploaded++;
                } else {
                    $errors[] = (string)$f['name'] . '：' . (string)($res['error'] ?? '上传失败');
                }
            }
            if ($uploaded === 1 && !$errors) {
                redirect('files.php?uploaded=1');
            }
            if ($uploaded > 0) {
                $notice = '已上传 ' . $uploaded . ' 份文件' . ($errors ? '，' . count($errors) . ' 份失败' : '') . '。';
            }
            if ($errors) {
                $error = implode("\n", $errors);
            }
        } elseif (isset($_FILES['file'])) {
            $res = file_store($_FILES['file'], (int)$user['id']);
            if ($res['ok']) {
                redirect('file.php?id=' . (int)$res['row']['id']);
            }
            $error = $res['error'];
        } else {
            $error = '没有收到文件。';
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if (file_delete($id, (int)$user['id'])) {
            $notice = '文件已删除。';
        } else {
            $error = '这个文件不存在或已经被删除。';
        }
    }
}

$page  = max(1, (int)($_GET['p'] ?? 1));
$per   = 60;
$q     = trim((string)($_GET['q'] ?? ''));
$total = $q !== '' ? file_count_search((int)$user['id'], $q) : file_count((int)$user['id']);
$pages = max(1, (int)ceil($total / $per));
$page  = min($page, $pages);
$files = $q !== '' ? file_list_search((int)$user['id'], $q, $per, ($page - 1) * $per) : file_list((int)$user['id'], $per, ($page - 1) * $per);
if (!empty($_GET['uploaded'])) {
    $notice = '文件已上传。';
}
$quotaText = file_quota_text((int)$user['id']);
$quotaMb = file_quota_mb();
$csrf  = csrf_token();
$initial = mb_substr($user['username'], 0, 1, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(site_name()) ?> · 我的文件</title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body>
<?php site_topbar($user, $csrf, 'files'); ?>

<main class="page">
    <div class="page-head">
        <div>
            <h1 class="page-title">我的文件</h1>
            <p class="page-sub">共 <?= (int)$total ?> 个 · 已用 <?= e($quotaText) ?> · 支持 PDF、Word（.docx / .doc）、Excel（.xlsx / .xls）、PPT（.pptx / .ppt）；标准格式可打印，旧格式提供纯文本预览。文件内容搜索覆盖 docx/xlsx/pptx/xls 与旧 .doc/.ppt；PDF 需服务器安装 pdftotext。</p>
        </div>
        <div class="head-actions">
            <form class="search page-search" method="get" action="files.php" role="search">
                <input type="search" name="q" value="<?= e($q) ?>" placeholder="搜文件名或文件内容" aria-label="搜索文件">
                <button class="search-submit" type="submit" title="搜索" aria-label="搜索">⌕</button>
                <?php if ($q !== ''): ?><a class="search-clear" href="files.php" title="清空搜索">✕</a><?php endif; ?>
            </form>
            <button class="btn btn-primary" type="button" id="upload-open">上传文件</button>
        </div>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert"><?= nl2br(e($error)) ?></div>
    <?php endif; ?>
    <?php if ($notice !== ''): ?>
        <div class="alert alert-ok"><?= e($notice) ?></div>
    <?php endif; ?>

    <?php if (isset($_GET['batch']) || isset($_GET['batch_error'])): ?>
        <div class="alert<?= isset($_GET['batch_error']) ? '' : ' alert-ok' ?>"><?= isset($_GET['batch_error']) ? e((string)$_GET['batch_error']) : '已删除 ' . (int)($_GET['batch'] ?? 0) . ' 个文件' . ((int)($_GET['batch_skip'] ?? 0) > 0 ? '，跳过 ' . (int)$_GET['batch_skip'] . ' 个' : '') . '。' ?></div>
    <?php endif; ?>

    <?php if (count($files) === 0): ?>
        <div class="empty">
            <div class="big">⇪</div>
            <p>还没有文件。点右上角「上传文件」选一份 PDF 或 Word 试试——打开后能直接按 A4 打印。</p>
        </div>
    <?php else: ?>
        <div class="list-head">
            <label class="batch-check-all"><input type="checkbox" id="batch-file-all"> 本页全选</label>
            <span class="list-summary">本页 <?= count($files) ?> 个 · 共 <?= (int)$total ?> 个</span>
        </div>
        <form id="batch-file-form" class="batch-bar batch-bar-context" method="post" action="batch.php" hidden>
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="return" value="files.php">
            <input type="hidden" name="action" value="delete">
            <span class="batch-summary"><strong id="batch-file-count">0</strong> 个已选</span>
            <button class="btn btn-danger btn-sm" type="submit" onclick="return confirm('删除选中的文件？删除后不可恢复。');">删除选中</button>
            <button class="btn btn-ghost btn-sm" type="button" id="batch-file-cancel">取消选择</button>
            <span class="hint">只处理你自己的文件；文件删除不可恢复。</span>
        </form>
        <div class="grid file-grid">
            <?php foreach ($files as $f): ?>
                <article class="doc-card file-card">
                    <input class="batch-check" type="checkbox" name="ids[]" value="<?= (int)$f['id'] ?>" form="batch-file-form" aria-label="选择 <?= e($f['name']) ?>">
                    <a href="file.php?id=<?= (int)$f['id'] ?>">
                        <div class="file-head">
                            <span class="file-badge is-<?= e($f['ext']) ?>"><?= e(file_kind_label($f)) ?></span>
                            <h3><?= e($f['name']) ?></h3>
                        </div>
                        <p class="file-meta"><?= e(human_size((int)$f['size'])) ?> · <?= e(human_time($f['created_at'])) ?> · <span class="file-state is-<?= e(file_status_tone($f)) ?>"><?= e(file_status_text($f)) ?></span></p>
                    </a>
                    <div class="doc-foot">
                        <a class="linkish" href="file.php?id=<?= (int)$f['id'] ?>">打开</a>
                        <details class="card-more">
                            <summary class="icon-btn" title="更多操作" aria-label="更多操作">⋯</summary>
                            <div class="card-more-menu">
                                <a href="file_raw.php?id=<?= (int)$f['id'] ?>&dl=1" download>下载原件</a>
                                <form method="post" onsubmit="return confirm('删除这个文件？删除后不可恢复。');" style="margin:0">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                                    <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                                    <button class="menu-danger" type="submit">删除文件</button>
                                </form>
                            </div>
                        </details>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if ($pages > 1): ?>
            <div class="pager">
                <span class="pager-info">第 <?= (int)$page ?> / <?= (int)$pages ?> 页</span>
                <?php if ($page > 1): ?><a class="btn btn-ghost" href="files.php?<?= e(http_build_query(['q' => $q, 'p' => $page - 1])) ?>">上一页</a><?php endif; ?>
                <?php if ($page < $pages): ?><a class="btn btn-ghost" href="files.php?<?= e(http_build_query(['q' => $q, 'p' => $page + 1])) ?>">下一页</a><?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</main>

<div class="modal" id="upload-modal" hidden>
    <div class="modal-mask" data-upload-close></div>
    <div class="modal-card modal-wide upload-modal" role="dialog" aria-modal="true" aria-labelledby="upload-title">
        <h3 id="upload-title">上传文件</h3>
        <p class="modal-sub">支持 PDF、Word（.docx / .doc）、Excel（.xlsx / .xls）、PPT（.pptx / .ppt）；旧格式只读文本预览。单份不超过 <?= (int)file_max_mb() ?>MB，累计配额 <?= $quotaMb > 0 ? (int)$quotaMb . 'MB（已用 ' . e($quotaText) . '）' : '不限' ?>。</p>
        <form method="post" enctype="multipart/form-data" id="upload-form">
            <input type="hidden" name="action" value="upload">
            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
            <label class="upload-picker" for="upload-files">
                <span class="upload-icon">⇪</span>
                <strong>选择本地文件</strong>
                <span>点击选择，可一次选多份</span>
                <input id="upload-files" type="file" name="files[]" multiple aria-label="选择本地文件" accept=".pdf,.docx,.doc,.xlsx,.xls,.pptx,.ppt,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/msword,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.presentationml.presentation,application/vnd.ms-powerpoint" required>
            </label>
            <div class="upload-selection" id="upload-selection">还未选择文件</div>
            <ul class="upload-list" id="upload-list"></ul>
            <div class="modal-foot">
                <span class="modal-tip">只处理你自己的文件；上传后原件保留。</span>
                <div class="upload-actions">
                    <button class="btn btn-ghost" type="button" data-upload-close>取消</button>
                    <button class="btn btn-primary" type="submit">开始上传</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
  var modal = document.getElementById('upload-modal');
  var open = document.getElementById('upload-open');
  var input = document.getElementById('upload-files');
  var selection = document.getElementById('upload-selection');
  var list = document.getElementById('upload-list');
  if (!modal || !open || !input) return;

  function renderFiles() {
    var files = input.files ? Array.prototype.slice.call(input.files) : [];
    if (list) list.innerHTML = '';
    if (!files.length) {
      if (selection) selection.textContent = '还未选择文件';
      return;
    }
    var total = 0;
    files.forEach(function (f) {
      total += f.size;
      if (list) {
        var li = document.createElement('li');
        var name = document.createElement('span');
        var size = document.createElement('em');
        name.textContent = f.name;
        size.textContent = (f.size / 1024 / 1024).toFixed(1) + ' MB';
        li.appendChild(name);
        li.appendChild(size);
        list.appendChild(li);
      }
    });
    if (selection) selection.textContent = '已选择 ' + files.length + ' 份，共 ' + (total / 1024 / 1024).toFixed(1) + ' MB';
  }

  function close() {
    modal.hidden = true;
    renderFiles();
  }

  open.addEventListener('click', function () {
    modal.hidden = false;
    input.focus();
  });
  modal.querySelectorAll('[data-upload-close]').forEach(function (el) {
    el.addEventListener('click', close);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !modal.hidden) close();
  });
  input.addEventListener('change', renderFiles);
  document.querySelectorAll('.card-more').forEach(function (d) {
    d.addEventListener('toggle', function () {
      if (!d.open) return;
      document.querySelectorAll('.card-more').forEach(function (other) {
        if (other !== d) other.open = false;
      });
    });
  });
})();

(function () {
  var all = document.getElementById('batch-file-all');
  var form = document.getElementById('batch-file-form');
  var count = document.getElementById('batch-file-count');
  var cancel = document.getElementById('batch-file-cancel');
  if (!all || !form) return;
  var boxes = function () { return Array.prototype.slice.call(document.querySelectorAll('.batch-check')); };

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
  update();
})();
</script>
</body>
</html>

