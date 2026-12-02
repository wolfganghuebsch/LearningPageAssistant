<?php

declare(strict_types=1);

class ilLearningPageImportPlugin extends ilUserInterfaceHookPlugin
{
    /** Plugin ID. Plugin tables start with it (xlpa_…), as is customary for ILIAS plugins. */
    public const ID = 'xlpa';

    /** Provisional ID of earlier versions. Used until ILIAS has registered and updated the plugin under its new ID. */
    public const LEGACY_ID = 'schab';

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

    public const LEARNING_PAGE_GUIDELINES = <<<'PROMPT'
    Passe Sprache, Beispiele und Hilfen an das bestätigte Zielniveau an. Die Schule umfasst Niveaus vom Hauptschulabschluss bis zum Abitur. Nutze Bildungsgang, Jahrgang und Vorwissen. Fehlen Angaben, orientiere dich an Lernzielen, Aufgaben und Fachsprache. Erhalte den fachlichen Anspruch und schreibe in der Sprache der Seite.

    Wähle einen kurzen fachlichen Titel. Nenne bei längeren Seiten früh das Lernziel. Gliedere nach Themen und Lernschritten mit aussagekräftigen Zwischenüberschriften.

    Gliedere Fließtext in kurze Sinnabschnitte. Nutze Listen für Aufzählungen, nummerierte Schritte für Abläufe und Tabellen für Vergleiche. Erkläre neue Fachbegriffe beim ersten Gebrauch. Vermeide allgemeine Einleitungen und Wiederholungen.

    Setze native ILIAS-Blöcke gezielt ein. Aufgabe für einen klaren Arbeitsauftrag mit erkennbarem Ergebnis, Hinweis für eine kurze Erklärung, Merksatz für eine zentrale Regel, Beispiel für einen konkreten Anwendungsfall, Achtung für einen wichtigen Fehler oder eine echte Warnung, Zitat für einen wörtlichen Auszug mit Quelle. Fließtext bleibt Fließtext. Halte Aufgaben sichtbar. Nutze bei Bedarf echte, anfangs geschlossene Akkordeons für vorhandene Lösungen, soweit der Editor das unterstützt.

    Überleitungen zwischen Abschnitten und ein Abschluss am Seitenende stehen jeweils als eigener Textblock im Stil Block; er erscheint sanft grau hinterlegt ohne Rand. Kein anderer Inhalt steht im Stil Block. Jede nummerierte Aufgabe steht in einem eigenen Aufgabenblock; ein zusammenhängendes Material bleibt beisammen.

    Entferne reine Druckelemente wie Kopfzeilen, Schullogos und Namensfelder. Erhalte fachliche Aussagen, Aufgaben, Formeln, Quellen, Tabellen und relevante Bilder samt Beschriftungen.

    Halte Abbildung und Bildunterschrift direkt zusammen. Zeige die Abbildung vor der ersten Aufgabe, die sie auswertet. Ordne Antwortfelder danach an. Prüfe die Reihenfolge aus Lernendensicht.

    Setze auch in Tabellen den gesamten mathematischen Ausdruck in ILIAS-TeX-Tags wie [tex]2^{3}[/tex].

    Halte den Auftragsumfang ein. Prüfe aus Lernendensicht, ob jede Formatierung das Lesen oder Bearbeiten erleichtert. Beschreibe nur tatsächlich vorhandene oder erzeugte Seitenelemente.
    PROMPT;

