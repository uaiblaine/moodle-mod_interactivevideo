import{Input as e}from"../vendor/mediabunny/src/input.js";import{BlobSource as p}from"../vendor/mediabunny/src/source.js";import{MP4 as u,QTFF as m}from"../vendor/mediabunny/src/input-format.js";import{Output as c}from"../vendor/mediabunny/src/output.js";import{Mp4OutputFormat as f}from"../vendor/mediabunny/src/output-format.js";import{StreamTarget as x}from"../vendor/mediabunny/src/target.js";import{Conversion as T,ConversionCanceledError as k}from"../vendor/mediabunny/src/conversion.js";import{canEncodeAudio as v,canEncodeVideo as y,Quality as C}from"../vendor/mediabunny/src/encode.js";/**
 * The subset of Mediabunny the upload page measures and converts with (docs/video-upload-pipeline.md, section 5 and P4).
 *
 * The entry of js/esm/bundle.json: moodle-dev's ci/esm-bundle.mjs bundles this file and what it imports,
 * tree-shaken and minified, into js/esm/build/mediabunny/bundle.js, served as
 * @moodle/lms/mod_interactivevideo/mediabunny/bundle and declared in thirdpartylibs.xml with the vendored code.
 * Only MP4 and QuickTime are read here; the track methods used (computeDuration, getPrimaryVideoTrack,
 * getCodecParameterString, computePacketStats, canDecode and the size and rotation getters) come with the
 * classes. The conversion (P4) adds an MP4 output to a stream target, the Conversion that drives it, and the
 * encoder probes; it stays in this one bundle because the fleet's bundler takes one entry, and the whole is loaded
 * only once a file is chosen. The per-file output core's build also writes for this file is never loaded: it would
 * import the vendored sources by a path the import map does not serve.
 *
 * @module     mod_interactivevideo/mediabunny_subset
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */export{p as BlobSource,T as Conversion,k as ConversionCanceledError,e as Input,u as MP4,f as Mp4OutputFormat,c as Output,m as QTFF,C as Quality,x as StreamTarget,v as canEncodeAudio,y as canEncodeVideo};
