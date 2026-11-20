Mediabunny 1.61.3 (https://github.com/Vanilagy/mediabunny), MPL-2.0, vendored for
mod_interactivevideo's read-only video measuring (docs/video-upload-pipeline.md, section 5).

What is here: the JavaScript and the .d.ts files of the npm package's dist/modules/src and
dist/modules/shared, unchanged but for one file, and the package's LICENSE. The .d.ts.map
files are left out (they point at sources the package does not need here).

The one change: src/node.js is replaced by an empty module, as the package's own "browser"
field in package.json maps it to false. The original re-exports node:fs/promises, which
esbuild cannot resolve for the browser when the files are bundled from a path rather than
through the package.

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
3. Replace src/node.js with the empty module above again.
4. Update the version in thirdpartylibs.xml and in this file, rebuild (grunt esm, then
   esm-bundle.mjs) and record the bundle's size in docs/video-upload-pipeline.md, section 5.
