<?php

declare(strict_types=1);

use ILIAS\GlobalScreen\Scope\Tool\Provider\AbstractDynamicToolPluginProvider;
use ILIAS\GlobalScreen\ScreenContext\Stack\CalledContexts;
use ILIAS\GlobalScreen\ScreenContext\Stack\ContextCollection;

class ilLearningPageImportToolProvider extends AbstractDynamicToolPluginProvider
{
    public function isInterestedInContexts(): ContextCollection
    {
        return $this->context_collection->main();
    }

    public function getToolsForContextStack(CalledContexts $called_contexts): array
    {
        $request = $this->dic->http()->request();
        $query = $request->getQueryParams();
        $base = strtolower(is_string($query['baseClass'] ?? null) ? $query['baseClass'] : '');
        $refId = 0;
        if (in_array($base, ['illmpresentationgui', 'illmeditorgui'], true)) {
            $refId = (int) filter_var($query['ref_id'] ?? null, FILTER_VALIDATE_INT);
        } elseif (preg_match('~/goto\.php/lm/(\d+)(?:/|$)~i', $request->getUri()->getPath(), $match)) {
            $refId = (int) $match[1];
        }
        $assets = rtrim(ILIAS_HTTP_PATH, '/')
            . '/Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/LearningPageImport/assets/';
        // Frames around images and questions, for learners and editors alike, if the administration has them on.
        if ($refId > 0 && ilLearningPageImportPlugin::settings()->get('frame_media', '1') === '1') {
            $this->dic->globalScreen()->layout()->meta()->addCss($assets . 'frames.css?v=' . filemtime(dirname(__DIR__) . '/assets/frames.css'));
        }
        $ui = $this->dic->ui()->factory();
        if (!ilLearningPageImportLearningModule::canAppendPages($refId)) {
            return $this->learnerTools($refId, $assets);
        }
        $toolName = ilLearningPageImportPlugin::text('tool_name');
        return [
            $this->factory->tool($this->identification_provider->contextAwareIdentifier('schulassistenz', true))
                ->withTitle($toolName)
                ->withSymbol($ui->symbol()->icon()->custom($assets . 'icon.svg', $toolName))
                ->withContentWrapper(fn() => $ui->legacy($this->renderLauncher($refId, $assets)))
                ->withPosition(85),
        ];
    }

