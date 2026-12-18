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
 * Tests for the TUS client that sends a file to Bunny Stream (js/esm/src/bunny_tus.ts).
 *
 * A fake server answers as Bunny did in the measurements of the design record (section 12.1): a relative
 * Location, the signature on every request, HEAD for the offset, 404 once an upload outlived its first signature.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {TextEncoder as NodeTextEncoder} from 'util';
import {
    CHUNK_BYTES, CHUNK_TIMEOUT_MS, SHORT_TIMEOUT_MS, TusError, TusUpload, errorMessage, metadataHeader, needsResign,
    resolveLocation, retryDelay, signatureHeaders, xhrSend,
} from '../src/bunny_tus';
import type {Answer, Signed, TusEvents} from '../src/bunny_tus';

if (typeof globalThis.TextEncoder === 'undefined') {
    (globalThis as unknown as {TextEncoder: typeof NodeTextEncoder}).TextEncoder = NodeTextEncoder;
}

const ENDPOINT = 'https://video.bunnycdn.com/tusupload';

/**
 * A signature as the companion returns it.
 *
 * @param signature The signature value.
 * @param expires Its expiry.
 * @returns The signature.
 */
const signed = (signature = 'sig-1', expires = 10000): Signed => ({
    guid: '0000abcd-0000-4000-8000-000000000001',
    libraryid: 12345,
    signature,
    expires,
    endpoint: ENDPOINT,
    title: 'Lesson',
});

/** One request the fake server received. */
interface Seen {
    method: string;
    url: string;
    headers: Record<string, string>;
    size: number;
}

/**
 * An answer with headers.
 *
 * @param status The status.
 * @param headers The headers.
 * @returns The answer.
 */
const answer = (status: number, headers: Record<string, string> = {}): Answer => ({
    status,
    header: (name: string) => headers[name] ?? null,
});

/**
 * A fake TUS server holding one upload.
 *
 * @param script Answers to force, in order, before the server's own; null lets the server answer.
 * @returns The send function and what it saw.
 */
const server = (script: Array<Answer | Error | null> = []) => {
    const seen: Seen[] = [];
    let offset = 0;
    let exists = false;
    const send = async(method: string, url: string, headers: Record<string, string>, body: Blob | null,
        progress: (sent: number) => void): Promise<Answer> => {
        seen.push({method, url, headers, size: body ? body.size : 0});
        const forced = script.shift();
        if (forced instanceof Error) {
            throw forced;
        }
        if (forced) {
            return forced;
        }
        if (method === 'POST') {
            exists = true;
            offset = 0;
            return answer(201, {Location: '/tusupload/abc'});
        }
        if (!exists) {
            return answer(404);
        }
        if (method === 'HEAD') {
            return answer(200, {'Upload-Offset': String(offset)});
        }
        if (Number(headers['Upload-Offset']) !== offset) {
            return answer(409);
        }
        offset += body ? body.size : 0;
        progress(body ? body.size : 0);
        return answer(204, {'Upload-Offset': String(offset)});
    };
    return {seen, send};
};

/**
 * Events that record what the page is told.
 *
 * @param resigned The signatures resign() hands out, in order.
 * @returns The events and the record.
 */
const events = (resigned: Signed[] = []) => {
    const told = {located: [] as string[], offline: [] as number[], resigns: 0, progress: [] as number[]};
    const handlers: TusEvents = {
        progress: (sent) => {
            told.progress.push(sent);
        },
        offline: (ms) => {
            told.offline.push(ms);
        },
        located: (url) => {
            told.located.push(url);
        },
        resign: async() => {
            told.resigns++;
            return resigned.shift() ?? signed('sig-again', 20000);
        },
    };
    return {told, handlers};
};

/**
 * A file of a size.
 *
 * @param size Bytes.
 * @returns The file.
 */
const file = (size: number): File => new File([new Uint8Array(size)], 'lesson.mp4', {type: 'video/mp4'});

const now = () => 1000;
const wait = async() => undefined;

