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
 * A TUS 1.0 client for Bunny Stream's direct upload, written for what Bunny was measured to do.
 *
 * The facts it follows (bunny-stream-video-hub design record, 12.1): the four signature headers go on every request,
 * HEAD included, or Bunny answers 400; `Location` is relative and is resolved against the endpoint; an upload resumes
 * by HEAD for its offset, with a fresh signature for the same video when the first one is near its end; HEAD answers
 * 404 once the expiry of the signature that created the upload has passed, and the upload then starts again with a
 * new POST for the same video; a PATCH at the wrong offset answers 409; the `title` metadata replaces the video's
 * title, so it is sent exactly as the server returned it, or not at all.
 *
 * The network is a parameter ({@see Send}) so that the whole sequence is tested without a browser.
 *
 * @module     mod_interactivevideo/bunny_tus
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** What local_bunnystream's start and resume services return. */
export interface Signed {
    guid: string;
    libraryid: number;
    signature: string;
    expires: number;
    endpoint: string;
    title: string;
}

/** One answer of the network, reduced to what the client reads. */
export interface Answer {
    status: number;
    header: (name: string) => string | null;
}

/**
 * Send one request.
 *
 * @param method The HTTP method.
 * @param url The absolute URL.
 * @param headers The headers.
 * @param body The body, for a PATCH.
 * @param progress Called with the bytes of the body sent so far.
 * @returns The answer; a rejection is a network failure.
 */
export type Send = (
    method: string,
    url: string,
    headers: Record<string, string>,
    body: Blob | null,
    progress: (sent: number) => void,
) => Promise<Answer>;

/** What the client tells the page. */
export interface TusEvents {
    /** Bytes the server holds, of the total. */
    progress(sent: number, total: number): void;
    /** The network failed; the next attempt is in waitMs. */
    offline(waitMs: number): void;
    /** The upload URL is known, to be kept for a later resume. */
    located(url: string): void;
    /** The signature ends soon or was refused as expired: return a new one for the same video. */
    resign(): Promise<Signed>;
}

/** The size of one PATCH: Bunny accepted 5 MiB chunks (12.1). */
export const CHUNK_BYTES = 5 * 1024 * 1024;

/** A signature closer than this to its expiry is renewed before the next request, in seconds. */
export const RESIGN_MARGIN = 120;

/** The protocol version every request names. */
const TUS_VERSION = '1.0.0';

/** Stop after this many refusals in a row that a new signature or a new offset did not cure. */
const MAX_REFUSALS = 3;

/** The error a refused upload ends with; `status` is Bunny's answer. */
export class TusError extends Error {
    readonly status: number;

    /**
     * @param status The HTTP status.
     * @param message What happened.
     */
    constructor(status: number, message: string) {
        super(message);
        this.status = status;
    }
}

/**
 * The headers every request carries: the signature and the protocol version.
 *
 * @param signed The current signature.
 * @returns The headers.
 */
export const signatureHeaders = (signed: Signed): Record<string, string> => ({
    'AuthorizationSignature': signed.signature,
    'AuthorizationExpire': String(signed.expires),
    'LibraryId': String(signed.libraryid),
    'VideoId': signed.guid,
    'Tus-Resumable': TUS_VERSION,
});

/**
 * The `Upload-Metadata` value: the title the server returned, base64 of its UTF-8 bytes, or nothing.
 *
 * @param title The title.
 * @returns The header value, or null to send none.
 */
export const metadataHeader = (title: string): string | null => {
    if (title === '') {
        return null;
    }
    let binary = '';
    new TextEncoder().encode(title).forEach((byte) => {
        binary += String.fromCharCode(byte);
    });
    return `title ${btoa(binary)}`;
};

/**
 * The upload URL from a `Location` header, relative or absolute, on the endpoint's origin only.
 *
 * @param location The header.
 * @param endpoint The TUS endpoint.
 * @returns The absolute URL, or null when there is none or it points elsewhere.
 */
export const resolveLocation = (location: string | null, endpoint: string): string | null => {
    if (!location) {
        return null;
    }
    try {
        const url = new URL(location, endpoint);
        return url.origin === new URL(endpoint).origin ? url.href : null;
    } catch {
        return null;
    }
};

/**
 * Whether a signature must be renewed before the next request.
 *
 * @param signed The signature.
 * @param now The time, in Unix seconds.
 * @returns True when it expires within {@see RESIGN_MARGIN}.
 */
export const needsResign = (signed: Signed, now: number): boolean => signed.expires - now < RESIGN_MARGIN;

/**
 * How long to wait before the next attempt after failures in a row: doubling from 2 s up to 60 s, with jitter.
 *
 * @param failures Failures so far, 1 for the first.
 * @param random A number in [0, 1).
 * @returns Milliseconds.
 */
export const retryDelay = (failures: number, random: number): number => {
    const base = Math.min(60000, 2000 * 2 ** Math.max(0, failures - 1));
    return Math.round(base / 2 + (base / 2) * random);
};

/**
 * Send a file to Bunny over TUS, resuming at the offset Bunny holds.
 */
export class TusUpload {
    private readonly file: File;
    private readonly send: Send;
    private readonly events: TusEvents;
    private readonly now: () => number;
    private readonly wait: (ms: number) => Promise<void>;
    private signed: Signed;
    private url: string | null;
    private aborted = false;

