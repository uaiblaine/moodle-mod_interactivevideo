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
 * The value an interaction column of the report sorts by.
 *
 * An interaction cell is markup a content type renders, so sorting by the cell orders by its tags.
 * The client-side table sorts by this number instead, read from the row's completion detail for the
 * item without calling the content type's renderer: the item's percentage when the detail has one,
 * else its XP, else 1 when the item is among the completed ones and 0 when not. A learner without a
 * detail, or whose detail an instructor deleted, is -1, so they come last in descending order.
 * The server-side table does not sort these columns at all (docs/report-paging.md, P4).
 *
 * @module     mod_interactivevideo/report_sort
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Parse a JSON column, which may also arrive already decoded.
 *
 * @param {*} value The column
 * @returns {Array} The array it holds, empty when it holds none
 */
const parseList = (value) => {
    if (Array.isArray(value)) {
        return value;
    }
    try {
        const parsed = JSON.parse(value || '[]');
        return Array.isArray(parsed) ? parsed : [];
    } catch (e) {
        return [];
    }
};

/**
 * A number from a detail field, or null when it holds none.
 *
 * @param {*} value The field
 * @returns {Number|null}
 */
const numberOrNull = (value) => {
    if (value === null || value === undefined || value === '') {
        return null;
    }
    const number = Number(value);
    return isNaN(number) ? null : number;
};

/**
 * The sort value of one interaction for one report row.
 *
 * @param {Object} row A report row, with completiondetails and completeditems as stored
 * @param {Number|String} itemid The interaction id
 * @returns {Number}
 */
export const interactionSortValue = (row, itemid) => {
    const details = parseList(row && row.completiondetails).map((entry) => {
        if (typeof entry !== 'string') {
            return entry;
        }
        try {
            return JSON.parse(entry);
        } catch (e) {
            return null;
        }
    });
    const detail = details.find((entry) => entry && Number(entry.id) === Number(itemid));
    if (!detail || detail.deleted) {
        return -1;
    }
    const percentage = numberOrNull(detail.percentage);
    if (percentage !== null) {
        return percentage;
    }
    const xp = numberOrNull(detail.xp);
    if (xp !== null) {
        return xp;
    }
    // Ids, as strings or numbers; an object entry carries its id.
    const completed = parseList(row.completeditems).map((entry) => String(entry && typeof entry === 'object' ? entry.id : entry));
    return completed.indexOf(String(itemid)) >= 0 ? 1 : 0;
};
