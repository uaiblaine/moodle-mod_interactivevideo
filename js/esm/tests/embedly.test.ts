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
 * The library that drives the Bunny Stream and Viostream players, on a page that does not print its script tag.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {isolatePages, openPage} from './amd_page';

isolatePages();

const library = {Player: class {}};

/** A RequireJS that answers each load as told, and keeps the script elements it made. */
const requireJs = (answers: (object | Error)[]) => {
    const scripts: HTMLScriptElement[] = [];
    (window as any).requirejs = {
        config: (config: any) => Object.assign((sources: string[], resolve: (lib: object) => void, reject: (e: Error) => void) => {
            const node = document.createElement('script');
            node.src = sources[0];
            config.onNodeCreated(node);
            scripts.push(node);
            const answer = answers.shift();
            if (answer instanceof Error) {
                reject(answer);
            } else {
                resolve(answer as object);
            }
        }, {undef: () => undefined}),
    };
    return scripts;
};

const loader = () => openPage('').load('mod_interactivevideo/local/embedly').loadEmbedly;

afterEach(() => {
    delete (window as any).playerjs;
    delete (window as any).requirejs;
});

test('the library is loaded through RequireJS with its hash, once for two videos', async() => {
    const scripts = requireJs([library]);
    const loadEmbedly = loader();
    expect(await Promise.all([loadEmbedly(), loadEmbedly()])).toEqual([library, library]);
    expect(scripts.map(({src, integrity, crossOrigin}) => [src, integrity.slice(0, 14), crossOrigin])).toEqual([
        ['https://cdn.embed.ly/player-0.1.0.min.js', 'sha384-XrHkN6Z', 'anonymous'],
    ]);
});

test('a page that has the library loads nothing', async() => {
    const scripts = requireJs([{}]);
    (window as any).playerjs = library;
    expect(await loader()()).toBe(library);
    expect(scripts).toHaveLength(0);
});

test('a failed load is tried again by the next video', async() => {
    requireJs([new Error('offline'), library]);
    const loadEmbedly = loader();
    await expect(loadEmbedly()).rejects.toThrow('offline');
    expect(await loadEmbedly()).toBe(library);
});
