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
 * Tests for the rows the editor sends for an export (amd/src/package_rows.js).
 *
 * The server's half, what an import makes of them, is in tests/bulk_upload_import_test.php.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {isolatePages, openPage} from './amd_page';

isolatePages();

test('the rows are sent with no tag in them, and read back as they are', () => {
    (window as any).M = {cfg: {wwwroot: 'https://example.com'}};
    const {packRows} = openPage('').load('mod_interactivevideo/package_rows');
    const row = {id: '1', content: '<p>Write &lt;h1&gt;Title&lt;/h1&gt; &amp; a \\u003c</p>'};
    const sent = packRows([row]);
    expect(sent).not.toMatch(/[<>]/);
    expect(JSON.parse(sent)).toEqual([{...row, wwwroot: 'https://example.com', packversion: 2}]);
    expect(row).not.toHaveProperty('packversion');
});
