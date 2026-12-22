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

namespace mod_interactivevideo\local\videosource;

/**
 * What a video source's own scripts and web services ask before they answer about an activity's video.
 *
 * A source passes a course module id. The current user is let into the activity, or refused with an exception, and the
 * source gets the video the activity stores. No method takes a URL, so a URL from a request is never the one decided on.
 *
 * require_playback(), require_edit() and require_poster() return an object with cmid, courseid, context (the module's),
 * type and videourl. An activity that plays an uploaded file has the type html5video and an empty videourl.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity {
    /**
     * Require that the current user may watch an activity.
     *
     * Guests are let in where the activity lets them watch.
     *
     * @param int $cmid The course module id.
     * @return \stdClass
     * @throws \require_login_exception When there is no such interactive video, or the user may not enter it.
     * @throws \required_capability_exception Without mod/interactivevideo:view.
     */
    public static function require_playback(int $cmid): \stdClass {
        $cm = self::find($cmid);
        require_login(get_course((int) $cm->course), false, $cm, false, true);
        $context = \context_module::instance((int) $cm->id);
        require_capability('mod/interactivevideo:view', $context);
        return self::answer($cm, $context);
    }

    /**
     * Require that the current user may edit an activity.
     *
     * @param int $cmid The course module id.
     * @return \stdClass
     * @throws \require_login_exception When there is no such interactive video, or the user may not enter it as staff.
     * @throws \required_capability_exception Without mod/interactivevideo:view or mod/interactivevideo:edit.
     */
    public static function require_edit(int $cmid): \stdClass {
        $activity = self::require_playback($cmid);
        require_capability('mod/interactivevideo:edit', $activity->context);
        self::require_active($activity->courseid);
        return $activity;
    }

    /**
     * Require that the current user may add an interactive video to a course, for the form of a new activity.
     *
     * @param int $courseid The course.
     * @return \context_course The course's context.
     * @throws \require_login_exception When there is no such course, or the user may not enter it as staff.
     * @throws \required_capability_exception Without moodle/course:manageactivities or mod/interactivevideo:addinstance.
     */
    public static function require_add(int $courseid): \context_course {
        $context = $courseid > 0 ? \context_course::instance($courseid, IGNORE_MISSING) : false;
        if (!$context) {
            throw new \require_login_exception('Course is not available');
        }
        require_login(get_course($courseid), false, null, false, true);
        require_capability('moodle/course:manageactivities', $context);
        require_capability('mod/interactivevideo:addinstance', $context);
        self::require_active($courseid);
        return $context;
    }

    /**
     * Require that the current user is shown an activity on the course page.
     *
     * This is for the script behind {@see activity_source::image_url()}, and for nothing but an image: a learner sees
     * the card of a restricted activity before they may open it.
     *
     * @param int $cmid The course module id.
     * @return \stdClass
     * @throws \require_login_exception When there is no such interactive video, or the user is not shown it.
     * @throws \required_capability_exception Without mod/interactivevideo:view.
     */
    public static function require_poster(int $cmid): \stdClass {
        $cm = self::find($cmid);
        $course = get_course((int) $cm->course);
        require_login($course, false, null, false, true);
        $cminfo = get_fast_modinfo($course)->get_cm((int) $cm->id);
        // The course page lists no activity of a section the user may not open.
        $shown = $cminfo->is_visible_on_course_page() && $cminfo->get_section_info()->uservisible;
        if (!$cminfo->uservisible && !$shown) {
            throw new \require_login_exception('Activity is not available');
        }
        $context = \context_module::instance((int) $cm->id);
        require_capability('mod/interactivevideo:view', $context);
        return self::answer($cm, $context);
    }

    /**
     * The course module of an interactive video.
     *
     * @param int $cmid The course module id.
     * @return \stdClass
     * @throws \require_login_exception When there is none, the same as for one the user may not enter.
     */
    private static function find(int $cmid): \stdClass {
        $cm = $cmid > 0 ? get_coursemodule_from_id('interactivevideo', $cmid) : false;
        if (!$cm) {
            throw new \require_login_exception('Activity is not available');
        }
        return $cm;
    }

    /**
     * Require that the current user is in the course as staff, not as a guest.
     *
     * A teacher whose enrolment ended keeps their role, and require_login() still lets them in where the course is open
     * to guests, so a capability alone would let them go on editing.
     *
     * @param int $courseid The course.
     * @return void
     * @throws \require_login_exception When they have neither an active enrolment nor moodle/course:view.
     */
    private static function require_active(int $courseid): void {
        $context = \context_course::instance($courseid);
        if (!is_viewing($context) && !is_enrolled($context, null, '', true)) {
            throw new \require_login_exception('Course is not available');
        }
    }

    /**
     * What an activity plays, from its row.
     *
     * @param \stdClass $cm The course module.
     * @param \context_module $context Its context.
     * @return \stdClass
     */
    private static function answer(\stdClass $cm, \context_module $context): \stdClass {
        global $DB;
        $instance = $DB->get_record('interactivevideo', ['id' => $cm->instance], 'id, source, type, videourl', MUST_EXIST);
        $isurl = $instance->source === 'url';
        return (object) [
            'cmid' => (int) $cm->id,
            'courseid' => (int) $cm->course,
            'context' => $context,
            'type' => $isurl ? (string) $instance->type : 'html5video',
            'videourl' => $isurl ? (string) $instance->videourl : '',
        ];
    }
}
