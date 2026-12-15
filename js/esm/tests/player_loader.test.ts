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
 * Tests for the module that picks a video player (amd/src/player/loader.js).
 *
 * The module imports nothing, so it is read from its file and run with a window and a require of the test's own.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {readFileSync} from 'fs';
import {join} from 'path';

type Callback = (value: unknown) => void;
type Loader = {
    load: (type: unknown, url: string, callback: Callback, errback?: Callback) => void;
    moduleFor: (type: unknown, url: string) => string | null;
    typeFor: (url: string) => string | null;
};

interface Run {
    loader: Loader;
    asked: string[];
    errors: unknown[];
}

const BUILT_IN = 'mod_interactivevideo/player/';
const MANAGED = 'https://videos.example.test/managed/1';
const PUBLIC = 'https://videos.example.test/public/1';
const SOURCE = {
    type: 'fixturetube',
    module: 'local_fixture/iv_player',
    patterns: ['^https://videos\\.example\\.test/'],
    claims: ['^https://videos\\.example\\.test/managed/'],
    offered: true,
};

/**
 * The loader, on a page that was told of these sources, with a require that records what it is asked for.
 *
 * @param sources What the page was told, or undefined for a page told nothing.
 * @param missing Module ids whose load fails.
 * @returns The loader and what happened.
 */
const run = (sources: unknown, missing: string[] = []): Run => {
    const code = readFileSync(join(__dirname, '../../../amd/src/player/loader.js'), 'utf8')
        .replace(/^export const /gm, 'const ');
    const asked: string[] = [];
    const errors: unknown[] = [];
    const require = (ids: string[], callback: Callback, errback: Callback) => {
        asked.push(...ids);
        if (missing.includes(ids[0])) {
            errback(new Error('load failed: ' + ids[0]));
        } else {
            callback({module: ids[0]});
        }
    };
    const window = {
        // eslint-disable-next-line camelcase
        mod_interactivevideo_videosources: sources,
        console: {error: (...args: unknown[]) => errors.push(args)},
    };
    const loader = new Function('window', 'require', code + '\nreturn {load, moduleFor, typeFor};')(window, require);
    return {loader, asked, errors};
};

describe('a type that is not a plain name', () => {
    test.each([
        'a/b',
        'a.b',
        'a:b',
        'a?b',
        'a b',
        'Vimeo',
        'yt\n',
        '..',
        '',
        null,
        undefined,
        42,
    ])('%p loads nothing', (type) => {
        const {loader, asked} = run(undefined);
        const loaded = jest.fn();
        const failed = jest.fn();
        loader.load(type, PUBLIC, loaded, failed);
        expect(asked).toEqual([]);
        expect(loaded).not.toHaveBeenCalled();
        expect(failed).toHaveBeenCalledTimes(1);
    });

    test('and says so on the console when the caller gave nowhere to say it', () => {
        const {loader, asked, errors} = run(undefined);
        loader.load('a.b', PUBLIC, jest.fn());
        expect(asked).toEqual([]);
        expect(errors).toHaveLength(1);
    });
});

describe('a page told of no source', () => {
    test.each(['yt', 'vimeo', 'html5video', 'bunnystream'])('loads %s as it always did', (type) => {
        const {loader, asked} = run(undefined);
        const loaded = jest.fn();
        loader.load(type, MANAGED, loaded);
        expect(asked).toEqual([BUILT_IN + type]);
        expect(loaded).toHaveBeenCalledWith({module: BUILT_IN + type});
    });

    test('detects no type', () => {
        expect(run(undefined).loader.typeFor(PUBLIC)).toBeNull();
    });

    test.each([null, 'text', {type: 'fixturetube'}, [null], [{}]])('reads %p as no source', (told) => {
        const {loader} = run(told);
        expect(loader.moduleFor('fixturetube', MANAGED)).toBe(BUILT_IN + 'fixturetube');
        expect(loader.typeFor(MANAGED)).toBeNull();
    });
});

