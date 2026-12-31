<?php
/**
 * 评论、@提醒、站内通知。
 *
 * 评论锚点同时保存 quote 与 ProseMirror 位置；位置会随编辑漂移，
 * 因此前端优先按 quote 在正文里定位，位置只作辅助。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/review.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/doc_access.php';
require_once __DIR__ . '/webhook.php';

function comment_list(int $docId, bool $publicOnly = false): array
{
    $stmt = db()->prepare(
        'SELECT c.id, c.doc_id, c.user_id, c.guest_name, c.parent_id, c.body, c.quote,
                c.anchor_from, c.anchor_to, c.anchor_block, c.anchor_block_text, c.resolved_at, c.visibility, c.created_at,
                u.username
         FROM doc_comments c LEFT JOIN users u ON u.id = c.user_id
         WHERE c.doc_id = ?' . ($publicOnly ? " AND c.visibility = 'public'" : '') . '
         ORDER BY c.created_at ASC, c.id ASC'
    );
    $stmt->execute([$docId]);
    $rows = $stmt->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'user_id' => $r['user_id'] !== null ? (int)$r['user_id'] : null,
            'author' => $r['username'] ?: ($r['guest_name'] ?: '访客'),
            'guest' => $r['user_id'] === null,
            'parent_id' => $r['parent_id'] !== null ? (int)$r['parent_id'] : null,
            'body' => (string)$r['body'],
            'quote' => (string)($r['quote'] ?? ''),
            'anchor_from' => $r['anchor_from'] !== null ? (int)$r['anchor_from'] : null,
            'anchor_to' => $r['anchor_to'] !== null ? (int)$r['anchor_to'] : null,
            'anchor_block' => $r['anchor_block'] !== null ? (int)$r['anchor_block'] : null,
            'anchor_block_text' => (string)($r['anchor_block_text'] ?? ''),
            'resolved' => !empty($r['resolved_at']),
            'visibility' => (string)($r['visibility'] ?? 'internal'),
            'created_at' => $r['created_at'],
            'time_label' => human_time($r['created_at']),
        ];
    }
    return $out;
}

function comment_add(int $docId, ?int $userId, ?string $guestName, string $body, string $quote, ?int $from, ?int $to, ?int $parentId = null, ?int $block = null, string $blockText = ''): array
{
    $body = trim($body);
    if ($body === '') {
        return ['ok' => false, 'error' => '评论不能为空'];
    }
    $body = mb_substr($body, 0, 1000, 'UTF-8');
    $quote = mb_substr(trim($quote), 0, 200, 'UTF-8');
    $blockText = mb_substr(trim($blockText), 0, 200, 'UTF-8');
    // 锚点来自浏览器，落库前做一次边界清理，避免负数写入无符号列或半截区间。
    if ($block !== null && $block < 0) {
        $block = null;
    }
    $from = $from !== null ? max(0, $from) : null;
    $to = $to !== null ? max(0, $to) : null;
    if ($from === null || $to === null || $to <= $from) {
        $from = null;
        $to = null;
    }
    // 公开分享页的访客评论不参与正文段落锚定，避免匿名请求伪造段落标记。
    if ($userId === null) {
        $from = null;
        $to = null;
        $block = null;
        $blockText = '';
    }
    $guestName = $guestName !== null ? mb_substr(trim($guestName), 0, 20, 'UTF-8') : null;
    if ($userId === null && $guestName === '') {
        $guestName = '访客';
    }
    // 访客称呼不能和站内账号重名，公开页上会显示“访客”徽标，避免看起来像成员本人。
    if ($userId === null && $guestName !== '') {
        $st = db()->prepare('SELECT 1 FROM users WHERE username = ? LIMIT 1');
        $st->execute([$guestName]);
        if ($st->fetchColumn()) {
            return ['ok' => false, 'error' => '这个称呼和站内成员重名，请换一个'];
        }
    }

    $parentVisibility = 'internal';
    if ($parentId !== null) {
        $stmt = db()->prepare('SELECT id, visibility FROM doc_comments WHERE id = ? AND doc_id = ?');
        $stmt->execute([$parentId, $docId]);
        $parent = $stmt->fetch();
        if (!$parent) {
            return ['ok' => false, 'error' => '回复的评论不存在'];
        }
        $parentVisibility = (string)($parent['visibility'] ?? 'internal');
    }

    // 访客评论默认公开；站内成员默认内部；公开评论下的回复跟随公开，避免公开页只看到半截对话。
    $visibility = $userId === null ? 'public' : ($parentVisibility === 'public' ? 'public' : 'internal');

    $pdo = db();
    $pdo->prepare(
        'INSERT INTO doc_comments (doc_id, user_id, guest_name, parent_id, body, quote, anchor_from, anchor_to, anchor_block, anchor_block_text, visibility, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
    )->execute([$docId, $userId, $userId === null ? $guestName : null, $parentId, $body, $quote !== '' ? $quote : null, $from, $to, $block, $blockText !== '' ? $blockText : null, $visibility]);
    $commentId = (int)$pdo->lastInsertId();

    // 新增未解决评论：如果文档已通过审阅，自动退回“审阅中”。
    $reviewRevert = doc_review_auto_revert($docId, 'new_comment', $userId, '新增未解决评论 #' . $commentId);

    $docStmt = db()->prepare('SELECT id, user_id, title FROM documents WHERE id = ?');
    $docStmt->execute([$docId]);
    $doc = $docStmt->fetch();
    if (!$doc) {
        return ['ok' => true, 'id' => $commentId, 'review_reverted' => $reviewRevert];
    }

    $actorName = '访客';
    if ($userId !== null) {
        $u = db()->prepare('SELECT username FROM users WHERE id = ?');
        $u->execute([$userId]);
        $actorName = (string)($u->fetchColumn() ?: '用户');
    }

    $title = (string)$doc['title'];
    $ownerId = (int)$doc['user_id'];
    $notified = [];
    $ignored = [];

    // 文档作者：别人评论就通知（自己评论自己不通知）
    if ($ownerId > 0 && $ownerId !== (int)$userId) {
        notification_add($ownerId, $userId, 'comment', $docId, $commentId, $actorName . ' 评论了《' . $title . '》');
        $notified[] = $ownerId;
    }

    // @用户名：只在登录用户评论时解析，避免访客伪造提醒
    if ($userId !== null && preg_match_all('/@([A-Za-z0-9_\x{4e00}-\x{9fa5}.-]{1,20})/u', $body, $m)) {
        foreach (array_unique($m[1]) as $name) {
            $stmt = db()->prepare('SELECT id, role FROM users WHERE username = ? AND disabled_at IS NULL LIMIT 1');
            $stmt->execute([$name]);
            $target = $stmt->fetch();
            $uid = (int)($target['id'] ?? 0);
            if ($uid <= 0 || $uid === $userId || in_array($uid, $notified, true)) {
                continue;
            }
            // 用统一的 doc_role 计算权限，包含文件夹成员继承；避免漏发或把标题泄露给无关账号。
            $targetDocStmt = db()->prepare(
                'SELECT id, user_id, folder_id, deleted_at FROM documents
                 WHERE id = ? AND deleted_at IS NULL LIMIT 1'
            );
            $targetDocStmt->execute([$docId]);
            $targetDoc = $targetDocStmt->fetch();
            $role = $targetDoc
                ? doc_role($targetDoc, ['id' => $uid, 'role' => (string)($target['role'] ?? 'user')])
                : 'none';
            if ($role === 'none') {
                $ignored[] = $name;
                continue;
            }
            notification_add($uid, $userId, 'mention', $docId, $commentId, $actorName . ' 在《' . $title . '》里提到了你');
            $notified[] = $uid;
        }
    }

    return ['ok' => true, 'id' => $commentId, 'notified' => $notified, 'ignored' => $ignored, 'review_reverted' => $reviewRevert];
}

/** 可选的外部通知 webhook：只入队，由 worker 异步 POST JSON。 */
function notification_webhook_send(array $payload): void
{
    $url = trim((string)setting('notify_webhook_url', ''));
    if ($url === '' || !function_exists('webhook_job_add')) {
        return;
    }
    webhook_job_add($payload);
}

