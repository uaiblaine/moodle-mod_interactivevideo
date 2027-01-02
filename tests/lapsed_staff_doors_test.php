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

use core_external\external_api;
use mod_interactivevideo\local\coursestaff;
use mod_interactivevideo\local\video\upload_session;
use mod_interactivevideo\tests\fixtures\video_upload_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once(__DIR__ . '/fixtures/video_upload_fixtures.php');

/**
 * The staff doors refuse a teacher whose own enrolment has lapsed, in a course with password-less guest access.
 *
 * The role an enrolment gave survives its suspension or end, so the capability each door asks stays true;
 * can_access_course(..., true), require_login() and validate_context() then admit the teacher as a temporary
 * guest wherever a guest method needs no password. Each door here is a staff write or a staff read (copying a
 * source activity's interactions out, uploading a video into the course), and asks
 * {@see coursestaff::enters()} instead. Every refusal asserts first that the convenient facts answer yes (the
 * capability, can_access_course()), and is followed by the same call accepted once the enrolment is active
 * again. The chunk route, the one door that is a route, is in route/controller/upload_lapsed_test.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(coursestaff::class)]
#[CoversMethod(\interactivevideo_util::class, 'require_import_source_access')]
#[CoversClass(\mod_interactivevideo\external\upload_service::class)]
#[CoversFunction('interactivevideo_output_fragment_upload_panel')]
#[CoversFunction('interactivevideo_dndupload_handle')]
final class lapsed_staff_doors_test extends \advanced_testcase {
    use video_upload_fixtures;

    /**
     * Drop the session key the service calls plant in $_POST.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Open the course's guest method, with no password.
     *
     * @param \stdClass $course The course.
     * @return void
     */
    private function open_guest_access(\stdClass $course): void {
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
    private function set_enrolment(\stdClass $user, \stdClass $course, int $status): void {
        global $DB;
        $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($manual, (int) $user->id, $status);
    }

    /**
     * An editing teacher of a guest-open course, suspended there and logged in, with the convenient facts asserted.
     *
     * @param \stdClass $course The course.
     * @param string $capability The capability the door asks.
     * @return \stdClass The teacher.
     */
    private function lapsed_teacher(\stdClass $course, string $capability): \stdClass {
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->open_guest_access($course);
        $this->set_enrolment($teacher, $course, ENROL_USER_SUSPENDED);
        $this->setUser($teacher);
        $context = \context_course::instance($course->id);

        $this->assertFalse(is_enrolled($context, null, '', true), 'the enrolment grants no access');
        $this->assertTrue(has_capability($capability, $context), 'the role, and the capability, survive');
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
    private function reactivate(\stdClass $teacher, \stdClass $course): void {
        $this->set_enrolment($teacher, $course, ENROL_USER_ACTIVE);
        $this->setUser(null);
        $this->setUser($teacher);
    }

    /**
     * Run a call that must be refused as core refuses a course entry.
     *
     * @param callable $call The call.
     * @return string The error code, or 'allowed'.
     */
    private function answer(callable $call): string {
        try {
            $call();
            return 'allowed';
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * A list of videos dropped on the course creates no activity for a lapsed teacher.
     *
     * Core's drop script enters the course as any page does, then asks its own course capability, which the lapsed
     * role still answers. Changes that must make it fail: the handler trusting that entry.
     *
     * @return void
     */
    public function test_a_dropped_list_refuses_a_lapsed_teacher(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $course->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'completion' => 0,
            'completionpercentage' => 0,
            'extendedcompletion' => '',
            'displayoptions' => json_encode(['usecustomposterimage' => 0]),
        ]);
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance');
        $this->assertTrue(
            has_capability('moodle/course:manageactivities', \context_course::instance($course->id)),
            'what core asks before it calls the handler'
        );
        $csv = "videourl,type,name,endtime,completion,completionpercentage,grade,gradepass,showdescription,displayasstartscreen\n"
            . "https://example.com/media/lesson.mp4,html5video,Lesson one,60,0,0,0,0,0,0\n";
        $drop = function () use ($course, $csv) {
            [, , , , $data] = prepare_new_moduleinfo_data($course, 'interactivevideo', 0);
            $data->coursemodule = $data->id = add_course_module($data);
            interactivevideo_dndupload_handle(
                (object) ['course' => $course, 'coursemodule' => $data->coursemodule, 'draftitemid' => 0],
                $csv
            );
        };

        $this->assertSame('requireloginerror', $this->answer($drop));
        $this->assertSame(0, $DB->count_records('interactivevideo', ['course' => $course->id]));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer($drop));
        $this->assertSame(1, $DB->count_records('interactivevideo', ['course' => $course->id]));
    }

    /**
     * An import does not copy a source activity's interactions out for an editor whose enrolment there lapsed.
     *
     * @return void
     */
    public function test_an_import_source_refuses_a_lapsed_editor_let_in_as_a_guest(): void {
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->create_course();
        $video = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $source->id]);
        $teacher = $this->lapsed_teacher($source, 'mod/interactivevideo:edit');

        $this->assertSame(
            'requireloginerror',
            $this->answer(fn() => \interactivevideo_util::require_import_source_access($video->id))
        );

        $this->reactivate($teacher, $source);
        $this->assertSame(
            'allowed',
            $this->answer(fn() => \interactivevideo_util::require_import_source_access($video->id)),
            'The control: the same editor, enrolled again, may import'
        );
    }

    /**
     * A manager of the category who is not enrolled still imports: viewing the course is a way in as staff.
     *
     * @return void
     */
    public function test_an_import_source_admits_a_category_manager_who_is_not_enrolled(): void {
        global $DB;
        $this->resetAfterTest();
        $source = $this->getDataGenerator()->create_course();
        $video = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $source->id]);
        $manager = $this->getDataGenerator()->create_user();
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($managerrole, $manager->id, \context_coursecat::instance((int) $source->category)->id);
        $this->setUser($manager);

        $this->assertSame(
            'allowed',
            $this->answer(fn() => \interactivevideo_util::require_import_source_access($video->id))
        );
    }

    /**
     * Starting an upload is refused to a lapsed teacher let in as a guest, and creates no session.
     *
     * @return void
     */
    public function test_start_upload_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance');
        $args = ['courseid' => $course->id, 'filename' => 'lesson.mp4', 'filesize' => 12, 'fingerprint' => 'f00d'];

        $_POST['sesskey'] = sesskey();
        $refused = external_api::call_external_function('mod_interactivevideo_start_upload', $args);
        $this->assertTrue($refused['error']);
        $this->assertSame('requireloginerror', $refused['exception']->errorcode);
        $this->assertSame(0, $DB->count_records(upload_session::TABLE, ['userid' => $teacher->id]));

        $this->reactivate($teacher, $course);
        $_POST['sesskey'] = sesskey();
        $accepted = external_api::call_external_function('mod_interactivevideo_start_upload', $args);
        $this->assertFalse($accepted['error'], json_encode($accepted['exception'] ?? null));
        $this->assertSame(1, $DB->count_records(upload_session::TABLE, ['userid' => $teacher->id]));
    }

    /**
     * A manager of the category who is not enrolled starts an upload: viewing the course is a way in as staff.
     *
     * @return void
     */
    public function test_start_upload_admits_a_category_manager_who_is_not_enrolled(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $manager = $this->getDataGenerator()->create_user();
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($managerrole, $manager->id, \context_coursecat::instance((int) $course->category)->id);
        $this->setUser($manager);
        $this->assertFalse(is_enrolled(\context_course::instance($course->id), null, '', false));

        $_POST['sesskey'] = sesskey();
        $answer = external_api::call_external_function('mod_interactivevideo_start_upload', [
            'courseid' => $course->id, 'filename' => 'lesson.mp4', 'filesize' => 12, 'fingerprint' => 'f00d',
        ]);
        $this->assertFalse($answer['error'], json_encode($answer['exception'] ?? null));
        $this->assertSame(1, $DB->count_records(upload_session::TABLE, ['userid' => $manager->id]));
    }

    /**
     * A service that names the teacher's own session refuses them once their enrolment lapsed.
     *
     * The session was started while the enrolment was active, so only the course rule can refuse it.
     *
     * @return void
     */
    public function test_a_session_service_refuses_its_owner_once_lapsed_and_let_in_as_a_guest(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $row = $this->start_session($teacher, $course, 12);
        $teacher = $this->lapsed_teacher_from($teacher, $course);

        $_POST['sesskey'] = sesskey();
        $refused = external_api::call_external_function('mod_interactivevideo_upload_status', ['uploadid' => $row->id]);
        $this->assertTrue($refused['error']);
        $this->assertSame('requireloginerror', $refused['exception']->errorcode);

        $this->reactivate($teacher, $course);
        $_POST['sesskey'] = sesskey();
        $accepted = external_api::call_external_function('mod_interactivevideo_upload_status', ['uploadid' => $row->id]);
        $this->assertFalse($accepted['error'], json_encode($accepted['exception'] ?? null));
    }

    /**
     * The upload panel is not drawn for a lapsed teacher let in as a guest.
     *
     * @return void
     */
    public function test_the_upload_panel_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance');
        $context = \context_course::instance($course->id);

        $this->assertSame(
            'requireloginerror',
            $this->answer(fn() => interactivevideo_output_fragment_upload_panel(['context' => $context]))
        );

        $this->reactivate($teacher, $course);
        $this->assertSame(
            'allowed',
            $this->answer(fn() => interactivevideo_output_fragment_upload_panel(['context' => $context]))
        );
    }

    /**
     * The predicate keeps a hidden course from a teacher without moodle/course:viewhiddencourses.
     *
     * @return void
     */
    public function test_a_hidden_course_is_entered_only_by_who_may_see_it(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['visible' => 0]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $this->assertTrue(is_enrolled(\context_course::instance($course->id), null, '', true));
        $this->assertFalse(coursestaff::enters($course), 'an active learner cannot see a hidden course');

        $editor = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($editor);
        $this->assertTrue(coursestaff::enters($course), 'an editing teacher sees a hidden course');
        $this->assertTrue((bool) $DB->record_exists('course', ['id' => $course->id, 'visible' => 0]));
    }

    /**
     * No production code decides with can_access_course(): a staff decision asks coursestaff::enters().
     *
     * Read from PHP's own tokens, so a comment naming the function does not count.
     *
     * @return void
     */
    public function test_no_production_code_calls_can_access_course(): void {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || preg_match('~^(tests|vendor|node_modules)/|/tests/~', $relative)) {
                continue;
            }
            foreach (\PhpToken::tokenize(file_get_contents($file->getPathname())) as $token) {
                $name = strtolower(ltrim($token->text, '\\'));
                if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && $name === 'can_access_course') {
                    $found[] = $relative . ':' . $token->line;
                }
            }
        }
        $this->assertSame([], $found);
    }

    /**
     * Let an enrolled teacher's enrolment lapse in a guest-open course, logged in, with the convenient facts asserted.
     *
     * @param \stdClass $teacher The teacher, enrolled and active.
     * @param \stdClass $course The course.
     * @return \stdClass The teacher.
     */
    private function lapsed_teacher_from(\stdClass $teacher, \stdClass $course): \stdClass {
        $this->open_guest_access($course);
        $this->set_enrolment($teacher, $course, ENROL_USER_SUSPENDED);
        $this->setUser(null);
        $this->setUser($teacher);
        $context = \context_course::instance($course->id);
        $this->assertTrue(has_capability('mod/interactivevideo:addinstance', $context));
        $this->assertTrue(can_access_course($course, null, '', true));
        $this->assertFalse(coursestaff::enters($course));
        return $teacher;
    }
}
