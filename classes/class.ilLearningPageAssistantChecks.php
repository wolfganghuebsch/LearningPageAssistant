<?php

declare(strict_types=1);

/**
 * The entries of the list of the button "Check" in the chat that the administration defines in the tab "Checks".
 * Every entry has a name, a kind, a prompt and a switch:
 *
 *  - Kind "check": a check for one kind of small error that is plain to see (spelling, print remnants, brackets …).
 *    Checks have a category; the chat groups them by it, "General" first. The AI may only propose small replacements
 *    of exact text (see ilLearningPageAssistantChatGUI::checkPage()); the general rules are the prompt "page_check_prompt".
 *  - Kind "own", "colleague" or "learner": one part of a base perspective ("Anwendersicht", "Schulische Vorgaben",
 *    "Schülersicht"), e.g. "Nächster Schritt erkennbar". The chat lists these parts under their perspective; the parts
 *    the teacher ticks replace the whole standard prompt of the perspective in that run, which revises the page.
 *
 * Name, kind, category and switch of all entries are stored together in the setting "page_checks", the prompt of each
 * entry in "page_check_prompt_<key>". The plugin brings its own entries (DEFAULTS); their names and prompts are the
 * language variables default_page_check_<key>_title/_prompt until the administration changes them.
 */
class ilLearningPageAssistantChecks
{
    /** The kinds of an entry: a check for small errors, or a part of one of the base perspectives. */
    public const KINDS = ['check', 'own', 'colleague', 'learner'];

    /** The plugin's own entries with their kind, in their order. */
    public const DEFAULTS = [
        'spelling' => 'check',
        'punctuation' => 'check',
        'pairs' => 'check',
        'own_goal' => 'own',
        'own_level' => 'own',
        'own_path' => 'own',
        'colleague_tasks' => 'colleague',
        'colleague_materials' => 'colleague',
        'colleague_briefing' => 'colleague',
        'learner_next' => 'learner',
        'learner_materials' => 'learner',
        'learner_result' => 'learner',
        'learner_layout' => 'learner',
    ];

    /** Most entries: all of them are listed in the chat. */
    public const MAX = 40;

    public const TITLE_LIMIT = 120;
    public const CATEGORY_LIMIT = 60;

    /** The prompt field of an entry. */
    public static function promptField(string $key): string
    {
        return 'page_check_prompt_' . $key;
    }

    /** A valid key of an entry, or '' (keys are short so that the prompt fields fit the setting names). */
    public static function key(mixed $key): string
    {
        return is_string($key) && (isset(self::DEFAULTS[$key]) || preg_match('/^c[0-9a-f]{10}$/D', $key)) ? $key : '';
    }

    /** A valid kind, or "check". */
    public static function kind(mixed $kind): string
    {
        return is_string($kind) && in_array($kind, self::KINDS, true) ? $kind : 'check';
    }

    /** The category of the plugin's own checks, in the language of the user. */
    public static function generalCategory(): string
    {
        return ilLearningPageAssistantPlugin::text('page_check_category_general');
    }

    /** The name and prompt the plugin brings for one of its entries. */
    private static function defaultText(string $key, string $part): string
    {
        return str_replace('\n', "\n", ilLearningPageAssistantPlugin::text('default_page_check_' . $key . '_' . $part));
    }

    /** The plugin's own entries the administration deleted; they do not come back with an update of the plugin. */
    private static function removedDefaults(): array
    {
        $removed = json_decode(ilLearningPageAssistantPlugin::storedPrompt('page_checks_removed'), true);
        return is_array($removed) ? array_values(array_filter($removed, 'is_string')) : [];
    }

