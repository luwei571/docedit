-- 在线文档编辑器 · 数据库结构（最终版）
-- 空库安装：用迁移账号执行 `mysql ... docedit < schema.sql`；
-- 老库升级：执行 `php tools/migrate.php`。Web 请求只校验 schema_meta 版本，不再建表。
-- 这份文件与 lib/db.php 的 db_install_schema() / db_migrate() 保持一致。
-- 2026-11-25：file_jobs 已下线，schema 不再创建；线上历史表已归档并 DROP。
-- 新增 webhook_jobs / doc_views / doc_suggestions / doc_approval_steps / file_text。

CREATE DATABASE IF NOT EXISTS `docedit`
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE `docedit`;

CREATE TABLE IF NOT EXISTS `users` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username`      VARCHAR(20)  NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_login_at` DATETIME     NULL,
  `role`          VARCHAR(8)   NOT NULL DEFAULT 'user' COMMENT 'user / admin',
  `disabled_at`   DATETIME     NULL COMMENT '非空表示账号被后台停用，立即失效',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 后台站点设置：键值表，不把运行参数写回 config.php
CREATE TABLE IF NOT EXISTS `settings` (
  `skey`       VARCHAR(40) NOT NULL,
  `svalue`     TEXT        NOT NULL,
  `updated_at` DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 后台操作审计：每个后台写操作留一条，不随用户删除级联
CREATE TABLE IF NOT EXISTS `admin_logs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id`    INT UNSIGNED NOT NULL,
  `action`      VARCHAR(40)  NOT NULL,
  `target_type` VARCHAR(20)  NULL,
  `target_id`   INT UNSIGNED NULL,
  `detail`      VARCHAR(255) NULL,
  `ip`          VARCHAR(45)  NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin_time` (`admin_id`, `created_at`),
  KEY `idx_time` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 结构版本：Web 请求只校验这里，不再执行建表/迁移；升级用 tools/migrate.php。
CREATE TABLE IF NOT EXISTS `schema_meta` (
  `skey`       VARCHAR(40) NOT NULL,
  `svalue`     TEXT        NOT NULL,
  `updated_at` DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schema_meta` (`skey`, `svalue`, `updated_at`)
VALUES ('version', '20261125', NOW())
ON DUPLICATE KEY UPDATE `svalue` = VALUES(`svalue`), `updated_at` = NOW();

-- 轻量限流：固定窗口计数，分享密码和公开评论使用
CREATE TABLE IF NOT EXISTS `rate_limits` (
  `rate_key`     CHAR(64)     NOT NULL,
  `window_start` DATETIME     NOT NULL,
  `hits`         INT UNSIGNED NOT NULL DEFAULT 1,
  `updated_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`rate_key`),
  KEY `idx_window` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 文件夹：文档空间的树形分类，只属于创建者，不共享
CREATE TABLE IF NOT EXISTS `folders` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `name`       VARCHAR(60)  NOT NULL,
  `parent_id`  INT UNSIGNED NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_name` (`user_id`, `name`),
  KEY `idx_parent` (`parent_id`),
  CONSTRAINT `fk_folder_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 文件夹成员：轻量团队共享，文档在没有显式 doc_members 时继承文件夹角色
CREATE TABLE IF NOT EXISTS `folder_members` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `folder_id`  INT UNSIGNED NOT NULL,
  `user_id`    INT UNSIGNED NOT NULL,
  `role`       VARCHAR(10)  NOT NULL DEFAULT 'viewer' COMMENT 'viewer / commenter / editor',
  `created_by` INT UNSIGNED NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_folder_user` (`folder_id`, `user_id`),
  KEY `idx_user` (`user_id`, `role`),
  CONSTRAINT `fk_folder_member_folder` FOREIGN KEY (`folder_id`) REFERENCES `folders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_folder_member_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 正文：content_json 是 TipTap（ProseMirror）JSON，为真源；
--      content 是由 JSON 派生的 HTML，给列表摘要 / 只读分享页 / 老数据兼容用。
--      doc_format='json' 时以 content_json 为准，'html' 时是迁移前的老文档。
CREATE TABLE IF NOT EXISTS `documents` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       INT UNSIGNED NOT NULL,
  `folder_id`     INT UNSIGNED NULL COMMENT '所属文件夹，NULL = 未分类',
  `title`         VARCHAR(80)  NOT NULL DEFAULT '未命名文档',
  `tags`          VARCHAR(200) NOT NULL DEFAULT '' COMMENT '逗号分隔标签',
  `cover_tone`    VARCHAR(20)  NOT NULL DEFAULT 'sand' COMMENT '封面色卡：sand / mint / sky / rose / slate / amber',
  `content`       MEDIUMTEXT   NOT NULL,
  `content_json`  MEDIUMTEXT   NULL,
  `doc_format`    VARCHAR(8)   NOT NULL DEFAULT 'html',
  `kind`          VARCHAR(10)  NOT NULL DEFAULT 'note' COMMENT 'note / file / imported：文件占位、从文件导入的可编辑稿',
  `primary_file_id` INT UNSIGNED NULL COMMENT '统一文档对象的主文件资产；纯笔记为 NULL',
  `source_file_id` INT UNSIGNED NULL,   -- 转成可编辑时的来源文件，导出可当模板复用页眉页脚
  `review_status` VARCHAR(12)  NOT NULL DEFAULT 'draft' COMMENT 'draft / in_review / approved / rejected / archived',
  `review_status_at` DATETIME  NULL COMMENT '最近一次审阅状态变更时间',
  `review_status_by` INT UNSIGNED NULL COMMENT '最近一次变更人',
  `review_assignee_id` INT UNSIGNED NULL COMMENT '当前审批人',
  `review_due_at` DATETIME     NULL COMMENT '审批截止时间',
  `pinned_at`     DATETIME     NULL COMMENT '非空表示置顶',
  `deleted_at`    DATETIME     NULL,    -- 非空表示在回收站里，超过保留天数（默认 30 天，后台可改）自动彻底删除
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_updated` (`user_id`, `updated_at`),
  KEY `idx_user_deleted` (`user_id`, `deleted_at`),
  KEY `idx_folder` (`folder_id`),
  KEY `idx_review_assignee` (`review_assignee_id`, `review_status`, `review_due_at`),
  FULLTEXT KEY `ft_doc` (`title`, `content`) WITH PARSER ngram,
  FULLTEXT KEY `ft_doc_title` (`title`) WITH PARSER ngram,
  FULLTEXT KEY `ft_doc_content` (`content`) WITH PARSER ngram,
  CONSTRAINT `fk_documents_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_documents_folder` FOREIGN KEY (`folder_id`) REFERENCES `folders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 搜索用 ngram 全文索引（放在 CREATE TABLE 里，整份 schema.sql 可重复执行；
-- 老库补索引由 lib/db.php 的 db_migrate() 负责：ft_doc 用于 WHERE 过滤，
-- ft_doc_title / ft_doc_content 用于相关度排序加权）

-- 文件库：上传的 PDF / Word 原件，只读预览，不改原文件
CREATE TABLE IF NOT EXISTS `files` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL,
  `name`       VARCHAR(160) NOT NULL COMMENT '原文件名（含扩展名）',
  `ext`        VARCHAR(8)   NOT NULL COMMENT 'pdf / docx / doc / wps / rtf / docm / dotx',
  `size`       INT UNSIGNED NOT NULL COMMENT '原件字节数',
  `path`       VARCHAR(255) NOT NULL COMMENT '原件相对路径（uploads/docs/…）',
  `view_path`  VARCHAR(255) NULL COMMENT '转换后的预览 PDF（相对 uploads）',
  `edit_path`  VARCHAR(255) NULL COMMENT '转换后的可编辑 docx（相对 uploads）',
  `converted_at` DATETIME   NULL COMMENT '归一化完成时间',
  `convert_engine` VARCHAR(20) NULL COMMENT '转换引擎',
  `ingest_status` VARCHAR(12) NOT NULL DEFAULT 'ready' COMMENT 'ready / converting / failed',
  `convert_error` VARCHAR(500) NULL COMMENT '转换失败的具体原因',
  `document_id` INT UNSIGNED NULL COMMENT '统一文档对象 ID；一个文件只属于一篇文档',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_created` (`user_id`, `created_at`),
  KEY `idx_document` (`document_id`),
  CONSTRAINT `fk_files_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 历史 file_jobs 已废弃；新库不再创建。旧库可手工 DROP，不再有代码写入/消费。

-- 低配版 PDF / 交付包队列：mPDF 渲染任务，tools/worker.php 消费
CREATE TABLE IF NOT EXISTS `doc_jobs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_id`      INT UNSIGNED NOT NULL,
  `user_id`     INT UNSIGNED NOT NULL,
  `kind`        VARCHAR(16)  NOT NULL DEFAULT 'pdf',
  `status`      VARCHAR(12)  NOT NULL DEFAULT 'queued' COMMENT 'queued / running / done / failed',
  `attempts`    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `error`       VARCHAR(500) NULL,
  `result_path` VARCHAR(512) NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `started_at`  DATETIME     NULL,
  `finished_at` DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `idx_status_time` (`status`, `created_at`),
  KEY `idx_doc_user` (`doc_id`, `user_id`),
  CONSTRAINT `fk_doc_job_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_doc_job_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 分享：从「文档属性」升级成独立链接表，一篇文档可以有多条链接，
-- 每条链接有自己的有效期、次数上限、访问密码和吊销状态。
CREATE TABLE IF NOT EXISTS `share_links` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_id`         INT UNSIGNED NOT NULL,
  `token`          CHAR(32)     NOT NULL COMMENT '32 位随机 token，出现在 public.php?t=',
  `label`          VARCHAR(40)  NULL COMMENT '用途备注，便于区分发给谁',
  `role`           VARCHAR(10)  NOT NULL DEFAULT 'view' COMMENT 'view / comment',
  `password_hash`  VARCHAR(255) NULL COMMENT '访问密码哈希，NULL 表示无密码',
  `expires_at`     DATETIME     NULL COMMENT '到期时间，NULL 表示永久',
  `max_views`      INT UNSIGNED NULL COMMENT '次数上限，NULL 表示不限',
  `views`          INT UNSIGNED NOT NULL DEFAULT 0,
  `last_viewed_at` DATETIME     NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at`     DATETIME     NULL COMMENT '吊销时间，非空即失效',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_token` (`token`),
  KEY `idx_doc` (`doc_id`),
  CONSTRAINT `fk_share_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 账号找回：用户提交申请，管理员批准后生成一次性令牌；只存令牌哈希。
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      INT UNSIGNED NOT NULL,
  `token_hash`   CHAR(64)     NULL COMMENT '管理员批准后生成，只存 SHA-256',
  `request_ip`   VARCHAR(45)  NULL,
  `requested_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `approved_by`  INT UNSIGNED NULL,
  `issued_at`    DATETIME     NULL,
  `expires_at`   DATETIME     NULL,
  `used_at`      DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_time` (`user_id`, `requested_at`),
  KEY `idx_token` (`token_hash`),
  CONSTRAINT `fk_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 版本历史：保存前留旧状态；同内容去重、5 分钟节流，每篇保留最近 50 个。
CREATE TABLE IF NOT EXISTS `doc_versions` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_id`       INT UNSIGNED NOT NULL,
  `editor_id`    INT UNSIGNED NULL,
  `editor_name`  VARCHAR(20)  NULL,
  `name`         VARCHAR(40)  NULL COMMENT '用户命名的版本，NULL 表示自动快照',
  `title`        VARCHAR(80)  NOT NULL,
  `content`      MEDIUMTEXT   NOT NULL,
  `content_json` MEDIUMTEXT   NULL,
  `doc_format`   VARCHAR(8)   NOT NULL DEFAULT 'html',
  `content_hash` CHAR(64)     NOT NULL,
  `chars`        INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_doc_time` (`doc_id`, `created_at`),
  CONSTRAINT `fk_version_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 审阅状态变更日志：手动设置、评论回退、版本回退都留一条，独立于正文版本
CREATE TABLE IF NOT EXISTS `doc_review_logs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_id`      INT UNSIGNED NOT NULL,
  `from_status` VARCHAR(12)  NULL,
  `to_status`   VARCHAR(12)  NOT NULL,
  `actor_id`    INT UNSIGNED NULL,
  `reason`      VARCHAR(24)  NOT NULL DEFAULT 'manual' COMMENT 'manual / note / new_comment / reopened_comment / new_version / restore_version',
  `detail`      VARCHAR(255) NULL COMMENT '系统说明',
  `note`        TEXT         NULL COMMENT '审批意见（人工填写）',
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_doc_time` (`doc_id`, `created_at`),
  CONSTRAINT `fk_review_log_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_review_log_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 分享访问日志：每次有效打开只读页记一条，后台可按链接 / 文档查。
CREATE TABLE IF NOT EXISTS `share_views` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `link_id`    INT UNSIGNED NOT NULL,
  `doc_id`     INT UNSIGNED NOT NULL,
  `ip`         VARCHAR(45)  NULL,
  `user_agent` VARCHAR(255) NULL,
  `referer`    VARCHAR(255) NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_link_time` (`link_id`, `created_at`),
  KEY `idx_doc_time` (`doc_id`, `created_at`),
  CONSTRAINT `fk_view_link` FOREIGN KEY (`link_id`) REFERENCES `share_links` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_view_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 图片内容索引：上传重编码后按 SHA-256 去重，同一张图复用已有地址。
CREATE TABLE IF NOT EXISTS `media_images` (
  `content_hash` CHAR(64) PRIMARY KEY,
  `url`          VARCHAR(255) NOT NULL,
  `thumb_url`    VARCHAR(255) NOT NULL,
  `width`        INT UNSIGNED NOT NULL DEFAULT 0,
  `height`       INT UNSIGNED NOT NULL DEFAULT 0,
  `bytes`        INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 文档成员：共享这篇文档的站内账号与角色（viewer / commenter / editor）
CREATE TABLE IF NOT EXISTS `doc_members` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_id`     INT UNSIGNED NOT NULL,
  `user_id`    INT UNSIGNED NOT NULL,
  `role`       VARCHAR(10)  NOT NULL DEFAULT 'viewer' COMMENT 'viewer / commenter / editor',
  `created_by` INT UNSIGNED NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_doc_user` (`doc_id`, `user_id`),
  KEY `idx_user` (`user_id`, `role`),
  CONSTRAINT `fk_member_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_member_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 文档附件 / 来源材料：文件挂在文档上，不单独生成文档对象
CREATE TABLE IF NOT EXISTS `doc_attachments` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_id`     INT UNSIGNED NOT NULL,
  `file_id`    INT UNSIGNED NOT NULL,
  `created_by` INT UNSIGNED NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_doc_file` (`doc_id`, `file_id`),
  KEY `idx_doc_time` (`doc_id`, `created_at`),
  KEY `idx_file` (`file_id`),
  CONSTRAINT `fk_attachment_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_attachment_file` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 评论：支持选中文字引文、位置锚点、回复；公开分享的访客 user_id 为 NULL；visibility=public 才出现在公开分享页
CREATE TABLE IF NOT EXISTS `doc_comments` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_id`      INT UNSIGNED NOT NULL,
  `user_id`     INT UNSIGNED NULL COMMENT '登录用户；公开分享的访客为 NULL',
  `guest_name`  VARCHAR(20)  NULL COMMENT '公开分享评论者昵称',
  `parent_id`   BIGINT UNSIGNED NULL,
  `body`        TEXT         NOT NULL,
  `quote`       VARCHAR(200) NULL COMMENT '评论锚定的选中文字',
  `anchor_from` INT UNSIGNED NULL COMMENT 'ProseMirror 选区起点（编辑时位置会漂移）',
  `anchor_to`   INT UNSIGNED NULL,
  `anchor_block` INT UNSIGNED NULL COMMENT '顶层块序号（从 0 开始）',
  `anchor_block_text` VARCHAR(200) NULL COMMENT '创建时该块文本，用于段落回退定位',
  `resolved_at` DATETIME     NULL,
  `visibility`  VARCHAR(10)  NOT NULL DEFAULT 'internal' COMMENT 'internal / public',
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_doc_time` (`doc_id`, `created_at`),
  KEY `idx_doc_resolved` (`doc_id`, `resolved_at`),
  KEY `idx_doc_visibility` (`doc_id`, `visibility`, `created_at`),
  CONSTRAINT `fk_comment_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_comment_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 站内通知：评论、@提及、成员邀请
CREATE TABLE IF NOT EXISTS `notifications` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    INT UNSIGNED NOT NULL COMMENT '接收人',
  `actor_id`   INT UNSIGNED NULL COMMENT '触发人；访客评论为 NULL',
  `type`       VARCHAR(20)  NOT NULL COMMENT 'comment / mention / member',
  `doc_id`     INT UNSIGNED NULL,
  `comment_id` BIGINT UNSIGNED NULL,
  `message`    VARCHAR(255) NOT NULL,
  `read_at`    DATETIME     NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_read` (`user_id`, `read_at`, `created_at`),
  KEY `idx_doc` (`doc_id`),
  CONSTRAINT `fk_notify_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notify_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 模板：user_id 为 NULL 是系统内置，其余是用户「存为模板」
CREATE TABLE IF NOT EXISTS `templates` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      INT UNSIGNED NULL COMMENT 'NULL = 系统内置模板',
  `name`         VARCHAR(80)  NOT NULL,
  `description`  VARCHAR(160) NOT NULL DEFAULT '',
  `category`     VARCHAR(20)  NOT NULL DEFAULT '通用',
  `content`      MEDIUMTEXT   NOT NULL,
  `content_json` MEDIUMTEXT   NULL,
  `doc_format`   VARCHAR(8)   NOT NULL DEFAULT 'html',
  `is_public`    TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_public` (`user_id`, `is_public`),
  KEY `idx_category` (`category`),
  CONSTRAINT `fk_template_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 收藏：首页「收藏」视图
CREATE TABLE IF NOT EXISTS `favorites` (
  `user_id`    INT UNSIGNED NOT NULL,
  `doc_id`     INT UNSIGNED NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `doc_id`),
  KEY `idx_doc` (`doc_id`),
  CONSTRAINT `fk_fav_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_fav_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 最近访问：打开编辑器时 upsert 一行，首页「最近」按 visited_at 排序
CREATE TABLE IF NOT EXISTS `doc_visits` (
  `user_id`    INT UNSIGNED NOT NULL,
  `doc_id`     INT UNSIGNED NOT NULL,
  `visited_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `doc_id`),
  KEY `idx_user_time` (`user_id`, `visited_at`),
  CONSTRAINT `fk_visit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_visit_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 老库升级：lib/db.php 的 db_migrate() 会自动做下面这些，这里是手工执行的等价语句
--
-- 1) 分享搬进链接表（把仍启用的旧 token 迁移成一条 share_link，旧链接继续可用）
-- INSERT INTO share_links (doc_id, token, created_at)
--   SELECT d.id, d.share_token, d.updated_at FROM documents d
--   WHERE d.share_token IS NOT NULL AND d.share_enabled = 1
--     AND NOT EXISTS (SELECT 1 FROM share_links s WHERE s.token = d.share_token);
-- ALTER TABLE documents DROP INDEX uk_share_token;
-- ALTER TABLE documents DROP COLUMN share_enabled, DROP COLUMN share_token;
--
-- 2) 正文改 JSON 真源
-- ALTER TABLE documents ADD COLUMN content_json MEDIUMTEXT NULL AFTER content;
-- ALTER TABLE documents ADD COLUMN doc_format VARCHAR(8) NOT NULL DEFAULT 'html' AFTER content_json;
-- ALTER TABLE documents ADD COLUMN source_file_id INT UNSIGNED NULL AFTER doc_format;
--
-- 3) ngram 全文索引（不存在才建）
-- ALTER TABLE documents ADD FULLTEXT KEY ft_doc (title, content) WITH PARSER ngram;
-- ALTER TABLE documents ADD FULLTEXT KEY ft_doc_title (title) WITH PARSER ngram;
-- ALTER TABLE documents ADD FULLTEXT KEY ft_doc_content (content) WITH PARSER ngram;
--
-- 4) 后台：用户角色 / 停用、设置表、审计表
-- ALTER TABLE users ADD COLUMN role VARCHAR(8) NOT NULL DEFAULT 'user' AFTER last_login_at;
-- ALTER TABLE users ADD COLUMN disabled_at DATETIME NULL AFTER role;
-- 首次升级时如 demo 存在，会 UPDATE users SET role='admin' WHERE username='demo';
-- 空库第一个注册用户由 register.php 直接写成 admin。
--
-- 5) 2026-11-24 第四轮：标签 / 封面 / 置顶 / 审批人 / 附件 / 文件夹成员 / 异步队列
-- ALTER TABLE documents ADD COLUMN tags VARCHAR(200) NOT NULL DEFAULT '' AFTER title;
-- ALTER TABLE documents ADD COLUMN cover_tone VARCHAR(20) NOT NULL DEFAULT 'sand' AFTER tags;
-- ALTER TABLE documents ADD COLUMN review_assignee_id INT UNSIGNED NULL AFTER review_status_by;
-- ALTER TABLE documents ADD COLUMN review_due_at DATETIME NULL AFTER review_assignee_id;
-- ALTER TABLE documents ADD COLUMN pinned_at DATETIME NULL AFTER deleted_at;
-- ALTER TABLE documents ADD KEY idx_review_assignee (review_assignee_id, review_status, review_due_at);
-- ALTER TABLE files ADD KEY idx_document (document_id);
-- 新表 folder_members / doc_attachments / file_jobs 见上面的 CREATE TABLE。
--
-- 6) 2026-11-24 低配线上重构
-- 上传只接受 pdf / docx / xlsx / pptx；file_jobs 保留为历史表，不再写入。
-- 新增 doc_jobs：mPDF 队列，status = queued / running / done / failed。
-- PDF 默认 PDF_ENGINE=browser，不启动服务端渲染；mpdf 模式由 tools/worker.php 消费。
-- ---------------------------------------------------------------------------