    public const DEFAULT_PROMPTS = [
        'import_prompt' => 'Übertrage das Material originalgetreu in eine übersichtliche Lernmodulseite. Erhalte Überschriften, Aufgaben, Bilder, Bildunterschriften, Tabellen, Formeln, Quellen und die Reihenfolge. Korrigiere nur Fehler beim Auslesen.',
        'perspective_own_prompt' => 'Sicht der verantwortlichen Lehrkraft: Prüfe Lernziel, Aufgabenstellung und Lernweg. Mache Arbeitsaufträge zu Aufgabenblöcken, setze bei Bedarf Merksätze, Hinweise und Beispiele, halte Abbildungen bei ihrer Bildunterschrift vor der auswertenden Aufgabe und lege vorhandene Lösungen in anfangs geschlossene Akkordeons.',
        'perspective_colleague_prompt' => 'Sicht einer Kollegin oder eines Kollegen, die die Seite zum ersten Mal sieht: Ist der Ablauf ohne Erklärung der Autorin verständlich? Fehlen Übergänge, Begriffsklärungen oder Angaben zu Sozialform und Zeit? Ist die fachliche Darstellung korrekt und angemessen? Verbessere nur, was einer fremden Lehrkraft im Unterricht helfen würde.',
        'perspective_learner_prompt' => 'Sicht der Lernenden auf dem bestätigten Niveau: Verstehe ich, was ich tun soll und in welcher Reihenfolge? Sind Sätze kurz genug, Fachbegriffe erklärt und Aufgaben eindeutig? Finde ich die Abbildung zur Aufgabe? Vereinfache Sprache und Gliederung, ohne den fachlichen Anspruch zu senken.',
        'perspective_block_selftest_prompt' => 'Selbsttest als Akkordeon (Frage → Antwort): Setze hinter jeden größeren Abschnitt einen kurzen Selbsttest mit drei bis fünf Fragen, '
            . 'die genau das prüfen, was dieser Abschnitt vermittelt. Jede Frage ist ein Eintrag im Akkordeon: oben steht die vollständige Frage, aufgeklappt die richtige Antwort und ein Satz Begründung. '
            . 'Mische die Fragetypen passend zum Niveau: offene Kurzfrage; Auswahlfrage mit drei Möglichkeiten a), b), c) direkt in der Frage; Richtig-oder-falsch-Aussage; Lückensatz mit ___. '
            . 'Falsche Antwortmöglichkeiten greifen typische Fehlvorstellungen auf. Es ist eine Selbstkontrolle ohne Punkte. '
            . 'Frage nur nach fachlichem Wissen, das auf der Seite steht, nicht nach Arbeitsaufträgen, und verrate keine Lösungen der Aufgaben der Seite.',
        'perspective_block_quiz_prompt' => 'ILIAS-Selbsttest mit Auswertung: Setze hinter jeden größeren Abschnitt drei bis fünf Fragen, die genau das prüfen, was der Abschnitt vermittelt. '
            . 'Wähle den Fragetyp, der zum Inhalt passt, und mische die Typen: Single Choice mit vier Möglichkeiten, von denen genau eine richtig ist; '
            . 'Multiple Choice nur, wenn wirklich mehrere Aussagen zutreffen, dann steht in der Frage „Mehrere Antworten sind richtig.“; '
            . 'Richtig-oder-falsch-Aussagen als Single Choice mit den Möglichkeiten „richtig“ und „falsch“; Lückentext für Merksätze und Fachbegriffe im Zusammenhang; '
            . 'Zuordnung für Begriffe und Erklärungen oder Ursachen und Folgen; Anordnung für Abläufe, Prozessschritte und zeitliche Reihenfolgen. '
            . 'Falsche Möglichkeiten greifen typische Fehlvorstellungen auf und sind ähnlich lang wie die richtige. '
            . 'Die Rückmeldung bei richtiger Lösung bestätigt kurz, warum; die Rückmeldung bei falscher Lösung sagt, wo auf der Seite die Antwort steht, ohne sie zu verraten. '
            . 'Frage nur nach fachlichem Wissen, das auf der Seite steht, nicht nach Arbeitsaufträgen, und nimm keine Lösung einer Aufgabe der Seite vorweg.',
        'perspective_block_tasks_prompt' => 'Aufgaben der Seite als ILIAS-Fragen: Mache aus Aufgaben, deren Lösung eindeutig ist, Fragen mit automatischer Rückmeldung, '
            . 'damit Lernende ihre Antwort direkt prüfen können: Lückensätze werden Lückentexte, Begriffe und Erklärungen zum Zuordnen werden Zuordnungsfragen, '
            . 'Abläufe zum Ordnen werden Anordnungsfragen, Auswahl- und Richtig-oder-falsch-Aufgaben werden Single oder Multiple Choice. '
            . 'Die Rückmeldung bei falscher Lösung gibt einen Hinweis, wo im Material die Lösung zu finden ist. Offene Aufgaben bleiben, wie sie sind.',
        'perspective_block_imagemap_prompt' => 'Bildfrage: Frage nach etwas, das Lernende im Bild finden oder erkennen sollen und das zum Lernziel der Seite gehört, '
            . 'zum Beispiel ein Bauteil, eine Region, eine Struktur oder ein Merkmal in einem Diagramm. Die richtige Stelle ist im Bild eindeutig; '
            . 'die übrigen Bereiche sind plausible Verwechslungen. Keine Frage, deren Antwort als Beschriftung direkt im Bild steht.',
        'perspective_block_hints_prompt' => 'Gestufte Hilfen: Ergänze zu jeder Aufgabe, bei der Lernende hängen bleiben könnten, direkt dahinter anfangs geschlossene Hilfen. '
            . 'Tipp 1 ist ein Denkanstoß (worauf achten, wo im Material nachsehen), Tipp 2 ein konkreter Hinweis oder der erste Teilschritt. '
            . 'Die vollständige Lösung verrätst du nicht. Kurze Sätze, passend zum Niveau; Aufgaben ohne Bedarf bekommen keine Hilfe.',
        'perspective_block_challenge_prompt' => 'Zusatzaufgabe für Schnelle: Ergänze am Ende der Seite genau eine anspruchsvolle Zusatzaufgabe für Lernende, die schneller fertig sind. '
            . 'Sie liegt eine Stufe über dem bestätigten Niveau und verlangt Transfer, Begründung, Beurteilung oder eine eigene Lösung (Anforderungsbereich III), nicht mehr vom Gleichen. '
            . 'Sie baut auf Material und Aufgaben der Seite auf, ohne deren Lösungen vorwegzunehmen; Wissen über das Material hinaus nur sparsam und mit Quelle. '
            . 'Darunter steht ein kurzer Erwartungshorizont in einer anfangs geschlossenen Klappe.',
        'perspective_block_flashcards_prompt' => 'Lernkarten zum Wiederholen: Erstelle am Ende der Seite sechs bis zehn Lernkarten zu den wichtigsten Begriffen, Zusammenhängen und Regeln der Seite. '
            . 'Vorderseite: immer eine Frage, die zum Nachdenken bringt (etwa „Was passiert, wenn …?“, „Warum …?“, „Wie unterscheiden sich …?“), nie nur ein Begriff; '
            . 'Rückseite: die Antwort in ein bis drei Sätzen, bei Bedarf mit Beispiel. '
            . 'Nur Inhalte, die auf der Seite stehen; nichts doppelt.',
        'perspective_block_glossary_prompt' => 'Glossar: Sammle am Ende der Seite die Fachbegriffe und schwierigen Wörter der Seite in alphabetischer Reihenfolge. '
            . 'Zu jedem Begriff eine Erklärung in einfacher Sprache in ein bis zwei Sätzen, so wie er auf dieser Seite gebraucht wird. '
            . 'Bei niedrigem Niveau auch Wörter der Bildungssprache aufnehmen, bei hohem Niveau nur Fachbegriffe.',
        'perspective_block_starter_prompt' => 'Einstieg: Setze direkt unter die Hauptüberschrift einen kurzen Einstieg, der Vorwissen und Neugier weckt: '
            . 'eine Frage aus dem Alltag oder Beruf der Lernenden, eine überraschende Aussage zum Thema oder eine kurze Situation, zu der sie eine Vermutung notieren. '
            . 'Höchstens drei Sätze, ohne die Inhalte der Seite vorwegzunehmen.',
        'perspective_interactive_prompt' => 'Interaktivität: Ergänze passende Selbsttests mit kurzen Musterantworten, ein Glossar der wichtigsten Fachbegriffe und bei Bedarf Lernkarten zum Wiederholen. Alles in anfangs geschlossenen Akkordeons und auf dem bestätigten Niveau.',
        'level_prompt' => 'Schätze ein, für welche Lerngruppe die Seite gedacht ist. Achte dabei auf: Sprache und Satzbau, Fachbegriffe und ob sie erklärt werden, '
            . 'die Art der Aufgaben (wiedergeben, anwenden, begründen, beurteilen, gestalten), wie selbstständig die Lernenden arbeiten sollen, '
            . 'den Grad der Abstraktion und Formalisierung sowie das vorausgesetzte Vorwissen. Unterscheide den Anspruch des Fachthemas vom sprachlichen Anspruch. '
            . 'Hinweise im Material wie Klassenstufe, Schulform, Abschluss oder Bildungsgang haben Vorrang. Wähle die Niveaustufe, die am besten passt; '
            . 'bei Zweifeln die niedrigere. Begründe in einem Satz mit konkreten Indizien aus der Seite.',
        'learner_chat_prompt' => 'Du unterstützt Lernende bei dieser Lernseite. Gib Denkanstöße und erkläre Begriffe, verrate aber keine vollständigen Lösungen. Antworte kurz, freundlich und auf dem Niveau der Seite.',
    ];

