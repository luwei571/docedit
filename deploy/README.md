# 低配线上部署（2C4G / Rocky Linux 9 或 CentOS Stream 9）

目标：Nginx + PHP-FPM + MySQL + Node 协同 + mPDF / PHPMailer / smalot-pdfparser 依赖，**不安装 LibreOffice、不安装 Chromium**。

## 组件与职责

| 组件 | 作用 | 低配版说明 |
| --- | --- | --- |
| Nginx | 静态文件、PHP 反向代理、WebSocket 反向代理 | 不解析 Office 文件 |
| PHP-FPM | 页面、上传、权限、数据库、DOCX/Markdown 导出 | 默认 PDF 只跳 `print.php`，不渲染 |
| MySQL 8 | 文档、版本、评论、队列 | `doc_jobs` 保存 mPDF / 交付包任务，`webhook_jobs` 保存 Webhook / 邮件任务 |
| Node | Yjs 协同 WebSocket | 可选；不装也不影响编辑与 PDF 打印 |
| 队列 worker | `tools/worker.php` 消费 `webhook_jobs` + `doc_jobs` | mPDF、交付包、外部通知与邮件都需要它 |
| 浏览器 | 编辑器、文件查看器、打印 / 另存为 PDF | 默认 PDF 由用户浏览器生成 |

## 1. 系统依赖

Rocky Linux 9 / CentOS Stream 9：

```bash
dnf install -y nginx php-fpm php-cli php-mysqlnd php-mbstring php-gd php-zip \
  php-xml php-opcache php-process php-json composer nodejs npm mysql-server
systemctl enable --now nginx php-fpm mysqld
```

PHP 需要：`pdo_mysql`、`mbstring`、`gd`、`zip`、`fileinfo`、`openssl`。mPDF 的 `Sun-ExtA` 中文字体、PHPMailer 与 smalot/pdfparser 都随 composer 包装好，不需要额外安装中文字体或 SMTP 扩展。

## 2. 目录与权限

```bash
mkdir -p /var/www/docedit /var/lib/docedit-data/{uploads,tmp/pdf,tmp/mpdf,logs}
chown -R nginx:nginx /var/www/docedit /var/lib/docedit-data
chmod -R 750 /var/lib/docedit-data
# 站点目录只读给 Web，缓存目录按需写
```

把代码放到 `/var/www/docedit`，然后安装 PHP 依赖：

```bash
cd /var/www/docedit
composer install --no-dev --optimize-autoloader
```

`vendor/` 必须随代码一起部署；没有 mPDF 时 `PDF_ENGINE=mpdf` 会明确报错，不会悄悄生成空白 PDF；没有 PHPMailer 时邮件任务会失败，没有 smalot/pdfparser 时 PDF 文字索引只能依赖 `pdftotext` 或标记 `unsupported`。

## 3. 数据库

```bash
mysql -uroot -p
```

```sql
CREATE DATABASE docedit CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 应用账号只有增删改查，不能执行 CREATE/ALTER/DROP。
CREATE USER 'docedit_app'@'127.0.0.1' IDENTIFIED BY '换成一个强密码';
GRANT SELECT, INSERT, UPDATE, DELETE ON docedit.* TO 'docedit_app'@'127.0.0.1';

-- 迁移账号只在部署/升级时使用，平时可以把密码收起来。
CREATE USER 'docedit_migrate'@'127.0.0.1' IDENTIFIED BY '换成另一个强密码';
GRANT ALL PRIVILEGES ON docedit.* TO 'docedit_migrate'@'127.0.0.1';
FLUSH PRIVILEGES;
```

导入结构与升级（用迁移账号）：

```bash
mysql -udocedit_migrate -p docedit < /var/www/docedit/schema.sql

# 后续升级只跑迁移脚本，不要依赖首次访问自动建表
DOCEDIT_DB_USER=docedit_migrate \
DOCEDIT_DB_PASS='迁移账号密码' \
php /var/www/docedit/tools/migrate.php
```

