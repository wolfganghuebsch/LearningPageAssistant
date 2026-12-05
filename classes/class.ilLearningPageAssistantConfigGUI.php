<?php

declare(strict_types=1);

require_once __DIR__ . '/class.ilLearningPageAssistantAiCatalog.php';
require_once __DIR__ . '/class.ilLearningPageAssistantDocuments.php';
require_once __DIR__ . '/class.ilLearningPageAssistantFeedback.php';
require_once __DIR__ . '/class.ilLearningPageAssistantPattern.php';
require_once __DIR__ . '/class.ilLearningPageAssistantContentStyle.php';
require_once __DIR__ . '/class.ilLearningPageAssistantSavedPage.php';

/**
 * @ilCtrl_IsCalledBy ilLearningPageAssistantConfigGUI: ilObjComponentSettingsGUI
 */
class ilLearningPageAssistantConfigGUI extends ilPluginConfigGUI
{
    /** Editable prompts, in the order of the workflow. */
    private const PROMPTS = [
        'content_language_prompt' => ['config_prompt_content_language', 5],
        'content_language_detection_prompt' => ['config_prompt_content_language_detection', 5],
        'chat_intent_prompt' => ['config_prompt_chat_intent', 7],
        'block_recognition_prompt' => ['config_prompt_block_recognition', 7],
        'accordion_question_rules_prompt' => ['config_prompt_accordion_question_rules', 5],
        'sample_page_application_prompt' => ['config_prompt_sample_page_application', 7],
        'sample_page_choice_prompt' => ['config_prompt_sample_page_choice', 7],
        'personal_preferences_scope_prompt' => ['config_prompt_personal_preferences_scope', 7],
        'school_guidelines_scope_prompt' => ['config_prompt_school_guidelines_scope', 7],
        'task_conversion_scope_prompt' => ['config_prompt_task_conversion_scope', 7],
        'image_question_context_prompt' => ['config_prompt_image_question_context', 7],
        'checklist_application_prompt' => ['config_prompt_checklist_application', 7],
        'named_school_prompt_scope_prompt' => ['config_prompt_named_school_prompt_scope', 7],
        'school_checklist_scope_prompt' => ['config_prompt_school_checklist_scope', 7],
        'import_response_format_prompt' => ['config_prompt_import_response_format', 7],
        'optimization_response_format_prompt' => ['config_prompt_optimization_response_format', 7],
        'apply_perspective_edits_prompt' => ['config_prompt_apply_perspective_edits', 7],
        'target_level_response_prompt' => ['config_prompt_target_level_response', 7],
        'revise_after_review_prompt' => ['config_prompt_revise_after_review', 7],
        'recognise_preferences_prompt' => ['config_prompt_recognise_preferences', 7],
        'review_new_questions_prompt' => ['config_prompt_review_new_questions', 7],
        'logic_review_truncation_prompt' => ['config_prompt_logic_review_truncation', 7],
        'fix_page_review_findings_prompt' => ['config_prompt_fix_page_review_findings', 7],
        'learner_chat_response_prompt' => ['config_prompt_learner_chat_response', 7],
        'page_audit_workflow_prompt' => ['config_prompt_page_audit_workflow', 7],
        'building_block_scope_prompt' => ['config_prompt_building_block_scope', 7],
        'didactic_level_prompt' => ['config_prompt_didactic_level', 7],
        'level_adapt_prompt' => ['config_prompt_level_adapt', 7],
        'graphic_dialog_prompt' => ['config_prompt_graphic_dialog', 7],
        'own_prompt_scope_prompt' => ['config_prompt_own_prompt_scope', 3],
        'request_feasibility_prompt' => ['config_prompt_request_feasibility', 5],
        'graphic_style_prompt' => ['config_prompt_graphic_style', 7],
        'graphic_check_prompt' => ['config_prompt_graphic_check', 7],
        'graphic_insert_prompt' => ['config_prompt_graphic_insert', 7],
        'polish_prompt' => ['config_prompt_polish', 7],
        'polish_original_prompt' => ['config_prompt_polish_original', 7],
        'polish_consistency_prompt' => ['config_prompt_polish_consistency', 7],
        'page_form_rules_prompt' => ['config_prompt_page_form_rules', 7],
        'multi_upload_prompt' => ['config_prompt_multi_upload', 7],
        'picture_sheet_prompt' => ['config_prompt_picture_sheet', 7],
        'draft_question_edits_prompt' => ['config_prompt_draft_question_edits', 7],
        'visible_page_audit_prompt' => ['config_prompt_visible_page_audit', 7],
        'source_comparison_audit_prompt' => ['config_prompt_source_comparison_audit', 7],
        'combined_perspectives_prompt' => ['config_prompt_combined_perspectives', 7],
        'inline_page_optimization_prompt' => ['config_prompt_inline_page_optimization', 7],
        'inline_interactivity_prompt' => ['config_prompt_inline_interactivity', 7],
        'teacher_supplied_questions_prompt' => ['config_prompt_teacher_supplied_questions', 7],
        'teacher_questions_format_only_prompt' => ['config_prompt_teacher_questions_format_only', 3],
        'draft_request_prompt' => ['config_prompt_draft_request', 3],
        'review_findings_language_prompt' => ['config_prompt_review_findings_language', 3],
        'prompt_translation_prompt' => ['config_prompt_prompt_translation', 4],
        'editor_help_followup_prompt' => ['config_prompt_editor_help_followup', 7],
        'draft_text_revision_prompt' => ['config_prompt_draft_text_revision', 7],
        'saved_page_text_revision_prompt' => ['config_prompt_saved_page_text_revision', 7],
        'editor_action_selection_prompt' => ['config_prompt_editor_action_selection', 7],
        'move_page_media_prompt' => ['config_prompt_move_page_media', 7],
        'base_perspective_scope_prompt' => ['config_prompt_base_perspective_scope', 7],
        'worksheet_fill_scope_prompt' => ['config_prompt_worksheet_fill_scope', 5],
        'worksheet_template_scope_prompt' => ['config_prompt_worksheet_template_scope', 5],
        'template_check_prompt' => ['config_prompt_template_check', 5],
        'interactive_page_structure_prompt' => ['config_prompt_interactive_page_structure', 7],
        'callout_style_guidance_prompt' => ['config_prompt_callout_style_guidance', 7],
        'block_selftest_format_prompt' => ['config_prompt_block_selftest_format', 7],
        'block_quiz_format_prompt' => ['config_prompt_block_quiz_format', 7],
        'block_tasks_format_prompt' => ['config_prompt_block_tasks_format', 7],
        'block_hints_format_prompt' => ['config_prompt_block_hints_format', 7],
        'block_challenge_format_prompt' => ['config_prompt_block_challenge_format', 7],
        'block_flashcards_format_prompt' => ['config_prompt_block_flashcards_format', 7],
        'block_glossary_format_prompt' => ['config_prompt_block_glossary_format', 7],
        'block_starter_format_prompt' => ['config_prompt_block_starter_format', 7],
        'block_checklist_format_prompt' => ['config_prompt_block_checklist_format', 5],
        'editor_proposal_interpretation_prompt' => ['config_prompt_editor_proposal_interpretation', 7],
        'identify_answers_prompt' => ['config_prompt_identify_answers', 7],
        'block_classification_prompt' => ['config_prompt_block_classification', 7],
        'block_split_prompt' => ['config_prompt_block_split', 7],
        'image_question_format_prompt' => ['config_prompt_image_question_format', 7],
        'school_checklist_prompt' => ['config_prompt_school_checklist', 7],
        'initial_page_prompt' => ['config_prompt_initial_page', 7],
        'help_answer_prompt' => ['config_prompt_help_answer', 7],
        'page_chat_prompt' => ['config_prompt_page_chat', 7],
        'question_logic_prompt' => ['config_prompt_question_logic', 7],
        'page_logic_review_prompt' => ['config_prompt_page_logic_review', 7],
        'import_design_prompt' => ['config_prompt_import_design', 7],
        'visual_emphasis_prompt' => ['config_prompt_visual_emphasis', 7],
        'pdf_cleanup_prompt' => ['config_prompt_pdf_cleanup', 8],
        'word_rebuild_prompt' => ['config_prompt_word_rebuild', 8],
        'pdf_page_plan_prompt' => ['config_prompt_pdf_page_plan', 8],
        'pdf_page_plan_retry_prompt' => ['config_prompt_pdf_page_plan_retry', 8],
        'page_plan_choice_prompt' => ['config_prompt_page_plan_choice', 6],
        'page_check_prompt' => ['config_prompt_page_check', 10],
        'page_solution_detect_prompt' => ['config_prompt_page_solution_detect', 10],
        'page_solution_create_prompt' => ['config_prompt_page_solution_create', 10],
        'optimize_plan_prompt' => ['config_prompt_optimize_plan', 8],
        'aspect_emphasis_prompt' => ['config_prompt_aspect_emphasis', 3],
        'draft_review_prompt' => ['config_prompt_draft_review', 8],
        'source_fidelity_review_prompt' => ['config_prompt_source_fidelity_review', 6],
        'pdf_fidelity_review_prompt' => ['config_prompt_pdf_fidelity_review', 8],
        'teaching_review_prompt' => ['config_prompt_teaching_review', 8],
        'page_optimization_prompt' => ['config_prompt_page_optimization', 8],
        'page_guidelines_prompt' => ['config_prompt_guidelines', 14],
        'import_prompt' => ['config_prompt_import', 5],
        'perspective_own_prompt' => ['config_prompt_own', 5],
        'perspective_colleague_prompt' => ['config_prompt_colleague', 5],
        'perspective_learner_prompt' => ['config_prompt_learner', 5],
        'perspective_interactive_prompt' => ['config_prompt_interactive', 4],
        'perspective_block_selftest_prompt' => ['config_prompt_block_selftest', 6],
        'perspective_block_quiz_prompt' => ['config_prompt_block_quiz', 6],
        'perspective_block_tasks_prompt' => ['config_prompt_block_tasks', 5],
        'perspective_block_imagemap_prompt' => ['config_prompt_block_imagemap', 4],
        'perspective_block_hints_prompt' => ['config_prompt_block_hints', 5],
        'perspective_block_challenge_prompt' => ['config_prompt_block_challenge', 5],
        'perspective_block_flashcards_prompt' => ['config_prompt_block_flashcards', 5],
        'perspective_block_glossary_prompt' => ['config_prompt_block_glossary', 5],
        'perspective_block_starter_prompt' => ['config_prompt_block_starter', 5],
        'perspective_block_checklist_prompt' => ['config_prompt_block_checklist', 5],
        'audit_prompt' => ['config_prompt_audit', 4],
        'quality_prompt' => ['config_prompt_quality', 4],
        'learner_chat_prompt' => ['config_prompt_learner_chat', 4],
    ];

    private const PROMPT_LIMIT = 12000;

    private const STANDARD_PROMPTS = [
        'import_prompt',
        'page_guidelines_prompt',
        'perspective_own_prompt',
        'perspective_colleague_prompt',
        'perspective_learner_prompt',
        'source_fidelity_review_prompt',
        'draft_review_prompt',
    ];

    private const ADVANCED_PROMPTS = [
        'base_perspective_scope_prompt',
        'worksheet_fill_scope_prompt',
        'worksheet_template_scope_prompt',
        'template_check_prompt',
        'multi_upload_prompt',
        'picture_sheet_prompt',
        'page_form_rules_prompt',
        'polish_prompt',
        'polish_original_prompt',
        'polish_consistency_prompt',
        'own_prompt_scope_prompt',
        'request_feasibility_prompt',
        'visual_emphasis_prompt',
        'page_logic_review_prompt',
        'school_checklist_prompt',
        'checklist_application_prompt',
        'page_chat_prompt',
        'learner_chat_prompt',
        'draft_request_prompt',
        'review_findings_language_prompt',
        'prompt_translation_prompt',
        'teacher_questions_format_only_prompt',
    ];

    private const OPTIONAL_FEATURE_PROMPTS = [
        'perspective_interactive_prompt',
        'perspective_block_selftest_prompt',
        'perspective_block_quiz_prompt',
        'perspective_block_tasks_prompt',
        'perspective_block_imagemap_prompt',
        'perspective_block_hints_prompt',
        'perspective_block_challenge_prompt',
        'perspective_block_flashcards_prompt',
        'perspective_block_glossary_prompt',
        'perspective_block_starter_prompt',
        'perspective_block_checklist_prompt',
    ];

    /** Tabs of the administration with their language keys. */
    private const SECTIONS = [
        'general' => 'config_tab_general',
        'connection' => 'config_tab_connection',
        'models' => 'config_tab_models',
        'buttons' => 'config_tab_assignments',
        'prompts' => 'config_tab_prompts',
        'levels' => 'config_tab_levels',
        'feedback' => 'config_tab_feedback',
        'pattern' => 'config_tab_pattern',
        'page_plans' => 'config_tab_page_plans',
        'checks' => 'config_tab_checks',
        'help' => 'config_tab_help',
        'trace' => 'config_tab_trace',
        'info' => 'config_tab_info',
        'log' => 'config_tab_log',
    ];

    /** Commands that change the prompt set (prompts, school prompts, levels, assignments, general switches). */
    private const PROMPT_SET_COMMANDS = ['saveGeneral', 'savePrompts', 'saveTexts', 'saveChain',
        'savePromptGroup', 'saveDocumentButtons', 'uploadDocument', 'saveDocument', 'rebuildDocument', 'deleteDocument',
        'saveLevelPrompt', 'saveLevel', 'addLevel', 'deleteLevel', 'importPrompts', 'importBundledPrompts', 'writePromptBundle',
        'savePagePlanChoice', 'savePagePlanVariant', 'createPagePlanVariant', 'deletePagePlanVariant', 'saveCheck', 'createCheck', 'deleteCheck', 'savePackage',
        'saveCatalog', 'resetCatalog'];

