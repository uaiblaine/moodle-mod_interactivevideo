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

namespace mod_interactivevideo\external;

use core_external\external_api;
use mod_interactivevideo\local\report_export;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * mod_interactivevideo_get_report_export_chunk hands the tab its export one keyset chunk at a time.
 *
 * Called through call_external_function(), so the parameter types, the session key and the returns
 * allowlist are core's own. Each refusal has a control that the same call succeeds for the right caller.
 * The metadata stays in the class docblock because the plugin still supports 4.5, whose moodle-cs cannot
 * see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\external\get_report_export_chunk
 * @covers     \mod_interactivevideo\local\report_export
 */
final class get_report_export_chunk_test extends \advanced_testcase {
    /** @var \stdClass The course, in separate groups mode. */
    private $course;

    /** @var \stdClass The activity instance. */
    private $instance;

    /** @var \stdClass A non-editing teacher, member of the own group only, without accessallgroups. */
    private $teacher;

    /** @var \stdClass An editing teacher, who holds accessallgroups. */
    private $editor;

    /** @var \stdClass The teacher's group, holding learners a and b. */
    private $owngroup;

    /** @var \stdClass Another group, holding learner c. */
    private $othergroup;

    /** @var array Learners a, b and c. */
    private $learners = [];

    /**
     * A separate-groups course with three learners in two groups, a teacher in one of them and an editor.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        set_config('reportfields', 'email,idnumber', 'mod_interactivevideo');
        // A report field reaches a viewer only as an identity field core shows them (report_field_visibility).
        set_config('showuseridentity', 'email,idnumber');

        $this->course = $generator->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $this->instance = $generator->create_module('interactivevideo', ['course' => $this->course->id]);
        $this->owngroup = $generator->create_group(['courseid' => $this->course->id]);
        $this->othergroup = $generator->create_group(['courseid' => $this->course->id]);

        foreach (['a' => 'Alves', 'b' => 'Brito', 'c' => 'Costa'] as $key => $lastname) {
            $this->learners[$key] = $generator->create_and_enrol($this->course, 'student', [
                'firstname' => strtoupper($key),
                'lastname' => $lastname,
                'idnumber' => 'ID-' . $key,
            ]);
        }
        // A non-editing teacher holds no accessallgroups, and is given the report here.
        $this->teacher = $generator->create_and_enrol($this->course, 'teacher');
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability(
            'mod/interactivevideo:viewreport',
            CAP_ALLOW,
            $teacherrole,
            \context_course::instance($this->course->id)->id
        );
        $this->editor = $generator->create_and_enrol($this->course, 'editingteacher');
        foreach (['a', 'b'] as $key) {
            $generator->create_group_member(['groupid' => $this->owngroup->id, 'userid' => $this->learners[$key]->id]);
        }
        $generator->create_group_member(['groupid' => $this->othergroup->id, 'userid' => $this->learners['c']->id]);
        $generator->create_group_member(['groupid' => $this->owngroup->id, 'userid' => $this->teacher->id]);
    }

    /**
     * resetAfterTest() does not restore superglobals: drop the sesskey the calls plant in $_POST.
     *
     * @return void
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Call the service as a user, as the report page's JavaScript does.
     *
     * @param \stdClass $user The caller.
     * @param array $args The arguments beyond instanceid.
     * @return array call_external_function()'s answer.
     */
    private function call(\stdClass $user, array $args = []): array {
        $this->setUser($user);
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function(
            'mod_interactivevideo_get_report_export_chunk',
            $args + ['instanceid' => (int) $this->instance->id],
            true
        );
    }

    /**
     * The error code of a refused call.
     *
     * @param array $result call_external_function()'s answer.
     * @return string
     */
    private function refusal(array $result): string {
        $this->assertTrue($result['error'], 'the call was answered');
        return (string) $result['exception']->errorcode;
    }

    /**
     * The data of an answered call.
     *
     * @param array $result call_external_function()'s answer.
     * @return array
     */
    private function data(array $result): array {
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return $result['data'];
    }

    /**
     * The user ids of an answered call's rows, in order: the id is each row's first cell.
     *
     * @param array $result call_external_function()'s answer.
     * @return array
     */
    private function ids(array $result): array {
        return array_map(fn($row) => (int) $row[0], $this->data($result)['rows']);
    }

