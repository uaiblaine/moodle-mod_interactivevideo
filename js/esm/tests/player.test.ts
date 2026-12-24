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
 * Tests for the learner's player: amd/src/viewannotation.js with the cards (displaycontent.js), the base content type
 * (type/base.js) and the chapter type, on a page load where Bootstrap registered no jQuery interface.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {isolatePages, openPage, settle, type Page} from './amd_page';

const FIXTURE = 'local_fixture/main';

const BODY = `
    <div id="interactivevideo-container"><div id="wrapper"><div id="video-wrapper">
        <div id="toolbar"></div>
        <div id="background-loading" style="display: none"></div>
        <div id="chapter-container-left" class="d-none"><button id="closechapter">Close</button>
            <ul data-region="chapterlists"></ul></div>
        <div id="start-screen"><div id="spinner"></div><button id="play" class="d-none"></button></div>
        <div id="end-screen" class="d-none" tabindex="-1"><button id="restart"></button></div>
        <div id="annotation-canvas"><div id="player"><video></video></div></div>
    </div>
    <div id="controller">
        <div id="taskinfo"><div id="interactions-nav"><ul></ul></div>
            <div id="video-nav"><ul></ul><div id="progress" aria-valuenow="0"></div><div id="seek"></div>
                <div id="seekhead"></div></div></div>
        <button id="playpause" aria-label="Play"><i class="bi bi-play-fill"></i></button>
        <div id="chaptertoggle"><button id="chapterbutton" class="btn" aria-expanded="false"><i></i></button></div>
        <button id="mute" aria-label="Mute"><i class="bi bi-volume-up"></i></button>
        <button class="changerate" data-rate="1" aria-current="true"><i class="bi-check"></i></button>
        <button class="changerate" data-rate="2"><i></i></button>
    </div></div></div>
    <div id="annotation-content"></div>`;

const TYPES = [
    {name: 'fixture', amdmodule: FIXTURE, icon: 'bi bi-star', title: 'Fixture'},
    {name: 'other', amdmodule: 'local_other/main', icon: 'bi bi-star', title: 'Other'},
    {name: 'chapter', amdmodule: 'ivplugin_chapter/main', icon: 'bi bi-collection', title: 'Chapter'},
];

/** An interaction as the server sends it. */
const item = (id: number, timestamp: number, more: any = {}) => ({
    id: String(id), type: 'fixture', timestamp, title: `Item ${id}`, formattedtitle: `Item ${id}`, xp: 1, hascompletion: '1',
    completiontracking: 'manual', displayoptions: 'popup', contextid: 5, ...more,
    advanced: JSON.stringify({
        visiblebeforecompleted: '1', visibleaftercompleted: '1', clickablebeforecompleted: '1', clickableaftercompleted: '1',
        ...more.advanced,
    }),
});

interface Started {
    page: Page;
    player: any;
}

/** A player that does what it is told at once. */
const makePlayer = () => {
    const player: any = {
        support: {playbackrate: true, quality: true}, totaltime: 100, frequency: 0.25, aspectratio: 16 / 9, playing: false, at: 0,
        load: jest.fn(), unMute: jest.fn(), mute: jest.fn(), setRate: jest.fn(),
        seek: jest.fn(async(time: number) => {
            player.at = time;
        }),
        play: jest.fn(() => {
            player.playing = true;
        }),
        pause: jest.fn(() => {
            player.playing = false;
        }),
        isPlaying: async() => player.playing, isPaused: async() => !player.playing, isEnded: async() => false,
        getCurrentTime: async() => player.at,
    };
    return player;
};

const tell = (name: string, detail: any = {}, target: EventTarget = document.getElementById('player') as HTMLElement) =>
    target.dispatchEvent(new CustomEvent(name, {bubbles: true, detail}));

const click = (target: Element | null) =>
    (target as Element).dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true}));

const press = (key: string, code = key, target: Element = document.activeElement ?? document.body) => {
    const event = new KeyboardEvent('keydown', {key, code, bubbles: true, cancelable: true});
    target.dispatchEvent(event);
    return event;
};

