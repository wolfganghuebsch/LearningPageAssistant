<?php

declare(strict_types=1);

/**
 * Cleans an SVG drawing that the AI wrote, before it is shown in the chat or stored as a media object.
 *
 * ILIAS 10 has a wrapper for an SVG sanitizer (ilMediaSvgSanitizer), but the library behind it is not installed,
 * so the plugin checks the drawing itself with a whitelist: only plain drawing elements and their presentation
 * attributes stay. Everything else (scripts, event handlers, foreign objects, links to other files, embedded images,
 * style sheets) is removed. The drawing is shown through an <img> element anyway, where browsers run no scripts;
 * the whitelist is a second line of defence for anyone who opens the file directly.
 */
class ilLearningPageAssistantSvg
{
    /** Largest drawing that is accepted, in bytes. */
    public const MAX_BYTES = 200000;

    /** Width in pixels that a drawing gets on the page at most; the height follows the aspect ratio. */
    public const MAX_DISPLAY_WIDTH = 700;

    private const NS = 'http://www.w3.org/2000/svg';
    private const XLINK = 'http://www.w3.org/1999/xlink';

    /** Allowed elements (local names in the SVG namespace). */
    private const ELEMENTS = ['svg', 'g', 'defs', 'title', 'desc', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'path', 'text', 'tspan', 'marker', 'linearGradient', 'radialGradient', 'stop', 'clipPath', 'use', 'symbol'];

    /** Allowed attributes on every allowed element: geometry, text layout and presentation. */
    private const ATTRIBUTES = ['id', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height', 'd', 'points',
        'dx', 'dy', 'rotate', 'transform', 'viewBox', 'preserveAspectRatio', 'fill', 'fill-opacity', 'fill-rule', 'stroke',
        'stroke-width', 'stroke-opacity', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-linecap', 'stroke-linejoin',
        'stroke-miterlimit', 'opacity', 'font-family', 'font-size', 'font-weight', 'font-style', 'text-anchor',
        'dominant-baseline', 'alignment-baseline', 'baseline-shift', 'letter-spacing', 'text-decoration', 'clip-path',
        'clip-rule', 'marker-start', 'marker-mid', 'marker-end', 'markerWidth', 'markerHeight', 'markerUnits', 'refX', 'refY',
        'orient', 'offset', 'stop-color', 'stop-opacity', 'gradientUnits', 'gradientTransform', 'fx', 'fy', 'spreadMethod',
        'clipPathUnits', 'role', 'aria-label', 'aria-hidden', 'lang', 'xml:lang', 'href', 'xlink:href', 'version', 'xmlns',
        'xmlns:xlink'];

