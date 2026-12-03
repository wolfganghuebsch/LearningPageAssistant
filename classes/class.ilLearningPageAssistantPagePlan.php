<?php

declare(strict_types=1);

/**
 * The AI page plan (trial): the AI sees every page of a PDF as a picture together with the numbered text pieces of
 * the page and returns the structure – regions in reading order, what belongs to a task or a box, which pieces are
 * list entries, table cells or margin notes, and what is print decoration. It writes no text of its own: the page is
 * built from the numbered pieces, word for word. Pieces the plan leaves out come back where they belong.
 */
final class ilLearningPageAssistantPagePlan
{
    private const TYPES = ['heading', 'paragraph', 'list', 'table', 'image', 'note', 'solution', 'skip'];
    private const BOXES = ['', 'Information', 'Mnemonic', 'Attention', 'Example', 'Citation', 'Block'];
    private const ROLES = ['head', 'intro', 'material', 'instruction', 'subtask', 'answer', 'solution', 'other'];

    /** The content for the model: the numbered pieces as text, then the page pictures. */
    public static function input(array $plan): array
    {
        $lines = [];
        foreach ($plan['pages'] as $number => $page) {
            // The labels of the model input are language variables (ai_label_*).
            $lines[] = ilLearningPageAssistantPlugin::text('ai_label_pdf_page', (string) $number);
            $percent = static fn(float $value, float $size): int => (int) round(100 * $value / max(1.0, $size));
            foreach ($plan['fragments'] as $id => $fragment) {
                if ($fragment['page'] === $number) {
                    $lines[] = $id . ' [' . $percent($fragment['x0'], $page['width']) . ',' . $percent($fragment['y0'], $page['height']) . ','
                        . $percent($fragment['x1'] - $fragment['x0'], $page['width']) . ',' . $percent($fragment['y1'] - $fragment['y0'], $page['height'])
                        . '] ' . (!empty($fragment['ocr']) ? '~ ' : '') . $fragment['text'];
                }
            }
            foreach ($plan['images'] as $id => $image) {
                if ($image['page'] === $number) {
                    $lines[] = $id . ' [' . $percent($image['x0'], $page['width']) . ',' . $percent($image['y0'], $page['height']) . ','
                        . $percent($image['x1'] - $image['x0'], $page['width']) . ',' . $percent($image['y1'] - $image['y0'], $page['height'])
                        . '] ' . (!empty($image['link'])
                            ? ilLearningPageAssistantPlugin::text('ai_label_qr_link', $image['link'])
                            : ilLearningPageAssistantPlugin::text('ai_label_image'));
                }
            }
        }
        $content = [['type' => 'input_text', 'text' => ilLearningPageAssistantPlugin::JSON_MODE_MARKER . "\n" . implode("\n", $lines)]];
        foreach ($plan['pages'] as $page) {
            $content[] = ['type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,' . $page['image']];
        }
        return [['role' => 'user', 'content' => $content]];
    }