    /** Suggested target levels with a prompt each; the administration can change, add and remove them. */
    public const DEFAULT_LEVELS = [
        ['ohne Hauptschulabschluss', 'Lernende ohne Hauptschulabschluss, oft mit Lücken beim Lesen, Schreiben und Rechnen, teils mit Deutsch als Zweitsprache. '
            . 'Schreibe in einfacher Sprache: kurze Hauptsätze, ein Gedanke pro Satz, bekannte Wörter. Fachbegriffe nur, wenn sie gebraucht werden, und sofort mit Beispiel erklären. '
            . 'Kleine Schritte, pro Aufgabe ein klarer Arbeitsauftrag, Beispiele aus Alltag und Beruf, Hilfen und Musterlösungen zum Vergleichen. '
            . 'Operatoren vor allem: nennen, beschreiben, zuordnen, ausfüllen.'],
        ['mit Hauptschulabschluss', 'Lernende mit Hauptschulabschluss (Sekundarstufe I, Klasse 9). Klare, kurze Sätze; Fachbegriffe einführen und erklären. '
            . 'Aufgaben schrittweise mit einem Beispiel vorweg, Anwendung auf praktische und berufliche Situationen. '
            . 'Operatoren: nennen, beschreiben, berechnen, anwenden; einfache Begründungen mit Satzanfängen unterstützen.'],
        ['mit Realschulabschluss', 'Lernende mit Mittlerem Schulabschluss (Sekundarstufe I, Klasse 10). Sachliche Standardsprache; Fachbegriffe korrekt verwenden und beim ersten Auftreten erklären. '
            . 'Aufgaben verbinden Wissen und Anwendung, auch mehrschrittig; Erklärungen und Vergleiche selbst formulieren lassen. '
            . 'Operatoren: erläutern, berechnen, vergleichen, begründen. Hilfen gestuft anbieten, zum Beispiel in Akkordeons.'],
        ['Gymnasium Klasse 11', 'Einführungsphase der gymnasialen Oberstufe oder des beruflichen Gymnasiums. Fachsprache systematisch aufbauen; Texte dürfen länger und dichter sein. '
            . 'Aufgaben fordern Transfer und Begründung, erste formale Darstellungen und Herleitungen. '
            . 'Operatoren aller Anforderungsbereiche, Schwerpunkt Anforderungsbereich II. Selbstständiges Arbeiten mit Material anleiten.'],
        ['Gymnasium Klasse 12', 'Qualifikationsphase, erstes Jahr. Fachsprache und formale Schreibweisen werden vorausgesetzt; Abstraktion und Modellbildung gehören dazu. '
            . 'Aufgaben in allen drei Anforderungsbereichen mit deutlichem Anteil an Analyse, Begründung und Beurteilung. Hilfen sparsam, eher als aufklappbare Hinweise.'],
        ['Gymnasium Klasse 13', 'Abiturjahrgang. Anspruch wie in Abiturprüfungen: komplexe, offene Aufgaben, vernetztes Wissen, Schwerpunkt auf den Anforderungsbereichen II und III '
            . '(analysieren, beurteilen, entwickeln, diskutieren). Präzise Fachsprache, knappe Erklärungen, eigenständiges Problemlösen; Hinweise nur aufklappbar.'],
        ['Studierende', 'Studierende an Hochschulen. Wissenschaftliche Fachsprache und formale Darstellung; Definitionen und Begründungen exakt. '
            . 'Aufgaben verlangen Herleitung, Analyse und kritische Auseinandersetzung, gern mit Verweisen auf weiterführende Quellen. Keine kleinschrittige Anleitung.'],
        ['mit Studienabschluss', 'Fachleute mit Studienabschluss, etwa in Fort- und Weiterbildung. Grundlagen voraussetzen und nur knapp auffrischen. '
            . 'Schwerpunkt auf Vertiefung, Praxisbezug, Fallanalysen und Entscheidungen. Dichte, präzise Sprache; die Zeit der Lernenden respektieren.'],
        ['mit Berufsausbildung', 'Erwachsene mit abgeschlossener Berufsausbildung, zum Beispiel in der Fachschule oder Weiterbildung. Berufserfahrung als Anknüpfungspunkt nutzen: '
            . 'Beispiele aus der betrieblichen Praxis, handlungsorientierte Aufgaben und Lernsituationen. Fachsprache des Berufsfelds verwenden, Theorie an Praxisfälle binden; '
            . 'schulische Grundlagen bei Bedarf kurz wiederholen.'],
    ];

