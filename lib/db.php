<?php
/**
 * 数据库连接 + 首次自动建库建表 + 增量迁移
 * 只需要 MySQL 服务在跑，库和表由代码自己创建，省掉手工导入 SQL。
 */

require_once __DIR__ . '/../config.php';

/** 当前代码要求的数据库结构版本；改表后递增，并让部署流程执行 tools/migrate.php。 */
const DOCEDIT_SCHEMA_VERSION = 20261125;

/**
 * 只建立连接，不建表、不迁移。CLI 迁移脚本和 Web 请求共用这一层。
 * Web 请求不应在每次页面加载时执行 DDL。
 */
function db_connect(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $opt = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    // 只使用独立账号 docedit_app 直连 docedit 库；库不存在时给出明确提示，
    // 不再在 Web 运行期持有 root 凭据。
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $opt);
    } catch (PDOException $e) {
        $isMissingDb = strpos($e->getMessage(), 'Unknown database') !== false
            || (int)($e->errorInfo[1] ?? 0) === 1049;
        if ($isMissingDb) {
            throw new PDOException(
                '数据库 ' . DB_NAME . ' 还不存在，请先运行 tools/init-db.ps1 建库并授权。',
                (int)$e->getCode(),
                $e
            );
        }
        throw $e;
    }

    return $pdo;
}

/** Web 请求入口：只做连接和“是否已迁移”的轻量检查，绝不在这里跑 DDL。 */
function db(): PDO
{
    static $checked = false;
    $pdo = db_connect();
    if (!$checked) {
        if (!db_schema_is_current($pdo)) {
            throw new RuntimeException('数据库尚未初始化或需要迁移，请在服务器上运行：php tools/migrate.php');
        }
        $checked = true;
    }
    return $pdo;
}

/** 读取 schema_meta 里的版本；表不存在或读不到时返回 0。 */
function db_schema_is_current(PDO $pdo): bool
{
    try {
        $stmt = $pdo->prepare("SELECT svalue FROM schema_meta WHERE skey = 'version' LIMIT 1");
        $stmt->execute();
        return (int)$stmt->fetchColumn() >= DOCEDIT_SCHEMA_VERSION;
    } catch (Throwable $e) {
        return false;
    }
}

function db_set_schema_version(PDO $pdo): void
{
    $pdo->prepare(
        "INSERT INTO schema_meta (skey, svalue, updated_at) VALUES ('version', ?, NOW())
         ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), updated_at = NOW()"
    )->execute([(string)DOCEDIT_SCHEMA_VERSION]);
}

/**
 * 增量迁移：加表、加列、搬数据、建索引，重复执行安全
 */
