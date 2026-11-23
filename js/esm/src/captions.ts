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
 * Read the captions embedded in a chosen MP4 or MOV, so a converted copy can carry them.
 *
 * Mediabunny reads no tx3g track (its subtitle codecs are WebVTT only), so its conversion drops the timed text a screen
 * recorder writes. The subtitle tracks are read here instead, from the file's own sample tables: the moov box is read
 * once, each trak whose handler is 'sbtl', 'text' or 'subt' (the first 16, as the server reads) gives its codec (the
 * stsd entry), its language (mdhd) and where and when each sample is (stts, stsc, stsz, stco or co64), and only the
 * samples' bytes are then read, through File.slice(). A tx3g sample is a 16-bit length and that much text; a wvtt
 * sample is a vttc box whose payl box is the cue text. The cues are written as WebVTT, which Mediabunny's
 * TextSubtitleSource turns into a wvtt track of the copy (video_convert). The server reads the same two formats from
 * the uploaded file with ffprobe (classes/local/video/embedded_captions.php); the two must agree on the escaping.
 *
 * @module     mod_interactivevideo/captions
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {MAX_BOXES, parseBoxHeader} from './box_reader';
import type {ByteReader} from './box_reader';

/** One cue: start and end in seconds, WebVTT cue text. */
export interface Cue {
    start: number;
    end: number;
    text: string;
}

/** Where and when one sample of a track is. */
export interface SampleRef {
    offset: number;
    size: number;
    /** The start, in the track's timescale. */
    time: number;
    /** The duration, in the track's timescale. */
    duration: number;
}

/** A subtitle track as its sample tables describe it. */
export interface SubtitleTrackInfo {
    /** The stsd entry's type: 'tx3g', 'wvtt', 'stpp'... */
    codec: string;
    /** The ISO 639-2/T code of mdhd, or null for 'und' or none. */
    language: string | null;
    timescale: number;
    samples: SampleRef[];
}

/** A track whose cues were read. */
export interface CaptionTrack {
    language: string | null;
    cues: Cue[];
}

/** What a file carries: how many subtitle tracks, how many of them could not be read, and the cues of the others. */
export interface EmbeddedCaptions {
    /** The subtitle tracks found, readable or not. */
    found: number;
    /** The tracks of a codec not read here, or whose samples failed to read. */
    unreadable: number;
    /** The tracks read that hold at least one cue. */
    tracks: CaptionTrack[];
}

/** What became of a source's embedded captions in a copy: it had none, the copy keeps them all, or it lost some. */
export type CaptionsOutcome = 'none' | 'kept' | 'lost';

/** The subtitle codecs read here, as the stsd entry names them. */
export const READABLE_CODECS = ['tx3g', 'wvtt'];

/** The handler types of a subtitle or timed text track. */
export const SUBTITLE_HANDLERS = ['sbtl', 'text', 'subt'];

/** The largest moov read whole, in bytes; a larger one is not read for captions. */
export const MAX_MOOV_BYTES = 64 * 1024 * 1024;

/** The most cues kept per track, as the server keeps (embedded_captions::MAX_CUES). */
export const MAX_CUES = 20000;

/** The most subtitle tracks read from one file, as the server reads (embedded_captions::MAX_TRACKS). */
export const MAX_TRACKS = 16;

/** The largest subtitle sample read, in bytes. */
export const MAX_SAMPLE_BYTES = 65536;

/** The latest time a WebVTT timestamp is written with, in seconds, as the server (embedded_captions::MAX_SECONDS). */
export const MAX_SECONDS = 359999.999;

/** A box inside a byte array: its type, and where its body starts and ends. */
interface Box {
    type: string;
    body: number;
    end: number;
}

/**
 * The boxes between two offsets of a byte array; reading stops at the first malformed header.
 *
 * @param bytes The bytes.
 * @param start Where the first box starts.
 * @param end Where the last box ends.
 * @returns The boxes.
 */
export const childBoxes = (bytes: Uint8Array, start: number, end: number): Box[] => {
    const boxes: Box[] = [];
    let offset = start;
    while (offset + 8 <= end && boxes.length < MAX_BOXES) {
        const header = parseBoxHeader(bytes.subarray(offset, Math.min(end, offset + 16)));
        if (!header) {
            break;
        }
        const size = header.size === 0 ? end - offset : header.size;
        if (offset + size > end) {
            break;
        }
        boxes.push({type: header.type, body: offset + header.headerSize, end: offset + size});
        offset += size;
    }
    return boxes;
};

