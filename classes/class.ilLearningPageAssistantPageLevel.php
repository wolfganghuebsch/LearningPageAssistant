<?php

declare(strict_types=1);

/**
 * The target level of each learning page: suggested by the AI when a document is imported, confirmed or changed by
 * the teacher in the chat. Later optimisations of the page use it instead of asking again.
 *
 * The level is stored by its name, as the administration defines the levels (ilLearningPageAssistantPlugin::levels()).
 */
final class ilLearningPageAssistantPageLevel
{
    private const TABLE = 'xlpa_page_level';

    /** Who set the level. */
    public const SOURCE_AI = 'ai';
    public const SOURCE_TEACHER = 'teacher';

    /** Creates the table; called by the database update of the plugin. */
    public static function createTable(ilDBInterface $db): void
    {
        if ($db->tableExists(self::TABLE)) {
            return;
        }
        $db->createTable(self::TABLE, [
            'page_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
            'level' => ['type' => 'text', 'length' => 200, 'notnull' => true, 'default' => ''],
            'reason' => ['type' => 'text', 'length' => 1000, 'notnull' => false],
            'source' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => self::SOURCE_AI],
            'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
            'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        ]);
        $db->addPrimaryKey(self::TABLE, ['page_id']);
    }

    /**
     * The stored level of a page, or null.
     *
     * @return array{level: string, reason: string, source: string, updated: int}|null
     */
    public static function get(int $pageId): ?array
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !$db->tableExists(self::TABLE)) {
            return null;
        }
        $row = $db->fetchAssoc($db->queryF('SELECT level, reason, source, updated FROM ' . self::TABLE . ' WHERE page_id = %s',
            ['integer'], [$pageId]));
        return $row ? ['level' => (string) $row['level'], 'reason' => (string) $row['reason'],
            'source' => (string) $row['source'], 'updated' => (int) $row['updated']] : null;
    }

    /** Stores the level of a page; an empty level removes it, so that the next optimisation asks again. */
    public static function set(int $pageId, string $level, string $reason, string $source, int $userId): void
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !$db->tableExists(self::TABLE)) {
            return;
        }
        $level = trim($level);
        if ($level === '') {
            $db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE page_id = %s', ['integer'], [$pageId]);
            return;
        }
        $db->replace(self::TABLE, ['page_id' => ['integer', $pageId]], [
            'level' => ['text', mb_substr($level, 0, 200)],
            'reason' => ['text', mb_substr(ilLearningPageAssistantPlugin::storable(trim($reason)), 0, 1000)],
            'source' => ['text', $source === self::SOURCE_TEACHER ? self::SOURCE_TEACHER : self::SOURCE_AI],
            'usr_id' => ['integer', $userId],
            'updated' => ['integer', time()],
        ]);
    }

    /** Whether a name is one of the levels of the administration. */
    public static function known(string $level): bool
    {
        return in_array(trim($level), array_column(ilLearningPageAssistantPlugin::levels(), 'name'), true);
    }
}
