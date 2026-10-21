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
 * The report's export buttons: a file the server streams, or a file this tab builds from chunks.
 *
 * Up to reportexportsyncmax learners the server streams the file (report_export.php). It is fetched as a
 * blob rather than posted, because a form post gives the page no sign of when the file is ready, so the
 * buttons could not show they are working nor come back afterwards. Above the limit the export is bound
 * to this tab: it reads the learners from mod_interactivevideo_get_report_export_chunk, 5,000 at a time,
 * writes the CSV or XLSX here and downloads it. Nothing is stored on the server, and a closed tab leaves
 * nothing behind. mod_flexbook's report uses this module too: its page names its own chunk service and
 * the id that service takes on the form (report_export::template_context()).
 *
 * The header and data cells arrive escaped against formulas (report_export::chunk() and get_columns()),
 * and are written verbatim.
 *
 * @module     mod_interactivevideo/report_tab_export
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {get_string as getString} from 'core/str';
import JSZip from './libraries/jszip';

/**
 * Rows asked for per call: the service's cap, report_export::CHUNK_SIZE.
 *
 * @type {number}
 */
export const CHUNK_SIZE = 5000;

/**
 * Above this estimate of the memory a file needs while this tab builds it, the tab warns before going on.
 *
 * @type {number}
 */
export const MEMORY_WARNING_BYTES = 256 * 1024 * 1024;

/**
 * The memory one cell costs while the file is built, by format, in bytes.
 *
 * Measured in Node 22 (V8, the engine of Chrome) building files exactly as below from chunks parsed out
 * of JSON, with 15 report-like cells a row: the CSV peaked 139 MB over its baseline at 200,000 rows and
 * 165 MB at 400,000 (29-48 bytes a cell, mostly collectable chunk strings); the XLSX peaked 307 MB at
 * 100,000 rows and 517 MB at 200,000 (181 bytes a cell: the sheet as a Blob, the copy JSZip reads, and
 * its output). Rounded up, so the estimate errs towards warning.
 *
 * @type {Object}
 */
export const BYTES_PER_CELL = {csv: 50, excel: 190};

/**
 * How long an object URL outlives the click that hands it to the download.
 *
 * @type {number}
 */
const REVOKE_DELAY_MS = 30000;

/** @type {Object} The media type of each format's file. */
const MIME = {
    csv: 'text/csv;charset=utf-8',
    excel: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
};

/** @type {Object} The extension of each format's file. */
const EXTENSION = {csv: '.csv', excel: '.xlsx'};

/** @type {string} The service the tab-bound export reads when the page names none. */
const CHUNK_SERVICE = 'mod_interactivevideo_get_report_export_chunk';

/** @type {string} The XML declaration every part of the XLSX package starts with. */
const XML_DECLARATION = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n';

/** @type {string} The spreadsheet namespace. */
const SHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

/** @type {string} The package relationships namespace. */
const PACKAGE_RELS_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

/** @type {string} The office document relationship types' prefix. */
const DOCUMENT_RELS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

/** @type {Object} The fixed parts of a one-sheet XLSX package, by path. */
const XLSX_PARTS = {
    '[Content_Types].xml': XML_DECLARATION
        + '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        + '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        + '<Default Extension="xml" ContentType="application/xml"/>'
        + '<Override PartName="/xl/workbook.xml"'
        + ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        + '<Override PartName="/xl/worksheets/sheet1.xml"'
        + ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        + '<Override PartName="/xl/styles.xml"'
        + ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        + '</Types>',
    '_rels/.rels': XML_DECLARATION
        + `<Relationships xmlns="${PACKAGE_RELS_NS}">`
        + `<Relationship Id="rId1" Type="${DOCUMENT_RELS}/officeDocument" Target="xl/workbook.xml"/>`
        + '</Relationships>',
    'xl/workbook.xml': XML_DECLARATION
        + `<workbook xmlns="${SHEET_NS}" xmlns:r="${DOCUMENT_RELS}">`
        + '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
    'xl/_rels/workbook.xml.rels': XML_DECLARATION
        + `<Relationships xmlns="${PACKAGE_RELS_NS}">`
        + `<Relationship Id="rId1" Type="${DOCUMENT_RELS}/worksheet" Target="worksheets/sheet1.xml"/>`
        + `<Relationship Id="rId2" Type="${DOCUMENT_RELS}/styles" Target="styles.xml"/>`
        + '</Relationships>',
    'xl/styles.xml': XML_DECLARATION
        + `<styleSheet xmlns="${SHEET_NS}">`
        + '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
        + '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        + '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        + '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        + '<cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>'
        + '</styleSheet>',
};

