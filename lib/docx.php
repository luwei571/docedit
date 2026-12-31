<?php
/**
 * HTML → .docx（最小可用 OOXML）
 *
 * 只做「站点正文 → Word 能打开的 docx」：
 * 段落、标题 1-3、加粗/斜体/下划线/删除线/高亮/行内代码、有序无序列表、
 * 引用、代码块、分隔线、表格、图片（data URI 与 /uploads 本地图）。
 * 不做：页眉页脚、批注、目录、编号自动域、精确分页——这些 HTML 里本来也没有。
 */

require_once __DIR__ . '/html.php';
require_once __DIR__ . '/util.php';

/** A4 可用版心宽度（twips）：11906 - 左右各 907 */
const DOCX_CONTENT_TWIPS = 10092;
/** 图片最大宽度（EMU）：1 英寸 = 914400 */
const DOCX_MAX_IMG_EMU = 6200000;

function docx_from_html(string $html, ?string $templatePath = null, array $opts = []): string
{
    $builder = new DocxBuilder();
    return $builder->build($html, $templatePath, $opts);
}

/** 模板里有没有正文锚点：'text'（{{正文}}）/ 'bookmark'（_ZKW_BODY）/ ''（没有） */
function docx_template_anchor(string $path): string
{
    $builder = new DocxBuilder();
    return $builder->template_anchor_mode($path);
}

final class DocxBuilder
{
    private array $media = [];      // ['name'=>'image1.png','data'=>binary]
    private array $rels = [];       // [rid => target]
    private int $imgSeq = 0;
    private int $docPrSeq = 0;
    private int $relSeq = 10;
    private bool $forceBold = false;   // 表头单元格加粗用

    public function build(string $html, ?string $templatePath = null, array $opts = []): string
    {
        // 模板：拿一份现成 .docx 当壳，正文替换掉，页眉页脚 / 页面设置 / 主题字体全部沿用
        $template = null;
        if ($templatePath !== null && $templatePath !== '' && is_file($templatePath) && class_exists('ZipArchive')) {
            $template = $this->load_template($templatePath);
            if ($template) {
                $this->relSeq = $template['maxRid'] + 1;    // 图片 rId 不能和模板里已有的撞
            }
        }

        $body = $this->render_blocks($html);

        if (trim(strip_tags($html)) === '' && strpos($html, '<img') === false && strpos($html, '<table') === false) {
            $body = $this->paragraph('');
        }

        $withFooter = !empty($opts['page_numbers']) && !$template;
        $withToc = !empty($opts['toc']) && !$template
            && preg_match_all('/<h[1-3]\b/i', $html) >= 1;

        if ($withToc) {
            $body = $this->toc_field() . $this->page_break() . $body;
        }

        // 正文最后补一个空段落：Word 里表格/图片结尾更稳
        $body .= $this->paragraph('');

        if ($template) {
            return $this->zip_with_template($body, $template);
        }

        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<w:document'
            . ' xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<w:body>' . $body . $this->sect_pr($withFooter) . '</w:body></w:document>';

        return $this->zip($document, $withFooter);
    }

    /* ------------------------------------------------------------------ 打包 */

    public function template_anchor_mode(string $path): string
    {
        if (!is_file($path) || !class_exists('ZipArchive')) {
            return '';
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return '';
        }
        $doc = (string)$zip->getFromName('word/document.xml');
        $zip->close();
        if (!preg_match('/<w:body(?:\s[^>]*)?>/', $doc, $m, PREG_OFFSET_CAPTURE)) {
            return '';
        }
        $start = $m[0][1] + strlen($m[0][0]);
        $close = strpos($doc, '</w:body>', $start);
        if ($close === false) {
            return '';
        }
        $anchor = $this->find_template_anchor(substr($doc, $start, $close - $start));
        return $anchor ? $anchor['mode'] : '';
    }

