<?php
/**
 * 轻量文本 diff：按行做 LCS，再对成对的改动行做词级高亮。
 * 不追求 git 级精确，但足以看清两版“加了什么、删了什么”。
 */

function diff_html_to_text(string $html): string
{
    $html = preg_replace('/<(br|BR)\s*\/?>/', "\n", $html);
    $html = preg_replace('/<\/(p|div|h[1-6]|li|tr|blockquote|pre)>/i', "\n", $html);
    $html = preg_replace('/<(p|div|h[1-6]|li|tr|blockquote|pre)[^>]*>/i', "\n", $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\xC2\xA0", ' ', $text);
    $text = preg_replace("/\r\n|\r/", "\n", $text);
    $text = preg_replace('/[ \t]+/u', ' ', $text);
    $text = preg_replace("/\n{3,}/", "\n\n", $text);
    return trim($text);
}

function diff_lines(string $text): array
{
    $lines = explode("\n", $text);
    return array_map(function ($l) { return rtrim($l); }, $lines);
}

/** 返回 op：same / del / add，每项 text */
function text_diff_ops(string $old, string $new): array
{
    $a = diff_lines($old);
    $b = diff_lines($new);
    $n = count($a);
    $m = count($b);
    $ops = [];
    if ($n === 0 && $m === 0) return $ops;

    // 行数过多时退化为整段删除 + 整段新增，避免 LCS 爆内存
    if ($n * $m > 250000) {
        foreach ($a as $line) $ops[] = ['type' => 'del', 'text' => $line];
        foreach ($b as $line) $ops[] = ['type' => 'add', 'text' => $line];
        return $ops;
    }

    $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $dp[$i][$j] = ($a[$i] === $b[$j])
                ? $dp[$i + 1][$j + 1] + 1
                : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
        }
    }
    $i = 0; $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j]) {
            $ops[] = ['type' => 'same', 'text' => $a[$i]];
            $i++; $j++;
        } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
            $ops[] = ['type' => 'del', 'text' => $a[$i++]];
        } else {
            $ops[] = ['type' => 'add', 'text' => $b[$j++]];
        }
    }
    while ($i < $n) $ops[] = ['type' => 'del', 'text' => $a[$i++]];
    while ($j < $m) $ops[] = ['type' => 'add', 'text' => $b[$j++]];
    return $ops;
}

/**
 * 把 ops 排成左右两栏：连续的 del / add 按行对齐。
 * @return array<int,array{left:?string,right:?string,type:string}>
 */
function text_diff_pairs(array $ops): array
{
    $pairs = [];
    $i = 0;
    $count = count($ops);
    while ($i < $count) {
        $op = $ops[$i];
        if ($op['type'] === 'same') {
            $pairs[] = ['left' => $op['text'], 'right' => $op['text'], 'type' => 'same'];
            $i++;
            continue;
        }
        $dels = []; $adds = [];
        while ($i < $count && $ops[$i]['type'] === 'del') { $dels[] = $ops[$i]['text']; $i++; }
        while ($i < $count && $ops[$i]['type'] === 'add') { $adds[] = $ops[$i]['text']; $i++; }
        $max = max(count($dels), count($adds));
        for ($k = 0; $k < $max; $k++) {
            $pairs[] = [
                'left' => $dels[$k] ?? null,
                'right' => $adds[$k] ?? null,
                'type' => 'change',
            ];
        }
    }
    return $pairs;
}

/** 词级 diff：给一对改动行生成带 del/ins 的 HTML */
function diff_inline_html(?string $left, ?string $right): array
{
    if ($left === null) return ['', htmlspecialchars($right ?? '', ENT_QUOTES, 'UTF-8')];
    if ($right === null) return [htmlspecialchars($left, ENT_QUOTES, 'UTF-8'), ''];
    if ($left === $right) {
        $h = htmlspecialchars($left, ENT_QUOTES, 'UTF-8');
        return [$h, $h];
    }
    // 按字符切，中文按字、英文按词
    $tokenize = function (string $s): array {
        if (preg_match_all('/[A-Za-z0-9_]+|[\x{4e00}-\x{9fa5}]|[\s]+|./u', $s, $m)) {
            return $m[0];
        }
        return preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    };
    $a = $tokenize($left);
    $b = $tokenize($right);
    $n = count($a); $m = count($b);
    if ($n * $m > 40000) {
        return [
            '<span class="diff-del">' . htmlspecialchars($left, ENT_QUOTES, 'UTF-8') . '</span>',
            '<span class="diff-add">' . htmlspecialchars($right, ENT_QUOTES, 'UTF-8') . '</span>',
        ];
    }
    $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $dp[$i][$j] = ($a[$i] === $b[$j]) ? $dp[$i + 1][$j + 1] + 1 : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
        }
    }
    $l = ''; $r = '';
    $i = 0; $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j]) {
            $e = htmlspecialchars($a[$i], ENT_QUOTES, 'UTF-8');
            $l .= $e; $r .= $e;
            $i++; $j++;
        } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
            $l .= '<span class="diff-del">' . htmlspecialchars($a[$i++], ENT_QUOTES, 'UTF-8') . '</span>';
        } else {
            $r .= '<span class="diff-add">' . htmlspecialchars($b[$j++], ENT_QUOTES, 'UTF-8') . '</span>';
        }
    }
    while ($i < $n) $l .= '<span class="diff-del">' . htmlspecialchars($a[$i++], ENT_QUOTES, 'UTF-8') . '</span>';
    while ($j < $m) $r .= '<span class="diff-add">' . htmlspecialchars($b[$j++], ENT_QUOTES, 'UTF-8') . '</span>';
    return [$l, $r];
}
