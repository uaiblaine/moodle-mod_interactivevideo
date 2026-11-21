import{Input as e}from"../vendor/mediabunny/src/input.js";import{BlobSource as p}from"../vendor/mediabunny/src/source.js";import{MP4 as u,QTFF as c}from"../vendor/mediabunny/src/input-format.js";import{Output as i}from"../vendor/mediabunny/src/output.js";import{Mp4OutputFormat as a}from"../vendor/mediabunny/src/output-format.js";import{StreamTarget as f}from"../vendor/mediabunny/src/target.js";import{Conversion as l,ConversionCanceledError as T}from"../vendor/mediabunny/src/conversion.js";import{canEncodeAudio as k,canEncodeVideo as s,Quality as C}from"../vendor/mediabunny/src/encode.js";import{buildVideoCodecString as v}from"../vendor/mediabunny/src/codec.js";import{EncodedAudioPacketSource as A,TextSubtitleSource as F}from"../vendor/mediabunny/src/media-source.js";/**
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
 */export{p as BlobSource,l as Conversion,T as ConversionCanceledError,A as EncodedAudioPacketSource,e as Input,u as MP4,a as Mp4OutputFormat,i as Output,c as QTFF,C as Quality,f as StreamTarget,F as TextSubtitleSource,v as buildVideoCodecString,k as canEncodeAudio,s as canEncodeVideo};
