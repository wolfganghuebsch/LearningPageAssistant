<?php

declare(strict_types=1);

// Classes added after the autoloader of the installation was last built.
require_once __DIR__ . '/class.ilLearningPageAssistantPromptStore.php';
require_once __DIR__ . '/class.ilLearningPageAssistantAiCatalog.php';
require_once __DIR__ . '/class.ilLearningPageAssistantPromptSeed.php';
require_once __DIR__ . '/class.ilLearningPageAssistantChains.php';
require_once __DIR__ . '/class.ilLearningPageAssistantContentLanguage.php';

class ilLearningPageAssistantPlugin extends ilUserInterfaceHookPlugin
{
    /** Plugin ID. Plugin tables start with it (xlpa_â¦), as is customary for ILIAS plugins. */
    public const ID = 'xlpa';

    /** Provisional ID of earlier versions. Used until ILIAS has registered and updated the plugin under its new ID. */
    public const LEGACY_ID = 'schab';

    /**
     * Technical marker for requests in JSON mode, not a content instruction.
     * The OpenAI API rejects a request with the response format "json_object" unless the word "JSON" appears in its
     * input. This fixed English sentence satisfies that rule independently of the prompts that the administration
     * configures, which may be written in any language. What the JSON contains is defined by those prompts.
     */
    public const JSON_MODE_MARKER = 'Return a JSON object.';

    public static function activeId(): string
    {
        static $id = null;
        if ($id === null) {
            global $DIC;
            try {
                $DIC['component.factory']->getPlugin(self::ID);
                $id = self::ID;
            } catch (Throwable) {
                $id = self::LEGACY_ID;
            }
        }
        return $id;
    }

    public static function settings(): ilSetting
    {
        static $module = null;
        if ($module === null) {
            global $DIC;
            $db = $DIC->database();
            $migrated = $db->fetchAssoc($db->query('SELECT keyword FROM settings WHERE module = ' . $db->quote(self::ID, 'text')));
            $module = $migrated ? self::ID : self::LEGACY_ID;
        }
        return new ilSetting($module);
    }

    /** Every prompt of the plugin; each language has its own text in the prompt set (ilLearningPageAssistantPromptStore). */
    public const PROMPT_FIELDS = [
        'content_language_prompt',
        'content_language_detection_prompt',
        'chat_intent_prompt',
        'block_recognition_prompt',
        'accordion_question_rules_prompt',
        'sample_page_application_prompt',
        'sample_page_choice_prompt',
        'personal_preferences_scope_prompt',
        'school_guidelines_scope_prompt',
        'task_conversion_scope_prompt',
        'image_question_context_prompt',
        'checklist_application_prompt',
        'named_school_prompt_scope_prompt',
        'school_checklist_scope_prompt',
        'import_response_format_prompt',
        'optimization_response_format_prompt',
        'apply_perspective_edits_prompt',
        'target_level_response_prompt',
        'revise_after_review_prompt',
        'recognise_preferences_prompt',
        'review_new_questions_prompt',
        'logic_review_truncation_prompt',
        'fix_page_review_findings_prompt',
        'learner_chat_response_prompt',
        'page_audit_workflow_prompt',
        'building_block_scope_prompt',
        'didactic_level_prompt',
        'level_adapt_prompt',
        'graphic_dialog_prompt',
        'own_prompt_scope_prompt',
        'request_feasibility_prompt',
        'graphic_style_prompt',
        'graphic_check_prompt',
        'graphic_insert_prompt',
        'polish_prompt',
        'polish_original_prompt',
        'polish_consistency_prompt',
        'page_form_rules_prompt',
        'multi_upload_prompt',
        'picture_sheet_prompt',
        'draft_question_edits_prompt',
        'visible_page_audit_prompt',
        'source_comparison_audit_prompt',
        'combined_perspectives_prompt',
        'inline_page_optimization_prompt',
        'inline_interactivity_prompt',
        'teacher_supplied_questions_prompt',
        'teacher_questions_format_only_prompt',
        'draft_request_prompt',
        'review_findings_language_prompt',
        'prompt_translation_prompt',
        'editor_help_followup_prompt',
        'draft_text_revision_prompt',
        'saved_page_text_revision_prompt',
        'editor_action_selection_prompt',
        'move_page_media_prompt',
        'base_perspective_scope_prompt',
        'worksheet_fill_scope_prompt',
        'worksheet_template_scope_prompt',
        'template_check_prompt',
        'interactive_page_structure_prompt',
        'callout_style_guidance_prompt',
        'block_selftest_format_prompt',
        'block_quiz_format_prompt',
        'block_tasks_format_prompt',
        'block_hints_format_prompt',
        'block_challenge_format_prompt',
        'block_flashcards_format_prompt',
        'block_glossary_format_prompt',
        'block_starter_format_prompt',
        'block_checklist_format_prompt',
        'editor_proposal_interpretation_prompt',
        'identify_answers_prompt',
        'block_classification_prompt',
        'block_split_prompt',
        'image_question_format_prompt',
        'school_checklist_prompt',
        'initial_page_prompt',
        'help_answer_prompt',
        'page_chat_prompt',
        'question_logic_prompt',
        'page_logic_review_prompt',
        'import_design_prompt',
        'visual_emphasis_prompt',
        'pdf_cleanup_prompt',
        'word_rebuild_prompt',
        'pdf_page_plan_prompt',
        'pdf_page_plan_retry_prompt',
        'page_plan_choice_prompt',
        'page_check_prompt',
        'page_solution_detect_prompt',
        'page_solution_create_prompt',
        'optimize_plan_prompt',
        'aspect_emphasis_prompt',
        'draft_review_prompt',
        'source_fidelity_review_prompt',
        'pdf_fidelity_review_prompt',
        'teaching_review_prompt',
        'page_optimization_prompt',
        'page_guidelines_prompt',
        'import_prompt',
        'perspective_own_prompt',
        'perspective_colleague_prompt',
        'perspective_learner_prompt',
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
        'perspective_interactive_prompt',
        'level_prompt',
        'learner_chat_prompt',
        'audit_prompt',
        'quality_prompt',
    ];

