<?php

declare(strict_types=1);

/**
 * The run history of the plugin (administration, tab "History").
 *
 * Every request of the chat that uses the AI or a prompt is recorded as one trace: which function ran, which prompts
 * it used (in the version that applied at that moment), each AI request with its instructions, input and answer, the
 * errors and warnings of the plugin log during the request, and the result sent to the browser.
 *
 * All requests of one action in the chat (for example "optimize page" with its later save) share an interaction id,
 * which the browser sends in the header X-XLPA-Interaction. The teacher rates an interaction in the chat (thumbs up or
 * down with an optional comment); the rating is stored with every trace of that interaction.
 *
 * Prompt texts are stored once per version in PROMPT_TABLE, keyed by their SHA-256, so that a trace only refers to them.
 * Traces and prompt versions are removed after the retention period of the administration.
 */
final class ilLearningPageAssistantTrace
{
    public const TABLE = 'xlpa_trace';
    public const PROMPT_TABLE = 'xlpa_trace_prompt';

    /** Default retention period in days (setting "trace_retention_days"). */
    public const DEFAULT_RETENTION_DAYS = 30;

    /** Longest stored text (an instruction, an input, an answer, the result); longer texts are shortened. */
    private const MAX_TEXT = 60000;

    /** Longest single value of the request summary. */
    private const MAX_VALUE = 2000;

    /** The trace of the current request, or null if none is recorded. */
    private static ?array $run = null;

    /** Whether the tables exist, remembered for the request. */
    private static ?bool $available = null;

    /** Whether the administration records traces (setting "trace_enabled", on by default). */
    public static function enabled(): bool
    {
        return ilLearningPageAssistantPlugin::settings()->get('trace_enabled', '1') === '1';
    }

    public static function retentionDays(): int
    {
        $days = (int) ilLearningPageAssistantPlugin::settings()->get('trace_retention_days', (string) self::DEFAULT_RETENTION_DAYS);
        return $days > 0 ? $days : self::DEFAULT_RETENTION_DAYS;
    }

    /**
     * Whether the tables exist. The database update of the plugin creates them (sql/dbupdate.php, step 8); if that has
     * not run yet, they are created here, like the other tables of the plugin.
     */
    public static function available(): bool
    {
        global $DIC;
        if (self::$available !== null) {
            return self::$available;
        }
        try {
            $db = $DIC->database();
            self::createTables($db);
            return self::$available = $db->tableExists(self::TABLE) && $db->tableExists(self::PROMPT_TABLE);
        } catch (Throwable $error) {
            error_log('Learning Page Assistant: creating the history tables failed: ' . $error->getMessage());
            return self::$available = false;
        }
    }

    /** Creates the tables if they are missing; shared with the database update. */
    public static function createTables(ilDBInterface $db): void
    {
        if (!$db->tableExists(self::TABLE)) {
            $db->createTable(self::TABLE, [
                'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
                'interaction' => ['type' => 'text', 'length' => 40, 'notnull' => true, 'default' => ''],
                'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'page_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'action' => ['type' => 'text', 'length' => 60, 'notnull' => true, 'default' => ''],
                'status' => ['type' => 'integer', 'length' => 2, 'notnull' => true, 'default' => 0],
                'duration' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'prompts' => ['type' => 'clob', 'notnull' => false],
                'requests' => ['type' => 'clob', 'notnull' => false],
                'notes' => ['type' => 'clob', 'notnull' => false],
                'request' => ['type' => 'clob', 'notnull' => false],
                'result' => ['type' => 'clob', 'notnull' => false],
                'rating' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
                'feedback' => ['type' => 'clob', 'notnull' => false],
                'feedback_at' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
            ]);
            $db->addPrimaryKey(self::TABLE, ['id']);
            $db->addIndex(self::TABLE, ['interaction'], 'i1');
            $db->addIndex(self::TABLE, ['created'], 'i2');
            $db->createSequence(self::TABLE);
        }
        if (!$db->tableExists(self::PROMPT_TABLE)) {
            $db->createTable(self::PROMPT_TABLE, [
                'sha' => ['type' => 'text', 'length' => 64, 'notnull' => true],
                'name' => ['type' => 'text', 'length' => 200, 'notnull' => true, 'default' => ''],
                'text' => ['type' => 'clob', 'notnull' => false],
                'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'last_used' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
            ]);
            $db->addPrimaryKey(self::PROMPT_TABLE, ['sha']);
        }
    }

