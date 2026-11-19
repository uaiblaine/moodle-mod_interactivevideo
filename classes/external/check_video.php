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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_interactivevideo\local\video\evaluator;
use mod_interactivevideo\local\video\measurement;
use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_settings;

/**
 * The verdict of the uploaded-video rules on what the browser measured, before the first byte is uploaded.
 *
 * docs/video-upload-pipeline.md, 3.3. The upload happens on the activity's edit page, where a new
 * activity has no course module yet, so the course is the authority: its context is validated and
 * mod/interactivevideo:addinstance required there, and the bypass is mod/interactivevideo:bypassvideorules
 * in the same context. The measurements are the caller's and are never trusted beyond this answer: the
 * verdict that counts is computed again from the server's own ffprobe run after the upload.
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
     * @throws \require_login_exception When the caller may not enter the course.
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
        // The course decides the context; validate_context() runs require_login() on it without a redirect.
        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('mod/interactivevideo:addinstance', $context);

        self::require_bounds($params);
        $params['indexfirst'] = $params['indexfirst'] < 0 ? null : (bool) $params['indexfirst'];
        unset($params['courseid']);

        $verdict = evaluator::evaluate(measurement::from_array($params), rule_set::load(), upload_settings::max_bytes());
        $canbypass = has_capability('mod/interactivevideo:bypassvideorules', $context);
        $acktext = $verdict->needs_acknowledgement($canbypass) ? upload_settings::ack_message() : '';

        return [
            'outcome' => $verdict->outcome,
            'reason' => $verdict->reason,
            'rules' => array_map(fn(array $result): array => [
                'rule' => $result['rule'],
                'name' => rule_set::rule_label($result['rule']),
                'mode' => $result['mode'],
                'passed' => $result['passed'],
                'actual' => $result['actual'],
                'expected' => $result['expected'],
            ], $verdict->rules),
            'rowindex' => $verdict->rowindex,
            'rowname' => format_string($verdict->rowname, true, ['context' => $context, 'escape' => false]),
            'estimatedbytes' => $verdict->estimatedbytes,
            'size' => $verdict->size,
            'maxbytes' => $verdict->maxbytes,
            'rulesrevision' => $verdict->rulesrevision,
            'canbypass' => $canbypass,
            'acktext' => format_string($acktext, true, ['context' => $context, 'escape' => false]),
        ];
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
        return new external_single_structure([
            'outcome' => new external_value(PARAM_ALPHA, 'pass, warn, block or reject'),
            'reason' => new external_value(PARAM_ALPHA, 'For a reject: toolarge or unreadable; empty otherwise'),
            'rules' => new external_multiple_structure(new external_single_structure([
                'rule' => new external_value(PARAM_ALPHA, 'The rule'),
                'name' => new external_value(PARAM_TEXT, 'Its name, in the user\'s language'),
                'mode' => new external_value(PARAM_ALPHA, 'off, informative or required'),
                'passed' => new external_value(PARAM_BOOL, 'Whether the video passes it'),
                'actual' => new external_value(PARAM_TEXT, 'The value read from the video'),
                'expected' => new external_value(PARAM_TEXT, 'The limit or the accepted values of the compared format'),
            ]), 'One result per rule, every rule listed, off ones included'),
            'rowindex' => new external_value(PARAM_INT, 'The accepted format compared with, -1 for none'),
            'rowname' => new external_value(PARAM_TEXT, 'Its name'),
            'estimatedbytes' => new external_value(PARAM_INT, 'The size at that format\'s bitrate ceiling, in bytes'),
            'size' => new external_value(PARAM_INT, 'The size of the video, in bytes'),
            'maxbytes' => new external_value(PARAM_INT, 'The size cap, in bytes'),
            'rulesrevision' => new external_value(PARAM_INT, 'The revision of the rules the verdict was computed under'),
            'canbypass' => new external_value(PARAM_BOOL, 'Whether the caller may go on past a block, with the acknowledgement'),
            'acktext' => new external_value(
                PARAM_TEXT,
                'The acknowledgement text when the caller may go on only after acknowledging; empty otherwise'
            ),
        ]);
    }
}
