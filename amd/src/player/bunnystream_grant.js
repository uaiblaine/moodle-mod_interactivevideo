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
 * Playback of a video of the site's Bunny Stream library (local_bunnystream): the server's grant for one iframe.
 *
 * The server (ajax.php get_bunnystream, \mod_interactivevideo\local\bunnystream::playback()) answers whether the URL
 * is the site library's at all; when it is, whether the video can play and, if so, the embed address and the
 * parameters to add to it. Their names are not assumed: today a token and its expiry, later perhaps more. A grant is
 * asked for every iframe and never kept, because it expires in minutes.
 *
 * @module     mod_interactivevideo/player/bunnystream_grant
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import $ from 'jquery';
import {getString} from 'core/str';

/** The hosts Bunny's player is served from; an embed address elsewhere is refused. */
const PLAYER_HOSTS = ['player.mediadelivery.net', 'iframe.mediadelivery.net'];

/** How long the player may take to say it is ready before the video is shown as unavailable, in milliseconds. */
export const READY_TIMEOUT_MS = 20000;

/** The embed.ly player.js bridge, the same file and hash the form and the player template load. */
const PLAYERJS_SRC = 'https://cdn.embed.ly/player-0.1.0.min.js';
const SDK_INTEGRITY = 'sha384-XrHkN6ZCRISKuHi/i0GQH2eCz73exJqEECthnQxoWgdEMB8g5pD/sZEPXZPYFCwj';

/** The one load of player.js this page asks for, shared by every player on it. */
let playerJsLoad = null;

/**
 * Load player.js when the page did not: the form adds it only while Bunny Stream links are allowed, and an upload to
 * the library does not need them.
 *
 * The file is UMD: on a page where RequireJS's define() exists it registers an anonymous AMD module and sets no
 * window.playerjs, which is all the players read. So define.amd is set aside while it runs, and our own tag is
 * always added, since a tag already on the page may have run as a module or finished loading before we listen.
 *
 * @returns {Promise<Object>} window.playerjs.
 */
export const loadPlayerJs = () => {
    if (window.playerjs) {
        return Promise.resolve(window.playerjs);
    }
    if (playerJsLoad) {
        return playerJsLoad;
    }
    playerJsLoad = new Promise((resolve, reject) => {
        const define = window.define;
        const amd = define ? define.amd : undefined;
        const restore = () => {
            if (define) {
                define.amd = amd;
            }
        };
        const tag = document.createElement('script');
        tag.src = PLAYERJS_SRC;
        tag.integrity = SDK_INTEGRITY;
        tag.crossOrigin = 'anonymous';
        tag.addEventListener('load', () => {
            restore();
            if (window.playerjs) {
                resolve(window.playerjs);
            } else {
                playerJsLoad = null;
                reject(new Error('player.js'));
            }
        });
        tag.addEventListener('error', () => {
            restore();
            playerJsLoad = null;
            reject(new Error('player.js'));
        });
        if (define) {
            define.amd = undefined;
        }
        document.head.appendChild(tag);
    });
    return playerJsLoad;
};

/**
 * Ask the server for a grant.
 *
 * @param {string} url The video URL the player was given.
 * @return {Promise<Object|null>} The grant ({playable, outcome, embedurl, params, referrerpolicy}); null when the URL
 *     is not one of the site's library (the public path applies, as before).
 */
export const requestGrant = async(url) => {
    let body;
    try {
        body = await $.ajax({
            url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
            type: 'POST',
            dataType: 'text',
            data: {
                action: 'get_bunnystream',
                contextid: M.cfg.contextid,
                url: url,
                sesskey: M.cfg.sesskey,
            },
        });
    } catch (e) {
        return {playable: false, outcome: 'unknown'};
    }
    let data;
    try {
        data = JSON.parse(body);
    } catch (e) {
        return null;
    }
    if (!data || typeof data !== 'object') {
        return null;
    }
    // Moodle answers a refusal with HTTP 200 and an error object: the video is not this viewer's to play.
    if (data.error || data.errorcode) {
        return {playable: false, outcome: 'unknown'};
    }
    if (data.managed !== true) {
        return null;
    }
    return data;
};

/**
 * The iframe address: the embed URL with the grant's parameters, on Bunny's player host only.
 *
 * @param {Object} grant A playable grant.
 * @return {string|null} The address, or null when the embed URL is not Bunny's.
 */
export const grantAddress = (grant) => {
    let address;
    try {
        address = new URL(grant.embedurl);
    } catch (e) {
        return null;
    }
    if (address.protocol !== 'https:' || !PLAYER_HOSTS.includes(address.hostname)) {
        return null;
    }
    (grant.params || []).forEach((param) => {
        address.searchParams.set(String(param.name), String(param.value));
    });
    return address.href;
};

// The outcomes that have a sentence of their own; every other one reads as unavailable, so the server's word is never a key.
const STATE_STRINGS = new Map([
    ['processing', 'bunnystream_processing'],
    ['missing', 'bunnystream_removed'],
]);

/**
 * Show, in place of the player node, why the video does not play.
 *
 * @param {string} node The id of the player's element.
 * @param {string} outcome The grant's outcome: processing shows "processing", missing shows "removed from the library",
 *     anything else "unavailable".
 * @return {Promise<void>}
 */
export const showState = async(node, outcome) => {
    const key = STATE_STRINGS.get(outcome) ?? 'bunnystream_unavailable';
    const text = await getString(key, 'mod_interactivevideo');
    const box = document.createElement('div');
    box.id = node;
    box.className = 'alert alert-info iv-bunnystream-state';
    box.setAttribute('role', 'status');
    box.textContent = text;
    const current = document.getElementById(node);
    if (current) {
        current.parentElement?.classList.remove('d-none', 'w-0');
        current.replaceWith(box);
    }
};
