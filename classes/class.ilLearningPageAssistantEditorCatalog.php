<?php

declare(strict_types=1);

final class ilLearningPageAssistantEditorCatalog
{
    // Native page-element IDs and purpose for the ILIAS 10 learning module editor.
    private const ILIAS_10_ELEMENTS = [
        'par' => 'Text blocks, headings, inline formatting, links, anchors and formulas.',
        'media' => 'Images, audio and video, including files and media-pool objects.',
        'flst' => 'A list of downloadable files.',
        'dtab' => 'A structured data table with headings, rows and columns.',
        'pcqst' => 'An interactive question or self-assessment.',
        'sec' => 'A content block such as information, example, warning or task.',
        'tabs' => 'An expandable accordion or carousel containing other page elements.',
        'grid' => 'A column layout containing other page elements.',
        'iim' => 'An interactive image with selectable areas.',
        'incl' => 'Reusable content from a media pool.',
        'src' => 'A source-code block.',
        'tab' => 'An advanced table for flexible presentation.',
        'list' => 'An advanced list containing page elements.',
        'lay' => 'A configured page layout template.',
        'templ' => 'A content template available to this page.',
        'map' => 'A map element.',
        'plach' => 'A placeholder for a page element.',
    ];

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
            $elements[$id] = ['label' => $label, 'purpose' => self::ILIAS_10_ELEMENTS[$id] ?? null];
        }
        return $elements;
    }

    public static function operations(): array
    {
        return [
            'accordion' => 'Prepare native accordions for existing answers. Requires user confirmation.',
            'close_accordions' => 'Set the initial state of existing accordions to AllClosed. Does not create accordions.',
            'math' => 'Prepare repair of existing TeX notation and powers.',
            'text' => 'Propose edits to existing editable paragraphs.',
            'native_insert' => 'Offer the native insertion menu for one installed page element. Requires element type and user-selected position.',
            'native_editor' => 'Offer the native editor for editing elements, moving, ordering, copying, cutting, pasting, deleting, formatting and other editor operations.',
            'answer' => 'Answer a question from the page or installed help. No editor action.',
        ];
    }
}
