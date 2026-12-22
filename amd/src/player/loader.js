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
 * Picks and loads the player of a video.
 *
 * A page may carry the video sources other plugins provide (mod_interactivevideo\local\videosource\registry). The
 * source that claims a URL plays it; any other video is played by mod_interactivevideo/player/<type>.
 *
 * @module     mod_interactivevideo/player/loader
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const BUILT_IN = 'mod_interactivevideo/player/';

/**
 * The video sources this page was told of.
 *
 * @returns {Array} Objects with type, module, patterns, claims and offered.
 */
const sources = () => window.mod_interactivevideo_videosources || [];

/**
 * Whether a URL matches any of the patterns.
 *
 * @param {Array} patterns Regular expressions as strings. One this browser cannot read matches nothing.
 * @param {String} url The URL.
 * @returns {Boolean}
 */
const matches = (patterns, url) => patterns.some((pattern) => {
    try {
        return new RegExp(pattern, 'i').test(url);
    } catch (error) {
        return false;
    }
});

/**
 * The type a video source gives a URL. Ask it before the built-in URL patterns.
 *
 * @param {String} url The URL.
 * @param {String} [current] The type of the activity being edited: its source takes the URL even while it is not
 *     offered for new videos.
 * @returns {String|null} The type, or null when no source takes the URL.
 */
export const typeFor = (url, current) => {
    const source = sources().find((candidate) => (candidate.offered || candidate.type === current)
        && matches(candidate.patterns, url));
    return source ? source.type : null;
};

/**
 * Load the player class for a video. When a source's player cannot be loaded, the built-in one of that type is.
 *
 * @param {String} type The player type.
 * @param {String} url The URL of the video.
 * @param {Function} callback Called with the player class.
 */
export const load = (type, url, callback) => {
    const builtIn = BUILT_IN + type;
    const source = sources().find((candidate) => candidate.type === type && matches(candidate.claims, url));
    if (!source) {
        require([builtIn], callback);
        return;
    }
    require([source.module], callback, () => require([builtIn], callback));
};
