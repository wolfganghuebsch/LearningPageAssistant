<?php

declare(strict_types=1);

/**
 * Finds pages of the active ILIAS online help that fit a question.
 *
 * The ranking compares word stems (the first seven letters of each word) of the question with the titles and texts
 * of the help pages. All words it relies on, such as stop words or the names of the page editor, are language
 * variables of the plugin (vocab_help_*), because the help can be installed in any language.
 */
class ilLearningPageAssistantHelp
{
    /** Internal stem that stands for any word meaning "create" (vocab_help_create_words). Not a word of any language. */
    private const CREATE_STEM = '#create';

    /** Length of the word stems that are compared. */
    private const STEM_LENGTH = 7;

    public static function countActivePages(): int
    {
        global $DIC;
        $db = $DIC->database();
        $result = $db->query(
            "SELECT COUNT(DISTINCT p.page_id) AS page_count
             FROM help_module h
             JOIN lm_data d ON d.lm_id = h.lm_id
             JOIN page_object p ON p.page_id = d.obj_id AND p.parent_id = d.lm_id
             WHERE h.active = 1 AND d.active = 'y' AND d.type = 'pg'
               AND p.parent_type = 'lm' AND p.active = 1 AND p.lang = '-'"
        );
        return (int) ($db->fetchAssoc($result)['page_count'] ?? 0);
    }

    public static function find(string $question, bool $pageEditor = false): array
    {
        global $DIC;

        $terms = self::terms($question);
        if ($terms === []) {
            return [];
        }

        $db = $DIC->database();
        $nodes = [];
        $result = $db->query(
            "SELECT d.obj_id, d.title, t.parent
             FROM help_module h
             JOIN lm_data d ON d.lm_id = h.lm_id
             JOIN lm_tree t ON t.lm_id = d.lm_id AND t.child = d.obj_id
             WHERE h.active = 1 AND h.lm_id > 0 AND d.active = 'y'"
        );
        while ($row = $db->fetchAssoc($result)) {
            $nodes[(int) $row['obj_id']] = [
                'title' => trim($row['title'] ?? ''),
                'parent' => (int) $row['parent'],
            ];
        }

        $matches = [];
        $result = $db->query(
            "SELECT p.page_id, p.content, o.title AS package
             FROM help_module h
             JOIN object_data o ON o.obj_id = h.lm_id
             JOIN lm_data d ON d.lm_id = h.lm_id
             JOIN page_object p ON p.page_id = d.obj_id AND p.parent_id = d.lm_id
             WHERE h.active = 1 AND d.active = 'y' AND d.type = 'pg'
               AND p.parent_type = 'lm' AND p.active = 1 AND p.lang = '-'
             ORDER BY h.id DESC, p.page_id"
        );
        while ($page = $db->fetchAssoc($result)) {
            $node = $nodes[(int) $page['page_id']] ?? null;
            $xml = $page['content'] ?? '';
            if (!$node || $node['title'] === '' || $xml === '' || stripos($xml, '<!DOCTYPE') !== false) {
                continue;
            }
            $document = new DOMDocument();
            if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                continue;
            }
            $path = [$node['title']];
            $parentId = $node['parent'];
            for ($depth = 0; $depth < 6 && $parentId > 1 && isset($nodes[$parentId]); $depth++) {
                $parent = $nodes[$parentId];
                array_unshift($path, $parent['title']);
                $parentId = $parent['parent'];
            }
            $title = implode(' › ', array_unique($path));
            // In the page editor only help on the page editor or on learning modules fits (vocab_help_page_editor_terms,
            // vocab_help_learning_module_terms).
            if ($pageEditor && !preg_match('/' . ilLearningPageAssistantVocabulary::pattern('help_page_editor_terms') . '|' . ilLearningPageAssistantVocabulary::pattern('help_learning_module_terms') . '/iu', $title)) {
                continue;
            }
            // Help on the info tab only fits if the question asks for it (vocab_help_tab_words).
            $infoTab = '/info[-\s]*' . ilLearningPageAssistantVocabulary::pattern('help_tab_words') . '/iu';
            if ($pageEditor && preg_match($infoTab, $title) && !preg_match($infoTab, $question)) {
                continue;
            }
            $paragraphs = [];
            foreach ((new DOMXPath($document))->query('//Paragraph') as $paragraph) {
                foreach ($paragraph->getElementsByTagName('SimpleListItem') as $listItem) {
                    $listItem->insertBefore($document->createTextNode(' • '), $listItem->firstChild);
                }
                $text = preg_replace('/\s+/u', ' ', $paragraph->textContent);
                if (trim($text) !== '') {
                    $paragraphs[] = trim($text);
                }
            }
            $text = implode("\n", $paragraphs);
            if ($text === '') {
                continue;
            }

            $titleTerms = self::terms($title);
            $bodyTerms = self::terms($text);
            $titleMatches = count(array_intersect($terms, $titleTerms));
            $bodyMatches = count(array_intersect($terms, $bodyTerms));
            if ($titleMatches === 0 && $bodyMatches < 2) {
                continue;
            }
            $pageMatches = count(array_intersect($terms, self::terms($node['title'])));
            $subjectTerms = array_diff($terms, [self::CREATE_STEM]);
            $subjectMatches = count(array_intersect($subjectTerms, $titleTerms));
            if ($subjectTerms !== [] && $subjectMatches === 0
                && count(array_intersect($subjectTerms, $bodyTerms)) === 0) {
                continue;
            }
            $score = 6 * $titleMatches + 2 * $pageMatches + $bodyMatches + 3 * $subjectMatches;
            if ($pageEditor && preg_match('/' . ilLearningPageAssistantVocabulary::pattern('help_page_editor_terms') . '/iu', $title)) {
                $score += 5;
            }
            // Overview pages that only collect general texts rank lower (vocab_help_generic_page_titles).
            if (preg_match('/' . ilLearningPageAssistantVocabulary::pattern('help_generic_page_titles') . '/iu', $title)) {
                $score -= 4;
            }
            // A question on learning modules is not about SCORM modules, unless it names SCORM.
            if (array_intersect(self::stems('help_learning_module_terms'), $terms) && str_contains($title, 'SCORM')
                && !in_array('scorm', $terms, true)) {
                $score -= 5;
            }
            $matches[] = [
                'score' => $score,
                'title' => $page['package'] . ' · ' . $title,
                'text' => mb_substr($text, 0, 1400),
            ];
        }
        usort($matches, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        return array_slice($matches, 0, 3);
    }

    private static function terms(string $text): array
    {
        preg_match_all('/\p{L}{3,}/u', mb_strtolower($text), $matches);
        // Words without meaning for the search (vocab_help_stop_words) are left out.
        $words = array_diff($matches[0], ilLearningPageAssistantVocabulary::lowerTerms('help_stop_words'));
        $create = ilLearningPageAssistantVocabulary::lowerTerms('help_create_words');
        return array_values(array_unique(array_map(
            static function (string $word) use ($create): string {
                // All words for "create" count as the same term.
                if (in_array($word, $create, true)) {
                    return self::CREATE_STEM;
                }
                return mb_substr($word, 0, self::STEM_LENGTH);
            },
            $words
        )));
    }

    /**
     * The stems of the first word of each term of a group, e.g. "lernmod" for "Lernmodul".
     *
     * @return list<string>
     */
    private static function stems(string $group): array
    {
        return array_values(array_unique(array_map(
            static fn(string $term): string => mb_substr(explode(' ', $term)[0], 0, self::STEM_LENGTH),
            ilLearningPageAssistantVocabulary::lowerTerms($group)
        )));
    }
}
