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

use mod_interactivevideo\local\course_entry;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The course-level actions of ajax.php refuse a teacher whose own enrolment in the course grants no access.
 *
 * A role assignment survives the suspension or the end of the enrolment that gave it, so such a teacher
 * still holds mod/interactivevideo:manage and :edit in the course while every page behind
 * require_login($course) refuses them. ajax.php logs in without a course, and three of its actions name
 * a course instead of an activity: set_defaults, delete_default and get_cm_by_courseid. They ask
 * {@see course_entry::require_capability()}, which asks course entry before the capability; the fourth,
 * get_taught_courses, lists only courses in which the caller's enrolment is active.
 *
 * Each test runs the calls its case makes, in the case's order; {@see lapsed_staff_scripts_test} runs the cases
 * themselves, and {@see ajax_require_login_test} holds every case to that shape.
 *
 * The controls are the readers who must keep working: an active editing teacher, a category manager who
 * is not enrolled, and a teacher whose own enrolment lapsed but who also manages the category.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\course_entry
 * @covers     \interactivevideo_util::get_taught_courses
 */
final class lapsed_teacher_course_actions_test extends \advanced_testcase {
    /** @var string The capability set_defaults and delete_default ask. */
    private const MANAGE = 'mod/interactivevideo:manage';

    /** @var string The capability get_cm_by_courseid asks. */
    private const EDIT = 'mod/interactivevideo:edit';

    /** @var \stdClass The course. */
    private $course;

    /** @var \context_course Its context. */
    private $context;

    /**
     * A course with one saved default and one hidden interactive video.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $this->course = $this->getDataGenerator()->create_course();
        $this->context = \context_course::instance($this->course->id);
        $this->setAdminUser();
        \interactivevideo_util::save_defaults_for_course([['type' => 'richtext', 'xp' => 5]], (int) $this->course->id);
        $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'name' => 'Hidden video',
            'visible' => 0,
        ]);
        $this->setUser(null);
    }

    /**
     * The ways an enrolment stops granting access while its role stays.
     *
     * @return array The way, keyed by case name.
     */
    public static function lapse_provider(): array {
        return [
            'suspended' => ['suspended'],
            'ended, status still active' => ['ended'],
        ];
    }

    /**
     * Let a user's manual enrolment in a course lapse, through core's own write.
     *
     * @param \stdClass $user The enrolled user.
     * @param \stdClass $course The course.
     * @param string $how 'suspended' or 'ended'.
     * @return void
     */
    private function lapse(\stdClass $user, \stdClass $course, string $how): void {
        global $DB;

        $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        if ($how === 'suspended') {
            enrol_get_plugin('manual')->update_user_enrol($manual, (int) $user->id, ENROL_USER_SUSPENDED);
            return;
        }
        enrol_get_plugin('manual')->update_user_enrol(
            $manual,
            (int) $user->id,
            ENROL_USER_ACTIVE,
            time() - 30 * DAYSECS,
            time() - DAYSECS
        );
    }

    /**
     * An editing teacher of the course whose own enrolment has lapsed, logged in.
     *
     * The preconditions are asserted, because the defect lies in the gap between them: the role, and
     * with it both capabilities, survives, while the enrolment grants no access.
     *
     * @param string $how 'suspended' or 'ended'.
     * @return \stdClass The teacher.
     */
    private function lapsed_teacher(string $how): \stdClass {
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->lapse($teacher, $this->course, $how);
        $this->setUser($teacher);

        $this->assertTrue(has_capability(self::MANAGE, $this->context), 'the role, and :manage with it, survives');
        $this->assertTrue(has_capability(self::EDIT, $this->context), 'the role, and :edit with it, survives');
        $this->assertTrue(is_enrolled($this->context, null, '', false), 'still enrolled');
        $this->assertFalse(is_enrolled($this->context, null, '', true), 'but with no access');

        return $teacher;
    }

    /**
     * The calls of ajax.php's set_defaults case, in its order.
     *
     * @param int $courseid The posted course.
     * @param array $defaults The posted rows.
     * @return array The saved rows.
     */
    private function set_defaults(int $courseid, array $defaults): array {
        course_entry::require_capability($courseid, self::MANAGE);
        return \interactivevideo_util::save_defaults_for_course($defaults, $courseid);
    }

    /**
     * The calls of ajax.php's delete_default case, in its order.
     *
     * @param int $courseid The posted course.
     * @param string $type The posted interaction type.
     * @return void
     */
    private function delete_default(int $courseid, string $type): void {
        course_entry::require_capability($courseid, self::MANAGE);
        \interactivevideo_util::delete_default($courseid, $type);
    }

    /**
     * The calls of ajax.php's get_cm_by_courseid case, in its order.
     *
     * @param int $courseid The posted course.
     * @return array The names of the course's interactive videos.
     */
    private function activities(int $courseid): array {
        course_entry::require_capability($courseid, self::EDIT);
        return array_column(\interactivevideo_util::get_cm_by_courseid($courseid), 'name');
    }

