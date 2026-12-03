<?php

declare(strict_types=1);

class ilLearningPageAssistantHelp
{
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
            if ($pageEditor && !preg_match('/seiteneditor|lernmodul|page editor|learning module/iu', $title)) {
                continue;
            }
            if ($pageEditor && preg_match('/info[-\s]*(?:reiter|tab)/iu', $title)
                && !preg_match('/info[-\s]*(?:reiter|tab)/iu', $question)) {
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
            $subjectTerms = array_diff($terms, ['erstell']);
            $subjectMatches = count(array_intersect($subjectTerms, $titleTerms));
            if ($subjectTerms !== [] && $subjectMatches === 0
                && count(array_intersect($subjectTerms, $bodyTerms)) === 0) {
                continue;
            }
            $score = 6 * $titleMatches + 2 * $pageMatches + $bodyMatches + 3 * $subjectMatches;
            if ($pageEditor && preg_match('/seiteneditor|page editor/iu', $title)) {
                $score += 5;
            }
            if (str_contains($title, 'Übergreifende Texte')) {
                $score -= 4;
            }
            if (in_array('lernmod', $terms, true) && str_contains($title, 'SCORM')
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
        $stop = ['aber', 'auf', 'aus', 'das', 'dem', 'den', 'der', 'die', 'ein', 'eine', 'einen', 'einem', 'einer',
            'für', 'gibt', 'hier', 'ich', 'ilias', 'kann', 'klicken', 'können', 'mehr', 'mit', 'oder', 'schritt',
            'sie', 'sich', 'und', 'von', 'was', 'welche', 'wenn', 'werde', 'wie', 'wird', 'zum', 'zur'];
        $words = array_diff($matches[0], $stop);
        return array_values(array_unique(array_map(
            static function (string $word): string {
                if (in_array($word, ['lege', 'anlegen', 'anlege', 'erstelle', 'erstellen', 'hinzufügen'], true)) {
                    return 'erstell';
                }
                return mb_substr($word, 0, 7);
            },
            $words
        )));
    }
}
