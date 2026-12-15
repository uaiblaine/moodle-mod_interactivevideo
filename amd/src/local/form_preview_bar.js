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
 * Play, pause and seek under the video of the activity form, for a player that draws no control of its own.
 *
 * It talks to the page's player through the common player interface (play, pause, seek) and the iv:player* events,
 * and knows nothing of the video's source.
 *
 * @module     mod_interactivevideo/local/form_preview_bar
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import Templates from 'core/templates';

/** The bar on the page, or the one being drawn: its abort controller, observer and element. */
let current = null;

/**
 * Seconds as a clock: 75 is 1:15, 3725 is 1:02:05.
 *
 * @param {number} value Seconds
 * @return {string}
 */
export const clock = (value) => {
    const total = Math.max(0, Math.floor(Number(value) || 0));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor(total / 60) % 60;
    const seconds = String(total % 60).padStart(2, '0');
    return hours ? `${hours}:${String(minutes).padStart(2, '0')}:${seconds}` : `${minutes}:${seconds}`;
};

/**
 * Take the bar off the page and stop listening.
 */
export const detach = () => {
    if (!current) {
        return;
    }
    current.listeners.abort();
    current.observer?.disconnect();
    current.bar?.remove();
    current = null;
};

/**
 * Connect a drawn bar to the player.
 *
 * @param {HTMLElement} bar The bar
 * @param {Object} player The page's player, once it reported ready
 * @param {HTMLElement} frame The element the player's events are dispatched on
 * @param {AbortSignal} signal Ends every listener
 */
const wire = (bar, player, frame, signal) => {
    const button = bar.querySelector('[data-action="previewplay"]');
    const icon = button.querySelector('.icon');
    const range = bar.querySelector('[data-region="previewseek"]');
    const time = bar.querySelector('[data-region="previewtime"]');
    const length = Math.max(0, Number(player.totaltime) || 0);
    let playing = false;
    let ended = false;
    let seeking = false;
    let asking = false;

    const showTime = (seconds) => {
        const text = `${clock(seconds)} / ${clock(length)}`;
        time.textContent = text;
        range.setAttribute('aria-valuetext', text);
    };
    const showState = (now) => {
        playing = now;
        icon.classList.toggle('fa-play', !now);
        icon.classList.toggle('fa-pause', now);
        button.setAttribute('aria-label', now ? button.dataset.pauseLabel : button.dataset.playLabel);
    };
    const on = (name, handler) => {
        document.addEventListener(name, (e) => {
            if (e.target === frame) {
                handler(e.detail || {});
            }
        }, {signal});
    };
    const moveTo = (seconds) => {
        if (seeking) {
            return;
        }
        // The page's length stops short of the file's, so the last moments report a time past it.
        const at = length ? Math.min(seconds, length) : seconds;
        range.value = at;
        showTime(at);
    };

    // A video can already be playing when the bar is drawn, with no play event left to hear: the time moving while the
    // button offers Play is the cue to ask.
    const catchUp = async() => {
        if (playing || asking || !player.isPlaying) {
            return;
        }
        asking = true;
        let now = false;
        try {
            now = await player.isPlaying();
        } finally {
            asking = false;
        }
        if (now && !playing && !signal.aborted) {
            ended = false;
            showState(true);
        }
    };

    range.max = length;
    range.value = 0;
    showTime(0);
    showState(false);

    on('iv:playerPlay', () => {
        ended = false;
        showState(true);
    });
    on('iv:playerPaused', () => showState(false));
    on('iv:playerEnded', () => {
        ended = true;
        showState(false);
    });
    on('iv:playerPlaying', (detail) => {
        moveTo(Number(detail.time) || 0);
        catchUp();
    });
    on('iv:playerSeek', (detail) => moveTo(Number(detail.time) || 0));

    button.addEventListener('click', () => {
        if (playing) {
            player.pause();
            showState(false);
            return;
        }
        if (ended) {
            player.seek(0);
        }
        player.play();
    }, {signal});

    // While the handle is held, the player's own time does not move it.
    range.addEventListener('input', () => {
        seeking = true;
        showTime(range.value);
    }, {signal});
    range.addEventListener('change', () => {
        seeking = false;
        ended = false;
        player.seek(Number(range.value) || 0);
    }, {signal});
    // Enter in the slider is not a request to save the activity.
    range.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
        }
    }, {signal});
};

/**
 * Draw the bar under the video and connect it to the player. It goes away by itself with the player's element.
 *
 * @param {Object} player The page's player, once it reported ready
 * @param {HTMLElement} wrapper The element that holds the video
 */
export const attach = async(player, wrapper) => {
    detach();
    const frame = wrapper.querySelector('#player');
    if (!frame) {
        return;
    }
    const mine = {listeners: new AbortController(), observer: null, bar: null};
    current = mine;
    const {html} = await Templates.renderForPromise('mod_interactivevideo/form_preview_bar', {});
    if (current !== mine || !frame.isConnected) {
        return;
    }
    const holder = document.createElement('template');
    holder.innerHTML = html.trim();
    mine.bar = holder.content.firstElementChild;
    wrapper.after(mine.bar);
    wire(mine.bar, player, frame, mine.listeners.signal);
    mine.observer = new MutationObserver(() => {
        if (!frame.isConnected) {
            detach();
        }
    });
    mine.observer.observe(wrapper, {childList: true, subtree: true});
};
