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

use mod_interactivevideo\local\coursestaff;

/**
 * The fixture of a staff refusal: a teacher whose own enrolment lapsed, in a course whose guest access has no password.
 *
 * The role survives the suspension, so has_capability() answers yes; core's course entry (require_login(),
 * validate_context(), can_access_course(..., true)) admits the teacher as a temporary guest. Both convenient facts are
 * asserted before a door is tried, and the control reactivates the enrolment in a fresh session.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait lapsed_staff_fixtures {
    /**
     * Open the course's guest method, with no password.
     *
     * @param \stdClass $course The course.
     * @return void
     */
    protected function open_guest_access(\stdClass $course): void {
        global $DB;
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        $DB->set_field('enrol', 'password', '', ['id' => $instance->id]);
        enrol_get_plugin('guest')->update_status($instance, ENROL_INSTANCE_ENABLED);
    }

    /**
     * Set a user's manual enrolment in a course, through core's own write.
     *
     * @param \stdClass $user The user.
     * @param \stdClass $course The course.
     * @param int $status ENROL_USER_SUSPENDED or ENROL_USER_ACTIVE.
     * @return void
     */
    protected function set_enrolment(\stdClass $user, \stdClass $course, int $status): void {
        global $DB;
        $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($manual, (int) $user->id, $status);
    }

    /**
     * An editing teacher of a guest-open course, suspended there and logged in, with the convenient facts asserted.
     *
     * @param \stdClass $course The course.
     * @param string $capability The capability the door asks.
     * @param \context|null $context Where the door asks it; the course's context when null.
     * @return \stdClass The teacher.
     */
    protected function lapsed_teacher(\stdClass $course, string $capability, ?\context $context = null): \stdClass {
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->open_guest_access($course);
        $this->set_enrolment($teacher, $course, ENROL_USER_SUSPENDED);
        $this->setUser($teacher);
        $coursecontext = \context_course::instance($course->id);

        $this->assertFalse(is_enrolled($coursecontext, null, '', true), 'the enrolment grants no access');
        $this->assertTrue(has_capability($capability, $context ?? $coursecontext), 'the role, and the capability, survive');
        $this->assertTrue(can_access_course($course, null, '', true), 'core lets them in as a temporary guest');
        $this->assertFalse(coursestaff::enters($course), 'but not as staff');
        return $teacher;
    }

    /**
     * Reactivate the teacher's enrolment and log them in again, so the control starts from a fresh session.
     *
     * @param \stdClass $teacher The teacher.
     * @param \stdClass $course The course.
     * @return void
     */
    protected function reactivate(\stdClass $teacher, \stdClass $course): void {
        $this->set_enrolment($teacher, $course, ENROL_USER_ACTIVE);
        $this->setUser(null);
        $this->setUser($teacher);
    }

    /**
     * Run a call and say how it ended.
     *
     * @param callable $call The call.
     * @return string The error code of the exception it threw, or 'allowed'.
     */
    protected function answer(callable $call): string {
        try {
            $call();
            return 'allowed';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }
}
