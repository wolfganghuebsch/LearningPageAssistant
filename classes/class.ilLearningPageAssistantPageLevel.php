<?php

declare(strict_types=1);

/**
 * The target level of each learning page: suggested by the AI when a document is imported, confirmed or changed by
 * the teacher in the chat. Later optimisations of the page use it instead of asking again.
 *
 * The level is stored by its name, as the administration defines the levels (ilLearningPageAssistantPlugin::levels()).
 *
 * A change of level is always computed from the same starting version of the page (the "base"), never level on level,
 * so that raising the level again loses nothing. The base is the page as it was when it first got a level. Its content
 * is not copied: ILIAS keeps every saved version of a page in its history (table page_history, one row per version,
 * dated with the time of that version), so the base is found by that date and checked by a hash of its content.
 * The essential steps of the assistant saved on the page since (building blocks, packages, model solutions, own
 * requests) are kept here too, so that they can run again on the new level.
 *
 * The version of a page right after an import is recorded the same way (date and hash), so that the teacher can go
 * back to it; pages made by hand have none.
 */
final class ilLearningPageAssistantPageLevel
{
    private const TABLE = 'xlpa_page_level';

    /** Who set the level. */
    public const SOURCE_AI = 'ai';
    public const SOURCE_TEACHER = 'teacher';

    /** How many steps are kept per page; the oldest go first. */
    private const MAX_STEPS = 20;

    /** Adds the columns of the base and the steps; called by the database update of the plugin. */
    public static function addBaseColumns(ilDBInterface $db): void
    {
        if (!$db->tableExists(self::TABLE)) {
            return;
        }
        $columns = [
            'base_level' => ['type' => 'text', 'length' => 200, 'notnull' => false],
            'base_change' => ['type' => 'text', 'length' => 30, 'notnull' => false],
            'base_hash' => ['type' => 'text', 'length' => 64, 'notnull' => false],
            'steps' => ['type' => 'clob', 'notnull' => false],
        ];
        foreach ($columns as $name => $definition) {
            if (!$db->tableColumnExists(self::TABLE, $name)) {
                $db->addTableColumn(self::TABLE, $name, $definition);
            }
        }
    }

    /** Adds the columns of the import version; called by the database update of the plugin. */
    public static function addImportColumns(ilDBInterface $db): void
    {
        if (!$db->tableExists(self::TABLE)) {
            return;
        }
        foreach (['import_change' => 30, 'import_hash' => 64] as $name => $length) {
            if (!$db->tableColumnExists(self::TABLE, $name)) {
                $db->addTableColumn(self::TABLE, $name, ['type' => 'text', 'length' => $length, 'notnull' => false]);
            }
        }
    }

    /** Adds the column of the page plan the import used; called by the database update of the plugin. */
    public static function addPlanColumn(ilDBInterface $db): void
    {
        if ($db->tableExists(self::TABLE) && !$db->tableColumnExists(self::TABLE, 'page_plan')) {
            $db->addTableColumn(self::TABLE, 'page_plan', ['type' => 'text', 'length' => 40, 'notnull' => false]);
        }
    }

    /** Adds the column of the pattern page the teacher chose for a page; called by the database update of the plugin. */
    public static function addPatternColumn(ilDBInterface $db): void
    {
        if ($db->tableExists(self::TABLE) && !$db->tableColumnExists(self::TABLE, 'page_pattern')) {
            $db->addTableColumn(self::TABLE, 'page_pattern', ['type' => 'text', 'length' => 40, 'notnull' => false]);
        }
    }

    /** Adds the column of the language of the page's content; called by the database update of the plugin. */
    public static function addLanguageColumn(ilDBInterface $db): void
    {
        if ($db->tableExists(self::TABLE) && !$db->tableColumnExists(self::TABLE, 'content_lang')) {
            $db->addTableColumn(self::TABLE, 'content_lang', ['type' => 'text', 'length' => 12, 'notnull' => false]);
        }
    }

