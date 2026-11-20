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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->libdir . '/gradelib.php');

use mod_interactivevideo\local\grade_sync;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The gradebook writes still find the activity's own grade item once an outcome is attached.
 *
 * Ticking an outcome on the activity's settings form makes core add a second grade_items row for
 * the same instance (itemtype 'mod', same itemmodule and iteminstance, itemnumber 1000 and up,
 * see edit_module_post_actions() in course/modlib.php). grade_item::fetch() throws
 * morethanonerecordinfetch on more than one match, so every XP-driven grade write (the learner's
 * save, the teacher's override, the rescale on a changed maximum) must pin itemnumber 0.
 *
 * Each scenario first proves the collision is really there (two grade items on the instance), so
 * that it cannot pass by never having created the sibling row.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\interactivevideo_util::class)]
#[CoversClass(\mod_interactivevideo\local\grade_sync::class)]
final class outcome_grade_item_test extends \advanced_testcase {
    /**
     * Build a graded activity with one interaction and one enrolled learner.
     *
     * @param float $grademax The activity's grade maximum.
     * @return array The course, instance, interaction and learner, in that order.
     */
    private function setup_graded_activity(float $grademax = 100): array {
        $course = $this->getDataGenerator()->create_course();
        $gen = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $gen->create_instance(['course' => $course->id, 'grade' => $grademax]);
        $item = $gen->create_item($instance, ['xp' => 10, 'completiontracking' => 'completepass']);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        return [$course, $instance, $item, $student];
    }

    /**
     * Attach a grade outcome to the activity the way saving its settings form with an outcome
     * ticked does: a sibling grade item on the same instance, distinguished only by itemnumber.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $instance The instance.
     * @return \grade_item The outcome's grade item.
     */
    private function attach_outcome(\stdClass $course, \stdClass $instance): \grade_item {
        global $USER;

        $scale = new \grade_scale([
            'name' => 'Outcome scale',
            'scale' => 'Not yet,Achieved',
            'courseid' => $course->id,
            'userid' => (int) $USER->id,
            'description' => '',
        ], false);
        $scale->insert();
        $outcome = $this->getDataGenerator()->create_grade_outcome([
            'courseid' => $course->id,
            'shortname' => 'ivoutcome',
            'fullname' => 'Interactive video outcome',
            'scaleid' => $scale->id,
        ]);

        $outcomeitem = new \grade_item([
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'interactivevideo',
            'iteminstance' => $instance->id,
            'itemnumber' => 1000,
            'itemname' => $outcome->fullname,
            'outcomeid' => $outcome->id,
            'gradetype' => GRADE_TYPE_SCALE,
            'scaleid' => $scale->id,
        ], false);
        $outcomeitem->insert();

        // The precondition every scenario depends on: the lookup now has two candidates.
        $siblings = \grade_item::fetch_all([
            'iteminstance' => $instance->id,
            'itemtype' => 'mod',
            'itemmodule' => 'interactivevideo',
            'courseid' => $course->id,
        ]);
        $this->assertCount(2, $siblings, 'The outcome must add a second grade item on the instance');

        return $outcomeitem;
    }

    /**
     * Read a learner's grade on the activity's own grade item.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The learner.
     * @return float|null
     */
    private function activity_grade(\stdClass $instance, int $userid): ?float {
        $g = grade_get_grades($instance->course, 'mod', 'interactivevideo', $instance->id, $userid);
        $grade = $g->items[0]->grades[$userid]->grade ?? null;

        return $grade === null ? null : (float) $grade;
    }

