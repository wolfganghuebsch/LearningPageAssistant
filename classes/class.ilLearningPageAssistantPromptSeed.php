<?php

declare(strict_types=1);

/**
 * Fills the prompt sets of the database (ilLearningPageAssistantPromptStore) from the prompt files of the repository
 * ("prompts/prompts_<language>.json", the export of the sets).
 *
 * - When the table is created (database update 16), an installation that already has settings of the plugin keeps
 *   what its administration had: every prompt, page plan, check and target level it used until now becomes the set of
 *   the source language (the system language). Where nothing was stored, the text of the prompt file is taken. An
 *   empty installation gets the sets of the prompt files.
 * - Every other language that has a prompt file gets that file as its set, marked as automatically translated and as
 *   the translation of the source text the file was made from; if the source text differs, the text shows as outdated.
 * - Texts that later move into the prompt sets (labels for the AI, texts written onto pages, word lists, the school
 *   prompts of the plugin: section "texts" of the prompt files) are added by addTexts() where a set lacks them.
 *
 * The language files of the plugin are never read here: they hold only texts of the user interface.
 * The old settings stay in the database untouched; the plugin no longer reads them.
 */
final class ilLearningPageAssistantPromptSeed
{
    /** Prompts that were only used if the administration had written them (see ilLearningPageAssistantPlugin::CONSOLIDATED_PROMPTS). */
    private const CUSTOM_ONLY = [
        'import_design_prompt', 'school_guidelines_scope_prompt', 'teaching_review_prompt',
        'pdf_fidelity_review_prompt', 'visible_page_audit_prompt', 'source_comparison_audit_prompt',
    ];

    /** Parts a long prompt was stored in under the old settings ("<field>", "<field>__2" … "<field>__8"). */
    private const OLD_PARTS = 8;

    public static function migrate(ilDBInterface $db, ?string $pluginDirectory = null): void
    {
        $pluginDirectory ??= dirname(__DIR__);
        ilLearningPageAssistantPromptStore::createTable($db);
        if ($db->fetchAssoc($db->query('SELECT keyword FROM ' . ilLearningPageAssistantPromptStore::TABLE))) {
            return;
        }
        self::fill($db, $pluginDirectory);
    }

    /** Fills the sets again from scratch (database update 17), with the system language as the source language. */
    public static function refill(ilDBInterface $db, ?string $pluginDirectory = null): void
    {
        $pluginDirectory ??= dirname(__DIR__);
        ilLearningPageAssistantPromptStore::createTable($db);
        $db->manipulate('DELETE FROM ' . ilLearningPageAssistantPromptStore::TABLE);
        self::fill($db, $pluginDirectory);
    }

    /**
     * Adds the texts of the section "texts" of the prompt files to every set that lacks them (database update 19):
     * the source language from its file, the other languages from theirs as automatic translations.
     */
    public static function addTexts(ilDBInterface $db, ?string $pluginDirectory = null): void
    {
        $pluginDirectory ??= dirname(__DIR__);
        $source = self::sourceLanguage($db);
        $sourceTexts = self::texts(self::bundle($pluginDirectory, $source));
        foreach (array_unique([$source, ...self::fileLanguages($pluginDirectory)]) as $language) {
            $existing = [];
            $result = $db->query('SELECT keyword FROM ' . ilLearningPageAssistantPromptStore::TABLE . ' WHERE lang = ' . $db->quote($language, 'text'));
            while ($row = $db->fetchAssoc($result)) {
                $existing[(string) $row['keyword']] = true;
            }
            foreach (self::texts(self::bundle($pluginDirectory, $language)) as $keyword => $value) {
                if (isset($existing[$keyword]) || ($language !== $source && !isset($sourceTexts[$keyword]))) {
                    continue;
                }
                $language === $source
                    ? self::insert($db, $language, $keyword, $value, ilLearningPageAssistantPromptStore::STATUS_MANUAL, '')
                    : self::insert($db, $language, $keyword, $value, ilLearningPageAssistantPromptStore::STATUS_AUTO,
                        hash('sha256', $sourceTexts[$keyword]));
            }
        }
    }

