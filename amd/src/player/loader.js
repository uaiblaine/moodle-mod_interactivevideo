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
 * part of an id.
 *
 * @module     mod_interactivevideo/player/loader
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const BUILT_IN = 'mod_interactivevideo/player/';
const TYPE = /^[a-z0-9_]+$/;

/**
 * The module that plays a video of a type.
 *
 * @param {String} type The player type.
 * @returns {String|null} The module id, or null when the type is not a plain name.
 */
export const moduleFor = (type) => typeof type === 'string' && TYPE.test(type) ? BUILT_IN + type : null;

/**
 * Load the player class for a video.
 *
 * @param {String} type The player type.
 * @param {String} url The URL of the video. Unused here: Interactive Video for Moodle 5.3 also chooses by it.
 * @param {Function} callback Called with the player class.
 * @param {Function} [errback] Called with the error when there is no player. Without one, the error goes to the console.
 */
export const load = (type, url, callback, errback) => {
    const failed = errback || ((error) => window.console.error(error));
    const module = moduleFor(type);
    if (module === null) {
        failed(new Error('Not a video player type: ' + type));
        return;
    }
    require([module], callback, failed);
};
