<?php
/**
 * 批量操作：文档移动/打标签/移入回收站；文件批量删除。
 * 只处理当前用户名下的对象；任何单个失败跳过，返回处理数量。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/doc_access.php';
require_once __DIR__ . '/trash.php';
require_once __DIR__ . '/files.php';

function batch_doc_ids(array $ids, int $userId): array
{
    $out = [];
    foreach ($ids as $raw) {
        $id = (int)$raw;
        if ($id <= 0) continue;
        $stmt = db()->prepare('SELECT id, user_id, tags FROM documents WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row && (int)$row['user_id'] === $userId) $out[] = $row;
    }
    return $out;
}

function batch_docs(string $action, array $ids, array $user, int $folderId = 0, string $tag = ''): array
{
    $docs = batch_doc_ids($ids, (int)$user['id']);
    $done = 0;
    $skipped = 0;
    if ($action === 'delete') {
        foreach ($docs as $d) {
            if (trash_soft_delete((int)$d['id'], (int)$user['id'])) $done++; else $skipped++;
        }
        return ['ok' => true, 'done' => $done, 'skipped' => $skipped];
    }
    if ($action === 'move') {
        if ($folderId > 0 && !folder_get($folderId, (int)$user['id'])) {
            return ['ok' => false, 'error' => '目标文件夹不存在或不属于你'];
        }
        foreach ($docs as $d) {
            $stmt = db()->prepare('UPDATE documents SET folder_id = ?, updated_at = NOW() WHERE id = ? AND user_id = ?');
            $stmt->execute([$folderId > 0 ? $folderId : null, (int)$d['id'], (int)$user['id']]);
            $done++;
        }
        return ['ok' => true, 'done' => $done, 'skipped' => $skipped];
    }
    if ($action === 'tag_add' || $action === 'tag_remove') {
        $tag = trim($tag);
        if ($tag === '' || mb_strlen($tag, 'UTF-8') > 20) {
            return ['ok' => false, 'error' => '标签需为 1-20 个字'];
        }
        foreach ($docs as $d) {
            $tags = array_values(array_filter(array_map('trim', explode(',', (string)$d['tags']))));
            if ($action === 'tag_add') {
                if (!in_array($tag, $tags, true)) $tags[] = $tag;
            } else {
                $tags = array_values(array_filter($tags, static fn($t) => $t !== $tag));
            }
            $tags = array_slice($tags, 0, 20);
            db()->prepare('UPDATE documents SET tags = ?, updated_at = NOW() WHERE id = ? AND user_id = ?')
                ->execute([$tags ? implode(',', $tags) : null, (int)$d['id'], (int)$user['id']]);
            $done++;
        }
        return ['ok' => true, 'done' => $done, 'skipped' => $skipped];
    }
    return ['ok' => false, 'error' => '不支持的批量操作'];
}

function batch_files_delete(array $ids, int $userId): array
{
    $done = 0;
    $skipped = 0;
    foreach ($ids as $raw) {
        $id = (int)$raw;
        if ($id <= 0) continue;
        if (file_delete($id, $userId)) $done++; else $skipped++;
    }
    return ['ok' => true, 'done' => $done, 'skipped' => $skipped];
}