    public const LEVEL_LIMIT = 40;
    public const LEVEL_PROMPT_LIMIT = 2000;

    public const WORKSPACE_TEXTS = [
        'tool_name', 'ws_back', 'ws_preview_title', 'ws_preview_empty', 'ws_preview_loading', 'ws_drop_title', 'ws_drop_hint',
        'ws_choose_file', 'ws_rights', 'ws_import_reading', 'ws_import_cleaning', 'ws_import_prompt_info', 'ws_import_ready', 'ws_import_ideas', 'ws_import_open_points', 'ws_import_save',
        'ws_import_discard', 'ws_import_saved', 'ws_import_cleanup_failed', 'ws_optimize_title', 'ws_perspective_own',
        'ws_perspective_colleague', 'ws_perspective_learner', 'ws_perspective_own_request', 'ws_perspective_colleague_request',
        'ws_perspective_learner_request', 'ws_perspective_interactive', 'ws_perspective_interactive_request', 'ws_change_solutions', 'ws_change_accordion', 'ws_style_Accordion', 'prefs_title', 'prefs_close', 'prefs_info', 'prefs_save', 'prefs_delete', 'prefs_empty', 'prefs_add', 'prefs_add_placeholder', 'prefs_manual', 'prefs_learned_label', 'prefs_learned', 'ws_level_question', 'ws_level_yes', 'ws_level_working', 'ws_working', 'ws_proposal_ready',
        'ws_no_changes', 'ws_nothing_applied', 'ws_nothing_proposed', 'ws_change_removed', 'ws_change_text', 'ws_change_format', 'ws_format_heading', 'ws_change_insert', 'ws_change_images', 'ws_style_Interaction', 'ws_style_Information', 'ws_style_Mnemonic', 'ws_style_Example', 'ws_style_Attention', 'ws_style_Citation', 'ws_style_Standard', 'ws_change_split', 'ws_change_tidy', 'ws_dropped', 'ws_opt_notes', 'ws_history_last', 'ws_history_all', 'ws_history_confirm', 'ws_history_last_done', 'ws_history_all_done', 'ws_document_choice', 'ws_document_prompt', 'docs_own_heading', 'docs_own_info', 'docs_title', 'docs_checklist', 'docs_source', 'docs_rebuild', 'docs_delete', 'docs_upload', 'docs_file', 'prefs_tab_prompts', 'prefs_tab_levels', 'levels_info', 'levels_admin_only', 'levels_empty', 'design_title', 'design_fixed', 'design_info', 'ws_document_base_school', 'ws_document_base_own', 'ws_document_group_school', 'ws_document_group_own', 'ws_block_imagemap', 'ws_perspective_block_imagemap', 'ws_perspective_block_imagemap_request', 'ws_document_prompt_block_imagemap', 'ws_imagemap_no_image', 'ws_imagemap_failed', 'ws_imagemap_invalid', 'ws_imagemap_none', 'ws_imagemap_choose', 'ws_imagemap_looking', 'ws_imagemap_edit_hint', 'ws_imagemap_editor_hint', 'ws_imagemap_question', 'ws_imagemap_multiple', 'ws_imagemap_right', 'ws_imagemap_wrong', 'ws_imagemap_areas', 'ws_imagemap_correct', 'ws_imagemap_remove', 'ws_imagemap_add', 'ws_imagemap_new_area', 'ws_imagemap_insert', 'ws_imagemap_cancel', 'ws_imagemap_status', 'ws_perspective_block_tasks', 'ws_perspective_block_tasks_request', 'ws_document_prompt_block_tasks', 'ws_block_tasks', 'ws_remove_interactive', 'ws_remove_question', 'ws_remove_confirm', 'ws_remove_none', 'ws_remove_nothing_chosen', 'ws_remove_draft_open', 'ws_perspective_block_quiz', 'ws_perspective_block_quiz_request', 'ws_document_prompt_block_quiz', 'ws_block_quiz', 'ws_questions_failed', 'ws_perspective_block_hints', 'ws_perspective_block_hints_request', 'ws_perspective_block_flashcards', 'ws_perspective_block_flashcards_request', 'ws_perspective_block_glossary', 'ws_perspective_block_glossary_request', 'ws_perspective_block_starter', 'ws_perspective_block_starter_request', 'ws_document_prompt_block_hints', 'ws_document_prompt_block_flashcards', 'ws_document_prompt_block_glossary', 'ws_document_prompt_block_starter', 'ws_block_hints', 'ws_block_challenge', 'ws_perspective_block_challenge', 'ws_perspective_block_challenge_request', 'ws_document_prompt_block_challenge', 'ws_block_flashcards', 'ws_block_glossary', 'ws_block_starter', 'ws_perspective_block_selftest', 'ws_perspective_block_selftest_request', 'ws_document_prompt_block_selftest', 'ws_block_question', 'ws_block_selftest', 'ws_block_all', 'ws_block_prompt_question', 'ws_block_base_prompt', 'ws_append_button', 'ws_append_title', 'ws_append_hint', 'ws_append_cancel', 'ws_append_saved', 'ws_visible_chapter', 'ws_visible_activated', 'ws_visible_failed', 'levels_analysis', 'levels_no_prompt', 'ws_level_yes_named', 'ws_level_current', 'ws_level_change', 'ws_level_reset', 'prompt_copy', 'prompt_copied', 'base_copy', 'base_adapted', 'base_fixed', 'base_reset', 'own_prompt_too_long', 'prompts_intro_base', 'prompts_intro_choice', 'prompts_intro_own', 'docs_base_info', 'docs_selectable', 'ws_document_button', 'docs_buttons', 'docs_base_heading', 'docs_new', 'docs_file_info', 'ws_document_prompt_learner', 'ws_document_prompt_interactive', 'ws_document_prompt_own', 'ws_document_prompt_colleague', 'ws_document_school', 'ws_document_own', 'own_prompt_heading', 'own_prompt_school', 'own_prompt_info', 'own_prompt_placeholder', 'own_prompt_save', 'prefs_learned_heading', 'docs_prompt', 'docs_school_heading', 'docs_school_info', 'docs_school_empty', 'docs_copy', 'docs_copy_of', 'docs_own_empty', 'ws_page_renamed', 'ws_solutions_group', 'ws_solutions_hide', 'ws_solutions_show', 'feedback_title', 'feedback_info', 'feedback_placeholder', 'feedback_send', 'feedback_thanks', 'ws_chain_one_pass', 'ws_logic_auto', 'ws_import_restored', 'ws_losses_auto', 'ws_chain_offer', 'ws_chain_yes', 'ws_chain_no', 'ws_chain_button', 'ws_chain_step', 'ws_chain_done', 'ws_logic_working', 'ws_logic_ok', 'ws_logic_title', 'ws_logic_fix', 'ws_logic_ignore', 'ws_logic_request', 'ws_menu_module', 'ws_menu_presentation', 'ws_menu_pages', 'ws_menu_chapters', 'guide_title', 'guide_1_title', 'guide_1_text', 'guide_2_title', 'guide_2_text', 'guide_3_title', 'guide_3_text', 'guide_4_title', 'guide_4_text', 'guide_5_title', 'guide_5_text', 'guide_6_title', 'guide_6_text', 'guide_7_title', 'guide_7_text', 'guide_8_title', 'guide_8_text', 'guide_9_title', 'guide_9_text', 'ws_losses_title', 'ws_losses_restore', 'ws_losses_force', 'ws_save', 'ws_discard', 'ws_saved', 'ws_discarded', 'ws_unsaved', 'ws_send', 'ws_placeholder',
        'ws_welcome_empty', 'ws_welcome_page', 'ws_ai_notice', 'ws_changes_count', 'ws_inserts_count', 'ws_open_editor',
        'ws_status_draft', 'ws_status_saved', 'assistant_unavailable', 'saved_page_level_proposal', 'saved_page_level_confirm',
        'saved_page_insert_Information', 'saved_page_insert_Mnemonic', 'saved_page_insert_Example', 'saved_page_insert_Attention',
    ];

