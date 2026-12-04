<?php

declare(strict_types=1);

/**
 * Checks the word lists of the plugin (texts vocab_* of the prompt sets) outside of ILIAS.
 *
 * Usage: php tests/vocabulary_check.php
 *
 * 1. Every group that the code uses exists in the prompt set of every language, so that no group is missing after a
 *    translation.
 * 2. Sample texts of German worksheets are recognised by the patterns built from the word lists in the same way as by
 *    the hard-coded patterns of earlier versions. The script exits with status 1 if a check fails.
 */

require dirname(__DIR__) . '/classes/class.ilLearningPageAssistantVocabulary.php';

$failures = 0;
$check = static function (string $label, bool $ok) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . PHP_EOL;
    $failures += $ok ? 0 : 1;
};
$v = static fn(string $group): string => ilLearningPageAssistantVocabulary::pattern($group);

// 1. Groups used in the PHP classes exist in the exported prompt set of every language.
$root = dirname(__DIR__);
$code = implode('', array_map('file_get_contents', glob($root . '/classes/*.php')));
preg_match_all("/(?:pattern|terms|lowerTerms|phrase|stems)\\('([a-z0-9_]+)'/", $code, $php);
preg_match_all("/'(chat_[a-z_]+_(?:words|targets))'/", $code, $chat);
$groups = array_unique(array_merge($php[1], $chat[1]));
// The word lists are texts "vocab_<group>" of the prompt sets; outside of ILIAS they are taken from the export of
// the sets (section "texts" of prompts/prompts_<language>.json).
$merged = [];
foreach (glob($root . '/prompts/prompts_*.json') as $file) {
    $texts = json_decode((string) file_get_contents($file), true)['texts'] ?? [];
    foreach ($groups as $group) {
        $check(basename($file) . ' has vocab_' . $group, isset($texts['vocab_' . $group]));
    }
    foreach ($texts as $key => $value) {
        if (str_starts_with($key, 'vocab_')) {
            $merged[substr($key, 6)] = [...($merged[substr($key, 6)] ?? []), ...explode('|', $value)];
        }
    }
}
ilLearningPageAssistantVocabulary::useGroups($merged);

// 2. Sample texts: [description, old pattern, new pattern, text, expected result].
$samples = [
    ['solution caption', '/^(?:Musterl(?:ö|oe)sung|L(?:ö|oe)sung(?:en|shinweise?)?)\b/iu', '/^' . $v('solution_labels') . '\b/iu', 'Lösungen', true],
    ['solution hint', '/^(?:Musterl(?:ö|oe)sung|L(?:ö|oe)sung(?:en|shinweise?)?)\b/iu', '/^' . $v('solution_labels') . '\b/iu', 'Loesungshinweise: siehe unten', true],
    ['no solution', '/^(?:Musterl(?:ö|oe)sung|L(?:ö|oe)sung(?:en|shinweise?)?)\b/iu', '/^' . $v('solution_labels') . '\b/iu', 'Lösungsweg beschreiben', false],
    ['task number', '/^\h*(?:Aufgabe\h*)?(\d{1,2}[a-z]?)[.):]\h/u', '/^\h*(?:' . $v('task_labels') . '\h*)?(\d{1,2}[a-z]?)[.):]\h/u', 'Aufgabe 3a) Lies den Text.', true],
    ['source label', '/^(?:Aus|Quelle|Quellen|Nach|Source|Sources)\h*:/u', '/^' . $v('source_labels') . '\h*:/u', 'Quelle: Statistisches Bundesamt', true],
    ['form fields', '/^(?:(?:Name|Vorname|Klasse|Datum)\s*:\s*[_ .|–-]*)+$/iu', '/^(?:' . $v('form_field_labels') . '\s*:\s*[_ .|–-]*)+$/iu', 'Name: ______ Klasse: ____ Datum: ____', true],
    ['page number', '/^(?:Seite\h*)?\d{1,3}(?:\h*(?:\/|von)\h*\d{1,3})?$/iu', '/^(?:' . $v('page_labels') . '\h*)?\d{1,3}(?:\h*(?:\/|' . $v('page_of_words') . ')\h*\d{1,3})?$/iu', 'Seite 2 von 5', true],
    ['figure caption', '/^(?:(?:Abb(?:ildung)?\.?|Fig(?:ure)?\.?)\h*\d+\b|\d+\h*:\h+\p{Lu})/u', '/^(?:(?:' . $v('figure_labels') . '\.?)\h*\d+\b|\d+\h*:\h+\p{Lu})/u', 'Abb. 2: Wasserkreislauf', true],
    ['address (Sie)', '/\?\s*$|\b(?:Sie|Ihr|Ihre[nmrs]?|du|dein\w*|euch|eure?\w*)\b/u', '/\?\s*$|\b(?:' . $v('address_words') . '|' . $v('address_word_stems') . '\w*)\b/u', 'Notieren Sie Ihre Ergebnisse.', true],
    ['address (deine)', '/\?\s*$|\b(?:Sie|Ihr|Ihre[nmrs]?|du|dein\w*|euch|eure?\w*)\b/u', '/\?\s*$|\b(?:' . $v('address_words') . '|' . $v('address_word_stems') . '\w*)\b/u', 'Vergleiche deine Lösung.', true],
    ['no address (sie)', '/\?\s*$|\b(?:Sie|Ihr|Ihre[nmrs]?|du|dein\w*|euch|eure?\w*)\b/u', '/\?\s*$|\b(?:' . $v('address_words') . '|' . $v('address_word_stems') . '\w*)\b/u', 'Die Pflanzen brauchen Licht, damit sie wachsen.', false],
    ['task verb', '/^\d+[a-z]?\h*:?\h+(?:Beschreib|Erklär|Lies|Les)/iu', '/^\d+[a-z]?\h*:?\h+' . $v('task_verb_stems') . '/iu', '2 Erklären Sie die Grafik.', true],
    ['continuation', '/^(?:und|oder|bis|sowie|noch|als|wie|bzw|and|or|to)\b/u', '/^' . $v('continuation_words') . '\b/u', 'und weiter geht es', true],
    ['callout prefix', '/^(?:Merksatz|Hinweis|Beispiel|Achtung|Tipp|Key rule|Hint|Example|Warning)\h*:\h*/iu', '/^' . $v('callout_labels') . '\h*:\h*/iu', 'Merksatz: Wasser verdunstet.', true],
    ['heading style', '/^(?:heading|berschrift|überschrift)\s*([1-9])$/iu', '/^' . $v('word_heading_styles') . '\s*([1-9])$/iu', 'Überschrift2', true],
];
foreach ($samples as [$label, $old, $new, $text, $expected]) {
    $before = preg_match($old, $text) === 1;
    $after = preg_match($new, $text) === 1;
    $check($label . ': "' . $text . '"', $before === $expected && $after === $expected);
}

echo $failures === 0 ? PHP_EOL . 'All checks passed.' . PHP_EOL : PHP_EOL . $failures . ' check(s) failed.' . PHP_EOL;
exit($failures === 0 ? 0 : 1);