    /**
     * The cleaned drawing with its size, or null if it is no usable SVG.
     * @return array{svg: string, width: int, height: int}|null
     */
    public static function sanitize(string $svg): ?array
    {
        $svg = trim($svg);
        // The AI sometimes wraps the drawing in a code fence.
        $svg = preg_replace('/^```(?:svg|xml)?\s*|\s*```$/u', '', $svg) ?? $svg;
        if ($svg === '' || strlen($svg) > self::MAX_BYTES || stripos($svg, '<!DOCTYPE') !== false || stripos($svg, '<!ENTITY') !== false) {
            return null;
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $document->documentElement;
        if (!$loaded || !$root instanceof DOMElement || $root->localName !== 'svg') {
            return null;
        }
        // A drawing without the namespace would show as plain XML; the root gets it, its children are rebuilt below.
        if ($root->namespaceURI !== self::NS) {
            $document = self::withNamespace($root);
            $root = $document->documentElement;
        }
        self::clean($root);
        [$width, $height] = self::size($root);
        if ($width <= 0 || $height <= 0) {
            return null;
        }
        if (!$root->hasAttribute('viewBox')) {
            $root->setAttribute('viewBox', '0 0 ' . $width . ' ' . $height);
        }
        // The file carries its own size, so that ILIAS and browsers show it at the intended proportions.
        $root->setAttribute('width', (string) $width);
        $root->setAttribute('height', (string) $height);
        $root->setAttribute('role', 'img');
        $clean = (string) $document->saveXML($root);
        return ['svg' => '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $clean, 'width' => $width, 'height' => $height];
    }

    /** Width and height on the page: the size of the drawing, scaled down to at most MAX_DISPLAY_WIDTH. */
    public static function displaySize(int $width, int $height): array
    {
        if ($width <= self::MAX_DISPLAY_WIDTH) {
            return [$width, $height];
        }
        return [self::MAX_DISPLAY_WIDTH, (int) round($height * self::MAX_DISPLAY_WIDTH / $width)];
    }

    /** Removes every element and attribute that is not on the whitelist, recursively. */
    private static function clean(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            /** @var DOMAttr $attribute */
            $name = $attribute->nodeName;
            $value = trim($attribute->value);
            $allowed = in_array($name, self::ATTRIBUTES, true)
                && !preg_match('/javascript:|data:|vbscript:|expression\s*\(|@import/i', $value);
            // Links may only point inside the drawing (markers, gradients, symbols), never to another file.
            if ($allowed && in_array($name, ['href', 'xlink:href'], true)) {
                $allowed = str_starts_with($value, '#');
            }
            // References such as fill="url(#arrow)" may only point inside the drawing too.
            if ($allowed && preg_match_all('/url\(\s*([^)]*)\)/i', $value, $matches)) {
                foreach ($matches[1] as $target) {
                    $allowed = $allowed && str_starts_with(trim($target, " '\""), '#');
                }
            }
            if (!$allowed) {
                $element->removeAttributeNode($attribute);
            }
        }
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                if ($child->namespaceURI === self::NS && in_array($child->localName, self::ELEMENTS, true)) {
                    self::clean($child);
                } else {
                    $element->removeChild($child);
                }
            } elseif (!$child instanceof DOMText) {
                // Comments, processing instructions and CDATA (e.g. style sheets) are dropped.
                $element->removeChild($child);
            }
        }
    }

    /** Size from width/height or, failing that, from the viewBox; percentages and units other than px count as unknown. */
    private static function size(DOMElement $root): array
    {
        $number = static fn(string $value): float => preg_match('/^\s*(\d+(?:\.\d+)?)\s*(px)?\s*$/', $value, $match) ? (float) $match[1] : 0.0;
        $width = $number($root->getAttribute('width'));
        $height = $number($root->getAttribute('height'));
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox'))) ?: [];
        if (count($box) === 4 && is_numeric($box[2]) && is_numeric($box[3]) && (float) $box[2] > 0 && (float) $box[3] > 0) {
            if ($width <= 0 || $height <= 0) {
                // Keep the proportions of the viewBox; a missing side follows from the other.
                $ratio = (float) $box[3] / (float) $box[2];
                if ($width > 0) {
                    $height = $width * $ratio;
                } elseif ($height > 0) {
                    $width = $height / $ratio;
                } else {
                    [$width, $height] = [(float) $box[2], (float) $box[3]];
                }
            }
        }
        // Very small or huge values come from unusual units; such a drawing is shown at a sensible size.
        if ($width > 0 && $height > 0 && ($width < 50 || $width > 3000)) {
            $height = $height * 700 / $width;
            $width = 700;
        }
        return [(int) round($width), (int) round($height)];
    }

    /** A copy of the drawing in which every element is in the SVG namespace. */
    private static function withNamespace(DOMElement $root): DOMDocument
    {
        $document = new DOMDocument();
        $copy = static function (DOMElement $from, DOMNode $to) use (&$copy, $document): void {
            $element = $document->createElementNS(self::NS, $from->localName);
            foreach ($from->attributes as $attribute) {
                if (!str_starts_with($attribute->nodeName, 'xmlns')) {
                    $element->setAttribute($attribute->nodeName, $attribute->value);
                }
            }
            foreach ($from->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $copy($child, $element);
                } elseif ($child instanceof DOMText) {
                    $element->appendChild($document->createTextNode($child->textContent));
                }
            }
            $to->appendChild($element);
        };
        $copy($root, $document);
        return $document;
    }
}
