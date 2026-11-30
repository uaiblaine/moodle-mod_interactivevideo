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
 * The pure decisions of the resumable video upload: no DOM, no network, no clock read here.
 *
 * Kept apart from the page and the transport so js/esm/tests can cover them. The design is in
 * docs/video-upload-pipeline.md.
 *
 * @module     mod_interactivevideo/upload_logic
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** One mebibyte. */
export const MIB = 1048576;

/** The smallest chunk the browser plans, in bytes, unless the server's maximum is smaller. */
export const MIN_CHUNK = MIB;

/** How long one chunk should take to send, in milliseconds: far below any gateway timeout. */
export const TARGET_CHUNK_MS = 8000;

/**
 * The smallest chunk the server ever asks for: its maxchunkbytes is never below this
 * (\mod_interactivevideo\local\video\upload_session::MIN_CHUNK_BYTES, keep the two in step). A chunk this small
 * refused as too large was refused by something in between, which a smaller chunk does not satisfy either.
 */
export const SHRINK_FLOOR = 262144;

/** How many range corrections in a row, with no chunk written between them, before the run gives up. */
export const MAX_RESYNCS = 5;

/** The first retry waits about this long, in milliseconds. */
export const BACKOFF_BASE_MS = 1000;

/** No retry waits longer than this, in milliseconds. */
export const BACKOFF_CAP_MS = 60000;

/** After this long without a written chunk the page says that nothing is lost, in milliseconds. */
export const NOTHING_LOST_AFTER_MS = 180000;

/** The size of the head and the tail the fingerprint hashes. */
export const FINGERPRINT_SLICE = MIB;

/** A byte range: start included, end excluded. */
export interface ByteRange {
    start: number;
    end: number;
}

/**
 * The two ranges the fingerprint hashes: the first and the last mebibyte (the same one for a small file).
 *
 * @param size The file size in bytes.
 * @returns The head and the tail.
 */
export const fingerprintRanges = (size: number): {head: ByteRange; tail: ByteRange} => ({
    head: {start: 0, end: Math.min(size, FINGERPRINT_SLICE)},
    tail: {start: Math.max(0, size - FINGERPRINT_SLICE), end: size},
});

/**
 * The text whose SHA-256 is the file's fingerprint: name, size, last modification, and the SHA-256 of the
 * head and of the tail, one per line.
 *
 * @param name The file name.
 * @param size The size in bytes.
 * @param lastModified The file's lastModified, in milliseconds.
 * @param headHex The head's SHA-256, lower-case hex.
 * @param tailHex The tail's SHA-256, lower-case hex.
 * @returns The text to hash.
 */
export const fingerprintMaterial = (
    name: string,
    size: number,
    lastModified: number,
    headHex: string,
    tailHex: string,
): string => [name, String(size), String(lastModified), headHex, tailHex].join('\n');

/**
 * Lower-case hex of a digest.
 *
 * @param buffer The digest bytes.
 * @returns The hex string.
 */
export const toHex = (buffer: ArrayBuffer | Uint8Array): string => {
    const bytes = buffer instanceof Uint8Array ? buffer : new Uint8Array(buffer);
    let hex = '';
    for (const byte of bytes) {
        hex += byte.toString(16).padStart(2, '0');
    }
    return hex;
};

/**
 * The next chunk to send, from where the server says the file stands.
 *
 * Always from the server's receivedbytes: a resend of an earlier range truncates the file back to its end.
 *
 * @param receivedBytes The bytes on the server, from its last answer.
 * @param fileSize The file size.
 * @param chunkSize The planned chunk size.
 * @returns The range, or null when the whole file is on the server.
 */
export const nextChunk = (receivedBytes: number, fileSize: number, chunkSize: number): ByteRange | null => {
    if (receivedBytes >= fileSize) {
        return null;
    }
    const start = Math.max(0, receivedBytes);
    return {start, end: Math.min(fileSize, start + Math.max(1, Math.floor(chunkSize)))};
};

/**
 * The chunk size for the next request, from how long the last one took.
 *
 * Aims for {@link TARGET_CHUNK_MS} per chunk, moves at most by a factor of two each time, and stays within
 * {@link MIN_CHUNK} and the server's maximum (which wins when it is the smaller).
 *
 * @param current The size just sent.
 * @param elapsedMs How long it took, in milliseconds.
 * @param serverMax The server's maxchunkbytes.
 * @returns The next size, in bytes.
 */
export const adaptChunkSize = (current: number, elapsedMs: number, serverMax: number): number => {
    const floor = Math.min(MIN_CHUNK, serverMax);
    let next = current;
    if (elapsedMs > 0) {
        const ideal = current * (TARGET_CHUNK_MS / elapsedMs);
        next = Math.min(current * 2, Math.max(current / 2, ideal));
    }
    return Math.floor(Math.max(floor, Math.min(serverMax, next)));
};

/**
 * The first chunk size: 4 MiB, or the server's maximum when that is smaller.
 *
 * @param serverMax The server's maxchunkbytes.
 * @returns Bytes.
 */
export const initialChunkSize = (serverMax: number): number =>
    Math.floor(Math.max(Math.min(MIN_CHUNK, serverMax), Math.min(serverMax, 4 * MIB)));

/**
 * The largest chunk to send after one of sent bytes was refused as too large, or null when there is none to try.
 *
 * The server's maxchunkbytes is taken only when it is a finite number above zero and below what was sent; otherwise,
 * as when a proxy refused the chunk with a body of its own, half of what was sent. Never below {@link SHRINK_FLOOR}:
 * when the next size would not be smaller than what was sent and at least the floor, the run stops instead of sending
 * the same refusal again.
 *
 * @param sent The size of the refused chunk, in bytes.
 * @param told The maxchunkbytes of the answer, whatever its type.
 * @returns The next largest chunk, or null.
 */
export const shrunkChunkSize = (sent: number, told: unknown): number | null => {
    const fromserver = typeof told === 'number' && Number.isFinite(told) && told > 0 && told < sent;
    const next = fromserver ? Math.floor(told) : Math.max(SHRINK_FLOOR, Math.floor(sent / 2));
    return next >= SHRINK_FLOOR && next < sent ? next : null;
};

/**
 * How long to wait before retry number attempt (1 for the first), with jitter.
 *
 * Exponential from {@link BACKOFF_BASE_MS}, capped at {@link BACKOFF_CAP_MS}; the wait is drawn between half
 * the step and the step, so many tabs that lost the same connection do not come back in step. There is no
 * last attempt: the page retries for as long as it is open.
 *
 * @param attempt The retry number, from 1.
 * @param random A number in [0, 1); Math.random() in the page.
 * @returns Milliseconds.
 */
export const backoffDelay = (attempt: number, random: number): number => {
    const step = Math.min(BACKOFF_CAP_MS, BACKOFF_BASE_MS * 2 ** Math.max(0, attempt - 1));
    return Math.round(step / 2 + (step / 2) * Math.min(Math.max(random, 0), 1));
};

/** What the page does with a chunk answer. */
export type ChunkAction =
    | 'written'
    | 'retry'
    | 'leaseheld'
    | 'leaselost'
    | 'leaseexpired'
    | 'notwritable'
    | 'shrink'
    | 'resync'
    | 'loggedout'
    | 'nosession'
    | 'forbidden'
    | 'fatal';

/** A chunk answer as the transport saw it. */
export interface ChunkAnswer {
    /** The HTTP status; 0 for a network failure, an opaque redirect or an aborted request. */
    status: number;
    /** The response type of fetch(); 'opaqueredirect' under redirect: 'manual'. */
    type: string;
    /** The decoded JSON body, when there was one. */
    body: Record<string, unknown> | null;
}

/**
 * Map a chunk answer to what the page does; \mod_interactivevideo\local\video\chunk_refused lists the server's codes.
 *
 * A redirect is the login page: the account's session ended, or the concurrent-login limit ended it because
 * the user logged in elsewhere. Every 5xx, whatever its body, and a network failure are retried for ever.
 *
 * @param answer The answer.
 * @returns The action.
 */
