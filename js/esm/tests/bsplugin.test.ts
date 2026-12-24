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
 * Tests for the module that stands in for Bootstrap's jQuery interface (amd/src/bsplugin.js).
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {openPage} from './amd_page';

const BODY = '<button id="one" title="First">x</button><button id="two" style="display: none" title="Second">y</button>';

describe('on a page load where Bootstrap did not register its jQuery interface', () => {
    test('the interface is missing until the module loads, and is there for the content types afterwards', () => {
        const page = openPage(BODY);
        expect(page.$.fn.tooltip).toBeUndefined();
        page.load('mod_interactivevideo/bsplugin');
        expect(page.$.fn.tooltip.Constructor).toBe(page.bootstrap.Tooltip);
        expect(page.$.fn.modal.Constructor).toBe(page.bootstrap.Modal);
        page.$('#one').tooltip();
        expect(page.bootstrap.Tooltip.getInstance(document.getElementById('one'))).not.toBeNull();
    });

    test('hiding a tooltip that was never created does nothing', () => {
        const page = openPage(BODY);
        const {hideTooltips} = page.load('mod_interactivevideo/bsplugin');
        expect(() => hideTooltips(page.$('#one'))).not.toThrow();
        expect(page.bootstrap.Tooltip.getInstance(document.getElementById('one'))).toBeNull();
    });

    test('showing creates the tooltip, and leaves out an element that is not drawn', () => {
        const page = openPage(BODY);
        const {showTooltips} = page.load('mod_interactivevideo/bsplugin');
        expect(() => showTooltips(page.$('button'))).not.toThrow();
        expect(page.bootstrap.Tooltip.getInstance(document.getElementById('one'))).not.toBeNull();
        expect(page.bootstrap.Tooltip.getInstance(document.getElementById('two'))).toBeNull();
    });
});

test('the interface Bootstrap registered is left alone', () => {
    const page = openPage(BODY, true);
    const registered = () => 'registered';
    page.$.fn.tooltip = registered;
    page.load('mod_interactivevideo/bsplugin');
    expect(page.$.fn.tooltip).toBe(registered);
});

test('a renamed control says its new name in its label and in the tooltip that exists', () => {
    const page = openPage('<button id="one" aria-label="Play" title="Play">x</button>');
    const {createTooltips, renameControl} = page.load('mod_interactivevideo/bsplugin');
    const button = document.getElementById('one') as HTMLElement;
    createTooltips(page.$('#one'), {animation: false});
    renameControl(page.$('#one'), 'Pause');
    expect(button.getAttribute('aria-label')).toBe('Pause');
    const tooltip = page.bootstrap.Tooltip.getInstance(button);
    tooltip.show();
    expect(tooltip.tip.textContent).toBe('Pause');
});

test('closing the interaction popup tells the core modal behind it', () => {
    const page = openPage('<div id="annotation-modal"></div>');
    const {closeInteractionPopup} = page.load('mod_interactivevideo/bsplugin');
    const hidden = jest.fn();
    page.$('#annotation-modal').on('modal:hidden', hidden);
    closeInteractionPopup();
    expect(hidden).toHaveBeenCalledTimes(1);
    page.$('#annotation-modal').remove();
    expect(() => closeInteractionPopup()).not.toThrow();
});
