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
 * What the editor's import dialogue shows for each interaction of the chosen activity.
 *
 * @module     mod_interactivevideo/import_rows
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Describe the interactions for the list, in the order of the video.
 *
 * The other activity can hold interactions of a type this site does not enable, which the editor's list of types does
 * not name, or of a paid type that is not activated, which it marks inactive. The server imports neither, so both are
 * listed with their reason and cannot be chosen.
 *
 * @param {Array} interactions The rows of the source activity.
 * @param {Object} editor What the editor knows.
 * @param {Array} editor.contentTypes The content types of the site.
 * @param {Array} editor.annotations The interactions this activity already has.
 * @param {number} editor.start The start of this activity's video, in seconds.
 * @param {number} editor.end The end of this activity's video, in seconds.
 * @returns {Array} Copies of the rows with prop, icon, outside, disabled and unavailable, a string id or an empty string.
 */
export const describeRows = (interactions, {contentTypes, annotations, start, end}) => interactions.map((row) => {
    const type = contentTypes.find((candidate) => candidate.name === row.type);
    let unavailable = '';
    if (!type) {
        unavailable = 'contenttypeunknown';
    } else if (type.inactive) {
        unavailable = 'contenttypenotusable';
    }
    // A type such as the inline annotation can be added only once to an activity.
    const taken = Boolean(type) && !type.allowmultiple && annotations.some((existing) => existing.type == row.type);
    return {
        ...row,
        prop: JSON.stringify(type || {}),
        icon: type ? type.icon : 'bi bi-slash-circle',
        outside: (row.timestamp > end || row.timestamp < start) && row.timestamp > 0,
        disabled: unavailable !== '' || taken,
        unavailable,
    };
}).sort((a, b) => a.timestamp - b.timestamp);
