<?php

declare(strict_types=1);

require_once __DIR__ . '/class.ilLearningPageAssistantAiCatalog.php';

/**
 * The AI connections of the administration: any number of them can be stored, exactly one is active.
 *
 * A connection names its provider (one of the catalog, see ilLearningPageAssistantAiCatalog), an optional base address, the model,
 * the optional model of the AI page plan and the effort. The models the service offers, with their detected
 * capabilities, are kept in a setting of their own (models()), and so is its encrypted API key (keyField()).
 *
 * ILIAS settings hold at most 4000 characters each, which limits the number of connections (MAX) and the stored models.
 *
 * Installations from before version 1.7 had one connection in single settings; it becomes the first connection.
 */
final class ilLearningPageAssistantConnections
{
    private const SETTING = 'ai_connections';
    private const ACTIVE = 'ai_connection_active';

    /** Effort levels the administration can choose; '' leaves the choice to the model. */
    public const EFFORTS = ['', 'low', 'medium', 'high'];

    /** Most connections that can be stored. */
    public const MAX = 10;

    /** Longest stored model list, in characters of its JSON (a setting holds at most 4000). */
    private const MODELS_LENGTH = 3900;

    /** All connections, in the order they were created. */
    public static function all(): array
    {
        $settings = ilLearningPageAssistantPlugin::settings();
        $stored = json_decode($settings->get(self::SETTING, ''), true);
        if (is_array($stored) && $stored !== []) {
            return array_values(array_filter(array_map([self::class, 'normalize'], $stored)));
        }
        // Take over the single connection of earlier versions, with its key.
        $legacy = self::normalize([
            'id' => self::newId(),
            'name' => 'OpenAI',
            'provider' => $settings->get('ai_provider', 'openai') === 'compatible' ? 'compatible' : 'openai',
            'base_url' => $settings->get('ai_base_url', ''),
            'model' => $settings->get('ai_model', ''),
            'plan_model' => $settings->get('plan_model', ''),
            'effort' => $settings->get('ai_effort', ''),
        ]);
        $key = $settings->get(ilLearningPageAssistantCredential::LEGACY_FIELD, '');
        if ($key !== '') {
            $settings->set(self::keyField($legacy['id']), $key);
        }
        self::store([$legacy]);
        $settings->set(self::ACTIVE, $legacy['id']);
        return [$legacy];
    }

    /** The active connection; the first one if none is marked. */
    public static function active(): array
    {
        $all = self::all();
        $id = ilLearningPageAssistantPlugin::settings()->get(self::ACTIVE, '');
        foreach ($all as $connection) {
            if ($connection['id'] === $id) {
                return $connection;
            }
        }
        return $all[0];
    }

    public static function get(string $id): ?array
    {
        foreach (self::all() as $connection) {
            if ($connection['id'] === $id) {
                return $connection;
            }
        }
        return null;
    }

    /** Stores a new or changed connection (by its id) and returns it as stored. */
    public static function put(array $connection): array
    {
        $connection = self::normalize($connection + ['id' => self::newId()]);
        $all = self::all();
        $found = false;
        foreach ($all as $index => $existing) {
            if ($existing['id'] === $connection['id']) {
                $all[$index] = $connection;
                $found = true;
            }
        }
        if (!$found) {
            $all[] = $connection;
        }
        self::store($all);
        return $connection;
    }

    public static function activate(string $id): bool
    {
        if (self::get($id) === null) {
            return false;
        }
        ilLearningPageAssistantPlugin::settings()->set(self::ACTIVE, $id);
        return true;
    }

    /**
     * Deletes a connection and its key; the last one cannot be deleted. Deleting the active connection makes the first
     * of the others active.
     */
    public static function delete(string $id): bool
    {
        $all = self::all();
        if (count($all) < 2 || self::get($id) === null) {
            return false;
        }
        $wasActive = self::active()['id'] === $id;
        $rest = array_values(array_filter($all, static fn(array $connection): bool => $connection['id'] !== $id));
        self::store($rest);
        if ($wasActive) {
            ilLearningPageAssistantPlugin::settings()->set(self::ACTIVE, $rest[0]['id']);
        }
        ilLearningPageAssistantPlugin::settings()->delete(self::keyField($id));
        ilLearningPageAssistantPlugin::settings()->delete('ai_models_' . $id);
        ilLearningPageAssistantPlugin::settings()->delete('ai_problem_' . $id);
        ilLearningPageAssistantPlugin::settings()->delete('ai_ok_' . $id);
        ilLearningPageAssistantPlugin::settings()->delete('ai_data_note_' . $id);
        return true;
    }

    /**
     * What the administration states about a connection: where the data are processed, what the contract says. The
     * plugin cannot find this out by itself; the chat shows it as written. Kept apart from the connections, which share
     * one setting.
     */
    public static function dataNote(string $id): string
    {
        return ilLearningPageAssistantPlugin::settings()->get('ai_data_note_' . $id, '');
    }

