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
 * Fullscreen for the player wrapper, simulated where the browser will not grant it.
 *
 * The wrapper goes fullscreen as a whole, so the interactions, the controller and the chapters go with
 * the video. Two places refuse that: the iPhone, whose WebKit offers fullscreen to a video element only
 * (taking it there would leave every interaction behind and hand the learner the system scrubber), and
 * an iframe its parent did not allow fullscreen, which covers the Moodle App's web view on Android and an
 * embed without allow="fullscreen". There the wrapper is pinned over the viewport instead. Both modes put
 * the same `fullscreen` class on it, which every rule and reader of the state keys on (subplugins
 * included); the simulated one adds `iv-pseudo-fullscreen` for the pinning.
 *
 * @module     mod_interactivevideo/fullscreen
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const SIMULATED = 'iv-pseudo-fullscreen';
const SCROLL_LOCK = 'iv-pseudo-fullscreen-lock';
// How much shorter than the layout viewport the visual one must be to count as an on-screen keyboard.
const KEYBOARD_MIN = 120;
const KEYBOARD = 'iv-keyboard';

/**
 * The element the browser has in fullscreen, prefixed or not.
 *
 * Any element counts: an interaction's iframe that goes fullscreen from inside
 * the wrapper must not take the wrapper out of its fullscreen layout underneath it.
 *
 * @returns {Element|null}
 */
const nativeElement = () => document.fullscreenElement || document.webkitFullscreenElement || null;

/**
 * Whether the browser would grant real fullscreen to an element of this document.
 *
 * The enabled flag is false in an iframe without the fullscreen permission, so the request is not
 * even tried there; a request that fails for any other reason falls back the same way.
 *
 * @param {HTMLElement} element
 * @returns {Boolean}
 */
const canRequest = (element) => !!(document.fullscreenEnabled || document.webkitFullscreenEnabled)
    && !!(element.requestFullscreen || element.webkitRequestFullscreen);

/**
 * Lock a touch device to landscape while the wrapper is really fullscreen.
 *
 * Only Android browsers grant it, and only in real fullscreen; desktops and iOS reject the call,
 * which is the answer and not an error.
 *
 * @returns {Promise<Boolean>} Whether the lock was taken
 */
const lockLandscape = async() => {
    if (!window.matchMedia('(pointer: coarse)').matches || !screen.orientation || !screen.orientation.lock) {
        return false;
    }
    try {
        await screen.orientation.lock('landscape');
        return true;
    } catch (e) {
        return false;
    }
};

/**
 * Release a lock taken by lockLandscape().
 */
const unlockOrientation = () => {
    try {
        screen.orientation.unlock();
    } catch (e) {
        // Already released with the fullscreen it belonged to.
    }
};

/**
 * Drive the fullscreen state of the player wrapper.
 *
 * @param {HTMLElement} wrapper The element that goes fullscreen
 * @param {Function} onChange Called with true or false each time the state actually changes, whatever
 *     changed it: the button, the browser's own exit (Esc, the system back gesture) or a refusal
 * @returns {{toggle: Function, isActive: Function}}
 */
