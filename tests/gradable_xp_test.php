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
 * XP earned on an interaction that left the learner's reach does not count in the grade.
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
     * XP no detail explains stays: legacy details carry none, and nothing says which interaction it came from.
     */
    public function test_xp_no_detail_explains_stays(): void {
        $details = [(object) ['id' => 1, 'xp' => 10], (object) ['id' => 2], (object) ['id' => 3, 'xp' => 5, 'deleted' => true]];
        $this->assertSame(20.0, report_helper::gradable_xp(30.0, $details, ['1', '2'], [2 => 10.0]));
        $this->assertSame(30.0, report_helper::gradable_xp(30.0, $details, ['1', '2'], [1 => 10.0, 2 => 0.0]), 'control');
    }
}
