<?php
/**
 * 站点配置 —— 换服务器时只需要改这个文件
 */

define('APP_NAME', '文稿');
define('APP_TAGLINE', '一个够用的在线文档编辑器');

/* 静态资源版本号：改了 css/js 就改这个，避免浏览器拿旧缓存 */
define('ASSET_VERSION', '20261125z24');

/* 数据库：站点只使用独立账号 docedit_app，且只授权 docedit 库；
   生产环境可用环境变量覆盖，避免把密码写进仓库。 */
define('DB_HOST', getenv('DOCEDIT_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DOCEDIT_DB_PORT') ?: '3306');
define('DB_NAME', getenv('DOCEDIT_DB_NAME') ?: 'docedit');
define('DB_USER', getenv('DOCEDIT_DB_USER') ?: 'docedit_app');
/* 数据库密码只从环境变量 DOCEDIT_DB_PASS 读取，不要写进仓库。 */
$dbPass = getenv('DOCEDIT_DB_PASS');
if ($dbPass === false) {
    $dbPass = '';
}
define('DB_PASS', $dbPass);
define('DB_CHARSET', 'utf8mb4');

/* 站点数据目录：上传的文件放在 Web 根目录之外，Web 只能通过 media.php / file_raw.php 读取。
   Windows 继续用本机目录；Linux 生产用 DOCEDIT_DATA_DIR，默认 /var/lib/docedit-data。 */
$dataDir = getenv('DOCEDIT_DATA_DIR');
if ($dataDir === false || $dataDir === '') {
    $dataDir = PHP_OS_FAMILY === 'Windows'
        ? 'C:/docedit-data'
        : '/var/lib/docedit-data';
}
define('DATA_DIR', $dataDir);
define('UPLOAD_DIR', DATA_DIR . '/uploads');

/* 文档标题最大长度 */
define('TITLE_MAX', 80);
/* 单篇文档正文上限（字符），防止一次写入过大 */
define('CONTENT_MAX', 2000000);

/* 协同编辑：Node 监听的地址。
   - Windows 本机：浏览器直连 ws://127.0.0.1:8083；
   - Linux CLI（worker）：用 127.0.0.1 访问 Node 的内部接口；
   - Linux Web 请求：默认走当前站点的 /collab，由 Nginx 反代到 Node，支持 HTTPS 下的 wss。
   生产也可以用 DOCEDIT_COLLAB_WS_URL 显式覆盖，例如 wss://docs.example.com/collab。 */
$collabWs = getenv('DOCEDIT_COLLAB_WS_URL');
if ($collabWs === false || $collabWs === '') {
    $forwardedProto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || $forwardedProto === 'https'
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
    $host = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9._\-:]+$/', $host)) {
        $host = 'localhost';
    }
    if ($https) {
        $collabWs = 'wss://' . $host . '/collab';
    } elseif (PHP_OS_FAMILY === 'Windows') {
        $collabWs = 'ws://127.0.0.1:8083';
    } elseif (PHP_SAPI === 'cli') {
        $collabWs = 'http://127.0.0.1:8083';
    } else {
        $collabWs = 'ws://' . $host . '/collab';
    }
}
define('COLLAB_WS_URL', $collabWs);
/* PHP 自己访问 Node 的内部地址，不经过公网域名和 Nginx，避免回环 TLS/证书问题。 */
$collabInternal = getenv('DOCEDIT_COLLAB_INTERNAL_URL');
define('COLLAB_INTERNAL_URL', $collabInternal !== false && $collabInternal !== '' ? rtrim($collabInternal, '/') : 'http://127.0.0.1:8083');
/* 协同密钥不再硬编码在仓库里：
   - 优先读 DOCEDIT_COLLAB_SECRET；
   - 否则读取 DATA_DIR/collab-secret（首次自动生成 32 字节随机值）；
   - Node 服务读取同一个文件，部署时不需要把密钥写进配置模板。 */
$collabSecret = getenv('DOCEDIT_COLLAB_SECRET');
if ($collabSecret === false || $collabSecret === '') {
    $collabSecret = '';
    $secretFile = rtrim((string)$dataDir, '/\\') . DIRECTORY_SEPARATOR . 'collab-secret';
    if (is_file($secretFile)) {
        $collabSecret = trim((string)@file_get_contents($secretFile));
    }
    if (!preg_match('/^[a-f0-9]{64}$/', $collabSecret)) {
        $collabSecret = bin2hex(random_bytes(32));
        if (!is_dir((string)$dataDir)) {
            @mkdir((string)$dataDir, 0775, true);
        }
        if (@file_put_contents($secretFile, $collabSecret, LOCK_EX) === false) {
            throw new RuntimeException('无法写入协同密钥文件：' . $secretFile);
        }
        @chmod($secretFile, 0600);
    }
}
if (!preg_match('/^[a-f0-9]{64}$/', (string)$collabSecret)) {
    throw new RuntimeException('DOCEDIT_COLLAB_SECRET 必须是 64 位十六进制字符串');
}
define('COLLAB_SECRET', (string)$collabSecret);
define('COLLAB_TOKEN_TTL', 300);

/* 文件库接收标准四种格式，并兼容 .xls / .doc / .ppt 的只读预览（旧格式不做服务端转换）。 */
define('FILE_ALLOWED', ['pdf', 'docx', 'xlsx', 'pptx', 'xls', 'doc', 'ppt']);
define('FILE_ALLOWED_EXT', FILE_ALLOWED);

/* 自动版本保留数量：命名版本永久保留，未命名自动版本只留最近 N 个。 */
define('DOC_VERSION_KEEP', 50);

/* PDF 导出的运行模式：
   browser = 默认低配模式，不启动任何服务端渲染进程，PDF 由用户浏览器打印；
   mpdf    = 纯 PHP 服务端渲染，需要先 composer install，并由 worker 队列生成。 */
$pdfEngine = getenv('DOCEDIT_PDF_ENGINE');
define('PDF_ENGINE', $pdfEngine !== false && $pdfEngine !== ''
    ? strtolower((string)$pdfEngine)
    : 'browser');
/* mPDF 中文字体；服务器安装 Noto Sans CJK 后可改成对应字体名 */
$mpdfFont = getenv('DOCEDIT_MPDF_FONT');
define('PDF_MPDF_FONT', $mpdfFont !== false && $mpdfFont !== '' ? (string)$mpdfFont : 'sun-exta');

date_default_timezone_set('Asia/Shanghai');