    private function zip(string $documentXml, bool $withFooter = false): string
    {
        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/>'
            . '<Default Extension="jpg" ContentType="image/jpeg"/>'
            . '<Default Extension="jpeg" ContentType="image/jpeg"/>'
            . '<Default Extension="gif" ContentType="image/gif"/>'
            . '<Default Extension="webp" ContentType="image/webp"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
            . ($withFooter ? '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>' : '')
            . '</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';

        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '<Relationship Id="rIdSettings" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>'
            . ($withFooter ? '<Relationship Id="rIdFooter" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>' : '');
        foreach ($this->rels as $rid => $target) {
            $rels .= '<Relationship Id="' . $rid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="' . $target . '"/>';
        }
        $rels .= '</Relationships>';

        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        if ($tmp === false) {
            throw new RuntimeException('无法创建临时文件');
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new RuntimeException('无法创建 docx 包');
        }
        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->addFromString('word/styles.xml', $this->styles_xml());
        $zip->addFromString('word/settings.xml', $this->settings_xml());
        if ($withFooter) {
            $zip->addFromString('word/footer1.xml', $this->footer_xml());
        }
        $zip->addFromString('word/_rels/document.xml.rels', $rels);
        foreach ($this->media as $m) {
            $zip->addFromString('word/media/' . $m['name'], $m['data']);
        }
        $zip->close();

        $bin = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $bin;
    }

    /* --------------------------------------------------------- 模板化导出 */