describe('the helpers', () => {
    it('signs every request with the four headers and the protocol version', () => {
        expect(signatureHeaders(signed())).toEqual({
            'AuthorizationSignature': 'sig-1',
            'AuthorizationExpire': '10000',
            'LibraryId': '12345',
            'VideoId': '0000abcd-0000-4000-8000-000000000001',
            'Tus-Resumable': '1.0.0',
        });
    });

    it('sends the exact title as base64 of its UTF-8 bytes, and none for an empty one', () => {
        expect(metadataHeader('Aula 1 – física')).toBe(`title ${Buffer.from('Aula 1 – física', 'utf8').toString('base64')}`);
        expect(metadataHeader('')).toBeNull();
    });

    it('resolves a relative Location on the endpoint and refuses another origin', () => {
        expect(resolveLocation('/tusupload/abc', ENDPOINT)).toBe('https://video.bunnycdn.com/tusupload/abc');
        expect(resolveLocation('https://video.bunnycdn.com/x', ENDPOINT)).toBe('https://video.bunnycdn.com/x');
        expect(resolveLocation('https://evil.example/x', ENDPOINT)).toBeNull();
        expect(resolveLocation(null, ENDPOINT)).toBeNull();
    });

    it('renews a signature close to its end, and waits longer after each failure up to a minute', () => {
        expect(needsResign(signed('s', 1100), 1000)).toBe(true);
        expect(needsResign(signed('s', 2000), 1000)).toBe(false);
        expect(retryDelay(1, 0)).toBe(1000);
        expect(retryDelay(2, 0.999)).toBeLessThanOrEqual(4000);
        expect(retryDelay(20, 1)).toBe(60000);
    });
});

