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
 * Base reporting module for interactivevideo and flexbook.
 *
 * @module     mod_interactivevideo/report_base
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import $ from 'jquery';
import Ajax from 'core/ajax';
import {add as addToast} from 'core/toast';
import ModalEvents from 'core/modal_events';
import {get_string as getString} from 'core/str';
import {spreadsheetSafe} from 'mod_interactivevideo/spreadsheet_export';
import {escapeHtml} from 'mod_interactivevideo/sink_text';
import {createTooltips} from 'mod_interactivevideo/bsplugin';

/**
 * Parse a cell's HTML in a document of its own, where no image loads and no handler runs, to read its text.
 *
 * @param {*} html The cell's rendered HTML.
 * @returns {HTMLElement} The parsed document's body.
 */
const parseInert = (html) => new DOMParser().parseFromString(String(html ?? ''), 'text/html').body;

/** The shortest global search that is applied: one character would match nearly every row. */
const SEARCH_MIN_LENGTH = 2;

/** Milliseconds the global search waits after the last key before it asks the server. */
const SEARCH_DEBOUNCE = 300;

/**
 * Fold a string for comparison: no accents, no case, as the learner search of local_ivanalytics does.
 *
 * @param {*} value The value; anything that is not a string is returned as it is.
 * @returns {*} The folded string.
 */
const normalise = (value) => typeof value === 'string'
    ? value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
    : value;

let searchTypesFolded = false;

/**
 * Make DataTables compare folded cell data. DataTables 1.13 ignores case but not accents, so "joao" would
 * miss "Joao" with a tilde; the typed term is folded by the callers with the same function.
 */
const foldSearchTypes = () => {
    if (searchTypesFolded) {
        return;
    }
    searchTypesFolded = true;
    ['string', 'html'].forEach((type) => {
        const previous = $.fn.dataTable.ext.type.search[type];
        $.fn.dataTable.ext.type.search[type] = (data) => normalise(previous ? previous(data) : data);
    });
};

/**
 * Read the XP the report row holds for the interaction, which may be newer than the navigation context's.
 *
 * Private to {@link ReportBase.handleCompletionDetailXpSave}.
 *
 * @param {Object} context Navigation context.
 * @returns {Number} The row's XP, or the context's when the row cannot be read.
 */
const getCurrentCompletionXp = (context) => {
    let currentXp = Number(context.xp) || 0;
    if (!context.tabledata) {
        return currentXp;
    }
    try {
        const rowApi = context.tabledata.row(`#${context.userid}`);
        if (rowApi && rowApi.any()) {
            const detail = ReportBase.getCompletionDetailForItem(rowApi.data() || {}, context.itemId);
            if (detail && detail.xp !== undefined) {
                currentXp = Number(detail.xp) || 0;
            }
        }
    } catch (e) {
        // Keep context.xp.
    }
    return currentXp;
};

/**
 * Ask the content type for the row's report view patched with the new XP.
 *
 * Private to {@link ReportBase.handleCompletionDetailXpSave}.
 *
 * @param {Object} context Navigation context.
 * @param {Number} newXp The XP being saved.
 * @param {Number} maxXp Maximum XP for the interaction.
 * @returns {String} The patched report view, or '' to let the server patch it.
 */
const getPatchedReportView = (context, newXp, maxXp) => {
    if (!context.tabledata || typeof context.patchReportViewForXp !== 'function') {
        return '';
    }
    try {
        const rowApi = context.tabledata.row(`#${context.userid}`);
        if (rowApi && rowApi.any()) {
            const rowData = rowApi.data() || {};
            const detail = ReportBase.getCompletionDetailForItem(rowData, context.itemId);
            const patched = context.patchReportViewForXp(context.type, detail, newXp, maxXp);
            return patched?.reportView ?? '';
        }
    } catch (e) {
        // Fall back to server-side reportView patch.
    }
    return '';
};

/**
 * Turn a failed XP override response into the message to show.
 *
 * Private to {@link ReportBase.handleCompletionDetailXpSave}.
 *
 * @param {Object|null} response The server response.
 * @param {String} component Language component.
 * @returns {Promise<String>}
 */
const getXpOverrideErrorMessage = async(response, component) => {
    const errorKey = response && response.error;
    if (errorKey === 'invalidxpvalue') {
        return getString('invalidxpvalue', component);
    }
    if (errorKey) {
        return errorKey;
    }
    return getString('overridexperror', component);
};

/**
 * Show the toast for a failed XP override.
 *
 * Private to {@link ReportBase.handleCompletionDetailXpSave}.
 *
 * @param {*} error What the save threw.
 * @param {String} component Language component.
 * @returns {Promise<void>}
 */
const showXpOverrideFailure = async(error, component) => {
    try {
        const message = error && error.message && error.message !== 'error'
            ? error.message
            : await getString('overridexperror', component);
        addToast(message, {type: 'danger'});
    } catch (ignore) {
        // Ignore string load failure.
    }
};

/**
 * Base Report Class
 */
export default class ReportBase {

    /** @type {number} Monotonic id to ignore stale async nav updates. */
    static completionDetailNavGeneration = 0;

    /** @type {number} The largest page a server-side table asks for; the server refuses more. */
    static SERVER_MAX_LENGTH = 100;

    /** @type {number} How many pages the completion detail navigation passes over looking for a detail. */
    static SERVER_NAV_MAX_PAGES = 10;

    /**
     * Whether a table pages on the server.
     *
     * Read from the table rather than passed in, so that every helper below keeps its client-side
     * behaviour for a table built without params.serverSide ({@link ReportBase.getDataTableOptions}).
     *
     * @param {Object} tabledata The DataTable instance.
     * @returns {Boolean}
     */
    static isServerSide(tabledata) {
        try {
            return Boolean(tabledata && tabledata.page.info().serverSide);
        } catch (e) {
            return false;
        }
    }

    /**
     * Reload a server-side table on its current page, after a write changed its rows.
     *
     * The rows are not patched in place: the server's page, counts and footer are the truth, and a
     * reset can move a learner out of the filtered set. The footer's figures are asked for again too.
     *
     * @param {Object} tabledata The DataTable instance.
     */
    static reloadServerTable(tabledata) {
        tabledata.settings()[0].ivAggregatesStale = true;
        tabledata.ajax.reload(null, false);
    }

    /**
     * Whether a write since the last draw asked for the footer's figures again, clearing the request.
     *
     * @param {Object} settings The DataTables settings object the ajax function receives.
     * @returns {Boolean}
     */
    static takeStaleAggregates(settings) {
        const stale = Boolean(settings && settings.ivAggregatesStale);
        if (settings) {
            settings.ivAggregatesStale = false;
        }
        return stale;
    }

    /**
     * The first or last second of a day picked in a date input, in the viewer's time zone.
     *
     * The client-side filters compare the same local day bounds.
     *
     * @param {String} value The input's value, yyyy-mm-dd.
     * @param {Boolean} end Whether the last second is wanted.
     * @returns {Number} A Unix time, 0 for an empty or unreadable input.
     */
    static dayBound(value, end) {
        if (!value) {
            return 0;
        }
        const date = new Date(value);
        if (isNaN(date.getTime())) {
            return 0;
        }
        if (end) {
            date.setHours(23, 59, 59);
        } else {
            date.setHours(0, 0, 0);
        }
        return Math.floor(date.getTime() / 1000);
    }

    /**
     * The filters of the filter region and the column headers, in the shape the report page service takes.
     *
     * The interaction columns' checkboxes are not among them: the server does not filter on an
     * interaction, and server mode removes those boxes.
     *
     * @param {Array} profileFields The filter region's fields: index, name and type.
     * @returns {Array} Filters: name, values, exact, from, to.
     */
    static getServerFilters(profileFields) {
        const filters = [];
        const boxes = (name, selector, choices) => {
            const ticked = Object.keys(choices).filter((choice) => $(`${selector}${choices[choice]}`).is(':checked'));
            if ($(`${selector}${Object.values(choices)[0]}`).length && ticked.length < Object.keys(choices).length) {
                filters.push({name, values: ticked});
            }
        };
        boxes('started', 'th#timecreated input', {started: '[data-start=true]', notstarted: '[data-start=false]'});
        boxes('completed', 'th#timecompleted input', {completed: '[data-completed=true]', inprogress: '[data-completed=false]'});
        boxes('percentage', 'th#completionpercentage input', {less: '.less', more: '.more'});
        boxes('rated', 'th#outcomes input', {rated: '[data-rated=true]', unrated: '[data-rated=false]'});

        const range = (name, start, end) => {
            const from = ReportBase.dayBound($(start).val(), false);
            const to = ReportBase.dayBound($(end).val(), true);
            if (from || to) {
                filters.push({name, from, to});
            }
        };
        range('timecreated', '#timecreatedstart', '#timecreatedend');
        range('timecompleted', '#timecompletedstart', '#timecompletedend');

        (profileFields || []).forEach((field) => {
            if (field.type === 'datetime') {
                range(field.name, `#filter-${field.index}-start`, `#filter-${field.index}-end`);
                return;
            }
            const input = $(`#filterregion #filter-${field.index}`);
            if (!input.length) {
                return;
            }
            const exact = input.is('select');
            const value = input.val();
            const values = (Array.isArray(value) ? value : String(value || '').split('|'))
                .map((term) => String(term).trim())
                .filter((term) => term.length > 0);
            if (values.length) {
                filters.push({name: field.name, values, exact});
            }
        });
        return filters;
    }

    /**
     * Redraw a server-side table when a filter changes; the ajax function reads the filters from the page.
     *
     * Delegated, because the filter region is built once the first page has arrived. A typed term waits
     * a second, as the client-side filters do.
     *
     * @param {Object} tabledata The DataTable instance.
     */
    static registerServerFilters(tabledata) {
        let timer = null;
        $(document).off('.ivServerFilters')
            .on('keyup.ivServerFilters change.ivServerFilters', '#filterregion :input', function(e) {
                if (timer) {
                    clearTimeout(timer);
                }
                timer = setTimeout(() => tabledata.draw(), e.type === 'keyup' ? 1000 : 0);
            });
        // Inside a column header, so the click must not also sort.
        const headers = '#reporttable th#timecreated input, #reporttable th#timecompleted input,'
            + ' #reporttable th#completionpercentage input, #reporttable th#outcomes input';
        $(headers).on('click', function(e) {
            e.stopPropagation();
            tabledata.draw();
        });
    }

