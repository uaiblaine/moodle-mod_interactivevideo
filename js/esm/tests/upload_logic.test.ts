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
 * Tests for the pure decisions of the resumable video upload (js/esm/src/upload_logic.ts).
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {
    ackCovers,
    adaptChunkSize,
    audioCodecName,
    BACKOFF_CAP_MS,
    backoffDelay,
    barRatio,
    checkCounts,
    checkLayout,
    chipRules,
    chipState,
    chipTone,
    chunkAction,
    chunkFailure,
    clockDuration,
    fileMeta,
    fingerprintMaterial,
    fingerprintRanges,
    firstBlocking,
    formatBytes,
    initialChunkSize,
    isUploadId,
    markedParts,
    MIB,
    nextChunk,
    parseAvcCodecString,
    parseHevcCodecString,
    percent,
    popoverLeft,
    presetLink,
    processingView,
    readyUploadsSharingAName,
    roughDuration,
    sameOrigin,
    showCost,
    SHRINK_FLOOR,
    shrunkChunkSize,
    stageForState,
    summaryParts,
    toHex,
    VALUE_MARK,
    verdictBadge,
    verdictStep,
    videoCodecName,
    violations,
} from '../src/upload_logic';
import type {Verdict} from '../src/upload_logic';

const verdict = (overrides: Partial<Verdict> = {}): Verdict => ({
    outcome: 'pass',
    reason: '',
    rules: [],
    rowindex: 0,
    rowname: '720p30',
    estimatedbytes: 0,
    size: 0,
    maxbytes: 1073741824,
    rulesrevision: 1,
    canbypass: false,
    acktext: '',
    ...overrides,
});

const rule = (name: string, passed: boolean, mode = 'informative') =>
    ({rule: name, name, mode, passed, actual: '', expected: ''});

describe('fingerprint input', () => {
    it('hashes the first and the last mebibyte, the same range for a small file', () => {
        expect(fingerprintRanges(10 * MIB)).toEqual({
            head: {start: 0, end: MIB},
            tail: {start: 9 * MIB, end: 10 * MIB},
        });
        expect(fingerprintRanges(1000)).toEqual({head: {start: 0, end: 1000}, tail: {start: 0, end: 1000}});
    });

    it('joins name, size, last modification and both digests, one per line', () => {
        expect(fingerprintMaterial('a.mp4', 12, 34, 'aa', 'bb')).toBe('a.mp4\n12\n34\naa\nbb');
        // A different modification time is a different file.
        expect(fingerprintMaterial('a.mp4', 12, 35, 'aa', 'bb')).not.toBe(fingerprintMaterial('a.mp4', 12, 34, 'aa', 'bb'));
    });

    it('writes lower-case hex', () => {
        expect(toHex(new Uint8Array([0, 15, 255]))).toBe('000fff');
    });
});

