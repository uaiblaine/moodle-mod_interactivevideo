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
 * Tests for the chapter type in a flexbook (plugins/chapter/amd/src/fbmain.js).
 *
 * The book is a stand-in: its state object, with the pages in order, and what it is asked to open.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {isolatePages, openPage, settle} from './amd_page';

isolatePages();

/** A flexbook with these pages, by id. */
const openBook = (sequence: string[], more: any = {}) => {
    const page = openPage('<ul data-region="chapterlists"></ul>');
    const state: any = {
        sequence, direction: 'next', config: {}, currentanno: null, navigateToInteraction: jest.fn(() => Promise.resolve()),
        ctRenderer: {richtext: {renderChapterItem: (item: any) => `<li class="anno" data-id="${item.id}"></li>`}}, ...more,
    };
    page.modules['mod_flexbook/type/base'] = {__esModule: true, default: class {
        isEditMode = () => false;
    }};
    page.modules['mod_flexbook/state'] = {__esModule: true, default: state};
    page.modules['mod_flexbook/interaction-utils'] = {isGlobalInteraction: (item: any) => Number(item.timestamp) < 0};
    return {page, state, type: new (page.load('ivplugin_chapter/fbmain').default)()};
};

describe('a chapter that is not a cover leads on', () => {
    const next = 'next';
    const prev = 'prev';
    test.each([
        ['to the next page', next, '2', {}, '3', next],
        ['to the page it jumps to', next, '2', {jumpto: '@@ANNOID#4'}, '4', next],
        ['to a page stored without the prefix', next, '2', {jumpto: '4'}, '4', next],
        ['to the first page', next, '2', {jumpto: 'firstpage'}, '1', next],
        ['to the end screen it jumps to', next, '2', {jumpto: 'endscreen'}, 'endscreen', next],
        ['to the end screen as the last page', next, '4', {}, 'endscreen', next],
        ['to the next page when its target is gone', next, '2', {jumpto: '@@ANNOID#9'}, '3', next],
        ['to the next page when its target is itself', next, '1', {jumpto: 'firstpage'}, '2', next],
        ['back to the page before', prev, '2', {}, '1', prev],
        ['back to the page it names', prev, '3', {backto: '@@ANNOID#1'}, '1', prev],
        ['back to the page before when its target is gone', prev, '3', {backto: '@@ANNOID#9'}, '2', prev],
        ['back to the page before for the one last viewed, which is the one just left', prev, '3', {backto: 'previouslyviewed'},
            '2', prev],
        ['on again as the first page', prev, '1', {}, '2', next],
        ['on again as the first page, whatever it names', prev, '1', {backto: 'firstpage'}, '2', next],
    ])('%s', async(_what, direction, id, advanced, target, onward) => {
        const {state, type} = openBook(['1', '2', '3', '4'], {direction});
        await type.runInteraction({id: Number(id), intg1: '0', advanced: JSON.stringify(advanced)}, null);
        expect(state.navigateToInteraction.mock.calls).toEqual([[target, false, onward]]);
    });

    test('to the end screen when it is all there is', async() => {
        const {state, type} = openBook(['1'], {direction: prev});
        await type.runInteraction({id: 1, intg1: '0', advanced: '{}'}, null);
        expect(state.navigateToInteraction.mock.calls).toEqual([['endscreen', false, next]]);
    });
});

/**
 * The flexbook's player, as far as a chapter sees it: a page asked for while another opens waits, the direction is
 * forgotten once a page has run, and every page that opens gets an entry in the browser's history.
 */
