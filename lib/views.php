<?php
/**
 * 文档阅读记录（仅站内打开编辑器时记录；公开分享仍由 share_views 记录）。
 * 同一用户 30 分钟内重复打开同一篇只记一次，避免刷新把数据刷爆。
 */

require_once __DIR__ . '/db.php';

function doc_view_log(int $docId, int $userId): void
{
    if ($docId <= 0 || $userId <= 0) {
        return;
    }
    try {
        $stmt = db()->prepare(
            'SELECT id FROM doc_views
             WHERE doc_id = ? AND user_id = ? AND created_at > NOW() - INTERVAL 30 MINUTE
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$docId, $userId]);
        if ($stmt->fetchColumn()) {
            return;
        }
        db()->prepare(
            'INSERT INTO doc_views (doc_id, user_id, ip, user_agent, created_at)
             VALUES (?, ?, ?, ?, NOW())'
        )->execute([
            $docId,
            $userId,
            $_SERVER['REMOTE_ADDR'] ?? null,
            mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255, 'UTF-8'),
        ]);
    } catch (Throwable $e) {
        error_log('doc view log failed: ' . $e->getMessage());
    }
}

function doc_view_count(int $docId, int $days = 30): int
{
    $days = max(1, min(365, $days));
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM doc_views WHERE doc_id = ? AND created_at > NOW() - INTERVAL ' . $days . ' DAY'
    );
    $stmt->execute([$docId]);
    return (int)$stmt->fetchColumn();
}

function doc_view_unique_users(int $docId, int $days = 30): int
{
    $days = max(1, min(365, $days));
    $stmt = db()->prepare(
        'SELECT COUNT(DISTINCT user_id) FROM doc_views
         WHERE doc_id = ? AND user_id IS NOT NULL AND created_at > NOW() - INTERVAL ' . $days . ' DAY'
    );
    $stmt->execute([$docId]);
    return (int)$stmt->fetchColumn();
}

function doc_view_recent(int $docId, int $limit = 30): array
{
    $limit = max(1, min(100, $limit));
    $stmt = db()->prepare(
        'SELECT v.id, v.created_at, v.ip, v.user_agent, u.username
         FROM doc_views v LEFT JOIN users u ON u.id = v.user_id
         WHERE v.doc_id = ?
         ORDER BY v.id DESC LIMIT ' . $limit
    );
    $stmt->execute([$docId]);
    return $stmt->fetchAll();
}

function doc_share_view_stats(int $docId, int $days = 30): array
{
    $days = max(1, min(365, $days));
    $stmt = db()->prepare(
        'SELECT COUNT(*) AS views, COUNT(DISTINCT ip) AS unique_ips
         FROM share_views WHERE doc_id = ? AND created_at > NOW() - INTERVAL ' . $days . ' DAY'
    );
    $stmt->execute([$docId]);
    return $stmt->fetch() ?: ['views' => 0, 'unique_ips' => 0];
}
