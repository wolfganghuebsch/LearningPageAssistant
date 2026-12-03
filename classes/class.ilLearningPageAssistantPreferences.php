<?php

declare(strict_types=1);

/**
 * Personal preferences of a user, learned from the chat or entered by hand. Every user sees and edits only their own.
 */
final class ilLearningPageAssistantPreferences
{
    private const TABLE = 'xlpa_prefs';
    private const LIMIT = 50;
    private const LENGTH = 300;

    public static function available(): bool
    {
        global $DIC;
        return $DIC->database()->tableExists(self::TABLE);
    }

    public static function all(int $userId): array
    {
        global $DIC;
        if (!self::available()) {
            return [];
        }
        $db = $DIC->database();
        $result = $db->queryF('SELECT id, pref_text, source, updated FROM ' . self::TABLE . ' WHERE usr_id = %s ORDER BY id',
            ['integer'], [$userId]);
        $items = [];
        while ($row = $db->fetchAssoc($result)) {
            $items[] = ['id' => (int) $row['id'], 'text' => (string) $row['pref_text'],
                'source' => (string) $row['source'], 'updated' => (int) $row['updated']];
        }
        return $items;
    }

    public static function normalize(mixed $text): ?string
    {
        if (!is_string($text)) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return $text === '' || mb_strlen($text) > self::LENGTH || preg_match('/[\x00-\x1F]/', $text) ? null : $text;
    }

    public static function add(int $userId, mixed $text, string $source): ?array
    {
        global $DIC;
        $text = self::normalize($text);
        if ($text === null || !self::available()) {
            return null;
        }
        $existing = self::all($userId);
        foreach ($existing as $item) {
            if (mb_strtolower($item['text']) === mb_strtolower($text)) {
                return null;
            }
        }
        if (count($existing) >= self::LIMIT) {
            self::delete($userId, $existing[0]['id']);
        }
        $db = $DIC->database();
        $id = $db->nextId(self::TABLE);
        $db->insert(self::TABLE, [
            'id' => ['integer', $id], 'usr_id' => ['integer', $userId], 'pref_text' => ['text', $text],
            'source' => ['text', $source === 'manual' ? 'manual' : 'learned'],
            'created' => ['integer', time()], 'updated' => ['integer', time()],
        ]);
        return ['id' => $id, 'text' => $text, 'source' => $source];
    }

    public static function update(int $userId, int $id, mixed $text): bool
    {
        global $DIC;
        $text = self::normalize($text);
        if ($text === null || !self::available()) {
            return false;
        }
        return $DIC->database()->update(self::TABLE,
            ['pref_text' => ['text', $text], 'updated' => ['integer', time()]],
            ['id' => ['integer', $id], 'usr_id' => ['integer', $userId]]) > 0;
    }

    public static function delete(int $userId, int $id): void
    {
        global $DIC;
        if (self::available()) {
            $DIC->database()->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE id = %s AND usr_id = %s',
                ['integer', 'integer'], [$id, $userId]);
        }
    }

    /** Preferences as part of the instructions for the model. */
    public static function promptBlock(int $userId): string
    {
        $items = self::all($userId);
        if (!$items) {
            return '';
        }
        ilLearningPageAssistantTrace::prompt('personal preferences', implode("
", array_column($items, 'text')));
        return "\n" . ilLearningPageAssistantPlugin::prompt('personal_preferences_scope_prompt') . "\n- "
            . implode("\n- ", array_column($items, 'text'));
    }
}