const play = (chapters: Record<string, any>, at: string) => {
    const {state, type} = openBook(['1', '2', '3', '4', '5']);
    const entries = [at];
    const url = (aid: string) => `/mod/flexbook/view.php?id=3&aid=${aid}`;
    window.history.replaceState({}, '', url(at));
    jest.spyOn(window.history, 'replaceState').mockImplementation((_state, _title, to) => {
        entries[entries.length - 1] = new URL(String(to), window.location.href).searchParams.get('aid') as string;
        History.prototype.replaceState.call(window.history, {}, '', to);
    });
    let opening = false;
    let queued: any[] | null = null;
    const opened: string[] = [];
    state.currentanno = {id: at};
    state.navigateToInteraction = async(id: string, force: boolean, direction: string) => {
        if (opening) {
            queued = [id, force, direction];
            return;
        }
        if (opened.push(id) > 20) {
            throw new Error('The book does not come to rest');
        }
        opening = true;
        if (new URL(window.location.href).searchParams.get('aid') !== id) {
            entries.push(id);
            window.history.pushState({}, '', url(id));
        }
        if (id in chapters) {
            await type.runInteraction({id, intg1: '0', advanced: JSON.stringify(chapters[id])}, null);
        }
        state.direction = 'next';
        state.currentanno = {id};
        opening = false;
        const next = queued as any;
        queued = null;
        if (next) {
            await state.navigateToInteraction(...next);
        }
    };
    const go = async(id: string, direction: string) => {
        state.direction = direction;
        await state.navigateToInteraction(id, false, direction);
        return state.currentanno.id;
    };
    return {go, entries, opened};
};

describe('chapters that are not covers, one after the other', () => {
    test.each([
        ['are passed going back', {'3': {}, '4': {}}, '5', '4', 'prev', '2'],
        ['are passed going on', {'2': {}, '3': {}}, '1', '2', 'next', '4'],
        ['lead on again when nothing is before them', {'1': {}, '2': {}}, '3', '2', 'prev', '3'],
        ['lead to the page the first names, and on from there', {'4': {backto: '@@ANNOID#2'}, '2': {}}, '5', '4', 'prev', '1'],
        ['are passed going on after a way back', {'2': {jumpto: '@@ANNOID#4'}, '4': {}}, '1', '2', 'next', '5'],
    ])('%s', async(_what, chapters, at, id, direction, rest) => {
        expect(await play(chapters, at).go(id, direction)).toBe(rest);
    });

    test('a way back that is over says nothing of the next way on', async() => {
        const {go} = play({'3': {}, '4': {}}, '5');
        expect(await go('4', 'prev')).toBe('2');
        expect(await go('3', 'next')).toBe('5');
    });
});

test.each([
    ['to the next page', {}, '4'],
    ['to a page further on', {jumpto: '@@ANNOID#5'}, '5'],
    ['to the end screen', {jumpto: 'endscreen'}, 'endscreen'],
])('a chapter that leads %s leaves no place of its own in the browser\'s history', async(_what, advanced, to) => {
    const {go, entries} = play({'3': advanced}, '2');
    await go('3', 'next');
    expect(entries).toEqual(['2', to]);
});

test('a chapter leaves the address alone when it is not in it', async() => {
    const {type} = openBook(['1', '2']);
    window.history.replaceState({}, '', '/mod/flexbook/view.php?id=3&aid=2');
    await type.runInteraction({id: 1, intg1: '0', advanced: '{}'}, null);
    expect(window.location.search).toBe('?id=3&aid=2');
});

describe('the list of chapters', () => {
    const pages = [
        {id: 1, type: 'chapter', order: 1, formattedtitle: 'One', timestamp: 0},
        {id: 2, type: 'richtext', order: 2, hascompletion: '1', completed: true, timestamp: 0},
        {id: 3, type: 'richtext', order: 3, hascompletion: '1', completed: false, timestamp: 0},
    ];

    test.each([
        ['leaves out a page that was removed, and counts it', false, ['3']],
        ['shows a teacher every page', true, ['2', '3']],
    ])('%s', async(_what, iseditor, listed) => {
        const {type} = openBook(['1', '3'], {config: {iseditor}});
        await type.renderChapters(pages);
        await settle();
        expect([...document.querySelectorAll('.anno')].map((one) => one.getAttribute('data-id'))).toEqual(listed);
        expect(document.querySelector('.chapter-progress')?.textContent).toBe('1/2');
    });
});
