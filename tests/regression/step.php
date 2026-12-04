<?php

declare(strict_types=1);

/**
 * One step of a test run of the regression check, in a process of its own (the plugin ends each request with exit).
 *
 *   php step.php <case> <label> <step>
 *
 * Steps, in the order run.sh calls them (they are the requests the workspace sends for the same buttons):
 *   import        new page in the test module, page plan of the AI for the worksheet (like "Neu aufbauen")
 *   place         the result put into the page (like "In die Seite übernehmen")
 *   template      "Musterseite anwenden"        (Schulische Vorgaben with the pattern entry of the administration)
 *   fill          "Fehlende Infos ergänzen"     (Schulische Vorgaben with the fill entry of the administration)
 *   auto_plan     "Automatisch optimieren", the plan of the AI (what it would do)
 *   auto_own, auto_colleague, auto_learner   its steps, each with the parts the AI chose for that perspective
 *   indiv_learner "Individuell optimieren": Schülersicht with "Überleitungen und persönliche Ansprache" and
 *                 "Gründlich verbessern" in one pass
 *   indiv_own     "Individuell optimieren": Anwendersicht with all its parts
 *   save          saves the open draft (like "Übernehmen")
 *
 * Every step writes its answer (<nn>_<step>.json) and the page or draft after it (<nn>_<step>.xml) to
 * <ILIAS data>/xlpa_regression/runs/<label>/<case>/.
 */

require __DIR__ . '/bootstrap.php';

[$script, $case, $label, $step] = array_pad($argv, 4, '');
if (!preg_match('/^[a-z0-9_]+$/', $case . $label . $step)) {
    fwrite(STDERR, "usage: php step.php <case> <label> <step>\n");
    exit(1);
}
$run = $case . '__' . $label;
$out = xlpa_regression_dir('runs', $label, $case);
$stateFile = $out . '/state.json';
$state = xlpa_regression_json($stateFile) ?? ['case' => $case, 'label' => $label, 'seq' => 0, 'token' => null];
xlpa_regression_load_session($run);
$gui = xlpa_regression_gui();
$level = 'Berufsschule (Ausbildung)';
$draftKey = (new ReflectionClass('ilLearningPageAssistantChatGUI'))->getConstant('OPTIMIZE_DRAFT');

// After the step (the plugin ends with exit): keep the session, the answer and the page or draft.
$state['seq']++;
$prefix = $out . '/' . sprintf('%02d', $state['seq']) . '_' . $step;
ob_start();
register_shutdown_function(static function () use ($run, $prefix, $stateFile, &$state, $draftKey, $step): void {
    $raw = (string) ob_get_clean();
    $answer = json_decode($raw, true);
    if (!is_array($answer)) {
        $answer = ['_raw' => mb_substr($raw, 0, 4000)];
    }
    unset($answer['html']);
    if (is_string($answer['token'] ?? null)) {
        $state['token'] = $answer['token'];
    }
    if ($step === 'save' && ($answer['saved'] ?? false)) {
        $state['token'] = null;
    }
    $draft = ilSession::get($draftKey);
    $xml = is_array($draft) && $state['token'] !== null ? (string) $draft['xml'] : '';
    if ($xml === '' && !empty($state['pageId'])) {
        $xml = (string) (new ilLMPage((int) $state['pageId']))->getXMLContent();
    }
    xlpa_regression_json($prefix . '.json', $answer);
    file_put_contents($prefix . '.xml', $xml);
    xlpa_regression_json($stateFile, $state);
    xlpa_regression_save_session($run);
    $status = isset($answer['error']) ? 'ERROR ' . $answer['error'] : (isset($answer['_raw']) ? 'NO JSON' : 'ok');
    echo basename($prefix), ': ', $status, (isset($answer['changed']) ? ' changed=' . json_encode($answer['changed']) : ''), "\n";
});

