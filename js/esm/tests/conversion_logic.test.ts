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
 * Tests for the pure decisions of the conversion in the browser (js/esm/src/upload_logic.ts).
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {
    audioTarget,
    cleanFileName,
    conversionOffered,
    conversionPlan,
    conversionPrimary,
    conversionSecondsLeft,
    copyExpired,
    copyName,
    defaultRow,
    enoughSpace,
    estimatedBytes,
    evenDown,
    FIRST_TRY_SHARE,
    frameRateDivisor,
    isPhoneLike,
    minutesSeconds,
    needsLowerTry,
    onlyConvertibleFailures,
    packetBounds,
    parseRows,
    reachableRows,
    rowProducible,
    savedPercent,
    scaledSize,
    SECOND_TRY_SHARE,
    videoKbps,
    sourceVideoKbps,
} from '../src/upload_logic';
import type {Measurement, StandardRow, Verdict} from '../src/upload_logic';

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
    container: 'mp4',
    videocodec: 'h264',
    profile: 'high',
    level: 4.2,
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

const rule = (name: string, passed: boolean, mode = 'informative') =>
    ({rule: name, name, mode, passed, actual: '', expected: ''});

const verdict = (overrides: Partial<Verdict> = {}): Verdict => ({
    outcome: 'warn',
    reason: '',
    rules: [rule('bitrate', false), rule('indexfirst', false), rule('container', true)],
    rowindex: 3,
    rowname: '1080p60',
    estimatedbytes: 0,
    size: 730 * 1048576,
    maxbytes: 1073741824,
    rulesrevision: 1,
    canbypass: false,
    acktext: '',
    ...overrides,
});

describe('which rows a file can reach', () => {
    it('needs an MP4 of H.264 and, with audio, AAC-LC', () => {
        expect(rowProducible(ROWS[0], true)).toBe(true);
        expect(rowProducible(row(0, 'hevc', 720, 1280, 30, 2700, {videocodecs: ['hevc']}), true)).toBe(false);
        expect(rowProducible(row(0, 'mkv', 720, 1280, 30, 2700, {containers: ['matroska']}), true)).toBe(false);
        expect(rowProducible(row(0, 'opus', 720, 1280, 30, 2700, {audiocodecs: ['opus']}), true)).toBe(false);
        // Without audio the audio codecs do not matter.
        expect(rowProducible(row(0, 'opus', 720, 1280, 30, 2700, {audiocodecs: ['opus']}), false)).toBe(true);
    });

    it('offers every row a 1080p60 file can be brought down to', () => {
        expect(reachableRows(measurement(), ROWS, 3).map((r) => r.name)).toEqual(['720p30', '720p60', '1080p30', '1080p60']);
    });

    it('never offers a row that would raise the picture or the frame rate, but always the closest row', () => {
        const small = measurement({displaywidth: 1280, displayheight: 720, fps: 30});
        expect(reachableRows(small, ROWS, 0).map((r) => r.name)).toEqual(['720p30']);
        // A 1000p file's closest row is 1080p30, which is offered though its short side is larger than the file's.
        const odd = measurement({displaywidth: 1778, displayheight: 1000, fps: 30});
        expect(reachableRows(odd, ROWS, 2).map((r) => r.name)).toEqual(['720p30', '1080p30']);
        // A frame rate within the evaluator's tolerance counts as the row's.
        expect(reachableRows(measurement({fps: 59.94}), ROWS, 3).map((r) => r.name)).toContain('720p60');
    });

    it('starts on the closest row, else the first offered', () => {
        expect(defaultRow(ROWS, 2)?.name).toBe('1080p30');
        expect(defaultRow(ROWS.slice(0, 2), 3)?.name).toBe('720p30');
        expect(defaultRow([], 0)).toBeNull();
    });
});

describe('the frame rate divisor', () => {
    it('is the smallest whole k that brings the source within the row', () => {
        expect(frameRateDivisor(60, 30)).toBe(2);
        expect(frameRateDivisor(50, 30)).toBe(2);
        expect(frameRateDivisor(120, 60)).toBe(2);
        expect(frameRateDivisor(120, 30)).toBe(4);
        expect(frameRateDivisor(30, 25)).toBe(2);
    });

    it('turns 50 into 25, never 30', () => {
        expect(50 / frameRateDivisor(50, 30)).toBe(25);
    });

    it('keeps a rate the row holds, within the evaluator\'s tolerance', () => {
        expect(frameRateDivisor(30, 30)).toBe(1);
        expect(frameRateDivisor(29.97, 30)).toBe(1);
        expect(frameRateDivisor(30.2, 30)).toBe(1);
        expect(frameRateDivisor(24, 60)).toBe(1);
    });

    it('keeps an unknown rate', () => {
        expect(frameRateDivisor(0, 30)).toBe(1);
    });
});

