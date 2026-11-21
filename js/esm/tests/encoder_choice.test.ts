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
 * Tests for what the browser conversion asks of the device (js/esm/src/upload_logic.ts): the H.264 profile fallback, the
 * search for a smaller row a device can encode, and the copy of the source's audio.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {
    AUDIO_COPY_MAX_KBPS,
    audioAsPlanned,
    audioCopied,
    avcCodecStrings,
    conversionPlan,
    estimatedBytes,
    FIRST_TRY_SHARE,
    firstSupported,
    parseRows,
    rowAvcProfiles,
    rowProducible,
    SECOND_TRY_SHARE,
    smallerRows,
    videoKbps,
} from '../src/upload_logic';
import type {Measurement, StandardRow} from '../src/upload_logic';

const row = (index: number, name: string, short: number, long: number, fps: number, kbps: number,
    overrides: Partial<StandardRow> = {}): StandardRow => ({
    index,
    name,
    label: name,
    maxshortside: short,
    maxlongside: long,
    maxfps: fps,
    maxbitrate: kbps,
    maxaudiochannels: 2,
    containers: ['mp4'],
    videocodecs: ['h264'],
    audiocodecs: ['aac-lc'],
    videoprofiles: ['baseline', 'main', 'high'],
    ...overrides,
});

/** The default rows of rule_set::defaults(). */
const ROWS = [
    row(0, '720p30', 720, 1280, 30, 2700),
    row(1, '720p60', 720, 1280, 60, 3700),
    row(2, '1080p30', 1080, 1920, 30, 4700),
    row(3, '1080p60', 1080, 1920, 60, 6200),
];

const measurement = (overrides: Partial<Measurement> = {}): Measurement => ({
    container: 'mov',
    videocodec: 'hevc',
    profile: 'main',
    level: 4,
    bitdepth: 8,
    chroma: '4:2:0',
    codedwidth: 1920,
    codedheight: 1080,
    displaywidth: 1920,
    displayheight: 1080,
    rotation: 0,
    fps: 60,
    duration: 480,
    size: 730 * 1048576,
    audiocodec: 'aac-lc',
    audiochannels: 2,
    audiobitrate: 128000,
    videobitrate: 0,
    indexfirst: 0,
    ...overrides,
});

describe('the H.264 profile fallback', () => {
    it('keeps Mediabunny\'s level and swaps the profile and constraint bytes', () => {
        expect(avcCodecStrings('avc1.64001f', ['high'])).toEqual(['avc1.64001f']);
        expect(avcCodecStrings('avc1.64001f', ['main'])).toEqual(['avc1.4d401f']);
        expect(avcCodecStrings('avc1.640028', ['baseline'])).toEqual(['avc1.420028', 'avc1.42e028']);
        expect(avcCodecStrings('AVC1.64001F', ['main'])).toEqual(['avc1.4d401f']);
    });

    it('tries High, then Main, then Baseline, whatever order the row lists them in', () => {
        expect(avcCodecStrings('avc1.64001f', rowAvcProfiles(ROWS[0])))
            .toEqual(['avc1.64001f', 'avc1.4d401f', 'avc1.42001f', 'avc1.42e01f']);
    });

    it('tries only the profiles the row accepts', () => {
        expect(rowAvcProfiles(row(0, 'm', 720, 1280, 30, 2700, {videoprofiles: ['main', 'baseline']})))
            .toEqual(['main', 'baseline']);
        expect(rowAvcProfiles(row(0, 'h', 720, 1280, 30, 2700, {videoprofiles: ['high']}))).toEqual(['high']);
        expect(rowAvcProfiles(row(0, 'x', 720, 1280, 30, 2700, {videoprofiles: ['high 10']}))).toEqual([]);
    });

    it('builds nothing from a string that is not H.264', () => {
        expect(avcCodecStrings('hev1.1.6.L93.B0', ['high'])).toEqual([]);
        expect(avcCodecStrings('avc1.64001f', [])).toEqual([]);
    });

    it('offers no row whose profiles the encoder cannot be asked for', () => {
        expect(rowProducible(ROWS[0], true)).toBe(true);
        expect(rowProducible(row(0, 'x', 720, 1280, 30, 2700, {videoprofiles: ['high 10']}), true)).toBe(false);
    });

    it('reads the profiles from the page and drops a row without them', () => {
        expect(parseRows(JSON.stringify(ROWS))).toEqual(ROWS);
        const without: Partial<StandardRow> = {...ROWS[0]};
        delete without.videoprofiles;
        expect(parseRows(JSON.stringify([without, ROWS[1]]))).toEqual([ROWS[1]]);
    });
});

describe('the first supported candidate', () => {
    it('stops at the first the check accepts', async() => {
        const asked: string[] = [];
        const found = await firstSupported(['a', 'b', 'c'], async(name) => {
            asked.push(name);
            return name !== 'a';
        });
        expect(found).toBe('b');
        expect(asked).toEqual(['a', 'b']);
    });

    it('reads a rejection as no and gives null when nothing is supported', async() => {
        expect(await firstSupported(['a'], () => Promise.reject(new Error('probe')))).toBeNull();
        expect(await firstSupported(['a', 'b'], async() => false)).toBeNull();
    });
});

