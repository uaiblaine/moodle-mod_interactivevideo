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
import { Input } from "../vendor/mediabunny/src/input.js";
import { BlobSource } from "../vendor/mediabunny/src/source.js";
import { MP4, QTFF } from "../vendor/mediabunny/src/input-format.js";
export {
  BlobSource,
  Input,
  MP4,
  QTFF
};
//# sourceMappingURL=mediabunny_subset.dev.js.map
