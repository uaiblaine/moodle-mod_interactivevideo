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
use mod_interactivevideo\local\video\upload_settings;
use mod_interactivevideo\local\video\verdict;

/**
 * Record the caller's acknowledgement of a ready upload outside the video standard.
 *
 * docs/video-upload-pipeline.md, 3.4. The acknowledgement binds to the server's verdict: the violations and
 * their modes are read from the verdict the finalisation recorded on the session's own row, never from the
 * caller, who sends nothing but the session id, nor from the shared interactivevideo_videoprobe row, which
 * another upload of the same bytes under other rules may have replaced; the text is the
 * site's acknowledgement text, formatted as it was shown. It is recorded in the course context, where the
 * upload was authorised. A block is acknowledged only by a holder of mod/interactivevideo:bypassvideorules
 * there now. Calling it again for the same video returns the row already recorded.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class acknowledge_upload extends upload_service {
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
     * Acknowledge.
     *
     * @param int $uploadid The session id.
     * @return array The acknowledgement: its id and the violations it recorded.
     * @throws \moodle_exception guestsarenotallowed, uploadnotfound (another user's session too), uploadbusy,
     *     uploadnotacknowledgeable when there is nothing to acknowledge.
     * @throws \require_login_exception When the caller may not enter the session's course.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance there, or for a block
     *     without mod/interactivevideo:bypassvideorules.
     */
    public static function execute($uploadid): array {
        global $DB, $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['uploadid' => $uploadid]);
        [$row, $context] = self::authorise_session($params['uploadid']);

        $lock = upload_session::lock((int) $row->id);
        if (!$lock) {
            throw new \moodle_exception('uploadbusy', 'mod_interactivevideo');
        }
        try {
            $row = upload_session::get((int) $row->id);
            if (!$row || $row->state !== upload_session::STATE_READY || (string) $row->contenthash === '') {
                throw new \moodle_exception('uploadnotacknowledgeable', 'mod_interactivevideo');
            }
            $conditions = ['userid' => (int) $USER->id, 'contextid' => $context->id, 'contenthash' => $row->contenthash];
            $existing = $DB->get_records('interactivevideo_videoack', $conditions, 'id DESC', '*', 0, 1);
            if (!$row->needsack && $existing) {
                return self::answer(reset($existing));
            }
            if (!$row->needsack || (string) $row->verdict === '') {
                throw new \moodle_exception('uploadnotacknowledgeable', 'mod_interactivevideo');
            }
            $verdict = new verdict((array) json_decode((string) $row->verdict, true));
            if ($verdict->outcome === verdict::BLOCK) {
                require_capability('mod/interactivevideo:bypassvideorules', $context);
            } else if ($verdict->outcome !== verdict::WARN) {
                throw new \moodle_exception('uploadnotacknowledgeable', 'mod_interactivevideo');
            }

            // One time for the acknowledgement and the session: the save guard accepts an acknowledgement recorded no
            // earlier than the session's last change (local\video\save_guard::check_hash()).
            $now = time();
            $ack = (object) ($conditions + [
                'violations' => json_encode($verdict->violations()),
                'acktext' => format_string(upload_settings::ack_message(), true, ['context' => $context, 'escape' => false]),
                'timecreated' => $now,
            ]);
            $ack->id = $DB->insert_record('interactivevideo_videoack', $ack);
            $row->needsack = 0;
            $row->timemodified = $now;
            $DB->update_record(upload_session::TABLE, $row);
        } finally {
            $lock->release();
        }

        \mod_interactivevideo\event\video_acknowledged::create([
            'objectid' => (int) $ack->id,
            'context' => $context,
            'other' => ['uploadid' => (int) $row->id],
        ])->trigger();
        return self::answer($ack);
    }

    /**
     * The answer for an acknowledgement row.
     *
     * @param \stdClass $ack The interactivevideo_videoack row.
     * @return array
     */
    private static function answer(\stdClass $ack): array {
        $violations = (array) json_decode((string) $ack->violations, true);
        return [
            'ackid' => (int) $ack->id,
            'violations' => array_map(fn(array $violation): array => [
                'rule' => (string) $violation['rule'],
                'mode' => (string) $violation['mode'],
            ], array_values($violations)),
        ];
    }

    /**
     * Describe the answer.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ackid' => new external_value(PARAM_INT, 'The acknowledgement recorded'),
            'violations' => new external_multiple_structure(new external_single_structure([
                'rule' => new external_value(PARAM_ALPHA, 'A rule the video fails'),
                'mode' => new external_value(PARAM_ALPHA, 'Its mode when the video was judged: informative or required'),
            ]), 'The violations recorded, as the server judged them'),
        ]);
    }
}