export const create = (wrapper, onChange) => {
    let simulated = false;
    let locked = false;
    let reported = false;

    const isActive = () => simulated || !!nativeElement();

    const viewport = window.visualViewport;

    /**
     * Fit the fullscreen layout to the part of the screen the on-screen keyboard leaves.
     *
     * A phone keyboard shrinks only the visual viewport. The layout viewport keeps its height, and so do
     * 100dvh and every fullscreen height computed from it, so the lower half of an interaction stays under
     * the keyboard, where scrolling the interaction's own box cannot bring a field into view. While the
     * keyboard is up, the wrapper carries the visual viewport's height in --ivdvh, which those rules read,
     * and the simulated wrapper also follows the visual viewport's offset (iOS pans it to the field).
     * The controller stays at the bottom of the layout viewport, under the keyboard, so `iv-keyboard`
     * gives its strip to the interaction.
     * A pinch zoom also shrinks the visual viewport, so a scaled one is never read as a keyboard.
     */
    const fitToKeyboard = () => {
        const keyboard = isActive() && !!viewport && Math.abs(viewport.scale - 1) < 0.01
            && viewport.height < document.documentElement.clientHeight - KEYBOARD_MIN;
        wrapper.classList.toggle(KEYBOARD, keyboard);
        if (!keyboard) {
            wrapper.style.removeProperty('--ivdvh');
            wrapper.style.removeProperty('top');
            return;
        }
        wrapper.style.setProperty('--ivdvh', `${viewport.height}px`);
        if (simulated) {
            wrapper.style.setProperty('top', `${viewport.offsetTop}px`);
        }
        const focused = document.activeElement;
        if (focused && focused !== wrapper && wrapper.contains(focused)) {
            focused.scrollIntoView({block: 'nearest'});
        }
    };

    const report = () => {
        const active = isActive();
        if (!active && locked) {
            locked = false;
            unlockOrientation();
        }
        // Safari fires both the prefixed and the unprefixed event for one change, so report changes only.
        if (active !== reported) {
            reported = active;
            fitToKeyboard();
            onChange(active);
        }
    };

    // The template's Bootstrap position-relative utility is !important and would keep the wrapper in the
    // page flow, so it steps aside while the wrapper is pinned (the browser's own sheet overrides it in
    // real fullscreen).
    const relative = wrapper.classList.contains('position-relative');

    // The player gives the wrapper an inline width sized for the page (the video's ratio times the viewport
    // height, in viewannotation.js), which beats the stylesheet's full width and, with max-width released, makes
    // the pinned wrapper wider than a portrait phone or narrower than a landscape one. It steps aside while the
    // wrapper is pinned and comes back on exit; the browser's own sheet overrides it in real fullscreen.
    let pageWidth = null;

    const simulate = (on) => {
        simulated = on;
        if (on) {
            pageWidth = wrapper.style.width;
            wrapper.style.removeProperty('width');
        } else if (pageWidth !== null) {
            wrapper.style.width = pageWidth;
            pageWidth = null;
        }
        wrapper.classList.toggle(SIMULATED, on);
        wrapper.classList.toggle('position-relative', relative && !on);
        document.body.classList.toggle(SCROLL_LOCK, on);
        report();
    };

    /**
     * Enter fullscreen.
     *
     * The request is made before anything is awaited: browsers grant it only while the click that
     * asked for it is still the page's latest user activation.
     *
     * @param {Boolean} landscape Whether to lock a touch device to landscape, for a landscape video
     */
    const enter = async(landscape) => {
        if (canRequest(wrapper)) {
            try {
                // The prefixed call of iPadOS before 16.4 returns nothing; awaiting it is harmless.
                await (wrapper.requestFullscreen ? wrapper.requestFullscreen() : wrapper.webkitRequestFullscreen());
                if (landscape && nativeElement()) {
                    locked = await lockLandscape();
                }
                return;
            } catch (e) {
                // Refused: a web view that does not implement fullscreen, or no user activation left.
            }
        }
        simulate(true);
    };

    const exit = async() => {
        if (simulated) {
            simulate(false);
            return;
        }
        if (!nativeElement()) {
            return;
        }
        try {
            await (document.exitFullscreen ? document.exitFullscreen() : document.webkitExitFullscreen());
        } catch (e) {
            // The browser already left fullscreen; its change event reports it.
        }
    };

    if (viewport) {
        viewport.addEventListener('resize', fitToKeyboard);
        viewport.addEventListener('scroll', fitToKeyboard);
    }
    document.addEventListener('fullscreenchange', report);
    document.addEventListener('webkitfullscreenchange', report);
    // Esc leaves real fullscreen in the browser itself; the simulated one has to listen for it.
    document.addEventListener('keydown', (e) => {
        if (simulated && e.key === 'Escape') {
            simulate(false);
        }
    });

    return {
        /**
         * Enter fullscreen when out of it, leave it when in it.
         *
         * @param {Boolean} landscape Whether entering may lock a touch device to landscape
         * @returns {Promise<void>}
         */
        toggle: (landscape) => (isActive() ? exit() : enter(landscape)),
        isActive,
    };
};
