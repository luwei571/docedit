# 文稿 · 在线文档编辑器（docedit）

一套可以自托管的小团队在线文档平台：**PHP + MySQL** 负责账号、文档、权限、版本与导出，**Node + Yjs** 负责实时协同，**Nginx + PHP-FPM** 负责生产部署。

按 **2C4G 低配服务器**设计：不安装 LibreOffice、不安装 Chromium，PDF 默认由浏览器打印，服务端 mPDF 作为可选的队列能力。

## 功能

- **账号**：注册、登录、退出、改密、管理员审批找回密码、登录限流。
- **导航**：登录后的前台页面共用一套顶栏（`lib/layout.php`）：文档、工作台、模板、文件、回收站，管理员多一项“后台”；右侧固定通知铃、账号入口与退出。移动端导航不隐藏，改为第二行横向滚动。
- **文档**：新建、编辑、自动保存、软删除/回收站、版本历史、命名版本、左右对比、恢复；自动版本每篇保留最近 50 个，命名版本永久保留；支持批量移动 / 加标签 / 移入回收站。
- **协作**：评论 + @ + 通知、段落引用、公开评论隔离、文档成员四档角色、文件夹权限继承、单审批人 + 顺序审批链（最多 20 级、逐级通知、催办）、建议稿（协作者另存草稿，所有者接受后整体写回并留版本）。
- **组织**：文件夹、收藏、最近、模板中心、共享模板、标签、置顶、封面。
- **分享**：多条链接、只读/可评论、密码、到期、次数、二维码、访问日志、只读水印；正文图片改为短时签名 URL，未登录直接访问上传路径返回 403。
- **文件**：PDF / DOCX / XLSX / PPTX / XLS / DOC / PPT 上传、在线查看、打印、下载、附件、转成可编辑；docx/xlsx/pptx/xls/.doc/.ppt 建立全文索引，文件名与正文都可搜索。
- **导出**：DOCX、Markdown、PDF（浏览器打印或 mPDF 队列）、交付包 ZIP。
- **运营**：站内通知 + 飞书 / 企微 / 通用 Webhook + SMTP 邮件，全部异步队列；阅读回执与公开分享访问分析；后台系统状态页（环境、目录、队列、worker 日志、备份）。
- **后台**：用户、文档、回收站、文件、分享、媒体、设置、系统状态、日志。
- **协同**：Yjs + WebSocket 房间、读写令牌、数据库哈希握手、断线重连。
- **清理**：`tools/cleanup.php` 统一处理限流窗口、分享日志、通知、任务、阅读回执、回收站、自动版本与 24 小时临时文件。

## 文件格式支持

| 类型 | 行为 |
| --- | --- |
| 标准 `.pdf` | 原件保存，PDF.js 预览、打印 |
| 标准 `.docx` | 原件保存，mammoth 阅读版 + docx-preview 原版版式预览；可「转成可编辑」、导出 DOCX |
| 标准 `.xlsx` / `.pptx` | 原件保存，前端 SheetJS / JSZip 预览和打印 |
| `.xls` | 上传时校验 OLE 文件头，前端复用 SheetJS 表格查看器；服务端用内置 BIFF8 SST 抽取文字供搜索 |
| `.doc` / `.ppt` | 上传时校验 OLE 文件头；纯 PHP 解析 WordDocument / PowerPoint Document，提供只读纯文本预览与搜索，不做版式转换 |
| `.wps` / `.rtf` / `.docm` / `.dotx` | **上传时明确拒收**，提示另存为 `.docx` |
| 编辑器 PDF | 默认打开 `print.php`，浏览器「打印 / 另存为 PDF」；不启动服务端渲染 |
| 可选服务端 PDF | `PDF_ENGINE=mpdf` 时写 `doc_jobs`，由 `tools/worker.php` 用纯 PHP mPDF 生成 |
| 交付包 | 浏览器模式附自包含打印页 + DOCX + Markdown，请求内同步打包；mPDF 模式附 PDF，由 worker 异步生成 |

旧格式 `.doc/.ppt` 不做版式转换，只抽正文文字；`.xls` 的版式/公式由浏览器 SheetJS 负责。`.wps/.rtf/.docm/.dotx` 在落盘前拒收，避免宏与转换器攻击面。

## PDF 引擎

