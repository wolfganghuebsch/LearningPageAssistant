<?php

declare(strict_types=1);

/**
 * The prompt chains: which texts of the prompt set go to the AI, in which order, for each function of the plugin.
 *
 * Every request to the AI takes its instructions from one chain. A chain is an ordered list of elements that the
 * administration arranges (tab "Ketten"): a text of the prompt set (a prompt or a label), data that the code supplies
 * at run time (the pattern page, the chosen school prompts, the target level …), or another chain, which is inserted
 * as a whole. An element can carry a condition: one or more switches separated by commas, each optionally negated with
 * "!" (for example "level,!template"); the element is used only if all of them hold. The code supplies the data and
 * switches of a call; it never decides itself which text is sent.
 *
 * The chains are the same for all languages: their elements name texts by keyword, and each language has its own text
 * (ilLearningPageAssistantPromptStore). They are stored in the table xlpa_chain and filled once from the section
 * "chains" of the prompt files (ilLearningPageAssistantPromptSeed).
 *
 * CHAINS lists the chains the code calls, with the data and switches each call supplies: the interface between the
 * code and the chains, not their content.
 */
final class ilLearningPageAssistantChains
{
    public const TABLE = 'xlpa_chain';

    public const TYPE_TEXT = 'text';
    public const TYPE_DATA = 'data';
    public const TYPE_CHAIN = 'chain';

    /** Data and switches every optimisation supplies (see ilLearningPageAssistantChatGUI::optimizePage()). */
    private const OPTIMIZE = [
        'data' => ['pattern', 'preferences', 'documents', 'emphasis', 'chain_steps', 'personal_additions'],
        'if' => ['pattern', 'patterns_several', 'preferences', 'documents', 'emphasis', 'template', 'fill', 'multi_upload',
            'level', 'request', 'polish', 'import_page'],
    ];

