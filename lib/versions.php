<?php
/**
 * 文档版本快照：保存前把当前状态写入 doc_versions，按内容与时间节流。
 * 命名版本永久保留；未命名自动版本每篇最多保留 DOC_VERSION_KEEP 个。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/review.php';

/**
 * 裁剪某篇文档的未命名旧版本，保留命名版本。
 * 返回删除行数；供保存路径和 cron 共用。
 */
function version_prune(int $docId, int $keep = DOC_VERSION_KEEP): int
{
    $docId = (int)$docId;
    $keep = max(1, min(500, $keep));
    if ($docId <= 0) {
        return 0;
    }

    $pdo = db();
    $cut = $pdo->prepare(
        "SELECT id FROM doc_versions
         WHERE doc_id = ? AND (name IS NULL OR name = '')
         ORDER BY id DESC LIMIT 1 OFFSET " . ($keep - 1)
    );
    $cut->execute([$docId]);
    $cutId = (int)$cut->fetchColumn();
    if ($cutId <= 0) {
        return 0;
    }
    $del = $pdo->prepare(
        "DELETE FROM doc_versions
         WHERE doc_id = ? AND id < ? AND (name IS NULL OR name = '')"
    );
    $del->execute([$docId, $cutId]);
    return $del->rowCount();
}

/** 全站自动版本裁剪；返回删除行数。 */
function version_prune_all(int $keep = DOC_VERSION_KEEP): int
{
    $ids = db()->query('SELECT DISTINCT doc_id FROM doc_versions')->fetchAll(PDO::FETCH_COLUMN);
    $total = 0;
    foreach ($ids as $docId) {
        $total += version_prune((int)$docId, $keep);
    }
    return $total;
}

function version_content_hash(string $title, string $format, ?string $jsonText, string $content): string
{
    return hash('sha256', $title . "\0" . $format . "\0" . ($jsonText ?? $content));
}

/**
 * 把一份文档状态写成版本快照。
 *
 * @param array  $doc    需含 id/title/content/content_json/doc_format
 * @param array  $editor 当前编辑者（id/username）
 * @param bool   $force  true 时跳过 5 分钟节流，仍会跳过完全相同的版本
 * @return int|null      新版本 ID；跳过时返回 null
 */
function version_snapshot(array $doc, array $editor, bool $force = false): ?int
{
    $docId = (int)($doc['id'] ?? 0);
    if ($docId <= 0) {
        return null;
    }

    $title = (string)($doc['title'] ?? '未命名文档');
    $content = (string)($doc['content'] ?? '');
    $jsonText = isset($doc['content_json']) && $doc['content_json'] !== null ? (string)$doc['content_json'] : null;
    $format = (string)($doc['doc_format'] ?? 'html');
    $chars = mb_strlen(trim(strip_tags($content)), 'UTF-8');
    if ($chars === 0 && $title === '未命名文档') {
        return null; // 空白新文档不占版本
    }

    $hash = version_content_hash($title, $format, $jsonText, $content);
    $pdo = db();
    $last = $pdo->prepare('SELECT id, content_hash, created_at FROM doc_versions WHERE doc_id = ? ORDER BY id DESC LIMIT 1');
    $last->execute([$docId]);
    $lastRow = $last->fetch();

    if ($lastRow && $lastRow['content_hash'] === $hash) {
        return null;
    }
    if (!$force && $lastRow && strtotime((string)$lastRow['created_at']) > time() - 300) {
        return null; // 5 分钟内只留一个版本，避免每次自动保存都写一份
    }

    $ins = $pdo->prepare(
        'INSERT INTO doc_versions (doc_id, editor_id, editor_name, title, content, content_json, doc_format, content_hash, chars, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    );
    $ins->execute([
        $docId,
        (int)($editor['id'] ?? 0) ?: null,
        mb_substr((string)($editor['username'] ?? ''), 0, 20, 'UTF-8'),
        mb_substr($title, 0, TITLE_MAX, 'UTF-8'),
        $content,
        $jsonText,
        $format,
        $hash,
        $chars,
    ]);
    $newId = (int)$pdo->lastInsertId();

    // 正文产生新版本时，如果文档已通过审阅，自动退回到草稿；日志独立于版本记录。
    doc_review_auto_revert($docId, 'new_version', (int)($editor['id'] ?? 0) ?: null, '产生版本 #' . $newId);

    // 未命名自动版本只留最近 DOC_VERSION_KEEP 个；命名版本永久保留。
    version_prune($docId);

    return $newId;
}