describe('scaling', () => {
    it('scales down into the row\'s long and short sides, keeping the shape', () => {
        expect(scaledSize(1920, 1080, 1280, 720)).toEqual({width: 1280, height: 720});
        expect(scaledSize(3840, 2160, 1920, 1080)).toEqual({width: 1920, height: 1080});
        // Portrait: the long side is the height.
        expect(scaledSize(1080, 1920, 1280, 720)).toEqual({width: 720, height: 1280});
    });

    it('never scales up', () => {
        expect(scaledSize(1280, 720, 1920, 1080)).toEqual({width: 1280, height: 720});
    });

    it('is bound by whichever side binds first', () => {
        // An ultra-wide 2560x1080 is held by its long side.
        expect(scaledSize(2560, 1080, 1920, 1080)).toEqual({width: 1920, height: 810});
        // A square is held by its short side.
        expect(scaledSize(1440, 1440, 1920, 1080)).toEqual({width: 1080, height: 1080});
    });

    it('rounds both sides down to even numbers', () => {
        expect(scaledSize(1921, 1081, 5000, 5000)).toEqual({width: 1920, height: 1080});
        expect(evenDown(1.4)).toBe(2);
        expect(evenDown(721)).toBe(720);
    });
});

describe('bitrate targets', () => {
    it('is stereo at 96 kbps, mono at 64, at 48 kHz, at most two channels', () => {
        expect(audioTarget(2, 2)).toEqual({channels: 2, kbps: 96, sampleRate: 48000, copy: false});
        expect(audioTarget(6, 8)).toEqual({channels: 2, kbps: 96, sampleRate: 48000, copy: false});
        expect(audioTarget(1, 2)).toEqual({channels: 1, kbps: 64, sampleRate: 48000, copy: false});
        expect(audioTarget(2, 1)).toEqual({channels: 1, kbps: 64, sampleRate: 48000, copy: false});
        expect(audioTarget(0, 2)).toBeNull();
    });

    it('aims the video at 75 % of the row\'s ceiling less the audio, then 60 %', () => {
        expect(videoKbps(6200, 96, FIRST_TRY_SHARE)).toBe(4554);
        expect(videoKbps(6200, 96, SECOND_TRY_SHARE)).toBe(3624);
        expect(videoKbps(2700, 64, FIRST_TRY_SHARE)).toBe(1961);
        // Never below HandBrake's floor.
        expect(videoKbps(300, 96, SECOND_TRY_SHARE)).toBe(300);
    });

    it('plans a 1080p60 file to 720p30 by halving the rate and scaling down', () => {
        // Audio above the copy ceiling, so it is encoded at 96 kbps.
        const plan = conversionPlan(measurement({audiobitrate: 256000}), ROWS[0], FIRST_TRY_SHARE);
        expect(plan).toMatchObject({width: 1280, height: 720, frameRate: 30, outputFps: 30, videoKbps: 1929, keyFrameInterval: 4});
        expect(plan.audio).toEqual({channels: 2, kbps: 96, sampleRate: 48000, copy: false});
    });

    it('names the source\'s rate when the row holds it, for the encoder\'s rate control', () => {
        const plan = conversionPlan(measurement(), ROWS[3], FIRST_TRY_SHARE);
        expect(plan.frameRate).toBe(60);
        expect(plan.outputFps).toBe(60);
    });

    it('names no rate when the file\'s is unknown', () => {
        const plan = conversionPlan(measurement({fps: 0}), ROWS[3], FIRST_TRY_SHARE);
        expect(plan.frameRate).toBeNull();
        expect(plan.outputFps).toBe(60);
    });

    it('plans no audio for a silent file', () => {
        const plan = conversionPlan(measurement({audiocodec: '', audiochannels: 0}), ROWS[3], FIRST_TRY_SHARE);
        expect(plan.audio).toBeNull();
        expect(plan.videoKbps).toBe(4650);
    });
});