    /**
     * Write a server-side table's footer from the server's figures over the filtered learners.
     *
     * The same cells as the client-side footer, except the interaction columns', which the server does
     * not count: their completion lives in a JSON text column that no index serves and Moodle's DML
     * cannot query portably.
     *
     * @param {Object} api The DataTables API.
     * @param {Array} columns The column definitions.
     * @param {Object|null} figures The aggregates of the last answer that carried them.
     */
    static writeServerFooter(api, columns, figures) {
        const footer = (prop) => {
            const index = columns.findIndex((column) => column.data === prop);
            return index >= 0 ? api.column(index).footer() : null;
        };
        const learners = figures ? Number(figures.learners) || 0 : 0;
        const share = (count) => (learners > 0 ? ((count / learners) * 100).toFixed(1) + '%' : '0%');
        const number = (value) => (learners > 0 ? Number(value) || 0 : 0);
        const string = (key) => M.util.get_string(key, 'mod_interactivevideo');
        const range = `<small>${string('avg')} (${string('min')}/${string('max')})</small><br>`;

        const started = figures ? Number(figures.started) || 0 : 0;
        const completed = figures ? Number(figures.completed) || 0 : 0;
        const cells = {
            timecreated: `<small>${string('started')}</small><br>${share(started)} (${started}/${learners})`,
            timecompleted: `<small>${string('completed')}</small><br>${share(completed)} (${completed}/${learners})`,
            xp: `${range}${number(figures?.avgxp).toFixed(1)} (${number(figures?.minxp)}/${number(figures?.maxxp)})`,
            completionpercentage: `${range}${number(figures?.avgpercentage).toFixed(1)}%`
                + ` (${number(figures?.minpercentage)}/${number(figures?.maxpercentage)})`,
        };
        if (figures && figures.outcomesrated !== undefined) {
            const rated = Number(figures.outcomesrated) || 0;
            cells.outcomes = `<small>${M.util.get_string('outcomesreportrated', 'mod_interactivevideo')}</small><br>`
                + `${share(rated)} (${rated}/${learners})`;
        }
        Object.keys(cells).forEach((prop) => {
            const cell = footer(prop);
            if (cell) {
                cell.innerHTML = cells[prop];
            }
        });
        columns.forEach((column, index) => {
            if (column.itemid && api.column(index).footer()) {
                api.column(index).footer().innerHTML = '';
            }
        });
    }

    /**
     * Get the standard export options for DataTables buttons.
     *
     * @returns {Object}
     */
    static getExportOptions() {
        return {
            columns: ['.exportable'],
            format: {
                body: function(data) {
                    // Strip HTML tags to get text only.
                    const div = parseInert(data);
                    return (div.textContent || div.innerText || "").trim();
                },
                header: function(data) {
                    const div = parseInert(data);
                    // Remove .controls from the header if they exist.
                    if (div.querySelector('.controls')) {
                        div.querySelector('.controls').remove();
                    }
                    return (div.textContent || div.innerText || "").trim();
                }
            }
        };
    }

    /**
     * Render a filter input box based on the element type.
     *
     * @param {Object} element The column element metadata.
     * @param {Array} data The raw table data for populating selects.
     * @param {Boolean} isBS5 Whether the theme is Bootstrap 5.
     * @returns {string} HTML string for the filter box.
     */
    static renderFilterBox(element, data, isBS5) {
        let input = '';
        switch (element.type) {
            case 'text':
            case 'textarea':
            case 'url':
            case 'email':
                input = `<input type="text" class="form-control form-control-sm" id="filter-${element.index}"
                         data-index="${element.index}"/>`;
                break;
            case 'menu':
                // In server mode the options come from the server, the table holding only one page.
                var options = Array.isArray(element.options) ? element.options.slice() : data.map(x => x[element.name]);
                options = [...new Set(options)];
                options = options.filter(x => x !== '');
                if (options.length > 1) {
                    options.sort();
                    input = `<select class="${isBS5 ? 'form' : 'custom'}-select ${isBS5 ? 'form' : 'custom'}-select-sm w-100"
                         multiple id="filter-${element.index}"
                         data-index="${element.index}">
                            ${options.map(x => `<option value="${escapeHtml(x)}">${escapeHtml(x)}</option>`).join('')}
                        </select>`;
                } else {
                    input = `<input type="text" class="form-control form-control-sm" id="filter-${element.index}"
                         data-index="${element.index}"/>`;
                }
                break;
            case 'checkbox':
                var optionsc = Array.isArray(element.options) ? element.options.slice() : data.map(x => x[element.name]);
                optionsc = [...new Set(optionsc)];
                optionsc = optionsc.filter(x => x !== '');
                if (optionsc.length > 1) {
                    optionsc.sort();
                    input = `<select class="${isBS5 ? 'form' : 'custom'}-select ${isBS5 ? 'form' : 'custom'}-select-sm w-100"
                         multiple id="filter-${element.index}"
                         data-index="${element.index}">
                            ${optionsc.map(x => {
                                let label = x;
                                if (x == 1) {
                                    label = M.util.get_string('yes', 'mod_interactivevideo');
                                }
                                if (x == 0) {
                                    label = M.util.get_string('no', 'mod_interactivevideo');
                                }
                                return `<option value="${escapeHtml(x)}">${escapeHtml(label)}</option>`;
                            }).join('')}
                        </select>`;
                } else {
                    input = `<input type="text" class="form-control form-control-sm" id="filter-${element.index}"
                         data-index="${element.index}"/>`;
                }
                break;
            case 'datetime':
                input = `<div class="input-group input-group-sm">
                            <input type="date" class="form-control custom-field custom-field-start" data-index="${element.index}"
                             id="filter-${element.index}-start"/>
                            <input type="date" class="form-control custom-field custom-field-end" data-index="${element.index}"
                             id="filter-${element.index}-end"/>
                        </div>`;
                break;
            default:
                input = `<input type="text" class="form-control form-control-sm" id="filter-${element.index}"
                         data-index="${element.index}"/>`;
                break;
        }

        const colClass = element.type === 'datetime' ? 'col-xl-4' : 'col-xl-2';
        return `<div class="col-sm-6 col-md-4 col-lg-3 ${colClass} iv-pl-0 iv-pr-2 mb-2">
                    <div class="iv-form-group mb-1">
                        <label for="filter-${element.index}">${escapeHtml(element.text)}</label>
                        ${input}
                    </div>
                </div>`;
    }

    /**
     * Show or hide the table's loading indicator.
     *
     * @param {Object} api The DataTables API.
     * @param {Boolean} show Whether to show it.
     */
    static setProcessing(api, show) {
        // The processing() API arrived in DataTables 2; the bundled 1.13 has only the internal display function.
        if (typeof api.processing === 'function') {
            api.processing(show);
            return;
        }
        $.fn.dataTable.ext.internal._fnProcessingDisplay(api.settings()[0], show);
    }

    /**
     * Replace DataTables' own handler of the global search box with the pattern of the learner search in
     * local_ivanalytics: nothing is applied below two characters, case and accents are ignored, and
     * typing is answered at once.
     *
     * Client-side the table filters in the browser, so the folded term is applied on every key. Server-side
     * the loading indicator shows on the key, the request waits 300 ms after the last one, and an answer
     * that is no longer the latest is dropped by DataTables' draw counter. The box keeps what was typed;
     * the server folds the term itself.
     *
     * @param {Object} api The DataTables API.
     * @param {Boolean} server Whether the table pages on the server.
     */
    static bindSearchBox(api, server) {
        const input = $(api.table().container()).find('.dataTables_filter input');
        let timer = null;
        let applied = '';
        let waiting = false;
        let drawing = false;
        if (server) {
            api.on('preXhr.ivSearch', () => {
                drawing = true;
            }).on('xhr.ivSearch', () => {
                drawing = false;
            });
        }
        input.off('.DT').on('input.ivSearch search.ivSearch', () => {
            const typed = String(input.val() || '').trim();
            const term = typed.length >= SEARCH_MIN_LENGTH ? typed : '';
            if (timer) {
                clearTimeout(timer);
                timer = null;
            }
            if (term === applied) {
                if (server && waiting && !drawing) {
                    ReportBase.setProcessing(api, false);
                }
                waiting = false;
                return;
            }
            const apply = () => {
                timer = null;
                waiting = false;
                applied = term;
                api.search(server ? term : normalise(term)).draw();
            };
            if (!server) {
                apply();
                return;
            }
            waiting = true;
            ReportBase.setProcessing(api, true);
            timer = setTimeout(apply, SEARCH_DEBOUNCE);
        });
    }

    /**
     * Apply a debounced search to a table column.
     *
     * @param {Object} tabledata The DataTable instance.
     * @param {Object} input The jQuery input element.
     * @param {Event} e The event object.
     * @param {Number} timer The reference to the current timer.
     * @returns {Number} The new timer reference.
     */
    static applyFilter(tabledata, input, e, timer) {
        let index = input.data('index');
        let value = input.val();
        let isSelect = input.is('select');
        let delay = (e.type === 'keyup') ? 1000 : 0;

        if (timer) {
            clearTimeout(timer);
        }

        return setTimeout(() => {
            if (value === null || value === '') {
                tabledata.column(index).search('').draw();
                return;
            }

            if (typeof value !== 'string') {
                value = value.join('|');
            }

            let terms = value.split('|').map(term => term.trim()).filter(term => term.length > 0);
            let regex = '';

            if (isSelect) {
                regex = terms.map(term => `^${$.fn.dataTable.util.escapeRegex(normalise(term))}$`).join('|');
            } else {
                // The cell data is folded by the search type, so the term is folded the same way.
                regex = terms.map(normalise).join('|');
            }

            tabledata.column(index).search(regex, true, false).draw();
        }, delay);
    }

