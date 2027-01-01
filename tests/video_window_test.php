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

/**
 * Tests for what the player's window write may store, by capability.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * The start/end window decides which interactions count for everyone, and the first viewer may be a learner.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_util::store_video_window
 */
final class video_window_test extends \advanced_testcase {
    /**
     * An activity with interactions at 20 and 50 seconds, a student and a teacher.
     *
     * @param float $starttime The stored start.
     * @param float $endtime The stored end; 0 when the provider never reported a duration.
     * @return array [instance, cm, context, student, teacher]
     */
    private function setup_activity(float $starttime, float $endtime): array {
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance([
            'course' => $course->id,
            'starttime' => $starttime,
            'endtime' => $endtime,
        ]);
        $generator->create_item($instance, ['timestamp' => 20]);
        $generator->create_item($instance, ['timestamp' => 50]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        return [$instance, $cm, \context_module::instance($cm->id), $student, $teacher];
    }

    /**
     * The stored window, as floats.
     *
     * @param \stdClass $instance The instance.
     * @return array [start, end]
     */
    private function window(\stdClass $instance): array {
        global $DB;
        $row = $DB->get_record('interactivevideo', ['id' => $instance->id], 'starttime, endtime', MUST_EXIST);

        return [(float) $row->starttime, (float) $row->endtime];
    }

    /**
     * A learner cannot store an end that cuts off an interaction, nor move the start.
     */
    public function test_learner_cannot_narrow_an_unset_window_or_move_the_start(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student] = $this->setup_activity(10, 0);
        $this->setUser($student);

        \interactivevideo_util::store_video_window($cm, $context, 0, 1);
        $this->assertSame([10.0, 0.0], $this->window($instance), 'An end of 1 would drop both interactions');

        \interactivevideo_util::store_video_window($cm, $context, 0, 30);
        $this->assertSame([10.0, 0.0], $this->window($instance), 'An end before the last interaction drops it');

        // The legitimate first write: the end is stored, the author's start is not touched.
        $result = \interactivevideo_util::store_video_window($cm, $context, 0, 120);
        $this->assertSame([10.0, 120.0], $this->window($instance));
        $this->assertEquals(10, $result['start']);
        $this->assertEquals(120, $result['end']);
    }

    /**
     * A learner's end exactly at the last interaction is accepted.
     */
    public function test_learner_end_at_the_last_interaction_is_stored(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student] = $this->setup_activity(0, 0);
        $this->setUser($student);

        \interactivevideo_util::store_video_window($cm, $context, 0, 50);

