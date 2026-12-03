<?php

declare(strict_types=1);

/**
 * Regression check of the Learning Page Assistant: shared start-up for the command line scripts of this folder.
 *
 * The scripts run inside the ILIAS container (php on the command line) and drive the real code of the plugin with
 * real AI requests: import of a worksheet, "Musterseite anwenden", "Fehlende Infos ergänzen", "Automatisch
 * optimieren" and "Individuell optimieren". Every step runs in a process of its own, because the plugin answers
 * a request with exit(); the session of the workspace is kept in a file between the steps (see loadSession and
 * saveSession). Every AI request is recorded in the history of the administration like a request of the workspace.
 *
 * Nothing here is part of the plugin itself; ILIAS never loads this folder.
 */

const XLPA_REGRESSION_USER = 6;          // the user the steps run as (the root account of the test server)
const XLPA_REGRESSION_LANGUAGE = 'de';

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!defined('ILIAS_HTTP_PATH')) {
    define('ILIAS_HTTP_PATH', 'http://127.0.0.1:8088');
}
chdir('/var/www/html');
require 'vendor/composer/vendor/autoload.php';
ilContext::init(ilContext::CONTEXT_CRON);
$_COOKIE['ilClientId'] = 'ilias';
ilInitialisation::initILIAS();
global $DIC;
$DIC->user()->setId(XLPA_REGRESSION_USER);
$DIC->offsetUnset('lng');
$DIC['lng'] = new ilLanguage(XLPA_REGRESSION_LANGUAGE);
$GLOBALS['lng'] = $DIC['lng'];
@set_time_limit(0);

/** Folder for fixtures, sessions and results: in the ILIAS data directory, outside the web root and outside git. */
function xlpa_regression_dir(string ...$parts): string
{
    $dir = rtrim(ilFileUtils::getDataDir(), '/') . '/xlpa_regression' . ($parts ? '/' . implode('/', $parts) : '');
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return $dir;
}

function xlpa_regression_json(string $file, mixed $data = null): mixed
{
    if (func_num_args() === 2) {
        file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
        return $data;
    }
    return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
}

/** The session of one test run (case and label) is kept in a file between the processes of the steps. */
function xlpa_regression_load_session(string $run): void
{
    $file = xlpa_regression_dir('sessions') . '/' . $run . '.ser';
    $_SESSION = is_file($file) ? (array) unserialize((string) file_get_contents($file)) : [];
}

function xlpa_regression_save_session(string $run): void
{
    file_put_contents(xlpa_regression_dir('sessions') . '/' . $run . '.ser', serialize($_SESSION ?? []));
}

/** The chat controller without its constructor: the steps call its private request handlers directly. */
function xlpa_regression_gui(): object
{
    return (new ReflectionClass('ilLearningPageAssistantChatGUI'))->newInstanceWithoutConstructor();
}

function xlpa_regression_call(object $gui, string $method, mixed ...$arguments): never
{
    (new ReflectionMethod($gui, $method))->invoke($gui, ...$arguments);
    exit;
}

/**
 * The learning module the test pages are put in ("Regressionstest Lernseiten-Assistent", created once in the
 * repository root). Every run of a case gets a page of its own there, so the pages of the teachers stay untouched.
 */
function xlpa_regression_module(): int
{
    $state = xlpa_regression_json(xlpa_regression_dir() . '/module.json');
    if (is_array($state) && ilObject::_exists((int) $state['ref'], true) && !ilObject::_isInTrash((int) $state['ref'])) {
        return (int) $state['ref'];
    }
    $module = new ilObjLearningModule();
    $module->setType('lm');
    $module->setTitle('Regressionstest Lernseiten-Assistent');
    $module->setDescription('Testseiten der automatischen Regressionsprüfung (tests/regression des Plugins).');
    $module->create();
    $module->createReference();
    $module->putInTree(1);
    $module->setPermissions(1);
    $module->createLMTree();
    $module->addFirstChapterAndPage();
    xlpa_regression_json(xlpa_regression_dir() . '/module.json', ['ref' => $module->getRefId(), 'obj' => $module->getId()]);
    return $module->getRefId();
}

/** A new empty page at the end of the test module, as a teacher creates it before importing a worksheet into it. */
function xlpa_regression_new_page(int $ref, string $title): int
{
    $module = new ilObjLearningModule($ref, true);
    $tree = $module->getLMTree();
    $chapter = 0;
    foreach ($tree->getChilds($tree->getRootId()) as $child) {
        if ($child['type'] === 'st') {
            $chapter = (int) $child['child'];
            break;
        }
    }
    $page = new ilLMPageObject($module);
    $page->setTitle($title);
    $page->setLMId($module->getId());
    $page->create();
    ilLMObject::putInTree($page, $chapter > 0 ? $chapter : $tree->getRootId(), ilTree::POS_LAST_NODE);
    return $page->getId();
}

/** Plain text of a page or draft, one entry per paragraph, with the style of the paragraph and its box. */
function xlpa_regression_paragraphs(string $xml): array
{
    $document = new DOMDocument();
    if ($xml === '' || !@$document->loadXML($xml, LIBXML_NONET)) {
        return [];
    }
    $result = [];
    foreach ((new DOMXPath($document))->query('//Paragraph') as $paragraph) {
        $box = '';
        $inTable = false;
        for ($node = $paragraph->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->tagName === 'Section' && $box === '') {
                $box = $node->getAttribute('Characteristic');
            }
            if ($node->tagName === 'Table' || $node->tagName === 'TableData') {
                $inTable = true;
            }
        }
        // The lines of the paragraph (line breaks of ILIAS are <br/>), for the layout of a quoted e-mail or letter.
        $lines = [''];
        $walk = static function (DOMNode $node) use (&$walk, &$lines): void {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->tagName === 'br') {
                    $lines[] = '';
                } elseif ($child instanceof DOMText) {
                    $lines[array_key_last($lines)] .= $child->data;
                } else {
                    $walk($child);
                    // Items of a list are words apart, not run together.
                    if ($child instanceof DOMElement && $child->tagName === 'SimpleListItem') {
                        $lines[array_key_last($lines)] .= ' ';
                    }
                }
            }
        };
        $walk($paragraph);
        $result[] = [
            'style' => $paragraph->getAttribute('Characteristic'),
            'lines' => array_values(array_filter(array_map(static fn(string $line): string => trim((string) preg_replace('/\s+/u', ' ', $line)), $lines), 'strlen')),
            'box' => $box,
            'table' => $inTable,
            // A line break counts as a space between words.
            'text' => trim((string) preg_replace('/\s+/u', ' ', implode(' ', $lines))),
        ];
    }
    return $result;
}
