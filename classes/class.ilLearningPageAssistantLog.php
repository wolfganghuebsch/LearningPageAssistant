<?php

declare(strict_types=1);

/**
 * The log of the plugin, shown in the administration (tab "Log").
 *
 * Every entry goes to the plugin's own table, so that administrators see errors, warnings and notable events of the
 * plugin in one place without access to the server, and also to the ILIAS log as before. Entries hold technical
 * information only (what happened, durations, error codes): never page content, prompts or credentials.
 *
 * The table keeps the newest MAX_ENTRIES entries; older ones are removed now and then while writing.
 */
final class ilLearningPageAssistantLog
{
    public const TABLE = 'xlpa_log';

    public const ERROR = 'error';
    public const WARNING = 'warning';
    public const INFO = 'info';

    /** Number of entries the table keeps. */
    private const MAX_ENTRIES = 5000;

    /** Longest message stored; longer messages are shortened. */
    private const MAX_LENGTH = 4000;

    public static function error(string $message): void
    {
        self::write(self::ERROR, $message);
    }

    public static function warning(string $message): void
    {
        self::write(self::WARNING, $message);
    }

    public static function info(string $message): void
    {
        self::write(self::INFO, $message);
    }

    /** Whether the table exists, remembered for the request. */
    private static ?bool $available = null;

    /**
     * Whether the table exists. The database update of the plugin creates it (sql/dbupdate.php, step 7); if that has
     * not run yet, it is created here, like the other tables of the plugin, so the log works right after an upload.
     */
    public static function available(): bool
    {
        global $DIC;
        if (self::$available !== null) {
            return self::$available;
        }
        try {
            $db = $DIC->database();
            if (!$db->tableExists(self::TABLE)) {
                $db->createTable(self::TABLE, [
                    'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
                    'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                    'level' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'info'],
                    'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                    'message' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
                ]);
                $db->addPrimaryKey(self::TABLE, ['id']);
                $db->addIndex(self::TABLE, ['level'], 'i1');
                $db->createSequence(self::TABLE);
            }
            return self::$available = $db->tableExists(self::TABLE);
        } catch (Throwable $error) {
            error_log('Learning Page Assistant: creating the plugin log failed: ' . $error->getMessage());
            return self::$available = false;
        }
    }

    /**
     * The newest entries, optionally of one level only.
     *
     * @return list<array{created: int, level: string, usr_id: int, message: string}>
     */
    public static function entries(?string $level = null, int $limit = 300): array
    {
        global $DIC;
        if (!self::available()) {
            return [];
        }
        $db = $DIC->database();
        $db->setLimit($limit, 0);
        $result = $db->query('SELECT created, level, usr_id, message FROM ' . self::TABLE
            . ($level !== null ? ' WHERE level = ' . $db->quote($level, 'text') : '') . ' ORDER BY id DESC');
        $entries = [];
        while ($row = $db->fetchAssoc($result)) {
            $entries[] = ['created' => (int) $row['created'], 'level' => (string) $row['level'],
                'usr_id' => (int) $row['usr_id'], 'message' => (string) $row['message']];
        }
        return $entries;
    }

    /** Number of entries per level, e.g. ['error' => 3, 'warning' => 10, 'info' => 120]. */
    public static function counts(): array
    {
        global $DIC;
        $counts = [self::ERROR => 0, self::WARNING => 0, self::INFO => 0];
        if (!self::available()) {
            return $counts;
        }
        $db = $DIC->database();
        $result = $db->query('SELECT level, COUNT(*) AS number FROM ' . self::TABLE . ' GROUP BY level');
        while ($row = $db->fetchAssoc($result)) {
            $counts[(string) $row['level']] = (int) $row['number'];
        }
        return $counts;
    }

    public static function clear(): void
    {
        global $DIC;
        if (self::available()) {
            $DIC->database()->manipulate('DELETE FROM ' . self::TABLE);
        }
    }

    private static function write(string $level, string $message): void
    {
        global $DIC;
        // The plugin name is shown by the tab itself; older messages carried it as a prefix.
        $message = trim((string) preg_replace('/^(?:Learning Page Assistant:|LearningPageAssistant)\s*/', '', $message));
        $message = ilLearningPageAssistantPlugin::storable(mb_strimwidth($message, 0, self::MAX_LENGTH, '…'));

        // The run history shows the messages of its request next to the AI requests.
        ilLearningPageAssistantTrace::note($level, $message);

        // The ILIAS log keeps receiving every entry, as before.
        try {
            $logger = $DIC->logger()->root();
            match ($level) {
                self::ERROR => $logger->error('Learning Page Assistant: ' . $message),
                self::WARNING => $logger->warning('Learning Page Assistant: ' . $message),
                default => $logger->info('Learning Page Assistant: ' . $message),
            };
        } catch (Throwable) {
            error_log('Learning Page Assistant: ' . $message);
        }

        // A failing log must never break the action that is being logged.
        try {
            if (!self::available()) {
                return;
            }
            $db = $DIC->database();
            $user = isset($DIC['ilUser']) ? (int) $DIC->user()->getId() : 0;
            $db->insert(self::TABLE, [
                'id' => ['integer', $db->nextId(self::TABLE)],
                'created' => ['integer', time()],
                'level' => ['text', $level],
                'usr_id' => ['integer', $user],
                'message' => ['text', $message],
            ]);
            if (random_int(1, 50) === 1) {
                self::prune();
            }
        } catch (Throwable $error) {
            error_log('Learning Page Assistant: writing the plugin log failed: ' . $error->getMessage());
        }
    }

    /** Removes all but the newest MAX_ENTRIES entries. */
    private static function prune(): void
    {
        global $DIC;
        $db = $DIC->database();
        $db->setLimit(1, self::MAX_ENTRIES);
        $row = $db->fetchAssoc($db->query('SELECT id FROM ' . self::TABLE . ' ORDER BY id DESC'));
        if ($row !== null) {
            $db->manipulate('DELETE FROM ' . self::TABLE . ' WHERE id <= ' . $db->quote((int) $row['id'], 'integer'));
        }
    }
}