    /**
     * Register a single filter function for all custom date fields and percentage filters.
     *
     * @param {Object} tabledata The DataTable instance.
     * @param {Array} columns The column definitions.
     */
    static registerSearchFilters(tabledata, columns) {
        // eslint-disable-next-line complexity
        $.fn.dataTable.ext.search.push(function(settings, data) {
            if (settings.nTable.id !== 'completiontable') {
                return true;
            }

            try {
                // Custom Profile Fields (Date range).
                let customFieldsValid = true;
                // In jQuery's each(), returning true continues with the next field and false stops the loop.
                $('#filterregion .custom-field-start').each(function() {
                    let index = $(this).data('index');
                    if (index === undefined || index === null || !columns[index]) {
                        return true;
                    }

                    let start = $(this).val();
                    let end = $(`#filter-${index}-end`).val();

                    if (start === '' && end === '') {
                        return true;
                    }

                    let value = data[index]; // Use display/filter value from data array.
                    if (isNaN(value) || value === '' || value === null) {
                        value = 0;
                    }
                    value = parseFloat(value) * 1000; // Convert to milliseconds.

                    if (value === 0) {
                        customFieldsValid = false;
                        return false;
                    }

                    if (start !== '') {
                        let startDate = new Date(start);
                        startDate.setHours(0, 0, 0);
                        if (value < startDate.getTime()) {
                            customFieldsValid = false;
                            return false;
                        }
                    }
                    if (end !== '') {
                        let endDate = new Date(end);
                        endDate.setHours(23, 59, 59);
                        if (value > endDate.getTime()) {
                            customFieldsValid = false;
                            return false;
                        }
                    }
                    return true;
                });
                if (!customFieldsValid) {
                    return false;
                }

                // Time Created Range.
                let tcStart = $('#timecreatedstart').val();
                let tcEnd = $('#timecreatedend').val();
                if (tcStart !== '' || tcEnd !== '') {
                    let tcIndex = columns.findIndex(x => x.data === 'timecreated');
                    let tcValue = (tcIndex !== -1) ? data[tcIndex] : 0;
                    if (!tcValue || tcValue == 0) {
                        return false;
                    }
                    tcValue = parseFloat(tcValue) * 1000;
                    if (tcStart !== '') {
                        let d = new Date(tcStart);
                        d.setHours(0, 0, 0);
                        if (tcValue < d.getTime()) {
                            return false;
                        }
                    }
                    if (tcEnd !== '') {
                        let d = new Date(tcEnd);
                        d.setHours(23, 59, 59);
                        if (tcValue > d.getTime()) {
                            return false;
                        }
                    }
                }

                // Time Completed Range.
                let tcompStart = $('#timecompletedstart').val();
                let tcompEnd = $('#timecompletedend').val();
                if (tcompStart !== '' || tcompEnd !== '') {
                    let tcompIndex = columns.findIndex(x => x.data === 'timecompleted');
                    let tcompValue = (tcompIndex !== -1) ? data[tcompIndex] : 0;
                    if (!tcompValue || tcompValue == 0) {
                        return false;
                    }
                    tcompValue = parseFloat(tcompValue) * 1000;
                    if (tcompStart !== '') {
                        let d = new Date(tcompStart);
                        d.setHours(0, 0, 0);
                        if (tcompValue < d.getTime()) {
                            return false;
                        }
                    }
                    if (tcompEnd !== '') {
                        let d = new Date(tcompEnd);
                        d.setHours(23, 59, 59);
                        if (tcompValue > d.getTime()) {
                            return false;
                        }
                    }
                }

                // Completion Percentage.
                let cpInput = $('th#completionpercentage input.less');
                if (cpInput.length > 0) {
                    let showless = cpInput.is(':checked');
                    let showmore = $('th#completionpercentage input.more').is(':checked');
                    if (!showless || !showmore) {
                        let cpIndex = columns.findIndex(x => x.data === 'completionpercentage');
                        if (cpIndex !== -1) {
                            let cpRawValue = data[cpIndex] || "0";
                            let cpValue = parseInt(cpRawValue.toString().replace('%', '')) || 0;
                            let cpThreshold = cpInput.data('percentage') || 0;
                            // eslint-disable-next-line max-depth
                            if (showless && !showmore && cpValue >= cpThreshold) {
                                return false;
                            }
                            // eslint-disable-next-line max-depth
                            if (!showless && showmore && cpValue < cpThreshold) {
                                return false;
                            }
                            // eslint-disable-next-line max-depth
                            if (!showless && !showmore) {
                                return false;
                            }
                        }
                    }
                }
            } catch (e) {
                // Error in filter should not block the report.
                return true;
            }

            return true;
        });
    }

    /**
     * Register click handlers for toggle filters.
     *
     * @param {Object} tabledata The DataTable instance.
     * @param {Array} columns The column definitions.
     */
    static registerClickHandlers(tabledata, columns) {
        $('#filterregion :input[type=date].custom-field').on('change', function() {
            tabledata.draw();
        });

        $('#reporttable th#timecreated input').on('click', function(e) {
            e.stopPropagation();
            let index = columns.findIndex(x => x.data === 'timecreated');
            let started = $('th#timecreated input[data-start=true]').is(':checked');
            let notstarted = $('th#timecreated input[data-start=false]').is(':checked');
            if (started && notstarted) {
                tabledata.column(index).search('', true, false).draw();
            } else if (started) {
                tabledata.column(index).search('^(?!0$)', true, false).draw();
            } else if (notstarted) {
                tabledata.column(index).search('^0$', true, false).draw();
            } else {
                tabledata.column(index).search('-', true, false).draw();
            }
        });

        $('#reporttable th#timecompleted input').on('click', function(e) {
            e.stopPropagation();
            let index = columns.findIndex(x => x.data === 'timecompleted');
            let inprogress = $('th#timecompleted input[data-completed=false]').is(':checked');
            let completed = $('th#timecompleted input[data-completed=true]').is(':checked');
            if (inprogress && completed) {
                tabledata.column(index).search('', true, false).draw();
            } else if (inprogress) {
                tabledata.column(index).search('^0$', true, false).draw();
            } else if (completed) {
                tabledata.column(index).search('^(?!0$)', true, false).draw();
            } else {
                tabledata.column(index).search('-', true, false).draw();
            }
        });

        $('#reporttable th#outcomes input').on('click', function(e) {
            e.stopPropagation();
            let index = columns.findIndex(x => x.data === 'outcomes');
            if (index < 0) {
                return;
            }
            // The column filters on the number of outcomes rated, so nothing rated is zero.
            let rated = $('th#outcomes input[data-rated=true]').is(':checked');
            let unrated = $('th#outcomes input[data-rated=false]').is(':checked');
            if (rated && unrated) {
                tabledata.column(index).search('', true, false).draw();
            } else if (rated) {
                tabledata.column(index).search('^(?!0$)', true, false).draw();
            } else if (unrated) {
                tabledata.column(index).search('^0$', true, false).draw();
            } else {
                tabledata.column(index).search('-', true, false).draw();
            }
        });

        $('#reporttable th[data-type] input').on('click', function(e) {
            e.stopPropagation();
            let index = columns.findIndex(x => x.itemid == $(this).data('item'));
            if ($(this).is(':checked')) {
                tabledata.column(index).search('^(?!-$)', true, false).draw();
            } else {
                tabledata.column(index).search('', true, false).draw();
            }
        });

        $('#reporttable th#completionpercentage input').on('click', function(e) {
            e.stopPropagation();
            tabledata.draw();
        });

        $('#filterregion #timecreatedrange input, #filterregion #timecompletedrange input').on('change', function() {
            tabledata.draw();
        });
    }

    /**
     * Get the report column index for an interaction item.
     *
     * @param {Object} tabledata The DataTable instance.
     * @param {Number|String} itemId The interaction item id.
     * @returns {Number}
     */
    static getCompletionDetailColumnIndex(tabledata, itemId) {
        let columnIndex = -1;
        // DataTables' every() ignores the callback's return value; the rule mistakes it for Array's.
        // eslint-disable-next-line array-callback-return
        tabledata.columns().every(function(index) {
            const header = this.header();
            if ($(header).data('item') == itemId) {
                columnIndex = index;
            }
        });

        return columnIndex;
    }

    /**
     * Get completion details for a specific interaction item from a report row.
     *
     * @param {Object} rowData Report row data.
     * @param {Number|String} itemId Interaction item id.
     * @returns {Object|null}
     */
    static getCompletionDetailForItem(rowData, itemId) {
        try {
            const completiondetails = JSON.parse(rowData.completiondetails || '[]').map((entry) => JSON.parse(entry));
            return completiondetails.find((detail) => Number(detail.id) === Number(itemId)) || null;
        } catch (e) {
            return null;
        }
    }

    /**
     * Format earned XP for the completion detail navigation.
     *
     * @param {Number|String} earned Earned XP.
     * @param {Number|String} maxXp Maximum XP for the interaction.
     * @returns {String}
     */
    static formatCompletionDetailXp(earned, maxXp) {
        let earnedXp = Number(earned) || 0;
        const max = Number(maxXp) || 0;

        if (earnedXp % 1 !== 0) {
            earnedXp = Math.round(earnedXp * 100) / 100;
        }

        if (max > 0 && earnedXp !== max) {
            return `${earnedXp}/${max} XP`;
        }

        return `${earnedXp} XP`;
    }

    /**
     * Get filtered and sorted users with completion data for an interaction column.
     *
     * Uses row completiondetails only — skip empty cells (no detail) and deleted rows.
     *
     * @param {Object} tabledata The DataTable instance.
     * @param {Number|String} itemId The interaction item id.
     * @param {Number} maxXp Maximum XP for the interaction.
     * @returns {Array}
     */
    static getCompletionDetailNavUsers(tabledata, itemId, maxXp = 0) {
        const users = [];
        // DataTables' every() ignores the callback's return value; the rule mistakes it for Array's.
        /* eslint-disable array-callback-return */
        tabledata.rows({search: 'applied', order: 'applied'}).every(function() {
            const rowData = this.data() || {};
            const itemDetails = ReportBase.getCompletionDetailForItem(rowData, itemId);
            if (!itemDetails || itemDetails.deleted) {
                return;
            }

            const rowNode = this.node();
            const userid = rowData.id || (rowNode ? $(rowNode).attr('id') : '');
            if (!userid) {
                return;
            }

            users.push({
                userid: String(userid),
                fullname: rowData.fullname || String(userid),
                pictureonly: rowData.pictureonly || '',
                xp: itemDetails.xp !== undefined && itemDetails.xp !== null ? Number(itemDetails.xp) : 0,
                maxXp: Number(maxXp) || 0,
                completionid: rowData.completionid || '',
            });
        });
        /* eslint-enable array-callback-return */

        return users;
    }

