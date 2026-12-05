<?php

declare(strict_types=1);

/**
 * The connection to the AI services: sends a request to the active connection in the interface of its provider and
 * asks a service which models it offers and what they can do.
 *
 * The plugin builds every request in the format of the OpenAI Responses API (model, instructions, input as text or as
 * messages with text and images, text.format for JSON answers, reasoning.effort, max_output_tokens). send() translates
 * it for the provider of the connection:
 * - "openai": the OpenAI Responses API, as built.
 * - "anthropic": the Claude Messages API (POST /v1/messages) of Anthropic.
 * - "compatible": the widespread chat completions interface (EU-hosted or school-operated models).
 */
final class ilLearningPageAssistantAi
{
    public const PROVIDERS = ['openai', 'anthropic', 'compatible', 'noirdoc'];

    /** Noirdoc, a European gateway: Claude models in the format of the Claude API, all others in the format of OpenAI. */
    private const NOIRDOC_URL = 'https://api.noirdoc.de/v1';

    /** OpenAI models that think before answering and take an effort (gpt-5 and later, o models). */
    private const OPENAI_REASONING = '/^(?:gpt-(?:[5-9]|\d{2})|o\d)/i';

    /** Version of the Claude API the requests are written for (header anthropic-version). */
    private const ANTHROPIC_VERSION = '2026-10-21';

    /**
     * Claude models that take the server-side fallback: if the model declines a request for safety reasons, the API
     * answers it with a fallback model it chooses, instead of returning no answer.
     */
    private const ANTHROPIC_FALLBACK_MODELS = ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'];

    /** Output room of a Claude request: thinking counts towards it, so it must not be as tight as for other models. */
    private const ANTHROPIC_MIN_OUTPUT = 16000;

    public static function providerName(string $provider): string
    {
        return ilLearningPageAssistantPlugin::text('config_provider_' . (in_array($provider, self::PROVIDERS, true) ? $provider : 'openai'));
    }

    public static function baseUrl(array $connection): string
    {
        return rtrim($connection['base_url'] !== '' ? $connection['base_url']
            : match ($connection['provider']) {
                'anthropic' => 'https://api.anthropic.com/v1',
                'noirdoc' => self::NOIRDOC_URL,
                default => 'https://api.openai.com/v1',
            }, '/');
    }

    /**
     * Sends a request in the format of the OpenAI Responses API to the active connection (or the given one).
     *
     * @return array{status: int, curl_error: int, seconds: float, payload: array, raw: ?string, text: string,
     *     usage: array{input_tokens: int, output_tokens: int}, error_code: string, parameter: string, incomplete: string}
     */
    public static function send(array $payload, int $timeout, ?array $connection = null, ?string $key = null): array
    {
        $connection ??= ilLearningPageAssistantConnections::active();
        $key ??= (string) ilLearningPageAssistantCredential::load(ilLearningPageAssistantConnections::keyField($connection['id']));
        return match ($connection['provider']) {
            'anthropic' => self::sendAnthropic($payload, $timeout, $connection, $key),
            'compatible' => self::sendCompatible($payload, $timeout, $connection, $key),
            'noirdoc' => self::isClaude((string) ($payload['model'] ?? ''))
                ? self::sendAnthropic($payload, $timeout, $connection, $key)
                : self::sendCompatible($payload, $timeout, $connection, $key),
            default => self::sendOpenAi($payload, $timeout, $connection, $key),
        };
    }

    /* ---------- OpenAI Responses API ---------- */

