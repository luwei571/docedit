<?php
/**
 * 图片处理：入库前统一重编码
 * - 长边压到 1600px
 * - 不透明图存 JPEG（质量 82），带透明通道的存 PNG
 * - 同时生成 480px 缩略图
 * - 重编码天然丢弃 EXIF / 恶意附加数据
 * - GIF 保留原文件（保动画），只额外生成缩略图
 * - 按重编码后的内容哈希去重，相同图片复用已有文件
 */

require_once __DIR__ . '/db.php';

const IMG_MAX_EDGE   = 1600;
const IMG_THUMB_EDGE = 480;
const IMG_JPEG_QUALITY = 82;
const IMG_PNG_LEVEL    = 8;
/** PNG 超过这个体积（字节）就退回 JPEG：截图应该远小于它，照片类 PNG 压不住 */
const IMG_PNG_KEEP_LIMIT = 1200 * 1024;

/** JPEG 不支持透明底，先铺白再编码 */
function image_write_flat_jpeg($src, string $path, int $w, int $h): bool
{
    $flat = imagecreatetruecolor($w, $h);
    $white = imagecolorallocate($flat, 255, 255, 255);
    imagefilledrectangle($flat, 0, 0, $w, $h, $white);
    imagecopy($flat, $src, 0, 0, 0, 0, $w, $h);
    $ok = imagejpeg($flat, $path, IMG_JPEG_QUALITY);
    imagedestroy($flat);
    return (bool)$ok;
}

/**
 * @param array $file $_FILES['file'] 元素
 * @return array{ok:bool,error?:string,url?:string,thumb?:string,width?:int,height?:int,bytes_before?:int,bytes_after?:int}
 */
function image_store(array $file): array
{
    $tmp = $file['tmp_name'] ?? '';
    if ($tmp === '' || !is_file($tmp)) {
        return ['ok' => false, 'error' => '没有收到文件'];
    }

    $info = @getimagesize($tmp);
    if ($info === false) {
        return ['ok' => false, 'error' => '这个文件不是有效的图片'];
    }

    $type = $info[2] ?? null;
    $allowed = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];
    if (!in_array($type, $allowed, true)) {
        return ['ok' => false, 'error' => '只支持 JPG / PNG / GIF / WebP'];
    }

    // 手机原图常见 4000px 以上，先按像素总量拦一道，避免解码爆内存
    if ((int)$info[0] * (int)$info[1] > 40 * 1000 * 1000) {
        return ['ok' => false, 'error' => '图片像素过大（超过 4000 万像素），请先压缩再上传'];
    }

    $subDir = date('Ym');
    $dir = UPLOAD_DIR . '/' . $subDir;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => '服务器无法写入 uploads 目录'];
    }

    $base = bin2hex(random_bytes(16));
    $bytesBefore = (int)filesize($tmp);

    // GIF：保持原始文件（保留动画），只做缩略图
    if ($type === IMAGETYPE_GIF) {
        $name = $base . '.gif';
        if (!@move_uploaded_file($tmp, $dir . '/' . $name)) {
            if (!@copy($tmp, $dir . '/' . $name)) {
                return ['ok' => false, 'error' => '保存文件失败'];
            }
        }
        @chmod($dir . '/' . $name, 0644);
        $thumb = image_make_thumb($dir . '/' . $name, $type, $dir . '/' . $base . '-thumb.jpg');
        $url = '/uploads/' . $subDir . '/' . $name;
        $thumbAbs = $dir . '/' . $base . '-thumb.jpg';
        $hit = image_dedupe($dir . '/' . $name, $thumbAbs, $url, $thumb, (int)$info[0], (int)$info[1]);
        if ($hit !== null) {
            @unlink($dir . '/' . $name);
            @unlink($thumbAbs);
            return array_merge($hit, ['bytes_before' => $bytesBefore, 'dedup' => true]);
        }
        return [
            'ok'           => true,
            'url'          => $url,
            'thumb'        => $thumb,
            'width'        => (int)$info[0],
            'height'       => (int)$info[1],
            'bytes_before' => $bytesBefore,
            'bytes_after'  => (int)@filesize($dir . '/' . $name),
        ];
    }

    $src = @imagecreatefromstring(file_get_contents($tmp));
    if (!$src) {
        return ['ok' => false, 'error' => '图片解码失败，请换一张试试'];
    }

    $w = imagesx($src);
    $h = imagesy($src);
    $keepAlpha = image_looks_transparent($src, $type);

    // 长边超过上限才缩放
    $out = $src;
    if (max($w, $h) > IMG_MAX_EDGE) {
        $ratio = IMG_MAX_EDGE / max($w, $h);
        $nw = max(1, (int)round($w * $ratio));
        $nh = max(1, (int)round($h * $ratio));
        $scaled = imagescale($src, $nw, $nh, IMG_BILINEAR_FIXED);
        if ($scaled) {
            imagedestroy($src);
            $out = $scaled;
            $w = $nw;
            $h = $nh;
        }
    }

    // 透明图、以及 PNG 源图先按 PNG 存（截图文字锐利）；其余走 JPEG
    $ext = ($keepAlpha || $type === IMAGETYPE_PNG) ? 'png' : 'jpg';
    $name = $base . '.' . $ext;
    $target = $dir . '/' . $name;

    if ($keepAlpha) {
        imagealphablending($out, false);
        imagesavealpha($out, true);
        $ok = imagepng($out, $target, IMG_PNG_LEVEL);
    } elseif ($type === IMAGETYPE_PNG) {
        // PNG 多半是截图 / 图表：先按 PNG 存，保证文字锐利；
        // 体积实在压不下来（照片类 PNG）再退回 JPEG
        imagepng($out, $target, IMG_PNG_LEVEL);
        if (@filesize($target) > IMG_PNG_KEEP_LIMIT) {
            @unlink($target);
            $ext = 'jpg';
            $name = $base . '.' . $ext;
            $target = $dir . '/' . $name;
            $ok = image_write_flat_jpeg($out, $target, $w, $h);
        } else {
            $ok = true;
        }
    } else {
        $ok = image_write_flat_jpeg($out, $target, $w, $h);
    }

    if (!$ok) {
        imagedestroy($out);
        return ['ok' => false, 'error' => '图片重新编码失败'];
    }

    $thumbPath = $dir . '/' . $base . '-thumb.' . ($keepAlpha ? 'png' : 'jpg');
    image_write_thumb($out, $thumbPath, $keepAlpha);
    $thumb = '/uploads/' . $subDir . '/' . basename($thumbPath);
    imagedestroy($out);

    @chmod($target, 0644);

    $url = '/uploads/' . $subDir . '/' . $name;
    $hit = image_dedupe($target, $thumbPath, $url, $thumb, $w, $h);
    if ($hit !== null) {
        @unlink($target);
        @unlink($thumbPath);
        return array_merge($hit, ['bytes_before' => $bytesBefore, 'dedup' => true]);
    }

    return [
        'ok'           => true,
        'url'          => $url,
        'thumb'        => $thumb,
        'width'        => $w,
        'height'       => $h,
        'bytes_before' => $bytesBefore,
        'bytes_after'  => (int)@filesize($target),
    ];
}