/**
 * The first child box of a type.
 *
 * @param bytes The bytes.
 * @param parent The parent, or null.
 * @param type The four characters.
 * @returns The box, or null.
 */
const child = (bytes: Uint8Array, parent: Box | null, type: string): Box | null =>
    parent ? childBoxes(bytes, parent.body, parent.end).find((box) => box.type === type) ?? null : null;

/**
 * Follow a path of child boxes.
 *
 * @param bytes The bytes.
 * @param from The box to start in.
 * @param path The types, outermost first.
 * @returns The box, or null.
 */
const descend = (bytes: Uint8Array, from: Box | null, path: string[]): Box | null =>
    path.reduce<Box | null>((box, type) => child(bytes, box, type), from);

/**
 * Where the moov box is, from the top-level boxes.
 *
 * @param read The reader.
 * @param fileSize The file size.
 * @returns Its offset and size, or null.
 */
export const findMoov = async(read: ByteReader, fileSize: number): Promise<{offset: number; size: number} | null> => {
    let offset = 0;
    for (let count = 0; count < MAX_BOXES && offset + 8 <= fileSize; count++) {
        const header = parseBoxHeader(await read(offset, 16));
        if (!header) {
            return null;
        }
        const size = header.size === 0 ? fileSize - offset : header.size;
        if (header.type === 'moov') {
            return {offset, size};
        }
        offset += size;
    }
    return null;
};

/**
 * The packed ISO 639-2/T language of mdhd: three letters of five bits each, plus 0x60.
 *
 * @param packed The 16 bits.
 * @returns The code, or null for 'und' or a value that is not three lower-case letters.
 */
export const mdhdLanguage = (packed: number): string | null => {
    const letter = (shift: number): string => String.fromCharCode((Math.floor(packed / shift) % 32) + 0x60);
    const code = letter(1024) + letter(32) + letter(1);
    return /^[a-z]{3}$/.test(code) && code !== 'und' ? code : null;
};

/** A subtitle track's boxes, before its sample tables are read. */
interface SubtitleTrak {
    mdhd: Box;
    stbl: Box;
    stsd: Box;
}

/**
 * The subtitle tracks of a moov box, from their handlers alone: no sample table is read.
 *
 * @param moov The whole moov box, header included.
 * @returns The tracks' boxes, in file order.
 */
const subtitleTraks = (moov: Uint8Array): SubtitleTrak[] => {
    const top = childBoxes(moov, 0, moov.length).find((box) => box.type === 'moov');
    if (!top) {
        return [];
    }
    const traks: SubtitleTrak[] = [];
    for (const trak of childBoxes(moov, top.body, top.end).filter((box) => box.type === 'trak')) {
        const mdia = child(moov, trak, 'mdia');
        const hdlr = child(moov, mdia, 'hdlr');
        const mdhd = child(moov, mdia, 'mdhd');
        if (!hdlr || !mdhd || hdlr.body + 12 > hdlr.end) {
            continue;
        }
        const handler = String.fromCharCode(...moov.subarray(hdlr.body + 8, hdlr.body + 12));
        if (!SUBTITLE_HANDLERS.includes(handler)) {
            continue;
        }
        const stbl = descend(moov, mdia, ['minf', 'stbl']);
        const stsd = child(moov, stbl, 'stsd');
        if (!stbl || !stsd) {
            continue;
        }
        traks.push({mdhd, stbl, stsd});
    }
    return traks;
};

/**
 * The subtitle tracks of a moov box, from their sample tables: the first {@link MAX_TRACKS} only, as the server reads.
 *
 * @param moov The whole moov box, header included.
 * @returns The tracks, readable or not, in file order.
 */
export const parseSubtitleTracks = (moov: Uint8Array): SubtitleTrackInfo[] => {
    const view = new DataView(moov.buffer, moov.byteOffset, moov.byteLength);
    const tracks: SubtitleTrackInfo[] = [];
    for (const {mdhd, stbl, stsd} of subtitleTraks(moov).slice(0, MAX_TRACKS)) {
        const version = moov[mdhd.body];
        const timescaleAt = mdhd.body + (version === 1 ? 20 : 12);
        const languageAt = mdhd.body + (version === 1 ? 32 : 20);
        if (languageAt + 2 > mdhd.end) {
            continue;
        }
        const entry = childBoxes(moov, stsd.body + 8, stsd.end)[0];
        tracks.push({
            codec: entry?.type ?? '',
            language: mdhdLanguage(view.getUint16(languageAt)),
            timescale: view.getUint32(timescaleAt),
            samples: sampleTable(moov, view, stbl),
        });
    }
    return tracks;
};

