<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * What of a learner's XP counts in the grade once an interaction left their reach or is worth less than it was.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\mod_interactivevideo\report_helper::class, 'gradable_xp')]
#[CoversClass(\mod_interactivevideo\local\learner_results::class)]
#[CoversFunction('interactivevideo_get_user_grades')]
final class gradable_xp_test extends \advanced_testcase {
    /**
     * The ways an interaction leaves the learner's reach.
     *
     * @return array
     */
    public static function leaving_provider(): array {
        return ['deleted' => ['deleted'], 'trimmed away' => ['trimmed'], 'skipped' => ['skipped'], 'disabled' => ['disabled']];
    }

    /**
     * The grade agrees with the completion percentage once an interaction the learner completed is out of reach.
     *
     * @param string $way How it left.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('leaving_provider')]
    public function test_the_grade_leaves_out_an_interaction_out_of_reach(string $way): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $course = $generator->create_course();
        $instance = $plugingenerator->create_instance(['course' => $course->id, 'grade' => 100, 'endtime' => 60]);
        $first = $plugingenerator->create_item($instance, ['timestamp' => 5, 'type' => 'iframe']);
        $second = $plugingenerator->create_item($instance, ['timestamp' => 20]);
        $plugingenerator->create_item($instance, ['timestamp' => 30]);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);
        $save = fn(\stdClass $item) => \interactivevideo_util::save_progress(
            $instance->id,
            $student->id,
            '[]',
            json_encode(['id' => (string) $item->id]),
            true,
            'richtext'
        );
        $grade = function () use ($instance, $student): float {
            $grades = grade_get_grades($instance->course, 'mod', 'interactivevideo', $instance->id, $student->id);
            return (float) $grades->items[0]->grades[$student->id]->grade;
        };
        $save($first);
        $this->assertEqualsWithDelta(33.33, $grade(), 0.01, 'control: within reach it counts');

        $enabled = get_config('mod_interactivevideo', 'enablecontenttypes');
        match ($way) {
            'deleted' => $DB->delete_records('interactivevideo_items', ['id' => $first->id]),
            'trimmed' => $DB->set_field('interactivevideo', 'starttime', 10, ['id' => $instance->id]),
            'skipped' => $plugingenerator->create_item(
                $instance,
                ['type' => 'skipsegment', 'timestamp' => 2, 'title' => '10', 'hascompletion' => 0, 'xp' => 0]
            ),
            'disabled' => set_config(
                'enablecontenttypes',
                implode(',', array_diff(explode(',', $enabled), ['ivplugin_iframe'])),
                'mod_interactivevideo'
            ),
        };
        \interactivevideo_util::invalidate_items_cache($instance->id);
        $record = $save($second);

        $this->assertEquals(50, $record->completionpercentage, 'precondition: one of the two left is done');
        $this->assertEqualsWithDelta(50.0, $grade(), 0.01);
        $this->assertEquals(20, (float) $record->xp, 'the stored XP keeps what the learner earned');

        // The whole activity's grades, which core also asks for on a rename, say the same.
        grade_update('mod/interactivevideo', $course->id, 'mod', 'interactivevideo', $instance->id, 0, (object) [
            'userid' => $student->id,
            'rawgrade' => 1,
        ]);
        interactivevideo_update_grades($DB->get_record('interactivevideo', ['id' => $instance->id]));
        $this->assertEqualsWithDelta(50.0, $grade(), 0.01);

        if ($way === 'disabled') {
            set_config('enablecontenttypes', $enabled, 'mod_interactivevideo');
            \interactivevideo_util::invalidate_items_cache($instance->id);
            $save($second);
            $this->assertEqualsWithDelta(66.67, $grade(), 0.01, 'back within reach, it counts again');
        }
    }

    /**
     * An interaction whose XP was lowered after a learner completed it counts in the grade for what it is worth now.
     *
     * The learner's next save of either interaction, and an update of the whole activity's grades, say the same; the
     * stored XP keeps what was earned, so that raising the XP again gives it back.
     */
    public function test_the_grade_counts_lowered_xp_at_its_present_worth(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $course = $generator->create_course();
        $instance = $plugingenerator->create_instance(['course' => $course->id, 'grade' => 100, 'endtime' => 60]);
        $first = $plugingenerator->create_item($instance, ['timestamp' => 5, 'xp' => 10]);
        $second = $plugingenerator->create_item($instance, ['timestamp' => 20, 'xp' => 10]);
        $third = $plugingenerator->create_item($instance, ['timestamp' => 30, 'xp' => 8]);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);
        $save = fn(\stdClass $item) => \interactivevideo_util::save_progress(
            $instance->id,
            $student->id,
            '[]',
            json_encode(['id' => (string) $item->id]),
            true,
            'richtext'
        );
        $grade = function () use ($instance, $student): float {
            $grades = grade_get_grades($instance->course, 'mod', 'interactivevideo', $instance->id, $student->id);
            return (float) $grades->items[0]->grades[$student->id]->grade;
        };
        $worth = function (float $xp) use ($DB, $first, $instance): void {
            $DB->set_field('interactivevideo_items', 'xp', $xp, ['id' => $first->id]);
            \interactivevideo_util::invalidate_items_cache($instance->id);
        };
        $save($first);
        $this->assertEqualsWithDelta(35.71, $grade(), 0.01, 'control: 10 of 28');

