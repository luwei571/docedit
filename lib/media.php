<?php
/**
 * 媒体库：扫描 uploads/YYYYMM 下的图片，给后台看体积、引用情况、清理入口。
 * 体积/去重信息以 media_images 为准；正文仍以 /uploads/... 相对路径引用。
 */

require_once __DIR__ . '/db.php';

const MEDIA_URL_TTL = 3600;

/** 只接受上传时生成的哈希文件名，防止路径穿越。 */
function media_rel_is_valid(string $rel): bool
{
    return (bool)preg_match('#^uploads/\d{6}/[a-f0-9]{32}(?:-thumb)?\.(jpg|jpeg|png|gif|webp)$#i', ltrim(str_replace('\\', '/', $rel), '/'));
}

/** 生成公开分享页使用的短时签名图片 URL。 */
function media_signed_url(string $rel, string $shareToken, int $expiresAt = 0): string
{
    $rel = ltrim(str_replace('\\', '/', $rel), '/');
    if (!media_rel_is_valid($rel) || !preg_match('/^[a-f0-9]{32}$/', $shareToken)) {
        return '/' . $rel;
    }
    $ttl = MEDIA_URL_TTL;
    if ($expiresAt > 0) {
        $ttl = max(60, min($ttl, $expiresAt - time()));
    }
    $exp = time() + $ttl;
    $sig = hash_hmac('sha256', $rel . "\n" . $shareToken . "\n" . $exp, COLLAB_SECRET);
    return '/media.php?p=' . rawurlencode($rel) . '&t=' . $shareToken . '&e=' . $exp . '&s=' . $sig;
}

/** 校验公开分享页的媒体签名。 */
function media_signed_url_valid(string $rel, string $shareToken, int $exp, string $sig): bool
{
    if (!media_rel_is_valid($rel) || !preg_match('/^[a-f0-9]{32}$/', $shareToken) || $exp < time()) {
        return false;
    }
    $expect = hash_hmac('sha256', $rel . "\n" . $shareToken . "\n" . $exp, COLLAB_SECRET);
    return hash_equals($expect, $sig);
}

/** 把公开分享正文中的 /uploads 图片改写成短时签名地址；其他内容不动。 */
function media_public_content(string $html, string $shareToken, int $expiresAt = 0): string
{
    return preg_replace_callback(
        '~(src|href)="(?:/)?(uploads/[0-9]{6}/[a-f0-9]{32}(?:-thumb)?\.(?:jpg|jpeg|png|gif|webp))"~i',
        static function (array $m) use ($shareToken, $expiresAt): string {
            return $m[1] . '="' . media_signed_url($m[2], $shareToken, $expiresAt) . '"';
        },
        $html
    ) ?? $html;
}

function media_dir(): string
{
    return UPLOAD_DIR;
}

/** 相对路径（uploads/202611/xxx.jpg） */
function media_rel(string $abs): string
{
    $base = rtrim(str_replace('\\', '/', UPLOAD_DIR), '/');
    return 'uploads/' . ltrim(str_replace('\\', '/', substr($abs, strlen($base))), '/');
}

/** @return array<int,array{rel:string,abs:string,url:string,thumb_url:string,name:string,size:int,mtime:int}> */
function media_scan(int $limit = 0): array
{
    $root = media_dir();
    if (!is_dir($root)) {
        return [];
    }
    $out = [];
    foreach (glob($root . '/[0-9][0-9][0-9][0-9][0-9][0-9]/*') ?: [] as $abs) {
        if (!is_file($abs)) {
            continue;
        }
        $ext = strtolower((string)pathinfo($abs, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            continue;
        }
        $name = basename($abs);
        // 缩略图是上传时生成的派生文件，不单独占用一个媒体条目
        if (preg_match('/-thumb\.(jpg|jpeg|png|gif|webp)$/i', $name)) {
            continue;
        }
        $rel = media_rel($abs);
        $thumb = glob(preg_replace('/\.(jpg|jpeg|png|gif|webp)$/i', '-thumb.*', $abs) ?: '') ?: [];
        $thumbRel = $thumb && is_file($thumb[0]) ? media_rel($thumb[0]) : $rel;
        $out[] = [
            'rel'       => $rel,
            'abs'       => $abs,
            'url'       => $rel,
            'thumb_url' => $thumbRel,
            'name'      => $name,
            'size'      => (int)filesize($abs),
            'mtime'     => (int)filemtime($abs),
        ];
    }
    usort($out, function ($a, $b) { return $b['mtime'] <=> $a['mtime']; });
    return $limit > 0 ? array_slice($out, 0, $limit) : $out;
}

/** 图片被多少篇文档引用（含回收站，避免还原后缺图） */
function media_ref_count(string $rel): int
{
    $counts = media_ref_counts([$rel]);
    return (int)($counts[$rel] ?? 0);
}

/**
 * 批量统计引用数：一次扫描 documents，最多 40 张图一批，避免媒体页每张图都全表 LIKE。
 *
 * @param array<int,string> $rels
 * @return array<string,int>
 */
function media_ref_counts(array $rels): array
{
    $rels = array_values(array_unique(array_filter(array_map('strval', $rels), function ($v) {
        return $v !== '';
    })));
    $out = [];
    foreach ($rels as $rel) {
        $out[$rel] = 0;
    }
    if (!$rels) {
        return $out;
    }

    foreach (array_chunk($rels, 40) as $chunk) {
        $expr = [];
        $params = [];
        foreach ($chunk as $i => $rel) {
            $like = '%' . addcslashes($rel, '%_\\') . '%';
            $expr[] = 'SUM(CASE WHEN content LIKE ? OR content_json LIKE ? THEN 1 ELSE 0 END) AS c' . $i;
            $params[] = $like;
            $params[] = $like;
        }
        $sql = 'SELECT ' . implode(', ', $expr) . ' FROM documents';
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            foreach ($chunk as $i => $rel) {
                $out[$rel] = (int)($row['c' . $i] ?? 0);
            }
        } catch (Throwable $e) {
            error_log('media ref batch failed: ' . $e->getMessage());
        }
    }
    return $out;
}