/**
 * Where and when each sample of a track is, from stts, stsc, stsz and stco or co64.
 *
 * @param bytes The moov bytes.
 * @param view A view over them.
 * @param stbl The track's stbl box.
 * @returns The samples, in decoding order; none when a table is missing or inconsistent.
 */
const sampleTable = (bytes: Uint8Array, view: DataView, stbl: Box): SampleRef[] => {
    const stts = child(bytes, stbl, 'stts');
    const stsc = child(bytes, stbl, 'stsc');
    const stsz = child(bytes, stbl, 'stsz');
    const chunks = child(bytes, stbl, 'co64') ?? child(bytes, stbl, 'stco');
    if (!stts || !stsc || !stsz || !chunks) {
        return [];
    }
    const u32 = (at: number, box: Box): number => (at + 4 <= box.end ? view.getUint32(at) : NaN);
    const sizes = sampleSizes(stsz, u32);
    const offsets = chunkOffsets(chunks, u32, sizes.length);
    const times = sampleTimes(stts, u32, sizes.length);
    const result: SampleRef[] = [];
    let sample = 0;
    let chunk = 1;
    const runs = chunkRuns(stsc, u32, offsets.length);
    for (const [run, [first, perChunk]] of runs.entries()) {
        const next = runs[run + 1]?.[0] ?? offsets.length + 1;
        for (chunk = Math.max(chunk, first); chunk < next && chunk <= offsets.length && sample < sizes.length; chunk++) {
            let offset = offsets[chunk - 1];
            for (let k = 0; k < perChunk && sample < sizes.length; k++, sample++) {
                const [time, duration] = times[sample] ?? [NaN, NaN];
                result.push({offset, size: sizes[sample], time, duration});
                offset += sizes[sample];
            }
        }
    }
    const valid = result.every((ref) => [ref.offset, ref.size, ref.time, ref.duration].every(Number.isFinite));
    return valid ? result : [];
};

/** Reads a 32-bit value inside a box, NaN past its end. */
type Read32 = (at: number, box: Box) => number;

/**
 * The size of each sample, from stsz: one size for all, or one per sample.
 *
 * @param stsz The box.
 * @param u32 The reader.
 * @returns The sizes, at most twice {@link MAX_CUES}.
 */
const sampleSizes = (stsz: Box, u32: Read32): number[] => {
    const fixed = u32(stsz.body + 4, stsz);
    const count = Math.min(u32(stsz.body + 8, stsz), MAX_CUES * 2);
    return Array.from({length: Number.isFinite(count) ? count : 0},
        (_, i) => (fixed !== 0 ? fixed : u32(stsz.body + 12 + 4 * i, stsz)));
};

/**
 * The offset of each chunk, from stco (32 bits) or co64 (64 bits).
 *
 * @param box The box.
 * @param u32 The reader.
 * @param most No more chunks than samples are read.
 * @returns The offsets.
 */
const chunkOffsets = (box: Box, u32: Read32, most: number): number[] => {
    const count = Math.min(u32(box.body + 4, box), most);
    const wide = box.type === 'co64';
    return Array.from({length: Number.isFinite(count) ? count : 0}, (_, i) => (wide
        ? u32(box.body + 8 + 8 * i, box) * 4294967296 + u32(box.body + 12 + 8 * i, box)
        : u32(box.body + 8 + 4 * i, box)));
};

/**
 * The start and duration of each sample, from the runs of stts.
 *
 * The run count is the file's, so it is held to the runs the box can hold: a count of four billion over an empty box
 * would otherwise spin through reads past its end.
 *
 * @param stts The box.
 * @param u32 The reader.
 * @param most The sample count.
 * @returns Start and duration per sample, in the track's timescale.
 */
const sampleTimes = (stts: Box, u32: Read32, most: number): number[][] => {
    const times: number[][] = [];
    const count = Math.min(u32(stts.body + 4, stts), Math.floor((stts.end - stts.body - 8) / 8));
    let time = 0;
    for (let i = 0; i < count && times.length < most; i++) {
        const samples = u32(stts.body + 8 + 8 * i, stts);
        const delta = u32(stts.body + 12 + 8 * i, stts);
        if (!Number.isFinite(samples) || !Number.isFinite(delta)) {
            break;
        }
        for (let j = 0; j < samples && times.length < most; j++) {
            times.push([time, delta]);
            time += delta;
        }
    }
    return times;
};

