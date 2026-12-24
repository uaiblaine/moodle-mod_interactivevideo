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
 * The interactions the editor sends for an export, as the package keeps them.
 *
 * @module     mod_interactivevideo/package_rows
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * The JSON of the rows, with no < or > in it for the server's clean-up of a text parameter to take for a tag.
 *
 * They are written as JSON escapes, which leave the entities the author wrote alone. The version tells the import so
 * (bulk_upload_form::decode_annotations()): older packages carry the entities &lt; and &gt; instead.
 *
 * @param {Array} rows The interactions.
 * @returns {string} The JSON.
 */
export const packRows = (rows) => JSON.stringify(rows.map((row) => ({...row, wwwroot: M.cfg.wwwroot, packversion: 2})))
    .replace(/</g, '\\u003c')
    .replace(/>/g, '\\u003e');