    public static function prompt(string $field): string
    {
        $value = trim(ilLearningPageImportPlugin::settings()->get($field, ''));
        return $value !== '' ? $value : (self::DEFAULT_PROMPTS[$field] ?? '');
    }

    /**
     * Target levels of the administration, each with a prompt that describes the learners and how to write for them.
     * The AI chooses one of them; teachers can choose any other in the chat. Stored one setting per field,
     * so that long prompts fit; without stored levels the suggestion of the plugin applies.
     */
    public static function levels(): array
    {
        $settings = self::settings();
        $count = $settings->get('level_count', '');
        $raw = [];
        if ($count === '') {
            // The first version kept "Name | description" lines in one field.
            $legacy = trim($settings->get('level_list', ''));
            foreach ($legacy !== '' ? preg_split('/\R/u', $legacy) ?: [] : [] as $line) {
                $raw[] = array_map('trim', explode('|', $line, 2) + [1 => '']);
            }
            if (!$raw) $raw = self::DEFAULT_LEVELS;
        } else {
            for ($i = 0; $i < min((int) $count, self::LEVEL_LIMIT); $i++) {
                $raw[] = [trim($settings->get('level_name_' . $i, '')), trim($settings->get('level_prompt_' . $i, ''))];
            }
        }
        $levels = [];
        foreach ($raw as [$name, $prompt]) {
            if ($name !== '' && mb_strlen($name) <= 120 && !isset($levels[mb_strtolower($name)])) {
                $levels[mb_strtolower($name)] = ['name' => $name, 'description' => mb_substr($prompt, 0, self::LEVEL_PROMPT_LIMIT)];
            }
        }
        return array_values(array_slice($levels, 0, self::LEVEL_LIMIT));
    }

