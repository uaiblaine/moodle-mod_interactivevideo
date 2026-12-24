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
 * Tests for what the content bank type saves of an H5P attempt when its interaction is left, in a video and in a flexbook.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {isolatePages, openPage, settle} from './amd_page';

const BODY = `<div id="message" data-id="11" class="active">
    <div id="title"><button id="completiontoggle"></button></div><div class="modal-body"></div></div>`;

/** What both modules' base classes give the type, as far as saving an attempt goes. */
class Base {
    cache: Record<string, string> = {};
    userid = 5;
    saveLog = jest.fn(() => Promise.resolve());
    getLogs = () => Promise.resolve([]);
    render = () => Promise.resolve('<iframe></iframe>');
    isEditMode = () => false;
    showContentLoader = () => undefined;
    postContentRender = () => undefined;
}

isolatePages();

describe.each([
    ['a video', 'ivplugin_contentbank/main', (type: any, annotation: any) => type.applyContent(annotation)],
    ['a flexbook', 'ivplugin_contentbank/fbmain', (type: any, annotation: any, $: any) =>
        type.applyContent(annotation, $('#message'))],
])('in %s', (_where, id, open) => {
    test('unfinished answers are saved when the interaction is left, and completed ones are not written over', async() => {
        const page = openPage(BODY);
        page.modules['mod_interactivevideo/type/base'] = page.modules['mod_flexbook/type/base'] = {__esModule: true, default: Base};
        page.modules['mod_flexbook/state'] = {__esModule: true, default: {}};
        page.modules['mod_flexbook/utils'] = {safeParse: (json: string) => JSON.parse(json)};
        page.modules['mod_interactivevideo/sound'] = {play: jest.fn()};
        const type = new (page.load(id).default)([], {});
        const annotation = {
            id: 11, type: 'contentbank', completed: false, hascompletion: '1', completiontracking: 'completepass',
            advanced: JSON.stringify({savecurrentstate: '1'}), text1: '', char1: '',
        };
        await open(type, annotation, page.$);
        await settle(50);
        (document.querySelector('#message iframe') as any).contentWindow.H5PIntegration = {
            contents: {'cid-1': {contentUserData: [{state: 'answers'}]}},
        };
        const leave = () => document.dispatchEvent(new CustomEvent('interactionclose', {detail: {annotation: {id: 11}}}));
        leave();
        await settle();
        expect(type.saveLog.mock.calls).toEqual([[annotation, {text1: '"answers"', char1: 'contentbank'}, 5, true]]);
        annotation.completed = true;
        leave();
        await settle();
        expect(type.saveLog).toHaveBeenCalledTimes(1);
    });
});
