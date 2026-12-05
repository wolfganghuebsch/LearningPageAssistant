<?php

declare(strict_types=1);

require_once __DIR__ . '/class.ilLearningPageAssistantEditorCatalog.php';
require_once __DIR__ . '/class.ilLearningPageAssistantPreferences.php';
require_once __DIR__ . '/class.ilLearningPageAssistantContentStyle.php';
require_once __DIR__ . '/class.ilLearningPageAssistantOptimizer.php';
require_once __DIR__ . '/class.ilLearningPageAssistantDocuments.php';
require_once __DIR__ . '/class.ilLearningPageAssistantFeedback.php';
require_once __DIR__ . '/class.ilLearningPageAssistantPattern.php';
require_once __DIR__ . '/class.ilLearningPageAssistantPagePlan.php';
require_once __DIR__ . '/class.ilLearningPageAssistantImportTest.php';

/**
 * @ilCtrl_IsCalledBy ilLearningPageAssistantChatGUI: ilUIPluginRouterGUI
 */
class ilLearningPageAssistantChatGUI
{
    public static function csrfToken(): string
    {
        $token = ilSession::get('xlpa_chat_csrf');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            ilSession::set('xlpa_chat_csrf', $token);
        }
        return $token;
    }

    public function executeCommand(): void
    {
        global $DIC;

        try {
            $this->handleCommand();
        } catch (ilLearningPageAssistantPromptMissingException $error) {
            // A prompt of the user's language is missing and could not be translated: the message says which one.
            ilLearningPageAssistantLog::error('Learning Page Assistant: ' . $error->getMessage());
            $this->respond(503, ['error' => $error->getMessage()]);
        } catch (Throwable $error) {
            // The full details of the error go to the plugin log (administration, tab "Log") and the ILIAS log.
            ilLearningPageAssistantLog::error('Learning Page Assistant: ' . $error::class . ': ' . $error->getMessage() . ' @ ' . $error->getFile() . ':' . $error->getLine());
            // The browser only gets a general message, so that class names, messages and server paths are not exposed.
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('assistant_unavailable')]);
        }
    }

    private function handleCommand(): void
    {
        global $DIC;

        $db = $DIC->database();
        $plugin = $db->fetchAssoc($db->query('SELECT active FROM il_plugin WHERE plugin_id = '
            . $db->quote(ilLearningPageAssistantPlugin::activeId(), 'text')));
        if ((int) ($plugin['active'] ?? 0) !== 1 || $DIC->user()->isAnonymous()) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('chat_access_denied')]);
        }

        $request = $DIC->http()->request();
        if ($request->getMethod() === 'GET' && $DIC->ctrl()->getCmd() === 'workspace') {
            $this->workspace($request->getQueryParams());
        }
        if ($request->getMethod() !== 'POST') {
            $this->respond(405, ['error' => ilLearningPageAssistantPlugin::text('chat_post_required')]);
        }
        if (!hash_equals(self::csrfToken(), $request->getHeaderLine('X-XLPA-CSRF'))) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('reload_ilias_page')]);
        }

        // All requests of one action in the chat share an interaction id, so the run history can group them.
        $interaction = $request->getHeaderLine('X-XLPA-Interaction');
        if (str_starts_with($request->getHeaderLine('Content-Type'), 'multipart/form-data')) {
            $parsed = (array) $request->getParsedBody();
            ilLearningPageAssistantTrace::start((string) ($parsed['action'] ?? 'document_preview'), (int) ($parsed['contextRef'] ?? 0),
                (int) ($parsed['pageId'] ?? 0), $interaction, $parsed + ['files' => array_map(
                    static fn($file): string => $file instanceof \Psr\Http\Message\UploadedFileInterface ? (string) $file->getClientFilename() : '',
                    $request->getUploadedFiles())]);
            if ((((array) $request->getParsedBody())['action'] ?? null) === 'docs_add') {
                $this->addOwnDocument($request);
            }
            $this->previewDocument($request);
        }
        // Requests are small; only the check of a graphic carries an image (drawn by the browser) and may be larger.
        $raw = substr((string) $request->getBody()->getContents(), 0, 1500001);
        $body = json_decode($raw, true);
        if (strlen($raw) > 49152 && ((is_array($body) ? $body['action'] ?? null : null) !== 'graphic_check' || strlen($raw) > 1500000)) {
            $this->respond(413, ['error' => ilLearningPageAssistantPlugin::text('chat_request_too_large')]);
        }
        if (is_array($body)) {
            ilLearningPageAssistantTrace::start((string) ($body['action'] ?? 'help'), (int) ($body['contextRef'] ?? $body['refId'] ?? 0),
                (int) ($body['pageId'] ?? 0), $interaction, array_diff_key($body, ['image' => true]));
        }
        if (($body['action'] ?? null) === 'learner_chat') {
            $this->learnerChat(is_array($body) ? $body : []);
        }
        if (!is_int($body['contextRef'] ?? null) || !ilLearningPageAssistantLearningModule::canAppendPages($body['contextRef'])) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('chat_module_write_required')]);
        }
        $action = $body['action'] ?? 'help';
        if ($action === 'feedback_send') {
            global $DIC;
            $saved = ilLearningPageAssistantFeedback::add($DIC->user()->getId(), (int) $body['contextRef'],
                is_int($body['pageId'] ?? null) ? $body['pageId'] : 0, $body['text'] ?? null);
            $this->respond($saved ? 200 : 400, $saved ? ['saved' => true] : ['error' => ilLearningPageAssistantPlugin::text('feedback_failed')]);
        }
        if ($action === 'run_feedback') {
            // The teacher rates the result of an action in the chat; the rating goes to the run history.
            $saved = ilLearningPageAssistantTrace::rate((string) ($body['interaction'] ?? ''), $DIC->user()->getId(),
                is_int($body['rating'] ?? null) ? $body['rating'] : 0, $body['text'] ?? null);
            $this->respond($saved ? 200 : 400, $saved ? ['saved' => true] : ['error' => ilLearningPageAssistantPlugin::text('run_feedback_failed')]);
        }
        if (in_array($action, ['prefs_list', 'prefs_add', 'prefs_update', 'prefs_delete'], true)) {
            $this->preferencesCommand($action, $body);
        }
        if ($action === 'optimize_page') {
            $this->optimizePage($body);
        }
        if (in_array($action, ['imagemap_images', 'imagemap_suggest', 'imagemap_insert'], true)) {
            $this->imagemapCommand($action, $body);
        }
        if (in_array($action, ['graphic_chat', 'graphic_check', 'graphic_insert', 'graphic_place'], true)) {
            $this->graphicCommand($action, $body);
        }
        if ($action === 'interactive_list' || $action === 'interactive_remove') {
            $this->interactiveCommand($action, $body);
        }
        if ($action === 'solutions_toggle') {
            $this->toggleSolutions($body);
        }
        if ($action === 'optimize_plan') {
            $this->optimizePlan($body);
        }
        if ($action === 'page_solutions') {
            $this->pageSolutions($body);
        }
        if ($action === 'check_page') {
            $this->checkPage($body);
        }
        if ($action === 'page_level_save') {
            // The teacher sets the target level of the page in the chat; an empty level lets the AI assess it again.
            $target = $body['target'] ?? null;
            $pageId = $body['pageId'] ?? null;
            $level = is_string($body['level'] ?? null) ? trim($body['level']) : null;
            if (!is_int($target) || !is_int($pageId) || !ilLearningPageAssistantLearningModule::canAppendPages($target)
                || ilLMObject::_lookupContObjID($pageId) !== ilObject::_lookupObjId($target)) {
                $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('saved_page_unavailable')]);
            }
            if ($level === null || ($level !== '' && !ilLearningPageAssistantPageLevel::known($level))) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('saved_page_level_invalid')]);
            }
            // The page as it is now is the starting version for later changes of level, written for the level it had
            // (or, without one, for the level now chosen); only the first time (see ilLearningPageAssistantPageLevel).
            ilLearningPageAssistantPageLevel::captureBase($pageId, ilLearningPageAssistantPageLevel::get($pageId)['level'] ?? $level);
            ilLearningPageAssistantPageLevel::set($pageId, $level, '', ilLearningPageAssistantPageLevel::SOURCE_TEACHER, $DIC->user()->getId());
            $this->respond(200, ['level' => ilLearningPageAssistantPageLevel::get($pageId)]);
        }
        if ($action === 'style_choice_save' || $action === 'module_style_save') {
            // The content style for the worksheet pattern page: the personal choice ("Meine Prompts") or that of this
            // learning module ("Dieses Lernmodul"), which applies at once (see ilLearningPageAssistantContentStyle).
            $choice = is_string($body['choice'] ?? null) ? $body['choice'] : '';
            $saved = $action === 'style_choice_save' ? ilLearningPageAssistantContentStyle::setUserChoice($choice)
                : ilLearningPageAssistantContentStyle::setModuleChoice((int) $body['contextRef'], $choice);
            $this->respond($saved ? 200 : 400, $saved ? ['contentStyle' => ilLearningPageAssistantContentStyle::moduleState((int) $body['contextRef'])]
                : ['error' => ilLearningPageAssistantPlugin::text('style_choice_invalid')]);
        }
        if ($action === 'page_pattern_save') {
            // The teacher chooses the pattern page for this page in the chat; '' follows the page plan again.
            $target = $body['target'] ?? null;
            $pageId = $body['pageId'] ?? null;
            $pattern = is_string($body['pattern'] ?? null) ? trim($body['pattern']) : null;
            if (!is_int($target) || !is_int($pageId) || !ilLearningPageAssistantLearningModule::canAppendPages($target)
                || ilLMObject::_lookupContObjID($pageId) !== ilObject::_lookupObjId($target)) {
                $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('saved_page_unavailable')]);
            }
            if ($pattern === null || ($pattern !== '' && ilLearningPageAssistantPattern::get($pattern) === null)) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_pattern_invalid')]);
            }
            $before = ilLearningPageAssistantPattern::forPage($pageId)['key'];
            ilLearningPageAssistantPageLevel::setPagePattern($pageId, $pattern);
            self::forgetTemplateIfPatternChanged($pageId, $before);
            $this->respond(200, ['pattern' => self::patternState($pageId), 'templateState' => self::templateState($pageId)]);
        }
        if ($action === 'page_plan_save') {
            // The teacher chooses another page plan (kind of sheet) for this page in the chat; its pattern page follows,
            // unless a pattern page was chosen for the page itself.
            $target = $body['target'] ?? null;
            $pageId = $body['pageId'] ?? null;
            $plan = is_string($body['plan'] ?? null) ? trim($body['plan']) : '';
            if (!is_int($target) || !is_int($pageId) || !ilLearningPageAssistantLearningModule::canAppendPages($target)
                || ilLMObject::_lookupContObjID($pageId) !== ilObject::_lookupObjId($target)) {
                $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('saved_page_unavailable')]);
            }
            if (ilLearningPageAssistantPagePlans::get($plan) === null) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_plan_invalid')]);
            }
            $before = ilLearningPageAssistantPattern::forPage($pageId)['key'];
            ilLearningPageAssistantPageLevel::setPagePlan($pageId, $plan, '', ilLearningPageAssistantPageLevel::PLAN_TEACHER);
            self::forgetTemplateIfPatternChanged($pageId, $before);
            $this->respond(200, ['pattern' => self::patternState($pageId), 'templateState' => self::templateState($pageId)]);
        }
        if ($action === 'level_base') {
            $this->levelBase($body);
        }
        if ($action === 'level_adapt') {
            $this->levelAdapt($body);
        }

        if ($action === 'import_reset') {
            $this->importReset($body);
        }
        if ($action === 'logic_check') {
            $this->logicCheck($body);
        }
        if ($action === 'restore_losses') {
            $this->restoreLosses($body);
        }
        if ($action === 'save_optimized') {
            $this->saveOptimized($body);
        }
        if ($action === 'history_undo') {
            $this->historyUndo($body);
        }
        if (in_array($action, ['docs_list', 'docs_update', 'docs_rebuild', 'docs_delete', 'docs_copy', 'docs_create'], true)) {
            $this->ownDocumentsCommand($action, $body);
        }
        if ($action === 'ilias_files') {
            $this->iliasFiles($body);
        }
        if ($action === 'ai_check') {
            $this->aiCheck();
        }
        if ($action === 'ilias_browse') {
            $this->iliasBrowse($body);
        }
        if ($action === 'import_test_list' || $action === 'import_test') {
            $this->importTest($action, $body);
        }
        if ($action === 'interpret_editor_proposal') {
            $proposal = $body['proposal'] ?? null;
            $answer = $body['answer'] ?? null;
            if (!is_string($proposal) || strlen($proposal) > 4000 || !is_string($answer) || strlen($answer) > 6000) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('editor_proposal_unclear')]);
            }
            $text = $this->requestModel([
                '_phase' => 'proposal_interpretation',
                'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 500,
                'text' => ['format' => ['type' => 'json_object']],
                'instructions' => ilLearningPageAssistantChains::build('proposal_interpretation'),
                'input' => json_encode(['proposal' => $proposal, 'answer' => $answer], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ], 20);
            $result = json_decode($text, true);
            $decision = $result['decision'] ?? null;
            $this->respond(200, ['decision' => in_array($decision, ['accept', 'reject', 'new_request', 'clarify'], true) ? $decision : 'clarify']);
        }
        if ($action === 'chat_intent') {
            // What a chat message asks for, found by the AI (chain "chat_intent") in any language: the workspace
            // handles some wishes itself (showing or hiding the solutions, all base prompts, a graphic, confirming a
            // suggested level); everything else goes to the assistant as a request.
            $message = $body['message'] ?? null;
            if (!is_string($message) || trim($message) === '' || strlen($message) > 4000) {
                $this->respond(200, ['intent' => 'request']);
            }
            try {
                $text = $this->requestModel([
                    '_phase' => 'chat_intent',
                    'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 200,
                    'text' => ['format' => ['type' => 'json_object']],
                    'instructions' => ilLearningPageAssistantChains::build('chat_intent'),
                    'input' => json_encode(['message' => $message, 'level_suggested' => !empty($body['levelPending'])],
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ], 20, false, true);
            } catch (Throwable) {
                // Without an answer the message is a request to the assistant.
                $this->respond(200, ['intent' => 'request']);
            }
            $intent = json_decode($text, true)['intent'] ?? null;
            $this->respond(200, ['intent' => in_array($intent, self::CHAT_INTENTS, true) ? $intent : 'request']);
        }
        if ($action === 'editor_catalog') {
            $this->respond(200, ['elements' => ilLearningPageAssistantEditorCatalog::insertionTypes(
                $body['contextRef'], (int) ($body['pageId'] ?? 0)
            )]);
        }
        if ($action === 'accordion_help') {
            // The ILIAS help page about accordions in the page editor, found with the search words of the text
            // "help_accordion_query" in the language of the user.
            $matches = ilLearningPageAssistantHelp::find(ilLearningPageAssistantPlugin::content('help_accordion_query'));
            $this->respond(200, ['titles' => array_slice(array_column($matches, 'title'), 0, 1)]);
        }
        if (in_array($action, ['open_saved_page', 'save_saved_page', 'preview_saved_page'], true)) {
            $this->savedPageCommand($action, $body);
        }
        if ($action === 'identify_page_answers') {
            $snapshot = $this->savedPageSnapshot($body, true);
            $blocks = array_map(static fn(array $block): array => [
                'text' => $block['text'], 'canMove' => $block['removable'], 'heading' => $block['heading'],
            ], $snapshot['draft']['blocks']);
            $reply = $this->requestModel([
                '_phase' => 'answer_identification',
                'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 1800,
                'text' => ['format' => ['type' => 'json_object']],
                'instructions' => ilLearningPageAssistantChains::build('answer_identification'),
                'input' => json_encode([
                    'blocks' => $blocks,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ], 45);
            $result = json_decode($reply, true);
            $groups = ilLearningPageAssistantSavedPage::validateAnswerGroups($snapshot, $result['groups'] ?? null);
            ilSession::set('xlpa_semantic_answers', [
                'version' => $snapshot['version'], 'target' => $body['target'], 'pageId' => $body['pageId'], 'groups' => $groups
            ]);
            $this->respond(200, ['solutionGroups' => $groups]);
        }
        if ($action === 'import_into_page') {
            $this->importIntoPage($body);
        }
        if ($action === 'import_word') {
            $this->importWord($body['token'] ?? null, $body['layout'] ?? null, $body['callouts'] ?? [],
                $body['edits'] ?? [], $body['hints'] ?? [], $body['title'] ?? null);
        }
        $editorHelp = $action === 'editor_help';
        $explainMode = $action === 'explain' || $editorHelp;
        $classifyMode = $action === 'classify_word';
        $savedPageAudit = $action === 'audit_page';
        $structuredPageAudit = $action === 'audit_saved_page';
        $auditMode = $action === 'audit_word' || $savedPageAudit || $structuredPageAudit;
        $savedRevision = $action === 'revise_saved_page';
        $reviseMode = $action === 'revise_word' || $savedRevision;
        $rebuildMode = $action === 'rebuild_word';
        $wordReview = $classifyMode || $auditMode || $reviseMode || $rebuildMode;
        if ($action === 'create_module') {
            $this->createModule($body['draftToken'] ?? null);
        }
        $question = $wordReview ? ilLearningPageAssistantPlugin::content('review_word_preview') : ($body['question'] ?? null);
        if (!is_string($question) || trim($question) === '' || strlen($question) > 3000) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('search_question_required')]);
        }

        $draftMode = $action === 'draft_module';
        $target = $body['target'] ?? 0;
        if ($draftMode && (!is_int($target) || !ilLearningPageAssistantLearningModule::canCreate($target))) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('module_creation_permission_missing')]);
        }
        $sources = $draftMode || $wordReview ? [] : ilLearningPageAssistantHelp::find($question);
        if (!$draftMode && !$explainMode && !$wordReview && $sources === []) {
            $this->respond(200, ['reply' => ilLearningPageAssistantPlugin::text('help_no_matching_excerpt'), 'sources' => []]);
        }

        $context = array_map(
            static fn(array $source): array => ['title' => $source['title'], 'text' => $source['text']],
            $sources
        );
        $instructions = match (true) {
            $explainMode => ilLearningPageAssistantChains::build('page_chat', ['editor_help' => $editorHelp]),
            $draftMode => ilLearningPageAssistantChains::build('initial_page'),
            default => ilLearningPageAssistantChains::build('help_answer'),
        };
        $page = $body['page'] ?? '';
        $input = ['frage' => $question, 'hilfe' => $context];
        $candidates = [];
        $classificationBlocks = [];
        $saved = null;
        if ($wordReview) {
            if ($savedPageAudit) {
                $target = $body['target'] ?? null;
                if (!is_int($target) || !ilLearningPageAssistantLearningModule::canAppendPages($target)) {
                    $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('module_edit_permission_missing')]);
                }
                $pageText = $body['page'] ?? null;
                if (!is_string($pageText) || trim($pageText) === '' || strlen($pageText) > 35000) {
                    $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('audit_text_unavailable')]);
                }
                $drafts = [];
            } elseif ($savedRevision || $structuredPageAudit) {
                $saved = $this->savedPageSnapshot($body, true);
                $drafts = $this->applyWordFormatting([$saved['draft']], [], $body['edits'] ?? [], [], true);
            } else {
                $drafts = $this->wordDrafts($body['token'] ?? null, $body['layout'] ?? null);
                if ($auditMode || $reviseMode || $rebuildMode) {
                    $drafts = $this->applyWordFormatting($drafts, $body['callouts'] ?? [], $body['edits'] ?? [], $body['hints'] ?? []);
                }
            }
            $sections = [];
            $removable = [];
            $restylable = [];
            $editorTypes = [];
            $pageLayout = [];
            $bytes = 0;
            foreach ($drafts as $pageIndex => $draft) {
                // Quoted material (a box "Citation": article, letter, quotation) keeps its wording when a saved page is revised.
                $sourceText = [];
                if ($savedRevision) {
                    foreach ($draft['blocks'] as $blockIndex => $block) {
                        if (($block['block'] ?? '') === 'Citation') {
                            $sourceText[$blockIndex] = true;
                        }
                    }
                }
                $sections[] = ['seitentitel' => $draft['title']];
                foreach ($draft['blocks'] ?? [] as $blockIndex => $block) {
                    $id = $pageIndex . ':' . $blockIndex;
                    $duplicateTitle = $blockIndex === 0 && count($draft['blocks']) > 1
                        && trim($block['text']) === trim($draft['title']);
                    $eligible = !$duplicateTitle && !isset($sourceText[$blockIndex]) && $block['text'] !== '' && !isset($block['rows'])
                        && ($reviseMode || $auditMode || $block['heading'] === 0);
                    $bytes += strlen($block['text']) + strlen($block['hintAfter']['text'] ?? '');
                    if ($bytes > 35000 || count($sections) >= 400) {
                        $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('block_analysis_document_too_long')]);
                    }
                    if ($eligible) {
                        $candidates[$id] = $block['heading'] > 0
                            || in_array($block['callout'] ?? '', ilLearningPageAssistantLearningModule::HEADING_STYLES, true);
                        if ($savedRevision && ($block['removable'] ?? false) && count($draft['blocks']) > 1) {
                            $removable[$id] = true;
                        }
                        if ($savedRevision && ($block['restylable'] ?? false)) {
                            $restylable[$id] = true;
                        }
                    }
                    if ($classifyMode && $eligible) {
                        $classificationBlocks[$id] = $block;
                    }
                    if ($auditMode && isset($block['rows'])) {
                        $candidates[$id] = 'table';
                    }
                    $sections[] = [
                        'id' => $id,
                        ...(isset($block['rows'])
                            ? ['tabelle' => ['zeilen' => $block['rows'], 'kopfzeilen' => max(1, $block['headerRows'] ?? 0),
                                'verbundene_spalten' => $block['colSpans'] ?? [],
                                'eingebettete_tabellen' => $block['nestedTables'] ?? []]]
                            : ['text' => $block['text']]),
                        'ueberschriftenebene' => $block['heading'],
                        'formatierung' => $block['callout'] ?? '',
                        ...(!empty($block['solution']) ? ['loesung' => true] : []),
                        'hinweis_danach' => $block['hintAfter'] ?? '',
                        'bildverweise' => $block['imageIds'] ?? [],
                        'klassifizierbar' => $eligible,
                        ...($savedRevision ? ['entfernbar' => isset($removable[$id]), 'textblock' => $block['block'] ?? '',
                            'umgestaltbar' => isset($restylable[$id])] : []),
                        ...($classifyMode && $eligible
                            ? ['hervorhebung_moeglich' => ilLearningPageAssistantLearningModule::allowsAutomaticCallout($block)]
                            : []),
                        'hinweis_moeglich' => $eligible || ($auditMode && isset($block['rows'])),
                    ];
                }
            }
            $instructions = ilLearningPageAssistantChains::build('block_classification');
            $input = ['abschnitte' => $sections];
            $pdfRebuild = false;
            if ($rebuildMode) {
                $settings = ilLearningPageAssistantPlugin::settings();
                $pendingImport = ilSession::get('xlpa_word_draft');
                if (is_array($pendingImport)) {
                    self::importLanguage($pendingImport);
                }
                $input['bildbeschriftungen'] = array_filter(array_map(
                    static fn(array $image): string => (string) ($image['alt'] ?? ''),
                    $pendingImport['draft']['media'] ?? []
                ));
                $pdfRebuild = ($pendingImport['format'] ?? null) === 'pdf'
                    || ($pendingImport['draft']['serverPdf'] ?? false) === true
                    || ($body['faithful'] ?? false) === true;
                if ($pdfRebuild) {
                    if (($pendingImport['draft']['pdfCleanupStarted'] ?? false)
                        || ($pendingImport['draft']['pdfCleanupComplete'] ?? false)) {
                        $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('pdf_cleanup_already_started')]);
                    }
                    $pendingImport['draft']['pdfCleanupStarted'] = true;
                    ilSession::set('xlpa_word_draft', $pendingImport);
                    if (is_array($pendingImport['draft']['plan'] ?? null)) {
                        $pendingImport = $this->respondWithPagePlan($pendingImport, (string) $body['token']);
                    }
                }
                // The import follows the administration only; the teacher's own preferences come in after it.
                $instructions = ilLearningPageAssistantChains::build($pdfRebuild ? 'import_pdf_text' : 'import_word', self::designData(0));
            }
            if ($reviseMode) {
                $revision = $body['revision'] ?? null;
                if (!is_string($revision) || trim($revision) === '' || strlen($revision) > 6000) {
                    $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('revision_request_required')]);
                }
                $input['aenderungswunsch'] = $revision;
                $perspective = in_array($body['perspective'] ?? null, ilLearningPageAssistantDocuments::BUTTONS, true) ? $body['perspective'] : null;
                $optimizePage = $savedRevision && ($perspective !== null
                    || $revision === ilLearningPageAssistantPlugin::text('saved_page_improve_request'));
                $assessLevel = $optimizePage && ($body['assessLevel'] ?? false) === true;
                if ($optimizePage && !$assessLevel) {
                    $level = $body['targetLevel'] ?? null;
                    if (!is_string($level) || trim($level) === '' || mb_strlen($level) > 200) {
                        $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('saved_page_level_invalid')]);
                    }
                    $input['bestaetigtes_zielniveau'] = trim($level);
                    $levelPrompt = ilLearningPageAssistantPlugin::levelPrompt($level);
                    if ($levelPrompt !== '') $input['zielniveau_beschreibung'] = $levelPrompt;
                }
                $input['ilias_hilfe'] = array_map(static fn(array $entry): array => [
                    'title' => $entry['title'], 'text' => $entry['text'],
                ], ilLearningPageAssistantHelp::find($revision));
                if ($savedRevision) {
                    $pageLayout = ilLearningPageAssistantSavedPage::layout($saved);
                    $input['seitenaufbau'] = $pageLayout;
                    $input['seitenkontext'] = ilLearningPageAssistantSavedPage::searchContext($saved['document'], $revision);
                    $editorTypes = ilLearningPageAssistantEditorCatalog::insertionTypes($body['target'], $body['pageId']);
                    $input['editor_actions'] = ilLearningPageAssistantEditorCatalog::operations();
                    $input['editor_elements'] = ilLearningPageAssistantEditorCatalog::describeInsertionTypes($editorTypes);
                }
                $instructions = $savedRevision
                    ? ilLearningPageAssistantChains::build('saved_page_revision', [
                        'preferences' => ilLearningPageAssistantPreferences::items($DIC->user()->getId()),
                        'optimize' => $optimizePage,
                        'interactive' => $perspective === 'interactive',
                        'perspective' => $perspective !== null,
                        'perspective_instructions' => $perspective !== null ? trim(ilLearningPageAssistantPlugin::prompt('perspective_' . $perspective . '_prompt')) : '',
                    ])
                    : ilLearningPageAssistantChains::build('text_revision');
            }
            if ($auditMode) {
                $sourceComparison = false;
                if ($savedPageAudit) {
                    $input = ['sichtbare_lernmodulseite' => $pageText];
                } elseif (!$structuredPageAudit) {
                    $pending = ilSession::get('xlpa_word_draft');
                    if (isset($pending['originalText'])) {
                        $input['originaltext_zum_abgleich'] = $pending['originalText'];
                        $input['urspruengliche_beispieltabellen'] = $pending['originalNestedTables'] ?? [];
                        $sourceComparison = true;
                    }
                    $input['importhinweis'] = !empty($pending['draft']['images'])
                        ? ilLearningPageAssistantPlugin::text('word_images_partially_imported')
                        : ilLearningPageAssistantPlugin::text('word_images_linked_locally');
                }
                $instructions = ilLearningPageAssistantChains::build('audit', ['visible_page' => $savedPageAudit, 'source_comparison' => $sourceComparison]);
            }
        }
        if ($explainMode) {
            $pageContext = is_string($page) ? mb_strcut($page, 0, 18000) : '';
            $pageId = $body['pageId'] ?? null;
            $refId = $body['contextRef'];
            if (is_int($pageId) && $pageId > 0 && ilLMObject::_lookupType($pageId) === 'pg'
                && ilLMObject::_lookupContObjID($pageId) === ilObject::_lookupObjId($refId)) {
                ilLearningPageAssistantLearningModule::ensurePageObject($refId, $pageId);
                $document = new DOMDocument();
                $xml = (new ilLMPage($pageId))->getXMLContent();
                if ($xml !== '' && stripos($xml, '<!DOCTYPE') === false
                    && $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                    $pageContext = ilLearningPageAssistantSavedPage::searchContext($document, $question) ?: $pageContext;
                }
            }
            $input = ['frage' => $question, 'seitentext' => $pageContext, 'ilias_hilfe' => $context];
            if ($editorHelp) {
                $input['editor_elements'] = ilLearningPageAssistantEditorCatalog::describeInsertionTypes(
                    ilLearningPageAssistantEditorCatalog::insertionTypes($refId, is_int($pageId) ? $pageId : 0)
                );
                $input['editor_actions'] = ilLearningPageAssistantEditorCatalog::operations();
            }
            $input['ansicht'] = is_string($body['view'] ?? null) ? mb_strcut($body['view'], 0, 500) : '';
            $conversation = $body['conversation'] ?? [];
            $input['gespraech'] = [];
            // Earlier turns of the conversation, identified by language-neutral roles ("user", "assistant") like in the
            // learner chat. The keys of the model input ("gespraech", "rolle") belong to the configured prompts.
            foreach (is_array($conversation) ? array_slice($conversation, -12) : [] as $turn) {
                if (is_array($turn) && in_array($turn['role'] ?? '', ['user', 'assistant'], true) && is_string($turn['text'] ?? null)) {
                    $input['gespraech'][] = ['rolle' => $turn['role'], 'text' => mb_strcut($turn['text'], 0, 2500)];
                }
            }
        }
        if ($draftMode || $explainMode || $wordReview) {
            $input['antwortformat'] = 'JSON';
        }
        if (!empty($assessLevel)) {
            // The level prompt and the levels of the administration; the AI has to choose one of them.
            $levels = ilLearningPageAssistantPlugin::levels();
            $instructions = ilLearningPageAssistantChains::build('level_assessment');
            $input['niveaustufen'] = $levels;
            $input['sprache_der_oberflaeche'] = ilLearningPageAssistantPlugin::content('saved_page_level_language');
        }
        $payload = [
            'model' => ilLearningPageAssistantPlugin::aiModel(),
            ...($rebuildMode ? ['_model' => ilLearningPageAssistantPlugin::planModel()] : []),
            // The phase names the step in the run history (see ilLearningPageAssistantTrace::aiRequest()).
            '_phase' => match (true) {
                !empty($assessLevel) => 'level',
                $rebuildMode => 'page_rebuild',
                $classifyMode => 'classification',
                $auditMode => 'audit',
                $reviseMode => 'revision',
                $draftMode => 'draft',
                $explainMode => 'explanation',
                default => 'chat',
            },
            'instructions' => $instructions,
            // A draft request is the configured prompt followed by the teacher's request.
            'input' => $draftMode ? ilLearningPageAssistantChains::build('initial_page_request') . "\n" . $question
                : json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'store' => false,
            'reasoning' => ['effort' => 'low'],
            'max_output_tokens' => $rebuildMode ? 12000 : (($explainMode || $wordReview) ? 3200 : 1200),
        ];
        if ($draftMode || $explainMode || $wordReview) {
            $payload['text'] = ['format' => ['type' => 'json_object']];
        }
        if (!empty($assessLevel)) {
            unset($payload['reasoning']);
            $payload['text']['format'] = [
                'type' => 'json_schema',
                'name' => 'learning_page_level',
                'strict' => true,
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'level' => $levels ? ['type' => 'string', 'enum' => array_column($levels, 'name')] : ['type' => 'string'],
                        'reason' => ['type' => 'string'],
                    ],
                    'required' => ['level', 'reason'],
                    'additionalProperties' => false,
                ],
            ];
        }
        $timeout = !empty($assessLevel) ? 20 : ($rebuildMode && !$pdfRebuild ? 110 : ($wordReview ? 75 : 35));
        $text = $this->requestModel($payload, $timeout);
        $proposal = json_decode($text, true);
        // The import only builds the general page layout from the document. Its one check is source fidelity: the
        // AI must not change the content. One review round, no revision; what the check still sees is shown as open
        // points. Pedagogical checking and fine-tuning follow on the saved page.
        if ($rebuildMode && !empty($proposal['blocks'])) {
            $expected = array_merge([], ...array_column($drafts[0]['blocks'], 'imageIds'));
            $text = $this->reviewDraftProposal($payload, $proposal, true,
                static fn(array $value): ?array => self::rebuiltWordDraft($value, $expected, $pdfRebuild, $pdfRebuild ? $drafts[0]['blocks'] : []),
                0, true, true);
        }
        if ($reviseMode && (!empty($proposal['edits']) || !empty($proposal['media_moves']) || !empty($proposal['inserts']))) {
            $buildReviewDocument = static function (array $value) use ($sections, $savedRevision, $candidates, $removable, $restylable, $editorTypes, $drafts, $pageLayout, $saved, $body): array {
                    if ($savedRevision) {
                        $result = self::savedRevisionResult($value, $candidates, $removable, $editorTypes, $drafts[0]['blocks'], $restylable);
                        $document = self::applyReviewEdits($sections, (array) $result['edits'], (array) $result['headings'], $result['inserts']);
                        $moves = ilLearningPageAssistantSavedPage::validMediaMoves($value['media_moves'] ?? null, $pageLayout);
                        $order = array_keys($pageLayout);
                        foreach ($moves as $image => $before) {
                            $order = array_values(array_diff($order, [$image]));
                            array_splice($order, array_search($before, $order, true), 0, [$image]);
                        }
                        $document['layout_order'] = $order;
                        $built = self::reviewIliasLayout($saved, $drafts[0]['blocks'], $result, $moves);
                        $document['ilias_layout'] = $built['layout'];
                        $learnerView = self::reviewLearnerView($body, $saved['draft']['title'], $built['xml']);
                        if ($learnerView !== null) {
                            $document['learner_view'] = $learnerView;
                        }
                        return $document;
                    }
                    return self::applyReviewEdits($sections,
                        self::validatedTextEdits(is_array($value['edits'] ?? null) ? $value['edits'] : [], $candidates, $removable));
                };
            // Optimizing a saved page yields a draft that the teacher reviews before saving: one revision round,
            // then the valid draft is shown together with the points the review still sees.
            $draftForTeacher = $savedRevision && !empty($perspective);
            $text = $this->reviewDraftProposal($payload, $proposal, false, $buildReviewDocument,
                $draftForTeacher ? 1 : 3, $draftForTeacher);
        }
        if (!empty($assessLevel)) {
            $result = json_decode($text, true);
            foreach (['level', 'reason'] as $key) {
                if (!is_string($result[$key] ?? null) || trim($result[$key]) === '') {
                    $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('saved_page_level_failed')]);
                }
            }
            $this->respond(200, ['level' => mb_substr(trim($result['level']), 0, 200),
                'reason' => mb_substr(trim($result['reason']), 0, 400), 'levels' => array_column($levels, 'name')]);
        }
        if ($rebuildMode) {
            $expectedImages = array_merge([], ...array_column($drafts[0]['blocks'], 'imageIds'));
            $draft = self::rebuiltWordDraft(json_decode($text, true), $expectedImages, $pdfRebuild,
                $pdfRebuild ? $drafts[0]['blocks'] : []);
            if ($draft === null) {
                $this->respond(502, ['error' => $pdfRebuild
                    ? ilLearningPageAssistantPlugin::text('pdf_cleanup_failed')
                    : ilLearningPageAssistantPlugin::text('word_rebuild_result_incomplete')]);
            }
            $pending = ilSession::get('xlpa_word_draft');
            if (!is_array($pending) || !hash_equals($pending['token'], $body['token'])) {
                $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('worksheet_changed')]);
            }
            $pending['originalText'] ??= $pending['draft']['single'][0]['text'];
            $pending['originalNestedTables'] ??= array_values(array_filter(array_column($pending['draft']['single'][0]['blocks'], 'nestedTables')));
            $pending['draft']['single'] = [self::asInOriginal($draft, ilLearningPageAssistantPattern::boxesTasks(
                ilLearningPageAssistantPattern::forPage(0, (string) ($pending['draft']['pagePlan'] ?? ''))['key']))];
            // The target level of the page is suggested right away; the teacher can change it in the chat.
            $pending['draft']['level'] = $this->assessImportLevel($draft);
            if ($pdfRebuild) {
                $pending['draft']['pdfCleanupComplete'] = true;
            }
            ilSession::set('xlpa_word_draft', $pending);
            $hints = [];
            foreach (array_slice((array) (json_decode($text, true)['hinweise'] ?? []), 0, 3) as $hint) {
                if (is_string($hint) && trim($hint) !== '') {
                    $hints[] = mb_substr(trim($hint), 0, 300);
                }
            }
            if (($draft['droppedImages'] ?? 0) > 0) {
                $hints[] = ilLearningPageAssistantPlugin::text('import_images_dropped', (string) $draft['droppedImages']);
            }
            $this->respond(200, ['preview' => $pending['draft'], 'suggestions' => $hints, 'level' => $pending['draft']['level'],
                'restored' => array_map(static fn(string $line): string => mb_strimwidth($line, 0, 160, '…'), array_slice($draft['restored'] ?? [], 0, 12)),
                'openPoints' => array_slice($this->openReviewPoints, 0, 3),
                // Why the page plan was not used (see respondWithPagePlan).
                'notice' => (string) ($pending['draft']['planFallback'] ?? '')]);
        }
        if ($reviseMode) {
            $result = json_decode($text, true);
            if ($savedRevision) {
                $response = self::savedRevisionResult($result, $candidates, $removable, $editorTypes, $drafts[0]['blocks'], $restylable);
                $response['openPoints'] = array_slice($this->openReviewPoints, 0, 4);
                $response['proposed'] = count(is_array($result['edits'] ?? null) ? $result['edits'] : [])
                    + count(is_array($result['inserts'] ?? null) ? $result['inserts'] : [])
                    + count(is_array($result['media_moves'] ?? null) ? $result['media_moves'] : []);
                // Paragraphs with several labelled lines can be divided by the plugin itself.
                $response['tidy'] = count(array_filter($drafts[0]['blocks'], static fn(array $block): bool
                    => ilLearningPageAssistantSavedPage::labelledLines($block['text']) !== []));
                if (!empty($result['edits']) && !(array) $response['edits'] && !(array) $response['headings'] && !(array) $response['splits']) {
                    // Kept for diagnosis: the model proposed changes that did not pass validation.
                    $response['rejectedEdits'] = mb_substr(json_encode($result['edits'], JSON_UNESCAPED_UNICODE) ?: '', 0, 3000);
                }
                if (!$response['inserts'] && !empty($result['inserts'])) {
                    // Kept for diagnosis: the model proposed new blocks that did not pass validation.
                    $response['rejectedInserts'] = mb_substr(json_encode($result['inserts'], JSON_UNESCAPED_UNICODE) ?: '', 0, 1500);
                }
                if (!empty($perspective) && !$response['needsClarification'] && !(array) $response['splits']) {
                    $response['splits'] = (object) $this->blockSplits($drafts[0]['blocks'], $restylable);
                }
                $response['mediaMoves'] = (object) ($response['needsClarification'] ? []
                    : ilLearningPageAssistantSavedPage::validMediaMoves($result['media_moves'] ?? null, $pageLayout));
                if (empty($perspective) && isset($result['preference'])) {
                    $learned = ilLearningPageAssistantPreferences::add($DIC->user()->getId(), $result['preference'], 'learned');
                    if ($learned !== null) {
                        $response['learned'] = $learned['text'];
                    }
                }
                $this->respond(200, $response);
            }
            if (!is_string($result['reply'] ?? null) || !is_array($result['edits'] ?? null)) {
                $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('suggested_edits_invalid')]);
            }
            $edits = self::validatedTextEdits($result['edits'], $candidates, $removable);
            $this->respond(200, ['reply' => mb_substr($result['reply'], 0, 1500), 'edits' => (object) $edits]);
        }
        if ($auditMode) {
            $result = json_decode($text, true);
            if (!is_string($result['summary'] ?? null) || !is_array($result['findings'] ?? null)) {
                $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('audit_result_invalid')]);
            }
            $findings = [];
            $usedIds = [];
            foreach (array_slice($result['findings'], 0, 5) as $finding) {
                if (!is_array($finding) || !is_string($finding['location'] ?? null)
                    || !is_string($finding['issue'] ?? null) || !is_string($finding['suggestion'] ?? null)) {
                    continue;
                }
                $entry = [
                    'location' => mb_substr($finding['location'], 0, 200),
                    'issue' => mb_substr($finding['issue'], 0, 500),
                    'suggestion' => mb_substr($finding['suggestion'], 0, 800),
                    'severity' => ($finding['severity'] ?? '') === 'blocker' ? 'blocker' : 'improvement',
                ];
                $edit = $finding['edit'] ?? null;
                $blockId = $finding['blockId'] ?? null;
                if (is_string($blockId) && isset($candidates[$blockId])) {
                    $entry['blockId'] = $blockId;
                }
                $id = $edit['id'] ?? null;
                $replacement = $edit['text'] ?? null;
                $kind = ($edit['kind'] ?? '') === 'hint' ? 'hint' : 'replace';
                if (!$savedPageAudit && is_string($id) && isset($candidates[$id]) && !isset($usedIds[$id])
                    && ($kind === 'hint' || $candidates[$id] !== 'table')
                    && self::validAiReplacement($replacement, $kind === 'replace' && $candidates[$id] === true)) {
                    $style = $edit['style'] ?? null;
                    $entry['edit'] = [
                        'id' => $id, 'text' => trim($replacement), 'kind' => $kind,
                        'style' => in_array($style, ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS, true)
                            ? $style : 'Information',
                    ];
                    $usedIds[$id] = true;
                }
                $findings[] = $entry;
            }
            $this->respond(200, [
                'summary' => mb_substr($result['summary'], 0, 800),
                'findings' => $findings,
                'needsRebuild' => !$savedPageAudit && !$structuredPageAudit && ($result['needsRebuild'] ?? false) === true,
            ]);
        }
        if ($classifyMode) {
            $result = json_decode($text, true);
            if (!is_array($result['suggestions'] ?? null)) {
                $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('block_suggestions_invalid')]);
            }
            $suggestions = [];
            foreach ($result['suggestions'] as $item) {
                $id = $item['id'] ?? null;
                $style = $item['style'] ?? null;
                if (is_string($id) && isset($classificationBlocks[$id]) && is_string($style)
                    && ((in_array($style, ilLearningPageAssistantLearningModule::HEADING_STYLES, true)
                            && self::validAiReplacement($classificationBlocks[$id]['text'], true)
                            && !preg_match('/[.!?]\s*$/u', $classificationBlocks[$id]['text']))
                        || (in_array($style, ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS, true)
                            && ilLearningPageAssistantLearningModule::allowsAutomaticCallout($classificationBlocks[$id])))) {
                    $suggestions[$id] = $style;
                }
            }
            $this->respond(200, ['suggestions' => (object) $suggestions]);
        }
        if ($explainMode) {
            $result = json_decode($text, true);
            if (!is_string($result['reply'] ?? null) || trim($result['reply']) === '') {
                $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('chat_reply_invalid')]);
            }
            $this->respond(200, ['reply' => $result['reply']]);
        }
        if ($draftMode) {
            $draft = json_decode($text, true);
            foreach (['title' => 120, 'page' => 120, 'text' => 5000] as $field => $limit) {
                $value = $draft[$field] ?? null;
                if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $limit
                    || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                    $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('module_draft_invalid')]);
                }
            }
            $token = bin2hex(random_bytes(32));
            ilSession::set('xlpa_module_draft', ['token' => $token, 'target' => $target, 'draft' => $draft]);
            $this->respond(200, [
                'draft' => $draft,
                'draftToken' => $token,
                'targetName' => ilObject::_lookupTitle(ilObject::_lookupObjId($target)),
            ]);
        }
        $this->respond(200, ['reply' => $text, 'sources' => array_column($sources, 'title')]);
    }

    private static function validatedTextEdits(array $changes, array $candidates, array $removable): array
    {
        $edits = [];
        foreach ($changes as $edit) {
            $id = $edit['id'] ?? null;
            $replacement = $edit['text'] ?? null;
            if (is_string($replacement)) {
                $replacement = ilLearningPageAssistantLearningModule::normalizeLineBreaks($replacement);
            }
            if (is_string($id) && isset($candidates[$id])
                && (self::validAiReplacement($replacement, $candidates[$id]) || ($replacement === '' && isset($removable[$id])))) {
                $edits[$id] = trim($replacement);
            }
        }
        return $edits;
    }

    private static function applyReviewEdits(array $sections, array $edits, array $headings = [], array $inserts = []): array
    {
        $document = [];
        $added = [];
        foreach ($inserts as $number => $insert) {
            $added[$insert['after']][] = ['id' => 'neu:' . $number, 'text' => $insert['text'],
                'formatierung' => $insert['style'], 'neuer_block' => true];
        }
        foreach ($sections as $section) {
            $id = $section['id'] ?? '';
            if (isset($added[$id])) {
                // Appended after the section below, keeping the document order.
                $pending = $added[$id];
            }
            if (isset($edits[$id])) {
                if ($edits[$id] === '') {
                    continue;
                }
                $section['text'] = $edits[$id];
            }
            if (isset($headings[$id])) {
                if (is_int($headings[$id])) {
                    $section['ueberschriftenebene'] = $headings[$id];
                } else {
                    $section['formatierung'] = $headings[$id];
                }
            }
            $document[] = $section;
            if (isset($pending)) {
                array_push($document, ...$pending);
                unset($pending);
            }
        }
        return ['sections' => $document];
    }

    private static function reviewIliasLayout(array $snapshot, array $blocks, array $result, array $moves): array
    {
        $copy = $snapshot;
        $copy['document'] = clone $snapshot['document'];
        $xpath = new DOMXPath($copy['document']);
        $copy['paragraphs'] = array_map(
            static fn(DOMElement $node) => $xpath->query($node->getNodePath())->item(0),
            $snapshot['paragraphs']
        );
        foreach ((array) $result['edits'] as $id => $text) {
            $blocks[(int) substr($id, 2)]['text'] = $text;
        }
        $formats = [];
        foreach ((array) $result['headings'] as $id => $format) {
            $formats[(int) substr($id, 2)] = $format;
        }
        $splits = [];
        foreach ((array) ($result['splits'] ?? []) as $id => $parts) {
            $splits[(int) substr($id, 2)] = $parts;
        }
        $xml = ilLearningPageAssistantSavedPage::draftXml($copy, $blocks, false, false, [], false, $formats, $moves, $result['inserts'] ?? [], $splits);
        $copy['paragraphs'] = [];
        return ['layout' => array_values(ilLearningPageAssistantSavedPage::layout($copy)), 'xml' => $xml];
    }

    /**
     * Renders the proposal with the ILIAS page renderer, so that the review sees the learner view.
     */
    private static function reviewLearnerView(array $body, string $title, string $xml): ?array
    {
        try {
            $outline = ilLearningPageAssistantSavedPage::learnerOutline(
                ilLearningPageAssistantSavedPage::renderDraft($body['target'], $body['pageId'], $title, $xml)
            );
            return $outline ?: null;
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant learner view review: ' . $error::class . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
            return null;
        }
    }

    /** Open review points of a proposal accepted after the round limit. */
    private array $openReviewPoints = [];

    private function reviewDraftProposal(array $originalRequest, array $proposal, bool $pdfCleanup, callable $buildReviewDocument,
        int $maxRevisions = 3, bool $acceptAtLimit = false, bool $allowUnreviewedDraft = false): string
    {
        $revisionRequest = $originalRequest;
        $revisionRequest['max_output_tokens'] = max(6000, $originalRequest['max_output_tokens']);
        $revisionRequest['instructions'] .= "\n" . ilLearningPageAssistantChains::build('review_revision');
        $revisionRequest['_phase'] = 'review_revision';

        // Bound paid API requests and publish only a proposal that has passed both checks.
        for ($round = 0; $round <= $maxRevisions; $round++) {
            $reviewDocument = $buildReviewDocument($proposal);
            $review = [
                'model' => $originalRequest['model'],
                ...(isset($originalRequest['_model']) ? ['_model' => $originalRequest['_model']] : []),
                '_phase' => 'review',
                'store' => false,
                'reasoning' => ['effort' => 'low'],
                'max_output_tokens' => 3200,
                'text' => ['format' => [
                    'type' => 'json_schema',
                    'name' => 'learning_page_review',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'teacher' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'learner' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['teacher', 'learner'],
                        'additionalProperties' => false,
                    ],
                ]],
                // The chain names the language of the findings; "{language}" is the language of the user interface.
                'instructions' => ilLearningPageAssistantChains::build($pdfCleanup ? 'review_pdf' : 'review_draft', [], [],
                    ['{language}' => ilLearningPageAssistantPlugin::content('saved_page_level_language')]),
                'input' => json_encode([
                    'review_scope' => $pdfCleanup ? 'source_fidelity_only' : 'full_draft',
                    'source_and_request' => $originalRequest['input'],
                    'requirements' => $originalRequest['instructions'],
                    'proposal' => $proposal,
                    'document_after_edits' => $reviewDocument,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ];
            try {
                $feedback = json_decode($this->requestModel($review, $allowUnreviewedDraft ? 25 : 45, false, $allowUnreviewedDraft), true);
            } catch (RuntimeException $error) {
                if (!$allowUnreviewedDraft) {
                    throw $error;
                }
                $feedback = null;
            }
            if (!is_array($feedback['teacher'] ?? null) || !is_array($feedback['learner'] ?? null)) {
                ilLearningPageAssistantLog::warning('Learning Page Assistant: invalid review response in round ' . ($round + 1));
                if ($allowUnreviewedDraft && $reviewDocument !== null) {
                    $this->openReviewPoints[] = ilLearningPageAssistantPlugin::text('ws_import_review_unavailable');
                    return json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
                $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('proposal_review_failed')]);
            }
            if ($reviewDocument !== null && !$feedback['teacher'] && !$feedback['learner']) {
                return json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
            if ($round === $maxRevisions) {
                if ($acceptAtLimit && $reviewDocument !== null && $buildReviewDocument($proposal) !== null) {
                    foreach (['teacher', 'learner'] as $perspective) {
                        foreach (array_slice($feedback[$perspective], 0, 2) as $issue) {
                            if (is_string($issue) && trim($issue) !== '') {
                                $this->openReviewPoints[] = mb_strimwidth(trim(str_replace('\\/', '/', $issue)), 0, 300, '…');
                            }
                        }
                    }
                    return json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
                break;
            }
            $revisionRequest['input'] = json_encode([
                'original_input' => $originalRequest['input'],
                'proposal' => $proposal,
                'review_feedback' => $feedback,
                'document_after_edits' => $reviewDocument,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $proposal = json_decode($this->requestModel($revisionRequest, 75, false), true);
            if (!is_array($proposal)) {
                ilLearningPageAssistantLog::warning('Learning Page Assistant: invalid revision response after review round ' . ($round + 1));
                $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('proposal_review_failed')]);
            }
        }
        $message = ilLearningPageAssistantPlugin::text('proposal_review_limit');
        foreach (['teacher', 'learner'] as $perspective) {
            $issues = [];
            foreach (array_slice($feedback[$perspective], 0, 3) as $issue) {
                if (is_string($issue) && trim($issue) !== '') {
                    $issues[] = '• ' . mb_strimwidth(trim($issue), 0, 500, '…');
                }
            }
            if ($issues) {
                $message .= "\n\n" . ilLearningPageAssistantPlugin::text('proposal_review_' . $perspective)
                    . "\n" . implode("\n", $issues);
            }
        }
        $this->respond(422, ['error' => $message]);
    }


    private function requestModel(array $payload, int $timeout, bool $enforceChatCooldown = true, bool $failSoft = false): string
    {
        global $DIC;

        if (($payload['text']['format']['type'] ?? null) === 'json_object' && is_string($payload['input'] ?? null)) {
            // JSON mode requires the word "JSON" in the input (see JSON_MODE_MARKER).
            $payload['input'] = ilLearningPageAssistantPlugin::JSON_MODE_MARKER . "\n" . $payload['input'];
        }

        $key = ilLearningPageAssistantCredential::load();
        if ($key === null) {
            $this->respond(503, ['error' => ilLearningPageAssistantPlugin::text('ai_key_missing')]);
        }
        if ($enforceChatCooldown) {
            if (time() - (int) ilSession::get('xlpa_chat_last_request') < 3) {
                $this->respond(429, ['error' => ilLearningPageAssistantPlugin::text('chat_rate_limit_retry')]);
            }
            ilSession::set('xlpa_chat_last_request', time());
        }

        // A request may name its own model (the AI page plan); otherwise the model of the administration.
        $payload['model'] = $payload['_model'] ?? ilLearningPageAssistantPlugin::aiModel();
        unset($payload['_model']);
        // The step of the run this request belongs to, for the run history only; it is not sent.
        $phase = (string) ($payload['_phase'] ?? '');
        unset($payload['_phase']);
        // The administration can let a capable model think longer; more thinking needs more room and time for the answer.
        // Requests that ask for no effort keep the default of the model.
        $effort = ilLearningPageAssistantConnections::active()['effort'];
        if (isset($payload['reasoning']) && in_array($effort, ['low', 'medium', 'high'], true)) {
            $payload['reasoning']['effort'] = $effort;
            $factor = ['low' => 1, 'medium' => 2, 'high' => 4][$effort];
            if (isset($payload['max_output_tokens'])) {
                $payload['max_output_tokens'] = min(64000, (int) $payload['max_output_tokens'] * $factor);
            }
            $timeout = min(600, (int) round($timeout * ['low' => 1, 'medium' => 1.5, 'high' => 2.5][$effort]));
            @set_time_limit($timeout + 30);
        }
        // ilLearningPageAssistantAi translates the request for the provider of the active connection.
        $result = ilLearningPageAssistantAi::send($payload, $timeout, null, $key);
        $status = $result['status'];
        $raw = $result['raw'];
        if ($raw === null || $status < 200 || $status >= 300) {
            ilLearningPageAssistantTrace::aiRequest($result['payload'], $raw, $status, $result['seconds'], [],
                'HTTP ' . $status . ', cURL ' . $result['curl_error'], $phase);
            ilLearningPageAssistantLog::warning('AI request failed: ' . ilLearningPageAssistantConnections::active()['name']
                . ', HTTP ' . $status . ', cURL ' . $result['curl_error'] . ', API ' . ($result['error_code'] ?: 'unknown')
                . ($result['parameter'] !== '' ? ', parameter ' . $result['parameter'] : ''));
            $error = $result['curl_error'] === CURLE_OPERATION_TIMEDOUT
                ? ilLearningPageAssistantPlugin::text('ai_request_timeout')
                : match ($status) {
                    0 => ilLearningPageAssistantPlugin::text('ai_service_unreachable'),
                    400, 422 => ilLearningPageAssistantPlugin::text('assistant_ai_request_rejected'),
                    401, 403 => ilLearningPageAssistantPlugin::text('ai_credentials_rejected'),
                    429, 529 => ilLearningPageAssistantPlugin::text('ai_quota_reached'),
                    500, 502, 503, 504 => ilLearningPageAssistantPlugin::text('ai_service_temporarily_unavailable'),
                    default => ilLearningPageAssistantPlugin::text('ai_request_failed'),
                };
            // A refused key or an exhausted credit shows in the list of connections of the administration.
            if (in_array($status, [401, 403, 429, 529], true) || ($status === 0 && $result['curl_error'] !== CURLE_OPERATION_TIMEDOUT)) {
                ilLearningPageAssistantConnections::setProblem(ilLearningPageAssistantConnections::active()['id'],
                    $error . ($result['error_code'] !== '' ? ' (' . $result['error_code'] . ')' : ''));
            }
            $failSoft ? throw new RuntimeException($error . ' (HTTP ' . $status . ($result['error_code'] ? ', ' . $result['error_code'] : '')
                . ($result['parameter'] !== '' ? ', ' . $result['parameter'] : '') . ')') : $this->respond(502, ['error' => $error]);
        }
        ilLearningPageAssistantConnections::setProblem(ilLearningPageAssistantConnections::active()['id'], null);
        // Successful requests are logged too, with technical data only, so that the log shows the whole activity.
        ilLearningPageAssistantLog::info(sprintf('AI request: model %s, %.1f s, tokens in %d, out %d', (string) $payload['model'],
            $result['seconds'], $result['usage']['input_tokens'], $result['usage']['output_tokens']));
        ilLearningPageAssistantTrace::aiRequest($result['payload'], $result['text'], $status, $result['seconds'], $result['usage'],
            $result['incomplete'], $phase);
        if (trim($result['text']) === '') {
            $failSoft ? throw new RuntimeException(ilLearningPageAssistantPlugin::text('ai_text_reply_missing')
                    . ($result['incomplete'] !== '' ? ' (' . $result['incomplete'] . ')' : ''))
                : $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('ai_text_reply_missing')]);
        }
        return $result['text'];
    }

    /**
     * The state of the active AI connection for the top bar of the workspace: no key stored, or what the service said
     * when it last refused a request (key rejected, credit or limit reached, unreachable); otherwise fine.
     *
     * The click on it gives the details in the chat ("info"): connection, service, models, state, last success and
     * what the administration states about the processing of the data.
     *
     * @return array{ok: bool, state: string, text: string, detail: string, info: string}
     */
    private static function aiStatus(): array
    {
        $text = static fn(string $key, ...$values): string => ilLearningPageAssistantPlugin::text($key, ...$values);
        $connection = ilLearningPageAssistantConnections::active();
        $name = $connection['name'] . ' · ' . ilLearningPageAssistantPlugin::aiModel();
        $problem = ilLearningPageAssistantConnections::problem($connection['id']);
        $noKey = ilLearningPageAssistantCredential::load(ilLearningPageAssistantConnections::keyField($connection['id'])) === null;
        [$ok, $label, $detail, $state] = match (true) {
            $noKey => [false, $text('ws_ai_status_no_key'), $name, $text('ws_ai_info_no_key')],
            $problem !== null => [false, $text('ws_ai_status_failed'), $problem['text'] . ' · ' . date('d.m. H:i', $problem['time']) . ' · ' . $name,
                $text('ws_ai_info_failed', $problem['text'], date('d.m.Y H:i', $problem['time']))],
            // Nothing known yet since the last update: no request failed, but none succeeded either.
            ilLearningPageAssistantConnections::lastSuccess($connection['id']) === 0
                => [null, $text('ws_ai_status_unknown'), $name, $text('ws_ai_info_unknown')],
            default => [true, $text('ws_ai_status_ok'), $name, $text('ws_ai_info_ok')],
        };
        $lastSuccess = ilLearningPageAssistantConnections::lastSuccess($connection['id']);
        $note = ilLearningPageAssistantConnections::dataNote($connection['id']);
        $info = implode("\n", [
            $text('ws_ai_info_title', $state),
            $text('ws_ai_info_connection', $connection['name'], ilLearningPageAssistantAi::providerName($connection['provider'])),
            $text('ws_ai_info_models', ilLearningPageAssistantPlugin::aiModel(), ilLearningPageAssistantPlugin::planModel()),
            $text('ws_ai_info_last', $lastSuccess > 0 ? date('d.m.Y H:i', $lastSuccess) : $text('ws_ai_info_never')),
            $text('ws_ai_info_data', $note !== '' ? $note : $text('ws_ai_info_data_none')),
        ]);
        return ['ok' => $ok === true, 'state' => match ($ok) { true => 'ok', false => 'failed', null => 'unknown' },
            'text' => $label, 'detail' => $detail, 'info' => $info];
    }

    /**
     * "Verbindung jetzt prüfen": a short request to the active connection. Its answer (or refusal: key rejected, credit
     * or limit reached) is recorded like that of any other request; the new state goes back to the top bar.
     */
    private function aiCheck(): never
    {
        try {
            $this->requestModel(['input' => 'OK', 'max_output_tokens' => 64], 30, false, true);
        } catch (Throwable) {
            // A refusal is recorded by requestModel; an answer without text still shows that the service works.
        }
        $this->respond(200, ['aiStatus' => self::aiStatus()]);
    }

    private function createModule(mixed $token): never
    {
        global $DIC;

        $pending = ilSession::get('xlpa_module_draft');
        if (!is_array($pending) || !is_string($token) || !hash_equals($pending['token'], $token)) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('draft_outdated')]);
        }
        if (!ilLearningPageAssistantLearningModule::canCreate($pending['target'])) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('module_creation_permission_missing')]);
        }
        ilSession::set('xlpa_module_draft', null);
        try {
            $module = ilLearningPageAssistantLearningModule::create($pending['target'], $pending['draft']);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('Learning Page Assistant: the learning module could not be created: '
                . $error::class . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('module_creation_failed')]);
        }
        $this->respond(201, ['module' => $module]);
    }

    private function previewDocument(\Psr\Http\Message\ServerRequestInterface $request): never
    {
        global $DIC;
        $body = (array) $request->getParsedBody();
        $refId = filter_var($body['target'] ?? null, FILTER_VALIDATE_INT);
        if (!$refId || !ilLearningPageAssistantLearningModule::canAppendPages($refId)) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('module_edit_permission_missing')]);
        }
        if (($body['rights_confirmed'] ?? null) !== '1') {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('rights_required')]);
        }
        // The document comes from the computer (upload "document") or is a file object of ILIAS ("iliasRef", see
        // iliasFiles()) that the user may read.
        $upload = $request->getUploadedFiles()['document'] ?? null;
        $iliasRef = filter_var($body['iliasRef'] ?? null, FILTER_VALIDATE_INT);
        $iliasFile = $iliasRef ? self::readableIliasFile($iliasRef) : null;
        $name = $iliasFile !== null ? $iliasFile->getFileName()
            : ($upload instanceof \Psr\Http\Message\UploadedFileInterface ? (string) $upload->getClientFilename() : '');
        $format = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $size = $iliasFile !== null ? $iliasFile->getFileSize()
            : ($upload instanceof \Psr\Http\Message\UploadedFileInterface && $upload->getError() === UPLOAD_ERR_OK ? $upload->getSize() : null);
        if (($iliasFile === null && !$upload instanceof \Psr\Http\Message\UploadedFileInterface)
            || !in_array($format, ['docx', 'pdf'], true) || $size === null || $size > 4 * 1024 * 1024) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('document_upload_required')]);
        }
        $temporary = tempnam(sys_get_temp_dir(), 'xlpa-word-');
        if ($temporary === false) {
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('import_preparation_failed')]);
        }
        try {
            if ($iliasFile !== null) {
                self::copyIliasFile($iliasFile, $temporary);
            } else {
                $upload->moveTo($temporary);
            }
            $title = trim((string) preg_replace('/[\x00-\x1F]/u', '', pathinfo(str_replace('\\', '/', $name), PATHINFO_FILENAME)));
            $title = mb_substr($title ?: strtoupper($format), 0, 120);
            if ($format === 'pdf') {
                $draft = ilLearningPageAssistantPdf::readText($temporary, $title);
                // The drawings of the page plan are cut out of the PDF later (rule C): it is kept until then.
                if (is_array($draft['plan'] ?? null)) {
                    $draft['plan']['pdfCopy'] = ilLearningPageAssistantPdf::keepForPlan($temporary);
                }
            } else {
                $draft = ilLearningPageAssistantLearningModule::readWord($temporary, $title);
            }
        } catch (InvalidArgumentException $error) {
            $message = $error->getMessage();
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('Learning Page Assistant: reading the ' . $format . ' file failed: '
                . $error::class . ': ' . $error->getMessage() . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
            $message = ilLearningPageAssistantPlugin::text($format === 'pdf' ? 'pdf_local_failed' : 'document_processing_failed');
            // A missing program is a problem of the server, not of the file: say so instead of blaming the file.
            if ($format === 'pdf') {
                $missing = array_filter(ilLearningPageAssistantRequirements::check()['programs'],
                    static fn(array $program): bool => $program['required'] && !$program['found']);
                if ($missing !== []) {
                    $message = ilLearningPageAssistantPlugin::text('pdf_tools_missing', implode(', ', array_column($missing, 'name')));
                }
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        if (isset($message)) {
            $this->respond(400, ['error' => $message]);
        }
        if ($draft === null) {
            $this->respond(422, ['error' => ilLearningPageAssistantPlugin::text('pdf_no_text')]);
        }
        $token = bin2hex(random_bytes(32));
        $anchorId = max(0, (int) filter_var($body['anchorId'] ?? null, FILTER_VALIDATE_INT));
        ilSession::set('xlpa_word_draft', [
            'token' => $token, 'target' => $refId, 'anchorId' => $anchorId, 'draft' => $draft, 'format' => $format,
            'fileTitle' => $title,
        ]);
        $blockStyles = [];
        foreach (ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS as $style) {
            $blockStyles[$style] = ilLearningPageAssistantPlugin::text(ilLearningPageAssistantLearningModule::CALLOUT_STYLES[$style]);
        }
        // The page pictures of the AI page plan stay on the server.
        $this->respond(200, ['token' => $token, 'preview' => array_diff_key($draft, ['plan' => true]), 'blockStyles' => $blockStyles]);
    }

    /**
     * The pattern page data for a chain: the outlines of the pattern pages that apply (to a page, or to an import with
     * its page plan) and the switches "pattern" (there is one) and "patterns_several" (the AI picks one of several).
     *
     * @return array{pattern: string, patterns_several: bool}
     */
    private static function designData(int $pageId, string $pagePlan = ''): array
    {
        $outlines = ilLearningPageAssistantPattern::outlines($pageId, $pagePlan);
        return ['pattern' => implode("\n\n", $outlines), 'patterns_several' => count($outlines) > 1];
    }

    /**
     * The import rebuilds the document as it is: solutions stay text where the original has them, set off in colour
     * as worksheets usually show them ("solutionText"). Hiding them in an accordion is a change of the fine-tuning,
     * not of the import.
     */
    private static function asInOriginal(array $draft, bool $taskBoxes = false): array
    {
        foreach ($draft['blocks'] ?? [] as $index => $block) {
            if (!empty($block['solution'])) {
                $draft['blocks'][$index]['solutionText'] = true;
            }
            unset($draft['blocks'][$index]['solution']);
            // The writer leaves numbers and labels of tasks as they are (no T5 in the import).
            $draft['blocks'][$index]['asOriginal'] = true;
            // The box style of the tasks comes from the pattern page (Pattern::boxesTasks()), not from the original.
            if ($taskBoxes && isset($block['task'])) {
                $draft['blocks'][$index]['taskBox'] = true;
            }
        }
        // The head of a paper sheet comes again on every page (class, learning field, title). A learning page is one
        // page: the head stands once at the top. Only headings and boxes outside tasks that repeat word for word are
        // left out; tasks and solutions stay, also where a copy of the sheet repeats them.
        $seen = [];
        $draft['blocks'] = array_values(array_filter($draft['blocks'] ?? [], static function (array $block) use (&$seen): bool {
            $head = !isset($block['task']) && empty($block['solutionText']) && empty($block['imageIds']) && !isset($block['rows'])
                && ((int) ($block['heading'] ?? 0) > 0 || ($block['callout'] ?? '') !== '');
            if (!$head) {
                return true;
            }
            $key = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) ($block['text'] ?? ''))));
            if ($key === '' || isset($seen[$key])) {
                return $key === '';
            }
            $seen[$key] = true;
            return true;
        }));
        return $draft;
    }

    /**
     * Suggests the target level of an imported page: a short request of its own (phase "level") with the level prompt
     * and the levels of the administration. Returns the level and its reason, or null when the AI gave none; the
     * import goes on without a level then.
     *
     * @return array{level: string, reason: string}|null
     */
    private function assessImportLevel(array $draft): ?array
    {
        $levels = ilLearningPageAssistantPlugin::levels();
        if (!$levels) {
            return null;
        }
        $blocks = array_values(array_filter(array_map(static fn(array $block): string => trim((string) ($block['text'] ?? '')),
            $draft['blocks'] ?? []), static fn(string $text): bool => $text !== ''));
        try {
            $answer = json_decode($this->requestModel([
                '_phase' => 'level',
                'store' => false,
                'max_output_tokens' => 1200,
                'instructions' => ilLearningPageAssistantChains::build('level_assessment'),
                'input' => json_encode([
                    'seitentitel' => (string) ($draft['title'] ?? ''),
                    'abschnitte' => array_slice($blocks, 0, 200),
                    'niveaustufen' => $levels,
                    'sprache_der_oberflaeche' => ilLearningPageAssistantPlugin::content('saved_page_level_language'),
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'text' => ['format' => [
                    'type' => 'json_schema', 'name' => 'learning_page_level', 'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'level' => ['type' => 'string', 'enum' => array_column($levels, 'name')],
                            'reason' => ['type' => 'string'],
                        ],
                        'required' => ['level', 'reason'],
                        'additionalProperties' => false,
                    ],
                ]],
            ], 40, false, true), true);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::warning('Level of the imported page not assessed: ' . $error->getMessage());
            return null;
        }
        $level = is_string($answer['level'] ?? null) ? trim($answer['level']) : '';
        if (!ilLearningPageAssistantPageLevel::known($level)) {
            ilLearningPageAssistantLog::warning('Level of the imported page not assessed: unknown level in the answer');
            return null;
        }
        return ['level' => $level, 'reason' => mb_substr(trim((string) ($answer['reason'] ?? '')), 0, 400)];
    }

    /**
     * The page plan for a document: the one the administration chose, or, when the AI picks (AUTO), the one whose
     * purpose fits best. The AI sees the first pages as pictures and the text pieces; the history shows the request
     * (phase "page_plan_choice") with its reason. Without an answer the standard page plan applies.
     *
     * @return array{0: string, 1: string} key of the page plan and the reason of the AI ('' without a choice)
     */
    private function choosePagePlan(array $plan): array
    {
        $active = ilLearningPageAssistantPagePlans::active();
        if ($active !== ilLearningPageAssistantPagePlans::AUTO) {
            return [$active, ''];
        }
        $keys = array_column(ilLearningPageAssistantPagePlans::all(), 'key');
        $input = ilLearningPageAssistantPagePlan::input(['pages' => array_slice($plan['pages'], 0, 2, true)] + $plan);
        try {
            $answer = json_decode($this->requestModel([
                '_phase' => 'page_plan_choice',
                'instructions' => ilLearningPageAssistantChains::build('page_plan_choice', ['page_plans' => ilLearningPageAssistantPagePlans::choiceList()]),
                'input' => $input,
                'text' => ['format' => [
                    'type' => 'json_schema', 'name' => 'page_plan_choice', 'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'page_plan' => ['type' => 'string', 'enum' => $keys],
                            'reason' => ['type' => 'string'],
                        ],
                        'required' => ['page_plan', 'reason'],
                        'additionalProperties' => false,
                    ],
                ]],
                'store' => false,
            ], 90, false, true), true);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::warning('Page plan not chosen, the standard page plan applies: ' . $error->getMessage());
            return [ilLearningPageAssistantPagePlans::STANDARD, ''];
        }
        $key = is_string($answer['page_plan'] ?? null) && in_array($answer['page_plan'], $keys, true)
            ? $answer['page_plan'] : ilLearningPageAssistantPagePlans::STANDARD;
        // The log tab names the chosen page plan as well, next to the history.
        ilLearningPageAssistantLog::info('Page plan chosen by the AI: ' . (ilLearningPageAssistantPagePlans::get($key)['title'] ?? $key));
        return [$key,mb_substr(trim((string) ($answer['reason'] ?? '')), 0, 400)];
    }

    /**
     * The draft of a PDF from the page plan of the AI: the page plan (kind of sheet) is chosen, the AI plans the regions
     * and the draft is built from them (see ilLearningPageAssistantPagePlan). Used by the import and the import test.
     *
     * @return array{0: ?array, 1: string, 2: string, 3: ?string, 4: mixed, 5: int} draft (null on failure), page plan,
     *         its reason, the error, the answer of the AI, the number of requests
     */
    private function pagePlanDraft(array $plan, array $single, ?string $pdf = null): array
    {
        $draft = null;
        $reason = null;
        // Many pages take a capable model several minutes.
        @set_time_limit(420);
        // The page plan of the administration, or the one the AI picks for this document (see choosePagePlan).
        [$pagePlan, $pagePlanReason] = $this->choosePagePlan($plan);
        $attempts = 0;
        $faults = null;
        try {
            $instructions = ilLearningPageAssistantChains::build('import_pdf_plan', self::designData(0, $pagePlan)
                + ['page_plan_rules' => ilLearningPageAssistantPagePlans::rules($pagePlan)]);
            // An answer without valid piece numbers is asked for once more (see ilLearningPageAssistantPagePlan::plan).
            $result = ilLearningPageAssistantPagePlan::plan(function (array $input) use ($instructions, &$attempts): string {
                $attempts++;
                return $this->requestModel([
                    '_phase' => 'page_plan',
                    '_model' => ilLearningPageAssistantPlugin::planModel(),
                    'instructions' => $instructions,
                    'input' => $input,
                    'text' => ['format' => ilLearningPageAssistantPagePlan::format()],
                    'reasoning' => ['effort' => 'medium'],
                    'store' => false,
                    'max_output_tokens' => 32000,
                ], 360, false, true);
            }, $plan, (string) ($single['title'] ?? ''));
            $draft = $result['draft'];
            $answer = $result['answer'];
            if ($draft === null) {
                $faults = $result['faults'];
                $reason = ilLearningPageAssistantPlugin::text('pdf_plan_invalid', (string) $faults['unplaced'], (string) $faults['pieces']);
            }
        } catch (Throwable $error) {
            $reason = mb_substr($error->getMessage(), 0, 200);
        }
        // The drawings the plan marked (regions "figure") are cut out of the page; one that cannot be cut is left out.
        if (is_array($draft) && !empty($draft['figures'])) {
            $draft['media'] = ilLearningPageAssistantPdf::cutFigures($pdf, $draft['figures'], $plan['pages']);
            // A drawing that cannot be cut out gives back the pictures of the PDF inside its frame (see
            // ilLearningPageAssistantPagePlan::build); a block left without picture and text goes.
            $kept = [];
            foreach ($draft['blocks'] as $block) {
                $ids = [];
                foreach ($block['imageIds'] ?? [] as $id) {
                    $lost = is_string($id) && str_starts_with($id, 'pdf-figure-') && !isset($draft['media'][$id]);
                    $ids = [...$ids, ...($lost ? ($draft['coveredImages'][$id] ?? []) : [$id])];
                }
                if ($ids !== ($block['imageIds'] ?? [])) {
                    $block['imageIds'] = $ids;
                    if ($ids === [] && trim((string) ($block['text'] ?? '')) === '' && !isset($block['rows'])) {
                        continue;
                    }
                }
                $kept[] = $block;
            }
            $draft['blocks'] = $kept;
        }
        // The last plan is kept for diagnosis: the numbered pieces, the answer of the AI and what was built from it.
        @file_put_contents(ilLearningPageAssistantPlugin::lastPlanFile(), json_encode([
            'time' => date('c'), 'model' => ilLearningPageAssistantPlugin::planModel(),
            'pagePlan' => $pagePlan, 'pagePlanReason' => $pagePlanReason,
            'fragments' => $plan['fragments'], 'images' => array_map(static fn(array $image): array => $image, $plan['images']),
            'answer' => $answer ?? null, 'error' => $reason ?? null, 'attempts' => $attempts, 'faults' => $faults,
            'blocks' => $draft['blocks'] ?? null, 'restored' => $draft['restored'] ?? null, 'figures' => $draft['figures'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return [$draft, $pagePlan, $pagePlanReason, $reason, $answer ?? null, $attempts];
    }

    /**
     * Import test of the administration (see ilLearningPageAssistantImportTest): "import_test_list" names the PDF
     * worksheets of the test collection, or with "containerRef" the PDF files in that part of the repository;
     * "import_test" imports one of them ("file", or "iliasRef" for a file of the repository) like the workspace does,
     * creates no page, compares the draft with the original and keeps everything in the data directory.
     */
    private function importTest(string $action, array $body): never
    {
        global $DIC;
        if (!$DIC->rbac()->system()->checkAccess('write', SYSTEM_FOLDER_ID)) {
            $this->respond(403, ['error' => 'administrators only']);
        }
        if ($action === 'import_test_list') {
            $container = filter_var($body['containerRef'] ?? null, FILTER_VALIDATE_INT);
            if (!$container) {
                $this->respond(200, ['files' => ilLearningPageAssistantImportTest::files()]);
            }
            $files = [];
            foreach ($DIC->repositoryTree()->getSubTree($DIC->repositoryTree()->getNodeData($container), true, ['file']) as $node) {
                $file = self::readableIliasFile((int) $node['child']);
                if ($file !== null && strtolower($file->getFileExtension()) === 'pdf') {
                    $files[] = ['ref' => (int) $node['child'], 'name' => $file->getFileName(), 'title' => (string) $node['title']];
                }
            }
            $this->respond(200, ['files' => $files]);
        }
        $iliasRef = filter_var($body['iliasRef'] ?? null, FILTER_VALIDATE_INT);
        $temporary = null;
        if ($iliasRef) {
            $iliasFile = self::readableIliasFile($iliasRef);
            if ($iliasFile === null || strtolower($iliasFile->getFileExtension()) !== 'pdf') {
                $this->respond(404, ['error' => 'unknown file']);
            }
            $name = 'ref' . $iliasRef . '_' . $iliasFile->getFileName();
            $temporary = tempnam(sys_get_temp_dir(), 'xlpa-test-');
            self::copyIliasFile($iliasFile, (string) $temporary);
            $path = (string) $temporary;
        } else {
            $name = is_string($body['file'] ?? null) ? $body['file'] : '';
            $path = ilLearningPageAssistantImportTest::path($name);
        }
        if ($path === null) {
            $this->respond(404, ['error' => 'unknown file']);
        }
        $started = microtime(true);
        try {
            $read = ilLearningPageAssistantPdf::readText($path, pathinfo($name, PATHINFO_FILENAME));
        } catch (Throwable $error) {
            $read = null;
            $readError = $error->getMessage();
        }
        // The copy of a repository file stays until the drawings of the plan are cut out of it (rule C).
        $removeTemporary = static function () use ($temporary): void {
            if ($temporary !== null && is_file($temporary)) {
                unlink($temporary);
            }
        };
        $plan = $read['plan'] ?? null;
        if (!is_array($plan)) {
            $removeTemporary();
            $comparison = ['ok' => false, 'error' => $readError ?? 'no text or no page plan'];
            @file_put_contents(ilLearningPageAssistantImportTest::resultFile($name), json_encode(['file' => $name, 'comparison' => $comparison],
                JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->respond(200, ['file' => $name, 'comparison' => $comparison]);
        }
        $single = $read['single'][0] ?? [];
        ilLearningPageAssistantContentLanguage::use(ilLearningPageAssistantContentLanguage::detect(implode("\n",
            array_map(static fn(array $block): string => trim((string) ($block['text'] ?? '')), $single['blocks'] ?? []))));
        try {
            [$draft, $pagePlan, $pagePlanReason, $reason, $answer, $attempts] = $this->pagePlanDraft($plan, $single, $path);
        } finally {
            $removeTemporary();
        }
        // Without a usable plan the sheet is imported without page plan (see respondWithPagePlan): the test compares
        // the draft of that import before the AI cleanup.
        $fallback = $draft === null;
        if ($fallback) {
            $draft = $single;
        }
        $comparison = ilLearningPageAssistantImportTest::compare($plan, $fallback ? null : $answer, $draft)
            + ['pagePlan' => $pagePlan, 'error' => $reason, 'attempts' => $attempts, 'planFallback' => $fallback,
                'seconds' => round(microtime(true) - $started, 1)];
        if (!$fallback) {
            $draft = self::asInOriginal($draft,
                ilLearningPageAssistantPattern::boxesTasks(ilLearningPageAssistantPattern::forPage(0, $pagePlan)['key']));
        }
        @file_put_contents(ilLearningPageAssistantImportTest::resultFile($name), json_encode([
            'file' => $name, 'time' => date('c'), 'model' => ilLearningPageAssistantPlugin::planModel(),
            'pagePlan' => $pagePlan, 'pagePlanReason' => $pagePlanReason, 'comparison' => $comparison,
            'blocks' => $draft['blocks'] ?? null, 'answer' => $answer,
            'fragments' => $plan['fragments'], 'images' => $plan['images'],
            'figures' => $draft['figures'] ?? [], 'figureMedia' => $draft['media'] ?? [],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $this->respond(200, ['file' => $name, 'comparison' => $comparison, 'blocks' => $draft['blocks'] ?? null]);
    }

    /**
     * The import of a PDF with the page plan of the AI. Without a usable plan, also after the second request, the sheet
     * is not lost: the import goes on without page plan, as with the page plan switched off, and the chat says why.
     * Returns the pending import for that path.
     */
    private function respondWithPagePlan(array $pending, string $token): array
    {
        $plan = $pending['draft']['plan'];
        $single = $pending['draft']['single'][0] ?? [];
        self::importLanguage($pending);
        [$draft, $pagePlan, $pagePlanReason, $reason] = $this->pagePlanDraft($plan, $single,
            ilLearningPageAssistantPdf::planCopy($plan['pdfCopy'] ?? null));
        // The kept PDF is no longer needed once the plan is built, or once the import goes on without it.
        ilLearningPageAssistantPdf::removePlanCopy($plan['pdfCopy'] ?? null);
        if (empty($draft)) {
            unset($pending['draft']['plan']);
            $pending['draft']['planFallback'] = ilLearningPageAssistantPlugin::text('pdf_plan_fallback', (string) ($reason ?? ''));
            ilSession::set('xlpa_word_draft', $pending);
            return $pending;
        }
        $current = ilSession::get('xlpa_word_draft');
        if (!is_array($current) || !hash_equals($current['token'], $token)) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('worksheet_changed')]);
        }
        $current['originalText'] ??= $single['text'] ?? '';
        $current['draft']['single'] = [self::asInOriginal($draft,
            ilLearningPageAssistantPattern::boxesTasks(ilLearningPageAssistantPattern::forPage(0, $pagePlan)['key']))];
        // The target level of the page is suggested right away; the teacher can change it in the chat.
        $current['draft']['level'] = $this->assessImportLevel($draft);
        // The page plan is kept with the page, so that its optimisations apply the matching pattern page.
        $current['draft']['pagePlan'] = $pagePlan;
        // Why: the reason of the AI, or the page plan the administration set for all documents. The chat shows it.
        $current['draft']['pagePlanReason'] = $pagePlanReason;
        $current['draft']['pagePlanSource'] = ilLearningPageAssistantPagePlans::active() !== ilLearningPageAssistantPagePlans::AUTO
            ? ilLearningPageAssistantPageLevel::PLAN_SETTING : ilLearningPageAssistantPageLevel::PLAN_AI;
        $current['draft']['pdfCleanupComplete'] = true;
        // The drawings cut out of the PDF (rule C) join the pictures of the draft.
        $current['draft']['media'] = ($current['draft']['media'] ?? []) + ($draft['media'] ?? []);
        $current['draft']['importNotice'] = ilLearningPageAssistantPlugin::text('pdf_plan_used');
        unset($current['draft']['plan']);
        ilSession::set('xlpa_word_draft', $current);
        $this->respond(200, ['preview' => $current['draft'], 'suggestions' => [], 'level' => $current['draft']['level'],
            'restored' => array_map(static fn(string $line): string => mb_strimwidth($line, 0, 160, '…'), array_slice($draft['restored'], 0, 12)),
            'openPoints' => array_values(array_filter([
                $draft['restored'] ? ilLearningPageAssistantPlugin::text('pdf_plan_restored') : '',
                $draft['spelling'] ? sprintf(ilLearningPageAssistantPlugin::text('pdf_plan_spelling'), implode(', ', $draft['spelling'])) : '',
            ]))]);
    }

    private function wordDrafts(mixed $token, mixed $layout): array
    {
        $pending = ilSession::get('xlpa_word_draft');
        if (!is_array($pending) || !is_string($token) || !hash_equals($pending['token'], $token)
            || $layout !== 'single' || count($pending['draft']['single'] ?? []) !== 1) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('document_preview_expired')]);
        }
        if (!ilLearningPageAssistantLearningModule::canAppendPages($pending['target'])) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('module_edit_permission_missing')]);
        }
        return $pending['draft']['single'];
    }

    private function savedPageSnapshot(array $body, bool $requireVersion): array
    {
        $target = $body['target'] ?? null;
        $pageId = $body['pageId'] ?? null;
        if (!is_int($target) || !is_int($pageId) || !ilLearningPageAssistantLearningModule::canAppendPages($target)) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('saved_page_unavailable')]);
        }
        try {
            $snapshot = ilLearningPageAssistantSavedPage::read($target, $pageId);
        } catch (InvalidArgumentException $error) {
            $this->respond(400, ['error' => $error->getMessage()]);
        }
        if ($requireVersion && (!is_string($body['version'] ?? null) || !hash_equals($snapshot['version'], $body['version']))) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('saved_page_changed')]);
        }
        // Work on the page (not just opening it) writes in the language of the page's content.
        if ($requireVersion) {
            ilLearningPageAssistantContentLanguage::forPage($pageId);
        }
        return $snapshot;
    }

    /**
     * The language of the document of an import (see ilLearningPageAssistantContentLanguage), found once from its
     * read text and kept with the pending import; set as the language of the content of this request.
     */
    private static function importLanguage(array &$pending): string
    {
        if (!isset($pending['contentLanguage'])) {
            $text = [];
            foreach ($pending['draft']['single'] ?? [] as $page) {
                foreach ($page['blocks'] ?? [] as $block) {
                    $text[] = trim((string) ($block['text'] ?? ''));
                }
            }
            $pending['contentLanguage'] = ilLearningPageAssistantContentLanguage::detect(implode("\n", array_filter($text)));
            ilSession::set('xlpa_word_draft', $pending);
        }
        ilLearningPageAssistantContentLanguage::use((string) $pending['contentLanguage']);
        return (string) $pending['contentLanguage'];
    }

    private function savedPageCommand(string $action, array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, $action !== 'open_saved_page');
        if ($action === 'open_saved_page') {
            $this->respond(200, ['version' => $snapshot['version'], 'draft' => $snapshot['draft'],
                'accordionsToClose' => ilLearningPageAssistantSavedPage::accordionsToClose($snapshot['document'])->length,
                // How far the pattern page is on the saved page: the chat names its button after the next step
                // ("Musterseite anwenden", "Fehlende Infos ergänzen" or "Feintuning", see templateState()).
                'templateState' => self::templateState((int) ($body['pageId'] ?? 0))]);
        }

        // Parts of a draft that no longer fit the page are left out and reported, so that the rest can still be shown.
        $dropped = ['edits' => [], 'headings' => [], 'splits' => [], 'inserts' => 0, 'accordion' => false];
        $edits = [];
        foreach (is_array($body['edits'] ?? null) ? $body['edits'] : [] as $id => $text) {
            $index = is_string($id) && preg_match('/^0:(0|[1-9][0-9]*)$/D', $id) ? (int) substr($id, 2) : -1;
            $block = $snapshot['draft']['blocks'][$index] ?? null;
            $valid = $block !== null && is_string($text) && !isset($block['rows'])
                && ($text === '' ? ilLearningPageAssistantSavedPage::deletable($snapshot['draft']['blocks'], $index)
                    : self::validAiReplacement($text, $block['heading'] > 0));
            if ($valid) {
                $edits[$id] = $text;
            } else {
                $dropped['edits'][] = $id;
            }
        }
        $draft = $this->applyWordFormatting([$snapshot['draft']], [], $edits, [], true)[0];
        $requestedMoves = $body['mediaMoves'] ?? [];
        $mediaMoves = $requestedMoves ? ilLearningPageAssistantSavedPage::validMediaMoves(
            $requestedMoves, ilLearningPageAssistantSavedPage::layout($snapshot)
        ) : [];
        $headings = [];
        foreach (is_array($body['headings'] ?? null) ? $body['headings'] : [] as $id => $level) {
            $index = is_string($id) && preg_match('/^0:(0|[1-9][0-9]*)$/D', $id) ? (int) substr($id, 2) : -1;
            $block = $draft['blocks'][$index] ?? [];
            $heading = in_array($level, [1, 2, 3], true);
            if (!$block || $block['text'] === '' || ($heading && empty($block['removable'])) || (!$heading && (empty($block['restylable'])
                    || !in_array($level, [...ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS, 'Standard'], true)))
                || !self::validAiReplacement($block['text'], $heading)) {
                $dropped['headings'][] = $id;
                continue;
            }
            $headings[$index] = $level;
        }
        $requestedSplits = is_array($body['splits'] ?? null) ? $body['splits'] : [];
        $splits = ilLearningPageAssistantSavedPage::validSplits($requestedSplits, $draft['blocks']);
        foreach (array_keys($requestedSplits) as $id) {
            if (!isset($splits[(int) substr((string) $id, 2)])) {
                $dropped['splits'][] = $id;
            }
        }
        $requestedInserts = is_array($body['inserts'] ?? null) ? $body['inserts'] : [];
        $inserts = ilLearningPageAssistantSavedPage::validInserts($requestedInserts, $draft['blocks']);
        $dropped['inserts'] = count($requestedInserts) - count($inserts);
        $accordion = ($body['solutionAccordion'] ?? false) === true;
        $semantic = ilSession::get('xlpa_semantic_answers');
        $answerGroups = ($body['semanticAccordion'] ?? false) === true && is_array($semantic)
            && $semantic['version'] === $snapshot['version'] && $semantic['target'] === $body['target']
            && $semantic['pageId'] === $body['pageId'] ? $semantic['groups'] : [];
        if ($accordion && ($body['semanticAccordion'] ?? false) === true && !$answerGroups) {
            $accordion = false;
            $dropped['accordion'] = true;
        }
        if ($accordion) {
            foreach ($answerGroups as $group) {
                foreach ($group as $index) {
                    if (is_int($index) && $draft['blocks'][$index]['text'] === '') {
                        $accordion = false;
                        $dropped['accordion'] = true;
                    }
                }
            }
        }
        try {
            if ($action === 'preview_saved_page') {
                $xml = ilLearningPageAssistantSavedPage::draftXml($snapshot, $draft['blocks'], $accordion,
                    ($body['nativeSuperscripts'] ?? false) === true, $answerGroups, ($body['closeAccordions'] ?? false) === true, $headings, $mediaMoves, $inserts, $splits,
                    ($body['tidy'] ?? false) === true);
                $html = ilLearningPageAssistantSavedPage::renderDraft($body['target'], $body['pageId'], $snapshot['draft']['title'], $xml);
                if (trim($html) === '') throw new RuntimeException('Empty rendered draft');
                $this->respond(200, ['html' => $html, 'dropped' => $dropped, 'inserts' => $inserts]);
            }
            $before = $snapshot['page']->getXMLContent();
            ilLearningPageAssistantSavedPage::persist(
                $snapshot, $draft['blocks'], $accordion, ($body['nativeSuperscripts'] ?? false) === true,
                $answerGroups, ($body['closeAccordions'] ?? false) === true, $headings, $mediaMoves, $inserts, $splits,
                ($body['tidy'] ?? false) === true
            );
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant ' . $action . ': ' . $error::class
                . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text($action === 'preview_saved_page'
                ? 'saved_page_presentation_failed' : 'saved_page_save_failed')]);
        }
        $this->respond(200, ['saved' => true, 'history' => $this->rememberSave($body, $before), 'visible' => self::makeVisible($body),
            'importOriginal' => ilLearningPageAssistantPageLevel::importState((int) $body['pageId'])]);
    }

    /** The validation messages ILIAS returns when it rejects page XML, short enough for the chat. */
    private static function updateErrors(mixed $result): string
    {
        $messages = [];
        $list = is_array($result) ? $result : [];
        array_walk_recursive($list, static function ($value) use (&$messages): void {
            if (is_scalar($value) && trim((string) $value) !== '') {
                $messages[] = trim((string) $value);
            }
        });
        if (!is_array($result) && is_scalar($result)) {
            $messages[] = 'update: ' . var_export($result, true);
        }
        return mb_substr(implode(' | ', array_unique($messages)), 0, 400);
    }

    /** After every save the page is in the table of contents and online; a failure here does not undo the save. */
    private static function makeVisible(array $body): array
    {
        try {
            return ilLearningPageAssistantLearningModule::makeVisible((int) ($body['target'] ?? 0), (int) ($body['pageId'] ?? 0));
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant makeVisible: ' . $error::class . ' in ' . basename($error->getFile()) . ':' . $error->getLine()
                . ' ' . mb_substr($error->getMessage(), 0, 200));
            return ['failed' => true];
        }
    }

    private static function validAiReplacement(mixed $text, bool $heading): bool
    {
        return is_string($text) && trim($text) !== '' && strlen($text) <= 12000
            && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)
            // A heading is one short line.
            && (!$heading || (mb_strlen($text) <= 120 && !preg_match('/\R/u', $text)));
    }

    /**
     * Paragraphs inside a text block that consist of several parts separated by blank lines are split at those
     * blank lines. A short, focused AI request decides which block each part belongs to; the wording stays unchanged.
     */
    private function blockSplits(array $blocks, array $restylable): array
    {
        $candidates = [];
        foreach ($blocks as $index => $block) {
            if (!isset($restylable['0:' . $index]) || ($block['block'] ?? '') === '') {
                continue;
            }
            $parts = array_values(array_filter(array_map('trim', preg_split('/\n\h*\n/u', $block['text']) ?: []), 'strlen'));
            if (count($parts) >= 2 && count($parts) <= 8) {
                $candidates['0:' . $index] = ['textblock' => $block['block'], 'teile' => $parts];
            }
        }
        if (!$candidates) {
            return [];
        }
        $styles = [...ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS, 'Standard'];
        try {
            $answer = json_decode($this->requestModel([
                '_phase' => 'block_split',
                'model' => ilLearningPageAssistantPlugin::aiModel(),
                'store' => false,
                'max_output_tokens' => 1500,
                'text' => ['format' => [
                    'type' => 'json_schema',
                    'name' => 'block_parts',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => ['absaetze' => ['type' => 'array', 'items' => [
                            'type' => 'object',
                            'properties' => [
                                'id' => ['type' => 'string'],
                                'styles' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $styles]],
                            ],
                            'required' => ['id', 'styles'],
                            'additionalProperties' => false,
                        ]]],
                        'required' => ['absaetze'],
                        'additionalProperties' => false,
                    ],
                ]],
                'instructions' => ilLearningPageAssistantChains::build('block_split'),
                'input' => json_encode(['absaetze' => $candidates], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ], 45, false, true), true);
        } catch (Throwable) {
            return [];
        }
        $splits = [];
        foreach (is_array($answer['absaetze'] ?? null) ? $answer['absaetze'] : [] as $entry) {
            $id = $entry['id'] ?? null;
            $chosen = $entry['styles'] ?? null;
            if (!is_string($id) || !isset($candidates[$id]) || !is_array($chosen)
                || count($chosen) !== count($candidates[$id]['teile'])
                || count(array_unique($chosen)) === 1 && $chosen[0] === $candidates[$id]['textblock']) {
                continue;
            }
            $parts = [];
            foreach ($candidates[$id]['teile'] as $number => $text) {
                $parts[] = ['text' => $text, 'style' => $chosen[$number]];
            }
            $splits[$id] = $parts;
        }
        $valid = ilLearningPageAssistantSavedPage::validSplits($splits, $blocks);
        $result = [];
        foreach ($valid as $index => $parts) {
            $result['0:' . $index] = $parts;
        }
        return $result;
    }

    private const OPTIMIZE_DRAFT = 'xlpa_optimize_draft';
    /**
     * Buttons whose base prompt a teacher could supplement with own additions in earlier versions (user preference
     * xlpa_add_<button>); they become own prompts (see migrateOwnPrompt()).
     */
    private const PERSONAL_BASE_BUTTONS = ['own', 'learner', 'interactive', 'block_selftest', 'block_quiz', 'block_tasks', 'block_imagemap', 'block_hints', 'block_challenge', 'block_flashcards', 'block_glossary', 'block_starter'];
    /** The answers of the chain "chat_intent": what a chat message asks the workspace for. */
    private const CHAT_INTENTS = ['confirm', 'solutions_show', 'solutions_hide', 'optimize_all', 'graphic', 'request'];

    /** How each building block is written as page blocks; the building block prompt says what goes in. */
    private const FORMATTED_BLOCKS = ['block_selftest', 'block_quiz', 'block_tasks', 'block_hints', 'block_challenge', 'block_flashcards', 'block_glossary', 'block_starter', 'block_checklist'];
    /** How questions fit into the order of the page: they test what came before and never give away what comes later. */
    private const OWN_PROMPT = 'xlpa_own_prompt';

    /**
     * Optimizes a saved page as a whole: the AI returns the complete page as blocks, the plugin checks and repairs
     * it, keeps the draft in the session and returns the rendered learner view with the list of real changes.
     */
    private function optimizePage(array $body): never
    {
        global $DIC;

        $target = $body['target'] ?? null;
        $pageId = $body['pageId'] ?? null;
        if (!is_int($target) || !is_int($pageId)) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('saved_page_unavailable')]);
        }
        $snapshot = $this->savedPageSnapshot($body, true);
        // The uploads of a page made of several files, for "Musterseite anwenden" and the named prompt
        // "Mehrere Uploads zu einer Seite ordnen" (filled below).
        $uploads = [];
        $multiUpload = false;
        $perspective = in_array($body['perspective'] ?? null, ilLearningPageAssistantDocuments::BUTTONS, true) ? $body['perspective'] : null;
        $request = is_string($body['request'] ?? null) ? trim($body['request']) : '';
        $level = is_string($body['targetLevel'] ?? null) ? trim($body['targetLevel']) : '';
        // The automatic mode applies several base perspectives in one pass, each with its chosen prompt.
        $chain = [];
        foreach (is_array($body['chain'] ?? null) ? array_slice($body['chain'], 0, 3) : [] as $step) {
            if (is_array($step) && in_array($step['perspective'] ?? null, ['own', 'colleague', 'learner'], true)) {
                $chain[] = $step;
            }
        }
        if ($chain) {
            $perspective = null;
            $request = implode(' ', array_map(static fn(array $step): string
                => ilLearningPageAssistantPlugin::content('ws_perspective_' . $step['perspective'] . '_request'), $chain));
        }
        // "Feinschliff" without a perspective: one general polish pass (its task is a language variable, its rule polish_prompt).
        $polish = ($body['polish'] ?? false) === true;
        if ($polish && $perspective === null && $request === '') {
            $request = ilLearningPageAssistantPlugin::content('ws_polish_request');
        }
        // An own prompt of the teacher ("Meine Prompts", chosen under "Individuell optimieren") runs on its own, as a
        // request with the prompt as its rule (chain "optimize_request", data "documents").
        $documents = '';
        if ($perspective === null && !$chain && is_int($body['document'] ?? null) && ($body['documentScope'] ?? '') === 'own') {
            $document = ilLearningPageAssistantDocuments::get($body['document'], $DIC->user()->getId());
            if ($document === null || (trim($document['checklist']) === '' && trim($document['prompt']) === '')) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('docs_missing')]);
            }
            $documents = ilLearningPageAssistantDocuments::promptBlock($document, true);
            $request = ilLearningPageAssistantPlugin::content('ws_own_prompt_request', $document['title']);
        }
        // A request may carry pasted questions of the teacher, so it may be long.
        if (($perspective === null && ($request === '' || mb_strlen($request) > 12000)) || mb_strlen($level) > 200) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('revision_request_required')]);
        }
        // A follow-up request continues the current draft of this page.
        $base = $snapshot['document'];
        $stored = ilSession::get(self::OPTIMIZE_DRAFT);
        if (is_string($body['token'] ?? null) && is_array($stored) && hash_equals($stored['token'], $body['token'])
            && $stored['target'] === $target && $stored['pageId'] === $pageId && $stored['version'] === $snapshot['version']) {
            $draft = new DOMDocument();
            if ($draft->loadXML($stored['xml'], LIBXML_NONET)) {
                $base = $draft;
            }
        }
        // The solution part ("Lösungen" and everything below it) is not optimized: it is taken off before the AI sees
        // the page and put back unchanged afterwards, so that an optimization cannot move, wrap or double it.
        $base = clone $base;
        $solutionPart = self::takeSolutionPart($base);
        $elements = ilLearningPageAssistantOptimizer::elements($base);
        if (!$elements || count($elements) > 300) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('saved_page_no_editable_text')]);
        }
        // The instructions come from the chain of the button (ilLearningPageAssistantChains, tab "Ketten" of the
        // administration). The code only collects the data and switches of this run.
        $requireTask = false;
        $fillMissing = false;
        $overrides = [];
        $emphasisTitles = [];
        if ($perspective !== null) {
            $personal = '';
            // The parts of the perspective the teacher ticked in the list of "Check" take the place of its whole
            // standard prompt (see ilLearningPageAssistantChecks); assigned prompts of the school still apply.
            $aspects = array_values(array_filter(is_array($body['aspects'] ?? null) ? $body['aspects'] : [], 'is_string'));
            if ($aspects) {
                $personal = ilLearningPageAssistantChecks::perspectiveInstructions($perspective, $aspects);
                if ($personal === '') {
                    $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_check_none_chosen')]);
                }
                // Parts the teacher strengthened under "Individuell optimieren": the AI goes about them more thoroughly.
                foreach (array_intersect($aspects, array_filter(is_array($body['emphasis'] ?? null) ? $body['emphasis'] : [], 'is_string')) as $key) {
                    $emphasisTitles[] = (string) (ilLearningPageAssistantChecks::get($key)['title'] ?? $key);
                }
            }
            if ($personal !== '') {
                $overrides['perspective_' . $perspective . '_prompt'] = $personal;
            }
        }
        // A chosen named prompt of the school or of the teacher, assigned to this button.
        if (is_int($body['document'] ?? null) && $perspective !== null) {
            $document = ilLearningPageAssistantDocuments::get($body['document'], ($body['documentScope'] ?? '') === 'own' ? $DIC->user()->getId() : 0);
            if ($document === null || !in_array($perspective, $document['buttons'], true)
                || (trim($document['checklist']) === '' && trim($document['prompt']) === '')) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('docs_missing')]);
            }
            $documents .= ilLearningPageAssistantDocuments::promptBlock($document);
            $multiUpload = ilLearningPageAssistantDocuments::isMultiUploadEntry($document['id']);
            $requireTask = ilLearningPageAssistantDocuments::isWorksheetPatternEntry($document['id']);
            $fillMissing = ilLearningPageAssistantDocuments::isWorksheetFillEntry($document['id']);
            // "Musterseite anwenden" on a page made of several uploads: the AI orders them into one page and gets the
            // list of uploads in the input ("uploads").
            if ($requireTask) {
                $uploads = self::pageUploads($pageId);
                if (count($uploads) > 1) {
                    $multiUpload = true;
                } else {
                    $uploads = [];
                }
            }
        }
        // Further named prompts of the same button in the same pass ("Individuell optimieren" ticks several prompts of
        // one perspective): one request instead of one each, so that e.g. transitions are not added again and again.
        if ($perspective !== null && is_array($body['documents'] ?? null)) {
            foreach (array_slice($body['documents'], 0, 4) as $extra) {
                if (!is_array($extra) || !is_int($extra['document'] ?? null)) {
                    continue;
                }
                $document = ilLearningPageAssistantDocuments::get($extra['document'], ($extra['documentScope'] ?? '') === 'own' ? $DIC->user()->getId() : 0);
                if ($document === null || !in_array($perspective, $document['buttons'], true)
                    || (trim($document['checklist']) === '' && trim($document['prompt']) === '')) {
                    $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('docs_missing')]);
                }
                $documents .= ilLearningPageAssistantDocuments::promptBlock($document);
                $fillMissing = $fillMissing || ilLearningPageAssistantDocuments::isWorksheetFillEntry($document['id']);
                $multiUpload = $multiUpload || ilLearningPageAssistantDocuments::isMultiUploadEntry($document['id']);
            }
        }
        // "Mehrere Uploads zu einer Seite ordnen": the list of uploads of the page (if the import recorded it).
        if ($multiUpload && $uploads === []) {
            $uploads = self::pageUploads($pageId);
        }
        // The automatic mode: each base perspective of the run with its own chain, name and chosen prompt.
        $chainSteps = [];
        foreach ($chain as $step) {
            $name = $step['perspective'];
            $text = ilLearningPageAssistantPlugin::content('label_perspective_' . $name) . ': '
                . ilLearningPageAssistantChains::build('perspective_' . $name);
            if (is_int($step['document'] ?? null)) {
                $document = ilLearningPageAssistantDocuments::get($step['document'], ($step['documentScope'] ?? '') === 'own' ? $DIC->user()->getId() : 0);
                if ($document === null || !in_array($name, $document['buttons'], true)
                    || (trim($document['checklist']) === '' && trim($document['prompt']) === '')) {
                    $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('docs_missing')]);
                }
                $text .= ilLearningPageAssistantDocuments::promptBlock($document);
                $requireTask = $requireTask || ilLearningPageAssistantDocuments::isWorksheetPatternEntry($document['id']);
                $fillMissing = $fillMissing || ilLearningPageAssistantDocuments::isWorksheetFillEntry($document['id']);
            }
            $chainSteps[] = $text;
        }
        // "Feinschliff": the page right after its import (ILIAS history) goes with it, as the original to compare with.
        $importElements = [];
        if ($polish) {
            $imported = ilLearningPageAssistantPageLevel::importContent($pageId);
            $importDocument = new DOMDocument();
            if ($imported !== null && $importDocument->loadXML($imported, LIBXML_NONET)) {
                self::takeSolutionPart($importDocument);
                $importElements = ilLearningPageAssistantOptimizer::elements($importDocument);
            }
        }
        $preferences = ilLearningPageAssistantPreferences::items($DIC->user()->getId());
        $instructions = ilLearningPageAssistantChains::build(match (true) {
            $chain !== [] => 'optimize_auto',
            $perspective === null => 'optimize_request',
            default => 'optimize_' . $perspective,
        }, self::designData($pageId) + [
            'preferences' => $preferences,
            'documents' => $documents,
            'emphasis' => implode('; ', $emphasisTitles),
            'chain_steps' => implode("\n", $chainSteps),
            'template' => $requireTask,
            'fill' => $fillMissing,
            'multi_upload' => $multiUpload,
            'level' => $level !== '',
            'request' => $request !== '',
            'polish' => $polish,
            'import_page' => $importElements !== [],
        ], $overrides);
        $input = [
            'seitenname' => $snapshot['draft']['title'],
            'zielniveau' => $level,
            'zielniveau_beschreibung' => ilLearningPageAssistantPlugin::levelPrompt($level),
            'auftrag' => $request !== '' ? $request : ilLearningPageAssistantPlugin::content('ws_perspective_' . $perspective . '_request'),
            'seite' => ilLearningPageAssistantOptimizer::describe($elements),
        ] + ($importElements ? ['seite_nach_import' => ilLearningPageAssistantOptimizer::describe($importElements)] : [])
            + (!empty($uploads) ? ['uploads' => $uploads] : []);
        $payload = [
            'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 16000,
            // Building blocks mostly transcribe or add short items: little thinking, so long pages stay within time.
            'reasoning' => ['effort' => in_array($perspective ?? '', self::FORMATTED_BLOCKS, true) ? 'low' : 'medium'],
            'text' => ['format' => ['type' => 'json_object']],
            'instructions' => $instructions,
            'input' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
        $payload['_phase'] = 'block_conversion';
        $proposal = json_decode($this->requestModel($payload, 170), true);
        $blocks = ilLearningPageAssistantOptimizer::blocks($proposal, $elements, $perspective === 'block_checklist');
        // "Feinschliff" may take away text remnants of the paper (Optimizer::withoutRemnants()).
        $issuesOf = static fn(array $blocks): array => $polish
            ? ilLearningPageAssistantOptimizer::withoutRemnants(ilLearningPageAssistantOptimizer::issues($blocks, $elements), $elements)
            : ilLearningPageAssistantOptimizer::issues($blocks, $elements);
        $issues = $issuesOf($blocks);
        // The automatic mode leaves the corrections to the plugin's own repair, which takes seconds instead of minutes.
        // "Musterseite anwenden" always gets the round: the AI checks its page against the parts the pattern requires.
        if ($blocks && ($issues || $requireTask) && empty($body['quick']) && !in_array($perspective ?? '', self::FORMATTED_BLOCKS, true)) {
            // One correction round with the problems the plugin found itself.
            $payload['reasoning'] = ['effort' => 'low'];
            $payload['input'] = json_encode($input + [
                'dein_vorschlag' => $proposal,
                'pruefung' => array_column($issues, 'text'),
                'hinweis' => "\n" . ilLearningPageAssistantChains::build('optimize_fix')
                    . ($requireTask ? "\n" . ilLearningPageAssistantChains::build('template_check') : ''),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            try {
                $payload['_phase'] = 'block_fix';
                $second = json_decode($this->requestModel($payload, 170, false, true), true);
                $secondBlocks = ilLearningPageAssistantOptimizer::blocks($second, $elements);
                $secondIssues = $issuesOf($secondBlocks);
                if ($secondBlocks && count($secondIssues) <= count($issues)) {
                    [$proposal, $blocks, $issues] = [$second, $secondBlocks, $secondIssues];
                }
            } catch (Throwable) {
                // The first proposal is repaired below.
            }
        }
        $ideas = is_string($proposal['ideas'] ?? null) ? mb_substr(trim($proposal['ideas']), 0, 600) : '';
        // A building block only adds; its remarks about the run are no help to the teacher.
        if (in_array($perspective ?? '', self::FORMATTED_BLOCKS, true)) {
            $ideas = '';
        }
        if (!$blocks && !$requireTask) {
            $this->respond(200, ['changed' => false, 'proposed' => false, 'ideas' => $ideas]);
        }
        if (!$blocks) {
            $blocks = array_map(static fn(string $id): array => ['type' => 'keep', 'id' => $id], array_keys($elements));
        }
        // A building block only adds: whatever else the AI rewrote gives way to the original, which repair puts back.
        if (in_array($perspective ?? '', self::FORMATTED_BLOCKS, true)) {
            $proposedQuestions = count(array_filter($blocks, static fn(array $block): bool => $block['type'] === 'question'));
            $blocks = ilLearningPageAssistantOptimizer::onlyAdditions($blocks, $elements, $perspective);
            // A self-test that only repeated the page's own tasks is no help; the tasks themselves can become questions.
            if ($proposedQuestions > 0 && !array_filter($blocks, static fn(array $block): bool => in_array($block['type'], ['question', 'accordion'], true))) {
                $this->respond(200, ['changed' => false, 'proposed' => true, 'ideas' => ilLearningPageAssistantPlugin::text('block_only_repeats')]);
            }
        }
        // The base perspectives and the automatic mode add no tips, self-tests or questions; that is what building blocks are for.
        if ($chain || in_array($perspective, ['own', 'colleague', 'learner'], true)) {
            [$blocks] = ilLearningPageAssistantOptimizer::onlyPageContent($blocks, $elements, $fillMissing, $requireTask);
        }
        // What may never change is enforced before missing parts are put back.
        [$blocks, $guardNotes] = ilLearningPageAssistantOptimizer::guard($blocks, $elements);

        // A building block keeps every original element it did not replace; otherwise the usual check of what is covered.
        $issues = in_array($perspective ?? '', self::FORMATTED_BLOCKS, true)
            ? ilLearningPageAssistantOptimizer::untouched($blocks, $elements)
            : $issuesOf($blocks);
        [$blocks, $notes] = ilLearningPageAssistantOptimizer::repair($blocks, $elements, $issues, in_array($perspective ?? '', self::FORMATTED_BLOCKS, true));
        // Nothing stands twice: the name of the page stands above it in ILIAS, and a paragraph written twice goes.
        $blocks = ilLearningPageAssistantOptimizer::withoutRepeats($blocks, $elements, $snapshot['draft']['title']);
        // Putting back what a building block's run rewrote is expected, not worth a note.
        $notes = in_array($perspective ?? '', self::FORMATTED_BLOCKS, true) ? $guardNotes : array_merge($guardNotes, $notes);
        $summary = ilLearningPageAssistantOptimizer::summary($blocks, $elements);
        if (!$summary) {
            $this->respond(200, ['changed' => false, 'proposed' => true, 'ideas' => $ideas]);
        }
        try {
            $xml = ilLearningPageAssistantOptimizer::build($base, $elements, $blocks);
            // The solution part at the bottom of the page was not shown to the AI: it comes back unchanged.
            $xml = self::restoreSolutionPart($xml, $solutionPart);
            $html = ilLearningPageAssistantSavedPage::renderDraft($target, $pageId, $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant optimize_page: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $target, 'pageId' => $pageId,
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => self::draftSteps($body, self::optimizeStep($body))]);
        $this->respond(200, [
            'changed' => true, 'token' => $token, 'html' => $html, 'summary' => $summary, 'ideas' => $ideas,
            'openPoints' => array_slice($notes, 0, 6), 'losses' => self::draftLosses($snapshot['document'], $xml)['lines'],
            'pattern' => self::patternState($pageId),
        ]);
    }



    /** The states of the template button: not applied, applied (next "Fehlende Infos ergänzen"), filled (next "Feintuning"). */
    private const TEMPLATE_NONE = 'none';
    private const TEMPLATE_APPLIED = 'applied';
    private const TEMPLATE_FILLED = 'filled';

    /**
     * How far the pattern page is on a saved page, read from the remembered steps (oldest first): a step with the named
     * prompt "Musterseite anwenden" makes it "applied", a later step with "Fehlende Infos ergänzen" makes it "filled".
     * Choosing another pattern page forgets both steps (ilLearningPageAssistantPageLevel::forgetTemplateSteps()), so the
     * button starts again with "Musterseite anwenden".
     */
    private static function templateState(int $pageId): string
    {
        // A page that is its import version again (reset, or the changes undone) has no template applied, whatever
        // steps are still recorded.
        if ($pageId <= 0 || (ilLearningPageAssistantPageLevel::importState($pageId)['changed'] ?? true) === false) {
            return self::TEMPLATE_NONE;
        }
        $state = self::TEMPLATE_NONE;
        foreach (ilLearningPageAssistantPageLevel::steps($pageId) as $step) {
            $document = $step['document'] ?? null;
            if (!is_int($document)) {
                continue;
            }
            if (ilLearningPageAssistantDocuments::isWorksheetPatternEntry($document)) {
                $state = self::TEMPLATE_APPLIED;
            } elseif ($state !== self::TEMPLATE_NONE && ilLearningPageAssistantDocuments::isWorksheetFillEntry($document)) {
                $state = self::TEMPLATE_FILLED;
            }
        }
        return $state;
    }

    /**
     * After the teacher chose another pattern page (directly or through another page plan): if the pattern page that
     * applies to the page changed, the steps of the old one are forgotten, so the template button offers
     * "Musterseite anwenden" for the new one again.
     */
    private static function forgetTemplateIfPatternChanged(int $pageId, string $before): void
    {
        if (ilLearningPageAssistantPattern::forPage($pageId)['key'] !== $before) {
            ilLearningPageAssistantPageLevel::forgetTemplateSteps($pageId, static fn(int $document): bool
                => ilLearningPageAssistantDocuments::isWorksheetPatternEntry($document)
                || ilLearningPageAssistantDocuments::isWorksheetFillEntry($document));
        }
    }

    /**
     * The pattern page that applies to a page, for the chat: its key and title, where the choice comes from (see
     * ilLearningPageAssistantPattern::forPage()) and the page plan of the import. Null when pattern pages are off.
     *
     * @return array{key: string, title: string, source: string, plan: string, package: string}|null
     */
    private static function patternState(int $pageId): ?array
    {
        if (!ilLearningPageAssistantPattern::enabled()) {
            return null;
        }
        $choice = ilLearningPageAssistantPattern::forPage($pageId);
        $plan = $choice['plan'] !== '' ? ilLearningPageAssistantPagePlans::get($choice['plan']) : null;
        $why = ilLearningPageAssistantPageLevel::pagePlanReason($pageId);
        return [
            'key' => $choice['key'],
            'title' => $choice['key'] === ilLearningPageAssistantPattern::AUTO ? '' : (string) (ilLearningPageAssistantPattern::get($choice['key'])['title'] ?? ''),
            'source' => $choice['source'],
            'plan' => $plan !== null ? $plan['title'] : '',
            // The page plan of the page: its key, why the AI chose it and who chose it (ai, setting, teacher).
            'planKey' => $plan !== null ? $plan['key'] : '',
            'planReason' => $why['reason'],
            'planSource' => $why['source'],
            // The package of the button "Optimieren" for this pattern page (worksheet or guide).
            'package' => ilLearningPageAssistantPattern::package($choice['key']),
        ];
    }

    /** What the draft loses compared with the saved page; checked without the AI before the teacher saves. */
    private static function draftLosses(DOMDocument $saved, string $xml): array
    {
        // The check can be switched off in the administration (setting "loss_check", on by default): then no
        // warning about missing content appears and the draft is saved as it is.
        if (ilLearningPageAssistantPlugin::settings()->get('loss_check', '1') !== '1') {
            return ['lines' => [], 'ids' => []];
        }
        $draft = new DOMDocument();
        if (!$draft->loadXML($xml, LIBXML_NONET)) {
            return ['lines' => [], 'ids' => []];
        }
        try {
            return ilLearningPageAssistantOptimizer::lossReport($saved, $draft);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant lossReport: ' . $error::class . ' ' . $error->getMessage());
            return ['lines' => [], 'ids' => []];
        }
    }

    /**
     * Where the teacher does by hand what the assistant does not: the presentation of the page, the chapter list
     * (new chapters) and the pages of the page's chapter (new pages). Links that cannot be built are left out.
     */
    private static function moduleLinks(string $root, int $refId, int $pageId): array
    {
        global $DIC;
        $links = [
            'presentation' => $root . '/ilias.php?' . http_build_query(['baseClass' => 'ilLMPresentationGUI', 'ref_id' => $refId, 'obj_id' => $pageId]),
            'chapters' => $root . '/ilias.php?' . http_build_query(['baseClass' => 'ilLMEditorGUI', 'ref_id' => $refId]),
        ];
        try {
            $chapter = (int) ilLMTree::getInstance(ilObject::_lookupObjId($refId))->getParentId($pageId);
            if ($chapter > 0 && ilLMObject::_lookupType($chapter) === 'st') {
                $ctrl = $DIC->ctrl();
                $target = \ILIAS\LearningModule\Editing\EditSubObjectsGUI::class;
                $ctrl->setParameterByClass($target, 'ref_id', $refId);
                $ctrl->setParameterByClass($target, 'obj_id', $chapter);
                $ctrl->setParameterByClass($target, 'sub_type', 'pg');
                $url = $ctrl->getLinkTargetByClass([ilLMEditorGUI::class, ilObjLearningModuleGUI::class, ilStructureObjectGUI::class, $target], 'editPages');
                $ctrl->clearParametersByClass($target);
                $links['pages'] = preg_match('~^https?://~', $url) ? $url : $root . '/' . ltrim($url, '/');
            }
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant module links: ' . $error->getMessage());
        }
        return $links;
    }

    /**
     * Hides or shows all solution accordions of the page for learners (ILIAS's own "deactivate" of a page element),
     * without AI. The result is a draft that the teacher saves.
     */
    private function toggleSolutions(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $document = $snapshot['document'];
        if (is_string($body['token'] ?? null) && $body['token'] !== '') {
            $document = new DOMDocument();
            $document->loadXML($this->storedDraft($body, $snapshot)['xml'], LIBXML_NONET);
        } else {
            $document = clone $document;
        }
        $enable = ($body['mode'] ?? '') === 'on';
        $changed = 0;
        // What counts as a solution: accordions whose sections are solutions or answers (below), and the solution part
        // at the end of the page (from its heading "Lösungen" on, see pageSolutions), wherever it stands as plain text.
        $targets = [];
        $root = $document->documentElement;
        $notices = [];
        $partStart = null;
        foreach (iterator_to_array($root->childNodes) as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if (self::isHiddenSolutionsNotice($node)) {
                $notices[] = $node;
                continue;
            }
            $paragraph = $node->tagName === 'PageContent' ? $node->firstElementChild : null;
            if ($partStart === null && $paragraph instanceof DOMElement && $paragraph->tagName === 'Paragraph'
                && $paragraph->getAttribute('Characteristic') === 'Headline1' && self::isSolutionHeading($paragraph->textContent)) {
                $partStart = $node;
            }
            if ($partStart !== null && $node->tagName === 'PageContent') {
                $targets[spl_object_id($node)] = $node;
            }
        }
        foreach ((new DOMXPath($document))->query('//PageContent[Tabs]') ?: [] as $content) {
            // An accordion counts as a solution if its sections bear the plugin's own solution caption.
            $tabs = $content->getElementsByTagName('Tabs')->item(0);
            if ($tabs instanceof DOMElement && ilLearningPageAssistantOptimizer::solutionAccordion($tabs)) {
                $targets[spl_object_id($content)] = $content;
            }
        }
        foreach ($targets as $content) {
            $active = $content->getAttribute('Enabled') !== 'False';
            if ($active !== $enable) {
                $content->setAttribute('Enabled', $enable ? 'True' : 'False');
                $changed++;
            }
        }
        // Learners see a short notice that the page has solutions which are hidden for now (language variable
        // solutions_hidden_notice); it stands where the solutions begin and goes again when they are shown.
        if ($enable) {
            foreach ($notices as $notice) {
                $root->removeChild($notice);
                $changed++;
            }
        } elseif ($targets && !$notices) {
            $notice = $document->createElement('PageContent');
            $section = $notice->appendChild($document->createElement('Section'));
            $section->setAttribute('Characteristic', 'Information');
            $section->appendChild(self::solutionParagraph($document, ilLearningPageAssistantPlugin::text('solutions_hidden_notice'), 'Standard'));
            $partStart !== null ? $root->insertBefore($notice, $partStart) : $root->appendChild($notice);
            $changed = max(1, $changed);
        }
        if ($changed === 0) {
            $this->respond(200, ['changed' => false, 'proposed' => true, 'note' => ilLearningPageAssistantPlugin::text($enable ? 'solutions_none_off' : 'solutions_none_on')]);
        }
        $xml = $document->saveXML($document->documentElement) ?: '';
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], (int) $body['pageId'], $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant solutions_toggle: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $body['pageId'],
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => self::draftSteps($body, ['kind' => 'toggle', 'mode' => $enable ? 'on' : 'off'])]);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html, 'losses' => [],
            'summary' => [ilLearningPageAssistantPlugin::text($enable ? 'solutions_shown' : 'solutions_hidden', $changed)]]);
    }

    /**
     * The plan for "Automatisch optimieren" and "Individuell optimieren": the AI looks at the page as it is now (the
     * open draft or the saved page, the solution part left out) and picks from the entries of the tab "Checks" and the
     * two model solution steps what makes sense now, each with a reason of one sentence (prompt optimize_plan_prompt).
     * The answer is checked against the entries that exist; it is asked anew on every click.
     */
    private function optimizePlan(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, false);
        $document = $snapshot['document'];
        if (is_string($body['token'] ?? null) && $body['token'] !== '') {
            $stored = ilSession::get(self::OPTIMIZE_DRAFT);
            if (is_array($stored) && hash_equals((string) $stored['token'], $body['token'])) {
                $document = new DOMDocument();
                $document->loadXML($stored['xml'], LIBXML_NONET);
            }
        }
        $document = clone $document;
        $solutions = self::takeSolutionPart($document) !== [];
        $elements = ilLearningPageAssistantOptimizer::elements($document);
        $page = [];
        foreach (ilLearningPageAssistantOptimizer::describe($elements) as $entry) {
            unset($entry['verdacht']);
            $page[] = $entry;
        }
        if (!$page) {
            $this->respond(200, ['chosen' => []]);
        }
        // The entries to choose from: key, area and name, and what each one does (its prompt).
        $options = [];
        foreach (ilLearningPageAssistantChecks::offered() as $check) {
            $options[] = ['key' => $check['key'], 'bereich' => $check['kind'] === 'check' ? 'pruefung' : 'perspektive_' . $check['kind'],
                'name' => $check['title'],
                'auftrag' => mb_strimwidth((string) (ilLearningPageAssistantChecks::get($check['key'])['prompt'] ?? ''), 0, 600, '…')];
        }
        foreach (ilLearningPageAssistantChecks::SOLUTION_ENTRIES as $key) {
            $options[] = ['key' => $key, 'bereich' => 'musterloesung', 'name' => ilLearningPageAssistantPlugin::text('ws_model_' . $key)];
        }
        $result = json_decode($this->requestModel([
            '_phase' => 'optimize_plan', 'store' => false, 'max_output_tokens' => 2000,
            'reasoning' => ['effort' => 'low'],
            'text' => ['format' => ['type' => 'json_object']],
            'instructions' => ilLearningPageAssistantChains::build('optimize_plan'),
            'input' => json_encode(['seitenname' => $snapshot['draft']['title'], 'zielniveau' => (string) ($body['targetLevel'] ?? ''),
                'hat_loesungsteil' => $solutions, 'seite' => array_slice($page, 0, 150), 'eintraege' => $options],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ], 90, false), true);
        $known = array_column($options, 'key');
        $chosen = [];
        foreach (is_array($result['chosen'] ?? null) ? $result['chosen'] : [] as $item) {
            $key = is_array($item) && is_string($item['key'] ?? null) ? $item['key'] : '';
            if (in_array($key, $known, true) && !isset($chosen[$key])) {
                $reason = ilLearningPageAssistantOptimizer::readablePlaces(trim((string) ($item['reason'] ?? '')), $elements);
                $chosen[$key] = ['key' => $key, 'reason' => mb_strimwidth($reason, 0, 240, '…')];
            }
        }
        // The model solutions stay in their order and last, as in every run.
        uksort($chosen, static fn(string $a, string $b): int
            => [str_starts_with($a, 'solution_'), array_search($a, $known, true)] <=> [str_starts_with($b, 'solution_'), array_search($b, $known, true)]);
        $this->respond(200, ['chosen' => array_values($chosen)]);
    }

    /**
     * Model solutions, always at the bottom of the page (list "Check", entries "Musterlösungen erkennen" and
     * "Musterlösung erzeugen"). The page ends with a part of its own under a heading of level 1 "Lösungen"
     * (page_plan_solution_heading), as the import makes it; each group of it is led by a heading of level 3 that names
     * its task (page_plan_solution_for).
     *
     * - mode "detect": the AI names the elements of the page that are solutions or filled-in answers (prompt
     *   page_solution_detect_prompt) and the task each belongs to; the plugin moves these elements unchanged to the
     *   solution part. The AI writes nothing.
     * - mode "create": the AI writes a model solution for every task that has none yet (prompt
     *   page_solution_create_prompt); the plugin adds it to the solution part as plain paragraphs.
     *
     * The result is a draft that the teacher sees and saves, like every other change in the chat.
     */
    private function pageSolutions(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $document = $snapshot['document'];
        if (is_string($body['token'] ?? null) && $body['token'] !== '') {
            $document = new DOMDocument();
            $document->loadXML($this->storedDraft($body, $snapshot)['xml'], LIBXML_NONET);
        } else {
            $document = clone $document;
        }
        $create = ($body['mode'] ?? '') === 'create';
        $elements = ilLearningPageAssistantOptimizer::elements($document);
        // A paragraph with markup that the optimizer does not take apart (e.g. text marked in colour, which is how
        // answers filled into a sheet often look) is still text here: it is only moved, never rewritten. Its marking
        // goes to the AI as a hint.
        $marked = [];
        foreach ($elements as $id => $element) {
            $paragraph = $element['node']->firstElementChild;
            if ($element['kind'] !== 'other' || !$paragraph instanceof DOMElement || $paragraph->tagName !== 'Paragraph'
                || trim($paragraph->textContent) === '') {
                continue;
            }
            $elements[$id]['kind'] = 'text';
            $elements[$id]['text'] = trim((string) preg_replace('/\s+/u', ' ', $paragraph->textContent));
            $elements[$id]['heading'] = preg_match('/^Headline([1-3])$/', $paragraph->getAttribute('Characteristic'), $match) ? (int) $match[1] : 0;
            $classes = [];
            foreach ($paragraph->getElementsByTagName('Marked') as $mark) {
                $classes[$mark->getAttribute('Class')] = true;
            }
            if ($classes) {
                $marked[$id] = implode(', ', array_keys($classes));
            }
        }
        // The solution part that the page already has: everything after its heading.
        $heading = null;
        $inPart = [];
        foreach ($elements as $id => $element) {
            if ($heading === null && $element['kind'] === 'text' && $element['heading'] === 1 && self::isSolutionHeading($element['text'])) {
                $heading = $element['node'];
                continue;
            }
            if ($heading !== null) {
                $inPart[$id] = true;
            }
        }
        $shown = array_filter($elements, static fn(array $element): bool
            => in_array($element['kind'], ['text', 'table', 'accordion', 'question'], true) && trim($element['text']) !== '');
        if (!$shown || count($shown) > 300) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('saved_page_no_editable_text')]);
        }
        $page = [];
        foreach (ilLearningPageAssistantOptimizer::describe($shown) as $entry) {
            unset($entry['verdacht']);
            // A table is shown whole, so that the AI can name every filled cell (see emptyTableCells).
            if (isset($entry['inhalt']) && $shown[$entry['id']]['kind'] === 'table') {
                $entry['inhalt'] = mb_strimwidth($shown[$entry['id']]['text'], 0, 8000, '…');
            }
            if (isset($marked[$entry['id']])) {
                $entry['markiert'] = $marked[$entry['id']];
            }
            // The AI sees which elements already stand in the solution part at the bottom.
            if (isset($inPart[$entry['id']])) {
                $entry['im_loesungsteil'] = true;
            }
            $page[] = $entry;
        }
        $payload = [
            '_phase' => $create ? 'page_solution_create' : 'page_solution_detect', 'store' => false,
            'max_output_tokens' => $create ? 12000 : 4000,
            'reasoning' => ['effort' => 'medium'],
            'text' => ['format' => ['type' => 'json_object']],
            'instructions' => ilLearningPageAssistantChains::build($create ? 'solution_create' : 'solution_detect'),
            'input' => json_encode(['seitenname' => $snapshot['draft']['title'], 'seite' => $page], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
        $result = json_decode($this->requestModel($payload, 170, false), true);

        $root = $document->documentElement;
        // The heading of the solution part is made the first time something goes there.
        $part = static function () use (&$heading, $document, $root): void {
            if ($heading === null) {
                $heading = self::solutionParagraph($document, ilLearningPageAssistantPlugin::pageText('page_plan_solution_heading'), 'Headline1');
                $root->appendChild($heading);
            }
        };
        // The name of a task for the heading of its group. A task is named by its heading ("Aufgabe 1: …"): the heading
        // itself, or the nearest heading (level 2 or 3) above the element the AI named, which is often a sub-task
        // ("1. Berechnen Sie …") or a bare label ("Aufgaben:"). Only a task without any heading above it is named by its
        // own first line. Shortened, so that the solution part reads "Zu: Aufgabe 1: …".
        $taskName = static function (?string $taskId) use ($elements, $inPart): string {
            if ($taskId === null || !isset($elements[$taskId])) {
                return '';
            }
            $firstLine = static fn(array $element): string => trim((string) strtok((string) ($element['text'] ?? ''), "\n"));
            $text = $firstLine($elements[$taskId]);
            if (($elements[$taskId]['heading'] ?? 0) === 0) {
                $above = '';
                foreach ($elements as $id => $element) {
                    if ((string) $id === (string) $taskId) {
                        break;
                    }
                    if (!isset($inPart[$id]) && $element['kind'] === 'text' && in_array($element['heading'] ?? 0, [2, 3], true)) {
                        $above = $firstLine($element);
                    }
                }
                $text = $above !== '' ? $above : $text;
            }
            return $text === '' ? '' : mb_strimwidth((string) preg_replace('/\s+/u', ' ', $text), 0, 90, '…');
        };
        // Several sub-tasks of one task share one group heading: a heading equal to the one written last is left out,
        // also when the solution part already ends with it from an earlier run.
        $lastGroup = '';
        for ($node = $root->lastChild; $node !== null && $heading !== null && $node !== $heading; $node = $node->previousSibling) {
            $paragraph = $node instanceof DOMElement ? $node->firstElementChild : null;
            if ($paragraph instanceof DOMElement && $paragraph->tagName === 'Paragraph' && $paragraph->getAttribute('Characteristic') === 'Headline3') {
                $lastGroup = trim((string) preg_replace('/\s+/u', ' ', $paragraph->textContent));
                break;
            }
        }
        $groupHeading = static function (string $name) use ($document, $root, &$lastGroup): void {
            if ($name === '') {
                return;
            }
            $group = self::solutionParagraph($document, ilLearningPageAssistantPlugin::pageText('page_plan_solution_for', $name), 'Headline3');
            $text = trim((string) preg_replace('/\s+/u', ' ', $group->textContent));
            if ($text !== $lastGroup) {
                $root->appendChild($group);
                $lastGroup = $text;
            }
        };
        $summary = [];
        $entries = is_array($result['solutions'] ?? null) ? array_slice($result['solutions'], 0, 60) : [];
        if ($create) {
            foreach ($entries as $entry) {
                $taskId = is_array($entry) && is_string($entry['task'] ?? null) ? $entry['task'] : '';
                $text = is_array($entry) && is_string($entry['text'] ?? null) ? trim($entry['text']) : '';
                // Only for a task of the page above the solution part, and only text of a sensible length.
                if (!isset($shown[$taskId]) || isset($inPart[$taskId]) || $text === '' || mb_strlen($text) > 4000) {
                    continue;
                }
                $part();
                $name = $taskName($taskId);
                $groupHeading($name);
                foreach (preg_split('/\R/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
                    $root->appendChild(self::solutionParagraph($document, trim($line), 'Standard'));
                }
                $summary[] = ilLearningPageAssistantPlugin::text('ws_model_solution_created', $name !== '' ? $name : $taskId);
            }
        } else {
            $moved = [];
            $cells = [];
            $parts = [];
            foreach ($entries as $entry) {
                $id = is_array($entry) && is_string($entry['id'] ?? null) ? $entry['id'] : '';
                $taskId = is_array($entry) && is_string($entry['task'] ?? null) ? $entry['task'] : null;
                // A solution is moved as a whole element; headings, questions and what already stands below stay.
                if (!isset($shown[$id]) || isset($inPart[$id]) || isset($moved[$id]) || $shown[$id]['heading'] > 0
                    || $shown[$id]['kind'] === 'question') {
                    continue;
                }
                $moved[$id] = $taskId !== null && isset($shown[$taskId]) && $taskId !== $id ? $taskId : null;
                // A table that mixes the given text and filled-in answers: the AI names the filled cells by their text
                // (exactly as it stands in the table), which cannot be miscounted like row and column numbers.
                if ($shown[$id]['kind'] === 'table' && is_array($entry['cells'] ?? null)) {
                    $cells[$id] = array_values(array_filter(array_slice($entry['cells'], 0, 400),
                        static fn(mixed $cell): bool => is_string($cell) && trim($cell) !== ''));
                }
                // A task box that holds the task and below it the answer in lines of their own: the AI names the
                // answer lines by their text; only these lines go down, the task stays in its box.
                if ($shown[$id]['kind'] === 'text' && is_array($entry['parts'] ?? null)) {
                    $parts[$id] = array_values(array_filter(array_slice($entry['parts'], 0, 100),
                        static fn(mixed $part): bool => is_string($part) && trim($part) !== ''));
                    // Parts that make up the whole element: the element goes down as a whole.
                    if (self::solutionKey(implode('', $parts[$id])) === self::solutionKey($shown[$id]['text'])) {
                        unset($parts[$id]);
                    }
                }
            }
            // The groups follow the order of the page; answers of one task stay together.
            $order = array_flip(array_keys($elements));
            // Sorted by their task first, so that every task has one group, even if its answers stand apart.
            $position = static fn(string $id): array => [$order[$moved[$id] ?? $id] ?? $order[$id], $order[$id]];
            uksort($moved, static fn(string $a, string $b): int => $position($a) <=> $position($b));
            $last = false;
            foreach ($moved as $id => $taskId) {
                // A task that is itself moved (rare) does not lead a group.
                $taskId = $taskId !== null && !isset($moved[$taskId]) ? $taskId : null;
                $lines = [];
                if (isset($parts[$id])) {
                    $lines = self::takeBoxLines($elements[$id]['node'], $parts[$id]);
                    if (!$lines) {
                        // No line matched: the element stays where it is, nothing is moved by guess.
                        continue;
                    }
                    // The task stays in the same box as its answer was: the box names the group.
                    $taskId ??= $id;
                }
                $part();
                if ($taskId !== $last) {
                    $groupHeading($taskName($taskId));
                    $last = $taskId;
                }
                if ($lines) {
                    foreach ($lines as $line) {
                        $root->appendChild($line);
                    }
                    $summary[] = ilLearningPageAssistantPlugin::text('ws_model_solution_moved',
                        mb_strimwidth((string) preg_replace('/\s+/u', ' ', implode(' ', array_map(
                            static fn(DOMElement $line): string => $line->textContent, $lines))), 0, 70, '…'));
                    continue;
                }
                if (isset($cells[$id])) {
                    // The table stays on the page as a form with the filled cells empty; its filled copy is the solution.
                    $root->appendChild($elements[$id]['node']->cloneNode(true));
                    self::emptyTableCells($elements[$id]['node'], $cells[$id]);
                } else {
                    $root->appendChild($elements[$id]['node']);
                }
                $summary[] = ilLearningPageAssistantPlugin::text('ws_model_solution_moved',
                    mb_strimwidth((string) preg_replace('/\s+/u', ' ', $elements[$id]['text']), 0, 70, '…'));
            }
        }
        $notes = [];
        foreach (is_array($result['notes'] ?? null) ? array_slice($result['notes'], 0, 20) : [] as $note) {
            $text = is_array($note) && is_string($note['text'] ?? null) ? trim($note['text']) : (is_string($note) ? trim($note) : '');
            if ($text !== '') {
                $notes[] = mb_substr($text, 0, 300);
            }
        }
        if (!$summary) {
            $this->respond(200, ['changed' => false, 'proposed' => true, 'notes' => $notes,
                'note' => ilLearningPageAssistantPlugin::text($create ? 'ws_model_solution_none_created' : 'ws_model_solution_none_found')]);
        }
        $xml = $document->saveXML($document->documentElement) ?: '';
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], (int) $body['pageId'], $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant page_solutions: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $body['pageId'],
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => self::draftSteps($body, ['kind' => 'solutions', 'mode' => $create ? 'create' : 'detect'])]);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html, 'losses' => [],
            'summary' => $summary, 'openPoints' => $notes]);
    }

    /** Empties the cells of the first table in a page element whose text is one of $texts: their text goes, the cells stay. */
    private static function emptyTableCells(DOMElement $content, array $texts): void
    {
        $table = $content->getElementsByTagName('Table')->item(0);
        if (!$table instanceof DOMElement) {
            return;
        }
        $wanted = array_flip(array_map([self::class, 'solutionKey'], $texts));
        foreach (iterator_to_array($table->getElementsByTagName('TableData')) as $cell) {
            if (!isset($wanted[self::solutionKey($cell->textContent)])) {
                continue;
            }
            foreach (iterator_to_array($cell->getElementsByTagName('Paragraph')) as $paragraph) {
                while ($paragraph->firstChild !== null) {
                    $paragraph->removeChild($paragraph->firstChild);
                }
            }
        }
    }

    /** Text compared only by its letters and digits, so that spaces, bullets and punctuation of the AI's copy do not matter. */
    private static function solutionKey(string $text): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text));
    }

    /**
     * Takes the lines of a task box (Section) whose text is one of $texts out of the box and returns them, as page
     * elements of their own in the order of the box. A box left without lines is removed.
     */
    private static function takeBoxLines(DOMElement $content, array $texts): array
    {
        $section = $content->firstElementChild;
        if (!$section instanceof DOMElement || $section->tagName !== 'Section') {
            return [];
        }
        $wanted = array_flip(array_map([self::class, 'solutionKey'], $texts));
        $taken = [];
        foreach (iterator_to_array($section->childNodes) as $line) {
            if ($line instanceof DOMElement && $line->tagName === 'PageContent' && self::solutionKey($line->textContent) !== ''
                && isset($wanted[self::solutionKey($line->textContent)])) {
                $taken[] = $section->removeChild($line);
            }
        }
        if ($taken && !array_filter(iterator_to_array($section->childNodes), static fn(DOMNode $node): bool => $node instanceof DOMElement)) {
            $content->parentNode?->removeChild($content);
        }
        return $taken;
    }

    /** Whether a page element is the notice for learners that the solutions are hidden (see toggleSolutions). */
    private static function isHiddenSolutionsNotice(DOMElement $node): bool
    {
        return $node->tagName === 'PageContent' && $node->getAttribute('Enabled') !== 'False'
            && self::solutionKey($node->textContent) === self::solutionKey(ilLearningPageAssistantPlugin::text('solutions_hidden_notice'));
    }

    /**
     * Takes the solution part off a page: the first heading of level 1 or 2 "Lösungen" (see isSolutionHeading()) and
     * every element after it. Level 2 counts as well, so that a page that already got a second "Lösungen" heading by an
     * earlier optimization keeps both of them out of the AI's reach. Returns these elements as XML, in their order, to
     * put back with restoreSolutionPart().
     *
     * @return list<string>
     */
    private static function takeSolutionPart(DOMDocument $document): array
    {
        $root = $document->documentElement;
        $start = null;
        foreach ($root->childNodes as $node) {
            $paragraph = $node instanceof DOMElement && $node->tagName === 'PageContent' ? $node->firstElementChild : null;
            if ($paragraph instanceof DOMElement && $paragraph->tagName === 'Paragraph'
                && in_array($paragraph->getAttribute('Characteristic'), ['Headline1', 'Headline2'], true)
                && self::isSolutionHeading($paragraph->textContent)) {
                $start = $node;
                break;
            }
        }
        $part = [];
        while ($start !== null) {
            $next = $start->nextSibling;
            if ($start instanceof DOMElement) {
                $part[] = (string) $document->saveXML($start);
            }
            $root->removeChild($start);
            $start = $next;
        }
        return $part;
    }

    /** Puts the solution part taken off with takeSolutionPart() back at the end of the page XML, unchanged. */
    private static function restoreSolutionPart(string $xml, array $part): string
    {
        if ($part === []) {
            return $xml;
        }
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET)) {
            return $xml;
        }
        foreach ($part as $node) {
            $fragment = new DOMDocument();
            if ($fragment->loadXML($node, LIBXML_NONET)) {
                $document->documentElement->appendChild($document->importNode($fragment->documentElement, true));
            }
        }
        return (string) $document->saveXML($document->documentElement);
    }

    /** Whether a heading opens the solution part: the heading the plugin gives it (page_plan_solution_heading). */
    private static function isSolutionHeading(string $text): bool
    {
        // The heading the plugin gives the solution part, in any language of the prompt sets.
        return in_array(mb_strtolower(trim((string) preg_replace('/[\s:]+$/u', '', $text))),
            ilLearningPageAssistantPlugin::ownTexts('page_plan_solution_heading'), true);
    }

    /** A paragraph of the solution part (heading or text) as a page element of its own. */
    private static function solutionParagraph(DOMDocument $document, string $line, string $style): DOMElement
    {
        $content = $document->createElement('PageContent');
        $paragraph = $content->appendChild($document->createElement('Paragraph'));
        $paragraph->setAttribute('Characteristic', $style);
        $paragraph->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
        ilLearningPageAssistantLearningModule::appendLabeledText($paragraph, $line);
        return $content;
    }

    /**
     * The button "Check": the AI looks through the page for the small errors of the checks the teacher ticked
     * (ilLearningPageAssistantChecks) and may only name exact text and its replacement. The plugin applies a
     * replacement only where the text stands once in one piece of text of that element, outside links and code, and
     * where it is short and leaves gaps (______) alone; everything else is shown as a note. The result is a draft
     * that the teacher sees and saves, like every other change in the chat; nothing is restructured.
     */
    private function checkPage(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        // A check continues a draft that is open (e.g. after an optimization), otherwise the saved page.
        $document = $snapshot['document'];
        if (is_string($body['token'] ?? null) && $body['token'] !== '') {
            $document = new DOMDocument();
            $document->loadXML($this->storedDraft($body, $snapshot)['xml'], LIBXML_NONET);
        } else {
            $document = clone $document;
        }
        $keys = array_values(array_filter(is_array($body['checks'] ?? null) ? $body['checks'] : [], 'is_string'));
        $checks = ilLearningPageAssistantChecks::chosenChecks($keys);
        $instructions = $checks === '' ? '' : ilLearningPageAssistantChains::build('page_check', ['checks' => $checks]);
        if ($checks === '') {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_check_none_chosen')]);
        }
        // Only elements with text of the page itself: questions, pictures and the like are not text of the page.
        $elements = array_filter(ilLearningPageAssistantOptimizer::elements($document),
            static fn(array $element): bool => in_array($element['kind'], ['text', 'table', 'accordion'], true) && trim($element['text']) !== '');
        if (!$elements || count($elements) > 300) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('saved_page_no_editable_text')]);
        }
        $page = array_map(static function (array $entry): array {
            unset($entry['verdacht']);
            return $entry;
        }, ilLearningPageAssistantOptimizer::describe($elements));
        $payload = [
            '_phase' => 'page_check', 'store' => false, 'max_output_tokens' => 6000,
            'reasoning' => ['effort' => 'low'],
            'text' => ['format' => ['type' => 'json_object']],
            'instructions' => $instructions,
            'input' => json_encode(['seitenname' => $snapshot['draft']['title'], 'seite' => array_values($page)],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
        $result = json_decode($this->requestModel($payload, 170, false), true);

        $summary = [];
        $notes = [];
        $applied = 0;
        $known = array_flip($keys);
        foreach (is_array($result['fixes'] ?? null) ? array_slice($result['fixes'], 0, 100) : [] as $fix) {
            if (!is_array($fix)) {
                continue;
            }
            $id = is_string($fix['id'] ?? null) ? $fix['id'] : '';
            $old = is_string($fix['old'] ?? null) ? $fix['old'] : '';
            $new = is_string($fix['new'] ?? null) ? $fix['new'] : '';
            $check = is_string($fix['check'] ?? null) && isset($known[$fix['check']]) ? $fix['check'] : '';
            if ($old === '' || $old === $new || $check === '') {
                continue;
            }
            $line = ilLearningPageAssistantPlugin::text('ws_check_change', $old, $new);
            if (!isset($elements[$id]) || !self::applyCheckFix($elements[$id]['node'], $old, $new)) {
                // Not applied: the teacher still learns about it and can correct it by hand.
                $notes[] = $line;
                continue;
            }
            $summary[] = $line;
            $applied++;
        }
        foreach (is_array($result['notes'] ?? null) ? array_slice($result['notes'], 0, 20) : [] as $note) {
            $text = is_array($note) && is_string($note['text'] ?? null) ? trim($note['text']) : (is_string($note) ? trim($note) : '');
            if ($text !== '') {
                $notes[] = mb_substr($text, 0, 300);
            }
        }
        if ($applied === 0) {
            $this->respond(200, ['changed' => false, 'proposed' => true, 'notes' => array_slice($notes, 0, 30),
                'note' => ilLearningPageAssistantPlugin::text('ws_check_clean')]);
        }
        $xml = $document->saveXML($document->documentElement) ?: '';
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], (int) $body['pageId'], $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant check_page: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $body['pageId'],
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => self::draftSteps($body, ['kind' => 'checks', 'checks' => $keys])]);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html, 'losses' => [],
            'summary' => $summary, 'openPoints' => array_slice($notes, 0, 30)]);
    }

    /**
     * Replaces $old by $new in one element of the page, only if the replacement is small: $old must stand exactly once
     * in the text of the element, inside one piece of text (not across formatting), not inside a link or code, it must
     * not touch gaps (underscores), and the replacement may change only a few characters. Returns whether it was applied.
     */
    private static function applyCheckFix(DOMElement $node, string $old, string $new): bool
    {
        $oldLength = mb_strlen($old);
        // Whole words only: "ein" must not change the middle of "keine" (a border is only needed where old starts or
        // ends with a letter or digit).
        $pattern = '/' . (preg_match('/^[\p{L}\p{N}]/u', $old) === 1 ? '(?<![\p{L}\p{N}])' : '') . preg_quote($old, '/')
            . (preg_match('/[\p{L}\p{N}]$/u', $old) === 1 ? '(?![\p{L}\p{N}])' : '') . '/u';
        // A gap (______) may stand in old as context, e.g. for "_____ (.)", but must come back unchanged in new.
        preg_match_all('/_+/', $old, $oldGaps);
        preg_match_all('/_+/', $new, $newGaps);
        if ($oldLength > 120 || $oldGaps[0] !== $newGaps[0]
            || abs(mb_strlen($new) - $oldLength) > max(6, (int) ceil($oldLength * 0.3))
            || preg_match_all($pattern, $node->textContent) !== 1) {
            return false;
        }
        foreach ((new DOMXPath($node->ownerDocument))->query('.//text()', $node) ?: [] as $text) {
            if (!$text instanceof DOMText || preg_match($pattern, $text->data) !== 1) {
                continue;
            }
            for ($parent = $text->parentNode; $parent instanceof DOMElement && $parent !== $node; $parent = $parent->parentNode) {
                if (in_array($parent->tagName, ['IntLink', 'ExtLink', 'Code', 'Footnote'], true)) {
                    return false;
                }
            }
            $text->data = preg_replace($pattern, addcslashes($new, '\\$'), $text->data, 1) ?? $text->data;
            return true;
        }
        return false;
    }

    /** The draft of this page that the session holds for the given token, or a conflict answer. */
    /**
     * The steps of the draft that a request continues, plus the step of this request (null: none). A request without
     * the token of the stored draft starts a new draft from the saved page, so its steps start again. On saving they go
     * to the database (ilLearningPageAssistantPageLevel::addSteps()), to run again after a change of level.
     */
    private static function draftSteps(array $body, ?array $step): array
    {
        $stored = ilSession::get(self::OPTIMIZE_DRAFT);
        $steps = is_string($body['token'] ?? null) && $body['token'] !== '' && is_array($stored)
            && hash_equals((string) $stored['token'], $body['token']) && is_array($stored['steps'] ?? null) ? $stored['steps'] : [];
        if ($step !== null && (($step['kind'] ?? '') !== 'remove' || !empty($step['blocks']))) {
            $steps[] = $step;
        }
        return array_slice($steps, -40);
    }

    /**
     * An optimization as a step to run again: the button (perspective, building block or the automatic chain) with its
     * chosen prompt, or the teacher's own request. Adapting to a level is no such step, it is what the steps follow.
     */
    private static function optimizeStep(array $body): ?array
    {
        $step = ['kind' => 'optimize'];
        foreach (['perspective', 'document', 'documentScope'] as $key) {
            if (is_string($body[$key] ?? null) || is_int($body[$key] ?? null)) {
                $step[$key] = $body[$key];
            }
        }
        foreach (['aspects', 'chain', 'documents'] as $key) {
            if (is_array($body[$key] ?? null) && $body[$key]) {
                $step[$key] = $body[$key];
            }
        }
        // An own prompt runs without a perspective; its id is the step.
        if (!isset($step['perspective']) && !isset($step['chain']) && !(isset($step['document']) && ($step['documentScope'] ?? '') === 'own')) {
            $request = is_string($body['request'] ?? null) ? trim($body['request']) : '';
            if ($request === '' || mb_strlen($request) > 2000) {
                return null;
            }
            $step['request'] = $request;
        }
        return $step;
    }

    /**
     * Starts a change of level: a draft made of the starting version of the page (see
     * ilLearningPageAssistantPageLevel), with the steps saved since, which the chat runs again on the new level.
     * With "useCurrent" the saved page becomes the new starting version instead (the teacher keeps changes by hand).
     */
    private function levelBase(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $pageId = (int) $body['pageId'];
        $previous = is_string($body['previousLevel'] ?? null) ? trim($body['previousLevel']) : '';
        if (!empty($body['useCurrent'])) {
            ilLearningPageAssistantPageLevel::captureBase($pageId, $previous, true);
            $this->respond(200, ['current' => true]);
        }
        ilLearningPageAssistantPageLevel::captureBase($pageId, $previous);
        $base = ilLearningPageAssistantPageLevel::base($pageId);
        $content = ilLearningPageAssistantPageLevel::baseContent($pageId);
        if ($base === null || $content === null) {
            $this->respond(200, ['missing' => true]);
        }
        $document = new DOMDocument();
        if (!$document->loadXML($content, LIBXML_NONET)) {
            $this->respond(200, ['missing' => true]);
        }
        $xml = (string) $document->saveXML($document->documentElement);
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], $pageId, $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant level_base: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $body['pageId'],
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => []]);
        $date = strtotime($base['change']);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html, 'summary' => [], 'base' => [
            'level' => $base['level'], 'date' => $date ? date('d.m.Y H:i', $date) : $base['change'],
        ], 'steps' => ilLearningPageAssistantPageLevel::steps($pageId),
            'losses' => self::draftLosses($snapshot['document'], $xml)['lines']]);
    }

    /**
     * Back to the page as the import wrote it: a draft of that version (from the ILIAS history, see
     * ilLearningPageAssistantPageLevel::importContent()) that the teacher sees and saves. Saving it also makes it the
     * starting version for changes of level and forgets the steps since (see saveOptimized()).
     */
    private function importReset(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $pageId = (int) $body['pageId'];
        $content = ilLearningPageAssistantPageLevel::importContent($pageId);
        $document = new DOMDocument();
        if ($content === null || !$document->loadXML($content, LIBXML_NONET)) {
            $this->respond(200, ['missing' => true]);
        }
        $xml = (string) $document->saveXML($document->documentElement);
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], $pageId, $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant import_reset: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $body['pageId'],
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => [], 'reset' => true]);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html,
            'summary' => [ilLearningPageAssistantPlugin::text('opt_import_reset')],
            'losses' => []]);
    }

    /** Inline markup of a paragraph that the level adaptation can carry over as markers; any other keeps the paragraph as it is. */
    private const ADAPT_MARKUP = ['Strong' => '**', 'Important' => '**', 'Emph' => '*', 'Accent' => '*'];

    /**
     * Adapts the page (the open draft, or the saved page) to a target level, paragraph by paragraph: the AI rewrites the
     * text of each paragraph (prompt level_adapt_prompt) and the plugin puts it back into the same paragraph, so the
     * structure, the boxes, accordions, tables, pictures, questions and every building block stay exactly as they are.
     * Left out: paragraphs in tables (forms of worksheets), the solution part, paragraphs with links, formulas or
     * marked answers, and the notice of hidden solutions. Bold and italics travel as ** and * markers.
     */
    private function levelAdapt(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $level = is_string($body['targetLevel'] ?? null) ? trim($body['targetLevel']) : '';
        if ($level === '' || mb_strlen($level) > 200) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('revision_request_required')]);
        }
        $document = new DOMDocument();
        $document->loadXML(is_string($body['token'] ?? null) && $body['token'] !== ''
            ? $this->storedDraft($body, $snapshot)['xml'] : $snapshot['document']->saveXML($snapshot['document']->documentElement), LIBXML_NONET);
        // Top-level elements from the solution heading on stay as they are (see toggleSolutions()).
        $skip = [];
        $inSolutions = false;
        foreach ($document->documentElement->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $child = $node->firstElementChild;
            if ($child?->tagName === 'Paragraph' && $child->getAttribute('Characteristic') === 'Headline1') {
                $inSolutions = self::isSolutionHeading(trim($child->textContent));
            }
            if ($inSolutions || self::isHiddenSolutionsNotice($node)) {
                // The node itself is kept in the list, so that its object id stays the same while it is compared below.
                $skip[spl_object_id($node)] = $node;
            }
        }
        $units = [];
        $nodes = [];
        foreach (iterator_to_array($document->getElementsByTagName('Paragraph')) as $paragraph) {
            $top = $paragraph;
            $inTable = false;
            while ($top->parentNode !== null && $top->parentNode !== $document->documentElement) {
                $top = $top->parentNode;
                $inTable = $inTable || ($top instanceof DOMElement && in_array($top->tagName, ['Table', 'TableData'], true));
            }
            if ($inTable || isset($skip[spl_object_id($top)]) || $paragraph->getAttribute('Characteristic') === 'Code') {
                continue;
            }
            $text = self::markedText($paragraph);
            if ($text === null || trim(str_replace(['*', "\n"], '', $text)) === '') {
                continue;
            }
            $id = 'a' . count($nodes);
            $nodes[$id] = $paragraph;
            $box = $top instanceof DOMElement ? $top->firstElementChild : null;
            $units[] = ['id' => $id, 'art' => $paragraph->getAttribute('Characteristic') ?: 'Standard',
                'kasten' => $box?->tagName === 'Section' ? $box->getAttribute('Characteristic') : ($box?->tagName === 'Tabs' ? 'Akkordeon' : ''),
                'text' => $text];
        }
        if (!$units) {
            $this->respond(200, ['changed' => false, 'proposed' => true]);
        }
        $result = json_decode($this->requestModel([
            '_phase' => 'level_adapt', 'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 16000,
            'reasoning' => ['effort' => 'low'],
            'text' => ['format' => ['type' => 'json_object']],
            'instructions' => ilLearningPageAssistantChains::build('level_adapt'),
            'input' => json_encode(['seitenname' => $snapshot['draft']['title'], 'zielniveau' => $level,
                'zielniveau_beschreibung' => ilLearningPageAssistantPlugin::levelPrompt($level), 'absaetze' => $units],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ], 170), true);
        $changed = 0;
        foreach (is_array($result['absaetze'] ?? null) ? $result['absaetze'] : [] as $edit) {
            $id = is_array($edit) && is_string($edit['id'] ?? null) ? $edit['id'] : '';
            $text = is_array($edit) && is_string($edit['text'] ?? null) ? trim($edit['text']) : '';
            if (!isset($nodes[$id]) || $text === '' || $text === trim((string) self::markedText($nodes[$id]))) {
                continue;
            }
            self::setMarkedText($nodes[$id], mb_substr($text, 0, 4000));
            unset($nodes[$id]);
            $changed++;
        }
        if ($changed === 0) {
            $this->respond(200, ['changed' => false, 'proposed' => true]);
        }
        $xml = (string) $document->saveXML($document->documentElement);
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], (int) $body['pageId'], $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant level_adapt: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $body['pageId'],
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => self::draftSteps($body, null)]);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html,
            'summary' => [ilLearningPageAssistantPlugin::text('opt_level_adapted', $changed, count($units), $level)],
            'losses' => self::draftLosses($snapshot['document'], $xml)['lines']]);
    }

    /** The text of a paragraph with bold and italics as markers and line breaks as "\n"; null if it holds other markup. */
    private static function markedText(DOMElement $paragraph): ?string
    {
        $text = '';
        foreach ($paragraph->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->textContent;
            } elseif ($child instanceof DOMElement && $child->tagName === 'br') {
                $text .= "\n";
            } elseif ($child instanceof DOMElement && isset(self::ADAPT_MARKUP[$child->tagName]) && $child->childElementCount === 0) {
                $marker = self::ADAPT_MARKUP[$child->tagName];
                $text .= $marker . $child->textContent . $marker;
            } elseif ($child instanceof DOMElement) {
                return null;
            }
        }
        return $text;
    }

    /** Writes text with ** and * markers and "\n" back into a paragraph as Strong, Emph and br. */
    private static function setMarkedText(DOMElement $paragraph, string $text): void
    {
        while ($paragraph->firstChild !== null) {
            $paragraph->removeChild($paragraph->firstChild);
        }
        $document = $paragraph->ownerDocument;
        foreach (explode("\n", $text) as $number => $line) {
            if ($number > 0) {
                $paragraph->appendChild($document->createElement('br'));
            }
            foreach (preg_split('/(\*\*[^*]+\*\*|\*[^*\s][^*]*\*)/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if (preg_match('/^\*\*([^*]+)\*\*$/u', $part, $match)) {
                    $paragraph->appendChild($document->createElement('Strong'))->appendChild($document->createTextNode($match[1]));
                } elseif (preg_match('/^\*([^*]+)\*$/u', $part, $match)) {
                    $paragraph->appendChild($document->createElement('Emph'))->appendChild($document->createTextNode($match[1]));
                } else {
                    $paragraph->appendChild($document->createTextNode($part));
                }
            }
        }
    }

    private function storedDraft(array $body, array $snapshot): array
    {
        $stored = ilSession::get(self::OPTIMIZE_DRAFT);
        if (!is_string($body['token'] ?? null) || !is_array($stored) || !hash_equals($stored['token'], $body['token'])
            || $stored['target'] !== ($body['target'] ?? null) || $stored['pageId'] !== ($body['pageId'] ?? null) || $stored['version'] !== $snapshot['version']) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('saved_page_changed')]);
        }
        return $stored;
    }


    /** A second reading of the draft by the AI, only for logical errors; the teacher decides whether to correct them. */
    private function logicCheck(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $stored = $this->storedDraft($body, $snapshot);
        $draft = new DOMDocument();
        $draft->loadXML($stored['xml'], LIBXML_NONET);
        // Logical errors sit in tasks, questions, transitions and the order of the page; long texts such as articles
        // only need their beginning, which keeps the check quick. After a building block only its new questions count.
        $additions = ($body['focus'] ?? null) === 'additions';
        $draftElements = array_values(ilLearningPageAssistantOptimizer::elements($draft));
        $page = array_map(static function (array $entry) use ($additions, $draftElements): array {
            static $index = 0;
            $element = $draftElements[$index++] ?? null;
            if ($additions && $element !== null && $element['kind'] === 'question' && $element['node']->firstChild instanceof DOMComment
                && str_starts_with($element['node']->firstChild->data, ilLearningPageAssistantOptimizer::QUESTION_MARK)) {
                $entry['neu'] = true;
            }
            foreach (['text', 'inhalt'] as $key) {
                if (isset($entry[$key]) && mb_strlen($entry[$key]) > 1200) {
                    $entry[$key] = mb_substr($entry[$key], 0, 1200) . ilLearningPageAssistantPlugin::content('review_text_truncated');
                }
            }
            unset($entry['verdacht']);
            return $entry;
        }, ilLearningPageAssistantOptimizer::describe(ilLearningPageAssistantOptimizer::elements($draft)));
        $payload = [
            '_phase' => 'logic_review', 'store' => false, 'max_output_tokens' => 3000,
            'reasoning' => ['effort' => 'low'],
            'text' => ['format' => ['type' => 'json_object']],
            'instructions' => ilLearningPageAssistantChains::build('logic_check', ['additions' => (bool) $additions]),
            'input' => json_encode(['seitenname' => $snapshot['draft']['title'], 'seite' => $page],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
        try {
            $result = json_decode($this->requestModel($payload, 170, false, true), true);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant logic_check: ' . $error->getMessage());
            $this->respond(200, ['problems' => [], 'failed' => true]);
        }
        $problems = [];
        foreach (is_array($result['problems'] ?? null) ? $result['problems'] : [] as $problem) {
            $text = is_string($problem['text'] ?? null) ? trim($problem['text']) : '';
            if ($text === '') {
                continue;
            }
            $fix = is_string($problem['fix'] ?? null) ? trim($problem['fix']) : '';
            $problems[] = ['text' => mb_substr($text, 0, 300), 'fix' => mb_substr($fix, 0, 300)];
            if (count($problems) === 6) {
                break;
            }
        }
        $this->respond(200, ['problems' => $problems]);
    }

    private function restoreLosses(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $stored = ilSession::get(self::OPTIMIZE_DRAFT);
        if (!is_string($body['token'] ?? null) || !is_array($stored) || !hash_equals($stored['token'], $body['token'])
            || $stored['target'] !== $body['target'] || $stored['pageId'] !== $body['pageId'] || $stored['version'] !== $snapshot['version']) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('saved_page_changed')]);
        }
        $losses = self::draftLosses($snapshot['document'], $stored['xml']);
        $draft = new DOMDocument();
        $draft->loadXML($stored['xml'], LIBXML_NONET);
        $xml = ilLearningPageAssistantOptimizer::restoreLosses($snapshot['document'], $draft, $losses['ids']);
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], (int) $body['pageId'], $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant restore_losses: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $body['pageId'],
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => self::draftSteps($body, null)]);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html,
            'summary' => [ilLearningPageAssistantPlugin::text('loss_restored', count($losses['ids']))],
            'losses' => self::draftLosses($snapshot['document'], $xml)['lines']]);
    }

    /**
     * Image questions: lists the images of the saved page, lets the AI look at one and suggest question and areas
     * (in percent of the image), and puts the areas the teacher corrected into a draft. Nothing is saved here.
     */
    /** The graphic of the running graphic dialog (SVG, alternative text, place); kept on the server, not in the browser. */
    private const GRAPHIC_DRAFT = 'xlpa_graphic_draft';

    /**
     * Graphics drawn by the AI in a dialog with the teacher.
     *
     *  - graphic_chat: one turn of the dialog. The AI first talks with the teacher about where the graphic goes and what
     *    it is meant to do (prompt graphic_dialog_prompt); only when both are clear does it draw an SVG (style rules in
     *    graphic_style_prompt, adapted to the target level). A later turn ("change …") gets the last drawing to change it.
     *    The drawing is cleaned (ilLearningPageAssistantSvg) and kept in the session; the chat shows it as a preview.
     *  - graphic_insert: stores the drawing as an ILIAS media object and puts it into the draft at the agreed place.
     *  - graphic_place: puts an existing graphic of the page into the draft again after the same text, when the steps of
     *    a page are run again for a new level (see ilLearningPageAssistantPageLevel::addSteps()).
     * Nothing is saved to the page here; the teacher saves the draft as with every other change.
     */
    private function graphicCommand(string $action, array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $document = new DOMDocument();
        $xml = is_string($body['token'] ?? null) && $body['token'] !== ''
            ? $this->storedDraft($body, $snapshot)['xml']
            : $snapshot['document']->saveXML($snapshot['document']->documentElement);
        if (!$document->loadXML($xml, LIBXML_NONET)) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('draft_read_failed')]);
        }
        $elements = ilLearningPageAssistantOptimizer::elements($document);
        $pageId = (int) $body['pageId'];

        if ($action === 'graphic_chat') {
            $this->graphicTurn($body, $snapshot, $elements, $pageId);
        }
        if ($action === 'graphic_check') {
            $this->graphicCheck($body, $elements, $pageId);
        }

        if ($action === 'graphic_insert') {
            $graphic = ilSession::get(self::GRAPHIC_DRAFT);
            if (!is_array($graphic) || ($graphic['pageId'] ?? 0) !== $pageId || !is_string($graphic['svg'] ?? null)) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_graphic_missing')]);
            }
            $clean = ilLearningPageAssistantSvg::sanitize($graphic['svg']);
            if ($clean === null) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_graphic_invalid')]);
            }
            [$width, $height] = ilLearningPageAssistantSvg::displaySize($clean['width'], $clean['height']);
            try {
                $mobId = self::graphicMediaObject($clean['svg'], (string) $graphic['alt'], $width, $height, self::graphicTitle($clean['svg'], (string) $graphic['alt']));
            } catch (Throwable $error) {
                ilLearningPageAssistantLog::error('LearningPageAssistant graphic_insert: ' . $error::class . ' ' . $error->getMessage());
                $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('ws_graphic_save_failed')]);
            }
            $anchor = isset($elements[$graphic['after'] ?? '']) ? self::graphicAnchor($elements[$graphic['after']]) : '';
            $explanation = $this->graphicExplanation($body, $elements, $anchor, (string) $graphic['alt'], (string) ($graphic['purpose'] ?? ''));
            $placed = self::placeGraphic($document, $mobId, $width, $height, $anchor, $explanation);
            ilSession::clear(self::GRAPHIC_DRAFT);
            $step = ['kind' => 'graphic', 'mob' => $mobId, 'anchor' => $anchor, 'width' => $width, 'height' => $height, 'purpose' => mb_substr((string) ($graphic['purpose'] ?? ''), 0, 300)];
            $graphicName = self::graphicTitle($clean['svg'], (string) $graphic['alt']);
            $summary = ilLearningPageAssistantPlugin::text($placed ? 'opt_graphic_inserted' : 'opt_graphic_inserted_end',
                self::graphicTitle($clean['svg'], (string) $graphic['alt']));
        } else {
            // graphic_place: a graphic of an earlier step; it must still exist as an image of the plugin's own making.
            $mobId = is_int($body['mob'] ?? null) ? $body['mob'] : 0;
            $anchor = is_string($body['anchor'] ?? null) ? mb_substr($body['anchor'], 0, 200) : '';
            $width = is_int($body['width'] ?? null) ? max(20, min(ilLearningPageAssistantSvg::MAX_DISPLAY_WIDTH, $body['width'])) : 0;
            $height = is_int($body['height'] ?? null) ? max(20, min(3000, $body['height'])) : 0;
            if ($mobId <= 0 || $width === 0 || $height === 0 || ilObject::_lookupType($mobId) !== 'mob') {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_graphic_missing')]);
            }
            if ((new DOMXPath($document))->query('//MediaAlias[@OriginId="il__mob_' . $mobId . '"]')->length > 0) {
                // Already on the page (the base version had it): nothing to do.
                $this->respond(200, ['changed' => false, 'proposed' => true]);
            }
            // The explanation is written anew for the level of now (the graphic itself stays).
            $purpose = is_string($body['purpose'] ?? null) ? mb_substr($body['purpose'], 0, 300) : '';
            $alt = trim((string) (new ilObjMediaObject($mobId))->getMediaItem('Standard')?->getTextRepresentation());
            $explanation = $this->graphicExplanation($body, $elements, $anchor, $alt, $purpose);
            $placed = self::placeGraphic($document, $mobId, $width, $height, $anchor, $explanation);
            $step = ['kind' => 'graphic', 'mob' => $mobId, 'anchor' => $anchor, 'width' => $width, 'height' => $height, 'purpose' => $purpose];
            $summary = ilLearningPageAssistantPlugin::text($placed ? 'opt_graphic_placed' : 'opt_graphic_inserted_end',
                ilObject::_lookupTitle($mobId));
        }

        $xml = (string) $document->saveXML($document->documentElement);
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], $pageId, $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant ' . $action . ': ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $pageId,
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => self::draftSteps($body, $step)]);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html, 'summary' => [$summary],
            'graphic' => $graphicName ?? '',
            'losses' => self::draftLosses($snapshot['document'], $xml)['lines']]);
    }

    /**
     * One turn of the graphic dialog. The browser sends the dialog so far (texts only); the last drawing comes from the
     * session, so that a change request works on it. The AI answers with a reply and, once place and purpose are clear,
     * with a drawing.
     */
    private function graphicTurn(array $body, array $snapshot, array $elements, int $pageId): never
    {
        $dialog = [];
        foreach (array_slice(is_array($body['dialog'] ?? null) ? $body['dialog'] : [], -14) as $turn) {
            $text = is_array($turn) && is_string($turn['text'] ?? null) ? trim($turn['text']) : '';
            if ($text !== '') {
                $dialog[] = ['rolle' => ($turn['role'] ?? '') === 'assistant' ? 'assistent' : 'lehrkraft', 'text' => mb_substr($text, 0, 1500)];
            }
        }
        if (!$dialog) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('revision_request_required')]);
        }
        $parts = self::graphicParts($elements);
        $previous = ilSession::get(self::GRAPHIC_DRAFT);
        $previous = is_array($previous) && ($previous['pageId'] ?? 0) === $pageId ? $previous : null;
        if (($body['fresh'] ?? false) === true) {
            // A new dialog starts without the drawing of an earlier one.
            $previous = null;
            ilSession::clear(self::GRAPHIC_DRAFT);
        }
        $level = is_string($body['targetLevel'] ?? null) ? mb_substr(trim($body['targetLevel']), 0, 200) : '';
        $input = ['seitenname' => $snapshot['draft']['title'], 'seitenteile' => $parts, 'gespraech' => $dialog];
        if ($level !== '') {
            $input['zielniveau'] = $level;
            $input['zielniveau_beschreibung'] = ilLearningPageAssistantPlugin::levelPrompt($level);
        }
        if ($previous !== null) {
            $input['bisherige_grafik'] = ['nach' => $previous['after'], 'zweck' => $previous['purpose'], 'alt' => $previous['alt'],
                'svg' => $previous['svg']];
        }
        try {
            $answer = json_decode($this->requestModel([
                '_phase' => 'graphic', 'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 20000,
                'reasoning' => ['effort' => 'low'],
                'text' => ['format' => ['type' => 'json_object']],
                'instructions' => ilLearningPageAssistantChains::build('graphic_dialog'),
                'input' => ilLearningPageAssistantPlugin::JSON_MODE_MARKER . "\n" . json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ], 170), true);
        } catch (Throwable $error) {
            $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('ws_graphic_failed') . ' (' . mb_substr($error->getMessage(), 0, 200) . ')']);
        }
        $reply = is_string($answer['antwort'] ?? null) ? mb_substr(trim($answer['antwort']), 0, 2000) : '';
        $after = is_string($answer['nach'] ?? null) && isset($elements[$answer['nach']]) ? $answer['nach'] : ($previous['after'] ?? null);
        $svg = is_string($answer['svg'] ?? null) && trim($answer['svg']) !== '' ? $answer['svg'] : null;
        $response = ['reply' => $reply !== '' ? $reply : ilLearningPageAssistantPlugin::text('ws_graphic_no_reply')];
        // Short answers to click (e.g. "Ja, genau so" / "Nein, an anderer Stelle"), so that the teacher need not type.
        $options = [];
        foreach (array_slice(is_array($answer['optionen'] ?? null) ? $answer['optionen'] : [], 0, 4) as $option) {
            if (is_string($option) && trim($option) !== '') {
                $options[] = mb_strimwidth(trim($option), 0, 120, '…');
            }
        }
        $response['options'] = $options;
        if ($svg !== null) {
            $clean = ilLearningPageAssistantSvg::sanitize($svg);
            if ($clean === null) {
                $response['reply'] .= "\n" . ilLearningPageAssistantPlugin::text('ws_graphic_invalid');
                $this->respond(200, $response);
            }
            $alt = is_string($answer['alt'] ?? null) && trim($answer['alt']) !== '' ? mb_substr(trim($answer['alt']), 0, 500)
                : ilLearningPageAssistantPlugin::text('ws_graphic_alt_fallback');
            $purpose = is_string($answer['zweck'] ?? null) ? mb_substr(trim($answer['zweck']), 0, 300) : ($previous['purpose'] ?? '');
            ilSession::set(self::GRAPHIC_DRAFT, ['pageId' => $pageId, 'svg' => $clean['svg'], 'alt' => $alt, 'after' => $after, 'purpose' => $purpose]);
            $response += ['svg' => $clean['svg'], 'alt' => $alt,
                'place' => $after !== null ? mb_strimwidth($elements[$after]['text'], 0, 80, '…') : ''];
        }
        $this->respond(200, $response);
    }

    /** The page as a numbered list of its parts, so that the AI can name a place ("nach": id); images by their description. */
    private static function graphicParts(array $elements): array
    {
        $parts = [];
        foreach ($elements as $id => $element) {
            $text = $element['text'];
            if ($text === '' && $element['kind'] === 'media') {
                $text = ilLearningPageAssistantPlugin::content('ai_label_graphic_image') . ' '
                    . ilLearningPageAssistantOptimizer::mediaDescription($element['node']);
            }
            if (trim($text) !== '') {
                $parts[] = ['id' => $id, 'ueberschrift' => $element['heading'] > 0, 'text' => mb_strimwidth(trim($text), 0, 300, '…')];
            }
        }
        return $parts;
    }

    /**
     * Checks the drawing of the graphic dialog before the teacher sees it: the AI gets the drawing as an image (drawn
     * by the browser, which can render SVG) and as SVG text, together with its purpose and the page, and looks for
     * mistakes such as a wrong number of coloured parts, labels that contradict the figure, lines that lead nowhere,
     * overlapping or cut-off text, or a graphic that gives away the solution of a task (prompt graphic_check_prompt).
     * If it finds any, it returns a corrected drawing, which replaces the old one in the session.
     * A failed check is no reason to stop: the preview then shows the drawing as it is.
     */
    private function graphicCheck(array $body, array $elements, int $pageId): never
    {
        $graphic = ilSession::get(self::GRAPHIC_DRAFT);
        if (!is_array($graphic) || ($graphic['pageId'] ?? 0) !== $pageId || !is_string($graphic['svg'] ?? null)) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_graphic_missing')]);
        }
        $image = is_string($body['image'] ?? null) ? $body['image'] : '';
        if (!preg_match('~^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$~', $image)) {
            $this->respond(200, ['ok' => true, 'skipped' => true]);
        }
        $input = ['zweck' => $graphic['purpose'], 'alt' => $graphic['alt'],
            'stelle' => isset($elements[$graphic['after'] ?? '']) ? mb_strimwidth($elements[$graphic['after']]['text'], 0, 300, '…') : '',
            'seitenteile' => self::graphicParts($elements), 'svg' => $graphic['svg']];
        try {
            $answer = json_decode($this->requestModel([
                '_phase' => 'graphic_check', 'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 20000,
                'reasoning' => ['effort' => 'medium'],
                'text' => ['format' => ['type' => 'json_object']],
                'instructions' => ilLearningPageAssistantChains::build('graphic_check'),
                'input' => [['role' => 'user', 'content' => [
                    ['type' => 'input_text', 'text' => ilLearningPageAssistantPlugin::JSON_MODE_MARKER . "\n"
                        . json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
                    ['type' => 'input_image', 'image_url' => $image],
                ]]],
            ], 170, false, true), true);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant graphic_check: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(200, ['ok' => true, 'skipped' => true]);
        }
        $problems = [];
        foreach (array_slice(is_array($answer['probleme'] ?? null) ? $answer['probleme'] : [], 0, 6) as $problem) {
            if (is_string($problem) && trim($problem) !== '') {
                $problems[] = mb_substr(trim($problem), 0, 300);
            }
        }
        $clean = is_string($answer['svg'] ?? null) && trim($answer['svg']) !== '' ? ilLearningPageAssistantSvg::sanitize($answer['svg']) : null;
        if (($answer['in_ordnung'] ?? false) === true || !$problems || $clean === null) {
            // Nothing found, or no usable correction: the drawing stays as it is.
            $this->respond(200, ['ok' => true, 'problems' => $clean === null ? $problems : []]);
        }
        $alt = is_string($answer['alt'] ?? null) && trim($answer['alt']) !== '' ? mb_substr(trim($answer['alt']), 0, 500) : $graphic['alt'];
        ilSession::set(self::GRAPHIC_DRAFT, ['svg' => $clean['svg'], 'alt' => $alt] + $graphic);
        $this->respond(200, ['ok' => false, 'problems' => $problems, 'svg' => $clean['svg'], 'alt' => $alt]);
    }

    /** A short name of a graphic: the title element of the drawing, or else the start of its alternative text. */
    private static function graphicTitle(string $svg, string $alt): string
    {
        $title = preg_match('~<title>(.*?)</title>~su', $svg, $match) ? html_entity_decode(trim($match[1]), ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
        return mb_strimwidth($title !== '' ? $title : $alt, 0, 80, '…');
    }

    /** Box styles in which a graphic with its explanation may stand (Section characteristics of the content style). */
    private const GRAPHIC_BOXES = ['Information', 'Interaction'];

    /**
     * The explanation that goes with a graphic, written for the target level (prompt graphic_insert_prompt): what the
     * learners see and how it helps them at this place, and the box in which graphic and explanation stand together.
     * Returns null if the AI gives no usable answer; the graphic is then inserted without explanation.
     * @return array{text: string, box: string}|null
     */
    private function graphicExplanation(array $body, array $elements, string $anchor, string $alt, string $purpose): ?array
    {
        $level = is_string($body['targetLevel'] ?? null) ? mb_substr(trim($body['targetLevel']), 0, 200) : '';
        // The page around the place: three parts before and three after the part the graphic follows.
        $parts = self::graphicParts($elements);
        $index = null;
        foreach ($parts as $number => $part) {
            $text = mb_substr(trim(preg_replace('/\s+/u', ' ', $part['text']) ?? ''), 0, 200);
            if ($anchor !== '' && $index === null && (str_starts_with($text, mb_substr($anchor, 0, 60)) || str_starts_with($anchor, mb_substr($text, 0, 60)))) {
                $index = $number;
            }
        }
        $around = $index === null ? array_slice($parts, -6) : array_slice($parts, max(0, $index - 3), 7);
        $input = ['grafik' => ['beschreibung' => $alt, 'zweck' => $purpose], 'stelle' => $anchor, 'umgebung' => array_values($around)];
        if ($level !== '') {
            $input['zielniveau'] = $level;
            $input['zielniveau_beschreibung'] = ilLearningPageAssistantPlugin::levelPrompt($level);
        }
        try {
            $answer = json_decode($this->requestModel([
                '_phase' => 'graphic_insert', 'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 4000,
                'reasoning' => ['effort' => 'low'],
                'text' => ['format' => ['type' => 'json_object']],
                'instructions' => ilLearningPageAssistantChains::build('graphic_insert'),
                'input' => ilLearningPageAssistantPlugin::JSON_MODE_MARKER . "\n" . json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ], 120, false, true), true);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant graphic_insert explanation: ' . $error::class . ' ' . $error->getMessage());
            return null;
        }
        $text = is_string($answer['erklaerung'] ?? null) ? trim($answer['erklaerung']) : '';
        if ($text === '') {
            return null;
        }
        $box = in_array($answer['kasten'] ?? null, self::GRAPHIC_BOXES, true) ? $answer['kasten'] : 'Information';
        return ['text' => mb_substr($text, 0, 1500), 'box' => $box];
    }

    /** The text that marks the place of a graphic: the start of the page part it follows. */
    private static function graphicAnchor(array $element): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $element['text']) ?? ''), 0, 200);
    }

    /**
     * Puts a media object into the page after the top-level part whose text starts like the anchor. Without such a part
     * (or without anchor) the graphic goes before the solution part, or to the end; returns whether the anchor was found.
     */
    private static function placeGraphic(DOMDocument $document, int $mobId, int $width, int $height, string $anchor, ?array $explanation = null): bool
    {
        $content = $document->createElement('PageContent');
        $media = $content;
        if ($explanation !== null) {
            // Graphic and explanation stand together in one box: first the explanation, then the graphic.
            $section = $content->appendChild($document->createElement('Section'));
            $section->setAttribute('Characteristic', $explanation['box']);
            $paragraph = $section->appendChild($document->createElement('PageContent'))->appendChild($document->createElement('Paragraph'));
            $paragraph->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
            $paragraph->setAttribute('Characteristic', 'Standard');
            self::setMarkedText($paragraph, $explanation['text']);
            $media = $section->appendChild($document->createElement('PageContent'));
        }
        $object = $media->appendChild($document->createElement('MediaObject'));
        $object->appendChild($document->createElement('MediaAlias'))->setAttribute('OriginId', 'il__mob_' . $mobId);
        $item = $object->appendChild($document->createElement('MediaAliasItem'));
        $item->setAttribute('Purpose', 'Standard');
        $layout = $item->appendChild($document->createElement('Layout'));
        $layout->setAttribute('HorizontalAlign', 'Center');
        $layout->setAttribute('Width', (string) $width);
        $layout->setAttribute('Height', (string) $height);

        $target = null;
        if ($anchor !== '') {
            foreach (ilLearningPageAssistantOptimizer::elements($document) as $element) {
                $text = self::graphicAnchor($element);
                if ($text !== '' && (str_starts_with($text, $anchor) || str_starts_with($anchor, $text))) {
                    $target = $element['node'];
                    break;
                }
            }
        }
        if ($target instanceof DOMElement) {
            $target->parentNode->insertBefore($content, $target->nextSibling);
            return true;
        }
        foreach ($document->documentElement->childNodes as $node) {
            $child = $node instanceof DOMElement ? $node->firstElementChild : null;
            if ($child?->tagName === 'Paragraph' && $child->getAttribute('Characteristic') === 'Headline1'
                && self::isSolutionHeading(trim($child->textContent))) {
                $document->documentElement->insertBefore($content, $node);
                return false;
            }
        }
        $document->documentElement->appendChild($content);
        return false;
    }

    /** Stores a cleaned SVG drawing as an ILIAS media object; its usage on the page is recorded when the page is saved. */
    private static function graphicMediaObject(string $svg, string $alt, int $width, int $height, string $title): int
    {
        $file = tempnam(sys_get_temp_dir(), 'xlpa-graphic-');
        if ($file === false || file_put_contents($file, $svg) !== strlen($svg)) {
            throw new RuntimeException('temporary file');
        }
        try {
            // The title names the graphic in the media lists of ILIAS (language variable graphic_title: name and date).
            $name = 'grafik-' . date('Ymd-His') . '.svg';
            $object = new ilObjMediaObject();
            $object->setTitle(ilLearningPageAssistantPlugin::pageText('graphic_title', $title, date('d.m.Y H:i')));
            $object->create();
            $object->createDirectory();
            $item = $object->addMediaItemFromLocalFile('Standard', $file, $name);
            $item->setWidth((string) $width);
            $item->setHeight((string) $height);
            $item->setTextRepresentation($alt);
            $item->setHAlign('Center');
            if (!$object->update()) {
                throw new RuntimeException('media object update');
            }
            return $object->getId();
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function imagemapCommand(string $action, array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $document = new DOMDocument();
        $xml = array_key_exists('token', $body)
            ? $this->storedDraft($body, $snapshot)['xml']
            : $snapshot['document']->saveXML();
        if (!$document->loadXML($xml, LIBXML_NONET)) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('draft_read_failed')]);
        }
        $images = ilLearningPageAssistantLearningModule::pageImages($document);
        if ($action === 'imagemap_images') {
            $this->respond(200, ['images' => array_values($images)]);
        }
        $mobId = is_int($body['mob'] ?? null) ? $body['mob'] : 0;
        if (!isset($images[$mobId])) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_imagemap_no_image')]);
        }
        $image = ilLearningPageAssistantLearningModule::mobImage($mobId);
        if ($image === null) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_imagemap_no_image')]);
        }
        if ($action === 'imagemap_suggest') {
            $level = is_string($body['targetLevel'] ?? null) ? mb_substr(trim($body['targetLevel']), 0, 200) : '';
            $context = [];
            foreach (ilLearningPageAssistantOptimizer::elements($document) as $element) {
                if ($element['text'] !== '') {
                    $context[] = $element['text'];
                }
            }
            $instructions = ilLearningPageAssistantChains::build('image_question', [
                'level' => $level,
                'level_description' => $level !== '' ? ilLearningPageAssistantPlugin::levelPrompt($level) : '',
            ]);
            // The labels of the input are language variables (ai_label_*); the marker is required by JSON mode.
            $input = [['role' => 'user', 'content' => [
                ['type' => 'input_text', 'text' => ilLearningPageAssistantPlugin::JSON_MODE_MARKER . "\n"
                    . ilLearningPageAssistantPlugin::content('ai_label_image_caption') . ' ' . $images[$mobId]['label'] . "\n"
                    . ilLearningPageAssistantPlugin::content('ai_label_page_text') . "\n" . mb_substr(implode("\n", $context), 0, 6000)],
                ['type' => 'input_image', 'image_url' => 'data:' . $image['mime'] . ';base64,' . base64_encode($image['modelBytes'])],
            ]]];
            try {
                $answer = json_decode($this->requestModel(['_phase' => 'image_question', 'instructions' => $instructions, 'input' => $input,
                    // Reasoning models spend part of the budget on thinking; with a complex image 2500 tokens were not enough.
                    'text' => ['format' => ['type' => 'json_object']], 'reasoning' => ['effort' => 'low'], 'max_output_tokens' => 10000], 150, false, true), true);
            } catch (Throwable $error) {
                $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('ws_imagemap_failed') . ' (' . mb_substr($error->getMessage(), 0, 200) . ')']);
            }
            $areas = [];
            foreach (array_slice(is_array($answer['areas'] ?? null) ? $answer['areas'] : [], 0, 8) as $area) {
                $box = self::imagemapArea($area);
                if ($box !== null) {
                    $areas[] = $box;
                }
            }
            $this->respond(200, [
                'question' => is_string($answer['question'] ?? null) ? mb_substr(trim($answer['question']), 0, 1000) : '',
                'multiple' => ($answer['multiple'] ?? false) === true, 'areas' => $areas,
                'right' => is_string($answer['right'] ?? null) ? mb_substr(trim($answer['right']), 0, 600) : '',
                'wrong' => is_string($answer['wrong'] ?? null) ? mb_substr(trim($answer['wrong']), 0, 600) : '',
                'src' => $images[$mobId]['src'], 'width' => $image['width'], 'height' => $image['height'],
            ]);
        }
        // imagemap_insert: the areas as the teacher left them, converted to pixels of the image file.
        $question = is_string($body['question'] ?? null) ? trim($body['question']) : '';
        $multiple = ($body['multiple'] ?? false) === true;
        $areas = [];
        foreach (array_slice(is_array($body['areas'] ?? null) ? $body['areas'] : [], 0, 10) as $area) {
            $box = self::imagemapArea($area);
            if ($box !== null) {
                $areas[] = $box;
            }
        }
        $right = count(array_filter(array_column($areas, 'correct')));
        if ($question === '' || mb_strlen($question) > 1000 || count($areas) < 1 || $right < 1 || (!$multiple && $right !== 1)) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_imagemap_invalid')]);
        }
        $block = ['type' => 'question', 'kind' => 'imagemap', 'question' => $question, 'multiple' => $multiple, 'mob' => $mobId,
            'options' => [], 'cloze' => '', 'pairs' => [], 'items' => [], 'areas' => array_map(static fn(array $area): array => [
                'label' => $area['label'],
                'coords' => implode(',', [(int) round($area['x'] / 100 * $image['width']), (int) round($area['y'] / 100 * $image['height']),
                    (int) round(($area['x'] + $area['width']) / 100 * $image['width']), (int) round(($area['y'] + $area['height']) / 100 * $image['height'])]),
                'correct' => $area['correct'],
            ], $areas),
            'right' => is_string($body['right'] ?? null) ? mb_substr(trim($body['right']), 0, 600) : '',
            'wrong' => is_string($body['wrong'] ?? null) ? mb_substr(trim($body['wrong']), 0, 600) : ''];
        $media = null;
        foreach ((new DOMXPath($document))->query('/*/PageContent[.//MediaAlias[@OriginId="il__mob_' . $mobId . '"]]') as $node) {
            $media = $node;
            break;
        }
        if (!$media instanceof DOMElement) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('ws_imagemap_no_image')]);
        }
        $placeholder = ilLearningPageAssistantOptimizer::questionPlaceholder($document, $block);
        $media->parentNode->insertBefore($placeholder, $media->nextSibling);
        $xml = (string) $document->saveXML($document->documentElement);
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], (int) $body['pageId'], $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant imagemap_insert: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $body['pageId'],
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => self::draftSteps($body, null)]);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html,
            'summary' => [ilLearningPageAssistantPlugin::text('opt_question_imagemap', mb_strimwidth($question, 0, 70, '…'))],
            'losses' => self::draftLosses($snapshot['document'], $xml)['lines']]);
    }

    /** One rectangle in percent of the image; null if it is unusable. */
    private static function imagemapArea(mixed $area): ?array
    {
        if (!is_array($area)) {
            return null;
        }
        $number = static fn(mixed $value): ?float => is_int($value) || is_float($value) ? (float) $value : null;
        [$x, $y, $width, $height] = [$number($area['x'] ?? null), $number($area['y'] ?? null), $number($area['width'] ?? null), $number($area['height'] ?? null)];
        if ($x === null || $y === null || $width === null || $height === null) {
            return null;
        }
        $x = max(0.0, min(99.0, $x));
        $y = max(0.0, min(99.0, $y));
        $width = max(1.0, min(100.0 - $x, $width));
        $height = max(1.0, min(100.0 - $y, $height));
        $label = is_string($area['label'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $area['label']) ?? '') : '';
        return ['label' => mb_substr($label !== '' ? $label : '–', 0, 200), 'x' => round($x, 2), 'y' => round($y, 2),
            'width' => round($width, 2), 'height' => round($height, 2), 'correct' => ($area['correct'] ?? false) === true];
    }

    /**
     * Lists the interactive parts of the saved page or removes the chosen ones as a draft; nothing is saved here.
     * The parts are found by their form; which building block made them, the AI says (see interactiveGroups()).
     */
    private function interactiveCommand(string $action, array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        // An open draft is the page the teacher sees, so its parts count (the building block list ticks what is there).
        $source = $snapshot['document'];
        if (is_string($body['token'] ?? null) && $body['token'] !== '') {
            $source = new DOMDocument();
            $source->loadXML($this->storedDraft($body, $snapshot)['xml'], LIBXML_NONET);
        }
        $groups = $this->interactiveGroups($source);
        if ($action === 'interactive_list') {
            $this->respond(200, ['groups' => array_map(static fn(array $group): array => [
                'id' => $group['id'], 'label' => $group['label'], 'preselect' => !$group['solution'], 'block' => $group['block'],
            ], $groups)]);
        }
        $chosen = array_flip(array_filter(is_array($body['groups'] ?? null) ? $body['groups'] : [], 'is_string'));
        $document = new DOMDocument();
        $document->loadXML($source->saveXML(), LIBXML_NONET);
        $nodes = [];
        foreach ($document->documentElement->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $nodes[] = $node;
            }
        }
        $summary = [];
        // Building blocks taken off the page are no longer steps to run again after a change of level.
        $removedBlocks = [];
        foreach ($groups as $group) {
            if (!isset($chosen[$group['id']])) {
                continue;
            }
            foreach ($group['indexes'] as $index) {
                $nodes[$index]->parentNode?->removeChild($nodes[$index]);
            }
            if ($group['block'] !== null) {
                $removedBlocks[] = $group['block'];
            }
            $summary[] = ilLearningPageAssistantPlugin::text('opt_removed_interactive', $group['label']);
        }
        if (!$summary) {
            $this->respond(200, ['changed' => false, 'proposed' => false]);
        }
        $xml = (string) $document->saveXML($document->documentElement);
        try {
            $html = ilLearningPageAssistantSavedPage::renderDraft((int) $body['target'], (int) $body['pageId'], $snapshot['draft']['title'], $xml);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant interactive_remove: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_presentation_failed')]);
        }
        $token = bin2hex(random_bytes(16));
        ilSession::set(self::OPTIMIZE_DRAFT, ['token' => $token, 'target' => $body['target'], 'pageId' => $body['pageId'],
            'version' => $snapshot['version'], 'xml' => $xml, 'steps' => self::draftSteps($body, ['kind' => 'remove', 'blocks' => $removedBlocks])]);
        $this->respond(200, ['changed' => true, 'token' => $token, 'html' => $html, 'summary' => $summary]);
    }

    /** Building blocks the AI may name for each kind of part (chain "block_recognition"). */
    private const RECOGNISABLE_BLOCKS = [
        'section' => ['block_selftest', 'block_flashcards', 'block_glossary'],
        'box' => ['block_challenge', 'block_starter'],
        'accordion' => ['block_hints'],
    ];

    /**
     * Interactive parts of a page: a heading with the questions and accordions below it, single ILIAS questions and
     * accordions, the "Kann-Liste" (its heading page_checklist_title and its table) and boxes that may be a building
     * block (an extension box with the accordion below it, the first task box after the first heading). The parts are
     * found by their form, in any language; accordions with the plugin's own solution caption are solutions. Which
     * building block made a part ('block', see BLOCKS in workspace.js; null for parts no building block makes), the AI
     * says (chain "block_recognition"); its answer is kept for the page as it is, so that listing and removing agree.
     */
    private function interactiveGroups(DOMDocument $document): array
    {
        global $DIC;
        $short = static fn(string $text): string => mb_strimwidth($text, 0, 70, '…');
        $items = [];
        $index = -1;
        $firstHeading = null;
        foreach ($document->documentElement->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $index++;
            $child = $node->tagName === 'PageContent' ? $node->firstElementChild : null;
            $items[] = ['index' => $index, 'tag' => (string) $child?->tagName, 'node' => $child,
                'style' => (string) $child?->getAttribute('Characteristic'),
                'text' => trim(preg_replace('/\s+/u', ' ', $child?->textContent ?? '') ?? '')];
            if ($firstHeading === null && $child?->tagName === 'Paragraph' && str_starts_with($child->getAttribute('Characteristic'), 'Headline')) {
                $firstHeading = $index;
            }
        }
        $interactive = static fn(array $item): bool => in_array($item['tag'], ['Tabs', 'Question'], true);
        $groups = [];
        $count = count($items);
        for ($i = 0; $i < $count; $i++) {
            $item = $items[$i];
            $next = $items[$i + 1] ?? null;
            // The "Kann-Liste": the plugin's own heading and the table below it.
            if ($item['tag'] === 'Paragraph' && $item['style'] === 'Headline2'
                && $item['text'] === trim(ilLearningPageAssistantPlugin::pageText('page_checklist_title'))) {
                $indexes = [$item['index']];
                if ($next !== null && $next['tag'] === 'Table') {
                    $indexes[] = $next['index'];
                    $i++;
                }
                $groups[] = ['kind' => 'checklist', 'label' => $short($item['text']), 'indexes' => $indexes, 'solution' => false,
                    'parts' => 1, 'block' => 'block_checklist', 'text' => $item['text'], 'question' => false];
                continue;
            }
            // A heading with the questions and accordions right below it.
            if ($item['tag'] === 'Paragraph' && preg_match('/^Headline[23]$/', $item['style']) && $next !== null && $interactive($next)) {
                $indexes = [$item['index']];
                $parts = 0;
                $question = false;
                $texts = [$item['text']];
                while (isset($items[$i + 1]) && $interactive($items[$i + 1]) && !$this->solutionTabs($items[$i + 1])) {
                    $i++;
                    $indexes[] = $items[$i]['index'];
                    $parts++;
                    $question = $question || $items[$i]['tag'] === 'Question';
                    $texts[] = mb_substr($items[$i]['text'], 0, 200);
                }
                if ($parts > 0) {
                    $groups[] = ['kind' => 'section', 'label' => $short($item['text']), 'indexes' => $indexes, 'solution' => false,
                        'parts' => $parts, 'block' => null, 'text' => implode(' | ', $texts), 'question' => $question];
                    continue;
                }
            }
            // An extension box with the accordion below it, or the first task box right after the first heading.
            if ($item['tag'] === 'Section' && (($item['style'] === 'Additional' && $next !== null && $next['tag'] === 'Tabs')
                || ($item['style'] === 'Interaction' && $firstHeading !== null && $item['index'] === $firstHeading + 1))) {
                $indexes = [$item['index']];
                if ($item['style'] === 'Additional') {
                    $indexes[] = $next['index'];
                    $i++;
                }
                $groups[] = ['kind' => 'box', 'label' => $short($item['text']), 'indexes' => $indexes, 'solution' => false,
                    'parts' => 1, 'block' => null, 'text' => mb_substr($item['text'], 0, 300), 'question' => false];
                continue;
            }
            if ($item['tag'] === 'Question') {
                $id = (int) preg_replace('/^il__qst_/', '', $item['node']->getAttribute('QRef'));
                $title = '';
                $type = '';
                try {
                    $row = $DIC->database()->fetchAssoc($DIC->database()->queryF('SELECT q.title, t.type_tag FROM qpl_questions q'
                        . ' LEFT JOIN qpl_qst_type t ON t.question_type_id = q.question_type_fi WHERE q.question_id = %s', ['integer'], [$id]));
                    $title = is_array($row) ? (string) $row['title'] : '';
                    $type = is_array($row) ? (string) $row['type_tag'] : '';
                } catch (Throwable) {
                }
                // A question of its own is a picture question or one of the page's tasks turned into a question.
                $groups[] = ['kind' => 'question', 'label' => ilLearningPageAssistantPlugin::text('ws_interactive_question',
                    $short($title !== '' ? $title : (string) $id)), 'indexes' => [$item['index']], 'solution' => false, 'parts' => 1,
                    'block' => $type === 'assImagemapQuestion' ? 'block_imagemap' : 'block_tasks', 'text' => '', 'question' => true];
                continue;
            }
            if ($item['tag'] === 'Tabs') {
                $captions = [];
                foreach ($item['node']->getElementsByTagName('TabCaption') as $caption) {
                    $captions[] = trim($caption->textContent);
                }
                $solution = $this->solutionTabs($item);
                $groups[] = ['kind' => $solution ? 'solution' : 'accordion', 'label' => '', 'captions' => $captions,
                    'indexes' => [$item['index']], 'solution' => $solution, 'parts' => 1, 'block' => null,
                    'text' => implode(' | ', array_slice($captions, 0, 6)), 'question' => false];
            }
        }
        // Which building block made each part: the AI decides by the content, in any language.
        $blocks = $this->recogniseBlocks($groups);
        foreach ($groups as $number => &$group) {
            $group['id'] = 'g' . $number;
            if (isset(self::RECOGNISABLE_BLOCKS[$group['kind']])) {
                $group['block'] = $blocks[$group['id']] ?? null;
            }
            // A self-test made of ILIAS questions is the quiz building block.
            if ($group['block'] === 'block_selftest' && $group['question']) {
                $group['block'] = 'block_quiz';
            }
            if ($group['kind'] === 'accordion' || $group['kind'] === 'solution') {
                $key = $group['solution'] ? 'ws_interactive_solution' : ($group['block'] === 'block_hints' ? 'ws_interactive_hints' : 'ws_interactive_accordion');
                $group['label'] = ilLearningPageAssistantPlugin::text($key, $short($group['captions'][0] ?? ''), count($group['captions']));
            }
            if ($group['kind'] === 'box') {
                $group['label'] = match ($group['block']) {
                    'block_challenge' => ilLearningPageAssistantPlugin::text('ws_interactive_challenge', $group['label']),
                    'block_starter' => ilLearningPageAssistantPlugin::text('ws_interactive_starter', $group['label']),
                    default => $group['label'],
                };
            }
            if ($group['kind'] === 'section' && $group['parts'] > 1) {
                $group['label'] = ilLearningPageAssistantPlugin::text('ws_interactive_group', $group['label'], $group['parts']);
            }
        }
        unset($group);
        // A box that no building block made is an ordinary part of the page.
        $groups = array_values(array_filter($groups, static fn(array $group): bool => $group['kind'] !== 'box' || $group['block'] !== null));
        // The solution of the additional task in the solution part (a heading "page_plan_solution_for" with the
        // beginning of the task) goes with it: its heading and what follows up to the next heading.
        $prefix = mb_strtolower(trim(sprintf(ilLearningPageAssistantPlugin::pageText('page_plan_solution_for'), '')));
        $key = static fn(string $text): string => mb_substr(mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text)), 0, 15);
        foreach ($groups as $number => &$group) {
            $group['id'] = 'g' . $number;
            if ($group['block'] !== 'block_challenge' || $prefix === '') {
                continue;
            }
            $start = $key($group['text']);
            $inside = false;
            foreach ($items as $item) {
                if ($item['tag'] === 'Paragraph' && preg_match('/^Headline\d$/', $item['style'])) {
                    $text = mb_strtolower($item['text']);
                    $inside = $start !== '' && str_starts_with($text, $prefix) && $key(mb_substr($text, mb_strlen($prefix))) !== ''
                        && str_starts_with($start, $key(mb_substr($text, mb_strlen($prefix))));
                }
                if ($inside && !in_array($item['index'], $group['indexes'], true)) {
                    $group['indexes'][] = $item['index'];
                }
            }
        }
        unset($group);
        return array_map(static function (array $group): array {
            unset($group['kind'], $group['captions'], $group['text'], $group['question']);
            return $group;
        }, $groups);
    }

    /** Whether an accordion holds solutions: all its sections bear the plugin's own solution caption. */
    private function solutionTabs(array $item): bool
    {
        return $item['tag'] === 'Tabs' && $item['node'] instanceof DOMElement
            && ilLearningPageAssistantOptimizer::solutionAccordion($item['node']);
    }

    /**
     * The building block of each part that may be one, by the AI (chain "block_recognition"). The answer is kept in the
     * session for the same parts, so that the list and the removal of the parts see the same building blocks.
     *
     * @return array<string, string> id of the part => building block
     */
    private function recogniseBlocks(array $groups): array
    {
        $parts = [];
        foreach ($groups as $number => $group) {
            if (isset(self::RECOGNISABLE_BLOCKS[$group['kind']])) {
                $parts[] = ['id' => 'g' . $number, 'kind' => $group['kind'], 'text' => $group['text'],
                    'blocks' => self::RECOGNISABLE_BLOCKS[$group['kind']]];
            }
        }
        if ($parts === []) {
            return [];
        }
        $input = json_encode(['parts' => $parts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $cache = ilSession::get('xlpa_block_recognition');
        $cache = is_array($cache) ? $cache : [];
        $hash = hash('sha256', $input);
        if (!isset($cache[$hash])) {
            try {
                $reply = $this->requestModel([
                    '_phase' => 'block_recognition',
                    'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 600,
                    'text' => ['format' => ['type' => 'json_object']],
                    'instructions' => ilLearningPageAssistantChains::build('block_recognition'),
                    'input' => $input,
                ], 30, false, true);
            } catch (Throwable) {
                // Without an answer nothing is ticked; the building blocks can still be added.
                return [];
            }
            $answer = json_decode($reply, true);
            $blocks = [];
            foreach ($parts as $part) {
                $block = is_array($answer['blocks'] ?? null) ? ($answer['blocks'][$part['id']] ?? null) : null;
                if (is_string($block) && in_array($block, $part['blocks'], true)) {
                    $blocks[$part['id']] = $block;
                }
            }
            $cache = array_slice([$hash => $blocks] + $cache, 0, 20, true);
            ilSession::set('xlpa_block_recognition', $cache);
        }
        return $cache[$hash];
    }

    /** The style state of a learning module for the workspace; null if it cannot be read (the workspace works without). */
    private static function contentStyleSafe(int $refId): ?array
    {
        try {
            return ilLearningPageAssistantContentStyle::moduleState($refId);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant content style state: ' . $error->getMessage());
            return null;
        }
    }

    private function saveOptimized(array $body): never
    {
        $snapshot = $this->savedPageSnapshot($body, true);
        $stored = ilSession::get(self::OPTIMIZE_DRAFT);
        if (!is_string($body['token'] ?? null) || !is_array($stored) || !hash_equals($stored['token'], $body['token'])
            || $stored['target'] !== $body['target'] || $stored['pageId'] !== $body['pageId'] || $stored['version'] !== $snapshot['version']) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('saved_page_changed')]);
        }
        $before = $snapshot['page']->getXMLContent();
        // The page before the first save of the assistant is the starting version for changes of level.
        ilLearningPageAssistantPageLevel::captureBase((int) $body['pageId'], ilLearningPageAssistantPageLevel::get((int) $body['pageId'])['level'] ?? '');
        try {
            $xml = ilLearningPageAssistantLearningModule::createQuestions($stored['xml'], (int) $body['target']);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant createQuestions: ' . $error::class . ' in ' . basename($error->getFile()) . ':' . $error->getLine()
                . ' ' . mb_substr($error->getMessage(), 0, 300));
            // The technical reason helps the administration; the page stays unchanged.
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('ws_questions_failed') . ' (' . $error::class . ': '
                . mb_substr($error->getMessage(), 0, 240) . ' – ' . basename($error->getFile()) . ':' . $error->getLine() . ')']);
        }
        [$xml, $renamed] = self::titleFromHeading((int) $body['pageId'], $xml);
        $snapshot['page']->setXMLContent(ilLearningPageAssistantSavedPage::uniquePcIds($xml));
        $result = $snapshot['page']->update();
        if ($result !== true) {
            $reason = self::updateErrors($result);
            ilLearningPageAssistantLog::error('LearningPageAssistant save_optimized: ' . $reason);
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_save_failed') . ($reason !== '' ? ' (' . $reason . ')' : '')]);
        }
        if ($renamed !== '') {
            ilLMObject::_writeTitle((int) $body['pageId'], $renamed);
        }
        $history = $this->rememberSave($body, $before);
        ilLearningPageAssistantPageLevel::addSteps((int) $body['pageId'], is_array($stored['steps'] ?? null) ? $stored['steps'] : []);
        // The first time the worksheet pattern page is applied in a learning module, the module gets its content style.
        // A failure there never touches the saved page.
        try {
            foreach (is_array($stored['steps'] ?? null) ? $stored['steps'] : [] as $step) {
                if (is_int($step['document'] ?? null) && ilLearningPageAssistantDocuments::isWorksheetPatternEntry($step['document'])
                    && ilLearningPageAssistantPattern::forPage((int) $body['pageId'])['key'] === ilLearningPageAssistantPattern::WORKSHEET) {
                    ilLearningPageAssistantContentStyle::onPatternApplied((int) $body['target']);
                    break;
                }
            }
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant content style: ' . $error->getMessage());
        }
        // Back at the import version: it is the starting version again, and the steps since are gone with it.
        if (!empty($stored['reset'])) {
            ilLearningPageAssistantPageLevel::captureBase((int) $body['pageId'], ilLearningPageAssistantPageLevel::get((int) $body['pageId'])['level'] ?? '', true);
        }
        ilSession::clear(self::OPTIMIZE_DRAFT);
        $this->respond(200, ['saved' => true, 'history' => $history, 'visible' => self::makeVisible($body), 'renamed' => $renamed,
            'importOriginal' => ilLearningPageAssistantPageLevel::importState((int) $body['pageId'])]);
    }

    /**
     * A page whose title is only a print label (a page number such as "9", a file name) takes the first heading of its
     * content as title, so that learners see a topic in the table of contents; ILIAS shows the title above the page,
     * so that heading leaves the content. Returns the content and the new title ('' if nothing changes).
     */
    private static function titleFromHeading(int $pageId, string $xml): array
    {
        try {
            $title = ilLMObject::_lookupTitle($pageId);
            if (!ilLearningPageAssistantOptimizer::printLabel($title, true)) {
                return [$xml, ''];
            }
            $document = new DOMDocument();
            $document->loadXML($xml, LIBXML_NONET);
            foreach (ilLearningPageAssistantOptimizer::elements($document) as $element) {
                if ($element['heading'] > 0 && empty($element['suspect']) && trim($element['text']) !== '') {
                    $new = mb_substr(trim(preg_replace('/\s+/u', ' ', $element['text']) ?? ''), 0, 200);
                    $element['node']->parentNode->removeChild($element['node']);
                    return [$document->saveXML($document->documentElement) ?: $xml, $new];
                }
            }
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant page title: ' . $error->getMessage());
        }
        return [$xml, ''];
    }

    /** Derives the checklist of a document with the AI; used by the workspace and the administration. */
    public static function documentChecklist(string $title, string $text): string
    {
        if (ilLearningPageAssistantCredential::load() === null) {
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('ai_key_missing'));
        }
        $request = ilLearningPageAssistantDocuments::checklistRequest($title, $text);
        try {
            $raw = (new self())->requestModel([
                '_phase' => 'checklist',
                'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 16000,
                'reasoning' => ['effort' => 'low'],
                'text' => ['format' => ['type' => 'json_object']],
            ] + $request, 170, false, true);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('Learning Page Assistant: checklist request failed: ' . $error::class . ' ' . $error->getMessage());
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('docs_checklist_failed') . ' ' . $error->getMessage());
        }
        $checklist = ilLearningPageAssistantDocuments::checklistText($raw);
        if ($checklist === '') {
            ilLearningPageAssistantLog::warning('Learning Page Assistant: checklist answer unusable: ' . mb_substr($raw, 0, 300));
            throw new RuntimeException(ilLearningPageAssistantPlugin::text('docs_checklist_failed'));
        }
        return $checklist;
    }

    private function addOwnDocument(\Psr\Http\Message\ServerRequestInterface $request): never
    {
        global $DIC;

        $body = (array) $request->getParsedBody();
        $context = filter_var($body['contextRef'] ?? null, FILTER_VALIDATE_INT);
        if (!$context || !ilLearningPageAssistantLearningModule::canAppendPages($context)) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('chat_module_write_required')]);
        }
        $upload = $request->getUploadedFiles()['document'] ?? null;
        if (!$upload instanceof \Psr\Http\Message\UploadedFileInterface || $upload->getError() !== UPLOAD_ERR_OK
            || ($upload->getSize() ?? PHP_INT_MAX) > ilLearningPageAssistantDocuments::MAX_FILE) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('docs_upload_failed')]);
        }
        $name = (string) $upload->getClientFilename();
        $temporary = tempnam(sys_get_temp_dir(), 'xlpa-doc-');
        try {
            $upload->moveTo($temporary);
            $text = ilLearningPageAssistantDocuments::extractText($temporary, $name);
            $title = trim((string) ($body['title'] ?? '')) ?: pathinfo($name, PATHINFO_FILENAME);
            if (!ilLearningPageAssistantDocuments::available()) {
                throw new RuntimeException(ilLearningPageAssistantPlugin::text('docs_table_missing'));
            }
            $checklist = self::documentChecklist($title, $text);
            // Own prompts have no button: they are offered under "Individuell optimieren".
            ilLearningPageAssistantDocuments::add($DIC->user()->getId(), $title, $name, $text, $checklist,
                mb_substr(trim((string) ($body['prompt'] ?? '')), 0, ilLearningPageAssistantDocuments::MAX_PROMPT), 0, []);
        } catch (InvalidArgumentException | RuntimeException $error) {
            $this->respond(400, ['error' => $error->getMessage()]);
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
        }
        $this->respond(200, self::documentLists($DIC->user()->getId()));
    }

    /** The file types an ILIAS file must have to be imported or appended (as for an upload from the computer). */
    private const ILIAS_FILE_FORMATS = ['pdf', 'docx'];

    /**
     * "Aus ILIAS wählen": files of the repository the user may read, found by the search of ILIAS (title, description,
     * keywords of the file objects), PDF and Word only, at most 20. With full-text search (Lucene) switched on in
     * ILIAS, its own search finds more; this uses the search every installation has.
     */
    private function iliasFiles(array $body): never
    {
        global $DIC;
        $query = is_string($body['query'] ?? null) ? trim(mb_substr($body['query'], 0, 100)) : '';
        if (mb_strlen($query) < 2) {
            $this->respond(200, ['files' => []]);
        }
        $files = [];
        try {
            $parser = new ilQueryParser($query);
            $parser->setCombination(ilQueryParser::QP_COMBINATION_AND);
            $parser->parse();
            if (!$parser->validate()) {
                $this->respond(200, ['files' => []]);
            }
            $result = new ilSearchResult($DIC->user()->getId());
            $titles = ilObjectSearchFactory::_getObjectSearchInstance($parser);
            $titles->setFilter(['file']);
            $result->mergeEntries($titles->performSearch());
            $keywords = ilObjectSearchFactory::_getMetaDataSearchInstance($parser);
            $keywords->setMode('keyword');
            $keywords->setFilter(['file']);
            $result->mergeEntries($keywords->performSearch());
            // Only what the user may read; readableIliasFile() checks it again for every file.
            if (method_exists($result, 'setRequiredPermission')) {
                $result->setRequiredPermission('read');
            }
            $result->filter(ROOT_FOLDER_ID, true);
            foreach ($result->getResults() as $entry) {
                $file = self::readableIliasFile((int) $entry['ref_id']);
                if ($file === null || !in_array(strtolower($file->getFileExtension()), self::ILIAS_FILE_FORMATS, true)) {
                    continue;
                }
                $parent = (int) $DIC->repositoryTree()->getParentId((int) $entry['ref_id']);
                $files[] = ['ref' => (int) $entry['ref_id'], 'title' => $file->getTitle(), 'name' => $file->getFileName(),
                    'size' => $file->getFileSize(), 'place' => $parent > 0 ? ilObject::_lookupTitle(ilObject::_lookupObjId($parent)) : '',
                    'icon' => (string) ilObject::_getIcon($file->getId(), 'small', 'file')];
                if (count($files) >= 20) {
                    break;
                }
            }
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant ilias_files: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('ws_ilias_search_failed')]);
        }
        $this->respond(200, ['files' => $files]);
    }

    /** Containers of the repository one can open in "Magazin" (categories, courses, groups, folders). */
    private const ILIAS_CONTAINERS = ['cat', 'crs', 'grp', 'fold'];

    /**
     * "Datei aus Magazin": a place of the repository (default: its root) as a node of a tree, the containers in it the
     * user may read, and its PDF and Word files the user may read; with the icons of ILIAS.
     */
    private function iliasBrowse(array $body): never
    {
        global $DIC;
        $tree = $DIC->repositoryTree();
        $ref = is_int($body['ref'] ?? null) ? $body['ref'] : ROOT_FOLDER_ID;
        if ($ref !== ROOT_FOLDER_ID && (!in_array(ilObject::_lookupType($ref, true), self::ILIAS_CONTAINERS, true)
            || $tree->isDeleted($ref) || !$DIC->access()->checkAccess('read', '', $ref))) {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('ws_ilias_search_failed')]);
        }
        try {
            $icon = static fn(int $objId, string $type): string => (string) ilObject::_getIcon($objId, 'small', $type);
            $node = ['ref' => $ref, 'title' => $ref === ROOT_FOLDER_ID ? ilLearningPageAssistantPlugin::text('ws_ilias_repository')
                : ilObject::_lookupTitle(ilObject::_lookupObjId($ref)), 'icon' => $icon(ilObject::_lookupObjId($ref), $ref === ROOT_FOLDER_ID ? 'root' : ilObject::_lookupType($ref, true))];
            $folders = [];
            $files = [];
            foreach ($tree->getChilds($ref, 'title') as $child) {
                $childRef = (int) $child['child'];
                if (in_array($child['type'], self::ILIAS_CONTAINERS, true)) {
                    if ($DIC->access()->checkAccess('read', '', $childRef)) {
                        $folders[] = ['ref' => $childRef, 'title' => (string) $child['title'], 'icon' => $icon((int) $child['obj_id'], (string) $child['type'])];
                    }
                } elseif ($child['type'] === 'file' && count($files) < 100) {
                    $file = self::readableIliasFile($childRef);
                    if ($file !== null && in_array(strtolower($file->getFileExtension()), self::ILIAS_FILE_FORMATS, true)) {
                        $files[] = ['ref' => $childRef, 'title' => $file->getTitle(), 'name' => $file->getFileName(), 'size' => $file->getFileSize(),
                            'place' => '', 'icon' => $icon((int) $child['obj_id'], 'file')];
                    }
                }
            }
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant ilias_browse: ' . $error::class . ' ' . $error->getMessage());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('ws_ilias_search_failed')]);
        }
        $this->respond(200, ['node' => $node, 'folders' => $folders, 'files' => $files]);
    }

    /** The file object of ILIAS behind a reference, if the user may read it and it is not in the trash; else null. */
    private static function readableIliasFile(int $refId): ?ilObjFile
    {
        global $DIC;
        if ($refId <= 0 || ilObject::_lookupType($refId, true) !== 'file' || $DIC->repositoryTree()->isDeleted($refId)
            || !$DIC->access()->checkAccess('read', '', $refId)) {
            return null;
        }
        try {
            return new ilObjFile($refId);
        } catch (Throwable) {
            return null;
        }
    }

    /** Copies the current version of an ILIAS file (resource storage) to a path of the server. */
    private static function copyIliasFile(ilObjFile $file, string $path): void
    {
        global $DIC;
        $identification = $DIC->resourceStorage()->manage()->find($file->getResourceId());
        if ($identification === null) {
            throw new RuntimeException('resource ' . $file->getResourceId() . ' not found');
        }
        $stream = $DIC->resourceStorage()->consume()->stream($identification)->getStream();
        $stream->rewind();
        if (file_put_contents($path, $stream->getContents()) === false) {
            throw new RuntimeException('copy of resource failed');
        }
    }

    private function ownDocumentsCommand(string $action, array $body): never
    {
        global $DIC;

        $owner = $DIC->user()->getId();
        $id = $body['id'] ?? null;
        if ($action === 'docs_create') {
            // A named prompt without a document.
            $prompt = is_string($body['prompt'] ?? null) ? trim($body['prompt']) : '';
            if ($prompt === '' || mb_strlen($prompt) > ilLearningPageAssistantDocuments::MAX_PROMPT) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('docs_prompt_required')]);
            }
            try {
                ilLearningPageAssistantDocuments::add($owner, (string) ($body['title'] ?? ''), '', '', '', $prompt, 0, []);
            } catch (InvalidArgumentException | RuntimeException $error) {
                $this->respond(400, ['error' => $error->getMessage()]);
            }
            $this->respond(200, self::documentLists($owner));
        }
        if ($action === 'docs_copy') {
            try {
                ilLearningPageAssistantDocuments::copyForUser(is_int($id) ? $id : 0, $owner);
            } catch (InvalidArgumentException | RuntimeException $error) {
                $this->respond(400, ['error' => $error->getMessage()]);
            }
            $this->respond(200, self::documentLists($owner));
        }
        if ($action !== 'docs_list' && (!is_int($id) || ilLearningPageAssistantDocuments::get($id, $owner) === null)) {
            $this->respond(404, ['error' => ilLearningPageAssistantPlugin::text('docs_missing')]);
        }
        try {
            if ($action === 'docs_update') {
                ilLearningPageAssistantDocuments::update($id, $owner, (string) ($body['title'] ?? ''), (string) ($body['checklist'] ?? ''),
                    (string) ($body['prompt'] ?? ''));
            } elseif ($action === 'docs_rebuild') {
                $document = ilLearningPageAssistantDocuments::get($id, $owner);
                if (trim($document['text']) === '') {
                    $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('docs_no_source')]);
                }
                ilLearningPageAssistantDocuments::update($id, $owner, $document['title'],
                    self::documentChecklist($document['title'], $document['text']));
            } elseif ($action === 'docs_delete') {
                ilLearningPageAssistantDocuments::delete($id, $owner);
            }
        } catch (RuntimeException $error) {
            $this->respond(400, ['error' => $error->getMessage()]);
        }
        $this->respond(200, self::documentLists($owner));
    }

    /**
     * The teacher's own prompts (offered only under "Individuell optimieren"), read-only those of the school with the
     * prompts of the buttons and the design rules to read and copy, and the choice of school prompts per button.
     */
    private static function documentLists(int $owner): array
    {
        self::migrateOwnPrompt($owner);
        $base = [];
        foreach (ilLearningPageAssistantDocuments::BUTTONS as $button) {
            $base[$button] = ilLearningPageAssistantPlugin::prompt('perspective_' . $button . '_prompt');
        }
        return [
            'items' => ilLearningPageAssistantDocuments::forOwner($owner),
            'school' => array_map(static fn(array $item): array => array_intersect_key($item, array_flip(['id', 'title', 'checklist', 'prompt', 'buttons'])),
                ilLearningPageAssistantDocuments::forOwner(0)),
            'base' => $base,
            'choices' => self::documentChoices($owner),
            'levels' => ilLearningPageAssistantPlugin::levels(),
            'design' => ilLearningPageAssistantPlugin::learningPageGuidelines(ilLearningPageAssistantPlugin::settings()),
            'levelPrompt' => ilLearningPageAssistantPlugin::prompt('level_prompt'),
        ];
    }

    /** For each button the named prompts of the school that can be chosen there; own prompts have no button. */
    private static function documentChoices(int $owner): array
    {
        $choices = [];
        foreach (ilLearningPageAssistantDocuments::BUTTONS as $button) {
            $choices[$button] = array_map(static fn(array $item): array => ['id' => $item['id'], 'scope' => 'school', 'title' => $item['title']],
                ilLearningPageAssistantDocuments::forButton(0, $button));
        }
        return $choices;
    }

    /** The teacher's own prompts for "Individuell optimieren". */
    private static function ownPrompts(int $owner): array
    {
        return array_map(static fn(array $item): array => ['id' => $item['id'], 'title' => $item['title']],
            ilLearningPageAssistantDocuments::forOwner($owner));
    }

    private static function documentChoicesSafe(int $owner): array
    {
        try {
            self::migrateOwnPrompt($owner);
            return self::documentChoices($owner);
        } catch (Throwable) {
            return [];
        }
    }

    private static function ownPromptsSafe(int $owner): array
    {
        try {
            return self::ownPrompts($owner);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Personal texts of earlier versions become own prompts: the personal prompt (title: language variable
     * own_prompt_default_title) and the additions to the prompts of the buttons (title: own_prompt_addition_title
     * with the name of the button).
     */
    private static function migrateOwnPrompt(int $owner): void
    {
        global $DIC;
        if (!ilLearningPageAssistantDocuments::available()) {
            return;
        }
        $earlier = [self::OWN_PROMPT => ilLearningPageAssistantPlugin::text('own_prompt_default_title')];
        foreach (self::PERSONAL_BASE_BUTTONS as $button) {
            $earlier[ilLearningPageAssistantPromptSeed::PERSONAL_ADDITIONS_PREF . $button] = ilLearningPageAssistantPlugin::text('own_prompt_addition_title',
                ilLearningPageAssistantPlugin::text('ws_perspective_' . $button));
        }
        foreach ($earlier as $preference => $title) {
            $text = trim((string) $DIC->user()->getPref($preference));
            if ($text === '') {
                continue;
            }
            try {
                ilLearningPageAssistantDocuments::add($owner, $title, '', '', '', $text, 0, []);
                $DIC->user()->writePref($preference, '');
            } catch (Throwable) {
                // The text stays stored and is moved next time.
            }
        }
    }

    private const HISTORY = 'xlpa_history';

    /**
     * Remembers the page as it was before a save in this workspace, so that the teacher can take back the last or
     * all changes until the workspace is closed. Returns the number of saves that can be taken back.
     */
    private function rememberSave(array $body, string $before): int
    {
        $editor = is_string($body['editorId'] ?? null) && preg_match('/^[a-f0-9]{16}$/D', $body['editorId']) ? $body['editorId'] : null;
        if ($editor === null) {
            return 0;
        }
        $history = ilSession::get(self::HISTORY);
        $history = is_array($history) ? $history : [];
        $entry = $history[$editor] ?? ['target' => $body['target'], 'pageId' => $body['pageId'], 'stack' => []];
        if ($entry['target'] !== $body['target'] || $entry['pageId'] !== $body['pageId']) {
            return 0;
        }
        $entry['stack'][] = ['xml' => $before, 'after' => self::pageVersion($body['pageId'])];
        // The state at opening is always kept; in between, only the last saves.
        if (count($entry['stack']) > 10) {
            array_splice($entry['stack'], 1, 1);
        }
        unset($history[$editor]);
        $history[$editor] = $entry;
        $history = array_slice($history, -3, null, true);
        ilSession::set(self::HISTORY, $history);
        return count($entry['stack']);
    }

    /** The same fingerprint of the stored page XML that the saved-page snapshot uses as version. */
    private static function pageVersion(int $pageId): string
    {
        return hash('sha256', (new ilLMPage($pageId))->getXMLContent());
    }

    /** Takes back the last save or all saves of this workspace, unless the page was changed elsewhere meanwhile. */
    private function historyUndo(array $body): never
    {
        $editor = is_string($body['editorId'] ?? null) ? $body['editorId'] : '';
        $history = ilSession::get(self::HISTORY);
        $entry = is_array($history) ? ($history[$editor] ?? null) : null;
        if (!is_array($entry) || !$entry['stack'] || $entry['target'] !== ($body['target'] ?? null) || $entry['pageId'] !== ($body['pageId'] ?? null)
            || !ilLearningPageAssistantLearningModule::canAppendPages($entry['target'])) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('ws_history_empty')]);
        }
        if (self::pageVersion($entry['pageId']) !== end($entry['stack'])['after']) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('ws_history_changed')]);
        }
        $all = ($body['mode'] ?? '') === 'all';
        $restore = $all ? $entry['stack'][0] : array_pop($entry['stack']);
        if ($all) {
            $entry['stack'] = [];
        }
        $page = new ilLMPage($entry['pageId']);
        $page->setXMLContent($restore['xml']);
        if ($page->update() !== true) {
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('saved_page_save_failed')]);
        }
        if ($entry['stack']) {
            // The restored state is the result of the save before; later checks compare against it.
            $entry['stack'][count($entry['stack']) - 1]['after'] = self::pageVersion($entry['pageId']);
        }
        $history[$editor] = $entry;
        ilSession::set(self::HISTORY, $history);
        ilSession::clear(self::OPTIMIZE_DRAFT);
        $this->respond(200, ['restored' => true, 'history' => count($entry['stack'])]);
    }

    private static function savedRevisionResult(mixed $result, array $candidates, array $removable, array $types, array $blocks, array $restylable = []): array
    {
        $result = is_array($result) ? $result : [];
        $question = is_string($result['question'] ?? null) ? trim($result['question']) : '';
        $answer = is_string($result['answer'] ?? null) ? trim($result['answer']) : '';
        if ($answer === '' && is_string($result['reply'] ?? null)) {
            $answer = trim($result['reply']);
        }
        // A proposal with changes is shown as a draft anyway; an added question must not discard the changes.
        if ($question !== '' && (!empty($result['edits']) || !empty($result['inserts']))) {
            $answer = trim($answer === $question ? $answer : $answer . ' ' . $question);
            $question = '';
        }
        $operation = is_string($result['operation'] ?? null)
            && isset(ilLearningPageAssistantEditorCatalog::operations()[$result['operation']]) ? $result['operation'] : null;
        $steps = [];
        foreach (array_slice(is_array($result['steps'] ?? null) ? $result['steps'] : [], 0, 8) as $step) {
            $kind = $step['operation'] ?? null;
            if (!is_string($kind) || !isset(ilLearningPageAssistantEditorCatalog::operations()[$kind])) {
                continue;
            }
            $target = $kind === 'native_insert' && is_string($step['element'] ?? null) ? ($types[$step['element']] ?? null) : null;
            $steps[] = [
                'operation' => $kind === 'native_insert' && $target === null ? 'native_editor' : $kind,
                'element' => $target,
                'answer' => is_string($step['answer'] ?? null) ? mb_substr(trim($step['answer']), 0, 800) : '',
            ];
        }
        $element = $operation === 'native_insert' && is_string($result['element'] ?? null) ? ($types[$result['element']] ?? null) : null;
        if ($operation === 'native_insert' && $element === null) {
            $operation = 'native_editor';
        }
        $edits = [];
        $hasTextStep = in_array('text', array_column($steps, 'operation'), true);
        $headings = [];
        $requestedSplits = [];
        foreach (is_array($result['edits'] ?? null) ? $result['edits'] : [] as $edit) {
            if (is_array($edit) && is_string($edit['id'] ?? null) && is_array($edit['parts'] ?? null)) {
                $requestedSplits[$edit['id']] = $edit['parts'];
            }
        }
        $splits = [];
        foreach ($question === '' ? ilLearningPageAssistantSavedPage::validSplits($requestedSplits, $blocks) : [] as $index => $parts) {
            $splits['0:' . $index] = $parts;
        }
        // Edits are a draft the teacher reviews; whatever editor operation the model also names, they are applied.
        if ($question === '') {
            foreach (is_array($result['edits'] ?? null) ? $result['edits'] : [] as $edit) {
                $id = $edit['id'] ?? null;
                if (is_string($id) && isset($splits[$id])) {
                    continue;
                }
                $replacement = $edit['text'] ?? null;
                if (is_string($replacement)) {
                    $replacement = ilLearningPageAssistantLearningModule::normalizeLineBreaks($replacement);
                }
                if (is_string($id) && isset($candidates[$id])
                    && (self::validAiReplacement($replacement, $candidates[$id]) || ($replacement === '' && ilLearningPageAssistantSavedPage::deletable($blocks, (int) substr($id, 2))))) {
                    $normalized = trim($replacement);
                    $level = $edit['heading'] ?? null;
                    if (isset($removable[$id]) && in_array($level, [1, 2, 3], true) && self::validAiReplacement($normalized, true)) {
                        $headings[$id] = $level;
                    } elseif (isset($restylable[$id]) && $normalized !== ''
                        && (in_array($edit['style'] ?? null, ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS, true)
                            || (($edit['style'] ?? null) === 'Standard' && ($blocks[(int) substr($id, 2)]['block'] ?? '') !== ''))
                        && ($edit['style'] ?? null) !== ($blocks[(int) substr($id, 2)]['block'] ?? '')) {
                        $headings[$id] = $edit['style'];
                    }
                    if ($normalized !== ($blocks[(int) substr($id, 2)]['text'] ?? null)) {
                        $edits[$id] = $normalized;
                    }
                }
            }
        }
        // New blocks such as accordions are applied by the plugin itself, whatever editor operation the model names.
        $inserts = $question === '' ? ilLearningPageAssistantSavedPage::validInserts($result['inserts'] ?? null, $blocks) : [];
        return [
            'reply' => mb_substr($question !== '' ? $question : $answer, 0, 1500),
            'needsClarification' => $question !== '',
            'edits' => (object) $edits,
            'headings' => (object) $headings,
            'inserts' => $inserts,
            'splits' => (object) $splits,
            'operation' => $question === '' ? $operation : null,
            'element' => $element,
            'steps' => $question === '' ? $steps : [],
        ];
    }

    /**
     * The PDF cleanup must not add text. Short inserts such as "(Karte)" or a repeated "(Abb. 2)" that are not
     * a paragraph of the extracted source, and paragraphs made mostly of words absent from the source, are dropped.
     */
    private static function isAddedPdfText(string $text, array $sourceBlocks): bool
    {
        $normalize = static fn(string $value): string => trim(preg_replace('/\s+/u', ' ', mb_strtolower($value)) ?? '');
        static $cache = [];
        $key = md5(serialize(array_column($sourceBlocks, 'text')));
        if (!isset($cache[$key])) {
            $paragraphs = [];
            $words = [];
            foreach ($sourceBlocks as $block) {
                $value = $normalize((string) $block['text']);
                $paragraphs[$value] = true;
                foreach (preg_split('/[^\p{L}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                    $words[$word] = true;
                }
            }
            $cache = [$key => [$paragraphs, $words]];
        }
        [$paragraphs, $words] = $cache[$key];
        $value = $normalize($text);
        $tokens = array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            static fn(string $word): bool => mb_strlen($word) >= 2
        ));
        if (count($tokens) <= 4) {
            foreach (array_keys($paragraphs) as $paragraph) {
                if ($paragraph === $value || str_starts_with((string) $paragraph, $value) || str_ends_with((string) $paragraph, $value)) {
                    return false;
                }
            }
            return true;
        }
        $unknown = count(array_filter($tokens, static fn(string $word): bool => !isset($words[$word])));
        return $unknown / count($tokens) > 0.35;
    }

    /**
     * Builds the page from the AI proposal. Small deviations are repaired instead of discarding the whole proposal:
     * uneven table rows are padded, unknown block types become paragraphs, deeper headings become level 3,
     * unknown or repeated image references are dropped and images the proposal forgot are kept at the end.
     */
    private static function rebuiltWordDraft(mixed $result, array $expectedImages = [], bool $pdfCleanup = false, array $sourceBlocks = []): ?array
    {
        if (!is_array($result) || !is_array($result['blocks'] ?? null) || !$result['blocks']) {
            return null;
        }
        $blocks = [];
        $usedImages = [];
        foreach (array_slice($result['blocks'], 0, 200) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $imageIds = [];
            foreach (is_array($item['imageIds'] ?? null) ? $item['imageIds'] : [] as $id) {
                if (is_string($id) && in_array($id, $expectedImages, true) && !isset($usedImages[$id])) {
                    $imageIds[] = $id;
                    $usedImages[$id] = true;
                }
            }
            $type = is_string($item['type'] ?? null) ? $item['type'] : 'paragraph';
            $rawText = $item['text'] ?? '';
            if (is_array($rawText)) {
                $rawText = implode("\n", array_filter($rawText, 'is_string'));
            }
            if ((!is_string($rawText) || trim($rawText) === '') && is_array($item['items'] ?? null)) {
                $rawText = implode("\n", array_map(static fn($entry): string => '• ' . (is_string($entry) ? $entry : ''), $item['items']));
            }
            $rawText = is_string($rawText) ? $rawText : '';
            if ($type === 'table' && is_array($item['rows'] ?? null) && $item['rows']) {
                $rows = [];
                foreach (array_slice(array_values($item['rows']), 0, 100) as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $cells = [];
                    foreach (array_slice(array_values($row), 0, 12) as $cell) {
                        $cell = is_scalar($cell) ? trim((string) $cell) : '';
                        $cells[] = self::validAiReplacement($cell, false) ? $cell : '';
                    }
                    $rows[] = $cells;
                }
                $width = $rows ? max(array_map('count', $rows)) : 0;
                if (count($rows) >= 1 && $width >= 2) {
                    $rows = array_map(static fn(array $cells): array => array_pad($cells, $width, ''), $rows);
                    $blocks[] = ['text' => implode("\n", array_map(static fn(array $cells): string => implode(' | ', $cells), $rows)),
                        'heading' => 0, 'rows' => $rows, 'headerRows' => 0, 'imageIds' => $imageIds];
                    continue;
                }
                // A table with a single column is ordinary text.
                $rawText = implode("\n", array_filter(array_merge(...($rows ?: [[]])), 'strlen'));
                $type = 'paragraph';
            }
            $text = trim($rawText);
            if ($text === '' || !self::validAiReplacement($text, false)) {
                if ($imageIds) {
                    $blocks[] = ['text' => '', 'heading' => 0, 'callout' => '', 'imageIds' => $imageIds];
                }
                continue;
            }
            $level = is_numeric($item['level'] ?? null) ? max(1, min(3, (int) $item['level'])) : 2;
            if ($type === 'heading' && !self::validAiReplacement($text, true)) {
                $type = 'paragraph';
            }
            $style = $item['style'] ?? null;
            $styles = ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS;
            $styles[] = 'Block';
            if ($type === 'callout' && !in_array($style, $styles, true)) {
                $type = 'paragraph';
            }
            if (!in_array($type, ['heading', 'callout'], true)) {
                $type = 'paragraph';
            }
            if ($pdfCleanup && $type !== 'heading') {
                $text = ilLearningPageAssistantPdf::joinWrappedLines(ilLearningPageAssistantLearningModule::normalizeLineBreaks($text));
                if ($sourceBlocks && self::isAddedPdfText($text, $sourceBlocks)) {
                    if ($imageIds) {
                        $blocks[] = ['text' => '', 'heading' => 0, 'callout' => '', 'imageIds' => $imageIds];
                    }
                    continue;
                }
            }
            $blocks[] = [
                'text' => $text, 'heading' => $type === 'heading' ? $level : 0,
                'callout' => $type === 'callout' ? $style : '',
                'imageIds' => $imageIds,
            ];
        }
        // Import balance: whatever the cleanup dropped from the read document is put back.
        $restored = [];
        if ($sourceBlocks) {
            [$blocks, $restored] = ilLearningPageAssistantOptimizer::importGaps($sourceBlocks, $blocks);
        }
        // The import marked the solution text of a solution sheet; what the cleanup kept of it stays marked.
        $norm = static fn(string $text): string => mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $text) ?? '');
        $solutionText = implode('|', array_map(static fn(array $block): string => $norm((string) $block['text']),
            array_filter($sourceBlocks, static fn(array $block): bool => !empty($block['solution']))));
        $taskText = implode('|', array_map(static fn(array $block): string => $norm((string) $block['text']),
            array_filter($sourceBlocks, static fn(array $block): bool => empty($block['solution']))));
        if ($solutionText !== '') {
            foreach ($blocks as &$block) {
                $key = $norm((string) $block['text']);
                if ($key !== '' && !isset($block['rows']) && $block['heading'] === 0
                    && str_contains($solutionText, $key) && !str_contains($taskText, $key)) {
                    $block['solution'] = true;
                    $block['callout'] = '';
                }
            }
            unset($block);
        }
        // The cleanup keeps the order of the source: text the model moved ("Dabei ist …" above "Ausgangslage:") goes back.
        // Only text found in the source takes part; headings, tables, pictures and added text keep their places.
        if ($sourceBlocks) {
            $sourceKeys = array_map(static fn(array $block): string => $norm((string) $block['text']), $sourceBlocks);
            $origin = [];
            foreach ($blocks as $index => $block) {
                $key = $norm((string) $block['text']);
                if ($key === '' || isset($block['rows']) || $block['heading'] > 0 || $block['imageIds']) {
                    continue;
                }
                // A short line ("Ausgangslage:") counts only where the source has exactly it.
                foreach ($sourceKeys as $sourceIndex => $sourceKey) {
                    if ($sourceKey !== '' && ($sourceKey === $key || (mb_strlen($key) >= 12 && (str_contains($sourceKey, $key)
                        || (mb_strlen($sourceKey) >= 12 && str_contains($key, $sourceKey)))))) {
                        $origin[$index] = $sourceIndex * 1000 + (int) mb_strpos($sourceKey, mb_substr($key, 0, 40));
                        break;
                    }
                }
            }
            $slots = array_keys($origin);
            $sorted = $origin;
            asort($sorted, SORT_NUMERIC);
            if (array_keys($sorted) !== $slots) {
                $moved = array_map(static fn(int $index): array => $blocks[$index], array_keys($sorted));
                foreach ($slots as $position => $slot) {
                    $blocks[$slot] = $moved[$position];
                }
            }
        }
        // An answer line with a tick box ("[ ] Betriebe mit mehr als 20") that the PDF broke over several short
        // paragraphs is joined again: the short pieces after it are the rest of its line.
        $joined = [];
        $continued = false;
        foreach ($blocks as $block) {
            $previous = $joined ? $joined[array_key_last($joined)] : null;
            // The start of a table's first cell that the PDF set apart as a short line ("To elect a representative" +
            // "you must …") goes back into the cell.
            if ($previous !== null && isset($block['rows'][0][0]) && !isset($previous['rows']) && $previous['heading'] === 0
                && !$previous['imageIds'] && preg_match_all('/\S+/u', trim((string) $previous['text'])) <= 6
                && !preg_match('/[.!?:]$/u', trim((string) $previous['text'])) && preg_match('/^\p{Ll}/u', trim((string) $block['rows'][0][0]))) {
                $block['rows'][0][0] = trim((string) $previous['text']) . ' ' . trim((string) $block['rows'][0][0]);
                array_pop($joined);
            }
            $text = trim((string) $block['text']);
            $lastLine = ltrim((string) strrchr("\n" . ($previous['text'] ?? ''), "\n"));
            // A sentence the PDF broke into two paragraphs (a hanging indent: "§ 5 …: Der Ausschuss ist … vom" +
            // "Vorstand rechtzeitig …") is joined again: the first part stops in the middle of a sentence.
            $before = trim((string) ($previous['text'] ?? ''));
            if ($previous !== null && $pdfCleanup && !isset($block['rows']) && !isset($previous['rows']) && $block['heading'] === 0
                && $previous['heading'] === 0 && !$block['imageIds'] && !$previous['imageIds'] && $text !== '' && $before !== ''
                && ($previous['callout'] ?? '') === ($block['callout'] ?? '') && empty($previous['solution']) === empty($block['solution'])
                && !preg_match('/[.!?:;…“"»)]$/u', $before) && !preg_match('/^\h*(?:[•▪◦–*-]|\[\h?\]|☐|□|§|[a-z]\)|\d{1,2}[.)])\h?/u', $text)
                // A short title before a lower-case line ("Ein neuer Anfang" + "von …") is not a broken sentence.
                && (preg_match('/(?:\s\p{Ll}[\p{Ll}-]*|\p{Ll}-)$/u', $before) || (preg_match('/^\p{Ll}/u', $text) && preg_match_all('/\S+/u', $before) >= 6))) {
                $joined[array_key_last($joined)]['text'] = preg_match('/\p{Ll}-$/u', $before) && preg_match('/^\p{Ll}/u', $text)
                    ? mb_substr($before, 0, -1) . $text : $before . ' ' . $text;
                $continued = false;
                continue;
            }
            // Only a line broken off short gets its rest, and only once.
            if ($previous !== null && !$continued && !isset($block['rows']) && !isset($previous['rows']) && $block['heading'] === 0 && $previous['heading'] === 0
                && empty($previous['solution']) === empty($block['solution'])
                && !$block['imageIds'] && $text !== '' && preg_match_all('/\S+/u', $text) <= 8
                && preg_match('/^\h*(?:\[\h?\]|☐|□)\h/u', $lastLine)
                && !preg_match('/^\h*(?:\[\h?\]|☐|□|[a-z]\)|\d{1,2}[.)])\h/u', $text)
                && !preg_match('/[.!?:]$/u', trim($previous['text']))) {
                // A word hyphenated at the break ("gel-" + "tenden") is joined without the hyphen.
                $joined[array_key_last($joined)]['text'] = preg_match('/\p{Ll}-$/u', rtrim($previous['text'])) && preg_match('/^\p{Ll}/u', $text)
                    ? mb_substr(rtrim($previous['text']), 0, -1) . $text
                    : rtrim($previous['text']) . ' ' . $text;
                $continued = true;
                continue;
            }
            $continued = false;
            $joined[] = $block;
        }
        $blocks = $joined;
        // A table the model also wrote as text lines ("Nr. Merkmal | Ergebnis" …) is there only once.
        $tableHeads = [];
        foreach ($blocks as $block) {
            if (isset($block['rows'][0])) {
                $tableHeads[] = $norm(implode(' ', $block['rows'][0]));
            }
        }
        $blocks = array_values(array_filter($blocks, static function (array $block) use ($tableHeads, $norm): bool {
            if (isset($block['rows']) || $block['heading'] > 0 || !str_contains((string) $block['text'], '|')) {
                return true;
            }
            $text = (string) $block['text'];
            if (substr_count($text, '|') < 2) {
                return true;
            }
            $key = $norm(str_replace('|', ' ', $text));
            foreach ($tableHeads as $head) {
                if ($head !== '' && str_starts_with($key, $head)) {
                    return false;
                }
            }
            return true;
        }));
        // A first row of short labels is the header row, whether or not the model marked it.
        foreach ($blocks as &$block) {
            if (isset($block['rows']) && (int) ($block['headerRows'] ?? 0) === 0 && ilLearningPageAssistantLearningModule::looksLikeHeaderRow($block['rows'])) {
                $block['headerRows'] = 1;
            }
        }
        unset($block);
        // Images that the proposal names as dropped by the rules (e.g. a logo, field "entfallen") stay out; images it
        // left out without a word are kept at the end instead of being lost.
        $dropped = array_values(array_intersect(array_unique($expectedImages),
            array_filter(is_array($result['entfallen'] ?? null) ? $result['entfallen'] : [], 'is_string'), array_diff($expectedImages, array_keys($usedImages))));
        $missing = array_values(array_diff(array_unique($expectedImages), array_keys($usedImages), $dropped));
        if ($missing) {
            $blocks[] = ['text' => '', 'heading' => 0, 'callout' => '', 'imageIds' => $missing];
        }
        if (!array_filter($blocks, static fn(array $block): bool => $block['text'] !== '')) {
            return null;
        }
        $title = is_string($result['title'] ?? null) && self::validAiReplacement(trim($result['title']), true)
            && !ilLearningPageAssistantOptimizer::printLabel(trim($result['title']))
            ? trim($result['title'])
            : (array_values(array_filter($blocks, static fn(array $block): bool => $block['heading'] > 0))[0]['text'] ?? ilLearningPageAssistantPlugin::pageText('page_fallback_title'));
        return ['title' => $title, 'text' => implode("\n", array_column($blocks, 'text')), 'blocks' => $blocks, 'restored' => $restored,
            'droppedImages' => count($dropped)];
    }

    private function applyWordFormatting(array $drafts, mixed $callouts, mixed $edits, mixed $hints, bool $allowRemoval = false): array
    {
        if (!is_array($callouts) || count($callouts) > 1500) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('block_selection_invalid')]);
        }
        foreach ($callouts as $key => $style) {
            if (!is_string($key) || !preg_match('/^(\d+):(\d+)$/D', $key, $indices)
                || ($style !== '' && !in_array($style, [...array_keys(ilLearningPageAssistantLearningModule::CALLOUT_STYLES),
                    ...ilLearningPageAssistantLearningModule::HEADING_STYLES], true))) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('block_selection_invalid')]);
            }
            $pageIndex = (int) $indices[1];
            $blockIndex = (int) $indices[2];
            $block = $drafts[$pageIndex]['blocks'][$blockIndex] ?? null;
            if ($block === null || $block['heading'] !== 0 || isset($block['rows'])) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('selected_text_unavailable')]);
            }
            $drafts[$pageIndex]['blocks'][$blockIndex]['callout'] = $style;
        }
        if (!is_array($edits) || count($edits) > 1500) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('text_edits_invalid')]);
        }
        foreach ($edits as $key => $text) {
            if (!is_string($key) || !preg_match('/^(\d+):(\d+)$/D', $key, $indices)
                || !is_string($text) || (!$allowRemoval && trim($text) === '') || strlen($text) > 12000
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('edited_paragraph_invalid')]);
            }
            $pageIndex = (int) $indices[1];
            $blockIndex = (int) $indices[2];
            $block = $drafts[$pageIndex]['blocks'][$blockIndex] ?? null;
            if ($block === null || isset($block['rows'])
                || (trim($text) === '' && !ilLearningPageAssistantSavedPage::deletable($drafts[$pageIndex]['blocks'], $blockIndex))) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('edited_paragraph_unavailable')]);
            }
            $drafts[$pageIndex]['blocks'][$blockIndex]['text'] = trim($text);
        }
        if ($allowRemoval && !array_filter(array_column($drafts[0]['blocks'], 'text'), static fn(string $text): bool => $text !== '')) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('saved_page_invalid_edit')]);
        }
        if (!is_array($hints) || count($hints) > 1500) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('hint_blocks_invalid')]);
        }
        foreach ($hints as $key => $hint) {
            $text = is_array($hint) ? ($hint['text'] ?? null) : $hint;
            $style = is_array($hint) ? ($hint['style'] ?? null) : 'Information';
            if (!is_string($key) || !preg_match('/^(\d+):(\d+)$/D', $key, $indices)
                || !is_string($style) || !isset(ilLearningPageAssistantLearningModule::CALLOUT_STYLES[$style])
                || !self::validAiReplacement($text, false)) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('hint_text_invalid')]);
            }
            $pageIndex = (int) $indices[1];
            $blockIndex = (int) $indices[2];
            $block = $drafts[$pageIndex]['blocks'][$blockIndex] ?? null;
            if ($block === null) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('hint_target_invalid')]);
            }
            $drafts[$pageIndex]['blocks'][$blockIndex]['hintAfter'] = ['text' => trim($text), 'style' => $style];
        }
        return $drafts;
    }

    private function importWord(mixed $token, mixed $layout, mixed $callouts, mixed $edits, mixed $hints, mixed $title): never
    {
        global $DIC;

        $drafts = $this->applyWordFormatting($this->wordDrafts($token, $layout), $callouts, $edits, $hints);
        if ($title !== null) {
            if (!is_string($title) || trim($title) === '' || mb_strlen(trim($title)) > 120
                || preg_match('/[\x00-\x1F]|\R/u', $title)) {
                $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('page_title_length_invalid')]);
            }
            $drafts[0]['title'] = trim($title);
        }
        $pending = ilSession::get('xlpa_word_draft');
        try {
            $pages = ilLearningPageAssistantLearningModule::appendPages(
                $pending['target'], $drafts, $pending['draft']['media'] ?? [], $pending['anchorId'] ?? 0
            );
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('Learning Page Assistant: page save failed: ' . $error::class
                . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('import_save_failed')]);
        }
        ilSession::set('xlpa_word_draft', null);
        $this->respond(201, ['pages' => $pages]);
    }

    /**
     * The assistant's own workspace: chat on the left, the learner view of the page on the right.
     * It is a plugin page, so ILIAS itself stays unchanged.
     */
    private function workspace(array $query): never
    {
        global $DIC;

        $refId = (int) filter_var($query['ref_id'] ?? null, FILTER_VALIDATE_INT);
        $pageId = (int) filter_var($query['page_id'] ?? null, FILTER_VALIDATE_INT);
        $valid = ilLearningPageAssistantLearningModule::canAppendPages($refId) && $pageId > 0
            && ilLMObject::_lookupContObjID($pageId) === ilObject::_lookupObjId($refId)
            && ilLMObject::_lookupType($pageId) === 'pg';
        if ($valid) {
            ilLearningPageAssistantLearningModule::ensurePageObject($refId, $pageId);
        }
        if (!$valid) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo ilLearningPageAssistantPlugin::text('saved_page_unavailable');
            exit;
        }
        $xml = (new ilLMPage($pageId))->getXMLContent();
        $empty = !preg_match('/<(?:Paragraph|MediaObject|Table|Section|Tabs|Question|Plugged)\b/', $xml);
        $ctrl = $DIC->ctrl();
        $endpoint = $ctrl->getLinkTargetByClass(['ilUIPluginRouterGUI', self::class]);
        $root = rtrim(ILIAS_HTTP_PATH, '/');
        $assets = ilLearningPageAssistantPlugin::assetsUrl();
        $version = static fn(string $file): string => $assets . $file . '?v=' . filemtime(dirname(__DIR__) . '/assets/' . $file);
        $styleId = $DIC->contentStyle()->domain()->styleForRefId($refId)->getEffectiveStyleId();
        $styles = [];
        foreach ([
            static fn(): string => ilUtil::getStyleSheetLocation(),
            static fn(): string => ilObjStyleSheet::getContentStylePath($styleId),
            static fn(): string => ilObjStyleSheet::getSyntaxStylePath(),
        ] as $style) {
            try {
                $path = $style();
                if ($path !== '') {
                    $styles[] = $path;
                }
            } catch (Throwable) {
                // A missing stylesheet only affects the look of the preview.
            }
        }
        $styles = array_map(static fn(string $path): string => preg_match('~^https?://~', $path)
            ? $path : $root . '/' . ltrim(preg_replace('~^\./~', '', $path), '/'), $styles);
        if (ilLearningPageAssistantPlugin::settings()->get('frame_media', '1') === '1') {
            // The preview shows the frames that learners will see.
            $styles[] = $assets . 'frames.css?v='
                . filemtime(dirname(__DIR__) . '/assets/frames.css');
        }
        // Texts of the prompt set among them (the default requests) that the user's language lacks are translated in
        // one go, not one request each.
        ilLearningPageAssistantPromptStore::ensure(array_values(array_filter(ilLearningPageAssistantPlugin::WORKSPACE_TEXTS,
            ilLearningPageAssistantPlugin::isContentKey(...))));
        $labels = [];
        foreach (ilLearningPageAssistantPlugin::WORKSPACE_TEXTS as $key) {
            $labels[$key] = ilLearningPageAssistantPlugin::text($key);
        }
        // The import names the pattern page the administration chose (or those the AI picks from, or none).
        $patternTitles = array_map(static fn(string $title): string => ilLearningPageAssistantPlugin::text('ws_import_pattern_name', $title),
            ilLearningPageAssistantPattern::activeTitles());
        $labels['ws_import_prompt_info'] = match (true) {
            $patternTitles === [] => ilLearningPageAssistantPlugin::text('ws_import_prompt_info_none'),
            count($patternTitles) === 1 => ilLearningPageAssistantPlugin::text('ws_import_prompt_info', $patternTitles[0]),
            default => ilLearningPageAssistantPlugin::text('ws_import_prompt_info_auto', implode(', ', $patternTitles)),
        };
        $pageTitle = (new ilLMPageObject(new ilObjLearningModule($refId, true), $pageId))->getTitle();
        $editUrl = $root . '/ilias.php?' . http_build_query(['baseClass' => 'ilLMEditorGUI', 'ref_id' => $refId, 'obj_id' => $pageId, 'to_page' => 1]);
        $config = [
            'endpoint' => $endpoint, 'csrf' => self::csrfToken(), 'refId' => $refId, 'pageId' => $pageId,
            // State of the AI connection for the top bar: green, or red with the reason of the last refusal.
            'aiStatus' => self::aiStatus(),
            // The stored target level of the page (see ilLearningPageAssistantPageLevel).
            'pageLevel' => $pageId > 0 ? ilLearningPageAssistantPageLevel::get((int) $pageId) : null,
            // Only an imported page can go back to its import version (null for pages made by hand).
            'importOriginal' => $pageId > 0 ? ilLearningPageAssistantPageLevel::importState((int) $pageId) : null,
            // The pattern page that shapes this page and the pattern pages the teacher can choose instead.
            'pagePattern' => $pageId > 0 ? self::patternState((int) $pageId) : null,
            'patterns' => ilLearningPageAssistantPattern::enabled() ? array_map(static fn(array $pattern): array
                => ['key' => $pattern['key'], 'title' => $pattern['title']], ilLearningPageAssistantPattern::all()) : [],
            // The page plans (kinds of sheets) the teacher can switch this page to.
            'pagePlans' => array_map(static fn(array $plan): array => ['key' => $plan['key'], 'title' => $plan['title']],
                ilLearningPageAssistantPagePlans::all()),
            // "Musterseite anwenden" and "Fehlende Infos ergänzen": the named school prompts they run (0 if missing), and whether
            // the template was already applied to this page (a saved step with the first of them).
            'templateEntries' => ['apply' => ilLearningPageAssistantDocuments::worksheetPatternEntry(),
                'fill' => ilLearningPageAssistantDocuments::worksheetFillEntry()],
            'templateState' => $pageId > 0 ? self::templateState((int) $pageId) : self::TEMPLATE_NONE,
            // The names of the levels the chat offers for choosing (the descriptions stay on the server).
            'levels' => array_map(static fn(array $level): array => ['name' => $level['name']], ilLearningPageAssistantPlugin::levels()),
            'editorId' => bin2hex(random_bytes(8)),
            'documents' => self::documentChoicesSafe($DIC->user()->getId()),
            // The checks of the button "Check", grouped by category (see ilLearningPageAssistantChecks::offered()).
            'checks' => ilLearningPageAssistantChecks::offered(), 'packages' => ilLearningPageAssistantChecks::packages(),
            'empty' => $empty, 'pageTitle' => $pageTitle, 'moduleTitle' => ilObject::_lookupTitle(ilObject::_lookupObjId($refId)),
            'editUrl' => $editUrl, 'styles' => $styles, 'labels' => $labels,
            'links' => self::moduleLinks($root, $refId, $pageId),
            'ownPrompts' => self::ownPromptsSafe($DIC->user()->getId()),
            'learnerChat' => ilLearningPageAssistantPlugin::settings()->get('learner_chat_enabled', '0') === '1',
            // The content style for the worksheet pattern page: choices, personal choice and that of this module.
            'contentStyle' => self::contentStyleSafe($refId),
            // Whether the chat offers a rating of each result (run history of the administration).
            'trace' => ilLearningPageAssistantTrace::enabled(),
        ];
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        // The workspace is a page of ILIAS like any other: main bar, meta bar, title and breadcrumbs come from ILIAS.
        $tpl = $DIC->ui()->mainTemplate();
        $tpl->loadStandardTemplate();
        $tpl->setTitle(ilLearningPageAssistantPlugin::text('tool_name'));
        $tpl->setDescription(ilObject::_lookupTitle(ilObject::_lookupObjId($refId)) . ' › ' . $pageTitle);
        $tpl->setTitleIcon($assets . 'icon.svg');
        try {
            $DIC['ilLocator']->addRepositoryItems($refId);
            $tpl->setLocator();
        } catch (Throwable) {
            // Without breadcrumbs the workspace works all the same.
        }
        foreach ($styles as $href) {
            $tpl->addCss($href);
        }
        $tpl->addCss($version('workspace.css'));
        $tpl->setContent(strtr((string) file_get_contents(dirname(__DIR__) . '/templates/workspace.html'), [
            '{{JS}}' => $escape($version('workspace.js')),
            '{{ICON}}' => $escape($assets . 'icon.svg'),
            '{{CONFIG}}' => $escape(json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
        ]));
        $tpl->printToStdout();
        exit;
    }

    private function preferencesCommand(string $action, array $body): never
    {
        global $DIC;
        $userId = $DIC->user()->getId();
        if (!ilLearningPageAssistantPreferences::available()) {
            $this->respond(503, ['error' => ilLearningPageAssistantPlugin::text('prefs_unavailable')]);
        }
        $id = is_int($body['id'] ?? null) ? $body['id'] : 0;
        if ($action === 'prefs_add' && ilLearningPageAssistantPreferences::add($userId, $body['text'] ?? null, 'manual') === null) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('prefs_invalid')]);
        }
        if ($action === 'prefs_update' && !ilLearningPageAssistantPreferences::update($userId, $id, $body['text'] ?? null)) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('prefs_invalid')]);
        }
        if ($action === 'prefs_delete') {
            ilLearningPageAssistantPreferences::delete($userId, $id);
        }
        $this->respond(200, ['items' => ilLearningPageAssistantPreferences::all($userId)]);
    }

    /**
     * Chat for learners on a learning module page, if the administration has enabled it.
     */
    private function learnerChat(array $body): never
    {
        global $DIC;

        $refId = $body['refId'] ?? null;
        $pageId = $body['pageId'] ?? null;
        $question = $body['question'] ?? null;
        if (ilLearningPageAssistantPlugin::settings()->get('learner_chat_enabled', '0') !== '1') {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('learner_chat_disabled')]);
        }
        if (!is_int($refId) || !is_int($pageId) || !$DIC->access()->checkAccess('read', '', $refId)
            || ilObject::_lookupType($refId, true) !== 'lm'
            || ilLMObject::_lookupContObjID($pageId) !== ilObject::_lookupObjId($refId) || ilLMObject::_lookupType($pageId) !== 'pg') {
            $this->respond(403, ['error' => ilLearningPageAssistantPlugin::text('saved_page_unavailable')]);
        }
        if (!is_string($question) || trim($question) === '' || mb_strlen($question) > 1000) {
            $this->respond(400, ['error' => ilLearningPageAssistantPlugin::text('learner_chat_invalid')]);
        }
        $document = new DOMDocument();
        $xml = (new ilLMPage($pageId))->getXMLContent();
        $pageText = $xml !== '' && stripos($xml, '<!DOCTYPE') === false
            && $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            ? ilLearningPageAssistantSavedPage::searchContext($document, $question) : '';
        $conversation = [];
        foreach (array_slice(is_array($body['conversation'] ?? null) ? $body['conversation'] : [], -8) as $turn) {
            if (is_array($turn) && in_array($turn['role'] ?? '', ['user', 'assistant'], true) && is_string($turn['text'] ?? null)) {
                $conversation[] = ['rolle' => $turn['role'], 'text' => mb_substr($turn['text'], 0, 1500)];
            }
        }
        $text = $this->requestModel([
            '_phase' => 'learner_chat',
            'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 1500,
            'reasoning' => ['effort' => 'low'],
            'text' => ['format' => ['type' => 'json_object']],
            'instructions' => ilLearningPageAssistantChains::build('learner_chat'),
            'input' => json_encode(['seite' => ilLMObject::_lookupTitle($pageId), 'seitentext' => mb_strcut($pageText, 0, 16000),
                'gespraech' => $conversation, 'frage' => $question], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ], 35);
        $reply = json_decode($text, true)['reply'] ?? null;
        if (!is_string($reply) || trim($reply) === '') {
            $this->respond(502, ['error' => ilLearningPageAssistantPlugin::text('assistant_unavailable')]);
        }
        $this->respond(200, ['reply' => mb_substr(trim($reply), 0, 3000)]);
    }

    private function importIntoPage(array $body): never
    {
        global $DIC;

        $pending = ilSession::get('xlpa_word_draft');
        $token = $body['token'] ?? null;
        $pageId = $body['pageId'] ?? null;
        if (!is_array($pending) || !is_string($token) || !hash_equals($pending['token'], $token) || !is_int($pageId)
            || count($pending['draft']['single'] ?? []) !== 1) {
            $this->respond(409, ['error' => ilLearningPageAssistantPlugin::text('document_preview_expired')]);
        }
        $append = ($body['append'] ?? false) === true;
        // The page is written in the language of the document; a page that gets material appended keeps its own.
        $language = $append && ilLearningPageAssistantPageLevel::pageLanguage((int) $pageId) !== ''
            ? ilLearningPageAssistantPageLevel::pageLanguage((int) $pageId) : self::importLanguage($pending);
        ilLearningPageAssistantContentLanguage::use($language);
        ilLearningPageAssistantLearningModule::ensurePageObject((int) $pending['target'], (int) $pageId);
        $before = (new ilLMPage($pageId))->getXMLContent();
        try {
            ilLearningPageAssistantLearningModule::fillPage($pending['target'], $pageId,
                $pending['draft']['single'][0], $pending['draft']['media'] ?? [], $append);
        } catch (InvalidArgumentException $error) {
            $this->respond(409, ['error' => $error->getMessage()]);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('Learning Page Assistant: filling page failed: ' . $error::class
                . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
            $this->respond(500, ['error' => ilLearningPageAssistantPlugin::text('import_save_failed')]);
        }
        if ($language !== '') {
            ilLearningPageAssistantPageLevel::setPageLanguage((int) $pageId, $language);
        }
        // The page plan of the import, for the pattern page of later optimisations (a page that gets material appended keeps its own).
        if (!$append && is_string($pending['draft']['pagePlan'] ?? null)) {
            ilLearningPageAssistantPageLevel::setPagePlan($pageId, $pending['draft']['pagePlan'],
                (string) ($pending['draft']['pagePlanReason'] ?? ''),
                (string) ($pending['draft']['pagePlanSource'] ?? ilLearningPageAssistantPageLevel::PLAN_AI));
        }
        // The target level: the one the teacher chose in the chat, else the suggestion of the AI. Material appended to
        // a page keeps the level the page already has.
        $suggested = is_array($pending['draft']['level'] ?? null) ? $pending['draft']['level'] : null;
        $chosen = is_string($body['level'] ?? null) ? trim($body['level']) : '';
        if ($chosen !== '' && ilLearningPageAssistantPageLevel::known($chosen) && $chosen !== ($suggested['level'] ?? null)) {
            ilLearningPageAssistantPageLevel::set($pageId, $chosen, '', ilLearningPageAssistantPageLevel::SOURCE_TEACHER, $DIC->user()->getId());
        } elseif ($suggested !== null && !($append && ilLearningPageAssistantPageLevel::get($pageId) !== null)) {
            ilLearningPageAssistantPageLevel::set($pageId, $suggested['level'], $suggested['reason'],
                ilLearningPageAssistantPageLevel::SOURCE_AI, $DIC->user()->getId());
        }
        self::recordUpload($pageId, (string) ($pending['fileTitle'] ?? ''), $before, $append);
        ilSession::set('xlpa_word_draft', null);
        // Appending to a page can be taken back like every other save in the workspace.
        $history = $append ? $this->rememberSave(['target' => $pending['target'], 'pageId' => $pageId, 'editorId' => $body['editorId'] ?? null], $before) : 0;
        $this->respond(200, ['saved' => true, 'history' => $history,
            'visible' => self::makeVisible(['target' => $pending['target'], 'pageId' => $pageId])]);
    }

    /**
     * Records which upload put content on a page: the file name and the beginning of the first text it added, in the
     * order of the uploads. A new import (not appended) starts the list again. "Musterseite anwenden" passes the list
     * to the AI when a page is made of several uploads (see pageUploads()). Stored in the plugin settings per page.
     */
    private static function recordUpload(int $pageId, string $file, string $before, bool $append): void
    {
        try {
            // The top-level page contents before and after the import: the new ones are those behind the old count.
            $contents = static function (string $xml): array {
                $document = new DOMDocument();
                if (trim($xml) === '' || !$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                    return [];
                }
                return iterator_to_array((new DOMXPath($document))->query('/PageObject/PageContent'));
            };
            $old = $append ? count($contents($before)) : 0;
            $start = '';
            foreach (array_slice($contents((new ilLMPage($pageId))->getXMLContent()), $old) as $content) {
                $start = trim((string) preg_replace('/\s+/u', ' ', $content->textContent));
                if ($start !== '') {
                    break;
                }
            }
            $uploads = $append ? self::pageUploads($pageId) : [];
            $uploads[] = ['datei' => mb_substr($file, 0, 120), 'beginnt_mit' => mb_substr($start, 0, 120)];
            ilLearningPageAssistantPlugin::settings()->set('page_uploads_' . $pageId,
                (string) json_encode(array_slice($uploads, -10), JSON_UNESCAPED_UNICODE));
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::warning('Learning Page Assistant: upload list not recorded: ' . $error->getMessage());
        }
    }

    /** The uploads that put content on a page, in their order (see recordUpload()); empty for a page made by hand. */
    private static function pageUploads(int $pageId): array
    {
        $uploads = json_decode((string) ilLearningPageAssistantPlugin::settings()->get('page_uploads_' . $pageId, '[]'), true);
        return is_array($uploads) ? array_values(array_filter($uploads, 'is_array')) : [];
    }

    private function respond(int $status, array $data): never
    {
        $traceId = ilLearningPageAssistantTrace::finish($status, $data);
        if ($traceId !== null) {
            $data['traceId'] = $traceId;
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        exit;
    }
}
