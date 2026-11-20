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
 * Kept apart from the page and the transport so js/esm/tests can cover them
 * (docs/video-upload-pipeline.md, section 4).
 *
 * @module     mod_interactivevideo/upload_logic
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** One mebibyte. */
export const MIB = 1048576;

/** The smallest chunk the browser plans: 1 MiB, the lower end of section 4.2's range. */
export const MIN_CHUNK = MIB;

/** How long one chunk should take to send, in milliseconds: far below any gateway timeout. */
export const TARGET_CHUNK_MS = 8000;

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
 * The text whose SHA-256 is the file's fingerprint (section 4.1): name, size, last modification, and the
 * SHA-256 of the head and of the tail, one per line.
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
 * The first chunk size: the server's maximum when it is small, else a quarter of it, never below the floor.
 *
 * @param serverMax The server's maxchunkbytes.
 * @returns Bytes.
 */
export const initialChunkSize = (serverMax: number): number =>
    Math.floor(Math.max(Math.min(MIN_CHUNK, serverMax), Math.min(serverMax, 4 * MIB)));

/**
 * How long to wait before retry number attempt (1 for the first), with full jitter.
 *
 * Exponential from {@link BACKOFF_BASE_MS}, capped at {@link BACKOFF_CAP_MS}; the wait is drawn between half
 * the step and the step, so many tabs that lost the same connection do not come back in step. There is no
 * last attempt: the page retries for as long as it is open (section 4.4).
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
 * Map a chunk answer to what the page does (section 4.7 lists the server's codes).
 *
 * A redirect is the login page: the account's session ended, or the concurrent-login limit ended it because
 * the user logged in elsewhere. A 5xx other than a JSON error, and a network failure, are retried for ever.
 *
 * @param answer The answer.
 * @returns The action.
 */
export const chunkAction = (answer: ChunkAnswer): ChunkAction => {
    if (answer.type === 'opaqueredirect' || (answer.status >= 300 && answer.status < 400)) {
        return 'loggedout';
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

/** The stages of the panel (section 4.4), plus where it rests before and after. */
export type Stage = 'choose' | 'check' | 'transfer' | 'processing' | 'ready' | 'message';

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
 * What a verdict lets the person do (section 3.2): go on, go on after the acknowledgement, or stop.
 *
 * @param verdict The verdict.
 * @returns The step.
 */
export const verdictStep = (verdict: Verdict): VerdictStep => {
    switch (verdict.outcome) {
        case 'pass':
            return 'go';
        case 'warn':
            return 'ack';
        case 'block':
            return verdict.canbypass ? 'ack' : 'stop';
        default:
            return 'stop';
    }
};

/** What the stage badge says once the verdict is in. */
export type VerdictBadgeState = 'notchecked' | 'instandard' | 'outside' | 'blocked' | 'notaccepted';

/**
 * The outcome the badge states after the check: in the standard, outside it (a warning, or a block the person's role
 * lets them go past), blocked, not accepted, or "not checked" when every rule is off.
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
            return verdict.canbypass ? {state: 'outside', tone: 'warning'} : {state: 'blocked', tone: 'danger'};
        default:
            return {state: 'notaccepted', tone: 'danger'};
    }
};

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
 * Whether the cost line of section 3.2 is worth showing: the video is larger than it would be in the
 * standard by more than a tenth.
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
