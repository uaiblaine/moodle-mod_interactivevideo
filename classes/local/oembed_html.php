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
 * Cleans a provider's oEmbed answer before the editor stores it or a player builds an embed from it.
 *
 * The answer comes from a third party, some of them over plain http, and the iframe content type renders the stored
 * code unfiltered inside the activity page. Core's purifier is not usable here: it drops iframe, which is what nearly
 * every provider answers with. So the markup is parsed and only what runs script in the page, or what a browser's HTML 5
 * parser would read as markup where libxml (HTML 4) reads text, is removed:
 *
 * - every comment and processing instruction: libxml ends "<!-->" and "<!--->" at the next "-->", where a browser ends
 *   them at once and builds what follows, and a browser reads "<?...>" as a comment ending at the first ">";
 * - every child of an iframe: a browser reads an iframe's content as raw text up to "</iframe>", libxml as markup, so
 *   "<iframe><!--</iframe><img onerror=...>--></iframe>" is a comment to libxml and a live img to a browser;
 * - the elements script, base and meta, with their content; dialog and fencedframe (a top-layer surface the provider's
 *   markup could draw over the page); map and area (clickable regions that navigate);
 * - with their content too, every element whose content the two parsers may read differently, raw text or foreign
 *   content: style, svg, math, noscript, template, xmp, plaintext, noembed, noframes, title and textarea. libxml reads
 *   "<svg><style><img onerror=...></style></svg>" as text inside style, which it would leave as it is, while a browser
 *   builds the img; and link, which loads stylesheets and imports;
 * - with their content, every element that submits or embeds an active document: form, input, button, select, option,
 *   textarea, object, embed, frame, frameset, applet and portal. A provider's answer is a player or a card, never a form
 *   (a form posts what the viewer types to the provider's address, or to anyone's) and never a plug-in;
 * - every attribute whose name begins with "on" (event handlers), and srcdoc (a document that runs with the page's
 *   origin);
 * - every attribute whose value, with whitespace and control characters removed, begins with javascript: or vbscript:;
 * - a src, href or data attribute whose value names a scheme other than http or https (data: among them);
 * - a src, href, data, poster, ping, background, cite or longdesc attribute that is not an absolute http
 *   or https address or a protocol-relative one: a relative address would load from this site, which no provider means;
 *   the same for every address of a srcset (comma separated candidates) and of a ping (white space separated), where one
 *   bad address removes the whole attribute;
 * - every action and formaction attribute, since no element that submits a form survives;
 * - every popover, popovertarget, popovertargetaction, command, commandfor, contenteditable and autofocus attribute
 *   (markup that opens or drives an element of the page, edits itself or takes its focus);
 * - every class, style, id, name and data-* attribute. Markup is stored and shown inside the activity page, where the
 *   page's own scripts act on what carries their class names and data-* attributes (a data-href is followed on a
 *   click), and nothing of the plugin reads them from a provider: the size comes from the answer's width and height and
 *   the iframe's own width and height attributes, and the content type sets its own wrapper and style. A name makes the
 *   element a property of document and window (DOM clobbering);
 * - on an iframe, every allow directive whose feature is not in {@see self::ALLOWED_FEATURES}: a provider's player may
 *   autoplay or go full screen, never ask for the camera, the microphone or the location; a referrerpolicy
 *   is kept only when it is one of {@see self::ALLOWED_REFERRER_POLICIES}, else strict-origin-when-cross-origin is set,
 *   and sandbox is kept as given; a referrerpolicy on any other element is held to the same list;
 *
 * Everything else stays as the provider sent it: iframe, video, audio, blockquote and their other attributes.
 *
 * Outside the html, the answer's width and height are kept only as finite non-negative numbers (width may also be the
 * literal "100%"): the iframe content type writes them into a style attribute.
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
        'form', 'input', 'button', 'select', 'option', 'object', 'embed', 'frame', 'frameset', 'applet', 'portal',
        'dialog', 'fencedframe', 'map', 'area',
    ];

    /** @var string[] URL schemes that run script, as an attribute value may begin with them. */
    const SCRIPT_SCHEMES = ['javascript:', 'vbscript:'];

    /** @var string[] Attributes holding an address, which may name only an http or https scheme. */
    const URL_ATTRIBUTES = [
        'src', 'href', 'data', 'poster', 'ping', 'background', 'cite', 'longdesc',
    ];

    /** @var string[] The schemes an address attribute may name. */
    const URL_SCHEMES = ['http', 'https'];

    /** @var string[] Address attributes that must name a host: an absolute http(s) or a protocol-relative address. */
    const ABSOLUTE_URL_ATTRIBUTES = ['src', 'href', 'data', 'poster', 'ping', 'background', 'cite', 'longdesc'];

    /** @var string[] Attributes holding several addresses, each of which must pass the checks of a src. */
    const ADDRESS_LIST_ATTRIBUTES = ['srcset', 'ping'];

    /** @var string[] The features an iframe's allow attribute may delegate to a provider's player. */
    const ALLOWED_FEATURES = [
        'autoplay', 'fullscreen', 'picture-in-picture', 'encrypted-media', 'accelerometer', 'gyroscope',
        'clipboard-write', 'web-share',
    ];

    /** @var string The referrer policy given to an iframe whose provider named none or named a leaking one. */
    const DEFAULT_REFERRER_POLICY = 'strict-origin-when-cross-origin';

    /** @var string[] The referrer policies of a provider's iframe that are kept: none sends the full address of this page. */
    const ALLOWED_REFERRER_POLICIES = ['no-referrer', 'same-origin', 'strict-origin', 'strict-origin-when-cross-origin'];

    /**
     * @var string[] Attributes removed from every element; data-* attributes go as well ({@see self::page_hook()}).
     *
     * action and formaction submit a form, and no element that submits one survives, so they are never needed. The
     * popover and command attributes let markup open or drive an element of this page, contenteditable makes the
     * provider's markup editable and autofocus takes the focus from the page. for and form name an element of this page
     * by its id: a surviving label would activate one of the page's controls, a fieldset or output would join its form.
     */
    const PAGE_HOOK_ATTRIBUTES = [
        'class', 'style', 'id', 'name', 'action', 'formaction',
        'popover', 'popovertarget', 'popovertargetaction', 'command', 'commandfor', 'contenteditable', 'autofocus',
        'for', 'form',
    ];

    /**
     * Clean an oEmbed answer: its html member, when it has one, and its width and height.
     *
     * @param string $body The provider's answer.
     * @return string The answer as JSON, cleaned; an empty string when it is not a JSON object, which the editor treats
     *     as a failed lookup.
     */
    public static function clean_response(string $body): string {
        $data = self::decode_object($body);
        return $data === null ? '' : self::encode(self::clean_answer($data));
    }

    /**
     * Clean a body relayed to a player: a page returned as it is, anything else as clean_response() does.
     *
     * The player's metadata lookup also relays answers that are not oEmbed JSON (the HTML pages Panopto and Viostream
     * answer with), which the player reads itself. A body is a page only when its first character after the white space
     * a browser's trim() strips is "<", which no JSON text begins with; every other body is decoded as an object and
     * relayed only cleaned, and an empty string (a failed lookup) replaces one that cannot be decoded, is too deep, or
     * is an array or a scalar: no player reads those. Deciding on "<" rather than on "{" or "[" means a body a client
     * could still parse as JSON after its own trim() never passes raw.
     *
     * @param string $body The provider's answer.
     * @return string The body unchanged when it is a page, else the object cleaned and encoded again, or an empty string.
     */
    public static function clean_json_body(string $body): string {
        if (self::is_page_shaped($body)) {
            return $body;
        }
        $data = self::decode_object($body);
        return $data === null ? '' : self::encode(self::clean_answer($data));
    }

    /**
     * Whether a body is a page: its first character after leading white space ({@see self::strip_leading()}) is "<".
     *
     * Public because the metadata lookup decides on the same reading which answers may be cached as a page
     * ({@see metadata_lookup}).
     *
     * @param string $body The body.
     * @return bool
     */
    public static function is_page_shaped(string $body): bool {
        return str_starts_with(self::strip_leading($body), '<');
    }

    /**
     * A body without the leading white space JavaScript's String.prototype.trim() strips.
     *
     * The players read the relayed text with trim() before JSON.parse(), so the server must strip at least as much
     * before it decides what kind of body it holds. trim() strips WhiteSpace and LineTerminator of ECMA-262, which are:
     * U+0009 tab, U+000A line feed, U+000B vertical tab, U+000C form feed, U+000D carriage return, U+0020 space,
     * U+00A0 no-break space, U+1680 ogham space mark, U+2000 to U+200A (the en quad to the hair space), U+2028 line
     * separator, U+2029 paragraph separator, U+202F narrow no-break space, U+205F medium mathematical space, U+3000
     * ideographic space and U+FEFF, the byte order mark. "\s" alone would miss most of them.
     *
     * A body that is not valid UTF-8 is matched on a scrubbed copy, since the regex needs valid UTF-8 to run at all: an
     * invalid sequence is not white space to a browser either (it decodes one as U+FFFD), and the scrub changes nothing
     * before the first one, so the length matched there is cut from the body as it came.
     *
     * @param string $body The body.
     * @return string
     */
    private static function strip_leading(string $body): string {
        $readable = mb_check_encoding($body, 'UTF-8') ? $body : mb_scrub($body, 'UTF-8');
        $pattern = '/^[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}'
            . '\x{3000}\x{FEFF}]+/u';
        if (preg_match($pattern, $readable, $match)) {
            return substr($body, strlen($match[0]));
        }
        return $body;
    }

    /**
     * Decode a body that must be a JSON object.
     *
     * Null for anything else, and for an object PHP cannot hold: nested deeper than 512 levels, or with a member
     * whose name begins with a NUL character. A browser decodes both, which is why the callers never relay such a
     * body as it is.
     *
     * @param string $body The body.
     * @return \stdClass|null The object, or null when it is not one or cannot be decoded.
     */
    private static function decode_object(string $body): ?\stdClass {
        $body = self::strip_leading($body);
        if ($body === '' || $body[0] !== '{') {
            return null;
        }
        $data = json_decode($body, false, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        return $data instanceof \stdClass ? $data : null;
    }

    /**
     * Clean the members of a decoded answer that reach markup.
     *
     * @param \stdClass $data The decoded answer.
     * @return \stdClass The same object, cleaned.
     */
    private static function clean_answer(\stdClass $data): \stdClass {
        // Every reader of html expects a string; anything else is dropped rather than relayed as the provider sent it.
        if (property_exists($data, 'html')) {
            if (is_string($data->html)) {
                $data->html = self::clean($data->html);
            } else {
                unset($data->html);
            }
        }
        foreach (['width', 'height'] as $name) {
            if (!property_exists($data, $name)) {
                continue;
            }
            $measure = self::measure($data->{$name}, $name === 'width');
            if ($measure === null) {
                unset($data->{$name});
            } else {
                $data->{$name} = $measure;
            }
        }
        return $data;
    }

    /**
     * A width or height as a finite non-negative number.
     *
     * @param mixed $value The member as decoded.
     * @param bool $fullwidth Whether the literal "100%" is accepted too.
     * @return int|float|string|null The number (a numeric string becomes one), "100%", or null to drop the member.
     */
    private static function measure($value, bool $fullwidth) {
        if ($fullwidth && $value === '100%') {
            return $value;
        }
        if (is_string($value)) {
            $value = trim($value);
            if (!is_numeric($value)) {
                return null;
            }
            $value = 0 + $value;
        }
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_float($value)) {
            return is_finite($value) && $value >= 0 ? $value : null;
        }
        return null;
    }

    /**
     * Encode a cleaned answer.
     *
     * @param \stdClass $data The answer.
     * @return string The JSON.
     */
    private static function encode(\stdClass $data): string {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Remove from a fragment of markup what runs script or parses differently (the class docblock lists it).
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

        // Scoped to the wrapper: the encoding declaration above is a processing instruction of the document itself.
        $xpath = new \DOMXPath($doc);
        foreach (iterator_to_array($xpath->query('.//comment() | .//processing-instruction()', $wrapper)) as $node) {
            $node->parentNode->removeChild($node);
        }
        foreach (iterator_to_array($doc->getElementsByTagName('iframe')) as $iframe) {
            while ($iframe->firstChild) {
                $iframe->removeChild($iframe->firstChild);
            }
        }
        foreach (self::REMOVED_ELEMENTS as $name) {
            foreach (iterator_to_array($doc->getElementsByTagName($name)) as $element) {
                $element->parentNode->removeChild($element);
            }
        }
        foreach (iterator_to_array($doc->getElementsByTagName('*')) as $element) {
            foreach (iterator_to_array($element->attributes) as $attribute) {
                if (
                    self::runs_script($attribute->nodeName, $attribute->nodeValue)
                    || self::foreign_scheme($attribute->nodeName, $attribute->nodeValue)
                    || self::relative_address($attribute->nodeName, $attribute->nodeValue)
                    || self::bad_address_list($attribute->nodeName, $attribute->nodeValue)
                    || self::page_hook($attribute->nodeName)
                ) {
                    $element->removeAttributeNode($attribute);
                }
            }
        }

        foreach (iterator_to_array($doc->getElementsByTagName('iframe')) as $iframe) {
            self::restrict_iframe($iframe);
        }
        // An image or a link sends the referrer too: a policy written on one is held to the same list.
        foreach (iterator_to_array($xpath->query('.//*[@referrerpolicy]', $wrapper)) as $element) {
            self::restrict_referrer_policy($element);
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
        foreach (self::readings($value) as $reading) {
            foreach (self::SCRIPT_SCHEMES as $scheme) {
                if (str_starts_with($reading, $scheme)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether an address attribute names a scheme other than http or https.
     *
     * @param string $name The attribute's name.
     * @param string|null $value Its value, entities decoded.
     * @return bool False for any other attribute, and for a relative or protocol-relative address.
     */
    private static function foreign_scheme(string $name, ?string $value): bool {
        if (!in_array(\core_text::strtolower($name), self::URL_ATTRIBUTES, true)) {
            return false;
        }
        foreach (self::readings($value) as $reading) {
            // The scheme grammar of the URL standard: a letter, then letters, digits, "+", "-" or ".", up to the colon.
            if (
                preg_match('/^([a-z][a-z0-9+.\-]*):/', $reading, $matches)
                && !in_array($matches[1], self::URL_SCHEMES, true)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an address attribute (src, href, data, ...) names no host: neither an absolute http(s) address nor a
     * protocol-relative one.
     *
     * Only a value beginning "//", "http://" or "https://" qualifies: a browser reads "https:/path" or "https:path" on an
     * https page as relative to it, and every other value (a path, a query, an empty value) resolves against this site.
     *
     * @param string $name The attribute's name.
     * @param string|null $value Its value, entities decoded.
     * @return bool False for any other attribute.
     */
    private static function relative_address(string $name, ?string $value): bool {
        if (!in_array(\core_text::strtolower($name), self::ABSOLUTE_URL_ATTRIBUTES, true)) {
            return false;
        }
        foreach (self::readings($value) as $reading) {
            if (!preg_match('~^(https?:)?//~', $reading)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an attribute that holds several addresses (srcset, ping) has one that a src would lose.
     *
     * @param string $name The attribute's name.
     * @param string|null $value Its value, entities decoded.
     * @return bool False for any other attribute.
     */
    private static function bad_address_list(string $name, ?string $value): bool {
        $name = \core_text::strtolower($name);
        if (!in_array($name, self::ADDRESS_LIST_ATTRIBUTES, true)) {
            return false;
        }
        // A srcset candidate is "address [descriptor]" and a comma ends it; a ping is addresses split by white space.
        // An address that itself holds a comma is cut in two and fails: the attribute goes, which is the safe side.
        $candidates = $name === 'srcset' ? explode(',', (string) $value) : [(string) $value];
        foreach ($candidates as $candidate) {
            $parts = preg_split('/\s+/', trim($candidate), -1, PREG_SPLIT_NO_EMPTY);
            $addresses = $name === 'srcset' ? array_slice($parts, 0, 1) : $parts;
            foreach ($addresses as $address) {
                if (
                    self::runs_script('src', $address)
                    || self::foreign_scheme('src', $address)
                    || self::relative_address('src', $address)
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Narrow an iframe's permissions: only the allow directives of {@see self::ALLOWED_FEATURES}, and a referrer policy
     * that is one of {@see self::ALLOWED_REFERRER_POLICIES} or else the default.
     *
     * @param \DOMElement $iframe The iframe.
     * @return void
     */
    private static function restrict_iframe(\DOMElement $iframe): void {
        if ($iframe->hasAttribute('allow')) {
            $kept = [];
            foreach (explode(';', $iframe->getAttribute('allow')) as $directive) {
                $directive = trim($directive);
                $feature = \core_text::strtolower((string) strtok($directive, " \t\r\n"));
                if (in_array($feature, self::ALLOWED_FEATURES, true)) {
                    $kept[] = $directive;
                }
            }
            if ($kept) {
                $iframe->setAttribute('allow', implode('; ', $kept));
            } else {
                $iframe->removeAttribute('allow');
            }
        }
        self::restrict_referrer_policy($iframe);
    }

    /**
     * Hold an element's referrer policy to {@see self::ALLOWED_REFERRER_POLICIES}: any other value, or none, becomes the
     * default, so no address of this page with its query reaches the provider.
     *
     * @param \DOMElement $element An iframe, or any element that carries a referrerpolicy attribute.
     * @return void
     */
    private static function restrict_referrer_policy(\DOMElement $element): void {
        $policy = \core_text::strtolower(trim($element->getAttribute('referrerpolicy')));
        $element->setAttribute(
            'referrerpolicy',
            in_array($policy, self::ALLOWED_REFERRER_POLICIES, true) ? $policy : self::DEFAULT_REFERRER_POLICY
        );
    }

    /**
     * Whether an attribute is one the page's own scripts or styles may act on (class, style, id, name or data-*), a
     * form submission target, or one that lets markup drive the page (popover, command, contenteditable, autofocus).
     *
     * @param string $name The attribute's name.
     * @return bool
     */
    private static function page_hook(string $name): bool {
        $name = \core_text::strtolower($name);
        return str_starts_with($name, 'data-') || in_array($name, self::PAGE_HOOK_ATTRIBUTES, true);
    }

    /**
     * The ways a browser may read an attribute value for its scheme.
     *
     * The value as libxml gave it, and the value with HTML 5 character references decoded once more: libxml (HTML 4)
     * leaves a named reference it does not know, such as "&Tab;" or "&colon;", as text and serialises its "&" as
     * "&amp;", which a browser reads back as text; the rule must not depend on that.
     *
     * @param string|null $value The value, entities decoded.
     * @return string[] Each reading without whitespace and control characters, lower-cased.
     */
    private static function readings(?string $value): array {
        return [
            self::bare_value($value),
            self::bare_value(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5)),
        ];
    }

    /**
     * An attribute value as a browser reads it for its scheme, lower-cased.
     *
     * @param string|null $value The value, entities decoded.
     * @return string The value without whitespace and control characters: a browser drops tabs and newlines anywhere in
     *     a URL and spaces around it, so "java\tscript:" is javascript:.
     */
    private static function bare_value(?string $value): string {
        return \core_text::strtolower((string) preg_replace('/[\x00-\x20]+/', '', (string) $value));
    }
}
