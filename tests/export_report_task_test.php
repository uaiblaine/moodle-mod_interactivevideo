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

use mod_interactivevideo\local\report_export;
use mod_interactivevideo\task\export_report;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The background export decides again, when it runs, whether its requester may still read the report.
 *
 * Every refusal test has the same control, test_the_task_writes_the_file_and_notifies_the_requester,
 * where the same fixture with nothing withdrawn produces the file and the message. The metadata stays
 * in the class docblock because the plugin still supports 4.5, whose moodle-cs cannot see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\task\export_report
 */
final class export_report_task_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The course module of an activity in separate groups. */
    private $cm;

    /** @var \context_module Its context. */
    private $context;

    /** @var \stdClass An editing teacher, member of the group. */
    private $teacher;

    /** @var \stdClass A group of the course. */
    private $group;

    /**
     * A course with an activity in separate groups, a teacher in a group, and two students.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        $this->course = $generator->create_course();
        $instance = $generator->create_module('interactivevideo', [
            'course' => $this->course->id,
            'groupmode' => SEPARATEGROUPS,
        ]);
        $this->cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        $this->context = \context_module::instance($this->cm->id);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->group = $generator->create_group(['courseid' => $this->course->id]);
        $generator->create_group_member(['groupid' => $this->group->id, 'userid' => $this->teacher->id]);
        foreach (['Alves', 'Brito'] as $lastname) {
            $student = $generator->create_and_enrol($this->course, 'student', ['lastname' => $lastname]);
            $generator->create_group_member(['groupid' => $this->group->id, 'userid' => $student->id]);
        }
    }

    /**
     * The exports stored in the activity.
     *
     * @return \stored_file[]
     */
    private function stored_exports(): array {
        return get_file_storage()->get_area_files(
            $this->context->id,
            'mod_interactivevideo',
            report_export::FILEAREA,
            false,
            'id',
            false
        );
    }

    /**
     * Take a capability away from editing teachers in the activity.
     *
     * @param string $capability The capability.
     * @return void
     */
    private function prohibit(string $capability): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability($capability, CAP_PROHIBIT, $roleid, $this->context->id, true);
    }

    /**
     * A second click while the first export waits queues nothing.
     *
     * @return void
     */
    public function test_a_waiting_export_is_not_queued_twice(): void {
        global $DB;
        $userid = (int) $this->teacher->id;

        $this->assertTrue(export_report::queue($this->cm, (int) $this->group->id, 'csv', $userid));
        $this->assertFalse(export_report::queue($this->cm, (int) $this->group->id, 'csv', $userid));
        $this->assertTrue(export_report::queue($this->cm, (int) $this->group->id, 'excel', $userid), 'control: another format');
        $this->assertSame(2, $DB->count_records('task_adhoc', ['classname' => '\\' . export_report::class]));
    }

    /**
     * The task writes the export for its requester and tells them where it is.
     *
     * @return void
     */
    public function test_the_task_writes_the_file_and_notifies_the_requester(): void {
        export_report::queue($this->cm, (int) $this->group->id, 'csv', (int) $this->teacher->id);
        $sink = $this->redirectMessages();

        $this->expectOutputRegex('/written for user ' . $this->teacher->id . '/');
        $this->runAdhocTasks(export_report::class);

        $files = $this->stored_exports();
        $this->assertCount(1, $files);
        $file = reset($files);
        $this->assertSame((int) $this->teacher->id, (int) $file->get_userid());
        $this->assertStringContainsString('Brito', $file->get_content());

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $message = reset($messages);
        $this->assertSame((int) $this->teacher->id, (int) $message->useridto);
        $this->assertSame('mod_interactivevideo', $message->component);
        $this->assertSame('reportexport', $message->eventtype);
        $this->assertStringContainsString(
            '/pluginfile.php/' . $this->context->id . '/mod_interactivevideo/reportexport/',
            $message->contexturl
        );
    }

    /**
     * A requester who lost viewreport since the click gets no file.
     *
     * @return void
     */
    public function test_a_requester_without_viewreport_gets_nothing(): void {
        export_report::queue($this->cm, (int) $this->group->id, 'csv', (int) $this->teacher->id);
        $this->prohibit('mod/interactivevideo:viewreport');
        $sink = $this->redirectMessages();

        $this->expectOutputRegex('/may no longer read this report/');
        $this->runAdhocTasks(export_report::class);

        $this->assertSame([], $this->stored_exports());
        $this->assertSame([], $sink->get_messages());
    }

    /**
     * A requester whose enrolment was suspended keeps the capability and still gets no file.
     *
     * @return void
     */
    public function test_a_suspended_requester_gets_nothing(): void {
        global $DB;
        export_report::queue($this->cm, (int) $this->group->id, 'csv', (int) $this->teacher->id);
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->teacher->id]);
        $this->assertTrue(has_capability('mod/interactivevideo:viewreport', $this->context, $this->teacher->id));

        $this->expectOutputRegex('/may no longer read this report/');
        $this->runAdhocTasks(export_report::class);

        $this->assertSame([], $this->stored_exports());
    }

    /**
     * A requester who can no longer see the hidden activity gets no file.
     *
     * @return void
     */
    public function test_a_requester_who_cannot_see_the_activity_gets_nothing(): void {
        export_report::queue($this->cm, (int) $this->group->id, 'csv', (int) $this->teacher->id);
        set_coursemodule_visible($this->cm->id, 0);
        $this->prohibit('moodle/course:viewhiddenactivities');
        $this->assertTrue(has_capability('mod/interactivevideo:viewreport', $this->context, $this->teacher->id));

        $this->expectOutputRegex('/may no longer read this report/');
        $this->runAdhocTasks(export_report::class);

        $this->assertSame([], $this->stored_exports());
    }

    /**
     * A requester who left the group, without access to all groups, gets no file of it.
     *
     * @return void
     */
    public function test_a_group_the_requester_may_no_longer_see(): void {
        export_report::queue($this->cm, (int) $this->group->id, 'csv', (int) $this->teacher->id);
        $this->prohibit('moodle/site:accessallgroups');
        groups_remove_member($this->group->id, $this->teacher->id);

        $this->expectOutputRegex('/invalidgroupid; nothing exported/');
        $this->runAdhocTasks(export_report::class);

        $this->assertSame([], $this->stored_exports());
    }

    /**
     * The task answers only for its requester, even when something runs it as someone else.
     *
     * @return void
     */
    public function test_the_task_runs_only_as_its_requester(): void {
        $task = new export_report();
        $task->set_userid((int) $this->teacher->id);
        $task->set_custom_data(['cmid' => (int) $this->cm->id, 'groupid' => 0, 'format' => 'csv']);
        $this->setAdminUser();

        $this->expectOutputRegex('/not running as its requester/');
        $task->execute();

        $this->assertSame([], $this->stored_exports());
    }

    /**
     * An activity deleted since the click ends the task quietly.
     *
     * @return void
     */
    public function test_a_deleted_activity_ends_the_task(): void {
        $task = new export_report();
        $task->set_userid((int) $this->teacher->id);
        $task->set_custom_data(['cmid' => (int) $this->cm->id + 1000, 'groupid' => 0, 'format' => 'csv']);
        $this->setUser($this->teacher);

        $this->expectOutputRegex('/the activity no longer exists/');
        $task->execute();
    }
}