export const chunkAction = (answer: ChunkAnswer): ChunkAction => {
    if (answer.type === 'opaqueredirect' || (answer.status >= 300 && answer.status < 400)) {
        return 'loggedout';
    }
    // A 200 without the endpoint's JSON came from something in between, a proxy or a captive page, and does not
    // say the chunk was written: it is sent again, and a server that has it already answers with where it stands.
    if (answer.status === 200 && answer.body === null) {
        return 'retry';
    }
    const error = typeof answer.body?.error === 'string' ? answer.body.error : '';
    const byerror: Record<number, Record<string, ChunkAction>> = {
        "400": {badrange: 'resync', lengthmismatch: 'retry'},
        "403": {sesskey: 'loggedout', guest: 'loggedout'},
        "409": {leaseheld: 'leaseheld', leaselost: 'leaselost', leaseexpired: 'leaseexpired', notwritable: 'notwritable'},
    };
    const fallback: Record<number, ChunkAction> = {
        "0": 'retry',
        "200": 'written',
        "400": 'fatal',
        "403": 'forbidden',
        "404": 'nosession',
        "409": 'fatal',
        "413": 'shrink',
        "422": 'retry',
        "503": 'retry',
    };
    const named = byerror[answer.status]?.[error];
    if (named) {
        return named;
    }
    if (answer.status in fallback) {
        return fallback[answer.status];
    }
    return answer.status >= 500 ? 'retry' : 'fatal';
};

/** The panel's stages, with where it rests before and after an upload and the two of a conversion in the browser. */
export type Stage = 'choose' | 'check' | 'convert' | 'converted' | 'transfer' | 'processing' | 'ready' | 'message';

/** The tone of the panel's status label for each state the page can be in. */
export type Tone = 'neutral' | 'info' | 'brand' | 'warning' | 'success' | 'danger';

/**
 * The stage and the tone a session state is shown in.
 *
 * @param state The session state as the server reports it.
 * @param offline Whether the last chunk failed and the page is waiting to retry.
 * @returns The stage and the tone.
 */
export const stageForState = (state: string, offline: boolean): {stage: Stage; tone: Tone} => {
    switch (state) {
        case 'created':
        case 'uploading':
            return {stage: 'transfer', tone: offline ? 'warning' : 'brand'};
        case 'received':
        case 'processing':
            return {stage: 'processing', tone: 'info'};
        case 'ready':
            return {stage: 'ready', tone: 'success'};
        case 'rejected':
            return {stage: 'message', tone: 'danger'};
        default:
            return {stage: 'message', tone: 'neutral'};
    }
};

/** What the processing stage shows while the server finalises the upload. */
export type ProcessingKind = 'queued' | 'assembling' | 'checking' | 'storing';

/** The processing stage's line and bar for the finalisation's stored progress. */
export interface ProcessingView {
    /** Which line to show. */
    kind: ProcessingKind;
    /** The bar's percentage while the file is read, 0 to 100; null for a stage without a bar. */
    percent: number | null;
}

/**
 * What the processing stage shows for the stage and percentage upload_status returns.
 *
 * The server reports queued, assembling (reading the received file, with the share read), checking and storing;
 * anything else, an empty stage included (no stored progress yet, or a server before 2026112003), reads as queued,
 * the state a received session is in until a cron run picks it up. Only assembling has a bar, and its percentage is
 * clamped to 0..100 and rounded down, since it reaches a style width.
 *
 * @param stage The progressstage upload_status returned.
 * @param percent The progresspercent upload_status returned.
 * @returns The line and the bar.
 */
export const processingView = (stage: string | undefined, percent: number | undefined): ProcessingView => {
    switch (stage) {
        case 'assembling': {
            const value = Number.isFinite(percent) ? Math.floor(Math.min(100, Math.max(0, percent as number))) : 0;
            return {kind: 'assembling', percent: value};
        }
        case 'checking':
            return {kind: 'checking', percent: null};
        case 'storing':
            return {kind: 'storing', percent: null};
        default:
            return {kind: 'queued', percent: null};
    }
};

/**
 * Seconds left at the measured speed.
 *
 * @param remainingBytes Bytes still to send.
 * @param bytesPerSecond The measured speed.
 * @returns Seconds, or null while there is no speed to go on.
 */
export const secondsLeft = (remainingBytes: number, bytesPerSecond: number): number | null =>
    bytesPerSecond > 0 ? Math.ceil(remainingBytes / bytesPerSecond) : null;

/**
 * A smoothed speed: an exponential moving average, so one slow chunk does not swing the time left.
 *
 * @param previous The previous average, 0 for none.
 * @param sample The speed of the last chunk.
 * @returns The new average.
 */
export const smoothSpeed = (previous: number, sample: number): number =>
    previous > 0 ? previous * 0.7 + sample * 0.3 : sample;

/** A duration rounded for reading: a value and its unit. */
export interface RoughDuration {
    value: number;
    unit: 'second' | 'minute' | 'hour' | 'day';
}

/**
 * A duration rounded the way the page says it: seconds under a minute, minutes under two hours, then hours,
 * then days.
 *
 * @param seconds The duration.
 * @returns The value and its unit.
 */
export const roughDuration = (seconds: number): RoughDuration => {
    const s = Math.max(0, Math.round(seconds));
    if (s < 60) {
        return {value: s, unit: 'second'};
    }
    if (s < 7200) {
        return {value: Math.round(s / 60), unit: 'minute'};
    }
    if (s < 172800) {
        return {value: Math.round(s / 3600), unit: 'hour'};
    }
    return {value: Math.round(s / 86400), unit: 'day'};
};

/** What the browser measured, in the shape mod_interactivevideo_check_video takes (classes/local/video/measurement.php). */
export interface Measurement {
    container: string;
    videocodec: string;
    profile: string;
    level: number;
    bitdepth: number;
    chroma: string;
    codedwidth: number;
    codedheight: number;
    displaywidth: number;
    displayheight: number;
    rotation: number;
    fps: number;
    duration: number;
    size: number;
    audiocodec: string;
    audiochannels: number;
    audiobitrate: number;
    /** The video track's average bitrate in bits per second, from its packets; 0 when unknown. Not sent to the server. */
    videobitrate: number;
    indexfirst: number;
}

/** What a codec parameter string says about the video format. */
export interface VideoFormat {
    profile: string;
    level: number;
    bitdepth: number;
    chroma: string;
}

/**
 * Read profile, level, bit depth and chroma from an H.264 codec string ("avc1.64001F").
 *
 * The profile names are ffprobe's, so the server reads both measurers alike: a constrained baseline is
 * "constrained baseline", which the server reads as baseline. What the string does not settle is left
 * unknown (0 or empty), and the server lets an unknown value pass.
 *
 * @param codec The codec parameter string.
 * @returns The format, or null when it is not an H.264 string.
 */
