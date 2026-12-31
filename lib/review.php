<?php
/**
 * 文档审阅状态：草稿 / 审阅中 / 已通过 / 已归档。
 *
 * 状态只属于文档所有者（管理员按所有者处理），编辑者不能自行把文档标成“已通过”。
 * 这个文件负责：
 *   - 状态白名单、标签、颜色；
 *   - 手动改状态（改“已通过”前必须没有未解决评论），每次变更写独立日志；
 *   - 评论新增/重开、正文产生新版本/恢复历史版本时，自动把“已通过”退回；
 *   - 读取审阅日志。
 * 权限判断仍在 doc_review.php 里做，锁编辑在 save.php / 协同 token 里做。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/doc_access.php';

function doc_review_statuses(): array
{
    return [
        'draft'     => '草稿',
        'in_review' => '审阅中',
        'approved'  => '已通过',
        'rejected'  => '已驳回',
        'archived'  => '已归档',
    ];
}

function doc_review_status_label(?string $status): string
{
    $map = doc_review_statuses();
    return $map[(string)$status] ?? $map['draft'];
}

function doc_review_status_tone(?string $status): string
{
    switch ((string)$status) {
        case 'in_review': return 'warn';
        case 'approved':  return 'ok';
        case 'rejected':  return 'bad';
        case 'archived':  return 'muted';
        default:          return 'draft';
    }
}

function doc_review_reasons(): array
{
    return [
        'manual'           => '手动设置',
        'note'             => '审批意见',
        'assign'           => '指派审批人',
        'new_comment'      => '新增未解决评论',
        'reopened_comment' => '重新打开评论',
        'new_version'      => '正文产生新版本',
        'restore_version'  => '恢复历史版本',
        'approval_step'    => '审批链推进',
        'approval_decision'=> '审批链结论',
        'approval_remind'  => '审批催办',
    ];
}

function doc_review_reason_label(?string $reason): string
{
    $map = doc_review_reasons();
    return $map[(string)$reason] ?? (string)$reason;
}

function doc_review_is_approved(?string $status): bool
{
    return (string)$status === 'approved';
}

/** 当前审批人信息；没有指派返回 null */
function doc_review_assignee(int $docId): ?array
{
    $stmt = db()->prepare(
        'SELECT d.review_assignee_id, d.review_due_at, u.username
         FROM documents d LEFT JOIN users u ON u.id = d.review_assignee_id
         WHERE d.id = ? AND d.deleted_at IS NULL'
    );
    $stmt->execute([$docId]);
    $row = $stmt->fetch();
    if (!$row || (int)($row['review_assignee_id'] ?? 0) <= 0) {
        return null;
    }
    return $row;
}

/**
 * 指派审批人并把文档推进到“审阅中”。只有所有者/管理员调用。
 * $dueAt 为 YYYY-MM-DD 或 YYYY-MM-DD HH:MM，空表示不设截止。
 */
