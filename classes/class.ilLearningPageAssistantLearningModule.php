<?php

declare(strict_types=1);

class ilLearningPageAssistantLearningModule
{
    public const CALLOUT_STYLES = [
        'Information' => 'native_block_information',
        'Attention' => 'native_block_attention',
        'Mnemonic' => 'native_block_mnemonic',
        'Example' => 'native_block_example',
        'Citation' => 'native_block_citation',
        'Remark' => 'native_block_remark',
        'Additional' => 'native_block_additional',
        'Background' => 'native_block_background',
        'AdvancedKnowledge' => 'native_block_advancedknowledge',
        'Excursus' => 'native_block_excursus',
        'Interaction' => 'native_block_interaction',
        'Literature' => 'native_block_literature',
        'Confirmation' => 'native_block_confirmation',
        'Block' => 'native_block_block',
        'Special' => 'native_block_special',
    ];

    /**
     * The boxes of the ILIAS standard content style that the plugin and the AI use, each for one function (see
     * callout_style_guidance_prompt): Confirmation for a short wrap-up, Additional for optional extension tasks and
     * Excursus for background knowledge have their own symbol or colour, so a page looks structured without an own style.
     */
    public const PRIMARY_CALLOUTS = ['Information', 'Mnemonic', 'Attention', 'Example', 'Citation', 'Interaction',
        'Confirmation', 'Additional', 'Excursus'];

    public const HEADING_STYLES = ['Headline1', 'Headline2', 'Headline3'];
    /** Inline style of the content style in which imported solutions stand out in colour, as on a worksheet. */
    public const SOLUTION_MARK = 'Attention';

    /**
     * A page created in the chapter list has no page content in the database until it is opened in the editor.
     * Before the assistant reads or writes such a page, its empty content is created, as the ILIAS editor would do.
     */
    public static function ensurePageObject(int $refId, int $pageId): void
    {
        if ($pageId <= 0 || ilLMObject::_lookupType($pageId) !== 'pg'
            || ilLMObject::_lookupContObjID($pageId) !== ilObject::_lookupObjId($refId) || ilPageObject::_exists('lm', $pageId)) {
            return;
        }
        $page = new ilLMPage();
        $page->setId($pageId);
        $page->setParentId(ilObject::_lookupObjId($refId));
        $page->setXMLContent('<PageObject></PageObject>');
        $page->create(false);
    }

    public static function canAppendPages(int $refId): bool
    {
        global $DIC;

        return !$DIC->user()->isAnonymous() && $refId > 0 && $DIC->repositoryTree()->isInTree($refId)
            && ilObject::_lookupType($refId, true) === 'lm' && $DIC->access()->checkAccess('write', '', $refId);
    }

