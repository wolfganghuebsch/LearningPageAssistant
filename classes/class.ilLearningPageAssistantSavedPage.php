<?php

declare(strict_types=1);

final class ilLearningPageAssistantSavedPage
{
    public static function searchContext(DOMDocument $document, string $question): string
    {
        $xpath = new DOMXPath($document);
        $blocks = [];
        foreach ($xpath->query('/PageObject/PageContent//*[self::Paragraph or self::TabCaption or self::Caption]') as $node) {
            $text = trim($node->textContent);
            if ($text !== '') {
                $blocks[] = mb_strcut($text, 0, 12000);
            }
        }
        $context = implode("\n", $blocks);
        if (strlen($context) <= 24000) {
            return $context;
        }
        preg_match_all('/[\p{L}\p{N}]{3,}/u', mb_strtolower($question), $matches);
        $terms = array_slice(array_values(array_unique($matches[0])), 0, 32);
        $scores = [];
        foreach ($blocks as $index => $text) {
            $lower = mb_strtolower($text);
            $scores[$index] = 0;
            foreach ($terms as $term) {
                if (str_contains($lower, $term)) {
                    $scores[$index]++;
                }
            }
        }
        arsort($scores, SORT_NUMERIC);
        $selected = [];
        $bytes = 0;
        foreach (array_keys($scores) as $index) {
            foreach ([$index, $index - 1, $index + 1] as $nearby) {
                if (!isset($blocks[$nearby]) || isset($selected[$nearby]) || $bytes + strlen($blocks[$nearby]) + 1 > 24000) {
                    continue;
                }
                $selected[$nearby] = $blocks[$nearby];
                $bytes += strlen($blocks[$nearby]) + 1;
            }
            if ($bytes >= 22000) {
                break;
            }
        }
        ksort($selected);
        return implode("\n", $selected);
    }

    public static function findModuleSolutions(int $refId, int $currentPage): array
    {
        $module = new ilObjLearningModule($refId, true);
        $tree = $module->getLMTree();
        $pages = [];
        foreach ($tree->getSubTree($tree->getNodeData($tree->getRootId()), true, ['pg']) as $node) {
            $id = (int) $node['child'];
            if ($id === $currentPage || ($node['type'] ?? '') !== 'pg') {
                continue;
            }
            try {
                $snapshot = self::read($refId, $id);
            } catch (InvalidArgumentException) {
                continue;
            }
            if (!self::solutionGroups($snapshot)) {
                continue;
            }
            $pages[] = ['title' => $snapshot['draft']['title'], 'url' => rtrim(ILIAS_HTTP_PATH, '/') . '/ilias.php?'
                . http_build_query(['baseClass' => 'ilLMEditorGUI', 'ref_id' => $refId, 'obj_id' => $id, 'to_page' => 1])];
            if (count($pages) === 5) {
                break;
            }
        }
        return $pages;
    }

    public static function solutionGroups(array $snapshot): array
    {
        $groups = [];
        $active = null;
        $previous = null;
        foreach ($snapshot['draft']['blocks'] as $index => $block) {
            $node = $snapshot['paragraphs'][$index]->parentNode;
            if ($node->parentNode !== $snapshot['document']->documentElement || $node->childElementCount !== 1) {
                $active = $previous = null;
                continue;
            }
            if (self::solutionCaption($block['text']) !== null) {
                $active = $index;
                $groups[$active] = [$index];
            } elseif ($active !== null && !$block['heading'] && $previous->nextElementSibling === $node
                && !preg_match(self::answerEndPattern(), $block['text'])) {
                $groups[$active][] = $index;
            } else {
                $active = null;
            }
            $previous = $node;
        }
        $blocks = $snapshot['draft']['blocks'];
        $groups = array_values(array_filter($groups, static function (array $group) use ($blocks): bool {
            $heading = $blocks[array_shift($group)]['text'];
            if (!$group) {
                return false;
            }
            if (!preg_match('/\(\s*' . ilLearningPageAssistantVocabulary::pattern('accordion_words') . '\s*\)/iu', $heading)) {
                return true;
            }
            // Only discard an older generated copy if both original answers are still present.
            if (count($group) < 2) {
                return false;
            }
            $copy = preg_replace('/\s+/u', ' ', $heading);
            foreach (array_slice($group, 0, 2) as $index) {
                $answer = preg_replace('/^[a-z][.)]\s*/iu', '', $blocks[$index]['text']);
                $answer = preg_replace('/\s+/u', ' ', $answer);
                if (!str_contains($copy, $answer)) {
                    return false;
                }
            }
            return true;
        }));
        $claimed = array_fill_keys(array_merge([], ...$groups), true);
        $indexes = [];
        foreach ($snapshot['paragraphs'] as $index => $paragraph) {
            if ($paragraph->parentNode->parentNode === $snapshot['document']->documentElement) {
                $indexes[$paragraph->parentNode->getNodePath()] = $index;
            }
        }
        $solutionSection = false;
        $taskSeen = false;
        foreach ($snapshot['document']->documentElement->childNodes as $element) {
            if (!$element instanceof DOMElement) {
                continue;
            }
            $index = $indexes[$element->getNodePath()] ?? null;
            if ($index !== null && preg_match('/^' . ilLearningPageAssistantVocabulary::pattern('solution_labels') . '(?:\s*\(' . ilLearningPageAssistantVocabulary::pattern('accordion_words') . '\))?\s*:?$/iu', $blocks[$index]['text'])) {
                $solutionSection = true;
                $taskSeen = false;
                continue;
            }
            if ($index !== null && $blocks[$index]['heading'] && $taskSeen) {
                $solutionSection = false;
            }
            $content = $element->firstElementChild;
            $style = $content?->tagName === 'Section' ? $content->getAttribute('Characteristic') : '';
            $solutionLabel = $style === 'Information'
                && preg_match('/^\s*\d+[.)]\s*' . ilLearningPageAssistantVocabulary::pattern('solution_labels') . '\b/iu', $content->textContent);
            if (!$solutionSection || ($style !== 'Interaction' && !$solutionLabel)) {
                continue;
            }
            $taskSeen = true;
            $answers = [];
            for ($next = $element->nextElementSibling; $next !== null; $next = $next->nextElementSibling) {
                if ($next->firstElementChild?->tagName === 'Table' && $next->getAttribute('PCID') !== '') {
                    $answers[] = $next->getAttribute('PCID');
                    continue;
                }
                $answer = $indexes[$next->getNodePath()] ?? null;
                if ($answer === null || isset($claimed[$answer]) || $blocks[$answer]['heading']
                    || self::solutionCaption($blocks[$answer]['text']) !== null
                    || preg_match(self::answerEndPattern(), $blocks[$answer]['text'])) {
                    break;
                }
                $answers[] = $answer;
            }
            if ($answers) {
                $groups[] = [null, ...$answers];
            }
        }
        return $groups;
    }