`config.php` 的 `PDF_ENGINE` 支持两个值，也可以用环境变量 `DOCEDIT_PDF_ENGINE` 覆盖：

### `browser`（默认，推荐 2C4G）

- `pdf_export.php?id=` 返回 `302` 到 `print.php?id=`
- `lib/pdf.php` 只生成打印 HTML，不做服务端排版
- 不依赖 Chrome、Edge、LibreOffice、mPDF
- 用户浏览器打印对话框里选「另存为 PDF」

### `mpdf`（可选，纯 PHP）

- 需要先 `composer install`，依赖已写入 `composer.json`（mPDF、PHPMailer、smalot/pdfparser）
- `pdf_export.php` 把任务写入 `doc_jobs`，跳 `pdf_job.php` 轮询
- `tools/worker.php` 从队列取任务：先发 Webhook / SMTP 邮件，再用 mPDF 生成 PDF、打包交付
- `pdf_download.php` 下载后删除临时文件
- mPDF 使用自带 `Sun-ExtA` 中文字体
- worker 由 `deploy/docedit-worker.service` 常驻，单进程，`MemoryMax=512M`；Webhook / 邮件 / mPDF / 交付包共用这一条队列

两种 PDF 模式都不依赖 Chromium 和 LibreOffice；mPDF、交付包、Webhook 与邮件队列才需要 worker 常驻。

## 技术栈

| 层 | 选型 |
| --- | --- |
| Web | PHP 8.1+（`pdo_mysql`、`mysqli`、`mbstring`、`gd`、`zip`、`fileinfo`、`openssl`） |
| 数据库 | MySQL 5.7+ / 8.0，utf8mb4 |
| 协同 | Node.js 16+，`ws` + `yjs` + `y-protocols` + `lib0` |
| 前端 | TipTap 2（ProseMirror）+ Yjs，已预构建为 `assets/tiptap.bundle.js` |
| 依赖（可选） | mPDF、PHPMailer、smalot/pdfparser（Composer） |
| 生产 | Nginx + PHP-FPM + systemd，见 [`deploy/README.md`](deploy/README.md) |

## 目录结构

```
.
├── config.php            数据库 / 数据目录 / PDF 引擎 / 协同配置
├── schema.sql            完整表结构
├── router.php            PHP 内置服务器路由与访问限制
├── lib/                  核心逻辑（文档访问、版本、评论、导出、队列、Webhook、SMTP 等）
├── admin/                管理后台
├── assets/               前端静态资源（含预构建的 TipTap / QRCode bundle）
├── collab-server/        Yjs 协同 WebSocket 服务（Node）
├── gateway-server/       本地 HTTPS 网关（Node）
├── deploy/               Nginx / PHP-FPM / systemd / 部署说明
├── tools/                CLI 工具（迁移、清理、worker、备份、全文索引重建）与前端构建脚本
└── 页面入口 *.php        登录、文档列表、编辑器、文件库、分享、工作台等
```

## 本地运行

### 1. 准备环境

- PHP 8.1+，启用 `pdo_mysql`、`mysqli`、`mbstring`、`gd`、`zip`、`fileinfo`、`openssl`
- MySQL 5.7+ / 8.0
- Node.js 16+（可选，仅实时协同需要）
- Composer（可选，只有 mPDF / PHPMailer / smalot-pdfparser 需要）

### 2. 建库并导入表结构

```sql
CREATE DATABASE docedit CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'docedit_app'@'127.0.0.1' IDENTIFIED BY '换成一个强密码';
GRANT SELECT, INSERT, UPDATE, DELETE ON docedit.* TO 'docedit_app'@'127.0.0.1';
```

```bash
mysql -u root -p docedit < schema.sql
```

### 3. 安装依赖（可选）

```bash
composer install --no-dev --optimize-autoloader     # mPDF / PHPMailer / smalot/pdfparser
cd collab-server && npm install                     # 协同
```

### 4. 设置环境变量

