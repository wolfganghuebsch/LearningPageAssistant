<?php

declare(strict_types=1);

/**
 * Named prompts. Each entry has a name, a prompt and optionally a document such as a guideline or a list of
 * operators, from which the AI derives a checklist once. The administration provides entries for everybody
 * (usr_id 0), every teacher can add own ones or copy those of the school. An entry is offered under the buttons
 * it is assigned to; only its prompt and checklist are sent with an optimization.
 */
final class ilLearningPageAssistantDocuments
{
    private const TABLE = 'xlpa_docs';
    private const WORKSHEET_PATTERN_ENTRY = 'worksheet_pattern_school_entry';
    private const WORKSHEET_FILL_ENTRY = 'worksheet_fill_school_entry';
    private const MULTI_UPLOAD_ENTRY = 'multi_upload_school_entry';
    private const SYSTEM_PROMPTS = [
        self::WORKSHEET_PATTERN_ENTRY => ['worksheet_pattern_school', 'colleague'],
        self::WORKSHEET_FILL_ENTRY => ['worksheet_fill_school', 'colleague'],
        // "Mehrere Uploads zu einer Seite ordnen", to be ticked under "Individuell optimieren".
        self::MULTI_UPLOAD_ENTRY => ['multi_upload_school', 'colleague'],
        // "Sprache gendern", to be ticked under "Individuell optimieren" (Schulische Vorgaben).
        'gender_language_school_entry' => ['gender_language_school', 'colleague'],
        'learner_review_light_entry' => ['learner_review_light', 'learner'],
        'learner_review_deep_entry' => ['learner_review_deep', 'learner'],
        // "Motivierende Elemente einfügen": complements "Überleitungen und persönliche Ansprache" (school_transitions_).
        'learner_motivation_entry' => ['learner_motivation', 'learner'],
    ];
    public const MAX_FILE = 8 * 1024 * 1024;
    private const MAX_TEXT = 400000;
    public const MAX_CHECKLIST = 12000;
    public const MAX_PER_OWNER = 30;
    /** The buttons of the workspace and the building blocks under "make interactive"; named prompts can be assigned to each. */
    public const BUTTONS = ['own', 'colleague', 'learner', 'interactive', 'block_selftest', 'block_quiz', 'block_tasks', 'block_imagemap', 'block_hints', 'block_challenge', 'block_flashcards', 'block_glossary', 'block_starter', 'block_checklist'];
    public const MAX_PROMPT = 4000;


    /**
     * Whether the table exists; it is created here if the plugin update that normally creates it has not run yet.
     * The update step checks for the table and then leaves it alone.
     */
    public static function available(): bool
    {
        global $DIC;
        $db = $DIC->database();
        if ($db->tableExists(self::TABLE)) {
            self::ensureColumns();
            return true;
        }
        try {
            $db->createTable(self::TABLE, [
                'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
                'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'title' => ['type' => 'text', 'length' => 200, 'notnull' => true],
                'source_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
                'source_text' => ['type' => 'clob', 'notnull' => false],
                'checklist' => ['type' => 'clob', 'notnull' => false],
                'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
            ]);
            $db->addPrimaryKey(self::TABLE, ['id']);
            $db->createSequence(self::TABLE);
            $db->addIndex(self::TABLE, ['usr_id'], 'i1');
            self::ensureColumns();
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('Learning Page Assistant: creating ' . self::TABLE . ' failed: ' . $error->getMessage());
        }
        return $db->tableExists(self::TABLE);
    }