    /**
     * The chains the code calls: group in the administration, data elements and switches the call supplies.
     * Former "functions" (word_import, perspective_own …) are chains too; they are inserted into other chains.
     */
    public const CHAINS = [
        'word_import' => ['group' => 'import'],
        'pdf_text_import' => ['group' => 'import'],
        'pdf_page_plan' => ['group' => 'import', 'data' => ['page_plan_rules']],
        'import_word' => ['group' => 'import', 'data' => ['pattern'], 'if' => ['pattern', 'patterns_several']],
        'import_pdf_text' => ['group' => 'import', 'data' => ['pattern'], 'if' => ['pattern', 'patterns_several']],
        'import_pdf_plan' => ['group' => 'import', 'data' => ['pattern'], 'if' => ['pattern', 'patterns_several']],
        'page_plan_choice' => ['group' => 'import', 'data' => ['page_plans']],
        'level_assessment' => ['group' => 'import'],
        'block_classification' => ['group' => 'import'],
        'block_split' => ['group' => 'import'],
        'teaching_draft_review' => ['group' => 'import'],
        'pdf_fidelity_review' => ['group' => 'import'],
        'review_draft' => ['group' => 'import'],
        'review_pdf' => ['group' => 'import'],
        'review_revision' => ['group' => 'import'],
        'audit' => ['group' => 'import', 'if' => ['visible_page', 'source_comparison']],
        'page_optimization' => ['group' => 'optimize'],
        'perspective_own' => ['group' => 'optimize', 'data' => ['personal_additions']],
        'perspective_colleague' => ['group' => 'optimize'],
        'perspective_learner' => ['group' => 'optimize', 'data' => ['personal_additions']],
        'combined_perspectives' => ['group' => 'optimize'],
        'optimize_own' => ['group' => 'optimize'] + self::OPTIMIZE,
        'optimize_colleague' => ['group' => 'optimize'] + self::OPTIMIZE,
        'optimize_learner' => ['group' => 'optimize'] + self::OPTIMIZE,
        'optimize_auto' => ['group' => 'optimize'] + self::OPTIMIZE,
        'optimize_request' => ['group' => 'optimize'] + self::OPTIMIZE,
        'optimize_interactive' => ['group' => 'optimize'] + self::OPTIMIZE,
        'optimize_block_selftest' => ['group' => 'blocks'] + self::OPTIMIZE,
        'optimize_block_quiz' => ['group' => 'blocks'] + self::OPTIMIZE,
        'optimize_block_tasks' => ['group' => 'blocks'] + self::OPTIMIZE,
        'optimize_block_hints' => ['group' => 'blocks'] + self::OPTIMIZE,
        'optimize_block_challenge' => ['group' => 'blocks'] + self::OPTIMIZE,
        'optimize_block_flashcards' => ['group' => 'blocks'] + self::OPTIMIZE,
        'optimize_block_glossary' => ['group' => 'blocks'] + self::OPTIMIZE,
        'optimize_block_starter' => ['group' => 'blocks'] + self::OPTIMIZE,
        'optimize_block_checklist' => ['group' => 'blocks'] + self::OPTIMIZE,
        'optimize_fix' => ['group' => 'optimize'],
        'template_check' => ['group' => 'optimize'],
        'optimize_plan' => ['group' => 'optimize'],
        'image_question' => ['group' => 'blocks', 'data' => ['level', 'level_description', 'personal_additions'], 'if' => ['level']],
        'page_check' => ['group' => 'check', 'data' => ['checks']],
        'solution_detect' => ['group' => 'check'],
        'solution_create' => ['group' => 'check'],
        'logic_check' => ['group' => 'check', 'if' => ['additions']],
        'level_adapt' => ['group' => 'check'],
        'help_answer' => ['group' => 'chat'],
        'page_chat' => ['group' => 'chat', 'if' => ['editor_help']],
        'initial_page' => ['group' => 'chat'],
        'initial_page_request' => ['group' => 'chat'],
        'text_revision' => ['group' => 'chat'],
        'saved_page_revision' => ['group' => 'chat', 'data' => ['preferences', 'perspective_instructions'],
            'if' => ['preferences', 'optimize', 'interactive', 'perspective']],
        'proposal_interpretation' => ['group' => 'chat'],
        'chat_intent' => ['group' => 'chat'],
        'block_recognition' => ['group' => 'other'],
        'answer_identification' => ['group' => 'chat'],
        'graphic_dialog' => ['group' => 'other'],
        'graphic_check' => ['group' => 'other'],
        'graphic_insert' => ['group' => 'other'],
        'school_checklist' => ['group' => 'other'],
        'content_language_detection' => ['group' => 'other'],
        'learner_chat' => ['group' => 'other'],
    ];

    /**
     * Prompts that tell the AI the form of its answer; without them the plugin cannot read the answer. Removing one
     * from a chain is allowed, but the administration warns.
     */
    public const FORMAT_PROMPTS = [
        'import_response_format_prompt', 'optimization_response_format_prompt', 'pdf_page_plan_prompt',
        'target_level_response_prompt', 'learner_chat_response_prompt', 'block_classification_prompt',
        'page_check_prompt', 'image_question_format_prompt',
    ];

    /**
     * Chains that write the content of a learning page. Each must contain the prompt "content_language_prompt", which
     * tells the AI to write in the language of the page (placeholder {content_language}); it can be moved, not removed.
     */
    public const PAGE_CHAINS = [
        'import_word', 'import_pdf_text', 'import_pdf_plan', 'text_revision', 'saved_page_revision',
        'optimize_own', 'optimize_colleague', 'optimize_learner', 'optimize_auto', 'optimize_request', 'optimize_interactive',
        'optimize_block_selftest', 'optimize_block_quiz', 'optimize_block_tasks', 'optimize_block_hints',
        'optimize_block_challenge', 'optimize_block_flashcards', 'optimize_block_glossary', 'optimize_block_starter',
        'optimize_block_checklist', 'image_question', 'solution_create', 'page_check', 'level_adapt', 'graphic_insert',
    ];

    /** The prompt every chain of PAGE_CHAINS contains. */
    public const CONTENT_LANGUAGE_PROMPT = 'content_language_prompt';

    /** Whether a list of elements contains the prompt on the language of the page. */
    public static function hasContentLanguage(array $elements): bool
    {
        foreach ($elements as $element) {
            if (($element['type'] ?? '') === self::TYPE_TEXT && ($element['ref'] ?? '') === self::CONTENT_LANGUAGE_PROMPT) {
                return true;
            }
        }
        return false;
    }

