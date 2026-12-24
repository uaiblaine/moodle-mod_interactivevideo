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
 * Bootstrap's tooltips and dropdowns, and the interaction popup, without Bootstrap's jQuery interface.
 *
 * Bootstrap 5 registers $.fn.tooltip and the others only when window.jQuery exists as its module evaluates, and
 * nothing in Moodle 5.3 orders the two, so on some page loads those methods are missing and a handler that calls one
 * stops there. Every module of this plugin calls these functions instead (tests/bootstrap_plugin_calls_test.php).
 *
 * @module     mod_interactivevideo/bsplugin
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import $ from 'jquery';
import {Dropdown, Modal, Popover, Tooltip} from 'bootstrap';
import ModalEvents from 'core/modal_events';

/* The content types of other plugins still call the jQuery interface, and five of them ship no source to change.
   They load after this module, so on a page load where Bootstrap did not register it, it is registered here. */
Object.entries({dropdown: Dropdown, modal: Modal, popover: Popover, tooltip: Tooltip}).forEach(([name, Plugin]) => {
    if (typeof $.fn[name] === 'undefined') {
        $.fn[name] = Plugin.jQueryInterface;
        $.fn[name].Constructor = Plugin;
    }
});

/**
 * Create the tooltip of each element that has none yet.
 *
 * @param {jQuery} $elements The elements.
 * @param {Object} [options] Bootstrap's tooltip options.
 */
export const createTooltips = ($elements, options = {}) => {
    $elements.each((_, element) => {
        Tooltip.getOrCreateInstance(element, options);
    });
};

/**
 * Show the tooltip of each visible element, creating the ones that do not exist yet.
 *
 * @param {jQuery} $elements The elements.
 */
export const showTooltips = ($elements) => {
    $elements.each((_, element) => {
        // Bootstrap throws for an element hidden this way.
        if (element.style.display !== 'none') {
            Tooltip.getOrCreateInstance(element).show();
        }
    });
};

/**
 * Hide the tooltip of each element that has one.
 *
 * @param {jQuery} $elements The elements.
 */
export const hideTooltips = ($elements) => {
    $elements.each((_, element) => {
        Tooltip.getInstance(element)?.hide();
    });
};

/**
 * Give a control its new name: what a screen reader announces and what its tooltip shows.
 *
 * A tooltip reads its attributes once, when it is created, so one that exists is told as well.
 *
 * @param {jQuery} $control The control.
 * @param {string} text The name, as plain text.
 */
export const renameControl = ($control, text) => {
    $control.attr({'aria-label': text, 'data-bs-title': text});
    $control.filter('[title]').attr('title', text);
    $control.each((_, element) => {
        Tooltip.getInstance(element)?.setContent({'.tooltip-inner': text});
    });
};

/**
 * Place an open dropdown again after its content changed.
 *
 * @param {jQuery} $toggles The dropdowns' toggles.
 */
export const updateDropdowns = ($toggles) => {
    $toggles.each((_, element) => {
        Dropdown.getInstance(element)?.update();
    });
};

/**
 * Forget each dropdown, so that its next opening reads its attributes again.
 *
 * @param {jQuery} $toggles The dropdowns' toggles.
 */
export const disposeDropdowns = ($toggles) => {
    $toggles.each((_, element) => {
        Dropdown.getInstance(element)?.dispose();
    });
};

/**
 * Close the interaction popup that is open, if any.
 *
 * #annotation-modal is one of core's modals, which its opener destroys on core's hidden event, backdrop included;
 * the annotation content types open one of Bootstrap's own under the same id.
 */
export const closeInteractionPopup = () => {
    const popup = document.getElementById('annotation-modal');
    if (!popup) {
        return;
    }
    Modal.getInstance(popup)?.hide();
    $(popup).trigger(ModalEvents.hidden);
};
