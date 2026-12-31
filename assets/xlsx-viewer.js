/* Excel（.xlsx）查看器：SheetJS 读单元格，自绘表格，横向 A4 打印 */
(function () {
    'use strict';

    var FILE = window.FILE || {};
    var stage = document.getElementById('stage');
    var loading = document.getElementById('loading');
    var warnEl = document.getElementById('warn');
    var printBtn = document.getElementById('print-btn');
    var tabsEl = document.getElementById('sheet-tabs');
    var pageLabel = document.getElementById('page-label');

    var MAX_ROWS = 500;     // 单表最多画 500 行，超出的给提示（避免十万行把页面拖死）
    var MAX_COLS = 60;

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

    function cellText(cell) {
        if (!cell) return '';
        // 启用 cellNF 后，百分比 / 千分位 / 日期这类格式能按原样显示
        if (cell.t === 'n' && cell.z && window.XLSX && XLSX.SSF) {
            try { return XLSX.SSF.format(cell.z, cell.v); } catch (e) { /* 格式串不认识就落到下面 */ }
        }
        if (cell.w != null && cell.w !== '') return String(cell.w);
        if (cell.v == null) return '';
        return String(cell.v);
    }

    function buildSheet(name, ws) {
        var box = document.createElement('div');
        box.className = 'xlsx-sheet';

        var head = document.createElement('div');
        head.className = 'xlsx-title';
        head.textContent = name;
        box.appendChild(head);

        var ref = ws['!ref'];
        if (!ref) {
            var empty = document.createElement('div');
            empty.className = 'xlsx-empty';
            empty.textContent = '这张工作表是空的';
            box.appendChild(empty);
            return box;
        }

        var range = XLSX.utils.decode_range(ref);
        var rowEnd = Math.min(range.e.r, range.s.r + MAX_ROWS - 1);
        var colEnd = Math.min(range.e.c, range.s.c + MAX_COLS - 1);

        // 合并单元格：锚点记 rowspan/colspan，被覆盖的格子跳过
        var anchors = {};
        var covered = {};
        (ws['!merges'] || []).forEach(function (m) {
            var r0 = m.s.r - range.s.r;
            var c0 = m.s.c - range.s.c;
            if (r0 < 0 || c0 < 0) return;
            anchors[r0 + ':' + c0] = {
                rs: Math.min(m.e.r, range.s.r + rowEnd) - m.s.r + 1,
                cs: Math.min(m.e.c, range.s.c + colEnd) - m.s.c + 1
            };
            for (var r = r0; r <= Math.min(m.e.r - range.s.r, rowEnd - range.s.r); r++) {
                for (var c = c0; c <= Math.min(m.e.c - range.s.c, colEnd - range.s.c); c++) {
                    if (r === r0 && c === c0) continue;
                    covered[r + ':' + c] = true;
                }
            }
        });

        // 列宽：优先用文件里的宽度，换算成百分比，打印时整表正好占满一页宽
        var cols = ws['!cols'] || [];
        var widths = [];
        var total = 0;
        for (var ci = range.s.c; ci <= colEnd; ci++) {
            var info = cols[ci] || {};
            var px = info.wpx || (info.wch ? Math.round(info.wch * 7 + 5) : 0);
            if (!px) {
                // 没有列宽信息：按最长内容估一个
                var longest = 4;
                for (var rr = range.s.r; rr <= Math.min(rowEnd, range.s.r + 80); rr++) {
                    var t = cellText(ws[XLSX.utils.encode_cell({ r: rr, c: ci })]);
                    longest = Math.max(longest, t.length);
                }
                px = Math.min(240, Math.max(56, longest * 8 + 12));
            }
            widths.push(px);
            total += px;
        }

        var table = document.createElement('table');
        table.className = 'xlsx-table';
        table.style.width = '100%';

        for (var r = range.s.r; r <= rowEnd; r++) {
            var tr = document.createElement('tr');
            var rh = (ws['!rows'] && ws['!rows'][r] && ws['!rows'][r].hpx) || 22;
            tr.style.height = Math.max(20, rh) + 'px';

            for (var c = range.s.c; c <= colEnd; c++) {
                var key = (r - range.s.r) + ':' + (c - range.s.c);
                if (covered[key]) continue;

                var td = document.createElement('td');
                var cell = ws[XLSX.utils.encode_cell({ r: r, c: c })];
                var text = cellText(cell);
                td.textContent = text;

                var anchor = anchors[key];
                if (anchor) {
                    if (anchor.rs > 1) td.rowSpan = Math.min(anchor.rs, rowEnd - r + 1);
                    if (anchor.cs > 1) td.colSpan = Math.min(anchor.cs, colEnd - c + 1);
                }

                var w = widths[c - range.s.c] / total * 100;
                td.style.width = w.toFixed(2) + '%';

                if (cell && cell.t === 'n') td.className = 'is-num';
                if (!text) td.className += ' is-blank';

                tr.appendChild(td);
            }
            table.appendChild(tr);
        }

        var scroll = document.createElement('div');
        scroll.className = 'xlsx-scroll';
        scroll.appendChild(table);
        box.appendChild(scroll);

        if (range.e.r > rowEnd || range.e.c > colEnd) {
            var more = document.createElement('div');
            more.className = 'xlsx-more';
            more.textContent = '只显示前 ' + (rowEnd - range.s.r + 1) + ' 行 × ' + (colEnd - range.s.c + 1)
                + ' 列（原表 ' + (range.e.r - range.s.r + 1) + ' 行 × ' + (range.e.c - range.s.c + 1) + ' 列）';
            box.appendChild(more);
        }

        return box;
    }

    async function load() {
        if (!window.XLSX) throw new Error('Excel 解析组件没有加载成功');

        var res = await fetch(FILE.raw, { credentials: 'same-origin' });
        if (!res.ok) throw new Error('读取文件失败（HTTP ' + res.status + '）');
        var buf = await res.arrayBuffer();

        var wb = XLSX.read(new Uint8Array(buf), { type: 'array', cellDates: true, cellNF: true });
        var names = wb.SheetNames || [];
        if (!names.length) throw new Error('这个工作簿里没有工作表');

        if (loading) loading.remove();
        stage.innerHTML = '';

        var frag = document.createDocumentFragment();
        names.forEach(function (name) {
            var ws = wb.Sheets[name];
            frag.appendChild(buildSheet(name, ws || {}));
        });
        stage.appendChild(frag);

        if (tabsEl) {
            tabsEl.innerHTML = '';
            names.forEach(function (name, i) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'sheet-tab' + (i === 0 ? ' is-on' : '');
                b.textContent = name;
                b.addEventListener('click', function () {
                    Array.prototype.forEach.call(tabsEl.children, function (x) { x.classList.remove('is-on'); });
                    b.classList.add('is-on');
                    var target = stage.querySelector('.xlsx-sheet:nth-child(' + (i + 1) + ')');
                    if (target) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
                tabsEl.appendChild(b);
            });
        }

        if (pageLabel) pageLabel.textContent = '共 ' + names.length + ' 张工作表';

        var hidden = 0;
        names.forEach(function (n) {
            var ref = (wb.Sheets[n] || {})['!ref'];
            if (ref && XLSX.utils.decode_range(ref).e.r - XLSX.utils.decode_range(ref).s.r + 1 > MAX_ROWS) hidden++;
        });
        if (hidden) showWarn('有 ' + hidden + ' 张表行数超过 ' + MAX_ROWS + ' 行，只画了前面这些行；完整内容请下载原件。');

        // 横向 A4：xlsx 一般比 A4 竖版宽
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
