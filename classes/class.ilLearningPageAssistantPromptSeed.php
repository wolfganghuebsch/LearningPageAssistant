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

    /**
     * The pattern page dictates the structure (sections, order, headings, box styles); the prompts only say how to
     * treat the content. Their own descriptions of boxes and sections go.
     */
    public const PATTERN_DICTATES = [
        'worksheet_template_scope_prompt' => [
            'de' => [
                ['„Musterseite anwenden“: Gib der Seite den Aufbau der Arbeitsblatt-Musterseite, in der Reihenfolge und mit den Kastenstilen der Musterseite. Lege nur die Abschnitte an, für die das Blatt Inhalt hergibt; ein Abschnitt der Musterseite ohne Inhalt im Blatt (etwa Materialien, Abgabe, Optionaler Transfer, Selbsttest, Hilfe, Selbstlernfragen, Lernkarten, Das kann ich jetzt) entfällt ganz, mit Überschrift. Lege keine leeren Abschnitte und keine Abschnitte mit „…“ an. Übernimm den Inhalt im Wortlaut des Blatts. Kopfkasten (Information): Übernimm alle Angaben des Blatts dazu, etwa Lernziel, Sozialform oder Arbeitsform, Arbeitszeit und Ergebnis, im Wortlaut als Zeilen wie „Sozialform: Einzelarbeit“; fehlen Lernziel, Sozialform oder Ergebnis (das Handlungsergebnis, das am Ende entstehen soll), steht die Zeile mit „…“ als Platzhalter, etwa „Lernziel: …“ oder „Ergebnis: …“. Eine Angabe wie „Lernfeld 5, Lernsituation 4a“ aus dem Blatt steht ebenfalls im Kopfkasten; Lerngruppe, Klasse und Lehrkraft kommen nicht auf die Seite. Handlungssituation: Es gibt sie immer, genau einmal, wie auf der Musterseite in ihrem eigenen Kasten Information unter der Überschrift „Handlungssituation“. Steht im Blatt schon eine Situation, ein Fall oder eine Ausgangslage, kommt dieser Text unverändert in diesen Kasten und nicht ein zweites Mal zu einer Aufgabe. Hat das Blatt keine, schreibe eine kurze, realistische Handlungssituation, die zu den Aufgaben und zum Zielniveau passt: Sie versetzt die Lernenden in eine Situation aus ihrem Beruf oder ihrer Lebenswelt, benennt den Rahmen (etwa Ausbildungsbetrieb, Modellunternehmen, Einrichtung oder Fall), wirft die zentrale Aufgaben-, Frage- bzw. Problemstellung auf, die die Aufgaben des Blatts bearbeiten, berücksichtigt nach Möglichkeit eine soziale Interaktion (etwa ein Kunden- oder Beratungsgespräch) und lässt erkennen, welches Handlungsergebnis entstehen soll. Sie erfindet keine Fakten, Zahlen oder Materialien. Eine zitierte E-Mail oder ein Brief in der Situation steht dazwischen in einem eigenen Kasten Citation, Zeile für Zeile (jede Kopfzeile, Anrede, jeder Absatz, Gruß, Name als eigene Zeile); der Text danach steht wieder im Kasten Information. Darunter folgt wie auf der Musterseite eine kurze Überleitung im Kasten Block. Arbeitsauftrag: Jede Aufgabe des Blatts behält ihre Überschrift (etwa „Before you watch“, „While you watch“) und steht als eigene Aufgabe: ihre Überschrift als Überschrift, darunter ihr eigener Kasten Interaction mit Arbeitsauftrag und Teilaufgaben. Jede Aufgabe steht genau einmal; schreibe nie mehrere Aufgaben in einen gemeinsamen Kasten, und lass keine Aufgabenüberschrift weg. Ein Bild-Arbeitsblatt (vor allem ein großes Bild mit einigen Fragen dazu) bleibt in dieser Form: Das Bild ist die Handlungssituation und steht unverändert oben, ohne zusätzlichen Situationstext; die Quellenangabe bleibt direkt darunter; die Fragen stehen in ihrer Reihenfolge darunter, jede genau einmal in ihrem eigenen Kasten Interaction. Außer der Handlungssituation erfinde keine Inhalte.',
                    '„Musterseite anwenden“: Gib der Seite den Aufbau der Musterseite: ihre Abschnitte in ihrer Reihenfolge, mit ihren Überschriften und Kastenstilen. Übernimm den Inhalt im Wortlaut des Blatts. Kopfkasten und Handlungssituation der Musterseite stehen immer da. Eine Angabe des Kopfkastens, die das Blatt nicht hergibt, steht mit „…“ als Platzhalter. Steht im Blatt schon eine Situation, ein Fall oder eine Ausgangslage, kommt dieser Text unverändert in die Handlungssituation und nicht ein zweites Mal zu einer Aufgabe. Hat das Blatt keine, schreibe eine kurze, realistische Handlungssituation, die zu den Aufgaben und zum Zielniveau passt: Sie versetzt die Lernenden in eine Situation aus ihrem Beruf oder ihrer Lebenswelt, benennt den Rahmen (etwa Ausbildungsbetrieb, Modellunternehmen, Einrichtung oder Fall), wirft die zentrale Aufgaben-, Frage- bzw. Problemstellung auf, die die Aufgaben des Blatts bearbeiten, berücksichtigt nach Möglichkeit eine soziale Interaktion (etwa ein Kunden- oder Beratungsgespräch) und lässt erkennen, welches Handlungsergebnis entstehen soll. Sie erfindet keine Fakten, Zahlen oder Materialien. Ein anderer Abschnitt der Musterseite, für den das Blatt keinen Inhalt hat, entfällt mit Überschrift. Jede Aufgabe des Blatts steht genau einmal und behält ihre Überschrift und ihre Teilaufgaben. Ein Bild-Arbeitsblatt (vor allem ein großes Bild mit einigen Fragen dazu) behält diese Form: Das Bild ist die Handlungssituation und steht unverändert oben, die Quellenangabe direkt darunter, die Fragen in ihrer Reihenfolge. Außer der Handlungssituation erfinde keine Inhalte.'],
            ],
            'en' => [
                ['"Apply pattern page": give the page the structure of the worksheet pattern page, in the order and with the box styles of the pattern page. Create only the sections for which the sheet provides content; a section of the pattern page without content in the sheet (such as materials, submission, optional transfer, self-test, help, self-study questions, flashcards, what I can do now) is left out completely, heading included. Create no empty sections and no sections holding "…". Take over the content in the wording of the sheet. Head box (Information): take over every detail the sheet gives, such as objective, social form or working arrangement, working time and result, in its wording as lines such as "Social form: individual work"; if the objective, the social form or the result (the result of the action that is to come out at the end) is missing, the line stands with "…" as a placeholder, such as "Learning objective: …" or "Result: …". A note such as "Lernfeld 5, Lernsituation 4a" from the sheet also stands in the head box; learning group, class and teacher do not go on the page. Situation: there always is one, exactly once, as on the pattern page in its own box Information below the heading "Handlungssituation". If the sheet already has a situation, a case or an initial scenario, this text goes unchanged into this box and not a second time to a task. If the sheet has none, write a short, realistic situation that fits the tasks and the target level: it puts the learners into a situation from their occupation or everyday life, names the setting (such as the training company, a model company, an institution or a case), raises the central task, question or problem that the tasks of the sheet work on, includes a social interaction where possible (such as a customer or advisory conversation) and makes clear which result of the action is to come out of it. It invents no facts, figures or materials. A quoted e-mail or letter in the situation stands in between in a box Citation of its own, line by line (every header line, salutation, every paragraph, closing, name on a line of its own); the text after it stands in the box Information again. Below it follows, as on the pattern page, a short transition in the box Block. Work order: every task of the sheet keeps its heading (such as "Before you watch", "While you watch") and stands as a task of its own: its heading as a heading, below it its own box Interaction with the instruction and the parts of the task. Every task stands exactly once; never write several tasks into one shared box, and never leave out a task heading. A picture worksheet (mainly one large picture with a few questions on it) keeps this form: the picture is the situation and stands unchanged at the top, without additional situation text; the source stays directly below it; the questions stand below in their order, each exactly once in its own box Interaction. Apart from the situation, do not invent content.',
                    '"Apply pattern page": give the page the structure of the pattern page: its sections in their order, with their headings and box styles. Take over the content in the wording of the sheet. The head box and the situation of the pattern page always stand there. A detail of the head box that the sheet does not give stands with "…" as a placeholder. If the sheet already has a situation, a case or an initial scenario, this text goes unchanged into the situation and not a second time to a task. If the sheet has none, write a short, realistic situation that fits the tasks and the target level: it puts the learners into a situation from their occupation or everyday life, names the setting (such as the training company, a model company, an institution or a case), raises the central task, question or problem that the tasks of the sheet work on, includes a social interaction where possible (such as a customer or advisory conversation) and makes clear which result of the action is to come out of it. It invents no facts, figures or materials. Any other section of the pattern page for which the sheet has no content is left out, heading included. Every task of the sheet stands exactly once and keeps its heading and its parts. A picture worksheet (mainly one large picture with a few questions on it) keeps this form: the picture is the situation and stands unchanged at the top, the source directly below it, the questions in their order. Apart from the situation, do not invent content.'],
            ],
        ],
        'worksheet_pattern_school_prompt' => [
            'de' => [
                ['Überarbeite gezielt die Gliederung dieses Arbeitsblatts anhand der aktiven Musterseite. Verwende außer den Teilen, die nach den Regeln für „Musterseite anwenden“ immer dastehen, nur Abschnitte, die im Ausgangsmaterial eine Funktion haben: vorhandene Handlungssituation oder Einstieg, Arbeitsauftrag mit Teilaufgaben, zugehörige Materialien und vorhandene Angaben zur Abgabe oder zum erwarteten Ergebnis. Ordne vorhandene Elemente dazu sinnvoll um und erhalte die Reihenfolge der Teilaufgaben und die Zuordnung von Quellen, Bildern, Beschriftungen und Tabellen. Stelle eine vorhandene Handlungssituation in einen Informationsblock und fasse jeden Arbeitsauftrag mit seinen Teilaufgaben im Aufgabenblock zusammen. Gliedere Materialien mit Überschriften, verwende Zitatblöcke für zusammengehörige Quellenaussagen und nutze Datentabellen mit Kopfzeilen. Gestalte vorhandene Überleitungen im Stil Block. Erhalte Formeln, fachliche Aussagen und Lösungen. Ergänze keine neuen Lernziele, Aufgaben, Materialien, Tests, Lernkarten oder Kann-Listen und übernimm keine Inhalte aus der Musterseite. Sichtbares Ergebnis: Lege die Gliederung in der Reihenfolge des ausgegebenen blocks-Arrays fest. Verwende den Seitentitel einmal. Entferne sinngleiche Überschriften, auch wenn Wörter, Satzzeichen oder Wortfolge abweichen. Sammle verstreute Absätze zu Ausgangslage, beteiligten Personen und beruflichem Anlass direkt am Anfang unter genau einer Zwischenüberschrift „Handlungssituation“. Gib diese Absätze unmittelbar nacheinander als text-Blöcke mit style Information aus, damit ein gemeinsamer Kasten entsteht. Verwende keep für unveränderte Datentabellen, Bilder und andere geschützte Elemente und setze sie an ihrer passenden Position ein. Platziere Arbeitsaufträge sichtbar vor dem Material, auf das sie verweisen, sofern die Vorlage das zulässt. Einleitung und zugehörige Zitate bleiben zusammen. Wenn die Gliederung noch ungeordnet ist, reichen Wortlautkorrekturen und umbenannte Überschriften nicht aus. Kopfkasten und Handlungssituation gestaltest du nach den Regeln für „Musterseite anwenden“; danach kommt der Abschnitt „Arbeitsauftrag“, sofern möglich vor dem Material. Bündele die vorhandene berufliche Ausgangslage als Information und formuliere vorhandene Aufgaben als eindeutige Handlungsanweisung mit Materialbezug und erkennbarem Ergebnis, ohne eine neue fachliche Anforderung einzuführen. Ein Hinweis oder eine Materialüberschrift ersetzt keinen Arbeitsauftrag. Fehlt eine Aufgabe in der Vorlage, setze unter der Überschrift „Arbeitsauftrag“ einen Aufgabenblock mit „…“.',
                    'Gliedere dieses Arbeitsblatt nach der Musterseite und ordne vorhandene Elemente dorthin um, wo die Musterseite sie vorsieht. Erhalte die Reihenfolge der Teilaufgaben und die Zuordnung von Quellen, Bildern, Beschriftungen und Tabellen; unveränderte Tabellen, Bilder und andere geschützte Elemente übernimmst du mit keep. Erhalte Formeln, fachliche Aussagen und Lösungen. Ergänze keine neuen Lernziele, Aufgaben, Materialien, Tests, Lernkarten oder Kann-Listen und übernimm keine Inhalte aus der Musterseite. Verwende den Seitentitel einmal und entferne sinngleiche Überschriften, auch wenn Wörter, Satzzeichen oder Wortfolge abweichen. Wenn die Gliederung ungeordnet ist, reichen Wortlautkorrekturen und umbenannte Überschriften nicht aus.'],
            ],
            'en' => [
                ['Restructure this worksheet using the enabled sample page. Apart from the parts that the rules for "Apply pattern page" always require, use only sections supported by the source: an existing scenario or introduction, tasks and their subtasks, related materials, and any existing submission or expected outcome. Reorder existing elements as needed while preserving the order of subtasks and the connection between sources, images, captions, and tables. Use an Information block for an existing scenario and one Interaction block per task with its subtasks. Use section headings for materials, Citation blocks for related quotations, and data tables with headers. Style existing transitions as Block. Preserve formulas, subject content, and solutions. Add no objectives, tasks, materials, tests, flashcards, or self-assessment lists. Use the sample page only as a design reference. Make the restructuring visible in the order of the output blocks array. Use the page title once and remove headings that repeat the same idea in different words or punctuation. Consolidate paragraphs about the initial situation, people, and purpose at the start under one Scenario heading. Output those paragraphs consecutively as text blocks with style Information so that they form one box. Use keep for intact tables, images, and other protected elements in their appropriate positions. Show tasks before their referenced materials where the source permits. Keep introductions with their quotations. If the structure is disordered, wording changes and renamed headings alone are insufficient. Design the head box and the scenario by the rules for "Apply pattern page"; the Task section follows, before the materials where possible. Group the existing professional situation in an Information box. Make existing tasks actionable by identifying what to do, the relevant source, and the expected output without adding requirements. A hint or material heading is insufficient. If a task is missing, add an Interaction block with an ellipsis below the Task heading.',
                    'Structure this worksheet by the pattern page and move existing elements to where the pattern page places them. Preserve the order of subtasks and the connection between sources, images, captions and tables; take over intact tables, images and other protected elements with keep. Preserve formulas, subject content and solutions. Add no objectives, tasks, materials, tests, flashcards or self-assessment lists, and take no content from the pattern page. Use the page title once and remove headings that repeat the same idea in different words or punctuation. If the structure is disordered, wording changes and renamed headings alone are insufficient.'],
            ],
        ],
        'page_form_rules_prompt' => [
            'de' => [
                ['Sie stehen wie auf der Musterseite in ihrem eigenen Kasten Information, nicht in einem Aufgabenkasten; eine kurze Überleitung danach steht im Kasten Block. ',
                    ''],
                ['3. Kopfkasten: Lernziel, Sozialform, Arbeitszeit und Ergebnis aus dem Original bleiben im Kopfkasten Information stehen. Angaben zu Lernfeld und Lernsituation stehen ausgeschrieben im Kopfkasten,',
                    '3. Kopfkasten: Angaben aus dem Original wie Lernziel, Sozialform, Arbeitszeit und Ergebnis bleiben im Kopfkasten stehen. Angaben zu Lernfeld und Lernsituation stehen ausgeschrieben im Kopfkasten,'],
                ['4. Aufgaben: Jede Aufgabe hat eine Überschrift und ihren eigenen Kasten Interaction; die Aufgaben einer Liste stehen alle gleich.',
                    '4. Aufgaben: Alle Aufgaben einer Seite sind gleich aufgebaut, so wie auf der Musterseite.'],
            ],
            'en' => [
                ['As on the pattern page they stand in their own box Information, not in a task box; a short transition after them stands in the box Block. ',
                    ''],
                ['3. Head box: objective, social form, working time and result from the original stay in the head box Information.',
                    '3. Head box: details from the original such as objective, social form, working time and result stay in the head box.'],
                ['4. Tasks: every task has a heading and its own box Interaction; the tasks of a list all stand alike.',
                    '4. Tasks: all tasks of a page are built alike, as on the pattern page.'],
            ],
        ],
        'polish_consistency_prompt' => [
            'de' => [
                ['1. Aufgaben erkennen: Eine Zeile wie „1 Before you watch“, „2 While you watch“ oder „Aufgabe 3: …“ ist die Überschrift einer Aufgabe. Jede Aufgabe steht als eigene Aufgabe da: ihre Überschrift als Überschrift, darunter ihr eigener Aufgabenkasten mit Arbeitsauftrag und Teilaufgaben. Mehrere Aufgaben stehen nie als Fließtext in einem gemeinsamen Kasten. 2. Gleiche Muster gleich: Alle Aufgabenüberschriften haben dieselbe Ebene und Form, alle Aufgaben denselben Kasten, alle Teilaufgaben dieselbe Kennzeichnung.',
                    '1. Aufgaben erkennen: Eine Zeile wie „1 Before you watch“, „2 While you watch“ oder „Aufgabe 3: …“ ist die Überschrift einer Aufgabe; sie steht nie als Textzeile in einem Kasten. 2. Gleiche Teile gleich: Alle Aufgaben, Teilaufgaben und Materialien haben dieselbe Form, so wie auf der Musterseite.'],
            ],
            'en' => [
                ['1. Recognise tasks: a line such as "1 Before you watch", "2 While you watch" or "Task 3: …" is the heading of a task. Every task stands as a task of its own: its heading as a heading, below it its own task box with the instruction and the parts of the task. Several tasks never stand as running text in one shared box. 2. Same patterns alike: all task headings have the same level and form, all tasks the same box, all parts of tasks the same labels.',
                    '1. Recognise tasks: a line such as "1 Before you watch", "2 While you watch" or "Task 3: …" is the heading of a task; it never stands as a line of text in a box. 2. Same parts alike: all tasks, parts of tasks and materials have the same form, as on the pattern page.'],
            ],
        ],
        'page_guidelines_prompt' => [
            'de' => [
                [' Fasse jeden Arbeitsauftrag mit seinen Teilaufgaben in einem Aufgabenblock zusammen.',
                    ''],
            ],
            'en' => [
                [' Combine each instruction and its subtasks in one task block.',
                    ''],
            ],
        ],
    ];

    /** Motivating boxes follow the target level; how, says the central prompt of the levels, not each prompt. */
    public const MOTIVATION_BY_LEVEL = [
        'didactic_level_prompt' => [
            'de' => [
                ['gestufte Hilfen, Überleitungen, Einstieg, Selbsttests und Quizfragen,',
                    'gestufte Hilfen, Überleitungen, Einstieg, motivierende Kästen, Selbsttests und Quizfragen,'],
                ['Zusatzaufgaben bleiben nah an der Aufgabe.',
                    'Zusatzaufgaben bleiben nah an der Aufgabe. Motivierende Kästen sind kurz, warm und konkret, ein Gedanke in einfachen Wörtern (etwa „Geschafft! Sie können jetzt die drei Aggregatzustände nennen.“).'],
                ['Selbsttests verbinden Wissen und Anwendung.',
                    'Selbsttests verbinden Wissen und Anwendung. Motivierende Kästen sind sachlich-ermutigend und knüpfen an den Beruf an (etwa „Damit können Sie im Betrieb begründen, warum …“).'],
                ['Glossar und Lernkarten setzen Fachsprache voraus.',
                    'Glossar und Lernkarten setzen Fachsprache voraus. Motivierende Kästen sind knapp und sachlich oder entfallen.'],
            ],
            'en' => [
                ['graduated hints, transitions, introductions, self-tests and quiz questions,',
                    'graduated hints, transitions, introductions, motivating boxes, self-tests and quiz questions,'],
                ['additional tasks stay closely related to the original task.',
                    'additional tasks stay closely related to the original task. Motivating boxes are short, warm and concrete, one thought in simple words (for example “Done! You can now name the three states of matter.”).'],
                ['self-tests combine knowledge and application.',
                    'self-tests combine knowledge and application. Motivating boxes are factual and encouraging and link to the job (for example “With this you can explain at work why …”).'],
                ['the glossary and flashcards presuppose subject-specific terminology.',
                    'the glossary and flashcards presuppose subject-specific terminology. Motivating boxes are brief and factual or are left out.'],
            ],
        ],
        'learner_motivation_prompt' => [
            'de' => [
                ['Richte den Ton nach dem Zielniveau: bei jüngeren Lernenden spielerisch, bei Jugendlichen und Erwachsenen sachlich-ermutigend, nie kindlich.',
                    'Sprache und Ton richten sich nach dem Zielniveau.'],
            ],
            'en' => [
                ['Set the tone by the target level: playful for younger learners, factual and encouraging for adolescents and adults, never childish.',
                    'Language and tone follow the target level.'],
            ],
        ],
    ];

    /**
     * Rule A: the most prominent line of the head is the title; a line such as "Thema: …" is head information, never the
     * title. The field title follows the title. German only: the English set is translated from the German one.
     */
    public const TITLE_RULE = [
        'pdf_page_plan_prompt' => [
            'de' => [['der Untertitel heading level 2.',
                'der Untertitel heading level 2. Der Titel ist die auffälligste Zeile im Kopf, meist in der größten oder fettesten Schrift, auch wenn sie einen Doppelpunkt enthält (etwa „Übung 1: Mängelarten“). Steht im Kopf eine weniger auffällige Zeile, die mit einer Angabe und Doppelpunkt beginnt, etwa „Thema: …“, ist sie Kopfinformation: ein paragraph mit role head und box Information. Hat das Blatt keine andere auffällige Zeile, ist der Text nach dem Doppelpunkt der Titel.'],
                ['title ist das Thema des Blatts, wie es auf dem Blatt steht.',
                'title ist der Titel des Blatts, also die auffälligste Zeile im Kopf.']],
        ],
    ];

    /** The import may leave out pictures that drop out by the rules (a logo) and names them in "entfallen". */
    public const IMPORT_DROPS_LOGOS = [
        'import_response_format_prompt' => [
            'de' => [['Übernimm jeden vorhandenen bildverweis genau einmal als imageIds-Liste am inhaltlich passenden Block.',
                'Übernimm jeden vorhandenen Bildverweis genau einmal als imageIds-Liste am inhaltlich passenden Block. Bilder, die nach den Regeln entfallen (etwa ein Logo im Kopf des Blatts), lässt du weg und nennst ihre IDs in "entfallen":["bild-1"].']],
            'en' => [['Include each existing image reference exactly once as an imageIds list on the block that fits the content.',
                'Include each existing image reference exactly once as an imageIds list on the block that fits the content. Images that drop out under the rules (such as a logo in the header of the sheet) you leave out and name their IDs in "entfallen":["image-1"].']],
        ],
    ];

    /**
     * Rule C (P-9): the page plan marks drawings without a picture of the PDF as regions "figure" with their page and
     * frame; the plugin cuts them out of the rendered page. Decoration stays out. German only: the English set is
     * translated from the German one.
     */
    public const FIGURE_REGIONS = [
        'pdf_page_plan_prompt' => [
            'de' => [['image (ein Bild der Datei, entries enthält seine Bild-ID), ',
                'image (ein Bild der Datei, entries enthält seine Bild-ID), figure (eine Zeichnung, Skizze, ein Diagramm oder Schaubild, das auf der Seite zu sehen ist, aber keine Bild-ID hat, weil die Datei es aus Linien und Formen zeichnet; page nennt die Seite, frame den Rahmen um die ganze Zeichnung in Prozent der Seite als [x, y, Breite, Höhe] wie bei den Stücken; entries enthält die IDs der Beschriftungen, die in der Zeichnung stehen und nur mit ihr Sinn ergeben), '],
                ['Felder für level, note_for, rows und entries, die nicht passen: 0, -1, leere Listen.',
                'Felder für level, note_for, rows und entries, die nicht passen: 0, -1, leere Listen; page und frame außerhalb von figure: 0 und eine leere Liste.'],
                ['oder in skip, wenn es Logo oder Schmuck ist.',
                'oder in skip, wenn es Logo oder Schmuck ist. Eine figure steht wie ein Bild bei dem Text oder der Aufgabe, zu der sie gehört. Linien von Tabellen, Kästen, Rahmen und Antwortzeilen sind keine figure. Eine Zeichnung, die nur schmückt und nichts zum Inhalt beiträgt, ist skip, wie ein Zierbild.']],
        ],
    ];

    /** "Feinschliff" looks at clean boxes, text remnants of the paper and language; box functions are the pattern's. */
    public const POLISH_REMNANTS = [
        'polish_prompt' => [
            'de' => [['Feinschliff: Die Seite wurde schon überarbeitet. Suche trotzdem gründlich nach allem, was sie noch besser, klarer und einheitlicher macht, und setze es um, statt die Seite für fertig zu erklären. Achte besonders auf eine einheitliche Gestaltung: Jede Aufgabe steht mit allen Teilaufgaben (a), b), c) …), dem zugehörigen Material (z. B. Zahlen- oder Wortlisten) und ihrem Tipp zusammen in einem Aufgabenkasten; gleichartige Teile sind überall gleich gestaltet; Tipps beginnen einheitlich mit „Tipp:“. Nutze die Kästen gezielt nach ihrer Funktion, damit die Seite übersichtlich und farbig gegliedert ist: eine zentrale Regel als Merksatz, ein typischer Fehler als Achtung, ein vorgerechnetes Beispiel als Beispiel, eine kurze Sicherung am Abschnittsende als Bestätigung, Hintergrundwissen als Exkurs – aber nur, wo der Inhalt das hergibt, nicht jeden Absatz. Ein Merksatz darf keine Lösung einer Aufgabe dieser Seite vorwegnehmen. Achte außerdem auf klare, eindeutige Arbeitsaufträge, saubere Übergänge zwischen den Abschnitten, eine sinnvolle Reihenfolge, gut lesbare Sätze passend zum Zielniveau und korrekte Rechtschreibung. Erhalte Fachinhalt, Aufgaben, Lösungen und vorhandene Bausteine; füge keinen Baustein doppelt ein und lösche nichts Inhaltliches.',
                'Feinschliff: Die Seite wurde schon überarbeitet. Prüfe sie wie eine Lehrkraft, die sie vor der Freigabe ein letztes Mal ansieht, und setze jede Verbesserung um, statt die Seite für fertig zu erklären. 1. Saubere Kästen: Kein Kasten ist leer oder enthält nur eine Bezeichnung ohne Inhalt. Mehrere Angaben in einem Kasten stehen jeweils auf einer eigenen Zeile, nicht mit Schrägstrichen zu einer Zeile verbunden. Folgen zwei Kästen derselben Art mit zusammengehörigem Inhalt aufeinander, werden sie einer. Gleiche Bezeichnungen sind überall gleich geschrieben, etwa „Tipp:“ oder „M1“. 2. Störende Textreste: Entferne, was beim Übertragen vom Papier übrig geblieben ist und für Lernende keinen Sinn ergibt: einzelne Zahlen oder Buchstaben ohne Zusammenhang, abgerissene Zeilenreste, doppelt vorkommende Zeilen und Bezeichnungen ohne Inhalt. 3. Sprache: klare, eindeutige Arbeitsaufträge, gut lesbare Sätze passend zum Zielniveau, korrekte Rechtschreibung und Zeichensetzung, saubere Übergänge zwischen den Abschnitten. Erhalte Fachinhalt, Aufgaben, Lösungen und vorhandene Bausteine; füge keinen Baustein doppelt ein und lösche nichts Inhaltliches.']],
            'en' => [['Polish: The page has already been revised. Nevertheless, search thoroughly for anything that could make it even better, clearer, and more consistent, and implement those improvements instead of declaring the page finished. Pay particular attention to a consistent design: Each task, including all subtasks (a), b), c) …), the associated material (e.g. lists of numbers or words), and its hint, should appear together in one task box; similar elements should be designed consistently throughout; hints should always begin with “Hint:”. Use the boxes purposefully according to their function so that the page is clearly structured and visually organized with color: a central rule as a Mnemonic, a typical mistake as an Attention, a worked example as an Example, a brief review at the end of a section as a Confirmation, and background information as an Excursus—but only where the content warrants it, not for every paragraph. A Mnemonic must not give away the solution to a task on this page. Also ensure clear, unambiguous instructions, smooth transitions between sections, a sensible order, easily readable sentences appropriate to the target level, and correct spelling. Preserve the subject matter, tasks, solutions, and existing elements; do not add any element twice or delete anything substantive.',
                'Polish: The page has already been revised. Check it like a teacher looking at it one last time before releasing it, and implement every improvement instead of declaring the page finished. 1. Clean boxes: No box is empty or holds only a label without content. Several details in one box each stand on a line of their own, not joined with slashes into one line. Two consecutive boxes of the same kind with related content become one. The same labels are written the same way everywhere, such as “Hint:” or “M1”. 2. Disturbing text remnants: Remove what was left over from the paper and makes no sense to learners: single numbers or letters without context, torn-off remnants of lines, lines that occur twice, and labels without content. 3. Language: clear, unambiguous instructions, easily readable sentences appropriate to the target level, correct spelling and punctuation, smooth transitions between sections. Preserve the subject matter, tasks, solutions, and existing elements; do not add any element twice or delete anything substantive.']],
        ],
    ];

    /** The pattern outline puts the paragraphs of an element on indented lines of their own (no " / " to copy). */
    public const OUTLINE_LINES = [
        'sample_page_application_prompt' => [
            'de' => [['Jede Zeile beschreibt ein Element, eckige Klammern nennen Blocktyp oder Form.', 'Jede Zeile beschreibt ein Element, eckige Klammern nennen Blocktyp oder Form. Eingerückte Zeilen darunter sind weitere Absätze desselben Elements; gestalte sie auch auf der Seite als eigene Zeilen, nicht mit Schrägstrichen in einer Zeile.']],
            'en' => [['Each line describes an element; square brackets specify the block type or form.', 'Each line describes an element; square brackets specify the block type or form. Indented lines below it are further paragraphs of the same element; put them on lines of their own on the page as well, not joined with slashes in one line.']],
        ],
    ];

    /**
     * The import keeps learning field and situation; the head box and situation stand only where the pattern page has
     * them; the design follows the pattern page, its order only "Musterseite anwenden"; the box details of the page
     * plans give way to the pattern page.
     */
    public const PATTERN_FIRST = [
        'import_design_prompt' => [
            'de' => [
                ['organisatorische Angaben wie Fach, Klasse, Lernfeld, Datum oder Name sowie Logos entfallen.',
                    'organisatorische Angaben wie Fach, Klasse, Datum oder Name sowie Logos entfallen; Lernfeld und Lernsituation bleiben.'],
            ],
            'en' => [
                ['omit organizational information such as subject, class, learning field, date, or name, as well as logos.',
                    'omit organizational information such as subject, class, date, or name, as well as logos; the learning field and learning situation stay.'],
            ],
        ],
        'worksheet_template_scope_prompt' => [
            'de' => [
                ['Kopfkasten und Handlungssituation der Musterseite stehen immer da.',
                    'Hat die Musterseite einen Kopfkasten und eine Handlungssituation, stehen sie immer da.'],
                ['Hat das Blatt keine, schreibe eine kurze,',
                    'Hat das Blatt keine Handlungssituation, die Musterseite aber eine, schreibe eine kurze,'],
            ],
            'en' => [
                ['The head box and the situation of the pattern page always stand there.',
                    'If the pattern page has a head box and a situation, they always stand there.'],
                ['If the sheet has none, write a short,',
                    'If the sheet has no situation but the pattern page has one, write a short,'],
            ],
        ],
        'sample_page_application_prompt' => [
            'de' => [
                ['Nutze die folgende Musterseite als Vorbild für die Gestaltung. Jede Zeile beschreibt ein Element, eckige Klammern nennen Blocktyp oder Form. Gestalte den vorhandenen Inhalt der aktuellen Seite mit geeigneten Elementen aus der Vorlage. Testfragen, Lernkarten, Akkordeons, Codeblöcke und Kann-Listen sind optionale Beispiele, keine Pflichtabschnitte. Wenn solche Elemente in der aktuellen Seite fehlen, füge sie nur auf ausdrücklichen Auftrag hinzu. Übernimm weder den Inhalt der Musterseite noch eine feste Abfolge ihrer Abschnitte. Alle Überschriften und Untertitel der aktuellen Seite bleiben erhalten.',
                    'Nutze die folgende Musterseite als Vorbild für die Gestaltung. Jede Zeile beschreibt ein Element, eckige Klammern nennen Blocktyp oder Form. Gestalte den vorhandenen Inhalt der aktuellen Seite so, wie die Musterseite gleichartige Teile gestaltet: mit ihren Überschriftenebenen, Kastenstilen und Formen. Übernimm nicht den Inhalt der Musterseite. Abschnitte der Musterseite, die in der aktuellen Seite fehlen, fügst du nur auf ausdrücklichen Auftrag hinzu, und ihre Reihenfolge setzt nur „Musterseite anwenden“ um; sonst behält die Seite ihre Reihenfolge. Alle Überschriften und Untertitel der aktuellen Seite bleiben erhalten.'],
            ],
            'en' => [
                ['Use the following sample page as a model for the design. Each line describes an element; square brackets specify the block type or form. Design the existing content of the current page using suitable elements from the template. Test questions, flashcards, accordions, code blocks, and can-do lists are optional examples, not mandatory sections. If such elements are missing from the current page, add them only when explicitly instructed to do so. Do not adopt either the content of the sample page or a fixed sequence of its sections. All headings and subtitles of the current page stay.',
                    'Use the following sample page as a model for the design. Each line describes an element; square brackets specify the block type or form. Design the existing content of the current page the way the sample page designs parts of the same kind: with its heading levels, box styles and forms. Do not adopt the content of the sample page. Sections of the sample page that the current page lacks are added only when explicitly instructed, and only "Apply pattern page" takes over their order; otherwise the page keeps its order. All headings and subtitles of the current page stay.'],
            ],
        ],
        'pdf_page_plan_prompt' => [
            'de' => [
                ['Wähle box nach der Funktion des Textes.',
                    'Wähle box nach der Funktion des Textes. Gestaltet die Musterseite einen solchen Teil mit einem bestimmten Kasten, nimm diesen; die folgenden Kastenangaben und die in den Besonderheiten der Seitenpläne gelten nur, wo die Musterseite nichts vorgibt.'],
            ],
            'en' => [
                ['Choose a native box by function: Information, Mnemonic, Attention, Example, Citation, Block or empty for prose.',
                    'Choose a native box by function: Information, Mnemonic, Attention, Example, Citation, Block or empty for prose. If the pattern page designs such a part with a particular box, take that one; the box details here and in the specifics of the page plans apply only where the pattern page sets nothing.'],
            ],
        ],
    ];

    /**
     * Page plans whose pages are info pages rather than worksheets get the pattern page "Design Infoseite" (general):
     * a stored plan still without a pattern page of its own takes it, in every language.
     *
     * @param array<string, string> $patterns page plan key => pattern page key
     */
    public static function planPatterns(ilDBInterface $db, array $patterns): void
    {
        $source = self::sourceLanguage($db);
        $rows = [];
        $result = $db->query('SELECT lang, value, status, source_hash FROM ' . ilLearningPageAssistantPromptStore::TABLE
            . ' WHERE keyword = ' . $db->quote('page_plans', 'text'));
        while ($row = $db->fetchAssoc($result)) {
            $rows[(string) $row['lang']] = $row;
        }
        $newSource = null;
        foreach ([$source, ...array_diff(array_keys($rows), [$source])] as $language) {
            $row = $rows[$language] ?? null;
            $plans = $row !== null ? json_decode((string) $row['value'], true) : null;
            if (!is_array($plans)) {
                continue;
            }
            $changed = false;
            foreach ($plans as &$plan) {
                $key = is_array($plan) ? (string) ($plan['key'] ?? '') : '';
                if (isset($patterns[$key]) && (string) ($plan['pattern'] ?? '') === '') {
                    $plan['pattern'] = $patterns[$key];
                    $changed = true;
                }
            }
            unset($plan);
            $value = (string) json_encode($plans, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if ($language === $source) {
                $newSource = $changed ? $value : (string) $row['value'];
            }
            if (!$changed) {
                continue;
            }
            $translated = $language !== $source && (string) $row['status'] === ilLearningPageAssistantPromptStore::STATUS_AUTO;
            self::insert($db, $language, 'page_plans', $value, (string) $row['status'],
                $translated && $newSource !== null ? hash('sha256', $newSource) : (string) $row['source_hash']);
        }
    }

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
    /** Takes an element (a prompt, data or chain) out of every chain that holds it. */
    public static function removeFromChains(ilDBInterface $db, string $ref): void
    {
        if (!$db->tableExists(ilLearningPageAssistantChains::TABLE)) {
            return;
        }
        $chains = [];
        $result = $db->query('SELECT chain, pos, type, ref, cond FROM ' . ilLearningPageAssistantChains::TABLE);
        while ($row = $db->fetchAssoc($result)) {
            $chains[(string) $row['chain']][(int) $row['pos']] = ['type' => (string) $row['type'], 'ref' => (string) $row['ref'], 'if' => (string) ($row['cond'] ?? '')];
        }
        foreach ($chains as $chain => $elements) {
            if (!in_array($ref, array_column($elements, 'ref'), true)) {
                continue;
            }
            ksort($elements);
            $db->manipulate('DELETE FROM ' . ilLearningPageAssistantChains::TABLE . ' WHERE chain = ' . $db->quote($chain, 'text'));
            ilLearningPageAssistantChains::insert($db, $chain, array_values(array_filter($elements, static fn(array $element): bool => $element['ref'] !== $ref)));
        }
    }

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
