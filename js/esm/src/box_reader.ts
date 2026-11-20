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
 * Whether an MP4 file carries its index (moov) before its media data (mdat).
 *
 * Mediabunny does not report it (docs/video-upload-pipeline.md, section 5), so the top-level box headers
 * are read here, 16 bytes at a time through a reader the caller supplies (File.slice() in the page, an
 * array in the tests). The server's classes/local/video/mp4_box_reader.php reads the same boxes after
 * the upload, and its answer is the one that counts.
 *
 * @module     mod_interactivevideo/box_reader
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** Reads length bytes at offset; fewer at the end of the file. */
export type ByteReader = (offset: number, length: number) => Promise<Uint8Array>;

/** A top-level box header. */
export interface BoxHeader {
    /** The four-character type. */
    type: string;
    /** The whole box's size in bytes, header included; 0 for "to the end of the file". */
    size: number;
    /** The header's own length: 8, or 16 with a 64-bit size. */
    headerSize: number;
}

/** No more boxes are read than this: an index-first file names moov within the first few. */
export const MAX_BOXES = 32;

/**
 * Parse a box header from the bytes at its start.
 *
 * @param bytes At least 8 bytes, 16 when the size is 64-bit.
 * @returns The header, or null when the bytes are too few or the type is not four printable characters.
 */
export const parseBoxHeader = (bytes: Uint8Array): BoxHeader | null => {
    if (bytes.length < 8) {
        return null;
    }
    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    let size = view.getUint32(0);
    const type = String.fromCharCode(bytes[4], bytes[5], bytes[6], bytes[7]);
    if (!/^[\x20-\x7e]{4}$/.test(type)) {
        return null;
    }
    let headerSize = 8;
    if (size === 1) {
        if (bytes.length < 16) {
            return null;
        }
        size = view.getUint32(8) * 4294967296 + view.getUint32(12);
        headerSize = 16;
    }
    if (size !== 0 && size < headerSize) {
        return null;
    }
    return {type, size, headerSize};
};

/**
 * Walk the top-level boxes until moov or mdat.
 *
 * @param read The reader.
 * @param fileSize The file size.
 * @returns 1 when moov comes first, 0 when mdat does, -1 when neither was found or the file is not ISO BMFF
 *     (the value check_video takes as indexfirst).
 */
export const indexFirst = async(read: ByteReader, fileSize: number): Promise<number> => {
    let offset = 0;
    for (let count = 0; count < MAX_BOXES && offset + 8 <= fileSize; count++) {
        const header = parseBoxHeader(await read(offset, 16));
        if (!header) {
            return -1;
        }
        if (count === 0 && header.type !== 'ftyp') {
            return -1;
        }
        if (header.type === 'moov') {
            return 1;
        }
        if (header.type === 'mdat') {
            return 0;
        }
        if (header.size === 0) {
            return -1;
        }
        offset += header.size;
    }
    return -1;
};

/**
 * A reader over a Blob.
 *
 * @param blob The file.
 * @returns The reader.
 */
export const blobReader = (blob: Blob): ByteReader =>
    async(offset: number, length: number): Promise<Uint8Array> =>
        new Uint8Array(await blob.slice(offset, offset + length).arrayBuffer());
