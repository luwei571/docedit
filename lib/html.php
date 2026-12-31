<?php
/**
 * 富文本白名单清洗：写入前和展示前都过一遍，防存储型 XSS
 */

require_once __DIR__ . '/util.php';

const HTML_ALLOWED_TAGS = [
    'p', 'br', 'div', 'span', 'strong', 'b', 'i', 'em', 'u', 's', 'del', 'ins',
    'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code',
    'a', 'img', 'hr', 'mark', 'sup', 'sub', 'figure', 'figcaption',
    'table', 'thead', 'tbody', 'tr', 'td', 'th', 'colgroup', 'col',
];

/** 允许带 style 的标签，以及允许保留的 CSS 属性（值必须匹配，防止 url()/expression 之类的东西） */
const HTML_STYLE_TAGS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'table', 'col', 'td', 'th'];
const HTML_STYLE_PROPS = [
    'text-align'  => '/^(left|center|right|justify)$/i',
    'width'       => '/^\d{1,5}(\.\d{1,2})?(px|%|em|rem|pt)$/i',
    'min-width'   => '/^\d{1,5}(\.\d{1,2})?(px|%|em|rem|pt)$/i',
    'margin-left' => '/^\d{1,2}(\.\d{1,2})?(em|px|cm|mm|pt)$/i',
    'font-size'   => '/^\d{1,3}(\.\d{1,2})?(px|pt|em|rem)$/i',
    'line-height' => '/^\d{1,3}(\.\d{1,2})?(px|pt|em|rem|%)?$/i',
];

const HTML_DROPPED_TAGS = [
    'script', 'style', 'iframe', 'object', 'embed', 'applet', 'form', 'input', 'textarea',
    'select', 'option', 'button', 'meta', 'link', 'base', 'svg', 'math', 'video', 'audio',
    'source', 'track', 'frame', 'frameset', 'noscript', 'template', 'title', 'head',
];

