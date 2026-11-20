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
 * Tests for the MP4 top-level box reader (js/esm/src/box_reader.ts).
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {indexFirst, parseBoxHeader} from '../src/box_reader';
import type {ByteReader} from '../src/box_reader';

/**
 * A box header: a 32-bit size, or 1 and a 64-bit size, then the type.
 *
 * @param type The four characters.
 * @param size The whole box's size.
 * @param large Whether to write the 64-bit form.
 * @returns The bytes.
 */
const header = (type: string, size: number, large = false): Uint8Array => {
    const bytes = new Uint8Array(large ? 16 : 8);
    const view = new DataView(bytes.buffer);
    view.setUint32(0, large ? 1 : size);
    for (let i = 0; i < 4; i++) {
        bytes[4 + i] = type.charCodeAt(i);
    }
    if (large) {
        view.setUint32(8, Math.floor(size / 4294967296));
        view.setUint32(12, size % 4294967296);
    }
    return bytes;
};

/**
 * A file made of boxes, each its header followed by zeros.
 *
 * @param boxes The boxes.
 * @returns The bytes.
 */
const file = (boxes: Array<[string, number]>): Uint8Array => {
    const total = boxes.reduce((sum, [, size]) => sum + size, 0);
    const bytes = new Uint8Array(total);
    let offset = 0;
    for (const [type, size] of boxes) {
        bytes.set(header(type, size), offset);
        offset += size;
    }
    return bytes;
};

const reader = (bytes: Uint8Array): ByteReader =>
    async(offset: number, length: number) => bytes.slice(offset, offset + length);

describe('box headers', () => {
    it('reads a 32-bit and a 64-bit size', () => {
        expect(parseBoxHeader(header('moov', 1234))).toEqual({type: 'moov', size: 1234, headerSize: 8});
        expect(parseBoxHeader(header('mdat', 5 * 4294967296 + 7, true))).toEqual(
            {type: 'mdat', size: 5 * 4294967296 + 7, headerSize: 16});
    });

    it('refuses too few bytes, an unprintable type and a size below the header', () => {
        expect(parseBoxHeader(new Uint8Array(4))).toBeNull();
        expect(parseBoxHeader(new Uint8Array([0, 0, 0, 16, 0, 1, 2, 3]))).toBeNull();
        expect(parseBoxHeader(header('free', 4))).toBeNull();
    });
});

describe('index first', () => {
    it('answers 1 when moov comes before mdat', async() => {
        const bytes = file([['ftyp', 24], ['moov', 100], ['mdat', 200]]);
        expect(await indexFirst(reader(bytes), bytes.length)).toBe(1);
    });

    it('answers 0 when mdat comes first', async() => {
        const bytes = file([['ftyp', 24], ['free', 8], ['mdat', 200], ['moov', 100]]);
        expect(await indexFirst(reader(bytes), bytes.length)).toBe(0);
    });

    it('reads a QuickTime file that does not start with ftyp, as the server does', async() => {
        const bytes = file([['wide', 8], ['moov', 100], ['mdat', 200]]);
        expect(await indexFirst(reader(bytes), bytes.length)).toBe(1);
    });

    it('answers -1 for a file that is not ISO BMFF, or that ends before either box', async() => {
        const notmp4 = file([['RIFF', 40]]);
        expect(await indexFirst(reader(notmp4), notmp4.length)).toBe(-1);
        const short = file([['ftyp', 24], ['free', 16]]);
        expect(await indexFirst(reader(short), short.length)).toBe(-1);
    });
});