    /**
     * The course's saved defaults, as type => xp.
     *
     * @return array
     */
    private function defaults(): array {
        global $DB;

        return array_map(
            'intval',
            $DB->get_records_menu('interactivevideo_defaults', ['courseid' => $this->course->id], 'type', 'type, xp')
        );
    }

    /**
     * Run a call that must be refused at course entry, and say whether it was.
     *
     * @param callable $call The call.
     * @return bool True when it threw core's require_login refusal.
     */
    private function refused(callable $call): bool {
        try {
            $call();
        } catch (\require_login_exception $e) {
            return true;
        }
        return false;
    }

    /**
     * A lapsed teacher saves no default: the refusal comes before the write, and the rows stay.
     *
     * Changes that must make it fail: the rule deciding on the capability alone, or counting an
     * enrolment that is suspended or out of its dates (gates K22A, K22B).
     *
     * @param string $how The way the enrolment lapsed.
     * @return void
     * @dataProvider lapse_provider
     */
    public function test_a_lapsed_teacher_saves_no_default(string $how): void {
        $this->lapsed_teacher($how);

        $refused = $this->refused(fn() => $this->set_defaults(
            (int) $this->course->id,
            [['type' => 'richtext', 'xp' => 99], ['type' => 'chapter', 'xp' => 1]]
        ));

        $this->assertTrue($refused, 'a lapsed teacher was let through to the write');
        $this->assertSame(['richtext' => 5], $this->defaults());
    }

    /**
     * A lapsed teacher deletes no default.
     *
     * Changes that must make it fail: as for the save (gates K22A, K22B).
     *
     * @param string $how The way the enrolment lapsed.
     * @return void
     * @dataProvider lapse_provider
     */
    public function test_a_lapsed_teacher_deletes_no_default(string $how): void {
        $this->lapsed_teacher($how);

        $refused = $this->refused(fn() => $this->delete_default((int) $this->course->id, 'richtext'));

        $this->assertTrue($refused, 'a lapsed teacher was let through to the delete');
        $this->assertSame(['richtext' => 5], $this->defaults());
    }

    /**
     * A lapsed teacher is not told the course's interactive videos, the hidden one included.
     *
     * Changes that must make it fail: as for the save (gates K22A, K22B).
     *
     * @param string $how The way the enrolment lapsed.
     * @return void
     * @dataProvider lapse_provider
     */
    public function test_a_lapsed_teacher_lists_no_activity(string $how): void {
        $this->lapsed_teacher($how);

        $names = null;
        $refused = $this->refused(function () use (&$names) {
            $names = $this->activities((int) $this->course->id);
        });

        $this->assertTrue($refused, 'a lapsed teacher was let through to the list');
        $this->assertNull($names);
    }

    /**
     * The control: an editing teacher whose enrolment is active saves, deletes and lists.
     *
     * Changes that must make it fail: the rule refusing everybody, or asking more than an active
     * enrolment and the capability.
     *
     * @return void
     */
    public function test_an_active_teacher_saves_deletes_and_lists(): void {
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);

        $this->set_defaults((int) $this->course->id, [['type' => 'richtext', 'xp' => 99], ['type' => 'chapter', 'xp' => 1]]);
        $this->assertSame(['chapter' => 1, 'richtext' => 99], $this->defaults());

        $this->delete_default((int) $this->course->id, 'chapter');
        $this->assertSame(['richtext' => 99], $this->defaults());

