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
 * Tests for the embedded caption reader (js/esm/src/captions.ts), on MP4 files built here box by box.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {
    MAX_SECONDS,
    MAX_TRACKS,
    captionsOutcome,
    cleanPayload,
    countSubtitleTracks,
    escapeCueText,
    mdhdLanguage,
    parseSubtitleTracks,
    readEmbeddedCaptions,
    sampleCues,
    tx3gText,
    vttTimestamp,
    webVtt,
    wvttTexts,
} from '../src/captions';
import type {ByteReader} from '../src/box_reader';
import {TextDecoder, TextEncoder} from 'util';

// The jsdom environment core's Jest runs in has no TextEncoder or TextDecoder; a browser and Node do.
Object.assign(globalThis, {TextDecoder, TextEncoder});

const utf8 = (text: string): Uint8Array => new TextEncoder().encode(text);

/**
 * Concatenate byte arrays.
 *
 * @param parts The parts.
 * @returns The bytes.
 */
const concat = (...parts: Uint8Array[]): Uint8Array => {
    const out = new Uint8Array(parts.reduce((total, part) => total + part.length, 0));
    let offset = 0;
    for (const part of parts) {
        out.set(part, offset);
        offset += part.length;
    }
    return out;
};

/**
 * Big-endian unsigned integers of a width.
 *
 * @param width 2, 4 or 8 bytes.
 * @param values The values.
 * @returns The bytes.
 */
const uint = (width: number, ...values: number[]): Uint8Array => {
    const out = new Uint8Array(width * values.length);
    const view = new DataView(out.buffer);
    values.forEach((value, i) => {
        if (width === 2) {
            view.setUint16(i * 2, value);
        } else if (width === 4) {
            view.setUint32(i * 4, value);
        } else {
            view.setUint32(i * 8, Math.floor(value / 4294967296));
            view.setUint32(i * 8 + 4, value % 4294967296);
        }
    });
    return out;
};

/**
 * A box.
 *
 * @param type The four characters.
 * @param parts Its body.
 * @returns The bytes.
 */
const box = (type: string, ...parts: Uint8Array[]): Uint8Array => {
    const body = concat(...parts);
    return concat(uint(4, 8 + body.length), utf8(type), body);
};

/** Version and flags of a full box: zero. */
const fullbox = (): Uint8Array => uint(4, 0);

/** A tx3g sample: the 16-bit length, the text and a style box after it. */
const tx3gSample = (text: string): Uint8Array => {
    const bytes = utf8(text);
    return concat(uint(2, bytes.length), bytes, box('styl', uint(2, 0)));
};

/** A wvtt sample holding one cue. */
const wvttSample = (text: string): Uint8Array => box('vttc', box('payl', utf8(text)));

/** The packed mdhd language of three letters. */
const packLanguage = (code: string): number =>
    (code.charCodeAt(0) - 0x60) * 1024 + (code.charCodeAt(1) - 0x60) * 32 + (code.charCodeAt(2) - 0x60);

/** A track of an MP4 under construction. */
interface TrackSpec {
    handler: string;
    codec: string;
    language: string;
    timescale: number;
    samples: Uint8Array[];
    durations: number[];
    /** Samples per chunk; all in one chunk when absent. */
    perChunk?: number;
    co64?: boolean;
    /** The stts run count declared, when not the runs written. */
    sttsCount?: number;
    /** The stsc entry count declared, when not the one entry written. */
    stscCount?: number;
    /** Bytes after stsc's one entry. */
    stscTail?: Uint8Array;
}

/**
 * An MP4 with ftyp, moov and mdat, its subtitle samples in mdat. The chunk offsets are computed once the moov size is
 * known, which does not depend on them.
 *
 * @param tracks The tracks.
 * @param moovFirst Whether moov comes before mdat.
 * @returns The file.
 */
