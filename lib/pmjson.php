<?php
/**
 * ProseMirror / TipTap 的文档 JSON → HTML
 * 存的是 JSON（真源），页面渲染、搜索、导出都读这里生成的 HTML。
 * 只覆盖编辑器支持的节点与标记，未知节点按「尽力渲染」处理。
 */

require_once __DIR__ . '/util.php';

/** 接受 JSON 字符串或已解码的数组，返回数组或 null */
function pmjson_parse($json): ?array
{
    if (is_array($json)) {
        return $json;
    }
    if (!is_string($json) || trim($json) === '') {
        return null;
    }
    $data = json_decode($json, true);
    return is_array($data) ? $data : null;
}

function pmjson_to_html($json): string
{
    $doc = pmjson_parse($json);
    if (!$doc) {
        return '';
    }
    return trim(pm_render_node($doc));
}

function pm_render_children(array $node): string
{
    $out = '';
    foreach (($node['content'] ?? []) as $child) {
        if (is_array($child)) {
            $out .= pm_render_node($child);
        }
    }
    return $out;
}

function pm_render_node(array $node): string
{
    $type = (string)($node['type'] ?? '');
    $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
    $text = (string)($node['text'] ?? '');

    switch ($type) {
        case 'doc':
            return pm_render_children($node);

        case 'paragraph':
            $inner = pm_render_children($node);
            $open  = '<p' . pm_block_attrs($attrs) . '>';
            return $inner === '' ? $open . "</p>\n" : $open . $inner . "</p>\n";

        case 'heading':
            $level = (int)($attrs['level'] ?? 1);
            $level = max(1, min(3, $level));
            $attr  = pm_block_attrs($attrs);
            return '<h' . $level . $attr . '>' . pm_render_children($node) . '</h' . $level . ">\n";

        case 'blockquote':
            return "<blockquote>\n" . pm_render_children($node) . "</blockquote>\n";

        case 'bulletList':
            return "<ul>\n" . pm_render_children($node) . "</ul>\n";

        case 'orderedList':
            $start = isset($attrs['start']) ? (int)$attrs['start'] : 1;
            $attr = $start > 1 ? ' start="' . $start . '"' : '';
            return '<ol' . $attr . ">\n" . pm_render_children($node) . "</ol>\n";

        case 'listItem':
            return '<li>' . trim(pm_render_children($node)) . "</li>\n";

        case 'codeBlock':
            $code = '';
            foreach (($node['content'] ?? []) as $child) {
                $code .= (string)($child['text'] ?? '');
            }
            return '<pre><code>' . e($code) . "</code></pre>\n";

        case 'horizontalRule':
            return "<hr>\n";

        case 'table':
            [$cols, $width] = pm_table_colgroup($node);
            $topen = '<table' . ($width > 0 ? ' style="width: ' . $width . 'px"' : '') . '>';
            return $topen . "\n" . $cols . pm_render_children($node) . "</table>\n";

        case 'tableRow':
            return '<tr>' . pm_render_children($node) . "</tr>\n";

        case 'tableHeader':
            return '<th' . pm_cell_attrs($attrs) . '>' . trim(pm_render_children($node)) . '</th>';

        case 'tableCell':
            return '<td' . pm_cell_attrs($attrs) . '>' . trim(pm_render_children($node)) . '</td>';

        case 'hardBreak':
            return '<br>';

        case 'image':
            $src = (string)($attrs['src'] ?? '');
            if ($src === '') {
                return '';
            }
            $alt = (string)($attrs['alt'] ?? '');
            $title = (string)($attrs['title'] ?? '');
            $html = '<img src="' . e($src) . '" alt="' . e($alt) . '"';
            if ($title !== '') {
                $html .= ' title="' . e($title) . '"';
            }
            return $html . '>';

        case 'text':
            $html = e($text);
            foreach (($node['marks'] ?? []) as $mark) {
                if (!is_array($mark)) {
                    continue;
                }
                $html = pm_wrap_mark($html, (string)($mark['type'] ?? ''), is_array($mark['attrs'] ?? null) ? $mark['attrs'] : []);
            }
            return $html;

        default:
            // 未知节点：保留子内容，丢掉标签
            return pm_render_children($node);
    }
}

