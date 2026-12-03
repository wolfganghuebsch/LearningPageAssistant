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
    private const ROLES = ['intro', 'material', 'instruction', 'subtask', 'answer', 'solution', 'other'];
    /** Inside a task: its own material first, then the work order, then what the learners fill in, then the solution. */
    private const ROLE_RANK = ['material' => 0, 'intro' => 1, 'instruction' => 1, 'subtask' => 1, 'other' => 1, 'answer' => 2, 'solution' => 3];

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
     * The order of the learning page: the sheet's order, except that a task brings its material along. When the first
     * part of a task comes, the material it works with that has not been shown yet comes first (a group of material
     * regions in a row, with the heading just before it), then the task itself: its own material, the work order and
     * sub-tasks, what the learners fill in, the solution. Material that several tasks use is shown once.
     */
    private static function readingOrder(array $regions): array
    {
        $groups = [];
        $groupOf = [];
        $previous = -1;
        foreach ($regions as $index => $region) {
            // Margin notes and left-out print parts do not interrupt a run of material.
            if (in_array($region['type'] ?? '', ['note', 'skip'], true)) {
                continue;
            }
            if (self::taskKey($region) !== '' || self::role($region) !== 'material') {
                $previous = $index;
                continue;
            }
            $current = $groupOf[$previous] ?? null;
            $previous = $index;
            if ($current === null) {
                $groups[] = ['members' => [], 'uses' => []];
                $current = count($groups) - 1;
                // A heading directly before the material is its heading.
                $before = $regions[$index - 1] ?? null;
                if ($before !== null && ($before['type'] ?? '') === 'heading' && self::taskKey($before) === '' && !isset($groupOf[$index - 1])) {
                    $groups[$current]['members'][] = $index - 1;
                    $groupOf[$index - 1] = $current;
                }
            }
            $groups[$current]['members'][] = $index;
            $groupOf[$index] = $current;
            foreach (is_array($region['uses'] ?? null) ? $region['uses'] : [] as $key) {
                if (is_string($key) && trim($key) !== '') {
                    $groups[$current]['uses'][trim($key)] = true;
                }
            }
        }
        $taskRegions = [];
        foreach ($regions as $index => $region) {
            if (self::taskKey($region) !== '') {
                $taskRegions[self::taskKey($region)][] = $index;
            }
        }
        $order = [];
        $done = [];
        $emit = static function (array $indexes) use (&$order, &$done): void {
            foreach ($indexes as $index) {
                if (!isset($done[$index])) {
                    $done[$index] = true;
                    $order[] = $index;
                }
            }
        };
        foreach ($regions as $index => $region) {
            if (isset($done[$index])) {
                continue;
            }
            $key = self::taskKey($region);
            if ($key === '') {
                $emit(isset($groupOf[$index]) ? $groups[$groupOf[$index]]['members'] : [$index]);
                continue;
            }
            // The sheet's order stays (material is not moved ahead of the situation); a task's parts stay together.
            $members = $taskRegions[$key];
            usort($members, static fn(int $a, int $b): int
                => [self::ROLE_RANK[self::role($regions[$a])], $a] <=> [self::ROLE_RANK[self::role($regions[$b])], $b]);
            $emit($members);
        }
        return $order;
    }

    /**
     * A smoothed work order replaces the original only if it keeps its substance: at least 80 % of the longer words,
     * every number, and about its length. Otherwise the original stays.
     */
    private static function smoothed(string $original, string $rewrite): string
    {
        $rewrite = trim($rewrite);
        if ($rewrite === '' || mb_strlen($rewrite) > 1.4 * mb_strlen($original) + 20 || mb_strlen($rewrite) < 0.6 * mb_strlen($original)) {
            return $original;
        }
        $words = static fn(string $text): array => array_unique(array_filter(
            preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], static fn(string $word): bool => mb_strlen($word) >= 4));
        $before = $words($original);
        $after = array_flip($words($rewrite));
        $kept = count(array_filter($before, static fn(string $word): bool => isset($after[$word])));
        preg_match_all('/\d+(?:[.,]\d+)?/u', $original, $numbers);
        foreach ($numbers[0] as $number) {
            if (!str_contains($rewrite, $number)) {
                return $original;
            }
        }
        return !$before || $kept >= 0.8 * count($before) ? $rewrite : $original;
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
        $blocks = [];
        $origin = [];
        $regionBlock = [];
        $notes = [];
        $tasks = [];
        $placedImages = [];
        $regions = array_values(array_filter($answer['regions'], 'is_array'));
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
            if (in_array($role, ['material', 'solution', 'intro'], true) || $type === 'solution') {
                $task = null;
            }
            $box = in_array($region['box'] ?? '', self::BOXES, true) ? (string) $region['box'] : '';
            $base = ['heading' => 0, 'callout' => $task === null ? $box : '', 'imageIds' => []]
                + ($task !== null ? ['task' => $task] : []);
            $add = static function (array $block, array $ids) use (&$blocks, &$origin, &$regionBlock, $index): void {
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
                foreach (is_array($region['rows'] ?? null) ? $region['rows'] : [] as $row) {
                    $cells = [];
                    foreach (is_array($row) ? $row : [] as $cell) {
                        $ids = $take(is_array($cell) ? $cell : []);
                        $all = array_merge($all, $ids);
                        $cells[] = $join($ids);
                    }
                    if ($cells) {
                        $rows[] = $cells;
                    }
                }
                if (!$rows || !$all) {
                    continue;
                }
                $width = max(array_map('count', $rows));
                $rows = array_map(static fn(array $row): array => array_pad($row, $width, ''), $rows);
                $add(['text' => implode("\n", array_map(static fn(array $row): string => implode(' | ', $row), $rows)), 'rows' => $rows,
                    'headerRows' => ilLearningPageAssistantLearningModule::looksLikeHeaderRow($rows) ? 1 : 0] + $base, $all);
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
            }
            foreach ($type === 'list' ? $entries : [array_merge([], ...$entries)] as $ids) {
                $ids = $take($ids);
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
                $text = (count($lines) > 1
                    ? implode("\n", array_filter(array_map(static fn(array $line): string
                        => $join(array_values(array_diff($line, $margin))), $lines)))
                    : $join($ids)) . ($margin ? ' (' . $join($margin) . ')' : '');
                $ids = array_merge($ids, $margin);
                // A bare answer placeholder ("1)") and a bare task label ("Aufgabe:", vocab_task_labels) carry nothing:
                // the task box shows it (T5).
                $taskLabel = ilLearningPageAssistantVocabulary::pattern('task_labels');
                if (preg_match('/^\h*(?:(?:\d{1,2}|[a-z])[.)]|' . $taskLabel . '(?:\h*\d{1,2}[a-z]?)?\h*:?)\h*$/u', $text)) {
                    continue;
                }
                if ($text === '') {
                    continue;
                }
                if ($taskKey !== '' && $type === 'paragraph') {
                    // The label "Aufgabe 2:" goes: the task box shows that it is a task (T5).
                    $text = (string) preg_replace('/^' . $taskLabel . '(?:\h*\d{1,2}[a-z]?)?\h*:\h*(?=\S)/u', '', $text);
                }
                if ($type === 'paragraph' && in_array($role, ['instruction', 'subtask'], true)) {
                    $text = self::smoothed($text, (string) ($region['rewrite'] ?? ''));
                }
                if ($type === 'list') {
                    // A list entry starts with its marker; a bullet glyph of the PDF becomes "• ".
                    $text = preg_match('/^(?:\d{1,2}[.)]|[a-z][.)]|[ivx]{1,4}[.)])\h/u', $text)
                        ? $text : '• ' . ltrim((string) preg_replace('/^[^\p{L}\p{N}„"\'(]+/u', '', $text));
                }
                $add(['text' => $text,
                    'heading' => $type === 'heading' ? max(1, min(3, (int) ($region['level'] ?? 2))) : 0]
                    + ($type === 'list' ? ['listItem' => true] : [])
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
                    'imageIds' => [], 'origin' => $ids];
                continue;
            }
            $blocks[$at]['text'] .= ' (' . $text . ')';
            $origin[$at] = array_merge($origin[$at], $ids);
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
        $flush = static function () use (&$run, &$insertions, &$restored, $order, $position, $holder, $join): void {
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
            $insertions[$after][] = ['text' => $text, 'heading' => 0, 'callout' => '', 'imageIds' => []];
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
        $sheetTitle = is_string($answer['title'] ?? null) && preg_match_all('/\p{L}/u', $answer['title']) >= 3
            ? mb_substr(trim($answer['title']), 0, 120) : '';
        $title = $sheetTitle !== '' ? $sheetTitle : $fallbackTitle;
        // The title of the sheet heads the page, as on the original and on the pattern pages.
        if ($sheetTitle !== '' && !array_filter($result, static fn(array $block): bool => (int) ($block['heading'] ?? 0) === 1)) {
            array_unshift($result, ['text' => $sheetTitle, 'heading' => 1, 'callout' => '', 'imageIds' => []]);
        }
        return ['title' => $title, 'text' => implode("\n", array_column($result, 'text')), 'blocks' => $result,
            'restored' => $restored, 'planned' => true, 'spelling' => $corrected];
    }
}
