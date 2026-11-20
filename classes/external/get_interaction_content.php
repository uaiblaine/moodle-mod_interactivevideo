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
 * Class implementing WS mod_interactivevideo_get_interaction_content
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Render one interaction's content, without holding the session write lock across the render.
 *
 * Replaces core_get_fragment on the player's path. That service is declared without 'readonlysession'
 * and does not pass through the plugin's ajax.php, so it would hold the user's session lock for the
 * whole render (an H5P deploy, a filter run) and serialise the player's other requests.
 *
 * The render is shared with the getcontent fragment callback, which stays registered because other
 * plugins may call it. The caller names only the interaction id and the editmode flag; the context that
 * authorises the render is derived from the row.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_interaction_content extends external_api {
    /**
     * Describes the parameters for mod_interactivevideo_get_interaction_content
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'id' => new external_value(PARAM_INT, 'The interactivevideo_items record id'),
            'editmode' => new external_value(
                PARAM_BOOL,
                'Whether the caller wants the draft file area; honoured only for someone who may edit here',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * Render one interaction's content.
     *
     * @param int $id The interactivevideo_items record id.
     * @param bool $editmode Whether the caller asked for the draft file area.
     * @return array The rendered content.
     */
    public static function execute($id, $editmode = false) {
        global $CFG, $PAGE;

        $params = self::validate_parameters(self::execute_parameters(), [
            'id' => $id,
            'editmode' => $editmode,
        ]);

        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

        /* The row decides which activity authorises the render, as in the fragment callback. Reading it
           before the capability check is safe: nothing is returned until the checks below pass. */
        [$item, , $context] = \interactivevideo_util::resolve_interaction_for_render($params['id']);
        self::validate_context($context);
        require_capability('mod/interactivevideo:view', $context);

        /* Everything above reads the session; nothing below writes it, so the lock is released before
           the slow render. A content type whose get_content() writes $SESSION loses that write silently
           (check_mutated_closed_session() reports it only with an active session, never under PHPUnit);
           none does today, and contenttype_h5p only builds an /h5p/embed.php URL, so H5P deployment
           happens in that separate request. write_close() also leaves the session inactive for the rest
           of the request, so restart_with_write_lock() cannot reopen it: never batch this call with a
           writer in one core/ajax request. */
        \core\session\manager::write_close();

        /* Unlike core's get_fragment, no $OUTPUT->header() and no JavaScript collection: the player only
           ever used the HTML (it awaited Fragment.loadFragment, which drops the second value), and
           start_collecting_javascript_requirements() can run only once per request and needs header().
           A js_call_amd() made by a content type is discarded with the request.

           Setting a URL avoids the debugging notice an unset $PAGE->url raises, as core's fragment
           service does; a caller that already set one keeps it. */
        if (!$PAGE->has_set_url()) {
            $PAGE->set_url('/');
        }

        return [
            'html' => \interactivevideo_util::render_interaction($item, $context, !empty($params['editmode'])),
        ];
    }

    /**
     * Describe the return structure for mod_interactivevideo_get_interaction_content
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'html' => new external_value(PARAM_RAW, 'The rendered interaction content'),
        ]);
    }
}
