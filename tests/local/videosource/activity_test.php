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
use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/lapsed_staff_fixtures.php');

/**
 * The activity API a video source asks before it plays or edits anything.
 *
 * A source never reads {interactivevideo}: it hands a course module id to the API, which enters the activity as the
 * reader and answers what the activity plays. Every refusal here is followed by the same call accepted.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(activity::class)]
final class activity_test extends \advanced_testcase {
    use lapsed_staff_fixtures;

    /** @var string The URL the fixture activity stores. */
    private const STORED = 'https://videos.example.test/managed/stored';

    /**
     * A course with one interactive video that plays STORED as the type fixturetube.
     *
     * @return array The course and the course module id.
     */
    private function make_activity(): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $course->id,
            'videourl' => self::STORED,
            'type' => 'fixturetube',
        ]);
        return [$course, (int) $instance->cmid];
    }

    /**
     * Run a call that may be refused.
     *
     * @param callable $call The call.
     * @return string The class of the exception, or 'allowed'.
     */
    private function answer(callable $call): string {
        try {
            $call();
            return 'allowed';
        } catch (\moodle_exception $e) {
            return get_class($e);
        }
    }

    /**
     * A learner of the course gets the stored type and URL, with the activity's own context.
     *
     * @return void
     */
    public function test_playback_answers_the_stored_video(): void {
        [$course, $cmid] = $this->make_activity();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));

        $answer = activity::require_playback($cmid);

        $this->assertSame($cmid, $answer->cmid);
        $this->assertSame((int) $course->id, $answer->courseid);
        $this->assertSame(\context_module::instance($cmid)->id, $answer->context->id);
        $this->assertSame('url', $answer->source);
        $this->assertSame('fixturetube', $answer->type);
        $this->assertSame(self::STORED, $answer->videourl);
    }

    /**
     * A reader whose role is denied :view is refused, and admitted once the denial is gone.
     *
     * @return void
     */
    public function test_playback_refuses_a_reader_without_view(): void {
        global $DB;
        [$course, $cmid] = $this->make_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $context = \context_module::instance($cmid);

        assign_capability('mod/interactivevideo:view', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->setUser($student);
        $this->assertFalse(has_capability('mod/interactivevideo:view', $context));
        $this->assertNotSame('allowed', $this->answer(fn() => activity::require_playback($cmid)));

        unassign_capability('mod/interactivevideo:view', $roleid, $context->id);
        // The reader's modinfo of the refused call is memoised for the process, with the activity closed in it.
        \course_modinfo::clear_instance_cache();
        $this->setUser(null);
        $this->setUser($student);
        $this->assertSame('allowed', $this->answer(fn() => activity::require_playback($cmid)));
    }

    /**
     * The capability is asked by the API itself, whatever course entry decides about the module.
     *
     * @return void
     */
    public function test_playback_asks_the_view_capability_itself(): void {
        $code = file_get_contents(__DIR__ . '/../../../classes/local/videosource/activity.php');
        $this->assertStringContainsString("require_capability('mod/interactivevideo:view', \$context)", $code);
    }

    /**
     * A reader who is not in the course is refused before anything is answered.
     *
     * @return void
     */
    public function test_playback_refuses_a_reader_outside_the_course(): void {
        [$course, $cmid] = $this->make_activity();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame(\core\exception\require_login_exception::class, $this->answer(fn() => activity::require_playback($cmid)));

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $this->assertSame('allowed', $this->answer(fn() => activity::require_playback($cmid)));
    }

    /**
     * A hidden activity is refused to a learner and answered once it is shown.
     *
     * @return void
     */
    public function test_playback_refuses_a_hidden_activity(): void {
        [$course, $cmid] = $this->make_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        set_coursemodule_visible($cmid, 0);
        $this->setUser($student);
        $this->assertSame(\core\exception\require_login_exception::class, $this->answer(fn() => activity::require_playback($cmid)));

        $this->setAdminUser();
        set_coursemodule_visible($cmid, 1);
        $this->setUser($student);
        $this->assertSame('allowed', $this->answer(fn() => activity::require_playback($cmid)));
    }

    /**
     * An id of nothing and an id of another kind of activity are refused as a closed activity is.
     *
     * @return void
     */
    public function test_an_id_that_is_no_interactive_video_is_refused_alike(): void {
        [$course, $cmid] = $this->make_activity();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));

        $closed = \core\exception\require_login_exception::class;
        foreach (['activity::require_playback', 'activity::require_edit'] as $method) {
            $call = [activity::class, substr($method, strlen('activity::'))];
            foreach ([(int) $page->cmid, $cmid + 100000, 0] as $id) {
                $this->assertSame($closed, $this->answer(fn() => $call($id)), "{$method} {$id}");
            }
        }
        $this->assertSame('allowed', $this->answer(fn() => activity::require_playback($cmid)));
    }

    /**
     * The URL decided on is the activity's own: the API takes none, and a posted one changes nothing.
     *
     * @return void
     */
    public function test_a_posted_url_is_never_the_one_decided_on(): void {
        [$course, $cmid] = $this->make_activity();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $other = 'https://videos.example.test/managed/somebody-elses';
        $_POST['url'] = $_GET['url'] = $_POST['videourl'] = $_GET['videourl'] = $other;
        $_POST['type'] = $_GET['type'] = 'yt';

        try {
            $answer = activity::require_playback($cmid);
        } finally {
            unset($_POST['url'], $_GET['url'], $_POST['videourl'], $_GET['videourl'], $_POST['type'], $_GET['type']);
        }

        $this->assertSame(self::STORED, $answer->videourl);
        $this->assertSame('fixturetube', $answer->type);
        foreach (['require_playback', 'require_edit'] as $method) {
            $parameters = (new \ReflectionMethod(activity::class, $method))->getParameters();
            $this->assertSame(['cmid'], array_map(fn(\ReflectionParameter $p) => $p->getName(), $parameters));
        }
    }

    /**
     * An activity that plays an uploaded file answers no URL, whatever its row still holds from before.
     *
     * @return void
     */
    public function test_an_uploaded_file_answers_no_url(): void {
        global $DB;
        [$course, $cmid] = $this->make_activity();
        $instanceid = (int) get_coursemodule_from_id('interactivevideo', $cmid, 0, false, MUST_EXIST)->instance;
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $this->assertSame(self::STORED, activity::require_playback($cmid)->videourl);

        $DB->set_field('interactivevideo', 'source', 'file', ['id' => $instanceid]);
        $answer = activity::require_playback($cmid);

        $this->assertSame('file', $answer->source);
        $this->assertSame('html5video', $answer->type);
        $this->assertSame('', $answer->videourl);
    }

    /**
     * A learner may play and may not edit; the activity's teacher may do both.
     *
     * @return void
     */
    public function test_edit_refuses_a_learner(): void {
        [$course, $cmid] = $this->make_activity();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $denied = \core\exception\required_capability_exception::class;
        $this->assertSame($denied, $this->answer(fn() => activity::require_edit($cmid)));
        $this->assertSame('allowed', $this->answer(fn() => activity::require_playback($cmid)));

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $this->assertSame(self::STORED, activity::require_edit($cmid)->videourl);
    }

    /**
     * A teacher whose enrolment lapsed, let into the course as a guest, keeps the capability and may not edit.
     *
     * @return void
     */
    public function test_edit_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        global $DB;
        [$course, $cmid] = $this->make_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $guest = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'guest'], '*', MUST_EXIST);
        $DB->set_field('enrol', 'password', '', ['id' => $guest->id]);
        enrol_get_plugin('guest')->update_status($guest, ENROL_INSTANCE_ENABLED);
        $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->update_user_enrol($manual, (int) $teacher->id, ENROL_USER_SUSPENDED);

        $this->setUser($teacher);
        $this->assertTrue(has_capability('mod/interactivevideo:edit', \context_module::instance($cmid)));
        $this->assertTrue(can_access_course($course, null, '', true));
        $this->assertFalse(coursestaff::enters($course));
        $this->assertSame(\core\exception\require_login_exception::class, $this->answer(fn() => activity::require_edit($cmid)));

        enrol_get_plugin('manual')->update_user_enrol($manual, (int) $teacher->id, ENROL_USER_ACTIVE);
        $this->setUser(null);
        $this->setUser($teacher);
        $this->assertSame('allowed', $this->answer(fn() => activity::require_edit($cmid)));
    }

    /**
     * A new activity's form asks with its course: a learner is refused, and the course's teacher gets its context.
     *
     * @return void
     */
    public function test_add_refuses_a_learner(): void {
        [$course] = $this->make_activity();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $denied = \core\exception\required_capability_exception::class;
        $this->assertSame($denied, $this->answer(fn() => activity::require_add((int) $course->id)));

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $this->assertEquals(\context_course::instance($course->id)->id, activity::require_add((int) $course->id)->id);
    }

    /**
     * A teacher who may edit and may no longer add activities is refused the form's door.
     *
     * @return void
     */
    public function test_add_asks_the_addinstance_capability(): void {
        global $DB;
        [$course, $cmid] = $this->make_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $context = \context_course::instance($course->id);
        assign_capability('mod/interactivevideo:addinstance', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->setUser($teacher);

        $this->assertSame('allowed', $this->answer(fn() => activity::require_edit($cmid)));
        $denied = \core\exception\required_capability_exception::class;
        $this->assertSame($denied, $this->answer(fn() => activity::require_add((int) $course->id)));

        unassign_capability('mod/interactivevideo:addinstance', $roleid, $context->id);
        $this->assertSame('allowed', $this->answer(fn() => activity::require_add((int) $course->id)));
    }

    /**
     * A teacher who may not manage the course's activities may not add one, whatever :addinstance says, as in core's own
     * form: neither through the door nor in the form being drawn.
     *
     * @return void
     */
    public function test_add_asks_to_manage_the_courses_activities(): void {
        global $DB;
        [$course, $cmid] = $this->make_activity();
        $courseid = (int) $course->id;
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $context = \context_course::instance($courseid);
        assign_capability('moodle/course:manageactivities', CAP_PROHIBIT, $roleid, $context->id, true);
        $this->setUser($teacher);

        $this->assertTrue(has_capability('mod/interactivevideo:addinstance', $context), 'precondition');
        $this->assertSame('allowed', $this->answer(fn() => activity::require_edit($cmid)));
        $denied = \core\exception\required_capability_exception::class;
        $this->assertSame($denied, $this->answer(fn() => activity::require_add($courseid)));
        $this->assertNull(activity::authoring_course($courseid, 0));
        $this->assertNotNull(activity::authoring_course($courseid, $cmid), 'an activity that exists asks :edit');

        unassign_capability('moodle/course:manageactivities', $roleid, $context->id);
        $this->assertSame('allowed', $this->answer(fn() => activity::require_add($courseid)));
        $this->assertSame((int) $context->id, (int) activity::authoring_course($courseid, 0)?->id);
    }

    /**
     * A teacher whose enrolment lapsed, let into the course as a guest, keeps the capability and may not add.
     *
     * @return void
     */
    public function test_add_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        [$course] = $this->make_activity();
        $context = \context_course::instance($course->id);
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance', $context);
        $this->assertNotSame('allowed', $this->answer(fn() => activity::require_add((int) $course->id)));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer(fn() => activity::require_add((int) $course->id)));
    }

    /**
     * An id of no course, and a course the reader is not in, are refused alike.
     *
     * @return void
     */
    public function test_add_refuses_a_course_that_is_not_there_as_one_that_is_closed(): void {
        [$course] = $this->make_activity();
        $this->setUser($this->getDataGenerator()->create_user());
        $closed = \core\exception\require_login_exception::class;
        foreach ([(int) $course->id, (int) $course->id + 100000, 0, -1] as $id) {
            $this->assertSame($closed, $this->answer(fn() => activity::require_add($id)), (string) $id);
        }

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $this->assertSame('allowed', $this->answer(fn() => activity::require_add((int) $course->id)));
    }
}