    public const LEVEL_LIMIT = 40;
    public const LEVEL_PROMPT_LIMIT = 2000;

    public const WORKSPACE_TEXTS = [
        'ws_module_title', 'ws_style_module_label', 'ws_style_module_hint', 'ws_style_user_heading', 'ws_style_user_info',
        'ws_style_not_installed', 'ws_style_fixed', 'ws_style_own', 'ws_style_user_saved', 'ws_style_module_saved',
        'run_feedback_question', 'run_feedback_good', 'run_feedback_bad', 'run_feedback_comment_good', 'run_feedback_comment_bad',
        'run_feedback_send', 'run_feedback_thanks', 'run_feedback_failed',
        'tool_name', 'ws_back', 'ws_preview_title', 'ws_preview_empty', 'ws_preview_loading', 'ws_drop_title', 'ws_drop_hint',
        'ws_choose_file', 'ws_rights', 'ws_import_reading', 'ws_import_cleaning', 'ws_import_prompt_info', 'ws_import_ready', 'ws_import_ideas', 'ws_import_open_points', 'ws_import_save',
        'ws_import_discard', 'ws_import_saved', 'ws_import_cleanup_failed', 'ws_optimize_title', 'ws_perspective_own',
        'ws_block_checklist', 'ws_perspective_block_checklist', 'ws_perspective_block_checklist_request', 'ws_document_prompt_block_checklist',
        'ws_block_multi_question', 'ws_block_apply_selected', 'ws_block_sync_question', 'ws_block_sync_apply',
        'ws_block_present', 'ws_block_nothing_changed', 'ws_block_remove_selected', 'ws_block_batch_step', 'ws_block_batch_failed',
        'ws_perspective_colleague', 'ws_perspective_learner', 'ws_perspective_own_request', 'ws_perspective_colleague_request',
        'ws_perspective_learner_request', 'ws_perspective_interactive', 'ws_perspective_interactive_request', 'ws_change_solutions', 'ws_change_accordion', 'ws_style_Accordion', 'prefs_title', 'prefs_close', 'prefs_info', 'prefs_save', 'prefs_delete', 'prefs_empty', 'prefs_add', 'prefs_add_placeholder', 'prefs_manual', 'prefs_learned_label', 'prefs_learned', 'ws_level_question', 'ws_level_manual', 'ws_level_yes', 'ws_level_working', 'ws_working', 'ws_proposal_ready',
        'ws_no_changes', 'ws_nothing_applied', 'ws_nothing_proposed', 'ws_change_removed', 'ws_change_text', 'ws_change_format', 'ws_format_heading', 'ws_change_insert', 'ws_change_images', 'ws_style_Interaction', 'ws_style_Information', 'ws_style_Mnemonic', 'ws_style_Example', 'ws_style_Attention', 'ws_style_Citation', 'ws_style_Confirmation', 'ws_style_Additional', 'ws_style_Excursus', 'ws_style_Standard', 'ws_change_split', 'ws_change_tidy', 'ws_dropped', 'ws_opt_notes', 'ws_history_last', 'ws_history_all', 'ws_history_confirm', 'ws_history_last_done', 'ws_history_all_done', 'ws_document_choice', 'ws_document_prompt', 'docs_own_heading', 'docs_own_info', 'docs_title', 'docs_checklist', 'docs_source', 'docs_rebuild', 'docs_delete', 'docs_upload', 'docs_file', 'prefs_tab_prompts', 'prefs_tab_levels', 'levels_info', 'levels_admin_only', 'levels_empty', 'design_title', 'design_fixed', 'design_info', 'ws_document_base_school', 'ws_document_group_school', 'ws_block_imagemap', 'ws_perspective_block_imagemap', 'ws_perspective_block_imagemap_request', 'ws_document_prompt_block_imagemap', 'ws_imagemap_no_image', 'ws_imagemap_failed', 'ws_imagemap_invalid', 'ws_imagemap_none', 'ws_imagemap_choose', 'ws_imagemap_looking', 'ws_imagemap_edit_hint', 'ws_imagemap_editor_hint', 'ws_imagemap_question', 'ws_imagemap_multiple', 'ws_imagemap_right', 'ws_imagemap_wrong', 'ws_imagemap_areas', 'ws_imagemap_correct', 'ws_imagemap_remove', 'ws_imagemap_add', 'ws_imagemap_new_area', 'ws_imagemap_insert', 'ws_imagemap_cancel', 'ws_imagemap_status', 'ws_perspective_block_tasks', 'ws_perspective_block_tasks_request', 'ws_document_prompt_block_tasks', 'ws_block_tasks', 'ws_remove_interactive', 'ws_remove_question', 'ws_remove_confirm', 'ws_remove_none', 'ws_remove_nothing_chosen', 'ws_remove_draft_open', 'ws_perspective_block_quiz', 'ws_perspective_block_quiz_request', 'ws_document_prompt_block_quiz', 'ws_block_quiz', 'ws_questions_failed', 'ws_perspective_block_hints', 'ws_perspective_block_hints_request', 'ws_perspective_block_flashcards', 'ws_perspective_block_flashcards_request', 'ws_perspective_block_glossary', 'ws_perspective_block_glossary_request', 'ws_perspective_block_starter', 'ws_perspective_block_starter_request', 'ws_document_prompt_block_hints', 'ws_document_prompt_block_flashcards', 'ws_document_prompt_block_glossary', 'ws_document_prompt_block_starter', 'ws_block_hints', 'ws_block_challenge', 'ws_perspective_block_challenge', 'ws_perspective_block_challenge_request', 'ws_document_prompt_block_challenge', 'ws_block_flashcards', 'ws_block_glossary', 'ws_block_starter', 'ws_perspective_block_selftest', 'ws_perspective_block_selftest_request', 'ws_document_prompt_block_selftest', 'ws_block_question', 'ws_block_selftest', 'ws_block_all', 'ws_block_prompt_question', 'ws_block_base_prompt', 'ws_append_button', 'ws_append_title', 'ws_append_hint', 'ws_append_cancel', 'ws_append_saved', 'ws_visible_chapter', 'ws_visible_activated', 'ws_visible_failed', 'levels_analysis', 'levels_no_prompt', 'ws_level_yes_named', 'ws_level_current', 'ws_level_change', 'ws_template_apply', 'ws_plan_current', 'ws_plan_current_ai', 'ws_plan_current_setting', 'ws_plan_current_teacher', 'ws_plan_none', 'ws_plan_reason', 'ws_plan_choose', 'ws_plan_choose_none', 'ws_plan_saved', 'ws_template_fill', 'ws_template_finetune', 'ws_plan_source_ai', 'ws_plan_source_setting', 'ws_plan_source_teacher', 'ws_plan_source_none', 'ws_pattern_source_page', 'ws_pattern_source_plan', 'ws_pattern_source_setting', 'ws_pattern_source_choice', 'ws_template_finetune_intro', 'ws_template_fill_again', 'ws_finetune_individual', 'ws_template_apply_confirm', 'ws_template_apply_run', 'ws_template_fill_confirm', 'ws_template_fill_run', 'ws_auto_run', 'ws_chat_cancel', 'ws_chat_cancelled', 'ws_template_missing', 'ws_auto_button', 'ws_individual_button', 'ws_plan_working', 'ws_plan_nothing', 'ws_auto_plan', 'ws_individual_intro', 'ws_individual_intro_none', 'ws_individual_suggested', 'ws_strengthen', 'ws_package_run', 'ws_pattern_current_page', 'ws_pattern_current_plan', 'ws_pattern_current_setting', 'ws_pattern_current_choice', 'ws_pattern_choose', 'ws_pattern_follow_plan', 'ws_pattern_saved', 'ws_pattern_applies', 'ws_pattern_ai', 'ws_level_reset', 'ws_level_choose', 'ws_level_saved', 'ws_level_adapt', 'ws_level_adapt_request', 'ws_import_reset_button', 'ws_level_changes_title', 'ws_connection_failed', 'ws_batch_unchanged', 'ws_batch_failed', 'ws_import_reset_confirm', 'ws_import_reset_yes',
        'ws_import_reset_no', 'ws_import_reset_missing', 'ws_import_reset_kept', 'ws_level_adapt_current', 'ws_level_draft_open',
        'ws_level_base_missing', 'ws_level_rebuild_from', 'ws_level_replay', 'ws_level_replay_failed', 'ws_level_rebuild_done', 'ws_level_adapting', 'ws_graphic_button', 'ws_graphic_start', 'ws_graphic_insert', 'ws_graphic_cancel', 'ws_graphic_cancelled', 'ws_graphic_drawing', 'ws_graphic_place', 'ws_graphic_step', 'ws_graphic_preview_alt', 'ws_answer_yes', 'ws_answer_no', 'ws_graphic_answer_placeholder', 'ws_graphic_checking', 'ws_graphic_fixed', 'ws_graphic_check_offer', 'ws_graphic_check_yes', 'ws_graphic_check_no', 'ws_graphic_check_request', 'ws_polish_button', 'ws_polish_working', 'ws_polish_general', 'ws_polish_tasks', 'ws_level_reassess', 'ws_import_level', 'ws_import_level_chosen', 'prompt_copy', 'prompt_copied', 'base_fixed', 'prompts_intro_base', 'prompts_intro_choice', 'prompts_intro_own', 'docs_selectable', 'ws_document_button', 'docs_buttons', 'docs_new', 'docs_file_info', 'ws_document_prompt_learner', 'ws_document_prompt_interactive', 'ws_document_prompt_own', 'ws_document_prompt_colleague', 'ws_document_own', 'prefs_learned_heading', 'docs_prompt', 'docs_school_heading', 'docs_school_info', 'docs_school_empty', 'docs_copy', 'docs_copy_of', 'docs_own_empty', 'ws_page_renamed', 'ws_solutions_group', 'ws_solutions_hide', 'ws_solutions_show', 'feedback_title', 'feedback_info', 'feedback_placeholder', 'feedback_send', 'feedback_thanks', 'ws_chain_one_pass', 'ws_logic_auto', 'ws_import_restored', 'ws_losses_auto', 'ws_chain_yes', 'ws_chain_button', 'ws_chain_step', 'ws_chain_done', 'ws_logic_working', 'ws_logic_ok', 'ws_logic_title', 'ws_logic_fix', 'ws_logic_ignore', 'ws_logic_request', 'ws_menu_module', 'ws_ai_check', 'ws_ai_checking', 'ws_menu_presentation', 'ws_menu_new_page', 'ws_menu_pages', 'ws_menu_chapters', 'guide_title', 'guide_1_title', 'guide_1_text', 'guide_2_title', 'guide_2_text', 'guide_3_title', 'guide_3_text', 'guide_4_title', 'guide_4_text', 'guide_5_title', 'guide_5_text', 'guide_6_title', 'guide_6_text', 'guide_7_title', 'guide_7_text', 'guide_8_title', 'guide_8_text', 'guide_9_title', 'guide_9_text', 'ws_losses_title', 'ws_losses_restore', 'ws_losses_force', 'ws_save', 'ws_discard', 'ws_saved', 'ws_discarded', 'ws_unsaved', 'ws_send', 'ws_placeholder',
        'ws_base_function_own', 'ws_base_function_colleague', 'ws_base_function_learner',
        'ws_check_button', 'ws_check_choose', 'ws_check_run', 'ws_check_none_chosen', 'ws_check_working', 'ws_check_clean', 'ws_check_change',
        'ws_model_solution_heading', 'ws_model_solution_detect', 'ws_model_solution_create', 'ws_model_solution_working',
        'ws_model_solution_none_found', 'ws_model_solution_none_created',
        'ws_tools_button', 'ws_tools_blocks', 'ws_source_file', 'ws_source_repository', 'ws_source_search', 'ws_ilias_folder_empty', 'ws_ilias_search_placeholder', 'ws_ilias_search', 'ws_ilias_searching', 'ws_ilias_none', 'ws_own_prompts_heading', 'ws_save_as_prompt_offer', 'ws_save_as_prompt', 'ws_prompt_saved', 'ws_package_item_toggle', 'ws_package_choose', 'ws_package_worksheet', 'ws_package_guide', 'ws_package_single', 'ws_package_recommended',
        'ws_welcome_empty', 'ws_welcome_page', 'ws_ai_notice', 'ws_changes_count', 'ws_inserts_count', 'ws_open_editor',
        'ws_status_draft', 'ws_status_saved', 'assistant_unavailable', 'saved_page_level_proposal', 'saved_page_level_confirm',
        'saved_page_insert_Information', 'saved_page_insert_Mnemonic', 'saved_page_insert_Example', 'saved_page_insert_Attention',
    ];

