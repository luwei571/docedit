<?php
/**
 * 顺序审批链：文档可配置 1..20 个审批人，按 step_no 依次通过。
 * 与旧的「单审批人」字段兼容：当前步骤仍写 documents.review_assignee_id / review_due_at。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/review.php';
require_once __DIR__ . '/comments.php';

function approval_due_normalize(string $due): ?string
{
    $due = trim(str_replace('T', ' ', $due));
    if ($due === '') {
        return null;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2})?$/', $due)) {
        return null;
    }
    return strlen($due) === 10 ? $due . ' 23:59:59' : $due . ':00';
}

function approval_steps(int $docId): array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.username
         FROM doc_approval_steps s LEFT JOIN users u ON u.id = s.assignee_id
         WHERE s.doc_id = ? ORDER BY s.step_no ASC'
    );
    $stmt->execute([$docId]);
    return $stmt->fetchAll();
}

function approval_current_step(int $docId): ?array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.username
         FROM doc_approval_steps s LEFT JOIN users u ON u.id = s.assignee_id
         WHERE s.doc_id = ? AND s.status = "pending" ORDER BY s.step_no ASC LIMIT 1'
    );
    $stmt->execute([$docId]);
    return $stmt->fetch() ?: null;
}

function approval_chain_active(int $docId): bool
{
    return approval_current_step($docId) !== null;
}

/**
 * 用新的顺序审批链替换旧链。$assigneeIds / $dues 按数组顺序对应。
 * 返回 ['ok'=>bool,...]；第一级沿用 doc_review_assign() 的通知与权限补齐。
 */
