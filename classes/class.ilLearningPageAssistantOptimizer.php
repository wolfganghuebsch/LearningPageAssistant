<?php

declare(strict_types=1);

/**
 * Optimizing a saved page: the AI returns the whole page as an ordered list of blocks. Text may be rewritten and
 * regrouped; tables, media, accordions and anything else the plugin cannot rewrite safely are only referenced
 * by their id and copied unchanged. The plugin checks the result, repairs gaps and describes the real changes.
 */
final class ilLearningPageAssistantOptimizer
{
    private const MAX_BLOCKS = 200;

    /** Top-level elements of a page in reading order, keyed by id (p:0, p:1, …). */
    public static function elements(DOMDocument $document): array
    {
        $elements = [];
        $number = 0;
        foreach ($document->documentElement->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $id = 'p:' . $number++;
            $entry = ['id' => $id, 'node' => $node, 'kind' => 'other', 'text' => '', 'heading' => 0, 'style' => ''];
            $child = $node->tagName === 'PageContent' ? $node->firstElementChild : null;
            // A question of an unsaved draft is kept as a whole; as text it would lose the question it carries.
            if ($node->tagName === 'PageContent' && $node->firstChild instanceof DOMComment
                && str_starts_with($node->firstChild->data, self::QUESTION_MARK)) {
                $entry['kind'] = 'question';
                $entry['text'] = self::plain($node->textContent);
                $elements[$id] = $entry;
                continue;
            }
            if ($child?->tagName === 'Paragraph') {
                $text = self::paragraphText($child);
                $style = $child->getAttribute('Characteristic');
                if ($text !== null && trim($text) !== '') {
                    $entry['kind'] = 'text';
                    $entry['text'] = $text;
                    $entry['heading'] = preg_match('/^Headline([1-3])$/', $style, $match) ? (int) $match[1] : 0;
                }
            } elseif ($child?->tagName === 'Section') {
                $lines = [];
                $simple = true;
                foreach ($child->childNodes as $part) {
                    if (!$part instanceof DOMElement) {
                        continue;
                    }
                    $paragraph = $part->tagName === 'PageContent' ? $part->firstElementChild : null;
                    $text = $paragraph?->tagName === 'Paragraph' ? self::paragraphText($paragraph) : null;
                    if ($text === null) {
                        $simple = false;
                        break;
                    }
                    if (trim($text) !== '') {
                        $lines[] = $text;
                    }
                }
                if ($simple && $lines) {
                    $entry['kind'] = 'text';
                    $entry['text'] = implode("\n", $lines);
                    $entry['style'] = $child->getAttribute('Characteristic');
                } else {
                    // A task box with a table or picture is one task (T6): the AI can keep or move it, but not take it apart.
                    // Its text shows paragraphs as lines and table rows with their cells, not run together.
                    $parts = [];
                    foreach ((new DOMXPath($child->ownerDocument))->query('.//Paragraph[not(ancestor::TableData)] | .//TableRow', $child) as $part) {
                        $parts[] = $part->tagName === 'TableRow'
                            ? implode(' | ', array_map(static fn(DOMNode $cell): string => self::plain($cell->textContent),
                                iterator_to_array($part->getElementsByTagName('TableData'))))
                            : self::plain($part->textContent);
                    }
                    $entry['text'] = implode("\n", array_filter($parts, static fn(string $part): bool => trim($part, " |") !== ''));
                    $entry['style'] = $child->getAttribute('Characteristic');
                }
            } elseif ($child?->tagName === 'Table') {
                $entry['kind'] = 'table';
                $rows = [];
                foreach ($child->getElementsByTagName('TableRow') as $row) {
                    $cells = [];
                    foreach ($row->getElementsByTagName('TableData') as $cell) {
                        $cells[] = self::plain($cell->textContent);
                    }
                    $rows[] = implode(' | ', $cells);
                }
                $entry['text'] = implode("\n", $rows);
            } elseif ($child?->tagName === 'Question') {
                // A saved ILIAS question: its text lets the AI see what the learners are asked here.
                $entry['kind'] = 'question';
                $entry['text'] = self::questionText((int) preg_replace('/^il__qst_/', '', $child->getAttribute('QRef')));
            } elseif ($child?->tagName === 'MediaObject') {
                $entry['kind'] = 'media';
            } elseif ($child?->tagName === 'Tabs') {
                $entry['kind'] = 'accordion';
                $parts = [];
                foreach ($child->getElementsByTagName('Tab') as $tab) {
                    $caption = $tab->getElementsByTagName('TabCaption')->item(0)?->textContent ?? '';
                    $parts[] = '[' . self::plain($caption) . '] ' . self::plain(str_replace($caption, '', $tab->textContent));
                }
                $entry['text'] = implode("\n", $parts);
            } elseif ($child !== null) {
                $entry['text'] = self::plain($child->textContent);
            }
            $elements[$id] = $entry;
        }
        // Lines at the top of a worksheet and headings are suspected of being print labels or file names.
        $top = true;
        foreach ($elements as &$element) {
            $words = preg_match_all('/\S+/u', $element['text']);
            if ($element['kind'] === 'text' && !$element['heading'] && $words >= 6) {
                $top = false;
            }
            $element['suspect'] = $element['kind'] === 'text' && ((($top || $element['heading'] > 0)
                && self::printLabel($element['text'], $top)) || self::footerLine($element['text']));
        }
        unset($element);
        return $elements;
    }