const mp4 = (tracks: TrackSpec[], moovFirst = true): Uint8Array => {
    const ftyp = box('ftyp', utf8('isom'), uint(4, 0), utf8('isomiso2'));
    const build = (mdatStart: number): {moov: Uint8Array; mdat: Uint8Array} => {
        const payloads: Uint8Array[] = [];
        let cursor = mdatStart + 8;
        const traks = tracks.map((track) => {
            const perChunk = track.perChunk ?? track.samples.length;
            const chunkOffsets: number[] = [];
            track.samples.forEach((sample, i) => {
                if (i % perChunk === 0) {
                    chunkOffsets.push(cursor);
                }
                payloads.push(sample);
                cursor += sample.length;
            });
            const mdhd = box('mdhd', fullbox(), uint(4, 0, 0, track.timescale, 0), uint(2, packLanguage(track.language), 0));
            const hdlr = box('hdlr', fullbox(), uint(4, 0), utf8(track.handler), uint(4, 0, 0, 0), utf8('h\0'));
            const stsd = box('stsd', fullbox(), uint(4, 1), box(track.codec, uint(4, 0, 0)));
            const stts = box('stts', fullbox(), uint(4, track.sttsCount ?? track.durations.length),
                ...track.durations.map((d) => uint(4, 1, d)));
            const stsc = box('stsc', fullbox(), uint(4, track.stscCount ?? 1), uint(4, 1, perChunk, 1),
                track.stscTail ?? new Uint8Array(0));
            const stsz = box('stsz', fullbox(), uint(4, 0, track.samples.length), ...track.samples.map((s) => uint(4, s.length)));
            const chunks = track.co64
                ? box('co64', fullbox(), uint(4, chunkOffsets.length), uint(8, ...chunkOffsets))
                : box('stco', fullbox(), uint(4, chunkOffsets.length), uint(4, ...chunkOffsets));
            const stbl = box('stbl', stsd, stts, stsc, stsz, chunks);
            return box('trak', box('tkhd', fullbox()), box('mdia', mdhd, hdlr, box('minf', stbl)));
        });
        return {moov: box('moov', box('mvhd', fullbox()), ...traks), mdat: box('mdat', ...payloads)};
    };
    if (moovFirst) {
        const size = build(0).moov.length;
        const {moov, mdat} = build(ftyp.length + size);
        return concat(ftyp, moov, mdat);
    }
    const {mdat} = build(ftyp.length);
    const {moov} = build(ftyp.length);
    return concat(ftyp, mdat, moov);
};

/** A reader over bytes, as File.slice() reads a file. */
const reader = (bytes: Uint8Array): ByteReader =>
    async(offset: number, length: number) => bytes.slice(offset, offset + length);

/** The owner's lesson, in miniature: a gap, a cue with accents over two lines, a cue with markup characters. */
const lesson = (): TrackSpec => ({
    handler: 'sbtl',
    codec: 'tx3g',
    language: 'eng',
    timescale: 1000,
    samples: [tx3gSample(''), tx3gSample('Boas-vindas ao\ntreinamento: ação'), tx3gSample('Use <b> & "aspas"')],
    durations: [1308, 3240, 2000],
});

describe('tx3g samples', () => {
    it('reads the length-prefixed UTF-8 text and keeps its line break', () => {
        expect(tx3gText(tx3gSample('Olá\ncâmera'))).toBe('Olá\ncâmera');
    });

    it('reads a zero length as an empty gap', () => {
        expect(tx3gText(tx3gSample(''))).toBe('');
        expect(tx3gText(new Uint8Array([0, 0]))).toBe('');
    });

    it('stops at the length, not at the style box after it', () => {
        expect(tx3gText(concat(uint(2, 2), utf8('ok'), utf8('styl-junk')))).toBe('ok');
    });

    it('refuses a length past the sample', () => {
        expect(tx3gText(concat(uint(2, 50), utf8('short')))).toBe('');
    });

    it('reads UTF-16 after its byte order mark', () => {
        const text = new Uint8Array([0xfe, 0xff, 0x00, 0x4f, 0x00, 0xe1]);
        expect(tx3gText(concat(uint(2, text.length), text))).toBe('Oá');
    });

    it('drops blank lines, which would end a WebVTT cue', () => {
        expect(tx3gText(tx3gSample('one\n\n\ntwo\r\nthree'))).toBe('one\ntwo\nthree');
    });
});

describe('wvtt samples', () => {
    it('reads the payl of each vttc', () => {
        expect(wvttTexts(concat(wvttSample('first'), wvttSample('<i>second</i>')))).toEqual(['first', '<i>second</i>']);
    });

    it('reads nothing from a vtte, an empty cue', () => {
        expect(wvttTexts(box('vtte'))).toEqual([]);
    });

    it('keeps the markup and neutralises a cue arrow and blank lines', () => {
        expect(cleanPayload('<v Ana>a --> b\n\nc')).toBe('<v Ana>a --&gt; b\nc');
    });
});

