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
 * Builds a player's iframe from a provider's embed markup without letting the page run any of it.
 *
 * Handing a provider's html to jQuery builds it in the live document, where an image or an event handler in it runs
 * even on a detached element. DOMParser builds an inert document instead, and only the iframe's address and size are
 * read from it; the player then makes its own iframe through the DOM, with the attributes it chooses.
 *
 * @module     mod_interactivevideo/player/embediframe
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** A width or height attribute: a non-negative number, optionally a percentage. */
const SIZE = /^\d+(\.\d+)?%?$/;

/**
 * Read the first iframe of a provider's embed markup.
 *
 * @param {*} html The provider's html
 * @return {{src: string, width: (string|null), height: (string|null)}|null} The iframe's address as written (an
 *     absolute or protocol-relative https address) and its size attributes when they are numbers; null when the markup
 *     holds no such iframe
 */
export const iframeFromHtml = (html) => {
    if (typeof html !== 'string' || html.trim() === '') {
        return null;
    }
    const source = new DOMParser().parseFromString(html, 'text/html').querySelector('iframe');
    if (!source) {
        return null;
    }
    const src = (source.getAttribute('src') || '').trim();
    let url;
    try {
        // No base: a relative address would resolve against this site, which no provider means.
        url = new URL(src.startsWith('//') ? 'https:' + src : src);
    } catch (e) {
        return null;
    }
    if (url.protocol !== 'https:') {
        return null;
    }
    const size = (name) => {
        const value = (source.getAttribute(name) || '').trim();
        return SIZE.test(value) ? value : null;
    };
    return {src, width: size('width'), height: size('height')};
};

/**
 * Make an iframe through the DOM.
 *
 * @param {string} id The id the iframe takes, usually the placeholder's it replaces
 * @param {string} src The address
 * @param {Object} attributes Further attributes, name to value, set before the address
 * @return {HTMLIFrameElement}
 */
export const buildIframe = (id, src, attributes = {}) => {
    const iframe = document.createElement('iframe');
    iframe.id = id;
    Object.entries(attributes).forEach(([name, value]) => iframe.setAttribute(name, value));
    iframe.src = src;
    return iframe;
};
