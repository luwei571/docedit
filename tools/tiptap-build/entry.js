/**
 * TipTap 打包入口：暴露 window.DocEditor
 * 与 assets/editor.js 约定的接口保持一致，额外补表格（docx 导入的光标能力）
 */
import { Editor } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import Underline from '@tiptap/extension-underline';
import Highlight from '@tiptap/extension-highlight';
import Image from '@tiptap/extension-image';
import Link from '@tiptap/extension-link';
import Table from '@tiptap/extension-table';
import TableRow from '@tiptap/extension-table-row';
import TableHeader from '@tiptap/extension-table-header';
import TableCell from '@tiptap/extension-table-cell';
import TextAlign from '@tiptap/extension-text-align';
import Paragraph from '@tiptap/extension-paragraph';
import Collaboration from '@tiptap/extension-collaboration';
import CollaborationCursor from '@tiptap/extension-collaboration-cursor';
import * as Y from 'yjs';
import { WebsocketProvider } from 'y-websocket';

// 段落多一个「缩进级别」，用 data-indent 存，Word 里的 w:ind 能落地
const IndentParagraph = Paragraph.extend({
    addAttributes() {
        return Object.assign({}, this.parent ? this.parent() : {}, {
            indent: {
                default: null,
                parseHTML: function (element) {
                    var v = parseInt(element.getAttribute('data-indent'), 10);
                    return (v >= 1 && v <= 6) ? v : null;
                },
                renderHTML: function (attributes) {
                    if (!attributes.indent) return {};
                    return { 'data-indent': String(attributes.indent) };
                }
            },
            fontSize: {
                default: null,
                parseHTML: function (element) {
                    return element.style && element.style.fontSize ? element.style.fontSize : null;
                },
                renderHTML: function (attributes) {
                    if (!attributes.fontSize) return {};
                    return { style: 'font-size: ' + attributes.fontSize };
                }
            },
            lineHeight: {
                default: null,
                parseHTML: function (element) {
                    return element.style && element.style.lineHeight ? element.style.lineHeight : null;
                },
                renderHTML: function (attributes) {
                    if (!attributes.lineHeight) return {};
                    return { style: 'line-height: ' + attributes.lineHeight };
                }
            }
        });
    }
});