    /**
     * Whether a short line looks like a print label or a file name rather than a topic: section or sheet numbers
     * such as "1.2 / Blatt 2", file names with underscores or extensions, or (at the top of a page) lines that are
     * mostly numbers. Applies to any document, independent of particular words.
     */
    public static function printLabel(string $text, bool $top = true): bool
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '' || mb_strlen($text) > 80) {
            return false;
        }
        $tokens = preg_split('/[\s\/|,;]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($tokens) > 8) {
            return false;
        }
        if (preg_match('/\.(?:docx?|pdf|odt|pptx?|xlsx?)$/iu', $text) || str_contains($text, '_')
            || preg_match('/(?<![\p{L}\d])\d+(?:\.\d+)+(?![\d])/u', $text) || preg_match('/^\d+\s*[-–—\/]\s*/u', $text)) {
            return true;
        }
        $numeric = count(array_filter($tokens, static fn(string $token): bool => preg_match('/\d/u', $token) === 1));
        return $top && $tokens && $numeric / count($tokens) > 0.5;
    }

    /**
     * Running heads and footers of a printed sheet: a bare page number, or a line that is mostly a publisher's contact
     * data (web address, e-mail, phone, fax). A source reference with a title and authors is not one.
     */
    public static function footerLine(string $text): bool
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '' || mb_strlen($text) > 200) {
            return false;
        }
        // A bare page number such as "Seite 2 von 3" (vocab_page_labels, vocab_page_of_words).
        if (preg_match('/^(?:' . ilLearningPageAssistantVocabulary::pattern('page_labels') . '\h*)?\d{1,3}(?:\h*(?:\/|'
            . ilLearningPageAssistantVocabulary::pattern('page_of_words') . ')\h*\d{1,3})?$/iu', $text)) {
            return true;
        }
        // A worksheet's head line, which a scan repeats on every page: parts set apart by dashes or bars and an empty field at the end ("Fach – Thema – Datum:").
        if (preg_match('/[:：]\h*_*\h*$/u', $text) && (preg_match_all('/\h[–—|]\h/u', $text) >= 2 || str_contains($text, ' | '))
            && preg_match_all('/\S+/u', $text) <= 12) {
            return true;
        }
        // ... or the cells of such a head line run together: only names in capitals (subject, topic) and an empty
        // field at the end ("Fach Thema Unterthema Datum:"), no sentence.
        if (preg_match('/^(.+?)\h+\p{Lu}\p{Ll}{2,10}\h*:\h*_*\h*$/u', $text, $head)) {
            $words = preg_split('/\h+/u', trim($head[1])) ?: [];
            // Small words that may join names in such a head line (vocab_title_small_words), and joining signs.
            $joiners = [...ilLearningPageAssistantVocabulary::terms('title_small_words'), '&', '–', '-', '|'];
            $names = array_filter($words, static fn(string $word): bool
                => preg_match('/^\p{Lu}/u', $word) === 1 || in_array($word, $joiners, true));
            if (count($words) >= 3 && count($words) <= 10 && count($names) === count($words)) {
                return true;
            }
        }

        // Contact data: web or e-mail addresses and phone or fax labels (vocab_phone_labels).
        $phone = str_replace('~', '\~', ilLearningPageAssistantVocabulary::pattern('phone_labels'));
        if (!preg_match('~(?:https?://|www\.)\S+|\S+@\S+\.\w+|\b' . $phone . '\b~iu', $text)) {
            return false;
        }
        $rest = preg_replace(['~(?:https?://|www\.)\S+~iu', '~\S+@\S+~u', '~\b' . $phone . '\b\.?:?~iu', '~[\d\s/+().:-]{4,}~u', '~[/|•·]+~u'], ' ', $text) ?? $text;
        return preg_match_all('/\p{L}{2,}/u', $rest) <= 4;
    }

    private static function questionText(int $id): string
    {
        global $DIC;
        try {
            $db = $DIC->database();
            $row = $db->fetchAssoc($db->queryF('SELECT q.question_text, t.type_tag FROM qpl_questions q '
                . 'LEFT JOIN qpl_qst_type t ON t.question_type_id = q.question_type_fi WHERE q.question_id = %s', ['integer'], [$id]));
        } catch (Throwable) {
            return ilLearningPageAssistantPlugin::text('ai_label_ilias_question');
        }
        // The kind of question in words, so that the AI can describe the page (language variables question_type_…).
        $types = [
            'assSingleChoice' => 'question_type_single_choice', 'assMultipleChoice' => 'question_type_multiple_choice',
            'assClozeTest' => 'question_type_cloze', 'assMatchingQuestion' => 'question_type_matching',
            'assOrderingQuestion' => 'question_type_ordering', 'assImagemapQuestion' => 'question_type_imagemap',
        ];
        $type = ilLearningPageAssistantPlugin::text($types[$row['type_tag'] ?? ''] ?? 'question_type_other');
        $text = is_array($row) ? trim(html_entity_decode(strip_tags((string) $row['question_text']))) : '';
        return ilLearningPageAssistantPlugin::text('ai_label_ilias_question_typed', $type, mb_strimwidth($text, 0, 400, '…'));
    }

    /**
     * What an image of the page shows, in words: its caption and the alternative text of the media object. With this the
     * AI can judge whether images and graphics fit the text and the tasks, although it does not see them.
     */
    public static function mediaDescription(DOMElement $node): string
    {
        $parts = [];
        $caption = trim(preg_replace('/\s+/u', ' ', $node->getElementsByTagName('Caption')->item(0)?->textContent ?? '') ?? '');
        if ($caption !== '') {
            $parts[] = $caption;
        }
        $origin = $node->getElementsByTagName('MediaAlias')->item(0)?->getAttribute('OriginId') ?? '';
        $mobId = (int) preg_replace('/^il__mob_/', '', $origin);
        if ($mobId > 0) {
            try {
                $alt = trim((string) (new ilObjMediaObject($mobId))->getMediaItem('Standard')?->getTextRepresentation());
                if ($alt !== '' && $alt !== $caption) {
                    $parts[] = $alt;
                }
            } catch (Throwable) {
                // A media object that cannot be read is described by its caption alone.
            }
        }
        return implode(' – ', $parts);
    }

    /** The page as the AI sees it. */
    public static function describe(array $elements): array
    {
        $kinds = ['text' => 'text', 'table' => 'tabelle', 'media' => 'bild', 'accordion' => 'akkordeon', 'question' => 'ilias-frage', 'other' => 'sonstiges'];
        $result = [];
        foreach ($elements as $element) {
            $entry = ['id' => $element['id'], 'art' => $kinds[$element['kind']]];
            if ($element['heading']) {
                $entry['ueberschrift'] = $element['heading'];
            }
            if ($element['style'] !== '') {
                $entry['textblock'] = $element['style'];
            }
            if (!empty($element['suspect'])) {
                $entry['verdacht'] = ilLearningPageAssistantPlugin::text('optimization_print_label');
            }
            // A question of the current, unsaved draft: the assistant's own, which it may change or drop again.
            if ($element['kind'] === 'question' && $element['node']->firstChild instanceof DOMComment
                && str_starts_with($element['node']->firstChild->data, self::QUESTION_MARK)) {
                $entry['entwurf'] = true;
            }
            if ($element['kind'] === 'media' && $element['text'] === '') {
                $description = self::mediaDescription($element['node']);
                if ($description !== '') {
                    $entry['inhalt'] = mb_strimwidth($description, 0, 600, '…');
                }
            }
            if ($element['text'] !== '') {
                $entry[$element['kind'] === 'text' ? 'text' : 'inhalt'] = mb_strimwidth($element['text'], 0, $element['kind'] === 'text' ? 4000 : 1500, '…');
            }
            $result[] = $entry;
        }
        return $result;
    }

    /** Reads the AI proposal; invalid entries are left out. */
    public const QUESTION_MARK = 'xlpa-question:';

    /** Checks a proposed question; kinds: single, multiple, cloze, matching, ordering. Returns null if it is not usable. */
    private static function question(array $item, Closure $text): ?array
    {
        $line = static fn(mixed $value, int $limit = 300): string => preg_replace('/\s+/u', ' ', $text($value, $limit)) ?? '';
        $kind = in_array($item['kind'] ?? null, ['single', 'multiple', 'cloze', 'matching', 'ordering'], true) ? $item['kind'] : 'single';
        $question = $text($item['question'] ?? null, 1000);
        $block = ['type' => 'question', 'kind' => $kind, 'question' => $question, 'options' => [], 'cloze' => '', 'pairs' => [], 'items' => [],
            'right' => $text($item['right'] ?? null, 600), 'wrong' => $text($item['wrong'] ?? null, 600)];
        if ($question === '') {
            return null;
        }
        if ($kind === 'single' || $kind === 'multiple') {
            // Models also write options as plain strings with the solution beside them, as index, text or list.
            $options = $item['options'] ?? $item['answers'] ?? $item['choices'] ?? null;
            $solution = $item['correct'] ?? $item['answer'] ?? $item['solution'] ?? null;
            $solutions = is_array($solution) ? $solution : ($solution === null ? [] : [$solution]);
            foreach (array_slice(is_array($options) ? array_values($options) : [], 0, 8) as $index => $option) {
                $label = is_string($option) ? $line($option) : (is_array($option) ? $line($option['text'] ?? $option['answer'] ?? $option['label'] ?? null) : '');
                if ($label === '') {
                    continue;
                }
                $correct = is_array($option) && ($option['correct'] ?? false) === true;
                foreach ($solutions as $entry) {
                    $correct = $correct || (is_int($entry) && $entry === $index)
                        || (is_string($entry) && mb_strtolower(trim($entry)) === mb_strtolower($label));
                }
                $block['options'][] = ['text' => $label, 'correct' => $correct];
            }
            $right = count(array_filter(array_column($block['options'], 'correct')));
            return count($block['options']) >= 2 && $right >= 1 && $right < count($block['options']) && ($kind === 'multiple' || $right === 1) ? $block : null;
        }
        if ($kind === 'cloze') {
            // Gaps as [gap]answer|alternative[/gap]; ILIAS separates alternatives by commas, so commas inside answers go.
            $cloze = $line($item['text'] ?? $item['cloze'] ?? null, 1500);
            $cloze = preg_replace_callback('~\[gap\](.*?)\[/gap\]~iu', static function (array $match): string {
                $answers = array_values(array_filter(array_map(static fn(string $answer): string => trim(preg_replace('/\s+/u', ' ', str_replace(',', ' ', $answer)) ?? ''),
                    explode('|', $match[1])), static fn(string $answer): bool => $answer !== ''));
                return $answers ? '[gap]' . implode('|', array_slice($answers, 0, 5)) . '[/gap]' : '';
            }, $cloze) ?? '';
            $gaps = preg_match_all('~\[gap\].+?\[/gap\]~u', $cloze);
            $block['cloze'] = $cloze;
            return $gaps >= 1 && $gaps <= 8 && trim(preg_replace('~\[gap\].*?\[/gap\]~u', '', $cloze) ?? '') !== '' ? $block : null;
        }
        if ($kind === 'matching') {
            $terms = [];
            foreach (array_slice(is_array($item['pairs'] ?? null) ? $item['pairs'] : [], 0, 8) as $pair) {
                $term = is_array($pair) ? $line($pair['term'] ?? $pair[0] ?? null, 200) : '';
                $definition = is_array($pair) ? $line($pair['definition'] ?? $pair[1] ?? null, 300) : '';
                if ($term !== '' && $definition !== '' && !isset($terms[mb_strtolower($term)])) {
                    $terms[mb_strtolower($term)] = true;
                    $block['pairs'][] = ['term' => $term, 'definition' => $definition];
                }
            }
            return count($block['pairs']) >= 2 ? $block : null;
        }
        $steps = $item['items'] ?? $item['steps'] ?? $item['order'] ?? null;
        foreach (array_slice(is_array($steps) ? $steps : [], 0, 10) as $entry) {
            $entry = $line($entry, 200);
            if ($entry !== '') {
                $block['items'][] = $entry;
            }
        }
        return count($block['items']) >= 3 ? $block : null;
    }

    public static function blocks(mixed $proposal, array $elements, bool $allowChecklist = false): array
    {
        $blocks = [];
        $used = [];
        // Block is reserved for transitions between sections, which the plugin highlights softly.
        $styles = [...ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS, 'Block'];
        $text = static function (mixed $value, int $limit = 6000): string {
            if (is_array($value)) {
                $value = implode("\n", array_filter($value, 'is_string'));
            }
            if (!is_string($value) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                return '';
            }
            // Element IDs and notes about them belong to the exchange with the plugin, never to the page.
            $value = preg_replace(['/\((?:ID|Id|id)\b[^)]{0,40}\)\h*/u', '/(?<![\p{L}\d])p:\d+\b:?\h*/u'], '', $value) ?? $value;
            return mb_substr(trim(ilLearningPageAssistantLearningModule::normalizeLineBreaks($value)), 0, $limit);
        };
        foreach (array_slice(is_array($proposal['blocks'] ?? null) ? $proposal['blocks'] : [], 0, self::MAX_BLOCKS) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = is_string($item['type'] ?? null) ? strtolower($item['type']) : '';
            if ($type === 'keep') {
                $id = $item['id'] ?? null;
                if (is_string($id) && isset($elements[$id]) && !isset($used[$id])) {
                    $used[$id] = true;
                    $blocks[] = ['type' => 'keep', 'id' => $id];
                }
            } elseif ($type === 'checklist' && $allowChecklist && is_array($item['items'] ?? null)) {
                $items = [];
                foreach (array_slice($item['items'], 0, 8) as $entry) {
                    if (!is_string($entry)) {
                        continue;
                    }
                    $value = preg_replace('/\s+/u', ' ', $text($entry, 220)) ?? '';
                    if ($value !== '') {
                        $items[self::compact($value)] = $value;
                    }
                }
                if ($items) {
                    $blocks[] = ['type' => 'checklist', 'items' => array_values($items)];
                }
            } elseif ($type === 'heading') {
                $value = preg_replace('/\s+/u', ' ', $text($item['text'] ?? null, 200)) ?? '';
                if ($value !== '') {
                    $level = is_numeric($item['level'] ?? null) ? max(1, min(3, (int) $item['level'])) : 2;
                    $blocks[] = ['type' => 'heading', 'level' => $level, 'text' => $value];
                }
            } elseif ($type === 'text' || $type === 'paragraph' || $type === 'block') {
                $value = $text($item['text'] ?? null);
                $style = is_string($item['style'] ?? null) ? ucfirst(strtolower($item['style'])) : '';
                if ($value !== '') {
                    $blocks[] = ['type' => 'text', 'style' => in_array($style, $styles, true) ? $style : '', 'text' => $value];
                }
            } elseif ($type === 'solution') {
                $ids = [];
                foreach (is_array($item['ids'] ?? null) ? $item['ids'] : [] as $id) {
                    if (is_string($id) && isset($elements[$id]) && !isset($used[$id])) {
                        $used[$id] = true;
                        $ids[] = $id;
                    }
                }
                if ($ids) {
                    $caption = preg_replace('/\s+/u', ' ', $text($item['caption'] ?? null, 120)) ?? '';
                    $blocks[] = ['type' => 'solution', 'ids' => $ids, 'caption' => $caption];
                }
            } elseif ($type === 'accordion') {
                $items = [];
                foreach (array_slice(is_array($item['items'] ?? null) ? $item['items'] : [], 0, 12) as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $caption = preg_replace('/\s+/u', ' ', $text($entry['caption'] ?? $entry['question'] ?? $entry['front'] ?? $entry['term'] ?? null, 300)) ?? '';
                    $content = $text($entry['text'] ?? $entry['answer'] ?? $entry['back'] ?? $entry['definition'] ?? null, 1500);
                    if ($caption !== '' && $content !== '') {
                        $items[] = ['caption' => $caption, 'text' => $content];
                    }
                }
                if ($items) {
                    $title = preg_replace('/\s+/u', ' ', $text($item['title'] ?? null, 120)) ?? '';
                    $blocks[] = ['type' => 'accordion', 'title' => $title, 'items' => $items];
                }
            } elseif ($type === 'question') {
                // A self-assessment question of ILIAS; it is created when the draft is saved.
                $question = self::question($item, $text);
                if ($question !== null) {
                    $blocks[] = $question;
                }
            }
        }
        return $blocks;
    }

    /**
     * Problems that the plugin can see itself: elements that must be kept but are missing, text that is no longer
     * covered by the new page and numbers (times, values) that disappeared.
     */
    public static function issues(array $blocks, array $elements): array
    {
        $issues = [];
        $used = self::usedIds($blocks);
        $newText = self::compact(self::pageText($blocks, $elements));
        $asQuestion = self::questionTasks($blocks, $elements);
        $taskOf = self::taskParts($elements);
        foreach ($elements as $id => $element) {
            // A task that became an ILIAS question is there, in its new form, together with its answer lines.
            if (isset($used[$id]) || isset($asQuestion[$taskOf[$id] ?? ''])) {
                continue;
            }
            $excerpt = mb_strimwidth(self::plain($element['text']), 0, 80, '…');
            // A question of the unsaved draft may be dropped again, e.g. after the logic check.
            if ($element['kind'] === 'question' && $element['node']->firstChild instanceof DOMComment
                && str_starts_with($element['node']->firstChild->data, self::QUESTION_MARK)) {
                continue;
            }
            // Running heads, footers and page numbers of the printed sheet may go.
            if (!empty($element['suspect'])) {
                continue;
            }
            if ($element['kind'] !== 'text') {
                $issues[] = ['id' => $id, 'kind' => 'missing', 'text' => ilLearningPageAssistantPlugin::text('optimization_element_missing', $id, $element['kind'])];
                continue;
            }
            // A numbered task has to keep the beginning of its wording; similar words elsewhere on the page do not replace it.
            $lost = self::lostTask($element['text'], $newText);
            if ($lost !== null) {
                $issues[] = ['id' => $id, 'kind' => 'missing', 'text' => ilLearningPageAssistantPlugin::text('optimization_task_missing', (string) $lost, $id, $excerpt)];
                continue;
            }
            if (!self::covered($element['text'], $newText, $blocks, $elements, $id)) {
                $issues[] = ['id' => $id, 'kind' => 'missing', 'text' => ilLearningPageAssistantPlugin::text('optimization_content_missing', $id, $excerpt)];
                continue;
            }
            if (self::label($element)) {
                continue;
            }
            foreach (self::numbers($element['text']) as $number) {
                if (!str_contains($newText, $number)) {
                    $issues[] = ['id' => $id, 'kind' => 'number', 'text' => ilLearningPageAssistantPlugin::text('optimization_number_changed', $number, $id, $excerpt)];
                    break;
                }
            }
        }
        return $issues;
    }

    /**
     * Puts missing elements back near their old position; a text block that changed numbers gives way to the original.
     * Returns the blocks and short notes for the teacher about every repair.
     */
    public static function repair(array $blocks, array $elements, array $issues, bool $beforeNext = false): array
    {
        $notes = [];
        foreach ($issues as $issue) {
            $id = $issue['id'];
            if (isset(self::usedIds($blocks)[$id])) {
                continue;
            }
            // A text the AI reworded too far (changed numbers, or wording the check no longer finds) gives way to its
            // original in the same place: otherwise the original would come back as well and stand twice on the page.
            if ($issue['kind'] === 'number' || $elements[$id]['kind'] === 'text') {
                $best = null;
                $score = $issue['kind'] === 'number' ? 30.0 : 60.0;
                foreach ($blocks as $index => $block) {
                    if ($block['type'] !== 'text') {
                        continue;
                    }
                    similar_text(self::compact($block['text']), self::compact($elements[$id]['text']), $percent);
                    if ($percent > $score) {
                        [$best, $score] = [$index, $percent];
                    }
                }
                if ($best !== null) {
                    $blocks[$best] = ['type' => 'keep', 'id' => $id];
                    $notes[] = ilLearningPageAssistantPlugin::text('opt_restored', mb_strimwidth(self::plain($elements[$id]['text']), 0, 70, '…'));
                    continue;
                }
            }
            $order = array_flip(array_keys($elements));
            // The element goes right after the block that holds the nearest original element before it. A block holds
            // an element when it keeps it, or when it is a rewritten text or heading of it (see coveredIds()): so a
            // missing "2." of a task stands after the "1." of the same task, even if the AI rewrote "1." into a box.
            $position = 0;
            $nearest = -1;
            foreach ($blocks as $index => $block) {
                foreach (self::coveredIds($block, $elements) as $other) {
                    if ($order[$other] < $order[$id] && $order[$other] >= $nearest) {
                        [$position, $nearest] = [$index + 1, $order[$other]];
                    }
                }
            }
            // With building blocks the additions after an element stay with it: the element goes right before the
            // next original element instead.
            if ($beforeNext) {
                $position = count($blocks);
                $taskIds = [];
                foreach ($elements as $other => $element) {
                    $number = self::taskNumber($element);
                    if ($number !== null) {
                        $taskIds[$number] ??= $other;
                    }
                }
                foreach ($blocks as $index => $block) {
                    $ids = self::coveredIds($block, $elements);
                    // A question that took over a task stands where the task stood.
                    if ($block['type'] === 'question' && preg_match('/^\h*(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?(\d{1,2}[a-z]?)[.):]\h/u', $block['question'], $match)
                        && isset($taskIds[$match[1]])) {
                        $ids = [$taskIds[$match[1]]];
                    }
                    if (array_filter($ids, static fn(string $other): bool => $order[$other] > $order[$id])) {
                        $position = $index;
                        break;
                    }
                }
            }
            array_splice($blocks, $position, 0, [['type' => 'keep', 'id' => $id]]);
            $notes[] = ilLearningPageAssistantPlugin::text('opt_readded', $elements[$id]['kind'] === 'text'
                ? mb_strimwidth(self::plain($elements[$id]['text']), 0, 70, '…') : ilLearningPageAssistantPlugin::text('opt_kind_' . $elements[$id]['kind']));
        }
        return [$blocks, $notes];
    }

    /**
     * The original elements a proposed block stands for: the kept element, the elements of a solution, and for a
     * text or heading the original text elements it contains or closely resembles (at least 60 % alike). Used to put
     * missing elements back in the right place.
     *
     * @return list<string>
     */
    private static function coveredIds(array $block, array $elements): array
    {
        if ($block['type'] === 'keep') {
            return [$block['id']];
        }
        if ($block['type'] === 'solution') {
            return $block['ids'];
        }
        if (!in_array($block['type'], ['text', 'heading'], true) || !is_string($block['text'] ?? null)) {
            return [];
        }
        $text = self::compact($block['text']);
        if ($text === '') {
            return [];
        }
        $ids = [];
        foreach ($elements as $id => $element) {
            if ($element['kind'] !== 'text') {
                continue;
            }
            $original = self::compact($element['text']);
            if ($original === '') {
                continue;
            }
            // Short originals ("Aufgaben:") must match whole, so that they do not stick to every block.
            if (mb_strlen($original) >= 12 && str_contains($text, $original)) {
                $ids[] = $id;
                continue;
            }
            similar_text($text, $original, $percent);
            if ($percent >= 60.0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * The heading check: print labels and file names are removed even if the proposal kept them, and the page
     * gets exactly one main heading at its start.
     */
    public static function headings(array $blocks, array $elements, string $pageName = ''): array
    {
        $result = [];
        $content = false;
        $pageTitle = self::compact($pageName);
        $previousHeading = $pageTitle;
        // If the page name already serves as the title, the content keeps its heading levels.
        $named = false;
        foreach ($blocks as $block) {
            $heading = $block['type'] === 'heading' ? $block['text']
                : ($block['type'] === 'keep' && $elements[$block['id']]['heading'] > 0 ? $elements[$block['id']]['text'] : null);
            $headingKey = $heading === null ? '' : self::compact($heading);
            // The page name already serves as the title, even when a paragraph precedes its duplicate.
            if ($headingKey !== '' && ($headingKey === $pageTitle || $headingKey === $previousHeading)) {
                $named = $named || $headingKey === $pageTitle;
                continue;
            }
            $text = $block['type'] === 'keep' ? $elements[$block['id']]['text'] : ($block['text'] ?? '');
            $suspect = $block['type'] === 'keep' ? !empty($elements[$block['id']]['suspect'])
                : in_array($block['type'], ['heading', 'text'], true) && self::printLabel($text, !$content);
            if ($suspect && ($block['type'] !== 'text' || mb_strlen($text) <= 80)) {
                continue;
            }
            $previousHeading = $heading !== null ? self::compact($heading) : ($block['type'] === 'text' && trim($text) === '' ? $previousHeading : '');
            if ($block['type'] !== 'heading' && !($block['type'] === 'keep' && $elements[$block['id']]['heading'] > 0)) {
                $content = $content || preg_match_all('/\S+/u', $text) >= 6 || $block['type'] !== 'text';
            }
            $result[] = $block;
        }
        foreach ($named ? [] : $result as $index => $block) {
            $level = $block['type'] === 'heading' ? $block['level']
                : ($block['type'] === 'keep' ? $elements[$block['id']]['heading'] : 0);
            if ($level === 0) {
                continue;
            }
            if ($level !== 1) {
                // The first heading becomes the main heading of the page.
                $result[$index] = ['type' => 'heading', 'level' => 1,
                    'text' => $block['type'] === 'heading' ? $block['text'] : self::plain($elements[$block['id']]['text'])];
            }
            break;
        }
        return $result;
    }

    public static function removeRedundantTaskPlaceholders(array $blocks, array $elements): array
    {
        $tasks = [];
        foreach ($blocks as $index => $block) {
            $element = $block['type'] === 'keep' ? $elements[$block['id']] : $block;
            if (($element['style'] ?? '') === 'Interaction') {
                $text = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $element['text'] ?? '') ?? '';
                if (!in_array($text, ['', '…', '...'], true)) {
                    $tasks[$index] = true;
                } elseif ($block['type'] !== 'keep' || ($element['kind'] ?? '') === 'text') {
                    $tasks[$index] = false;
                } else {
                    $section = $element['node']->firstElementChild;
                    if ($section?->tagName === 'Section' && (new DOMXPath($section->ownerDocument))
                        ->query('./PageContent/*[not(self::Paragraph)]', $section)->length === 0) {
                        $tasks[$index] = false;
                    }
                }
            }
        }
        foreach ($tasks as $index => $hasText) {
            if (!$hasText && (($tasks[$index - 1] ?? false) || ($tasks[$index + 1] ?? false))) {
                unset($blocks[$index]);
            }
        }
        return array_values($blocks);
    }

    public static function ensureWorksheetTask(array $blocks, array $elements, string $taskHeading, string $materialsHeading): array
    {
        $taskPosition = null;
        $materialPosition = null;
        $firstTable = null;
        foreach ($blocks as $index => $block) {
            $element = $block['type'] === 'keep' ? $elements[$block['id']] : $block;
            $heading = (int) ($element['heading'] ?? ($block['type'] === 'heading' ? $block['level'] : 0));
            $text = trim($element['text'] ?? '');
            if (($element['style'] ?? '') === 'Interaction') {
                if ($block['type'] === 'text' && in_array($text, ['', '…', '...'], true)) {
                    $blocks[$index]['text'] = "\u{00A0}";
                }
                return $blocks;
            }
            if ($heading > 0) {
                $key = self::compact($text);
                if ($key === self::compact($taskHeading)) {
                    $taskPosition = $index;
                } elseif ($key === self::compact($materialsHeading)) {
                    $materialPosition ??= $index;
                }
            }
            if (($element['kind'] ?? '') === 'table') {
                $firstTable ??= $index;
            }
        }
        $blank = ['type' => 'text', 'style' => 'Interaction', 'text' => "\u{00A0}"];
        if ($taskPosition !== null) {
            array_splice($blocks, $taskPosition + 1, 0, [$blank]);
        } else {
            array_splice($blocks, $materialPosition ?? $firstTable ?? count($blocks), 0, [
                ['type' => 'heading', 'level' => 2, 'text' => $taskHeading],
                $blank,
            ]);
        }
        return $blocks;
    }

    public static function groupIntroducedQuotations(DOMDocument $document, array $speechTerms): int
    {
        $root = $document->documentElement;
        if ($root === null) {
            return 0;
        }
        $groups = 0;
        foreach (iterator_to_array($root->childNodes) as $intro) {
            $paragraph = $intro instanceof DOMElement ? $intro->firstElementChild : null;
            if ($paragraph?->tagName !== 'Paragraph' || $paragraph->getAttribute('Characteristic') !== 'Standard') {
                continue;
            }
            $text = mb_strtolower(trim($paragraph->textContent));
            if (!str_ends_with($text, ':') || !array_filter($speechTerms, static fn(string $term): bool => $term !== '' && str_contains($text, $term))) {
                continue;
            }
            $entries = [];
            $next = $intro->nextElementSibling;
            while ($next?->firstElementChild?->tagName === 'MediaObject') {
                $next = $next->nextElementSibling;
            }
            while ($next?->firstElementChild?->tagName === 'Paragraph') {
                $candidate = $next->firstElementChild;
                $line = trim($candidate->textContent);
                if ($candidate->getAttribute('Characteristic') !== 'Standard' || $line === ''
                    || mb_strlen($line) > 400 || str_ends_with($line, ':') || preg_match('/^\d+[.)]\h/u', $line)) {
                    break;
                }
                $entries[] = $next;
                $next = $next->nextElementSibling;
            }
            $section = $next?->firstElementChild;
            if (!$entries || $section?->tagName !== 'Section' || $section->getAttribute('Characteristic') !== 'Citation') {
                continue;
            }
            $root->insertBefore($next, $entries[0]);
            $firstChild = $section->firstChild;
            foreach ($entries as $entry) {
                $section->insertBefore($entry, $firstChild);
            }
            $groups++;
        }
        return $groups;
    }

    /** Builds the page XML from the blocks; kept elements are copied unchanged. */
    public static function build(DOMDocument $base, array $elements, array $blocks): string
    {
        $document = new DOMDocument();
        $document->loadXML($base->saveXML($base->documentElement));
        $root = $document->documentElement;
        $originals = [];
        foreach ($elements as $id => $element) {
            $originals[$id] = $document->importNode($element['node'], true);
        }
        while ($root->firstChild !== null) {
            $root->removeChild($root->firstChild);
        }
        $paragraph = static function (DOMElement $parent, string $line, string $style) use ($document): void {
            $content = $parent->appendChild($document->createElement('PageContent'));
            $node = $content->appendChild($document->createElement('Paragraph'));
            $node->setAttribute('Characteristic', $style);
            $node->setAttribute('Language', 'de');
            ilLearningPageAssistantLearningModule::appendLabeledText($node, $line);
        };
        $lines = static fn(string $text): array => preg_split('/\R/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Text blocks of the same box style in a row share one box, so that a text is not cut into boxes paragraph by paragraph.
        $openBox = null;
        $openStyle = '';
        foreach ($blocks as $block) {
            // A new numbered task opens a box of its own, so that two tasks do not run together.
            // Every task is a box of its own (T4); only sub-tasks, answer lines and writing lines join the task before them.
            if ($block['type'] !== 'text' || $block['style'] === '' || $block['style'] !== $openStyle
                || preg_match('/^(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?\d+[a-z]?[.)]\h/iu', ltrim($block['text']))
                || ($block['style'] === 'Interaction' && !preg_match('/^\h*[a-z]\)\h|(?:…|\.{3})\s*$|_{4,}/u', $block['text']))) {
                $openBox = null;
                $openStyle = '';
            }
            if ($block['type'] === 'keep') {
                $root->appendChild($originals[$block['id']]);
            } elseif ($block['type'] === 'heading') {
                $paragraph($root, $block['text'], 'Headline' . $block['level']);
            } elseif ($block['type'] === 'text') {
                $parent = $root;
                if ($block['style'] !== '') {
                    if ($openBox === null) {
                        $openBox = $root->appendChild($document->createElement('PageContent'))->appendChild($document->createElement('Section'));
                        $openBox->setAttribute('Characteristic', $block['style']);
                        $openStyle = $block['style'];
                    }
                    $parent = $openBox;
                }
                foreach ($lines($block['text']) as $line) {
                    // A writing line of a printed sheet (a line of nothing but underscores) cannot be filled in on
                    // screen; it becomes an ellipsis. Gaps inside a sentence ("Der ______ vertritt …") are part of a
                    // gap text and stay as they are.
                    $line = trim($line);
                    $paragraph($parent, preg_match('/\A[\s_]*_{4,}[\s_]*\z/u', $line) ? '…' : $line, 'Standard');
                }
            } elseif ($block['type'] === 'checklist') {
                $title = ilLearningPageAssistantPlugin::text('ws_block_checklist');
                $paragraph($root, $title, 'Headline2');
                $table = $root->appendChild($document->createElement('PageContent'))->appendChild($document->createElement('Table'));
                $table->setAttribute('Language', 'de');
                $table->setAttribute('DataTable', 'y');
                $headers = array_map(static fn(string $key): string => ilLearningPageAssistantPlugin::text('checklist_' . $key),
                    ['criterion', 'confident', 'with_help', 'practice']);
                $rows = [$headers, ...array_map(static fn(string $item): array => [$item, '☐', '☐', '☐'], $block['items'])];
                foreach ($rows as $index => $row) {
                    $tableRow = $table->appendChild($document->createElement('TableRow'));
                    foreach ($row as $value) {
                        $cell = $tableRow->appendChild($document->createElement('TableData'));
                        if ($index === 0) {
                            $cell->setAttribute('Class', 'StandardHeader');
                        }
                        $paragraph($cell, $value, 'Standard');
                    }
                }
            } elseif ($block['type'] === 'solution' || $block['type'] === 'accordion') {
                if ($block['type'] === 'accordion' && $block['title'] !== '') {
                    $paragraph($root, $block['title'], 'Headline3');
                }
                $tabs = $root->appendChild($document->createElement('PageContent'))->appendChild($document->createElement('Tabs'));
                $tabs->setAttribute('Type', 'VerticalAccordion');
                $tabs->setAttribute('Behavior', 'AllClosed');
                $entries = $block['type'] === 'solution'
                    ? [['caption' => $block['caption'] !== '' ? $block['caption'] : ilLearningPageAssistantPlugin::text('saved_page_solution_caption'), 'ids' => $block['ids']]]
                    : $block['items'];
                foreach ($entries as $entry) {
                    $tab = $tabs->appendChild($document->createElement('Tab'));
                    if (isset($entry['ids'])) {
                        foreach ($entry['ids'] as $id) {
                            $tab->appendChild($originals[$id]);
                        }
                    } else {
                        foreach ($lines($entry['text']) as $line) {
                            $paragraph($tab, trim($line), 'Standard');
                        }
                    }
                    $tab->appendChild($document->createElement('TabCaption'))->appendChild($document->createTextNode($entry['caption']));
                }
            } elseif ($block['type'] === 'question') {
                $root->appendChild(self::questionPlaceholder($document, $block));
            }
        }
        self::flattenNestedAccordions($document);
        ilLearningPageAssistantLearningModule::embedCaptions($document);
        ilLearningPageAssistantLearningModule::mergeBulletLists($document);
        $xml = $document->saveXML($root);
        if ($xml === false) {
            throw new RuntimeException('Could not serialize the page');
        }
        return $xml;
    }

    /**
     * An accordion entry whose whole content is another accordion with a single entry ("Solution" inside "Solution")
     * arises when an existing solution accordion is put into a solution accordion again. The inner content moves up;
     * the outer caption stays.
     */
    public static function flattenNestedAccordions(DOMDocument $document): void
    {
        $xpath = new DOMXPath($document);
        do {
            $changed = false;
            foreach (iterator_to_array($xpath->query('//Tab')) as $tab) {
                $children = array_values(array_filter(iterator_to_array($tab->childNodes),
                    static fn(DOMNode $node): bool => $node instanceof DOMElement && $node->tagName !== 'TabCaption'));
                if (count($children) !== 1 || $children[0]->tagName !== 'PageContent') {
                    continue;
                }
                $inner = $children[0]->firstElementChild;
                if (!$inner instanceof DOMElement || $inner->tagName !== 'Tabs') {
                    continue;
                }
                $innerTabs = array_values(array_filter(iterator_to_array($inner->childNodes),
                    static fn(DOMNode $node): bool => $node instanceof DOMElement && $node->tagName === 'Tab'));
                if (count($innerTabs) !== 1) {
                    continue;
                }
                foreach (iterator_to_array($innerTabs[0]->childNodes) as $node) {
                    if (!($node instanceof DOMElement && $node->tagName === 'TabCaption')) {
                        $tab->insertBefore($node, $children[0]);
                    }
                }
                $tab->removeChild($children[0]);
                $changed = true;
            }
        } while ($changed);
    }

    /**
     * Puts the parts of one task into one task box (Section "Interaction"), without AI: sub-tasks ("c) …"), the material
     * lines that follow a sub-task (e.g. "2/3 1/4 3/5 1/2"), and tips ("Tipp: …", word list vocab_hint_labels) that stand
     * loose before or after a task box of the same task are moved into it; a task box that only continues the
     * sub-tasks of the box before it ("b) …", "2. …") is merged into that box. Sub-tasks are lettered ("a)") or
     * numbered ("1.", "1)"). Tip accordions (all captions start with a word of vocab_hint_labels, e.g. "Tipp 1") go
     * into the box with their sub-task. A box or paragraph that is only a short label ("Aufgaben:") joins the task box
     * right after it. Headings, other boxes, tables, media and other accordions end a task.
     * Returns how many parts were moved.
     */
    public static function groupTaskBoxes(DOMDocument $document): int
    {
        $root = $document->documentElement;
        $paragraphOf = static function (DOMNode $node): ?DOMElement {
            $child = $node instanceof DOMElement && $node->tagName === 'PageContent' ? $node->firstElementChild : null;
            return $child?->tagName === 'Paragraph' ? $child : null;
        };
        $taskBoxOf = static function (DOMNode $node): ?DOMElement {
            $child = $node instanceof DOMElement && $node->tagName === 'PageContent' ? $node->firstElementChild : null;
            return $child?->tagName === 'Section' && $child->getAttribute('Characteristic') === 'Interaction' ? $child : null;
        };
        $text = static fn(DOMElement $element): string => trim(preg_replace('/\s+/u', ' ', $element->textContent) ?? '');
        // Numbered lines ("1.", "2)") are sub-tasks only below a task heading ("Aufgabe 1: …", vocab_task_labels):
        // elsewhere they may be tasks of their own, each with its own box.
        $underTask = false;
        $subTask = static function (string $line) use (&$underTask): bool {
            return (bool) preg_match('/^[a-z]\)\h/u', $line) || ($underTask && preg_match('/^\d{1,2}[.)]\h/u', $line));
        };
        // The marker of a sub-task ("b)", "2."), with which an answer to it would start too.
        $marker = static fn(string $line): ?string => preg_match('/^([a-z]\)|\d{1,2}[.)])\h/u', $line, $match) ? $match[1] : null;
        $isFirstMarker = static fn(string $line): bool => (bool) preg_match('/^(?:a\)|1[.)])\h/u', $line);
        $tip = static fn(string $line): bool => (bool) preg_match('/^(?:' . ilLearningPageAssistantVocabulary::pattern('hint_labels') . ')\b/iu', $line);
        $taskHeading = '/^' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\b/iu';
        // A short label that introduces what follows ("Aufgaben:").
        $label = static fn(string $line): bool => $line !== '' && mb_strlen($line) <= 40 && str_ends_with($line, ':');
        // A tip accordion: every caption starts with a tip word ("Tipp 1", "Tipp 2").
        $tipAccordion = static function (DOMNode $node) use ($tip, $text): bool {
            $tabs = $node instanceof DOMElement && $node->tagName === 'PageContent' ? $node->firstElementChild : null;
            if ($tabs?->tagName !== 'Tabs') {
                return false;
            }
            $captions = $tabs->getElementsByTagName('TabCaption');
            if ($captions->length === 0) {
                return false;
            }
            foreach ($captions as $caption) {
                if (!$tip($text($caption))) {
                    return false;
                }
            }
            return true;
        };
        // The text lines of a box, in order.
        $lines = static function (DOMElement $box) use ($text): array {
            $result = [];
            foreach ($box->childNodes as $part) {
                $paragraph = $part instanceof DOMElement ? $part->firstElementChild : null;
                if ($paragraph?->tagName === 'Paragraph' && $text($paragraph) !== '') {
                    $result[] = $text($paragraph);
                }
            }
            return $result;
        };
        // A material line: short, and mostly numbers, fractions and signs, or a list of short items without a sentence end.
        $material = static fn(string $line): bool => $line !== '' && mb_strlen($line) <= 120
            && (preg_match('/^[\p{N}\s\/,.;:+\-–=×·÷()%<>≤≥|]+$/u', $line) || (!preg_match('/[.!?]$/u', $line) && preg_match('/\p{N}/u', $line)
                && mb_strlen($line) <= 60));
        // A box that continues the sub-tasks of the one before ("b) …", "2. …"), not one that starts a task ("a)", "1.").
        $boxStartsWithSubTask = static function (DOMElement $box) use ($lines, $subTask, $isFirstMarker): bool {
            $first = $lines($box)[0] ?? '';
            return $subTask($first) && !$isFirstMarker($first);
        };
        // A box that starts a task with its first sub-task ("a) …", "1. …").
        $boxStartsTask = static function (DOMElement $box) use ($lines, $subTask, $isFirstMarker): bool {
            $first = $lines($box)[0] ?? '';
            return $subTask($first) && $isFirstMarker($first);
        };
        // A box that holds nothing but a label ("Aufgaben:").
        $labelBox = static function (DOMElement $box) use ($lines, $label): bool {
            $all = $lines($box);
            return count($all) === 1 && $label($all[0]) && $box->getElementsByTagName('Tabs')->length === 0;
        };

        $moved = 0;
        $box = null;        // the task box the following loose parts belong to
        $pending = [];      // loose sub-tasks (with their material) before a task box
        $lastWasBox = false;      // the node before belongs to the task box
        $endsWithColon = false;   // the last line of the task box introduces something ("… an:")
        $afterSubTask = false;
        foreach (iterator_to_array($root->childNodes) as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $paragraph = $paragraphOf($node);
            $line = $paragraph !== null ? $text($paragraph) : '';
            $isHeading = $paragraph !== null && str_starts_with($paragraph->getAttribute('Characteristic'), 'Headline');
            if ($isHeading) {
                $underTask = preg_match($taskHeading, $line) === 1;
            }
            $taskBox = $taskBoxOf($node);
            // A loose label ("Aufgaben:") right before a box that starts a task goes into that box.
            if ($taskBox === null && $paragraph !== null && !$isHeading && $label($line)
                && ($nextBox = $taskBoxOf($node->nextElementSibling ?? $document->createElement('x'))) !== null && $boxStartsTask($nextBox)) {
                $nextBox->insertBefore($node, $nextBox->firstChild);
                $moved++;
                continue;
            }
            // Tips for the sub-task before them go into its box.
            if ($taskBox === null && $box !== null && $lastWasBox && $tipAccordion($node)) {
                $box->appendChild($node);
                $moved++;
                continue;
            }
            if ($taskBox !== null) {
                if ($box !== null && ($boxStartsWithSubTask($taskBox) || ($labelBox($box) && $boxStartsTask($taskBox)))) {
                    // The box continues the sub-tasks of the box before it: one task, one box.
                    foreach (iterator_to_array($taskBox->childNodes) as $part) {
                        $box->appendChild($part);
                    }
                    $root->removeChild($node);
                    $moved++;
                } else {
                    if ($pending && $boxStartsWithSubTask($taskBox)) {
                        // Loose sub-tasks right before the box belong at its start.
                        $first = $taskBox->firstChild;
                        foreach ($pending as $part) {
                            $taskBox->insertBefore($part, $first);
                            $moved++;
                        }
                    }
                    $box = $taskBox;
                }
                $pending = [];
                // Material may follow the box when its last line is a sub-task (e.g. "c) Ordnet die folgenden Brüche …").
                $afterSubTask = false;
                $endsWithColon = false;
                foreach ($box->childNodes as $part) {
                    $last = $part instanceof DOMElement ? $part->firstElementChild : null;
                    if ($last?->tagName === 'Paragraph' && $text($last) !== '') {
                        $afterSubTask = $subTask($text($last)) || str_ends_with($text($last), ':');
                        $endsWithColon = str_ends_with($text($last), ':');
                    }
                }
                $lastWasBox = true;
                continue;
            }
            $loose = $paragraph !== null && !$isHeading && $line !== ''
                && ($subTask($line) || $tip($line) || ($afterSubTask && $material($line))
                    // A short label such as "Brüche:" right after a task introduces its material.
                    || ($box !== null && $lastWasBox && mb_strlen($line) <= 40 && str_ends_with($line, ':')
                        && ($next = $paragraphOf($node->nextElementSibling ?? $document->createElement('x'))) !== null && $material($text($next))));
            // A sub-task whose marker the box already has is an answer to it (worksheets with answers), not a new sub-task.
            if ($loose && $box !== null && ($mark = $marker($line)) !== null
                && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($mark, '/') . '\h/u', implode("\n", $lines($box)))) {
                $loose = false;
            }
            if ($loose && $box !== null) {
                $box->appendChild($node);
                $moved++;
                $afterSubTask = $subTask($line) || ($afterSubTask && $material($line)) || str_ends_with($line, ':');
                $endsWithColon = str_ends_with($line, ':');
                $lastWasBox = true;
                continue;
            }
            if ($loose && $subTask($line) || ($pending && $loose)) {
                $pending[] = $node;
                $afterSubTask = true;
                $lastWasBox = false;
                continue;
            }
            if ($paragraph !== null && $line === '') {
                continue;
            }
            // Anything else ends the task.
            $box = null;
            $pending = [];
            $afterSubTask = false;
            $lastWasBox = false;
        }
        return $moved;
    }

    /**
     * Which standard box a paragraph with a label belongs in, by word list (language variables vocab_<group>):
     * "Merke: …" is a rule, "Achtung: …" a warning, "Beispiel: …" an example, "Zusammenfassung: …" a wrap-up,
     * "Zusatzaufgabe …: …" an extension task and "Exkurs: …" or "Wusstest du? …" background knowledge.
     */
    private const LABEL_BOXES = [
        'mnemonic_labels' => 'Mnemonic',
        'attention_labels' => 'Attention',
        'example_labels' => 'Example',
        'summary_labels' => 'Confirmation',
        'extension_labels' => 'Additional',
        'excursus_labels' => 'Excursus',
    ];

    /** Longest paragraph that is put into a box because of its label; longer text is a section, not a box. */
    private const LABEL_BOX_MAX_LENGTH = 400;

    /**
     * Puts paragraphs that start with a label into the standard box of their function, without AI (see LABEL_BOXES):
     * the box has its own colour or symbol in the content style, so the page shows at a glance what is a rule, a
     * warning or an extra. A label alone on its line ("Merke:") takes the next paragraph along. Paragraphs with the
     * same box in a row share one box. A task box whose text starts with an extension label becomes an extension box.
     * Paragraphs inside boxes, tables and accordions stay where they are, and so does the solution part of the page.
     * Returns how many paragraphs or boxes were changed.
     */
    public static function labelBoxes(DOMDocument $document): int
    {
        $root = $document->documentElement;
        $text = static fn(DOMElement $element): string => trim(preg_replace('/\s+/u', ' ', $element->textContent) ?? '');
        // The box of a line, or null: the label, up to 30 further characters without a sentence end, then ":" or "?".
        $boxOf = static function (string $line): ?string {
            foreach (self::LABEL_BOXES as $group => $box) {
                if (preg_match('/^' . ilLearningPageAssistantVocabulary::pattern($group) . '\b[^:?.!\n]{0,30}[:?]/iu', $line)) {
                    return $box;
                }
            }
            return null;
        };
        $solutions = '/^' . ilLearningPageAssistantVocabulary::pattern('solution_labels') . '\b/iu';

        $changed = 0;
        $open = null;   // the box the paragraph before was put into, which a following one with the same box joins
        $take = null;   // the box for the paragraph after a label that stands alone on its line
        foreach (iterator_to_array($root->childNodes) as $node) {
            if (!$node instanceof DOMElement || $node->tagName !== 'PageContent') {
                continue;
            }
            $child = $node->firstElementChild;
            $style = $child?->getAttribute('Characteristic') ?? '';
            if ($child?->tagName === 'Paragraph' && $style === 'Headline1' && preg_match($solutions, $text($child))) {
                // The solution part keeps its form.
                break;
            }
            if ($child?->tagName === 'Section' && $style === 'Interaction') {
                // An extension task that the AI or an older version put into a task box gets the extension box.
                $first = $child->getElementsByTagName('Paragraph')->item(0);
                if ($first !== null && $boxOf($text($first)) === 'Additional') {
                    $child->setAttribute('Characteristic', 'Additional');
                    $changed++;
                }
                $open = $take = null;
                continue;
            }
            if ($child?->tagName !== 'Paragraph' || !in_array($style, ['', 'Standard'], true)) {
                $open = $take = null;
                continue;
            }
            $line = $text($child);
            if ($line === '') {
                continue;
            }
            $box = $take ?? $boxOf($line);
            $take = null;
            if ($box === null || mb_strlen($line) > self::LABEL_BOX_MAX_LENGTH) {
                $open = null;
                continue;
            }
            if ($open === null || $open->getAttribute('Characteristic') !== $box) {
                // A new box in place of the paragraph; the paragraph moves into it.
                $content = $document->createElement('PageContent');
                $open = $content->appendChild($document->createElement('Section'));
                $open->setAttribute('Characteristic', $box);
                $root->insertBefore($content, $node);
            }
            $open->appendChild($node);
            $changed++;
            if (preg_match('/[:?]$/u', $line) && mb_strlen($line) <= 40) {
                // "Merke:" alone: the rule itself is the next paragraph.
                $take = $box;
            }
        }
        return $changed;
    }

    /**
     * Placeholder of a question for the preview; the comment carries the question until it is created on saving.
     * The preview shows the solution, and its first line says so, because learners will not see it.
     */
    public static function questionPlaceholder(DOMDocument $document, array $block): DOMElement
    {
        $content = $document->createElement('PageContent');
        $content->appendChild($document->createComment(self::QUESTION_MARK . base64_encode(json_encode($block, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))));
        $section = $content->appendChild($document->createElement('Section'));
        $section->setAttribute('Characteristic', 'Interaction');
        $lines = [ilLearningPageAssistantPlugin::text('ws_question_draft_' . $block['kind']), $block['question'], ...self::questionLines($block)];
        foreach ($lines as $line) {
            $node = $section->appendChild($document->createElement('PageContent'))->appendChild($document->createElement('Paragraph'));
            $node->setAttribute('Characteristic', 'Standard');
            $node->setAttribute('Language', 'de');
            ilLearningPageAssistantLearningModule::appendLabeledText($node, $line);
        }
        return $content;
    }

    /** How a question is shown in the preview, with its solution, so that the teacher can check it before saving. */
    public static function questionLines(array $block): array
    {
        return match ($block['kind']) {
            'single', 'multiple' => array_map(static fn(array $option): string => ($block['kind'] === 'multiple' ? '☐ ' : '○ ')
                . $option['text'] . ($option['correct'] ? ' ✓' : ''), $block['options']),
            'cloze' => [preg_replace_callback('~\[gap\](.*?)\[/gap\]~u', static fn(array $match): string => '___ (' . str_replace('|', ' / ', $match[1]) . ') ___', $block['cloze']) ?? ''],
            'matching' => array_map(static fn(array $pair): string => $pair['term'] . ' → ' . $pair['definition'], $block['pairs']),
            'imagemap' => array_map(static fn(array $area): string => '▭ ' . $area['label'] . ($area['correct'] ? ' ✓' : ''), $block['areas'] ?? []),
            default => array_map(static fn(string $item, int $index): string => ($index + 1) . '. ' . $item, $block['items'], array_keys($block['items'])),
        };
    }

    /** What the new page really changes, in short lines for the chat. */
    public static function summary(array $blocks, array $elements): array
    {
        $originalTexts = [];
        foreach ($elements as $element) {
            if ($element['kind'] === 'text') {
                $originalTexts[self::compact($element['text'])] = $element;
            }
        }
        $short = static fn(string $text): string => mb_strimwidth(self::plain($text), 0, 70, '…');
        $lines = [];
        $restyle = null;
        $previous = -1;
        $reordered = false;
        $order = array_flip(array_keys($elements));
        foreach ($blocks as $block) {
            if ($block['type'] !== 'text') {
                $restyle = null;
            }
            switch ($block['type']) {
                case 'keep':
                    $reordered = $reordered || $order[$block['id']] < $previous;
                    $previous = max($previous, $order[$block['id']]);
                    break;
                case 'heading':
                    $original = $originalTexts[self::compact($block['text'])] ?? null;
                    if ($original === null || $original['heading'] !== $block['level']) {
                        $lines[] = ilLearningPageAssistantPlugin::text('opt_heading', $block['level'], $short($block['text']));
                    }
                    break;
                case 'text':
                    $original = $originalTexts[self::compact($block['text'])] ?? null;
                    // A paragraph taken unchanged out of a larger original element is no new text.
                    if ($original === null && mb_strlen(self::compact($block['text'])) >= 8) {
                        foreach ($originalTexts as $compact => $candidate) {
                            if (str_contains($compact, self::compact($block['text']))) {
                                $original = $candidate + ['part' => true];
                                break;
                            }
                        }
                    }
                    $label = $block['style'] !== '' ? ilLearningPageAssistantPlugin::text('ws_style_' . $block['style'])
                        : ilLearningPageAssistantPlugin::text('ws_style_Standard');
                    if ($original === null) {
                        $lines[] = ilLearningPageAssistantPlugin::text('opt_text', $label, $short($block['text']));
                    } elseif ($original['style'] !== $block['style'] || ($original['heading'] > 0 && empty($original['part']))) {
                        // Several paragraphs in a row that go into the same box are one change.
                        if ($restyle !== null && $restyle['label'] === $label && $restyle['line'] === array_key_last($lines)) {
                            $restyle['count']++;
                            $lines[$restyle['line']] = ilLearningPageAssistantPlugin::text('opt_restyle_group', $restyle['first'], $restyle['count'], $label);
                        } else {
                            $lines[] = ilLearningPageAssistantPlugin::text('opt_restyle', $short($block['text']), $label);
                            $restyle = ['label' => $label, 'line' => array_key_last($lines), 'first' => $short($block['text']), 'count' => 1];
                        }
                        break;
                    }
                    break;
                case 'solution':
                    $lines[] = ilLearningPageAssistantPlugin::text('opt_solution', $short($elements[$block['ids'][0]]['text'] ?: $block['caption']));
                    break;
                case 'question':
                    $lines[] = ilLearningPageAssistantPlugin::text('opt_question_' . $block['kind'], $short($block['question']));
                    break;
                case 'accordion':
                    $lines[] = ilLearningPageAssistantPlugin::text('opt_accordion', $block['title'] !== '' ? $block['title'] : $block['items'][0]['caption'], count($block['items']));
                    break;
                case 'checklist':
                    $lines[] = ilLearningPageAssistantPlugin::text('opt_checklist', count($block['items']));
                    break;
            }
        }
        $used = self::usedIds($blocks);
        $newText = self::compact(self::pageText($blocks, $elements));
        foreach ($elements as $id => $element) {
            $rewritten = !empty($element['suspect']) ? false : self::covered($element['text'], $newText, $blocks, $elements, $id)
                && !self::label($element);
            if (!isset($used[$id]) && $element['kind'] === 'text' && !str_contains($newText, self::compact($element['text'])) && !$rewritten) {
                $lines[] = ilLearningPageAssistantPlugin::text('opt_removed', $short($element['text']));
            }
            // Questions and accordions that go are changes too, e.g. a draft question the logic check asked to drop.
            if (!isset($used[$id]) && in_array($element['kind'], ['question', 'accordion'], true)) {
                $label = preg_replace('/^\[[^\]]*\]\s*/u', '', self::plain($element['text'])) ?? '';
                $lines[] = ilLearningPageAssistantPlugin::text('opt_removed', $short($label !== '' ? $label : ilLearningPageAssistantPlugin::text('opt_kind_' . $element['kind'])));
            }
        }
        if ($reordered) {
            $lines[] = ilLearningPageAssistantPlugin::text('opt_order');
        }
        return array_slice($lines, 0, 25);
    }

    /**
     * What the AI may never change, enforced by the plugin: numbered tasks keep their numbers and appear only once,
     * and the text of materials (M1, M2, …: articles, sources, data) stays word for word; only its look may change.
     * Returns the blocks and short notes about every correction.
     */
    public static function guard(array $blocks, array $elements): array
    {
        $notes = [];
        $taskPattern = '/^(\h*(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?)(\d{1,2}[a-z]?)([.)]\h+)(\S.*)$/u';
        $key = static fn(string $rest): string => self::compact(mb_substr(self::plain($rest), 0, 40));
        // Numbers of the saved tasks, found by the beginning of their wording.
        $numbers = [];
        foreach ($elements as $element) {
            foreach ($element['kind'] === 'text' ? preg_split('/\R/u', $element['text']) ?: [] : [] as $line) {
                if (preg_match($taskPattern, $line, $task) && mb_strlen($key($task[4])) >= 10) {
                    $numbers[$key($task[4])] ??= $task[2];
                }
            }
        }
        // Tasks the page keeps unchanged; new text must not repeat them.
        $seen = [];
        foreach (self::usedIds($blocks) as $id => $true) {
            foreach (preg_split('/\R/u', $elements[$id]['text']) ?: [] as $line) {
                if (preg_match($taskPattern, $line, $task)) {
                    $seen[$key($task[4])] = true;
                }
            }
        }
        foreach ($blocks as $index => &$block) {
            if ($block['type'] !== 'text') {
                continue;
            }
            $lines = [];
            foreach (preg_split('/\R/u', $block['text']) ?: [] as $line) {
                if (preg_match($taskPattern, $line, $task) && mb_strlen($key($task[4])) >= 10) {
                    $taskKey = $key($task[4]);
                    if (isset($seen[$taskKey])) {
                        $notes[] = ilLearningPageAssistantPlugin::text('opt_task_duplicate', $numbers[$taskKey] ?? $task[2]);
                        continue;
                    }
                    $seen[$taskKey] = true;
                    if (isset($numbers[$taskKey]) && $numbers[$taskKey] !== $task[2]) {
                        $notes[] = ilLearningPageAssistantPlugin::text('opt_task_number', $numbers[$taskKey]);
                        $line = $task[1] . $numbers[$taskKey] . $task[3] . $task[4];
                    }
                }
                $lines[] = $line;
            }
            $block['text'] = trim(implode("\n", $lines));
            if ($block['text'] === '') {
                unset($blocks[$index]);
            }
        }
        unset($block);
        $blocks = array_values($blocks);
        // Materials: from a line "M1 …" up to the next heading, task, question or transition.
        $protected = [];
        $inMaterial = false;
        foreach ($elements as $id => $element) {
            $first = trim((string) strtok($element['text'], "\n"));
            $title = $element['kind'] === 'text' && mb_strlen($first) <= 150 && preg_match('/^\h*M\h?\d{1,2}(?![\p{L}\d])/u', $first);
            if ($title) {
                $inMaterial = true;
                continue;
            }
            // A sub-heading inside the material (the title of an article) belongs to it; a section heading ends it.
            if (($element['heading'] > 0 && $element['heading'] < 3) || in_array($element['kind'], ['question', 'accordion'], true)
                || $element['style'] === 'Block' || ($element['kind'] === 'text' && preg_match($taskPattern, $first))) {
                $inMaterial = false;
                continue;
            }
            if ($inMaterial && $element['kind'] === 'text' && empty($element['suspect'])) {
                $words = array_unique(self::longWords($element['text']));
                if ($words) {
                    $protected[$id] = $words;
                }
            }
        }
        // A rewritten block that holds material gives way to the original elements it holds, in their order;
        // a block the AI merged from several material parts brings all of them back.
        $used = self::usedIds($blocks);
        $result = [];
        foreach ($blocks as $block) {
            // Transitions are the assistant's own text and never hold material.
            if ($block['type'] !== 'text' || $block['style'] === 'Block') {
                $result[] = $block;
                continue;
            }
            $present = array_flip(self::longWords($block['text']));
            $held = [];
            foreach ($protected as $id => $words) {
                if (isset($used[$id])) {
                    continue;
                }
                $share = count(array_filter($words, static fn(string $word): bool => isset($present[$word]))) / count($words);
                // A short part (a title, a byline) only counts in a block that is not much longer than itself.
                if ($share >= 0.6 && (count($words) >= 4 || count($present) <= 2 * count($words) + 2)) {
                    $held[] = $id;
                }
            }
            if (!$held) {
                $result[] = $block;
                continue;
            }
            foreach ($held as $id) {
                $used[$id] = true;
                $result[] = ['type' => 'keep', 'id' => $id];
                if ($elements[$id]['heading'] === 0 && mb_strlen($elements[$id]['text']) >= 40) {
                    $notes[] = ilLearningPageAssistantPlugin::text('opt_material_kept', mb_strimwidth(self::plain($elements[$id]['text']), 0, 70, '…'));
                }
            }
        }
        [$result, $taskNotes] = self::keepTasksWhole($result, $elements);
        return [$result, array_values(array_unique([...$notes, ...$taskNotes]))];
    }

    /**
     * Rule T6: the AI may reword a task, but neither put two tasks into one box nor cut one task into several boxes.
     * A new task box that holds most of the words of two or more tasks of the page gives way to those tasks; boxes
     * in a row that all come from the same task become one box again.
     */
    private static function keepTasksWhole(array $blocks, array $elements): array
    {
        $notes = [];
        $tasks = [];
        foreach ($elements as $id => $element) {
            $words = $element['style'] === 'Interaction' ? array_unique(self::longWords($element['text'])) : [];
            if (count($words) >= 3) {
                $tasks[$id] = $words;
            }
        }
        if (!$tasks) {
            return [$blocks, $notes];
        }
        $share = static function (array $words, array $present): float {
            return count(array_filter($words, static fn(string $word): bool => isset($present[$word]))) / count($words);
        };
        $used = self::usedIds($blocks);
        $result = [];
        $origin = [];
        foreach ($blocks as $block) {
            if ($block['type'] !== 'text' || $block['style'] !== 'Interaction') {
                $result[] = $block;
                $origin[] = null;
                continue;
            }
            $present = array_flip(self::longWords($block['text']));
            $held = array_keys(array_filter($tasks, static fn(array $words, string $id): bool
                => !isset($used[$id]) && $share($words, $present) >= 0.6, ARRAY_FILTER_USE_BOTH));
            // A copy of a task that the answer already keeps goes.
            $own = array_keys($present);
            foreach ($own ? $tasks : [] as $id => $words) {
                if (isset($used[$id]) && $share($words, $present) >= 0.8 && $share($own, array_flip($words)) >= 0.8) {
                    $notes[] = ilLearningPageAssistantPlugin::text('opt_task_copy');
                    continue 2;
                }
            }
            // A task box with a table or picture written out as text: the box itself is kept instead.
            $boxes = array_values(array_filter($held, static fn(string $id): bool => $elements[$id]['kind'] === 'other'));
            if (count($held) === 1 && $boxes) {
                $used[$boxes[0]] = true;
                $result[] = ['type' => 'keep', 'id' => $boxes[0]];
                $origin[] = null;
                continue;
            }
            if (count($held) >= 2) {
                foreach ($held as $id) {
                    $used[$id] = true;
                    $result[] = ['type' => 'keep', 'id' => $id];
                    $origin[] = null;
                }
                $notes[] = ilLearningPageAssistantPlugin::text('opt_task_kept');
                continue;
            }
            // The task this box comes from: the one that holds most of the box's words.
            $own = array_keys($present);
            $from = null;
            $best = 0.7;
            foreach ($own ? $tasks : [] as $id => $words) {
                $value = $share($own, array_flip($words));
                if ($value >= $best) {
                    [$from, $best] = [$id, $value];
                }
            }
            $last = array_key_last($result);
            if ($from !== null && $last !== null && $origin[$last] === $from) {
                $result[$last]['text'] .= "\n" . $block['text'];
                continue;
            }
            $result[] = $block;
            $origin[] = $from;
        }
        return [$result, $notes];
    }

    /**
     * For building blocks: only the new questions, accordions and the block's own additions stay; text the AI rewrote
     * on the way is dropped, so the original element comes back unchanged. With "tasks as questions" the rest of an
     * element that held a task may stay, if it is taken from the element word for word.
     */
    public static function onlyAdditions(array $blocks, array $elements, string $perspective): array
    {
        if ($perspective === 'block_checklist') {
            $kept = array_map(static fn(string $id): array => ['type' => 'keep', 'id' => $id], array_keys($elements));
            $checklists = array_filter($blocks, static fn(array $block): bool => $block['type'] === 'checklist');
            $title = self::compact(ilLearningPageAssistantPlugin::text('ws_block_checklist'));
            foreach ($elements as $element) {
                if (($element['heading'] ?? 0) > 0 && self::compact($element['text']) === $title) {
                    return $kept;
                }
            }
            return [...$kept, ...array_slice($checklists, 0, 1)];
        }
        $original = array_map(static fn(array $element): string => self::compact($element['text']), $elements);
        $taskOf = self::taskParts($elements);
        $pageTasks = array_flip(array_values($taskOf));
        $asQuestion = self::questionTasks($blocks, $elements);
        $blocks = array_values(array_filter($blocks, static function (array $block) use ($perspective, $taskOf, $pageTasks, $asQuestion): bool {
            // Tasks as questions: a task the AI turned into a question goes, with its answer lines and solution,
            // even if the AI also kept it.
            if ($perspective === 'block_tasks') {
                return !($block['type'] === 'keep' && isset($asQuestion[$taskOf[$block['id']] ?? '']));
            }
            return true;
        }));
        // Every other block adds questions of its own; a task number in front would make it look like the task itself.
        if ($perspective !== 'block_tasks') {
            foreach ($blocks as &$block) {
                if ($block['type'] === 'question' && preg_match('/^\h*(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?(\d{1,2}[a-z]?)[.):]\h+/u', $block['question'], $match)
                    && isset($pageTasks[$match[1]])) {
                    $block['question'] = mb_substr($block['question'], mb_strlen($match[0]));
                }
            }
            unset($block);
        }
        return array_values(array_filter($blocks, static function (array $block) use ($perspective, $original): bool {
            if (in_array($block['type'], ['keep', 'question', 'accordion', 'solution'], true)) {
                return true;
            }
            if ($block['type'] === 'heading') {
                // "Selbsttest:" alone, without a topic, is an empty heading.
                return $block['level'] >= 3 && preg_match('/^Selbsttest\b\h*:?\h*[^\s:]/iu', $block['text']) === 1;
            }
            if ($block['type'] !== 'text') {
                return false;
            }
            if ($perspective === 'block_starter') {
                return preg_match('/^Einstieg\b/iu', $block['text']) === 1;
            }
            if ($perspective === 'block_challenge') {
                return preg_match('/^Zusatzaufgabe\b/iu', $block['text']) === 1;
            }
            if ($perspective === 'block_tasks') {
                $text = self::compact($block['text']);
                return $text !== '' && (bool) array_filter($original, static fn(string $value): bool => str_contains($value, $text));
            }
            return false;
        }));
    }

    /**
     * The additional task for fast learners and its expectation accordion go to the end of the page; only
     * flashcards and glossary (new or kept) stay behind them.
     */
    public static function placeChallenge(array $blocks, array $elements): array
    {
        $moved = [];
        $rest = [];
        foreach ($blocks as $index => $block) {
            $previous = $blocks[$index - 1] ?? null;
            if (($block['type'] === 'text' && preg_match('/^Zusatzaufgabe\b/iu', (string) $block['text']))
                || ($block['type'] === 'accordion' && $previous !== null && $previous['type'] === 'text'
                    && preg_match('/^Zusatzaufgabe\b/iu', (string) $previous['text']))) {
                $moved[] = $block;
                continue;
            }
            $rest[] = $block;
        }
        if (!$moved) {
            return $blocks;
        }
        $isTail = static function (array $block) use ($elements): bool {
            $title = $block['type'] === 'accordion' ? (string) $block['title']
                : ($block['type'] === 'keep' ? (string) ($elements[$block['id']]['text'] ?? '') : '');
            return in_array($block['type'], ['accordion', 'keep'], true) && preg_match('/^\h*(?:Lernkarten|Glossar)\b/iu', $title) === 1;
        };
        $position = count($rest);
        while ($position > 0 && $isTail($rest[$position - 1])) {
            $position--;
        }
        array_splice($rest, $position, 0, $moved);
        return $rest;
    }

    /**
     * An entry of a numbered list ("2. Zweites Verfahren, kurz benannt") is no box of its own: a list
     * cut into single highlighted blocks reads as unrelated notes. Such a block goes back to the original paragraph
     * when the page has it word for word, otherwise it stays as plain text.
     */
    public static function plainListEntries(array $blocks, array $elements): array
    {
        $byText = [];
        foreach ($elements as $id => $element) {
            $byText[trim(preg_replace('/\s+/u', ' ', (string) $element['text']) ?? '')] ??= $id;
        }
        $used = [];
        foreach ($blocks as $block) {
            if ($block['type'] === 'keep') {
                $used[$block['id']] = true;
            }
        }
        foreach ($blocks as $index => $block) {
            $text = trim(preg_replace('/\s+/u', ' ', (string) ($block['text'] ?? '')) ?? '');
            if ($block['type'] !== 'text' || ($block['style'] ?? '') === '' || ($block['style'] ?? '') === 'Block'
                || !preg_match('/^\d{1,2}[.)]\h+\S/u', $text) || preg_match('/[.!?:]$/u', $text) || preg_match_all('/\S+/u', $text) > 14) {
                continue;
            }
            $id = $byText[$text] ?? null;
            if ($id !== null && !isset($used[$id])) {
                $blocks[$index] = ['type' => 'keep', 'id' => $id];
                $used[$id] = true;
            } else {
                $blocks[$index]['style'] = '';
            }
        }
        return $blocks;
    }

    /**
     * The base perspectives (own, colleague, learner, automatic mode) restructure the page; tips, self-tests and
     * other interactive additions are the building blocks' work. New questions go, and so does a new accordion
     * whose content is not taken from the page (an accordion holding an existing solution stays), together with
     * a heading that only announced what was removed.
     */
    public static function overviewNotes(array $blocks): array
    {
        foreach ($blocks as $block) {
            if (($block['callout'] ?? $block['style'] ?? '') === 'Information'
                && preg_match('/^\h*' . ilLearningPageAssistantVocabulary::pattern('learning_objective_labels') . '\h*:\h*\S/imu', $block['text'] ?? '') === 1) {
                return [];
            }
        }
        return [ilLearningPageAssistantPlugin::text('optimization_learning_objective_missing')];
    }

    /**
     * The situation of a worksheet stays as it is on the worksheet: the paragraphs below a heading such as
     * "Handlungssituation" (vocab_situation_headings) up to the next heading keep their wording and stand as plain
     * paragraphs, as on the worksheet pattern page. The AI may only lay them out. In detail:
     * - A paragraph that the AI rewrote (more than a few words changed, see sameWording) gets its original text back,
     *   so that a perspective or a prompt such as "Überleitungen und persönliche Ansprache" does not reword the
     *   situation; corrections of single words (spelling) stay.
     * - No box: a paragraph of the situation never goes into "Hinweis", "Arbeitsauftrag" or the indented box "Block"
     *   (which is reserved for new transitions). Only a quoted e-mail or letter (see looksLikeMail) stands in the
     *   box "Zitat", as on the worksheet; it also gets it back where an earlier step took it away.
     * - A new transition (text that is not on the worksheet) may stay in "Block".
     * Returns the blocks and how many paragraphs were set back.
     */
    public static function keepSituation(array $blocks, array $elements): array
    {
        $pattern = '/^\h*' . ilLearningPageAssistantVocabulary::pattern('situation_headings') . '\b/iu';
        // The paragraphs of the situation on the page as it is now: the original wording.
        $originals = [];
        $inSituation = false;
        foreach ($elements as $id => $element) {
            if ((int) $element['heading'] > 0) {
                $inSituation = preg_match($pattern, self::plain($element['text'])) === 1;
                continue;
            }
            if ($inSituation && $element['kind'] === 'text' && trim($element['text']) !== '') {
                $originals[$id] = $element;
            }
        }
        $headingText = static function (array $block) use ($elements): ?string {
            if ($block['type'] === 'heading') {
                return (string) $block['text'];
            }
            if ($block['type'] === 'keep' && (int) ($elements[$block['id']]['heading'] ?? 0) > 0) {
                return (string) $elements[$block['id']]['text'];
            }
            return null;
        };
        // The original paragraph a block of the AI stands for: the one with most of its words (at least half).
        $original = static function (string $text) use ($originals): ?array {
            $best = null;
            $bestShare = 0.5;
            foreach ($originals as $element) {
                $share = self::wordShare($text, $element['text']);
                if ($share >= $bestShare) {
                    $best = $element;
                    $bestShare = $share;
                }
            }
            return $best;
        };
        $inSituation = false;
        $reset = 0;
        foreach ($blocks as $index => $block) {
            $heading = $headingText($block);
            if ($heading !== null) {
                $inSituation = preg_match($pattern, self::plain($heading)) === 1;
                continue;
            }
            if (!$inSituation) {
                continue;
            }
            if ($block['type'] === 'keep') {
                $element = $elements[$block['id']] ?? null;
                if ($element === null || $element['kind'] !== 'text' || (int) $element['heading'] > 0) {
                    continue;
                }
                $style = self::looksLikeMail($element['text']) ? 'Citation' : '';
                if ($element['style'] !== $style) {
                    $blocks[$index] = ['type' => 'text', 'style' => $style, 'text' => $element['text']];
                    $reset++;
                }
                continue;
            }
            if ($block['type'] !== 'text') {
                continue;
            }
            $source = $original($block['text']);
            if ($source === null) {
                // New text, such as a transition: never in a box other than the soft "Block".
                if (!in_array($block['style'] ?? '', ['', 'Block'], true)) {
                    $blocks[$index]['style'] = '';
                    $reset++;
                }
                continue;
            }
            $text = self::sameWording($block['text'], $source['text']) ? $block['text'] : $source['text'];
            $style = self::looksLikeMail($text) ? 'Citation' : '';
            if ($text !== $block['text'] || ($block['style'] ?? '') !== $style) {
                $blocks[$index]['text'] = $text;
                $blocks[$index]['style'] = $style;
                $reset++;
            }
        }
        return [$blocks, $reset];
    }

    /**
     * A quoted e-mail or letter that stands as one run of text gets the lines of an e-mail, without any word being
     * changed: the header lines (vocab_mail_header_labels: Von, Datum, An, Betreff …) each on a line of their own,
     * the salutation (vocab_mail_salutations) on its own line after an empty one, the closing
     * (vocab_mail_closings) after an empty line and the name below it. Text that already has lines, or that the AI
     * laid out with the same words, stays as it is. Applies to every block of the draft, inside and outside the
     * situation; returns the blocks and how many were laid out.
     */
    public static function layOutMails(array $blocks, array $elements): array
    {
        $count = 0;
        foreach ($blocks as $index => $block) {
            $text = $block['type'] === 'keep' ? (string) ($elements[$block['id']]['text'] ?? '') : (string) ($block['text'] ?? '');
            if (!in_array($block['type'], ['keep', 'text'], true) || str_contains(trim($text), "\n") || !self::looksLikeMail($text)) {
                continue;
            }
            if ($block['type'] === 'keep') {
                $element = $elements[$block['id']];
                if ($element['kind'] !== 'text' || (int) $element['heading'] > 0) {
                    continue;
                }
                $block = ['type' => 'text', 'style' => $element['style'] === '' ? 'Citation' : $element['style'], 'text' => $text];
            }
            $block['text'] = self::mailLayout($text);
            $blocks[$index] = $block;
            $count++;
        }
        return [$blocks, $count];
    }

    /**
     * A paragraph of the draft that stands twice (the AI kept it and wrote it once more, or moved a task and kept
     * the original as well) stands once: the first one stays. Paragraphs that the page itself has twice stay twice.
     * Short lines (up to 25 characters, such as "Aufgaben:") are not counted. Returns the blocks and how many went.
     */
    public static function dropDuplicateParagraphs(array $blocks, array $elements): array
    {
        $key = static fn(string $text): string => self::compact(str_replace(['[str]', '[/str]', '**'], '', $text));
        $onPage = [];
        foreach ($elements as $element) {
            if ($element['kind'] === 'text') {
                $onPage[$key($element['text'])] = ($onPage[$key($element['text'])] ?? 0) + 1;
            }
        }
        $seen = [];
        $dropped = 0;
        foreach ($blocks as $index => $block) {
            $text = $block['type'] === 'keep' ? (($elements[$block['id']]['kind'] ?? '') === 'text' ? $elements[$block['id']]['text'] : '')
                : ($block['type'] === 'text' ? (string) $block['text'] : '');
            $compact = $key($text);
            if (mb_strlen($compact) <= 25 || (int) ($elements[$block['id'] ?? '']['heading'] ?? 0) > 0) {
                continue;
            }
            $seen[$compact] = ($seen[$compact] ?? 0) + 1;
            if ($seen[$compact] > max(1, $onPage[$compact] ?? 0)) {
                unset($blocks[$index]);
                $dropped++;
            }
        }
        return [array_values($blocks), $dropped];
    }

    /**
     * The numbered tasks of one list stand alike: when some of "1. … 2. … 3. …" are in the task box (Interaction)
     * and the others are plain paragraphs, the plain ones go into the task box as well (as on the worksheet pattern
     * page). A task is a numbered line that asks for something: a verb with the formal or informal address
     * (vocab_address_words) or a task verb (vocab_task_verb_stems, vocab_task_verbs_imperative). Transitions and
     * other paragraphs between the tasks do not break the list; a heading does. Returns the blocks and how many
     * tasks went into the box.
     */
    public static function alignTaskBoxes(array $blocks, array $elements): array
    {
        $address = ilLearningPageAssistantVocabulary::pattern('address_words');
        $verbs = ilLearningPageAssistantVocabulary::pattern('task_verb_stems') . '|' . ilLearningPageAssistantVocabulary::pattern('task_verbs_imperative');
        $task = static function (array $block) use ($elements, $address, $verbs): ?array {
            if ($block['type'] === 'keep') {
                $element = $elements[$block['id']] ?? null;
                if ($element === null || $element['kind'] !== 'text' || (int) $element['heading'] > 0 || str_contains(trim($element['text']), "\n")) {
                    return null;
                }
                [$text, $style] = [$element['text'], $element['style']];
            } elseif ($block['type'] === 'text') {
                [$text, $style] = [(string) $block['text'], (string) ($block['style'] ?? '')];
            } else {
                return null;
            }
            $plain = ltrim(str_replace(['[str]', '[/str]', '**'], '', $text));
            if (!preg_match('/^(\d{1,2})[.)]\h+(?:\p{Lu}\p{L}+\h+(?:' . $address . ')\b|(?:' . $verbs . '))/iu', $plain, $match)) {
                return null;
            }
            return ['number' => (int) $match[1], 'style' => $style, 'text' => $text];
        };
        $runs = [];
        $run = [];
        $last = 0;
        foreach ($blocks as $index => $block) {
            $isHeading = $block['type'] === 'heading' || ($block['type'] === 'keep' && (int) ($elements[$block['id']]['heading'] ?? 0) > 0);
            $found = $isHeading ? null : $task($block);
            if ($isHeading || ($found !== null && $found['number'] !== $last + 1)) {
                $runs[] = $run;
                $run = [];
                $last = 0;
            }
            if ($found !== null && $found['number'] === $last + 1) {
                $run[$index] = $found;
                $last = $found['number'];
            }
        }
        $runs[] = $run;
        $boxed = 0;
        foreach ($runs as $run) {
            $styles = array_unique(array_column($run, 'style'));
            if (count($run) < 2 || !in_array('Interaction', $styles, true) || !in_array('', $styles, true)) {
                continue;
            }
            foreach ($run as $index => $found) {
                if ($found['style'] === '') {
                    $blocks[$index] = ['type' => 'text', 'style' => 'Interaction', 'text' => $found['text']];
                    $boxed++;
                }
            }
        }
        return [$blocks, $boxed];
    }

    /**
     * The headings of the page (from $elements) or of a reference page ($reference, such as the page right after its
     * import) as references for restoreHeadings(): text, level, the id of the element on the page (or null) and the
     * text of the element after the heading.
     */
    public static function headingReferences(array $elements, bool $onPage = true): array
    {
        $references = [];
        $list = array_values($elements);
        foreach ($list as $index => $element) {
            if ($element['kind'] !== 'text' || (int) $element['heading'] === 0 || !empty($element['suspect']) || trim($element['text']) === '') {
                continue;
            }
            $references[] = ['text' => self::plain($element['text']), 'level' => (int) $element['heading'],
                'id' => $onPage ? $element['id'] : null, 'next' => self::plain((string) ($list[$index + 1]['text'] ?? ''))];
        }
        return $references;
    }

    /**
     * Headings stay headings. When the AI put headings of the page into a text block or box ("1 Before you watch",
     * "3 After you watch" as lines of one task box), the block is split there: the heading stands as a heading again
     * and the text before and after it stays in its box, so that every task gets its heading and a box of its own.
     * A numbered heading of a task that the AI dropped ("2 While you watch") comes back right before the line that
     * followed it on the page (such as "a) …"), as long as no heading or line with the same number stands for it.
     * $references comes from headingReferences(); with references of the page after its import (Feinschliff), the
     * headings of the original come back the same way. Returns the blocks and how many headings came back.
     */
    public static function restoreHeadings(array $blocks, array $elements, array $references): array
    {
        $key = static fn(string $text): string => self::compact(str_replace(['[str]', '[/str]', '**'], '', $text));
        // The draft as a run of units: whole blocks, and the single lines of text blocks.
        // A kept box of the page with several lines counts as a text block in its style; it stays a kept box when
        // none of its lines changes (see the end).
        $units = [];
        $protos = [];
        $lineCount = [];
        foreach ($blocks as $group => $block) {
            $element = $block['type'] === 'keep' ? ($elements[$block['id']] ?? null) : null;
            if ($element !== null && $element['kind'] === 'text' && (int) $element['heading'] === 0 && str_contains(trim($element['text']), "\n")) {
                $protos[$group] = ['type' => 'text', 'style' => $element['style'], 'text' => $element['text']];
            } elseif ($block['type'] === 'text' && is_string($block['text'] ?? null)) {
                $protos[$group] = $block;
            }
            if (isset($protos[$group])) {
                $lines = explode("\n", $protos[$group]['text']);
                $lineCount[$group] = count($lines);
                foreach ($lines as $line) {
                    $units[] = ['line' => $line, 'group' => $group];
                }
            } else {
                $units[] = ['block' => $block];
            }
        }
        $headingText = static function (array $unit) use ($elements): ?string {
            $block = $unit['block'] ?? null;
            if ($block === null) {
                return null;
            }
            if ($block['type'] === 'heading') {
                return (string) $block['text'];
            }
            return $block['type'] === 'keep' && (int) ($elements[$block['id']]['heading'] ?? 0) > 0 ? (string) $elements[$block['id']]['text'] : null;
        };
        $number = static fn(string $text): ?string
            => preg_match('/^\h*(?:\p{L}+\h+)?(\d{1,2})(?:[.):]|\h)/u', self::plain($text), $match) ? $match[1] : null;
        $restored = 0;
        $cursor = 0;
        foreach ($references as $reference) {
            $wanted = $key($reference['text']);
            if ($wanted === '') {
                continue;
            }
            $headingUnit = $reference['id'] !== null && !isset($elements[$reference['id']]) ? null
                : ['block' => $reference['id'] !== null ? ['type' => 'keep', 'id' => $reference['id']]
                    : ['type' => 'heading', 'level' => max(1, min(3, $reference['level'])), 'text' => $reference['text']]];
            // Already a heading of the draft: nothing to do, the search for the next one goes on from here.
            $found = null;
            foreach ($units as $index => $unit) {
                if (($text = $headingText($unit)) !== null && $key($text) === $wanted) {
                    $found = $index;
                    break;
                }
            }
            if ($found !== null) {
                $cursor = max($cursor, $found);
                continue;
            }
            // A line of a text block that is the heading: it becomes the heading again.
            foreach ($units as $index => $unit) {
                if ($index >= $cursor && isset($unit['line']) && $key($unit['line']) === $wanted && $headingUnit !== null) {
                    $units[$index] = $headingUnit;
                    $cursor = $index;
                    $restored++;
                    continue 2;
                }
            }
            // A numbered heading that is gone: back before the line that followed it, unless its number stands
            // elsewhere with most of its words (the AI reworded the heading).
            $taskNumber = $number($reference['text']);
            if ($taskNumber === null || $headingUnit === null || trim($reference['next']) === '') {
                continue;
            }
            foreach ($units as $unit) {
                $text = $headingText($unit) ?? ($unit['line'] ?? '');
                if ($number($text) === $taskNumber && self::wordShare($reference['text'], $text) >= 0.5) {
                    continue 2;
                }
            }
            $next = self::plain($reference['next']);
            $label = preg_match('/^\h*([a-z]\)|\d{1,2}[.)])/u', $next, $match) ? $match[1] : null;
            foreach ($units as $index => $unit) {
                if ($index < $cursor || !isset($unit['line']) || trim($unit['line']) === '') {
                    continue;
                }
                $line = self::plain($unit['line']);
                similar_text($key($line), $key($next), $percent);
                if (($label !== null && str_starts_with(ltrim($line), $label)) || $percent >= 60) {
                    array_splice($units, $index, 0, [$headingUnit]);
                    $cursor = $index;
                    $restored++;
                    break;
                }
            }
        }
        if ($restored === 0) {
            return [$blocks, 0];
        }
        // Back to blocks: the lines of one block that stand together form a text block again, in the style the AI gave.
        $result = [];
        $lines = [];
        $flush = static function () use (&$lines, &$result, $blocks, $protos, $lineCount): void {
            if ($lines) {
                $text = trim(implode("\n", $lines['text']), "\n");
                if (count($lines['text']) === $lineCount[$lines['group']]) {
                    // The block is whole: it stays as it was (a kept box stays kept).
                    $result[] = $blocks[$lines['group']];
                } elseif (trim($text) !== '') {
                    $result[] = ['text' => $text] + $protos[$lines['group']];
                }
            }
            $lines = [];
        };
        foreach ($units as $unit) {
            if (isset($unit['line'])) {
                if ($lines && $lines['group'] !== $unit['group']) {
                    $flush();
                }
                $lines['group'] = $unit['group'];
                $lines['text'][] = $unit['line'];
            } else {
                $flush();
                $result[] = $unit['block'];
            }
        }
        $flush();
        return [$result, $restored];
    }

    /**
     * Things on the page that do not fit together, found by the plugin itself, as notes for the AI (Feinschliff) and
     * for the teacher: placeholders "…" that are still empty, writing lines of the paper ("____"), task numbers with
     * a gap ("1", "3" without "2"), task headings of which some are headings and others plain text, and part labels
     * of the solutions ("c)") that no task of the page has. $solutionPart: the XML of the solution part, if any.
     * @return list<string>
     */
    public static function consistencyFindings(array $elements, array $solutionPart = []): array
    {
        $findings = [];
        $heading = '';
        $taskNumbers = [];
        $taskForms = [];
        $letters = [];
        foreach ($elements as $element) {
            if ($element['kind'] !== 'text') {
                continue;
            }
            $text = self::plain($element['text']);
            if ((int) $element['heading'] > 0) {
                $heading = $text;
            }
            if (in_array(trim($text), ['…', '...'], true)) {
                $findings[] = ilLearningPageAssistantPlugin::text('consistency_placeholder', $heading);
            }
            if (preg_match('/_{6,}/u', $text)) {
                $findings[] = ilLearningPageAssistantPlugin::text('consistency_writing_lines', mb_strimwidth(trim((string) preg_replace('/_{2,}/u', '', $text)), 0, 60, '…'));
            }
            // Line by line (plain() would join the lines of a box into one).
            foreach (array_map(self::plain(...), explode("\n", $element['text'])) as $line) {
                // A task heading: a number and words, without the dot of a numbered list ("1 Before you watch", "Aufgabe 2").
                if (preg_match('/^\h*(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h+)?(\d{1,2})(?::|\h)\h*\p{L}/iu', $line, $match)
                    && mb_strlen(trim($line)) <= 50 && !preg_match('/[.,;]\h*$/u', $line)) {
                    $taskNumbers[(int) $match[1]] = true;
                    $taskForms[(int) $element['heading'] > 0 ? 'heading' : 'text'][] = trim($line);
                }
                if (preg_match('/^\h*([a-z])\)/u', $line, $match)) {
                    $letters[$match[1]] = true;
                }
            }
        }
        if ($taskNumbers) {
            $missing = array_diff(range(1, max(array_keys($taskNumbers))), array_keys($taskNumbers));
            if ($missing) {
                $findings[] = ilLearningPageAssistantPlugin::text('consistency_number_gap', implode(', ', $missing), implode(', ', array_keys($taskNumbers)));
            }
        }
        if (count($taskForms) === 2) {
            $findings[] = ilLearningPageAssistantPlugin::text('consistency_task_forms', implode(' | ', $taskForms['heading']), implode(' | ', $taskForms['text']));
        }
        // Part labels of the solutions that no task has.
        $solutionLetters = [];
        foreach ($solutionPart as $xml) {
            preg_match_all('/(?:^|>|\n)\h*([a-z])\)/u', (string) $xml, $match);
            foreach ($match[1] as $letter) {
                $solutionLetters[$letter] = true;
            }
        }
        $unknown = array_keys(array_diff_key($solutionLetters, $letters));
        if ($unknown) {
            $findings[] = ilLearningPageAssistantPlugin::text('consistency_solution_labels', implode(', ', array_map(static fn(string $l): string => $l . ')', $unknown)));
        }
        return $findings;
    }

    /**
     * The outline of a page for the comparison with the original: its headings and the first words of the lines that
     * begin with a number or a letter, in order ("H2: 2 While you watch", "a) (00:00-03:08) Correct …").
     * @return list<string>
     */
    public static function outline(array $elements): array
    {
        $outline = [];
        foreach ($elements as $element) {
            if ($element['kind'] !== 'text') {
                continue;
            }
            $text = self::plain($element['text']);
            if ((int) $element['heading'] > 0) {
                $outline[] = 'H' . (int) $element['heading'] . ': ' . mb_strimwidth($text, 0, 80, '…');
                continue;
            }
            foreach (array_map(self::plain(...), explode("\n", $element['text'])) as $line) {
                if (preg_match('/^\h*(?:\d{1,2}[.)]?|[a-z]\))\h/u', $line)) {
                    $outline[] = mb_strimwidth(trim($line), 0, 60, '…');
                }
            }
        }
        return array_slice($outline, 0, 80);
    }

    /**
     * The learning field and learning situation that the import put into the head box ("Lernfeld 5, Lernsituation
     * 4a", see import_head_unit, import_head_field, import_head_situation) stay on the page: an optimization that
     * rewrote the box without this line gets it back at the end of the box, or, if the box went, as a box
     * "Information" of its own where the box stood. Returns the blocks and how many lines came back.
     */
    public static function keepHeadDesignation(array $blocks, array $elements): array
    {
        // The written-out designations of the import, in the language of the page, as patterns.
        $patterns = [];
        foreach (['import_head_unit', 'import_head_field', 'import_head_situation'] as $key) {
            $patterns[] = str_replace(preg_quote('%s', '/'), '\S{1,6}', preg_quote(ilLearningPageAssistantPlugin::text($key), '/'));
        }
        $designation = '/^\h*(?:' . implode('|', $patterns) . ')\h*$/u';
        $restored = 0;
        foreach ($elements as $id => $element) {
            if ($element['kind'] !== 'text') {
                continue;
            }
            foreach (explode("\n", $element['text']) as $line) {
                $line = trim(self::plain($line));
                if ($line === '' || preg_match($designation, $line) !== 1
                    || str_contains(self::compact(self::pageText($blocks, $elements)), self::compact($line))) {
                    continue;
                }
                // The block that now stands for the element: a rewritten text of it gets the line at its end.
                $holder = null;
                foreach ($blocks as $index => $block) {
                    if (in_array($id, self::coveredIds($block, $elements), true)) {
                        $holder = $index;
                        break;
                    }
                }
                if ($holder !== null && $blocks[$holder]['type'] === 'text') {
                    $blocks[$holder]['text'] = rtrim((string) $blocks[$holder]['text']) . "\n" . $line;
                } else {
                    // Otherwise a box of its own, right before the first block after the place the element had.
                    $order = array_flip(array_keys($elements));
                    $position = 0;
                    foreach ($blocks as $index => $block) {
                        foreach (self::coveredIds($block, $elements) as $other) {
                            if ($order[$other] < $order[$id]) {
                                $position = max($position, $index + 1);
                            }
                        }
                    }
                    $next = $blocks[$holder ?? $position] ?? null;
                    if ($holder === null && ($next['type'] ?? '') === 'text' && ($next['style'] ?? '') === 'Information') {
                        // The box "Information" the AI wrote in that place gets the line at its end.
                        $blocks[$position]['text'] = rtrim((string) $next['text']) . "\n" . $line;
                    } else {
                        array_splice($blocks, $holder ?? $position, 0, [['type' => 'text', 'style' => 'Information', 'text' => $line]]);
                    }
                }
                $restored++;
            }
        }
        return [array_values($blocks), $restored];
    }

    /**
     * Boxes without content (a box of the pattern page that the AI left empty, such as an empty task box below
     * "Arbeitsauftrag") are taken off the page: on the page they are only an empty frame. Returns how many went.
     */
    public static function dropEmptyBoxes(DOMDocument $document): int
    {
        $xpath = new DOMXPath($document);
        $dropped = 0;
        foreach (iterator_to_array($xpath->query('//PageContent[Section]')) as $content) {
            $section = $xpath->query('./Section', $content)->item(0);
            if (trim($section->textContent) === ''
                && $xpath->query('.//MediaObject|.//Question|.//Plugged|.//InteractiveImage|.//Map|.//FileList|.//Table', $section)->length === 0) {
                $content->parentNode->removeChild($content);
                $dropped++;
            }
        }
        return $dropped;
    }

    /**
     * Whether a text is a quoted e-mail or letter: two or more header lines ("Von:", "Betreff:" …), or a salutation
     * at the start of a line or after the header together with a closing formula.
     */
    public static function looksLikeMail(string $text): bool
    {
        $plain = str_replace(['[str]', '[/str]', '**'], '', $text);
        $headers = preg_match_all('/(?:^|\s)' . ilLearningPageAssistantVocabulary::pattern('mail_header_labels') . '\h*:/u', $plain);
        $salutation = preg_match('/(?:^|[\s:])' . ilLearningPageAssistantVocabulary::pattern('mail_salutations') . '\b[^,\n]{0,60},/u', $plain) === 1;
        $closing = preg_match('/' . ilLearningPageAssistantVocabulary::pattern('mail_closings') . '/u', $plain) === 1;
        return $headers >= 2 || ($salutation && $closing);
    }

    /** The lines of an e-mail or letter (see layOutMails); only line breaks are added, every word stays. */
    public static function mailLayout(string $text): string
    {
        $text = self::plain($text);
        $headers = ilLearningPageAssistantVocabulary::pattern('mail_header_labels');
        $salutations = ilLearningPageAssistantVocabulary::pattern('mail_salutations');
        $closings = ilLearningPageAssistantVocabulary::pattern('mail_closings');
        // Each header line begins a line ("**Von:**" keeps its bold mark in front of it).
        $text = (string) preg_replace('/\h+(?=(?:\*\*|\[str\])?' . $headers . '\h*(?:\*\*|\[\/str\])?\h*:)/u', "\n", $text);
        // The salutation: an empty line before it, its line ends with its comma.
        $text = (string) preg_replace('/\h+(' . $salutations . '\b[^,\n]{0,60},)\h*/u', "\n\n$1\n", $text, 1);
        // The closing: an empty line before it, the name on the next line.
        $text = (string) preg_replace('/\h+(' . $closings . ')([.,!]?)\h+/u', "\n\n$1$2\n", $text, 1);
        return trim($text);
    }

    /** Share of the words of $text (three letters or more) that $other has, counted with repetition. */
    private static function wordShare(string $text, string $other): float
    {
        $words = self::wordList($text);
        if (!$words) {
            return 0.0;
        }
        $available = array_count_values(self::wordList($other));
        $found = 0;
        foreach ($words as $word) {
            if (($available[$word] ?? 0) > 0) {
                $available[$word]--;
                $found++;
            }
        }
        return $found / count($words);
    }

    /** @return list<string> */
    private static function wordList(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower(str_replace(['[str]', '[/str]'], ' ', $text)), $match);
        return $match[0];
    }

    /**
     * Whether a paragraph keeps its wording: at most a few single words changed (spelling, one at a time), nothing
     * added or taken away beyond that. Line breaks, spaces and bold marks do not count. A changed word only counts
     * as a correction when it is close to the word it replaces (a few letters apart, such as "Kundin" and "Kundinn");
     * another word ("erhält" instead of "empfängt") is a rewording.
     */
    private static function sameWording(string $text, string $original): bool
    {
        $originalWords = self::wordList($original);
        $textWords = self::wordList($text);
        $allowed = max(1, (int) floor(count($originalWords) / 15));
        // The words the AI added and the words it took away, counted with repetition.
        $added = self::wordsMissingIn($textWords, $originalWords);
        $removed = self::wordsMissingIn($originalWords, $textWords);
        if (count($added) > $allowed || count($removed) > $allowed) {
            return false;
        }
        // Every added word must be a spelling variant of one of the removed words.
        foreach ($added as $word) {
            $match = null;
            foreach ($removed as $key => $old) {
                $limit = max(1, intdiv(max(mb_strlen($word), mb_strlen($old)), 4));
                if (levenshtein($word, $old) <= $limit) {
                    $match = $key;
                    break;
                }
            }
            if ($match === null) {
                return false;
            }
            unset($removed[$match]);
        }
        return true;
    }

    /**
     * The words of $words that $other does not have, counted with repetition.
     * @param list<string> $words
     * @param list<string> $other
     * @return list<string>
     */
    private static function wordsMissingIn(array $words, array $other): array
    {
        $available = array_count_values($other);
        $missing = [];
        foreach ($words as $word) {
            if (($available[$word] ?? 0) > 0) {
                $available[$word]--;
            } else {
                $missing[] = $word;
            }
        }
        return $missing;
    }

    public static function deduplicateImportedTasks(array $blocks): array
    {
        $seen = [];
        return array_values(array_filter($blocks, static function (array $block) use (&$seen): bool {
            if (($block['callout'] ?? '') !== 'Interaction' || !empty($block['imageIds'])) {
                return true;
            }
            $key = self::taskTextKey($block['text']);
            // A short label such as "Aufgaben:" introduces each task anew; it is no repeated task.
            if (mb_strlen($key) <= 40 && str_ends_with($key, ':')) {
                return true;
            }
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
            return true;
        }));
    }

    public static function deduplicateProposedTasks(array $blocks, array $elements): array
    {
        $seen = [];
        foreach ($blocks as $block) {
            if ($block['type'] === 'keep') {
                $seen[self::taskTextKey($elements[$block['id']]['text'])] = true;
            }
        }
        return array_values(array_filter($blocks, static function (array $block) use (&$seen): bool {
            if ($block['type'] !== 'text' || $block['style'] !== 'Interaction') {
                return true;
            }
            $key = self::taskTextKey($block['text']);
            // A short label such as "Aufgaben:" introduces each task anew; it is no repeated task.
            if (mb_strlen($key) <= 40 && str_ends_with($key, ':')) {
                return true;
            }
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
            return true;
        }));
    }

    private static function taskTextKey(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
    }

    public static function onlyPageContent(array $blocks, array $elements, bool $fillMissing = false, bool $template = false): array
    {
        $present = [];
        foreach ($elements as $element) {
            foreach (self::wordPairs($element['text']) as $pair) {
                $present[$pair] = true;
            }
        }
        $invented = static function (array $block) use ($present): bool {
            if ($block['type'] === 'question') {
                return true;
            }
            if ($block['type'] !== 'accordion') {
                return false;
            }
            $pairs = self::wordPairs(implode(' ', array_map(static fn(array $item): string => $item['text'], $block['items'])));
            if (count($pairs) < 4) {
                return false;
            }
            $found = count(array_filter($pairs, static fn(string $pair): bool => isset($present[$pair])));
            return $found / count($pairs) < 0.5;
        };
        // Text blocks (rules H2a and H2b): a block that is mostly the page's own text is a rewording of it and must keep
        // its substance; any other new text may only be a short transition, never a new task, form, aim or hint.
        $originals = array_filter($elements, static fn(array $element): bool => in_array($element['kind'], ['text', 'other'], true) && $element['text'] !== '');
        $isCompletion = static fn(array $block): bool => $fillMissing && $block['type'] === 'text'
            && in_array($block['style'], ['Information', 'Interaction'], true);
        // "Musterseite anwenden" ($template) gives the page the frame of the worksheet pattern page: a head box of lines
        // such as "Lernziel: …" / "Sozialform: …" and boxes that only hold a placeholder ("…") under the headings of the
        // pattern ("Handlungssituation" …). They stay, so that "Fehlende Infos ergänzen" can fill them later; new content of
        // any other kind is still not allowed.
        $metaLabels = '(?:' . ilLearningPageAssistantVocabulary::pattern('learning_objective_labels') . '|'
            . ilLearningPageAssistantVocabulary::pattern('lesson_meta_labels') . ')';
        $isFrame = static fn(array $block): bool => $template && $block['type'] === 'text'
            && (preg_match('/\A(?:\h*' . $metaLabels . '\h*:[^\r\n]*(?:\R+|\z))+\z/iu', trim($block['text'])) === 1
                || preg_match('/\A[\s\p{Z}]*(?:…|\.{3})[\s\p{Z}]*\z/u', $block['text']) === 1);
        // The page's own lines, word for word: a short line such as "Aufgaben:" that the AI only put into a box is no
        // invention, even though it is too short for the word-pair check below.
        $ownLines = [];
        foreach ($originals as $element) {
            foreach (preg_split('/\R/u', $element['text']) ?: [] as $ownLine) {
                $ownLines[mb_strtolower(trim(preg_replace('/\s+/u', ' ', $ownLine) ?? $ownLine))] = true;
            }
        }
        $inventedText = static function (array $block) use ($present, $isCompletion, $isFrame, $ownLines): bool {
            if ($block['type'] !== 'text') {
                return false;
            }
            if ($isCompletion($block) || $isFrame($block)) {
                return false;
            }
            $blockLines = array_filter(array_map(static fn(string $value): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value)),
                preg_split('/\R/u', $block['text']) ?: []), static fn(string $value): bool => $value !== '');
            if ($blockLines && !array_diff_key(array_flip($blockLines), $ownLines)) {
                return false;
            }
            // A new overview block made only of lines such as "Lernziel: …", "Zeit: …" or "Sozialform: …"
            // (vocab_learning_objective_labels, vocab_lesson_meta_labels) is never added: the page stays true to its
            // source, and such boxes were unwanted even with values taken from the text. Only the teacher's explicit
            // choice to fill in missing parts adds them (see $isCompletion above). An overview of the source stays,
            // because repair() puts the original back.
            $labels = '(?:' . ilLearningPageAssistantVocabulary::pattern('learning_objective_labels') . '|'
                . ilLearningPageAssistantVocabulary::pattern('lesson_meta_labels') . ')';
            if (preg_match('/\A(?:\h*' . $labels . '\h*:[^\r\n]*(?:\R+|\z))+\z/iu', trim($block['text'])) === 1) {
                return true;
            }
            $pairs = self::wordPairs($block['text']);
            if (count($pairs) >= 3 && count(array_filter($pairs, static fn(string $pair): bool => isset($present[$pair]))) / count($pairs) >= 0.5) {
                return false;
            }
            $words = preg_match_all('/\S+/u', $block['text']);
            $sentences = preg_match_all('/[.!?](?:\s|$)/u', $block['text']);
            return $block['style'] === 'Interaction' || $words > 45 || $sentences > 2
                // Gaps to fill in, or labels of scaffolds such as "Tipp" (vocab_scaffold_labels), mark invented content.
                || preg_match('/…|\.{3}|_{3,}|^\s*' . ilLearningPageAssistantVocabulary::pattern('scaffold_labels') . '\b/u', $block['text']) === 1;
        };
        $result = [];
        $removed = 0;
        foreach ($blocks as $index => $block) {
            if ($invented($block) || $inventedText($block)) {
                $removed++;
                continue;
            }
            if ($block['type'] === 'text' && !$isCompletion($block) && self::overviewNotes([$block])) {
                $block['text'] = self::faithfulRewording($block['text'], $originals);
            }
            // A new heading followed only by removed additions (up to the next other block) goes with them. The title
            // of the page (level 1) stays: it heads the whole page, not the removed addition below it.
            if ($block['type'] === 'heading' && (int) ($block['level'] ?? 0) > 1) {
                $next = $index + 1;
                $dropped = 0;
                while (isset($blocks[$next]) && ($invented($blocks[$next]) || $inventedText($blocks[$next]))) {
                    $next++;
                    $dropped++;
                }
                if ($dropped > 0 && (!isset($blocks[$next]) || $blocks[$next]['type'] === 'heading' || ($blocks[$next]['type'] === 'keep' && $elements[$blocks[$next]['id']]['heading'] > 0))) {
                    $removed++;
                    continue;
                }
            }
            $result[] = $block;
        }
        return [$result, $removed];
    }

    /**
     * A reworded paragraph of the page keeps its substance: at least 80 % of the longer words of the original it comes
     * from, every number and every reference with a number ("LS 3", "§ 437", "56.2"), and about its length. Otherwise
     * the original wording stays. A text that comes from no single paragraph is left as it is.
     */
    private static function faithfulRewording(string $text, array $originals): string
    {
        $own = array_unique(self::longWords($text));
        if (count($own) < 3) {
            return $text;
        }
        $present = array_flip($own);
        $normalized = static fn(string $value): string => trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        $best = null;
        $bestMatch = 0.0;
        foreach ($originals as $element) {
            // A paragraph the AI took over word for word is the page's own text: nothing to check.
            if ($normalized($element['text']) === $normalized($text)) {
                return $text;
            }
            $words = array_unique(self::longWords($element['text']));
            if (count($words) < 3) {
                continue;
            }
            $common = count(array_filter($words, static fn(string $word): bool => isset($present[$word])));
            // The paragraph the text comes from: most of its words are in the text (share) and it covers most of
            // the text (coverage). Share alone is not enough: a short task such as "2. Welches Produkt hat den
            // höchsten Deckungsbeitrag?" has all its words in a longer situation text above it, and the situation
            // must not be "restored" as that task.
            // Coverage matters too: a new transition such as "Berechnen Sie zuerst den Deckungsbeitrag 1 für jedes
            // Produkt. Vergleichen Sie anschließend …" contains all words of the short task "1. Berechnen Sie den
            // Deckungsbeitrag 1 für jedes Produkt.", but is no rewording of it; it must not be "restored" as that task.
            // A rewording takes at least half of its longer words from the paragraph it comes from.
            $share = $common / count($words);
            $coverage = $common / count($own);
            $match = $share * $coverage;
            if ($share >= 0.6 && $coverage >= 0.5 && $match > $bestMatch) {
                [$best, $bestMatch] = [$element, $match];
            }
        }
        if ($best === null || trim($best['text']) === trim($text) || $best['kind'] !== 'text') {
            return $text;
        }
        $original = $best['text'];
        $references = static function (string $value): array {
            preg_match_all('/(?:§\s*|\b\p{Lu}{1,4}\s?)?\d+(?:[.,]\d+)*/u', $value, $match);
            return array_map(static fn(string $item): string => preg_replace('/\s+/u', '', $item) ?? $item, $match[0]);
        };
        $kept = preg_replace('/\s+/u', '', $text) ?? $text;
        foreach ($references($original) as $reference) {
            if (!str_contains($kept, $reference)) {
                return $original;
            }
        }
        $words = array_unique(self::longWords($original));
        $retained = count(array_filter($words, static fn(string $word): bool => isset($present[$word]))) / max(1, count($words));
        return $retained >= 0.8 && mb_strlen($text) <= 1.4 * mb_strlen($original) + 20 ? $text : $original;
    }

    /**
     * A self-test belongs behind the tasks and solutions of its section: each run of new questions (with its
     * "Selbsttest" heading) moves forward to the end of its section, that is before the next section heading or
     * transition; without one, to the end of the page but before closing accordions such as flashcards.
     */
    public static function placeSelfTests(array $blocks, array $elements): array
    {
        $isNew = static fn(array $block): bool => $block['type'] === 'question'
            || ($block['type'] === 'heading' && preg_match('/^Selbsttest\b/iu', $block['text']) === 1)
            || ($block['type'] === 'accordion' && preg_match('/^Selbsttest\b/iu', $block['title']) === 1);
        $boundary = static function (array $block) use ($elements): bool {
            if ($block['type'] === 'heading') {
                return $block['level'] <= 2;
            }
            if ($block['type'] === 'text') {
                return $block['style'] === 'Block';
            }
            if ($block['type'] !== 'keep') {
                return false;
            }
            $element = $elements[$block['id']];
            return ($element['heading'] > 0 && $element['heading'] <= 2) || $element['style'] === 'Block';
        };
        $result = [];
        $pending = [];
        $flush = static function () use (&$result, &$pending): void {
            array_push($result, ...$pending);
            $pending = [];
        };
        foreach ($blocks as $block) {
            if ($isNew($block)) {
                $pending[] = $block;
                continue;
            }
            if ($pending && $boundary($block)) {
                $flush();
            }
            $result[] = $block;
        }
        if ($pending) {
            // At the end of the page: before the closing accordions (flashcards, glossary), if any.
            $position = count($result);
            while ($position > 0 && $result[$position - 1]['type'] === 'keep' && $elements[$result[$position - 1]['id']]['kind'] === 'accordion'
                && !self::solutionAccordion($elements[$result[$position - 1]['id']]['node'])) {
                $position--;
            }
            array_splice($result, $position, 0, $pending);
        }
        return $result;
    }

    private static function usedIds(array $blocks): array
    {
        $used = [];
        foreach ($blocks as $block) {
            foreach ($block['type'] === 'keep' ? [$block['id']] : ($block['type'] === 'solution' ? $block['ids'] : []) as $id) {
                $used[$id] = true;
            }
        }
        return $used;
    }

    /** Numbers of tasks that question blocks took over ("6. Fill in …" as an ILIAS question). */
    private static function questionTasks(array $blocks, array $elements = []): array
    {
        $numbers = [];
        foreach ($blocks as $block) {
            if ($block['type'] !== 'question') {
                continue;
            }
            if (preg_match('/^\h*(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?(\d{1,2}[a-z]?)[.):]\h/u', $block['question'], $match)) {
                $numbers[$match[1]] = true;
                continue;
            }
            // A task without a number (T5) is found by its wording: most of its longer words are in the question.
            $present = array_flip(self::longWords($block['question']));
            $best = null;
            $score = 0.6;
            foreach ($elements as $element) {
                $key = self::taskNumber($element);
                $words = $key !== null && str_starts_with($key, 'box:') ? array_unique(self::longWords($element['text'])) : [];
                if (count($words) < 3) {
                    continue;
                }
                $share = count(array_filter($words, static fn(string $word): bool => isset($present[$word]))) / count($words);
                if ($share >= $score) {
                    [$best, $score] = [$key, $share];
                }
            }
            if ($best !== null) {
                $numbers[$best] = true;
            }
        }
        return $numbers;
    }

    /**
     * Which task each element belongs to: a numbered task and the answer lines after it (a), b), [ ], bullets and
     * short continuations), up to the next task, heading or other element.
     */
    public static function taskParts(array $elements): array
    {
        $parts = [];
        $current = null;
        $solutions = false;
        foreach ($elements as $id => $element) {
            $number = self::taskNumber($element);
            $text = trim($element['text']);
            // A part headed "Solution(s)" repeats the tasks with their answers (vocab_solution_labels).
            if ($element['kind'] === 'text' && preg_match('/^' . ilLearningPageAssistantVocabulary::pattern('solution_labels') . '\b/iu', $text)
                && preg_match_all('/\S+/u', $text) <= 4) {
                $solutions = true;
                $current = null;
                continue;
            }
            if ($number !== null) {
                $current = $number;
                $parts[$id] = $number;
                continue;
            }
            // The solution accordion right after a task, and the answers in a solution part, belong to that task.
            if ($current !== null && $element['kind'] === 'accordion' && self::solutionAccordion($element['node'])) {
                $parts[$id] = $current;
                continue;
            }
            if ($current !== null && $element['kind'] === 'text' && $element['heading'] === 0 && $element['style'] !== 'Block'
                && ($solutions || preg_match('/^(?:[a-z]\)|\[\h?\]|☐|□|[•▪◦–-])\h/u', $text) || preg_match_all('/\S+/u', $text) <= 6)) {
                $parts[$id] = $current;
                continue;
            }
            $current = null;
            if ($element['heading'] > 0 && $element['heading'] < 3) {
                $solutions = false;
            }
        }
        return $parts;
    }

    /**
     * Whether an accordion holds solutions: all its sections are called solution, answer or the like
     * (vocab_solution_labels, vocab_answer_labels).
     */
    public static function solutionAccordion(DOMElement $node): bool
    {
        $captions = [];
        foreach ($node->getElementsByTagName('TabCaption') as $caption) {
            $captions[] = trim($caption->textContent);
        }
        $label = '/^(?:' . ilLearningPageAssistantVocabulary::pattern('solution_labels') . '|'
            . ilLearningPageAssistantVocabulary::pattern('answer_labels') . ')\b/iu';
        return $captions && !array_filter($captions, static fn(string $caption): bool => !preg_match($label, $caption));
    }

    /**
     * For building blocks: every original element comes back unless the block replaced it, that is unless it belongs
     * to a task that became an ILIAS question. Returns the missing elements as issues for repair().
     */
    public static function untouched(array $blocks, array $elements): array
    {
        $used = self::usedIds($blocks);
        $asQuestion = self::questionTasks($blocks, $elements);
        $taskOf = self::taskParts($elements);
        $issues = [];
        foreach ($elements as $id => $element) {
            if (isset($used[$id]) || isset($asQuestion[$taskOf[$id] ?? '']) || !empty($element['suspect'])
                || ($element['kind'] === 'question' && $element['node']->firstChild instanceof DOMComment
                    && str_starts_with($element['node']->firstChild->data, self::QUESTION_MARK))) {
                continue;
            }
            $issues[] = ['id' => $id, 'kind' => 'missing', 'text' => ''];
        }
        return $issues;
    }

    /** The task number an element starts with, or null. */
    private static function taskNumber(array $element): ?string
    {
        if ($element['kind'] === 'text' && preg_match('/^\h*(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?(\d{1,2}[a-z]?)[.)]\h+\S/u', $element['text'], $match)) {
            return $match[1];
        }
        // A task box without a typed number (rule T5 removes them) is a task of its own.
        return ($element['style'] ?? '') === 'Interaction' && in_array($element['kind'], ['text', 'other'], true)
            ? 'box:' . $element['id'] : null;
    }

    private static function pageText(array $blocks, array $elements): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            $parts[] = match ($block['type']) {
                'keep' => $elements[$block['id']]['text'],
                'solution' => implode(' ', array_map(static fn(string $id): string => $elements[$id]['text'], $block['ids'])),
                'accordion' => $block['title'] . ' ' . implode(' ', array_map(static fn(array $item): string => $item['caption'] . ' ' . $item['text'], $block['items'])),
                'question' => $block['question'] . ' ' . implode(' ', self::questionLines($block)),
                'checklist' => implode(' ', $block['items']),
                default => $block['text'],
            };
        }
        return implode("\n", $parts);
    }

    /**
     * Text counts as covered if it reappears or if most of its longer words reappear (a rewording);
     * a near copy of another kept text, e.g. a task repeated on a solution sheet, may be left out.
     */
    private static function covered(string $text, string $newText, array $blocks, array $elements, string $id): bool
    {
        $compact = self::compact($text);
        if ($compact === '' || str_contains($newText, $compact)) {
            return true;
        }
        // Short headings and labels such as a sheet number or "Solutions:" may be left out.
        if (self::label($elements[$id])) {
            return true;
        }
        $words = array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [], static fn(string $word): bool => mb_strlen($word) >= 4));
        if ($words) {
            $found = count(array_filter($words, static fn(string $word): bool => str_contains($newText, $word)));
            if ($found / count($words) >= 0.6) {
                return true;
            }
        }
        foreach ($elements as $other => $element) {
            if ($other !== $id && $element['kind'] === 'text' && isset(self::usedIds($blocks)[$other])) {
                similar_text($compact, self::compact($element['text']), $percent);
                if ($percent >= 80) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Short labels that may be left out: a line ending in a colon ("Lösungen:") or a heading with at most one longer
     * word ("Aufgabe 3", "Teil A"). A heading with words of its own ("Eigenes Verkaufsgespräch gestalten") is content
     * of the worksheet and stays.
     */
    private static function label(array $element): bool
    {
        $longWords = $element['kind'] === 'text' ? preg_match_all('/\p{L}{4,}/u', $element['text']) : 0;
        return !empty($element['suspect']) || ($element['kind'] === 'text' && $longWords < 4
            && (($element['heading'] > 0 && $longWords < 2) || preg_match('/:\s*$/u', $element['text']) === 1));
    }

    private static function numbers(string $text): array
    {
        preg_match_all('/(?<![\p{L}\p{N}^_{])\d+(?:[.,]\d+)?(?![\p{L}}])/u', preg_replace('/\[tex\].*?\[\/tex\]/is', ' ', $text) ?? $text, $matches);
        return array_values(array_unique($matches[0]));
    }

    /**
     * What a draft loses compared with the saved page, without the AI: numbered tasks, materials (M1, M2 …), images,
     * tables, questions and accordions by count, and every sentence that reappears neither word for word nor reworded in one place.
     * Print labels the page check removes on purpose are left out. Returns readable lines and the ids of the saved elements to restore.
     */
    public static function lossReport(DOMDocument $saved, DOMDocument $draft): array
    {
        $old = self::elements($saved);
        $new = self::elements($draft);
        $lines = [];
        $ids = [];
        $tasks = static function (array $elements): array {
            $found = [];
            foreach ($elements as $id => $element) {
                foreach (preg_split('/\R/u', $element['text']) ?: [] as $line) {
                    if (preg_match('/^\h*(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?(\d+[a-z]?)[.)]\h+\S/u', $line, $match)) {
                        $found[$match[1]] ??= $id;
                    }
                }
                // A task that became an ILIAS question keeps its number in the question text.
                if ($element['kind'] === 'question' && preg_match('/(?:^|[\]–:]\h*)(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?(\d{1,2}[a-z]?)[.)]\h+\p{L}/u', $element['text'], $match)) {
                    $found[$match[1]] ??= $id;
                }
            }
            return $found;
        };
        // Tasks that became ILIAS questions take their solutions with them (into the feedback).
        $newQuestions = [];
        foreach ($new as $element) {
            if ($element['kind'] === 'question' && preg_match('/(?:^|[\]–:]\h*)(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?(\d{1,2}[a-z]?)[.)]\h+\p{L}/u', $element['text'], $match)) {
                $newQuestions[$match[1]] = true;
            }
        }
        $oldTaskOf = self::taskParts($old);
        $replaced = static fn(string $id): bool => isset($newQuestions[$oldTaskOf[$id] ?? '']) && self::taskNumber($old[$id]) === null;
        foreach (array_diff_key($tasks($old), $tasks($new)) as $number => $id) {
            $lines[] = ilLearningPageAssistantPlugin::text('loss_task', (string) $number);
            $ids[$id] = true;
        }
        $materials = static function (array $elements): array {
            $found = [];
            foreach ($elements as $id => $element) {
                if (preg_match_all('/(?<![\p{L}\d])M(\d{1,2})(?![\p{L}\d])/u', $element['text'], $matches)) {
                    foreach ($matches[1] as $number) {
                        $found['M' . $number] ??= $id;
                    }
                }
            }
            return $found;
        };
        foreach (array_diff_key($materials($old), $materials($new)) as $name => $id) {
            $lines[] = ilLearningPageAssistantPlugin::text('loss_material', $name);
            $ids[$id] = true;
        }
        $xmlNew = $draft->saveXML() ?: '';
        foreach ($old as $id => $element) {
            $node = $element['node'];
            if ($element['kind'] === 'media') {
                $alias = $node->getElementsByTagName('MediaAlias')->item(0)?->getAttribute('OriginId') ?? '';
                if ($alias !== '' && !str_contains($xmlNew, '"' . $alias . '"')) {
                    $lines[] = ilLearningPageAssistantPlugin::text('loss_kind', ilLearningPageAssistantPlugin::text('opt_kind_media'));
                    $ids[$id] = true;
                }
            } elseif ($element['kind'] === 'question') {
                $reference = $node->getElementsByTagName('Question')->item(0)?->getAttribute('QRef') ?? '';
                if ($reference !== '' && !str_contains($xmlNew, '"' . $reference . '"')) {
                    $lines[] = ilLearningPageAssistantPlugin::text('loss_kind', ilLearningPageAssistantPlugin::text('opt_kind_question'));
                    $ids[$id] = true;
                }
            }
        }
        foreach (['table', 'accordion'] as $kind) {
            $count = static fn(array $elements): int => count(array_filter($elements, static fn(array $element): bool => $element['kind'] === $kind));
            $oldCount = count(array_filter($old, static fn(array $element, string $id): bool => $element['kind'] === $kind && !$replaced($id), ARRAY_FILTER_USE_BOTH));
            if ($count($new) < $oldCount) {
                $lines[] = ilLearningPageAssistantPlugin::text('loss_kind', ilLearningPageAssistantPlugin::text('opt_kind_' . $kind));
            }
        }
        // Sentences: word for word somewhere, or reworded with most of their long words in one element of the draft.
        $newText = self::compact(implode("\n", array_column($new, 'text')));
        $newWords = array_map(static fn(array $element): array => array_flip(self::longWords($element['text'])), $new);
        $sentences = 0;
        foreach ($old as $id => $element) {
            // Transition boxes (style Block) are written by the assistant itself and may be replaced freely.
            if ($element['kind'] !== 'text' || $element['heading'] > 0 || $element['style'] === 'Block' || !empty($element['suspect']) || $replaced($id)) {
                continue;
            }
            // A sentence ends before a capital letter or quote only, so "Abb. 1" or "z. B. die" stay whole.
            // List bullets that stand in the text (e.g. "• Gliederung• Flowchart" from a Word list) separate entries too;
            // otherwise a list that became a real list in the draft would be reported as a missing sentence.
            foreach (preg_split('/(?<=[.!?…])\s+(?=[\p{Lu}„"«‚\'(])|\R|\h*[•▪◦‣●○■]\h*/u', $element['text']) ?: [] as $sentence) {
                $sentence = self::plain($sentence);
                if (mb_strlen($sentence) < 25 || preg_match_all('/\S+/u', $sentence) < 4 || str_contains($newText, self::compact($sentence))) {
                    continue;
                }
                $words = array_unique(self::longWords($sentence));
                $kept = false;
                foreach ($newWords as $present) {
                    // With fewer than three long words all of them must be there; otherwise most of them.
                    $found = count(array_filter($words, static fn(string $word): bool => self::wordPresent($word, $present)));
                    if ($words && ($found / count($words) >= 0.6 && count($words) >= 3 || $found === count($words))) {
                        $kept = true;
                        break;
                    }
                }
                if (!$kept) {
                    $ids[$id] = true;
                    if (++$sentences <= 4) {
                        $lines[] = ilLearningPageAssistantPlugin::text('loss_sentence', mb_strimwidth($sentence, 0, 90, '…'));
                    }
                }
            }
        }
        if ($sentences > 4) {
            $lines[] = ilLearningPageAssistantPlugin::text('loss_more', $sentences - 4);
        }
        return ['lines' => array_values(array_unique($lines)), 'ids' => array_keys($ids)];
    }

    /**
     * The import balance: every task, heading line and sentence of the read document has to reappear in the cleaned-up
     * import, word for word or clearly reworded. What is missing is put back as its own block after the block that
     * holds the text before it. Returns the blocks and the restored pieces. Independent of particular words.
     */
    public static function importGaps(array $sourceBlocks, array $blocks): array
    {
        $plainText = static fn(array $block): string => self::plain(str_replace("\n", ' ', (string) ($block['text'] ?? '')));
        $wordsOf = static fn(array $block): array => array_flip(self::longWords((string) ($block['text'] ?? '')));
        $restored = [];
        $insert = [];
        $last = -1;
        foreach ($sourceBlocks as $source) {
            $text = trim((string) ($source['text'] ?? ''));
            if ($text === '' || isset($source['rows'])) {
                continue;
            }
            $all = self::compact(implode("\n", array_map($plainText, $blocks)));
            $blockWords = array_map($wordsOf, $blocks);
            $blockPairs = array_map(static fn(array $block): array => array_flip(self::wordPairs((string) ($block['text'] ?? ''))), $blocks);
            // Where this source block went: the block sharing most of its long words, not before the previous one.
            $words = array_unique(self::longWords($text));
            $best = null;
            $bestShare = 0.0;
            foreach ($blockWords as $index => $present) {
                if ($index < $last || !$words) {
                    continue;
                }
                $share = count(array_filter($words, static fn(string $word): bool => isset($present[$word]))) / count($words);
                if ($share > $bestShare) {
                    [$best, $bestShare] = [$index, $share];
                }
            }
            $missing = [];
            $checked = 0;
            $joined = ilLearningPageAssistantPdf::joinWrappedLines(ilLearningPageAssistantLearningModule::normalizeLineBreaks($text));
            foreach (preg_split('/\R/u', $joined) ?: [] as $line) {
                $line = self::plain($line);
                if ($line === '' || self::printLabel($line, true) || self::footerLine($line)) {
                    continue;
                }
                // A heading of the document has to stay a line of its own, not only a phrase inside another sentence.
                if (($source['heading'] ?? 0) > 0) {
                    $checked++;
                    $head = self::compact($line);
                    $own = array_filter($blocks, static fn(array $block): bool
                        => str_starts_with(self::compact(strtok((string) ($block['text'] ?? ''), "\n") ?: ''), $head));
                    if (!$own) {
                        $missing[] = $line;
                    }
                    continue;
                }
                // A numbered task keeps its number and the beginning of its wording.
                if (preg_match('/^(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?(\d{1,2}[a-z]?)[.)]\h+(\S.*)$/u', $line, $task)) {
                    $checked++;
                    $start = self::compact(mb_substr($task[2], 0, 40));
                    if (mb_strlen($start) >= 10 && !str_contains($all, $start)) {
                        $missing[] = $line;
                        continue;
                    }
                }
                foreach (preg_split('/(?<=[.!?…])\s+(?=[\p{Lu}„"«‚\'(])/u', $line) ?: [] as $piece) {
                    $piece = self::plain($piece);
                    $checked++;
                    $count = preg_match_all('/\S+/u', $piece);
                    if ($count < 2 || mb_strlen($piece) < 8 || str_contains($all, self::compact($piece))) {
                        continue;
                    }
                    $pieceWords = array_unique(self::longWords($piece));
                    $piecePairs = array_unique(self::wordPairs($piece));
                    // Short lines with a colon are form labels of the sheet ("Name:", "Datum:"); without long words they say nothing.
                    if ($count < 4 && (str_contains($piece, ':') || !$pieceWords)) {
                        continue;
                    }
                    // The import is faithful: a sentence keeps most of its word pairs in one block (OCR fixes change few);
                    // short lines count word for word.
                    $kept = false;
                    if ($count >= 4 && $piecePairs) {
                        foreach ($blockPairs as $present) {
                            $hits = count(array_filter($piecePairs, static fn(string $pair): bool => isset($present[$pair])));
                            if ($hits / count($piecePairs) >= 0.5) {
                                $kept = true;
                                break;
                            }
                        }
                    } elseif ($pieceWords && !array_filter($pieceWords, static fn(string $word): bool => !str_contains($all, self::compact($word)))) {
                        $kept = true;
                    }
                    if (!$kept) {
                        $missing[] = $piece;
                    }
                }
            }
            // Most of the block is still there: missing parts go to where the rest went. A block missing as a whole
            // goes after the text before it.
            $whole = $checked > 0 && count($missing) >= $checked;
            if (!$whole && $best !== null && $bestShare >= 0.3) {
                $last = $best;
            }
            if ($missing) {
                $heading = $whole && count($missing) === 1 ? (int) ($source['heading'] ?? 0) : 0;
                $insert[$last][] = ['text' => implode("\n", $missing), 'heading' => min(3, $heading), 'callout' => '', 'imageIds' => []];
                array_push($restored, ...$missing);
            }
        }
        if (!$insert) {
            return [$blocks, []];
        }
        $result = $insert[-1] ?? [];
        foreach ($blocks as $index => $block) {
            $result[] = $block;
            array_push($result, ...($insert[$index] ?? []));
        }
        return [$result, $restored];
    }

    /** Puts saved elements that a draft lost back after the nearest earlier element the draft still has. */
    public static function restoreLosses(DOMDocument $saved, DOMDocument $draft, array $ids): string
    {
        $old = self::elements($saved);
        $new = self::elements($draft);
        $order = array_keys($old);
        $signature = static function (array $element): string {
            if ($element['kind'] === 'media') {
                return 'm:' . ($element['node']->getElementsByTagName('MediaAlias')->item(0)?->getAttribute('OriginId') ?? '');
            }
            if ($element['kind'] === 'question' && $element['node']->getElementsByTagName('Question')->length > 0) {
                return 'q:' . $element['node']->getElementsByTagName('Question')->item(0)->getAttribute('QRef');
            }
            return 't:' . self::compact($element['text']);
        };
        $draftNodes = [];
        foreach ($new as $element) {
            $draftNodes[$signature($element)] ??= $element['node'];
        }
        $root = $draft->documentElement;
        foreach ($ids as $id) {
            $anchor = null;
            for ($index = array_search($id, $order, true) - 1; $index >= 0 && $anchor === null; $index--) {
                $anchor = $draftNodes[$signature($old[$order[$index]])] ?? null;
            }
            $node = $draft->importNode($old[$id]['node'], true);
            $anchor !== null ? $root->insertBefore($node, $anchor->nextSibling) : $root->insertBefore($node, $root->firstChild);
            $draftNodes[$signature($old[$id])] = $node;
        }
        return (string) $draft->saveXML($root);
    }

    /** @return list<string> lower-case words of at least five letters */
    /**
     * Whether a word, or a word of the same family, is among the given words: "Reihe" counts as present in
     * "Messreihe", "Messung" in "Messungsart", "bestimmen" in "bestimmt".
     */
    private static function wordPresent(string $word, array $present): bool
    {
        if (isset($present[$word])) {
            return true;
        }
        $stem = mb_substr($word, 0, 6);
        foreach (array_keys($present) as $other) {
            $other = (string) $other;
            if (str_contains($other, $word) || str_contains($word, $other) || (mb_strlen($stem) === 6 && str_starts_with($other, $stem))) {
                return true;
            }
        }
        return false;
    }

    /** Neighbouring words in order, lower case: what a faithful copy keeps even when single words are corrected. */
    private static function wordPairs(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $pairs = [];
        for ($index = 1; $index < count($words); $index++) {
            $pairs[] = $words[$index - 1] . ' ' . $words[$index];
        }
        return $pairs;
    }

    private static function longWords(string $text): array
    {
        preg_match_all('/\p{L}{5,}/u', mb_strtolower($text), $matches);
        return $matches[0];
    }

    /** The number of a task in the text whose beginning no longer appears on the new page, or null. */
    private static function lostTask(string $text, string $newText): ?string
    {
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (!preg_match('/^\h*(?:' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\h*)?(\d+[a-z]?)[.)]\h+(\S.*)$/u', $line, $task)) {
                continue;
            }
            $start = self::compact(mb_substr(self::plain($task[2]), 0, 40));
            if (mb_strlen($start) >= 12 && !str_contains($newText, $start)) {
                return $task[1];
            }
        }
        return null;
    }

    private static function compact(string $text): string
    {
        // Dashes of every kind and soft hyphens do not count: models like to swap them for non-breaking ones.
        return mb_strtolower(preg_replace('/[\s*_{}^\[\]\p{Pd}\x{00AD}]+/u', '', $text) ?? $text);
    }

    private static function plain(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** Text of a paragraph with line breaks, powers and indices; null if it holds links or other elements to keep. */
    private static function paragraphText(DOMElement $paragraph): ?string
    {
        $text = '';
        foreach ($paragraph->childNodes as $part) {
            if ($part instanceof DOMText) {
                $text .= $part->nodeValue;
            } elseif (!$part instanceof DOMElement) {
                continue;
            } elseif ($part->tagName === 'br') {
                $text .= "\n";
            } elseif ($part->tagName === 'Sup' || $part->tagName === 'Sub') {
                $text .= ($part->tagName === 'Sup' ? '^{' : '_{') . $part->textContent . '}';
            } elseif (in_array($part->tagName, ['Strong', 'Emph', 'Important', 'Accent', 'Quotation', 'Code', 'Mnemonic'], true)) {
                if ($part->getElementsByTagName('*')->length > 0) {
                    return null;
                }
                $text .= $part->textContent;
            } elseif ($part->tagName === 'ExtLink' && $part->getElementsByTagName('*')->length === 0 && $part->getAttribute('Href') !== '') {
                // A link that shows its own address is written back from the address, any other as [text](address).
                $href = self::plain($part->getAttribute('Href'));
                $label = self::plain($part->textContent);
                $text .= in_array($href, [$label, 'https://' . $label], true) ? $part->textContent : '[' . $label . '](' . $href . ')';
            } elseif ($part->tagName === 'SimpleBulletList' || $part->tagName === 'SimpleNumberedList') {
                foreach ($part->getElementsByTagName('SimpleListItem') as $number => $item) {
                    $value = self::plain($item->textContent);
                    // An item that brings its own number or letter ("1. …", "a) …") needs no bullet in front.
                    $marker = preg_match('/^(?:\d{1,2}[.)]|[a-z]\))\h/u', $value) ? ''
                        : ($part->tagName === 'SimpleBulletList' ? '• ' : ($number + 1) . '. ');
                    $text .= "\n" . $marker . $value;
                }
                $text .= "\n";
            } else {
                return null;
            }
        }
        return trim($text);
    }
}
