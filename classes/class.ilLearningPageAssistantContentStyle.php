<?php

declare(strict_types=1);

/**
 * The content styles the plugin ships (folder contentstyle/): installing and updating them, the choice of a teacher
 * and of a learning module, and setting the style of a learning module when the worksheet pattern page is applied.
 *
 * A style package is an ILIAS style export ("<time>__0__sty_<id>.zip"); its file name changes with every build. A
 * package is known by the title in its export ("Arbeitsblatt Buchschrift – 05.12.2026 15:35"): the part before the
 * dash names the variant, the time after it its version. Every variant is one entry of the choices; a further variant
 * is only a further package.
 */
final class ilLearningPageAssistantContentStyle
{
    /** The variant a teacher gets unless they or the learning module choose otherwise. */
    public const DEFAULT_VARIANT = 'Arbeitsblatt Buchschrift';
    /** The choice "ILIAS default style" (style 0 of the learning module). */
    public const STANDARD = 'standard';
    /** Per user: the style for applying the worksheet pattern page (ILIAS user preference). */
    private const USER_PREF = 'xlpa_pattern_style';
    private const MODULE_TABLE = 'xlpa_module';

    /** The folder of the packages. */
    public static function folder(): string
    {
        return dirname(__DIR__) . '/contentstyle';
    }

    /**
     * The packages of the folder, the newest per variant.
     *
     * @return array<string, array{key: string, label: string, title: string, time: int, file: string}>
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
            [$key, $time] = $parsed;
            if (!isset($packages[$key]) || $packages[$key]['time'] < $time) {
                $packages[$key] = ['key' => $key, 'label' => self::label($key), 'title' => $title, 'time' => $time, 'file' => $file];
            }
        }
        ksort($packages);
        return $packages;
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
                $name = (string) $zip->getNameIndex($index);
                if (!str_ends_with($name, '.xml')) {
                    continue;
                }
                if (preg_match('#<Title>\s*([^<]+?)\s*</Title>#u', (string) $zip->getFromIndex($index), $match)) {
                    return html_entity_decode($match[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
            }
        } finally {
            $zip->close();
        }
        return null;
    }

    /** @return ?array{string, int} the variant and the time of a title "<variant> – dd.mm.yyyy hh:mm" */
    private static function parseTitle(string $title): ?array
    {
        if (!preg_match('/^(.+?)\s+[–-]\s+(\d{2})\.(\d{2})\.(\d{4})\s+(\d{2}):(\d{2})\s*$/u', trim($title), $m)) {
            return null;
        }
        $time = mktime((int) $m[5], (int) $m[6], 0, (int) $m[3], (int) $m[2], (int) $m[4]);
        return [trim($m[1]), $time === false ? 0 : $time];
    }

    /** The name of a variant for the teacher: "Arbeitsblatt Buchschrift" becomes "Arbeitsblatt-Stil (Buchschrift)". */
    public static function label(string $key): string
    {
        if (preg_match('/^(\S+)\s+(.+)$/u', $key, $m)) {
            return ilLearningPageAssistantPlugin::text('style_variant_label', $m[1], $m[2]);
        }
        return $key;
    }

    private static function settingKey(string $key): string
    {
        return 'content_style_' . substr(md5($key), 0, 16);
    }

    /** @return ?array{id: int, title: string, time: int} the installed style of a variant, null if there is none */
    public static function installed(string $key): ?array
    {
        $stored = json_decode(ilLearningPageAssistantPlugin::settings()->get(self::settingKey($key), ''), true);
        $id = is_array($stored) ? (int) ($stored['id'] ?? 0) : 0;
        if ($id <= 0 || ilObject::_lookupType($id) !== 'sty') {
            return null;
        }
        return ['id' => $id, 'title' => ilObject::_lookupTitle($id), 'time' => (int) ($stored['time'] ?? 0)];
    }

    /** @return array<string, int> the ids of all installed styles of the plugin by variant */
    public static function installedIds(): array
    {
        $ids = [];
        foreach (array_keys(self::packages()) as $key) {
            $installed = self::installed($key);
            if ($installed !== null) {
                $ids[$key] = $installed['id'];
            }
        }
        return $ids;
    }

    /**
     * Installs the newest package of every variant that is not installed or older. An updated variant replaces its
     * old style: every object that uses the old one moves to the new one (as "change the style of the objects" of
     * the administration), then the old style is deleted.
     *
     * @return list<string> one line per variant: what happened
     */
    public static function installAll(): array
    {
        $lines = [];
        foreach (self::packages() as $key => $package) {
            $old = self::installed($key);
            if ($old !== null && $old['time'] >= $package['time']) {
                $lines[] = ilLearningPageAssistantPlugin::text('style_install_current', $package['label']);
                continue;
            }
            $lines[] = self::install($package, $old);
        }
        return $lines;
    }