    /**
     * @param file The file.
     * @param signed The signature from start_upload or resume_upload.
     * @param url The upload URL of an earlier attempt, or null for a new upload.
     * @param events What the page is told.
     * @param send The network.
     * @param now The time in Unix seconds.
     * @param wait Wait before an attempt after a failure.
     */
    constructor(
        file: File,
        signed: Signed,
        url: string | null,
        events: TusEvents,
        send: Send,
        now: () => number = () => Math.floor(Date.now() / 1000),
        wait: (ms: number) => Promise<void> = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms)),
    ) {
        this.file = file;
        this.signed = signed;
        this.url = url;
        this.events = events;
        this.send = send;
        this.now = now;
        this.wait = wait;
    }

    /** Stop after the request in flight. */
    abort(): void {
        this.aborted = true;
    }

    /**
     * Upload until Bunny holds the whole file.
     *
     * @returns Resolves once the last byte is acknowledged.
     * @throws TusError When Bunny refuses for good, or the upload was aborted (status 0).
     */
    async run(): Promise<void> {
        let failures = 0;
        let refusals = 0;
        let offset: number | null = null;
        while (!this.aborted) {
            try {
                if (needsResign(this.signed, this.now())) {
                    this.signed = await this.events.resign();
                }
                if (this.url === null) {
                    await this.create();
                    offset = 0;
                } else if (offset === null) {
                    offset = await this.head();
                    if (offset === null) {
                        // The upload expired with its first signature: start again from zero for the same video.
                        this.url = null;
                        continue;
                    }
                }
                this.events.progress(offset, this.file.size);
                if (offset >= this.file.size) {
                    return;
                }
                const next = await this.patch(offset);
                if (next === null) {
                    // A 409: read the offset Bunny holds and go on from there.
                    offset = null;
                    refusals++;
                } else {
                    offset = next;
                    refusals = 0;
                }
                failures = 0;
            } catch (error) {
                if (error instanceof TusError) {
                    if (error.status === 400 && refusals < MAX_REFUSALS) {
                        // An expiry Bunny reads as past: sign again and repeat the step.
                        refusals++;
                        this.signed = await this.events.resign();
                        offset = null;
                        continue;
                    }
                    throw error;
                }
                failures++;
                offset = null;
                const delay = retryDelay(failures, Math.random());
                this.events.offline(delay);
                await this.wait(delay);
            }
            if (refusals > MAX_REFUSALS) {
                throw new TusError(409, 'offset');
            }
        }
        throw new TusError(0, 'aborted');
    }

    /** POST a new upload for the video and keep its URL. */
    private async create(): Promise<void> {
        const headers: Record<string, string> = {...signatureHeaders(this.signed), 'Upload-Length': String(this.file.size)};
        const metadata = metadataHeader(this.signed.title);
        if (metadata !== null) {
            headers['Upload-Metadata'] = metadata;
        }
        const answer = await this.send('POST', this.signed.endpoint, headers, null, () => undefined);
        if (answer.status !== 201) {
            throw new TusError(answer.status, 'create');
        }
        const url = resolveLocation(answer.header('Location'), this.signed.endpoint);
        if (url === null) {
            throw new TusError(answer.status, 'location');
        }
        this.url = url;
        this.events.located(url);
    }

    /**
     * The offset Bunny holds.
     *
     * @returns The offset, or null when the upload no longer exists (404).
     */
    private async head(): Promise<number | null> {
        const answer = await this.send('HEAD', this.url as string, signatureHeaders(this.signed), null, () => undefined);
        if (answer.status === 404) {
            return null;
        }
        const offset = Number(answer.header('Upload-Offset'));
        if (answer.status !== 200 || !Number.isInteger(offset) || offset < 0) {
            throw new TusError(answer.status, 'head');
        }
        return offset;
    }

    /**
     * Send one chunk from an offset.
     *
     * @param offset Where the chunk starts.
     * @returns The new offset, or null on a 409.
     */
    private async patch(offset: number): Promise<number | null> {
        const chunk = this.file.slice(offset, Math.min(this.file.size, offset + CHUNK_BYTES));
        const headers = {
            ...signatureHeaders(this.signed),
            'Upload-Offset': String(offset),
            'Content-Type': 'application/offset+octet-stream',
        };
        const answer = await this.send('PATCH', this.url as string, headers, chunk, (sent) => {
            this.events.progress(Math.min(this.file.size, offset + sent), this.file.size);
        });
        if (answer.status === 409) {
            return null;
        }
        if (answer.status === 404) {
            // Expired while sending: the next HEAD restarts it.
            return null;
        }
        const next = Number(answer.header('Upload-Offset'));
        if (answer.status !== 204 || !Number.isInteger(next) || next <= offset) {
            throw new TusError(answer.status, 'patch');
        }
        return next;
    }
}

/**
 * The browser's network, over XMLHttpRequest for the upload progress fetch does not report.
 *
 * @param method The HTTP method.
 * @param url The URL.
 * @param headers The headers.
 * @param body The body.
 * @param progress Upload progress.
 * @returns The answer.
 */
export const xhrSend: Send = (method, url, headers, body, progress) => new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open(method, url);
    Object.entries(headers).forEach(([name, value]) => xhr.setRequestHeader(name, value));
    xhr.upload.addEventListener('progress', (e) => progress(e.loaded));
    xhr.addEventListener('load', () => resolve({status: xhr.status, header: (name) => xhr.getResponseHeader(name)}));
    xhr.addEventListener('error', () => reject(new Error('network')));
    xhr.addEventListener('timeout', () => reject(new Error('timeout')));
    xhr.send(body);
});