    /** Deepest nesting of chains in chains (protects against a chain that contains itself). */
    private const MAX_DEPTH = 4;

    /** @var array<string, list<array{type: string, ref: string, if: string}>>|null */
    private static ?array $cache = null;

    public static function createTable(ilDBInterface $db): void
    {
        if ($db->tableExists(self::TABLE)) {
            return;
        }
        $db->createTable(self::TABLE, [
            'chain' => ['type' => 'text', 'length' => 60, 'notnull' => true],
            'pos' => ['type' => 'integer', 'length' => 4, 'notnull' => true, 'default' => 0],
            'type' => ['type' => 'text', 'length' => 10, 'notnull' => true],
            'ref' => ['type' => 'text', 'length' => 100, 'notnull' => true],
            'cond' => ['type' => 'text', 'length' => 200, 'notnull' => false],
        ]);
        $db->addPrimaryKey(self::TABLE, ['chain', 'pos']);
    }

    /**
     * The instructions of a chain: the texts of its elements in order, data filled in, conditions applied, inserted
     * chains expanded, empty parts left out.
     *
     * @param array<string, mixed> $data data elements (strings) and switches (booleans) of this call
     * @param array<string, string> $overrides texts that take the place of a keyword in this call (a teacher's own
     *        prompt for a perspective, a page plan's own prompt)
     * @param array<string, string> $replace placeholders in the texts and their values (e.g. "{language}")
     * @throws ilLearningPageAssistantPromptMissingException
     */
    public static function build(string $chain, array $data = [], array $overrides = [], array $replace = []): string
    {
        // A chain without elements would send the AI no instructions at all.
        if (self::elements($chain) === []) {
            throw new ilLearningPageAssistantPromptMissingException(ilLearningPageAssistantPlugin::text('chain_empty', $chain));
        }
        $parts = self::parts($chain, $data, $overrides, 0);
        $text = implode("\n", array_filter(array_map('trim', $parts), static fn(string $part): bool => $part !== ''));
        // The language of the page's content, for prompts that name it (see ilLearningPageAssistantContentLanguage).
        $replace += ['{content_language}' => ilLearningPageAssistantContentLanguage::name(ilLearningPageAssistantContentLanguage::attribute())];
        return strtr($text, $replace);
    }

