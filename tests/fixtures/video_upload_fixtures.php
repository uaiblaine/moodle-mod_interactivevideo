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

namespace mod_interactivevideo\tests\fixtures;

use mod_interactivevideo\local\video\rule_set;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\local\video\upload_store;

/**
 * Builders the video upload tests share: sessions in a given state, with or without a part file, and rule modes.
 *
 * Sessions are started through upload_session::start(), the same call mod_interactivevideo_start_upload makes,
 * so a fixture row has every column a real one has.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait video_upload_fixtures {
    /**
     * Start a session for a user in a course.
     *
     * @param \stdClass $user The uploader.
     * @param \stdClass $course The course.
     * @param int $filesize The announced size.
     * @param string $fingerprint The browser's digest.
     * @return \stdClass The session, with its lease token.
     */
    protected function start_session(\stdClass $user, \stdClass $course, int $filesize, string $fingerprint = 'f00d'): \stdClass {
        [$row] = upload_session::start(
            (int) $user->id,
            \context_course::instance($course->id),
            'lesson.mp4',
            $filesize,
            $fingerprint
        );
        return $row;
    }

    /**
     * A session whose bytes are all on the server: the part file written and the state as the last chunk leaves it.
     *
     * @param \stdClass $user The uploader.
     * @param \stdClass $course The course.
     * @param string $bytes The file.
     * @param string $state The state to leave it in.
     * @return \stdClass The session.
     */
    protected function received_session(
        \stdClass $user,
        \stdClass $course,
        string $bytes,
        string $state = upload_session::STATE_RECEIVED
    ): \stdClass {
        global $DB;
        $row = $this->start_session($user, $course, strlen($bytes), sha1($bytes));
        file_put_contents(upload_store::writable_part_path((int) $row->id), $bytes);
        $DB->update_record(upload_session::TABLE, (object) [
            'id' => $row->id,
            'receivedbytes' => strlen($bytes),
            'state' => $state,
        ]);
        return upload_session::get((int) $row->id);
    }

    /**
     * Put a session's last activity in the past.
     *
     * @param int $uploadid The session.
     * @param int $secondsago How long ago.
     * @return void
     */
    protected function age_session(int $uploadid, int $secondsago): void {
        global $DB;
        $DB->set_field(upload_session::TABLE, 'timemodified', time() - $secondsago, ['id' => $uploadid]);
    }

    /**
     * Let a session's lease run out.
     *
     * @param int $uploadid The session.
     * @return void
     */
    protected function expire_lease(int $uploadid): void {
        global $DB;
        $DB->set_field(upload_session::TABLE, 'leaseexpires', time() - 1, ['id' => $uploadid]);
    }

    /**
     * Save the default rule set with one rule in the given mode, the others off.
     *
     * @param string $rule The rule.
     * @param string $mode Its mode.
     * @return void
     */
    protected static function set_rule_mode(string $rule, string $mode): void {
        $values = rule_set::defaults()->to_array();
        $values['modes'][$rule] = $mode;
        rule_set::from_array($values)->save();
    }
}
