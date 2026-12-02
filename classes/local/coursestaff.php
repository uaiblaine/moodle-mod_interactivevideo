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
 * Whether the current user enters a course as staff: the half of a staff decision that is not the capability.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class coursestaff {
    /**
     * Whether the current user has an active way into the course: it is visible to them, and they view it without an
     * enrolment (moodle/course:view: a manager, an administrator) or hold an active enrolment in it.
     *
     * A course role outlives a suspended or ended enrolment, so the capability a staff decision asks stays true for a
     * teacher whose own enrolment has lapsed; this is the fact that refuses them. Not can_access_course() in any form:
     * for a user without an active enrolment it grants temporary guest access through try_guestaccess() wherever a
     * guest method has no password, and the role the enrolment left behind then answers the capability. The caller
     * asks the capability itself. {@see \mod_flexbook\local\coursestaff::enters()} is the twin's copy.
     *
     * @param \stdClass $course The course record, with its visible field.
     * @return bool
     */
    public static function enters(\stdClass $course): bool {
        $context = \context_course::instance((int) $course->id);
        if (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context)) {
            return false;
        }
        return is_viewing($context) || is_enrolled($context, null, '', true);
    }
}
