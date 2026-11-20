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
 * Convert a chosen video to the standard in the browser, and keep the copy in the origin's private storage (P4 of
 * docs/video-upload-pipeline.md).
 *
 * The conversion is Mediabunny's, from the same bundle the measuring loads, on the main thread: the decoding and the
 * encoding run in the browser's WebCodecs, off the page's thread, and what is left here is the muxing. The output is an
 * MP4 with its index first, written as it is produced to a file in the Origin Private File System, never held in
 * memory: the muxer's 'reserve' mode leaves room for the index before the media and writes it there at the end, through
 * StreamTarget's positioned writes, which a FileSystemWritableFileStream accepts as they are. That mode needs an upper
 * bound of each track's packets, which a Conversion never sets, so the Output's two track adders are wrapped to add it.
 *
 * The copies live in one directory of their own and are named as the upload will name them, so an unfinished upload of
 * a copy finds it again by name and size after a reload. They are node-local to the person's browser by nature; the
 * server never knows of them, and nothing on it depends on them.
 *
 * @module     mod_interactivevideo/video_convert
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {copyExpired, enoughSpace, packetBounds, SPACE_MARGIN} from './upload_logic';
import type {ConversionPlan} from './upload_logic';
import {loadSubset} from './video_measure';
import type {Subset} from './video_measure';

/** The directory of the converted copies, under the origin's private storage root. */
export const COPY_DIRECTORY = 'mod_interactivevideo-converted';

/** Why converting here is not offered. */
export type Unavailable = 'noencoder' | 'nodecoder' | 'nostorage' | 'nospace';

/** Whether this browser can convert a file to a plan, and why not. */
export type Availability = {ok: true} | {ok: false; reason: Unavailable; needed: number};

/** The Output class's instances. */
type OutputInstance = InstanceType<Subset['Output']>;

/** A Conversion, as Conversion.init() resolves it; its constructor is private, so InstanceType cannot name it. */
type ConversionInstance = Awaited<ReturnType<Subset['Conversion']['init']>>;

/** A directory handle read as the async iterable it is; ES2022's DOM library declares no iterator for it. */
interface IterableDirectory {
    values(): AsyncIterable<FileSystemHandle>;
}

/**
 * Whether this browser can write a file of the private storage as a stream.
 *
 * @returns Whether it can.
 */
export const storageSupported = (): boolean =>
    typeof navigator.storage?.getDirectory === 'function'
    && typeof FileSystemFileHandle === 'function'
    && typeof FileSystemFileHandle.prototype.createWritable === 'function';

/**
 * The copies' directory, created when missing.
 *
 * @returns The directory.
 */
const copyDirectory = async(): Promise<FileSystemDirectoryHandle> =>
    (await navigator.storage.getDirectory()).getDirectoryHandle(COPY_DIRECTORY, {create: true});

/**
 * Every stored copy, as files.
 *
 * @returns The copies; none when the browser has no private storage or it cannot be read.
 */
export const storedCopies = async(): Promise<File[]> => {
    if (!storageSupported()) {
        return [];
    }
    const files: File[] = [];
    try {
        const directory = await copyDirectory();
        for await (const handle of (directory as unknown as IterableDirectory).values()) {
            if (handle.kind === 'file') {
                files.push(await (handle as FileSystemFileHandle).getFile());
            }
        }
    } catch {
        return [];
    }
    return files;
};

/**
 * Delete a stored copy; one already gone is not an error.
 *
 * @param name The copy's name.
 * @returns Nothing.
 */
export const deleteCopy = async(name: string): Promise<void> => {
    if (!storageSupported() || name === '') {
        return;
    }
    try {
        await (await copyDirectory()).removeEntry(name);
    } catch {
        // Gone already, or held by another tab's conversion: the retention deletes it later.
    }
};

/**
 * Delete the copies older than the retention of unfinished uploads, so a copy nobody uploaded does not stay for ever.
 *
 * @param days The retention, in days.
 * @param now The time, in milliseconds.
 * @returns Nothing.
 */
export const pruneCopies = async(days: number, now: number): Promise<void> => {
    for (const copy of await storedCopies()) {
        if (copyExpired(copy.lastModified, now, days)) {
            await deleteCopy(copy.name);
        }
    }
};

/**
 * Whether this browser can convert the file to the plan: the encoders, the decoders of the source's tracks, a writable
 * private storage, and the room for the copy.
 *
 * @param file The source.
 * @param plan The first try's plan.
 * @returns The availability.
 */
export const probeConversion = async(file: File, plan: ConversionPlan): Promise<Availability> => {
    const needed = Math.ceil(plan.estimatedBytes * SPACE_MARGIN);
    let mb: Subset;
    try {
        mb = await loadSubset();
    } catch {
        return {ok: false, reason: 'noencoder', needed};
    }
    const video = await mb.canEncodeVideo('avc', {
        width: plan.width,
        height: plan.height,
        quality: new mb.Quality({bitrate: plan.videoKbps * 1000}),
    }).catch(() => false);
    const audio = plan.audio === null || await mb.canEncodeAudio('aac', {
        numberOfChannels: plan.audio.channels,
        sampleRate: plan.audio.sampleRate,
        quality: new mb.Quality({bitrate: plan.audio.kbps * 1000}),
    }).catch(() => false);
    if (!video || !audio) {
        return {ok: false, reason: 'noencoder', needed};
    }
    if (!(await decodable(mb, file))) {
        return {ok: false, reason: 'nodecoder', needed};
    }
    if (!storageSupported()) {
        return {ok: false, reason: 'nostorage', needed};
    }
    const estimate: StorageEstimate = await navigator.storage.estimate().catch(() => ({}));
    if (!enoughSpace(estimate.quota, estimate.usage, plan.estimatedBytes)) {
        return {ok: false, reason: 'nospace', needed};
    }
    return {ok: true};
};

