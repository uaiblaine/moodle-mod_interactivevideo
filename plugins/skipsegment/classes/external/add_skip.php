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

namespace ivplugin_skipsegment\external;

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_api;
use core_external\external_value;

/**
 * Class add_skip
 *
 * @package    ivplugin_skipsegment
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class add_skip extends external_api {
    /**
     * The interaction columns this endpoint lets its caller choose.
     *
     * Everything else is either written from the resolved course module or left to the column
     * default. insert_record() accepts every real column of interactivevideo_items, so without a
     * list the payload could set xp, completiontracking, contentid, char1-3 and text1-3 as well —
     * on a row that decides another activity's grade and renders in its player.
     *
     * timestamp is where the skip starts and title is where it ends; the completion filter in
     * custom_completion.php compares interactions against that pair, so both are numbers.
     */
    private const CALLER_COLUMNS = ['timestamp', 'title', 'intg1', 'intg2'];

    /**
     * The keys of the advanced settings blob, with the defaults base_form gives them.
     *
     * The column is a JSON string the editor reads back, so it is normalised here rather than
     * stored as sent: the same ten keys the interaction form writes, each an integer.
     */
    private const ADVANCED_KEYS = [
        'deletebeforecomplete' => 0,
        'deleteaftercomplete' => 0,
        'autolaunch' => 1,
        'visiblebeforecompleted' => 1,
        'visibleaftercompleted' => 1,
        'clickablebeforecompleted' => 1,
        'clickableaftercompleted' => 1,
        'replaybehavior' => 1,
        'advdismissible' => 1,
        'advskippable' => 1,
    ];

    /**
     * Describes the parameters for ivplugin_skipsegment_add_skip
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'skipdata' => new external_value(PARAM_TEXT, 'The data of the skip segment'),
            'contextid' => new external_value(PARAM_INT, 'Deprecated and ignored; kept for callers that still send it'),
        ]);
    }

    /**
     * Implementation of web service ivplugin_skipsegment_add_skip
     *
     * The capability used to be checked against the contextid parameter and the row then inserted
     * from the separate skipdata blob, which carries its own annotationid — the column that alone
     * decides which activity owns an interaction. Any editing teacher could therefore name their own
     * module as the context and plant a row, of any content type and with any completion tracking
     * and xp, into any interactive video on the site.
     *
     * Authority here comes from the one value that names the object being written: the annotationid
     * inside skipdata, which is the interactivevideo instance id rather than a course module id. The
     * course module is resolved from it and every field that decides where the row lands, and what
     * it is, is written from that resolution instead of from the payload.
     *
     * @param string $skipdata The data of the skip segment
     * @param int $contextid Ignored. Authorisation is derived from the interaction being written.
     * @return array
     */
    public static function execute($skipdata, $contextid) {
        global $DB, $CFG;
        // Parameter validation.
        $params = self::validate_parameters(self::execute_parameters(), [
            'skipdata' => $skipdata,
            'contextid' => $contextid,
        ]);

        require_login();

        // The interactivevideo_util class lives in locallib.php and is not autoloaded.
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        $submitted = json_decode($params['skipdata'], true);
        if (!is_array($submitted)) {
            throw new \invalid_parameter_exception('skipdata must decode to an object');
        }

        [$cm, $context] = \interactivevideo_util::resolve_instance_context((int) ($submitted['annotationid'] ?? 0));
        self::validate_context($context);
        \mod_interactivevideo\local\coursestaff::require_staff($context, 'mod/interactivevideo:edit');

        /* Written from the resolved course module, never from the payload. type is forced as well:
           this is the skip segment endpoint, and a row claiming another content type would be
           rendered by that type's handler in the victim's player. hascompletion goes with it —
           skipsegment declares hascompletion false in get_property(), and a row that claims
           otherwise joins the activity's completion denominator and moves every learner's grade. */
        $data = [
            'annotationid' => (int) $cm->instance,
            'cmid' => (int) $cm->id,
            'courseid' => (int) $cm->course,
            'contextid' => (int) $context->id,
            'type' => 'skipsegment',
            'hascompletion' => 0,
            'xp' => 0,
            // Skip before and after completion, as the interaction form stores a box nobody changed; the editor
            // timeline no longer sends these two.
            'intg1' => 1,
            'intg2' => 1,
        ];
        foreach (self::CALLER_COLUMNS as $column) {
            if (isset($submitted[$column])) {
                // The intg columns are integers: a fraction would be a database error on PostgreSQL.
                $data[$column] = str_starts_with($column, 'intg') ? (int) $submitted[$column] : (float) $submitted[$column];
            }
        }
        $data['advanced'] = self::normalise_advanced($submitted['advanced'] ?? null);

        // Read against the resolved course, so a caller cannot pull another course's defaults.
        $defaults = $DB->get_record(
            'interactivevideo_defaults',
            ['courseid' => $data['courseid'], 'type' => 'skipsegment'],
            'advanced',
            IGNORE_MISSING
        );
        if ($defaults) {
            $data['advanced'] = $defaults->advanced;
        }
        $data['contextid'] = $context->id;
        $data['cmid'] = $cm->id;
        $data['courseid'] = $cm->course;
        $data['annotationid'] = $cm->instance;
        $data['type'] = 'skipsegment';
        $data['timecreated'] = time();
        $data['timemodified'] = $data['timecreated'];
        $data['id'] = $DB->insert_record('interactivevideo_items', (object)$data);

        \interactivevideo_util::invalidate_items_cache($data['annotationid']);

        \mod_interactivevideo\event\interaction_created::create([
            'objectid' => $data['id'],
            'context' => $context,
        ])->trigger();

        return [
            'data' => json_encode($data),
        ];
    }

    /**
     * Rebuild the advanced settings blob from the keys the interaction form writes.
     *
     * The column is stored as JSON and read back by the editor, so a payload that put a nested
     * structure, or a key the editor never writes, there would survive every round trip. Only the
     * ten known keys are kept, each cast to an integer.
     *
     * @param mixed $advanced The advanced value as it arrived, expected to be a JSON string.
     * @return string The normalised JSON.
     */
    private static function normalise_advanced($advanced): string {
        $decoded = is_string($advanced) ? json_decode($advanced, true) : null;
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $normalised = [];
        foreach (self::ADVANCED_KEYS as $key => $default) {
            /* Null is what the client sends for a checkbox it is leaving alone, and casting that to
               an integer would turn every such box off. The default is what the form would have
               used for a box nobody touched. */
            $normalised[$key] = isset($decoded[$key]) ? (int) $decoded[$key] : $default;
        }
        return json_encode($normalised);
    }

    /**
     * Describe the return structure for ivplugin_contentbank_getitem
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'data' => new external_value(PARAM_TEXT, 'The data of the skip segment'),
        ]);
    }
}
