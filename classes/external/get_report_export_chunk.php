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
 * Class implementing WS mod_interactivevideo_get_report_export_chunk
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
use mod_interactivevideo\local\report_export;

/**
 * One chunk of a report export that the browser tab builds itself.
 *
 * Above reportexportsyncmax learners the report's export is bound to the tab that asked for it: the tab
 * calls this service for one chunk after another, keyed by the last user id it received, writes the CSV
 * or XLSX in the browser and downloads it. Nothing is stored on the server, and a closed tab leaves
 * nothing behind. The rows are {@see report_export::chunk()}'s: the same columns, formatting and formula
 * escape as the file report_export.php streams, so the tab writes every cell verbatim.
 *
 * Nothing in it writes: no event, no session, no table. So it is declared readonlysession, and it also
 * closes the session itself once it has authorised the caller, because the declaration only takes
 * effect on a site with $CFG->enable_read_only_sessions: a teacher waiting on a 200,000-learner export
 * keeps working in their other tabs either way.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_report_export_chunk extends external_api {
    /**
     * Describes the parameters for mod_interactivevideo_get_report_export_chunk
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'The interactivevideo instance id, not the course module id'),
            'groupid' => new external_value(PARAM_INT, 'The group, 0 for all participants', VALUE_DEFAULT, 0),
            'cursor' => new external_value(
                PARAM_INT,
                'The last user id of the previous chunk, 0 for the first chunk',
                VALUE_DEFAULT,
                0
            ),
            'chunksize' => new external_value(
                PARAM_INT,
                'Rows in the chunk, 1 or more; more than ' . report_export::CHUNK_SIZE . ' is cut to that',
                VALUE_DEFAULT,
                report_export::CHUNK_SIZE
            ),
        ]);
    }

    /**
     * Read one chunk of the export.
     *
     * @param int $instanceid The interactivevideo instance id.
     * @param int $groupid The group, 0 for all participants.
     * @param int $cursor The last user id of the previous chunk, 0 for the first chunk.
     * @param int $chunksize Rows in the chunk.
     * @return array
     * @throws \invalid_parameter_exception On a chunk size below 1 or a negative cursor.
     * @throws \required_capability_exception Without mod/interactivevideo:viewreport.
     * @throws \moodle_exception When the group is not one the caller may read here.
     */
    public static function execute($instanceid, $groupid = 0, $cursor = 0, $chunksize = report_export::CHUNK_SIZE) {
        global $CFG;

        $params = self::validate_parameters(self::execute_parameters(), [
            'instanceid' => $instanceid,
            'groupid' => $groupid,
            'cursor' => $cursor,
            'chunksize' => $chunksize,
        ]);
        // A limit of 0 is no limit to get_records_sql(): the whole population in one response.
        if ($params['chunksize'] < 1) {
            throw new \invalid_parameter_exception('chunksize must be 1 or more');
        }
        if ($params['cursor'] < 0) {
            throw new \invalid_parameter_exception('cursor must not be negative');
        }

        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        // The activity decides the context; the group is only a request until the helper resolves it.
        [$cm, $context] = \interactivevideo_util::resolve_instance_context($params['instanceid']);
        self::validate_context($context);
        require_capability('mod/interactivevideo:viewreport', $context);
        $groupid = \interactivevideo_util::resolve_report_group($cm, $context, $params['groupid']);

        /* Everything that reads the session is above. Releasing it here is what keeps the teacher's other
           tabs and pages from queueing behind each chunk on a site without read-only sessions; it also means
           this call must never be batched with a writer in one core/ajax request. */
        \core\session\manager::write_close();

        $export = new report_export($cm, $context, $groupid);
        return $export->chunk($params['cursor'], min($params['chunksize'], report_export::CHUNK_SIZE));
    }

    /**
     * Describes the return value for mod_interactivevideo_get_report_export_chunk
     *
     * Every string is PARAM_RAW: the cells are file content, never HTML, and the cleaning PARAM_TEXT
     * applies would refuse a whole chunk over one learner whose name holds a "<".
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'columns' => new external_multiple_structure(
                new external_value(PARAM_RAW, 'A column header, escaped against formulas'),
                'The header row on the first chunk, empty on the others'
            ),
            'filename' => new external_value(PARAM_RAW, 'The file name without its extension on the first chunk, else empty'),
            'total' => new external_value(PARAM_INT, 'The learners in the export, counted on the first chunk, else 0'),
            'rows' => new external_multiple_structure(
                new external_multiple_structure(
                    new external_value(PARAM_RAW, 'A cell, in the order of the columns, escaped against formulas')
                ),
                'One list of cells per learner, in user id order'
            ),
            'nextcursor' => new external_value(PARAM_INT, 'The cursor for the next chunk: the last user id in this one'),
            'done' => new external_value(PARAM_BOOL, 'Whether this is the last chunk'),
        ]);
    }
}
