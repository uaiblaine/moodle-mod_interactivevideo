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
 * Tests for the report page: amd/src/report.js and report_base.js around a stand-in for the DataTables table.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {isolatePages, openPage, settle, until, type Page} from './amd_page';

const DETAIL = JSON.stringify({id: 11, xp: 1, hasDetails: true, reportView: '##today|1m|1'});
const ROW = {
    id: 4, completionid: 7, fullname: 'Ana "Souza"', timecreated: 1, timecompleted: 1, xp: 1, completionpercentage: 100,
    initials: 'AS', completeditems: '["11"]', completiondetails: JSON.stringify([DETAIL]),
};
const ITEM = {
    id: '11', type: 'fixture', title: 'Quiz', formattedtitle: 'Quiz', timestamp: 0, xp: 1, advanced: '{}',
    prop: JSON.stringify({name: 'fixture', amdmodule: 'local_fixture/main', icon: 'bi bi-star'}),
};
const BODY = `<span id="iv-m-version" data-value="503"></span>
    <textarea id="itemsdata">${JSON.stringify([ITEM])}</textarea>
    <div id="reporttable"><div id="background-loading"></div>
    <table id="completiontable"><thead><tr><th id="participant">Participant</th>
        <th class="rotate" data-item="11" data-type="fixture"><a role="button" tabindex="0">Quiz</a></th>
        <th class="profilefield" id="city">City</th><th class="profilefield" id="profile_field_motto">Motto</th></tr></thead>
        <tbody><tr id="4"><td class="learner"></td><td class="data-cell" data-item="11" data-type="fixture"></td></tr>
        </tbody></table></div>`;

/** What ajax.php answers to an action: a promise as jQuery's, made with the page's own. */
type Answer = ($: any, action: string) => any;

const answer = (value: unknown): Answer => ($) => $.Deferred().resolve(value).promise();

const lost: Answer = ($) => $.Deferred().reject({status: 500}).promise();

interface Report {
    page: Page;
    /** What the table was built with, or null when it never was. */
    options: any;
    /** The row the table holds, and whether it was written back. */
    row: any;
    written: () => boolean;
}

isolatePages();
jest.setTimeout(30000);

/** The report page, with these answers by action. */
const open = async(answers: Record<string, Answer> = {}, missing: string[] = []): Promise<Report> => {
    const page = openPage(BODY);
    const {$} = page;
    const report: Report = {page, options: null, row: {...ROW}, written: () => written};
    let written = false;
    const table: any = {
        on: () => table, one: () => table, draw: () => table,
        table: () => ({body: () => $('#completiontable tbody')[0]}),
        rows: () => ({data: () => ({toArray: () => [report.row]})}),
        row: () => ({data: (next?: any) => {
            written = written || Boolean(next);
            return next ? table : report.row;
        }}),
    };
    missing.forEach((id) => page.missing.add(id));
    page.modules['mod_interactivevideo/player/loader'] = {};
    page.modules['mod_interactivevideo/sound'] = {effects: () => ({})};
    page.modules['mod_interactivevideo/spreadsheet_export'] = {spreadsheetSafe: (value: unknown) => value};
    const Base = page.load('mod_interactivevideo/type/base').default;
    page.modules['local_fixture/main'] = {default: class extends Base {}};
    const all: Record<string, Answer> = {get_report_data_by_group: answer([report.row]), ...answers};
    $.ajax = (request: any) => all[request.data.action]($, request.data.action);
    $.fn.dataTable = {ext: {search: [], type: {search: {}}}, render: {text: () => ({display: (value: unknown) => value})}};
    $.fn.DataTable = function(options: any) {
        report.options = options;
        const draw = (cell: string, column: any) =>
            $(cell).html(column.render(report.row[column.data] ?? report.row, 'display', report.row));
        draw('td.learner', options.columns.find((column: any) => column.data === 'picture'));
        draw('td.data-cell', options.columns.find((column: any) => column.itemid));
        return table;
    };
    page.load('mod_interactivevideo/report').init(1, 0, 10, [11], 0, 'url', 'html5video', {}, 3, 0, 100, '', 'Video',
        {canedit: 1, servermode: false, interactionsort: false});
    await until(() => report.options !== null || loading().style.display === 'none');
    await settle(20);
    return report;
};

const press = (target: Element, key: string, type = 'keydown') => {
    const event = new KeyboardEvent(type, {key, bubbles: true, cancelable: true});
    target.dispatchEvent(event);
    return event;
};

const loading = () => document.getElementById('background-loading') as HTMLElement;

