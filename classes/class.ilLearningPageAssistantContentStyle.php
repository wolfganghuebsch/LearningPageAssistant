<?php

declare(strict_types=1);

/**
 * The content styles the plugin works with. The styles themselves belong to the ILIAS administration (Layout and
 * Styles → Content Styles): there they are imported, replaced, moved and deleted. The plugin reads that list and keeps
 * only which of them it offers and which one is the default; besides it can import the packages it ships
 * (folder contentstyle/) into ILIAS. It never moves objects to another style and never deletes a style.
 *
 * A style is known by its title "<variant> – dd.mm.yyyy hh:mm" (as the packages are built): the part before the dash
 * names the variant, the time after it its version. Two styles of one variant are two versions of the same style.
 */
final class ilLearningPageAssistantContentStyle
{
    /** The variant that becomes the default when its package is imported and no default is set yet. */
    public const DEFAULT_VARIANT = 'Arbeitsblatt Buchschrift';
    /** The choice "ILIAS default style" (style 0 of the learning module). */
    public const STANDARD = 'standard';
    /** Per user: the style for applying the worksheet pattern page (ILIAS user preference). */
    private const USER_PREF = 'xlpa_pattern_style';
    private const OFFERED = 'content_styles_offered';
    private const DEFAULT = 'content_style_default';
    private const MODULE_TABLE = 'xlpa_module';

    /** @return array<int, string> the active standard content styles of the ILIAS administration by id */
    public static function available(): array
    {
        $styles = [];
        foreach (ilObjStyleSheet::_getStandardStyles(false, false, 0) as $id => $title) {
            $styles[(int) $id] = (string) $title;
        }
        return $styles;
    }

    /** @return ?array{string, int} the variant and the time of a title "<variant> – dd.mm.yyyy hh:mm" */
    public static function parseTitle(string $title): ?array
    {
        if (!preg_match('/^(.+?)\s+[–-]\s+(\d{2})\.(\d{2})\.(\d{4})\s+(\d{2}):(\d{2})\s*$/u', trim($title), $m)) {
            return null;
        }
        $time = mktime((int) $m[5], (int) $m[6], 0, (int) $m[3], (int) $m[2], (int) $m[4]);
        return [trim($m[1]), $time === false ? 0 : $time];
    }

    /** The variant of a title (the whole title if it has no time). */
    private static function variant(string $title): string
    {
        return self::parseTitle($title)[0] ?? trim($title);
    }

    /** The name of a style for the teacher: "Arbeitsblatt Buchschrift – …" becomes "Arbeitsblatt-Stil (Buchschrift)". */
    public static function label(string $title): string
    {
        $variant = self::variant($title);
        if (preg_match('/^(\S+)\s+(.+)$/u', $variant, $m)) {
            return ilLearningPageAssistantPlugin::text('style_variant_label', $m[1], $m[2]);
        }
        return $variant;
    }

    /** @return array<int, string> the styles the plugin offers (still active in ILIAS), by id */
    public static function offered(): array
    {
        $stored = json_decode(ilLearningPageAssistantPlugin::settings()->get(self::OFFERED, '[]'), true);
        $available = self::available();
        $offered = [];
        foreach (is_array($stored) ? $stored : [] as $id) {
            if (isset($available[(int) $id])) {
                $offered[(int) $id] = $available[(int) $id];
            }
        }
        return $offered;
    }