/** Let the player get through its delays: 100 ms before a card, 300 ms before a loader goes. */
const wait = () => settle(250);

/** The player page, ready, with these interactions. */
const start = async(items: any[], {missing = [] as string[], display = {} as any, progress = {} as any} = {}): Promise<Started> => {
    const page = openPage(BODY);
    document.body.id = 'page-mod-interactivevideo-view';
    const global = window as any;
    global.ResizeObserver = class {
        observe() {
            // The size does not matter here.
        }
    };
    Element.prototype.scrollIntoView = jest.fn();
    global.fetch = jest.fn(() => Promise.resolve());
    global.IVAudio = undefined;
    const player = makePlayer();
    page.modules['mod_interactivevideo/player/loader'] = {
        load: (_type: string, _url: string, callback: (player: unknown) => void) => callback(function() {
            return player;
        }),
    };
    page.modules['mod_interactivevideo/sound'] = {
        effects: () => Object.fromEntries(['pop', 'point', 'undo'].map((name) => [name, {play: jest.fn()}])),
    };
    missing.forEach((id) => page.missing.add(id));
    const Base = page.load('mod_interactivevideo/type/base').default;
    page.modules[FIXTURE] = {default: class extends Base {}};
    page.modules['local_other/main'] = {default: class extends Base {}};
    const stored = {id: 7, completeditems: '[]', completiondetails: '[]', timeended: 0, lastviewed: 0, ...progress};
    [['ivinititems', items], ['ivinitprogress', stored], ['ivinitcontenttypes', TYPES]].forEach(([id, data]) => {
        const holder = document.createElement('textarea');
        holder.id = id as string;
        holder.textContent = JSON.stringify(data);
        document.body.appendChild(holder);
    });
    page.load('mod_interactivevideo/viewannotation').init('url', 1, 2, 3, 4, 0, 100, 0, 0, 10, 'html5video', false, null, {
        disableinteractionclick: 0, preventseeking: 0, usefixedratio: 0, useoriginalvideocontrols: 0, ...display,
    });
    tell('iv:playerLoaded');
    tell('iv:playerReady');
    await wait();
    return {page, player};
};

isolatePages();

describe('without Bootstrap\'s jQuery interface', () => {
    test('the play button plays and pauses, and says what it does next', async() => {
        const {player} = await start([]);
        const button = document.getElementById('playpause') as HTMLElement;
        click(button);
        await wait();
        expect(player.play).toHaveBeenCalled();
        tell('iv:playerPlay');
        await wait();
        expect(button.getAttribute('aria-label')).toBe('pausetooltip');
        player.pause.mockClear();
        click(button);
        await wait();
        expect(player.pause).toHaveBeenCalled();
        tell('iv:playerPaused');
        await wait();
        expect(button.getAttribute('aria-label')).toBe('playtooltip');
    });

    test('the mute button mutes, and says what it does next', async() => {
        const {player} = await start([]);
        const button = document.getElementById('mute') as HTMLElement;
        click(button);
        await wait();
        expect(player.mute).toHaveBeenCalled();
        expect(button.getAttribute('aria-label')).toBe('unmutetooltip');
    });

    test('an interaction opens from its mark', async() => {
        await start([item(11, 20)]);
        click(document.querySelector('#interactions-nav li[data-id="11"] a'));
        await wait();
        expect(document.querySelector('#message[data-id="11"] .modal-body')?.textContent).toBe('Content');
        expect(document.getElementById('background-loading')?.style.display).toBe('none');
    });
});

