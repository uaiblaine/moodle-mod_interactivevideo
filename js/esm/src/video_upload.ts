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
 * The video upload panel: the five stages of docs/video-upload-pipeline.md, section 4.4, and the banners of
 * unfinished uploads.
 *
 * The panel is templates/video_upload_panel.mustache, rendered by the server with every word as a lang
 * string; this module shows one stage at a time and writes the values with textContent. The verdict is drawn as one
 * chip per rule that is on; a chip, an in-standard rule's icon and "How the upload works" share one popover, a
 * bottom sheet on a narrow screen. The strings it
 * formats with values are sent with the page by \mod_interactivevideo\local\video\upload_page::STRINGS, so
 * {@link str} reads them from M.str without a request. Callers are amd/src/mod_form.js and amd/src/fbmain.js,
 * through core/esm!; they receive the ready video through onReady and keep their save buttons in step
 * with onBlocking.
 *
 * @module     mod_interactivevideo/video_upload
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {
    ackCovers,
    barRatio,
    checkCounts,
    summaryParts,
    checkLayout,
    chipRules,
    chipState,
    chipTone,
    chunkFailure,
    fileMeta,
    firstBlocking,
    formatBytes,
    formatDuration,
    formatRelative,
    formatSpeed,
    isUploadId,
    markedParts,
    percent,
    popoverLeft,
    presetLink,
    stageForState,
    VALUE_MARK,
    verdictBadge,
} from './upload_logic';
import type {
    ChipState,
    ChunkAction,
    Measurement,
    RuleResult,
    Stage,
    SummaryPart,
    Tone,
    Verdict,
    VerdictBadgeState,
} from './upload_logic';
import {
    acknowledgeUpload,
    CHANNEL,
    checkVideo,
    discardUpload,
    fingerprint,
    heldInAnotherTab,
    listUploads,
    startUpload,
    takeOverUpload,
    uploadStatus,
    UploadRun,
} from './upload_transport';
import type {ListedSession, Progress, Session, StatusSession, WriterSession} from './upload_transport';
import {measure} from './video_measure';

declare const M: {
    util: {
        get_string: (key: string, component: string, param?: unknown) => string;
    };
};

/** What the panel hands its caller once a video is ready to be saved. */
export interface ReadyVideo {
    /** The draft item id for the form's video field. */
    draftitemid: number;
    /** The draft file URL for the preview and the form's videofile field. */
    url: string;
    /** The file name. */
    filename: string;
}

/** How a caller sets up the panel. */
export interface PanelOptions {
    /** The element the template rendered, [data-region="interactivevideo-upload"]. */
    root: HTMLElement;
    /** The video is ready: put it into the form. */
    onReady: (video: ReadyVideo) => void;
    /** Whether saving must wait, and why: a sentence, or null when saving may go on. */
    onBlocking?: (reason: string | null) => void;
}

/** How often a processing session is polled, in milliseconds. */
const POLL_MS = 3000;

/** How often a session written in another browser is polled, in milliseconds. */
const ELSEWHERE_POLL_MS = 5000;

/** Below this width the popover is a bottom sheet: Bootstrap's sm breakpoint. */
const SHEET_QUERY = '(max-width: 575.98px)';

/** What a rule's popover shows: the rule, and the closest row of the standard for its HandBrake preset. */
interface RuleDetail {
    rule: RuleResult;
    rowname: string;
}

/**
 * A string of the plugin, from M.str.
 *
 * @param key The string id.
 * @param param Its value.
 * @returns The text.
 */
const str = (key: string, param?: unknown): string => M.util.get_string(key, 'mod_interactivevideo', param);

/**
 * The message for an error a web service threw.
 *
 * @param error The rejection.
 * @returns A sentence.
 */
const errorText = (error: unknown): string => {
    if (typeof error === 'object' && error !== null && 'message' in error) {
        return String((error as {message: unknown}).message);
    }
    return String(error);
};

/**
 * The error code of a web service rejection.
 *
 * @param error The rejection.
 * @returns The code, or an empty string.
 */
const errorCode = (error: unknown): string =>
    typeof error === 'object' && error !== null && 'errorcode' in error ? String((error as {errorcode: unknown}).errorcode) : '';

/**
 * The panel of one page.
 */
export class Panel {
    private readonly root: HTMLElement;
    private readonly options: PanelOptions;
    private readonly lang: string;
    private readonly courseid: number;
    private readonly maxbytes: number;
    private readonly presetsurl: string;
    /** Where the intro and the facts sit at the choose stage: their parent, and the element after them. */
    private readonly abouthome: {parent: HTMLElement; next: Element | null};
    /** The control the popover is open from, or null while it is closed. */
    private popanchor: HTMLElement | null = null;
    /** Whether the open popover is drawn as a bottom sheet. */
    private popsheet = false;
    private stage: Stage = 'choose';
    private file: File | null = null;
    private resumeof: ListedSession | null = null;
    private shownverdict: Verdict | null = null;
    private run: UploadRun | null = null;
    private uploadid = 0;
    private lease = '';
    private timer = 0;
    private channel: BroadcastChannel | null = null;
    private following = 0;
    /** The ready session waiting for the person's tick. */
    private readystatus: StatusSession | null = null;

    /**
     * @param options The caller's options.
     */
    constructor(options: PanelOptions) {
        this.options = options;
        this.root = options.root;
        this.lang = document.documentElement.lang || 'en';
        this.courseid = Number(this.root.dataset.courseid);
        this.maxbytes = Number(this.root.dataset.maxbytes);
        this.presetsurl = this.root.dataset.presetsurl ?? '';
        const about = this.region('about');
        this.abouthome = {parent: about.parentElement as HTMLElement, next: about.nextElementSibling};
        this.wire();
        this.wirePopover();
        this.loadBanners();
        if (typeof BroadcastChannel === 'function') {
            this.channel = new BroadcastChannel(CHANNEL);
            this.channel.addEventListener('message', (e: MessageEvent<Progress>) => this.onOtherTab(e.data));
        }
    }

    /** Show the panel, at the choose stage unless an upload is under way. */
    open(): void {
        this.region('panel').hidden = false;
        if (this.stage === 'choose') {
            this.show('choose', null);
        }
        this.region('panel').scrollIntoView({block: 'nearest'});
    }

