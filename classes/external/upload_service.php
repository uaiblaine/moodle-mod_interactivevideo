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
use mod_interactivevideo\local\coursestaff;
use mod_interactivevideo\local\video\upload_session;

/**
 * The authorisation every video upload service shares.
 *
 * The course a video is uploaded in is the authority, since a new activity has no module yet: its context is
 * validated (require_login() without a redirect), the caller must enter it as staff, not as a temporary guest, and
 * mod/interactivevideo:addinstance is required there. A
 * service that names a session refuses any caller but the session's owner first, as if the session did not
 * exist, then takes the course from the session's own row, never from the caller. Guests are refused
 * before anything: one guest account stands for every guest, so nothing it uploads could be told apart.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class upload_service extends external_api {
    /**
     * Authorise the caller in a course they name, for a session that does not exist yet.
     *
     * @param int $courseid The course.
     * @return \context_course
     * @throws \moodle_exception guestsarenotallowed for the guest user.
     * @throws \require_login_exception When the caller may not enter the course, or not as staff.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance in the course.
     */
    protected static function authorise_course(int $courseid): \context_course {
        self::refuse_guests();
        $context = \context_course::instance($courseid);
        self::validate_context($context);
        coursestaff::require_staff($context, 'mod/interactivevideo:addinstance');
        return $context;
    }

    /**
     * Authorise the caller on one of their own sessions, against the course the session recorded.
     *
     * @param int $uploadid The session id.
     * @return array The session row and its course context.
     * @throws \moodle_exception guestsarenotallowed, or uploadnotfound for a missing session or another user's.
     * @throws \require_login_exception When the caller may not enter the session's course, or not as staff.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance there.
     */
    protected static function authorise_session(int $uploadid): array {
        global $USER;
        self::refuse_guests();
        // Another user's session answers as a missing one, before anything about its course is checked, so
        // neither the answer nor the course's own refusal tells which ids exist.
        $row = upload_session::get($uploadid);
        if (!$row || (int) $row->userid !== (int) $USER->id) {
            throw new \moodle_exception('uploadnotfound', 'mod_interactivevideo');
        }
        $context = \context_course::instance((int) $row->courseid);
        self::validate_context($context);
        coursestaff::require_staff($context, 'mod/interactivevideo:addinstance');
        return [$row, $context];
    }

    /**
     * Refuse the guest user.
     *
     * @return void
     * @throws \moodle_exception guestsarenotallowed.
     */
    private static function refuse_guests(): void {
        if (isguestuser()) {
            throw new \moodle_exception('guestsarenotallowed', 'error');
        }
    }
}