    /**
     * A paragraph that ends a group of answers: a link, a source (vocab_source_labels), a new task
     * (vocab_task_labels) or a numbered item.
     */
    private static function answerEndPattern(): string
    {
        return '/^(?:https?:\/\/|' . ilLearningPageAssistantVocabulary::pattern('source_labels') . '\s*:|' . ilLearningPageAssistantVocabulary::pattern('task_labels') . '\b|\d+[.)]\s)/iu';
    }

    /**
     * The label of a solution caption such as "Lösungen:" or "Solution: (Accordion)" (vocab_solution_labels,
     * vocab_accordion_words), or null if the text is no solution caption.
     */
    private static function solutionCaption(string $text): ?string
    {
        return preg_match('/^(' . ilLearningPageAssistantVocabulary::pattern('solution_labels') . ')(?:\s*:?$|\s*:\s*\(\s*' . ilLearningPageAssistantVocabulary::pattern('accordion_words') . '\s*\))/iu', $text, $match)
            ? $match[1] : null;
    }

    public static function validateAnswerGroups(array $snapshot, mixed $proposed): array
    {
        $groups = [];
        $used = [];
        if (!is_array($proposed)) {
            return $groups;
        }
        foreach (array_slice($proposed, 0, 20) as $group) {
            if (!is_array($group) || !$group || !array_is_list($group)) {
                continue;
            }
            $previous = null;
            foreach ($group as $index) {
                if (!is_int($index) || isset($used[$index]) || !($snapshot['draft']['blocks'][$index]['removable'] ?? false)
                    || !empty($snapshot['draft']['blocks'][$index]['heading'])) {
                    continue 2;
                }
                $node = $snapshot['paragraphs'][$index]->parentNode;
                $text = $snapshot['draft']['blocks'][$index]['text'];
                if (($previous !== null && $previous->nextElementSibling !== $node)
                    || self::solutionCaption($text) !== null || preg_match('/^(?:https?:\/\/|' . ilLearningPageAssistantVocabulary::pattern('source_labels') . '\s*:)/iu', $text)) {
                    continue 2;
                }
                $previous = $node;
            }
            foreach ($group as $index) {
                $used[$index] = true;
            }
            $groups[] = [null, ...$group];
        }
        return $groups;
    }

    public static function accordionsToClose(DOMDocument $document): DOMNodeList
    {
        return (new DOMXPath($document))->query('//Tabs[(@Type="VerticalAccordion" or @Type="HorizontalAccordion") and not(@Behavior="AllClosed")]');
    }

    public static function persist(array $snapshot, array $blocks, bool $accordion = false, bool $nativeSuperscripts = false, array $answerGroups = [], bool $closeAccordions = false, array $headings = [], array $mediaMoves = [], array $inserts = [], array $splits = [], bool $tidy = false): void
    {
        $snapshot['page']->setXMLContent(self::uniquePcIds(self::draftXml($snapshot, $blocks, $accordion, $nativeSuperscripts, $answerGroups, $closeAccordions, $headings, $mediaMoves, $inserts, $splits, $tidy)));
        if ($snapshot['page']->update() !== true) {
            throw new RuntimeException('ILIAS rejected the page XML');
        }
    }

