<#1>
<?php
// Personal preferences that the Learning Page Assistant has learned for each user.
if (!$ilDB->tableExists('xlpa_prefs')) {
    $ilDB->createTable('xlpa_prefs', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'pref_text' => ['type' => 'text', 'length' => 500, 'notnull' => true],
        'source' => ['type' => 'text', 'length' => 20, 'notnull' => true, 'default' => 'learned'],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xlpa_prefs', ['id']);
    $ilDB->createSequence('xlpa_prefs');
    $ilDB->addIndex('xlpa_prefs', ['usr_id'], 'i1');
}
?>
<#2>
<?php
// Settings of earlier versions were stored under the provisional plugin ID "schab".
$result = $ilDB->query("SELECT keyword, value FROM settings WHERE module = " . $ilDB->quote('schab', 'text'));
while ($row = $ilDB->fetchAssoc($result)) {
    $exists = $ilDB->fetchAssoc($ilDB->query('SELECT keyword FROM settings WHERE module = ' . $ilDB->quote('xlpa', 'text')
        . ' AND keyword = ' . $ilDB->quote($row['keyword'], 'text')));
    if (!$exists) {
        $ilDB->insert('settings', [
            'module' => ['text', 'xlpa'],
            'keyword' => ['text', $row['keyword']],
            'value' => ['clob', $row['value']],
        ]);
    }
}
?>
<#3>
<?php
// Documents such as guidelines or lists of operators that pages can be checked against.
if (!$ilDB->tableExists('xlpa_docs')) {
    $ilDB->createTable('xlpa_docs', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'title' => ['type' => 'text', 'length' => 200, 'notnull' => true],
        'source_name' => ['type' => 'text', 'length' => 255, 'notnull' => false],
        'source_text' => ['type' => 'clob', 'notnull' => false],
        'checklist' => ['type' => 'clob', 'notnull' => false],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'updated' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xlpa_docs', ['id']);
    $ilDB->createSequence('xlpa_docs');
    $ilDB->addIndex('xlpa_docs', ['usr_id'], 'i1');
}
?>
<#4>
<?php
// How a document is applied (prompt) and, for a teacher's copy, the document of the administration it came from.
if ($ilDB->tableExists('xlpa_docs')) {
    if (!$ilDB->tableColumnExists('xlpa_docs', 'prompt')) {
        $ilDB->addTableColumn('xlpa_docs', 'prompt', ['type' => 'clob', 'notnull' => false]);
    }
    if (!$ilDB->tableColumnExists('xlpa_docs', 'origin_id')) {
        $ilDB->addTableColumn('xlpa_docs', 'origin_id', ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0]);
    }
}
?>
<#5>
<?php
// Named prompts: under which buttons an entry can be chosen.
if ($ilDB->tableExists('xlpa_docs') && !$ilDB->tableColumnExists('xlpa_docs', 'buttons')) {
    $ilDB->addTableColumn('xlpa_docs', 'buttons', ['type' => 'text', 'length' => 100, 'notnull' => false]);
}
?>
<#6>
<?php
// Feedback and wishes of teachers for the plugin, read by the administration.
if (!$ilDB->tableExists('xlpa_feedback')) {
    $ilDB->createTable('xlpa_feedback', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'ref_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'page_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'feedback' => ['type' => 'clob', 'notnull' => false],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
    ]);
    $ilDB->addPrimaryKey('xlpa_feedback', ['id']);
    $ilDB->createSequence('xlpa_feedback');
}
?>
<#7>
<?php
// The log of the plugin, shown in the administration (see ilLearningPageAssistantLog).
if (!$ilDB->tableExists('xlpa_log')) {
    $ilDB->createTable('xlpa_log', [
        'id' => ['type' => 'integer', 'length' => 4, 'notnull' => true],
        'created' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'level' => ['type' => 'text', 'length' => 10, 'notnull' => true, 'default' => 'info'],
        'usr_id' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
        'message' => ['type' => 'text', 'length' => 4000, 'notnull' => false],
    ]);
    $ilDB->addPrimaryKey('xlpa_log', ['id']);
    $ilDB->addIndex('xlpa_log', ['level'], 'i1');
    $ilDB->createSequence('xlpa_log');
}
?>
<#8>
<?php
// The run history of the plugin, shown in the administration (see ilLearningPageAssistantTrace).
ilLearningPageAssistantTrace::createTables($ilDB);
?>
<#9>
<?php
// Two kinds of pattern pages (worksheet and general) and the target level of each page.
ilLearningPageAssistantPattern::addKindColumn($ilDB);
ilLearningPageAssistantPageLevel::createTable($ilDB);
?>
<#10>
<?php
// Any number of pattern pages, each with a title and a description of the pages it is meant for.
ilLearningPageAssistantPattern::addMetaColumns($ilDB);
?>
<#11>
<?php
// The starting version of each page (found in the ILIAS page history) and the steps of the assistant since,
// so that a change of level is computed from that version and the steps run again.
ilLearningPageAssistantPageLevel::addBaseColumns($ilDB);
?>
<#12>
<?php
// The version of each page right after its import (found in the ILIAS page history), to go back to it.
ilLearningPageAssistantPageLevel::addImportColumns($ilDB);
?>
<#13>
<?php
// The page plan each page was imported with, so that optimisations apply the matching pattern page.
ilLearningPageAssistantPageLevel::addPlanColumn($ilDB);
?>
<#14>
<?php
// The pattern page a teacher chose for a single page in the chat, in place of the one of its page plan.
ilLearningPageAssistantPageLevel::addPatternColumn($ilDB);
?>
<#15>
<?php
// Only two pattern pages remain (worksheet and standard); the kinds of sheets are page plans. Each page also keeps
// the reason why it has its page plan and who chose it, to show them in the chat.
ilLearningPageAssistantPattern::removeExtra($ilDB);
ilLearningPageAssistantPageLevel::addPlanReasonColumns($ilDB);
?>
<#16>
<?php
// The prompt sets: one per language in the table xlpa_prompt, the only source of prompts from now on. The prompts,
// page plans, checks and target levels the installation used until now become the set of the source language; the
// prompt files of the plugin give the sets of the other languages (see ilLearningPageAssistantPromptSeed).
// The code of these steps runs in the directory of the ILIAS database component, so no paths of the plugin are used here.
// The plugin class is known to the autoloader and loads the two new classes by their real path.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::migrate($ilDB);
?>
<#17>
<?php
// The prompt sets are filled again once, with the system language as the source language.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::refill($ilDB);
?>
<#18>
<?php
// The source language of the prompt sets is always the system language; a stored choice is no longer used.
$ilDB->manipulate("DELETE FROM settings WHERE module = 'xlpa' AND keyword = 'prompt_source_language'");
?>
<#19>
<?php
// Texts that are no texts of the user interface leave the language files: labels and requests for the AI, texts
// written onto learning pages, word lists and the school prompts of the plugin. They become texts of the prompt sets,
// taken from the section "texts" of the prompt files.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::addTexts($ilDB);
?>
<#20>
<?php
// The prompt chains: which texts go to the AI in which order, for each function, arranged in the administration
// (table xlpa_chain). Filled from the section "chains" of the prompt file; the functions of earlier versions keep the
// prompts the administration had chosen for them.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::fillChains($ilDB);
?>
<#21>
<?php
// The language of the learning page: recorded per page; the prompts that find it and that tell the AI to write in it,
// and the prompt at the start of every chain that writes page content.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPageLevel::addLanguageColumn($ilDB);
ilLearningPageAssistantPromptSeed::addPrompts($ilDB, ['content_language_prompt', 'content_language_detection_prompt']);
ilLearningPageAssistantPromptSeed::addContentLanguage($ilDB);
?>
<#22>
<?php
// Recognition by the AI instead of word lists, and tasks without numbers (T5): the word lists ("vocab_…") and texts
// no longer used go; the prompts and chains that classify chat messages and recognise building blocks come; the
// sentences of the shipped prompts that asked for task numbers are reworded.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::removeTexts($ilDB, ['optimization_learning_objective_missing', 'quote_group_intro_terms', 'page_plan_solution_words', 'figure_caption_prefix', 'worksheet_task_heading', 'worksheet_materials_heading']);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::TASKS_WITHOUT_NUMBERS);
ilLearningPageAssistantPromptSeed::addTexts($ilDB);
ilLearningPageAssistantPromptSeed::addPrompts($ilDB, ['chat_intent_prompt', 'block_recognition_prompt']);
ilLearningPageAssistantPromptSeed::addChains($ilDB, ['chat_intent', 'block_recognition']);
?>
<#23>
<?php
// The head of a worksheet keeps the learning field and the learning situation (rule 3 of page_form_rules_prompt):
// page_guidelines_prompt no longer drops them.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::HEAD_KEEPS_LEARNING_FIELD);
?>
<#24>
<?php
// Page plans hold only the specifics of their kind of sheet, which the chain "pdf_page_plan" adds after the general
// rules (pdf_page_plan_prompt); their copies of the general rules go. The head keeps the learning field (see 23).
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::pagePlanSpecifics($ilDB);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::HEAD_KEEPS_LEARNING_FIELD);
?>
<#25>
<?php
// The rules for questions in accordions stand once, in accordion_question_rules_prompt, used by the chains of
// self-tests and flashcards; the copies in four prompts go. Personal base prompts become additions to the school's
// prompt, which always applies (see ilLearningPageAssistantPromptSeed::personalAdditions()).
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::addPrompts($ilDB, ['accordion_question_rules_prompt']);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::ACCORDION_QUESTION_RULES);
$accordionRules = ['type' => ilLearningPageAssistantChains::TYPE_TEXT, 'ref' => 'accordion_question_rules_prompt', 'if' => ''];
ilLearningPageAssistantPromptSeed::insertIntoChain($ilDB, 'optimize_block_selftest', 'block_selftest_format_prompt', $accordionRules);
ilLearningPageAssistantPromptSeed::insertIntoChain($ilDB, 'optimize_block_flashcards', 'block_flashcards_format_prompt', $accordionRules);
ilLearningPageAssistantPromptSeed::personalAdditions($ilDB);
?>
<#26>
<?php
// Applying a sample page keeps every heading and subtitle of the page.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::SAMPLE_PAGE_KEEPS_HEADINGS);
?>
<#27>
<?php
// After "Musterseite anwenden" the AI checks its page against the parts the pattern always requires (chain
// "template_check"); Feinschliff keeps their placeholders; "Fehlende Inhalte ergänzen" stands under the school's
// requirements (button colleague).
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::addPrompts($ilDB, ['template_check_prompt']);
ilLearningPageAssistantPromptSeed::addChains($ilDB, ['template_check']);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::POLISH_KEEPS_FRAME);
ilLearningPageAssistantDocuments::fillEntryToColleague($ilDB);
?>
<#28>
<?php
// The check after "Musterseite anwenden" also makes sure that no task carries a number (rule T5).
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::TEMPLATE_CHECK_NUMBERS);
?>
<#29>
<?php
// The parts every worksheet has after "Musterseite anwenden" stand once (worksheet_template_scope_prompt), with the
// criteria for a written situation; the school prompt and the design rules refer to them.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::MANDATORY_PARTS_ONCE);
?>
<#30>
<?php
// The head box of a worksheet always has a line for the result of the action ("Ergebnis: …" until it is filled in).
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::HEAD_BOX_RESULT);
?>
<#31>
<?php
// The reasons of the optimisation plan name places of the page by heading or first words, not by id ("p:14").
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::PLAN_PLACES_READABLE);
?>
<#32>
<?php
// The answer format says that every Interaction block becomes a box: a task and its parts stand in one block.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::TASK_PARTS_ONE_BOX);
?>
<#33>
<?php
// A new basic worksheet pattern after SchuCu-BBS (texts pattern_worksheet_*; the texts of the old one go), and
// numbered steps within one task keep their numbers.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::removeTexts($ilDB, ['pattern_example_bins_heading', 'pattern_example_bins_intro', 'pattern_example_canteen_heading',
    'pattern_example_citation', 'pattern_example_closing', 'pattern_example_example', 'pattern_example_intro', 'pattern_example_key_point',
    'pattern_example_organic', 'pattern_example_overview', 'pattern_example_packaging', 'pattern_example_paper', 'pattern_example_residual',
    'pattern_example_solution_explain', 'pattern_example_solution_sort', 'pattern_example_table_heading', 'pattern_example_task_explain',
    'pattern_example_task_sort', 'pattern_example_title', 'pattern_example_transition', 'pattern_example_warning', 'pattern_table_amount',
    'pattern_table_cardboard', 'pattern_table_coffee', 'pattern_table_waste', 'pattern_table_yoghurt']);
