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
 * Shared helpers for report cell reportView strings.
 *
 * @module     mod_interactivevideo/report_view
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Escape a reportView value for insertion into markup.
 *
 * A reportView is written by the learner's own browser and stored verbatim: ajax.php reads
 * completiondetails as PARAM_RAW and save_progress validates only the interaction id and the xp,
 * so no field of it is server-derived and a learner need not use the plugin's JavaScript at all.
 * The report then renders it for a teacher, whose capability carries no XSS risk — so anything
 * unescaped here is a student-to-teacher escalation.
 *
 * Quotes are escaped as well as angle brackets, which the textContent round trip alone does not do.
 * That is the part that matters: the segments land inside a single-quoted tooltip title and inside
 * a double-quoted class attribute, where one quote is enough to get out without any tag at all.
 *
 * @param {string} text
 * @returns {string}
 */
export const escapeHtml = (text) => {
    const div = document.createElement('div');
    div.textContent = text ?? '';
    return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
};

/**
 * A reportView segment reduced to something that can only be a list of CSS classes.
 *
 * Escaping keeps the value inside the class attribute, but a learner would still be choosing which
 * classes a teacher's report applies. The segment legitimately holds an icon class list such as
 * "fa fa-check text-success", so it is restricted to that shape and dropped when it is not.
 *
 * @param {string} value
 * @returns {string}
 */
export const safeReportClass = (value) => {
    const classes = String(value ?? '').trim();
    return /^[\w -]*$/.test(classes) ? classes : '';
};

/**
 * Format an XP number the same way the server does.
 *
 * @param {number} xp
 * @returns {string}
 */
export const formatXpNumber = (xp) => {
    const value = Number(xp) || 0;
    if (value % 1 === 0) {
        return String(value);
    }
    return String(Math.round(value * 100) / 100);
};

/**
 * Update the earned XP segment within a stored reportView string (default heuristics).
 *
 * @param {string} reportView
 * @param {number} newXp
 * @returns {string}
 */
export const patchReportViewXp = (reportView, newXp) => {
    if (typeof reportView !== 'string' || reportView === '') {
        return reportView;
    }

    const formatted = formatXpNumber(newXp);

    if (reportView.startsWith('##')) {
        const parts = reportView.split('|');
        const count = parts.length;
        const xpIndex = count >= 5 ? 4 : count - 1;
        parts[xpIndex] = formatted;
        return parts.join('|');
    }

    if (reportView.includes('|')) {
        const parts = reportView.split('|');
        if (parts.length === 6) {
            parts[5] = formatted;
            return parts.join('|');
        }
        if (parts.length >= 2) {
            parts[parts.length - 1] = formatted;
            return parts.join('|');
        }
    }

    return reportView;
};

/**
 * Elements a report cell keeps.
 *
 * Everything the in-repo renderers and the content types emit today: spans and icons, line breaks,
 * badges, the emoji image of local_ivreaction and the plain text containers a stored value may
 * carry. An element outside this list is unwrapped, so its text survives, unless it is also in
 * DROPPED_ELEMENTS.
 *
 * @type {Set<string>}
 */
const ALLOWED_ELEMENTS = new Set([
    'a', 'abbr', 'b', 'br', 'code', 'div', 'em', 'hr', 'i', 'img', 'li', 'mark', 'ol', 'p', 's', 'small', 'span',
    'strong', 'sub', 'sup', 'u', 'ul',
]);

/**
 * Elements removed together with everything inside them.
 *
 * They either run or load something (script, iframe, object, embed, link, meta, base), restyle the
 * page (style), submit or collect input (form and its controls), or parse their content by rules of
 * their own (template, noscript, textarea, title, svg, math), which is where a value that is inert
 * here can turn into markup when the result is parsed a second time.
 *
 * @type {Set<string>}
 */
const DROPPED_ELEMENTS = new Set([
    'applet', 'audio', 'base', 'basefont', 'button', 'canvas', 'embed', 'form', 'frame', 'frameset', 'iframe', 'input',
    'link', 'math', 'meta', 'noembed', 'noframes', 'noscript', 'object', 'option', 'param', 'picture', 'plaintext',
    'script', 'select', 'source', 'style', 'svg', 'template', 'textarea', 'title', 'track', 'video', 'xmp',
]);

