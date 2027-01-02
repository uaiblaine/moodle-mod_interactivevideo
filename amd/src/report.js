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
 * Handle report page
 *
 * @module     mod_interactivevideo/report
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import $ from 'jquery';
import Ajax from 'core/ajax';
import {get_string as getString} from 'core/str';
import ReportBase from 'mod_interactivevideo/report_base';
import * as ReportOutcomes from 'mod_interactivevideo/report_outcomes';
import Notification from 'core/notification';
import {add as addToast} from 'core/toast';
import JSZip from './libraries/jszip';
import './libraries/jquery.dataTables';
import './libraries/dataTables.bootstrap4';
import './libraries/dataTables.buttons';
import './libraries/buttons.bootstrap4';
import './libraries/buttons.html5';
import './libraries/buttons.colVis';
import './libraries/dataTables.select';
import './libraries/select.bootstrap4';
import './libraries/select2';
import quickform from './quickform';
import ModalEvents from 'core/modal_events';
import Base from 'mod_interactivevideo/type/base';
import {sanitiseReportHtml} from 'mod_interactivevideo/report_view';
import {addPictures} from 'mod_interactivevideo/report_picture';
import {interactionSortValue} from 'mod_interactivevideo/report_sort';
import {createTooltips} from 'mod_interactivevideo/bsplugin';
import {escapeHtml} from 'mod_interactivevideo/sink_text';
import {init as initExport} from 'mod_interactivevideo/report_tab_export';

/**
 * Escape text for HTML, for a learner's name or an interaction title placed in a confirmation or a toast.
 *
 * @param {*} text
 * @returns {string}
 */
const escapeText = (text) => $('<div>').text(String(text ?? '')).html();

/**
 * Parse annotation prop JSON, accepting a JSON string or an already-decoded object.
 *
 * @param {Object} annotation
 * @returns {Object}
 */
const parseAnnotationProp = (annotation) => {
    const raw = annotation?.prop;
    if (raw && typeof raw === 'object') {
        return raw;
    }
    try {
        const prop = JSON.parse(raw || '{}');
        return prop && typeof prop === 'object' ? prop : {};
    } catch (e) {
        return {};
    }
};

/**
 * Resolve the interaction type icon class from annotation prop JSON.
 *
 * @param {Object} annotation
 * @returns {string}
 */
const getAnnotationTypeIcon = (annotation) => {
    return parseAnnotationProp(annotation).icon || 'bi bi-info-circle';
};

/**
 * Give a row of the report page service the shape of a get_report_data_by_group row.
 *
 * A web service cannot return keys named by the site's settings, nor an object keyed by outcome id, so
 * the service sends the report and identity fields as a list under fields and the outcome levels as a
 * list; this puts both back where the cell renderers and the content types read them.
 *
 * @param {Object} row A row as the service sent it, changed in place
 * @returns {Object} The same row
 */
const shapeServerRow = (row) => {
    (row.fields || []).forEach((field) => {
        row[field.name] = field.value;
    });
    delete row.fields;
    if (row.outcomes) {
        const levels = {};
        (row.outcomes.levels || []).forEach((entry) => {
            levels[entry.outcomeid] = entry.level;
        });
        row.outcomes.levels = levels;
    }
    return row;
};

/**
 * Initializes the report functionality for the interactive video module.
 *
 * @param {number} cmid - The course module ID.
 * @param {number} groupid - The group ID.
 * @param {number} grademax - The maximum grade.
 * @param {Array} itemids - The annotation IDs.
 * @param {number} completionpercentage - The completion percentage.
 * @param {string} videourl - The video URL.
 * @param {string} videotype - The video type.
 * @param {Object} cm - The course module object.
 * @param {number} courseid - The course ID.
 * @param {number} start - The start time.
 * @param {number} end - The end time.
 * @param {string} posterimage - The poster image.
 * @param {string} name - The name of the activity.
 * @param {Object} access - The access object.
 */
