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
 * Tests for the pure decisions of the lossless remux in the browser (js/esm/src/upload_logic.ts).
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {
    conversionOffered,
    CONVERTIBLE_RULES,
    enoughSpace,
    REMUX_RULES,
    REMUX_SPACE_MARGIN,
    remuxComplete,
    remuxName,
    remuxOffered,
    remuxStillFails,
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

/** A 720p30 H.264 and AAC-LC QuickTime file with its index at the end: in the standard but for the two remux rules. */
const measurement = (overrides: Partial<Measurement> = {}): Measurement => ({
    container: 'mov',
    videocodec: 'h264',
    profile: 'high',
    level: 3.1,
    bitdepth: 8,
    chroma: '4:2:0',
    codedwidth: 1280,
    codedheight: 720,
    displaywidth: 1280,
    displayheight: 720,
    rotation: 0,
    fps: 30,
    duration: 480,
    size: 150 * 1048576,
    audiocodec: 'aac-lc',
    audiochannels: 2,
    audiobitrate: 128000,
    videobitrate: 0,
    indexfirst: 0,
    ...overrides,
});

const rule = (name: string, passed: boolean, mode = 'informative') =>
    ({rule: name, name, mode, passed, actual: '', expected: ''});

/** Every rule a verdict names, the ones given failing. */
const rules = (failing: string[], mode = 'informative') =>
    CONVERTIBLE_RULES.map((name) => rule(name, !failing.includes(name), mode));

const verdict = (overrides: Partial<Verdict> = {}): Verdict => ({
    outcome: 'warn',
    reason: '',
    rules: rules(['container', 'indexfirst']),
    rowindex: 0,
    rowname: '720p30',
    estimatedbytes: 0,
    size: 150 * 1048576,
    maxbytes: 1073741824,
    rulesrevision: 1,
    canbypass: false,
    acktext: '',
    ...overrides,
});

describe('when the remux is offered', () => {
    it('fixes only the container and the index, both rules a conversion fixes', () => {
        expect([...REMUX_RULES].sort()).toEqual(['container', 'indexfirst']);
        expect(REMUX_RULES.every((name) => CONVERTIBLE_RULES.includes(name))).toBe(true);
    });

    it('is offered for an H.264 and AAC-LC file failing the container, the index or both, warned or blocked', () => {
        expect(remuxOffered(true, verdict(), measurement(), ROWS)).toBe(true);
        expect(remuxOffered(true, verdict({rules: rules(['indexfirst'])}), measurement({container: 'mp4'}), ROWS)).toBe(true);
        expect(remuxOffered(true, verdict({rules: rules(['container'])}), measurement({indexfirst: 1}), ROWS)).toBe(true);
        const blocked = verdict({outcome: 'block', rules: rules(['indexfirst'], 'required')});
        expect(remuxOffered(true, blocked, measurement(), ROWS)).toBe(true);
    });

    it('is offered for a file without audio', () => {
        expect(remuxOffered(true, verdict(), measurement({audiocodec: '', audiochannels: 0, audiobitrate: 0}), ROWS)).toBe(true);
    });

    it('is not offered when any other rule fails', () => {
        for (const other of CONVERTIBLE_RULES.filter((name) => !REMUX_RULES.includes(name))) {
            const failing = verdict({rules: rules(['indexfirst', other])});
            // The re-encode is still offered: the control that the remux's own guard is what refuses.
            expect(conversionOffered(true, failing, measurement(), ROWS)).toBe(true);
            expect(remuxOffered(true, failing, measurement(), ROWS)).toBe(false);
        }
    });

    it('is not offered for HEVC, or for audio other than AAC-LC, even when only the remux rules fail', () => {
        expect(conversionOffered(true, verdict(), measurement({videocodec: 'hevc'}), ROWS)).toBe(true);
        expect(remuxOffered(true, verdict(), measurement({videocodec: 'hevc'}), ROWS)).toBe(false);
        expect(remuxOffered(true, verdict(), measurement({audiocodec: 'aac-he'}), ROWS)).toBe(false);
        expect(remuxOffered(true, verdict(), measurement({audiocodec: 'opus'}), ROWS)).toBe(false);
    });

    it('is not offered when the conversion is not: the site setting off, the duration unknown, or no row reachable', () => {
        expect(remuxOffered(false, verdict(), measurement(), ROWS)).toBe(false);
        expect(remuxOffered(true, verdict(), measurement({duration: 0}), ROWS)).toBe(false);
        expect(remuxOffered(true, verdict(), measurement(), [row(0, 'mkv', 720, 1280, 30, 2700, {containers: ['matroska']})]))
            .toBe(false);
    });

    it('is not offered without the frame rate, which sizes the index\'s reserved room', () => {
        expect(conversionOffered(true, verdict(), measurement({fps: 0}), ROWS)).toBe(true);
        expect(remuxOffered(true, verdict(), measurement({fps: 0}), ROWS)).toBe(false);
    });

    it('is not offered for a file over the size limit, which a copy of the same packets does not shrink', () => {
        const toolarge = verdict({outcome: 'reject', reason: 'toolarge', rules: rules(['indexfirst']), maxbytes: 200 * 1048576,
            size: 300 * 1048576});
        expect(conversionOffered(true, toolarge, measurement({size: 300 * 1048576}), ROWS)).toBe(true);
        expect(remuxOffered(true, toolarge, measurement({size: 300 * 1048576}), ROWS)).toBe(false);
    });

    it('is not offered when the verdict holds nothing against the file', () => {
        const clean = verdict({rules: rules([])});
        expect(conversionOffered(true, clean, measurement(), ROWS)).toBe(true);
        expect(remuxOffered(true, clean, measurement(), ROWS)).toBe(false);
    });

    it('needs room for 1.05 times the file', () => {
        expect(REMUX_SPACE_MARGIN).toBe(1.05);
        expect(enoughSpace(1050, 0, 1000, REMUX_SPACE_MARGIN)).toBe(true);
        expect(enoughSpace(1049, 0, 1000, REMUX_SPACE_MARGIN)).toBe(false);
        // The re-encode's margin is unchanged.
        expect(enoughSpace(1050, 0, 1000)).toBe(false);
    });
});

describe('the remuxed copy', () => {
    it('is named after the original, as MP4, with no row', () => {
        expect(remuxName('Lesson 1.mov')).toBe('Lesson 1.mp4');
        expect(remuxName('aula-03.MP4')).toBe('aula-03.mp4');
        expect(remuxName('lesson.final.MOV')).toBe('lesson.final.mp4');
        expect(remuxName('noextension')).toBe('noextension.mp4');
        expect(remuxName('.mov')).toBe('.mov.mp4');
    });

    it('is cleaned as the converted copy is', () => {
        expect(remuxName('a:b/c\\d<e>"f|g\'h&i.mov')).toBe('abcdefghi.mp4');
        expect(remuxName('???.mov')).toBe('video.mp4');
        const name = remuxName(`${'x'.repeat(300)}.mov`);
        expect(Array.from(name)).toHaveLength(255);
        expect(name.endsWith('x.mp4')).toBe(true);
    });
});

describe('when the remux falls back to the re-encode', () => {
    it('fails when the forced copy would drop or could not set up a track', () => {
        expect(remuxComplete(true, [])).toBe(true);
        // Forced copy mode calls a conversion whose audio it could not copy valid, and drops the sound.
        expect(remuxComplete(true, ['cannot_copy'])).toBe(false);
        expect(remuxComplete(false, [])).toBe(false);
    });

    it('fails when the server still holds anything against the copy', () => {
        expect(remuxStillFails(verdict({outcome: 'pass', rules: rules([])}))).toBe(false);
        // A rule that is off counts against nothing.
        expect(remuxStillFails(verdict({outcome: 'pass', rules: rules(['container'], 'off')}))).toBe(false);
        expect(remuxStillFails(verdict({outcome: 'warn', rules: rules(['bitrate'])}))).toBe(true);
        expect(remuxStillFails(verdict({outcome: 'reject', reason: 'unreadable', rules: rules([])}))).toBe(true);
        // A failing rule fails the copy even where the outcome would not say so.
        expect(remuxStillFails(verdict({outcome: 'pass', rules: rules(['indexfirst'])}))).toBe(true);
    });
});