    /**
     * 读模板包：留下 document.xml 的壳（根标签 + body 前后）、最后一个 sectPr、全部部件
     */
    private function load_template(string $path): ?array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false || substr($name, -1) === '/') {
                continue;
            }
            $data = $zip->getFromIndex($i);
            if ($data === false) {
                continue;
            }
            $entries[$name] = $data;
        }
        $zip->close();

        if (!isset($entries['word/document.xml'])) {
            return null;
        }

        $doc = $entries['word/document.xml'];
        if (!preg_match('/<w:body(?:\s[^>]*)?>/', $doc, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $bodyStart = $m[0][1] + strlen($m[0][0]);
        $close = strpos($doc, '</w:body>', $bodyStart);
        if ($close === false) {
            return null;
        }

        $prefix = substr($doc, 0, $bodyStart);
        $suffix = substr($doc, $close + strlen('</w:body>'));
        $inside = substr($doc, $bodyStart, $close - $bodyStart);

        // 多节文档取最后一个 sectPr（页面设置 / 页眉页脚引用都在这里）
        $sectPr = '';
        if (preg_match_all('/<w:sectPr\b[^>]*\/>|<w:sectPr\b[\s\S]*?<\/w:sectPr>/', $inside, $mm)) {
            $sectPr = (string)end($mm[0]);
        }

        // 模板正文里的锚点：{{正文}} 段落，或书签 _ZKW_BODY。
        // 命中时只替换锚点这一段，封面、目录、落款都留在原处
        $anchor = $this->find_template_anchor($inside);
        $anchorPrefix = '';
        $anchorSuffix = '';
        if ($anchor) {
            $anchorPrefix = $prefix . substr($inside, 0, $anchor['start']);
            $anchorSuffix = substr($inside, $anchor['start'] + $anchor['len']) . '</w:body>' . $suffix;
        }

        $maxRid = 0;
        if (!empty($entries['word/_rels/document.xml.rels'])) {
            preg_match_all('/Id="rId(\d+)"/', $entries['word/_rels/document.xml.rels'], $rm);
            foreach ($rm[1] as $n) {
                $maxRid = max($maxRid, (int)$n);
            }
        }

        return [
            'entries' => $entries,
            'prefix'  => $prefix,
            'suffix'  => $suffix,
            'sectPr'  => $sectPr,
            'anchor'  => $anchor,
            'anchorPrefix' => $anchorPrefix,
            'anchorSuffix' => $anchorSuffix,
            'maxRid'  => $maxRid,
        ];
    }

    /** 找模板正文里的插入锚点；返回起始偏移与长度 */
    private function find_template_anchor(string $inside): ?array
    {
        if (!preg_match_all('/<w:p\b[^>]*>[\s\S]*?<\/w:p>/', $inside, $mm, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach ($mm[0] as $item) {
            $xml = (string)$item[0];
            $offset = (int)$item[1];
            $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $hasText = strpos($text, '{{正文}}') !== false;
            $hasBookmark = preg_match('/<w:bookmarkStart\b[^>]*w:name="_ZKW_BODY"/', $xml) === 1;
            if ($hasText || $hasBookmark) {
                return [
                    'start' => $offset,
                    'len'   => strlen($xml),
                    'mode'  => $hasText ? 'text' : 'bookmark',
                ];
            }
        }
        return null;
    }

    private function zip_with_template(string $body, array $template): string
    {
        $entries = $template['entries'];

        if (!empty($template['anchor'])) {
            // 锚点模式：封面 / 目录 / 落款原样保留，只替换 {{正文}} 那一段
            $entries['word/document.xml'] = $this->ensure_namespaces($template['anchorPrefix'])
                . $body
                . $template['anchorSuffix'];
        } else {
            $entries['word/document.xml'] = $this->ensure_namespaces($template['prefix'])
                . $body
                . ($template['sectPr'] !== '' ? $template['sectPr'] : $this->sect_pr())
                . '</w:body>' . $template['suffix'];
        }

        // 模板样式表里缺 TableGrid / Heading1-3 时补上（已有的同名样式绝不覆盖），
        // 否则表格会变成无框、标题会退回正文字号
        $styles = (string)($entries['word/styles.xml'] ?? '');
        if ($styles !== '' && strpos($styles, '</w:styles>') !== false) {
            $add = '';
            foreach (['TableGrid', 'Heading1', 'Heading2', 'Heading3'] as $styleId) {
                if (strpos($styles, 'w:styleId="' . $styleId . '"') !== false) {
                    continue;
                }
                if ($styleId === 'TableGrid') {
                    $add .= $this->table_grid_style_xml();
                } else {
                    $add .= $this->heading_style_xml((int)substr($styleId, -1));
                }
            }
            if ($add !== '') {
                $entries['word/styles.xml'] = str_replace('</w:styles>', $add . '</w:styles>', $styles);
            }
        }

        // 模板里如果有目录域，让 Word 打开时提示更新域，页码才会刷新
        $settings = (string)($entries['word/settings.xml'] ?? '');
        if ($settings !== '' && strpos($settings, 'w:updateFields') === false
            && strpos($settings, '</w:settings>') !== false) {
            $entries['word/settings.xml'] = str_replace('</w:settings>', '<w:updateFields w:val="true"/></w:settings>', $settings);
        }

        foreach ($this->media as $m) {
            $entries['word/media/' . $m['name']] = $m['data'];
        }

        if ($this->rels) {
            $add = '';
            foreach ($this->rels as $rid => $target) {
                $add .= '<Relationship Id="' . $rid . '"'
                    . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
                    . ' Target="' . $target . '"/>';
            }
            $relsXml = $entries['word/_rels/document.xml.rels'] ?? '';
            if ($relsXml === '' || strpos($relsXml, '</Relationships>') === false) {
                $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                    . $add . '</Relationships>';
            } else {
                $relsXml = str_replace('</Relationships>', $add . '</Relationships>', $relsXml);
            }
            $entries['word/_rels/document.xml.rels'] = $relsXml;
        }

        // 模板的 Content_Types 里可能缺 png/jpeg 这类图片默认项
        $mimes = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];
        $ct = (string)($entries['[Content_Types].xml'] ?? '');
        $ctAdd = '';
        foreach ($mimes as $ext => $mime) {
            if (stripos($ct, 'Extension="' . $ext . '"') === false) {
                $ctAdd .= '<Default Extension="' . $ext . '" ContentType="' . $mime . '"/>';
            }
        }
        if ($ctAdd !== '' && strpos($ct, '</Types>') !== false) {
            $entries['[Content_Types].xml'] = str_replace('</Types>', $ctAdd . '</Types>', $ct);
        }

        return $this->write_zip($entries);
    }

    /** 模板的 document.xml 根标签可能没声明我们用到的前缀，补上再拼正文 */
    private function ensure_namespaces(string $xml): string
    {
        $ns = [
            'w'   => 'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
            'r'   => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
            'wp'  => 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing',
            'a'   => 'http://schemas.openxmlformats.org/drawingml/2006/main',
            'pic' => 'http://schemas.openxmlformats.org/drawingml/2006/picture',
        ];
        $pos = strpos($xml, '<w:document');
        if ($pos === false) {
            return $xml;
        }
        $end = strpos($xml, '>', $pos);
        if ($end === false) {
            return $xml;
        }
        $tag = substr($xml, $pos, $end - $pos + 1);
        $add = '';
        foreach ($ns as $p => $uri) {
            if (strpos($tag, 'xmlns:' . $p . '=') === false) {
                $add .= ' xmlns:' . $p . '="' . $uri . '"';
            }
        }
        if ($add === '') {
            return $xml;
        }
        $newTag = substr($tag, 0, -1) . $add . '>';
        return substr($xml, 0, $pos) . $newTag . substr($xml, $end + 1);
    }

    private function write_zip(array $entries): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        if ($tmp === false) {
            throw new RuntimeException('无法创建临时文件');
        }
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new RuntimeException('无法创建 docx 包');
        }
        foreach ($entries as $name => $data) {
            $zip->addFromString($name, (string)$data);
        }
        $zip->close();

        $bin = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $bin;
    }

    private function sect_pr(bool $withFooter = false): string
    {
        // A4（11906 × 16838 twips），上下 1.8cm、左右 1.6cm
        return '<w:sectPr>'
            . ($withFooter ? '<w:footerReference w:type="default" r:id="rIdFooter"/>' : '')
            . '<w:pgSz w:w="11906" w:h="16838"/>'
            . '<w:pgMar w:top="1021" w:right="907" w:bottom="1021" w:left="907"'
            . ' w:header="851" w:footer="992" w:gutter="0"/>'
            . '<w:cols w:space="425"/>'
            . '<w:docGrid w:type="lines" w:linePitch="312"/>'
            . '</w:sectPr>';
    }

    private function toc_field(): string
    {
        return '<w:p><w:pPr><w:jc w:val="center"/></w:pPr>'
            . '<w:r><w:rPr><w:b/><w:sz w:val="32"/></w:rPr><w:t>目录</w:t></w:r>'
            . '</w:p><w:p>'
            . '<w:r><w:fldChar w:fldCharType="begin" w:dirty="true"/></w:r>'
            . '<w:r><w:instrText xml:space="preserve"> TOC \\o "1-3" \\h \\z \\u </w:instrText></w:r>'
            . '<w:r><w:fldChar w:fldCharType="separate"/></w:r>'
            . '<w:r><w:t>目录将在 Word 中生成；如未显示，请右键选择“更新域”。</w:t></w:r>'
            . '<w:r><w:fldChar w:fldCharType="end"/></w:r>'
            . '</w:p>';
    }

    private function page_break(): string
    {
        return '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
    }

    private function settings_xml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:updateFields w:val="true"/>'
            . '</w:settings>';
    }

    private function footer_xml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<w:p><w:pPr><w:jc w:val="center"/></w:pPr>'
            . '<w:r><w:rPr><w:sz w:val="18"/><w:color w:val="808080"/></w:rPr>'
            . '<w:fldChar w:fldCharType="begin"/></w:r>'
            . '<w:r><w:instrText xml:space="preserve"> PAGE </w:instrText></w:r>'
            . '<w:r><w:fldChar w:fldCharType="separate"/></w:r>'
            . '<w:r><w:rPr><w:sz w:val="18"/><w:color w:val="808080"/></w:rPr><w:t>1</w:t></w:r>'
            . '<w:r><w:fldChar w:fldCharType="end"/></w:r>'
            . '</w:p></w:ftr>';
    }

    private function styles_xml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr>'
            . '<w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:eastAsia="宋体" w:cs="Calibri"/>'
            . '<w:sz w:val="21"/><w:szCs w:val="21"/>'
            . '</w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:line="330" w:lineRule="auto" w:after="120"/></w:pPr></w:pPrDefault>'
            . '</w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . $this->heading_styles_xml()
            . '<w:style w:type="paragraph" w:styleId="Quote"><w:name w:val="Quote"/><w:basedOn w:val="Normal"/>'
            . '<w:pPr><w:ind w:left="420" w:right="420"/><w:spacing w:before="120" w:after="120"/></w:pPr>'
            . '<w:rPr><w:color w:val="555555"/><w:i/></w:rPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Code"><w:name w:val="Code"/><w:basedOn w:val="Normal"/>'
            . '<w:pPr><w:shd w:val="clear" w:color="auto" w:fill="F5F5F5"/><w:spacing w:line="240" w:lineRule="auto"/></w:pPr>'
            . '<w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:eastAsia="宋体"/><w:sz w:val="19"/><w:szCs w:val="19"/></w:rPr></w:style>'
            . '<w:style w:type="character" w:styleId="CodeChar"><w:name w:val="Code Char"/>'
            . '<w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas"/><w:shd w:val="clear" w:color="auto" w:fill="F2F2F2"/></w:rPr></w:style>'
            . $this->table_grid_style_xml()
            . '</w:styles>';
    }

    private function heading_styles_xml(): string
    {
        return $this->heading_style_xml(1) . $this->heading_style_xml(2) . $this->heading_style_xml(3);
    }

    private function heading_style_xml(int $level): string
    {
        $map = [
            1 => ['32', '240', '120'],
            2 => ['30', '200', '100'],
            3 => ['28', '160', '80'],
        ];
        [$size, $before, $after] = $map[$level];
        return '<w:style w:type="paragraph" w:styleId="Heading' . $level . '">'
            . '<w:name w:val="heading ' . $level . '"/><w:basedOn w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:keepNext/><w:spacing w:before="' . $before . '" w:after="' . $after . '"/>'
            . '<w:outlineLvl w:val="' . ($level - 1) . '"/></w:pPr>'
            . '<w:rPr><w:b/><w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/></w:rPr></w:style>';
    }

    /** 表格边框依赖这个样式，模板导出时模板的 styles.xml 里可能没有，要补进去 */
    private function table_grid_style_xml(): string    {
        return '<w:style w:type="table" w:styleId="TableGrid"><w:name w:val="Table Grid"/>'
            . '<w:tblPr>' . $this->table_borders_xml() . '</w:tblPr></w:style>';
    }

    /** 直接写在表格上的边框，避免模板缺 TableGrid 样式时表格变成无框 */
    private function table_borders_xml(): string
    {
        return '<w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:left w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:right w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="BFBFBF"/>'
            . '</w:tblBorders>';
    }

    /* -------------------------------------------------------------- 块级渲染 */

    private function render_blocks(string $html): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8" ?><div id="dxroot">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = null;
        foreach ($doc->getElementsByTagName('div') as $div) {
            if ($div->getAttribute('id') === 'dxroot') { $root = $div; break; }
        }
        if (!$root) {
            return $this->paragraph($this->runs_from_text($html));
        }
        return $this->block_children($root);
    }

    private function block_children(DOMNode $parent, string $listPrefix = '', int $indent = 0): string
    {
        $out = '';
        foreach ($parent->childNodes as $child) {
            $out .= $this->block_node($child, $listPrefix, $indent);
        }
        return $out;
    }

    private function block_node(DOMNode $node, string $listPrefix = '', int $indent = 0): string
    {
        if ($node instanceof DOMText) {
            $text = trim($node->nodeValue ?? '');
            return $text === '' ? '' : $this->paragraph($this->runs_from_text($text), $indent);
        }
        if (!$node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->nodeName);

        // 标题
        if (preg_match('/^h([1-4])$/', $tag, $m)) {
            $id = 'Heading' . min(3, (int)$m[1]);
            $opt = $this->block_layout($node);
            $opt['style'] = $id;
            return $this->paragraph($this->runs($node, []), 0, $opt);
        }

        if ($tag === 'p' || $tag === 'div' || $tag === 'figcaption' || $tag === 'section' || $tag === 'article') {
            $inner = $this->runs($node, []);
            if ($inner === '' && $tag !== 'p') {
                return $this->block_children($node, $listPrefix, $indent);
            }
            return $this->paragraph($inner, $indent, $this->block_layout($node));
        }

        if ($tag === 'ul' || $tag === 'ol') {
            return $this->render_list($node, $tag === 'ol', $indent);
        }

        if ($tag === 'blockquote') {
            return $this->block_children($node, '', $indent + 1);
        }

        if ($tag === 'pre') {
            $code = html_entity_decode($node->textContent ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $code = str_replace(["\r\n", "\r"], "\n", $code);
            $out = '';
            foreach (explode("\n", rtrim($code, "\n")) as $line) {
                $out .= $this->paragraph($this->runs_from_text($line), 0, ['style' => 'Code']);
            }
            return $out;
        }

        if ($tag === 'table') {
            return $this->render_table($node);
        }

        if ($tag === 'hr') {
            return '<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="CCCCCC"/></w:pBdr></w:pPr></w:p>';
        }

        if ($tag === 'img') {
            $drawing = $this->image_run($node);
            return $drawing === '' ? '' : '<w:p><w:pPr><w:jc w:val="center"/></w:pPr>' . $drawing . '</w:p>';
        }

        if ($tag === 'figure') {
            return $this->block_children($node, $listPrefix, $indent);
        }

        if ($tag === 'br') {
            return '';
        }

        // 其它（span / strong 等）按行内块处理
        return $this->paragraph($this->runs($node, []), $indent);
    }

    private function render_list(DOMElement $list, bool $ordered, int $indent): string
    {
        $out = '';
        $n = 1;
        foreach ($list->childNodes as $li) {
            if (!$li instanceof DOMElement || strtolower($li->nodeName) !== 'li') {
                continue;
            }
            $prefix = $ordered ? ($n . '. ') : '• ';
            $sub = '';
            foreach ($li->childNodes as $c) {
                if ($c instanceof DOMElement && in_array(strtolower($c->nodeName), ['ul', 'ol'], true)) {
                    $sub .= $this->render_list($c, strtolower($c->nodeName) === 'ol', $indent + 1);
                }
            }
            // 直接文本与行内元素
            $direct = [];
            foreach ($li->childNodes as $c) {
                if ($c instanceof DOMElement && in_array(strtolower($c->nodeName), ['ul', 'ol'], true)) {
                    continue;
                }
                if ($c instanceof DOMElement && in_array(strtolower($c->nodeName), ['p', 'div'], true)) {
                    $direct[] = ['p', $c];
                } else {
                    $direct[] = ['i', $c];
                }
            }

            $inline = '';
            $blocks = '';
            foreach ($direct as [$kind, $node]) {
                if ($kind === 'p') {
                    $blocks .= $this->paragraph($this->runs($node, []), $indent + 1);
                } else {
                    $inline .= ($node instanceof DOMText)
                        ? $this->run_node($node, [])
                        : $this->runs($node, []);
                }
            }
            if (trim(strip_tags($inline)) !== '' || $inline === '') {
                // 前缀符号与首个段落合并
                $out .= $this->paragraph($this->runs_from_text($prefix) . $inline, $indent + 1);
            }
            $out .= $blocks . $sub;
            $n++;
        }
        return $out;
    }

    private function render_table(DOMElement $table): string
    {
        $rows = [];
        $walker = function (DOMNode $node, array &$rows) use (&$walker) {
            foreach ($node->childNodes as $child) {
                if (!$child instanceof DOMElement) continue;
                $t = strtolower($child->nodeName);
                if ($t === 'tr') {
                    $cells = [];
                    foreach ($child->childNodes as $cell) {
                        if ($cell instanceof DOMElement && in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                            $cells[] = $cell;
                        }
                    }
                    $rows[] = $cells;
                } elseif (in_array($t, ['thead', 'tbody', 'tfoot'], true)) {
                    $walker($child, $rows);
                }
            }
        };
        $walker($table, $rows);

        $cols = 0;
        foreach ($rows as $cells) { $cols = max($cols, count($cells)); }
        if ($cols === 0) {
            return '';
        }
        $colW = intdiv(DOCX_CONTENT_TWIPS, $cols);

        // 列宽：优先用首行单元格的 colwidth（编辑器输出的是像素），否则等分
        $px = [];
        if (!empty($rows[0])) {
            foreach ($rows[0] as $cell) {
                $span = max(1, (int)$cell->getAttribute('colspan'));
                $cw = trim($cell->getAttribute('colwidth'));
                $parts = $cw !== '' ? array_map('intval', explode(',', $cw)) : [];
                for ($i = 0; $i < $span; $i++) {
                    $px[] = $parts[$i] ?? ($parts[0] ?? 0);
                }
            }
        }
        $cols = max($cols, count($px));
        $widths = [];
        $sumPx = array_sum($px);
        if (count($px) === $cols && $sumPx > 0) {
            // px → twips 是 15 倍；比版心还宽才等比缩，否则保持原列宽，别把窄表拉满
            $twips = $sumPx * 15;
            $scale = $twips > DOCX_CONTENT_TWIPS ? (DOCX_CONTENT_TWIPS / $twips) : 1.0;
            foreach ($px as $p) {
                $widths[] = max(60, (int)round($p * 15 * $scale));
            }
        } else {
            for ($i = 0; $i < $cols; $i++) {
                $widths[] = $colW;
            }
        }

        $grid = '<w:tblGrid>';
        foreach ($widths as $w) { $grid .= '<w:gridCol w:w="' . $w . '"/>'; }
        $grid .= '</w:tblGrid>';

        $body = '';
        foreach ($rows as $cells) {
            $tr = '<w:tr><w:trPr><w:trHeight w:val="340" w:hRule="atLeast"/></w:trPr>';
            $ci = 0;
            foreach ($cells as $cell) {
                $isHead = strtolower($cell->nodeName) === 'th';
                $span = max(1, (int)$cell->getAttribute('colspan'));
                $cellW = 0;
                for ($i = $ci; $i < $ci + $span && $i < $cols; $i++) {
                    $cellW += $widths[$i];
                }
                if ($cellW <= 0) {
                    $cellW = $colW;
                }
                $tcPr = '<w:tcW w:w="' . $cellW . '" w:type="dxa"/>';
                if ($span > 1) {
                    $tcPr .= '<w:gridSpan w:val="' . $span . '"/>';
                }
                $tcPr .= '<w:vAlign w:val="top"/>';
                $tr .= '<w:tc><w:tcPr>' . $tcPr . '</w:tcPr>';
                $this->forceBold = $isHead;
                $inner = $this->block_children($cell);
                $this->forceBold = false;
                if ($inner === '') {
                    $inner = $this->paragraph('');
                }
                $tr .= $inner . '</w:tc>';
                $ci += $span;
            }
            // 补齐缺的格，表格结构更稳
            for ($i = $ci; $i < $cols; $i++) {
                $tr .= '<w:tc><w:tcPr><w:tcW w:w="' . $widths[$i] . '" w:type="dxa"/></w:tcPr><w:p/></w:tc>';
            }
            $tr .= '</w:tr>';
            $body .= $tr;
        }

        return '<w:tbl><w:tblPr><w:tblStyle w:val="TableGrid"/>' . $this->table_borders_xml()
            . '<w:tblW w:w="' . array_sum($widths) . '" w:type="dxa"/>'
            . '<w:tblLayout w:type="fixed"/></w:tblPr>'
            . $grid . $body . '</w:tbl>' . $this->paragraph('');
    }

    /* -------------------------------------------------------------- 行内渲染 */

    private function runs(DOMNode $node, array $fmt): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= $this->run_node($child, $fmt);
        }
        return $out;
    }

    private function run_node(DOMNode $node, array $fmt): string
    {
        if ($node instanceof DOMText) {
            return $this->text_run($node->nodeValue ?? '', $fmt);
        }
        if (!$node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->nodeName);

        if ($tag === 'br') {
            return '<w:r><w:br/></w:r>';
        }
        if ($tag === 'img') {
            return $this->image_run($node);
        }
        if ($tag === 'ul' || $tag === 'ol') {
            // 段落里的列表交给块级处理，这里忽略
            return '';
        }

        if (in_array($tag, ['strong', 'b'], true)) { $fmt['b'] = true; }
        if (in_array($tag, ['em', 'i'], true)) { $fmt['i'] = true; }
        if ($tag === 'u') { $fmt['u'] = true; }
        if (in_array($tag, ['s', 'strike', 'del'], true)) { $fmt['strike'] = true; }
        if ($tag === 'mark') { $fmt['mark'] = true; }
        if (in_array($tag, ['code', 'kbd', 'samp'], true)) { $fmt['code'] = true; }

        return $this->runs($node, $fmt);
    }

    private function runs_from_text(string $text): string
    {
        return $this->text_run($text, []);
    }

    private function text_run(string $text, array $fmt): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '';
        if ($text === '') {
            return '';
        }

        $rPr = '';
        if ($this->forceBold && empty($fmt['b'])) { $fmt['b'] = true; }
        if (!empty($fmt['code'])) $rPr .= '<w:rStyle w:val="CodeChar"/>';
        if (!empty($fmt['b'])) $rPr .= '<w:b/><w:bCs/>';
        if (!empty($fmt['i'])) $rPr .= '<w:i/><w:iCs/>';
        if (!empty($fmt['u'])) $rPr .= '<w:u w:val="single"/>';
        if (!empty($fmt['strike'])) $rPr .= '<w:strike/>';
        if (!empty($fmt['mark'])) $rPr .= '<w:highlight w:val="yellow"/>';

        $t = '<w:t xml:space="preserve">' . docx_esc($text) . '</w:t>';
        return '<w:r>' . ($rPr !== '' ? '<w:rPr>' . $rPr . '</w:rPr>' : '') . $t . '</w:r>';
    }

    /** 段落上的对齐 / 缩进（来自编辑器 HTML 的 style 与 data-indent） */
    private function block_layout(DOMElement $el): array
    {
        $opt = [];

        $style = strtolower($el->getAttribute('style'));
        if ($style !== '' && preg_match('/text-align\s*:\s*(left|center|right|justify)/', $style, $m)) {
            $align = $m[1];
            if ($align !== 'left') {
                $opt['jc'] = ($align === 'justify') ? 'both' : $align;
            }
        }

        $indent = (int)$el->getAttribute('data-indent');
        if ($indent >= 1 && $indent <= 6) {
            $opt['indTwips'] = 420 * $indent;
        }

        return $opt;
    }

    private function paragraph(string $inner, int $indent = 0, array $opt = []): string
    {
        $pPr = '';
        if (!empty($opt['style'])) {
            $pPr .= '<w:pStyle w:val="' . $opt['style'] . '"/>';
        }
        if (!empty($opt['jc'])) {
            $pPr .= '<w:jc w:val="' . $opt['jc'] . '"/>';
        }
        $left = (int)($opt['indTwips'] ?? 0);
        if ($indent > 0) {
            $left = max($left, 420 * $indent);
        }
        if ($left > 0) {
            $pPr .= '<w:ind w:left="' . $left . '"' . ($indent > 0 ? ' w:hanging="420"' : '') . '/>';
        }
        // 标题直接写大纲级别：模板缺少 Heading 样式时，导航窗格与目录域也能识别层级
        if (!empty($opt['style']) && preg_match('/^Heading([1-3])$/', (string)$opt['style'], $hm)) {
            $pPr .= '<w:outlineLvl w:val="' . ((int)$hm[1] - 1) . '"/>';
        }
        if ($inner === '') {
            return '<w:p>' . ($pPr !== '' ? '<w:pPr>' . $pPr . '</w:pPr>' : '') . '</w:p>';
        }
        return '<w:p>' . ($pPr !== '' ? '<w:pPr>' . $pPr . '</w:pPr>' : '') . $inner . '</w:p>';
    }

    /* ------------------------------------------------------------------ 图片 */

    private function image_run(DOMElement $img): string
    {
        $src = trim($img->getAttribute('src'));
        if ($src === '') {
            return '';
        }

        $bin = null;
        $ext = 'png';

        if (preg_match('#^data:image/(png|jpe?g|gif|webp);base64,(.+)$#is', $src, $m)) {
            $bin = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
            $ext = strtolower($m[1]) === 'jpg' ? 'jpeg' : strtolower($m[1]);
        } elseif (preg_match('#^/uploads/[A-Za-z0-9/_.-]+$#', $src)) {
            $abs = UPLOAD_DIR . preg_replace('#^/uploads#', '', $src);
            $real = realpath($abs);
            $base = realpath(UPLOAD_DIR);
            if ($real && $base && str_starts_with($real, $base) && is_file($real)) {
                $bin = (string)file_get_contents($real);
                $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
                $ext = in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) ? $ext : 'png';
            }
        }

        if ($bin === null || $bin === '') {
            return '';
        }

        $this->imgSeq++;
        $name = 'image' . $this->imgSeq . '.' . ($ext === 'jpeg' ? 'jpeg' : $ext);
        $this->media[] = ['name' => $name, 'data' => $bin];
        $rid = 'rId' . ($this->relSeq++);
        $this->rels[$rid] = 'media/' . $name;

        [$w, $h] = docx_image_size($bin, $ext);
        if ($w <= 0 || $h <= 0) { $w = 600; $h = 400; }

        $cx = $w * 9525;
        $cy = $h * 9525;
        if ($cx > DOCX_MAX_IMG_EMU) {
            $k = DOCX_MAX_IMG_EMU / $cx;
            $cx = (int)round($cx * $k);
            $cy = (int)round($cy * $k);
        }

        $this->docPrSeq++;
        $id = $this->docPrSeq;

        return '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0">'
            . '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
            . '<wp:docPr id="' . $id . '" name="Picture ' . $id . '"/>'
            . '<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>'
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic>'
            . '<pic:nvPicPr><pic:cNvPr id="' . $id . '" name="' . $name . '"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic></a:graphicData></a:graphic>'
            . '</wp:inline></w:drawing></w:r>';
    }
}

