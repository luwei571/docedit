<?php
/**
 * 数据库初始化 / 增量迁移（只允许 CLI 执行）。
 *
 * 部署流程：
 *   1. 用有 DDL 权限的迁移账号执行 php tools/migrate.php
 *   2. Web 应用账号只保留 SELECT/INSERT/UPDATE/DELETE
 *
 * 迁移是幂等的；schema_meta.version 达到当前版本后会直接跳过。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';

try {
    $pdo = db_connect();

    if (db_schema_is_current($pdo)) {
        echo '数据库结构已是最新版本 (' . DOCEDIT_SCHEMA_VERSION . ")，无需迁移。\n";
        exit(0);
    }

    echo "开始初始化/迁移数据库 " . DB_NAME . " ...\n";
    db_install_schema($pdo);
    db_migrate($pdo);

    echo '完成，数据库结构版本：' . DOCEDIT_SCHEMA_VERSION . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '迁移失败：' . $e->getMessage() . "\n");
    exit(1);
}
