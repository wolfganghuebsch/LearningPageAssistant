<?php

declare(strict_types=1);

/**
 * Rule check of the regression runs: compares every page and draft of a run with the worksheet it came from.
 *
 *   php check.php <label> [<label before>]        prints a table; with two labels "before → after" side by side
 *
 * The AI never answers twice in the same words, so the check looks at rules, not at wording:
 *   text      no sentence of the worksheet is lost (its words are still on the page)
 *   numbers   every number and every § reference of the worksheet is still there (not the numbers of tasks)
 *   tasks     every task of the worksheet is still there
 *   situation exactly one heading of the situation; its text stands in the box Information (rule 1 of
 *             page_form_rules_prompt) or in none, a short transition after it in the box Block; the quoted e-mail
 *             or letter in its quotation box
 *   wording   the text of the situation keeps its wording (only styled, not rewritten)
 *   citation  a quoted e-mail or letter stays a quotation (box "Zitat")
 *   mail      the quoted e-mail or letter keeps its layout and its words: Von, Datum, An and Betreff, the salutation
 *             and the closing each begin a line, the text has its paragraphs, and no word is changed
 *   head      the learning field and the learning situation of the head ("LF 5 / LS 4a") are on the page, the
 *             learning group and the teacher are not
 *   transition at most one new linking paragraph per section
 *   duplicates no paragraph stands twice
 *   empty     no empty box
 * A rule that does not apply to a worksheet (no situation, no e-mail, no head) shows "–".
 */

require __DIR__ . '/bootstrap.php';

/*
 * Words of the German test worksheets that the check looks for. They belong to the fixtures, not to the plugin: the
 * plugin itself recognises tasks and situations by the AI, in any language.
 */
const XLPA_SITUATION_HEADINGS = 'Handlungssituation|Ausgangssituation|Situation|Fallsituation';
/** Labels of a form head ("Fach  Thema  Datum"): print layout, not content of the learning page. */
const XLPA_FORM_LABELS = 'Fach|Thema|Datum|Name|Klasse|Lerngruppe|Lehrkraft|Lehrer|Lehrerin|Blatt|Seite';
/** Headings of the task part that end a situation, also when they are longer than a label. */
const XLPA_TASK_HEADINGS = 'Aufgabe|Arbeitsauftr|Aufträge|Information';
const XLPA_TASK_VERBS = 'Beschreib|Erklär|Erläuter|Nenn|Ergänz|Vervollständig|Begründ|Bestimm|Berechn|Vergleich|Stell|Zeichn|Lies|Les|Notier|Analysier|Beurteil|Bewert|Entwickl|Ordne|Markier|Fass|Formulier|Überleg|Untersuch|Prüf|Gib|Schreib|ermittle';

[$script, $label, $before] = array_pad($argv, 3, '');
if (!preg_match('/^[a-z0-9_]+$/', $label) || ($before !== '' && !preg_match('/^[a-z0-9_]+$/', $before))) {
    fwrite(STDERR, "usage: php check.php <label> [<label before>]\n");
    exit(1);
}

const XLPA_RULES = ['text', 'numbers', 'tasks', 'situation', 'wording', 'citation', 'mail', 'head', 'transition', 'duplicates', 'empty'];

/** Lower-case words of at least three letters, without the markup of the import. */
function xlpa_words(string $text): array
{
    $text = mb_strtolower(str_replace(['[str]', '[/str]'], ' ', $text));
    preg_match_all('/[\p{L}\p{N}]{3,}/u', $text, $match);
    return $match[0];
}

/** Share of the words of $sentence that the page has (each word counted as often as it occurs). */
function xlpa_coverage(string $sentence, array $pageWords): float
{
    $words = xlpa_words($sentence);
    if (!$words) {
        return 1.0;
    }
    $found = 0;
    foreach ($words as $word) {
        if (($pageWords[$word] ?? 0) > 0) {
            $found++;
        }
    }
    return $found / count($words);
}

function xlpa_bag(string $text): array
{
    return array_count_values(xlpa_words($text));
}