    /* ---------- recording during a request ---------- */

    /**
     * Starts the trace of a request of the chat.
     *
     * @param array<string, mixed> $request the request data; long values are shortened, files are listed by name
     */
    public static function start(string $action, int $refId, int $pageId, string $interaction, array $request): void
    {
        try {
            if (!self::enabled()) {
                return;
            }
        } catch (Throwable) {
            return;
        }
        $interaction = preg_match('/^[A-Za-z0-9-]{8,40}$/', $interaction) ? $interaction : bin2hex(random_bytes(16));
        self::$run = [
            'action' => mb_substr(preg_replace('/[^A-Za-z0-9_-]/', '', $action) ?: 'unknown', 0, 60),
            'ref_id' => $refId, 'page_id' => $pageId, 'interaction' => $interaction,
            'started' => microtime(true), 'request' => self::summarize($request),
            'prompts' => [], 'texts' => [], 'requests' => [], 'notes' => [],
        ];
    }

    /** Records that a prompt was used, under its name (e.g. a field of the administration or "school: <title>"). */
    public static function prompt(string $name, string $text): void
    {
        if (self::$run === null || trim($text) === '') {
            return;
        }
        $sha = hash('sha256', $text);
        self::$run['prompts'][$name] = $sha;
        self::$run['texts'][$sha] = [$name, $text];
    }

    /**
     * Records one AI request: what was sent, what came back and how long it took.
     *
     * @param array<string, mixed> $payload the request in the format of the Responses API or of chat completions
     */
    public static function aiRequest(array $payload, ?string $answer, int $status, float $seconds, array $usage, string $error = '',
        string $phase = ''): void
    {
        if (self::$run === null) {
            return;
        }
        // The three request formats keep the instructions in different places: "instructions" (Responses API),
        // "system" (Claude) or the first message with the role "system" (chat completions).
        $messages = is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
        $system = array_values(array_filter($messages, static fn(mixed $message): bool => ($message['role'] ?? '') === 'system'));
        $user = array_values(array_filter($messages, static fn(mixed $message): bool => ($message['role'] ?? '') === 'user'));
        $instructions = $payload['instructions'] ?? $payload['system'] ?? ($system[0]['content'] ?? '');
        $input = $payload['input'] ?? ($user[0]['content'] ?? '');
        $instructions = is_string($instructions) ? $instructions : self::json($instructions);
        $input = is_string($input) ? $input : self::json($input);
        self::$run['requests'][] = [
            'phase' => mb_substr(preg_replace('/[^a-z0-9_]/', '', $phase), 0, 40),
            'prompts' => self::promptsIn($instructions . "\n" . $input),
            'model' => (string) ($payload['model'] ?? ''),
            'status' => $status,
            'seconds' => round($seconds, 1),
            'tokens_in' => (int) ($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0),
            'tokens_out' => (int) ($usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0),
            'error' => $error,
            'instructions' => self::shorten($instructions),
            'input' => self::shorten($input),
            'answer' => $answer === null ? null : self::shorten($answer),
        ];
    }