    /**
     * Wait until the completion detail modal is available in the DOM.
     *
     * @returns {Promise}
     */
    static waitForCompletionDetailModal() {
        return new Promise((resolve) => {
            let attempts = 0;
            const waitForRoot = () => {
                const root = $('#annotation-modal');
                if (root.length && root.find('.modal-content').length) {
                    resolve(root);
                    return;
                }

                attempts++;
                if (attempts > 20) {
                    resolve(root);
                    return;
                }

                setTimeout(waitForRoot, 50);
            };

            waitForRoot();
        });
    }

    /**
     * Close the current completion detail modal.
     *
     * @returns {Promise}
     */
    static closeCompletionDetailModal() {
        return new Promise((resolve) => {
            const root = $('#annotation-modal');
            if (!root.length) {
                resolve();
                return;
            }

            let resolved = false;
            const finish = () => {
                if (!resolved) {
                    resolved = true;
                    resolve();
                }
            };

            root.one(ModalEvents.hidden, finish);

            const modal = root.data('modal');
            if (modal && typeof modal.hide === 'function') {
                modal.hide();
            } else {
                const closeButton = root.find('.interaction-dismiss, [id^="close-"]').first();
                if (closeButton.length) {
                    closeButton.trigger('click');
                } else {
                    root.remove();
                    finish();
                }
            }

            setTimeout(finish, 600);
        });
    }

    /**
     * Whether a completion detail nav update is still valid for the current modal.
     *
     * @param {Object} root The modal root.
     * @param {Number} navGeneration Nav generation id from context.
     * @returns {Boolean}
     */
    static isCompletionDetailNavActive(root, navGeneration) {
        if (navGeneration !== ReportBase.completionDetailNavGeneration) {
            return false;
        }
        const $root = root instanceof $ ? root : $(root);
        return $root.length && $root.attr('id') === 'annotation-modal' && $root.find('.completion-detail-nav').length > 0;
    }

    /**
     * Open a completion detail modal and add report navigation to it.
     *
     * @param {Object} context Navigation context.
     * @returns {Promise}
     */
    static async openCompletionDetail(context) {
        const maxXp = context.maxXp ?? 0;
        const navGeneration = ++ReportBase.completionDetailNavGeneration;

        const nextContext = {
            ...context,
            maxXp,
            navGeneration,
        };

        if (Array.isArray(context.users)) {
            const currentIndex = context.users.findIndex((user) => user.userid == context.userid);
            nextContext.users = context.users;
            nextContext.index = currentIndex >= 0 ? currentIndex : 0;
        } else {
            nextContext.index = -1;
        }

        await context.openCompletion(context.itemId, context.userid, context.type);

        const root = await ReportBase.waitForCompletionDetailModal();
        if (!root.length || navGeneration !== ReportBase.completionDetailNavGeneration) {
            return;
        }

        await ReportBase.injectCompletionDetailNavPlaceholder(root, nextContext);
        ReportBase.finishCompletionDetailNav(root, nextContext).catch(() => {
            // Pager stays on placeholder if the user scan fails.
        });
    }

    /**
     * Build the nav user list and refresh pager controls after the modal is shown.
     *
     * @param {Object} root The modal root.
     * @param {Object} context Navigation context.
     * @returns {Promise}
     */
    static async finishCompletionDetailNav(root, context) {
        const navGeneration = context.navGeneration;
        await new Promise((resolve) => setTimeout(resolve, 0));

        if (!ReportBase.isCompletionDetailNavActive(root, navGeneration)) {
            return;
        }

        if (!Array.isArray(context.users)) {
            const maxXp = context.maxXp ?? 0;
            let users = ReportBase.getCompletionDetailNavUsers(context.tabledata, context.itemId, maxXp);
            let currentIndex = users.findIndex((user) => user.userid == context.userid);
            if (currentIndex < 0) {
                users.push({
                    userid: String(context.userid),
                    fullname: context.fullname || String(context.userid),
                    pictureonly: context.pictureonly || '',
                    xp: context.xp ?? 0,
                    maxXp: maxXp,
                    completionid: context.completionid || '',
                });
                currentIndex = users.length - 1;
            }
            context.users = users;
            context.index = currentIndex;

            const currentUser = context.users[context.index];
            if (currentUser) {
                context.userid = currentUser.userid;
                context.fullname = currentUser.fullname;
                context.pictureonly = currentUser.pictureonly;
                context.xp = currentUser.xp;
                context.maxXp = currentUser.maxXp;
                context.completionid = currentUser.completionid || context.completionid || '';
            }
        }

        if (!ReportBase.isCompletionDetailNavActive(root, navGeneration)) {
            return;
        }

        ReportBase.refreshCompletionDetailNav(root, context);
    }

    /**
     * Render the participant profile shown in the completion detail navigation.
     *
     * @param {Object} user User data.
     * @returns {Object}
     */
    static renderCompletionDetailProfile(user) {
        const profile = $('<div class="completion-detail-nav-profile d-flex align-items-center min-w-0"></div>');
        const link = $(`<a class="completion-detail-nav-profile-link d-flex align-items-center min-w-0 text-truncate"
                target="_blank" rel="noopener noreferrer"></a>`);
        const profileUrl = `${M.cfg.wwwroot}/user/profile.php?id=${encodeURIComponent(user.userid)}`;

        link.attr('href', profileUrl);
        if (user.pictureonly) {
            link.html(user.pictureonly);
        } else {
            link.text(user.fullname || user.userid);
        }

        profile.append(link);

        return profile;
    }

    /**
     * Update completion detail nav controls after the user list is ready.
     *
     * @param {Object} root The modal root.
     * @param {Object} context Navigation context.
     */
    static refreshCompletionDetailNav(root, context) {
        const nav = root.find('.completion-detail-nav');
        if (!nav.length) {
            return;
        }

        const hasUsers = Array.isArray(context.users) && context.users.length > 0;
        const position = hasUsers ? `${context.index + 1}/${context.users.length}` : '…';

        nav.find('.completion-detail-nav-profile-region').empty()
            .append(ReportBase.renderCompletionDetailProfile(context));
        nav.find('.completion-detail-nav-position').text(position);

        const earnedXp = Number(context.xp) || 0;
        const maxXp = Number(context.maxXp) || 0;
        const xpInput = nav.find('.completion-detail-nav-xp-input');
        if (xpInput.length) {
            xpInput.val(earnedXp);
        } else {
            const xpBadge = nav.find('.completion-detail-nav-xp');
            if (xpBadge.length) {
                xpBadge.text(ReportBase.formatCompletionDetailXp(earnedXp, maxXp));
            }
        }

        // In server mode the list is the page's, and the table's other pages lie beyond either end of it.
        const paging = ReportBase.getServerPaging(context.tabledata);
        nav.find('[data-direction="previous"]').prop('disabled', !(hasUsers && context.index > 0) && !paging.previous);
        nav.find('[data-direction="next"]')
            .prop('disabled', !(hasUsers && context.index < context.users.length - 1) && !paging.next);
    }

    /**
     * Whether a server-side table has a page before and after the current one.
     *
     * @param {Object} tabledata The DataTable instance.
     * @returns {Object} previous and next, both false for a client-side table.
     */
    static getServerPaging(tabledata) {
        if (!ReportBase.isServerSide(tabledata)) {
            return {previous: false, next: false};
        }
        const info = tabledata.page.info();
        return {previous: info.page > 0, next: info.page < info.pages - 1};
    }

    /**
     * Continue the completion detail navigation on the table's next or previous page.
     *
     * The table pages, and the detail opens on the first learner of the new page who has a detail for the
     * interaction (the last, going back). A page without one is passed over, up to
     * {@see ReportBase.SERVER_NAV_MAX_PAGES} pages, so a sparse interaction cannot walk the whole report.
     *
     * @param {Object} context Navigation context.
     * @param {String} direction previous or next.
     * @returns {Promise}
     */
    static async pageCompletionDetail(context, direction) {
        const tabledata = context.tabledata;
        await ReportBase.closeCompletionDetailModal();
        for (let pages = 0; pages < ReportBase.SERVER_NAV_MAX_PAGES; pages++) {
            const paging = ReportBase.getServerPaging(tabledata);
            if (!(direction === 'previous' ? paging.previous : paging.next)) {
                return;
            }
            await new Promise((resolve) => {
                tabledata.one('draw', resolve);
                tabledata.page(direction).draw('page');
            });
            const users = ReportBase.getCompletionDetailNavUsers(tabledata, context.itemId, context.maxXp);
            if (users.length) {
                const target = direction === 'previous' ? users[users.length - 1] : users[0];
                await ReportBase.openCompletionDetail({
                    ...context,
                    users,
                    userid: target.userid,
                    fullname: target.fullname,
                    pictureonly: target.pictureonly,
                    xp: target.xp,
                    maxXp: target.maxXp,
                    completionid: target.completionid || '',
                });
                return;
            }
        }
    }