    /** Columns added in a later version; also added here if the plugin update has not run yet. */
    private static function ensureColumns(): void
    {
        global $DIC;
        $db = $DIC->database();
        try {
            if (!$db->tableColumnExists(self::TABLE, 'prompt')) {
                $db->addTableColumn(self::TABLE, 'prompt', ['type' => 'clob', 'notnull' => false]);
            }
            if (!$db->tableColumnExists(self::TABLE, 'origin_id')) {
                $db->addTableColumn(self::TABLE, 'origin_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
            }
            if (!$db->tableColumnExists(self::TABLE, 'buttons')) {
                $db->addTableColumn(self::TABLE, 'buttons', ['type' => 'text', 'length' => 400, 'notnull' => false]);
                ilLearningPageAssistantPlugin::settings()->set('docs_buttons_width', '400');
            } elseif (ilLearningPageAssistantPlugin::settings()->get('docs_buttons_width', '') !== '400') {
                // The building blocks need more room than the four buttons of the first version.
                $db->modifyTableColumn(self::TABLE, 'buttons', ['type' => 'text', 'length' => 400, 'notnull' => false]);
                ilLearningPageAssistantPlugin::settings()->set('docs_buttons_width', '400');
            }
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('Learning Page Assistant: adding columns to ' . self::TABLE . ' failed: ' . $error->getMessage());
        }
    }

    /** Documents of one owner (0 for the administration), newest first, without their source text. */
    public static function forOwner(int $owner): array
    {
        global $DIC;
        if (!self::available()) {
            return [];
        }
        if ($owner === 0) {
            self::seedSchoolPrompts();
        }
        $db = $DIC->database();
        $result = $db->queryF('SELECT id, title, source_name, checklist, prompt, origin_id, buttons, updated FROM ' . self::TABLE
            . ' WHERE usr_id = %s ORDER BY updated DESC', ['integer'], [$owner]);
        $items = [];
        while ($row = $db->fetchAssoc($result)) {
            $items[] = ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'source' => (string) $row['source_name'],
                'checklist' => (string) $row['checklist'], 'prompt' => self::promptOf($row), 'origin' => (int) $row['origin_id'],
                'buttons' => self::buttonsOf($row, $owner), 'updated' => (int) $row['updated']];
        }
        return $items;
    }

    /** A text of the prompt set in the source language (the school prompts of the plugin are created in it), or ''. */
    private static function sourceText(string $key): string
    {
        return ilLearningPageAssistantPromptStore::raw($key, ilLearningPageAssistantPromptStore::sourceLanguage()) ?? '';
    }

    /**
     * Prompts of the school that the plugin brings along. Each is added once; the administration can change or delete it,
     * and a deleted one does not come back. A copy that still has the text of an earlier version is brought up to date.
     */
    private static function seedSchoolPrompts(): void
    {
        global $DIC;
        $settings = ilLearningPageAssistantPlugin::settings();
        foreach (self::SYSTEM_PROMPTS as $setting => [$key, $button]) {
            if ($settings->get($setting, '') !== '') {
                continue;
            }
            $title = self::sourceText($key . '_title');
            $prompt = self::sourceText($key . '_prompt');
            if ($title !== '' && $prompt !== '' && !str_starts_with($title, '-ui_') && !str_starts_with($prompt, '-ui_')) {
                try {
                    $db = $DIC->database();
                    $existing = $db->fetchAssoc($db->queryF(
                        'SELECT id FROM ' . self::TABLE . ' WHERE usr_id = 0 AND title = %s',
                        ['text'],
                        [$title]
                    ));
                    $id = $existing ? (int) $existing['id'] : self::add(0, $title, '', '', '', '', 0, [$button]);
                    $settings->set($setting, (string) $id);
                } catch (Throwable $error) {
                    ilLearningPageAssistantLog::error('LearningPageAssistant seed ' . $key . ': ' . $error->getMessage());
                }
            }
        }
        $versions = [];
        for ($version = 1; $version <= 6; $version++) {
            $versions[] = self::sourceText('school_transitions_legacy_v' . $version);
        }
        foreach (['transitions' => [self::sourceText('school_transitions_title'), ['learner'], $versions]] as $key => [$title, $buttons, $versions]) {
            $current = self::sourceText('school_transitions_seed');
            $revision = (string) count($versions);
            if ($settings->get('seed_' . $key, '') !== '1') {
                $settings->set('seed_' . $key, '1');
                $settings->set('seed_' . $key . '_rev', $revision);
                try {
                    self::add(0, $title, '', '', '', $current, 0, $buttons);
                } catch (Throwable $error) {
                    ilLearningPageAssistantLog::error('LearningPageAssistant seed ' . $key . ': ' . $error->getMessage());
                }
                continue;
            }
            if ($settings->get('seed_' . $key . '_rev', '1') === $revision) {
                continue;
            }
            $settings->set('seed_' . $key . '_rev', $revision);
            $db = $DIC->database();
            $result = $db->queryF('SELECT id, prompt FROM ' . self::TABLE . ' WHERE usr_id = 0 AND title = %s', ['text'], [$title]);
            while ($row = $db->fetchAssoc($result)) {
                // Only a text as the plugin brought it along; a prompt the school has changed stays as it is.
                if (in_array(trim((string) $row['prompt']), array_map('trim', $versions), true)) {
                    $db->update(self::TABLE, ['prompt' => ['clob', $current], 'updated' => ['integer', time()]], ['id' => ['integer', (int) $row['id']]]);
                }
            }
        }
    }