    /**
     * T5: tasks have no numbers (the rule stands once, in "page_guidelines_prompt"). The sentences of the prompts and
     * texts that asked for numbers, in the wording the plugin shipped; a text the administration reworded keeps it.
     */
    public const TASKS_WITHOUT_NUMBERS = [
        'page_guidelines_prompt' => [
            'de' => [
                ['Erhalte Aufgaben, Teilaufgaben, Nummern, fachliches Material, Quellen und Lesereihenfolge.',
                    'Erhalte Aufgaben, Teilaufgaben, fachliches Material, Quellen und Lesereihenfolge. Aufgaben tragen keine Nummer: Eine Nummer vor einer Aufgabe oder in ihrer Überschrift (etwa „1 Before you watch“, „Aufgabe 3“) entfällt, und Verweise auf eine Aufgabe nennen ihre Überschrift. Die Buchstaben von Teilaufgaben (a), b)) und die Nummern von Materialien (M1, M2) bleiben.'],
            ],
            'en' => [
                ['Preserve tasks, subtasks, numbers, subject-specific material, sources, and reading order.',
                    'Preserve tasks, subtasks, subject-specific material, sources, and reading order. Tasks carry no number: a number before a task or in its heading (such as "1 Before you watch", "Task 3") goes, and references to a task name its heading. The letters of subtasks (a), b)) and the numbers of materials (M1, M2) stay.'],
            ],
        ],
        'page_form_rules_prompt' => [
            'de' => [
                ['4. Aufgaben: Jede Aufgabe behält ihre Überschrift mit Nummer und hat ihren eigenen Kasten Interaction; die nummerierten Aufgaben einer Liste stehen alle gleich.',
                    '4. Aufgaben: Jede Aufgabe hat eine Überschrift und ihren eigenen Kasten Interaction; die Aufgaben einer Liste stehen alle gleich.'],
            ],
            'en' => [
                ['Tasks: every task keeps its heading with its number and has its own box Interaction; the numbered tasks of a list all stand alike.',
                    'Tasks: every task has a heading and its own box Interaction; the tasks of a list all stand alike.'],
            ],
        ],
        'worksheet_template_scope_prompt' => [
            'de' => [
                ['Jede Aufgabe des Blatts behält ihre Überschrift mit ihrer Nummer (etwa „1 Before you watch“, „2 While you watch“)',
                    'Jede Aufgabe des Blatts behält ihre Überschrift (etwa „Before you watch“, „While you watch“)'],
                ['jede in ihrem eigenen Kasten Interaction, mit ihrer Nummer genau einmal.',
                    'jede genau einmal in ihrem eigenen Kasten Interaction.'],
            ],
            'en' => [
                ['every task of the sheet keeps its heading with its number (such as "1 Before you watch", "2 While you watch")',
                    'every task of the sheet keeps its heading (such as "Before you watch", "While you watch")'],
                ['each in its own box Interaction, with its number exactly once.',
                    'each exactly once in its own box Interaction.'],
            ],
        ],
        'worksheet_fill_scope_prompt' => [
            'de' => [
                ['Erhalte vorhandene Inhalte, Aufgaben, Nummern, Materialien und Lösungen',
                    'Erhalte vorhandene Inhalte, Aufgaben, Materialien und Lösungen'],
            ],
            'en' => [
                ['Keep existing content, tasks, numbers, materials and solutions',
                    'Keep existing content, tasks, materials and solutions'],
            ],
        ],
        'polish_original_prompt' => [
            'de' => [
                ['(etwa „1 Before you watch“, „2 While you watch“, „Aufgabe 3“), beginnt auch jetzt mit dieser Überschrift, mit derselben Nummer, und hat',
                    '(etwa „Before you watch“, „While you watch“), beginnt auch jetzt mit dieser Überschrift und hat'],
            ],
            'en' => [
                ['(such as "1 Before you watch", "2 While you watch", "Task 3") still begins with this heading, with the same number, and has',
                    '(such as "Before you watch", "While you watch") still begins with this heading and has'],
            ],
        ],
        'polish_consistency_prompt' => [
            'de' => [
                ['Nummerierung: Die Aufgaben sind lückenlos nummeriert (nicht 1, a), 3); Teilaufgaben a), b) gehören zu einer nummerierten Aufgabe.',
                    'Teilaufgaben: Die Teilaufgaben a), b) einer Aufgabe stehen bei ihr und sind lückenlos durchbuchstabiert.'],
                ['passt zu den tatsächlichen Nummern und Buchstaben.',
                    'passt zu den tatsächlichen Überschriften, Materialnummern und Buchstaben.'],
            ],
            'en' => [
                ['Numbering: the tasks are numbered without gaps (not 1, a), 3); parts a), b) belong to a numbered task.',
                    'Parts of tasks: the parts a), b) of a task stand with it and are lettered without gaps.'],
                ['fits the actual numbers and letters.',
                    'fits the actual headings, material numbers and letters.'],
            ],
        ],
        'multi_upload_prompt' => [
            'de' => [
                ['in einer sinnvollen Reihenfolge, durchgehend nummeriert, jede Aufgabe',
                    'in einer sinnvollen Reihenfolge, jede Aufgabe'],
            ],
            'en' => [
                ['in a sensible order, numbered throughout, every task',
                    'in a sensible order, every task'],
            ],
        ],
        'block_tasks_format_prompt' => [
            'de' => [
                ['question enthält die Arbeitsanweisung, davor die Aufgabennummer, falls die Aufgabe eine hat;',
                    'question enthält die Arbeitsanweisung;'],
                ['Fragetext wörtlich mit Nummer,',
                    'Fragetext wörtlich,'],
            ],
            'en' => [
                ['question contains the assignment, preceded by the task number if the task has one;',
                    'question contains the assignment;'],
                ['question text verbatim with number,',
                    'question text verbatim,'],
            ],
        ],
        'import_prompt' => [
            'de' => [
                ['Erhalte Aufgaben und Teilaufgaben samt Reihenfolge und Nummern,',
                    'Erhalte Aufgaben und Teilaufgaben samt Reihenfolge,'],
            ],
            'en' => [
                ['Keep tasks and subtasks in sequence with their numbering,',
                    'Keep tasks and subtasks in sequence,'],
            ],
        ],
        'page_optimization_prompt' => [
            'de' => [
                ['Aufgaben, Nummern, Zahlen,',
                    'Aufgaben, Zahlen,'],
            ],
            'en' => [
                ['tasks, numbers, figures,',
                    'tasks, figures,'],
            ],
        ],
        'base_perspective_scope_prompt' => [
            'de' => [
                ['Erhalte Aufgaben, Teilaufgaben, Nummern, fachliche Inhalte',
                    'Erhalte Aufgaben, Teilaufgaben, fachliche Inhalte'],
            ],
            'en' => [
                ['Retain tasks, subtasks, numbering, subject content',
                    'Retain tasks, subtasks, subject content'],
            ],
        ],
        'level_adapt_prompt' => [
            'de' => [
                ['Nummern und Buchstaben am Anfang eines Absatzes (1., 2., a), A –, Aufgabe 3) bleiben',
                    'Buchstaben und Nummern am Anfang eines Absatzes (a), b), 1., 2., A –) bleiben'],
            ],
            'en' => [
                ['Numbers and letters at the beginning of a paragraph (1., 2., a), A –, Aufgabe 3) must remain',
                    'Letters and numbers at the beginning of a paragraph (a), b), 1., 2., A –) must remain'],
            ],
        ],
        'inline_page_optimization_prompt' => [
            'de' => [
                [' Verbinde eine alleinstehende Aufgabennummer mit dem zugehörigen eindeutig erkennbaren Arbeitsauftrag. Dazu verschiebe die Nummer in den Aufgabentext und entferne den alten Nummernblock im selben Vorschlag.',
                    ''],
            ],
            'en' => [
                [' Connect a stand-alone task number with the clearly identifiable assignment it belongs to. To do this, move the number into the task text and remove the old number block in the same proposal.',
                    ''],
            ],
        ],
        'page_logic_review_prompt' => [
            'de' => [
                ['7) Nummern von Aufgaben oder Materialien widersprechen sich.',
                    '7) Nummern von Materialien oder Buchstaben von Teilaufgaben widersprechen sich.'],
                ['Schlage nie vor, Aufgaben umzunummerieren; fehlt eine Nummer, meldest du nur, dass Aufgabe X fehlt und im Original nachgesehen werden sollte.',
                    'Schlage nie vor, Aufgaben zu nummerieren; scheint eine Aufgabe zu fehlen, meldest du nur das und dass im Original nachgesehen werden sollte.'],
            ],
            'en' => [
                ['7) Numbers of tasks or materials contradict each other.',
                    '7) Numbers of materials or letters of subtasks contradict each other.'],
                ['Never suggest renumbering tasks; if a number is missing, only report that task X is missing and that the original should be checked.',
                    'Never suggest numbering tasks; if a task seems to be missing, only report that and that the original should be checked.'],
            ],
        ],
        'question_logic_prompt' => [
            'de' => [
                ['aber nie mit deren Nummer und nie vor der Aufgabe.',
                    'aber nie vor der Aufgabe.'],
            ],
            'en' => [
                ['but never with their number and never before the task.',
                    'but never before the task.'],
            ],
        ],
        'perspective_block_checklist_prompt' => [
            'de' => [
                ['Setze vorhandene Material- oder Aufgabennummern nur dort hinzu',
                    'Setze vorhandene Materialnummern nur dort hinzu'],
            ],
            'en' => [
                ['Add existing material or task numbers only where',
                    'Add existing material numbers only where'],
            ],
        ],
        'worksheet_fill_school_prompt' => [
            'de' => [
                ['Setze zusammengehörige nummerierte Teilaufgaben',
                    'Setze zusammengehörige Teilaufgaben'],
            ],
            'en' => [
                ['Put related numbered subtasks in one task box.',
                    'Put related subtasks in one task box.'],
            ],
        ],
        'school_transitions_seed' => [
            'de' => [
                ['und nicht gesammelt am Seitenende; ihre Nummer bleibt.',
                    'und nicht gesammelt am Seitenende.'],
            ],
            'en' => [
                ['Arrange tasks with their related material and retain task numbers.',
                    'Arrange tasks with their related material.'],
            ],
        ],
    ];
    /**
     * The head of a worksheet keeps the learning field and the learning situation (rule 3 of page_form_rules_prompt,
     * pdf_page_plan_prompt); import_prompt, page_guidelines_prompt and the page plan "Lernsituation mit
     * Handlungssituation" dropped them. The sentences in the wording the plugin shipped.
     */
    public const HEAD_KEEPS_LEARNING_FIELD = [
        'import_prompt' => [
            'de' => [['Lasse organisatorische Angaben wie Fach, Klasse, Lernfeld, Datum oder Name sowie Logos weg.',
                'Lasse organisatorische Angaben wie Fach, Klasse, Datum oder Name sowie Logos weg; Lernfeld und Lernsituation bleiben.']],
            'en' => [['Leave out organisational details such as subject, class, learning field, date or name, and logos.',
                'Leave out organisational details such as subject, class, date or name, and logos; the learning field and learning situation stay.']],
        ],
        'page_plan_prompt_p47b16cd511' => [
            'de' => [['- Aus dem Kopf des Blatts werden nur der Titel der Lernsituation (heading level 1) und ihr Thema (heading level 2) übernommen, beide mit role head. Organisatorische Angaben im Kopf wie Lerngruppe, Klasse, Lernfeld, Nummer, Lehrkraft, Zeitrichtwert, Datum, Name oder Zusammenarbeit mit sind skip. Das gilt auch für eine Zeile mit Nummer und Namen des Lernfelds (etwa „LF 9: Geschäftsprozesse …“).',
                '- Aus dem Kopf des Blatts werden der Titel der Lernsituation (heading level 1), ihr Thema (heading level 2) und die Angabe von Lernfeld und Lernsituation übernommen, alle mit role head. Organisatorische Angaben im Kopf wie Lerngruppe, Klasse, Nummer, Lehrkraft, Zeitrichtwert, Datum, Name oder Zusammenarbeit mit sind skip.']],
            'en' => [['- From the page header, include only the title of the learning situation (heading level 1) and its topic (heading level 2), both with role head. Organizational information in the header such as learning group, class, learning field, number, teacher, estimated time, date, name or collaboration with is skip. This also applies to a line containing the number and name of the learning field (e.g. “LF 9: Business Processes …”).',
                '- From the page header, include the title of the learning situation (heading level 1), its topic (heading level 2) and the learning field and learning situation, all with role head. Organizational information in the header such as learning group, class, number, teacher, estimated time, date, name or collaboration with is skip.']],
        ],
        'page_guidelines_prompt' => [
            'de' => [['aus dem Kopf eines Arbeitsblatts bleiben nur die Überschriften, organisatorische Angaben wie Fach, Klasse oder Lernfeld entfallen.',
                'aus dem Kopf eines Arbeitsblatts bleiben nur die Überschriften sowie Lernfeld und Lernsituation, organisatorische Angaben wie Fach oder Klasse entfallen.']],
            'en' => [['from a worksheet header, retain only the headings, while organizational information such as subject, class, or learning field is omitted.',
                'from a worksheet header, retain only the headings and the learning field and learning situation, while organizational information such as subject or class is omitted.']],
        ],
    ];