describe('cues', () => {
    it('escapes the three characters WebVTT reads as markup', () => {
        expect(escapeCueText('a < b & c > d')).toBe('a &lt; b &amp; c &gt; d');
    });

    it('escapes tx3g text, which is plain', () => {
        expect(sampleCues('tx3g', tx3gSample('<b>'), 0, 1)).toEqual([{start: 0, end: 1, text: '&lt;b&gt;'}]);
    });

    it('drops a cue with no length of time', () => {
        expect(sampleCues('tx3g', tx3gSample('x'), 2, 2)).toEqual([]);
    });

    it('writes WebVTT timestamps with hours', () => {
        expect(vttTimestamp(3723.5)).toBe('01:02:03.500');
        expect(vttTimestamp(0.0004)).toBe('00:00:00.000');
    });

    it('writes a time that is not a number as zero and caps one past the last two-digit hour', () => {
        expect(vttTimestamp(NaN)).toBe('00:00:00.000');
        expect(vttTimestamp(-5)).toBe('00:00:00.000');
        expect(vttTimestamp(MAX_SECONDS)).toBe('99:59:59.999');
        expect(vttTimestamp(MAX_SECONDS + 1)).toBe('99:59:59.999');
        expect(vttTimestamp(Infinity)).toBe('99:59:59.999');
    });

    it('writes a document Mediabunny\'s parser takes: a preamble, a blank line, one block per cue', () => {
        expect(webVtt([{start: 1, end: 2.25, text: 'a\nb'}, {start: 3, end: 4, text: 'c'}]))
            .toBe('WEBVTT\n\n00:00:01.000 --> 00:00:02.250\na\nb\n\n00:00:03.000 --> 00:00:04.000\nc\n');
    });
});