$base = static function () use (&$state): array {
    $snapshot = ilLearningPageAssistantSavedPage::read((int) $state['ref'], (int) $state['pageId']);
    return ['target' => (int) $state['ref'], 'pageId' => (int) $state['pageId'], 'version' => $snapshot['version'],
        'contextRef' => (int) $state['ref']];
};
$optimize = static function (array $body) use ($gui, $base, &$state, $level): never {
    $body = $base() + ['action' => 'optimize_page', 'request' => '', 'targetLevel' => $level]
        + ($state['token'] !== null ? ['token' => $state['token']] : []) + $body;
    ilLearningPageAssistantTrace::start('optimize_page', $body['target'], $body['pageId'], 'regression-' . uniqid(), $body);
    xlpa_regression_call($gui, 'optimizePage', $body);
};
// The parts of a perspective that the plan of "Automatisch optimieren" chose (keys own_*, colleague_*, learner_*).
$planned = static function (string $perspective) use ($out): array {
    $chosen = [];
    foreach (glob($out . '/*_auto_plan.json') ?: [] as $file) {
        foreach ((xlpa_regression_json($file)['chosen'] ?? []) as $entry) {
            if (str_starts_with((string) ($entry['key'] ?? ''), $perspective . '_')) {
                $chosen[] = $entry['key'];
            }
        }
    }
    return $chosen;
};

switch ($step) {
    case 'import':
        $fixture = xlpa_regression_json(xlpa_regression_dir('fixtures') . '/' . $case . '.json');
        if (!is_array($fixture)) {
            fwrite(STDERR, "fixture $case missing\n");
            exit(1);
        }
        $state['ref'] = xlpa_regression_module();
        $state['pageId'] = xlpa_regression_new_page($state['ref'], $case . ' ' . $label);
        $token = bin2hex(random_bytes(32));
        $pending = ['token' => $token, 'target' => $state['ref'], 'anchorId' => 0, 'draft' => $fixture['draft'], 'format' => 'pdf'];
        $pending['draft']['pdfCleanupStarted'] = true;
        ilSession::set('xlpa_word_draft', $pending);
        $state['importToken'] = $token;
        ilLearningPageAssistantTrace::start('rebuild_word', $state['ref'], 0, 'regression-' . uniqid(), ['action' => 'rebuild_word', 'regression' => $run]);
        xlpa_regression_call($gui, 'respondWithPagePlan', $pending, $token);
    case 'place':
        $body = ['action' => 'import_into_page', 'token' => $state['importToken'], 'pageId' => (int) $state['pageId'], 'contextRef' => $state['ref']];
        ilLearningPageAssistantTrace::start('import_into_page', $state['ref'], (int) $state['pageId'], 'regression-' . uniqid(), $body);
        xlpa_regression_call($gui, 'importIntoPage', $body);
    case 'template':
        $optimize(['perspective' => 'colleague', 'document' => (int) ilLearningPageAssistantPlugin::settings()->get('worksheet_pattern_school_entry', '0'),
            'documentScope' => 'school']);
    case 'fill':
        $optimize(['perspective' => 'colleague', 'document' => (int) ilLearningPageAssistantPlugin::settings()->get('worksheet_fill_school_entry', '0'),
            'documentScope' => 'school']);
    case 'auto_plan':
        $body = $base() + ['action' => 'optimize_plan', 'targetLevel' => $level] + ($state['token'] !== null ? ['token' => $state['token']] : []);
        ilLearningPageAssistantTrace::start('optimize_plan', $body['target'], $body['pageId'], 'regression-' . uniqid(), $body);
        xlpa_regression_call($gui, 'optimizePlan', $body);
    case 'auto_own':
    case 'auto_colleague':
    case 'auto_learner':
        $perspective = substr($step, 5);
        $aspects = $planned($perspective);
        if (!$aspects) {
            echo json_encode(['skipped' => 'the plan chose nothing for ' . $perspective]);
            exit;
        }
        $optimize(['perspective' => $perspective, 'aspects' => $aspects]);
    case 'indiv_learner':
        $optimize(['perspective' => 'learner', 'aspects' => ['learner_next', 'learner_materials'],
            'documents' => [['document' => 7, 'documentScope' => 'school'], ['document' => 2, 'documentScope' => 'school']]]);
    case 'indiv_own':
        $optimize(['perspective' => 'own', 'aspects' => ['own_goal', 'own_level', 'own_path']]);
    case 'polish':
        // "Feinschliff" without a perspective: the general polish pass of the page.
        $optimize(['polish' => true]);
    case 'save':
        if ($state['token'] === null) {
            echo json_encode(['skipped' => 'no open draft']);
            exit;
        }
        $body = $base() + ['action' => 'save_optimized', 'token' => $state['token']];
        ilLearningPageAssistantTrace::start('save_optimized', $body['target'], $body['pageId'], 'regression-' . uniqid(), $body);
        xlpa_regression_call($gui, 'saveOptimized', $body);
    default:
        fwrite(STDERR, "unknown step $step\n");
        exit(1);
}
