<?php

declare(strict_types=1);

/**
 * Words that the import and revision heuristics look for in documents and pages, such as the label of a solution
 * ("Lösung", "Solution"), of a task ("Aufgabe", "Task") or the fields of a worksheet header ("Name", "Datum").
 *
 * Why the words are not in the code:
 * The code itself stays free of any natural language. Every word list is a language variable of the plugin
 * (key "vocab_<group>", terms separated by "|"), so it can be translated, extended or corrected without touching
 * the code.
 *
 * Why all languages are merged:
 * The heuristics look at the language of a document, not at the language of the user interface. A teacher with an
 * English user interface may still import a German worksheet. Therefore the terms of one group are collected from
 * the language files of all languages of the plugin and used together.
 *
 * How the terms are used:
 * The code keeps the regular expression around a group (anchors, numbers, punctuation) and inserts the group with
 * pattern(), for example '/^' . pattern('solution_labels') . '\b/iu'. A term is plain text, not a regular
 * expression: spelling variants such as "Lösung" and "Loesung" are listed as separate terms.
 */
final class ilLearningPageAssistantVocabulary
{
    /** Prefix of the language variables that hold the word lists. */
    private const KEY_PREFIX = 'vocab_';

    /** Separator of the terms inside one language variable. */
    private const SEPARATOR = '|';

    /** @var array<string, list<string>>|null Terms of all groups, loaded once per request. */
    private static ?array $groups = null;

    /**
     * All terms of a group, from all languages, without duplicates, longest first.
     * Longer terms come first so that an alternation prefers "Lösungen" to "Lösung" where it captures a match.
     *
     * @return list<string>
     */
    public static function terms(string $group): array
    {
        return self::groups()[$group] ?? [];
    }

    /**
     * The terms of a group as lower-case words, for comparisons with in_array() on lower-cased text.
     *
     * @return list<string>
     */
    public static function lowerTerms(string $group): array
    {
        return array_values(array_unique(array_map(static fn(string $term): string => mb_strtolower($term), self::terms($group))));
    }

    /**
     * The terms of a group as a non-capturing regular expression group for patterns delimited by "/",
     * for example "(?:Lösungen|Lösung|Solution)". A group without terms never matches.
     */
    public static function pattern(string $group): string
    {
        $terms = self::terms($group);
        if ($terms === []) {
            return '(?!)';
        }
        return '(?:' . implode('|', array_map(static fn(string $term): string => preg_quote($term, '/'), $terms)) . ')';
    }

    /**
     * The first term of a group in the language files, for a group that holds a single phrase,
     * such as a search query. Returns an empty string if the group has no terms.
     */
    public static function phrase(string $group): string
    {
        return self::terms($group)[0] ?? '';
    }

    /**
     * Replaces the word lists, for tests outside of ILIAS. Null loads them from the language files again.
     *
     * @param array<string, list<string>>|null $groups
     */
    public static function useGroups(?array $groups): void
    {
        self::$groups = $groups === null ? null : array_map(self::normalized(...), $groups);
    }

    /** @return array<string, list<string>> */
    private static function groups(): array
    {
        if (self::$groups === null) {
            self::$groups = self::load(dirname(__DIR__) . '/lang');
        }
        return self::$groups;
    }

    /**
     * Reads the word lists from all language files of the plugin ("ilias_<language>.lang", lines "key#:#value").
     * The files are read directly, because ILIAS only provides the texts of the user's own language.
     *
     * @return array<string, list<string>>
     */
    private static function load(string $directory): array
    {
        $collected = [];
        foreach (glob($directory . '/ilias_*.lang') ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (!str_starts_with($line, self::KEY_PREFIX)) {
                    continue;
                }
                $parts = explode('#:#', $line, 2);
                if (count($parts) !== 2) {
                    continue;
                }
                $group = substr($parts[0], strlen(self::KEY_PREFIX));
                foreach (explode(self::SEPARATOR, $parts[1]) as $term) {
                    $collected[$group][] = $term;
                }
            }
        }
        return array_map(self::normalized(...), $collected);
    }

    /**
     * Trims the terms, drops empty ones and exact duplicates, and sorts them longest first.
     * Terms that differ in case are kept apart, because some patterns are case-sensitive (e.g. "Sie" and "sie").
     *
     * @param list<string> $terms
     * @return list<string>
     */
    private static function normalized(array $terms): array
    {
        $terms = array_values(array_unique(array_filter(array_map('trim', $terms), static fn(string $term): bool => $term !== '')));
        usort($terms, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a) ?: strcmp($a, $b));
        return $terms;
    }
}
