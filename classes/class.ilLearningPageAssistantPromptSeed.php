<?php

declare(strict_types=1);

/**
 * Fills the prompt sets of the database (ilLearningPageAssistantPromptStore) once, when the table is created.
 *
 * - An installation that already has settings of the plugin keeps what its administration had: every prompt, page
 *   plan, check and target level it used until now becomes the set of the source language. Where nothing was stored,
 *   the plugin used to fall back to the prompt file or the language file; that text is taken over, so that nothing
 *   changes for the users.
 * - An empty installation gets the sets of the prompt files of the repository ("prompts/prompts_<language>.json").
 * - Every other language that has a prompt file gets that file as its set, marked as automatically translated and as
 *   the translation of the source text the file was made from; if the source text differs, the text shows as outdated.
 *
 * The language files are read here for the last time: from now on no prompt is taken from them.
 * The old settings stay in the database untouched; the plugin no longer reads them.
 */
final class ilLearningPageAssistantPromptSeed
{
    /** Prompts that were only used if the administration had written them (see ilLearningPageAssistantPlugin::CONSOLIDATED_PROMPTS). */
    private const CUSTOM_ONLY = [
        'import_design_prompt', 'school_guidelines_scope_prompt', 'teaching_review_prompt',
        'pdf_fidelity_review_prompt', 'visible_page_audit_prompt', 'source_comparison_audit_prompt',
    ];

    /** Parts a long prompt was stored in under the old settings ("<field>", "<field>__2" … "<field>__8"). */
    private const OLD_PARTS = 8;

    public static function migrate(ilDBInterface $db, ?string $pluginDirectory = null): void
    {
        $pluginDirectory ??= dirname(__DIR__);
        ilLearningPageAssistantPromptStore::createTable($db);
        if ($db->fetchAssoc($db->query('SELECT keyword FROM ' . ilLearningPageAssistantPromptStore::TABLE))) {
            return;
        }
        self::fill($db, $pluginDirectory);
    }

    /**
     * Fills the sets again from scratch (database update 17): the first version of update 16 took the system
     * language as the source language, also where the prompts were written in another one.
     */
    public static function refill(ilDBInterface $db, ?string $pluginDirectory = null): void
    {
        $pluginDirectory ??= dirname(__DIR__);
        ilLearningPageAssistantPromptStore::createTable($db);
        $db->manipulate('DELETE FROM ' . ilLearningPageAssistantPromptStore::TABLE);
        $db->manipulate('DELETE FROM settings WHERE module = ' . $db->quote(ilLearningPageAssistantPlugin::ID, 'text')
            . ' AND keyword = ' . $db->quote('prompt_source_language', 'text'));
        self::fill($db, $pluginDirectory);
    }

    private static function fill(ilDBInterface $db, string $pluginDirectory): void
    {
        $old = self::oldSettings($db);
        $source = self::sourceLanguage($db, $old, $pluginDirectory);
        // The source language is stored: it is the language the prompts were written in, not that of the system.
        $db->replace('settings', [
            'module' => ['text', ilLearningPageAssistantPlugin::ID],
            'keyword' => ['text', 'prompt_source_language'],
        ], ['value' => ['clob', $source]]);
        $files = [];
        foreach (array_unique([$source, ...self::fileLanguages($pluginDirectory)]) as $language) {
            $files[$language] = self::fromFiles(self::bundle($pluginDirectory, $language), self::languageFile($pluginDirectory, $language));
        }
        $current = $old === [] ? $files[$source] : self::fromOldSettings($old, $files[$source], self::languageFile($pluginDirectory, $source));
        foreach ($current as $keyword => $value) {
            self::insert($db, $source, $keyword, $value, ilLearningPageAssistantPromptStore::STATUS_MANUAL, '');
        }
        foreach ($files as $language => $set) {
            if ($language === $source) {
                continue;
            }
            foreach ($set as $keyword => $value) {
                if (array_key_exists($keyword, $current)) {
                    self::insert($db, $language, $keyword, $value, ilLearningPageAssistantPromptStore::STATUS_AUTO,
                        hash('sha256', $files[$source][$keyword] ?? ''));
                }
            }
        }
    }

