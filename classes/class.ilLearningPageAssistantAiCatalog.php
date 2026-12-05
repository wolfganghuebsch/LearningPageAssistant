<?php

declare(strict_types=1);

/**
 * What the plugin knows about AI services and their models, kept in the administration (tab "KI-Modelle") instead of
 * the code, so that every school can complete it for its own services:
 *
 * - providers: the services a connection can use, each with its interface ("format"), its address and the model it
 *   starts with. The interfaces are what the code implements (see ilLearningPageAssistantAi): "openai" (Responses
 *   API), "anthropic" (Claude Messages API), "chat" (chat completions of OpenAI-compatible services) and "mixed"
 *   (a gateway that takes Claude models in the Claude format and all others as chat completions).
 * - models: rules for models whose service does not report what they can do. A rule names models by a pattern
 *   ("gpt-5*", "*claude*", or a regular expression between slashes), optionally only for one provider, and says
 *   whether they read images, give answers in a JSON schema, take an effort, get the fallback of the Claude API, or
 *   do not belong in the list of models at all (speech, embeddings, …). For each property the first rule that says
 *   something about it decides.
 *
 * The catalog is part of the prompt set files (key "ai_catalog"); without a stored catalog the one of the shipped
 * file applies.
 */
final class ilLearningPageAssistantAiCatalog
{
    public const FORMATS = ['openai', 'anthropic', 'chat', 'mixed'];

    /** Properties a model rule can set, each to true, false or null (says nothing). */
    public const PROPERTIES = ['vision', 'json', 'effort', 'fallback', 'hide'];

    private const SETTING = 'ai_catalog';

    /** A setting holds at most 4000 characters; the catalog is stored in parts. */
    private const PART_LENGTH = 3900;

    private static ?array $catalog = null;

