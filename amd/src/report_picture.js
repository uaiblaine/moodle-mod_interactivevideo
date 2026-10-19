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
 * Participant pictures for the report rows, drawn from the fields the server sends.
 *
 * The server sends a picture's facts instead of its markup (\mod_interactivevideo\local\report_picture,
 * whose docblock lists the fields), and this module draws the two strings each row used to carry:
 * pictureonly, the picture followed by the name, and picture, the same wrapped in a link to the
 * learner's profile in the course. Content types read both from the rows displayReportView() is handed,
 * so the rows keep that shape. The markup is core_renderer::render_user_picture()'s for a 35 pixel
 * picture with the full name, and has to stay in step with it.
 *
 * @module     mod_interactivevideo/report_picture
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Escape text for an element or a double-quoted attribute.
 *
 * A string replacement rather than report_view's escapeHtml(), which builds an element per call:
 * this runs three times for every learner of the course.
 *
 * @param {*} text
 * @returns {string}
 */
const escape = (text) => String(text ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');

/**
 * The picture followed by the name, as core renders a user_picture with includefullname.
 *
 * @param {Object} row A report row with the picture fields
 * @returns {string}
 */
const pictureOnly = (row) => {
    const name = escape(row.picturename ?? row.fullname);
    if (!row.pictureurl) {
        return `<span class="userinitials size-35" title="${name}" aria-label="${name}" role="img">`
            + `${escape(row.initials)}</span>${name}`;
    }
    const alt = escape(String(row.imagealt ?? '').trim());
    return `<img src="${escape(row.pictureurl)}" class="userpicture${row.picturedefault ? ' defaultuserpic' : ''}"`
        + ` width="35" height="35" alt="${alt}"${alt ? ` title="${alt}"` : ''} />${name}`;
};

/**
 * Give each row its pictureonly and picture markup.
 *
 * A row that already carries pictureonly, which is how the server sent it before, is left as it is.
 *
 * @param {Array} rows The report rows, changed in place
 * @param {Number} courseid The report's course
 * @returns {Array} The same rows
 */
export const addPictures = (rows, courseid) => {
    const profile = Number(courseid) === Number(M.cfg.siteId)
        ? (id) => `${M.cfg.wwwroot}/user/profile.php?id=${id}`
        : (id) => `${M.cfg.wwwroot}/user/view.php?id=${id}&course=${Number(courseid)}`;
    if (!Array.isArray(rows)) {
        return rows;
    }
    rows.forEach((row) => {
        if (typeof row.pictureonly === 'string') {
            return;
        }
        row.pictureonly = pictureOnly(row);
        row.picture = `<a href="${escape(profile(Number(row.id)))}" class="d-inline-block aabtn">${row.pictureonly}</a>`;
    });
    return rows;
};
