<?php
/**
 * HTML → Markdown：给「导出 Markdown」用。
 * 覆盖标题、段落、列表、引用、代码块、表格、链接、图片和常见行内样式。
 */

function html_to_markdown(string $html, string $title = ''): string
{
    if (trim($html) === '') {
        return $title !== '' ? '# ' . $title . "\n" : '';
    }
    $doc = new DOMDocument('1.0', 'UTF-8');
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML(
        '<?xml encoding="UTF-8"><div id="md-root">' . $html . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $root = null;
    $xp = new DOMXPath($doc);
    $hit = $xp->query('//div[@id="md-root"]');
    if ($hit && $hit->length > 0) {
        $root = $hit->item(0);
    }
    $body = $root ? md_blocks($root) : '';
    $body = preg_replace("/\n{3,}/u", "\n\n", trim($body)) ?? trim($body);

    // 正文首块已经是同名 H1 时不再重复加标题
    $suppressTitle = false;
    if ($root && $title !== '') {
        foreach ($root->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE && trim((string)$child->nodeValue) !== '') {
                break;
            }
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            if (strtolower($child->nodeName) === 'h1') {
                $suppressTitle = trim(md_inline($child)) === md_escape(trim($title));
            }
            break;
        }
    }

    $out = ($title !== '' && !$suppressTitle) ? '# ' . md_escape($title) . "\n\n" : '';
    return $out . $body . "\n";
}

function md_escape(string $text): string
{
    return str_replace(
        ['\\', '`', '*', '_', '[', ']'],
        ['\\\\', '\\`', '\\*', '\\_', '\\[', '\\]'],
        $text
    );
}

function md_inline(?DOMNode $node): string
{
    if (!$node) {
        return '';
    }
    if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
        return md_escape((string)$node->nodeValue);
    }
    if ($node->nodeType !== XML_ELEMENT_NODE) {
        return '';
    }
    $tag = strtolower($node->nodeName);
    if (in_array($tag, ['script', 'style'], true)) {
        return '';
    }

    $inner = '';
    foreach ($node->childNodes as $child) {
        $inner .= md_inline($child);
    }

    switch ($tag) {
        case 'strong':
        case 'b':
            return $inner === '' ? '' : '**' . $inner . '**';
        case 'em':
        case 'i':
            return $inner === '' ? '' : '*' . $inner . '*';
        case 'del':
        case 's':
        case 'strike':
            return $inner === '' ? '' : '~~' . $inner . '~~';
        case 'code':
            return '`' . str_replace('`', '\\`', (string)$node->textContent) . '`';
        case 'a':
            $href = trim((string)$node->getAttribute('href'));
            return $inner === '' ? '' : '[' . $inner . '](' . $href . ')';
        case 'img':
            $src = trim((string)$node->getAttribute('src'));
            $alt = trim((string)$node->getAttribute('alt'));
            return $src === '' ? '' : '![' . md_escape($alt) . '](' . $src . ')';
        case 'br':
            return "  \n";
        case 'u':
            return $inner; // Markdown 没有下划线
        default:
            return $inner;
    }
}

function md_blocks(?DOMNode $node): string
{
    if (!$node) {
        return '';
    }
    $out = '';
    foreach ($node->childNodes as $child) {
        if ($child->nodeType === XML_TEXT_NODE) {
            $text = trim((string)$child->nodeValue);
            if ($text !== '') {
                $out .= md_escape($text) . "\n\n";
            }
            continue;
        }
        if ($child->nodeType !== XML_ELEMENT_NODE) {
            continue;
        }

        $tag = strtolower($child->nodeName);
        switch ($tag) {
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                $level = (int)substr($tag, 1);
                $text = trim(md_inline($child));
                $out .= str_repeat('#', $level) . ' ' . $text . "\n\n";
                break;
            case 'p':
                $text = trim(md_inline($child));
                $out .= $text . "\n\n";
                break;
            case 'ul':
            case 'ol':
                $out .= md_list($child, 0) . "\n";
                break;
            case 'blockquote':
                $inner = trim(md_blocks($child));
                $lines = explode("\n", $inner);
                $out .= '> ' . implode("\n> ", $lines) . "\n\n";
                break;
            case 'pre':
                $code = (string)$child->textContent;
                $out .= "```\n" . rtrim($code) . "\n```\n\n";
                break;
            case 'hr':
                $out .= "---\n\n";
                break;
            case 'table':
                $out .= md_table($child) . "\n";
                break;
            case 'img':
                $out .= md_inline($child) . "\n\n";
                break;
            case 'br':
                $out .= "  \n";
                break;
            case 'div': case 'section': case 'article': case 'main':
                $out .= md_blocks($child);
                break;
            default:
                $text = trim(md_inline($child));
                if ($text !== '') {
                    $out .= $text . "\n\n";
                }
        }
    }
    return $out;
}

function md_list(DOMNode $list, int $depth): string
{
    $tag = strtolower($list->nodeName);
    $out = '';
    $n = 1;
    foreach ($list->childNodes as $li) {
        if ($li->nodeType !== XML_ELEMENT_NODE || strtolower($li->nodeName) !== 'li') {
            continue;
        }
        $indent = str_repeat('  ', $depth);
        $marker = $tag === 'ol' ? ($n++ . '. ') : '- ';
        $content = '';
        foreach ($li->childNodes as $ch) {
            if ($ch->nodeType === XML_ELEMENT_NODE && in_array(strtolower($ch->nodeName), ['ul', 'ol'], true)) {
                continue;
            }
            $content .= md_inline($ch);
        }
        $out .= $indent . $marker . trim($content) . "\n";
        foreach ($li->childNodes as $ch) {
            if ($ch->nodeType === XML_ELEMENT_NODE && in_array(strtolower($ch->nodeName), ['ul', 'ol'], true)) {
                $out .= md_list($ch, $depth + 1);
            }
        }
    }
    return $out;
}

function md_table(DOMNode $table): string
{
    $rows = [];
    foreach ($table->childNodes as $tr) {
        if ($tr->nodeType !== XML_ELEMENT_NODE || strtolower($tr->nodeName) !== 'tr') {
            continue;
        }
        $cells = [];
        foreach ($tr->childNodes as $cell) {
            if ($cell->nodeType !== XML_ELEMENT_NODE || !in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                continue;
            }
            $text = trim(preg_replace('/\s+/u', ' ', md_inline($cell)) ?? '');
            $cells[] = str_replace('|', '\\|', $text);
        }
        if ($cells) {
            $rows[] = $cells;
        }
    }
    if (!$rows) {
        return '';
    }
    $max = max(array_map('count', $rows));
    $line = function (array $cells) use ($max) {
        $cells = array_pad($cells, $max, '');
        return '| ' . implode(' | ', $cells) . ' |';
    };
    $out = $line($rows[0]) . "\n" . '|' . str_repeat(' --- |', $max) . "\n";
    for ($i = 1, $n = count($rows); $i < $n; $i++) {
        $out .= $line($rows[$i]) . "\n";
    }
    return $out;
}
