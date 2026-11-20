Mediabunny 1.61.3 (https://github.com/Vanilagy/mediabunny), MPL-2.0, vendored for
mod_interactivevideo's read-only video measuring (docs/video-upload-pipeline.md, section 5).

What is here: the JavaScript and the .d.ts files of the npm package's dist/modules/src and
dist/modules/shared, unchanged but for two changes, and the package's LICENSE. The .d.ts.map
files are left out (they point at sources the package does not need here).

The first change: src/node.js is replaced by an empty module, as the package's own "browser"
field in package.json maps it to false. The original re-exports node:fs/promises, which
esbuild cannot resolve for the browser when the files are bundled from a path rather than
through the package.

The second change: src/conversion.js and src/conversion.d.ts take options.video.fullCodecString
(three places in conversion.js, each marked "mod_interactivevideo patch"): validated beside
hardwareAcceleration, passed to getFirstEncodableVideoCodec() in _processVideoTrack() and put in
that function's encodingConfig. Upstream's Conversion builds the encoder's codec string itself
(buildVideoCodecString() in src/codec.js, always H.264 High), so a device whose encoder takes Main
or Baseline but not High (Chrome on Android, measured) could never convert; video_convert.ts probes
the profiles the standard's row allows and hands the one that worked to the Conversion this way.
canEncodeVideo() and the encoder (VideoSampleSource, buildVideoEncoderConfigs() in src/encode.js)
already read fullCodecString; only the Conversion dropped it.

Where it lives: js/esm/vendor, outside js/esm/src, on purpose. Core's ESM build compiles every
.ts file under js/esm/src one by one, .d.ts included, and would write four empty outputs for
each of the 71 declaration files; and core's tsconfig includes all of js/esm/src, where the
package's index.d.ts names two @types packages core does not install.

How it is built: js/esm/src/mediabunny_subset.ts imports only what reading needs, and
js/esm/bundle.json makes moodle-dev's ci/esm-bundle.mjs bundle it, tree-shaken and minified,
into js/esm/build/mediabunny/bundle.js (loaded by js/esm/src/video_measure.ts when a file is
chosen). That directory is declared in thirdpartylibs.xml too: the bundle and its source map are
Mediabunny's code, markers included.

To update:
1. In a container with node, `npm pack mediabunny@<version>` and extract the tarball.
2. Replace src/ and shared/ here with package/dist/modules/src and package/dist/modules/shared,
   keeping only *.js and *.d.ts; copy package/LICENSE.
3. Replace src/node.js with the empty module above again, and re-apply the conversion.js and
   conversion.d.ts patch (or drop it if upstream's Conversion now passes fullCodecString through).
4. Update the version in thirdpartylibs.xml and in this file, rebuild (grunt esm, then
   esm-bundle.mjs) and record the bundle's size in docs/video-upload-pipeline.md, section 5.
