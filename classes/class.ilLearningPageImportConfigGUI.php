<?php

declare(strict_types=1);

require_once __DIR__ . '/class.ilLearningPageImportDocuments.php';
require_once __DIR__ . '/class.ilLearningPageImportFeedback.php';
require_once __DIR__ . '/class.ilLearningPageImportPattern.php';
require_once __DIR__ . '/class.ilLearningPageImportSavedPage.php';

/**
 * @ilCtrl_IsCalledBy ilLearningPageImportConfigGUI: ilObjComponentSettingsGUI
 */
class ilLearningPageImportConfigGUI extends ilPluginConfigGUI
{
    /** Editable prompts, in the order of the workflow. */
    private const PROMPTS = [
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
        'audit_prompt' => ['config_prompt_audit', 4],
        'quality_prompt' => ['config_prompt_quality', 4],
        'learner_chat_prompt' => ['config_prompt_learner_chat', 4],
    ];

    private const PROMPT_LIMIT = 4000;

    /** Tabs of the administration with their language keys. */
    private const SECTIONS = [
        'connection' => 'config_tab_connection',
        'prompts' => 'config_tab_prompts',
        'documents' => 'config_tab_documents',
        'levels' => 'config_tab_levels',
        'learners' => 'config_tab_learners',
        'feedback' => 'config_tab_feedback',
        'pattern' => 'config_tab_pattern',
        'help' => 'config_tab_help',
    ];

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
        if ($DIC->http()->wrapper()->query()->has('xlpa_last_plan') && is_file(ilLearningPageImportPlugin::lastPlanFile())) {
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            readfile(ilLearningPageImportPlugin::lastPlanFile());
            exit;
        }
        $ctrl = $DIC->ctrl();
        $token = ilSession::get('schab_config_csrf');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            ilSession::set('schab_config_csrf', $token);
        }
        $settings = ilLearningPageImportPlugin::settings();
        // Each task of the administration has its own tab.
        $section = $DIC->http()->wrapper()->query()->has('xlpa_section')
            ? $DIC->http()->wrapper()->query()->retrieve('xlpa_section', $DIC->refinery()->kindlyTo()->string()) : 'connection';
        $section = in_array($section, array_keys(self::SECTIONS), true) ? $section : 'connection';
        $tabs = $DIC->tabs();
        foreach (self::SECTIONS as $id => $label) {
            $ctrl->setParameter($this, 'xlpa_section', $id);
            $tabs->addSubTab('xlpa_' . $id, $this->txt($label), $ctrl->getLinkTarget($this, 'configure'));
        }
        $tabs->activateSubTab('xlpa_' . $section);
        $ctrl->setParameter($this, 'xlpa_section', $section);
        if (in_array($cmd, ['saveConnection', 'savePrompts', 'saveLearners', 'refreshIliasHelp', 'uploadDocument', 'saveDocument', 'rebuildDocument', 'deleteDocument', 'saveLevelPrompt', 'saveLevel', 'addLevel', 'deleteLevel', 'resetLevels', 'clearFeedback', 'createPattern', 'resetPattern', 'editPattern', 'commitPattern', 'discardPattern', 'savePattern'], true)) {
            $request = $DIC->http()->request();
            $body = (array) $request->getParsedBody();
            $submittedToken = $body['csrf'] ?? null;
            if ($request->getMethod() !== 'POST' || !is_string($submittedToken) || !hash_equals($token, $submittedToken)) {
                $template->setOnScreenMessage('failure', $this->txt('config_session_invalid'));
                return;
            }
            $message = match ($cmd) {
                'saveConnection' => $this->saveConnection($settings, $body),
                'savePrompts' => $this->savePrompts($settings, $body),
                'saveLearners' => $this->saveLearners($settings, $body),
                'refreshIliasHelp' => ['success', sprintf($this->txt('editor_help_refresh_result'), ilLearningPageImportHelp::countActivePages())],
                'uploadDocument' => $this->uploadDocument($request, $body),
                'saveDocument', 'rebuildDocument', 'deleteDocument' => $this->changeDocument($cmd, $body),
                'saveLevelPrompt' => $this->saveLevelPrompt($settings, $body),
                'saveLevel', 'addLevel', 'deleteLevel' => $this->changeLevel($cmd, $body),
                'resetLevels' => $this->resetLevels(),
                'clearFeedback' => $this->clearFeedback(),
                'createPattern', 'resetPattern', 'editPattern', 'commitPattern', 'discardPattern', 'savePattern' => $this->changePattern($cmd, $settings, $body),
            };
            $template->setOnScreenMessage($message[0], $message[1], $message[0] === 'success');
            if ($message[0] === 'success') {
                $ctrl->redirect($this, 'configure');
                return;
            }
        }
        $template->setContent($this->render($settings, $ctrl->getFormAction($this), $token, $section));
    }

    private function changePattern(string $cmd, ilSetting $settings, array $body): array
    {
        global $DIC;
        try {
            if ($cmd === 'createPattern') {
                ilLearningPageImportPattern::createBasic();
                return ['success', $this->txt('config_pattern_created')];
            }
            if ($cmd === 'editPattern' || $cmd === 'resetPattern') {
                // The ILIAS editor opens on the temporary page; the administration stays where it is.
                $DIC->ctrl()->redirectToURL(ilLearningPageImportPattern::startEditing($cmd === 'resetPattern'));
            }
            if ($cmd === 'commitPattern') {
                return ilLearningPageImportPattern::commitEditing()
                    ? ['success', $this->txt('config_pattern_committed')] : ['failure', $this->txt('config_pattern_missing')];
            }
            if ($cmd === 'discardPattern') {
                ilLearningPageImportPattern::discardEditing();
                return ['success', $this->txt('config_pattern_discarded')];
            }
            $settings->set('pattern_enabled', ($body['pattern_enabled'] ?? '') === '1' ? '1' : '0');
            return ['success', $this->txt('config_pattern_saved')];
        } catch (Throwable $error) {
            error_log('LearningPageImport pattern: ' . $error->getMessage());
            return ['failure', $this->txt('config_pattern_failed') . ' (' . $error->getMessage() . ')'];
        }
    }

    private function clearFeedback(): array
    {
        ilLearningPageImportFeedback::clear();
        return ['success', $this->txt('config_feedback_cleared')];
    }

    /**
     * Models to choose from: the list of the AI service (asked at most once a day with the stored key), else a short
     * list of common models. Any other model name can still be typed in.
     */
    private function availableModels(ilSetting $settings): array
    {
        $cached = json_decode($settings->get('ai_models_cache', ''), true);
        if (is_array($cached) && ($cached['time'] ?? 0) > time() - 86400 && is_array($cached['models'] ?? null) && $cached['models']) {
            return $cached['models'];
        }
        $models = [];
        $key = ilLearningPageImportCredential::load();
        if ($key !== null) {
            $curl = curl_init(rtrim($settings->get('ai_base_url', '') ?: 'https://api.openai.com/v1', '/') . '/models');
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 6,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key]]);
            $raw = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            foreach ($status === 200 && is_string($raw) ? (json_decode($raw, true)['data'] ?? []) : [] as $entry) {
                $id = is_array($entry) && is_string($entry['id'] ?? null) ? $entry['id'] : '';
                // Text models only: no audio, image, speech, embedding or moderation models.
                if (preg_match('/^[A-Za-z0-9._:\/-]{1,100}$/', $id)
                    && !preg_match('/audio|realtime|tts|transcribe|whisper|dall-e|image|embedding|moderation|search|davinci|babbage|codex/i', $id)) {
                    $models[] = $id;
                }
            }
        }
        if (!$models) {
            return ['gpt-5', 'gpt-5-mini', 'gpt-5-nano', 'gpt-4.1', 'gpt-4.1-mini', 'gpt-4o', 'o3', 'o4-mini'];
        }
        rsort($models);
        $models = array_slice(array_values(array_unique($models)), 0, 80);
        $settings->set('ai_models_cache', json_encode(['time' => time(), 'models' => $models]));
        return $models;
    }

    private function txt(string $key): string
    {
        return $this->getPluginObject()->txt($key);
    }

    private function saveConnection(ilSetting $settings, array $body): array
    {
        $provider = ($body['ai_provider'] ?? '') === 'compatible' ? 'compatible' : 'openai';
        $baseUrl = trim((string) ($body['ai_base_url'] ?? ''));
        $model = trim((string) ($body['ai_model'] ?? ''));
        if ($baseUrl !== '' && (!filter_var($baseUrl, FILTER_VALIDATE_URL) || !preg_match('~^https://~i', $baseUrl))) {
            return ['failure', $this->txt('config_url_invalid')];
        }
        if ($model !== '' && !preg_match('/^[A-Za-z0-9._:\/-]{1,100}$/', $model)) {
            return ['failure', $this->txt('config_model_invalid')];
        }
        $apiKey = trim((string) ($body['ai_key'] ?? ''));
        if ($apiKey !== '') {
            if (strlen($apiKey) > 1024 || preg_match('/\s/', $apiKey)) {
                return ['failure', $this->txt('config_key_invalid')];
            }
            if (!ilLearningPageImportCredential::save($apiKey)) {
                return ['failure', $this->txt('config_key_encryption_missing')];
            }
        }
        $settings->set('ai_provider', $provider);
        $settings->set('ai_base_url', $baseUrl);
        $settings->set('ai_model', $model);
        $effort = in_array($body['ai_effort'] ?? '', ['low', 'medium', 'high'], true) ? $body['ai_effort'] : '';
        $settings->set('ai_effort', $effort);
        $settings->set('page_plan', ($body['page_plan'] ?? '') === '1' ? '1' : '0');
        $planModel = trim((string) ($body['plan_model'] ?? ''));
        if ($planModel !== '' && !preg_match('/^[A-Za-z0-9._:\/-]{1,100}$/', $planModel)) {
            return ['failure', $this->txt('config_model_invalid')];
        }
        $settings->set('plan_model', $planModel);
        return ['success', $this->txt('config_connection_saved')];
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
            // Storing nothing keeps the default prompt, which can then improve with plugin updates.
            $settings->set($field, $value === $this->defaultPrompt($field) ? '' : $value);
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
        $buttons = array_values(array_intersect(ilLearningPageImportDocuments::BUTTONS, (array) ($body['doc_buttons'] ?? [])));
        $prompt = mb_substr(trim((string) ($body['doc_prompt'] ?? '')), 0, ilLearningPageImportDocuments::MAX_PROMPT);
        $title = trim((string) ($body['doc_title'] ?? ''));
        $upload = $request->getUploadedFiles()['doc_file'] ?? null;
        $hasFile = $upload instanceof \Psr\Http\Message\UploadedFileInterface && $upload->getError() !== UPLOAD_ERR_NO_FILE;
        if (!$buttons || $title === '' && !$hasFile) {
            return ['failure', $this->txt('docs_name_buttons_required')];
        }
        if (!ilLearningPageImportDocuments::available()) {
            return ['failure', $this->txt('docs_table_missing')];
        }
        if (!$hasFile) {
            if ($prompt === '') {
                return ['failure', $this->txt('docs_prompt_required')];
            }
            ilLearningPageImportDocuments::add(0, $title, '', '', '', $prompt, 0, $buttons);
            return ['success', $this->txt('docs_saved')];
        }
        if ($upload->getError() !== UPLOAD_ERR_OK || ($upload->getSize() ?? PHP_INT_MAX) > ilLearningPageImportDocuments::MAX_FILE) {
            return ['failure', $this->txt('docs_upload_failed')];
        }
        $name = (string) $upload->getClientFilename();
        $temporary = tempnam(sys_get_temp_dir(), 'xlpa-doc-');
        try {
            $upload->moveTo($temporary);
            $text = ilLearningPageImportDocuments::extractText($temporary, $name);
            $title = $title ?: pathinfo($name, PATHINFO_FILENAME);
            ilLearningPageImportDocuments::add(0, $title, $name, $text, ilLearningPageImportChatGUI::documentChecklist($title, $text),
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
        $document = $id ? ilLearningPageImportDocuments::get($id, 0) : null;
        if ($document === null) {
            return ['failure', $this->txt('docs_missing')];
        }
        try {
            match ($cmd) {
                'saveDocument' => ilLearningPageImportDocuments::update($id, 0, (string) ($body['doc_title'] ?? ''), (string) ($body['doc_checklist'] ?? ''),
                    (string) ($body['doc_prompt'] ?? ''), ((array) ($body['doc_buttons'] ?? [])) ?: null),
                'rebuildDocument' => trim($document['text']) === '' ? throw new RuntimeException($this->txt('docs_no_source'))
                    : ilLearningPageImportDocuments::update($id, 0, $document['title'],
                        ilLearningPageImportChatGUI::documentChecklist($document['title'], $document['text'])),
                'deleteDocument' => ilLearningPageImportDocuments::delete($id, 0),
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
        $settings->set('level_prompt', $analysis === $this->defaultPrompt('level_prompt') ? '' : $analysis);
        return ['success', $this->txt('config_level_prompt_saved')];
    }

    /** Each level is saved, added or deleted on its own. */
    private function changeLevel(string $cmd, array $body): array
    {
        $levels = array_map(static fn(array $level): array => [$level['name'], $level['description']], ilLearningPageImportPlugin::levels());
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
            ilLearningPageImportPlugin::saveLevels($levels);
            return ['success', sprintf($this->txt('config_level_deleted'), $name)];
        }
        $name = is_string($body['level_name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $body['level_name']) ?? '') : '';
        $prompt = is_string($body['level_text'] ?? null) ? trim($body['level_text']) : '';
        if ($name === '') {
            return ['failure', $this->txt('config_level_name_missing')];
        }
        if (mb_strlen($name) > 120 || mb_strlen($prompt) > ilLearningPageImportPlugin::LEVEL_PROMPT_LIMIT) {
            return ['failure', sprintf($this->txt('config_level_too_long'), 120, ilLearningPageImportPlugin::LEVEL_PROMPT_LIMIT)];
        }
        foreach ($levels as $other => [$otherName]) {
            if ($other !== $index && mb_strtolower($otherName) === mb_strtolower($name)) {
                return ['failure', sprintf($this->txt('config_level_duplicate'), $name)];
            }
        }
        if ($cmd === 'addLevel') {
            if (count($levels) >= ilLearningPageImportPlugin::LEVEL_LIMIT) {
                return ['failure', sprintf($this->txt('config_level_too_many'), ilLearningPageImportPlugin::LEVEL_LIMIT)];
            }
            $levels[] = [$name, $prompt];
        } else {
            $levels[$index] = [$name, $prompt];
        }
        ilLearningPageImportPlugin::saveLevels($levels);
        return ['success', sprintf($this->txt('config_level_saved'), $name)];
    }

    private function resetLevels(): array
    {
        ilLearningPageImportPlugin::settings()->set('level_prompt', '');
        ilLearningPageImportPlugin::saveLevels(null);
        return ['success', $this->txt('config_levels_reset_done')];
    }

    private function saveLearners(ilSetting $settings, array $body): array
    {
        $settings->set('learner_chat_enabled', ($body['learner_chat_enabled'] ?? '') === '1' ? '1' : '0');
        $settings->set('frame_media', ($body['frame_media'] ?? '') === '1' ? '1' : '0');
        return ['success', $this->txt('config_learners_saved')];
    }

    private function defaultPrompt(string $field): string
    {
        return match ($field) {
            'page_guidelines_prompt' => ilLearningPageImportPlugin::LEARNING_PAGE_GUIDELINES,
            'audit_prompt' => 'Prüfe als unabhängige zweite KI die Seite aus Lernersicht. Prüfe Vollständigkeit, Aufgabenverständlichkeit, Lesereihenfolge, Überschriften, Bildbezüge, Tabellen und Barrierefreiheit.',
            'quality_prompt' => 'Prüfe streng. Fehlende Aufgaben, unlesbare Bilder, fehlerhafte Tabellen und Änderungen am fachlichen Sinn sperren die Freigabe.',
            default => ilLearningPageImportPlugin::DEFAULT_PROMPTS[$field] ?? '',
        };
    }

    private function render(ilSetting $settings, string $formAction, string $token, string $section): string
    {
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $t = fn(string $key): string => $e($this->txt($key));
        $action = $e($formAction);
        $keyStatus = ilLearningPageImportCredential::load() === null ? $t('config_key_none') : $t('config_key_present');
        $provider = $settings->get('ai_provider', 'openai');
        $openaiSelected = $provider === 'openai' ? ' selected' : '';
        $compatibleSelected = $provider === 'compatible' ? ' selected' : '';
        $baseUrl = $e($settings->get('ai_base_url', ''));
        $model = $e($settings->get('ai_model', ''));
        $pagePlanChecked = $settings->get('page_plan', '0') === '1' ? ' checked' : '';
        $planModel = $e($settings->get('plan_model', ''));
        $modelOptions = '';
        foreach ($this->availableModels($settings) as $name) {
            $modelOptions .= '<option value="' . $e($name) . '"></option>';
        }
        $lastPlan = is_file(ilLearningPageImportPlugin::lastPlanFile())
            ? '<p><a href="' . $action . (str_contains($formAction, '?') ? '&amp;' : '?') . 'xlpa_last_plan=1" target="_blank" rel="noopener">'
                . $t('config_last_plan') . '</a> (' . $e(date('d.m.Y H:i', (int) filemtime(ilLearningPageImportPlugin::lastPlanFile()))) . ')</p>'
            : '';
        $effortOptions = '';
        foreach (['' => 'config_effort_auto', 'low' => 'config_effort_low', 'medium' => 'config_effort_medium', 'high' => 'config_effort_high'] as $value => $key) {
            $selected = $settings->get('ai_effort', '') === $value ? ' selected' : '';
            $effortOptions .= '<option value="' . $value . '"' . $selected . '>' . $t($key) . '</option>';
        }
        // One look for every tab: each unit is a framed box with its own save button.
        $box = 'border:1px solid #d5dde6;border-radius:4px;padding:.75rem 1rem;margin-bottom:1rem;background:#fafbfc';
        $boxHeading = 'margin:0 0 .5rem;font-weight:600';
        $prompts = '';
        foreach (self::PROMPTS as $field => [$label, $rows]) {
            $value = trim($settings->get($field, ''));
            $value = $e($value !== '' ? $value : $this->defaultPrompt($field));
            $limit = self::PROMPT_LIMIT;
            $prompts .= <<<HTML
                <form method="post" action="{$action}" style="{$box}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <h4 style="{$boxHeading}"><label for="schab-{$field}" style="font-weight:600;margin:0">{$t($label)}</label></h4>
                    <p class="help-block">{$t($label . '_info')}</p>
                    <div class="form-group">
                        <textarea class="form-control" id="schab-{$field}" name="{$field}" rows="{$rows}" maxlength="{$limit}">{$value}</textarea>
                    </div>
                    <button class="btn btn-primary" name="cmd[savePrompts]" type="submit">{$t('config_save')}</button>
                </form>
                HTML;
        }
        $learnerChecked = $settings->get('learner_chat_enabled', '0') === '1' ? ' checked' : '';
        $frameChecked = $settings->get('frame_media', '1') === '1' ? ' checked' : '';
        $documents = '';
        $buttonBoxes = function (string $id, array $chosen) use ($t): string {
            $html = '';
            foreach (ilLearningPageImportDocuments::BUTTONS as $button) {
                $checked = in_array($button, $chosen, true) ? ' checked' : '';
                $html .= "<label class=\"checkbox-inline\"><input type=\"checkbox\" name=\"doc_buttons[]\" value=\"{$button}\"{$checked}> "
                    . $t('ws_perspective_' . $button) . '</label> ';
            }
            return "<div class=\"form-group\"><label>{$t('docs_buttons')}</label><div>{$html}</div></div>";
        };
        foreach (ilLearningPageImportDocuments::forOwner(0) as $document) {
            $id = $document['id'];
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
                    <h4 style="{$boxHeading}">{$e($document['title'])}</h4>
                    <div class="form-group">
                        <label for="xlpa-doc-title-{$id}">{$t('docs_title')}</label>
                        <input class="form-control" id="xlpa-doc-title-{$id}" name="doc_title" maxlength="200" value="{$e($document['title'])}">
                    </div>
                    {$boxes}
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
        }
        $newButtons = $buttonBoxes('new', ['colleague']);
        $levelRows = '';
        $levelLimit = ilLearningPageImportPlugin::LEVEL_PROMPT_LIMIT;
        // Every level is a form of its own with its own save button; one empty form below adds a level.
        $levels = ilLearningPageImportPlugin::levels();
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
        $analysisPrompt = $e(ilLearningPageImportPlugin::prompt('level_prompt'));
        $promptLimit = self::PROMPT_LIMIT;
        $sections = [];
        $sections['connection'] = <<<HTML
            <h2>{$t('config_connection_heading')}</h2>
            <form method="post" action="{$action}" style="{$box}">
                <p>{$keyStatus}</p>
                <input type="hidden" name="csrf" value="{$token}">
                <div class="form-group">
                    <label for="schab-ai-provider">{$t('config_provider')}</label>
                    <select class="form-control" id="schab-ai-provider" name="ai_provider">
                        <option value="openai"{$openaiSelected}>{$t('config_provider_openai')}</option>
                        <option value="compatible"{$compatibleSelected}>{$t('config_provider_compatible')}</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="schab-ai-base-url">{$t('config_base_url')}</label>
                    <p class="help-block">{$t('config_base_url_info')}</p>
                    <input class="form-control" id="schab-ai-base-url" name="ai_base_url" type="url" maxlength="300" value="{$baseUrl}" placeholder="https://api.openai.com/v1">
                </div>
                <div class="form-group">
                    <label for="schab-ai-model">{$t('config_model')}</label>
                    <input class="form-control" id="schab-ai-model" name="ai_model" maxlength="100" value="{$model}" placeholder="gpt-5-mini" list="schab-models">
                    <datalist id="schab-models">{$modelOptions}</datalist>
                </div>
                <div class="form-group">
                    <label for="schab-ai-effort">{$t('config_effort')}</label>
                    <p class="help-block">{$t('config_effort_info')}</p>
                    <select class="form-control" id="schab-ai-effort" name="ai_effort">{$effortOptions}</select>
                </div>
                <div class="form-group">
                    <label for="schab-ai-key">{$t('config_key')}</label>
                    <p class="help-block">{$t('config_key_info')}</p>
                    <input class="form-control" id="schab-ai-key" name="ai_key" type="password" maxlength="1024" autocomplete="new-password">
                </div>
                <div class="checkbox">
                    <label><input type="checkbox" name="page_plan" value="1"{$pagePlanChecked}> {$t('config_page_plan')}</label>
                    <p class="help-block">{$t('config_page_plan_info')}</p>
                </div>
                <div class="form-group">
                    <label for="schab-plan-model">{$t('config_plan_model')}</label>
                    <p class="help-block">{$t('config_plan_model_info')}</p>
                    <input class="form-control" id="schab-plan-model" name="plan_model" maxlength="100" value="{$planModel}" placeholder="{$model}" list="schab-models">
                    {$lastPlan}
                </div>
                <button class="btn btn-primary" name="cmd[saveConnection]" type="submit">{$t('config_save')}</button>
            </form>
            HTML;
        $sections['prompts'] = <<<HTML
            <h2>{$t('config_prompts_heading')}</h2>
            <p>{$t('config_prompts_info')}</p>
            {$prompts}
            HTML;
        $sections['documents'] = <<<HTML
            <h2>{$t('docs_heading')}</h2>
            <p>{$t('docs_info')}</p>
            {$documents}
            <form method="post" action="{$action}" enctype="multipart/form-data" style="{$box}">
                <h4 style="{$boxHeading}">{$t('docs_new')}</h4>
                <input type="hidden" name="csrf" value="{$token}">
                <div class="form-group">
                    <label for="xlpa-doc-new-title">{$t('docs_title')}</label>
                    <input class="form-control" id="xlpa-doc-new-title" name="doc_title" maxlength="200">
                </div>
                {$newButtons}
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
            HTML;
        $sections['levels'] = <<<HTML
            <h2>{$t('config_levels_heading')}</h2>
            <p>{$t('config_levels_info')}</p>
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <div class="form-group">
                    <label for="schab-level_prompt">{$t('config_prompt_level')}</label>
                    <p class="help-block">{$t('config_prompt_level_info')}</p>
                    <textarea class="form-control" id="schab-level_prompt" name="level_prompt" rows="6" maxlength="{$promptLimit}">{$analysisPrompt}</textarea>
                </div>
                <button class="btn btn-primary" name="cmd[saveLevelPrompt]" type="submit">{$t('config_save')}</button>
            </form>
            <h3>{$t('config_level_list')}</h3>
            <p class="help-block">{$t('config_level_list_info')}</p>
            {$levelRows}
            <form method="post" action="{$action}">
                <input type="hidden" name="csrf" value="{$token}">
                <button class="btn btn-default" name="cmd[resetLevels]" type="submit">{$t('config_levels_reset')}</button>
                <span class="help-block" style="display:inline">{$t('config_levels_reset_info')}</span>
            </form>
            HTML;
        $sections['learners'] = <<<HTML
            <h2>{$t('config_learners_heading')}</h2>
            <form method="post" action="{$action}" style="{$box}">
                <input type="hidden" name="csrf" value="{$token}">
                <div class="checkbox">
                    <label><input type="checkbox" name="learner_chat_enabled" value="1"{$learnerChecked}> {$t('config_learner_chat')}</label>
                </div>
                <p class="help-block">{$t('config_learner_chat_info')}</p>
                <div class="checkbox">
                    <label><input type="checkbox" name="frame_media" value="1"{$frameChecked}> {$t('config_frame_media')}</label>
                </div>
                <p class="help-block">{$t('config_frame_media_info')}</p>
                <button class="btn btn-primary" name="cmd[saveLearners]" type="submit">{$t('config_save')}</button>
            </form>
            HTML;
        $feedbackText = $e(ilLearningPageImportFeedback::asText());
        $feedbackCount = ilLearningPageImportFeedback::count();
        $feedbackEmpty = $feedbackCount === 0 ? '<p>' . $t('config_feedback_empty') . '</p>' : '';
        $feedbackNote = ilLearningPageImportFeedback::available() ? '' : '<p class="help-block">' . $t('config_feedback_update') . '</p>';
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
        $editing = ilLearningPageImportPattern::editing();
        $editingBox = '';
        if ($editing !== null) {
            $editorUrl = $e(ilLearningPageImportPattern::editorUrl());
            $editingBox = <<<HTML
                <form method="post" action="{$action}" style="{$box};border-color:#c9a227;background:#fffbea">
                    <input type="hidden" name="csrf" value="{$token}">
                    <p><strong>{$t('config_pattern_editing')}</strong></p>
                    <p class="help-block">{$t('config_pattern_editing_info')}</p>
                    <a class="btn btn-default" href="{$editorUrl}" target="_blank" rel="noopener">{$t('config_pattern_continue')}</a>
                    <button class="btn btn-primary" name="cmd[commitPattern]" type="submit">{$t('config_pattern_commit')}</button>
                    <button class="btn btn-link" name="cmd[discardPattern]" type="submit">{$t('config_pattern_discard')}</button>
                </form>
                HTML;
        }
        // Editing opens in a new tab; this page reloads to show the buttons for taking the page back.
        $openEditor = 'target="_blank" onsubmit="setTimeout(function(){location.reload();},2500);"';
        if (ilLearningPageImportPattern::exists()) {
            $outline = $e(implode("\n", ilLearningPageImportPattern::outline()));
            try {
                $presentation = ilLearningPageImportPattern::render();
            } catch (Throwable $error) {
                $presentation = '<p>' . $t('config_pattern_render_failed') . '</p><p class="help-block">'
                    . $e($error::class . ': ' . mb_substr($error->getMessage(), 0, 300) . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')') . '</p>';
                error_log('LearningPageImport pattern render: ' . $error->getMessage());
            }
            $styleLinks = '';
            try {
                foreach ([ilObjStyleSheet::getContentStylePath(0), ilObjStyleSheet::getSyntaxStylePath()] as $path) {
                    if ($path !== '') {
                        $styleLinks .= '<link rel="stylesheet" href="' . $e($path) . '">';
                    }
                }
            } catch (Throwable) {
            }
            $patternChecked = $settings->get('pattern_enabled', '1') === '1' ? ' checked' : '';
            $resetConfirm = $e(json_encode($this->txt('config_pattern_reset_confirm'), JSON_UNESCAPED_UNICODE) ?: '""');
            $editButton = $editing === null
                ? '<button class="btn btn-default" name="cmd[editPattern]" type="submit">' . $t('config_pattern_view_edit') . '</button>' : '';
            $patternBody = <<<HTML
                {$editingBox}
                <div style="{$box}">
                    <form method="post" action="{$action}" {$openEditor} style="display:inline">
                        <input type="hidden" name="csrf" value="{$token}">
                        <div class="btn-group" role="group" style="margin-bottom:8px">
                            <button type="button" class="btn btn-primary" data-xlpa-view="presentation">{$t('config_pattern_view_presentation')}</button>
                            <button type="button" class="btn btn-default" data-xlpa-view="ai">{$t('config_pattern_view_ai')}</button>
                            {$editButton}
                        </div>
                    </form>
                    {$styleLinks}
                    <div data-xlpa-panel="presentation" style="border:1px solid #d5dde6;border-radius:4px;padding:1rem;background:#fff;max-height:70vh;overflow:auto">{$presentation}</div>
                    <div data-xlpa-panel="ai" hidden>
                        <p class="help-block">{$t('config_pattern_outline')}</p>
                        <textarea class="form-control" rows="18" readonly style="font-family:monospace;font-size:12px">{$outline}</textarea>
                    </div>
                    <script>
                        (function () {
                            const buttons = document.querySelectorAll('[data-xlpa-view]');
                            buttons.forEach(button => button.addEventListener('click', () => {
                                buttons.forEach(other => other.className = 'btn ' + (other === button ? 'btn-primary' : 'btn-default'));
                                document.querySelectorAll('[data-xlpa-panel]').forEach(panel => panel.hidden = panel.dataset.xlpaPanel !== button.dataset.xlpaView);
                            }));
                        })();
                    </script>
                </div>
                <form method="post" action="{$action}" style="{$box}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <div class="checkbox">
                        <label><input type="checkbox" name="pattern_enabled" value="1"{$patternChecked}> {$t('config_pattern_enabled')}</label>
                    </div>
                    <button class="btn btn-primary" name="cmd[savePattern]" type="submit">{$t('config_save')}</button>
                </form>
                <form method="post" action="{$action}" target="_blank" style="{$box}" onsubmit="if (!confirm({$resetConfirm})) return false; setTimeout(function(){location.reload();},2500);">
                    <input type="hidden" name="csrf" value="{$token}">
                    <p class="help-block">{$t('config_pattern_reset_info')}</p>
                    <button class="btn btn-default" name="cmd[resetPattern]" type="submit">{$t('config_pattern_reset')}</button>
                </form>
                HTML;
        } else {
            $patternBody = <<<HTML
                {$editingBox}
                <form method="post" action="{$action}" style="{$box}">
                    <input type="hidden" name="csrf" value="{$token}">
                    <p class="help-block">{$t('config_pattern_create_info')}</p>
                    <button class="btn btn-primary" name="cmd[createPattern]" type="submit">{$t('config_pattern_create')}</button>
                </form>
                HTML;
        }
        $sections['pattern'] = <<<HTML
            <h2>{$t('config_tab_pattern')}</h2>
            <p class="help-block">{$t('config_pattern_info')}</p>
            {$patternBody}
            HTML;
        $sections['help'] = <<<HTML
            <h2>{$t('editor_help_button')}</h2>
            <form method="post" action="{$action}" style="{$box}">
                <p>{$t('editor_help_refresh_notice')}</p>
                <input type="hidden" name="csrf" value="{$token}">
                <button class="btn btn-primary" name="cmd[refreshIliasHelp]" type="submit">{$t('editor_help_refresh')}</button>
            </form>
            HTML;
        return $sections[$section] ?? $sections['connection'];
    }
}