ilLearningPageAssistantPromptSeed::addTexts($ilDB);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::STEPS_KEEP_NUMBERS);
?>
<#34>
<?php
// The pattern page dictates the structure; the prompts no longer describe boxes and sections of their own.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::PATTERN_DICTATES);
?>
<#35>
<?php
// The import keeps learning field and situation, the situation is written only where the pattern page has one, the
// design follows the pattern page (its order only "Musterseite anwenden"), the box details of page plans give way.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::PATTERN_FIRST);
?>
<#36>
<?php
// "Informationstext mit Fragen" and "Gedicht oder literarischer Text" are info pages: their page plans get the
// pattern page "Design Infoseite", unless the administration already chose one.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::planPatterns($ilDB, ['p73079ea66d' => 'general', 'p3542faf9cb' => 'general']);
?>
<#37>
<?php
// The pattern outline puts the paragraphs of an element on indented lines; the AI no longer copies " / " into a box.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::OUTLINE_LINES);
?>
<#38>
<?php
// "Feinschliff" looks at clean boxes, text remnants of the paper and language.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::POLISH_REMNANTS);
?>
<#39>
<?php
// "Meine Prompts": own prompts run on their own under "Individuell optimieren" (chain "optimize_request" with the
// prompt as data "documents"); a wish a learning page cannot do (e.g. colours) is named to the teacher. The additions
// to the prompts of the buttons become own prompts (when the teacher next opens the workspace), so the chains no
// longer take "personal_additions".
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::addPrompts($ilDB, ['own_prompt_scope_prompt', 'request_feasibility_prompt']);
ilLearningPageAssistantPromptSeed::addTexts($ilDB);
ilLearningPageAssistantPromptSeed::insertIntoChain($ilDB, 'optimize_request', 'preferences',
    ['type' => ilLearningPageAssistantChains::TYPE_TEXT, 'ref' => 'own_prompt_scope_prompt', 'if' => 'documents']);