/**
 * 依内容哈希复用已有图片；命中返回已有文件信息，未命中则登记新文件。
 * 返回 null 表示这是新图，文件保留。
 */
function image_dedupe(string $target, string $thumbPath, string $url, string $thumbUrl, int $w, int $h): ?array
{
    $hash = @hash_file('sha256', $target);
    if ($hash === false) {
        return null;
    }
    try {
        $pdo = db();
        $st = $pdo->prepare('SELECT content_hash, url, thumb_url, width, height, bytes FROM media_images WHERE content_hash = ?');
        $st->execute([$hash]);
        $row = $st->fetch();
        if ($row) {
            $abs = dirname(__DIR__) . $row['url'];
            if (is_file($abs)) {
                $pdo->prepare('UPDATE media_images SET last_used_at = NOW() WHERE content_hash = ?')->execute([$hash]);
                return [
                    'ok'        => true,
                    'url'       => $row['url'],
                    'thumb'     => is_file(dirname(__DIR__) . $row['thumb_url']) ? $row['thumb_url'] : $row['url'],
                    'width'     => (int)$row['width'],
                    'height'    => (int)$row['height'],
                    'bytes_after' => (int)$row['bytes'],
                ];
            }
            $pdo->prepare('DELETE FROM media_images WHERE content_hash = ?')->execute([$hash]);
        }
        $ins = $pdo->prepare(
            'INSERT INTO media_images (content_hash, url, thumb_url, width, height, bytes, created_at, last_used_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE last_used_at = NOW()'
        );
        $ins->execute([$hash, $url, $thumbUrl, $w, $h, (int)@filesize($target)]);
    } catch (Throwable $e) {
        // 去重登记失败不影响上传
    }
    return null;
}

/** 采样判断是否存在透明像素（只对可能有 alpha 的格式做） */
function image_looks_transparent($im, int $type): bool
{
    if (!in_array($type, [IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        return false;
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $stepX = max(1, (int)($w / 24));
    $stepY = max(1, (int)($h / 24));
    for ($y = 0; $y < $h; $y += $stepY) {
        for ($x = 0; $x < $w; $x += $stepX) {
            $rgba = imagecolorsforindex($im, imagecolorat($im, $x, $y));
            if (isset($rgba['alpha']) && $rgba['alpha'] > 20) {
                return true;
            }
        }
    }
    return false;
}

function image_write_thumb($src, string $path, bool $keepAlpha): string
{
    $w = imagesx($src);
    $h = imagesy($src);
    $ratio = min(1, IMG_THUMB_EDGE / max($w, $h));
    $tw = max(1, (int)round($w * $ratio));
    $th = max(1, (int)round($h * $ratio));

    $dst = imagecreatetruecolor($tw, $th);
    if ($keepAlpha) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $trans = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $tw, $th, $trans);
    } else {
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $tw, $th, $white);
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);

    if ($keepAlpha) {
        imagepng($dst, $path, IMG_PNG_LEVEL);
    } else {
        imagejpeg($dst, $path, 70);
    }
    imagedestroy($dst);

    return $path;
}

/** GIF 专用：读第一帧做缩略图，失败就返回空串 */
function image_make_thumb(string $file, int $type, string $thumbPath): string
{
    $im = @imagecreatefromstring(file_get_contents($file));
    if (!$im) {
        return '';
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $ratio = min(1, IMG_THUMB_EDGE / max($w, $h));
    $tw = max(1, (int)round($w * $ratio));
    $th = max(1, (int)round($h * $ratio));

    $dst = imagecreatetruecolor($tw, $th);
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefilledrectangle($dst, 0, 0, $tw, $th, $white);
    imagecopyresampled($dst, $im, 0, 0, 0, 0, $tw, $th, $w, $h);
    imagejpeg($dst, $thumbPath, 70);
    imagedestroy($dst);
    imagedestroy($im);

    return '/uploads/' . date('Ym') . '/' . basename($thumbPath);
}