/**
 * Attributes kept on any allowed element; src and href are further limited by safeUrl().
 *
 * Absent on purpose: every on* handler, style, id (a learner could shadow an element the report
 * looks up by id), srcset, srcdoc, action and formaction.
 *
 * @type {Set<string>}
 */
const ALLOWED_ATTRIBUTES = new Set(['alt', 'class', 'height', 'href', 'loading', 'role', 'src', 'title', 'width']);

/**
 * The data attributes the report cells use: the cell's own ids and Bootstrap's tooltip options.
 *
 * An allowlist rather than data-* as a whole, because data attributes are behaviour here, not
 * decoration: Bootstrap reads its sanitize and template options from them, and core's delegated
 * handlers act on data-action and friends anywhere on the page.
 *
 * @type {Set<string>}
 */
const ALLOWED_DATA_ATTRIBUTES = new Set([
    'data-id', 'data-userid', 'data-type',
    'data-toggle', 'data-bs-toggle', 'data-html', 'data-bs-html', 'data-placement', 'data-bs-placement',
    'data-trigger', 'data-bs-trigger', 'data-title', 'data-bs-title', 'data-original-title', 'data-bs-original-title',
    'data-content', 'data-bs-content',
]);

/**
 * Attributes Bootstrap renders as markup when the element asks for HTML tooltips or popovers.
 *
 * @type {string[]}
 */
const MARKUP_ATTRIBUTES = [
    'title', 'data-title', 'data-bs-title', 'data-original-title', 'data-bs-original-title', 'data-content', 'data-bs-content',
];

/**
 * Class tokens dropped from every allowed element, so a learner's cell cannot cover or resize the report.
 *
 * Positioning (position-*, fixed-*, sticky-*, top-*, bottom-*, start-*, end-*, translate-*, z-*),
 * viewport sizing (vh-*, vw-*, min-vh-*, min-vw-*, and the full-size w-100, h-100, mw-100, mh-100),
 * stretched-link, and the overlay components (modal*, offcanvas*, popover*, tooltip*). Every other
 * class, such as the icon and colour classes a report cell uses, stays.
 *
 * @type {RegExp}
 */
const LAYOUT_CLASS = new RegExp(
    '^(?:(?:position|fixed|sticky|top|bottom|start|end|translate|z|vh|vw|min-vh|min-vw)-|modal|offcanvas|popover|tooltip)'
    + '|^(?:w-100|h-100|mw-100|mh-100|stretched-link)$'
);

/**
 * Sanitised results by input, since DataTables renders the same cell for display, sort and export.
 *
 * @type {Map<string, string>}
 */
const sanitised = new Map();

/**
 * Whether a URL may stay in a src or href attribute.
 *
 * Browsers ignore ASCII whitespace and control characters inside a scheme, so "java script:" with a
 * tab in it is still a script URL; they are stripped before the scheme is read. An image loads the
 * moment the cell is drawn, so it must come from this site or be inline: a learner's image on
 * another host would tell its owner when each teacher opened the report, and from where.
 *
 * @param {string} value The attribute value, already entity-decoded by the parser.
 * @param {boolean} isImage Whether the URL is an image source rather than a link.
 * @returns {boolean}
 */
const safeUrl = (value, isImage) => {
    const compact = Array.from(String(value)).filter((character) => {
        const code = character.charCodeAt(0);
        return code > 0x20 && (code < 0x7f || code > 0x9f);
    }).join('');
    if (isImage) {
        if (/^data:image\//i.test(compact)) {
            return true;
        }
        try {
            const url = new URL(compact, window.location.href);
            return url.origin === window.location.origin && ['http:', 'https:'].includes(url.protocol);
        } catch (e) {
            return false;
        }
    }
    const scheme = /^([a-z][a-z0-9+.-]*):/i.exec(compact);
    // No scheme is a link relative to this site.
    return !scheme || ['http', 'https', 'mailto'].includes(scheme[1].toLowerCase());
};

/**
 * Whether one attribute may stay on an allowed element.
 *
 * @param {string} element The element's local name.
 * @param {string} name The attribute name, lower-cased.
 * @param {string} value The attribute value.
 * @returns {boolean}
 */
