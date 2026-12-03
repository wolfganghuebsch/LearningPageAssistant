<?php

declare(strict_types=1);

/**
 * The checks of the button "Check" in the chat: small prompts, each for one kind of small error that is plain to see
 * (spelling, punctuation and print remnants, brackets without partner …). In the chat the teacher ticks which checks
 * run; the AI may then only propose small replacements of exact text (see ilLearningPageAssistantChatGUI::checkPage()),
 * which the teacher sees as a draft before saving.
 *
 * Every check has a name, a category (the chat groups the checks by it; "General" comes first and is meant for checks
 * that every page needs), a prompt and a switch. Name, category and switch of all checks are stored together in the
 * setting "page_checks", the prompt of each check in "page_check_prompt_<key>". The plugin brings three checks of the
 * category "General" (DEFAULT_KEYS); their names and prompts are language variables until the administration changes
 * them. The general rules of every check (what a replacement may be, the answer format) are the prompt
 * "page_check_prompt" of the tab Prompts.
 */
class ilLearningPageAssistantChecks
{
    /** The checks the plugin brings; their texts are the language variables default_page_check_<key>_*. */
    public const DEFAULT_KEYS = ['spelling', 'punctuation', 'pairs'];

    /** Most checks: all of them are listed in the chat. */
    public const MAX = 20;

    public const TITLE_LIMIT = 120;
    public const CATEGORY_LIMIT = 60;

    /** The prompt field of a check. */
    public static function promptField(string $key): string
    {
        return 'page_check_prompt_' . $key;
    }

    /** A valid key of a check, or '' (keys are short so that the prompt fields fit the setting names). */
    public static function key(mixed $key): string
    {
        return is_string($key) && (in_array($key, self::DEFAULT_KEYS, true) || preg_match('/^c[0-9a-f]{10}$/D', $key)) ? $key : '';
    }

    /** The category of the plugin's own checks, in the language of the user. */
    public static function generalCategory(): string
    {
        return ilLearningPageAssistantPlugin::text('page_check_category_general');
    }

    /**
     * All checks in their order, each with key, title, category, prompt and whether it is offered in the chat.
     * Without stored checks the plugin's own checks apply.
     *
     * @return list<array{key: string, title: string, category: string, prompt: string, active: bool}>
     */
    public static function all(): array
    {
        $stored = trim(ilLearningPageAssistantPlugin::storedPrompt('page_checks'));
        $meta = $stored !== '' ? json_decode($stored, true) : null;
        if (!is_array($meta) || !array_is_list($meta)) {
            $meta = array_map(static fn(string $key): array => ['key' => $key, 'title' => '', 'category' => '', 'active' => true],
                self::DEFAULT_KEYS);
        }
        $result = [];
        foreach ($meta as $entry) {
            $key = self::key($entry['key'] ?? null);
            if ($key === '' || isset($result[$key])) {
                continue;
            }
            $isDefault = in_array($key, self::DEFAULT_KEYS, true);
            $title = trim((string) ($entry['title'] ?? ''));
            $category = trim((string) ($entry['category'] ?? ''));
            $prompt = trim(ilLearningPageAssistantPlugin::storedPrompt(self::promptField($key)));
            $result[$key] = [
                'key' => $key,
                // The plugin's own checks keep their names and prompts of the plugin until the administration changes them.
                'title' => $title !== '' || !$isDefault ? $title : ilLearningPageAssistantPlugin::text('default_page_check_' . $key . '_title'),
                'category' => $category !== '' ? $category : self::generalCategory(),
                'prompt' => $prompt !== '' || !$isDefault ? $prompt
                    : str_replace('\n', "\n", ilLearningPageAssistantPlugin::text('default_page_check_' . $key . '_prompt')),
                'active' => ($entry['active'] ?? true) !== false,
            ];
        }
        return array_slice(array_values($result), 0, self::MAX);
    }

    /** The check with a key, or null. */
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
     * The checks offered in the chat (only active ones with a prompt), grouped for the list: the category "General"
     * first, the others in the order of their first check.
     *
     * @return list<array{key: string, title: string, category: string}>
     */
    public static function offered(): array
    {
        $checks = array_values(array_filter(self::all(), static fn(array $check): bool => $check['active'] && $check['prompt'] !== ''));
        $general = mb_strtolower(self::generalCategory());
        usort($checks, static fn(array $a, array $b): int
            => (mb_strtolower($b['category']) === $general) <=> (mb_strtolower($a['category']) === $general));
        $order = [];
        foreach ($checks as $check) {
            $order[mb_strtolower($check['category'])] ??= count($order);
        }
        usort($checks, static fn(array $a, array $b): int => $order[mb_strtolower($a['category'])] <=> $order[mb_strtolower($b['category'])]);
        return array_map(static fn(array $check): array => ['key' => $check['key'], 'title' => $check['title'], 'category' => $check['category']], $checks);
    }

