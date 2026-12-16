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
 * The upload panel when the site sends uploads to Bunny Stream (templates/bunny_upload_panel.mustache).
 *
 * The same five stages as the Moodle upload (video_upload.ts), with Bunny's transport: choose; check, which is the
 * browser's own measurement against local_bunnystream's limits (Bunny converts any format, so no format rules); upload,
 * over TUS (bunny_tus.ts) with pause, resume and the same-file banner after a closed page; processing, which polls
 * local_bunnystream's status service for Bunny's real percentage and its outcome; ready. The activity may be saved
 * from the moment Bunny holds the file: the panel then hands the form the video's link, and the conversion goes on
 * without the page.
 *
 * What a later visit needs to resume (the video, the upload URL, the file's name, size and date) is kept in this
 * browser's localStorage, per course; the signatures are not kept, and a resume asks the server for a new one.
 *
 * A second tab, when the template renders it, lists the videos of the site's library this course may use (ajax.php
 * list_bunnystream, searched and paged on the server). Choosing one hands the form its guid as an upload does; the
 * server decides again on save, and the preview's token is the player's own request.
 *
 * @module     mod_interactivevideo/bunny_upload
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {fetchOne} from '@moodle/lms/core/ajax';
import {TusError, TusUpload, resolveLocation, xhrSend} from './bunny_tus';
import type {Signed} from './bunny_tus';
import {PageGuard} from './upload_transport';
import {measure} from './video_measure';

declare const M: {
    util: {
        get_string: (key: string, component: string, param?: unknown) => string;
    };
    cfg: {
        wwwroot: string;
        sesskey: string;
        contextid: number;
    };
};

/** What the panel hands the form: the video's link and what the browser measured. */
export interface BunnyVideo {
    provider: 'bunnystream';
    /** The video's guid, for the form's bunnyupload field. */
    guid: string;
    /** The form's hidden fields the video fills: bunnyupload, with the guid. */
    fields: Record<string, string>;
    /** The player URL the activity stores. */
    embedurl: string;
    /** The title Bunny holds. */
    title: string;
    /** The file name. */
    filename: string;
    /** Seconds, as the browser measured them; 0 when unknown. */
    duration: number;
    /** Whether Bunny finished converting it. */
    playable: boolean;
}

/** How a caller sets up the panel. */
export interface BunnyPanelOptions {
    /** The element the template rendered. */
    root: HTMLElement;
    /** Bunny holds the video (again when it becomes playable): put it into the form. */
    onReady: (video: BunnyVideo) => void;
    /** Whether saving must wait, and why. */
    onBlocking?: (reason: string | null) => void;
    /** The video handed over before is gone (discarded or failed): take it out of the form. */
    onWithdrawn?: () => void;
}

/** A status answer of local_bunnystream_get_upload_status. */
interface Status {
    state: string;
    status: number;
    encodeprogress: number;
    playable: boolean;
    outcome: string;
    message: string;
    slow: boolean;
}

/** An unfinished upload this browser remembers. */
interface Pending {
    guid: string;
    libraryid: number;
    url: string | null;
    name: string;
    size: number;
    modified: number;
    duration: number;
    title: string;
    sent: number;
}

/** A video of the library page (bunnystream::library()). */
export interface LibraryItem {
    guid: string;
    title: string;
    status: number;
    outcome: string;
    length: number;
    thumbnail: string;
    granted: boolean;
    pickable: boolean;
}

/** A page of the library (ajax.php list_bunnystream). */
export interface LibraryPage {
    libraryid: string;
    collection: string;
    collections: {guid: string; name: string}[];
    /** Whether to offer the "Show hidden categories" switch; the companion decides per category. */
    canshowhidden: boolean;
    /** Whether hidden categories were listed. */
    showhidden: boolean;
    whole: boolean;
    page: number;
    perpage: number;
    totalitems: number;
    items: LibraryItem[];
}

/** The collection value that asks for the whole library (local_bunnystream's library::WHOLE). */
const WHOLE = 'all';