describe('a content type whose module does not load', () => {
    test('is left out, the player starts and the learner is told', async() => {
        const {page} = await start([item(11, 20), item(12, 30, {type: 'other'})], {missing: ['local_other/main']});
        expect(document.getElementById('spinner')).toBeNull();
        expect(document.getElementById('play')?.classList.contains('d-none')).toBe(false);
        expect(document.querySelector('#interactions-nav li[data-id="11"]')).not.toBeNull();
        expect(document.querySelector('#interactions-nav li[data-id="12"]')).toBeNull();
        expect((window as any).ANNOS.map((x: any) => x.id)).not.toContain('12');
        expect(page.toasts.map((toast) => toast.message)).toEqual(['interactionsnotloaded:1']);
    });

    test('holds nobody when it is the chapter type, which every activity loads', async() => {
        const {page} = await start([item(11, 20)], {missing: ['ivplugin_chapter/main']});
        expect(document.getElementById('spinner')).toBeNull();
        expect(document.getElementById('chaptertoggle')).toBeNull();
        expect(page.toasts).toEqual([]);
    });
});

describe('a popup interaction', () => {
    const open = async(advanced: any) => {
        const started = await start([item(11, 20, {advanced})]);
        click(document.querySelector('#interactions-nav li[data-id="11"] a'));
        await wait();
        const closed = jest.fn();
        document.addEventListener('interactionclose', closed);
        return {...started, closed};
    };

    test('is named by its title', async() => {
        await open({});
        const id = document.getElementById('annotation-modal')?.getAttribute('aria-labelledby') as string;
        expect(document.getElementById(id)?.textContent).toBe('Item 11');
    });

    test('closes on Escape as it does by its button, while its content is still there to read', async() => {
        const {closed} = await open({});
        let content: string | null | undefined = null;
        document.addEventListener('interactionclose', () => {
            content = document.querySelector('#message[data-id="11"] .modal-body')?.textContent;
        });
        press('Escape', 'Escape', document.querySelector('#message') as Element);
        await wait();
        expect(closed).toHaveBeenCalledTimes(1);
        expect(content).toBe('Content');
        expect(document.getElementById('annotation-modal')).toBeNull();
    });

    test('refuses Escape when it may not be dismissed before completion', async() => {
        const {page, closed} = await open({advdismissible: 0});
        press('Escape', 'Escape', document.querySelector('#message') as Element);
        await wait();
        expect(closed).not.toHaveBeenCalled();
        expect(document.getElementById('annotation-modal')).not.toBeNull();
        expect(page.toasts.map((toast) => toast.message)).toContain('dismissnotallowedbeforecompletion');
    });
});

describe('the message a listener finds when its interaction is closed or refreshed', () => {
    const ways: [string, string, () => void][] = [
        ['the close button', 'interactionclose', () => click(document.getElementById('close-11'))],
        ['the refresh button', 'interactionrefresh', () => click(document.querySelector('#message[data-id="11"] #refresh'))],
        ['another interaction', 'interactionclose', () => click(document.querySelector('#interactions-nav li[data-id="12"] a'))],
    ];

    describe.each(ways)('by %s', (_way, event, leave) => {
        test.each([
            ['is there with unfinished work', false, undefined, true],
            ['is gone with completed work', true, undefined, false],
            ['is gone with work a result completed', true, true, false],
            ['is there with work completed by view or by hand', true, false, true],
        ])('%s', async(_what, completed, answerslogged, there) => {
            await start([item(11, 20), item(12, 30)]);
            click(document.querySelector('#interactions-nav li[data-id="11"] a'));
            await wait();
            expect(document.querySelector('#message[data-id="11"] .modal-body')?.textContent).toBe('Content');
            Object.assign((window as any).ANNOS.find((x: any) => x.id === '11'), {completed, answerslogged});
            const found: boolean[] = [];
            document.addEventListener(event, (e) => {
                if ((e as CustomEvent).detail.annotation.id == 11) {
                    found.push(document.querySelector('#message[data-id="11"] .modal-body') !== null);
                }
            });
            leave();
            await wait();
            expect(found).toEqual([there]);
        });
    });
});