    /**
     * The rules for questions in accordions (self-test, flashcards) stood word for word in four prompts; they stand once,
     * in accordion_question_rules_prompt. The sentences in the wording the plugin shipped.
     */
    public const ACCORDION_QUESTION_RULES = [
        'block_flashcards_format_prompt' => [
            'de' => [[' Der geschlossene Eintrag trägt als Titel die vollständige, eigenständig verständliche Frage. Bei Auswahlfragen stehen auch alle Antwortmöglichkeiten im Titel, ohne Kennzeichnung der richtigen Wahl. Antwort, Lösung und Begründung stehen ausschließlich im aufgeklappten Inhalt. Öffne keinen Eintrag vorab. Verwende keine bloßen Begriffe, Nummern oder Titel wie „Lösung“.', '']],
            'en' => [[' The closed item has the complete, independently understandable question as its title. For multiple-choice questions, all answer options also appear in the title, without indicating the correct choice. The answer, solution, and explanation appear only in the expanded content. Do not open any item in advance. Do not use mere terms, numbers, or titles such as “Solution”.', '']],
        ],
        'block_selftest_format_prompt' => [
            'de' => [[' Der geschlossene Eintrag trägt als Titel die vollständige, eigenständig verständliche Frage. Bei Auswahlfragen stehen auch alle Antwortmöglichkeiten im Titel, ohne Kennzeichnung der richtigen Wahl. Antwort, Lösung und Begründung stehen ausschließlich im aufgeklappten Inhalt. Öffne keinen Eintrag vorab. Verwende keine bloßen Begriffe, Nummern oder Titel wie „Lösung“.', '']],
            'en' => [[' The closed item has the complete, independently understandable question as its title. For multiple-choice questions, all answer options also appear in the title, without indicating the correct choice. The answer, solution, and explanation appear only in the expanded content. Do not open any item in advance. Do not use mere terms, numbers, or titles such as “Solution”.', '']],
        ],
        'perspective_block_flashcards_prompt' => [
            'de' => [[' Der geschlossene Eintrag trägt als Titel die vollständige, eigenständig verständliche Frage. Bei Auswahlfragen stehen auch alle Antwortmöglichkeiten im Titel, ohne Kennzeichnung der richtigen Wahl. Antwort, Lösung und Begründung stehen ausschließlich im aufgeklappten Inhalt. Öffne keinen Eintrag vorab. Verwende keine bloßen Begriffe, Nummern oder Titel wie „Lösung“.', '']],
            'en' => [[' The closed entry uses the complete, independently understandable question as its title. For multiple-choice questions, all answer options also appear in the title, without marking the correct choice. The answer, solution, and reasoning appear only in the expanded content. Do not open any entry in advance. Do not use bare terms, numbers, or titles such as “Solution.”', '']],
        ],
        'perspective_block_selftest_prompt' => [
            'de' => [[' Der geschlossene Eintrag trägt als Titel die vollständige, eigenständig verständliche Frage. Bei Auswahlfragen stehen auch alle Antwortmöglichkeiten im Titel, ohne Kennzeichnung der richtigen Wahl. Antwort, Lösung und Begründung stehen ausschließlich im aufgeklappten Inhalt. Öffne keinen Eintrag vorab. Verwende keine bloßen Begriffe, Nummern oder Titel wie „Lösung“.', '']],
            'en' => [[' The closed entry uses the complete, independently understandable question as its title. For multiple-choice questions, all answer options also appear in the title, without marking the correct choice. The answer, solution, and reasoning appear only in the expanded content. Do not open any entry in advance. Do not use bare terms, numbers, or titles such as “Solution.”', '']],
        ],
    ];

    /** Applying a sample page keeps every heading and subtitle of the page (a subtitle was dropped, regression db2724). */
    public const SAMPLE_PAGE_KEEPS_HEADINGS = [
        'sample_page_application_prompt' => [
            'de' => [[' Übernimm weder den Inhalt der Musterseite noch eine feste Abfolge ihrer Abschnitte.',
                ' Übernimm weder den Inhalt der Musterseite noch eine feste Abfolge ihrer Abschnitte. Alle Überschriften und Untertitel der aktuellen Seite bleiben erhalten.']],
            'en' => [[' Do not adopt either the content of the sample page or a fixed sequence of its sections.',
                ' Do not adopt either the content of the sample page or a fixed sequence of its sections. All headings and subtitles of the current page stay.']],
        ],
    ];

    /**
     * The parts every worksheet has after "Musterseite anwenden" (head box, situation) stand once, in
     * worksheet_template_scope_prompt, which also says how a missing situation is written (criteria of the Lower Saxony
     * guideline SchuCu-BBS); the school prompt and the design rules refer to it instead of contradicting it.
     */
    public const MANDATORY_PARTS_ONCE = [
        'worksheet_template_scope_prompt' => [
            'de' => [
                ['Hat das Blatt keine, schreibe eine kurze, realistische Handlungssituation, die zu den Aufgaben und zum Zielniveau passt.',
                    'Hat das Blatt keine, schreibe eine kurze, realistische Handlungssituation, die zu den Aufgaben und zum Zielniveau passt: Sie versetzt die Lernenden in eine Situation aus ihrem Beruf oder ihrer Lebenswelt, benennt den Rahmen (etwa Ausbildungsbetrieb, Modellunternehmen, Einrichtung oder Fall), wirft die zentrale Aufgaben-, Frage- bzw. Problemstellung auf, die die Aufgaben des Blatts bearbeiten, berücksichtigt nach Möglichkeit eine soziale Interaktion (etwa ein Kunden- oder Beratungsgespräch) und lässt erkennen, welches Handlungsergebnis entstehen soll. Sie erfindet keine Fakten, Zahlen oder Materialien.'],
            ],
            'en' => [
                ['If the sheet has none, write a short, realistic situation that fits the tasks and the target level.',
                    'If the sheet has none, write a short, realistic situation that fits the tasks and the target level: it puts the learners into a situation from their occupation or everyday life, names the setting (such as the training company, a model company, an institution or a case), raises the central task, question or problem that the tasks of the sheet work on, includes a social interaction where possible (such as a customer or advisory conversation) and makes clear which result of the action is to come out of it. It invents no facts, figures or materials.'],
            ],
        ],
        'worksheet_pattern_school_prompt' => [
            'de' => [
                ['Verwende nur Abschnitte, die im Ausgangsmaterial eine Funktion haben:',
                    'Verwende außer den Teilen, die nach den Regeln für „Musterseite anwenden“ immer dastehen, nur Abschnitte, die im Ausgangsmaterial eine Funktion haben:'],
                ['Pflichtstruktur: Setze nach dem Seitentitel einen Informationsblock mit je einer eigenen Zeile „Lernziel:“ und „Sozialform:“. Übernimm vorhandene Werte. Wenn ein Wert fehlt, schreibe hinter seine Bezeichnung „…“; leite keine Angabe ab. Danach kommen die Abschnitte „Handlungssituation“ und „Arbeitsauftrag“, sofern möglich vor dem Material.',
                    'Kopfkasten und Handlungssituation gestaltest du nach den Regeln für „Musterseite anwenden“; danach kommt der Abschnitt „Arbeitsauftrag“, sofern möglich vor dem Material.'],
                [' Fehlt die Handlungssituation oder eine Aufgabe in der Vorlage, setze unter der jeweiligen Überschrift einen nativen Informations- bzw. Aufgabenblock mit „…“.',
                    ' Fehlt eine Aufgabe in der Vorlage, setze unter der Überschrift „Arbeitsauftrag“ einen Aufgabenblock mit „…“.'],
            ],
            'en' => [
                ['Use only sections supported by the source:',
                    'Apart from the parts that the rules for "Apply pattern page" always require, use only sections supported by the source:'],
                ['Required structure: after the page title, add an Information block with separate Learning objective and Working arrangement lines. Copy any existing values. Use an ellipsis for missing values. Follow with Scenario and Task sections, before the materials where possible.',
                    'Design the head box and the scenario by the rules for "Apply pattern page"; the Task section follows, before the materials where possible.'],
                [' If the scenario or task is missing, add an Information or Interaction block, respectively, with an ellipsis below its heading.',
                    ' If a task is missing, add an Interaction block with an ellipsis below the Task heading.'],
            ],
        ],
        'page_guidelines_prompt' => [
            'de' => [
                ['Lernziel, Zeit, Sozialform, Hilfen, Überleitungen und Lösungen gestaltest du nur, wenn sie in der Vorlage stehen.',
                    'Lernziel, Zeit, Sozialform, Hilfen, Überleitungen und Lösungen gestaltest du nur, wenn sie in der Vorlage stehen; ausgenommen sind die Teile, die „Musterseite anwenden“ immer verlangt.'],
            ],
            'en' => [
                ['Design learning objectives, time, social form, support, transitions, and solutions only if they appear in the template.',
                    'Design learning objectives, time, social form, support, transitions, and solutions only if they appear in the template, except for the parts that "Apply pattern page" always requires.'],
            ],
        ],
    ];