    /** @param list<array{0: string, 1: string}>|null $levels null restores the suggestion of the plugin. */
    public static function saveLevels(?array $levels): void
    {
        $settings = self::settings();
        $old = (int) $settings->get('level_count', '0');
        for ($i = 0; $i < max($old, self::LEVEL_LIMIT); $i++) {
            $settings->delete('level_name_' . $i);
            $settings->delete('level_prompt_' . $i);
        }
        $settings->set('level_list', '');
        if ($levels === null) {
            $settings->set('level_count', '');
            return;
        }
        $levels = array_slice(array_values($levels), 0, self::LEVEL_LIMIT);
        foreach ($levels as $i => [$name, $prompt]) {
            $settings->set('level_name_' . $i, $name);
            $settings->set('level_prompt_' . $i, $prompt);
        }
        $settings->set('level_count', (string) count($levels));
    }

    /** The prompt of a level, case-insensitive; empty for a level typed freely in the chat. */
    public static function levelPrompt(string $name): string
    {
        foreach (self::levels() as $level) {
            if (mb_strtolower($level['name']) === mb_strtolower(trim($name))) return $level['description'];
        }
        return '';
    }

    public static function aiModel(): string
    {
        $model = trim(ilLearningPageImportPlugin::settings()->get('ai_model', ''));
        return preg_match('/^[A-Za-z0-9._:\/-]{1,100}$/', $model) ? $model : 'gpt-5-mini';
    }