    /**
     * Record the learner completing the interaction for a given amount of XP, as the player does.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The learner.
     * @param \stdClass $item The interaction.
     * @param float $xp Earned XP.
     * @return void
     */
    private function earn(\stdClass $instance, int $userid, \stdClass $item, float $xp): void {
        $this->setUser($userid);
        \interactivevideo_util::get_progress($instance->id, $userid);
        \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            json_encode([(string) $item->id]),
            json_encode(['id' => $item->id, 'hasDetails' => false, 'xp' => $xp]),
            true,
            'richtext',
            '',
            1,
            100,
            0,
            $instance->id,
            0,
            false,
            $instance->course
        );
    }

    /**
     * The outcome's own item is left alone by the activity grade write.
     *
     * A sanity check rather than the guard: the two grade_update() paths address item number 0 by
     * literal, so a mis-scoped fetch could never route a write here. The load-bearing assertion of
     * every scenario is the activity grade itself, which the unpinned fetch prevents from being
     * written at all.
     *
     * @param \grade_item $outcomeitem The outcome's grade item.
     * @param int $userid The learner.
     * @return void
     */
    private function assert_outcome_untouched(\grade_item $outcomeitem, int $userid): void {
        $outcomegrade = \grade_grade::fetch(['itemid' => $outcomeitem->id, 'userid' => $userid]);
        $this->assertTrue(
            $outcomegrade === false || $outcomegrade->finalgrade === null,
            'An activity grade write must not land on the outcome item'
        );
    }

    /**
     * A learner's save writes the activity grade although an outcome shares the instance.
     * @return void
     */
    public function test_learner_save_grades_the_activity_item(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $instance, $item, $student] = $this->setup_graded_activity();
        $outcomeitem = $this->attach_outcome($course, $instance);

        $this->earn($instance, $student->id, $item, 5);

        $this->assertEqualsWithDelta(50.0, $this->activity_grade($instance, $student->id), 0.01);
        $this->assert_outcome_untouched($outcomeitem, $student->id);
    }

    /**
     * A teacher's XP override writes the activity grade although an outcome shares the instance.
     * @return void
     */
    public function test_teacher_override_grades_the_activity_item(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $instance, $item, $student] = $this->setup_graded_activity();
        $this->earn($instance, $student->id, $item, 5);
        $this->assertEqualsWithDelta(50.0, $this->activity_grade($instance, $student->id), 0.01);

        $this->setAdminUser();
        $outcomeitem = $this->attach_outcome($course, $instance);
        $record = $DB->get_record(
            'interactivevideo_completion',
            ['cmid' => $instance->id, 'userid' => $student->id],
            '*',
            MUST_EXIST
        );
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);

        $result = json_decode(\interactivevideo_util::override_completion_xp(
            $record->id,
            $item->id,
            $student->id,
            \context_module::instance($cm->id)->id,
            10,
            $course->id
        ), true);

        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('error', $result, 'The override was refused: ' . json_encode($result));
        $this->assertEqualsWithDelta(100.0, $this->activity_grade($instance, $student->id), 0.01);
        $this->assert_outcome_untouched($outcomeitem, $student->id);
    }

    /**
     * Changing the grade maximum rescales the activity grade although an outcome shares the instance.
     * @return void
     */
    public function test_rescale_grades_the_activity_item(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $instance, $item, $student] = $this->setup_graded_activity();
        $this->earn($instance, $student->id, $item, 5);
        $this->assertEqualsWithDelta(50.0, $this->activity_grade($instance, $student->id), 0.01);

        $this->setAdminUser();
        $outcomeitem = $this->attach_outcome($course, $instance);

        // The way saving mod_form changes the maximum: item update, then the rescale.
        $DB->set_field('interactivevideo', 'grade', 50, ['id' => $instance->id]);
        $instance->grade = 50;
        interactivevideo_grade_item_update($instance);
        grade_sync::run($instance->id, grade_sync::MODE_RESCALE, 100, 50);

        $this->assertEqualsWithDelta(25.0, $this->activity_grade($instance, $student->id), 0.01);
        $this->assert_outcome_untouched($outcomeitem, $student->id);
    }

    /**
     * Every grade item lookup in production code names the item number.
     *
     * The tests above cover the three write paths; this scan also covers view.php, which no test
     * reaches, and any lookup added later. Changes that must make it fail: dropping 'itemnumber' from
     * any grade_item::fetch() call, or adding or moving a call without updating the list below.
     *
     * @return void
     */
    public function test_every_grade_item_fetch_is_scoped_to_the_activity_item(): void {
        $root = realpath(__DIR__ . '/..');
        $skip = ['tests', 'libraries', 'node_modules', 'vendor'];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                function (\SplFileInfo $file) use ($root, $skip) {
                    $relative = substr($file->getPathname(), strlen($root) + 1);
                    if ($file->isDir()) {
                        return !in_array($relative, $skip, true);
                    }
                    return $file->getExtension() === 'php';
                }
            )
        );

        $sites = [];
        foreach ($iterator as $file) {
            $source = file_get_contents($file->getPathname());
            $offset = 0;
            while (($start = strpos($source, 'grade_item::fetch(', $offset)) !== false) {
                $line = substr_count($source, "\n", 0, $start) + 1;
                // The call ends at the parenthesis that closes fetch(, so the scan never reads past it.
                $open = $start + strlen('grade_item::fetch(');
                $this->assertMatchesRegularExpression(
                    '/^\s*\[/',
                    substr($source, $open, 64),
                    "grade_item::fetch() at {$file->getPathname()}:{$line} takes no array literal this scan can read"
                );
                $depth = 1;
                for ($end = $open; $end < strlen($source) && $depth > 0; $end++) {
                    $depth += ['(' => 1, ')' => -1][$source[$end]] ?? 0;
                }
                $this->assertSame(0, $depth, 'Unterminated fetch() call in ' . $file->getPathname());
                $call = substr($source, $start, $end - $start);
                $sites[] = substr($file->getPathname(), strlen($root) + 1);
                $this->assertStringContainsString(
                    "'itemnumber'",
                    $call,
                    "grade_item::fetch() at {$file->getPathname()}:{$line} does not name the item number, so an"
                        . ' outcome attached to the activity makes it throw morethanonerecordinfetch'
                );
                $offset = $end;
            }
        }

        sort($sites);
        $this->assertSame(
            [
                'classes/local/grade_sync.php',
                'locallib.php',
                'locallib.php',
                'view.php',
            ],
            $sites,
            'A grade_item::fetch() site moved or was added; pin it to itemnumber 0 and update this list'
        );
    }
}
