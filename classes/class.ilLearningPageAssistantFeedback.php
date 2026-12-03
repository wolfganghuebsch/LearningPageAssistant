<?php

declare(strict_types=1);

/**
 * Feedback and wishes that teachers send from the workspace; the administration reads them as one text.
 */
final class ilLearningPageAssistantFeedback
{
    private const TABLE = 'xlpa_feedback';
    public const LENGTH = 4000;

    /**
     * The table is also created here if it is still missing: ILIAS 10 only offers a plugin update after its setup
     * has re-read the plugins, which a school's administrator cannot always do from the web interface.
     */
    public static function available(): bool
    {
        global $DIC;
        $db = $DIC->database();
        if ($db->tableExists(self::TABLE)) {
            return true;
        }
        try {
            $db->createTable(self::TABLE, [
                'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
                'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'page_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
                'feedback' => ['type' => 'clob', 'notnull' => false],
                'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
            ]);
            $db->addPrimaryKey(self::TABLE, ['id']);
            $db->createSequence(self::TABLE);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant feedback table: ' . $error->getMessage());
        }
        return $db->tableExists(self::TABLE);
    }

    public static function add(int $userId, int $refId, int $pageId, mixed $text): bool
    {
        global $DIC;
        if (!is_string($text) || !self::available()) {
            return false;
        }
        $text = ilLearningPageAssistantPlugin::storable(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? ''));
        if ($text === '' || mb_strlen($text) > self::LENGTH) {
            return false;
        }
        $db = $DIC->database();
        $db->insert(self::TABLE, [
            'id' => ['integer', $db->nextId(self::TABLE)], 'usr_id' => ['integer', $userId],
            'ref_id' => ['integer', $refId], 'page_id' => ['integer', $pageId],
            'feedback' => ['clob', $text], 'created' => ['integer', time()],
        ]);
        return true;
    }

    /** All entries, newest first, as one readable text. */
    public static function asText(): string
    {
        global $DIC;
        if (!self::available()) {
            return '';
        }
        $db = $DIC->database();
        $result = $db->query('SELECT usr_id, ref_id, page_id, feedback, created FROM ' . self::TABLE . ' ORDER BY id DESC');
        $entries = [];
        while ($row = $db->fetchAssoc($result)) {
            $name = ilObjUser::_lookupName((int) $row['usr_id']);
            $who = trim(($name['firstname'] ?? '') . ' ' . ($name['lastname'] ?? '')) . (($name['login'] ?? '') !== '' ? ' (' . $name['login'] . ')' : '');
            $where = (int) $row['ref_id'] > 0 ? ilObject::_lookupTitle(ilObject::_lookupObjId((int) $row['ref_id'])) : '';
            if ((int) $row['page_id'] > 0) {
                $where .= ' / ' . ilLMObject::_lookupTitle((int) $row['page_id']);
            }
            $entries[] = date('d.m.Y H:i', (int) $row['created']) . ' · ' . $who . ($where !== '' ? ' · ' . $where : '')
                . "\n" . trim((string) $row['feedback']);
        }
        return implode("\n\n-----\n\n", $entries);
    }

    public static function count(): int
    {
        global $DIC;
        if (!self::available()) {
            return 0;
        }
        $row = $DIC->database()->fetchAssoc($DIC->database()->query('SELECT COUNT(*) cnt FROM ' . self::TABLE));
        return (int) ($row['cnt'] ?? 0);
    }

    public static function clear(): void
    {
        global $DIC;
        if (self::available()) {
            $DIC->database()->manipulate('DELETE FROM ' . self::TABLE);
        }
    }
}
