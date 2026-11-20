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
 * docs/video-upload-pipeline.md, 4.1. The same file is the same fingerprint and size, by the same user in the
 * same course. A new session, or an existing one whose lease has expired, returns a lease token for the
 * caller; an existing one whose lease is live returns none, with leaseheld set, and the caller takes it over
 * with mod_interactivevideo_take_over_upload once it has expired. The size is refused above videomaxbytes. The
 * browser says whether it converted the file (P4); that is the report's origin column and nothing decides on it,
 * since a request can claim anything.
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
     * @return array The session, the writer's fields and whether it was resumed.
     * @throws \invalid_parameter_exception For an empty name, a size of 0 or less, or a malformed fingerprint.
     * @throws \moodle_exception uploadtoolarge above videomaxbytes, guestsarenotallowed, uploadbusy.
     * @throws \require_login_exception When the caller may not enter the course.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance in the course.
     */
    public static function execute($courseid, $filename, $filesize, $fingerprint, $converted = false): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'filename' => $filename,
            'filesize' => $filesize,
            'fingerprint' => $fingerprint,
            'converted' => $converted,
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
            (bool) $params['converted']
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
