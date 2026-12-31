<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/suggestions.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify($_POST['_csrf'] ?? null)) {
    http_response_code(400);
    exit('页面已失效，请刷新后重试。');
}
$docId = (int)($_POST['doc_id'] ?? 0);
$res = suggestion_create($docId, $user);
if (empty($res['ok'])) {
    http_response_code((int)($res['code'] ?? 400));
    exit((string)($res['error'] ?? '创建建议稿失败'));
}
redirect('editor.php?id=' . (int)$res['doc_id'] . '&suggestion=1');
