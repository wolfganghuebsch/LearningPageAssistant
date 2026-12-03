<?php

declare(strict_types=1);

/**
 * Writes the prompt set of the administration as the prompt files that are bundled with the plugin.
 *
 * The prompts are developed centrally in the administration of one ILIAS installation. Each time they are saved there,
 * this class writes them as "prompts_<source language>.json" and a translation as "prompts_<target language>.json"
 * into the data directory of ILIAS (BUNDLE_DIRECTORY). The pre-push hook of the repository (.githooks/pre-push) copies
 * both files into the folder "prompts" of the plugin, where the plugin reads them as defaults that follow the language
 * of each user (see ilLearningPageAssistantPlugin::bundledPrompts()).
 *
 * The translation is incremental: the target file remembers a hash of each source text, and only new or changed texts
 * are sent to the AI service, with the configured prompt "prompt_translation_prompt". The target file records the
 * SHA-256 of the source file it belongs to ("source_sha256"); the pre-push hook refuses files that do not match.
 */
final class ilLearningPageAssistantPromptBundle
{
    /** Directory below the ILIAS data directory where the prompt files are written. */
    public const BUNDLE_DIRECTORY = 'xlpa_prompt_bundle';

    /** Language the prompts are translated into. */
    public const TARGET_LANGUAGE = 'en';

    /** Texts sent to the AI service per request, so that one answer stays well within the output limit. */
    private const BATCH_SIZE = 12;

    /** Path of the prompt file of a language in the data directory. */
    public static function file(string $language): string
    {
        return rtrim(ilFileUtils::getDataDir(), '/') . '/' . self::BUNDLE_DIRECTORY . '/prompts_'
            . preg_replace('/[^a-z_]/', '', strtolower($language)) . '.json';
    }

    /**
     * Writes the source file in the language of the saving administrator and, if that is not the target language,
     * updates the translation. Failures never stop the saving in the administration: they are logged and returned as
     * a message for the administrator (a language variable text), or null if both files were written.
     */
    public static function update(): ?string
    {
        global $DIC;
        try {
            $source = (string) $DIC->language()->getLangKey();
            $data = ilLearningPageAssistantConfigGUI::promptData();
            $sourceJson = self::encode($data);
            self::write(self::file($source), $sourceJson);
            ilLearningPageAssistantLog::info('Prompt file written: ' . self::file($source));
            if ($source !== self::TARGET_LANGUAGE) {
                $count = self::translate($data, hash('sha256', $sourceJson), $source);
                ilLearningPageAssistantLog::info(sprintf('Prompt translation %s -> %s written: %d texts newly translated',
                    $source, self::TARGET_LANGUAGE, $count));
            }
            return null;
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('The prompt files could not be updated: '
                . $error::class . ': ' . $error->getMessage());
            // Messages of this class are texts for the administrator; anything else is reported in general terms.
            return $error instanceof ilLearningPageAssistantPromptBundleException
                ? $error->getMessage() : ilLearningPageAssistantPlugin::text('prompt_bundle_failed_general', $error->getMessage());
        }
    }

