<?php
/**
 * 回收站：删除先软删（deleted_at 打标），30 天内可还原，过期自动彻底删除。
 *
 * 约定：
 *   - 列表 / 搜索 / 编辑器 / 只读分享 / 保存 / 导出 都只认 deleted_at IS NULL 的文档
 *   - 移入回收站时顺手吊销这篇文档的所有分享链接，避免旧链接还能看
 *   - 还原只还原文档本体，已经吊销的分享链接要重新生成（安全优先）
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';

/* 保留天数由后台「站点设置」控制，默认 30 天 */

/** 移入回收站；返回是否真的动了这条记录 */
function trash_soft_delete(int $id, int $userId): bool
{
    $pdo = db();
    $stmt = $pdo->prepare(
        'UPDATE documents SET deleted_at = NOW() WHERE id = ? AND user_id = ? AND deleted_at IS NULL'
    );
    $stmt->execute([$id, $userId]);
    if ($stmt->rowCount() === 0) {
        return false;
    }

    $pdo->prepare('UPDATE share_links SET revoked_at = NOW() WHERE doc_id = ? AND revoked_at IS NULL')
        ->execute([$id]);

    return true;
}

/** 从回收站还原 */
function trash_restore(int $id, int $userId): bool
{
    $stmt = db()->prepare(
        'UPDATE documents SET deleted_at = NULL WHERE id = ? AND user_id = ? AND deleted_at IS NOT NULL'
    );
    $stmt->execute([$id, $userId]);
    return $stmt->rowCount() > 0;
}

/** 彻底删除（不可恢复；分享链接随外键级联删除） */
function trash_purge(int $id, int $userId): bool
{
    $stmt = db()->prepare(
        'DELETE FROM documents WHERE id = ? AND user_id = ? AND deleted_at IS NOT NULL'
    );
    $stmt->execute([$id, $userId]);
    return $stmt->rowCount() > 0;
}

/** 清掉超过保留期的回收站文档，返回清掉几条 */
function trash_purge_expired(int $userId): int
{
    $days = trash_days();
    $stmt = db()->prepare(
        'DELETE FROM documents
         WHERE user_id = ? AND deleted_at IS NOT NULL
           AND deleted_at < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)'
    );
    $stmt->execute([$userId]);
    return $stmt->rowCount();
}

/** 全站清理过期回收站（后台用） */
function trash_purge_expired_all(): int
{
    $days = trash_days();
    $stmt = db()->prepare(
        'DELETE FROM documents
         WHERE deleted_at IS NOT NULL
           AND deleted_at < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)'
    );
    $stmt->execute();
    return $stmt->rowCount();
}

/** 后台用：不管作者是谁，按 id 软删除 */
function trash_soft_delete_any(int $id): bool
{
    $pdo = db();
    $stmt = $pdo->prepare('UPDATE documents SET deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    $pdo->prepare('UPDATE share_links SET revoked_at = NOW() WHERE doc_id = ? AND revoked_at IS NULL')
        ->execute([$id]);
    return true;
}

function trash_restore_any(int $id): bool
{
    $stmt = db()->prepare('UPDATE documents SET deleted_at = NULL WHERE id = ? AND deleted_at IS NOT NULL');
    $stmt->execute([$id]);
    return $stmt->rowCount() > 0;
}

function trash_purge_any(int $id): bool
{
    $stmt = db()->prepare('DELETE FROM documents WHERE id = ? AND deleted_at IS NOT NULL');
    $stmt->execute([$id]);
    return $stmt->rowCount() > 0;
}

/** 回收站里的文档（按删除时间倒序） */
function trash_docs(int $userId): array
{
    $stmt = db()->prepare(
        'SELECT id, title, LEFT(content, 1000) AS content, updated_at, deleted_at
         FROM documents
         WHERE user_id = ? AND deleted_at IS NOT NULL
         ORDER BY deleted_at DESC, id DESC'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function trash_count(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM documents WHERE user_id = ? AND deleted_at IS NOT NULL');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/** 还剩几天自动清理（0 表示今天就会清掉） */
function trash_days_left(?string $deletedAt): int
{
    $days = trash_days();
    if (!$deletedAt) {
        return $days;
    }
    $ts = strtotime($deletedAt);
    if ($ts === false) {
        return $days;
    }
    $passed = (int)floor((time() - $ts) / 86400);
    return max(0, $days - $passed);
}