    /**
     * The prompts of the run whose text a request contains, by name with the version (hash of the text). A prompt may
     * stand in the instructions as it is, or inside the JSON of the input with its characters escaped.
     *
     * @return array<string, string>
     */
    private static function promptsIn(string $request): array
    {
        $found = [];
        foreach (self::$run['texts'] as $sha => [$name, $text]) {
            $text = trim($text);
            $escaped = substr((string) json_encode($text, JSON_UNESCAPED_UNICODE), 1, -1);
            $escapedSlashes = substr((string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
            if (str_contains($request, $text) || str_contains($request, $escaped) || str_contains($request, $escapedSlashes)) {
                $found[$name] = $sha;
            }
        }
        return $found;
    }

    /** Records a message of the plugin log that was written during the request. */
    public static function note(string $level, string $message): void
    {
        if (self::$run !== null && count(self::$run['notes']) < 50) {
            self::$run['notes'][] = ['level' => $level, 'message' => $message];
        }
    }

    /**
     * Ends the trace and stores it, if the request used the AI or a prompt; other requests (lists, settings) are not
     * kept. Returns the id of the stored trace, or null.
     */
    public static function finish(int $status, array $result): ?int
    {
        global $DIC;
        $run = self::$run;
        self::$run = null;
        if ($run === null || ($run['requests'] === [] && $run['prompts'] === [])) {
            return null;
        }
        try {
            if (!self::available()) {
                return null;
            }
            $db = $DIC->database();
            $now = time();
            // Each prompt version is stored once; its use keeps it from being removed.
            foreach ($run['texts'] as $sha => [$name, $text]) {
                $known = $db->fetchAssoc($db->query('SELECT sha FROM ' . self::PROMPT_TABLE . ' WHERE sha = ' . $db->quote($sha, 'text')));
                if ($known === null) {
                    $db->insert(self::PROMPT_TABLE, [
                        'sha' => ['text', $sha], 'name' => ['text', mb_substr($name, 0, 200)], 'text' => ['clob', ilLearningPageAssistantPlugin::storable($text)],
                        'created' => ['integer', $now], 'last_used' => ['integer', $now],
                    ]);
                } else {
                    $db->manipulate('UPDATE ' . self::PROMPT_TABLE . ' SET last_used = ' . $db->quote($now, 'integer')
                        . ' WHERE sha = ' . $db->quote($sha, 'text'));
                }
            }
            $id = (int) $db->nextId(self::TABLE);
            $db->insert(self::TABLE, [
                'id' => ['integer', $id],
                'interaction' => ['text', $run['interaction']],
                'created' => ['integer', $now],
                'usr_id' => ['integer', isset($DIC['ilUser']) ? (int) $DIC->user()->getId() : 0],
                'ref_id' => ['integer', $run['ref_id']],
                'page_id' => ['integer', $run['page_id']],
                'action' => ['text', $run['action']],
                'status' => ['integer', $status],
                'duration' => ['integer', (int) round((microtime(true) - $run['started']) * 1000)],
                'prompts' => ['clob', self::json($run['prompts'])],
                'requests' => ['clob', self::json($run['requests'])],
                'notes' => ['clob', self::json($run['notes'])],
                'request' => ['clob', self::json($run['request'])],
                'result' => ['clob', self::shorten(self::json($result))],
            ]);
            if (random_int(1, 20) === 1) {
                self::prune();
            }
            return $id;
        } catch (Throwable $error) {
            error_log('Learning Page Assistant: storing the history failed: ' . $error->getMessage());
            return null;
        }
    }

    /**
     * Stores the rating of an interaction by the teacher who ran it: 1 (good), -1 (not good) or 0 (comment only),
     * with an optional comment.
     */
    public static function rate(string $interaction, int $userId, int $rating, mixed $comment): bool
    {
        global $DIC;
        if (!preg_match('/^[A-Za-z0-9-]{8,40}$/', $interaction) || !in_array($rating, [-1, 0, 1], true) || !self::available()) {
            return false;
        }
        $comment = is_string($comment) ? ilLearningPageAssistantPlugin::storable(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $comment) ?? '')) : '';
        if (mb_strlen($comment) > 4000 || ($rating === 0 && $comment === '')) {
            return false;
        }
        $db = $DIC->database();
        $changed = $db->manipulate('UPDATE ' . self::TABLE . ' SET rating = ' . $db->quote($rating, 'integer')
            . ', feedback = ' . $db->quote($comment, 'text') . ', feedback_at = ' . $db->quote(time(), 'integer')
            . ' WHERE interaction = ' . $db->quote($interaction, 'text') . ' AND usr_id = ' . $db->quote($userId, 'integer'));
        return $changed > 0;
    }

    /* ---------- reading for the administration ---------- */