/** 块级的对齐 / 缩进属性（对应编辑器里的 style="text-align" 与 data-indent） */
function pm_block_attrs(array $attrs): string
{
    $out = '';
    $align = (string)($attrs['textAlign'] ?? '');
    if (in_array($align, ['left', 'center', 'right', 'justify'], true)) {
        $out .= ' style="text-align: ' . $align . '"';
    }
    $indent = (int)($attrs['indent'] ?? 0);
    if ($indent >= 1 && $indent <= 6) {
        $out .= ' data-indent="' . $indent . '"';
    }
    return $out;
}

/** 单元格的合并与列宽（colwidth 是编辑器内核用的逗号分隔像素） */
function pm_cell_attrs(array $attrs): string
{
    $out = '';
    $colspan = (int)($attrs['colspan'] ?? 1);
    $rowspan = (int)($attrs['rowspan'] ?? 1);
    if ($colspan > 1) {
        $out .= ' colspan="' . $colspan . '"';
    }
    if ($rowspan > 1) {
        $out .= ' rowspan="' . $rowspan . '"';
    }
    $cw = $attrs['colwidth'] ?? null;
    if (is_array($cw) && count($cw) > 0) {
        $nums = [];
        foreach ($cw as $w) {
            $n = (int)$w;
            if ($n > 0) {
                $nums[] = $n;
            }
        }
        if ($nums) {
            $out .= ' colwidth="' . implode(',', $nums) . '"';
        }
    }
    return $out;
}

/** 从首行单元格的 colwidth 生成 <colgroup>；返回 [html, 总宽度px] */
function pm_table_colgroup(array $tableNode): array
{
    $rows = $tableNode['content'] ?? [];
    $first = $rows[0] ?? null;
    if (!is_array($first)) {
        return ['', 0];
    }

    $cols = [];
    $total = 0;
    $allKnown = true;

    foreach (($first['content'] ?? []) as $cell) {
        if (!is_array($cell)) {
            continue;
        }
        $attrs = is_array($cell['attrs'] ?? null) ? $cell['attrs'] : [];
        $span = max(1, (int)($attrs['colspan'] ?? 1));
        $cw = $attrs['colwidth'] ?? null;

        if (!is_array($cw) || count($cw) === 0) {
            $allKnown = false;
            for ($i = 0; $i < $span; $i++) { $cols[] = 0; }
            continue;
        }
        for ($i = 0; $i < $span; $i++) {
            $w = (int)($cw[$i] ?? $cw[0] ?? 0);
            if ($w <= 0) {
                $allKnown = false;
                $cols[] = 0;
            } else {
                $cols[] = $w;
                $total += $w;
            }
        }
    }

    if (!$cols) {
        return ['', 0];
    }

    $html = '<colgroup>';
    foreach ($cols as $w) {
        $html .= '<col' . ($w > 0 ? ' style="width: ' . $w . 'px"' : '') . '>';
    }
    $html .= "</colgroup>\n";

    return [$html, $allKnown ? $total : 0];
}

function pm_wrap_mark(string $html, string $type, array $attrs): string{
    switch ($type) {
        case 'bold':      return '<strong>' . $html . '</strong>';
        case 'italic':    return '<em>' . $html . '</em>';
        case 'underline': return '<u>' . $html . '</u>';
        case 'strike':    return '<s>' . $html . '</s>';
        case 'code':      return '<code>' . $html . '</code>';
        case 'highlight': return '<mark>' . $html . '</mark>';
        case 'link':
            $href = (string)($attrs['href'] ?? '');
            if ($href === '') {
                return $html;
            }
            return '<a href="' . e($href) . '">' . $html . '</a>';
        default:
            return $html;
    }
}

/** 从 JSON 里取纯文本（字数统计、摘要兜底用） */
function pmjson_plain_text($json): string
{
    $doc = pmjson_parse($json);
    if (!$doc) {
        return '';
    }
    $parts = [];
    pm_collect_text($doc, $parts);
    return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)));
}

function pm_collect_text(array $node, array &$out): void
{
    if (($node['type'] ?? '') === 'text') {
        $out[] = (string)($node['text'] ?? '');
    }
    foreach (($node['content'] ?? []) as $child) {
        if (is_array($child)) {
            pm_collect_text($child, $out);
        }
    }
}
