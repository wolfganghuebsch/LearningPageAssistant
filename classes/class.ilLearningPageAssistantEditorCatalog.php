<?php

declare(strict_types=1);

final class ilLearningPageAssistantEditorCatalog
{
    /**
     * Native page elements of the ILIAS 10 learning module editor that the model gets a description for.
     * The description of element <id> is the language variable "editor_element_<id>".
     */
    private const ILIAS_10_ELEMENTS = ['par', 'media', 'flst', 'dtab', 'pcqst', 'sec', 'tabs', 'grid', 'iim', 'incl', 'src',
        'tab', 'list', 'lay', 'templ', 'map', 'plach'];

    /**
     * Operations of the assistant in the page editor. The description of operation <id> is the language variable
     * "editor_operation_<id>"; it tells the model what the operation does and when it needs a confirmation.
     */
    private const OPERATIONS = ['accordion', 'close_accordions', 'math', 'text', 'native_insert', 'native_editor', 'answer'];

    public static function insertionTypes(int $refId, int $pageId = 0): array
    {
        global $DIC;
        $language = $DIC->language();
        $language->loadLanguageModule('content');
        $config = new ilLMPageConfig();
        $config->configureByObjectId(ilObject::_lookupObjId($refId));
        $types = [];
        foreach ($config->getEnabledTopPCTypes() as $definition) {
            $id = $definition['pc_type'];
            $types[$id] = $language->txt('cont_ed_insert_' . $id);
        }
        if ($pageId > 0 && ilLMObject::_lookupType($pageId) === 'pg'
            && ilLMObject::_lookupContObjID($pageId) === ilObject::_lookupObjId($refId)
            && (new ilLMPage($pageId))->getContentTemplates()) {
            $types['templ'] = $language->txt('cont_ed_insert_templ');
        }
        foreach ($DIC['component.factory']->getActivePluginsInSlot('pgcp') as $plugin) {
            if ($plugin->isValidParentType('lm')) {
                $types['plug_' . $plugin->getPluginName()] = $plugin->txt(ilPageComponentPlugin::TXT_CMD_INSERT);
            }
        }
        return $types;
    }

    public static function describeInsertionTypes(array $types): array
    {
        $elements = [];
        foreach ($types as $id => $label) {
            $elements[$id] = ['label' => $label, 'purpose' => in_array($id, self::ILIAS_10_ELEMENTS, true)
                ? ilLearningPageAssistantPlugin::text('editor_element_' . $id) : null];
        }
        return $elements;
    }

    public static function operations(): array
    {
        $operations = [];
        foreach (self::OPERATIONS as $id) {
            $operations[$id] = ilLearningPageAssistantPlugin::text('editor_operation_' . $id);
        }
        return $operations;
    }
}