    /**
     * The newest interactions, each with its traces summarized.
     *
     * @param string $filter '' (all), 'feedback' (rated or commented) or 'negative' (rated as not good)
     * @return list<array<string, mixed>>
     */
    public static function interactions(string $filter = '', int $limit = 100): array
    {
        global $DIC;
        if (!self::available()) {
            return [];
        }
        $db = $DIC->database();
        $where = match ($filter) {
            'feedback' => ' WHERE feedback_at > 0',
            'negative' => ' WHERE rating < 0',
            default => '',
        };
        // The newest traces; the limit is per trace, which is enough for the overview.
        $db->setLimit($limit * 4, 0);
        $result = $db->query('SELECT id, interaction, created, usr_id, ref_id, page_id, action, status, duration, requests, rating, feedback'
            . ' FROM ' . self::TABLE . $where . ' ORDER BY id DESC');
        $groups = [];
        while ($row = $db->fetchAssoc($result)) {
            $key = (string) $row['interaction'];
            if (!isset($groups[$key])) {
                if (count($groups) >= $limit) {
                    continue;
                }
                $groups[$key] = ['interaction' => $key, 'created' => (int) $row['created'], 'usr_id' => (int) $row['usr_id'],
                    'ref_id' => (int) $row['ref_id'], 'page_id' => (int) $row['page_id'], 'actions' => [], 'requests' => 0,
                    'duration' => 0, 'errors' => 0, 'rating' => (int) $row['rating'], 'feedback' => (string) $row['feedback']];
            }
            $group = &$groups[$key];
            $group['created'] = min($group['created'], (int) $row['created']);
            array_unshift($group['actions'], (string) $row['action']);
            $group['requests'] += count(json_decode((string) $row['requests'], true) ?: []);
            $group['duration'] += (int) $row['duration'];
            $group['errors'] += (int) $row['status'] >= 400 ? 1 : 0;
            unset($group);
        }
        return array_values($groups);
    }

    /**
     * All traces of one interaction, oldest first, with decoded details.
     *
     * @return list<array<string, mixed>>
     */
    public static function interaction(string $interaction): array
    {
        global $DIC;
        if (!self::available()) {
            return [];
        }
        $db = $DIC->database();
        $result = $db->query('SELECT * FROM ' . self::TABLE . ' WHERE interaction = ' . $db->quote($interaction, 'text') . ' ORDER BY id');
        $traces = [];
        while ($row = $db->fetchAssoc($result)) {
            $traces[] = self::decode($row);
        }
        return $traces;
    }

    /** A stored prompt version: ['name' => ..., 'text' => ...], or null. */
    public static function promptVersion(string $sha): ?array
    {
        global $DIC;
        if (!self::available()) {
            return null;
        }
        $db = $DIC->database();
        $row = $db->fetchAssoc($db->query('SELECT name, text FROM ' . self::PROMPT_TABLE . ' WHERE sha = ' . $db->quote($sha, 'text')));
        return $row === null ? null : ['name' => (string) $row['name'], 'text' => (string) $row['text']];
    }

    /**
     * Use and ratings per prompt over the retention period: interactions that used the prompt, how many were rated as
     * good or not good and how many have a comment. Sorted by the share of "not good", so problem prompts come first.
     *
     * @return list<array{name: string, uses: int, up: int, down: int, comments: int, versions: int}>
     */
    public static function promptStatistics(): array
    {
        global $DIC;
        if (!self::available()) {
            return [];
        }
        $db = $DIC->database();
        $result = $db->query('SELECT interaction, prompts, rating, feedback FROM ' . self::TABLE);
        $interactions = [];
        while ($row = $db->fetchAssoc($result)) {
            $key = (string) $row['interaction'];
            $interactions[$key] ??= ['prompts' => [], 'rating' => (int) $row['rating'], 'comment' => trim((string) $row['feedback']) !== ''];
            foreach (json_decode((string) $row['prompts'], true) ?: [] as $name => $sha) {
                $interactions[$key]['prompts'][$name][$sha] = true;
            }
        }
        $statistics = [];
        foreach ($interactions as $interaction) {
            foreach ($interaction['prompts'] as $name => $versions) {
                $entry = &$statistics[$name];
                $entry ??= ['name' => (string) $name, 'uses' => 0, 'up' => 0, 'down' => 0, 'comments' => 0, 'versions' => []];
                $entry['uses']++;
                $entry['up'] += $interaction['rating'] > 0 ? 1 : 0;
                $entry['down'] += $interaction['rating'] < 0 ? 1 : 0;
                $entry['comments'] += $interaction['comment'] ? 1 : 0;
                $entry['versions'] += $versions;
                unset($entry);
            }
        }
        $statistics = array_map(static fn(array $entry): array => ['versions' => count($entry['versions'])] + $entry, array_values($statistics));
        usort($statistics, static fn(array $a, array $b): int => [$b['down'] / max(1, $b['uses']), $b['uses']] <=> [$a['down'] / max(1, $a['uses']), $a['uses']]);
        return $statistics;
    }

