<?php
/**
 * 统一文档时间线：把散在不同表里的事件聚到一条时间轴上。
 *
 * 只读聚合，不新增事件表；时间线展示的是现有数据的真实时间。
 * 分享链接与访问记录只对可管理文档的人展示（普通成员看不到谁分享过、被访问多少次）。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/review.php';

function timeline_event(string $at, string $kind, string $tone, string $title, string $detail = '', string $actor = '', string $link = ''): array
{
    return [
        'at'     => $at,
        'kind'   => $kind,
        'tone'   => $tone,
        'title'  => $title,
        'detail' => $detail,
        'actor'  => $actor,
        'link'   => $link,
    ];
}

function timeline_short(string $text, int $limit = 90): string
{
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if ($text === '') {
        return '';
    }
    return mb_strlen($text, 'UTF-8') > $limit
        ? mb_substr($text, 0, $limit, 'UTF-8') . '…'
        : $text;
}

/**
 * 读取一篇文档的时间线，按时间倒序。
 *
 * @param array $doc          doc_get_for_user() 返回的文档
 * @param bool  $showShare    是否展示分享链接与访问记录（只有所有者/管理员为 true）
 * @param int   $limit        最多返回多少条
 */
function doc_timeline(array $doc, bool $showShare = false, int $limit = 120): array
{
    $docId = (int)($doc['id'] ?? 0);
    if ($docId <= 0) {
        return [];
    }
    $limit = max(20, min(300, $limit));
    $pdo = db();
    $events = [];
    $editorLink = 'editor.php?id=' . $docId;

    // 1. 文档创建
    $kind = (string)($doc['kind'] ?? 'note');
    $kindLabel = $kind === 'file' ? '文件占位' : ($kind === 'imported' ? '导入文档' : '在线笔记');
    $events[] = timeline_event(
        (string)$doc['created_at'],
        'doc',
        'info',
        '创建文档',
        $kindLabel . ' · 初始状态为草稿',
        (string)($doc['owner_name'] ?? ''),
        $editorLink
    );

    // 2. 文件上传 / 转换（同一文档可能有主文件和历史挂接文件）
    $fileStmt = $pdo->prepare(
        'SELECT f.*, u.username AS owner_name
         FROM files f LEFT JOIN users u ON u.id = f.user_id
         WHERE f.document_id = ? OR f.id = ?
         ORDER BY f.id ASC'
    );
    $fileStmt->execute([$docId, (int)($doc['primary_file_id'] ?? 0)]);
    foreach ($fileStmt->fetchAll() as $f) {
        $fileLink = 'file.php?id=' . (int)$f['id'];
        $events[] = timeline_event(
            (string)$f['created_at'],
            'file',
            'info',
            '上传文件《' . (string)$f['name'] . '》',
            human_size((int)$f['size']) . ' · ' . strtoupper((string)$f['ext']) . ' · 原件保留',
            (string)($f['owner_name'] ?? ''),
            $fileLink
        );
        if (!empty($f['converted_at'])) {
            $engine = trim((string)($f['convert_engine'] ?? ''));
            $events[] = timeline_event(
                (string)$f['converted_at'],
                'file',
                'ok',
                '文件转换完成',
                (string)$f['name'] . ($engine !== '' ? ' · ' . $engine : '') . ' · 已生成预览/可编辑件',
                (string)($f['owner_name'] ?? ''),
                $fileLink
            );
        } elseif (file_ingest_status_safe($f) === 'failed') {
            $events[] = timeline_event(
                (string)$f['created_at'],
                'file',
                'danger',
                '文件转换失败',
                timeline_short((string)($f['convert_error'] ?? '转换失败，原件仍可下载')),
                (string)($f['owner_name'] ?? ''),
                $fileLink
            );
        }
    }

    // 3. 正文版本
    $verStmt = $pdo->prepare(
        'SELECT id, editor_name, name, chars, created_at
         FROM doc_versions WHERE doc_id = ?
         ORDER BY id DESC LIMIT 40'
    );
    $verStmt->execute([$docId]);
    foreach ($verStmt->fetchAll() as $v) {
        $isNamed = trim((string)($v['name'] ?? '')) !== '';
        $events[] = timeline_event(
            (string)$v['created_at'],
            'version',
            'muted',
            $isNamed ? '保存命名版本「' . (string)$v['name'] . '」' : '保存版本 #' . (int)$v['id'],
            (int)$v['chars'] . ' 字' . ($isNamed ? ' · 手动命名' : ' · 自动留档'),
            (string)($v['editor_name'] ?? ''),
            'history.php?doc=' . $docId
        );
    }

    // 4. 评论：发表 / 解决。回复也进入时间线，但标题区分。
    $comStmt = $pdo->prepare(
        'SELECT c.id, c.parent_id, c.body, c.quote, c.resolved_at, c.created_at, c.guest_name,
                u.username
         FROM doc_comments c LEFT JOIN users u ON u.id = c.user_id
         WHERE c.doc_id = ?
         ORDER BY c.id DESC LIMIT 60'
    );
    $comStmt->execute([$docId]);
    foreach ($comStmt->fetchAll() as $c) {
        $actor = (string)($c['username'] ?: ($c['guest_name'] ?: '访客'));
        $quote = trim((string)($c['quote'] ?? ''));
        $detail = ($quote !== '' ? '“' . timeline_short($quote, 40) . '” · ' : '') . timeline_short((string)$c['body']);
        $events[] = timeline_event(
            (string)$c['created_at'],
            'comment',
            'info',
            !empty($c['parent_id']) ? '回复评论 #' . (int)$c['parent_id'] : '发表评论 #' . (int)$c['id'],
            $detail,
            $actor,
            $editorLink
        );
        if (!empty($c['resolved_at'])) {
            $events[] = timeline_event(
                (string)$c['resolved_at'],
                'comment',
                'ok',
                '解决评论 #' . (int)$c['id'],
                '未解决评论数减一',
                '',
                $editorLink
            );
        }
    }

    // 5. 审阅状态变更；审批意见单独存在 note 字段里
    $reviewStmt = $pdo->prepare(
        'SELECT l.*, u.username AS actor_name
         FROM doc_review_logs l LEFT JOIN users u ON u.id = l.actor_id
         WHERE l.doc_id = ?
         ORDER BY l.id DESC LIMIT 60'
    );
    $reviewStmt->execute([$docId]);
    foreach ($reviewStmt->fetchAll() as $r) {
        $from = $r['from_status'] ? doc_review_status_label((string)$r['from_status']) : '—';
        $to = doc_review_status_label((string)$r['to_status']);
        $detailParts = [];
        if ((string)$r['reason'] !== 'note') {
            $detailParts[] = $from . ' → ' . $to;
        }
        if (!empty($r['note'])) {
            $detailParts[] = '审批意见：' . timeline_short((string)$r['note'], 90);
        }
        if (!empty($r['detail'])) {
            $detailParts[] = timeline_short((string)$r['detail'], 90);
        }
        $tone = (string)$r['to_status'] === 'approved' ? 'ok'
            : ((string)$r['to_status'] === 'in_review' ? 'warn' : 'muted');
        $events[] = timeline_event(
            (string)$r['created_at'],
            'review',
            $tone,
            (string)$r['reason'] === 'note' ? '补充审批意见' : '审阅状态变更',
            implode(' · ', $detailParts),
            (string)($r['actor_name'] ?? ''),
            'review_log.php?doc=' . $docId
        );
    }

    // 6. 分享：只对可管理者展示。访问按天聚合，不暴露 IP / UA。
    if ($showShare) {
        $shareStmt = $pdo->prepare(
            'SELECT id, label, role, views, max_views, expires_at, revoked_at, created_at, last_viewed_at
             FROM share_links WHERE doc_id = ? ORDER BY id DESC LIMIT 30'
        );
        $shareStmt->execute([$docId]);
        foreach ($shareStmt->fetchAll() as $s) {
            $label = trim((string)($s['label'] ?? '')) !== '' ? (string)$s['label'] : '未命名链接 #' . (int)$s['id'];
            $role = (string)$s['role'] === 'comment' ? '可评论' : '只读';
            $events[] = timeline_event(
                (string)$s['created_at'],
                'share',
                'info',
                '创建分享链接「' . $label . '」',
                $role . ' · 已访问 ' . (int)$s['views'] . ((int)$s['max_views'] > 0 ? ' / ' . (int)$s['max_views'] : '') . ' 次',
                '',
                $editorLink
            );
            if (!empty($s['revoked_at'])) {
                $events[] = timeline_event(
                    (string)$s['revoked_at'],
                    'share',
                    'danger',
                    '吊销分享链接「' . $label . '」',
                    '链接立即失效',
                    '',
                    $editorLink
                );
            }
            if (!empty($s['last_viewed_at'])) {
                $events[] = timeline_event(
                    (string)$s['last_viewed_at'],
                    'share',
                    'muted',
                    '分享链接「' . $label . '」最近一次访问',
                    '累计 ' . (int)$s['views'] . ' 次',
                    '',
                    $editorLink
                );
            }
        }

        $viewStmt = $pdo->prepare(
            'SELECT DATE(created_at) AS day, COUNT(*) AS n, MAX(created_at) AS last_at
             FROM share_views WHERE doc_id = ?
             GROUP BY DATE(created_at) ORDER BY day DESC LIMIT 20'
        );
        $viewStmt->execute([$docId]);
        foreach ($viewStmt->fetchAll() as $v) {
            $events[] = timeline_event(
                (string)$v['last_at'],
                'share',
                'muted',
                '分享链接被访问',
                (string)$v['day'] . ' 当天 ' . (int)$v['n'] . ' 次访问 · 不记录 IP / UA',
                '',
                ''
            );
        }
    }

    usort($events, function ($a, $b) {
        $ta = strtotime((string)$a['at']) ?: 0;
        $tb = strtotime((string)$b['at']) ?: 0;
        if ($ta === $tb) {
            return 0;
        }
        return $tb <=> $ta;
    });

    return array_slice($events, 0, $limit);
}

/** 兼容老数据没有 ingest_status 列时的文件状态读取 */
function file_ingest_status_safe(array $row): string
{
    $s = (string)($row['ingest_status'] ?? 'ready');
    return in_array($s, ['ready', 'converting', 'failed'], true) ? $s : 'ready';
}

/** 给页面分组用：按日期切成 [date => events] */
function timeline_group_by_day(array $events): array
{
    $groups = [];
    foreach ($events as $ev) {
        $day = substr((string)$ev['at'], 0, 10);
        if ($day === '') {
            $day = '未知日期';
        }
        $groups[$day][] = $ev;
    }
    return $groups;
}
