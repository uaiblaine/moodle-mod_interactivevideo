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

use mod_interactivevideo\local\coursestaff;

/**
 * What a video source asks this plugin before it plays or edits the video of an activity.
 *
 * A provider never reads {interactivevideo}: it hands over a course module id, and gets the video the activity stores
 * after the current user has been admitted to the activity. There is no URL parameter, so a URL from a request is
 * never the one a provider decides on.
 *
 * Both methods answer with the same object: cmid, instanceid, courseid (integers), context (the module's), source
 * ('url', or the activity's other source), type and videourl. An activity that plays an uploaded file answers
 * html5video and an empty videourl, whatever its row still holds from an earlier source.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity {
    /**
     * Require that the current user may play an activity, and answer what it plays.
     *
     * The guest account is admitted wherever it may watch the activity: a caller that mints anything of value for the
     * answer asks isguestuser() itself. The type and URL are what the activity's author stored.
     *
     * @param int $cmid The course module id of an interactive video.
     * @return \stdClass
     * @throws \require_login_exception When there is no such interactive video, or the user may not enter it.
     * @throws \required_capability_exception Without mod/interactivevideo:view there.
     */
    public static function require_playback(int $cmid): \stdClass {
        [$cm, $context] = self::enter($cmid);
        return self::answer($cm, $context);
    }

    /**
     * Require that the current user may edit an activity as staff, and answer what it plays.
     *
     * @param int $cmid The course module id of an interactive video.
     * @return \stdClass
     * @throws \require_login_exception When there is no such interactive video, or the user may not enter it as staff.
     * @throws \required_capability_exception Without mod/interactivevideo:view or mod/interactivevideo:edit there.
     */
    public static function require_edit(int $cmid): \stdClass {
        [$cm, $context] = self::enter($cmid);
        coursestaff::require_staff($context, 'mod/interactivevideo:edit');
        return self::answer($cm, $context);
    }

    /**
     * Enter the activity as the current user.
     *
     * @param int $cmid The course module id.
     * @return array The course module record and its context.
     */
    private static function enter(int $cmid): array {
        $cm = $cmid > 0 ? get_coursemodule_from_id('interactivevideo', $cmid) : false;
        if (!$cm) {
            // An id of nothing, or of another kind of activity, is refused as an activity the user may not enter is.
            throw new \require_login_exception('Activity is not available');
        }
        require_login(get_course((int) $cm->course), false, $cm, false, true);
        $context = \context_module::instance((int) $cm->id);
        require_capability('mod/interactivevideo:view', $context);
        return [$cm, $context];
    }

    /**
     * What the activity plays, from its stored row.
     *
     * @param \stdClass $cm The course module record.
     * @param \context_module $context Its context.
     * @return \stdClass
     */
    private static function answer(\stdClass $cm, \context_module $context): \stdClass {
        global $DB;
        $instance = $DB->get_record('interactivevideo', ['id' => $cm->instance], 'id, source, type, videourl', MUST_EXIST);
        $isurl = $instance->source === 'url';
        return (object) [
            'cmid' => (int) $cm->id,
            'instanceid' => (int) $instance->id,
            'courseid' => (int) $cm->course,
            'context' => $context,
            'source' => (string) $instance->source,
            'type' => $isurl ? (string) $instance->type : 'html5video',
            'videourl' => $isurl ? (string) $instance->videourl : '',
        ];
    }
}