    /** @return list<string> */
    private static function parts(string $chain, array $data, array $overrides, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }
        $parts = [];
        foreach (self::elements($chain) as $element) {
            if (!self::holds($element['if'], $data)) {
                continue;
            }
            $parts = [...$parts, ...match ($element['type']) {
                self::TYPE_DATA => [is_string($data[$element['ref']] ?? null) ? $data[$element['ref']] : ''],
                self::TYPE_CHAIN => self::parts($element['ref'], $data, $overrides, $depth + 1),
                default => [self::text($element['ref'], $overrides)],
            }];
        }
        return $parts;
    }

    /** The text of a text element: an override, a school prompt, a prompt or another text of the prompt set. */
    private static function text(string $ref, array $overrides): string
    {
        if (isset($overrides[$ref])) {
            ilLearningPageAssistantTrace::prompt($ref, $overrides[$ref]);
            return $overrides[$ref];
        }
        if (preg_match('/^school_prompt_([1-9][0-9]*)$/D', $ref, $match)) {
            $document = ilLearningPageAssistantDocuments::get((int) $match[1], 0);
            return $document !== null && ($document['prompt'] !== '' || $document['checklist'] !== '')
                ? ilLearningPageAssistantDocuments::promptBlock($document) : '';
        }
        return ilLearningPageAssistantPlugin::isContentKey($ref)
            ? ilLearningPageAssistantPlugin::content($ref) : ilLearningPageAssistantPlugin::prompt($ref);
    }

    /** Whether all switches of a condition hold ("a,!b"); an empty condition always holds. */
    public static function holds(string $condition, array $data): bool
    {
        foreach (array_filter(array_map('trim', explode(',', $condition))) as $switch) {
            $negated = str_starts_with($switch, '!');
            $value = !empty($data[ltrim($switch, '!')]);
            if ($value === $negated) {
                return false;
            }
        }
        return true;
    }

    /**
     * The elements of a chain in order.
     *
     * @return list<array{type: string, ref: string, if: string}>
     */
    public static function elements(string $chain): array
    {
        if (self::$cache === null) {
            global $DIC;
            $db = $DIC->database();
            self::$cache = [];
            $rows = [];
            $result = $db->query('SELECT chain, pos, type, ref, cond FROM ' . self::TABLE);
            while ($row = $db->fetchAssoc($result)) {
                $rows[] = $row;
            }
            // Ordered here by number, whatever type the database gives the position.
            usort($rows, static fn(array $a, array $b): int => [(string) $a['chain'], (int) $a['pos']] <=> [(string) $b['chain'], (int) $b['pos']]);
            foreach ($rows as $row) {
                self::$cache[(string) $row['chain']][] = ['type' => (string) $row['type'], 'ref' => (string) $row['ref'],
                    'if' => (string) ($row['cond'] ?? '')];
            }
        }
        return self::$cache[$chain] ?? [];
    }

    /**
     * Replaces the elements of a chain. Unknown types, empty references and a chain that inserts itself are refused.
     *
     * @param list<array{type: string, ref: string, if?: string}> $elements
     */
    public static function save(string $chain, array $elements): void
    {
        global $DIC;
        if (!isset(self::CHAINS[$chain])) {
            throw new InvalidArgumentException('Unknown chain: ' . $chain);
        }
        $clean = self::validated($chain, $elements);
        $db = $DIC->database();
        $db->manipulate('DELETE FROM ' . self::TABLE . ' WHERE chain = ' . $db->quote($chain, 'text'));
        self::insert($db, $chain, $clean);
        self::$cache = null;
    }

    /**
     * The elements of a chain checked for storing.
     *
     * @return list<array{type: string, ref: string, if: string}>
     */
    public static function validated(string $chain, array $elements): array
    {
        $clean = [];
        foreach ($elements as $element) {
            $type = (string) ($element['type'] ?? '');
            $ref = trim((string) ($element['ref'] ?? ''));
            $if = (string) preg_replace('/[^a-z_,!]/', '', (string) ($element['if'] ?? ''));
            if (!in_array($type, [self::TYPE_TEXT, self::TYPE_DATA, self::TYPE_CHAIN], true) || $ref === ''
                || preg_match('/^[a-z0-9_]{1,100}$/D', $ref) !== 1
                || ($type === self::TYPE_CHAIN && ($ref === $chain || !isset(self::CHAINS[$ref])))) {
                throw new InvalidArgumentException('Invalid element of chain ' . $chain);
            }
            $clean[] = ['type' => $type, 'ref' => $ref, 'if' => $if];
        }
        return $clean;
    }

    /** Stores the elements of a chain (used by save() and by the first filling of the table). */
    public static function insert(ilDBInterface $db, string $chain, array $elements): void
    {
        foreach (array_values($elements) as $position => $element) {
            $db->insert(self::TABLE, [
                'chain' => ['text', $chain],
                'pos' => ['integer', $position],
                'type' => ['text', $element['type']],
                'ref' => ['text', $element['ref']],
                'cond' => ['text', $element['if'] ?? ''],
            ]);
        }
    }

    /**
     * Format prompts that the chain (with the chains it inserts) had before and lacks now, for the warning of the
     * administration.
     *
     * @return list<string>
     */
    public static function lostFormatPrompts(array $before, array $after): array
    {
        $refs = static fn(array $elements): array => array_column(array_filter($elements,
            static fn(array $element): bool => $element['type'] === self::TYPE_TEXT), 'ref');
        return array_values(array_intersect(array_diff($refs($before), $refs($after)), self::FORMAT_PROMPTS));
    }

    /**
     * All chains with their elements, for the export of the prompt set.
     *
     * @return array<string, list<array{type: string, ref: string, if: string}>>
     */
    public static function exportData(): array
    {
        $chains = [];
        foreach (array_keys(self::CHAINS) as $chain) {
            $chains[$chain] = self::elements($chain);
        }
        return $chains;
    }

    /** Forgets the elements read so far (after the first filling of the table). */
    public static function reset(): void
    {
        self::$cache = null;
    }
}
