<?php
/**
 * 分享链接（share_links 表）相关的小工具
 * 一篇文档可以开多条链接：各自的用途、有效期、次数上限、密码都能不一样
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/util.php';

/** 当前文档的所有链接（新的在前） */
function share_links_for_doc(int $docId): array
{
    $stmt = db()->prepare(
        'SELECT id, doc_id, token, label, role, password_hash, expires_at, max_views, views, last_viewed_at, created_at, revoked_at
         FROM share_links WHERE doc_id = ? ORDER BY id DESC'
    );
    $stmt->execute([$docId]);
    return $stmt->fetchAll();
}

/** 链接状态：active / revoked / expired / exhausted */
function share_link_status(array $link): string
{
    if (!empty($link['revoked_at'])) {
        return 'revoked';
    }
    if (!empty($link['expires_at']) && strtotime($link['expires_at']) <= time()) {
        return 'expired';
    }
    if (!empty($link['max_views']) && (int)$link['views'] >= (int)$link['max_views']) {
        return 'exhausted';
    }
    return 'active';
}

function share_status_label(string $status): string
{
    switch ($status) {
        case 'revoked':   return '已吊销';
        case 'expired':   return '已过期';
        case 'exhausted': return '次数已用完';
        default:          return '生效中';
    }
}

/** 拼出对外链接：后台填了“对外访问地址”就用它，否则用当前请求的 host */
function share_link_url(string $token): string
{
    // site_base_url 优先；未配置时由 absolute_url() 校验 Host，避免 Host 头污染。
    return absolute_url('public.php?t=' . rawurlencode($token));
}

/**
 * 新建一条链接
 * @param array $opts label, days(0=永久), max_views(0=不限), password(''=无密码)
 */
function share_create_link(int $docId, array $opts): array
{
    $token = bin2hex(random_bytes(16)); // 32 位
    $label = mb_substr(trim((string)($opts['label'] ?? '')), 0, 40, 'UTF-8');
    $role  = (string)($opts['role'] ?? 'view');
    if (!in_array($role, ['view', 'comment'], true)) {
        $role = 'view';
    }
    $days  = (int)($opts['days'] ?? 0);
    $maxViews = (int)($opts['max_views'] ?? 0);
    $password = (string)($opts['password'] ?? '');

    $expiresAt = $days > 0 ? date('Y-m-d 23:59:59', strtotime('+' . $days . ' days')) : null;
    $maxViews  = $maxViews > 0 ? $maxViews : null;
    $hash      = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : null;

    $pdo = db();
    $stmt = $pdo->prepare(
        'INSERT INTO share_links (doc_id, token, label, role, password_hash, expires_at, max_views, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
    );
    $stmt->execute([
        $docId,
        $token,
        $label !== '' ? $label : null,
        $role,
        $hash,
        $expiresAt,
        $maxViews,
    ]);

    return [
        'id'     => (int)$pdo->lastInsertId(),
        'token'  => $token,
        'url'    => share_link_url($token),
        'label'  => $label,
        'role'   => $role,
        'has_password' => $hash !== null,
        'expires_at'   => $expiresAt,
        'max_views'    => $maxViews,
        'views'        => 0,
    ];
}

/** 吊销（只影响指定文档的指定链接） */
function share_revoke_link(int $docId, int $linkId): bool
{
    $stmt = db()->prepare(
        'UPDATE share_links SET revoked_at = NOW() WHERE id = ? AND doc_id = ? AND revoked_at IS NULL'
    );
    $stmt->execute([$linkId, $docId]);
    return $stmt->rowCount() > 0;
}

/** 给前端用的精简结构 */
function share_link_view(array $link): array
{
    return [
        'id'           => (int)$link['id'],
        'url'          => share_link_url($link['token']),
        'label'        => (string)($link['label'] ?? ''),
        'role'         => (string)($link['role'] ?? 'view'),
        'role_label'   => (($link['role'] ?? 'view') === 'comment') ? '可评论' : '只读',
        'has_password' => !empty($link['password_hash']),
        'expires_at'   => $link['expires_at'],
        'max_views'    => $link['max_views'] !== null ? (int)$link['max_views'] : null,
        'views'        => (int)$link['views'],
        'last_viewed_at' => $link['last_viewed_at'],
        'created_at'   => $link['created_at'],
        'status'       => share_link_status($link),
        'status_label' => share_status_label(share_link_status($link)),
    ];
}
