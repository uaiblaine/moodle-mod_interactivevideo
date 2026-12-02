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
 * Class implementing WS mod_interactivevideo_check_video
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
use mod_interactivevideo\local\video\evaluator;
use mod_interactivevideo\local\video\ffprobe_status;
use mod_interactivevideo\local\video\measurement;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_settings;

/**
 * The verdict of the uploaded-video rules on what the browser measured, before the first byte is uploaded.
 *
 * The upload happens on the activity's edit page, where a new activity has no course module yet, so the
 * course is the authority: its context is validated and mod/interactivevideo:addinstance required there,
 * and the bypass is mod/interactivevideo:bypassvideorules in the same context. The measurements are the
 * caller's and are never trusted beyond this answer: the verdict that counts is computed again from the
 * server's own ffprobe run after the upload.
 *
 * It writes nothing, session included, so it is declared readonlysession and emits no event.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_video extends external_api {
    /** @var int Largest side accepted, in pixels; far above any real video. */
    const MAX_SIDE = 65535;

    /**
     * Describes the parameters for mod_interactivevideo_check_video
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'The course the video is uploaded in'),
            'container' => new external_value(PARAM_ALPHANUMEXT, 'Container: mp4, mov, matroska or another name'),
            'videocodec' => new external_value(PARAM_ALPHANUMEXT, 'Video codec: h264, hevc, vp8, vp9, av1 or another name'),
            'profile' => new external_value(PARAM_TEXT, 'Video codec profile, such as High', VALUE_DEFAULT, ''),
            'level' => new external_value(PARAM_FLOAT, 'Video codec level, such as 3.1; 0 when unknown', VALUE_DEFAULT, 0),
            'bitdepth' => new external_value(PARAM_INT, 'Bits per sample; 0 when unknown', VALUE_DEFAULT, 0),
            'chroma' => new external_value(PARAM_TEXT, 'Chroma subsampling, such as 4:2:0', VALUE_DEFAULT, ''),
            'codedwidth' => new external_value(PARAM_INT, 'Width of the stored frame'),
            'codedheight' => new external_value(PARAM_INT, 'Height of the stored frame'),
            'displaywidth' => new external_value(PARAM_INT, 'Width as displayed, after rotation and pixel aspect'),
            'displayheight' => new external_value(PARAM_INT, 'Height as displayed, after rotation and pixel aspect'),
            'rotation' => new external_value(PARAM_INT, 'Clockwise rotation in degrees', VALUE_DEFAULT, 0),
            'fps' => new external_value(PARAM_FLOAT, 'Average frames per second'),
            'duration' => new external_value(PARAM_FLOAT, 'Duration in seconds'),
            'size' => new external_value(PARAM_INT, 'File size in bytes'),
            'audiocodec' => new external_value(
                PARAM_ALPHANUMEXT,
                'Audio codec: aac-lc, aac-he, aac-hev2, aac, mp3, opus or another name; empty without audio',
                VALUE_DEFAULT,
                ''
            ),
            'audiochannels' => new external_value(PARAM_INT, 'Audio channels; 0 without audio', VALUE_DEFAULT, 0),
            'audiobitrate' => new external_value(PARAM_INT, 'Audio bitrate in bits per second; 0 when unknown', VALUE_DEFAULT, 0),
            'indexfirst' => new external_value(
                PARAM_INT,
                'Whether the MP4 index comes before the media data: 1 yes, 0 no, -1 unknown',
                VALUE_DEFAULT,
                -1
            ),
        ]);
    }

    /**
     * Judge a measured video against the rules in force.
     *
     * @param int $courseid The course.
     * @param string $container Container.
     * @param string $videocodec Video codec.
     * @param string $profile Video codec profile.
     * @param float $level Video codec level.
     * @param int $bitdepth Bits per sample.
     * @param string $chroma Chroma subsampling.
     * @param int $codedwidth Stored width.
     * @param int $codedheight Stored height.
     * @param int $displaywidth Displayed width.
     * @param int $displayheight Displayed height.
     * @param int $rotation Clockwise rotation.
     * @param float $fps Frames per second.
     * @param float $duration Seconds.
     * @param int $size Bytes.
     * @param string $audiocodec Audio codec.
     * @param int $audiochannels Audio channels.
     * @param int $audiobitrate Audio bitrate.
     * @param int $indexfirst 1, 0 or -1.
     * @return array The verdict, as {@see self::execute_returns()} describes it.
     * @throws \invalid_parameter_exception When a number is negative or out of range.
     * @throws \moodle_exception guestsarenotallowed for the guest user.
     * @throws \require_login_exception When the caller may not enter the course, or not as staff.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance in the course.
     */
    public static function execute(
        $courseid,
        $container,
        $videocodec,
        $profile,
        $level,
        $bitdepth,
        $chroma,
        $codedwidth,
        $codedheight,
        $displaywidth,
        $displayheight,
        $rotation,
        $fps,
        $duration,
        $size,
        $audiocodec = '',
        $audiochannels = 0,
        $audiobitrate = 0,
        $indexfirst = -1
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'container' => $container,
            'videocodec' => $videocodec,
            'profile' => $profile,
            'level' => $level,
            'bitdepth' => $bitdepth,
            'chroma' => $chroma,
            'codedwidth' => $codedwidth,
            'codedheight' => $codedheight,
            'displaywidth' => $displaywidth,
            'displayheight' => $displayheight,
            'rotation' => $rotation,
            'fps' => $fps,
            'duration' => $duration,
            'size' => $size,
            'audiocodec' => $audiocodec,
            'audiochannels' => $audiochannels,
            'audiobitrate' => $audiobitrate,
            'indexfirst' => $indexfirst,
        ]);

        // One guest account stands for every guest, so nothing it uploads could be told apart.
        if (isguestuser()) {
            throw new \moodle_exception('guestsarenotallowed', 'error');
        }
        // The course decides the context; validate_context() runs require_login() on it without a redirect. That
        // admits a teacher whose own enrolment lapsed as a temporary guest where the guest method has no password, so
        // the course is entered as staff, as the other upload services ask it.
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        if (!\mod_interactivevideo\local\coursestaff::enters(get_course((int) $params['courseid']))) {
            throw new \require_login_exception('Course is not available to this user');
        }
        require_capability('mod/interactivevideo:addinstance', $context);

        self::require_bounds($params);
        $params['indexfirst'] = $params['indexfirst'] < 0 ? null : (bool) $params['indexfirst'];
        unset($params['courseid']);

        $verdict = evaluator::evaluate(measurement::from_array($params), rule_set::load(), upload_settings::max_bytes());
        // From the record alone, as the view reads it: a web request never runs "ffprobe -version" here.
        if (!ffprobe_status::site_has_ffprobe_recorded()) {
            // No node of the site can measure the upload, and the browser's word alone never blocks. Advisory either way:
            // the finalisation decides again from the same record.
            $verdict = $verdict->informative();
        }
        $canbypass = has_capability('mod/interactivevideo:bypassvideorules', $context);
        $acktext = $verdict->needs_acknowledgement($canbypass) ? upload_settings::ack_message() : '';

        return video_upload_structures::verdict_values($verdict, $context, $canbypass, $acktext);
    }

    /**
     * Refuse numbers no measurer reports.
     *
     * @param array $params The validated parameters.
     * @return void
     * @throws \invalid_parameter_exception On a negative or impossible value.
     */
    private static function require_bounds(array $params): void {
        foreach (['codedwidth', 'codedheight', 'displaywidth', 'displayheight'] as $side) {
            if ($params[$side] < 0 || $params[$side] > self::MAX_SIDE) {
                throw new \invalid_parameter_exception($side . ' must be between 0 and ' . self::MAX_SIDE);
            }
        }
        foreach (['level', 'bitdepth', 'fps', 'duration', 'size', 'audiochannels', 'audiobitrate'] as $field) {
            if ($params[$field] < 0 || !is_finite((float) $params[$field])) {
                throw new \invalid_parameter_exception($field . ' must not be negative');
            }
        }
    }

    /**
     * Describe the verdict.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(video_upload_structures::verdict_fields());
    }
}