    public const CONSOLIDATED_PROMPTS = [
        'import_design_prompt' => 'import_prompt',
        'school_guidelines_scope_prompt' => 'page_guidelines_prompt',
        'sample_page_application_prompt' => 'page_guidelines_prompt',
        'teaching_review_prompt' => 'draft_review_prompt',
        'pdf_fidelity_review_prompt' => 'source_fidelity_review_prompt',
        'visible_page_audit_prompt' => 'page_audit_workflow_prompt',
        'source_comparison_audit_prompt' => 'page_audit_workflow_prompt',
    ];

    /** The text of a prompt as the administration stored it, or '' (no translation, no error). */
    public static function customPrompt(string $field, ?ilSetting $settings = null): string
    {
        return trim(self::storedPrompt($field));
    }

    /**
     * The text of a keyword of the prompt set in the language of the user, '' if the set has none. A text missing in
     * that language is translated from the source language first (see ilLearningPageAssistantPromptStore).
     * The parameter $settings is no longer used: prompts are not settings.
     */
    public static function storedPrompt(string $field, ?ilSetting $settings = null): string
    {
        return ilLearningPageAssistantPromptStore::get($field) ?? '';
    }

    /** Stores the text of a keyword in the prompt set of the current language (see ilLearningPageAssistantPromptStore). */
    public static function storePrompt(string $field, string $value, ?ilSetting $settings = null): void
    {
        ilLearningPageAssistantPromptStore::set($field, $value);
    }

