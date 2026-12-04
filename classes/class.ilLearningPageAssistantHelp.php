<?php

declare(strict_types=1);

/**
 * Finds pages of the active ILIAS online help that fit a question.
 *
 * The ranking compares word stems (the first seven letters of each word) of the question with the titles and texts
 * of the help pages, in whatever language the help is installed. It relies on no words of any language: a stem that
 * stands on most help pages (an article, "ILIAS") says nothing about a page and is left out; rarer stems weigh more.
 */
class ilLearningPageAssistantHelp
{
    /** Length of the word stems that are compared. */
    private const STEM_LENGTH = 7;

    /** A stem on more than this share of the help pages is too common to rank them. */
    private const COMMON_SHARE = 0.25;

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

    public static function find(string $question): array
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
        $pages = [];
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
            if ($text !== '') {
                $pages[] = ['package' => (string) $page['package'], 'title' => $title, 'pageTitle' => $node['title'], 'text' => $text,
                    'titleTerms' => self::terms($title), 'bodyTerms' => self::terms($text)];
            }
        }
        if ($pages === []) {
            return [];
        }
        // How many pages each stem of the question stands on: common stems are left out, rare ones weigh more.
        $weights = [];
        foreach ($terms as $term) {
            $count = count(array_filter($pages, static fn(array $page): bool
                => in_array($term, $page['titleTerms'], true) || in_array($term, $page['bodyTerms'], true)));
            if ($count > 0 && $count <= max(1, self::COMMON_SHARE * count($pages))) {
                $weights[$term] = log(count($pages) / $count) + 1;
            }
        }
        if ($weights === []) {
            return [];
        }
        $matches = [];
        foreach ($pages as $page) {
            $sum = static fn(array $found): float => array_sum(array_intersect_key($weights, array_flip($found)));
            $titleScore = $sum($page['titleTerms']);
            $bodyScore = $sum($page['bodyTerms']);
            if ($titleScore === 0.0 && count(array_intersect(array_keys($weights), $page['bodyTerms'])) < 2) {
                continue;
            }
            $matches[] = [
                'score' => 6 * $titleScore + 2 * $sum(self::terms($page['pageTitle'])) + $bodyScore,
                'title' => $page['package'] . ' · ' . $page['title'],
                'text' => mb_substr($page['text'], 0, 1400),
            ];
        }
        usort($matches, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        return array_slice($matches, 0, 3);
    }

    /** @return list<string> */
    private static function terms(string $text): array
    {
        preg_match_all('/\p{L}{3,}/u', mb_strtolower($text), $matches);
        return array_values(array_unique(array_map(static fn(string $word): string => mb_substr($word, 0, self::STEM_LENGTH), $matches[0])));
    }
}
