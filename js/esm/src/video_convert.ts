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
 * Convert a chosen video to the standard in the browser, and keep the copy in the origin's private storage.
 *
 * The conversion is Mediabunny's, from the same bundle the measuring loads, on the main thread: the decoding and the
 * encoding run in the browser's WebCodecs, off the page's thread, and what is left here is the muxing. The output is an
 * MP4 with its index first, written as it is produced to a file in the Origin Private File System, never held in
 * memory: the muxer's 'reserve' mode leaves room for the index before the media and writes it there at the end, through
 * StreamTarget's positioned writes, which a FileSystemWritableFileStream accepts as they are. That mode needs an upper
 * bound of each track's packets, which a Conversion never sets, so the Output's two track adders are wrapped to add it.
 *
 * A file whose only faults are its container and the index's place is remuxed instead: the same Conversion in forced copy
 * mode (options.copy.mode 'forced', js/esm/vendor/mediabunny/src/conversion.js, where a track that would need a transcode
 * is discarded as 'cannot_copy' rather than transcoded), into the same store with the same index-first layout. It needs
 * no encoder and keeps every packet as it was.
 *
 * The source's embedded captions, which Mediabunny cannot read (a tx3g track), are read by ./captions and written into
 * the copy as WebVTT subtitle tracks on the same Output, in a re-encode and in a remux alike. Anything that goes wrong
 * there leaves the copy without them, and the run says so ({@link ConversionRun.captions}).
 *
 * The copies live in one directory of their own and are named as the upload will name them, so an unfinished upload of
 * a copy finds it again by name and size after a reload. They exist only in the person's browser; the server never
 * knows of them, and nothing on it depends on them.
 *
 * @module     mod_interactivevideo/video_convert
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {
    AUDIO_SAMPLE_RATE,
    audioAsPlanned,
    avcCodecStrings,
    copyExpired,
    enoughSpace,
    firstSupported,
    packetBounds,
    remuxComplete,
    REMUX_SPACE_MARGIN,
    rowAvcProfiles,
    SPACE_MARGIN,
} from './upload_logic';
import type {ConversionPlan} from './upload_logic';
import {blobReader} from './box_reader';
import {captionsOutcome, readEmbeddedCaptions, webVtt} from './captions';
import type {CaptionTrack, CaptionsOutcome, EmbeddedCaptions} from './captions';
import {loadSubset} from './video_measure';
import type {Subset} from './video_measure';

/** The directory of the converted copies, under the origin's private storage root. */
export const COPY_DIRECTORY = 'mod_interactivevideo-converted';

/** Why converting here is not offered. */
export type Unavailable = 'noencoder' | 'nodecoder' | 'nostorage' | 'nospace';

/**
 * Whether this browser can convert a file to a plan, and why not. When it can, the H.264 codec string the encoder accepted,
 * which the conversion is then given; null for a remux, which encodes nothing.
 */
export type Availability = {ok: true; codec: string | null} | {ok: false; reason: Unavailable; needed: number};

/**
 * What one run makes: a re-encode to a plan with the codec string its probe chose, or a remux, which copies the packets of
 * a file whose duration and frame rate size the index's reserved room.
 */
export type ConversionJob =
    | {kind: 'encode'; plan: ConversionPlan; codec: string}
    | {kind: 'remux'; duration: number; fps: number};

/** The Output class's instances. */
type OutputInstance = InstanceType<Subset['Output']>;

/** The Input class's instances. */
type InputInstance = InstanceType<Subset['Input']>;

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
 * Whether this browser can convert the file to the plan: an H.264 encoder in a profile the row accepts
 * ({@link encodableCodec}), an AAC encoder unless the audio is copied, the decoders of the source's tracks (the video's
 * only, when the audio is copied), a writable private storage, and the room for the copy.
 *
 * @param file The source.
 * @param plan The first try's plan.
 * @returns The availability, with the codec string the encoder accepted.
 */