    private static function sendOpenAi(array $payload, int $timeout, array $connection, string $key): array
    {
        // Only reasoning models of OpenAI take an effort.
        if (!preg_match(self::OPENAI_REASONING, (string) $payload['model'])) {
            unset($payload['reasoning']);
        }
        if (($payload['reasoning']['effort'] ?? null) === 'low' && preg_match('/^gpt-5\.5-pro(?:-\d{4}-\d{2}-\d{2})?$/i', (string) $payload['model'])) {
            $payload['reasoning']['effort'] = 'medium';
        }
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $key];
        $result = self::post(self::baseUrl($connection) . '/responses', $headers, $payload, $timeout);
        if ($result['status'] === 400 && isset($payload['reasoning']['effort'])
            && $result['error_code'] === 'unsupported_value' && $result['parameter'] === 'reasoning.effort') {
            // Let the selected model use its default reasoning effort.
            unset($payload['reasoning']);
            $result = self::post(self::baseUrl($connection) . '/responses', $headers, $payload, $timeout);
        }
        $response = json_decode((string) $result['raw'], true);
        $text = [];
        foreach (is_array($response['output'] ?? null) ? $response['output'] : [] as $item) {
            foreach (($item['type'] ?? '') === 'message' && is_array($item['content'] ?? null) ? $item['content'] : [] as $part) {
                if (in_array($part['type'] ?? '', ['output_text', 'refusal'], true)) {
                    $text[] = (string) ($part['text'] ?? $part['refusal'] ?? '');
                }
            }
        }
        $result['text'] = implode("\n", $text);
        $result['usage'] = ['input_tokens' => (int) ($response['usage']['input_tokens'] ?? 0),
            'output_tokens' => (int) ($response['usage']['output_tokens'] ?? 0)];
        $result['incomplete'] = (string) ($response['incomplete_details']['reason'] ?? '');
        return $result;
    }

    /* ---------- Chat completions (compatible services) ---------- */

    private static function sendCompatible(array $payload, int $timeout, array $connection, string $key): array
    {
        $format = $payload['text']['format'] ?? null;
        $chat = [
            'model' => $payload['model'],
            'messages' => [
                ['role' => 'system', 'content' => (string) ($payload['instructions'] ?? '')],
                ['role' => 'user', 'content' => is_string($payload['input'] ?? null) ? $payload['input'] : self::chatContent($payload['input'] ?? '')],
            ],
            'max_tokens' => (int) ($payload['max_output_tokens'] ?? 2000),
        ];
        if (($format['type'] ?? null) === 'json_object') {
            $chat['response_format'] = ['type' => 'json_object'];
        } elseif (($format['type'] ?? null) === 'json_schema') {
            $chat['response_format'] = ['type' => 'json_schema', 'json_schema' => [
                'name' => $format['name'], 'schema' => $format['schema'], 'strict' => $format['strict'] ?? true,
            ]];
        }
        $result = self::post(self::baseUrl($connection) . '/chat/completions',
            ['Content-Type: application/json', 'Authorization: Bearer ' . $key], $chat, $timeout);
        $response = json_decode((string) $result['raw'], true);
        $content = $response['choices'][0]['message']['content'] ?? '';
        $result['text'] = is_string($content) ? $content : '';
        $result['usage'] = ['input_tokens' => (int) ($response['usage']['prompt_tokens'] ?? 0),
            'output_tokens' => (int) ($response['usage']['completion_tokens'] ?? 0)];
        $result['incomplete'] = ($response['choices'][0]['finish_reason'] ?? '') === 'length' ? 'max_output_tokens' : '';
        return $result;
    }

    /** Text and images of a Responses API input in the form of the chat completions interface. */
    private static function chatContent(mixed $input): string|array
    {
        $parts = [];
        foreach (is_array($input) ? $input : [] as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $part) {
                if (($part['type'] ?? '') === 'input_text') {
                    $parts[] = ['type' => 'text', 'text' => (string) $part['text']];
                } elseif (($part['type'] ?? '') === 'input_image') {
                    $parts[] = ['type' => 'image_url', 'image_url' => ['url' => (string) $part['image_url']]];
                }
            }
        }
        return $parts ?: (string) json_encode($input);
    }

    /* ---------- Claude Messages API (Anthropic) ---------- */

    private static function sendAnthropic(array $payload, int $timeout, array $connection, string $key): array
    {
        $model = (string) $payload['model'];
        $capabilities = self::capabilities($connection, $model);
        $format = $payload['text']['format'] ?? null;
        $request = [
            'model' => $model,
            // Thinking counts towards max_tokens; the model's own limit is the upper bound.
            'max_tokens' => min((int) ($capabilities['out'] ?? 64000),
                max(self::ANTHROPIC_MIN_OUTPUT, (int) ($payload['max_output_tokens'] ?? 0))),
            'messages' => [['role' => 'user', 'content' => self::anthropicContent($payload['input'] ?? '')]],
        ];
        if (trim((string) ($payload['instructions'] ?? '')) !== '') {
            $request['system'] = (string) $payload['instructions'];
        }
        // Effort only for models that take it, and only a level the model offers.
        $effort = $payload['reasoning']['effort'] ?? null;
        if (is_string($effort) && in_array($effort, $capabilities['effort'] ?? [], true)) {
            $request['output_config']['effort'] = $effort;
        }
        // A JSON schema becomes a structured output; JSON without schema is asked for by the prompt (JSON_MODE_MARKER).
        if (($format['type'] ?? null) === 'json_schema' && ($capabilities['json'] ?? false)) {
            $request['output_config']['format'] = ['type' => 'json_schema', 'schema' => $format['schema']];
        }
        $headers = ['Content-Type: application/json', 'x-api-key: ' . $key, 'anthropic-version: ' . self::ANTHROPIC_VERSION];
        $fallback = in_array($model, self::ANTHROPIC_FALLBACK_MODELS, true);
        if ($fallback) {
            $request['fallbacks'] = 'default';
            $headers[] = 'anthropic-beta: server-side-fallback-2026-07-01';
        }
        $url = self::baseUrl($connection) . '/messages';
        $result = self::post($url, $headers, $request, $timeout);
        // A service that does not take the fallback or the schema gets the request once more without them.
        if ($result['status'] === 400 && ($fallback || isset($request['output_config']['format']))) {
            unset($request['fallbacks'], $request['output_config']['format']);
            if (($request['output_config'] ?? null) === []) {
                unset($request['output_config']);
            }
            $result = self::post($url, array_values(array_filter($headers, static fn(string $header): bool
                => !str_starts_with($header, 'anthropic-beta:'))), $request, $timeout);
        }
        $response = json_decode((string) $result['raw'], true);
        $text = [];
        foreach (is_array($response['content'] ?? null) ? $response['content'] : [] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text[] = (string) ($block['text'] ?? '');
            }
        }
        $result['text'] = self::withoutCodeFence(implode("\n", $text));
        $result['usage'] = ['input_tokens' => (int) ($response['usage']['input_tokens'] ?? 0),
            'output_tokens' => (int) ($response['usage']['output_tokens'] ?? 0)];
        $stop = (string) ($response['stop_reason'] ?? '');
        $result['incomplete'] = in_array($stop, ['refusal', 'max_tokens'], true) ? $stop : '';
        if ($stop === 'refusal') {
            $result['text'] = '';
        }
        return $result;
    }

    /** A Responses API input (text, or messages with text and images) as content blocks of the Messages API. */
    private static function anthropicContent(mixed $input): string|array
    {
        if (is_string($input)) {
            return $input;
        }
        $blocks = [];
        foreach (is_array($input) ? $input : [] as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $part) {
                if (($part['type'] ?? '') === 'input_text') {
                    $blocks[] = ['type' => 'text', 'text' => (string) $part['text']];
                } elseif (($part['type'] ?? '') === 'input_image') {
                    $url = (string) $part['image_url'];
                    $blocks[] = preg_match('~^data:([a-z]+/[a-z0-9.+-]+);base64,(.*)$~is', $url, $match)
                        ? ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => strtolower($match[1]), 'data' => $match[2]]]
                        : ['type' => 'image', 'source' => ['type' => 'url', 'url' => $url]];
                }
            }
        }
        return $blocks ?: (string) json_encode($input);
    }

    /** JSON answers sometimes come in a Markdown code block; the plugin reads the JSON inside. */
    private static function withoutCodeFence(string $text): string
    {
        return preg_match('/^\s*```(?:json)?\s*\n(.*)\n\s*```\s*$/s', $text, $match) ? $match[1] : $text;
    }

    /* ---------- models and their capabilities ---------- */

    /** The capabilities of a model as detected for a connection, or a guess from the model name. */
    public static function capabilities(array $connection, string $model): array
    {
        foreach (ilLearningPageAssistantConnections::models($connection['id'])['models'] as $entry) {
            if (($entry['id'] ?? '') === $model) {
                return $entry;
            }
        }
        return self::guess($connection['provider'], $model);
    }

    /**
     * Asks the service of a connection which models it offers and what they can do: the label, whether it reads
     * images ("vision"), gives answers in a JSON schema ("json"), which effort levels it takes ("effort") and how many
     * tokens it may answer with ("out"). The Claude API reports these; for other services they are derived from the
     * model name. Returns null if the service could not be asked.
     *
     * @return ?list<array{id: string, label: string, vision: bool, json: bool, effort: list<string>, out?: int}>
     */
    public static function models(array $connection, string $key): ?array
    {
        $anthropic = $connection['provider'] === 'anthropic';
        $headers = $anthropic ? ['x-api-key: ' . $key, 'anthropic-version: ' . self::ANTHROPIC_VERSION] : ['Authorization: Bearer ' . $key];
        $models = [];
        $after = '';
        // The Claude API lists in pages; other services list everything at once.
        for ($page = 0; $page < 5; $page++) {
            $curl = curl_init(self::baseUrl($connection) . '/models' . ($anthropic ? '?limit=100' . ($after !== '' ? '&after_id=' . rawurlencode($after) : '') : ''));
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
            $raw = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            $response = $status === 200 && is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($response)) {
                ilLearningPageAssistantLog::warning('Model list of connection "' . $connection['name'] . '" unavailable: HTTP ' . $status);
                return $page === 0 ? null : $models;
            }
            foreach (is_array($response['data'] ?? null) ? $response['data'] : [] as $entry) {
                $id = is_array($entry) && is_string($entry['id'] ?? null) ? $entry['id'] : '';
                if (!ilLearningPageAssistantConnections::validModel($id)) {
                    continue;
                }
                if ($anthropic) {
                    $models[] = self::anthropicModel($entry);
                } elseif (!preg_match('/-\d{4}-\d{2}-\d{2}$|-\d{4}$/', $id) && !preg_match('/audio|realtime|tts|transcribe|whisper|dall-e|image|embed|rerank|(?<![a-z0-9])bge|(?<![a-z0-9])e5-|moderation|search|davinci|babbage|codex/i', $id)) {
                    // Text models only: no audio, image, speech, embedding, reranker or moderation models (gateways list
                    // embedding models such as BAAI/bge-m3 or intfloat/e5-mistral-7b-instruct), and no dated snapshots.
                    $models[] = self::guess($connection['provider'], $id);
                }
            }
            if (!$anthropic || !($response['has_more'] ?? false) || !is_string($response['last_id'] ?? null)) {
                break;
            }
            $after = $response['last_id'];
        }
        if (!$anthropic) {
            // GPT models first, then the o models, then others; within each, the newest names first.
            $family = static fn(string $id): int => str_starts_with($id, 'gpt-') ? 0 : (preg_match('/^o\d/', $id) ? 1 : 2);
            usort($models, static fn(array $a, array $b): int => [$family($a['id']), strnatcasecmp($b['id'], $a['id'])]
                <=> [$family($b['id']), 0]);
        }
        return $models;
    }

    /** A model of the Claude API with the capabilities it reports. */
    private static function anthropicModel(array $entry): array
    {
        $capabilities = is_array($entry['capabilities'] ?? null) ? $entry['capabilities'] : [];
        $efforts = [];
        foreach (['low', 'medium', 'high'] as $level) {
            if (($capabilities['effort'][$level]['supported'] ?? false) === true) {
                $efforts[] = $level;
            }
        }
        $model = [
            'id' => (string) $entry['id'],
            'label' => mb_substr((string) ($entry['display_name'] ?? $entry['id']), 0, 60),
            'vision' => ($capabilities['image_input']['supported'] ?? false) === true,
            'json' => ($capabilities['structured_outputs']['supported'] ?? false) === true,
            'effort' => $efforts,
        ];
        if (is_int($entry['max_tokens'] ?? null) && $entry['max_tokens'] > 0) {
            $model['out'] = $entry['max_tokens'];
        }
        return $model;
    }

    private static function isClaude(string $model): bool
    {
        return str_starts_with(strtolower($model), 'claude');
    }

    /** Capabilities derived from a model name, for services that do not report them. */
    private static function guess(string $provider, string $model): array
    {
        $reasoning = $provider === 'openai' && preg_match(self::OPENAI_REASONING, $model);
        $claude = $provider === 'anthropic' || ($provider === 'noirdoc' && self::isClaude($model));
        return [
            'id' => $model,
            'label' => $model,
            // Gateways in front of several services (OpenAI-compatible) name Claude and Gemini models as well.
            'vision' => $provider === 'anthropic' || (bool) preg_match('/gpt-4o|gpt-4\.1|gpt-(?:[5-9]|\d{2})|^o[34]|claude|gemini|gemma-[3-9]|vision|vl\b|pixtral|llava/i', $model),
            'json' => !in_array($provider, ['compatible', 'noirdoc'], true) || (bool) preg_match('/gpt|claude|gemini|gemma|mistral|qwen|llama-3|deepseek/i', $model),
            'effort' => $reasoning || $claude ? ['low', 'medium', 'high'] : [],
        ];
    }

    /* ---------- HTTP ---------- */

    /** Posts JSON and returns status, raw answer, timing and the error code and parameter of a failed request. */
    private static function post(string $url, array $headers, array $body, int $timeout): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        ]);
        $started = microtime(true);
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_errno($curl);
        curl_close($curl);
        $error = is_string($raw) ? (json_decode($raw, true)['error'] ?? []) : [];
        $error = is_array($error) ? $error : [];
        $code = $error['code'] ?? $error['type'] ?? '';
        $parameter = $error['param'] ?? '';
        return [
            'status' => $status,
            'curl_error' => $curlError,
            'seconds' => microtime(true) - $started,
            'payload' => $body,
            'raw' => is_string($raw) ? $raw : null,
            'text' => '',
            'usage' => ['input_tokens' => 0, 'output_tokens' => 0],
            'error_code' => is_string($code) ? (string) preg_replace('/[^a-z0-9_-]/i', '', substr($code, 0, 80)) : '',
            'parameter' => is_string($parameter) ? (string) preg_replace('/[^a-z0-9_.\[\]-]/i', '', substr($parameter, 0, 80)) : '',
            'incomplete' => '',
        ];
    }
}