function doc_review_assign(int $docId, int $assigneeId, string $dueAt, int $byUserId, string $note = ''): array
{
    $stmt = db()->prepare('SELECT id, title, user_id, folder_id, review_status, review_assignee_id FROM documents WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$docId]);
    $doc = $stmt->fetch();
    if (!$doc) {
        return ['ok' => false, 'error' => '文档不存在或已删除', 'code' => 404];
    }
    if ($assigneeId <= 0) {
        return ['ok' => false, 'error' => '请选择审批人', 'code' => 400];
    }
    $stmt = db()->prepare('SELECT id, username, disabled_at FROM users WHERE id = ?');
    $stmt->execute([$assigneeId]);
    $assignee = $stmt->fetch();
    if (!$assignee || !empty($assignee['disabled_at'])) {
        return ['ok' => false, 'error' => '审批人账号不存在或已停用', 'code' => 400];
    }
    $due = trim($dueAt);
    if ($due !== '') {
        $due = str_replace('T', ' ', $due);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2})?$/', $due)) {
            return ['ok' => false, 'error' => '截止时间格式应为 YYYY-MM-DD 或 YYYY-MM-DD HH:MM', 'code' => 400];
        }
        if (strlen($due) === 10) {
            $due .= ' 23:59:59';
        } else {
            $due .= ':00';
        }
    } else {
        $due = null;
    }
    $note = trim($note);
    if (function_exists('mb_substr')) {
        $note = mb_substr($note, 0, 1000, 'UTF-8');
    } else {
        $note = substr($note, 0, 1000);
    }
    $from = (string)$doc['review_status'];
    // 审批人至少要有查看权限；已经是文档成员或文件夹继承角色时不降级。
    if (function_exists('doc_role') && doc_role($doc, $assignee) === 'none') {
        doc_member_set($docId, $assigneeId, 'viewer', $byUserId);
    }
    $upd = db()->prepare(
        "UPDATE documents
         SET review_status = 'in_review', review_status_at = NOW(), review_status_by = ?,
             review_assignee_id = ?, review_due_at = ?
         WHERE id = ? AND deleted_at IS NULL"
    );
    $upd->execute([$byUserId, $assigneeId, $due, $docId]);
    doc_review_log_add(
        $docId,
        $from,
        'in_review',
        $byUserId,
        'assign',
        '指派 ' . (string)$assignee['username'] . ' 审批' . ($due ? '，截止 ' . substr((string)$due, 0, 16) : ''),
        $note
    );
    if (function_exists('notification_add')) {
        $stmt = db()->prepare('SELECT username FROM users WHERE id = ?');
        $stmt->execute([$byUserId]);
        $byName = (string)($stmt->fetchColumn() ?: '同事');
        notification_add(
            $assigneeId,
            $byUserId,
            'review',
            $docId,
            null,
            $byName . ' 请你审批《' . (string)$doc['title'] . '》' . ($due ? '，截止 ' . substr((string)$due, 0, 16) : '')
        );
    }
    return [
        'ok' => true,
        'assignee_id' => $assigneeId,
        'assignee' => (string)$assignee['username'],
        'due_at' => $due,
        'status' => 'in_review',
        'label' => doc_review_status_label('in_review'),
        'assignee_display' => (string)$assignee['username'],
    ];
}

/** 未解决评论数（含公开评论；有未解决评论时不允许直接标“已通过”） */
function doc_review_unresolved_comments(int $docId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM doc_comments WHERE doc_id = ? AND resolved_at IS NULL');
    $stmt->execute([$docId]);
    return (int)$stmt->fetchColumn();
}

/** 写一条独立审阅日志；actor_id 可为 NULL（访客评论触发回退时） */
function doc_review_log_add(int $docId, ?string $from, string $to, ?int $actorId, string $reason, string $detail = '', string $note = ''): void
{
    if ($docId <= 0) {
        return;
    }
    $detail = trim($detail);
    if (function_exists('mb_substr')) {
        $detail = mb_substr($detail, 0, 255);
    } else {
        $detail = substr($detail, 0, 255);
    }
    $note = trim($note);
    if (function_exists('mb_substr')) {
        $note = mb_substr($note, 0, 1000, 'UTF-8');
    } else {
        $note = substr($note, 0, 1000);
    }
    $stmt = db()->prepare(
        'INSERT INTO doc_review_logs (doc_id, from_status, to_status, actor_id, reason, detail, note)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $docId,
        $from,
        $to,
        $actorId,
        $reason,
        $detail !== '' ? $detail : null,
        $note !== '' ? $note : null,
    ]);
}

/**
 * 读取审阅日志，按时间倒序。
 * 返回每行额外带 actor_name / from_label / to_label / reason_label。
 */
function doc_review_logs(int $docId, int $limit = 100): array
{
    $limit = max(1, min(300, $limit));
    $stmt = db()->prepare(
        'SELECT l.*, u.username AS actor_name
         FROM doc_review_logs l
         LEFT JOIN users u ON u.id = l.actor_id
         WHERE l.doc_id = ?
         ORDER BY l.id DESC
         LIMIT ' . $limit
    );
    $stmt->execute([$docId]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        $row['from_label'] = $row['from_status'] ? doc_review_status_label($row['from_status']) : '—';
        $row['to_label'] = doc_review_status_label($row['to_status']);
        $row['reason_label'] = doc_review_reason_label($row['reason']);
    }
    unset($row);
    return $rows;
}

/**
 * 写入审阅状态；返回 ['ok'=>bool,'error'=>string,'code'=>int,'status'=>...,'label'=>...,'at'=>...]
 * 规则：目标状态是 approved 时，文档必须没有未解决评论。
 * $note 是人工审批意见，跟状态日志一起落库；状态没变但只写意见时也单独留一条。
 */
