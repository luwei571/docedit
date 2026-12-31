/* PPT（.pptx）查看器：JSZip 拆包 + 自绘幻灯片（文字 / 图片 / 纯色背景），A4 横向打印 */
(function () {
    'use strict';

    var FILE = window.FILE || {};
    var stage = document.getElementById('stage');
    var loading = document.getElementById('loading');
    var warnEl = document.getElementById('warn');
    var printBtn = document.getElementById('print-btn');
    var pageLabel = document.getElementById('page-label');

    var NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    var NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    // 幻灯片逻辑尺寸按 96 dpi 换算（1 英寸 = 96px），和字号 pt、EMU 边距保持一致
    var LOGIC_W = 1280;

    var MIME = {
        png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif',
        bmp: 'image/bmp', svg: 'image/svg+xml', webp: 'image/webp', emf: 'image/emf', wmf: 'image/wmf'
    };

    function showWarn(text) {
        if (!warnEl) return;
        if (!text) { warnEl.hidden = true; return; }
        warnEl.hidden = false;
        warnEl.textContent = text;
    }

    function fail(msg) {
        if (loading) {
            loading.className = 'viewer-loading is-error';
            loading.textContent = msg;
        }
        if (printBtn) printBtn.disabled = true;
    }

    function localName(el) {
        return (el && el.localName) ? el.localName.toLowerCase() : '';
    }

    function child(el, name) {
        if (!el) return null;
        var want = name.toLowerCase();
        for (var i = 0; i < el.children.length; i++) {
            if (localName(el.children[i]) === want) return el.children[i];
        }
        return null;
    }

    function firstNS(el, name) {
        if (!el) return null;
        var list = el.getElementsByTagNameNS('*', name);
        return list.length ? list[0] : null;
    }

    function emuToIn(v) { return (parseFloat(v) || 0) / 914400; }

    function attrId(el) {
        if (!el) return '';
        // 关系引用有 r:id（sldId、图表等）、r:embed（图片）、r:link 三种写法
        var keys = ['id', 'embed', 'link'];
        for (var i = 0; i < keys.length; i++) {
            var v = el.getAttributeNS(NS_R, keys[i]) || el.getAttribute('r:' + keys[i]);
            if (v) return v;
        }
        return '';
    }

    function parseRels(xml) {
        var out = {};
        if (!xml) return out;
        var doc = new DOMParser().parseFromString(xml, 'application/xml');
        var rels = doc.getElementsByTagNameNS('*', 'Relationship');
        for (var i = 0; i < rels.length; i++) {
            out[rels[i].getAttribute('Id')] = rels[i].getAttribute('Target');
        }
        return out;
    }

    function normalizeTarget(baseDir, target) {
        if (!target) return '';
        var t = target.replace(/\\/g, '/');
        if (t.charAt(0) === '/') return t.replace(/^\//, '');
        if (t.indexOf('../') === 0) {
            // 相对 baseDir 往上退
            var parts = baseDir.split('/').filter(Boolean);
            t.split('/').forEach(function (seg) {
                if (seg === '..') parts.pop();
                else if (seg !== '.') parts.push(seg);
            });
            return parts.join('/');
        }
        return baseDir + t;
    }

    function extOf(path) {
        var m = /\.([a-z0-9]+)$/i.exec(path || '');
        return m ? m[1].toLowerCase() : '';
    }

    async function imageData(zip, path) {
        var f = zip.file(path);
        if (!f) return '';
        var b64 = await f.async('base64');
        return 'data:' + (MIME[extOf(path)] || 'image/png') + ';base64,' + b64;
    }

    function colorFrom(fillNode) {
        if (!fillNode) return '';
        var srgb = firstNS(fillNode, 'srgbClr');
        if (srgb) {
            var v = (srgb.getAttribute('val') || '').toUpperCase();
            if (/^[0-9A-F]{6}$/.test(v)) return '#' + v;
        }
        var scheme = firstNS(fillNode, 'schemeClr');
        if (scheme) {
            // 主题色给个近似，准确值要读 theme1.xml
            var map = { dk1: '#000000', lt1: '#FFFFFF', dk2: '#44546A', lt2: '#E7E6E6', accent1: '#4472C4',
                        accent2: '#ED7D31', accent3: '#A5A5A5', accent4: '#FFC000', accent5: '#5B9BD5', accent6: '#70AD47' };
            var s = map[scheme.getAttribute('val')] || '';
            if (s) return s;
        }
        return '';
    }

    function textOf(el) {
        var ts = el.getElementsByTagNameNS(NS_A, 't');
        var out = '';
        for (var i = 0; i < ts.length; i++) out += ts[i].textContent;
        return out;
    }

    function runsHtml(p) {
        var html = '';
        for (var i = 0; i < p.children.length; i++) {
            var r = p.children[i];
            var ln = localName(r);
            if (ln !== 'r' && ln !== 'fld') continue;
            var rPr = child(r, 'rPr');
            var style = '';
            if (rPr) {
                var sz = parseInt(rPr.getAttribute('sz') || '0', 10);
                if (sz > 0) style += 'font-size:' + (sz / 100) + 'pt;';
                if (rPr.getAttribute('b') === '1') style += 'font-weight:700;';
                if (rPr.getAttribute('i') === '1') style += 'font-style:italic;';
                var u = rPr.getAttribute('u');
                if (u && u !== 'none') style += 'text-decoration:underline;';
                var fill = child(rPr, 'solidFill');
                var col = colorFrom(fill);
                if (col) style += 'color:' + col + ';';
            }
            var t = textOf(r);
            if (t === '') continue;
            html += '<span style="' + style + '">' + escapeHtml(t) + '</span>';
        }
        return html;
    }

    var ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) { return ESC[c]; });
    }

    function paragraphsHtml(txBody) {
        if (!txBody) return '';
        var out = '';
        var bodyPr = child(txBody, 'bodyPr');
        var anchor = bodyPr ? (bodyPr.getAttribute('anchor') || '') : '';
        var defaultSize = 18;

        for (var i = 0; i < txBody.children.length; i++) {
            var p = txBody.children[i];
            if (localName(p) !== 'p') continue;

            var pPr = child(p, 'pPr');
            var align = pPr ? (pPr.getAttribute('algn') || 'l') : 'l';
            var marL = pPr ? parseInt(pPr.getAttribute('marL') || '0', 10) : 0;
            var indent = pPr ? parseInt(pPr.getAttribute('indent') || '0', 10) : 0;
            var buChar = pPr ? child(pPr, 'buChar') : null;
            var bullet = buChar ? (buChar.getAttribute('char') || '•') : '';
            var css = 'margin:0;';
            if (align === 'ctr') css += 'text-align:center;';
            else if (align === 'r') css += 'text-align:right;';
            else if (align === 'just') css += 'text-align:justify;';
            if (marL > 0) css += 'padding-left:' + (emuToIn(marL) * 96).toFixed(1) + 'px;';
            if (indent < 0) css += 'text-indent:' + (emuToIn(indent) * 96).toFixed(1) + 'px;';

            var runs = runsHtml(p);
            var endRPr = child(p, 'endParaRPr');
            var baseSize = defaultSize;
            if (endRPr) {
                var esz = parseInt(endRPr.getAttribute('sz') || '0', 10);
                if (esz > 0) baseSize = esz / 100;
            }
            css += 'font-size:' + baseSize + 'pt;';

            var prefix = bullet ? '<span>' + escapeHtml(bullet) + '\u00A0</span>' : '';
            out += '<p style="' + css + '">' + (runs ? prefix + runs : '&nbsp;') + '</p>';
        }

        var justify = anchor === 'ctr' ? 'center' : (anchor === 'b' ? 'flex-end' : 'flex-start');
        return '<div style="display:flex;flex-direction:column;justify-content:' + justify + ';height:100%;width:100%;">' + out + '</div>';
    }

    function shapeBox(el, scale, slideW, defaultBox) {
        var xfrm = firstNS(el, 'xfrm');
        if (!xfrm) return defaultBox;
        var off = child(xfrm, 'off');
        var ext = child(xfrm, 'ext');
        if (!off || !ext) return defaultBox;
        var x = emuToIn(off.getAttribute('x')) * scale;
        var y = emuToIn(off.getAttribute('y')) * scale;
        var w = emuToIn(ext.getAttribute('cx')) * scale;
        var h = emuToIn(ext.getAttribute('cy')) * scale;
        if (w <= 0 || h <= 0) return defaultBox;
        return { x: x, y: y, w: Math.min(w, slideW), h: h };
    }

    async function renderSlide(zip, path, rels, cx, cy) {
        var xml = await zip.file(path).async('string');
        var doc = new DOMParser().parseFromString(xml, 'application/xml');

        var slide = document.createElement('div');
        slide.className = 'pptx-slide';
        var scale = LOGIC_W / emuToIn(cx);      // 每英寸多少像素
        var W = LOGIC_W;
        var H = Math.round(emuToIn(cy) * scale);
        slide.style.width = W + 'px';
        slide.style.height = H + 'px';

        var bgNode = firstNS(doc, 'bg');
        var bg = bgNode ? colorFrom(child(bgNode, 'bgPr')) : '';
        if (bg) slide.style.background = bg;

        var tree = firstNS(doc, 'spTree');
        if (!tree) return slide;

        // 没有 xfrm 的占位符：从上往下码放，至少别叠在一起
        var cursor = 0.5 * scale;
        var fallbackW = W - 1.2 * scale;

        var shapes = [];
        for (var i = 0; i < tree.children.length; i++) {
            var ln = localName(tree.children[i]);
            if (ln === 'sp' || ln === 'pic' || ln === 'graphicFrame' || ln === 'grpSp') shapes.push(tree.children[i]);
        }

        for (var s = 0; s < shapes.length; s++) {
            var sh = shapes[s];
            var ln2 = localName(sh);

            var defaultBox = null;
            if (!firstNS(sh, 'xfrm')) {
                var hGuess = (ln2 === 'pic' ? 2.2 : 1.0) * scale;
                defaultBox = { x: 0.6 * scale, y: cursor, w: fallbackW, h: hGuess };
                cursor += hGuess + 0.15 * scale;
            }

            if (ln2 === 'pic') {
                var blip = firstNS(sh, 'blip');
                var target = rels[attrId(blip)];
                var box = shapeBox(sh, scale, W, defaultBox || { x: 0, y: 0, w: W, h: H });
                var img = '';
                if (target) {
                    var imgPath = normalizeTarget('ppt/slides/', target);
                    img = await imageData(zip, imgPath);
                }
                var pic = document.createElement('div');
                pic.className = 'pptx-shape';
                pic.style.cssText = 'left:' + box.x + 'px;top:' + box.y + 'px;width:' + box.w + 'px;height:' + box.h + 'px;';
                if (img) {
                    pic.style.background = 'url("' + img + '") center/contain no-repeat';
                }
                slide.appendChild(pic);
                continue;
            }

            if (ln2 === 'grpSp') {
                // 组合形状：按内部各自的 xfrm 画（组坐标系的偏移暂不叠加）
                for (var g = 0; g < sh.children.length; g++) {
                    var gl = localName(sh.children[g]);
                    if (gl !== 'sp' && gl !== 'pic') continue;
                    // 复用单形状渲染：临时构造
                    var wrap = document.createElement('div');
                    wrap.appendChild(sh.children[g]);
                    // grpSp 里的 sp 直接交给 sp 分支不好递归，这里只取文字兜底
                    var txt = textOf(sh.children[g]);
                    if (txt) {
                        var gb = shapeBox(sh.children[g], scale, W, { x: 0.6 * scale, y: cursor, w: fallbackW, h: 0.8 * scale });
                        var gt = document.createElement('div');
                        gt.className = 'pptx-text';
                        gt.style.cssText = 'left:' + gb.x + 'px;top:' + gb.y + 'px;width:' + gb.w + 'px;height:' + gb.h + 'px;font-size:14pt;';
                        gt.textContent = txt;
                        slide.appendChild(gt);
                    }
                }
                continue;
            }

            // sp / graphicFrame：文字
            var txBody = firstNS(sh, 'txBody');
            if (!txBody) continue;
            var box2 = shapeBox(sh, scale, W, defaultBox || { x: 0.5 * scale, y: 0.5 * scale, w: W - scale, h: H - scale });
            var div = document.createElement('div');
            div.className = 'pptx-text';
            div.style.cssText = 'left:' + box2.x + 'px;top:' + box2.y + 'px;width:' + box2.w + 'px;height:' + box2.h + 'px;';
            var bodyPr = child(txBody, 'bodyPr');
            if (bodyPr) {
                var lIns = parseInt(bodyPr.getAttribute('lIns') || '91440', 10);
                var rIns = parseInt(bodyPr.getAttribute('rIns') || '91440', 10);
                var tIns = parseInt(bodyPr.getAttribute('tIns') || '45720', 10);
                var bIns = parseInt(bodyPr.getAttribute('bIns') || '45720', 10);
                div.style.padding = (emuToIn(tIns) * scale).toFixed(1) + 'px ' + (emuToIn(rIns) * scale).toFixed(1) + 'px '
                    + (emuToIn(bIns) * scale).toFixed(1) + 'px ' + (emuToIn(lIns) * scale).toFixed(1) + 'px';
            }
            div.innerHTML = paragraphsHtml(txBody);
            slide.appendChild(div);
        }

        return slide;
    }

    async function load() {
        if (!window.JSZip) throw new Error('PPT 解析组件没有加载成功');

        var res = await fetch(FILE.raw, { credentials: 'same-origin' });
        if (!res.ok) throw new Error('读取文件失败（HTTP ' + res.status + '）');
        var buf = await res.arrayBuffer();
        var zip = await JSZip.loadAsync(buf);

        var presFile = zip.file('ppt/presentation.xml');
        if (!presFile) throw new Error('不是有效的 .pptx（缺 ppt/presentation.xml）');
        var presXml = await presFile.async('string');
        var pres = new DOMParser().parseFromString(presXml, 'application/xml');

        var sldSz = firstNS(pres, 'sldSz');
        var cx = sldSz ? parseInt(sldSz.getAttribute('cx') || '0', 10) : 0;
        var cy = sldSz ? parseInt(sldSz.getAttribute('cy') || '0', 10) : 0;
        if (!cx || !cy) { cx = 9144000; cy = 6858000; }
        LOGIC_W = Math.round(emuToIn(cx) * 96);

        var presRels = parseRels(zip.file('ppt/_rels/presentation.xml.rels')
            ? await zip.file('ppt/_rels/presentation.xml.rels').async('string') : '');

        var sldIds = pres.getElementsByTagNameNS('*', 'sldId');
        var paths = [];
        for (var i = 0; i < sldIds.length; i++) {
            var target = presRels[attrId(sldIds[i])];
            if (target) paths.push(normalizeTarget('ppt/', target));
        }

        if (!paths.length) throw new Error('这个演示文稿里没有幻灯片');
        if (loading) loading.remove();
        stage.innerHTML = '';

        // 视口宽度要减掉滚动条与 stage 左右留白，否则最后一页会多出十几像素横向滚动
        var viewW = Math.min(stage.clientWidth || 718, document.documentElement.clientWidth || 718);
        var stageW = viewW - 40;
        var zoom = Math.min(1, stageW / LOGIC_W);

        for (var k = 0; k < paths.length; k++) {
            var dir = paths[k].replace(/[^/]+$/, '');
            var name = paths[k].replace(/^.*\//, '');
            var relPath = dir + '_rels/' + name + '.rels';
            var rels = parseRels(zip.file(relPath) ? await zip.file(relPath).async('string') : '');

            var slide = await renderSlide(zip, paths[k], rels, cx, cy);

            // 用外层 frame 承担缩放后的占位尺寸，内层用 transform 缩放，
            // 打印时把 transform 还原成 1:1 逻辑尺寸
            var frame = document.createElement('div');
            frame.className = 'pptx-frame';
            frame.style.width = Math.round(LOGIC_W * zoom) + 'px';
            frame.style.height = Math.round(emuToIn(cy) * 96 * zoom) + 'px';
            if (zoom < 1) slide.style.transform = 'scale(' + zoom.toFixed(3) + ')';
            frame.appendChild(slide);
            stage.appendChild(frame);
        }

        if (pageLabel) pageLabel.textContent = '共 ' + paths.length + ' 张幻灯片';

        // A4 横向版心约 281mm ≈ 1062px（96dpi），按此把幻灯片缩到纸宽
        document.documentElement.style.setProperty('--pptx-print-zoom', Math.min(1, 1060 / LOGIC_W).toFixed(3));

        var rule = document.createElement('style');
        rule.textContent = '@page { size: A4 landscape; margin: 8mm; }';
        document.head.appendChild(rule);
    }

    (async function boot() {
        try {
            await load();
        } catch (err) {
            fail('打开失败：' + (err && err.message ? err.message : err));
        }
    })();
})();
