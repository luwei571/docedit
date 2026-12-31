<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/collab.php';
require_once __DIR__ . '/lib/doc_access.php';

$user = require_login();
$docId = (int)($_GET['doc'] ?? 0);
$doc = doc_get_for_user($docId, $user);
if (!$doc) {
    http_response_code(404);
    exit('文档不存在');
}
if (!doc_can_manage((string)$doc['role'])) {
    http_response_code(403);
    exit('只有文档所有者可以使用协同诊断');
}

$health = collab_health();
$hash = collab_doc_hash($doc);
$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>协同诊断 · <?= e((string)$doc['title']) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= ASSET_VERSION ?>">
</head>
<body class="simple-page">
<main class="simple-card">
    <div class="simple-head">
        <h1>协同诊断</h1>
        <a class="btn btn-ghost btn-sm" href="editor.php?id=<?= (int)$doc['id'] ?>">回到编辑器</a>
    </main>
    <p class="simple-sub"><?= e((string)$doc['title']) ?> · 房间 <code>doc-<?= (int)$doc['id'] ?></code></p>

    <dl class="simple-kv">
        <dt>协同服务</dt><dd><?= !empty($health['ok']) ? '在线' : '离线' ?>（<?= e((string)($health['error'] ?? 'rooms=' . ($health['rooms'] ?? '?'))) ?>）</dd>
        <dt>数据库正文哈希</dt><dd><code><?= e($hash) ?></code></dd>
    </dl>

    <div class="simple-note">
        <p><strong>什么时候需要重置：</strong>数据库里的正文被手工改过（比如恢复版本、直接改库、导入），但协同房间还保留着旧正文，打开编辑器会把旧内容盖回来。</p>
        <p><strong>操作顺序：</strong>先让所有人保存并关闭这篇文档的编辑器，再回到本页点重置。房间无人连接时才会成功；有人在线时接口会拒绝，避免把别人的未保存改动冲掉。</p>
    </div>

    <button class="btn btn-primary" id="reset-btn" type="button">重置协同房间</button>
    <p class="simple-tip" id="reset-tip"></p>
</main>
<script>
document.getElementById('reset-btn').addEventListener('click', function () {
    var btn = this;
    var tip = document.getElementById('reset-tip');
    if (!window.confirm('确认重置 doc-<?= (int)$doc['id'] ?> 的协同房间？请先关闭所有正在编辑这篇文档的窗口。')) return;
    btn.disabled = true;
    tip.textContent = '正在重置…';
    fetch('collab_reset.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ doc_id: <?= (int)$doc['id'] ?>, _csrf: <?= json_for_script($csrf) ?> })
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; }); })
      .then(function (data) {
          tip.textContent = data.ok ? data.message : ('重置失败：' + (data.error || '未知错误'));
          if (!data.ok) btn.disabled = false;
      }).catch(function (err) {
          tip.textContent = '重置失败：' + err.message;
          btn.disabled = false;
      });
});
</script>
</body>
</html>