/* ---------------------------------------------------------------- 小工具 */

function docx_esc(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** 读图片像素尺寸：PNG / JPEG / GIF 够用，其它给默认值 */
function docx_image_size(string $bin, string $ext): array
{
    $len = strlen($bin);

    if ($ext === 'png' && $len > 24 && substr($bin, 1, 3) === 'PNG') {
        $w = unpack('N', substr($bin, 16, 4))[1];
        $h = unpack('N', substr($bin, 20, 4))[1];
        return [(int)$w, (int)$h];
    }

    if ($ext === 'gif' && $len > 10) {
        $w = unpack('v', substr($bin, 6, 2))[1];
        $h = unpack('v', substr($bin, 8, 2))[1];
        return [(int)$w, (int)$h];
    }

    if (in_array($ext, ['jpeg', 'jpg'], true)) {
        $i = 2;
        while ($i < $len - 9) {
            if ($bin[$i] !== "\xFF") { $i++; continue; }
            $marker = ord($bin[$i + 1]);
            $size = unpack('n', substr($bin, $i + 2, 2))[1];
            if ($marker >= 0xC0 && $marker <= 0xCF && !in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                $h = unpack('n', substr($bin, $i + 5, 2))[1];
                $w = unpack('n', substr($bin, $i + 7, 2))[1];
                return [(int)$w, (int)$h];
            }
            $i += max(2, $size);
        }
    }

    return [600, 400];
}
