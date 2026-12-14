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

namespace mod_interactivevideo\local\watch;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_interactivevideo\privacy\provider;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The viewing sessions and watch summaries under the Privacy API.
 *
 * Rows are written as the recorder writes them; every deletion has a control that stays (another user, another
 * activity).
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(privacy::class)]
#[CoversClass(provider::class)]
final class privacy_test extends \core_privacy\tests\provider_testcase {
    /** @var \context_module The activity. */
    private \context_module $context;

    /** @var \context_module Another activity of the same course. */
    private \context_module $othercontext;

    /** @var \stdClass The subject. */
    private \stdClass $student;

    /** @var \stdClass Another learner. */
    private \stdClass $classmate;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->context = \context_module::instance($generator->create_module('interactivevideo', ['course' => $course->id])->cmid);
        $this->othercontext = \context_module::instance(
            $generator->create_module('interactivevideo', ['course' => $course->id])->cmid
        );
        $this->student = $generator->create_and_enrol($course, 'student');
        $this->classmate = $generator->create_and_enrol($course, 'student');
    }

    /**
     * A session and a summary of a user in an activity, as the recorder leaves them after one beat.
     *
     * @param \stdClass $user The user.
     * @param \context_module $context The activity.
     * @return void
     */
    private function watched(\stdClass $user, \context_module $context): void {
        global $DB;
        $now = time();
        $guid = '0f0e0d0c-0b0a-4909-8807-060504030201';
        $DB->insert_record(recorder::SESSIONS, (object) ['sessionkey' => bin2hex(random_bytes(32)), 'userid' => $user->id,
            'cmid' => $context->instanceid, 'libraryid' => '12345', 'guid' => $guid, 'length' => 60, 'ranges' => '[[0,12.5]]',
            'credited' => 12.5, 'dropped' => 3, 'timestart' => $now - 20, 'timelastbeat' => $now, 'timeexpires' => $now + 7200]);
        $DB->insert_record(recorder::SUMMARIES, (object) ['userid' => $user->id, 'cmid' => $context->instanceid,
            'guid' => $guid, 'length' => 60, 'ranges' => '[[0,12.5]]', 'watched' => 12.5, 'allowance' => 0,
            'allowanceat' => $now, 'timecreated' => $now - 20, 'timemodified' => $now]);
    }

    /**
     * How many rows of both tables a user has in an activity.
     *
     * @param \stdClass $user The user.
     * @param \context_module $context The activity.
     * @return int
     */
    private function rows(\stdClass $user, \context_module $context): int {
        global $DB;
        $where = ['userid' => $user->id, 'cmid' => $context->instanceid];
        return $DB->count_records(recorder::SESSIONS, $where) + $DB->count_records(recorder::SUMMARIES, $where);
    }

    public function test_every_column_is_declared(): void {
        global $DB;
        $declared = [];
        foreach (provider::get_metadata(new collection('mod_interactivevideo'))->get_collection() as $item) {
            if ($item instanceof database_table) {
                $declared[$item->get_name()] = $item->get_privacy_fields();
            }
        }
        foreach ([recorder::SESSIONS, recorder::SUMMARIES] as $table) {
            $this->assertArrayHasKey($table, $declared);
            $columns = array_diff(array_keys($DB->get_columns($table)), ['id']);
            $this->assertEqualsCanonicalizing($columns, array_keys($declared[$table]), $table);
            foreach ($declared[$table] as $stringid) {
                $this->assertTrue(get_string_manager()->string_exists($stringid, 'mod_interactivevideo'), $stringid);
            }
        }
        $this->assertTrue((new \core_privacy\manager())->component_is_compliant('mod_interactivevideo'));
    }

    public function test_contexts_users_and_export(): void {
        $this->watched($this->student, $this->context);
        $this->watched($this->classmate, $this->othercontext);

        $contexts = array_map('intval', provider::get_contexts_for_userid((int) $this->student->id)->get_contextids());
        $this->assertContains($this->context->id, $contexts);
        $this->assertNotContains($this->othercontext->id, $contexts);

        $userlist = new userlist($this->context, 'mod_interactivevideo');
        provider::get_users_in_context($userlist);
        $this->assertSame([(int) $this->student->id], array_map('intval', $userlist->get_userids()));

        provider::export_user_data(new approved_contextlist($this->student, 'mod_interactivevideo', [$this->context->id]));
        $data = writer::with_context($this->context)->get_data([get_string('privacy:watch', 'mod_interactivevideo')]);
        $this->assertSame(12.5, $data->watched);
        $this->assertSame([[0.0, 12.5]], $data->ranges);
        $this->assertCount(1, $data->sessions);
        $this->assertSame(3.0, $data->sessions[0]['dropped']);
        $this->assertArrayNotHasKey('sessionkey', $data->sessions[0]);
        $this->assertFalse(writer::with_context($this->othercontext)->has_any_data());
    }

    public function test_delete_data_for_user(): void {
        $this->watched($this->student, $this->context);
        $this->watched($this->student, $this->othercontext);
        $this->watched($this->classmate, $this->context);

        provider::delete_data_for_user(new approved_contextlist($this->student, 'mod_interactivevideo', [$this->context->id]));

        $this->assertSame(0, $this->rows($this->student, $this->context));
        $this->assertSame(2, $this->rows($this->student, $this->othercontext), 'control: another activity');
        $this->assertSame(2, $this->rows($this->classmate, $this->context), 'control: another user');
    }

    public function test_delete_data_for_users(): void {
        $this->watched($this->student, $this->context);
        $this->watched($this->classmate, $this->context);
        $this->watched($this->student, $this->othercontext);

        provider::delete_data_for_users(new approved_userlist($this->context, 'mod_interactivevideo', [(int) $this->student->id]));

        $this->assertSame(0, $this->rows($this->student, $this->context));
        $this->assertSame(2, $this->rows($this->classmate, $this->context), 'control: not in the list');
        $this->assertSame(2, $this->rows($this->student, $this->othercontext), 'control: another activity');
    }

    public function test_delete_data_for_all_users_in_context(): void {
        $this->watched($this->student, $this->context);
        $this->watched($this->classmate, $this->context);
        $this->watched($this->student, $this->othercontext);

        provider::delete_data_for_all_users_in_context($this->context);

        $this->assertSame(0, $this->rows($this->student, $this->context) + $this->rows($this->classmate, $this->context));
        $this->assertSame(2, $this->rows($this->student, $this->othercontext), 'control: another activity');
    }
}
