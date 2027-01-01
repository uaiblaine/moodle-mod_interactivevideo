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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * mod_interactivevideo_get_report_page decides who may read which group, and keeps a page a page.
 *
 * Called through call_external_function(), so the parameter types, the session key and the returns
 * allowlist are core's own. Each refusal has a control that the same call succeeds for the right
 * caller. The query itself is report_page_test's. The metadata stays in the class docblock because
 * the plugin still supports 4.5, whose moodle-cs cannot see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\external\get_report_page
 */
final class get_report_page_test extends \advanced_testcase {
    /** @var \stdClass The course, in separate groups mode. */
    private $course;

    /** @var \stdClass The activity instance. */
    private $instance;

    /** @var \stdClass A non-editing teacher, member of the own group only, without accessallgroups. */
    private $teacher;

    /** @var \stdClass The teacher's group, holding learners a and b. */
    private $owngroup;

    /** @var \stdClass Another group, holding learner c. */
    private $othergroup;

    /** @var array Learners a, b and c. */
    private $learners = [];

    /**
     * A separate-groups course with three learners in two groups and a teacher in one of them.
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
        foreach (['a', 'b'] as $key) {
            $generator->create_group_member(['groupid' => $this->owngroup->id, 'userid' => $this->learners[$key]->id]);
        }
        $generator->create_group_member(['groupid' => $this->othergroup->id, 'userid' => $this->learners['c']->id]);
        $generator->create_group_member(['groupid' => $this->owngroup->id, 'userid' => $this->teacher->id]);

        $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $this->instance->id,
            'userid' => $this->learners['a']->id,
            'timecreated' => 1000,
            'timecompleted' => 2000,
            'completionpercentage' => 100,
            'xp' => 12.5,
            'completeditems' => '[]',
            'completiondetails' => '[]',
        ]);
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
     * @param array $args The arguments beyond cmid.
     * @return array call_external_function()'s answer.
     */
    private function call(\stdClass $user, array $args = []): array {
        $this->setUser($user);
        $_POST['sesskey'] = sesskey();
        return external_api::call_external_function(
            'mod_interactivevideo_get_report_page',
            $args + ['cmid' => (int) $this->instance->id],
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
     * The user ids of an answered call's rows, in order.
     *
     * @param array $result call_external_function()'s answer.
     * @return array
     */
    private function ids(array $result): array {
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        return array_map(fn($row) => (int) $row['id'], $result['data']['data']);
    }

    /**
     * The teacher reads their own group's page, with DataTables' counts and draw.
     *
     * @return void
     */
    public function test_a_teacher_reads_their_groups_page(): void {
        $result = $this->call($this->teacher, ['groupid' => (int) $this->owngroup->id, 'draw' => 7]);

        $this->assertSame([(int) $this->learners['a']->id, (int) $this->learners['b']->id], $this->ids($result));
        $this->assertSame(7, $result['data']['draw']);
        $this->assertSame(2, $result['data']['recordsTotal']);
        $this->assertSame(2, $result['data']['recordsFiltered']);
        $this->assertArrayNotHasKey('aggregates', $result['data'], 'not asked for');
        $this->assertArrayNotHasKey('filteroptions', $result['data'], 'not asked for');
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
        $this->assertCount(2, $this->ids($this->call($this->teacher, ['groupid' => (int) $this->owngroup->id])));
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
     * In separate groups, a teacher without accessallgroups reads neither everyone nor another group.
     *
     * @return void
     */
    public function test_separate_groups_refuse_what_the_teacher_may_not_see(): void {
        $this->assertSame('notingroup', $this->refusal($this->call($this->teacher, ['groupid' => 0])));
        $this->assertSame('invalidgroupid', $this->refusal(
            $this->call($this->teacher, ['groupid' => (int) $this->othergroup->id])
        ));

        // Control: an editing teacher holds accessallgroups and reads both.
        $editor = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->assertCount(3, $this->ids($this->call($editor, ['groupid' => 0])));
        $this->assertSame([(int) $this->learners['c']->id], $this->ids(
            $this->call($editor, ['groupid' => (int) $this->othergroup->id])
        ));
    }

    /**
     * All (-1), an empty page and a negative offset are refused; a long page is cut, not refused.
     *
     * @return void
     */
    public function test_all_rows_are_refused(): void {
        $group = ['groupid' => (int) $this->owngroup->id];
        $this->assertSame('invalidparameter', $this->refusal($this->call($this->teacher, $group + ['length' => -1])));
        $this->assertSame('invalidparameter', $this->refusal($this->call($this->teacher, $group + ['length' => 0])));
        $this->assertSame('invalidparameter', $this->refusal($this->call($this->teacher, $group + ['start' => -1])));

        $this->assertCount(1, $this->ids($this->call($this->teacher, $group + ['length' => 1])), 'control');
        $this->assertCount(1, $this->ids($this->call($this->teacher, $group + ['length' => 1, 'start' => 1])));
        $this->assertCount(2, $this->ids($this->call($this->teacher, $group + ['length' => 100000])));
    }

    /**
     * A sort name is a word of the allowlist: SQL is refused by the parameter type, an unknown word ignored.
     *
     * @return void
     */
    public function test_a_sort_name_never_reaches_the_sql(): void {
        $group = ['groupid' => (int) $this->owngroup->id];
        $this->assertSame('invalidparameter', $this->refusal(
            $this->call($this->teacher, $group + ['ordercolumn' => 'u.id DESC'])
        ));
        $this->assertSame('invalidparameter', $this->refusal(
            $this->call($this->teacher, $group + ['orderdir' => 'desc;'])
        ));

        $byname = [(int) $this->learners['a']->id, (int) $this->learners['b']->id];
        $this->assertSame($byname, $this->ids($this->call($this->teacher, $group + ['ordercolumn' => 'nosuchcolumn'])));
        $this->assertSame(array_reverse($byname), $this->ids(
            $this->call($this->teacher, $group + ['ordercolumn' => 'lastname', 'orderdir' => 'desc'])
        ), 'control: an allowlisted name sorts');
    }

    /**
     * The search and the filters reach the query, and recordsFiltered counts what they leave.
     *
     * @return void
     */
    public function test_the_search_and_filters_narrow_the_page(): void {
        $editor = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');

        $search = $this->call($editor, ['search' => 'brit']);
        $this->assertSame([(int) $this->learners['b']->id], $this->ids($search));
        $this->assertSame(3, $search['data']['recordsTotal']);
        $this->assertSame(1, $search['data']['recordsFiltered']);

        $started = $this->call($editor, ['filters' => [['name' => 'started', 'values' => ['started']]]]);
        $this->assertSame([(int) $this->learners['a']->id], $this->ids($started));
        $this->assertSame(1, $started['data']['recordsFiltered']);

        $idnumber = $this->call($editor, ['filters' => [['name' => 'idnumber', 'values' => ['ID-c'], 'exact' => true]]]);
        $this->assertSame([(int) $this->learners['c']->id], $this->ids($idnumber));
    }

    /**
     * Rows come in the client-side row shape, cut to the returns, with the footer and options when asked.
     *
     * @return void
     */
    public function test_rows_aggregates_and_options(): void {
        $editor = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $result = $this->call($editor, ['withaggregates' => true, 'withoptions' => true]);
        $this->assertFalse($result['error'], json_encode($result['exception'] ?? null));
        $data = $result['data'];

        $row = $data['data'][0];
        $this->assertSame((int) $this->learners['a']->id, $row['id']);
        $this->assertSame(fullname($this->learners['a']), $row['fullname']);
        $this->assertSame($this->learners['a']->email, $row['email']);
        $this->assertSame([['name' => 'idnumber', 'value' => 'ID-a']], $row['fields']);
        $this->assertSame(1000, $row['timecreated']);
        $this->assertSame(100, $row['completionpercentage']);
        $this->assertEquals(12.5, (float) $row['xp']);
        $this->assertTrue(isset($row['initials']) || isset($row['pictureurl']), 'the picture fields');
        $this->assertArrayNotHasKey('picture', $row);
        $this->assertArrayNotHasKey('password', $row);
        $this->assertNull($data['data'][1]['timecreated'], 'no progress is null, as the client-side rows have it');

        $this->assertSame(3, $data['aggregates']['learners']);
        $this->assertSame(1, $data['aggregates']['started']);
        $this->assertEquals(100, $data['aggregates']['maxpercentage']);
        $this->assertSame([], $data['filteroptions'], 'no custom profile field among the report fields');
    }
}
