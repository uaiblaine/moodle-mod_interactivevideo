<?php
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
 * Class implementing WS mod_interactivevideo_get_report_page
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_interactivevideo\local\report_module;
use mod_interactivevideo\local\report_page;

/**
 * One page of an activity's report, for the report table in server-side mode.
 *
 * The report page switches its table to DataTables' server-side processing when the population is
 * above reportmaxlearners (docs/report-paging.md, decision P1), and this service answers each draw with
 * DataTables' own fields: draw, recordsTotal, recordsFiltered and the page's rows. A row has the shape
 * of get_report_data_by_group()'s rows, so the report's cell renderers and report_picture.js draw it
 * unchanged, with two differences a web service imposes and the report's JavaScript undoes: the report
 * and identity fields, whose names depend on the site's settings, come as a list of name and value under
 * fields, and an outcome row's levels come as a list rather than as an object keyed by outcome id.
 *
 * Email is null unless the viewer may read it ({@see \mod_interactivevideo\local\report_rows::email_shown()}),
 * as in the client-side table, whose rows omit it. Names and email come as stored, as that table has them:
 * the page escapes them where it renders them (report_picture.js), and the cleaning PARAM_TEXT applies to a
 * return value would refuse the whole response over one learner whose name holds a "<".
 *
 * Nothing in it writes: no event, no session, no table. So it is declared readonlysession, and a site
 * with read replicas can serve it from one.
 *
 * mod_flexbook's report pages through its own service, mod_flexbook_get_report_page, which authorises
 * against its own activity and capability and then answers through {@see self::respond()} with its own
 * {@see report_module}; the parameters ({@see self::parameters()}) and the returns are this class's.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_report_page extends external_api {
    /** @var array Row fields every row carries, outside the settings-dependent list under fields. */
    const FIXED_FIELDS = [
        'id', 'fullname', 'firstname', 'lastname', 'firstnamephonetic', 'lastnamephonetic', 'middlename',
        'alternatename', 'imagealt', 'email', 'pictureurl', 'picturedefault', 'initials', 'picturename',
        'timecompleted', 'timecreated', 'completionpercentage', 'completeditems', 'xp', 'completiondetails',
        'completionid', 'customfields', 'outcomes',
    ];

    /**
     * Describes the parameters for mod_interactivevideo_get_report_page
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return self::parameters('The interactivevideo instance id, not the course module id');
    }

    /**
     * The parameters of a report page service, whichever module's it is.
     *
     * @param string $iddescription What the module's cmid parameter holds: its ids differ (report_module).
     * @return external_function_parameters
     */
    public static function parameters(string $iddescription): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, $iddescription),
            'groupid' => new external_value(PARAM_INT, 'The group, 0 for all participants', VALUE_DEFAULT, 0),
            'draw' => new external_value(PARAM_INT, 'The DataTables draw counter, sent back unchanged', VALUE_DEFAULT, 0),
            'start' => new external_value(PARAM_INT, 'The offset of the first row, 0 or more', VALUE_DEFAULT, 0),
            'length' => new external_value(
                PARAM_INT,
                'Rows on the page, 1 to ' . report_page::MAX_LENGTH . '; more is cut to that, and -1 (all) is refused',
                VALUE_DEFAULT,
                25
            ),
            'ordercolumn' => new external_value(
                PARAM_ALPHANUMEXT,
                'A sort name of the server\'s allowlist; any other gives the default order',
                VALUE_DEFAULT,
                ''
            ),
            'orderdir' => new external_value(PARAM_ALPHA, 'asc or desc', VALUE_DEFAULT, 'asc'),
            'search' => new external_value(
                PARAM_RAW_TRIMMED,
                'Searched in first name, last name, full name and, for a viewer who may read it, email; bound, never interpolated',
                VALUE_DEFAULT,
                ''
            ),
            'filters' => new external_multiple_structure(
                new external_single_structure([
                    'name' => new external_value(PARAM_ALPHANUMEXT, 'The filter: a fixed name or a report field'),
                    'values' => new external_multiple_structure(
                        new external_value(PARAM_RAW_TRIMMED, 'A ticked box, a selected option or a search term'),
                        'The values',
                        VALUE_DEFAULT,
                        []
                    ),
                    'exact' => new external_value(
                        PARAM_BOOL,
                        'Whether the values are options to match exactly',
                        VALUE_DEFAULT,
                        false
                    ),
                    'from' => new external_value(PARAM_INT, 'The first second of a date range, 0 for none', VALUE_DEFAULT, 0),
                    'to' => new external_value(PARAM_INT, 'The last second of a date range, 0 for none', VALUE_DEFAULT, 0),
                ]),
                'The filter region\'s and the column headers\' filters',
                VALUE_DEFAULT,
                []
            ),
            'withaggregates' => new external_value(PARAM_BOOL, 'Whether to add the footer\'s figures', VALUE_DEFAULT, false),
            'withoptions' => new external_value(PARAM_BOOL, 'Whether to add the select filters\' options', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Read one page of the report.
     *
     * @param int $cmid The interactivevideo instance id.
     * @param int $groupid The group, 0 for all participants.
     * @param int $draw The DataTables draw counter.
     * @param int $start The offset of the first row.
     * @param int $length Rows on the page.
     * @param string $ordercolumn The sort name.
     * @param string $orderdir asc or desc.
     * @param string $search The global search.
     * @param array $filters The filters.
     * @param bool $withaggregates Whether to add the footer's figures.
     * @param bool $withoptions Whether to add the select filters' options.
     * @return array
     * @throws \invalid_parameter_exception On a length below 1, a negative start, or a value too long.
     * @throws \required_capability_exception Without mod/interactivevideo:viewreport.
     * @throws \moodle_exception When the group is not one the caller may read here.
     */
    public static function execute(
        $cmid,
        $groupid = 0,
        $draw = 0,
        $start = 0,
        $length = 25,
        $ordercolumn = '',
        $orderdir = 'asc',
        $search = '',
        $filters = [],
        $withaggregates = false,
        $withoptions = false
    ) {
        global $CFG;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'groupid' => $groupid,
            'draw' => $draw,
            'start' => $start,
            'length' => $length,
            'ordercolumn' => $ordercolumn,
            'orderdir' => $orderdir,
            'search' => $search,
            'filters' => $filters,
            'withaggregates' => $withaggregates,
            'withoptions' => $withoptions,
        ]);
        self::require_window($params);

        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        // The activity decides the context; the group is only a request until the helper resolves it.
        [$cm, $context] = \interactivevideo_util::resolve_instance_context($params['cmid']);
        self::validate_context($context);
        \mod_interactivevideo\local\coursestaff::require_staff($context, 'mod/interactivevideo:viewreport');
        $groupid = \interactivevideo_util::resolve_report_group($cm, $context, $params['groupid']);

        return self::respond($cm, $context, $groupid, $params, report_module::interactivevideo());
    }

    /**
     * Refuse a page window this service never serves.
     *
     * @param array $params The validated parameters.
     * @return void
     * @throws \invalid_parameter_exception On a length below 1 or a negative start.
     */
    public static function require_window(array $params): void {
        // All (-1) would be the whole population in one response, which is what this service replaces.
        if ($params['length'] < 1) {
            throw new \invalid_parameter_exception('length must be between 1 and ' . report_page::MAX_LENGTH);
        }
        if ($params['start'] < 0) {
            throw new \invalid_parameter_exception('start must not be negative');
        }
    }

    /**
     * Answer one draw for an activity whose viewer and group the caller has already authorised.
     *
     * @param \stdClass|\cm_info $cm The course module of the activity.
     * @param \context_module $context Its module context, validated by the caller.
     * @param int $groupid The group, resolved by the caller through resolve_report_group().
     * @param array $params The validated parameters, as {@see self::parameters()} describes them.
     * @param report_module $module The module whose report this is.
     * @return array The answer, as {@see self::execute_returns()} describes it.
     * @throws \invalid_parameter_exception When the search or a filter value is too long.
     */
    public static function respond($cm, \context_module $context, int $groupid, array $params, report_module $module): array {
        $page = new report_page($cm, $context, $groupid, $params['search'], $params['filters'], null, $module);
        $rows = $page->rows(
            $params['start'],
            min($params['length'], report_page::MAX_LENGTH),
            $params['ordercolumn'],
            $params['orderdir']
        );
        $extra = array_diff($page->row_fields(), self::FIXED_FIELDS);

        $result = [
            'draw' => $params['draw'],
            'recordsTotal' => $page->total(),
            'recordsFiltered' => $page->filtered(),
            'data' => array_map(fn($row) => self::export_row($row, $extra), $rows),
        ];
        if ($params['withaggregates']) {
            $result['aggregates'] = $page->aggregates();
        }
        if ($params['withoptions']) {
            $result['filteroptions'] = $page->filter_options();
        }
        return $result;
    }

    /**
     * A shaped row, cut to the returns' allowlist.
     *
     * @param \stdClass $row A row from {@see report_page::rows()}.
     * @param array $extra The settings-dependent field names to send under fields.
     * @return array
     */
    protected static function export_row(\stdClass $row, array $extra): array {
        $nullable = fn($value) => $value === null ? null : (string) $value;
        $nullableint = fn($value) => $value === null ? null : (int) $value;

        $out = [
            'id' => (int) $row->id,
            'fullname' => (string) $row->fullname,
            'firstname' => (string) $row->firstname,
            'lastname' => (string) $row->lastname,
            'firstnamephonetic' => $nullable($row->firstnamephonetic ?? null),
            'lastnamephonetic' => $nullable($row->lastnamephonetic ?? null),
            'middlename' => $nullable($row->middlename ?? null),
            'alternatename' => $nullable($row->alternatename ?? null),
            'imagealt' => $nullable($row->imagealt ?? null),
            'email' => $nullable($row->email ?? null),
            'timecompleted' => $nullableint($row->timecompleted),
            'timecreated' => $nullableint($row->timecreated),
            'completionpercentage' => $nullableint($row->completionpercentage),
            'completeditems' => $nullable($row->completeditems),
            'xp' => $nullable($row->xp),
            'completiondetails' => $nullable($row->completiondetails),
            'completionid' => $nullableint($row->completionid),
            'customfields' => array_map(fn($field) => [
                'shortname' => (string) $field['shortname'],
                'type' => (string) $field['type'],
                'value' => (string) $field['value'],
                'formatted' => (string) $field['formatted'],
            ], $row->customfields),
            'fields' => [],
        ];
        foreach (['pictureurl', 'initials', 'picturename'] as $picture) {
            if (isset($row->$picture)) {
                $out[$picture] = (string) $row->$picture;
            }
        }
        if (!empty($row->picturedefault)) {
            $out['picturedefault'] = true;
        }
        foreach ($extra as $name) {
            if (property_exists($row, $name)) {
                $out['fields'][] = ['name' => $name, 'value' => $nullable($row->$name)];
            }
        }
        if (isset($row->outcomes)) {
            $levels = [];
            foreach ((array) $row->outcomes['levels'] as $outcomeid => $level) {
                $levels[] = ['outcomeid' => (int) $outcomeid, 'level' => (int) $level];
            }
            $out['outcomes'] = [
                'rated' => (int) $row->outcomes['rated'],
                'total' => (int) $row->outcomes['total'],
                'levels' => $levels,
            ];
        }
        return $out;
    }

    /**
     * One row's structure.
     *
     * @return external_single_structure
     */
    protected static function row_structure(): external_single_structure {
        $text = fn($description) => new external_value(PARAM_RAW, $description, VALUE_REQUIRED, null, NULL_ALLOWED);
        $int = fn($description) => new external_value(PARAM_INT, $description, VALUE_REQUIRED, null, NULL_ALLOWED);

        return new external_single_structure([
            'id' => new external_value(PARAM_INT, 'The user id'),
            'fullname' => new external_value(PARAM_RAW, 'The full name, as stored names make it'),
            'firstname' => new external_value(PARAM_RAW, 'The first name'),
            'lastname' => new external_value(PARAM_RAW, 'The last name'),
            'firstnamephonetic' => $text('The phonetic first name'),
            'lastnamephonetic' => $text('The phonetic last name'),
            'middlename' => $text('The middle name'),
            'alternatename' => $text('The alternate name'),
            'imagealt' => $text('The picture description'),
            'email' => $text('The email address, null unless it is a report field or an identity field the viewer may see'),
            // Raw: the URL is the server's own, and PARAM_URL refuses some hosts a development site runs on.
            'pictureurl' => new external_value(PARAM_RAW, 'The picture image, when core draws one', VALUE_OPTIONAL),
            'picturedefault' => new external_value(PARAM_BOOL, 'Whether that image is the default one', VALUE_OPTIONAL),
            'initials' => new external_value(PARAM_RAW, 'The initials drawn instead of an image', VALUE_OPTIONAL),
            'picturename' => new external_value(PARAM_RAW, 'The name beside the picture, when not fullname', VALUE_OPTIONAL),
            'timecompleted' => $int('When the learner completed the activity, null without progress'),
            'timecreated' => $int('When the learner started, null without progress'),
            'completionpercentage' => $int('The completion percentage, null without progress'),
            'completeditems' => $text('The completed interactions, JSON'),
            'xp' => $text('The XP earned, as stored'),
            'completiondetails' => $text('The interactions\' details, JSON'),
            'completionid' => $int('The completion record id, null without progress'),
            'customfields' => new external_multiple_structure(new external_single_structure([
                'shortname' => new external_value(PARAM_RAW, 'The profile field short name'),
                'type' => new external_value(PARAM_ALPHANUMEXT, 'The profile field type'),
                'value' => new external_value(PARAM_RAW, 'The stored value'),
                'formatted' => new external_value(PARAM_RAW, 'The value as the field displays it'),
            ]), 'Custom profile fields among the report fields that the learner has filled in'),
            'fields' => new external_multiple_structure(new external_single_structure([
                'name' => new external_value(PARAM_ALPHANUMEXT, 'A report or identity field'),
                'value' => $text('Its value'),
            ]), 'The report and identity fields, whose names depend on the site\'s settings'),
            'outcomes' => new external_single_structure([
                'rated' => new external_value(PARAM_INT, 'How many outcomes the learner is rated on'),
                'total' => new external_value(PARAM_INT, 'How many outcomes the activity has'),
                'levels' => new external_multiple_structure(new external_single_structure([
                    'outcomeid' => new external_value(PARAM_INT, 'The outcome id'),
                    'level' => new external_value(PARAM_INT, 'The scale level'),
                ]), 'The ratings'),
            ], 'The outcome column, when the activity has outcomes', VALUE_OPTIONAL),
        ]);
    }

    /**
     * Describe the return structure for mod_interactivevideo_get_report_page
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        $figure = fn($description) => new external_value(PARAM_FLOAT, $description);

        return new external_single_structure([
            'draw' => new external_value(PARAM_INT, 'The draw counter sent'),
            'recordsTotal' => new external_value(PARAM_INT, 'The learners of the population'),
            'recordsFiltered' => new external_value(PARAM_INT, 'The learners the search and filters leave'),
            'data' => new external_multiple_structure(self::row_structure(), 'The page\'s rows'),
            'aggregates' => new external_single_structure([
                'learners' => new external_value(PARAM_INT, 'The learners the search and filters leave'),
                'started' => new external_value(PARAM_INT, 'How many of them have started'),
                'completed' => new external_value(PARAM_INT, 'How many of them have completed'),
                'avgpercentage' => $figure('The average completion percentage'),
                'minpercentage' => $figure('The lowest completion percentage'),
                'maxpercentage' => $figure('The highest completion percentage'),
                'avgxp' => $figure('The average XP'),
                'minxp' => $figure('The lowest XP'),
                'maxxp' => $figure('The highest XP'),
                'outcomesrated' => new external_value(PARAM_INT, 'How many are rated on an outcome', VALUE_OPTIONAL),
                'outcomes' => new external_multiple_structure(new external_single_structure([
                    'outcomeid' => new external_value(PARAM_INT, 'The outcome id'),
                    'levels' => new external_multiple_structure(new external_single_structure([
                        'level' => new external_value(PARAM_INT, 'The scale level'),
                        'learners' => new external_value(PARAM_INT, 'How many learners are rated at it'),
                    ]), 'The levels anyone is rated at'),
                ]), 'How the learners spread across each outcome\'s scale', VALUE_OPTIONAL),
            ], 'The footer\'s figures over the filtered learners, when asked for', VALUE_OPTIONAL),
            'filteroptions' => new external_multiple_structure(new external_single_structure([
                'name' => new external_value(PARAM_ALPHANUMEXT, 'The profile field, as profile_field_<shortname>'),
                'type' => new external_value(PARAM_ALPHANUMEXT, 'Its type'),
                'values' => new external_multiple_structure(
                    new external_value(PARAM_RAW, 'An option'),
                    'The options of a menu or checkbox field'
                ),
                'capped' => new external_value(PARAM_BOOL, 'Whether there were too many options to offer'),
            ]), 'The custom profile fields among the report fields, when asked for', VALUE_OPTIONAL),
        ]);
    }
}