    /** Stores the offered styles and the default (0: the first offered one); ids that are no active style are dropped. */
    public static function saveOffered(array $ids, int $default): void
    {
        $available = self::available();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => isset($available[$id]))));
        $settings = ilLearningPageAssistantPlugin::settings();
        $settings->set(self::OFFERED, (string) json_encode($ids));
        $settings->set(self::DEFAULT, (string) (in_array($default, $ids, true) ? $default : ($ids[0] ?? 0)));
    }

    /** The id of the default style (0 if the plugin offers none). */
    public static function defaultId(): int
    {
        $offered = self::offered();
        $default = (int) ilLearningPageAssistantPlugin::settings()->get(self::DEFAULT, '0');
        return isset($offered[$default]) ? $default : (int) (array_key_first($offered) ?? 0);
    }

    /**
     * The ids of styles the plugin counts as its own when it sets or resets the style of a module: the offered ones and
     * every other version of their variants (a module may still use an older version).
     *
     * @return list<int>
     */
    private static function ownIds(): array
    {
        $variants = array_map([self::class, 'variant'], self::offered());
        $ids = [];
        foreach (self::available() as $id => $title) {
            if (in_array(self::variant($title), $variants, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** How many objects use a style. */
    public static function objectCount(int $id): int
    {
        global $DIC;
        return (int) $DIC->contentStyle()->internal()->domain()->object(0)->countObjSelected($id);
    }

    /**
     * Older versions of offered styles that objects still use: per offered style the older styles of its variant
     * with their number of objects. Moving the objects and deleting the old style is done in the ILIAS administration.
     *
     * @return list<array{old: string, new: string, objects: int}>
     */
    public static function outdated(): array
    {
        $found = [];
        $available = self::available();
        foreach (self::offered() as $newId => $newTitle) {
            [$variant, $time] = self::parseTitle($newTitle) ?? [self::variant($newTitle), 0];
            foreach ($available as $oldId => $oldTitle) {
                $old = self::parseTitle($oldTitle);
                if ($oldId === $newId || $old === null || $old[0] !== $variant || $old[1] >= $time) {
                    continue;
                }
                $objects = self::objectCount($oldId);
                if ($objects > 0) {
                    $found[] = ['old' => $oldTitle, 'new' => $newTitle, 'objects' => $objects];
                }
            }
        }
        return $found;
    }

    /** The folder of the packages the plugin ships. */
    public static function folder(): string
    {
        return dirname(__DIR__) . '/contentstyle';
    }

    /**
     * The packages the plugin ships, the newest per variant, and whether a style of that title is in ILIAS already.
     *
     * @return array<string, array{variant: string, label: string, title: string, time: int, file: string, present: bool}>
     */
    public static function packages(): array
    {
        $packages = [];
        foreach (glob(self::folder() . '/*__0__sty_*.zip') ?: [] as $file) {
            $title = self::packageTitle($file);
            $parsed = $title === null ? null : self::parseTitle($title);
            if ($parsed === null) {
                continue;
            }
            [$variant, $time] = $parsed;
            if (!isset($packages[$variant]) || $packages[$variant]['time'] < $time) {
                $packages[$variant] = ['variant' => $variant, 'label' => self::label($title), 'title' => $title, 'time' => $time, 'file' => $file];
            }
        }
        ksort($packages);
        $titles = self::allTitles();
        foreach ($packages as $variant => $package) {
            $packages[$variant]['present'] = in_array($package['title'], $titles, true);
        }
        return $packages;
    }

    /** @return list<string> the titles of all content styles in ILIAS (also inactive ones) */
    private static function allTitles(): array
    {
        global $DIC;
        $titles = [];
        $result = $DIC->database()->query("SELECT title FROM object_data WHERE type = 'sty'");
        while ($row = $DIC->database()->fetchAssoc($result)) {
            $titles[] = (string) $row['title'];
        }
        return $titles;
    }

    /** The title in the export of a package, null if it has none. */
    private static function packageTitle(string $file): ?string
    {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            return null;
        }
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                if (str_ends_with((string) $zip->getNameIndex($index), '.xml')
                    && preg_match('#<Title>\s*([^<]+?)\s*</Title>#u', (string) $zip->getFromIndex($index), $match)) {
                    return html_entity_decode($match[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
            }
        } finally {
            $zip->close();
        }
        return null;
    }

    /**
     * Imports a shipped package into ILIAS as the content style settings do after an import (a standard style,
     * active) and offers it; the default variant becomes the default if none is set. Nothing else changes.
     */
    public static function importPackage(string $variant): string
    {
        $package = self::packages()[$variant] ?? null;
        if ($package === null) {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('style_package_missing'));
        }
        if ($package['present']) {
            return ilLearningPageAssistantPlugin::text('style_package_present', $package['title']);
        }
        // ILIAS imports a style export only under its export name ("<time>__0__sty_<id>.zip"); the file is copied.
        $id = (int) (new ilImport())->importObject(null, $package['file'], basename($package['file']), 'sty', '', true);
        if ($id <= 0 || ilObject::_lookupType($id) !== 'sty') {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('style_install_failed', $package['label']));
        }
        $settings = new ilContentStyleSettings();
        $settings->addStyle($id);
        $settings->update();
        ilObjStyleSheet::_writeStandard($id, true);
        ilObjStyleSheet::_writeActive($id, true);
        // The imported style becomes the default if there is none yet, if it is the default variant, or if the default
        // is another version of its variant.
        $offered = self::offered();
        $default = (int) ilLearningPageAssistantPlugin::settings()->get(self::DEFAULT, '0');
        if (!isset($offered[$default]) || $variant === self::DEFAULT_VARIANT || self::variant($offered[$default]) === $variant) {
            $default = $id;
        }
        self::saveOffered([...array_keys($offered), $id], $default);
        ilLearningPageAssistantLog::info('Content style imported: ' . $package['title'] . ' (' . $id . ')');
        return ilLearningPageAssistantPlugin::text('style_imported', $package['title']);
    }

    /** @return array<string, string> the choices: every offered style (by id), then the ILIAS default style */
    public static function choices(): array
    {
        $choices = [];
        $labels = [];
        foreach (self::offered() as $id => $title) {
            $labels[$id] = self::label($title);
        }
        $counts = array_count_values($labels);
        foreach (self::offered() as $id => $title) {
            // Two versions of one variant are told apart by their title.
            $choices[(string) $id] = $counts[$labels[$id]] > 1 ? $title : $labels[$id];
        }
        return $choices + [self::STANDARD => ilLearningPageAssistantPlugin::text('style_standard')];
    }

    /** The choice of a teacher who chose nothing: the default style, else the ILIAS default style. */
    public static function defaultChoice(): string
    {
        $id = self::defaultId();
        return $id > 0 ? (string) $id : self::STANDARD;
    }

    /** The personal choice of the current user ("Meine Prompts"). */
    public static function userChoice(): string
    {
        global $DIC;
        $choice = (string) $DIC->user()->getPref(self::USER_PREF);
        return isset(self::choices()[$choice]) ? $choice : self::defaultChoice();
    }

    public static function setUserChoice(string $choice): bool
    {
        global $DIC;
        if (!isset(self::choices()[$choice])) {
            return false;
        }
        $DIC->user()->writePref(self::USER_PREF, $choice);
        return true;
    }

    /** Whether the administration sets one style for all learning modules; then the plugin sets none. */
    public static function fixedByAdministration(): bool
    {
        global $DIC;
        return (int) $DIC->settings()->get('fixed_content_style_id', '0') > 0;
    }

    /**
     * The state of a learning module for the workspace: its choice (null: none yet; the personal choice applies on the
     * first application of the pattern page), its style now (an offered id, STANDARD for the default style, '' for
     * another style), whether the administration fixes one style for all, and the choices.
     */
    public static function moduleState(int $refId): array
    {
        global $DIC;
        $row = self::moduleRow(ilObject::_lookupObjId($refId));
        $current = $DIC->contentStyle()->domain()->styleForRefId($refId)->getStyleId();
        $choices = self::choices();
        return [
            'choice' => isset($choices[$row['choice'] ?? '']) ? $row['choice'] : null,
            'current' => $current === 0 ? self::STANDARD : (isset($choices[(string) $current]) ? (string) $current : ''),
            'fixed' => self::fixedByAdministration(),
            'installed' => self::offered() !== [],
            'choices' => array_map(static fn(string $key, string $label): array => ['key' => $key, 'label' => $label],
                array_map('strval', array_keys($choices)), $choices),
            'userChoice' => self::userChoice(),
        ];
    }

    /**
     * Sets the style of a learning module to a choice, under the rules: never against a style the administration
     * fixes for all; an offered style only in place of the default style or of a style of the plugin (a style of the
     * module's own or another one stays); the default style only in place of a style of the plugin. Returns whether
     * the module has the chosen style now.
     */
    public static function applyToModule(int $refId, string $choice): bool
    {
        global $DIC;
        if (self::fixedByAdministration()) {
            return false;
        }
        $facade = $DIC->contentStyle()->domain()->styleForRefId($refId);
        $current = $facade->getStyleId();
        $ours = in_array($current, self::ownIds(), true);
        if ($choice === self::STANDARD) {
            if ($ours) {
                $facade->updateStyleId(0);
            }
            return $current === 0 || $ours;
        }
        $target = (int) $choice;
        if (!isset(self::offered()[$target]) || ($current !== 0 && !$ours)) {
            return false;
        }
        if ($current !== $target) {
            $facade->updateStyleId($target);
        }
        return true;
    }

    /** The teacher chooses the style of a learning module in the workspace ("Dieses Lernmodul"); it applies at once. */
    public static function setModuleChoice(int $refId, string $choice): bool
    {
        if (!isset(self::choices()[$choice])) {
            return false;
        }
        self::writeModuleRow(ilObject::_lookupObjId($refId), $choice, true);
        self::applyToModule($refId, $choice);
        return true;
    }

    /**
     * The worksheet pattern page was applied to a page of the learning module: the first time, the module gets the style
     * of its choice or, without one, of the personal choice of the teacher.
     */
    public static function onPatternApplied(int $refId): void
    {
        $objId = ilObject::_lookupObjId($refId);
        $row = self::moduleRow($objId);
        if (!empty($row['applied'])) {
            return;
        }
        $choice = isset(self::choices()[$row['choice'] ?? '']) ? (string) $row['choice'] : self::userChoice();
        self::applyToModule($refId, $choice);
        self::writeModuleRow($objId, $row['choice'] ?? null, true);
    }

    /** @return ?array{choice: ?string, applied: bool} */
    private static function moduleRow(int $objId): ?array
    {
        global $DIC;
        $db = $DIC->database();
        if (!$db->tableExists(self::MODULE_TABLE)) {
            return null;
        }
        $row = $db->fetchAssoc($db->queryF('SELECT style_choice, style_applied FROM ' . self::MODULE_TABLE . ' WHERE obj_id = %s',
            ['integer'], [$objId]));
        if (!is_array($row)) {
            return null;
        }
        $choice = (string) ($row['style_choice'] ?? '');
        return ['choice' => $choice === '' ? null : $choice, 'applied' => (int) $row['style_applied'] === 1];
    }

    private static function writeModuleRow(int $objId, ?string $choice, bool $applied): void
    {
        global $DIC;
        $DIC->database()->replace(self::MODULE_TABLE, ['obj_id' => ['integer', $objId]],
            ['style_choice' => ['text', $choice ?? ''], 'style_applied' => ['integer', $applied ? 1 : 0]]);
    }

    public static function createTable(ilDBInterface $db): void
    {
        if ($db->tableExists(self::MODULE_TABLE)) {
            return;
        }
        $db->createTable(self::MODULE_TABLE, [
            'obj_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
            'style_choice' => ['type' => 'text', 'length' => 200, 'notnull' => false],
            'style_applied' => ['type' => 'integer', 'length' => 1, 'notnull' => true, 'default' => 0],
        ]);
        $db->addPrimaryKey(self::MODULE_TABLE, ['obj_id']);
    }

    /** The style of the pattern page preview: the default style of the plugin, else the ILIAS default style (0). */
    public static function previewStyleId(): int
    {
        return self::defaultId();
    }

    /** The CSS file of a style, also when the administration fixes another style for all (pattern page preview). */
    public static function cssPath(int $id): string
    {
        global $DIC;
        if ($id <= 0) {
            return ilObjStyleSheet::getContentStylePath(0);
        }
        if (!ilObjStyleSheet::_lookupUpToDate($id)) {
            (new ilObjStyleSheet($id))->writeCSSFile();
        }
        return $DIC->contentStyle()->internal()->domain()->style($id)->getPath();
    }
}