describe('a report that cannot be loaded', () => {
    test('says so instead of loading for ever', async() => {
        const {page, options} = await open({get_report_data_by_group: lost});
        expect(options).toBeNull();
        expect(loading().style.display).toBe('none');
        expect(page.load('core/notification').addNotification).toHaveBeenCalledWith(
            expect.objectContaining({type: 'error', message: '[reportnotloaded, mod_interactivevideo]'}));
    });

    test('is shown without the content type whose module does not load', async() => {
        const {options} = await open({}, ['local_fixture/main']);
        expect(options).not.toBeNull();
        expect(document.querySelector('td.data-cell .completion-detail')).not.toBeNull();
    });
});

describe('clearing a cell', () => {
    const clear = async(reply: Answer, missing: string[] = []) => {
        const report = await open({delete_completion_data: reply}, missing);
        const bin = document.querySelector('td.data-cell .delete-cell') as Element;
        bin.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));
        await until(() => report.written() || report.page.toasts.length > 0);
        await settle(20);
        return report;
    };

    const LOADS = [[[] as string[]], [['local_fixture/main']]];

    test.each(LOADS)('shows it done once the server says so (missing: %p)', async(missing) => {
        const {page, row, written} = await clear(answer('{"id": 7}'), missing);
        expect(written()).toBe(true);
        expect(row.completiondetails).toContain('deleted');
        expect(page.toasts.map((toast) => toast.config.type)).toEqual(['success']);
    });

    test.each([
        ['refuses', answer('{"error": "Not yours", "errorcode": "nopermission"}'), 'Not yours'],
        ['does not answer', lost, '[completionreseterror, mod_interactivevideo]'],
    ])('leaves the row and says why when the server %s', async(_, reply, message) => {
        const {page, row, written} = await clear(reply);
        expect(written()).toBe(false);
        expect(row.completiondetails).toBe(ROW.completiondetails);
        expect(page.toasts).toEqual([{message, config: {type: 'danger'}}]);
    });
});

describe('from the keyboard', () => {
    test('Enter on an interaction\'s title opens its report, named after it, and does not sort', async() => {
        await open();
        const sorted = jest.fn();
        const header = document.querySelector('th.rotate') as HTMLElement;
        header.addEventListener('keydown', sorted);
        header.addEventListener('keypress', sorted);
        const title = header.querySelector('a') as HTMLElement;
        press(title, 'a');
        expect(sorted).toHaveBeenCalledTimes(1);
        press(title, 'Enter');
        press(title, 'Enter', 'keypress');
        await settle(20);
        expect(sorted).toHaveBeenCalledTimes(1);
        const label = document.getElementById('annotation-modal')?.getAttribute('aria-labelledby') as string;
        expect(document.getElementById(label)?.textContent?.trim()).toBe('Quiz');
    });

    test('a completion mark can be reached, says what it is and opens the learner\'s work', async() => {
        const {page} = await open();
        const opened = jest.spyOn(page.load('mod_interactivevideo/report_base').default, 'openCompletionDetail')
            .mockImplementation(() => Promise.resolve());
        const mark = document.querySelector('td.data-cell .completion-detail') as HTMLElement;
        expect(mark.getAttribute('tabindex')).toBe('0');
        expect(mark.getAttribute('role')).toBe('button');
        expect(mark.querySelector('i[role="img"]')?.getAttribute('aria-label')).toBe('[completed, mod_interactivevideo]');
        press(mark, 'Tab');
        expect(opened).not.toHaveBeenCalled();
        press(mark, ' ');
        await settle();
        expect(opened).toHaveBeenCalledWith(expect.objectContaining({itemId: 11, userid: '4'}));
    });
});

test('the selection box carries the learner\'s name and the paging buttons theirs', async() => {
    const {options} = await open();
    expect(document.querySelector('td.learner input.bulk')?.getAttribute('aria-label')).toBe('Ana "Souza"');
    expect(options.language.aria.paginate).toEqual({
        first: '[first, mod_interactivevideo]', last: '[last, mod_interactivevideo]',
        next: '[next, mod_interactivevideo]', previous: '[previous, mod_interactivevideo]',
    });
    expect(options.buttons.map((button: any) => button.titleAttr)).toEqual([
        '[copy, mod_interactivevideo]', '[reportcolumns, mod_interactivevideo]']);
});

test('what a learner wrote is text in the search as in the cell, and is sorted as written', async() => {
    const {options} = await open();
    const written = '<img src="x" onerror="alert(1)"> & co';
    const text = '&lt;img src=&quot;x&quot; onerror=&quot;alert(1)&quot;&gt; &amp; co';
    const row = {city: written, customfields: [{shortname: 'motto', value: written, formatted: '<p>Shown</p>'}]};
    const cell = (id: string, type: string) => options.columns.find((column: any) => column.data === id)
        .render((row as any)[id], type, row);
    const types = ['display', 'filter', 'sort'];
    expect(types.map((type) => cell('city', type))).toEqual([text, text, written]);
    expect(types.map((type) => cell('profile_field_motto', type))).toEqual(['<p>Shown</p>', text, written]);
});