/** The worksheet as the check needs it: sentences, numbers, tasks, situation, e-mail and head. */
function xlpa_source(array $fixture): array
{
    $plan = $fixture['draft']['plan'];
    $skip = array_flip($fixture['reference']['skip'] ?? []);
    $situationPattern = '/^(?:' . XLPA_SITUATION_HEADINGS . ')\b/iu';
    $lines = [];
    $all = [];
    // Without a recorded reference the head of the first page (top eighth) counts as print layout, and so does the
    // same text when it comes again on later pages (a head printed on every page).
    $headTexts = [];
    foreach ($plan['fragments'] as $fragment) {
        if (!isset($fixture['reference']) && $fragment['page'] === 1 && $fragment['y1'] < ($plan['pages'][1]['height'] ?? 1000) / 8) {
            $headTexts[trim(str_replace(['[str]', '[/str]'], '', (string) $fragment['text']))] = true;
        }
    }
    foreach ($plan['fragments'] as $id => $fragment) {
        $text = trim(str_replace(['[str]', '[/str]'], '', (string) $fragment['text']));
        $all[$id] = $text;
        // Text that OCR read inside a picture (a cartoon, a diagram) stays in the picture.
        if (!isset($skip[$id]) && !isset($headTexts[$text]) && empty($fragment['ocr']) && $text !== '' && !preg_match('/^[\d\s\/|–-]+$/u', $text)) {
            $lines[$id] = $text;
        }
    }
    $body = implode("\n", $lines);
    // Sentences: the text split at the end of a sentence, joined across the line breaks of the print.
    $flat = preg_replace('/-\n(?=\p{Ll})/u', '', $body);
    $sentences = array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?:])\s+|\n(?=\d+\.\s|[a-e]\)\s)/u', str_replace("\n", ' ', $flat) ?: '') ?: []),
        static fn(string $sentence): bool => count(xlpa_words($sentence)) >= 4
            && !preg_match('/^(?:(?:' . XLPA_FORM_LABELS . ')\b\W*){2,}/iu', $sentence)));
    // Numbers that only count tasks or list entries at the start of a line ("1.", "Aufgabe 2:") are no content: tasks
    // carry no numbers on the learning page (rule T5), and lists number themselves.
    preg_match_all('/§+\s*\d+|\b\d+(?:[.,]\d+)*\b/u', (string) preg_replace('/^\h*(?:\p{Lu}\p{Ll}{1,14}\h+)?\d{1,2}[.):]\h+/mu', '', $body), $numbers);
    $numbers = array_values(array_unique(array_map(static fn(string $n): string => (string) preg_replace('/\s+/u', '', $n), $numbers[0])));
    // Tasks: the lines that start with a number ("1. Informieren Sie …") with the lines up to the next one.
    $tasks = [];
    $current = null;
    $situation = [];
    $inSituation = false;
    foreach ($lines as $text) {
        // A task: a numbered line that asks for something ("1. Erklären Sie …", "2. Berechne …"), not a numbered
        // list of information ("1. Geschlossene Frage, auf die …").
        $verbs = XLPA_TASK_VERBS;
        if (preg_match('/^\d{1,2}[.)]\s+(?:\p{Lu}\p{L}+\s+(?:Sie|du|ihr)\b|(?:' . $verbs . '))/iu', $text) || preg_match('/^Aufgabe\s+\d+/iu', $text)) {
            $tasks[] = $text;
            $current = array_key_last($tasks);
            $inSituation = false;
            continue;
        }
        if (preg_match($situationPattern, $text)) {
            $inSituation = true;
            $current = null;
            continue;
        }
        $short = mb_strlen($text) < 40 && !preg_match('/[.,;]$/u', $text);
        // A heading of the task part ends the situation, short or long ("Arbeitsaufträge zur Analyse der …:").
        if ($current === null && ($short || str_ends_with($text, ':')) && preg_match('/^(?:' . XLPA_TASK_HEADINGS . ')/iu', $text)) {
            $inSituation = false;
            continue;
        }
        if ($current !== null && !$short) {
            $tasks[$current] .= ' ' . $text;
        } elseif ($inSituation && !preg_match('/^(Von|An|Betreff|Datum)\s*:/u', $text)) {
            $situation[] = $text;
        }
    }
    // A quoted e-mail or letter: its salutation, and its pieces (the region in a quotation box of the recorded import,
    // else from the line "Von:" to two lines after the closing).
    $citation = preg_match('/\b(Sehr geehrte[rs]? [^,]+|Liebe[rs]? [^,]+),/u', $body, $match) ? $match[1] : null;
    $mail = [];
    foreach ($fixture['reference']['answer']['regions'] ?? [] as $region) {
        if (($region['box'] ?? '') === 'Citation') {
            foreach (array_merge([], ...array_filter($region['entries'] ?? [], 'is_array')) as $id) {
                if (isset($all[$id])) {
                    $mail[] = $all[$id];
                }
            }
        }
    }
    if (!$mail && $citation !== null) {
        $ids = array_keys($lines);
        $start = null;
        $end = null;
        foreach ($ids as $index => $id) {
            if ($start === null && preg_match('/^(Von|From)\s*:/u', $lines[$id])) {
                $start = $index;
            }
            if ($start !== null && preg_match('/Grüße|Grüßen|Gruß/u', $lines[$id])) {
                $end = min(count($ids) - 1, $index + 2);
                break;
            }
        }
        if ($start !== null && $end !== null) {
            foreach (array_slice($ids, $start, $end - $start + 1) as $id) {
                $mail[] = $lines[$id];
            }
        }
    }
    // The head: learning field and learning situation, and the values of learning group and teacher.
    $head = [];
    $joined = implode(' ', $all);
    if (preg_match('/\b(?:LF|Lernfeld)\s*(\d+)/u', $joined, $field)) {
        $head['field'] = $field[1];
    }
    if (preg_match('/\b(?:LS|Lernsituation)\s*\/?\s*(\d+[a-z]?)/u', $joined, $situationNumber)) {
        $head['situation'] = $situationNumber[1];
    }
    $ids = array_keys($all);
    foreach ($ids as $index => $id) {
        if (preg_match('/^(Lerngruppe|Klasse|Lehrkraft|Lehrer|Lehrerin)$/iu', $all[$id]) && isset($ids[$index + 1])) {
            $value = $all[$ids[$index + 1]];
            if (preg_match('/^[A-ZÄÖÜ0-9]{2,8}$/u', $value)) {
                $head['forbidden'][] = $value;
            }
        }
    }
    // A situation whose sentences are not plain text of the worksheet (none found) is not checked for wording.
    $situationText = trim(implode(' ', $situation));
    return ['sentences' => $sentences, 'numbers' => $numbers, 'tasks' => $tasks, 'situation' => $situationText, 'mail' => $mail,
        'hasSituation' => (bool) preg_grep($situationPattern, $lines), 'citation' => $citation, 'head' => $head,
        'bag' => xlpa_bag($body)];
}