test.each([
    ['by hand', {}, false],
    ['with its answers', {details: {state: 1}}, true],
])('an interaction completed %s says whether its log holds the answers', async(_what, details, logged) => {
    const {page} = await start([item(11, 20)]);
    page.$.ajax = jest.fn(() => ({always: () => undefined}));
    const annotation = (window as any).ANNOS.find((x: any) => x.id === '11');
    const type = new page.modules[FIXTURE].default();
    type.annotations = [annotation];
    type.isEditMode = type.isPreviewMode = () => false;
    void type.toggleCompletion('11', 'mark-done', 'manual', details);
    await settle();
    expect(page.$.ajax).toHaveBeenCalledTimes(1);
    expect(annotation.answerslogged).toBe(logged);
});

test('an interaction completed in an earlier visit says whether its log holds the answers', async() => {
    await start([11, 12, 13, 14].map((id) => item(id, id)), {progress: {
        completeditems: '["11","12","13"]',
        completiondetails: JSON.stringify([
            {id: '11', xp: 1, hasDetails: false}, {id: '12', xp: 1, hasDetails: true}, {id: '13', xp: 1},
        ].map((detail) => JSON.stringify(detail))),
    }});
    const said = ['11', '12', '13', '14'].map((id) => (window as any).ANNOS.find((x: any) => x.id === id))
        .map((x: any) => [x.completed, x.answerslogged]);
    expect(said).toEqual([[true, false], [true, true], [true, undefined], [false, undefined]]);
});

describe('the message a listener finds at a restart', () => {
    describe.each(['popup', 'side', 'bottom'])('shown as %s', (displayoptions) => {
        test.each([
            ['is there with unfinished work', false, undefined, true],
            ['is gone with completed work', true, undefined, false],
            ['is gone with work a result completed', true, true, false],
            ['is there with work completed by view or by hand', true, false, true],
        ])('%s', async(_what, completed, answerslogged, there) => {
            await start([item(11, 20, {displayoptions})]);
            click(document.querySelector('#interactions-nav li[data-id="11"] a'));
            await wait();
            expect(document.querySelector('#message[data-id="11"]')?.getAttribute('data-placement')).toBe(displayoptions);
            Object.assign((window as any).ANNOS.find((x: any) => x.id === '11'), {completed, answerslogged});
            const found: boolean[] = [];
            document.addEventListener('interactionclose', () => {
                found.push(document.querySelector('#message[data-id="11"] .modal-body') !== null);
            });
            click(document.getElementById('restart'));
            await wait();
            expect(found).toEqual([there]);
            expect(document.getElementById('message')).toBeNull();
        });
    });
});

describe('interactions at the side', () => {
    test('are switched with buttons that say which is shown and which are done', async() => {
        const side = {displayoptions: 'side'};
        await start([item(11, 20, side), item(12, 30, {...side, title: '5', formattedtitle: '5'})]);
        for (const id of [11, 12]) {
            click(document.querySelector(`#interactions-nav li[data-id="${id}"] a`));
            await wait();
        }
        const strip = (id: number) => document.querySelector(`#sidebar-nav [data-id="${id}"]`) as HTMLElement;
        expect(strip(11).tagName).toBe('BUTTON');
        expect(strip(11).getAttribute('aria-label')).toBe('Item 11, [completionincomplete, mod_interactivevideo]');
        expect(strip(12).getAttribute('aria-label')).toBe('5, [completionincomplete, mod_interactivevideo]');
        expect([strip(11), strip(12)].map((one) => one.getAttribute('aria-current'))).toEqual([null, 'true']);
        click(strip(11));
        expect([strip(11), strip(12)].map((one) => one.getAttribute('aria-current'))).toEqual(['true', null]);
        const done = {...(window as any).ANNOS.find((x: any) => x.id === '11'), completed: true};
        (window as any).ANNOS.forEach((x: any) => {
            x.completed = x.id === '11';
        });
        document.dispatchEvent(new CustomEvent('completionupdated', {detail: {response: '{}', target: done, action: 'mark-done'}}));
        expect(strip(11).getAttribute('aria-label')).toBe('Item 11, [completioncompleted, mod_interactivevideo]');
    });
});