    /**
     * A learner, who holds no viewreport, is refused; the teacher is the control.
     *
     * @return void
     */
    public function test_a_learner_without_viewreport_is_refused(): void {
        $this->assertSame('nopermissions', $this->refusal(
            $this->call($this->learners['a'], ['groupid' => (int) $this->owngroup->id])
        ));
        $this->assertSame(
            [(int) $this->learners['a']->id, (int) $this->learners['b']->id],
            $this->ids($this->call($this->teacher, ['groupid' => (int) $this->owngroup->id]))
        );
    }

    /**
     * A teacher whose enrolment is suspended still holds the role, and is refused at the course.
     *
     * @return void
     */
    public function test_a_suspended_teacher_is_refused(): void {
        global $DB;
        $this->assertCount(2, $this->ids($this->call($this->teacher, ['groupid' => (int) $this->owngroup->id])), 'control');

        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['userid' => $this->teacher->id]);
        $this->assertSame('requireloginerror', $this->refusal(
            $this->call($this->teacher, ['groupid' => (int) $this->owngroup->id])
        ));
    }

    /**
     * In separate groups, a teacher without accessallgroups exports their own group, never everyone or a
     * foreign group.
     *
     * @return void
     */
    public function test_separate_groups_refuse_a_foreign_group(): void {
        $this->assertSame('notingroup', $this->refusal($this->call($this->teacher, ['groupid' => 0])));
        $this->assertSame('invalidgroupid', $this->refusal(
            $this->call($this->teacher, ['groupid' => (int) $this->othergroup->id])
        ));

        // Controls: the own group answers with its members alone, and the editor reads the other group.
        $this->assertSame(
            [(int) $this->learners['a']->id, (int) $this->learners['b']->id],
            $this->ids($this->call($this->teacher, ['groupid' => (int) $this->owngroup->id]))
        );
        $this->assertSame(
            [(int) $this->learners['c']->id],
            $this->ids($this->call($this->editor, ['groupid' => (int) $this->othergroup->id]))
        );
    }

    /**
     * Every learner comes exactly once, in user id order, whatever the names; the headers, the file name
     * and the count come with the first chunk only, and the chunk holding the last learner says it is done.
     *
     * @return void
     */
    public function test_the_chunks_cover_the_population_once_in_id_order(): void {
        // First by name, last by id: the order is the id's.
        $late = $this->getDataGenerator()->create_and_enrol($this->course, 'student', [
            'firstname' => 'Aaron',
            'lastname' => 'Abreu',
        ]);
        $expected = [
            (int) $this->learners['a']->id,
            (int) $this->learners['b']->id,
            (int) $this->learners['c']->id,
            (int) $late->id,
        ];

        $first = $this->data($this->call($this->editor, ['cursor' => 0, 'chunksize' => 2]));
        $this->assertSame(array_slice($expected, 0, 2), array_map(fn($row) => (int) $row[0], $first['rows']));
        $this->assertFalse($first['done']);
        $this->assertSame($expected[1], $first['nextcursor']);
        $this->assertSame(4, $first['total']);
        $this->assertNotEmpty($first['columns']);
        $this->assertNotSame('', $first['filename']);

        // The population ends with this chunk, so it says so: no empty call follows.
        $second = $this->data($this->call($this->editor, ['cursor' => $first['nextcursor'], 'chunksize' => 2]));
        $this->assertSame(array_slice($expected, 2), array_map(fn($row) => (int) $row[0], $second['rows']));
        $this->assertTrue($second['done']);
        $this->assertSame($expected[3], $second['nextcursor']);
        $this->assertSame([], $second['columns']);
        $this->assertSame('', $second['filename']);
        $this->assertSame(0, $second['total']);

        // Every row has a cell per header.
        foreach (array_merge($first['rows'], $second['rows']) as $row) {
            $this->assertCount(count($first['columns']), $row);
        }

        // Control: one chunk large enough holds everyone and is done at once.
        $whole = $this->data($this->call($this->editor, ['chunksize' => 10]));
        $this->assertSame($expected, array_map(fn($row) => (int) $row[0], $whole['rows']));
        $this->assertTrue($whole['done']);
    }

    /**
     * A chunk is at most report_export::CHUNK_SIZE learners, whatever is asked; none and a negative cursor
     * are refused, since a limit of 0 would be the whole population.
     *
     * @return void
     */
    public function test_a_chunk_is_capped(): void {
        global $CFG, $DB;

        $this->assertSame('invalidparameter', $this->refusal($this->call($this->editor, ['chunksize' => 0])));
        $this->assertSame('invalidparameter', $this->refusal($this->call($this->editor, ['cursor' => -1])));

        // Learners beyond the cap, written in bulk: the population is the course's role assignments.
        $cap = report_export::CHUNK_SIZE;
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $contextid = \context_course::instance($this->course->id)->id;
        $users = [];
        for ($i = 0; $i < $cap; $i++) {
            $users[] = [
                'auth' => 'manual',
                'confirmed' => 1,
                'mnethostid' => $CFG->mnet_localhost_id,
                'username' => 'chunkcap' . $i,
                'firstname' => 'Bulk',
                'lastname' => 'Learner' . $i,
                'email' => 'chunkcap' . $i . '@example.com',
            ];
        }
        $DB->insert_records('user', $users);
        $userids = $DB->get_fieldset_select('user', 'id', $DB->sql_like('username', ':prefix'), ['prefix' => 'chunkcap%']);
        $DB->insert_records('role_assignments', array_map(fn($userid) => [
            'roleid' => $studentrole,
            'contextid' => $contextid,
            'userid' => (int) $userid,
            'timemodified' => time(),
        ], $userids));
        $population = $cap + 3;

        $first = $this->data($this->call($this->editor, ['chunksize' => $cap * 2]));
        $this->assertCount($cap, $first['rows']);
        $this->assertFalse($first['done']);
        $this->assertSame($population, $first['total']);

        $second = $this->data($this->call($this->editor, ['cursor' => $first['nextcursor'], 'chunksize' => $cap * 2]));
        $this->assertCount(3, $second['rows']);
        $this->assertTrue($second['done']);
    }

    /**
     * Header and data cells come escaped against formulas, so the tab can write them verbatim; a cell
     * that starts no formula, and core's "-" placeholder, come as they are.
     *
     * @return void
     */
    public function test_cells_and_headers_cannot_carry_a_formula(): void {
        global $DB;
        $item = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item(
            $this->instance,
            ['title' => '=SUM(1,2)', 'timestamp' => 5]
        );
        $DB->set_field('user', 'firstname', '=HYPERLINK("http://example.com")', ['id' => $this->learners['a']->id]);
        $DB->set_field('user', 'lastname', '@cmd', ['id' => $this->learners['b']->id]);

        $data = $this->data($this->call($this->editor, ['groupid' => (int) $this->owngroup->id]));
        $columns = $data['columns'];
        $this->assertSame("'=SUM(1,2)", end($columns));
        $this->assertSame(get_string('firstname'), $columns[1], 'control: a plain header');

        [$a, $b] = $data['rows'];
        $this->assertSame('\'=HYPERLINK("http://example.com")', $a[1]);
        $this->assertSame('Alves', $a[2], 'control: a plain cell');
        $this->assertSame("'@cmd", $b[2]);
        $this->assertSame('-', end($a), 'core\'s placeholder stays as it is');
        $this->assertSame((string) $this->learners['a']->id, $a[0]);
        $this->assertNotEmpty($item->id);
    }

    /**
     * A chunk's cells are the streamed file's: the same columns, order and formatting, as strings.
     *
     * @return void
     */
    public function test_the_cells_are_the_streamed_files(): void {
        global $DB;
        $item = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item(
            $this->instance,
            ['title' => 'Question', 'timestamp' => 5]
        );
        $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $this->instance->id,
            'userid' => $this->learners['a']->id,
            'timecreated' => 1700000000,
            'timecompleted' => 1700000500,
            'completionpercentage' => 100,
            'xp' => 12.5,
            'completeditems' => json_encode([(string) $item->id]),
            'completiondetails' => json_encode([
                json_encode(['id' => $item->id, 'reportView' => '<span>Answered <b>B</b></span>']),
            ]),
        ]);

        $cm = get_coursemodule_from_instance('interactivevideo', $this->instance->id, 0, false, MUST_EXIST);
        $this->setUser($this->editor);
        $export = new report_export($cm, \context_module::instance($cm->id), 0);
        $expected = [];
        foreach ($export->rows() as $record) {
            $expected[(int) $record->id] = array_map('strval', array_values($export->format_row($record)));
        }

        $data = $this->data($this->call($this->editor));
        $this->assertSame(array_values($export->get_columns()), $data['columns']);
        foreach ($data['rows'] as $row) {
            $this->assertSame($expected[(int) $row[0]], $row);
        }
        $this->assertContains('Answered B', $expected[(int) $this->learners['a']->id], 'control: the row carries progress');
    }
}