describe('the sample tables', () => {
    it('decodes the packed mdhd language, and und as none', () => {
        expect(mdhdLanguage(packLanguage('por'))).toBe('por');
        expect(mdhdLanguage(packLanguage('und'))).toBeNull();
        expect(mdhdLanguage(0)).toBeNull();
    });

    it('finds the subtitle track and where each sample is', async() => {
        const file = mp4([lesson()]);
        const moovStart = new DataView(file.buffer).getUint32(0);
        const moovSize = new DataView(file.buffer).getUint32(moovStart);
        const [track] = parseSubtitleTracks(file.subarray(moovStart, moovStart + moovSize));
        expect(track.codec).toBe('tx3g');
        expect(track.language).toBe('eng');
        expect(track.timescale).toBe(1000);
        expect(track.samples.map((s) => [s.time, s.duration])).toEqual([[0, 1308], [1308, 3240], [4548, 2000]]);
        const sizes = lesson().samples.map((s) => s.length);
        expect(track.samples.map((s) => s.size)).toEqual(sizes);
        // Each offset points at the sample's own bytes.
        track.samples.forEach((s, i) => {
            expect(file.slice(s.offset, s.offset + s.size)).toEqual(lesson().samples[i]);
        });
    });

    it('reads the cues of a file whose index comes after the media, in several chunks with 64-bit offsets', async() => {
        const spec = {...lesson(), perChunk: 1, co64: true};
        const file = mp4([spec], false);
        const captions = await readEmbeddedCaptions(reader(file), file.length);
        expect(captions.found).toBe(1);
        expect(captions.tracks[0].cues.map((c) => c.text))
            .toEqual(['Boas-vindas ao\ntreinamento: ação', 'Use &lt;b&gt; &amp; "aspas"']);
    });

    it('turns the owner\'s lesson into cues timed by stts, the gap left out', async() => {
        const file = mp4([lesson()]);
        const captions = await readEmbeddedCaptions(reader(file), file.length);
        expect(captions).toEqual({
            found: 1,
            unreadable: 0,
            tracks: [{
                language: 'eng',
                cues: [
                    {start: 1.308, end: 4.548, text: 'Boas-vindas ao\ntreinamento: ação'},
                    {start: 4.548, end: 6.548, text: 'Use &lt;b&gt; &amp; "aspas"'},
                ],
            }],
        });
    });

    it('reads a wvtt track and leaves out the video and the audio', async() => {
        const video: TrackSpec = {handler: 'vide', codec: 'avc1', language: 'und', timescale: 30, samples: [uint(4, 1)],
            durations: [1]};
        const wvtt: TrackSpec = {handler: 'text', codec: 'wvtt', language: 'por', timescale: 1000,
            samples: [box('vtte'), wvttSample('Olá')], durations: [500, 1000]};
        const file = mp4([video, wvtt]);
        const captions = await readEmbeddedCaptions(reader(file), file.length);
        expect(captions.found).toBe(1);
        expect(captions.tracks).toEqual([{language: 'por', cues: [{start: 0.5, end: 1.5, text: 'Olá'}]}]);
        expect(await countSubtitleTracks(reader(file), file.length)).toBe(1);
    });

    it('counts a subtitle codec it cannot read as unreadable, and loses it', async() => {
        const stpp: TrackSpec = {...lesson(), codec: 'stpp'};
        const file = mp4([lesson(), stpp]);
        const captions = await readEmbeddedCaptions(reader(file), file.length);
        expect(captions.found).toBe(2);
        expect(captions.unreadable).toBe(1);
        expect(captions.tracks).toHaveLength(1);
        expect(captionsOutcome(captions, 1)).toBe('lost');
    });

    it('holds stts to the runs its box holds, whatever count it declares', () => {
        // One run written for three samples, and a count of four billion: the count must not be walked.
        const spec = {...lesson(), durations: [1308], sttsCount: 0xffffffff};
        const file = mp4([spec]);
        const moovStart = new DataView(file.buffer).getUint32(0);
        const moovSize = new DataView(file.buffer).getUint32(moovStart);
        const started = Date.now();
        const [track] = parseSubtitleTracks(file.subarray(moovStart, moovStart + moovSize));
        expect(Date.now() - started).toBeLessThan(1000);
        expect(track.samples).toEqual([]);
    });

    it('reads the stsc entries after its count, not its count as an entry', async() => {
        // Two entries declared, one written, then four stray bytes: they are no second run.
        const spec = {...lesson(), perChunk: 1, stscCount: 2, stscTail: uint(4, 2)};
        const file = mp4([spec]);
        const captions = await readEmbeddedCaptions(reader(file), file.length);
        expect(captions.tracks[0].cues.map((c) => c.text))
            .toEqual(['Boas-vindas ao\ntreinamento: ação', 'Use &lt;b&gt; &amp; "aspas"']);
    });

    it('reads at most the server\'s number of tracks, and the copy loses the others', async() => {
        const file = mp4(Array.from({length: MAX_TRACKS + 2}, () => lesson()));
        const captions = await readEmbeddedCaptions(reader(file), file.length);
        expect(captions.found).toBe(MAX_TRACKS + 2);
        expect(captions.tracks).toHaveLength(MAX_TRACKS);
        expect(captions.unreadable).toBe(2);
        expect(captionsOutcome(captions, MAX_TRACKS)).toBe('lost');
        expect(await countSubtitleTracks(reader(file), file.length)).toBe(MAX_TRACKS + 2);
    });

    it('finds nothing in a file without subtitles, or in bytes that are not an MP4', async() => {
        const video: TrackSpec = {handler: 'vide', codec: 'avc1', language: 'und', timescale: 30, samples: [uint(4, 1)],
            durations: [1]};
        const file = mp4([video]);
        expect(await readEmbeddedCaptions(reader(file), file.length)).toEqual({found: 0, unreadable: 0, tracks: []});
        const junk = utf8('not a video at all, just text');
        expect(await readEmbeddedCaptions(reader(junk), junk.length)).toEqual({found: 0, unreadable: 0, tracks: []});
        expect(await countSubtitleTracks(reader(junk), junk.length)).toBe(0);
    });
});

describe('the outcome', () => {
    const one = {found: 1, unreadable: 0, tracks: [{language: null, cues: [{start: 0, end: 1, text: 'a'}]}]};

    it('is none without subtitles', () => {
        expect(captionsOutcome({found: 0, unreadable: 0, tracks: []}, 0)).toBe('none');
    });

    it('is kept when every track read went into the copy', () => {
        expect(captionsOutcome(one, 1)).toBe('kept');
    });

    it('is lost when a track read did not go into the copy', () => {
        expect(captionsOutcome(one, 0)).toBe('lost');
    });
});