/** How long the search waits for the typing to stop, in milliseconds. */
const SEARCH_MS = 400;

type Stage = 'choose' | 'check' | 'transfer' | 'processing' | 'ready' | 'message';
type Tone = 'neutral' | 'info' | 'brand' | 'warning' | 'success' | 'danger';

/** How often the conversion is polled, in milliseconds. */
const POLL_MS = 4000;

/** Bunny's player host; local_bunnystream recognises this form as the configured library's. */
const EMBED_BASE = 'https://player.mediadelivery.net/embed/';

/**
 * A string of the plugin.
 *
 * @param key The string id.
 * @param param Its value.
 * @returns The text.
 */
const str = (key: string, param?: unknown): string => M.util.get_string(key, 'mod_interactivevideo', param);

/**
 * Call a local_bunnystream service.
 *
 * @param name The name without the component.
 * @param args The arguments.
 * @returns The answer.
 */
const call = <T>(name: string, args: Record<string, unknown>): Promise<T> =>
    fetchOne<T>({methodname: 'local_bunnystream_' + name, args});

/**
 * A size for reading.
 *
 * @param bytes Bytes.
 * @returns Megabytes with one decimal, or gigabytes.
 */
const size = (bytes: number): string =>
    bytes >= 1024 ** 3 ? `${(bytes / 1024 ** 3).toFixed(1)} GB` : `${(bytes / 1024 ** 2).toFixed(1)} MB`;

/**
 * A duration for reading.
 *
 * @param seconds Seconds.
 * @returns h:mm:ss or m:ss.
 */
