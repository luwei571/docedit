<?php
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/ratelimit.php';

boot_session();
if (current_user()) {
    redirect('index.php');
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $ipKey = 'login-ip:' . $ip;
    $loginKey = 'login:' . $ip . ':' . strtolower($username);
    // 先限制单 IP 的总尝试量，再限制单账号；只按“IP + 用户名”会被轮换用户名绕过。
    $ipLimit = rate_limit_hit($ipKey, 40, 900);
    $limit = rate_limit_hit($loginKey, 10, 900);

    if (!$ipLimit['allowed']) {
        $minutes = max(1, (int)ceil($ipLimit['retry_after'] / 60));
        $error = '这个 IP 的登录尝试次数过多，请约 ' . $minutes . ' 分钟后再试。';
    } elseif (!$limit['allowed']) {
        $minutes = max(1, (int)ceil($limit['retry_after'] / 60));
        $error = '这个 IP 和账号尝试次数过多，请约 ' . $minutes . ' 分钟后再试。';
    } elseif (!csrf_verify($_POST['_csrf'] ?? null)) {
        $error = '页面已失效，请刷新后重试。';
    } elseif ($username === '' || $password === '') {
        $error = '请输入用户名和密码。';
    } else {
        $stmt = db()->prepare('SELECT id, username, password_hash, role, disabled_at FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        if ($row && password_verify($password, $row['password_hash'])) {
            if (!empty($row['disabled_at'])) {
                $error = '这个账号已被管理员停用，请联系站点管理员。';
            } else {
                rate_limit_clear($loginKey);
                rate_limit_clear($ipKey);
                db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$row['id']]);
                login_user((int)$row['id']);

                $next = (string)($_SESSION['after_login'] ?? '');
                unset($_SESSION['after_login']);
                if ($next !== '' && preg_match('#^/(admin/|index\.php|files\.php|editor\.php|trash\.php)#', $next)) {
                    redirect($next);
                }
                redirect('index.php');
            }
        } else {
            $error = '用户名或密码不正确。';
        }
    }
}

