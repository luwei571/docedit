<?php
/**
 * 从 .docx 的 word/document.xml 里抽「版式提示」：对齐 / 缩进 / 表格列宽
 *
 * mammoth 只做语义转换，这三样它不映射。这里按文档顺序把信息抽出来，
 * 前端再按「文字内容」匹配回 mammoth 生成的 HTML 上——
 * 用文本匹配而不是顺序匹配，是因为空段落会被 mammoth 丢掉，顺序对不齐。
 */

const DOCX_W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

function docx_layout(string $path): array
{
    $empty = ['paragraphs' => [], 'tables' => []];

    if (!class_exists('ZipArchive')) {
        return $empty;
    }

    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        return $empty;
    }
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();

    if ($xml === false || $xml === '') {
        return $empty;
    }

    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = $doc->loadXML($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$ok) {
        return $empty;
    }

    $xp = new DOMXPath($doc);
    $xp->registerNamespace('w', DOCX_W_NS);

    $paragraphs = [];
    foreach ($xp->query('//w:p') as $p) {
        if (count($paragraphs) >= 4000) {
            break;
        }
        $text = docx_node_text($xp, $p);
        if ($text === '') {
            continue;
        }

        $jc = '';
        $jcNode = $xp->query('./w:pPr/w:jc', $p)->item(0);
        if ($jcNode instanceof DOMElement) {
            $jc = (string)$jcNode->getAttributeNS(DOCX_W_NS, 'val');
        }

        $ind = 0;
        $indNode = $xp->query('./w:pPr/w:ind', $p)->item(0);
        if ($indNode instanceof DOMElement) {
            $left = (int)$indNode->getAttributeNS(DOCX_W_NS, 'left');
            $first = (int)$indNode->getAttributeNS(DOCX_W_NS, 'firstLine');
            $ind = max($left, $first);
        }

        // 字号：取段落内最大的 w:sz（半磅）
        $sz = 0;
        foreach ($xp->query('.//w:sz', $p) as $szNode) {
            $val = (int)$szNode->getAttributeNS(DOCX_W_NS, 'val');
            if ($val > $sz) {
                $sz = $val;
            }
        }

        // 行距：auto 时 w:line 是 1/240 行；exact/atLeast 时是 twips
        $lh = 0;
        $lhr = 'auto';
        $spNode = $xp->query('./w:pPr/w:spacing', $p)->item(0);
        if ($spNode instanceof DOMElement) {
            $line = (int)$spNode->getAttributeNS(DOCX_W_NS, 'line');
            $rule = (string)$spNode->getAttributeNS(DOCX_W_NS, 'lineRule');
            if ($line > 0) {
                if ($rule === 'exact' || $rule === 'atLeast') {
                    $lh = round($line / 20, 1);
                    $lhr = $rule;
                } else {
                    $lh = round($line / 240, 2);
                    $lhr = 'auto';
                }
            }
        }

        if ($jc === '' && $ind <= 0 && $sz <= 0 && $lh <= 0) {
            continue;   // 没有版式信息就不用给前端
        }

        $paragraphs[] = [
            't'   => $text,
            'jc'  => $jc,
            'ind' => $ind,
            'sz'  => $sz > 0 ? round($sz / 2, 1) : 0,
            'lh'  => $lh,
            'lhr' => $lhr,
        ];
    }

    $tables = [];
    foreach ($xp->query('//w:tbl') as $tbl) {
        if (count($tables) >= 500) {
            break;
        }
        $widths = [];
        foreach ($xp->query('./w:tblGrid/w:gridCol', $tbl) as $col) {
            $w = (int)$col->getAttributeNS(DOCX_W_NS, 'w');
            if ($w > 0) {
                $widths[] = $w;
            }
        }
        if (!$widths) {
            continue;
        }

        $rows = $xp->query('./w:tr', $tbl);
        $rowCount = $rows->length;
        $firstCell = '';
        $firstRow = $rows->item(0);
        if ($firstRow instanceof DOMElement) {
            $cell = $xp->query('./w:tc', $firstRow)->item(0);
            if ($cell instanceof DOMElement) {
                $firstCell = docx_node_text($xp, $cell);
            }
        }

        // 合并单元格：按 XML 原始单元格顺序记录并计算跨行/跨列
        $cells = [];        // 所有单元格：r / ci / c（视觉列）/ cs / vm
        $cellCounts = [];   // 每行原始单元格数，前端用来判断能否安全套用
        for ($r = 0; $r < $rowCount; $r++) {
            $tr = $rows->item($r);
            if (!$tr instanceof DOMElement) {
                continue;
            }
            $tcs = $xp->query('./w:tc', $tr);
            $cellCounts[$r] = $tcs->length;
            $colPos = 0;
            for ($ci = 0; $ci < $tcs->length; $ci++) {
                $tc = $tcs->item($ci);
                if (!$tc instanceof DOMElement) {
                    continue;
                }
                $cs = 1;
                $gs = $xp->query('./w:tcPr/w:gridSpan', $tc)->item(0);
                if ($gs instanceof DOMElement) {
                    $cs = max(1, (int)$gs->getAttributeNS(DOCX_W_NS, 'val'));
                }
                $vm = 'none';
                $vmNode = $xp->query('./w:tcPr/w:vMerge', $tc)->item(0);
                if ($vmNode instanceof DOMElement) {
                    $v = (string)$vmNode->getAttributeNS(DOCX_W_NS, 'val');
                    $vm = ($v === 'restart') ? 'restart' : 'continue';
                }
                $cells[] = ['r' => $r, 'ci' => $ci, 'c' => $colPos, 'cs' => $cs, 'vm' => $vm];
                $colPos += $cs;
            }
        }

        $merges = [];
        $removes = [];
        foreach ($cells as $cell) {
            if ($cell['vm'] === 'continue') {
                $removes[] = ['r' => $cell['r'], 'ci' => $cell['ci']];
                continue;
            }
            $rs = 1;
            if ($cell['vm'] === 'restart') {
                for ($r = $cell['r'] + 1; $r < $rowCount; $r++) {
                    $below = null;
                    foreach ($cells as $c2) {
                        if ($c2['r'] === $r && $c2['c'] === $cell['c']) {
                            $below = $c2;
                            break;
                        }
                    }
                    if ($below && $below['vm'] === 'continue') {
                        $rs++;
                    } else {
                        break;
                    }
                }
            }
            if ($cell['cs'] > 1 || $rs > 1) {
                $merges[] = ['r' => $cell['r'], 'ci' => $cell['ci'], 'cs' => $cell['cs'], 'rs' => $rs];
            }
        }

        $tables[] = [
            'w'     => $widths,
            'rows'  => $rowCount,
            'first' => $firstCell,
            'counts'=> $cellCounts,
            'merges'=> $merges,
            'removes'=> $removes,
        ];
    }

    return ['paragraphs' => $paragraphs, 'tables' => $tables];
}

/** 段落文字：w:t 拼接，w:tab / w:br 当空格 */
function docx_node_text(DOMXPath $xp, DOMNode $node): string
{
    $out = '';
    foreach ($xp->query('.//w:t | .//w:tab | .//w:br', $node) as $n) {
        if ($n->localName === 't') {
            $out .= $n->nodeValue;
        } else {
            $out .= ' ';
        }
    }
    $out = str_replace("\xC2\xA0", ' ', $out);
    $out = preg_replace('/\s+/u', ' ', $out) ?? $out;
    return trim($out);
}
