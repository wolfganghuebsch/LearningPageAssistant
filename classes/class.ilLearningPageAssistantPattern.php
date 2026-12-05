<?php

declare(strict_types=1);

/**
 * The school's pattern pages: they show how a well designed learning page looks. The administration keeps any number
 * of them, each with a title and a description of the pages it is meant for, e.g. the worksheet of the school and a
 * general pattern for instructions or information texts, so that not every page is pressed into the form of a
 * worksheet. The plugin keeps them itself (as page XML); for editing it opens a temporary learning module with the
 * ILIAS editor and takes the page back afterwards. Their outlines go along with every import and optimisation as
 * templates for the design, never for the content; the AI chooses the fitting one by its description.
 *
 * Each pattern page has a key (column "kind"): "worksheet" for the pattern of earlier versions, "general" for the
 * general pattern and a generated key for every other one.
 */
final class ilLearningPageAssistantPattern
{
    /** Keys of the two pattern pages the plugin brings a basic pattern, a title and a description for. */
    public const WORKSHEET = 'worksheet';
    public const GENERAL = 'general';

    /**
     * There are exactly two pattern pages: the worksheet and the standard pattern page (key "general") for all other
     * pages. They decide the design; the many kinds of sheets are told apart by the page plans, which decide the
     * structure and each name one of these two pattern pages.
     */
    public const KEYS = [self::WORKSHEET, self::GENERAL];
    public const MAX = 2;

    /** A valid key of a pattern page; anything else is the worksheet. */
    public static function kind(mixed $kind): string
    {
        return is_string($kind) && preg_match('/^[a-z0-9]{1,20}$/', $kind) ? $kind : self::WORKSHEET;
    }

    /** A new key for a pattern page. */
    public static function newKey(): string
    {
        return 'p' . bin2hex(random_bytes(5));
    }

    /**
     * All stored pattern pages in the order they were created, with title and description (the defaults of the
     * plugin where the administration left them empty).
     *
     * @return list<array{key: string, title: string, description: string}>
     */
    public static function all(): array
    {
        global $DIC;
        $patterns = [];
        try {
            if (!self::available()) {
                return [];
            }
            $db = $DIC->database();
            $result = $db->query('SELECT kind, title, description FROM ' . self::TABLE . ' ORDER BY id');
            while ($row = $db->fetchAssoc($result)) {
                $key = self::kind($row['kind'] ?? '');
                // Pattern pages of earlier versions beyond the two are left out (removed by the database update).
                if (!in_array($key, self::KEYS, true)) {
                    continue;
                }
                $patterns[$key] = ['key' => $key, 'title' => self::title($key, (string) ($row['title'] ?? '')),
                    'description' => self::description($key, (string) ($row['description'] ?? ''))];
            }
        } catch (Throwable) {
            return [];
        }
        // The worksheet stays first, as the pattern every installation had.
        uksort($patterns, static fn(string $a, string $b): int => ($b === self::WORKSHEET) <=> ($a === self::WORKSHEET));
        return array_values($patterns);
    }

    /** The pattern page with a key, or null. */
    public static function get(string $key): ?array
    {
        foreach (self::all() as $pattern) {
            if ($pattern['key'] === $key) {
                return $pattern;
            }
        }
        return null;
    }

    /** Earlier default titles of the two pattern pages that are no longer used (see title()). */
    private const OLD_DEFAULT_TITLES = ['Arbeitsblatt', 'Standard', 'Allgemein', 'Worksheet', 'General'];

    /** The title of a pattern page; without one the plugin names the worksheet and the general pattern itself. */
    private static function title(string $key, string $title): string
    {
        $title = trim($title);
        // Titles stored with the earlier defaults ("Arbeitsblatt", "Standard" …) take today's names of the language file
        // ("Design Arbeitsblatt", "Design Infoseite"), so that design and page plan never share a name.
        if ($title !== '' && !in_array($title, self::OLD_DEFAULT_TITLES, true)) {
            return $title;
        }
        return in_array($key, [self::WORKSHEET, self::GENERAL], true)
            ? ilLearningPageAssistantPlugin::text('config_pattern_kind_' . $key) : $key;
    }

    /** The description of the pages a pattern is meant for; the plugin has defaults for its two patterns. */
    private static function description(string $key, string $description): string
    {
        $description = trim($description);
        if ($description !== '') {
            return $description;
        }
        return in_array($key, [self::WORKSHEET, self::GENERAL], true)
            ? ilLearningPageAssistantPlugin::text('pattern_default_use_' . $key) : '';
    }

    /**
     * The pattern pages for the prompt file (see ilLearningPageAssistantConfigGUI::promptData()): key, title and
     * description as stored (empty for the defaults), the page XML and its pictures (file name and content in base64),
     * so that another installation gets the same pattern pages.
     *
     * @return list<array{key: string, title: string, description: string, xml: string, pictures: array<string, array{name: string, data: string}>}>
     */
    public static function exportData(): array
    {
        global $DIC;
        $data = [];
        try {
            if (!self::available()) {
                return [];
            }
            $db = $DIC->database();
            $result = $db->query('SELECT kind, title, description FROM ' . self::TABLE . ' ORDER BY id');
            while ($row = $db->fetchAssoc($result)) {
                $key = self::kind($row['kind'] ?? '');
                $xml = self::xml($key);
                if (!in_array($key, self::KEYS, true) || $xml === '') {
                    continue;
                }
                $pictures = [];
                preg_match_all('/il__mob_(\d+)/', $xml, $matches);
                foreach (array_unique(array_map('intval', $matches[1])) as $mobId) {
                    $image = ilLearningPageAssistantLearningModule::mobImage($mobId);
                    if ($image !== null) {
                        $pictures[(string) $mobId] = ['name' => 'pattern_' . $mobId . '.' . $image['extension'], 'data' => base64_encode($image['bytes'])];
                    }
                }
                $data[] = ['key' => $key, 'title' => trim((string) ($row['title'] ?? '')), 'description' => trim((string) ($row['description'] ?? '')),
                    'xml' => $xml, 'pictures' => $pictures];
            }
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant pattern export: ' . $error->getMessage());
        }
        return $data;
    }