    /**
     * All entries in their order, each with key, kind, title, category, prompt and whether it is offered in the chat.
     * The plugin's own entries that are not stored yet (e.g. new ones of an update) follow at the end of their kind.
     *
     * @return list<array{key: string, kind: string, title: string, category: string, prompt: string, active: bool}>
     */
    public static function all(): array
    {
        $stored = trim(ilLearningPageAssistantPlugin::storedPrompt('page_checks'));
        $meta = $stored !== '' ? json_decode($stored, true) : null;
        $meta = is_array($meta) && array_is_list($meta) ? $meta : [];
        $known = array_column($meta, 'key');
        $removed = self::removedDefaults();
        foreach (self::DEFAULTS as $key => $kind) {
            if (!in_array($key, $known, true) && !in_array($key, $removed, true)) {
                $meta[] = ['key' => $key, 'kind' => $kind, 'title' => '', 'category' => '', 'active' => true];
            }
        }
        $result = [];
        foreach ($meta as $entry) {
            $key = self::key($entry['key'] ?? null);
            if ($key === '' || isset($result[$key])) {
                continue;
            }
            $isDefault = isset(self::DEFAULTS[$key]);
            // Entries stored before there were kinds are checks.
            $kind = $isDefault ? self::DEFAULTS[$key] : self::kind($entry['kind'] ?? null);
            $title = trim((string) ($entry['title'] ?? ''));
            $category = trim((string) ($entry['category'] ?? ''));
            $prompt = trim(ilLearningPageAssistantPlugin::storedPrompt(self::promptField($key)));
            $result[$key] = [
                'key' => $key,
                'kind' => $kind,
                // The plugin's own entries keep their names and prompts of the plugin until the administration changes them.
                'title' => $title !== '' || !$isDefault ? $title : self::defaultText($key, 'title'),
                // A part of a perspective belongs to its perspective; the category only groups checks.
                'category' => $kind !== 'check' ? '' : ($category !== '' ? $category : self::generalCategory()),
                'prompt' => $prompt !== '' || !$isDefault ? $prompt : self::defaultText($key, 'prompt'),
                'active' => ($entry['active'] ?? true) !== false,
            ];
        }
        // Sorted by kind (checks first, then the perspectives in the order of KINDS), otherwise in the stored order.
        $entries = array_values($result);
        $order = array_flip(self::KINDS);
        $position = array_flip(array_keys($result));
        usort($entries, static fn(array $a, array $b): int
            => [$order[$a['kind']], $position[$a['key']]] <=> [$order[$b['kind']], $position[$b['key']]]);
        return array_slice($entries, 0, self::MAX);
    }

    /** The entry with a key, or null. */
    public static function get(string $key): ?array
    {
        foreach (self::all() as $check) {
            if ($check['key'] === $key) {
                return $check;
            }
        }
        return null;
    }

    /**
     * The entries offered in the chat (only active ones with a prompt): the checks grouped by category, "General"
     * first and the others in the order of their first check, then the parts of the perspectives.
     *
     * @return list<array{key: string, kind: string, title: string, category: string}>
     */
    public static function offered(): array
    {
        $entries = array_values(array_filter(self::all(), static fn(array $check): bool => $check['active'] && $check['prompt'] !== ''));
        $general = mb_strtolower(self::generalCategory());
        $order = [];
        foreach ($entries as $entry) {
            if ($entry['kind'] === 'check' && mb_strtolower($entry['category']) === $general) {
                $order[$general] = -1;
            }
        }
        foreach ($entries as $entry) {
            $order[mb_strtolower($entry['category'])] ??= count($order);
        }
        $kinds = array_flip(self::KINDS);
        $position = array_flip(array_column($entries, 'key'));
        usort($entries, static fn(array $a, array $b): int
            => [$kinds[$a['kind']], $order[mb_strtolower($a['category'])], $position[$a['key']]]
                <=> [$kinds[$b['kind']], $order[mb_strtolower($b['category'])], $position[$b['key']]]);
        return array_map(static fn(array $check): array
            => ['key' => $check['key'], 'kind' => $check['kind'], 'title' => $check['title'], 'category' => $check['category']], $entries);
    }

    /**
     * Stores name, kind, category, switch and prompt of an entry; a new one gets a key of its own. Returns the key.
     * The kind of the plugin's own entries is fixed. Texts equal to the plugin's own are stored empty, so that they
     * keep following the language of the user.
     */
    public static function save(string $key, string $kind, string $title, string $category, string $prompt, bool $active): string
    {
        $checks = self::all();
        if ($key === '') {
            if (count($checks) >= self::MAX) {
                throw new RuntimeException('Too many checks');
            }
            $key = 'c' . bin2hex(random_bytes(5));
            $checks[] = ['key' => $key, 'kind' => self::kind($kind), 'title' => '', 'category' => '', 'prompt' => '', 'active' => true];
        } elseif (self::get($key) === null) {
            throw new RuntimeException('Unknown check: ' . $key);
        }
        $prompt = trim($prompt);
        $isDefault = isset(self::DEFAULTS[$key]);
        if ($isDefault && $prompt === self::defaultText($key, 'prompt')) {
            $prompt = '';
        }
        ilLearningPageAssistantPlugin::storePrompt(self::promptField($key), $prompt);
        foreach ($checks as &$check) {
            if ($check['key'] === $key) {
                $check['kind'] = $isDefault ? self::DEFAULTS[$key] : self::kind($kind);
                $check['title'] = mb_substr(trim($title), 0, self::TITLE_LIMIT);
                $check['category'] = $check['kind'] === 'check' ? mb_substr(trim($category), 0, self::CATEGORY_LIMIT) : '';
                $check['active'] = $active;
            }
        }
        unset($check);
        self::storeMeta($checks);
        return $key;
    }