describe('chunk planning', () => {
    it('always continues from the server\'s receivedbytes', () => {
        expect(nextChunk(0, 100, 40)).toEqual({start: 0, end: 40});
        expect(nextChunk(80, 100, 40)).toEqual({start: 80, end: 100});
        expect(nextChunk(100, 100, 40)).toBeNull();
    });

    it('starts at 4 MiB, or the server\'s maximum when that is smaller', () => {
        expect(initialChunkSize(16 * MIB)).toBe(4 * MIB);
        expect(initialChunkSize(2 * MIB)).toBe(2 * MIB);
        expect(initialChunkSize(262144)).toBe(262144);
    });

    it('aims at eight seconds a chunk, at most doubling or halving, within the floor and the server\'s maximum', () => {
        expect(adaptChunkSize(4 * MIB, 2000, 16 * MIB)).toBe(8 * MIB);
        expect(adaptChunkSize(8 * MIB, 32000, 16 * MIB)).toBe(4 * MIB);
        expect(adaptChunkSize(8 * MIB, 8000, 16 * MIB)).toBe(8 * MIB);
        expect(adaptChunkSize(16 * MIB, 100, 16 * MIB)).toBe(16 * MIB);
        expect(adaptChunkSize(MIB, 600000, 16 * MIB)).toBe(MIB);
        expect(adaptChunkSize(MIB, 100, 512 * 1024)).toBe(512 * 1024);
    });

    it('shrinks a refused chunk to the server\'s maximum when it is a usable number below what was sent', () => {
        expect(shrunkChunkSize(4 * MIB, 2 * MIB)).toBe(2 * MIB);
        expect(shrunkChunkSize(4 * MIB, SHRINK_FLOOR)).toBe(SHRINK_FLOOR);
    });

    it('halves what was sent when the answer names no usable maximum', () => {
        for (const told of [undefined, null, 0, -1, NaN, Infinity, '1048576', 4 * MIB, 8 * MIB]) {
            expect(shrunkChunkSize(4 * MIB, told)).toBe(2 * MIB);
        }
    });

    it('never goes below the floor, and stops when the chunk cannot get smaller', () => {
        expect(shrunkChunkSize(SHRINK_FLOOR + 1000, undefined)).toBe(SHRINK_FLOOR);
        expect(shrunkChunkSize(SHRINK_FLOOR, undefined)).toBeNull();
        expect(shrunkChunkSize(1000, undefined)).toBeNull();
        expect(shrunkChunkSize(SHRINK_FLOOR, 1000)).toBeNull();
        expect(shrunkChunkSize(4 * MIB, 1000)).toBeNull();
    });
});

describe('backoff', () => {
    it('grows exponentially with jitter between half the step and the step', () => {
        expect(backoffDelay(1, 0)).toBe(500);
        expect(backoffDelay(1, 1)).toBe(1000);
        expect(backoffDelay(3, 0.5)).toBe(3000);
    });

    it('is capped and never ends', () => {
        expect(backoffDelay(30, 1)).toBe(BACKOFF_CAP_MS);
        expect(backoffDelay(1000, 0)).toBe(BACKOFF_CAP_MS / 2);
    });
});

describe('chunk answers', () => {
    const answer = (status: number, error = '', type = 'basic') =>
        ({status, type, body: error ? {error} : {}});

    it('reads an opaque redirect as a lost session', () => {
        expect(chunkAction({status: 0, type: 'opaqueredirect', body: null})).toBe('loggedout');
        expect(chunkAction(answer(302))).toBe('loggedout');
    });

    it('maps the 409 codes to their own actions', () => {
        expect(chunkAction(answer(409, 'leaseheld'))).toBe('leaseheld');
        expect(chunkAction(answer(409, 'leaselost'))).toBe('leaselost');
        expect(chunkAction(answer(409, 'leaseexpired'))).toBe('leaseexpired');
        expect(chunkAction(answer(409, 'notwritable'))).toBe('notwritable');
        expect(chunkAction(answer(409, 'other'))).toBe('fatal');
    });

    it('retries a network failure, a busy session, a bad hash and a gateway error', () => {
        expect(chunkAction({status: 0, type: 'error', body: null})).toBe('retry');
        expect(chunkAction(answer(503, 'busy'))).toBe('retry');
        expect(chunkAction(answer(422, 'hashmismatch'))).toBe('retry');
        expect(chunkAction(answer(502))).toBe('retry');
        expect(chunkAction(answer(400, 'lengthmismatch'))).toBe('retry');
    });

    it('resyncs a bad range, shrinks on 413, and names the rest', () => {
        expect(chunkAction(answer(200))).toBe('written');
        expect(chunkAction(answer(400, 'badrange'))).toBe('resync');
        expect(chunkAction(answer(400, 'badrequest'))).toBe('fatal');
        expect(chunkAction(answer(413, 'toolarge'))).toBe('shrink');
        expect(chunkAction(answer(404, 'nosession'))).toBe('nosession');
        expect(chunkAction(answer(403, 'sesskey'))).toBe('loggedout');
        expect(chunkAction(answer(403, 'noaccess'))).toBe('forbidden');
    });
});