describe('interactions at the side after a restart', () => {
    const open = async(id: number) => {
        click(document.querySelector(`#interactions-nav li[data-id="${id}"] a`));
        await wait();
    };
    const restart = async() => {
        click(document.getElementById('restart'));
        await wait();
    };

    test('open again with their content, also when the panel was closed', async() => {
        const side = {displayoptions: 'side'};
        await start([item(11, 20, side), item(12, 30, side)]);
        await open(11);
        await open(12);
        click(document.getElementById('close-12'));
        await wait();
        expect(document.body.classList.contains('hassidebar')).toBe(false);
        await restart();
        expect(document.querySelectorAll('[id="message"], .sidebar-nav-item')).toHaveLength(0);
        for (const id of [12, 11]) {
            await open(id);
            expect(document.querySelector(`#message[data-id="${id}"].active .modal-body`)?.textContent).toBe('Content');
        }
    });

    test('are told once that another one took their place', async() => {
        const side = {displayoptions: 'side'};
        await start([item(11, 20, side), item(12, 30, side)]);
        await open(11);
        await restart();
        await open(11);
        await open(12);
        const closed: string[] = [];
        document.addEventListener('interactionclose', (e) => closed.push(String((e as CustomEvent).detail.annotation.id)));
        click(document.querySelector('.sidebar-nav-item[data-id="11"]'));
        await wait();
        expect(closed).toEqual(['12']);
    });
});

describe('content that cannot be fetched', () => {
    test('says so, lets the card be closed, and comes on a second try', async() => {
        const {page} = await start([item(11, 20, {advanced: {advdismissible: 0}})]);
        page.answer(() => Promise.reject(new Error('offline')));
        click(document.querySelector('#interactions-nav li[data-id="11"] a'));
        await wait();
        const body = document.querySelector('#message[data-id="11"] .modal-body') as HTMLElement;
        expect(body.querySelector('[role="alert"]')?.textContent).toContain('contentnotloaded');
        expect(document.getElementById('close-11')?.classList.contains('force-dismiss')).toBe(true);
        page.answer(() => Promise.resolve({html: '<p>Arrived</p>'}));
        click(body.querySelector('button'));
        await wait();
        expect(body.textContent).toBe('Arrived');
        expect(document.getElementById('close-11')?.classList.contains('force-dismiss')).toBe(false);
    });

    test('shows that it is on its way until then', async() => {
        const {page} = await start([item(11, 20)]);
        page.answer(() => new Promise(() => undefined));
        click(document.querySelector('#interactions-nav li[data-id="11"] a'));
        await wait();
        expect(document.querySelector('#message[data-id="11"] .modal-body .loader')).not.toBeNull();
    });
});

describe('the marks', () => {
    test('are named by their title and state', async() => {
        await start([item(11, 20, {formattedtitle: 'Fish &amp; <em>chips</em>'}), item(12, 30, {hascompletion: '0'})]);
        const name = (id: number) =>
            document.querySelector(`#interactions-nav li[data-id="${id}"] .item`)?.getAttribute('aria-label');
        expect(name(11)).toBe('Fish & chips, [completionincomplete, mod_interactivevideo]');
        expect(name(12)).toBe('Item 12');
    });

    test('that may not be opened are no links and refuse a click that needs no pointer', async() => {
        const {page} = await start([item(11, 20, {advanced: {clickablebeforecompleted: '0'}}), item(12, 30)]);
        expect(document.querySelector('#interactions-nav li[data-id="11"] a')).toBeNull();
        click(document.querySelector('#interactions-nav li[data-id="11"] .item'));
        await wait();
        expect(document.getElementById('message')).toBeNull();
        expect(page.toasts.map((toast) => toast.message)).toEqual(['youcannotviewthisannotationyet']);
        expect(document.getElementById('background-loading')?.style.display).toBe('none');
        click(document.querySelector('#interactions-nav li[data-id="12"] .item'));
        await wait();
        expect(document.querySelector('#message[data-id="12"]')).not.toBeNull();
    });
});

