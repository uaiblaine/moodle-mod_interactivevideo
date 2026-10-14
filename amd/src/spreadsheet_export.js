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
 * Keep exported table cells from being read as formulas by a spreadsheet.
 *
 * Report cells carry text a learner or another author chose, and a CSV or Excel cell starting with
 * one of the formula triggers is evaluated when the file is opened; copied text pasted into a sheet
 * is read the same way. The OWASP rule is applied: such a cell gets a leading single quote. A plain
 * number is left alone, since it cannot be a formula and quoting it would turn a negative score
 * into text.
 *
 * @module     mod_interactivevideo/spreadsheet_export
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * A value a spreadsheet may read as a formula: a tab or carriage return first, or one of the formula
 * characters as the first character that is not whitespace, which spreadsheets skip before parsing.
 *
 * @type {RegExp}
 */
const FORMULA_START = /^[\t\r]|^\s*[=+\-@]/;

/**
 * A plain decimal number.
 *
 * @type {RegExp}
 */
const PLAIN_NUMBER = /^[+-]?\d+(\.\d+)?$/;

/**
 * Prefix a single quote to a cell value a spreadsheet would read as a formula.
 *
 * @param {*} value The exported cell value.
 * @returns {*} The value, quoted when it starts a formula.
 */
export const neutraliseFormula = (value) => {
    if (typeof value !== 'string' || !FORMULA_START.test(value) || PLAIN_NUMBER.test(value)) {
        return value;
    }
    return `'${value}`;
};

/**
 * Neutralise every cell of the data DataTables Buttons is about to write, headers included.
 *
 * Runs as the button's customizeData hook, after the column formatters, so it sees the final text.
 *
 * @param {Object} data The export data: header, footer and body rows.
 * @returns {void}
 */
export const neutraliseExportData = (data) => {
    data.header = data.header.map(neutraliseFormula);
    if (Array.isArray(data.footer)) {
        data.footer = data.footer.map(neutraliseFormula);
    }
    data.body = data.body.map((row) => row.map(neutraliseFormula));
};

/**
 * Export options for a copy, CSV or Excel button: the given options plus the neutralising hook.
 *
 * @param {Object} options The button's exportOptions.
 * @returns {Object} A copy carrying customizeData.
 */
export const spreadsheetSafe = (options) => Object.assign({}, options, {customizeData: neutraliseExportData});
