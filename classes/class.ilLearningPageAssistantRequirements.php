<?php

declare(strict_types=1);

/**
 * Checks the server for the programs and PHP extensions that the plugin needs, so that the administration can show
 * which ones are missing and how to install them.
 *
 * The plugin runs command-line programs for the PDF import (Poppler, Tesseract, ZBar). They are not part of PHP or
 * ILIAS and have to be installed on the web server. Package names are those of Debian and Ubuntu, the most common
 * systems for ILIAS; the administration names them together with a ready-made install command.
 */
final class ilLearningPageAssistantRequirements
{
    /**
     * Programs the plugin runs: program => [Debian/Ubuntu package, language variable of its purpose, required].
     * A required program is needed for any PDF import; an optional one only for a part of it.
     */
    private const PROGRAMS = [
        'timeout' => ['coreutils', 'requirements_purpose_timeout', true],
        'pdfinfo' => ['poppler-utils', 'requirements_purpose_pdf_text', true],
        'pdftotext' => ['poppler-utils', 'requirements_purpose_pdf_text', true],
        'pdftohtml' => ['poppler-utils', 'requirements_purpose_pdf_text', true],
        'pdftoppm' => ['poppler-utils', 'requirements_purpose_pdf_pages', true],
        'pdfimages' => ['poppler-utils', 'requirements_purpose_pdf_images', true],
        'tesseract' => ['tesseract-ocr', 'requirements_purpose_ocr', true],
        'zbarimg' => ['zbar-tools', 'requirements_purpose_qr', false],
    ];


    /** PHP extensions the plugin uses: extension => language variable of its purpose. */
    private const PHP_EXTENSIONS = [
        'curl' => 'requirements_purpose_ai',
        'sodium' => 'requirements_purpose_credentials',
        'mbstring' => 'requirements_purpose_text',
        'dom' => 'requirements_purpose_text',
        'zip' => 'requirements_purpose_word',
        'gd' => 'requirements_purpose_images',
        'imagick' => 'requirements_purpose_images',
    ];

    /**
     * The result of all checks.
     *
     * @return array{
     *     programs: list<array{name: string, package: string, purpose: string, required: bool, found: bool}>,
     *     languages: list<array{name: string, package: string, found: bool}>,
     *     extensions: list<array{name: string, purpose: string, found: bool}>,
     *     packages: list<string>
     * }
     */
    public static function check(): array
    {
        $programs = [];
        $packages = [];
        foreach (self::PROGRAMS as $name => [$package, $purpose, $required]) {
            $found = self::findProgram($name) !== null;
            $programs[] = ['name' => $name, 'package' => $package, 'purpose' => $purpose, 'required' => $required, 'found' => $found];
            if (!$found) {
                $packages[] = $package;
            }
        }
        $installed = self::ocrLanguages();
        $languages = [];
        // The language packs the OCR is set to use (ilLearningPageAssistantPdf::ocrLanguages()); Debian names their
        // packages "tesseract-ocr-<code>".
        foreach (array_map(static fn(string $code): string => 'tesseract-ocr-' . str_replace('_', '-', $code),
            array_combine($codes = explode('+', ilLearningPageAssistantPdf::ocrLanguages()), $codes)) as $code => $package) {
            $found = in_array($code, $installed, true);
            $languages[] = ['name' => $code, 'package' => $package, 'found' => $found];
            if (!$found) {
                $packages[] = $package;
            }
        }
        $extensions = [];
        foreach (self::PHP_EXTENSIONS as $name => $purpose) {
            $extensions[] = ['name' => $name, 'purpose' => $purpose, 'found' => extension_loaded($name)];
        }
        return ['programs' => $programs, 'languages' => $languages, 'extensions' => $extensions,
            'packages' => array_values(array_unique($packages))];
    }

    /** The full path of a program found in the search path of the web server, or null. */
    private static function findProgram(string $name): ?string
    {
        $path = getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
        foreach (explode(PATH_SEPARATOR, $path) as $directory) {
            $file = rtrim($directory, '/') . '/' . $name;
            if ($directory !== '' && is_file($file) && is_executable($file)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * The language packs Tesseract reports as installed, e.g. ["deu", "eng", "osd"].
     *
     * @return list<string>
     */
    private static function ocrLanguages(): array
    {
        $tesseract = self::findProgram('tesseract');
        if ($tesseract === null || !function_exists('proc_open')) {
            return [];
        }
        $process = proc_open([$tesseract, '--list-langs'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return [];
        }
        // Older versions of Tesseract write the list to the error output.
        $output = stream_get_contents($pipes[1]) . "\n" . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        preg_match_all('/^([a-z_]{3,})\s*$/m', $output, $matches);
        return $matches[1];
    }
}