/**
 * One CSV cell: quoted when it holds a quote, a comma or a line break, as core's CSV writer does.
 *
 * @param {string} value The cell.
 * @returns {string}
 */
const csvCell = (value) => (/[",\r\n]/.test(value) ? `"${value.replace(/"/g, '""')}"` : value);

/**
 * One CSV line.
 *
 * @param {Array} cells The cells.
 * @returns {string}
 */
const csvLine = (cells) => cells.map(csvCell).join(',') + '\n';

/**
 * Text as XML character data: the three markup characters escaped and the characters XML 1.0 forbids
 * dropped, since one of them in a learner's text would make the whole workbook unreadable.
 *
 * @param {string} value The text.
 * @returns {string}
 */
const xmlText = (value) => value
    .replace(/[^\t\n\r\u0020-\uFFFD]/g, '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');

/**
 * One XLSX cell, as an inline string. Every cell is written, an empty one too, because the cells carry
 * no reference and take their column from their position in the row. Whitespace at an edge is kept only
 * where xml:space says so, which is written only there: on every cell it would add a ninth to the sheet.
 *
 * @param {string} value The cell.
 * @returns {string}
 */
const xlsxCell = (value) => {
    if (value === '') {
        return '<c/>';
    }
    const space = /^\s|\s$/.test(value) ? ' xml:space="preserve"' : '';
    return `<c t="inlineStr"><is><t${space}>${xmlText(value)}</t></is></c>`;
};

/**
 * The CSV file, built one chunk at a time.
 *
 * Each chunk leaves the JavaScript heap as a Blob as soon as it is written, which the browser may hold
 * outside it, so the rows of only one chunk are ever strings at once.
 */
class CsvWriter {
    /**
     * Start the file with its header row.
     *
     * @param {Array} columns The headers.
     */
    constructor(columns) {
        // The byte order mark tells a spreadsheet the file is UTF-8, as core's CSV writer does.
        this.parts = ['\uFEFF' + csvLine(columns)];
    }

    /**
     * Write a chunk's rows.
     *
     * @param {Array} rows Lists of cells.
     */
    add(rows) {
        this.parts.push(new Blob([rows.map(csvLine).join('')]));
    }

    /**
     * The finished file.
     *
     * @returns {Promise<Blob>}
     */
    finish() {
        return Promise.resolve(new Blob(this.parts, {type: MIME.csv}));
    }
}

/**
 * The XLSX file: one sheet of inline strings, built one chunk at a time and zipped at the end.
 */
class XlsxWriter {
    /**
     * Start the sheet with its header row.
     *
     * @param {Array} columns The headers.
     */
    constructor(columns) {
        this.rownumber = 0;
        this.parts = [XML_DECLARATION + `<worksheet xmlns="${SHEET_NS}"><sheetData>` + this.row(columns)];
    }

    /**
     * One row of the sheet.
     *
     * @param {Array} cells The cells.
     * @returns {string}
     */
    row(cells) {
        this.rownumber++;
        return `<row r="${this.rownumber}">${cells.map(xlsxCell).join('')}</row>`;
    }

    /**
     * Write a chunk's rows.
     *
     * @param {Array} rows Lists of cells.
     */
    add(rows) {
        this.parts.push(new Blob([rows.map((cells) => this.row(cells)).join('')]));
    }

    /**
     * The finished workbook.
     *
     * @returns {Promise<Blob>}
     */
    finish() {
        this.parts.push('</sheetData></worksheet>');
        const zip = new JSZip();
        // No folder entries: an XLSX package holds its parts alone, and JSZip would add one per directory.
        const options = {createFolders: false};
        Object.entries(XLSX_PARTS).forEach(([path, content]) => zip.file(path, content, options));
        zip.file('xl/worksheets/sheet1.xml', new Blob(this.parts), options);
        this.parts = [];
        return zip.generateAsync({
            type: 'blob',
            mimeType: MIME.excel,
            compression: 'DEFLATE',
            compressionOptions: {level: 6},
        });
    }
}

/**
 * The memory a file of this size needs while this tab builds it, estimated from the measured cost of a cell.
 *
 * @param {number} learners The rows, without the header.
 * @param {number} columns The columns.
 * @param {string} format csv or excel.
 * @returns {number} Bytes.
 */
export const estimateBytes = (learners, columns, format) => (learners + 1) * columns * (BYTES_PER_CELL[format] || 0);

/**
 * A number as the page's language writes it.
 *
 * @param {number} value The number.
 * @returns {string}
 */
const formatNumber = (value) => {
    try {
        return Number(value).toLocaleString(document.documentElement.lang || undefined);
    } catch (e) {
        return String(value);
    }
};

/**
 * The file name a Content-Disposition header gives, preferring its UTF-8 form.
 *
 * @param {string} header The header.
 * @returns {string} The name, or an empty string.
 */
const filenameFromDisposition = (header) => {
    let raw = '';
    const extended = /filename\*\s*=\s*UTF-8''([^;]+)/i.exec(header);
    const plain = /filename\s*=\s*"([^"]*)"/i.exec(header);
    if (extended) {
        raw = extended[1].trim();
    } else if (plain) {
        raw = plain[1];
    }
    try {
        return decodeURIComponent(raw);
    } catch (e) {
        return raw;
    }
};

/**
 * Hand a file to the browser's download.
 *
 * @param {Blob} blob The file.
 * @param {string} filename Its name.
 */
const save = (blob, filename) => {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    link.hidden = true;
    document.body.append(link);
    link.click();
    link.remove();
    // Not revoked in the same task as the click, which can cancel the download in some browsers.
    setTimeout(() => URL.revokeObjectURL(url), REVOKE_DELAY_MS);
};

/**
 * Show the progress region's text.
 *
 * @param {Object} ui The export's elements.
 * @param {string} text The text.
 */
const setStatus = (ui, text) => {
    ui.status.textContent = text;
};

/**
 * Lock or release the export: the buttons, and the progress region with its spinner.
 *
 * @param {Object} ui The export's elements.
 * @param {boolean} busy Whether an export runs.
 */
const setBusy = (ui, busy) => {
    ui.buttons.forEach((button) => {
        button.disabled = busy;
    });
    ui.progress.classList.toggle('d-none', !busy);
    ui.progress.classList.toggle('d-flex', busy);
    ui.spinner.classList.remove('d-none');
    ui.proceed.classList.add('d-none');
    setStatus(ui, ui.initialstatus);
};

/**
 * Show an export's failure and leave the buttons to the caller to release.
 *
 * @param {Object} error What went wrong: a web service exception carries its own message.
 * @returns {Promise<void>}
 */
const showError = async(error) => {
    const text = error && error.errorcode && error.message
        ? error.message
        : await getString('reportexportfailed', 'mod_interactivevideo');
    const message = document.createElement('div');
    message.textContent = text;
    Notification.addNotification({message: message.innerHTML, type: 'error'});
};

/**
 * Ask before building a file that needs a lot of memory.
 *
 * @param {Object} ui The export's elements.
 * @param {Object} state The export's state.
 * @param {number} learners The learners in the export.
 * @param {number} bytes The estimate.
 * @returns {Promise<boolean>} Whether to go on.
 */
const confirmLarge = async(ui, state, learners, bytes) => {
    setStatus(ui, await getString('reportexportlarge', 'mod_interactivevideo', {
        learners: formatNumber(learners),
        megabytes: formatNumber(Math.ceil(bytes / (1024 * 1024))),
    }));
    ui.spinner.classList.add('d-none');
    ui.proceed.classList.remove('d-none');
    const proceed = await new Promise((resolve) => {
        state.answer = resolve;
    });
    state.answer = null;
    ui.proceed.classList.add('d-none');
    ui.spinner.classList.remove('d-none');
    return proceed && !state.cancelled;
};

/**
 * Fetch the file the server streams, as a blob, and save it under the name the server gives.
 *
 * @param {HTMLFormElement} form The export form.
 * @param {Object} state The export's state.
 * @param {string} format csv or excel.
 * @returns {Promise<void>}
 */
const serverExport = async(form, state, format) => {
    state.controller = new AbortController();
    const body = new FormData(form);
    body.set('format', format);
    const response = await fetch(form.action, {
        method: 'POST',
        body,
        credentials: 'same-origin',
        signal: state.controller.signal,
    });
    const disposition = response.headers.get('Content-Disposition') || '';
    // An error page, a refusal or the login page comes back as a page, not as an attachment.
    if (!response.ok || !/^\s*attachment/i.test(disposition)) {
        throw new Error('Not an export');
    }
    const blob = await response.blob();
    if (state.cancelled) {
        return;
    }
    save(blob, filenameFromDisposition(disposition) || 'report' + EXTENSION[format]);
};

/**
 * Build the file in this tab from the server's chunks, then save it.
 *
 * @param {HTMLFormElement} form The export form.
 * @param {Object} ui The export's elements.
 * @param {Object} state The export's state.
 * @param {string} format csv or excel.
 * @returns {Promise<void>}
 */
const tabExport = async(form, ui, state, format) => {
    // The module's own service and activity id: the two modules key their services by different ids.
    const service = form.dataset.chunkservice || CHUNK_SERVICE;
    const args = {
        [form.dataset.chunkidparam || 'instanceid']: Number(form.dataset.chunkid || form.dataset.instanceid),
        groupid: Number(form.dataset.groupid),
        cursor: 0,
        chunksize: CHUNK_SIZE,
    };
    let writer = null;
    let filename = '';
    let total = 0;
    let written = 0;
    let done = false;
    while (!done) {
        const chunk = await Ajax.call([{methodname: service, args}])[0];
        // Cancel takes effect between chunks: the request in flight is let finish and its rows dropped.
        if (state.cancelled) {
            return;
        }
        if (!writer) {
            total = chunk.total;
            filename = chunk.filename;
            const bytes = estimateBytes(total, chunk.columns.length, format);
            if (bytes > MEMORY_WARNING_BYTES && !(await confirmLarge(ui, state, total, bytes))) {
                return;
            }
            writer = format === 'excel' ? new XlsxWriter(chunk.columns) : new CsvWriter(chunk.columns);
        }
        writer.add(chunk.rows);
        written += chunk.rows.length;
        args.cursor = chunk.nextcursor;
        done = chunk.done;
        // A learner enrolled since the count makes the rows outgrow the total; the figure never goes backwards.
        setStatus(ui, await getString('reportexportprogress', 'mod_interactivevideo', {
            done: formatNumber(written),
            total: formatNumber(Math.max(total, written)),
        }));
    }
    setStatus(ui, await getString('reportexportbuilding', 'mod_interactivevideo'));
    const blob = await writer.finish();
    if (state.cancelled) {
        return;
    }
    save(blob, (filename || 'report') + EXTENSION[format]);
};

/**
 * Run one export, from the click to the download or the error.
 *
 * @param {HTMLFormElement} form The export form.
 * @param {Object} ui The export's elements.
 * @param {Object} state The export's state.
 * @param {string} format csv or excel.
 * @returns {Promise<void>}
 */
const start = async(form, ui, state, format) => {
    // A second click while an export runs is dropped, not queued: a double click lands before the repaint.
    if (state.busy) {
        return;
    }
    state.busy = true;
    state.cancelled = false;
    // Feedback before any request: a click that shows nothing within two seconds gets clicked again.
    setBusy(ui, true);
    try {
        if (form.dataset.tabexport === '1') {
            await tabExport(form, ui, state, format);
        } else {
            await serverExport(form, state, format);
        }
    } catch (error) {
        if (!state.cancelled) {
            await showError(error);
        }
    } finally {
        state.busy = false;
        state.controller = null;
        setBusy(ui, false);
    }
};

/**
 * Stop the export that runs: abort the server's stream, or stop asking for chunks.
 *
 * @param {Object} state The export's state.
 */
const cancel = (state) => {
    state.cancelled = true;
    if (state.controller) {
        state.controller.abort();
    }
    if (state.answer) {
        state.answer(false);
    }
};

/**
 * Take over the export form of the report page.
 *
 * @param {HTMLElement|null} region The reportexport region.
 */
export const init = (region) => {
    const form = region ? region.querySelector('[data-region="reportexport-form"]') : null;
    if (!form || form.dataset.initialised === '1') {
        return;
    }
    form.dataset.initialised = '1';
    const ui = {
        buttons: Array.from(form.querySelectorAll('button[name="format"]')),
        progress: region.querySelector('[data-region="reportexport-progress"]'),
        spinner: region.querySelector('[data-region="reportexport-spinner"]'),
        status: region.querySelector('[data-region="reportexport-status"]'),
        proceed: region.querySelector('[data-action="reportexport-continue"]'),
        cancel: region.querySelector('[data-action="reportexport-cancel"]'),
    };
    ui.initialstatus = ui.status.textContent.trim();
    const state = {busy: false, cancelled: false, controller: null, answer: null};

    form.addEventListener('click', (e) => {
        const button = e.target.closest('button[name="format"]');
        if (!button) {
            return;
        }
        e.preventDefault();
        start(form, ui, state, button.value);
    });
    // Any other submission takes the same path, never a plain post whose end the page cannot see.
    form.addEventListener('submit', (e) => e.preventDefault());
    ui.cancel.addEventListener('click', () => cancel(state));
    ui.proceed.addEventListener('click', () => {
        if (state.answer) {
            state.answer(true);
        }
    });
};