    /**
     * Bind completion detail nav events.
     *
     * @param {Object} nav The nav element.
     * @param {Object} root The modal root.
     * @param {Object} context Navigation context.
     */
    static bindCompletionDetailNavEvents(nav, root, context) {
        nav.on('click', function(e) {
            e.stopPropagation();
        });

        nav.on('click', '.completion-detail-nav-xp-save', function(e) {
            e.preventDefault();
            e.stopPropagation();
            ReportBase.handleCompletionDetailXpSave(nav, context);
        });

        nav.on('keydown', '.completion-detail-nav-xp-input', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                e.stopPropagation();
                ReportBase.handleCompletionDetailXpSave(nav, context);
            }
        });

        nav.on('click', '.completion-detail-nav-button', async function(e) {
            e.preventDefault();
            e.stopPropagation();

            const direction = $(this).data('direction');
            const users = Array.isArray(context.users) ? context.users : [];
            const targetIndex = direction === 'previous' ? context.index - 1 : context.index + 1;
            if (targetIndex < 0 || targetIndex >= users.length) {
                const paging = ReportBase.getServerPaging(context.tabledata);
                if (direction === 'previous' ? paging.previous : paging.next) {
                    await ReportBase.pageCompletionDetail(context, direction);
                }
                return;
            }

            const targetUser = context.users[targetIndex];
            await ReportBase.closeCompletionDetailModal();
            await ReportBase.openCompletionDetail({
                ...context,
                userid: targetUser.userid,
                fullname: targetUser.fullname,
                pictureonly: targetUser.pictureonly,
                xp: targetUser.xp,
                maxXp: targetUser.maxXp,
                completionid: targetUser.completionid || '',
            });
        });

        root.off(ModalEvents.hidden + '.completionDetailNav').on(ModalEvents.hidden + '.completionDetailNav', function() {
            $(this).find('.completion-detail-nav').remove();
            $(this).removeClass('has-completion-detail-nav');
        });
    }

    /**
     * Add placeholder previous/next controls to the current completion detail modal.
     *
     * @param {Object} root The modal root.
     * @param {Object} context Navigation context.
     * @returns {Promise}
     */
    static async injectCompletionDetailNavPlaceholder(root, context) {
        root.addClass('has-completion-detail-nav');
        root.find('.completion-detail-nav').remove();

        const component = context.stringComponent || 'mod_interactivevideo';
        const previousLabel = await getString('previous', component);
        const nextLabel = await getString('next', component);
        const earnedXp = Number(context.xp) || 0;
        const maxXp = Number(context.maxXp) || 0;
        const canEditXp = context.canedit == 1 && typeof context.saveXpOverride === 'function' && maxXp > 0;

        const nav = $(`<div class="completion-detail-nav d-flex align-items-center justify-content-between">
                <div class="completion-detail-nav-profile-region min-w-0 iv-mr-3"></div>
                <div class="completion-detail-nav-controls d-flex align-items-center flex-shrink-0">
                    <span class="completion-detail-nav-xp-region d-flex align-items-center flex-shrink-0"></span>
                    <div class="btn-group completion-detail-nav-pager iv-ml-2" role="group">
                        <button type="button" class="btn btn-sm btn-secondary btn-rounded completion-detail-nav-button"
                                data-direction="previous" aria-label="${previousLabel}" disabled>
                            <i class="bi bi-chevron-left fs-unset" aria-hidden="true"></i>
                        </button>
                        <span class="btn btn-sm btn-secondary btn-rounded completion-detail-nav-position">…</span>
                        <button type="button" class="btn btn-sm btn-secondary btn-rounded completion-detail-nav-button"
                                data-direction="next" aria-label="${nextLabel}" disabled>
                            <i class="bi bi-chevron-right fs-unset" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
            </div>`);

        nav.find('.completion-detail-nav-profile-region')
            .append(ReportBase.renderCompletionDetailProfile(context));

        const xpRegion = nav.find('.completion-detail-nav-xp-region');
        if (canEditXp) {
            const saveLabel = await getString('save', 'core');
            const xpLabel = await getString('xp', 'mod_interactivevideo');
            xpRegion.addClass('completion-detail-nav-xp-edit');
            xpRegion.html(`<input type="number" class="form-control form-control-sm completion-detail-nav-xp-input"
                        min="0" max="${maxXp}" step="any" value="${earnedXp}" aria-label="${xpLabel}">
                    <span class="completion-detail-nav-xp-max iv-ml-1">/ ${maxXp}</span>
                    <button type="button" class="btn btn-sm btn-primary btn-rounded completion-detail-nav-xp-save iv-ml-1"
                            title="${saveLabel}" aria-label="${saveLabel}">
                        <i class="bi bi-check-lg fs-unset" aria-hidden="true"></i>
                    </button>`);
        } else {
            xpRegion.append($('<span class="badge iv-badge-secondary completion-detail-nav-xp"></span>')
                .text(ReportBase.formatCompletionDetailXp(earnedXp, maxXp)));
        }

        ReportBase.bindCompletionDetailNavEvents(nav, root, context);
        root.prepend(nav);
    }

    /**
     * Validate and persist an overridden XP value from the completion detail nav.
     *
     * @param {Object} nav The nav element.
     * @param {Object} context Navigation context.
     * @returns {Promise}
     */
    static async handleCompletionDetailXpSave(nav, context) {
        if (context.canedit != 1 || typeof context.saveXpOverride !== 'function') {
            return;
        }

        const component = context.stringComponent || 'mod_interactivevideo';
        const input = nav.find('.completion-detail-nav-xp-input');
        const saveBtn = nav.find('.completion-detail-nav-xp-save');
        const maxXp = Number(context.maxXp) || 0;
        const newXp = parseFloat(input.val());

        if (isNaN(newXp) || newXp < 0 || newXp > maxXp) {
            input.addClass('is-invalid');
            try {
                addToast(await getString('invalidxpvalue', component), {type: 'danger'});
            } catch (e) {
                // Ignore string load failure.
            }
            return;
        }

        const currentXp = getCurrentCompletionXp(context);
        const roundedNew = Math.round(newXp * 100) / 100;
        const roundedCurrent = Math.round(currentXp * 100) / 100;
        if (roundedNew === roundedCurrent) {
            return;
        }

        input.removeClass('is-invalid');
        saveBtn.prop('disabled', true);
        input.prop('disabled', true);

        const reportview = getPatchedReportView(context, newXp, maxXp);

        try {
            const response = await context.saveXpOverride(context, newXp, reportview);
            if (!response || response.error) {
                throw new Error(await getXpOverrideErrorMessage(response, component));
            }

            const savedXp = Number(response.itemxp ?? newXp);
            context.xp = savedXp;
            if (context.users && context.users[context.index]) {
                context.users[context.index].xp = savedXp;
            }
            ReportBase.updateReportRowAfterXpOverride(context, response);
            addToast(await getString('overridexpsaved', component), {type: 'success'});
        } catch (e) {
            await showXpOverrideFailure(e, component);
        } finally {
            saveBtn.prop('disabled', false);
            input.prop('disabled', false);
        }
    }

    /**
     * Patch the report DataTable row after an XP override so the cell, row total
     * and footer aggregates reflect the new value.
     *
     * @param {Object} context Navigation context.
     * @param {Object} response Server response with xp and completiondetails.
     * @returns {void}
     */
    static updateReportRowAfterXpOverride(context, response) {
        const tabledata = context.tabledata;
        if (!tabledata || !context.userid) {
            return;
        }
        // The server's row and footer are the truth: reload the page rather than patch it.
        if (ReportBase.isServerSide(tabledata)) {
            ReportBase.reloadServerTable(tabledata);
            return;
        }

        let rowApi;
        try {
            rowApi = tabledata.row(`#${context.userid}`);
        } catch (e) {
            rowApi = null;
        }
        if (!rowApi || !rowApi.any()) {
            return;
        }

        const rowData = rowApi.data() || {};
        if (response.completiondetails !== undefined) {
            rowData.completiondetails = response.completiondetails;
        }
        if (response.xp !== undefined) {
            rowData.xp = response.xp;
        }
        rowApi.data(rowData).invalidate();

        const columnIndex = ReportBase.getCompletionDetailColumnIndex(tabledata, context.itemId);
        if (columnIndex >= 0) {
            rowApi.cells(rowApi.index(), columnIndex).invalidate();
        }

        tabledata.draw(false);
    }

    /**
     * Register report completion detail navigation.
     *
     * @param {Object} params Handler params.
     * @param {Object} params.tabledata The DataTable instance.
     * @param {Function} params.openCompletion Opens a completion detail modal.
     * @param {String} params.stringComponent Language component.
     */
    static registerCompletionDetailHandler(params) {
        const tabledata = params.tabledata || params.table;
        const events = 'click.completionDetailNav keydown.completionDetailNav';

        /* Every content type writes its own cell and the sanitiser drops tabindex, so the marks become controls here,
           once drawn. One that shows an icon with no text of its own gets a name. */
        const makeDetailsReachable = () => {
            $(tabledata.table().body()).find('td .completion-detail').each(function() {
                this.setAttribute('role', 'button');
                this.setAttribute('tabindex', '0');
                if (this.textContent.trim() === '' && !this.querySelector('[aria-label]')) {
                    this.setAttribute('aria-label', M.util.get_string('completed', 'mod_interactivevideo'));
                }
            });
        };
        tabledata.on('draw.completionDetailNav', makeDetailsReachable);
        makeDetailsReachable();

        // The mark's own click, or the keys that press a button.
        const opens = (e) => !$(e.target).closest('.delete-cell').length
            && (e.type !== 'keydown' || e.key === 'Enter' || e.key === ' ');

        $(document).off(events, 'td .completion-detail')
            .on(events, 'td .completion-detail', async function(e) {
                if (!opens(e)) {
                    return;
                }
                e.preventDefault();
                e.stopPropagation();

                const cell = $(this).closest('td');
                const row = $(this).closest('tr');
                const rowData = tabledata.row(row).data() || {};
                const itemId = cell.data('item');
                const itemDetails = ReportBase.getCompletionDetailForItem(rowData, itemId);
                const interactionMeta = params.getInteractionMeta ? params.getInteractionMeta(itemId) : {};
                const maxXp = interactionMeta?.maxXp ?? 0;
                const context = {
                    tabledata,
                    itemId,
                    type: cell.data('type'),
                    userid: String(row.attr('id') || rowData.id || $(this).data('userid')),
                    fullname: rowData.fullname || String(row.attr('id') || rowData.id || $(this).data('userid')),
                    pictureonly: rowData.pictureonly || '',
                    xp: itemDetails && itemDetails.xp !== undefined && itemDetails.xp !== null ? Number(itemDetails.xp) : 0,
                    maxXp,
                    completionid: rowData.completionid || '',
                    canedit: params.canedit ? 1 : 0,
                    saveXpOverride: params.saveXpOverride,
                    patchReportViewForXp: params.patchReportViewForXp,
                    openCompletion: params.openCompletion,
                    stringComponent: params.stringComponent || 'mod_interactivevideo',
                };

                try {
                    await ReportBase.openCompletionDetail(context);
                } catch (error) {
                    window.console.error(error);
                    addToast(await getString('contentnotloaded', 'mod_interactivevideo'), {type: 'danger'});
                }
            });
    }

    /**
     * Get the default DataTable options.
     *
     * Client-side unless params.serverSide is given, which is opt-in: mod_flexbook's report builds its
     * table here too and passes it only in its own server mode. In server mode the table asks
     * params.serverSide.ajax for each page, sorts only the columns params.serverSide.isOrderable accepts,
     * keeps a saved state within the server's limits, and writes its footer from
     * params.serverSide.getAggregates().
     *
     * @param {Object} params Configuration parameters.
     * @param {Object} [params.serverSide] ajax(request, callback, settings), isOrderable(index), getAggregates().
     * @returns {Object}
     */
    static getDataTableOptions(params) {
        const {
            columns,
            exportOptions,
            hasCompletion,
            itemids,
            profileFields,
            isBS5,
            data,
            serverSide
        } = params;

        foldSearchTypes();
        const options = {
            "data": data,
            "columns": columns,
            "language": {
                "lengthMenu": "_MENU_",
                "zeroRecords": M.util.get_string('nofound', "mod_interactivevideo"),
                "search": `<span class="d-none d-md-inline">${M.util.get_string('search', "mod_interactivevideo")}</span>`,
                "info": M.util.get_string('datatableinfo', "mod_interactivevideo"),
                "infoEmpty": M.util.get_string('datatableinfoempty', "mod_interactivevideo"),
                "infoFiltered": M.util.get_string('datatableinfofiltered', "mod_interactivevideo"),
                "paginate": {
                    "first": '<i class="bi bi-chevron-double-left fs-unset"></i>',
                    "last": '<i class="bi bi-chevron-double-right fs-unset"></i>',
                    "next": '<i class="bi bi-chevron-right fs-unset"></i>',
                    "previous": '<i class="bi bi-chevron-left fs-unset"></i>'
                },
                // The names of the paging buttons, which show an icon alone.
                "aria": {
                    "paginate": {
                        "first": M.util.get_string('first', "mod_interactivevideo"),
                        "last": M.util.get_string('last', "mod_interactivevideo"),
                        "next": M.util.get_string('next', "mod_interactivevideo"),
                        "previous": M.util.get_string('previous', "mod_interactivevideo")
                    }
                },
                "select": {
                    rows: {
                        _: M.util.get_string('rowsselected', 'mod_interactivevideo'),
                    }
                }
            },
            select: {
                style: 'multi',
                selector: 'input[type="checkbox"].bulk',
            },
            stateSaveParams: function(settings, data) {
                data.search.search = "";
                data.start = 0;
                data.columns.forEach(function(column) {
                    column.search.search = "";
                });
                return data;
            },
            stateSave: true,
            "dom": `<'d-flex w-100 justify-content-between`
                + `'<'d-flex align-items-center'Bl>'<''f>>`
                + `<'#filterregion.w-100 row mx-0 my-2 p-3 bg-light iv-rounded border'>t<'row mt-2'<'col-sm-6'i><'col-sm-6'p>>`,
            "buttons": [
                {
                    extend: "copyHtml5",
                    text: '<i class="bi bi-copy fa-fw fs-unset"></i>',
                    titleAttr: M.util.get_string('copy', "mod_interactivevideo"),
                    className: "btn btn-sm border-0",
                    messageTop: null,
                    title: null,
                    exportOptions: spreadsheetSafe(exportOptions)
                },
                {
                    extend: "csvHtml5",
                    text: '<i class="bi bi-filetype-csv fa-fw fs-unset"></i>',
                    titleAttr: "CSV",
                    className: "btn btn-sm border-0",
                    exportOptions: spreadsheetSafe(exportOptions)
                },
                {
                    extend: "excelHtml5",
                    text: '<i class="bi bi-file-earmark-excel fa-fw fs-unset"></i>',
                    titleAttr: "Excel",
                    className: "btn btn-sm border-0",
                    exportOptions: spreadsheetSafe(exportOptions)
                },
                {
                    extend: "colvis",
                    text: '<i class="bi bi-layout-three-columns fa-fw fs-unset"></i>',
                    titleAttr: M.util.get_string('reportcolumns', "mod_interactivevideo"),
                    className: "btn btn-sm border-0",
                    columns: '.colvis'
                },
            ],
            footerCallback: function() {
                var api = this.api();
                var rowCount = api.rows({filter: 'applied'}).count();

                /**
                 * Find the index of the column in the original columns array.
                 * @param {string} prop - The data property of the column.
                 * @returns {number} - The index of the column in the original columns array.
                 */
                function findColIndex(prop) {
                    return columns.findIndex(function(col) {
                        return col.data === prop;
                    });
                }
                var timecreatedIdx = findColIndex('timecreated');
                var timecompletedIdx = findColIndex('timecompleted');
                var completionpercentageIdx = findColIndex('completionpercentage');
                var xpIdx = findColIndex('xp');

                // Started.
                var timecreatedData = api.column(timecreatedIdx, {filter: 'applied'}).data();
                var countTimecreated = timecreatedData.reduce(function(acc, val) {
                    return acc + ((val && val > 0) ? 1 : 0);
                }, 0);
                var timecreatedPerc = ((countTimecreated / rowCount) * 100).toFixed(1) + '%';
                if (rowCount === 0) {
                    timecreatedPerc = '0%';
                }

                // Completed.
                var timecompletedData = api.column(timecompletedIdx, {filter: 'applied'}).data();
                var countTimecompleted = timecompletedData.reduce(function(acc, val) {
                    return acc + ((val && val > 0) ? 1 : 0);
                }, 0);
                var timecompletedPerc = ((countTimecompleted / rowCount) * 100).toFixed(1) + '%';
                if (rowCount === 0) {
                    timecompletedPerc = '0%';
                }

                // XP.
                var xpData = api.column(xpIdx, {filter: 'applied'}).data().toArray();
                xpData = xpData.map(x => parseFloat(x) || 0);
                var minXP = Math.min(...xpData);
                var maxXP = Math.max(...xpData);
                var sumXp = xpData.reduce(function(acc, val) {
                    return acc + val;
                }, 0);
                var avgXp = (sumXp / rowCount).toFixed(1);
                if (rowCount === 0) {
                    avgXp = '0';
                    minXP = '0';
                    maxXP = '0';
                }

                // Completion Percentage.
                var cpData = api.column(completionpercentageIdx, {filter: 'applied'}).data().toArray();
                cpData = cpData.map(x => parseFloat(x) || 0);
                var minCp = Math.min(...cpData);
                var maxCp = Math.max(...cpData);
                var sumCp = cpData.reduce(function(acc, val) {
                    return acc + val;
                }, 0);
                var avgCp = (sumCp / rowCount).toFixed(1) + '%';
                if (rowCount === 0) {
                    avgCp = '0%';
                    minCp = '0';
                    maxCp = '0';
                }

                if (api.column(timecreatedIdx).footer()) {
                    api.column(timecreatedIdx).footer().innerHTML = '<small>' + M.util.get_string('started', 'mod_interactivevideo')
                        + '</small>' + '<br>' + timecreatedPerc + ' (' + countTimecreated + '/' + rowCount + ')';
                }
                if (api.column(timecompletedIdx).footer()) {
                    api.column(timecompletedIdx).footer().innerHTML = '<small>'
                        + M.util.get_string('completed', 'mod_interactivevideo')
                        + '</small>' + '<br>' + timecompletedPerc + ' (' + countTimecompleted + '/' + rowCount + ')';
                }
                if (api.column(xpIdx).footer()) {
                    api.column(xpIdx).footer().innerHTML = '<small>' + M.util.get_string('avg', 'mod_interactivevideo')
                        + ' (' + M.util.get_string('min', 'mod_interactivevideo') + '/' +
                        M.util.get_string('max', 'mod_interactivevideo')
                        + ')</small>' + '<br>' + avgXp + ' (' + minXP + '/' + maxXP + ')';
                }
                if (api.column(completionpercentageIdx).footer()) {
                    api.column(completionpercentageIdx).footer().innerHTML
                        = '<small>' + M.util.get_string('avg', 'mod_interactivevideo')
                        + ' (' + M.util.get_string('min', 'mod_interactivevideo') + '/' +
                        M.util.get_string('max', 'mod_interactivevideo')
                        + ')</small>' + '<br>' + avgCp + ' (' + minCp + '/' + maxCp + ')';
                }

                // Outcomes: how many learners have been rated on at least one.
                var outcomesIdx = findColIndex('outcomes');
                if (outcomesIdx >= 0 && api.column(outcomesIdx).footer()) {
                    var outcomesData = api.column(outcomesIdx, {filter: 'applied'}).data();
                    var countRated = outcomesData.reduce(function(acc, val) {
                        return acc + ((val && val.rated > 0) ? 1 : 0);
                    }, 0);
                    var ratedPerc = '0%';
                    if (rowCount > 0) {
                        ratedPerc = ((countRated / rowCount) * 100).toFixed(1) + '%';
                    }
                    api.column(outcomesIdx).footer().innerHTML = '<small>'
                        + M.util.get_string('outcomesreportrated', 'mod_interactivevideo')
                        + '</small>' + '<br>' + ratedPerc + ' (' + countRated + '/' + rowCount + ')';
                }

                columns.forEach(function(column) {
                    if (column.itemid) {
                        var itemid = column.itemid;
                        var itemIdx = columns.findIndex(col => col.itemid === itemid);
                        var itemData = api.column(itemIdx, {filter: 'applied'}).data();
                        var countItem = itemData.reduce(function(acc, val) {
                            let completiondetails;
                            try {
                                completiondetails = JSON.parse(val.completiondetails).map(x => JSON.parse(x));
                            } catch (e) {
                                return acc;
                            }
                            let details = completiondetails.find(x => Number(x.id) == Number(itemid));
                            if (details) {
                                if (details.deleted) {
                                    return acc;
                                }
                                return acc + 1;
                            }
                            return acc;
                        }, 0);
                        var itemPerc = ((countItem / rowCount) * 100).toFixed(1) + '%';
                        if (rowCount === 0) {
                            itemPerc = '0%';
                        }
                        if (api.column(itemIdx).footer()) {
                            api.column(itemIdx).footer().innerHTML = itemPerc;
                        }
                    }
                });
            },
            "initComplete": function() {
                ReportBase.bindSearchBox(this.api(), Boolean(serverSide));
                let $reportTable = $('#reporttable');
                if (hasCompletion) {
                    $reportTable.find('th .controls').removeClass("d-none");
                }
                if (itemids.length == 0) {
                    $reportTable.find('th .controls').addClass("d-none");
                }
                $reportTable.find("table#completiontable")
                    .wrap("<div style='overflow:auto;position:relative' class='completiontablewrapper my-2'></div>");
                $reportTable.find('.dataTables_length').addClass("d-inline iv-ml-1");
                $reportTable.find(".dataTables_filter").addClass("d-inline iv-float-right");
                $reportTable.find(".table-responsive").addClass("p-1");
                $reportTable.find(".spinner-grow").remove();
                $reportTable.find("table#completiontable").removeClass("invisible");
                $reportTable.find("#background-loading").fadeOut(300);

                // A label's text is no control of its own: its click must not also sort the column.
                $reportTable.find('th .controls label').on('click', (e) => e.stopPropagation());

                const filtersLabel = escapeHtml(M.util.get_string('reportfilters', 'mod_interactivevideo'));
                $(`<button type="button" class="btn btn-sm btn-secondary iv-font-weight-bold iv-ml-1 d-inline-block" id="filters"
                    aria-expanded="false" aria-controls="filterregion" aria-label="${filtersLabel}"
                    title="${filtersLabel}"><i class="bi bi-funnel left fa-fw fs-unset" aria-hidden="true"></i></button>`)
                    .insertAfter(".dataTables_filter label");
                $(document).off('click', '#filters').on('click', '#filters', function() {
                    const expand = $(this).attr('aria-expanded') !== 'true';
                    $('#filterregion')[expand ? 'slideDown' : 'slideUp']('fast', 'swing');
                    $(this).attr('aria-expanded', expand ? 'true' : 'false')
                        .find('i').toggleClass('bi-funnel', !expand).toggleClass('bi-funnel-fill', expand);
                });
                $reportTable.find('#filterregion').hide();

                profileFields.forEach((element) => {
                    $(ReportBase.renderFilterBox(element, data, isBS5)).appendTo("#filterregion");
                });

                // Init select2
                $(`#filterregion .${isBS5 ? 'form' : 'custom'}-select[multiple]`).select2({
                    dropdownParent: $('body'),
                    width: '100%',
                    placeholder: M.util.get_string('select', 'mod_interactivevideo'),
                    allowClear: true,
                });
                $(`.${isBS5 ? 'form' : 'custom'}-select`)
                    .on('select2:open', function(e) {
                        const evt = "scroll.select2";
                        $(e.target).parents().off(evt);
                        $(window).off(evt);
                    });

                $reportTable.find("#filterregion").append(`<div class="col-sm-6 col-md-4 col-lg-3 col-xl-4 iv-pl-0 iv-pr-2 mb-2">
                    <div class="iv-form-group mb-1" id="timecreatedrange">
                    <label for="timecreatedrange">${M.util.get_string('timecreatedrange', 'mod_interactivevideo')}</label>
                    <div class="input-group input-group-sm">
                        <input type="date" class="form-control" id="timecreatedstart"/>
                        <input type="date" class="form-control" id="timecreatedend"/>
                    </div>
                    </div>
                </div>
                <div class="col-sm-6 col-md-4 col-lg-3 col-xl-4 iv-pl-0 iv-pr-2 mb-2">
                    <div class="iv-form-group mb-1" id="timecompletedrange">
                    <label for="timecompletedrange">${M.util.get_string('timecompletedrange', 'mod_interactivevideo')}</label>
                    <div class="input-group input-group-sm">
                        <input type="date" class="form-control" id="timecompletedstart"/>
                        <input type="date" class="form-control" id="timecompletedend"/>
                    </div>
                    </div>
                </div>
                `);

                $reportTable.find("#filterregion").append(`<div class="col-12 p-0 mx-0">
                    <span class="text-muted small">${M.util.get_string('separatesearchtermsbyslash', 'mod_interactivevideo')}</span>
                    </div>`);
                createTooltips($reportTable.find(`table [data${isBS5 ? '-bs' : ''}-toggle="tooltip"]`));
                if (isBS5) {
                    $('.custom-select').toggleClass('custom-select form-select');
                }
            }
        };

        if (!serverSide) {
            return options;
        }

        delete options.data;
        // Every page, sort, search and filter is a request: show at once that one is running, or it gets clicked again.
        options.language.processing = '<span class="spinner-border spinner-border-sm iv-mr-1" aria-hidden="true"></span>'
            + M.util.get_string('datatableprocessing', 'mod_interactivevideo');
        // DataTables 1.13 builds the processing element only where the dom string has an "r": without it the
        // indicator above is never drawn, however processing is set.
        options.dom = options.dom.replace('>t<', '>rt<');
        return Object.assign(options, {
            serverSide: true,
            processing: true,
            ajax: serverSide.ajax,
            // The search reaches the database; a pause in typing sends it, not every key.
            searchDelay: SEARCH_DEBOUNCE,
            lengthMenu: [10, 25, 50, ReportBase.SERVER_MAX_LENGTH],
            stateLoadParams: function(settings, state) {
                // A state saved by the client-side table may sort a column the server does not, or show "All".
                state.order = (state.order || []).filter((entry) => serverSide.isOrderable(entry[0]));
                const length = Number(state.length);
                state.length = length > 0 ? Math.min(length, ReportBase.SERVER_MAX_LENGTH) : 25;
            },
            footerCallback: function() {
                ReportBase.writeServerFooter(this.api(), columns, serverSide.getAggregates());
            },
        });
    }

    /**
     * Register bulk actions for the DataTable.
     *
     * @param {Object} tabledata The DataTable instance.
     * @param {Object} config Configuration parameters.
     */
    static registerBulkActions(tabledata, config) {
        const {
            courseid,
            cmid,
            ajaxUrl,
            ajaxMethod = 'POST',
            ajaxAction,
            wsMethod,
            sesskey = M.cfg.sesskey,
            contextid = M.cfg.contextid
        } = config;

        /* A server-side draw replaces the rows, and DataTables Select forgets every row that left the page,
           so in server mode the selection is kept here across draws: user id => completion id. */
        const serverSide = ReportBase.isServerSide(tabledata);
        const selection = new Map();

        tabledata.on("select deselect", function(e, dt, type, indexes) {
            e.stopImmediatePropagation();
            if (serverSide && type === 'row') {
                tabledata.rows(indexes).every(function() {
                    const row = this.data() || {};
                    if (e.type === 'select' && row.completionid) {
                        selection.set(String(row.id), row.completionid);
                    } else if (e.type === 'deselect') {
                        selection.delete(String(row.id));
                    }
                    return true;
                });
            }
            var selectedRows = tabledata.rows({selected: true});

            // Update checkboxes.
            selectedRows.every(function() {
                $(this.node()).find("td:first-child input.bulk").prop("checked", true);
                return true;
            });
            tabledata.rows({selected: false}).every(function() {
                $(this.node()).find("td:first-child input.bulk").prop("checked", false);
                return true;
            });

            $('#bulkactions').remove();

            // No "select all matching" in either mode: on a large report that would be a mass delete in one click.
            const count = serverSide ? selection.size : selectedRows.count();
            if (count > 0 && count <= 20) {
                $('#completiontable_length').after(`<div class="d-flex align-items-center" id="bulkactions">
                    <button class="btn btn-sm btn-danger iv-ml-1" id="bulkdelete">
                        <i class="bi bi-trash3 iv-mr-1 fs-unset"></i>${M.util.get_string('delete', 'mod_interactivevideo')}
                         (${count})
                    </button>
                    </div>`);
            }
        });

        if (serverSide) {
            // Tick again the rows of the new page that were selected, dropping any whose progress is gone.
            tabledata.on('draw', function() {
                tabledata.rows((index, row) => selection.has(String(row.id))).every(function() {
                    const row = this.data() || {};
                    if (row.completionid) {
                        this.select();
                    } else {
                        selection.delete(String(row.id));
                    }
                    return true;
                });
            });
        }

        let deleting = false;
        $(document).on('click', '#bulkdelete', function() {
            if (deleting) {
                return;
            }
            let selectedRows = tabledata.rows({selected: true});
            let selectedData = selectedRows.data().toArray();
            let selectedIds = serverSide ? [...selection.values()] : selectedData.map(x => x.completionid);
            let selectedUsers = serverSide ? [...selection.keys()] : selectedData.map(x => x.id);

            const bulkDelete = async() => {
                // Pressed again while the request runs, the button would send the same delete twice.
                if (deleting) {
                    return;
                }
                deleting = true;
                $('#bulkdelete').prop('disabled', true);
                if (wsMethod) {
                    const Ajax = await import('core/ajax');
                    const res = await Ajax.call([{
                        methodname: wsMethod,
                        args: {
                            contextid: contextid,
                            cmid: cmid,
                            recordids: selectedIds.join(','),
                            courseid: courseid,
                        }
                    }])[0];

                    if (res.status == 'success') {
                        finalizeDelete();
                    } else {
                        showError();
                    }
                } else {
                    $.ajax({
                        url: ajaxUrl,
                        method: ajaxMethod,
                        dataType: "text",
                        data: {
                            action: ajaxAction,
                            completionids: selectedIds.join(','),
                            courseid: courseid,
                            cmid: cmid,
                            contextid: contextid,
                            sesskey: sesskey,
                        },
                        success: function(response) {
                            if (response == 'deleted') {
                                finalizeDelete();
                            } else {
                                showError();
                            }
                        },
                        error: showError
                    });
                }
            };

            const finalizeDelete = () => {
                deleting = false;
                if (serverSide) {
                    selection.clear();
                    tabledata.rows().deselect();
                    $('#bulkactions').remove();
                    ReportBase.reloadServerTable(tabledata);
                    require(['core/toast'], (Toast) => {
                        Toast.add(M.util.get_string('completionresetsuccess', 'mod_interactivevideo'), {
                            type: 'success'
                        });
                    });
                    return;
                }
                selectedRows.every(function() {
                    let targetdata = this.data();
                    targetdata.completionpercentage = 0;
                    targetdata.timecompleted = 0;
                    targetdata.xp = 0;
                    targetdata.timecreated = 0;
                    targetdata.completeditems = null;
                    targetdata.completiondetails = null;
                    targetdata.completionid = null;
                    tabledata.row(this.node()).data(targetdata);
                    return true;
                });
                tabledata.rows().deselect();
                tabledata.draw();
                require(['core/toast'], (Toast) => {
                    Toast.add(M.util.get_string('completionresetsuccess', 'mod_interactivevideo'), {
                        type: 'success'
                    });
                });
            };

            const showError = () => {
                deleting = false;
                $('#bulkdelete').prop('disabled', false);
                require(['core/toast'], (Toast) => {
                    Toast.add(M.util.get_string('completionreseterror', 'mod_interactivevideo'), {
                        type: 'error'
                    });
                });
            };

            const Notification = require('core/notification');
            try {
                Notification.deleteCancelPromise(
                    M.util.get_string('deletecompletion', 'mod_interactivevideo'),
                    M.util.get_string('deleterecordforselectedusers', 'mod_interactivevideo', selectedUsers.length),
                    M.util.get_string('delete', 'mod_interactivevideo')
                ).then(async() => {
                    return bulkDelete();
                }).catch(() => {
                    return;
                });
            } catch {
                Notification.saveCancel(
                    M.util.get_string('deletecompletion', 'mod_interactivevideo'),
                    M.util.get_string('deleterecordforselectedusers', 'mod_interactivevideo', selectedUsers.length),
                    M.util.get_string('delete', 'mod_interactivevideo'),
                    function() {
                        return bulkDelete();
                    }
                );
            }
        });
    }

    /**
     * Registers single reset handlers for the DataTable.
     *
     * @param {Object} tabledata - The DataTable instance.
     * @param {Object} config - Configuration options.
     */
    static registerSingleReset(tabledata, config) {
        $(document).on('click', 'td .reset', function(e) {
            e.preventDefault();
            const recordid = $(this).data('record');
            let $this = $(this);
            // A reset already sent for this row is not sent again.
            if ($this.prop('disabled')) {
                return;
            }

            // In server mode the row comes back from the server; otherwise it is cleared in place.
            const clearRow = () => {
                if (ReportBase.isServerSide(tabledata)) {
                    tabledata.row($this.closest('tr')).deselect();
                    ReportBase.reloadServerTable(tabledata);
                    return;
                }
                let targetdata = tabledata.row($this.closest('tr')).data();
                targetdata.completionpercentage = 0;
                targetdata.timecompleted = 0;
                targetdata.xp = 0;
                targetdata.timecreated = 0;
                targetdata.completeditems = null;
                targetdata.completiondetails = null;
                targetdata.completionid = null;
                let row = tabledata.row($this.closest('tr'));
                row.data(targetdata);
                row.deselect();
                tabledata.draw();
            };

            const performReset = async() => {
                $this.prop('disabled', true);
                try {
                    if (config.wsMethod) {
                        const res = await Ajax.call([{
                            methodname: config.wsMethod,
                            args: {
                                contextid: M.cfg.contextid,
                                cmid: config.cmid,
                                recordids: recordid.toString(),
                                courseid: config.courseid,
                            }
                        }])[0];

                        if (res.status == 'success') {
                            clearRow();
                            addToast(M.util.get_string('completionresetsuccess', 'mod_interactivevideo'), {
                                type: 'success'
                            });
                        } else {
                            addToast(M.util.get_string('completionreseterror', 'mod_interactivevideo'), {
                                type: 'error'
                            });
                        }
                    } else if (config.ajaxUrl) {
                        await $.ajax({
                            url: config.ajaxUrl,
                            method: 'POST',
                            dataType: "text",
                            data: {
                                action: config.ajaxAction || 'delete_progress_by_id',
                                recordid,
                                courseid: config.courseid,
                                cmid: config.cmid,
                                contextid: M.cfg.contextid,
                                sesskey: M.cfg.sesskey,
                            },
                            success: function(response) {
                                if (response == 'deleted') {
                                    clearRow();
                                    addToast(M.util.get_string('completionresetsuccess', 'mod_interactivevideo'), {
                                        type: 'success'
                                    });
                                }
                            },
                            error: function() {
                                addToast(M.util.get_string('completionreseterror', 'mod_interactivevideo'), {
                                    type: 'error'
                                });
                            }
                        });
                    }
                } finally {
                    // The button goes with its row once the reset lands; after an error it is pressable again.
                    $this.prop('disabled', false);
                }
            };

            const Notification = require('core/notification');
            try {
                Notification.deleteCancelPromise(
                    M.util.get_string('deletecompletion', 'mod_interactivevideo'),
                    M.util.get_string('areyousureyouwanttoresetthecompletiondata', 'mod_interactivevideo'),
                    M.util.get_string('delete', 'mod_interactivevideo')
                ).then(() => {
                    return performReset();
                }).catch(() => {
                    return;
                });
            } catch {
                Notification.saveCancel(
                    M.util.get_string('deletecompletion', 'mod_interactivevideo'),
                    M.util.get_string('areyousureyouwanttoresetthecompletiondata', 'mod_interactivevideo'),
                    M.util.get_string('delete', 'mod_interactivevideo'),
                    function() {
                        return performReset();
                    }
                );
            }
        });
    }

    /**
     * Renders annotation logs in a DataTable with specified options.
     *
     * @param {Object} data - The data to be displayed in the table.
     * @param {Array} data.rows - The rows of data to be displayed.
     * @param {string} node - The DOM node selector where the table will be rendered.
     * @param {string} title - The title used for export options.
     */
    static renderAnnotationLogs(data, node, title) {
        foldSearchTypes();
        let tableOptions = {
            "data": data.rows,
            "deferRender": true,
            "pageLength": 25,
            "order": [[0, "asc"]],
            "columnDefs": [
                {
                    "targets": 'not-sortable',
                    "sortable": false,
                },
            ],
            "pagingType": "full",
            "language": {
                "lengthMenu": "_MENU_",
                "zeroRecords": M.util.get_string('nofound', "mod_interactivevideo"),
                "search": `<span class="d-none d-md-inline">${M.util.get_string('search', "mod_interactivevideo")}</span>`,
                "info": M.util.get_string('datatableinfo', "mod_interactivevideo"),
                "infoEmpty": M.util.get_string('datatableinfoempty', "mod_interactivevideo"),
                "infoFiltered": M.util.get_string('datatableinfofiltered', "mod_interactivevideo"),
                "paginate": {
                    "first": '<i class="bi bi-chevron-double-left fs-unset"></i>',
                    "last": '<i class="bi bi-chevron-double-right fs-unset"></i>',
                    "next": '<i class="bi bi-chevron-right fs-unset"></i>',
                    "previous": '<i class="bi bi-chevron-left fs-unset"></i>'
                },
                // The names of the paging buttons, which show an icon alone.
                "aria": {
                    "paginate": {
                        "first": M.util.get_string('first', "mod_interactivevideo"),
                        "last": M.util.get_string('last', "mod_interactivevideo"),
                        "next": M.util.get_string('next', "mod_interactivevideo"),
                        "previous": M.util.get_string('previous', "mod_interactivevideo")
                    }
                },
                "select": {
                    rows: {
                        _: M.util.get_string('rowsselected', 'mod_interactivevideo'),
                    }
                }
            },
            stateSaveParams: function(settings, data) {
                // We only want to save the state of the colvis and length menu
                data.search.search = "";
                data.start = 0;
                data.columns.forEach(function(column) {
                    column.search.search = "";
                });
                return data;
            },
            stateSave: true,
            "dom": `Blft<'row'<'col-sm-6'i><'col-sm-6'p>>`,
            "buttons": [
                {
                    extend: "copyHtml5",
                    text: '<i class="bi bi-copy fa-fw fs-unset"></i>',
                    titleAttr: M.util.get_string('copy', "mod_interactivevideo"),
                    className: "btn btn-sm border-0",
                    messageTop: null,
                    title: null,
                    exportOptions: spreadsheetSafe({
                        columns: ['.exportable'],
                        format: {
                            body: function(data) {
                                // Remove any HTML tags from the data.
                                const text = parseInert(data);
                                return text.textContent.replace(/\n/g, ' ').replace(/\t/g, ' ').replace(/\r/g, ' ');
                            }
                        }
                    })
                },
                {
                    extend: "csvHtml5",
                    text: '<i class="bi bi-filetype-csv fa-fw fs-unset"></i>',
                    titleAttr: "CSV",
                    title: title,
                    className: "btn btn-sm border-0",
                    exportOptions: spreadsheetSafe({
                        columns: ['.exportable']
                    })
                },
                {
                    extend: "excelHtml5",
                    text: '<i class="bi bi-file-earmark-excel fa-fw fs-unset"></i>',
                    titleAttr: "Excel",
                    className: "btn btn-sm border-0",
                    title: title,
                    exportOptions: spreadsheetSafe({
                        columns: ['.exportable']
                    })
                }
            ],
            "initComplete": function() {
                ReportBase.bindSearchBox(this.api(), false);
                $(`${node} table`)
                    .wrap("<div style='overflow:auto;position:relative;width:100%' class='completiontablewrapper'></div>");
                $(`${node} .dataTables_length`).addClass("d-inline iv-ml-1");
                $(`${node} .dataTables_filter`).addClass("d-inline iv-float-right");
                $(`${node} .table-responsive`).addClass("p-1");
            }
        };

        $(`${node} table`).DataTable(tableOptions);
    }
}