    /** One document of the given owner, with its source text, or null. */
    public static function get(int $id, int $owner): ?array
    {
        global $DIC;
        if (!self::available()) {
            return null;
        }
        $db = $DIC->database();
        $row = $db->fetchAssoc($db->queryF('SELECT * FROM ' . self::TABLE . ' WHERE id = %s AND usr_id = %s',
            ['integer', 'integer'], [$id, $owner]));
        return $row ? ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'source' => (string) $row['source_name'],
            'text' => (string) $row['source_text'], 'checklist' => (string) $row['checklist'], 'prompt' => self::promptOf($row),
            'origin' => (int) $row['origin_id'], 'buttons' => self::buttonsOf($row, $owner)] : null;
    }

    public static function add(int $owner, string $title, string $sourceName, string $text, string $checklist, string $prompt = '', int $origin = 0, ?array $buttons = null): int
    {
        global $DIC;
        if (!self::available()) {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('docs_table_missing'));
        }
        $db = $DIC->database();
        $count = $db->fetchAssoc($db->queryF('SELECT COUNT(*) cnt FROM ' . self::TABLE . ' WHERE usr_id = %s', ['integer'], [$owner]));
        if ((int) ($count['cnt'] ?? 0) >= self::MAX_PER_OWNER) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('docs_limit'));
        }
        $id = (int) $db->nextId(self::TABLE);
        $db->insert(self::TABLE, [
            'id' => ['integer', $id],
            'usr_id' => ['integer', $owner],
            'title' => ['text', self::cleanTitle($title)],
            'source_name' => ['text', mb_substr($sourceName, 0, 255)],
            'source_text' => ['clob', mb_substr($text, 0, self::MAX_TEXT)],
            'checklist' => ['clob', mb_substr($checklist, 0, self::MAX_CHECKLIST)],
            'prompt' => ['clob', mb_substr(trim($prompt), 0, self::MAX_PROMPT)],
            'origin_id' => ['integer', $origin],
            'buttons' => ['text', self::buttonsValue($buttons ?? [$owner === 0 ? 'colleague' : 'own'])],
            'created' => ['integer', time()],
            'updated' => ['integer', time()],
        ]);
        return $id;
    }

    public static function update(int $id, int $owner, string $title, string $checklist, ?string $prompt = null, ?array $buttons = null): void
    {
        global $DIC;
        $DIC->database()->update(self::TABLE, [
            'title' => ['text', self::cleanTitle($title)],
            'checklist' => ['clob', mb_substr(trim($checklist), 0, self::MAX_CHECKLIST)],
            ...($prompt !== null ? ['prompt' => ['clob', self::storedPrompt($id, $prompt)]] : []),
            ...($buttons !== null ? ['buttons' => ['text', self::buttonsValue($buttons)]] : []),
            'updated' => ['integer', time()],
        ], ['id' => ['integer', $id], 'usr_id' => ['integer', $owner]]);
    }

    /** A teacher's own, editable copy of a document of the administration. */
    public static function copyForUser(int $id, int $user): int
    {
        $document = self::get($id, 0);
        if ($document === null) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('docs_missing'));
        }
        // Own prompts have no button: they are offered under "Individuell optimieren".
        return self::add($user, $document['title'], $document['source'], $document['text'], $document['checklist'], $document['prompt'], $id, []);
    }

    public static function delete(int $id, int $owner): void
    {
        global $DIC;
        $DIC->database()->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s AND usr_id = %s',
            ['integer', 'integer'], [$id, $owner]);
    }

    /** Plain text of an uploaded PDF, Word or text file. */
    public static function extractText(string $path, string $name): string
    {
        $format = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $text = match ($format) {
            'pdf' => self::pdfText($path),
            'docx' => self::wordText($path),
            'txt', 'md' => (string) file_get_contents($path),
            default => throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('docs_format')),
        };
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '';
        $text = trim(preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $text)) ?? $text);
        if (mb_strlen($text) < 50) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('docs_no_text'));
        }
        return mb_substr($text, 0, self::MAX_TEXT);
    }

    /** Instructions for deriving the checklist; the result is shown to the owner and can be edited. */
    public static function checklistRequest(string $title, string $text): array
    {
        return [
            'instructions' => ilLearningPageAssistantChains::build('school_checklist'),
            'input' => json_encode(['titel' => $title, 'dokument' => mb_substr($text, 0, 300000)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * The checklist from the AI answer: a text, a list of lines or a list of entries with several fields are all
     * accepted; an answer that is no JSON is used as it is.
     */
    public static function checklistText(string $raw): string
    {
        $answer = json_decode($raw, true);
        if (!is_array($answer)) {
            return mb_substr(trim($raw), 0, self::MAX_CHECKLIST);
        }
        $value = $answer['katalog'] ?? $answer['kriterien'] ?? $answer['checklist'] ?? (count($answer) === 1 ? reset($answer) : $answer);
        $line = static function (mixed $entry) use (&$line): string {
            if (is_string($entry) || is_numeric($entry)) {
                return trim((string) $entry);
            }
            if (is_array($entry)) {
                return implode(' – ', array_filter(array_map($line, $entry), 'strlen'));
            }
            return '';
        };
        if (is_array($value)) {
            $lines = [];
            foreach ($value as $key => $entry) {
                $text = $line($entry);
                if ($text !== '') {
                    $text = is_string($key) ? $key . ': ' . $text : $text;
                    $lines[] = preg_match('/^[-•*]\s/u', $text) ? $text : '- ' . $text;
                }
            }
            $value = implode("\n", $lines);
        }
        return is_string($value) ? mb_substr(trim($value), 0, self::MAX_CHECKLIST) : '';
    }

    /**
     * The part of the instructions for an optimization against a document. An own prompt of the teacher runs on its
     * own: its scope stands in the chain (own_prompt_scope_prompt), not that of a school prompt added to a button.
     */
    public static function promptBlock(array $document, bool $own = false): string
    {
        // The run history records the school prompt (or own prompt) as one prompt, by its title.
        ilLearningPageAssistantTrace::prompt(($own ? 'own: ' : 'school: ') . $document['title'], $document['prompt'] . "
" . $document['checklist']);
        $title = "\n" . $document['title'] . "\n";
        if (trim($document['checklist']) === '') {
            return $title . ($own ? '' : ilLearningPageAssistantPlugin::prompt('named_school_prompt_scope_prompt') . "\n") . $document['prompt'];
        }
        return $title . ilLearningPageAssistantPlugin::prompt('school_checklist_scope_prompt')
            . "\n" . ($document['prompt'] !== '' ? $document['prompt'] : ilLearningPageAssistantPlugin::prompt('checklist_application_prompt'))
            . "\n" . $document['checklist'];
    }

    private static function promptOf(array $row): string
    {
        $prompt = trim((string) ($row['prompt'] ?? ''));
        if ($prompt === '') {
            $prompt = self::systemDefault((int) $row['id']);
        }
        // Entries with a document get the default implementation prompt; a prompt-only entry is its prompt.
        return $prompt !== '' || trim((string) ($row['checklist'] ?? '')) === '' ? $prompt : ilLearningPageAssistantPlugin::prompt('checklist_application_prompt');
    }

    /** The id of the named school prompt "Arbeitsblatt nach Musterseite gliedern" (button "Musterseite anwenden"), or 0. */
    public static function worksheetPatternEntry(): int
    {
        return (int) ilLearningPageAssistantPlugin::settings()->get(self::WORKSHEET_PATTERN_ENTRY, '0');
    }

    /** The id of the named school prompt "Fehlende Inhalte ergänzen" (button "Fehlende Infos ergänzen"), or 0. */
    public static function worksheetFillEntry(): int
    {
        return (int) ilLearningPageAssistantPlugin::settings()->get(self::WORKSHEET_FILL_ENTRY, '0');
    }

    public static function isWorksheetPatternEntry(int $id): bool
    {
        return $id > 0 && (int) ilLearningPageAssistantPlugin::settings()->get(self::WORKSHEET_PATTERN_ENTRY, '0') === $id;
    }

    /**
     * "Fehlende Inhalte ergänzen" belongs to the school's requirements (button colleague), like "Arbeitsblatt nach
     * Musterseite gliedern"; the entry moves there if it still stands under the user's view as shipped.
     */
    public static function fillEntryToColleague(ilDBInterface $db): void
    {
        $row = $db->fetchAssoc($db->query('SELECT value FROM settings WHERE keyword = ' . $db->quote(self::WORKSHEET_FILL_ENTRY, 'text')
            . ' AND ' . $db->in('module', [ilLearningPageAssistantPlugin::ID, ilLearningPageAssistantPlugin::LEGACY_ID], false, 'text')));
        $id = (int) ($row['value'] ?? 0);
        if ($id > 0 && $db->tableExists(self::TABLE)) {
            $db->manipulate('UPDATE ' . self::TABLE . " SET buttons = 'colleague' WHERE usr_id = 0 AND buttons = 'own' AND id = "
                . $db->quote($id, 'integer'));
        }
    }

    public static function isWorksheetFillEntry(int $id): bool
    {
        return $id > 0 && (int) ilLearningPageAssistantPlugin::settings()->get(self::WORKSHEET_FILL_ENTRY, '0') === $id;
    }

    /** Whether an entry is the named prompt "Mehrere Uploads zu einer Seite ordnen". */
    public static function isMultiUploadEntry(int $id): bool
    {
        return $id > 0 && (int) ilLearningPageAssistantPlugin::settings()->get(self::MULTI_UPLOAD_ENTRY, '0') === $id;
    }

    private static function systemDefault(int $id): string
    {
        $settings = ilLearningPageAssistantPlugin::settings();
        foreach (self::SYSTEM_PROMPTS as $setting => [$key]) {
            if ($id > 0 && (int) $settings->get($setting, '0') === $id) {
                return ilLearningPageAssistantPromptStore::get($key . '_prompt') ?? self::sourceText($key . '_prompt');
            }
        }
        return '';
    }

    private static function storedPrompt(int $id, string $prompt): string
    {
        $prompt = trim($prompt);
        if ($prompt === trim(self::systemDefault($id))) {
            return '';
        }
        return mb_substr($prompt, 0, self::MAX_PROMPT);
    }

    /** The buttons an entry is offered under; entries of earlier versions belong to their former button. */
    private static function buttonsOf(array $row, int $owner): array
    {
        if (($row['buttons'] ?? '') === 'none') {
            return [];
        }
        $buttons = array_values(array_intersect(self::BUTTONS, explode(',', (string) ($row['buttons'] ?? ''))));
        return $buttons ?: [$owner === 0 ? 'colleague' : 'own'];
    }

    public static function buttonsValue(array $buttons): string
    {
        $buttons = array_values(array_intersect(self::BUTTONS, $buttons));
        return $buttons ? implode(',', $buttons) : 'none';
    }

    /** Entries of one owner that can be chosen under a button. */
    public static function forButton(int $owner, string $button): array
    {
        return array_values(array_filter(self::forOwner($owner), static fn(array $item): bool => in_array($button, $item['buttons'], true)));
    }

    private static function cleanTitle(string $title): string
    {
        $title = trim(preg_replace('/[\x00-\x1F]+/u', ' ', $title) ?? '');
        return mb_substr($title !== '' ? $title : 'Dokument', 0, 200);
    }

    private static function pdfText(string $path): string
    {
        $process = proc_open(['pdftotext', '-enc', 'UTF-8', '-layout', $path, '-'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('docs_no_text'));
        }
        $text = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        // Layout spacing is reduced to single spaces; line structure stays.
        return preg_replace('/[ \t]{2,}/', ' ', $text) ?? $text;
    }

    private static function wordText(string $path): string
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('docs_no_text'));
        }
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        $xml = preg_replace(['~</w:p>~', '~<w:tab/>~', '~<w:br[^>]*/>~'], ["\n", "\t", "\n"], $xml) ?? $xml;
        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