/**
 * The runs of stsc: the first chunk of each run (counted from 1) and its samples per chunk.
 *
 * @param stsc The box.
 * @param u32 The reader.
 * @param most No more runs than chunks are read.
 * @returns The runs: as many as the box holds after its version, flags and count (8 bytes), at most the chunk count.
 */
const chunkRuns = (stsc: Box, u32: Read32, most: number): number[][] => {
    const count = Math.min(u32(stsc.body + 4, stsc), (stsc.end - stsc.body - 8) / 12, most);
    return Array.from({length: Number.isFinite(count) ? Math.floor(count) : 0},
        (_, i) => [u32(stsc.body + 8 + 12 * i, stsc), u32(stsc.body + 12 + 12 * i, stsc)]);
};

/**
 * The text of a tx3g sample: a 16-bit big-endian length, then that many bytes of UTF-8, or UTF-16 after its byte order
 * mark; style boxes after it are not read. Line breaks are kept, blank lines dropped.
 *
 * @param bytes The sample.
 * @returns The plain text; empty for a gap (length 0) or a malformed sample.
 */
export const tx3gText = (bytes: Uint8Array): string => {
    if (bytes.length < 2) {
        return '';
    }
    const length = bytes[0] * 256 + bytes[1];
    if (2 + length > bytes.length) {
        return '';
    }
    const text = bytes.subarray(2, 2 + length);
    const utf16 = text.length >= 2 && text[0] === 0xfe && text[1] === 0xff;
    return lines(new TextDecoder(utf16 ? 'utf-16be' : 'utf-8').decode(utf16 ? text.subarray(2) : text));
};

/**
 * The cue payloads of a wvtt sample: each vttc box's payl box; a vtte box (an empty cue) gives none.
 *
 * @param bytes The sample.
 * @returns The payloads, raw WebVTT cue text.
 */
export const wvttTexts = (bytes: Uint8Array): string[] => {
    const decoder = new TextDecoder('utf-8');
    return childBoxes(bytes, 0, bytes.length)
        .filter((box) => box.type === 'vttc')
        .flatMap((box) => childBoxes(bytes, box.body, box.end).filter((inner) => inner.type === 'payl'))
        .map((payl) => decoder.decode(bytes.subarray(payl.body, payl.end)));
};

/**
 * Text with its line breaks normalised and its blank lines dropped, trimmed.
 *
 * @param text The text.
 * @returns The text.
 */
const lines = (text: string): string =>
    text.split(/\r\n|\r|\n|\u2028/).map((line) => line.trim()).filter((line) => line !== '').join('\n');

/**
 * Plain text made safe as WebVTT cue text: WebVTT reads "<" as a tag and "&" as an entity
 * (embedded_captions::escape() on the server).
 *
 * @param text The text.
 * @returns The escaped text.
 */
export const escapeCueText = (text: string): string =>
    text.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');

/**
 * A wvtt payload, already cue text, made safe to write into a WebVTT document: no blank line, which ends a cue, and no
 * "-->", which starts one (embedded_captions::clean_payload()).
 *
 * @param payload The payload.
 * @returns The cue text.
 */
export const cleanPayload = (payload: string): string => lines(payload).replaceAll('-->', '--&gt;');

/**
 * The cues of one sample.
 *
 * @param codec 'tx3g' or 'wvtt'.
 * @param bytes The sample.
 * @param start The start, in seconds.
 * @param end The end, in seconds.
 * @returns The cues; none for a gap.
 */
export const sampleCues = (codec: string, bytes: Uint8Array, start: number, end: number): Cue[] => {
    if (!(end > start) || start < 0) {
        return [];
    }
    const texts = codec === 'tx3g' ? [escapeCueText(tx3gText(bytes))] : wvttTexts(bytes).map(cleanPayload);
    return texts.filter((text) => text !== '').map((text) => ({start, end, text}));
};

/**
 * A WebVTT timestamp, hh:mm:ss.ttt: a time that is not a number is 0, and one past {@link MAX_SECONDS} is written as it,
 * so the hours keep two digits whatever a sample's times say.
 *
 * @param seconds The time.
 * @returns The timestamp.
 */