describe('the size estimate', () => {
    it('is the target bitrates over the duration', () => {
        // (4554 + 96) kbps over 480 s is 279 MB.
        expect(estimatedBytes(4554, 96, 480)).toBe(279000000);
        expect(conversionPlan(measurement({audiobitrate: 256000}), ROWS[3], FIRST_TRY_SHARE).estimatedBytes).toBe(279000000);
        expect(estimatedBytes(1000, 0, 0)).toBe(0);
    });
});

describe('the source cap on the video target', () => {
    // The 128 kbps audio is copied, so the uncapped targets are 4522 (75 %) and 3592 (60 %) on the 6200 kbps row.
    it('caps the first try at the source\'s own video rate when it is below the target', () => {
        const plan = conversionPlan(measurement({videobitrate: 1310400}), ROWS[3], FIRST_TRY_SHARE);
        expect(plan.videoKbps).toBe(1310);
    });

    it('caps a downscaled copy too: the source\'s rate bounds it, a smaller frame needs fewer bits', () => {
        const plan = conversionPlan(measurement({videobitrate: 677000}), ROWS[0], FIRST_TRY_SHARE);
        expect(plan).toMatchObject({width: 1280, height: 720, videoKbps: 677});
    });

    it('leaves the target alone when the source is above it', () => {
        expect(conversionPlan(measurement({videobitrate: 9000000}), ROWS[3], FIRST_TRY_SHARE).videoKbps).toBe(4522);
        expect(conversionPlan(measurement({videobitrate: 9000000}), ROWS[3], SECOND_TRY_SHARE).videoKbps).toBe(3592);
    });

    it('uses the old rule when the source\'s rate is unknown', () => {
        expect(conversionPlan(measurement({videobitrate: 0, size: 0}), ROWS[3], FIRST_TRY_SHARE).videoKbps).toBe(4522);
        expect(conversionPlan(measurement({videobitrate: 0, duration: 0}), ROWS[3], SECOND_TRY_SHARE).videoKbps).toBe(3592);
        // The fixture's file rate, about 12.6 Mbps, is above both targets.
        expect(conversionPlan(measurement({videobitrate: 0}), ROWS[3], FIRST_TRY_SHARE).videoKbps).toBe(4522);
        expect(conversionPlan(measurement({videobitrate: 0}), ROWS[3], SECOND_TRY_SHARE).videoKbps).toBe(3592);
        expect(videoKbps(6200, 128, FIRST_TRY_SHARE)).toBe(4522);
    });

    it('caps the second try at 80 % of the source\'s rate', () => {
        expect(conversionPlan(measurement({videobitrate: 1310400}), ROWS[3], SECOND_TRY_SHARE).videoKbps).toBe(1048);
        expect(videoKbps(6200, 128, SECOND_TRY_SHARE, 1000)).toBe(800);
    });

    it('never lifts a source below the 300 kbps floor: the copy would grow without looking better', () => {
        expect(conversionPlan(measurement({videobitrate: 200000}), ROWS[3], FIRST_TRY_SHARE).videoKbps).toBe(200);
        expect(conversionPlan(measurement({videobitrate: 300000}), ROWS[3], SECOND_TRY_SHARE).videoKbps).toBe(240);
        expect(videoKbps(6200, 96, FIRST_TRY_SHARE, 150)).toBe(150);
    });

    it('keeps the floor on the ceiling\'s side, where a row leaves little room', () => {
        expect(videoKbps(450, 96, SECOND_TRY_SHARE)).toBe(300);
        expect(videoKbps(450, 96, SECOND_TRY_SHARE, 2000)).toBe(300);
        expect(videoKbps(450, 96, SECOND_TRY_SHARE, 250)).toBe(200);
    });

    it('falls back on the file\'s rate less its audio when the packets were not measured', () => {
        // 36 MB over 480 s is 600 kbps; less the 128 kbps audio, 472.
        const small = {videobitrate: 0, size: 36000000};
        expect(sourceVideoKbps(measurement(small))).toBe(472);
        expect(conversionPlan(measurement(small), ROWS[3], FIRST_TRY_SHARE).videoKbps).toBe(472);
        expect(conversionPlan(measurement(small), ROWS[3], SECOND_TRY_SHARE).videoKbps).toBe(377);
        expect(sourceVideoKbps(measurement({videobitrate: 1310400, size: 36000000}))).toBe(1310.4);
        expect(sourceVideoKbps(measurement({videobitrate: 0, size: 0}))).toBe(0);
        expect(sourceVideoKbps(measurement({videobitrate: 0, size: 1000, audiobitrate: 9000000}))).toBe(0);
    });

    it('estimates the size from the capped target', () => {
        const plan = conversionPlan(measurement({videobitrate: 1310400}), ROWS[3], FIRST_TRY_SHARE);
        expect(plan.estimatedBytes).toBe(estimatedBytes(1310, 128, 480));
        expect(plan.estimatedBytes).toBeLessThan(conversionPlan(measurement(), ROWS[3], FIRST_TRY_SHARE).estimatedBytes);
    });
});