    /** Deletes an entry (the plugin's own ones too, for good; switching off keeps them). */
    public static function delete(string $key): bool
    {
        if (self::get($key) === null) {
            return false;
        }
        ilLearningPageAssistantPlugin::storePrompt(self::promptField($key), '');
        if (isset(self::DEFAULTS[$key])) {
            ilLearningPageAssistantPlugin::storePrompt('page_checks_removed',
                (string) json_encode(array_values(array_unique([...self::removedDefaults(), $key]))));
        }
        self::storeMeta(array_values(array_filter(self::all(), static fn(array $check): bool => $check['key'] !== $key)));
        return true;
    }

    /**
     * Name, kind, category and switch of all entries in one setting. Names of the plugin's own entries that equal
     * the plugin's text, and the category "General", are stored empty, so that they follow the language of the user.
     */
    private static function storeMeta(array $checks): void
    {
        ilLearningPageAssistantPlugin::storePrompt('page_checks', (string) json_encode(array_map(static function (array $check): array {
            $title = $check['title'];
            if (isset(self::DEFAULTS[$check['key']]) && $title === self::defaultText($check['key'], 'title')) {
                $title = '';
            }
            $category = $check['category'] === self::generalCategory() ? '' : $check['category'];
            return ['key' => $check['key'], 'kind' => $check['kind'], 'title' => $title, 'category' => $category, 'active' => (bool) $check['active']];
        }, $checks), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * The instructions for the chosen checks (kind "check"): the general rules (prompt "page_check_prompt"), then every
     * chosen check with its key, name and prompt (the label is the language variable ai_label_page_check). Unknown or
     * switched off checks are left out; returns '' if none remains.
     */
    public static function instructions(array $keys): string
    {
        $chosen = self::chosen($keys, 'check');
        return $chosen ? ilLearningPageAssistantPlugin::prompt('page_check_prompt') . "\n\n" . implode("\n\n", $chosen) : '';
    }

    /**
     * The prompt of a base perspective made of the parts the teacher ticked (kind = the perspective); it takes the
     * place of the whole standard prompt of the perspective. Returns '' if none of the keys is an active part of it.
     */
    public static function perspectiveInstructions(string $perspective, array $keys): string
    {
        $chosen = in_array($perspective, self::KINDS, true) && $perspective !== 'check' ? self::chosen($keys, $perspective) : [];
        return $chosen ? ilLearningPageAssistantPlugin::text('ai_label_perspective_parts') . "\n" . implode("\n\n", $chosen) : '';
    }

    /** The labelled prompts of the chosen active entries of one kind, recorded in the run history. */
    private static function chosen(array $keys, string $kind): array
    {
        $chosen = [];
        foreach (self::all() as $check) {
            if ($check['kind'] === $kind && in_array($check['key'], $keys, true) && $check['active'] && $check['prompt'] !== '') {
                // The history records the prompt of each entry in the version that applied.
                ilLearningPageAssistantTrace::prompt(self::promptField($check['key']), $check['prompt']);
                $chosen[] = ilLearningPageAssistantPlugin::text('ai_label_page_check', $check['key'], $check['title']) . "\n" . $check['prompt'];
            }
        }
        return $chosen;
    }

    /** Entries for the prompt files: key, kind, name, category, switch and prompt of each. */
    public static function exportData(): array
    {
        return array_map(static fn(array $check): array => [
            'key' => $check['key'], 'kind' => $check['kind'], 'title' => $check['title'], 'category' => $check['category'],
            'active' => $check['active'], 'prompt' => $check['prompt'],
        ], self::all());
    }

    /** Whether the entries of a prompt file can be taken over (checked before anything of the file is applied). */
    public static function validData(mixed $checks, int $promptLimit): bool
    {
        if (!is_array($checks) || !array_is_list($checks) || count($checks) > self::MAX) {
            return false;
        }
        foreach ($checks as $check) {
            if (!is_array($check) || self::key($check['key'] ?? null) === ''
                || (isset($check['kind']) && !in_array($check['kind'], self::KINDS, true))
                || !is_string($check['title'] ?? null) || mb_strlen($check['title']) > self::TITLE_LIMIT
                || !is_string($check['category'] ?? null) || mb_strlen($check['category']) > self::CATEGORY_LIMIT
                || !is_bool($check['active'] ?? null)
                || !is_string($check['prompt'] ?? null) || mb_strlen($check['prompt']) > $promptLimit) {
                return false;
            }
        }
        return true;
    }

    /**
     * Takes over the entries of a prompt file (see validData()) with their keys; entries the file does not have are
     * removed (the plugin's own ones for good, see delete()).
     */
    public static function importData(array $checks): void
    {
        $keys = array_column($checks, 'key');
        foreach (self::all() as $check) {
            if (!in_array($check['key'], $keys, true)) {
                ilLearningPageAssistantPlugin::storePrompt(self::promptField($check['key']), '');
            }
        }
        ilLearningPageAssistantPlugin::storePrompt('page_checks_removed',
            (string) json_encode(array_values(array_diff(array_keys(self::DEFAULTS), $keys))));
        foreach ($checks as $check) {
            $prompt = trim($check['prompt']);
            ilLearningPageAssistantPlugin::storePrompt(self::promptField($check['key']),
                isset(self::DEFAULTS[$check['key']]) && $prompt === self::defaultText($check['key'], 'prompt') ? '' : $prompt);
        }
        self::storeMeta(array_map(static fn(array $check): array => [
            'key' => $check['key'], 'kind' => isset(self::DEFAULTS[$check['key']]) ? self::DEFAULTS[$check['key']] : self::kind($check['kind'] ?? null),
            'title' => trim($check['title']), 'category' => trim($check['category']), 'active' => $check['active'],
        ], $checks));
    }

    /**
     * The packages of the button "Optimieren": one click runs a fixed selection of entries for a kind of page
     * (worksheet, or general page such as a guide). A package lists keys of entries of this list and the two entries
     * for model solutions (SOLUTION_ENTRIES). The administration puts them together in the tab "Checks"; the setting
     * "page_check_packages" holds them, without it the plugin's own selection (PACKAGES) applies.
     */
    public const PACKAGES = [
        'worksheet' => ['spelling', 'punctuation', 'pairs', 'perspective_own', 'perspective_colleague', 'perspective_learner',
            'solution_detect', 'solution_create'],
        'guide' => ['spelling', 'punctuation', 'pairs', 'perspective_own', 'perspective_colleague', 'perspective_learner'],
    ];

    /**
     * The entries for a whole base perspective: Anwendersicht (own), Schulische Vorgaben (colleague) and Schülersicht
     * (learner), each with its full prompt and the named prompt chosen below its button, as "Alle drei Perspektiven"
     * runs them. A package with such an entry runs the perspective whole; its single parts are then not needed.
     */
    public const PERSPECTIVE_ENTRIES = ['perspective_own', 'perspective_colleague', 'perspective_learner'];

    /** The entries for model solutions, which always stand last (see ilLearningPageAssistantChatGUI::pageSolutions()). */
    public const SOLUTION_ENTRIES = ['solution_detect', 'solution_create'];

    /** The packages with the keys they hold, entries that no longer exist left out. */
    public static function packages(): array
    {
        $stored = json_decode(ilLearningPageAssistantPlugin::storedPrompt('page_check_packages'), true);
        $known = array_merge(self::PERSPECTIVE_ENTRIES, array_column(self::all(), 'key'), self::SOLUTION_ENTRIES);
        $packages = [];
        foreach (self::PACKAGES as $package => $defaults) {
            $keys = is_array($stored) && is_array($stored[$package] ?? null) ? $stored[$package] : $defaults;
            $packages[$package] = array_values(array_intersect($known, array_filter($keys, 'is_string')));
        }
        return $packages;
    }

    /** Stores the keys of one package. */
    public static function savePackage(string $package, array $keys): bool
    {
        if (!isset(self::PACKAGES[$package])) {
            return false;
        }
        $stored = json_decode(ilLearningPageAssistantPlugin::storedPrompt('page_check_packages'), true);
        $packages = is_array($stored) ? array_intersect_key($stored, self::PACKAGES) : [];
        $known = array_merge(self::PERSPECTIVE_ENTRIES, array_column(self::all(), 'key'), self::SOLUTION_ENTRIES);
        $packages[$package] = array_values(array_intersect($known, array_filter($keys, 'is_string')));
        ilLearningPageAssistantPlugin::storePrompt('page_check_packages', (string) json_encode($packages));
        return true;
    }

    /** The packages for a prompt file, and whether those of a file can be taken over. */
    public static function exportPackages(): array
    {
        return self::packages();
    }

    public static function validPackages(mixed $packages): bool
    {
        if (!is_array($packages) || array_diff_key($packages, self::PACKAGES)) {
            return false;
        }
        foreach ($packages as $keys) {
            if (!is_array($keys) || !array_is_list($keys) || count($keys) > self::MAX + count(self::SOLUTION_ENTRIES) + count(self::PERSPECTIVE_ENTRIES)
                || array_filter($keys, static fn(mixed $key): bool => !is_string($key))) {
                return false;
            }
        }
        return true;
    }

    public static function importPackages(array $packages): void
    {
        ilLearningPageAssistantPlugin::storePrompt('page_check_packages', (string) json_encode($packages));
    }
}
