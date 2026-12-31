<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/doc_access.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify($_POST['_csrf'] ?? null)) {
    redirect('index.php');
}

$action = (string)($_POST['action'] ?? '');
$name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 60, 'UTF-8'));
$id = (int)($_POST['id'] ?? 0);

if ($action === 'create') {
    if ($name !== '') {
        $parentId = (int)($_POST['parent_id'] ?? 0);
        if ($parentId > 0 && !folder_get($parentId, (int)$user['id'])) {
            $parentId = 0;
        }
        $pdo = db();
        $pdo->prepare('INSERT INTO folders (user_id, parent_id, name, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())')
            ->execute([$user['id'], $parentId ?: null, $name]);
        redirect('index.php?folder=' . (int)$pdo->lastInsertId());
    }
    redirect('index.php');
}

$folder = folder_get($id, (int)$user['id']);
if (!$folder && $action !== 'move_doc') {
    redirect('index.php');
}

if ($action === 'move_doc') {
    $docId = (int)($_POST['doc_id'] ?? 0);
    $doc = doc_get_for_user($docId, $user);
    if (!$doc || $doc['role'] !== 'owner') {
        redirect('index.php');
    }
    $target = (int)($_POST['folder_id'] ?? 0);
    if ($target > 0 && !folder_get($target, (int)$user['id'])) {
        $target = 0;
    }
    db()->prepare('UPDATE documents SET folder_id = ? WHERE id = ?')
        ->execute([$target ?: null, $docId]);
    redirect('editor.php?id=' . $docId);
}

if ($action === 'rename' && $name !== '') {
    db()->prepare('UPDATE folders SET name = ?, updated_at = NOW() WHERE id = ? AND user_id = ?')
        ->execute([$name, $id, $user['id']]);
    redirect('index.php?folder=' . $id);
}

if ($action === 'delete') {
    // 老库可能没有 ON DELETE SET NULL 的外键，先手动回到未分类再删
    db()->prepare('UPDATE documents SET folder_id = NULL WHERE folder_id = ? AND user_id = ?')
        ->execute([$id, $user['id']]);
    // 子文件夹上移到被删文件夹的父级，避免变成找不到父级的孤儿
    $parentId = (int)($folder['parent_id'] ?? 0);
    db()->prepare('UPDATE folders SET parent_id = ? WHERE parent_id = ? AND user_id = ?')
        ->execute([$parentId ?: null, $id, $user['id']]);
    db()->prepare('DELETE FROM folders WHERE id = ? AND user_id = ?')->execute([$id, $user['id']]);
    redirect('index.php?folder=' . $parentId);
}

redirect('index.php?folder=' . $id);
