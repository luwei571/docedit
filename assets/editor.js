/* 编辑器前端：TipTap 内核 + 自动保存 + 图片上传 + 分享链接 */
(function () {
    'use strict';

    var mount = document.getElementById('editor');
    var titleEl = document.getElementById('doc-title');
    var stateEl = document.getElementById('save-state');
    var stateText = document.getElementById('save-text');
    var collabEl = document.getElementById('collab-state');
    var wordCount = document.getElementById('word-count');
    var metaUpdated = document.getElementById('meta-updated');
    var toolbar = document.getElementById('toolbar');
    var formatSelect = document.getElementById('format-select');
    var imageInput = document.getElementById('image-file');
    var imageBtn = document.getElementById('image-btn');

    if (!mount || !titleEl || !window.DOC) return;
    if (!window.DocEditor) {
        mount.innerHTML = '<p style="color:#b4342c">编辑器脚本没有加载成功，请刷新页面。</p>';
        return;
    }

    var dirty = false;
    var saving = false;
    var timer = null;
    var lastSavedJson = '';
    var lastSavedTitle = titleEl.value;

    function setState(state, text) {
        if (!stateEl) return;
        stateEl.dataset.state = state;
        stateText.textContent = text;
    }

    function setCollabStatus(st) {
        if (!collabEl) return;
        var status = st && st.status ? st.status : 'connecting';
        var people = st && st.connections ? st.connections : 0;
        collabEl.dataset.state = status;
        if (status === 'connected' && st.synced) {
            collabEl.textContent = people > 1 ? ('协同 · ' + people + ' 人') : '协同已连接';
        } else if (status === 'connected') {
            collabEl.textContent = '协同同步中';
        } else if (status === 'error') {
            collabEl.textContent = '协同离线（仍可单人编辑）';
        } else if (status === 'disconnected') {
            collabEl.textContent = '协同已断开';
        } else {
            collabEl.textContent = '协同连接中';
        }
    }

    var collabCfg = window.DOC.collab ? Object.assign({}, window.DOC.collab) : null;
    // 协同地址由 PHP 按当前协议/Host 生成（生产 HTTPS 走同源 wss://host/collab），
    // 前端不再硬编码本机 8443 网关，避免部署到 Nginx 后连到用户自己电脑。

    var editor = window.DocEditor.create({
        element: mount,
        content: window.DOC.content || '',
        collab: collabCfg,
        onCollabStatus: setCollabStatus,
        onUpdate: function () {
            togglePlaceholder();
            updateCount();
            scheduleCommentMarks();
            markDirty();
        },
        onContentInit: function () {
            togglePlaceholder();
            updateCount();
            lastSavedJson = JSON.stringify(editor.getJSON());
            lastSavedTitle = titleEl.value;
            dirty = false;
            clearTimeout(timer);
            setState('saved', '已保存');
        },
        onSelection: function () {
            refreshToolbar();
        },
        uploadImage: function (file) {
            uploadImage(file);
        }
    });

    lastSavedJson = JSON.stringify(editor.getJSON());
    togglePlaceholder();
    updateCount();
    window.__docEditor = editor; // 调试用：控制台里可以直接看 getJSON()

    // 只读 / 可评论成员：正文不可改，但可以选中文字看评论
    if (!window.DOC.canEdit && editor.editor && editor.editor.setEditable) {
        editor.editor.setEditable(false);
    }

    function charCount() {
        var t = editor.getText() || '';
        return t.replace(/\s+/g, '').length;
    }

    function updateCount() {
        if (wordCount) wordCount.textContent = charCount() + ' 字';
    }

    function togglePlaceholder() {
        mount.setAttribute('data-empty', editor.isEmpty() ? '1' : '0');
    }

    function isCollabLeader() {
        // 协同模式下只让 awareness 里 clientID 最小的一个窗口负责 HTTP 保存，
        // 否则每个协作者收到远端更新都会各自整篇写一次数据库。
        if (!editor.isCollab || !editor.isCollab()) return true;
        var provider = editor.collabProvider;
        if (!provider || !provider.awareness) return true;
        try {
            var ids = [];
            provider.awareness.getStates().forEach(function (_state, clientId) { ids.push(clientId); });
            return ids.length === 0 || Math.min.apply(null, ids) === provider.awareness.clientID;
        } catch (e) {
            return true;
        }
    }

    function markDirty() {
        // 只读用户不触发保存，避免在界面上产生无意义的 403 写请求
        if (!window.DOC.canEdit) return;
        dirty = true;
        clearTimeout(timer);
        if (!isCollabLeader()) {
            // 非 leader 的本地修改已经通过 Yjs 广播给 leader；这里只显示同步状态。
            dirty = false;
            setState('saved', '协同已同步');
            return;
        }
        setState('dirty', '未保存');
        timer = setTimeout(function () { save(false); }, 2000);
    }

    function save(force) {
        if (!window.DOC.canEdit) return;
        if (!isCollabLeader()) {
            dirty = false;
            setState('saved', '协同已同步');
            return;
        }
        if (saving) {
            if (force) setTimeout(function () { save(true); }, 400);
            return;
        }

        var json = editor.getJSON();
        var jsonText = JSON.stringify(json);
        var title = titleEl.value.trim();

        if (!force && !dirty && jsonText === lastSavedJson && title === lastSavedTitle) {
            return;
        }

        saving = true;
        setState('saving', '保存中…');

        fetch(window.DOC.saveUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
                id: window.DOC.id,
                title: title,
                json: json,
                base_updated_at: window.DOC.docUpdatedAt || '',
                _csrf: window.DOC.csrf
            })
        }).then(function (res) {
            return res.json().catch(function () { return { ok: false, error: 'HTTP ' + res.status }; })
                .then(function (data) {
                    if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
                    return data;
                });
        }).then(function (data) {
            lastSavedJson = jsonText;
            lastSavedTitle = title;
            if (data.updated_at) window.DOC.docUpdatedAt = data.updated_at;
            dirty = false;
            var clock = (data.time_label || '').split(' ').pop();
            setState('saved', clock ? '已保存 ' + clock : '已保存');
            if (metaUpdated && data.time_label) {
                metaUpdated.textContent = '更新于 ' + data.time_label;
            }
            updateCount();
        }).catch(function (err) {
            setState('error', '保存失败，按 Ctrl+S 重试');
            if (window.console) console.warn('[save]', err.message);
        }).then(function () {
            saving = false;
        });
    }

    /* ---------- 工具栏 ---------- */
    var actMap = {
        undo: function () { editor.undo(); },
        redo: function () { editor.redo(); },
        bold: function () { editor.bold(); },
        italic: function () { editor.italic(); },
        underline: function () { editor.underline(); },
        strike: function () { editor.strike(); },
        highlight: function () { editor.highlight(); },
        bulletList: function () { editor.bulletList(); },
        orderedList: function () { editor.orderedList(); },
        blockquote: function () { editor.blockquote(); },
        clear: function () { editor.clearFormat(); },
        hr: function () { editor.horizontalRule(); },
        table: function () { editor.insertTable(); },
        addRow: function () { if (editor.inTable()) editor.addRowAfter(); },
        addCol: function () { if (editor.inTable()) editor.addColumnAfter(); },
        delTable: function () {
            if (!editor.inTable()) return;
            if (window.confirm('删除整个表格？表格里的内容会一起删掉。')) editor.deleteTable();
        },
        alignLeft: function () { editor.setAlign('left'); },
        alignCenter: function () { editor.setAlign('center'); },
        alignRight: function () { editor.setAlign('right'); },
        alignJustify: function () { editor.setAlign('justify'); },
        indentMore: function () { editor.indentMore(); },
        indentLess: function () { editor.indentLess(); }
    };

    if (toolbar) {
        // 防止点工具栏时编辑器失焦、选区丢失
        toolbar.addEventListener('mousedown', function (e) {
            if (e.target.closest('.tb, .tb-select')) e.preventDefault();
        });

        toolbar.addEventListener('click', function (e) {
            var btn = e.target.closest('.tb');
            if (!btn) return;
            var act = btn.dataset.act;

            if (act === 'image') {
                if (imageInput) imageInput.click();
                return;
            }

            if (act === 'link') {
                var url = window.prompt('链接地址（http:// 或 https:// 开头）', 'https://');
                if (!url) return;
                url = url.trim();
                if (!/^(mailto:|tel:|https?:\/\/)/i.test(url)) {
                    url = 'https://' + url.replace(/^\/+/, '');
                }
                editor.setLink(url);
                markDirty();
                return;
            }

            if (actMap[act]) {
                actMap[act]();
                refreshToolbar();
            }
        });
    }

    if (formatSelect) {
        formatSelect.addEventListener('change', function () {
            editor.setBlock(formatSelect.value);
            refreshToolbar();
        });
    }

    function refreshToolbar() {
        if (!editor) return;
        ['bold', 'italic', 'underline', 'strike'].forEach(function (name) {
            var btn = toolbar ? toolbar.querySelector('[data-act="' + name + '"]') : null;
            if (btn) btn.classList.toggle('active', editor.isActive(name));
        });
        ['bulletList', 'orderedList', 'blockquote', 'highlight'].forEach(function (name) {
            var node = name === 'bulletList' || name === 'orderedList' || name === 'blockquote' ? name : null;
            var btn = toolbar ? toolbar.querySelector('[data-act="' + name + '"]') : null;
            if (!btn) return;
            btn.classList.toggle('active', node ? editor.isActive(node) : editor.isActive(name));
        });

        var undoBtn = toolbar ? toolbar.querySelector('[data-act="undo"]') : null;
        if (undoBtn) undoBtn.classList.toggle('is-off', !editor.canUndo());
        var redoBtn = toolbar ? toolbar.querySelector('[data-act="redo"]') : null;
        if (redoBtn) redoBtn.classList.toggle('is-off', !editor.canRedo());

        if (formatSelect) {
            var kind = editor.blockKind();
            var value = kind === 1 ? 'h1' : kind === 2 ? 'h2' : kind === 3 ? 'h3' : kind === -1 ? 'quote' : kind === -2 ? 'code' : 'p';
            formatSelect.value = value;
        }

        var inTable = editor.inTable ? editor.inTable() : false;
        if (toolbar) {
            var tableBtns = toolbar.querySelectorAll('.tb-table');
            Array.prototype.forEach.call(tableBtns, function (b) {
                b.classList.toggle('is-off', !inTable);
            });

            var align = editor.currentAlign ? editor.currentAlign() : '';
            [['alignLeft', 'left'], ['alignCenter', 'center'], ['alignRight', 'right'], ['alignJustify', 'justify']].forEach(function (pair) {
                var b = toolbar.querySelector('[data-act="' + pair[0] + '"]');
                if (b) b.classList.toggle('active', align === pair[1]);
            });

            var indent = editor.currentIndent ? editor.currentIndent() : 0;
            var lessBtn = toolbar.querySelector('[data-act="indentLess"]');
            if (lessBtn) lessBtn.classList.toggle('is-off', !(indent > 0));
            var moreBtn = toolbar.querySelector('[data-act="indentMore"]');
            if (moreBtn) moreBtn.classList.toggle('is-off', indent >= 6);
        }
    }

    /* ---------- 图片上传 ---------- */
    function insertImage(url) {
        editor.insertImage(url, '');
        markDirty();
    }

    function uploadImage(file) {
        if (!file) return;
        if (!/^image\/(jpeg|png|gif|webp)$/i.test(file.type)) {
            window.alert('只支持 JPG / PNG / GIF / WebP 图片');
            return;
        }
        if (file.size > (Number(window.DOC.imageMaxMb) || 5) * 1024 * 1024) {
            window.alert('图片不能超过 ' + (Number(window.DOC.imageMaxMb) || 5) + 'MB');
            return;
        }

        var fd = new FormData();
        fd.append('file', file);
        fd.append('_csrf', window.DOC.csrf);

        var label = imageBtn ? imageBtn.textContent : '';
        if (imageBtn) {
            imageBtn.disabled = true;
            imageBtn.textContent = '上传中…';
        }

        fetch(window.DOC.uploadUrl, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin'
        }).then(function (res) {
            return res.json().catch(function () { return { ok: false, error: 'HTTP ' + res.status }; })
                .then(function (data) {
                    if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
                    return data;
                });
        }).then(function (data) {
            insertImage(data.url);
            var saved = '';
            if (data.bytes_before && data.bytes_after && data.bytes_before > data.bytes_after) {
                saved = ' · 压缩 ' + Math.round((1 - data.bytes_after / data.bytes_before) * 100) + '%';
            }
            setState('saved', '图片已插入' + saved);
        }).catch(function (err) {
            window.alert('图片上传失败：' + err.message);
        }).then(function () {
            if (imageBtn) {
                imageBtn.disabled = false;
                imageBtn.textContent = label;
            }
            if (imageInput) imageInput.value = '';
        });
    }

    if (imageInput) {
        imageInput.addEventListener('change', function () {
            uploadImage(this.files && this.files[0]);
        });
    }

    /* ---------- 标题与快捷键 ---------- */
    titleEl.addEventListener('input', function () {
        markDirty();
    });

    titleEl.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            editor.focus();
        }
    });

    document.addEventListener('keydown', function (e) {
        var meta = e.ctrlKey || e.metaKey;
        if (!meta) return;
        if (e.key === 's' || e.key === 'S') {
            e.preventDefault();
            save(true);
        }
        if (e.key === 'k' || e.key === 'K') {
            e.preventDefault();
            var btn = toolbar ? toolbar.querySelector('[data-act="link"]') : null;
            if (btn) btn.click();
        }
    });

    window.addEventListener('beforeunload', function (e) {
        if (dirty) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden' && dirty) save(false);
    });

    /* ---------- 分享（多条链接） ---------- */
    var shareBtn = document.getElementById('share-btn');
    var modal = document.getElementById('share-modal');
    var shareList = document.getElementById('share-list');
    var shareNew = document.getElementById('share-new');
    var shareForm = document.getElementById('share-form');
    var shareTip = document.getElementById('share-tip');
    var shareClose = document.getElementById('share-close');

    var shareLinks = window.DOC.shareLinks || [];

    function openShare() {
        if (!modal) return;
        modal.hidden = false;
        loadLinks();
    }

    function closeShare() {
        if (modal) modal.hidden = true;
    }

    function postShare(payload) {
        return fetch(window.DOC.shareUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(Object.assign({ id: window.DOC.id, _csrf: window.DOC.csrf }, payload))
        }).then(function (res) {
            return res.json().catch(function () { return { ok: false, error: 'HTTP ' + res.status }; })
                .then(function (data) {
                    if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
                    return data;
                });
        });
    }

    function loadLinks() {
        postShare({ action: 'list' }).then(function (data) {
            shareLinks = data.links || [];
            renderLinks();
        }).catch(function (err) {
            if (shareTip) shareTip.textContent = '读取分享链接失败：' + err.message;
        });
    }

    function copyText(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text);
        }
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
        return Promise.resolve();
    }

    function metaText(l) {
        var bits = [l.status_label];
        if (l.role_label) bits.push(l.role_label);
        bits.push('已查看 ' + l.views + (l.max_views ? ' / ' + l.max_views : '') + ' 次');
        if (l.expires_at) bits.push(String(l.expires_at).slice(0, 16) + ' 到期');
        if (l.has_password) bits.push('有密码');
        return bits.join(' · ');
    }

    function renderLinks() {
        if (!shareList) return;
        shareList.innerHTML = '';
        if (shareBtn) {
            shareBtn.classList.toggle('is-on', shareLinks.some(function (l) { return l.status === 'active'; }));
        }

        if (!shareLinks.length) {
            var empty = document.createElement('p');
            empty.className = 'share-empty';
            empty.textContent = '还没有分享链接，点下面新建一条。';
            shareList.appendChild(empty);
            return;
        }

        shareLinks.forEach(function (l) {
            var item = document.createElement('div');
            item.className = 'share-item' + (l.status === 'active' ? '' : ' is-dead');

            var head = document.createElement('div');
            head.className = 'share-item-head';
            var name = document.createElement('strong');
            name.textContent = l.label || '未命名链接';
            var meta = document.createElement('span');
            meta.className = 'share-item-meta';
            meta.textContent = metaText(l);
            head.appendChild(name);
            head.appendChild(meta);
            item.appendChild(head);

            var row = document.createElement('div');
            row.className = 'share-row';
            var input = document.createElement('input');
            input.readOnly = true;
            input.value = l.url;
            input.setAttribute('aria-label', '分享链接');
            row.appendChild(input);
            item.appendChild(row);

            var qrBox = null;
            function toggleQr() {
                if (l.status !== 'active') return;
                var justCreated = false;
                if (!qrBox) {
                    justCreated = true;
                    qrBox = document.createElement('div');
                    qrBox.className = 'share-qr';
                    if (window.DocQr && window.DocQr.makeSvg) {
                        try {
                            qrBox.innerHTML = window.DocQr.makeSvg(l.url, 4, 8);
                        } catch (e) {
                            var err = document.createElement('span');
                            err.className = 'share-qr-error';
                            err.textContent = '二维码生成失败，请直接复制链接。';
                            qrBox.appendChild(err);
                        }
                    } else {
                        var noLib = document.createElement('span');
                        noLib.className = 'share-qr-error';
                        noLib.textContent = '二维码组件未加载，请刷新页面或直接复制链接。';
                        qrBox.appendChild(noLib);
                    }
                    var tip = document.createElement('small');
                    tip.textContent = '扫码打开「' + (l.label || '分享链接') + '」';
                    qrBox.appendChild(tip);
                    item.insertBefore(qrBox, foot);
                }
                qrBox.hidden = justCreated ? false : !qrBox.hidden;
                qrBtn.textContent = qrBox.hidden ? '二维码' : '收起二维码';
            }
            var qrBtn = document.createElement('button');
            qrBtn.type = 'button';
            qrBtn.className = 'btn btn-ghost btn-sm';
            qrBtn.textContent = '二维码';
            qrBtn.addEventListener('click', toggleQr);

            var foot = document.createElement('div');
            foot.className = 'share-item-foot';

            if (l.status === 'active') {
                var copy = document.createElement('button');
                copy.type = 'button';
                copy.className = 'btn btn-ghost btn-sm';
                copy.textContent = '复制链接';
                copy.addEventListener('click', function () {
                    copyText(l.url).then(function () {
                        if (shareTip) shareTip.textContent = '链接已复制。';
                        input.select();
                    }, function () {
                        input.select();
                    });
                });
                foot.appendChild(copy);
                if (l.status === 'active') {
                    foot.appendChild(qrBtn);
                }
            }

            if (l.status === 'active' || l.status === 'exhausted' || l.status === 'expired') {
                var revoke = document.createElement('button');
                revoke.type = 'button';
                revoke.className = 'linkish linkish-danger';
                revoke.textContent = l.status === 'active' ? '吊销' : '删除记录';
                revoke.addEventListener('click', function () {
                    if (!window.confirm('吊销后这条链接立刻失效，确定吗？')) return;
                    postShare({ action: 'revoke', link_id: l.id }).then(function (data) {
                        shareLinks = data.links || [];
                        renderLinks();
                        if (shareTip) shareTip.textContent = '链接已吊销。';
                    }).catch(function (err) {
                        if (shareTip) shareTip.textContent = '操作失败：' + err.message;
                    });
                });
                foot.appendChild(revoke);
            }

            item.appendChild(foot);
            shareList.appendChild(item);
        });
    }

    if (shareNew && shareForm) {
        shareNew.addEventListener('click', function () {
            shareForm.hidden = !shareForm.hidden;
            if (!shareForm.hidden) {
                var first = shareForm.querySelector('[name="label"]');
                if (first) first.focus();
            }
        });
    }

    if (shareForm) {
        shareForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var fd = new FormData(shareForm);
            var submit = document.getElementById('share-create-submit');
            if (submit) submit.disabled = true;
            if (shareTip) shareTip.textContent = '正在生成…';

            postShare({
                action: 'create',
                label: fd.get('label') || '',
                role: fd.get('role') || 'view',
                days: parseInt(fd.get('days') || '7', 10),
                max_views: parseInt(fd.get('max_views') || '0', 10),
                password: fd.get('password') || ''
            }).then(function (data) {
                shareLinks = data.links || [];
                renderLinks();
                shareForm.reset();
                shareForm.hidden = true;
                if (shareTip) shareTip.textContent = '新链接已生成，点「复制链接」发给对方。';
            }).catch(function (err) {
                if (shareTip) shareTip.textContent = '生成失败：' + err.message;
            }).then(function () {
                if (submit) submit.disabled = false;
            });
        });
    }

    if (shareBtn) shareBtn.addEventListener('click', openShare);
    if (shareClose) shareClose.addEventListener('click', closeShare);
    if (modal) {
        modal.addEventListener('click', function (e) {
            if (e.target.hasAttribute('data-close-share')) closeShare();
        });
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal && !modal.hidden) closeShare();
    });

    /* ---------- 导出 Word ---------- */
    var exportBtn = document.getElementById('export-btn');
    var tplToggle = document.getElementById('export-tpl');

    if (exportBtn) {
        exportBtn.addEventListener('click', function () {
            var label = exportBtn.textContent;
            var title = (titleEl.value.trim() || '未命名文档');
            exportBtn.disabled = true;
            exportBtn.textContent = '导出中…';

            fetch(window.DOC.exportUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    id: window.DOC.id,
                    title: title,
                    json: editor.getJSON(),
                    source_file_id: window.DOC.sourceFileId || 0,
                    tpl: tplToggle ? tplToggle.checked : false,
                    _csrf: window.DOC.csrf
                })
            }).then(function (res) {
                if (!res.ok) {
                    return res.text().then(function (t) {
                        throw new Error((t || '').slice(0, 200) || ('HTTP ' + res.status));
                    });
                }
                return res.blob();
            }).then(function (blob) {
                var name = title.replace(/[\\/:*?"<>|]/g, '').trim().slice(0, 60) || '未命名文档';
                var a = document.createElement('a');
                var url = URL.createObjectURL(blob);
                a.href = url;
                a.download = name + '.docx';
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(function () { URL.revokeObjectURL(url); }, 3000);
                setState('saved', '已导出 .docx');
            }).catch(function (err) {
                window.alert('导出失败：' + err.message);
            }).then(function () {
                exportBtn.disabled = false;
                exportBtn.textContent = label;
            });
        });
    }

    /* ---------- 导出 Markdown ---------- */
    var exportMdBtn = document.getElementById('export-md-btn');
    if (exportMdBtn) {
        exportMdBtn.addEventListener('click', function () {
            var label = exportMdBtn.textContent;
            var title = (titleEl.value.trim() || '未命名文档');
            exportMdBtn.disabled = true;
            exportMdBtn.textContent = '导出中…';

            fetch(window.DOC.exportMdUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    id: window.DOC.id,
                    title: title,
                    json: editor.getJSON(),
                    _csrf: window.DOC.csrf
                })
            }).then(function (res) {
                if (!res.ok) {
                    return res.text().then(function (t) {
                        throw new Error((t || '').slice(0, 200) || ('HTTP ' + res.status));
                    });
                }
                return res.blob();
            }).then(function (blob) {
                var name = title.replace(/[\\/:*?"<>|]/g, '').trim().slice(0, 60) || '未命名文档';
                var a = document.createElement('a');
                var url = URL.createObjectURL(blob);
                a.href = url;
                a.download = name + '.md';
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(function () { URL.revokeObjectURL(url); }, 3000);
                setState('saved', '已导出 Markdown');
            }).catch(function (err) {
                window.alert('导出失败：' + err.message);
            }).then(function () {
                exportMdBtn.disabled = false;
                exportMdBtn.textContent = label;
            });
        });
    }

    /* ---------- 通用 JSON 接口 ---------- */
    function postJson(url, payload) {
        return fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(Object.assign({ id: window.DOC.id, _csrf: window.DOC.csrf }, payload))
        }).then(function (res) {
            return res.json().catch(function () { return { ok: false, error: 'HTTP ' + res.status }; })
                .then(function (data) {
                    if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
                    return data;
                });
        });
    }

    function blockSnapshotAt(pos) {
        if (!editor || !editor.editor) return null;
        var doc = editor.editor.state.doc;
        var chosen = null;
        var last = null;
        doc.forEach(function (node, offset, index) {
            var from = offset;
            var to = offset + node.nodeSize;
            var info = {
                index: index,
                nodeFrom: from,
                nodeTo: to,
                from: from + 1,
                to: Math.max(from + 1, to - 1),
                text: String(node.textContent || '').replace(/\s+/g, ' ').trim()
            };
            last = info;
            if (pos >= from && pos < to) {
                chosen = info;
            }
        });
        return chosen || last;
    }

    function paragraphSnapshot() {
        if (!editor || !editor.editor) return null;
        var sel = editor.editor.state.selection;
        if (!sel) return null;
        var block = blockSnapshotAt(sel.from);
        if (!block) return null;
        return {
            block: block.index,
            block_text: block.text.slice(0, 200),
            from: block.from,
            to: block.to
        };
    }

    function selectionSnapshot() {
        if (!editor || !editor.editor) return null;
        var sel = editor.editor.state.selection;
        if (!sel || sel.empty) return null;
        var quote = '';
        try {
            quote = editor.editor.state.doc.textBetween(sel.from, sel.to, ' ').trim();
        } catch (e) { quote = ''; }
        if (!quote) return null;
        var block = blockSnapshotAt(sel.from);
        return {
            from: sel.from,
            to: sel.to,
            quote: quote.slice(0, 200),
            block: block ? block.index : null,
            block_text: block ? block.text.slice(0, 200) : ''
        };
    }

    /* ---------- 侧栏：大纲 / 评论 ---------- */
    var outlinePanel = document.getElementById('outline-panel');
    var outlineList = document.getElementById('outline-list');
    var outlineEmpty = document.getElementById('outline-empty');
    var outlineToggle = document.getElementById('outline-toggle');
    var commentPanel = document.getElementById('comment-panel');
    var commentsToggle = document.getElementById('comments-toggle');
    var commentCountEl = document.getElementById('comment-count');

    function setPanel(name, open) {
        if (name === 'outline' && outlinePanel) outlinePanel.hidden = !open;
        if (name === 'comments' && commentPanel) commentPanel.hidden = !open;
        if (name === 'outline' && outlineToggle) outlineToggle.classList.toggle('is-on', open);
        if (name === 'comments' && commentsToggle) commentsToggle.classList.toggle('is-on', open);
    }

    function closePanels() {
        setPanel('outline', false);
        setPanel('comments', false);
    }

    if (outlineToggle) {
        outlineToggle.addEventListener('click', function () {
            var open = outlinePanel ? outlinePanel.hidden : false;
            closePanels();
            setPanel('outline', open);
            if (open) buildOutline();
        });
    }
    if (commentsToggle) {
        commentsToggle.addEventListener('click', function () {
            var open = commentPanel ? commentPanel.hidden : false;
            closePanels();
            setPanel('comments', open);
            if (open) {
                if (window.DOC.canComment) capturePendingSelection();
                loadComments();
            }
        });
    }
    Array.prototype.forEach.call(document.querySelectorAll('[data-close-panel]'), function (btn) {
        btn.addEventListener('click', function () {
            setPanel(btn.dataset.closePanel, false);
        });
    });

    /* ---------- 文档大纲 ---------- */
    function outlineText(node) {
        if (!node) return '';
        if (node.type === 'text') return node.text || '';
        var out = '';
        (node.content || []).forEach(function (n) { out += outlineText(n); });
        return out;
    }

    var outlineItems = [];
    function buildOutline() {
        if (!outlineList) return;
        outlineItems = [];
        var json = editor.getJSON();
        (json.content || []).forEach(function (node, index) {
            if (node.type === 'heading') {
                var level = (node.attrs && node.attrs.level) || 1;
                var text = outlineText(node).trim();
                if (text) outlineItems.push({ index: index, level: level, text: text });
            }
        });
        outlineList.innerHTML = '';
        var domHeads = editor.editor.view.dom.querySelectorAll('h1,h2,h3,h4');
        outlineItems.forEach(function (item, i) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'outline-item outline-lv' + item.level;
            btn.textContent = item.text;
            btn.addEventListener('click', function () {
                var el = domHeads[i];
                if (el) {
                    var pos = 0;
                    try { pos = editor.editor.view.posAtDOM(el, 0); } catch (e) { pos = 0; }
                    editor.editor.commands.setTextSelection(pos);
                    editor.editor.commands.focus();
                    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            });
            outlineList.appendChild(btn);
        });
        if (outlineEmpty) outlineEmpty.hidden = outlineItems.length > 0;
    }

    /* ---------- 评论 ---------- */
    var commentListEl = document.getElementById('comment-list');
    var commentEmpty = document.getElementById('comment-empty');
    var commentForm = document.getElementById('comment-form');
    var commentBody = document.getElementById('comment-body');
    var commentTip = document.getElementById('comment-tip');
    var composerQuote = document.getElementById('composer-quote');
    var composerQuoteText = document.getElementById('composer-quote-text');
    var composerClearQuote = document.getElementById('composer-clear-quote');
    var pendingAnchor = null;
    var allComments = [];
    var replyTo = 0;
    var commentMarkTimer = null;

    function normalizedBlockText(text) {
        return String(text || '').replace(/\s+/g, '').replace(/[\u200b-\u200d\ufeff]/g, '').slice(0, 48);
    }

    function blockAt(index) {
        if (!editor || !editor.editor) return null;
        var doc = editor.editor.state.doc;
        var hit = null;
        doc.forEach(function (node, offset, idx) {
            if (idx === index) {
                hit = {
                    index: idx,
                    nodeFrom: offset,
                    nodeTo: offset + node.nodeSize,
                    from: offset + 1,
                    to: Math.max(offset + 1, offset + node.nodeSize - 1),
                    text: String(node.textContent || '').replace(/\s+/g, ' ').trim()
                };
            }
        });
        return hit;
    }

    /** 评论的段落回退：先按块序号，再按创建时块文本，最后按引文找所在块 */
    function resolveCommentBlock(c) {
        if (!editor || !editor.editor || !c) return null;
        var wanted = normalizedBlockText(c.anchor_block_text);
        var quoteKey = normalizedBlockText(c.quote);
        var hint = typeof c.anchor_block === 'number' ? c.anchor_block : parseInt(c.anchor_block, 10);
        if (isFinite(hint) && hint >= 0) {
            var atIndex = blockAt(hint);
            if (atIndex) {
                var atKey = normalizedBlockText(atIndex.text);
                if (!wanted || atKey.indexOf(wanted.slice(0, 16)) >= 0 || (quoteKey && atKey.indexOf(quoteKey.slice(0, 16)) >= 0)) {
                    return atIndex;
                }
            }
        }
        var found = null;
        editor.editor.state.doc.forEach(function (node, offset, idx) {
            if (found) return;
            var text = String(node.textContent || '').replace(/\s+/g, ' ').trim();
            var key = normalizedBlockText(text);
            if ((wanted && key.indexOf(wanted.slice(0, 16)) >= 0) || (quoteKey && key.indexOf(quoteKey.slice(0, 16)) >= 0)) {
                found = {
                    index: idx,
                    nodeFrom: offset,
                    nodeTo: offset + node.nodeSize,
                    from: offset + 1,
                    to: Math.max(offset + 1, offset + node.nodeSize - 1),
                    text: text
                };
            }
        });
        return found;
    }

    function blockDom(block) {
        if (!block || !editor || !editor.editor) return null;
        var dom = editor.editor.view.nodeDOM(block.nodeFrom);
        if (dom && dom.nodeType !== 1) dom = dom.parentElement;
        return dom && dom.nodeType === 1 ? dom : null;
    }

    function flashCommentBlock(block) {
        var dom = blockDom(block);
        if (!dom) return;
        dom.classList.remove('comment-anchor-active');
        // 重新触发一次动画
        void dom.offsetWidth;
        dom.classList.add('comment-anchor-active');
        if (dom.scrollIntoView) dom.scrollIntoView({ behavior: 'smooth', block: 'center' });
        window.setTimeout(function () { dom.classList.remove('comment-anchor-active'); }, 2100);
    }

    function clearCommentMarks() {
        if (!editor || !editor.editor) return;
        var pm = editor.editor.view.dom;
        if (!pm) return;
        Array.prototype.forEach.call(pm.querySelectorAll('.has-open-comment'), function (el) {
            el.classList.remove('has-open-comment');
        });
    }

    /** 未解决评论在正文左侧留一条浅色标记；块被挪动后按块文本重新找 */
    function markCommentBlocks() {
        clearCommentMarks();
        if (!editor || !editor.editor || !window.DOC.canComment) return;
        var seen = {};
        allComments.forEach(function (c) {
            if (c.parent_id || c.resolved || c.anchor_block === null || c.anchor_block === undefined) return;
            var block = resolveCommentBlock(c);
            if (!block || seen[block.index]) return;
            var dom = blockDom(block);
            if (!dom) return;
            dom.classList.add('has-open-comment');
            seen[block.index] = true;
        });
    }

    function scheduleCommentMarks() {
        window.clearTimeout(commentMarkTimer);
        commentMarkTimer = window.setTimeout(markCommentBlocks, 500);
    }

    function capturePendingSelection() {
        var snap = selectionSnapshot();
        if (snap) {
            pendingAnchor = snap;
            if (composerQuote) composerQuote.hidden = false;
            if (composerQuoteText) composerQuoteText.textContent = '选中：' + snap.quote;
            replyTo = 0;
        }
    }

    function clearPendingSelection() {
        pendingAnchor = null;
        replyTo = 0;
        if (composerQuote) composerQuote.hidden = true;
        if (composerQuoteText) composerQuoteText.textContent = '';
    }

    if (composerClearQuote) composerClearQuote.addEventListener('click', clearPendingSelection);

    function mentionNodes(text) {
        var frag = document.createDocumentFragment();
        var re = /@([A-Za-z0-9_\u4e00-\u9fa5.-]{1,20})/g;
        var last = 0, m;
        while ((m = re.exec(text)) !== null) {
            if (m.index > last) frag.appendChild(document.createTextNode(text.slice(last, m.index)));
            var span = document.createElement('span');
            span.className = 'mention';
            span.textContent = m[0];
            frag.appendChild(span);
            last = m.index + m[0].length;
        }
        if (last < text.length) frag.appendChild(document.createTextNode(text.slice(last)));
        return frag;
    }

    function locateComment(c) {
        if (!c) return;
        var block = resolveCommentBlock(c);
        var from = c.anchor_from, to = c.anchor_to;
        var size = editor.editor.state.doc.content.size;
        var hasQuote = !!(c.quote && String(c.quote).trim());

        // 1. 字符位置还在，并且落在同一个块里、原文还能对上，就直接用。
        // 段落锚点没有引文，不能只信旧偏移；解析到块后直接用整段范围。
        if (typeof from === 'number' && typeof to === 'number' && from >= 0 && to <= size && to > from) {
            var current = editor.editor.state.doc.textBetween(from, to, ' ');
            if (hasQuote && current.indexOf(c.quote.slice(0, 20)) === -1) { from = null; }
            if (!hasQuote && !block) { from = null; }
            if (block && (from < block.from || to > block.to + 1)) {
                from = null;
            } else if (block && !hasQuote) {
                from = block.from;
                to = block.to;
            }
        }

        // 2. 字符位置漂了，按引文在全文找
        if (typeof from !== 'number' || from < 0 || from >= size) {
            var found = findTextRange(c.quote || '');
            if (found) { from = found.from; to = found.to; }
        }

        // 3. 引文也找不到，但段落块还在：定位到整段并高亮
        if ((typeof from !== 'number' || from < 0) && block) {
            from = block.from;
            to = block.to;
        }

        if (typeof from !== 'number' || from < 0) {
            if (commentTip) commentTip.textContent = '这段原文和所在段落都已改动，找不到原位置了。';
            return;
        }

        editor.editor.commands.setTextSelection({ from: from, to: to });
        editor.editor.commands.focus();
        if (block) {
            flashCommentBlock(block);
        } else {
            var dom = editor.editor.view.domAtPos(from);
            var el = dom && dom.node ? (dom.node.nodeType === 1 ? dom.node : dom.node.parentElement) : null;
            if (el && el.scrollIntoView) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }

    function commentCard(c, isReply) {
        var card = document.createElement('div');
        card.className = 'comment-item' + (c.resolved ? ' is-resolved' : '') + (isReply ? ' is-reply' : '');
        card.dataset.commentId = String(c.id);
        var head = document.createElement('div');
        head.className = 'comment-head';
        var author = document.createElement('strong');
        author.textContent = c.author;
        var time = document.createElement('span');
        time.className = 'comment-time';
        time.textContent = (c.time_label || '') + (c.guest ? ' · 访客' : '');
        head.appendChild(author);
        head.appendChild(time);
        if (c.resolved) {
            var badge = document.createElement('span');
            badge.className = 'comment-resolved';
            badge.textContent = '已解决';
            head.appendChild(badge);
        }
        if (c.visibility === 'public') {
            var pub = document.createElement('span');
            pub.className = 'comment-public';
            pub.textContent = '公开';
            pub.title = '这条评论会显示在可评论分享页';
            head.appendChild(pub);
        }
        card.appendChild(head);

        if (c.quote || c.anchor_block !== null && c.anchor_block !== undefined) {
            var quoteBtn = document.createElement('button');
            quoteBtn.type = 'button';
            quoteBtn.className = 'comment-quote';
            if (c.anchor_block !== null && c.anchor_block !== undefined) {
                var blockTag = document.createElement('span');
                blockTag.className = 'comment-block-tag';
                blockTag.textContent = '第 ' + (c.anchor_block + 1) + ' 段';
                quoteBtn.appendChild(blockTag);
            }
            if (c.quote) {
                quoteBtn.appendChild(document.createTextNode('“' + c.quote + '”'));
            } else {
                quoteBtn.appendChild(document.createTextNode('定位到这一段'));
            }
            quoteBtn.title = '回到原文段落';
            quoteBtn.addEventListener('click', function () { locateComment(c); });
            card.appendChild(quoteBtn);
        }

        var body = document.createElement('div');
        body.className = 'comment-body-text';
        body.appendChild(mentionNodes(c.body));
        card.appendChild(body);

        var foot = document.createElement('div');
        foot.className = 'comment-actions';
        if (window.DOC.canComment && !isReply) {
            var reply = document.createElement('button');
            reply.type = 'button';
            reply.className = 'linkish';
            reply.textContent = '回复';
            reply.addEventListener('click', function () {
                replyTo = c.id;
                if (composerQuote) composerQuote.hidden = false;
                if (composerQuoteText) composerQuoteText.textContent = '回复 ' + c.author;
                if (commentBody) commentBody.focus();
            });
            foot.appendChild(reply);
        }
        var canModerate = window.DOC.canManage || (c.user_id && c.user_id === window.DOC.currentUserId);
        if (canModerate) {
            if (window.DOC.canManage && !isReply) {
                var vis = document.createElement('button');
                vis.type = 'button';
                vis.className = 'linkish';
                vis.textContent = c.visibility === 'public' ? '收回公开' : '公开到分享页';
                vis.addEventListener('click', function () {
                    postJson(window.DOC.commentsUrl, {
                        action: 'visibility',
                        comment_id: c.id,
                        visibility: c.visibility === 'public' ? 'internal' : 'public'
                    }).then(loadComments).catch(function (err) {
                        if (commentTip) commentTip.textContent = err.message;
                    });
                });
                foot.appendChild(vis);
            }
            var resolve = document.createElement('button');            resolve.type = 'button';
            resolve.className = 'linkish';
            resolve.textContent = c.resolved ? '重新打开' : '解决';
            resolve.addEventListener('click', function () {
                postJson(window.DOC.commentsUrl, {
                    action: c.resolved ? 'reopen' : 'resolve',
                    comment_id: c.id
                }).then(loadComments).catch(function (err) {
                    if (commentTip) commentTip.textContent = err.message;
                });
            });
            foot.appendChild(resolve);

            var del = document.createElement('button');
            del.type = 'button';
            del.className = 'linkish linkish-danger';
            del.textContent = '删除';
            del.addEventListener('click', function () {
                if (!window.confirm('删除这条评论？它的回复也会一起删除。')) return;
                postJson(window.DOC.commentsUrl, { action: 'delete', comment_id: c.id })
                    .then(loadComments).catch(function (err) {
                        if (commentTip) commentTip.textContent = err.message;
                    });
            });
            foot.appendChild(del);
        }
        if (foot.children.length) card.appendChild(foot);
        return card;
    }

    function renderComments() {
        if (!commentListEl) return;
        var unresolved = allComments.filter(function (c) { return !c.parent_id && !c.resolved; });
        var resolved = allComments.filter(function (c) { return !c.parent_id && c.resolved; });
        commentListEl.innerHTML = '';
        var roots = unresolved.concat(resolved);
        roots.forEach(function (root) {
            commentListEl.appendChild(commentCard(root, false));
            allComments.filter(function (c) { return c.parent_id === root.id; }).forEach(function (child) {
                commentListEl.appendChild(commentCard(child, true));
            });
        });
        if (commentEmpty) commentEmpty.hidden = roots.length > 0;
        if (commentCountEl) commentCountEl.textContent = unresolved.length;
        commentsToggle && commentsToggle.classList.toggle('has-comments', unresolved.length > 0);
    }

    function loadComments() {
        return postJson(window.DOC.commentsUrl, { action: 'list' }).then(function (data) {
            allComments = data.comments || [];
            renderComments();
            markCommentBlocks();
        }).catch(function (err) {
            if (commentTip) commentTip.textContent = '读取评论失败：' + err.message;
        });
    }

    if (commentForm) {
        commentForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var body = commentBody ? commentBody.value.trim() : '';
            if (!body) return;
            var payload = {
                action: 'add',
                body: body,
                parent_id: replyTo || 0
            };
            if (pendingAnchor) {
                payload.quote = pendingAnchor.quote;
                payload.anchor_from = pendingAnchor.from;
                payload.anchor_to = pendingAnchor.to;
                payload.anchor_block = pendingAnchor.block;
                payload.anchor_block_text = pendingAnchor.block_text || '';
            } else if (!replyTo) {
                // 没有选中文字时，默认锚定光标所在段落
                var para = paragraphSnapshot();
                if (para) {
                    payload.anchor_from = para.from;
                    payload.anchor_to = para.to;
                    payload.anchor_block = para.block;
                    payload.anchor_block_text = para.block_text || '';
                }
            }
            postJson(window.DOC.commentsUrl, payload).then(function (data) {
                if (commentBody) commentBody.value = '';
                clearPendingSelection();
                var note = '';
                if (data.result && data.result.notified && data.result.notified.length) {
                    note = '评论已发表，已提醒 ' + data.result.notified.length + ' 人。';
                } else {
                    note = '评论已发表。';
                }
                if (data.result && data.result.ignored && data.result.ignored.length) {
                    note += ' ' + data.result.ignored.join('、') + ' 不在文档成员中，未发送提醒。';
                }
                if (commentTip) commentTip.textContent = note;
                return loadComments();
            }).catch(function (err) {
                if (commentTip) commentTip.textContent = '发表失败：' + err.message;
            });
        });
    }

    /* ---------- 成员管理 ---------- */
    var membersBtn = document.getElementById('members-btn');
    var membersModal = document.getElementById('members-modal');
    var memberListEl = document.getElementById('member-list');
    var memberForm = document.getElementById('member-form');
    var memberTip = document.getElementById('member-tip');
    var membersClose = document.getElementById('members-close');

    function roleLabel(role) {
        return role === 'editor' ? '可编辑' : role === 'commenter' ? '可评论' : '只读';
    }

    function renderMembers(members) {
        if (!memberListEl) return;
        memberListEl.innerHTML = '';
        if (!members || !members.length) {
            var empty = document.createElement('p');
            empty.className = 'member-empty';
            empty.textContent = '还没有其他成员。邀请一个站内账号，就能一起看或一起写。';
            memberListEl.appendChild(empty);
            return;
        }
        members.forEach(function (m) {
            var row = document.createElement('div');
            row.className = 'member-row';
            var name = document.createElement('strong');
            name.textContent = m.username;
            var sel = document.createElement('select');
            ['viewer', 'commenter', 'editor'].forEach(function (role) {
                var opt = document.createElement('option');
                opt.value = role;
                opt.textContent = roleLabel(role);
                if (m.role === role) opt.selected = true;
                sel.appendChild(opt);
            });
            sel.addEventListener('change', function () {
                postJson(window.DOC.membersUrl, { action: 'add', username: m.username, role: sel.value })
                    .then(function (data) {
                        if (memberTip) memberTip.textContent = '角色已更新。';
                        renderMembers(data.members);
                    }).catch(function (err) {
                        if (memberTip) memberTip.textContent = err.message;
                        sel.value = m.role;
                    });
            });
            var del = document.createElement('button');
            del.type = 'button';
            del.className = 'icon-btn';
            del.title = '移除成员';
            del.textContent = '✕';
            del.addEventListener('click', function () {
                if (!window.confirm('把 ' + m.username + ' 移出这篇文档？')) return;
                postJson(window.DOC.membersUrl, { action: 'remove', member_id: m.id })
                    .then(function (data) { renderMembers(data.members); })
                    .catch(function (err) { if (memberTip) memberTip.textContent = err.message; });
            });
            row.appendChild(name);
            row.appendChild(sel);
            row.appendChild(del);
            memberListEl.appendChild(row);
        });
    }

    function loadMembers() {
        return postJson(window.DOC.membersUrl, { action: 'list' }).then(function (data) {
            renderMembers(data.members);
        }).catch(function (err) {
            if (memberTip) memberTip.textContent = '读取成员失败：' + err.message;
        });
    }

    if (membersBtn && membersModal) {
        membersBtn.addEventListener('click', function () {
            membersModal.hidden = false;
            if (memberTip) memberTip.textContent = '';
            loadMembers();
        });
    }
    function closeMembers() { if (membersModal) membersModal.hidden = true; }
    if (membersClose) membersClose.addEventListener('click', closeMembers);
    if (membersModal) {
        membersModal.addEventListener('click', function (e) {
            if (e.target.hasAttribute('data-close-members')) closeMembers();
        });
    }
    if (memberForm) {
        memberForm.addEventListener('submit', function (e) {
            e.preventDefault();
            var fd = new FormData(memberForm);
            postJson(window.DOC.membersUrl, {
                action: 'add',
                username: fd.get('username'),
                role: fd.get('role')
            }).then(function (data) {
                memberForm.reset();
                if (memberTip) memberTip.textContent = '已邀请。';
                renderMembers(data.members);
            }).catch(function (err) {
                if (memberTip) memberTip.textContent = '邀请失败：' + err.message;
            });
        });
    }

    /* ---------- 查找与替换 ---------- */
    var findBar = document.getElementById('find-bar');
    var findInput = document.getElementById('find-input');
    var replaceInput = document.getElementById('replace-input');
    var findCount = document.getElementById('find-count');
    var findPrev = document.getElementById('find-prev');
    var findNext = document.getElementById('find-next');
    var replaceOne = document.getElementById('replace-one');
    var replaceAll = document.getElementById('replace-all');
    var findClose = document.getElementById('find-close');
    var findToggle = document.getElementById('find-toggle');
    var matches = [];
    var matchIndex = -1;

    function findTextRange(needle) {
        if (!needle) return null;
        var lower = needle.toLowerCase();
        var found = null;
        editor.editor.state.doc.descendants(function (node, pos) {
            if (found || !node.isText || !node.text) return;
            var idx = node.text.toLowerCase().indexOf(lower);
            if (idx !== -1) found = { from: pos + idx, to: pos + idx + needle.length };
        });
        return found;
    }

    function scanMatches() {
        matches = [];
        var q = findInput ? findInput.value : '';
        if (!q) {
            if (findCount) findCount.textContent = '0/0';
            return;
        }
        var lower = q.toLowerCase();
        editor.editor.state.doc.descendants(function (node, pos) {
            if (!node.isText || !node.text) return;
            var hay = node.text.toLowerCase();
            var at = 0;
            while (true) {
                var idx = hay.indexOf(lower, at);
                if (idx === -1) break;
                matches.push({ from: pos + idx, to: pos + idx + q.length });
                at = idx + Math.max(1, q.length);
                if (matches.length > 3000) break;
            }
        });
        if (matchIndex >= matches.length) matchIndex = matches.length ? 0 : -1;
        updateFindCount();
    }

    function updateFindCount() {
        if (!findCount) return;
        findCount.textContent = matches.length ? ((matchIndex + 1) + '/' + matches.length) : '0/0';
    }

    function selectMatch(index) {
        if (!matches.length) return;
        if (index < 0) index = matches.length - 1;
        if (index >= matches.length) index = 0;
        matchIndex = index;
        var m = matches[index];
        editor.editor.commands.setTextSelection({ from: m.from, to: m.to });
        editor.editor.commands.scrollIntoView();
        updateFindCount();
    }

    function openFind() {
        if (!findBar) return;
        closePanels();
        findBar.hidden = false;
        if (findToggle) findToggle.classList.add('is-on');
        if (findInput) {
            findInput.focus();
            findInput.select();
        }
        scanMatches();
        if (matches.length && matchIndex < 0) selectMatch(0);
    }

    function closeFind() {
        if (findBar) findBar.hidden = true;
        if (findToggle) findToggle.classList.remove('is-on');
        if (editor && editor.editor) editor.editor.commands.focus();
    }

    if (findToggle) findToggle.addEventListener('click', function () {
        if (findBar && findBar.hidden) openFind(); else closeFind();
    });
    if (findClose) findClose.addEventListener('click', closeFind);
    if (findInput) {
        findInput.addEventListener('input', function () {
            matchIndex = -1;
            scanMatches();
            if (matches.length) selectMatch(0);
        });
        findInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                selectMatch(e.shiftKey ? matchIndex - 1 : matchIndex + 1);
            }
        });
    }
    if (findNext) findNext.addEventListener('click', function () { selectMatch(matchIndex + 1); });
    if (findPrev) findPrev.addEventListener('click', function () { selectMatch(matchIndex - 1); });
    if (replaceOne) replaceOne.addEventListener('click', function () {
        if (!matches.length) return;
        if (matchIndex < 0) matchIndex = 0;
        var m = matches[matchIndex];
        var text = replaceInput ? replaceInput.value : '';
        var tr = editor.editor.state.tr.insertText(text, m.from, m.to);
        editor.editor.view.dispatch(tr);
        markDirty();
        scanMatches();
        selectMatch(matchIndex);
    });
    if (replaceAll) replaceAll.addEventListener('click', function () {
        scanMatches();
        if (!matches.length) return;
        var text = replaceInput ? replaceInput.value : '';
        var tr = editor.editor.state.tr;
        for (var i = matches.length - 1; i >= 0; i--) {
            tr.insertText(text, matches[i].from, matches[i].to);
        }
        editor.editor.view.dispatch(tr);
        markDirty();
        matches = [];
        matchIndex = -1;
        if (findCount) findCount.textContent = '0/0';
    });

    /* ---------- 块拖拽 ---------- */
    var gripsLayer = null;
    var dragFromIndex = -1;
    var dropTargetIndex = -1;

    function topLevelBlocks() {
        var doc = editor.editor.state.doc;
        var blocks = [];
        var pos = 0;
        for (var i = 0; i < doc.childCount; i++) {
            var node = doc.child(i);
            var dom = null;
            try { dom = editor.editor.view.nodeDOM(pos); } catch (e) { dom = null; }
            blocks.push({ index: i, node: node, pos: pos, dom: dom });
            pos += node.nodeSize;
        }
        return blocks;
    }

    function clearDropMarks() {
        if (!editor) return;
        Array.prototype.forEach.call(editor.editor.view.dom.querySelectorAll('.is-drop-target, .is-drop-after'), function (el) {
            el.classList.remove('is-drop-target', 'is-drop-after');
        });
    }

    function refreshGrips() {
        if (!gripsLayer || !window.DOC.canEdit) return;
        var paper = gripsLayer.parentElement;
        if (!paper) return;
        var paperRect = paper.getBoundingClientRect();
        gripsLayer.innerHTML = '';
        topLevelBlocks().forEach(function (b) {
            if (!b.dom || !b.dom.getBoundingClientRect) return;
            if (b.node.type.name === 'horizontalRule') return;
            var rect = b.dom.getBoundingClientRect();
            if (!rect.height) return;
            var grip = document.createElement('button');
            grip.type = 'button';
            grip.className = 'block-grip';
            grip.draggable = true;
            grip.title = '拖动调整这一段的位置';
            grip.textContent = '⋮⋮';
            grip.style.top = (rect.top - paperRect.top + Math.max(0, (rect.height - 20) / 2)) + 'px';
            grip.style.left = Math.max(4, rect.left - paperRect.left - 26) + 'px';
            grip.addEventListener('pointerdown', function (e) {
                startTouchDrag(grip, b.index, e);
            });
            grip.addEventListener('pointermove', function (e) {
                if (dragFromIndex !== b.index || e.pointerType === 'mouse') return;
                lastTouchX = e.clientX;
                lastTouchY = e.clientY;
                updateDropAt(e.clientX, e.clientY);
                e.preventDefault();
            });
            grip.addEventListener('pointerup', function (e) {
                if (dragFromIndex !== b.index || e.pointerType === 'mouse') return;
                lastTouchX = e.clientX;
                lastTouchY = e.clientY;
                endTouchDrag(grip);
                e.preventDefault();
            });
            grip.addEventListener('pointercancel', function () {
                if (dragFromIndex !== b.index) return;
                dragFromIndex = -1;
                dropTargetIndex = -1;
                grip.classList.remove('is-dragging');
                clearDropMarks();
            });
            grip.addEventListener('dragstart', function (e) {
                dragFromIndex = b.index;
                if (e.dataTransfer) {
                    e.dataTransfer.effectAllowed = 'move';
                    // 只携带自定义类型，避免 ProseMirror 把内部标记当成正文插入
                    e.dataTransfer.setData('application/x-doc-block', String(b.index));
                }
                grip.classList.add('is-dragging');
            });
            grip.addEventListener('dragend', function () {
                dragFromIndex = -1;
                dropTargetIndex = -1;
                grip.classList.remove('is-dragging');
                clearDropMarks();
            });
            gripsLayer.appendChild(grip);
        });
    }

    var gripTimer = null;
    function scheduleGrips() {
        clearTimeout(gripTimer);
        gripTimer = setTimeout(refreshGrips, 80);
    }

    function updateDropAt(clientX, clientY) {
        var blocks = topLevelBlocks();
        var posInfo = editor.editor.view.posAtCoords({ left: clientX, top: clientY });
        var idx = posInfo ? blockIndexAtPos(posInfo.pos) : blocks.length;
        var after = false;
        if (idx >= 0 && idx < blocks.length && blocks[idx].dom) {
            var r = blocks[idx].dom.getBoundingClientRect();
            after = clientY > r.top + r.height / 2;
            clearDropMarks();
            blocks[idx].dom.classList.add(after ? 'is-drop-after' : 'is-drop-target');
        }
        dropTargetIndex = idx;
        editor.editor.view.dom.dataset.dropAfter = after ? '1' : '0';
    }

    function commitDrop(clientX, clientY) {
        if (dragFromIndex < 0) return;
        var blocks = topLevelBlocks();
        var idx = dropTargetIndex;
        if (idx < 0) {
            var info = editor.editor.view.posAtCoords({ left: clientX, top: clientY });
            idx = info ? blockIndexAtPos(info.pos) : blocks.length;
        }
        var after = editor.editor.view.dom.dataset.dropAfter === '1';
        moveBlock(dragFromIndex, idx, after);
        dragFromIndex = -1;
        dropTargetIndex = -1;
        editor.editor.view.dom.dataset.dropAfter = '0';
        clearDropMarks();
    }

    function startTouchDrag(grip, index, e) {
        if (e.pointerType === 'mouse' || dragFromIndex >= 0) return;
        e.preventDefault();
        dragFromIndex = index;
        dropTargetIndex = -1;
        grip.classList.add('is-dragging');
        try { grip.setPointerCapture(e.pointerId); } catch (err) {}
    }

    function endTouchDrag(grip) {
        if (dragFromIndex < 0) return;
        grip.classList.remove('is-dragging');
        commitDrop(lastTouchX, lastTouchY);
    }

    var lastTouchX = 0;
    var lastTouchY = 0;

    function blockIndexAtPos(pos) {
        var blocks = topLevelBlocks();
        for (var i = 0; i < blocks.length; i++) {
            if (pos >= blocks[i].pos && pos < blocks[i].pos + blocks[i].node.nodeSize) return i;
        }
        return Math.max(0, blocks.length - 1);
    }

    function moveBlock(from, target, after) {
        var doc = editor.editor.state.doc;
        var children = [];
        doc.forEach(function (n) { children.push(n); });
        if (from < 0 || from >= children.length) return;
        target = Math.max(0, Math.min(children.length, target));
        var insertAt = target + (after ? 1 : 0);
        if (insertAt > children.length) insertAt = children.length;
        if (from < insertAt) insertAt--;
        if (insertAt === from) return;
        var moved = children.splice(from, 1)[0];
        children.splice(insertAt, 0, moved);
        var newDoc = doc.type.create(doc.attrs, children, doc.marks);
        var tr = editor.editor.state.tr.replaceWith(0, doc.content.size, newDoc);
        editor.editor.view.dispatch(tr);
        markDirty();
        scheduleGrips();
    }

    if (window.DOC.canEdit && editor.editor) {
        var paperEl = mount.closest('.paper');
        if (paperEl) {
            gripsLayer = document.createElement('div');
            gripsLayer.className = 'block-grips';
            paperEl.appendChild(gripsLayer);
        }
        var prose = editor.editor.view.dom;
        prose.addEventListener('dragover', function (e) {
            if (dragFromIndex < 0) return;
            e.preventDefault();
            e.stopPropagation();
            if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
            updateDropAt(e.clientX, e.clientY);
        });
        prose.addEventListener('drop', function (e) {
            if (dragFromIndex < 0) return;
            e.preventDefault();
            e.stopPropagation();
            commitDrop(e.clientX, e.clientY);
        });
        document.addEventListener('scroll', scheduleGrips, true);
        window.addEventListener('resize', scheduleGrips);
        if (window.ResizeObserver) {
            new ResizeObserver(scheduleGrips).observe(paperEl);
        }
        scheduleGrips();
    }

    /* ---------- 存为模板 ---------- */
    var saveTemplateBtn = document.getElementById('save-template-btn');
    if (saveTemplateBtn) {
        saveTemplateBtn.addEventListener('click', function () {
            var name = window.prompt('模板名称（会出现在「模板中心」里）', titleEl.value.trim() || '未命名模板');
            if (!name) return;
            var share = window.confirm('是否共享给本站其他账号？\n确定＝共享，取消＝仅自己可见。');
            saveTemplateBtn.disabled = true;
            saveTemplateBtn.textContent = '保存中…';
            fetch(window.DOC.templateSaveUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    id: window.DOC.id,
                    _csrf: window.DOC.csrf,
                    name: name,
                    is_public: share ? 1 : 0,
                    json: editor.getJSON()
                })
            }).then(function (res) {
                return res.json().catch(function () { return { ok: false, error: 'HTTP ' + res.status }; })
                    .then(function (data) {
                        if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
                        return data;
                    });
            }).then(function (data) {
                setState('saved', '已存为模板');
                window.alert('已存为模板「' + data.name + '」' + (data.is_public ? '，并已共享给本站账号' : '') + '，可以在「模板中心」里使用。');
            }).catch(function (err) {
                window.alert('存为模板失败：' + err.message);
            }).then(function () {
                saveTemplateBtn.disabled = false;
                saveTemplateBtn.textContent = '存为模板';
            });
        });
    }

    /* ---------- 移动端 ---------- */
    var mq = window.matchMedia ? window.matchMedia('(max-width: 760px)') : null;
    function handleMobile() {
        document.body.classList.toggle('is-mobile-editor', !!(mq && mq.matches));
    }
    if (mq) {
        handleMobile();
        if (mq.addEventListener) mq.addEventListener('change', handleMobile);
        else if (mq.addListener) mq.addListener(handleMobile);
    }

    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && (e.key === 'f' || e.key === 'F')) {
            e.preventDefault();
            openFind();
        }
        if (e.key === 'Escape') {
            if (membersModal && !membersModal.hidden) closeMembers();
            else if (findBar && !findBar.hidden) closeFind();
            else closePanels();
        }
    });

    // 编辑器内选择文字后，如果评论面板开着，实时更新引文
    mount.addEventListener('mouseup', function () {
        if (!window.DOC.canComment || !commentPanel || commentPanel.hidden) return;
        var snap = selectionSnapshot();
        if (snap) {
            pendingAnchor = snap;
            if (composerQuote) composerQuote.hidden = false;
            if (composerQuoteText) composerQuoteText.textContent = '选中：' + snap.quote;
            replyTo = 0;
        }
    });

    // 初次加载：评论数、通知状态；带 ?comment=3 时直接打开对应评论
    if (window.DOC.canComment) {
        loadComments().then(function () {
            var cid = 0;
            try { cid = parseInt(new URLSearchParams(window.location.search).get('comment') || '0', 10); } catch (e) { cid = 0; }
            if (!cid || !commentPanel) return;
            setPanel('comments', true);
            var target = commentListEl ? commentListEl.querySelector('[data-comment-id="' + cid + '"]') : null;
            var comment = allComments.filter(function (c) { return c.id === cid; })[0];
            if (target) {
                target.classList.add('is-flash');
                if (target.scrollIntoView) target.scrollIntoView({ block: 'center' });
                setTimeout(function () { target.classList.remove('is-flash'); }, 2600);
            }
            if (comment) locateComment(comment);
        });
    }
    if (window.DOC.canManage) loadMembers();

    /* ---------- 收尾 ---------- */
    renderLinks();
    togglePlaceholder();
    updateCount();
    refreshToolbar();
    setState('saved', '已保存');
})();