describe('the upload', () => {
    it('creates the upload, keeps its relative URL and sends the file in chunks, signed every time', async() => {
        const fake = server();
        const {told, handlers} = events();
        const size = CHUNK_BYTES * 2 + 10;
        await new TusUpload(file(size), signed(), null, handlers, fake.send, now, wait).run();

        expect(fake.seen.map((r) => r.method)).toEqual(['POST', 'PATCH', 'PATCH', 'PATCH']);
        expect(fake.seen[0].url).toBe(ENDPOINT);
        expect(fake.seen[0].headers['Upload-Length']).toBe(String(size));
        expect(fake.seen[0].headers['Upload-Metadata']).toBe(metadataHeader('Lesson'));
        expect(told.located).toEqual(['https://video.bunnycdn.com/tusupload/abc']);
        expect(fake.seen.slice(1).map((r) => r.url)).toEqual(Array(3).fill('https://video.bunnycdn.com/tusupload/abc'));
        expect(fake.seen.slice(1).map((r) => r.size)).toEqual([CHUNK_BYTES, CHUNK_BYTES, 10]);
        fake.seen.forEach((r) => expect(r.headers.AuthorizationSignature).toBe('sig-1'));
        expect(told.progress[told.progress.length - 1]).toBe(size);
    });

    it('resumes from the offset a signed HEAD reads', async() => {
        const fake = server();
        const size = CHUNK_BYTES + 5;
        let upload: TusUpload | null = null;
        // A closed tab: the first chunk arrives, then nothing more is sent.
        const stopping: typeof fake.send = async(...args) => {
            const result = await fake.send(...args);
            if (args[0] === 'PATCH') {
                upload?.abort();
            }
            return result;
        };
        upload = new TusUpload(file(size), signed(), null, events().handlers, stopping, now, wait);
        await expect(upload.run()).rejects.toEqual(expect.objectContaining({status: 0}));

        fake.seen.length = 0;
        await new TusUpload(file(size), signed('sig-2'), 'https://video.bunnycdn.com/tusupload/abc',
            events().handlers, fake.send, now, wait).run();
        expect(fake.seen.map((r) => r.method)).toEqual(['HEAD', 'PATCH']);
        expect(fake.seen[0].headers.AuthorizationSignature).toBe('sig-2');
        expect(fake.seen[0].headers.VideoId).toBe('0000abcd-0000-4000-8000-000000000001');
        expect(fake.seen[1].headers['Upload-Offset']).toBe(String(CHUNK_BYTES));
        expect(fake.seen[1].size).toBe(5);
    });

    it('starts again with a POST when HEAD answers 404', async() => {
        const fake = server();
        const {told, handlers} = events();
        await new TusUpload(file(10), signed(), 'https://video.bunnycdn.com/tusupload/old', handlers, fake.send, now, wait)
            .run();
        expect(fake.seen.map((r) => r.method)).toEqual(['HEAD', 'POST', 'PATCH']);
        expect(told.located).toEqual(['https://video.bunnycdn.com/tusupload/abc']);
    });

    it('reads the offset again after a 409 and goes on from there', async() => {
        const fake = server([null, answer(409)]);
        await new TusUpload(file(10), signed(), null, events().handlers, fake.send, now, wait).run();
        expect(fake.seen.map((r) => r.method)).toEqual(['POST', 'PATCH', 'HEAD', 'PATCH']);
    });

    it('signs again when Bunny refuses the signature, and gives up after repeated refusals', async() => {
        const fake = server([null, answer(400)]);
        const {told, handlers} = events();
        await new TusUpload(file(10), signed(), null, handlers, fake.send, now, wait).run();
        expect(told.resigns).toBe(1);
        expect(fake.seen.slice(2).every((r) => r.headers.AuthorizationSignature === 'sig-again')).toBe(true);

        const refusing = server([answer(400), answer(400), answer(400), answer(400)]);
        await expect(new TusUpload(file(10), signed(), null, events().handlers, refusing.send, now, wait).run())
            .rejects.toEqual(expect.objectContaining({status: 400}));
    });

    it('renews a signature about to expire before the next request', async() => {
        const fake = server();
        const {told, handlers} = events([signed('fresh', 50000)]);
        await new TusUpload(file(10), signed('old', 1050), null, handlers, fake.send, now, wait).run();
        expect(told.resigns).toBe(1);
        expect(fake.seen.every((r) => r.headers.AuthorizationSignature === 'fresh')).toBe(true);
    });

    it('waits and retries after a network failure, telling the page it is offline', async() => {
        const fake = server([null, new Error('offline')]);
        const {told, handlers} = events();
        await new TusUpload(file(10), signed(), null, handlers, fake.send, now, wait).run();
        expect(told.offline).toHaveLength(1);
        expect(fake.seen.map((r) => r.method)).toEqual(['POST', 'PATCH', 'HEAD', 'PATCH']);
    });

    it('refuses a Location on another origin', async() => {
        const fake = server([answer(201, {Location: 'https://evil.example/x'})]);
        await expect(new TusUpload(file(10), signed(), null, events().handlers, fake.send, now, wait).run())
            .rejects.toBeInstanceOf(TusError);
        expect(fake.seen).toHaveLength(1);
    });

    it('ends with status 0 once aborted', async() => {
        const fake = server();
        const upload = new TusUpload(file(10), signed(), null, events().handlers, fake.send, now, wait);
        upload.abort();
        await expect(upload.run()).rejects.toEqual(expect.objectContaining({status: 0, aborted: true}));
        expect(fake.seen).toHaveLength(0);
    });
});