-- 2026-11-25 功能扩展新表 ------------------------------------------------------

CREATE TABLE IF NOT EXISTS `webhook_jobs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `channel`     VARCHAR(20)  NOT NULL DEFAULT 'generic',
  `url`         VARCHAR(255) NOT NULL,
  `payload`     MEDIUMTEXT   NOT NULL,
  `signature`   VARCHAR(64)  NULL,
  `status`      VARCHAR(12)  NOT NULL DEFAULT 'queued',
  `attempts`    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `error`       VARCHAR(500) NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `started_at`  DATETIME     NULL,
  `finished_at` DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `idx_status_time` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `doc_views` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_id`     INT UNSIGNED NOT NULL,
  `user_id`    INT UNSIGNED NULL,
  `ip`         VARCHAR(45)  NULL,
  `user_agent` VARCHAR(255) NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_doc_time` (`doc_id`, `created_at`),
  KEY `idx_doc_user_time` (`doc_id`, `user_id`, `created_at`),
  CONSTRAINT `fk_doc_view_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `doc_suggestions` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `source_doc_id` INT UNSIGNED NOT NULL,
  `draft_doc_id`  INT UNSIGNED NOT NULL,
  `user_id`       INT UNSIGNED NOT NULL,
  `status`        VARCHAR(12)  NOT NULL DEFAULT 'open',
  `note`          VARCHAR(500) NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_at`    DATETIME     NULL,
  `decided_by`    INT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_draft` (`draft_doc_id`),
  KEY `idx_source_time` (`source_doc_id`, `created_at`),
  CONSTRAINT `fk_suggest_source` FOREIGN KEY (`source_doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_suggest_draft` FOREIGN KEY (`draft_doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_suggest_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `doc_approval_steps` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `doc_id`      INT UNSIGNED NOT NULL,
  `step_no`     SMALLINT UNSIGNED NOT NULL,
  `assignee_id` INT UNSIGNED NOT NULL,
  `status`      VARCHAR(12)  NOT NULL DEFAULT 'pending',
  `note`        TEXT         NULL,
  `due_at`      DATETIME     NULL,
  `acted_at`    DATETIME     NULL,
  `created_by`  INT UNSIGNED NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_doc_step` (`doc_id`, `step_no`),
  KEY `idx_doc_status` (`doc_id`, `status`),
  CONSTRAINT `fk_approval_doc` FOREIGN KEY (`doc_id`) REFERENCES `documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_approval_user` FOREIGN KEY (`assignee_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `file_text` (
  `file_id`      INT UNSIGNED NOT NULL,
  `text`         MEDIUMTEXT   NOT NULL,
  `status`       VARCHAR(12)  NOT NULL DEFAULT 'ready',
  `error`        VARCHAR(500) NULL,
  `extracted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`file_id`),
  CONSTRAINT `fk_file_text_file` FOREIGN KEY (`file_id`) REFERENCES `files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