| 变量 | 说明 | 默认值 |
| --- | --- | --- |
| `DOCEDIT_DB_HOST` | 数据库地址 | `127.0.0.1` |
| `DOCEDIT_DB_PORT` | 数据库端口 | `3306` |
| `DOCEDIT_DB_NAME` | 库名 | `docedit` |
| `DOCEDIT_DB_USER` | 应用账号 | `docedit_app` |
| `DOCEDIT_DB_PASS` | 应用账号密码 | **必填**，不要写进仓库 |
| `DOCEDIT_DATA_DIR` | 数据目录（上传文件、协同密钥、临时文件，放在 Web 根之外） | Windows `C:/docedit-data`，Linux `/var/lib/docedit-data` |
| `DOCEDIT_PDF_ENGINE` | `browser` 或 `mpdf` | `browser` |
| `DOCEDIT_COLLAB_SECRET` | 64 位十六进制协同密钥；不设时读取/自动生成 `$DOCEDIT_DATA_DIR/collab-secret` | 自动生成 |
| `DOCEDIT_COLLAB_WS_URL` | 浏览器连接的协同地址 | 按当前 Host 生成 |
| `DOCEDIT_BACKUP_REMOTE` | rclone 远端（异地备份） | 空 |

### 5. 启动

```bash
# Web（PHP 内置服务器）
php -S 127.0.0.1:8082 -t . router.php

# 协同（可选）
node collab-server/server.js

# 队列 worker（可选，mPDF / 邮件 / Webhook / 交付包）
php tools/worker.php
```

Windows 可直接运行 `start-site.ps1`（或双击 `启动网站.bat`）：会依次启动 PHP、协同、HTTPS 网关与队列 worker。脚本通过 `DOCEDIT_PHP` 或 PATH 里的 `php` 查找 PHP。

### 6. 创建首个管理员

```bash
php tools/create-admin.php admin '一个至少 8 位的强密码'
```

浏览器打开 <http://127.0.0.1:8082/>。

## 生产部署

完整步骤见 [`deploy/README.md`](deploy/README.md)，包括 Nginx、PHP-FPM、systemd、MySQL 账号拆分（`docedit_app` 只读改，`docedit_migrate` 负责 DDL）、HTTPS 与 `/collab/` 反代。

关键原则：

- 数据目录放 Web 根之外，默认 `/var/lib/docedit-data`
- 生产数据库密码只放环境变量，不写进仓库
- 协同地址默认按当前 Host 生成 `ws(s)://<host>/collab`，HTTPS 下必须由 Nginx 反代 `/collab/` 到 Node 8083
- `vendor/` 随代码部署；没有 mPDF 时 `mpdf` 模式明确报错
- `2C4G` 先按 PHP-FPM 4–6 并发观察，不要同时跑 Chromium / LibreOffice / OnlyOffice / Collabora

## 维护工具

| 工具 | 用途 |
| --- | --- |
| `tools/migrate.php` | 初始化 / 增量迁移数据库（CLI，使用有 DDL 权限的账号） |
| `tools/worker.php` | 队列 worker：Webhook / 邮件 / mPDF / 交付包 |
| `tools/cleanup.php` | 统一清理限流、分享日志、通知、任务、阅读回执、回收站、自动版本与临时文件；支持 `--dry-run` |
| `tools/create-admin.php` | 创建管理员账号 |
| `tools/reindex-file-text.php` | 为历史文件补建全文索引（`--force` 全部重抽） |
| `tools/backup.ps1` | Windows 备份（mysqldump + uploads + tls，可选 rclone 异地） |
| `tools/restore-drill.ps1` | 恢复演练：把备份恢复进临时库并校验 |
| `tools/tiptap-build/` | 前端 bundle 构建（`npm run build`，产物写入 `assets/tiptap.bundle.js`） |

## 边界

- `.doc/.ppt` 只提供纯文本预览与搜索，不做像素级版式还原；需要版式请另存为 `.docx/.pptx`
- `.xls` 预览依赖前端 SheetJS；服务端文字索引只抽 BIFF8 SST
- PDF 全文索引优先用 `pdftotext`，缺失时用 smalot/pdfparser 读文字层；扫描件没有文字层仍标 `unsupported`
- mPDF 是 HTML 排版，复杂分栏、文本框、特殊字体效果不如 Word；浏览器打印仍是默认高质量路径
- 队列 worker 单进程串行，适合小团队；高并发需要增加 worker 或换更重的渲染方案
- 邮件通知只做发信，不处理退信 / 订阅退订；SMTP 密码保存在 `settings` 表，生产需限制数据库账号权限或改为读取环境变量
- 协同编辑依赖 Node；只部署 PHP 时文档编辑与保存可用，但没有实时协同

## 许可

[MIT](LICENSE)
