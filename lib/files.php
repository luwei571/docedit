<?php
/**
 * 文件库：PDF / Word(.docx) / Excel(.xlsx/.xls) / PPT(.pptx/.ppt) / 旧 Word(.doc)
 * 标准格式保留原件；旧格式只做纯文本预览，不做版式转换。
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/doc_access.php';
require_once __DIR__ . '/file_text.php';

/** 单份文件上限（MB）由后台设置控制，默认 24 */
function file_max_bytes(): int
{
    return file_max_mb() * 1024 * 1024;
}
/* FILE_ALLOWED / FILE_ALLOWED_EXT 在 config.php 统一定义。 */
/* 旧格式后缀：可以上传并做纯文本预览，但不做版式转换。 */
const FILE_LEGACY    = ['doc', 'wps', 'rtf', 'docm', 'dotx', 'ppt'];

/** 取小写扩展名 */
function file_ext(string $name): string
{
    $ext = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
    return preg_match('/^[a-z0-9]{1,8}$/', $ext) ? $ext : '';
}

/** 旧数据后缀：仅用于识别历史文件，低配版不再转换。 */
function file_is_legacy(string $ext): bool
{
    return in_array($ext, FILE_LEGACY, true);
}

/** 给界面用的规范类型（历史老格式仍按 Word 处理） */
function file_kind(array $row): string
{
    $ext = (string)($row['ext'] ?? '');
    if ($ext === 'xls') return 'xlsx';
    if (in_array($ext, ['pdf', 'docx', 'xlsx', 'pptx'], true)) {
        return $ext;
    }
    return 'docx';
}

/** 查看器实际用哪种渲染器：有归一化 PDF 就用 PDF；旧格式没有预览则明确标记 unsupported。 */
function file_view_kind(array $row): string
{
    if (file_is_failed($row)) {
        return 'failed';
    }
    if (!empty($row['view_path'])) {
        return 'pdf';
    }
    if (file_is_legacy((string)($row['ext'] ?? ''))) {
        return 'legacy_text';
    }
    return file_kind($row);
}

function file_kind_label(array $row): string
{
    $ext = (string)($row['ext'] ?? '');
    switch ($ext) {
        case 'pdf':  return 'PDF';
        case 'xlsx':
        case 'xls':  return 'Excel';
        case 'pptx': return 'PPT';
        case 'ppt':  return 'PPT 旧格式';
        case 'doc':
        case 'docm':
        case 'dotx':
        case 'wps':
        case 'rtf':  return 'Word 旧格式';
        case 'docx': return 'Word';
        default:     return '文件';
    }
}

function human_size(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1024 * 1024) {
        return round($bytes / 1024, 1) . ' KB';
    }
    return round($bytes / (1024 * 1024), 1) . ' MB';
}

/** 相对 uploads 的路径转绝对路径 */
function file_rel_abs(string $rel): string
{
    $rel = ltrim(str_replace('\\', '/', $rel), '/');
    $rel = preg_replace('#^uploads/#', '', $rel);
    return UPLOAD_DIR . '/' . $rel;
}

/** 原件绝对路径 */
function file_abs(array $row): string
{
    return file_rel_abs((string)$row['path']);
}

/** 预览件绝对路径（老格式为归一化 PDF） */
function file_view_abs(array $row): string
{
    $rel = !empty($row['view_path']) ? (string)$row['view_path'] : (string)$row['path'];
    return file_rel_abs($rel);
}

/** 可编辑件绝对路径（老格式为归一化 docx） */
function file_edit_abs(array $row): string
{
    $rel = !empty($row['edit_path']) ? (string)$row['edit_path'] : (string)$row['path'];
    return file_rel_abs($rel);
}

function file_can_edit_doc(array $row): bool
{
    if (file_is_failed($row)) {
        return false;
    }
    return (string)($row['ext'] ?? '') === 'docx' || !empty($row['edit_path']);
}

function file_has_normalized_view(array $row): bool
{
    if (file_is_failed($row)) {
        return false;
    }
    return !empty($row['view_path']);
}

