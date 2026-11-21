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

/**
 * Text helpers for the places that build markup from a string.
 *
 * @module     mod_interactivevideo/sink_text
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Text escaped for HTML content and for a quoted attribute value.
 *
 * @param {*} text The plain text.
 * @returns {string} The escaped text.
 */
export const escapeHtml = (text) => String(text ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');

/**
 * The plain text of a string that went through format_string().
 *
 * format_string() keeps quotes and entities, so a title stored with numeric entities arrives still
 * encoded; decoding it here (without ever inserting it as markup) gives the text the author typed, which
 * escapeHtml() can then make safe for any sink.
 *
 * @param {*} html The string as format_string() returned it.
 * @returns {string} The decoded text.
 */
export const plainText = (html) => new DOMParser().parseFromString(String(html ?? ''), 'text/html').body.textContent;
