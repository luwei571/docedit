<?php
/**
 * 删除文档：先移入回收站（30 天内可还原），不再直接物理删除。
 */
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/trash.php';

$user = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify($_POST['_csrf'] ?? null)) {
    redirect('index.php');
}

$id = (int)($_POST['id'] ?? 0);
if ($id > 0) {
    trash_soft_delete($id, (int)$user['id']);
}

redirect('index.php?deleted=1');
