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
 * Tests for what the upload panel tells a keyboard and a screen reader (js/esm/src/video_upload.ts), over the markup of
 * templates/video_upload_panel.mustache.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {readFileSync} from 'fs';
import {join} from 'path';
import {Panel} from '../src/video_upload';

jest.mock('../src/upload_transport', () => ({
    CHANNEL: 'test',
    heldInAnotherTab: jest.fn(() => Promise.resolve(true)),
    listUploads: jest.fn(() => Promise.resolve({uploads: []})),
    PageGuard: class {},
    UploadRun: class {},
}));
jest.mock('../src/video_convert', () => ({pruneCopies: () => Promise.resolve(), storedCopies: () => Promise.resolve([])}));
jest.mock('../src/video_measure', () => ({}));
jest.mock('../src/upload_source', () => ({}));

/** The panel, with its private steps within reach: the steps are what the tests drive. */
const makePanel = (): any => {
    const template = readFileSync(join(__dirname, '../../../templates/video_upload_panel.mustache'), 'utf8');
    document.body.innerHTML = '<input id="outside">' + template.replace(/\{\{!.*?\}\}\n/gs, '').replace(/\{\{[^}]*\}\}+/g, '');
    (globalThis as any).M.util.get_string = (key: string, _: string, a?: any) =>
        a === undefined ? key : `${key}(${typeof a === 'object' ? Object.values(a).join('/') : a})`;
    const root = document.querySelector('[data-region="interactivevideo-upload"]') as HTMLElement;
    return new Panel({root, onReady: jest.fn()} as any);
};

const stage = (name: string) => document.querySelector(`[data-stage="${name}"]`) as HTMLElement;

const region = (name: string) => document.querySelector(`[data-region="${name}"]`) as HTMLElement;

describe('the focus when the stage changes', () => {
    test('goes with the button that was pressed to the stage that replaced it', () => {
        const panel = makePanel();
        panel.show('check', 'info', 'Checking');
        (stage('check').querySelector('button') as HTMLElement).focus();
        panel.show('transfer', 'brand', 'Uploading');
        expect(document.activeElement).toBe(stage('transfer'));
        expect(stage('transfer').getAttribute('aria-label')).toBe('Uploading');
    });

    test('goes to the file input at the first stage', () => {
        const panel = makePanel();
        panel.show('message', 'danger', 'Stopped');
        (stage('message').querySelector('[data-action="restart"]') as HTMLElement).focus();
        panel.show('choose', null);
        expect(document.activeElement).toBe(region('file'));
    });

    test('stays where it is outside the panel, and on a stage that is shown again', () => {
        const panel = makePanel();
        panel.show('check', 'info', 'Checking');
        document.getElementById('outside')?.focus();
        panel.show('transfer', 'brand', 'Uploading');
        expect(document.activeElement?.id).toBe('outside');
        const discard = stage('transfer').querySelector('[data-action="discard"]') as HTMLElement;
        discard.focus();
        panel.show('transfer', 'brand', 'Uploading');
        expect(document.activeElement).toBe(discard);
    });
});

describe('an upload that runs elsewhere', () => {
    const session = (receivedbytes: number) => ({
        uploadid: 5, receivedbytes, filesize: 4000, leaserenewed: Math.floor(Date.now() / 1000) - 60, leaseheld: true,
    });

    /** How often the alert is written while something happens. */
    const alerts = async(what: () => Promise<void> | void): Promise<number> => {
        let written = 0;
        const observer = new MutationObserver((records) => {
            written += records.length;
        });
        observer.observe(region('message'), {childList: true, characterData: true, subtree: true});
        await what();
        written += observer.takeRecords().length;
        observer.disconnect();
        return written;
    };

    test('is announced once, whatever the other tab reports afterwards', async() => {
        const panel = makePanel();
        expect(await alerts(() => panel.elsewhere(session(1000)))).toBeGreaterThan(0);
        expect(region('message').textContent).toBe('uploadpanel_othertabnow');
        const first = region('messagedetail').textContent;
        expect(await alerts(async() => {
            panel.onOtherTab({uploadid: 5, received: 3000, total: 4000});
            await panel.elsewhere(session(3500));
        })).toBe(0);
        expect(region('messagedetail').hidden).toBe(false);
        expect(region('messagedetail').textContent).not.toBe(first);
        window.clearTimeout(panel.timer);
    });

    test('gives way to an error, which is announced and carries no line of its own', async() => {
        const panel = makePanel();
        await panel.elsewhere(session(1000));
        window.clearTimeout(panel.timer);
        expect(await alerts(() => panel.message('Gone', 'danger', 'Stopped'))).toBeGreaterThan(0);
        expect(region('messagedetail').hidden).toBe(true);
    });
});
