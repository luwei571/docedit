<?php
/**
 * 修改文档审阅状态 / 指派审批人。
 * POST: id、action=status|assign、status、note、assignee_id、due_at、_csrf
 * 所有者/管理员可改任意状态并指派；被指派审批人可以“通过/驳回”。
 */

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/doc_access.php';
require_once __DIR__ . '/lib/review.php';
require_once __DIR__ . '/lib/comments.php';
require_once __DIR__ . '/lib/approval.php';

$user = require_login_api();
$id = (int)($_POST['id'] ?? 0);
$action = (string)($_POST['action'] ?? 'status');
$status = (string)($_POST['status'] ?? '');
$note = trim((string)($_POST['note'] ?? ''));

header('Content-Type: application/json; charset=utf-8');

if (!csrf_verify($_POST['_csrf'] ?? null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => '页面已失效，请刷新后重试'], JSON_UNESCAPED_UNICODE);
    exit;
}

$doc = doc_get_for_user($id, $user);
if (!$doc) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '文档不存在或你没有访问权限'], JSON_UNESCAPED_UNICODE);
    exit;
}
$isOwner = doc_can_manage((string)$doc['role']);
$isAssignee = (int)($doc['review_assignee_id'] ?? 0) === (int)$user['id'];

if ($action === 'assign') {
    if (!$isOwner) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '只有文档所有者可以指派审批人'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $assigneeIds = $_POST['assignee_ids'] ?? null;
    if (is_array($assigneeIds)) {
        $dues = (array)($_POST['dues'] ?? []);
        $res = approval_chain_replace($id, array_values($assigneeIds), array_values($dues), (int)$user['id'], $note);
        if (!$res['ok']) {
            http_response_code((int)($res['code'] ?? 400));
            echo json_encode($res, JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode([
            'ok' => true,
            'action' => 'assign_chain',
            'status' => 'in_review',
            'label' => doc_review_status_label('in_review'),
            'tone' => doc_review_status_tone('in_review'),
            'assignee' => $res['assignee'],
            'assignee_id' => $res['assignee_id'],
            'due_at' => $res['due_at'],
            'steps' => $res['steps'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $res = doc_review_assign(
        $id,
        (int)($_POST['assignee_id'] ?? 0),
        (string)($_POST['due_at'] ?? ''),
        (int)$user['id'],
        $note
    );
    if (!$res['ok']) {
        http_response_code((int)($res['code'] ?? 400));
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode([
        'ok' => true,
        'action' => 'assign',
        'status' => 'in_review',
        'label' => doc_review_status_label('in_review'),
        'tone' => doc_review_status_tone('in_review'),
        'assignee' => $res['assignee'],
        'assignee_id' => $res['assignee_id'],
        'due_at' => $res['due_at'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$isOwner && !($isAssignee && in_array($status, ['approved', 'rejected'], true))) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '只有文档所有者或被指派审批人可以修改这个状态'], JSON_UNESCAPED_UNICODE);
    exit;
}

$viaChain = false;
if (in_array($status, ['approved', 'rejected'], true) && approval_chain_active($id)) {
    $current = approval_current_step($id);
    if (!$current || (int)$current['assignee_id'] !== (int)$user['id']) {
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => '这篇文档使用顺序审批链，必须由当前审批人逐级通过；所有者如需取消，请先把状态改为草稿'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $res = approval_decide($id, (int)$user['id'], $status, $note);
    $viaChain = true;
} else {
    $res = doc_review_status_set($id, $status, (int)$user['id'], $note);
}
if (!$res['ok']) {
    http_response_code((int)($res['code'] ?? 400));
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

// 单审批人模式下由审批人给出结论时，通知文档所有者；审批链已在推进逻辑里通知。
if (!$viaChain && !$isOwner && in_array($status, ['approved', 'rejected'], true) && (int)$doc['user_id'] > 0) {
    notification_add(
        (int)$doc['user_id'],
        (int)$user['id'],
        'review',
        $id,
        null,
        $user['username'] . ' 把《' . (string)$doc['title'] . '》' . doc_review_status_label($status)
    );
}

$payload = [
    'ok'      => true,
    'status'  => $res['status'],
    'label'   => $res['label'],
    'tone'    => doc_review_status_tone($res['status']),
    'at'      => $res['at'] ?? '',
    'changed' => $res['changed'] ?? false,
    'noted'   => $res['noted'] ?? false,
    'locked'  => $res['locked'] ?? ($res['status'] === 'approved'),
    'collab_lock' => $res['collab_lock'] ?? null,
];
if ($viaChain) {
    $payload['via_chain'] = true;
    $payload['final'] = !empty($res['final']);
    $payload['next_assignee'] = $res['next_assignee'] ?? '';
    $payload['next_step'] = $res['next_step'] ?? 0;
}
echo json_encode($payload, JSON_UNESCAPED_UNICODE);