    /** Back to an empty panel, after the caller removed the video. */
    reset(): void {
        this.stop();
        this.file = null;
        this.resumeof = null;
        this.shownverdict = null;
        this.uploadid = 0;
        this.lease = '';
        this.show('choose', null);
        this.block(null);
    }

    /**
     * An element of the panel by its data-region.
     *
     * @param name The region.
     * @returns The element.
     */
    private region<T extends HTMLElement = HTMLElement>(name: string): T {
        return this.root.querySelector(`[data-region="${name}"]`) as T;
    }

    /**
     * A button of the panel by its data-action.
     *
     * @param name The action.
     * @param scope Where to look; the panel by default.
     * @returns The button.
     */
    private action(name: string, scope: ParentNode = this.region('panel')): HTMLButtonElement {
        return scope.querySelector(`[data-action="${name}"]`) as HTMLButtonElement;
    }

    /** Attach the panel's listeners. */
    private wire(): void {
        const input = this.region<HTMLInputElement>('file');
        input.addEventListener('change', () => {
            const file = input.files?.[0] ?? null;
            input.value = '';
            if (file) {
                this.chosen(file);
            }
        });
        this.region('panel').querySelectorAll('[data-action="chooseother"]').forEach((button) => {
            button.addEventListener('click', () => this.restart());
        });
        this.action('restart').addEventListener('click', () => this.restart());
        this.action('start').addEventListener('click', () => this.begin());
        this.action('retrynow').addEventListener('click', () => {
            this.region('retryline').textContent = str('uploadpanel_retrying');
            this.run?.retryNow();
        });
        this.action('discard').addEventListener('click', () => this.discardCurrent());
        this.action('continuehere').addEventListener('click', () => this.continueHere());
        this.action('usevideo').addEventListener('click', () => this.acknowledgeAndUse());
        this.region<HTMLInputElement>('ackbox').addEventListener('change', (e) => {
            this.action('start').disabled = !(e.target as HTMLInputElement).checked;
        });
        this.region<HTMLInputElement>('readyackbox').addEventListener('change', (e) => {
            this.action('usevideo').disabled = !(e.target as HTMLInputElement).checked;
        });
        this.action('details').addEventListener('click', () => this.toggleDetails());
    }