const init = async(cmid, groupid, grademax, itemids, completionpercentage, videourl, videotype, cm, courseid, start, end,
    posterimage, name, access) => {
    // First, and apart from the table: the export works on the whole population, whatever the table loads.
    initExport(document.querySelector('[data-region="reportexport"]'));
    window.JSZip = JSZip;
    let player;
    const isBS5 = $('body').hasClass('bs-5');
    window.M = window.M || {};
    window.M.version = $('#iv-m-version').data('value');
    // Const bsAffix = isBS5 ? '-bs' : '';
    let ModalFactory;

    if (window.M.version < 403) {
        ModalFactory = await import('core/modal_factory');
    } else {
        ModalFactory = await import('core/modal');
    }

    quickform();

    require(['theme_boost/bootstrap/tooltip']);

    /* Above reportmaxlearners the table pages on the server: ajax.php refuses the whole population, which is
       all the client-side table can load. */
    const serverMode = Boolean(access.servermode);

    $('#background-loading').show();

    // Every learner of the report, which ajax.php refuses above reportmaxlearners.
    const requestAllRows = () => $.ajax({
        url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
        method: 'POST',
        data: {
            action: 'get_report_data_by_group',
            cmid: cmid,
            sesskey: M.cfg.sesskey,
            contextid: M.cfg.contextid,
            ctxid: M.cfg.courseContextId,
            courseid: courseid,
            groupid: groupid,
        }
    });
    // In server mode nothing is loaded up front: each draw asks the report page service for its page.
    const getReportData = serverMode ? $.Deferred().resolve([]).promise() : requestAllRows();

    let itemsdata = $('#itemsdata').text();
    try {
        itemsdata = JSON.parse(itemsdata || '[]');
    } catch (e) {
        itemsdata = [];
    }
    if (!Array.isArray(itemsdata)) {
        itemsdata = [];
    }
    // Init the contenttypes that has initonreport.
    let initonreport = itemsdata.filter(x => parseAnnotationProp(x).initonreport);
    initonreport = [...new Set(initonreport.map(x => x.type))];

    let contentTypes;
    let relContentTypeAmd = {};
    let tabledata;

    $.when(getReportData).done(async(data) => {
        // A refusal from ajax.php arrives as HTTP 200 with an error body, not as the rows.
        if (!Array.isArray(data)) {
            $('#background-loading').hide();
            const message = document.createElement('div');
            message.textContent = (data && (data.error || data.errorcode)) || '';
            Notification.addNotification({message: message.innerHTML, type: 'error'});
            return;
        }
        // Before anything reads the rows: the server sends the pictures' fields, not their markup.
        addPictures(data, courseid);
        contentTypes = itemsdata.map(x => parseAnnotationProp(x));
        // Unique content types based on name.
        contentTypes = contentTypes.filter((value, index, self) =>
            index === self.findIndex((t) => (
                t.name === value.name && t.type === value.type
            ))
        );
        // Require[] all AMD modules that are used in the report.
        const loadPromises = contentTypes.map(contentType => {
            return new Promise((resolve) => {
                if (!contentType.amdmodule) {
                    resolve();
                    return;
                }
                require([contentType.amdmodule], (Module) => {
                    try {
                        relContentTypeAmd[contentType.name] = new Module(player, itemsdata, cmid, courseid, null,
                            completionpercentage, null, grademax, videotype, null,
                            end - start, start, end, contentType, cm, null, {}, null, null, {
                            url: videourl,
                            posterimage,
                            name,
                        });
                    } catch (error) {
                        window.console.error(error);
                    }
                    resolve();
                }, (error) => {
                    // The report goes on without this type: its cells have a branch for a missing module.
                    window.console.error(error);
                    resolve();
                });
            });
        });

        await Promise.all(loadPromises);

        const hasCompletion = serverMode ? Boolean(access.hascompletion) : data.some(x => x.timecreated > 0);
        let profileFields = [];
        let customProfileFields = data.map(x => x.customfields);
        // Combine all custom profile fields and remove duplicates.
        customProfileFields = customProfileFields.reduce((acc, val) => {
            return acc.concat(val);
        }, []);
        customProfileFields = [...new Set(customProfileFields)];
        // Remove the undefined values.
        customProfileFields = customProfileFields.filter(x => x !== undefined);
        $("#completiontable th.profilefield").each(function() {
            const pr = {
                index: $("#completiontable th").index($(this)),
                text: $(this).text(),
                name: $(this).attr('id'),
                type: 'text'
            };
            if (customProfileFields && customProfileFields.length > 0) {
                const customField = customProfileFields.find(x => x.shortname === pr.name.replace('profile_field_', ''));
                if (customField) {
                    pr.type = customField.type;
                }
            }
            profileFields.push(pr);
        });

        let exportOptions = ReportBase.getExportOptions();

        let columns = [
            {
                data: "id",
                visible: false,
                className: "exportable inv d-none",
            },
            {
                data: "picture",
                render: function(data, type, row) {
                    if (type === 'sort') {
                        return row.fullname;
                    }
                    let deletebutton = '';
                    if (access.canedit == 1) {
                        deletebutton = `<button title="${M.util.get_string('reset', 'mod_interactivevideo')}"
                 class="btn border-0 btn-sm text-danger reset m-1" data-record="${row.completionid}"
                  data-userid="${row.id}">
                 <i class="bi bi-trash3"></i></button>`;
                    }
                    // Put _target=blank to open the user profile in a new tab (use regex)
                    data = data.replace(/<a /g, '<a target="_blank" ');
                    // A long page can run below the fold; its pictures load as they scroll into view.
                    data = data.replace(/<img /g, '<img loading="lazy" ');
                    return `<div class="d-flex align-items-center">
                    ${access.canedit == 1 ? `<input class="iv-mr-3 bulk" type="checkbox"
                         aria-label="${escapeHtml(row.fullname)}"
                         data-record="${row.completionid}" ${row.timecreated > 0 ? '' : 'disabled'}
                         data-userid="${row.id}"/>` : ''}
                    <div class="text-truncate d-flex align-items-center justify-content-between flex-grow-1">${data}
                ${row.timecreated > 0 ? deletebutton : ''}</div></div>`;
                },
                className: "bg-white sticky-left-0",
            },
        ];

        let $identitycolumn = $('#reporttable th.profilefield');
        if ($identitycolumn.length > 0) {
            $identitycolumn.each(function() {
                let $this = $(this);
                // A user field is plain text, which the learner may be able to edit; a custom field's formatted value
                // is HTML the server rendered. DataTables parses the text it searches as HTML, to decode its entities,
                // so that is escaped as well as what is displayed.
                const cellText = (data, type) => (['display', 'filter'].includes(type) ? escapeHtml(data) : data);
                columns.push({
                    data: $(this).attr('id'),
                    render: function(data, type, row) {
                        if (!row.customfields) {
                            return cellText(data, type);
                        }
                        let field = row.customfields.find(x => x.shortname === $this.attr('id').replace('profile_field_', ''));
                        if (!field) {
                            return cellText(data, type);
                        }
                        if (type === 'display') {
                            return field.formatted !== undefined ? field.formatted : cellText(data, type);
                        }
                        return cellText(field.value, type); // The stored value, for filtering and sorting.
                    },
                });
            });
        }

        columns = columns.concat([
            {
                data: "timecreated",
                "render": function(data, type) {
                    if (!data || data == 0) {
                        if (type === 'display') {
                            return '';
                        } else {
                            return 0;
                        }
                    } else {
                        const date = new Date(data * 1000);
                        if (type === 'display') {
                            return date.toLocaleString();
                        } else if (type === 'filter' || type === 'sort') {
                            return date.getTime();
                        }
                        return data;
                    }
                },
                className: "exportable timecreated"
            },
            {
                data: "timecompleted",
                render: function(data, type, row) {
                    if (!data || data == 0) {
                        if (!row.timecreated) {
                            if (type === 'display') {
                                return '';
                            } else {
                                return 0;
                            }
                        } else {
                            if (type === 'display') {
                                return M.util.get_string('inprogress', 'mod_interactivevideo');
                            } else {
                                return 0;
                            }
                        }
                    } else {
                        const date = new Date(data * 1000);
                        if (type === 'display') {
                            return date.toLocaleString();
                        } else if (type === 'filter' || type === 'sort') {
                            return date.getTime();
                        }
                        return data;
                    }
                },
                className: "exportable" + (itemids.length == 0 ? " inv d-none" : "")
            },
            {
                data: "completionpercentage",
                render: function(data, type) {
                    if (data) {
                        return data + "%";
                    } else {
                        if (type === 'display') {
                            return "";
                        }
                        return 0;
                    }
                },
                className: "exportable" + (itemids.length == 0 ? " inv d-none" : "")
            },
            {
                data: "xp",
                render: function(data) {
                    if (data) {
                        return data;
                    } else {
                        return "";
                    }
                },
                className: "exportable" + (itemids.length == 0 ? " inv d-none" : "")
            }
        ]);

        // The outcome column, when the activity's report asks for one.
        const outcomedefinitions = ReportOutcomes.getDefinitions();
        if (outcomedefinitions.length > 0) {
            columns.push(ReportOutcomes.column());
        }

        // Server mode: what the report page service sorts, and what the last answer counted for the footer.
        const serverState = {aggregates: null, aggregatesKey: null, options: false};
        const sortable = new Set(access.sortable || []);
        const sortName = (column) => {
            const name = column && column.data === 'picture' ? 'name' : column?.data;
            return typeof name === 'string' && sortable.has(name) ? name : '';
        };
        let serverSide = null;
        if (serverMode) {
            // A column the server cannot sort offers no sorting at all, rather than one that does nothing.
            columns.forEach((column) => {
                if (!sortName(column)) {
                    column.orderable = false;
                }
            });
            // Interaction columns do not filter on the server.
            $('#reporttable th.rotate input.controls').remove();

            serverSide = {
                isOrderable: (index) => Boolean(sortName(columns[index])),
                getAggregates: () => serverState.aggregates,
                ajax: async(request, callback, settings) => {
                    const filters = ReportBase.getServerFilters(profileFields);
                    const search = request.search && request.search.value ? request.search.value : '';
                    // The footer's figures change with the search and the filters, not with the page or the order.
                    const key = JSON.stringify({search, filters});
                    const stale = ReportBase.takeStaleAggregates(settings);
                    const order = (request.order || [])[0];
                    // An empty page on failure, so that DataTables ends its processing indicator.
                    let answer = {draw: request.draw, recordsTotal: 0, recordsFiltered: 0, data: []};
                    try {
                        const response = await Ajax.call([{
                            methodname: 'mod_interactivevideo_get_report_page',
                            args: {
                                cmid: cmid,
                                groupid: groupid,
                                draw: request.draw,
                                start: request.start,
                                length: request.length,
                                ordercolumn: order ? sortName(columns[order.column]) : '',
                                orderdir: order && order.dir === 'desc' ? 'desc' : 'asc',
                                search: search,
                                filters: filters,
                                withaggregates: stale || key !== serverState.aggregatesKey,
                                withoptions: !serverState.options,
                            },
                        }])[0];
                        if (response.aggregates) {
                            serverState.aggregates = response.aggregates;
                            serverState.aggregatesKey = key;
                        }
                        if (response.filteroptions) {
                            // Before the filter region is built, which happens once this first page is drawn.
                            serverState.options = true;
                            response.filteroptions.forEach((field) => {
                                const target = profileFields.find((element) => element.name === field.name);
                                if (target) {
                                    target.type = field.type;
                                    target.options = field.capped ? undefined : field.values;
                                }
                            });
                        }
                        const rows = response.data.map(shapeServerRow);
                        addPictures(rows, courseid);
                        answer = {
                            draw: response.draw,
                            recordsTotal: response.recordsTotal,
                            recordsFiltered: response.recordsFiltered,
                            data: rows,
                        };
                    } catch (error) {
                        Notification.exception(error);
                    }
                    callback(answer);
                },
            };
        }

        let datatableOptions = ReportBase.getDataTableOptions({
            columns,
            exportOptions,
            hasCompletion,
            itemids,
            profileFields,
            isBS5,
            data,
            serverSide
        });

        /* The server export above the table replaces the CSV and Excel buttons, which saw only the rows in this
           browser; the column picker stays. Copy stays in client mode, where the browser holds every row it
           copies, and goes in server mode, where it would copy one page. */
        datatableOptions.buttons = datatableOptions.buttons.filter(
            button => button.extend === 'colvis' || (!serverMode && button.extend === 'copyHtml5')
        );

        Object.assign(datatableOptions, {
            "deferRender": true,
            "rowId": "id",
            "pageLength": 25,
            // On the server, by name: a page costs a few ms that way, and about 0.1 s by start time, which no index serves.
            "order": serverMode
                ? [[columns.findIndex(c => c.data == 'picture'), 'asc']]
                : [[columns.findIndex(c => c.data == 'timecreated'), 'desc'], [1, 'asc']],
            "columnDefs": [
                {
                    "targets": 'not-sortable',
                    "sortable": false,
                },
                {
                    "targets": 'inv',
                    "visible": false,
                },
                {
                    "targets": 'colvis',
                    "visible": false,
                }
            ],
            "pagingType": "full",
        });


        $("#reporttable th.rotate").each(function() {
            const itemid = $(this).data("item").toString();
            const ctype = $(this).data("type");
            datatableOptions.columns.push({
                data: null,
                itemid: itemid,
                // Never on the server; in the browser up to report_population::interaction_sort_max() learners.
                orderable: !serverMode && Boolean(access.interactionsort),
                className: "text-center exportable data-cell iv-report-cell",
                render: function(data, rtype, row) {
                    // A number from the completion detail, not the cell's markup, and no content type renderer.
                    if (rtype === 'sort' || rtype === 'type') {
                        return interactionSortValue(row, itemid);
                    }
                    let completiondetails;
                    try {
                        completiondetails = JSON.parse(data.completiondetails).map(x => JSON.parse(x));
                    } catch (e) {
                        completiondetails = [];
                    }
                    let details = completiondetails.find(x => Number(x.id) == Number(itemid));
                    if (details) {
                        if (details.deleted) {
                            if (rtype === 'display') {
                                return `<i class="bi bi-trash3 text-muted"
                             title="${M.util.get_string('deletedbyinstructor', 'mod_interactivevideo')}"></i>`;
                            } else {
                                return '-';
                            }
                        }
                        // Some details carry no reportView, such as a game's progress entry. Every renderer
                        // below, a content type's included, reads it as a string.
                        if (typeof details.reportView !== 'string') {
                            details.reportView = '';
                        }
                        // Convert tooltip bs4 to bs5 for reportView.
                        if (isBS5) {
                            details.reportView = details.reportView.replace(/data-toggle="tooltip"/g, 'data-bs-toggle="tooltip"');
                            details.reportView = details.reportView.replace(/data-original-title/g, 'data-bs-original-title');
                            details.reportView = details.reportView.replace(/data-title/g, 'title');
                            details.reportView = details.reportView.replace(/data-placement/g, 'data-bs-placement');
                            details.reportView = details.reportView.replace(/data-html/g, 'data-bs-html');
                        }
                        let module = relContentTypeAmd[ctype];
                        let reportView = details.reportView;
                        let res = '';
                        if (module) {
                            let theAnnotation = itemsdata.find(x => x.id == itemid);
                            res = module.renderReportView(theAnnotation, details, {
                                access: access,
                                itemid: itemid,
                                ctype: ctype,
                                row: row,
                                data: data,
                            });
                        } else {
                            /* Sanitised, not escaped: this branch runs when no content type module is
                               registered for the column, and the string it renders is the learner's own,
                               which may be a span of markup. */
                            res = `<span class="completion-detail ${details.hasDetails ? 'cursor-pointer' : ''}"
                                 data-id="${itemid}" data-userid="${row.id}"
                                 data-type="${ctype}">${sanitiseReportHtml(reportView)}</span>`;
                            if (access.canedit == 1) {
                                const label = M.util.get_string('delete', 'mod_interactivevideo');
                                res += `<a href="#" role="button" aria-label="${label}" title="${label}"
                                  class="bi bi-trash3 fs-unset text-danger iv-report-cell-action delete-cell"></a>`;
                            }
                        }
                        if (details.xpOverridden && res.includes('completion-detail')) {
                            res = res.replace(
                                'class="completion-detail',
                                'class="completion-detail completion-detail--xp-overridden'
                            );
                        }
                        /* Whatever the content type returned, for every rendering DataTables asks for: the
                           export formatters parse this string into a live element too. */
                        return sanitiseReportHtml(res);
                    } else {
                        return '-';
                    }
                },
                "createdCell": function(td) {
                    $(td).attr("data-item", itemid);
                    $(td).attr("data-type", ctype);
                },
            });
        });

        // Create the footer for the table.
        let $tfoot = $('<tfoot></tfoot>');
        let $tr = $('<tr></tr>');
        columns.forEach(function(column) {
            let $td = $('<td></td>');
            if (column.data) {
                $td.attr('id', column.data);
            }
            if (column.itemid) {
                $td.attr('data-item', column.itemid);
            }
            $tr.append($td);
        });
        $tfoot.append($tr);
        $('#completiontable').append($tfoot);

        tabledata = $('#completiontable').DataTable(datatableOptions);

        // Handle select.
        tabledata.on("draw", function() {
            $('.tooltip').remove();
            $('tr.selected td.checkbox input').prop("checked", true);
            $('tr:not(.selected) td.checkbox input').prop("checked", false);
            const bsAffix = isBS5 ? '-bs' : '';
            createTooltips(
                $(`#completiontable [data${bsAffix}-toggle="tooltip"], #reporttable [data${bsAffix}-toggle="tooltip"]`));
        });

        ReportBase.registerBulkActions(tabledata, {
            courseid,
            cmid,
            ajaxUrl: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
            ajaxAction: 'delete_progress_by_ids',
        });

        if (serverMode) {
            // The server applies the filters: no column search and no ext.search, which DataTables ignores here.
            ReportBase.registerServerFilters(tabledata);
            ReportOutcomes.init(tabledata, ModalFactory, outcomedefinitions, () => serverState.aggregates || {learners: 0});
        } else {
            let filterTimer = null;
            $('#filterregion :input:not([type=date])').on('keyup change', function(e) {
                filterTimer = ReportBase.applyFilter(tabledata, $(this), e, filterTimer);
            });

            ReportOutcomes.init(tabledata, ModalFactory, outcomedefinitions);

            ReportBase.registerSearchFilters(tabledata, columns);
            ReportBase.registerClickHandlers(tabledata, columns);
        }

        // Right-click on data-cell to delete completion data for specific user and specific item.
        let deletingCell = false;
        $(document).on('click', 'td.data-cell .delete-cell', function(e) {
            e.preventDefault();
            if (access.canedit != 1 || deletingCell) {
                return;
            }
            let $this = $(this).closest('td');
            let itemid = $this.data('item');
            if ($this.text() === '-' || $this.text() === '') {
                return;
            }
            let userid = $this.closest('tr').attr('id');
            let userfullname = escapeText((tabledata.row($this.closest('tr')).data() || {}).fullname);
            let recordid = $this.closest('tr').find('td').eq(0).find('button').data('record');
            let cellIndex = $this.index();
            let title = escapeText($this.closest('table').find('th').eq(cellIndex).text());

            const deleteCompletionData = async() => {
                // Presses while a confirmed delete is on its way are ignored.
                if (deletingCell) {
                    return;
                }
                deletingCell = true;
                let theAnnotation = itemsdata.find(x => x.id == itemid);
                // A type whose module did not load is deleted from the way most types are.
                const module = relContentTypeAmd[theAnnotation.type] || new Base(player, itemsdata, cmid, courseid, null,
                    completionpercentage, null, grademax, videotype, null, end - start, start, end, {}, cm);
                try {
                    if (!await module.deleteCompletionData(recordid, itemid, userid)) {
                        throw new Error('');
                    }
                    if (serverMode) {
                        // The row and the footer come back from the server.
                        ReportBase.reloadServerTable(tabledata);
                    } else {
                        let targetdata = tabledata.row($this.closest('tr')).data();
                        targetdata.completeditems = JSON.stringify(
                            JSON.parse(targetdata.completeditems).filter(x => x.id != itemid));
                        let completiondetails = JSON.parse(targetdata.completiondetails);
                        completiondetails = completiondetails.map(x => {
                            x = JSON.parse(x);
                            if (x.id == itemid) {
                                x.hasDetails = true;
                                x.deleted = true;
                                x.reportView = '<i class="bi bi-trash3 text-danger"></i>';
                            }
                            return JSON.stringify(x);
                        });
                        targetdata.completiondetails = JSON.stringify(completiondetails);
                        tabledata.row($this.closest('tr')).data(targetdata).draw();
                    }
                    addToast(M.util.get_string('completedeletedforthisitem', 'mod_interactivevideo', {
                        item: title,
                        user: userfullname
                    }), {
                        type: 'success'
                    });
                } catch (error) {
                    // The row stays as it was; the server says why when it answered.
                    addToast(escapeText(error.message) || M.util.get_string('completionreseterror', 'mod_interactivevideo'), {
                        type: 'danger'
                    });
                } finally {
                    deletingCell = false;
                }
            };

            try {
                Notification.deleteCancelPromise(
                    M.util.get_string('deletecompletion', 'mod_interactivevideo'),
                    M.util.get_string('deleterecordforitemforuserconfirm', 'mod_interactivevideo', {
                        item: title,
                        user: userfullname
                    }),
                    M.util.get_string('delete', 'mod_interactivevideo')
                ).then(async() => {
                    return deleteCompletionData();
                }).catch(() => {
                    return;
                });
            } catch { // Fallback for older versions of Moodle.
                Notification.saveCancel(
                    M.util.get_string('deletecompletion', 'mod_interactivevideo'),
                    M.util.get_string('deleterecordforitemforuserconfirm', 'mod_interactivevideo', {
                        item: title,
                        user: userfullname
                    }),
                    M.util.get_string('delete', 'mod_interactivevideo'),
                    function() {
                        return deleteCompletionData();
                    }
                );
            }
        });

        initonreport.forEach((type) => {
            let module = relContentTypeAmd[type];
            if (module) {
                module.init();
                return;
            }
            let matchingContentTypes = contentTypes.find(x => x.name === type);
            let amdmodule = matchingContentTypes?.amdmodule;
            if (!amdmodule) {
                return;
            }
            require([amdmodule], function(Module) {
                new Module(player, itemsdata, cmid, courseid, null,
                    completionpercentage, null, grademax, videotype, null,
                    end - start, start, end, null, cm).init();
            }, (error) => window.console.error(error));
        });
        /**
         * The rows a content type's displayReportView() is handed, or null when it must not be called.
         *
         * A type is handed never more than reportmaxlearners rows, and never fewer rows than its population.
         * A population within the limit is loaded whole, through the guarded data request; above it only a
         * type declaring reportScope 'server' (see Base.reportScope), which derives its population on the
         * server, gets the page's rows.
         *
         * @param {Object} instance The content type's module instance
         * @returns {Promise<Array|null>}
         */
        const serverReportRows = async(instance) => {
            const max = Number(access.maxlearners) || 0;
            if (max > 0 && tabledata.page.info().recordsTotal <= max) {
                const rows = await requestAllRows();
                if (!Array.isArray(rows)) {
                    throw new Error((rows && (rows.error || rows.errorcode)) || '');
                }
                addPictures(rows, courseid);
                return rows;
            }
            if (instance.constructor && instance.constructor.reportScope === 'server') {
                return tabledata.rows().data().toArray();
            }
            return null;
        };

        /**
         * Say in an interaction's report that it could not be fetched, unless it is already showing something.
         *
         * @param {Object} root The modal root
         */
        const showReportError = async(root) => {
            const message = await getString('contentnotloaded', 'mod_interactivevideo');
            const $content = root.find('#content');
            if ($content.text().trim() === '' && $content.children().not('.loader').length === 0) {
                $content.empty().append($('<div class="alert alert-danger" role="alert"></div>').text(message));
            }
        };

        /**
         * Show an interaction's report: the content type's own view, or in server mode a "choose a group" notice.
         *
         * @param {Object} instance The content type's module instance
         * @param {Object} annotation The interaction
         * @param {Array|null} clientRows Every row, in client mode
         * @param {Object} root The modal root
         */
        const showReportView = async(instance, annotation, clientRows, root) => {
            try {
                if (!serverMode) {
                    await instance.displayReportView(annotation, clientRows, ReportBase, root, groupid);
                    return;
                }
                const rows = await serverReportRows(instance);
                if (rows) {
                    await instance.displayReportView(annotation, rows, ReportBase, root, groupid);
                    return;
                }
                const message = await getString('reportchoosegroup', 'mod_interactivevideo', access.maxlearners);
                root.find('#content').empty().append($('<div class="alert alert-info" role="status"></div>').text(message));
            } catch (error) {
                window.console.error(error);
                showReportError(root);
            }
        };

        // One interaction report at a time: a second click while one is opening would open it twice.
        let openingReport = false;
        const openInteractionReport = async function() {
            if (openingReport) {
                return;
            }
            openingReport = true;
            setTimeout(() => {
                openingReport = false;
            }, 1000);
            const convertSecondsToHMS = (seconds) => {
                const h = Math.floor(seconds / 3600);
                const m = Math.floor(seconds % 3600 / 60);
                const s = Math.floor(seconds % 3600 % 60);
                return (h > 0 ? h + ':' : '') + (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
            };
            let annotationid = $(this).closest('th').data('item');
            let theAnnotation = itemsdata.find(x => x.id == annotationid);
            // In server mode the table holds one page, which is not the report's population.
            let tabledatajson = serverMode ? null : tabledata.rows().data().toArray();
            let title = theAnnotation.formattedtitle;
            if (theAnnotation.timestamp > 0) {
                title += " @ " + convertSecondsToHMS(theAnnotation.timestamp);
            }
            const typeIcon = getAnnotationTypeIcon(theAnnotation);

            $('#annotation-modal').remove();
            let modal = await ModalFactory.create({
                body: `<div class="modal-body loader"></div>`,
                large: true,
                show: false,
                removeOnClose: true,
                isVerticallyCentered: true,
            });

            let root = modal.getRoot();
            root.attr({
                'id': 'annotation-modal',
                'data-id': theAnnotation.id,
            });

            if ($('body').hasClass('iframe')) {
                root.addClass('modal-fullscreen');
            }

            root.find('.modal-dialog').attr({
                'data-id': theAnnotation.id,
                'data-placement': 'popup',
                'id': 'message',
            }).addClass('active ' + theAnnotation.type);
            root.find('#message').html(`<div class="modal-content iv-rounded-lg">
                    <div class="modal-header d-flex align-items-center shadow-sm" id="title">
                        <h5 class="modal-title text-truncate mb-0 d-flex align-items-center"
                            id="modal-title-${theAnnotation.id}">
                            <i class="${typeIcon} iv-mr-2 d-none d-md-inline fs-25px" aria-hidden="true"></i>
                            <span class="text-truncate">${title}</span>
                        </h5>
                        <div class="btns d-flex align-items-center">
                            <button id="close-${theAnnotation.id}"
                             class="btn btn-flex iv-ml-3 p-0 border-0 bg-transparent interaction-dismiss close-modal"
                             aria-label="Close" data${isBS5 ? '-bs' : ''}-dismiss="modal">
                            <i class="bi bi-x-lg fs-25px" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                    <div class="modal-body" id="content">
                    <div class="loader w-100 mt-5"></div>
                    </div>
                    </div>
                </div>`);
            // The title core's dialog was labelled by went with its content.
            root.attr('aria-labelledby', `modal-title-${theAnnotation.id}`);

            root.find('#message').on('click', '#close-' + theAnnotation.id, function() {
                root.attr('data-region', 'modal-container');
                root.fadeOut(300, function() {
                    modal.hide();
                });
            });

            root.off(ModalEvents.hidden).on(ModalEvents.hidden, function() {
                $('#annotation-modal').remove();
            });

            // If click outside the modal, add jelly animation.
            root.off('click').on('click', function(e) {
                if ($(e.target).closest('.modal-content').length === 0) {
                    root.addClass('jelly-anim');
                }
            });

            // When modal is shown, resolve the promise.
            root.off(ModalEvents.shown).on(ModalEvents.shown, function() {
                root.attr('data-region', 'popup'); // Must set to avoid dismissing the modal when clicking outside.
                setTimeout(() => {
                    root.addClass('jelly-anim');
                }, 10);

                $('#annotation-modal .modal-body').fadeIn(300);
                let module = relContentTypeAmd[theAnnotation.type];
                if (module) {
                    showReportView(module, theAnnotation, tabledatajson, root);
                } else {
                    let matchingContentTypes = contentTypes.find(x => x.name === theAnnotation.type);
                    let amdmodule = matchingContentTypes?.amdmodule;
                    if (!amdmodule) {
                        return;
                    }
                    require([amdmodule], function(Module) {
                        theAnnotation.completed = true;
                        showReportView(new Module(player, itemsdata, cmid, courseid, null,
                            completionpercentage, null, grademax, videotype, null,
                            end - start, start, end, theAnnotation.prop, cm), theAnnotation, tabledatajson, root);
                    }, (error) => {
                        window.console.error(error);
                        showReportError(root);
                    });
                }
                $(this).find('.close-modal').focus();
                root.find('.modal-body').removeClass('loader');
            });

            root.on('animationend', function() {
                root.removeClass('jelly-anim');
            });

            modal.show();
        };
        $(document).on('click', 'th[data-item] a', openInteractionReport);
        // The title sits in a header that sorts when clicked: opening the report must not also sort the column.
        $('#completiontable thead th[data-item] a').on('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            return openInteractionReport.call(this);
        }).on('keydown keypress', function(e) {
            // The same for the keyboard, whose Enter on the header sorts as well, on keypress.
            if (e.key !== 'Enter' && e.key !== ' ') {
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            if (e.type === 'keydown') {
                openInteractionReport.call(this);
            }
        });

        ReportBase.registerSingleReset(tabledata, {
            courseid,
            cmid,
            ajaxUrl: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
            ajaxAction: 'delete_progress_by_id',
        });

        const openCompletion = (id, userid, type) => {
            let theAnnotation = itemsdata.find(x => x.id == id);
            let module = relContentTypeAmd[type];
            if (module) {
                return module.getCompletionData(theAnnotation, userid);
            }
            let matchingContentTypes = contentTypes.find(x => x.name === type);
            let amdmodule = matchingContentTypes?.amdmodule;
            if (!amdmodule) {
                return Promise.resolve();
            }
            // Get column header with the item id.
            return new Promise((resolve, reject) => {
                require([amdmodule], function(Module) {
                    Promise.resolve(new Module(player, itemsdata, cmid, courseid, null,
                        completionpercentage, null, grademax, videotype, null,
                        end - start, start, end, theAnnotation.prop, cm).getCompletionData(theAnnotation, userid))
                    .then(resolve)
                    .catch(reject);
                }, reject);
            });
        };

        ReportBase.registerCompletionDetailHandler({
            tabledata,
            openCompletion,
            stringComponent: 'mod_interactivevideo',
            canedit: access.canedit == 1,
            getInteractionMeta: (itemId) => {
                const annotation = itemsdata.find((item) => item.id == itemId);
                return {
                    maxXp: annotation?.xp ?? 0,
                };
            },
            saveXpOverride: (ctx, newXp, reportview = '') => {
                return $.ajax({
                    url: M.cfg.wwwroot + '/mod/interactivevideo/ajax.php',
                    method: 'POST',
                    dataType: 'json',
                    data: {
                        action: 'override_completion_xp',
                        sesskey: M.cfg.sesskey,
                        contextid: M.cfg.contextid,
                        id: ctx.completionid,
                        itemid: ctx.itemId,
                        userid: ctx.userid,
                        xp: newXp,
                        courseid: courseid,
                        reportview: reportview,
                    },
                }).then((res) => (typeof res === 'string' ? JSON.parse(res) : res))
                    .catch((jqXHR) => {
                        if (jqXHR.responseJSON && jqXHR.responseJSON.error) {
                            return jqXHR.responseJSON;
                        }
                        if (jqXHR.responseText) {
                            try {
                                return JSON.parse(jqXHR.responseText);
                            } catch (e) {
                                // Fall through.
                            }
                        }
                        throw jqXHR;
                    });
            },
            patchReportViewForXp: (type, detail, newXp, maxXp) => {
                const module = relContentTypeAmd[type];
                const Mod = module?.constructor;
                if (Mod?.patchReportViewForXp) {
                    return Mod.patchReportViewForXp(detail, newXp, maxXp);
                }
                return Base.patchReportViewForXp(detail, newXp, maxXp);
            },
        });
    }).fail(async() => {
        // An HTTP error, a timeout or a dropped connection: there is no table to wait for.
        $('#background-loading').hide();
        Notification.addNotification({
            message: escapeHtml(M.util.get_string('reportnotloaded', 'mod_interactivevideo')),
            type: 'error',
        });
    });
};


export {
    init
};