export const probeConversion = async(file: File, plan: ConversionPlan): Promise<Availability> => {
    const needed = Math.ceil(plan.estimatedBytes * SPACE_MARGIN);
    let mb: Subset;
    try {
        mb = await loadSubset();
    } catch {
        return {ok: false, reason: 'noencoder', needed};
    }
    const codec = await encodableCodec(mb, plan);
    const audio = plan.audio === null || plan.audio.copy || await mb.canEncodeAudio('aac', {
        numberOfChannels: plan.audio.channels,
        sampleRate: plan.audio.sampleRate,
        quality: new mb.Quality({bitrate: plan.audio.kbps * 1000}),
    }).catch(() => false);
    if (codec === null || !audio) {
        return {ok: false, reason: 'noencoder', needed};
    }
    if (!(await decodable(mb, file, plan.audio !== null && !plan.audio.copy))) {
        return {ok: false, reason: 'nodecoder', needed};
    }
    if (!storageSupported()) {
        return {ok: false, reason: 'nostorage', needed};
    }
    const estimate: StorageEstimate = await navigator.storage.estimate().catch(() => ({}));
    if (!enoughSpace(estimate.quota, estimate.usage, plan.estimatedBytes)) {
        return {ok: false, reason: 'nospace', needed};
    }
    return {ok: true, codec};
};

/**
 * The first H.264 codec string this browser's encoder accepts for the plan, among the profiles its row allows, High, then
 * Main, then Baseline ({@link avcCodecStrings}): Mediabunny alone always asks for High, which some phones' encoders
 * refuse. The conversion is then given the same string, so the probe and the encode agree.
 *
 * @param mb The bundle.
 * @param plan The plan.
 * @returns The string, or null when no allowed profile is encodable.
 */
export const encodableCodec = async(mb: Subset, plan: ConversionPlan): Promise<string | null> => {
    const bitrate = plan.videoKbps * 1000;
    const high = mb.buildVideoCodecString('avc', plan.width, plan.height, bitrate, false);
    return firstSupported(avcCodecStrings(high, rowAvcProfiles(plan.row)), (codec) => mb.canEncodeVideo('avc', {
        width: plan.width,
        height: plan.height,
        frameRate: plan.outputFps,
        quality: new mb.Quality({bitrate}),
        fullCodecString: codec,
    }));
};

/**
 * Whether this browser can remux the file: a writable private storage and room for a copy of the file's size, with
 * {@link REMUX_SPACE_MARGIN} to spare. No encoder or decoder is involved.
 *
 * @param file The source.
 * @returns The availability.
 */
export const probeRemux = async(file: File): Promise<Availability> => {
    const needed = Math.ceil(file.size * REMUX_SPACE_MARGIN);
    if (!storageSupported()) {
        return {ok: false, reason: 'nostorage', needed};
    }
    const estimate: StorageEstimate = await navigator.storage.estimate().catch(() => ({}));
    if (!enoughSpace(estimate.quota, estimate.usage, file.size, REMUX_SPACE_MARGIN)) {
        return {ok: false, reason: 'nospace', needed};
    }
    return {ok: true, codec: null};
};

/**
 * Whether the browser decodes the source's primary video track and, when it is encoded again, its primary audio track.
 *
 * @param mb The bundle.
 * @param file The source.
 * @param withAudio Whether the audio is decoded too; a copied track is not.
 * @returns Whether it does.
 */
const decodable = async(mb: Subset, file: File, withAudio: boolean): Promise<boolean> => {
    const input = new mb.Input({formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(file)});
    try {
        const video = await input.getPrimaryVideoTrack();
        const audio = withAudio ? await input.getPrimaryAudioTrack() : null;
        return video !== null && await video.canDecode() && (audio === null || await audio.canDecode());
    } catch {
        return false;
    } finally {
        input.dispose();
    }
};

/** What the Output was given for its audio, as {@link withPacketBounds} saw it. */
interface AudioSeen {
    /** Whether the audio track the Conversion added is a copy of the source's packets; null before one is added. */
    copied: boolean | null;
}

/**
 * Give every track the Output gets an upper bound of its packets, which the index-first 'reserve' mode needs and a
 * Conversion never sets (IsobmffMuxer.start() in js/esm/vendor/mediabunny/src/isobmff/isobmff-muxer.js), and record
 * whether the audio track is a packet copy: Conversion adds a copied track with an EncodedAudioPacketSource and an encoded
 * one with an AudioSampleSource (_processAudioTrack() in conversion.js), and says nothing else about which it chose.
 *
 * @param mb The bundle.
 * @param output The Output, before the Conversion adds its tracks.
 * @param bounds The bounds, from {@link packetBounds}.
 * @returns What the audio turned out to be, filled in as the Conversion adds it.
 */