    /** The head box always has a line for the result of the action, as SchuCu-BBS asks every learning situation to name one. */
    public const HEAD_BOX_RESULT = [
        'worksheet_template_scope_prompt' => [
            'de' => [['fehlen Lernziel oder Sozialform, steht die Zeile mit „…“ als Platzhalter, etwa „Lernziel: …“.',
                'fehlen Lernziel, Sozialform oder Ergebnis (das Handlungsergebnis, das am Ende entstehen soll), steht die Zeile mit „…“ als Platzhalter, etwa „Lernziel: …“ oder „Ergebnis: …“.']],
            'en' => [['if the objective or the social form is missing, the line stands with "…" as a placeholder, such as "Learning objective: …".',
                'if the objective, the social form or the result (the result of the action that is to come out at the end) is missing, the line stands with "…" as a placeholder, such as "Learning objective: …" or "Result: …".']],
        ],
    ];

    /** The reasons of the plan name a place of the page as the teacher sees it, not by its internal id ("p:14"). */
    public const PLAN_PLACES_READABLE = [
        'optimize_plan_prompt' => [
            'de' => [['Schreibe zu jedem gewählten Eintrag eine Begründung in einem kurzen Satz, die eine konkrete Stelle der Seite nennt.',
                'Schreibe zu jedem gewählten Eintrag eine Begründung in einem kurzen Satz, die eine konkrete Stelle der Seite nennt. Nenne die Stelle so, wie die Lehrkraft sie sieht: mit ihrer Überschrift oder den ersten Wörtern des Absatzes in Anführungszeichen, nie mit einer ID wie „p:14“.']],
            'en' => [['For each selected entry, write a justification in one short sentence that refers to a specific place on the page.',
                'For each selected entry, write a justification in one short sentence that refers to a specific place on the page. Name the place as the teacher sees it: by its heading or the first words of the paragraph in quotation marks, never by an ID such as "p:14".']],
        ],
    ];

    /** A task and its parts stand in one Interaction block, because every Interaction block becomes a box of its own. */
    public const TASK_PARTS_ONE_BOX = [
        'optimization_response_format_prompt' => [
            'de' => [['für Text, jede Zeile wird ein eigener Absatz;',
                'für Text, jede Zeile wird ein eigener Absatz; jeder Block mit style Interaction wird ein eigener Kasten, darum steht eine Aufgabe mit ihren Teilaufgaben (a), b) …) in einem einzigen Block, jede Teilaufgabe als eigene Zeile;']],
            'en' => [['for text; each line becomes a separate paragraph;',
                'for text; each line becomes a separate paragraph; every block with style Interaction becomes a box of its own, so a task with its parts (a), b) …) stands in one single block, each part on a line of its own;']],
        ],
    ];

    /** Numbered steps within one task keep their numbers; rule T5 is about the tasks themselves. */
    public const STEPS_KEEP_NUMBERS = [
        'page_guidelines_prompt' => [
            'de' => [['Die Buchstaben von Teilaufgaben (a), b)) und die Nummern von Materialien (M1, M2) bleiben.',
                'Die Buchstaben von Teilaufgaben (a), b)) und die Nummern von Materialien (M1, M2) bleiben. Nummerierte Arbeitsschritte innerhalb einer Aufgabe (1., 2., 3. in ihrem Kasten) bleiben nummeriert.']],
            'en' => [['The letters of subtasks (a), b)) and the numbers of materials (M1, M2) stay.',
                'The letters of subtasks (a), b)) and the numbers of materials (M1, M2) stay. Numbered steps within one task (1., 2., 3. in its box) keep their numbers.']],
        ],
        'template_check_prompt' => [
            'de' => [['Keine Aufgabe trägt eine Nummer: ',
                'Keine Aufgabe trägt eine Nummer, nummerierte Arbeitsschritte innerhalb einer Aufgabe ausgenommen: ']],
            'en' => [['No task carries a number: ',
                'No task carries a number, numbered steps within one task excepted: ']],
        ],
    ];

    /** The check after "Musterseite anwenden" also looks for task numbers (rule T5), which a kept paragraph brings along. */
    public const TEMPLATE_CHECK_NUMBERS = [
        'template_check_prompt' => [
            'de' => [[' Ergänze, was fehlt,', ' Keine Aufgabe trägt eine Nummer: Einen nummerierten Aufgabenabsatz übernimmst du nicht mit keep, sondern schreibst ihn ohne Nummer. Ergänze, was fehlt,']],
            'en' => [[' Add what is missing', ' No task carries a number: do not take over a numbered task paragraph with keep, write it without the number. Add what is missing']],
        ],
    ];

    /** Feinschliff keeps the placeholders of the parts the pattern page always requires. */
    public const POLISH_KEEPS_FRAME = [
        'polish_consistency_prompt' => [
            'de' => [['4. Platzhalter: Steht irgendwo nur „…“, fülle ihn passend oder entferne ihn.',
                '4. Platzhalter: Ein „…“ in einem Teil, den die Musterseite immer verlangt, bleibt stehen, bis die Lehrkraft fehlende Infos ergänzen lässt; jeden anderen Platzhalter „…“ füllst du passend oder entfernst ihn.']],
            'en' => [['4. Placeholders: where only "…" stands, fill it suitably or remove it.',
                '4. Placeholders: a "…" in a part that the sample page always requires stays until the teacher has missing details filled in; fill every other placeholder "…" suitably or remove it.']],
        ],
    ];

    /** The user preference holding a teacher's additions to the base prompt of a button (+ button). */
    public const PERSONAL_ADDITIONS_PREF = 'xlpa_add_';
    /** Chains that hold a base prompt a teacher can supplement: the additions follow the prompt. */
    public const PERSONAL_ADDITIONS_CHAINS = [
        'perspective_own' => 'perspective_own_prompt',
        'perspective_learner' => 'perspective_learner_prompt',
        'optimize_interactive' => 'perspective_interactive_prompt',
        'optimize_block_selftest' => 'perspective_block_selftest_prompt',
        'optimize_block_quiz' => 'perspective_block_quiz_prompt',
        'optimize_block_tasks' => 'perspective_block_tasks_prompt',
        'optimize_block_hints' => 'perspective_block_hints_prompt',
        'optimize_block_challenge' => 'perspective_block_challenge_prompt',
        'optimize_block_flashcards' => 'perspective_block_flashcards_prompt',
        'optimize_block_glossary' => 'perspective_block_glossary_prompt',
        'optimize_block_starter' => 'perspective_block_starter_prompt',
        'image_question' => 'perspective_block_imagemap_prompt',
    ];