    public static function activePromptField(string $field, ilSetting $settings): string
    {
        return isset(self::CONSOLIDATED_PROMPTS[$field]) && self::customPrompt($field, $settings) === ''
            ? self::CONSOLIDATED_PROMPTS[$field] : $field;
    }

    /**
     * The text of a prompt in the language of the user, from the prompt set of the database. A prompt missing in that
     * language is translated from the source language; if that is impossible, the user is told which prompt is missing.
     *
     * @throws ilLearningPageAssistantPromptMissingException
     */
    public static function prompt(string $field): string
    {
        $value = ilLearningPageAssistantPromptStore::get($field);
        if ($value === null) {
            throw new ilLearningPageAssistantPromptMissingException(self::text('prompt_missing', $field,
                ilLearningPageAssistantPromptStore::language()));
        }
        $value = trim($value);
        // The run history records which prompts a request used, in the version that applied.
        ilLearningPageAssistantTrace::prompt($field, $value);
        return $value;
    }

    /**
     * Target levels of the administration in the language of the user (keyword "levels" of the prompt set), each with
     * a prompt that describes the learners and how to write for them. The AI chooses one of them; teachers can choose
     * any other in the chat.
     *
     * @return list<array{name: string, description: string}>
     */
    public static function levels(): array
    {
        return self::levelList(json_decode(self::storedPrompt('levels'), true));
    }

