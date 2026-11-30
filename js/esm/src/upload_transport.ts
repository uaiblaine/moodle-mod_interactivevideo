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
 * The network side of the resumable video upload: the web services, the chunk route, one writer per session.
 *
 * The chunk route is a 5.3 router route (classes/route/controller/upload_controller.php); its URL and the
 * largest chunk come from start_upload or take_over_upload, never built here. The session key and the
 * chunk's SHA-256 travel in the query, because the router drops undeclared parameters and never parses the
 * body. A logged-out chunk is answered by a redirect to the login page, so every chunk is posted with
 * redirect: 'manual' and an opaque redirect read as a lost session.
 *
 * One writer: the Web Locks API lets one tab of a browser send a session's chunks; the others follow its
 * progress on a BroadcastChannel. Across browsers the server's lease decides.
 *
 * @module     mod_interactivevideo/upload_transport
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {fetchOne} from '@moodle/lms/core/ajax';
import config from '@moodle/lms/core/config';
import {
    adaptChunkSize,
    backoffDelay,
    chunkAction,
    fingerprintMaterial,
    fingerprintRanges,
    initialChunkSize,
    MAX_RESYNCS,
    nextChunk,
    sameOrigin,
    secondsLeft,
    shrunkChunkSize,
    smoothSpeed,
    toHex,
} from './upload_logic';
import type {ChunkAction, ChunkAnswer, Measurement, Verdict} from './upload_logic';

/** An upload session as every upload service returns it (video_upload_structures::session_fields()). */
export interface Session {
    uploadid: number;
    state: string;
    filename: string;
    filesize: number;
    receivedbytes: number;
    leaseheld: boolean;
    leaserenewed: number;
    leaseexpires: number;
    errorcode: string;
    needsack: boolean;
    timecreated: number;
    timemodified: number;
    expires: number;
}

/** A session with the writer's fields (start_upload, take_over_upload). */
export interface WriterSession extends Session {
    lease: string;
    chunkurl: string;
    maxchunkbytes: number;
    resumed?: boolean;
}

/** The draft a ready session stored the video in (upload_status, list_incomplete_uploads). */
export interface DraftFields {
    draftitemid: number;
    draftfileurl: string;
    /** When core purges the draft if no activity has used it, in seconds; 0 when not ready or gone. */
    draftexpires?: number;
    /** The ready video's duration in seconds, measured by the server; 0 when unknown. */
    videoduration?: number;
    /** The ready video's display size; 0 when unknown. */
    videowidth?: number;
    videoheight?: number;
}

/** Upload_status's answer. */
export interface StatusSession extends Session, DraftFields {
    /** While received or processing: queued, assembling, checking or storing; empty otherwise. */
    progressstage?: string;
    /** While assembling, the share of the file read, 0 to 100; -1 otherwise. */
    progresspercent?: number;
    hasverdict: boolean;
    verdict?: Verdict;
}

/** A list_incomplete_uploads entry. */
export interface ListedSession extends Session, DraftFields {
    fingerprint: string;
}

/** The component every service belongs to. */
const PREFIX = 'mod_interactivevideo_';

/**
 * Call one of the plugin's web services.
 *
 * @param name The service name without the component prefix.
 * @param args Its arguments.
 * @returns Its answer.
 */
const call = <T>(name: string, args: Record<string, unknown>): Promise<T> =>
    fetchOne<T>({methodname: PREFIX + name, args});

export const checkVideo = (courseid: number, measurement: Measurement): Promise<Verdict> => {
    // The service rejects keys it does not declare, and the source's video bitrate is the browser's own planning input.
    const {videobitrate: ignored, ...sent} = measurement;
    void ignored;
    return call<Verdict>('check_video', {courseid, ...sent});
};

/** The form the panel is in, recorded with the session for the notification's link. */
export interface UploadOrigin {
    /** The course module whose form it is; 0 for none. */
    cmid: number;
    /** The section a new activity is added to; -1 for none. */
    section: number;
}

export const startUpload = (
    courseid: number,
    file: File,
    fingerprint: string,
    converted = false,
    origin: UploadOrigin = {cmid: 0, section: -1},
): Promise<WriterSession> =>
    call<WriterSession>('start_upload', {
        courseid,
        filename: file.name,
        filesize: file.size,
        fingerprint,
        converted,
        cmid: origin.cmid,
        section: origin.section,
    });