    /**
     * The prompt file of a language in the plugin directory, or an empty array.
     *
     * @return array<string, mixed>
     */
    public static function bundle(string $pluginDirectory, string $language): array
    {
        $file = $pluginDirectory . '/prompts/prompts_' . preg_replace('/[^a-z_]/', '', $language) . '.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) && ($data['version'] ?? null) === 1 ? $data : [];
    }

    /** @return list<string> */
    private static function fileLanguages(string $pluginDirectory): array
    {
        $languages = [];
        foreach ([...glob($pluginDirectory . '/prompts/prompts_*.json') ?: [], ...glob($pluginDirectory . '/lang/ilias_*.lang') ?: []] as $file) {
            if (preg_match('/(?:prompts|ilias)_([a-z_]+)\.(?:json|lang)$/', $file, $match)) {
                $languages[] = $match[1];
            }
        }
        return array_values(array_unique($languages));
    }

    /** @return array<string, string> key => text of a language file of the plugin */
    private static function languageFile(string $pluginDirectory, string $language): array
    {
        $texts = [];
        foreach (file($pluginDirectory . '/lang/ilias_' . $language . '.lang', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $parts = explode('#:#', $line, 2);
            if (count($parts) === 2) {
                $texts[$parts[0]] = str_replace('\n', "\n", $parts[1]);
            }
        }
        return $texts;
    }

    /**
     * A set (keyword => text) from a prompt file, completed by the defaults of the language file.
     *
     * @return array<string, string>
     */
    private static function fromFiles(array $data, array $lang): array
    {
        $set = [];
        foreach (ilLearningPageAssistantPlugin::PROMPT_FIELDS as $field) {
            if (in_array($field, self::CUSTOM_ONLY, true)) {
                $set[$field] = '';
            } elseif ($field === 'level_prompt') {
                $set[$field] = trim((string) ($data['level_prompt'] ?? $lang['default_level_prompt'] ?? ''));
            } else {
                $set[$field] = trim((string) ($data['prompts'][$field] ?? $lang['default_' . $field] ?? ''));
            }
        }

        $levels = [];
        foreach (is_array($data['levels'] ?? null) ? $data['levels'] : [] as $level) {
            if (is_string($level['name'] ?? null) && is_string($level['description'] ?? null)) {
                $levels[] = ['name' => trim($level['name']), 'description' => trim($level['description'])];
            }
        }
        if (!$levels) {
            foreach (ilLearningPageAssistantPlugin::DEFAULT_LEVEL_IDS as $id) {
                $levels[] = ['name' => $lang['level_default_' . $id . '_name'] ?? $id, 'description' => $lang['level_default_' . $id . '_prompt'] ?? ''];
            }
        }
        $set['levels'] = self::json($levels);

        $plans = is_array($data['page_plans'] ?? null) && $data['page_plans'] !== [] ? $data['page_plans']
            : [['key' => ilLearningPageAssistantPagePlans::STANDARD, 'title' => '', 'description' => '', 'prompt' => '', 'pattern' => '']];
        $set += self::plans($plans, $lang);
        foreach ($plans as $plan) {
            $key = ilLearningPageAssistantPagePlans::key($plan['key'] ?? null);
            if ($key !== '' && $key !== ilLearningPageAssistantPagePlans::STANDARD) {
                $set[ilLearningPageAssistantPagePlans::promptField($key)] = trim((string) ($plan['prompt'] ?? ''));
            }
        }

        $checks = is_array($data['page_checks'] ?? null) ? $data['page_checks'] : [];
        $set += self::checks($checks, [], $lang,
            static fn(string $key): string => trim((string) (array_column($checks, 'prompt', 'key')[$key] ?? '')));
        if (is_array($data['page_check_packages'] ?? null)) {
            $set['page_check_packages'] = self::json($data['page_check_packages']);
        }
        return $set;
    }

    /**
     * The set the administration of an installation used until now: what it stored, otherwise what the plugin fell
     * back to (prompt file, language file).
     *
     * @param array<string, string> $old
     * @param array<string, string> $files
     * @return array<string, string>
     */
    private static function fromOldSettings(array $old, array $files, array $lang): array
    {
        $stored = static function (string $keyword) use ($old): string {
            $value = $old[$keyword] ?? '';
            for ($part = 2; $part <= self::OLD_PARTS && ($old[$keyword . '__' . $part] ?? '') !== ''; $part++) {
                $value .= $old[$keyword . '__' . $part];
            }
            return trim($value);
        };
        $set = [];
        foreach (ilLearningPageAssistantPlugin::PROMPT_FIELDS as $field) {
            $value = $stored($field);
            $set[$field] = $value !== '' || in_array($field, self::CUSTOM_ONLY, true) ? $value : ($files[$field] ?? '');
        }

        $levels = [];
        if (($old['level_count'] ?? '') !== '') {
            for ($i = 0; $i < min((int) $old['level_count'], ilLearningPageAssistantPlugin::LEVEL_LIMIT); $i++) {
                $levels[] = ['name' => trim($old['level_name_' . $i] ?? ''), 'description' => trim($old['level_prompt_' . $i] ?? '')];
            }
        } elseif (trim($old['level_list'] ?? '') !== '') {
            foreach (preg_split('/\R/u', trim($old['level_list'])) ?: [] as $line) {
                [$name, $description] = array_map('trim', explode('|', $line, 2) + [1 => '']);
                $levels[] = ['name' => $name, 'description' => $description];
            }
        }
        $set['levels'] = $levels ? self::json(array_values(array_filter($levels, static fn(array $level): bool => $level['name'] !== '')))
            : $files['levels'];

        $meta = json_decode($stored('page_plans'), true);
        $plans = is_array($meta) && array_is_list($meta) && $meta !== []
            ? $meta : [['key' => ilLearningPageAssistantPagePlans::STANDARD, 'title' => '', 'description' => '', 'pattern' => '']];
        $set += self::plans($plans, $lang);
        foreach ($plans as $plan) {
            $key = ilLearningPageAssistantPagePlans::key($plan['key'] ?? null);
            if ($key !== '' && $key !== ilLearningPageAssistantPagePlans::STANDARD) {
                $set[ilLearningPageAssistantPagePlans::promptField($key)] = $stored(ilLearningPageAssistantPagePlans::promptField($key));
            }
        }

        $meta = json_decode($stored('page_checks'), true);
        $removed = json_decode($stored('page_checks_removed'), true);
        $set += self::checks(is_array($meta) && array_is_list($meta) ? $meta : [], is_array($removed) ? $removed : [], $lang,
            static fn(string $key): string => $stored(ilLearningPageAssistantChecks::promptField($key)));
        if ($stored('page_check_packages') !== '') {
            $set['page_check_packages'] = $stored('page_check_packages');
        }
        return $set;
    }

    /**
     * The page plans as stored by ilLearningPageAssistantPagePlans: names and purposes in "page_plans"; the standard
     * page plan with the name and purpose of the language file if it had none.
     *
     * @return array<string, string>
     */
    private static function plans(array $plans, array $lang): array
    {
        $meta = [];
        foreach ($plans as $plan) {
            $key = ilLearningPageAssistantPagePlans::key($plan['key'] ?? null);
            if ($key === '' || isset($meta[$key])) {
                continue;
            }
            $title = trim((string) ($plan['title'] ?? ''));
            $description = trim((string) ($plan['description'] ?? ''));
            if ($key === ilLearningPageAssistantPagePlans::STANDARD) {
                if ($title === '' || in_array($title, ['Arbeitsblatt (Standard)', 'Worksheet (standard)', 'Worksheet (Standard)'], true)) {
                    $title = $lang['page_plan_standard_title'] ?? '';
                }
                $description = $description !== '' ? $description : ($lang['page_plan_standard_description'] ?? '');
            }
            $meta[$key] = ['key' => $key, 'title' => $title, 'description' => $description,
                'pattern' => is_string($plan['pattern'] ?? null) ? $plan['pattern'] : ''];
        }
        return ['page_plans' => self::json(array_values($meta))];
    }

    /**
     * The checks as stored by ilLearningPageAssistantChecks: name, kind, category and switch of all entries in
     * "page_checks", the prompt of each in its own field. The plugin's own entries that were not stored yet are added
     * (unless deleted) with the name and prompt of the language file.
     *
     * @return array<string, string>
     */
    private static function checks(array $meta, array $removed, array $lang, Closure $prompt): array
    {
        $known = array_column($meta, 'key');
        foreach (ilLearningPageAssistantChecks::DEFAULTS as $key => $kind) {
            if (!in_array($key, $known, true) && !in_array($key, $removed, true)) {
                $meta[] = ['key' => $key, 'kind' => $kind, 'title' => '', 'category' => '', 'active' => true];
            }
        }
        $set = [];
        $entries = [];
        foreach ($meta as $entry) {
            $key = ilLearningPageAssistantChecks::key($entry['key'] ?? null);
            if ($key === '' || isset($entries[$key])) {
                continue;
            }
            $default = isset(ilLearningPageAssistantChecks::DEFAULTS[$key]);
            $kind = $default ? ilLearningPageAssistantChecks::DEFAULTS[$key] : ilLearningPageAssistantChecks::kind($entry['kind'] ?? null);
            $title = trim((string) ($entry['title'] ?? ''));
            $category = trim((string) ($entry['category'] ?? ''));
            $entries[$key] = [
                'key' => $key, 'kind' => $kind,
                'title' => $title !== '' || !$default ? $title : ($lang['default_page_check_' . $key . '_title'] ?? ''),
                'category' => $kind !== 'check' ? '' : ($category !== '' ? $category : ($lang['page_check_category_general'] ?? '')),
                'active' => ($entry['active'] ?? true) !== false,
            ];
            $text = $prompt($key);
            $set[ilLearningPageAssistantChecks::promptField($key)] = $text !== '' || !$default
                ? $text : trim($lang['default_page_check_' . $key . '_prompt'] ?? '');
        }
        $set['page_checks'] = self::json(array_values($entries));
        $set['page_checks_removed'] = self::json(array_values(array_diff(array_keys(ilLearningPageAssistantChecks::DEFAULTS), array_keys($entries))));
        return $set;
    }

    /** @return array<string, string> the settings of the plugin (module "xlpa", or "schab" of the first versions) */
    private static function oldSettings(ilDBInterface $db): array
    {
        $settings = [];
        foreach ([ilLearningPageAssistantPlugin::ID, ilLearningPageAssistantPlugin::LEGACY_ID] as $module) {
            $result = $db->query('SELECT keyword, value FROM settings WHERE module = ' . $db->quote($module, 'text'));
            while ($row = $db->fetchAssoc($result)) {
                $settings[(string) $row['keyword']] = (string) $row['value'];
            }
            if ($settings) {
                break;
            }
        }
        return $settings;
    }

    /**
     * The language the prompts of the installation were written in: a choice stored earlier; otherwise the language of
     * the prompt file that is no translation (the translations record the hash of their source as "source_sha256");
     * otherwise the system language, otherwise German.
     */
    private static function sourceLanguage(ilDBInterface $db, array $old, string $pluginDirectory): string
    {
        $normalize = static fn(mixed $language): string => (string) preg_replace('/[^a-z_]/', '', strtolower((string) $language));
        if ($normalize($old['prompt_source_language'] ?? '') !== '') {
            return $normalize($old['prompt_source_language']);
        }
        $originals = [];
        foreach (self::fileLanguages($pluginDirectory) as $language) {
            $data = self::bundle($pluginDirectory, $language);
            if ($data !== [] && !isset($data['source_sha256'])) {
                $originals[] = $language;
            }
        }
        if (count($originals) === 1) {
            return $originals[0];
        }
        $row = $db->fetchAssoc($db->query("SELECT value FROM settings WHERE module = 'common' AND keyword = 'language'"));
        return $normalize($row['value'] ?? '') !== '' ? $normalize($row['value']) : 'de';
    }

    private static function insert(ilDBInterface $db, string $language, string $keyword, string $value, string $status, string $sourceHash): void
    {
        $db->replace(ilLearningPageAssistantPromptStore::TABLE, [
            'lang' => ['text', $language],
            'keyword' => ['text', $keyword],
        ], [
            'value' => ['clob', ilLearningPageAssistantPlugin::storable($value)],
            'status' => ['text', $status],
            'source_hash' => ['text', $sourceHash],
            'updated' => ['integer', time()],
        ]);
    }

    private static function json(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
