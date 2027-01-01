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
 * Tests for the list of the editor's import dialogue (amd/src/import_rows.js).
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {isolatePages, openPage} from './amd_page';

isolatePages();

const contentTypes = [
    {name: 'richtext', icon: 'bi bi-text', allowmultiple: true},
    {name: 'single', icon: 'bi bi-one', allowmultiple: false},
    {name: 'paid', icon: 'bi bi-cash', allowmultiple: true, inactive: true},
];

const listed = (rows: any[], annotations: any[] = []) => openPage('').load('mod_interactivevideo/import_rows')
    .describeRows(rows, {contentTypes, annotations, start: 10, end: 60});

test('an interaction of a type the site does not enable is listed as unavailable and the others stay available', () => {
    const rows = listed([
        {id: '2', type: 'gone', timestamp: 30},
        {id: '1', type: 'richtext', timestamp: 20},
    ]);
    expect(rows.map((row: any) => [row.id, row.disabled, row.unavailable])).toEqual([
        ['1', false, ''],
        ['2', true, 'contenttypeunknown'],
    ]);
    expect(rows[0].icon).toBe('bi bi-text');
    expect(JSON.parse(rows[0].prop)).toEqual(contentTypes[0]);
    expect(rows[1].icon).toBeTruthy();
});

test('an interaction of a paid type that is not activated cannot be chosen', () => {
    const [row] = listed([{id: '1', type: 'paid', timestamp: 20}]);
    expect([row.disabled, row.unavailable]).toEqual([true, 'contenttypenotusable']);
});

test('a type allowed once is closed only when this activity has one', () => {
    const rows = [{id: '1', type: 'single', timestamp: 20}];
    expect(listed(rows)[0].disabled).toBe(false);
    const [taken] = listed(rows, [{type: 'single'}]);
    expect([taken.disabled, taken.unavailable]).toEqual([true, '']);
});

test('a time outside this video is marked, and a row without a time is not', () => {
    const rows = listed([5, 20, 70, -1].map((timestamp) => ({id: String(timestamp), type: 'richtext', timestamp})));
    expect(rows.map((row: any) => [row.timestamp, row.outside])).toEqual([[-1, false], [5, true], [20, false], [70, true]]);
});