    public static function readWord(string $path, string $title): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('word_document_invalid'));
        }
        try {
            $entry = $zip->statName('word/document.xml');
            if ($entry === false || $entry['size'] > 4 * 1024 * 1024) {
                throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('word_document_text_missing'));
            }
            $xml = $zip->getFromName('word/document.xml');
            $stylesEntry = $zip->statName('word/styles.xml');
            $stylesXml = $stylesEntry !== false && $stylesEntry['size'] <= 2 * 1024 * 1024
                ? $zip->getFromName('word/styles.xml') : null;
            $numberingEntry = $zip->statName('word/numbering.xml');
            $numberingXml = $numberingEntry !== false && $numberingEntry['size'] <= 1024 * 1024
                ? $zip->getFromName('word/numbering.xml') : null;
        } finally {
            $zip->close();
        }
        $document = new DOMDocument();
        if (!is_string($xml) || $xml === '' || stripos($xml, '<!DOCTYPE') !== false
            || !@$document->loadXML($xml, LIBXML_NONET) || $document->doctype !== null) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('word_document_read_failed'));
        }
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $xpath->registerNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
        $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $xpath->registerNamespace('v', 'urn:schemas-microsoft-com:vml');
        $xpath->registerNamespace('mc', 'http://schemas.openxmlformats.org/markup-compatibility/2006');
        [$media, $anchors, $skippedImages] = self::wordImages($path, $xpath);
        $numbering = [];
        if (is_string($numberingXml) && stripos($numberingXml, '<!DOCTYPE') === false) {
            $numberingDocument = new DOMDocument();
            if (@$numberingDocument->loadXML($numberingXml, LIBXML_NONET) && $numberingDocument->doctype === null) {
                $definitions = new DOMXPath($numberingDocument);
                $definitions->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                $abstracts = [];
                foreach ($definitions->query('/w:numbering/w:abstractNum/w:lvl') as $level) {
                    $id = $definitions->evaluate('string(../@w:abstractNumId)', $level);
                    $index = $definitions->evaluate('string(@w:ilvl)', $level);
                    $abstracts[$id][$index] = [
                        $definitions->evaluate('string(w:numFmt/@w:val)', $level),
                        max(1, (int) $definitions->evaluate('string(w:start/@w:val)', $level)),
                    ];
                }
                foreach ($definitions->query('/w:numbering/w:num') as $node) {
                    $id = $definitions->evaluate('string(@w:numId)', $node);
                    $abstract = $definitions->evaluate('string(w:abstractNumId/@w:val)', $node);
                    $numbering[$id] = $abstracts[$abstract] ?? [];
                }
            }
        }
        $styleSizes = [];
        if (is_string($stylesXml) && $stylesXml !== '' && stripos($stylesXml, '<!DOCTYPE') === false) {
            $stylesDocument = new DOMDocument();
            if (@$stylesDocument->loadXML($stylesXml, LIBXML_NONET) && $stylesDocument->doctype === null) {
                $styles = new DOMXPath($stylesDocument);
                $styles->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                foreach ($styles->query('/w:styles/w:style[@w:type="paragraph"]') as $styleNode) {
                    $id = $styles->evaluate('string(@w:styleId)', $styleNode);
                    $styleSizes[$id] = [
                        'size' => (int) $styles->evaluate('string(./w:rPr/w:sz/@w:val)', $styleNode),
                        'parent' => $styles->evaluate('string(./w:basedOn/@w:val)', $styleNode),
                    ];
                }
            }
        }
        $text = static function (DOMNode $node) use ($xpath): string {
            $parts = [];
            $lastBox = null;
            foreach ($xpath->query('.//*[self::w:t or self::w:br or self::w:tab]'
                . '[not(ancestor::mc:Fallback[parent::mc:AlternateContent/mc:Choice//w:t])]', $node) as $part) {
                $box = $xpath->query('ancestor::w:txbxContent[1]', $part)->item(0)?->getNodePath();
                if ($box !== $lastBox && $parts) {
                    $parts[] = "\n";
                }
                $lastBox = $box;
                $value = match ($part->localName) { 'br' => "\n", 'tab' => "\t", default => $part->textContent };
                if ($part->localName === 't'
                    && strcasecmp($xpath->evaluate('string(../w:rPr/w:rFonts/@w:ascii)', $part), 'Wingdings') === 0) {
                    $value = strtr($value, ["\u{F081}" => '①', "\u{F082}" => '②', "\u{F083}" => '③', "\u{F084}" => '④']);
                }
                if ($part->localName === 't' && preg_match('/^[−+-]?\d+$/uD', trim($value))
                    && $xpath->evaluate('string(../w:rPr/w:vertAlign/@w:val)', $part) === 'superscript') {
                    $value = '^{' . str_replace('−', '-', trim($value)) . '}';
                }
                $parts[] = $value;
            }
            return trim(implode('', $parts));
        };
        $listPositions = [];
        $paragraphText = static function (DOMNode $node) use ($xpath, $text, $numbering, &$listPositions): string {
            $content = $text($node);
            $id = $xpath->evaluate('string(./w:pPr/w:numPr/w:numId/@w:val)', $node);
            if ($content === '' || $id === '' || $id === '0') {
                return $content;
            }
            $level = (int) $xpath->evaluate('string(./w:pPr/w:numPr/w:ilvl/@w:val)', $node);
            [$format, $start] = $numbering[$id][$level] ?? ['bullet', 1];
            $position = $listPositions[$id][$level] ?? $start;
            $listPositions[$id][$level] = $position + 1;
            $prefix = match ($format) {
                'lowerLetter' => ($position <= 26 ? chr(96 + $position) : $position) . ') ',
                'upperLetter' => ($position <= 26 ? chr(64 + $position) : $position) . ') ',
                'decimal' => $position . '. ',
                default => '• ',
            };
            return $prefix . $content;
        };
        $blocks = [];
        foreach ($xpath->query('/w:document/w:body/w:p | /w:document/w:body/w:tbl') as $node) {
            $imageIds = $anchors[$node->getNodePath()] ?? [];
            if ($node->localName === 'tbl') {
                $rows = [];
                $colSpans = [];
                $widths = [];
                $nestedTables = [];
                $socialColumn = null;
                $grid = [];
                foreach ($xpath->query('./w:tblGrid/w:gridCol/@w:w', $node) as $width) {
                    $grid[] = max(0, (int) $width->nodeValue);
                }
                $gridWidth = array_sum($grid);
                $headerRows = 0;
                foreach ($xpath->query('./w:tr', $node) as $row) {
                    $cells = [];
                    $spans = [];
                    $cellWidths = [];
                    $column = 0;
                    foreach ($xpath->query('./w:tc', $row) as $cell) {
                        $paragraphs = [];
                        $cellTables = [];
                        foreach ($xpath->query('./w:p | ./w:tbl', $cell) as $child) {
                            if ($child->localName === 'p') {
                                $paragraphs[] = $paragraphText($child);
                                continue;
                            }
                            $nestedRows = [];
                            foreach ($xpath->query('./w:tr', $child) as $nestedRow) {
                                $nestedCells = [];
                                foreach ($xpath->query('./w:tc', $nestedRow) as $nestedCell) {
                                    $nestedCells[] = $text($nestedCell);
                                }
                                $nestedRows[] = $nestedCells;
                            }
                            $cellTables[] = $nestedRows;
                        }
                        $value = $paragraphs ? trim(implode("\n", $paragraphs)) : $text($cell);
                        if (preg_replace('/[\s-]+/u', '', mb_strtolower($value)) === 'sozialform') {
                            $socialColumn = $column;
                        }
                        if ($value === '' && $socialColumn === $column) {
                            $iconCount = $xpath->query('.//a:blip', $cell)->length;
                            $value = match ($iconCount) { 1 => 'Einzelarbeit', 2 => 'Partnerarbeit', default => '' };
                        }
                        if ($cellTables) {
                            $nestedTables[] = ['row' => count($rows), 'cell' => count($cells), 'tables' => $cellTables];
                        }
                        $cells[] = $value;
                        $span = max(1, min(63, (int) $xpath->evaluate('string(./w:tcPr/w:gridSpan/@w:val)', $cell)));
                        $spans[] = $span;
                        $width = $gridWidth > 0 ? array_sum(array_slice($grid, $column, $span)) : 0;
                        $cellWidths[] = $width > 0 ? round(100 * $width / $gridWidth, 2) : 0;
                        $column += $span;
                    }
                    if ($headerRows === count($rows) && $xpath->evaluate('boolean(./w:trPr/w:tblHeader)', $row)) {
                        $headerRows++;
                    }
                    $rows[] = $cells;
                    $colSpans[] = $spans;
                    $widths[] = $cellWidths;
                }
                if ($rows) {
                    $blocks[] = [
                        'text' => implode("\n", array_map(static fn(array $row): string => implode(' | ', $row), $rows)),
                        'heading' => 0, 'rows' => $rows, 'headerRows' => $headerRows ?: (self::looksLikeHeaderRow($rows) ? 1 : 0),
                        'colSpans' => $colSpans, 'widths' => $widths,
                        'nestedTables' => $nestedTables,
                        'imageIds' => $imageIds,
                    ];
                }
                continue;
            }
            $content = $text($node);
            if ($content === '' && !$imageIds) {
                continue;
            }
            $style = $xpath->evaluate('string(./w:pPr/w:pStyle/@w:val)', $node);
            $outline = $xpath->evaluate('string(./w:pPr/w:outlineLvl/@w:val)', $node);
            // Word names its heading styles in the language of the document, e.g. "heading1" or "berschrift1"
            // (vocab_word_heading_styles; the broken form appears when Word stores "Überschrift" without its first letter).
            $heading = preg_match('/^' . ilLearningPageAssistantVocabulary::pattern('word_heading_styles') . '\s*([1-9])$/iu', $style, $level)
                ? min(3, (int) $level[1]) : ($outline !== '' && (int) $outline < 9 ? min(3, (int) $outline + 1) : 0);
            $size = $heading > 0 ? (int) $xpath->evaluate(
                'string((./w:r[w:t]/w:rPr/w:sz/@w:val | ./w:pPr/w:rPr/w:sz/@w:val)[1])',
                $node
            ) : 0;
            if ($heading > 0 && $size === 0) {
                $seen = [];
                while (isset($styleSizes[$style]) && !isset($seen[$style])) {
                    $seen[$style] = true;
                    $size = $styleSizes[$style]['size'];
                    if ($size > 0) {
                        break;
                    }
                    $style = $styleSizes[$style]['parent'];
                }
            }
            $listed = $xpath->evaluate('boolean(./w:pPr/w:numPr)', $node);
            $textRuns = $xpath->query('.//w:r[w:t[normalize-space(.) != ""]]', $node);
            $highlightedRuns = $xpath->query('.//w:r[w:t[normalize-space(.) != ""] and w:rPr/w:highlight[@w:val != "none"]]', $node);
            $fullyHighlighted = $textRuns->length > 0 && $textRuns->length === $highlightedRuns->length;
            $callout = $heading === 0 && !$listed && mb_strlen($content) <= 350
                && (preg_match('/^(?:merksatz|merke|hinweis|bemerkung|beispiel|wichtig|achtung)\s*[:!]/iu', $content)
                    || $xpath->evaluate('boolean(./w:pPr/w:pBdr)', $node) || $fullyHighlighted);
            $blocks[] = ['text' => $listed ? $paragraphText($node) : $content, 'heading' => $heading,
                'headingSize' => $size, 'callout' => $callout ? 'Mnemonic' : '', 'imageIds' => $imageIds];
        }
        $omittedHeaders = 0;
        $topic = '';
        foreach (array_slice($blocks, 0, 6, true) as $index => $block) {
            $headerText = trim(preg_replace('/\s+/u', ' ', $block['text']));
            // The header of a vocational worksheet names the learning field or situation, the topic, a date and a name
            // (vocab_unit_labels, vocab_topic_labels, vocab_date_labels, vocab_name_labels). It is left out of the page;
            // its topic becomes the page title.
            $topicLabel = ilLearningPageAssistantVocabulary::pattern('topic_labels');
            $dateLabel = ilLearningPageAssistantVocabulary::pattern('date_labels');
            $nameLabel = ilLearningPageAssistantVocabulary::pattern('name_labels');
            if (mb_strlen($headerText) <= 350
                && preg_match('/\b' . ilLearningPageAssistantVocabulary::pattern('unit_labels') . '\s*\d/iu', $headerText)
                && preg_match('/' . $topicLabel . '\s*:/iu', $headerText)
                && preg_match('/' . $dateLabel . '\s*:/iu', $headerText)
                && preg_match('/' . $nameLabel . '\s*:/iu', $headerText)
                && (!isset($block['rows']) || count($block['rows']) <= 3)) {
                if ($topic === '' && preg_match('/\b' . $topicLabel . '\s*:\s*(.+?)(?=\s*(?:\|\s*)?(?:' . $dateLabel . '|' . $nameLabel . ')\s*:|$)/iu',
                    $headerText, $match)) {
                    $topic = trim($match[1], " |");
                }
                foreach ($block['imageIds'] as $id) {
                    unset($media[$id]);
                }
                unset($blocks[$index]);
                $omittedHeaders++;
                continue;
            }
            // A line with empty form fields only, such as "Name: ____ Klasse: ____" (vocab_form_field_labels), is left out.
            if (!isset($block['rows'])
                && preg_match('/^(?:' . ilLearningPageAssistantVocabulary::pattern('form_field_labels') . '\s*:\s*[_ .|–-]*)+$/iu', $headerText)) {
                unset($blocks[$index]);
                foreach ($block['imageIds'] as $id) {
                    unset($media[$id]);
                }
                $omittedHeaders++;
            }
        }
        $blocks = array_values($blocks);
        $headings = array_filter($blocks, static fn(array $block): bool => $block['heading'] > 0);
        $sizes = array_unique(array_column($headings, 'headingSize'));
        if ($sizes && !in_array(0, $sizes, true)) {
            rsort($sizes, SORT_NUMERIC);
            $ranks = array_flip($sizes);
            foreach ($headings as $index => $heading) {
                $blocks[$index]['heading'] = min(3, $ranks[$heading['headingSize']] + 1);
            }
        }
        for ($index = 1, $count = count($blocks); $index + 2 < $count; $index++) {
            $line = $blocks[$index];
            $intro = $blocks[$index + 1];
            $subheading = $blocks[$index + 2]['heading'];
            if (!isset($blocks[$index - 1]['rows']) || $line['heading'] !== 0 || isset($line['rows'])
                || $line['callout'] !== '' || $intro['heading'] !== 0 || isset($intro['rows'])
                || $subheading < 2 || mb_strlen($line['text']) > 100
                || !preg_match('/^\p{Lu}[\p{L}\p{M}\p{N} ()\/–-]+$/u', $line['text'])
                || !preg_match('/[.!?]$/u', $intro['text'])) {
                continue;
            }
            $blocks[$index]['heading'] = $subheading - 1;
        }
        if (!$blocks || count($blocks) > 1500 || array_sum(array_map(static fn(array $block): int => strlen($block['text']), $blocks)) > 100000) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('import_text_missing_or_too_long'));
        }
        $pageTitle = $topic;
        foreach ($headings as $heading) {
            if ($pageTitle !== '') {
                break;
            }
            // Generic headings such as "Arbeitsblatt" do not name the page (vocab_generic_headings).
            if (!preg_match('/^' . ilLearningPageAssistantVocabulary::pattern('generic_headings') . '$/iu', trim($heading['text']))) {
                $pageTitle = trim(preg_replace('/\s+/u', ' ', $heading['text']));
            }
        }
        $fallback = preg_replace('/^\d+[\s_.-]+(?:Infotext[\s_-]+)?/iu', '', $title);
        $one = [['title' => mb_substr($pageTitle ?: ($fallback ?: $title), 0, 120),
            'text' => implode("\n", array_column($blocks, 'text')), 'blocks' => $blocks]];
        return [
            'single' => $one,
            'images' => $skippedImages > 0 || $xpath->evaluate('boolean(//w:pict[not(.//v:imagedata)] | //w:object)'),
            'media' => $media,
            'omittedHeaders' => $omittedHeaders,
        ];
    }

    private static function wordImages(string $path, DOMXPath $xpath): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return [[], [], 0];
        }
        try {
            $entry = $zip->statName('word/_rels/document.xml.rels');
            $relationships = $entry && $entry['size'] <= 1024 * 1024 ? $zip->getFromName($entry['name']) : false;
            $document = new DOMDocument();
            $paths = [];
            if (is_string($relationships) && stripos($relationships, '<!DOCTYPE') === false
                && @$document->loadXML($relationships, LIBXML_NONET) && $document->doctype === null) {
                foreach ($document->getElementsByTagNameNS('http://schemas.openxmlformats.org/package/2006/relationships', 'Relationship') as $link) {
                    $target = $link->getAttribute('Target');
                    if ($link->getAttribute('TargetMode') !== 'External' && preg_match('~^media/[a-z0-9_.-]+$~iD', $target)) {
                        $paths[$link->getAttribute('Id')] = 'word/' . $target;
                    }
                }
            }
            $media = $anchors = $converted = [];
            $skipped = $bytes = 0;
            $bodyBlocks = '/w:document/w:body/*[self::w:p or self::w:tbl]';
            foreach ($xpath->query($bodyBlocks . '//*[self::a:blip or self::v:imagedata]'
                . '[not(ancestor::mc:Fallback[parent::mc:AlternateContent/mc:Choice//*[self::a:blip or self::v:imagedata]])]') as $drawing) {
                $container = $xpath->query('ancestor::*[self::w:p or self::w:tbl][parent::w:body][1]', $drawing)->item(0);
                $legacy = $drawing->localName === 'imagedata';
                $frame = $xpath->query($legacy ? 'ancestor::v:shape[1]'
                    : 'ancestor::*[self::wp:inline or self::wp:anchor][1]', $drawing)->item(0);
                if (!$container || !$frame) {
                    $skipped++;
                    continue;
                }
                $extent = (int) $xpath->evaluate('string(./wp:extent/@cx)', $frame);
                $style = $legacy ? $frame->getAttribute('style') : '';
                if (preg_match('/(?:^|;)\s*width:\s*([\d.]+)pt\s*(?:;|$)/i', $style, $match)) {
                    $extent = (int) round((float) $match[1] * 12700);
                }
                if ($container->localName === 'tbl' && $extent > 0 && $extent < 380000) {
                    continue; // Worksheet pictograms are represented by their text labels.
                }
                $rel = $drawing->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', $legacy ? 'id' : 'embed');
                if (!array_key_exists($rel, $converted)) {
                    $item = isset($paths[$rel]) ? $zip->statName($paths[$rel]) : false;
                    $converted[$rel] = $item && $item['size'] <= 4 * 1024 * 1024
                        ? self::convertWordImage($zip->getFromName($item['name'])) : null;
                }
                $image = $converted[$rel];
                if (!$image || count($media) >= 24 || $bytes + strlen($image['data']) > 5 * 1024 * 1024) {
                    $skipped++;
                    continue;
                }
                $align = 'Left';
                if ($legacy && preg_match('/(?:^|;)\s*position:\s*absolute\s*(?:;|$)/i', $style)) {
                    $align = preg_match('/(?:^|;)\s*(?:margin-left:\s*[1-9][\d.]*pt|mso-position-horizontal:\s*right)\s*(?:;|$)/i', $style)
                        ? 'RightFloat' : 'LeftFloat';
                } elseif ($frame->localName === 'anchor') {
                    $wordAlign = $xpath->evaluate('string(./wp:positionH/wp:align)', $frame);
                    $offset = (int) $xpath->evaluate('string(./wp:positionH/wp:posOffset)', $frame);
                    $align = $wordAlign === 'right' || ($wordAlign !== 'left' && $offset > $extent / 2)
                        ? 'RightFloat' : 'LeftFloat';
                }
                $alt = trim($legacy ? $frame->getAttribute('alt') : $xpath->evaluate('string(./wp:docPr/@descr)', $frame));
                if ($alt === '' || preg_match('~^https?://~i', $alt)) {
                    $alt = trim($xpath->evaluate('string(./wp:docPr/@title)', $frame));
                }
                if ($alt === '') {
                    $label = trim($xpath->evaluate('string(ancestor::w:txbxContent[1])', $drawing));
                    if (preg_match('/^Logo\h+.{1,70}:?$/iu', $label)) {
                        $alt = rtrim($label, ':');
                    }
                }
                if (preg_match('/^(?:(?:schul|school)[\s_-]*logo|logo[\s_-]*(?:schule|school))\d*$/iu', $alt)) {
                    continue;
                }
                $width = min($image['width'], $align === 'Left' ? 720 : 350, $extent > 0 ? max(1, (int) round($extent / 9525)) : 720);
                $id = 'bild-' . (count($media) + 1);
                $media[$id] = $image + [
                    'alt' => mb_substr($alt, 0, 500), 'align' => $align, 'displayWidth' => $width,
                    'displayHeight' => max(1, (int) round($image['height'] * $width / $image['width'])),
                ];
                $anchors[$container->getNodePath()][] = $id;
                $bytes += strlen($image['data']);
            }
            return [$media, $anchors, $skipped];
        } finally {
            $zip->close();
        }
    }

    private static function convertWordImage(string|false $data): ?array
    {
        if (!is_string($data) || $data === '') {
            return null;
        }
        $size = @getimagesizefromstring($data);
        if (!$size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > 25000000) {
            return null;
        }
        [$width, $height, $type] = $size;
        if (in_array($type, [IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM], true) && class_exists(Imagick::class)) {
            $image = new Imagick();
            try {
                $image->readImageBlob($data);
                $image->setIteratorIndex(0);
                if (method_exists($image, 'autoOrient')) {
                    $image->autoOrient();
                }
                if (max($image->getImageWidth(), $image->getImageHeight()) > 1600) {
                    $image->thumbnailImage(1600, 1600, true);
                }
                $image->setImageFormat('jpeg');
                $image->setImageCompressionQuality(88);
                $image->stripImage();
                $data = $image->getImageBlob();
                $width = $image->getImageWidth();
                $height = $image->getImageHeight();
                $type = IMAGETYPE_JPEG;
            } catch (ImagickException $error) {
                return null;
            } finally {
                $image->clear();
            }
        }
        if (!in_array($type, [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return null;
        }
        return ['mime' => image_type_to_mime_type($type), 'width' => $width, 'height' => $height, 'data' => base64_encode($data)];
    }

    public static function allowsAutomaticCallout(array $block, string $style): bool
    {
        $text = $block['text'];
        if (mb_strlen($text) > 350) {
            return false;
        }
        if ($style === 'Attention') {
            // A warning box needs a warning label such as "Achtung:" (vocab_attention_labels).
            return preg_match('/^' . ilLearningPageAssistantVocabulary::pattern('attention_labels') . '\s*[:!]/iu', $text) === 1;
        }
        // Other boxes need a label of additional material such as "Exkurs:" (vocab_supplement_labels) or a quotation.
        return !empty($block['callout'])
            || preg_match('/^(?:' . ilLearningPageAssistantVocabulary::pattern('supplement_labels') . '\s*:|[„»“][\s\S]+[“«”]$)/iu', $text) === 1;
    }

    public static function hasWorksheetLayoutTable(array $draft): bool
    {
        foreach (array_slice($draft['blocks'] ?? [], 0, 3) as $block) {
            if (!isset($block['rows']) || count($block['rows']) < 4) {
                continue;
            }
            $form = implode("\n", array_map(static fn(array $row): string => implode("\n", $row), array_slice($block['rows'], 0, 3)));
            $body = implode("\n", array_map(static fn(array $row): string => implode("\n", $row), array_slice($block['rows'], 3)));
            // A worksheet laid out as a table: form fields in the first rows (vocab_form_field_labels,
            // vocab_form_field_extra_labels) and worksheet sections below (vocab_worksheet_section_labels).
            if (preg_match_all('/^\h*(?:' . ilLearningPageAssistantVocabulary::pattern('form_field_labels') . '|'
                    . ilLearningPageAssistantVocabulary::pattern('form_field_extra_labels') . ')\h*:/imu', $form) >= 2
                && preg_match_all('/^\h*' . ilLearningPageAssistantVocabulary::pattern('worksheet_section_labels') . '\b/imu', $body) >= 2) {
                return true;
            }
        }
        return false;
    }

    public static function appendPages(int $refId, array $drafts, array $media = [], int $anchorId = 0): array
    {
        if (!self::canAppendPages($refId)) {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('module_write_permission_missing'));
        }
        $module = new ilObjLearningModule($refId, true);
        $tree = $module->getLMTree();
        $created = [];
        $createdMedia = [];
        $createdChapter = null;
        $result = [];
        try {
            $chapterId = 0;
            if ($anchorId > 0 && $tree->isInTree($anchorId) && self::validImportAnchor($module, $anchorId)) {
                $candidate = ilLMObject::_lookupType($anchorId) === 'st' ? $anchorId : $tree->getParentId($anchorId);
                if ($candidate > 0 && $candidate !== $tree->getRootId()
                    && ilLMObject::_lookupContObjID($candidate) === $module->getId()
                    && ilLMObject::_lookupType($candidate) === 'st') {
                    $chapterId = $candidate;
                }
            }
            if ($chapterId === 0) {
                $chapterId = self::wordImportChapter($module, $tree, $createdChapter, (string) ($drafts[0]['title'] ?? ''));
            }
            foreach ($drafts as $draft) {
                $page = new ilLMPageObject($module);
                $page->setTitle($draft['title']);
                $page->setLMId($module->getId());
                $page->create();
                $created[] = $page;
                $pageMedia = [];
                foreach ($draft['blocks'] ?? [] as $block) {
                    foreach ($block['imageIds'] ?? [] as $id) {
                        if (!isset($pageMedia[$id]) && isset($media[$id])) {
                            $pageMedia[$id] = self::saveWordImage($media[$id], $id, $createdMedia);
                        }
                    }
                }
                self::writePage($page, $draft['text'], $draft['blocks'] ?? [], $pageMedia);
                ilLMObject::putInTree($page, $chapterId, ilTree::POS_LAST_NODE);
                if (!$tree->isInTree($page->getId())) {
                    throw new RuntimeException(ilLearningPageAssistantPlugin::text('page_tree_insert_failed'));
                }
                $result[] = [
                    'title' => $page->getTitle(),
                    'url' => rtrim(ILIAS_HTTP_PATH, '/') . '/ilias.php?' . http_build_query([
                        'baseClass' => 'ilLMEditorGUI', 'ref_id' => $refId, 'obj_id' => $page->getId(), 'to_page' => 1,
                    ]),
                ];
            }
        } catch (Throwable $error) {
            foreach (array_reverse($created) as $page) {
                if ($tree->isInTree($page->getId())) {
                    $tree->deleteTree($tree->getNodeData($page->getId()));
                }
                $page->delete();
            }
            foreach ($createdMedia as $object) {
                if (ilObject::_lookupType($object->getId(), false) === 'mob') {
                    $object->delete();
                }
            }
            if ($createdChapter !== null) {
                if ($tree->isInTree($createdChapter->getId())) {
                    $tree->deleteTree($tree->getNodeData($createdChapter->getId()));
                }
                $createdChapter->delete();
            }
            throw $error;
        }
        return $result;
    }

    /**
     * Writes an imported document into an existing, still empty page of the learning module.
     */
    /** Writes imported material into an empty page or, with $append, after the existing content of a page. */
    public static function fillPage(int $refId, int $pageId, array $draft, array $media = [], bool $append = false): void
    {
        if (!self::canAppendPages($refId) || ilLMObject::_lookupContObjID($pageId) !== ilObject::_lookupObjId($refId)
            || ilLMObject::_lookupType($pageId) !== 'pg') {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('saved_page_unavailable'));
        }
        self::ensurePageObject($refId, $pageId);
        if (!$append && preg_match('/<(?:Paragraph|MediaObject|Table|Section|Tabs|Question|Plugged)\b/', (new ilLMPage($pageId))->getXMLContent())) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('ws_page_not_empty'));
        }
        $page = new ilLMPageObject(new ilObjLearningModule($refId, true), $pageId);
        $createdMedia = [];
        $pageMedia = [];
        try {
            foreach ($draft['blocks'] ?? [] as $block) {
                foreach ($block['imageIds'] ?? [] as $id) {
                    if (!isset($pageMedia[$id]) && isset($media[$id])) {
                        $pageMedia[$id] = self::saveWordImage($media[$id], $id, $createdMedia);
                    }
                }
            }
            self::writePage($page, $draft['text'], $draft['blocks'] ?? [], $pageMedia, $append);
        } catch (Throwable $error) {
            foreach ($createdMedia as $object) {
                if (ilObject::_lookupType($object->getId(), false) === 'mob') {
                    $object->delete();
                }
            }
            throw $error;
        }
    }

    /**
     * A saved page has to be visible at once: a page outside the table of contents is appended to the last chapter
     * (or a new one), an offline page is activated. Returns what was done, for the message in the chat.
     */
    public static function makeVisible(int $refId, int $pageId): array
    {
        $done = ['chapter' => '', 'activated' => false];
        if (!self::canAppendPages($refId) || ilLMObject::_lookupContObjID($pageId) !== ilObject::_lookupObjId($refId)
            || ilLMObject::_lookupType($pageId) !== 'pg') {
            return $done;
        }
        $module = new ilObjLearningModule($refId, true);
        $tree = $module->getLMTree();
        if (!$tree->isInTree($pageId)) {
            $chapters = $tree->getChildsByType($tree->getRootId(), 'st');
            $created = null;
            $chapterId = $chapters ? (int) end($chapters)['child'] : self::wordImportChapter($module, $tree, $created, ilLMObject::_lookupTitle($pageId));
            ilLMObject::putInTree(new ilLMPageObject($module, $pageId), $chapterId, ilTree::POS_LAST_NODE);
            if ($tree->isInTree($pageId)) {
                $done['chapter'] = ilLMObject::_lookupTitle($chapterId);
            }
        }
        $page = new ilLMPage($pageId);
        if (!$page->getActive()) {
            $page->setActive(true);
            $page->update(false, true);
            $done['activated'] = true;
        }
        return $done;
    }

    /**
     * Turns the question placeholders of a draft into self-assessment questions of ILIAS (single or multiple choice
     * with feedback) and returns the page XML that references them. Called only when the teacher saves.
     */
    public static function createQuestions(string $xml, int $refId): string
    {
        global $DIC;
        if (!str_contains($xml, ilLearningPageAssistantOptimizer::QUESTION_MARK)) {
            return $xml;
        }
        $document = new DOMDocument('1.0', 'UTF-8');
        if (!$document->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('draft_read_failed'));
        }
        $xpath = new DOMXPath($document);
        foreach (iterator_to_array($xpath->query('//comment()[starts-with(., "' . ilLearningPageAssistantOptimizer::QUESTION_MARK . '")]')) as $comment) {
            $data = json_decode((string) base64_decode(substr($comment->data, strlen(ilLearningPageAssistantOptimizer::QUESTION_MARK)), true), true);
            $content = $comment->parentNode;
            if (!is_array($data) || !$content instanceof DOMElement || !is_array($data['options'] ?? null)) {
                $comment->parentNode?->removeChild($comment);
                continue;
            }
            $kind = in_array($data['kind'] ?? null, ['single', 'multiple', 'cloze', 'matching', 'ordering', 'imagemap'], true) ? $data['kind'] : 'single';
            // The questions belong to the learning module object; ILIAS checks access to their images through it.
            $data['objId'] = ilObject::_lookupObjId($refId);
            $question = self::buildQuestion($kind, $data, $DIC->user());
            // ILIAS sets the feedback object only when it loads a question; saving needs it already.
            $feedbackClass = 'ilAss' . substr(get_class($question), 3) . 'Feedback';
            $question->feedbackOBJ = new $feedbackClass($question, $DIC->ctrl(), $DIC->database(), $DIC->language());
            $question->saveToDb();
            $id = $question->getId();
            if ($id <= 0) {
                throw new RuntimeException(ilLearningPageAssistantPlugin::text('question_creation_failed'));
            }
            if ($kind === 'imagemap') {
                // The image is copied into the folder of the question, which exists only once the question has an id.
                $image = self::mobImage((int) ($data['mob'] ?? 0));
                if ($image === null) {
                    throw new RuntimeException(ilLearningPageAssistantPlugin::text('question_image_unreadable'));
                }
                $folder = rtrim($question->getImagePath(), '/') . '/';
                if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
                    throw new RuntimeException(ilLearningPageAssistantPlugin::text('question_image_directory_failed'));
                }
                $name = 'imagemap_' . (int) $data['mob'] . '.' . $image['extension'];
                if (file_put_contents($folder . $name, $image['bytes']) !== strlen($image['bytes'])) {
                    throw new RuntimeException(ilLearningPageAssistantPlugin::text('question_image_save_failed'));
                }
                $question->setImageFilename($name);
                $question->saveToDb();
            }
            $feedback = $question->feedbackOBJ;
            if (trim((string) ($data['right'] ?? '')) !== '') {
                $feedback->saveGenericFeedbackContent($id, true, htmlspecialchars(trim((string) $data['right']), ENT_QUOTES, 'UTF-8'));
            }
            if (trim((string) ($data['wrong'] ?? '')) !== '') {
                $feedback->saveGenericFeedbackContent($id, false, htmlspecialchars(trim((string) $data['wrong']), ENT_QUOTES, 'UTF-8'));
            }
            while ($content->firstChild !== null) {
                $content->removeChild($content->firstChild);
            }
            $content->appendChild($document->createElement('Question'))->setAttribute('QRef', 'il__qst_' . $id);
        }
        return (string) $document->saveXML($document->documentElement);
    }

    /** A self-assessment question of ILIAS from the checked data of a placeholder; one point per correct part. */
    private static function buildQuestion(string $kind, array $data, ilObjUser $user): assQuestion
    {
        $text = (string) $data['question'];
        $title = mb_strimwidth(trim($text), 0, 60, '…');
        $args = [$title, '', $user->getFullname(), $user->getId(), $text];
        if ($kind === 'single' || $kind === 'multiple') {
            $question = $kind === 'multiple' ? new assMultipleChoice(...$args) : new assSingleChoice(...$args);
            $question->setIsSingleline(true);
            foreach (array_values($data['options'] ?? []) as $order => $option) {
                $correct = ($option['correct'] ?? false) === true;
                if ($kind === 'multiple') {
                    // Full points only for exactly the right choice: wrong options count when left unchecked.
                    $question->addAnswer((string) $option['text'], $correct ? 1.0 : 0.0, $correct ? 0.0 : 1.0, $order);
                } else {
                    $question->addAnswer((string) $option['text'], $correct ? 1.0 : 0.0, $order);
                }
            }
        } elseif ($kind === 'cloze') {
            $question = new assClozeTest(...$args);
            $gaps = [];
            $cloze = preg_replace_callback('~\[gap\](.*?)\[/gap\]~u', static function (array $match) use (&$gaps): string {
                $answers = explode('|', $match[1]);
                $gaps[] = count($answers);
                return '[gap]' . implode(',', $answers) . '[/gap]';
            }, htmlspecialchars((string) $data['cloze'], ENT_NOQUOTES, 'UTF-8')) ?? '';
            $question->setClozeText($cloze);
            foreach ($gaps as $gap => $alternatives) {
                for ($order = 0; $order < $alternatives; $order++) {
                    $question->setGapAnswerPoints($gap, $order, 1.0);
                }
            }
        } elseif ($kind === 'matching') {
            $question = new assMatchingQuestion(...[...$args, assMatchingQuestion::MT_TERMS_DEFINITIONS]);
            $question->setMatchingMode(assMatchingQuestion::MATCHING_MODE_1_ON_1);
            $question->setShuffleMode(1);
            foreach (array_values($data['pairs'] ?? []) as $index => $pair) {
                $term = new assAnswerMatchingTerm((string) $pair['term'], '', $index + 1);
                $definition = new assAnswerMatchingDefinition((string) $pair['definition'], '', $index + 1);
                $question->addTerm($term);
                $question->addDefinition($definition);
                $question->addMatchingPair($term, $definition, 1.0);
            }
        } elseif ($kind === 'imagemap') {
            $question = new assImagemapQuestion(...$args);
            $multiple = ($data['multiple'] ?? false) === true;
            $question->setIsMultipleChoice($multiple);
            foreach (array_values($data['areas'] ?? []) as $order => $area) {
                $correct = ($area['correct'] ?? false) === true;
                $question->addAnswer((string) $area['label'], $correct ? 1.0 : 0.0, $order, (string) $area['coords'], 'rect',
                    $multiple && !$correct ? 1.0 : 0.0);
            }
        } else {
            $question = new assOrderingQuestion(...$args);
            $question->setOrderingType(assOrderingQuestion::OQ_TERMS);
            $question->setPoints((float) count($data['items'] ?? []));
            $list = new ilAssOrderingElementList();
            foreach (array_values($data['items'] ?? []) as $position => $content) {
                $element = new ilAssOrderingElement();
                $element->setContent((string) $content);
                $element->setPosition($position);
                $element->setIndentation(0);
                $list->addElement($list->ensureValidIdentifiers($element));
            }
            $question->setOrderingElementList($list);
        }
        $question->setObjId((int) ($data['objId'] ?? 0));
        return $question;
    }

    /** The images of a page by media object id, with a label from the caption, for the choice in the chat. */
    public static function pageImages(DOMDocument $document): array
    {
        $images = [];
        $number = 0;
        foreach ((new DOMXPath($document))->query('//MediaObject') as $object) {
            $alias = $object->getElementsByTagName('MediaAlias')->item(0);
            $id = (int) preg_replace('/^il__mob_/', '', $alias?->getAttribute('OriginId') ?? '');
            if ($id <= 0 || isset($images[$id])) {
                continue;
            }
            try {
                $mob = new ilObjMediaObject($id);
                $item = $mob->getMediaItem('Standard');
                if ($item === null || !in_array($item->getFormat(), ['image/png', 'image/jpeg', 'image/gif'], true)) {
                    continue;
                }
                $src = $mob->getStandardSrc();
            } catch (Throwable) {
                continue;
            }
            $number++;
            $caption = trim(preg_replace('/\s+/u', ' ', $object->getElementsByTagName('Caption')->item(0)?->textContent ?? '') ?? '');
            // An image without a caption is named by its position, e.g. "Bild 2" (language variable image_fallback_label).
            $label = $caption !== '' ? $caption : ilLearningPageAssistantPlugin::pageText('image_fallback_label', $number);
            $images[$id] = ['mob' => $id, 'label' => mb_strimwidth($label, 0, 80, '…'), 'src' => $src];
        }
        return $images;
    }

    /**
     * Bytes and size of an image media object; for the AI a copy of at most 1600 pixels width.
     * Returns null for anything that is not a readable png, jpeg or gif.
     */
    public static function mobImage(int $mobId): ?array
    {
        try {
            $item = (new ilObjMediaObject($mobId))->getMediaItem('Standard');
            $stream = $item?->getLocationStream();
            $bytes = is_object($stream) ? (string) $stream->getContents() : '';
        } catch (Throwable) {
            return null;
        }
        $size = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif'];
        if (!is_array($size) || !isset($types[$size[2]])) {
            return null;
        }
        $modelBytes = $bytes;
        $mime = $size['mime'];
        if (($size[0] > 1600 || strlen($bytes) > 4000000) && function_exists('imagecreatefromstring')) {
            $source = @imagecreatefromstring($bytes);
            $scaled = $source ? imagescale($source, 1600) : false;
            if ($scaled) {
                ob_start();
                imagepng($scaled);
                $modelBytes = (string) ob_get_clean();
                $mime = 'image/png';
            }
        }
        return ['bytes' => $bytes, 'modelBytes' => $modelBytes, 'mime' => $mime, 'extension' => $types[$size[2]],
            'width' => (int) $size[0], 'height' => (int) $size[1]];
    }

    private static function validImportAnchor(ilObjLearningModule $module, int $id): bool
    {
        return ilLMObject::_lookupContObjID($id) === $module->getId()
            && in_array(ilLMObject::_lookupType($id), ['st', 'pg'], true);
    }

    /**
     * ILIAS keeps the pages of a learning module in chapters; the top level holds chapters only. An import without
     * a chapter of its own therefore gets a new chapter at the top level, named after the imported document.
     */
    private static function wordImportChapter(
        ilObjLearningModule $module,
        ilLMTree $tree,
        ?ilStructureObject &$created,
        string $title = ''
    ): int {
        $rootId = $tree->getRootId();
        $chapter = new ilStructureObject($module);
        $chapter->setTitle(trim($title) !== '' ? mb_substr(trim($title), 0, 200) : ilLearningPageAssistantPlugin::pageText('import_chapter'));
        $chapter->setLMId($module->getId());
        $chapter->create();
        $created = $chapter;
        ilLMObject::putInTree($chapter, $rootId, ilTree::POS_LAST_NODE);
        if (!$tree->isInTree($chapter->getId())) {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('word_import_chapter_failed'));
        }
        return $chapter->getId();
    }

    private static function saveWordImage(array $image, string $id, array &$created): array
    {
        $file = tempnam(sys_get_temp_dir(), 'xlpa-media-');
        if ($file === false) {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('image_file_prepare_failed'));
        }
        try {
            $bytes = base64_decode($image['data'], true);
            if ($bytes === false || file_put_contents($file, $bytes) !== strlen($bytes)) {
                throw new RuntimeException(ilLearningPageAssistantPlugin::text('image_file_write_failed'));
            }
            $name = $id . ($image['mime'] === 'image/png' ? '.png' : '.jpg');
            $object = new ilObjMediaObject();
            $object->setTitle($name);
            $object->create();
            $created[] = $object;
            $object->createDirectory();
            $item = $object->addMediaItemFromLocalFile('Standard', $file, $name);
            $item->setWidth((string) $image['displayWidth']);
            $item->setHeight((string) $image['displayHeight']);
            $item->setTextRepresentation($image['alt']);
            $item->setHAlign($image['align']);
            if (!$object->update()) {
                throw new RuntimeException(ilLearningPageAssistantPlugin::text('image_save_failed'));
            }
            return [
                'objectId' => $object->getId(), 'align' => $image['align'],
                'width' => $image['displayWidth'], 'height' => $image['displayHeight'],
            ];
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /** Writes prepared blocks (as the import produces them) onto a page, replacing its content. */
    public static function writeBlocks(ilLMPageObject $page, array $blocks): void
    {
        self::writePage($page, implode("\n", array_column($blocks, 'text')), $blocks);
    }

    private static function writePage(ilLMPageObject $page, string $text, array $blocks = [], array $media = [], bool $append = false): void
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->appendChild($document->createElement('PageObject'));
        $addParagraph = static function (DOMElement $parent, string $line, string $style, string $marked = '') use ($document): void {
            $content = $parent->appendChild($document->createElement('PageContent'));
            $paragraph = $content->appendChild($document->createElement('Paragraph'));
            $paragraph->setAttribute('Characteristic', $style);
            $paragraph->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
            self::appendParagraphText($paragraph, $line);
            if ($marked !== '') {
                // The whole text in an inline style of the content style (a solution in colour, as on the sheet).
                $span = $document->createElement('Marked');
                $span->setAttribute('Class', $marked);
                while ($paragraph->firstChild !== null) {
                    $span->appendChild($paragraph->firstChild);
                }
                $paragraph->appendChild($span);
            }
        };
        $addHint = static function (array $block) use ($document, $root, $addParagraph): void {
            if (empty($block['hintAfter'])) {
                return;
            }
            $content = $root->appendChild($document->createElement('PageContent'));
            $hint = $content->appendChild($document->createElement('Section'));
            $reference = $block['hintAfter'];
            $style = is_array($reference) ? ($reference['style'] ?? '') : '';
            $hint->setAttribute('Characteristic', isset(self::CALLOUT_STYLES[$style]) ? $style : 'Information');
            $addParagraph($hint, is_array($reference) ? $reference['text'] : $reference, 'Standard');
        };
        if (!$blocks) {
            foreach (preg_split('/\R+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $line) {
                $blocks[] = preg_match('/^(#{1,3})\h+(.+)$/u', $line, $match)
                    ? ['text' => $match[2], 'heading' => strlen($match[1])] : ['text' => $line, 'heading' => 0];
            }
        }
        $blocks = self::groupTasks($blocks);
        // A hint on a part of a task follows the whole task, so that it does not cut the task box in two.
        foreach ($blocks as $index => $block) {
            if (isset($block['task']) && !empty($block['hintAfter']) && ($blocks[$index + 1]['task'] ?? null) === $block['task']) {
                $blocks[$index + 1]['hintAfter'] ??= $block['hintAfter'];
                $blocks[$index]['hintAfter'] = null;
            }
        }
        // A table without a header row under a short title of its own ("Bereich A - Zone 1") gets
        // that title as its header row across all columns, as ILIAS tables usually have one.
        foreach ($blocks as $index => $block) {
            $previous = $blocks[$index - 1] ?? null;
            if (!isset($block['rows'][0]) || (int) ($block['headerRows'] ?? 0) > 0 || self::looksLikeHeaderRow($block['rows'])
                || $previous === null || isset($previous['rows']) || !empty($previous['imageIds']) || ($previous['heading'] ?? 0) > 0
                || ($previous['callout'] ?? '') !== '' || !empty($previous['solution'])) {
                continue;
            }
            $title = trim((string) $previous['text']);
            $columns = max(array_map('count', $block['rows']));
            if ($title === '' || str_contains($title, "\n") || mb_strlen($title) > 60 || preg_match_all('/\S+/u', $title) > 8
                || preg_match('/[.!?;,]$/u', $title) || preg_match('/^\h*(?:[•▪◦–*-]|\d{1,2}[.)])\h/u', $title) || $columns < 2) {
                continue;
            }
            array_unshift($block['rows'], [$title]);
            $block['colSpans'] = [[$columns], ...array_values($block['colSpans'] ?? [])];
            if (isset($block['widths'])) {
                $block['widths'] = [[], ...array_values($block['widths'])];
            }
            $block['headerRows'] = 1;
            $block['titleRow'] = true;
            $blocks[$index] = $block;
            $blocks[$index - 1]['text'] = '';
        }
        $solutionContent = null;
        $solutionTab = null;
        $solutionCaption = null;
        // T4: the blocks of one task share one task box (an ILIAS block of style Interaction), with its tables and pictures.
        // A sheet taken over as in the original (asOriginal) has no task boxes, as the sheet has none.
        $taskBox = null;
        $taskKey = null;
        foreach ($blocks as $index => $block) {
            $target = $root;
            if (isset($block['task']) && empty($block['solution']) && empty($block['asOriginal']) && (int) ($block['heading'] ?? 0) === 0) {
                if ($taskBox === null || $taskKey !== $block['task'] || $root->lastChild !== $taskBox->parentNode) {
                    $taskBox = $root->appendChild($document->createElement('PageContent'))->appendChild($document->createElement('Section'));
                    $taskBox->setAttribute('Characteristic', 'Interaction');
                    $taskKey = $block['task'];
                }
                $target = $taskBox;
                $block['callout'] = '';
            } else {
                $taskBox = null;
                $taskKey = null;
            }
            // Pictures side by side on the original stand in columns of a grid, one column each; on small screens
            // more than three of them go below one another.
            $imageCell = null;
            $known = array_values(array_filter($block['imageIds'] ?? [], static fn($id): bool => isset($media[$id])));
            if (!empty($block['imageRow']) && count($known) > 1) {
                $grid = $target->appendChild($document->createElement('PageContent'))->appendChild($document->createElement('Grid'));
                $width = (string) max(2, intdiv(12, min(6, count($known))));
                // Up to three pictures stay side by side on small screens and in print as well: they keep their size
                // on the sheet, so they fit.
                $narrow = count($known) <= 3 ? $width : '12';
                $imageCell = static function () use ($document, $grid, $width, $narrow): DOMElement {
                    $cell = $grid->appendChild($document->createElement('GridCell'));
                    foreach (['WIDTH_XS' => $narrow, 'WIDTH_S' => $width, 'WIDTH_M' => $width, 'WIDTH_L' => $width, 'WIDTH_XL' => $width] as $name => $value) {
                        $cell->setAttribute($name, $value);
                    }
                    return $cell;
                };
            }
            foreach ($block['imageIds'] ?? [] as $id) {
                if (!isset($media[$id])) {
                    continue;
                }
                $image = $media[$id];
                $content = ($imageCell !== null ? $imageCell() : $target)->appendChild($document->createElement('PageContent'));
                $object = $content->appendChild($document->createElement('MediaObject'));
                $alias = $object->appendChild($document->createElement('MediaAlias'));
                $alias->setAttribute('OriginId', 'il__mob_' . $image['objectId']);
                $item = $object->appendChild($document->createElement('MediaAliasItem'));
                $item->setAttribute('Purpose', 'Standard');
                $layout = $item->appendChild($document->createElement('Layout'));
                $layout->setAttribute('HorizontalAlign', $image['align']);
                $layout->setAttribute('Width', (string) $image['width']);
                $layout->setAttribute('Height', (string) $image['height']);
            }
            if (isset($block['rows'])) {
                $content = $target->appendChild($document->createElement('PageContent'));
                $table = $content->appendChild($document->createElement('Table'));
                $table->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
                $table->setAttribute('DataTable', 'y');
                // A table to fill in (most cells below the header are empty) takes the full width, so there is room to write.
                $cells = array_merge([], ...array_slice($block['rows'], max(1, (int) ($block['headerRows'] ?? 0))));
                if (count($cells) >= 4 && count(array_filter($cells, static fn($cell): bool => trim((string) $cell) === '')) >= 0.5 * count($cells)) {
                    $table->setAttribute('Width', '100%');
                }
                // Header rows get the header cell style of the content style, so that they stand out in colour.
                // Marked header rows stay ordinary rows: without a cell style the default skin shows them faded.
                // Rows that a PDF broke line by line are put back together first.
                $headerRows = (int) ($block['headerRows'] ?? 0) ?: (self::looksLikeHeaderRow($block['rows']) ? 1 : 0);
                $headers = array_slice($block['rows'], 0, $headerRows);
                [$body] = self::mergeWrappedRows(array_slice($block['rows'], $headerRows));
                $block['rows'] = [...$headers, ...$body];
                foreach ($block['rows'] as $rowIndex => $row) {
                    $tableRow = $table->appendChild($document->createElement('TableRow'));
                    foreach ($row as $cellIndex => $value) {
                        $cell = $tableRow->appendChild($document->createElement('TableData'));
                        if ($rowIndex < $headerRows) {
                            $cell->setAttribute('Class', 'StandardHeader');
                        }
                        $span = $block['colSpans'][$rowIndex][$cellIndex] ?? 1;
                        if ($span > 1) {
                            $cell->setAttribute('ColSpan', (string) $span);
                        }
                        $width = $block['widths'][$rowIndex][$cellIndex] ?? 0;
                        if ($width > 0) {
                            $cell->setAttribute('Width', $width . '%');
                        }
                        foreach (preg_split('/\R/u', $value, -1, PREG_SPLIT_NO_EMPTY) as $line) {
                            $addParagraph($cell, $line, 'TableContent');
                        }
                    }
                }
                $addHint($block);
                continue;
            }
            if ($block['text'] === '') {
                continue;
            }
            if ($index === 0 && trim($block['text']) === trim($page->getTitle()) && count($blocks) > 1) {
                continue;
            }
            // Solution text of a solution sheet goes into a closed accordion behind its task; consecutive parts share it.
            if (!empty($block['solution'])) {
                if ($solutionContent === null || $root->lastChild !== $solutionContent) {
                    $solutionContent = $root->appendChild($document->createElement('PageContent'));
                    $tabs = $solutionContent->appendChild($document->createElement('Tabs'));
                    $tabs->setAttribute('Type', 'VerticalAccordion');
                    $tabs->setAttribute('Behavior', 'AllClosed');
                    $solutionTab = $tabs->appendChild($document->createElement('Tab'));
                    $solutionCaption = $document->createElement('TabCaption');
                    $solutionCaption->appendChild($document->createTextNode(ilLearningPageAssistantPlugin::pageText('saved_page_solution_caption')));
                }
                foreach (preg_split('/\R/u', $block['text'], -1, PREG_SPLIT_NO_EMPTY) as $line) {
                    $addParagraph($solutionTab, $line, 'Standard');
                }
                $solutionTab->appendChild($solutionCaption);
                $addHint($block);
                continue;
            }
            $parent = $target;
            if (isset(self::CALLOUT_STYLES[$block['callout'] ?? ''])) {
                // Rule G6: paragraphs of the same box style in a row share one box instead of a box each; tasks keep a box each (T4).
                $previous = $root->lastChild?->firstChild;
                if ($block['callout'] !== 'Interaction' && $previous instanceof DOMElement && $previous->tagName === 'Section'
                    && $previous->getAttribute('Characteristic') === $block['callout'] && $previous !== $taskBox) {
                    $parent = $previous;
                } else {
                    $content = $root->appendChild($document->createElement('PageContent'));
                    $parent = $content->appendChild($document->createElement('Section'));
                    $parent->setAttribute('Characteristic', $block['callout']);
                }
            }
            $style = $block['callout'] ?? '';
            $paragraphStyle = in_array($style, self::HEADING_STYLES, true)
                ? $style : ($block['heading'] ? 'Headline' . $block['heading'] : 'Standard');
            // Imported solutions keep the colour that sets them apart on the sheet (inline style Attention).
            $marked = !empty($block['solutionText']) ? self::SOLUTION_MARK : '';
            if ($style === 'Interaction' || (!$block['heading'] && !in_array($style, self::HEADING_STYLES, true))) {
                foreach (preg_split('/\R/u', $block['text'], -1, PREG_SPLIT_NO_EMPTY) as $line) {
                    $addParagraph($parent, $line, $paragraphStyle, $marked);
                }
            } else {
                $addParagraph($parent, $block['text'], $paragraphStyle, $marked);
            }
            $addHint($block);
        }
        self::attachTaskNumbers($document);
        self::placeCaptionedMaterial($document);
        self::embedCaptions($document);
        self::mergeBulletLists($document);
        $pageContent = new ilLMPage($page->getId());
        $xml = $document->saveXML($root);
        if ($append) {
            // The new material follows the existing content; nothing of the page is changed.
            $existing = new DOMDocument('1.0', 'UTF-8');
            $current = $pageContent->getXMLContent();
            if ($current !== '' && stripos($current, '<!DOCTYPE') === false
                && $existing->loadXML($current, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) && $existing->documentElement !== null) {
                foreach (iterator_to_array($root->childNodes) as $node) {
                    $existing->documentElement->appendChild($existing->importNode($node, true));
                }
                $xml = $existing->saveXML($existing->documentElement);
            }
        }
        $pageContent->setXMLContent($xml);
        if ($pageContent->update() !== true) {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('page_content_rejected'));
        }
        // The page as the import wrote it: the teacher can go back to this version later.
        ilLearningPageAssistantPageLevel::captureImport($page->getId());
    }

    /**
     * Rules T1, T2 and T5: every task becomes one unit. A task starts at a work order (a block the cleanup marked as
     * Interaction, or a label "Aufgabe …:") and takes along what directly follows it and belongs to it: sub-tasks
     * "a) …", list entries, tables, answer placeholders, writing lines, sentences that address the learner and text
     * announced by a colon. A heading, a solution, the next work order or other running text ends it. The blocks of a
     * unit share the key 'task'. Typed task numbers are removed afterwards, unless the text refers to a task by its
     * number ("siehe Aufgabe 3"); numbers of list entries, sub-task letters and numbers inside the text stay.
     */
    public static function groupTasks(array $blocks): array
    {
        $blocks = array_values($blocks);
        $text = static fn(array $block): string => trim((string) ($block['text'] ?? ''));
        $plain = static fn(array $block): bool => !isset($block['rows']) && empty($block['imageIds'])
            && (int) ($block['heading'] ?? 0) === 0 && empty($block['solution']) && empty($block['solutionText']) && $text($block) !== '';
        // Task labels such as "Aufgabe 2:" come from vocab_task_labels.
        $taskLabel = ilLearningPageAssistantVocabulary::pattern('task_labels');
        $label = '/^\h*' . $taskLabel . '(?:\h*\d{1,2}[a-z]?)?\h*[.:]?\h*$/u';
        $labelPrefix = '/^\h*' . $taskLabel . '(?:\h*\d{1,2}[a-z]?)?\h*:\h*(?=\S)/u';
        $number = '/^\h*(?:' . $taskLabel . '\h*)?\d{1,2}[a-z]?[.):]\h+(?=\S)/u';
        $placeholder = '/^\h*(?:(?:\d{1,2}|[a-z])[.)]|[_.…\h]{3,})\h*$/u';
        $subtask = '/^\h*[a-z]\)\h+\S/u';
        $scaffold = '/(?:…|\.{3})\s*$|_{4,}/u';
        // A text asks something if it ends with a question mark or addresses the reader (see ilLearningPageAssistantVocabulary).
        $asks = '/\?\s*$|\b(?:' . ilLearningPageAssistantVocabulary::pattern('address_words') . '|'
            . ilLearningPageAssistantVocabulary::pattern('address_word_stems') . '\w*)\b/u';
        $continues = static fn(string $value): bool => preg_match($subtask, $value) === 1 || preg_match($placeholder, $value) === 1
            || preg_match($scaffold, $value) === 1;
        $anchor = static fn(array $block): bool => $plain($block) && empty($block['listItem'])
            && (($block['callout'] ?? '') === 'Interaction' || preg_match($label, $text($block)) || preg_match($labelPrefix, $text($block)));
        $member = static function (array $block, array $previous) use ($plain, $text, $continues, $asks): bool {
            if (isset($block['rows'])) {
                return !empty($block['rows']);
            }
            if (!$plain($block)) {
                return false;
            }
            $value = $text($block);
            $before = isset($previous['rows']) ? '' : $text($previous);
            // The next entry of a numbered list that the task already holds ("2. …" after "1. …").
            $nextEntry = preg_match('/^\h*(\d{1,2})[.)]\h/u', $before, $was) && preg_match('/^\h*(\d{1,2})[.)]\h+\S/u', $value, $is)
                && (int) $is[1] === (int) $was[1] + 1 && ($previous['callout'] ?? '') === '';
            return !empty($block['listItem']) || $nextEntry || $continues($value) || str_ends_with($before, ':')
                || (preg_match($asks, $value) === 1 && preg_match_all('/\S+/u', $value) <= 40);
        };
        $count = count($blocks);
        // Tasks the AI page plan already marked are taken as they are; only the numbers are handled below.
        $planned = (bool) array_filter(array_column($blocks, 'task'));
        $task = $planned ? 1 : 0;
        for ($i = 0; $i < $count && !$planned; $i++) {
            if (!$anchor($blocks[$i])) {
                continue;
            }
            $members = [$i];
            $last = $i;
            for ($j = $i + 1; $j < $count; $j++) {
                $block = $blocks[$j];
                // The next work order is a task of its own; a sub-task or an answer line marked as one is not.
                if ($anchor($block) && !$continues($text($block))) {
                    break;
                }
                // A picture belongs to the task only when more of the task follows it.
                if (!empty($block['imageIds']) && $text($block) === '' && !isset($block['rows'])) {
                    $next = $blocks[$j + 1] ?? null;
                    if ($next !== null && !$anchor($next) && $member($next, $blocks[$last])) {
                        $members[] = $j;
                        continue;
                    }
                    break;
                }
                if (!$member($block, $blocks[$last])) {
                    break;
                }
                $members[] = $j;
                $last = $j;
            }
            // A bare label without anything after it is no task.
            if (count($members) === 1 && preg_match($label, $text($blocks[$i]))) {
                continue;
            }
            $task++;
            foreach ($members as $index) {
                $blocks[$index]['task'] = $task;
            }
            $i = max($members);
        }
        if ($task === 0) {
            return $blocks;
        }
        // An imported sheet keeps its task numbers and labels as on the original ("asOriginal", see the import).
        if (array_filter($blocks, static fn(array $block): bool => !empty($block['asOriginal']))) {
            return $blocks;
        }
        $starts = static fn(int $index): bool => isset($blocks[$index]['task'])
            && ($index === 0 || ($blocks[$index - 1]['task'] ?? null) !== $blocks[$index]['task']);
        // T5: numbers go, unless the text refers to a task by its number.
        foreach ($blocks as $index => $block) {
            $value = $text($block);
            $rest = !$starts($index) ? $value
                : (preg_match($label, $value) ? '' : (preg_replace([$labelPrefix, $number], '', $value, 1) ?? $value));
            foreach (isset($block['rows']) ? array_merge(...$block['rows']) : [$rest] as $part) {
                if (preg_match('/\b(?:' . $taskLabel . '|' . ilLearningPageAssistantVocabulary::pattern('task_label_variants') . ')\h*\d{1,2}/iu', (string) $part)) {
                    return $blocks;
                }
            }
        }
        foreach ($blocks as $index => $block) {
            if (isset($block['rows']) || !empty($block['imageIds']) || !empty($block['listItem']) || !empty($block['solution']) || !empty($block['solutionText'])) {
                continue;
            }
            $value = $text($block);
            if ($starts($index)) {
                $value = preg_match($label, $value) ? '' : (preg_replace([$labelPrefix, $number], '', $value, 1) ?? $value);
            } elseif (preg_match('/^\h*\d{1,2}[.)]\h*$/u', $value)) {
                // Answer placeholders ("1)", "2)") and number markers standing alone.
                $value = '';
            }
            $blocks[$index]['text'] = $value;
        }
        return $blocks;
    }

    public static function attachTaskNumbers(DOMDocument $document): void
    {
        $xpath = new DOMXPath($document);
        foreach (iterator_to_array($xpath->query('//PageContent[count(*)=1]/Paragraph[not(*)]')) as $number) {
            $marker = trim($number->textContent);
            if (!preg_match('/^[1-9][0-9]{0,2}[.)]$/D', $marker)) {
                continue;
            }
            $container = $number->parentNode;
            $next = $container->nextElementSibling;
            $section = $next?->firstElementChild;
            if ($section?->tagName === 'Paragraph' && $next->childElementCount === 1
                && in_array($section->getAttribute('Characteristic'), ['', 'Standard'], true)
                // The paragraph is a task if it starts with a work instruction: a formal one such as "Lesen Sie"
                // (vocab_task_verbs_formal + vocab_formal_address) or an imperative such as "Lies" (vocab_task_verbs_imperative).
                && preg_match('/^(?:' . ilLearningPageAssistantVocabulary::pattern('task_verbs_formal') . '\h+'
                    . ilLearningPageAssistantVocabulary::pattern('formal_address') . '\b|'
                    . ilLearningPageAssistantVocabulary::pattern('task_verbs_imperative') . '\b)/iu', trim($section->textContent))) {
                $wrapper = $document->createElement('PageContent');
                $taskSection = $wrapper->appendChild($document->createElement('Section'));
                $taskSection->setAttribute('Characteristic', 'Interaction');
                $next->parentNode->insertBefore($wrapper, $next);
                $taskSection->appendChild($next);
                $section = $taskSection;
            }
            if (!$section instanceof DOMElement || $section->tagName !== 'Section'
                || $section->getAttribute('Characteristic') !== 'Interaction') {
                continue;
            }
            $task = $section->firstElementChild?->firstElementChild;
            if (!$task instanceof DOMElement || $task->tagName !== 'Paragraph' || trim($task->textContent) === '') {
                continue;
            }
            if (preg_match('/^\s*([1-9][0-9]{0,2})[.)](?:\s|$)/u', $task->textContent, $existing)) {
                if ($existing[1] !== substr($marker, 0, -1)) {
                    continue;
                }
            } else {
                $task->insertBefore($document->createTextNode($marker . ' '), $task->firstChild);
            }
            $container->parentNode->removeChild($container);
        }
    }

    /**
     * Sentence starters and gap lines that directly follow a task belong to that task block.
     */
    public static function attachAnswerScaffolds(DOMDocument $document): void
    {
        $root = $document->documentElement;
        foreach (iterator_to_array($root?->childNodes ?? []) as $task) {
            $section = $task instanceof DOMElement ? $task->firstElementChild : null;
            if ($section?->tagName !== 'Section' || $section->getAttribute('Characteristic') !== 'Interaction') {
                continue;
            }
            for ($next = $task->nextElementSibling; $next !== null; $next = $task->nextElementSibling) {
                $paragraph = $next->firstElementChild;
                $text = trim($paragraph?->textContent ?? '');
                if ($next->childElementCount !== 1 || $paragraph?->tagName !== 'Paragraph'
                    || !in_array($paragraph->getAttribute('Characteristic'), ['', 'Standard'], true)
                    || mb_strlen($text) > 300 || !preg_match('/(?:…|\.{3})\s*$|_{4,}/u', $text)) {
                    break;
                }
                $section->appendChild($next);
            }
        }
    }

    public static function markArticleHeadings(DOMDocument $document): void
    {
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('/PageObject/PageContent[count(*)=1]/Paragraph') as $byline) {
            // A byline names the author, e.g. "von Anna Muster" (vocab_byline_words).
            if (!preg_match('/^' . ilLearningPageAssistantVocabulary::pattern('byline_words') . '\h+\p{Lu}[\p{L}.-]+\h+\p{Lu}[\p{L}.-]+/u',
                trim($byline->textContent))) {
                continue;
            }
            $title = $byline->parentNode->previousElementSibling?->firstElementChild;
            if ($title?->tagName === 'Paragraph' && in_array($title->getAttribute('Characteristic'), ['', 'Standard'], true)
                && preg_match('/^\p{Lu}[^\r\n.!?:]{2,79}$/u', trim($title->textContent))) {
                $title->setAttribute('Characteristic', 'Headline1');
            }
        }
    }

    /**
     * A caption paragraph directly above or below an image becomes the caption of the media object, so that ILIAS shows it
     * under the image and both stay together when the page is rearranged. A caption without label gets "Abb.".
     */
    public static function embedCaptions(DOMDocument $document): void
    {
        $root = $document->documentElement;
        if ($root === null) {
            return;
        }
        // A caption starts with a figure label such as "Abb. 2" (vocab_figure_labels), a picture label such as "Karte 1"
        // (vocab_picture_labels) or a chart label such as "Diagramm 3" (vocab_chart_labels).
        $labelled = '/^(?:' . ilLearningPageAssistantVocabulary::pattern('figure_labels') . '\.?|'
            . ilLearningPageAssistantVocabulary::pattern('picture_labels') . '|'
            . ilLearningPageAssistantVocabulary::pattern('chart_labels') . ')\h*\d+[a-z]?\b/iu';
        $numbered = '/^\d+[a-z]?\h*:?\h+\p{L}/u';
        // A numbered line that asks for something is a task, not a caption. The words are stems of work instructions,
        // e.g. "Beschreib" for "Beschreibe" and "Beschreiben" (vocab_task_verb_stems).
        $task = '/^\d+[a-z]?\h*:?\h+' . ilLearningPageAssistantVocabulary::pattern('task_verb_stems') . '/iu';
        foreach (iterator_to_array($root->childNodes) as $content) {
            if (!$content instanceof DOMElement || $content->tagName !== 'PageContent' || $content->firstElementChild?->tagName !== 'MediaObject') {
                continue;
            }
            $item = null;
            foreach ($content->firstElementChild->childNodes as $child) {
                if ($child instanceof DOMElement && $child->tagName === 'MediaAliasItem' && $child->getAttribute('Purpose') === 'Standard') {
                    $item = $child;
                    break;
                }
            }
            if ($item === null) {
                continue;
            }
            $existing = null;
            $layout = null;
            foreach ($item->childNodes as $child) {
                if ($child instanceof DOMElement && $child->tagName === 'Caption') {
                    $existing = $child;
                } elseif ($child instanceof DOMElement && $child->tagName === 'Layout') {
                    $layout = $child;
                }
            }
            if ($existing !== null && trim($existing->textContent) !== '') {
                continue;
            }
            foreach ([$content->previousElementSibling, $content->nextElementSibling] as $neighbour) {
                $paragraph = $neighbour?->firstElementChild;
                if ($neighbour?->tagName !== 'PageContent' || $neighbour->childElementCount !== 1 || $paragraph?->tagName !== 'Paragraph'
                    || !in_array($paragraph->getAttribute('Characteristic'), ['', 'Standard'], true)) {
                    continue;
                }
                $text = trim(preg_replace('/\s+/u', ' ', $paragraph->textContent) ?? '');
                if ($text === '' || mb_strlen($text) > 200 || preg_match('/[?]$/u', $text) || preg_match($task, $text)
                    || (!preg_match($labelled, $text) && !(preg_match($numbered, $text) && !str_ends_with($text, ':')))) {
                    continue;
                }
                if (!preg_match($labelled, $text)) {
                    // A caption without a label gets the figure label of the user's language, e.g. "Abb. ".
                    $text = ilLearningPageAssistantPlugin::pageText('figure_caption_prefix') . ' ' . $text;
                }
                $caption = $document->createElement('Caption');
                $caption->setAttribute('Align', 'bottom');
                $caption->appendChild($document->createTextNode($text));
                if ($existing !== null) {
                    $item->replaceChild($caption, $existing);
                } else {
                    // The caption follows the layout, as the page schema requires.
                    $after = $layout !== null ? $layout->nextSibling : $item->firstChild;
                    $after !== null ? $item->insertBefore($caption, $after) : $item->appendChild($caption);
                }
                $root->removeChild($neighbour);
                break;
            }
        }
    }

    public static function placeCaptionedMaterial(DOMDocument $document): void
    {
        $root = $document->documentElement;
        if ($root === null) {
            return;
        }
        // Captions start with a figure label and a number, e.g. "Abb. 2" (vocab_figure_labels), or with a number and text.
        $figure = ilLearningPageAssistantVocabulary::pattern('figure_labels');
        $caption = '/^(?:' . $figure . '\.?\h*\d+\b|\d+\h*:?\h+[^\d])/iu';
        $figureCaption = '/^(?:' . $figure . '\.?\h*\d+\b|\d+\h*:\h+\p{Lu})/u';
        // A caption printed below its figure is moved above it, so that figure and following task stay adjacent.
        foreach (iterator_to_array($root->childNodes) as $candidate) {
            $next = $candidate instanceof DOMElement ? $candidate->nextElementSibling : null;
            $paragraph = $next?->firstElementChild;
            if ($candidate instanceof DOMElement && $candidate->firstElementChild?->tagName === 'MediaObject'
                && $paragraph?->tagName === 'Paragraph' && $next->childElementCount === 1
                && in_array($paragraph->getAttribute('Characteristic'), ['', 'Standard'], true)
                && mb_strlen(trim($paragraph->textContent)) <= 200
                && preg_match($figureCaption, trim($paragraph->textContent))) {
                $root->insertBefore($next, $candidate);
            }
        }
        foreach (iterator_to_array($root->childNodes) as $candidate) {
            if (!$candidate instanceof DOMElement) {
                continue;
            }
            $label = $candidate->firstElementChild;
            if ($label?->tagName !== 'Paragraph') {
                continue;
            }
            $isHeading = in_array($label->getAttribute('Characteristic'), self::HEADING_STYLES, true);
            $headingText = $isHeading ? trim($label->textContent) : '';
            $captionBlock = $isHeading ? $candidate->nextElementSibling : $candidate;
            $captionParagraph = $captionBlock?->firstElementChild;
            $captionText = trim($captionParagraph?->textContent ?? '');
            if ($captionParagraph?->tagName !== 'Paragraph' || !preg_match($caption, $captionText)
                || ($isHeading
                    ? ($headingText === '' || mb_stripos($captionText, $headingText) === false)
                    : !preg_match($figureCaption, $captionText))) {
                continue;
            }
            $image = null;
            $hasTask = false;
            for ($block = $captionBlock->nextElementSibling; $block; $block = $block->nextElementSibling) {
                $content = $block->firstElementChild;
                if ($content?->tagName === 'Paragraph' && (in_array($content->getAttribute('Characteristic'), self::HEADING_STYLES, true)
                    || preg_match($caption, trim($content->textContent)))) {
                    break;
                }
                if ($content?->tagName === 'Section' && $content->getAttribute('Characteristic') === 'Interaction') {
                    if ($hasTask) {
                        break;
                    }
                    $hasTask = true;
                }
                if ($content?->tagName === 'MediaObject') {
                    if ($image !== null) {
                        $image = null;
                        break;
                    }
                    if ($hasTask) {
                        $image = $block;
                    } else {
                        break;
                    }
                }
            }
            if ($image !== null) {
                $root->insertBefore($image, $captionBlock->nextSibling);
            }
        }
        // A captioned figure printed below the task that evaluates it is shown before that task.
        foreach (iterator_to_array($root->childNodes) as $task) {
            $section = $task instanceof DOMElement ? $task->firstElementChild : null;
            if ($section?->tagName !== 'Section' || $section->getAttribute('Characteristic') !== 'Interaction') {
                continue;
            }
            $captionBlock = $task->nextElementSibling;
            $paragraph = $captionBlock?->firstElementChild;
            $image = $captionBlock?->nextElementSibling;
            if ($paragraph?->tagName !== 'Paragraph' || $captionBlock->childElementCount !== 1
                || !in_array($paragraph->getAttribute('Characteristic'), ['', 'Standard'], true)
                || mb_strlen(trim($paragraph->textContent)) > 200 || !preg_match($caption, trim($paragraph->textContent))
                || $image?->firstElementChild?->tagName !== 'MediaObject'
                || !self::refersToFigure(trim($section->textContent), trim($paragraph->textContent))) {
                continue;
            }
            $root->insertBefore($captionBlock, $task);
            $root->insertBefore($image, $task);
        }
    }

    private static function refersToFigure(string $task, string $caption): bool
    {
        // A task refers to a figure by its number, e.g. "Abb. 2" (vocab_figure_labels) or "M2" (vocab_material_markers).
        $figure = ilLearningPageAssistantVocabulary::pattern('figure_labels');
        if (preg_match('/^(?:' . $figure . '\.?\h*)?(\d+[a-z]?)\b/iu', $caption, $number)
            && preg_match('/\b(?:' . $figure . '\.?|' . ilLearningPageAssistantVocabulary::pattern('material_markers') . ')\h*'
                . preg_quote($number[1], '/') . '\b/iu', $task)) {
            return true;
        }
        // Shared nouns, e.g. "Messreihe" in the task and "Messreihen" in the caption.
        $nouns = static function (string $text): array {
            preg_match_all('/\b\p{Lu}\p{Ll}{6,}/u', $text, $words);
            return array_map(static fn(string $word): string => mb_substr(mb_strtolower($word), 0, 8), $words[0]);
        };
        if (array_intersect($nouns($task), $nouns($caption))) {
            return true;
        }
        return false;
    }

    public static function normalizeLineBreaks(string $text): string
    {
        return preg_replace(
            '~(?:\[tex\].*?\[/tex\]|\\\\\(.*?\\\\\)|\\\\\[.*?\\\\\])(*SKIP)(*F)|\\\\(?:r\\\\)?n(?=\h|\p{Lu}|\\\\n|$)~us',
            "\n",
            $text
        ) ?? $text;
    }

    private static ?bool $mathJax = null;

    public static function mathJaxEnabled(): bool
    {
        if (self::$mathJax === null) {
            try {
                $config = (new ilMathJaxConfigSettingsRepository(new ilSetting('MathJax')))->getConfig();
                self::$mathJax = $config->isClientEnabled() || ($config->isServerEnabled() && $config->isServerForBrowser());
            } catch (Throwable) {
                self::$mathJax = false;
            }
        }
        return self::$mathJax;
    }

    /**
     * Brings formulas into ILIAS notation: JSON-escaped closing tags and \( … \) delimiters become [tex] … [/tex].
     * Without MathJax, simple powers inside tags are left bare so that they become native superscripts.
     */
    public static function normalizeFormulas(string $text): string
    {
        $text = preg_replace_callback('~\[tex\](.*?)\[\\\\?/tex\]~is',
            static fn(array $match): string => '[tex]' . str_replace('\\/', '/', $match[1]) . '[/tex]', $text) ?? $text;
        $text = preg_replace('~\[tex\].*?\[/tex\](*SKIP)(*F)|\\\\\((.+?)\\\\\)~s', '[tex]$1[/tex]', $text) ?? $text;
        if (!self::mathJaxEnabled()) {
            $text = preg_replace('~\[tex\]\s*(\d+)\s*\^\s*\{?\s*([+-]?\d+|[a-zA-Z])\s*\}?\s*\[/tex\]~i', '$1^{$2}', $text) ?? $text;
        }
        return $text;
    }

    /**
     * A table row that only continues the row above, as a PDF writes wrapped cell text line by line, is joined to it:
     * some cell goes on in lower case or after a hyphenated word ("Voll-" + "endung"). Returns the rows and whether
     * anything was joined.
     */
    public static function mergeWrappedRows(array $rows): array
    {
        $result = [];
        $merged = false;
        foreach ($rows as $row) {
            $row = array_values(array_map(static fn($cell): string => trim((string) $cell), (array) $row));
            $previous = $result ? $result[array_key_last($result)] : null;
            // Most filled cells have to go on, so that a table of short words in lower case ("rot", "blau") stays as it is.
            $continues = false;
            if ($previous !== null && count($previous) === count($row)) {
                $filled = 0;
                $going = 0;
                foreach ($row as $index => $cell) {
                    $above = $previous[$index] ?? '';
                    if ($cell === '') {
                        continue;
                    }
                    $filled++;
                    if ($above !== '' && (preg_match('/^\p{Ll}/u', $cell) || preg_match('/\p{L}-$/u', $above))) {
                        $going++;
                    }
                }
                $continues = $filled > 0 && $going * 2 > $filled;
            }
            if (!$continues) {
                $result[] = $row;
                continue;
            }
            $merged = true;
            foreach ($row as $index => $cell) {
                $above = $previous[$index] ?? '';
                $previous[$index] = $cell === '' ? $above : ($above === '' ? $cell
                    : (preg_match('/\p{Ll}-$/u', $above) && preg_match('/^\p{Ll}/u', $cell) ? mb_substr($above, 0, -1) . $cell : $above . ' ' . $cell));
            }
            $result[array_key_last($result)] = $previous;
        }
        return [$result, $merged];
    }

    /** Consecutive paragraphs that start with a bullet sign become one native bullet list. */
    public static function mergeBulletLists(DOMDocument $document): void
    {
        // "*" counts too: the AI sometimes writes lists the Markdown way.
        $bullet = '/^\h*[•●▪◦‣·*\-–]\h+/u';
        // Paragraphs that hold nothing but a bullet sign (empty writing lines of a worksheet) are left out.
        foreach (iterator_to_array((new DOMXPath($document))->query('//PageContent[Paragraph]')) as $content) {
            $paragraph = $content->firstElementChild;
            if ($content->childElementCount === 1 && $paragraph->getElementsByTagName('*')->length === 0
                && preg_match('/^\h*[•●▪◦‣·*\-–]?\h*$/u', $paragraph->textContent) && trim($paragraph->textContent) !== '') {
                $content->parentNode?->removeChild($content);
            }
        }
        $bulletParagraph = static function (?DOMNode $content) use ($bullet): ?DOMElement {
            if (!$content instanceof DOMElement || $content->tagName !== 'PageContent' || $content->childElementCount !== 1) {
                return null;
            }
            $paragraph = $content->firstElementChild;
            return $paragraph instanceof DOMElement && $paragraph->tagName === 'Paragraph'
                && in_array($paragraph->getAttribute('Characteristic'), ['', 'Standard'], true)
                && $paragraph->getElementsByTagName('SimpleListItem')->length === 0
                && $paragraph->getElementsByTagName('br')->length === 0
                && preg_match($bullet, $paragraph->textContent) ? $paragraph : null;
        };
        $previousElement = static function (DOMNode $node): ?DOMNode {
            for ($node = $node->previousSibling; $node !== null && !$node instanceof DOMElement; $node = $node->previousSibling) {
            }
            return $node;
        };
        foreach (iterator_to_array((new DOMXPath($document))->query('//PageContent[Paragraph]')) as $content) {
            if ($content->parentNode === null || $bulletParagraph($content) === null || $bulletParagraph($previousElement($content)) !== null) {
                continue;
            }
            $run = [$content];
            for ($next = $content->nextSibling; $next !== null; $next = $next->nextSibling) {
                if (!$next instanceof DOMElement) {
                    continue;
                }
                if ($bulletParagraph($next) === null) {
                    break;
                }
                $run[] = $next;
            }
            if (count($run) < 2) {
                continue;
            }
            // Items that all bring their own number after the bullet ("• 1. …") make a numbered list without the bullets.
            $numbered = !array_filter($run, static fn(DOMElement $item): bool
                => !preg_match('/^\h*[•●▪◦‣·*\-–]\h+\d{1,2}[.)]\h/u', $item->firstElementChild->textContent));
            $list = $document->createElement($numbered ? 'SimpleNumberedList' : 'SimpleBulletList');
            foreach ($run as $item) {
                $paragraph = $item->firstElementChild;
                $listItem = $list->appendChild($document->createElement('SimpleListItem'));
                while ($paragraph->firstChild !== null) {
                    $listItem->appendChild($paragraph->firstChild);
                }
                if ($listItem->firstChild instanceof DOMText) {
                    $value = preg_replace($bullet, '', $listItem->firstChild->nodeValue) ?? $listItem->firstChild->nodeValue;
                    $listItem->firstChild->nodeValue = $numbered ? (preg_replace('/^\d{1,2}[.)]\h+/u', '', $value) ?? $value) : $value;
                }
            }
            $run[0]->firstElementChild->appendChild($list);
            foreach (array_slice($run, 1) as $item) {
                $item->parentNode->removeChild($item);
            }
        }
    }

    public static function appendParagraphText(DOMElement $paragraph, string $text, bool $nativeSuperscripts = false): void
    {
        $document = $paragraph->ownerDocument;
        // A slash that the AI escaped once too often in its JSON answer ("Kaufmann\/ Kauffrau") is a plain slash.
        $text = self::normalizeFormulas(self::normalizeLineBreaks(str_replace('\\/', '/', $text)));
        $lines = preg_split('/\R/u', $text);
        // Lines with nothing but a bullet sign are empty writing lines; they add nothing to the page.
        if ($lines && count($lines) > 1) {
            $lines = array_values(array_filter($lines, static fn(string $line): bool => !preg_match('/^\h*[•●▪◦‣·*]\h*$/u', $line)));
        }
        if ($lines && count($lines) > 1) {
            foreach ($lines as $index => $line) {
                if ($index > 0) {
                    $paragraph->appendChild($document->createElement('br'));
                }
                self::appendParagraphText($paragraph, $line, $nativeSuperscripts);
            }
            return;
        }
        // Bold text of the original, marked [str]…[/str] by the PDF reading, becomes bold (Strong) on the page.
        $bold = preg_split('~\[str\](.*?)\[/str\]~su', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        if (count($bold) > 1) {
            foreach ($bold as $index => $part) {
                if ($part === '') {
                    continue;
                }
                $target = $index % 2 === 1 ? $paragraph->appendChild($document->createElement('Strong')) : $paragraph;
                self::appendParagraphText($target, $part, $nativeSuperscripts);
            }
            return;
        }
        $taggedFormula = '\[tex\].*?\[/tex\]';
        $delimitedPower = '\\\\\(\s*(\d+\^\{?[+-]?\d+\}?)\s*\\\\\)|\$\s*(\d+\^\{?[+-]?\d+\}?)\s*\$';
        $text = $nativeSuperscripts
            ? (preg_replace('~' . $delimitedPower . '|\[tex\]\s*(\d+\^\{?[+-]?\d+\}?)\s*\[/tex\]~i', '$1$2$3', $text) ?? $text)
            : (preg_replace('~' . $taggedFormula . '(*SKIP)(*F)|' . $delimitedPower . '~i', '$1$2', $text) ?? $text);
        $powerPattern = $nativeSuperscripts || !self::mathJaxEnabled() ? '[+-]?\d+|[a-zA-Z]' : '[+-]?\d+';
        $pattern = '~' . $taggedFormula . '(*SKIP)(*F)|(?<![\w^])(?<base>\d+)\^(?:\{(?<braced>' . $powerPattern
            . ')\}|(?<plain>[+-]?\d+))(?![\w}])'
            . ($nativeSuperscripts ? '|Σ_\{(?<lower>[a-zA-Z]=[+-]?\d+)\}\^\{(?<upper>[+-]?\d+)\}' : '') . '~iu';
        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        if (!$matches) {
            self::appendScriptText($paragraph, $text);
            return;
        }
        $mathJax = !$nativeSuperscripts && self::mathJaxEnabled();
        $offset = 0;
        foreach ($matches as $match) {
            [$source, $start] = $match[0];
            self::appendScriptText($paragraph, substr($text, $offset, $start - $offset));
            $base = $match['base'][0];
            $power = $match['braced'][0] ?? $match['plain'][0];
            if (($match['lower'][0] ?? null) !== null) {
                $paragraph->appendChild($document->createTextNode('Σ'));
                $paragraph->appendChild($document->createElement('Sub'))->appendChild($document->createTextNode($match['lower'][0]));
                $paragraph->appendChild($document->createElement('Sup'))->appendChild($document->createTextNode($match['upper'][0]));
            } elseif ($mathJax) {
                $paragraph->appendChild($document->createTextNode('[tex]' . $base . '^{' . $power . '}[/tex]'));
            } else {
                $paragraph->appendChild($document->createTextNode($base));
                $paragraph->appendChild($document->createElement('Sup'))->appendChild($document->createTextNode($power));
            }
            $offset = $start + strlen($source);
        }
        self::appendScriptText($paragraph, substr($text, $offset));
    }

    /**
     * The first row is a header if the table has further rows and all its cells are short labels without numbers,
     * e.g. "Quantity | Unit"; a row of tasks such as "a) 2 + 3 =" is content.
     */
    public static function looksLikeHeaderRow(array $rows): bool
    {
        if (count($rows) < 2 || !is_array($rows[0]) || count($rows[0]) < 2) {
            return false;
        }
        $numericColumns = 0;
        $textLabels = 0;
        foreach ($rows[0] as $column => $cell) {
            $cell = trim((string) $cell);
            // A leading number of the entry ("1. Gruppe A") does not make a label content.
            $cell = preg_replace('/^\d{1,2}[.)]\h+(?=\p{L})/u', '', $cell) ?? $cell;
            if ($cell === '' || mb_strlen($cell) > 160 || !preg_match('/\p{L}/u', $cell) || preg_match('/[=]|[:.]$/u', $cell)) {
                return false;
            }
            if (mb_strlen($cell) <= 40 && !preg_match('/\p{N}/u', $cell)) {
                $textLabels++;
            }
            if (!preg_match('/^\h*[+\-−]?\h*\d/u', $cell)
                && preg_match('/^\h*[+\-−]?\h*\d/u', (string) ($rows[1][$column] ?? ''))) {
                $numericColumns++;
            }
        }
        return $textLabels === count($rows[0]) || $numericColumns >= 2;
    }

    /** A short label with a colon at the start of a line, also a law reference such as "§ 433 Abs. 1 BGB:". */
    public const LABEL_PATTERN = '/^(\p{L}[\p{L}\h\/-]{1,30}:|§{1,2}\h*\d+[a-z]?(?:\h+Abs\.\h*\d+)?(?:\h+(?:Satz|Nr\.)\h*\d+)?\h+\p{L}{2,12}:)\h+(?=\S)/u';

    /** A line that starts with a short label such as "Zeit:" shows the label in bold. */
    public static function appendLabeledText(DOMElement $paragraph, string $line, bool $nativeSuperscripts = false): void
    {
        $line = str_replace('\\/', '/', $line);
        if (preg_match(self::LABEL_PATTERN, $line, $match) && (str_starts_with($match[1], '§') || count(preg_split('/\h+/u', $match[1])) <= 4)) {
            $paragraph->appendChild($paragraph->ownerDocument->createElement('Strong'))
                ->appendChild($paragraph->ownerDocument->createTextNode($match[1]));
            $paragraph->appendChild($paragraph->ownerDocument->createTextNode(' '));
            $line = substr($line, strlen($match[0]));
        }
        self::appendParagraphText($paragraph, $line, $nativeSuperscripts);
    }

    /** Writes text; web addresses in it become links that open in ILIAS. */
    private static function appendLinkedText(DOMElement $paragraph, string $text): void
    {
        $document = $paragraph->ownerDocument;
        // A link with its own text, written as [text](address), keeps that text.
        $labelled = preg_split('~\[([^\]\n]{1,200})\]\(((?:https?://|www\.)[^\s)]+)\)~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        if (count($labelled) > 1) {
            for ($index = 0; $index < count($labelled); $index += 3) {
                self::appendLinkedText($paragraph, $labelled[$index]);
                if (isset($labelled[$index + 2])) {
                    $url = $labelled[$index + 2];
                    $link = $paragraph->appendChild($document->createElement('ExtLink'));
                    $link->setAttribute('Href', preg_match('~^https?://~i', $url) ? $url : 'https://' . $url);
                    $link->appendChild($document->createTextNode(trim($labelled[$index + 1])));
                }
            }
            return;
        }
        $parts = preg_split('~((?:https?://|www\.)[^\s<>"„“”»«]+)~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                if ($part !== '') {
                    $paragraph->appendChild($document->createTextNode($part));
                }
                continue;
            }
            // Punctuation at the end belongs to the sentence, not to the address.
            $url = rtrim($part, '.,;:!?)]\'');
            $rest = substr($part, strlen($url));
            $link = $paragraph->appendChild($document->createElement('ExtLink'));
            $link->setAttribute('Href', preg_match('~^https?://~i', $url) ? $url : 'https://' . $url);
            $link->appendChild($document->createTextNode($url));
            if ($rest !== '') {
                $paragraph->appendChild($document->createTextNode($rest));
            }
        }
    }

    /** Writes text and turns a subscript written as _{…} after a letter, digit or bracket into a native subscript. */
    private static function appendScriptText(DOMElement $paragraph, string $text): void
    {
        $document = $paragraph->ownerDocument;
        $parts = preg_split('~(\[tex\].*?\[/tex\])~is', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$text];
        foreach ($parts as $part) {
            $pieces = str_starts_with(strtolower($part), '[tex]') ? [$part]
                : (preg_split('~(?<=[\p{L}\p{N})\]])_\{([^{}]{1,8})\}~u', $part, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$part]);
            foreach ($pieces as $number => $piece) {
                if ($number % 2 === 1) {
                    $paragraph->appendChild($document->createElement('Sub'))->appendChild($document->createTextNode($piece));
                } elseif ($piece !== '') {
                    self::appendLinkedText($paragraph, $piece);
                }
            }
        }
    }

    public static function canCreate(int $refId): bool
    {
        global $DIC;

        return $refId > 0 && $DIC->repositoryTree()->isInTree($refId)
            && in_array(ilObject::_lookupType($refId, true), ['root', 'cat', 'crs', 'grp', 'fold'], true)
            && $DIC->access()->checkAccess('create', '', $refId, 'lm');
    }

    public static function create(int $refId, array $draft): array
    {
        $module = new ilObjLearningModule();
        $module->setTitle($draft['title']);
        $module->create();
        try {
            $module->createReference();
            $module->putInTree($refId);
            $module->setPermissions($refId);
            $module->setCleanFrames(true);
            $module->update();
            $module->createLMTree();

            $chapter = new ilStructureObject($module);
            $chapter->setTitle(ilLearningPageAssistantPlugin::pageText('introductory_chapter_title'));
            $chapter->setLMId($module->getId());
            $chapter->create();
            ilLMObject::putInTree($chapter, $module->getLMTree()->getRootId(), ilTree::POS_LAST_NODE);

            $page = new ilLMPageObject($module);
            $page->setTitle($draft['page']);
            $page->setLMId($module->getId());
            $page->create();
            ilLMObject::putInTree($page, $chapter->getId(), ilTree::POS_LAST_NODE);

            self::writePage($page, $draft['text']);
            return [
                'title' => $module->getTitle(),
                'url' => 'ilias.php?' . http_build_query([
                    'baseClass' => 'illmeditorgui',
                    'ref_id' => $module->getRefId(),
                ]),
            ];
        } catch (Throwable $error) {
            $module->delete();
            throw $error;
        }
    }
}
