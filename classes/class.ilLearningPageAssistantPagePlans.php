<?php

declare(strict_types=1);

/**
 * The page plans of the administration: prompts that tell the AI how to lay out the pages of a PDF as a learning
 * page, each for a kind of document (a worksheet with solutions, an information text, a test …). The first one, the
 * standard page plan, is the prompt "pdf_page_plan_prompt" of the tab Prompts; further page plans keep their prompt
 * in "page_plan_prompt_<key>". Name, purpose and pattern page of every page plan are stored together in "page_plans".
 *
 * Every page plan names the pattern page (ilLearningPageAssistantPattern) that shapes the pages made with it. Without
 * an explicit choice it is the worksheet pattern page ("Design Arbeitsblatt"). In the chat a page plan is called
 * "Aufbau" and a pattern page "Design", so that the two never share a name.
 *
 * The administration chooses one page plan for every import, or lets the AI pick the fitting one by the purposes
 * (AUTO). Every page plan goes into the prompt files (see ilLearningPageAssistantPromptBundle), so that a change can be
 * followed there as well.
 */
class ilLearningPageAssistantPagePlans
{
    /** The page plan every installation has: its prompt is the prompt "pdf_page_plan_prompt". */
    public const STANDARD = 'standard';

    /** The choice in which the AI picks the fitting page plan by the purposes. */
    public const AUTO = 'auto';

    /** Most page plans; their purposes go to the AI together when it picks one. */
    public const MAX = 8;

    public const TITLE_LIMIT = 120;
    public const DESCRIPTION_LIMIT = 1000;

    /** The prompt field of a page plan. */
    public static function promptField(string $key): string
    {
        return $key === self::STANDARD ? 'pdf_page_plan_prompt' : 'page_plan_prompt_' . $key;
    }

    /** A valid key of a page plan, or '' (keys are short so that the prompt fields fit the setting names). */
    public static function key(mixed $key): string
    {
        return is_string($key) && preg_match('/^(?:standard|p[0-9a-f]{10})$/D', $key) ? $key : '';
    }

    /**
     * All page plans, the standard page plan first, each with key, title, description and prompt.
     *
     * @return list<array{key: string, title: string, description: string, prompt: string, pattern: string}>
     */
    public static function all(): array
    {
        $meta = json_decode(ilLearningPageAssistantPlugin::storedPrompt('page_plans'), true);
        $meta = is_array($meta) && array_is_list($meta) ? $meta : [];
        $plans = [];
        $standard = ['key' => self::STANDARD, 'title' => '', 'description' => ''];
        foreach ($meta as $entry) {
            $key = self::key($entry['key'] ?? null);
            if ($key === self::STANDARD) {
                $standard = $entry;
            } elseif ($key !== '') {
                $plans[] = $entry;
            }
        }
        $result = [];
        foreach ([$standard, ...$plans] as $entry) {
            $key = (string) $entry['key'];
            $title = trim((string) ($entry['title'] ?? ''));
            // The earlier default name of the standard page plan shared the word "Arbeitsblatt" with the design; it
            // takes today's name of the language file ("Aufgabenblatt allgemein").
            if ($key === self::STANDARD && in_array($title, ['Arbeitsblatt (Standard)', 'Worksheet (standard)', 'Worksheet (Standard)'], true)) {
                $title = '';
            }
            $description = trim((string) ($entry['description'] ?? ''));
            $result[] = [
                'key' => $key,
                // The standard page plan has a name and purpose of the plugin until the administration gives others.
                'title' => $title !== '' || $key !== self::STANDARD ? $title : ilLearningPageAssistantPlugin::text('page_plan_standard_title'),
                'description' => $description !== '' || $key !== self::STANDARD
                    ? $description : ilLearningPageAssistantPlugin::text('page_plan_standard_description'),
                'prompt' => $key === self::STANDARD
                    ? ilLearningPageAssistantPlugin::prompt('pdf_page_plan_prompt')
                    : trim(ilLearningPageAssistantPlugin::storedPrompt(self::promptField($key))),
                // The pattern page chosen for this page plan in the administration; '' means the worksheet.
                'pattern' => is_string($entry['pattern'] ?? null) ? $entry['pattern'] : '',
            ];
        }
        return array_slice($result, 0, self::MAX);
    }