export const parseAvcCodecString = (codec: string): VideoFormat | null => {
    const match = /^(?:avc1|avc3)\.([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(codec.trim());
    if (!match) {
        return null;
    }
    const profileidc = parseInt(match[1], 16);
    const constraints = parseInt(match[2], 16);
    const level = parseInt(match[3], 16) / 10;
    // Profile idc => name, bit depth (0 when the profile allows several), chroma subsampling.
    const known = new Map<number, [string, number, string]>([
        [66, ['baseline', 8, '4:2:0']],
        [77, ['main', 8, '4:2:0']],
        [88, ['extended', 8, '4:2:0']],
        [100, ['high', 8, '4:2:0']],
        [110, ['high 10', 10, '4:2:0']],
        [122, ['high 4:2:2', 0, '4:2:2']],
        [244, ['high 4:4:4 predictive', 0, '4:4:4']],
    ]);
    const entry = known.get(profileidc);
    if (!entry) {
        return {profile: '', level, bitdepth: 0, chroma: ''};
    }
    // Constraint flag 1 (0x40) on Baseline is Constrained Baseline.
    const constrained = profileidc === 66 && Math.floor(constraints / 64) % 2 === 1;
    return {profile: constrained ? 'constrained baseline' : entry[0], level, bitdepth: entry[1], chroma: entry[2]};
};

/**
 * Read profile and level from an HEVC codec string ("hvc1.1.6.L93.B0").
 *
 * @param codec The codec parameter string.
 * @returns The format, or null when it is not an HEVC string.
 */
export const parseHevcCodecString = (codec: string): VideoFormat | null => {
    const match = /^(?:hvc1|hev1)\.[A-C]?(\d+)\.[0-9a-f]+\.([LH])(\d+)/i.exec(codec.trim());
    if (!match) {
        return null;
    }
    const profile = parseInt(match[1], 10);
    const level = parseInt(match[3], 10) / 30;
    if (profile === 1) {
        return {profile: 'main', level, bitdepth: 8, chroma: '4:2:0'};
    }
    if (profile === 2) {
        return {profile: 'main 10', level, bitdepth: 10, chroma: '4:2:0'};
    }
    return {profile: '', level, bitdepth: 0, chroma: ''};
};

/**
 * The server's name for a video codec (classes/local/video/measurement.php).
 *
 * @param codec Mediabunny's codec name.
 * @returns The plugin's name.
 */
export const videoCodecName = (codec: string | null): string => {
    if (codec === 'avc') {
        return 'h264';
    }
    return codec ?? '';
};

/**
 * The server's name for an audio codec, with the AAC profile read from the codec string.
 *
 * @param codec Mediabunny's codec name; null without an audio track.
 * @param codecString The codec parameter string ("mp4a.40.2"), when there is one.
 * @returns The plugin's name; empty without audio.
 */
export const audioCodecName = (codec: string | null, codecString: string | null): string => {
    if (!codec) {
        return '';
    }
    if (codec !== 'aac') {
        return codec;
    }
    const match = /^mp4a\.40\.(\d+)$/i.exec((codecString ?? '').trim());
    switch (match ? match[1] : '') {
        case '2':
            return 'aac-lc';
        case '5':
            return 'aac-he';
        case '29':
            return 'aac-hev2';
        default:
            return 'aac';
    }
};

/** A rule result as check_video and upload_status return it. */
export interface RuleResult {
    rule: string;
    name: string;
    mode: string;
    passed: boolean;
    actual: string;
    expected: string;
}

/** A verdict as check_video and upload_status return it. */
export interface Verdict {
    outcome: string;
    reason: string;
    rules: RuleResult[];
    rowindex: number;
    rowname: string;
    estimatedbytes: number;
    size: number;
    maxbytes: number;
    rulesrevision: number;
    canbypass: boolean;
    acktext: string;
}

/**
 * The rules a verdict counts against the video: failed while on.
 *
 * @param verdict The verdict.
 * @returns The rule names, sorted.
 */
export const violations = (verdict: Verdict): string[] =>
    verdict.rules.filter((rule) => !rule.passed && rule.mode !== 'off').map((rule) => rule.rule).sort();

/**
 * Whether an acknowledgement given against the browser's verdict also covers the server's.
 *
 * It does when the server's outcome is no worse than the one shown and it finds no violation the browser did not
 * show, so the person ticked the box having read every point the server holds against the video. Anything new, a
 * warning that became a block included, is shown and asked again.
 *
 * @param shown The verdict the person acknowledged on the page.
 * @param server The server's verdict.
 * @returns Whether the earlier tick covers it.
 */
export const ackCovers = (shown: Verdict | null, server: Verdict): boolean => {
    if (!shown || !shown.acktext) {
        return false;
    }
    // A warning the person acknowledged never covers a block: the outcome may not rise.
    const rank: Record<string, number> = {pass: 0, warn: 1, block: 2};
    if (!(server.outcome in rank) || !(shown.outcome in rank) || rank[server.outcome] > rank[shown.outcome]) {
        return false;
    }
    const seen = new Set(violations(shown));
    return violations(server).every((rule) => seen.has(rule));
};

/** What the page does after a verdict, before any byte is sent. */
export type VerdictStep = 'go' | 'ack' | 'stop';

/**
 * What a verdict lets the person do: go on, go on after the acknowledgement, or stop. A warning the server could not check
 * (reason 'unchecked') lets them go on at once.
 *
 * @param verdict The verdict.
 * @returns The step.
 */
export const verdictStep = (verdict: Verdict): VerdictStep => {
    switch (verdict.outcome) {
        case 'pass':
            return 'go';
        case 'warn':
            // A server without ffprobe could not measure the file: the failures are information, nothing to acknowledge.
            return verdict.reason === 'unchecked' ? 'go' : 'ack';
        case 'block':
            return verdict.canbypass ? 'ack' : 'stop';
        default:
            return 'stop';
    }
};

/** What the stage badge says once the verdict is in. */
export type VerdictBadgeState = 'notchecked' | 'instandard' | 'outside' | 'blocked' | 'notaccepted';

/**
 * The outcome the badge states after the check: in the standard, outside it (a warning), blocked (a required rule
 * fails, whether or not the person's role lets them go past it), not accepted, or "not checked" when every rule is off.
 *
 * @param verdict The verdict.
 * @returns The state and the tone of the badge, in the status label's vocabulary.
 */
export const verdictBadge = (verdict: Verdict): {state: VerdictBadgeState; tone: Tone} => {
    switch (verdict.outcome) {
        case 'pass':
            return verdict.rules.every((rule) => rule.mode === 'off')
                ? {state: 'notchecked', tone: 'neutral'}
                : {state: 'instandard', tone: 'success'};
        case 'warn':
            return {state: 'outside', tone: 'warning'};
        case 'block':
            // A role that may go past a block still reads that a required rule fails.
            return {state: 'blocked', tone: 'danger'};
        default:
            return {state: 'notaccepted', tone: 'danger'};
    }
};

/** How a rule is drawn as a chip: it meets, an informative rule differs, or a required rule blocks the upload. */
export type ChipState = 'meets' | 'differs' | 'blocks';

/**
 * The chip state of a rule that is on.
 *
 * @param rule The rule result.
 * @returns The state.
 */
export const chipState = (rule: RuleResult): ChipState => {
    if (rule.passed) {
        return 'meets';
    }
    return rule.mode === 'required' ? 'blocks' : 'differs';
};

/**
 * The tone of a chip state, in the status label's vocabulary.
 *
 * @param state The state.
 * @returns The tone.
 */
export const chipTone = (state: ChipState): Tone => {
    switch (state) {
        case 'blocks':
            return 'danger';
        case 'differs':
            return 'warning';
        default:
            return 'success';
    }
};

/**
 * The rules drawn as chips, failures first: a required rule that fails, then an informative one, then those that
 * meet, each group in the verdict's order. A rule that is off is left out.
 *
 * @param rules The verdict's rules.
 * @returns The rules to draw, in order.
 */
export const chipRules = (rules: RuleResult[]): RuleResult[] => {
    const rank: Record<ChipState, number> = {blocks: 0, differs: 1, meets: 2};
    return rules
        .map((rule, index) => ({rule, index}))
        .filter(({rule}) => rule.mode !== 'off')
        .sort((a, b) => rank[chipState(a.rule)] - rank[chipState(b.rule)] || a.index - b.index)
        .map(({rule}) => rule);
};

/** How many rules that are on meet, differ (informative) and block the upload (required). */
export interface CheckCounts {
    pass: number;
    fail: number;
    blocked: number;
}

/**
 * Count the rules that are on by chip state, for the summary beside the checks' heading.
 *
 * @param rules The verdict's rules.
 * @returns The counts.
 */
export const checkCounts = (rules: RuleResult[]): CheckCounts => {
    const counts: CheckCounts = {pass: 0, fail: 0, blocked: 0};
    for (const rule of chipRules(rules)) {
        const state = chipState(rule);
        if (state === 'meets') {
            counts.pass++;
        } else if (state === 'blocks') {
            counts.blocked++;
        } else {
            counts.fail++;
        }
    }
    return counts;
};

/** One part of the checks' summary: what the rules did and how many, with whether the count is one. */
export interface SummaryPart {
    kind: 'meets' | 'differs' | 'blocks';
    count: number;
    one: boolean;
}

/**
 * The summary's parts in reading order, leaving out a kind no rule is in; a count of one takes the singular string.
 *
 * @param counts The counts {@link checkCounts} gave.
 * @returns The parts.
 */
export const summaryParts = (counts: CheckCounts): SummaryPart[] => {
    const parts: SummaryPart[] = [
        {kind: 'meets', count: counts.pass, one: counts.pass === 1},
        {kind: 'blocks', count: counts.blocked, one: counts.blocked === 1},
        {kind: 'differs', count: counts.fail, one: counts.fail === 1},
    ];
    return parts.filter((part) => part.count > 0);
};

/**
 * The first required rule that fails: the one the stop block names.
 *
 * @param rules The verdict's rules.
 * @returns The rule, or null.
 */
export const firstBlocking = (rules: RuleResult[]): RuleResult | null =>
    chipRules(rules).find((rule) => chipState(rule) === 'blocks') ?? null;

/**
 * The length of the "in the standard" bar against the video's own, in percent of it: never empty while there is an
 * estimate, never longer than the video's bar.
 *
 * @param estimated The size the video would have in the standard.
 * @param size The video's size.
 * @returns The percentage, 0 to 100.
 */
export const barRatio = (estimated: number, size: number): number => {
    if (size <= 0 || estimated <= 0) {
        return 0;
    }
    return Math.max(1, Math.min(100, Math.round(estimated * 100 / size)));
};

/** What the check stage shows for a verdict. */
export interface CheckLayout {
    /** The sentence above the checks. */
    lead: boolean;
    /** The data-plan block: in full, as one quiet row beside a stop block, or not at all. */
    impact: 'full' | 'quiet' | 'none';
    /** The stop block of a required rule that fails, with nothing to go past it. */
    stop: boolean;
    /** The chips, the single line of an in-standard video, or nothing when every rule is off. */
    checks: 'chips' | 'compact' | 'none';
    /** The acknowledgement box. */
    ack: boolean;
    /** The "Upload this video" button. */
    start: boolean;
    /** Whether "Choose another video" is the stage's main action, in place of the upload. */
    chooseprimary: boolean;
}

/**
 * Which parts of the check stage a verdict shows.
 *
 * @param verdict The verdict.
 * @returns The layout.
 */
export const checkLayout = (verdict: Verdict): CheckLayout => {
    const step = verdictStep(verdict);
    const active = verdict.rules.some((rule) => rule.mode !== 'off');
    const stop = verdict.outcome === 'block' && step === 'stop';
    const instandard = verdict.outcome === 'pass' && active;
    const outside = verdict.outcome === 'warn' || verdict.outcome === 'block';
    let impact: CheckLayout['impact'] = 'none';
    if (outside && showCost(verdict)) {
        impact = stop ? 'quiet' : 'full';
    }
    let checks: CheckLayout['checks'] = 'none';
    if (active) {
        checks = instandard ? 'compact' : 'chips';
    }
    return {
        lead: !stop && !instandard,
        impact,
        stop,
        checks,
        ack: step === 'ack',
        start: step !== 'stop',
        chooseprimary: step === 'stop',
    };
};

/** The marker that stands for a value in a sentence whose values are drawn in bold. */
export const VALUE_MARK = '\u0001';

/** A piece of a sentence: plain text, or a value drawn in bold. */
export interface TextPart {
    text: string;
    strong: boolean;
}

/**
 * Split a sentence formatted with {@link VALUE_MARK}-wrapped indexes ("\u00010\u0001") as its values into plain and
 * bold pieces, so the page writes each with textContent and never parses markup.
 *
 * @param text The formatted sentence.
 * @param values The values, by index.
 * @returns The pieces, in order, without empty ones.
 */
export const markedParts = (text: string, values: string[]): TextPart[] =>
    text.split(VALUE_MARK)
        .map((piece, index) => (index % 2 === 1
            ? {text: values[Number(piece)] ?? '', strong: true}
            : {text: piece, strong: false}))
        .filter((part) => part.text !== '');

/**
 * Where a popover anchored under a control starts, in pixels from its container's left edge: at the control, moved
 * left as far as it must to stay inside the container.
 *
 * @param anchorLeft The control's left edge, from the container's.
 * @param popWidth The popover's width.
 * @param containerWidth The container's width.
 * @returns The offset.
 */
export const popoverLeft = (anchorLeft: number, popWidth: number, containerWidth: number): number =>
    Math.max(0, Math.min(anchorLeft, containerWidth - popWidth));

/**
 * The muted line under the file name: its parts that are known, joined.
 *
 * @param parts The size, the dimensions and the frame rate, each empty when unknown.
 * @returns The line.
 */
export const fileMeta = (parts: string[]): string => parts.filter((part) => part !== '').join(' · ');

/** Why a chunk upload failed, as a person is told. */
export type ChunkFailure = 'access' | 'busy' | 'integrity' | 'origin' | 'storage' | 'toolarge' | 'unknown';

/**
 * The reason to show for an error code the chunk endpoint sent, or the action the page took when it sent none.
 *
 * @param code The server's error code, or the client's own ('origin').
 * @returns The reason; unknown for anything else, never the raw code.
 */
export const chunkFailure = (code: string): ChunkFailure => {
    switch (code) {
        case 'noaccess':
        case 'nopermission':
            return 'access';
        case 'busy':
            return 'busy';
        case 'badrange':
        case 'lengthmismatch':
        case 'hashmismatch':
        case 'badrequest':
            return 'integrity';
        case 'origin':
            return 'origin';
        case 'writefailed':
            return 'storage';
        case 'toolarge':
            return 'toolarge';
        default:
            return 'unknown';
    }
};

/**
 * Whether the cost line (the data the video costs beyond the standard) is worth showing: the video is
 * larger than it would be in the standard by more than a tenth.
 *
 * @param verdict The verdict.
 * @returns Whether to show it.
 */
export const showCost = (verdict: Verdict): boolean =>
    verdict.estimatedbytes > 0 && verdict.size > verdict.estimatedbytes * 1.1;

/** Byte units, 1024-based as Moodle's display_size() counts them. */
const BYTE_UNITS = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte'] as const;

/**
 * A size for reading, in the page's language: "412 MB", "1.2 GB".
 *
 * @param bytes The size.
 * @param lang The BCP 47 language of the page.
 * @returns The text.
 */
export const formatBytes = (bytes: number, lang: string): string => {
    let value = Math.max(0, bytes);
    let unit = 0;
    while (value >= 1024 && unit < BYTE_UNITS.length - 1) {
        value /= 1024;
        unit++;
    }
    return new Intl.NumberFormat(lang, {
        style: 'unit',
        unit: BYTE_UNITS[unit],
        unitDisplay: 'short',
        maximumFractionDigits: unit >= 3 ? 1 : 0,
    }).format(value);
};

/**
 * A speed for reading, in megabits per second as connections are sold: "3.1 Mb/s".
 *
 * @param bytesPerSecond The speed.
 * @param lang The BCP 47 language of the page.
 * @returns The text.
 */
export const formatSpeed = (bytesPerSecond: number, lang: string): string =>
    new Intl.NumberFormat(lang, {
        style: 'unit',
        unit: 'megabit-per-second',
        unitDisplay: 'short',
        maximumFractionDigits: 1,
    }).format(Math.max(0, bytesPerSecond) * 8 / 1000000);

/**
 * A duration for reading, rounded: "25 minutes".
 *
 * @param seconds The duration.
 * @param lang The BCP 47 language of the page.
 * @returns The text.
 */
export const formatDuration = (seconds: number, lang: string): string => {
    const {value, unit} = roughDuration(seconds);
    return new Intl.NumberFormat(lang, {style: 'unit', unit, unitDisplay: 'long'}).format(value);
};

/**
 * A moment relative to now, rounded: "2 hours ago", "in 3 days".
 *
 * @param seconds The moment minus now, in seconds: negative in the past.
 * @param lang The BCP 47 language of the page.
 * @returns The text.
 */
export const formatRelative = (seconds: number, lang: string): string => {
    const {value, unit} = roughDuration(Math.abs(seconds));
    return new Intl.RelativeTimeFormat(lang, {numeric: 'auto'}).format(seconds < 0 ? -value : value, unit);
};

/**
 * When an upload was made, as a short date and time in the page's language: "30/11/2026, 11:58".
 *
 * @param timestamp Seconds since the epoch.
 * @param lang The BCP 47 language of the page.
 * @returns The text.
 */
export const uploadedAt = (timestamp: number, lang: string): string =>
    new Intl.DateTimeFormat(lang, {dateStyle: 'short', timeStyle: 'short'}).format(new Date(timestamp * 1000));

/**
 * A duration as a player shows it: "0:10", "12:05", "1:02:03".
 *
 * @param seconds The duration; rounded down to whole seconds.
 * @returns The text.
 */
export const clockDuration = (seconds: number): string => {
    const total = Math.max(0, Math.floor(Number.isFinite(seconds) ? seconds : 0));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const secs = String(total % 60).padStart(2, '0');
    return hours > 0 ? `${hours}:${String(minutes).padStart(2, '0')}:${secs}` : `${minutes}:${secs}`;
};

/**
 * The ready uploads whose file name another ready upload shares, compared without case.
 *
 * A video converted in the browser twice gets a new content hash each time, so the server cannot tell the copies
 * apart; the name the person gave both is the sign the panel has.
 *
 * @param uploads The listed sessions, any state.
 * @returns The ids of the ready ones that share a name.
 */
export const readyUploadsSharingAName = (
    uploads: Array<{uploadid: number; state: string; filename: string}>
): Set<number> => {
    const byname = new Map<string, number[]>();
    for (const upload of uploads) {
        if (upload.state !== 'ready') {
            continue;
        }
        const key = upload.filename.toLocaleLowerCase();
        byname.set(key, [...(byname.get(key) ?? []), upload.uploadid]);
    }
    return new Set([...byname.values()].filter((ids) => ids.length > 1).flat());
};

/**
 * The integer percentage of a proportion, clamped to 0..100.
 *
 * @param done The part done.
 * @param total The whole.
 * @returns The percentage.
 */
export const percent = (done: number, total: number): number =>
    total > 0 ? Math.max(0, Math.min(100, Math.floor(done * 100 / total))) : 0;

/**
 * Whether a value is an upload session id: a positive integer. What arrives on the BroadcastChannel comes from
 * any page of the origin and is checked before it reaches a selector.
 *
 * @param value The value.
 * @returns Whether it is one.
 */
export const isUploadId = (value: unknown): value is number =>
    typeof value === 'number' && Number.isInteger(value) && value > 0;

/**
 * Whether a URL is on the site's own origin. The chunk URL comes from the server; a chunk carries the session key in
 * its query, so it is never posted anywhere else.
 *
 * @param url The URL, absolute or relative to base.
 * @param wwwroot The site's root URL (M.cfg.wwwroot).
 * @param base The page's URL, for a relative one.
 * @returns Whether both have the same origin.
 */
export const sameOrigin = (url: string, wwwroot: string, base: string): boolean => {
    try {
        return new URL(url, base).origin === new URL(wwwroot).origin;
    } catch {
        return false;
    }
};

/**
 * The address of the HandBrake presets: one row's preset when the verdict names its closest row, else every row's.
 *
 * @param base The presets page (videopresets.php).
 * @param row The row's name, or an empty string.
 * @returns The address.
 */
export const presetLink = (base: string, row: string): string =>
    row === '' ? base : `${base}${base.includes('?') ? '&' : '?'}row=${encodeURIComponent(row)}`;

/** An accepted-format row as the page carries it (\mod_interactivevideo\local\video\upload_page::client_rows()). */
export interface StandardRow {
    /** The row's place in the rule set: what a verdict's rowindex names. */
    index: number;
    /** The name as stored, for the HandBrake preset's address. */
    name: string;
    /** The name for reading. */
    label: string;
    maxlongside: number;
    maxshortside: number;
    maxfps: number;
    /** Video plus audio, in kbps. */
    maxbitrate: number;
    maxaudiochannels: number;
    containers: string[];
    videocodecs: string[];
    audiocodecs: string[];
    /** The H.264 profiles the row accepts (rule_set::PROFILES tokens): baseline, main, high. */
    videoprofiles: string[];
}

/**
 * The rules a conversion in the browser can bring a file within: everything the encoder chooses. The duration and
 * an unreadable file are never among them, and resolution and frame rate only ever go down.
 */
export const CONVERTIBLE_RULES: readonly string[] = [
    'audiochannels', 'audiocodec', 'bitrate', 'container', 'framerate', 'indexfirst', 'resolution', 'videocodec',
    'videoformat',
];

/** How far above a row's frame rate a file may be and still pass; \mod_interactivevideo\local\video\evaluator::FPS_TOLERANCE. */
export const FPS_TOLERANCE = 0.01;

/** Seconds between keyframes; \mod_interactivevideo\local\video\handbrake_preset::KEYFRAME_SECONDS. */
export const KEYFRAME_SECONDS = 4;

/** Audio kbps for stereo; handbrake_preset::AUDIO_KBPS_STEREO. */
export const AUDIO_KBPS_STEREO = 96;

/** Audio kbps for mono; handbrake_preset::AUDIO_KBPS_MONO. */
export const AUDIO_KBPS_MONO = 64;

/** The lowest video bitrate a target is given, in kbps; handbrake_preset::MIN_VIDEO_KBPS. */
export const MIN_VIDEO_KBPS = 300;

/** The output's audio sample rate, as the HandBrake presets set it. */
export const AUDIO_SAMPLE_RATE = 48000;

/**
 * The rules a copy of the packets into an MP4 with its index first fixes on its own, without re-encoding: the container
 * and the index's place. Both are in {@link CONVERTIBLE_RULES}.
 */
export const REMUX_RULES: readonly string[] = ['container', 'indexfirst'];

/** The audio codecs a remuxed copy may carry, by the server's names: AAC-LC, or none (an empty name). */
export const REMUX_AUDIO_CODECS: readonly string[] = ['', 'aac-lc'];

/** The free space a remux needs, as a multiple of the file's size: the copy holds the same packets. */
export const REMUX_SPACE_MARGIN = 1.05;

/** The highest bitrate, in kbps, of an AAC-LC source track the conversion copies instead of encoding. */
export const AUDIO_COPY_MAX_KBPS = 160;

/** An H.264 profile the encoder may be asked for, by the row's token. */
export type AvcProfile = 'high' | 'main' | 'baseline';

/** The order the profiles are tried in: the best compression first. */
export const AVC_PROFILE_ORDER: readonly AvcProfile[] = ['high', 'main', 'baseline'];

/**
 * The profile_idc and constraint bytes of each profile's codec strings, in the order tried. Main sets constraint_set1
 * (decodable by a Main decoder); Baseline is tried plain, then as Constrained Baseline (constraint_set0 to 2), the two
 * spellings browsers' encoders accept. Measured on Chrome 133 for Android: avc1.4d401f and avc1.42001f supported at 720p30
 * where avc1.64001f was not.
 */
const AVC_PROFILE_BYTES: Record<AvcProfile, readonly string[]> = {
    high: ['6400'],
    main: ['4d40'],
    baseline: ['4200', '42e0'],
};

/** The share of a row's bitrate ceiling the first conversion aims for. */
export const FIRST_TRY_SHARE = 0.75;

/** The share the second, automatic try aims for when the first copy still fails the bitrate rule. */
export const SECOND_TRY_SHARE = 0.6;

/** The share of the source's own video bitrate the first try may not exceed: the source's rate itself. */
export const FIRST_TRY_SOURCE_SHARE = 1;

/** The share of the source's own video bitrate the second try may not exceed. */
export const SECOND_TRY_SOURCE_SHARE = 0.8;

/** The free space a conversion needs, as a multiple of its estimated output. */
export const SPACE_MARGIN = 1.2;

/** After this long the conversion's measured rate gives the time left, in milliseconds. */
export const RATE_AFTER_MS = 5000;

/** Above this duration, in seconds, a phone is told a computer converts better. */
export const LONG_ON_PHONE_SECONDS = 1200;

/**
 * The H.264 profiles a row accepts that the encoder may be asked for, in {@link AVC_PROFILE_ORDER}.
 *
 * @param row The row.
 * @returns The profiles; none when the row accepts none of the three.
 */
export const rowAvcProfiles = (row: StandardRow): AvcProfile[] =>
    AVC_PROFILE_ORDER.filter((profile) => row.videoprofiles.includes(profile));

/**
 * Whether the browser's output (H.264 in a profile the row accepts, AAC-LC, MP4) can fit a row at all.
 *
 * @param row The row.
 * @param hasAudio Whether the source has an audio track; without one the audio codecs do not matter.
 * @returns Whether it can.
 */
export const rowProducible = (row: StandardRow, hasAudio: boolean): boolean =>
    row.containers.includes('mp4')
    && row.videocodecs.includes('h264')
    && rowAvcProfiles(row).length > 0
    && (!hasAudio || row.audiocodecs.includes('aac-lc'));

/**
 * The codec strings to try for the profiles given, in their order: Mediabunny's own string for the size and bitrate
 * (buildVideoCodecString() in js/esm/vendor/mediabunny/src/codec.js, always High) with its level byte kept and its profile
 * and constraint bytes replaced.
 *
 * @param mediabunny Mediabunny's string, "avc1.64001f".
 * @param profiles The profiles, from {@link rowAvcProfiles}.
 * @returns The strings, lower case; none when Mediabunny's is not an H.264 string.
 */
export const avcCodecStrings = (mediabunny: string, profiles: AvcProfile[]): string[] => {
    const match = /^avc1\.[0-9a-f]{4}([0-9a-f]{2})$/i.exec(mediabunny);
    if (!match) {
        return [];
    }
    const level = match[1].toLowerCase();
    return profiles.flatMap((profile) => AVC_PROFILE_BYTES[profile].map((bytes) => `avc1.${bytes}${level}`));
};

/**
 * The first candidate the check accepts, trying them in order and stopping there.
 *
 * @param candidates What to try.
 * @param isSupported The check; a rejection counts as no.
 * @returns The candidate, or null when none is.
 */
export const firstSupported = async<T>(
    candidates: readonly T[],
    isSupported: (candidate: T) => Promise<boolean>,
): Promise<T | null> => {
    for (const candidate of candidates) {
        if (await isSupported(candidate).catch(() => false)) {
            return candidate;
        }
    }
    return null;
};

/**
 * The rows below the one selected that a device unable to encode it may still manage: reachable rows asking for no more
 * picture and no higher frame rate, the selected one excluded, the heaviest first (picture area times frame rate, then the
 * bitrate ceiling), so the search stops at the closest that works.
 *
 * @param reachable The rows the select offers, from {@link reachableRows}.
 * @param selected The row selected.
 * @returns The rows, in the order to try them.
 */
export const smallerRows = (reachable: StandardRow[], selected: StandardRow): StandardRow[] => {
    const load = (row: StandardRow): number => row.maxlongside * row.maxshortside * row.maxfps;
    return reachable
        .filter((row) => row.index !== selected.index
            && row.maxshortside <= selected.maxshortside
            && row.maxlongside <= selected.maxlongside
            && row.maxfps <= selected.maxfps)
        .sort((a, b) => load(b) - load(a) || b.maxbitrate - a.maxbitrate);
};

/**
 * Whether the source's audio is copied into the converted copy instead of encoded: it is AAC-LC, has no more channels
 * than the row allows, and its measured average bitrate (computePacketStats() in video_measure) is known and at most
 * {@link AUDIO_COPY_MAX_KBPS}. A browser without an AAC encoder (Firefox) can then still convert most phone recordings.
 *
 * @param measurement What the browser measured.
 * @param row The row aimed at.
 * @returns Whether to copy it.
 */
export const audioCopied = (measurement: Measurement, row: StandardRow): boolean =>
    measurement.audiocodec === 'aac-lc'
    && measurement.audiochannels >= 1
    && measurement.audiochannels <= row.maxaudiochannels
    && measurement.audiobitrate > 0
    && measurement.audiobitrate <= AUDIO_COPY_MAX_KBPS * 1000;

/**
 * Whether the Conversion set up what the plan asked of the audio: copied when the plan copies it, encoded otherwise.
 * Mediabunny transcodes a track it cannot copy without saying so, at a bitrate of its own choosing.
 *
 * @param planned Whether the plan copies the audio.
 * @param copied Whether the Conversion's audio track is a packet copy.
 * @returns Whether it is as planned.
 */
export const audioAsPlanned = (planned: boolean, copied: boolean): boolean => planned === copied;

/**
 * The rows the format select offers for a file: the verdict's closest row, and the rows that ask for no more
 * than the file has, so none would need the picture or the frame rate raised; only rows the browser's output can fit.
 *
 * @param measurement What the browser measured.
 * @param rows The accepted-format rows.
 * @param closest The verdict's rowindex.
 * @returns The rows, in the rule set's order.
 */
export const reachableRows = (measurement: Measurement, rows: StandardRow[], closest: number): StandardRow[] => {
    const short = Math.min(measurement.displaywidth, measurement.displayheight);
    const hasAudio = measurement.audiocodec !== '';
    return rows.filter((row) => rowProducible(row, hasAudio)
        && (row.index === closest
            || (row.maxshortside <= short && row.maxfps <= measurement.fps * (1 + FPS_TOLERANCE))));
};

/**
 * The row the select starts on: the verdict's closest when it is offered, else the first offered.
 *
 * @param reachable What {@link reachableRows} gave.
 * @param closest The verdict's rowindex.
 * @returns The row, or null when none is offered.
 */
export const defaultRow = (reachable: StandardRow[], closest: number): StandardRow | null =>
    reachable.find((row) => row.index === closest) ?? reachable[0] ?? null;

/**
 * The frame rate divisor: the smallest whole k that brings the source within the row, so 50 becomes 25, never 30, and
 * 60 becomes 30. Within the evaluator's tolerance, as a file of 29.97 or 30.2 meets 30.
 *
 * @param sourceFps The source's frame rate; 0 when unknown.
 * @param maxFps The row's maximum.
 * @returns k, at least 1.
 */
export const frameRateDivisor = (sourceFps: number, maxFps: number): number => {
    if (sourceFps <= 0 || maxFps <= 0) {
        return 1;
    }
    return Math.max(1, Math.ceil(sourceFps / (maxFps * (1 + FPS_TOLERANCE)) - 1e-9));
};

/**
 * A dimension rounded down to an even number, as 4:2:0 encoders need, never below 2.
 *
 * @param value The dimension.
 * @returns The even dimension.
 */
export const evenDown = (value: number): number => Math.max(2, 2 * Math.floor(value / 2));

/**
 * The output's displayed size: the source scaled down, never up, until its long side is within the row's long side and
 * its short side within the row's short side, keeping its shape; both even.
 *
 * @param width The source's displayed width.
 * @param height The source's displayed height.
 * @param maxLong The row's maximum long side.
 * @param maxShort The row's maximum short side.
 * @returns The width and height.
 */
export const scaledSize = (
    width: number,
    height: number,
    maxLong: number,
    maxShort: number,
): {width: number; height: number} => {
    const long = Math.max(width, height);
    const short = Math.min(width, height);
    const factor = Math.min(1, long > 0 ? maxLong / long : 1, short > 0 ? maxShort / short : 1);
    return {width: evenDown(width * factor), height: evenDown(height * factor)};
};

/** The audio of a conversion target. */
export interface AudioTarget {
    channels: number;
    kbps: number;
    /** The sample rate encoded to; 0 for a copy, which keeps the source's. */
    sampleRate: number;
    /** Whether the source's track is copied ({@link audioCopied}) rather than encoded. */
    copy: boolean;
}

/**
 * The output's audio: AAC at 48 kHz, stereo at 96 kbps, or mono at 64 kbps when the source or the row is mono.
 *
 * @param sourceChannels The source's channels; 0 without audio.
 * @param rowChannels The row's maximum.
 * @returns The audio, or null without an audio track.
 */
export const audioTarget = (sourceChannels: number, rowChannels: number): AudioTarget | null => {
    if (sourceChannels <= 0) {
        return null;
    }
    const channels = Math.max(1, Math.min(2, sourceChannels, rowChannels));
    return {channels, kbps: channels >= 2 ? AUDIO_KBPS_STEREO : AUDIO_KBPS_MONO, sampleRate: AUDIO_SAMPLE_RATE, copy: false};
};

/**
 * The video bitrate a try aims for: a share of the row's ceiling, which counts video and audio together, less the
 * audio, never below {@link MIN_VIDEO_KBPS}, and never above a share of the source's own video bitrate, that floor
 * included.
 *
 * The source cap holds when the frame is scaled down too: a smaller frame needs fewer bits for the same quality, so the
 * source's rate is an upper bound for the copy, never a target to reach. The floor keeps a row with little room from
 * asking for a starved picture; it never lifts a source already below it, whose copy would grow without looking better.
 *
 * @param maxBitrate The row's ceiling, in kbps.
 * @param audioKbps The audio's kbps; 0 without audio.
 * @param share {@link FIRST_TRY_SHARE} or {@link SECOND_TRY_SHARE}.
 * @param sourceKbps The source's video kbps; 0 or less when unknown, which leaves the target uncapped.
 * @returns kbps, at least 1.
 */
export const videoKbps = (maxBitrate: number, audioKbps: number, share: number, sourceKbps = 0): number => {
    const ceiling = Math.max(MIN_VIDEO_KBPS, maxBitrate * share - audioKbps);
    const capShare = share < FIRST_TRY_SHARE ? SECOND_TRY_SOURCE_SHARE : FIRST_TRY_SOURCE_SHARE;
    const target = sourceKbps > 0 ? Math.min(ceiling, sourceKbps * capShare) : ceiling;
    return Math.max(1, Math.floor(target));
};

/**
 * The source's video bitrate for the cap of {@link videoKbps}: its packets' average when the browser measured it, else
 * the whole file's rate less its audio, an upper bound of the video's own (the container's overhead counts in it).
 *
 * @param measurement What the browser measured.
 * @returns kbps; 0 when neither is known, which leaves the target uncapped.
 */
export const sourceVideoKbps = (measurement: Measurement): number => {
    if (measurement.videobitrate > 0) {
        return measurement.videobitrate / 1000;
    }
    if (measurement.size <= 0 || measurement.duration <= 0) {
        return 0;
    }
    return Math.max(0, measurement.size * 8 / measurement.duration / 1000 - Math.max(0, measurement.audiobitrate) / 1000);
};

/**
 * The converted copy's estimated size: the target bitrates over the duration.
 *
 * @param videoRate The video's kbps.
 * @param audioRate The audio's kbps; 0 without audio.
 * @param duration Seconds.
 * @returns Bytes.
 */
export const estimatedBytes = (videoRate: number, audioRate: number, duration: number): number =>
    Math.round((videoRate + audioRate) * 1000 / 8 * Math.max(0, duration));

/** What one conversion try aims for. */
export interface ConversionPlan {
    /** The row aimed at. */
    row: StandardRow;
    width: number;
    height: number;
    /**
     * The output frame rate, or null when the file's rate is unknown. Set even when k is 1: the track's frame rate is
     * the only rate WebCodecs' encoder is told, and without it Chromium's rate control assumes 30, so a 60 fps copy
     * comes out at about twice its bitrate target.
     */
    frameRate: number | null;
    /** The frame rate the output will have, for the packet bound: the source's, or the row's when unknown. */
    outputFps: number;
    videoKbps: number;
    audio: AudioTarget | null;
    keyFrameInterval: number;
    duration: number;
    estimatedBytes: number;
}

/**
 * Plan one try of a conversion of a file to a row: mirror of the HandBrake presets where they apply. The audio is copied
 * when {@link audioCopied} allows, at its measured bitrate, which the video's target then leaves room for.
 *
 * @param measurement What the browser measured.
 * @param row The row aimed at.
 * @param share The share of the row's ceiling.
 * @returns The plan.
 */
export const conversionPlan = (measurement: Measurement, row: StandardRow, share: number): ConversionPlan => {
    const size = scaledSize(measurement.displaywidth, measurement.displayheight, row.maxlongside, row.maxshortside);
    const k = frameRateDivisor(measurement.fps, row.maxfps);
    const audio: AudioTarget | null = audioCopied(measurement, row)
        ? {
            channels: measurement.audiochannels,
            kbps: Math.ceil(measurement.audiobitrate / 1000),
            sampleRate: 0,
            copy: true,
        }
        : audioTarget(measurement.audiocodec === '' ? 0 : measurement.audiochannels || 2, row.maxaudiochannels);
    const video = videoKbps(row.maxbitrate, audio?.kbps ?? 0, share, sourceVideoKbps(measurement));
    return {
        row,
        width: size.width,
        height: size.height,
        frameRate: measurement.fps > 0 ? measurement.fps / k : null,
        outputFps: measurement.fps > 0 ? measurement.fps / k : row.maxfps,
        videoKbps: video,
        audio,
        keyFrameInterval: KEYFRAME_SECONDS,
        duration: measurement.duration,
        estimatedBytes: estimatedBytes(video, audio?.kbps ?? 0, measurement.duration),
    };
};

/**
 * Upper bounds of the packet counts, which the MP4 muxer's index-first mode needs to reserve the index's room before the
 * media: the frames, or the AAC frames of 1024 samples, over the duration, with five percent and 64 to spare.
 *
 * @param duration Seconds.
 * @param outputFps The output frame rate.
 * @param sampleRate The audio's sample rate.
 * @returns The video and audio bounds.
 */
export const packetBounds = (
    duration: number,
    outputFps: number,
    sampleRate = AUDIO_SAMPLE_RATE,
): {video: number; audio: number} => ({
    video: Math.ceil(Math.max(0, duration) * Math.max(1, outputFps) * 1.05) + 64,
    audio: Math.ceil(Math.max(0, duration) * sampleRate / 1024 * 1.05) + 64,
});

/**
 * Whether every rule a verdict holds against a file is one a conversion fixes.
 *
 * @param verdict The verdict.
 * @returns Whether it is.
 */
export const onlyConvertibleFailures = (verdict: Verdict): boolean =>
    violations(verdict).every((rule) => CONVERTIBLE_RULES.includes(rule));

/**
 * Whether the check stage offers to bring the file to the standard: the site allows it; the verdict is a warning or
 * a block every one of whose failures a conversion fixes, or a file over the size limit only, whose copy would fit under
 * it; and a row is offered. An unreadable file never is.
 *
 * @param enabled The site's browserconvert setting.
 * @param verdict The browser's verdict.
 * @param measurement What the browser measured.
 * @param rows The accepted-format rows.
 * @returns Whether to offer it.
 */
export const conversionOffered = (
    enabled: boolean,
    verdict: Verdict,
    measurement: Measurement,
    rows: StandardRow[],
): boolean => {
    if (!enabled || measurement.duration <= 0 || !onlyConvertibleFailures(verdict)) {
        return false;
    }
    const row = defaultRow(reachableRows(measurement, rows, verdict.rowindex), verdict.rowindex);
    if (!row) {
        return false;
    }
    if (verdict.outcome === 'warn' || verdict.outcome === 'block') {
        return true;
    }
    return verdict.outcome === 'reject' && verdict.reason === 'toolarge'
        && conversionPlan(measurement, row, FIRST_TRY_SHARE).estimatedBytes <= verdict.maxbytes;
};

/**
 * Whether the check stage offers to fix the file by copying its packets into an MP4 with the index first, instead of
 * re-encoding it: the conversion is offered at all; the verdict is a warning or a block whose every failure is in
 * {@link REMUX_RULES}; the video is H.264 and the audio AAC-LC or absent, so the copy needs neither an encoder nor any
 * rule a copy cannot fix (the verdict would name those, but the codecs are checked here as well); and the duration and
 * frame rate are known, which the index's reserved room is sized from ({@link packetBounds}).
 *
 * @param enabled The site's browserconvert setting.
 * @param verdict The browser's verdict.
 * @param measurement What the browser measured.
 * @param rows The accepted-format rows.
 * @returns Whether to offer the remux.
 */
export const remuxOffered = (
    enabled: boolean,
    verdict: Verdict,
    measurement: Measurement,
    rows: StandardRow[],
): boolean => {
    const failed = violations(verdict);
    return conversionOffered(enabled, verdict, measurement, rows)
        && (verdict.outcome === 'warn' || verdict.outcome === 'block')
        && failed.length > 0
        && failed.every((rule) => REMUX_RULES.includes(rule))
        && measurement.videocodec === 'h264'
        && REMUX_AUDIO_CODECS.includes(measurement.audiocodec)
        && measurement.fps > 0;
};

/**
 * Whether a remux set up in forced copy mode copies the whole source: the Conversion is valid and dropped no track.
 * Forced copy mode discards a track it cannot copy ('cannot_copy') and still calls the rest valid, so a video whose sound
 * cannot be copied would come out silent; any discarded track therefore fails the remux.
 *
 * @param valid The Conversion's isValid.
 * @param discarded The reasons of its discardedTracks.
 * @returns Whether to go on with the copy.
 */
export const remuxComplete = (valid: boolean, discarded: string[]): boolean => valid && discarded.length === 0;

/**
 * Whether a remuxed copy's server verdict still holds anything against it, so the re-encode is offered instead.
 *
 * @param verdict The copy's verdict.
 * @returns Whether it does.
 */
export const remuxStillFails = (verdict: Verdict): boolean => verdict.outcome !== 'pass' || violations(verdict).length > 0;

/**
 * Whether "Convert here" is the stage's main action: when the file cannot go as it is (a block, or over the limit), not
 * beside a warning the person may accept.
 *
 * @param verdict The browser's verdict.
 * @returns Whether it is.
 */
export const conversionPrimary = (verdict: Verdict): boolean => verdict.outcome !== 'warn';

/**
 * Whether a converted copy's verdict calls for the second, lower try: the bitrate rule still fails while on, or the copy
 * is still over the size limit.
 *
 * @param verdict The copy's verdict.
 * @returns Whether to try again.
 */
export const needsLowerTry = (verdict: Verdict): boolean =>
    (verdict.outcome === 'reject' && verdict.reason === 'toolarge')
    || verdict.rules.some((rule) => rule.rule === 'bitrate' && !rule.passed && rule.mode !== 'off');

/** Characters a file name loses when Moodle cleans it (PARAM_FILE), plus ; * and ?, which a storage name may not hold. */
const UNSAFE_CHARS = '&<>"`|\':;*?\\/';

/**
 * A name without control characters and {@link UNSAFE_CHARS}: what PARAM_FILE drops, and a little more.
 *
 * @param name The name.
 * @returns The cleaned name.
 */
export const cleanFileName = (name: string): string =>
    Array.from(name).filter((char) => {
        const code = char.charCodeAt(0);
        return code > 31 && code !== 127 && !UNSAFE_CHARS.includes(char);
    }).join('');

/**
 * A copy's name: the original's without its extension, cleaned, then the suffix, at most 255 characters.
 *
 * @param original The chosen file's name.
 * @param suffix What follows the base, the extension included.
 * @returns The name.
 */
const namedCopy = (original: string, suffix: string): string => {
    const dot = original.lastIndexOf('.');
    const base = cleanFileName(dot > 0 ? original.slice(0, dot) : original).trim() || 'video';
    // Cut by code point, as the server counts: a cut between a surrogate pair leaves a half the server strips.
    return Array.from(base).slice(0, Math.max(1, 255 - Array.from(suffix).length)).join('') + suffix;
};

/**
 * The converted copy's name: the original's without its extension, a dash and the row's name, as MP4. Cleaned as Moodle
 * cleans a file name, so the upload session's name is this same one and a resume finds the copy by it.
 *
 * @param original The chosen file's name.
 * @param rowName The row's name.
 * @returns The name, at most 255 characters.
 */
export const copyName = (original: string, rowName: string): string =>
    namedCopy(original, `-${cleanFileName(rowName).trim().replace(/\s+/g, '-')}.mp4`);

/**
 * The remuxed copy's name: the original's without its extension, as MP4, with no row, since the copy keeps the video's own
 * format. Cleaned as {@link copyName} cleans.
 *
 * @param original The chosen file's name.
 * @returns The name, at most 255 characters.
 */
export const remuxName = (original: string): string => namedCopy(original, '.mp4');

/**
 * The time left of a conversion from the rate it has kept so far, once it has run long enough to say.
 *
 * @param elapsedMs Milliseconds since the conversion started.
 * @param progress The share done, 0 to 1.
 * @returns Seconds, or null before {@link RATE_AFTER_MS} or any progress.
 */
export const conversionSecondsLeft = (elapsedMs: number, progress: number): number | null => {
    if (elapsedMs < RATE_AFTER_MS || progress <= 0) {
        return null;
    }
    return Math.max(0, Math.ceil(elapsedMs / 1000 * (1 - Math.min(1, progress)) / progress));
};

/**
 * Minutes and seconds of a position in the video, for "3 min 22 s of 8 min".
 *
 * @param seconds The position.
 * @returns Whole minutes and the seconds left over.
 */
export const minutesSeconds = (seconds: number): {min: number; sec: number} => {
    const total = Math.max(0, Math.floor(seconds));
    return {min: Math.floor(total / 60), sec: total % 60};
};

/**
 * How much smaller the copy is than the original, in whole percent.
 *
 * @param original The original's size.
 * @param converted The copy's size.
 * @returns 0 to 100.
 */
export const savedPercent = (original: number, converted: number): number =>
    original > 0 ? Math.max(0, Math.min(100, Math.round((1 - converted / original) * 100))) : 0;

/**
 * Whether the device's storage holds the copy with room to spare: {@link SPACE_MARGIN} times its estimate, or
 * {@link REMUX_SPACE_MARGIN} times the file's size for a remux.
 *
 * @param quota StorageManager.estimate()'s quota; undefined when unknown.
 * @param usage Its usage.
 * @param needed The copy's estimated size.
 * @param margin The multiple of it that must be free.
 * @returns Whether there is room; true when the browser does not say.
 */
export const enoughSpace = (
    quota: number | undefined,
    usage: number | undefined,
    needed: number,
    margin = SPACE_MARGIN,
): boolean =>
    quota === undefined || quota - (usage ?? 0) >= needed * margin;

/**
 * Whether the panel is on a phone: a touch screen whose shorter side is a phone's, in either orientation. A tablet and a
 * narrow desktop window are not.
 *
 * @param coarse Whether the main pointer is coarse.
 * @param screenWidth The screen's width in CSS pixels.
 * @param screenHeight Its height.
 * @returns Whether it is a phone.
 */
export const isPhoneLike = (coarse: boolean, screenWidth: number, screenHeight: number): boolean =>
    coarse && Math.min(screenWidth, screenHeight) < 600;

/**
 * Whether a stored copy is past the retention: older than the days an unfinished upload is kept.
 *
 * @param lastModified The copy's lastModified, in milliseconds.
 * @param now The time, in milliseconds.
 * @param days The retention, in days.
 * @returns Whether to delete it.
 */
export const copyExpired = (lastModified: number, now: number, days: number): boolean =>
    now - lastModified > Math.max(1, days) * 86400000;

/**
 * Whether a value read from the page is an accepted-format row.
 *
 * @param value The value.
 * @returns Whether it is one.
 */
const isStandardRow = (value: unknown): value is StandardRow => {
    if (typeof value !== 'object' || value === null) {
        return false;
    }
    const row = value as Record<string, unknown>;
    const numbers = ['index', 'maxlongside', 'maxshortside', 'maxfps', 'maxbitrate', 'maxaudiochannels'];
    const lists = ['containers', 'videocodecs', 'audiocodecs', 'videoprofiles'];
    return typeof row.name === 'string' && typeof row.label === 'string'
        && numbers.every((key) => typeof row[key] === 'number')
        && lists.every((key) => Array.isArray(row[key]));
};

/**
 * The accepted-format rows from the panel's data-rows attribute; nothing for a value that is not a list of rows.
 *
 * @param json The attribute.
 * @returns The rows that are well formed.
 */
export const parseRows = (json: string | undefined): StandardRow[] => {
    let value: unknown;
    try {
        value = JSON.parse(json ?? '[]');
    } catch {
        return [];
    }
    return Array.isArray(value) ? value.filter(isStandardRow) : [];
};