describe('the smaller row a device can encode', () => {
    it('tries the rows below the selected one, the heaviest first, never one above or the selected', () => {
        // Picture area times frame rate: 1080p30 (62.2 M pixels a second) before 720p60 (55.3 M).
        expect(smallerRows(ROWS, ROWS[3]).map((r) => r.name)).toEqual(['1080p30', '720p60', '720p30']);
        expect(smallerRows(ROWS, ROWS[2]).map((r) => r.name)).toEqual(['720p30']);
        expect(smallerRows(ROWS, ROWS[1]).map((r) => r.name)).toEqual(['720p30']);
        expect(smallerRows(ROWS, ROWS[0])).toEqual([]);
    });

    it('never tries a row with a larger long side, a larger short side or a higher frame rate', () => {
        const wide = row(4, 'wide', 720, 2560, 30, 4000);
        const fast = row(5, 'fast', 720, 1280, 120, 4000);
        expect(smallerRows([...ROWS, wide, fast], ROWS[2]).map((r) => r.name)).toEqual(['720p30']);
        // Its long side and frame rate are within 720p60's; only its short side is not.
        const tall = row(7, 'tall', 1080, 1280, 30, 4000);
        expect(smallerRows([...ROWS, tall], ROWS[1]).map((r) => r.name)).toEqual(['720p30']);
    });

    it('breaks a tie of load on the bitrate ceiling, the higher first', () => {
        const lean = row(6, 'lean', 720, 1280, 30, 1500);
        expect(smallerRows([lean, ...ROWS], ROWS[2]).map((r) => r.name)).toEqual(['720p30', 'lean']);
    });

    it('finds the closest smaller row the injected probe accepts, and stops there', async() => {
        // The Android measurement: nothing at 1080, 720p30 only.
        const asked: string[] = [];
        const found = await firstSupported(smallerRows(ROWS, ROWS[3]), async(candidate) => {
            asked.push(candidate.name);
            return candidate.name === '720p30';
        });
        expect(found?.name).toBe('720p30');
        expect(asked).toEqual(['1080p30', '720p60', '720p30']);
    });
});

describe('the copy of the source\'s audio', () => {
    it('copies AAC-LC within the row\'s channels at up to 160 kbps', () => {
        expect(AUDIO_COPY_MAX_KBPS).toBe(160);
        expect(audioCopied(measurement(), ROWS[0])).toBe(true);
        expect(audioCopied(measurement({audiobitrate: 160000}), ROWS[0])).toBe(true);
        expect(audioCopied(measurement({audiochannels: 1}), ROWS[0])).toBe(true);
    });

    it('encodes any other codec', () => {
        expect(audioCopied(measurement({audiocodec: 'aac-he'}), ROWS[0])).toBe(false);
        expect(audioCopied(measurement({audiocodec: 'opus'}), ROWS[0])).toBe(false);
        expect(audioCopied(measurement({audiocodec: '', audiochannels: 0, audiobitrate: 0}), ROWS[0])).toBe(false);
    });

    it('encodes more channels than the row allows', () => {
        expect(audioCopied(measurement({audiochannels: 6}), ROWS[0])).toBe(false);
        expect(audioCopied(measurement({audiochannels: 2}), row(0, 'mono', 720, 1280, 30, 2700, {maxaudiochannels: 1})))
            .toBe(false);
    });

    it('encodes an unknown channel count', () => {
        expect(audioCopied(measurement({audiochannels: 0}), ROWS[0])).toBe(false);
    });

    it('encodes above 160 kbps', () => {
        expect(audioCopied(measurement({audiobitrate: 160001}), ROWS[0])).toBe(false);
    });

    it('encodes an unknown bitrate', () => {
        expect(audioCopied(measurement({audiobitrate: 0}), ROWS[0])).toBe(false);
    });

    it('aims the video at the share of the ceiling less the source\'s audio bitrate', () => {
        const plan = conversionPlan(measurement({audiobitrate: 127400}), ROWS[3], FIRST_TRY_SHARE);
        expect(plan.audio).toEqual({channels: 2, kbps: 128, sampleRate: 0, copy: true});
        expect(plan.videoKbps).toBe(videoKbps(6200, 128, FIRST_TRY_SHARE));
        expect(plan.videoKbps).toBe(4522);
        expect(plan.estimatedBytes).toBe(estimatedBytes(4522, 128, 480));
        const second = conversionPlan(measurement({audiobitrate: 127400}), ROWS[3], SECOND_TRY_SHARE);
        expect(second.videoKbps).toBe(3592);
        expect(second.audio?.copy).toBe(true);
    });

    it('keeps the mono copy\'s channel and its bitrate', () => {
        const plan = conversionPlan(measurement({audiochannels: 1, audiobitrate: 64000}), ROWS[0], FIRST_TRY_SHARE);
        expect(plan.audio).toEqual({channels: 1, kbps: 64, sampleRate: 0, copy: true});
        expect(plan.videoKbps).toBe(1961);
    });

    it('encodes AAC at 96 kbps, as before, when the audio does not qualify', () => {
        const plan = conversionPlan(measurement({audiocodec: 'aac-he'}), ROWS[3], FIRST_TRY_SHARE);
        expect(plan.audio).toEqual({channels: 2, kbps: 96, sampleRate: 48000, copy: false});
        expect(plan.videoKbps).toBe(4554);
    });

    it('refuses a Conversion that handled the audio otherwise than planned', () => {
        expect(audioAsPlanned(true, true)).toBe(true);
        expect(audioAsPlanned(false, false)).toBe(true);
        expect(audioAsPlanned(true, false)).toBe(false);
        expect(audioAsPlanned(false, true)).toBe(false);
    });
});