describe('a page that cannot sign again', () => {
    it('ends the upload with the refusal and its message instead of retrying, from either place that signs again', async() => {
        const waits: number[] = [];
        const counting = async(ms: number): Promise<void> => {
            waits.push(ms);
        };
        // A service refusal reaches the page as core/ajax's plain object, not an Error: its message is kept, and the
        // upload ends as a refusal, never as the pause an abort is.
        const refusing = (): TusEvents => ({...events().handlers, resign: () => Promise.reject({
            errorcode: 'uploadstate',
            message: 'The cut-off has passed',
        })});

        // Before the next request, the signature being about to expire.
        const early = server();
        const first = await new TusUpload(file(10), signed('old', 1050), null, refusing(), early.send, now, counting)
            .run().catch((error) => error);
        expect(first).toBeInstanceOf(TusError);
        expect(first).toEqual(expect.objectContaining({status: 0, aborted: false, message: 'The cut-off has passed'}));
        // The page's own rejection is kept as it came, for a page that reads its errorcode.
        expect(first.refusal).toEqual({errorcode: 'uploadstate', message: 'The cut-off has passed'});
        expect(early.seen).toHaveLength(0);

        // After Bunny read the signature as expired.
        const refused = server([answer(400)]);
        const second = await new TusUpload(file(10), signed(), null, refusing(), refused.send, now, counting)
            .run().catch((error) => error);
        expect(second).toEqual(expect.objectContaining({status: 0, aborted: false, message: 'The cut-off has passed'}));
        expect(refused.seen).toHaveLength(1);
        expect(waits).toEqual([]);

        // A TusError the page throws (an endpoint it does not trust) ends the upload as it is.
        const distrusting = (): TusEvents => ({...events().handlers, resign: () => Promise.reject(new TusError(0, 'endpoint'))});
        await expect(new TusUpload(file(10), signed('old', 1050), null, distrusting(), server().send, now, counting).run())
            .rejects.toEqual(expect.objectContaining({status: 0, aborted: false, message: 'endpoint'}));
        expect(waits).toEqual([]);

        // Control: a network failure of the request itself is still waited out and retried.
        const flaky = server([null, new Error('offline')]);
        await new TusUpload(file(10), signed(), null, events().handlers, flaky.send, now, counting).run();
        expect(waits).toHaveLength(1);
    });

    it('waits out a re-signature that never reached the site, from either place that signs again', async() => {
        const waits: number[] = [];
        const counting = async(ms: number): Promise<void> => {
            waits.push(ms);
        };
        // The page's call failed on the way, as core/ajax rejects a fetch that did not reach the site: once, then signed.
        const unreachable = (): {handlers: TusEvents; told: {resigns: number}} => {
            const told = {resigns: 0};
            const handlers: TusEvents = {...events().handlers, resign: () => {
                told.resigns++;
                if (told.resigns === 1) {
                    return Promise.reject(new TypeError('Failed to fetch'));
                }
                return Promise.resolve(signed('again', 50000));
            }};
            return {handlers, told};
        };

        // Before the next request, the signature being about to expire.
        const early = unreachable();
        const first = server();
        await new TusUpload(file(10), signed('old', 1050), null, early.handlers, first.send, now, counting).run();
        expect(early.told.resigns).toBe(2);
        expect(waits).toHaveLength(1);
        expect(first.seen.every((r) => r.headers.AuthorizationSignature === 'again')).toBe(true);

        // After Bunny read the signature as expired.
        const late = unreachable();
        const second = server([answer(400)]);
        await new TusUpload(file(10), signed(), null, late.handlers, second.send, now, counting).run();
        expect(late.told.resigns).toBe(2);
        expect(waits).toHaveLength(2);
        expect(second.seen.slice(1).every((r) => r.headers.AuthorizationSignature === 'again')).toBe(true);
    });

    it('gives every request of the browser a timeout, longer for a chunk', async() => {
        const timeouts: number[] = [];
        class FakeXhr {
            timeout = 0;
            upload = {addEventListener: (): void => undefined};
            private handlers: Record<string, () => void> = {};
            status = 204;
            open(): void {
                // Nothing to open.
            }
            setRequestHeader(): void {
                // Nor to sign.
            }
            addEventListener(name: string, handler: () => void): void {
                this.handlers[name] = handler;
            }
            getResponseHeader(): null {
                return null;
            }
            send(): void {
                timeouts.push(this.timeout);
                this.handlers.timeout();
            }
        }
        const original = globalThis.XMLHttpRequest;
        (globalThis as unknown as {XMLHttpRequest: unknown}).XMLHttpRequest = FakeXhr;
        try {
            await expect(xhrSend('PATCH', ENDPOINT, {}, new Blob(['x']), () => undefined)).rejects.toThrow('timeout');
            await expect(xhrSend('HEAD', ENDPOINT, {}, null, () => undefined)).rejects.toThrow('timeout');
        } finally {
            (globalThis as unknown as {XMLHttpRequest: unknown}).XMLHttpRequest = original;
        }
        expect(timeouts).toEqual([CHUNK_TIMEOUT_MS, SHORT_TIMEOUT_MS]);
    });
});

describe('errorMessage', () => {
    it('reads the message of a service refusal, an Error and anything else', () => {
        expect(errorMessage({errorcode: 'nopermissions', message: 'No permission'})).toBe('No permission');
        expect(errorMessage(new TusError(0, 'aborted', true))).toBe('aborted');
        expect(errorMessage('text')).toBe('text');
        expect(errorMessage(null)).toBe('null');
    });
});
