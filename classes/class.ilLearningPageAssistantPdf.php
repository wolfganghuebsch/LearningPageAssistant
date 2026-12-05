<?php

declare(strict_types=1);

final class ilLearningPageAssistantPdf
{
    private const LIST_MARKER = '/^(?:\d{1,3}[.)]|[a-zA-Z][.)]|[•▪◦●■–-])(?:\h|$)/u';

    /** Setting of the Tesseract language packs for the text recognition of scanned pages, e.g. "deu+eng+fra". */
    public const OCR_SETTING = 'ocr_languages';

    /**
     * The Tesseract language packs the text recognition uses, as the administration set them (tab "Allgemein");
     * German and English unless set. Worksheets in other languages need their pack, e.g. "fra" for French.
     */
    public static function ocrLanguages(): string
    {
        $value = (string) preg_replace('/[^a-z_+]/', '', strtolower((string) ilLearningPageAssistantPlugin::settings()->get(self::OCR_SETTING, '')));
        $value = trim((string) preg_replace('/\++/', '+', $value), '+');
        return $value !== '' ? $value : 'deu+eng';
    }

    /**
     * A caption, by its form in any language: a short label word with a number ("Abb. 2", "Table 1", "Fig. 3"), or a
     * number followed by a capitalised text.
     */
    private static function captionPattern(): string
    {
        return '/^(?:' . ilLearningPageAssistantLearningModule::CAPTION_LABEL . '|\d+[a-z]?\h*:?\h+\p{Lu})/u';
    }