首次管理员也用 CLI 创建，不要在公网注册页抢“第一个用户”：

```bash
php /var/www/docedit/tools/create-admin.php admin '一个至少 8 位的强密码'
```

`schema_meta` 记录结构版本（当前 `20261125`）；应用启动时只校验版本，不再在 Web 请求里执行 DDL。`schema.sql` 也包含完整结构，可用于空库安装。

每天低峰跑一次轻量清理（限流窗口、180 天前分享访问日志、90 天前已读通知、任务、阅读回执、回收站、自动版本、24 小时临时文件）：

```bash
php /var/www/docedit/tools/cleanup.php
# 先看将删除多少行：
php /var/www/docedit/tools/cleanup.php --dry-run
```

## 4. PHP-FPM

把 `deploy/php-fpm-docedit.conf` 放到 `/etc/php-fpm.d/docedit.conf`，至少修改：

- `user/group`：通常是 `nginx`
- `env[DOCEDIT_DB_PASS]`：改成真实密码
- `env[DOCEDIT_DATA_DIR]`：默认 `/var/lib/docedit-data`

```bash
systemctl restart php-fpm
```

默认应用单文件上限是 24MB，PHP 侧要留 multipart 余量：

```ini
upload_max_filesize = 24M
post_max_size = 30M
```

如果后台把单文件上限调大，必须同步改这两个值。Nginx 的 `client_max_body_size` 也要一起改。本机开发环境已按 32M / 40M 调整。

## 5. Nginx

复制 `deploy/nginx-docedit.conf` 到 `/etc/nginx/conf.d/docedit.conf`，修改：

- `server_name`
- `root`
- TLS 证书路径（生产建议用 Let’s Encrypt，不要长期用 HTTP）
- `/collab/` 反代到 Node 8083

配置里已经包含两条容易漏掉的生产规则：

- `/uploads/...` 不落到磁盘根目录，而是 rewrite 到 `media.php?p=uploads/...`，由 PHP 校验哈希文件名后从 `/var/lib/docedit-data` 流式读取；
- `lib/`、`tools/`、`vendor/`、`composer.*`、`storage/`、`logs/` 和 `.sql/.md/.json/.lock` 等文件禁止浏览器直接访问。

协同相关另有两处不要漏：

- 协同密钥不再写死在 `config.php`：PHP 与 Node 都按 `DOCEDIT_COLLAB_SECRET` → `$DOCEDIT_DATA_DIR/collab-secret` 的顺序读取；文件不存在时 PHP 会自动生成 64 位 hex（权限 0600）。部署时确保 `/var/lib/docedit-data` 对 `nginx` 可读写，并把 `docedit-collab.service` 的 `DOCEDIT_DATA_DIR` 指到同一目录；
- PHP 默认按当前请求的 `Host` 生成 `ws://` 或 `wss://<host>/collab`，HTTPS 下必须让 FastCGI 收到 `HTTPS=on`（本配置已加）；
- `docedit-collab.service` 把 `COLLAB_GATE_URL` 指到 `http://127.0.0.1:8099/collab_gate.php`。配置里有一个只监听回环的 8099 server，专门给 Node 查审阅闸门，不经过公网域名和证书，也不会被 80→443 重定向。

8099 不要加入安全组，也不要对外监听；如果改端口，`nginx-docedit.conf` 和 `docedit-collab.service` 必须同步修改。

```bash
nginx -t && systemctl reload nginx
```

如果暂时不启用协同，注释掉 `/collab/` 即可；编辑器仍可单机保存，只是不实时同步。

## 6. PDF 两种模式

### 默认：浏览器打印（推荐 2C4G 首选）

```ini
env[DOCEDIT_PDF_ENGINE] = browser
```

- 编辑器按钮「打印 / PDF」打开 `print.php`
- 用户在浏览器打印对话框里选择「另存为 PDF」
- 服务端不启动任何渲染进程；`pdf_export.php` 只会 302 到 `print.php`
- 「交付包」里会附 `*-打印页.html`，不附服务端 PDF

