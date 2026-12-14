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

namespace mod_interactivevideo\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_interactivevideo\local\watch\recorder;

/**
 * One beat of a viewing session: the ranges the player played since its last beat, credited by the server.
 *
 * The session names everything: its viewer, course module and video, all recorded by the server when it opened the
 * session. The caller sends only the key and the ranges; what is credited is decided by
 * {@see recorder::beat()}, within real elapsed time and the video's length from Bunny's model.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class watch_beat extends external_api {
    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'session' => new external_value(PARAM_ALPHANUM, 'The viewing session\'s key, from the playback answer'),
            'ranges' => new external_multiple_structure(
                new external_single_structure([
                    'start' => new external_value(PARAM_FLOAT, 'Start of a range played, in seconds of the video'),
                    'end' => new external_value(PARAM_FLOAT, 'Its end, in seconds of the video'),
                ]),
                'The ranges played since the last beat, in the order played',
                VALUE_DEFAULT,
                []
            ),
        ]);
    }

    /**
     * Credit a beat.
     *
     * @param string $session The session key.
     * @param array $ranges The ranges claimed.
     * @return array credited and dropped seconds of this beat, and the percentage the server measured so far.
     * @throws \moodle_exception watchsessionnotfound (also for another user's session), watchsessionexpired,
     *     watchvideochanged.
     * @throws \require_login_exception When the caller may no longer enter the activity.
     * @throws \required_capability_exception Without mod/interactivevideo:view.
     */
    public static function execute($session, $ranges = []): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['session' => $session, 'ranges' => $ranges]);
        $row = recorder::require_own_session($params['session'], (int) $USER->id);
        self::validate_context(\context_module::instance((int) $row->cmid, MUST_EXIST));
        return recorder::beat($row, $params['ranges'], (int) $USER->id);
    }

    /**
     * Describe the answer.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'credited' => new external_value(PARAM_FLOAT, 'Seconds of this beat the server credited'),
            'dropped' => new external_value(PARAM_FLOAT, 'Seconds of this beat beyond the server\'s cap, not credited'),
            'watched' => new external_value(PARAM_INT, 'The percentage of the activity\'s video the server has measured'),
        ]);
    }
}
