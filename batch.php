<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/batch.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify($_POST['_csrf'] ?? null)) {
    http_response_code(400);
    exit('页面已失效，请刷新后重试。');
}
$action = (string)($_POST['action'] ?? '');
$ids = array_values((array)($_POST['ids'] ?? []));
$return = (string)($_POST['return'] ?? 'index.php');
if (!in_array($return, ['index.php', 'files.php'], true)) $return = 'index.php';

if ($return === 'files.php') {
    if ($action !== 'delete') {
        redirect('files.php?batch_error=' . rawurlencode('文件只支持批量删除'));
    }
    $res = batch_files_delete($ids, (int)$user['id']);
} else {
    $folderId = (int)($_POST['folder_id'] ?? 0);
    $tag = (string)($_POST['tag'] ?? '');
    $res = batch_docs($action, $ids, $user, $folderId, $tag);
}
if (empty($res['ok'])) {
    redirect($return . '?batch_error=' . rawurlencode((string)($res['error'] ?? '批量操作失败')));
}
redirect($return . '?batch=' . (int)($res['done'] ?? 0) . '&batch_skip=' . (int)($res['skipped'] ?? 0));