const withPacketBounds = (mb: Subset, output: OutputInstance, bounds: {video: number; audio: number}): AudioSeen => {
    const seen: AudioSeen = {copied: null};
    const addVideo = output.addVideoTrack.bind(output);
    const addAudio = output.addAudioTrack.bind(output);
    output.addVideoTrack = (...[source, metadata]: Parameters<OutputInstance['addVideoTrack']>) =>
        addVideo(source, {...(metadata ?? {}), maximumPacketCount: bounds.video});
    output.addAudioTrack = (...[source, metadata]: Parameters<OutputInstance['addAudioTrack']>) => {
        seen.copied = source instanceof mb.EncodedAudioPacketSource;
        return addAudio(source, {...(metadata ?? {}), maximumPacketCount: bounds.audio});
    };
    return seen;
};

/**
 * Add the caption tracks to the Output as WebVTT subtitle tracks, before the Conversion starts it, and feed each its cues
 * once it has started: the Conversion starts the Output itself, so its start is wrapped, as withPacketBounds() wraps the
 * track adders. Each track's packet bound is twice its cues and two, the most samples the muxer's WebVTT layout makes of
 * them (a cue sample and a gap sample each, ISO/IEC 14496-30).
 *
 * @param mb The bundle.
 * @param output The Output, with the Conversion's tracks added and not started.
 * @param tracks The caption tracks.
 * @returns How many tracks were added, and whether feeding any of them failed once the Output started.
 */
export const attachCaptions = (
    mb: Subset,
    output: OutputInstance,
    tracks: CaptionTrack[],
): {added: number; failed: () => boolean} => {
    const fed: {source: InstanceType<Subset['TextSubtitleSource']>; text: string}[] = [];
    for (const track of tracks) {
        try {
            const source = new mb.TextSubtitleSource('webvtt');
            output.addSubtitleTrack(source, {
                ...(track.language ? {languageCode: track.language} : {}),
                maximumPacketCount: 2 * track.cues.length + 2,
            });
            fed.push({source, text: webVtt(track.cues)});
        } catch {
            // Not added: the copy goes on without this track.
        }
    }
    let failed = false;
    if (fed.length > 0) {
        const start = output.start.bind(output);
        output.start = async() => {
            await start();
            for (const {source, text} of fed) {
                try {
                    await source.add(text);
                } catch {
                    failed = true;
                }
                source.close();
            }
        };
    }
    return {added: fed.length, failed: () => failed};
};

/** What a conversion tells its page. */
export interface ConversionEvents {
    /** The share done (0 to 1) and the seconds of the source read so far. */
    progress: (share: number, seconds: number) => void;
}

/**
 * One conversion of a file, a re-encode to a plan or a remux, into one stored copy.
 */
export class ConversionRun {
    private readonly file: File;
    private readonly job: ConversionJob;
    private readonly name: string;
    private readonly events: ConversionEvents;
    private conversion: ConversionInstance | null = null;
    private canceled = false;
    private captionsResult: CaptionsOutcome = 'none';

    /**
     * @param file The source.
     * @param job What to make.
     * @param name The copy's name ({@link copyName} or {@link remuxName}).
     * @param events Where progress goes.
     */
    constructor(file: File, job: ConversionJob, name: string, events: ConversionEvents) {
        this.file = file;
        this.job = job;
        this.name = name;
        this.events = events;
    }

    /**
     * What became of the source's embedded captions in the copy, once {@link run} has resolved with it.
     *
     * @returns The outcome.
     */
    get captions(): CaptionsOutcome {
        return this.captionsResult;
    }

