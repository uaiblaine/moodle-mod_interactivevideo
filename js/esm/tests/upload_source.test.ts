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
 * Tests for the loading of a video source's upload panel.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {loadSourcePanel, sourceFields, sourceHolder} from '../src/upload_source';
import type {SourcePanelOptions, SourceVideo, UploadKit} from '../src/upload_source';

/** A kit whose members are only told apart by identity. */
const kit: UploadKit = {
    measure: async() => ({ok: false, reason: 'failed'}),
    PageGuard: class {
        hold(): void {
            // Nothing to hold in a test.
        }
        release(): void {
            // Nothing to release in a test.
        }
    },
};

/**
 * A holder with a panel inside, as classes/local/videosource/upload.php draws it.
 *
 * @param module The module it names.
 * @param type The type it names.
 * @returns The panel's element.
 */
const panelIn = (module: string, type: string): HTMLElement => {
    document.body.innerHTML = '';
    const holder = document.createElement('div');
    holder.dataset.region = 'interactivevideo-uploadsource';
    holder.dataset.module = module;
    holder.dataset.type = type;
    const root = document.createElement('div');
    root.dataset.region = 'interactivevideo-upload';
    holder.append(root);
    document.body.append(holder);
    return root;
};

/** A video as a module reports it. */
const video: SourceVideo = {
    provider: 'othertube',
    embedurl: 'https://videos.example.test/managed/one',
    fields: {fixtureupload: 'abc'},
    title: 'One',
    filename: 'one.mp4',
    duration: 12,
    playable: true,
};

describe('sourceHolder', () => {
    it('finds the holder of a source panel and none around the activity\'s own', () => {
        const root = panelIn('@moodle/lms/local_fixture/iv_upload', 'fixturetube');
        expect(sourceHolder(root)?.dataset.type).toBe('fixturetube');
        const own = document.createElement('div');
        document.body.append(own);
        expect(sourceHolder(own)).toBeNull();
    });
});

describe('loadSourcePanel', () => {
    it('loads the module the holder names, hands it the kit and stores the holder\'s type', async() => {
        const root = panelIn('@moodle/lms/local_fixture/iv_upload', 'fixturetube');
        const ready = jest.fn();
        const panel = {open: jest.fn(), reset: jest.fn()};
        let given: SourcePanelOptions | null = null;
        const init = jest.fn((options: SourcePanelOptions, handed: UploadKit) => {
            given = options;
            expect(handed).toBe(kit);
            return panel;
        });
        const importer = jest.fn(async() => ({init}));
        const loaded = await loadSourcePanel(sourceHolder(root)!, {root, onReady: ready}, kit, importer);
        expect(importer).toHaveBeenCalledWith('@moodle/lms/local_fixture/iv_upload');
        expect(loaded).toBe(panel);
        expect(given!.root).toBe(root);

        // The module names another type: the form is given the one the server drew the panel for.
        given!.onReady(video);
        expect(ready).toHaveBeenCalledWith({...video, provider: 'fixturetube'});
    });

    it.each([
        ['a relative path', './iv_upload', 'fixturetube'],
        ['an address', 'https://evil.example.test/x.js', 'fixturetube'],
        ['no module', '', 'fixturetube'],
        ['a type that is not a name', '@moodle/lms/local_fixture/iv_upload', 'Fixture Tube'],
    ])('loads nothing from a holder that names %s', async(_case, module, type) => {
        const root = panelIn(module, type);
        const importer = jest.fn(async() => ({init: jest.fn()}));
        await expect(loadSourcePanel(sourceHolder(root)!, {root, onReady: jest.fn()}, kit, importer)).rejects.toThrow();
        expect(importer).not.toHaveBeenCalled();
    });

    it('hands the form only the fields of the source\'s own form part', async() => {
        const root = panelIn('@moodle/lms/local_fixture/iv_upload', 'fixturetube');
        const ready = jest.fn();
        let given: SourcePanelOptions | null = null;
        const init = jest.fn((options: SourcePanelOptions) => {
            given = options;
            return {open: jest.fn(), reset: jest.fn()};
        });
        await loadSourcePanel(sourceHolder(root)!, {root, onReady: ready}, kit, jest.fn(async() => ({init})));
        given!.onReady({...video, fields: {fixtureupload: 'abc', course: '9', videourl: 'x', sesskey: 'k',
            'mform_isexpanded_id_general': '1', '_qf__form': '1', 'Fixture Upload': 'y'}});
        expect(ready).toHaveBeenCalledWith({...video, provider: 'fixturetube', fields: {fixtureupload: 'abc'}});
    });

    it('sets up nothing from a module without init()', async() => {
        const root = panelIn('@moodle/lms/local_fixture/iv_upload', 'fixturetube');
        const importer = jest.fn(async() => ({}));
        await expect(loadSourcePanel(sourceHolder(root)!, {root, onReady: jest.fn()}, kit, importer)).rejects.toThrow(
            'has no init()'
        );
        expect(importer).toHaveBeenCalledTimes(1);
    });
});

describe('sourceFields', () => {
    it('keeps a source\'s own field as text and drops the form\'s', () => {
        expect(sourceFields({fixtureupload: 42, instance: '3', update: '1', type: 'yt'})).toEqual({fixtureupload: '42'});
        expect(sourceFields(undefined)).toEqual({});
    });
});