    /** The model for the AI page plan; without an own choice the general model. */
    public static function planModel(): string
    {
        $model = trim(ilLearningPageImportPlugin::settings()->get('plan_model', ''));
        return preg_match('/^[A-Za-z0-9._:\/-]{1,100}$/', $model) ? $model : self::aiModel();
    }

    /** Where the last AI page plan is kept for diagnosis (outside the web root, in the ILIAS data directory). */
    public static function lastPlanFile(): string
    {
        return rtrim(ilFileUtils::getDataDir(), '/') . '/xlpa_last_page_plan.json';
    }

    public static function learningPageGuidelines(ilSetting $settings): string
    {
        $guidelines = trim($settings->get('page_guidelines_prompt', ''));
        return $guidelines === '' ? self::LEARNING_PAGE_GUIDELINES : $guidelines;
    }

    protected function init(): void
    {
        global $DIC;

        if (isset($DIC['global_screen'])) {
            $this->getGlobalScreenProviderCollection()->setToolProvider(
                new ilLearningPageImportToolProvider($DIC, $this)
            );
        }
    }

    public function getPluginName(): string
    {
        return 'LearningPageImport';
    }

    public static function text(string $key, string|int ...$values): string
    {
        global $DIC;
        $text = $DIC['component.factory']->getPlugin(self::activeId())->txt($key);
        return $values ? vsprintf($text, $values) : $text;
    }
}