    /**
     * Records the language of a page's content (an ISO 639-1 code, see ilLearningPageAssistantContentLanguage).
     * A page without a row gets one.
     */
    public static function setPageLanguage(int $pageId, string $language): void
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !$db->tableExists(self::TABLE) || !$db->tableColumnExists(self::TABLE, 'content_lang')) {
            return;
        }
        $value = ['content_lang' => ['text', mb_substr($language, 0, 12)]];
        if (self::rowExists($db, $pageId)) {
            $db->update(self::TABLE, $value, ['page_id' => ['integer', $pageId]]);
            return;
        }
        $db->insert(self::TABLE, ['page_id' => ['integer', $pageId], 'level' => ['text', ''], 'source' => ['text', self::SOURCE_AI],
            'usr_id' => ['integer', $DIC->user()->getId()], 'updated' => ['integer', time()], 'steps' => ['clob', '[]']] + $value);
    }

    /** The language of a page's content as recorded, or ''. */
    public static function pageLanguage(int $pageId): string
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !$db->tableExists(self::TABLE) || !$db->tableColumnExists(self::TABLE, 'content_lang')) {
            return '';
        }
        $row = $db->fetchAssoc($db->queryF('SELECT content_lang FROM ' . self::TABLE . ' WHERE page_id = %s', ['integer'], [$pageId]));
        return is_array($row) ? (string) ($row['content_lang'] ?? '') : '';
    }

    /**
     * Records the pattern page the teacher chose for a page in the chat (key of ilLearningPageAssistantPattern), or ''
     * to follow the page plan again. It takes the place of the pattern page of the page plan for this page only.
     * A page without a row (made by hand, never given a level) gets one.
     */
    public static function setPagePattern(int $pageId, string $patternKey): void
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !$db->tableExists(self::TABLE) || !$db->tableColumnExists(self::TABLE, 'page_pattern')) {
            return;
        }
        $value = ['page_pattern' => ['text', mb_substr($patternKey, 0, 40)]];
        if (self::rowExists($db, $pageId)) {
            $db->update(self::TABLE, $value, ['page_id' => ['integer', $pageId]]);
            return;
        }
        $db->insert(self::TABLE, ['page_id' => ['integer', $pageId], 'level' => ['text', ''], 'source' => ['text', self::SOURCE_TEACHER],
            'usr_id' => ['integer', $DIC->user()->getId()], 'updated' => ['integer', time()], 'steps' => ['clob', '[]']] + $value);
    }

    /** The pattern page the teacher chose for a page, or '' (then the page plan decides). */
    public static function pagePattern(int $pageId): string
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !$db->tableExists(self::TABLE) || !$db->tableColumnExists(self::TABLE, 'page_pattern')) {
            return '';
        }
        $row = $db->fetchAssoc($db->queryF('SELECT page_pattern FROM ' . self::TABLE . ' WHERE page_id = %s', ['integer'], [$pageId]));
        return is_array($row) ? (string) ($row['page_pattern'] ?? '') : '';
    }

    /**
     * Adds the columns of why a page has its page plan: the reason the AI gave for its choice at the import, and who
     * chose it (ai, setting, teacher); called by the database update of the plugin.
     */
    public static function addPlanReasonColumns(ilDBInterface $db): void
    {
        if (!$db->tableExists(self::TABLE)) {
            return;
        }
        if (!$db->tableColumnExists(self::TABLE, 'page_plan_reason')) {
            $db->addTableColumn(self::TABLE, 'page_plan_reason', ['type' => 'text', 'length' => 400, 'notnull' => false]);
        }
        if (!$db->tableColumnExists(self::TABLE, 'page_plan_source')) {
            $db->addTableColumn(self::TABLE, 'page_plan_source', ['type' => 'text', 'length' => 10, 'notnull' => false]);
        }
    }

    /** Who chose the page plan of a page: the AI at the import, the administration (one page plan for all), the teacher. */
    public const PLAN_AI = 'ai';
    public const PLAN_SETTING = 'setting';
    public const PLAN_TEACHER = 'teacher';

    /**
     * Records the page plan of a page (key of ilLearningPageAssistantPagePlans), so that later optimisations and
     * "Musterseite anwenden" apply its structure and its pattern page (ilLearningPageAssistantPattern::forPagePlan()),
     * with the reason of the AI and who chose it. The import calls it after captureImport(); the teacher changes it in
     * the chat. A page without a row (made by hand) gets one.
     */
    public static function setPagePlan(int $pageId, string $planKey, string $reason = '', string $source = self::PLAN_AI): void
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || $planKey === '' || !$db->tableExists(self::TABLE) || !$db->tableColumnExists(self::TABLE, 'page_plan')) {
            return;
        }
        $value = ['page_plan' => ['text', mb_substr($planKey, 0, 40)]];
        if ($db->tableColumnExists(self::TABLE, 'page_plan_reason')) {
            $value['page_plan_reason'] = ['text', mb_substr(trim($reason), 0, 400)];
            $value['page_plan_source'] = ['text', in_array($source, [self::PLAN_AI, self::PLAN_SETTING, self::PLAN_TEACHER], true) ? $source : self::PLAN_AI];
        }
        if (self::rowExists($db, $pageId)) {
            $db->update(self::TABLE, $value, ['page_id' => ['integer', $pageId]]);
            return;
        }
        $db->insert(self::TABLE, ['page_id' => ['integer', $pageId], 'level' => ['text', ''], 'source' => ['text', self::SOURCE_TEACHER],
            'usr_id' => ['integer', $DIC->user()->getId()], 'updated' => ['integer', time()], 'steps' => ['clob', '[]']] + $value);
    }

    /**
     * Why a page has its page plan: the reason of the AI ('' when none was recorded) and who chose it ('' for pages
     * imported before this was recorded).
     *
     * @return array{reason: string, source: string}
     */
    public static function pagePlanReason(int $pageId): array
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !$db->tableExists(self::TABLE) || !$db->tableColumnExists(self::TABLE, 'page_plan_reason')) {
            return ['reason' => '', 'source' => ''];
        }
        $row = $db->fetchAssoc($db->queryF('SELECT page_plan_reason, page_plan_source FROM ' . self::TABLE . ' WHERE page_id = %s',
            ['integer'], [$pageId]));
        return ['reason' => is_array($row) ? (string) ($row['page_plan_reason'] ?? '') : '',
            'source' => is_array($row) ? (string) ($row['page_plan_source'] ?? '') : ''];
    }

    /** The page plan the import of a page used, or '' for a page made by hand or imported before it was recorded. */
    public static function pagePlan(int $pageId): string
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !$db->tableExists(self::TABLE) || !$db->tableColumnExists(self::TABLE, 'page_plan')) {
            return '';
        }
        $row = $db->fetchAssoc($db->queryF('SELECT page_plan FROM ' . self::TABLE . ' WHERE page_id = %s', ['integer'], [$pageId]));
        return is_array($row) ? (string) ($row['page_plan'] ?? '') : '';
    }

    /** Whether the database update with the import columns has run. */
    private static function hasImport(ilDBInterface $db): bool
    {
        return $db->tableExists(self::TABLE) && $db->tableColumnExists(self::TABLE, 'import_hash');
    }

    /** Records the page as it is saved now as its import version (called right after an import wrote the page). */
    public static function captureImport(int $pageId): void
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !self::hasImport($db)) {
            return;
        }
        $page = self::pageRow($db, $pageId);
        if ($page === null) {
            return;
        }
        $values = ['import_change' => ['text', (string) $page['last_change']], 'import_hash' => ['text', hash('sha256', (string) $page['content'])]];
        if (self::rowExists($db, $pageId)) {
            $db->update(self::TABLE, $values, ['page_id' => ['integer', $pageId]]);
            return;
        }
        $db->insert(self::TABLE, ['page_id' => ['integer', $pageId], 'level' => ['text', ''], 'source' => ['text', self::SOURCE_AI],
            'usr_id' => ['integer', $DIC->user()->getId()], 'updated' => ['integer', time()], 'steps' => ['clob', '[]']] + $values);
    }

    /**
     * Whether the page came from an import and whether it changed since: null for a page made by hand.
     *
     * @return array{changed: bool}|null
     */
    public static function importState(int $pageId): ?array
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !self::hasImport($db)) {
            return null;
        }
        $row = $db->fetchAssoc($db->queryF('SELECT import_hash FROM ' . self::TABLE . ' WHERE page_id = %s', ['integer'], [$pageId]));
        if (!is_array($row) || (string) $row['import_hash'] === '') {
            return null;
        }
        $page = self::pageRow($db, $pageId);
        return ['changed' => $page === null || !hash_equals((string) $row['import_hash'], hash('sha256', (string) $page['content']))];
    }

    /** The content of the page right after its import (from the page itself or the ILIAS history), or null. */
    public static function importContent(int $pageId): ?string
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !self::hasImport($db)) {
            return null;
        }
        $row = $db->fetchAssoc($db->queryF('SELECT import_change, import_hash FROM ' . self::TABLE . ' WHERE page_id = %s', ['integer'], [$pageId]));
        return is_array($row) && (string) $row['import_hash'] !== ''
            ? self::versionContent($db, $pageId, (string) $row['import_change'], (string) $row['import_hash']) : null;
    }

    /**
     * A saved version of a page by its date and hash: the page itself while it is still that version, otherwise the
     * entry of the ILIAS history with that date. Null if ILIAS no longer has it or the content is not the recorded one.
     */
    private static function versionContent(ilDBInterface $db, int $pageId, string $change, string $hash): ?string
    {
        $page = self::pageRow($db, $pageId);
        if ($page !== null && hash_equals($hash, hash('sha256', (string) $page['content']))) {
            return (string) $page['content'];
        }
        $result = $db->queryF("SELECT content FROM page_history WHERE page_id = %s AND parent_type = 'lm' AND lang = '-' AND hdate = %s"
            . ' ORDER BY nr DESC', ['integer', 'timestamp'], [$pageId, $change]);
        while ($row = $db->fetchAssoc($result)) {
            if (hash_equals($hash, hash('sha256', (string) $row['content']))) {
                return (string) $row['content'];
            }
        }
        return null;
    }

    /** Whether the database update with the base columns has run. */
    private static function hasBase(ilDBInterface $db): bool
    {
        return $db->tableExists(self::TABLE) && $db->tableColumnExists(self::TABLE, 'base_hash');
    }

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
        // A row may only hold the base of a page whose level was taken away again.
        return $row && (string) $row['level'] !== '' ? ['level' => (string) $row['level'], 'reason' => (string) $row['reason'],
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
            // The base and the steps stay: the next level is computed from the same starting version.
            if (self::base($pageId) !== null) {
                $db->manipulateF('UPDATE ' . self::TABLE . ' SET level = %s, updated = %s WHERE page_id = %s',
                    ['text', 'integer', 'integer'], ['', time(), $pageId]);
            } else {
                $db->manipulateF('DELETE FROM ' . self::TABLE . ' WHERE page_id = %s', ['integer'], [$pageId]);
            }
            return;
        }
        if (self::rowExists($db, $pageId)) {
            $db->update(self::TABLE, [
                'level' => ['text', mb_substr($level, 0, 200)],
                'reason' => ['text', mb_substr(ilLearningPageAssistantPlugin::storable(trim($reason)), 0, 1000)],
                'source' => ['text', $source === self::SOURCE_TEACHER ? self::SOURCE_TEACHER : self::SOURCE_AI],
                'usr_id' => ['integer', $userId],
                'updated' => ['integer', time()],
            ], ['page_id' => ['integer', $pageId]]);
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

    private static function rowExists(ilDBInterface $db, int $pageId): bool
    {
        return (bool) $db->fetchAssoc($db->queryF('SELECT page_id FROM ' . self::TABLE . ' WHERE page_id = %s', ['integer'], [$pageId]));
    }

    /** The saved row of a learning module page in ILIAS (content and the time of its last change), or null. */
    private static function pageRow(ilDBInterface $db, int $pageId): ?array
    {
        $row = $db->fetchAssoc($db->queryF("SELECT content, last_change FROM page_object WHERE page_id = %s AND parent_type = 'lm'"
            . " AND lang = '-'", ['integer'], [$pageId]));
        return is_array($row) && trim((string) $row['content']) !== '' ? $row : null;
    }

    /**
     * The base of a page: its level, the time of that version and the hash of its content; null if there is none.
     *
     * @return array{level: string, change: string, hash: string}|null
     */
    public static function base(int $pageId): ?array
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !self::hasBase($db)) {
            return null;
        }
        $row = $db->fetchAssoc($db->queryF('SELECT base_level, base_change, base_hash FROM ' . self::TABLE . ' WHERE page_id = %s',
            ['integer'], [$pageId]));
        if (!is_array($row) || (string) $row['base_hash'] === '') {
            return null;
        }
        return ['level' => (string) $row['base_level'], 'change' => (string) $row['base_change'], 'hash' => (string) $row['base_hash']];
    }

    /**
     * Takes the page as it is saved now as its base, with the level it is written for. Without $replace only a page
     * without a base gets one (the first version with a level); with it the current page becomes the new base and the
     * steps start again, because they are already part of it.
     */
    public static function captureBase(int $pageId, string $level, bool $replace = false): void
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !self::hasBase($db) || (!$replace && self::base($pageId) !== null)) {
            return;
        }
        $page = self::pageRow($db, $pageId);
        if ($page === null) {
            return;
        }
        $values = [
            'base_level' => ['text', mb_substr(trim($level), 0, 200)],
            'base_change' => ['text', (string) $page['last_change']],
            'base_hash' => ['text', hash('sha256', (string) $page['content'])],
        ];
        if ($replace) {
            $values['steps'] = ['clob', '[]'];
        }
        if (self::rowExists($db, $pageId)) {
            $db->update(self::TABLE, $values, ['page_id' => ['integer', $pageId]]);
            return;
        }
        $db->insert(self::TABLE, ['page_id' => ['integer', $pageId], 'level' => ['text', ''], 'source' => ['text', self::SOURCE_TEACHER],
            'usr_id' => ['integer', $DIC->user()->getId()], 'updated' => ['integer', time()], 'steps' => ['clob', '[]']] + $values);
    }

    /**
     * The content of the base: the saved page itself while it is still that version, otherwise the version in the
     * ILIAS history with the date of the base. Null if ILIAS no longer has it (the history was cleaned up or is switched
     * off for the learning module) or if the content is not the one recorded.
     */
    public static function baseContent(int $pageId): ?string
    {
        global $DIC;
        $db = $DIC->database();
        $base = self::base($pageId);
        return $base === null ? null : self::versionContent($db, $pageId, $base['change'], $base['hash']);
    }

    /** The essential steps saved on the page since its base, oldest first (see addSteps()). */
    public static function steps(int $pageId): array
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !self::hasBase($db)) {
            return [];
        }
        $row = $db->fetchAssoc($db->queryF('SELECT steps FROM ' . self::TABLE . ' WHERE page_id = %s', ['integer'], [$pageId]));
        $steps = is_array($row) ? json_decode((string) $row['steps'], true) : null;
        return is_array($steps) ? array_values(array_filter($steps, 'is_array')) : [];
    }

    /**
     * Adds the steps of a saved draft. A step that is already there moves to the end (it ran again); a step of kind
     * "remove" takes the building blocks it names out of the list, because they are no longer on the page.
     */
    public static function addSteps(int $pageId, array $new): void
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !$new || !self::hasBase($db) || self::base($pageId) === null) {
            return;
        }
        $steps = self::steps($pageId);
        foreach ($new as $step) {
            if (($step['kind'] ?? '') === 'remove') {
                $blocks = array_flip(is_array($step['blocks'] ?? null) ? $step['blocks'] : []);
                $steps = array_values(array_filter($steps, static fn(array $old): bool
                    => !(($old['kind'] ?? '') === 'optimize' && isset($blocks[$old['perspective'] ?? '']))));
                continue;
            }
            $key = json_encode($step);
            $steps = array_values(array_filter($steps, static fn(array $old): bool => json_encode($old) !== $key));
            $steps[] = $step;
        }
        $steps = array_slice($steps, -self::MAX_STEPS);
        $db->update(self::TABLE, ['steps' => ['clob', json_encode($steps, JSON_UNESCAPED_UNICODE)]], ['page_id' => ['integer', $pageId]]);
    }

    /**
     * Takes the optimisation steps with the given named prompts out of the remembered steps of a page, e.g. those of
     * "Musterseite anwenden" after another pattern page was chosen. $matches gets the id of a step's named prompt.
     */
    public static function forgetTemplateSteps(int $pageId, callable $matches): void
    {
        global $DIC;
        $db = $DIC->database();
        if ($pageId <= 0 || !self::hasBase($db)) {
            return;
        }
        $steps = self::steps($pageId);
        $kept = array_values(array_filter($steps, static fn(array $step): bool
            => !(is_int($step['document'] ?? null) && $matches($step['document']))));
        if (count($kept) !== count($steps)) {
            $db->update(self::TABLE, ['steps' => ['clob', json_encode($kept, JSON_UNESCAPED_UNICODE)]], ['page_id' => ['integer', $pageId]]);
        }
    }

    /** Whether a name is one of the levels of the administration. */
    public static function known(string $level): bool
    {
        return in_array(trim($level), array_column(ilLearningPageAssistantPlugin::levels(), 'name'), true);
    }
}
