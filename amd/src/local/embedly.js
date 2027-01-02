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
 * Embedly's player.js, which drives the Bunny Stream and Viostream players from outside their frames.
 *
 * Interactive Video's own pages print its script tag when their video needs it (templates/player/player.mustache). Another
 * page that loads one of those players, a flexbook's for one, has no such tag, so the players ask for it here.
 *
 * @module     mod_interactivevideo/local/embedly
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// The address and its Subresource Integrity hash change together, here and in the templates that print the tag.
const SDK_SRC = 'https://cdn.embed.ly/player-0.1.0.min.js';
const SDK_INTEGRITY = 'sha384-XrHkN6ZCRISKuHi/i0GQH2eCz73exJqEECthnQxoWgdEMB8g5pD/sZEPXZPYFCwj';

let loading = null;

/**
 * The library, loaded once per page.
 *
 * Where RequireJS is present the file registers as an anonymous module instead of as window.playerjs, which only a load
 * through RequireJS can claim. The context is its own because the hash is set on every script that context loads.
 *
 * @returns {Promise<Object>} The library, whose Player class takes the player's iframe.
 */
export const loadEmbedly = () => {
    if (window.playerjs) {
        return Promise.resolve(window.playerjs);
    }
    if (loading === null) {
        const load = window.requirejs.config({
            context: 'mod_interactivevideo_embedly',
            onNodeCreated: (node) => {
                node.integrity = SDK_INTEGRITY;
                node.crossOrigin = 'anonymous';
            },
        });
        loading = new Promise((resolve, reject) => {
            load([SDK_SRC], resolve, reject);
        });
        // The next video asks again after a failure.
        loading.catch(() => {
            loading = null;
            load.undef(SDK_SRC);
        });
    }
    return loading;
};
