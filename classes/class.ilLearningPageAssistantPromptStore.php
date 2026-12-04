<?php

declare(strict_types=1);

/**
 * The prompt sets of the plugin, one per language, in the database table "xlpa_prompt".
 *
 * Every text the plugin sends to the AI service as an instruction, and every text of the administration that belongs
 * to it (page plans, checks, target levels), is a row of this table: language, keyword and text. There are no
 * defaults in the code, in the language files or in the prompt files of the repository: the database is the only
 * source. The prompt files ("prompts/prompts_<language>.json") are an export of these sets (see
 * ilLearningPageAssistantPromptBundle) and are read only once, when an empty installation is filled.
 *
 * Languages:
 * - A user gets the set of his ILIAS language (language()). The administration edits the set of the language chosen
 *   there (useLanguage()).
 * - One language is the source language (sourceLanguage(), the system language unless the administration chose
 *   another). The other sets are translations of it.
 * - A text that is missing in the language of the user is translated from the source language by the AI service while
 *   the user works, stored as "auto" (automatically translated, not yet checked) and used from then on. If that fails,
 *   ilLearningPageAssistantPromptMissingException tells the user what is missing. There is no silent fallback to
 *   another language.
 * - Each translated row remembers the hash of the source text it was made from. If the source text changes later, the
 *   row is "outdated" (status()): it is still used, until the administration translates it again or edits it.
 */
final class ilLearningPageAssistantPromptStore
{
    public const TABLE = 'xlpa_prompt';

    /** Written or checked by the administration. */
    public const STATUS_MANUAL = 'manual';
    /** Translated by the AI service, not yet checked. */
    public const STATUS_AUTO = 'auto';
    /** Translated from a source text that has changed since (derived, not stored). */
    public const STATUS_OUTDATED = 'outdated';
    /** No text in this language. */
    public const STATUS_MISSING = 'missing';

    /** Setting that holds the source language. */
    private const SOURCE_SETTING = 'prompt_source_language';

    /**
     * Keywords whose value is JSON with texts inside, and the keys of the texts that are translated; all other values
     * of the JSON (keys, switches, ids) stay as they are. Keywords listed with an empty array are copied unchanged.
     */
    private const JSON_TEXTS = [
        'page_plans' => ['title', 'description'],
        'page_checks' => ['title', 'category'],
        'levels' => ['name', 'description'],
        'page_check_packages' => [],
        'page_checks_removed' => [],
    ];

    /** Texts sent to the AI service per request when a whole set is translated. */
    private const BATCH_SIZE = 8;

    /** @var array<string, array<string, array{value: string, status: string, source_hash: string}>> Rows by language. */
    private static array $rows = [];

    private static ?string $language = null;

    /** Whether a missing text is translated while the user works (off in the administration). */
    private static bool $translateMissing = true;

