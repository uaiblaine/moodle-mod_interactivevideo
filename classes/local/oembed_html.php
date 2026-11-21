<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_interactivevideo\local;

/**
 * Cleans the html of a provider's oEmbed answer before the editor stores it as an interaction's embed code.
 *
 * The answer comes from a third party, some of them over plain http, and the iframe content type renders the stored
 * code unfiltered inside the activity page. Core's purifier is not usable here: it drops iframe, which is what nearly
 * every provider answers with. So the markup is parsed and only what runs script in the page is removed:
 *
 * - the elements script, base and meta, with their content;
 * - with their content too, every element whose content the parser here (libxml, HTML 4) and a browser's HTML 5 parser
 *   may read differently, raw text or foreign content: style, svg, math, noscript, template, xmp, plaintext, noembed,
 *   noframes, title and textarea. libxml reads "<svg><style><img onerror=...></style></svg>" as text inside style, which
 *   it would leave as it is, while a browser builds the img; and link, which loads stylesheets and imports;
 * - every attribute whose name begins with "on" (event handlers), and srcdoc (a document that runs with the page's
 *   origin);
 * - every attribute whose value, with whitespace and control characters removed, begins with javascript: or vbscript:.
 *
 * Everything else stays as the provider sent it: iframe, video, audio, object, embed, blockquote and their attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class oembed_html {
    /** @var string[] Elements removed with their content. */
    const REMOVED_ELEMENTS = [
        'script', 'base', 'meta', 'link',
        'style', 'svg', 'math', 'noscript', 'template', 'xmp', 'plaintext', 'noembed', 'noframes', 'title', 'textarea',
    ];

    /** @var string[] URL schemes that run script, as an attribute value may begin with them. */
    const SCRIPT_SCHEMES = ['javascript:', 'vbscript:'];

    /**
     * Clean an oEmbed answer: its html member, when it has one.
     *
     * @param string $body The provider's answer.
     * @return string The answer as JSON with its html cleaned; an empty string when it is not a JSON object, which the
     *     editor treats as a failed lookup.
     */
    public static function clean_response(string $body): string {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return '';
        }
        if (isset($data['html']) && is_string($data['html'])) {
            $data['html'] = self::clean($data['html']);
        }
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Remove what runs script from a fragment of markup (the class docblock lists it).
     *
     * @param string $html The fragment.
     * @return string The fragment cleaned.
     */
    public static function clean(string $html): string {
        if (trim($html) === '') {
            return $html;
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // The encoding declaration makes libxml read UTF-8; the wrapper keeps a fragment of several nodes whole.
        $doc->loadHTML(
            '<?xml encoding="UTF-8"><div>' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $wrapper = $doc->getElementsByTagName('div')->item(0);
        if (!$wrapper) {
            return '';
        }

        foreach (self::REMOVED_ELEMENTS as $name) {
            foreach (iterator_to_array($doc->getElementsByTagName($name)) as $element) {
                $element->parentNode->removeChild($element);
            }
        }
        foreach (iterator_to_array($doc->getElementsByTagName('*')) as $element) {
            foreach (iterator_to_array($element->attributes) as $attribute) {
                if (self::runs_script($attribute->nodeName, $attribute->nodeValue)) {
                    $element->removeAttributeNode($attribute);
                }
            }
        }

        $out = '';
        foreach ($wrapper->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }

    /**
     * Whether an attribute runs script.
     *
     * @param string $name The attribute's name.
     * @param string|null $value Its value, entities decoded.
     * @return bool
     */
    private static function runs_script(string $name, ?string $value): bool {
        $name = \core_text::strtolower($name);
        if (str_starts_with($name, 'on') || $name === 'srcdoc') {
            return true;
        }
        // A browser drops tabs and newlines anywhere in a URL and spaces around it, so "java\tscript:" is javascript:.
        $value = \core_text::strtolower((string) preg_replace('/[\x00-\x20]+/', '', (string) $value));
        foreach (self::SCRIPT_SCHEMES as $scheme) {
            if (str_starts_with($value, $scheme)) {
                return true;
            }
        }
        return false;
    }
}
