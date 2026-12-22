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
use mod_interactivevideo\local\watch\recorder;

/**
 * What a video source asks this plugin before it plays or edits the video of an activity.
 *
 * A provider never reads {interactivevideo}: it hands over a course module id, and gets the video the activity stores
 * after the current user has been admitted to the activity. There is no URL parameter, so a URL from a request is
 * never the one a provider decides on.
 *
 * require_playback(), require_edit() and require_poster() answer with the same object: cmid, instanceid, courseid
 * (integers), context (the module's), source ('url', or the activity's other source), type and videourl. An activity that
 * plays an uploaded file answers html5video and an empty videourl, whatever its row still holds from an earlier source.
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
     * Require that the current user may add an interactive video to a course as staff: the door of the form of an
     * activity that does not exist yet. Asks both capabilities core's own form asks to add an activity:
     * moodle/course:manageactivities and this plugin's.
     *
     * @param int $courseid The course the activity would be added to.
     * @return \context_course The course's context.
     * @throws \require_login_exception When there is no such course, or the user may not enter it as staff.
     * @throws \required_capability_exception Without mod/interactivevideo:addinstance or moodle/course:manageactivities there.
     */
    public static function require_add(int $courseid): \context_course {
        $context = $courseid > 0 ? \context_course::instance($courseid, IGNORE_MISSING) : false;
        if (!$context) {
            // An id of nothing is refused as a course the user may not enter is.
            throw new \require_login_exception('Course is not available');
        }
        coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');
        require_capability('moodle/course:manageactivities', $context);
        return $context;
    }

    /**
     * The course of the activity form the current user authors, or null when they may not: the staff decision of
     * {@see self::require_edit()} for an existing activity and of {@see self::require_add()} for a new one, without
     * their login.
     *
     * For a form being drawn, whose page entered the course and the module already (course/modedit.php calls
     * require_login() before it builds the form, and the form has set up the theme, after which core refuses another).
     * That login also asks mod/interactivevideo:view, through the module's uservisible.
     * A teacher whose own enrolment lapsed, whom that login lets in as a guest, is refused here as by the doors.
     *
     * @param int $courseid The course the form adds an activity to; not read for an existing activity.
     * @param int $cmid The course module the form edits, 0 for a new activity.
     * @return \context_course|null The course's context: the edited activity's own course, whatever $courseid says.
     */
    public static function authoring_course(int $courseid, int $cmid): ?\context_course {
        if ($cmid > 0) {
            $cm = get_coursemodule_from_id('interactivevideo', $cmid);
            if (!$cm) {
                return null;
            }
            $context = \context_module::instance((int) $cm->id);
            if (!coursestaff::is_staff($context, 'mod/interactivevideo:edit')) {
                return null;
            }
            return \context_course::instance((int) $cm->course);
        }
        $context = $courseid > 0 ? \context_course::instance($courseid, IGNORE_MISSING) : false;
        if (!$context || !coursestaff::is_staff($context, 'mod/interactivevideo:addinstance')) {
            return null;
        }
        return has_capability('moodle/course:manageactivities', $context) ? $context : null;
    }

    /**
     * Require that the current user is shown the poster of an activity, and answer what the activity plays.
     *
     * A source's image address calls this on every request. The rule is the course page's, whoever is shown the
     * activity's card ({@see interactivevideo_require_poster_access()}), which is wider than playing it: the card of an
     * activity shown with its restrictions is drawn for a learner who cannot open it yet. Nothing but an image may be
     * given for this answer.
     *
     * The answer is require_playback()'s, with animated: whether the activity's card asks for an animated preview (the
     * option on and no custom poster).
     *
     * @param int $cmid The course module id of an interactive video.
     * @return \stdClass
     * @throws \require_login_exception When there is no such interactive video, or the user is not shown it.
     * @throws \required_capability_exception Without mod/interactivevideo:view there.
     */
    public static function require_poster(int $cmid): \stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        if ($cmid <= 0 || !get_coursemodule_from_id('interactivevideo', $cmid)) {
            throw new \require_login_exception('Activity is not available');
        }
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'interactivevideo');
        $context = \context_module::instance((int) $cm->id);
        interactivevideo_require_poster_access($course, $cm, $context);
        $answer = self::answer($cm->get_course_module_record(), $context);
        $stored = $DB->get_field('interactivevideo', 'displayoptions', ['id' => $answer->instanceid]);
        $options = json_decode((string) $stored, true);
        $answer->animated = is_array($options) && !empty($options['animatedposter']) && empty($options['usecustomposterimage']);
        return $answer;
    }

    /**
     * Open a viewing session of the current user for the video an activity plays.
     *
     * A source calls this after it decided that the viewer's course may play the video and gave the viewer what plays
     * it: a source that gives a video to a course ungranted gets a session the recorder measures all the same. Whether
     * anything is measured is decided here, from the activity: the video must be the one the activity stores
     * ({@see self::stores_video()}) and the activity's type must be a registered source that claims the stored URL. The
     * player sends its beats to mod_interactivevideo with the session.
     *
     * @param int $cmid The course module id of an interactive video.
     * @param string $libraryid The service's library of the video.
     * @param string $guid The video being played.
     * @param int $length The video's length in seconds, as the service reports it.
     * @param int $expires When the viewer's playback token expires, or 0.
     * @return array|null ['session' => string, 'interval' => int], or null when nothing is measured.
     * @throws \require_login_exception When there is no such interactive video, or the user may not enter it.
     * @throws \required_capability_exception Without mod/interactivevideo:view there.
     */
    public static function open_viewing_session(int $cmid, string $libraryid, string $guid, int $length, int $expires): ?array {
        global $USER;
        $activity = self::require_playback($cmid);
        $stored = strtolower($guid);
        $source = registry::sources()[$activity->type] ?? null;
        if (!$source || !registry::claims($source, $activity->videourl) || !self::stores_video($activity->videourl, $stored)) {
            return null;
        }
        $session = recorder::open((object) ['id' => $cmid], (int) $USER->id, $libraryid, $stored, $length, $expires);
        return $session === null ? null : ['session' => $session, 'interval' => recorder::BEAT_SECONDS];
    }

    /**
     * Whether a stored URL is a registered source's address of a video: some source claims it, and the video's id is a
     * segment of the URL's path, so a query or a fragment that carries another video's id proves nothing.
     *
     * The watch recording asks this on every beat, so a session opened for one video measures no other.
     *
     * @param string $videourl The URL an activity stores.
     * @param string $videoid The video's id, as the source's address carries it.
     * @return bool
     */
    public static function stores_video(string $videourl, string $videoid): bool {
        if ($videoid === '') {
            return false;
        }
        $videourl = trim($videourl);
        $path = (string) parse_url($videourl, PHP_URL_PATH);
        if (!in_array(strtolower($videoid), array_map('strtolower', explode('/', $path)), true)) {
            return false;
        }
        return registry::claimed($videourl);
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