export const uploadStatus = (uploadid: number, lease = ''): Promise<StatusSession> =>
    call<StatusSession>('upload_status', {uploadid, lease});

export const takeOverUpload = (uploadid: number): Promise<WriterSession> =>
    call<WriterSession>('take_over_upload', {uploadid});

export const discardUpload = (uploadid: number): Promise<Session> =>
    call<Session>('discard_upload', {uploadid});

export const listUploads = (courseid: number): Promise<{uploads: ListedSession[]}> =>
    call<{uploads: ListedSession[]}>('list_incomplete_uploads', {courseid, includeready: true});

export const acknowledgeUpload = (uploadid: number): Promise<{ackid: number}> =>
    call<{ackid: number}>('acknowledge_upload', {uploadid});

/**
 * The SHA-256 of some bytes, lower-case hex.
 *
 * @param data The bytes.
 * @returns The hex digest.
 */
export const sha256 = async(data: BufferSource): Promise<string> =>
    toHex(await crypto.subtle.digest('SHA-256', data));

/**
 * The file's fingerprint: the SHA-256 of its name, size, last modification and the SHA-256 of
 * its first and last megabyte. Reads two megabytes at most, whatever the size.
 *
 * @param file The file.
 * @returns The hex digest.
 */
export const fingerprint = async(file: File): Promise<string> => {
    const {head, tail} = fingerprintRanges(file.size);
    const headhex = await sha256(await file.slice(head.start, head.end).arrayBuffer());
    const tailhex = await sha256(await file.slice(tail.start, tail.end).arrayBuffer());
    const material = fingerprintMaterial(file.name, file.size, file.lastModified, headhex, tailhex);
    return sha256(new TextEncoder().encode(material));
};

/**
 * Post one chunk.
 *
 * @param chunkurl The session's chunk URL.
 * @param lease The writer's token.
 * @param start The first byte.
 * @param end The byte after the last.
 * @param bytes The chunk.
 * @param signal Aborts the request.
 * @returns What came back.
 */
export const postChunk = async(
    chunkurl: string,
    lease: string,
    start: number,
    end: number,
    bytes: ArrayBuffer,
    signal: AbortSignal,
): Promise<ChunkAnswer> => {
    if (!sameOrigin(chunkurl, config.wwwroot, window.location.href)) {
        // A status no server sends, which chunkAction() reads as fatal.
        return {status: -1, type: 'refused', body: {error: 'origin'}};
    }
    const url = new URL(chunkurl, window.location.href);
    url.searchParams.set('start', String(start));
    url.searchParams.set('end', String(end));
    url.searchParams.set('sha256', await sha256(bytes));
    url.searchParams.set('lease', lease);
    url.searchParams.set('sesskey', config.sesskey);
    try {
        const response = await fetch(url.toString(), {
            method: 'POST',
            body: bytes,
            headers: {'Content-Type': 'application/octet-stream'},
            credentials: 'same-origin',
            redirect: 'manual',
            cache: 'no-store',
            signal,
        });
        let body: Record<string, unknown> | null = null;
        if (response.type !== 'opaqueredirect') {
            body = await response.json().catch(() => null);
        }
        return {status: response.type === 'opaqueredirect' ? 0 : response.status, type: response.type, body};
    } catch {
        return {status: 0, type: 'error', body: null};
    }
};

/** The progress of a running upload, as the page and the other tabs see it. */
export interface Progress {
    uploadid: number;
    received: number;
    total: number;
    /** Smoothed, in bytes per second. */
    speed: number;
    secondsLeft: number | null;
    state: string;
}

/** What the run tells the page. */
export interface RunEvents {
    progress(progress: Progress): void;
    /** The last chunk failed; the next try is in waitMs. sinceMs is how long nothing has been written. */
    offline(waitMs: number, sinceMs: number, received: number): void;
    /** The session is past its last chunk: received, or a later state. */
    finished(state: string): void;
    /** The run stopped for a reason the page explains; body is the server's answer, when there was one. */
    stopped(action: ChunkAction, body: Record<string, unknown> | null): void;
}

/** The name the tabs of a browser share for one session's lock. */
export const lockName = (uploadid: number): string => `mod_interactivevideo-upload-${uploadid}`;

/** The channel the tabs share progress on. */
export const CHANNEL = 'mod_interactivevideo-upload';