    public static function format(): array
    {
        $ids = ['type' => 'array', 'items' => ['type' => 'string']];
        return ['type' => 'json_schema', 'name' => 'page_plan', 'strict' => true, 'schema' => [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'regions', 'spelling'],
            'properties' => [
                'title' => ['type' => 'string'],
                'spelling' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['wrong', 'right'],
                    'properties' => ['wrong' => ['type' => 'string'], 'right' => ['type' => 'string']],
                ]],
                'regions' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'required' => ['type', 'level', 'task', 'box', 'entries', 'rows', 'note_for', 'role', 'uses', 'rewrite'],
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => self::TYPES],
                        'level' => ['type' => 'integer'],
                        'task' => ['type' => 'string'],
                        'box' => ['type' => 'string', 'enum' => self::BOXES],
                        'entries' => ['type' => 'array', 'items' => $ids],
                        'rows' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => $ids]],
                        'note_for' => ['type' => 'integer'],
                        'role' => ['type' => 'string', 'enum' => self::ROLES],
                        'uses' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'rewrite' => ['type' => 'string'],
                    ],
                ]],
            ],
        ]];
    }

    /**
     * Spelling (rule P-8): the AI names misspelt single words; the plugin replaces a word only where it stands as a whole
     * word, and only if the correction is a small change of the same word (at most two letters, or a fifth of a long
     * word), so that no word is exchanged for another. Every correction is reported to the teacher.
     */
    private static function correctSpelling(array $fragments, array $spelling): array
    {
        $corrected = [];
        foreach (array_slice($spelling, 0, 40) as $entry) {
            $wrong = is_array($entry) && is_string($entry['wrong'] ?? null) ? trim($entry['wrong']) : '';
            $right = is_array($entry) && is_string($entry['right'] ?? null) ? trim($entry['right']) : '';
            if ($wrong === '' || $right === '' || $wrong === $right || !preg_match('/^\p{L}[\p{L}-]*$/u', $wrong) || !preg_match('/^\p{L}[\p{L}-]*$/u', $right)) {
                continue;
            }
            $distance = levenshtein(mb_convert_encoding($wrong, 'ISO-8859-1', 'UTF-8'), mb_convert_encoding($right, 'ISO-8859-1', 'UTF-8'));
            if ($distance > max(2, intdiv(mb_strlen($wrong), 5))) {
                continue;
            }
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($wrong, '/') . '(?![\p{L}\p{N}])/u';
            $hit = false;
            foreach ($fragments as $id => $fragment) {
                $text = preg_replace($pattern, $right, $fragment['text'], -1, $count);
                if ($count > 0 && is_string($text)) {
                    $fragments[$id]['text'] = $text;
                    $hit = true;
                }
            }
            if ($hit) {
                $corrected[] = $wrong . ' → ' . $right;
            }
        }
        return [$fragments, $corrected];
    }

    private static function role(array $region): string
    {
        return in_array($region['role'] ?? null, self::ROLES, true) ? $region['role'] : 'other';
    }

    private static function taskKey(array $region): string
    {
        return is_string($region['task'] ?? null) ? trim($region['task']) : '';
    }

    /**
     * A subtitle of the head stays, even when the AI put it on skip: the head keeps its title and subtitles, only
     * organisational details go (see pdf_page_plan_prompt). A skipped line counts as a subtitle when it stands on
     * the first page right above or below a heading that the AI took from the head (role head), is bold as a whole,
     * has two words or more and no digit and no colon, and names no learning field or learning situation
     * (vocab_learning_field_labels, vocab_learning_situation_labels; the plugin writes those itself into the head
     * box). It becomes a heading of level 2 next to that heading. Every such line is logged.
     */
    private static function keepHeadSubtitles(array $regions, array $fragments): array
    {
        $labels = '/\b(?:' . ilLearningPageAssistantVocabulary::pattern('learning_field_labels') . '|'
            . ilLearningPageAssistantVocabulary::pattern('learning_situation_labels') . ')\b/iu';
        // The lines of the head headings, by region.
        $headLines = [];
        foreach ($regions as $index => $region) {
            if (($region['type'] ?? '') === 'heading' && self::role($region) === 'head') {
                foreach (array_merge([], ...array_filter(is_array($region['entries'] ?? null) ? $region['entries'] : [], 'is_array')) as $id) {
                    if (is_string($id) && ($fragments[$id]['page'] ?? 0) === 1) {
                        $headLines[] = ['region' => $index, 'piece' => $fragments[$id]];
                    }
                }
            }
        }
        if (!$headLines) {
            return $regions;
        }
        $inserts = [];
        foreach ($regions as $index => $region) {
            if (($region['type'] ?? '') !== 'skip' || !is_array($region['entries'] ?? null)) {
                continue;
            }
            foreach ($region['entries'] as $key => $ids) {
                if (!is_array($ids) || count($ids) !== 1 || !is_string($ids[0]) || !isset($fragments[$ids[0]])) {
                    continue;
                }
                $piece = $fragments[$ids[0]];
                $raw = trim((string) $piece['text']);
                $plain = trim(str_replace(['[str]', '[/str]'], '', $raw));
                if ($piece['page'] !== 1 || !preg_match('/^\[str\].*\[\/str\]\W*$/us', $raw) || str_contains(substr($raw, 5, -6), '[/str]')
                    || preg_match_all('/\p{L}{2,}/u', $plain) < 2 || preg_match('/[\d:]/u', $plain) || preg_match($labels, $plain)) {
                    continue;
                }
                // Right above or below a head heading: at most two and a half line heights apart.
                $height = max(1.0, $piece['y1'] - $piece['y0']);
                foreach ($headLines as $line) {
                    $distance = $line['piece']['y0'] - $piece['y0'];
                    if (abs($distance) <= 2.5 * $height) {
                        unset($regions[$index]['entries'][$key]);
                        $inserts[] = ['at' => $line['region'], 'before' => $distance > 0, 'region' => ['type' => 'heading', 'level' => 2,
                            'task' => '', 'box' => '', 'entries' => [[$ids[0]]], 'rows' => [], 'note_for' => -1, 'role' => 'head', 'uses' => [], 'rewrite' => '']];
                        ilLearningPageAssistantLog::info('Page plan: head subtitle kept that the AI had skipped: ' . $plain);
                        break;
                    }
                }
            }
            $regions[$index]['entries'] = array_values($regions[$index]['entries']);
        }
        // The kept subtitles go next to their heading, from the back so that the positions stay right.
        usort($inserts, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);
        foreach ($inserts as $insert) {
            $position = $insert['at'] + ($insert['before'] ? 0 : 1);
            // A margin note names the index of its region (note_for): it moves along.
            foreach ($regions as $index => $region) {
                if (is_int($region['note_for'] ?? null) && $region['note_for'] >= $position) {
                    $regions[$index]['note_for']++;
                }
            }
            array_splice($regions, $position, 0, [$insert['region']]);
        }
        return $regions;
    }

    /**
     * The order of the learning page is the order of the sheet, as the plan gives it: nothing is moved, so that the
     * page shows material, work orders and solutions where the original has them.
     */
    private static function readingOrder(array $regions): array
    {
        return array_keys($regions);
    }

    /**
     * Teachers often put the solutions on the next page: the same sheet once more, its tasks now with the answers.
     * On a learning page the two copies would run into each other, so the second one gets a heading of level 1 of its
     * own (language variable page_plan_solution_heading).
     *
     * The second copy starts at the first block that repeats an earlier text (the head of the sheet or a task) when
     * no solution stands before it and solutions follow it. A repeat counts only with some words in it, so that a
     * short label such as "a)" never starts a copy.
     */
    private static function markSolutionPart(array $blocks): array
    {
        $normal = static fn(string $text): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($text)));
        $seen = [];
        foreach ($blocks as $index => $block) {
            if (!empty($block['solution'])) {
                // A solution before any repeat: the sheet has its solutions in place, there is no second copy.
                return $blocks;
            }
            $text = $normal((string) ($block['text'] ?? ''));
            if (preg_match_all('/\p{L}/u', $text) < 12) {
                continue;
            }
            if (!isset($seen[$text])) {
                $seen[$text] = true;
                continue;
            }
            // The first repeat: it starts the second copy if solutions follow.
            $rest = array_slice($blocks, $index);
            if (!array_filter($rest, static fn(array $later): bool => !empty($later['solution']))) {
                return $blocks;
            }
            $heading = ['text' => ilLearningPageAssistantPlugin::text('page_plan_solution_heading'), 'heading' => 1, 'solutionPart' => true,
                'callout' => '', 'imageIds' => []];
            return [...array_slice($blocks, 0, $index), $heading, ...$rest];
        }
        return $blocks;
    }

    /**
     * Model solutions almost always stand at the end of the document, often under a heading of their own ("Lösungen",
     * "Musterlösung", "Erwartungshorizont"; the words are the language variable page_plan_solution_words). Such a
     * heading after the tasks starts the solution part: it becomes the heading of level 1 that closes the page, and
     * what follows it stays where it is, as plain text under it (no task box, no accordion of its own).
     */
    private static function markSolutionHeading(array $blocks): array
    {
        $words = array_filter(array_map('trim', explode('|', ilLearningPageAssistantPlugin::text('page_plan_solution_words'))));
        if ($words === []) {
            return $blocks;
        }
        // The word stands alone or leads a reference ("Lösungen:", "Lösung zu Aufgabe 2", "Lösungen 1–3"), so that a
        // task heading such as "Lösung einer Gleichung" never counts.
        $pattern = '/^(?:\d{1,2}[.)]?\h*)?(?:' . implode('|', array_map(static fn(string $word): string => preg_quote($word, '/'), $words)) . ')'
            . '(?:\h*[:–-].*|\h+(?:zu|zur|zum|für|for|to)\b.*|\h+\d.*)?$/iu';
        $blocks = array_values($blocks);
        $before = false;
        foreach ($blocks as $index => $block) {
            $plain = trim((string) preg_replace('/\[\/?str\]/', '', (string) ($block['text'] ?? '')));
            // A heading at the very top (the title of a solution sheet) opens no solution part: tasks must come first.
            if ($before && (int) ($block['heading'] ?? 0) > 0 && preg_match_all('/\S+/u', $plain) <= 6 && preg_match($pattern, $plain)) {
                $blocks[$index] = ['text' => $plain, 'heading' => 1, 'solutionPart' => true, 'callout' => '', 'imageIds' => []];
                foreach (array_slice(array_keys($blocks), $index + 1) as $later) {
                    unset($blocks[$later]['task'], $blocks[$later]['solution']);
                }
                return $blocks;
            }
            $before = $before || ((int) ($block['heading'] ?? 0) === 0 && empty($block['head']) && $plain !== '');
        }
        return $blocks;
    }

    /**
     * Answer detector ("Musterlösungsdetektor"): a sheet that was filled in (by a learner, or by the teacher as the
     * model answer) holds the answers right under the tasks. On the learning page they move to the end, under the
     * heading "Lösungen" (page_plan_solution_heading), each group led by the task it answers
     * (page_plan_solution_for), so that the tasks stay open to work on.
     *
     * An answer is recognised by its font, not by its colour alone (the display colour of the page says nothing):
     * the printed sheet uses the fonts of its headings and work orders; text set wholly in another font family or
     * another colour was filled in later. Text the plan itself marks as a solution counts as well. In a table only the
     * filled cells are answers: the table stays with these cells empty, and its filled copy goes to the solutions.
     * Nothing moves when the sheet shows no work order with a known font to compare with.
     */
    private static function moveFilledAnswers(array $blocks): array
    {
        $templateRoles = ['head', 'intro', 'material', 'instruction', 'subtask'];
        // The fonts of the printed sheet: those of the headings and of the text the plan calls work order or material.
        $families = [];
        $colours = [];
        $compared = false;
        foreach ($blocks as $block) {
            $printed = (int) ($block['heading'] ?? 0) > 0 || (!isset($block['rows']) && in_array($block['_role'] ?? '', $templateRoles, true));
            if (!$printed || !is_array($block['_fonts'] ?? null)) {
                continue;
            }
            foreach ($block['_fonts'] as $font) {
                [$family, $colour] = explode('|', $font, 2) + [1 => ''];
                $families[$family] = true;
                $colours[$colour] = true;
            }
            $compared = $compared || ((int) ($block['heading'] ?? 0) === 0 && $block['_fonts'] !== []);
        }
        // Fonts that were filled in: all of them differ from the printed sheet in family or colour. White text stands
        // on coloured bars (table heads) and is always part of the print.
        $filled = static function (?array $fonts) use ($families, $colours, $compared): bool {
            if (!$compared || !is_array($fonts) || $fonts === []) {
                return false;
            }
            foreach ($fonts as $font) {
                [$family, $colour] = explode('|', $font, 2) + [1 => ''];
                if ($colour === '#ffffff' || (isset($families[$family]) && isset($colours[$colour]))) {
                    return false;
                }
            }
            return true;
        };
        $kept = [];
        $answers = [];
        // The block that an answer belongs to: the last kept block with text before it (the task or its heading).
        $reference = null;
        foreach ($blocks as $block) {
            $plain = trim((string) preg_replace('/\[\/?str\]/', '', (string) ($block['text'] ?? '')));
            if (isset($block['rows'])) {
                $rows = $block['rows'];
                $copy = false;
                foreach ($block['_cells'] ?? [] as $row => $cells) {
                    if ($row < (int) ($block['headerRows'] ?? 0)) {
                        continue;
                    }
                    foreach ($cells as $column => $fonts) {
                        if (trim((string) ($rows[$row][$column] ?? '')) !== '' && $filled($fonts)) {
                            $rows[$row][$column] = '';
                            $copy = true;
                        }
                    }
                }
                if ($copy) {
                    // The table stays on the sheet with its filled cells empty; the filled table is the solution.
                    $answers[] = [$reference, $block];
                    $block['rows'] = $rows;
                    $block['text'] = implode("\n", array_map(static fn(array $row): string => implode(' | ', $row), $rows));
                }
                $kept[] = $block;
                $reference = count($kept) - 1;
                continue;
            }
            $isAnswer = (int) ($block['heading'] ?? 0) === 0 && empty($block['head']) && ($block['imageIds'] ?? []) === [] && $plain !== ''
                && (!empty($block['solution'])
                    || (($block['callout'] ?? '') === '' && !in_array($block['_role'] ?? '', $templateRoles, true) && $filled($block['_fonts'] ?? null)));
            if ($isAnswer) {
                $answers[] = [$reference, $block];
                continue;
            }
            $kept[] = $block;
            if ($plain !== '') {
                $reference = count($kept) - 1;
            }
        }
        if ($answers === []) {
            return $blocks;
        }
        $kept[] = ['text' => ilLearningPageAssistantPlugin::text('page_plan_solution_heading'), 'heading' => 1, 'solutionPart' => true,
            'callout' => '', 'imageIds' => []];
        $last = false;
        foreach ($answers as [$at, $answer]) {
            // Each group of answers is led by the task it answers, as a heading of level 3, shortened if long.
            if ($at !== $last && $at !== null) {
                $task = trim((string) preg_replace(['/\[\/?str\]/', '/\s+/u'], ['', ' '], (string) $kept[$at]['text']));
                if (isset($kept[$at]['rows'])) {
                    $task = trim((string) preg_replace('/\s+/u', ' ', implode(' ', $kept[$at]['rows'][0] ?? [])));
                }
                // A bare label such as "Aufgaben:" names no task: the heading above it does ("Aufgabe 1: …").
                if (self::isTaskLabel($task)) {
                    for ($up = $at - 1; $up >= 0; $up--) {
                        if ((int) ($kept[$up]['heading'] ?? 0) > 0 && empty($kept[$up]['solutionPart'])) {
                            $task = trim((string) preg_replace(['/\[\/?str\]/', '/\s+/u'], ['', ' '], (string) $kept[$up]['text']));
                            break;
                        }
                    }
                }
                $kept[] = ['text' => ilLearningPageAssistantPlugin::text('page_plan_solution_for', mb_strimwidth($task, 0, 90, '…')),
                    'heading' => 3, 'callout' => '', 'imageIds' => []];
            }
            $last = $at;
            // Under "Lösungen" the answer is plain text: no task box, no solution accordion of its own.
            unset($answer['task'], $answer['solution']);
            $answer['callout'] = '';
            $kept[] = $answer;
        }
        return $kept;
    }

    /**
     * The head of the sheet (role "head": title, subtitle, often a table of three cells across the top) opens the
     * learning page with its headings, sorted by level. Anything else in the head (details such as class or learning
     * field) belongs to the paper sheet and never goes onto the learning page, not even as a box. The head of the
     * first page stays; on further pages a head repeats the first one and is left out, except for a new heading
     * (such as "Lösung").
     */
    private static function arrangeHead(array $blocks): array
    {
        $first = [];
        $known = [];
        $rest = [];
        $normal = static fn(string $text): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($text)));
        $started = false;
        foreach ($blocks as $block) {
            $isHead = !empty($block['head']) && !isset($block['task']) && trim((string) $block['text']) !== '';
            unset($block['head']);
            if (!$isHead) {
                // The head of the first page ends with the first block that does not belong to it.
                $started = $started || $first !== [];
                $rest[] = $block;
                continue;
            }
            // Only the headings of the head go onto the learning page; its other details are left out.
            if ((int) $block['heading'] === 0) {
                continue;
            }
            $key = $normal((string) $block['text']);
            if (!$started) {
                $first[] = $block;
                $known[$key] = true;
            } elseif (!isset($known[$key])) {
                $rest[] = $block;
            }
        }
        if ($first === []) {
            return $rest;
        }
        $headings = $first;
        usort($headings, static fn(array $a, array $b): int => (int) $a['heading'] <=> (int) $b['heading']);
        return [...$headings, ...$rest];
    }

    /**
     * Pictures that stand side by side on the original (on the same page, overlapping in height by at least half)
     * stay side by side: consecutive picture blocks of such a row become one block with all of them from left to
     * right, marked as a row ("imageRow"), which the page shows in columns.
     */
    private static function pictureRows(array $blocks, array $images): array
    {
        $picture = static fn(array $block): bool => trim((string) ($block['text'] ?? '')) === '' && !isset($block['rows'])
            && ($block['imageIds'] ?? []) !== [] && !array_diff($block['imageIds'], array_keys($images));
        $besides = static function (string $a, string $b) use ($images): bool {
            [$first, $second] = [$images[$a], $images[$b]];
            $overlap = min($first['y1'], $second['y1']) - max($first['y0'], $second['y0']);
            $smaller = min($first['y1'] - $first['y0'], $second['y1'] - $second['y0']);
            return $first['page'] === $second['page'] && $smaller > 0 && $overlap >= 0.5 * $smaller;
        };
        $result = [];
        foreach ($blocks as $block) {
            $last = count($result) - 1;
            if ($last >= 0 && $picture($block) && $picture($result[$last])
                && ($block['task'] ?? null) === ($result[$last]['task'] ?? null) && ($block['callout'] ?? '') === ($result[$last]['callout'] ?? '')
                && $besides(end($result[$last]['imageIds']), $block['imageIds'][0])) {
                $ids = array_merge($result[$last]['imageIds'], $block['imageIds']);
                usort($ids, static fn(string $a, string $b): int => $images[$a]['x0'] <=> $images[$b]['x0']);
                $result[$last]['imageIds'] = $ids;
                $result[$last]['imageRow'] = true;
                continue;
            }
            $result[] = $block;
        }
        return $result;
    }

    /**
     * Builds the import draft from the plan: the blocks of the learning page, each with the original text of its
     * pieces. Returns null if the answer is no plan at all.
     */
    public static function build(mixed $answer, array $plan, string $fallbackTitle): ?array
    {
        if (!is_array($answer) || !is_array($answer['regions'] ?? null) || !$answer['regions']) {
            return null;
        }
        [$plan['fragments'], $corrected] = self::correctSpelling($plan['fragments'], is_array($answer['spelling'] ?? null) ? $answer['spelling'] : []);
        $fragments = $plan['fragments'];
        $used = [];
        $take = static function (array $ids) use ($fragments, &$used): array {
            $taken = [];
            foreach ($ids as $id) {
                if (is_string($id) && isset($fragments[$id]) && !isset($used[$id])) {
                    $used[$id] = true;
                    $taken[] = $id;
                }
            }
            return $taken;
        };
        $join = static function (array $ids) use ($fragments): string {
            $text = '';
            foreach ($ids as $id) {
                $part = $fragments[$id]['text'];
                if ($text === '') {
                    $text = $part;
                } elseif (preg_match('/\p{Ll}-$/u', $text) && preg_match('/^\p{Ll}/u', $part)) {
                    // A word divided at the line end is joined again.
                    $text = mb_substr($text, 0, -1) . $part;
                } else {
                    $text .= ' ' . $part;
                }
            }
            return trim(ilLearningPageAssistantPdf::degreeSigns($text));
        };
        // The fonts of some pieces (see ilLearningPageAssistantPdf::markWordFonts), for the answer detector: null when
        // a piece with letters has no known font, so that such a block is never taken for a filled-in answer.
        $fontsOf = static function (array $ids) use ($fragments): ?array {
            $fonts = [];
            foreach ($ids as $id) {
                $piece = $fragments[$id] ?? null;
                if ($piece === null || !preg_match('/[\p{L}\p{N}]/u', str_replace(['[str]', '[/str]'], '', $piece['text']))) {
                    continue;
                }
                if (!is_array($piece['fonts'] ?? null) || $piece['fonts'] === []) {
                    return null;
                }
                $fonts = array_merge($fonts, $piece['fonts']);
            }
            return array_values(array_unique($fonts));
        };
        $blocks = [];
        $origin = [];
        $regionBlock = [];
        $notes = [];
        $tasks = [];
        $placedImages = [];
        $regions = self::keepHeadSubtitles(array_values(array_filter($answer['regions'], 'is_array')), $fragments);
        // Text that OCR read inside a picture which the page shows as a picture (the caption or the axis labels
        // of a diagram) is already in the picture; written once more it would stand twice.
        $shownPictures = [];
        foreach ($regions as $region) {
            if (($region['type'] ?? '') === 'image') {
                foreach (array_merge([], ...array_filter(is_array($region['entries'] ?? null) ? $region['entries'] : [], 'is_array')) as $id) {
                    if (is_string($id) && isset($plan['images'][$id])) {
                        $shownPictures[] = $plan['images'][$id];
                    }
                }
            }
        }
        $inPicture = static function (string $id) use ($fragments, $shownPictures): bool {
            $piece = $fragments[$id] ?? null;
            if ($piece === null || empty($piece['ocr'])) {
                return false;
            }
            $x = ($piece['x0'] + $piece['x1']) / 2;
            $y = ($piece['y0'] + $piece['y1']) / 2;
            foreach ($shownPictures as $picture) {
                if ($picture['page'] === $piece['page'] && $x >= $picture['x0'] && $x <= $picture['x1'] && $y >= $picture['y0'] && $y <= $picture['y1']) {
                    return true;
                }
            }
            return false;
        };
        foreach (self::readingOrder($regions) as $index) {
            $region = $regions[$index];
            if (!in_array($region['type'] ?? null, self::TYPES, true)) {
                continue;
            }
            $type = $region['type'];
            $role = self::role($region);
            $entries = array_values(array_filter(is_array($region['entries'] ?? null) ? $region['entries'] : [], 'is_array'));
            $taskKey = self::taskKey($region);
            $task = $taskKey === '' ? null : ($tasks[$taskKey] ??= count($tasks) + 1);
            // The material of a task and its solution stand outside the task box, directly with it.
            if (in_array($role, ['material', 'solution', 'intro', 'head'], true) || $type === 'solution') {
                $task = null;
            }
            $box = in_array($region['box'] ?? '', self::BOXES, true) ? (string) $region['box'] : '';
            $base = ['heading' => 0, 'callout' => $task === null ? $box : '', 'imageIds' => []]
                + ($task !== null ? ['task' => $task] : []);
            $add = static function (array $block, array $ids) use (&$blocks, &$origin, &$regionBlock, $index, $role): void {
                // The role of the region stays with the block until the answer detector has run (see moveFilledAnswers).
                $block['_role'] = $role;
                $blocks[] = $block;
                $origin[] = $ids;
                $regionBlock[$index] = count($blocks) - 1;
            };
            if ($type === 'skip') {
                foreach ($entries as $ids) {
                    $take($ids);
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($plan['images'][$id])) {
                            // A logo, a QR code or another picture of the print layout is left out on purpose.
                            $placedImages[$id] = true;
                        }
                    }
                }
                continue;
            }
            if ($type === 'image') {
                foreach ($entries as $ids) {
                    foreach ($ids as $id) {
                        if (is_string($id) && isset($plan['images'][$id]) && !isset($placedImages[$id])) {
                            $placedImages[$id] = true;
                            $add(['text' => ''] + ['imageIds' => [$id]] + $base, []);
                        }
                    }
                }
                continue;
            }
            if ($type === 'table') {
                $rows = [];
                $all = [];
                // The fonts of every cell, row by row, for the answer detector (see moveFilledAnswers).
                $cellFonts = [];
                foreach (is_array($region['rows'] ?? null) ? $region['rows'] : [] as $row) {
                    $cells = [];
                    $fontRow = [];
                    foreach (is_array($row) ? $row : [] as $cell) {
                        $ids = $take(is_array($cell) ? $cell : []);
                        $all = array_merge($all, $ids);
                        $cells[] = $join($ids);
                        $fontRow[] = $fontsOf($ids);
                    }
                    if ($cells) {
                        $rows[] = $cells;
                        $cellFonts[] = $fontRow;
                    }
                }
                if (!$rows || !$all) {
                    continue;
                }
                $width = max(array_map('count', $rows));
                $rows = array_map(static fn(array $row): array => array_pad($row, $width, ''), $rows);
                $add(['text' => implode("\n", array_map(static fn(array $row): string => implode(' | ', $row), $rows)), 'rows' => $rows,
                    'headerRows' => ilLearningPageAssistantLearningModule::looksLikeHeaderRow($rows) ? 1 : 0, '_cells' => $cellFonts] + $base, $all);
                continue;
            }
            if ($type === 'note') {
                foreach ($entries as $ids) {
                    $ids = $take($ids);
                    if ($ids) {
                        $notes[] = [(int) ($region['note_for'] ?? -1), $join($ids), $ids, $index];
                    }
                }
                continue;
            }
            // Every entry of a list is a block of its own. The entries of any other region are the lines of the
            // original (a) and b), the names of a short enumeration, numbered steps of a solution): they stay lines,
            // one paragraph each, instead of running together.
            $lines = [];
            $mailText = null;
            if ($type !== 'list' && $type !== 'heading' && count($entries) === 1) {
                // A quoted e-mail or letter keeps the lines of the original: header lines, salutation, paragraphs,
                // closing and name (see mailText).
                $mailIds = array_values(array_filter($entries[0], static fn(mixed $id): bool
                    => is_string($id) && isset($fragments[$id]) && !isset($used[$id])));
                if ($mailIds && ($box === 'Citation' || ilLearningPageAssistantOptimizer::looksLikeMail($join($mailIds)))) {
                    $mailText = self::mailText($mailIds, $fragments, $join);
                }
            }
            if ($type !== 'list' && count($entries) > 1) {
                foreach ($entries as $entryIds) {
                    $lines[] = array_values(array_filter($entryIds, static fn(mixed $id): bool => is_string($id) && isset($fragments[$id]) && !isset($used[$id])));
                }
                $lines = array_values(array_filter($lines));
            } elseif ($type === 'heading' && count($entries) === 1) {
                // A heading set in lines one below the other (a topic above the title in the head of the sheet)
                // keeps its lines: a piece that starts below the previous one begins a new line.
                $bottom = null;
                foreach ($entries[0] as $id) {
                    if (!is_string($id) || !isset($fragments[$id]) || isset($used[$id])) {
                        continue;
                    }
                    $piece = $fragments[$id];
                    if ($bottom === null || $piece['y0'] >= $bottom - 2) {
                        $lines[] = [];
                    }
                    $lines[count($lines) - 1][] = $id;
                    $bottom = $piece['y1'];
                }
            } elseif (count($entries) === 1) {
                // A paragraph whose lines start with a), b) or 1., 2. keeps these parts on lines of their own, as on
                // the sheet; lines that only wrap the text before them run on.
                $bottom = null;
                foreach ($entries[0] as $id) {
                    if (!is_string($id) || !isset($fragments[$id]) || isset($used[$id])) {
                        continue;
                    }
                    $piece = $fragments[$id];
                    $newLine = $bottom === null || $piece['y0'] >= $bottom - 2;
                    if ($bottom === null || ($newLine && preg_match('/^\h*(?:\[str\])?(?:[a-z]\)|\d{1,2}[.)])\h/u', $piece['text']))) {
                        $lines[] = [];
                    }
                    $lines[count($lines) - 1][] = $id;
                    $bottom = $piece['y1'];
                }
            }
            foreach ($type === 'list' ? $entries : [array_merge([], ...$entries)] as $ids) {
                $ids = $take($ids);
                $inside = array_values(array_filter($ids, $inPicture));
                $ids = array_values(array_diff($ids, $inside));
                // A short piece in the margin beside the paragraph (a paragraph reference) goes to its end in brackets.
                $margin = [];
                if (count($ids) > 1) {
                    $right = max(array_map(static fn(string $id): float => $fragments[$id]['x1'], $ids));
                    foreach ($ids as $position => $id) {
                        $piece = $fragments[$id];
                        $others = array_diff($ids, [$id]);
                        $edge = max(array_map(static fn(string $other): float => $fragments[$other]['x1'], $others));
                        $width = (float) ($plan['pages'][$piece['page']]['width'] ?? 0);
                        if ($width > 0 && $piece['x0'] > 0.55 * $width && $piece['x0'] >= $edge - 15 && preg_match_all('/\S+/u', $piece['text']) <= 4
                            && $piece['x1'] >= $right - 1) {
                            $margin[] = $id;
                            unset($ids[$position]);
                        }
                    }
                    $ids = array_values($ids);
                }
                $text = $mailText !== null && !$margin && !$inside ? $mailText : ((count($lines) > 1
                    ? implode("\n", array_filter(array_map(static fn(array $line): string
                        => $join(array_values(array_diff($line, $margin, $inside))), $lines)))
                    : $join($ids)) . ($margin ? ' (' . $join($margin) . ')' : ''));
                $ids = array_merge($ids, $margin);
                // A bare answer placeholder ("1)") carries nothing. Task labels, numbers and the wording of work
                // orders stay as on the sheet: the import rebuilds the original and rewrites nothing.
                if (preg_match('/^\h*(?:\d{1,2}|[a-z])[.)]\h*$/u', $text) || $text === '') {
                    continue;
                }
                if ($type === 'list') {
                    // A list entry starts with its marker; a bullet glyph of the PDF becomes "• " (a bold mark "[str]" stays).
                    $text = preg_match('/^(?:\d{1,2}[.)]|[a-z][.)]|[ivx]{1,4}[.)])\h/u', $text)
                        ? $text : '• ' . ltrim((string) preg_replace('/^[^\p{L}\p{N}„"\'(\[]+/u', '', $text));
                }
                $add(['text' => $text,
                    'heading' => $type === 'heading' ? max(1, min(3, (int) ($region['level'] ?? 2))) : 0]
                    + ($type === 'list' ? ['listItem' => true] : [])
                    + ($role === 'head' ? ['head' => true] : [])
                    + ($type === 'solution' || $role === 'solution' ? ['solution' => true] : [])
                    + $base, $ids);
            }
        }
        // Margin notes follow the paragraph they stand beside, as a reference in brackets.
        $noteBlocks = [];
        foreach ($notes as [$target, $text, $ids, $index]) {
            $at = $regionBlock[$target] ?? null;
            if ($at === null) {
                for ($i = $index - 1; $i >= 0 && $at === null; $i--) {
                    $at = $regionBlock[$i] ?? null;
                }
            }
            // Only a short reference is a margin note; a longer text (an info box beside the text) stays a box of its own.
            if ($at === null || isset($blocks[$at]['rows']) || $blocks[$at]['text'] === '' || preg_match_all('/\S+/u', $text) > 6) {
                $noteBlocks[$at ?? -1][] = ['text' => $text, 'heading' => 0, 'callout' => preg_match_all('/\S+/u', $text) > 6 ? 'Information' : '',
                    'imageIds' => [], 'origin' => $ids, '_role' => 'other', '_fonts' => $fontsOf($ids)];
                continue;
            }
            $blocks[$at]['text'] .= ' (' . $text . ')';
            $origin[$at] = array_merge($origin[$at], $ids);
        }
        // Every block now holds all its pieces: their fonts go with it to the answer detector.
        foreach ($blocks as $blockIndex => $block) {
            $blocks[$blockIndex]['_fonts'] = $fontsOf($origin[$blockIndex] ?? []);
        }
        // Text the plan did not place comes back after the block that holds the piece just before it.
        $restored = [];
        $order = array_keys($fragments);
        $missing = array_values(array_diff($order, array_keys($used)));
        if (count($missing) > 0.4 * count($order)) {
            return null;
        }
        $position = array_flip($order);
        $holder = [];
        foreach ($origin as $blockIndex => $ids) {
            foreach ($ids as $id) {
                $holder[$id] = $blockIndex;
            }
        }
        $insertions = [];
        foreach ($noteBlocks as $at => $added) {
            foreach ($added as $block) {
                foreach ($block['origin'] as $id) {
                    $holder[$id] = $at;
                }
                unset($block['origin']);
                $insertions[$at][] = $block;
            }
        }
        $run = [];
        $flush = static function () use (&$run, &$insertions, &$restored, $order, $position, $holder, $join, $fontsOf): void {
            if (!$run) {
                return;
            }
            $after = -1;
            for ($i = $position[$run[0]] - 1; $i >= 0; $i--) {
                if (isset($holder[$order[$i]])) {
                    $after = $holder[$order[$i]];
                    break;
                }
            }
            $text = $join($run);
            $insertions[$after][] = ['text' => $text, 'heading' => 0, 'callout' => '', 'imageIds' => [], '_role' => 'other', '_fonts' => $fontsOf($run)];
            $restored[] = $text;
            $run = [];
        };
        foreach ($order as $id) {
            if (in_array($id, $missing, true)) {
                if ($run && $position[$id] !== $position[$run[count($run) - 1]] + 1) {
                    $flush();
                }
                $run[] = $id;
            } else {
                $flush();
            }
        }
        $flush();
        // Pictures the plan did not place follow the text above them on their page.
        foreach ($plan['images'] as $id => $image) {
            if (isset($placedImages[$id])) {
                continue;
            }
            // The last placed piece that comes before the picture: on an earlier page, or above it on its page.
            $after = -1;
            foreach ($order as $fragmentId) {
                $fragment = $fragments[$fragmentId];
                if ($fragment['page'] > $image['page'] || ($fragment['page'] === $image['page'] && $fragment['y1'] > $image['y0'] + 2)) {
                    break;
                }
                $after = $holder[$fragmentId] ?? $after;
            }
            $insertions[$after][] = ['text' => '', 'heading' => 0, 'callout' => '', 'imageIds' => [$id]];
        }
        $result = $insertions[-1] ?? [];
        foreach ($blocks as $blockIndex => $block) {
            $result[] = $block;
            foreach ($insertions[$blockIndex] ?? [] as $inserted) {
                // Restored text inside a task stays in the task.
                if (isset($block['task']) && isset($blocks[$blockIndex + 1]['task']) && $blocks[$blockIndex + 1]['task'] === $block['task']) {
                    $inserted['task'] = $block['task'];
                }
                $result[] = $inserted;
            }
        }
        // QR codes become links (rule A7).
        $result = ilLearningPageAssistantPdf::linkQrCodes($result, array_filter(array_map(
            static fn(array $image): ?string => $image['link'] ?? null, $plan['images'])));
        if (!array_filter(array_column($result, 'text'))) {
            return null;
        }
        $result = self::pictureRows($result, $plan['images']);
        // Solutions get a part of their own under the heading "Lösungen": a second copy of the sheet with its answers,
        // a solution part that the sheet already has at its end, or else the answers filled in on the sheet itself
        // (see moveFilledAnswers).
        $parted = self::markSolutionPart($result);
        if (count($parted) === count($result)) {
            $parted = self::markSolutionHeading($result);
            if (!array_filter($parted, static fn(array $block): bool => !empty($block['solutionPart']))) {
                $parted = self::moveFilledAnswers($result);
            }
        }
        $result = $parted;
        // The notes of the answer detector are not part of the draft.
        $result = array_map(static function (array $block): array {
            unset($block['_fonts'], $block['_role'], $block['_cells']);
            return $block;
        }, $result);
        $result = self::arrangeHead($result);
        $sheetTitle = is_string($answer['title'] ?? null) && preg_match_all('/\p{L}/u', $answer['title']) >= 3
            ? mb_substr(trim($answer['title']), 0, 120) : '';
        $title = $sheetTitle !== '' ? $sheetTitle : $fallbackTitle;
        // The title of the sheet heads the page, as on the original and on the pattern pages. The heading of the
        // solution part does not count: it closes the page and is no title.
        if ($sheetTitle !== '' && !array_filter($result, static fn(array $block): bool
            => (int) ($block['heading'] ?? 0) === 1 && empty($block['solutionPart']))) {
            array_unshift($result, ['text' => $sheetTitle, 'heading' => 1, 'callout' => '', 'imageIds' => []]);
        }
        $result = array_map(static function (array $block): array {
            unset($block['solutionPart']);
            return $block;
        }, $result);
        // The learning field and the learning situation of the head ("LF 5 / LS 4a") stay on the page, in a box
        // below the headings of the head, although its other details (learning group, teacher, date) are left out.
        $designation = self::headDesignation($fragments, $result);
        if ($designation !== null) {
            // After the last title (level 1) among the headings at the top, before the first section heading.
            $at = 0;
            for ($i = 0; isset($result[$i]) && (int) ($result[$i]['heading'] ?? 0) > 0; $i++) {
                if ((int) $result[$i]['heading'] === 1) {
                    $at = $i + 1;
                }
            }
            array_splice($result, $at, 0, [['text' => $designation, 'heading' => 0, 'callout' => 'Information', 'imageIds' => []]]);
        }
        return ['title' => $title, 'text' => implode("\n", array_column($result, 'text')), 'blocks' => $result,
            'restored' => $restored, 'planned' => true, 'spelling' => $corrected];
    }

    /**
     * The lines of a quoted e-mail or letter from its pieces: a new line where the original has one and it begins
     * a header line (vocab_mail_header_labels), the salutation (vocab_mail_salutations) or the closing
     * (vocab_mail_closings), follows the salutation, or belongs to the name below the closing; an empty line where
     * the original leaves a gap (a new paragraph); lines that only wrap the text run on. No word is changed.
     */
    private static function mailText(array $ids, array $fragments, callable $join): string
    {
        $starts = '/^\h*(?:\[str\])?(?:' . ilLearningPageAssistantVocabulary::pattern('mail_header_labels') . '\h*(?:\[\/str\])?\h*:|'
            . ilLearningPageAssistantVocabulary::pattern('mail_salutations') . '\b|' . ilLearningPageAssistantVocabulary::pattern('mail_closings') . ')/u';
        $closing = '/' . ilLearningPageAssistantVocabulary::pattern('mail_closings') . '/u';
        // A salutation line ("Hallo Frau Krause,"): the text after its comma begins a new line.
        $salutation = '/^\h*(?:\[str\])?' . ilLearningPageAssistantVocabulary::pattern('mail_salutations') . '\b[^,]{0,60},\h*$/u';
        // The usual distance of two lines: the median step from one line to the next.
        $steps = [];
        $previous = null;
        foreach ($ids as $id) {
            if ($previous !== null && $fragments[$id]['page'] === $fragments[$previous]['page'] && $fragments[$id]['y0'] > $fragments[$previous]['y0'] + 1) {
                $steps[] = $fragments[$id]['y0'] - $fragments[$previous]['y0'];
            }
            $previous = $id;
        }
        sort($steps);
        $step = $steps ? $steps[intdiv(count($steps), 2)] : 0.0;
        $lines = [[]];
        $breaks = [];
        $previous = null;
        $afterClosing = false;
        foreach ($ids as $id) {
            $piece = $fragments[$id];
            if ($previous !== null) {
                $last = $fragments[$previous];
                $newLine = $piece['page'] !== $last['page'] || $piece['y0'] >= $last['y1'] - 2;
                $gap = $piece['page'] === $last['page'] && $step > 0 && $piece['y0'] - $last['y0'] >= 1.8 * $step;
                $lineText = $join(end($lines));
                if ($newLine && ($gap || preg_match($starts, $piece['text']) || preg_match($salutation, $lineText)
                    || $afterClosing)) {
                    $breaks[] = $gap ? "\n\n" : "\n";
                    $lines[] = [];
                }
            }
            $lines[count($lines) - 1][] = $id;
            $afterClosing = $afterClosing || preg_match($closing, str_replace(['[str]', '[/str]'], '', $piece['text'])) === 1;
            $previous = $id;
        }
        $text = '';
        foreach ($lines as $index => $line) {
            $text .= ($index > 0 ? $breaks[$index - 1] : '') . $join($line);
        }
        return $text;
    }

    /**
     * The learning field and the learning situation named in the head of the sheet ("LF 5 / LS 4a",
     * "Lernfeld 2"), written out (import_head_*), or null if the sheet names none or the page already shows them.
     */
    private static function headDesignation(array $fragments, array $blocks): ?string
    {
        $head = '';
        foreach ($fragments as $fragment) {
            if ($fragment['page'] === array_values($fragments)[0]['page']) {
                $head .= ' ' . str_replace(['[str]', '[/str]'], '', (string) $fragment['text']);
            }
        }
        $page = implode("\n", array_map(static fn(array $block): string => str_replace(['[str]', '[/str]'], '', (string) ($block['text'] ?? '')), $blocks));
        $field = '/\b' . ilLearningPageAssistantVocabulary::pattern('learning_field_labels') . '\h*:?\h*(\d{1,2})\b/u';
        $situation = '/\b' . ilLearningPageAssistantVocabulary::pattern('learning_situation_labels') . '\h*[:.]?\h*(\d{1,2}(?:\.\d{1,2})?[a-z]?)\b/u';
        $fieldNumber = preg_match($field, $head, $match) && !preg_match($field, $page) ? $match[1] : null;
        $situationNumber = preg_match($situation, $head, $match) && !preg_match($situation, $page) ? $match[1] : null;
        if ($fieldNumber !== null && $situationNumber !== null) {
            return ilLearningPageAssistantPlugin::text('import_head_unit', $fieldNumber, $situationNumber);
        }
        if ($fieldNumber !== null) {
            return ilLearningPageAssistantPlugin::text('import_head_field', $fieldNumber);
        }
        return $situationNumber !== null ? ilLearningPageAssistantPlugin::text('import_head_situation', $situationNumber) : null;
    }

    /**
     * Whether a line is only a label that introduces tasks ("Aufgaben:", "Arbeitsauftrag:"), not the name of a task:
     * short and ending with a colon. The heading of a solution group then takes the task heading above it instead.
     */
    public static function isTaskLabel(string $text): bool
    {
        $text = trim($text);
        return $text !== '' && mb_strlen($text) <= 40 && str_ends_with($text, ':');
    }

}