describe('stages', () => {
    it('shows each session state in its stage and tone', () => {
        expect(stageForState('uploading', false)).toEqual({stage: 'transfer', tone: 'brand'});
        expect(stageForState('uploading', true)).toEqual({stage: 'transfer', tone: 'warning'});
        expect(stageForState('processing', false)).toEqual({stage: 'processing', tone: 'info'});
        expect(stageForState('ready', false)).toEqual({stage: 'ready', tone: 'success'});
        expect(stageForState('rejected', false)).toEqual({stage: 'message', tone: 'danger'});
        expect(stageForState('expired', false)).toEqual({stage: 'message', tone: 'neutral'});
    });
});

describe('verdicts', () => {
    it('goes on after a pass, asks after a warning or a bypassable block, stops otherwise', () => {
        expect(verdictStep(verdict())).toBe('go');
        expect(verdictStep(verdict({outcome: 'warn'}))).toBe('ack');
        expect(verdictStep(verdict({outcome: 'block', canbypass: true}))).toBe('ack');
        expect(verdictStep(verdict({outcome: 'block'}))).toBe('stop');
        expect(verdictStep(verdict({outcome: 'reject'}))).toBe('stop');
    });

    it('goes on at once after a warning the server could not check, with no acknowledgement', () => {
        const unchecked = verdict({outcome: 'warn', reason: 'unchecked', rules: [rule('videoformat', false)]});
        expect(verdictStep(unchecked)).toBe('go');
        expect(verdictBadge(unchecked)).toEqual({state: 'outside', tone: 'warning'});
        const layout = checkLayout(unchecked);
        expect(layout.ack).toBe(false);
        expect(layout.start).toBe(true);
        expect(layout.checks).toBe('chips');
        // Control: the same warning from a server that measured still asks.
        expect(checkLayout(verdict({outcome: 'warn', rules: [rule('videoformat', false)]})).ack).toBe(true);
    });

    it('states the outcome on the badge once the verdict is in', () => {
        const on = [rule('bitrate', true)];
        expect(verdictBadge(verdict({rules: on}))).toEqual({state: 'instandard', tone: 'success'});
        expect(verdictBadge(verdict({rules: [rule('bitrate', true, 'off')]}))).toEqual({state: 'notchecked', tone: 'neutral'});
        expect(verdictBadge(verdict())).toEqual({state: 'notchecked', tone: 'neutral'});
        expect(verdictBadge(verdict({outcome: 'warn', rules: on}))).toEqual({state: 'outside', tone: 'warning'});
        expect(verdictBadge(verdict({outcome: 'block', canbypass: true}))).toEqual({state: 'blocked', tone: 'danger'});
        expect(verdictBadge(verdict({outcome: 'block'}))).toEqual({state: 'blocked', tone: 'danger'});
        expect(verdictBadge(verdict({outcome: 'reject'}))).toEqual({state: 'notaccepted', tone: 'danger'});
    });

    it('turns a chunk error code into a reason, never the raw code', () => {
        expect(chunkFailure('noaccess')).toBe('access');
        expect(chunkFailure('nopermission')).toBe('access');
        expect(chunkFailure('busy')).toBe('busy');
        expect(chunkFailure('hashmismatch')).toBe('integrity');
        expect(chunkFailure('badrange')).toBe('integrity');
        expect(chunkFailure('origin')).toBe('origin');
        expect(chunkFailure('writefailed')).toBe('storage');
        expect(chunkFailure('toolarge')).toBe('toolarge');
        expect(chunkFailure('')).toBe('unknown');
        expect(chunkFailure('something')).toBe('unknown');
    });

    it('counts only the rules that failed while on', () => {
        const v = verdict({rules: [rule('bitrate', false), rule('container', false, 'off'), rule('framerate', true)]});
        expect(violations(v)).toEqual(['bitrate']);
    });

    it('lets an earlier tick cover the server\'s verdict only when it names nothing new', () => {
        const shown = verdict({outcome: 'warn', acktext: 'I read it', rules: [rule('bitrate', false)]});
        expect(ackCovers(shown, verdict({outcome: 'warn', rules: [rule('bitrate', false)]}))).toBe(true);
        expect(ackCovers(shown, verdict({outcome: 'warn', rules: [rule('bitrate', false), rule('indexfirst', false)]})))
            .toBe(false);
        expect(ackCovers(null, verdict({outcome: 'warn', rules: [rule('bitrate', false)]}))).toBe(false);
        expect(ackCovers(verdict({rules: []}), verdict({outcome: 'warn'}))).toBe(false);
    });

    it('never lets a ticked warning cover a block, even on the same rules', () => {
        const shown = verdict({outcome: 'warn', acktext: 'I read it', rules: [rule('bitrate', false)]});
        expect(ackCovers(shown, verdict({outcome: 'block', rules: [rule('bitrate', false, 'required')]}))).toBe(false);
        // The control: the same rules at the same outcome are covered, and a block shown covers a warning.
        expect(ackCovers(shown, verdict({outcome: 'warn', rules: [rule('bitrate', false)]}))).toBe(true);
        const block = verdict({outcome: 'block', acktext: 'I read it', rules: [rule('bitrate', false, 'required')]});
        expect(ackCovers(block, verdict({outcome: 'warn', rules: [rule('bitrate', false)]}))).toBe(true);
        expect(ackCovers(shown, verdict({outcome: 'reject', rules: []}))).toBe(false);
    });

    it('shows the cost line only for a video clearly over the standard', () => {
        expect(showCost(verdict({size: 1200, estimatedbytes: 400}))).toBe(true);
        expect(showCost(verdict({size: 420, estimatedbytes: 400}))).toBe(false);
        expect(showCost(verdict({size: 1200, estimatedbytes: 0}))).toBe(false);
    });
});

