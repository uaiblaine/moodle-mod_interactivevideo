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
use mod_interactivevideo\local\video\upload_settings;

/**
 * Start a resumable video upload, or resume the caller's active one for the same file.
 *
 * Which session is resumed and when a lease is granted is {@see upload_session::start()}'s rule; a caller
 * refused a live lease takes the session over with mod_interactivevideo_take_over_upload once it has
 * expired (docs/video-upload-pipeline.md, 4.1). The size is refused above videomaxbytes. The browser says
 * whether it converted the file; that only fills the report's origin column, since a request can claim
 * anything.
 *
 * The page also says which form the panel is in, the course module being edited or the section a new activity is
 * being added to; with the language in use they are recorded on the session for the notification's language and
 * link (upload_session::origin()), a course module only when it is in this course. A caller that sends neither, as
 * clients before 2026112003 do, leaves them unknown and the notification links to the course.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class start_upload extends upload_service {
    /** @var int The longest fingerprint accepted. */
    const MAX_FINGERPRINT = 128;

    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'The course the video is uploaded in'),
            'filename' => new external_value(PARAM_RAW, 'The file name; cleaned as a file name, not refused for its characters'),
            'filesize' => new external_value(PARAM_INT, 'The size of the file, in bytes'),
            'fingerprint' => new external_value(
                PARAM_ALPHANUM,
                'A digest of the file the browser computes (name, size, last modification, first and last megabyte)'
            ),
            'converted' => new external_value(
                PARAM_BOOL,
                'Whether the browser converted the file to the standard before the upload; recorded for the report only',
                VALUE_DEFAULT,
                false
            ),
            'cmid' => new external_value(
                PARAM_INT,
                'The course module whose form the panel is in (an interactive video being edited, or the flexbook whose '
                    . 'editor opened it); 0 for none. Kept only when it is in the course; used for the notification\'s link',
                VALUE_DEFAULT,
                0
            ),
            'section' => new external_value(
                PARAM_INT,
                'The section number a new activity is being added to; -1 for none. Used for the notification\'s link',
                VALUE_DEFAULT,
                -1
            ),
        ]);
    }

    /**
     * Start or resume.
     *
     * @param int $courseid The course.
     * @param string $filename The file name.
     * @param int $filesize The size in bytes.
     * @param string $fingerprint The browser's digest.
     * @param bool $converted Whether the browser says it converted the file: the report's origin, never a decision.
     * @param int $cmid The course module whose form the panel is in; 0 for none.
     * @param int $section The section number a new activity is being added to; -1 for none.
     * @return array The session, the writer's fields and whether it was resumed.
     * @throws \invalid_parameter_exception For an empty name, a size of 0 or less, or a malformed fingerprint.
     * @throws \moodle_exception uploadtoolarge above videomaxbytes, guestsarenotallowed, uploadbusy, or uploadtoomany
     *     when a new session would exceed the user's cap of active ones.
     * @throws \require_login_exception When the caller may not enter the course.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance in the course.
     */
    public static function execute(
        $courseid,
        $filename,
        $filesize,
        $fingerprint,
        $converted = false,
        $cmid = 0,
        $section = -1
    ): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'filename' => $filename,
            'filesize' => $filesize,
            'fingerprint' => $fingerprint,
            'converted' => $converted,
            'cmid' => $cmid,
            'section' => $section,
        ]);
        $context = self::authorise_course($params['courseid']);

        $filename = clean_param($params['filename'], PARAM_FILE);
        if ($filename === '' || \core_text::strlen($filename) > 255) {
            throw new \invalid_parameter_exception('filename must be a file name of 1 to 255 characters');
        }
        if ($params['filesize'] <= 0) {
            throw new \invalid_parameter_exception('filesize must be more than 0');
        }
        $fingerprint = strtolower($params['fingerprint']);
        if ($fingerprint === '' || strlen($fingerprint) > self::MAX_FINGERPRINT) {
            throw new \invalid_parameter_exception('fingerprint must be 1 to ' . self::MAX_FINGERPRINT . ' characters');
        }
        $maxbytes = upload_settings::max_bytes();
        if ($params['filesize'] > $maxbytes) {
            throw new \moodle_exception('uploadtoolarge', 'mod_interactivevideo', '', display_size($maxbytes));
        }

        [$row, $created, $granted] = upload_session::start(
            (int) $USER->id,
            $context,
            $filename,
            (int) $params['filesize'],
            $fingerprint,
            (bool) $params['converted'],
            upload_session::origin($context, (int) $params['cmid'], (int) $params['section'])
        );
        if ($created) {
            \mod_interactivevideo\event\video_upload_started::create([
                'objectid' => (int) $row->id,
                'context' => $context,
            ])->trigger();
        } else if ($granted) {
            \mod_interactivevideo\event\video_upload_lease_taken::create([
                'objectid' => (int) $row->id,
                'context' => $context,
                'other' => ['reason' => 'resume'],
            ])->trigger();
        }

        return video_upload_structures::session_values($row, $granted ? (string) $row->leasetoken : '')
            + video_upload_structures::writer_values($row, $granted)
            + ['resumed' => !$created];
    }

    /**
     * Describe the answer.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(
            video_upload_structures::session_fields()
            + video_upload_structures::writer_fields()
            + ['resumed' => new external_value(PARAM_BOOL, 'Whether an existing session was returned')]
        );
    }
}