function approval_chain_replace(int $docId, array $assigneeIds, array $dues, int $byUserId, string $note = ''): array
{
    $docStmt = db()->prepare('SELECT id, title, user_id, folder_id, review_status FROM documents WHERE id = ? AND deleted_at IS NULL');
    $docStmt->execute([$docId]);
    $doc = $docStmt->fetch();
    if (!$doc) {
        return ['ok' => false, 'error' => '文档不存在或已删除', 'code' => 404];
    }
    if (doc_review_is_approved((string)$doc['review_status'])) {
        return ['ok' => false, 'error' => '已通过的文档不能直接改审批链，请先把状态改为审阅中', 'code' => 409];
    }

    $ids = [];
    foreach ($assigneeIds as $raw) {
        $uid = (int)$raw;
        if ($uid > 0 && !in_array($uid, $ids, true)) $ids[] = $uid;
    }
    if (!$ids) {
        return ['ok' => false, 'error' => '至少添加一位审批人', 'code' => 400];
    }
    if (count($ids) > 20) {
        return ['ok' => false, 'error' => '审批链最多 20 级', 'code' => 400];
    }
    $dueList = [];
    $rawDues = [];
    foreach ($ids as $i => $uid) {
        $rawDue = (string)($dues[$i] ?? '');
        $rawDues[$i] = $rawDue;
        $normalized = approval_due_normalize($rawDue);
        if ($rawDue !== '' && $normalized === null) {
            return ['ok' => false, 'error' => '第 ' . ($i + 1) . ' 级截止时间格式不正确', 'code' => 400];
        }
        $dueList[$i] = $normalized;
        $stmt = db()->prepare('SELECT id, username, disabled_at FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $assignee = $stmt->fetch();
        if (!$assignee || !empty($assignee['disabled_at'])) {
            return ['ok' => false, 'error' => '第 ' . ($i + 1) . ' 级审批人账号不存在或已停用', 'code' => 400];
        }
        if (function_exists('doc_role') && doc_role($doc, $assignee) === 'none') {
            doc_member_set($docId, $uid, 'viewer', $byUserId);
        }
    }

    db()->beginTransaction();
    try {
        db()->prepare('DELETE FROM doc_approval_steps WHERE doc_id = ?')->execute([$docId]);
        $ins = db()->prepare(
            'INSERT INTO doc_approval_steps (doc_id, step_no, assignee_id, status, due_at, created_by, created_at)
             VALUES (?, ?, ?, "pending", ?, ?, NOW())'
        );
        foreach ($ids as $i => $uid) {
            $ins->execute([$docId, $i + 1, $uid, $dueList[$i], $byUserId]);
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        return ['ok' => false, 'error' => '保存审批链失败：' . $e->getMessage(), 'code' => 500];
    }

    $res = doc_review_assign($docId, $ids[0], (string)($rawDues[0] ?? ''), $byUserId, $note);
    if (!$res['ok']) {
        db()->prepare('DELETE FROM doc_approval_steps WHERE doc_id = ?')->execute([$docId]);
        return $res;
    }
    return [
        'ok' => true,
        'steps' => count($ids),
        'assignee' => $res['assignee'],
        'assignee_id' => $res['assignee_id'],
        'due_at' => $res['due_at'],
        'status' => 'in_review',
    ];
}

/** 当前审批人通过/驳回；通过后自动推进到下一级。 */
function approval_decide(int $docId, int $actorId, string $decision, string $note = ''): array
{
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        return ['ok' => false, 'error' => '审批结论只能是 approved 或 rejected', 'code' => 400];
    }
    $docStmt = db()->prepare('SELECT id, title, user_id, review_status FROM documents WHERE id = ? AND deleted_at IS NULL');
    $docStmt->execute([$docId]);
    $doc = $docStmt->fetch();
    if (!$doc) return ['ok' => false, 'error' => '文档不存在或已删除', 'code' => 404];

    $current = approval_current_step($docId);
    if (!$current) {
        return ['ok' => false, 'error' => '没有待处理的审批步骤，请先配置审批链', 'code' => 409];
    }
    if ((int)$current['assignee_id'] !== $actorId) {
        return ['ok' => false, 'error' => '当前步骤不是由你审批，请等上一级通过', 'code' => 403];
    }

    $note = mb_substr(trim($note), 0, 1000, 'UTF-8');
    $all = approval_steps($docId);
    $next = null;
    foreach ($all as $step) {
        if ((int)$step['step_no'] > (int)$current['step_no'] && $step['status'] === 'pending') {
            $next = $step;
            break;
        }
    }

    if ($decision === 'rejected') {
        db()->prepare('UPDATE doc_approval_steps SET status = "rejected", note = ?, acted_at = NOW() WHERE id = ?')
            ->execute([$note !== '' ? $note : null, (int)$current['id']]);
        db()->prepare('UPDATE doc_approval_steps SET status = "skipped" WHERE doc_id = ? AND status = "pending"')
            ->execute([$docId]);
        $res = doc_review_status_set($docId, 'rejected', $actorId, $note);
        if (!$res['ok']) return $res;
        doc_review_log_add($docId, 'in_review', 'rejected', $actorId, 'approval_decision',
            '第 ' . (int)$current['step_no'] . ' 级 ' . (string)($current['username'] ?? '') . ' 驳回');
        if ((int)$doc['user_id'] > 0) {
            notification_add((int)$doc['user_id'], $actorId, 'review', $docId, null,
                (string)($current['username'] ?? '审批人') . ' 驳回了《' . (string)$doc['title'] . '》');
        }
        return ['ok' => true, 'status' => 'rejected', 'label' => doc_review_status_label('rejected'), 'final' => true, 'note' => $note];
    }

    if (!$next) {
        $unresolved = doc_review_unresolved_comments($docId);
        if ($unresolved > 0) {
            return ['ok' => false, 'error' => '还有 ' . $unresolved . ' 条未解决评论，先解决评论再完成最后一级审批', 'code' => 409];
        }
    }

    db()->prepare('UPDATE doc_approval_steps SET status = "approved", note = ?, acted_at = NOW() WHERE id = ?')
        ->execute([$note !== '' ? $note : null, (int)$current['id']]);

    if ($next) {
        db()->prepare(
            "UPDATE documents
             SET review_status = 'in_review', review_status_at = NOW(), review_status_by = ?,
                 review_assignee_id = ?, review_due_at = ?
             WHERE id = ? AND deleted_at IS NULL"
        )->execute([$actorId, (int)$next['assignee_id'], $next['due_at'], $docId]);
        doc_review_log_add($docId, 'in_review', 'in_review', $actorId, 'approval_step',
            '第 ' . (int)$current['step_no'] . ' 级通过，轮到第 ' . (int)$next['step_no'] . ' 级 ' . (string)($next['username'] ?? ''));
        notification_add((int)$next['assignee_id'], $actorId, 'review', $docId, null,
            '上一级已通过，轮到你审批《' . (string)$doc['title'] . '》'
            . (!empty($next['due_at']) ? '，截止 ' . substr((string)$next['due_at'], 0, 16) : ''));
        return [
            'ok' => true, 'status' => 'in_review', 'label' => doc_review_status_label('in_review'),
            'final' => false, 'next_assignee' => (string)($next['username'] ?? ''), 'next_step' => (int)$next['step_no'],
        ];
    }

    $res = doc_review_status_set($docId, 'approved', $actorId, $note);
    if (!$res['ok']) {
        db()->prepare('UPDATE doc_approval_steps SET status = "pending", note = NULL, acted_at = NULL WHERE id = ?')
            ->execute([(int)$current['id']]);
        return $res;
    }
    doc_review_log_add($docId, 'in_review', 'approved', $actorId, 'approval_decision',
        '最后一级 ' . (string)($current['username'] ?? '') . ' 通过');
    if ((int)$doc['user_id'] > 0) {
        notification_add((int)$doc['user_id'], $actorId, 'review', $docId, null,
            (string)($current['username'] ?? '审批人') . ' 通过了《' . (string)$doc['title'] . '》');
    }
    return array_merge($res, ['ok' => true, 'final' => true]);
}

/** 催办当前审批人：站内通知 + 外部通知队列（如果管理员配置了 webhook）。 */
function approval_remind(int $docId, int $byUserId): array
{
    $docStmt = db()->prepare('SELECT id, title, user_id FROM documents WHERE id = ? AND deleted_at IS NULL');
    $docStmt->execute([$docId]);
    $doc = $docStmt->fetch();
    if (!$doc) return ['ok' => false, 'error' => '文档不存在或已删除', 'code' => 404];
    $current = approval_current_step($docId);
    if (!$current) return ['ok' => false, 'error' => '当前没有待审批步骤', 'code' => 409];
    $stmt = db()->prepare('SELECT username FROM users WHERE id = ?');
    $stmt->execute([$byUserId]);
    $byName = (string)($stmt->fetchColumn() ?: '同事');
    notification_add((int)$current['assignee_id'], $byUserId, 'review', $docId, null,
        $byName . ' 催办你审批《' . (string)$doc['title'] . '》'
        . (!empty($current['due_at']) ? '，截止 ' . substr((string)$current['due_at'], 0, 16) : ''));
    doc_review_log_add($docId, 'in_review', 'in_review', $byUserId, 'approval_remind',
        '催办第 ' . (int)$current['step_no'] . ' 级 ' . (string)($current['username'] ?? ''));
    return ['ok' => true, 'assignee' => (string)($current['username'] ?? ''), 'step_no' => (int)$current['step_no']];
}