        $worth(2);
        interactivevideo_update_grades($DB->get_record('interactivevideo', ['id' => $instance->id]));
        $this->assertEqualsWithDelta(10.0, $grade(), 0.01, 'the whole activity: 2 of 20');
        $save($third);
        $this->assertEqualsWithDelta(50.0, $grade(), 0.01, 'another interaction saved: 2 and 8 of 20');
        $record = $save($first);
        $this->assertEqualsWithDelta(50.0, $grade(), 0.01, 'the same interaction saved again');
        $this->assertEquals(18, (float) $record->xp, 'the stored XP keeps what the learner earned');

        $worth(12);
        $save($third);
        $this->assertEqualsWithDelta(60.0, $grade(), 0.01, 'raised again: 10 and 8 of 30');
    }

    /**
     * A partial score stays the same share of an interaction whose XP was lowered, also after the learner's next save.
     */
    public function test_a_partial_score_stays_partial_when_the_xp_is_lowered(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $course = $generator->create_course();
        $instance = $plugingenerator->create_instance(['course' => $course->id, 'grade' => 100]);
        $quiz = $plugingenerator->create_item($instance, ['xp' => 10, 'completiontracking' => 'completepass']);
        $student = $generator->create_and_enrol($course, 'student');
        $this->setUser($student);
        $save = fn(float $xp) => \interactivevideo_util::save_progress(
            $instance->id,
            $student->id,
            '[]',
            json_encode(['id' => (string) $quiz->id, 'xp' => $xp]),
            true,
            'richtext'
        );
        $grade = function () use ($instance, $student): float {
            $grades = grade_get_grades($instance->course, 'mod', 'interactivevideo', $instance->id, $student->id);
            return (float) $grades->items[0]->grades[$student->id]->grade;
        };
        $worth = function (float $xp) use ($DB, $quiz, $instance): void {
            $DB->set_field('interactivevideo_items', 'xp', $xp, ['id' => $quiz->id]);
            \interactivevideo_util::invalidate_items_cache($instance->id);
            interactivevideo_update_grades($DB->get_record('interactivevideo', ['id' => $instance->id]));
        };
        $save(5);
        $this->assertEqualsWithDelta(50.0, $grade(), 0.01, 'control: 5 of 10');
        $worth(2);
        $this->assertEqualsWithDelta(50.0, $grade(), 0.01, 'half of 2');
        $worth(5);
        $this->assertEqualsWithDelta(50.0, $grade(), 0.01, 'half of 5');

        $record = $save(1);
        $this->assertEqualsWithDelta(50.0, $grade(), 0.01, 'a lower score leaves the better one: half of 5');
        $this->assertEquals(5, (float) $record->xp, 'the stored XP keeps what the learner earned');
        $record = $save(4);
        $this->assertEqualsWithDelta(80.0, $grade(), 0.01, 'a better score counts: 4 of 5');
        $this->assertEquals(5, (float) $record->xp);

        $worth(20);
        $this->assertEqualsWithDelta(25.0, $grade(), 0.01, 'raised, it counts what was earned: 5 of 20');
        $save(4);
        $this->assertEqualsWithDelta(25.0, $grade(), 0.01, 'and a save says the same');
        $worth(5);
        $save(5);
        $this->assertEqualsWithDelta(100.0, $grade(), 0.01, 'control: full marks are full');
    }

    /**
     * The share is the detail's percent; one that says nothing, or more than all of it, leaves the XP bounded by the worth.
     */
    public function test_the_share_is_read_from_the_percent(): void {
        $count = fn($percent) => report_helper::gradable_xp(5.0, [(object) ['id' => 1, 'xp' => 5, 'percent' => $percent]], ['1'], [
            1 => 4.0,
        ]);
        $this->assertSame(2.0, $count(0.5));
        $this->assertSame(2.0, $count('0.5'));
        foreach ([null, 0, 'x', 1, 1.6] as $percent) {
            $this->assertSame(4.0, $count($percent), var_export($percent, true));
        }
    }

    /**
     * XP that an older quiz rounded to a whole number beside an exact percent is the learner's, while the worth stands.
     *
     * @param int $xp The stored XP.
     * @param float $percent The stored percent.
     * @param int $worth What the interaction is worth now.
     * @param float $counted The XP that counts.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('rounded_xp_provider')]
    public function test_xp_rounded_beside_its_percent_loses_nothing(int $xp, float $percent, int $worth, float $counted): void {
        $detail = (object) ['id' => 1, 'xp' => $xp, 'percent' => $percent];
        $this->assertEqualsWithDelta($counted, report_helper::gradable_xp($xp, [$detail], ['1'], [1 => $worth]), 0.0001);
    }

    /**
     * Quizzes of older versions, untouched and lowered afterwards.
     *
     * @return array
     */
    public static function rounded_xp_provider(): array {
        return [
            'rounded up, 2 of 3 on 10' => [7, 2 / 3, 10, 7.0],
            'rounded up, 2 of 3 on 1' => [1, 2 / 3, 1, 1.0],
            'rounded up, 3 of 4 on 2' => [2, 3 / 4, 2, 2.0],
            'rounded up from a half' => [1, 1 / 2, 1, 1.0],
            'rounded down, 1 of 3 on 10' => [3, 1 / 3, 10, 3.0],
            'control: lowered since' => [7, 2 / 3, 6, 4.0],
            'control: lowered to a worth it exceeds' => [7, 2 / 3, 4, 8 / 3],
        ];
    }

    /**
     * XP no detail explains stays: legacy details carry none, and nothing says which interaction it came from.
     */
    public function test_xp_no_detail_explains_stays(): void {
        $details = [(object) ['id' => 1, 'xp' => 10], (object) ['id' => 2], (object) ['id' => 3, 'xp' => 5, 'deleted' => true]];
        $this->assertSame(20.0, report_helper::gradable_xp(30.0, $details, ['1', '2'], [2 => 10.0]));
        $this->assertSame(30.0, report_helper::gradable_xp(30.0, $details, ['1', '2'], [1 => 10.0, 2 => 0.0]), 'control');
        $this->assertSame(22.0, report_helper::gradable_xp(30.0, $details, ['1', '2'], [1 => 2.0, 2 => 10.0]), 'only what 1 says');
        $this->assertSame(30.0, report_helper::gradable_xp(30.0, $details, ['2'], [1 => 2.0, 2 => 10.0]), 'not completed');
    }
}