    private static function install(array $package, ?array $old): string
    {
        global $DIC;
        // ILIAS imports a style export only under its export name ("<time>__0__sty_<id>.zip"); the file is copied.
        $id = (int) (new ilImport())->importObject(null, $package['file'], basename($package['file']), 'sty', '', true);
        if ($id <= 0 || ilObject::_lookupType($id) !== 'sty') {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('style_install_failed', $package['label']));
        }
        // As the content style settings of the administration do after an import: a standard style, active.
        $settings = new ilContentStyleSettings();
        $settings->addStyle($id);
        $settings->update();
        ilObjStyleSheet::_writeStandard($id, true);
        ilObjStyleSheet::_writeActive($id, true);
        ilLearningPageAssistantPlugin::settings()->set(self::settingKey($package['key']),
            (string) json_encode(['id' => $id, 'time' => $package['time']]));
        if ($old === null) {
            ilLearningPageAssistantLog::info('Content style installed: ' . $package['title'] . ' (' . $id . ')');
            return ilLearningPageAssistantPlugin::text('style_installed', $package['label']);
        }
        $objects = self::objectCount($old['id']);
        $DIC->contentStyle()->internal()->domain()->object(0)->move($old['id'], $id);
        $settings = new ilContentStyleSettings();
        $settings->removeStyle($old['id']);
        $settings->update();
        ilObjectFactory::getInstanceByObjId($old['id'])->delete();
        ilLearningPageAssistantLog::info('Content style updated: ' . $package['title'] . ' (' . $old['id'] . ' -> ' . $id . ', ' . $objects . ' objects)');
        return ilLearningPageAssistantPlugin::text('style_updated', $package['label'], (string) $objects);
    }

    /** How many objects use a style. */
    public static function objectCount(int $id): int
    {
        global $DIC;
        return (int) $DIC->contentStyle()->internal()->domain()->object(0)->countObjSelected($id);
    }

    /**
     * The state of every variant for the administration.
     *
     * @return list<array{key: string, label: string, package: string, installed: ?string, objects: int, update: bool, file: string}>
     */
    public static function status(): array
    {
        $rows = [];
        foreach (self::packages() as $key => $package) {
            $installed = self::installed($key);
            $rows[] = ['key' => $key, 'label' => $package['label'], 'package' => $package['title'],
                'installed' => $installed['title'] ?? null, 'objects' => $installed === null ? 0 : self::objectCount($installed['id']),
                'update' => $installed === null || $installed['time'] < $package['time'], 'file' => $package['file']];
        }
        return $rows;
    }

    /** @return array<string, string> the choices: every installed variant, then the ILIAS default style */
    public static function choices(): array
    {
        $choices = [];
        foreach (self::packages() as $key => $package) {
            if (self::installed($key) !== null) {
                $choices[$key] = $package['label'];
            }
        }
        return $choices + [self::STANDARD => ilLearningPageAssistantPlugin::text('style_standard')];
    }

    /** The choice of a teacher who chose nothing: the default variant if it is installed, else the first installed one. */
    public static function defaultChoice(): string
    {
        $installed = array_keys(self::installedIds());
        if (in_array(self::DEFAULT_VARIANT, $installed, true)) {
            return self::DEFAULT_VARIANT;
        }
        return $installed[0] ?? self::STANDARD;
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
     * The state of a learning module for the workspace: its choice (null: none yet, the personal choice applies on the
     * first application of the pattern page), the variant its style is now (STANDARD for the default style, '' for
     * another style of its own), whether the style is fixed by the administration and the choices.
     */
    public static function moduleState(int $refId): array
    {
        global $DIC;
        $row = self::moduleRow(ilObject::_lookupObjId($refId));
        $current = $DIC->contentStyle()->domain()->styleForRefId($refId)->getStyleId();
        $variant = array_search($current, self::installedIds(), true);
        return [
            'choice' => $row['choice'] ?? null,
            'current' => $current === 0 ? self::STANDARD : ($variant === false ? '' : (string) $variant),
            'fixed' => self::fixedByAdministration(),
            'installed' => self::installedIds() !== [],
            'choices' => array_map(static fn(string $key, string $label): array => ['key' => $key, 'label' => $label],
                array_keys(self::choices()), self::choices()),
            'userChoice' => self::userChoice(),
        ];
    }

    /**
     * Sets the style of a learning module to a choice, under the rules: never against a style the administration
     * fixes for all, a variant only in place of the default style or of another variant of the plugin (a style of
     * its own stays), the default style only in place of a variant of the plugin. Returns whether the style is so now.
     */
    public static function applyToModule(int $refId, string $choice): bool
    {
        global $DIC;
        if (self::fixedByAdministration()) {
            return false;
        }
        $facade = $DIC->contentStyle()->domain()->styleForRefId($refId);
        $current = $facade->getStyleId();
        $ours = in_array($current, self::installedIds(), true);
        if ($choice === self::STANDARD) {
            if ($ours) {
                $facade->updateStyleId(0);
            }
            return $current === 0 || $ours;
        }
        $target = self::installed($choice)['id'] ?? null;
        if ($target === null || ($current !== 0 && !$ours)) {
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
        self::applyToModule($refId, $row['choice'] ?? self::userChoice());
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

    /** The style of the pattern page preview: the default variant if installed, else the default style (0). */
    public static function previewStyleId(): int
    {
        $ids = self::installedIds();
        return $ids[self::DEFAULT_VARIANT] ?? (reset($ids) ?: 0);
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