    /**
     * Personal base prompts were whole copies that replaced the school's prompt, so later changes of the school did
     * not reach them. Now the school's prompt always applies and the teacher keeps only additions: of each copy
     * ("xlpa_base_<button>") the sentences remain that no stored version of the school's prompt contains; they
     * become the additions ("xlpa_add_<button>"), the copy goes. The chains get the additions after the prompt.
     */
    public static function personalAdditions(ilDBInterface $db): void
    {
        foreach (self::PERSONAL_ADDITIONS_CHAINS as $chain => $prompt) {
            self::insertIntoChain($db, $chain, $prompt, ['type' => ilLearningPageAssistantChains::TYPE_DATA, 'ref' => 'personal_additions', 'if' => '']);
        }
        if (!$db->tableExists('usr_pref')) {
            return;
        }
        $result = $db->query("SELECT usr_id, keyword, value FROM usr_pref WHERE keyword LIKE " . $db->quote('xlpa_base_%', 'text'));
        $rows = [];
        while ($row = $db->fetchAssoc($result)) {
            if (str_starts_with((string) $row['keyword'], 'xlpa_base_')) {
                $rows[] = $row;
            }
        }
        $schools = [];
        foreach ($rows as $row) {
            $button = substr((string) $row['keyword'], strlen('xlpa_base_'));
            if (!isset($schools[$button])) {
                $schools[$button] = [];
                $prompts = $db->query('SELECT value FROM ' . ilLearningPageAssistantPromptStore::TABLE . ' WHERE keyword = '
                    . $db->quote('perspective_' . $button . '_prompt', 'text'));
                while ($school = $db->fetchAssoc($prompts)) {
                    $schools[$button][] = self::compact((string) $school['value']);
                }
            }
            $additions = self::additions((string) $row['value'], $schools[$button]);
            $db->manipulate('DELETE FROM usr_pref WHERE usr_id = ' . $db->quote((int) $row['usr_id'], 'integer')
                . ' AND keyword = ' . $db->quote((string) $row['keyword'], 'text'));
            if ($additions !== '' && preg_match('/^[a-z_]{1,40}$/D', $button)) {
                $db->replace('usr_pref', [
                    'usr_id' => ['integer', (int) $row['usr_id']],
                    'keyword' => ['text', self::PERSONAL_ADDITIONS_PREF . $button],
                ], ['value' => ['text', $additions]]);
            }
        }
    }

    /**
     * The sentences of a copy that none of the given school prompts contains, in their order.
     *
     * @param list<string> $schools compacted school prompts
     */
    public static function additions(string $copy, array $schools): string
    {
        $kept = [];
        foreach (preg_split('/(?<=[.!?:;])\s+|\R+/u', trim($copy)) ?: [] as $sentence) {
            $sentence = trim($sentence);
            $compact = self::compact($sentence);
            if ($compact === '') {
                continue;
            }
            foreach ($schools as $school) {
                if (str_contains($school, $compact)) {
                    continue 2;
                }
            }
            $kept[] = $sentence;
        }
        return implode("\n", $kept);
    }