    /** Everything in the history, with the prompt texts, for the export of the administration. */
    public static function export(): array
    {
        global $DIC;
        if (!self::available()) {
            return ['traces' => [], 'prompts' => []];
        }
        $db = $DIC->database();
        $traces = [];
        $result = $db->query('SELECT * FROM ' . self::TABLE . ' ORDER BY id');
        while ($row = $db->fetchAssoc($result)) {
            $traces[] = self::decode($row);
        }
        $prompts = [];
        $result = $db->query('SELECT sha, name, text FROM ' . self::PROMPT_TABLE . ' ORDER BY created');
        while ($row = $db->fetchAssoc($result)) {
            $prompts[(string) $row['sha']] = ['name' => (string) $row['name'], 'text' => (string) $row['text']];
        }
        return ['exported' => date('c'), 'traces' => $traces, 'prompts' => $prompts];
    }

    public static function count(): int
    {
        global $DIC;
        if (!self::available()) {
            return 0;
        }
        $row = $DIC->database()->fetchAssoc($DIC->database()->query('SELECT COUNT(DISTINCT interaction) AS number FROM ' . self::TABLE));
        return (int) ($row['number'] ?? 0);
    }

    public static function clear(): void
    {
        global $DIC;
        if (self::available()) {
            $DIC->database()->manipulate('DELETE FROM ' . self::TABLE);
            $DIC->database()->manipulate('DELETE FROM ' . self::PROMPT_TABLE);
        }
    }

    /** Removes traces and prompt versions older than the retention period. */
    public static function prune(): void
    {
        global $DIC;
        if (!self::available()) {
            return;
        }
        $db = $DIC->database();
        $limit = $db->quote(time() - self::retentionDays() * 86400, 'integer');
        $db->manipulate('DELETE FROM ' . self::TABLE . ' WHERE created < ' . $limit);
        $db->manipulate('DELETE FROM ' . self::PROMPT_TABLE . ' WHERE last_used < ' . $limit);
    }

    /* ---------- helpers ---------- */

    private static function decode(array $row): array
    {
        $row = array_change_key_case($row, CASE_LOWER);
        foreach (['prompts', 'requests', 'notes', 'request', 'result'] as $field) {
            $decoded = json_decode((string) ($row[$field] ?? ''), true);
            $row[$field] = $decoded ?? (string) ($row[$field] ?? '');
        }
        foreach (['id', 'created', 'usr_id', 'ref_id', 'page_id', 'status', 'duration', 'rating', 'feedback_at'] as $field) {
            $row[$field] = (int) ($row[$field] ?? 0);
        }
        return $row;
    }

    /** The request data without its bulk: long values are shortened, nested data is kept to a few levels. */
    private static function summarize(mixed $value, int $depth = 0): mixed
    {
        if (is_string($value)) {
            return mb_strlen($value) > self::MAX_VALUE
                ? mb_substr($value, 0, self::MAX_VALUE) . ' … (' . mb_strlen($value) . ' characters)' : $value;
        }
        if (is_array($value)) {
            if ($depth >= 4) {
                return '[' . count($value) . ' entries]';
            }
            $summary = [];
            foreach (array_slice($value, 0, 50, true) as $key => $item) {
                if (in_array($key, ['csrf', 'contextRef'], true)) {
                    continue;
                }
                $summary[$key] = self::summarize($item, $depth + 1);
            }
            return $summary;
        }
        return is_scalar($value) || $value === null ? $value : get_debug_type($value);
    }

    /** JSON of a value, with embedded files (data URLs, e.g. page images sent to the AI) replaced by a short note. */
    private static function json(mixed $value): string
    {
        $json = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        // Embedded files are left out: as data URL (OpenAI) or as the base64 "data" of an image source (Claude).
        $json = (string) preg_replace('~"data":"[A-Za-z0-9+/=\\\\]{200,}"~', '"data":"[embedded file]"', $json);
        return ilLearningPageAssistantPlugin::storable((string) preg_replace('~data:[a-z]+/[a-z0-9.+-]+;base64,[A-Za-z0-9+/=]{100,}~i', '[embedded file]', $json));
    }

    private static function shorten(string $text): string
    {
        $text = ilLearningPageAssistantPlugin::storable((string) preg_replace('~data:[a-z]+/[a-z0-9.+-]+;base64,[A-Za-z0-9+/=]{100,}~i', '[embedded file]', $text));
        return mb_strlen($text) > self::MAX_TEXT
            ? mb_substr($text, 0, self::MAX_TEXT) . "\n… (" . mb_strlen($text) . ' characters)' : $text;
    }
}