/** 删一张没被引用的图（同时清掉它的缩略图） */
function media_delete(string $rel, bool $verifyReferences = true): array
{
    $rel = ltrim(str_replace('\\', '/', $rel), '/');
    if (!preg_match('#^uploads/\d{6}/[a-f0-9]{32}(?:-thumb)?\.(jpg|jpeg|png|gif|webp)$#i', $rel)) {
        return ['ok' => false, 'error' => '路径不合法'];
    }
    $abs = media_dir() . '/' . preg_replace('#^uploads/#', '', $rel);
    if (!is_file($abs)) {
        return ['ok' => false, 'error' => '文件不存在'];
    }
    $isThumb = (bool)preg_match('/-thumb\.(jpg|jpeg|png|gif|webp)$/i', $rel);
    if ($verifyReferences && !$isThumb && media_ref_count($rel) > 0) {
        return ['ok' => false, 'error' => '这张图仍被正文引用，删掉会让文档缺图'];
    }
    if (!@unlink($abs)) {
        return ['ok' => false, 'error' => '删除失败，检查文件权限'];
    }
    if (!$isThumb) {
        foreach (glob(preg_replace('/\.(jpg|jpeg|png|gif|webp)$/i', '-thumb.*', $abs) ?: '') ?: [] as $t) {
            @unlink($t);
        }
        // 同步清掉内容哈希索引，避免去重表指向已经删除的文件
        try {
            db()->prepare('DELETE FROM media_images WHERE url = ? OR thumb_url = ?')
                ->execute(['/' . $rel, '/' . $rel]);
        } catch (Throwable $e) {
            error_log('media index cleanup failed for ' . $rel . ': ' . $e->getMessage());
        }
    }
    return ['ok' => true];
}

function media_totals(): array
{
    // 上传时已经把体积/宽高写进 media_images，后台首屏不需要递归扫目录。
    try {
        $row = db()->query('SELECT COUNT(DISTINCT url) AS n, COALESCE(SUM(bytes), 0) AS b FROM media_images')->fetch();
        if ($row && (int)$row['n'] > 0) {
            return ['count' => (int)$row['n'], 'bytes' => (int)$row['b']];
        }
    } catch (Throwable $e) {
        error_log('media totals from index failed: ' . $e->getMessage());
    }
    $list = media_scan();
    $bytes = 0;
    foreach ($list as $m) {
        $bytes += $m['size'];
    }
    return ['count' => count($list), 'bytes' => $bytes];
}

/** 没有被任何文档（含回收站）引用的图片 */
function media_orphans(int $limit = 0): array
{
    $list = media_scan();
    $counts = media_ref_counts(array_column($list, 'rel'));
    $out = [];
    foreach ($list as $m) {
        if (($counts[$m['rel']] ?? 0) === 0) {
            $out[] = $m;
            if ($limit > 0 && count($out) >= $limit) {
                break;
            }
        }
    }
    return $out;
}

/** 批量清理孤儿图片，返回删除数量与释放字节 */
function media_cleanup_orphans(int $limit = 500): array
{
    $deleted = 0;
    $bytes = 0;
    $failed = 0;
    foreach (media_orphans($limit) as $m) {
        // 孤儿列表已经用批量 LIKE 确认过；清理时不再逐张全表扫描。
        $res = media_delete($m['rel'], false);
        if ($res['ok']) {
            $deleted++;
            $bytes += (int)$m['size'];
        } else {
            $failed++;
        }
    }
    return ['deleted' => $deleted, 'bytes' => $bytes, 'failed' => $failed];
}