describe('when the conversion is offered', () => {
    it('takes only the rules a conversion fixes', () => {
        expect(onlyConvertibleFailures(verdict())).toBe(true);
        for (const name of ['audiochannels', 'audiocodec', 'bitrate', 'container', 'framerate', 'indexfirst', 'resolution',
            'videocodec', 'videoformat']) {
            expect(onlyConvertibleFailures(verdict({rules: [rule(name, false)]}))).toBe(true);
        }
        expect(onlyConvertibleFailures(verdict({rules: [rule('duration', false)]}))).toBe(false);
        // A rule that is off fails nothing.
        expect(onlyConvertibleFailures(verdict({rules: [rule('duration', false, 'off')]}))).toBe(true);
    });

    it('is offered on a warning and a block the conversion fixes, when the site allows it', () => {
        expect(conversionOffered(true, verdict(), measurement(), ROWS)).toBe(true);
        expect(conversionOffered(true, verdict({outcome: 'block'}), measurement(), ROWS)).toBe(true);
        expect(conversionOffered(false, verdict(), measurement(), ROWS)).toBe(false);
    });

    it('is not offered for a file in the standard, an unreadable one, or one with an unfixable failure', () => {
        expect(conversionOffered(true, verdict({outcome: 'pass', rules: []}), measurement(), ROWS)).toBe(false);
        expect(conversionOffered(true, verdict({outcome: 'reject', reason: 'unreadable'}), measurement(), ROWS)).toBe(false);
        expect(conversionOffered(true, verdict({rules: [rule('duration', false)]}), measurement(), ROWS)).toBe(false);
        expect(conversionOffered(true, verdict(), measurement({duration: 0}), ROWS)).toBe(false);
    });

    it('is not offered without a row the browser can produce', () => {
        const hevc = ROWS.map((r) => ({...r, videocodecs: ['hevc']}));
        expect(conversionOffered(true, verdict(), measurement(), hevc)).toBe(false);
    });

    it('is offered for a file over the size limit only when the copy would fit', () => {
        const toolarge = verdict({outcome: 'reject', reason: 'toolarge', rules: [], maxbytes: 300000000});
        expect(conversionOffered(true, toolarge, measurement(), ROWS)).toBe(true);
        expect(conversionOffered(true, {...toolarge, maxbytes: 200000000}, measurement(), ROWS)).toBe(false);
    });

    it('is the main action where the file cannot go as it is', () => {
        expect(conversionPrimary(verdict({outcome: 'block'}))).toBe(true);
        expect(conversionPrimary(verdict({outcome: 'reject', reason: 'toolarge'}))).toBe(true);
        expect(conversionPrimary(verdict({outcome: 'warn'}))).toBe(false);
    });
});

describe('the second try', () => {
    it('follows a copy that still fails the bitrate rule while on, or is still over the limit', () => {
        expect(needsLowerTry(verdict({outcome: 'warn', rules: [rule('bitrate', false)]}))).toBe(true);
        expect(needsLowerTry(verdict({outcome: 'reject', reason: 'toolarge', rules: []}))).toBe(true);
        expect(needsLowerTry(verdict({outcome: 'pass', rules: [rule('bitrate', true)]}))).toBe(false);
        expect(needsLowerTry(verdict({outcome: 'pass', rules: [rule('bitrate', false, 'off')]}))).toBe(false);
        expect(needsLowerTry(verdict({outcome: 'warn', rules: [rule('indexfirst', false)]}))).toBe(false);
    });
});

