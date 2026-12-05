<?php

declare(strict_types=1);

/**
 * Import test for the administration: the PDF worksheets of the folder "testsammlung" of the plugin are imported like
 * in the workspace (page plan of the AI, see ilLearningPageAssistantChatGUI::pagePlanDraft), without creating pages,
 * and the draft is compared with the original. The results go to the data directory of ILIAS (one file per worksheet),
 * so that many worksheets can be compared and the import improved where it fails most.
 */
final class ilLearningPageAssistantImportTest
{
    public const FOLDER = 'testsammlung';

    /** The worksheets of the test collection: PDF files directly in the folder (names only). */
    public static function files(): array
    {
        $folder = self::folder();
        if ($folder === null) {
            return [];
        }
        $files = array_values(array_filter(scandir($folder) ?: [], static fn(string $name): bool
            => !str_starts_with($name, '.') && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'pdf' && is_file($folder . '/' . $name)));
        natcasesort($files);
        return array_values($files);
    }

    /** The path of a worksheet of the collection, or null for any other name. */
    public static function path(string $name): ?string
    {
        return in_array($name, self::files(), true) ? self::folder() . '/' . $name : null;
    }

    public static function resultFile(string $name): string
    {
        $folder = rtrim(ilFileUtils::getDataDir(), '/') . '/xlpa_importtest';
        if (!is_dir($folder)) {
            @mkdir($folder, 0775, true);
        }
        return $folder . '/' . preg_replace('/[^\w.-]+/u', '_', $name) . '.json';
    }

    private static function folder(): ?string
    {
        $folder = dirname(__DIR__) . '/' . self::FOLDER;
        return is_dir($folder) ? $folder : null;
    }

    /** The words of a text, lower case, without the bold marks of the PDF. */
    public static function words(string $text): array
    {
        $text = mb_strtolower(str_replace(['[str]', '[/str]'], ' ', $text));
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $matches);
        return $matches[0];
    }

    /**
     * Compares the draft with the original: which words of the original pieces are missing or new, the headings,
     * tables and pictures of the draft and what the AI left out on purpose (regions "skip").
     *
     * @param array $plan   the plan of the PDF (fragments, images)
     * @param mixed $answer the answer of the AI (regions)
     * @param ?array $draft the built draft (blocks), null when the import failed
     */
    /**
     * Per drawing (rule C): the frame of the AI and the frame fitted to the page, in pt, and how much the area grew in
     * percent, so that a frame that suddenly takes half the page shows at a glance. No limit is applied anywhere.
     */
    public static function figureFrames(array $draft): array
    {
        $area = static fn(array $box): float => max(0.0, $box[2] - $box[0]) * max(0.0, $box[3] - $box[1]);
        $frames = [];
        foreach ($draft['figures'] ?? [] as $id => $figure) {
            $ai = array_map(static fn(float|int $value): float => round((float) $value, 1),
                $figure['aiFrame'] ?? [$figure['x0'], $figure['y0'], $figure['x1'], $figure['y1']]);
            $cut = $draft['media'][$id]['frame'] ?? null;
            $cut = is_array($cut) ? array_map(static fn(float|int $value): float => round((float) $value, 1), $cut) : null;
            $frames[$id] = ['page' => $figure['page'], 'ai' => $ai, 'cut' => $cut,
                'growth' => $cut === null || $area($ai) <= 0 ? null : round(100 * ($area($cut) / $area($ai) - 1), 1)];
        }
        return $frames;
    }

    public static function compare(array $plan, mixed $answer, ?array $draft): array
    {
        $skipped = [];
        foreach (is_array($answer['regions'] ?? null) ? $answer['regions'] : [] as $region) {
            if (is_array($region) && ($region['type'] ?? '') === 'skip') {
                foreach (is_array($region['entries'] ?? null) ? $region['entries'] : [] as $ids) {
                    foreach (is_array($ids) ? $ids : [] as $id) {
                        if (is_string($id)) {
                            $skipped[$id] = true;
                        }
                    }
                }
            }
        }
        $count = static function (array $words): array {
            $counts = [];
            foreach ($words as $word) {
                $counts[$word] = ($counts[$word] ?? 0) + 1;
            }
            return $counts;
        };
        $source = [];
        $skippedWords = [];
        foreach ($plan['fragments'] ?? [] as $id => $fragment) {
            $words = self::words((string) ($fragment['text'] ?? ''));
            if (isset($skipped[$id])) {
                $skippedWords = [...$skippedWords, ...$words];
            } else {
                $source = [...$source, ...$words];
            }
        }
        $blocks = is_array($draft['blocks'] ?? null) ? $draft['blocks'] : [];
        $result = [];
        foreach ($blocks as $block) {
            $text = (string) ($block['text'] ?? '');
            if (isset($block['rows'])) {
                $text = implode(' ', array_merge([], ...$block['rows']));
            }
            $result = [...$result, ...self::words($text)];
        }
        $sourceCounts = $count($source);
        $resultCounts = $count($result);
        $missing = [];
        $added = [];
        foreach ($sourceCounts as $word => $number) {
            if (($resultCounts[$word] ?? 0) < $number) {
                $missing[$word] = $number - ($resultCounts[$word] ?? 0);
            }
        }
        foreach ($resultCounts as $word => $number) {
            if (($sourceCounts[$word] ?? 0) < $number) {
                $added[$word] = $number - ($sourceCounts[$word] ?? 0);
            }
        }
        arsort($missing);
        arsort($added);
        $images = array_keys($plan['images'] ?? []);
        $placed = array_values(array_unique(array_merge([], ...array_map(static fn(array $block): array => $block['imageIds'] ?? [], $blocks))));
        $total = count($source);
        $lost = array_sum($missing);
        return [
            'ok' => $draft !== null,
            'title' => (string) ($draft['title'] ?? ''),
            'words' => $total,
            'missingWords' => $lost,
            'coverage' => $total > 0 ? round(100 * ($total - $lost) / $total, 1) : 100.0,
            'missing' => array_slice($missing, 0, 40, true),
            'added' => array_slice($added, 0, 40, true),
            'skipped' => implode(' ', array_slice($skippedWords, 0, 60)),
            'headings' => array_values(array_map(static fn(array $block): string => str_repeat('#', (int) $block['heading']) . ' '
                . mb_strimwidth((string) $block['text'], 0, 80, '…'), array_filter($blocks, static fn(array $block): bool => (int) ($block['heading'] ?? 0) > 0))),
            'tables' => array_values(array_map(static fn(array $block): string => count($block['rows']) . 'x' . count($block['rows'][0] ?? []),
                array_filter($blocks, static fn(array $block): bool => isset($block['rows'])))),
            'images' => count($images),
            'imagesPlaced' => count(array_intersect($placed, $images)),
            // Drawings the plan marked and the plugin cut out of the page (regions "figure", rule C).
            'figures' => count(array_intersect($placed, array_keys(is_array($draft['figures'] ?? null) ? $draft['figures'] : []))),
            'blocks' => count($blocks),
            'boldMarksInHeadings' => count(array_filter($blocks, static fn(array $block): bool
                => (int) ($block['heading'] ?? 0) > 0 && str_contains((string) $block['text'], '[str]'))),
        ];
    }
}
