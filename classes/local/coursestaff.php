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
 * The plugin's one staff rule: a staff capability counts only for a reader who enters the course as staff.
 *
 * Every door that decides on a staff capability (:edit, :manage, :viewreport, :editreport, :addinstance) asks
 * {@see self::require_staff()} or {@see self::is_staff()}, never has_capability() alone; tests/every_staff_door_test
 * holds every call site of the plugin and its subplugins to that.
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

    /**
     * Whether the current user acts as staff in a context: holds one of the capabilities there and, when the
     * context is in a course, enters that course as staff ({@see self::enters()}).
     *
     * A context above every course (a category, the system) has no enrolment that could lapse, so there the
     * capability alone decides. For the UI flags of a page whose door already let the reader in; a door asks
     * {@see self::require_staff()}.
     *
     * @param \context $context The context the decision is about.
     * @param string|array $capability A capability, or a list of which any one is enough.
     * @return bool
     */
    public static function is_staff(\context $context, string|array $capability): bool {
        if (!has_any_capability((array) $capability, $context)) {
            return false;
        }
        $coursecontext = $context->get_course_context(false);
        return !$coursecontext || self::enters(get_course((int) $coursecontext->instanceid));
    }

    /**
     * Require that the current user acts as staff in a context: the capability, then the active way into the course.
     *
     * The capability is asked first, so a reader without it gets the refusal every door gave before; the course
     * half then refuses the holder whose own enrolment lapsed, whom require_login() and validate_context() let in
     * as a temporary guest where a guest method needs no password. The caller has entered the context already
     * (require_login(), validate_context()); this decides only what is left.
     *
     * @param \context $context The context the decision is about.
     * @param string|array $capability A capability, or a list of which any one is enough.
     * @return void
     * @throws \required_capability_exception Without the capability (the first one named, for a list).
     * @throws \require_login_exception When the context is in a course the reader does not enter as staff.
     */
    public static function require_staff(\context $context, string|array $capability): void {
        $capabilities = (array) $capability;
        if (!has_any_capability($capabilities, $context)) {
            throw new \required_capability_exception($context, reset($capabilities), 'nopermissions', '');
        }
        $coursecontext = $context->get_course_context(false);
        if ($coursecontext && !self::enters(get_course((int) $coursecontext->instanceid))) {
            throw new \require_login_exception('Course is not available to this user');
        }
    }

    /**
     * Enter a context that no stored object names, and require staff there: the door of an authoring request made
     * before its activity exists, or that reads no row of it.
     *
     * A module context enters its activity (of any type: the editors are shared with mod_flexbook), a course
     * context its course, both without a redirect; a category context is entered by the capability plus the category's
     * visibility to the reader (a category role cannot lapse, but a category can be hidden). Every other level is
     * refused.
     *
     * @param \context $context The context the request names.
     * @param string $capability The staff capability the request asks there.
     * @return void
     * @throws \moodle_exception invalidcontext for a level no authoring request names.
     * @throws \require_login_exception When the reader may not enter the course or activity, or not as staff, or may not
     *     see the category.
     * @throws \required_capability_exception Without the capability.
     */
    public static function require_entry_as_staff(\context $context, string $capability): void {
        if ($context->contextlevel == CONTEXT_MODULE) {
            $cm = get_coursemodule_from_id('', $context->instanceid, 0, false, MUST_EXIST);
            require_login($cm->course, false, $cm, false, true);
        } else if ($context->contextlevel == CONTEXT_COURSE) {
            require_login(get_course((int) $context->instanceid), false, null, false, true);
        } else if ($context->contextlevel != CONTEXT_COURSECAT) {
            throw new \moodle_exception('invalidcontext');
        }
        self::require_staff($context, $capability);
        // After the capability, so a reader without it gets one refusal for a hidden category and a visible one.
        // Null when the category is hidden from this reader (moodle/category:viewhiddencategories) or gone.
        if (
            $context->contextlevel == CONTEXT_COURSECAT
            && !\core_course_category::get((int) $context->instanceid, IGNORE_MISSING)
        ) {
            throw new \require_login_exception('Category is not available to this user');
        }
    }
}