    /** Attach the popover's listeners: its controls, Escape, a press outside it, and a resize. */
    private wirePopover(): void {
        const pop = this.region('pop');
        const how = this.action('howitworks');
        how.addEventListener('click', () => this.togglePop(how, null));
        this.action('popclose', pop).addEventListener('click', () => this.closePop(true));
        this.action('popback', pop).addEventListener('click', () => this.closePop(true));
        this.region('scrim').addEventListener('click', () => this.closePop(true));
        // On the popover itself, so the Escape that closes it does not also close a dialogue around the panel.
        pop.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && this.popanchor) {
                e.preventDefault();
                e.stopPropagation();
                this.closePop(true);
            }
        });
        document.addEventListener('click', (e) => {
            const target = e.target as Node;
            if (!this.popanchor || pop.contains(target) || this.popanchor.contains(target)) {
                return;
            }
            // The focus goes back to the control unless the press gave it to something else.
            const active = document.activeElement;
            this.closePop(active === null || active === document.body || pop.contains(active));
        });
        window.addEventListener('resize', () => {
            if (this.popanchor && !this.popsheet) {
                this.placePop(this.popanchor);
            }
        });
    }

    /**
     * Show one stage and set the status label.
     *
     * @param stage The stage.
     * @param tone The label's tone, or null to hide it.
     * @param label The label's text.
     */
    private show(stage: Stage, tone: Tone | null, label = ''): void {
        if (stage !== this.stage) {
            this.closePop(false);
        }
        this.stage = stage;
        this.placeAbout(stage);
        this.root.querySelectorAll<HTMLElement>('[data-stage]').forEach((el) => {
            el.hidden = el.dataset.stage !== stage;
        });
        const status = this.region('status');
        status.hidden = tone === null;
        status.className = `interactivevideo-upload-status interactivevideo-upload-status--${tone ?? 'neutral'}`;
        status.textContent = label;
        this.region('panel').hidden = false;
    }

    /**
     * Tell the caller whether saving must wait.
     *
     * @param reason A sentence, or null.
     */
    private block(reason: string | null): void {
        this.options.onBlocking?.(reason);
    }

    /** Stop polling and sending. */
    private stop(): void {
        window.clearTimeout(this.timer);
        this.timer = 0;
        this.run?.abort();
        this.run = null;
    }

    /** Back to the choose stage, keeping the session on the server for a later resume. */
    private restart(): void {
        this.stop();
        this.file = null;
        this.resumeof = null;
        this.shownverdict = null;
        this.show('choose', null);
        this.block(null);
        this.loadBanners();
    }

    /**
     * Show a message, with the "continue here" button when the session can be taken over.
     *
     * @param text The message.
     * @param tone The label's tone.
     * @param label The label.
     * @param canTakeOver Whether to offer "continue here".
     */
    private message(text: string, tone: Tone, label: string, canTakeOver = false): void {
        this.region('message').textContent = text;
        this.action('continuehere').hidden = !canTakeOver;
        this.show('message', tone, label);
    }

    /**
     * A file was chosen: refuse another file for a resume, then check it.
     *
     * @param file The file.
     */
    private async chosen(file: File): Promise<void> {
        this.stop();
        this.file = file;
        const resume = this.resumeof;
        if (resume && (resume.filename !== file.name || resume.filesize !== file.size)) {
            this.message(str('uploadpanel_notsame_name', {expected: resume.filename, chosen: file.name}),
                'danger', str('uploadpanel_status_stopped'));
            return;
        }
        if (resume) {
            this.show('check', 'info', str('uploadpanel_status_checking'));
            this.region('checklead').textContent = str('uploadpanel_preparing');
            if ((await fingerprint(file)) !== resume.fingerprint) {
                this.message(str('uploadpanel_notsame_content'), 'danger', str('uploadpanel_status_stopped'));
                return;
            }
        }
        if (file.size > this.maxbytes) {
            this.message(str('uploadpanel_toolarge', {
                size: formatBytes(file.size, this.lang),
                max: formatBytes(this.maxbytes, this.lang),
            }), 'danger', str('uploadpanel_status_stopped'));
            return;
        }
        await this.check(file);
    }

    /**
     * Stage 1: measure in the browser and ask the server for the verdict.
     *
     * @param file The file.
     */
    private async check(file: File): Promise<void> {
        this.block(str('uploadpanel_savedisabled'));
        this.show('check', 'info', str('uploadpanel_status_checking'));
        this.resetCheck(file);
        const start = this.action('start');

        const result = await measure(file);
        this.region('checkloading').hidden = true;
        if (this.file !== file) {
            return;
        }
        if (!result.ok) {
            // Only MP4 and MOV are read here; anything else is measured by the server after the upload.
            this.region('checklead').textContent = result.reason === 'novideo'
                ? str('uploadpanel_checkreject_unreadable')
                : str('uploadpanel_checkunmeasured');
            start.hidden = result.reason === 'novideo';
            this.setChooseAction(result.reason === 'novideo');
            return;
        }
        this.fillFileRow(file, result.measurement);

        let verdict: Verdict;
        try {
            verdict = await checkVideo(this.courseid, result.measurement);
        } catch (error) {
            this.message(str('uploadpanel_failed', errorText(error)), 'danger', str('uploadpanel_status_stopped'));
            return;
        }
        if (this.file !== file) {
            return;
        }
        this.showVerdict(verdict);
    }

    /**
     * Empty the check stage for a file being measured: its row, the lead and the skeleton, nothing else.
     *
     * @param file The file.
     */
    private resetCheck(file: File): void {
        const lead = this.region('checklead');
        lead.hidden = false;
        lead.textContent = str('uploadpanel_checking', file.name);
        this.region('checkloading').hidden = false;
        this.fillFileRow(file, null);
        for (const name of ['stop', 'impact', 'checkcompact', 'checkchecks', 'ack']) {
            this.region(name).hidden = true;
        }
        this.region('checkchips').replaceChildren();
        const start = this.action('start');
        start.hidden = true;
        start.disabled = false;
        this.setChooseAction(false);
        this.shownverdict = null;
    }

    /**
     * The file row: the name, and the size, the dimensions and the frame rate once they are measured.
     *
     * @param file The file.
     * @param measurement What the browser measured, or null before it has.
     */
    private fillFileRow(file: File, measurement: Measurement | null): void {
        this.region('filename').textContent = file.name;
        const parts = [formatBytes(file.size, this.lang)];
        if (measurement && measurement.displaywidth > 0 && measurement.displayheight > 0) {
            parts.push(`${measurement.displaywidth}×${measurement.displayheight}`);
        }
        if (measurement && measurement.fps > 0) {
            const fps = new Intl.NumberFormat(this.lang, {maximumFractionDigits: 2}).format(measurement.fps);
            parts.push(str('uploadpanel_fps', fps));
        }
        this.region('filemeta').textContent = fileMeta(parts);
        this.region('filerow').hidden = false;
    }

    /**
     * "Choose another video" as the stage's main action, when nothing else can go on, or as the secondary one beside
     * the upload, with its quiet copy on the file row.
     *
     * @param primary Whether it is the main action.
     */
    private setChooseAction(primary: boolean): void {
        const main = this.region('chooseotheraction');
        main.classList.toggle('btn-primary', primary);
        main.classList.toggle('btn-outline-secondary', !primary);
        this.region('fileother').hidden = primary;
    }

    /**
     * Draw the browser's verdict on the check stage, as {@link checkLayout} decides.
     *
     * @param verdict The verdict.
     */
    private showVerdict(verdict: Verdict): void {
        const layout = checkLayout(verdict);
        const lead = this.region('checklead');
        lead.hidden = !layout.lead;
        lead.textContent = layout.lead ? this.verdictLead(verdict) : '';
        this.renderStop(verdict, layout.stop);
        this.renderImpact(verdict, layout.impact);
        this.renderChecks(verdict, 'check');
        this.renderCompact(verdict, layout.checks === 'compact');
        if (layout.checks === 'none') {
            this.region('checkchecks').hidden = true;
        }
        this.setChooseAction(layout.chooseprimary);
        const badge = verdictBadge(verdict);
        this.show('check', badge.tone, this.badgeLabel(badge.state));
        if (!layout.start) {
            return;
        }
        this.shownverdict = verdict;
        const start = this.action('start');
        start.hidden = false;
        if (layout.ack) {
            this.region('acktext').textContent = verdict.acktext;
            this.region<HTMLInputElement>('ackbox').checked = false;
            this.region('ack').hidden = false;
            start.disabled = true;
        }
    }

    /**
     * The badge's text once the verdict is in, as a literal string per state.
     *
     * @param state The state {@link verdictBadge} gave.
     * @returns The label.
     */
    private badgeLabel(state: VerdictBadgeState): string {
        switch (state) {
            case 'notchecked':
                return str('uploadpanel_status_notchecked');
            case 'instandard':
                return str('uploadpanel_status_instandard');
            case 'outside':
                return str('uploadpanel_status_outside');
            case 'blocked':
                return str('uploadpanel_status_blocked');
            default:
                return str('uploadpanel_status_notaccepted');
        }
    }

    /**
     * Why an upload failed, in words: a literal string per reason, never the raw error code.
     *
     * @param code The error code.
     * @returns The reason.
     */
    private failureReason(code: string): string {
        switch (chunkFailure(code)) {
            case 'access':
                return str('uploadpanel_failreason_access');
            case 'busy':
                return str('uploadpanel_failreason_busy');
            case 'integrity':
                return str('uploadpanel_failreason_integrity');
            case 'origin':
                return str('uploadpanel_failreason_origin');
            case 'storage':
                return str('uploadpanel_failreason_storage');
            case 'toolarge':
                return str('uploadpanel_failreason_toolarge');
            default:
                return str('uploadpanel_failreason_unknown');
        }
    }

    /**
     * The sentence above the rule rows.
     *
     * @param verdict The verdict.
     * @returns The sentence.
     */
    private verdictLead(verdict: Verdict): string {
        switch (verdict.outcome) {
            case 'pass':
                // An in-standard video with rules on has no lead: its single line says it.
                return str('uploadpanel_checknorules');
            case 'warn':
                return str('uploadpanel_checkwarn');
            case 'block':
                return verdict.canbypass ? str('uploadpanel_checkblockbypass') : str('uploadpanel_checkblock');
            default:
                return verdict.reason === 'toolarge'
                    ? str('uploadpanel_toolarge', {
                        size: formatBytes(verdict.size, this.lang),
                        max: formatBytes(verdict.maxbytes, this.lang),
                    })
                    : str('uploadpanel_checkreject_unreadable');
        }
    }

    /**
     * The stop block of a required rule that fails: which rule, this video against the standard, and the fix.
     *
     * @param verdict The verdict.
     * @param show Whether the verdict stops here.
     */
    private renderStop(verdict: Verdict, show: boolean): void {
        this.region('stop').hidden = !show;
        if (!show) {
            return;
        }
        const rule = firstBlocking(verdict.rules);
        this.region('stoptext').textContent = rule ? str('uploadpanel_stopblock', rule.name) : str('uploadpanel_checkblock');
        this.region('stopcompare').hidden = rule === null;
        this.region('stopfix').textContent = rule ? this.fixFor(rule.rule) : '';
        this.fillHandbrake('stop', rule, verdict.rowname);
        if (rule) {
            this.region('stopactual').textContent = this.withUnit(rule.rule, rule.actual);
            this.region('stopexpected').textContent = this.withUnit(rule.rule, rule.expected);
            this.region('stopexpectedcell').hidden = rule.expected === '';
        }
    }

    /**
     * The data-plan block: the two bars, and the sentence that says the same in words for every reader.
     *
     * @param verdict The verdict.
     * @param mode In full, quiet, or not shown.
     */
    private renderImpact(verdict: Verdict, mode: 'full' | 'quiet' | 'none'): void {
        const impact = this.region('impact');
        impact.hidden = mode === 'none';
        impact.classList.toggle('interactivevideo-upload-impact--quiet', mode === 'quiet');
        if (mode === 'none') {
            return;
        }
        const size = formatBytes(verdict.size, this.lang);
        const estimated = formatBytes(verdict.estimatedbytes, this.lang);
        this.region('impactsize').textContent = size;
        this.region('impactestimated').textContent = str('uploadpanel_upto', estimated);
        this.region('impactfill').style.width = `${barRatio(verdict.estimatedbytes, verdict.size)}%`;
        const lead = str('uploadpanel_impactlead', {
            size: `${VALUE_MARK}0${VALUE_MARK}`,
            estimated: `${VALUE_MARK}1${VALUE_MARK}`,
        });
        this.region('impactlead').replaceChildren(...markedParts(lead, [size, estimated]).map((part) => {
            if (!part.strong) {
                return document.createTextNode(part.text);
            }
            const strong = document.createElement('strong');
            strong.textContent = part.text;
            return strong;
        }));
    }

    /**
     * The checks' summary and one chip per rule that is on, failures first.
     *
     * @param verdict The verdict.
     * @param prefix The stage whose regions they go in: "check" or "ready".
     */
    private renderChecks(verdict: Verdict, prefix: 'check' | 'ready'): void {
        const rules = chipRules(verdict.rules);
        const counts = checkCounts(verdict.rules);
        this.region(`${prefix}summary`).textContent = summaryParts(counts).map((part) => this.summaryText(part)).join(' · ');
        this.region(`${prefix}chips`).replaceChildren(...rules.map((rule) => this.chip(rule, verdict.rowname)));
        this.region(`${prefix}checks`).hidden = rules.length === 0;
    }

    /**
     * One part of the checks' summary in words, as a literal string per kind and number.
     *
     * @param part The part.
     * @returns The text.
     */
    private summaryText(part: SummaryPart): string {
        switch (part.kind) {
            case 'meets':
                return part.one ? str('uploadpanel_countmeetsone') : str('uploadpanel_countmeets', part.count);
            case 'blocks':
                return part.one ? str('uploadpanel_countblocksone') : str('uploadpanel_countblocks', part.count);
            default:
                return part.one ? str('uploadpanel_countdiffersone') : str('uploadpanel_countdiffers', part.count);
        }
    }

    /**
     * The single line of an in-standard video: one icon button per rule checked, the sentence, and "Show details",
     * which reveals the chips.
     *
     * @param verdict The verdict.
     * @param show Whether the video is in the standard with rules on.
     */
    private renderCompact(verdict: Verdict, show: boolean): void {
        this.region('checkcompact').hidden = !show;
        if (!show) {
            return;
        }
        const rules = chipRules(verdict.rules);
        this.region('checkcompacticons').replaceChildren(...rules.map((rule) => {
            const button = this.clone('iconbutton');
            button.setAttribute('aria-label', str('uploadpanel_chipmeets', rule.name));
            this.part(button, 'icon').replaceChildren(this.icon('meets'));
            button.addEventListener('click', () => this.togglePop(button, {rule, rowname: verdict.rowname}));
            return button;
        }));
        this.region('checkcompacttext').textContent = str('uploadpanel_allmeet', rules.length);
        const details = this.action('details');
        details.setAttribute('aria-expanded', 'false');
        details.textContent = str('uploadpanel_showdetails');
        this.region('checkchecks').hidden = true;
    }

    /** "Show details" and "Hide details" on an in-standard video. */
    private toggleDetails(): void {
        const details = this.action('details');
        const open = details.getAttribute('aria-expanded') !== 'true';
        details.setAttribute('aria-expanded', String(open));
        details.textContent = open ? str('uploadpanel_hidedetails') : str('uploadpanel_showdetails');
        this.region('checkchecks').hidden = !open;
    }

    /**
     * One chip: its icon, the rule's name, the value read when it meets, and its state in words for a screen reader.
     *
     * @param rule The rule.
     * @param rowname The closest row of the standard.
     * @returns The chip.
     */
    private chip(rule: RuleResult, rowname: string): HTMLElement {
        const state = chipState(rule);
        const chip = this.clone('chip');
        chip.classList.add(`interactivevideo-upload-chip--${state}`);
        this.part(chip, 'icon').replaceChildren(this.icon(state));
        this.part(chip, 'name').textContent = rule.name;
        this.part(chip, 'value').textContent = state === 'meets' ? this.withUnit(rule.rule, rule.actual) : '';
        this.part(chip, 'state').textContent = this.stateLabel(state);
        chip.addEventListener('click', () => this.togglePop(chip, {rule, rowname}));
        return chip;
    }

    /**
     * A copy of one of the templates the panel carries.
     *
     * @param name The template's name.
     * @returns Its first element, cloned.
     */
    private clone(name: string): HTMLElement {
        const template = this.root.querySelector(`template[data-template="${name}"]`) as HTMLTemplateElement;
        return template.content.firstElementChild!.cloneNode(true) as HTMLElement;
    }

    /**
     * An element of a cloned template by its data-region.
     *
     * @param scope The clone.
     * @param name The region.
     * @returns The element.
     */
    private part(scope: HTMLElement, name: string): HTMLElement {
        return scope.querySelector(`[data-region="${name}"]`) as HTMLElement;
    }

    /**
     * The icon of a chip state, from core's pix the template rendered. Core's icon map paints two of them with a
     * Bootstrap text utility, which no plugin rule outweighs; the chip's own ink replaces it.
     *
     * @param state The state.
     * @returns The icon.
     */
    private icon(state: ChipState): Element {
        const template = this.root.querySelector('template[data-template="icons"]') as HTMLTemplateElement;
        const icon = template.content.querySelector(`[data-icon="${state}"]`)!.firstElementChild!.cloneNode(true) as Element;
        Array.from(icon.classList).filter((name) => name.startsWith('text-')).forEach((name) => icon.classList.remove(name));
        return icon;
    }

    /**
     * A chip state in words, as a literal string per state.
     *
     * @param state The state.
     * @returns The label.
     */
    private stateLabel(state: ChipState): string {
        switch (state) {
            case 'blocks':
                return str('uploadpanel_ruleblocks');
            case 'differs':
                return str('uploadpanel_rulefail');
            default:
                return str('uploadpanel_rulepass');
        }
    }

    /**
     * Open the popover from a control, or close it when it is already open from that one.
     *
     * @param anchor The control.
     * @param detail The rule to detail, or null for how the upload works.
     */
    private togglePop(anchor: HTMLElement, detail: RuleDetail | null): void {
        if (this.popanchor === anchor) {
            this.closePop(true);
            return;
        }
        this.openPop(anchor, detail);
    }

    /**
     * Open the popover under a control, or as a bottom sheet on a narrow screen, and move the focus to its title.
     *
     * @param anchor The control.
     * @param detail The rule to detail, or null for how the upload works.
     */
    private openPop(anchor: HTMLElement, detail: RuleDetail | null): void {
        this.closePop(false);
        const pop = this.region('pop');
        if (detail) {
            this.fillDetail(detail);
        } else {
            this.fillAbout();
        }
        this.popsheet = window.matchMedia(SHEET_QUERY).matches;
        pop.classList.toggle('interactivevideo-upload-pop--sheet', this.popsheet);
        this.region('scrim').hidden = !this.popsheet;
        pop.hidden = false;
        if (this.popsheet) {
            pop.style.top = '';
            pop.style.left = '';
        } else {
            this.placePop(anchor);
        }
        anchor.setAttribute('aria-expanded', 'true');
        this.popanchor = anchor;
        this.region('poptitle').focus();
    }

    /**
     * Place the popover under its control, inside the panel's width.
     *
     * @param anchor The control.
     */
    private placePop(anchor: HTMLElement): void {
        const pop = this.region('pop');
        const root = this.root.getBoundingClientRect();
        const at = anchor.getBoundingClientRect();
        pop.style.top = `${at.bottom - root.top + 6}px`;
        pop.style.left = `${popoverLeft(at.left - root.left, pop.offsetWidth, root.width)}px`;
    }

    /**
     * Close the popover.
     *
     * @param restore Whether the focus goes back to the control that opened it.
     */
    private closePop(restore: boolean): void {
        const anchor = this.popanchor;
        if (!anchor) {
            return;
        }
        this.popanchor = null;
        this.region('pop').hidden = true;
        this.region('scrim').hidden = true;
        anchor.setAttribute('aria-expanded', 'false');
        if (restore && anchor.isConnected) {
            anchor.focus();
        }
    }

    /**
     * The popover as a rule's detail: its name and state, this video against the standard, and the fix.
     *
     * @param detail The rule and the closest row.
     */
    private fillDetail({rule, rowname}: RuleDetail): void {
        const state = chipState(rule);
        this.region('popname').textContent = rule.name;
        const status = this.region('popstatus');
        status.className = `interactivevideo-upload-status interactivevideo-upload-status--${chipTone(state)}`;
        status.textContent = this.stateLabel(state);
        status.hidden = false;
        this.region('popactual').textContent = this.withUnit(rule.rule, rule.actual);
        this.region('popexpected').textContent = this.withUnit(rule.rule, rule.expected);
        this.region('popexpectedcell').hidden = rule.expected === '';
        this.region('popfix').textContent = state === 'meets' ? '' : this.fixFor(rule.rule);
        this.fillHandbrake('pop', state === 'meets' ? null : rule, rowname);
        this.region('popdetail').hidden = false;
        this.region('popabout').hidden = true;
        this.action('popback', this.region('pop')).hidden = false;
    }

    /** The popover as how the upload works: the intro and the facts, which {@link placeAbout} moved into it. */
    private fillAbout(): void {
        this.region('popname').textContent = str('uploadpanel_howitworks');
        this.region('popstatus').hidden = true;
        this.region('popdetail').hidden = true;
        this.region('popabout').hidden = false;
        this.action('popback', this.region('pop')).hidden = true;
    }

    /**
     * The intro and the facts in the panel at the choose stage, and in the popover from the check stage on, where
     * "How the upload works" opens them.
     *
     * @param stage The stage being shown.
     */
    private placeAbout(stage: Stage): void {
        const about = this.region('about');
        if (stage === 'choose') {
            this.abouthome.parent.insertBefore(about, this.abouthome.next);
        } else {
            this.region('popabout').appendChild(about);
        }
        this.action('howitworks').hidden = stage === 'choose';
    }

    /**
     * The HandBrake links under a failing bitrate's fix: the application, and the preset of the closest row, or all
     * the presets when the verdict names none.
     *
     * @param prefix Where they go: "stop" or "pop".
     * @param rule The rule shown, or null.
     * @param rowname The closest row of the standard.
     */
    private fillHandbrake(prefix: 'stop' | 'pop', rule: RuleResult | null, rowname: string): void {
        const show = rule !== null && rule.rule === 'bitrate' && !rule.passed;
        this.region(`${prefix}handbrake`).hidden = !show;
        if (!show) {
            return;
        }
        const preset = this.region<HTMLAnchorElement>(`${prefix}preset`);
        preset.href = presetLink(this.presetsurl, rowname);
        preset.textContent = rowname === ''
            ? str('uploadpanel_handbrakepresets')
            : str('uploadpanel_handbrakepreset', rowname);
    }

    /**
     * A rule's value with its unit: the evaluator writes the bitrate as a bare number of kbps.
     *
     * @param rule The rule name.
     * @param value The value, as the verdict carries it.
     * @returns The value to show.
     */
    private withUnit(rule: string, value: string): string {
        return rule === 'bitrate' && value !== '' ? str('videobitratekbps', value) : value;
    }

    /**
     * How to bring a file within one rule, as a literal string per rule.
     *
     * @param rule The rule name.
     * @returns The sentence.
     */
    private fixFor(rule: string): string {
        switch (rule) {
            case 'container':
                return str('uploadpanel_fix_container');
            case 'videocodec':
                return str('uploadpanel_fix_videocodec');
            case 'audiocodec':
                return str('uploadpanel_fix_audiocodec');
            case 'resolution':
                return str('uploadpanel_fix_resolution');
            case 'framerate':
                return str('uploadpanel_fix_framerate');
            case 'bitrate':
                return str('uploadpanel_fix_bitrate');
            case 'indexfirst':
                return str('uploadpanel_fix_indexfirst');
            case 'audiochannels':
                return str('uploadpanel_fix_audiochannels');
            case 'videoformat':
                return str('uploadpanel_fix_videoformat');
            default:
                return '';
        }
    }

    /** The person pressed "Upload this video": start or resume the session. */
    private async begin(): Promise<void> {
        const file = this.file;
        if (!file) {
            return;
        }
        this.block(str('uploadpanel_savedisabled'));
        this.show('transfer', 'brand', str('uploadpanel_status_uploading'));
        this.region('transferline').textContent = str('uploadpanel_preparing');
        this.region('transferhint').textContent = str('uploadpanel_keepopen');
        this.region('offline').hidden = true;
        this.setBar(0, file.size);
        let session: WriterSession;
        try {
            session = await startUpload(this.courseid, file, await fingerprint(file));
        } catch (error) {
            this.failed(error);
            return;
        }
        this.uploadid = session.uploadid;
        this.lease = session.lease;
        this.afterStart(session);
    }

    /**
     * Go on from what start_upload or take_over_upload returned.
     *
     * @param session The session.
     */
    private async afterStart(session: WriterSession): Promise<void> {
        this.removeBanner(session.uploadid);
        if (session.state !== 'created' && session.state !== 'uploading') {
            this.follow(session.uploadid);
            return;
        }
        if (!session.lease) {
            this.elsewhere(session);
            return;
        }
        this.send(session);
    }

    /**
     * Stage 2 and 3: send the chunks, under the tab lock.
     *
     * @param session A session whose lease this page holds.
     */
    private async send(session: WriterSession): Promise<void> {
        const file = this.file;
        if (!file) {
            return;
        }
        this.show('transfer', 'brand', str('uploadpanel_status_uploading'));
        const run = new UploadRun(file, session, {
            progress: (progress) => this.onProgress(progress),
            offline: (wait, since, received) => this.onOffline(wait, since, received),
            finished: () => this.follow(session.uploadid),
            stopped: (action, body) => this.onStopped(action, body),
        });
        this.run = run;
        const ran = await run.start();
        if (!ran && this.run === run) {
            this.run = null;
            this.elsewhere(session);
        }
    }

    /**
     * Progress from this page's run.
     *
     * @param progress Where it stands.
     */
    private onProgress(progress: Progress): void {
        if (this.stage !== 'transfer') {
            return;
        }
        this.show('transfer', 'brand', str('uploadpanel_status_uploading'));
        this.region('offline').hidden = true;
        this.setBar(progress.received, progress.total);
        this.region('transferline').textContent = this.progressLine(progress);
    }

    /**
     * The line under the bar: "412 MB of 980 MB · 3.1 Mb/s · about 25 minutes left".
     *
     * @param progress Where it stands.
     * @returns The line.
     */
    private progressLine(progress: Progress): string {
        const parts = [str('uploadpanel_progress', {
            sent: formatBytes(progress.received, this.lang),
            total: formatBytes(progress.total, this.lang),
        })];
        if (progress.speed > 0) {
            parts.push(formatSpeed(progress.speed, this.lang));
        }
        if (progress.secondsLeft !== null) {
            parts.push(str('uploadpanel_timeleft', formatDuration(progress.secondsLeft, this.lang)));
        }
        return parts.join(' · ');
    }

    /**
     * Fill the bar.
     *
     * @param done Bytes on the server.
     * @param total The file size.
     */
    private setBar(done: number, total: number): void {
        const value = percent(done, total);
        this.region('bar').setAttribute('aria-valuenow', String(value));
        this.region('fill').style.width = `${value}%`;
        this.region('pct').textContent = `${value}%`;
    }

    /**
     * Stage 3: no connection. The bar stays, the next try is announced, and after a few minutes the page says
     * that nothing is lost.
     *
     * @param wait Milliseconds to the next try.
     * @param since Milliseconds since the last written chunk.
     * @param received Bytes on the server.
     */
    private onOffline(wait: number, since: number, received: number): void {
        this.show('transfer', 'warning', str('uploadpanel_status_offline'));
        this.region('offline').hidden = false;
        this.region('retryline').textContent = str('uploadpanel_retryin', formatDuration(wait / 1000, this.lang));
        const lost = this.region('nothinglost');
        lost.hidden = since < 180000;
        lost.textContent = str('uploadpanel_nothinglost', formatBytes(received, this.lang));
    }

    /**
     * The run stopped: say why, in the words of section 4.3.
     *
     * @param action Why.
     * @param body The server's answer.
     */
    private onStopped(action: ChunkAction, body: Record<string, unknown> | null): void {
        this.run = null;
        const stopped = str('uploadpanel_status_stopped');
        switch (action) {
            case 'leaseheld':
            case 'leaselost':
                this.message(str('uploadpanel_leaselost'), 'warning', str('uploadpanel_status_elsewhere'), true);
                break;
            case 'loggedout':
                this.message(str('uploadpanel_loggedout'), 'warning', stopped);
                break;
            case 'nosession':
                this.message(str('uploadpanel_nosession'), 'danger', stopped);
                break;
            case 'forbidden':
                this.message(str('uploadpanel_forbidden'), 'danger', stopped);
                break;
            case 'notwritable':
                this.follow(this.uploadid);
                return;
            default:
                this.message(str('uploadpanel_failed', this.failureReason(String(body?.error ?? ''))), 'danger', stopped);
        }
        this.block(str('uploadpanel_savedisabled'));
    }

    /**
     * Another writer holds the lease: in another tab of this browser, or in another browser.
     *
     * @param session The session.
     */
    private async elsewhere(session: Session): Promise<void> {
        this.uploadid = session.uploadid;
        if (await heldInAnotherTab(session.uploadid)) {
            this.following = session.uploadid;
            this.message(str('uploadpanel_othertab', str('uploadpanel_progress', {
                sent: formatBytes(session.receivedbytes, this.lang),
                total: formatBytes(session.filesize, this.lang),
            })), 'info', str('uploadpanel_status_elsewhere'));
            this.pollElsewhere(session.uploadid);
            return;
        }
        this.following = 0;
        const ago = Math.max(0, Math.floor(Date.now() / 1000) - session.leaserenewed);
        if (session.leaseheld) {
            this.message(str('uploadpanel_otherbrowser', formatDuration(ago, this.lang)), 'info',
                str('uploadpanel_status_elsewhere'));
            this.pollElsewhere(session.uploadid);
        } else {
            this.message(str('uploadpanel_otherbrowserexpired', formatDuration(ago, this.lang)), 'warning',
                str('uploadpanel_status_elsewhere'), true);
        }
    }

    /**
     * Poll a session another writer holds until its lease expires or it moves past its last chunk.
     *
     * @param uploadid The session.
     */
    private pollElsewhere(uploadid: number): void {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(async() => {
            if (this.uploadid !== uploadid || this.stage !== 'message') {
                return;
            }
            try {
                const status = await uploadStatus(uploadid);
                if (status.state !== 'created' && status.state !== 'uploading') {
                    this.follow(uploadid);
                    return;
                }
                this.elsewhere(status);
            } catch {
                this.pollElsewhere(uploadid);
            }
        }, ELSEWHERE_POLL_MS);
    }

    /**
     * Progress another tab of this browser broadcast.
     *
     * @param progress Where it stands.
     */
    private onOtherTab(progress: Progress): void {
        if (!progress || !isUploadId(progress.uploadid)) {
            return;
        }
        // This page's own run posts on the same channel name, and a channel hears every other instance,
        // its own tab's included: what this page sends is not another tab's.
        if (this.run && progress.uploadid === this.uploadid) {
            return;
        }
        this.updateBanner(progress);
        if (this.following !== progress.uploadid || this.stage !== 'message') {
            return;
        }
        this.region('message').textContent = str('uploadpanel_othertab', str('uploadpanel_progress', {
            sent: formatBytes(progress.received, this.lang),
            total: formatBytes(progress.total, this.lang),
        }));
    }

    /** "Continue here": take the lease over, then send. */
    private async continueHere(): Promise<void> {
        if (!this.file) {
            // A page without the file (after a reload) needs it chosen again; the banner does that.
            this.restart();
            return;
        }
        try {
            const session = await takeOverUpload(this.uploadid);
            this.lease = session.lease;
            this.send(session);
        } catch (error) {
            if (errorCode(error) === 'uploadleaseheld') {
                this.message(errorText(error), 'info', str('uploadpanel_status_elsewhere'));
                this.pollElsewhere(this.uploadid);
                return;
            }
            this.failed(error);
        }
    }

    /** Discard the session in progress and go back to the choose stage. */
    private async discardCurrent(): Promise<void> {
        const uploadid = this.uploadid;
        this.stop();
        if (uploadid) {
            await discardUpload(uploadid).catch(() => null);
        }
        this.uploadid = 0;
        this.restart();
    }

    /**
     * Stage 4: the server is checking and storing the file; poll until it is ready or rejected.
     *
     * @param uploadid The session.
     */
    private follow(uploadid: number): void {
        this.uploadid = uploadid;
        this.run = null;
        this.block(str('uploadpanel_savedisabled'));
        this.show('processing', 'info', str('uploadpanel_status_processing'));
        let delay = POLL_MS;
        const poll = async(): Promise<void> => {
            if (this.uploadid !== uploadid || this.stage !== 'processing') {
                return;
            }
            let status: StatusSession;
            try {
                status = await uploadStatus(uploadid, this.lease);
            } catch {
                delay = Math.min(delay * 2, 30000);
                this.timer = window.setTimeout(poll, delay);
                return;
            }
            const {stage} = stageForState(status.state, false);
            if (stage === 'processing') {
                this.timer = window.setTimeout(poll, delay);
                return;
            }
            this.settled(status);
        };
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(poll, 500);
    }

    /**
     * The server has decided: ready, or not.
     *
     * @param status The session.
     */
    private settled(status: StatusSession): void {
        if (status.state === 'ready') {
            this.ready(status);
            return;
        }
        if (status.state === 'rejected') {
            this.message(str('uploadpanel_rejected', this.rejectReason(status)), 'danger', str('uploadpanel_status_stopped'));
            this.block(null);
            return;
        }
        if (status.state === 'created' || status.state === 'uploading') {
            this.message(str('uploadpanel_leaselost'), 'warning', str('uploadpanel_status_elsewhere'), true);
            return;
        }
        this.message(str('uploadpanel_nosession'), 'danger', str('uploadpanel_status_stopped'));
        this.block(null);
    }

    /**
     * Why the server refused a video, as a literal string per code.
     *
     * @param status The session.
     * @returns The reason.
     */
    private rejectReason(status: StatusSession): string {
        switch (status.errorcode) {
            case 'toolarge':
                return str('videouploadreason_toolarge', formatBytes(status.verdict?.maxbytes ?? this.maxbytes, this.lang));
            case 'unreadable':
                return str('videouploadreason_unreadable');
            default:
                return str('videouploadreason_blocked');
        }
    }

    /**
     * Stage 5: the video is in the draft area. Acknowledge the server's verdict when it asks for it, then hand
     * the draft to the caller.
     *
     * @param status The session.
     */
    private ready(status: StatusSession): void {
        this.uploadid = status.uploadid;
        if (!status.draftitemid || !status.draftfileurl) {
            this.message(str('uploadpanel_draftgone'), 'danger', str('uploadpanel_status_stopped'));
            this.block(null);
            return;
        }
        const use = this.action('usevideo');
        this.region('readychips').replaceChildren();
        this.region('readychecks').hidden = true;
        this.region('readyack').hidden = true;
        use.hidden = true;
        if (status.needsack && status.verdict) {
            if (ackCovers(this.shownverdict, status.verdict)) {
                // The box ticked before the upload named every point the server found.
                this.acknowledgeAndUse(status);
                return;
            }
            this.show('ready', 'warning', str('uploadpanel_status_ready'));
            this.region('readylead').textContent = str('uploadpanel_readyack');
            this.renderChecks(status.verdict, 'ready');
            this.region('readyacktext').textContent = status.verdict.acktext;
            this.region<HTMLInputElement>('readyackbox').checked = false;
            this.region('readyack').hidden = false;
            use.hidden = false;
            use.disabled = true;
            use.dataset.uploadid = String(status.uploadid);
            this.readystatus = status;
            this.block(str('uploadpanel_saveack'));
            return;
        }
        this.useVideo(status);
    }

    /**
     * Record the acknowledgement, then use the video.
     *
     * @param given The session; the one waiting for the tick when called from the button.
     */
    private async acknowledgeAndUse(given?: StatusSession): Promise<void> {
        const status = given ?? this.readystatus;
        if (!status) {
            return;
        }
        try {
            await acknowledgeUpload(status.uploadid);
        } catch (error) {
            this.failed(error);
            return;
        }
        this.readystatus = null;
        this.useVideo(status);
    }

    /**
     * Hand the draft to the caller.
     *
     * @param status The ready session.
     */
    private useVideo(status: StatusSession): void {
        this.show('ready', 'success', str('uploadpanel_status_ready'));
        this.region('readylead').textContent = str('uploadpanel_ready');
        this.action('usevideo').hidden = true;
        this.region('readyack').hidden = true;
        this.block(null);
        this.removeBanner(status.uploadid);
        this.options.onReady({draftitemid: status.draftitemid, url: status.draftfileurl, filename: status.filename});
    }

    /**
     * A web service refused: show its message.
     *
     * @param error The rejection.
     */
    private failed(error: unknown): void {
        const code = errorCode(error);
        if (code === 'servicerequireslogin' || code === 'invalidsesskey' || code === 'requireloginerror') {
            this.message(str('uploadpanel_loggedout'), 'warning', str('uploadpanel_status_stopped'));
            return;
        }
        this.message(str('uploadpanel_failed', errorText(error)), 'danger', str('uploadpanel_status_stopped'));
    }

    /** List the user's unfinished and unused uploads in this course as banners. */
    private async loadBanners(): Promise<void> {
        let uploads: ListedSession[];
        try {
            uploads = (await listUploads(this.courseid)).uploads;
        } catch {
            return;
        }
        const holder = this.region('banners');
        const template = this.root.querySelector('template[data-template="banner"]') as HTMLTemplateElement;
        const now = Math.floor(Date.now() / 1000);
        holder.replaceChildren(...uploads.filter((upload) => upload.uploadid !== this.uploadid).map((upload) => {
            const banner = template.content.firstElementChild!.cloneNode(true) as HTMLElement;
            banner.dataset.uploadid = String(upload.uploadid);
            this.fillBanner(banner, upload, now);
            return banner;
        }));
        for (const upload of uploads) {
            if ((upload.state === 'created' || upload.state === 'uploading') && await heldInAnotherTab(upload.uploadid)) {
                this.updateBanner({
                    uploadid: upload.uploadid,
                    received: upload.receivedbytes,
                    total: upload.filesize,
                    speed: 0,
                    secondsLeft: null,
                    state: upload.state,
                });
            }
        }
    }

    /**
     * Write one banner and wire its buttons.
     *
     * @param banner The cloned banner.
     * @param upload The session.
     * @param now The time, in seconds.
     */
    private fillBanner(banner: HTMLElement, upload: ListedSession, now: number): void {
        const text = banner.querySelector('[data-region="text"]') as HTMLElement;
        const resume = this.action('resume', banner);
        const follow = this.action('follow', banner);
        const use = this.action('use', banner);
        const discard = this.action('discard', banner);
        if (upload.state === 'ready') {
            text.textContent = str('uploadpanel_incompleteready', upload.filename);
            resume.hidden = true;
            use.hidden = false;
            discard.hidden = true;
        } else if (upload.state === 'received' || upload.state === 'processing') {
            text.textContent = str('uploadpanel_incompleteprocessing', upload.filename);
            resume.hidden = true;
            follow.hidden = false;
            discard.hidden = true;
        } else {
            text.textContent = str('uploadpanel_incomplete', {
                filename: upload.filename,
                received: formatBytes(upload.receivedbytes, this.lang),
                total: formatBytes(upload.filesize, this.lang),
                when: formatRelative(upload.timemodified - now, this.lang),
                discard: formatRelative(upload.expires - now, this.lang),
            });
        }
        resume.addEventListener('click', () => {
            this.resumeof = upload;
            this.open();
            this.region<HTMLInputElement>('file').click();
        });
        follow.addEventListener('click', () => {
            this.open();
            this.follow(upload.uploadid);
        });
        use.addEventListener('click', async() => {
            this.open();
            try {
                this.ready(await uploadStatus(upload.uploadid));
            } catch (error) {
                this.failed(error);
            }
        });
        discard.addEventListener('click', async() => {
            discard.disabled = true;
            try {
                await discardUpload(upload.uploadid);
                banner.remove();
            } catch (error) {
                discard.disabled = false;
                text.textContent = errorText(error);
            }
        });
    }

    /**
     * Show another tab's live progress on the banner of its session.
     *
     * @param progress Where it stands.
     */
    private updateBanner(progress: Progress): void {
        if (!isUploadId(progress.uploadid)) {
            return;
        }
        const banner = this.region('banners').querySelector(`[data-uploadid="${progress.uploadid}"]`);
        if (!banner) {
            return;
        }
        (banner.querySelector('[data-region="text"]') as HTMLElement).textContent =
            str('uploadpanel_othertab', str('uploadpanel_progress', {
                sent: formatBytes(progress.received, this.lang),
                total: formatBytes(progress.total, this.lang),
            }));
        this.action('resume', banner).hidden = true;
        this.action('discard', banner).hidden = true;
    }

    /**
     * Remove a session's banner.
     *
     * @param uploadid The session.
     */
    private removeBanner(uploadid: number): void {
        this.region('banners').querySelector(`[data-uploadid="${uploadid}"]`)?.remove();
    }
}

/**
 * Set up the panel the template rendered.
 *
 * @param options The caller's options.
 * @returns The panel.
 */
export const init = (options: PanelOptions): Panel => new Panel(options);

export default {init};
