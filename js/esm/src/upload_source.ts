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
 * The upload panel of a video source: the module the server named, loaded and handed what the activity shares.
 *
 * The server wraps a source's panel in a holder (classes/local/videosource/upload.php) that names the source's type and
 * its module. The module is loaded through the import map and given the panel's element, the form's callbacks and a kit
 * of this plugin's own code: the browser's measurement of a file and the guard that keeps the page open while an upload
 * runs. docs/upload-interface.md is the contract.
 *
 * @module     mod_interactivevideo/upload_source
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** A video a source's panel puts into the activity form. */
export interface SourceVideo {
    /** The source's type, which the activity stores; the holder's, whatever the module said. */
    provider: string;
    /** The URL the activity stores. */
    embedurl: string;
    /** Values for hidden fields the source added to the form, by name. */
    fields: Record<string, string>;
    /** The video's title. */
    title: string;
    /** The file name, or the title for a video that was not uploaded from this page. */
    filename: string;
    /** Seconds, as the browser measured them; 0 when unknown. */
    duration: number;
    /** Whether the service can play it yet. */
    playable: boolean;
}

/** What the form hands a source's panel. */
export interface SourcePanelOptions {
    /** The panel's element, [data-region="interactivevideo-upload"]. */
    root: HTMLElement;
    /** A video is ready: put it into the form. */
    onReady: (video: SourceVideo) => void;
    /** Whether saving must wait, and why: a sentence, or null when saving may go on. */
    onBlocking?: (reason: string | null) => void;
    /** The video handed over before is gone: take it out of the form. */
    onWithdrawn?: () => void;
}

/** A panel the form can open. */
export interface SourcePanel {
    /** Open the panel. */
    open(): void;
    /** Forget the video handed over: the form's delete button took it out. */
    reset(): void;
}

/** This plugin's own code a source's panel is handed, so that the checks stay the activity's. */
export interface UploadKit {
    /** Measure a chosen file in the browser (js/esm/src/video_measure.ts). */
    measure: (file: File) => Promise<unknown>;
    /** The guard that asks before the page is left while an upload runs (js/esm/src/upload_transport.ts). */
    PageGuard: new () => {hold(): void; release(): void};
}

/** What a source's module exports. */
interface SourceModule {
    init?: (options: SourcePanelOptions, kit: UploadKit) => SourcePanel;
}

/** How a module is imported; the browser's import() outside tests. */
export type Importer = (specifier: string) => Promise<unknown>;

/** A module the import map serves for a plugin: @moodle/lms/<component>/<path>. */
const SPECIFIER = /^@moodle\/lms\/[a-z][a-z0-9_]*\/[A-Za-z0-9_]+(?:\/[A-Za-z0-9_]+)*$/;

/** A source's type, as the activity stores it. */
const TYPE = /^[a-z][a-z0-9_]*$/;

/**
 * The hidden fields of the activity form that a source's panel never fills: core's (moodleform_mod), and this plugin's
 * own, which the form sets from the video itself. A source names only fields its own form part added.
 */
const FORM_FIELDS = new Set([
    'add', 'beforemod', 'course', 'coursemodule', 'endassist', 'endtime', 'instance', 'module', 'modulename', 'return',
    'section', 'sesskey', 'showonly', 'source', 'sr', 'startassist', 'starttime', 'totaltime', 'type', 'update', 'video',
    'videofile', 'videourl',
]);

/**
 * The fields a source hands the form, without the ones that are not its to fill.
 *
 * @param fields The fields the source's panel named.
 * @returns The fields the form may fill, each value as text.
 */
export const sourceFields = (fields: Record<string, unknown> | undefined): Record<string, string> => {
    const kept: Record<string, string> = {};
    Object.entries(fields ?? {}).forEach(([name, value]) => {
        if (TYPE.test(name) && !name.startsWith('mform_') && !FORM_FIELDS.has(name)) {
            kept[name] = String(value);
        }
    });
    return kept;
};

/**
 * The holder of a source's panel around a panel's element, or null for this plugin's own panels.
 *
 * @param root The panel's element.
 * @returns The holder.
 */
export const sourceHolder = (root: HTMLElement): HTMLElement | null =>
    root.closest<HTMLElement>('[data-region="interactivevideo-uploadsource"]');

/**
 * The browser's import(). The specifier is a variable so neither tsc nor core's build resolves it.
 *
 * @param specifier The module.
 * @returns The module's exports.
 */
const browserImport: Importer = (specifier: string): Promise<unknown> => import(/* WebpackIgnore: true */ specifier);

/**
 * Load the module a holder names and set its panel up.
 *
 * The module and the type come from the server, which names only a source the administrator ticked, of the module's
 * own plugin. A holder that names anything else, or a module without init(), sets nothing up.
 *
 * @param holder The holder.
 * @param options The form's callbacks.
 * @param kit This plugin's code the panel is handed.
 * @param importer How the module is imported.
 * @returns The panel.
 */
export const loadSourcePanel = async(
    holder: HTMLElement,
    options: SourcePanelOptions,
    kit: UploadKit,
    importer: Importer = browserImport,
): Promise<SourcePanel> => {
    const specifier = holder.dataset.module ?? '';
    const type = holder.dataset.type ?? '';
    if (!SPECIFIER.test(specifier) || !TYPE.test(type)) {
        throw new Error(`mod_interactivevideo: no upload module for the video source "${type}"`);
    }
    const module = await importer(specifier) as SourceModule;
    if (typeof module?.init !== 'function') {
        throw new Error(`mod_interactivevideo: ${specifier} has no init()`);
    }
    return module.init({
        ...options,
        // The type the activity stores is the one the server chose the panel for, not one the module names.
        onReady: (video: SourceVideo) => options.onReady({...video, provider: type, fields: sourceFields(video.fields)}),
    }, kit);
};
