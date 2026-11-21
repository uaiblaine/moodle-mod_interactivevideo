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
require_once($CFG->libdir . '/completionlib.php');

/**
 * Clearing one interaction takes the completion it carried with it.
 *
 * The row's percentage and completion instant are derived again from the cleared list, and core's stored
 * activity completion is re-derived from that row, as a learner's own un-mark does through save_progress().
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'delete_completion_data')]
final class clear_interaction_completion_test extends \advanced_testcase {
    /**
     * A learner who completed both interactions of an activity completed at the given percentage.
     *
     * @param int $threshold The activity's completion percentage.
     * @return array [instance, cm_info, module context, learner, first item, the row as saved]
     */
    private function completed_learner(int $threshold): array {
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance([
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionpercentage' => $threshold,
        ]);
        $items = [
            $generator->create_item($instance, ['xp' => 10, 'timestamp' => 5]),
            $generator->create_item($instance, ['xp' => 10, 'timestamp' => 10]),
        ];
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        foreach ($items as $item) {
            $record = \interactivevideo_util::save_progress(
                $instance->id,
                $student->id,
                '[]',
                json_encode(['id' => $item->id, 'hasDetails' => false]),
                true,
                'richtext',
                '',
                0,
                0,
                0,
                0,
                0,
                true,
                0
            );
        }
        $cm = get_fast_modinfo($course->id)->get_cm(
            get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST)->id
        );
        return [$instance, $cm, \context_module::instance($cm->id), $student, $items[0], $record];
    }

    /**
     * The stored row and core's completion state of the learner.
     *
     * @param \stdClass $instance The instance.
     * @param \cm_info $cm Its course module.
     * @param int $userid The learner.
     * @return array [the completion row, core's completion state]
     */
    private function state(\stdClass $instance, \cm_info $cm, int $userid): array {
        global $DB;
        $row = $DB->get_record('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $userid], '*', MUST_EXIST);
        $completion = new \completion_info(get_course($cm->course));
        return [$row, (int) $completion->get_data($cm, false, $userid)->completionstate];
    }

    /**
     * With a threshold of 100, a cleared interaction leaves the activity incomplete, row and core alike.
     *
     * Change that must make it fail: write the cleared list without its percentage, keep the completion
     * instant, or skip core's re-derivation.
     *
     * @return void
     */
    public function test_clearing_a_needed_interaction_makes_the_activity_incomplete(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student, $item, $record] = $this->completed_learner(100);
        [$row, $state] = $this->state($instance, $cm, (int) $student->id);
        // The precondition: the learner completed the activity on both counts.
        $this->assertEquals(100, (int) $row->completionpercentage);
        $this->assertGreaterThan(0, (int) $row->timecompleted);
        $this->assertSame(COMPLETION_COMPLETE, $state);

        $this->setAdminUser();
        \interactivevideo_util::delete_completion_data($record->id, $item->id, $student->id, $context->id);

        [$row, $state] = $this->state($instance, $cm, (int) $student->id);
        $this->assertEquals(50, (int) $row->completionpercentage, 'the percentage still counts the cleared interaction');
        $this->assertEquals(0, (int) $row->timecompleted, 'the completion instant outlived the completion');
        $this->assertSame(COMPLETION_INCOMPLETE, $state, 'core still reports the activity complete');
    }

    /**
     * Above a threshold the cleared interaction was not needed: the activity stays complete, instant included.
     *
     * The control for the test above: the same clear, with nothing to take away but the percentage.
     *
     * @return void
     */
    public function test_clearing_an_interaction_above_the_threshold_keeps_the_completion(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student, $item, $record] = $this->completed_learner(50);
        [$row, $state] = $this->state($instance, $cm, (int) $student->id);
        $completedat = (int) $row->timecompleted;
        $this->assertGreaterThan(0, $completedat);
        $this->assertSame(COMPLETION_COMPLETE, $state);

        $this->setAdminUser();
        \interactivevideo_util::delete_completion_data($record->id, $item->id, $student->id, $context->id);

        [$row, $state] = $this->state($instance, $cm, (int) $student->id);
        $this->assertEquals(50, (int) $row->completionpercentage);
        $this->assertSame($completedat, (int) $row->timecompleted, 'the original completion instant was replaced');
        $this->assertSame(COMPLETION_COMPLETE, $state);
    }

    /**
     * A clear never stamps the completion instant: a row that reads complete without one stays unstamped.
     *
     * The completion inputs are read as they are now, so a threshold lowered since the row was saved makes an
     * unstamped row read complete. Stamping it here would hand core a completion that no save earned. Core's
     * state is asserted as core returns it: its own re-derivation after the clear runs through the plugin's
     * custom completion rule, which reads the same lowered threshold and the same cleared list, so a state of
     * complete is core recomputing what the rule already grants, not the clear completing the activity.
     *
     * Change that must make it fail: stamp the completion instant when the progress reads complete.
     *
     * @return void
     */
    public function test_clearing_never_stamps_a_row_that_reads_complete_unstamped(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, $cm, $context, $student, $item, $record] = $this->completed_learner(100);
        // The threshold is lowered after the learner's last save, and the row never carried an instant.
        $DB->set_field('interactivevideo', 'completionpercentage', 50, ['id' => $instance->id]);
        $DB->set_field('interactivevideo_completion', 'timecompleted', 0, ['id' => $record->id]);
        \cache_helper::purge_all();
        get_fast_modinfo($cm->course, 0, true);
        $cm = get_fast_modinfo($cm->course)->get_cm($cm->id);

        $this->setAdminUser();
        \interactivevideo_util::delete_completion_data($record->id, $item->id, $student->id, $context->id);

        [$row, $state] = $this->state($instance, $cm, (int) $student->id);
        $this->assertEquals(50, (int) $row->completionpercentage, 'the percentage is still recomputed');
        $this->assertSame(0, (int) $row->timecompleted, 'a clear stamped a completion instant');
        $this->assertSame(COMPLETION_COMPLETE, $state, 'core recomputes what the lowered threshold already grants');
    }
}