/**
 * Whether another tab of this browser holds the session's lock.
 *
 * @param uploadid The session.
 * @returns True when it does; false when nobody does or the browser has no Web Locks.
 */
export const heldInAnotherTab = async(uploadid: number): Promise<boolean> => {
    if (!navigator.locks) {
        return false;
    }
    const state = await navigator.locks.query();
    return (state.held ?? []).some((lock) => lock.name === lockName(uploadid));
};

/**
 * A screen wake lock and the leave warning, held while the page does long work the person must not lose by closing the
 * tab or letting the screen sleep: an upload, or a conversion in the browser. The wake lock is asked again when
 * the tab comes back into view, since the browser releases it when the tab is hidden; a browser without one, or a
 * hidden tab, simply goes on without it.
 */
export class PageGuard {
    private wakelock: WakeLockSentinel | null = null;
    private held = false;
    private readonly beforeunload = (e: BeforeUnloadEvent): void => {
        e.preventDefault();
        e.returnValue = '';
    };
    private readonly visible = (): void => {
        if (document.visibilityState === 'visible') {
            this.request();
        }
    };

    /** Start holding. */
    hold(): void {
        if (this.held) {
            return;
        }
        this.held = true;
        window.addEventListener('beforeunload', this.beforeunload);
        document.addEventListener('visibilitychange', this.visible);
        this.request();
    }

    /** Stop holding. */
    release(): void {
        if (!this.held) {
            return;
        }
        this.held = false;
        window.removeEventListener('beforeunload', this.beforeunload);
        document.removeEventListener('visibilitychange', this.visible);
        this.wakelock?.release().catch(() => null);
        this.wakelock = null;
    }

    /**
     * Release a wake lock granted after the guard was released.
     *
     * @param sentinel The lock.
     */
    private static drop(sentinel: WakeLockSentinel): void {
        sentinel.release().catch(() => null);
    }

    /** Ask for the screen wake lock, once. */
    private request(): void {
        if (!('wakeLock' in navigator) || this.wakelock || !this.held) {
            return;
        }
        navigator.wakeLock.request('screen').then((sentinel) => {
            if (!this.held) {
                PageGuard.drop(sentinel);
                return sentinel;
            }
            this.wakelock = sentinel;
            sentinel.addEventListener('release', () => {
                this.wakelock = null;
            });
            return sentinel;
        }).catch(() => null);
    }
}

/**
 * One writer's run over one session: sends the chunks from the server's receivedbytes to the end.
 */
export class UploadRun {
    private session: WriterSession;
    private readonly file: File;
    private readonly events: RunEvents;
    private readonly controller = new AbortController();
    private channel: BroadcastChannel | null = null;
    private readonly guard = new PageGuard();
    private wakeup: (() => void) | null = null;
    private speed = 0;
    private lastwritten = Date.now();
    private stoppedflag = false;

    /**
     * @param file The file being uploaded.
     * @param session The session, with a lease granted to this page.
     * @param events Where progress goes.
     */
    constructor(file: File, session: WriterSession, events: RunEvents) {
        this.file = file;
        this.session = session;
        this.events = events;
    }

    /**
     * Run under the session's lock, holding a screen wake lock and the leave warning while it sends.
     *
     * @returns False when another tab of this browser holds the lock, so nothing was sent; true otherwise.
     */
    async start(): Promise<boolean> {
        if (!navigator.locks) {
            await this.guarded();
            return true;
        }
        return navigator.locks.request(lockName(this.session.uploadid), {ifAvailable: true}, async(lock) => {
            if (!lock) {
                return false;
            }
            await this.guarded();
            return true;
        });
    }

    /** Retry at once instead of waiting out the backoff. */
    retryNow(): void {
        this.wakeup?.();
    }

    /** Stop sending; the session stays on the server for a later resume. */
    abort(): void {
        this.stoppedflag = true;
        this.controller.abort();
        this.wakeup?.();
    }

    /**
     * The run with its page-level guards around it.
     *
     * @returns Nothing.
     */
    private async guarded(): Promise<void> {
        const online = () => this.wakeup?.();
        window.addEventListener('online', online);
        this.channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel(CHANNEL) : null;
        this.guard.hold();
        try {
            await this.loop();
        } finally {
            window.removeEventListener('online', online);
            this.guard.release();
            this.channel?.close();
            this.channel = null;
        }
    }