describe('a page told of a source', () => {
    test('loads the source\'s module for a URL the source claims', () => {
        const {loader, asked} = run([SOURCE]);
        loader.load('fixturetube', MANAGED, jest.fn());
        expect(asked).toEqual(['local_fixture/iv_player']);
    });

    test('loads the built-in player for a URL the source does not claim', () => {
        expect(run([SOURCE]).loader.moduleFor('fixturetube', PUBLIC)).toBe(BUILT_IN + 'fixturetube');
    });

    test('loads the built-in player for another type, whatever the URL', () => {
        expect(run([SOURCE]).loader.moduleFor('yt', MANAGED)).toBe(BUILT_IN + 'yt');
    });

    test('claims nothing for a URL that is not a string', () => {
        expect(run([SOURCE]).loader.moduleFor('fixturetube', undefined as unknown as string))
            .toBe(BUILT_IN + 'fixturetube');
    });

    test('falls back to the built-in player when the source\'s module does not load', () => {
        const {loader, asked} = run([SOURCE], ['local_fixture/iv_player']);
        const loaded = jest.fn();
        loader.load('fixturetube', MANAGED, loaded);
        expect(asked).toEqual(['local_fixture/iv_player', BUILT_IN + 'fixturetube']);
        expect(loaded).toHaveBeenCalledWith({module: BUILT_IN + 'fixturetube'});
    });

    test('tells the caller when neither loads, once', () => {
        const {loader, asked} = run([SOURCE], ['local_fixture/iv_player', BUILT_IN + 'fixturetube']);
        const failed = jest.fn();
        loader.load('fixturetube', MANAGED, jest.fn(), failed);
        expect(asked).toEqual(['local_fixture/iv_player', BUILT_IN + 'fixturetube']);
        expect(failed).toHaveBeenCalledTimes(1);
    });

    test('does not ask twice for a built-in player that does not load', () => {
        const {loader, asked} = run([SOURCE], [BUILT_IN + 'yt']);
        const failed = jest.fn();
        loader.load('yt', PUBLIC, jest.fn(), failed);
        expect(asked).toEqual([BUILT_IN + 'yt']);
        expect(failed).toHaveBeenCalledTimes(1);
    });

    test.each([
        'https://cdn.example.test/player.js',
        '//cdn.example.test/player',
        '/pluginfile.php/1/player',
        'local_fixture/../../player',
        'local_fixture/player.js',
        'local_fixture',
        '',
    ])('never loads %p, whatever it was told', (module) => {
        expect(run([{...SOURCE, module}]).loader.moduleFor('fixturetube', MANAGED)).toBe(BUILT_IN + 'fixturetube');
    });

    test('a pattern the browser cannot compile claims nothing', () => {
        expect(run([{...SOURCE, claims: ['(?<unclosed']}]).loader.moduleFor('fixturetube', MANAGED))
            .toBe(BUILT_IN + 'fixturetube');
    });
});

describe('detecting a type', () => {
    test('an offered source takes a URL its patterns match, case-insensitively', () => {
        expect(run([SOURCE]).loader.typeFor(PUBLIC.toUpperCase())).toBe('fixturetube');
    });

    test('a source that is not offered takes none', () => {
        expect(run([{...SOURCE, offered: false}]).loader.typeFor(PUBLIC)).toBeNull();
    });

    test('a source that is not offered keeps the URL of an activity that already has its type', () => {
        const {loader} = run([{...SOURCE, offered: false}]);
        expect(loader.typeFor(PUBLIC, 'fixturetube')).toBe('fixturetube');
        expect(loader.typeFor(PUBLIC, 'yt')).toBeNull();
    });

    test('a URL no pattern matches is left to the built-in list', () => {
        expect(run([SOURCE]).loader.typeFor('https://www.youtube.com/watch?v=dQw4w9WgXcQ')).toBeNull();
    });
});