    public static function createTable(ilDBInterface $db): void
    {
        if ($db->tableExists(self::TABLE)) {
            return;
        }
        $db->createTable(self::TABLE, [
            'lang' => ['type' => 'text', 'length' => 12, 'notnull' => true],
            'keyword' => ['type' => 'text', 'length' => 100, 'notnull' => true],
            'value' => ['type' => 'clob', 'notnull' => false],
            'status' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => self::STATUS_MANUAL],
            'source_hash' => ['type' => 'text', 'length' => 64, 'notnull' => false],
            'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        ]);
        $db->addPrimaryKey(self::TABLE, ['lang', 'keyword']);
    }

    /** The language whose set is read and written: the one chosen by useLanguage(), otherwise that of the user. */
    public static function language(): string
    {
        if (self::$language !== null) {
            return self::$language;
        }
        global $DIC;
        return isset($DIC['lng']) ? self::normalize((string) $DIC->language()->getLangKey()) : self::sourceLanguage();
    }

    /** Reads and writes the set of another language (the administration); null returns to the language of the user. */
    public static function useLanguage(?string $language): void
    {
        self::$language = $language === null ? null : self::normalize($language);
    }

    /** Switches the translation of missing texts on or off (off while the administration shows a set). */
    public static function translateMissing(bool $translate): void
    {
        self::$translateMissing = $translate;
    }

    /** The language the other sets are translated from. */
    public static function sourceLanguage(): string
    {
        $stored = self::normalize((string) ilLearningPageAssistantPlugin::settings()->get(self::SOURCE_SETTING, ''));
        if ($stored !== '') {
            return $stored;
        }
        global $DIC;
        $system = isset($DIC['ilSetting']) ? self::normalize((string) $DIC->settings()->get('language', '')) : '';
        return $system !== '' ? $system : 'de';
    }

    public static function setSourceLanguage(string $language): void
    {
        ilLearningPageAssistantPlugin::settings()->set(self::SOURCE_SETTING, self::normalize($language));
    }

    /** Whether a set has a text for a keyword (an empty text counts: it was stored on purpose). */
    public static function has(string $keyword, ?string $language = null): bool
    {
        return isset(self::rows($language ?? self::language())[$keyword]);
    }

    /**
     * The text of a keyword in the set of the current language. If it is missing there, it is translated from the
     * source language (if switched on); null if the source language has no text either.
     *
     * @throws ilLearningPageAssistantPromptMissingException if the translation fails
     */
    public static function get(string $keyword): ?string
    {
        $language = self::language();
        $row = self::rows($language)[$keyword] ?? null;
        if ($row !== null) {
            return $row['value'];
        }
        if (!self::$translateMissing || $language === self::sourceLanguage() || !self::has($keyword, self::sourceLanguage())) {
            return null;
        }
        self::ensure([$keyword], $language);
        return self::rows($language)[$keyword]['value'] ?? null;
    }

    /** The text of a keyword in one language, without translation; null if it is missing there. */
    public static function raw(string $keyword, string $language): ?string
    {
        return self::rows(self::normalize($language))[$keyword]['value'] ?? null;
    }

    /**
     * Stores the text of a keyword in the set of the current language. A text the administration writes in another
     * language than the source language counts as checked against the current source text.
     */
    public static function set(string $keyword, string $value, ?string $language = null, string $status = self::STATUS_MANUAL,
        ?string $sourceHash = null): void
    {
        global $DIC;
        $language = self::normalize($language ?? self::language());
        if ($sourceHash === null) {
            $source = $language === self::sourceLanguage() ? null : self::raw($keyword, self::sourceLanguage());
            $sourceHash = $source === null ? '' : hash('sha256', $source);
        }
        $value = ilLearningPageAssistantPlugin::storable($value);
        $DIC->database()->replace(self::TABLE, [
            'lang' => ['text', $language],
            'keyword' => ['text', $keyword],
        ], [
            'value' => ['clob', $value],
            'status' => ['text', $status],
            'source_hash' => ['text', $sourceHash],
            'updated' => ['integer', time()],
        ]);
        self::$rows[$language][$keyword] = ['value' => $value, 'status' => $status, 'source_hash' => $sourceHash];
    }

    /** Removes the text of a keyword from the set of the current language. */
    public static function delete(string $keyword, ?string $language = null): void
    {
        global $DIC;
        $language = self::normalize($language ?? self::language());
        $db = $DIC->database();
        $db->manipulate('DELETE FROM ' . self::TABLE . ' WHERE lang = ' . $db->quote($language, 'text')
            . ' AND keyword = ' . $db->quote($keyword, 'text'));
        unset(self::$rows[$language][$keyword]);
    }

    /**
     * The state of a text in a language: manual, auto, outdated (translated from a source text that has changed
     * since) or missing.
     */
    public static function status(string $keyword, ?string $language = null): string
    {
        $language = self::normalize($language ?? self::language());
        $row = self::rows($language)[$keyword] ?? null;
        if ($row === null) {
            return self::STATUS_MISSING;
        }
        if ($language !== self::sourceLanguage()) {
            $source = self::raw($keyword, self::sourceLanguage());
            if ($source !== null && $row['source_hash'] !== hash('sha256', $source)) {
                return self::STATUS_OUTDATED;
            }
        }
        return $row['status'] === self::STATUS_AUTO ? self::STATUS_AUTO : self::STATUS_MANUAL;
    }

    /**
     * The languages that have a set, the source language first.
     *
     * @return list<string>
     */
    public static function languages(): array
    {
        global $DIC;
        $db = $DIC->database();
        $languages = [];
        $result = $db->query('SELECT DISTINCT lang FROM ' . self::TABLE);
        while ($row = $db->fetchAssoc($result)) {
            $languages[] = (string) $row['lang'];
        }
        $source = self::sourceLanguage();
        return array_values(array_unique([$source, ...array_diff($languages, [$source])]));
    }

    /**
     * All keywords of the set of a language.
     *
     * @return list<string>
     */
    public static function keywords(string $language): array
    {
        return array_keys(self::rows(self::normalize($language)));
    }

    /**
     * Counts of the states of a set compared with the source language: how many texts are missing, translated
     * automatically or outdated.
     *
     * @return array{missing: int, auto: int, outdated: int}
     */
    public static function summary(string $language): array
    {
        $language = self::normalize($language);
        $counts = ['missing' => 0, 'auto' => 0, 'outdated' => 0];
        foreach (self::keywords(self::sourceLanguage()) as $keyword) {
            $status = self::status($keyword, $language);
            if (isset($counts[$status])) {
                $counts[$status]++;
            }
        }
        return $counts;
    }

    /**
     * Translates the texts of the given keywords that the set of a language does not have yet (or, with $again, has
     * but are outdated or missing) from the source language, in one request per batch, and stores them as "auto".
     * Returns the number of texts translated.
     *
     * @param list<string> $keywords
     * @throws ilLearningPageAssistantPromptMissingException if a translation fails
     */
    public static function ensure(array $keywords, ?string $language = null, bool $again = false): int
    {
        $language = self::normalize($language ?? self::language());
        $source = self::sourceLanguage();
        if ($language === $source) {
            return 0;
        }
        $pending = [];
        foreach (array_unique($keywords) as $keyword) {
            $text = self::raw($keyword, $source);
            if ($text === null) {
                continue;
            }
            $status = self::status($keyword, $language);
            if ($status === self::STATUS_MISSING || ($again && $status === self::STATUS_OUTDATED)) {
                $pending[$keyword] = $text;
            }
        }
        $count = 0;
        foreach (array_chunk($pending, self::BATCH_SIZE, true) as $batch) {
            foreach (self::translate($batch, $source, $language) as $keyword => $translation) {
                self::set($keyword, $translation, $language, self::STATUS_AUTO, hash('sha256', $pending[$keyword]));
                $count++;
            }
        }
        return $count;
    }

    /**
     * Translates every text of the source set that a language does not have yet or that is outdated there.
     * For the button of the administration; a set of a hundred texts takes several minutes.
     */
    public static function translateSet(string $language): int
    {
        @set_time_limit(1800);
        return self::ensure(self::keywords(self::sourceLanguage()), $language, true);
    }

    /**
     * Translates texts with the AI service and the prompt "prompt_translation_prompt" of the source language.
     * Values of the keywords in JSON_TEXTS are translated text by text inside their JSON; everything else is one text.
     * Identifiers in a text (placeholders, markup, field names of the input, style names) are kept by masking them.
     *
     * @param array<string, string> $texts keyword => source text
     * @return array<string, string> keyword => translation
     */
    private static function translate(array $texts, string $source, string $target): array
    {
        $parts = [];
        $structures = [];
        foreach ($texts as $keyword => $text) {
            if (isset(self::JSON_TEXTS[$keyword])) {
                $data = json_decode($text, true);
                $structures[$keyword] = $data;
                if (!is_array($data) || self::JSON_TEXTS[$keyword] === []) {
                    continue;
                }
                foreach (self::jsonTexts($data, self::JSON_TEXTS[$keyword]) as $path => $value) {
                    $parts[$keyword . '#' . $path] = $value;
                }
            } else {
                $parts[$keyword] = $text;
            }
        }

        $translated = [];
        $masks = [];
        $request = [];
        foreach ($parts as $id => $text) {
            if (trim($text) === '') {
                $translated[$id] = $text;
                continue;
            }
            [$request[$id], $masks[$id]] = self::mask($text);
        }
        if ($request) {
            $answer = self::request($request, $source, $target);
            foreach ($request as $id => $masked) {
                $value = $answer[$id] ?? null;
                $restored = is_string($value) && trim($value) !== '' ? self::unmask(trim($value), $masks[$id]) : null;
                if ($restored === null) {
                    throw new ilLearningPageAssistantPromptMissingException(
                        ilLearningPageAssistantPlugin::text('prompt_translation_failed', explode('#', $id)[0], $target));
                }
                $translated[$id] = $restored;
            }
        }

        $result = [];
        foreach ($texts as $keyword => $text) {
            if (!isset(self::JSON_TEXTS[$keyword])) {
                $result[$keyword] = $translated[$keyword];
                continue;
            }
            $data = $structures[$keyword];
            if (is_array($data)) {
                foreach (self::jsonTexts($data, self::JSON_TEXTS[$keyword]) as $path => $value) {
                    $data = self::withPath($data, explode('.', (string) $path), $translated[$keyword . '#' . $path] ?? $value);
                }
                $result[$keyword] = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                $result[$keyword] = $text;
            }
        }
        return $result;
    }

    /**
     * The texts inside a JSON value under the given keys, by their path ("0.title").
     *
     * @return array<string, string>
     */
    private static function jsonTexts(array $data, array $keys, string $prefix = ''): array
    {
        $texts = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $texts += self::jsonTexts($value, $keys, $path);
            } elseif (is_string($value) && is_string($key) && in_array($key, $keys, true)) {
                $texts[$path] = $value;
            }
        }
        return $texts;
    }

    private static function withPath(array $data, array $path, string $value): array
    {
        $key = array_shift($path);
        $key = ctype_digit((string) $key) ? (int) $key : $key;
        $data[$key] = $path === [] ? $value : self::withPath(is_array($data[$key] ?? null) ? $data[$key] : [], $path, $value);
        return $data;
    }

    /**
     * Replaces what must not be translated by numbered marks ⟦1⟧, ⟦2⟧ …: placeholders ({source}, %s), markup
     * ([str], [/com]), field names of the input with an underscore (seite_nach_import) and the names of the ILIAS
     * text styles. Returns the masked text and the replaced parts.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function mask(string $text): array
    {
        $styles = implode('|', [...ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS, 'Block', 'Accordion']);
        // Marks already in the text (the translation prompt names them) are masked as well.
        $pattern = '/⟦\d+⟧|\{[^{}\s]{1,40}\}|%(?:\d+\$)?[sd]|\[\/?[a-z]{1,12}\]|\b[a-z][a-z0-9]*(?:_[a-z0-9]+)+\b|\b(?:' . $styles . ')\b/u';
        $parts = [];
        $masked = (string) preg_replace_callback($pattern, static function (array $match) use (&$parts): string {
            $parts[] = $match[0];
            return '⟦' . count($parts) . '⟧';
        }, $text);
        return [$masked, $parts];
    }

    /** Puts the masked parts back in one pass; null if the translation lost, doubled or invented a mark. */
    private static function unmask(string $text, array $parts): ?string
    {
        preg_match_all('/⟦(\d+)⟧/u', $text, $marks);
        $found = array_map('intval', $marks[1]);
        sort($found);
        if ($found !== range(1, count($parts)) && !($parts === [] && $found === [])) {
            return null;
        }
        return (string) preg_replace_callback('/⟦(\d+)⟧/u', static fn(array $match): string => $parts[(int) $match[1] - 1], $text);
    }

    /**
     * Sends texts to the configured AI service for translation and returns the answer object (id => translation).
     *
     * @param array<string, string> $texts
     * @return array<string, mixed>
     */
    private static function request(array $texts, string $source, string $target): array
    {
        $key = ilLearningPageAssistantCredential::load();
        $instructions = self::raw('prompt_translation_prompt', $source);
        if ($key === null || $instructions === null || trim($instructions) === '') {
            throw new ilLearningPageAssistantPromptMissingException(
                ilLearningPageAssistantPlugin::text('prompt_translation_unavailable', $target));
        }
        $instructions = str_replace(['{source}', '{target}'], [$source, $target], $instructions);
        $input = ilLearningPageAssistantPlugin::JSON_MODE_MARKER . "\n" . json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        @set_time_limit(240);
        $result = ilLearningPageAssistantAi::send(['model' => ilLearningPageAssistantPlugin::aiModel(), 'instructions' => $instructions,
            'input' => $input, 'store' => false, 'max_output_tokens' => 32000, 'text' => ['format' => ['type' => 'json_object']]], 180, null, $key);
        $answer = $result['raw'] !== null && $result['status'] >= 200 && $result['status'] < 300
            ? json_decode((string) $result['text'], true) : null;
        if (!is_array($answer)) {
            ilLearningPageAssistantLog::error(sprintf('Prompt translation %s -> %s failed (HTTP %d %s)', $source, $target,
                $result['status'], $result['error_code']));
            throw new ilLearningPageAssistantPromptMissingException(
                ilLearningPageAssistantPlugin::text('prompt_translation_failed', implode(', ', array_keys($texts)), $target));
        }
        ilLearningPageAssistantLog::info(sprintf('Prompts translated %s -> %s: %s', $source, $target, implode(', ', array_keys($texts))));
        return $answer;
    }

    /** @return array<string, array{value: string, status: string, source_hash: string}> */
    private static function rows(string $language): array
    {
        if (!isset(self::$rows[$language])) {
            global $DIC;
            $db = $DIC->database();
            self::$rows[$language] = [];
            $result = $db->query('SELECT keyword, value, status, source_hash FROM ' . self::TABLE
                . ' WHERE lang = ' . $db->quote($language, 'text'));
            while ($row = $db->fetchAssoc($result)) {
                self::$rows[$language][(string) $row['keyword']] = [
                    'value' => (string) $row['value'],
                    'status' => (string) $row['status'],
                    'source_hash' => (string) $row['source_hash'],
                ];
            }
        }
        return self::$rows[$language];
    }

    private static function normalize(string $language): string
    {
        return (string) preg_replace('/[^a-z_]/', '', strtolower($language));
    }
}

/** A text of the prompt set is missing in the language of the user and could not be translated; the message is for the user. */
final class ilLearningPageAssistantPromptMissingException extends RuntimeException
{
}