describe('the packet-count bounds', () => {
    it('bound the frames and the AAC frames with five percent and 64 to spare', () => {
        // 480 s at 30 fps is 14400 frames; 480 s at 48 kHz is 22500 AAC frames.
        expect(packetBounds(480, 30)).toEqual({video: 15184, audio: 23689});
        expect(packetBounds(0, 30)).toEqual({video: 64, audio: 64});
    });
});

describe('the copy\'s name', () => {
    it('is the original\'s without its extension, a dash, the row and .mp4', () => {
        expect(copyName('aula-03-funcoes.mp4', '1080p60')).toBe('aula-03-funcoes-1080p60.mp4');
        expect(copyName('lesson.final.MOV', '720p30')).toBe('lesson.final-720p30.mp4');
        expect(copyName('noextension', '720p30')).toBe('noextension-720p30.mp4');
        expect(copyName('.mp4', '720p30')).toBe('.mp4-720p30.mp4');
    });

    it('drops what Moodle\'s file name cleaning drops, so the session names it the same', () => {
        expect(copyName('a:b/c\\d<e>"f|g\'h&i.mp4', 'HD 30')).toBe('abcdefghi-HD-30.mp4');
        expect(cleanFileName('a\u0001b\u007fc')).toBe('abc');
        expect(copyName('???.mp4', '720p30')).toBe('video-720p30.mp4');
    });

    it('stays within 255 characters', () => {
        const name = copyName(`${'x'.repeat(300)}.mp4`, '1080p60');
        expect(name).toHaveLength(255);
        expect(name.endsWith('-1080p60.mp4')).toBe(true);
    });

    it('counts and cuts by code point, as the server does, never inside a surrogate pair', () => {
        const name = copyName(`${'x'.repeat(242)}${'\u{1F600}'.repeat(20)}.mp4`, '1080p60');
        expect(Array.from(name)).toHaveLength(255);
        expect(name).not.toMatch(/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/);
        expect(name.endsWith('\u{1F600}-1080p60.mp4')).toBe(true);
    });
});

describe('the conversion\'s progress', () => {
    it('gives the time left only after five seconds of progress', () => {
        expect(conversionSecondsLeft(4000, 0.5)).toBeNull();
        expect(conversionSecondsLeft(10000, 0)).toBeNull();
        expect(conversionSecondsLeft(10000, 0.25)).toBe(30);
        expect(conversionSecondsLeft(60000, 1)).toBe(0);
    });

    it('reads a position as minutes and seconds', () => {
        expect(minutesSeconds(202.7)).toEqual({min: 3, sec: 22});
        expect(minutesSeconds(-1)).toEqual({min: 0, sec: 0});
    });

    it('says how much smaller the copy is', () => {
        expect(savedPercent(730, 276)).toBe(62);
        expect(savedPercent(100, 120)).toBe(0);
        expect(savedPercent(0, 1)).toBe(0);
    });
});

describe('the device', () => {
    it('needs room for 1.2 times the copy, and goes on when the browser does not say', () => {
        expect(enoughSpace(1200, 0, 1000)).toBe(true);
        expect(enoughSpace(1199, 0, 1000)).toBe(false);
        expect(enoughSpace(5000, 3900, 1000)).toBe(false);
        expect(enoughSpace(undefined, undefined, 1000)).toBe(true);
    });

    it('is a phone with a coarse pointer and a phone-sized short side, in either orientation', () => {
        expect(isPhoneLike(true, 390, 844)).toBe(true);
        expect(isPhoneLike(true, 844, 390)).toBe(true);
        expect(isPhoneLike(true, 820, 1180)).toBe(false);
        expect(isPhoneLike(false, 390, 844)).toBe(false);
    });

    it('lets a copy go once it is older than the retention', () => {
        const day = 86400000;
        expect(copyExpired(0, 3 * day + 1, 3)).toBe(true);
        expect(copyExpired(0, 3 * day, 3)).toBe(false);
    });
});

describe('the rows the page carries', () => {
    it('reads well-formed rows and drops the rest', () => {
        expect(parseRows(JSON.stringify(ROWS))).toEqual(ROWS);
        expect(parseRows(JSON.stringify([{name: 'x'}, ROWS[0]]))).toEqual([ROWS[0]]);
        expect(parseRows('not json')).toEqual([]);
        expect(parseRows('{"a":1}')).toEqual([]);
        expect(parseRows(undefined)).toEqual([]);
    });
});