    public static function readText(string $path, string $title): ?array
    {
        $directory = sys_get_temp_dir() . '/ilias-ocr-' . bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Could not create OCR directory');
        }
        $output = $directory . '/output.txt';
        try {
            self::runTool(['pdfinfo', $path], $output, 5);
            if (!preg_match('/^Pages:\s+(\d+)\s*$/m', file_get_contents($output), $match)) {
                throw new RuntimeException('Invalid PDF page count');
            }
            $pageCount = (int) $match[1];
            if ($pageCount > 25) {
                throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('pdf_local_page_limit'));
            }
            try {
                $images = self::readImageList($path);
            } catch (RuntimeException | ImagickException) {
                $images = ['media' => [], 'entries' => []];
                $imageWarning = true;
            }
            $images['media'] = self::readQrCodes($images['media'], $directory);
            $links = array_filter(array_map(static fn(array $item): ?string => $item['link'] ?? null, $images['media']));
            $deadline = microtime(true) + 45;
            $layout = self::readLayout($path, $directory, $pageCount);
            [$blocks, $usedOcr] = $layout === null
                ? self::legacyBlocks($path, $output, $directory, $pageCount, $images['media'], $deadline)
                : self::layoutBlocks($path, $output, $directory, $layout, $images, $deadline);
            if (!array_filter(array_column($blocks, 'text'))) {
                return null;
            }
            $blocks = self::dropRepeatedContent($blocks, $images['media']);
            // Row numbers that the extraction set apart below a table ("3", "4", "5" after rows 1 and 2) are its further rows.
            $joined = [];
            foreach ($blocks as $block) {
                $last = $joined ? array_key_last($joined) : null;
                $table = $last !== null ? ($joined[$last]['rows'] ?? null) : null;
                if (is_array($table) && $table && !isset($block['rows']) && !($block['imageIds'] ?? [])
                    && preg_match('/^\d{1,2}$/', trim((string) $block['text'])) && trim((string) end($table)[0]) === (string) ((int) trim((string) $block['text']) - 1)) {
                    $width = max(array_map('count', $table));
                    $joined[$last]['rows'][] = array_pad([trim((string) $block['text'])], $width, '');
                    $joined[$last]['text'] .= "\n" . trim((string) $block['text']) . ' | ';
                    continue;
                }
                $joined[] = $block;
            }
            $blocks = $joined;
            // A first row of short labels ("1. Gruppe A | 2. Gruppe B") is the table's header row.
            foreach ($blocks as &$block) {
                if (isset($block['rows']) && (int) ($block['headerRows'] ?? 0) === 0 && ilLearningPageAssistantLearningModule::looksLikeHeaderRow($block['rows'])) {
                    $block['headerRows'] = 1;
                }
            }
            unset($block);
            // A raised o or 0 after a number is the degree sign of the original: "-30^{o}C", "130 oC" become "-30 °C", "130 °C".
            foreach ($blocks as &$block) {
                $block['text'] = self::degreeSigns((string) $block['text']);
            }
            unset($block);
            $blocks = self::joinLeadLabels($blocks);
            $blocks = self::linkQrCodes($blocks, $links);
            $referenced = array_merge([], ...array_column($blocks, 'imageIds'));
            // The AI page plan (trial): only for PDFs with a text layer on every page; scans keep the import above.
            // Text read from a picture (usedOcr 'image') is no scan: the plan sees that picture as a picture.
            $plan = null;
            $planNotice = '';
            if (ilLearningPageAssistantPlugin::settings()->get('page_plan', '1') === '1') {
                $plan = $layout !== null ? self::planInput($path, $directory, $layout, $images) : null;
                $referenced = array_merge($referenced, array_keys($plan['images'] ?? []));
                $planNotice = ' ' . ilLearningPageAssistantPlugin::text($plan !== null ? 'pdf_plan_ready' : 'pdf_plan_unavailable');
            }
            $media = array_map(static function (array $item): array {
                unset($item['hash']);
                return $item;
            }, array_intersect_key($images['media'], array_flip($referenced)));
            return [
                'single' => [['title' => $title, 'text' => implode("\n", array_column($blocks, 'text')), 'blocks' => $blocks]],
                'images' => (bool) $media, 'media' => $media, 'serverPdf' => true,
                ...($plan !== null ? ['plan' => $plan] : []),
                'importNotice' => ilLearningPageAssistantPlugin::text(match ($usedOcr) {
                    true => 'pdf_local_ocr_preview',
                    'image' => 'pdf_image_text_preview',
                    default => 'pdf_local_text_preview',
                })
                    . (isset($imageWarning) ? ' ' . ilLearningPageAssistantPlugin::text('pdf_image_warning') : '') . $planNotice,
            ];
        } finally {
            self::removeDirectory($directory);
        }
    }

    /**
     * Text-only extraction, used when Poppler cannot provide word positions.
     */
    private static function legacyBlocks(string $path, string $output, string $directory, int $pageCount, array $media, float $deadline): array
    {
        // Poppler's default mode follows text columns; -layout interleaves them line by line.
        self::runTool(['pdftotext', '-enc', 'UTF-8', $path, '-'], $output, 10);
        $pages = explode("\f", file_get_contents($output));
        $blocks = [];
        $textBytes = 0;
        $usedOcr = false;
        for ($page = 1; $page <= $pageCount; $page++) {
            $text = trim($pages[$page - 1] ?? '');
            if (mb_strlen(preg_replace('/\s+/u', '', $text) ?? '') < 16) {
                $text = self::ocrPage($path, $page, $output, $directory, $deadline) ?: $text;
                $usedOcr = true;
            }
            $text = self::cleanPageText($text);
            $textBytes += strlen($text);
            if ($textBytes > 150000) {
                throw new RuntimeException('PDF extracted text limit exceeded');
            }
            array_push($blocks, ...self::textBlocks($text));
            foreach ($media as $id => $item) {
                if ($item['sourcePage'] === $page) {
                    $blocks[] = self::imageBlock($id);
                }
            }
        }
        return [$blocks, $usedOcr];
    }

    private static function cleanPageText(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? $text;
        return self::joinFragmentedClozeText($text);
    }

    private static function textBlocks(string $text): array
    {
        $blocks = [];
        foreach (preg_split('/\R\h*\R/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $paragraph) {
            $paragraph = self::joinWrappedLines(trim($paragraph));
            if ($paragraph !== '') {
                array_push($blocks, ...self::readingBlocks(['text' => $paragraph, 'heading' => 0, 'callout' => '', 'imageIds' => []]));
            }
        }
        return $blocks;
    }

    /**
     * Drawings on a scanned page: the page is rendered small, the words that OCR finds are blanked out, and dense
     * dark areas that remain (a cartoon, a diagram) are cut out of a larger rendering. Thin frames and table lines
     * are too sparse to count. Returns media entries (PNG).
     */
    private static function figureCrops(string $path, int $page, string $directory, string $output, float $deadline): array
    {
        if (!function_exists('imagecreatefrompng')) {
            return [];
        }
        $small = $directory . '/figure-small';
        self::runTool(['pdftoppm', '-f', (string) $page, '-l', (string) $page, '-scale-to', '1100', '-gray', '-png', '-singlefile', $path, $small],
            $output, max(1, min(8, (int) floor($deadline - microtime(true)))));
        self::runTool(['tesseract', $small . '.png', 'stdout', '-l', self::ocrLanguages(), 'tsv'], $output, max(1, min(12, (int) floor($deadline - microtime(true)))));
        $image = @imagecreatefrompng($small . '.png');
        @unlink($small . '.png');
        if ($image === false) {
            return [];
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $cell = 8;
        $columns = intdiv($width, $cell) + 1;
        $rows = intdiv($height, $cell) + 1;
        $dark = array_fill(0, $rows, array_fill(0, $columns, 0));
        for ($y = 0; $y < $height; $y += 2) {
            for ($x = 0; $x < $width; $x += 2) {
                if ((imagecolorat($image, $x, $y) & 0xFF) < 110) {
                    $dark[intdiv($y, $cell)][intdiv($x, $cell)]++;
                }
            }
        }
        imagedestroy($image);
        // Words found by OCR do not count as drawing.
        foreach (preg_split('/\R/u', (string) file_get_contents($output)) ?: [] as $line) {
            $field = explode("\t", $line);
            if (count($field) < 12 || $field[0] !== '5' || trim($field[11]) === '' || (float) $field[10] < 30) {
                continue;
            }
            [$left, $top, $boxWidth, $boxHeight] = array_map('intval', array_slice($field, 6, 4));
            for ($row = max(0, intdiv($top - 4, $cell)); $row <= min($rows - 1, intdiv($top + $boxHeight + 4, $cell)); $row++) {
                for ($column = max(0, intdiv($left - 4, $cell)); $column <= min($columns - 1, intdiv($left + $boxWidth + 4, $cell)); $column++) {
                    $dark[$row][$column] = 0;
                }
            }
        }
        // Connected areas of dark cells (a cell counts with a few dark samples).
        $seen = [];
        $regions = [];
        for ($row = 0; $row < $rows; $row++) {
            for ($column = 0; $column < $columns; $column++) {
                if ($dark[$row][$column] < 3 || isset($seen[$row][$column])) {
                    continue;
                }
                $stack = [[$row, $column]];
                $seen[$row][$column] = true;
                $box = [$column, $row, $column, $row];
                $count = 0;
                while ($stack) {
                    [$r, $c] = array_pop($stack);
                    $count++;
                    $box = [min($box[0], $c), min($box[1], $r), max($box[2], $c), max($box[3], $r)];
                    // Neighbours up to two cells away, so that a drawing with gaps stays one area.
                    for ($dr = -2; $dr <= 2; $dr++) {
                        for ($dc = -2; $dc <= 2; $dc++) {
                            $nr = $r + $dr;
                            $nc = $c + $dc;
                            if ($nr >= 0 && $nr < $rows && $nc >= 0 && $nc < $columns && !isset($seen[$nr][$nc]) && $dark[$nr][$nc] >= 3) {
                                $seen[$nr][$nc] = true;
                                $stack[] = [$nr, $nc];
                            }
                        }
                    }
                }
                $boxCells = ($box[2] - $box[0] + 1) * ($box[3] - $box[1] + 1);
                if (($box[2] - $box[0] + 1) * $cell >= $width * 0.12 && ($box[3] - $box[1] + 1) * $cell >= $height * 0.06
                    && $count / $boxCells >= 0.2) {
                    $regions[] = $box;
                }
            }
        }
        if (!$regions || count($regions) > 6) {
            return [];
        }
        // Cut the areas out of a larger rendering in colour.
        $large = $directory . '/figure-large';
        self::runTool(['pdftoppm', '-f', (string) $page, '-l', (string) $page, '-scale-to', '2200', '-png', '-singlefile', $path, $large],
            $output, max(1, min(8, (int) floor($deadline - microtime(true)))));
        $page = @imagecreatefrompng($large . '.png');
        @unlink($large . '.png');
        if ($page === false) {
            return [];
        }
        $factor = imagesx($page) / $width;
        $crops = [];
        foreach ($regions as [$c0, $r0, $c1, $r1]) {
            $x = (int) max(0, ($c0 * $cell - 9) * $factor);
            $y = (int) max(0, ($r0 * $cell - 9) * $factor);
            $w = (int) min(imagesx($page) - $x, (($c1 - $c0 + 1) * $cell + 18) * $factor);
            $h = (int) min(imagesy($page) - $y, (($r1 - $r0 + 1) * $cell + 18) * $factor);
            $crop = imagecrop($page, ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h]);
            if ($crop === false) {
                continue;
            }
            ob_start();
            imagepng($crop, null, 6);
            $data = (string) ob_get_clean();
            imagedestroy($crop);
            $displayWidth = min(720, max(200, (int) round($w * 0.6)));
            $crops[] = ['mime' => 'image/png', 'width' => $w, 'height' => $h, 'data' => base64_encode($data),
                'displayWidth' => $displayWidth, 'displayHeight' => max(1, (int) round($h * $displayWidth / $w)),
                'relative' => [$x / imagesx($page), $y / imagesy($page), ($x + $w) / imagesx($page), ($y + $h) / imagesy($page)]];
        }
        imagedestroy($page);
        return $crops;
    }

    /**
     * The drawings of the page plan fitted to the page and cut out (see cutFigures), for the page plan while it builds
     * the page: per id the fitted frame ("frame", x0, y0, x1, y1 in the coordinates of the pieces) and the picture.
     *
     * @return array<string, array{frame: array{float, float, float, float}, media: array}>
     */
    public static function fitFigures(?string $path, array $figures, array $pages): array
    {
        $fitted = [];
        foreach (self::cutFigures($path, $figures, $pages) as $id => $media) {
            $fitted[$id] = ['frame' => $media['frame'], 'media' => $media];
        }
        return $fitted;
    }

    /**
     * Drawings of the page plan (regions "figure", rule C): each frame is cut out of the rendered page, fitted to the
     * drawing (see cutFigure). Without the PDF the page picture of the plan is used. Returns media entries (PNG) by the
     * id of the figure, each with the fitted frame in the coordinates of the pieces ("frame": x0, y0, x1, y1).
     *
     * @param array<string, array{page: int, x0: float, y0: float, x1: float, y1: float}> $figures
     * @param array<int, array{width: float, height: float, image: string}> $pages the pages of the plan
     */
    public static function cutFigures(?string $path, array $figures, array $pages): array
    {
        if (!$figures || !function_exists('imagecreatefromstring')) {
            return [];
        }
        $directory = sys_get_temp_dir() . '/ilias-figure-' . bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) {
            return [];
        }
        $renderings = [];
        $media = [];
        try {
            foreach ($figures as $id => $figure) {
                $number = $figure['page'];
                $page = $pages[$number] ?? null;
                if ($page === null) {
                    continue;
                }
                if (!array_key_exists($number, $renderings)) {
                    $renderings[$number] = null;
                    if ($path !== null && is_file($path)) {
                        try {
                            self::runTool(['pdftoppm', '-f', (string) $number, '-l', (string) $number, '-scale-to', '2200', '-png', '-singlefile',
                                $path, $directory . '/figure'], $directory . '/figure.log', 15);
                            $renderings[$number] = @imagecreatefrompng($directory . '/figure.png') ?: null;
                        } catch (RuntimeException) {
                            $renderings[$number] = null;
                        }
                        @unlink($directory . '/figure.png');
                    }
                    $renderings[$number] ??= @imagecreatefromstring((string) base64_decode($page['image'], true)) ?: null;
                }
                $rendering = $renderings[$number];
                if ($rendering === null) {
                    continue;
                }
                $crop = self::cutFigure($rendering, $figure, (float) $page['width'], (float) $page['height']);
                if ($crop !== null) {
                    $media[$id] = $crop + ['alt' => '', 'align' => 'Left', 'sourcePage' => $number];
                }
            }
        } finally {
            foreach ($renderings as $rendering) {
                if ($rendering !== null) {
                    imagedestroy($rendering);
                }
            }
            self::removeDirectory($directory);
        }
        return $media;
    }

    /**
     * One frame of a drawing cut out of the rendered page (see cutFigures). The AI decides what the drawing is and
     * roughly where; its exact edge comes from the page: blank edges are taken in, lines that run over the edge are
     * followed and labels next to it are taken in, but never into what the plan gave to another region (rule C, P-9).
     */
    private static function cutFigure(GdImage $rendering, array $figure, float $pageWidth, float $pageHeight): ?array
    {
        $width = imagesx($rendering);
        $height = imagesy($rendering);
        // The pieces of a turned page lie on the turned page, its size is that of the unturned one.
        if (($width > $height) !== ($pageWidth > $pageHeight)) {
            [$pageWidth, $pageHeight] = [$pageHeight, $pageWidth];
        }
        $scale = $width / max(1.0, $pageWidth);
        $box = [(int) floor($figure['x0'] * $scale), (int) floor($figure['y0'] * $scale),
            (int) ceil($figure['x1'] * $scale), (int) ceil($figure['y1'] * $scale)];
        $box = [max(0, $box[0]), max(0, $box[1]), min($width - 1, $box[2]), min($height - 1, $box[3])];
        if ($box[2] - $box[0] < 4 || $box[3] - $box[1] < 4) {
            return null;
        }
        $dark = static function (int $x, int $y) use ($rendering): bool {
            $colour = imagecolorat($rendering, $x, $y);
            return (($colour >> 16 & 0xFF) * 299 + ($colour >> 8 & 0xFF) * 587 + ($colour & 0xFF) * 114) / 1000 < 160;
        };
        // Whether the edge of the box on one side (0 left, 1 top, 2 right, 3 bottom) holds a drawn pixel.
        $inked = static function (array $box, int $side) use ($dark): bool {
            $vertical = $side % 2 === 0;
            $fixed = $box[$side];
            [$from, $to] = $vertical ? [$box[1], $box[3]] : [$box[0], $box[2]];
            for ($position = $from; $position <= $to; $position++) {
                if ($vertical ? $dark($fixed, $position) : $dark($position, $fixed)) {
                    return true;
                }
            }
            return false;
        };
        // What the plan gave to other regions stops the frame ("walls"); words and pictures it gave to no other
        // region may join the drawing ("labels", see ilLearningPageAssistantPagePlan::figureSurroundings).
        $pixels = static fn(array $area): array => [(int) floor($area[0] * $scale), (int) floor($area[1] * $scale),
            (int) ceil($area[2] * $scale), (int) ceil($area[3] * $scale)];
        $walls = array_map($pixels, is_array($figure['walls'] ?? null) ? $figure['walls'] : []);
        $labels = array_map(static fn(array $label): array => [...$pixels($label), (int) ceil(($label[4] ?? 0) * $scale)],
            is_array($figure['labels'] ?? null) ? $figure['labels'] : []);
        $meets = static fn(array $a, array $b): bool => $a[0] <= $b[2] && $b[0] <= $a[2] && $a[1] <= $b[3] && $b[1] <= $a[3];
        $walled = static function (array $area, array $walls) use ($meets): bool {
            foreach ($walls as $wall) {
                if ($meets($area, $wall)) {
                    return true;
                }
            }
            return false;
        };
        $page = [0, 0, $width - 1, $height - 1];
        // Blank edges are taken in to the drawing.
        $tighten = static function (array $box) use ($inked): array {
            for ($side = 0; $side < 4; $side++) {
                $step = $side < 2 ? 1 : -1;
                $other = ($side + 2) % 4;
                while (abs($box[$other] - $box[$side]) > 4 && !$inked($box, $side)) {
                    $box[$side] += $step;
                }
            }
            return $box;
        };
        $box = $tighten($box);
        // What was taken in stays inside: a picture with a blank margin is not cut again by the last tightening.
        $taken = null;
        // The frame grows as long as anything changes: a line that runs over its edge is followed until it ends or
        // reaches a wall (there it is cut off), and a label in or at the frame (no farther off than its own line
        // height; a picture only where it touches the frame) is taken in, unless that would take in a wall.
        do {
            $before = $box;
            for ($side = 0; $side < 4; $side++) {
                $step = $side < 2 ? -1 : 1;
                while ($box[$side] !== $page[$side] && $inked($box, $side)) {
                    $next = $box;
                    $next[$side] += $step;
                    $edge = $side % 2 === 0 ? [$next[$side], $next[1], $next[$side], $next[3]] : [$next[0], $next[$side], $next[2], $next[$side]];
                    if ($walled($edge, $walls)) {
                        break;
                    }
                    $box = $next;
                }
            }
            $outside = array_values(array_filter($walls, static fn(array $wall): bool => !$meets($wall, $box)));
            foreach ($labels as $index => $label) {
                $reach = $label[4];
                $gapX = max(0, $label[0] - $box[2], $box[0] - $label[2]);
                $gapY = max(0, $label[1] - $box[3], $box[1] - $label[3]);
                if ($gapX > $reach || $gapY > $reach) {
                    continue;
                }
                $joined = [min($box[0], $label[0]), min($box[1], $label[1]), max($box[2], $label[2]), max($box[3], $label[3])];
                $joined = [max($page[0], $joined[0]), max($page[1], $joined[1]), min($page[2], $joined[2]), min($page[3], $joined[3])];
                if (!$walled($joined, $outside)) {
                    $box = $joined;
                    $taken = $taken === null ? array_slice($label, 0, 4)
                        : [min($taken[0], $label[0]), min($taken[1], $label[1]), max($taken[2], $label[2]), max($taken[3], $label[3])];
                    unset($labels[$index]);
                }
            }
        } while ($box !== $before);
        $box = $tighten($box);
        if ($taken !== null) {
            $box = [max($page[0], min($box[0], $taken[0])), max($page[1], min($box[1], $taken[1])),
                min($page[2], max($box[2], $taken[2])), min($page[3], max($box[3], $taken[3]))];
        }
        $margin = (int) ceil(0.004 * $width);
        $x = max(0, $box[0] - $margin);
        $y = max(0, $box[1] - $margin);
        $w = min($width - $x, $box[2] - $box[0] + 1 + 2 * $margin);
        $h = min($height - $y, $box[3] - $box[1] + 1 + 2 * $margin);
        $crop = imagecrop($rendering, ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h]);
        if ($crop === false) {
            return null;
        }
        ob_start();
        imagepng($crop, null, 6);
        $data = (string) ob_get_clean();
        imagedestroy($crop);
        // The picture keeps the size it has on the sheet (points to screen pixels, 96/72).
        $displayWidth = max(40, min(720, (int) round($w / $scale * 4 / 3)));
        return ['mime' => 'image/png', 'width' => $w, 'height' => $h, 'data' => base64_encode($data),
            'displayWidth' => $displayWidth, 'displayHeight' => max(1, (int) round($h * $displayWidth / $w)),
            'frame' => [$box[0] / $scale, $box[1] / $scale, ($box[2] + 1) / $scale, ($box[3] + 1) / $scale]];
    }

    /**
     * The PDF of an import is kept until its page plan is built, so that the drawings of the plan can be cut out of
     * it (rule C). The copy lies in the data directory of ILIAS; copies older than an hour are removed.
     * Returns the name of the copy.
     */
    public static function keepForPlan(string $path): ?string
    {
        $folder = self::planCopyFolder();
        if ($folder === null) {
            return null;
        }
        foreach (glob($folder . '/*.pdf') ?: [] as $old) {
            if (filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
        $name = bin2hex(random_bytes(16)) . '.pdf';
        return @copy($path, $folder . '/' . $name) ? $name : null;
    }

    /** The path of a kept PDF (see keepForPlan), or null. */
    public static function planCopy(mixed $name): ?string
    {
        $folder = self::planCopyFolder();
        return $folder !== null && is_string($name) && preg_match('/^[0-9a-f]{32}\.pdf$/', $name) && is_file($folder . '/' . $name)
            ? $folder . '/' . $name : null;
    }

    public static function removePlanCopy(mixed $name): void
    {
        $path = self::planCopy($name);
        if ($path !== null) {
            @unlink($path);
        }
    }

    private static function planCopyFolder(): ?string
    {
        $folder = rtrim(ilFileUtils::getDataDir(), '/') . '/xlpa_plan_pdf';
        if (!is_dir($folder) && !@mkdir($folder, 0770, true)) {
            return null;
        }
        return $folder;
    }

    private static function ocrPage(string $path, int $page, string $output, string $directory, float $deadline): string
    {
        $remaining = (int) floor($deadline - microtime(true));
        if ($remaining < 1) {
            throw new RuntimeException('PDF OCR time limit exceeded');
        }
        $image = $directory . '/page';
        self::runTool(['pdftoppm', '-f', (string) $page, '-l', (string) $page,
            '-scale-to', '2200', '-gray', '-png', '-singlefile', $path, $image], $output, min(8, $remaining));
        $remaining = (int) floor($deadline - microtime(true));
        if ($remaining < 1) {
            throw new RuntimeException('PDF OCR time limit exceeded');
        }
        self::runTool(['tesseract', $image . '.png', 'stdout', '-l', self::ocrLanguages()], $output, min(12, $remaining));
        unlink($image . '.png');
        return trim(file_get_contents($output));
    }

    /**
     * Reads word boxes (pdftotext -bbox-layout) and image boxes (pdftohtml -xml) for every page.
     * Returns null when Poppler cannot supply word positions.
     */
    private static function readLayout(string $path, string $directory, int $pageCount): ?array
    {
        $bbox = $directory . '/bbox.xml';
        try {
            self::runTool(['pdftotext', '-enc', 'UTF-8', '-bbox-layout', $path, $bbox], $directory . '/bbox.log', 15);
        } catch (RuntimeException) {
            return null;
        }
        $document = self::loadPopplerXml((string) file_get_contents($bbox));
        if ($document === null) {
            return null;
        }
        $pages = [];
        foreach ($document->getElementsByTagName('page') as $pageIndex => $pageNode) {
            $lines = [];
            $labels = [];
            foreach ($pageNode->getElementsByTagName('line') as $lineNode) {
                $words = [];
                foreach ($lineNode->getElementsByTagName('word') as $wordNode) {
                    $word = [
                        'text' => preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $wordNode->textContent) ?? '',
                        'x0' => (float) $wordNode->getAttribute('xMin'), 'y0' => (float) $wordNode->getAttribute('yMin'),
                        'x1' => (float) $wordNode->getAttribute('xMax'), 'y1' => (float) $wordNode->getAttribute('yMax'),
                    ];
                    if ($word['text'] === '') {
                        continue;
                    }
                    // Vertical text such as a rotated box label must not split the running text around it.
                    if (mb_strlen($word['text']) >= 3 && $word['y1'] - $word['y0'] > 2.5 * ($word['x1'] - $word['x0'])) {
                        $labels[] = ['kind' => 'label'] + $word;
                        continue;
                    }
                    $words[] = $word;
                }
                if ($words) {
                    $lines[] = $words;
                }
            }
            // Gaps of a gap text that the PDF draws as lines become "______" in the text (see writeInLines).
            $lines = array_map([self::class, 'lineFromWords'], self::writeInLines($path, $directory, $pageIndex + 1, $lines));
            $pages[$pageIndex + 1] = [
                'width' => (float) $pageNode->getAttribute('width'),
                'height' => (float) $pageNode->getAttribute('height'),
                'lines' => $lines, 'labels' => $labels, 'images' => null,
            ];
        }
        if (count($pages) !== $pageCount) {
            return null;
        }
        $html = $directory . '/html';
        mkdir($html, 0700);
        try {
            self::runTool(['pdftohtml', '-xml', '-zoom', '2', '-q', '-nodrm', $path, $html . '/layout'], $directory . '/html.log', 20);
            $positions = self::loadPopplerXml((string) @file_get_contents($html . '/layout.xml'));
        } catch (RuntimeException) {
            $positions = null;
        }
        // The fonts of the PDF (family and colour): pdftohtml names each once and numbers it; the ids hold for all pages.
        $fonts = [];
        foreach ($positions?->getElementsByTagName('fontspec') ?? [] as $fontNode) {
            $fonts[$fontNode->getAttribute('id')] = self::fontSignature($fontNode->getAttribute('family'), $fontNode->getAttribute('color'));
        }
        foreach ($positions?->getElementsByTagName('page') ?? [] as $pageNode) {
            $number = (int) $pageNode->getAttribute('number');
            if (!isset($pages[$number])) {
                continue;
            }
            $boxes = [];
            foreach ($pageNode->getElementsByTagName('image') as $image) {
                $left = (float) $image->getAttribute('left') / 2;
                $top = (float) $image->getAttribute('top') / 2;
                $width = (float) $image->getAttribute('width') / 2;
                $height = (float) $image->getAttribute('height') / 2;
                $boxes[] = [
                    'x0' => min($left, $left + $width), 'x1' => max($left, $left + $width),
                    'y0' => min($top, $top + $height), 'y1' => max($top, $top + $height),
                ];
            }
            $pages[$number]['images'] = $boxes;
            self::markWordFonts($pages[$number], $pageNode, $fonts);
            self::markBoldWords($pages[$number], $pageNode);
        }
        return $pages;
    }

    /**
     * A font as the answer detector compares it: the family without the subset prefix ("AAAAAC+") and without its
     * cut (bold, italic: "Aptos-Bold", "Arial,Italic", "TimesNewRomanPS-BoldMT"), then the colour. A heading in the
     * bold cut of the body font is the same family; text that a learner typed into the sheet usually is not.
     */
    public static function fontSignature(string $family, string $colour): string
    {
        $family = (string) preg_replace('/^[A-Z]{6}\+/', '', trim($family));
        $family = (string) preg_replace('/[-,].*$/', '', $family);
        $family = (string) preg_replace('/(?:PSMT|PS|MT)$/', '', $family);
        return mb_strtolower($family) . '|' . mb_strtolower(trim($colour));
    }

    /**
     * Gives every word of a page the fonts it is set in ("fonts": signatures, see fontSignature), from the runs of
     * pdftohtml whose box holds the middle of the word. The answer detector of the page plan uses them to tell the
     * printed sheet from what was filled in later (ilLearningPageAssistantPagePlan::moveFilledAnswers).
     */
    private static function markWordFonts(array &$page, DOMElement $pageNode, array $fonts): void
    {
        foreach ($pageNode->getElementsByTagName('text') as $run) {
            $font = $fonts[$run->getAttribute('font')] ?? null;
            // A run without letters (a bullet, a blank) says nothing about the words around it.
            if ($font === null || !preg_match('/[\p{L}\p{N}]/u', $run->textContent)) {
                continue;
            }
            // pdftohtml was called with zoom 2: its positions are twice the PDF points of the word boxes.
            $left = (float) $run->getAttribute('left') / 2;
            $top = (float) $run->getAttribute('top') / 2;
            $right = $left + (float) $run->getAttribute('width') / 2;
            $bottom = $top + (float) $run->getAttribute('height') / 2;
            foreach ($page['lines'] as $lineIndex => $line) {
                foreach ($line['words'] as $wordIndex => $word) {
                    $x = ($word['x0'] + $word['x1']) / 2;
                    $y = ($word['y0'] + $word['y1']) / 2;
                    if ($x >= $left && $x <= $right && $y >= $top && $y <= $bottom) {
                        $page['lines'][$lineIndex]['words'][$wordIndex]['fonts'][$font] = true;
                    }
                }
            }
        }
    }

    /**
     * Marks the words of a page that the PDF sets in bold ("bold" on the word, true when all its letters and digits
     * are bold). The word boxes of pdftotext carry no font; pdftohtml gives runs of text with <b> for bold. A run is
     * matched to the words whose middle lies in its box, and only if both hold the same words, so that nothing is
     * marked by guess.
     */
    private static function markBoldWords(array &$page, DOMElement $pageNode): void
    {
        foreach ($pageNode->getElementsByTagName('text') as $run) {
            if ($run->getElementsByTagName('b')->length === 0) {
                continue;
            }
            // The characters of the run with a flag for bold, then cut into words at white space.
            $characters = [];
            $collect = static function (DOMNode $node, bool $bold) use (&$collect, &$characters): void {
                foreach ($node->childNodes as $child) {
                    if ($child instanceof DOMText) {
                        foreach (mb_str_split($child->data) as $character) {
                            $characters[] = [$character, $bold];
                        }
                    } elseif ($child instanceof DOMElement) {
                        $collect($child, $bold || $child->tagName === 'b');
                    }
                }
            };
            $collect($run, false);
            $tokens = [[]];
            foreach ($characters as $character) {
                if (preg_match('/^\s$/u', $character[0])) {
                    $tokens[] = [];
                } else {
                    $tokens[count($tokens) - 1][] = $character;
                }
            }
            $tokens = array_values(array_filter($tokens));
            // pdftohtml was called with zoom 2: its positions are twice the PDF points of the word boxes.
            $left = (float) $run->getAttribute('left') / 2;
            $top = (float) $run->getAttribute('top') / 2;
            $right = $left + (float) $run->getAttribute('width') / 2;
            $bottom = $top + (float) $run->getAttribute('height') / 2;
            $found = [];
            foreach ($page['lines'] as $lineIndex => $line) {
                foreach ($line['words'] as $wordIndex => $word) {
                    $x = ($word['x0'] + $word['x1']) / 2;
                    $y = ($word['y0'] + $word['y1']) / 2;
                    if ($x >= $left && $x <= $right && $y >= $top && $y <= $bottom) {
                        $found[] = [$lineIndex, $wordIndex, $word['x0']];
                    }
                }
            }
            usort($found, static fn(array $a, array $b): int => $a[2] <=> $b[2]);
            if (count($found) !== count($tokens)) {
                continue;
            }
            foreach ($found as $position => [$lineIndex, $wordIndex]) {
                $token = $tokens[$position];
                $text = implode('', array_column($token, 0));
                // The word box may carry punctuation that the PDF set in a run of its own ("an" + ",").
                $wordText = $page['lines'][$lineIndex]['words'][$wordIndex]['text'];
                if ($text !== $wordText && !(str_starts_with($wordText, $text)
                    && preg_match('/^[^\p{L}\p{N}]+$/u', substr($wordText, strlen($text))))) {
                    continue;
                }
                $letters = array_filter($token, static fn(array $character): bool => preg_match('/[\p{L}\p{N}]/u', $character[0]) === 1);
                if ($letters && !array_filter($letters, static fn(array $character): bool => !$character[1])) {
                    $page['lines'][$lineIndex]['words'][$wordIndex]['bold'] = true;
                }
            }
        }
    }

    /** A bold word in the markup of ILIAS ([str]…[/str]); punctuation at its end ("an,") stays outside. */
    private static function boldWord(string $text): string
    {
        if (!preg_match('/^(.*[\p{L}\p{N}])([^\p{L}\p{N}]*)$/u', $text, $match)) {
            return $text;
        }
        return '[str]' . $match[1] . '[/str]' . $match[2];
    }

    private static function loadPopplerXml(string $xml): ?DOMDocument
    {
        if ($xml === '') {
            return null;
        }
        // Control characters are not allowed in XML; some PDFs carry them as bullet glyphs (e.g. U+0007 before a list
        // point), and poppler writes them unchanged, which would make the whole page layout unreadable.
        $xml = preg_replace(['/<!DOCTYPE[^>]*>/i', '/\sxmlns="[^"]*"/', '/[\x00-\x08\x0B\x0C\x0E-\x1F]/'], '', $xml) ?? '';
        $document = new DOMDocument();
        return $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT) ? $document : null;
    }

    /** Shortest drawn line (in points) that counts as a line to write in. */
    private const WRITE_IN_MIN = 18.0;

    /** Resolution of the page picture in which drawn lines are looked for (2 pixels per point). */
    private const WRITE_IN_DPI = 144;

    /**
     * Gaps of a gap text, drawn as lines in the PDF and not written with underscores, carry no text, so the sentence
     * runs together ("Der (bzw. in der Region …"). Here they are found in a grey picture of the page: a dark
     * horizontal line on the base line of the text, where no word stands, next to a word of that line. Each such line
     * becomes a word "______" (longer lines give more underscores), so that the gap stays in the text.
     * Lines under words (underlining, table borders) touch a word and are left alone, and so are lines without text
     * beside them (answer lines below a task). Without the picture the words stay as they are.
     *
     * @param list<list<array>> $lines the words of each line of the page
     * @return list<list<array>>
     */
    private static function writeInLines(string $path, string $directory, int $page, array $lines): array
    {
        if ($lines === []) {
            return $lines;
        }
        $file = $directory . '/writein-' . $page;
        try {
            self::runTool(['pdftoppm', '-f', (string) $page, '-l', (string) $page, '-r', (string) self::WRITE_IN_DPI,
                '-gray', '-singlefile', $path, $file], $directory . '/writein.log', 10);
        } catch (RuntimeException) {
            return $lines;
        }
        $picture = @file_get_contents($file . '.pgm');
        @unlink($file . '.pgm');
        // A binary grey map: "P5", width, height, maximum value, then one byte per pixel.
        if ($picture === false || !preg_match('/^P5\s+(\d+)\s+(\d+)\s+255\s/', $picture, $header)) {
            return $lines;
        }
        [$width, $height] = [(int) $header[1], (int) $header[2]];
        $offset = strlen($header[0]);
        if (strlen($picture) < $offset + $width * $height) {
            return $lines;
        }
        $scale = self::WRITE_IN_DPI / 72;
        $words = array_merge([], ...$lines);
        // The dark stretches of one pixel row between two x positions (in points), at least WRITE_IN_MIN long.
        $runs = static function (int $row) use ($picture, $offset, $width, $scale): array {
            $found = [];
            $start = null;
            $base = $offset + $row * $width;
            for ($x = 0; $x <= $width; $x++) {
                $dark = $x < $width && ord($picture[$base + $x]) < 110;
                if ($dark && $start === null) {
                    $start = $x;
                } elseif (!$dark && $start !== null) {
                    if (($x - $start) / $scale >= self::WRITE_IN_MIN) {
                        $found[] = [$start / $scale, $x / $scale, $row];
                    }
                    $start = null;
                }
            }
            return $found;
        };
        // How many pixel rows the dark stretch is thick at a few points along it: a line to write in is thin, a
        // filled box or a shaded table head is not.
        $thin = static function (float $x0, float $x1, int $row) use ($picture, $offset, $width, $height, $scale): bool {
            foreach ([0.25, 0.5, 0.75] as $share) {
                $x = (int) round(($x0 + ($x1 - $x0) * $share) * $scale);
                $thickness = 0;
                for ($y = max(0, $row - 8); $y <= min($height - 1, $row + 8); $y++) {
                    $thickness += ord($picture[$offset + $y * $width + $x]) < 110 ? 1 : 0;
                }
                if ($thickness > 2 * $scale + 1) {
                    return false;
                }
            }
            return true;
        };
        $added = [];
        foreach ($lines as $index => $line) {
            $base = max(array_column($line, 'y1'));
            $top = min(array_column($line, 'y0'));
            // The words of the whole page on this base line: a gap lies between words that pdftotext may keep in
            // lines of their own.
            $row = array_values(array_filter($words, static fn(array $word): bool => abs($word['y1'] - $base) < 2.5));
            // The drawn line lies about on the base line of the text, which is above the bottom of the word boxes
            // (they include the descenders).
            $candidates = [];
            for ($y = (int) floor(($base - 5) * $scale); $y <= (int) ceil(($base + 4) * $scale) && $y < $height; $y++) {
                foreach ($runs(max(0, $y)) as $run) {
                    $candidates[] = $run;
                }
            }
            foreach ($candidates as [$x0, $x1, $pixelRow]) {
                if (!$thin($x0, $x1, $pixelRow)) {
                    continue;
                }
                $free = true;
                $beside = false;
                foreach ($row as $word) {
                    if ($word['x1'] > $x0 + 1 && $word['x0'] < $x1 - 1) {
                        $free = false;
                        break;
                    }
                    if (abs($word['x1'] - $x0) < 12 || abs($word['x0'] - $x1) < 12) {
                        $beside = true;
                    }
                }
                // A word of this line must stand beside it. A drawn line is several pixels thick and can lie beside
                // the words of two lines of pdftotext on the same base line: it is taken once.
                $taken = array_filter($added, static fn(array $other): bool
                    => abs($other[0] - $base) < 2.5 && $other[1] < $x1 - 1 && $other[2] > $x0 + 1);
                if (!$free || !$beside || $taken) {
                    continue;
                }
                $added[] = [$base, $x0, $x1];
                $lines[$index][] = ['text' => str_repeat('_', max(6, min(30, (int) round(($x1 - $x0) / 6)))),
                    'x0' => $x0, 'y0' => $top, 'x1' => $x1, 'y1' => $base];
            }
            // The words of a line stay in reading order.
            usort($lines[$index], static fn(array $a, array $b): int => $a['x0'] <=> $b['x0']);
        }
        return $lines;
    }

    private static function lineFromWords(array $words): array
    {
        return [
            'words' => $words,
            'x0' => min(array_column($words, 'x0')), 'x1' => max(array_column($words, 'x1')),
            'y0' => min(array_column($words, 'y0')), 'y1' => max(array_column($words, 'y1')),
        ];
    }

    private static function layoutBlocks(string $path, string $output, string $directory, array $pages, array &$images, float $deadline): array
    {
        $usedOcr = false;
        $pages = self::removeRunningHeaders($pages);
        $heights = [];
        foreach ($pages as $page) {
            foreach ($page['lines'] as $line) {
                $heights[] = [round($line['y1'] - $line['y0'], 1), mb_strlen(self::plainLine($line))];
            }
        }
        $bodySize = self::weightedMedian($heights) ?: 10.0;
        $documentWords = self::documentWords($pages);

        $items = [];
        $textBytes = 0;
        foreach ($pages as $number => $page) {
            [$page['lines'], $notes] = self::marginNotes($page);
            $paragraphs = self::attachNotes(self::paragraphs($page['lines'], $documentWords), $notes);
            $text = implode('', array_column($paragraphs, 'text'));
            $pageEntries = array_values(array_filter($images['entries'], static fn(array $entry): bool => $entry['page'] === $number));
            // A page covered by one picture is a scan, even if a scanner already put a text layer on it: that layer is
            // often broken into single words, so the page is recognised anew.
            $scanBackground = false;
            foreach (is_array($page['images']) && count($page['images']) === count($pageEntries) ? $page['images'] : [] as $ordinal => $box) {
                if ($pageEntries[$ordinal]['mediaId'] !== null
                    && ($box['x1'] - $box['x0']) * ($box['y1'] - $box['y0']) >= 0.7 * $page['width'] * $page['height']) {
                    $scanBackground = true;
                }
            }
            if ($scanBackground || mb_strlen(preg_replace('/\s+/u', '', $text) ?? '') < 16) {
                // Scanned page: recognise the full page and keep its images below the text.
                $ocr = self::cleanPageText(self::ocrPage($path, $number, $output, $directory, $deadline));
                $usedOcr = true;
                foreach (self::textBlocks($ocr) as $block) {
                    $items[] = ['kind' => 'block', 'block' => $block];
                }
                // A scan is one picture of the whole page: its text is read above, so only the drawings on it are
                // cut out. If none is found the page picture stays, unless the page held enough text.
                $crops = [];
                if (mb_strlen($ocr) > 40 && microtime(true) < $deadline - 6) {
                    try {
                        $crops = self::figureCrops($path, $number, $directory, $output, $deadline);
                    } catch (Throwable) {
                        $crops = [];
                    }
                }
                foreach ($crops as $crop) {
                    $id = 'pdf-image-' . (count($images['media']) + 1);
                    $images['media'][$id] = $crop + ['alt' => '', 'align' => 'Left', 'sourcePage' => $number];
                    $items[] = ['kind' => 'image', 'mediaId' => $id];
                }
                foreach ($crops || mb_strlen($ocr) > 200 ? [] : $pageEntries as $entry) {
                    if ($entry['mediaId'] !== null) {
                        $items[] = ['kind' => 'image', 'mediaId' => $entry['mediaId']];
                    }
                }
                continue;
            }
            $textBytes += strlen($text);
            if ($textBytes > 150000) {
                throw new RuntimeException('PDF extracted text limit exceeded');
            }
            $placed = [];
            $unplaced = [];
            $boxes = $page['images'];
            $positioned = is_array($boxes) && count($boxes) === count($pageEntries);
            foreach ($pageEntries as $ordinal => $entry) {
                $box = $positioned ? $boxes[$ordinal] : null;
                // A searchable scan: the page picture lies under the recognised text. Only the drawings on it are
                // cut out; the picture itself would repeat the text.
                if ($entry['mediaId'] !== null && $box !== null
                    && ($box['x1'] - $box['x0']) * ($box['y1'] - $box['y0']) >= 0.7 * $page['width'] * $page['height']) {
                    $crops = [];
                    if (microtime(true) < $deadline - 6) {
                        try {
                            $crops = self::figureCrops($path, $number, $directory, $output, $deadline);
                        } catch (Throwable) {
                            $crops = [];
                        }
                    }
                    foreach ($crops as $crop) {
                        $id = 'pdf-image-' . (count($images['media']) + 1);
                        $images['media'][$id] = $crop + ['alt' => '', 'align' => 'Left', 'sourcePage' => $number];
                        $unplaced[] = $id;
                    }
                    continue;
                }
                if ($entry['mediaId'] !== null) {
                    if ($box === null) {
                        $unplaced[] = $entry['mediaId'];
                    } else {
                        $placed[] = ['kind' => 'image', 'mediaId' => $entry['mediaId']] + $box;
                    }
                } elseif ($entry['textCandidate'] && $box !== null && microtime(true) < $deadline - 3) {
                    $recognized = self::recognizeRegion($path, $number, $box, $directory, $bodySize);
                    if ($recognized !== null) {
                        $placed[] = ['kind' => 'text', 'text' => self::restoreDiacritics($recognized, $documentWords)] + $box;
                        $usedOcr = $usedOcr ?: 'image';
                    }
                }
            }
            array_push($placed, ...$page['labels']);
            array_push($items, ...self::placeElements($paragraphs, $placed, $bodySize));
            foreach ($unplaced as $id) {
                $items[] = ['kind' => 'image', 'mediaId' => $id];
            }
        }
        return [self::finishBlocks($items, $bodySize), $usedOcr];
    }

    /**
     * A worksheet followed by its solution sheet repeats tasks and pictures. Of content that comes again later, the
     * later copy stays, since it stands with the solution: an image with the same data, a passage of at least
     * 30 characters that recurs (or is the start of a later passage, or the other way round), and the lines that
     * follow such a passage in the same order in both places.
     */
    public static function dropRepeatedContent(array $blocks, array $media): array
    {
        $norm = static fn(string $text): string => mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? '');
        $keys = array_map(static fn(array $block): string => $norm((string) $block['text']), $blocks);
        $count = count($blocks);
        $drop = [];
        $matches = 0;
        $firstLater = $count;
        for ($i = 0; $i < $count; $i++) {
            if (isset($drop[$i]) || mb_strlen($keys[$i]) < 30) {
                continue;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                if (mb_strlen($keys[$j]) < 30 || !(str_starts_with($keys[$i], $keys[$j]) || str_starts_with($keys[$j], $keys[$i]))) {
                    continue;
                }
                $drop[$i] = true;
                $matches++;
                $firstLater = min($firstLater, $j);
                // The following lines go too while they recur in the same order; pictures in between do not count.
                $a = $i + 1;
                $b = $j + 1;
                while (true) {
                    while ($a < $j && $keys[$a] === '') {
                        $a++;
                    }
                    while ($b < $count && $keys[$b] === '') {
                        $b++;
                    }
                    if ($a >= $j || $b >= $count || $keys[$a] !== $keys[$b]) {
                        break;
                    }
                    $drop[$a++] = true;
                    $b++;
                }
                break;
            }
        }
        // One recurring passage is a repetition in the text, not a worksheet followed by its solution sheet.
        if ($matches < 2) {
            $drop = [];
        }
        // Pictures: the last copy of the same data stays.
        // On the solution sheet, what the worksheet did not have is the solution: it is marked, so that the import
        // can close it in an accordion behind its task. A passage that starts with the task and goes on with the answer
        // ("Nennen Sie … Begriffe. Begriff A, Begriff B …") is split there.
        if ($drop) {
            $earlier = implode('|', array_intersect_key($keys, $drop));
            $start = $firstLater;
            $marked = [];
            foreach ($blocks as $index => $block) {
                if ($index < $start || isset($drop[$index]) || $keys[$index] === '' || isset($block['rows']) || ($block['heading'] ?? 0) > 0
                    || preg_match('/^\h*https?:\/\//u', (string) $block['text'])) {
                    $marked[] = $block;
                    continue;
                }
                $sentences = preg_split('/(?<=\p{L}{2}[.!?:])\h+(?=\S)/u', (string) $block['text']) ?: [(string) $block['text']];
                $task = 0;
                while ($task < count($sentences) && $norm(implode(' ', array_slice($sentences, 0, $task + 1))) !== ''
                    && str_contains($earlier, $norm(implode(' ', array_slice($sentences, 0, $task + 1))))) {
                    $task++;
                }
                if ($task === count($sentences)) {
                    $marked[] = $block;
                    continue;
                }
                if ($task > 0) {
                    $marked[] = ['text' => implode(' ', array_slice($sentences, 0, $task)), 'imageIds' => []] + $block;
                    $block['imageIds'] = [];
                }
                $marked[] = ['text' => implode(' ', array_slice($sentences, $task)), 'solution' => true] + $block;
            }
            $blocks = $marked;
            $keys = array_map(static fn(array $block): string => $norm((string) $block['text']), $blocks);
            $shifted = [];
            // Indexes moved by the splits: the dropped passages are found again by their place before the solution sheet.
            foreach ($blocks as $index => $block) {
                if ($index < $start && isset($drop[$index])) {
                    $shifted[$index] = true;
                }
            }
            $drop = $shifted;
        }
        // The hash of the source pixels where known: a masked picture is re-encoded with a timestamp each time.
        $hash = static fn(string $id): ?string => isset($media[$id]) ? (string) ($media[$id]['hash'] ?? md5((string) ($media[$id]['data'] ?? ''))) : null;
        $last = [];
        foreach ($blocks as $block) {
            foreach ($block['imageIds'] ?? [] as $id) {
                if ($hash($id) !== null) {
                    $last[$hash($id)] = $id;
                }
            }
        }
        $result = [];
        foreach ($blocks as $index => $block) {
            if (isset($drop[$index])) {
                // The text goes; its pictures are judged on their own.
                $block['text'] = '';
            }
            $block['imageIds'] = array_values(array_filter($block['imageIds'] ?? [], static fn(string $id): bool
                => $hash($id) === null || $last[$hash($id)] === $id));
            if (trim((string) $block['text']) === '' && !$block['imageIds']) {
                continue;
            }
            $result[] = $block;
        }
        return $result;
    }

    private static function imageBlock(string $id): array
    {
        return ['text' => '', 'heading' => 0, 'callout' => '', 'imageIds' => [$id]];
    }

    /**
     * Removes header and footer lines that repeat on several pages, such as name fields and page labels.
     */
    private static function removeRunningHeaders(array $pages): array
    {
        $key = static fn(string $text): string => preg_replace('/\d+/u', '#', mb_strtolower(trim($text))) ?? $text;
        // Top and bottom margins, and labels in capitals that a booklet repeats on its pages ("ARBEITSMATERIAL").
        $margin = static fn(array $line, array $page): bool => $line['y1'] < $page['height'] * 0.11 || $line['y0'] > $page['height'] * 0.93
            || preg_match('/^[\p{Lu}\d\h()\/.\-–]{10,}$/u', self::plainLine($line)) === 1;
        $seen = [];
        foreach ($pages as $number => $page) {
            foreach ($page['lines'] as $line) {
                if ($margin($line, $page)) {
                    $seen[$key(self::plainLine($line))][$number] = true;
                }
            }
            // The same mark may come as a rotated label on some pages and as a line on others.
            foreach ($page['labels'] ?? [] as $label) {
                $seen[$key($label['text'] ?? '')][$number] = true;
            }
        }
        foreach ($pages as $number => $page) {
            foreach ($page['lines'] as $index => $line) {
                // A short label followed by ": value" on the same baseline is a form field of the print header.
                foreach ($page['lines'] as $other) {
                    if (abs($other['y0'] - $line['y0']) < 2 && $other['x0'] > $line['x1'] && $other['x0'] - $line['x1'] < 80
                        && str_word_count(self::plainLine($line)) <= 2 && preg_match('/^:/u', self::plainLine($other))
                        && $margin($line, $page)) {
                        $page['lines'][$index]['formLabel'] = true;
                    }
                }
            }
            $pages[$number]['lines'] = array_values(array_filter(
                $page['lines'],
                static function (array $line) use ($number, $page, $seen, $key, $margin, $pages): bool {
                    $text = self::plainLine($line);
                    // Empty form fields (a short label in the margin before a colon) are print artefacts.
                    if (!empty($line['formLabel'])) {
                        return false;
                    }
                    if (!$margin($line, $page) || count($pages) < 2 || count($seen[$key($text)] ?? []) < 2) {
                        return true;
                    }
                    // The first copy of a running title stays; repeated copies and form fields are print artefacts.
                    // A line on three or more pages is the running head of a booklet: no copy stays.
                    return count($seen[$key($text)]) < 3 && $number === array_key_first($seen[$key($text)]) && $line['y1'] < $page['height'] * 0.11
                        // Form fields and page numbers are not titles.
                        && !preg_match('/^\p{L}{1,14}\h*:\h*\S{0,14}$|^\S{0,14}\h*:\h*\S{0,14}$|^[\d\h\/.-]+$/u', $text);
                }
            ));
            // A rotated label that comes back on three or more pages is a print mark of the booklet as well.
            $pages[$number]['labels'] = array_values(array_filter($page['labels'] ?? [], static fn(array $label): bool
                => count($seen[$key($label['text'] ?? '')] ?? []) < 3));
            foreach ($pages[$number]['lines'] as $index => $line) {
                if ($margin($line, $page) && count($seen[$key(self::plainLine($line))] ?? []) > 1) {
                    $pages[$number]['lines'][$index]['runningTitle'] = true;
                }
            }
        }
        return $pages;
    }

    /**
     * Rule D1 (margin column): a narrow column beside wide lines of running text, with a few short entries, holds
     * margin notes, not table cells. Decided by geometry only: the note starts right of the text column, is short,
     * and stands beside a line of running text that spans most of the text width. The notes are taken out of the
     * lines (so that no table is built from text and note) and returned with their vertical position.
     */
    /**
     * Rule A7: a QR code on a printed sheet stands for a link. Each picture is given to zbarimg (zbar-tools); a picture
     * that holds a web address gets it as 'link'. Without zbarimg, or for a picture that is no QR code, nothing changes.
     */
    private static function readQrCodes(array $media, string $directory): array
    {
        foreach ($media as $id => $item) {
            if (($item['width'] ?? 0) > 2000 || ($item['height'] ?? 0) > 2000 || !is_string($item['data'] ?? null)) {
                continue;
            }
            $file = $directory . '/qr-' . preg_replace('/[^a-z0-9-]/i', '', (string) $id) . '.png';
            file_put_contents($file, base64_decode($item['data']));
            try {
                self::runTool(['zbarimg', '--quiet', '--raw', $file], $file . '.txt', 5);
            } catch (RuntimeException) {
                // No QR code in the picture, or zbarimg is not installed: once missing, it is not tried again.
                if (!is_file($file . '.txt.err') || str_contains((string) file_get_contents($file . '.txt.err'), 'zbarimg')) {
                    break;
                }
                continue;
            }
            $value = trim(strtok((string) file_get_contents($file . '.txt'), "\n") ?: '');
            if (preg_match('~^https?://\S+$~i', $value)) {
                $media[$id]['link'] = $value;
            }
        }
        return $media;
    }

    /** A raised o or 0 after a number is the degree sign of the original: "-30^{o}C", "130 oC" become "-30 °C", "130 °C". */
    public static function degreeSigns(string $text): string
    {
        return preg_replace(['/(\d)\h*\^\{[oO0°]\}\h*([CF])\b/u', '/(\d)\h*[oO°]([CF])\b/u'], '$1 °$2', $text) ?? $text;
    }

    /**
     * A QR code becomes a link: on the short reference in brackets at the end of one of the paragraphs just before it
     * ("(§437 BGB)" becomes a link to the law), or else a link of its own where the code stood. The picture goes.
     */
    public static function linkQrCodes(array $blocks, array $links): array
    {
        if (!$links) {
            return $blocks;
        }
        $result = [];
        foreach ($blocks as $block) {
            $ids = $block['imageIds'] ?? [];
            $qr = array_values(array_filter($ids, static fn(string $id): bool => isset($links[$id])));
            if (!$qr) {
                $result[] = $block;
                continue;
            }
            $block['imageIds'] = array_values(array_diff($ids, $qr));
            foreach ($qr as $id) {
                $placed = false;
                for ($i = count($result) - 1; $i >= max(0, count($result) - 4) && !$placed; $i--) {
                    $text = (string) ($result[$i]['text'] ?? '');
                    if (!isset($result[$i]['rows']) && preg_match('/\((?!\[)([^()\[\]]{2,40})\)\s*$/u', $text, $match)
                        && preg_match_all('/\S+/u', $match[1]) <= 4) {
                        $result[$i]['text'] = mb_substr($text, 0, mb_strlen($text) - mb_strlen($match[0]))
                            . '([' . trim($match[1]) . '](' . $links[$id] . '))';
                        $placed = true;
                    }
                }
                if (!$placed) {
                    $result[] = ['text' => '[' . ilLearningPageAssistantPlugin::pageText('pdf_qr_link') . '](' . $links[$id] . ')',
                        'heading' => 0, 'callout' => '', 'imageIds' => []] + (isset($block['task']) ? ['task' => $block['task']] : []);
                }
            }
            if ($block['imageIds'] || trim((string) ($block['text'] ?? '')) !== '') {
                $result[] = $block;
            }
        }
        return $result;
    }

    /**
     * Material for the AI page plan: a picture of every page, the text of the pages in small numbered pieces with
     * their position, and the pictures of the PDF with their position. A line is cut where a wide gap separates
     * columns, so that each piece belongs to one column, one box or one table cell. The AI sees the pages and puts
     * the numbered pieces in order; the wording of the page always comes from these pieces.
     */
    private static function planInput(string $path, string $directory, array $pages, array &$images): ?array
    {
        $result = ['pages' => [], 'fragments' => [], 'images' => []];
        // Recognising scanned pages takes time; the plan has its own budget beside the import's.
        @set_time_limit(240);
        $deadline = microtime(true) + 150;
        foreach ($pages as $number => $page) {
            $entries = array_values(array_filter($images['entries'], static fn(array $entry): bool => $entry['page'] === $number));
            $boxes = is_array($page['images']) && count($page['images']) === count($entries) ? $page['images'] : [];
            // Text inside pictures and scanned pages: recognised with its position (rule P-9).
            $area = $page['width'] * $page['height'];
            $pictured = 0.0;
            $scan = false;
            foreach ($boxes as $ordinal => $box) {
                $share = ($box['x1'] - $box['x0']) * ($box['y1'] - $box['y0']) / max(1.0, $area);
                $pictured += min(1.0, $share);
                if ($share >= 0.7) {
                    $scan = true;
                }
            }
            $textLength = mb_strlen(implode('', array_map(static fn(array $line): string => self::plainLine($line), $page['lines'])));
            $recognised = [];
            if (($scan || $pictured >= 0.15 || $textLength < 200) && microtime(true) < $deadline - 10) {
                try {
                    $recognised = self::recognisedLines($path, $number, $page, $directory, $deadline);
                } catch (RuntimeException) {
                    $recognised = [];
                }
            }
            $page['lines'] = array_merge($page['lines'], $recognised);
            $prefix = $directory . '/plan-' . $number;
            try {
                self::runTool(['pdftoppm', '-jpeg', '-jpegopt', 'quality=70', '-r', '80', '-f', (string) $number, '-l', (string) $number,
                    '-singlefile', $path, $prefix], $directory . '/plan.log', 15);
            } catch (RuntimeException) {
                return null;
            }
            $picture = @file_get_contents($prefix . '.jpg');
            if ($picture === false || $picture === '') {
                return null;
            }
            $result['pages'][$number] = ['width' => $page['width'], 'height' => $page['height'], 'image' => base64_encode($picture)];
            $count = 0;
            $lines = $page['lines'];
            usort($lines, static fn(array $a, array $b): int => [round($a['y0']), $a['x0']] <=> [round($b['y0']), $b['x0']]);
            foreach ($lines as $line) {
                $segments = [[]];
                foreach ($line['words'] as $word) {
                    $current = $segments[count($segments) - 1];
                    $last = $current ? $current[count($current) - 1] : null;
                    // OCR already keeps columns apart in its lines; only the text layer is cut at wide gaps.
                    if ($last !== null && empty($line['ocr']) && $word['x0'] - $last['x1'] > max(12.0, 1.2 * ($word['y1'] - $word['y0']))) {
                        $segments[] = [];
                    }
                    $segments[count($segments) - 1][] = $word;
                }
                foreach ($segments as $words) {
                    // Recognised words are joined plainly: their box heights vary too much for sub- and superscripts.
                    $text = trim(empty($line['ocr']) ? self::lineText($words, true) : implode(' ', array_column($words, 'text')));
                    if ($text === '') {
                        continue;
                    }
                    // The fonts of the piece for the answer detector: null when a word with letters has none known
                    // (recognised text, a word pdftohtml placed elsewhere), so that nothing is judged by guess.
                    $fonts = [];
                    foreach ($words as $word) {
                        if (!preg_match('/[\p{L}\p{N}]/u', $word['text'])) {
                            continue;
                        }
                        if (empty($word['fonts']) || $fonts === null) {
                            $fonts = null;
                            continue;
                        }
                        $fonts += $word['fonts'];
                    }
                    $count++;
                    $result['fragments']['s' . $number . '.' . $count] = ['page' => $number, 'text' => $text,
                        'ocr' => !empty($line['ocr']), 'fonts' => $fonts === null || !empty($line['ocr']) ? null : array_keys($fonts),
                        'x0' => min(array_column($words, 'x0')), 'y0' => min(array_column($words, 'y0')),
                        'x1' => max(array_column($words, 'x1')), 'y1' => max(array_column($words, 'y1'))];
                }
            }
            foreach ($entries as $ordinal => $entry) {
                $box = $boxes[$ordinal] ?? null;
                // The picture of a scanned page is the page itself: its drawings are cut out below instead.
                if ($box !== null && ($box['x1'] - $box['x0']) * ($box['y1'] - $box['y0']) >= 0.7 * $area) {
                    continue;
                }
                if ($entry['mediaId'] !== null && isset($images['media'][$entry['mediaId']])) {
                    $result['images'][$entry['mediaId']] = ['page' => $number, 'link' => $images['media'][$entry['mediaId']]['link'] ?? null]
                        + ($boxes[$ordinal] ?? ['x0' => 0.0, 'y0' => 0.0, 'x1' => 0.0, 'y1' => 0.0]);
                    // The picture keeps the size it has on the sheet (points to screen pixels, 96/72), not the size of
                    // its pixels, which is often twice as large or more.
                    if ($box !== null && $box['x1'] - $box['x0'] >= 20 && $box['y1'] - $box['y0'] >= 20) {
                        $images['media'][$entry['mediaId']]['width'] = (int) round(($box['x1'] - $box['x0']) * 4 / 3);
                        $images['media'][$entry['mediaId']]['height'] = (int) round(($box['y1'] - $box['y0']) * 4 / 3);
                    }
                }
            }
            if ($scan && microtime(true) < $deadline - 10) {
                try {
                    $crops = self::figureCrops($path, $number, $directory, $directory . '/plan-figure.txt', $deadline);
                } catch (Throwable) {
                    $crops = [];
                }
                foreach ($crops as $crop) {
                    $id = 'pdf-image-' . (count($images['media']) + 1);
                    $relative = $crop['relative'] ?? [0, 0, 0, 0];
                    unset($crop['relative']);
                    $images['media'][$id] = $crop + ['alt' => '', 'align' => 'Left', 'sourcePage' => $number];
                    $result['images'][$id] = ['page' => $number, 'link' => null,
                        'x0' => $relative[0] * $page['width'], 'y0' => $relative[1] * $page['height'],
                        'x1' => $relative[2] * $page['width'], 'y1' => $relative[3] * $page['height']];
                }
            }
        }
        return $result['fragments'] ? $result : null;
    }

    /**
     * The words that OCR finds on a page, with their position in PDF points, as lines like those of the text layer.
     * Words that lie on text the PDF already has are left out, so that only text in pictures and scans is added.
     */
    private static function recognisedLines(string $path, int $number, array $page, string $directory, float $deadline): array
    {
        $image = $directory . '/plan-ocr-' . $number;
        self::runTool(['pdftoppm', '-f', (string) $number, '-l', (string) $number, '-scale-to', '2200', '-gray', '-png', '-singlefile',
            $path, $image], $directory . '/plan-ocr.log', max(1, min(10, (int) floor($deadline - microtime(true)))));
        $size = @getimagesize($image . '.png');
        self::runTool(['tesseract', $image . '.png', $image, '-l', self::ocrLanguages(), 'tsv'], $directory . '/plan-ocr.log',
            max(1, min(25, (int) floor($deadline - microtime(true)))));
        @unlink($image . '.png');
        if ($size === false || !is_file($image . '.tsv')) {
            return [];
        }
        $scale = $page['width'] / max(1, $size[0]);
        $known = [];
        foreach ($page['lines'] as $line) {
            foreach ($line['words'] as $word) {
                $known[] = $word;
            }
        }
        $grouped = [];
        foreach (preg_split('/\R/u', (string) file_get_contents($image . '.tsv')) ?: [] as $row) {
            $field = explode("\t", $row);
            if (count($field) < 12 || $field[0] !== '5' || trim($field[11]) === '' || (float) $field[10] < 40) {
                continue;
            }
            [$left, $top, $width, $height] = array_map('intval', array_slice($field, 6, 4));
            $word = ['text' => trim($field[11]), 'x0' => $left * $scale, 'y0' => $top * $scale,
                'x1' => ($left + $width) * $scale, 'y1' => ($top + $height) * $scale];
            $cx = ($word['x0'] + $word['x1']) / 2;
            $cy = ($word['y0'] + $word['y1']) / 2;
            foreach ($known as $other) {
                if ($cx >= $other['x0'] - 1 && $cx <= $other['x1'] + 1 && $cy >= $other['y0'] - 1 && $cy <= $other['y1'] + 1) {
                    continue 2;
                }
            }
            $grouped[$field[2] . '.' . $field[3] . '.' . $field[4]][] = $word;
        }
        $lines = [];
        foreach ($grouped as $words) {
            $lines[] = self::lineFromWords($words) + ['ocr' => true];
        }
        return $lines;
    }

    /**
     * Rule B7: a short label on a line of its own that ends in a colon ("Vorrangiges Recht:", a term of an info box)
     * leads into the paragraph below it and is joined to it, so that term and explanation stay one block. A label before
     * a list, a table, a picture or a short title line stays as it is.
     */
    private static function joinLeadLabels(array $blocks): array
    {
        $blocks = array_values($blocks);
        $result = [];
        for ($i = 0; $i < count($blocks); $i++) {
            $block = $blocks[$i];
            $next = $blocks[$i + 1] ?? null;
            $label = trim((string) ($block['text'] ?? ''));
            $plain = static fn(?array $item): bool => $item !== null && !isset($item['rows']) && empty($item['imageIds'])
                && (int) ($item['heading'] ?? 0) === 0 && empty($item['solution']) && trim((string) ($item['text'] ?? '')) !== '';
            if ($plain($block) && $plain($next) && ($block['page'] ?? null) === ($next['page'] ?? null)
                && preg_match('/^\p{Lu}[^:\n]{1,60}:$/u', $label) && preg_match_all('/\S+/u', $label) <= 5
                && preg_match('/^\h*\p{Lu}/u', (string) $next['text']) && preg_match_all('/\S+/u', (string) $next['text']) >= 6 && !preg_match('/^\h*(?:[•\-–]|\d{1,2}[.)]|[a-z]\))\h/u', (string) $next['text'])) {
                $next['text'] = $label . ' ' . ltrim((string) $next['text']);
                $blocks[$i + 1] = $next;
                continue;
            }
            $result[] = $block;
        }
        return $result;
    }

    private static function marginNotes(array $page): array
    {
        $width = $page['width'];
        $lines = array_values($page['lines']);
        // Running text: a wide line without the large inner gap that separates table columns.
        $wide = static function (array $line) use ($width): bool {
            if ($line['x0'] >= 0.35 * $width || $line['x1'] - $line['x0'] < 0.45 * $width) {
                return false;
            }
            for ($i = 1; $i < count($line['words']); $i++) {
                if ($line['words'][$i]['x0'] - $line['words'][$i - 1]['x1'] > 15) {
                    return false;
                }
            }
            return true;
        };
        $text = array_values(array_filter($lines, $wide));
        if (count($text) < 6) {
            return [$page['lines'], []];
        }
        // The right edge of the running text: notes start at it or beyond, not inside the text column. A note may
        // reach a little into the column (up to 15 pt), as justified lines elsewhere on the page run further right.
        $edge = max(array_column($text, 'x1'));
        $short = static fn(array $line): bool => $line['x0'] >= max(0.62 * $width, $edge - 15) && count($line['words']) <= 4
            && mb_strlen(self::plainLine($line)) <= 30 && !preg_match('/^[\d\s\/.–-]+$/u', self::plainLine($line))
            && $line['y0'] > 0.11 * $page['height'] && $line['y1'] < 0.93 * $page['height'];
        $height = static fn(array $line): float => max(1.0, $line['y1'] - $line['y0']);
        $candidates = [];
        foreach ($lines as $index => $line) {
            if (!$short($line)) {
                continue;
            }
            // Beside running text: a wide line of the text column at the same height ends clearly left of the note,
            // and no line of the text column at that height reaches into it.
            $beside = false;
            foreach ($lines as $other) {
                if ($other === $line || !$wide($other)
                    || $other['y0'] >= $line['y1'] + $height($line) || $other['y1'] <= $line['y0'] - $height($line)) {
                    continue;
                }
                if ($other['x1'] >= $line['x0'] - 12) {
                    $beside = false;
                    break;
                }
                $beside = true;
            }
            if ($beside) {
                $candidates[$index] = $line;
            }
        }
        if (!$candidates) {
            return [$page['lines'], []];
        }
        // A short line directly below a note, in the same column, continues it ("§ 323" + "BGB").
        $left = min(array_column($candidates, 'x0'));
        foreach ($lines as $index => $line) {
            if (!isset($candidates[$index]) && $short($line) && abs($line['x0'] - $left) < 40) {
                foreach ($candidates as $note) {
                    if ($line['y0'] >= $note['y1'] - 1 && $line['y0'] - $note['y1'] < 1.2 * $height($note)) {
                        $candidates[$index] = $line;
                        break;
                    }
                }
            }
        }
        uasort($candidates, static fn(array $a, array $b): int => $a['y0'] <=> $b['y0']);
        $notes = [];
        foreach ($candidates as $line) {
            $last = $notes ? count($notes) - 1 : null;
            if ($last !== null && $line['y0'] - $notes[$last]['y1'] < 1.2 * $height($line)) {
                $notes[$last]['text'] .= ' ' . self::plainLine($line);
                $notes[$last]['y1'] = max($notes[$last]['y1'], $line['y1']);
                continue;
            }
            $notes[] = ['text' => self::plainLine($line), 'y0' => $line['y0'], 'y1' => $line['y1']];
        }
        $kept = [];
        foreach ($lines as $index => $line) {
            if (!isset($candidates[$index])) {
                $kept[] = $line;
            }
        }
        return [$kept, $notes];
    }

    /** A margin note follows the paragraph it stands beside, as a reference in brackets. */
    private static function attachNotes(array $paragraphs, array $notes): array
    {
        foreach ($notes as $note) {
            $target = null;
            $above = null;
            foreach ($paragraphs as $index => $paragraph) {
                if (isset($paragraph['rows'])) {
                    continue;
                }
                if ($paragraph['y0'] <= $note['y1'] + 2 && $paragraph['y1'] >= $note['y0'] - 2) {
                    $target = $index;
                    break;
                }
                if ($paragraph['y1'] <= $note['y0'] && ($above === null || $paragraph['y1'] > $paragraphs[$above]['y1'])) {
                    $above = $index;
                }
            }
            $target ??= $above;
            if ($target !== null) {
                $paragraphs[$target]['text'] = rtrim($paragraphs[$target]['text']) . ' (' . trim($note['text']) . ')';
            }
        }
        return $paragraphs;
    }

    private static function plainLine(array $line): string
    {
        return implode(' ', array_column($line['words'], 'text'));
    }

    private static function weightedMedian(array $values): float
    {
        usort($values, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $total = array_sum(array_column($values, 1));
        $sum = 0;
        foreach ($values as [$value, $weight]) {
            $sum += $weight;
            if ($sum * 2 >= $total) {
                return (float) $value;
            }
        }
        return 0.0;
    }

    private static function documentWords(array $pages): array
    {
        $words = [];
        foreach ($pages as $page) {
            foreach ($page['lines'] as $line) {
                foreach ($line['words'] as $word) {
                    $clean = mb_strtolower(trim($word['text'], " \t.,;:!?()[]„“\"'»«"));
                    if ($clean !== '') {
                        $words[$clean] = true;
                    }
                }
            }
        }
        return $words;
    }

    /**
     * OCR of small text images sometimes drops diacritics (umlauts, accents), in any language. A spelling found in the
     * document's text layer wins.
     */
    private static function restoreDiacritics(string $text, array $documentWords): string
    {
        $plain = static fn(string $word): string => class_exists(Normalizer::class)
            ? (string) preg_replace('/\p{Mn}+/u', '', (string) Normalizer::normalize($word, Normalizer::FORM_D))
            : strtr($word, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U']);
        $spellings = [];
        foreach (array_keys($documentWords) as $word) {
            foreach (preg_split('/[^\p{L}]+/u', (string) $word, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $segment) {
                if (mb_strlen($segment) >= 5 && $plain($segment) !== $segment) {
                    $spellings[$plain($segment)] = $segment;
                }
            }
        }
        return preg_replace_callback('/\p{L}{5,}/u', static function (array $match) use ($spellings): string {
            $known = $spellings[mb_strtolower($match[0])] ?? null;
            if ($known === null) {
                return $match[0];
            }
            return preg_match('/^\p{Lu}/u', $match[0]) ? mb_strtoupper(mb_substr($known, 0, 1)) . mb_substr($known, 1) : $known;
        }, $text) ?? $text;
    }

    /**
     * Joins the word boxes of one line. Word-generated PDFs sometimes draw the diaeresis as a separate
     * glyph without text mapping, which leaves touching fragments such as "fu" and "r". With $bold, words the PDF
     * sets in bold are marked [str]…[/str]; only the page plan uses it, whose pieces go to the page unchanged.
     */
    private static function lineText(array $words, bool $bold = false): string
    {
        $text = '';
        $previous = null;
        foreach ($words as $word) {
            // A word the PDF sets in bold keeps it as [str]…[/str] (see markBoldWords).
            $part = $bold && !empty($word['bold']) ? self::boldWord($word['text']) : $word['text'];
            if ($previous !== null) {
                $gap = $word['x0'] - $previous['x1'];
                $height = $previous['y1'] - $previous['y0'];
                $smaller = $word['y1'] - $word['y0'] < 0.8 * $height;
                $shifted = $word['y1'] < $previous['y1'] - 0.15 * $height || $word['y0'] > $previous['y0'] + 0.15 * $height;
                if (($gap < 1.2 || ($shifted && $gap < 3.5)) && $smaller
                    && preg_match('/^(\[?[\p{L}\p{N}]{1,4}\]?)([+\-−=]?)$/u', $part, $script)) {
                    // Sub- and superscripts follow their base without a space and keep their position as ^{…} or _{…}.
                    // An operator that the PDF set in the same small word stays on the base line.
                    if ($word['y1'] < $previous['y1'] - 0.15 * $height && preg_match('/[\p{L}\p{N})]$/u', $text)) {
                        $text .= '^{' . $script[1] . '}' . $script[2];
                    } elseif ($word['y0'] > $previous['y0'] + 0.15 * $height && preg_match('/[\p{L}\p{N})]$/u', $text)) {
                        $text .= '_{' . $script[1] . '}' . $script[2];
                    } else {
                        $text .= $part;
                    }
                    $previous = $word + ['y0' => $previous['y0'], 'y1' => $previous['y1']];
                    continue;
                }
                if ($gap < 0.3 && abs($word['y0'] - $previous['y0']) < 1.5 && preg_match('/^\p{L}/u', $part)) {
                    if (preg_match('/[aouAOU]$/u', $text) && preg_match('/^\p{Ll}/u', $part)) {
                        $text = mb_substr($text, 0, -1)
                            . strtr(mb_substr($text, -1), ['a' => 'ä', 'o' => 'ö', 'u' => 'ü', 'A' => 'Ä', 'O' => 'Ö', 'U' => 'Ü']);
                    }
                    $text .= $part;
                    $previous = $word;
                    continue;
                }
                $text .= ' ';
            }
            $text .= $part;
            $previous = $word;
        }
        // Bold words in a row form one bold run.
        return (string) preg_replace('~\[/str\](\h?)\[str\]~u', '$1', $text);
    }

    /**
     * Groups lines in Poppler's reading order into paragraphs.
     */
    private static function paragraphs(array $lines, array $documentWords): array
    {
        // A bullet drawn as its own text object belongs to the line beside it.
        $bullets = [];
        foreach ($lines as $index => $line) {
            if (preg_match('/^[•▪◦●■]$/u', self::plainLine($line))) {
                $bullets[$index] = $line;
            }
        }
        foreach ($bullets as $index => $bullet) {
            foreach ($lines as $target => $line) {
                if (!isset($bullets[$target]) && abs($line['y0'] - $bullet['y0']) < 3
                    && $line['x0'] > $bullet['x1'] && $line['x0'] - $bullet['x1'] < 30) {
                    $lines[$target]['words'][0]['text'] = '• ' . $lines[$target]['words'][0]['text'];
                    unset($lines[$index]);
                    break;
                }
            }
        }
        // Fragments on the same baseline (task number, justified words) belong to one line.
        $merged = [];
        foreach ($lines as $line) {
            $last = $merged ? $merged[count($merged) - 1] : null;
            if ($last !== null && abs($line['y0'] - $last['y0']) < 2.5 && abs($line['y1'] - $last['y1']) < 2.5
                && $line['x0'] >= $last['x1'] - 1 && $line['x0'] - $last['x1'] < 45) {
                $merged[count($merged) - 1] = self::lineFromWords([...$last['words'], ...$line['words']]);
                continue;
            }
            $merged[] = $line;
        }
        $columnRight = static function (array $line) use ($merged): float {
            $right = $line['x1'];
            foreach ($merged as $other) {
                if (abs($other['x0'] - $line['x0']) < 25 && $other['x1'] > $right) {
                    $right = $other['x1'];
                }
            }
            return $right;
        };
        $gaps = [];
        foreach ($merged as $index => $line) {
            $next = $merged[$index + 1] ?? null;
            $size = $line['y1'] - $line['y0'];
            if ($next !== null && $next['y0'] - $line['y1'] >= -1 && $next['y0'] - $line['y1'] < 3 * $size
                && $next['x0'] < $line['x1'] && $next['x1'] > $line['x0']) {
                $gaps[] = [round($next['y0'] - $line['y1'], 1), 1];
            }
        }
        // Line spacing differs between pages, so a paragraph gap is measured against the usual gap.
        $usualGap = $gaps ? self::weightedMedian($gaps) : 3.0;
        $paragraphs = [];
        $current = null;
        foreach (self::splitTables(self::gridTables($merged, $documentWords), $documentWords) as $line) {
            if (isset($line['rows'])) {
                if ($current !== null) {
                    $paragraphs[] = $current;
                    $current = null;
                }
                $paragraphs[] = $line;
                continue;
            }
            $text = trim(self::lineText($line['words']));
            if ($text === '' || (mb_strlen($text) < 3 && preg_match('/^[\p{P}\h]+$/u', $text) && !preg_match('/^[_…]+$/u', $text))) {
                continue;
            }
            $size = $line['y1'] - $line['y0'];
            $marker = preg_match(self::LIST_MARKER, $text) === 1;
            $start = $current === null;
            if (!$start) {
                $previous = $current['last'];
                $prevSize = $previous['y1'] - $previous['y0'];
                $gap = $line['y0'] - $previous['y1'];
                $hanging = $current['marker'] && abs($line['x0'] - $current['textX']) < 4;
                $right = $columnRight($previous);
                $shortEnd = preg_match('/[.!?:…"“”»]$/u', $current['lastText'])
                    && $right - $previous['x1'] > max(18, 0.15 * ($right - $current['x0']));
                // Compare with the spacing already used in this paragraph; double-spaced cloze texts stay together.
                $allowedGap = ($current['gap'] ?? $usualGap) + 0.6 * max($size, $prevSize);
                if (!isset($current['gap']) && !preg_match('/[.!?:…]$/u', $current['lastText'])) {
                    $allowedGap = max($allowedGap, 1.6 * max($size, $prevSize));
                }
                // A source reference (a paragraph with a web address) stays together even if its lines end with a full stop.
                $citation = preg_match('~https?://|www\.~u', $current['text'] . ' ' . self::plainLine($line)) === 1;
                $start = $marker || !empty($line['runningTitle']) || !empty($previous['runningTitle'])
                    || abs($size - $prevSize) > 0.1 * max($size, $prevSize)
                    || $gap > $allowedGap
                    || $line['y0'] < $previous['y0'] - 2
                    || $line['x0'] > $previous['x1'] || $line['x1'] < $previous['x0']
                    || (abs($line['x0'] - $current['x0']) > 12 && !$hanging)
                    || ($shortEnd && !$hanging && !$citation);
            }
            if ($start) {
                if ($current !== null) {
                    $paragraphs[] = $current;
                }
                $current = [
                    'text' => $text, 'size' => $size, 'lines' => 1, 'x0' => $line['x0'], 'x1' => $line['x1'],
                    'y0' => $line['y0'], 'y1' => $line['y1'], 'last' => $line, 'lastText' => $text, 'marker' => $marker,
                    'textX' => $marker && count($line['words']) > 1 ? $line['words'][1]['x0'] : $line['x0'],
                    'runningTitle' => !empty($line['runningTitle']),
                ];
                continue;
            }
            $current['text'] = $shortEnd
                ? $current['text'] . "\n" . $text
                : self::joinLines($current['text'], $text, $documentWords);
            $current['gap'] ??= max(0.0, $line['y0'] - $current['last']['y1']);
            $current['lines']++;
            $current['x0'] = min($current['x0'], $line['x0']);
            $current['x1'] = max($current['x1'], $line['x1']);
            $current['y1'] = max($current['y1'], $line['y1']);
            $current['last'] = $line;
            $current['lastText'] = $text;
        }
        if ($current !== null) {
            $paragraphs[] = $current;
        }
        return $paragraphs;
    }

    /**
     * Finds tables by position, whatever order Poppler reports their cells in: a row of two or more short,
     * clearly separated segments sets the columns, and the rows below it that fit these columns belong to the table.
     * Right-aligned numbers and empty cells are fine; a line that runs across columns or starts left of the table ends it.
     */
    private static function gridTables(array $lines, array $documentWords): array
    {
        $plain = [];
        foreach ($lines as $index => $line) {
            $plain[$index] = trim(self::lineText($line['words']));
        }
        $center = static fn(array $line): float => ($line['y0'] + $line['y1']) / 2;
        $order = array_keys($lines);
        usort($order, static fn(int $a, int $b): int => $center($lines[$a]) <=> $center($lines[$b]) ?: $lines[$a]['x0'] <=> $lines[$b]['x0']);
        $bands = [];
        foreach ($order as $index) {
            $line = $lines[$index];
            $last = $bands ? count($bands) - 1 : null;
            if ($last !== null && abs($center($line) - $bands[$last]['center']) < 0.45 * min($line['y1'] - $line['y0'], $bands[$last]['height'])) {
                $bands[$last]['members'][] = $index;
                $bands[$last]['y1'] = max($bands[$last]['y1'], $line['y1']);
                continue;
            }
            $bands[] = ['center' => $center($line), 'height' => $line['y1'] - $line['y0'], 'members' => [$index],
                'y0' => $line['y0'], 'y1' => $line['y1']];
        }
        foreach ($bands as &$band) {
            usort($band['members'], static fn(int $a, int $b): int => $lines[$a]['x0'] <=> $lines[$b]['x0']);
        }
        unset($band);
        $tables = [];
        $used = [];
        for ($b = 0; $b < count($bands); $b++) {
            $header = $bands[$b]['members'];
            if (count($header) < 2 || count($header) > 8 || array_intersect($header, array_keys($used))) {
                continue;
            }
            $separated = true;
            for ($k = 1; $k < count($header); $k++) {
                if ($lines[$header[$k]]['x0'] - $lines[$header[$k - 1]]['x1'] < 20) {
                    $separated = false;
                }
            }
            if (!$separated || max(array_map(static fn(int $i): int => mb_strlen($plain[$i]), $header)) > 30) {
                continue;
            }
            $centers = array_map(static fn(int $i): float => ($lines[$i]['x0'] + $lines[$i]['x1']) / 2, $header);
            $bounds = [];
            for ($k = 1; $k < count($centers); $k++) {
                $bounds[] = ($centers[$k - 1] + $centers[$k]) / 2;
            }
            $left = min(array_map(static fn(int $i): float => $lines[$i]['x0'], $header));
            $columnOf = static function (array $line) use ($bounds): ?int {
                $column = 0;
                foreach ($bounds as $k => $bound) {
                    if ($line['x0'] < $bound - 4 && $line['x1'] > $bound + 4) {
                        return null;
                    }
                    if (($line['x0'] + $line['x1']) / 2 > $bound) {
                        $column = $k + 1;
                    }
                }
                return $column;
            };
            $rows = [array_fill(0, count($header), '')];
            foreach ($header as $k => $index) {
                $rows[0][$k] = $plain[$index];
            }
            $members = $header;
            $bottom = $bands[$b]['y1'];
            $height = $bands[$b]['height'];
            $gaps = [];
            $next = $b + 1;
            for (; $next < count($bands); $next++) {
                $band = $bands[$next];
                $gap = $band['y0'] - $bottom;
                // A clearly larger distance than between the rows so far ends the table, e.g. before a heading.
                $usual = $gaps ? self::weightedMedian(array_map(static fn(float $value): array => [$value, 1], $gaps)) : null;
                if ($gap > 2.2 * $height || ($usual !== null && count($gaps) >= 2 && $gap > max(2 * $usual, $usual + 0.6 * $height))) {
                    break;
                }
                $row = array_fill(0, count($header), '');
                foreach ($band['members'] as $index) {
                    $column = $columnOf($lines[$index]);
                    if ($column === null || $lines[$index]['x0'] < $left - 15 || isset($used[$index])) {
                        break 2;
                    }
                    $row[$column] = trim($row[$column] . ' ' . $plain[$index]);
                }
                // Lines of a multi-line cell overlap the row beside them, or continue it with an empty first cell.
                $last = count($rows) - 1;
                if ($last > 0 && ($gap < -1 || ($row[0] === '' && $gap < 0.4 * $height))) {
                    foreach ($row as $k => $text) {
                        if ($text !== '') {
                            $rows[$last][$k] = $rows[$last][$k] === '' ? $text : self::joinLines($rows[$last][$k], $text, $documentWords);
                        }
                    }
                } else {
                    $rows[] = $row;
                    $gaps[] = max(0.0, $gap);
                }
                $members = [...$members, ...$band['members']];
                $bottom = max($bottom, $band['y1']);
            }
            $cells = array_filter(array_merge(...$rows), 'strlen');
            if (count($rows) < 2 || !$cells || array_sum(array_map('mb_strlen', $cells)) / count($cells) > 30) {
                continue;
            }
            foreach ($members as $index) {
                $used[$index] = true;
            }
            $tables[min($members)] = [
                'rows' => $rows,
                'x0' => min(array_map(static fn(int $i): float => $lines[$i]['x0'], $members)),
                'x1' => max(array_map(static fn(int $i): float => $lines[$i]['x1'], $members)),
                'y0' => min(array_map(static fn(int $i): float => $lines[$i]['y0'], $members)),
                'y1' => max(array_map(static fn(int $i): float => $lines[$i]['y1'], $members)),
            ];
            $b = $next - 1;
        }
        if (!$tables) {
            return $lines;
        }
        $result = [];
        foreach ($lines as $index => $line) {
            if (isset($tables[$index])) {
                $result[] = $tables[$index];
            }
            if (!isset($used[$index])) {
                $result[] = $line;
            }
        }
        return $result;
    }

    /**
     * Finds tables whose cells Poppler reports side by side: consecutive lines that start in two or more
     * fixed columns and overlap vertically. Text columns of an article are reported one after another and stay text.
     */
    private static function splitTables(array $lines, array $documentWords): array
    {
        $result = [];
        $count = count($lines);
        $overlap = static fn(array $a, array $b): bool => min($a['y1'], $b['y1']) - max($a['y0'], $b['y0']) > -4;
        for ($i = 0; $i < $count; $i++) {
            $first = $lines[$i];
            $second = $lines[$i + 1] ?? null;
            if (isset($first['rows']) || $second === null || isset($second['rows'])
                || $second['x0'] < $first['x1'] + 40 || !$overlap($first, $second)) {
                $result[] = $first;
                continue;
            }
            $columns = [$first['x0'], $second['x0']];
            $members = [$first, $second];
            $j = $i + 2;
            for (; $j < $count; $j++) {
                $line = $lines[$j];
                if (isset($line['rows'])) {
                    break;
                }
                $column = null;
                foreach ($columns as $index => $start) {
                    if (abs($line['x0'] - $start) <= 3) {
                        $column = $index;
                    }
                }
                if ($column === null && $line['x0'] > end($columns) + 40
                    && array_filter($members, static fn(array $member): bool => $overlap($member, $line))) {
                    $columns[] = $line['x0'];
                    $column = count($columns) - 1;
                }
                $nextStart = $columns[$column + 1] ?? INF;
                $lastBottom = max(array_column($members, 'y1'));
                if ($column === null || $line['x1'] > $nextStart - 4 || $line['y0'] > $lastBottom + 3 * ($line['y1'] - $line['y0'])
                    || $line['y0'] < min(array_column($members, 'y0')) - 4) {
                    break;
                }
                $members[] = $line;
            }
            // Rows are anchored on the first column; other cells join the nearest anchor.
            $anchors = array_values(array_filter($members, static fn(array $line): bool => abs($line['x0'] - $columns[0]) <= 3));
            $rows = [];
            foreach ($anchors as $anchor) {
                $rows[] = ['center' => ($anchor['y0'] + $anchor['y1']) / 2, 'cells' => array_fill(0, count($columns), '')];
            }
            foreach ($members as $line) {
                $column = 0;
                foreach ($columns as $index => $start) {
                    if (abs($line['x0'] - $start) <= 3) {
                        $column = $index;
                    }
                }
                $center = ($line['y0'] + $line['y1']) / 2;
                $nearest = 0;
                foreach ($rows as $index => $row) {
                    if (abs($row['center'] - $center) < abs($rows[$nearest]['center'] - $center)) {
                        $nearest = $index;
                    }
                }
                $cell = &$rows[$nearest]['cells'][$column];
                $text = trim(self::lineText($line['words']));
                $cell = $cell === '' ? $text : self::joinLines($cell, $text, $documentWords);
                unset($cell);
            }
            $filled = array_filter($rows, static fn(array $row): bool => count(array_filter($row['cells'], 'strlen')) >= 2);
            if (count($filled) < 2 || count($columns) > 12) {
                $result[] = $first;
                continue;
            }
            $result[] = [
                'rows' => array_column($rows, 'cells'), 'x0' => min(array_column($members, 'x0')),
                'x1' => max(array_column($members, 'x1')), 'y0' => min(array_column($members, 'y0')),
                'y1' => max(array_column($members, 'y1')),
            ];
            $i = $j - 1;
        }
        return $result;
    }

    private static function joinLines(string $before, string $after, array $documentWords): string
    {
        // A URL wrapped after a path separator continues without a space.
        if (preg_match('~(?:https?://|www\.)\S*[/._-]$~u', $before) && preg_match('~^[\w.\~%-]+(?:/|\.\w|\h|$)~u', $after)) {
            return $before . $after;
        }
        if (preg_match('/(\p{L}+)-$/u', $before, $left) && preg_match('/^(\p{Ll}[\p{L}-]*)/u', $after, $right)) {
            $stem = rtrim($right[1], '-');
            // Keep a hyphen that the document also uses elsewhere, as in "email-based".
            foreach (array_keys($documentWords) as $word) {
                if (str_starts_with((string) $word, mb_strtolower($left[1] . '-' . $stem)) && mb_strlen($stem) >= 4) {
                    return $before . $after;
                }
            }
            // A next line that starts with a word the document uses on its own, while the joined word does not occur
            // ("Ein-" + "und Ausgang"), goes on after a suspended hyphen.
            $joinedWord = mb_strtolower($left[1] . $right[1]);
            if (isset($documentWords[mb_strtolower($right[1])]) && !array_filter(array_keys($documentWords),
                static fn($word): bool => str_starts_with((string) $word, $joinedWord))) {
                return $before . ' ' . $after;
            }
            return mb_substr($before, 0, -1) . $after;
        }
        return $before . ' ' . $after;
    }

    private static function recognizeRegion(string $path, int $page, array $box, string $directory, float $bodySize): ?string
    {
        $best = null;
        // Without padding a surrounding frame is cut off; with padding glyphs at the edge stay complete.
        foreach ([0.0, 1.5] as $padding) {
            $result = self::recognizeCrop($path, $page, $box, $directory, $bodySize, $padding);
            if ($result !== null && ($best === null || $result[1] > $best[1])) {
                $best = $result;
            }
            if ($best !== null && $best[1] >= 85) {
                break;
            }
        }
        return $best !== null && $best[1] >= 70 ? $best[0] : null;
    }

    private static function recognizeCrop(string $path, int $page, array $box, string $directory, float $bodySize, float $padding): ?array
    {
        $scale = 300 / 72;
        $image = $directory . '/region';
        try {
            self::runTool(['pdftoppm', '-r', '300', '-f', (string) $page, '-l', (string) $page,
                '-x', (string) (int) floor(max(0, $box['x0'] - $padding) * $scale),
                '-y', (string) (int) floor(max(0, $box['y0'] - $padding) * $scale),
                '-W', (string) (int) ceil(($box['x1'] - $box['x0'] + 2 * $padding) * $scale),
                '-H', (string) (int) ceil(($box['y1'] - $box['y0'] + 2 * $padding) * $scale),
                '-gray', '-png', '-singlefile', $path, $image], $directory . '/region.log', 5);
            $multiline = $box['y1'] - $box['y0'] > 2.4 * $bodySize;
            self::runTool(['tesseract', $image . '.png', 'stdout', '-l', self::ocrLanguages(), '--psm', $multiline ? '6' : '7', 'tsv'],
                $directory . '/region.tsv', 5);
        } catch (RuntimeException) {
            return null;
        } finally {
            if (is_file($image . '.png')) {
                unlink($image . '.png');
            }
        }
        $words = [];
        $confidence = [];
        $lineKey = null;
        foreach (file($directory . '/region.tsv', FILE_IGNORE_NEW_LINES) ?: [] as $row) {
            $columns = explode("\t", $row);
            if (count($columns) < 12 || $columns[0] !== '5' || trim($columns[11]) === '') {
                continue;
            }
            $key = $columns[2] . '.' . $columns[3] . '.' . $columns[4];
            if ($lineKey !== null && $key !== $lineKey) {
                $words[] = "\n";
            }
            $lineKey = $key;
            $words[] = trim($columns[11]);
            $confidence[] = (float) $columns[10];
        }
        $text = trim(preg_replace(['/ ?\n ?/u', '/\h+/u'], ["\n", ' '], implode(' ', $words)) ?? '');
        // A frame around a single word is often read as a leading I or a vertical bar.
        $text = trim(preg_replace('/^[|I](?=\p{Lu}\p{Ll})|^\||\|$/u', '', $text) ?? $text);
        $text = str_replace('—', '–', $text);
        if (!$confidence || preg_match_all('/\p{L}/u', $text) < 2 || mb_strlen($text) > 300) {
            return null;
        }
        return [$text, array_sum($confidence) / count($confidence)];
    }

    /**
     * Places images, text in images and rotated labels after the paragraph above them.
     */
    private static function placeElements(array $paragraphs, array $elements, float $bodySize): array
    {
        $texts = array_values(array_filter($elements, static fn(array $element): bool => $element['kind'] !== 'image'));
        usort($texts, static fn(array $a, array $b): int => [$a['y0'], $a['x0']] <=> [$b['y0'], $b['x0']]);
        $clusters = [];
        foreach ($texts as $element) {
            $target = null;
            foreach ($clusters as $index => $cluster) {
                foreach ($cluster as $member) {
                    if ($element['y0'] <= $member['y1'] + 3 && $element['y1'] >= $member['y0'] - 3) {
                        $target = $index;
                        break 2;
                    }
                }
            }
            if ($target === null) {
                $clusters[] = [$element];
            } else {
                $clusters[$target][] = $element;
            }
        }
        $groups = [];
        foreach ($clusters as $cluster) {
            $labels = array_values(array_filter($cluster, static fn(array $element): bool => $element['kind'] === 'label'));
            $entries = array_values(array_filter($cluster, static fn(array $element): bool => $element['kind'] === 'text'));
            usort($entries, static function (array $a, array $b): int {
                return abs($a['y0'] - $b['y0']) < 0.5 * min($a['y1'] - $a['y0'], $b['y1'] - $b['y0'])
                    ? $a['x0'] <=> $b['x0'] : $a['y0'] <=> $b['y0'];
            });
            $text = implode(' · ', array_column($entries, 'text'));
            if ($labels) {
                $text = implode(' ', array_column($labels, 'text')) . ($text !== '' ? ': ' . $text : '');
            }
            $single = count($entries) === 1 && !$labels;
            $groups[] = [
                'kind' => 'text', 'text' => $text, 'imageHeading' => $single && !str_contains($text, "\n"),
                'x0' => min(array_column($cluster, 'x0')), 'x1' => max(array_column($cluster, 'x1')),
                'y0' => min(array_column($cluster, 'y0')), 'y1' => max(array_column($cluster, 'y1')),
            ];
        }
        foreach ($elements as $element) {
            if ($element['kind'] === 'image') {
                $groups[] = $element;
            }
        }
        usort($groups, static fn(array $a, array $b): int => abs($a['y0'] - $b['y0']) < 0.3 * min($a['y1'] - $a['y0'], $b['y1'] - $b['y0'])
            ? $a['x0'] <=> $b['x0'] : $a['y0'] <=> $b['y0']);
        $after = [];
        foreach ($groups as $group) {
            $position = -1;
            $fallback = -1;
            foreach ($paragraphs as $index => $paragraph) {
                if ($paragraph['y1'] <= $group['y0'] + 2) {
                    $fallback = $index;
                    if ($paragraph['x0'] < $group['x1'] && $paragraph['x1'] > $group['x0']) {
                        $position = $index;
                    }
                }
            }
            $after[$position >= 0 ? $position : $fallback][] = $group;
        }
        $items = $after[-1] ?? [];
        foreach ($paragraphs as $index => $paragraph) {
            $items[] = ['kind' => 'paragraph'] + $paragraph;
            array_push($items, ...($after[$index] ?? []));
        }
        return $items;
    }

    private static function finishBlocks(array $items, float $bodySize): array
    {
        $blocks = [];
        $firstHeading = true;
        foreach ($items as $item) {
            if ($item['kind'] === 'block') {
                $blocks[] = $item['block'];
                $firstHeading = false;
                continue;
            }
            if ($item['kind'] === 'image') {
                $blocks[] = self::imageBlock($item['mediaId']);
                continue;
            }
            if (isset($item['rows'])) {
                $blocks[] = [
                    'text' => implode("\n", array_map(static fn(array $row): string => implode(' | ', $row), $item['rows'])),
                    'heading' => 0, 'callout' => '', 'imageIds' => [], 'rows' => $item['rows'], 'headerRows' => 0,
                ];
                $firstHeading = false;
                continue;
            }
            $text = $item['text'];
            $heading = 0;
            $shortTitle = mb_strlen($text) <= 120 && !str_contains($text, "\n")
                && !preg_match('/[.,;:!?…]$/u', $text) && !preg_match(self::LIST_MARKER, $text)
                && !preg_match('/_{3,}/u', $text) && preg_match('/^(?:\p{Lu}|\d)/u', $text);
            if ($shortTitle && $item['kind'] === 'paragraph' && $item['runningTitle']) {
                $heading = $firstHeading ? 1 : 2;
            } elseif ($shortTitle && $item['kind'] === 'text' && $item['imageHeading']) {
                $heading = $firstHeading ? 1 : 2;
            } elseif ($shortTitle && $item['kind'] === 'paragraph' && $item['lines'] <= 2 && $item['size'] >= 1.18 * $bodySize) {
                $heading = $item['size'] >= 1.4 * $bodySize ? ($firstHeading ? 1 : 2) : 3;
            }
            $previous = $blocks ? $blocks[count($blocks) - 1] : null;
            if ($heading === 0 && $item['kind'] === 'paragraph' && preg_match(self::captionPattern(), $text)
                && ($item['size'] < 0.97 * $bodySize || preg_match('/^' . ilLearningPageAssistantLearningModule::CAPTION_LABEL . '/u', $text))
                && $previous !== null && $previous['imageIds'] && $previous['text'] === '') {
                // A caption printed below its figure is placed directly before it, keeping figure and task adjacent.
                array_splice($blocks, count($blocks) - 1, 0, [['text' => $text, 'heading' => 0, 'callout' => '', 'imageIds' => []]]);
                $firstHeading = false;
                continue;
            }
            $firstHeading = false;
            $block = ['text' => $text, 'heading' => $heading, 'callout' => '', 'imageIds' => []];
            array_push($blocks, ...($heading ? [$block] : self::readingBlocks($block)));
        }
        return $blocks;
    }

    public static function joinWrappedLines(string $text): string
    {
        // A line break inside a sentence is joined, unless the next line starts a list item or a label with a colon
        // (the head lines of a letter or e-mail: "Datum: …", "An: …").
        return preg_replace(
            '/(?<=[\p{L}\p{N},“”»«]|\d:)\h*\R\h*(?!\h|(?:\d+[.)]|[a-z][.)]|[•–-])\h|\p{Lu}\p{L}{0,19}:\h)(?=[\p{L}\p{N}„«])/u',
            ' ',
            $text
        ) ?? $text;
    }

    private static function joinFragmentedClozeText(string $text): string
    {
        // A blank followed by a run of isolated words and a second blank is one cloze sentence.
        return preg_replace_callback(
            '/(_{3,})((?:\h*\R(?:\h*\R)*\h*\p{L}+[\h]*){4,})(\h*\R(?:\h*\R)*\h*(?:\p{L}+\h*)?_{3,})/u',
            static fn(array $match): string => preg_replace('/\s+/u', ' ', $match[0]) ?? $match[0],
            $text
        ) ?? $text;
    }

    public static function readingBlocks(array $block): array
    {
        if ($block['heading'] || isset($block['rows']) || $block['callout'] !== '' || $block['imageIds']) {
            return [$block];
        }
        $paragraphs = preg_split('/\R\h*\R/u', $block['text'], -1, PREG_SPLIT_NO_EMPTY);
        $result = [];
        foreach ($paragraphs as $paragraph) {
            // Sentences end at . ! ?, not after a short abbreviation ("z.B.", "Nr.", "vgl.", "e.g.") in any language.
            $sentences = preg_split('/(?<=[.!?])(?<!\b\p{L}\.)(?<!\b\p{L}{2}\.)(?<!\b\p{L}{3}\.)(?<!\b\p{L}{4}\.)(?<!\b\p{L}\.\p{L}\.)\s+(?=[„“"\p{Lu}])/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY);
            $chunk = '';
            foreach ($sentences as $sentence) {
                if ($chunk !== '' && mb_strlen($chunk . ' ' . $sentence) > 650) {
                    $result[] = array_replace($block, ['text' => $chunk]);
                    $chunk = '';
                }
                $chunk .= ($chunk === '' ? '' : ' ') . $sentence;
            }
            if ($chunk !== '') {
                $result[] = array_replace($block, ['text' => $chunk]);
            }
        }
        return $result ?: [$block];
    }

    public static function readImages(string $path): array
    {
        return self::readImageList($path)['media'];
    }

    /**
     * Extracts the raster images. entries lists every image in content order per page so that it can be
     * matched with the positions from pdftohtml. Thin images that may show set text are OCR candidates.
     */
    private static function readImageList(string $path): array
    {
        $directory = sys_get_temp_dir() . '/ilias-pdf-' . bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Could not create PDF image directory');
        }
        try {
            $listing = $directory . '/images.txt';
            self::runTool(['pdfimages', '-list', $path], $listing, 15);
            $pixels = 0;
            $count = 0;
            $images = [];
            $masks = [];
            foreach (file($listing, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (!preg_match('/^\s*(\d+)\s+(\d+)\s+(\S+)\s+(\d+)\s+(\d+)\s/', $line, $size)) {
                    continue;
                }
                if ($size[3] === 'image') {
                    $images[(int) $size[2]] = (int) $size[1];
                } elseif ($size[3] === 'smask') {
                    $masks[(int) $size[2] - 1] = (int) $size[2];
                }
                $pixels += (int) $size[4] * (int) $size[5];
                if (++$count > 100 || $pixels > 50000000) {
                    throw new RuntimeException('PDF image limit exceeded');
                }
            }
            if ($count === 0) {
                return ['media' => [], 'entries' => []];
            }
            $prefix = $directory . '/image';
            self::runTool(['pdfimages', '-png', $path, $prefix], $directory . '/output.txt', 15);
            $media = [];
            $entries = [];
            $bytes = 0;
            $candidates = [];
            $hashPages = [];
            $extracted = [];
            foreach (glob($prefix . '-*.png') ?: [] as $file) {
                if (preg_match('/-(\d+)\.png$/', $file, $number)) {
                    $extracted[(int) $number[1]] = $file;
                }
            }
            ksort($images);
            foreach ($images as $number => $page) {
                $file = $extracted[$number] ?? null;
                $size = $file === null ? false : @getimagesize($file);
                if (!$size) {
                    $candidates[] = [$page, null, 0, 0, null, false];
                    continue;
                }
                $bytes += filesize($file);
                if ($bytes > 12 * 1024 * 1024) {
                    throw new RuntimeException('PDF media limit exceeded');
                }
                [$width, $height] = $size;
                $masked = isset($masks[$number]);
                $data = $masked
                    ? self::maskedImage($file, $extracted[$masks[$number]] ?? null)
                    : file_get_contents($file);
                if ($data === false) {
                    throw new RuntimeException('PDF image could not be read');
                }
                // Hash the extracted source pixels: Imagick output carries creation timestamps.
                $hash = $data === null ? null : hash('sha256', file_get_contents($file)
                    . ($masked ? (string) @file_get_contents($extracted[$masks[$number]] ?? '') : ''));
                if ($hash !== null) {
                    $hashPages[$hash][$page] = true;
                }
                $candidates[] = [$page, $hash, $width, $height, $data, $masked];
            }
            foreach ($candidates as [$page, $hash, $width, $height, $data, $masked]) {
                $entry = ['page' => $page, 'mediaId' => null, 'textCandidate' => false];
                $repeated = $hash !== null && count($hashPages[$hash]) > 1;
                $blank = $data !== null && strlen($data) < 2000 && $width * $height > 20000;
                // An image repeated on several pages is page decoration (a header banner, a logo strip) unless it is small
                // and square enough to be a symbol: wide repeated images are left out whatever their size.
                if ($data === null || ($repeated && ($width * $height < 50000 || $blank || $width >= $height * 2.5))) {
                    $entries[] = $entry;
                    continue;
                }
                // Tiny pictures (arrows, bullets, icons) are decoration, not content.
                if ($width < 48 && $height < 48) {
                    $entries[] = $entry;
                    continue;
                }
                $thin = ($height < 100 && $width > $height * 4) || ($masked && $height < 35 && $width > $height * 3);
                // Word boxes, labels and headings are often embedded as small pictures of text.
                $entry['textCandidate'] = $thin || ($height < 120 && $width >= $height * 1.8);
                if (!$thin) {
                    $displayWidth = min(720, max(160, $width));
                    $id = 'pdf-image-' . (count($media) + 1);
                    $media[$id] = [
                        'mime' => 'image/png', 'width' => $width, 'height' => $height,
                        'data' => base64_encode($data), 'alt' => '', 'align' => 'Left', 'sourcePage' => $page,
                        'displayWidth' => $displayWidth, 'displayHeight' => max(1, (int) round($height * $displayWidth / $width)),
                        'hash' => $hash,
                    ];
                    $entry['mediaId'] = $id;
                }
                $entries[] = $entry;
            }
            return ['media' => $media, 'entries' => $entries];
        } finally {
            self::removeDirectory($directory);
        }
    }

    private static function maskedImage(string $file, ?string $maskFile): ?string
    {
        if ($maskFile === null || !class_exists(Imagick::class)) {
            throw new RuntimeException('PDF transparency mask cannot be read');
        }
        $mask = new Imagick($maskFile);
        try {
            if ($mask->getImageChannelRange(Imagick::CHANNEL_RED)['maxima'] === 0.0) {
                return null;
            }
            $image = new Imagick($file);
            try {
                $mask->setImageAlphaChannel(Imagick::ALPHACHANNEL_OFF);
                if ($mask->getImageWidth() !== $image->getImageWidth() || $mask->getImageHeight() !== $image->getImageHeight()) {
                    $mask->resizeImage($image->getImageWidth(), $image->getImageHeight(), Imagick::FILTER_TRIANGLE, 1);
                }
                $image->compositeImage($mask, Imagick::COMPOSITE_COPYOPACITY, 0, 0);
                $image->setImageFormat('png');
                return $image->getImageBlob();
            } finally {
                $image->clear();
            }
        } finally {
            $mask->clear();
        }
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $file) {
            is_dir($file) ? self::removeDirectory($file) : unlink($file);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }

    private static function runTool(array $command, string $output, int $seconds): void
    {
        $process = proc_open(['timeout', '-k', '2s', $seconds . 's', ...$command], [
            0 => ['pipe', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output . '.err', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not run PDF tool');
        }
        fclose($pipes[0]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('PDF tool failed');
        }
    }
}
