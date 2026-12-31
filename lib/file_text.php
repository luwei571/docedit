<?php
/**
 * 附件文本索引：docx/xlsx/pptx 用 ZipArchive 直接抽 XML；PDF 优先 pdftotext，
 * 没有该二进制时用 smalot/pdfparser 兜底；.doc/.ppt 用内置 OLE 解析，.xls 用
 * LibreOffice/xls2csv 或内置 BIFF8 SST。工具不存在时明确标记 unsupported。
 * 抽取失败不影响上传，只影响文件全文搜索。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ole.php';

$fileTextAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($fileTextAutoload)) {
    require_once $fileTextAutoload;
}

const FILE_TEXT_MAX = 2000000;

function file_text_get(int $fileId): ?array
{
    $stmt = db()->prepare('SELECT * FROM file_text WHERE file_id = ?');
    $stmt->execute([$fileId]);
    return $stmt->fetch() ?: null;
}

function file_text_save(int $fileId, string $text, string $status = 'ready', string $error = ''): void
{
    $text = mb_substr($text, 0, FILE_TEXT_MAX, 'UTF-8');
    db()->prepare(
        'INSERT INTO file_text (file_id, text, status, error, extracted_at)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE text = VALUES(text), status = VALUES(status), error = VALUES(error), extracted_at = NOW()'
    )->execute([$fileId, $text, $status, $error !== '' ? mb_substr($error, 0, 500, 'UTF-8') : null]);
}

function file_text_extract(int $fileId, string $absPath, string $ext): array
{
    $ext = strtolower($ext);
    if ($fileId <= 0 || !is_file($absPath)) {
        return ['ok' => false, 'status' => 'failed', 'error' => '文件不存在'];
    }
    if (filesize($absPath) > 16 * 1024 * 1024) {
        file_text_save($fileId, '', 'unsupported', '文件超过 16MB，未建立全文索引');
        return ['ok' => false, 'status' => 'unsupported', 'error' => '文件过大'];
    }
    try {
        $text = '';
        $status = 'ready';
        $error = '';
        if ($ext === 'docx') {
            $text = file_text_from_docx($absPath);
        } elseif ($ext === 'xlsx') {
            $text = file_text_from_xlsx($absPath);
        } elseif ($ext === 'pptx') {
            $text = file_text_from_pptx($absPath);
        } elseif ($ext === 'pdf') {
            $text = file_text_from_pdf($absPath);
        } elseif ($ext === 'doc') {
            $text = file_text_from_doc($absPath);
        } elseif ($ext === 'ppt') {
            $text = file_text_from_ppt($absPath);
        } elseif ($ext === 'xls') {
            $text = file_text_from_xls($absPath);
        } else {
            $status = 'unsupported';
            $error = '该格式不建立文本索引';
        }
        if ($status === 'ready' && trim($text) === '') {
            $status = 'unsupported';
            $error = '没有抽取到可搜索文字（可能是扫描件或空文件）';
        }
        $text = file_text_normalize($text);
        file_text_save($fileId, $text, $status, $error);
        return ['ok' => $status === 'ready', 'status' => $status, 'error' => $error, 'chars' => mb_strlen($text, 'UTF-8')];
    } catch (Throwable $e) {
        file_text_save($fileId, '', 'failed', $e->getMessage());
        return ['ok' => false, 'status' => 'failed', 'error' => $e->getMessage()];
    }
}

function file_text_normalize(string $text): string
{
    $text = str_replace(["\r\n", "\r", "\xC2\xA0"], ["\n", "\n", ' '], $text);
    $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
    return trim($text);
}

function file_text_zip_open(string $path): ?ZipArchive
{
    if (!class_exists('ZipArchive')) return null;
    $zip = new ZipArchive();
    return $zip->open($path) === true ? $zip : null;
}

function file_text_from_docx(string $path): string
{
    $zip = file_text_zip_open($path);
    if (!$zip) throw new RuntimeException('无法打开 .docx（ZIP 读取失败）');
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    if ($xml === false) throw new RuntimeException('.docx 缺少 word/document.xml');
    $xml = preg_replace('~</w:p>~', "\n", $xml) ?? $xml;
    $xml = preg_replace('~<w:tab[^>]*/>~', "\t", $xml) ?? $xml;
    return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function file_text_from_xlsx(string $path): string
{
    $zip = file_text_zip_open($path);
    if (!$zip) throw new RuntimeException('无法打开 .xlsx（ZIP 读取失败）');
    $parts = [];
    $shared = $zip->getFromName('xl/sharedStrings.xml');
    if ($shared !== false) {
        $parts[] = file_text_xml_texts($shared, 't');
    }
    $workbook = $zip->getFromName('xl/workbook.xml');
    if ($workbook !== false && preg_match_all('~<sheet\b[^>]*\bname="([^"]+)"~u', $workbook, $m)) {
        $parts[] = implode("\n", $m[1]);
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string)$zip->getNameIndex($i);
        if (!preg_match('~^xl/worksheets/sheet\d+\.xml$~', $name)) continue;
        $xml = $zip->getFromName($name);
        if ($xml !== false) $parts[] = file_text_xml_texts($xml, 't') . "\n" . file_text_xml_texts($xml, 'v');
    }
    $zip->close();
    return implode("\n", array_filter($parts, static fn($p) => trim((string)$p) !== ''));
}

