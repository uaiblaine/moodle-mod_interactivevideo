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

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The report reads only the groups its viewer may see in the activity.
 *
 * report.php took the group from the request and ajax.php filtered on membership alone, so a teacher
 * confined to their own groups read another group's learners by naming its id, and every learner in
 * the course by sending none. Each refusal below has a control: the same request from a viewer who
 * holds moodle/site:accessallgroups, which is answered.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'resolve_report_group')]
final class report_group_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The teacher's own group. */
    private $owngroup;

    /** @var \stdClass Another group of the same course. */
    private $othergroup;

    /** @var \stdClass A group of another course. */
    private $foreigngroup;

    /** @var \stdClass An editing teacher who is a member of the own group only. */
    private $teacher;

    /**
     * A course with two groups, a teacher in one of them, and a group in another course.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        $this->course = $generator->create_course();
        $this->owngroup = $generator->create_group(['courseid' => $this->course->id]);
        $this->othergroup = $generator->create_group(['courseid' => $this->course->id]);
        $this->foreigngroup = $generator->create_group(['courseid' => $generator->create_course()->id]);

        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $generator->create_group_member(['groupid' => $this->owngroup->id, 'userid' => $this->teacher->id]);
    }

    /**
     * Create an activity in the given group mode.
     *
     * @param int $groupmode NOGROUPS, SEPARATEGROUPS or VISIBLEGROUPS.
     * @return array [\stdClass $cm, \context_module $context]
     */
    private function create_activity(int $groupmode): array {
        $instance = $this->getDataGenerator()->create_module('interactivevideo', [
            'course' => $this->course->id,
            'groupmode' => $groupmode,
        ]);
        $cm = get_coursemodule_from_id('interactivevideo', $instance->cmid, 0, false, MUST_EXIST);
        return [$cm, \context_module::instance($cm->id)];
    }

    /**
     * Take moodle/site:accessallgroups away from the teacher in one activity.
     *
     * @param \context_module $context The activity.
     * @return void
     */
    private function deny_all_groups(\context_module $context): void {
        global $DB;
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id, true);
    }

    /**
     * Resolve a group as the teacher and return the error code, or the group when it was answered.
     *
     * @param \stdClass $cm The activity.
     * @param \context_module $context Its context.
     * @param int $groupid The requested group.
     * @return int|string The group id answered, or the refusal's error code.
     */
    private function resolve_as_teacher(\stdClass $cm, \context_module $context, int $groupid) {
        $this->setUser($this->teacher);
        try {
            return \interactivevideo_util::resolve_report_group($cm, $context, $groupid);
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }
    }

    /**
     * In separate groups, a teacher without access to all groups cannot ask for everyone.
     *
     * @return void
     */
    public function test_separate_groups_refuse_all_participants_without_the_capability(): void {
        [$cm, $context] = $this->create_activity(SEPARATEGROUPS);
        $this->assertSame(0, $this->resolve_as_teacher($cm, $context, 0), 'control: with accessallgroups');

        $this->deny_all_groups($context);
        $this->assertSame('notingroup', $this->resolve_as_teacher($cm, $context, 0));
    }

    /**
     * In separate groups, a teacher without access to all groups reads their own group only.
     *
     * @return void
     */
    public function test_separate_groups_refuse_another_group_without_the_capability(): void {
        [$cm, $context] = $this->create_activity(SEPARATEGROUPS);
        $other = (int) $this->othergroup->id;
        $this->assertSame($other, $this->resolve_as_teacher($cm, $context, $other), 'control: with accessallgroups');

        $this->deny_all_groups($context);
        $this->assertSame('invalidgroupid', $this->resolve_as_teacher($cm, $context, $other));
        $own = (int) $this->owngroup->id;
        $this->assertSame($own, $this->resolve_as_teacher($cm, $context, $own));
    }

    /**
     * Visible groups show every group of the course and everyone, as core's group menu does.
     *
     * @return void
     */
    public function test_visible_groups_answer_every_group_of_the_course(): void {
        [$cm, $context] = $this->create_activity(VISIBLEGROUPS);
        $this->deny_all_groups($context);

        $this->assertSame(0, $this->resolve_as_teacher($cm, $context, 0));
        $other = (int) $this->othergroup->id;
        $this->assertSame($other, $this->resolve_as_teacher($cm, $context, $other));
    }

    /**
     * A group of another course is never answered, whatever the mode or the capability.
     *
     * @return void
     */
    public function test_a_group_of_another_course_is_refused(): void {
        $foreign = (int) $this->foreigngroup->id;
        foreach ([NOGROUPS, SEPARATEGROUPS, VISIBLEGROUPS] as $mode) {
            [$cm, $context] = $this->create_activity($mode);
            $this->assertSame('invalidgroupid', $this->resolve_as_teacher($cm, $context, $foreign), "group mode {$mode}");
            // The control: a group of this course, in the same mode, by the same viewer.
            $other = (int) $this->othergroup->id;
            $this->assertSame($other, $this->resolve_as_teacher($cm, $context, $other), "control, group mode {$mode}");
        }
    }

    /**
     * The report page and the data request both decide the group through the helper.
     *
     * Structural, because both are scripts: report.php hands the group to the page's JavaScript, and
     * ajax.php answers that JavaScript, which anyone can call without the page.
     *
     * @return void
     */
    public function test_the_page_and_the_data_request_resolve_the_group(): void {
        $report = file_get_contents(__DIR__ . '/../report.php');
        $this->assertMatchesRegularExpression(
            '/\$group = \\\\interactivevideo_util::resolve_report_group\(\$cm, \$context, \(int\) groups_get_activity_group\(/',
            $report
        );
        $this->assertStringNotContainsString("optional_param('group'", $report);

        $ajax = file_get_contents(__DIR__ . '/../ajax.php');
        $this->assertMatchesRegularExpression(
            "/\\\$groupid = interactivevideo_util::resolve_report_group\(\\\$cm, \\\$modulecontext, required_param\('groupid'/",
            $ajax
        );
    }
}