export const vttTimestamp = (seconds: number): string => {
    const ms = Math.round((Number.isNaN(seconds) ? 0 : Math.min(Math.max(0, seconds), MAX_SECONDS)) * 1000);
    const pad = (value: number, width = 2) => String(value).padStart(width, '0');
    return `${pad(Math.floor(ms / 3600000))}:${pad(Math.floor(ms / 60000) % 60)}:${pad(Math.floor(ms / 1000) % 60)}.`
        + pad(ms % 1000, 3);
};

/**
 * A WebVTT document of cues.
 *
 * @param cues The cues.
 * @returns The document.
 */
export const webVtt = (cues: Cue[]): string =>
    'WEBVTT\n' + cues.map((cue) => `\n${vttTimestamp(cue.start)} --> ${vttTimestamp(cue.end)}\n${cue.text}\n`).join('');

/**
 * The cues of one subtitle track, read sample by sample.
 *
 * @param read The reader.
 * @param track The track.
 * @returns The cues, in time order.
 */
export const readTrackCues = async(read: ByteReader, track: SubtitleTrackInfo): Promise<Cue[]> => {
    if (track.timescale <= 0) {
        return [];
    }
    const cues: Cue[] = [];
    for (const sample of track.samples) {
        if (cues.length >= MAX_CUES) {
            break;
        }
        if (sample.size <= 0 || sample.size > MAX_SAMPLE_BYTES) {
            continue;
        }
        const start = sample.time / track.timescale;
        const end = (sample.time + sample.duration) / track.timescale;
        cues.push(...sampleCues(track.codec, await read(sample.offset, sample.size), start, end));
    }
    return cues.sort((a, b) => a.start - b.start);
};

/**
 * The captions a file carries: how many subtitle tracks it has, and the cues of those in a readable codec. Never throws:
 * a file that cannot be read reports no track, and a track that cannot be read is counted but not returned.
 *
 * @param read The reader.
 * @param fileSize The file size.
 * @returns The captions.
 */
export const readEmbeddedCaptions = async(read: ByteReader, fileSize: number): Promise<EmbeddedCaptions> => {
    let infos: SubtitleTrackInfo[];
    let found: number;
    try {
        const moov = await findMoov(read, fileSize);
        if (!moov || moov.size > MAX_MOOV_BYTES) {
            return {found: 0, unreadable: 0, tracks: []};
        }
        const bytes = await read(moov.offset, moov.size);
        found = subtitleTraks(bytes).length;
        infos = parseSubtitleTracks(bytes);
    } catch {
        return {found: 0, unreadable: 0, tracks: []};
    }
    const tracks: CaptionTrack[] = [];
    // The tracks past MAX_TRACKS are not read, so the copy loses them and says so.
    let unreadable = found - infos.length;
    for (const info of infos) {
        if (!READABLE_CODECS.includes(info.codec)) {
            unreadable++;
            continue;
        }
        try {
            const cues = await readTrackCues(read, info);
            if (cues.length > 0) {
                tracks.push({language: info.language, cues});
            }
        } catch {
            // The copy goes on without it, and says so.
            unreadable++;
        }
    }
    return {found, unreadable, tracks};
};

/**
 * What became of the captions: none when the source had no subtitle track or none with a cue, kept when every track read
 * is in the copy and none was left unread, lost otherwise.
 *
 * @param captions What the source carries.
 * @param attached How many of its tracks the copy got.
 * @returns The outcome.
 */
export const captionsOutcome = (captions: EmbeddedCaptions, attached: number): CaptionsOutcome => {
    if (captions.found === 0) {
        return 'none';
    }
    if (captions.unreadable > 0 || attached < captions.tracks.length) {
        return 'lost';
    }
    return captions.tracks.length > 0 ? 'kept' : 'none';
};

/**
 * How many subtitle tracks a file carries, for the check stage's line; reads only the moov box, and no sample table.
 *
 * @param read The reader.
 * @param fileSize The file size.
 * @returns The count; 0 when the file cannot be read.
 */
export const countSubtitleTracks = async(read: ByteReader, fileSize: number): Promise<number> => {
    try {
        const moov = await findMoov(read, fileSize);
        if (!moov || moov.size > MAX_MOOV_BYTES) {
            return 0;
        }
        return subtitleTraks(await read(moov.offset, moov.size)).length;
    } catch {
        return 0;
    }
};
