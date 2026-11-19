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

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_interactivevideo\local\video\upload_session;

/**
 * Take over one of the caller's video uploads in this tab or browser, once the current lease has expired.
 *
 * docs/video-upload-pipeline.md, 4.3. A live lease is never taken: the writer that holds it is still sending,
 * and this call answers uploadleaseheld until it has been quiet for the lease's length. The old writer's next
 * chunk then gets a 409.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class take_over_upload extends upload_service {
    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'uploadid' => new external_value(PARAM_INT, 'The upload session'),
        ]);
    }

    /**
     * Take the lease.
     *
     * @param int $uploadid The session id.
     * @return array The session and the writer's fields, with the new token.
     * @throws \moodle_exception guestsarenotallowed, uploadnotfound (another user's session too), uploadnotwritable,
     *     uploadleaseheld or uploadbusy.
     * @throws \require_login_exception When the caller may not enter the session's course.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance there.
     */
    public static function execute($uploadid): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['uploadid' => $uploadid]);
        [$row, $context] = self::authorise_session($params['uploadid']);

        $row = upload_session::take_over((int) $row->id, (int) $USER->id);
        \mod_interactivevideo\event\video_upload_lease_taken::create([
            'objectid' => (int) $row->id,
            'context' => $context,
            'other' => ['reason' => 'takeover'],
        ])->trigger();

        return video_upload_structures::session_values($row, (string) $row->leasetoken)
            + video_upload_structures::writer_values($row, true);
    }

    /**
     * Describe the answer.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(
            video_upload_structures::session_fields() + video_upload_structures::writer_fields()
        );
    }
}
