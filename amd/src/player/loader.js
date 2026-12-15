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
 * Picks and loads the module of a video player.
 *
 * The one place that turns a player type into a module id. The type is stored data, so only a plain name becomes
 * part of an id. A page may carry a list of the video sources other plugins provide
 * (mod_interactivevideo\local\videosource\registry): for a URL a source claims, the player is that source's module.
 * The module imports nothing, which is what lets js/esm/tests run it.
 *
 * @module     mod_interactivevideo/player/loader
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const BUILT_IN = 'mod_interactivevideo/player/';
const TYPE = /^[a-z0-9_]+$/;
const MODULE = /^[a-z][a-z0-9_]*(?:\/[A-Za-z0-9_]+)+$/;

/**
 * The video sources this page was told of.
 *
 * @returns {Array} Objects with type, module, patterns, claims and offered.
 */
const sources = () => {
    const told = window.mod_interactivevideo_videosources;
    return Array.isArray(told) ? told.filter((source) => source !== null && typeof source === 'object') : [];
};

/**
 * Whether a URL matches any of a source's patterns.
 *
 * @param {Array} patterns Regular expression sources. One the browser cannot compile matches nothing.
 * @param {String} url The URL.
 * @returns {Boolean}
 */
const matches = (patterns, url) => {
    if (!Array.isArray(patterns) || typeof url !== 'string') {
        return false;
    }
    return patterns.some((pattern) => {
        try {
            return new RegExp(pattern, 'i').test(url);
        } catch (error) {
            return false;
        }
    });
};

/**
 * The module that plays a URL stored or detected as a type.
 *
 * @param {String} type The player type.
 * @param {String} url The URL of the video.
 * @returns {String|null} The module id, or null when the type is not a plain name.
 */
export const moduleFor = (type, url) => {
    if (typeof type !== 'string' || !TYPE.test(type)) {
        return null;
    }
    const source = sources().find((candidate) => candidate.type === type
        && typeof candidate.module === 'string'
        && MODULE.test(candidate.module)
        && matches(candidate.claims, url));
    return source ? source.module : BUILT_IN + type;
};

/**
 * The type a video source gives a URL, asked before the built-in URL patterns.
 *
 * @param {String} url The URL of the video.
 * @param {String} [current] The type the activity being edited already has: its source takes the URL even while it is
 *     not offered for new videos.
 * @returns {String|null} The type, or null when no source takes the URL.
 */
export const typeFor = (url, current) => {
    const source = sources().find((candidate) => (candidate.offered === true || candidate.type === current)
        && typeof candidate.type === 'string'
        && TYPE.test(candidate.type)
        && matches(candidate.patterns, url));
    return source ? source.type : null;
};

/**
 * Load the player class for a video. A source's module that fails to load leaves the video to the built-in player.
 *
 * @param {String} type The player type.
 * @param {String} url The URL of the video.
 * @param {Function} callback Called with the player class.
 * @param {Function} [errback] Called with the error when there is no player. Without one, the error goes to the console.
 */
export const load = (type, url, callback, errback) => {
    const failed = errback || ((error) => window.console.error(error));
    const module = moduleFor(type, url);
    if (module === null) {
        failed(new Error('Not a video player type: ' + type));
        return;
    }
    const builtIn = BUILT_IN + type;
    require([module], callback, (error) => {
        if (module === builtIn) {
            failed(error);
            return;
        }
        require([builtIn], callback, failed);
    });
};
