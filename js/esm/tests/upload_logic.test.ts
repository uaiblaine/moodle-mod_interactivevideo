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
    backoffDelay,
    BACKOFF_CAP_MS,
    chunkAction,
    chunkFailure,
    fingerprintMaterial,
    fingerprintRanges,
    formatBytes,
    initialChunkSize,
    isUploadId,
    MIB,
    nextChunk,
    parseAvcCodecString,
    parseHevcCodecString,
    percent,
    roughDuration,
    sameOrigin,
    showCost,
    stageForState,
    toHex,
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

    it('states the outcome on the badge once the verdict is in', () => {
        const on = [rule('bitrate', true)];
        expect(verdictBadge(verdict({rules: on}))).toEqual({state: 'instandard', tone: 'success'});
        expect(verdictBadge(verdict({rules: [rule('bitrate', true, 'off')]}))).toEqual({state: 'notchecked', tone: 'neutral'});
        expect(verdictBadge(verdict())).toEqual({state: 'notchecked', tone: 'neutral'});
        expect(verdictBadge(verdict({outcome: 'warn', rules: on}))).toEqual({state: 'outside', tone: 'warning'});
        expect(verdictBadge(verdict({outcome: 'block', canbypass: true}))).toEqual({state: 'outside', tone: 'warning'});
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
