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

use mod_interactivevideo\local\report_population;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The report refuses a population above reportmaxlearners before it builds a row.
 *
 * Each refusal has a control on the other side of the boundary, so a guard that refuses everything
 * fails as surely as one that refuses nothing. The metadata stays in the class docblock because the
 * plugin still supports 4.5, whose moodle-cs cannot see PHP attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\local\report_population
 */
final class report_population_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass A group holding two of the three students. */
    private $group;

    /** @var array The three students. */
    private $students = [];

    /**
     * A course with three students, a teacher, and a group of two students.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();

        $this->course = $generator->create_course(['groupmode' => SEPARATEGROUPS]);
        $this->group = $generator->create_group(['courseid' => $this->course->id]);
        for ($i = 0; $i < 3; $i++) {
            $this->students[] = $generator->create_and_enrol($this->course, 'student');
        }
        $generator->create_and_enrol($this->course, 'editingteacher');
        foreach (array_slice($this->students, 0, 2) as $student) {
            $generator->create_group_member(['groupid' => $this->group->id, 'userid' => $student->id]);
        }
    }

    /**
     * The limit is 10,000 until the setting is saved, and 0 means no limit.
     *
     * @return void
     */
    public function test_the_limit_defaults_and_reads_the_setting(): void {
        unset_config('reportmaxlearners', 'mod_interactivevideo');
        $this->assertSame(10000, report_population::max_learners());

        set_config('reportmaxlearners', '7', 'mod_interactivevideo');
        $this->assertSame(7, report_population::max_learners());

        set_config('reportmaxlearners', '0', 'mod_interactivevideo');
        $this->assertSame(0, report_population::max_learners());
        $this->assertFalse(report_population::exceeds(PHP_INT_MAX), 'no limit refuses nothing');
    }

    /**
     * The count is the population get_report_data_by_group() loads, for the course and for a group.
     *
     * @return void
     */
    public function test_the_count_matches_the_rows_the_report_loads(): void {
        $instance = $this->getDataGenerator()->create_module('interactivevideo', ['course' => $this->course->id]);
        $coursecontextid = \context_course::instance($this->course->id)->id;

        $all = \interactivevideo_util::get_report_data_by_group($instance->id, 0, $coursecontextid, $this->course->id);
        $this->assertCount(3, $all, 'the teacher holds no gradebook role');
        $this->assertSame(3, report_population::count((int) $this->course->id, 0));

        $group = \interactivevideo_util::get_report_data_by_group(
            $instance->id,
            (int) $this->group->id,
            $coursecontextid,
            $this->course->id
        );
        $this->assertCount(2, $group);
        $this->assertSame(2, report_population::count((int) $this->course->id, (int) $this->group->id));
    }

    /**
     * A learner holding two gradebook roles is one learner.
     *
     * @return void
     */
    public function test_a_learner_with_two_gradebook_roles_counts_once(): void {
        global $DB;
        $studentrole = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $teacherrole = (int) $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        set_config('gradebookroles', "$studentrole,$teacherrole");
        role_assign($teacherrole, $this->students[0]->id, \context_course::instance($this->course->id)->id);

        $this->assertSame(3, report_population::count((int) $this->course->id, 0));
    }

    /**
     * The data request is refused above the limit and answered at it.
     *
     * @return void
     */
    public function test_a_population_above_the_limit_is_refused(): void {
        set_config('reportmaxlearners', '2', 'mod_interactivevideo');

        // Control: the group of two is exactly at the limit.
        report_population::require_within_limit((int) $this->course->id, (int) $this->group->id);
        $this->assertFalse(report_population::too_large((int) $this->course->id, (int) $this->group->id));

        $this->assertTrue(report_population::too_large((int) $this->course->id, 0));
        try {
            report_population::require_within_limit((int) $this->course->id, 0);
            $this->fail('Three learners passed a limit of two.');
        } catch (\moodle_exception $e) {
            $this->assertSame('reporttoolarge', $e->errorcode);
            $this->assertStringContainsString('2', $e->getMessage());
        }

        set_config('reportmaxlearners', '0', 'mod_interactivevideo');
        report_population::require_within_limit((int) $this->course->id, 0);
    }

    /**
     * A list of user ids longer than the limit is refused, not cut.
     *
     * @return void
     */
    public function test_an_id_list_above_the_limit_is_refused(): void {
        set_config('reportmaxlearners', '2', 'mod_interactivevideo');
        report_population::require_ids_within_limit(2);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('reporttoolarge', 'mod_interactivevideo', 2));
        report_population::require_ids_within_limit(3);
    }

    /**
     * The group the report opens on is one the viewer may choose, and none without group mode.
     *
     * @return void
     */
    public function test_the_first_allowed_group(): void {
        $generator = $this->getDataGenerator();
        $grouped = $generator->create_module('interactivevideo', [
            'course' => $this->course->id,
            'groupmode' => SEPARATEGROUPS,
        ]);
        $ungrouped = $generator->create_module('interactivevideo', [
            'course' => $this->course->id,
            'groupmode' => NOGROUPS,
        ]);
        $this->setAdminUser();

        $cm = get_coursemodule_from_id('interactivevideo', $grouped->cmid, 0, false, MUST_EXIST);
        $this->assertSame((int) $this->group->id, report_population::first_allowed_group($cm));

        $cm = get_coursemodule_from_id('interactivevideo', $ungrouped->cmid, 0, false, MUST_EXIST);
        $this->assertSame(0, report_population::first_allowed_group($cm));
    }

    /**
     * Both ajax.php actions run their guard, and the data action runs it before building a row.
     *
     * Structural, because ajax.php is a script that ends the request: what is pinned is that the
     * guard sits between the group resolution and the row builder, and on the id list after the
     * learner's own narrowing.
     *
     * @return void
     */
    public function test_the_ajax_actions_run_the_guard(): void {
        $source = file_get_contents(__DIR__ . '/../ajax.php');

        $this->assertMatchesRegularExpression(
            "/case 'get_report_data_by_group':.*?resolve_report_group\(.*?"
                . "report_population::require_within_limit\(\(int\) \\\$cm->course, \\\$groupid\);.*?"
                . "get_report_data_by_group\(\\\$cmid/s",
            $source
        );
        $this->assertMatchesRegularExpression(
            "/case 'get_logs_by_userids':.*?interactivevideo_util::resolve_log_userids\(\\\$modulecontext, \\\$userids\);.*?"
                . "report_population::require_ids_within_limit\(count\(\\\$userids\)\);.*?"
                . "interactivevideo_util::get_logs_by_userids\(/s",
            $source
        );
    }

    /**
     * Interaction columns sort in the browser up to interaction_sort_max(), which is the report's limit for now.
     *
     * @return void
     */
    public function test_interaction_sorting_follows_its_limit(): void {
        set_config('reportmaxlearners', '2', 'mod_interactivevideo');
        $this->assertSame(2, report_population::interaction_sort_max());
        $this->assertTrue(report_population::interaction_sort_allowed((int) $this->course->id, (int) $this->group->id), 'at it');
        $this->assertFalse(report_population::interaction_sort_allowed((int) $this->course->id, 0), 'three learners');

        set_config('reportmaxlearners', '0', 'mod_interactivevideo');
        $this->assertTrue(report_population::interaction_sort_allowed((int) $this->course->id, 0), 'no limit');
    }

    /**
     * The report page pages on the server above the limit instead of refusing, and keeps "All participants".
     *
     * Structural, because report.php is a script: what is pinned is that the switch is the population of
     * the group the page shows, that the page tells its JavaScript, and that the JavaScript then asks for
     * no row up front.
     *
     * @return void
     */
    public function test_the_report_page_pages_above_the_limit(): void {
        $source = file_get_contents(__DIR__ . '/../report.php');

        $this->assertStringContainsString(
            '$servermode = \mod_interactivevideo\local\report_population::too_large((int) $course->id, $group);',
            $source
        );
        $this->assertStringContainsString("'servermode' => \$servermode,", $source);
        $this->assertStringContainsString(
            "'maxlearners' => " . '\mod_interactivevideo\local\report_population::max_learners(),',
            $source
        );
        // Phase 1 hid "All participants" and redirected to a group; server mode makes it usable.
        $this->assertStringNotContainsString('groups_print_activity_menu($cm, $PAGE->url, true, true)', $source);
        $this->assertStringNotContainsString('first_allowed_group', $source);

        $js = file_get_contents(__DIR__ . '/../amd/src/report.js');
        $this->assertStringContainsString('const serverMode = Boolean(access.servermode);', $js);
        $this->assertStringContainsString(
            'const getReportData = serverMode ? $.Deferred().resolve([]).promise() : requestAllRows();',
            $js
        );
        $bundle = file_get_contents(__DIR__ . '/../amd/build/report.min.js.map');
        $this->assertStringContainsString('requestAllRows()', $bundle, 'the report bundle predates the source');
    }
}