$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(site_name()) ?> · 把文档写完，也让团队一起完成</title>
<meta name="description" content="文稿：把写作、实时协作、评论审阅、版本回溯与可控分享放进同一个在线文档工作台。">
<meta name="theme-color" content="#081712">
<link rel="stylesheet" href="assets/auth.css?v=<?= ASSET_VERSION ?>">
<link rel="stylesheet" href="assets/landing.css?v=<?= ASSET_VERSION ?>">
</head>
<body class="landing-body">
<div class="lp-page">
    <header class="lp-nav">
        <div class="lp-nav-inner">
            <a class="lp-brand" href="login.php" aria-label="<?= e(site_name()) ?> 首页">
                <span class="lp-brand-mark">文</span>
                <span class="lp-brand-copy">
                    <strong><?= e(site_name()) ?></strong>
                    <em>WRITE · TOGETHER</em>
                </span>
            </a>
            <nav class="lp-nav-links" aria-label="首页导航">
                <a href="#capabilities">核心能力</a>
                <a href="#workflow">工作方式</a>
                <a href="#advantages">为什么选文稿</a>
                <a href="#deploy">部署与边界</a>
            </nav>
            <div class="lp-nav-actions">
                <span class="lp-nav-note">写、改、审、发，一条线</span>
                <a class="lp-nav-login" href="#login">登录 <span>↘</span></a>
            </div>
        </div>
    </header>

    <main>
        <section class="lp-hero">
            <div class="lp-hero-glyph" aria-hidden="true">文</div>
            <div class="lp-hero-inner">
                <div class="lp-hero-copy">
                    <p class="lp-kicker">ONLINE DOCS · CO-EDIT · REVIEW · DELIVER</p>
                    <h1>把文档写完，<span>让团队一起完成。</span></h1>
                    <p class="lp-lede">从一张空白页，到多人协同、评论审阅、版本回溯与对外分享。文稿把“写、改、审、发”放在同一条线上，让一篇文档真正走到可以交付的那一步。</p>
                    <div class="lp-hero-actions">
                        <a class="lp-btn lp-btn-light" href="#login">进入工作台 <span>→</span></a>
                        <a class="lp-btn lp-btn-ghost" href="#capabilities">先看看它能做什么</a>
                    </div>
                    <div class="lp-hero-meta">
                        <div class="lp-meta-item"><strong>实时协同</strong><span>多人同步编辑</span></div>
                        <div class="lp-meta-item"><strong>版本回溯</strong><span>命名版本与恢复</span></div>
                        <div class="lp-meta-item"><strong>精细分享</strong><span>密码、到期与次数</span></div>
                        <div class="lp-meta-item"><strong>私有部署</strong><span>数据留在自己服务器</span></div>
                    </div>
                </div>

                <div class="lp-stage">
                    <div class="lp-collab" aria-hidden="true">
                        <span class="lp-dot-stack"><b></b><b></b><b></b></span>
                        3 人正在协作
                    </div>

                    <div class="lp-window" aria-hidden="true">
                        <div class="lp-window-inner">
                            <div class="lp-window-top">
                                <span class="lp-traffic"><i></i><i></i><i></i></span>
                                <span class="lp-window-tab">项目周报 · 第 47 周</span>
                                <span class="lp-window-people"><b>林</b><b>周</b><b>陈</b></span>
                            </div>
                            <div class="lp-window-body">
                                <aside class="lp-rail">
                                    <span class="lp-mini-mark">文</span>
                                    <span class="lp-rail-item is-active"></span>
                                    <span class="lp-rail-item"></span>
                                    <span class="lp-rail-item short"></span>
                                    <span class="lp-rail-item"></span>
                                    <span class="lp-rail-foot"></span>
                                </aside>
                                <div class="lp-paper">
                                    <div class="lp-paper-kicker">
                                        <span>WEEKLY NOTE / 47</span>
                                        <span class="lp-soft-dot">已自动保存</span>
                                    </div>
                                    <h3>让一篇文档，<br>真正被完成。</h3>
                                    <p class="lp-paper-lede">本周我们把首页改版拆成三个阶段：先解决信息层级，再补齐协作反馈，最后处理分享与导出。</p>
                                    <div class="lp-paper-columns">
                                        <div><strong>01</strong><span>先写清楚</span></div>
                                        <div><strong>02</strong><span>一起改</span></div>
                                        <div><strong>03</strong><span>再交付</span></div>
                                    </div>
                                    <div class="lp-paper-lines"><i></i><i></i><i class="short"></i></div>
                                    <blockquote>把“写完”变成“可交付”。</blockquote>
                                    <div class="lp-paper-foot"><span>产品组 · 周五 18:00</span><span>12 个段落</span></div>
                                    <span class="lp-cursor-a"><b>林乔</b></span>
                                    <span class="lp-cursor-b"><b>周野</b></span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="lp-note" aria-hidden="true">
                        <div class="lp-note-top"><span>评论</span><span>02</span></div>
                        <p>“这一段可以再短一点，留一句结论就够了。”</p>
                        <div class="lp-note-author"><b>林</b><span>林乔 · 刚刚</span><span class="lp-resolved">已解决</span></div>
                    </div>

                    <div class="lp-version" aria-hidden="true">
                        <span>VERSION / 12</span>
                        <strong>+5 / −1</strong>
                        <small>可对比 · 可恢复</small>
                    </div>

                    <section class="lp-login-card" id="login" aria-labelledby="login-title">
                        <div class="lp-login-top">
                            <span class="lp-live-dot"></span>
                            <span>工作台已就绪</span>
                            <span class="lp-login-step">01 / 登录</span>
                        </div>
                        <h2 id="login-title">回到你的文档</h2>
                        <p class="lp-login-sub">继续上次的编辑，或打开团队共享给你的那一篇。</p>

                        <?php if ($error !== ''): ?>
                            <div class="alert" role="alert"><?= e($error) ?></div>
                        <?php endif; ?>

                        <form method="post" novalidate>
                            <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
                            <div class="field">
                                <label for="username">用户名</label>
                                <input id="username" name="username" value="<?= e($username) ?>" autocomplete="username" autofocus required>
                            </div>
                            <div class="field">
                                <label for="password">密码</label>
                                <input id="password" name="password" type="password" autocomplete="current-password" required>
                            </div>
                            <button class="lp-login-submit" type="submit">登录工作台 <span>→</span></button>
                        </form>

                        <div class="lp-login-alt">
                            <?php if (register_open()): ?>
                                <a href="register.php">创建账号</a>
                                <span class="lp-alt-sep">·</span>
                            <?php else: ?>
                                <span>账号由管理员开通</span>
                                <span class="lp-alt-sep">·</span>
                            <?php endif; ?>
                            <a href="forgot.php">忘记密码</a>
                        </div>
                        <p class="lp-login-secure">会话加密 · 登录限流 · 细粒度权限</p>
                    </section>
                </div>
            </div>
        </section>

        <section class="lp-section lp-caps-section" id="capabilities">
            <div class="lp-section-inner">
                <div class="lp-section-head">
                    <p class="lp-label">01 / 核心能力</p>
                    <h2>该有的能力，<br><span>不该散落在五个工具里。</span></h2>
                </div>

                <div class="lp-flow-strip" id="workflow">
                    <div class="lp-flow-strip-head">
                        <p class="lp-label">02 / 工作方式</p>
                        <strong>写 → 改 → 交</strong>
                    </div>
                    <div class="lp-flow-mini">
                        <div class="lp-flow-mini-step">
                            <span class="lp-flow-mini-num">01</span>
                            <h4>写</h4>
                            <p>空白页、模板或 Word，自动保存。</p>
                        </div>
                        <div class="lp-flow-mini-step">
                            <span class="lp-flow-mini-num">02</span>
                            <h4>改</h4>
                            <p>多人同写，段落评论与 @。</p>
                        </div>
                        <div class="lp-flow-mini-step">
                            <span class="lp-flow-mini-num">03</span>
                            <h4>交</h4>
                            <p>版本回溯，按权限分享或导出。</p>
                        </div>
                    </div>
                </div>

                <div class="lp-caps">
                    <article class="lp-cap">
                        <div class="lp-cap-head"><span class="lp-cap-num">01</span><span class="lp-cap-tag">WRITE &amp; FILES</span></div>
                        <h3>从空白页，<br>到可编辑的文件。</h3>
                        <p>标题、大纲、查找替换、块拖拽和自动保存都在正文旁；PDF、Word、Excel、PPT 也能在同一处查看、打印和转成可编辑。</p>
                        <div class="lp-cap-tags"><span>TipTap 富文本</span><span>自动保存</span><span>文件查看</span><span>模板</span></div>
                        <span class="lp-cap-ghost" aria-hidden="true">写</span>
                    </article>

                    <article class="lp-cap">
                        <div class="lp-cap-head"><span class="lp-cap-num">02</span><span class="lp-cap-tag">CO-EDIT</span></div>
                        <h3>同一篇文档，<br>几个人同时写。</h3>
                        <p>基于 Yjs 与 WebSocket 的实时同步，光标位置可见；断线重连，写入冲突有明确提示。</p>
                        <div class="lp-cap-tags"><span>多人光标</span><span>断线重连</span><span>冲突提示</span></div>
                    </article>

                    <article class="lp-cap">
                        <div class="lp-cap-head"><span class="lp-cap-num">03</span><span class="lp-cap-tag">REVIEW &amp; VERSION</span></div>
                        <h3>审阅有上下文，<br>版本可回溯。</h3>
                        <p>段落评论、@ 通知、审批指派；命名版本、左右对比、词级差异与一键恢复，让每次修改都可追溯。</p>
                        <div class="lp-cap-tags"><span>段落评论</span><span>@ 通知</span><span>版本回溯</span></div>
                    </article>

                    <article class="lp-cap lp-cap-wide">
                        <div>
                            <div class="lp-cap-head"><span class="lp-cap-num">04</span><span class="lp-cap-tag">SHARE &amp; DELIVER</span></div>
                            <h3>分享，不是把链接扔出去。</h3>
                            <p>只读或可评论、密码、到期时间、访问次数、只读水印与访问日志。交付时，DOCX、Markdown、PDF 和交付包可以一次带走。</p>
                            <div class="lp-cap-tags"><span>分级分享</span><span>访问日志</span><span>DOCX / MD / PDF</span></div>
                        </div>
                        <div class="lp-perm-visual" aria-hidden="true">
                            <div class="lp-perm-head"><span>链接权限</span><span>LINK / 03</span></div>
                            <div class="lp-perm-row"><span>访问方式</span><strong>仅受邀</strong></div>
                            <div class="lp-perm-row"><span>评论</span><span class="lp-perm-toggle on"></span></div>
                            <div class="lp-perm-row"><span>链接保护</span><strong>密码 + 7 天</strong></div>
                            <div class="lp-perm-row"><span>只读水印</span><span class="lp-perm-toggle on"></span></div>
                            <div class="lp-perm-foot">到期自动失效 · 最多 50 次 · 访问记录可查</div>
                        </div>
                    </article>
                </div>
            </div>
        </section>

        <section class="lp-why" id="advantages">
            <div class="lp-why-grid">
                <div class="lp-why-copy">
                    <p class="lp-label">03 / 为什么是文稿</p>
                    <h2>少一点切换，<br><span>多一点完成。</span></h2>
                    <p class="lp-why-lede">文档工具的价值，不在功能列表有多长，而在一条工作流能不能从头走到尾。文稿把那些容易被拆散的动作，重新放回同一张桌面上。</p>
                    <div class="lp-why-points">
                        <div class="lp-why-item">
                            <span class="num">01</span>
                            <div><h3>少切换</h3><p>文档、文件、模板、分享都在一个工作台。不用把链接复制到聊天窗口，再回头找哪一版才是最新。</p></div>
                        </div>
                        <div class="lp-why-item">
                            <span class="num">02</span>
                            <div><h3>有上下文</h3><p>评论锚在段落上，@ 能找到具体的人，审批有状态。意见不再飘在群聊里，修改也不用靠口头转述。</p></div>
                        </div>
                        <div class="lp-why-item">
                            <span class="num">03</span>
                            <div><h3>权限清楚</h3><p>文件夹继承、文档角色、分享链接三层权限。谁能看、谁能改、链接什么时候失效，一眼可以确认。</p></div>
                        </div>
                    </div>
                </div>
                <aside class="lp-manifesto">
                    <span class="lp-quote-mark" aria-hidden="true">“</span>
                    <blockquote>好的文档工具，<br>不该要求团队<br>先改变工作方式。</blockquote>
                    <p>写、改、审、发，本来就在同一条线上。文稿只是把这条线收拢，让人把注意力放回内容本身。</p>
                    <div class="lp-manifesto-line"></div>
                    <div class="lp-manifesto-foot"><span>文稿 / 为小团队设计</span><span>EST. 2026</span></div>
                </aside>
            </div>
        </section>

        <section class="lp-deploy" id="deploy">
            <div class="lp-deploy-card">
                <div class="lp-deploy-copy">
                    <p class="lp-label">04 / 部署与边界</p>
                    <h2>小团队，<br>也可以有自己的文档站。</h2>
                    <p>不必为了在线协作，把全部工作搬进一个陌生的大平台。文稿可以部署在自己的服务器上，也可以只作为团队内部的一间安静工作台。</p>
                    <ul class="lp-deploy-list">
                        <li><span>01</span>浏览器打开就能用，不安装客户端。</li>
                        <li><span>02</span>2C4G 低配服务器可跑，不依赖 Chromium / LibreOffice。</li>
                        <li><span>03</span>支持 DOCX / Markdown / PDF 交付，内容不被锁在平台里。</li>
                    </ul>
                </div>
                <div class="lp-deploy-spec" aria-hidden="true">
                    <div class="lp-spec-top">DEPLOYMENT / 01</div>
                    <div class="lp-spec-row"><span>客户端</span><strong>0<small>浏览器直接打开</small></strong></div>
                    <div class="lp-spec-row"><span>起步配置</span><strong>2C4G<small>小团队可用</small></strong></div>
                    <div class="lp-spec-row"><span>交付格式</span><strong>DOCX / MD<small>PDF 可选</small></strong></div>
                    <div class="lp-spec-bars"><i></i><i></i><i></i></div>
                </div>
            </div>
        </section>

        <section class="lp-final">
            <div class="lp-final-glyph" aria-hidden="true">文</div>
            <div class="lp-final-inner">
                <p class="lp-label">READY WHEN YOU ARE</p>
                <h2>下一次打开文档，<br>就从这里开始。</h2>
                <p>登录后继续上次的编辑；<?php if (register_open()): ?>还没有账号，可以直接创建一个。<?php else: ?>账号由站点管理员开通。<?php endif; ?></p>
                <div class="lp-final-actions">
                    <a class="lp-btn lp-btn-dark" href="#login">登录工作台 <span>→</span></a>
                    <?php if (register_open()): ?>
                        <a class="lp-btn lp-btn-outline-dark" href="register.php">创建一个账号</a>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    </main>

    <footer class="lp-footer">
        <div class="lp-footer-inner">
            <span class="lp-footer-brand"><span class="lp-brand-mark">文</span><?= e(site_name()) ?></span>
            <span>在线文档 · 团队协作 · 审阅交付</span>
            <nav class="lp-footer-links" aria-label="页脚导航">
                <a href="#login">登录</a>
                <a href="forgot.php">忘记密码</a>
                <?php if (register_open()): ?><a href="register.php">注册</a><?php endif; ?>
            </nav>
            <span class="lp-footer-copy">© <?= date('Y') ?> <?= e(site_name()) ?> · 浏览器打开，无需安装</span>
        </div>
    </footer>
</div>
</body>
</html>