const allowedAttribute = (element, name, value) => {
    if (name.startsWith('aria-')) {
        return true;
    }
    if (name === 'src') {
        return element === 'img' && safeUrl(value, true);
    }
    if (name === 'href') {
        return element === 'a' && safeUrl(value, false);
    }
    if (name === 'data-toggle' || name === 'data-bs-toggle') {
        return ['tooltip', 'popover'].includes(value.trim().toLowerCase());
    }
    return ALLOWED_ATTRIBUTES.has(name) || ALLOWED_DATA_ATTRIBUTES.has(name);
};

/**
 * Remove disallowed attributes from one element, and sanitise the markup its tooltip will render.
 *
 * @param {Element} element
 * @returns {void}
 */
const cleanAttributes = (element) => {
    Array.from(element.attributes).forEach((attribute) => {
        if (!allowedAttribute(element.localName, attribute.name.toLowerCase(), attribute.value)) {
            element.removeAttribute(attribute.name);
        }
    });
    if (element.hasAttribute('class')) {
        const kept = element.getAttribute('class').split(/\s+/).filter((token) => token !== '' && !LAYOUT_CLASS.test(token));
        element.setAttribute('class', kept.join(' '));
    }
    /* Whether a tooltip renders its title as markup depends on a flag whose truthy spellings
       Bootstrap does not agree on, so the flag is not consulted: every markup attribute holding a
       tag is cleaned. A value with no "<" can only parse to text and is left alone, because
       re-serialising it would turn "&" into "&amp;", which a text title then shows literally. */
    MARKUP_ATTRIBUTES.forEach((name) => {
        const value = element.getAttribute(name);
        if (value !== null && value.includes('<')) {
            element.setAttribute(name, sanitiseReportHtml(value));
        }
    });
};

/**
 * Clean the children of a node in place, depth first.
 *
 * @param {Node} parent
 * @returns {void}
 */
const cleanChildren = (parent) => {
    Array.from(parent.childNodes).forEach((node) => {
        if (node.nodeType === Node.TEXT_NODE) {
            return;
        }
        // Comments and anything else that is not an element carry nothing a cell needs.
        if (node.nodeType !== Node.ELEMENT_NODE) {
            node.remove();
            return;
        }
        const name = node.localName;
        if (node.namespaceURI !== 'http://www.w3.org/1999/xhtml' || DROPPED_ELEMENTS.has(name)) {
            node.remove();
            return;
        }
        cleanChildren(node);
        if (!ALLOWED_ELEMENTS.has(name)) {
            node.replaceWith(...Array.from(node.childNodes));
            return;
        }
        cleanAttributes(node);
    });
};

/**
 * Reduce the markup a content type returns for a report cell to what a report cell needs.
 *
 * The report hands each completion detail to the content type's renderReportView() and writes what
 * comes back into the teacher's page. The detail's reportView is written by the learner's browser
 * and stored verbatim, and only three of the renderers that reach this page live in this
 * repository; the others interpolate it as they see fit, several of them raw. So the markup is
 * cleaned here, once, for every content type, rather than trusted to each.
 *
 * Parsed in a document with no browsing context, where nothing loads or runs, and serialised back.
 * Allowed: the elements in ALLOWED_ELEMENTS with class, title, alt, aria-*, role, the report's own
 * data attributes and Bootstrap's tooltip options; http(s), mailto and relative links; images from
 * this site or inline data:image ones. Everything else goes: script and the other elements in
 * DROPPED_ELEMENTS with their content, unknown elements down to their text, every on* handler,
 * style, id, and any other URL scheme.
 *
 * @param {string} html The markup a content type returned.
 * @returns {string} The same markup with everything outside the allowlist removed.
 */
export const sanitiseReportHtml = (html) => {
    const source = String(html ?? '');
    if (sanitised.has(source)) {
        return sanitised.get(source);
    }
    const doc = new DOMParser().parseFromString('<!DOCTYPE html><html><body></body></html>', 'text/html');
    doc.body.innerHTML = source;
    cleanChildren(doc.body);
    const result = doc.body.innerHTML;
    if (sanitised.size > 5000) {
        sanitised.clear();
    }
    sanitised.set(source, result);
    return result;
};