const clock = (seconds: number): string => {
    const s = Math.round(seconds);
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const rest = String(s % 60).padStart(2, '0');
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${rest}` : `${m}:${rest}`;
};

/**
 * The message of an error a service threw.
 *
 * @param error The rejection.
 * @returns A sentence.
 */
const errorText = (error: unknown): string => {
    if (typeof error === 'object' && error !== null && 'message' in error) {
        return String((error as {message: unknown}).message);
    }
    return String(error);
};

/**
 * Ask for a page of the library, as the page's own context.
 *
 * @param search The search text.
 * @param collection The collection, '' for the default.
 * @param page The page.
 * @param showhidden Whether to ask for hidden categories too.
 * @param service Whether local_bunnystream provides Bunny Stream as a video source: its web service answers then,
 *     and ajax.php otherwise.
 * @returns The page.
 */
export const fetchLibrary = async(
    search: string,
    collection: string,
    page: number,
    showhidden = false,
    service = false,
): Promise<LibraryPage> => {
    if (service) {
        return call<LibraryPage>('list_library', {contextid: Number(M.cfg.contextid), search, collection, page, showhidden});
    }
    const body = new URLSearchParams({
        action: 'list_bunnystream',
        contextid: String(M.cfg.contextid),
        sesskey: M.cfg.sesskey,
        search,
        collection,
        page: String(page),
        showhidden: showhidden ? '1' : '0',
    });
    const response = await fetch(`${M.cfg.wwwroot}/mod/interactivevideo/ajax.php`, {
        method: 'POST',
        body,
        credentials: 'same-origin',
    });
    const data = await response.json();
    // Moodle answers a refusal with an error object.
    if (!data || typeof data !== 'object' || data.error || data.errorcode || !Array.isArray(data.items)) {
        throw new Error(String(data?.error ?? data?.errorcode ?? response.status));
    }
    return data as LibraryPage;
};

/**
 * The label of a library video's state.
 *
 * @param item The video.
 * @returns The tone and the text.
 */
export const itemState = (item: LibraryItem): [Tone, string] => {
    if (item.outcome === 'failed') {
        return ['danger', str('bunnylibrary_status_failed')];
    }
    if (!item.pickable) {
        return ['neutral', str('bunnylibrary_status_notuploaded')];
    }
    if (item.status === 4) {
        return ['success', str('bunnylibrary_status_ready')];
    }
    return ['info', str('bunnylibrary_status_processing')];
};

/**
 * The duration of a file the Mediabunny subset cannot read, from the browser's own media element.
 *
 * @param file The file.
 * @returns Seconds, or 0.
 */
const elementDuration = (file: File): Promise<number> => new Promise((resolve) => {
    const video = document.createElement('video');
    const url = URL.createObjectURL(file);
    const done = (value: number): void => {
        URL.revokeObjectURL(url);
        resolve(Number.isFinite(value) && value > 0 ? value : 0);
    };
    video.preload = 'metadata';
    video.addEventListener('loadedmetadata', () => done(video.duration));
    video.addEventListener('error', () => done(0));
    video.src = url;
});

/**
 * The panel of one page.
 */
export class BunnyPanel {
    private readonly root: HTMLElement;
    private readonly options: BunnyPanelOptions;
    private readonly contextid: number;
    private readonly maxbytes: number;
    private readonly maxduration: number;
    private readonly storekey: string;
    private readonly guard = new PageGuard();
    private stage: Stage = 'choose';
    private run: TusUpload | null = null;
    private current: Pending | null = null;
    private file: File | null = null;
    private timer = 0;
    private handed = false;
    private readonly library: HTMLElement | null;
    private librarySearch = '';
    private libraryCollection = '';
    private libraryPageNo = 1;
    private libraryShowHidden = false;
    private libraryLoaded = false;
    private libraryRequest = 0;
    private searchTimer = 0;

    /**
     * @param options The caller's options.
     */
    constructor(options: BunnyPanelOptions) {
        this.options = options;
        this.root = options.root;
        this.contextid = Number(this.root.dataset.contextid);
        this.maxbytes = Number(this.root.dataset.maxbytes) || 0;
        this.maxduration = Number(this.root.dataset.maxduration) || 0;
        // One browser can be shared: each user's unfinished upload is remembered apart.
        const courseid = Number(this.root.dataset.courseid);
        this.storekey = `mod_interactivevideo-bunny-${courseid}-${Number(this.root.dataset.userid)}`;
        this.library = this.root.querySelector('[data-tabpanel="library"]');
        this.wire();
        if (this.library) {
            this.wireLibrary();
        }
        this.showBanner();
    }

    /** Show the panel. */
    open(): void {
        this.region('panel').hidden = false;
        if (this.stage === 'choose') {
            this.show('choose', null);
        }
        this.region('panel').scrollIntoView({block: 'nearest'});
    }

    /** Back to an empty panel, after the caller removed the video. */
    reset(): void {
        this.stop();
        this.current = null;
        this.file = null;
        this.handed = false;
        this.root.querySelectorAll<HTMLButtonElement>('.interactivevideo-library-pick').forEach((button) => {
            button.setAttribute('aria-pressed', 'false');
        });
        this.show('choose', null);
        this.block(null);
    }

    /**
     * An element by its data-region.
     *
     * @param name The region.
     * @returns The element.
     */
    private region<T extends HTMLElement = HTMLElement>(name: string): T {
        return this.root.querySelector(`[data-region="${name}"]`) as T;
    }

    /**
     * A button by its data-action.
     *
     * @param name The action.
     * @returns The button.
     */
    private action(name: string): HTMLButtonElement {
        return this.root.querySelector(`[data-action="${name}"]`) as HTMLButtonElement;
    }

    /** Attach the listeners. */
    private wire(): void {
        const input = this.region<HTMLInputElement>('file');
        input.addEventListener('change', () => {
            const file = input.files?.[0];
            input.value = '';
            if (file) {
                this.chosen(file);
            }
        });
        this.action('pause').addEventListener('click', () => this.pause());
        this.action('resume').addEventListener('click', () => this.resume());
        this.action('discard').addEventListener('click', () => this.discard());
        this.action('restart').addEventListener('click', () => this.reset());
        this.root.addEventListener('click', (e) => {
            const target = (e.target as HTMLElement).closest('[data-action="bannerdiscard"]');
            if (target) {
                const pending = this.remembered();
                if (pending) {
                    this.current = pending;
                    this.discard();
                }
            }
        });
    }

    /** Attach the listeners of the tabs and of the library. */
    private wireLibrary(): void {
        this.root.querySelectorAll<HTMLButtonElement>('[data-action="tab"]').forEach((tab) => {
            tab.addEventListener('click', () => this.selectTab(tab.dataset.tab === 'library' ? 'library' : 'upload'));
        });
        const search = this.region<HTMLInputElement>('librarysearch');
        search.addEventListener('keydown', (e) => {
            // Enter in a field of the activity form would submit the form.
            if (e.key === 'Enter') {
                e.preventDefault();
                window.clearTimeout(this.searchTimer);
                this.searchFor(search.value);
            }
        });
        search.addEventListener('input', () => {
            window.clearTimeout(this.searchTimer);
            this.searchTimer = window.setTimeout(() => this.searchFor(search.value), SEARCH_MS);
        });
        const collection = this.region<HTMLSelectElement>('librarycollection');
        collection.addEventListener('change', () => {
            this.libraryCollection = collection.value;
            this.libraryPageNo = 1;
            this.loadLibrary();
        });
        const showhidden = this.region<HTMLInputElement>('libraryshowhidden');
        showhidden.addEventListener('change', () => {
            this.libraryShowHidden = showhidden.checked;
            this.libraryPageNo = 1;
            this.loadLibrary();
        });
        this.action('libraryprev').addEventListener('click', () => {
            this.libraryPageNo = Math.max(1, this.libraryPageNo - 1);
            this.loadLibrary();
        });
        this.action('librarynext').addEventListener('click', () => {
            this.libraryPageNo += 1;
            this.loadLibrary();
        });
    }

    /**
     * Show one tab.
     *
     * @param name upload or library.
     */
    private selectTab(name: 'upload' | 'library'): void {
        this.root.querySelectorAll<HTMLButtonElement>('[data-action="tab"]').forEach((tab) => {
            const on = tab.dataset.tab === name;
            tab.classList.toggle('active', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
        });
        this.root.querySelectorAll<HTMLElement>('[data-tabpanel]').forEach((panel) => {
            panel.hidden = panel.dataset.tabpanel !== name;
        });
        this.region('status').hidden = name === 'library' || this.region('status').textContent === '';
        if (name === 'library' && !this.libraryLoaded) {
            this.loadLibrary();
        }
    }

    /**
     * Search the library from its first page.
     *
     * @param text The search text.
     */
    private searchFor(text: string): void {
        if (text.trim() === this.librarySearch && this.libraryLoaded) {
            return;
        }
        this.librarySearch = text.trim();
        this.libraryPageNo = 1;
        this.loadLibrary();
    }

    /** Load the current page of the library; an answer overtaken by a later request is dropped. */
    private async loadLibrary(): Promise<void> {
        const request = ++this.libraryRequest;
        this.region('librarystate').textContent = str('bunnylibrary_loading');
        this.region('librarygrid').setAttribute('aria-busy', 'true');
        let page: LibraryPage;
        try {
            page = await fetchLibrary(
                this.librarySearch,
                this.libraryCollection,
                this.libraryPageNo,
                this.libraryShowHidden,
                this.root.dataset.libraryservice === '1',
            );
        } catch (error) {
            if (request === this.libraryRequest) {
                this.region('librarystate').textContent = str('bunnylibrary_error', errorText(error));
                this.region('librarygrid').removeAttribute('aria-busy');
            }
            return;
        }
        if (request !== this.libraryRequest) {
            return;
        }
        this.libraryLoaded = true;
        this.libraryCollection = page.collection;
        this.libraryPageNo = page.page;
        this.libraryShowHidden = page.canshowhidden && page.showhidden;
        this.renderLibrary(page);
    }

    /**
     * Draw a page of the library.
     *
     * @param page The page.
     */
    private renderLibrary(page: LibraryPage): void {
        const select = this.region<HTMLSelectElement>('librarycollection');
        select.replaceChildren();
        page.collections.forEach((one) => select.append(new Option(one.name, one.guid)));
        if (page.whole) {
            select.append(new Option(str('bunnylibrary_wholelibrary'), WHOLE));
        }
        select.value = page.collection;
        select.hidden = select.options.length < 2;
        // Offered only when the companion says a hidden category holds a collection this user may show.
        this.region('libraryshowhiddenrow').hidden = !page.canshowhidden;
        this.region<HTMLInputElement>('libraryshowhidden').checked = this.libraryShowHidden;

        const grid = this.region('librarygrid');
        grid.removeAttribute('aria-busy');
        grid.replaceChildren(...page.items.map((item) => this.libraryItem(page.libraryid, item)));
        const state = this.region('librarystate');
        if (page.items.length === 0) {
            state.textContent = str(this.librarySearch === '' ? 'bunnylibrary_empty' : 'bunnylibrary_nomatch');
        } else {
            state.textContent = '';
        }
        const pages = Math.max(1, Math.ceil(page.totalitems / Math.max(1, page.perpage)));
        this.region('librarypager').hidden = pages < 2;
        this.region('librarypage').textContent = str('bunnylibrary_page', {page: page.page, pages});
        this.action('libraryprev').disabled = page.page <= 1;
        this.action('librarynext').disabled = page.page >= pages;
    }

    /**
     * One video of the library, as a button that chooses it.
     *
     * @param libraryid The library.
     * @param item The video.
     * @returns The list item.
     */
    private libraryItem(libraryid: string, item: LibraryItem): HTMLLIElement {
        const li = document.createElement('li');
        li.className = 'interactivevideo-library-item';
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'interactivevideo-library-pick';
        button.disabled = !item.pickable;
        button.dataset.guid = item.guid;
        const title = item.title || str('bunnylibrary_untitled');

        const thumb = document.createElement('span');
        thumb.className = 'interactivevideo-library-thumb';
        // Only a signed address on Bunny's CDN, over https; Bunny refuses an image request without a referrer.
        if (/^https:\/\/[^/]+\//.test(item.thumbnail)) {
            const img = document.createElement('img');
            img.src = item.thumbnail;
            img.alt = '';
            img.loading = 'lazy';
            img.referrerPolicy = 'strict-origin-when-cross-origin';
            thumb.append(img);
        }
        const name = document.createElement('span');
        name.className = 'interactivevideo-library-name';
        name.textContent = title;
        const meta = document.createElement('span');
        meta.className = 'interactivevideo-library-meta';
        const [tone, label] = itemState(item);
        const status = document.createElement('span');
        status.className = `interactivevideo-upload-status interactivevideo-upload-status--${tone}`;
        status.textContent = label;
        meta.append(status);
        if (item.length > 0) {
            const length = document.createElement('span');
            length.textContent = clock(item.length);
            meta.append(length);
        }
        button.append(thumb, name, meta);
        button.addEventListener('click', () => this.pick(libraryid, item));
        li.append(button);
        return li;
    }

    /**
     * Hand a video of the library to the form, as an upload is handed.
     *
     * @param libraryid The library.
     * @param item The video.
     */
    private pick(libraryid: string, item: LibraryItem): void {
        if (this.run) {
            this.region('librarystate').textContent = str('bunnylibrary_busy');
            return;
        }
        // An upload still being followed would hand its own video over this one.
        window.clearTimeout(this.timer);
        this.timer = 0;
        this.handed = true;
        this.block(null);
        this.root.querySelectorAll<HTMLButtonElement>('.interactivevideo-library-pick').forEach((button) => {
            button.setAttribute('aria-pressed', button.dataset.guid === item.guid ? 'true' : 'false');
        });
        const title = item.title || str('bunnylibrary_untitled');
        this.region('librarystate').textContent = str('bunnylibrary_chosen', title);
        this.options.onReady({
            provider: 'bunnystream',
            guid: item.guid,
            fields: {bunnyupload: item.guid},
            embedurl: `${EMBED_BASE}${libraryid}/${item.guid}`,
            title,
            filename: title,
            duration: item.length,
            playable: item.status === 4,
        });
    }

    /**
     * Show a stage and the status label.
     *
     * @param stage The stage.
     * @param tone The label's tone, or null for none.
     * @param label The label.
     */
    private show(stage: Stage, tone: Tone | null, label = ''): void {
        this.stage = stage;
        this.root.querySelectorAll<HTMLElement>('[data-stage]').forEach((el) => {
            el.hidden = el.dataset.stage !== stage;
        });
        const status = this.region('status');
        status.hidden = tone === null;
        status.className = `interactivevideo-upload-status interactivevideo-upload-status--${tone ?? 'neutral'}`;
        status.textContent = label;
        // The upload's label belongs to the upload tab; it comes back with that tab.
        if (this.library && !this.library.hidden) {
            status.hidden = true;
        }
        this.region('panel').hidden = false;
    }

    /**
     * Tell the form whether saving must wait.
     *
     * @param reason A sentence, or null.
     */
    private block(reason: string | null): void {
        this.options.onBlocking?.(reason);
    }

    /**
     * Show a message with "choose another file".
     *
     * @param text The message.
     * @param tone The tone.
     * @param label The label.
     */
    private message(text: string, tone: Tone, label: string): void {
        this.region('message').textContent = text;
        this.show('message', tone, label);
    }

    /** Stop sending and polling. */
    private stop(): void {
        window.clearTimeout(this.timer);
        this.timer = 0;
        this.run?.abort();
        this.run = null;
        this.guard.release();
    }

    /**
     * The unfinished upload this browser remembers for the course.
     *
     * @returns It, or null.
     */
    private remembered(): Pending | null {
        try {
            const value = JSON.parse(window.localStorage.getItem(this.storekey) ?? 'null');
            return value && typeof value.guid === 'string' ? value as Pending : null;
        } catch {
            return null;
        }
    }

    /**
     * Remember an unfinished upload, or forget it.
     *
     * @param pending The upload, or null.
     */
    private remember(pending: Pending | null): void {
        try {
            if (pending) {
                window.localStorage.setItem(this.storekey, JSON.stringify(pending));
            } else {
                window.localStorage.removeItem(this.storekey);
            }
        } catch {
            // Private browsing: a resume after a closed page is not offered.
        }
        this.showBanner();
    }

    /** The incomplete-upload banner: asks for the same file. */
    private showBanner(): void {
        const banner = this.region('banner');
        const pending = this.remembered();
        banner.hidden = pending === null || this.stage === 'transfer';
        if (pending) {
            this.region('bannertext').textContent = str('bunnyupload_incomplete', {
                name: pending.name,
                done: size(pending.sent),
                total: size(pending.size),
            });
        }
    }

    /**
     * A file was chosen: refuse another one while an upload waits for its file, then check it.
     *
     * @param file The file.
     */
    private async chosen(file: File): Promise<void> {
        const pending = this.remembered();
        if (pending && (pending.name !== file.name || pending.size !== file.size || pending.modified !== file.lastModified)) {
            this.message(str('bunnyupload_notsame', pending.name), 'warning', str('bunnyupload_status_stopped'));
            return;
        }
        this.file = file;
        this.region('filename').textContent = file.name;
        this.region('checkline').textContent = str('bunnyupload_checking');
        this.show('check', 'info', str('bunnyupload_status_checking'));

        let duration = 0;
        const result = await measure(file);
        duration = result.ok ? result.measurement.duration : await elementDuration(file);
        this.region('filemeta').textContent = duration > 0 ? `${size(file.size)} · ${clock(duration)}` : size(file.size);

        if (this.maxbytes > 0 && file.size > this.maxbytes) {
            this.message(str('bunnyupload_toolarge', {size: size(file.size), max: size(this.maxbytes)}), 'danger',
                str('bunnyupload_status_refused'));
            return;
        }
        if (this.maxduration > 0 && duration > this.maxduration) {
            this.message(str('bunnyupload_toolong', {duration: clock(duration), max: clock(this.maxduration)}), 'danger',
                str('bunnyupload_status_refused'));
            return;
        }
        this.region('checkline').textContent = duration > 0 ? str('bunnyupload_checkok') : str('bunnyupload_checknoduration');
        await this.begin(file, pending, duration);
    }

    /**
     * Start or resume the upload of a checked file.
     *
     * @param file The file.
     * @param pending The remembered upload it continues, or null for a new one.
     * @param duration The measured duration.
     */
    private async begin(file: File, pending: Pending | null, duration: number): Promise<void> {
        let signed: Signed;
        try {
            if (pending) {
                signed = await call<Signed>('resume_upload', {guid: pending.guid});
            } else {
                const title = file.name.replace(/\.[^.]+$/, '') || file.name;
                signed = await call<Signed>('start_upload', {
                    contextid: this.contextid,
                    title,
                    filesize: file.size,
                    duration: Math.round(duration),
                });
            }
        } catch (error) {
            if (pending && (error as {errorcode?: string}).errorcode === 'uploadstate') {
                // Bunny already holds the file: what is left is the conversion.
                this.current = pending;
                this.remember(null);
                this.follow();
                return;
            }
            this.message(str('bunnyupload_error', errorText(error)), 'danger', str('bunnyupload_status_stopped'));
            return;
        }
        this.current = pending ?? {
            guid: signed.guid,
            libraryid: signed.libraryid,
            url: null,
            name: file.name,
            size: file.size,
            modified: file.lastModified,
            duration,
            title: signed.title,
            sent: 0,
        };
        this.current.duration = duration || this.current.duration;
        this.remember(this.current);
        this.send(file, signed);
    }

    /**
     * Run the TUS upload.
     *
     * @param file The file.
     * @param signed The signature.
     */
    private send(file: File, signed: Signed): void {
        const pending = this.current as Pending;
        this.region('transferline').textContent = '';
        this.region('offline').hidden = true;
        this.action('pause').hidden = false;
        this.action('resume').hidden = true;
        this.show('transfer', 'brand', str('bunnyupload_status_uploading'));
        this.block(str('bunnyupload_savewait'));
        this.guard.hold();
        let last = 0;
        // A remembered address is used only on the signed endpoint's origin, since the signature is sent to it.
        const run = new TusUpload(file, signed, resolveLocation(pending.url, signed.endpoint), {
            progress: (sent, total) => {
                this.region('offline').hidden = true;
                this.setBar(sent, total);
                this.region('transferline').textContent = str('bunnyupload_progress', {done: size(sent), total: size(total)});
                if (sent - last >= 5 * 1024 * 1024 || sent === total) {
                    last = sent;
                    pending.sent = sent;
                    this.remember(pending);
                }
            },
            offline: (wait) => {
                this.region('retryline').textContent = str('bunnyupload_offline', Math.ceil(wait / 1000));
                this.region('offline').hidden = false;
            },
            located: (url) => {
                pending.url = url;
                this.remember(pending);
            },
            resign: () => call<Signed>('resume_upload', {guid: pending.guid}),
        }, xhrSend);
        this.run = run;
        run.run().then(() => {
            if (this.run !== run) {
                return null;
            }
            this.run = null;
            this.guard.release();
            this.remember(null);
            this.follow();
            return null;
        }).catch((error) => {
            if (this.run !== run) {
                return;
            }
            this.run = null;
            this.guard.release();
            const status = error instanceof TusError ? error.status : 0;
            this.message(str('bunnyupload_error', String(status || errorText(error))), 'danger',
                str('bunnyupload_status_stopped'));
            this.block(null);
        });
    }

    /**
     * Draw the bar.
     *
     * @param done Bytes sent.
     * @param total Bytes in all.
     */
    private setBar(done: number, total: number): void {
        const pct = total > 0 ? Math.floor((done / total) * 100) : 0;
        this.region('bar').setAttribute('aria-valuenow', String(pct));
        this.region('fill').style.width = `${pct}%`;
        this.region('pct').textContent = `${pct}%`;
    }

    /** Pause: stop after the chunk in flight, keep the upload for a resume. */
    private pause(): void {
        this.run?.abort();
        this.run = null;
        this.guard.release();
        this.action('pause').hidden = true;
        this.action('resume').hidden = false;
        this.show('transfer', 'neutral', str('bunnyupload_status_paused'));
        this.block(str('bunnyupload_savewait'));
    }

    /** Resume a paused upload with a new signature. */
    private resume(): void {
        if (this.file && this.current) {
            this.begin(this.file, this.current, this.current.duration);
        }
    }

    /** Delete the upload in Bunny and forget it. */
    private async discard(): Promise<void> {
        const pending = this.current;
        this.stop();
        if (pending) {
            await call('discard_upload', {guid: pending.guid}).catch(() => null);
        }
        this.remember(null);
        if (this.handed) {
            this.options.onWithdrawn?.();
        }
        this.reset();
    }

    /** Poll the conversion until it ends; hand the video to the form once Bunny holds it. */
    private follow(): void {
        const pending = this.current as Pending;
        this.region('procline').textContent = str('bunnyupload_processingwait');
        this.region('procpct').hidden = true;
        this.show('processing', 'info', str('bunnyupload_status_processing'));
        const poll = async(): Promise<void> => {
            let status: Status;
            try {
                status = await call<Status>('get_upload_status', {guid: pending.guid});
            } catch (error) {
                this.message(str('bunnyupload_error', errorText(error)), 'danger', str('bunnyupload_status_stopped'));
                this.block(null);
                return;
            }
            if (status.state !== 'created' && status.outcome !== 'failed') {
                this.hand(pending, status.playable);
            }
            if (status.outcome === 'failed') {
                if (this.handed) {
                    this.options.onWithdrawn?.();
                    this.handed = false;
                }
                this.message(status.message, 'danger', str('bunnyupload_status_failed'));
                this.block(null);
                return;
            }
            if (status.outcome === 'ready' || status.outcome === 'readywitherrors') {
                const witherrors = status.outcome === 'readywitherrors';
                this.region('readylead').textContent = status.message;
                this.show('ready', witherrors ? 'warning' : 'success',
                    str(witherrors ? 'bunnyupload_status_readywitherrors' : 'bunnyupload_status_ready'));
                return;
            }
            this.region('procline').textContent = status.message;
            const pct = this.region('procpct');
            pct.hidden = status.encodeprogress <= 0;
            pct.textContent = `${status.encodeprogress}%`;
            this.region('procsave').hidden = !this.handed;
            this.show('processing', status.slow ? 'warning' : 'info',
                str(status.slow ? 'bunnyupload_status_slow' : 'bunnyupload_status_processing'));
            this.timer = window.setTimeout(poll, POLL_MS);
        };
        poll();
    }

    /**
     * Hand the video to the form: the first time Bunny holds it, and again when it becomes playable.
     *
     * @param pending The upload.
     * @param playable Whether Bunny finished converting it.
     */
    private hand(pending: Pending, playable: boolean): void {
        const first = !this.handed;
        if (!first && !playable) {
            return;
        }
        this.handed = true;
        this.block(null);
        this.options.onReady({
            provider: 'bunnystream',
            guid: pending.guid,
            fields: {bunnyupload: pending.guid},
            embedurl: `${EMBED_BASE}${pending.libraryid}/${pending.guid}`,
            title: pending.title,
            filename: pending.name,
            duration: pending.duration,
            playable,
        });
    }
}

/**
 * Set up the panel.
 *
 * @param options The caller's options.
 * @returns The panel.
 */
export const init = (options: BunnyPanelOptions): BunnyPanel => new BunnyPanel(options);