/** The rules for one page or draft; each result is [ok|fail|na, detail]. */
function xlpa_rules(array $source, string $xml, bool $optimized): array
{
    $paragraphs = xlpa_regression_paragraphs($xml);
    $text = implode("\n", array_column($paragraphs, 'text'));
    $pageWords = xlpa_bag($text);
    $result = [];

    $lost = [];
    foreach ($source['sentences'] as $sentence) {
        if (xlpa_coverage($sentence, $pageWords) < ($optimized ? 0.6 : 0.85)) {
            $lost[] = mb_strimwidth($sentence, 0, 70, '…');
        }
    }
    $result['text'] = $lost ? ['fail', count($lost) . ' Sätze fehlen: ' . implode(' | ', array_slice($lost, 0, 3))] : ['ok', ''];

    $flat = (string) preg_replace('/\s+/u', '', $text);
    $missing = array_values(array_filter($source['numbers'], static fn(string $number): bool => !str_contains($flat, $number)));
    $result['numbers'] = $missing ? ['fail', 'fehlt: ' . implode(', ', array_slice($missing, 0, 8))] : ['ok', ''];

    $tasksMissing = [];
    foreach ($source['tasks'] as $task) {
        // An optimisation may make a task clearer ("Arbeitsaufträge eindeutig"): not all of its words need to stay.
        if (xlpa_coverage($task, $pageWords) < ($optimized ? 0.5 : 0.7)) {
            $tasksMissing[] = mb_strimwidth($task, 0, 50, '…');
        }
    }
    // The tasks stand alike: all in the task box or all without (not task 1 and 2 in a box and task 3 outside).
    $taskBoxes = [];
    foreach ($source['tasks'] as $task) {
        // The paragraph that holds the beginning of the task (its first words): not material that the task text of
        // the worksheet happens to include, and not a heading. A numbered task ("3. Verfassen …") is found in the
        // paragraph that begins with its number; of several candidates the one with most of its first words counts.
        $start = implode(' ', array_slice(xlpa_words($task), 0, 6));
        $number = preg_match('/^\s*(\d{1,2})[.)]/u', $task, $match) ? $match[1] : null;
        $best = null;
        $bestShare = 0.8;
        foreach ($paragraphs as $p) {
            if (str_starts_with($p['style'], 'Headline')
                || ($number !== null && !preg_match('/^\s*' . $number . '[.)]/u', $p['text']))) {
                continue;
            }
            $share = xlpa_coverage($start, xlpa_bag($p['text']));
            if ($share > $bestShare || ($best === null && $share >= $bestShare)) {
                [$best, $bestShare] = [$p, $share];
            }
        }
        if ($best !== null) {
            $taskBoxes[$best['box'] === '' ? 'ohne Kasten' : $best['box']] = true;
        }
    }
    if (!$tasksMissing && count($taskBoxes) > 1) {
        $tasksMissing[] = 'uneinheitlich: ' . implode(' / ', array_keys($taskBoxes));
    }
    $result['tasks'] = !$source['tasks'] ? ['na', ''] : ($tasksMissing ? ['fail', implode(' | ', $tasksMissing)] : ['ok', count($source['tasks']) . ' Aufgaben']);

    // The situation: its heading, and the paragraphs below it up to the next heading.
    $pattern = '/^(?:' . XLPA_SITUATION_HEADINGS . ')\b/iu';
    $headings = array_keys(array_filter($paragraphs, static fn(array $p): bool
        => preg_match('/^Headline/', $p['style']) === 1 && preg_match($pattern, $p['text']) === 1));
    if (!$source['hasSituation']) {
        $result['situation'] = ['na', ''];
        $result['wording'] = ['na', ''];
    } else {
        $boxed = [];
        $below = [];
        if ($headings) {
            for ($i = $headings[0] + 1; $i < count($paragraphs) && !preg_match('/^Headline/', $paragraphs[$i]['style']); $i++) {
                $below[] = $paragraphs[$i];
                // The situation in the box Information (or none), a short transition after it in the box Block (rule 1).
                if (!in_array($paragraphs[$i]['box'], ['', 'Information', 'Citation', 'Block'], true)) {
                    $boxed[] = $paragraphs[$i]['box'];
                }
            }
        }
        $result['situation'] = count($headings) !== 1 ? ['fail', count($headings) . ' Überschriften „Situation“']
            : ($boxed ? ['fail', 'im Kasten ' . implode(', ', array_unique($boxed))] : ['ok', '']);
        // Wording: the sentences of the situation stand on the page almost word for word.
        $belowWords = xlpa_bag(implode(' ', array_column($below, 'text')));
        $changed = [];
        foreach (preg_split('/(?<=[.!?:])\s+/u', $source['situation']) ?: [] as $sentence) {
            if (count(xlpa_words($sentence)) >= 4 && xlpa_coverage($sentence, $belowWords) < 0.9) {
                $changed[] = mb_strimwidth($sentence, 0, 60, '…');
            }
        }
        $result['wording'] = $source['situation'] === '' ? ['na', ''] : ($changed ? ['fail', 'umformuliert: ' . implode(' | ', array_slice($changed, 0, 2))] : ['ok', '']);
    }

    if ($source['citation'] === null) {
        $result['citation'] = ['na', ''];
    } else {
        $quoted = array_values(array_filter($paragraphs, static fn(array $p): bool => str_contains($p['text'], $source['citation'])));
        $result['citation'] = !$quoted ? ['fail', 'E-Mail fehlt']
            : (($quoted[0]['box'] === 'Citation' || $quoted[0]['style'] === 'Citation') ? ['ok', ''] : ['fail', 'nicht im Zitat-Kasten (' . ($quoted[0]['box'] ?: $quoted[0]['style']) . ')']);
    }

    // The layout of the quoted e-mail or letter: the paragraphs that hold its words, line by line.
    if (!$source['mail']) {
        $result['mail'] = ['na', ''];
    } else {
        $mailText = implode(' ', $source['mail']);
        $mailWords = xlpa_bag($mailText);
        $mailLines = [];
        foreach ($paragraphs as $p) {
            if (mb_strlen($p['text']) >= 8 && xlpa_coverage($p['text'], $mailWords) >= 0.8
                && !preg_match('/^Headline/', $p['style'])) {
                array_push($mailLines, ...$p['lines']);
            }
        }
        $problems = [];
        $starts = ['Von', 'Datum', 'An', 'Betreff'];
        foreach ($starts as $labelWord) {
            if (preg_match('/(^|\s)' . $labelWord . '\s*:/u', $mailText)
                && !preg_grep('/^' . $labelWord . '\s*:/u', $mailLines)) {
                $problems[] = '„' . $labelWord . ':“ nicht in eigener Zeile';
            }
        }
        if ($source['citation'] !== null && !preg_grep('/^' . preg_quote($source['citation'], '/') . '/u', $mailLines)) {
            $problems[] = 'Anrede nicht in eigener Zeile';
        }
        if (preg_match('/(Mit freundlichen Grüßen|Freundliche Grüße|Viele Grüße|Beste Grüße)/u', $mailText, $closing)
            && !preg_grep('/^' . $closing[1] . '/u', $mailLines)) {
            $problems[] = 'Gruß nicht in eigener Zeile';
        }
        $joined = implode(' ', $mailLines);
        if (xlpa_coverage($mailText, xlpa_bag($joined)) < 0.97 || xlpa_coverage($joined, $mailWords) < 0.97) {
            $problems[] = 'Wortlaut geändert';
        }
        $result['mail'] = $problems ? ['fail', implode(', ', $problems)] : ['ok', count($mailLines) . ' Zeilen'];
    }

    $head = $source['head'];
    if (!isset($head['field'])) {
        $result['head'] = ['na', ''];
    } else {
        $problems = [];
        if (!preg_match('/\b(?:LF|Lernfeld)\s*' . $head['field'] . '\b/u', $text)) {
            $problems[] = 'Lernfeld ' . $head['field'] . ' fehlt';
        }
        if (isset($head['situation']) && !preg_match('/\b(?:LS|Lernsituation)\s*' . preg_quote($head['situation'], '/') . '\b/u', $text)) {
            $problems[] = 'Lernsituation ' . $head['situation'] . ' fehlt';
        }
        foreach ($head['forbidden'] ?? [] as $value) {
            if (preg_match('/\b' . preg_quote($value, '/') . '\b/u', $text)) {
                $problems[] = $value . ' steht auf der Seite';
            }
        }
        $result['head'] = $problems ? ['fail', implode(', ', $problems)] : ['ok', ''];
    }

    // New plain paragraphs (not from the worksheet) per section: transitions; more than one per section is too many.
    $sections = [[]];
    foreach ($paragraphs as $p) {
        if (preg_match('/^Headline/', $p['style'])) {
            $sections[] = [];
            continue;
        }
        $sections[array_key_last($sections)][] = $p;
    }
    $crowded = 0;
    foreach ($sections as $section) {
        // A transition may stand as a plain paragraph or in the soft box "Block".
        $new = array_filter($section, static fn(array $p): bool => in_array($p['box'], ['', 'Block'], true) && !$p['table']
            && in_array($p['style'], ['', 'Standard'], true) && mb_strlen($p['text']) >= 20 && mb_strlen($p['text']) <= 400
            && xlpa_coverage($p['text'], $source['bag']) < 0.35);
        if (count($new) > 1) {
            $crowded++;
        }
    }
    $result['transition'] = !$optimized ? ['na', ''] : ($crowded ? ['fail', $crowded . ' Abschnitt(e) mit mehreren neuen Absätzen'] : ['ok', '']);

    $seen = [];
    $twice = [];
    foreach ($paragraphs as $p) {
        $key = mb_strtolower((string) preg_replace('/\W+/u', '', $p['text']));
        if (mb_strlen($key) > 25) {
            if (isset($seen[$key])) {
                $twice[] = mb_strimwidth($p['text'], 0, 50, '…');
            }
            $seen[$key] = true;
        }
    }
    $result['duplicates'] = $twice ? ['fail', implode(' | ', $twice)] : ['ok', ''];

    $empty = 0;
    $document = new DOMDocument();
    if ($xml !== '' && @$document->loadXML($xml, LIBXML_NONET)) {
        foreach ((new DOMXPath($document))->query('//Section') as $section) {
            if (trim($section->textContent) === '' && (new DOMXPath($document))->query('.//MediaObject|.//Question|.//Plugged|.//InteractiveImage', $section)->length === 0) {
                $empty++;
            }
        }
    }
    $result['empty'] = $empty ? ['fail', $empty . ' leere(r) Kasten'] : ['ok', ''];
    return $result;
}

