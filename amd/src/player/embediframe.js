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
 * Whether a hostname is one of a provider's hosts or a subdomain of one.
 *
 * @param {string} hostname The address's hostname, lower-cased by the URL parser
 * @param {string[]} hosts The provider's hosts
 * @return {boolean}
 */
const servedBy = (hostname, hosts) => hosts.some((host) => {
    const name = String(host).toLowerCase();
    return name !== '' && (hostname === name || hostname.endsWith('.' + name));
});

/**
 * Read the first iframe of a provider's embed markup.
 *
 * The answer reaches the player through this site, from a provider that may be compromised or answered over a path
 * an attacker controls, so its address must be one of the hosts the caller's provider serves embeds from.
 *
 * @param {*} html The provider's html
 * @param {string[]} allowedHosts The hosts the provider serves its embeds from; an address on one of them or on a
 *     subdomain of one is accepted. Without them nothing is.
 * @return {{src: string, width: (string|null), height: (string|null)}|null} The iframe's address as parsed (https, on
 *     an allowed host, with no user name or password) and its size attributes when they are numbers; null when the
 *     markup holds no such iframe
 */
export const iframeFromHtml = (html, allowedHosts) => {
    if (!Array.isArray(allowedHosts) || allowedHosts.length === 0) {
        return null;
    }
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
    if (url.username !== '' || url.password !== '') {
        return null;
    }
    if (!servedBy(url.hostname, allowedHosts)) {
        return null;
    }
    const size = (name) => {
        const value = (source.getAttribute(name) || '').trim();
        return SIZE.test(value) ? value : null;
    };
    return {src: url.href, width: size('width'), height: size('height')};
};

/**
 * The width-to-height ratio of an embed's size attributes.
 *
 * @param {{width: (string|null), height: (string|null)}|null} embed What iframeFromHtml() returned
 * @return {number|null} The ratio when both are plain positive numbers (a percentage is relative to a box this page
 *     does not know); null otherwise, never NaN or Infinity
 */
export const aspectRatio = (embed) => {
    if (!embed) {
        return null;
    }
    const number = (value) => (typeof value === 'string' && /^\d+(\.\d+)?$/.test(value) ? Number(value) : 0);
    const width = number(embed.width);
    const height = number(embed.height);
    if (width <= 0 || height <= 0) {
        return null;
    }
    const ratio = width / height;
    return Number.isFinite(ratio) && ratio > 0 ? ratio : null;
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