    /**
     * Writes the target file: every text of the source set translated, reusing unchanged translations of the last run.
     * Returns the number of texts that were sent to the AI service.
     */
    private static function translate(array $data, string $sourceHash, string $source): int
    {
        $previous = is_file(self::file(self::TARGET_LANGUAGE))
            ? json_decode((string) file_get_contents(self::file(self::TARGET_LANGUAGE)), true) : null;
        $cache = is_array($previous['translations'] ?? null) ? $previous['translations'] : [];

        // All texts of the set by a stable id, e.g. "prompts.audit_prompt" or "school_prompts.2.title".
        $texts = [];
        foreach ($data['prompts'] as $field => $text) {
            $texts['prompts.' . $field] = $text;
        }
        $texts['level_prompt'] = $data['level_prompt'];
        foreach ($data['levels'] as $index => $level) {
            $texts['levels.' . $index . '.name'] = $level['name'];
            $texts['levels.' . $index . '.description'] = $level['description'];
        }
        foreach ($data['school_prompts'] as $index => $document) {
            foreach (['title', 'prompt', 'checklist'] as $key) {
                $texts['school_prompts.' . $index . '.' . $key] = $document[$key];
            }
        }
        foreach ($data['page_plans'] ?? [] as $index => $plan) {
            foreach (['title', 'description', 'prompt'] as $key) {
                $texts['page_plans.' . $index . '.' . $key] = $plan[$key];
            }
        }
        // The checks of the button "Check" in the chat: name, category and prompt.
        foreach ($data['page_checks'] ?? [] as $index => $check) {
            foreach (['title', 'category', 'prompt'] as $key) {
                $texts['page_checks.' . $index . '.' . $key] = $check[$key];
            }
        }

        // Only new or changed texts go to the AI service; a translation is kept by the hash of its source text.
        $translated = [];
        $pending = [];
        foreach ($texts as $id => $text) {
            $hash = hash('sha256', $text);
            if (trim($text) === '') {
                $translated[$id] = $text;
            } elseif (($cache[$hash] ?? null) !== null) {
                $translated[$id] = $cache[$hash];
            } else {
                $pending[$id] = $text;
            }
        }
        foreach (array_chunk($pending, self::BATCH_SIZE, true) as $batch) {
            $answer = self::request($batch, $source);
            foreach ($batch as $id => $text) {
                if (!is_string($answer[$id] ?? null) || trim($answer[$id]) === '') {
                    throw new ilLearningPageAssistantPromptBundleException(
                        ilLearningPageAssistantPlugin::text('prompt_bundle_translation_incomplete', $id));
                }
                $translated[$id] = trim($answer[$id]);
            }
        }

        // The same structure as the source set, with the translated texts.
        $target = $data;
        foreach ($data['prompts'] as $field => $text) {
            $target['prompts'][$field] = $translated['prompts.' . $field];
        }
        $target['level_prompt'] = $translated['level_prompt'];
        foreach ($data['levels'] as $index => $level) {
            $target['levels'][$index] = ['name' => $translated['levels.' . $index . '.name'],
                'description' => $translated['levels.' . $index . '.description']];
        }
        foreach ($data['page_plans'] ?? [] as $index => $plan) {
            foreach (['title', 'description', 'prompt'] as $key) {
                $target['page_plans'][$index][$key] = $translated['page_plans.' . $index . '.' . $key];
            }
        }
        foreach ($data['page_checks'] ?? [] as $index => $check) {
            foreach (['title', 'category', 'prompt'] as $key) {
                $target['page_checks'][$index][$key] = $translated['page_checks.' . $index . '.' . $key];
            }
        }
        $titles = [];
        foreach ($data['school_prompts'] as $index => $document) {
            foreach (['title', 'prompt', 'checklist'] as $key) {
                $target['school_prompts'][$index][$key] = $translated['school_prompts.' . $index . '.' . $key];
            }
            $titles[$document['title']] = $target['school_prompts'][$index]['title'];
        }
        // Assignments name school prompts by title, so they follow the translated titles.
        foreach ($data['assignments'] as $key => $fields) {
            foreach (is_array($fields) ? $fields : [] as $position => $field) {
                if (is_array($field) && isset($titles[$field['school'] ?? ''])) {
                    $target['assignments'][$key][$position] = ['school' => $titles[$field['school']]];
                }
            }
        }

        $newCache = [];
        foreach ($texts as $id => $text) {
            if (trim($text) !== '') {
                $newCache[hash('sha256', $text)] = $translated[$id];
            }
        }
        $target['source_sha256'] = $sourceHash;
        $target['translations'] = $newCache;
        self::write(self::file(self::TARGET_LANGUAGE), self::encode($target));
        return count($pending);
    }

    /**
     * Sends texts to the configured AI service for translation and returns the answer object (id => translation).
     *
     * @param array<string, string> $texts
     * @return array<string, mixed>
     */
    private static function request(array $texts, string $source): array
    {
        $key = ilLearningPageAssistantCredential::load();
        if ($key === null) {
            throw new ilLearningPageAssistantPromptBundleException(ilLearningPageAssistantPlugin::text('ai_key_missing'));
        }
        $instructions = str_replace(['{source}', '{target}'], [$source, self::TARGET_LANGUAGE],
            ilLearningPageAssistantPlugin::prompt('prompt_translation_prompt'));
        $input = ilLearningPageAssistantPlugin::JSON_MODE_MARKER . "\n" . json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        @set_time_limit(240);
        // ilLearningPageAssistantAi translates the request for the provider of the active connection.
        $result = ilLearningPageAssistantAi::send(['model' => ilLearningPageAssistantPlugin::aiModel(), 'instructions' => $instructions,
            'input' => $input, 'store' => false, 'max_output_tokens' => 32000, 'text' => ['format' => ['type' => 'json_object']]], 180, null, $key);
        $status = $result['status'];
        if ($result['raw'] === null || $status < 200 || $status >= 300) {
            // The same messages as in the chat, so that the administrator knows what to do.
            throw new ilLearningPageAssistantPromptBundleException(ilLearningPageAssistantPlugin::text($result['curl_error'] === CURLE_OPERATION_TIMEDOUT
                ? 'ai_request_timeout'
                : match ($status) {
                    0 => 'ai_service_unreachable',
                    401, 403 => 'ai_credentials_rejected',
                    429, 529 => 'ai_quota_reached',
                    500, 502, 503, 504 => 'ai_service_temporarily_unavailable',
                    default => 'ai_request_failed',
                }) . ' (HTTP ' . $status . ($result['error_code'] !== '' ? ', ' . $result['error_code'] : '') . ')');
        }
        $answer = json_decode($result['text'], true);
        if (!is_array($answer)) {
            throw new ilLearningPageAssistantPromptBundleException(ilLearningPageAssistantPlugin::text('ai_text_reply_missing'));
        }
        return $answer;
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /** Writes a file atomically, so that the pre-push hook never copies a half-written file. */
    private static function write(string $file, string $content): void
    {
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0775, true) && !is_dir(dirname($file))) {
            throw new RuntimeException('Could not create ' . dirname($file));
        }
        $temporary = $file . '.tmp';
        if (file_put_contents($temporary, $content) === false || !rename($temporary, $file)) {
            throw new RuntimeException('Could not write ' . $file);
        }
    }
}

/** A failure of the prompt files whose message is a text for the administrator. */
final class ilLearningPageAssistantPromptBundleException extends RuntimeException
{
}