    public static function setDataNote(string $id, string $note): void
    {
        $note = mb_substr(trim($note), 0, 1000);
        $note === '' ? ilLearningPageAssistantPlugin::settings()->delete('ai_data_note_' . $id)
            : ilLearningPageAssistantPlugin::settings()->set('ai_data_note_' . $id, $note);
    }

    /** When a request of the connection last succeeded (0 if never); written at most once a minute. */
    public static function lastSuccess(string $id): int
    {
        return (int) ilLearningPageAssistantPlugin::settings()->get('ai_ok_' . $id, '0');
    }

    /**
     * Remembers why the service of a connection refused the last request (key rejected, credit or limit reached), so
     * that the administration shows it in the list of connections; null clears it after a successful request.
     */
    public static function setProblem(string $id, ?string $text): void
    {
        $settings = ilLearningPageAssistantPlugin::settings();
        if ($text === null) {
            if ($settings->get('ai_problem_' . $id, '') !== '') {
                $settings->delete('ai_problem_' . $id);
            }
            if (time() - self::lastSuccess($id) >= 60) {
                $settings->set('ai_ok_' . $id, (string) time());
            }
            return;
        }
        $settings->set('ai_problem_' . $id, (string) json_encode(['text' => $text, 'time' => time()], JSON_UNESCAPED_UNICODE));
    }

    /** Forgets the refusal of the last request, without counting as a success (a new key: the old refusal says nothing). */
    public static function clearProblem(string $id): void
    {
        ilLearningPageAssistantPlugin::settings()->delete('ai_problem_' . $id);
    }

    /** @return ?array{text: string, time: int} the problem of the last request of a connection, null if it worked */
    public static function problem(string $id): ?array
    {
        $stored = json_decode(ilLearningPageAssistantPlugin::settings()->get('ai_problem_' . $id, ''), true);
        return is_array($stored) && is_string($stored['text'] ?? null) ? ['text' => $stored['text'], 'time' => (int) ($stored['time'] ?? 0)] : null;
    }

    /**
     * The models the service of a connection offered when it was last asked, with their capabilities
     * (see ilLearningPageAssistantAi::models()), and when that was.
     *
     * @return array{checked: int, models: list<array<string, mixed>>}
     */
    public static function models(string $id): array
    {
        $stored = json_decode(ilLearningPageAssistantPlugin::settings()->get('ai_models_' . $id, ''), true);
        return ['checked' => (int) ($stored['checked'] ?? 0),
            'models' => is_array($stored['models'] ?? null) ? array_values(array_filter($stored['models'], 'is_array')) : []];
    }

    /** Stores the models of a connection; a list too long for one setting keeps its first entries. */
    public static function setModels(string $id, array $models): void
    {
        // Only what differs from the defaults is stored (label = id, no images, no JSON schema, no effort).
        $models = array_map(static fn(array $model): array => array_filter($model,
            static fn(mixed $value, string $key): bool => $key === 'id' || ($key === 'label' ? $value !== $model['id'] : !empty($value)),
            ARRAY_FILTER_USE_BOTH), $models);
        do {
            $json = json_encode(['checked' => time(), 'models' => array_values($models)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            array_pop($models);
        } while (strlen((string) $json) > self::MODELS_LENGTH && $models !== []);
        ilLearningPageAssistantPlugin::settings()->set('ai_models_' . $id, (string) $json);
    }

    /** Setting that holds the encrypted API key of a connection. */
    public static function keyField(string $id): string
    {
        return 'ai_key_' . preg_replace('/[^a-z0-9]/', '', $id);
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(6));
    }

    /** A model name the plugin accepts. */
    public static function validModel(string $model): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9._:\/@-]{1,100}$/', $model);
    }

    /** A connection with all fields, cleaned; null for something that is no connection. */
    private static function normalize(mixed $connection): ?array
    {
        if (!is_array($connection) || !is_string($connection['id'] ?? null) || !preg_match('/^[a-z0-9]{6,24}$/', $connection['id'])) {
            return null;
        }
        $providers = ilLearningPageAssistantAiCatalog::providers();
        $provider = isset($providers[$connection['provider'] ?? '']) ? (string) $connection['provider'] : (string) array_key_first($providers);
        $model = trim((string) ($connection['model'] ?? ''));
        $planModel = trim((string) ($connection['plan_model'] ?? ''));
        $baseUrl = trim((string) ($connection['base_url'] ?? ''));
        return [
            'id' => $connection['id'],
            'name' => mb_substr(trim((string) ($connection['name'] ?? '')), 0, 80) ?: ilLearningPageAssistantAi::providerName($provider),
            'provider' => $provider,
            'base_url' => preg_match('~^https://~i', $baseUrl) ? $baseUrl : '',
            'model' => self::validModel($model) ? $model : '',
            'plan_model' => self::validModel($planModel) ? $planModel : '',
            'effort' => in_array($connection['effort'] ?? '', self::EFFORTS, true) ? $connection['effort'] : '',
        ];
    }

    private static function store(array $connections): void
    {
        ilLearningPageAssistantPlugin::settings()->set(self::SETTING,
            json_encode(array_values($connections), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
