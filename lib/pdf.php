<?php
/**
 * PDF 渲染层：
 *   PDF_ENGINE=browser  默认低配模式，服务端完全不启动渲染进程，由 print.php 交给浏览器打印；
 *   PDF_ENGINE=mpdf     纯 PHP mPDF 渲染，只由后台 worker 在队列里调用。
 *
 * 这里不再调用 Chrome/Edge，也不依赖 LibreOffice。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/html.php';
require_once __DIR__ . '/pmjson.php';
require_once __DIR__ . '/doc_access.php';

/* 旧的 Chrome 打印 token 已随无头渲染一起移除；浏览器打印页只认当前登录态。 */

function pdf_user_from_id(int $userId): ?array
{
    $stmt = db()->prepare('SELECT id, username, role, disabled_at FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row || !empty($row['disabled_at'])) {
        return null;
    }
    $row['is_admin'] = (string)($row['role'] ?? '') === 'admin';
    return $row;
}

/** 当前 PDF 引擎：不合法值一律回落 browser，保证低配服务器不会误启动外部进程。 */
function pdf_engine(): string
{
    $engine = defined('PDF_ENGINE') ? strtolower(trim((string)PDF_ENGINE)) : 'browser';
    return in_array($engine, ['browser', 'mpdf'], true) ? $engine : 'browser';
}

function pdf_engine_label(): string
{
    return pdf_engine() === 'mpdf' ? 'mPDF 服务端' : '浏览器打印';
}

/** mPDF 是否真的装好了；没装时不要假装能生成 PDF。 */
function pdf_mpdf_available(): bool
{
    static $available = null;
    if ($available !== null) {
        return $available;
    }
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        return $available = false;
    }
    require_once $autoload;
    return $available = class_exists('\\Mpdf\\Mpdf');
}

function pdf_mpdf_temp_dir(): string
{
    $dir = DATA_DIR . '/tmp/mpdf';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('无法创建 mPDF 临时目录');
    }
    return $dir;
}

/** 把本地 /uploads 或 media.php?p= 图片转成 data URI，避免渲染时再请求 PHP。 */
function pdf_inline_images(string $html): string
{
    return preg_replace_callback('~<img\b[^>]*?\bsrc=("|\')([^"\']+)\1~i', function (array $m): string {
        $src = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $path = '';
        $parts = parse_url($src);
        if (isset($parts['query'])) {
            parse_str($parts['query'], $q);
            if (!empty($q['p'])) {
                $path = (string)$q['p'];
            }
        }
        if ($path === '') {
            $path = (string)($parts['path'] ?? '');
        }
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if (strpos($path, 'uploads/') !== 0) {
            return $m[0];
        }
        $abs = UPLOAD_DIR . '/' . substr($path, strlen('uploads/'));
        if (!is_file($abs) || filesize($abs) > 12 * 1024 * 1024) {
            return $m[0];
        }
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($abs) : '';
        if ($mime === '' || strpos($mime, 'image/') !== 0) {
            return $m[0];
        }
        $data = @file_get_contents($abs);
        if ($data === false) return $m[0];
        return str_replace($m[2], 'data:' . $mime . ';base64,' . base64_encode($data), $m[0]);
    }, $html) ?? $html;
}

function pdf_document_content(array $doc): string
{
    $raw = ($doc['doc_format'] ?? '') === 'json' && !empty($doc['content_json'])
        ? pmjson_to_html((string)$doc['content_json'])
        : (string)($doc['content'] ?? '');
    return pdf_inline_images(sanitize_html($raw));
}

/**
 * 浏览器打印页使用的完整 HTML：保留站点样式，页面内已经带 A4 版式。
 * 注意：这个 HTML 只给浏览器打开，不交给 mPDF；mPDF 使用下面的轻量 HTML。
 */