function db_migrate(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS schema_meta (
            skey       VARCHAR(40) NOT NULL,
            svalue     TEXT        NOT NULL,
            updated_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (skey)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    if (db_schema_is_current($pdo)) {
        $done = true;
        return;
    }
    $done = true;

    /* ---- 0. 后台：角色、停用、站点设置、操作日志 ---- */
    $userCols = db_columns($pdo, 'users');
    if (!in_array('role', $userCols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN role VARCHAR(10) NOT NULL DEFAULT 'user' AFTER password_hash");
        // 首次升级：把演示账号提成管理员，后台能直接进
        $pdo->exec("UPDATE users SET role = 'admin' WHERE username = 'demo'");
    }
    if (!in_array('disabled_at', $userCols, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN disabled_at DATETIME NULL AFTER role');
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS settings (
            skey       VARCHAR(40) NOT NULL,
            svalue     TEXT        NOT NULL,
            updated_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (skey)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admin_logs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            admin_id    INT UNSIGNED NOT NULL,
            action      VARCHAR(40)  NOT NULL,
            target_type VARCHAR(20)  NULL,
            target_id   INT UNSIGNED NULL,
            detail      VARCHAR(255) NULL,
            ip          VARCHAR(45)  NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_admin_time (admin_id, created_at),
            KEY idx_time (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS rate_limits (
            rate_key     CHAR(64)     NOT NULL,
            window_start DATETIME     NOT NULL,
            hits         INT UNSIGNED NOT NULL DEFAULT 1,
            updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (rate_key),
            KEY idx_window (window_start)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS password_resets (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id      INT UNSIGNED NOT NULL,
            token_hash   CHAR(64)     NULL COMMENT '管理员批准后生成，只存 SHA-256',
            request_ip   VARCHAR(45)  NULL,
            requested_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            approved_by  INT UNSIGNED NULL,
            issued_at    DATETIME     NULL,
            expires_at   DATETIME     NULL,
            used_at      DATETIME     NULL,
            PRIMARY KEY (id),
            KEY idx_user_time (user_id, requested_at),
            KEY idx_token (token_hash),
            CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_versions (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id       INT UNSIGNED NOT NULL,
            editor_id    INT UNSIGNED NULL,
            editor_name  VARCHAR(20)  NULL,
            name         VARCHAR(40)  NULL COMMENT '用户命名的版本，NULL 表示自动快照',
            title        VARCHAR(80)  NOT NULL,
            content      MEDIUMTEXT   NOT NULL,
            content_json MEDIUMTEXT   NULL,
            doc_format   VARCHAR(8)   NOT NULL DEFAULT 'html',
            content_hash CHAR(64)     NOT NULL,
            chars        INT UNSIGNED NOT NULL DEFAULT 0,
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_doc_time (doc_id, created_at),
            CONSTRAINT fk_version_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS share_views (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            link_id    INT UNSIGNED NOT NULL,
            doc_id     INT UNSIGNED NOT NULL,
            ip         VARCHAR(45)  NULL,
            user_agent VARCHAR(255) NULL,
            referer    VARCHAR(255) NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_link_time (link_id, created_at),
            KEY idx_doc_time (doc_id, created_at),
            CONSTRAINT fk_view_link FOREIGN KEY (link_id) REFERENCES share_links (id) ON DELETE CASCADE,
            CONSTRAINT fk_view_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS media_images (
            content_hash CHAR(64) PRIMARY KEY,
            url          VARCHAR(255) NOT NULL,
            thumb_url    VARCHAR(255) NOT NULL,
            width        INT UNSIGNED NOT NULL DEFAULT 0,
            height       INT UNSIGNED NOT NULL DEFAULT 0,
            bytes        INT UNSIGNED NOT NULL DEFAULT 0,
            created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_review_logs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id      INT UNSIGNED NOT NULL,
            from_status VARCHAR(12)  NULL,
            to_status   VARCHAR(12)  NOT NULL,
            actor_id    INT UNSIGNED NULL,
            reason      VARCHAR(24)  NOT NULL DEFAULT 'manual',
            detail      VARCHAR(255) NULL,
            note        TEXT         NULL COMMENT '审批意见（人工填写）',
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_doc_time (doc_id, created_at),
            CONSTRAINT fk_review_log_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE,
            CONSTRAINT fk_review_log_actor FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $reviewLogCols = db_columns($pdo, 'doc_review_logs');
    if (!in_array('note', $reviewLogCols, true)) {
        $pdo->exec("ALTER TABLE doc_review_logs ADD COLUMN note TEXT NULL COMMENT '审批意见（人工填写）' AFTER detail");
    }

    $cols = db_columns($pdo, 'documents');

    /* ---- 1. 分享从「文档属性」升级成 share_links 表 ---- */
    if (in_array('share_token', $cols, true)) {
        // 把旧的单条 token 搬进链接表，保留原链接可用
        $pdo->exec("
            INSERT INTO share_links (doc_id, token, created_at)
            SELECT d.id, d.share_token, d.updated_at
            FROM documents d
            WHERE d.share_token IS NOT NULL
              AND d.share_enabled = 1
              AND NOT EXISTS (SELECT 1 FROM share_links s WHERE s.token = d.share_token)
        ");

        // 旧列不再使用：先删唯一索引再删列
        foreach ($pdo->query('SHOW INDEX FROM documents') as $row) {
            if ($row['Key_name'] === 'uk_share_token') {
                $pdo->exec('ALTER TABLE documents DROP INDEX uk_share_token');
                break;
            }
        }
        if (in_array('share_enabled', $cols, true)) {
            $pdo->exec('ALTER TABLE documents DROP COLUMN share_enabled');
        }
        $pdo->exec('ALTER TABLE documents DROP COLUMN share_token');
    }

    /* ---- 2. 编辑器换 TipTap：正文 JSON 为真源，HTML 作派生 ---- */
    $cols = db_columns($pdo, 'documents');
    if (!in_array('content_json', $cols, true)) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN content_json MEDIUMTEXT NULL AFTER content');
    }
    if (!in_array('doc_format', $cols, true)) {
        $pdo->exec("ALTER TABLE documents ADD COLUMN doc_format VARCHAR(8) NOT NULL DEFAULT 'html' AFTER content_json");
    }
    if (!in_array('kind', $cols, true)) {
        $pdo->exec("ALTER TABLE documents ADD COLUMN kind VARCHAR(10) NOT NULL DEFAULT 'note' COMMENT 'note / file / imported' AFTER doc_format");
    }
    if (!in_array('primary_file_id', $cols, true)) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN primary_file_id INT UNSIGNED NULL COMMENT \'统一文档对象的主文件资产\' AFTER kind');
    }
    if (!in_array('source_file_id', $cols, true)) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN source_file_id INT UNSIGNED NULL AFTER primary_file_id');
    }

    /* ---- 2.2 审阅状态：草稿 / 审阅中 / 已通过 / 已归档 ---- */
    if (!in_array('review_status', $cols, true)) {
        $pdo->exec("ALTER TABLE documents ADD COLUMN review_status VARCHAR(12) NOT NULL DEFAULT 'draft' AFTER source_file_id");
    }
    if (!in_array('review_status_at', $cols, true)) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN review_status_at DATETIME NULL AFTER review_status');
    }
    if (!in_array('review_status_by', $cols, true)) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN review_status_by INT UNSIGNED NULL AFTER review_status_at');
    }

    /* ---- 2.5 回收站：删除改成软删除，deleted_at 为空表示正常文档 ---- */
    if (!in_array('deleted_at', $cols, true)) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN deleted_at DATETIME NULL AFTER source_file_id');
    }
    $hasDeletedIdx = false;
    foreach ($pdo->query('SHOW INDEX FROM documents') as $row) {
        if ($row['Key_name'] === 'idx_user_deleted') {
            $hasDeletedIdx = true;
            break;
        }
    }
    if (!$hasDeletedIdx) {
        $pdo->exec('ALTER TABLE documents ADD KEY idx_user_deleted (user_id, deleted_at)');
    }

    /* ---- 4. 协作 / 空间 / 模板：文件夹、成员、评论、通知、模板、收藏、最近访问 ---- */
    db_social_schema($pdo);

    $cols = db_columns($pdo, 'documents');
    if (!in_array('folder_id', $cols, true)) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN folder_id INT UNSIGNED NULL AFTER user_id');
    }
    $hasFolderIdx = false;
    foreach ($pdo->query('SHOW INDEX FROM documents') as $row) {
        if ($row['Key_name'] === 'idx_folder') {
            $hasFolderIdx = true;
            break;
        }
    }
    if (!$hasFolderIdx) {
        $pdo->exec('ALTER TABLE documents ADD KEY idx_folder (folder_id)');
    }

    $verCols = db_columns($pdo, 'doc_versions');
    if (!in_array('name', $verCols, true)) {
        $pdo->exec('ALTER TABLE doc_versions ADD COLUMN name VARCHAR(40) NULL AFTER editor_name');
    }

    $shareCols = db_columns($pdo, 'share_links');
    if (!in_array('role', $shareCols, true)) {
        $pdo->exec("ALTER TABLE share_links ADD COLUMN role VARCHAR(10) NOT NULL DEFAULT 'view' AFTER label");
    }

    db_set_schema_version($pdo);
}

/**
 * 协作/空间/模板相关表：新库与老库都执行一次，重复执行安全。
 * 内置模板只在同名系统模板不存在时插入，不覆盖用户改过的内容。
 */
function db_social_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS folders (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id    INT UNSIGNED NOT NULL,
            name       VARCHAR(60)  NOT NULL,
            parent_id  INT UNSIGNED NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_user_name (user_id, name),
            KEY idx_parent (parent_id),
            CONSTRAINT fk_folder_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_members (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id     INT UNSIGNED NOT NULL,
            user_id    INT UNSIGNED NOT NULL,
            role       VARCHAR(10)  NOT NULL DEFAULT 'viewer' COMMENT 'viewer / commenter / editor',
            created_by INT UNSIGNED NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_doc_user (doc_id, user_id),
            KEY idx_user (user_id, role),
            CONSTRAINT fk_member_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE,
            CONSTRAINT fk_member_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS folder_members (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            folder_id  INT UNSIGNED NOT NULL,
            user_id    INT UNSIGNED NOT NULL,
            role       VARCHAR(10)  NOT NULL DEFAULT 'viewer' COMMENT 'viewer / commenter / editor',
            created_by INT UNSIGNED NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_folder_user (folder_id, user_id),
            KEY idx_user (user_id, role),
            CONSTRAINT fk_folder_member_folder FOREIGN KEY (folder_id) REFERENCES folders (id) ON DELETE CASCADE,
            CONSTRAINT fk_folder_member_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_attachments (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id     INT UNSIGNED NOT NULL,
            file_id    INT UNSIGNED NOT NULL,
            created_by INT UNSIGNED NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_doc_file (doc_id, file_id),
            KEY idx_doc_time (doc_id, created_at),
            KEY idx_file (file_id),
            CONSTRAINT fk_attachment_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE,
            CONSTRAINT fk_attachment_file FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    /* 低配版 PDF / 交付包队列：不依赖已废弃的 file_jobs，也不要求文件存在。 */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_jobs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id      INT UNSIGNED NOT NULL,
            user_id     INT UNSIGNED NOT NULL,
            kind        VARCHAR(16)  NOT NULL DEFAULT 'pdf',
            status      VARCHAR(12)  NOT NULL DEFAULT 'queued' COMMENT 'queued / running / done / failed',
            attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
            error       VARCHAR(500) NULL,
            result_path VARCHAR(512) NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            started_at  DATETIME     NULL,
            finished_at DATETIME     NULL,
            PRIMARY KEY (id),
            KEY idx_status_time (status, created_at),
            KEY idx_doc_user (doc_id, user_id),
            CONSTRAINT fk_doc_job_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE,
            CONSTRAINT fk_doc_job_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_comments (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id      INT UNSIGNED NOT NULL,
            user_id     INT UNSIGNED NULL COMMENT '登录用户；公开分享的访客为 NULL',
            guest_name  VARCHAR(20)  NULL COMMENT '公开分享评论者昵称',
            parent_id   BIGINT UNSIGNED NULL,
            body        TEXT         NOT NULL,
            quote       VARCHAR(200) NULL COMMENT '评论锚定的选中文字',
            anchor_from INT UNSIGNED NULL COMMENT 'ProseMirror 选区起点（编辑时位置会漂移）',
            anchor_to   INT UNSIGNED NULL,
            anchor_block INT UNSIGNED NULL COMMENT '顶层块序号（从 0 开始）',
            anchor_block_text VARCHAR(200) NULL COMMENT '创建时该块文本，用于段落回退定位',
            resolved_at DATETIME     NULL,
            visibility  VARCHAR(10)  NOT NULL DEFAULT 'internal' COMMENT 'internal / public；公开分享页只显示 public',
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_doc_time (doc_id, created_at),
            KEY idx_doc_resolved (doc_id, resolved_at),
            KEY idx_doc_visibility (doc_id, visibility, created_at),
            CONSTRAINT fk_comment_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE,
            CONSTRAINT fk_comment_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $commentCols = db_columns($pdo, 'doc_comments');
    if (!in_array('anchor_block', $commentCols, true)) {
        $pdo->exec("ALTER TABLE doc_comments ADD COLUMN anchor_block INT UNSIGNED NULL COMMENT '顶层块序号（从 0 开始）' AFTER anchor_to");
    }
    if (!in_array('anchor_block_text', $commentCols, true)) {
        $pdo->exec("ALTER TABLE doc_comments ADD COLUMN anchor_block_text VARCHAR(200) NULL COMMENT '创建时该块文本，用于段落回退定位' AFTER anchor_block");
    }
    if (!in_array('visibility', $commentCols, true)) {
        $pdo->exec("ALTER TABLE doc_comments ADD COLUMN visibility VARCHAR(10) NOT NULL DEFAULT 'internal' COMMENT 'internal / public' AFTER resolved_at");
        $pdo->exec("UPDATE doc_comments SET visibility = 'public' WHERE user_id IS NULL");
    }
    $visibilityIndex = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = 'doc_comments' AND index_name = 'idx_doc_visibility'"
    );
    $visibilityIndex->execute();
    if ((int)$visibilityIndex->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE doc_comments ADD KEY idx_doc_visibility (doc_id, visibility, created_at)');
    }

    /* 文件库：老格式归一化产物。path 始终是原件，view_path 是预览 PDF，edit_path 是可编辑 docx */
    $fileCols = db_columns($pdo, 'files');
    if (!in_array('view_path', $fileCols, true)) {
        $pdo->exec('ALTER TABLE files ADD COLUMN view_path VARCHAR(255) NULL COMMENT \'转换后的预览 PDF（相对 uploads）\' AFTER path');
    }
    if (!in_array('edit_path', $fileCols, true)) {
        $pdo->exec('ALTER TABLE files ADD COLUMN edit_path VARCHAR(255) NULL COMMENT \'转换后的可编辑 docx（相对 uploads）\' AFTER view_path');
    }
    if (!in_array('converted_at', $fileCols, true)) {
        $pdo->exec('ALTER TABLE files ADD COLUMN converted_at DATETIME NULL COMMENT \'归一化完成时间\' AFTER edit_path');
    }
    if (!in_array('convert_engine', $fileCols, true)) {
        $pdo->exec('ALTER TABLE files ADD COLUMN convert_engine VARCHAR(20) NULL COMMENT \'转换引擎\' AFTER converted_at');
    }
    if (!in_array('ingest_status', $fileCols, true)) {
        $pdo->exec("ALTER TABLE files ADD COLUMN ingest_status VARCHAR(12) NOT NULL DEFAULT 'ready' COMMENT 'ready / converting / failed' AFTER convert_engine");
    }
    if (!in_array('convert_error', $fileCols, true)) {
        $pdo->exec('ALTER TABLE files ADD COLUMN convert_error VARCHAR(500) NULL COMMENT \'转换失败的具体原因\' AFTER ingest_status');
        // 老数据：有归一化产物的标记 ready；老格式但没产物且无错误，也先按 ready 显示，避免误报失败。
    }
    if (!in_array('document_id', $fileCols, true)) {
        $pdo->exec('ALTER TABLE files ADD COLUMN document_id INT UNSIGNED NULL COMMENT \'统一文档对象 ID\' AFTER convert_error');
    }
    $fileCols = db_columns($pdo, 'files');
    $docCols = db_columns($pdo, 'documents');

    /* ---- 4.0 小团队工作流字段：标签、置顶、封面色、审批指派与截止 ---- */
    if (!in_array('tags', $docCols, true)) {
        $pdo->exec("ALTER TABLE documents ADD COLUMN tags VARCHAR(200) NOT NULL DEFAULT '' COMMENT '逗号分隔标签' AFTER title");
    }
    if (!in_array('cover_tone', $docCols, true)) {
        $pdo->exec("ALTER TABLE documents ADD COLUMN cover_tone VARCHAR(20) NOT NULL DEFAULT 'sand' COMMENT '封面色卡：sand / blue / green / rose / ink' AFTER tags");
    }
    if (!in_array('pinned_at', $docCols, true)) {
        $pdo->exec("ALTER TABLE documents ADD COLUMN pinned_at DATETIME NULL COMMENT '非空表示置顶' AFTER deleted_at");
    }
    if (!in_array('review_assignee_id', $docCols, true)) {
        $pdo->exec("ALTER TABLE documents ADD COLUMN review_assignee_id INT UNSIGNED NULL COMMENT '当前审批人' AFTER review_status_by");
    }
    if (!in_array('review_due_at', $docCols, true)) {
        $pdo->exec("ALTER TABLE documents ADD COLUMN review_due_at DATETIME NULL COMMENT '审批截止时间' AFTER review_assignee_id");
    }
    if (!db_index_exists($pdo, 'documents', 'idx_review_assignee')) {
        $pdo->exec('ALTER TABLE documents ADD KEY idx_review_assignee (review_assignee_id, review_status, review_due_at)');
    }
    if (!db_index_exists($pdo, 'files', 'idx_document')) {
        $pdo->exec('ALTER TABLE files ADD KEY idx_document (document_id)');
    }
    $docCols = db_columns($pdo, 'documents');
    $fileCols = db_columns($pdo, 'files');

    /* ---- 4.1 统一文档对象：documents 是根对象，files 作为它的主文件资产 ----
       老库里 imported 文档用 source_file_id 指向文件；一个文件只能挂一篇文档，
       已有 imported 文档优先认领，剩下的文件各自生成一篇 kind=file 的占位文档。 */
    if (in_array('primary_file_id', $docCols, true) && in_array('document_id', $fileCols, true)) {
        $pdo->exec("
            UPDATE documents d
            JOIN files f ON f.id = d.source_file_id
            SET d.primary_file_id = d.source_file_id,
                d.kind = 'imported',
                f.document_id = d.id
            WHERE d.source_file_id IS NOT NULL
              AND d.source_file_id > 0
              AND d.primary_file_id IS NULL
              AND f.document_id IS NULL
        ");
        $orphans = $pdo->query('SELECT * FROM files WHERE document_id IS NULL ORDER BY id')->fetchAll();
        foreach ($orphans as $f) {
            $title = (string)$f['name'];
            $title = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $title);
            if ($title === '') {
                $title = '未命名文件';
            }
            $pdo->prepare("
                INSERT INTO documents (user_id, title, content, content_json, doc_format, kind, primary_file_id, source_file_id, review_status)
                VALUES (?, ?, '', NULL, 'html', 'file', ?, ?, 'draft')
            ")->execute([(int)$f['user_id'], mb_substr($title, 0, 80), (int)$f['id'], (int)$f['id']]);
            $newDocId = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE files SET document_id = ? WHERE id = ?')->execute([$newDocId, (int)$f['id']]);
        }
        // 已有文档但文件还没挂上 document_id 的，补挂。
        $pdo->exec("
            UPDATE files f
            JOIN documents d ON d.primary_file_id = f.id
            SET f.document_id = d.id
            WHERE f.document_id IS NULL
        ");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notifications (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id    INT UNSIGNED NOT NULL COMMENT '接收人',
            actor_id   INT UNSIGNED NULL COMMENT '触发人；访客评论为 NULL',
            type       VARCHAR(20)  NOT NULL COMMENT 'comment / mention / member',
            doc_id     INT UNSIGNED NULL,
            comment_id BIGINT UNSIGNED NULL,
            message    VARCHAR(255) NOT NULL,
            read_at    DATETIME     NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_user_read (user_id, read_at, created_at),
            KEY idx_doc (doc_id),
            CONSTRAINT fk_notify_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_notify_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS templates (
            id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id      INT UNSIGNED NULL COMMENT 'NULL = 系统内置模板',
            name         VARCHAR(80)  NOT NULL,
            description  VARCHAR(160) NOT NULL DEFAULT '',
            category     VARCHAR(20)  NOT NULL DEFAULT '通用',
            content      MEDIUMTEXT   NOT NULL,
            content_json MEDIUMTEXT   NULL,
            doc_format   VARCHAR(8)   NOT NULL DEFAULT 'html',
            is_public    TINYINT(1)   NOT NULL DEFAULT 1,
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_user_public (user_id, is_public),
            KEY idx_category (category),
            CONSTRAINT fk_template_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS favorites (
            user_id    INT UNSIGNED NOT NULL,
            doc_id     INT UNSIGNED NOT NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, doc_id),
            KEY idx_doc (doc_id),
            CONSTRAINT fk_fav_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_fav_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_visits (
            user_id    INT UNSIGNED NOT NULL,
            doc_id     INT UNSIGNED NOT NULL,
            visited_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, doc_id),
            KEY idx_user_time (user_id, visited_at),
            CONSTRAINT fk_visit_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_visit_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS webhook_jobs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            channel     VARCHAR(20)  NOT NULL DEFAULT 'generic',
            url         VARCHAR(255) NOT NULL,
            payload     MEDIUMTEXT   NOT NULL,
            signature   VARCHAR(64)  NULL,
            status      VARCHAR(12)  NOT NULL DEFAULT 'queued' COMMENT 'queued / running / done / failed',
            attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
            error       VARCHAR(500) NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            started_at  DATETIME     NULL,
            finished_at DATETIME     NULL,
            PRIMARY KEY (id),
            KEY idx_status_time (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_views (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id     INT UNSIGNED NOT NULL,
            user_id    INT UNSIGNED NULL,
            ip         VARCHAR(45)  NULL,
            user_agent VARCHAR(255) NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_doc_time (doc_id, created_at),
            KEY idx_doc_user_time (doc_id, user_id, created_at),
            CONSTRAINT fk_doc_view_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_suggestions (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_doc_id INT UNSIGNED NOT NULL,
            draft_doc_id  INT UNSIGNED NOT NULL,
            user_id       INT UNSIGNED NOT NULL,
            status        VARCHAR(12)  NOT NULL DEFAULT 'open' COMMENT 'open / accepted / rejected',
            note          VARCHAR(500) NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            decided_at    DATETIME     NULL,
            decided_by    INT UNSIGNED NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uk_draft (draft_doc_id),
            KEY idx_source_time (source_doc_id, created_at),
            CONSTRAINT fk_suggest_source FOREIGN KEY (source_doc_id) REFERENCES documents (id) ON DELETE CASCADE,
            CONSTRAINT fk_suggest_draft FOREIGN KEY (draft_doc_id) REFERENCES documents (id) ON DELETE CASCADE,
            CONSTRAINT fk_suggest_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_approval_steps (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id      INT UNSIGNED NOT NULL,
            step_no     SMALLINT UNSIGNED NOT NULL,
            assignee_id INT UNSIGNED NOT NULL,
            status      VARCHAR(12)  NOT NULL DEFAULT 'pending' COMMENT 'pending / approved / rejected / skipped',
            note        TEXT         NULL,
            due_at      DATETIME     NULL,
            acted_at    DATETIME     NULL,
            created_by  INT UNSIGNED NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uk_doc_step (doc_id, step_no),
            KEY idx_doc_status (doc_id, status),
            CONSTRAINT fk_approval_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE,
            CONSTRAINT fk_approval_user FOREIGN KEY (assignee_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS file_text (
            file_id      INT UNSIGNED NOT NULL,
            text         MEDIUMTEXT   NOT NULL,
            status       VARCHAR(12)  NOT NULL DEFAULT 'ready' COMMENT 'ready / unsupported / failed',
            error        VARCHAR(500) NULL,
            extracted_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (file_id),
            CONSTRAINT fk_file_text_file FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    db_seed_templates($pdo);
}

/** 系统模板种子：已有同名系统模板就跳过 */
function db_seed_templates(PDO $pdo): void
{
    $seed = [
        [
            'name' => '会议纪要',
            'description' => '议题、结论、待办，三分钟开完会',
            'category' => '工作',
            'content' => '<h1>会议纪要</h1><p><strong>时间：</strong>2026-11-22 · <strong>地点：</strong>线上</p><p><strong>参会人：</strong>@张三 @李四</p><h2>议题</h2><ul><li>议题一：</li><li>议题二：</li></ul><h2>结论</h2><p></p><h2>待办</h2><table><tr><th>事项</th><th>负责人</th><th>截止时间</th></tr><tr><td></td><td></td><td></td></tr></table>',
        ],
        [
            'name' => '周报',
            'description' => '本周进展、风险、下周计划',
            'category' => '工作',
            'content' => '<h1>周报</h1><h2>本周进展</h2><ul><li></li></ul><h2>风险与阻塞</h2><ul><li></li></ul><h2>下周计划</h2><ul><li></li></ul>',
        ],
        [
            'name' => '项目计划',
            'description' => '目标、范围、里程碑、分工',
            'category' => '项目',
            'content' => '<h1>项目计划</h1><h2>项目目标</h2><p></p><h2>范围</h2><p><strong>包含：</strong></p><p><strong>不包含：</strong></p><h2>里程碑</h2><table><tr><th>阶段</th><th>交付物</th><th>时间</th><th>负责人</th></tr><tr><td>启动</td><td></td><td></td><td></td></tr><tr><td>开发</td><td></td><td></td><td></td></tr><tr><td>验收</td><td></td><td></td><td></td></tr></table><h2>分工</h2><p></p>',
        ],
        [
            'name' => '读书笔记',
            'description' => '摘录、观点、行动清单',
            'category' => '学习',
            'content' => '<h1>读书笔记</h1><p><strong>书名：</strong></p><p><strong>作者：</strong></p><h2>核心观点</h2><ul><li></li></ul><h2>摘录</h2><blockquote></blockquote><h2>我的思考</h2><p></p><h2>行动清单</h2><ul><li></li></ul>',
        ],
    ];
    foreach ($seed as $tpl) {
        $stmt = $pdo->prepare('SELECT id FROM templates WHERE user_id IS NULL AND name = ? LIMIT 1');
        $stmt->execute([$tpl['name']]);
        if ($stmt->fetch()) {
            continue;
        }
        $pdo->prepare(
            'INSERT INTO templates (user_id, name, description, category, content, doc_format, is_public, created_at, updated_at)
             VALUES (NULL, ?, ?, ?, ?, "html", 1, NOW(), NOW())'
        )->execute([$tpl['name'], $tpl['description'], $tpl['category'], $tpl['content']]);
    }
}

/**
 * 建表：新库直接就有最终结构
 */
function db_install_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS schema_meta (
            skey       VARCHAR(40) NOT NULL,
            svalue     TEXT        NOT NULL,
            updated_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (skey)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
            username      VARCHAR(20)  NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            role          VARCHAR(10)  NOT NULL DEFAULT 'user' COMMENT 'user / admin',
            disabled_at   DATETIME     NULL COMMENT '非空表示账号被后台停用',
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_login_at DATETIME     NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uk_username (username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS folders (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id    INT UNSIGNED NOT NULL,
            name       VARCHAR(60)  NOT NULL,
            parent_id  INT UNSIGNED NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_user_name (user_id, name),
            KEY idx_parent (parent_id),
            CONSTRAINT fk_folder_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS documents (
            id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id      INT UNSIGNED NOT NULL,
            folder_id    INT UNSIGNED NULL COMMENT '所属文件夹，NULL = 未分类',
            title        VARCHAR(80)  NOT NULL DEFAULT '未命名文档',
            tags         VARCHAR(200) NOT NULL DEFAULT '' COMMENT '逗号分隔标签',
            cover_tone   VARCHAR(20)  NOT NULL DEFAULT 'sand' COMMENT '封面色卡',
            content      MEDIUMTEXT    NOT NULL,
            content_json MEDIUMTEXT    NULL,
            doc_format   VARCHAR(8)   NOT NULL DEFAULT 'html',
            kind         VARCHAR(10)  NOT NULL DEFAULT 'note' COMMENT 'note / file / imported',
            primary_file_id INT UNSIGNED NULL COMMENT '统一文档对象的主文件资产',
            source_file_id INT UNSIGNED NULL COMMENT '转成可编辑时的来源文件，导出可当模板复用页眉页脚',
            review_status VARCHAR(12) NOT NULL DEFAULT 'draft' COMMENT 'draft / in_review / approved / rejected / archived',
            review_status_at DATETIME NULL COMMENT '最近一次审阅状态变更时间',
            review_status_by INT UNSIGNED NULL COMMENT '最近一次变更人',
            review_assignee_id INT UNSIGNED NULL COMMENT '当前审批人',
            review_due_at DATETIME NULL COMMENT '审批截止时间',
            pinned_at    DATETIME     NULL COMMENT '非空表示置顶',
            deleted_at   DATETIME     NULL COMMENT '非空表示在回收站里，30 天后自动彻底删除',
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_user_updated (user_id, updated_at),
            KEY idx_user_deleted (user_id, deleted_at),
            KEY idx_folder (folder_id),
            KEY idx_review_assignee (review_assignee_id, review_status, review_due_at),
            CONSTRAINT fk_documents_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_documents_folder FOREIGN KEY (folder_id) REFERENCES folders (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    /* 文件库：上传的 PDF / Word 原件，只读预览，不改原文件 */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS files (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id    INT UNSIGNED NOT NULL,
            name       VARCHAR(160) NOT NULL COMMENT '原文件名（含扩展名）',
            ext        VARCHAR(8)   NOT NULL COMMENT 'pdf / docx / doc / wps / rtf / docm / dotx',
            size       INT UNSIGNED NOT NULL COMMENT '原件字节数',
            path       VARCHAR(255) NOT NULL COMMENT '原件相对路径（uploads/docs/…）',
            view_path  VARCHAR(255) NULL COMMENT '转换后的预览 PDF（相对 uploads）',
            edit_path  VARCHAR(255) NULL COMMENT '转换后的可编辑 docx（相对 uploads）',
            converted_at DATETIME   NULL COMMENT '归一化完成时间',
            convert_engine VARCHAR(20) NULL COMMENT '转换引擎',
            ingest_status VARCHAR(12) NOT NULL DEFAULT 'ready' COMMENT 'ready / converting / failed',
            convert_error VARCHAR(500) NULL COMMENT '转换失败的具体原因',
            document_id INT UNSIGNED NULL COMMENT '统一文档对象 ID',
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_user_created (user_id, created_at),
            KEY idx_document (document_id),
            CONSTRAINT fk_files_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS share_links (
            id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id        INT UNSIGNED NOT NULL,
            token         CHAR(32)     NOT NULL,
            label         VARCHAR(40)  NULL,
            role          VARCHAR(10)  NOT NULL DEFAULT 'view' COMMENT 'view / comment',
            password_hash VARCHAR(255) NULL,
            expires_at    DATETIME     NULL,
            max_views     INT UNSIGNED NULL,
            views         INT UNSIGNED NOT NULL DEFAULT 0,
            last_viewed_at DATETIME    NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            revoked_at    DATETIME     NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uk_token (token),
            KEY idx_doc (doc_id),
            CONSTRAINT fk_share_doc FOREIGN KEY ( doc_id ) REFERENCES documents (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS password_resets (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id      INT UNSIGNED NOT NULL,
            token_hash   CHAR(64)     NULL,
            request_ip   VARCHAR(45)  NULL,
            requested_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            approved_by  INT UNSIGNED NULL,
            issued_at    DATETIME     NULL,
            expires_at   DATETIME     NULL,
            used_at      DATETIME     NULL,
            PRIMARY KEY (id),
            KEY idx_user_time (user_id, requested_at),
            KEY idx_token (token_hash),
            CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS doc_versions (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            doc_id       INT UNSIGNED NOT NULL,
            editor_id    INT UNSIGNED NULL,
            editor_name  VARCHAR(20)  NULL,
            name         VARCHAR(40)  NULL COMMENT '用户命名的版本，NULL 表示自动快照',
            title        VARCHAR(80)  NOT NULL,
            content      MEDIUMTEXT   NOT NULL,
            content_json MEDIUMTEXT   NULL,
            doc_format   VARCHAR(8)   NOT NULL DEFAULT 'html',
            content_hash CHAR(64)     NOT NULL,
            chars        INT UNSIGNED NOT NULL DEFAULT 0,
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_doc_time (doc_id, created_at),
            CONSTRAINT fk_version_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS share_views (
            id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            link_id    INT UNSIGNED NOT NULL,
            doc_id     INT UNSIGNED NOT NULL,
            ip         VARCHAR(45)  NULL,
            user_agent VARCHAR(255) NULL,
            referer    VARCHAR(255) NULL,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_link_time (link_id, created_at),
            KEY idx_doc_time (doc_id, created_at),
            CONSTRAINT fk_view_link FOREIGN KEY (link_id) REFERENCES share_links (id) ON DELETE CASCADE,
            CONSTRAINT fk_view_doc FOREIGN KEY (doc_id) REFERENCES documents (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS media_images (
            content_hash CHAR(64) PRIMARY KEY,
            url          VARCHAR(255) NOT NULL,
            thumb_url    VARCHAR(255) NOT NULL,
            width        INT UNSIGNED NOT NULL DEFAULT 0,
            height       INT UNSIGNED NOT NULL DEFAULT 0,
            bytes        INT UNSIGNED NOT NULL DEFAULT 0,
            created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    db_social_schema($pdo);
}

function db_columns(PDO $pdo, string $table): array
{
    $out = [];
    foreach ($pdo->query('SHOW COLUMNS FROM `' . $table . '`') as $row) {
        $out[] = $row['Field'];
    }
    return $out;
}

/** 表上是否已有指定索引 */
function db_index_exists(PDO $pdo, string $table, string $index): bool
{
    foreach ($pdo->query('SHOW INDEX FROM `' . $table . '`') as $row) {
        if ($row['Key_name'] === $index) {
            return true;
        }
    }
    return false;
}

/** ngram 全文索引：不存在才建，已存在就跳过 */
function db_ensure_fulltext(PDO $pdo, string $table, string $indexName, array $columns): void
{
    foreach ($pdo->query('SHOW INDEX FROM `' . $table . '`') as $row) {
        if ($row['Key_name'] === $indexName) {
            return;
        }
    }
    $pdo->exec(
        'ALTER TABLE `' . $table . '` ADD FULLTEXT KEY `' . $indexName . '` (`' .
        implode('`, `', $columns) . '`) WITH PARSER ngram'
    );
}
