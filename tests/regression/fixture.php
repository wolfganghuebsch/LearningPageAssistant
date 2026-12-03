<?php

declare(strict_types=1);

/**
 * Creates a test case (fixture) of the regression check.
 *
 *   php fixture.php file  <path of a .docx or .pdf> <name>   read with the real import of the plugin
 *   php fixture.php trace <id of a history entry>  <name>    rebuilt from a recorded import (history of the administration)
 *
 * A recorded import keeps the numbered text pieces with their position on the page, but not the pictures of the
 * pages; for those a simple picture is drawn from the pieces (text at its position, bold where the original was
 * bold), so that the AI sees the layout as closely as the record allows. The answer of the AI recorded then is kept
 * as reference: what it left out on purpose ("skip") is the print layout (names, date fields, logos).
 *
 * The fixture is written to <ILIAS data>/xlpa_regression/fixtures/<name>.json.
 */

require __DIR__ . '/bootstrap.php';

[$script, $kind, $source, $name] = array_pad($argv, 4, '');
if (!in_array($kind, ['file', 'trace'], true) || $source === '' || !preg_match('/^[a-z0-9_]+$/', $name)) {
    fwrite(STDERR, "usage: php fixture.php file|trace <path|id> <name>\n");
    exit(1);
}

if ($kind === 'file') {
    $title = pathinfo($source, PATHINFO_FILENAME);
    $draft = strtolower(pathinfo($source, PATHINFO_EXTENSION)) === 'pdf'
        ? ilLearningPageAssistantPdf::readText($source, $title)
        : ilLearningPageAssistantLearningModule::readWord($source, $title);
    if (!is_array($draft['plan'] ?? null)) {
        fwrite(STDERR, "no page plan input for this file (scan, or page plan switched off)\n");
        exit(1);
    }
    $fixture = ['name' => $name, 'source' => 'file:' . basename($source), 'title' => $title, 'draft' => $draft, 'reference' => null];
} else {
    global $DIC;
    $row = $DIC->database()->fetchAssoc($DIC->database()->query('SELECT requests, result FROM xlpa_trace WHERE id = ' . (int) $source));
    $request = null;
    foreach (json_decode((string) ($row['requests'] ?? '[]'), true) ?: [] as $entry) {
        if (($entry['phase'] ?? '') === 'page_plan') {
            $request = $entry;
        }
    }
    if ($request === null) {
        fwrite(STDERR, "history entry $source has no page plan request\n");
        exit(1);
    }
    $input = is_string($request['input']) ? json_decode($request['input'], true) : $request['input'];
    $text = (string) ($input[0]['content'][0]['text'] ?? '');
    $answer = json_decode((string) $request['answer'], true);
    // The page label and the label of a picture are language variables (see ilLearningPageAssistantPagePlan::input).
    $pageLabel = '/^' . str_replace('%s', '(\d+)', preg_quote(ilLearningPageAssistantPlugin::text('ai_label_pdf_page'), '/')) . '$/u';
    $imageLabel = ilLearningPageAssistantPlugin::text('ai_label_image');
    $qrLabel = '/^' . str_replace('%s', '(\S+)', preg_quote(ilLearningPageAssistantPlugin::text('ai_label_qr_link'), '/')) . '$/u';
    $width = 1000.0;
    $height = 1414.0;   // A4 upright
    $pages = [];
    $fragments = [];
    $images = [];
    $page = 0;
    foreach (preg_split('/\R/u', $text) as $line) {
        if (preg_match($pageLabel, $line, $match)) {
            $page = (int) $match[1];
            $pages[$page] = ['width' => $width, 'height' => $height, 'image' => ''];
            continue;
        }
        if ($page === 0 || !preg_match('/^(\S+) \[(\d+),(\d+),(\d+),(\d+)\] (~ )?(.*)$/u', $line, $match)) {
            continue;
        }
        $box = [
            'page' => $page,
            'x0' => $match[2] * $width / 100, 'y0' => $match[3] * $height / 100,
            'x1' => ($match[2] + max(1, (int) $match[4])) * $width / 100, 'y1' => ($match[3] + max(1, (int) $match[5])) * $height / 100,
        ];
        if ($match[7] === $imageLabel || preg_match($qrLabel, $match[7], $link)) {
            $images[$match[1]] = $box + ['link' => $link[1] ?? null];
            unset($link);
            continue;
        }
        // Fonts are not recorded: without them the answer detector never takes a block for a filled-in answer.
        $fragments[$match[1]] = $box + ['text' => $match[7], 'fonts' => [], 'ocr' => $match[6] !== ''];
    }
    // A simple picture of each page drawn from the pieces.
    $font = '/usr/share/fonts/opentype/urw-base35/NimbusSans-Regular.otf';
    $bold = '/usr/share/fonts/opentype/urw-base35/NimbusSans-Bold.otf';
    foreach ($pages as $number => $info) {
        $canvas = imagecreatetruecolor((int) $width, (int) $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        $black = imagecolorallocate($canvas, 0, 0, 0);
        $grey = imagecolorallocate($canvas, 170, 170, 170);
        foreach ($fragments as $fragment) {
            if ($fragment['page'] !== $number) {
                continue;
            }
            $size = max(8.0, min(16.0, ($fragment['y1'] - $fragment['y0']) * 0.55));
            $plain = str_replace(['[str]', '[/str]'], '', $fragment['text']);
            imagettftext($canvas, $size, 0, (int) $fragment['x0'], (int) ($fragment['y0'] + $size * 1.3), $black,
                str_contains($fragment['text'], '[str]') ? $bold : $font, $plain);
        }
        foreach ($images as $image) {
            if ($image['page'] === $number) {
                imagerectangle($canvas, (int) $image['x0'], (int) $image['y0'], (int) $image['x1'], (int) $image['y1'], $grey);
            }
        }
        ob_start();
        imagejpeg($canvas, null, 80);
        $pages[$number]['image'] = base64_encode((string) ob_get_clean());
    }
    $skip = [];
    foreach ($answer['regions'] ?? [] as $region) {
        if (($region['type'] ?? '') === 'skip') {
            $skip = array_merge($skip, ...array_filter($region['entries'] ?? [], 'is_array'));
        }
    }
    $title = (string) ($answer['title'] ?? $name);
    $fixture = [
        'name' => $name, 'source' => 'trace:' . $source, 'title' => $title,
        'draft' => [
            'single' => [['title' => $title, 'text' => implode("\n", array_column($fragments, 'text')), 'blocks' => []]],
            'images' => false, 'media' => [], 'serverPdf' => true,
            'plan' => ['pages' => $pages, 'fragments' => $fragments, 'images' => $images],
        ],
        'reference' => ['skip' => array_values(array_unique($skip)), 'answer' => $answer],
    ];
}

$fixture['created'] = date('c');
$file = xlpa_regression_dir('fixtures') . '/' . $name . '.json';
xlpa_regression_json($file, $fixture);
echo $file, ': ', count($fixture['draft']['plan']['fragments']), ' text pieces, ', count($fixture['draft']['plan']['images']), ' pictures, ',
    count($fixture['draft']['plan']['pages']), " page(s)\n";
