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
 * Measure a chosen video file in the browser, for mod_interactivevideo_check_video.
 *
 * The Mediabunny subset is imported only here, and only when a file has been chosen, so the form page never
 * downloads it otherwise. It reads the container's index, never the media, so even a large file is measured
 * quickly. What it cannot read it reports as unknown, and the server measures again after the upload.
 *
 * @module     mod_interactivevideo/video_measure
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {blobReader, indexFirst} from './box_reader';
import {countSubtitleTracks} from './captions';
import {
    audioCodecName,
    parseAvcCodecString,
    parseHevcCodecString,
    videoCodecName,
} from './upload_logic';
import type {Measurement, VideoFormat} from './upload_logic';

/** The bundle's exports. */
export type Subset = typeof import('./mediabunny_subset');

/** The specifier the import map serves js/esm/build/mediabunny/bundle.js under. */
const BUNDLE = '@moodle/lms/mod_interactivevideo/mediabunny/bundle';

let subset: Promise<Subset> | null = null;

/**
 * Load the bundle once; the conversion (video_convert) loads it through here too. The specifier is a variable so
 * neither tsc nor core's build resolves it: the bundle has no source file of that name, and the browser resolves it
 * through the import map.
 *
 * @returns The subset's exports.
 */
export const loadSubset = (): Promise<Subset> => {
    if (!subset) {
        const specifier: string = BUNDLE;
        subset = import(/* WebpackIgnore: true */ specifier) as Promise<Subset>;
        subset.catch(() => {
            subset = null;
        });
    }
    return subset;
};

/**
 * The result of measuring: the measurement, whether the browser decodes the video and how many subtitle tracks the file
 * carries (which the server's check never sees: they are no rule), or why there is none.
 */
export type MeasureResult =
    | {ok: true; measurement: Measurement; decodable: boolean; captions: number}
    | {ok: false; reason: 'unsupported' | 'novideo' | 'failed'};

/**
 * Measure a file.
 *
 * @param file The chosen file.
 * @returns The measurement, or the reason it could not be taken.
 */
export const measure = async(file: File): Promise<MeasureResult> => {
    let mb: Subset;
    try {
        mb = await loadSubset();
    } catch {
        return {ok: false, reason: 'failed'};
    }
    const input = new mb.Input({formats: [mb.MP4, mb.QTFF], source: new mb.BlobSource(file)});
    try {
        let format;
        try {
            format = await input.getFormat();
        } catch {
            return {ok: false, reason: 'unsupported'};
        }
        const video = await input.getPrimaryVideoTrack();
        if (!video) {
            return {ok: false, reason: 'novideo'};
        }
        const audio = await input.getPrimaryAudioTrack();
        const duration = await input.computeDuration();
        const videostats = await video.computePacketStats();
        const videocodec = videoCodecName(video.codec);
        const codecstring = (await video.getCodecParameterString()) ?? '';
        const videoformat: VideoFormat = parseAvcCodecString(codecstring)
            ?? parseHevcCodecString(codecstring)
            ?? {profile: '', level: 0, bitdepth: 0, chroma: ''};
        let audiocodec = '';
        let audiochannels = 0;
        let audiobitrate = 0;
        if (audio) {
            audiocodec = audioCodecName(audio.codec, await audio.getCodecParameterString());
            audiochannels = audio.numberOfChannels;
            audiobitrate = Math.round((await audio.computePacketStats()).averageBitrate);
        }
        const decodable = await video.canDecode().catch(() => false);

        const captions = await countSubtitleTracks(blobReader(file), file.size);

        return {
            ok: true,
            decodable,
            captions,
            measurement: {
                container: format === mb.QTFF ? 'mov' : 'mp4',
                videocodec,
                profile: videoformat.profile,
                level: videoformat.level,
                bitdepth: videoformat.bitdepth,
                chroma: videoformat.chroma,
                codedwidth: video.codedWidth,
                codedheight: video.codedHeight,
                displaywidth: video.displayWidth,
                displayheight: video.displayHeight,
                rotation: video.rotation,
                fps: Math.round(videostats.averagePacketRate * 1000) / 1000,
                duration: Math.round(duration * 1000) / 1000,
                size: file.size,
                audiocodec,
                audiochannels,
                audiobitrate,
                videobitrate: Math.round(videostats.averageBitrate),
                indexfirst: await indexFirst(blobReader(file), file.size),
            },
        };
    } catch {
        return {ok: false, reason: 'failed'};
    } finally {
        input.dispose();
    }
};
