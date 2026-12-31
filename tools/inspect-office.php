<?php
/**
 * 命令行诊断 Office 文件为什么被文件库拒绝。
 * 用法：php tools\inspect-office.php "C:\path\to\file.docx"
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../lib/files.php';

if ($argc < 2) {
    fwrite(STDERR, "用法：php tools\\inspect-office.php \"文件路径\"\n");
    exit(2);
}

$path = $argv[1];
if (!is_file($path)) {
    fwrite(STDERR, "文件不存在：$path\n");
    exit(2);
}
$ext = file_ext($path);
$magic = file_magic($path);
$labels = ['zip' => 'ZIP 容器', 'ole' => '老式 Office 二进制 / 加密 OOXML', 'pdf' => 'PDF', 'other' => '其他'];
$size = filesize($path);

echo "文件：$path\n";
echo '大小：' . number_format((int)$size) . " 字节\n";
echo "后缀：.$ext\n";
echo '文件头：' . ($labels[$magic] ?? $magic) . "\n";

if ($magic === 'zip' && class_exists('ZipArchive')) {
    $zip = new ZipArchive();
    $rc = $zip->open($path);
    if ($rc === true) {
        $keys = ['[Content_Types].xml', 'word/document.xml', 'xl/workbook.xml', 'ppt/presentation.xml'];
        echo "ZIP 内关键部件：\n";
        foreach ($keys as $k) {
            echo '  ' . (($zip->locateName($k) !== false) ? '有' : '无') . "  $k\n";
        }
        $zip->close();
    } else {
        echo "ZIP 打不开，错误码：$rc\n";
    }
}

$reason = file_office_reject_reason($path, $ext);
echo $reason === null ? "结论：内容校验通过（如果后缀在支持列表内）。\n" : "结论：会被拒绝——$reason\n";
