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
 * Runs the plugin's AMD modules (amd/src) in a test, with core's part of the page replaced by stand-ins.
 *
 * jQuery and Bootstrap are the ones core ships. The modules are read from their sources, so a test of a change needs
 * no build, and a mutation of a source reaches the test.
 *
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {existsSync, readFileSync, readdirSync} from 'fs';
import {join} from 'path';
import * as ts from 'typescript';

export interface Page {
    /** jQuery, as the modules got it. */
    $: any;
    /** Bootstrap, as the modules got it. */
    bootstrap: any;
    /** The export of an AMD module. */
    load: (id: string) => any;
    /** What was added as a toast. */
    toasts: {message: string; config: any}[];
    /** What core/ajax was asked. */
    calls: any[];
    /** The answer to the next core/ajax calls. */
    answer: (respond: (call: any) => Promise<unknown>) => void;
    /** Modules require() refuses to load. */
    missing: Set<string>;
    /** Module ids of the test's own. */
    modules: Record<string, any>;
}

const PLUGIN = join(__dirname, '../../..');

/**
 * The source file of an AMD module of this plugin.
 *
 * @param id The module id.
 * @returns The path, or null for a module that is not the plugin's.
 */
const sourceOf = (id: string): string | null => {
    const match = /^(mod_interactivevideo|ivplugin_([a-z]+))\/(.+)$/.exec(id);
    if (!match) {
        return null;
    }
    const file = join(PLUGIN, match[2] ? `plugins/${match[2]}` : '.', 'amd/src', `${match[3]}.js`);
    return existsSync(file) ? file : null;
};

/** Let every settled promise and due timer run. */
export const settle = async(ms = 0): Promise<void> => {
    await new Promise((resolve) => {
        window.setTimeout(resolve, ms);
    });
    for (let i = 0; i < 20; i++) {
        await Promise.resolve();
    }
};

/** Let the page work until something holds, for ten seconds at most: a loaded machine takes longer than any fixed time. */
export const until = async(holds: () => boolean): Promise<void> => {
    const end = Date.now() + 10000;
    while (!holds() && Date.now() < end) {
        await settle(20);
    }
};

/**
 * Take away after each test what it bound to the document, which outlives the page it was on.
 */
export const isolatePages = (): void => {
    let removers: (() => void)[] = [];
    beforeEach(() => {
        const add = document.addEventListener as (...args: unknown[]) => void;
        const remove = document.removeEventListener as (...args: unknown[]) => void;
        jest.spyOn(document, 'addEventListener').mockImplementation((...args: unknown[]) => {
            add.apply(document, args);
            removers.push(() => remove.apply(document, args));
        });
        jest.spyOn(document, 'hasFocus').mockReturnValue(true);
        jest.spyOn(window.console, 'error').mockImplementation(() => undefined);
    });
    afterEach(() => {
        removers.forEach((remove) => remove());
        removers = [];
        jest.restoreAllMocks();
    });
};

/**
 * A page with the plugin's modules on it.
 *
 * @param html The body's markup.
 * @param withInterface Whether Bootstrap found jQuery when it evaluated, and so registered its jQuery interface.
 * @returns The page.
 */
