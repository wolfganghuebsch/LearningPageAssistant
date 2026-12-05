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
    private const TYPES = ['heading', 'paragraph', 'list', 'table', 'image', 'figure', 'note', 'solution', 'skip'];
    private const BOXES = ['', 'Information', 'Mnemonic', 'Attention', 'Example', 'Citation', 'Block'];
    private const ROLES = ['head', 'intro', 'material', 'instruction', 'subtask', 'answer', 'solution', 'other'];

    /** The content for the model: the numbered pieces as text, then the page pictures. */
    public static function input(array $plan): array
    {
        $lines = [];
        foreach ($plan['pages'] as $number => $page) {
            // The labels of the model input are language variables (ai_label_*).
            $lines[] = ilLearningPageAssistantPlugin::content('ai_label_pdf_page', (string) $number);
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
                            ? ilLearningPageAssistantPlugin::content('ai_label_qr_link', $image['link'])
                            : ilLearningPageAssistantPlugin::content('ai_label_image'));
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
                    'required' => ['type', 'level', 'task', 'box', 'entries', 'rows', 'note_for', 'role', 'uses', 'rewrite', 'page', 'frame'],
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
                        // A drawing without a picture of the PDF ("figure"): its page and its frame in percent of the page.
                        'page' => ['type' => 'integer'],
                        'frame' => ['type' => 'array', 'items' => ['type' => 'number']],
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
            $heading = ['text' => ilLearningPageAssistantPlugin::pageText('page_plan_solution_heading'), 'heading' => 1, 'solutionPart' => true,
                'callout' => '', 'imageIds' => []];
            return [...array_slice($blocks, 0, $index), $heading, ...$rest];
        }
        return $blocks;
    }

    /**
     * Model solutions almost always stand at the end of the document, often under a heading of their own. A heading
     * after the tasks that the plan marks as a solution, or after which the plan marks every text as a solution,
     * starts the solution part: it becomes the heading of level 1 that closes the page, and what follows it stays where
     * it is, as plain text under it (no task box, no accordion of its own). The plan (the AI) recognises the heading in
     * any language; the code reads no words.
     */
    private static function markSolutionHeading(array $blocks): array
    {
        $blocks = array_values($blocks);
        $before = false;
        foreach ($blocks as $index => $block) {
            $plain = trim((string) preg_replace('/\[\/?str\]/', '', (string) ($block['text'] ?? '')));
            // A heading at the very top (the title of a solution sheet) opens no solution part: tasks must come first.
            if ($before && (int) ($block['heading'] ?? 0) > 0 && preg_match_all('/\S+/u', $plain) <= 6) {
                $rest = array_filter(array_slice($blocks, $index + 1), static fn(array $later): bool
                    => trim((string) ($later['text'] ?? '')) !== '');
                if (!empty($block['solution']) || ($rest && !array_filter($rest, static fn(array $later): bool => empty($later['solution'])))) {
                    $blocks[$index] = ['text' => $plain, 'heading' => 1, 'solutionPart' => true, 'callout' => '', 'imageIds' => []];
                    foreach (array_slice(array_keys($blocks), $index + 1) as $later) {
                        unset($blocks[$later]['task'], $blocks[$later]['solution']);
                    }
                    return $blocks;
                }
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
        $kept[] = ['text' => ilLearningPageAssistantPlugin::pageText('page_plan_solution_heading'), 'heading' => 1, 'solutionPart' => true,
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
                $kept[] = ['text' => ilLearningPageAssistantPlugin::pageText('page_plan_solution_for', mb_strimwidth($task, 0, 90, '…')),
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
    /**
     * A table that runs over a page break of the PDF comes as two tables: the end of one page and the start of the next.
     * Two tables that follow each other directly, with the same number of columns, in the same task, the first ending
     * on an earlier page than the second begins, become one again; a header row the second repeats goes.
     */
    private static function joinPageBreakTables(array $blocks): array
    {
        $normal = static fn(array $row): string => mb_strtolower((string) preg_replace('/\s+/u', ' ',
            str_replace(['[str]', '[/str]'], '', implode('|', $row))));
        $result = [];
        foreach ($blocks as $block) {
            $last = count($result) - 1;
            $previous = $result[$last] ?? null;
            if ($previous === null || !isset($previous['rows'], $block['rows'], $previous['_pages'], $block['_pages'])
                || count($previous['rows'][0]) !== count($block['rows'][0]) || ($previous['task'] ?? null) !== ($block['task'] ?? null)
                || $previous['_pages'][1] >= $block['_pages'][0]) {
                $result[] = $block;
                continue;
            }
            $rows = $block['rows'];
            $cells = $block['_cells'] ?? [];
            if ((int) ($previous['headerRows'] ?? 0) > 0 && $normal($rows[0]) === $normal($previous['rows'][0])) {
                array_shift($rows);
                array_shift($cells);
            }
            $previous['rows'] = [...$previous['rows'], ...$rows];
            $previous['_cells'] = [...($previous['_cells'] ?? []), ...$cells];
            $previous['_pages'] = [$previous['_pages'][0], $block['_pages'][1]];
            $previous['imageIds'] = [...$previous['imageIds'], ...$block['imageIds']];
            $previous['text'] = implode("\n", array_map(static fn(array $row): string => implode(' | ', $row), $previous['rows']));
            $result[$last] = $previous;
        }
        return $result;
    }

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
            // The headings of the head go onto the learning page, and what the plan put into a box (the learning field
            // and the learning situation, see pdf_page_plan_prompt); its other details are left out.
            if ((int) $block['heading'] === 0 && ($block['callout'] ?? '') === '') {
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
        $headings = array_values(array_filter($first, static fn(array $block): bool => (int) $block['heading'] > 0));
        usort($headings, static fn(array $a, array $b): int => (int) $a['heading'] <=> (int) $b['heading']);
        $boxes = array_values(array_filter($first, static fn(array $block): bool => (int) $block['heading'] === 0));
        return [...$headings, ...$boxes, ...$rest];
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
     * Asks the AI for the plan and builds the draft from it. An answer that gives no plan (unknown or doubled piece
     * numbers, text instead of numbers, most pieces left out) is asked for once more, together with what was wrong
     * (prompt pdf_page_plan_retry_prompt). $ask sends the input to the AI and returns its raw answer; a failed request
     * is not repeated.
     *
     * @param callable(array): string $ask
     * @return array{draft: ?array, answer: mixed, attempts: int, faults: array{unknown: list<string>, doubled: list<string>, unplaced: int, pieces: int}}
     */
    public static function plan(callable $ask, array $plan, string $fallbackTitle, ?callable $fit = null): array
    {
        $input = self::input($plan);
        $faults = ['unknown' => [], 'doubled' => [], 'unplaced' => 0, 'pieces' => count($plan['fragments'])];
        for ($attempt = 1; ; $attempt++) {
            $raw = $ask($input);
            $answer = json_decode($raw, true) ?? $raw;
            $draft = self::build($answer, $plan, $fallbackTitle, $fit);
            if ($draft !== null) {
                break;
            }
            $faults = self::faults($answer, $plan);
            if ($attempt === 2) {
                break;
            }
            $input = self::withFeedback($input, $faults);
        }
        return ['draft' => $draft, 'answer' => $answer, 'attempts' => $attempt, 'faults' => $faults];
    }

    /**
     * What makes an answer no plan: entries that are no piece or picture of the list (also text written instead of a
     * number), pieces that stand more than once, and how many pieces no region holds.
     *
     * @return array{unknown: list<string>, doubled: list<string>, unplaced: int, pieces: int}
     */
    public static function faults(mixed $answer, array $plan): array
    {
        $ids = [];
        $collect = static function (mixed $value) use (&$collect, &$ids): void {
            if (is_string($value)) {
                $ids[] = $value;
            } elseif (is_array($value)) {
                array_map($collect, $value);
            }
        };
        foreach (is_array($answer) && is_array($answer['regions'] ?? null) ? $answer['regions'] : [] as $region) {
            if (is_array($region)) {
                $collect($region['entries'] ?? []);
                $collect($region['rows'] ?? []);
            }
        }
        $unknown = [];
        $doubled = [];
        $seen = [];
        foreach ($ids as $id) {
            if (!isset($plan['fragments'][$id]) && !isset($plan['images'][$id])) {
                $unknown[$id] = true;
            } elseif (isset($seen[$id])) {
                $doubled[$id] = true;
            }
            $seen[$id] = true;
        }
        return ['unknown' => array_map('strval', array_keys($unknown)), 'doubled' => array_map('strval', array_keys($doubled)),
            'unplaced' => count(array_diff_key($plan['fragments'], $seen)), 'pieces' => count($plan['fragments'])];
    }

    /** The input of the second request: the first one and, after it, what was wrong with the answer. */
    private static function withFeedback(array $input, array $faults): array
    {
        $list = static fn(array $ids): string => implode(', ', array_map(
            static fn(string $id): string => '"' . mb_strimwidth($id, 0, 60, '…') . '"', array_slice($ids, 0, 20)));
        $lines = [ilLearningPageAssistantPlugin::prompt('pdf_page_plan_retry_prompt')];
        if ($faults['unknown']) {
            $lines[] = ilLearningPageAssistantPlugin::content('ai_label_plan_unknown', $list($faults['unknown']));
        }
        if ($faults['doubled']) {
            $lines[] = ilLearningPageAssistantPlugin::content('ai_label_plan_doubled', $list($faults['doubled']));
        }
        if ($faults['unplaced'] > 0) {
            $lines[] = ilLearningPageAssistantPlugin::content('ai_label_plan_unplaced', $faults['unplaced'], $faults['pieces']);
        }
        $input[0]['content'][] = ['type' => 'input_text', 'text' => implode("\n", $lines)];
        return $input;
    }

    /**
     * Builds the import draft from the plan: the blocks of the learning page, each with the original text of its
     * pieces. Returns null if the answer is no plan at all.
     */
    /**
     * @param ?callable $fit fits the frames of the drawings to the page and cuts them out (ilLearningPageAssistantPdf::fitFigures):
     *        gets the drawings by id, returns per id "frame" and "media"; without it the frames of the AI are used and
     *        nothing is cut (the caller cuts later)
     */
    public static function build(mixed $answer, array $plan, string $fallbackTitle, ?callable $fit = null): ?array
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
        $regions = array_values(array_filter($answer['regions'], 'is_array'));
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
        // The drawings (rule C) are known before the page is built: their frames, what may and may not join them and,
        // with $fit, their frames fitted to the page, so that the words inside a fitted frame are shown by its picture
        // and not once more as text.
        $figures = [];
        $figureRegion = [];
        foreach (self::readingOrder($regions) as $index) {
            if (($regions[$index]['type'] ?? null) === 'figure' && ($frame = self::figureFrame($regions[$index], $plan)) !== null) {
                $figureRegion[$index] = 'pdf-figure-' . (count($figures) + 1);
                $figures[$figureRegion[$index]] = $frame;
            }
        }
        $surroundings = [];
        foreach ($figureRegion as $index => $figureId) {
            $surroundings[$figureId] = self::figureSurroundings($regions, $index, $figureId, $figures, $plan);
        }
        foreach ($surroundings as $figureId => $around) {
            $figures[$figureId] += $around;
        }
        $media = [];
        foreach ($fit !== null && $figures ? $fit($figures) : [] as $figureId => $fitted) {
            $frame = $fitted['frame'] ?? null;
            if (!isset($figures[$figureId]) || !is_array($frame) || !is_array($fitted['media'] ?? null)) {
                continue;
            }
            $figure = $figures[$figureId];
            $figures[$figureId] = ['aiFrame' => [$figure['x0'], $figure['y0'], $figure['x1'], $figure['y1']]]
                + array_replace($figure, ['x0' => $frame[0], 'y0' => $frame[1], 'x1' => $frame[2], 'y1' => $frame[3]]);
            $media[$figureId] = $fitted['media'];
        }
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
            if ($type === 'figure') {
                // A drawing that the PDF draws with lines and shapes has no picture of its own (rule C): the AI names
                // its page and frame, the plugin cuts it out of the rendered page (ilLearningPageAssistantPdf::cutFigures).
                // Labels inside the frame are shown by the picture; labels outside it come back as text (rule P-4).
                // A frame fitted to the page also takes in the words there that the plan gave to no region; the words
                // the picture shows go into its alternative text, in reading order (screen readers, search).
                $id = $figureRegion[$index] ?? null;
                if ($id === null) {
                    continue;
                }
                $figure = $figures[$id];
                $candidates = array_merge([], ...$entries);
                if (isset($media[$id])) {
                    $candidates = array_merge($candidates, $figure['loose'] ?? []);
                }
                $shown = $take(array_values(array_filter($candidates, static function (mixed $label) use ($fragments, $figure): bool {
                    $piece = is_string($label) ? ($fragments[$label] ?? null) : null;
                    if ($piece === null || $piece['page'] !== $figure['page']) {
                        return false;
                    }
                    $x = ($piece['x0'] + $piece['x1']) / 2;
                    $y = ($piece['y0'] + $piece['y1']) / 2;
                    return $x >= $figure['x0'] && $x <= $figure['x1'] && $y >= $figure['y0'] && $y <= $figure['y1'];
                })));
                // Only words of a real text layer: what OCR read (a scan) would be read out as noise. Plain words: the
                // bold marks of the PDF reading belong to the page, not to the alternative text.
                $written = array_values(array_filter(array_intersect(array_keys($fragments), $shown),
                    static fn(string $piece): bool => empty($fragments[$piece]['ocr'])));
                if (isset($media[$id]) && $written) {
                    $words = trim((string) preg_replace('/\s+/u', ' ', str_replace(['[str]', '[/str]'], '', $join($written))));
                    $media[$id]['alt'] = trim(trim((string) ($media[$id]['alt'] ?? '')) . ' ' . $words);
                }
                $add(['text' => '', 'imageIds' => [$id]] + $base, []);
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
                $pages = array_map(static fn(string $id): int => (int) $fragments[$id]['page'], $all);
                $add(['text' => implode("\n", array_map(static fn(array $row): string => implode(' | ', $row), $rows)), 'rows' => $rows,
                    'headerRows' => ilLearningPageAssistantLearningModule::looksLikeHeaderRow($rows) ? 1 : 0, '_cells' => $cellFonts,
                    '_pages' => [min($pages), max($pages)]] + $base, $all);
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
                        // The pieces before were all taken as margin notes: this one is the paragraph itself.
                        if (!$others) {
                            continue;
                        }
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
                $text = (count($lines) > 1
                    ? implode("\n", array_filter(array_map(static fn(array $line): string
                        => $join(array_values(array_diff($line, $margin, $inside))), $lines)))
                    : $join($ids)) . ($margin ? ' (' . $join($margin) . ')' : '');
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
                // A heading is bold anyway: bold marks of the PDF do not stay in it.
                $add(['text' => $type === 'heading' ? trim(str_replace(['[str]', '[/str]'], '', $text)) : $text,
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
        // A picture of the PDF that lies with its frame wholly inside the frame of a drawing is part of the cut-out already
        // (rule C): it is not shown a second time, neither where the plan put it nor as a picture the plan left out.
        $covered = [];
        foreach ($figures as $figureId => $figure) {
            foreach ($plan['images'] as $id => $image) {
                if ($image['page'] === $figure['page'] && $image['x0'] >= $figure['x0'] - 0.5 && $image['x1'] <= $figure['x1'] + 0.5
                    && $image['y0'] >= $figure['y0'] - 0.5 && $image['y1'] <= $figure['y1'] + 0.5) {
                    $covered[$figureId][] = $id;
                    $placedImages[$id] = true;
                }
            }
        }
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
        $hidden = array_flip(array_merge([], ...array_values($covered)));
        if ($hidden) {
            $kept = [];
            foreach ($result as $block) {
                $ids = $block['imageIds'] ?? [];
                $shown = array_values(array_filter($ids, static fn(mixed $id): bool => !is_string($id) || !isset($hidden[$id])));
                if ($shown !== $ids) {
                    $block['imageIds'] = $shown;
                    // A block that held only such pictures goes with them.
                    if ($shown === [] && trim((string) ($block['text'] ?? '')) === '' && !isset($block['rows'])) {
                        continue;
                    }
                }
                $kept[] = $block;
            }
            $result = $kept;
        }
        // QR codes become links (rule A7).
        $result = ilLearningPageAssistantPdf::linkQrCodes($result, array_filter(array_map(
            static fn(array $image): ?string => $image['link'] ?? null, $plan['images'])));
        if (!array_filter(array_column($result, 'text'))) {
            return null;
        }
        $result = self::pictureRows($result, $plan['images'] + $figures);
        $result = self::joinPageBreakTables($result);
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
            unset($block['_fonts'], $block['_role'], $block['_cells'], $block['_pages']);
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
        return ['title' => $title, 'text' => implode("\n", array_column($result, 'text')), 'blocks' => $result,
            'restored' => $restored, 'planned' => true, 'spelling' => $corrected, 'figures' => $figures,
            'coveredImages' => $covered] + ($fit !== null ? ['media' => $media] : []);
    }

    /**
     * What the frame of a drawing may grow over when the plugin fits it to the page (rule C, P-9), in the coordinates
     * of the pieces. "walls" are the places the plan gave to other regions on the page of the drawing; the frame never
     * grows into them: every line of text and every picture of another region, a table or a region in a box as a whole
     * (their lines belong to them; as a whole only where that does not take in the drawing itself), the frame of
     * another drawing. "labels" are the words and pictures of that page that the plan gave to no other region: those
     * of the drawing, those the plan left out and words it skipped, each with how far off it may stand and still join:
     * a word by its own line height, a picture only where it touches the frame. Pictures the plan skipped on purpose
     * (a logo) are neither. "loose" are the words of that page that no region holds, not even as skipped; inside a
     * fitted frame they are shown by the picture.
     *
     * @return array{walls: list<array{float, float, float, float}>, labels: list<array{float, float, float, float, float}>, loose: list<string>}
     */
    private static function figureSurroundings(array $regions, int $self, string $selfId, array $figures, array $plan): array
    {
        $page = $figures[$selfId]['page'];
        $frame = [$figures[$selfId]['x0'], $figures[$selfId]['y0'], $figures[$selfId]['x1'], $figures[$selfId]['y1']];
        $box = static fn(array $item): array => [(float) $item['x0'], (float) $item['y0'], (float) $item['x1'], (float) $item['y1']];
        $walls = [];
        $assigned = [];
        $held = [];
        foreach ($regions as $index => $region) {
            $type = $region['type'] ?? '';
            if ($index === $self || !in_array($type, self::TYPES, true)) {
                continue;
            }
            $ids = [];
            foreach ([$region['entries'] ?? [], $region['rows'] ?? []] as $part) {
                if (is_array($part)) {
                    array_walk_recursive($part, static function (mixed $id) use (&$ids): void {
                        if (is_string($id)) {
                            $ids[] = $id;
                        }
                    });
                }
            }
            if ($type === 'skip') {
                foreach ($ids as $id) {
                    $held[$id] = true;
                    if (isset($plan['images'][$id])) {
                        $assigned[$id] = true;
                    }
                }
                continue;
            }
            $items = [];
            foreach ($ids as $id) {
                $assigned[$id] = true;
                $item = $plan['fragments'][$id] ?? $plan['images'][$id] ?? null;
                if (is_array($item) && $item['page'] === $page) {
                    $items[] = $box($item);
                }
            }
            // Another drawing is a wall by its own frame (added below).
            if ($type === 'figure' || !$items) {
                continue;
            }
            if ($type === 'table' || ($region['box'] ?? '') !== '') {
                $whole = [min(array_column($items, 0)), min(array_column($items, 1)), max(array_column($items, 2)), max(array_column($items, 3))];
                if ($whole[0] > $frame[2] || $whole[2] < $frame[0] || $whole[1] > $frame[3] || $whole[3] < $frame[1]) {
                    $walls[] = $whole;
                    continue;
                }
            }
            array_push($walls, ...$items);
        }
        foreach ($figures as $id => $other) {
            if ($id !== $selfId && $other['page'] === $page) {
                $walls[] = $box($other);
            }
        }
        $labels = [];
        $loose = [];
        foreach ($plan['fragments'] as $id => $item) {
            if (!isset($assigned[$id]) && $item['page'] === $page) {
                $labels[] = [...$box($item), (float) $item['y1'] - (float) $item['y0']];
                if (!isset($held[$id])) {
                    $loose[] = (string) $id;
                }
            }
        }
        foreach ($plan['images'] as $id => $item) {
            if (!isset($assigned[$id]) && $item['page'] === $page) {
                $labels[] = [...$box($item), 0.0];
            }
        }
        return ['walls' => $walls, 'labels' => $labels, 'loose' => $loose];
    }

    /**
     * The place of a region "figure" on its page, in the coordinates of the pieces: its frame in percent of the page
     * ([x, y, width, height]) taken onto the page. Null for a frame that names no page of the plan or no area.
     */
    private static function figureFrame(array $region, array $plan): ?array
    {
        $number = is_int($region['page'] ?? null) ? $region['page'] : 0;
        $frame = is_array($region['frame'] ?? null) ? array_values($region['frame']) : [];
        $page = $plan['pages'][$number] ?? null;
        if (!is_array($page) || count($frame) !== 4 || array_filter($frame, static fn(mixed $value): bool => !is_int($value) && !is_float($value))) {
            return null;
        }
        $clamp = static fn(float $value): float => max(0.0, min(100.0, $value));
        $x0 = $clamp((float) $frame[0]);
        $y0 = $clamp((float) $frame[1]);
        $x1 = $clamp($x0 + (float) $frame[2]);
        $y1 = $clamp($y0 + (float) $frame[3]);
        if ($x1 <= $x0 || $y1 <= $y0) {
            return null;
        }
        return ['page' => $number, 'link' => null, 'x0' => $x0 * $page['width'] / 100, 'y0' => $y0 * $page['height'] / 100,
            'x1' => $x1 * $page['width'] / 100, 'y1' => $y1 * $page['height'] / 100];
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
