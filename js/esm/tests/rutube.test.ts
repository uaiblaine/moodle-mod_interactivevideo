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
 * The Rutube player going back to the start of a video that ended.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {isolatePages, openPage} from './amd_page';

isolatePages();

/** A video of thirty seconds from zero, loaded, with what the page is told and what Rutube's frame is asked. */
const open = async() => {
    const page = openPage('<div><div id="player"></div></div>');
    page.modules['mod_interactivevideo/player/checkautoplay'] = {__esModule: true, default: () => Promise.resolve(true)};
    (window as any).M = {cfg: {wwwroot: '', contextid: 1, sesskey: 's'}};
    page.$.ajax = () => page.$.Deferred().resolve({
        title: 'Video', duration: 116000, html: '<iframe src="https://rutube.ru/embed/abc" width="16" height="9"></iframe>',
    }).promise();
    const Rutube = page.load('mod_interactivevideo/player/rutube').default;
    const player = new Rutube();
    await player.load('https://rutube.ru/video/abc/', 0, 30);

    const frame = document.getElementById('player') as HTMLIFrameElement;
    const asked: any[] = [];
    jest.spyOn(frame.contentWindow as Window, 'postMessage').mockImplementation((message: any) => {
        asked.push(JSON.parse(message));
    });
    const told: string[] = [];
    ['iv:playerPlay', 'iv:playerPlaying', 'iv:playerEnded'].forEach((name) => {
        document.addEventListener(name, () => told.push(name));
    });
    const report = (type: string, data: object) => window.dispatchEvent(new MessageEvent('message', {
        origin: 'https://rutube.ru', source: frame.contentWindow, data: JSON.stringify({type: `player:${type}`, data}),
    }));
    return {player, asked, told, report};
};

test('a replay goes back to zero and is not taken for the end again', async() => {
    const {player, asked, told, report} = await open();
    report('currentTime', {time: 30});
    report('changeState', {state: 'playing'});
    expect(told).toEqual(['iv:playerPlay', 'iv:playerEnded']);

    told.length = 0;
    player.seek(0);
    expect(asked).toEqual([{type: 'player:setCurrentTime', data: {time: 0}}]);
    // Rutube may report that it plays before it reports the new time.
    report('changeState', {state: 'playing'});
    expect(told).toEqual(['iv:playerPlay', 'iv:playerPlaying']);
    expect(player.isEnded()).toBe(false);
});

test('a position that is no number is not asked for', async() => {
    const {player, asked} = await open();
    [undefined, null, NaN, ''].forEach((time) => player.seek(time));
    expect(asked).toEqual([]);
    player.seek('12.5');
    expect(asked).toEqual([{type: 'player:setCurrentTime', data: {time: 12.5}}]);
});
