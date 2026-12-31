<?php
/**
 * 搜索：MySQL ngram 全文索引 + 标题加权 + 命中摘要高亮 + 分页
 *
 * 索引在 lib/db.php 的迁移里建好：
 *   ft_doc_title(title)、ft_doc_content(content)，WITH PARSER ngram
 */

require_once __DIR__ . '/html.php';

/* 首页列表/筛选在 lib/doc_access.php 的 docs_list 里完成；本文件只保留摘要与高亮。 */

/** 查询词拆成用于高亮的片段：整串 + 空格分词。 */
function search_terms(string $q): array
{
    $terms = [$q];
    foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) as $t) {
        $terms[] = $t;
    }

    $terms = array_unique(array_filter($terms, function ($t) {
        return mb_strlen(trim($t), 'UTF-8') > 0;
    }));

    // 长词优先，避免高亮被短片段切碎
    usort($terms, function ($a, $b) {
        return mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8');
    });

    return array_values($terms);
}

/** 纯文本化：去标签、解实体、压空白 */
function search_plain(string $html): string
{
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\x{00A0}/u', ' ', $text);
    $text = preg_replace('/\s+/u', ' ', $text);
    return trim($text);
}

/**
 * 命中摘要：以第一个命中词为中心截一段，命中处包 <mark>
 * @return array{html:string,hit:bool}
 */
function search_excerpt(string $html, string $q, int $len = 110): array
{
    $text = search_plain($html);
    if ($text === '') {
        return ['html' => '', 'hit' => false];
    }

    $terms = search_terms($q);
    $pos = -1;
    $hitTerm = '';
    foreach ($terms as $t) {
        $p = mb_stripos($text, $t, 0, 'UTF-8');
        if ($p !== false && ($pos === -1 || $p < $pos)) {
            $pos = $p;
            $hitTerm = $t;
        }
    }

    if ($pos === -1) {
        return ['html' => e(mb_substr($text, 0, $len, 'UTF-8') . (mb_strlen($text, 'UTF-8') > $len ? '…' : '')), 'hit' => false];
    }

    // 命中词前面留 36 个字
    $start = max(0, $pos - 36);
    $chunk = mb_substr($text, $start, $len, 'UTF-8');
    $prefix = $start > 0 ? '…' : '';
    $suffix = ($start + $len) < mb_strlen($text, 'UTF-8') ? '…' : '';

    return ['html' => $prefix . highlight_terms($chunk, $terms) . $suffix, 'hit' => true];
}

/** 把命中词包成 <mark>（先转义再高亮，避免 XSS） */
function highlight_terms(string $text, array $terms): string
{
    $escaped = e($text);
    foreach ($terms as $t) {
        $tLen = mb_strlen($t, 'UTF-8');
        if ($tLen === 0) {
            continue;
        }
        $q = e($t); // 转义后的形态，与正文转义结果一致
        $pattern = '/' . preg_quote($q, '/') . '/iu';
        $escaped = preg_replace($pattern, '<mark>$0</mark>', $escaped, -1, $count);
    }
    return $escaped;
}

/** 标题高亮（标题短，直接整体处理） */
function highlight_title(string $title, string $q): string
{
    if ($q === '' || $title === '') {
        return e($title);
    }
    return highlight_terms($title, search_terms($q));
}
