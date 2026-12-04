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
 * The check every navigation from an element's data-href goes through.
 *
 * The click handlers that follow a data-href are delegated from the document, so they also answer elements that did
 * not come from this plugin's templates, such as markup a teacher or a provider placed in an interaction. Callers read
 * the attribute raw (`.attr('data-href')`): jQuery's `.data()` parses a value that looks like JSON, and an array of one
 * string turns back into that string when it is used as an address, past any test of its type.
 *
 * @module     mod_interactivevideo/local/safe_href
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * An address outside this site that a link may point at: absolute, http or https, whatever its origin.
 *
 * The external video address of an activity is written by its author and shown to a manager of the course, so it is
 * rendered as a link only when it is one of these, and as text otherwise.
 *
 * @param {*} value The address as stored
 * @return {string|null} The address, or null when the value is anything else
 */
export const externalHref = (value) => {
    if (typeof value !== 'string' || value.trim() === '') {
        return null;
    }
    let url;
    try {
        url = new URL(value.trim());
    } catch (e) {
        return null;
    }
    return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : null;
};

/**
 * An address an img may load: an external http(s) one, or the inline image core generates when there is no poster.
 *
 * @param {*} value The address as stored
 * @return {string} The address, or '' when the value is anything else
 */
export const imageSrc = (value) => {
    const external = externalHref(value);
    if (external !== null) {
        return external;
    }
    return typeof value === 'string' && /^data:image\/(?:svg\+xml|png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$/.test(value)
        ? value
        : '';
};

/**
 * An address this site may navigate to: absolute, http or https, and of the page's own origin.
 *
 * Every data-href the plugin writes is the full address of a page of this site (the activity's settings, its report).
 * The value is parsed without a base, so a relative or root-relative value, or text that is not an address at all, is
 * refused rather than resolved against the current page.
 *
 * @param {*} value The attribute's value as written
 * @return {string|null} The address, or null when the value is anything else
 */
export const siteHref = (value) => {
    if (typeof value !== 'string' || value.trim() === '') {
        return null;
    }
    let url;
    try {
        url = new URL(value.trim());
    } catch (e) {
        return null;
    }
    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
        return null;
    }
    if (url.origin !== window.location.origin) {
        return null;
    }
    return url.href;
};