    private static function compact(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * Puts an element into a stored chain right after the element with the given reference (at the end if there is
     * none), unless the chain holds it already. A chain the administration has not stored is left alone.
     *
     * @param array{type: string, ref: string, if: string} $element
     */
    public static function insertIntoChain(ilDBInterface $db, string $chain, string $after, array $element): void
    {
        $elements = [];
        $result = $db->query('SELECT pos, type, ref, cond FROM ' . ilLearningPageAssistantChains::TABLE . ' WHERE chain = '
            . $db->quote($chain, 'text'));
        while ($row = $db->fetchAssoc($result)) {
            $elements[(int) $row['pos']] = ['type' => (string) $row['type'], 'ref' => (string) $row['ref'], 'if' => (string) ($row['cond'] ?? '')];
        }
        ksort($elements);
        $elements = array_values($elements);
        $refs = array_column($elements, 'ref');
        if ($elements === [] || in_array($element['ref'], $refs, true)) {
            return;
        }
        $at = array_search($after, $refs, true);
        array_splice($elements, $at === false ? count($elements) : $at + 1, 0, [$element]);
        $db->manipulate('DELETE FROM ' . ilLearningPageAssistantChains::TABLE . ' WHERE chain = ' . $db->quote($chain, 'text'));
        ilLearningPageAssistantChains::insert($db, $chain, $elements);
    }

    /**
     * Page plans hold only the specifics of their kind of sheet; the general rules stand once, in pdf_page_plan_prompt.
     * A page plan of an earlier version held a whole copy of the general rules, then a blank line and its specifics:
     * the copy goes, in every language (a translation gets the hash of its new source). The chain "pdf_page_plan"
     * gets the data "page_plan_rules" after pdf_page_plan_prompt.
     */
    public static function pagePlanSpecifics(ilDBInterface $db): void
    {
        $source = self::sourceLanguage($db);
        $rows = [];
        $result = $db->query('SELECT lang, keyword, value, status, source_hash FROM ' . ilLearningPageAssistantPromptStore::TABLE
            . ' WHERE keyword LIKE ' . $db->quote('page_plan_prompt_%', 'text'));
        while ($row = $db->fetchAssoc($result)) {
            $rows[(string) $row['keyword']][(string) $row['lang']] = $row;
        }
        foreach ($rows as $keyword => $languages) {
            $new = [];
            foreach ($languages as $language => $row) {
                $value = (string) $row['value'];
                $break = strpos($value, "\n\n");
                $new[$language] = $break !== false ? trim(substr($value, $break + 2)) : $value;
            }
            foreach ($languages as $language => $row) {
                if ($new[$language] === (string) $row['value']) {
                    continue;
                }
                $translated = $language !== $source && (string) $row['status'] === ilLearningPageAssistantPromptStore::STATUS_AUTO;
                self::insert($db, $language, $keyword, $new[$language], (string) $row['status'],
                    $translated && isset($new[$source]) ? hash('sha256', $new[$source]) : (string) $row['source_hash']);
            }
        }
        $elements = [];
        $result = $db->query('SELECT pos, type, ref, cond FROM ' . ilLearningPageAssistantChains::TABLE . ' WHERE chain = '
            . $db->quote('pdf_page_plan', 'text'));
        while ($row = $db->fetchAssoc($result)) {
            $elements[(int) $row['pos']] = ['type' => (string) $row['type'], 'ref' => (string) $row['ref'], 'if' => (string) ($row['cond'] ?? '')];
        }
        ksort($elements);
        $elements = array_values($elements);
        $refs = array_column($elements, 'ref');
        if ($elements === [] || in_array('page_plan_rules', $refs, true)) {
            return;
        }
        $at = array_search('pdf_page_plan_prompt', $refs, true);
        array_splice($elements, $at === false ? count($elements) : $at + 1, 0,
            [['type' => ilLearningPageAssistantChains::TYPE_DATA, 'ref' => 'page_plan_rules', 'if' => '']]);
        $db->manipulate('DELETE FROM ' . ilLearningPageAssistantChains::TABLE . ' WHERE chain = ' . $db->quote('pdf_page_plan', 'text'));
        ilLearningPageAssistantChains::insert($db, 'pdf_page_plan', $elements);
    }

    /**
     * Replaces sentences in stored prompts, in every language whose text still holds the old sentence word for word.
     * A translation the plugin made gets the hash of its new source text, so it does not count as outdated.
     *
     * @param array<string, array<string, list<array{0: string, 1: string}>>> $changes keyword => language => [old, new]
     */
    public static function reword(ilDBInterface $db, array $changes): void
    {
        $source = self::sourceLanguage($db);
        foreach ($changes as $keyword => $languages) {
            $rows = [];
            $result = $db->query('SELECT lang, value, status, source_hash FROM ' . ilLearningPageAssistantPromptStore::TABLE
                . ' WHERE keyword = ' . $db->quote($keyword, 'text'));
            while ($row = $db->fetchAssoc($result)) {
                $rows[(string) $row['lang']] = $row;
            }
            $newSource = null;
            foreach ([$source, ...array_diff(array_keys($rows), [$source])] as $language) {
                $row = $rows[$language] ?? null;
                if ($row === null) {
                    continue;
                }
                $value = (string) $row['value'];
                $changed = false;
                foreach ($languages[$language] ?? [] as [$old, $new]) {
                    // A change that adds to a sentence keeps the old one: it applies only once.
                    if (str_contains($value, $old) && ($new === '' || !str_contains($value, $new))) {
                        $value = str_replace($old, $new, $value);
                        $changed = true;
                    }
                }
                if ($language === $source) {
                    $newSource = $value;
                }
                if (!$changed) {
                    continue;
                }
                $translated = $language !== $source && (string) $row['status'] === ilLearningPageAssistantPromptStore::STATUS_AUTO;
                self::insert($db, $language, $keyword, $value, (string) $row['status'],
                    $translated && $newSource !== null ? hash('sha256', $newSource) : (string) $row['source_hash']);
            }
        }
    }

    /**
     * Adds prompts of the prompt file that the database lacks (a new version brought them): in the source language as
     * set by the administration, in the other languages of the files as translations of it. Stored prompts stay.
     *
     * @param list<string> $keywords
     */
    public static function addPrompts(ilDBInterface $db, array $keywords, ?string $pluginDirectory = null): void
    {
        $pluginDirectory ??= dirname(__DIR__);
        $source = self::sourceLanguage($db);
        $pick = static function (array $data) use ($keywords): array {
            $prompts = is_array($data['prompts'] ?? null) ? $data['prompts'] : [];
            return array_filter(array_intersect_key($prompts, array_flip($keywords)), 'is_string');
        };
        $sourcePrompts = $pick(self::bundle($pluginDirectory, $source));
        foreach (array_unique([$source, ...self::fileLanguages($pluginDirectory)]) as $language) {
            foreach ($pick(self::bundle($pluginDirectory, $language)) as $keyword => $value) {
                $exists = $db->fetchAssoc($db->query('SELECT keyword FROM ' . ilLearningPageAssistantPromptStore::TABLE
                    . ' WHERE lang = ' . $db->quote($language, 'text') . ' AND keyword = ' . $db->quote($keyword, 'text')));
                if ($exists || ($language !== $source && !isset($sourcePrompts[$keyword]))) {
                    continue;
                }
                $language === $source
                    ? self::insert($db, $language, $keyword, $value, ilLearningPageAssistantPromptStore::STATUS_MANUAL, '')
                    : self::insert($db, $language, $keyword, $value, ilLearningPageAssistantPromptStore::STATUS_AUTO,
                        hash('sha256', $sourcePrompts[$keyword]));
            }
        }
    }

    /**
     * Removes texts of the prompt sets that the plugin no longer uses, in every language: the word lists of earlier
     * versions (keys "vocab_…") and the given keys.
     *
     * @param list<string> $keywords
     */
    public static function removeTexts(ilDBInterface $db, array $keywords): void
    {
        if (!$db->tableExists(ilLearningPageAssistantPromptStore::TABLE)) {
            return;
        }
        $db->manipulate('DELETE FROM ' . ilLearningPageAssistantPromptStore::TABLE . ' WHERE keyword LIKE ' . $db->quote('vocab_%', 'text')
            . ($keywords ? ' OR ' . $db->in('keyword', $keywords, false, 'text') : ''));
    }

    /**
     * Adds chains of the prompt file that the database lacks (a new version brought them). Stored chains stay.
     *
     * @param list<string> $chains
     */
    public static function addChains(ilDBInterface $db, array $chains, ?string $pluginDirectory = null): void
    {
        $pluginDirectory ??= dirname(__DIR__);
        ilLearningPageAssistantChains::createTable($db);
        $data = self::bundle($pluginDirectory, self::sourceLanguage($db));
        foreach ($chains as $chain) {
            $exists = $db->fetchAssoc($db->query('SELECT chain FROM ' . ilLearningPageAssistantChains::TABLE
                . ' WHERE chain = ' . $db->quote($chain, 'text')));
            if (!$exists && is_array($data['chains'][$chain] ?? null)) {
                ilLearningPageAssistantChains::insert($db, $chain, ilLearningPageAssistantChains::validated($chain, $data['chains'][$chain]));
            }
        }
    }

    /**
     * Brings the chains of an earlier version to the language of the page: the chain "content_language_detection"
     * from the prompt file, and the prompt "content_language_prompt" at the start of every chain that writes page
     * content and lacks it. Chains the administration arranged keep their order otherwise.
     */
    public static function addContentLanguage(ilDBInterface $db, ?string $pluginDirectory = null): void
    {
        $pluginDirectory ??= dirname(__DIR__);
        ilLearningPageAssistantChains::createTable($db);
        $chains = [];
        $result = $db->query('SELECT chain, pos, type, ref, cond FROM ' . ilLearningPageAssistantChains::TABLE);
        while ($row = $db->fetchAssoc($result)) {
            $chains[(string) $row['chain']][(int) $row['pos']] = ['type' => (string) $row['type'],
                'ref' => (string) $row['ref'], 'if' => (string) ($row['cond'] ?? '')];
        }
        $data = self::bundle($pluginDirectory, self::sourceLanguage($db));
        if (!isset($chains['content_language_detection']) && is_array($data['chains']['content_language_detection'] ?? null)) {
            ilLearningPageAssistantChains::insert($db, 'content_language_detection',
                ilLearningPageAssistantChains::validated('content_language_detection', $data['chains']['content_language_detection']));
        }
        foreach (ilLearningPageAssistantChains::PAGE_CHAINS as $chain) {
            $elements = $chains[$chain] ?? null;
            if ($elements === null || in_array(ilLearningPageAssistantChains::CONTENT_LANGUAGE_PROMPT, array_column($elements, 'ref'), true)) {
                continue;
            }
            ksort($elements);
            array_unshift($elements, ['type' => ilLearningPageAssistantChains::TYPE_TEXT,
                'ref' => ilLearningPageAssistantChains::CONTENT_LANGUAGE_PROMPT, 'if' => '']);
            $db->manipulate('DELETE FROM ' . ilLearningPageAssistantChains::TABLE . ' WHERE chain = ' . $db->quote($chain, 'text'));
            ilLearningPageAssistantChains::insert($db, $chain, array_values($elements));
        }
    }

    /**
     * The functions of earlier versions (tab "Funktionen"): the prompts each used by default and those it always
     * appended. Read once, to turn the stored choices of the administration into chains.
     */
    private const OLD_WORKFLOWS = [
        'word_import' => [['import_prompt', 'word_rebuild_prompt', 'import_response_format_prompt', 'visual_emphasis_prompt'], ['import_response_format_prompt']],
        'pdf_text_import' => [['import_prompt', 'pdf_cleanup_prompt', 'import_response_format_prompt', 'visual_emphasis_prompt'], ['import_response_format_prompt']],
        'pdf_page_plan' => [['import_prompt', 'pdf_page_plan_prompt', 'visual_emphasis_prompt'], ['pdf_page_plan_prompt']],
        'teaching_draft_review' => [['draft_review_prompt', 'source_fidelity_review_prompt'], []],
        'pdf_fidelity_review' => [['draft_review_prompt', 'source_fidelity_review_prompt'], []],
        'page_optimization' => [['optimization_response_format_prompt', 'page_optimization_prompt', 'question_logic_prompt', 'visual_emphasis_prompt'], ['optimization_response_format_prompt']],
        'perspective_own' => [['perspective_own_prompt'], []],
        'perspective_colleague' => [['perspective_colleague_prompt'], []],
        'perspective_learner' => [['perspective_learner_prompt'], []],
        'combined_perspectives' => [['combined_perspectives_prompt'], []],
        'learner_chat' => [['learner_chat_prompt', 'learner_chat_response_prompt'], ['learner_chat_response_prompt']],
    ];

    /**
     * Fills the chains once (database update 20) from the section "chains" of the prompt file of the source language.
     * A function of earlier versions whose prompts the administration had chosen keeps that choice, in the order the
     * plugin used. School prompts named by title in the file are found by their title; one that does not exist yet is
     * left out (an empty installation gets them when the prompt file is applied after the installation).
     */
    public static function fillChains(ilDBInterface $db, ?string $pluginDirectory = null): void
    {
        $pluginDirectory ??= dirname(__DIR__);
        ilLearningPageAssistantChains::createTable($db);
        if ($db->fetchAssoc($db->query('SELECT chain FROM ' . ilLearningPageAssistantChains::TABLE))) {
            return;
        }
        $old = self::oldSettings($db);
        $data = self::bundle($pluginDirectory, self::sourceLanguage($db));
        $schools = [];
        if ($db->tableExists('xlpa_docs')) {
            $result = $db->query('SELECT id, title FROM xlpa_docs WHERE usr_id = 0');
            while ($row = $db->fetchAssoc($result)) {
                $schools[mb_strtolower(trim((string) $row['title']))] = (int) $row['id'];
            }
        }
        foreach (is_array($data['chains'] ?? null) ? $data['chains'] : [] as $chain => $elements) {
            if (!is_string($chain) || !isset(ilLearningPageAssistantChains::CHAINS[$chain]) || !is_array($elements)) {
                continue;
            }
            $stored = json_decode($old['workflow_prompts_' . $chain] ?? '', true);
            $list = isset(self::OLD_WORKFLOWS[$chain]) && is_array($stored) && array_is_list($stored)
                ? self::oldWorkflow($chain, array_values(array_filter($stored, 'is_string')), $old)
                : self::resolveSchools($elements, $schools);
            try {
                ilLearningPageAssistantChains::insert($db, $chain, ilLearningPageAssistantChains::validated($chain, $list));
            } catch (InvalidArgumentException) {
                // A chain the file describes wrongly is left empty; the administration sees and fills it.
            }
        }
        ilLearningPageAssistantChains::reset();
    }

    /**
     * Elements of a chain from the prompt file, with school prompts named by title turned into references by id.
     *
     * @param array<string, int> $schools ids of the school prompts by lower-case title
     * @return list<array{type: string, ref: string, if: string}>
     */
    public static function resolveSchools(array $elements, array $schools): array
    {
        $list = [];
        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }
            if (($element['type'] ?? '') === 'school') {
                $id = $schools[mb_strtolower(trim((string) ($element['title'] ?? '')))] ?? 0;
                if ($id > 0) {
                    $list[] = ['type' => ilLearningPageAssistantChains::TYPE_TEXT, 'ref' => 'school_prompt_' . $id, 'if' => (string) ($element['if'] ?? '')];
                }
                continue;
            }
            $list[] = ['type' => (string) ($element['type'] ?? ''), 'ref' => (string) ($element['ref'] ?? ''), 'if' => (string) ($element['if'] ?? '')];
        }
        return $list;
    }

    /**
     * The prompts of a function of earlier versions as the plugin used them: a prompt of the old layout without own
     * text stood for its successor, the prompts the function always needed were added, and the order was that of the
     * function's defaults, then of all prompts, then the school prompts.
     *
     * @param list<string> $selected
     * @return list<array{type: string, ref: string, if: string}>
     */
    private static function oldWorkflow(string $workflow, array $selected, array $old): array
    {
        [$defaults, $required] = self::OLD_WORKFLOWS[$workflow];
        $selected = array_map(static fn(string $field): string => isset(ilLearningPageAssistantPlugin::CONSOLIDATED_PROMPTS[$field])
            && trim($old[$field] ?? '') === '' ? ilLearningPageAssistantPlugin::CONSOLIDATED_PROMPTS[$field] : $field, $selected);
        $selected = [...$selected, ...$required];
        $schools = array_filter($selected, static fn(string $field): bool => preg_match('/^school_prompt_[1-9][0-9]*$/D', $field) === 1);
        $order = array_unique([...$defaults, ...ilLearningPageAssistantPlugin::PROMPT_FIELDS, ...$schools]);
        return array_values(array_map(static fn(string $field): array => ['type' => ilLearningPageAssistantChains::TYPE_TEXT, 'ref' => $field, 'if' => ''],
            array_filter($order, static fn(string $field): bool => in_array($field, $selected, true))));
    }

    /**
     * The prompt file of a language in the plugin directory, or an empty array.
     *
     * @return array<string, mixed>
     */
    public static function bundle(string $pluginDirectory, string $language): array
    {
        $file = $pluginDirectory . '/prompts/prompts_' . preg_replace('/[^a-z_]/', '', $language) . '.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) && ($data['version'] ?? null) === 1 ? $data : [];
    }

    private static function fill(ilDBInterface $db, string $pluginDirectory): void
    {
        $old = self::oldSettings($db);
        $source = self::sourceLanguage($db);
        $files = [];
        foreach (array_unique([$source, ...self::fileLanguages($pluginDirectory)]) as $language) {
            $files[$language] = self::fromFile(self::bundle($pluginDirectory, $language));
        }
        $sourceFile = self::bundle($pluginDirectory, $source);
        $current = $old === [] ? $files[$source] : self::fromOldSettings($old, $files[$source], $sourceFile);
        foreach ($current as $keyword => $value) {
            self::insert($db, $source, $keyword, $value, ilLearningPageAssistantPromptStore::STATUS_MANUAL, '');
        }
        foreach ($files as $language => $set) {
            if ($language === $source) {
                continue;
            }
            foreach ($set as $keyword => $value) {
                if (array_key_exists($keyword, $current)) {
                    self::insert($db, $language, $keyword, $value, ilLearningPageAssistantPromptStore::STATUS_AUTO,
                        hash('sha256', $files[$source][$keyword] ?? ''));
                }
            }
        }
    }

    /** @return list<string> the languages that have a prompt file */
    private static function fileLanguages(string $pluginDirectory): array
    {
        $languages = [];
        foreach (glob($pluginDirectory . '/prompts/prompts_*.json') ?: [] as $file) {
            if (preg_match('/prompts_([a-z_]+)\.json$/', $file, $match)) {
                $languages[] = $match[1];
            }
        }
        return $languages;
    }

    /** @return array<string, string> the texts of the section "texts" of a prompt file (kept exactly, spaces included) */
    private static function texts(array $data): array
    {
        $texts = [];
        foreach (is_array($data['texts'] ?? null) ? $data['texts'] : [] as $keyword => $value) {
            if (is_string($keyword) && is_string($value) && ilLearningPageAssistantPlugin::isContentKey($keyword)) {
                $texts[$keyword] = $value;
            }
        }
        return $texts;
    }

    /**
     * A set (keyword => text) from a prompt file.
     *
     * @return array<string, string>
     */
    private static function fromFile(array $data): array
    {
        $set = [];
        foreach (ilLearningPageAssistantPlugin::PROMPT_FIELDS as $field) {
            if (in_array($field, self::CUSTOM_ONLY, true)) {
                $set[$field] = '';
            } elseif ($field === 'level_prompt') {
                $set[$field] = trim((string) ($data['level_prompt'] ?? ''));
            } else {
                $set[$field] = trim((string) ($data['prompts'][$field] ?? ''));
            }
        }

        $levels = [];
        foreach (is_array($data['levels'] ?? null) ? $data['levels'] : [] as $level) {
            if (is_string($level['name'] ?? null) && is_string($level['description'] ?? null)) {
                $levels[] = ['key' => is_string($level['key'] ?? null) ? $level['key'] : 'l' . (count($levels) + 1),
                    'name' => trim($level['name']), 'description' => trim($level['description'])];
            }
        }
        $set['levels'] = self::json($levels);

        $plans = is_array($data['page_plans'] ?? null) && $data['page_plans'] !== [] ? $data['page_plans']
            : [['key' => ilLearningPageAssistantPagePlans::STANDARD, 'title' => '', 'description' => '', 'prompt' => '', 'pattern' => '']];
        $set += self::plans($plans, []);
        foreach ($plans as $plan) {
            $key = ilLearningPageAssistantPagePlans::key($plan['key'] ?? null);
            if ($key !== '' && $key !== ilLearningPageAssistantPagePlans::STANDARD) {
                $set[ilLearningPageAssistantPagePlans::promptField($key)] = trim((string) ($plan['prompt'] ?? ''));
            }
        }

        $checks = is_array($data['page_checks'] ?? null) ? $data['page_checks'] : [];
        $set += self::checks($checks, [], self::checkDefaults($data),
            static fn(string $key): string => trim((string) (array_column($checks, 'prompt', 'key')[$key] ?? '')));
        if (is_array($data['page_check_packages'] ?? null)) {
            $set['page_check_packages'] = self::json($data['page_check_packages']);
        }
        return $set + self::texts($data);
    }

    /**
     * The set the administration of an installation used until now: what it stored, otherwise the text of the prompt
     * file of the source language.
     *
     * @param array<string, string> $old
     * @param array<string, string> $file the set of the prompt file of the source language
     * @return array<string, string>
     */
    private static function fromOldSettings(array $old, array $file, array $data): array
    {
        $stored = static function (string $keyword) use ($old): string {
            $value = $old[$keyword] ?? '';
            for ($part = 2; $part <= self::OLD_PARTS && ($old[$keyword . '__' . $part] ?? '') !== ''; $part++) {
                $value .= $old[$keyword . '__' . $part];
            }
            return trim($value);
        };
        $set = [];
        foreach (ilLearningPageAssistantPlugin::PROMPT_FIELDS as $field) {
            $value = $stored($field);
            $set[$field] = $value !== '' || in_array($field, self::CUSTOM_ONLY, true) ? $value : ($file[$field] ?? '');
        }

        $levels = [];
        if (($old['level_count'] ?? '') !== '') {
            for ($i = 0; $i < min((int) $old['level_count'], ilLearningPageAssistantPlugin::LEVEL_LIMIT); $i++) {
                $levels[] = ['name' => trim($old['level_name_' . $i] ?? ''), 'description' => trim($old['level_prompt_' . $i] ?? '')];
            }
        } elseif (trim($old['level_list'] ?? '') !== '') {
            foreach (preg_split('/\R/u', trim($old['level_list'])) ?: [] as $line) {
                [$name, $description] = array_map('trim', explode('|', $line, 2) + [1 => '']);
                $levels[] = ['name' => $name, 'description' => $description];
            }
        }
        $set['levels'] = $levels ? self::json(array_values(array_filter($levels, static fn(array $level): bool => $level['name'] !== '')))
            : $file['levels'];

        $meta = json_decode($stored('page_plans'), true);
        $plans = is_array($meta) && array_is_list($meta) && $meta !== []
            ? $meta : [['key' => ilLearningPageAssistantPagePlans::STANDARD, 'title' => '', 'description' => '', 'pattern' => '']];
        $standard = [];
        foreach (is_array($data['page_plans'] ?? null) ? $data['page_plans'] : [] as $plan) {
            if (($plan['key'] ?? '') === ilLearningPageAssistantPagePlans::STANDARD) {
                $standard = $plan;
            }
        }
        $set += self::plans($plans, $standard);
        foreach ($plans as $plan) {
            $key = ilLearningPageAssistantPagePlans::key($plan['key'] ?? null);
            if ($key !== '' && $key !== ilLearningPageAssistantPagePlans::STANDARD) {
                $set[ilLearningPageAssistantPagePlans::promptField($key)] = $stored(ilLearningPageAssistantPagePlans::promptField($key));
            }
        }

        $meta = json_decode($stored('page_checks'), true);
        $removed = json_decode($stored('page_checks_removed'), true);
        $set += self::checks(is_array($meta) && array_is_list($meta) ? $meta : [], is_array($removed) ? $removed : [],
            self::checkDefaults($data), static fn(string $key): string => $stored(ilLearningPageAssistantChecks::promptField($key)));
        if ($stored('page_check_packages') !== '') {
            $set['page_check_packages'] = $stored('page_check_packages');
        }
        foreach ($file as $keyword => $value) {
            if (ilLearningPageAssistantPlugin::isContentKey($keyword)) {
                $set[$keyword] = $value;
            }
        }
        return $set;
    }

    /**
     * The page plans as stored by ilLearningPageAssistantPagePlans: names and purposes in "page_plans"; the standard
     * page plan with the name and purpose of the prompt file if it had none.
     *
     * @return array<string, string>
     */
    private static function plans(array $plans, array $standard): array
    {
        $meta = [];
        foreach ($plans as $plan) {
            $key = ilLearningPageAssistantPagePlans::key($plan['key'] ?? null);
            if ($key === '' || isset($meta[$key])) {
                continue;
            }
            $title = trim((string) ($plan['title'] ?? ''));
            $description = trim((string) ($plan['description'] ?? ''));
            if ($key === ilLearningPageAssistantPagePlans::STANDARD) {
                if ($title === '' || in_array($title, ['Arbeitsblatt (Standard)', 'Worksheet (standard)', 'Worksheet (Standard)'], true)) {
                    $title = trim((string) ($standard['title'] ?? ''));
                }
                $description = $description !== '' ? $description : trim((string) ($standard['description'] ?? ''));
            }
            $meta[$key] = ['key' => $key, 'title' => $title, 'description' => $description,
                'pattern' => is_string($plan['pattern'] ?? null) ? $plan['pattern'] : ''];
        }
        return ['page_plans' => self::json(array_values($meta))];
    }

    /** @return array<string, array{title: string, prompt: string, category: string}> the checks of a prompt file by key */
    private static function checkDefaults(array $data): array
    {
        $defaults = [];
        foreach (is_array($data['page_checks'] ?? null) ? $data['page_checks'] : [] as $check) {
            if (is_string($check['key'] ?? null)) {
                $defaults[$check['key']] = ['title' => trim((string) ($check['title'] ?? '')),
                    'prompt' => trim((string) ($check['prompt'] ?? '')), 'category' => trim((string) ($check['category'] ?? ''))];
            }
        }
        return $defaults;
    }

    /**
     * The checks as stored by ilLearningPageAssistantChecks: name, kind, category and switch of all entries in
     * "page_checks", the prompt of each in its own field. The plugin's own entries that were not stored yet are added
     * (unless deleted); where a name, category or prompt is missing, that of the prompt file is taken.
     *
     * @param array<string, array{title: string, prompt: string, category: string}> $defaults
     * @return array<string, string>
     */
    private static function checks(array $meta, array $removed, array $defaults, Closure $prompt): array
    {
        $known = array_column($meta, 'key');
        foreach (ilLearningPageAssistantChecks::DEFAULTS as $key => $kind) {
            if (!in_array($key, $known, true) && !in_array($key, $removed, true)) {
                $meta[] = ['key' => $key, 'kind' => $kind, 'title' => '', 'category' => '', 'active' => true];
            }
        }
        $general = '';
        foreach ($defaults as $default) {
            if ($default['category'] !== '') {
                $general = $default['category'];
                break;
            }
        }
        $set = [];
        $entries = [];
        foreach ($meta as $entry) {
            $key = ilLearningPageAssistantChecks::key($entry['key'] ?? null);
            if ($key === '' || isset($entries[$key])) {
                continue;
            }
            $kind = isset(ilLearningPageAssistantChecks::DEFAULTS[$key])
                ? ilLearningPageAssistantChecks::DEFAULTS[$key] : ilLearningPageAssistantChecks::kind($entry['kind'] ?? null);
            $title = trim((string) ($entry['title'] ?? ''));
            $category = trim((string) ($entry['category'] ?? ''));
            $entries[$key] = [
                'key' => $key, 'kind' => $kind,
                'title' => $title !== '' ? $title : ($defaults[$key]['title'] ?? ''),
                'category' => $kind !== 'check' ? '' : ($category !== '' ? $category : (($defaults[$key]['category'] ?? '') ?: $general)),
                'active' => ($entry['active'] ?? true) !== false,
            ];
            $text = $prompt($key);
            $set[ilLearningPageAssistantChecks::promptField($key)] = $text !== '' ? $text : ($defaults[$key]['prompt'] ?? '');
        }
        $set['page_checks'] = self::json(array_values($entries));
        $set['page_checks_removed'] = self::json(array_values(array_diff(array_keys(ilLearningPageAssistantChecks::DEFAULTS), array_keys($entries))));
        return $set;
    }

    /** @return array<string, string> the settings of the plugin (module "xlpa", or "schab" of the first versions) */
    private static function oldSettings(ilDBInterface $db): array
    {
        $settings = [];
        foreach ([ilLearningPageAssistantPlugin::ID, ilLearningPageAssistantPlugin::LEGACY_ID] as $module) {
            $result = $db->query('SELECT keyword, value FROM settings WHERE module = ' . $db->quote($module, 'text'));
            while ($row = $db->fetchAssoc($result)) {
                $settings[(string) $row['keyword']] = (string) $row['value'];
            }
            if ($settings) {
                break;
            }
        }
        return $settings;
    }

    /** The source language: the system language of ILIAS, otherwise German. */
    private static function sourceLanguage(ilDBInterface $db): string
    {
        $row = $db->fetchAssoc($db->query("SELECT value FROM settings WHERE module = 'common' AND keyword = 'language'"));
        $language = (string) preg_replace('/[^a-z_]/', '', strtolower((string) ($row['value'] ?? '')));
        return $language !== '' ? $language : 'de';
    }

    private static function insert(ilDBInterface $db, string $language, string $keyword, string $value, string $status, string $sourceHash): void
    {
        $db->replace(ilLearningPageAssistantPromptStore::TABLE, [
            'lang' => ['text', $language],
            'keyword' => ['text', $keyword],
        ], [
            'value' => ['clob', ilLearningPageAssistantPlugin::storable($value)],
            'status' => ['text', $status],
            'source_hash' => ['text', $sourceHash],
            'updated' => ['integer', time()],
        ]);
    }

    private static function json(array $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