ilLearningPageAssistantPromptSeed::insertIntoChain($ilDB, 'optimize_request', 'own_prompt_scope_prompt',
    ['type' => ilLearningPageAssistantChains::TYPE_DATA, 'ref' => 'documents', 'if' => '']);
ilLearningPageAssistantPromptSeed::insertIntoChain($ilDB, 'optimize_request', 'documents',
    ['type' => ilLearningPageAssistantChains::TYPE_TEXT, 'ref' => 'request_feasibility_prompt', 'if' => 'request']);
ilLearningPageAssistantPromptSeed::removeFromChains($ilDB, 'personal_additions');
?>
<#40>
<?php
// The task text of an own prompt ("ws_own_prompt_request") is a text of the prompt set; update 39 did not take it yet.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::addTexts($ilDB);
?>
<#41>
<?php
// Update 40 ran with an earlier copy of the plugin class, in which "ws_own_prompt_request" was no text of the prompt
// set yet: add it now.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::addTexts($ilDB);
?>
<#42>
<?php
// A prompt workshop of an earlier version (see update 44).
?>
<#43>
<?php
// A prompt workshop of an earlier version (see update 44).
?>
<#44>
<?php
// The prompt workshop of updates 39, 42 and 43 goes: an own prompt is made in the chat ("Als meinen Prompt speichern"
// under a draft of a wish).
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::removeTexts($ilDB, ['prompt_workshop_prompt']);
if ($ilDB->tableExists(ilLearningPageAssistantChains::TABLE)) {
    $ilDB->manipulate('DELETE FROM ' . ilLearningPageAssistantChains::TABLE . ' WHERE chain = ' . $ilDB->quote('prompt_workshop', 'text'));
}
?>
<#45>
<?php
// A prompt of the school "Sprache gendern" under "Schulische Vorgaben" (texts gender_language_school_*); the school
// prompts are created from these texts when they are next listed.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::addTexts($ilDB);
?>
<#46>
<?php
// A prompt of the school "Motivierende Elemente einfügen" under "Schülersicht" (texts learner_motivation_*), next
// to "Überleitungen und persönliche Ansprache"; the school prompts are created from these texts when next listed.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::addTexts($ilDB);
?>
<#47>
<?php
// Motivating boxes follow the target level: the prompt of the levels says how for each group of levels, the prompt
// "Motivierende Elemente einfügen" only points to the target level.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::MOTIVATION_BY_LEVEL);
?>
<#48>
<?php
// The import may leave out pictures that drop out by the rules (a logo) when it names them in "entfallen".
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::IMPORT_DROPS_LOGOS);
?>
<#49>
<?php
// A page plan without valid piece numbers is asked for once more, with what was wrong (prompt pdf_page_plan_retry_prompt
// and the texts ai_label_plan_*); if that fails as well, the sheet is imported without page plan.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::addPrompts($ilDB, ['pdf_page_plan_retry_prompt']);
ilLearningPageAssistantPromptSeed::addTexts($ilDB);
?>
<#50>
<?php
// Rule C: the page plan marks drawings that the PDF draws with lines and shapes as regions "figure" with page and
// frame; the plugin cuts them out of the rendered page. A drawing that only decorates is left out.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::FIGURE_REGIONS);
?>
<#51>
<?php
// Rule A: the most prominent line of the head is the title; "Thema: …" and the like are head information, not H1.
class_exists(ilLearningPageAssistantPlugin::class);
ilLearningPageAssistantPromptSeed::reword($ilDB, ilLearningPageAssistantPromptSeed::TITLE_RULE);
?>
<#52>
<?php
// The content styles of the plugin: per learning module the chosen style and whether it was set on the first
// application of the worksheet pattern page (see ilLearningPageAssistantContentStyle).
require_once __DIR__ . '/../classes/class.ilLearningPageAssistantContentStyle.php';
ilLearningPageAssistantContentStyle::createTable($ilDB);
?>