    /**
     * Learners get a chat about the current page, if the administration has enabled it.
     */
    private function learnerTools(int $refId, string $assets): array
    {
        $user = $this->dic->user();
        $query = $this->dic->http()->request()->getQueryParams();
        $pageId = self::shownPage($refId, (int) filter_var($query['obj_id'] ?? null, FILTER_VALIDATE_INT));
        if ($refId <= 0 || $user->isAnonymous() || ilLearningPageImportPlugin::settings()->get('learner_chat_enabled', '0') !== '1'
            || ilObject::_lookupType($refId, true) !== 'lm' || !$this->dic->access()->checkAccess('read', '', $refId)) {
            return [];
        }
        $validPage = $pageId > 0 && ilLMObject::_lookupContObjID($pageId) === ilObject::_lookupObjId($refId)
            && ilLMObject::_lookupType($pageId) === 'pg';
        $meta = $this->dic->globalScreen()->layout()->meta();
        foreach (['learner.css' => 'addCss', 'learner.js' => 'addJs'] as $file => $method) {
            $meta->$method($assets . $file . '?v=' . filemtime(dirname(__DIR__) . '/assets/' . $file));
        }
        $labels = [];
        foreach (['learner_chat_title', 'learner_chat_intro', 'learner_chat_placeholder', 'ws_send', 'learner_chat_no_page',
            'learner_chat_notice', 'assistant_unavailable'] as $key) {
            $labels[$key] = ilLearningPageImportPlugin::text($key);
        }
        $config = htmlspecialchars(json_encode([
            'endpoint' => $this->dic->ctrl()->getLinkTargetByClass(['ilUIPluginRouterGUI', ilLearningPageImportChatGUI::class]),
            'csrf' => ilLearningPageImportChatGUI::csrfToken(), 'refId' => $refId, 'pageId' => $validPage ? $pageId : 0,
            'labels' => $labels,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
        $title = ilLearningPageImportPlugin::text('learner_chat_title');
        $ui = $this->dic->ui()->factory();
        return [
            $this->factory->tool($this->identification_provider->contextAwareIdentifier('schulassistenz_learner', true))
                ->withTitle($title)
                ->withSymbol($ui->symbol()->icon()->custom($assets . 'icon.svg', $title))
                ->withContentWrapper(fn() => $ui->legacy('<div class="xlpa-learner" data-config="' . $config . '"></div>'))
                ->withPosition(85),
        ];
    }

    /**
     * The presentation shows the first page of a chapter when the link names the chapter; the assistant works on that page.
     */
    private static function shownPage(int $refId, int $objId): int
    {
        if ($refId <= 0 || $objId <= 0 || ilLMObject::_lookupType($objId) !== 'st') {
            return $objId;
        }
        try {
            $lmId = ilObject::_lookupObjId($refId);
            if (ilLMObject::_lookupContObjID($objId) !== $lmId) {
                return $objId;
            }
            $node = ilLMTree::getInstance($lmId)->fetchSuccessorNode($objId, 'pg');
            return is_array($node) && isset($node['child']) ? (int) $node['child'] : $objId;
        } catch (Throwable) {
            return $objId;
        }
    }

    /**
     * The tool panel only starts the assistant. The work itself happens in the wide workspace.
     */
    private function renderLauncher(int $refId, string $assets): string
    {
        $query = $this->dic->http()->request()->getQueryParams();
        $pageId = empty($query['transl']) ? self::shownPage($refId, (int) filter_var($query['obj_id'] ?? null, FILTER_VALIDATE_INT)) : 0;
        $validPage = $pageId > 0 && ilLMObject::_lookupContObjID($pageId) === ilObject::_lookupObjId($refId)
            && ilLMObject::_lookupType($pageId) === 'pg';
        $text = static fn(string $key): string => htmlspecialchars(ilLearningPageImportPlugin::text($key), ENT_QUOTES, 'UTF-8');
        $icon = htmlspecialchars($assets . 'icon.svg', ENT_QUOTES, 'UTF-8');
        if (!$validPage) {
            return <<<HTML
                <div style="padding:1rem;display:grid;gap:.75rem;justify-items:start">
                    <img src="{$icon}" alt="" width="48" height="48">
                    <p style="margin:0">{$text('launcher_intro')}</p>
                    <p style="margin:0"><strong>{$text('launcher_no_page')}</strong></p>
                </div>
                HTML;
        }
        $ctrl = $this->dic->ctrl();
        $ctrl->setParameterByClass(ilLearningPageImportChatGUI::class, 'ref_id', $refId);
        $ctrl->setParameterByClass(ilLearningPageImportChatGUI::class, 'page_id', $pageId);
        $url = htmlspecialchars($ctrl->getLinkTargetByClass(['ilUIPluginRouterGUI', ilLearningPageImportChatGUI::class], 'workspace'), ENT_QUOTES, 'UTF-8', false);
        $ctrl->clearParameterByClass(ilLearningPageImportChatGUI::class, 'ref_id');
        $ctrl->clearParameterByClass(ilLearningPageImportChatGUI::class, 'page_id');
        $title = htmlspecialchars(ilLMObject::_lookupTitle($pageId), ENT_QUOTES, 'UTF-8');
        return <<<HTML
            <div style="padding:1rem;display:grid;gap:.75rem;justify-items:start">
                <img src="{$icon}" alt="" width="48" height="48">
                <p style="margin:0">{$text('launcher_intro')}</p>
                <p style="margin:0">{$text('launcher_page')} <strong>{$title}</strong></p>
                <a class="btn btn-primary" href="{$url}">{$text('launcher_open')}</a>
            </div>
            HTML;
    }
}