function pdf_document_html(array $doc, string $ownerName): string
{
    $content = pdf_document_content($doc);
    $css = @file_get_contents(dirname(__DIR__) . '/assets/style.css');
    $title = htmlspecialchars((string)($doc['title'] ?? '未命名文档'), ENT_QUOTES, 'UTF-8');
    $owner = htmlspecialchars($ownerName, ENT_QUOTES, 'UTF-8');
    $updated = htmlspecialchars((string)($doc['updated_at'] ?? ''), ENT_QUOTES, 'UTF-8');
    $printCss = '
@page { size: A4; margin: 18mm 16mm 20mm; }
html, body { background: #fff; margin: 0; padding: 0; }
.print-sheet { width: 210mm; min-height: 297mm; margin: 0 auto; padding: 18mm 16mm 20mm; background: #fff; box-sizing: border-box; }
.print-title { font-size: 26px; line-height: 1.45; margin: 0 0 8px; font-weight: 680; }
.print-meta { font-size: 12px; color: #6d757a; border-bottom: 1px solid #eee; padding-bottom: 12px; margin-bottom: 22px; }
.print-sheet h2, .print-sheet h3 { break-after: avoid; page-break-after: avoid; }
.print-sheet img, .print-sheet table { max-width: 100%; }
.print-sheet tr, .print-sheet td, .print-sheet th { break-inside: avoid; page-break-inside: avoid; }
.print-sheet a { color: #12715f; text-decoration: underline; }
';
    return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>' . $title . '</title>'
        . '<style>' . ($css ?: '') . '</style><style>' . $printCss . '</style></head><body>'
        . '<article class="print-sheet"><h1 class="print-title">' . $title . '</h1>'
        . '<p class="print-meta">作者 ' . $owner . ' · 最近保存 ' . $updated . '</p>'
        . '<div id="reader">' . $content . '</div></article></body></html>';
}

/** mPDF 使用的轻量 HTML：不加载整份站点 CSS，避免复杂选择器拖慢/干扰分页。 */
function pdf_mpdf_html(array $doc, string $ownerName): string
{
    $content = pdf_document_content($doc);
    $title = htmlspecialchars((string)($doc['title'] ?? '未命名文档'), ENT_QUOTES, 'UTF-8');
    $owner = htmlspecialchars($ownerName, ENT_QUOTES, 'UTF-8');
    $updated = htmlspecialchars((string)($doc['updated_at'] ?? ''), ENT_QUOTES, 'UTF-8');
    $css = '
body { font-size: 12pt; line-height: 1.75; color: #222; }
h1 { font-size: 22pt; line-height: 1.4; margin: 0 0 8px; }
h2 { font-size: 17pt; margin: 18px 0 8px; page-break-after: avoid; }
h3 { font-size: 14pt; margin: 14px 0 6px; page-break-after: avoid; }
p { margin: 0 0 9px; }
ul, ol { margin: 0 0 10px 20px; }
img { max-width: 100%; }
table { width: 100%; border-collapse: collapse; margin: 10px 0; }
th, td { border: 1px solid #bbb; padding: 4px 5px; font-size: 10pt; vertical-align: top; }
th { background: #f1f3f2; font-weight: bold; }
blockquote { margin: 10px 0; padding: 6px 12px; border-left: 3px solid #bbb; color: #555; }
a { color: #12715f; text-decoration: underline; }
.meta { font-size: 9pt; color: #666; border-bottom: 1px solid #ddd; padding-bottom: 8px; margin-bottom: 16px; }
';
    return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>' . $title . '</title>'
        . '<style>' . $css . '</style></head><body>'
        . '<h1>' . $title . '</h1>'
        . '<p class="meta">作者 ' . $owner . ' · 最近保存 ' . $updated . '</p>'
        . $content . '</body></html>';
}

/**
 * 用 mPDF 把 HTML 写成 PDF。返回 ['ok'=>bool,'error'=>string,'path'=>string]。
 */
function pdf_render_mpdf(string $html, string $outPath, string $title): array
{
    if (!pdf_mpdf_available()) {
        return ['ok' => false, 'error' => '服务器未安装 mPDF（缺少 vendor/autoload.php）；请 composer install，或改用浏览器打印。'];
    }
    $outDir = dirname($outPath);
    if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
        return ['ok' => false, 'error' => '无法创建 PDF 临时目录。'];
    }
    try {
        $defaultConfig = (new \Mpdf\Config\ConfigVariables())->getDefaults();
        $fontDirs = $defaultConfig['fontDir'];
        $defaultFontConfig = (new \Mpdf\Config\FontVariables())->getDefaults();
        $fontData = $defaultFontConfig['fontdata'];

        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 16,
            'margin_right' => 16,
            'margin_top' => 18,
            'margin_bottom' => 20,
            'tempDir' => pdf_mpdf_temp_dir(),
            'fontDir' => array_merge($fontDirs, [dirname(__DIR__) . '/assets/fonts']),
            'fontdata' => $fontData,
            'default_font' => defined('PDF_MPDF_FONT') ? (string)PDF_MPDF_FONT : 'sun-exta',
            'default_font_size' => 12,
        ]);
        $mpdf->SetTitle($title);
        $mpdf->SetCreator('文稿');
        $mpdf->WriteHTML($html);
        $mpdf->Output($outPath, \Mpdf\Output\Destination::FILE);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'mPDF 生成失败：' . mb_substr($e->getMessage(), 0, 300, 'UTF-8')];
    }
    if (!is_file($outPath) || filesize($outPath) < 1000) {
        return ['ok' => false, 'error' => 'mPDF 没有生成有效 PDF。'];
    }
    return ['ok' => true, 'error' => '', 'path' => $outPath];
}

/**
 * 给文档生成 PDF，成功返回临时文件路径；调用方负责清理。
 * 低配 browser 模式不生成文件，返回 browser=true 和打印页地址，由调用方引导用户。
 */
function pdf_for_document(int $docId, int $userId): array
{
    $user = pdf_user_from_id($userId);
    if (!$user) {
        return ['ok' => false, 'error' => '账号不存在或已停用'];
    }
    $doc = doc_get_for_user($docId, $user);
    if (!$doc) {
        return ['ok' => false, 'error' => '文档不存在或没有访问权限'];
    }
    if ((string)($doc['kind'] ?? 'note') === 'file' && (int)($doc['primary_file_id'] ?? 0) > 0) {
        return ['ok' => false, 'error' => '文件型文档请直接下载原件或用文件查看器打印。'];
    }

    $engine = pdf_engine();
    if ($engine === 'browser') {
        return [
            'ok' => false,
            'browser' => true,
            'error' => '当前是浏览器打印模式，服务端不生成 PDF。',
            'print_url' => 'print.php?id=' . $docId,
        ];
    }
    if ($engine !== 'mpdf') {
        return ['ok' => false, 'error' => '不支持的 PDF 引擎：' . $engine];
    }
    if (!pdf_mpdf_available()) {
        return ['ok' => false, 'error' => '服务器未安装 mPDF；请 composer install，或把 DOCEDIT_PDF_ENGINE 设为 browser。'];
    }

    $tmpDir = DATA_DIR . '/tmp/pdf';
    if (!is_dir($tmpDir) && !mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) {
        return ['ok' => false, 'error' => '无法创建 PDF 临时目录'];
    }
    $out = $tmpDir . '/doc-' . $docId . '-' . bin2hex(random_bytes(8)) . '.pdf';
    $html = pdf_mpdf_html($doc, (string)($doc['owner_name'] ?? $user['username']));
    return pdf_render_mpdf($html, $out, (string)($doc['title'] ?? '未命名文档'));
}