    /** The page plan with a key, or null. */
    public static function get(string $key): ?array
    {
        foreach (self::all() as $plan) {
            if ($plan['key'] === $key) {
                return $plan;
            }
        }
        return null;
    }

    /**
     * Stores name, purpose and prompt of a page plan; a new one gets a key of its own. Returns the key.
     * The prompt of the standard page plan is stored empty while it equals the default, so that it keeps following
     * the prompt files of the plugin.
     */
    public static function save(string $key, string $title, string $description, string $prompt, ?string $pattern = null): string
    {
        $plans = self::all();
        if ($key === '') {
            if (count($plans) >= self::MAX) {
                throw new RuntimeException('Too many page plans');
            }
            $key = 'p' . bin2hex(random_bytes(5));
            $plans[] = ['key' => $key, 'title' => '', 'description' => '', 'prompt' => '', 'pattern' => ''];
        } elseif (self::get($key) === null) {
            throw new RuntimeException('Unknown page plan: ' . $key);
        }
        $prompt = trim($prompt);
        if ($key === self::STANDARD && $prompt === ilLearningPageAssistantPlugin::defaultPrompt('pdf_page_plan_prompt')) {
            $prompt = '';
        }
        ilLearningPageAssistantPlugin::storePrompt(self::promptField($key), $prompt);
        foreach ($plans as &$plan) {
            if ($plan['key'] === $key) {
                $plan['title'] = mb_substr(trim($title), 0, self::TITLE_LIMIT);
                $plan['description'] = mb_substr(trim($description), 0, self::DESCRIPTION_LIMIT);
                // null keeps the pattern page as it is (a save without the field).
                if ($pattern !== null) {
                    $plan['pattern'] = ilLearningPageAssistantPattern::get($pattern) !== null ? $pattern : '';
                }
            }
        }
        unset($plan);
        self::storeMeta($plans);
        return $key;
    }

    /** Deletes a page plan; the standard page plan stays. */
    public static function delete(string $key): bool
    {
        if ($key === self::STANDARD || self::get($key) === null) {
            return false;
        }
        ilLearningPageAssistantPlugin::storePrompt(self::promptField($key), '');
        self::storeMeta(array_values(array_filter(self::all(), static fn(array $plan): bool => $plan['key'] !== $key)));
        return true;
    }

