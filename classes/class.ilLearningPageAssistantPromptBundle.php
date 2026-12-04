<?php

declare(strict_types=1);

/**
 * Exports the prompt sets of the database as the prompt files of the repository.
 *
 * The prompts live in the database, one set per language (ilLearningPageAssistantPromptStore). Each time the
 * administration changes a set, this class writes every set as "prompts_<language>.json" into the data directory of
 * ILIAS (BUNDLE_DIRECTORY). The pre-push hook of the repository (.githooks/pre-push) copies the files into the folder
 * "prompts" of the plugin, so that the prompts can be followed and shared on GitHub. The plugin does not read these
 * files while it works; an empty installation is filled from them once (ilLearningPageAssistantPromptSeed).
 *
 * Nothing is translated here: translations are made in the database, while users work or by the button of the
 * administration.
 */
final class ilLearningPageAssistantPromptBundle
{
    /** Directory below the ILIAS data directory where the prompt files are written. */
    public const BUNDLE_DIRECTORY = 'xlpa_prompt_bundle';

    /** Path of the prompt file of a language in the data directory. */
    public static function file(string $language): string
    {
        return rtrim(ilFileUtils::getDataDir(), '/') . '/' . self::BUNDLE_DIRECTORY . '/prompts_'
            . preg_replace('/[^a-z_]/', '', strtolower($language)) . '.json';
    }

    /**
     * Writes the prompt file of every language that has a set. Failures never stop the saving in the administration:
     * they are logged and returned as a message for the administrator, or null if all files were written.
     */
    public static function update(): ?string
    {
        $current = ilLearningPageAssistantPromptStore::language();
        try {
            foreach (ilLearningPageAssistantPromptStore::languages() as $language) {
                ilLearningPageAssistantPromptStore::useLanguage($language);
                $data = ilLearningPageAssistantConfigGUI::promptData();
                // Which texts of this set are automatic translations not yet checked, or outdated.
                $states = [];
                foreach (ilLearningPageAssistantPromptStore::keywords($language) as $keyword) {
                    $status = ilLearningPageAssistantPromptStore::status($keyword, $language);
                    if ($status !== ilLearningPageAssistantPromptStore::STATUS_MANUAL) {
                        $states[$keyword] = $status;
                    }
                }
                $data['language'] = $language;
                $data['source_language'] = ilLearningPageAssistantPromptStore::sourceLanguage();
                $data['states'] = $states;
                self::write(self::file($language), json_encode($data,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            }
            ilLearningPageAssistantLog::info('Prompt files written: ' . implode(', ', ilLearningPageAssistantPromptStore::languages()));
            return null;
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('The prompt files could not be written: ' . $error::class . ': ' . $error->getMessage());
            return ilLearningPageAssistantPlugin::text('prompt_bundle_failed_general', $error->getMessage());
        } finally {
            ilLearningPageAssistantPromptStore::useLanguage($current);
        }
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
