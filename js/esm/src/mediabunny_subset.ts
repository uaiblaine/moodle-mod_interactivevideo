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
 * The subset of Mediabunny the upload page measures and converts with.
 *
 * The entry of js/esm/bundle.json: an esbuild step outside core's grunt (js/esm/vendor/mediabunny/readme_moodle.txt)
 * bundles this file and what it imports, tree-shaken and minified, into js/esm/build/mediabunny/bundle.js, served as
 * @moodle/lms/mod_interactivevideo/mediabunny/bundle and declared in thirdpartylibs.xml with the vendored code.
 * Only MP4 and QuickTime are read here; the track methods used (computeDuration, getPrimaryVideoTrack,
 * getCodecParameterString, computePacketStats, canDecode and the size and rotation getters) come with the
 * classes. The conversion adds an MP4 output to a stream target, the Conversion that drives it, the encoder
 * probes, the H.264 codec string Mediabunny would build (whose level the profile fallback keeps) and the packet
 * source class that tells a copied audio track from an encoded one, and the WebVTT subtitle source a copy's captions
 * are written through; it stays in this one bundle because the bundler
 * takes one entry, and the whole is loaded only once a file is chosen. The per-file output core's build also writes
 * for this file is never loaded: it would import the vendored sources by a path the import map does not serve.
 *
 * @module     mod_interactivevideo/mediabunny_subset
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

export {Input} from '../vendor/mediabunny/src/input.js';
export {BlobSource} from '../vendor/mediabunny/src/source.js';
export {MP4, QTFF} from '../vendor/mediabunny/src/input-format.js';
export type {InputVideoTrack, InputAudioTrack} from '../vendor/mediabunny/src/input-track.js';
export {Output} from '../vendor/mediabunny/src/output.js';
export {Mp4OutputFormat} from '../vendor/mediabunny/src/output-format.js';
export {StreamTarget} from '../vendor/mediabunny/src/target.js';
export {Conversion, ConversionCanceledError} from '../vendor/mediabunny/src/conversion.js';
export {canEncodeAudio, canEncodeVideo, Quality} from '../vendor/mediabunny/src/encode.js';
export {buildVideoCodecString} from '../vendor/mediabunny/src/codec.js';
export {EncodedAudioPacketSource, TextSubtitleSource} from '../vendor/mediabunny/src/media-source.js';