    public function performCommand(string $cmd): void
    {
        global $DIC;

        $template = $DIC->ui()->mainTemplate();
        $user = $DIC->user();
        if ($user->isAnonymous() || !$DIC['rbacreview']->isAssigned($user->getId(), SYSTEM_ROLE_ID)) {
            $template->setOnScreenMessage('failure', $this->txt('config_admin_only'));
            return;
        }
        // The last AI page plan, for diagnosis (administrators only).
        if ($DIC->http()->wrapper()->query()->has('xlpa_last_plan') && is_file(ilLearningPageAssistantPlugin::lastPlanFile())) {
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            readfile(ilLearningPageAssistantPlugin::lastPlanFile());
            exit;
        }
        $ctrl = $DIC->ctrl();
        $token = ilSession::get('xlpa_config_csrf');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            ilSession::set('xlpa_config_csrf', $token);
        }
        $settings = ilLearningPageAssistantPlugin::settings();
        // The administration edits the prompt set of one language at a time (see ilLearningPageAssistantPromptStore);
        // it shows what is stored and never translates on its own.
        $language = $this->promptLanguage();
        ilLearningPageAssistantPromptStore::useLanguage($language);
        ilLearningPageAssistantPromptStore::translateMissing(false);
        $ctrl->setParameter($this, 'xlpa_lang', $language);
        // Each task of the administration has its own tab.
        $section = $DIC->http()->wrapper()->query()->has('xlpa_section')
            ? $DIC->http()->wrapper()->query()->retrieve('xlpa_section', $DIC->refinery()->kindlyTo()->string()) : 'general';
        $section = match ($section) {
            'documents' => 'prompts',
            'learners' => 'general',
            default => isset(self::SECTIONS[$section]) ? $section : 'general',
        };
        $tabs = $DIC->tabs();
        foreach (self::SECTIONS as $id => $label) {
            $ctrl->setParameter($this, 'xlpa_section', $id);
            $tabs->addSubTab('xlpa_' . $id, $this->txt($label), $ctrl->getLinkTarget($this, 'configure'));
        }
        $tabs->activateSubTab('xlpa_' . $section);
        $ctrl->setParameter($this, 'xlpa_section', $section);
        if (in_array($cmd, ['saveGeneral', 'translatePromptSet', 'saveTexts', 'retranslatePrompt', 'saveConnection', 'refreshModels', 'activateConnection', 'deleteConnection', 'saveCatalog', 'resetCatalog', 'savePagePlan', 'savePrompts', 'saveChain', 'savePromptGroup', 'saveDocumentButtons', 'refreshIliasHelp', 'uploadDocument', 'saveDocument', 'rebuildDocument', 'deleteDocument', 'saveLevelPrompt', 'saveLevel', 'addLevel', 'deleteLevel', 'clearFeedback', 'createPattern', 'resetPattern', 'editPattern', 'commitPattern', 'discardPattern', 'savePattern', 'savePatternMeta', 'deletePattern', 'saveStyles', 'importStylePackage', 'savePagePlanChoice', 'savePagePlanVariant', 'createPagePlanVariant', 'deletePagePlanVariant', 'saveCheck', 'createCheck', 'deleteCheck', 'savePackage', 'exportPrompts', 'importPrompts', 'importBundledPrompts', 'writePromptBundle', 'clearLog', 'saveTrace', 'exportTraces', 'clearTraces'], true)) {
            $request = $DIC->http()->request();
            $body = (array) $request->getParsedBody();
            $submittedToken = $body['csrf'] ?? null;
            if ($request->getMethod() !== 'POST' || !is_string($submittedToken) || !hash_equals($token, $submittedToken)) {
                $template->setOnScreenMessage('failure', $this->txt('config_session_invalid'));
                return;
            }
            $message = match ($cmd) {
                'translatePromptSet' => $this->translatePromptSet($language),
                'retranslatePrompt' => $this->retranslatePrompt($language, $body),
                'exportPrompts' => $this->exportPrompts(),
                'importPrompts' => $this->importPrompts($settings, $request->getUploadedFiles()['prompt_file'] ?? null),
                'importBundledPrompts' => $this->importBundledPrompts($settings, $body),
                'writePromptBundle' => ['success', ''],
                'saveConnection' => $this->saveConnection($body),
                'refreshModels' => $this->refreshModels((string) ($body['connection_id'] ?? '')),
                'activateConnection' => $this->activateConnection($body),
                'deleteConnection' => $this->deleteConnection($body),
                'saveCatalog' => $this->saveCatalog($body),
                'resetCatalog' => ilLearningPageAssistantAiCatalog::save(ilLearningPageAssistantAiCatalog::shipped())
                    ? ['success', $this->txt('config_catalog_reset')] : ['failure', $this->txt('config_catalog_invalid')],
                'savePagePlan' => $this->savePagePlan($settings, $body),
                'savePrompts' => $this->savePrompts($settings, $body),
                'saveTexts' => $this->saveTexts($body),
                'saveChain' => $this->saveChain($body),
                'savePromptGroup' => $this->savePromptGroup($settings, $body),
                'saveGeneral' => $this->saveGeneral($settings, $body),
                'refreshIliasHelp' => ['success', sprintf($this->txt('editor_help_refresh_result'), ilLearningPageAssistantHelp::countActivePages())],
                'uploadDocument' => $this->uploadDocument($request, $body),
                'saveDocument', 'saveDocumentButtons', 'rebuildDocument', 'deleteDocument' => $this->changeDocument($cmd, $body),
                'saveLevelPrompt' => $this->saveLevelPrompt($settings, $body),
                'saveLevel', 'addLevel', 'deleteLevel' => $this->changeLevel($cmd, $body),
                'clearFeedback' => $this->clearFeedback(),
                'saveStyles' => $this->saveStyles($body),
                'importStylePackage' => $this->importStylePackage($body),
                'clearLog' => $this->clearLog(),
                'saveTrace' => $this->saveTrace($settings, $body),
                'exportTraces' => $this->exportTraces(),
                'clearTraces' => $this->clearTraces(),
                'createPattern', 'resetPattern', 'editPattern', 'commitPattern', 'discardPattern', 'savePattern', 'savePatternMeta', 'deletePattern' => $this->changePattern($cmd, $settings, $body),
                'savePagePlanChoice', 'savePagePlanVariant', 'createPagePlanVariant', 'deletePagePlanVariant' => $this->changePagePlans($cmd, $body),
                'saveCheck', 'createCheck', 'deleteCheck' => $this->changeChecks($cmd, $body),
                'savePackage' => ilLearningPageAssistantChecks::savePackage((string) ($body['package'] ?? ''),
                    is_array($body['package_keys'] ?? null) ? $body['package_keys'] : [])
                    ? ['success', $this->txt('config_packages_saved')] : ['failure', $this->txt('config_checks_failed')],
            };
            // A changed prompt set is written as the prompt files that are bundled with the plugin (see PromptBundle).
            // The settings are saved in any case; a failure of the prompt files is shown next to the success message.
            if ($message[0] === 'success' && in_array($cmd, self::PROMPT_SET_COMMANDS, true)) {
                $bundleError = ilLearningPageAssistantPromptBundle::update();
                if ($bundleError !== null && $cmd === 'writePromptBundle') {
                    $message = ['failure', sprintf($this->txt('config_prompt_bundle_failed'), $bundleError)];
                } elseif ($bundleError !== null) {
                    $template->setOnScreenMessage('failure', sprintf($this->txt('config_prompt_bundle_failed'), $bundleError), true);
                } elseif ($cmd === 'writePromptBundle') {
                    $message[1] = $this->txt('config_prompt_bundle_written');
                } else {
                    $message[1] .= ' ' . $this->txt('config_prompt_bundle_updated');
                }
            }
            // Changes in the administration belong to the activity shown in the log tab.
            ilLearningPageAssistantLog::info('Administration: ' . $cmd . ' (' . $message[0] . ')');
            $template->setOnScreenMessage($message[0], $message[1], $message[0] === 'success');
            if ($message[0] === 'success') {
                $ctrl->redirect($this, 'configure');
                return;
            }
        }
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $t = fn(string $key): string => $e($this->txt($key));
        // The tabs with texts of the prompt set get the language bar.
        $bar = in_array($section, ['buttons', 'prompts', 'levels', 'page_plans', 'checks', 'info'], true)
            ? $this->renderLanguageBar($e, $t, $e($ctrl->getFormAction($this)), $token, $language) : '';
        $template->setContent(self::protectPlaceholders($bar . $this->render($settings, $ctrl->getFormAction($this), $token, $section)));
    }

    /**
     * The ILIAS template removes every "{name}" it does not know from the page, so placeholders of the prompts
     * ({content_language}, {language}, …) would vanish from the forms and be lost on saving. Their braces are written
     * as character references (in scripts as an escape of a JavaScript string), which the browser shows as "{".
     */
    private static function protectPlaceholders(string $html): string
    {
        $parts = preg_split('#(<script\b[^>]*>.*?</script>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($parts as $index => $part) {
            $parts[$index] = (string) preg_replace('/\{(?=[A-Za-z0-9_.\-]+\})/', $index % 2 === 1 ? '\\u007b' : '&#123;', $part);
        }
        return implode('', $parts);
    }

    /** The language whose prompt set the administration shows: chosen in the language bar, otherwise that of the user. */
    private function promptLanguage(): string
    {
        global $DIC;
        $installed = array_map('strval', $DIC->language()->getInstalledLanguages());
        $query = $DIC->http()->wrapper()->query();
        $chosen = $query->has('xlpa_lang') ? $query->retrieve('xlpa_lang', $DIC->refinery()->kindlyTo()->string()) : '';
        if (!in_array($chosen, $installed, true)) {
            $chosen = (string) ilSession::get('xlpa_config_lang');
        }
        if (!in_array($chosen, $installed, true)) {
            $chosen = (string) $DIC->language()->getLangKey();
        }
        ilSession::set('xlpa_config_lang', $chosen);
        return $chosen;
    }

    /** Translates every missing or outdated text of a language from the source language (button of the language bar). */
    private function translatePromptSet(string $language): array
    {
        if ($language === ilLearningPageAssistantPromptStore::sourceLanguage()) {
            return ['failure', $this->txt('config_language_is_source')];
        }
        try {
            $count = ilLearningPageAssistantPromptStore::translateSet($language);
        } catch (ilLearningPageAssistantPromptMissingException $error) {
            return ['failure', $error->getMessage()];
        }
        return ['success', sprintf($this->txt('config_language_translated'), $count)];
    }

    /** Translates one text again from the source language (button beside an automatically translated or outdated text). */
    private function retranslatePrompt(string $language, array $body): array
    {
        $keyword = is_string($body['prompt_keyword'] ?? null) ? $body['prompt_keyword'] : '';
        if ($language === ilLearningPageAssistantPromptStore::sourceLanguage()
            || !ilLearningPageAssistantPromptStore::has($keyword, ilLearningPageAssistantPromptStore::sourceLanguage())) {
            return ['failure', $this->txt('config_session_invalid')];
        }
        try {
            ilLearningPageAssistantPromptStore::delete($keyword, $language);
            ilLearningPageAssistantPromptStore::ensure([$keyword], $language);
        } catch (ilLearningPageAssistantPromptMissingException $error) {
            return ['failure', $error->getMessage()];
        }
        return ['success', sprintf($this->txt('config_language_translated'), 1)];
    }

    /**
     * The bar above every tab: which language's prompt set is shown, which language is the source, and what is still
     * missing, translated automatically or outdated in the shown language.
     */
    private function renderLanguageBar(Closure $e, Closure $t, string $action, string $token, string $language): string
    {
        global $DIC;
        $lng = $DIC->language();
        $source = ilLearningPageAssistantPromptStore::sourceLanguage();
        $name = static function (string $key) use ($lng): string {
            $name = $lng->txt('meta_l_' . $key);
            return str_starts_with($name, '-') ? $key : $name;
        };
        $ctrl = $DIC->ctrl();
        $options = '';
        foreach ($lng->getInstalledLanguages() as $key) {
            $key = (string) $key;
            $ctrl->setParameter($this, 'xlpa_lang', $key);
            $options .= '<option value="' . $e($ctrl->getLinkTarget($this, 'configure')) . '"' . ($key === $language ? ' selected' : '') . '>'
                . $e($name($key)) . ($key === $source ? ' (' . $t('config_language_source') . ')' : '') . '</option>';
        }
        $ctrl->setParameter($this, 'xlpa_lang', $language);
        $state = '';
        if ($language !== $source) {
            $counts = ilLearningPageAssistantPromptStore::summary($language);
            $state = '<span style="margin-left:1rem">' . $e(sprintf($this->txt('config_language_summary'),
                $counts['missing'], $counts['auto'], $counts['outdated'])) . '</span>'
                . ' <button class="btn btn-default btn-sm" name="cmd[translatePromptSet]" type="submit">' . $t('config_language_translate_set') . '</button>';
        }
        return <<<HTML
            <form method="post" action="{$action}" style="border:1px solid #d5dde6;border-radius:4px;padding:.5rem 1rem;margin-bottom:1rem;background:#f4f7fa">
                <input type="hidden" name="csrf" value="{$token}">
                <label for="xlpa-prompt-language" style="margin-right:.5rem">{$t('config_language_label')}</label>
                <select id="xlpa-prompt-language" class="form-control" style="display:inline-block;width:auto" onchange="window.location.href=this.value">{$options}</select>
                {$state}
                <p class="help-block" style="margin:.25rem 0 0">{$t('config_language_info')}</p>
            </form>
            HTML;
    }

    /**
     * The state of one text of the shown language beside its field: automatically translated, outdated or missing,
     * with a button that translates it again from the source language. Nothing for the source language.
     * It stands inside the form of the field (which carries the CSRF token).
     */
    private function promptState(Closure $t, string $keyword): string
    {
        $status = ilLearningPageAssistantPromptStore::status($keyword);
        if (ilLearningPageAssistantPromptStore::language() === ilLearningPageAssistantPromptStore::sourceLanguage()
            || $status === ilLearningPageAssistantPromptStore::STATUS_MANUAL) {
            return '';
        }
        $colour = $status === ilLearningPageAssistantPromptStore::STATUS_AUTO ? '#8a6d3b' : '#a94442';
        $button = ilLearningPageAssistantPromptStore::has($keyword, ilLearningPageAssistantPromptStore::sourceLanguage())
            ? ' <input type="hidden" name="prompt_keyword" value="' . htmlspecialchars($keyword, ENT_QUOTES) . '">'
              . '<button class="btn btn-link btn-xs" name="cmd[retranslatePrompt]" type="submit">' . $t('config_language_retranslate') . '</button>'
            : '';
        return '<span style="color:' . $colour . ';font-size:.9em;margin-left:.5rem">' . $t('config_language_state_' . $status) . '</span>' . $button;
    }

    /** Groups of the texts of the prompt set that are no prompts, by the beginning of their key (see renderContentTexts()). */
    private const CONTENT_TEXT_GROUPS = [
        'requests' => ['ws_perspective_', 'ws_polish_request', 'help_accordion_query'],
        'labels' => ['ai_label_', 'label_perspective_', 'optimization_', 'review_', 'outline_', 'saved_page_level_language'],
        'page' => ['saved_page_solution_caption', 'page_fallback_title',
            'image_fallback_label', 'import_chapter', 'introductory_chapter_title', 'graphic_title', 'pdf_qr_link',
            'page_checklist_title', 'checklist_', 'page_plan_solution_heading', 'page_plan_solution_for'],
        'school' => ['worksheet_pattern_school_', 'worksheet_fill_school_', 'multi_upload_school_', 'gender_language_school_', 'learner_review_light_',
            'learner_review_deep_', 'learner_motivation_', 'school_transitions_'],
        'pattern' => ['pattern_'],
    ];

    /** The group of a text of the prompt set (see CONTENT_TEXT_GROUPS). */
    private static function contentTextGroup(string $keyword): string
    {
        foreach (self::CONTENT_TEXT_GROUPS as $group => $starts) {
            foreach ($starts as $start) {
                if (str_starts_with($keyword, $start)) {
                    return $group;
                }
            }
        }
        return 'labels';
    }

    /**
     * The texts of the prompt set that are no prompts, grouped: requests and labels that go to the AI, texts written
     * onto pages, word lists, the school prompts and the example pattern pages of the plugin. Each group is one form.
     */
    private function renderContentTexts(Closure $e, Closure $t, string $box, string $action, string $token): string
    {
        $groups = [];
        foreach (self::contentTexts() as $keyword => $value) {
            $rows = min(8, max(1, (int) ceil(mb_strlen($value) / 110)));
            $groups[self::contentTextGroup($keyword)][] = <<<HTML
                <div class="form-group">
                    <label for="xlpa-text-{$e($keyword)}"><code>{$e($keyword)}</code></label>{$this->promptState($t, $keyword)}
                    <textarea class="form-control" id="xlpa-text-{$e($keyword)}" name="texts[{$e($keyword)}]" rows="{$rows}">{$e($value)}</textarea>
                </div>
                HTML;
        }
        $html = '';
        foreach (array_keys(self::CONTENT_TEXT_GROUPS) as $group) {
            if (!isset($groups[$group])) {
                continue;
            }
            $fields = implode('', $groups[$group]);
            $count = count($groups[$group]);
            $html .= <<<HTML
                <details class="form-group">
                <summary>{$t('config_texts_group_' . $group)} <small>({$count})</small></summary>
                <form method="post" action="{$action}" style="{$box}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <p class="help-block">{$t('config_texts_group_' . $group . '_info')}</p>
                    {$fields}
                    <button class="btn btn-primary" name="cmd[saveTexts]" type="submit">{$t('config_save')}</button>
                </form>
                </details>
                HTML;
        }
        return <<<HTML
            <h3>{$t('config_texts_heading')}</h3>
            <p>{$t('config_texts_info')}</p>
            {$html}
            HTML;
    }

    /** Saves the submitted texts of the prompt set of the shown language (only keys the source language has). */
    private function saveTexts(array $body): array
    {
        $texts = is_array($body['texts'] ?? null) ? $body['texts'] : [];
        $source = ilLearningPageAssistantPromptStore::sourceLanguage();
        foreach ($texts as $keyword => $value) {
            if (!is_string($keyword) || !is_string($value) || !ilLearningPageAssistantPlugin::isContentKey($keyword)
                || !ilLearningPageAssistantPromptStore::has($keyword, $source) || mb_strlen($value) > self::PROMPT_LIMIT) {
                return ['failure', $this->txt('config_session_invalid')];
            }
        }
        foreach ($texts as $keyword => $value) {
            // Texts are kept exactly: some begin or end with a space on purpose (" … [gekürzt]").
            ilLearningPageAssistantPlugin::storePrompt($keyword, str_replace("\r\n", "\n", $value));
        }
        return $texts ? ['success', $this->txt('config_prompts_saved')] : ['failure', $this->txt('config_session_invalid')];
    }

    /**
     * The prompt set of the administration in the format of the prompt file: prompts, school prompts, levels,
     * button assignments (school prompts by title) and general switches.
     */
    public static function promptData(): array
    {
        $prompts = [];
        foreach (array_keys(self::PROMPTS) as $field) {
            $prompts[$field] = trim(ilLearningPageAssistantPlugin::storedPrompt($field));
        }
        $documents = ilLearningPageAssistantDocuments::forOwner(0);
        $schoolPrompts = array_map(
            static fn(array $document): array => array_intersect_key($document, array_flip(['title', 'prompt', 'checklist', 'buttons'])),
            $documents
        );
        $settings = ilLearningPageAssistantPlugin::settings();
        $titlesByField = [];
        foreach ($documents as $document) {
            $titlesByField['school_prompt_' . $document['id']] = $document['title'];
        }
        $assignments = [];
        foreach (self::assignmentSettings() as $key) {
            $stored = json_decode($settings->get($key, ''), true);
            $assignments[$key] = is_array($stored) ? [] : null;
            foreach (is_array($stored) ? $stored : [] as $field) {
                if (!is_string($field)) {
                    continue;
                }
                if (isset(self::PROMPTS[$field])) {
                    $assignments[$key][] = $field;
                } elseif (isset($titlesByField[$field])) {
                    $assignments[$key][] = ['school' => $titlesByField[$field]];
                }
            }
        }
        return ['version' => 1, 'prompts' => $prompts, 'school_prompts' => $schoolPrompts, 'levels' => ilLearningPageAssistantPlugin::levels(),
            'level_prompt' => trim(ilLearningPageAssistantPlugin::storedPrompt('level_prompt')), 'assignments' => $assignments,
            'chains' => self::chainData($titlesByField),
            'page_plans' => ilLearningPageAssistantPagePlans::exportData(), 'page_plan_active' => ilLearningPageAssistantPagePlans::active(),
            'page_checks' => ilLearningPageAssistantChecks::exportData(),
            'texts' => self::contentTexts(),
            'page_check_packages' => ilLearningPageAssistantChecks::exportPackages(),
            'patterns' => ilLearningPageAssistantPattern::exportData(),
            // Services and rules for their models (tab "KI-Modelle").
            'ai_catalog' => ilLearningPageAssistantAiCatalog::get(),
            'general' => [
                'learner_chat_enabled' => $settings->get('learner_chat_enabled', '0') === '1',
                'pattern_enabled' => $settings->get('pattern_enabled', '1') === '1',
                'page_plan' => $settings->get('page_plan', '1') === '1',
            ]];
    }

    /**
     * The chain editor of the tab "Funktionen": every chain of ilLearningPageAssistantChains with its elements in
     * order. An element can be moved, removed and given a condition; a select adds a prompt, a text of the prompt set,
     * data of this chain or another chain. The list is sent as JSON (field chain_elements).
     */
    private function renderChains(Closure $e, Closure $t, string $box, string $action, string $token, array $labels): string
    {
        $texts = array_keys(self::contentTexts());
        $chainName = fn(string $chain): string => $this->txt('chain_' . $chain);
        $elementLabel = function (array $element) use ($labels, $chainName): string {
            return match ($element['type']) {
                ilLearningPageAssistantChains::TYPE_DATA => $this->txt('chain_data') . ': ' . $this->txt('chain_data_' . $element['ref']),
                ilLearningPageAssistantChains::TYPE_CHAIN => $this->txt('chain_insert') . ': ' . $chainName($element['ref']),
                default => $labels[$element['ref']] ?? $element['ref'],
            };
        };
        $groups = [];
        foreach (ilLearningPageAssistantChains::CHAINS as $chain => $definition) {
            $elements = ilLearningPageAssistantChains::elements($chain);
            $list = array_map(static fn(array $element): array => $element + ['label' => $elementLabel($element)], $elements);
            $options = '<optgroup label="' . $t('chain_add_prompts') . '">';
            foreach ($labels as $field => $label) {
                $options .= '<option value="text:' . $e($field) . '">' . $e($label) . '</option>';
            }
            $options .= '</optgroup><optgroup label="' . $t('chain_add_texts') . '">';
            foreach ($texts as $keyword) {
                $options .= '<option value="text:' . $e($keyword) . '">' . $e($keyword) . '</option>';
            }
            $options .= '</optgroup><optgroup label="' . $t('chain_data') . '">';
            foreach ($definition['data'] ?? [] as $slot) {
                $options .= '<option value="data:' . $e($slot) . '">' . $t('chain_data_' . $slot) . '</option>';
            }
            $options .= '</optgroup><optgroup label="' . $t('chain_insert') . '">';
            foreach (array_keys(ilLearningPageAssistantChains::CHAINS) as $other) {
                if ($other !== $chain) {
                    $options .= '<option value="chain:' . $e($other) . '">' . $e($chainName($other)) . '</option>';
                }
            }
            $options .= '</optgroup>';
            $switches = implode('', array_map(fn(string $switch): string => '<option value="' . $e($switch) . '">'
                . $e($switch . ' – ' . $this->txt('chain_if_' . $switch)) . '</option>', $definition['if'] ?? []));
            $json = $e((string) json_encode($list, JSON_UNESCAPED_UNICODE));
            $count = count($elements);
            $groups[$definition['group']] = ($groups[$definition['group']] ?? '') . <<<HTML
                <details class="form-group xlpa-chain" style="{$box}">
                    <summary>{$e($chainName($chain))} <small>({$count}) <code>{$e($chain)}</code></small></summary>
                    <form method="post" action="{$action}" data-chain-form>
                        <input type="hidden" name="csrf" value="{$token}">
                        <input type="hidden" name="chain" value="{$e($chain)}">
                        <input type="hidden" name="chain_elements" value="{$json}">
                        <datalist id="xlpa-if-{$e($chain)}">{$switches}</datalist>
                        <ol class="xlpa-chain-list" data-if-list="xlpa-if-{$e($chain)}" style="padding-left:1.5rem"></ol>
                        <div class="form-inline" style="margin:.5rem 0">
                            <select class="form-control" data-chain-add style="max-width:28rem">{$options}</select>
                            <button class="btn btn-default" type="button" data-chain-add-button>{$t('chain_add')}</button>
                        </div>
                        <button class="btn btn-primary" name="cmd[saveChain]" type="submit">{$t('config_save')}</button>
                    </form>
                </details>
                HTML;
        }
        $html = '';
        foreach ($groups as $group => $forms) {
            $html .= '<h3>' . $t('chain_group_' . $group) . '</h3>' . $forms;
        }
        $labelsUp = $e($this->txt('chain_up'));
        $labelsDown = $e($this->txt('chain_down'));
        $labelsRemove = $e($this->txt('chain_remove'));
        $labelsIf = $e($this->txt('chain_condition'));
        return <<<HTML
            <p>{$t('chain_info')}</p>
            {$html}
            <script>
            (() => {
                const render = (form) => {
                    const list = form.querySelector('.xlpa-chain-list');
                    const field = form.querySelector('input[name="chain_elements"]');
                    const items = JSON.parse(field.value || '[]');
                    list.textContent = '';
                    items.forEach((item, index) => {
                        const row = document.createElement('li');
                        row.style.margin = '.25rem 0';
                        const label = document.createElement('span');
                        label.textContent = item.label || item.ref;
                        label.style.marginRight = '.5rem';
                        const condition = document.createElement('input');
                        condition.className = 'form-control input-sm';
                        condition.style.cssText = 'display:inline-block;width:12rem;margin-right:.5rem';
                        condition.placeholder = '{$labelsIf}';
                        condition.title = '{$labelsIf}';
                        condition.value = item.if || '';
                        condition.setAttribute('list', list.dataset.ifList);
                        condition.addEventListener('input', () => { item.if = condition.value; field.value = JSON.stringify(items); });
                        const button = (text, title, action) => {
                            const element = document.createElement('button');
                            element.type = 'button';
                            element.className = 'btn btn-link btn-xs';
                            element.textContent = text;
                            element.title = title;
                            element.addEventListener('click', () => { action(); field.value = JSON.stringify(items); render(form); });
                            return element;
                        };
                        row.append(label, condition,
                            button('↑', '{$labelsUp}', () => { if (index > 0) [items[index - 1], items[index]] = [items[index], items[index - 1]]; }),
                            button('↓', '{$labelsDown}', () => { if (index < items.length - 1) [items[index + 1], items[index]] = [items[index], items[index + 1]]; }),
                            button('✕', '{$labelsRemove}', () => { items.splice(index, 1); }));
                        list.append(row);
                    });
                };
                document.querySelectorAll('form[data-chain-form]').forEach((form) => {
                    render(form);
                    form.querySelector('[data-chain-add-button]').addEventListener('click', () => {
                        const select = form.querySelector('[data-chain-add]');
                        const [type, ref] = select.value.split(':');
                        const field = form.querySelector('input[name="chain_elements"]');
                        const items = JSON.parse(field.value || '[]');
                        items.push({type, ref, if: '', label: select.options[select.selectedIndex].text});
                        field.value = JSON.stringify(items);
                        render(form);
                    });
                });
            })();
            </script>
            HTML;
    }

    /**
     * Saves the elements of one chain. Texts must exist in the prompt set of the source language (or be a school
     * prompt), data and switches must be those the chain offers. Losing a prompt that sets the form of the AI's answer
     * is allowed, with a warning.
     */
    private function saveChain(array $body): array
    {
        $chain = is_string($body['chain'] ?? null) ? $body['chain'] : '';
        $definition = ilLearningPageAssistantChains::CHAINS[$chain] ?? null;
        $elements = json_decode(is_string($body['chain_elements'] ?? null) ? $body['chain_elements'] : '', true);
        if ($definition === null || !is_array($elements) || !array_is_list($elements)) {
            return ['failure', $this->txt('config_session_invalid')];
        }
        $source = ilLearningPageAssistantPromptStore::sourceLanguage();
        try {
            $clean = ilLearningPageAssistantChains::validated($chain, $elements);
        } catch (InvalidArgumentException) {
            return ['failure', $this->txt('chain_invalid')];
        }
        foreach ($clean as $element) {
            $known = match ($element['type']) {
                ilLearningPageAssistantChains::TYPE_DATA => in_array($element['ref'], $definition['data'] ?? [], true),
                ilLearningPageAssistantChains::TYPE_CHAIN => true,
                default => ilLearningPageAssistantPromptStore::has($element['ref'], $source)
                    || (preg_match('/^school_prompt_([1-9][0-9]*)$/D', $element['ref'], $match) === 1
                        && ilLearningPageAssistantDocuments::get((int) $match[1], 0) !== null),
            };
            $switches = array_map(static fn(string $switch): string => ltrim($switch, '!'), array_filter(explode(',', $element['if'])));
            if (!$known || array_diff($switches, $definition['if'] ?? [])) {
                return ['failure', sprintf($this->txt('chain_unknown_element'), $element['ref'] . ($element['if'] !== '' ? ' [' . $element['if'] . ']' : ''))];
            }
        }
        // A chain that writes page content keeps the prompt on the language of the page.
        if (in_array($chain, ilLearningPageAssistantChains::PAGE_CHAINS, true) && !ilLearningPageAssistantChains::hasContentLanguage($clean)) {
            return ['failure', sprintf($this->txt('chain_content_language_required'), ilLearningPageAssistantChains::CONTENT_LANGUAGE_PROMPT)];
        }
        $lost = ilLearningPageAssistantChains::lostFormatPrompts(ilLearningPageAssistantChains::elements($chain), $clean);
        ilLearningPageAssistantChains::save($chain, $clean);
        return ['success', $this->txt('chain_saved') . ($lost ? ' ' . sprintf($this->txt('chain_format_lost'), implode(', ', $lost)) : '')];
    }

    /**
     * The texts of the prompt set of the shown language that are labels for the AI, texts written onto pages, word
     * lists or texts of the school prompts of the plugin (see ilLearningPageAssistantPlugin::isContentKey()).
     *
     * @return array<string, string>
     */
    public static function contentTexts(): array
    {
        $texts = [];
        foreach (ilLearningPageAssistantPromptStore::keywords(ilLearningPageAssistantPromptStore::language()) as $keyword) {
            if (ilLearningPageAssistantPlugin::isContentKey($keyword)) {
                $texts[$keyword] = (string) ilLearningPageAssistantPromptStore::raw($keyword, ilLearningPageAssistantPromptStore::language());
            }
        }
        ksort($texts);
        return $texts;
    }

    private function exportPrompts(): never
    {
        $payload = json_encode(self::promptData(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="learning-page-prompts.json"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $payload . "\n";
        exit;
    }

    private static function assignmentSettings(): array
    {
        return [
            ...array_map(static fn(string $key): string => 'prompt_group_' . $key, array_keys(self::promptGroups())),
        ];
    }

    /**
     * Languages of the prompt files bundled with the plugin (prompts/prompts_<language>.json).
     *
     * @return list<string>
     */
    private static function bundledLanguages(): array
    {
        $languages = [];
        foreach (glob(dirname(__DIR__) . '/prompts/prompts_*.json') ?: [] as $file) {
            if (preg_match('/prompts_([a-z_]+)\.json$/', $file, $match)) {
                $languages[] = $match[1];
            }
        }
        return $languages;
    }

    /** Applies the bundled prompt file of the chosen language, replacing the prompts of the administration. */
    private function importBundledPrompts(ilSetting $settings, array $body): array
    {
        $language = is_string($body['bundled_language'] ?? null) ? $body['bundled_language'] : '';
        if (!in_array($language, self::bundledLanguages(), true)) {
            return ['failure', $this->txt('config_import_prompts_invalid')];
        }
        $data = ilLearningPageAssistantPromptSeed::bundle(dirname(__DIR__), $language);
        return self::applyPromptData($settings, $data)
            ? ['success', $this->txt('config_import_prompts_saved')] : ['failure', $this->txt('config_import_prompts_invalid')];
    }

    private function importPrompts(ilSetting $settings, mixed $upload): array
    {
        $invalid = ['failure', $this->txt('config_import_prompts_invalid')];
        if (!$upload instanceof \Psr\Http\Message\UploadedFileInterface || $upload->getError() !== UPLOAD_ERR_OK
            || ($upload->getSize() ?? PHP_INT_MAX) > 4 * 1024 * 1024) {
            return $invalid;
        }
        try {
            $data = json_decode((string) $upload->getStream(), true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $invalid;
        }
        return self::applyPromptData($settings, $data)
            ? ['success', $this->txt('config_import_prompts_saved')] : $invalid;
    }

    /**
     * Validates and applies the data of a prompt file (the format of exportPrompts(): prompts, school prompts, levels,
     * assignments and general switches). Nothing is changed if the data is invalid. Prompts, levels, page plans and
     * checks go into the prompt set of the language chosen in the administration.
     */
    public static function applyPromptData(ilSetting $settings, mixed $data): bool
    {
        $invalid = false;
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['prompts'] ?? null)
            || !is_array($data['school_prompts'] ?? null) || !array_is_list($data['school_prompts'])
            || (array_key_exists('levels', $data) && (!is_array($data['levels']) || !array_is_list($data['levels'])))
            || count($data['levels'] ?? []) > ilLearningPageAssistantPlugin::LEVEL_LIMIT
            || array_diff_key($data['prompts'], self::PROMPTS)) {
            return $invalid;
        }
        $validText = static fn(mixed $value, int $limit): bool => is_string($value) && mb_strlen(trim($value)) <= $limit;
        $prompts = $data['prompts'];
        if (array_key_exists('level_prompt', $data)) {
            $prompts['level_prompt'] = $data['level_prompt'];
        }
        foreach ($prompts as $prompt) {
            if (!$validText($prompt, self::PROMPT_LIMIT)) {
                return $invalid;
            }
        }
        $levels = [];
        foreach ($data['levels'] ?? [] as $level) {
            if (!$validText($level['name'] ?? null, 120) || trim($level['name']) === ''
                || !$validText($level['description'] ?? null, ilLearningPageAssistantPlugin::LEVEL_PROMPT_LIMIT)) {
                return $invalid;
            }
            $key = mb_strtolower(trim($level['name']));
            if (isset($levels[$key])) {
                return $invalid;
            }
            // A level of the file keeps its key (the same level in every language), or the key of its place.
            $levels[$key] = [trim($level['name']), trim($level['description']),
                is_string($level['key'] ?? null) && preg_match('/^l[0-9a-z]{1,16}$/D', $level['key']) ? $level['key'] : 'l' . (count($levels) + 1)];
        }
        $existing = ilLearningPageAssistantDocuments::forOwner(0);
        $byTitle = [];
        foreach ($existing as $document) {
            $byTitle[mb_strtolower($document['title'])][] = $document['id'];
        }
        $school = [];
        foreach ($data['school_prompts'] as $document) {
            if (!$validText($document['title'] ?? null, 200) || trim($document['title']) === ''
                || !$validText($document['prompt'] ?? null, ilLearningPageAssistantDocuments::MAX_PROMPT)
                || !$validText($document['checklist'] ?? null, ilLearningPageAssistantDocuments::MAX_CHECKLIST)
                || !is_array($document['buttons'] ?? null) || !array_is_list($document['buttons'])) {
                return $invalid;
            }
            foreach ($document['buttons'] as $button) {
                if (!in_array($button, ilLearningPageAssistantDocuments::BUTTONS, true)) {
                    return $invalid;
                }
            }
            $key = mb_strtolower(trim($document['title']));
            if (isset($school[$key]) || count($byTitle[$key] ?? []) > 1) {
                return $invalid;
            }
            $school[$key] = $document;
        }
        if (count($existing) + count(array_diff_key($school, $byTitle)) > ilLearningPageAssistantDocuments::MAX_PER_OWNER) {
            return $invalid;
        }
        // Files of earlier versions also hold the functions of the tab "Funktionen" ("workflow_prompts_…"); the chains
        // have taken their place, so those entries are ignored.
        $assignments = is_array($data['assignments'] ?? null) ? array_filter($data['assignments'],
            static fn(string $key): bool => !str_starts_with($key, 'workflow_prompts_'), ARRAY_FILTER_USE_KEY) : ($data['assignments'] ?? []);
        $chains = $data['chains'] ?? [];
        if (!is_array($chains)) {
            return $invalid;
        }
        $general = $data['general'] ?? [];
        if (!is_array($assignments) || array_diff(array_keys($assignments), self::assignmentSettings())
            || !is_array($general) || array_diff(array_keys($general), ['learner_chat_enabled', 'pattern_enabled', 'page_plan'])) {
            return $invalid;
        }
        foreach ($general as $value) {
            if (!is_bool($value)) {
                return $invalid;
            }
        }
        // Texts of the prompt set (labels for the AI, texts for pages, word lists); a file without them leaves them as they are.
        $texts = $data['texts'] ?? [];
        if (!is_array($texts)) {
            return $invalid;
        }
        foreach ($texts as $keyword => $value) {
            if (!is_string($keyword) || !ilLearningPageAssistantPlugin::isContentKey($keyword) || !$validText($value, self::PROMPT_LIMIT)) {
                return $invalid;
            }
        }
        // Page plans came with later prompt files; a file without them leaves the page plans as they are.
        if ((array_key_exists('page_plans', $data) && !ilLearningPageAssistantPagePlans::validData($data['page_plans'], self::PROMPT_LIMIT))
            || (array_key_exists('page_plan_active', $data) && !is_string($data['page_plan_active']))
            // Checks came with later prompt files too; a file without them leaves the checks as they are.
            || (array_key_exists('page_checks', $data) && !ilLearningPageAssistantChecks::validData($data['page_checks'], self::PROMPT_LIMIT))
            || (array_key_exists('page_check_packages', $data) && !ilLearningPageAssistantChecks::validPackages($data['page_check_packages']))) {
            return $invalid;
        }
        foreach ($assignments as $fields) {
            if ($fields === null) {
                continue;
            }
            if (!is_array($fields) || !array_is_list($fields)) {
                return $invalid;
            }
            foreach ($fields as $field) {
                if (is_string($field) && isset(self::PROMPTS[$field])) {
                    continue;
                }
                if (!is_array($field) || !is_string($field['school'] ?? null)) {
                    return $invalid;
                }
                $key = mb_strtolower(trim($field['school']));
                if (!isset($school[$key]) && count($byTitle[$key] ?? []) !== 1) {
                    return $invalid;
                }
            }
        }
        foreach ($prompts as $field => $value) {
            ilLearningPageAssistantPlugin::storePrompt($field, trim($value));
        }
        foreach ($texts as $keyword => $value) {
            ilLearningPageAssistantPlugin::storePrompt($keyword, $value);
        }
        foreach ($school as $key => $document) {
            if (isset($byTitle[$key])) {
                ilLearningPageAssistantDocuments::update($byTitle[$key][0], 0, $document['title'], $document['checklist'], $document['prompt'], $document['buttons']);
            } else {
                $byTitle[$key] = [ilLearningPageAssistantDocuments::add(0, $document['title'], '', '', $document['checklist'], $document['prompt'], 0, $document['buttons'])];
            }
        }
        // A prompt file without levels (the first installation) leaves the levels as they are.
        if (array_key_exists('levels', $data)) {
            ilLearningPageAssistantPlugin::saveLevels(array_values($levels));
        }
        foreach ($assignments as $key => $fields) {
            $resolved = $fields === null ? '' : json_encode(array_values(array_unique(array_map(
                static fn(string|array $field): string => is_string($field)
                    ? $field : 'school_prompt_' . $byTitle[mb_strtolower(trim($field['school']))][0],
                $fields
            ))), JSON_THROW_ON_ERROR);
            $settings->set($key, $resolved);
        }
        foreach ($general as $key => $value) {
            $settings->set($key, $value ? '1' : '0');
        }
        if (array_key_exists('ai_catalog', $data)) {
            ilLearningPageAssistantAiCatalog::save($data['ai_catalog']);
        }
        if (array_key_exists('patterns', $data) && is_array($data['patterns']) && ilLearningPageAssistantPattern::validData($data['patterns'])) {
            ilLearningPageAssistantPattern::importData($data['patterns']);
        }
        if (array_key_exists('page_plans', $data)) {
            ilLearningPageAssistantPagePlans::importData($data['page_plans']);
        }
        if (array_key_exists('page_plan_active', $data)) {
            ilLearningPageAssistantPagePlans::setActive($data['page_plan_active']);
        }
        if (array_key_exists('page_checks', $data)) {
            ilLearningPageAssistantChecks::importData($data['page_checks']);
        }
        if (array_key_exists('page_check_packages', $data)) {
            ilLearningPageAssistantChecks::importPackages($data['page_check_packages']);
        }
        // The chains last, once the school prompts they name by title exist. A chain the file describes wrongly is
        // left as it is.
        $schools = array_map(static fn(array $ids): int => $ids[0], $byTitle);
        foreach ($chains as $chain => $elements) {
            if (!is_string($chain) || !isset(ilLearningPageAssistantChains::CHAINS[$chain]) || !is_array($elements)) {
                continue;
            }
            try {
                ilLearningPageAssistantChains::save($chain, ilLearningPageAssistantPromptSeed::resolveSchools($elements, $schools));
            } catch (InvalidArgumentException) {
                ilLearningPageAssistantLog::warning('Prompt import: chain ' . $chain . ' left as it was');
            }
        }
        return true;
    }

    /**
     * The chains for the prompt file, with school prompts named by their title so that another installation finds them.
     *
     * @param array<string, string> $titlesByField titles of the school prompts by field ("school_prompt_<id>")
     */
    private static function chainData(array $titlesByField): array
    {
        $chains = [];
        foreach (ilLearningPageAssistantChains::exportData() as $chain => $elements) {
            $chains[$chain] = array_map(static fn(array $element): array => isset($titlesByField[$element['ref']])
                ? ['type' => 'school', 'title' => $titlesByField[$element['ref']], 'if' => $element['if']] : $element, $elements);
        }
        return $chains;
    }

    private function changePattern(string $cmd, ilSetting $settings, array $body): array
    {
        global $DIC;
        // The pattern page the form belongs to ("new" for the form of a new one); the page that follows shows it.
        $new = ($body['pattern_kind'] ?? null) === 'new';
        $kind = ilLearningPageAssistantPattern::kind($body['pattern_kind'] ?? null);
        $DIC->ctrl()->setParameter($this, 'xlpa_pattern', $new ? 'new' : $kind);
        $title = is_string($body['pattern_title'] ?? null) ? trim($body['pattern_title']) : '';
        $description = is_string($body['pattern_description'] ?? null) ? trim($body['pattern_description']) : '';
        try {
            if ($cmd === 'createPattern') {
                if ($new) {
                    // A new pattern page starts from the general basic pattern, with the title and purpose given.
                    if (count(ilLearningPageAssistantPattern::all()) >= ilLearningPageAssistantPattern::MAX) {
                        return ['failure', sprintf($this->txt('config_pattern_max'), ilLearningPageAssistantPattern::MAX)];
                    }
                    if ($title === '') {
                        return ['failure', $this->txt('config_pattern_title_required')];
                    }
                    $kind = ilLearningPageAssistantPattern::newKey();
                    ilLearningPageAssistantPattern::createBasic($kind);
                    ilLearningPageAssistantPattern::setMeta($kind, $title, $description);
                    $DIC->ctrl()->setParameter($this, 'xlpa_pattern', $kind);
                } else {
                    ilLearningPageAssistantPattern::createBasic($kind);
                }
                return ['success', $this->txt('config_pattern_created')];
            }
            if ($cmd === 'savePatternMeta') {
                if ($title === '') {
                    return ['failure', $this->txt('config_pattern_title_required')];
                }
                ilLearningPageAssistantPattern::setMeta($kind, $title, $description);
                return ['success', $this->txt('config_pattern_meta_saved')];
            }
            if ($cmd === 'deletePattern') {
                if (!ilLearningPageAssistantPattern::delete($kind)) {
                    return ['failure', $this->txt('config_pattern_delete_last')];
                }
                $DIC->ctrl()->setParameter($this, 'xlpa_pattern', null);
                return ['success', $this->txt('config_pattern_deleted')];
            }
            if ($cmd === 'editPattern' || $cmd === 'resetPattern') {
                // The ILIAS editor opens on the temporary page; the administration stays where it is.
                $DIC->ctrl()->redirectToURL(ilLearningPageAssistantPattern::startEditing($kind, $cmd === 'resetPattern'));
            }
            if ($cmd === 'commitPattern') {
                return ilLearningPageAssistantPattern::commitEditing()
                    ? ['success', $this->txt('config_pattern_committed')] : ['failure', $this->txt('config_pattern_missing')];
            }
            if ($cmd === 'discardPattern') {
                ilLearningPageAssistantPattern::discardEditing();
                return ['success', $this->txt('config_pattern_discarded')];
            }
            // "none" switches the pattern pages off; otherwise the chosen pattern page (or AUTO) goes to the AI.
            $choice = is_string($body['pattern_active'] ?? null) ? $body['pattern_active'] : 'none';
            $settings->set('pattern_enabled', $choice === 'none' ? '0' : '1');
            ilLearningPageAssistantPattern::setActive($choice);
            return ['success', $this->txt('config_pattern_saved')];
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant pattern: ' . $error->getMessage());
            return ['failure', $this->txt('config_pattern_failed') . ' (' . $error->getMessage() . ')'];
        }
    }

    /** The commands of the tab "Page plans": the choice for the import, and name, purpose and prompt of each page plan. */
    private function changePagePlans(string $cmd, array $body): array
    {
        global $DIC;
        $key = ilLearningPageAssistantPagePlans::key($body['page_plan_key'] ?? null);
        $title = is_string($body['page_plan_title'] ?? null) ? trim($body['page_plan_title']) : '';
        $description = is_string($body['page_plan_description'] ?? null) ? trim($body['page_plan_description']) : '';
        $prompt = is_string($body['page_plan_prompt'] ?? null) ? trim($body['page_plan_prompt']) : '';
        // The pattern page of the page plan: a key of ilLearningPageAssistantPattern, or '' for the one with the same title.
        $pattern = is_string($body['page_plan_pattern'] ?? null) ? trim($body['page_plan_pattern']) : null;
        try {
            if ($cmd === 'savePagePlanChoice') {
                $choice = is_string($body['page_plan_active'] ?? null) ? $body['page_plan_active'] : '';
                ilLearningPageAssistantPagePlans::setActive($choice === ilLearningPageAssistantPagePlans::AUTO
                    ? $choice : ilLearningPageAssistantPagePlans::key($choice));
                return ['success', $this->txt('config_page_plans_choice_saved')];
            }
            if ($cmd === 'deletePagePlanVariant') {
                if (!ilLearningPageAssistantPagePlans::delete($key)) {
                    return ['failure', $this->txt('config_page_plans_failed')];
                }
                // An automatic choice needs two page plans; with one left the standard page plan applies.
                return ['success', $this->txt('config_page_plans_deleted')];
            }
            // Creating and saving need a name and a prompt; the purpose is what the AI picks by.
            if ($title === '' || $prompt === '') {
                return ['failure', $this->txt('config_page_plans_required')];
            }
            if (mb_strlen($prompt) > self::PROMPT_LIMIT) {
                return ['failure', sprintf($this->txt('config_prompt_too_long'), self::PROMPT_LIMIT)];
            }
            if ($cmd === 'createPagePlanVariant') {
                if (count(ilLearningPageAssistantPagePlans::all()) >= ilLearningPageAssistantPagePlans::MAX) {
                    return ['failure', sprintf($this->txt('config_page_plans_max'), ilLearningPageAssistantPagePlans::MAX)];
                }
                $key = ilLearningPageAssistantPagePlans::save('', $title, $description, $prompt, $pattern);
                $DIC->ctrl()->setParameter($this, 'xlpa_page_plan', $key);
                return ['success', $this->txt('config_page_plans_created')];
            }
            if ($key === '') {
                return ['failure', $this->txt('config_page_plans_failed')];
            }
            ilLearningPageAssistantPagePlans::save($key, $title, $description, $prompt, $pattern);
            $DIC->ctrl()->setParameter($this, 'xlpa_page_plan', $key);
            return ['success', $this->txt('config_page_plans_saved')];
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant page plans: ' . $error->getMessage());
            return ['failure', $this->txt('config_page_plans_failed') . ' (' . $error->getMessage() . ')'];
        }
    }

    /** The commands of the tab "Checks": name, category, switch and prompt of each check of the button "Check" in the chat. */
    private function changeChecks(string $cmd, array $body): array
    {
        global $DIC;
        $key = ilLearningPageAssistantChecks::key($body['check_key'] ?? null);
        $title = is_string($body['check_title'] ?? null) ? trim($body['check_title']) : '';
        $category = is_string($body['check_category'] ?? null) ? trim($body['check_category']) : '';
        $kind = ilLearningPageAssistantChecks::kind($body['check_kind'] ?? null);
        $prompt = is_string($body['check_prompt'] ?? null) ? trim($body['check_prompt']) : '';
        $active = ($body['check_active'] ?? '') === '1';
        try {
            if ($cmd === 'deleteCheck') {
                return ilLearningPageAssistantChecks::delete($key)
                    ? ['success', $this->txt('config_checks_deleted')] : ['failure', $this->txt('config_checks_failed')];
            }
            // A check needs a name and a prompt; without a category it belongs to "General".
            if ($title === '' || $prompt === '') {
                return ['failure', $this->txt('config_checks_required')];
            }
            if (mb_strlen($prompt) > self::PROMPT_LIMIT) {
                return ['failure', sprintf($this->txt('config_prompt_too_long'), self::PROMPT_LIMIT)];
            }
            if ($cmd === 'createCheck') {
                if (count(ilLearningPageAssistantChecks::all()) >= ilLearningPageAssistantChecks::MAX) {
                    return ['failure', sprintf($this->txt('config_checks_max'), ilLearningPageAssistantChecks::MAX)];
                }
                $key = ilLearningPageAssistantChecks::save('', $kind, $title, $category, $prompt, true);
                $DIC->ctrl()->setParameter($this, 'xlpa_check', $key);
                return ['success', $this->txt('config_checks_created')];
            }
            if ($key === '') {
                return ['failure', $this->txt('config_checks_failed')];
            }
            ilLearningPageAssistantChecks::save($key, $kind, $title, $category, $prompt, $active);
            $DIC->ctrl()->setParameter($this, 'xlpa_check', $key);
            return ['success', $this->txt('config_checks_saved')];
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant checks: ' . $error->getMessage());
            return ['failure', $this->txt('config_checks_failed') . ' (' . $error->getMessage() . ')'];
        }
    }

    private function saveTrace(ilSetting $settings, array $body): array
    {
        $days = filter_var($body['trace_retention_days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
        if ($days === false) {
            return ['failure', $this->txt('config_trace_retention_invalid')];
        }
        $settings->set('trace_enabled', ($body['trace_enabled'] ?? '') === '1' ? '1' : '0');
        $settings->set('trace_retention_days', (string) $days);
        ilLearningPageAssistantTrace::prune();
        return ['success', $this->txt('config_trace_saved')];
    }

    /** The whole run history with the prompt texts as a JSON file, e.g. to evaluate it elsewhere. */
    private function exportTraces(): never
    {
        $payload = json_encode(ilLearningPageAssistantTrace::export(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="learning-page-history-' . date('Y-m-d') . '.json"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $payload . "\n";
        exit;
    }

    private function clearTraces(): array
    {
        ilLearningPageAssistantTrace::clear();
        return ['success', $this->txt('config_trace_cleared')];
    }

    /** The display name of a prompt in the run history: the label of its field in the administration, if it has one. */
    private function promptName(string $name): string
    {
        if (isset(self::PROMPTS[$name])) {
            return $this->txt(self::PROMPTS[$name][0]);
        }
        // The prompt of a check is named by the check.
        if (str_starts_with($name, 'page_check_prompt_')) {
            $check = ilLearningPageAssistantChecks::get(ilLearningPageAssistantChecks::key(substr($name, strlen('page_check_prompt_'))));
            if ($check !== null) {
                return sprintf($this->txt('config_check_prompt_name'), $check['title']);
            }
        }
        // The prompt of a further page plan is named by the page plan.
        if (str_starts_with($name, 'page_plan_prompt_')) {
            $plan = ilLearningPageAssistantPagePlans::get(ilLearningPageAssistantPagePlans::key(substr($name, strlen('page_plan_prompt_'))));
            if ($plan !== null) {
                return sprintf($this->txt('config_page_plan_prompt_name'), $plan['title']);
            }
        }
        return $name;
    }

    /** Steps of a run that the history names (see the "_phase" of the AI requests in ilLearningPageAssistantChatGUI). */
    private const PHASES = ['page_plan_choice', 'page_plan', 'page_rebuild', 'classification', 'audit', 'revision', 'draft', 'explanation', 'chat',
        'level', 'review', 'review_revision', 'block_split', 'block_conversion', 'block_fix', 'logic_review', 'image_question',
        'checklist', 'learner_chat', 'proposal_interpretation', 'answer_identification', 'page_check',
        'page_solution_detect', 'page_solution_create', 'page_kind', 'optimize_plan', 'level_adapt', 'graphic', 'graphic_check', 'graphic_insert'];

    /** The readable name of a step of a run; an unknown one keeps its technical name. */
    private function phaseName(string $phase): string
    {
        return in_array($phase, self::PHASES, true) ? $this->txt('config_trace_phase_' . $phase) : $phase;
    }

    /**
     * The tab "History": settings, the list of recent actions with their rating, the use and rating per prompt, and
     * for a chosen action every detail (prompts, AI requests, messages, result, rating).
     */
    private function renderTrace(Closure $e, Closure $t, string $box, string $action, string $token): string
    {
        global $DIC;
        if (!ilLearningPageAssistantTrace::available()) {
            return '<h2>' . $t('config_tab_trace') . '</h2><p>' . $t('config_log_unavailable') . '</p>';
        }
        $query = $DIC->http()->wrapper()->query();
        $string = $DIC->refinery()->kindlyTo()->string();
        $chosen = $query->has('xlpa_trace') ? $query->retrieve('xlpa_trace', $string) : '';
        if (preg_match('/^[A-Za-z0-9-]{8,40}$/', $chosen)) {
            return $this->renderTraceDetail($e, $t, $box, $chosen);
        }
        $filter = $query->has('xlpa_trace_filter') ? $query->retrieve('xlpa_trace_filter', $string) : '';
        $filter = in_array($filter, ['feedback', 'negative'], true) ? $filter : '';
        $ctrl = $DIC->ctrl();
        $link = function (string $parameter, string $value) use ($ctrl, $e): string {
            $ctrl->setParameter($this, $parameter, $value);
            $url = $ctrl->getLinkTarget($this, 'configure');
            $ctrl->setParameter($this, $parameter, null);
            return $e($url);
        };

        // Settings.
        $enabled = ilLearningPageAssistantTrace::enabled() ? ' checked' : '';
        $days = ilLearningPageAssistantTrace::retentionDays();
        $html = <<<HTML
            <h2>{$t('config_tab_trace')}</h2>
            <p class="help-block">{$t('config_trace_info')}</p>
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <label><input type="checkbox" name="trace_enabled" value="1"{$enabled}> {$t('config_trace_enabled')}</label>
                <div class="form-inline" style="margin:.5rem 0">
                    <label for="xlpa-trace-days">{$t('config_trace_retention')}</label>
                    <input class="form-control" id="xlpa-trace-days" type="number" min="1" max="3650" name="trace_retention_days" value="{$days}" style="width:6rem">
                </div>
                <button class="btn btn-primary" name="cmd[saveTrace]" type="submit">{$t('config_save')}</button>
            </form>
            HTML;

        // Recent actions.
        $filters = '';
        foreach (['' => 'config_trace_filter_all', 'feedback' => 'config_trace_filter_feedback', 'negative' => 'config_trace_filter_negative'] as $value => $label) {
            $filters .= '<a class="btn btn-' . ($value === $filter ? 'primary' : 'default') . ' btn-sm" href="'
                . $link('xlpa_trace_filter', $value) . '">' . $t($label) . '</a> ';
        }
        $titles = [];
        $rows = '';
        foreach (ilLearningPageAssistantTrace::interactions($filter) as $entry) {
            $place = $entry['ref_id'] . '/' . $entry['page_id'];
            $titles[$place] ??= trim(($entry['ref_id'] > 0 ? ilObject::_lookupTitle(ilObject::_lookupObjId($entry['ref_id'])) : '')
                . ($entry['page_id'] > 0 ? ' › ' . ilLMObject::_lookupTitle($entry['page_id']) : ''));
            $rating = match (true) {
                $entry['rating'] > 0 => '👍',
                $entry['rating'] < 0 => '👎',
                default => '',
            };
            $rows .= '<tr><td style="white-space:nowrap"><a href="' . $link('xlpa_trace', $entry['interaction']) . '">'
                . $e(date('Y-m-d H:i', $entry['created'])) . '</a></td>'
                . '<td>' . $e((string) ilObjUser::_lookupLogin($entry['usr_id'])) . '</td>'
                . '<td>' . $e($titles[$place]) . '</td>'
                . '<td><code>' . $e(implode(', ', array_unique($entry['actions']))) . '</code></td>'
                . '<td style="text-align:right">' . $entry['requests'] . '</td>'
                . '<td style="text-align:right;white-space:nowrap">' . $e(number_format($entry['duration'] / 1000, 1)) . ' s</td>'
                . '<td style="color:#c62828">' . ($entry['errors'] > 0 ? $entry['errors'] : '') . '</td>'
                . '<td>' . $rating . '</td>'
                . '<td>' . $e(mb_strimwidth($entry['feedback'], 0, 160, '…')) . '</td></tr>';
        }
        $html .= '<h3>' . $t('config_trace_recent') . '</h3><div style="margin-bottom:.5rem">' . $filters . '</div>';
        $html .= $rows === '' ? '<p>' . $t('config_trace_empty') . '</p>' : <<<HTML
            <table class="table table-condensed table-striped">
                <thead><tr><th>{$t('config_log_time')}</th><th>{$t('config_log_user')}</th><th>{$t('config_trace_page')}</th>
                    <th>{$t('config_trace_actions')}</th><th>{$t('config_trace_requests')}</th><th>{$t('config_trace_duration')}</th>
                    <th>{$t('config_trace_errors')}</th><th>{$t('config_trace_rating')}</th><th>{$t('config_trace_comment')}</th></tr></thead>
                <tbody>{$rows}</tbody>
            </table>
            HTML;

        // Use and rating per prompt.
        $rows = '';
        foreach (ilLearningPageAssistantTrace::promptStatistics() as $entry) {
            $rows .= '<tr><td>' . $e($this->promptName($entry['name'])) . ($this->promptName($entry['name']) !== $entry['name']
                    ? ' <small><code>' . $e($entry['name']) . '</code></small>' : '') . '</td>'
                . '<td style="text-align:right">' . $entry['uses'] . '</td>'
                . '<td style="text-align:right">' . $entry['up'] . '</td>'
                . '<td style="text-align:right;color:' . ($entry['down'] > 0 ? '#c62828' : 'inherit') . '">' . $entry['down'] . '</td>'
                . '<td style="text-align:right">' . $entry['comments'] . '</td>'
                . '<td style="text-align:right">' . $entry['versions'] . '</td></tr>';
        }
        if ($rows !== '') {
            $html .= <<<HTML
                <h3>{$t('config_trace_prompts')}</h3>
                <p class="help-block">{$t('config_trace_prompts_info')}</p>
                <table class="table table-condensed table-striped">
                    <thead><tr><th>{$t('config_trace_prompt')}</th><th>{$t('config_trace_uses')}</th><th>👍</th><th>👎</th>
                        <th>{$t('config_trace_comments')}</th><th>{$t('config_trace_versions')}</th></tr></thead>
                    <tbody>{$rows}</tbody>
                </table>
                HTML;
        }

        return $html . <<<HTML
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <p>{$t('config_trace_export_info')}</p>
                <button class="btn btn-default" name="cmd[exportTraces]" type="submit">{$t('config_trace_export')}</button>
                <button class="btn btn-default" name="cmd[clearTraces]" type="submit" onclick="return confirm('{$t('config_trace_clear_confirm')}');">{$t('config_trace_clear')}</button>
            </form>
            HTML;
    }

    /** Every detail of one action: its requests to the plugin with prompts, AI requests, messages, result and rating. */
    private function renderTraceDetail(Closure $e, Closure $t, string $box, string $interaction): string
    {
        global $DIC;
        $ctrl = $DIC->ctrl();
        $back = $e($ctrl->getLinkTarget($this, 'configure'));
        $traces = ilLearningPageAssistantTrace::interaction($interaction);
        $html = '<h2>' . $t('config_tab_trace') . '</h2><p><a href="' . $back . '">← ' . $t('config_trace_back') . '</a></p>';
        if ($traces === []) {
            return $html . '<p>' . $t('config_trace_empty') . '</p>';
        }
        $pre = static fn(string $text): string => '<pre style="white-space:pre-wrap;max-height:30rem;overflow:auto">' . $text . '</pre>';
        $details = static fn(string $summary, string $content, bool $open = false): string
            => '<details' . ($open ? ' open' : '') . ' style="margin:.25rem 0"><summary>' . $summary . '</summary>' . $content . '</details>';
        $json = static fn(mixed $value): string => is_string($value) ? $value
            : (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // The rating is the same on every trace of the action.
        $first = $traces[0];
        $rating = $first['rating'] > 0 ? '👍 ' . $t('run_feedback_good') : ($first['rating'] < 0 ? '👎 ' . $t('run_feedback_bad') : '');
        $html .= '<div style="' . $box . '"><p><strong>' . $e(date('Y-m-d H:i:s', $first['created'])) . '</strong> · '
            . $e((string) ilObjUser::_lookupLogin($first['usr_id'])) . ' · '
            . $e(trim(($first['ref_id'] > 0 ? ilObject::_lookupTitle(ilObject::_lookupObjId($first['ref_id'])) : '')
                . ($first['page_id'] > 0 ? ' › ' . ilLMObject::_lookupTitle($first['page_id']) : ''))) . '</p>'
            . '<p><strong>' . $t('config_trace_rating') . ':</strong> ' . ($rating !== '' ? $rating : $t('config_trace_no_rating'))
            . ((string) $first['feedback'] !== '' ? '</p>' . $pre($e((string) $first['feedback'])) : '</p>') . '</div>';

        foreach ($traces as $number => $trace) {
            $html .= '<div style="' . $box . '"><h3 style="margin-top:0">' . ($number + 1) . '. <code>' . $e($trace['action']) . '</code>'
                . ' <small>HTTP ' . $trace['status'] . ' · ' . $e(number_format($trace['duration'] / 1000, 1)) . ' s</small></h3>';
            // Prompts with the version that applied.
            $prompts = '';
            foreach (is_array($trace['prompts']) ? $trace['prompts'] : [] as $name => $sha) {
                $version = ilLearningPageAssistantTrace::promptVersion((string) $sha);
                $prompts .= $details($e($this->promptName((string) $name)) . ' <small><code>' . $e((string) $name) . '</code></small>',
                    $pre($e($version['text'] ?? $this->txt('config_trace_prompt_removed'))));
            }
            if ($prompts !== '') {
                $html .= '<h4>' . $t('config_trace_prompts_used') . '</h4>' . $prompts;
            }
            // AI requests in order.
            foreach (is_array($trace['requests']) ? $trace['requests'] : [] as $index => $request) {
                // The phase names the step of the run (page plan, draft, review ...); older entries have none.
                $phase = (string) ($request['phase'] ?? '');
                $summary = $t('config_trace_ai_request') . ' ' . ($index + 1)
                    . ($phase !== '' ? ' <strong>' . $e($this->phaseName($phase)) . '</strong>' : '')
                    . ': ' . $e((string) $request['model']) . ' · '
                    . $e((string) $request['seconds']) . ' s · ' . (int) $request['tokens_in'] . ' / ' . (int) $request['tokens_out'] . ' Tokens'
                    . ((string) $request['error'] !== '' ? ' · <span style="color:#c62828">' . $e((string) $request['error']) . '</span>' : '');
                // The prompts this request contains, each with the version that applied.
                $requestPrompts = '';
                foreach (is_array($request['prompts'] ?? null) ? $request['prompts'] : [] as $name => $sha) {
                    $requestPrompts .= '<li>' . $e($this->promptName((string) $name)) . ' <small><code>' . $e((string) $name)
                        . '</code> · ' . $e(substr((string) $sha, 0, 8)) . '</small></li>';
                }
                if (isset($request['prompts'])) {
                    $summary .= ' · ' . count($request['prompts']) . ' ' . $t('config_trace_request_prompt_count');
                }
                $html .= $details($summary,
                    (isset($request['prompts']) ? '<p><strong>' . $t('config_trace_request_prompts') . '</strong></p>'
                        . ($requestPrompts !== '' ? '<ul>' . $requestPrompts . '</ul>' : '<p>' . $t('config_trace_request_prompts_none') . '</p>') : '')
                    . $details($t('config_trace_instructions'), $pre($e((string) $request['instructions'])))
                    . $details($t('config_trace_input'), $pre($e((string) $request['input'])))
                    . $details($t('config_trace_answer'), $pre($e((string) ($request['answer'] ?? ''))), true));
            }
            // Messages of the plugin log during the request.
            $notes = '';
            foreach (is_array($trace['notes']) ? $trace['notes'] : [] as $note) {
                $notes .= '<li style="color:' . (($note['level'] ?? '') === 'error' ? '#c62828' : '#b26a00') . '">'
                    . $e((string) ($note['message'] ?? '')) . '</li>';
            }
            if ($notes !== '') {
                $html .= '<h4>' . $t('config_trace_notes') . '</h4><ul>' . $notes . '</ul>';
            }
            $html .= $details($t('config_trace_request'), $pre($e($json($trace['request']))))
                . $details($t('config_trace_result'), $pre($e($json($trace['result'])))) . '</div>';
        }
        return $html;
    }

    private function clearLog(): array
    {
        ilLearningPageAssistantLog::clear();
        return ['success', $this->txt('config_log_cleared')];
    }

    /**
     * The log tab: the newest entries of the plugin log (errors, warnings and activity), newest first, with a filter
     * by level and a button that clears the log.
     */
    private function renderLog(Closure $e, Closure $t, string $box, string $action, string $token): string
    {
        global $DIC;
        if (!ilLearningPageAssistantLog::available()) {
            return '<h2>' . $t('config_tab_log') . '</h2><p>' . $t('config_log_unavailable') . '</p>';
        }
        $query = $DIC->http()->wrapper()->query();
        $level = $query->has('xlpa_log_level')
            ? $query->retrieve('xlpa_log_level', $DIC->refinery()->kindlyTo()->string()) : '';
        $levels = [ilLearningPageAssistantLog::ERROR, ilLearningPageAssistantLog::WARNING, ilLearningPageAssistantLog::INFO];
        $level = in_array($level, $levels, true) ? $level : '';

        // Filter links: all entries or one level, each with its number of entries.
        $counts = ilLearningPageAssistantLog::counts();
        $ctrl = $DIC->ctrl();
        $filters = '';
        foreach (array_merge([''], $levels) as $option) {
            $ctrl->setParameter($this, 'xlpa_log_level', $option);
            $label = $option === '' ? $t('config_log_all') . ' (' . array_sum($counts) . ')'
                : $t('config_log_level_' . $option) . ' (' . ($counts[$option] ?? 0) . ')';
            $filters .= '<a class="btn btn-' . ($option === $level ? 'primary' : 'default') . ' btn-sm" href="'
                . $e($ctrl->getLinkTarget($this, 'configure')) . '">' . $label . '</a> ';
        }
        $ctrl->setParameter($this, 'xlpa_log_level', null);

        $colors = [ilLearningPageAssistantLog::ERROR => '#c62828', ilLearningPageAssistantLog::WARNING => '#b26a00',
            ilLearningPageAssistantLog::INFO => '#555'];
        $logins = [];
        $rows = '';
        foreach (ilLearningPageAssistantLog::entries($level !== '' ? $level : null) as $entry) {
            $user = $entry['usr_id'];
            $logins[$user] ??= $user > 0 ? (string) ilObjUser::_lookupLogin($user) : '';
            $rows .= '<tr><td style="white-space:nowrap">' . $e(date('Y-m-d H:i:s', $entry['created'])) . '</td>'
                . '<td style="color:' . ($colors[$entry['level']] ?? '#555') . ';white-space:nowrap">'
                . $t('config_log_level_' . $entry['level']) . '</td>'
                . '<td>' . $e($logins[$user]) . '</td>'
                . '<td style="word-break:break-word"><code style="white-space:pre-wrap;background:none;color:inherit">'
                . $e($entry['message']) . '</code></td></tr>';
        }
        $table = $rows === '' ? '<p>' . $t('config_log_empty') . '</p>' : <<<HTML
            <table class="table table-condensed table-striped">
                <thead><tr><th>{$t('config_log_time')}</th><th>{$t('config_log_level')}</th><th>{$t('config_log_user')}</th><th>{$t('config_log_message')}</th></tr></thead>
                <tbody>{$rows}</tbody>
            </table>
            HTML;
        return <<<HTML
            <h2>{$t('config_tab_log')}</h2>
            <p class="help-block">{$t('config_log_info')}</p>
            <div style="margin-bottom:1rem">{$filters}</div>
            {$table}
            <form method="post" action="{$action}" style="{$box}" onsubmit="return confirm('{$t('config_log_clear_confirm')}');">
                <input type="hidden" name="csrf" value="{$token}">
                <button class="btn btn-default" name="cmd[clearLog]" type="submit">{$t('config_log_clear')}</button>
            </form>
            HTML;
    }

    private function clearFeedback(): array
    {
        ilLearningPageAssistantFeedback::clear();
        return ['success', $this->txt('config_feedback_cleared')];
    }

    private function txt(string $key): string
    {
        return $this->getPluginObject()->txt($key);
    }

    /** The connection chosen on the connection tab (query parameter xlpa_connection): an id, "new" or the active one. */
    private function chosenConnection(): string
    {
        global $DIC;
        $query = $DIC->http()->wrapper()->query();
        $id = $query->has('xlpa_connection') ? $query->retrieve('xlpa_connection', $DIC->refinery()->kindlyTo()->string()) : '';
        return $id === 'new' || ilLearningPageAssistantConnections::get($id) !== null ? $id : ilLearningPageAssistantConnections::active()['id'];
    }

    /** Keeps the chosen connection on the page that follows a command. */
    private function keepConnection(string $id): void
    {
        global $DIC;
        $DIC->ctrl()->setParameter($this, 'xlpa_connection', $id);
    }

    /**
     * Stores a new or changed connection. If its provider, address or key changed, or no models are known yet, the
     * service is asked for its models right away, so that the model list shows what it offers.
     */
    private function saveConnection(array $body): array
    {
        $id = (string) ($body['connection_id'] ?? '');
        $existing = ilLearningPageAssistantConnections::get($id);
        if ($existing === null && count(ilLearningPageAssistantConnections::all()) >= ilLearningPageAssistantConnections::MAX) {
            return ['failure', sprintf($this->txt('config_connection_limit'), ilLearningPageAssistantConnections::MAX)];
        }
        $providers = ilLearningPageAssistantAiCatalog::providers();
        $provider = isset($providers[$body['ai_provider'] ?? '']) ? (string) $body['ai_provider'] : (string) array_key_first($providers);
        $baseUrl = trim((string) ($body['ai_base_url'] ?? ''));
        if ($baseUrl !== '' && (!filter_var($baseUrl, FILTER_VALIDATE_URL) || !preg_match('~^https://~i', $baseUrl))) {
            return ['failure', $this->txt('config_url_invalid')];
        }
        // A provider without an address in the catalog (an OpenAI-compatible service) needs the address of the connection.
        if ($baseUrl === '' && $providers[$provider]['url'] === '') {
            return ['failure', $this->txt('config_base_url_required')];
        }
        $model = trim((string) ($body['ai_model'] ?? ''));
        $planModel = trim((string) ($body['plan_model'] ?? ''));
        foreach ([$model, $planModel] as $name) {
            if ($name !== '' && !ilLearningPageAssistantConnections::validModel($name)) {
                return ['failure', $this->txt('config_model_invalid')];
            }
        }
        $apiKey = trim((string) ($body['ai_key'] ?? ''));
        if ($apiKey !== '' && (strlen($apiKey) > 1024 || preg_match('/\s/', $apiKey))) {
            return ['failure', $this->txt('config_key_invalid')];
        }
        // The id of a key ("Tracking ID", key_…) is no key: requests with it would only be refused.
        if (str_starts_with($apiKey, 'key_')) {
            return ['failure', $this->txt('config_key_is_id')];
        }
        // A model of another provider does not fit any more.
        $providerChanged = $existing !== null && $existing['provider'] !== $provider;
        $connection = ilLearningPageAssistantConnections::put([
            'id' => $existing['id'] ?? ilLearningPageAssistantConnections::newId(),
            'name' => (string) ($body['connection_name'] ?? ''),
            'provider' => $provider,
            'base_url' => $baseUrl,
            'model' => $providerChanged ? '' : $model,
            'plan_model' => $providerChanged ? '' : $planModel,
            'effort' => (string) ($body['ai_effort'] ?? ''),
        ]);
        $this->keepConnection($connection['id']);
        ilLearningPageAssistantConnections::setDataNote($connection['id'], (string) ($body['ai_data_note'] ?? ''));
        if ($apiKey !== '' && !ilLearningPageAssistantCredential::save($apiKey, ilLearningPageAssistantConnections::keyField($connection['id']))) {
            return ['failure', $this->txt('config_key_encryption_missing')];
        }
        // Saving the connection starts afresh: what the service refused before (key, credit, limit) is no longer shown
        // as current; the next request or "Verbindung jetzt prüfen" tells the state again.
        ilLearningPageAssistantConnections::clearProblem($connection['id']);
        $message = $this->txt('config_connection_saved');
        if ($apiKey !== '') {
            $message .= ' ' . sprintf($this->txt('config_key_saved'),
                (string) ilLearningPageAssistantCredential::hint(ilLearningPageAssistantConnections::keyField($connection['id'])));
        }
        if ($existing === null || $providerChanged || $apiKey !== '' || $existing['base_url'] !== $baseUrl
            || ilLearningPageAssistantConnections::models($connection['id'])['models'] === []) {
            $message .= ' ' . $this->refreshModels($connection['id'])[1];
        }
        return ['success', $message];
    }

    /** Asks the service of a connection for its models and their capabilities and stores them. */
    private function refreshModels(string $id): array
    {
        $connection = ilLearningPageAssistantConnections::get($id);
        $key = $connection === null ? null : ilLearningPageAssistantCredential::load(ilLearningPageAssistantConnections::keyField($id));
        if ($connection === null || $key === null) {
            return ['failure', $this->txt('config_models_no_key')];
        }
        $this->keepConnection($id);
        $models = ilLearningPageAssistantAi::models($connection, $key);
        if ($models === null || $models === []) {
            return ['failure', $this->txt('config_models_failed')];
        }
        ilLearningPageAssistantConnections::setModels($id, $models);
        // Without a chosen model the connection takes the recommended one, if the service offers it.
        $ids = array_column($models, 'id');
        if ($connection['model'] === '' || !in_array($connection['model'], $ids, true)) {
            // The model the catalog names for the provider.
            $preferred = ilLearningPageAssistantAiCatalog::provider($connection['provider'])['model'];
            if ($connection['model'] === '' || ilLearningPageAssistantAi::format($connection) === 'anthropic') {
                $connection['model'] = in_array($preferred, $ids, true) ? $preferred : $ids[0];
                ilLearningPageAssistantConnections::put($connection);
            }
        }
        ilLearningPageAssistantLog::info('Models of connection "' . $connection['name'] . '" detected: ' . count($models));
        return ['success', sprintf($this->txt('config_models_found'), count($models))];
    }

    /**
     * Saves the tab "KI-Modelle": the services (id, name, interface, address, starting model) and the rules for their
     * models, row by row as in the form; a row marked for removal and an empty new row are left out. A service a
     * connection uses cannot be removed.
     */
    private function saveCatalog(array $body): array
    {
        $rows = static fn(string $field): array => is_array($body[$field] ?? null) ? $body[$field] : [];
        $used = array_column(ilLearningPageAssistantConnections::all(), 'provider');
        $providers = [];
        foreach ($rows('catalog_provider') as $row) {
            if (!is_array($row) || trim((string) ($row['id'] ?? '')) === '') {
                continue;
            }
            if (!empty($row['remove'])) {
                if (in_array($row['id'], $used, true)) {
                    return ['failure', sprintf($this->txt('config_catalog_provider_used'), $row['id'])];
                }
                continue;
            }
            $providers[] = ['id' => $row['id'], 'name' => $row['name'] ?? '', 'format' => $row['format'] ?? '',
                'url' => $row['url'] ?? '', 'model' => $row['model'] ?? ''];
        }
        $flag = static fn(mixed $value): ?bool => match ((string) $value) { 'yes' => true, 'no' => false, default => null };
        $models = [];
        foreach ($rows('catalog_model') as $row) {
            if (!is_array($row) || trim((string) ($row['match'] ?? '')) === '' || !empty($row['remove'])) {
                continue;
            }
            if (!ilLearningPageAssistantAiCatalog::validPattern(trim((string) $row['match']))) {
                return ['failure', sprintf($this->txt('config_catalog_pattern_invalid'), $row['match'])];
            }
            $rule = ['match' => $row['match'], 'provider' => $row['provider'] ?? ''];
            foreach (ilLearningPageAssistantAiCatalog::PROPERTIES as $property) {
                $rule[$property] = $flag($row[$property] ?? '');
            }
            $models[] = $rule;
        }
        $catalog = ilLearningPageAssistantAiCatalog::normalize(['providers' => $providers, 'models' => $models]);
        if ($catalog === null || count($catalog['providers']) !== count($providers) || array_diff($used, array_column($catalog['providers'], 'id'))) {
            return ['failure', $this->txt('config_catalog_invalid')];
        }
        ilLearningPageAssistantAiCatalog::save($catalog);
        return ['success', $this->txt('config_catalog_saved')];
    }

    /** The tab "KI-Modelle": services and rules for their models, each list with an empty row for a new entry. */
    private function renderCatalog(Closure $e, Closure $t, string $box, string $action, string $token): string
    {
        $catalog = ilLearningPageAssistantAiCatalog::get();
        // Patterns are often regular expressions; braces, dollar signs and backslashes go to the page as character
        // references, so that the template of ILIAS takes none of them for its own placeholders.
        $value = static fn(string $text): string => strtr($e($text), ['{' => '&#123;', '}' => '&#125;', '$' => '&#36;', '\\' => '&#92;']);
        $providerRows = '';
        foreach ([...$catalog['providers'], ['id' => '', 'name' => '', 'format' => 'chat', 'url' => '', 'model' => '']] as $index => $provider) {
            $options = '';
            foreach (ilLearningPageAssistantAiCatalog::FORMATS as $format) {
                $options .= '<option value="' . $format . '"' . ($provider['format'] === $format ? ' selected' : '') . '>'
                    . $t('config_catalog_format_' . $format) . '</option>';
            }
            $name = 'catalog_provider[' . $index . ']';
            $providerRows .= '<tr>'
                . '<td><input class="form-control input-sm" name="' . $name . '[id]" maxlength="24" value="' . $e($provider['id']) . '"' . ($provider['id'] !== '' ? ' readonly' : '') . '></td>'
                . '<td><input class="form-control input-sm" name="' . $name . '[name]" maxlength="80" value="' . $e($provider['name']) . '"></td>'
                . '<td><select class="form-control input-sm" name="' . $name . '[format]">' . $options . '</select></td>'
                . '<td><input class="form-control input-sm" name="' . $name . '[url]" maxlength="300" value="' . $e($provider['url']) . '"></td>'
                . '<td><input class="form-control input-sm" name="' . $name . '[model]" maxlength="100" value="' . $e($provider['model']) . '"></td>'
                . '<td>' . ($provider['id'] !== '' ? '<input type="checkbox" name="' . $name . '[remove]" value="1" aria-label="' . $t('config_catalog_remove') . '">' : '') . '</td></tr>';
        }
        $providerChoice = static function (string $chosen) use ($catalog, $e, $t): string {
            $options = '<option value="">' . $t('config_catalog_all_providers') . '</option>';
            foreach ($catalog['providers'] as $provider) {
                $options .= '<option value="' . $e($provider['id']) . '"' . ($provider['id'] === $chosen ? ' selected' : '') . '>' . $e($provider['name']) . '</option>';
            }
            return $options;
        };
        $flag = static function (string $name, ?bool $value) use ($t): string {
            $html = '<select class="form-control input-sm" name="' . $name . '">';
            foreach (['' => '–', 'yes' => $t('config_catalog_yes'), 'no' => $t('config_catalog_no')] as $key => $label) {
                $selected = ($key === '' && $value === null) || ($key === 'yes' && $value === true) || ($key === 'no' && $value === false);
                $html .= '<option value="' . $key . '"' . ($selected ? ' selected' : '') . '>' . $label . '</option>';
            }
            return $html . '</select>';
        };
        $modelRows = '';
        $empty = array_fill_keys(ilLearningPageAssistantAiCatalog::PROPERTIES, null);
        foreach ([...$catalog['models'], ['match' => '', 'provider' => ''] + $empty] as $index => $rule) {
            $name = 'catalog_model[' . $index . ']';
            $cells = '';
            foreach (ilLearningPageAssistantAiCatalog::PROPERTIES as $property) {
                $cells .= '<td>' . $flag($name . '[' . $property . ']', $rule[$property]) . '</td>';
            }
            $modelRows .= '<tr>'
                . '<td><input class="form-control input-sm" name="' . $name . '[match]" maxlength="300" value="' . $value($rule['match']) . '"></td>'
                . '<td><select class="form-control input-sm" name="' . $name . '[provider]">' . $providerChoice($rule['provider']) . '</select></td>'
                . $cells
                . '<td>' . ($rule['match'] !== '' ? '<input type="checkbox" name="' . $name . '[remove]" value="1" aria-label="' . $t('config_catalog_remove') . '">' : '') . '</td></tr>';
        }
        $propertyHeads = '';
        foreach (ilLearningPageAssistantAiCatalog::PROPERTIES as $property) {
            $propertyHeads .= '<th>' . $t('config_catalog_' . $property) . '</th>';
        }
        return <<<HTML
            <h2>{$t('config_tab_models')}</h2>
            <p class="help-block">{$t('config_catalog_info')}</p>
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <h3 style="margin-top:0">{$t('config_catalog_providers')}</h3>
                <p class="help-block">{$t('config_catalog_providers_info')}</p>
                <div class="table-responsive"><table class="table table-condensed">
                    <thead><tr><th>{$t('config_catalog_id')}</th><th>{$t('config_catalog_name')}</th><th>{$t('config_catalog_format')}</th>
                        <th>{$t('config_catalog_url')}</th><th>{$t('config_catalog_model')}</th><th>{$t('config_catalog_remove')}</th></tr></thead>
                    <tbody>{$providerRows}</tbody>
                </table></div>
                <h3>{$t('config_catalog_models')}</h3>
                <p class="help-block">{$t('config_catalog_models_info')}</p>
                <div class="table-responsive"><table class="table table-condensed">
                    <thead><tr><th>{$t('config_catalog_match')}</th><th>{$t('config_catalog_provider')}</th>{$propertyHeads}<th>{$t('config_catalog_remove')}</th></tr></thead>
                    <tbody>{$modelRows}</tbody>
                </table></div>
                <button class="btn btn-primary" name="cmd[saveCatalog]" type="submit">{$t('config_save')}</button>
                <button class="btn btn-default" name="cmd[resetCatalog]" type="submit" onclick="return confirm('{$t('config_catalog_reset_confirm')}');">{$t('config_catalog_reset_button')}</button>
            </form>
            HTML;
    }

    private function activateConnection(array $body): array
    {
        $id = (string) ($body['connection_id'] ?? '');
        if (!ilLearningPageAssistantConnections::activate($id)) {
            return ['failure', $this->txt('config_connection_unknown')];
        }
        $this->keepConnection($id);
        return ['success', sprintf($this->txt('config_connection_activated'), ilLearningPageAssistantConnections::get($id)['name'])];
    }

    private function deleteConnection(array $body): array
    {
        return ilLearningPageAssistantConnections::delete((string) ($body['connection_id'] ?? ''))
            ? ['success', $this->txt('config_connection_deleted')]
            : ['failure', $this->txt('config_connection_delete_denied')];
    }

    private function savePagePlan(ilSetting $settings, array $body): array
    {
        $settings->set('page_plan', ($body['page_plan'] ?? '') === '1' ? '1' : '0');
        // Whether a draft is compared with the saved page before saving (warning "content missing in the draft").
        $settings->set('loss_check', ($body['loss_check'] ?? '') === '1' ? '1' : '0');
        return ['success', $this->txt('config_page_plan_saved')];
    }

    /**
     * The pattern tab: all pattern pages one below the other, each with its title, its description, its presentation,
     * the outline the AI sees and the buttons for editing or deleting it; below them the form for a new pattern page.
     */
    /**
     * The tab "Page plans": which page plan lays out the pages of a PDF on import (a fixed one, or the AI picks by the
     * purposes), the prompt for that choice, and one box per page plan with name, purpose and prompt.
     */
    private function renderPagePlans(Closure $e, Closure $t, string $box, string $action, string $token): string
    {
        $plans = ilLearningPageAssistantPagePlans::all();
        $active = ilLearningPageAssistantPagePlans::active();
        $limit = self::PROMPT_LIMIT;
        $hidden = static fn(string $key): string => '<input type="hidden" name="csrf" value="' . $token . '">'
            . '<input type="hidden" name="page_plan_key" value="' . $e($key) . '">';
        // Name, purpose and prompt of a page plan, with ids of their own for each box.
        $fields = static function (string $id, array $plan) use ($e, $t, $limit): string {
            $title = $e($plan['title']);
            $description = $e($plan['description']);
            $prompt = $e($plan['prompt']);
            $titleLimit = ilLearningPageAssistantPagePlans::TITLE_LIMIT;
            $descriptionLimit = ilLearningPageAssistantPagePlans::DESCRIPTION_LIMIT;
            // The pattern page of the page plan: chosen here, or by default the one with the same title (which the
            // first option names, so that it is always visible which pattern page applies).
            $chosen = (string) ($plan['pattern'] ?? '');
            $byName = isset($plan['key']) ? ilLearningPageAssistantPattern::forPagePlan((string) $plan['key']) : null;
            $byNameTitle = $chosen === '' && $byName !== null ? (string) (ilLearningPageAssistantPattern::get($byName)['title'] ?? '') : '';
            $patternOptions = '<option value=""' . ($chosen === '' ? ' selected' : '') . '>'
                . $e($byNameTitle !== '' ? sprintf(ilLearningPageAssistantPlugin::text('config_page_plans_pattern_same'), $byNameTitle)
                    : ilLearningPageAssistantPlugin::text('config_page_plans_pattern_none')) . '</option>';
            foreach (ilLearningPageAssistantPattern::all() as $pattern) {
                $patternOptions .= '<option value="' . $e($pattern['key']) . '"' . ($chosen === $pattern['key'] ? ' selected' : '') . '>'
                    . $e($pattern['title']) . '</option>';
            }
            return <<<HTML
                <div class="form-group">
                    <label for="xlpa_page_plan_title_{$id}">{$t('config_page_plans_title')}</label>
                    <input class="form-control" id="xlpa_page_plan_title_{$id}" name="page_plan_title" maxlength="{$titleLimit}" value="{$title}" required>
                </div>
                <div class="form-group">
                    <label for="xlpa_page_plan_description_{$id}">{$t('config_page_plans_description')}</label>
                    <textarea class="form-control" id="xlpa_page_plan_description_{$id}" name="page_plan_description" rows="2" maxlength="{$descriptionLimit}">{$description}</textarea>
                    <p class="help-block">{$t('config_page_plans_description_info')}</p>
                </div>
                <div class="form-group">
                    <label for="xlpa_page_plan_pattern_{$id}">{$t('config_page_plans_pattern')}</label>
                    <select class="form-control" id="xlpa_page_plan_pattern_{$id}" name="page_plan_pattern">{$patternOptions}</select>
                    <p class="help-block">{$t('config_page_plans_pattern_info')}</p>
                </div>
                <div class="form-group">
                    <label for="xlpa_page_plan_prompt_{$id}">{$t('config_page_plans_prompt')}</label>
                    <textarea class="form-control" id="xlpa_page_plan_prompt_{$id}" name="page_plan_prompt" rows="14" maxlength="{$limit}" required>{$prompt}</textarea>
                </div>
                HTML;
        };
        $deleteConfirm = $e(json_encode($this->txt('config_page_plans_delete_confirm'), JSON_UNESCAPED_UNICODE) ?: '""');
        // Every page plan in its own box with a coloured head, as on the tab of the pattern pages.
        $colours = ['#2e6da4', '#5b8a3c', '#b35c1e', '#7a4f9a', '#1f8a8a', '#a8323e'];
        $boxes = '';
        foreach ($plans as $index => $plan) {
            $key = $plan['key'];
            $id = $e($key);
            $colour = $colours[$index % count($colours)];
            $number = $index + 1;
            $title = $e($plan['title']);
            $purpose = $e($plan['description']);
            // The head names the pattern page that shapes the pages of this page plan.
            $patternKey = ilLearningPageAssistantPattern::forPagePlan($key);
            $patternTitle = $patternKey !== null ? (string) (ilLearningPageAssistantPattern::get($patternKey)['title'] ?? '') : '';
            $purpose .= '<br>' . $e(sprintf(ilLearningPageAssistantPlugin::text('config_page_plans_pattern_head'),
                $patternTitle !== '' ? $patternTitle : ilLearningPageAssistantPlugin::text('config_page_plans_pattern_none')));
            $badge = $active === $key
                ? ' <span class="label label-success" style="font-size:.6em;vertical-align:middle">' . $t('config_page_plans_active_badge') . '</span>' : '';
            $standardInfo = $key === ilLearningPageAssistantPagePlans::STANDARD
                ? '<p class="help-block">' . $t('config_page_plans_standard_info') . '</p>' : '';
            $deleteButton = $key !== ilLearningPageAssistantPagePlans::STANDARD
                ? '<button class="btn btn-link" name="cmd[deletePagePlanVariant]" type="submit" formnovalidate onclick="return confirm(' . $deleteConfirm . ');">'
                    . $t('config_page_plans_delete') . '</button>' : '';
            $boxes .= <<<HTML
                <section id="xlpa-page-plan-{$id}"
                    style="border:2px solid {$colour};border-radius:6px;margin:0 0 2rem;background:#fff;box-shadow:0 2px 6px rgba(0,0,0,.08);overflow:hidden">
                    <div style="background:{$colour};color:#fff;padding:.6rem 1rem;display:flex;gap:.75rem;align-items:baseline">
                        <span style="font-size:1.6rem;font-weight:700;line-height:1">{$number}</span>
                        <div>
                            <h3 style="margin:0;color:#fff">{$title}{$badge}</h3>
                            <div style="font-size:.9em;opacity:.9">{$purpose}</div>
                        </div>
                    </div>
                    <form method="post" action="{$action}" style="padding:.75rem 1rem">
                        {$hidden($key)}
                        {$standardInfo}
                        {$fields($id, $plan)}
                        <button class="btn btn-primary" name="cmd[savePagePlanVariant]" type="submit">{$t('config_save')}</button>
                        {$deleteButton}
                    </form>
                </section>
                HTML;
        }
        // A new page plan starts from the prompt of the standard page plan, so that only the differences need writing.
        $newPlan = count($plans) < ilLearningPageAssistantPagePlans::MAX ? <<<HTML
            <form method="post" action="{$action}" style="{$box}">
                {$hidden('')}
                <h3 style="margin-top:0">{$t('config_page_plans_new')}</h3>
                <p class="help-block">{$t('config_page_plans_new_info')}</p>
                {$fields('new', ['title' => '', 'description' => '', 'prompt' => $plans[0]['prompt']])}
                <button class="btn btn-primary" name="cmd[createPagePlanVariant]" type="submit">{$t('config_page_plans_create')}</button>
            </form>
            HTML : '<p class="help-block">' . $e(sprintf($this->txt('config_page_plans_max'), ilLearningPageAssistantPagePlans::MAX)) . '</p>';
        // The choice for the import: one page plan, or the AI picks (only with more than one page plan).
        $option = static fn(string $value, string $label, bool $selected): string
            => '<option value="' . $e($value) . '"' . ($selected ? ' selected' : '') . '>' . $e($label) . '</option>';
        $options = '';
        foreach ($plans as $plan) {
            $options .= $option($plan['key'], $plan['title'], $active === $plan['key']);
        }
        if (count($plans) > 1) {
            $options .= $option(ilLearningPageAssistantPagePlans::AUTO, $this->txt('config_page_plans_auto'), $active === ilLearningPageAssistantPagePlans::AUTO);
        }
        // The prompt with which the AI picks a page plan; it is only used with the automatic choice.
        $choicePrompt = $e(trim(ilLearningPageAssistantPlugin::storedPrompt('page_plan_choice_prompt')));
        return <<<HTML
            <h2>{$t('config_tab_page_plans')}</h2>
            <p class="help-block">{$t('config_page_plans_info')}</p>
            <form method="post" action="{$action}" style="{$box}">
                {$hidden('')}
                <div class="form-group">
                    <label for="xlpa_page_plan_active">{$t('config_page_plans_active')}</label>
                    <select class="form-control" id="xlpa_page_plan_active" name="page_plan_active" style="max-width:40rem">{$options}</select>
                    <p class="help-block">{$t('config_page_plans_active_info')}</p>
                </div>
                <button class="btn btn-primary" name="cmd[savePagePlanChoice]" type="submit">{$t('config_save')}</button>
            </form>
            <details style="{$box}">
                <summary>{$t('config_prompt_page_plan_choice')}</summary>
                <form method="post" action="{$action}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <p class="help-block">{$t('config_prompt_page_plan_choice_info')}</p>
                    <textarea class="form-control" name="page_plan_choice_prompt" rows="6" maxlength="{$limit}">{$choicePrompt}</textarea>
                    <button class="btn btn-primary" name="cmd[savePrompts]" type="submit" style="margin-top:.5rem">{$t('config_save')}</button>
                </form>
            </details>
            {$boxes}
            {$newPlan}
            <script>
                // After a command the page shows the page plan it was about.
                document.getElementById('xlpa-page-plan-' + new URLSearchParams(location.search).get('xlpa_page_plan'))?.scrollIntoView();
            </script>
            HTML;
    }

    /**
     * The tab "Checks": the general rules of every check (prompt "page_check_prompt"), then every check in its own box
     * with name, category, switch and prompt, and a form for a new check.
     */
    private function renderChecks(Closure $e, Closure $t, string $box, string $action, string $token): string
    {
        $checks = ilLearningPageAssistantChecks::all();
        $limit = self::PROMPT_LIMIT;
        $hidden = static fn(string $key): string => '<input type="hidden" name="csrf" value="' . $token . '">'
            . '<input type="hidden" name="check_key" value="' . $e($key) . '">';
        // Name, kind, category and prompt of an entry, with ids of their own for each box. The kind of the plugin's
        // own entries is fixed (see ilLearningPageAssistantChecks::DEFAULTS), so it is only shown there.
        $fields = static function (string $id, array $check) use ($e, $t, $limit): string {
            $title = $e($check['title']);
            $category = $e($check['category']);
            $prompt = $e($check['prompt']);
            $titleLimit = ilLearningPageAssistantChecks::TITLE_LIMIT;
            $categoryLimit = ilLearningPageAssistantChecks::CATEGORY_LIMIT;
            $fixed = isset(ilLearningPageAssistantChecks::DEFAULTS[$check['key'] ?? '']) ? ' disabled' : '';
            $options = '';
            foreach (ilLearningPageAssistantChecks::KINDS as $kind) {
                $options .= '<option value="' . $kind . '"' . (($check['kind'] ?? 'check') === $kind ? ' selected' : '') . '>'
                    . $t('config_checks_kind_' . $kind) . '</option>';
            }
            return <<<HTML
                <div class="form-group">
                    <label for="xlpa_check_title_{$id}">{$t('config_checks_title')}</label>
                    <input class="form-control" id="xlpa_check_title_{$id}" name="check_title" maxlength="{$titleLimit}" value="{$title}" required>
                </div>
                <div class="form-group">
                    <label for="xlpa_check_kind_{$id}">{$t('config_checks_kind')}</label>
                    <select class="form-control" id="xlpa_check_kind_{$id}" name="check_kind" style="max-width:30rem"{$fixed}>{$options}</select>
                    <p class="help-block">{$t('config_checks_kind_info')}</p>
                </div>
                <div class="form-group">
                    <label for="xlpa_check_category_{$id}">{$t('config_checks_category')}</label>
                    <input class="form-control" id="xlpa_check_category_{$id}" name="check_category" maxlength="{$categoryLimit}" value="{$category}" style="max-width:30rem">
                    <p class="help-block">{$t('config_checks_category_info')}</p>
                </div>
                <div class="form-group">
                    <label for="xlpa_check_prompt_{$id}">{$t('config_checks_prompt')}</label>
                    <textarea class="form-control" id="xlpa_check_prompt_{$id}" name="check_prompt" rows="6" maxlength="{$limit}" required>{$prompt}</textarea>
                </div>
                HTML;
        };
        $deleteConfirm = $e(json_encode($this->txt('config_checks_delete_confirm'), JSON_UNESCAPED_UNICODE) ?: '""');
        // The colours of the kinds are those of the boxes in the list of the chat (assets/workspace.css).
        $colours = ['check' => '#4a6489', 'own' => '#2e7d5b', 'colleague' => '#8a5a14', 'learner' => '#7a4f9a'];
        $boxes = '';
        $currentKind = null;
        foreach ($checks as $index => $check) {
            $key = $check['key'];
            $id = $e($key);
            // A heading before the entries of each kind: the checks, then the parts of each perspective.
            if ($check['kind'] !== $currentKind) {
                $currentKind = $check['kind'];
                $boxes .= '<h3 style="margin:2rem 0 1rem;color:' . $colours[$currentKind] . '">' . $t('config_checks_kind_' . $currentKind) . '</h3>';
            }
            // Switched off entries are grey: the chat does not offer them.
            $colour = $check['active'] ? $colours[$check['kind']] : '#888';
            $number = $index + 1;
            $title = $e($check['title']);
            $category = $check['kind'] === 'check' ? $e($check['category']) : $t('config_checks_kind_' . $check['kind']);
            $checked = $check['active'] ? ' checked' : '';
            $boxes .= <<<HTML
                <section id="xlpa-check-{$id}"
                    style="border:2px solid {$colour};border-radius:6px;margin:0 0 2rem;background:#fff;box-shadow:0 2px 6px rgba(0,0,0,.08);overflow:hidden">
                    <div style="background:{$colour};color:#fff;padding:.6rem 1rem;display:flex;gap:.75rem;align-items:baseline">
                        <span style="font-size:1.6rem;font-weight:700;line-height:1">{$number}</span>
                        <div>
                            <h3 style="margin:0;color:#fff">{$title}</h3>
                            <div style="font-size:.9em;opacity:.9">{$category}</div>
                        </div>
                    </div>
                    <form method="post" action="{$action}" style="padding:.75rem 1rem">
                        {$hidden($key)}
                        <div class="checkbox"><label><input type="checkbox" name="check_active" value="1"{$checked}> {$t('config_checks_active')}</label></div>
                        {$fields($id, $check)}
                        <button class="btn btn-primary" name="cmd[saveCheck]" type="submit">{$t('config_save')}</button>
                        <button class="btn btn-link" name="cmd[deleteCheck]" type="submit" formnovalidate onclick="return confirm({$deleteConfirm});">{$t('config_checks_delete')}</button>
                    </form>
                </section>
                HTML;
        }
        $newCheck = count($checks) < ilLearningPageAssistantChecks::MAX ? <<<HTML
            <form method="post" action="{$action}" style="{$box}">
                {$hidden('')}
                <h3 style="margin-top:0">{$t('config_checks_new')}</h3>
                {$fields('new', ['key' => '', 'kind' => 'check', 'title' => '', 'category' => '', 'prompt' => ''])}
                <button class="btn btn-primary" name="cmd[createCheck]" type="submit">{$t('config_checks_create')}</button>
            </form>
            HTML : '<p class="help-block">' . $e(sprintf($this->txt('config_checks_max'), ilLearningPageAssistantChecks::MAX)) . '</p>';
        // The two entries for model solutions stand at the bottom of the list "Check" (always last), each with its
        // own prompt; they are no checks of the list above and cannot be deleted.
        $solutionPrompts = '';
        foreach (['page_solution_detect_prompt' => 'config_prompt_page_solution_detect',
            'page_solution_create_prompt' => 'config_prompt_page_solution_create'] as $field => $label) {
            $value = $e(trim(ilLearningPageAssistantPlugin::storedPrompt($field)));
            $solutionPrompts .= <<<HTML
                <details style="margin-bottom:.5rem">
                    <summary>{$t($label)}</summary>
                    <form method="post" action="{$action}">
                        <input type="hidden" name="csrf" value="{$token}">
                        <p class="help-block">{$t($label . '_info')}</p>
                        <textarea class="form-control" name="{$field}" rows="12" maxlength="{$limit}">{$value}</textarea>
                        <button class="btn btn-primary" name="cmd[savePrompts]" type="submit" style="margin-top:.5rem">{$t('config_save')}</button>
                    </form>
                </details>
                HTML;
        }
        $solutionPrompts = <<<HTML
            <section style="border:2px solid #4f6b3a;border-radius:6px;margin:0 0 2rem;background:#fff;overflow:hidden">
                <div style="background:#4f6b3a;color:#fff;padding:.6rem 1rem"><h3 style="margin:0;color:#fff">{$t('config_checks_solutions_heading')}</h3></div>
                <div style="padding:.75rem 1rem">
                    <p class="help-block">{$t('config_checks_solutions_info')}</p>
                    {$solutionPrompts}
                </div>
            </section>
            HTML;
        // "Automatisch optimieren" and "Individuell optimieren" in the chat: the prompt with which the AI picks the
        // entries of this tab that fit the page now, and the prompt for an entry the teacher strengthens.
        $planPrompts = '';
        foreach (['optimize_plan_prompt' => 'config_prompt_optimize_plan', 'aspect_emphasis_prompt' => 'config_prompt_aspect_emphasis'] as $field => $label) {
            $value = $e(trim(ilLearningPageAssistantPlugin::storedPrompt($field)));
            $planPrompts .= <<<HTML
                <details style="margin-top:.5rem">
                    <summary>{$t($label)}</summary>
                    <form method="post" action="{$action}">
                        <input type="hidden" name="csrf" value="{$token}">
                        <p class="help-block">{$t($label . '_info')}</p>
                        <textarea class="form-control" name="{$field}" rows="8" maxlength="{$limit}">{$value}</textarea>
                        <button class="btn btn-primary" name="cmd[savePrompts]" type="submit" style="margin-top:.5rem">{$t('config_save')}</button>
                    </form>
                </details>
                HTML;
        }
        $packages = <<<HTML
            <section style="border:2px solid #2f4b6e;border-radius:6px;margin:0 0 2rem;background:#fff;overflow:hidden">
                <div style="background:#2f4b6e;color:#fff;padding:.6rem 1rem"><h3 style="margin:0;color:#fff">{$t('config_optimize_plan_heading')}</h3></div>
                <div style="padding:.75rem 1rem">
                    <p class="help-block">{$t('config_optimize_plan_info')}</p>
                    {$planPrompts}
                </div>
            </section>
            HTML;
        // The general rules that apply to every check (what a replacement may be, the answer format).
        $rules = $e(trim(ilLearningPageAssistantPlugin::storedPrompt('page_check_prompt')));
        return <<<HTML
            <h2>{$t('config_tab_checks')}</h2>
            <p class="help-block">{$t('config_checks_info')}</p>
            {$packages}
            <details style="{$box}">
                <summary>{$t('config_prompt_page_check')}</summary>
                <form method="post" action="{$action}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <p class="help-block">{$t('config_prompt_page_check_info')}</p>
                    <textarea class="form-control" name="page_check_prompt" rows="14" maxlength="{$limit}">{$rules}</textarea>
                    <button class="btn btn-primary" name="cmd[savePrompts]" type="submit" style="margin-top:.5rem">{$t('config_save')}</button>
                </form>
            </details>
            {$boxes}
            {$newCheck}
            {$solutionPrompts}
            <script>
                // After a command the page shows the check it was about.
                document.getElementById('xlpa-check-' + new URLSearchParams(location.search).get('xlpa_check'))?.scrollIntoView();
            </script>
            HTML;
    }

    /** Which content styles of ILIAS the plugin offers and which one is the default; a hint names older versions in use. */
    private function saveStyles(array $body): array
    {
        $ids = is_array($body['style_offered'] ?? null) ? $body['style_offered'] : [];
        ilLearningPageAssistantContentStyle::saveOffered($ids, (int) ($body['style_default'] ?? 0));
        return ['success', implode(' ', [$this->txt('style_saved'), ...$this->outdatedHints()])];
    }

    /** Imports a package the plugin ships into ILIAS and offers it; nothing else changes (contentstyle/). */
    private function importStylePackage(array $body): array
    {
        try {
            return ['success', implode(' ', [ilLearningPageAssistantContentStyle::importPackage((string) ($body['style_package'] ?? '')),
                ...$this->outdatedHints()])];
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::error('LearningPageAssistant importStylePackage: ' . $error->getMessage());
            return ['failure', $this->txt('style_install_error') . ' (' . mb_substr($error->getMessage(), 0, 240) . ')'];
        }
    }

    /** @return list<string> per older version of an offered style that objects still use: how to move them in ILIAS */
    private function outdatedHints(): array
    {
        return array_map(fn(array $old): string => sprintf($this->txt('style_outdated'), $old['old'], (string) $old['objects'], $old['old'], $old['new']),
            ilLearningPageAssistantContentStyle::outdated());
    }

    /**
     * The content styles above the pattern pages: the active content styles of the ILIAS administration, each with
     * whether the plugin offers it, whether it is the default and how many objects use it; the hint on older versions
     * still in use; the packages the plugin ships, to import into ILIAS (greyed out when the style is there already).
     */
    private function renderStyles(Closure $e, Closure $t, string $box, string $action, string $token): string
    {
        try {
            $available = ilLearningPageAssistantContentStyle::available();
            $offered = ilLearningPageAssistantContentStyle::offered();
            $default = ilLearningPageAssistantContentStyle::defaultId();
            $packages = ilLearningPageAssistantContentStyle::packages();
            $hints = $this->outdatedHints();
        } catch (Throwable $error) {
            return '<div style="' . $box . '"><p>' . $e($error->getMessage()) . '</p></div>';
        }
        $rows = '';
        foreach ($available as $id => $title) {
            $checked = isset($offered[$id]) ? ' checked' : '';
            $isDefault = $id === $default ? ' checked' : '';
            $rows .= '<tr><td><input type="checkbox" name="style_offered[]" value="' . $id . '"' . $checked . ' aria-label="' . $t('style_column_offered') . '"></td>'
                . '<td><input type="radio" name="style_default" value="' . $id . '"' . $isDefault . ' aria-label="' . $t('style_column_default') . '"></td>'
                . '<td>' . $e($title) . '</td><td>' . ilLearningPageAssistantContentStyle::objectCount($id) . '</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="4">' . $t('style_none_in_ilias') . '</td></tr>';
        }
        $hintBox = $hints === [] ? '' : '<div class="alert alert-warning">' . implode('<br>', array_map($e, $hints)) . '</div>';
        $base = dirname(ilLearningPageAssistantPlugin::assetsUrl()) . '/contentstyle/';
        $packageRows = '';
        foreach ($packages as $variant => $package) {
            $disabled = $package['present'] ? ' disabled title="' . $t('style_package_present_short') . '"' : '';
            $packageRows .= '<tr><td>' . $e($package['title']) . '</td><td><a href="' . $e($base . rawurlencode(basename($package['file']))) . '" download>'
                . $e(basename($package['file'])) . '</a></td><td><button class="btn btn-default btn-sm" name="cmd[importStylePackage]" type="submit"'
                . ' value="1" onclick="this.form.style_package.value=' . $e((string) json_encode($variant, JSON_UNESCAPED_UNICODE)) . '"' . $disabled . '>'
                . $t('style_import_button') . '</button></td></tr>';
        }
        if ($packageRows === '') {
            $packageRows = '<tr><td colspan="3">' . $t('style_no_packages') . '</td></tr>';
        }
        return <<<HTML
            <div style="{$box}">
                <h3>{$t('style_heading')}</h3>
                <p class="help-block">{$t('style_info')}</p>
                {$hintBox}
                <form method="post" action="{$action}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <table class="table table-condensed">
                        <thead><tr><th>{$t('style_column_offered')}</th><th>{$t('style_column_default')}</th><th>{$t('style_column_title')}</th><th>{$t('style_column_objects')}</th></tr></thead>
                        <tbody>{$rows}</tbody>
                    </table>
                    <button class="btn btn-primary" name="cmd[saveStyles]" type="submit">{$t('style_save_button')}</button>
                </form>
                <form method="post" action="{$action}" style="margin-top:16px">
                    <input type="hidden" name="csrf" value="{$token}">
                    <input type="hidden" name="style_package" value="">
                    <h4>{$t('style_packages_heading')}</h4>
                    <p class="help-block">{$t('style_packages_info')}</p>
                    <table class="table table-condensed"><tbody>{$packageRows}</tbody></table>
                    <details><summary>{$t('style_manual_heading')}</summary><ol>
                        <li>{$t('style_manual_1')}</li><li>{$t('style_manual_2')}</li><li>{$t('style_manual_3')}</li></ol></details>
                </form>
            </div>
            HTML;
    }

    private function renderPattern(Closure $e, Closure $t, string $box, string $action, string $token, ilSetting $settings): string
    {
        $patterns = ilLearningPageAssistantPattern::all();
        $hidden = static fn(string $key): string => '<input type="hidden" name="csrf" value="' . $token . '">'
            . '<input type="hidden" name="pattern_kind" value="' . $e($key) . '">';
        // The fields of title and description, with ids of their own for each pattern page.
        $metaFields = static function (string $id, string $title, string $description) use ($e, $t): string {
            $title = $e($title);
            $description = $e($description);
            return <<<HTML
                <div class="form-group">
                    <label for="xlpa_pattern_title_{$id}">{$t('config_pattern_title')}</label>
                    <input class="form-control" id="xlpa_pattern_title_{$id}" name="pattern_title" maxlength="120" value="{$title}" required>
                </div>
                <div class="form-group">
                    <label for="xlpa_pattern_description_{$id}">{$t('config_pattern_description')}</label>
                    <textarea class="form-control" id="xlpa_pattern_description_{$id}" name="pattern_description" rows="2" maxlength="1000">{$description}</textarea>
                    <p class="help-block">{$t('config_pattern_description_info')}</p>
                </div>
                HTML;
        };

        // One pattern page can be open in the ILIAS editor at a time; its box stands above all pattern pages.
        $editing = ilLearningPageAssistantPattern::editing();
        $editingBox = '';
        if ($editing !== null) {
            $editingKind = ilLearningPageAssistantPattern::editingKind();
            $editingName = $e(ilLearningPageAssistantPattern::get($editingKind)['title'] ?? $this->txt('config_pattern_new'));
            $editorUrl = $e(ilLearningPageAssistantPattern::editorUrl());
            $editingBox = <<<HTML
                <form method="post" action="{$action}" style="{$box};border-color:#c9a227;background:#fffbea">
                    {$hidden($editingKind)}
                    <p><strong>{$t('config_pattern_editing')} ({$editingName})</strong></p>
                    <p class="help-block">{$t('config_pattern_editing_info')}</p>
                    <a class="btn btn-default" href="{$editorUrl}" target="_blank" rel="noopener">{$t('config_pattern_continue')}</a>
                    <button class="btn btn-primary" name="cmd[commitPattern]" type="submit">{$t('config_pattern_commit')}</button>
                    <button class="btn btn-link" name="cmd[discardPattern]" type="submit">{$t('config_pattern_discard')}</button>
                </form>
                HTML;
        }

        $styleLinks = '';
        try {
            // The preview shows the worksheet style of the plugin when it is installed (see ilLearningPageAssistantContentStyle).
            foreach ([ilLearningPageAssistantContentStyle::cssPath(ilLearningPageAssistantContentStyle::previewStyleId()), ilObjStyleSheet::getSyntaxStylePath()] as $path) {
                if ($path !== '') {
                    $styleLinks .= '<link rel="stylesheet" href="' . $e($path) . '">';
                }
            }
        } catch (Throwable) {
        }
        // Editing opens in a new tab; this page reloads to show the buttons for taking the page back.
        $openEditor = 'target="_blank" onsubmit="setTimeout(function(){location.reload();},2500);"';
        $resetConfirm = $e(json_encode($this->txt('config_pattern_reset_confirm'), JSON_UNESCAPED_UNICODE) ?: '""');
        $deleteConfirm = $e(json_encode($this->txt('config_pattern_delete_confirm'), JSON_UNESCAPED_UNICODE) ?: '""');

        // Every pattern page in its own box, one below the other. A coloured head with number, title and purpose
        // sets the boxes apart; the colours repeat after six pattern pages.
        $colours = ['#2e6da4', '#5b8a3c', '#b35c1e', '#7a4f9a', '#1f8a8a', '#a8323e'];
        // The current choice; a single pattern page is the chosen one even when the AI would pick.
        $patternOn = ilLearningPageAssistantPattern::enabled();
        $activeKey = ilLearningPageAssistantPattern::active();
        if ($activeKey === ilLearningPageAssistantPattern::AUTO && count($patterns) === 1) {
            $activeKey = $patterns[0]['key'];
        }
        $pages = '';
        foreach ($patterns as $index => $pattern) {
            $key = $pattern['key'];
            $id = $e($key);
            $title = $e($pattern['title']);
            $purpose = $e($pattern['description']);
            $number = $index + 1;
            $colour = $colours[$index % count($colours)];
            $outline = $e(implode("\n", ilLearningPageAssistantPattern::outline($key)));
            // The pattern page chosen for import and optimisation is marked in its head.
            $activeBadge = $patternOn && $activeKey === $key
                ? ' <span class="label label-success" style="font-size:.6em;vertical-align:middle">' . $t('config_pattern_active_badge') . '</span>' : '';
            try {
                $presentation = ilLearningPageAssistantPattern::render($key, ilLearningPageAssistantContentStyle::previewStyleId());
            } catch (Throwable $error) {
                $presentation = '<p>' . $t('config_pattern_render_failed') . '</p><p class="help-block">'
                    . $e($error::class . ': ' . mb_substr($error->getMessage(), 0, 300) . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')') . '</p>';
                ilLearningPageAssistantLog::error('LearningPageAssistant pattern render: ' . $error->getMessage());
            }
            $editButton = $editing === null
                ? '<button class="btn btn-default" name="cmd[editPattern]" type="submit">' . $t('config_pattern_view_edit') . '</button>' : '';
            $resetButton = $editing === null
                ? '<button class="btn btn-link" name="cmd[resetPattern]" type="submit" onclick="return confirm(' . $resetConfirm . ');">'
                    . $t('config_pattern_reset') . '</button>' : '';
            $deleteButton = count($patterns) > 1
                ? '<button class="btn btn-link" name="cmd[deletePattern]" type="submit" formnovalidate onclick="return confirm(' . $deleteConfirm . ');">'
                    . $t('config_pattern_delete') . '</button>' : '';
            $pages .= <<<HTML
                <section data-xlpa-pattern="{$id}" id="xlpa-pattern-{$id}"
                    style="border:2px solid {$colour};border-radius:6px;margin:0 0 2.5rem;background:#fff;box-shadow:0 2px 6px rgba(0,0,0,.08);overflow:hidden">
                    <div style="background:{$colour};color:#fff;padding:.6rem 1rem;display:flex;gap:.75rem;align-items:baseline">
                        <span style="font-size:1.6rem;font-weight:700;line-height:1">{$number}</span>
                        <div>
                            <h3 style="margin:0;color:#fff">{$title}{$activeBadge}</h3>
                            <div style="font-size:.9em;opacity:.9">{$purpose}</div>
                        </div>
                    </div>
                    <div style="padding:.75rem 1rem">
                    <form method="post" action="{$action}">
                        {$hidden($key)}
                        {$metaFields($key, $pattern['title'], $pattern['description'])}
                        <button class="btn btn-primary" name="cmd[savePatternMeta]" type="submit">{$t('config_pattern_meta_save')}</button>
                        {$deleteButton}
                    </form>
                    <hr>
                    <form method="post" action="{$action}" {$openEditor}>
                        {$hidden($key)}
                        <div class="btn-group" role="group" style="margin-bottom:8px">
                            <button type="button" class="btn btn-primary" data-xlpa-view="presentation">{$t('config_pattern_view_presentation')}</button>
                            <button type="button" class="btn btn-default" data-xlpa-view="ai">{$t('config_pattern_view_ai')}</button>
                            {$editButton}
                        </div>
                        {$resetButton}
                    </form>
                    <div data-xlpa-panel="presentation" style="border:1px solid #d5dde6;border-radius:4px;padding:1rem;background:#fff;max-height:60vh;overflow:auto">{$presentation}</div>
                    <div data-xlpa-panel="ai" hidden>
                        <p class="help-block">{$t('config_pattern_outline')}</p>
                        <textarea class="form-control" rows="18" readonly style="font-family:monospace;font-size:12px">{$outline}</textarea>
                    </div>
                    </div>
                </section>
                HTML;
        }
        if ($patterns === []) {
            // Without any pattern page the plugin offers its worksheet pattern.
            $pages = <<<HTML
                <form method="post" action="{$action}" style="{$box}">
                    {$hidden(ilLearningPageAssistantPattern::WORKSHEET)}
                    <p class="help-block">{$t('config_pattern_create_info')}</p>
                    <button class="btn btn-primary" name="cmd[createPattern]" type="submit">{$t('config_pattern_create')}</button>
                </form>
                HTML;
        }
        // There are only the two pattern pages (worksheet and standard); one that is missing can be created again from
        // the basic pattern of the plugin. The kinds of sheets are told apart by the page plans.
        $newPage = '';
        $present = array_column($patterns, 'key');
        foreach (ilLearningPageAssistantPattern::KEYS as $missing) {
            if ($patterns !== [] && !in_array($missing, $present, true)) {
                $missingTitle = $e($this->txt('config_pattern_kind_' . $missing));
                $newPage .= <<<HTML
                    <form method="post" action="{$action}" style="{$box}">
                        {$hidden($missing)}
                        <p class="help-block">{$t('config_pattern_create_missing_info')}</p>
                        <button class="btn btn-primary" name="cmd[createPattern]" type="submit">{$t('config_pattern_create')} ({$missingTitle})</button>
                    </form>
                    HTML;
            }
        }
        $newPage .= '<p class="help-block">' . $t('config_pattern_two_info') . '</p>';
        // One choice for import and optimisation: a pattern page, the AI picks by the descriptions, or none.
        $option = static fn(string $value, string $label, bool $selected): string
            => '<option value="' . $e($value) . '"' . ($selected ? ' selected' : '') . '>' . $e($label) . '</option>';
        $options = $option('none', $this->txt('config_pattern_active_none'), !$patternOn);
        foreach ($patterns as $pattern) {
            $options .= $option($pattern['key'], $pattern['title'], $patternOn && $activeKey === $pattern['key']);
        }
        if (count($patterns) > 1) {
            $options .= $option(ilLearningPageAssistantPattern::AUTO, $this->txt('config_pattern_active_auto'),
                $patternOn && $activeKey === ilLearningPageAssistantPattern::AUTO);
        }
        return <<<HTML
            <h2>{$t('config_tab_pattern')}</h2>
            <p class="help-block">{$t('config_pattern_info')}</p>
            <form method="post" action="{$action}" style="{$box}">
                {$hidden(ilLearningPageAssistantPattern::WORKSHEET)}
                <div class="form-group">
                    <label for="xlpa_pattern_active">{$t('config_pattern_active')}</label>
                    <select class="form-control" id="xlpa_pattern_active" name="pattern_active" style="max-width:40rem">{$options}</select>
                    <p class="help-block">{$t('config_pattern_active_info')}</p>
                </div>
                <button class="btn btn-primary" name="cmd[savePattern]" type="submit">{$t('config_save')}</button>
            </form>
            {$editingBox}
            {$styleLinks}
            {$pages}
            {$newPage}
            <script>
                // Each pattern page switches between presentation and AI view on its own; accordions open and close.
                // After a command the page shows the pattern page it was about.
                document.getElementById('xlpa-pattern-' + new URLSearchParams(location.search).get('xlpa_pattern'))?.scrollIntoView();
                document.querySelectorAll('[data-xlpa-pattern]').forEach(section => {
                    const buttons = section.querySelectorAll('[data-xlpa-view]');
                    buttons.forEach(button => button.addEventListener('click', () => {
                        buttons.forEach(other => other.className = 'btn ' + (other === button ? 'btn-primary' : 'btn-default'));
                        section.querySelectorAll('[data-xlpa-panel]').forEach(panel => panel.hidden = panel.dataset.xlpaPanel !== button.dataset.xlpaView);
                    }));
                    section.querySelectorAll('[data-xlpa-panel="presentation"] .il_VAccordionToggleDef').forEach(toggle => {
                        const header = toggle.querySelector('[role="button"]');
                        const content = toggle.nextElementSibling;
                        if (!header || !content?.classList.contains('il_VAccordionContentDef')) return;
                        const change = () => {
                            const open = content.classList.toggle('ilAccHideContent') === false;
                            header.setAttribute('aria-expanded', String(open));
                            toggle.classList.toggle('il_VAccordionToggleActiveDef', open);
                        };
                        toggle.addEventListener('click', change);
                        header.addEventListener('keydown', event => {
                            if (event.key !== 'Enter' && event.key !== ' ') return;
                            event.preventDefault();
                            if (!event.repeat) change();
                        });
                    });
                });
            </script>
            HTML;
    }

    /**
     * The connection tab: the list of connections with the active one marked, the form of the chosen connection with
     * the models its service offers (with their capabilities) and the AI page plan of the PDF import.
     */
    private function renderConnections(Closure $e, Closure $t, string $box, string $action, string $token, ilSetting $settings): string
    {
        global $DIC;
        $ctrl = $DIC->ctrl();
        $link = function (string $id) use ($ctrl, $e): string {
            $ctrl->setParameter($this, 'xlpa_connection', $id);
            $url = $ctrl->getLinkTarget($this, 'configure');
            $ctrl->setParameter($this, 'xlpa_connection', null);
            return $e($url);
        };
        $active = ilLearningPageAssistantConnections::active();
        $chosen = $this->chosenConnection();
        $all = ilLearningPageAssistantConnections::all();

        // The list of connections.
        $rows = '';
        foreach ($all as $connection) {
            $isActive = $connection['id'] === $active['id'];
            $keyHint = ilLearningPageAssistantCredential::hint(ilLearningPageAssistantConnections::keyField($connection['id']));
            $hasKey = $keyHint !== null;
            $id = $e($connection['id']);
            $buttons = ($isActive ? '<span class="label label-success">' . $t('config_connection_active') . '</span> '
                : '<button class="btn btn-default btn-sm" name="cmd[activateConnection]" type="submit" value="1"'
                    . ' formaction="' . $action . '" onclick="this.form.connection_id.value=\'' . $id . '\'">' . $t('config_connection_activate') . '</button> ')
                // Any connection but the last can be deleted; for the active one, the first of the others takes over.
                . (count($all) > 1 ? '<button class="btn btn-default btn-sm" name="cmd[deleteConnection]" type="submit" value="1"'
                    . ' onclick="this.form.connection_id.value=\'' . $id . '\';return confirm(\'' . $t('config_connection_delete_confirm') . '\');">'
                    . $t('config_connection_delete') . '</button>' : '');
            $rows .= '<tr' . ($connection['id'] === $chosen ? ' class="info"' : '') . '>'
                . '<td><a href="' . $link($connection['id']) . '">' . $e($connection['name']) . '</a></td>'
                . '<td>' . $e(ilLearningPageAssistantAi::providerName($connection['provider'])) . '</td>'
                . '<td><code>' . $e(ilLearningPageAssistantConnections::get($connection['id'])['model'] ?: '–') . '</code></td>'
                // Which key is stored, as the service lists it under "Secret key".
                . '<td>' . ($hasKey ? $t('config_key_present_short') . ' <code>' . $e($keyHint) . '</code>' : '<span style="color:#c62828">' . $t('config_key_none_short') . '</span>')
                . (($problem = ilLearningPageAssistantConnections::problem($connection['id'])) !== null
                    ? '<br><span style="color:#c62828">' . $e($problem['text']) . ' · ' . date('d.m. H:i', $problem['time']) . '</span>' : '')
                . '</td>'
                . '<td style="white-space:nowrap">' . $buttons . '</td></tr>';
        }
        $newLink = count($all) < ilLearningPageAssistantConnections::MAX
            ? '<a class="btn btn-default" href="' . $link('new') . '">' . $t('config_connection_new') . '</a>' : '';
        $html = <<<HTML
            <h2>{$t('config_connection_heading')}</h2>
            <p class="help-block">{$t('config_connections_info')}</p>
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <input type="hidden" name="connection_id" value="">
                <table class="table table-condensed" style="margin-bottom:.5rem">
                    <thead><tr><th>{$t('config_connection_name')}</th><th>{$t('config_provider')}</th><th>{$t('config_model')}</th><th>{$t('config_key')}</th><th></th></tr></thead>
                    <tbody>{$rows}</tbody>
                </table>
                {$newLink}
            </form>
            HTML;

        // The form of the chosen connection.
        $connection = $chosen === 'new'
            ? ['id' => 'new', 'name' => '', 'provider' => 'anthropic', 'base_url' => '', 'model' => '', 'plan_model' => '', 'effort' => '']
            : ilLearningPageAssistantConnections::get($chosen);
        $known = $chosen === 'new' ? ['checked' => 0, 'models' => []] : ilLearningPageAssistantConnections::models($chosen);
        $chosenHint = $chosen === 'new' ? null : ilLearningPageAssistantCredential::hint(ilLearningPageAssistantConnections::keyField($chosen));
        $hasKey = $chosenHint !== null;
        $providers = '';
        foreach (ilLearningPageAssistantAiCatalog::providers() as $provider) {
            $providers .= '<option value="' . $e($provider['id']) . '"' . ($connection['provider'] === $provider['id'] ? ' selected' : '') . '>'
                . $e($provider['name']) . '</option>';
        }
        // Models as a list with their capabilities; each option names the effort levels it takes for the effort list.
        $modelField = function (string $name, string $id, string $value, bool $optional) use ($known, $e, $t): string {
            if ($known['models'] === []) {
                return '<input class="form-control" id="' . $id . '" name="' . $name . '" maxlength="100" value="' . $e($value) . '">';
            }
            $options = $optional ? '<option value="">' . $t('config_plan_model_same') . '</option>' : '';
            $listed = false;
            foreach ($known['models'] as $model) {
                $tags = [];
                foreach (['vision' => 'config_capability_vision', 'json' => 'config_capability_json'] as $key => $label) {
                    if (!empty($model[$key])) {
                        $tags[] = $this->txt($label);
                    }
                }
                if (!empty($model['effort'])) {
                    $tags[] = $this->txt('config_capability_effort');
                }
                $selected = $model['id'] === $value;
                $listed = $listed || $selected;
                $options .= '<option value="' . $e($model['id']) . '" data-effort="' . $e(implode(' ', $model['effort'] ?? [])) . '"'
                    . ($selected ? ' selected' : '') . '>' . $e(($model['label'] ?? $model['id']) !== $model['id'] ? $model['label'] . ' (' . $model['id'] . ')' : $model['id'])
                    . ($tags ? ' – ' . $e(implode(', ', $tags)) : '') . '</option>';
            }
            if ($value !== '' && !$listed) {
                // A model the service did not list stays selectable, so that saving keeps it.
                $options .= '<option value="' . $e($value) . '" selected>' . $e($value) . ' – ' . $t('config_model_not_listed') . '</option>';
            }
            return '<select class="form-control" id="' . $id . '" name="' . $name . '">' . $options . '</select>';
        };
        $model = $modelField('ai_model', 'xlpa-ai-model', $connection['model'], false);
        $planModel = $modelField('plan_model', 'xlpa-plan-model', $connection['plan_model'], true);
        $efforts = '';
        foreach (['' => 'config_effort_auto', 'low' => 'config_effort_low', 'medium' => 'config_effort_medium', 'high' => 'config_effort_high'] as $value => $label) {
            $efforts .= '<option value="' . $value . '"' . ($connection['effort'] === $value ? ' selected' : '') . '>' . $t($label) . '</option>';
        }
        $heading = $chosen === 'new' ? $t('config_connection_new') : $e($connection['name']);
        $keyStatus = $chosen === 'new' ? '' : '<p>' . ($hasKey ? sprintf($this->txt('config_key_present'), '<code>' . $e((string) $chosenHint) . '</code>') : $t('config_key_none')) . '</p>';
        $modelsStatus = $known['checked'] > 0
            ? sprintf($this->txt('config_models_checked'), count($known['models']), date('d.m.Y H:i', $known['checked']))
            : $this->txt('config_models_unknown');
        $refresh = $chosen !== 'new' && $hasKey
            ? '<button class="btn btn-default btn-sm" name="cmd[refreshModels]" type="submit">' . $t('config_models_refresh') . '</button>' : '';
        $activate = $chosen !== 'new' && $connection['id'] !== $active['id']
            ? '<button class="btn btn-default" name="cmd[activateConnection]" type="submit">' . $t('config_connection_activate') . '</button>' : '';
        $html .= <<<HTML
            <form method="post" action="{$action}" style="{$box}">
                <h3 style="margin-top:0">{$heading}</h3>
                {$keyStatus}
                <input type="hidden" name="csrf" value="{$token}">
                <input type="hidden" name="connection_id" value="{$e($connection['id'])}">
                <div class="form-group">
                    <label for="xlpa-connection-name">{$t('config_connection_name')}</label>
                    <input class="form-control" id="xlpa-connection-name" name="connection_name" maxlength="80" value="{$e($connection['name'])}">
                </div>
                <div class="form-group">
                    <label for="xlpa-ai-provider">{$t('config_provider')}</label>
                    <select class="form-control" id="xlpa-ai-provider" name="ai_provider">{$providers}</select>
                    <p class="help-block" id="xlpa-provider-changed" hidden>{$t('config_provider_changed')}</p>
                </div>
                <div class="form-group">
                    <label for="xlpa-ai-base-url">{$t('config_base_url')}</label>
                    <p class="help-block">{$t('config_base_url_info')}</p>
                    <input class="form-control" id="xlpa-ai-base-url" name="ai_base_url" type="url" maxlength="300" value="{$e($connection['base_url'])}">
                </div>
                <div class="form-group">
                    <label for="xlpa-ai-data-note">{$t('config_data_note')}</label>
                    <p class="help-block">{$t('config_data_note_info')}</p>
                    <textarea class="form-control" id="xlpa-ai-data-note" name="ai_data_note" rows="3" maxlength="1000">{$e($chosen === 'new' ? '' : ilLearningPageAssistantConnections::dataNote($connection['id']))}</textarea>
                </div>
                <div class="form-group">
                    <label for="xlpa-ai-key">{$t('config_key')}</label>
                    <p class="help-block">{$t('config_key_info')}</p>
                    <input class="form-control" id="xlpa-ai-key" name="ai_key" type="password" maxlength="1024" autocomplete="new-password">
                </div>
                <div class="form-group">
                    <label for="xlpa-ai-model">{$t('config_model')}</label>
                    <p class="help-block">{$e($modelsStatus)} {$refresh}</p>
                    {$model}
                </div>
                <div class="form-group">
                    <label for="xlpa-ai-effort">{$t('config_effort')}</label>
                    <p class="help-block">{$t('config_effort_info')}</p>
                    <select class="form-control" id="xlpa-ai-effort" name="ai_effort">{$efforts}</select>
                </div>
                <div class="form-group">
                    <label for="xlpa-plan-model">{$t('config_plan_model')}</label>
                    <p class="help-block">{$t('config_plan_model_info')}</p>
                    {$planModel}
                </div>
                <button class="btn btn-primary" name="cmd[saveConnection]" type="submit">{$t('config_save')}</button>
                {$activate}
            </form>
            <script>
            (() => {
                // Effort levels the chosen model does not take are disabled; a changed provider needs a save first.
                const model = document.getElementById("xlpa-ai-model");
                const effort = document.getElementById("xlpa-ai-effort");
                const provider = document.getElementById("xlpa-ai-provider");
                const initial = provider.value;
                const update = () => {
                    const option = model.tagName === "SELECT" ? model.selectedOptions[0] : null;
                    const levels = option ? (option.dataset.effort || "").split(" ").filter(Boolean) : null;
                    for (const level of effort.options) {
                        level.disabled = level.value !== "" && levels !== null && !levels.includes(level.value);
                    }
                    if (effort.selectedOptions[0]?.disabled) effort.value = "";
                };
                model.addEventListener("change", update);
                provider.addEventListener("change", () => {
                    document.getElementById("xlpa-provider-changed").hidden = provider.value === initial;
                });
                update();
            })();
            </script>
            HTML;

        // The AI page plan of the PDF import applies to every connection.
        $pagePlanChecked = $settings->get('page_plan', '1') === '1' ? ' checked' : '';
        // The comparison of a draft with the saved page before saving; on by default.
        $lossCheckChecked = $settings->get('loss_check', '1') === '1' ? ' checked' : '';
        $lastPlan = is_file(ilLearningPageAssistantPlugin::lastPlanFile())
            ? '<p><a href="' . $action . (str_contains($action, '?') ? '&amp;' : '?') . 'xlpa_last_plan=1" target="_blank" rel="noopener">'
                . $t('config_last_plan') . '</a> (' . $e(date('d.m.Y H:i', (int) filemtime(ilLearningPageAssistantPlugin::lastPlanFile()))) . ')</p>'
            : '';
        return $html . <<<HTML
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <div class="checkbox">
                    <label><input type="checkbox" name="page_plan" value="1"{$pagePlanChecked}> {$t('config_page_plan')}</label>
                    <p class="help-block">{$t('config_page_plan_info')}</p>
                </div>
                <div class="checkbox">
                    <label><input type="checkbox" name="loss_check" value="1"{$lossCheckChecked}> {$t('config_loss_check')}</label>
                    <p class="help-block">{$t('config_loss_check_info')}</p>
                </div>
                {$lastPlan}
                <button class="btn btn-primary" name="cmd[savePagePlan]" type="submit">{$t('config_save')}</button>
            </form>
            HTML;
    }

    private function isPromptSelection(mixed $selected): bool
    {
        return is_array($selected) && array_is_list($selected)
            && count(array_filter($selected, 'is_string')) === count($selected)
            && !array_diff($selected, array_keys($this->promptLabels(ilLearningPageAssistantDocuments::forOwner(0))));
    }

    private function promptLabels(array $documents, ?ilSetting $settings = null): array
    {
        $labels = [];
        $editable = array_merge(self::STANDARD_PROMPTS, self::ADVANCED_PROMPTS, self::OPTIONAL_FEATURE_PROMPTS);
        foreach (self::PROMPTS as $field => [$label]) {
            if ($settings !== null && !in_array($field, $editable, true)
                && ilLearningPageAssistantPlugin::customPrompt($field, $settings) === '') {
                continue;
            }
            $labels[$field] = $this->txt($label);
        }
        foreach ($documents as $document) {
            $labels['school_prompt_' . $document['id']] = $document['title'];
        }
        return $labels;
    }

    private function hiddenPromptFields(array $fields, ilSetting $settings): array
    {
        $visible = $this->promptLabels([], $settings);
        return array_values(array_filter($fields, static fn(string $field): bool =>
            isset(self::PROMPTS[$field]) && !isset($visible[$field])
        ));
    }

    private function savePromptGroup(ilSetting $settings, array $body): array
    {
        $group = $body['prompt_group'] ?? null;
        $selected = $body['workflow_prompts'] ?? [];
        if (!is_string($group) || !isset(self::promptGroups()[$group]) || !$this->isPromptSelection($selected)) {
            return ['failure', $this->txt('config_workflow_selection_invalid')];
        }
        $previous = self::assignedPromptGroups($settings, self::PROMPTS);
        $selected = array_merge($selected, $this->hiddenPromptFields($previous[$group], $settings));
        $settings->set('prompt_group_' . $group, json_encode(array_values(array_unique($selected)), JSON_THROW_ON_ERROR));
        return ['success', $this->txt('config_workflow_selection_saved')];
    }

    private static function assignedPromptGroups(ilSetting $settings, array $labels): array
    {
        $groups = self::promptGroups();
        foreach ($groups as $group => &$fields) {
            $stored = json_decode($settings->get('prompt_group_' . $group, ''), true);
            if (is_array($stored) && array_is_list($stored)) {
                $fields = $stored;
            }
            $fields = array_map(static fn(string $field): string => ilLearningPageAssistantPlugin::activePromptField($field, $settings),
                array_filter($fields, 'is_string'));
            $fields = array_values(array_unique(array_filter($fields, static fn(string $field): bool => isset($labels[$field]))));
        }
        unset($fields);
        return $groups;
    }

    private static function promptGroups(): array
    {
        $groups = ['user' => [], 'learner' => [], 'teacher' => [], 'teaching_design' => []];
        $userFields = ['editor_help_followup_prompt', 'help_answer_prompt', 'editor_proposal_interpretation_prompt',
            'editor_action_selection_prompt', 'page_chat_prompt', 'recognise_preferences_prompt', 'personal_preferences_scope_prompt'];
        $learnerFields = ['perspective_learner_prompt', 'learner_chat_prompt', 'learner_chat_response_prompt'];
        $teacherFields = ['perspective_own_prompt', 'perspective_colleague_prompt', 'apply_perspective_edits_prompt',
            'combined_perspectives_prompt', 'base_perspective_scope_prompt', 'teacher_supplied_questions_prompt', 'teacher_questions_format_only_prompt',
            'named_school_prompt_scope_prompt', 'school_checklist_prompt', 'checklist_application_prompt', 'school_checklist_scope_prompt',
            'draft_review_prompt', 'source_fidelity_review_prompt', 'teaching_review_prompt', 'page_audit_workflow_prompt', 'visible_page_audit_prompt',
            'source_comparison_audit_prompt', 'audit_prompt', 'quality_prompt'];
        foreach (array_keys(self::PROMPTS) as $field) {
            $group = match (true) {
                in_array($field, $userFields, true) => 'user',
                in_array($field, $learnerFields, true) => 'learner',
                in_array($field, $teacherFields, true) => 'teacher',
                default => 'teaching_design',
            };
            $groups[$group][] = $field;
        }
        return $groups;
    }

    private function savePrompts(ilSetting $settings, array $body): array
    {
        $values = [];
        // Each prompt has its own form, so only the submitted ones are saved.
        foreach (array_keys(self::PROMPTS) as $field) {
            if (!array_key_exists($field, $body)) continue;
            $value = $body[$field];
            if (!is_string($value) || mb_strlen(trim($value)) > self::PROMPT_LIMIT) {
                return ['failure', sprintf($this->txt('config_prompt_too_long'), self::PROMPT_LIMIT)];
            }
            $values[$field] = trim($value);
        }
        foreach ($values as $field => $value) {
            ilLearningPageAssistantPlugin::storePrompt($field, $value);
        }
        if (!$values) {
            return ['failure', $this->txt('config_session_invalid')];
        }
        return ['success', $this->txt('config_prompts_saved')];
    }

    /** A document for everybody: the AI derives its checklist once, the administrator can edit it afterwards. */
    /** A named prompt for everybody, with an optional document from which the AI derives a checklist once. */
    private function uploadDocument(\Psr\Http\Message\ServerRequestInterface $request, array $body): array
    {
        $buttons = array_values(array_intersect(ilLearningPageAssistantDocuments::BUTTONS, (array) ($body['doc_buttons'] ?? [])));
        $prompt = mb_substr(trim((string) ($body['doc_prompt'] ?? '')), 0, ilLearningPageAssistantDocuments::MAX_PROMPT);
        $title = trim((string) ($body['doc_title'] ?? ''));
        $upload = $request->getUploadedFiles()['doc_file'] ?? null;
        $hasFile = $upload instanceof \Psr\Http\Message\UploadedFileInterface && $upload->getError() !== UPLOAD_ERR_NO_FILE;
        if ($title === '' && !$hasFile) {
            return ['failure', $this->txt('config_prompt_title_required')];
        }
        if (!ilLearningPageAssistantDocuments::available()) {
            return ['failure', $this->txt('docs_table_missing')];
        }
        if (!$hasFile) {
            if ($prompt === '') {
                return ['failure', $this->txt('docs_prompt_required')];
            }
            try {
                ilLearningPageAssistantDocuments::add(0, $title, '', '', '', $prompt, 0, $buttons);
            } catch (InvalidArgumentException | RuntimeException $error) {
                return ['failure', $error->getMessage()];
            }
            return ['success', $this->txt('docs_saved')];
        }
        if ($upload->getError() !== UPLOAD_ERR_OK || ($upload->getSize() ?? PHP_INT_MAX) > ilLearningPageAssistantDocuments::MAX_FILE) {
            return ['failure', $this->txt('docs_upload_failed')];
        }
        $name = (string) $upload->getClientFilename();
        $temporary = tempnam(sys_get_temp_dir(), 'xlpa-doc-');
        try {
            $upload->moveTo($temporary);
            $text = ilLearningPageAssistantDocuments::extractText($temporary, $name);
            $title = $title ?: pathinfo($name, PATHINFO_FILENAME);
            ilLearningPageAssistantDocuments::add(0, $title, $name, $text, ilLearningPageAssistantChatGUI::documentChecklist($title, $text),
                $prompt, 0, $buttons);
        } catch (Throwable $error) {
            return ['failure', $error instanceof InvalidArgumentException || $error instanceof RuntimeException
                ? $error->getMessage() : $this->txt('docs_checklist_failed') . ' (' . $error::class . ': ' . mb_substr($error->getMessage(), 0, 200) . ')'];
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
        }
        return ['success', $this->txt('docs_added')];
    }

    private function changeDocument(string $cmd, array $body): array
    {
        $id = filter_var($body['doc_id'] ?? null, FILTER_VALIDATE_INT);
        $document = $id ? ilLearningPageAssistantDocuments::get($id, 0) : null;
        if ($document === null) {
            return ['failure', $this->txt('docs_missing')];
        }
        try {
            match ($cmd) {
                'saveDocument' => ilLearningPageAssistantDocuments::update($id, 0, (string) ($body['doc_title'] ?? ''), (string) ($body['doc_checklist'] ?? ''),
                    (string) ($body['doc_prompt'] ?? ''), ((array) ($body['doc_buttons'] ?? [])) ?: null),
                'saveDocumentButtons' => ilLearningPageAssistantDocuments::update(
                    $id, 0, $document['title'], $document['checklist'], null, (array) ($body['doc_buttons'] ?? [])
                ),
                'rebuildDocument' => trim($document['text']) === '' ? throw new RuntimeException($this->txt('docs_no_source'))
                    : ilLearningPageAssistantDocuments::update($id, 0, $document['title'],
                        ilLearningPageAssistantChatGUI::documentChecklist($document['title'], $document['text'])),
                'deleteDocument' => ilLearningPageAssistantDocuments::delete($id, 0),
            };
        } catch (Throwable $error) {
            return ['failure', $error instanceof RuntimeException ? $error->getMessage()
                : $this->txt('docs_checklist_failed') . ' (' . $error::class . ': ' . mb_substr($error->getMessage(), 0, 200) . ')'];
        }
        return ['success', $this->txt('docs_saved')];
    }

    private function saveLevelPrompt(ilSetting $settings, array $body): array
    {
        $analysis = $body['level_prompt'] ?? null;
        if (!is_string($analysis) || mb_strlen(trim($analysis)) > self::PROMPT_LIMIT) {
            return ['failure', sprintf($this->txt('config_prompt_too_long'), self::PROMPT_LIMIT)];
        }
        $analysis = trim($analysis);
        ilLearningPageAssistantPlugin::storePrompt('level_prompt', $analysis);
        return ['success', $this->txt('config_level_prompt_saved')];
    }

    /** Each level is saved, added or deleted on its own. */
    private function changeLevel(string $cmd, array $body): array
    {
        $levels = array_map(static fn(array $level): array => [$level['name'], $level['description'], $level['key']], ilLearningPageAssistantPlugin::levels());
        $index = filter_var($body['level_index'] ?? null, FILTER_VALIDATE_INT);
        if ($cmd !== 'addLevel' && ($index === false || !isset($levels[$index]))) {
            return ['failure', $this->txt('config_level_missing')];
        }
        if ($cmd === 'deleteLevel') {
            if (count($levels) === 1) {
                return ['failure', $this->txt('config_level_none')];
            }
            $name = $levels[$index][0];
            array_splice($levels, $index, 1);
            ilLearningPageAssistantPlugin::saveLevels($levels);
            return ['success', sprintf($this->txt('config_level_deleted'), $name)];
        }
        $name = is_string($body['level_name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $body['level_name']) ?? '') : '';
        $prompt = is_string($body['level_text'] ?? null) ? trim($body['level_text']) : '';
        if ($name === '') {
            return ['failure', $this->txt('config_level_name_missing')];
        }
        if (mb_strlen($name) > 120 || mb_strlen($prompt) > ilLearningPageAssistantPlugin::LEVEL_PROMPT_LIMIT) {
            return ['failure', sprintf($this->txt('config_level_too_long'), 120, ilLearningPageAssistantPlugin::LEVEL_PROMPT_LIMIT)];
        }
        foreach ($levels as $other => [$otherName]) {
            if ($other !== $index && mb_strtolower($otherName) === mb_strtolower($name)) {
                return ['failure', sprintf($this->txt('config_level_duplicate'), $name)];
            }
        }
        if ($cmd === 'addLevel') {
            if (count($levels) >= ilLearningPageAssistantPlugin::LEVEL_LIMIT) {
                return ['failure', sprintf($this->txt('config_level_too_many'), ilLearningPageAssistantPlugin::LEVEL_LIMIT)];
            }
            $levels[] = [$name, $prompt];
        } else {
            $levels[$index] = [$name, $prompt, $levels[$index][2]];
        }
        ilLearningPageAssistantPlugin::saveLevels($levels);
        return ['success', sprintf($this->txt('config_level_saved'), $name)];
    }

    private function saveGeneral(ilSetting $settings, array $body): array
    {
        $settings->set('learner_chat_enabled', ($body['learner_chat_enabled'] ?? '') === '1' ? '1' : '0');
        if (is_string($body['ocr_languages'] ?? null)) {
            $settings->set(ilLearningPageAssistantPdf::OCR_SETTING, mb_substr(strtolower(trim($body['ocr_languages'])), 0, 100));
        }
        return ['success', $this->txt('config_general_saved')];
    }

    private function render(ilSetting $settings, string $formAction, string $token, string $section): string
    {
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $t = fn(string $key): string => $e($this->txt($key));
        $action = $e($formAction);
        // One look for every tab: each unit is a framed box with its own save button.
        $box = 'border:1px solid #d5dde6;border-radius:4px;padding:.75rem 1rem;margin-bottom:1rem;background:#fafbfc';
        $boxHeading = 'margin:0 0 .5rem;font-weight:600';
        $schoolDocuments = ilLearningPageAssistantDocuments::forOwner(0);
        $labels = $this->promptLabels($schoolDocuments, $settings);
        $assignedGroups = self::assignedPromptGroups($settings, $labels);
        $promptAreas = [];
        foreach ($assignedGroups as $group => $fields) {
            foreach ($fields as $field) {
                $promptAreas[$field][] = $t('config_prompt_group_' . $group);
            }
        }
        $promptForms = [];
        foreach (self::PROMPTS as $field => [$label, $rows]) {
            if (!isset($labels[$field])) {
                continue;
            }
            $value = $e(trim(ilLearningPageAssistantPlugin::storedPrompt($field)));
            $limit = self::PROMPT_LIMIT;
            $areas = implode(' · ', $promptAreas[$field] ?? []);
            $status = ilLearningPageAssistantPromptStore::status($field);
            $areas .= $status === ilLearningPageAssistantPromptStore::STATUS_MANUAL
                || ilLearningPageAssistantPromptStore::language() === ilLearningPageAssistantPromptStore::sourceLanguage()
                ? '' : ' · ' . $t('config_language_state_' . $status);
            $promptForms[$field] = <<<HTML
                <details class="form-group">
                <summary>{$t($label)} <small>{$areas}</small></summary>
                <form method="post" action="{$action}" style="{$box}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <h4 style="{$boxHeading}"><label for="xlpa-{$field}" style="font-weight:600;margin:0">{$t($label)}</label>{$this->promptState($t, $field)}</h4>
                    <p class="help-block">{$t($label . '_info')}</p>
                    <div class="form-group">
                        <textarea class="form-control" id="xlpa-{$field}" name="{$field}" rows="{$rows}" maxlength="{$limit}">{$value}</textarea>
                    </div>
                    <button class="btn btn-primary" name="cmd[savePrompts]" type="submit">{$t('config_save')}</button>
                </form>
                </details>
                HTML;
        }
        $standardPrompts = '';
        foreach (self::STANDARD_PROMPTS as $field) {
            $standardPrompts .= $promptForms[$field];
            unset($promptForms[$field]);
        }
        $featureKeys = array_flip(self::OPTIONAL_FEATURE_PROMPTS);
        $advancedPrompts = implode('', array_diff_key($promptForms, $featureKeys));
        $optionalPrompts = implode('', array_intersect_key($promptForms, $featureKeys));
        $learnerChecked = $settings->get('learner_chat_enabled', '0') === '1' ? ' checked' : '';
        $documents = '';
        $buttonBoxes = function (string $id, array $chosen) use ($t): string {
            $html = '';
            foreach (ilLearningPageAssistantDocuments::BUTTONS as $button) {
                $checked = in_array($button, $chosen, true) ? ' checked' : '';
                $html .= "<label class=\"checkbox-inline\"><input type=\"checkbox\" name=\"doc_buttons[]\" value=\"{$button}\"{$checked}> "
                    . $t('ws_perspective_' . $button) . '</label> ';
            }
            return "<div class=\"form-group\"><label>{$t('docs_buttons')}</label><div>{$html}</div></div>";
        };
        $documentAssignments = '';
        foreach ($schoolDocuments as $document) {
            $id = $document['id'];
            $areas = implode(' · ', $promptAreas['school_prompt_' . $id] ?? []);
            $checklistField = $document['source'] !== '' || $document['checklist'] !== '' ? <<<HTML
                    <div class="form-group">
                        <label for="xlpa-doc-list-{$id}">{$t('docs_checklist')}</label>
                        <p class="help-block">{$t('docs_source')}: {$e($document['source'])}</p>
                        <textarea class="form-control" id="xlpa-doc-list-{$id}" name="doc_checklist" rows="10">{$e($document['checklist'])}</textarea>
                    </div>
                HTML : '';
            $boxes = $buttonBoxes((string) $id, $document['buttons']);
            $rebuild = $document['source'] !== '' ? "<button class=\"btn btn-default\" name=\"cmd[rebuildDocument]\" type=\"submit\">{$t('docs_rebuild')}</button>" : '';
            $documents .= <<<HTML
                <form method="post" action="{$action}" style="{$box}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <input type="hidden" name="doc_id" value="{$id}">
                    <h4 style="{$boxHeading}">{$e($document['title'])} <small>{$areas}</small></h4>
                    <div class="form-group">
                        <label for="xlpa-doc-title-{$id}">{$t('docs_title')}</label>
                        <input class="form-control" id="xlpa-doc-title-{$id}" name="doc_title" maxlength="200" value="{$e($document['title'])}">
                    </div>
                    <div class="form-group">
                        <label for="xlpa-doc-prompt-{$id}">{$t('docs_prompt')}</label>
                        <textarea class="form-control" id="xlpa-doc-prompt-{$id}" name="doc_prompt" rows="5" maxlength="4000">{$e($document['prompt'])}</textarea>
                    </div>
                    {$checklistField}
                    <button class="btn btn-primary" name="cmd[saveDocument]" type="submit">{$t('config_save')}</button>
                    {$rebuild}
                    <button class="btn btn-link" name="cmd[deleteDocument]" type="submit">{$t('docs_delete')}</button>
                </form>
                HTML;
            $documentAssignments .= <<<HTML
                <details class="form-group" style="{$box}">
                    <summary>{$e($document['title'])}</summary>
                    <form method="post" action="{$action}">
                        <input type="hidden" name="csrf" value="{$token}">
                        <input type="hidden" name="doc_id" value="{$id}">
                        {$boxes}
                        <button class="btn btn-primary" name="cmd[saveDocumentButtons]" type="submit">{$t('config_save')}</button>
                    </form>
                </details>
                HTML;
        }
        $levelRows = '';
        $levelLimit = ilLearningPageAssistantPlugin::LEVEL_PROMPT_LIMIT;
        // Every level is a form of its own with its own save button; one empty form below adds a level.
        $levels = ilLearningPageAssistantPlugin::levels();
        foreach ([...$levels, null] as $i => $level) {
            $new = $level === null;
            $heading = $new ? $t('config_level_new') : $e($level['name']);
            $buttons = $new
                ? "<button class=\"btn btn-primary\" name=\"cmd[addLevel]\" type=\"submit\">{$t('config_level_add')}</button>"
                : "<button class=\"btn btn-primary\" name=\"cmd[saveLevel]\" type=\"submit\">{$t('config_save')}</button> "
                    . "<button class=\"btn btn-link\" name=\"cmd[deleteLevel]\" type=\"submit\">{$t('config_level_delete')}</button>";
            $name = $e($level['name'] ?? '');
            $text = $e($level['description'] ?? '');
            $levelRows .= <<<HTML
                <form method="post" action="{$action}" style="{$box}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <input type="hidden" name="level_index" value="{$i}">
                    <h4 style="{$boxHeading}">{$heading}</h4>
                    <div class="form-group">
                        <label for="xlpa-level-name-{$i}">{$t('config_level_name')}</label>
                        <input class="form-control" id="xlpa-level-name-{$i}" name="level_name" maxlength="120" value="{$name}">
                    </div>
                    <div class="form-group">
                        <label for="xlpa-level-text-{$i}">{$t('config_level_prompt')}</label>
                        <textarea class="form-control" id="xlpa-level-text-{$i}" name="level_text" rows="4" maxlength="{$levelLimit}">{$text}</textarea>
                    </div>
                    {$buttons}
                </form>
                HTML;
        }
        $analysisPrompt = $e(trim(ilLearningPageAssistantPlugin::storedPrompt('level_prompt')));
        $promptLimit = self::PROMPT_LIMIT;
        $sections = [];
        $sections['connection'] = $section === 'connection' ? $this->renderConnections($e, $t, $box, $action, $token, $settings) : '';
        $sections['models'] = $section === 'models' ? $this->renderCatalog($e, $t, $box, $action, $token) : '';
        $groupForms = '';
        if ($section === 'buttons') {
            $primaryLabels = array_intersect_key($labels, array_flip(self::STANDARD_PROMPTS))
                + array_filter($labels, static fn(string $field): bool => str_starts_with($field, 'school_prompt_'), ARRAY_FILTER_USE_KEY);
            $advancedLabels = array_diff_key($labels, $primaryLabels);
            $promptChoices = static function (array $choices, array $selected, array $required = []) use ($e, $t): string {
                $html = '';
                foreach ($choices as $field => $label) {
                    $checked = in_array($field, $selected, true) ? ' checked' : '';
                    $locked = in_array($field, $required, true);
                    $disabled = $locked ? ' disabled' : '';
                    $html .= '<div class="checkbox"><label><input type="checkbox" name="workflow_prompts[]" value="'
                        . $e($field) . '"' . $checked . $disabled . '> ' . $e($label)
                        . ($locked ? ' (' . $t('config_workflow_required') . ')' : '') . '</label></div>';
                }
                return $html;
            };
            $assignmentChoices = static function (array $selected, array $required = []) use ($t, $promptChoices, $primaryLabels, $advancedLabels): string {
                $advanced = $promptChoices($advancedLabels, $selected, $required);
                return $promptChoices($primaryLabels, $selected, $required) . '<details class="form-group"><summary>'
                    . $t('config_prompt_advanced_heading') . '</summary>' . $advanced . '</details>';
            };
            foreach ($assignedGroups as $group => $fields) {
                $choices = $assignmentChoices($fields);
                $groupForms .= <<<HTML
                    <details class="form-group" style="{$box}">
                        <summary>{$t('config_prompt_group_' . $group)}</summary>
                        <form method="post" action="{$action}">
                            <input type="hidden" name="csrf" value="{$token}">
                            <input type="hidden" name="prompt_group" value="{$group}">
                            {$choices}
                            <button class="btn btn-primary" name="cmd[savePromptGroup]" type="submit">{$t('config_save')}</button>
                        </form>
                    </details>
                    HTML;
            }
        }
        $chainEditor = $section === 'buttons' ? $this->renderChains($e, $t, $box, $action, $token, $labels) : '';
        $sections['buttons'] = <<<HTML
            <h2>{$t('config_tab_assignments')}</h2>
            {$chainEditor}
            <details class="form-group">
                <summary>{$t('config_prompt_group_assignment_heading')}</summary>
                <p>{$t('config_prompt_group_assignment_info')}</p>
                {$groupForms}
            </details>
            <details class="form-group">
                <summary>{$t('config_prompt_menu_assignment_heading')}</summary>
                {$documentAssignments}
            </details>
            HTML;
        $sections['prompts'] = <<<HTML
            <h2>{$t('config_prompts_heading')}</h2>
            <p>{$t('config_prompts_info')}</p>
            <h3>{$t('config_prompt_standard_heading')}</h3>
            {$standardPrompts}
            <h3>{$t('config_prompt_custom_heading')}</h3>
            <form method="post" action="{$action}" enctype="multipart/form-data" style="{$box}">
                <h4 style="{$boxHeading}">{$t('docs_new')}</h4>
                <input type="hidden" name="csrf" value="{$token}">
                <div class="form-group">
                    <label for="xlpa-doc-new-title">{$t('docs_title')}</label>
                    <input class="form-control" id="xlpa-doc-new-title" name="doc_title" maxlength="200">
                </div>
                <div class="form-group">
                    <label for="xlpa-doc-new-prompt">{$t('docs_prompt')}</label>
                    <p class="help-block">{$t('docs_prompt_info')}</p>
                    <textarea class="form-control" id="xlpa-doc-new-prompt" name="doc_prompt" rows="4" maxlength="4000"></textarea>
                </div>
                <div class="form-group">
                    <label for="xlpa-doc-file">{$t('docs_file')}</label>
                    <p class="help-block">{$t('docs_file_info')}</p>
                    <input class="form-control" id="xlpa-doc-file" name="doc_file" type="file" accept=".pdf,.docx,.txt,.md">
                </div>
                <button class="btn btn-primary" name="cmd[uploadDocument]" type="submit">{$t('docs_upload')}</button>
            </form>
            {$documents}
            <details class="form-group">
                <summary>{$t('config_prompt_advanced_heading')}</summary>
                <p>{$t('config_prompt_advanced_info')}</p>
                {$advancedPrompts}
                <details class="form-group">
                    <summary>{$t('config_prompt_optional_features')}</summary>
                    {$optionalPrompts}
                </details>
            </details>
            {$this->renderContentTexts($e, $t, $box, $action, $token)}
            HTML;
        $sections['levels'] = <<<HTML
            <h2>{$t('config_levels_heading')}</h2>
            <p>{$t('config_levels_info')}</p>
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <div class="form-group">
                    <label for="xlpa-level_prompt">{$t('config_prompt_level')}</label>{$this->promptState($t, 'level_prompt')}
                    <p class="help-block">{$t('config_prompt_level_info')}</p>
                    <textarea class="form-control" id="xlpa-level_prompt" name="level_prompt" rows="6" maxlength="{$promptLimit}">{$analysisPrompt}</textarea>
                </div>
                <button class="btn btn-primary" name="cmd[saveLevelPrompt]" type="submit">{$t('config_save')}</button>
            </form>
            <h3>{$t('config_level_list')}</h3>
            <p class="help-block">{$t('config_level_list_info')}</p>
            {$levelRows}
            HTML;
        $sections['general'] = <<<HTML
            <h2>{$t('config_tab_general')}</h2>
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <div class="checkbox">
                    <label><input type="checkbox" name="learner_chat_enabled" value="1"{$learnerChecked}> {$t('config_learner_chat')}</label>
                </div>
                <p class="help-block">{$t('config_learner_chat_info')}</p>
                <div class="form-group">
                    <label for="xlpa-ocr-languages">{$t('config_ocr_languages')}</label>
                    <input class="form-control" id="xlpa-ocr-languages" name="ocr_languages" value="{$e(ilLearningPageAssistantPdf::ocrLanguages())}" style="max-width:20rem">
                    <p class="help-block">{$t('config_ocr_languages_info')}</p>
                </div>
                <button class="btn btn-primary" name="cmd[saveGeneral]" type="submit">{$t('config_save')}</button>
            </form>
            HTML;
        $feedbackText = $e(ilLearningPageAssistantFeedback::asText());
        $feedbackCount = ilLearningPageAssistantFeedback::count();
        $feedbackEmpty = $feedbackCount === 0 ? '<p>' . $t('config_feedback_empty') . '</p>' : '';
        $feedbackNote = ilLearningPageAssistantFeedback::available() ? '' : '<p class="help-block">' . $t('config_feedback_update') . '</p>';
        $clearConfirm = $e(json_encode($this->txt('config_feedback_clear_confirm'), JSON_UNESCAPED_UNICODE) ?: '""');
        $sections['feedback'] = <<<HTML
            <h2>{$t('config_tab_feedback')}</h2>
            <div style="{$box}">
                <p class="help-block">{$t('config_feedback_info')}</p>
                {$feedbackNote}{$feedbackEmpty}
                <textarea class="form-control" rows="20" readonly style="font-family:inherit">{$feedbackText}</textarea>
            </div>
            <form method="post" action="{$action}" style="{$box}" onsubmit="return confirm({$clearConfirm});">
                <input type="hidden" name="csrf" value="{$token}">
                <p class="help-block">{$t('config_feedback_clear_info')}</p>
                <button class="btn btn-default" name="cmd[clearFeedback]" type="submit">{$t('config_feedback_clear')}</button>
            </form>
            HTML;
        $sections['pattern'] = $section === 'pattern'
            ? $this->renderStyles($e, $t, $box, $action, $token) . $this->renderPattern($e, $t, $box, $action, $token, $settings) : '';
        $sections['page_plans'] = $section === 'page_plans' ? $this->renderPagePlans($e, $t, $box, $action, $token) : '';
        $sections['checks'] = $section === 'checks' ? $this->renderChecks($e, $t, $box, $action, $token) : '';
        $sections['help'] = <<<HTML
            <h2>{$t('editor_help_button')}</h2>
            <form method="post" action="{$action}" style="{$box}">
                <p>{$t('editor_help_refresh_notice')}</p>
                <input type="hidden" name="csrf" value="{$token}">
                <button class="btn btn-primary" name="cmd[refreshIliasHelp]" type="submit">{$t('editor_help_refresh')}</button>
            </form>
            HTML;
        // The server check runs programs, so only when the info tab is shown.
        $requirements = $section === 'info' ? $this->renderRequirements($e, $t, $box) : '';
        $sections['info'] = <<<HTML
            <h2>{$t('config_tab_info')}</h2>
            {$requirements}
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <p>{$t('config_export_prompts_info')}</p>
                <button class="btn btn-primary" name="cmd[exportPrompts]" type="submit">{$t('config_export_prompts')}</button>
            </form>
            <form method="post" action="{$action}" enctype="multipart/form-data" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <p>{$t('config_import_prompts_info')}</p>
                <label for="xlpa-prompt-file">{$t('config_import_prompts_file')}</label>
                <input class="form-control" id="xlpa-prompt-file" type="file" name="prompt_file" accept=".json,application/json" required>
                <button class="btn btn-primary" name="cmd[importPrompts]" type="submit">{$t('config_import_prompts')}</button>
            </form>
            {$this->renderBundledImport($e, $t, $box, $action, $token)}
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <p>{$t('config_prompt_bundle_info')}</p>
                <button class="btn btn-default" name="cmd[writePromptBundle]" type="submit">{$t('config_prompt_bundle_write')}</button>
            </form>
            HTML;
        $sections['trace'] = $section === 'trace' ? $this->renderTrace($e, $t, $box, $action, $token) : '';
        $sections['log'] = $section === 'log' ? $this->renderLog($e, $t, $box, $action, $token) : '';
        return $sections[$section] ?? $sections['general'];
    }

    /**
     * Import of the prompt set bundled with the plugin, in a language of choice; the language of the user is
     * preselected. Not shown if the plugin brings no prompt files.
     */
    private function renderBundledImport(Closure $e, Closure $t, string $box, string $action, string $token): string
    {
        global $DIC;
        $languages = self::bundledLanguages();
        if ($languages === []) {
            return '';
        }
        $current = ilLearningPageAssistantPromptStore::language();
        $options = '';
        foreach ($languages as $language) {
            $name = $DIC->language()->txt('meta_l_' . $language);
            $options .= '<option value="' . $e($language) . '"' . ($language === $current ? ' selected' : '') . '>'
                . $e(str_starts_with($name, '-') ? $language : $name) . '</option>';
        }
        return <<<HTML
            <form method="post" action="{$action}" style="{$box}" onsubmit="return confirm('{$t('config_import_bundled_confirm')}');">
                <input type="hidden" name="csrf" value="{$token}">
                <p>{$t('config_import_bundled_info')}</p>
                <label for="xlpa-bundled-language">{$t('config_import_bundled_language')}</label>
                <select class="form-control" id="xlpa-bundled-language" name="bundled_language" style="max-width:20rem">{$options}</select>
                <button class="btn btn-default" name="cmd[importBundledPrompts]" type="submit" style="margin-top:.5rem">{$t('config_import_bundled')}</button>
            </form>
            HTML;
    }

    /**
     * The server check of the info tab: programs, OCR language packs and PHP extensions, each marked as found or
     * missing, and for missing packages a ready-made install command for Debian and Ubuntu.
     */
    private function renderRequirements(Closure $e, Closure $t, string $box): string
    {
        $result = ilLearningPageAssistantRequirements::check();
        $mark = fn(bool $found, bool $required = true): string => $found
            ? '<span style="color:#2e7d32" title="' . $t('requirements_found') . '">✓</span>'
            : '<span style="color:' . ($required ? '#c62828' : '#b26a00') . '" title="' . $t('requirements_missing') . '">✗</span>';
        $rows = '';
        foreach ($result['programs'] as $program) {
            $rows .= '<tr><td>' . $mark($program['found'], $program['required']) . '</td><td><code>' . $e($program['name']) . '</code></td><td>'
                . $e($program['package']) . '</td><td>' . $t($program['purpose'])
                . ($program['required'] ? '' : ' <small>(' . $t('requirements_optional') . ')</small>') . '</td></tr>';
        }
        foreach ($result['languages'] as $language) {
            $rows .= '<tr><td>' . $mark($language['found']) . '</td><td><code>tesseract ' . $e($language['name']) . '</code></td><td>'
                . $e($language['package']) . '</td><td>' . $t('requirements_purpose_ocr_language') . '</td></tr>';
        }
        $extensions = '';
        foreach ($result['extensions'] as $extension) {
            $extensions .= '<tr><td>' . $mark($extension['found']) . '</td><td><code>' . $e($extension['name']) . '</code></td><td>'
                . $t($extension['purpose']) . '</td></tr>';
        }
        $missingExtensions = array_filter($result['extensions'], static fn(array $extension): bool => !$extension['found']);
        if ($result['packages'] === [] && $missingExtensions === []) {
            $summary = '<p style="color:#2e7d32"><strong>' . $t('requirements_all_found') . '</strong></p>';
        } else {
            $summary = '<p style="color:#c62828"><strong>' . $t('requirements_some_missing') . '</strong></p>';
            if ($result['packages'] !== []) {
                $command = 'sudo apt-get update && sudo apt-get install -y ' . implode(' ', $result['packages']);
                $summary .= '<p>' . $t('requirements_install_debian') . '</p><pre style="white-space:pre-wrap">' . $e($command) . '</pre>'
                    . '<p class="help-block">' . $t('requirements_install_docker') . '</p>';
            }
            if ($missingExtensions !== []) {
                $summary .= '<p>' . $t('requirements_install_php') . ' <code>'
                    . $e(implode(', ', array_column($missingExtensions, 'name'))) . '</code></p>';
            }
        }
        return <<<HTML
            <div style="{$box}">
                <h3 style="margin-top:0">{$t('requirements_heading')}</h3>
                <p class="help-block">{$t('requirements_info')}</p>
                {$summary}
                <table class="table table-condensed">
                    <thead><tr><th></th><th>{$t('requirements_program')}</th><th>{$t('requirements_package')}</th><th>{$t('requirements_purpose')}</th></tr></thead>
                    <tbody>{$rows}</tbody>
                </table>
                <table class="table table-condensed">
                    <thead><tr><th></th><th>{$t('requirements_php_extension')}</th><th>{$t('requirements_purpose')}</th></tr></thead>
                    <tbody>{$extensions}</tbody>
                </table>
            </div>
            HTML;
    }
}
