<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/html.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/admin.php';
require_once __DIR__ . '/lib/versions.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/review.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('只接受 POST');
}
if (!csrf_verify($_POST['_csrf'] ?? null)) {
    http_response_code(419);
    exit('页面已失效，请返回刷新后重试。');
}

$docId = (int)($_POST['doc'] ?? 0);
$versionId = (int)($_POST['version'] ?? 0);

// 恢复正文属于编辑动作：所有者、管理员和被邀请的可编辑成员都可以恢复。
$doc = doc_get_for_user($docId, $user);
if (!$doc || !doc_can_edit($doc['role'])) {
    http_response_code(403);
    exit('文档不存在或无权恢复。');
}
if (doc_review_is_approved($doc['review_status'] ?? '')) {
    http_response_code(409);
    exit('这篇文档已通过审阅，正文已锁定。请所有者先把审阅状态改为“审阅中”或“草稿”再恢复版本。');
}

$st = db()->prepare('SELECT * FROM doc_versions WHERE id = ? AND doc_id = ?');
$st->execute([$versionId, $docId]);
$ver = $st->fetch();
if (!$ver) {
    http_response_code(404);
    exit('所选版本不存在。');
}

// 覆盖前强制留档当前状态，避免恢复动作本身丢内容
version_snapshot($doc, $user, true);

db()->prepare(
    'UPDATE documents SET title = ?, content = ?, content_json = ?, doc_format = ?, updated_at = NOW() WHERE id = ?'
)->execute([
    mb_substr((string)$ver['title'], 0, TITLE_MAX, 'UTF-8'),
    sanitize_html((string)$ver['content']),
    $ver['content_json'] !== null ? (string)$ver['content_json'] : null,
    (string)$ver['doc_format'],
    $docId,
]);

admin_log('恢复版本', 'document', $docId, '恢复到版本 #' . $versionId . '（' . $ver['created_at'] . '）');
redirect('history.php?doc=' . $docId . '&restored=1');
