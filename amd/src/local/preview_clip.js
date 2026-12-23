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
 * The preview clip of a card: a short silent video that plays over the poster while the card is hovered or holds focus.
 *
 * A card whose video source has a clip carries its address in data-iv-previewclip. Nothing is fetched before the first
 * hover, and nothing at all on a touch screen or with reduced motion. A clip that fails to load (the source answers 404 for
 * a video it has none of) takes the attribute away, and styles.css paints the source's animated image instead; a portrait
 * poster then stays still, since that image holds a portrait video about a hundred pixels wide.
 *
 * @module     mod_interactivevideo/local/preview_clip
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import {siteHref} from 'mod_interactivevideo/local/safe_href';

const CARD = '.interactivevideo-card';
const POSTER = '.poster[data-iv-previewclip]';
const PLAYING = 'iv-previewclip-playing';

let listening = false;

/**
 * Give up on a poster's clip.
 *
 * @param {HTMLElement} poster The poster box.
 */
const giveUp = (poster) => {
    poster.querySelector('.iv-previewclip')?.remove();
    delete poster.dataset.ivPreviewclip;
    const image = poster.querySelector('img');
    if (image && image.naturalHeight > image.naturalWidth) {
        poster.classList.remove('iv-bunnypreview');
    }
};

/**
 * The clip of a poster, made on the first call.
 *
 * @param {HTMLElement} poster The poster box.
 * @return {HTMLVideoElement|null} Null when the address is not one of this site.
 */
const clipOf = (poster) => {
    const made = poster.querySelector('.iv-previewclip');
    if (made) {
        return made;
    }
    const address = siteHref(poster.dataset.ivPreviewclip);
    if (address === null) {
        return null;
    }
    const clip = document.createElement('video');
    clip.className = 'iv-previewclip';
    // Decoration over the poster, whose text the card's link already gives.
    clip.setAttribute('aria-hidden', 'true');
    clip.tabIndex = -1;
    clip.muted = true;
    clip.loop = true;
    clip.playsInline = true;
    clip.disablePictureInPicture = true;
    clip.addEventListener('error', () => giveUp(poster));
    clip.addEventListener('playing', () => clip.classList.add(PLAYING));
    clip.src = address;
    // After the image and before the launch link and the badges, which stay above it.
    poster.querySelector('img').after(clip);
    return clip;
};

/**
 * Whether the pointer or the focus is still in a card.
 *
 * @param {HTMLElement} card The card.
 * @return {boolean}
 */
const isHeld = (card) => card.matches(':hover') || card.contains(document.activeElement);

/**
 * Play the clip of the card an event entered.
 *
 * @param {Event} e pointerover or focusin.
 */
const enter = (e) => {
    const poster = e.target.closest?.(CARD)?.querySelector(POSTER);
    if (!poster || !window.matchMedia('(hover: hover) and (prefers-reduced-motion: no-preference)').matches) {
        return;
    }
    const clip = clipOf(poster);
    if (clip === null) {
        giveUp(poster);
    } else if (clip.paused) {
        // Refused by the browser, or paused before it began: the poster stays as it is.
        clip.play().catch(() => null);
    }
};

/**
 * Stop the clip of the card an event left, and put it back at its start.
 *
 * @param {Event} e pointerout or focusout.
 */
const leave = (e) => {
    const card = e.target.closest?.(CARD);
    const clip = card?.querySelector('.iv-previewclip');
    if (!clip) {
        return;
    }
    // Asked once the pointer or the focus has arrived where it goes.
    window.requestAnimationFrame(() => {
        if (!isHeld(card)) {
            clip.classList.remove(PLAYING);
            clip.pause();
            clip.currentTime = 0;
        }
    });
};

/**
 * Follow the pointer and the focus over every card of the page, and any card that is drawn later.
 */
export const init = () => {
    if (listening) {
        return;
    }
    listening = true;
    document.addEventListener('pointerover', enter);
    document.addEventListener('focusin', enter);
    document.addEventListener('pointerout', leave);
    document.addEventListener('focusout', leave);
};
