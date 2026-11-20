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

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Tests for who may read each of the activity's file areas.
 *
 * The areas fall into two kinds: the activity's own content, which anyone who may view the activity
 * may read, and the files a learner attached to an answer, keyed by log id, which only that learner
 * and report readers may read.
 *
 * For the content areas a refusal is require_login()'s exception, so filenotfound for a missing file
 * means the request passed authorisation. A refused log file is reported through send_file_not_found(),
 * the same filenotfound a missing file raises, so the log-area tests store the file: an allowed request
 * returns from send_stored_file() (dontdie, answered as a 304 so nothing is written to the output) and a
 * refused one still raises filenotfound.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_pluginfile')]
final class pluginfile_test extends \advanced_testcase {
    /**
     * Create a real interactivevideo activity with its course module.
     *
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and the reachability rule drops
           interactions whose type is not enabled, so enable them as the plugin's generator does. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

        $course = $this->getDataGenerator()->create_course();
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);

        $cmid = $DB->insert_record('course_modules', (object) [
            'course' => $course->id,
            'module' => $moduleid,
            'instance' => 0,
            'section' => 0,
            'idnumber' => '',
            'added' => time(),
            'visible' => 1,
            'completion' => 0,
        ]);
        course_add_cm_to_section($course->id, $cmid, 0, null, 'interactivevideo');

        $instance = (object) [
            'course' => $course->id,
            'name' => 'Interactive video',
            'timecreated' => time(),
            'timemodified' => time(),
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'source' => 'url',
            'videourl' => 'https://example.com/video.mp4',
            'type' => 'html5video',
            'video' => '',
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'starttime' => 0,
            'endtime' => 0,
            'completionpercentage' => 0,
            'grade' => 0,
            'displayoptions' => '{}',
        ];
        $instance->id = $DB->insert_record('interactivevideo', $instance);

        $DB->set_field('course_modules', 'instance', $instance->id, ['id' => $cmid]);
        \context_module::instance($cmid);
        rebuild_course_cache($course->id, true);

        $instance->cmid = $cmid;
        $instance->courseid = $course->id;
        return $instance;
    }

    /**
     * Insert a log row, which is one learner's answer to one interaction.
     *
     * cmid on this table is the interactivevideo instance id, not course_modules.id.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param int $userid The learner the answer belongs to.
     * @return int The new interactivevideo_log id.
     */
    private function create_log(\stdClass $video, int $userid): int {
        global $DB;

        return (int) $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $userid,
            'cmid' => $video->id,
            'annotationid' => 1,
            'completionid' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
            'char1' => 'richtext',
            'text1' => 'An answer',
        ]);
    }

    /**
     * Store a learner's attachment in an activity's log area.
     *
     * @param \stdClass $video The activity whose context holds the file.
     * @param int $logid The log row the file belongs to.
     * @return void
     */
    private function store_upload(\stdClass $video, int $logid): void {
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($video->cmid)->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'attachments',
            'itemid' => $logid,
            'filepath' => '/',
            'filename' => 'answer.pdf',
        ], 'answer of log ' . $logid);
    }

    /**
     * Ask for a file the way core would after resolving the module from the URL.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param string $filearea The area being requested.
     * @param int $itemid The item id in that area.
     * @return bool True when the request reached the file; a refusal throws.
     */
    private function request(\stdClass $video, string $filearea, int $itemid): bool {
        global $DB;

        $course = $DB->get_record('course', ['id' => $video->courseid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_id('interactivevideo', $video->cmid, 0, false, MUST_EXIST);
        $context = \context_module::instance($video->cmid);

        /* Suppressed because send_file_not_found() sets a 404 header and PHPUnit has already written
           to the output stream; the exception it raises still propagates, which is what these tests
           read. CI runs phpunit with --fail-on-warning, so leaving it would fail the build. */
        // An ETag match makes the served file a 304, which returns before any output or buffer handling.
        $file = get_file_storage()->get_file($context->id, 'mod_interactivevideo', $filearea, $itemid, '/', 'answer.pdf');
        $_SERVER['HTTP_IF_NONE_MATCH'] = $file ? '"' . $file->get_contenthash() . '"' : '';
        try {
            @interactivevideo_pluginfile($course, $cm, $context, $filearea, [$itemid, 'answer.pdf'], false, ['dontdie' => true]);
        } finally {
            unset($_SERVER['HTTP_IF_NONE_MATCH']);
        }
        return true;
    }

    /**
     * A learner reaches their own attachment: the control for the refusals below.
     *
     * @return void
     */
    public function test_a_learner_reaches_their_own_upload(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);
        $logid = $this->create_log($video, (int) $student->id);
        $this->store_upload($video, $logid);

        $this->assertTrue($this->request($video, 'attachments', $logid), 'Authorisation refused the owner');
    }

    /**
     * A classmate cannot read another learner's upload.
     *
     * @return void
     */
    public function test_a_classmate_cannot_read_another_learners_upload(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $owner = $this->getDataGenerator()->create_user();
        $classmate = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($owner->id, $video->courseid, 'student');
        $this->getDataGenerator()->enrol_user($classmate->id, $video->courseid, 'student');
        $logid = $this->create_log($video, (int) $owner->id);
        $this->store_upload($video, $logid);

        $this->setUser($classmate);
        // Refused as "not found": a classmate is told nothing about whether the upload exists.
        try {
            $this->request($video, 'attachments', $logid);
            $this->fail('A classmate was served another learner\'s upload.');
        } catch (\moodle_exception $e) {
            $this->assertSame('filenotfound', $e->errorcode);
        }
    }

    /**
     * Someone who may read the report can read a learner's upload.
     *
     * @return void
     */
    public function test_a_teacher_reaches_a_learners_upload(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $owner = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($owner->id, $video->courseid, 'student');
        $this->getDataGenerator()->enrol_user($teacher->id, $video->courseid, 'editingteacher');
        $logid = $this->create_log($video, (int) $owner->id);
        $this->store_upload($video, $logid);

        $this->setUser($teacher);
        $this->assertTrue($this->request($video, 'attachments', $logid), 'Authorisation refused a report reader');
    }

    /**
     * A log row belonging to another activity is refused even to its owner.
     *
     * The context already confines the lookup to one activity, so this is defence in depth — but it
     * states the invariant, and it is the check that would matter if files were ever written under a
     * context other than the one their row belongs to.
     *
     * @return void
     */
    public function test_a_log_row_from_another_activity_is_refused(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $other = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->getDataGenerator()->enrol_user($student->id, $other->courseid, 'student');
        $this->setUser($student);

        // The row belongs to the other activity, but the request names this one, whose context holds the file.
        $logid = $this->create_log($other, (int) $student->id);
        $this->store_upload($video, $logid);

        try {
            $this->request($video, 'attachments', $logid);
            $this->fail('A log row of another activity was served through this one.');
        } catch (\moodle_exception $e) {
            $this->assertSame('filenotfound', $e->errorcode);
        }
    }

    /**
     * The areas checked per learner are the ones whose files the privacy and deletion paths enumerate.
     *
     * @return void
     */
    public function test_the_log_areas_are_the_ones_the_plugin_deletes(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
        foreach (\interactivevideo_util::LOG_FILE_AREAS as $area) {
            $this->assertTrue(interactivevideo_is_user_owned_filearea($area), $area);
        }
        $this->assertFalse(interactivevideo_is_user_owned_filearea('content'));
    }

    /**
     * An area this activity does not write is not served at all.
     *
     * @return void
     */
    public function test_an_unknown_file_area_is_refused(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);

        try {
            $this->request($video, 'nosucharea', 1);
            $this->fail('An unknown file area was served.');
        } catch (\moodle_exception $e) {
            $this->assertSame('filenotfound', $e->errorcode);
        }
    }

    /**
     * The activity's own content is still readable by anyone who may view it.
     *
     * Restricting the learner areas must not restrict these; a refusal here would surface as a login
     * exception rather than filenotfound.
     *
     * @return void
     */
    public function test_activity_content_stays_readable(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $this->setUser($student);

        foreach (['content', 'itext1', 'asset'] as $filearea) {
            try {
                $this->request($video, $filearea, 1);
                $this->fail("Expected the missing file to be reported for $filearea.");
            } catch (\moodle_exception $e) {
                $this->assertSame('filenotfound', $e->errorcode, "Authorisation refused $filearea");
            }
        }
    }
}
