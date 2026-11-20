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
use mod_interactivevideo\task\finalise_upload;
use mod_interactivevideo\local\video\verdict;

/**
 * The state of one of the caller's video uploads, and the server's verdict once there is one.
 *
 * The page polls it while the finalisation runs, and another tab or browser reads whether a live lease is
 * held elsewhere and when it was last renewed. The verdict is the session's own, recorded on its row when
 * the finalisation judged the server's measurements, not the shared interactivevideo_videoprobe row of its
 * content hash, which another upload of the same bytes may have replaced; canbypass is the caller's
 * capability now.
 *
 * While the finalisation is queued or running, it also returns the stage and percentage of its stored progress
 * ({@see \mod_interactivevideo\task\finalise_upload::progress()}), from the database, so any node answers the same.
 * It writes one thing, never the PHP session: lastpolled, at most every few seconds
 * ({@see upload_session::mark_polled()}), the fact the finalisation reads to decide whether someone is watching; the
 * first poll that returns the outcome (ready or rejected) is always written, which the confirm phase of the notice reads.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upload_status extends upload_service {
    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'uploadid' => new external_value(PARAM_INT, 'The upload session'),
            'lease' => new external_value(
                PARAM_ALPHANUM,
                'The caller\'s lease token, if it holds one, so its own lease is not reported as another writer\'s',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Read the session.
     *
     * @param int $uploadid The session id.
     * @param string $lease The caller's token.
     * @return array The session, its draft, the finalisation's progress, whether it has a verdict, and the verdict.
     * @throws \moodle_exception guestsarenotallowed, uploadnotfound (another user's session too).
     * @throws \require_login_exception When the caller may not enter the session's course.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance there.
     */
    public static function execute($uploadid, $lease = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), ['uploadid' => $uploadid, 'lease' => $lease]);
        [$row, $context] = self::authorise_session($params['uploadid']);
        upload_session::mark_polled($row);

        [$stage, $percent] = ['', -1];
        if (in_array($row->state, [upload_session::STATE_RECEIVED, upload_session::STATE_PROCESSING], true)) {
            [$stage, $percent] = finalise_upload::progress((int) $row->id);
        }
        $result = video_upload_structures::session_values($row, $params['lease'])
            + video_upload_structures::draft_values($row)
            + ['progressstage' => $stage, 'progresspercent' => $percent, 'hasverdict' => false];
        if ((string) $row->verdict !== '') {
            $verdict = new verdict((array) json_decode((string) $row->verdict, true));
            $canbypass = has_capability('mod/interactivevideo:bypassvideorules', $context);
            $acktext = $row->needsack ? upload_settings::ack_message() : '';
            $result['hasverdict'] = true;
            $result['verdict'] = video_upload_structures::verdict_values($verdict, $context, $canbypass, $acktext);
        }
        return $result;
    }

    /**
     * Describe the answer.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(video_upload_structures::session_fields()
            + video_upload_structures::draft_fields() + [
            'progressstage' => new external_value(
                PARAM_ALPHA,
                'While received or processing: queued, assembling (reading the file), checking or storing; empty otherwise'
            ),
            'progresspercent' => new external_value(
                PARAM_INT,
                'While assembling, the percentage of the file read (0 to 100); -1 otherwise'
            ),
            'hasverdict' => new external_value(PARAM_BOOL, 'Whether the server has measured and judged the video'),
            'verdict' => new external_single_structure(
                video_upload_structures::verdict_fields(),
                'The server\'s verdict, when there is one',
                VALUE_OPTIONAL
            ),
        ]);
    }
}