function pickImageFiles(list) {
    var out = [];
    Array.prototype.forEach.call(list || [], function (f) {
        if (f && /^image\//.test(f.type)) out.push(f);
    });
    return out;
}

function create(opts) {
    opts = opts || {};
    var el = opts.element;
    if (!el) throw new Error('DocEditor.create 需要一个挂载元素');

    var collab = opts.collab || null;
    var ydoc = null;
    var provider = null;

    if (collab && collab.url && collab.room && collab.token) {
        ydoc = new Y.Doc();
        provider = new WebsocketProvider(collab.url, collab.room, ydoc, {
            params: { token: collab.token },
            connect: true
        });
        if (collab.user) provider.awareness.setLocalStateField('user', collab.user);
    }

    var exts = [
        StarterKit.configure({
            heading: { levels: [1, 2, 3, 4] },
            paragraph: false,
            history: collab ? false : undefined,
            // 表格由下面的 Table 系列负责，StarterKit 里没有
            codeBlock: { HTMLAttributes: { class: 'doc-code' } }
        }),
        IndentParagraph,
        TextAlign.configure({ types: ['heading', 'paragraph'] }),
        Underline,
        Highlight,
        Link.configure({ openOnClick: false, autolink: true }),
        Image.configure({ inline: false, allowBase64: true }),
        Table.configure({ resizable: false, HTMLAttributes: { class: 'doc-table' } }),
        TableRow,
        TableHeader,
        TableCell
    ];

    if (ydoc) {
        exts.push(Collaboration.configure({ document: ydoc, field: 'content' }));
        if (provider && collab.user) {
            exts.push(CollaborationCursor.configure({ provider: provider, user: collab.user }));
        }
    }

    var editor = new Editor({
        element: el,
        extensions: exts,
        content: collab ? undefined : (opts.content || ''),
        onUpdate: function () {
            if (opts.onUpdate) opts.onUpdate(editor);
        },
        onSelectionUpdate: function () {
            if (opts.onSelection) opts.onSelection(editor);
        },
        editorProps: {
            attributes: { class: 'doc-prose' },
            handlePaste: function (view, event) {
                var files = pickImageFiles(event.clipboardData && event.clipboardData.files);
                if (files.length) {
                    files.forEach(function (f) { opts.uploadImage && opts.uploadImage(f); });
                    return true;
                }
                return false;
            },
            handleDrop: function (view, event) {
                var files = pickImageFiles(event.dataTransfer && event.dataTransfer.files);
                if (files.length) {
                    files.forEach(function (f) { opts.uploadImage && opts.uploadImage(f); });
                    return true;
                }
                return false;
            }
        }
    });

    if (provider) {
        var status = { status: 'connecting', synced: false, connections: 0 };
        var firstSyncHandled = false;

        function report(extra) {
            Object.assign(status, extra || {});
            if (opts.onCollabStatus) opts.onCollabStatus(status);
        }

        provider.on('status', function (event) {
            report({ status: event.status });
        });
        provider.on('connection-close', function () {
            report({ status: 'disconnected' });
        });
        provider.on('connection-error', function () {
            report({ status: 'error' });
        });
        provider.on('sync', function (isSynced) {
            report({ synced: !!isSynced, status: isSynced ? 'connected' : status.status });
            if (isSynced && opts.content) {
                // 第一次打开：Yjs 房间为空时用库里的正文初始化；已有房间不覆盖
                var frag = ydoc.getXmlFragment('content');
                if (frag.length === 0) {
                    try {
                        editor.commands.setContent(opts.content, false);
                    } catch (e) {
                        console.error('初始化协同正文失败', e);
                    }
                }
            }
            if (isSynced && !firstSyncHandled) {
                firstSyncHandled = true;
                // 首次同步后刷新字数、空提示与已保存基线，避免空白占位残留或被误判为未保存
                if (opts.onContentInit) opts.onContentInit(editor);
            }
        });
        provider.awareness.on('change', function () {
            report({ connections: provider.awareness.getStates().size });
        });
    }

    function chain() {
        return editor.chain().focus();
    }

    return {
        editor: editor,
        isCollab: function () { return !!provider; },
        collabProvider: provider,

        getJSON: function () { return editor.getJSON(); },
        getText: function () { return editor.getText(); },
        getHTML: function () { return editor.getHTML(); },
        isEmpty: function () { return editor.isEmpty; },
        focus: function () { editor.commands.focus(); },

        undo: function () { editor.commands.undo(); },
        redo: function () { editor.commands.redo(); },
        canUndo: function () { return editor.can().undo(); },
        canRedo: function () { return editor.can().redo(); },

        bold: function () { chain().toggleBold().run(); },
        italic: function () { chain().toggleItalic().run(); },
        underline: function () { chain().toggleUnderline().run(); },
        strike: function () { chain().toggleStrike().run(); },
        highlight: function () { chain().toggleHighlight().run(); },
        bulletList: function () { chain().toggleBulletList().run(); },
        orderedList: function () { chain().toggleOrderedList().run(); },
        blockquote: function () { chain().toggleBlockquote().run(); },
        horizontalRule: function () { chain().setHorizontalRule().run(); },
        clearFormat: function () { chain().unsetAllMarks().clearNodes().run(); },

        setLink: function (href) {
            if (!href) return;
            chain().extendMarkRange('link').setLink({ href: href }).run();
        },
        insertImage: function (src, alt) {
            if (!src) return;
            chain().setImage({ src: src, alt: alt || '' }).run();
        },

        setBlock: function (kind) {
            if (kind === 'p') { chain().setParagraph().run(); return; }
            if (kind === 'h1' || kind === 'h2' || kind === 'h3') {
                chain().setHeading({ level: Number(kind.slice(1)) }).run();
                return;
            }
            if (kind === 'quote') {
                if (!editor.isActive('blockquote')) chain().toggleBlockquote().run();
                return;
            }
            if (kind === 'code') {
                if (!editor.isActive('codeBlock')) chain().toggleCodeBlock().run();
            }
        },
        blockKind: function () {
            if (editor.isActive('heading', { level: 1 })) return 1;
            if (editor.isActive('heading', { level: 2 })) return 2;
            if (editor.isActive('heading', { level: 3 })) return 3;
            if (editor.isActive('blockquote')) return -1;
            if (editor.isActive('codeBlock')) return -2;
            return 0;
        },
        isActive: function (name) { return editor.isActive(name); },
        can: function (cmd) { return editor.can()[cmd] ? editor.can()[cmd]() : false; },

        /* ---- 对齐与缩进 ---- */
        setAlign: function (align) {
            if (!align) { chain().unsetTextAlign().run(); return; }
            chain().setTextAlign(align).run();
        },
        currentAlign: function () {
            var a = editor.getAttributes('paragraph').textAlign || editor.getAttributes('heading').textAlign;
            return a || '';
        },
        indentMore: function () {
            var n = (editor.getAttributes('paragraph').indent || 0) + 1;
            chain().updateAttributes('paragraph', { indent: Math.min(6, n) }).run();
        },
        indentLess: function () {
            var n = (editor.getAttributes('paragraph').indent || 0) - 1;
            chain().updateAttributes('paragraph', { indent: n <= 0 ? null : n }).run();
        },
        currentIndent: function () { return editor.getAttributes('paragraph').indent || 0; },

        /* ---- 表格 ---- */
        insertTable: function () {
            chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run();
        },
        addRowAfter: function () { chain().addRowAfter().run(); },
        addRowBefore: function () { chain().addRowBefore().run(); },
        addColumnAfter: function () { chain().addColumnAfter().run(); },
        deleteRow: function () { chain().deleteRow().run(); },
        deleteColumn: function () { chain().deleteColumn().run(); },
        deleteTable: function () { chain().deleteTable().run(); },
        inTable: function () { return editor.isActive('table'); },
        mergeCells: function () { chain().mergeCells().run(); },
        splitCell: function () { chain().splitCell().run(); },

        destroy: function () {
            try { editor.destroy(); } catch (e) {}
            if (provider) provider.destroy();
            if (ydoc) ydoc.destroy();
        }
    };
}

window.DocEditor = { create: create };
