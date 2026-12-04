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

    /**
     * The word an older task number may stand after ("Aufgabe 3.", "Task 3)", "Exercice 3."), in any language: one
     * capitalised word. Pages made since rule T5 have no task numbers; the loss check still finds them on older pages.
     */
    public const TASK_WORD = '(?:\p{Lu}\p{Ll}{1,14}\h*)?';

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
     * Running heads and footers of a printed sheet, by their form in any language: a bare page number ("2", "2/3",
     * "Seite 2 von 3"; not "Lernfeld 2", which names something), a head line of parts set apart by dashes or bars with an empty field at the end ("Fach – Thema –
     * Datum:"), or a line that is mostly contact data (web or e-mail addresses and phone numbers). A source reference
     * with a title and authors is not one. Used by the loss check: such a line may go.
     */
    public static function footerLine(string $text): bool
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '' || mb_strlen($text) > 200) {
            return false;
        }
        if (preg_match('/^(?:\d{1,3}|(?:\p{L}{1,10}\.?\h*)?\d{1,3}\h*(?:\/|\p{L}{1,4})\h*\d{1,3})$/u', $text)) {
            return true;
        }
        if (preg_match('/[:：]\h*_*\h*$/u', $text) && (preg_match_all('/\h[–—|]\h/u', $text) >= 2 || str_contains($text, ' | '))
            && preg_match_all('/\S+/u', $text) <= 12) {
            return true;
        }
        if (!preg_match('~(?:https?://|www\.)\S+|\S+@\S+\.\w+|\+?\d[\d\s/().-]{6,}\d~u', $text)) {
            return false;
        }
        $rest = preg_replace(['~(?:https?://|www\.)\S+~iu', '~\S+@\S+~u', '~[\d\s/+().:-]{4,}~u', '~[/|•·]+~u'], ' ', $text) ?? $text;
        // What is left besides addresses and numbers: a few labels ("Tel.", "Fax"), not a sentence.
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
            return ilLearningPageAssistantPlugin::content('ai_label_ilias_question');
        }
        // The kind of question in words, so that the AI can describe the page (language variables question_type_…).
        $types = [
            'assSingleChoice' => 'question_type_single_choice', 'assMultipleChoice' => 'question_type_multiple_choice',
            'assClozeTest' => 'question_type_cloze', 'assMatchingQuestion' => 'question_type_matching',
            'assOrderingQuestion' => 'question_type_ordering', 'assImagemapQuestion' => 'question_type_imagemap',
        ];
        $type = ilLearningPageAssistantPlugin::text($types[$row['type_tag'] ?? ''] ?? 'question_type_other');
        $text = is_array($row) ? trim(html_entity_decode(strip_tags((string) $row['question_text']))) : '';
        return ilLearningPageAssistantPlugin::content('ai_label_ilias_question_typed', $type, mb_strimwidth($text, 0, 400, '…'));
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
                $entry['verdacht'] = ilLearningPageAssistantPlugin::content('optimization_print_label');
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
            // Running heads, footers and page numbers of the printed sheet may go, and so may an empty placeholder
            // "…" of the pattern page: the AI decides whether to fill it or take it away.
            if (!empty($element['suspect']) || ($element['kind'] === 'text' && in_array(trim(self::plain($element['text'])), ['…', '...'], true))) {
                continue;
            }
            if ($element['kind'] !== 'text') {
                $issues[] = ['id' => $id, 'kind' => 'missing', 'text' => ilLearningPageAssistantPlugin::content('optimization_element_missing', $id, $element['kind'])];
                continue;
            }
            // A numbered task has to keep the beginning of its wording; similar words elsewhere on the page do not replace it.
            $lost = self::lostTask($element['text'], $newText);
            if ($lost !== null) {
                $issues[] = ['id' => $id, 'kind' => 'missing', 'text' => ilLearningPageAssistantPlugin::content('optimization_task_missing', (string) $lost, $id, $excerpt)];
                continue;
            }
            if (!self::covered($element['text'], $newText, $blocks, $elements, $id)) {
                $issues[] = ['id' => $id, 'kind' => 'missing', 'text' => ilLearningPageAssistantPlugin::content('optimization_content_missing', $id, $excerpt)];
                continue;
            }
            if (self::label($element)) {
                continue;
            }
            foreach (self::numbers($element['text']) as $number) {
                if (!str_contains($newText, $number)) {
                    $issues[] = ['id' => $id, 'kind' => 'number', 'text' => ilLearningPageAssistantPlugin::content('optimization_number_changed', $number, $id, $excerpt)];
                    break;
                }
            }
        }
        return $issues;
    }

    /**
     * "Feinschliff" may take away text remnants of the paper: a missing short line that is no heading, no part of a
     * task and holds no sentence (fewer than four words of four letters or more) is not put back. The teacher sees it
     * in the summary as removed and decides with saving.
     */
    public static function withoutRemnants(array $issues, array $elements): array
    {
        $taskOf = self::taskParts($elements);
        return array_values(array_filter($issues, static function (array $issue) use ($elements, $taskOf): bool {
            $element = $elements[$issue['id']] ?? null;
            return $issue['kind'] !== 'missing' || $element === null || $element['kind'] !== 'text' || $element['heading'] > 0
                || isset($taskOf[$issue['id']]) || preg_match_all('/\p{L}{4,}/u', $element['text']) >= 4;
        }));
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
                $bestLine = null;
                $score = $issue['kind'] === 'number' ? 30.0 : 60.0;
                foreach ($blocks as $index => $block) {
                    if ($block['type'] !== 'text') {
                        continue;
                    }
                    similar_text(self::compact($block['text']), self::compact($elements[$id]['text']), $percent);
                    if ($percent > $score) {
                        [$best, $bestLine, $score] = [$index, null, $percent];
                    }
                    // A box that holds several original paragraphs (a task with its parts a), b) …): only the line
                    // that rewords this element gives way, the other lines stay.
                    $lines = preg_split('/\R/u', $block['text']) ?: [];
                    if (count($lines) > 1) {
                        foreach ($lines as $number => $line) {
                            similar_text(self::compact($line), self::compact($elements[$id]['text']), $percent);
                            if ($percent > $score) {
                                [$best, $bestLine, $score] = [$index, $number, $percent];
                            }
                        }
                    }
                }
                if ($best !== null && $bestLine !== null) {
                    $lines = preg_split('/\R/u', $blocks[$best]['text']) ?: [];
                    $lines[$bestLine] = $elements[$id]['text'];
                    $blocks[$best]['text'] = implode("\n", $lines);
                    $notes[] = ilLearningPageAssistantPlugin::text('opt_restored', mb_strimwidth(self::plain($elements[$id]['text']), 0, 70, '…'));
                    continue;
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
                    if ($block['type'] === 'question' && preg_match('/^\h*' . self::TASK_WORD . '(\d{1,2}[a-z]?)[.):]\h/u', $block['question'], $match)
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
            $node->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
            ilLearningPageAssistantLearningModule::appendLabeledText($node, $line);
        };
        $lines = static fn(string $text): array => preg_split('/\R/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Text blocks of the same box style in a row share one box, so that a text is not cut into boxes paragraph by paragraph.
        $openBox = null;
        $openStyle = '';
        foreach ($blocks as $block) {
            // Every task block of the AI is a box of its own (Interaction); other text blocks of the same style in a row
            // share one box.
            if ($block['type'] !== 'text' || $block['style'] === '' || $block['style'] !== $openStyle || $block['style'] === 'Interaction') {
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
                $title = ilLearningPageAssistantPlugin::pageText('page_checklist_title');
                $paragraph($root, $title, 'Headline2');
                $table = $root->appendChild($document->createElement('PageContent'))->appendChild($document->createElement('Table'));
                $table->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
                $table->setAttribute('DataTable', 'y');
                $headers = array_map(static fn(string $key): string => ilLearningPageAssistantPlugin::pageText('checklist_' . $key),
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
                    ? [['caption' => $block['caption'] !== '' ? $block['caption'] : ilLearningPageAssistantPlugin::pageText('saved_page_solution_caption'), 'ids' => $block['ids']]]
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
            $node->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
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
     * What the AI may never change, enforced by the plugin: the text of materials (M1, M2, …: articles, sources, data)
     * stays word for word; only its look may change. Returns the blocks and short notes about every correction.
     */
    public static function guard(array $blocks, array $elements): array
    {
        $notes = [];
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
                || in_array($element['style'], ['Block', 'Interaction'], true)) {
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
        [$result, $tableNotes] = self::keepTablesWhole($result, $elements);
        [$result, $taskNotes] = self::keepTasksWhole($result, $elements);
        return [$result, array_values(array_unique([...$notes, ...$tableNotes, ...$taskNotes]))];
    }

    /**
     * A table of the page stays a table: the answer format has no table block, so the AI keeps a table by its ID.
     * A text block that is mostly the words of a table that was not kept (a table written out as text or run together
     * into one row) gives way to the original table, so that its rows, columns and empty answer cells come back.
     */
    private static function keepTablesWhole(array $blocks, array $elements): array
    {
        $tables = [];
        foreach ($elements as $id => $element) {
            $words = $element['kind'] === 'table' ? array_unique(self::longWords($element['text'])) : [];
            if (count($words) >= 3) {
                $tables[$id] = array_flip($words);
            }
        }
        if (!$tables) {
            return [$blocks, []];
        }
        $notes = [];
        $used = self::usedIds($blocks);
        $result = [];
        foreach ($blocks as $block) {
            if ($block['type'] !== 'text' || $block['style'] === 'Block') {
                $result[] = $block;
                continue;
            }
            $present = array_unique(self::longWords($block['text']));
            $held = [];
            $fromTables = [];
            foreach ($tables as $id => $words) {
                if (isset($used[$id]) || !$present) {
                    continue;
                }
                $found = array_filter($present, static fn(string $word): bool => isset($words[$word]));
                if (count($found) / count($words) >= 0.6) {
                    $held[] = $id;
                    $fromTables += array_flip($found);
                }
            }
            // Only a block that is mostly table: a task that merely names words of a table stays.
            if (!$held || count($fromTables) / count($present) < 0.7) {
                $result[] = $block;
                continue;
            }
            foreach ($held as $id) {
                $used[$id] = true;
                $result[] = ['type' => 'keep', 'id' => $id];
                $notes[] = ilLearningPageAssistantPlugin::text('opt_table_kept', mb_strimwidth(self::plain(strtok($elements[$id]['text'], "\n") ?: ''), 0, 70, '…'));
            }
        }
        return [$result, $notes];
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
            $title = self::compact(ilLearningPageAssistantPlugin::pageText('page_checklist_title'));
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
                if ($block['type'] === 'question' && preg_match('/^\h*' . self::TASK_WORD . '(\d{1,2}[a-z]?)[.):]\h+/u', $block['question'], $match)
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
                // The heading of an added part (level 3); a label alone ("…:") is an empty heading.
                return $block['level'] >= 3 && preg_match('/[^\s:]\s*$/u', $block['text']) === 1;
            }
            if ($block['type'] !== 'text') {
                return false;
            }
            // The starter is a task box, the additional task an extension box (see their format prompts).
            if ($perspective === 'block_starter') {
                return $block['style'] === 'Interaction';
            }
            if ($perspective === 'block_challenge') {
                return $block['style'] === 'Additional';
            }
            if ($perspective === 'block_tasks') {
                $text = self::compact($block['text']);
                return $text !== '' && (bool) array_filter($original, static fn(string $value): bool => str_contains($value, $text));
            }
            return false;
        }));
    }

    /**
     * Nothing stands twice on the screen: ILIAS shows the name of the page above it, so a heading that only repeats
     * the name, or the heading right before it, goes; and a paragraph the AI wrote a second time word for word (longer
     * than a short label such as "Aufgaben:") goes as well. Nothing else about the page is decided here; that is the
     * prompts'.
     */
    public static function withoutRepeats(array $blocks, array $elements, string $pageName): array
    {
        $previous = self::compact($pageName);
        $seen = [];
        $result = [];
        foreach ($blocks as $block) {
            if ($block['type'] === 'keep' || $block['type'] === 'text') {
                $lines = preg_split('/\R/u', $block['type'] === 'keep' ? $elements[$block['id']]['text'] : (string) $block['text']) ?: [];
                $whole = self::compact(implode("\n", $lines));
                if (mb_strlen($whole) > 25 && isset($seen[$whole]) && ($block['type'] === 'text' || $elements[$block['id']]['heading'] === 0)) {
                    continue;
                }
                $kept = [];
                foreach ($lines as $line) {
                    $key = self::compact($line);
                    // A line the AI wrote a second time (within the block or elsewhere on the page) goes.
                    if ($block['type'] === 'text' && mb_strlen($key) > 25 && isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $kept[] = $line;
                }
                $seen[$whole] = true;
                if ($block['type'] === 'text') {
                    if ($kept === []) {
                        continue;
                    }
                    $block['text'] = implode("\n", $kept);
                }
            }
            $heading = $block['type'] === 'heading' ? (string) $block['text']
                : ($block['type'] === 'keep' && $elements[$block['id']]['heading'] > 0 ? $elements[$block['id']]['text'] : null);
            $key = $heading === null ? '' : self::compact($heading);
            if ($key !== '' && ($key === $previous || $key === self::compact($pageName))) {
                continue;
            }
            if ($heading !== null || $block['type'] !== 'text' || trim((string) $block['text']) !== '') {
                $previous = $key;
            }
            $result[] = $block;
        }
        return $result;
    }

    /**
     * The base perspectives (own, colleague, learner, automatic mode) restructure the page; tips, self-tests and
     * other interactive additions are the building blocks' work. New questions go, and so does a new accordion
     * whose content is not taken from the page (an accordion holding an existing solution stays), together with
     * a heading that only announced what was removed.
     */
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
        // Lines of the form "label: value" (a short label before a colon), in any language: the overview of a sheet
        // ("Lernziel: …", "Objectif : …").
        $labelLines = static fn(string $text): bool
            => preg_match('/\A(?:\h*[^\r\n:]{1,40}\h*:[^\r\n]*(?:\R+|\z))+\z/u', trim($text)) === 1;
        // "Musterseite anwenden" ($template) gives the page the frame of the worksheet pattern page: a head box of such
        // lines and boxes that only hold a placeholder ("…") under the headings of the pattern. They stay, so that
        // "Fehlende Infos ergänzen" can fill them later; new content of any other kind is still not allowed.
        // The head box may also hold short lines of the sheet's head without a label ("Lernfeld 2", "LF 5 / LS 4a").
        $frameLines = static function (string $text) use ($labelLines): bool {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', trim($text)) ?: []), static fn(string $line): bool => $line !== ''));
            $labelled = array_filter($lines, $labelLines);
            return $labelled !== [] && !array_filter($lines, static fn(string $line): bool
                => !$labelLines($line) && (mb_strlen($line) > 40 || preg_match('/[.!?](?:\s|$)/u', $line) === 1));
        };
        $isFrame = static fn(array $block): bool => $template && $block['type'] === 'text'
            && ($frameLines($block['text']) || preg_match('/\A[\s\p{Z}]*(?:…|\.{3})[\s\p{Z}]*\z/u', $block['text']) === 1);
        // The page's own lines, word for word: a short line such as "Aufgaben:" that the AI only put into a box is no
        // invention, even though it is too short for the word-pair check below.
        $ownLines = [];
        foreach ($originals as $element) {
            foreach (preg_split('/\R/u', $element['text']) ?: [] as $ownLine) {
                $ownLines[mb_strtolower(trim(preg_replace('/\s+/u', ' ', $ownLine) ?? $ownLine))] = true;
            }
        }
        $inventedText = static function (array $block) use ($present, $isCompletion, $isFrame, $ownLines, $labelLines): bool {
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
            // Mostly the page's own text (a rewording, also of bulleted "term: explanation" lines) is no invention.
            $pairs = self::wordPairs($block['text']);
            if (count($pairs) >= 3 && count(array_filter($pairs, static fn(string $pair): bool => isset($present[$pair]))) / count($pairs) >= 0.5) {
                return false;
            }
            // A new overview block made only of "label: value" lines is never added: the page stays true to its
            // source. Only the teacher's explicit choice to fill in missing parts adds one (see $isCompletion above).
            // An overview of the source stays, because repair() puts the original back.
            if ($labelLines($block['text'])) {
                return true;
            }
            $words = preg_match_all('/\S+/u', $block['text']);
            $sentences = preg_match_all('/[.!?](?:\s|$)/u', $block['text']);
            return $block['style'] === 'Interaction' || $words > 45 || $sentences > 2
                // Gaps to fill in mark invented content.
                || preg_match('/…|\.{3}|_{3,}/u', $block['text']) === 1;
        };
        // "Musterseite anwenden" writes the situation when the sheet has none (worksheet_template_scope_prompt): the
        // first new text in a box Information may stay; it is the only content the AI may add there.
        $situation = -1;
        if ($template) {
            foreach ($blocks as $index => $block) {
                // Running text, no "label: value" lines and no placeholders: those belong to the head box.
                if ($block['type'] === 'text' && $block['style'] === 'Information' && !$isFrame($block) && $inventedText($block)
                    && preg_match('/…|\.{3}/u', $block['text']) !== 1
                    && !array_filter(preg_split('/\R/u', $block['text']) ?: [], static fn(string $line): bool => $labelLines(trim($line)))) {
                    $situation = $index;
                    break;
                }
            }
        }
        $result = [];
        $removed = 0;
        foreach ($blocks as $index => $block) {
            if ($index !== $situation && ($invented($block) || $inventedText($block))) {
                $removed++;
                continue;
            }
            if ($block['type'] === 'text' && !$isCompletion($block)) {
                $block['text'] = self::faithfulRewording($block['text'], $originals);
            }
            // A new heading followed only by removed additions (up to the next other block) goes with them. The title
            // of the page (level 1) stays: it heads the whole page, not the removed addition below it.
            if ($block['type'] === 'heading' && (int) ($block['level'] ?? 0) > 1
                && !isset($ownLines[mb_strtolower(trim(preg_replace('/\s+/u', ' ', $block['text']) ?? $block['text']))])) {
                $next = $index + 1;
                $dropped = 0;
                while (isset($blocks[$next]) && $next !== $situation && ($invented($blocks[$next]) || $inventedText($blocks[$next]))) {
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
     * the original wording stays. The number of a task at the start of a line is no content: tasks carry no numbers
     * (rule T5). A text that comes from no single paragraph is left as it is.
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
        // The original comes back without the task number that rule T5 took away: the plugin only protects content.
        // Several numbered lines are steps within one task; they keep their numbers.
        $restored = preg_match_all('/^\h*' . self::TASK_WORD . '\d{1,2}[a-z]?[.):]\h+/mu', $original) > 1 ? $original : self::withoutTaskNumbers($original);
        foreach ($references($restored) as $reference) {
            if (!str_contains($kept, $reference)) {
                return $restored;
            }
        }
        $words = array_unique(self::longWords($original));
        $retained = count(array_filter($words, static fn(string $word): bool => isset($present[$word]))) / max(1, count($words));
        // Lines that are other paragraphs of the page word for word (a task's parts a), b) put into its box) are no
        // addition to this rewording: only the rest is measured against the original.
        $others = [];
        foreach ($originals as $element) {
            if ($element !== $best) {
                $others[$normalized(self::withoutTaskNumbers($element['text']))] = true;
                $others[$normalized($element['text'])] = true;
            }
        }
        $rest = implode("\n", array_filter(preg_split('/\R/u', $text) ?: [], static fn(string $line): bool => !isset($others[$normalized($line)])));
        return $retained >= 0.8 && mb_strlen($rest) <= 1.4 * mb_strlen($original) + 20 ? $text : $restored;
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
            if (preg_match('/^\h*' . self::TASK_WORD . '(\d{1,2}[a-z]?)[.):]\h/u', $block['question'], $match)) {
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
            // The solution part of the page (headed by the plugin's own heading) repeats the tasks with their answers.
            if ($element['kind'] === 'text' && ilLearningPageAssistantPlugin::startsWithOwnText($text, 'page_plan_solution_heading')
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
     * Whether an accordion holds solutions: all its sections bear the caption the plugin gives solutions
     * (saved_page_solution_caption, in any language of the prompt sets).
     */
    public static function solutionAccordion(DOMElement $node): bool
    {
        $captions = [];
        foreach ($node->getElementsByTagName('TabCaption') as $caption) {
            $captions[] = trim($caption->textContent);
        }
        return $captions && !array_filter($captions, static fn(string $caption): bool
            => !ilLearningPageAssistantPlugin::startsWithOwnText($caption, 'saved_page_solution_caption'));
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
        if ($element['kind'] === 'text' && preg_match('/^\h*' . self::TASK_WORD . '(\d{1,2}[a-z]?)[.)]\h+\S/u', $element['text'], $match)) {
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
        // A short abbreviated head line ("LF : 2", "LF 5/ LS 4a") written out on the page ("Lernfeld 5, Lernsituation
        // 4a"): for each part, the letters of the abbreviation stand in that order in a word followed by the same number.
        $parts = array_map('trim', preg_split('/\h*[\/,;]\h*/u', self::plain($text)) ?: []);
        $shorts = [];
        foreach ($parts as $part) {
            if (!preg_match('/\A(\p{L}{1,4})\.?\h*[:.]?\h*(\d{1,3}[a-z]?)\z/u', $part, $short)) {
                $shorts = [];
                break;
            }
            $shorts[] = $short;
        }
        if ($shorts) {
            $page = mb_strtolower(self::pageText($blocks, $elements));
            $written = static function (array $short) use ($page): bool {
                $letters = mb_str_split(mb_strtolower($short[1]));
                $pattern = '/(?<!\p{L})' . preg_quote($letters[0], '/') . implode('', array_map(static fn(string $letter): string
                    => '\p{L}*?' . preg_quote($letter, '/'), array_slice($letters, 1))) . '\p{L}*\h*:?\h*' . preg_quote($short[2], '/') . '(?![\p{L}\p{N}])/u';
                return preg_match($pattern, $page) === 1;
            };
            if (count(array_filter($shorts, $written)) === count($shorts)) {
                return true;
            }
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

    private static function label(array $element): bool
    {
        return !empty($element['suspect']) || ($element['kind'] === 'text' && preg_match_all('/\p{L}{4,}/u', $element['text']) < 4
            && ($element['heading'] > 0 || preg_match('/:\s*$/u', $element['text']) === 1));
    }

    private static function numbers(string $text): array
    {
        preg_match_all('/(?<![\p{L}\p{N}^_{])\d+(?:[.,]\d+)?(?![\p{L}}])/u',
            preg_replace('/\[tex\].*?\[\/tex\]/is', ' ', self::withoutTaskNumbers($text)) ?? $text, $matches);
        return array_values(array_unique($matches[0]));
    }

    /**
     * A text for the teacher with the internal ids of page elements ("p:14") replaced by what the teacher sees: the
     * first words of a text in quotation marks, otherwise the kind of element (an image, a table …).
     */
    public static function readablePlaces(string $text, array $elements): string
    {
        return (string) preg_replace_callback('/\b(p:\d+)\b/u', static function (array $match) use ($elements): string {
            $element = $elements[$match[1]] ?? null;
            if ($element === null) {
                return $match[1];
            }
            $plain = trim((string) preg_replace('/\s+/u', ' ', self::plain($element['text'])));
            if ($element['kind'] === 'text' && $plain !== '') {
                $words = preg_split('/\s+/u', $plain) ?: [];
                return ilLearningPageAssistantPlugin::text('place_quote', implode(' ', array_slice($words, 0, 6)) . (count($words) > 6 ? ' …' : ''));
            }
            return ilLearningPageAssistantPlugin::text('opt_kind_' . (in_array($element['kind'], ['media', 'table', 'accordion', 'question'], true) ? $element['kind'] : 'other'));
        }, $text);
    }

    /** A text without the task numbers at the start of its lines ("2. …", "Aufgabe 3: …"), which rule T5 removes. */
    private static function withoutTaskNumbers(string $text): string
    {
        return (string) preg_replace('/^\h*' . self::TASK_WORD . '\d{1,2}[a-z]?[.):]\h+/mu', '', $text);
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
                    if (preg_match('/^\h*' . self::TASK_WORD . '(\d+[a-z]?)[.)]\h+\S/u', $line, $match)) {
                        $found[$match[1]] ??= $id;
                    }
                }
                // A task that became an ILIAS question keeps its number in the question text.
                if ($element['kind'] === 'question' && preg_match('/(?:^|[\]–:]\h*)' . self::TASK_WORD . '(\d{1,2}[a-z]?)[.)]\h+\p{L}/u', $element['text'], $match)) {
                    $found[$match[1]] ??= $id;
                }
            }
            return $found;
        };
        // Tasks that became ILIAS questions take their solutions with them (into the feedback).
        $newQuestions = [];
        foreach ($new as $element) {
            if ($element['kind'] === 'question' && preg_match('/(?:^|[\]–:]\h*)' . self::TASK_WORD . '(\d{1,2}[a-z]?)[.)]\h+\p{L}/u', $element['text'], $match)) {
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
                if (preg_match('/^' . self::TASK_WORD . '(\d{1,2}[a-z]?)[.)]\h+(\S.*)$/u', $line, $task)) {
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
            if (!preg_match('/^\h*' . self::TASK_WORD . '(\d+[a-z]?)[.)]\h+(\S.*)$/u', $line, $task)) {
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
