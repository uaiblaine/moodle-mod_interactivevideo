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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_interactivevideo\local\video\upload_session;

/**
 * The caller's own video uploads in a course that are not finished, for the "incomplete upload" banner.
 *
 * docs/video-upload-pipeline.md, 4.4: the form shows each with its received bytes, when it was last active and
 * when it will be discarded, and a file selected again resumes it through mod_interactivevideo_start_upload.
 * The active states are listed (created, uploading, received, processing), newest activity first. With
 * includeready, so are the ready sessions whose draft still holds the video: the "ready" notification sends the
 * uploader back to the form, which must offer what it promised; once an activity is saved with it, lib.php
 * deletes the draft and the session drops out. Each entry carries its fingerprint, so the page can refuse
 * another file before it starts anything; the caller's own digest of their own file. It writes nothing.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class list_incomplete_uploads extends upload_service {
    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'The course'),
            'includeready' => new external_value(
                PARAM_BOOL,
                'Also list the ready sessions whose draft still holds the video',
                VALUE_DEFAULT,
                false
            ),
        ]);
    }

    /**
     * List them.
     *
     * @param int $courseid The course.
     * @param bool $includeready Whether to list the unused ready sessions too.
     * @return array The sessions.
     * @throws \moodle_exception guestsarenotallowed for the guest user.
     * @throws \require_login_exception When the caller may not enter the course.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance in the course.
     */
    public static function execute($courseid, $includeready = false): array {
        global $DB, $USER;
        $params = self::validate_parameters(
            self::execute_parameters(),
            ['courseid' => $courseid, 'includeready' => $includeready]
        );
        $context = self::authorise_course($params['courseid']);

        $states = upload_session::ACTIVE_STATES;
        if ($params['includeready']) {
            $states[] = upload_session::STATE_READY;
        }
        [$insql, $sqlparams] = $DB->get_in_or_equal($states, SQL_PARAMS_NAMED);
        $sqlparams += ['userid' => (int) $USER->id, 'courseid' => (int) $context->instanceid];
        $rows = $DB->get_records_select(
            upload_session::TABLE,
            "userid = :userid AND courseid = :courseid AND state $insql",
            $sqlparams,
            'timemodified DESC, id DESC'
        );
        $uploads = [];
        foreach ($rows as $row) {
            $draft = video_upload_structures::draft_values($row);
            if ($row->state === upload_session::STATE_READY && $draft['draftitemid'] === 0) {
                continue;
            }
            $uploads[] = video_upload_structures::session_values($row)
                + $draft
                + ['fingerprint' => (string) $row->fingerprint];
        }
        return ['uploads' => $uploads];
    }

    /**
     * Describe the answer.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'uploads' => new external_multiple_structure(
                new external_single_structure(
                    video_upload_structures::session_fields()
                    + video_upload_structures::draft_fields()
                    + ['fingerprint' => new external_value(PARAM_ALPHANUM, 'The digest the browser computed of the file')]
                ),
                'The sessions not finished, newest activity first'
            ),
        ]);
    }
}
