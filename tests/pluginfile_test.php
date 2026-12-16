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
     * Store a file named answer.pdf in any context, area and item.
     *
     * @param \context $context The context.
     * @param string $filearea The area.
     * @param int $itemid The item id.
     * @return void
     */
    private function store_in(\context $context, string $filearea, int $itemid): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_interactivevideo',
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => 'answer.pdf',
        ], $filearea . ' file');
    }

    /**
     * Ask for answer.pdf in any context, the way core calls the plugin there: with no course module outside a module.
     *
     * @param \context $context The context the URL names.
     * @param \stdClass $course The course core resolved, the site's outside a course.
     * @param \stdClass|null $cm The course module, null outside a module context.
     * @param string $filearea The area.
     * @param int $itemid The item id.
     * @return bool True when the file was served; a refusal throws.
     */
    private function request_in(\context $context, \stdClass $course, ?\stdClass $cm, string $filearea, int $itemid): bool {
        global $PAGE;
        // Each request has its own page: a page whose theme an earlier call set up refuses the next require_login().
        $PAGE = new \moodle_page();
        $file = get_file_storage()->get_file($context->id, 'mod_interactivevideo', $filearea, $itemid, '/', 'answer.pdf');
        $_SERVER['HTTP_IF_NONE_MATCH'] = $file ? '"' . $file->get_contenthash() . '"' : '';
        try {
            // Suppressed for the reason given in request().
            @interactivevideo_pluginfile($course, $cm, $context, $filearea, [$itemid, 'answer.pdf'], false, ['dontdie' => true]);
        } finally {
            unset($_SERVER['HTTP_IF_NONE_MATCH']);
        }
        return true;
    }

    /**
     * Assert that a request is answered as a missing file, the refusal that says nothing about what exists.
     *
     * @param callable $request The request.
     * @param string $message What was served when it was not refused.
     * @return void
     */
    private function assert_not_found(callable $request, string $message): void {
        try {
            $request();
            $this->fail($message);
        } catch (\moodle_exception $e) {
            $this->assertSame('filenotfound', $e->errorcode, $message);
        }
    }

    /**
     * A log area asked for at course level is not found, for a report reader too, and nothing reads the missing module.
     *
     * Core calls the plugin with a course context and no course module; the log check dereferenced the module and
     * read the course as if it were the activity. The control is the same teacher reading the same learner's file at
     * module level.
     *
     * @return void
     */
    public function test_a_log_area_at_course_level_is_not_found(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $owner = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($owner->id, $video->courseid, 'student');
        $this->getDataGenerator()->enrol_user($teacher->id, $video->courseid, 'editingteacher');
        $logid = $this->create_log($video, (int) $owner->id);
        $this->store_upload($video, $logid);
        $coursecontext = \context_course::instance($video->courseid);
        $this->store_in($coursecontext, 'attachments', $logid);
        $course = $DB->get_record('course', ['id' => $video->courseid], '*', MUST_EXIST);

        $this->setUser($teacher);
        $this->assertTrue(has_capability('mod/interactivevideo:viewreport', $coursecontext), 'control: the teacher reads reports');
        $this->assertTrue($this->request($video, 'attachments', $logid), 'control: served at module level');

        $this->assert_not_found(
            fn() => $this->request_in($coursecontext, $course, null, 'attachments', $logid),
            'A log file was served at course level.'
        );
    }

    /**
     * At course level only the course defaults are served; the activity's own areas are not found there.
     *
     * The control is the course's default poster image, served to the editing teacher who may author it.
     *
     * @return void
     */
    public function test_only_the_course_defaults_are_served_at_course_level(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $video->courseid, 'editingteacher');
        $coursecontext = \context_course::instance($video->courseid);
        $course = $DB->get_record('course', ['id' => $video->courseid], '*', MUST_EXIST);
        $this->store_in($coursecontext, 'posterimage', 0);
        $this->store_in($coursecontext, 'video', 0);

        $this->setUser($teacher);
        $this->assertTrue($this->request_in($coursecontext, $course, null, 'posterimage', 0), 'control: the default poster');
        $this->assert_not_found(
            fn() => $this->request_in($coursecontext, $course, null, 'video', 0),
            'An activity area was served at course level.'
        );
    }

    /**
     * Assert that a course-level request is refused for want of an authoring capability, after the login passed.
     *
     * @param callable $request The request.
     * @param string $message What was served when it was not refused.
     * @return void
     */
    private function assert_not_an_author(callable $request, string $message): void {
        try {
            $request();
            $this->fail($message);
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode, $message);
        }
    }

    /**
     * Assert that a request is refused by require_login(), before any capability or file is looked at.
     *
     * @param callable $request The request.
     * @param string $message What was served when it was not refused.
     * @return void
     */
    private function assert_login_refused(callable $request, string $message): void {
        try {
            $request();
            $this->fail($message);
        } catch (\moodle_exception $e) {
            $this->assertNotSame('filenotfound', $e->errorcode, $message);
            $this->assertNotSame('nopermissions', $e->errorcode, $message);
        }
    }

    /**
     * The course's default poster and end screen are served to whoever may author them in the course, and to no learner.
     *
     * A learner reads the copies an activity created from the defaults keeps in its own context. The controls are an
     * editing teacher, who holds both capabilities, and a user who holds only mod/interactivevideo:addinstance.
     *
     * @return void
     */
    public function test_the_course_defaults_are_served_only_to_their_authors(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $coursecontext = \context_course::instance($video->courseid);
        $course = $DB->get_record('course', ['id' => $video->courseid], '*', MUST_EXIST);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $adder = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $addrole = $this->getDataGenerator()->create_role(['shortname' => 'ivadder']);
        assign_capability('mod/interactivevideo:addinstance', CAP_ALLOW, $addrole, \context_system::instance()->id);
        role_assign($addrole, $adder->id, $coursecontext->id);
        $this->store_in($coursecontext, 'posterimage', 0);
        $this->store_in($coursecontext, 'endscreentext', 0);

        foreach (['posterimage', 'endscreentext'] as $area) {
            $this->setUser($student);
            $this->assert_not_an_author(
                fn() => $this->request_in($coursecontext, $course, null, $area, 0),
                "The course default {$area} was served to a learner."
            );

            $this->setUser($teacher);
            $this->assertTrue($this->request_in($coursecontext, $course, null, $area, 0), "control: {$area}, editing teacher");

            $this->setUser($adder);
            $this->assertFalse(has_capability('mod/interactivevideo:manage', $coursecontext), 'fixture: adds, never manages');
            $this->assertTrue($this->request_in($coursecontext, $course, null, $area, 0), "control: {$area}, addinstance only");
        }
    }

    /**
     * Holding the capability elsewhere is not enough: the user must also be able to enter the course.
     *
     * A role given in the course's category grants the capability in the course without letting the user in. The
     * control enrols the same user, who is then served.
     *
     * @return void
     */
    public function test_the_course_defaults_need_a_user_who_may_enter_the_course(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $coursecontext = \context_course::instance($video->courseid);
        $course = $DB->get_record('course', ['id' => $video->courseid], '*', MUST_EXIST);
        $outsider = $this->getDataGenerator()->create_user();
        $managerole = $this->getDataGenerator()->create_role(['shortname' => 'ivcategorymanager']);
        assign_capability('mod/interactivevideo:manage', CAP_ALLOW, $managerole, \context_system::instance()->id);
        role_assign($managerole, $outsider->id, \context_coursecat::instance($course->category)->id);
        $this->store_in($coursecontext, 'endscreentext', 0);

        $this->setUser($outsider);
        $this->assertTrue(has_capability('mod/interactivevideo:manage', $coursecontext), 'fixture: the capability holds');
        $this->assert_login_refused(
            fn() => $this->request_in($coursecontext, $course, null, 'endscreentext', 0),
            'The course default end screen was served to a user outside the course.'
        );

        $this->getDataGenerator()->enrol_user($outsider->id, $course->id, 'student');
        $this->assertTrue($this->request_in($coursecontext, $course, null, 'endscreentext', 0), 'control: enrolled');
    }

    /**
     * The course defaults are read only after the course login, whose own conditions the staff rule does not ask.
     *
     * The teacher authors the defaults and enters the course as staff, so what refuses them is the site policy they have
     * not agreed to, which only require_login() asks; the control is the same teacher once they have agreed.
     *
     * @return void
     */
    public function test_the_course_defaults_wait_for_the_site_policy(): void {
        global $CFG, $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $course = $DB->get_record('course', ['id' => $video->courseid], '*', MUST_EXIST);
        $coursecontext = \context_course::instance($video->courseid);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->store_in($coursecontext, 'endscreentext', 0);
        $CFG->sitepolicy = 'https://example.com/policy.html';

        $DB->set_field('user', 'policyagreed', 0, ['id' => $teacher->id]);
        $this->setUser($DB->get_record('user', ['id' => $teacher->id], '*', MUST_EXIST));
        $this->assertTrue(
            \mod_interactivevideo\local\coursestaff::is_staff($coursecontext, 'mod/interactivevideo:manage'),
            'fixture: the teacher acts as staff in the course'
        );
        $this->assert_login_refused(
            fn() => $this->request_in($coursecontext, $course, null, 'endscreentext', 0),
            'The course default end screen was served to a user who has not agreed to the site policy.'
        );

        $DB->set_field('user', 'policyagreed', 1, ['id' => $teacher->id]);
        $this->setUser($DB->get_record('user', ['id' => $teacher->id], '*', MUST_EXIST));
        $this->assertTrue($this->request_in($coursecontext, $course, null, 'endscreentext', 0), 'control: agreed');
    }

    /**
     * Outside a course or a module nothing is served, an area open at module level included.
     *
     * @return void
     */
    public function test_nothing_is_served_in_the_system_context(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $systemcontext = \context_system::instance();
        $this->store_in($systemcontext, 'public', 0);

        $this->assert_not_found(
            fn() => $this->request_in($systemcontext, get_site(), null, 'public', 0),
            'A file was served in the system context.'
        );
    }

    /**
     * Ask for answer.pdf with the item id exactly as the URL carries it, the way core hands it over: a string.
     *
     * The ETag is the stored file's at $storeditemid, so a mutant that reads the text as that item serves it as a 304
     * and returns, while the guard answers filenotfound.
     *
     * @param \context $context The context the URL names.
     * @param \stdClass $course The course core resolved.
     * @param \stdClass|null $cm The course module, null outside a module context.
     * @param string $filearea The area.
     * @param string $itemid The item id segment of the URL.
     * @param int $storeditemid The item the file was stored under.
     * @return bool True when the file was served; a refusal throws.
     */
    private function request_raw(
        \context $context,
        \stdClass $course,
        ?\stdClass $cm,
        string $filearea,
        string $itemid,
        int $storeditemid
    ): bool {
        global $PAGE;
        // Each request has its own page, for the reason given in request_in().
        $PAGE = new \moodle_page();
        $file = get_file_storage()->get_file($context->id, 'mod_interactivevideo', $filearea, $storeditemid, '/', 'answer.pdf');
        $_SERVER['HTTP_IF_NONE_MATCH'] = $file ? '"' . $file->get_contenthash() . '"' : '';
        try {
            // Suppressed for the reason given in request().
            @interactivevideo_pluginfile($course, $cm, $context, $filearea, [$itemid, 'answer.pdf'], false, ['dontdie' => true]);
        } finally {
            unset($_SERVER['HTTP_IF_NONE_MATCH']);
        }
        return true;
    }

    /**
     * An item id that is not all digits is not found in a log area, even when it starts with the learner's own log id.
     *
     * The control is the same learner reading the same file with the id as digits. A bare cast read "<id>abc" as the
     * learner's log and served it, and "abc" as log 0.
     *
     * @return void
     */
    public function test_a_non_numeric_item_id_in_a_log_area_is_not_found(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $logid = $this->create_log($video, (int) $student->id);
        $this->store_upload($video, $logid);
        $course = $DB->get_record('course', ['id' => $video->courseid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_id('interactivevideo', $video->cmid, 0, false, MUST_EXIST);
        $context = \context_module::instance($video->cmid);

        $this->setUser($student);
        $this->assertTrue(
            $this->request_raw($context, $course, $cm, 'attachments', (string) $logid, $logid),
            'control: the owner reads the upload by its digits'
        );
        foreach (["{$logid}abc", "{$logid}.0", " {$logid}", 'abc', '', '-1', '1.5'] as $bad) {
            $this->assert_not_found(
                fn() => $this->request_raw($context, $course, $cm, 'attachments', $bad, $logid),
                "The item id '{$bad}' was read as the learner's log."
            );
        }
    }

    /**
     * A text item id is not read as item 0, which the course's default end screen and the activity's poster use.
     *
     * The controls read the same files with the id "0": the end screen by an editing teacher at course level, the
     * poster at module level by an enrolled learner.
     *
     * @return void
     */
    public function test_a_non_numeric_item_id_is_not_item_zero(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $video->courseid, 'editingteacher');
        $course = $DB->get_record('course', ['id' => $video->courseid], '*', MUST_EXIST);
        $coursecontext = \context_course::instance($video->courseid);
        $this->store_in($coursecontext, 'endscreentext', 0);
        $cm = get_coursemodule_from_id('interactivevideo', $video->cmid, 0, false, MUST_EXIST);
        $context = \context_module::instance($video->cmid);
        $this->store_in($context, 'posterimage', 0);

        $this->setUser($teacher);
        $this->assertTrue(
            $this->request_raw($coursecontext, $course, null, 'endscreentext', '0', 0),
            'control: the course default end screen as item 0'
        );
        foreach (['abc', '0abc'] as $bad) {
            $this->assert_not_found(
                fn() => $this->request_raw($coursecontext, $course, null, 'endscreentext', $bad, 0),
                "The item id '{$bad}' was read as the course default end screen."
            );
        }

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $this->assertTrue(
            $this->request_raw($context, $course, $cm, 'posterimage', '0', 0),
            'control: the poster as item 0, to a learner'
        );
        foreach (['abc', '0abc'] as $bad) {
            $this->assert_not_found(
                fn() => $this->request_raw($context, $course, $cm, 'posterimage', $bad, 0),
                "The item id '{$bad}' was read as the activity's poster."
            );
        }
    }

    /**
     * A learner whose role prohibits viewing the activity reads none of its content.
     *
     * The control is the same learner reading the same file before the prohibition.
     *
     * @return void
     */
    public function test_a_learner_without_the_view_capability_reads_no_content(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $video->courseid, 'student');
        $context = \context_module::instance($video->cmid);
        $this->store_in($context, 'content', 1);

        $this->setUser($student);
        $this->assertTrue($this->request($video, 'content', 1), 'control: the learner reads the content');

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/interactivevideo:view', CAP_PROHIBIT, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        rebuild_course_cache($video->courseid, true);

        try {
            $this->request($video, 'content', 1);
            $this->fail('Content was served to a learner whose role prohibits viewing the activity.');
        } catch (\moodle_exception $e) {
            $this->assertNotSame('filenotfound', $e->errorcode);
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