/**
 * Whether the browser decodes the source's primary video track and, when there is one, its primary audio track.
 *
 * @param mb The bundle.
 * @param file The source.
 * @returns Whether it does.
 */
const decodable = async(mb: Subset, file: File): Promise<boolean> => {
    const input = new mb.Input({formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(file)});
    try {
        const video = await input.getPrimaryVideoTrack();
        const audio = await input.getPrimaryAudioTrack();
        return video !== null && await video.canDecode() && (audio === null || await audio.canDecode());
    } catch {
        return false;
    } finally {
        input.dispose();
    }
};

/**
 * Give every track the Output gets an upper bound of its packets, which the index-first 'reserve' mode needs and a
 * Conversion never sets (vendor/mediabunny/src/isobmff/isobmff-muxer.js, the start of the muxer).
 *
 * @param output The Output, before the Conversion adds its tracks.
 * @param bounds The bounds, from {@link packetBounds}.
 */
const withPacketBounds = (output: OutputInstance, bounds: {video: number; audio: number}): void => {
    const addVideo = output.addVideoTrack.bind(output);
    const addAudio = output.addAudioTrack.bind(output);
    output.addVideoTrack = (...[source, metadata]: Parameters<OutputInstance['addVideoTrack']>) =>
        addVideo(source, {...(metadata ?? {}), maximumPacketCount: bounds.video});
    output.addAudioTrack = (...[source, metadata]: Parameters<OutputInstance['addAudioTrack']>) =>
        addAudio(source, {...(metadata ?? {}), maximumPacketCount: bounds.audio});
};

/** What a conversion tells its page. */
export interface ConversionEvents {
    /** The share done (0 to 1) and the seconds of the source read so far. */
    progress: (share: number, seconds: number) => void;
}

/**
 * One conversion of a file to one plan, into one stored copy.
 */
export class ConversionRun {
    private readonly file: File;
    private readonly plan: ConversionPlan;
    private readonly name: string;
    private readonly events: ConversionEvents;
    private conversion: ConversionInstance | null = null;
    private canceled = false;

    /**
     * @param file The source.
     * @param plan What to aim for.
     * @param name The copy's name ({@link copyName}).
     * @param events Where progress goes.
     */
    constructor(file: File, plan: ConversionPlan, name: string, events: ConversionEvents) {
        this.file = file;
        this.plan = plan;
        this.name = name;
        this.events = events;
    }

    /**
     * Convert. A failure or a cancellation deletes the copy.
     *
     * @returns The copy, or null when it was cancelled.
     * @throws Error When the conversion cannot be set up or fails.
     */
    async run(): Promise<File | null> {
        const mb = await loadSubset();
        const directory = await copyDirectory();
        const handle = await directory.getFileHandle(this.name, {create: true});
        const writable = await handle.createWritable();
        const input = new mb.Input({formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(this.file)});
        const plan = this.plan;
        let started = false;
        try {
            const output = new mb.Output({
                format: new mb.Mp4OutputFormat({fastStart: 'reserve'}),
                target: new mb.StreamTarget(writable, {chunked: true}),
            });
            withPacketBounds(output, packetBounds(plan.duration, plan.outputFps, plan.audio?.sampleRate));
            const conversion = await mb.Conversion.init({
                input,
                output,
                tracks: 'primary',
                showWarnings: false,
                video: {
                    codec: 'avc',
                    width: plan.width,
                    height: plan.height,
                    fit: 'contain',
                    frameRate: plan.frameRate ?? undefined,
                    keyFrameInterval: plan.keyFrameInterval,
                    quality: new mb.Quality({bitrate: plan.videoKbps * 1000, bitrateMode: 'variable'}),
                    forceTranscode: true,
                },
                audio: plan.audio === null ? {discard: true} : {
                    codec: 'aac',
                    numberOfChannels: plan.audio.channels,
                    sampleRate: plan.audio.sampleRate,
                    quality: new mb.Quality({bitrate: plan.audio.kbps * 1000}),
                    forceTranscode: true,
                },
            });
            if (!conversion.isValid) {
                throw new Error('The conversion cannot be set up in this browser.');
            }
            conversion.onProgress = (share: number, seconds: number) => this.events.progress(share, seconds);
            this.conversion = conversion;
            if (this.canceled) {
                throw new mb.ConversionCanceledError();
            }
            started = true;
            await conversion.execute();
        } catch (error) {
            if (!started) {
                // The output never took the stream over: close it here, or the empty file stays locked.
                await writable.abort().catch(() => null);
            }
            await deleteCopy(this.name);
            if (error instanceof mb.ConversionCanceledError || this.canceled) {
                return null;
            }
            throw error;
        } finally {
            this.conversion = null;
            input.dispose();
        }
        return handle.getFile();
    }

    /**
     * Stop the conversion; {@link run} then resolves with null.
     *
     * @returns Nothing.
     */
    async cancel(): Promise<void> {
        this.canceled = true;
        await this.conversion?.cancel().catch(() => null);
    }
}