    /**
     * The levels with their key: the same level has the same key in every language. A level of an earlier version
     * without a key gets the key of its place ("l1", "l2", …), which is how the languages matched before; a saved
     * level keeps its key, whatever is added, deleted or moved later.
     *
     * @return list<array{name: string, description: string, key: string}>
     */
    private static function levelList(mixed $stored): array
    {
        $levels = [];
        foreach (array_values(is_array($stored) ? $stored : []) as $index => $level) {
            $name = trim((string) ($level['name'] ?? ''));
            $key = is_string($level['key'] ?? null) && preg_match('/^l[0-9a-z]{1,16}$/D', $level['key']) ? $level['key'] : 'l' . ($index + 1);
            if ($name !== '' && mb_strlen($name) <= 120 && !isset($levels[mb_strtolower($name)])) {
                $levels[mb_strtolower($name)] = ['name' => $name,
                    'description' => mb_substr(trim((string) ($level['description'] ?? '')), 0, self::LEVEL_PROMPT_LIMIT), 'key' => $key];
            }
        }
        return array_values(array_slice($levels, 0, self::LEVEL_LIMIT));
    }

    /**
     * @param list<array{0: string, 1: string, 2?: string}> $levels the levels of the current language of the prompt set:
     *        name, description and key (a new level gets a key of its own)
     */
    public static function saveLevels(array $levels): void
    {
        self::storePrompt('levels', (string) json_encode(array_map(
            static fn(array $level): array => ['key' => is_string($level[2] ?? null) && $level[2] !== '' ? $level[2] : 'l' . bin2hex(random_bytes(4)),
                'name' => $level[0], 'description' => $level[1]],
            array_slice(array_values($levels), 0, self::LEVEL_LIMIT)
        ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The prompt of a level, case-insensitive; empty for a level typed freely in the chat. A page keeps the name of its
     * level in the language it was chosen in: a name of another language's set stands for the level with the same key.
     */
    public static function levelPrompt(string $name): string
    {
        $levels = self::levels();
        $wanted = mb_strtolower(trim($name));
        foreach ($levels as $level) {
            if (mb_strtolower($level['name']) === $wanted) {
                return $level['description'];
            }
        }
        $byKey = array_column($levels, 'description', 'key');
        foreach (ilLearningPageAssistantPromptStore::languages() as $language) {
            foreach (self::levelList(json_decode((string) ilLearningPageAssistantPromptStore::raw('levels', $language), true)) as $level) {
                if (mb_strtolower($level['name']) === $wanted && isset($byKey[$level['key']])) {
                    return $byKey[$level['key']];
                }
            }
        }
        return '';
    }

    /** The model of the active AI connection; without a choice a default of its provider. */
    public static function aiModel(): string
    {
        $connection = ilLearningPageAssistantConnections::active();
        return $connection['model'] !== '' ? $connection['model']
            : ilLearningPageAssistantAiCatalog::provider($connection['provider'])['model'];
    }

    /** The model for the AI page plan; without an own choice the general model. */
    public static function planModel(): string
    {
        $model = ilLearningPageAssistantConnections::active()['plan_model'];
        return $model !== '' ? $model : self::aiModel();
    }

    /**
     * Web address of the plugin's assets folder, ending with a slash.
     * It is derived from the name of the folder the plugin is installed in, so that a renamed
     * or moved plugin folder keeps working without changes in the code.
     */
    public static function assetsUrl(): string
    {
        return rtrim(ILIAS_HTTP_PATH, '/') . '/Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/'
            . rawurlencode(basename(dirname(__DIR__))) . '/assets/';
    }

    /** Where the last AI page plan is kept for diagnosis (outside the web root, in the ILIAS data directory). */
    public static function lastPlanFile(): string
    {
        return rtrim(ilFileUtils::getDataDir(), '/') . '/xlpa_last_page_plan.json';
    }

    public static function learningPageGuidelines(?ilSetting $settings = null): string
    {
        return self::prompt('page_guidelines_prompt');
    }

    protected function init(): void
    {
        global $DIC;

        if (isset($DIC['global_screen'])) {
            $this->getGlobalScreenProviderCollection()->setToolProvider(
                new ilLearningPageAssistantToolProvider($DIC, $this)
            );
        }
    }

    /**
     * After the first installation, the school prompts, button assignments and general switches of the prompt file of
     * the system language are taken over. Prompts, levels, page plans and checks are already in the prompt sets of the
     * database (ilLearningPageAssistantPromptSeed, database update 16). An installation that already has school prompts
     * is left unchanged.
     */
    protected function afterUpdate(): void
    {
        $settings = self::settings();
        if ($settings->get('bundled_prompts_installed', '') !== '') {
            return;
        }
        $settings->set('bundled_prompts_installed', '1');
        try {
            if (!ilLearningPageAssistantDocuments::available() || ilLearningPageAssistantDocuments::forOwner(0) !== []) {
                return;
            }
            global $DIC;
            $data = ilLearningPageAssistantPromptSeed::bundle(dirname(__DIR__), (string) ($DIC->settings()->get('language') ?: 'en'));
            if ($data === []) {
                return;
            }
            $data['prompts'] = [];
            unset($data['levels'], $data['level_prompt'], $data['page_plans'], $data['page_checks'], $data['page_check_packages']);
            ilLearningPageAssistantConfigGUI::applyPromptData($settings, $data);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::warning('Learning Page Assistant: bundled prompts could not be installed: ' . $error->getMessage());
        }
    }

    public function getPluginName(): string
    {
        return 'LearningPageAssistant';
    }

    /**
     * Text that the database can store: the ILIAS database uses a character set without four-byte characters
     * (e.g. emoji), so these are replaced by U+FFFD; storing them would fail.
     */
    public static function storable(string $text): string
    {
        return (string) preg_replace('/[\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", $text);
    }

    /**
     * Keys of texts that are no texts of the user interface: words and labels that go to the AI, text that is written
     * onto learning pages (headings, captions, the example pattern pages), word lists for recognising parts of a
     * document, and the texts of the school prompts of the plugin. They are texts of the prompt set in the database
     * (ilLearningPageAssistantPromptStore), each language its own, never language variables.
     */
    public const CONTENT_KEY_PREFIXES = [
        'ai_label_', 'label_perspective_', 'optimization_', 'review_', 'outline_', 'checklist_',
        'pattern_worksheet_', 'pattern_general_', 'pattern_default_use_', 'page_plan_solution_',
        'school_transitions_', 'worksheet_pattern_school_', 'worksheet_fill_school_', 'multi_upload_school_', 'gender_language_school_',
        'learner_review_light_', 'learner_review_deep_', 'learner_motivation_',
    ];

    /** Single keys of texts of the prompt set (see CONTENT_KEY_PREFIXES). */
    public const CONTENT_KEYS = [
        'ws_polish_request', 'ws_own_prompt_request', 'saved_page_level_language',
        'saved_page_solution_caption', 'page_fallback_title', 'image_fallback_label', 'import_chapter',
        'introductory_chapter_title', 'graphic_title', 'pdf_qr_link', 'help_accordion_query', 'pattern_page_title',
        'pattern_editor_module_title', 'pattern_editor_module_description', 'page_checklist_title',
    ];

    /**
     * Whether a key names a text of the prompt set rather than a language variable of the user interface. A prompt
     * (PROMPT_FIELDS) is none, even where its key begins like one ("review_findings_language_prompt"): it is edited
     * under Prompts, not again among the texts.
     */
    public static function isContentKey(string $key): bool
    {
        if (in_array($key, self::PROMPT_FIELDS, true)) {
            return false;
        }
        if (in_array($key, self::CONTENT_KEYS, true) || preg_match('/^ws_perspective_[a-z_]+_request$/D', $key) === 1) {
            return true;
        }
        foreach (self::CONTENT_KEY_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A text of the prompt set (see CONTENT_KEY_PREFIXES) in the language of the user, with values for its
     * placeholders (%s). Missing in that language, it is translated from the source language first.
     *
     * @throws ilLearningPageAssistantPromptMissingException
     */
    public static function content(string $key, string|int ...$values): string
    {
        $text = ilLearningPageAssistantPromptStore::get($key);
        // The administration does not translate: there a missing text is shown in the source language.
        if ($text === null && !ilLearningPageAssistantPromptStore::translatesMissing()) {
            $text = ilLearningPageAssistantPromptStore::raw($key, ilLearningPageAssistantPromptStore::sourceLanguage());
        }
        if ($text === null) {
            throw new ilLearningPageAssistantPromptMissingException(self::text('prompt_missing', $key,
                ilLearningPageAssistantPromptStore::language()));
        }
        return $values ? vsprintf($text, $values) : $text;
    }

    /**
     * A text of the prompt set that the plugin writes onto a learning page (a heading, a caption, a chapter title), in
     * the language of the page's content (ilLearningPageAssistantContentLanguage), not that of the user. Missing in
     * that language, it is translated from the source language first.
     *
     * @throws ilLearningPageAssistantPromptMissingException
     */
    public static function pageText(string $key, string|int ...$values): string
    {
        $language = ilLearningPageAssistantContentLanguage::current();
        if ($language === '') {
            return self::content($key, ...$values);
        }
        $text = ilLearningPageAssistantPromptStore::get($key, $language);
        if ($text === null) {
            throw new ilLearningPageAssistantPromptMissingException(self::text('prompt_missing', $key, $language));
        }
        return $values ? vsprintf($text, $values) : $text;
    }

    /**
     * A text the plugin itself writes onto pages (e.g. the caption of a solution accordion), in every language of the
     * prompt sets, lowercase: the plugin recognises its own marks on a page whatever language the page is in. Labels the
     * plugin did not write are not recognised by words; the AI finds them.
     *
     * @return list<string>
     */
    public static function ownTexts(string $key): array
    {
        static $cache = [];
        if (!isset($cache[$key])) {
            $texts = [];
            foreach (ilLearningPageAssistantPromptStore::languages() as $language) {
                $text = mb_strtolower(trim((string) ilLearningPageAssistantPromptStore::raw($key, $language)));
                if ($text !== '') {
                    $texts[] = $text;
                }
            }
            $cache[$key] = array_values(array_unique($texts));
        }
        return $cache[$key];
    }

    /** Whether a text begins with one of the plugin's own texts of a key (see ownTexts()), as a whole word. */
    public static function startsWithOwnText(string $text, string $key): bool
    {
        $text = mb_strtolower(ltrim($text));
        foreach (self::ownTexts($key) as $own) {
            if (str_starts_with($text, $own) && !preg_match('/^[\p{L}\p{N}]/u', mb_substr($text, mb_strlen($own), 1))) {
                return true;
            }
        }
        return false;
    }

    /**
     * A text of the user interface: a language variable of the plugin. A key of a text of the prompt set is read from
     * there instead (see content()), so that no such text is ever taken from the language files.
     */
    public static function text(string $key, string|int ...$values): string
    {
        if (self::isContentKey($key)) {
            return self::content($key, ...$values);
        }
        global $DIC;
        $text = $DIC['component.factory']->getPlugin(self::activeId())->txt($key);
        return $values ? vsprintf($text, $values) : $text;
    }
}