    /**
     * Stores name, category, switch and prompt of a check; a new one gets a key of its own. Returns the key.
     * The prompt of one of the plugin's own checks is stored empty while it equals the default, so that it keeps
     * following the language of the user.
     */
    public static function save(string $key, string $title, string $category, string $prompt, bool $active): string
    {
        $checks = self::all();
        if ($key === '') {
            if (count($checks) >= self::MAX) {
                throw new RuntimeException('Too many checks');
            }
            $key = 'c' . bin2hex(random_bytes(5));
            $checks[] = ['key' => $key, 'title' => '', 'category' => '', 'prompt' => '', 'active' => true];
        } elseif (self::get($key) === null) {
            throw new RuntimeException('Unknown check: ' . $key);
        }
        $prompt = trim($prompt);
        $isDefault = in_array($key, self::DEFAULT_KEYS, true);
        if ($isDefault && $prompt === str_replace('\n', "\n", ilLearningPageAssistantPlugin::text('default_page_check_' . $key . '_prompt'))) {
            $prompt = '';
        }
        ilLearningPageAssistantPlugin::storePrompt(self::promptField($key), $prompt);
        foreach ($checks as &$check) {
            if ($check['key'] === $key) {
                $title = mb_substr(trim($title), 0, self::TITLE_LIMIT);
                $category = mb_substr(trim($category), 0, self::CATEGORY_LIMIT);
                // A name or category equal to the plugin's own stays empty, so that it follows the language of the user.
                $check['title'] = $isDefault && $title === ilLearningPageAssistantPlugin::text('default_page_check_' . $key . '_title') ? '' : $title;
                $check['category'] = $category === self::generalCategory() ? '' : $category;
                $check['active'] = $active;
            } elseif ($check['category'] === self::generalCategory()) {
                $check['category'] = '';
            }
        }
        unset($check);
        self::storeMeta($checks, $key);
        return $key;
    }

    /** Deletes a check (the plugin's own ones too; switching off keeps them). */
    public static function delete(string $key): bool
    {
        if (self::get($key) === null) {
            return false;
        }
        ilLearningPageAssistantPlugin::storePrompt(self::promptField($key), '');
        self::storeMeta(array_values(array_filter(self::all(), static fn(array $check): bool => $check['key'] !== $key)));
        return true;
    }

    /**
     * Name, category and switch of all checks in one setting. Names of the plugin's own checks that equal the
     * plugin's text are stored empty ($keepKey: the check whose fields were just prepared by save()).
     */
    private static function storeMeta(array $checks, string $keepKey = ''): void
    {
        ilLearningPageAssistantPlugin::storePrompt('page_checks', (string) json_encode(array_map(static function (array $check) use ($keepKey): array {
            $title = $check['title'];
            $category = $check['category'];
            if ($check['key'] !== $keepKey) {
                if (in_array($check['key'], self::DEFAULT_KEYS, true)
                    && $title === ilLearningPageAssistantPlugin::text('default_page_check_' . $check['key'] . '_title')) {
                    $title = '';
                }
                if ($category === self::generalCategory()) {
                    $category = '';
                }
            }
            return ['key' => $check['key'], 'title' => $title, 'category' => $category, 'active' => (bool) $check['active']];
        }, $checks), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * The instructions for the chosen checks: the general rules (prompt "page_check_prompt"), then every chosen check
     * with its key, name and prompt (the label is the language variable ai_label_page_check). Unknown or switched off
     * checks are left out; returns '' if none remains.
     */
    public static function instructions(array $keys): string
    {
        $chosen = [];
        foreach (self::all() as $check) {
            if (in_array($check['key'], $keys, true) && $check['active'] && $check['prompt'] !== '') {
                // The history records the prompt of each check in the version that applied.
                ilLearningPageAssistantTrace::prompt(self::promptField($check['key']), $check['prompt']);
                $chosen[] = ilLearningPageAssistantPlugin::text('ai_label_page_check', $check['key'], $check['title']) . "\n" . $check['prompt'];
            }
        }
        return $chosen ? ilLearningPageAssistantPlugin::prompt('page_check_prompt') . "\n\n" . implode("\n\n", $chosen) : '';
    }

    /** Checks for the prompt files: key, name, category, switch and prompt of each. */
    public static function exportData(): array
    {
        return array_map(static fn(array $check): array => [
            'key' => $check['key'], 'title' => $check['title'], 'category' => $check['category'],
            'active' => $check['active'], 'prompt' => $check['prompt'],
        ], self::all());
    }

    /** Whether the checks of a prompt file can be taken over (checked before anything of the file is applied). */
    public static function validData(mixed $checks, int $promptLimit): bool
    {
        if (!is_array($checks) || !array_is_list($checks) || count($checks) > self::MAX) {
            return false;
        }
        foreach ($checks as $check) {
            if (!is_array($check) || self::key($check['key'] ?? null) === ''
                || !is_string($check['title'] ?? null) || mb_strlen($check['title']) > self::TITLE_LIMIT
                || !is_string($check['category'] ?? null) || mb_strlen($check['category']) > self::CATEGORY_LIMIT
                || !is_bool($check['active'] ?? null)
                || !is_string($check['prompt'] ?? null) || mb_strlen($check['prompt']) > $promptLimit) {
                return false;
            }
        }
        return true;
    }

    /** Takes over the checks of a prompt file (see validData()) with their keys; checks the file does not have are removed. */
    public static function importData(array $checks): void
    {
        $keys = array_column($checks, 'key');
        foreach (self::all() as $check) {
            if (!in_array($check['key'], $keys, true)) {
                ilLearningPageAssistantPlugin::storePrompt(self::promptField($check['key']), '');
            }
        }
        foreach ($checks as $check) {
            ilLearningPageAssistantPlugin::storePrompt(self::promptField($check['key']), trim($check['prompt']));
        }
        // Stored as given; save() later stores texts equal to the plugin's own empty again.
        ilLearningPageAssistantPlugin::storePrompt('page_checks', (string) json_encode(array_map(static fn(array $check): array => [
            'key' => $check['key'], 'title' => trim($check['title']), 'category' => trim($check['category']), 'active' => $check['active'],
        ], $checks), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