describe('codec strings', () => {
    it('reads H.264 profile and level', () => {
        expect(parseAvcCodecString('avc1.64001F')).toEqual({profile: 'high', level: 3.1, bitdepth: 8, chroma: '4:2:0'});
        expect(parseAvcCodecString('avc1.42E01E')).toEqual(
            {profile: 'constrained baseline', level: 3, bitdepth: 8, chroma: '4:2:0'});
        expect(parseAvcCodecString('avc1.4D0028')?.profile).toBe('main');
        expect(parseAvcCodecString('avc1.6E0028')).toEqual({profile: 'high 10', level: 4, bitdepth: 10, chroma: '4:2:0'});
        expect(parseAvcCodecString('avc1.7A0028')).toEqual({profile: 'high 4:2:2', level: 4, bitdepth: 0, chroma: '4:2:2'});
        expect(parseAvcCodecString('hvc1.1.6.L93.B0')).toBeNull();
    });

    it('reads HEVC profile and level', () => {
        expect(parseHevcCodecString('hvc1.1.6.L93.B0')).toEqual({profile: 'main', level: 3.1, bitdepth: 8, chroma: '4:2:0'});
        expect(parseHevcCodecString('hev1.2.4.L120.B0')?.profile).toBe('main 10');
        expect(parseHevcCodecString('avc1.64001F')).toBeNull();
    });

    it('names the codecs as the server does', () => {
        expect(videoCodecName('avc')).toBe('h264');
        expect(videoCodecName('hevc')).toBe('hevc');
        expect(audioCodecName('aac', 'mp4a.40.2')).toBe('aac-lc');
        expect(audioCodecName('aac', 'mp4a.40.5')).toBe('aac-he');
        expect(audioCodecName('aac', 'mp4a.40.29')).toBe('aac-hev2');
        expect(audioCodecName('aac', null)).toBe('aac');
        expect(audioCodecName('opus', 'opus')).toBe('opus');
        expect(audioCodecName(null, null)).toBe('');
    });
});