function sanitize_html(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    $doc  = new DOMDocument('1.0', 'UTF-8');
    $prev = libxml_use_internal_errors(true);
    $ok   = $doc->loadHTML(
        '<?xml encoding="utf-8" ?><div id="__sanitize_root__">' . $html . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    if (!$ok) {
        return nl2br(htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    $root = null;
    foreach ($doc->getElementsByTagName('div') as $div) {
        if ($div->getAttribute('id') === '__sanitize_root__') {
            $root = $div;
            break;
        }
    }
    if (!$root) {
        return nl2br(htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    sanitize_node($root);

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }
    return trim($out);
}

function sanitize_node(DOMNode $node): void
{
    $children = [];
    foreach ($node->childNodes as $child) {
        $children[] = $child;
    }

    foreach ($children as $child) {
        if ($child instanceof DOMElement) {
            $tag = strtolower($child->nodeName);

            if (in_array($tag, HTML_DROPPED_TAGS, true)) {
                $node->removeChild($child);
                continue;
            }

            if (!in_array($tag, HTML_ALLOWED_TAGS, true)) {
                // 不在白名单：保留内容，去掉标签本身
                $inner = [];
                foreach ($child->childNodes as $c) {
                    $inner[] = $c;
                }
                foreach ($inner as $c) {
                    $node->insertBefore($c, $child);
                    sanitize_node_tree($c);
                }
                $node->removeChild($child);
                continue;
            }

            sanitize_attributes($child, $tag);
            sanitize_node($child);
        }
    }
}

function sanitize_node_tree(DOMNode $node): void
{
    if ($node instanceof DOMElement) {
        $tag = strtolower($node->nodeName);
        if (in_array($tag, HTML_DROPPED_TAGS, true)) {
            $node->parentNode?->removeChild($node);
            return;
        }
        if (!in_array($tag, HTML_ALLOWED_TAGS, true)) {
            $node->parentNode?->removeChild($node);
            return;
        }
        sanitize_attributes($node, $tag);
    }
    sanitize_node($node);
}

function sanitize_attributes(DOMElement $el, string $tag): void
{
    $keep = [];
    if ($tag === 'a') {
        $keep = ['href', 'title'];
    } elseif ($tag === 'img') {
        $keep = ['src', 'alt', 'title', 'width', 'height'];
    } elseif (in_array($tag, ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
        $keep = ['style', 'data-indent'];
    } elseif ($tag === 'table') {
        $keep = ['style', 'width'];
    } elseif ($tag === 'col') {
        $keep = ['style'];
    } elseif (in_array($tag, ['td', 'th'], true)) {
        $keep = ['style', 'colspan', 'rowspan', 'colwidth'];
    } elseif (in_array($tag, HTML_STYLE_TAGS, true)) {
        $keep = ['style'];
    }

    $attrs = [];
    foreach ($el->attributes as $attr) {
        $attrs[$attr->nodeName] = $attr->nodeValue;
    }

    foreach ($attrs as $name => $value) {
        $lname = strtolower($name);
        if (!in_array($lname, $keep, true)) {
            $el->removeAttribute($name);
        }
    }

    // 逐个校验数值型属性
    if ($el->hasAttribute('data-indent')) {
        $v = $el->getAttribute('data-indent');
        if (!preg_match('/^[1-6]$/', $v)) {
            $el->removeAttribute('data-indent');
        }
    }
    foreach (['colspan', 'rowspan'] as $span) {
        if ($el->hasAttribute($span)) {
            $v = $el->getAttribute($span);
            if (!preg_match('/^\d{1,2}$/', $v)) {
                $el->removeAttribute($span);
            }
        }
    }
    if ($el->hasAttribute('colwidth')) {
        $v = $el->getAttribute('colwidth');
        if (!preg_match('/^\d{1,5}(,\d{1,5}){0,11}$/', $v)) {
            $el->removeAttribute('colwidth');
        }
    }
    if ($el->hasAttribute('width') && $tag !== 'img') {
        $v = preg_replace('/[^0-9]/', '', $el->getAttribute('width'));
        if ($v === '') {
            $el->removeAttribute('width');
        } else {
            $el->setAttribute('width', $v);
        }
    }

    if ($el->hasAttribute('style')) {
        $clean = sanitize_style_attr($el->getAttribute('style'));
        if ($clean === '') {
            $el->removeAttribute('style');
        } else {
            $el->setAttribute('style', $clean);
        }
    }

    if ($tag === 'a') {
        $href = $el->getAttribute('href');
        if ($href === '' || !is_safe_url($href)) {
            $el->removeAttribute('href');
        } else {
            $el->setAttribute('rel', 'noopener noreferrer nofollow');
            $el->setAttribute('target', '_blank');
        }
    }

    if ($tag === 'img') {
        $src = $el->getAttribute('src');
        if ($src === '' || !is_safe_img_src($src)) {
            $el->parentNode?->removeChild($el);
            return;
        }
        // 图片尺寸只接受纯数字，避免注入
        foreach (['width', 'height'] as $dim) {
            if ($el->hasAttribute($dim)) {
                $v = preg_replace('/[^0-9]/', '', $el->getAttribute($dim));
                if ($v === '') {
                    $el->removeAttribute($dim);
                } else {
                    $el->setAttribute($dim, $v);
                }
            }
        }
    }
}

/** style 只保留白名单属性，且值必须匹配正则；其余一律丢 */
function sanitize_style_attr(string $value): string
{
    $out = [];
    foreach (explode(';', $value) as $decl) {
        $decl = trim($decl);
        if ($decl === '' || strpos($decl, ':') === false) {
            continue;
        }
        [$prop, $val] = array_map('trim', explode(':', $decl, 2));
        $prop = strtolower($prop);
        $regex = HTML_STYLE_PROPS[$prop] ?? null;
        if ($regex === null) {
            continue;
        }
        if (preg_match($regex, $val)) {
            $out[] = $prop . ': ' . $val;
        }
    }
    return implode('; ', $out);
}

function is_safe_url(string $url): bool{
    $url = trim($url);
    if ($url === '' || preg_match('/[\x00-\x20]/', $url)) {
        return false;
    }
    return (bool)preg_match('#^(https?://|mailto:|tel:|/|\#)#i', $url);
}

function is_safe_img_src(string $url): bool
{
    $url = trim($url);
    if ($url === '') {
        return false;
    }
    if (preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $url)) {
        return true;
    }
    // 本站上传的图片（相对路径）
    if (preg_match('#^/uploads/[A-Za-z0-9/_.-]+$#', $url)) {
        return true;
    }
    return (bool)preg_match('#^https?://#i', $url);
}

/**
 * 导入前的结构修补：表格单元格 / 列表项 / 引用里可能只有行内内容
 * （mammoth 与「选中一段文字复制」都常见），编辑器要求这些容器内必须有块级节点。
 */
const HTML_BLOCK_TAGS = ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'table', 'blockquote', 'pre', 'hr', 'figure', 'figcaption', 'section', 'article'];

function html_ensure_blocks(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    $doc  = new DOMDocument('1.0', 'UTF-8');
    $prev = libxml_use_internal_errors(true);
    $ok   = $doc->loadHTML(
        '<?xml encoding="utf-8" ?><div id="__import_root__">' . $html . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    if (!$ok) {
        return $html;
    }

    $root = null;
    foreach ($doc->getElementsByTagName('div') as $div) {
        if ($div->getAttribute('id') === '__import_root__') {
            $root = $div;
            break;
        }
    }
    if (!$root) {
        return $html;
    }

    html_ensure_blocks_walk($root, $doc);

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }
    return trim($out);
}

function html_ensure_blocks_walk(DOMNode $node, DOMDocument $doc): void
{
    $containers = [];

    foreach ($node->childNodes as $child) {
        if (!$child instanceof DOMElement) {
            continue;
        }
        $tag = strtolower($child->nodeName);
        if (in_array($tag, ['td', 'th', 'li', 'blockquote', 'figcaption'], true)) {
            $containers[] = $child;
        }
        // 继续往下找
        html_ensure_blocks_walk($child, $doc);
    }

    foreach ($containers as $el) {
        html_ensure_blocks_in_container($el, $doc);
    }
}

function html_ensure_blocks_in_container(DOMElement $el, DOMDocument $doc): void
{
    $pending = [];
    $flush = function () use (&$pending, $el, $doc): void {
        if (!$pending) {
            return;
        }
        $p = $doc->createElement('p');
        $first = $pending[0];
        $el->insertBefore($p, $first);
        foreach ($pending as $n) {
            $p->appendChild($n);
        }
        $pending = [];
    };

    $children = [];
    foreach ($el->childNodes as $child) {
        $children[] = $child;
    }

    foreach ($children as $child) {
        if ($child instanceof DOMElement && in_array(strtolower($child->nodeName), HTML_BLOCK_TAGS, true)) {
            $flush();
            continue;
        }
        if ($child instanceof DOMText && trim($child->nodeValue ?? '') === '') {
            // 纯空白：先留着，等真的文本一起进段落
            continue;
        }
        $pending[] = $child;
    }
    $flush();
}

/** 列表页摘要：去标签、压缩空白、截断 */function html_excerpt(string $html, int $len = 120): string
{
    // 块级标签先换成分隔空格，免得表格/段落文字黏在一起
    $html = preg_replace('#<(br|/p|/div|/li|/tr|/h[1-6]|/blockquote|/pre)\b[^>]*>#i', ' ', $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\x{00A0}/u', ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text);
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    if (mb_strlen($text, 'UTF-8') > $len) {
        $text = mb_substr($text, 0, $len, 'UTF-8') . '…';
    }
    return $text;
}
