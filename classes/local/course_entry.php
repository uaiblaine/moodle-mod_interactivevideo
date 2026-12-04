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

namespace mod_interactivevideo\local;

/**
 * The gate of the actions that name a course instead of an activity.
 *
 * ajax.php logs in without a course, so an action keyed by a course (the course's interaction defaults,
 * the list of its interactive videos) has no require_login($course) in front of it, and a course
 * capability alone does not stand in for one: core keeps a role assignment when the enrolment that gave
 * it is suspended or ends, so has_capability() stays true in a course its holder may no longer enter.
 * The pages for the same rows (manage.php, behind require_course_login()) refuse that reader.
 *
 * Entry is core's own require_login() on the course, the call the pages make, so the two cannot drift
 * apart: it refuses an enrolment that is suspended or out of its dates, a hidden course its reader may
 * not see, and a session logged in as somebody else for another course. It admits whoever core admits:
 * an active enrolment, a holder of moodle/course:view (a manager of the category, enrolled or not),
 * and, in a course whose guest access needs no password, any logged-in user as a temporary guest, a
 * lapsed teacher included. The capability is then asked through the staff rule
 * ({@see coursestaff::require_staff()}), which refuses that temporary guest.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_entry {
    /**
     * Require that the current user may enter a course and holds a capability in it.
     *
     * Entry is asked first: a reader who may not enter gets core's require_login refusal whatever
     * their roles say. As on a page, this sets the course on $PAGE.
     *
     * @param int $courseid The course the action names.
     * @param string $capability The capability the action asks in that course.
     * @return \context_course The course's context.
     * @throws \dml_exception When no such course exists.
     * @throws \require_login_exception When the current user may not enter the course, or not as staff.
     * @throws \moodle_exception loginasonecourse when the session is logged in as somebody for another course.
     * @throws \required_capability_exception When they may enter it and lack the capability.
     */
    public static function require_capability(int $courseid, string $capability): \context_course {
        $course = get_course($courseid);
        $context = \context_course::instance((int) $course->id);
        // No redirect and no wantsurl: the caller is a background request, and a redirecting
        // require_login() memoises in $SESSION, which ajax.php has already closed.
        require_login($course, false, null, false, true);
        coursestaff::require_staff($context, $capability);

        return $context;
    }

    /**
     * The courses in which a user's enrolment is active and gives them a capability.
     *
     * Built from enrolments, not from role assignments: enrol_get_users_courses() with $onlyactive
     * leaves out a course whose enrolment is suspended, out of its dates or on a disabled method, and
     * a hidden course its user may not see. A reader who enters a course without an enrolment (a
     * category manager) is not listed, as before.
     *
     * @param int $userid The user.
     * @param string $capability The capability asked in each course.
     * @return array Course records (id, fullname, shortname among their fields), keyed by course id.
     */
    public static function active_courses_with(int $userid, string $capability): array {
        $courses = [];
        foreach (enrol_get_users_courses($userid, true) as $course) {
            if (has_capability($capability, \context_course::instance((int) $course->id), $userid)) {
                $courses[(int) $course->id] = $course;
            }
        }

        return $courses;
    }
}