### 可选：mPDF 服务端队列

```ini
env[DOCEDIT_PDF_ENGINE] = mpdf
```

并启动 worker：

```bash
cp deploy/docedit-worker.service /etc/systemd/system/
cp deploy/docedit-worker.env.example /etc/docedit-worker.env
chmod 600 /etc/docedit-worker.env
# 编辑 /etc/docedit-worker.env 填数据库密码
systemctl daemon-reload
systemctl enable --now docedit-worker
```

- `pdf_export.php` 把任务写入 `doc_jobs`
- `pdf_job.php` 轮询任务状态
- `pdf_download.php` 下载后清理临时 PDF
- worker 同时消费 `webhook_jobs`：飞书 / 企微 / 通用 Webhook / SMTP 邮件都在这里异步发送
- worker 单进程，`MemoryMax=512M`，适合 2C4G
- 建议同时设置 `DOCEDIT_PDF_ENGINE=mpdf` 给 PHP-FPM 和 worker，两边必须一致

外部通知和邮件不依赖 `PDF_ENGINE=mpdf`，但都必须让 `docedit-worker` 保持运行，否则任务会一直排队。

mPDF 是纯 PHP，不需要 Chromium；中文由 mPDF 自带的 `Sun-ExtA` 字体渲染，已实测中文正常。

### 外部通知与邮件

后台「站点设置」里可以同时配置：

- 飞书 / 企微 / 通用 HTTPS Webhook：只允许公网 HTTPS，入 `webhook_jobs` 队列，worker POST；
- 邮件通知：填收件人、SMTP 服务器、端口、TLS / SSL / 不加密、用户名、密码、发件人。

邮件正文只进 `webhook_jobs`，SMTP 密码存 `settings` 表，因此：

- 生产数据库账号不要给无关人员；
- 防火墙只需放行到 SMTP 服务器的出站端口（587 / 465 / 25）；
- worker 必须常驻，邮件才会实际发出；
- 当前只发信，不处理退信、退订和收件人白名单。

## 7. 上传格式策略

**标准格式**：`.pdf`、`.docx`、`.xlsx`、`.pptx`，原件保存，在线查看 / 打印 / 下载。

**旧格式只读文本预览**：`.xls`、`.doc`、`.ppt`。上传时校验 OLE 文件头；`.xls` 复用前端 SheetJS，`.doc/.ppt` 由纯 PHP 解析出纯文本，不做版式转换。

**明确拒收**：

| 后缀 | 页面提示 |
| --- | --- |
| `.wps` | 请在 WPS 中「另存为 .docx」再上传 |
| `.rtf` | 请另存为 .docx 再上传 |
| `.docm` / `.dotx` | 请另存为 .docx 再上传 |

拒收发生在落盘之前，不会产生残留文件、不会写队列、不会触发 worker。文件全文索引覆盖 docx/xlsx/pptx/xls/.doc/.ppt；PDF 需服务器安装 `pdftotext` 才会抽正文，未安装时只按文件名搜索，不影响下载。

## 8. 低配容量参考

- PHP-FPM `pm.max_children=8`；实际并发先按 4–6 观察
- 队列 worker 1 个，单任务内存上限 512MB（Webhook / 邮件 / mPDF / 交付包共用）
- 上传单文件 24MB，累计配额后台可调
- MySQL `innodb_buffer_pool_size` 建议 512M–1G（4G 内存机器）
- 不建议在 2C4G 上同时跑 Chromium、LibreOffice、OnlyOffice 或 Collabora

## 9. 验收命令

```bash
curl -I https://docs.example.com/login.php
curl -I https://docs.example.com/print.php?id=1
php -l /var/www/docedit/lib/pdf.php
php /var/www/docedit/tools/worker.php --once
tail -f /var/lib/docedit-data/tmp/worker.log
```

浏览器打印不需要 worker；mPDF / 交付包 / Webhook / 邮件都需要检查 worker 日志。
