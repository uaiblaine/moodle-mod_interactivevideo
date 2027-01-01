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
 * Values prepared for a sink that is not element content: an attribute, a CSS url().
 *
 * format_string() is made for element content. It keeps the entities it finds, numeric ones included,
 * and leaves quotes alone, so its output printed raw into an attribute can end the attribute, and an
 * attribute or a textarea decodes a kept `&#60;` into a `<` that a later HTML sink turns into a tag.
 * PARAM_URL lets through parentheses, quotes and other characters that end an unquoted CSS url().
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sink_text {
    /**
     * A name as plain text: filtered as format_string() filters it, without tags or entities.
     *
     * The result is text, so it is printed with Mustache double stashes, s(), or as a {{#str}} parameter
     * inside double stashes, never raw.
     *
     * @param string $name The stored name.
     * @param \context|null $context The context the filters run in; the page's when null.
     * @return string The plain text.
     */
    public static function plain_name(string $name, ?\context $context = null): string {
        $options = $context ? ['context' => $context] : [];
        $formatted = format_string($name, true, $options);
        return html_entity_decode(strip_tags($formatted), ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * A URL that stays one token inside a quoted CSS url(), whatever it carries.
     *
     * Parentheses, both quotes, the backslash and whitespace are percent-encoded; a URL means the same
     * with them encoded, and none of them is left to end the url() or its string.
     *
     * @param string $url The URL, already cleaned as PARAM_URL.
     * @return string The URL with those characters percent-encoded.
     */
    public static function css_url(string $url): string {
        return preg_replace_callback(
            '/[()\'"\\\\\s]/',
            fn(array $match): string => rawurlencode($match[0]),
            $url
        );
    }
}