describe('controls that wait for an interaction', () => {
    test('refuse Enter and the shortcuts, and answer again afterwards', async() => {
        const {page, player} = await start([item(11, 20)]);
        const controller = document.getElementById('controller') as HTMLElement;
        controller.classList.add('completion-required');
        player.play.mockClear();
        (document.activeElement as HTMLElement).blur();
        click(document.getElementById('playpause'));
        press(' ', 'Space', document.body);
        await wait();
        expect(player.play).not.toHaveBeenCalled();
        expect(page.toasts.map((toast) => toast.message)).toEqual(['youmustcompletethistaskfirst', 'youmustcompletethistaskfirst']);
        controller.classList.remove('completion-required');
        click(document.getElementById('playpause'));
        await wait();
        expect(player.play).toHaveBeenCalledTimes(1);
    });
});

describe('the progress and the menus', () => {
    test('the progress bar reports where the video is', async() => {
        const {player} = await start([]);
        player.at = 50;
        tell('iv:playerSeek', {time: 50});
        await wait();
        const bar = document.getElementById('progress') as HTMLElement;
        expect(bar.getAttribute('aria-valuenow')).toBe('50');
        expect(bar.getAttribute('aria-valuetext')).toBe('00:50 / 01:40');
    });

    test('the chosen speed is marked as the current one', async() => {
        await start([]);
        click(document.querySelector('.changerate[data-rate="2"]'));
        expect(document.querySelector('.changerate[data-rate="2"]')?.getAttribute('aria-current')).toBe('true');
        expect(document.querySelector('.changerate[data-rate="1"]')?.getAttribute('aria-current')).toBeNull();
    });
});

describe('the chapter panel', () => {
    test('opens with the focus inside, folds by a named button and gives the focus back', async() => {
        await start([item(11, 20)]);
        const toggle = document.getElementById('chapterbutton') as HTMLElement;
        toggle.focus();
        click(toggle);
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(document.activeElement?.id).toBe('closechapter');
        const arrow = document.querySelector('.chapter-toggle') as HTMLElement;
        expect(arrow.tagName).toBe('BUTTON');
        expect(arrow.getAttribute('aria-label')).toBe('chapteritems:startchapter');
        click(arrow);
        expect(arrow.getAttribute('aria-expanded')).toBe('false');
        expect(document.querySelector('button.chapter-title')).not.toBeNull();
        expect(document.querySelector('.annolistinchapter li[data-id="11"] > button')).not.toBeNull();
        press('c', 'KeyC');
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement?.closest('#chapter-container-left')).toBeNull();
    });
});

describe('the start and the end', () => {
    test('the play button gets the focus nobody else has', async() => {
        await start([]);
        expect(document.activeElement?.id).toBe('play');
    });

    test('the end screen gets it from the controls, and not from an open interaction', async() => {
        const {player} = await start([]);
        player.playing = false;
        document.getElementById('playpause')?.focus();
        tell('iv:playerEnded');
        await wait();
        expect(document.activeElement?.id).toBe('end-screen');
    });

    test('an interaction that holds the focus keeps it', async() => {
        await start([]);
        document.getElementById('annotation-content')!.innerHTML = '<div id="message" tabindex="0" data-placement="bottom"></div>';
        document.getElementById('message')?.focus();
        tell('iv:playerEnded');
        await wait();
        expect(document.activeElement?.id).toBe('message');
    });
});

describe('a video that cannot be played', () => {
    test('says so until it plays', async() => {
        await start([]);
        tell('iv:playerError', {error: 'gone'});
        await wait();
        const box = document.getElementById('iv-player-error') as HTMLElement;
        expect(box.getAttribute('role')).toBe('alert');
        expect(box.textContent).toContain('thereisanissueloadingvideo');
        expect(box.querySelector('button')).not.toBeNull();
        tell('iv:playerPlay');
        await wait();
        expect(document.getElementById('iv-player-error')).toBeNull();
    });

    test('says nothing of a player inside an interaction', async() => {
        await start([]);
        tell('iv:playerError', {}, document.getElementById('annotation-content') as HTMLElement);
        await wait();
        expect(document.getElementById('iv-player-error')).toBeNull();
    });
});