    /**
     * ILIAS refuses a page in which two elements share a PCID. That happens when an element was put back that the
     * draft still held elsewhere. An exact second copy goes; a changed copy keeps its content and gets an id of its own.
     */
    public static function uniquePcIds(string $xml): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        if (!str_contains($xml, 'PCID') || !$document->loadXML($xml, LIBXML_NONET)) {
            return $xml;
        }
        $xpath = new DOMXPath($document);
        $content = static function (DOMElement $element): string {
            $copy = $element->cloneNode(true);
            if ($copy instanceof DOMElement) {
                $copy->removeAttribute('PCID');
                foreach (iterator_to_array($copy->getElementsByTagName('*')) as $inner) {
                    $inner->removeAttribute('PCID');
                }
            }
            return (string) $copy->ownerDocument->saveXML($copy);
        };
        $first = [];
        $changed = false;
        foreach (iterator_to_array($xpath->query('//*[@PCID]')) as $element) {
            if (!$element instanceof DOMElement || !$element->parentNode || !$element->ownerDocument->documentElement->contains($element)) {
                continue;
            }
            $id = $element->getAttribute('PCID');
            if ($id === '' || !isset($first[$id])) {
                $first[$id] = $element;
                continue;
            }
            $changed = true;
            if ($content($element) === $content($first[$id])) {
                $parent = $element->parentNode;
                $parent->removeChild($element);
                if ($parent instanceof DOMElement && $parent->tagName === 'PageContent' && !$parent->firstElementChild) {
                    $parent->parentNode?->removeChild($parent);
                }
                continue;
            }
            do {
                $new = bin2hex(random_bytes(16));
            } while (isset($first[$new]));
            $element->setAttribute('PCID', $new);
            $first[$new] = $element;
        }
        return $changed ? (string) $document->saveXML($document->documentElement) : $xml;
    }

    public const INSERT_STYLES = ['Information', 'Mnemonic', 'Example', 'Attention', 'Accordion'];

    /**
     * Validates new text blocks (hint, rule, example, warning) that are placed after an existing paragraph.
     */
    /**
     * A paragraph may be split into parts with their own block style, e.g. learning goal, time and task.
     * The parts must reproduce the original wording exactly; only the division and the styles change.
     */
    public static function validSplits(mixed $splits, array $blocks): array
    {
        $valid = [];
        $compact = static fn(string $text): string => preg_replace('/\s+/u', '', $text) ?? $text;
        foreach (is_array($splits) ? array_slice($splits, 0, 20, true) : [] as $id => $parts) {
            $index = is_string($id) && preg_match('/^0:(0|[1-9][0-9]*)$/D', $id) ? (int) substr($id, 2) : -1;
            if (!($blocks[$index]['restylable'] ?? false) || !is_array($parts) || count($parts) < 2 || count($parts) > 8) {
                continue;
            }
            $clean = [];
            foreach (array_values($parts) as $part) {
                $text = is_array($part) && is_string($part['text'] ?? null)
                    ? trim(ilLearningPageAssistantLearningModule::normalizeLineBreaks($part['text'])) : '';
                $style = is_array($part) && is_string($part['style'] ?? null) ? $part['style'] : '';
                if ($text === '' || !in_array($style, [...ilLearningPageAssistantLearningModule::PRIMARY_CALLOUTS, 'Standard'], true)) {
                    continue 2;
                }
                $clean[] = ['text' => $text, 'style' => $style];
            }
            if ($compact(implode('', array_column($clean, 'text'))) === $compact($blocks[$index]['text'])) {
                $valid[$index] = $clean;
            }
        }
        return $valid;
    }

    public static function validInserts(mixed $inserts, array $blocks): array
    {
        $valid = [];
        $pick = static function (array $value, array $keys): string {
            foreach ($keys as $key) {
                if (is_string($value[$key] ?? null) && trim($value[$key]) !== '') {
                    return $value[$key];
                }
            }
            return '';
        };
        $lastIndex = $blocks ? max(array_keys($blocks)) : -1;
        foreach (is_array($inserts) ? array_slice(array_values($inserts), 0, 8) : [] as $insert) {
            if (!is_array($insert)) {
                continue;
            }
            $style = is_string($insert['style'] ?? null) ? ucfirst(strtolower(trim($insert['style']))) : '';
            $after = $insert['after'] ?? null;
            if (is_int($after)) {
                $after = '0:' . $after;
            }
            $after = is_string($after) ? preg_replace('/\s+/u', '', $after) : '';
            if (is_string($after) && preg_match('/^[0-9]+$/D', $after)) {
                $after = '0:' . $after;
            }
            $index = is_string($after) && preg_match('/^0:(0|[1-9][0-9]*)$/D', $after) ? (int) substr($after, 2) : -1;
            $text = trim(ilLearningPageAssistantLearningModule::normalizeLineBreaks($pick($insert, ['text', 'content'])));
            // The block style already names the block, so a repeated label at the start is dropped.
            $text = trim(preg_replace('/^' . ilLearningPageAssistantVocabulary::pattern('callout_labels') . '\h*:\h*/iu', '', $text) ?? $text);
            $items = [];
            if ($style === 'Accordion') {
                // Self-test, glossary or flash cards: native accordion tabs that start closed.
                $list = is_array($insert['items'] ?? null) ? $insert['items']
                    : (is_array($insert['cards'] ?? null) ? $insert['cards'] : (is_array($insert['entries'] ?? null) ? $insert['entries'] : []));
                foreach (array_slice(array_values($list), 0, 10) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $caption = trim(preg_replace('/\s+/u', ' ', $pick($item, ['caption', 'question', 'front', 'term', 'title', /* legacy German keys of older drafts: */ 'frage', 'begriff'])) ?? '');
                    $content = trim(ilLearningPageAssistantLearningModule::normalizeLineBreaks(
                        $pick($item, ['text', 'answer', 'back', 'definition', 'explanation', /* legacy German keys of older drafts: */ 'antwort', 'erklaerung'])));
                    if ($caption !== '' && $content !== ''
                        && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $caption . $content)) {
                        $items[] = ['caption' => mb_strimwidth($caption, 0, 200, '…'), 'text' => mb_strimwidth($content, 0, 1200, '…')];
                    }
                }
                $title = trim(preg_replace('/\s+/u', ' ', $pick($insert, ['title', 'heading', 'caption'])) ?? '');
                $text = mb_substr($title, 0, 120);
                if (!$items) {
                    continue;
                }
                // An accordion without a usable position goes to the end of the page.
                if (!isset($blocks[$index])) {
                    $index = $lastIndex;
                }
            }
            if (!isset($blocks[$index]) || !in_array($style, self::INSERT_STYLES, true)
                || ($items === [] && ($text === '' || mb_strlen($text) > 700)) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) {
                continue;
            }
            $valid[] = ['after' => '0:' . $index, 'style' => $style, 'text' => $text] + ($items ? ['items' => $items] : []);
        }
        return $valid;
    }

    public static function draftXml(array $snapshot, array $blocks, bool $accordion = false, bool $nativeSuperscripts = false, array $answerGroups = [], bool $closeAccordions = false, array $headings = [], array $mediaMoves = [], array $inserts = [], array $splits = [], bool $tidy = false): string
    {
        $document = $snapshot['document'];
        $pageElements = iterator_to_array($document->documentElement->childNodes);
        $pageElements = array_values(array_filter($pageElements, static fn($node): bool => $node instanceof DOMElement));
        if ($closeAccordions) {
            foreach (self::accordionsToClose($document) as $tabs) {
                $tabs->setAttribute('Behavior', 'AllClosed');
            }
        }
        $groups = $accordion ? ($answerGroups ?: self::solutionGroups($snapshot)) : [];
        $createdSections = [];
        $restyle = static function (int $index, int|string $format) use (&$createdSections, $document, &$snapshot): void {
            if (is_int($format)) {
                $snapshot['paragraphs'][$index]->setAttribute('Characteristic', 'Headline' . $format);
            } else {
                $content = $snapshot['paragraphs'][$index]->parentNode;
                $enclosing = $content->parentNode;
                if ($enclosing instanceof DOMElement && $enclosing->tagName === 'Section' && !in_array($enclosing, $createdSections, true)) {
                    if ($enclosing->getAttribute('Characteristic') === $format) {
                        return;
                    }
                    // Split the existing block: the paragraph leaves it, the following paragraphs keep the old style.
                    $outer = $enclosing->parentNode;
                    $following = [];
                    for ($node = $content->nextSibling; $node !== null; $node = $node->nextSibling) {
                        $following[] = $node;
                    }
                    $outer->parentNode->insertBefore($content, $outer->nextSibling);
                    if (array_filter($following, static fn($node): bool => $node instanceof DOMElement)) {
                        $tailWrapper = $document->createElement('PageContent');
                        $tail = $tailWrapper->appendChild($document->createElement('Section'));
                        $tail->setAttribute('Characteristic', $enclosing->getAttribute('Characteristic'));
                        foreach ($following as $node) {
                            $tail->appendChild($node);
                        }
                        $outer->parentNode->insertBefore($tailWrapper, $content->nextSibling);
                    }
                    if ($enclosing->firstElementChild === null) {
                        $outer->parentNode->removeChild($outer);
                    }
                }
                if ($format === 'Standard') {
                    return;
                }
                // Consecutive paragraphs given the same block style form one block, e.g. a task and its answer lines.
                $previous = $content->previousElementSibling;
                $previousSection = $previous?->firstElementChild;
                if ($previousSection instanceof DOMElement && $previousSection->tagName === 'Section'
                    && in_array($previousSection, $createdSections, true)
                    && $previousSection->getAttribute('Characteristic') === $format) {
                    $previousSection->appendChild($content);
                } else {
                    $wrapper = $document->createElement('PageContent');
                    $section = $wrapper->appendChild($document->createElement('Section'));
                    $section->setAttribute('Characteristic', $format);
                    $content->parentNode->insertBefore($wrapper, $content);
                    $section->appendChild($content);
                    $createdSections[] = $section;
                }
            }
        };
        // A paragraph that the proposal splits gets new sibling paragraphs, each with its own block style.
        $splitStyles = [];
        foreach ($splits as $index => $parts) {
            $previous = $snapshot['paragraphs'][$index]->parentNode;
            $blocks[$index]['text'] = $parts[0]['text'];
            $headings[$index] = $parts[0]['style'];
            foreach (array_slice($parts, 1) as $part) {
                $content = $document->createElement('PageContent');
                $paragraph = $content->appendChild($document->createElement('Paragraph'));
                $paragraph->setAttribute('Characteristic', 'Standard');
                $paragraph->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
                ilLearningPageAssistantLearningModule::appendLabeledText($paragraph, $part['text'], $nativeSuperscripts);
                $previous->parentNode->insertBefore($content, $previous->nextSibling);
                $previous = $content;
                $snapshot['paragraphs'][] = $paragraph;
                $splitStyles[array_key_last($snapshot['paragraphs'])] = $part['style'];
            }
        }
        foreach ($blocks as $index => $block) {
            if (isset($headings[$index])) {
                $restyle($index, $headings[$index]);
            }
            if ($block['text'] === $snapshot['draft']['blocks'][$index]['text']) {
                continue;
            }
            $paragraph = $snapshot['paragraphs'][$index];
            $preserveScriptFormatting = $paragraph->childElementCount > 0;
            if ($block['text'] === '') {
                $content = $paragraph->parentNode;
                $container = $content->parentNode;
                $container->removeChild($content);
                // A text block that loses its last paragraph is removed as well.
                if ($container instanceof DOMElement && $container->tagName === 'Section' && $container->firstElementChild === null) {
                    $container->parentNode->parentNode->removeChild($container->parentNode);
                }
                continue;
            }
            while ($paragraph->firstChild !== null) {
                $paragraph->removeChild($paragraph->firstChild);
            }
            if (!self::labelledLines($block['text'])) {
                ilLearningPageAssistantLearningModule::appendParagraphText(
                    $paragraph, $block['text'], $nativeSuperscripts || $preserveScriptFormatting
                );
                continue;
            }
            // Several labelled lines (goal, time, form of work) become separate paragraphs instead of one block of text.
            $previous = $paragraph->parentNode;
            foreach (self::labelledLines($block['text']) as $number => $line) {
                $target = $paragraph;
                if ($number > 0) {
                    $content = $document->createElement('PageContent');
                    $target = $content->appendChild($document->createElement('Paragraph'));
                    $target->setAttribute('Characteristic', $paragraph->getAttribute('Characteristic') ?: 'Standard');
                    $target->setAttribute('Language', $paragraph->getAttribute('Language') ?: ilLearningPageAssistantContentLanguage::attribute());
                    $previous->parentNode->insertBefore($content, $previous->nextSibling);
                    $previous = $content;
                }
                ilLearningPageAssistantLearningModule::appendLabeledText($target, $line, $nativeSuperscripts || $preserveScriptFormatting);
            }
        }
        foreach ($splitStyles as $index => $style) {
            $restyle($index, $style);
        }
        // Unchanged paragraphs with several labelled lines are divided the same way when the draft asks for it.
        foreach ($tidy ? $blocks : [] as $index => $block) {
            if ($block['text'] !== $snapshot['draft']['blocks'][$index]['text'] || !self::labelledLines($block['text'])
                || !isset($snapshot['paragraphs'][$index]) || $snapshot['paragraphs'][$index]->parentNode === null) {
                continue;
            }
            $paragraph = $snapshot['paragraphs'][$index];
            if ($paragraph->childElementCount !== $paragraph->getElementsByTagName('br')->length) {
                continue;
            }
            while ($paragraph->firstChild !== null) {
                $paragraph->removeChild($paragraph->firstChild);
            }
            $previous = $paragraph->parentNode;
            foreach (self::labelledLines($block['text']) as $number => $line) {
                $target = $paragraph;
                if ($number > 0) {
                    $content = $document->createElement('PageContent');
                    $target = $content->appendChild($document->createElement('Paragraph'));
                    $target->setAttribute('Characteristic', $paragraph->getAttribute('Characteristic') ?: 'Standard');
                    $target->setAttribute('Language', $paragraph->getAttribute('Language') ?: ilLearningPageAssistantContentLanguage::attribute());
                    $previous->parentNode->insertBefore($content, $previous->nextSibling);
                    $previous = $content;
                }
                ilLearningPageAssistantLearningModule::appendLabeledText($target, $line, $nativeSuperscripts);
            }
        }
        $lastInserted = [];
        foreach ($inserts as $insert) {
            $anchor = $snapshot['paragraphs'][(int) substr($insert['after'], 2)] ?? null;
            while ($anchor instanceof DOMElement && $anchor->parentNode instanceof DOMElement && $anchor->parentNode !== $document->documentElement) {
                $anchor = $anchor->parentNode;
            }
            if (!$anchor instanceof DOMElement || $anchor->parentNode !== $document->documentElement) {
                continue;
            }
            $anchor = $lastInserted[$insert['after']] ?? $anchor;
            if ($insert['style'] === 'Accordion') {
                $nodes = [];
                if ($insert['text'] !== '') {
                    $heading = $document->createElement('PageContent');
                    $paragraph = $heading->appendChild($document->createElement('Paragraph'));
                    $paragraph->setAttribute('Characteristic', 'Headline3');
                    $paragraph->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
                    $paragraph->appendChild($document->createTextNode($insert['text']));
                    $nodes[] = $heading;
                }
                $container = $document->createElement('PageContent');
                $tabs = $container->appendChild($document->createElement('Tabs'));
                $tabs->setAttribute('Type', 'VerticalAccordion');
                $tabs->setAttribute('Behavior', 'AllClosed');
                foreach ($insert['items'] as $item) {
                    $tab = $tabs->appendChild($document->createElement('Tab'));
                    foreach (preg_split('/\R/u', $item['text'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
                        $content = $tab->appendChild($document->createElement('PageContent'));
                        $paragraph = $content->appendChild($document->createElement('Paragraph'));
                        $paragraph->setAttribute('Characteristic', 'Standard');
                        $paragraph->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
                        ilLearningPageAssistantLearningModule::appendLabeledText($paragraph, $line, $nativeSuperscripts);
                    }
                    $tab->appendChild($document->createElement('TabCaption'))->appendChild($document->createTextNode($item['caption']));
                }
                $nodes[] = $container;
                foreach ($nodes as $node) {
                    $document->documentElement->insertBefore($node, $anchor->nextSibling);
                    $anchor = $node;
                }
                $lastInserted[$insert['after']] = $container;
                continue;
            }
            $wrapper = $document->createElement('PageContent');
            $section = $wrapper->appendChild($document->createElement('Section'));
            $section->setAttribute('Characteristic', $insert['style']);
            foreach (preg_split('/\R/u', $insert['text'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
                $content = $section->appendChild($document->createElement('PageContent'));
                $paragraph = $content->appendChild($document->createElement('Paragraph'));
                $paragraph->setAttribute('Characteristic', 'Standard');
                $paragraph->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
                ilLearningPageAssistantLearningModule::appendLabeledText($paragraph, $line, $nativeSuperscripts);
            }
            $document->documentElement->insertBefore($wrapper, $anchor->nextSibling);
            $lastInserted[$insert['after']] = $wrapper;
        }
        foreach ($groups as $answers) {
            $heading = array_shift($answers);
            $label = $heading === null ? null : $snapshot['paragraphs'][$heading]->parentNode;
            $container = $document->createElement('PageContent');
            $tabs = $container->appendChild($document->createElement('Tabs'));
            $tabs->setAttribute('Type', 'VerticalAccordion');
            $tabs->setAttribute('Behavior', 'AllClosed');
            $tab = $tabs->appendChild($document->createElement('Tab'));
            $answerNodes = array_map(static function (int|string $answer) use ($snapshot, $document): DOMElement {
                if (is_int($answer)) {
                    return $snapshot['paragraphs'][$answer]->parentNode;
                }
                foreach ($document->documentElement->childNodes as $node) {
                    if ($node instanceof DOMElement && $node->getAttribute('PCID') === $answer
                        && $node->firstElementChild?->tagName === 'Table') {
                        return $node;
                    }
                }
                throw new RuntimeException('Solution table could not be located');
            }, $answers);
            if ($label === null) {
                $document->documentElement->insertBefore($container, $answerNodes[0]);
            }
            foreach ($answerNodes as $answerNode) {
                $tab->appendChild($answerNode);
            }
            $tab->appendChild($document->createElement('TabCaption'))->appendChild(
                $document->createTextNode($heading === null ? ilLearningPageAssistantPlugin::pageText('saved_page_solution_caption')
                    : (self::solutionCaption($blocks[$heading]['text']) ?? rtrim($blocks[$heading]['text'], ': ')))
            );
            if ($label !== null) {
                $document->documentElement->replaceChild($container, $label);
            }
        }
        // Formulas in plain paragraphs, including ones saved earlier, are brought into ILIAS notation.
        foreach (iterator_to_array((new DOMXPath($document))->query('//Paragraph')) as $paragraph) {
            $text = '';
            foreach ($paragraph->childNodes as $part) {
                if ($part instanceof DOMText) {
                    $text .= $part->nodeValue;
                } elseif ($part instanceof DOMElement && $part->tagName === 'br' && !$part->hasChildNodes()) {
                    $text .= "\n";
                } else {
                    continue 2;
                }
            }
            if (!preg_match('~\\\\\(|\\\\\[|\[\\\\/tex\]|\[tex\]~i', $text)) {
                continue;
            }
            $text = preg_replace('~\[tex\].*?\[/tex\](*SKIP)(*F)|\\\\\[(.+?)\\\\\]~is', '[tex]$1[/tex]', $text) ?? $text;
            while ($paragraph->firstChild !== null) {
                $paragraph->removeChild($paragraph->firstChild);
            }
            ilLearningPageAssistantLearningModule::appendParagraphText($paragraph, $text, $nativeSuperscripts);
        }
        ilLearningPageAssistantLearningModule::attachTaskNumbers($document);
        ilLearningPageAssistantLearningModule::attachAnswerScaffolds($document);
        ilLearningPageAssistantLearningModule::markArticleHeadings($document);
        ilLearningPageAssistantLearningModule::placeCaptionedMaterial($document);
        ilLearningPageAssistantLearningModule::mergeBulletLists($document);
        foreach ($mediaMoves as $imageId => $beforeId) {
            $image = $pageElements[(int) substr($imageId, 2)];
            $anchor = $pageElements[(int) substr($beforeId, 2)];
            while ($anchor->parentNode instanceof DOMElement && $anchor->parentNode !== $document->documentElement) {
                $anchor = $anchor->parentNode;
            }
            if ($anchor->parentNode !== $document->documentElement || $image->parentNode !== $document->documentElement) {
                continue;
            }
            $document->documentElement->insertBefore($image, $anchor);
        }
        $xml = $document->saveXML($document->documentElement);
        if ($xml === false) {
            throw new RuntimeException('Could not serialize the page');
        }
        return $xml;
    }

    public static function layout(array $snapshot): array
    {
        $layout = [];
        $index = 0;
        $xpath = new DOMXPath($snapshot['document']);
        foreach ($xpath->query('/PageObject/*') as $node) {
            $element = $node->firstElementChild;
            $layout['p:' . $index++] = [
                'type' => $element?->tagName ?? '',
                'style' => $element?->getAttribute('Characteristic') ?? '',
                'text' => self::layoutText($node),
                'textIds' => [],
            ];
        }
        foreach ($snapshot['paragraphs'] as $index => $paragraph) {
            $node = $paragraph;
            while ($node->parentNode !== $snapshot['document']->documentElement) {
                $node = $node->parentNode;
            }
            $position = 0;
            for ($sibling = $node->previousElementSibling; $sibling; $sibling = $sibling->previousElementSibling) {
                $position++;
            }
            $layout['p:' . $position]['textIds'][] = '0:' . $index;
        }
        return $layout;
    }

    /**
     * Short text of a page element for the review. Line breaks stay visible and a shortened text is marked.
     */
    private static function layoutText(DOMNode $node): string
    {
        $copy = $node->cloneNode(true);
        foreach (iterator_to_array((new DOMXPath($node->ownerDocument))->query('.//br', $copy) ?: []) as $break) {
            $break->parentNode->replaceChild($node->ownerDocument->createTextNode("\n"), $break);
        }
        $parts = [];
        foreach ((new DOMXPath($node->ownerDocument))->query('.//Paragraph|.//TabCaption', $copy) ?: [] as $paragraph) {
            $parts[] = trim($paragraph->textContent);
        }
        $text = trim(preg_replace('/[ \t]+/u', ' ', $parts ? implode("\n", $parts) : $copy->textContent) ?? '');
        return mb_strlen($text) > 220 ? mb_substr($text, 0, 220) . ' […]' : $text;
    }

    public static function validMediaMoves(mixed $moves, array $layout): array
    {
        $valid = [];
        // Images and accordions (e.g. a solution) can be moved before another page element.
        foreach (is_array($moves) ? array_slice($moves, 0, 20, true) : [] as $element => $before) {
            if (is_string($before) && $before !== $element && in_array($layout[$element]['type'] ?? null, ['MediaObject', 'Tabs'], true)
                && in_array($layout[$before]['type'] ?? null, ['Paragraph', 'Section', 'Table', 'MediaObject', 'Tabs'], true)) {
                $valid[$element] = $before;
            }
        }
        return $valid;
    }

    /** The lines of a paragraph if at least two of them start with a short label such as "Zeit:", otherwise none. */
    public static function labelledLines(string $text): array
    {
        $lines = preg_split('/\R/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $labelled = array_filter($lines, static fn(string $line): bool
            => preg_match(ilLearningPageAssistantLearningModule::LABEL_PATTERN, $line) === 1);
        return count($lines) >= 2 && count($labelled) >= 2 ? array_values($lines) : [];
    }

    /**
     * A paragraph may be deleted if it is a single top-level paragraph, or if it repeats another paragraph of
     * the page almost word for word, e.g. a task that a solution sheet repeats.
     */
    public static function deletable(array $blocks, int $index): bool
    {
        $block = $blocks[$index] ?? null;
        if ($block === null) {
            return false;
        }
        if (!empty($block['removable']) || !empty($block['heading'])) {
            return !empty($block['removable']);
        }
        if (empty($block['restylable'])) {
            return false;
        }
        $normalize = static fn(string $text): string => trim(preg_replace('/\s+/u', ' ',
            preg_replace('/^[\p{L}\h]{0,12}\d+[.):]?\h*/u', '', mb_strtolower($text)) ?? '') ?? '');
        $text = $normalize($block['text']);
        if (mb_strlen($text) < 15) {
            return false;
        }
        foreach ($blocks as $other => $candidate) {
            if ($other === $index || trim($candidate['text'] ?? '') === '') {
                continue;
            }
            similar_text($text, $normalize($candidate['text']), $percent);
            if ($percent >= 80) {
                return true;
            }
        }
        return false;
    }

    /**
     * ILIAS questions need the scripts of the learner view, which the preview does not load; there they would be empty boxes.
     * The preview shows each question as a box with its type and text instead.
     */
    private static function questionPlaceholders(string $xml): string
    {
        global $DIC;
        if (!str_contains($xml, '<Question')) {
            return $xml;
        }
        $document = new DOMDocument('1.0', 'UTF-8');
        if (!$document->loadXML($xml, LIBXML_NONET)) {
            return $xml;
        }
        $types = ['assSingleChoice' => 'single', 'assMultipleChoice' => 'multiple', 'assClozeTest' => 'cloze',
            'assMatchingQuestion' => 'matching', 'assOrderingQuestion' => 'ordering', 'assImagemapQuestion' => 'imagemap'];
        foreach (iterator_to_array($document->getElementsByTagName('Question')) as $question) {
            $id = (int) preg_replace('/^il__qst_/', '', $question->getAttribute('QRef'));
            $text = '';
            $type = '';
            $cloze = '';
            try {
                $db = $DIC->database();
                $row = $db->fetchAssoc($db->queryF('SELECT q.question_text, t.type_tag FROM qpl_questions q '
                    . 'LEFT JOIN qpl_qst_type t ON t.question_type_id = q.question_type_fi WHERE q.question_id = %s', ['integer'], [$id]));
                $text = is_array($row) ? (string) $row['question_text'] : '';
                $type = is_array($row) ? (string) $row['type_tag'] : '';
                if ($type === 'assClozeTest') {
                    $clozeRow = $db->fetchAssoc($db->queryF('SELECT cloze_text FROM qpl_qst_cloze WHERE question_fi = %s', ['integer'], [$id]));
                    $cloze = is_array($clozeRow) ? (string) preg_replace('~\[gap\](.*?)\[/gap\]~u', '___ ($1) ___', (string) $clozeRow['cloze_text']) : '';
                }
            } catch (Throwable) {
            }
            $section = $document->createElement('Section');
            $section->setAttribute('Characteristic', 'Interaction');
            $lines = [ilLearningPageAssistantPlugin::text('ws_question_preview_' . ($types[$type] ?? 'other')), trim(html_entity_decode(strip_tags($text)))];
            if ($cloze !== '') {
                $lines[] = trim(html_entity_decode(strip_tags($cloze)));
            }
            foreach (array_filter($lines) as $line) {
                $paragraph = $section->appendChild($document->createElement('PageContent'))->appendChild($document->createElement('Paragraph'));
                $paragraph->setAttribute('Characteristic', 'Standard');
                $paragraph->setAttribute('Language', ilLearningPageAssistantContentLanguage::attribute());
                $paragraph->appendChild($document->createTextNode($line));
            }
            $question->parentNode->replaceChild($section, $question);
        }
        return (string) $document->saveXML($document->documentElement);
    }

    public static function renderDraft(int $refId, int $pageId, string $title, string $xml): string
    {
        global $DIC;
        $page = new class ($pageId) extends ilLMPage {
            public function getRenderedTime(): string
            {
                return '';
            }

            public function writeRenderedContent(string $a_content, string $a_md5): void
            {
                // A draft must not replace the saved page's rendering cache.
            }
        };
        $page->setXMLContent(self::questionPlaceholders($xml));
        $gui = new class ($pageId) extends ilLMPageGUI {
            protected function addResourcesToTemplate(ilGlobalTemplateInterface $tpl): void
            {
                // Interactive editor and assessment actions are unavailable in a draft preview.
            }
        };
        $gui->setPageObject($page);
        $gui->setOutputMode(ilPageObjectGUI::PRESENTATION);
        $gui->setTemplateOutput(false);
        $gui->setPresentationTitle($title);
        $gui->setProfileBackUrl('#');
        $gui->setFileDownloadLink('#');
        $gui->setFullscreenLink('#');
        $gui->setSourcecodeDownloadScript('#');
        $gui->setStyleId($DIC->contentStyle()->domain()->styleForRefId($refId)->getEffectiveStyleId());
        return $gui->showPage();
    }

    /**
     * Turns the HTML that ILIAS renders for learners into a short reading-order outline for the review.
     */
    public static function learnerOutline(string $html): array
    {
        $document = new DOMDocument();
        if (trim($html) === '' || !@$document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }
        $lines = [];
        $buffer = '';
        $flush = static function () use (&$buffer, &$lines): void {
            $text = trim(preg_replace('/\s+/u', ' ', $buffer) ?? '');
            if ($text !== '') {
                $lines[] = mb_strlen($text) > 600 ? mb_substr($text, 0, 600) . ' […]' : $text;
            }
            $buffer = '';
        };
        $walk = static function (DOMNode $node) use (&$walk, &$buffer, &$lines, $flush): void {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMText) {
                    $buffer .= $child->textContent;
                    continue;
                }
                if (!$child instanceof DOMElement || in_array($child->tagName, ['script', 'style', 'noscript', 'template', 'button'], true)) {
                    continue;
                }
                $class = ' ' . $child->getAttribute('class') . ' ';
                // Dialogs and controls of the ILIAS page (close, full screen) are not page content.
                if ($child->getAttribute('role') === 'dialog' || $child->getAttribute('aria-hidden') === 'true'
                    || preg_match('/\b(?:modal|il-modal|ilNoDisplay|sr-only)\b/', $class)) {
                    continue;
                }
                if ($child->tagName === 'img') {
                    $flush();
                    $alt = trim($child->getAttribute('alt'));
                    $lines[] = $alt !== '' ? ilLearningPageAssistantPlugin::content('review_image_alt', mb_substr($alt, 0, 120)) : ilLearningPageAssistantPlugin::content('review_image');
                    continue;
                }
                if (preg_match('/^h[1-6]$/', $child->tagName)) {
                    $flush();
                    $lines[] = ilLearningPageAssistantPlugin::content('review_heading', substr($child->tagName, 1))
                        . ' ' . trim(preg_replace('/\s+/u', ' ', $child->textContent) ?? '');
                    continue;
                }
                if (str_contains($class, ' il_VAccordionToggleDef ') || str_contains($class, ' il_HAccordionToggleDef ')) {
                    $flush();
                    $content = $child->nextSibling;
                    while ($content !== null && !$content instanceof DOMElement) {
                        $content = $content->nextSibling;
                    }
                    $closed = $content instanceof DOMElement && str_contains(' ' . $content->getAttribute('class') . ' ', ' ilAccHideContent ');
                    $lines[] = ilLearningPageAssistantPlugin::text($closed ? 'review_accordion_closed' : 'review_accordion_open') . ' '
                        . trim(preg_replace('/\s+/u', ' ', $child->textContent) ?? '');
                    continue;
                }
                $section = preg_match('/\bilc_section_(\w+)/', $class, $match) ? $match[1] : null;
                $block = in_array($child->tagName, ['div', 'p', 'li', 'tr', 'td', 'th', 'figure', 'figcaption', 'section', 'table', 'ul', 'ol', 'br'], true);
                if ($block || $section !== null) {
                    $flush();
                }
                if ($section !== null) {
                    $lines[] = ilLearningPageAssistantPlugin::content('review_block_start', isset(ilLearningPageAssistantLearningModule::CALLOUT_STYLES[$section])
                        ? ilLearningPageAssistantPlugin::text(ilLearningPageAssistantLearningModule::CALLOUT_STYLES[$section]) : $section);
                }
                $walk($child);
                if ($block || $section !== null) {
                    $flush();
                }
                if ($section !== null) {
                    $lines[] = ilLearningPageAssistantPlugin::content('review_block_end');
                }
            }
        };
        $walk($document->getElementsByTagName('body')->item(0) ?? $document);
        $flush();
        $result = [];
        $bytes = 0;
        foreach ($lines as $line) {
            $bytes += strlen($line);
            if ($bytes > 20000 || count($result) >= 400) {
                break;
            }
            $result[] = $line;
        }
        return $result;
    }

    public static function read(int $refId, int $pageId): array
    {
        if ($pageId <= 0 || !ilLearningPageAssistantLearningModule::canAppendPages($refId)
            || ilLMObject::_lookupContObjID($pageId) !== ilObject::_lookupObjId($refId)
            || ilLMObject::_lookupType($pageId) !== 'pg') {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('saved_page_unavailable'));
        }
        ilLearningPageAssistantLearningModule::ensurePageObject($refId, $pageId);
        $page = new ilLMPage($pageId);
        $xml = $page->getXMLContent();
        $document = new DOMDocument();
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false
            || !$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('saved_page_unavailable'));
        }
        $paragraphs = [];
        $blocks = [];
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('/PageObject/PageContent/Paragraph | /PageObject/PageContent/Section/PageContent/Paragraph') as $node) {
            $text = '';
            foreach ($node->childNodes as $part) {
                if ($part instanceof DOMText) {
                    $text .= $part->textContent;
                } elseif ($part instanceof DOMElement && $part->tagName === 'br' && !$part->hasChildNodes()) {
                    $text .= "\n";
                } elseif ($part instanceof DOMElement && $part->childElementCount === 0
                    && ($part->tagName === 'Sup' && preg_match('/^(?:[+-]?\d+|[a-z])$/iD', $part->textContent)
                        || $part->tagName === 'Sub' && str_ends_with($text, 'Σ')
                            && preg_match('/^[a-z]=[+-]?\d+$/iD', $part->textContent)
                        || $part->tagName === 'Sub' && preg_match('/[\p{L}\p{N})\]]$/u', $text)
                            && preg_match('/^[^{}]{1,8}$/uD', $part->textContent))) {
                    $text .= ($part->tagName === 'Sub' ? '_{' : '^{') . $part->textContent . '}';
                } else {
                    continue 2;
                }
            }
            $text = trim($text);
            if ($text === '' || strlen($text) > 12000) {
                continue;
            }
            $heading = preg_match('/^Headline([1-3])$/', $node->getAttribute('Characteristic'), $matches)
                ? (int) $matches[1] : 0;
            $blocks[] = [
                'text' => $text, 'heading' => $heading, 'callout' => '', 'imageIds' => [],
                'pcid' => $node->parentNode->getAttribute('PCID'),
                // Top-level paragraphs and headings may be deleted, e.g. a print label such as a sheet number.
                'removable' => $node->parentNode->parentNode === $document->documentElement
                    && $node->parentNode->childElementCount === 1,
                // Paragraphs inside a text block may be given another block style; the block is split for that.
                'block' => $node->parentNode->parentNode instanceof DOMElement && $node->parentNode->parentNode->tagName === 'Section'
                    ? $node->parentNode->parentNode->getAttribute('Characteristic') : '',
                'restylable' => $heading === 0 && $node->parentNode->childElementCount === 1,
            ];
            $paragraphs[] = $node;
        }
        if (!$blocks || count($blocks) > 160 || strlen(implode('', array_column($blocks, 'text'))) > 30000) {
            throw new InvalidArgumentException(ilLearningPageAssistantPlugin::text('saved_page_no_editable_text'));
        }
        $title = (new ilLMPageObject(new ilObjLearningModule($refId, true), $pageId))->getTitle();
        return [
            'page' => $page, 'document' => $document, 'paragraphs' => $paragraphs,
            'version' => hash('sha256', $xml), 'draft' => ['title' => $title, 'blocks' => $blocks],
        ];
    }
}
