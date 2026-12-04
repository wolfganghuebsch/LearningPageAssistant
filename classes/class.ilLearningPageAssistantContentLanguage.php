<?php

declare(strict_types=1);

/**
 * The language of a learning page's content, kept apart from the language of the user.
 *
 * A French worksheet stays French when a German teacher works on it: the prompts and the chat follow the teacher's
 * language, everything written onto the page follows the page's language. This class
 * - finds the language of a text with the AI (chain "content_language_detection": the language the sheet addresses
 *   the learners in) and records it per page (ilLearningPageAssistantPageLevel);
 * - holds the language of the page the current request works on (use()), so that
 *   - the chains can name it: the placeholder {content_language} in a prompt becomes its name
 *     (see ilLearningPageAssistantChains::build());
 *   - texts the plugin itself writes onto the page come from the prompt set of that language
 *     (ilLearningPageAssistantPlugin::pageText());
 *   - new page elements are marked with it (attribute "Language", see attribute()).
 * The code holds no words of any language for this; the AI decides.
 */
final class ilLearningPageAssistantContentLanguage
{
    /** Characters of a text the AI sees to find its language. */
    private const SAMPLE = 3000;

    private static string $current = '';

    /** The language the current request writes page content in, or '' if no page is known yet. */
    public static function current(): string
    {
        return self::$current;
    }

    /** Sets the language of the content the current request writes (an ISO 639-1 code). */
    public static function use(string $language): void
    {
        self::$current = self::normalize($language);
    }

    /**
     * The language of a page: as recorded, or found from the page's text (and then recorded). Sets it as the current
     * language. '' if it cannot be found (no text, no AI).
     */
    public static function forPage(int $pageId): string
    {
        $language = ilLearningPageAssistantPageLevel::pageLanguage($pageId);
        if ($language === '' && $pageId > 0) {
            $xml = (string) (new ilLMPage($pageId))->getXMLContent();
            $language = self::detect(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(
                (string) preg_replace('/<[^>]+>/', ' ', $xml)), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
            if ($language !== '') {
                ilLearningPageAssistantPageLevel::setPageLanguage($pageId, $language);
            }
        }
        self::use($language);
        return $language;
    }

    /**
     * The language of a text, as an ISO 639-1 code, found by the AI with the chain "content_language_detection";
     * '' if the text is empty or the AI gives no valid code.
     */
    public static function detect(string $text): string
    {
        $sample = trim(mb_substr($text, 0, self::SAMPLE));
        if ($sample === '') {
            return '';
        }
        $key = ilLearningPageAssistantCredential::load();
        if ($key === null) {
            return '';
        }
        try {
            $result = ilLearningPageAssistantAi::send([
                'model' => ilLearningPageAssistantPlugin::aiModel(), 'store' => false, 'max_output_tokens' => 200,
                'instructions' => ilLearningPageAssistantChains::build('content_language_detection'),
                'input' => ilLearningPageAssistantPlugin::JSON_MODE_MARKER . "\n" . json_encode(['text' => $sample], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'text' => ['format' => ['type' => 'json_object']],
            ], 30, null, $key);
        } catch (Throwable $error) {
            ilLearningPageAssistantLog::warning('Content language not found: ' . $error->getMessage());
            return '';
        }
        $answer = $result['raw'] !== null ? json_decode((string) $result['text'], true) : null;
        $language = self::normalize(is_array($answer) && is_string($answer['language'] ?? null) ? $answer['language'] : '');
        ilLearningPageAssistantLog::info('Content language found: ' . ($language !== '' ? $language : '(none)'));
        return $language;
    }

    /**
     * The name of a language for the AI ("Französisch (fr)"), in the language of the user; the code alone if ILIAS has
     * no name for it.
     */
    public static function name(string $language): string
    {
        global $DIC;
        if ($language === '') {
            return '';
        }
        $name = isset($DIC['lng']) ? (string) $DIC->language()->txt('meta_l_' . $language) : '';
        return $name === '' || str_starts_with($name, '-') ? $language : $name . ' (' . $language . ')';
    }

    /**
     * The value of the attribute "Language" of new page elements: the current content language, otherwise the
     * language of the user.
     */
    public static function attribute(): string
    {
        return self::$current !== '' ? self::$current : ilLearningPageAssistantPromptStore::language();
    }

    /** An ISO 639-1 code (two lower-case letters), or ''. */
    private static function normalize(string $language): string
    {
        $language = strtolower(trim($language));
        return preg_match('/^[a-z]{2}$/D', $language) === 1 ? $language : '';
    }
}