    /** @return array{providers: list<array{id: string, name: string, format: string, url: string, model: string}>, models: list<array<string, mixed>>} */
    public static function get(): array
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }
        $settings = ilLearningPageAssistantPlugin::settings();
        $json = '';
        for ($part = 0, $count = (int) $settings->get(self::SETTING . '_parts', '0'); $part < $count; $part++) {
            $json .= $settings->get(self::SETTING . '_' . $part, '');
        }
        $catalog = self::normalize(json_decode($json, true));
        return self::$catalog = $catalog ?? self::shipped();
    }

    /** Stores a catalog (as given by valid()/normalize()); false if it is not a valid catalog. */
    public static function save(mixed $catalog): bool
    {
        $catalog = self::normalize($catalog);
        if ($catalog === null) {
            return false;
        }
        $settings = ilLearningPageAssistantPlugin::settings();
        $parts = str_split((string) json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::PART_LENGTH);
        foreach ($parts as $index => $part) {
            $settings->set(self::SETTING . '_' . $index, $part);
        }
        for ($index = count($parts), $old = (int) $settings->get(self::SETTING . '_parts', '0'); $index < $old; $index++) {
            $settings->delete(self::SETTING . '_' . $index);
        }
        $settings->set(self::SETTING . '_parts', (string) count($parts));
        self::$catalog = $catalog;
        return true;
    }

    /** The catalog of the prompt set files shipped with the plugin. */
    public static function shipped(): array
    {
        foreach (glob(dirname(__DIR__) . '/prompts/prompts_*.json') ?: [] as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            $catalog = self::normalize($data['ai_catalog'] ?? null);
            if ($catalog !== null) {
                return $catalog;
            }
        }
        // Without any file only the plain interfaces remain, so that a connection can still be set up by hand.
        return ['providers' => [['id' => 'openai', 'name' => 'OpenAI', 'format' => 'openai', 'url' => 'https://api.openai.com/v1', 'model' => '']],
            'models' => []];
    }

    /** @return array<string, array{id: string, name: string, format: string, url: string, model: string}> */
    public static function providers(): array
    {
        return array_column(self::get()['providers'], null, 'id');
    }

    public static function provider(string $id): array
    {
        return self::providers()[$id] ?? (array_values(self::providers())[0]);
    }

    /**
     * The properties the rules give a model of a provider: vision, json, effort (as levels), fallback and hide;
     * without a rule a property is false.
     */
    public static function model(string $provider, string $model): array
    {
        $found = [];
        foreach (self::get()['models'] as $rule) {
            if (($rule['provider'] !== '' && $rule['provider'] !== $provider) || !self::matches($rule['match'], $model)) {
                continue;
            }
            foreach (self::PROPERTIES as $property) {
                if (!array_key_exists($property, $found) && is_bool($rule[$property])) {
                    $found[$property] = $rule[$property];
                }
            }
        }
        return [
            'id' => $model,
            'label' => $model,
            'vision' => $found['vision'] ?? false,
            'json' => $found['json'] ?? false,
            'effort' => ($found['effort'] ?? false) ? ['low', 'medium', 'high'] : [],
            'fallback' => $found['fallback'] ?? false,
            'hide' => $found['hide'] ?? false,
        ];
    }

    /** Whether a pattern ("gpt-5*", "*claude*" or "/regular expression/") is a valid one. */
    public static function validPattern(string $pattern): bool
    {
        return $pattern !== '' && mb_strlen($pattern) <= 300 && @preg_match(self::regex($pattern), '') !== false;
    }

    private static function matches(string $pattern, string $model): bool
    {
        return (bool) @preg_match(self::regex($pattern), $model);
    }

    /** A pattern as regular expression: "/…/" as written (case-insensitive), otherwise * and ? as wildcards. */
    private static function regex(string $pattern): string
    {
        if (strlen($pattern) > 2 && $pattern[0] === '/' && str_ends_with($pattern, '/')) {
            return '~' . str_replace('~', '\~', substr($pattern, 1, -1)) . '~iu';
        }
        return '~^' . strtr(preg_quote($pattern, '~'), ['\*' => '.*', '\?' => '.']) . '$~iu';
    }

    /** A catalog with all fields cleaned, or null if it is no catalog. */
    public static function normalize(mixed $catalog): ?array
    {
        if (!is_array($catalog) || !is_array($catalog['providers'] ?? null) || !is_array($catalog['models'] ?? null)) {
            return null;
        }
        $providers = [];
        foreach ($catalog['providers'] as $provider) {
            $id = is_array($provider) ? strtolower(trim((string) ($provider['id'] ?? ''))) : '';
            $url = trim((string) ($provider['url'] ?? ''));
            if (!preg_match('/^[a-z0-9][a-z0-9-]{1,23}$/', $id) || isset($providers[$id])
                || !in_array($provider['format'] ?? '', self::FORMATS, true) || ($url !== '' && !preg_match('~^https://\S+$~i', $url))) {
                continue;
            }
            $model = trim((string) ($provider['model'] ?? ''));
            $providers[$id] = [
                'id' => $id,
                'name' => mb_substr(trim((string) ($provider['name'] ?? '')), 0, 80) ?: $id,
                'format' => $provider['format'],
                'url' => rtrim($url, '/'),
                'model' => ilLearningPageAssistantConnections::validModel($model) ? $model : '',
            ];
        }
        if ($providers === []) {
            return null;
        }
        $models = [];
        foreach ($catalog['models'] as $rule) {
            $match = is_array($rule) ? trim((string) ($rule['match'] ?? '')) : '';
            if (!self::validPattern($match)) {
                continue;
            }
            $provider = (string) ($rule['provider'] ?? '');
            $entry = ['match' => $match, 'provider' => isset($providers[$provider]) ? $provider : ''];
            foreach (self::PROPERTIES as $property) {
                $entry[$property] = is_bool($rule[$property] ?? null) ? $rule[$property] : null;
            }
            $models[] = $entry;
        }
        return ['providers' => array_values($providers), 'models' => $models];
    }
}
