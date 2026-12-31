/* 文件查看器：PDF（PDF.js 渲染）/ Word（mammoth 转 HTML）+ A4 打印 */
(function () {
    'use strict';

    var FILE = window.FILE || {};
    var stage = document.getElementById('stage');
    var loading = document.getElementById('loading');
    var warnEl = document.getElementById('warn');
    var printBtn = document.getElementById('print-btn');
    var zoomLabel = document.getElementById('zoom-label');
    var pageLabel = document.getElementById('page-label');

    var pdfDoc = null;
    var blobUrl = null;
    var zoom = 1;               // 1 = 适应宽度
    var renderToken = 0;
    var docxHtml = null;        // mammoth 解析出的正文，转可编辑时复用
    var docxTabs = document.getElementById('docx-tabs');
    var docxMode = 'semantic';  // semantic=可读阅读版；original=docx-preview 原版版式
    var docxViewToken = 0;
    var docxSemanticEl = null;
    var docxSemanticLabel = '';
    var docxSemanticWarning = '';
    var docxOriginalEl = null;
    var docxOriginalLabel = '';

    function showWarn(text) {
        if (!warnEl) return;
        if (!text) { warnEl.hidden = true; warnEl.textContent = ''; return; }
        warnEl.hidden = false;
        warnEl.textContent = text;
    }

    function fail(msg) {
        if (loading && loading.isConnected) {
            loading.className = 'viewer-loading is-error';
            loading.textContent = msg;
        } else if (stage) {
            var box = document.createElement('div');
            box.className = 'viewer-loading is-error';
            box.textContent = msg;
            stage.replaceChildren(box);
        }
        if (printBtn) printBtn.disabled = true;
    }

    /* ---------------- Word：mammoth 转 HTML ---------------- */

    // 图片先缩到长边 1400，避免整篇 base64 把页面撑爆
    var imageConverter = window.mammoth ? window.mammoth.images.imgElement(function (image) {
        return image.read('base64').then(function (b64) {
            var src = 'data:' + image.contentType + ';base64,' + b64;
            return new Promise(function (resolve) {
                var img = new Image();
                img.onload = function () {
                    var max = 1400;
                    var w = img.naturalWidth, h = img.naturalHeight;
                    if (w <= max && h <= max) { resolve({ src: src }); return; }
                    var k = max / Math.max(w, h);
                    var c = document.createElement('canvas');
                    c.width = Math.round(w * k);
                    c.height = Math.round(h * k);
                    c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                    resolve({ src: c.toDataURL('image/jpeg', 0.86) });
                };
                img.onerror = function () { resolve({ src: src }); };
                img.src = src;
            });
        });
    }) : null;

    // 白名单清洗：mammoth 的输出理论上安全，仍然过一遍
    function sanitize(html) {
        var tpl = document.createElement('template');
        tpl.innerHTML = html;
        var banned = ['SCRIPT', 'IFRAME', 'OBJECT', 'EMBED', 'LINK', 'STYLE', 'FORM', 'INPUT', 'TEXTAREA'];
        var walker = document.createTreeWalker(tpl.content, NodeFilter.SHOW_ELEMENT);
        var drop = [];
        while (walker.nextNode()) {
            var el = walker.currentNode;
            if (banned.indexOf(el.tagName) >= 0) { drop.push(el); continue; }
            var attrs = Array.prototype.slice.call(el.attributes);
            attrs.forEach(function (a) {
                var n = a.name.toLowerCase();
                if (n.indexOf('on') === 0) el.removeAttribute(a.name);
                else if ((n === 'href' || n === 'src') && /^\s*javascript:/i.test(a.value)) el.removeAttribute(a.name);
                else if (n === 'style' && /expression|url\s*\(\s*javascript:/i.test(a.value)) el.removeAttribute(a.name);
            });
        }
        drop.forEach(function (el) { el.parentNode && el.parentNode.removeChild(el); });
        return tpl.innerHTML;
    }

    /* 把 docx 读成 HTML；url 可以是查看用的原件，也可以是老格式归一化后的 edit 稿 */
    async function docxToHtml(url) {
        var res = await fetch(url, { credentials: 'same-origin' });
        if (!res.ok) throw new Error('读取 Word 文件失败（HTTP ' + res.status + '）');
        var buf = await res.arrayBuffer();

        var result = await window.mammoth.convertToHtml(
            { arrayBuffer: buf },
            {
                convertImage: imageConverter || undefined,
                ignoreEmptyParagraphs: true
            }
        );

        var html = sanitize(result.value);
        // mammoth 不认对齐/缩进/列宽，从 document.xml 补回来（拿不到就算了）
        try {
            var layout = await fetchDocxLayout();
            if (layout) html = applyDocxLayout(html, layout);
        } catch (e) { /* 忽略：按纯语义版渲染 */ }
        return { html: html, messages: result.messages || [] };
    }

    /* 给没有 w:pgSz 的 DOCX 补默认 A4 页面尺寸；只改内存副本，不动原文件 */
    async function ensureDocxA4(buf) {
        if (!window.JSZip) return buf;
        try {
            var zip = await window.JSZip.loadAsync(buf);
            var entry = zip.file('word/document.xml');
            if (!entry) return buf;
            var xml = await entry.async('string');
            if (/<w:pgSz\b/.test(xml)) return buf;
            var pgSz = '<w:pgSz w:w="11906" w:h="16838"/>';
            if (/<w:sectPr\b[^>]*\/>/.test(xml)) {
                xml = xml.replace(/<w:sectPr\b[^>]*\/>/, function () {
                    return '<w:sectPr>' + pgSz + '</w:sectPr>';
                });
            } else if (/<w:sectPr\b[^>]*>/.test(xml)) {
                xml = xml.replace(/<w:sectPr\b[^>]*>/, function (m) { return m + pgSz; });
            } else {
                xml = xml.replace('</w:body>', '<w:sectPr>' + pgSz + '</w:sectPr></w:body>');
            }
            zip.file('word/document.xml', xml);
            return await zip.generateAsync({ type: 'arraybuffer', compression: 'DEFLATE' });
        } catch (e) {
            return buf;
        }
    }

    function setDocxTab(mode) {
        docxMode = mode;
        if (!docxTabs) return;
        Array.prototype.forEach.call(docxTabs.querySelectorAll('[data-docx-view]'), function (btn) {
            var on = btn.getAttribute('data-docx-view') === mode;
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-selected', on ? 'true' : 'false');
        });
    }

    function updateDocxLabel() {
        if (!pageLabel) return;
        pageLabel.textContent = docxMode === 'original'
            ? (docxOriginalLabel || 'Word 原版预览')
            : (docxSemanticLabel || 'Word 文档');
    }

    async function renderDocxSemantic() {
        var token = ++docxViewToken;
        setDocxTab('semantic');
        var parsed = await docxToHtml(FILE.raw);
        if (token !== docxViewToken) return;

        docxHtml = parsed.html;
        var paper = document.createElement('div');
        paper.className = 'paper docx-paper';
        paper.innerHTML = docxHtml;

        var chars = paper.textContent.replace(/\s+/g, '').length;
        docxSemanticEl = paper;
        docxSemanticLabel = 'Word 文档 · 约 ' + chars + ' 字';

        var messages = parsed.messages || [];
        var hint = '';
        if (messages.length) {
            var kinds = {};
            messages.forEach(function (m) { kinds[m.type] = (kinds[m.type] || 0) + 1; });
            var parts = [];
            if (kinds.warning) parts.push('有 ' + kinds.warning + ' 处样式无法完全保留');
            if (kinds.error) parts.push('有 ' + kinds.error + ' 处内容解析失败');
            if (parts.length) hint = parts.join('，') + '——网页排版按语义还原，分页与原文件可能不同，打印前请预览。';
        }
        docxSemanticWarning = hint;

        if (loading && loading.isConnected) { loading.remove(); loading = null; }
        if (docxMode === 'semantic') {
            stage.replaceChildren(paper);
            updateDocxLabel();
            showWarn(hint);
        }
    }

    async function renderDocxOriginal() {
        if (!window.docx || typeof window.docx.renderAsync !== 'function') {
            throw new Error('原版预览组件没有加载成功');
        }
        if (!window.JSZip) {
            throw new Error('JSZip 组件没有加载成功');
        }

        var token = ++docxViewToken;
        setDocxTab('original');
        var box = document.createElement('div');
        box.className = 'docx-original-stage';
        stage.replaceChildren(box);
        if (pageLabel) pageLabel.textContent = '正在生成原版预览…';

        try {
            var res = await fetch(FILE.raw, { credentials: 'same-origin' });
            if (!res.ok) throw new Error('读取 Word 文件失败（HTTP ' + res.status + '）');
            var buf = await res.arrayBuffer();
            if (token !== docxViewToken || docxMode !== 'original') return;

            var renderBuf = await ensureDocxA4(buf);
            if (token !== docxViewToken || docxMode !== 'original') return;

            await window.docx.renderAsync(renderBuf, box, null, {
                className: 'docx',
                inWrapper: true,
                breakPages: true,
                ignoreWidth: false,
                ignoreHeight: false,
                ignoreFonts: false,
                ignoreLastRenderedPageBreak: true,
                renderHeaders: true,
                renderFooters: true,
                renderFootnotes: true,
                renderEndnotes: true,
                renderComments: false,
                renderChanges: false,
                renderAltChunks: true,
                experimental: false,
                trimXmlDeclaration: true,
                useBase64URL: false,
                debug: false
            });
            if (token !== docxViewToken) return;

            // 有些 DOCX 没有 w:pgSz（例如本站生成的文档），docx-preview 会按内容宽度缩成一条。
            // 只给缺少页面宽度的 section 补 A4 兜底，已有页面尺寸的文件保持原版。
            Array.prototype.forEach.call(box.querySelectorAll('section.docx'), function (page) {
                if (!page.style.width) page.style.width = '210mm';
                if (!page.style.minHeight && !page.style.height) page.style.minHeight = '297mm';
            });

            docxOriginalEl = box;
            var pages = box.querySelectorAll('section.docx').length;
            docxOriginalLabel = 'Word 原版版式' + (pages > 1 ? ' · ' + pages + ' 页' : '');
            updateDocxLabel();
            showWarn('原版预览尽量保留纸张、分页、页眉页脚与表格；浏览器字体和 Word 字体不同，打印前请核对。');
        } catch (err) {
            if (token === docxViewToken) {
                stage.replaceChildren();
                fail('原版预览失败：' + (err && err.message ? err.message : err));
            }
            throw err;
        }
    }

    async function showDocxView(mode) {
        if (mode === 'original') {
            if (docxOriginalEl) {
                setDocxTab('original');
                stage.replaceChildren(docxOriginalEl);
                updateDocxLabel();
                showWarn('原版预览尽量保留纸张、分页、页眉页脚与表格；浏览器字体和 Word 字体不同，打印前请核对。');
                return;
            }
            await renderDocxOriginal();
            return;
        }
        if (docxSemanticEl) {
            setDocxTab('semantic');
            stage.replaceChildren(docxSemanticEl);
            updateDocxLabel();
            showWarn(docxSemanticWarning);
            return;
        }
        await renderDocxSemantic();
    }

    if (docxTabs) {
        docxTabs.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest ? e.target.closest('[data-docx-view]') : null;
            if (!btn || btn.disabled) return;
            var mode = btn.getAttribute('data-docx-view');
            if (mode === docxMode) return;
            showDocxView(mode).catch(function (err) {
                fail('切换预览失败：' + (err && err.message ? err.message : err));
            });
        });
    }

    /* ---------------- PDF：PDF.js 分页渲染 ---------------- */

    function fitScale(vp) {
        var avail = Math.max(320, stage.clientWidth - 48);
        return (avail / vp.width) * zoom;
    }

    async function renderPdf() {
        if (!pdfDoc) return;
        var token = ++renderToken;
        stage.querySelectorAll('.pdf-page').forEach(function (n) { n.remove(); });

        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        var pages = [];

        for (var i = 1; i <= pdfDoc.numPages; i++) {
            if (token !== renderToken) return;
            var page = await pdfDoc.getPage(i);
            var vp1 = page.getViewport({ scale: 1 });
            var scale = fitScale(vp1);
            var vp = page.getViewport({ scale: scale });

            var wrap = document.createElement('div');
            wrap.className = 'pdf-page';
            wrap.dataset.page = i;
            // 打印时按真实纸张尺寸走 mm，屏幕上不超过容器宽度
            wrap.style.width = 'min(' + (vp1.width * 25.4 / 72).toFixed(1) + 'mm, 100%)';

            var canvas = document.createElement('canvas');
            canvas.width = Math.floor(vp.width * dpr);
            canvas.height = Math.floor(vp.height * dpr);
            canvas.style.width = '100%';
            canvas.style.height = 'auto';
            wrap.appendChild(canvas);

            stage.appendChild(wrap);

            var ctx = canvas.getContext('2d');
            ctx.setTransform(1, 0, 0, 1, 0, 0);
            await page.render({
                canvasContext: ctx,
                viewport: page.getViewport({ scale: scale * dpr })
            }).promise;

            pages.push({ el: wrap, canvas: canvas });
            if (pageLabel) pageLabel.textContent = '第 1 / ' + pdfDoc.numPages + ' 页';
        }

        if (loading && loading.isConnected) { loading.remove(); loading = null; }
        if (zoomLabel) zoomLabel.textContent = Math.round(zoom * 100) + '%';
    }

    async function renderPdfFlow() {
        var res = await fetch(FILE.raw, { credentials: 'same-origin' });
        if (!res.ok) throw new Error('读取文件失败（HTTP ' + res.status + '）');
        var buf = await res.arrayBuffer();
        var blob = new Blob([buf], { type: 'application/pdf' });
        blobUrl = URL.createObjectURL(blob);

        window.pdfjsLib.GlobalWorkerOptions.workerSrc = 'assets/vendor/pdf.worker.min.js';
        pdfDoc = await window.pdfjsLib.getDocument({ url: blobUrl }).promise;
        await renderPdf();

        // 滚动时更新页码
        var ticking = false;
        window.addEventListener('scroll', function () {
            if (ticking) return;
            ticking = true;
            requestAnimationFrame(function () {
                ticking = false;
                var mid = window.innerHeight / 2;
                var cur = 1;
                stage.querySelectorAll('.pdf-page').forEach(function (n) {
                    var r = n.getBoundingClientRect();
                    if (r.top <= mid) cur = Number(n.dataset.page) || cur;
                });
                if (pageLabel) pageLabel.textContent = '第 ' + cur + ' / ' + pdfDoc.numPages + ' 页';
            });
        }, { passive: true });
    }

    /* ---------------- 转成可编辑 ---------------- */

    var convertBtn = document.getElementById('convert-btn');

    function escHtml(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function isCjk(ch) {
        return /[\u2E80-\u9FFF\u3000-\u303F\uFF00-\uFFEF]/.test(ch);
    }

    // PDF：逐页抽文字 → 按纵坐标聚行 → 按行距分段，字号明显更大的短行当标题
    async function buildPdfHtml() {
        if (!pdfDoc) throw new Error('PDF 还没加载完');
        var parts = [];

        for (var i = 1; i <= pdfDoc.numPages; i++) {
            var page = await pdfDoc.getPage(i);
            var tc = await page.getTextContent();
            var items = [];
            (tc.items || []).forEach(function (it) {
                var s = (it.str || '');
                if (!s.trim()) return;
                items.push({
                    s: s,
                    x: it.transform[4],
                    y: it.transform[5],
                    w: it.width || 0,
                    h: it.height || Math.abs(it.transform[3]) || 10
                });
            });
            if (!items.length) continue;

            items.sort(function (a, b) {
                return (b.y - a.y) || (a.x - b.x);
            });

            var lines = [];
            items.forEach(function (it) {
                var line = lines[lines.length - 1];
                if (line && Math.abs(it.y - line.y) <= Math.max(2, line.h * 0.35)) {
                    line.items.push(it);
                    line.h = Math.max(line.h, it.h);
                } else {
                    lines.push({ y: it.y, h: it.h, items: [it] });
                }
            });

            lines.forEach(function (line) {
                line.items.sort(function (a, b) { return a.x - b.x; });
                var text = '';
                var prev = null;
                line.items.forEach(function (it) {
                    if (prev) {
                        var gap = it.x - (prev.x + prev.w);
                        var a = text.slice(-1), b = it.s.slice(0, 1);
                        if (!isCjk(a) && !isCjk(b) && gap > 2) text += ' ';
                    }
                    text += it.s;
                    prev = it;
                });
                line.text = text.replace(/\s+/g, ' ').trim();
            });

            // 正文字号取中位数，用来判断标题
            var sizes = lines.map(function (l) { return l.h; }).sort(function (a, b) { return a - b; });
            var base = sizes[Math.floor(sizes.length / 2)] || 10;

            // 行距：非标题行的相邻间距中位数
            var gaps = [];
            for (var g = 1; g < lines.length; g++) {
                var d = lines[g - 1].y - lines[g].y;
                if (d > 0) gaps.push(d);
            }
            gaps.sort(function (a, b) { return a - b; });
            var normalGap = gaps.length ? gaps[Math.floor(gaps.length / 2)] : base * 1.5;
            if (!normalGap || normalGap <= 0) normalGap = base * 1.5;

            var para = '';
            var lastY = null;
            var flush = function () {
                if (para.trim()) parts.push('<p>' + escHtml(para.trim()) + '</p>');
                para = '';
            };

            lines.forEach(function (line) {
                if (!line.text) return;
                var ratio = line.h / base;
                var shortLine = line.text.length <= 40;

                if (shortLine && ratio >= 1.5) { flush(); parts.push('<h2>' + escHtml(line.text) + '</h2>'); lastY = line.y; return; }
                if (shortLine && ratio >= 1.28) { flush(); parts.push('<h3>' + escHtml(line.text) + '</h3>'); lastY = line.y; return; }

                if (lastY !== null && (lastY - line.y) > normalGap * 1.55) flush();

                if (para) {
                    var a = para.slice(-1), b = line.text.slice(0, 1);
                    para += (!isCjk(a) && !isCjk(b)) ? ' ' : '';
                }
                para += line.text;
                lastY = line.y;
            });
            flush();
        }

        return parts.join('\n');
    }

    // docx 里的图片是 base64，转存成本站图片，正文才不会被 base64 撑大
    async function localizeImages(html) {
        var tpl = document.createElement('template');
        tpl.innerHTML = html;
        var imgs = Array.prototype.slice.call(tpl.content.querySelectorAll('img[src^="data:image/"]'));
        for (var i = 0; i < imgs.length; i++) {
            var img = imgs[i];
            try {
                var src = img.getAttribute('src');
                var blob = await (await fetch(src)).blob();
                var type = blob.type || 'image/png';
                var ext = (type.split('/')[1] || 'png').replace('jpeg', 'jpg');
                var fd = new FormData();
                fd.append('file', new File([blob], 'docx-image.' + ext, { type: type }));
                fd.append('_csrf', FILE.csrf || '');
                var res = await fetch(FILE.uploadUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
                var data = await res.json().catch(function () { return null; });
                if (data && data.ok && data.url) {
                    img.setAttribute('src', data.url);
                }
            } catch (e) {
                // 单张图失败就保留 data URI，不影响整篇转换
            }
        }
        return tpl.innerHTML;
    }

    /* ---------------- 版式补读（居中 / 缩进 / 列宽） ---------------- */

    function normText(s) {
        return (s || '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ').trim();
    }

    async function fetchDocxLayout() {
        if (!FILE.layoutUrl) return null;
        try {
            var res = await fetch(FILE.layoutUrl + '?id=' + FILE.id, { credentials: 'same-origin' });
            if (!res.ok) return null;
            var data = await res.json();
            return (data && data.ok) ? data : null;
        } catch (e) {
            return null;
        }
    }

    function applyDocxLayout(html, layout) {
        if (!layout) return html;

        var tpl = document.createElement('template');
        tpl.innerHTML = html;

        // 段落：按文字匹配（mammoth 会吃掉空段落，按顺序对不齐）
        var hints = (layout.paragraphs || []).slice();
        var used = new Array(hints.length).fill(false);
        var blocks = tpl.content.querySelectorAll('p,h1,h2,h3,h4,h5,h6,li,blockquote,figcaption');

        Array.prototype.forEach.call(blocks, function (el) {
            var text = normText(el.textContent);
            if (!text) return;
            for (var i = 0; i < hints.length; i++) {
                if (used[i] || hints[i].t !== text) continue;
                used[i] = true;
                var h = hints[i];
                if (h.jc) {
                    var jc = (h.jc === 'both' || h.jc === 'distribute') ? 'justify' : h.jc;
                    if (jc === 'center' || jc === 'right' || jc === 'justify') {
                        el.style.textAlign = jc;
                    }
                }
                if (h.ind > 0) {
                    // Word 缩进单位 twips：除以 20 得 pt，10.5pt 正文 ≈ 2em 一级
                    var level = Math.round((h.ind / 20) / 10.5 / 2);
                    el.setAttribute('data-indent', String(Math.min(6, Math.max(1, level))));
                }
                if (h.sz > 0) {
                    el.style.fontSize = h.sz + 'pt';
                }
                if (h.lh > 0) {
                    el.style.lineHeight = (h.lhr === 'auto') ? String(h.lh) : (h.lh + 'pt');
                }
                break;
            }
        });

        // 表格：行数 + 首格文字匹配，把列宽写成 colwidth（编辑器内核认这个属性）
        var tHints = (layout.tables || []).slice();
        var tUsed = new Array(tHints.length).fill(false);

        Array.prototype.forEach.call(tpl.content.querySelectorAll('table'), function (table) {
            var rows = table.querySelectorAll('tr');
            var firstCell = table.querySelector('td,th');
            var firstText = normText(firstCell ? firstCell.textContent : '');

            for (var i = 0; i < tHints.length; i++) {
                if (tUsed[i]) continue;
                var hint = tHints[i];
                if (hint.rows !== rows.length) continue;
                if (firstText && hint.first && hint.first !== firstText) continue;
                tUsed[i] = true;

                // 合并单元格：仅当 mammoth 的单元格数和 Word 原始一致时才改结构，避免错位
                if (hint.counts && hint.merges && hint.removes) {
                    var domCounts = Array.prototype.map.call(rows, function (tr) { return tr.children.length; });
                    var sameShape = hint.counts.length === domCounts.length && hint.counts.every(function (n, idx) { return n === domCounts[idx]; });
                    if (sameShape) {
                        (hint.merges || []).forEach(function (m) {
                            var tr = rows[m.r];
                            if (!tr) return;
                            var cell = tr.children[m.ci];
                            if (!cell) return;
                            if (m.cs > 1) cell.setAttribute('colspan', String(m.cs));
                            if (m.rs > 1) cell.setAttribute('rowspan', String(m.rs));
                        });
                        // 去掉 vMerge 的续格；按行/列倒序删除，前面的索引不受影响
                        (hint.removes || []).slice().sort(function (a, b) {
                            return (b.r - a.r) || (b.ci - a.ci);
                        }).forEach(function (rm) {
                            var tr = rows[rm.r];
                            var cell = tr && tr.children[rm.ci];
                            if (cell) tr.removeChild(cell);
                        });
                    }
                }

                var widths = hint.w.map(function (tw) { return Math.round(tw / 15); });
                if (!widths.length) break;

                var total = widths.reduce(function (a, b) { return a + b; }, 0);
                table.style.width = total + 'px';

                Array.prototype.forEach.call(rows, function (tr) {
                    var ci = 0;
                    Array.prototype.forEach.call(tr.children, function (cell) {
                        var span = Math.max(1, parseInt(cell.getAttribute('colspan') || '1', 10));
                        var part = widths.slice(ci, ci + span).filter(function (w) { return w > 0; });
                        if (part.length) {
                            cell.setAttribute('colwidth', part.join(','));
                            // 浏览器不认 colwidth，给个内联宽度才能真的显示出来
                            cell.style.width = part.reduce(function (a, b) { return a + b; }, 0) + 'px';
                        }
                        ci += span;
                    });
                });
                break;
            }
        });

        return tpl.innerHTML;
    }

    async function convertToDoc() {
        var isWord = FILE.kind === 'docx' || !!FILE.editRaw;
        var ok = window.confirm(
            isWord
                ? 'Word 转成可编辑会重建正文：\n\n· 原格式已在上传时转成标准 .docx/.pdf\n· 文字、标题、表格、图片保留\n· 页眉页脚、分栏、文本框、精确字号行距会丢\n· 分页位置会变\n\n继续？'
                : 'PDF 只是「印刷品」，转成可编辑会重新抽文字：\n\n· 文字内容保留，按行距重新分段\n· 图片、表格线、页码页眉都会丢\n· 扫描版 PDF 抽不出文字\n\n继续？'
        );
        if (!ok) return;

        var label = convertBtn.textContent;
        convertBtn.disabled = true;
        convertBtn.textContent = '转换中…';

        try {
            var html = '';
            var wordSource = false;
            if (FILE.editRaw) {
                convertBtn.textContent = '读取 Word 转换稿…';
                var parsed = await docxToHtml(FILE.editRaw);
                html = parsed.html;
                wordSource = true;
            } else if (FILE.kind === 'docx') {
                if (!docxHtml) {
                    convertBtn.textContent = '解析 Word 正文…';
                    var parsed = await docxToHtml(FILE.raw);
                    docxHtml = parsed.html;
                }
                html = docxHtml;
                wordSource = true;
            } else {
                html = await buildPdfHtml();
            }
            if (!html) throw new Error('没有解析出正文');

            if (wordSource) {
                convertBtn.textContent = '转存图片…';
                html = await localizeImages(html);
            }

            convertBtn.textContent = '生成文档…';
            var res = await fetch(FILE.convertUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    file_id: FILE.id,
                    html: html,
                    title: FILE.title || '',
                    _csrf: FILE.csrf
                })
            });
            var data = await res.json().catch(function () { return { ok: false, error: 'HTTP ' + res.status }; });
            if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));

            window.location.href = data.url;
        } catch (err) {
            window.alert('转换失败：' + (err && err.message ? err.message : err));
            convertBtn.disabled = false;
            convertBtn.textContent = label;
        }
    }

    if (convertBtn) convertBtn.addEventListener('click', convertToDoc);

    /* ---------------- 打印 ---------------- */

    var previewBtn = document.getElementById('preview-btn');

    if (previewBtn) {
        previewBtn.addEventListener('click', function () {
            var on = document.body.classList.toggle('print-preview');
            previewBtn.textContent = on ? '退出预览' : '打印预览';
            window.scrollTo(0, 0);
        });
    }

    function beforePrint() {
        document.body.classList.add('printing-' + FILE.kind);
        if (FILE.kind === 'docx' && docxMode === 'original') {
            document.body.classList.add('printing-docx-original');
        }
    }
    function afterPrint() {
        document.body.classList.remove(
            'printing-pdf', 'printing-docx', 'printing-xlsx', 'printing-pptx',
            'printing-docx-original'
        );
    }
    window.addEventListener('afterprint', afterPrint);

    if (printBtn) {
        printBtn.addEventListener('click', function () {
            beforePrint();
            setTimeout(function () {
                window.print();
                setTimeout(afterPrint, 500);
            }, 80);
        });
    }

    /* ---------------- 缩放 ---------------- */

    document.querySelectorAll('[data-zoom]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var dir = Number(btn.dataset.zoom);
            zoom = Math.min(3, Math.max(0.5, Math.round((zoom + dir * 0.15) * 100) / 100));
            if (zoomLabel) zoomLabel.textContent = Math.round(zoom * 100) + '%';
            renderPdf();
        });
    });

    var resizeTimer = null;
    window.addEventListener('resize', function () {
        if (FILE.kind !== 'pdf' || !pdfDoc) return;
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(renderPdf, 250);
    });

    /* ---------------- 入口 ---------------- */

    (async function boot() {
        try {
            if (FILE.kind === 'pdf') {
                if (!window.pdfjsLib) throw new Error('PDF 组件没有加载成功');
                await renderPdfFlow();
            } else if (FILE.kind === 'docx') {
                if (!window.mammoth) throw new Error('Word 解析组件没有加载成功');
                if (!window.docx || !window.JSZip) throw new Error('Word 原版预览组件没有加载成功');
                await renderDocxSemantic();
            }
            // xlsx / pptx 由各自的 viewer 渲染，这里只管 PDF 与 Word
        } catch (err) {
            fail('打开失败：' + (err && err.message ? err.message : err));
        }
    })();
})();