export const openPage = (html: string, withInterface = false): Page => {
    const global = window as any;
    document.body.innerHTML = html;
    document.body.className = 'bs-5 path-mod-interactivevideo';
    const folder = join(process.cwd(), 'public/lib/jquery');
    const file = readdirSync(folder).find((name) => /^jquery-[\d.]+\.js$/.test(name)) as string;
    jest.resetModules();
    delete global.jQuery;
    const $ = require(join(folder, file));
    if (withInterface) {
        global.jQuery = $;
    }
    const bootstrap = require('bootstrap');
    $.fx.off = true;
    // The parts of jQuery UI the player calls.
    $.fn.draggable = $.fn.resizable = function() {
        return this;
    };
    const page: Page = {
        $, bootstrap, toasts: [], calls: [], missing: new Set(), modules: {},
        load: (id) => load(id),
        answer: (next) => {
            respond = next;
        },
    };
    let respond: (call: any) => Promise<unknown> = () => Promise.resolve({html: '<p>Content</p>'});
    const getString = (key: string, component: string, a?: unknown) =>
        Promise.resolve(a === undefined ? key : `${key}:${String(a)}`);
    const hidden = 'modal:hidden';

    /** Core's modal, as far as this plugin sees it: Escape and a hidden event reach it as they reach core's. */
    class Modal {
        root: any;
        static create(config: any) {
            return Promise.resolve(new Modal(config));
        }
        constructor(config: any) {
            this.root = $(`<div class="modal" role="dialog" aria-labelledby="core-title"><div class="modal-dialog" tabindex="0">
                <div class="modal-content"><div class="modal-header"><h2 id="core-title">${config.title ?? ''}</h2></div>
                <div class="modal-body">${config.body ?? ''}</div></div></div></div>`);
            this.root.on('keydown', (e: KeyboardEvent) => {
                if (e.key === 'Escape') {
                    this.destroy();
                }
            });
        }
        getRoot() {
            return this.root;
        }
        show() {
            $('body').append(this.root);
            this.root.addClass('show').trigger('modal:shown');
        }
        hide() {
            this.root.trigger(hidden);
        }
        destroy() {
            const root = this.root;
            if (root.data('destroyed')) {
                return;
            }
            root.data('destroyed', true);
            this.hide();
            root.remove();
        }
    }

    const core: Record<string, any> = {
        'jquery': $,
        'bootstrap': bootstrap,
        'core/str': {
            get_string: getString,
            getString,
            get_strings: (requests: {key: string; component: string}[]) =>
                Promise.all(requests.map(({key, component}) => getString(key, component))),
        },
        'core/event_dispatcher': {
            dispatchEvent: (name: string, detail: unknown = {}, target: EventTarget = document) => {
                const event = new CustomEvent(name, {bubbles: true, cancelable: true, detail});
                target.dispatchEvent(event);
                return event;
            },
        },
        'core/toast': {
            add: (message: string, config: unknown) => page.toasts.push({message, config}),
        },
        'core/ajax': {
            call: (calls: unknown[]) => calls.map((call) => {
                page.calls.push(call);
                return respond(call);
            }),
        },
        'core/modal_events': {shown: 'modal:shown', hidden, destroyed: 'modal:destroyed', outsideClick: 'modal:outsideClick'},
        'core/modal': Modal,
        'core/notification': {
            addNotification: jest.fn(), exception: jest.fn(), saveCancel: jest.fn(), deleteCancelPromise: () => Promise.resolve(),
        },
        'core/templates': {
            render: (name: string, context: any) => Promise.resolve(name.endsWith('messagetitle')
                ? `${context.title ? `<h5 id="modal-title-${context.id}">${context.title}</h5>` : ''}
                    <button id="refresh" data-id="${context.id}"></button>
                    <button class="interaction-dismiss" id="close-${context.id}" data-id="${context.id}"></button>` : ''),
        },
        'core_form/modalform': class {},
        'core_filters/events': {notifyFilterContentUpdated: jest.fn()},
        'mod_interactivevideo/quickform': () => null,
    };

    const loaded: Record<string, any> = {};
    const load = (id: string): any => {
        if (id in page.modules) {
            return page.modules[id];
        }
        // The vendored libraries extend jQuery; a test that needs one of their methods puts its own there.
        if (id.includes('/libraries/')) {
            return {};
        }
        if (id.startsWith('./')) {
            return load(id.replace('./', 'mod_interactivevideo/'));
        }
        if (id in core) {
            return core[id];
        }
        if (id in loaded) {
            return loaded[id].exports;
        }
        const path = sourceOf(id);
        if (path === null) {
            throw new Error(`The test page has no module ${id}`);
        }
        const module = loaded[id] = {exports: {} as any};
        const code = ts.transpileModule(readFileSync(path, 'utf8'), {
            compilerOptions: {
                allowJs: true, esModuleInterop: true, module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022,
            },
        }).outputText;
        const define = (ids: string[], factory: (...parts: unknown[]) => unknown) => {
            module.exports = factory(...ids.map(load));
        };
        // RequireJS's own require() as the modules call it, with its error callback.
        const require = (ids: string | string[], callback?: (...parts: unknown[]) => void, errback?: (error: Error) => void) => {
            if (typeof ids === 'string') {
                return load(ids);
            }
            const lost = ids.find((one) => page.missing.has(one));
            window.setTimeout(() => {
                if (lost) {
                    errback?.(new Error(`Script error for "${lost}"`));
                } else {
                    callback?.(...ids.filter((one) => !one.startsWith('theme_boost/')).map((one) => {
                        const exported = load(one);
                        return exported.default ?? exported;
                    }));
                }
            }, 0);
            return null;
        };
        new Function('exports', 'module', 'require', 'define', code)(module.exports, module, require, define);
        return module.exports;
    };
    return page;
};