function doc_review_status_set(int $docId, string $status, int $userId, string $note = ''): array
{
    $map = doc_review_statuses();
    if ($docId <= 0 || !isset($map[$status])) {
        return ['ok' => false, 'error' => '审阅状态不正确', 'code' => 400];
    }
    $note = trim($note);
    if (function_exists('mb_substr')) {
        $note = mb_substr($note, 0, 1000, 'UTF-8');
    } else {
        $note = substr($note, 0, 1000);
    }

    $stmt = db()->prepare('SELECT review_status FROM documents WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$docId]);
    $current = $stmt->fetchColumn();
    if ($current === false) {
        return ['ok' => false, 'error' => '文档不存在或已删除', 'code' => 404];
    }
    $current = (string)$current;

    if ($status === 'approved') {
        $unresolved = doc_review_unresolved_comments($docId);
        if ($unresolved > 0) {
            return [
                'ok'    => false,
                'error' => '还有 ' . $unresolved . ' 条未解决评论，先解决评论再标“已通过”',
                'code'  => 409,
            ];
        }
    }

    if ($current === $status) {
        $atStmt = db()->prepare('SELECT review_status_at FROM documents WHERE id = ?');
        $atStmt->execute([$docId]);
        if ($note !== '') {
            doc_review_log_add($docId, $current, $status, $userId, 'note', '', $note);
        }
        return [
            'ok'     => true,
            'status' => $status,
            'label'  => $map[$status],
            'at'     => (string)($atStmt->fetchColumn() ?: ''),
            'by'     => $userId,
            'changed' => false,
            'noted'  => $note !== '',
        ];
    }

    $upd = db()->prepare(
        'UPDATE documents
         SET review_status = ?, review_status_at = NOW(), review_status_by = ?
         WHERE id = ? AND deleted_at IS NULL'
    );
    $upd->execute([$status, $userId, $docId]);

    doc_review_log_add($docId, $current, $status, $userId, 'manual', '手动从「' . doc_review_status_label($current) . '」改为「' . $map[$status] . '」', $note);

    $collabLock = null;
    if ($status === 'approved') {
        require_once __DIR__ . '/collab.php';
        $collabLock = collab_lock_room($docId);
    }

    $atStmt = db()->prepare('SELECT review_status_at FROM documents WHERE id = ?');
    $atStmt->execute([$docId]);
    $at = (string)($atStmt->fetchColumn() ?: '');

    return [
        'ok'     => true,
        'status' => $status,
        'label'  => $map[$status],
        'at'     => $at,
        'by'     => $userId,
        'changed' => true,
        'noted' => $note !== '',
        'locked' => $status === 'approved',
        'collab_lock' => $collabLock,
    ];
}

/**
 * 自动回退：只在当前状态是 approved 时生效。
 * 评论类原因退回 in_review，内容类原因退回 draft。
 * 返回 ['changed'=>bool,'from'=>...,'to'=>...]；不满足条件时 changed=false。
 */
function doc_review_auto_revert(int $docId, string $reason, ?int $actorId = null, string $detail = ''): array
{
    if ($docId <= 0) {
        return ['changed' => false];
    }

    $stmt = db()->prepare('SELECT review_status FROM documents WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$docId]);
    $current = $stmt->fetchColumn();
    if ($current === false || !doc_review_is_approved((string)$current)) {
        return ['changed' => false];
    }

    $target = in_array($reason, ['new_comment', 'reopened_comment'], true) ? 'in_review' : 'draft';
    $upd = db()->prepare(
        "UPDATE documents
         SET review_status = ?, review_status_at = NOW(), review_status_by = ?
         WHERE id = ? AND review_status = 'approved' AND deleted_at IS NULL"
    );
    $upd->execute([$target, $actorId, $docId]);
    if ($upd->rowCount() < 1) {
        return ['changed' => false];
    }

    doc_review_log_add(
        $docId,
        'approved',
        $target,
        $actorId,
        $reason,
        $detail !== '' ? $detail : ('自动回退为「' . doc_review_status_label($target) . '」')
    );

    return [
        'changed' => true,
        'from'    => 'approved',
        'to'      => $target,
        'label'   => doc_review_status_label($target),
    ];
}