/** 上传/转换状态：ready / converting / failed；老数据没有该列时按 ready 处理 */
function file_ingest_status(array $row): string
{
    $s = (string)($row['ingest_status'] ?? 'ready');
    return in_array($s, ['ready', 'converting', 'failed'], true) ? $s : 'ready';
}

function file_is_failed(array $row): bool
{
    return file_ingest_status($row) === 'failed';
}

function file_status_text(array $row): string
{
    $s = file_ingest_status($row);
    if ($s === 'failed') {
        return '旧版转换失败';
    }
    if ($s === 'converting') {
        return '转换中';
    }
    if (!empty($row['view_path'])) {
        return '已转换';
    }
    if (file_is_legacy((string)($row['ext'] ?? ''))) {
        return '旧格式 · 仅原件';
    }
    return '原件';
}

function file_status_tone(array $row): string
{
    $s = file_ingest_status($row);
    if ($s === 'failed') {
        return 'err';
    }
    if ($s === 'converting') {
        return 'warn';
    }
    if (!empty($row['view_path'])) {
        return 'ok';
    }
    if (file_is_legacy((string)($row['ext'] ?? ''))) {
        return 'warn';
    }
    return 'info';
}

/** 列表：按上传时间倒序；limit=0 表示旧调用方要全量 */
function file_list(int $userId, int $limit = 0, int $offset = 0): array
{
    if ($limit > 0) {
        $stmt = db()->prepare('SELECT * FROM files WHERE user_id = ? ORDER BY id DESC LIMIT ' . (int)$limit . ' OFFSET ' . max(0, $offset));
    } else {
        $stmt = db()->prepare('SELECT * FROM files WHERE user_id = ? ORDER BY id DESC');
    }
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function file_count(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM files WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/** 文件名 + 附件文本索引搜索。 */
function file_list_search(int $userId, string $q, int $limit = 0, int $offset = 0): array
{
    $q = trim($q);
    $sql = 'SELECT f.*, CASE WHEN f.name LIKE ? THEN 1 ELSE 0 END AS name_hit
            FROM files f LEFT JOIN file_text ft ON ft.file_id = f.id
            WHERE f.user_id = ? AND (f.name LIKE ? OR ft.text LIKE ?)
            ORDER BY name_hit DESC, f.id DESC';
    if ($limit > 0) $sql .= ' LIMIT ' . (int)$limit . ' OFFSET ' . max(0, $offset);
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $stmt = db()->prepare($sql);
    $stmt->execute([$like, $userId, $like, $like]);
    return $stmt->fetchAll();
}

function file_count_search(int $userId, string $q): int
{
    $q = trim($q);
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM files f LEFT JOIN file_text ft ON ft.file_id = f.id
         WHERE f.user_id = ? AND (f.name LIKE ? OR ft.text LIKE ?)'
    );
    $stmt->execute([$userId, $like, $like]);
    return (int)$stmt->fetchColumn();
}

/** 取单条，带归属校验 */
function file_get(int $id, int $userId): ?array
{
    $stmt = db()->prepare('SELECT * FROM files WHERE id = ? AND user_id = ?');
    $stmt->execute([$id, $userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** 后台用：不校验归属 */
function file_get_any(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM files WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** 按“文件库归属 + 统一文档成员/文件夹继承”取文件。共享文件型文档、文档附件都走这里。 */
function file_get_for_user(int $id, array $user): ?array
{
    $own = file_get($id, (int)$user['id']);
    if ($own) {
        return $own;
    }
    if (is_admin($user)) {
        return file_get_any($id);
    }
    $stmt = db()->prepare(
        'SELECT id FROM documents
         WHERE primary_file_id = ? AND deleted_at IS NULL
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$id]);
    $docId = (int)$stmt->fetchColumn();
    if ($docId > 0) {
        $doc = doc_get_for_user($docId, $user);
        if ($doc) return file_get_any($id);
    }
    $stmt = db()->prepare('SELECT doc_id FROM doc_attachments WHERE file_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$id]);
    $attachmentDocId = (int)$stmt->fetchColumn();
    if ($attachmentDocId > 0 && doc_get_for_user($attachmentDocId, $user)) {
        return file_get_any($id);
    }
    return null;
}

/** 文件标题：去掉扩展名，空名兜底；统一文档对象和文件卡片共用 */
function file_doc_title(array $row): string
{
    $name = trim((string)($row['name'] ?? ''));
    $title = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $name) ?? $name;
    $title = trim($title);
    if ($title === '') {
        $title = '未命名文件';
    }
    return mb_substr($title, 0, TITLE_MAX, 'UTF-8');
}

/**
 * 确保每个文件都有且只有一篇文档对象；返回 documents.id，失败返回 null。
 * 老数据里 documents.primary_file_id 已指向文件的，直接补 files.document_id。
 */
function file_document_ensure(array $row): ?int
{
    $fileId = (int)($row['id'] ?? 0);
    if ($fileId <= 0) {
        return null;
    }
    $docId = (int)($row['document_id'] ?? 0);
    if ($docId > 0) {
        $chk = db()->prepare('SELECT id FROM documents WHERE id = ? AND deleted_at IS NULL');
        $chk->execute([$docId]);
        if ($chk->fetchColumn()) {
            return $docId;
        }
    }

    $find = db()->prepare('SELECT id FROM documents WHERE primary_file_id = ? AND deleted_at IS NULL ORDER BY id ASC LIMIT 1');
    $find->execute([$fileId]);
    $found = $find->fetchColumn();
    if ($found) {
        db()->prepare('UPDATE files SET document_id = ? WHERE id = ? AND document_id IS NULL')->execute([(int)$found, $fileId]);
        return (int)$found;
    }

    try {
        $pdo = db();
        $ins = $pdo->prepare(
            "INSERT INTO documents (user_id, title, content, content_json, doc_format, kind, primary_file_id, review_status, created_at, updated_at)
             VALUES (?, ?, '', NULL, 'html', 'file', ?, 'draft', ?, ?)"
        );
        $created = (string)($row['created_at'] ?? '');
        if ($created === '') {
            $created = date('Y-m-d H:i:s');
        }
        $ins->execute([(int)($row['user_id'] ?? 0), file_doc_title($row), $fileId, $created, $created]);
        $newId = (int)$pdo->lastInsertId();
        db()->prepare('UPDATE files SET document_id = ? WHERE id = ?')->execute([$newId, $fileId]);
        return $newId;
    } catch (Throwable $e) {
        if (!empty($newId)) {
            try {
                db()->prepare('DELETE FROM documents WHERE id = ?')->execute([$newId]);
            } catch (Throwable $ignored) {
            }
        }
        error_log('file document ensure failed for file ' . $fileId . ': ' . $e->getMessage());
        return null;
    }
}

/** 后台用：全站文件列表（带作者名），支持 SQL 过滤与分页 */
function file_list_all_page(string $q = '', string $ext = '', string $status = '', int $limit = 60, int $offset = 0): array
{
    [$where, $params] = file_filter_where($q, $ext, $status);
    $sql = 'SELECT f.*, u.username
            FROM files f JOIN users u ON u.id = f.user_id';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY f.id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function file_count_all(string $q = '', string $ext = '', string $status = ''): int
{
    [$where, $params] = file_filter_where($q, $ext, $status);
    $sql = 'SELECT COUNT(*) FROM files f JOIN users u ON u.id = f.user_id';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function file_sum_bytes_all(string $q = '', string $ext = '', string $status = ''): int
{
    [$where, $params] = file_filter_where($q, $ext, $status);
    $sql = 'SELECT COALESCE(SUM(f.size), 0) FROM files f JOIN users u ON u.id = f.user_id';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/** @return array{0:array<int,string>,1:array<int,mixed>} */
function file_filter_where(string $q, string $ext, string $status): array
{
    $where = [];
    $params = [];
    $q = trim($q);
    if ($q !== '') {
        $where[] = 'f.name LIKE ?';
        $params[] = '%' . addcslashes($q, '%_\\') . '%';
    }
    if (in_array($ext, FILE_ALLOWED, true)) {
        $where[] = 'f.ext = ?';
        $params[] = $ext;
    }
    if (in_array($status, ['ready', 'failed'], true)) {
        if ($status === 'failed') {
            $where[] = "f.ingest_status = 'failed'";
        } else {
            $where[] = "f.ingest_status <> 'failed'";
        }
    }
    return [$where, $params];
}

/** 后台用：全站文件列表（兼容旧调用，最多 500 条） */
function file_list_all(string $q = ''): array
{
    return file_list_all_page($q, '', '', 500, 0);
}

/** 内容嗅探：PDF 头 5 字节 */
function file_sniff_pdf(string $path): bool
{
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return false;
    }
    $head = fread($fh, 5);
    fclose($fh);
    return $head === '%PDF-';
}

/** 内容嗅探：docx / xlsx / pptx 都是 zip，各自查关键部件 */
function file_sniff_docx(string $path): bool
{
    return file_sniff_zip($path, 'word/document.xml');
}

function file_sniff_xlsx(string $path): bool
{
    return file_sniff_zip($path, 'xl/workbook.xml');
}

function file_sniff_pptx(string $path): bool
{
    return file_sniff_zip($path, 'ppt/presentation.xml');
}

/** 文件头：zip / ole（老式 Office 或加密 OOXML）/ pdf / other */
function file_magic(string $path): string
{
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return 'other';
    }
    $head = (string)fread($fh, 8);
    fclose($fh);
    if (strncmp($head, "PK\x03\x04", 4) === 0 || strncmp($head, "PK\x05\x06", 4) === 0) {
        return 'zip';
    }
    if (strncmp($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 8) === 0) {
        return 'ole';
    }
    if (strncmp($head, '%PDF-', 5) === 0) {
        return 'pdf';
    }
    return 'other';
}

/** zip 是否含指定部件；null = 打不开 ZIP，false = 能打开但没这个部件 */
function file_zip_has(string $path, string $entry): ?bool
{
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        $ok = $zip->locateName($entry) !== false;
        $zip->close();
        return $ok;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    if (strncmp($raw, "PK\x03\x04", 4) !== 0) {
        return null;
    }
    return strpos($raw, $entry) !== false;
}

function file_sniff_zip(string $path, string $entry): bool
{
    return file_zip_has($path, $entry) === true;
}

/** 为什么这个 Office 文件不像它的后缀：返回 null 表示通过，否则是给用户看的原因 */
function file_office_reject_reason(string $path, string $ext): ?string
{
    $map = [
        'docx' => ['entry' => 'word/document.xml', 'label' => 'Word（.docx）', 'old' => '.doc'],
        'docm' => ['entry' => 'word/document.xml', 'label' => 'Word 宏文档（.docm）', 'old' => '.doc'],
        'dotx' => ['entry' => 'word/document.xml', 'label' => 'Word 模板（.dotx）', 'old' => '.doc'],
        'xlsx' => ['entry' => 'xl/workbook.xml',  'label' => 'Excel（.xlsx）', 'old' => '.xls'],
        'pptx' => ['entry' => 'ppt/presentation.xml', 'label' => 'PPT（.pptx）', 'old' => '.ppt'],
    ];
    if (!isset($map[$ext])) {
        return null;
    }
    $entry = $map[$ext]['entry'];
    $label = $map[$ext]['label'];
    $old   = $map[$ext]['old'];
    $dot   = '.' . $ext;
    $magic = file_magic($path);

    if ($magic === 'ole') {
        return '这个文件是老式 ' . $old . ' 二进制格式，或设置了打开密码的 ' . $dot . '。只支持无密码的标准 ' . $dot . '；请用 Word/WPS 打开后「另存为 ' . $dot . '」，并取消密码，而不是只改后缀。';
    }
    if ($magic === 'pdf') {
        return '这个文件实际是 PDF，只是后缀写成了 ' . $dot . '。请改回 .pdf，或在 Word/WPS 里另存为 ' . $dot . '。';
    }
    if ($magic !== 'zip') {
        return '这个文件的文件头不是 ZIP（标准 ' . $dot . ' 本质是 ZIP 包），后缀可能被改过，或文件已损坏。请用 Word/WPS 重新「另存为 ' . $dot . '」。';
    }
    $has = file_zip_has($path, $entry);
    if ($has === null) {
        return '这个 ' . $dot . ' 的 ZIP 结构打不开，文件可能下载不完整或已损坏。请重新下载，或用 Word/WPS 重新另存为 ' . $dot . '。';
    }
    if ($has === false) {
        return '这个文件是 ZIP 容器，但里面没有 ' . $entry . '，所以不是真正的 ' . $label . '。常见于把别的格式直接改后缀；请用 Word/WPS 另存为 ' . $dot . '。';
    }
    return null;
}

/** RTF 头：允许 BOM / 空白，前 32 字节内出现 {\rtf */
function file_sniff_rtf(string $path): bool
{
    $fh = @fopen($path, 'rb');
    if (!$fh) {
        return false;
    }
    $head = (string)fread($fh, 32);
    fclose($fh);
    $head = preg_replace('/^\xEF\xBB\xBF/', '', $head) ?? $head;
    return strpos($head, '{\\rtf') !== false;
}

/** 老格式上传前的宽松校验：只接受可能是 Word/WPS 的容器，避免把任意二进制交给转换器 */
function file_legacy_reject_reason(string $path, string $ext): ?string
{
    if ($ext === 'rtf') {
        return file_sniff_rtf($path) ? null : '这个文件不是有效的 RTF（文件头没有 {\\rtf）。请用 Word/WPS 另存为 .rtf 或 .docx。';
    }
    if (in_array($ext, ['docm', 'dotx'], true)) {
        return file_office_reject_reason($path, $ext);
    }

    // .doc / .wps：可能是 OLE 二进制、OOXML（ZIP）或 RTF；其它文件头直接拒绝
    $magic = file_magic($path);
    if ($magic === 'ole' || file_sniff_rtf($path)) {
        return null;
    }
    if ($magic === 'zip') {
        $has = file_zip_has($path, 'word/document.xml');
        if ($has === true) {
            return null;
        }
        return '这个 .' . $ext . ' 是 ZIP 容器，但里面没有 word/document.xml，不像是 Word/WPS 文档；请用 Word/WPS 另存为 .docx。';
    }
    if ($magic === 'pdf') {
        return '这个文件实际是 PDF，只是后缀写成了 .' . $ext . '；请改回 .pdf 再上传。';
    }
    return '这个 .' . $ext . ' 的文件头既不是 OLE 也不是 ZIP/RTF，可能已损坏或根本不是 Word 文档。';
}

/** 某账号已占用的文件库空间（按 files.size 累计，不含转换产物） */
function file_user_usage_bytes(int $userId): int
{
    $stmt = db()->prepare('SELECT COALESCE(SUM(size), 0) FROM files WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/** 配额字节数；0 表示不限制 */
function file_quota_bytes(): int
{
    return file_quota_mb() * 1024 * 1024;
}

/** 给界面看的一句话用量 */
function file_quota_text(int $userId): string
{
    $used = human_size(file_user_usage_bytes($userId));
    $quotaMb = file_quota_mb();
    return $quotaMb > 0 ? $used . ' / ' . $quotaMb . ' MB' : $used . ' / 不限';
}

/** 上传前预检：返回错误文案，null 表示还有空间 */
function file_quota_error(int $userId, int $incomingBytes): ?string
{
    $quotaBytes = file_quota_bytes();
    if ($quotaBytes <= 0) {
        return null;
    }
    $used = file_user_usage_bytes($userId);
    if ($used + $incomingBytes > $quotaBytes) {
        $left = max(0, $quotaBytes - $used);
        return '文件空间不够：已用 ' . human_size($used) . '，这次文件 ' . human_size($incomingBytes)
            . '，配额 ' . file_quota_mb() . 'MB，剩余 ' . human_size($left) . '。可先删旧文件或让管理员调大配额。';
    }
    return null;
}

/**
 * 保存上传文件，入库。
 * 低配版只接受 PDF / .docx / .xlsx / .pptx；旧格式在这里明确拒收，不落盘、不排队。
 * 返回 ['ok'=>true,'row'=>...] 或 ['ok'=>false,'error'=>'...']
 */
function file_store(array $f, int $userId, bool $ensureDoc = true): array
{
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $err = (int)$f['error'];
        $msg = $err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE
            ? '文件超过服务器允许的大小'
            : '上传失败（错误码 ' . $err . '）';
        return ['ok' => false, 'error' => $msg];
    }

    $name = trim((string)($f['name'] ?? ''));
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    $name = mb_substr($name, 0, 150, 'UTF-8');
    if ($name === '') {
        $name = '未命名文件';
    }

    $ext = file_ext($name);
    if (!in_array($ext, FILE_ALLOWED, true)) {
        if (in_array($ext, ['wps'], true)) {
            return ['ok' => false, 'error' => '暂不支持 .wps：请在 WPS 中另存为 .docx 再上传。'];
        }
        if ($ext === 'rtf') {
            return ['ok' => false, 'error' => '暂不支持 .rtf 预览：请另存为 .docx 再上传。'];
        }
        if (in_array($ext, ['docm', 'dotx'], true)) {
            return ['ok' => false, 'error' => '不处理 .' . $ext . '：请另存为 .docx 再上传。'];
        }
        if (in_array($ext, ['pptm', 'csv'], true)) {
            return ['ok' => false, 'error' => '暂不支持 .' . $ext . '：请另存为 .xlsx / .pptx 再上传。'];
        }
        return ['ok' => false, 'error' => '支持 PDF、Word（.docx）、Excel（.xlsx / .xls）、PPT（.pptx / .ppt）以及 Word 97-2003（.doc）只读预览。'];
    }
    if ((int)$f['size'] <= 0) {
        return ['ok' => false, 'error' => '文件是空的'];
    }
    if ((int)$f['size'] > file_max_bytes()) {
        return ['ok' => false, 'error' => '文件不能超过 ' . file_max_mb() . 'MB'];
    }
    $quotaError = file_quota_error($userId, (int)$f['size']);
    if ($quotaError !== null) {
        return ['ok' => false, 'error' => $quotaError];
    }

    $tmp = (string)$f['tmp_name'];
    if (!is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => '不是有效的上传文件'];
    }

    if ($ext === 'pdf' && !file_sniff_pdf($tmp)) {
        return ['ok' => false, 'error' => '这个文件不是有效的 PDF（文件头不是 %PDF-，可能只是改了后缀）'];
    }
    if (in_array($ext, ['docx', 'xlsx', 'pptx'], true)) {
        $reason = file_office_reject_reason($tmp, $ext);
        if ($reason !== null) {
            return ['ok' => false, 'error' => $reason];
        }
    }
    if (in_array($ext, ['doc', 'xls', 'ppt'], true) && file_magic($tmp) !== 'ole') {
        return ['ok' => false, 'error' => '这个文件不是有效的 .' . $ext . ' 老式 Office 二进制（可能只是改了后缀）；请从原程序重新导出。'];
    }

    $sub  = date('Ym');
    $dir  = UPLOAD_DIR . '/docs/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => '无法创建存储目录'];
    }

    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest   = $dir . '/' . $stored;
    if (!move_uploaded_file($tmp, $dest)) {
        return ['ok' => false, 'error' => '写入文件失败'];
    }

    $rel = 'uploads/docs/' . $sub . '/' . $stored;

    // 标准格式直接落库；没有转换任务，ingest_status 永远是 ready。
    try {
        $pdo = db();
        $stmt = $pdo->prepare(
            'INSERT INTO files (user_id, name, ext, size, path, view_path, edit_path, converted_at, convert_engine, ingest_status, convert_error, created_at)
             VALUES (?, ?, ?, ?, ?, NULL, NULL, NULL, NULL, ?, NULL, NOW())'
        );
        $stmt->execute([$userId, $name, $ext, filesize($dest), $rel, 'ready']);
    } catch (Throwable $e) {
        @unlink($dest);
        return ['ok' => false, 'error' => '写入文件库失败'];
    }

    $id = (int)$pdo->lastInsertId();

    // 建立全文索引；失败不影响上传，文件仍可预览/下载。
    try {
        file_text_extract($id, $dest, $ext);
    } catch (Throwable $e) {
        error_log('file text extract failed for ' . $id . ': ' . $e->getMessage());
    }

    // 统一文档对象：文件入库后立刻挂到唯一一篇文档上；失败就回滚这次文件入库。
    if ($ensureDoc) {
        $row = file_get($id, $userId);
        if (!$row || file_document_ensure($row) === null) {
            db()->prepare('DELETE FROM files WHERE id = ?')->execute([$id]);
            @unlink($dest);
            return ['ok' => false, 'error' => '写入统一文档对象失败'];
        }
    }

    return ['ok' => true, 'row' => file_get($id, $userId), 'warning' => null];
}


function file_delete_blobs(array $row): void
{
    $paths = [(string)$row['path'], (string)($row['view_path'] ?? ''), (string)($row['edit_path'] ?? '')];
    foreach (array_unique(array_filter($paths)) as $rel) {
        $abs = file_rel_abs($rel);
        if (is_file($abs)) {
            @unlink($abs);
        }
    }
}

/** 删除文件记录后维护统一文档对象：纯文件占位文档删除；已有正文的文档只解除文件依赖 */
function file_unlink_document(array $row): void
{
    $docId = (int)($row['document_id'] ?? 0);
    if ($docId <= 0) {
        $find = db()->prepare('SELECT id FROM documents WHERE primary_file_id = ? ORDER BY id ASC LIMIT 1');
        $find->execute([(int)($row['id'] ?? 0)]);
        $docId = (int)($find->fetchColumn() ?: 0);
    }
    if ($docId <= 0) {
        return;
    }

    $st = db()->prepare('SELECT id, kind, content, content_json FROM documents WHERE id = ?');
    $st->execute([$docId]);
    $doc = $st->fetch();
    if (!$doc) {
        return;
    }

    $hasBody = trim(strip_tags((string)($doc['content'] ?? ''))) !== ''
        || trim((string)($doc['content_json'] ?? '')) !== '';
    if ((string)$doc['kind'] === 'file' && !$hasBody) {
        db()->prepare('DELETE FROM documents WHERE id = ?')->execute([$docId]);
        return;
    }

    db()->prepare(
        "UPDATE documents
         SET primary_file_id = NULL, source_file_id = NULL,
             kind = CASE WHEN kind = 'file' THEN 'note' ELSE kind END,
             updated_at = NOW()
         WHERE id = ?"
    )->execute([$docId]);
}

/** 删除：先删记录再删文件 */
function file_delete(int $id, int $userId): bool
{
    $row = file_get($id, $userId);
    if (!$row) {
        return false;
    }
    $stmt = db()->prepare('DELETE FROM files WHERE id = ? AND user_id = ?');
    $stmt->execute([$id, $userId]);
    file_unlink_document($row);
    file_delete_blobs($row);
    return true;
}

/** 后台用：不校验归属 */
function file_delete_any(int $id): bool
{
    $row = file_get_any($id);
    if (!$row) {
        return false;
    }
    db()->prepare('DELETE FROM files WHERE id = ?')->execute([$id]);
    file_unlink_document($row);
    file_delete_blobs($row);
    return true;
}