    /**
     * Convert. A failure or a cancellation deletes the copy.
     *
     * @returns The copy, or null when it was cancelled.
     * @throws Error When the conversion cannot be set up or fails, a remux included that would drop or transcode a track.
     */
    async run(): Promise<File | null> {
        const mb = await loadSubset();
        const directory = await copyDirectory();
        const embedded: EmbeddedCaptions = await readEmbeddedCaptions(blobReader(this.file), this.file.size);
        let attached = {added: 0, failed: () => false};
        const handle = await directory.getFileHandle(this.name, {create: true});
        const writable = await handle.createWritable();
        const input = new mb.Input({formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(this.file)});
        let started = false;
        try {
            const output = new mb.Output({
                format: new mb.Mp4OutputFormat({fastStart: 'reserve'}),
                target: new mb.StreamTarget(writable, {chunked: true}),
            });
            const conversion = this.job.kind === 'remux'
                ? await this.initRemux(mb, input, output, this.job)
                : await this.initEncode(mb, input, output, this.job.plan, this.job.codec);
            attached = attachCaptions(mb, output, embedded.tracks);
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
        this.captionsResult = captionsOutcome(embedded, attached.failed() ? 0 : attached.added);
        return handle.getFile();
    }

    /**
     * Set up the re-encode to a plan: the video always encoded, with the codec string the probe chose; the audio encoded,
     * or copied when the plan says so, and then refused unless Mediabunny really copies it.
     *
     * @param mb The bundle.
     * @param input The source.
     * @param output The copy.
     * @param plan What to aim for.
     * @param codec The H.264 codec string from {@link encodableCodec}.
     * @returns The Conversion, ready to execute.
     * @throws Error When this browser cannot set it up, or would drop the audio or treat it otherwise than planned.
     */
    private async initEncode(
        mb: Subset,
        input: InputInstance,
        output: OutputInstance,
        plan: ConversionPlan,
        codec: string,
    ): Promise<ConversionInstance> {
        // A copied track keeps its sample rate, which the AAC packet bound is counted at.
        const audioRate = plan.audio?.copy
            ? (await input.getPrimaryAudioTrack())?.sampleRate ?? AUDIO_SAMPLE_RATE
            : plan.audio?.sampleRate;
        const seen = withPacketBounds(mb, output, packetBounds(plan.duration, plan.outputFps, audioRate));
        let audio: Parameters<Subset['Conversion']['init']>[0]['audio'] = {discard: true};
        if (plan.audio?.copy) {
            // No codec, quality, channels or rate: any of them would make Mediabunny transcode (conversion.js, ~1280).
            audio = {};
        } else if (plan.audio) {
            audio = {
                codec: 'aac',
                numberOfChannels: plan.audio.channels,
                sampleRate: plan.audio.sampleRate,
                quality: new mb.Quality({bitrate: plan.audio.kbps * 1000}),
                forceTranscode: true,
            };
        }
        const conversion = await mb.Conversion.init({
            input,
            output,
            tracks: 'primary',
            showWarnings: false,
            video: {
                codec: 'avc',
                fullCodecString: codec,
                width: plan.width,
                height: plan.height,
                fit: 'contain',
                frameRate: plan.frameRate ?? undefined,
                keyFrameInterval: plan.keyFrameInterval,
                quality: new mb.Quality({bitrate: plan.videoKbps * 1000, bitrateMode: 'variable'}),
                forceTranscode: true,
            },
            audio,
        });
        if (!conversion.isValid) {
            throw new Error('The conversion cannot be set up in this browser.');
        }
        // A track Mediabunny dropped (copied is still null) would leave the copy silent; one it chose to handle
        // otherwise than planned would break the bitrate the video was aimed at.
        if (plan.audio !== null && (seen.copied === null || !audioAsPlanned(plan.audio.copy, seen.copied))) {
            throw new Error('The audio would not be converted as planned.');
        }
        return conversion;
    }

    /**
     * Set up the remux: the primary tracks copied packet by packet, never transcoded. The audio's packet bound is counted
     * at its own sample rate, since a copy keeps it.
     *
     * @param mb The bundle.
     * @param input The source.
     * @param output The copy.
     * @param job The file's duration and frame rate.
     * @returns The Conversion, ready to execute.
     * @throws Error When a track cannot be copied as it is.
     */
    private async initRemux(
        mb: Subset,
        input: InputInstance,
        output: OutputInstance,
        job: {duration: number; fps: number},
    ): Promise<ConversionInstance> {
        const audio = await input.getPrimaryAudioTrack();
        withPacketBounds(mb, output, packetBounds(job.duration, job.fps, audio?.sampleRate ?? AUDIO_SAMPLE_RATE));
        const conversion = await mb.Conversion.init({
            input,
            output,
            tracks: 'primary',
            showWarnings: false,
            copy: {mode: 'forced'},
        });
        if (!remuxComplete(conversion.isValid, conversion.discardedTracks.map((track) => track.reason))) {
            throw new Error('The file cannot be remuxed without re-encoding.');
        }
        return conversion;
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
