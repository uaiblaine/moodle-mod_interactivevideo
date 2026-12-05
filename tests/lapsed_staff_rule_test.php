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
use mod_interactivevideo\local\course_entry;
use mod_interactivevideo\local\coursestaff;
use mod_interactivevideo\tests\fixtures\lapsed_staff_fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once(__DIR__ . '/fixtures/lapsed_staff_fixtures.php');

/**
 * The staff rule, and the doors that ask it, refuse a teacher whose own enrolment lapsed in a guest-open course.
 *
 * Every refusal starts from the convenient facts answering yes (the capability, can_access_course(..., true)) and
 * ends with state unchanged; its control is the same call accepted once the enrolment is active again. The doors
 * here are entered for real where they are functions, forms or services; ajax.php and plugins/iframe/ajax.php are
 * scripts PHPUnit cannot run, so their tests run the calls the case makes, in its order, and pin the case's text.
 * {@see every_staff_door_test} holds every other staff read of the tree to the same rule.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(coursestaff::class)]
#[CoversClass(course_entry::class)]
#[CoversClass(report_helper::class)]
#[CoversClass(\mod_interactivevideo\form\settings_form::class)]
#[CoversClass(\mod_interactivevideo\external\get_report_page::class)]
#[CoversMethod(\interactivevideo_util::class, 'resolve_preview')]
final class lapsed_staff_rule_test extends \advanced_testcase {
    use lapsed_staff_fixtures;

    /** @var string The authoring capability of an activity. */
    private const EDIT = 'mod/interactivevideo:edit';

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
     * A course with one interactive video, and the video's module context.
     *
     * @return array [\stdClass $course, \stdClass $instance, \context_module $context]
     */
    private function video_course(): array {
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $course->id]);
        return [$course, $instance, \context_module::instance($instance->cmid)];
    }

    /**
     * The code of one case of ajax.php, up to the next case.
     *
     * @param string $action The action.
     * @return string
     */
    private function ajax_case(string $action): string {
        global $CFG;
        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        // The last case ends at the brace that closes the switch.
        $this->assertSame(1, preg_match("/\n    case '" . $action . "':(.*?)\n(?:    case '|    default:|\})/s", $ajax, $case));
        return $case[1];
    }

    /**
     * The rule refuses a lapsed teacher in an activity and in its course, and admits them once active again.
     *
     * Changes that must make it fail: the rule deciding on the capability alone, or on can_access_course().
     *
     * @return void
     */
    public function test_the_rule_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        $this->resetAfterTest();
        [$course, , $context] = $this->video_course();
        $coursecontext = \context_course::instance($course->id);
        $teacher = $this->lapsed_teacher($course, self::EDIT, $context);

        $this->assertSame('requireloginerror', $this->answer(fn() => coursestaff::require_staff($context, self::EDIT)));
        $this->assertSame(
            'requireloginerror',
            $this->answer(fn() => coursestaff::require_staff($coursecontext, 'mod/interactivevideo:manage'))
        );
        $this->assertFalse(coursestaff::is_staff($context, self::EDIT));
        $this->assertFalse(coursestaff::is_staff($coursecontext, ['mod/interactivevideo:manage', self::EDIT]));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer(fn() => coursestaff::require_staff($context, self::EDIT)));
        $this->assertSame(
            'allowed',
            $this->answer(fn() => coursestaff::require_staff($coursecontext, 'mod/interactivevideo:manage'))
        );
        $this->assertTrue(coursestaff::is_staff($context, self::EDIT));
        $this->assertTrue(coursestaff::is_staff($coursecontext, ['mod/interactivevideo:manage', self::EDIT]));
    }

    /**
     * An active learner is refused by the capability, as every door refused them before the rule.
     *
     * @return void
     */
    public function test_the_rule_asks_the_capability_first(): void {
        $this->resetAfterTest();
        [$course, , $context] = $this->video_course();
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'student'));
        $this->assertTrue(coursestaff::enters($course), 'the learner enters the course');

        $this->assertSame('nopermissions', $this->answer(fn() => coursestaff::require_staff($context, self::EDIT)));
        $this->assertSame(
            'nopermissions',
            $this->answer(fn() => coursestaff::require_staff($context, ['mod/interactivevideo:viewreport', self::EDIT]))
        );
        $this->assertFalse(coursestaff::is_staff($context, self::EDIT));
    }

    /**
     * A manager of the category, enrolled nowhere, is staff in its courses: viewing the course is a way in.
     *
     * Changes that must make it fail: the rule asking for an enrolment instead of enters().
     *
     * @return void
     */
    public function test_a_category_manager_without_an_enrolment_is_staff(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , $context] = $this->video_course();
        $manager = $this->getDataGenerator()->create_user();
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($managerrole, $manager->id, \context_coursecat::instance((int) $course->category)->id);
        $this->setUser($manager);
        $this->assertFalse(is_enrolled(\context_course::instance($course->id), null, '', false));

        $this->assertTrue(coursestaff::is_staff($context, self::EDIT));
        $this->assertSame('allowed', $this->answer(fn() => coursestaff::require_staff($context, self::EDIT)));
    }

    /**
     * A hidden course is entered as staff only with viewhiddencourses, as core lists and opens it.
     *
     * Changes that must make it fail: enters() reading the enrolment without the course's visibility.
     *
     * @return void
     */
    public function test_a_hidden_course_is_not_entered_without_viewhiddencourses(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, , $context] = $this->video_course();
        $coursecontext = \context_course::instance($course->id);
        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $editingteacher = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/course:viewhiddencourses', CAP_PROHIBIT, $editingteacher, $coursecontext->id);
        $this->assertTrue(coursestaff::is_staff($context, self::EDIT), 'the control: a visible course is entered');

        $DB->set_field('course', 'visible', 0, ['id' => $course->id]);
        $course = get_course($course->id);
        $this->assertTrue(is_enrolled($coursecontext, null, '', true), 'the enrolment is active');
        $this->assertTrue(has_capability(self::EDIT, $context), 'the capability is held');
        $this->assertFalse(coursestaff::enters($course));
        $this->assertSame('requireloginerror', $this->answer(fn() => coursestaff::require_staff($context, self::EDIT)));

        unassign_capability('moodle/course:viewhiddencourses', $editingteacher, $coursecontext->id);
        $this->assertTrue(coursestaff::enters($course), 'the control: viewhiddencourses enters the hidden course');
    }

    /**
     * Above every course the capability alone decides: a category role has no enrolment to lapse.
     *
     * @return void
     */
    public function test_a_category_context_asks_the_capability_alone(): void {
        global $DB;
        $this->resetAfterTest();
        [$course] = $this->video_course();
        $category = \context_coursecat::instance((int) $course->category);

        $this->setUser($this->getDataGenerator()->create_and_enrol($course, 'editingteacher'));
        $this->assertSame(
            'nopermissions',
            $this->answer(fn() => coursestaff::require_staff($category, 'mod/interactivevideo:addinstance'))
        );

        $manager = $this->getDataGenerator()->create_user();
        $managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($managerrole, $manager->id, $category->id);
        $this->setUser($manager);
        $this->assertTrue(coursestaff::is_staff($category, 'mod/interactivevideo:addinstance'));
        $this->assertSame(
            'allowed',
            $this->answer(fn() => coursestaff::require_staff($category, 'mod/interactivevideo:addinstance'))
        );
    }

    /**
     * The iframe editor's lookups refuse a lapsed teacher in the activity they name.
     *
     * plugins/iframe/ajax.php calls require_entry_as_staff() on the posted context before any action; this is that
     * call on a module context. Changes that must make it fail: the module branch losing the rule, or the script
     * going back to a bare capability (the pin below).
     *
     * @return void
     */
    public function test_an_authoring_entry_in_an_activity_refuses_a_lapsed_teacher(): void {
        global $CFG;
        $this->resetAfterTest();
        [$course, , $context] = $this->video_course();
        $teacher = $this->lapsed_teacher($course, self::EDIT, $context);

        $this->assertSame('requireloginerror', $this->answer(fn() => coursestaff::require_entry_as_staff($context, self::EDIT)));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer(fn() => coursestaff::require_entry_as_staff($context, self::EDIT)));

        $script = file_get_contents($CFG->dirroot . '/mod/interactivevideo/plugins/iframe/ajax.php');
        $entry = strpos($script, "coursestaff::require_entry_as_staff(\$context, 'mod/interactivevideo:edit');");
        $this->assertNotFalse($entry, 'the iframe script enters through the rule');
        $this->assertLessThan(strpos($script, 'switch ($action)'), $entry, 'before any action');
    }

    /**
     * A new activity's lookups (get_from_url, get_vdocipher) refuse a lapsed teacher in the course they name.
     *
     * Both cases call require_entry_as_staff() on a course or category context; this is that call on a course.
     * Changes that must make it fail: the course branch asking the capability alone, as both did.
     *
     * @return void
     */
    public function test_an_authoring_entry_in_a_course_refuses_a_lapsed_teacher(): void {
        $this->resetAfterTest();
        [$course] = $this->video_course();
        $context = \context_course::instance($course->id);
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:addinstance');

        $this->assertSame(
            'requireloginerror',
            $this->answer(fn() => coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance'))
        );

        $this->reactivate($teacher, $course);
        $this->assertSame(
            'allowed',
            $this->answer(fn() => coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance'))
        );

        foreach (['get_from_url', 'get_vdocipher'] as $action) {
            $this->assertStringContainsString(
                "coursestaff::require_entry_as_staff(\$context, 'mod/interactivevideo:addinstance');",
                $this->ajax_case($action),
                "'$action' enters a course or category through the rule"
            );
            $this->assertStringNotContainsString(
                "require_capability('mod/interactivevideo:addinstance'",
                $this->ajax_case($action)
            );
        }
    }

    /**
     * An authoring entry in a category asks the category's visibility as well as the capability.
     *
     * The holder's role is assigned at a hidden category and the role has no moodle/category:viewhiddencategories, so
     * the capability answers true where core would not list the category to them. Change that must make it fail: drop
     * the core_course_category::get() check from the category branch of require_entry_as_staff(). The control is the
     * same call once the category is shown.
     *
     * @return void
     */
    public function test_an_authoring_entry_in_a_hidden_category_is_refused(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $category = $generator->create_category(['visible' => 0]);
        $context = \context_coursecat::instance($category->id);
        $roleid = $generator->create_role();
        assign_capability('mod/interactivevideo:addinstance', CAP_ALLOW, $roleid, \context_system::instance()->id, true);
        $user = $generator->create_user();
        role_assign($roleid, $user->id, $context->id);
        $this->setUser($user);

        $this->assertTrue(has_capability('mod/interactivevideo:addinstance', $context), 'the convenient fact answers yes');
        $this->assertFalse(has_capability('moodle/category:viewhiddencategories', $context));
        $this->assertSame(
            'requireloginerror',
            $this->answer(fn() => coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance'))
        );

        // Without the capability the answer is the same for the hidden category as for a visible one.
        $stranger = $generator->create_user();
        $visible = \context_coursecat::instance($generator->create_category()->id);
        $this->setUser($stranger);
        $this->assertSame(
            'nopermissions',
            $this->answer(fn() => coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance'))
        );
        $this->assertSame(
            'nopermissions',
            $this->answer(fn() => coursestaff::require_entry_as_staff($visible, 'mod/interactivevideo:addinstance'))
        );
        $this->setUser($user);

        \core_course_category::get($category->id, MUST_EXIST, true)->show();
        $this->assertSame(
            'allowed',
            $this->answer(fn() => coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance'))
        );
    }

    /**
     * An authoring entry names a module, a course or a category; any other level is refused, even to an administrator.
     *
     * @return void
     */
    public function test_an_authoring_entry_refuses_other_context_levels(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->assertSame(
            'invalidcontext',
            $this->answer(fn() => coursestaff::require_entry_as_staff(\context_system::instance(), self::EDIT))
        );
        $this->assertSame(
            'invalidcontext',
            $this->answer(fn() => coursestaff::require_entry_as_staff(\context_user::instance(get_admin()->id), self::EDIT))
        );
    }

    /**
     * get_all_contenttypes enters the activity it names, and names nothing else.
     *
     * @return void
     */
    public function test_the_content_type_list_enters_an_activity(): void {
        $case = $this->ajax_case('get_all_contenttypes');
        $level = strpos($case, 'if ($context->contextlevel != CONTEXT_MODULE) {');
        $login = strpos($case, 'require_login($typescm->course, false, $typescm);');
        $read = strpos($case, 'get_all_activitytypes(');
        $this->assertNotFalse($level);
        $this->assertNotFalse($login);
        $this->assertTrue($level < $login && $login < $read);
    }

    /**
     * set_defaults writes no default for a lapsed teacher admitted as a guest.
     *
     * Changes that must make it fail: course_entry asking the capability alone after require_login().
     *
     * @return void
     */
    public function test_set_defaults_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        global $DB;
        $this->resetAfterTest();
        [$course] = $this->video_course();
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:manage');
        $save = function () use ($course) {
            course_entry::require_capability((int) $course->id, 'mod/interactivevideo:manage');
            \interactivevideo_util::save_defaults_for_course([['type' => 'richtext', 'xp' => 7]], (int) $course->id);
        };

        $this->assertSame('requireloginerror', $this->answer($save));
        $this->assertSame(0, $DB->count_records('interactivevideo_defaults', ['courseid' => $course->id]));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer($save));
        $this->assertSame(1, $DB->count_records('interactivevideo_defaults', ['courseid' => $course->id]));
    }

    /**
     * delete_item leaves the interaction of a lapsed teacher's activity in place.
     *
     * The calls of ajax.php's case, in its order, then the delete they guard; the pin below holds the case to them.
     *
     * @return void
     */
    public function test_delete_item_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $context] = $this->video_course();
        $item = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item($instance);
        $teacher = $this->lapsed_teacher($course, self::EDIT, $context);
        $delete = function () use ($item, $DB) {
            [, $cm, $modulecontext] = \interactivevideo_util::resolve_item_context($item->id);
            require_login($cm->course, false, $cm);
            coursestaff::require_staff($modulecontext, 'mod/interactivevideo:edit');
            $DB->delete_records('interactivevideo_items', ['id' => $item->id]);
        };

        $this->assertSame('requireloginerror', $this->answer($delete));
        $this->assertTrue($DB->record_exists('interactivevideo_items', ['id' => $item->id]));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer($delete));
        $this->assertFalse($DB->record_exists('interactivevideo_items', ['id' => $item->id]));

        $case = $this->ajax_case('delete_item');
        $login = strpos($case, 'require_login($cm->course, false, $cm);');
        $rule = strpos($case, "coursestaff::require_staff(\$modulecontext, 'mod/interactivevideo:edit');");
        $write = strpos($case, "\$DB->delete_records('interactivevideo_items'");
        $this->assertNotFalse($login);
        $this->assertNotFalse($rule);
        $this->assertTrue($login < $rule && $rule < $write, 'the case enters, asks the rule, then deletes');
    }

    /**
     * The course settings form is not opened for a lapsed teacher: core's dynamic form submission asks its access.
     *
     * Changes that must make it fail: check_access_for_dynamic_submission() asking the capability alone.
     *
     * @return void
     */
    public function test_the_settings_form_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        $this->resetAfterTest();
        [$course] = $this->video_course();
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:manage');
        $data = ['contextid' => \context_course::instance($course->id)->id, 'courseid' => $course->id, 'id' => 0];
        $build = fn() => new \mod_interactivevideo\form\settings_form(null, null, 'post', '', null, true, $data, true);

        $this->assertSame('requireloginerror', $this->answer($build));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer($build));
    }

    /**
     * The report's paging service answers no row to a lapsed teacher.
     *
     * Changes that must make it fail: the service asking viewreport alone after validate_context().
     *
     * @return void
     */
    public function test_the_report_service_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        $this->resetAfterTest();
        [$course, $instance, $context] = $this->video_course();
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:viewreport', $context);

        $_POST['sesskey'] = sesskey();
        $refused = external_api::call_external_function('mod_interactivevideo_get_report_page', ['cmid' => (int) $instance->id]);
        $this->assertTrue($refused['error']);
        $this->assertSame('requireloginerror', $refused['exception']->errorcode);

        $this->reactivate($teacher, $course);
        $_POST['sesskey'] = sesskey();
        $answered = external_api::call_external_function('mod_interactivevideo_get_report_page', ['cmid' => (int) $instance->id]);
        $this->assertFalse($answered['error'], json_encode($answered['exception'] ?? null));
    }

    /**
     * The report page is not opened for a lapsed teacher.
     *
     * Changes that must make it fail: report_helper::validate_access() asking viewreport alone.
     *
     * @return void
     */
    public function test_the_report_page_refuses_a_lapsed_teacher_let_in_as_a_guest(): void {
        $this->resetAfterTest();
        [$course, $instance, $context] = $this->video_course();
        $cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $teacher = $this->lapsed_teacher($course, 'mod/interactivevideo:viewreport', $context);
        $open = fn() => report_helper::validate_access('mod_interactivevideo', $context, $course, $cm);

        $this->assertSame('requireloginerror', $this->answer($open));

        $this->reactivate($teacher, $course);
        $this->assertSame('allowed', $this->answer($open));
    }

    /**
     * Preview, which records no view and no progress, is not granted to a lapsed teacher.
     *
     * A boolean door: the rule's twin decides it. Changes that must make it fail: resolve_preview() asking the
     * capabilities alone.
     *
     * @return void
     */
    public function test_preview_is_not_granted_to_a_lapsed_teacher(): void {
        $this->resetAfterTest();
        [$course, , $context] = $this->video_course();
        $teacher = $this->lapsed_teacher($course, self::EDIT, $context);

        $this->assertFalse(\interactivevideo_util::resolve_preview(true, $context));

        $this->reactivate($teacher, $course);
        $this->assertTrue(\interactivevideo_util::resolve_preview(true, $context));
    }
}