    /**
     * Wait for a delay, or less when the browser comes back online or the page asks to retry now.
     *
     * @param ms The delay.
     * @returns Nothing.
     */
    private wait(ms: number): Promise<void> {
        return new Promise((resolve) => {
            let timer = 0;
            const done = (): void => {
                window.clearTimeout(timer);
                this.wakeup = null;
                resolve();
            };
            timer = window.setTimeout(done, ms);
            this.wakeup = done;
        });
    }

    /**
     * Tell the page and the other tabs where the upload stands.
     *
     * @param state The session state.
     */
    private report(state: string): void {
        const progress: Progress = {
            uploadid: this.session.uploadid,
            received: this.session.receivedbytes,
            total: this.session.filesize,
            speed: this.speed,
            secondsLeft: secondsLeft(this.session.filesize - this.session.receivedbytes, this.speed),
            state,
        };
        this.events.progress(progress);
        this.channel?.postMessage(progress);
    }

    /**
     * Send until the server has the whole file or a reason to stop comes back.
     *
     * @returns Nothing.
     */
    private async loop(): Promise<void> {
        let max = this.session.maxchunkbytes;
        let size = initialChunkSize(max);
        let attempt = 0;
        // Answers since the last written chunk that changed the plan instead of writing: each waits like a retry, and
        // both are bounded, so a proxy that refuses every chunk does not get them back at once and for ever.
        let shrinks = 0;
        let resyncs = 0;
        this.lastwritten = Date.now();
        this.report(this.session.state);

        while (!this.stoppedflag) {
            const range = nextChunk(this.session.receivedbytes, this.session.filesize, size);
            if (!range) {
                this.events.finished(this.session.state);
                return;
            }
            const began = performance.now();
            const bytes = await this.file.slice(range.start, range.end).arrayBuffer();
            const answer = await postChunk(
                this.session.chunkurl,
                this.session.lease,
                range.start,
                range.end,
                bytes,
                this.controller.signal,
            );
            if (this.stoppedflag) {
                return;
            }
            const action = chunkAction(answer);
            const body = answer.body ?? {};

            if (action === 'written') {
                const elapsed = performance.now() - began;
                attempt = 0;
                shrinks = 0;
                resyncs = 0;
                this.lastwritten = Date.now();
                this.session.receivedbytes = Number(body.receivedbytes ?? range.end);
                this.session.state = String(body.state ?? 'uploading');
                if (elapsed > 0) {
                    this.speed = smoothSpeed(this.speed, (range.end - range.start) / (elapsed / 1000));
                }
                size = adaptChunkSize(range.end - range.start, elapsed, max);
                this.report(this.session.state);
                if (this.session.state !== 'uploading' && this.session.state !== 'created') {
                    this.events.finished(this.session.state);
                    return;
                }
                continue;
            }
            if (action === 'retry') {
                attempt++;
                const delay = backoffDelay(attempt, Math.random());
                this.events.offline(delay, Date.now() - this.lastwritten, this.session.receivedbytes);
                await this.wait(delay);
                continue;
            }
            if (action === 'shrink') {
                const next = shrunkChunkSize(range.end - range.start, body.maxchunkbytes);
                if (next === null) {
                    this.events.stopped('fatal', {error: 'toolarge'});
                    return;
                }
                max = next;
                size = Math.min(size, max);
                shrinks++;
                await this.wait(backoffDelay(shrinks, Math.random()));
                continue;
            }
            if (action === 'resync') {
                resyncs++;
                if (resyncs > MAX_RESYNCS) {
                    this.events.stopped('fatal', body);
                    return;
                }
                const told = Number(body.receivedbytes);
                if (Number.isFinite(told) && told >= 0) {
                    this.session.receivedbytes = told;
                }
                await this.wait(backoffDelay(resyncs, Math.random()));
                continue;
            }
            if (action === 'leaseexpired') {
                // The page's own lease ran out, after a long time offline: it takes over like any other writer,
                // which the server refuses if another writer holds a live lease meanwhile.
                try {
                    const taken = await takeOverUpload(this.session.uploadid);
                    this.session = {...this.session, ...taken};
                    max = taken.maxchunkbytes;
                    size = Math.min(size, max);
                    continue;
                } catch {
                    this.events.stopped('leaselost', body);
                    return;
                }
            }
            this.events.stopped(action, body);
            return;
        }
    }
}
