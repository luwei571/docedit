<?php
/**
 * 交付包构建：笔记型文档打包 DOCX + Markdown + 打印页/PDF + README；
 * 文件型文档打包原件 + 已有预览 PDF + README。
 * Web 请求在 mPDF 模式下只入队，实际构建由 worker 调 bundle_build()。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/doc_access.php';
require_once __DIR__ . '/docx.php';
require_once __DIR__ . '/markdown.php';
require_once __DIR__ . '/files.php';
require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/pmjson.php';

function bundle_build(int $docId, int $userId): array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user) return ['ok' => false, 'error' => '账号不存在'];
    $doc = doc_get_for_user($docId, $user);
    if (!$doc) return ['ok' => false, 'error' => '文档不存在或没有访问权限'];
    if (!doc_can_manage((string)$doc['role'])) return ['ok' => false, 'error' => '只有文档所有者可以生成交付包'];
    if (!class_exists('ZipArchive')) return ['ok' => false, 'error' => '服务器没有启用 zip 扩展'];

    $title = trim((string)$doc['title']) ?: '未命名文档';
    $safeTitle = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '', $title) ?: '未命名文档';
    $safeTitle = mb_substr($safeTitle, 0, 60, 'UTF-8');
    $tmpDir = DATA_DIR . '/tmp/bundle/' . bin2hex(random_bytes(6));
    if (!is_dir($tmpDir) && !mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) {
        return ['ok' => false, 'error' => '无法创建交付包临时目录'];
    }
    $entries = [];
    $notes = [];
    $kind = (string)($doc['kind'] ?? 'note');

    if ($kind === 'file') {
        $fileId = (int)($doc['primary_file_id'] ?? 0);
        $file = $fileId > 0 ? file_get_any($fileId) : null;
        if (!$file) {
            return ['ok' => false, 'error' => '文件型文档的原件不存在'];
        }
        $src = file_abs($file);
        if (is_file($src)) {
            $name = '原件-' . preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '', (string)$file['name']);
            copy($src, $tmpDir . '/' . $name);
            $entries[] = $name;
        }
        if (file_has_normalized_view($file)) {
            $view = file_view_abs($file);
            if (is_file($view)) {
                copy($view, $tmpDir . '/预览-' . $safeTitle . '.pdf');
                $entries[] = '预览-' . $safeTitle . '.pdf';
            }
        }
        $notes[] = '文件型文档：已保留原件，预览 PDF 仅在服务器已生成时放入。';
    } else {
        $html = ($doc['doc_format'] ?? '') === 'json' && !empty($doc['content_json'])
            ? pmjson_to_html($doc['content_json'])
            : (string)$doc['content'];
        $html = sanitize_html($html);

        try {
            $docx = docx_from_html($html, null, ['toc' => true, 'page_numbers' => true]);
            file_put_contents($tmpDir . '/' . $safeTitle . '.docx', $docx);
            $entries[] = $safeTitle . '.docx';
        } catch (Throwable $e) {
            $notes[] = 'DOCX 生成失败：' . $e->getMessage();
        }

        try {
            $md = html_to_markdown($html, $title);
            file_put_contents($tmpDir . '/' . $safeTitle . '.md', $md);
            $entries[] = $safeTitle . '.md';
        } catch (Throwable $e) {
            $notes[] = 'Markdown 生成失败：' . $e->getMessage();
        }

        if (pdf_engine() === 'browser') {
            try {
                $printHtml = pdf_document_html($doc, (string)($doc['owner_name'] ?? $user['username']));
                file_put_contents($tmpDir . '/' . $safeTitle . '-打印页.html', $printHtml);
                $entries[] = $safeTitle . '-打印页.html';
                $notes[] = '低配模式没有服务端 PDF：已附自包含打印页，浏览器打开后按 Ctrl+P 另存为 PDF。';
            } catch (Throwable $e) {
                $notes[] = '打印页生成失败：' . $e->getMessage();
            }
        } else {
            $pdf = pdf_for_document($docId, $userId);
            if (!empty($pdf['ok'])) {
                copy((string)$pdf['path'], $tmpDir . '/' . $safeTitle . '.pdf');
                @unlink((string)$pdf['path']);
                $entries[] = $safeTitle . '.pdf';
            } else {
                $notes[] = 'PDF 生成失败：' . (string)($pdf['error'] ?? '未知原因');
            }
        }

        if ((int)($doc['source_file_id'] ?? 0) > 0) {
            $srcFile = file_get_any((int)$doc['source_file_id']);
            if ($srcFile && is_file(file_abs($srcFile))) {
                $srcName = '来源-' . preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '', (string)$srcFile['name']);
                copy(file_abs($srcFile), $tmpDir . '/' . $srcName);
                $entries[] = $srcName;
            }
        }
    }

    $readme = "交付包：" . $title . "\n"
        . "生成时间：" . date('Y-m-d H:i:s') . "\n"
        . "生成账号：" . $user['username'] . "\n"
        . "包含文件：\n- " . implode("\n- ", $entries) . "\n";
    if ($notes) {
        $readme .= "\n说明：\n- " . implode("\n- ", $notes) . "\n";
    }
    $readme .= "\nPDF 引擎：" . pdf_engine_label() . "。";
    if (pdf_engine() === 'browser') {
        $readme .= "低配模式默认不生成服务端 PDF，请打开「" . $safeTitle . "-打印页.html」后用浏览器打印 / 另存为 PDF。\n";
    } else {
        $readme .= "PDF 由服务器端 mPDF 生成；DOCX 与 Markdown 来自当前已保存正文。\n";
    }
    file_put_contents($tmpDir . '/README.txt', $readme);

    $zipPath = $tmpDir . '/bundle.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['ok' => false, 'error' => '无法创建 ZIP 交付包'];
    }
    $zip->addFile($tmpDir . '/README.txt', 'README.txt');
    foreach ($entries as $entry) {
        $path = $tmpDir . '/' . $entry;
        if (is_file($path)) $zip->addFile($path, $entry);
    }
    $zip->close();

    // 清掉临时目录里未进 ZIP 的中间文件，只留 bundle.zip 给下载/队列清理。
    foreach (glob($tmpDir . '/*') ?: [] as $path) {
        if (basename($path) !== 'bundle.zip') {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
    }
    $file = $safeTitle . '-交付包.zip';
    return ['ok' => true, 'path' => $zipPath, 'filename' => $file, 'tmp_dir' => $tmpDir, 'entries' => $entries, 'notes' => $notes];
}

function bundle_stream(array $bundle): void
{
    $path = (string)($bundle['path'] ?? '');
    if (!is_file($path)) {
        http_response_code(404);
        exit('交付包文件不存在。');
    }
    $file = (string)($bundle['filename'] ?? '交付包.zip');
    $ascii = preg_replace('/[^\x20-\x7E]/', '_', $file);
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
}
