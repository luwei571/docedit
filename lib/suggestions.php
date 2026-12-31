<?php
/**
 * 建议稿：协作者把当前正文复制成一份自己的草稿，改完后由源文档所有者逐份接受/驳回。
 * 轻量方案，不引入 TipTap suggestion marks；接受时把草稿正文整体写回源文档并留一个版本。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/doc_access.php';
require_once __DIR__ . '/versions.php';
require_once __DIR__ . '/review.php';
require_once __DIR__ . '/comments.php';

function suggestion_for_draft(int $draftDocId): ?array
{
    $stmt = db()->prepare(
        'SELECT s.*, d.title AS draft_title, d.updated_at AS draft_updated_at,
                src.title AS source_title, src.user_id AS source_owner_id, u.username AS author_name
         FROM doc_suggestions s
         JOIN documents d ON d.id = s.draft_doc_id
         JOIN documents src ON src.id = s.source_doc_id
         LEFT JOIN users u ON u.id = s.user_id
         WHERE s.draft_doc_id = ?'
    );
    $stmt->execute([$draftDocId]);
    return $stmt->fetch() ?: null;
}

function suggestion_list_for_source(int $sourceDocId): array
{
    $stmt = db()->prepare(
        'SELECT s.*, d.title AS draft_title, d.updated_at AS draft_updated_at, u.username AS author_name,
                du.username AS decided_by_name
         FROM doc_suggestions s
         JOIN documents d ON d.id = s.draft_doc_id
         LEFT JOIN users u ON u.id = s.user_id
         LEFT JOIN users du ON du.id = s.decided_by
         WHERE s.source_doc_id = ?
         ORDER BY s.id DESC'
    );
    $stmt->execute([$sourceDocId]);
    return $stmt->fetchAll();
}

/** 为当前用户创建建议稿；返回 ['ok'=>..., 'doc_id'=>...]。 */
function suggestion_create(int $sourceDocId, array $user): array
{
    $source = doc_get_for_user($sourceDocId, $user);
    if (!$source) return ['ok' => false, 'error' => '源文档不存在或你没有访问权限', 'code' => 404];
    if ((string)($source['kind'] ?? 'note') !== 'note') {
        return ['ok' => false, 'error' => '文件型文档不能创建建议稿', 'code' => 400];
    }
    if ((string)($source['role'] ?? '') === 'owner') {
        return ['ok' => false, 'error' => '这是你自己的文档，直接编辑即可', 'code' => 400];
    }
    if (!doc_can_comment((string)($source['role'] ?? '')) && !doc_can_edit((string)($source['role'] ?? ''))) {
        return ['ok' => false, 'error' => '你在这篇文档里没有评论或编辑权限', 'code' => 403];
    }
    $stmt = db()->prepare(
        "SELECT s.id, s.draft_doc_id FROM doc_suggestions s
         WHERE s.source_doc_id = ? AND s.user_id = ? AND s.status = 'open'
         ORDER BY s.id DESC LIMIT 1"
    );
    $stmt->execute([$sourceDocId, (int)$user['id']]);
    $existing = $stmt->fetch();
    if ($existing) {
        return ['ok' => true, 'doc_id' => (int)$existing['draft_doc_id'], 'existing' => true];
    }

    $title = mb_substr((string)$source['title'], 0, 60, 'UTF-8') . ' · 建议稿';
    $title = mb_substr($title, 0, TITLE_MAX, 'UTF-8');
    db()->beginTransaction();
    try {
        $pdo = db();
        $ins = $pdo->prepare(
            "INSERT INTO documents (user_id, folder_id, title, content, content_json, doc_format, kind, review_status, created_at, updated_at)
             VALUES (?, NULL, ?, ?, ?, ?, 'note', 'draft', NOW(), NOW())"
        );
        $ins->execute([
            (int)$user['id'],
            $title,
            (string)($source['content'] ?? ''),
            $source['content_json'] ?? null,
            (string)($source['doc_format'] ?? 'html'),
        ]);
        $draftId = (int)$pdo->lastInsertId();
        db()->prepare(
            "INSERT INTO doc_suggestions (source_doc_id, draft_doc_id, user_id, status, note, created_at, updated_at)
             VALUES (?, ?, ?, 'open', NULL, NOW(), NOW())"
        )->execute([$sourceDocId, $draftId, (int)$user['id']]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        return ['ok' => false, 'error' => '创建建议稿失败：' . $e->getMessage(), 'code' => 500];
    }

    // 源文档所有者可以在自己的建议稿里评论；源文档本身权限不变。
    $ownerId = (int)($source['user_id'] ?? 0);
    if ($ownerId > 0 && $ownerId !== (int)$user['id']) {
        doc_member_set($draftId, $ownerId, 'commenter', (int)$user['id']);
        notification_add($ownerId, (int)$user['id'], 'suggest', $sourceDocId, null,
            (string)$user['username'] . ' 提交了《' . (string)$source['title'] . '》的建议稿');
    }
    return ['ok' => true, 'doc_id' => $draftId, 'existing' => false];
}

/** 源文档所有者接受或驳回建议稿。 */
function suggestion_decide(int $suggestionId, array $actor, string $decision, string $note = ''): array
{
    if (!in_array($decision, ['accepted', 'rejected'], true)) {
        return ['ok' => false, 'error' => '结论只能是 accepted 或 rejected', 'code' => 400];
    }
    $stmt = db()->prepare('SELECT * FROM doc_suggestions WHERE id = ?');
    $stmt->execute([$suggestionId]);
    $s = $stmt->fetch();
    if (!$s) return ['ok' => false, 'error' => '建议稿不存在', 'code' => 404];
    if ($s['status'] !== 'open') return ['ok' => false, 'error' => '这条建议稿已经处理过了', 'code' => 409];
    $source = doc_get_for_user((int)$s['source_doc_id'], $actor);
    if (!$source || !doc_can_manage((string)($source['role'] ?? ''))) {
        return ['ok' => false, 'error' => '只有源文档所有者可以处理建议稿', 'code' => 403];
    }
    $draft = doc_get_for_user((int)$s['draft_doc_id'], $actor);
    if (!$draft) return ['ok' => false, 'error' => '建议稿正文不存在或你无权读取', 'code' => 404];

    $note = mb_substr(trim($note), 0, 500, 'UTF-8');
    if ($decision === 'accepted') {
        try {
            version_snapshot($source, $actor, true);
        } catch (Throwable $e) {
            error_log('suggestion accept snapshot failed: ' . $e->getMessage());
        }
        db()->beginTransaction();
        try {
            db()->prepare(
                'UPDATE documents SET content = ?, content_json = ?, doc_format = ?, updated_at = NOW()
                 WHERE id = ? AND deleted_at IS NULL'
            )->execute([
                (string)($draft['content'] ?? ''),
                $draft['content_json'] ?? null,
                (string)($draft['doc_format'] ?? 'html'),
                (int)$s['source_doc_id'],
            ]);
            db()->prepare(
                'UPDATE doc_suggestions SET status = "accepted", note = ?, decided_at = NOW(), decided_by = ?, updated_at = NOW() WHERE id = ?'
            )->execute([$note !== '' ? $note : null, (int)$actor['id'], $suggestionId]);
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) db()->rollBack();
            return ['ok' => false, 'error' => '接受建议稿失败：' . $e->getMessage(), 'code' => 500];
        }
        doc_review_auto_revert((int)$s['source_doc_id'], 'new_version', (int)$actor['id'], '接受建议稿');
    } else {
        db()->prepare(
            'UPDATE doc_suggestions SET status = "rejected", note = ?, decided_at = NOW(), decided_by = ?, updated_at = NOW() WHERE id = ?'
        )->execute([$note !== '' ? $note : null, (int)$actor['id'], $suggestionId]);
    }

    $stmt = db()->prepare('SELECT username FROM users WHERE id = ?');
    $stmt->execute([(int)$s['user_id']]);
    $authorName = (string)($stmt->fetchColumn() ?: '同事');
    // 通知建议稿作者（发给自己时跳过）。
    if ((int)$s['user_id'] !== (int)$actor['id']) {
        notification_add((int)$s['user_id'], (int)$actor['id'], 'suggest', (int)$s['source_doc_id'], null,
            $actor['username'] . ($decision === 'accepted' ? ' 接受了' : ' 驳回了') . '你在《'
            . (string)$source['title'] . '》上的建议稿' . ($note !== '' ? '：' . $note : ''));
    }
    return ['ok' => true, 'status' => $decision, 'author' => $authorName];
}