describe('reading', () => {
    it('rounds durations to the unit the page says', () => {
        expect(roughDuration(42)).toEqual({value: 42, unit: 'second'});
        expect(roughDuration(1500)).toEqual({value: 25, unit: 'minute'});
        expect(roughDuration(7200)).toEqual({value: 2, unit: 'hour'});
        expect(roughDuration(3 * 86400)).toEqual({value: 3, unit: 'day'});
    });

    it('formats sizes 1024-based', () => {
        expect(formatBytes(412 * MIB, 'en')).toBe('412 MB');
        expect(formatBytes(1.5 * 1024 * MIB, 'en')).toBe('1.5 GB');
    });

    it('clamps the percentage', () => {
        expect(percent(50, 200)).toBe(25);
        expect(percent(300, 200)).toBe(100);
        expect(percent(1, 0)).toBe(0);
    });
});

describe('untrusted values', () => {
    it('takes only a positive integer as an upload id', () => {
        expect(isUploadId(12)).toBe(true);
        expect(isUploadId(0)).toBe(false);
        expect(isUploadId(-3)).toBe(false);
        expect(isUploadId(1.5)).toBe(false);
        expect(isUploadId('12')).toBe(false);
        expect(isUploadId('1"] , *')).toBe(false);
        expect(isUploadId(undefined)).toBe(false);
    });

    it('posts chunks to the site\'s own origin only', () => {
        const root = 'https://moodle.example.org/lms';
        const page = 'https://moodle.example.org/lms/course/modedit.php';
        expect(sameOrigin('https://moodle.example.org/lms/r.php/mod_interactivevideo/upload/3/chunk', root, page)).toBe(true);
        expect(sameOrigin('/lms/mod_interactivevideo/upload/3/chunk', root, page)).toBe(true);
        expect(sameOrigin('https://evil.example.com/upload/3/chunk', root, page)).toBe(false);
        expect(sameOrigin('http://moodle.example.org/lms/x', root, page)).toBe(false);
        expect(sameOrigin('//evil.example.com/x', root, page)).toBe(false);
        expect(sameOrigin('https://moodle.example.org/x', 'not a url', page)).toBe(false);
    });
});