        $this->assertSame([0.0, 50.0], $this->window($instance));
    }

    /**
     * An end the column cannot hold is not written: the window stays unset for the next real value.
     */
    public function test_learner_end_that_is_not_finite_is_refused(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student] = $this->setup_activity(0, 0);
        $this->setUser($student);

        \interactivevideo_util::store_video_window($cm, $context, 0, INF);
        $this->assertSame([0.0, 0.0], $this->window($instance));

        // The control: a finite end on the same activity is stored.
        \interactivevideo_util::store_video_window($cm, $context, 0, 120);
        $this->assertSame([0.0, 120.0], $this->window($instance));
    }

    /**
     * Values the columns cannot hold, or no video has, are refused from a learner and an editor alike.
     *
     * 1e9 does not fit number(10,2) and threw a write exception; 99999999.99 fits and would fix a learner's
     * window there. Each call answers with the stored window and writes nothing, for the start as well as the
     * end. The control is the editor's sane write at the end, which is stored.
     * Change that must make it fail: drop the check before the writes, its ceiling or its lower bound.
     *
     * @return void
     */
    public function test_a_window_out_of_bounds_is_refused_for_every_caller(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student, $teacher] = $this->setup_activity(10, 0);
        $refused = [
            [0, 1e9],
            [0, 99999999.99],
            [1e9, 120],
            [99999999.99, 120],
            [0, \interactivevideo_util::VIDEO_WINDOW_MAX_SECONDS + 1],
            [-5, 120],
            [0, -INF],
            [NAN, 120],
        ];
        foreach (['learner' => $student, 'editor' => $teacher] as $who => $user) {
            $this->setUser($user);
            foreach ($refused as [$start, $end]) {
                $result = \interactivevideo_util::store_video_window($cm, $context, $start, $end);
                $this->assertSame([10.0, 0.0], $this->window($instance), "{$who}: {$start}/{$end} was stored");
                $this->assertEquals(10, $result['start'], "{$who}: {$start}/{$end} answered another start");
                $this->assertEquals(0, $result['end'], "{$who}: {$start}/{$end} answered another end");
            }
        }

        // The control: the ceiling itself is a value the editor may store.
        \interactivevideo_util::store_video_window($cm, $context, 0, \interactivevideo_util::VIDEO_WINDOW_MAX_SECONDS);
        $this->assertSame([0.0, (float) \interactivevideo_util::VIDEO_WINDOW_MAX_SECONDS], $this->window($instance));
    }

    /**
     * Once an end is stored, a learner can change neither value; an editor still can.
     */
    public function test_learner_cannot_change_a_set_window_and_an_editor_can(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student, $teacher] = $this->setup_activity(10, 120);

        $this->setUser($student);
        \interactivevideo_util::store_video_window($cm, $context, 0, 55);
        \interactivevideo_util::store_video_window($cm, $context, 0, 600);
        $this->assertSame([10.0, 120.0], $this->window($instance));

        // Control: the same narrowing from an editor is written, start and end.
        $this->setUser($teacher);
        \interactivevideo_util::store_video_window($cm, $context, 0, 30);
        $this->assertSame([0.0, 30.0], $this->window($instance));
    }

    /**
     * A start beyond the real length stays stored, and still drops no interaction from the grade.
     *
     * The player clamps such a start locally; a learner's end below it is not stored, and the server reads the
     * unset end as no window.
     */
    public function test_a_start_beyond_the_video_drops_nothing_after_a_learner_write(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student] = $this->setup_activity(500, 0);
        $this->setUser($student);

        \interactivevideo_util::store_video_window($cm, $context, 0, 300);

        $this->assertSame([500.0, 0.0], $this->window($instance));
        $reachable = \interactivevideo_util::get_reachable_gradable_items($instance->id, $context->id);
        $this->assertCount(2, $reachable);
    }

    /**
     * A learner's end must lie beyond the end of every skip segment, which hides the interactions inside it.
     *
     * The skip segment starts at 55 and ends at 90 (its title column). An end at 70 is past every interaction's
     * timestamp, the segment's start included, and is refused; an end at 90 is stored.
     */
    public function test_learner_end_inside_a_skip_segment_is_refused(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student] = $this->setup_activity(0, 0);
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_item($instance, [
            'type' => 'skipsegment',
            'timestamp' => 55,
            'title' => '90',
            'hascompletion' => 0,
            'xp' => 0,
        ]);
        $this->setUser($student);

        \interactivevideo_util::store_video_window($cm, $context, 0, 70);
        $this->assertSame([0.0, 0.0], $this->window($instance), 'an end inside the skip segment was stored');

        // Control: an end at the segment's end is stored.
        \interactivevideo_util::store_video_window($cm, $context, 0, 90);
        $this->assertSame([0.0, 90.0], $this->window($instance));
    }

    /**
     * A learner's end at or below the stored start is refused, even past every interaction.
     *
     * Such a window reads as no window, so the interactions before the author's start would count again.
     */
    public function test_learner_end_at_or_below_the_start_is_refused(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student] = $this->setup_activity(60, 0);
        $this->setUser($student);

        \interactivevideo_util::store_video_window($cm, $context, 0, 55);
        $this->assertSame([60.0, 0.0], $this->window($instance), 'an end below the start was stored');
        \interactivevideo_util::store_video_window($cm, $context, 0, 60);
        $this->assertSame([60.0, 0.0], $this->window($instance), 'an end at the start was stored');

        // Control: an end above the start is stored.
        \interactivevideo_util::store_video_window($cm, $context, 0, 120);
        $this->assertSame([60.0, 120.0], $this->window($instance));
    }

    /**
     * A window the database holds as NULL, which an activity created without the field has, is no easier to shorten.
     *
     * The control is the same learner's write of an end that keeps every interaction, which is stored.
     */
    public function test_a_null_end_is_filled_under_the_same_rule(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, $cm, $context, $student] = $this->setup_activity(10, 0);
        $DB->set_field('interactivevideo', 'endtime', null, ['id' => $instance->id]);
        $this->setUser($student);

        // After the start and before the last interaction, so only the rule on interactions can refuse it.
        \interactivevideo_util::store_video_window($cm, $context, 0, 30);
        $this->assertNull($DB->get_field('interactivevideo', 'endtime', ['id' => $instance->id], MUST_EXIST));
        $this->assertSame(10.0, $this->window($instance)[0], 'the start the author chose moved');

        \interactivevideo_util::store_video_window($cm, $context, 0, 120);
        $this->assertSame([10.0, 120.0], $this->window($instance));
    }

    /**
     * The player's request goes through the helper the rules above live in, and writes nothing itself.
     *
     * Reads the source, since ajax.php cannot run in a test.
     */
    public function test_the_action_writes_through_the_helper(): void {
        $source = file_get_contents(__DIR__ . '/../ajax.php');
        $this->assertSame(1, preg_match("/case 'update_videotime':(.*?)\n    case '/s", $source, $case));
        $this->assertStringContainsString('interactivevideo_util::store_video_window(', $case[1]);
        $this->assertStringNotContainsString('set_field', $case[1]);
    }
}
