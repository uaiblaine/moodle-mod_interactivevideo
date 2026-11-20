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
 * The read-only subset of Mediabunny the upload page measures with (docs/video-upload-pipeline.md, section 5).
 *
 * The entry of js/esm/bundle.json: moodle-dev's ci/esm-bundle.mjs bundles this file and what it imports,
 * tree-shaken and minified, into js/esm/build/mediabunny/bundle.js, served as
 * @moodle/lms/mod_interactivevideo/mediabunny/bundle and declared in thirdpartylibs.xml with the vendored code.
 * Only MP4 and QuickTime are read here; the track methods used (computeDuration, getPrimaryVideoTrack,
 * getCodecParameterString, computePacketStats, canDecode and the size and rotation getters) come with the
 * classes. The per-file output core's build also writes for this file is never loaded: it would import the
 * vendored sources by a path the import map does not serve.
 *
 * @module     mod_interactivevideo/mediabunny_subset
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

export {Input} from '../vendor/mediabunny/src/input.js';
export {BlobSource} from '../vendor/mediabunny/src/source.js';
export {MP4, QTFF} from '../vendor/mediabunny/src/input-format.js';
export type {InputVideoTrack, InputAudioTrack} from '../vendor/mediabunny/src/input-track.js';