describe('the check stage layout', () => {
    const required = (name: string, passed: boolean) => rule(name, passed, 'required');

    it('names a chip state from the rule and its mode', () => {
        expect(chipState(rule('bitrate', true))).toBe('meets');
        expect(chipState(required('bitrate', true))).toBe('meets');
        expect(chipState(rule('bitrate', false))).toBe('differs');
        expect(chipState(required('bitrate', false))).toBe('blocks');
        expect(chipTone('meets')).toBe('success');
        expect(chipTone('differs')).toBe('warning');
        expect(chipTone('blocks')).toBe('danger');
    });

    it('orders the chips failures first and leaves out the rules that are off', () => {
        const rules = [
            rule('container', true),
            rule('bitrate', false),
            rule('audiocodec', false, 'off'),
            required('resolution', false),
            rule('framerate', true),
            rule('indexfirst', false),
            required('videocodec', false),
        ];
        expect(chipRules(rules).map((r) => r.rule))
            .toEqual(['resolution', 'videocodec', 'bitrate', 'indexfirst', 'container', 'framerate']);
        expect(checkCounts(rules)).toEqual({pass: 2, fail: 2, blocked: 2});
        expect(firstBlocking(rules)?.rule).toBe('resolution');
        expect(firstBlocking([rule('bitrate', false)])).toBeNull();
        expect(chipRules([rule('bitrate', false, 'off')])).toEqual([]);
        expect(checkCounts([rule('bitrate', false, 'off')])).toEqual({pass: 0, fail: 0, blocked: 0});
    });

    it('words the summary in reading order, singular for one and leaving out an empty kind', () => {
        expect(summaryParts({pass: 7, fail: 1, blocked: 1})).toEqual([
            {kind: 'meets', count: 7, one: false},
            {kind: 'blocks', count: 1, one: true},
            {kind: 'differs', count: 1, one: true},
        ]);
        expect(summaryParts({pass: 1, fail: 2, blocked: 0})).toEqual([
            {kind: 'meets', count: 1, one: true},
            {kind: 'differs', count: 2, one: false},
        ]);
        expect(summaryParts({pass: 0, fail: 0, blocked: 0})).toEqual([]);
    });

    it('sizes the standard bar against the video, never empty while there is an estimate', () => {
        expect(barRatio(400, 1200)).toBe(33);
        expect(barRatio(1, 1000000)).toBe(1);
        expect(barRatio(2000, 1000)).toBe(100);
        expect(barRatio(0, 1000)).toBe(0);
        expect(barRatio(400, 0)).toBe(0);
    });

    it('shows a video in the standard as the single line, with no lead and no data-plan block', () => {
        const layout = checkLayout(verdict({rules: [rule('bitrate', true)], size: 1200, estimatedbytes: 400}));
        expect(layout).toEqual({
            lead: false, impact: 'none', stop: false, checks: 'compact', ack: false, start: true, chooseprimary: false,
        });
    });

    it('shows the lead and no checks when every rule is off', () => {
        const layout = checkLayout(verdict({rules: [rule('bitrate', true, 'off')]}));
        expect(layout.lead).toBe(true);
        expect(layout.checks).toBe('none');
        expect(layout.start).toBe(true);
    });

    it('asks for the acknowledgement on a warning, with the data plan only when the video is heavier', () => {
        const heavy = checkLayout(verdict({outcome: 'warn', rules: [rule('bitrate', false)], size: 1200, estimatedbytes: 400}));
        expect(heavy).toEqual({
            lead: true, impact: 'full', stop: false, checks: 'chips', ack: true, start: true, chooseprimary: false,
        });
        const light = checkLayout(verdict({outcome: 'warn', rules: [rule('indexfirst', false)], size: 420, estimatedbytes: 400}));
        expect(light.impact).toBe('none');
    });

    it('stops a block without a bypass: the stop block, a quiet data plan, and "Choose another video" first', () => {
        const blocked = verdict({outcome: 'block', rules: [required('bitrate', false)], size: 1200, estimatedbytes: 400});
        expect(checkLayout(blocked)).toEqual({
            lead: false, impact: 'quiet', stop: true, checks: 'chips', ack: false, start: false, chooseprimary: true,
        });
        // The control: the same verdict for a role that may go past it keeps the acknowledgement.
        expect(checkLayout({...blocked, canbypass: true})).toEqual({
            lead: true, impact: 'full', stop: false, checks: 'chips', ack: true, start: true, chooseprimary: false,
        });
    });

    it('offers nothing but another video when the server would not accept the file', () => {
        const layout = checkLayout(verdict({outcome: 'reject', reason: 'toolarge', size: 1200, estimatedbytes: 400}));
        expect(layout).toEqual({
            lead: true, impact: 'none', stop: false, checks: 'none', ack: false, start: false, chooseprimary: true,
        });
    });

    it('splits a sentence into plain text and bold values without reading markup', () => {
        const text = `Each view uses ${VALUE_MARK}0${VALUE_MARK} instead of ${VALUE_MARK}1${VALUE_MARK}.`;
        expect(markedParts(text, ['1.2 GB', '<b>400 MB</b>'])).toEqual([
            {text: 'Each view uses ', strong: false},
            {text: '1.2 GB', strong: true},
            {text: ' instead of ', strong: false},
            {text: '<b>400 MB</b>', strong: true},
            {text: '.', strong: false},
        ]);
        expect(markedParts(`${VALUE_MARK}0${VALUE_MARK} first`, ['A'])).toEqual([
            {text: 'A', strong: true},
            {text: ' first', strong: false},
        ]);
        expect(markedParts('No values.', [])).toEqual([{text: 'No values.', strong: false}]);
    });

    it('keeps a popover inside its container', () => {
        expect(popoverLeft(40, 300, 800)).toBe(40);
        expect(popoverLeft(700, 300, 800)).toBe(500);
        expect(popoverLeft(-10, 300, 800)).toBe(0);
        expect(popoverLeft(100, 900, 800)).toBe(0);
    });

    it('joins the known parts of the file row', () => {
        expect(fileMeta(['1.2 GB', '1920×1080', '30 fps'])).toBe('1.2 GB · 1920×1080 · 30 fps');
        expect(fileMeta(['1.2 GB', '', ''])).toBe('1.2 GB');
    });

    it('links one row\'s HandBrake preset, or all of them without a row', () => {
        const base = 'https://example.com/mod/interactivevideo/videopresets.php';
        expect(presetLink(base, '720p30')).toBe(`${base}?row=720p30`);
        expect(presetLink(base, 'Screen & slides')).toBe(`${base}?row=Screen%20%26%20slides`);
        expect(presetLink(base, '')).toBe(base);
        expect(presetLink(`${base}?lang=en`, '720p30')).toBe(`${base}?lang=en&row=720p30`);
    });
});