        $this->assertSame(['Hidden video'], $this->activities((int) $this->course->id));
    }

    /**
     * The control: a manager of the course's category, enrolled nowhere, has no enrolment to have lapsed.
     *
     * Changes that must make it fail: the rule asking for an enrolment instead of course entry, which a
     * holder of moodle/course:view has without one.
     *
     * @return void
     */
    public function test_a_category_manager_without_an_enrolment_is_admitted(): void {
        global $DB;

        $manager = $this->getDataGenerator()->create_user();
        role_assign(
            $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST),
            $manager->id,
            \context_coursecat::instance($this->course->category)
        );
        $this->setUser($manager);
        $this->assertFalse(is_enrolled($this->context, null, '', false), 'not enrolled at all');

        $this->set_defaults((int) $this->course->id, [['type' => 'richtext', 'xp' => 42]]);

        $this->assertSame(['richtext' => 42], $this->defaults());
        $this->assertSame(['Hidden video'], $this->activities((int) $this->course->id));
    }

    /**
     * The control: a lapsed teacher who also manages the category enters by that role, as core lets them.
     *
     * Changes that must make it fail: the rule refusing on the lapsed enrolment row alone, without
     * asking whether the reader enters the course another way.
     *
     * @param string $how The way the enrolment lapsed.
     * @return void
     * @dataProvider lapse_provider
     */
    public function test_a_lapsed_teacher_who_manages_the_category_is_admitted(string $how): void {
        global $DB;

        $teacher = $this->lapsed_teacher($how);
        role_assign(
            $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST),
            $teacher->id,
            \context_coursecat::instance($this->course->category)
        );

        $this->set_defaults((int) $this->course->id, [['type' => 'richtext', 'xp' => 42]]);

        $this->assertSame(['richtext' => 42], $this->defaults());
    }

    /**
     * Course entry does not replace the capability: an active learner is refused by it.
     *
     * Changes that must make it fail: the rule returning once the reader may enter the course (gate K22C).
     *
     * @return void
     */
    public function test_an_active_learner_is_refused_by_the_capability(): void {
        $learner = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($learner);

        try {
            $this->set_defaults((int) $this->course->id, [['type' => 'richtext', 'xp' => 99]]);
            $this->fail('a learner saved a course default');
        } catch (\required_capability_exception $e) {
            $this->assertSame(['richtext' => 5], $this->defaults());
        }

        $this->expectException(\required_capability_exception::class);
        $this->activities((int) $this->course->id);
    }

    /**
     * A session logged in as somebody for one course acts on no other, though they teach both.
     *
     * The teacher enters both courses as staff, so only core's course login knows what refuses them. Changes that must
     * make it fail: the rule asking the staff half without require_login() (gate K22A).
     *
     * @return void
     */
    public function test_a_session_logged_in_as_somebody_for_another_course_is_refused(): void {
        $other = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->getDataGenerator()->enrol_user($teacher->id, $other->id, 'editingteacher');
        $this->setAdminUser();
        \core\session\manager::loginas((int) $teacher->id, \context_course::instance($other->id));
        $this->assertTrue(\mod_interactivevideo\local\coursestaff::enters($this->course), 'the staff half admits them');

        try {
            $this->set_defaults((int) $this->course->id, [['type' => 'richtext', 'xp' => 99]]);
            $this->fail('a session of another course saved a default');
        } catch (\moodle_exception $e) {
            $this->assertSame('loginasonecourse', $e->errorcode);
            $this->assertSame(['richtext' => 5], $this->defaults());
        }

        $this->assertSame($other->id, (string) course_entry::require_capability((int) $other->id, self::MANAGE)->instanceid);
    }

    /**
     * The rule answers with the context of the course it was asked about.
     *
     * @return void
     */
    public function test_the_rule_answers_with_the_course_context(): void {
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);

        $this->assertSame($this->context->id, course_entry::require_capability((int) $this->course->id, self::MANAGE)->id);
    }

    /**
     * "Courses I teach" leaves out a course in which the caller's enrolment lapsed, and keeps the others.
     *
     * Changes that must make it fail: the list built from role assignments, or from enrolments that are
     * suspended or out of their dates (gate K22D).
     *
     * @param string $how The way the enrolment lapsed.
     * @return void
     * @dataProvider lapse_provider
     */
    public function test_taught_courses_leave_out_a_lapsed_course(string $how): void {
        $kept = $this->getDataGenerator()->create_course(['fullname' => 'Still taught']);
        $teacher = $this->lapsed_teacher($how);
        $this->getDataGenerator()->enrol_user($teacher->id, $kept->id, 'editingteacher');

        $courses = \interactivevideo_util::get_taught_courses((int) $teacher->id);

        $this->assertSame([(int) $kept->id], array_map('intval', array_column($courses, 'id')));
        $this->assertSame('Still taught', $courses[0]->fullname);
        $this->assertSame($kept->shortname, $courses[0]->shortname);
    }

    /**
     * "Courses I teach" lists a course by the capability the next request asks, not by enrolment alone.
     *
     * Changes that must make it fail: the list keeping every course of an active enrolment (gate K22E).
     *
     * @return void
     */
    public function test_taught_courses_leave_out_a_course_the_caller_only_studies(): void {
        $studied = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->getDataGenerator()->enrol_user($teacher->id, $studied->id, 'student');
        $this->setUser($teacher);

        $courses = \interactivevideo_util::get_taught_courses((int) $teacher->id);

        $this->assertSame([(int) $this->course->id], array_map('intval', array_column($courses, 'id')));
    }

    /**
     * Every course "Courses I teach" offers is one whose activities the caller may then list.
     *
     * The import modal posts the chosen course straight to get_cm_by_courseid, so the two must agree.
     *
     * @return void
     */
    public function test_every_taught_course_can_be_listed(): void {
        $other = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->getDataGenerator()->enrol_user($teacher->id, $other->id, 'editingteacher');
        $this->setUser($teacher);

        $courses = \interactivevideo_util::get_taught_courses((int) $teacher->id);

        $this->assertCount(2, $courses);
        foreach ($courses as $course) {
            $this->assertIsArray($this->activities((int) $course->id));
        }
    }

    /**
     * A site administrator is still offered every course but the site's own.
     *
     * @return void
     */
    public function test_taught_courses_of_an_administrator_are_every_course(): void {
        $this->setAdminUser();

        $courses = \interactivevideo_util::get_taught_courses((int) get_admin()->id);

        $this->assertSame([(int) $this->course->id], array_map('intval', array_column($courses, 'id')));
    }
}