    /** Name and purpose of all page plans in one setting (stored in parts if long). */
    private static function storeMeta(array $plans): void
    {
        ilLearningPageAssistantPlugin::storePrompt('page_plans', (string) json_encode(array_map(
            static fn(array $plan): array => ['key' => $plan['key'], 'title' => $plan['title'], 'description' => $plan['description'],
                'pattern' => (string) ($plan['pattern'] ?? '')],
            $plans
        ), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** The choice of the administration: the key of a page plan, or AUTO (only with more than one page plan). */
    public static function active(): string
    {
        $key = (string) ilLearningPageAssistantPlugin::settings()->get('page_plan_active', self::STANDARD);
        if ($key === self::AUTO) {
            return count(self::all()) > 1 ? self::AUTO : self::STANDARD;
        }
        return self::get($key) !== null ? $key : self::STANDARD;
    }

    public static function setActive(string $key): void
    {
        ilLearningPageAssistantPlugin::settings()->set('page_plan_active',
            $key === self::AUTO || self::get($key) !== null ? $key : self::STANDARD);
    }

    /**
     * The instructions of the page plan request for a page plan: the prompts of the workflow "pdf_page_plan" with the
     * prompt of this page plan in place of the standard one.
     */
    public static function instructions(string $key): string
    {
        $plan = self::get($key) ?? self::get(self::STANDARD);
        // Every page plan also gets the prompt for worksheets that are mainly one picture with questions
        // ("picture_sheet_prompt"), so that the very first AI step already treats them as such.
        $pictureSheet = "\n" . ilLearningPageAssistantPlugin::prompt('picture_sheet_prompt');
        if ($plan['key'] === self::STANDARD) {
            return ilLearningPageAssistantPlugin::workflowPrompt('pdf_page_plan') . $pictureSheet;
        }
        // The history records the prompt of this page plan in the version that applied.
        ilLearningPageAssistantTrace::prompt(self::promptField($plan['key']), $plan['prompt']);
        return ilLearningPageAssistantPlugin::workflowPrompt('pdf_page_plan', ['pdf_page_plan_prompt' => $plan['prompt']]) . $pictureSheet;
    }

    /** The page plans for the AI that picks one: key, name and purpose of each (labels are language variables). */
    public static function choiceList(): string
    {
        return implode("\n", array_map(static fn(array $plan): string
            => ilLearningPageAssistantPlugin::text('ai_label_page_plan', $plan['key'], $plan['title'], $plan['description']), self::all()));
    }

    /** Page plans for the prompt files: name, purpose and own prompt of each (the standard prompt is under "prompts"). */
    public static function exportData(): array
    {
        return array_map(static fn(array $plan): array => [
            'key' => $plan['key'], 'title' => $plan['title'], 'description' => $plan['description'],
            'prompt' => $plan['key'] === self::STANDARD ? '' : $plan['prompt'],
            'pattern' => $plan['pattern'],
        ], self::all());
    }

    /** Whether the page plans of a prompt file can be taken over (checked before anything of the file is applied). */
    public static function validData(mixed $plans, int $promptLimit): bool
    {
        if (!is_array($plans) || !array_is_list($plans) || count($plans) > self::MAX) {
            return false;
        }
        foreach ($plans as $plan) {
            if (!is_array($plan) || self::key($plan['key'] ?? null) === ''
                || !is_string($plan['title'] ?? null) || mb_strlen($plan['title']) > self::TITLE_LIMIT
                || !is_string($plan['description'] ?? null) || mb_strlen($plan['description']) > self::DESCRIPTION_LIMIT
                || !is_string($plan['prompt'] ?? null) || mb_strlen($plan['prompt']) > $promptLimit
                || ($plan['key'] !== self::STANDARD && trim($plan['prompt']) === '')
                // Older prompt files have no pattern page per page plan.
                || (isset($plan['pattern']) && (!is_string($plan['pattern']) || mb_strlen($plan['pattern']) > 40))) {
                return false;
            }
        }
        return true;
    }

    /**
     * Takes over the page plans of a prompt file (see validData()) with their keys, so that the choice of the file
     * applies as well. Page plans that the file does not have are removed; the prompt of the standard page plan
     * comes with the prompts of the file.
     */
    public static function importData(array $plans): void
    {
        $keys = array_column($plans, 'key');
        foreach (self::all() as $plan) {
            if ($plan['key'] !== self::STANDARD && !in_array($plan['key'], $keys, true)) {
                ilLearningPageAssistantPlugin::storePrompt(self::promptField($plan['key']), '');
            }
        }
        $meta = [];
        foreach ($plans as $plan) {
            if ($plan['key'] !== self::STANDARD) {
                ilLearningPageAssistantPlugin::storePrompt(self::promptField($plan['key']), trim($plan['prompt']));
            }
            $meta[] = ['key' => $plan['key'], 'title' => trim($plan['title']), 'description' => trim($plan['description']),
                'pattern' => (string) ($plan['pattern'] ?? '')];
        }
        self::storeMeta($meta);
    }
}