/** 可选的邮件通知：同样只入队，worker 异步 SMTP 发送。 */
function notification_email_send(array $payload): void
{
    if (!function_exists('email_job_add')) {
        return;
    }
    email_job_add($payload);
}

function notification_add(int $userId, ?int $actorId, string $type, ?int $docId, ?int $commentId, string $message): void
{
    if ($userId <= 0) {
        return;
    }
    $message = mb_substr($message, 0, 255, 'UTF-8');
    try {
        db()->prepare(
            'INSERT INTO notifications (user_id, actor_id, type, doc_id, comment_id, message, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())'
        )->execute([$userId, $actorId, $type, $docId, $commentId, $message]);
    } catch (Throwable $e) {
        error_log('notification insert failed: ' . $e->getMessage());
        return;
    }

    // 站内通知成功后再发外部 webhook；失败只记日志，不影响主流程。
    try {
        $actorName = '';
        if ($actorId) {
            $stmt = db()->prepare('SELECT username FROM users WHERE id = ?');
            $stmt->execute([$actorId]);
            $actorName = (string)($stmt->fetchColumn() ?: '');
        }
        $docTitle = '';
        if ($docId) {
            $stmt = db()->prepare('SELECT title FROM documents WHERE id = ?');
            $stmt->execute([$docId]);
            $docTitle = (string)($stmt->fetchColumn() ?: '');
        }
        notification_webhook_send([
            'event' => 'notification',
            'type' => $type,
            'user_id' => $userId,
            'actor_id' => $actorId,
            'actor_name' => $actorName,
            'doc_id' => $docId,
            'doc_title' => $docTitle,
            'comment_id' => $commentId,
            'message' => $message,
            'created_at' => date('c'),
        ]);
        notification_email_send([
            'event' => 'notification',
            'type' => $type,
            'actor_name' => $actorName,
            'doc_id' => $docId,
            'doc_title' => $docTitle,
            'message' => $message,
        ]);
    } catch (Throwable $e) {
        error_log('notification webhook failed: ' . $e->getMessage());
    }
}

function notification_unread_count(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function notification_list(int $userId, int $limit = 50): array
{
    $stmt = db()->prepare(
        'SELECT n.id, n.type, n.doc_id, n.comment_id, n.message, n.read_at, n.created_at,
                a.username AS actor_name, d.title AS doc_title, d.deleted_at
         FROM notifications n
         LEFT JOIN users a ON a.id = n.actor_id
         LEFT JOIN documents d ON d.id = n.doc_id
         WHERE n.user_id = ?
         ORDER BY n.read_at IS NULL DESC, n.created_at DESC, n.id DESC
         LIMIT ' . (int)$limit
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function notification_mark_all(int $userId): void
{
    db()->prepare('UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL')->execute([$userId]);
}

function notification_mark(int $userId, int $id): void
{
    db()->prepare('UPDATE notifications SET read_at = NOW() WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
}