/** The results of all cases of a label: per case the steps (page after "place" and after each saved draft). */
function xlpa_check_label(string $label): array
{
    $results = [];
    foreach (glob(xlpa_regression_dir('runs', $label) . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $case = basename($dir);
        $fixture = xlpa_regression_json(xlpa_regression_dir('fixtures') . '/' . $case . '.json');
        if (!is_array($fixture)) {
            continue;
        }
        $source = xlpa_source($fixture);
        $previous = '';
        foreach (glob($dir . '/*.xml') ?: [] as $file) {
            if (!preg_match('/^\d+_(place|template|fill|auto_\w+|indiv_\w+)\.xml$/', basename($file), $match)) {
                continue;
            }
            $xml = (string) file_get_contents($file);
            // Saving moves the first main heading into the name of the page ("renamed"): the text is still there,
            // as the title above the page, so it counts as text of the page for every step after that save.
            $title = '';
            foreach (glob($dir . '/*_save.json') ?: [] as $save) {
                if (strcmp(basename($save), basename($file)) < 0) {
                    $renamed = (string) ((xlpa_regression_json($save) ?? [])['renamed'] ?? '');
                    // An empty "renamed" means the name stayed.
                    $title = $renamed !== '' ? $renamed : $title;
                }
            }
            if ($title !== '') {
                $xml = (string) preg_replace('/^<PageObject>/', '<PageObject><PageContent><Paragraph Characteristic="Headline1">'
                    . htmlspecialchars($title, ENT_XML1) . '</Paragraph></PageContent>', $xml, 1);
            }
            $answer = xlpa_regression_json(substr($file, 0, -4) . '.json') ?? [];
            $error = $answer['error'] ?? ($answer['_raw'] ?? null);
            if ($xml === '' || $xml === $previous) {
                if ($error) {
                    $results[$case][$match[1]] = ['_error' => mb_strimwidth((string) $error, 0, 120, '…')];
                }
                continue;
            }
            $previous = $xml;
            $results[$case][$match[1]] = xlpa_rules($source, $xml, $match[1] !== 'place')
                + ($error ? ['_error' => mb_strimwidth((string) $error, 0, 120, '…')] : []);
        }
    }
    return $results;
}

$mark = static fn(?array $rule): string => $rule === null ? ' ' : ['ok' => '✓', 'fail' => '✗', 'na' => '–'][$rule[0]];
$after = xlpa_check_label($label);
$earlier = $before !== '' ? xlpa_check_label($before) : [];
$green = true;
foreach ($after as $case => $steps) {
    echo "\n== $case\n";
    printf("%-15s %s\n", 'Schritt', implode(' ', array_map(static fn(string $r): string => str_pad($r, 10), XLPA_RULES)));
    foreach ($steps as $step => $rules) {
        $cells = [];
        foreach (XLPA_RULES as $rule) {
            $now = $rules[$rule] ?? null;
            $then = $earlier[$case][$step][$rule] ?? null;
            $cells[] = str_pad(($before !== '' ? $mark($then) . '→' : '') . $mark($now), 10 + (strlen($mark($now)) - 1) + ($before !== '' ? strlen($mark($then)) + 2 : 0));
            if (($now[0] ?? '') === 'fail') {
                $green = false;
            }
        }
        printf("%-15s %s\n", $step, implode(' ', $cells));
        foreach (XLPA_RULES as $rule) {
            if (($rules[$rule][0] ?? '') === 'fail') {
                echo '      ', $rule, ': ', $rules[$rule][1], "\n";
            }
        }
        if (isset($rules['_error'])) {
            echo '      Fehler: ', $rules['_error'], "\n";
        }
    }
}
xlpa_regression_json(xlpa_regression_dir('runs', $label) . '/check.json', $after);
echo "\n", $green ? 'ALLES GRÜN' : 'NICHT GRÜN', "\n";