describe('the position handle', () => {
    const pointer = (name: string, clientX: number, pointerType = 'touch') => {
        const event = new MouseEvent(name, {bubbles: true, cancelable: true, clientX}) as any;
        Object.defineProperties(event, {pointerId: {value: 1}, pointerType: {value: pointerType}});
        document.getElementById('seekhead')?.dispatchEvent(event);
    };

    const measure = (page: Page) => {
        const bar = document.getElementById('video-nav') as HTMLElement;
        bar.getBoundingClientRect = () => ({left: 0, width: 200} as DOMRect);
        page.$(bar).css({width: '200px'});
        (document.getElementById('seekhead') as any).setPointerCapture = jest.fn();
    };

    test('follows a finger', async() => {
        const {page, player} = await start([]);
        measure(page);
        player.seek.mockClear();
        pointer('pointerdown', 20);
        pointer('pointermove', 100);
        await wait();
        expect(player.seek).toHaveBeenCalledWith(50);
        player.play.mockClear();
        pointer('pointerup', 100);
        await wait();
        expect(player.play).toHaveBeenCalledTimes(1);
    });

    test('stays where it is when seeking is refused', async() => {
        const {page, player} = await start([], {display: {preventseeking: 1}});
        measure(page);
        player.seek.mockClear();
        pointer('pointerdown', 20);
        pointer('pointermove', 100);
        await wait();
        expect(player.seek).not.toHaveBeenCalled();
    });
});

describe('clearing a completion', () => {
    const REFUSAL = JSON.stringify({error: 'You may not', errorcode: 'nopermission'});

    const base = (page: Page, answers: string[]) => {
        const Base = page.load('mod_interactivevideo/type/base').default;
        const sent: string[] = [];
        page.$.ajax = (request: any) => {
            sent.push(request.data.action);
            const answer = answers.shift() as string;
            window.setTimeout(() => request.success?.(answer), 0);
            return page.$.Deferred().resolve(answer).promise();
        };
        const annotation = item(11, 20, {completed: true, earned: 1, prop: JSON.stringify(TYPES[0])});
        const type = new Base({}, [annotation], 2, 3, 4, 0, 0, 10, 'html5video', false, 100, 0, 100, {}, 1, null, {}, 7, '{}', {});
        document.body.insertAdjacentHTML('beforeend', `<div id="message" class="active" data-id="11">
            <button id="refresh" data-id="11"><i></i></button><div class="modal-body">Answers</div></div>`);
        return {type, annotation, sent};
    };

    test('is done only when the server says so', async() => {
        const {page} = await start([item(11, 20)]);
        const {type} = base(page, ['{"id": 7}', REFUSAL]);
        await expect(type.deleteCompletionData(7, 11, 4)).resolves.toBe(true);
        await expect(type.deleteCompletionData(7, 11, 4)).rejects.toThrow('You may not');
    });

    test('by the learner shows the refusal of the deletion', async() => {
        const {page} = await start([item(11, 20)]);
        const {type, annotation, sent} = base(page, ['{"overallcomplete": 0}', REFUSAL]);
        (window as any).ANNOS = [annotation];
        await type.deleteProgress(annotation);
        expect(sent).toEqual(['save_progress', 'delete_own_completion_data']);
        const messages = page.toasts.map((toast) => toast.message);
        expect(messages).toContain('You may not');
        expect(messages).not.toContain('completiondatadeleted');
    });

    test('stops where the un-mark was refused', async() => {
        const {page} = await start([item(11, 20)]);
        const {type, annotation, sent} = base(page, [REFUSAL, '{"id": 7}']);
        (window as any).ANNOS = [annotation];
        await type.deleteProgress(annotation);
        expect(sent).toEqual(['save_progress']);
        expect(page.toasts.map((toast) => toast.message)).toEqual(['You may not']);
    });
});