function file_text_from_pptx(string $path): string
{
    $zip = file_text_zip_open($path);
    if (!$zip) throw new RuntimeException('无法打开 .pptx（ZIP 读取失败）');
    $parts = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string)$zip->getNameIndex($i);
        if (!preg_match('~^ppt/slides/slide\d+\.xml$~', $name)) continue;
        $xml = $zip->getFromName($name);
        if ($xml !== false) $parts[] = file_text_xml_texts($xml, 'a:t');
    }
    $zip->close();
    return implode("\n", array_filter($parts, static fn($p) => trim((string)$p) !== ''));
}

/** 从 XML 中抽 <t> 文本节点，按段落换行。 */
function file_text_xml_texts(string $xml, string $tag): string
{
    $tag = preg_quote($tag, '~');
    if (!preg_match_all('~<' . $tag . '(?:\s[^>]*)?>(.*?)</' . $tag . '>~su', $xml, $m)) return '';
    $out = [];
    foreach ($m[1] as $v) {
        $out[] = html_entity_decode(strip_tags((string)$v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return implode("\n", $out);
}

/** 旧版 Word .doc：OLE WordDocument + 0Table/1Table 的 piece table。 */
function file_text_from_doc(string $path): string
{
    $streams = ole_streams($path);
    $word = $streams['WordDocument'] ?? '';
    if ($word === '') throw new RuntimeException('.doc 缺少 WordDocument 流');

    $fcMin = ole_u32($word, 0x18);
    $fcMac = ole_u32($word, 0x1C);
    $flags = ole_u16($word, 0x0A);
    $tableName = ($flags & 0x0200) ? '1Table' : '0Table';
    $table = $streams[$tableName] ?? '';

    $out = '';
    if ($table !== '' && strlen($table) >= 0x01AA) {
        $fcClx = ole_u32($table, 0x01A2);
        $lcbClx = ole_u32($table, 0x01A6);
        if ($fcClx > 0 && $lcbClx > 4 && $fcClx + $lcbClx <= strlen($table)) {
            $pos = $fcClx;
            $end = $fcClx + $lcbClx;
            $plc = null;
            while ($pos < $end) {
                $type = ord($table[$pos]);
                if ($type === 0x01) {
                    $cb = ole_u16($table, $pos + 1);
                    $pos += 3 + $cb;
                } elseif ($type === 0x02) {
                    $lcb = ole_u32($table, $pos + 1);
                    if ($lcb > 4 && $pos + 5 + $lcb <= strlen($table)) {
                        $plc = substr($table, $pos + 5, $lcb);
                    }
                    break;
                } else {
                    break;
                }
            }
            if ($plc !== null) {
                $n = intdiv(strlen($plc) - 4, 12);
                if ($n > 0) {
                    $pcdBase = 4 * ($n + 1);
                    for ($i = 0; $i < $n; $i++) {
                        $cpStart = ole_u32($plc, $i * 4);
                        $cpEnd = ole_u32($plc, ($i + 1) * 4);
                        if ($cpEnd <= $cpStart) continue;
                        $pcd = $pcdBase + $i * 8;
                        if ($pcd + 8 > strlen($plc)) break;
                        $fcRaw = ole_u32($plc, $pcd + 2);
                        $compressed = ($fcRaw & 0x40000000) !== 0;
                        $fc = $fcRaw & 0x3FFFFFFF;
                        if ($compressed) $fc = intdiv($fc, 2);
                        $chars = $cpEnd - $cpStart;
                        $bytes = $compressed ? $chars : $chars * 2;
                        if ($fc < 0 || $fc + $bytes > strlen($word)) continue;
                        $raw = substr($word, $fc, $bytes);
                        $out .= file_text_decode_word_chunk($raw, $compressed);
                    }
                }
            }
        }
    }

    if ($out === '' && $fcMin > 0 && $fcMac > $fcMin && $fcMac <= strlen($word)) {
        $raw = substr($word, $fcMin, $fcMac - $fcMin);
        $compressed = strpos($raw, "\0") === false;
        $out = file_text_decode_word_chunk($raw, $compressed);
    }
    return $out;
}

function file_text_decode_word_chunk(string $raw, bool $compressed): string
{
    if ($compressed) {
        $text = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    } else {
        $text = mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
    }
    $text = str_replace(["\r", "\x07"], ["\n", "\t"], $text);
    return $text;
}

/** 旧版 PowerPoint .ppt：递归扫描 PowerPoint Document 里的文本 atom。 */
function file_text_from_ppt(string $path): string
{
    $streams = ole_streams($path);
    $doc = $streams['PowerPoint Document'] ?? '';
    if ($doc === '') throw new RuntimeException('.ppt 缺少 PowerPoint Document 流');
    $out = [];
    file_text_ppt_scan($doc, 0, strlen($doc), 0, $out);
    return implode("\n", $out);
}

function file_text_ppt_scan(string $data, int $start, int $end, int $depth, array &$out): void
{
    $pos = $start;
    while ($pos + 8 <= $end) {
        $ver = ole_u16($data, $pos);
        $type = ole_u16($data, $pos + 2);
        $len = ole_u32($data, $pos + 4);
        if ($len <= 0 || $pos + 8 + $len > $end) break;
        $payload = substr($data, $pos + 8, $len);
        if ($type === 4000) { // TextCharsAtom：UTF-16LE
            $out[] = mb_convert_encoding($payload, 'UTF-8', 'UTF-16LE');
        } elseif ($type === 4008) { // TextBytesAtom：单字节
            $out[] = mb_convert_encoding($payload, 'UTF-8', 'Windows-1252');
        } elseif (($ver & 0x0F) === 0x0F && $depth < 12) {
            file_text_ppt_scan($payload, 0, strlen($payload), $depth + 1, $out);
        }
        $pos += 8 + $len;
    }
}

/** 旧版 Excel .xls：先试 LibreOffice/xls2csv，失败时用 BIFF8 SST 做最小抽取。 */
function file_text_from_xls_biff(string $path): string
{
    $streams = ole_streams($path);
    $book = $streams['Workbook'] ?? ($streams['Book'] ?? '');
    if ($book === '') throw new RuntimeException('.xls 缺少 Workbook 流');
    $out = [];
    $pos = 0;
    $len = strlen($book);
    while ($pos + 4 <= $len) {
        $type = ole_u16($book, $pos);
        $size = ole_u16($book, $pos + 2);
        $pos += 4;
        if ($pos + $size > $len) break;
        if ($type === 0x00FC && $size >= 8) { // SST
            $data = substr($book, $pos, $size);
            $at = 8; // 忽略 total / unique 计数
            $strings = 0;
            $unique = ole_u32($data, 4);
            while ($at < strlen($data) && $strings < $unique) {
                $cch = ole_u16($data, $at);
                if ($cch === 0 && $at + 2 >= strlen($data)) break;
                $at += 2;
                $flags = ord($data[$at] ?? "\0");
                $at++;
                $high = ($flags & 0x01) !== 0;
                $ext = ($flags & 0x04) !== 0;
                $rich = ($flags & 0x08) !== 0;
                $runs = 0;
                $extLen = 0;
                if ($rich) { $runs = ole_u16($data, $at); $at += 2; }
                if ($ext) { $extLen = ole_u32($data, $at); $at += 4; }
                $bytes = $high ? $cch * 2 : $cch;
                if ($at + $bytes > strlen($data)) break;
                $raw = substr($data, $at, $bytes);
                $at += $bytes;
                $out[] = $high
                    ? mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE')
                    : mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
                if ($rich) $at += $runs * 4;
                if ($ext) $at += $extLen;
                $strings++;
            }
        }
        $pos += $size;
    }
    return implode("\n", $out);
}

/**
 * PDF 文本抽取：优先 pdftotext（排版更好），没有安装或抽不出文字时，
 * 用纯 PHP 的 smalot/pdfparser 兜底，保证 PDF 至少能按正文建立全文索引。
 */
function file_text_from_pdf(string $path): string
{
    $primaryError = '';
    try {
        $text = file_text_from_command('pdftotext', ['-layout', '-enc', 'UTF-8', $path, '-']);
        if (trim($text) !== '') return $text;
        $primaryError = 'pdftotext 未抽取到文字';
    } catch (Throwable $e) {
        $primaryError = $e->getMessage();
    }

    if (!class_exists('Smalot\\PdfParser\\Parser')) {
        throw new RuntimeException(
            'PDF 文本抽取失败：' . $primaryError . '；且未安装 smalot/pdfparser'
        );
    }

    try {
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($path);
        $text = $pdf->getText();
        if (trim($text) !== '') return $text;
        // 两个解析器都能打开但都没文字，交给上层标记 unsupported（可能是扫描件）。
        return '';
    } catch (Throwable $e) {
        throw new RuntimeException(
            'PDF 文本抽取失败：' . $primaryError . '；smalot/pdfparser：' . $e->getMessage()
        );
    }
}

function file_text_from_xls(string $path): string
{
    // 优先 LibreOffice 的 csv 转换；没有就退回 xls2csv。
    $tool = file_text_find_tool('libreoffice') ?: file_text_find_tool('soffice');
    if ($tool) {
        $tmp = DATA_DIR . '/tmp/file-text-' . bin2hex(random_bytes(6));
        if (!is_dir($tmp)) @mkdir($tmp, 0775, true);
        $cmd = escapeshellarg($tool) . ' --headless --convert-to csv --outdir ' . escapeshellarg($tmp) . ' ' . escapeshellarg($path) . ' 2>&1';
        @exec($cmd, $out, $code);
        $csv = glob($tmp . '/*.csv') ?: [];
        $text = $csv ? (string)@file_get_contents($csv[0]) : '';
        foreach ($csv as $f) @unlink($f);
        @rmdir($tmp);
        if ($code === 0 && trim($text) !== '') return $text;
    }
    try {
        $fallback = file_text_from_command('xls2csv', [$path]);
        if (trim($fallback) !== '') return $fallback;
    } catch (Throwable $e) {
        // 工具不存在时继续用内置 BIFF8 SST 读取
    }
    return file_text_from_xls_biff($path);
}

function file_text_find_tool(string $name): ?string
{
    static $cache = [];
    if (array_key_exists($name, $cache)) return $cache[$name];
    $candidates = [
        DATA_DIR . '/bin/' . $name,
        DATA_DIR . '/bin/' . $name . '.exe',
        '/usr/bin/' . $name,
        '/usr/local/bin/' . $name,
    ];
    foreach ($candidates as $c) {
        if (is_file($c) && (PHP_OS_FAMILY === 'Windows' || is_executable($c))) return $cache[$name] = $c;
    }
    if (!function_exists('exec')) return $cache[$name] = null;
    $cmd = PHP_OS_FAMILY === 'Windows' ? 'where ' . escapeshellarg($name) . ' 2>NUL' : 'command -v ' . escapeshellarg($name) . ' 2>/dev/null';
    @exec($cmd, $out, $code);
    if ($code === 0 && !empty($out[0]) && is_file(trim($out[0]))) {
        return $cache[$name] = trim($out[0]);
    }
    return $cache[$name] = null;
}

function file_text_from_command(string $tool, array $args): string
{
    $bin = file_text_find_tool($tool);
    if (!$bin) {
        throw new RuntimeException('服务器未安装 ' . $tool . '，该格式暂不建立全文索引');
    }
    if (!function_exists('exec')) {
        throw new RuntimeException('服务器禁用了 exec，无法调用 ' . $tool);
    }
    $cmd = escapeshellarg($bin);
    foreach ($args as $arg) $cmd .= ' ' . escapeshellarg($arg);
    $cmd .= ' 2>&1';
    @exec($cmd, $out, $code);
    if ($code !== 0) {
        throw new RuntimeException($tool . ' 抽取失败（exit ' . $code . '）');
    }
    return implode("\n", $out);
}