describe('the processing stage', () => {
    it('draws a bar only while the file is read, clamped and rounded down', () => {
        expect(processingView('assembling', 41.7)).toEqual({kind: 'assembling', percent: 41});
        expect(processingView('assembling', 150)).toEqual({kind: 'assembling', percent: 100});
        expect(processingView('assembling', -1)).toEqual({kind: 'assembling', percent: 0});
        expect(processingView('assembling', Number.NaN)).toEqual({kind: 'assembling', percent: 0});
    });

    it('shows a line for the other stages', () => {
        expect(processingView('checking', -1)).toEqual({kind: 'checking', percent: null});
        expect(processingView('storing', 100)).toEqual({kind: 'storing', percent: null});
        expect(processingView('queued', -1)).toEqual({kind: 'queued', percent: null});
    });

    it('reads anything else as waiting in the queue', () => {
        expect(processingView('', -1)).toEqual({kind: 'queued', percent: null});
        expect(processingView(undefined, undefined)).toEqual({kind: 'queued', percent: null});
        expect(processingView('<b>', 50)).toEqual({kind: 'queued', percent: null});
    });
});

describe('readyUploadsSharingAName', () => {
    it('names the ready uploads whose file name another ready upload has, without case', () => {
        const uploads = [
            {uploadid: 1, state: 'ready', filename: 'lesson.mp4'},
            {uploadid: 2, state: 'ready', filename: 'Lesson.MP4'},
            {uploadid: 3, state: 'ready', filename: 'other.mp4'},
            {uploadid: 4, state: 'uploading', filename: 'other.mp4'},
            {uploadid: 5, state: 'processing', filename: 'lesson.mp4'},
        ];
        expect([...readyUploadsSharingAName(uploads)].sort()).toEqual([1, 2]);
    });

    it('names none when every ready name is its own', () => {
        expect(readyUploadsSharingAName([{uploadid: 1, state: 'ready', filename: 'a.mp4'}]).size).toBe(0);
        expect(readyUploadsSharingAName([]).size).toBe(0);
    });
});

describe('clockDuration', () => {
    it('writes a duration as a player does', () => {
        expect(clockDuration(10)).toBe('0:10');
        expect(clockDuration(725.9)).toBe('12:05');
        expect(clockDuration(3723)).toBe('1:02:03');
        expect(clockDuration(-4)).toBe('0:00');
        expect(clockDuration(Number.NaN)).toBe('0:00');
    });
});
