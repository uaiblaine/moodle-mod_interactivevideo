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
    formatTime = () => '';
}

isolatePages();

describe.each([
    ['a video', 'ivplugin_contentbank/main', (type: any, annotation: any) => type.applyContent(annotation)],
    ['a flexbook', 'ivplugin_contentbank/fbmain', (type: any, annotation: any, $: any) =>
        type.applyContent(annotation, $('#message'))],
])('in %s', (_where, id, open) => {
    /** The interaction open, with an H5P in its frame; what an earlier visit left on it goes in the last argument. */
    const openH5p = async(completiontracking: string, earlier: any = {}) => {
        const page = openPage(BODY);
        page.modules['mod_interactivevideo/type/base'] = page.modules['mod_flexbook/type/base'] = {__esModule: true, default: Base};
        page.modules['mod_flexbook/state'] = {__esModule: true, default: {}};
        page.modules['mod_flexbook/utils'] = {safeParse: (json: string) => JSON.parse(json)};
        page.modules['mod_interactivevideo/sound'] = {play: jest.fn()};
        const type = new (page.load(id).default)([], {});
        const annotation: any = {
            id: 11, type: 'contentbank', completed: false, hascompletion: '1', completiontracking, xp: 2,
            advanced: JSON.stringify({savecurrentstate: '1'}), text1: '', char1: '', ...earlier,
        };
        // As both base classes do it: the completion is on the interaction before the request is sent.
        type.completiononview = jest.fn(() => {
            annotation.completed = true;
        });
        type.toggleCompletion = jest.fn(() => {
            annotation.completed = true;
        });
        (window as any).ANNOS = [{id: 11, duration: 0, newstarttime: 0}];
        await open(type, annotation, page.$);
        await settle(50);
        const frame = (document.querySelector('#message iframe') as any).contentWindow;
        let tell: (event: any) => unknown = () => undefined;
        const contents = {'cid-1': {contentUserData: [{state: ''}]}};
        frame.H5PIntegration = {contents};
        frame.H5P = {externalDispatcher: {off: () => undefined, on: (_name: string, listener: typeof tell) => {
            tell = listener;
        }}};
        await settle(50);
        return {
            type, annotation,
            answer: (state: string) => {
                contents['cid-1'].contentUserData[0].state = state;
            },
            /** The H5P reports its result, and the 1.5 seconds before the completion is sent go by. */
            result: async(more: any = {}) => {
                tell({data: {statement: {
                    verb: {id: 'http://adlnet.gov/expapi/verbs/completed'}, object: {id: 'x'}, context: {contextActivities: {}},
                    result: {score: {scaled: 1, raw: 1, max: 1}, ...more},
                }}});
                await settle(1600);
            },
            leave: async() => {
                document.dispatchEvent(new CustomEvent('interactionclose', {detail: {annotation: {id: 11}}}));
                await settle();
                return type.saveLog.mock.calls.map((call: any[]) => call[1].text1);
            },
        };
    };

    test('unfinished answers are saved when the interaction is left, and completed ones are not written over', async() => {
        const {type, annotation, answer, result, leave} = await openH5p('completepass');
        answer('some');
        await leave();
        expect(type.saveLog.mock.calls).toEqual([[annotation, {text1: '"some"', char1: 'contentbank'}, 5, true]]);
        answer('all');
        await result();
        expect(type.toggleCompletion.mock.calls[0][3].details).toBe('all');
        answer('');
        expect(await leave()).toEqual(['"some"']);
    });

    test.each(['view', 'manual'])('answers are saved after a completion by %s, which carries none', async(tracking) => {
        const {type, annotation, answer, leave} = await openH5p(tracking);
        if (tracking === 'manual') {
            type.toggleCompletion(11, 'mark-done', 'manual');
        }
        expect(annotation.completed).toBe(true);
        answer('answers');
        expect(await leave()).toEqual(['"answers"']);
    });

    test.each([
        ['saved, when it was by view', 'view', false, ['"the rest"']],
        ['saved, when it was by hand', 'manual', false, ['"the rest"']],
        ['left alone, when it brought its own', 'completepass', true, []],
        ['left alone, when nothing says what it brought', 'view', undefined, []],
    ])('answers given in a visit after the completion are %s', async(_what, tracking, answerslogged, saved) => {
        const {type, answer, leave} = await openH5p(tracking, {completed: true, answerslogged});
        expect(type.completiononview).not.toHaveBeenCalled();
        answer('the rest');
        expect(await leave()).toEqual(saved);
    });

    test('work a teacher grades is not written over, whatever the tracking is', async() => {
        const {type, answer, result, leave} = await openH5p('manual');
        answer('an essay');
        await result({extensions: {'https://h5p.org/x-api/ll/needs-grading': true}});
        expect(type.toggleCompletion).toHaveBeenCalledTimes(1);
        answer('');
        expect(await leave()).toEqual([]);
    });
});