    /** Whether data of a prompt file are pattern pages in the format of exportData(). */
    public static function validData(mixed $data): bool
    {
        if (!is_array($data) || !array_is_list($data)) {
            return false;
        }
        foreach ($data as $pattern) {
            if (!is_array($pattern) || !in_array($pattern['key'] ?? null, self::KEYS, true) || !is_string($pattern['xml'] ?? null)
                || !is_string($pattern['title'] ?? '') || !is_string($pattern['description'] ?? '') || !is_array($pattern['pictures'] ?? [])) {
                return false;
            }
            $document = new DOMDocument('1.0', 'UTF-8');
            if (!@$document->loadXML($pattern['xml'], LIBXML_NONET)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Takes over the pattern pages of a prompt file (format of exportData()): each picture becomes a media object of
     * this installation and the page XML points to it; title and description are taken over. A pattern page whose
     * picture cannot be created stays as it is.
     */
    public static function importData(array $data): void
    {
        foreach ($data as $pattern) {
            $xml = (string) $pattern['xml'];
            try {
                $ids = [];
                foreach ($pattern['pictures'] ?? [] as $oldId => $picture) {
                    $bytes = base64_decode((string) ($picture['data'] ?? ''), true);
                    $name = basename((string) ($picture['name'] ?? 'pattern.png'));
                    if ($bytes === false || @getimagesizefromstring($bytes) === false) {
                        throw new RuntimeException('picture ' . $oldId . ' is no image');
                    }
                    $file = tempnam(sys_get_temp_dir(), 'xlpa-pattern-');
                    if ($file === false || file_put_contents($file, $bytes) === false) {
                        throw new RuntimeException('no temporary file');
                    }
                    try {
                        $object = new ilObjMediaObject();
                        $object->setTitle($name);
                        $object->create();
                        $object->createDirectory();
                        $object->addMediaItemFromLocalFile('Standard', $file, $name);
                        $object->update();
                    } finally {
                        @unlink($file);
                    }
                    $ids['il__mob_' . (int) $oldId] = 'il__mob_' . $object->getId();
                }
                // Longer ids first, so that il__mob_12 never replaces the start of il__mob_123.
                uksort($ids, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
                $xml = preg_replace_callback('/il__mob_\d+/', static fn(array $match): string => $ids[$match[0]] ?? $match[0], $xml) ?? $xml;
                self::store($pattern['key'], $xml);
                self::setMeta($pattern['key'], (string) ($pattern['title'] ?? ''), (string) ($pattern['description'] ?? ''));
            } catch (Throwable $error) {
                ilLearningPageAssistantLog::error('LearningPageAssistant pattern import (' . $pattern['key'] . '): ' . $error->getMessage());
            }
        }
    }

    /** Changes title and description of a stored pattern page. */
    public static function setMeta(string $key, string $title, string $description): void
    {
        global $DIC;
        if (!self::available()) {
            return;
        }
        $DIC->database()->update(self::TABLE, [
            'title' => ['text', mb_substr(ilLearningPageAssistantPlugin::storable(trim($title)), 0, 120)],
            'description' => ['text', mb_substr(ilLearningPageAssistantPlugin::storable(trim($description)), 0, 1000)],
        ], ['kind' => ['text', self::kind($key)]]);
    }

    /**
     * Removes every pattern page beyond the worksheet and the standard pattern page, with the usages of its pictures,
     * and gives the standard pattern page back its name where it still has the old one ("Allgemein"); called by the
     * database update of the plugin.
     */
    public static function removeExtra(ilDBInterface $db): void
    {
        if (!$db->tableExists(self::TABLE)) {
            return;
        }
        $result = $db->query('SELECT id, kind FROM ' . self::TABLE);
        while ($row = $db->fetchAssoc($result)) {
            if (!in_array((string) $row['kind'], self::KEYS, true)) {
                ilObjMediaObject::_deleteAllUsages(self::MOB_USAGE, (int) $row['id']);
                $db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s', ['integer'], [(int) $row['id']]);
            }
        }
        if ($db->tableColumnExists(self::TABLE, 'title')) {
            $db->manipulateF('UPDATE ' . self::TABLE . ' SET title = %s WHERE kind = %s AND title IN (%s, %s)',
                ['text', 'text', 'text', 'text'], ['', self::GENERAL, 'Allgemein', 'General']);
        }
    }

    /** Deletes a pattern page; the last one stays, so that the AI always has a pattern if the switch is on. */
    public static function delete(string $key): bool
    {
        global $DIC;
        if (count(self::all()) < 2 || self::get($key) === null) {
            return false;
        }
        // Its pictures lose this usage; pictures the plugin keeps for the basic pattern stay with their files.
        ilObjMediaObject::_deleteAllUsages(self::MOB_USAGE, self::rowId(self::kind($key)));
        $DIC->database()->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE kind = %s', ['text'], [self::kind($key)]);
        return true;
    }

    /**
     * Builders for the page XML of a basic pattern. Every text is a language variable (prefix + key); it may carry the
     * markup of the ILIAS editor, e.g. [str]...[/str] or [xln url="..."]...[/xln], which ILIAS turns into page XML.
     * A text with line breaks becomes one paragraph per line.
     *
     * @return array<string, Closure>
     */
    private static function builders(DOMDocument $document, string $prefix): array
    {
        global $DIC;
        $language = $DIC->language()->getLangKey();
        $text = static fn(string $key, string ...$values): string => ilLearningPageAssistantPlugin::content($prefix . $key, ...$values);
        // Every element of a page stands in a PageContent of its own.
        $content = static function (DOMElement $element) use ($document): DOMElement {
            $wrapper = $document->createElement('PageContent');
            $wrapper->appendChild($element);
            return $wrapper;
        };
        // One paragraph in a style of the page editor; ILIAS converts the editor markup of its text into page XML.
        $line = static function (string $value, string $style) use ($document, $content, $language): DOMElement {
            $element = $document->createElement('Paragraph');
            $element->setAttribute('Language', $language);
            $element->setAttribute('Characteristic', $style);
            $fragment = $document->createDocumentFragment();
            if ($fragment->appendXML(ilPCParagraph::_input2xml($value, $language, false, false))) {
                $element->appendChild($fragment);
            } else {
                $element->appendChild($document->createTextNode(strip_tags($value)));
            }
            return $content($element);
        };
        $paragraph = static fn(string $key, string $style = 'Standard'): DOMElement => $line($text($key), $style);
        // The lines of a text, each a paragraph of its own.
        $paragraphs = static fn(string $key): array => array_map(static fn(string $value): DOMElement => $line(trim($value), 'Standard'),
            array_values(array_filter(preg_split('/\R/u', $text($key)) ?: [], static fn(string $value): bool => trim($value) !== '')));
        // A box in one of the standard styles of the page editor (Information, Mnemonic, Example ...).
        $section = static function (string $style, DOMElement ...$children) use ($document, $content): DOMElement {
            $element = $document->createElement('Section');
            $element->setAttribute('Characteristic', $style);
            foreach ($children as $child) {
                $element->appendChild($child);
            }
            return $content($element);
        };
        // A bulleted (Unordered) or numbered (Ordered) list with one paragraph per item.
        $list = static function (string $type, string ...$keys) use ($document, $content, $paragraph): DOMElement {
            $element = $document->createElement('List');
            $element->setAttribute('Type', $type);
            if ($type === 'Ordered') {
                $element->setAttribute('NumberingType', 'Number');
            }
            foreach ($keys as $key) {
                $item = $document->createElement('ListItem');
                $item->appendChild($paragraph($key));
                $element->appendChild($item);
            }
            return $content($element);
        };
        // A data table; the first row is the header row.
        $table = static function (array $rows) use ($document, $content, $paragraph, $language): DOMElement {
            $element = $document->createElement('Table');
            $element->setAttribute('Language', $language);
            $element->setAttribute('DataTable', 'y');
            foreach ($rows as $number => $cells) {
                $row = $document->createElement('TableRow');
                foreach ($cells as $key) {
                    $cell = $document->createElement('TableData');
                    if ($number === 0) {
                        $cell->setAttribute('Class', 'StandardHeader');
                    }
                    $cell->appendChild($paragraph($key, 'TableContent'));
                    $row->appendChild($cell);
                }
                $element->appendChild($row);
            }
            return $content($element);
        };
        // An accordion or a carousel: each tab has a caption and its elements.
        $tabs = static function (string $type, string $behavior, array $tabs) use ($document, $content): DOMElement {
            $element = $document->createElement('Tabs');
            $element->setAttribute('Type', $type);
            if ($behavior !== '') {
                $element->setAttribute('Behavior', $behavior);
            }
            foreach ($tabs as [$caption, $children]) {
                $tab = $document->createElement('Tab');
                foreach ($children as $child) {
                    $tab->appendChild($child);
                }
                $tab->appendChild($document->createElement('TabCaption'))->appendChild($document->createTextNode($caption));
                $element->appendChild($tab);
            }
            return $content($element);
        };
        // A picture of the plugin (assets/pattern) with its place on the page (LeftFloat and RightFloat let the
        // text flow around it), its size, a caption below it and a text for screen readers.
        $picture = static function (string $name, string $align, int $width, int $height) use ($document, $content, $text): DOMElement {
            $element = $document->createElement('MediaObject');
            $element->appendChild($document->createElement('MediaAlias'))->setAttribute('OriginId', 'il__mob_' . self::picture($name));
            $item = $element->appendChild($document->createElement('MediaAliasItem'));
            $item->setAttribute('Purpose', 'Standard');
            $layout = $item->appendChild($document->createElement('Layout'));
            $layout->setAttribute('HorizontalAlign', $align);
            $layout->setAttribute('Width', (string) $width);
            $layout->setAttribute('Height', (string) $height);
            $caption = $item->appendChild($document->createElement('Caption'));
            $caption->setAttribute('Align', 'bottom');
            $caption->appendChild($document->createTextNode($text($name . '_caption')));
            $item->appendChild($document->createElement('TextRepresentation'))->appendChild($document->createTextNode($text($name . '_alt')));
            return $content($element);
        };
        // Columns: side by side from medium screen width on, one below the other on small screens.
        $grid = static function (array ...$cells) use ($document, $content): DOMElement {
            $element = $document->createElement('Grid');
            $width = (string) intdiv(12, max(1, count($cells)));
            foreach ($cells as $children) {
                $cell = $document->createElement('GridCell');
                foreach (['WIDTH_XS' => '12', 'WIDTH_S' => '12', 'WIDTH_M' => $width, 'WIDTH_L' => $width, 'WIDTH_XL' => $width] as $name => $value) {
                    $cell->setAttribute($name, $value);
                }
                foreach ($children as $child) {
                    $cell->appendChild($child);
                }
                $element->appendChild($cell);
            }
            return $content($element);
        };
        return compact('text', 'paragraph', 'paragraphs', 'section', 'list', 'table', 'tabs', 'picture', 'grid');
    }

    /**
     * The basic worksheet pattern as page XML: one learning situation as the Lower Saxony guideline SchuCu-BBS asks
     * for it, on a neutral topic. Head box (learning field and situation, objective, social form, working time, result
     * of the action), the situation with a quoted e-mail and a transition, the work order as tasks along the complete
     * action (inform, plan and decide, carry out, check, evaluate and reflect), each with its heading and its own task
     * box (parts a), b) or numbered steps inside), materials M1–M5 with sources, the submission, graded help and an
     * extra task. Texts: pattern_worksheet_*.
     */
    private static function worksheetXml(): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->appendChild($document->createElement('PageObject'));
        ['text' => $text, 'paragraph' => $paragraph, 'paragraphs' => $paragraphs, 'section' => $section, 'table' => $table,
            'tabs' => $tabs] = self::builders($document, 'pattern_worksheet_');
        $closed = static fn(array $entries): DOMElement => $tabs('VerticalAccordion', 'AllClosed',
            array_map(static fn(array $entry): array => [$text($entry[0]), [$paragraph($entry[1])]], $entries));
        $task = static fn(string $name): array => [$paragraph('task_' . $name . '_heading', 'Headline3'),
            $section('Interaction', ...$paragraphs('task_' . $name))];
        $elements = [
            $paragraph('title', 'Headline1'),
            $section('Information', $paragraph('head_field'), $paragraph('head_goal'), $paragraph('head_form'),
                $paragraph('head_time'), $paragraph('head_result')),
            $paragraph('situation_heading', 'Headline2'),
            $section('Information', $paragraph('situation_1'), $paragraph('situation_2')),
            $section('Citation', $paragraph('mail_from'), $paragraph('mail_to'), $paragraph('mail_subject'), $paragraph('mail_salutation'),
                $paragraph('mail_text'), $paragraph('mail_closing'), $paragraph('mail_name')),
            $section('Information', $paragraph('situation_note')),
            $section('Block', $paragraph('transition_start')),
            $paragraph('tasks_heading', 'Headline2'),
            ...$task('inform'),
            ...$task('plan'),
            ...$task('do'),
            ...$task('check'),
            ...$task('reflect'),
            $section('Block', $paragraph('transition_materials')),
            $paragraph('materials_heading', 'Headline2'),
            $paragraph('m1_heading', 'Headline3'),
            $section('Citation', $paragraph('m1_text'), $paragraph('m1_text_2'), $paragraph('m1_source')),
            $paragraph('m2_heading', 'Headline3'),
            $section('Citation', $paragraph('m2_1'), $paragraph('m2_2'), $paragraph('m2_3')),
            $paragraph('m3_heading', 'Headline3'),
            $table([
                ['m3_waste', 'm3_amount', 'm3_note'],
                ['m3_cardboard', 'm3_cardboard_amount', 'm3_cardboard_note'],
                ['m3_yoghurt', 'm3_yoghurt_amount', 'm3_yoghurt_note'],
                ['m3_coffee', 'm3_coffee_amount', 'm3_coffee_note'],
                ['m3_pizza', 'm3_pizza_amount', 'm3_pizza_note'],
            ]),
            $paragraph('m4_heading', 'Headline3'),
            $section('Citation', $paragraph('m4_text'), $paragraph('m4_source')),
            $paragraph('m5_heading', 'Headline3'),
            $table([
                ['m5_criterion', 'm5_a', 'm5_b'],
                ['m5_way', 'm5_way_a', 'm5_way_b'],
                ['m5_view', 'm5_view_a', 'm5_view_b'],
                ['m5_space', 'm5_space_a', 'm5_space_b'],
            ]),
            $section('Attention', $paragraph('m5_warning')),
            $section('Block', $paragraph('transition_submission')),
            $paragraph('submission_heading', 'Headline2'),
            $section('Information', $paragraph('submission')),
            $section('Example', $paragraph('example')),
            $section('Mnemonic', $paragraph('key_point')),
            $paragraph('help_heading', 'Headline2'),
            $closed([['help_1_caption', 'help_1'], ['help_2_caption', 'help_2']]),
            $paragraph('challenge_heading', 'Headline2'),
            $section('Additional', $paragraph('challenge')),
        ];
        foreach ($elements as $element) {
            $root->appendChild($element);
        }
        return (string) $document->saveXML($root);
    }

    /**
     * The basic general pattern as page XML: instructions on a neutral topic that show every element of the ILIAS
     * page editor a pattern page can hold without other objects: headings, paragraphs with all character formats
     * (bold, italic, accent, important, quotation, code, keyword, superscript, marked text, footnote, external link),
     * bulleted and numbered lists, all standard box styles, a data table with a header row, columns, a carousel
     * and an accordion. Elements that need objects of their own (images, files, questions, maps, embedded pages)
     * stay out. Texts: pattern_general_*.
     */
    private static function generalXml(): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->appendChild($document->createElement('PageObject'));
        ['text' => $text, 'paragraph' => $paragraph, 'section' => $section, 'list' => $list, 'table' => $table, 'tabs' => $tabs,
            'picture' => $picture, 'grid' => $grid] = self::builders($document, 'pattern_general_');

        // The page from top to bottom: title, introduction with goals, background, steps, comparison, overview,
        // examples, questions, task, further knowledge and the closing.
        $elements = [
            $paragraph('title', 'Headline1'),
            $paragraph('intro'),
            $section('Information', $paragraph('goals_heading', 'Headline3'), $list('Unordered', 'goal_1', 'goal_2', 'goal_3')),
            $paragraph('why_heading', 'Headline2'),
            // Pictures with text flowing around them stand before enough text to cover picture and caption;
            // ILIAS makes a caption as wide as its picture, so they are at least 200 pixels wide.
            $picture('lock', 'LeftFloat', 200, 200),
            $paragraph('why'),
            $section('Background', $paragraph('background')),
            $picture('length', 'Center', 480, 223),
            $section('Mnemonic', $paragraph('key_point')),
            $paragraph('steps_heading', 'Headline2'),
            $picture('method', 'RightFloat', 240, 150),
            $paragraph('steps_intro'),
            $list('Ordered', 'step_1', 'step_2', 'step_3'),
            $section('Example', $paragraph('example')),
            $section('Attention', $paragraph('warning')),
            $paragraph('compare_heading', 'Headline2'),
            $grid(
                [$section('Confirmation', $paragraph('good_heading', 'Headline3'), $list('Unordered', 'good_1', 'good_2'))],
                [$section('Attention', $paragraph('bad_heading', 'Headline3'), $list('Unordered', 'bad_1', 'bad_2'))]
            ),
            $paragraph('overview_heading', 'Headline2'),
            $table([
                ['table_feature', 'table_good', 'table_bad'],
                ['table_length', 'table_length_good', 'table_length_bad'],
                ['table_chars', 'table_chars_good', 'table_chars_bad'],
                ['table_reuse', 'table_reuse_good', 'table_reuse_bad'],
            ]),
            $paragraph('examples_heading', 'Headline2'),
            $tabs('Carousel', '', array_map(
                static fn(int $number): array => [$text('carousel_caption', (string) $number), [$paragraph('carousel_' . $number)]],
                [1, 2, 3]
            )),
            $paragraph('faq_heading', 'Headline2'),
            $tabs('VerticalAccordion', 'AllClosed', array_map(
                static fn(int $number): array => [$text('faq_' . $number . '_question'), [$paragraph('faq_' . $number . '_answer')]],
                [1, 2, 3]
            )),
            $section('Interaction', $paragraph('task')),
            $section('Excursus', $paragraph('excursus_heading', 'Headline3'), $paragraph('excursus')),
            $section('AdvancedKnowledge', $paragraph('advanced_heading', 'Headline3'),
                $paragraph('advanced'), $paragraph('advanced_2')),
            $picture('phone', 'Center', 120, 206),
            $section('Remark', $paragraph('remark')),
            $section('Citation', $paragraph('citation'), $paragraph('citation_source')),
            $section('Literature', $paragraph('literature_heading', 'Headline3'), $list('Unordered', 'literature_1', 'literature_2')),
            $section('Additional', $paragraph('more')),
            $section('StandardCenter', $paragraph('closing')),
        ];
        foreach ($elements as $element) {
            $root->appendChild($element);
        }
        return (string) $document->saveXML($root);
    }

    /**
     * The media object of a picture of the general basic pattern: assets/pattern/<name>.png, drawn from the SVG file
     * of the same name (a PNG, because ILIAS shows it as an image with its text for screen readers). It is created
     * once and used again for every new basic pattern, as long as it exists.
     */
    private static function picture(string $name): int
    {
        $settings = ilLearningPageAssistantPlugin::settings();
        $id = (int) $settings->get('pattern_image_' . $name, '0');
        if ($id > 0 && ilObject::_lookupType($id) === 'mob') {
            return $id;
        }
        $file = tempnam(sys_get_temp_dir(), 'xlpa-pattern-');
        if ($file === false || !copy(dirname(__DIR__) . '/assets/pattern/' . $name . '.png', $file)) {
            throw new RuntimeException('The picture of the pattern page is missing: ' . $name);
        }
        try {
            $object = new ilObjMediaObject();
            $object->setTitle($name . '.png');
            $object->create();
            $object->createDirectory();
            $object->addMediaItemFromLocalFile('Standard', $file, $name . '.png');
            $object->update();
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $settings->set('pattern_image_' . $name, (string) $object->getId());
        return $object->getId();
    }

    /**
     * Usage type of the media objects on pattern pages, so that ILIAS keeps them when the editing module goes. It
     * must not end in ":pg" (ILIAS ignores such a usage when no ILIAS page of that id exists) and has at most 10
     * characters (column mob_usage.usage_type).
     */
    private const MOB_USAGE = 'xlpa:pat';

    /** Registers the media objects of a stored pattern page as used by it (and only those). */
    private static function saveMediaUsage(int $rowId, string $xml): void
    {
        ilObjMediaObject::_deleteAllUsages(self::MOB_USAGE, $rowId);
        preg_match_all('/OriginId="il__mob_(\d+)"/', $xml, $matches);
        foreach (array_unique(array_map('intval', $matches[1])) as $mobId) {
            if (ilObject::_lookupType($mobId) === 'mob') {
                ilObjMediaObject::_saveUsage($mobId, self::MOB_USAGE, $rowId);
            }
        }
    }

    /** The row id of a stored pattern page, or 0. */
    private static function rowId(string $kind): int
    {
        global $DIC;
        $db = $DIC->database();
        return (int) ($db->fetchAssoc($db->queryF('SELECT id FROM ' . self::TABLE . ' WHERE kind = %s', ['text'], [$kind]))['id'] ?? 0);
    }

    /** A pattern page as page XML, kept by the plugin itself. */
    public static function xml(string $kind = self::WORKSHEET): string
    {
        $xml = self::bare(self::load(self::kind($kind)));
        // Only a complete page counts; anything else is treated as no pattern page.
        $document = new DOMDocument('1.0', 'UTF-8');
        return $xml !== '' && @$document->loadXML($xml, LIBXML_NONET) ? $xml : '';
    }

    /** Page XML as ILIAS stores it may carry a declaration and a doctype; kept and used is the bare PageObject. */
    private static function bare(string $xml): string
    {
        if (trim($xml) === '' || !str_contains($xml, '<!DOCTYPE') && !str_starts_with(ltrim($xml), '<?xml')) {
            return $xml;
        }
        $xml = preg_replace(['/^\s*<\?xml[^>]*\?>/u', '/<!DOCTYPE[^>]*>/u'], '', $xml) ?? $xml;
        $document = new DOMDocument('1.0', 'UTF-8');
        return $document->loadXML(trim($xml), LIBXML_NONET) && $document->documentElement !== null
            ? (string) $document->saveXML($document->documentElement) : trim($xml);
    }

    public static function exists(string $kind = self::WORKSHEET): bool
    {
        return trim(self::xml($kind)) !== '';
    }

    /** Whether the pattern pages go along to the AI (one switch for both). */
    public static function enabled(): bool
    {
        return ilLearningPageAssistantPlugin::settings()->get('pattern_enabled', '1') === '1';
    }

    /** The choice of the administration in which the AI picks the fitting pattern page by the descriptions. */
    public const AUTO = 'auto';

    /**
     * The pattern page the administration chose for import and optimisation: the key of an existing pattern page,
     * or AUTO when the AI picks by the descriptions (also when the chosen page no longer exists).
     */
    public static function active(): string
    {
        $key = (string) ilLearningPageAssistantPlugin::settings()->get('pattern_active', self::AUTO);
        return $key !== self::AUTO && self::get($key) !== null ? $key : self::AUTO;
    }

    /** Stores the choice of the administration; anything but an existing pattern page means AUTO. */
    public static function setActive(string $key): void
    {
        ilLearningPageAssistantPlugin::settings()->set('pattern_active', self::get($key) !== null ? $key : self::AUTO);
    }

    /**
     * The titles of the pattern pages that go to the AI as chosen now: the chosen one, all of them when the AI
     * picks, none when the pattern pages are switched off.
     *
     * @return list<string>
     */
    public static function activeTitles(): array
    {
        if (!self::enabled()) {
            return [];
        }
        $active = self::active();
        return array_values(array_map(static fn(array $pattern): string => $pattern['title'],
            array_filter(self::all(), static fn(array $pattern): bool => $active === self::AUTO || $pattern['key'] === $active)));
    }

    private const TABLE = 'xlpa_pattern';

    /** The plugin's own table for the page XML (a setting is too short for a page); created here if missing. */
    private static function available(): bool
    {
        global $DIC;
        $db = $DIC->database();
        if ($db->tableExists(self::TABLE)) {
            return true;
        }
        try {
            $db->createTable(self::TABLE, [
                'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
                'body' => ['type' => 'clob', 'notnull' => false],
                'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'kind' => ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => self::WORKSHEET],
                'title' => ['type' => 'text', 'length' => 120, 'notnull' => false],
                'description' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
            ]);
            $db->addPrimaryKey(self::TABLE, ['id']);
            $db->createSequence(self::TABLE);
            // The first version kept the page in the table of the learned examples, which is gone.
            if ($db->tableExists('xlpa_corrections')) {
                $result = $db->queryF('SELECT body FROM xlpa_corrections WHERE kind = %s ORDER BY id DESC', ['text'], ['pattern']);
                $row = $db->fetchAssoc($result);
                if ($row && trim((string) $row['body']) !== '') {
                    $db->insert(self::TABLE, ['id' => ['integer', $db->nextId(self::TABLE)], 'body' => ['clob', (string) $row['body']],
                        'created' => ['integer', time()]]);
                }
            }
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant pattern table: ' . $error->getMessage());
        }
        return $db->tableExists(self::TABLE);
    }

    /** Adds the column of the kind to a table of earlier versions; the page stored there is the worksheet pattern. */
    public static function addKindColumn(ilDBInterface $db): void
    {
        if ($db->tableExists(self::TABLE) && !$db->tableColumnExists(self::TABLE, 'kind')) {
            $db->addTableColumn(self::TABLE, 'kind', ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => self::WORKSHEET]);
        }
    }

    /** Adds title and description to a table of earlier versions; empty values stand for the defaults. */
    public static function addMetaColumns(ilDBInterface $db): void
    {
        if (!$db->tableExists(self::TABLE)) {
            return;
        }
        if (!$db->tableColumnExists(self::TABLE, 'title')) {
            $db->addTableColumn(self::TABLE, 'title', ['type' => 'text', 'length' => 120, 'notnull' => false]);
        }
        if (!$db->tableColumnExists(self::TABLE, 'description')) {
            $db->addTableColumn(self::TABLE, 'description', ['type' => 'text', 'length' => 1000, 'notnull' => false]);
        }
    }

    private static function load(string $kind): string
    {
        global $DIC;
        try {
            if (!self::available()) {
                return '';
            }
            $db = $DIC->database();
            $db->setLimit(1, 0);
            $result = $db->queryF('SELECT body FROM ' . self::TABLE . ' WHERE kind = %s ORDER BY id DESC', ['text'], [$kind]);
            return (string) ($db->fetchAssoc($result)['body'] ?? '');
        } catch (Throwable) {
            return '';
        }
    }

    private static function store(string $kind, string $xml): void
    {
        global $DIC;
        if (!self::available()) {
            throw new RuntimeException('The database table of the plugin is missing: ' . self::TABLE);
        }
        $db = $DIC->database();
        // A stored page keeps its row, with its title and description; a new one gets a row of its own.
        $rowId = self::rowId($kind);
        if ($rowId > 0) {
            $db->update(self::TABLE, ['body' => ['clob', $xml]], ['kind' => ['text', $kind]]);
        } else {
            $rowId = $db->nextId(self::TABLE);
            $db->insert(self::TABLE, ['id' => ['integer', $rowId], 'body' => ['clob', $xml],
                'created' => ['integer', time()], 'kind' => ['text', $kind]]);
        }
        // Pictures on the page stay when the temporary learning module is deleted.
        self::saveMediaUsage($rowId, $xml);
    }

    /** The temporary learning module for editing: [ref id, page id], or null when none is open. */
    public static function editing(): ?array
    {
        global $DIC;
        $settings = ilLearningPageAssistantPlugin::settings();
        $refId = (int) $settings->get('pattern_temp_ref', '0');
        $pageId = (int) $settings->get('pattern_temp_page', '0');
        try {
            if ($refId > 0 && $pageId > 0 && $DIC->repositoryTree()->isInTree($refId) && ilPageObject::_exists('lm', $pageId)) {
                return [$refId, $pageId];
            }
        } catch (Throwable) {
        }
        return null;
    }

    /** The kind of the pattern page that is open for editing (one at a time). */
    public static function editingKind(): string
    {
        return self::kind(ilLearningPageAssistantPlugin::settings()->get('pattern_temp_kind', self::WORKSHEET));
    }

    public static function editorUrl(): string
    {
        $editing = self::editing();
        return $editing === null ? '' : rtrim(ILIAS_HTTP_PATH, '/') . '/ilias.php?' . http_build_query([
            'baseClass' => 'ilLMEditorGUI', 'ref_id' => $editing[0], 'obj_id' => $editing[1], 'to_page' => 1,
        ]);
    }

    /**
     * Opens the pattern page for editing: a temporary, offline learning module in the repository root with one page
     * holding the pattern of the kind (or its basic pattern). Returns the editor address. While one pattern page is
     * open, that one is continued, whatever kind is asked for.
     */
    public static function startEditing(string $kind, bool $basic = false): string
    {
        if (self::editing() !== null) {
            return self::editorUrl();
        }
        $kind = self::kind($kind);
        $module = new ilObjLearningModule();
        $module->setTitle(ilLearningPageAssistantPlugin::content('pattern_editor_module_title'));
        $module->setDescription(ilLearningPageAssistantPlugin::content('pattern_editor_module_description'));
        $module->create();
        $module->createReference();
        $module->putInTree(ROOT_FOLDER_ID);
        $module->setPermissions(ROOT_FOLDER_ID);
        if (method_exists($module, 'setOfflineStatus')) {
            $module->setOfflineStatus(true);
        }
        $module->update();
        $module->createLMTree();
        $chapter = new ilStructureObject($module);
        $chapter->setTitle(ilLearningPageAssistantPlugin::content('pattern_page_title'));
        $chapter->setLMId($module->getId());
        $chapter->create();
        ilLMObject::putInTree($chapter, $module->getLMTree()->getRootId(), ilTree::POS_LAST_NODE);
        $page = new ilLMPageObject($module);
        $page->setTitle(ilLearningPageAssistantPlugin::content('pattern_page_title'));
        $page->setLMId($module->getId());
        $page->create();
        ilLMObject::putInTree($page, $chapter->getId(), ilTree::POS_LAST_NODE);
        $settings = ilLearningPageAssistantPlugin::settings();
        $settings->set('pattern_temp_ref', (string) $module->getRefId());
        $settings->set('pattern_temp_page', (string) $page->getId());
        $settings->set('pattern_temp_kind', $kind);
        if ($basic || !self::exists($kind)) {
            self::fill($page, $kind);
        } else {
            $content = new ilLMPage($page->getId());
            $content->setXMLContent(self::xml($kind));
            if ($content->update() !== true) {
                self::fill($page, $kind);
            }
        }
        return self::editorUrl();
    }

    /** Takes over the edited page as the new pattern and removes the temporary learning module. */
    public static function commitEditing(): bool
    {
        $editing = self::editing();
        if ($editing === null) {
            return false;
        }
        $xml = self::bare((new ilLMPage($editing[1]))->getXMLContent());
        if (trim($xml) === '') {
            return false;
        }
        self::store(self::editingKind(), $xml);
        self::discardEditing();
        return true;
    }

    /** Removes the temporary learning module; the stored pattern stays as it was. */
    public static function discardEditing(): void
    {
        global $DIC;
        $settings = ilLearningPageAssistantPlugin::settings();
        $refId = (int) $settings->get('pattern_temp_ref', '0');
        $settings->set('pattern_temp_ref', '0');
        $settings->set('pattern_temp_page', '0');
        if ($refId <= 0) {
            return;
        }
        try {
            $tree = $DIC->repositoryTree();
            $object = ilObjectFactory::getInstanceByRefId($refId, false);
            if ($tree->isInTree($refId)) {
                $tree->deleteTree($tree->getNodeData($refId));
            }
            if ($object instanceof ilObject) {
                $object->delete();
            }
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant pattern discard: ' . $error->getMessage());
        }
    }

    /** Creates the basic pattern without leaving anything behind. */
    public static function createBasic(string $kind): void
    {
        self::discardEditing();
        self::startEditing($kind, true);
        self::commitEditing();
    }

    private static function fill(ilLMPageObject $page, string $kind): void
    {
        // The basic patterns are written as page XML; ILIAS checks it against its page format when it saves the page.
        $content = new ilLMPage($page->getId());
        $content->setXMLContent($kind === self::WORKSHEET ? self::worksheetXml() : self::generalXml());
        $result = $content->update();
        if ($result !== true) {
            throw new RuntimeException('The basic pattern was not accepted: ' . json_encode($result, JSON_UNESCAPED_UNICODE));
        }
    }

    /** A pattern page as one line per element, complete enough to see every block and its text. */
    public static function outline(string $kind = self::WORKSHEET): array
    {
        return self::exists($kind) ? self::outlineOf(self::xml($kind)) : [];
    }

    /**
     * Whether a pattern page sets work orders in task boxes (a block of style Interaction, the ILIAS style for a work
     * order). The import takes this over for the tasks it finds, so that the pattern decides and not the original.
     * Without a decided pattern page (AUTO) it counts when every pattern page does so.
     */
    public static function boxesTasks(string $key): bool
    {
        $keys = $key === self::AUTO ? array_column(self::all(), 'key') : [$key];
        if (!self::enabled() || $keys === []) {
            return false;
        }
        foreach ($keys as $kind) {
            $document = new DOMDocument('1.0', 'UTF-8');
            $xml = self::xml($kind);
            if ($xml === '' || !@$document->loadXML($xml, LIBXML_NONET)) {
                return false;
            }
            $found = false;
            foreach ($document->getElementsByTagName('Section') as $section) {
                $found = $found || $section->getAttribute('Characteristic') === 'Interaction';
            }
            if (!$found) {
                return false;
            }
        }
        return true;
    }

    /** One line per element of a page: its kind, its style and its text. */
    private static function outlineOf(string $xml): array
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        if ($xml === '' || !$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->documentElement === null) {
            return [];
        }
        // A picture: where it stands (text flowing around it or not) and its caption.
        $image = static function (DOMElement $object): string {
            $align = $object->getElementsByTagName('Layout')->item(0)?->getAttribute('HorizontalAlign') ?? '';
            $label = ilLearningPageAssistantPlugin::text(match ($align) {
                'LeftFloat' => 'outline_image_left_float',
                'RightFloat' => 'outline_image_right_float',
                default => 'outline_image',
            });
            $caption = trim($object->getElementsByTagName('Caption')->item(0)?->textContent ?? '');
            return $caption === '' ? $label : $label . ' ' . ilLearningPageAssistantPlugin::content('outline_image_caption', $caption);
        };
        // Text of an element; paragraphs, list items and line breaks are kept apart (by default each on an indented line
        // of its own, so that the AI does not take a separator for text), captions of tabs and texts for screen readers
        // left out, pictures named with their place and caption.
        $plain = static function (DOMNode $node, string $separator = "\n    ") use ($image): string {
            $copy = $node->cloneNode(true);
            if ($copy instanceof DOMElement) {
                foreach (iterator_to_array($copy->getElementsByTagName('MediaObject')) as $object) {
                    $object->parentNode->replaceChild($object->ownerDocument->createTextNode($image($object) . "\u{241E}"), $object);
                }
                foreach (iterator_to_array($copy->getElementsByTagName('TabCaption')) as $caption) {
                    $caption->parentNode->removeChild($caption);
                }
                // A footnote stays recognisable as one, a superscript as a power (10^23).
                foreach (iterator_to_array($copy->getElementsByTagName('Footnote')) as $footnote) {
                    $footnote->parentNode->replaceChild($footnote->ownerDocument->createTextNode(
                        ' ' . ilLearningPageAssistantPlugin::content('outline_footnote', trim($footnote->textContent))), $footnote);
                }
                foreach (iterator_to_array($copy->getElementsByTagName('Sup')) as $sup) {
                    $sup->parentNode->replaceChild($sup->ownerDocument->createTextNode('^' . $sup->textContent), $sup);
                }
                foreach (['Paragraph', 'SimpleListItem', 'ListItem', 'br'] as $tag) {
                    foreach (iterator_to_array($copy->getElementsByTagName($tag)) as $part) {
                        $part->appendChild($part->ownerDocument->createTextNode("\u{241E}"));
                    }
                }
            }
            $text = trim(preg_replace('/\s+/u', ' ', $copy->textContent) ?? '');
            $text = trim(preg_replace("~^(?:\\s*\u{241E})+|(?:\u{241E}\\s*)+$~u", '', $text) ?? $text);
            return preg_replace("~\\s*(?:\u{241E}\\s*)+~u", $separator, $text) ?? $text;
        };
        // The outline labels such as "[Liste]" are language variables (outline_*).
        $label = static fn(string $key, string ...$values): string => ilLearningPageAssistantPlugin::text($key, ...$values);
        $lines = [];
        foreach ($document->documentElement->childNodes as $content) {
            $element = $content instanceof DOMElement ? $content->firstElementChild : null;
            if (!$element instanceof DOMElement) {
                continue;
            }
            $style = $element->getAttribute('Characteristic');
            $line = match ($element->tagName) {
                'Paragraph' => ($element->getElementsByTagName('SimpleBulletList')->length || $element->getElementsByTagName('SimpleNumberedList')->length
                    ? $label('outline_list') . ' ' : (in_array($style, ['', 'Standard'], true) ? '' : '[' . $style . '] ')) . $plain($element),
                'Section' => $label('outline_box', $style ?: 'Block') . ' ' . $plain($element),
                'List' => $label($element->getAttribute('Type') === 'Ordered' ? 'outline_numbered_list' : 'outline_list') . ' ' . $plain($element),
                // Columns: the cells side by side, separated by " || ", each with its boxes and texts.
                'Grid' => $label('outline_grid') . ' ' . implode(' || ', array_map(
                    static fn(DOMElement $cell): string => implode(' ', array_map(
                        static fn(DOMElement $part): string => ($part->tagName === 'Section'
                            ? $label('outline_box', $part->getAttribute('Characteristic') ?: 'Block') . ' ' : '') . $plain($part, ' / '),
                        array_values(array_filter(array_map(static fn(DOMNode $node): ?DOMElement => $node instanceof DOMElement ? $node->firstElementChild : null,
                            iterator_to_array($cell->childNodes))))
                    )),
                    iterator_to_array($element->getElementsByTagName('GridCell')))),
                'Table' => $label('outline_table') . ' ' . implode(' / ', array_map(
                    static fn(DOMElement $row): string => implode(' | ', array_map(static fn(DOMElement $cell): string => $plain($cell, ' / '),
                        iterator_to_array($row->getElementsByTagName('TableData')))),
                    iterator_to_array($element->getElementsByTagName('TableRow')))),
                'Tabs' => $label($element->getAttribute('Type') === 'Carousel' ? 'outline_carousel' : 'outline_tabs', implode(', ', array_map(static fn(DOMElement $caption): string => trim($caption->textContent),
                    iterator_to_array($element->getElementsByTagName('TabCaption'))))) . ' ' . $plain($element),
                'MediaObject' => $image($element),
                'Question' => $label('outline_question'),
                default => '[' . $element->tagName . '] ' . $plain($element),
            };
            $lines[] = trim($line);
        }
        return $lines;
    }

    /** The pattern page as learners see it, rendered by ILIAS from the stored XML with a content style (0: the default). */
    public static function render(string $kind = self::WORKSHEET, int $styleId = 0): string
    {
        $page = new class (0) extends ilLMPage {
            public function getRenderedTime(): string
            {
                return '';
            }

            public function writeRenderedContent(string $a_content, string $a_md5): void
            {
            }
        };
        $page->setXMLContent(self::xml($kind));
        $gui = new class (0) extends ilLMPageGUI {
            protected function addResourcesToTemplate(ilGlobalTemplateInterface $tpl): void
            {
                // The admin preview is rendered outside a registered learning-module page route.
            }
        };
        $gui->setPageObject($page);
        $gui->setOutputMode(ilPageObjectGUI::PRESENTATION);
        $gui->setTemplateOutput(false);
        $gui->setPresentationTitle('');
        $gui->setProfileBackUrl('#');
        $gui->setFileDownloadLink('#');
        $gui->setFullscreenLink('#');
        $gui->setSourcecodeDownloadScript('#');
        $gui->setStyleId($styleId);
        return $gui->showPage();
    }

    /**
     * The pattern pages for the AI, each as its outline under its label: the chosen pattern page, or, when the AI
     * picks, every existing one. How the AI uses them is said by the prompts of the chain (sample_page_application_prompt,
     * and sample_page_choice_prompt when there are several); see ilLearningPageAssistantChains.
     *
     * @return list<string>
     */
    public static function outlines(int $pageId = 0, string $planKey = ''): array
    {
        if (!self::enabled()) {
            return [];
        }
        $outlines = [];
        // Only the pattern page that applies to this page goes along (see forPage()); only without one all of them,
        // so that the AI picks.
        $choice = self::forPage($pageId, $planKey);
        $active = $choice['key'];
        if ($active !== self::AUTO) {
            ilLearningPageAssistantLog::info('Pattern page (' . $choice['source'] . '): ' . (self::get($active)['title'] ?? $active));
        }
        foreach (self::all() as $pattern) {
            if ($active !== self::AUTO && $pattern['key'] !== $active) {
                continue;
            }
            $lines = self::outline($pattern['key']);
            if ($lines) {
                // The label names the pattern page and the pages it is meant for (language variable ai_label_sample_page).
                $outlines[] = ilLearningPageAssistantPlugin::content('ai_label_sample_page', $pattern['title'], $pattern['description'])
                    . "\n" . implode("\n", $lines);
            }
        }
        return $outlines;
    }

    /**
     * The pattern page that applies to a page, and where that choice comes from, so that the chat can name it:
     * - "page": the teacher chose a pattern page for this page in the chat (ilLearningPageAssistantPageLevel);
     * - "setting": the administration set one pattern page for all pages (tab "Musterseiten");
     * - "plan": with "automatic", the pattern page of the page plan the page was imported with (tab "Seitenpläne");
     * - "choice": no page plan is known, so all pattern pages go to the AI and it picks one (key AUTO).
     *
     * @return array{key: string, source: string, plan: string}
     */
    public static function forPage(int $pageId, string $planKey = ''): array
    {
        $plan = $planKey !== '' ? $planKey : ($pageId > 0 ? ilLearningPageAssistantPageLevel::pagePlan($pageId) : '');
        $own = $pageId > 0 ? ilLearningPageAssistantPageLevel::pagePattern($pageId) : '';
        if ($own !== '' && self::get($own) !== null) {
            return ['key' => $own, 'source' => 'page', 'plan' => $plan];
        }
        $active = self::active();
        if ($active !== self::AUTO) {
            return ['key' => $active, 'source' => 'setting', 'plan' => $plan];
        }
        $matching = self::forPagePlan($plan);
        return $matching !== null
            ? ['key' => $matching, 'source' => 'plan', 'plan' => $plan]
            : ['key' => self::AUTO, 'source' => 'choice', 'plan' => $plan];
    }

    /**
     * The package of the button "Optimieren" (ilLearningPageAssistantChecks::PACKAGES) that fits a pattern page: the
     * general pattern page (guides, information texts, overviews) takes the package "guide", every other pattern page
     * is a kind of worksheet and takes "worksheet". So the pattern page shown in the chat decides, and the chat does
     * not ask for the kind of page.
     */
    public static function package(string $key): string
    {
        return $key === self::GENERAL ? 'guide' : 'worksheet';
    }

    /**
     * The pattern page that belongs to a page plan, or null without a page plan: the one chosen for the page plan in
     * the tab "Seitenpläne", else the worksheet (most kinds of sheets are worksheets).
     */
    public static function forPagePlan(string $planKey): ?string
    {
        if ($planKey === '') {
            return null;
        }
        $plan = ilLearningPageAssistantPagePlans::get($planKey);
        if ($plan === null) {
            return null;
        }
        if ($plan['pattern'] !== '' && self::get($plan['pattern']) !== null) {
            return $plan['pattern'];
        }
        if (self::get(self::WORKSHEET) !== null) {
            return self::WORKSHEET;
        }
        return null;
    }
}
