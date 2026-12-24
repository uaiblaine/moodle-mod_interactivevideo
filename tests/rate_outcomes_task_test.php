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

use mod_interactivevideo\local\outcome_mapping;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * A mapping change re-rates everyone with progress, out of band.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\task\rate_outcomes::class)]
#[CoversMethod(\mod_interactivevideo\local\outcome_mapping::class, 'rate_all')]
#[CoversMethod(\mod_interactivevideo\local\outcome_mapping::class, 'queue_backfill_if_changed')]
#[CoversClass(\mod_interactivevideo\local\outcome_source::class)]
final class rate_outcomes_task_test extends \advanced_testcase {
    /** @var string */
    private const TASK = '\mod_interactivevideo\task\rate_outcomes';

    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $instance;

    /** @var \stdClass The outcome grade item record. */
    private $outcomeitem;

    /** @var int */
    private $outcomeid;

    /**
     * A course, an activity with an outcome, and outcomes enabled.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enableoutcomes', 1);

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->instance = $generator->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $this->course->id]);

        $scale = $generator->create_scale(['scale' => 'Low,Mid,High', 'courseid' => $this->course->id]);
        $outcome = $generator->create_grade_outcome([
            'courseid' => $this->course->id,
            'shortname' => 'o1',
            'fullname' => 'Outcome 1',
            'scaleid' => $scale->id,
        ]);
        $this->outcomeid = (int) $outcome->id;
        $this->outcomeitem = $generator->create_grade_item([
            'courseid' => $this->course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'interactivevideo',
            'iteminstance' => $this->instance->id,
            'itemnumber' => 1000,
            'itemname' => $outcome->fullname,
            'outcomeid' => $outcome->id,
        ]);
    }

    /**
     * Insert a completion record directly, as if the learner attempted before any mapping existed.
     *
     * @param \stdClass $user
     * @param array $details Interaction id => xp earned out of 10.
     * @return int The record id.
     */
    private function seed_progress(\stdClass $user, array $details): int {
        global $DB;
        $encoded = [];
        foreach ($details as $itemid => $xp) {
            $encoded[] = json_encode(['id' => $itemid, 'xp' => $xp, 'percent' => $xp / 10]);
        }
        return $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $this->instance->id,
            'userid' => $user->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'completeditems' => json_encode(array_map('strval', array_keys($details))),
            'completionpercentage' => 100,
            'completiondetails' => json_encode($encoded),
            'xp' => array_sum($details),
        ]);
    }

    /**
     * A user's rating on the outcome item.
     *
     * @param \stdClass $user
     * @return int|null
     */
    private function rating(\stdClass $user): ?int {
        global $DB;
        $final = $DB->get_field('grade_grades', 'finalgrade', ['itemid' => $this->outcomeitem->id, 'userid' => $user->id]);
        return ($final === false || $final === null) ? null : (int) $final;
    }

    /**
     * The mapping stored on an interaction, as an advanced JSON string.
     *
     * @param array $entry
     * @return string
     */
    private function advanced(array $entry): string {
        return json_encode(['autolaunch' => 1, 'outcomes' => [$this->outcomeid => $entry]]);
    }

    /**
     * Only a real change queues a pass, and repeated changes share one.
     */
    public function test_queue_backfill_if_changed(): void {
        global $DB;
        $score = ['mode' => 'score', 'thresholds' => [0, 51, 86]];
        $mapping = [$this->outcomeid => $score];

        // New interaction without a mapping: nothing to do.
        $this->assertFalse(outcome_mapping::queue_backfill_if_changed('interactivevideo', $this->instance->id, null, []));
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => self::TASK]));

        // New interaction with a mapping.
        $this->assertTrue(outcome_mapping::queue_backfill_if_changed('interactivevideo', $this->instance->id, null, $mapping));
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => self::TASK]));

        // Same mapping saved again: no change, and the pass already queued is reused anyway.
        $stored = $this->advanced($score);
        $this->assertFalse(
            outcome_mapping::queue_backfill_if_changed('interactivevideo', $this->instance->id, $stored, $mapping, 10, 10)
        );
        outcome_mapping::queue_backfill('interactivevideo', $this->instance->id);
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => self::TASK]));

        // A weight change on a mapped interaction counts.
        $this->assertTrue(
            outcome_mapping::queue_backfill_if_changed('interactivevideo', $this->instance->id, $stored, $mapping, 10, 20)
        );
        // Removing the mapping counts too.
        $this->assertTrue(outcome_mapping::queue_backfill_if_changed('interactivevideo', $this->instance->id, $stored, []));

        // Outcomes disabled: never queue.
        set_config('enableoutcomes', 0);
        $DB->delete_records('task_adhoc', ['classname' => self::TASK]);
        outcome_mapping::queue_backfill('interactivevideo', $this->instance->id);
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => self::TASK]));
    }

    /**
     * The pass rates every learner with progress from the current mapping.
     */
    public function test_rate_all_rates_existing_progress(): void {
        $generator = $this->getDataGenerator();
        $ivgenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $high = $generator->create_and_enrol($this->course, 'student');
        $low = $generator->create_and_enrol($this->course, 'student');
        $none = $generator->create_and_enrol($this->course, 'student');

        $item = $ivgenerator->create_item($this->instance, [
            'xp' => 10,
            'completiontracking' => 'complete',
            'advanced' => $this->advanced(['mode' => 'score', 'thresholds' => [0, 51, 86]]),
        ]);
        $this->seed_progress($high, [$item->id => 9]);
        $this->seed_progress($low, [$item->id => 3]);

        outcome_mapping::queue_backfill('interactivevideo', $this->instance->id);
        $this->runAdhocTasks(self::TASK);

        $this->assertSame(3, $this->rating($high));
        $this->assertSame(1, $this->rating($low));
        $this->assertNull($this->rating($none));

        // Thresholds tightened: the same progress now rates lower.
        global $DB;
        $DB->set_field('interactivevideo_items', 'advanced', $this->advanced([
            'mode' => 'score', 'thresholds' => [0, 95, 99],
        ]), ['id' => $item->id]);
        outcome_mapping::queue_backfill('interactivevideo', $this->instance->id);
        $this->runAdhocTasks(self::TASK);

        $this->assertSame(1, $this->rating($high));
        $this->assertSame(1, $this->rating($low));
    }

    /**
     * Interactions the learner cannot reach do not count, exactly as for the activity grade.
     */
    public function test_rate_all_ignores_unreachable_items(): void {
        $generator = $this->getDataGenerator();
        $ivgenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $student = $generator->create_and_enrol($this->course, 'student');

        $score = ['mode' => 'score', 'thresholds' => [0, 51, 86]];
        $reachable = $ivgenerator->create_item($this->instance, [
            'xp' => 10, 'completiontracking' => 'complete', 'advanced' => $this->advanced($score),
        ]);
        // The instance is trimmed to 60 seconds; this one sits beyond it.
        $beyond = $ivgenerator->create_item($this->instance, [
            'xp' => 10, 'completiontracking' => 'complete', 'timestamp' => 120, 'advanced' => $this->advanced($score),
        ]);
        $this->seed_progress($student, [$reachable->id => 3, $beyond->id => 10]);

        outcome_mapping::rate_all('interactivevideo', $this->instance->id);
        $this->assertSame(1, $this->rating($student));
    }

    /**
     * A pass over an activity that no longer exists, or has nothing mapped, does nothing.
     */
    public function test_rate_all_is_harmless_without_work(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $item = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($this->instance, ['xp' => 10, 'completiontracking' => 'complete']);
        $this->seed_progress($student, [$item->id => 9]);

        outcome_mapping::rate_all('interactivevideo', $this->instance->id);
        $this->assertSame(0, $DB->count_records('grade_grades', ['itemid' => $this->outcomeitem->id]));

        outcome_mapping::rate_all('interactivevideo', $this->instance->id + 1000);
        outcome_mapping::rate_all('nosuchmodule', $this->instance->id);
        $this->assertSame(0, $DB->count_records('grade_grades', ['itemid' => $this->outcomeitem->id]));

        // The task itself tolerates missing custom data.
        $task = new \mod_interactivevideo\task\rate_outcomes();
        $task->set_custom_data([]);
        $task->execute();
        $this->assertFalse($task->retry_until_success());
    }

    /**
     * Run the queued rating passes.
     *
     * @return void
     */
    private function run_passes(): void {
        global $DB;
        foreach ($DB->get_records('task_adhoc', ['classname' => self::TASK], 'id') as $row) {
            $task = \core\task\manager::adhoc_task_from_record($row);
            $task->execute();
        }
        $DB->delete_records('task_adhoc', ['classname' => self::TASK]);
    }

    /**
     * Unlinking the last interaction that feeds an outcome removes the ratings it left, and a teacher's own stays.
     *
     * @param bool $history Whether the site keeps a grade history, which names the source of each rating.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('history_provider')]
    public function test_the_last_link_takes_its_ratings_with_it(bool $history): void {
        global $CFG, $DB;
        $CFG->disablegradehistory = $history ? 0 : 1;
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $learner = $generator->create_and_enrol($this->course, 'student');
        $regraded = $generator->create_and_enrol($this->course, 'student');
        $fixed = ['mode' => 'fixed', 'level' => 3];
        $item = $generator->get_plugin_generator('mod_interactivevideo')
            ->create_item($this->instance, ['advanced' => $this->advanced($fixed)]);
        foreach ([$learner, $regraded] as $user) {
            $this->setUser($user);
            \interactivevideo_util::save_progress(
                $this->instance->id,
                $user->id,
                '[]',
                json_encode(['id' => (string) $item->id]),
                true,
                'richtext'
            );
            $this->assertSame(3, $this->rating($user), 'precondition: the interaction rated them');
        }

        // The link goes, and a teacher rates one learner by hand before the pass runs.
        $this->setUser($teacher);
        outcome_mapping::queue_backfill_if_changed('interactivevideo', $this->instance->id, $item->advanced, []);
        $DB->set_field('interactivevideo_items', 'advanced', '{}', ['id' => $item->id]);
        $outcome = \grade_item::fetch(['id' => $this->outcomeitem->id]);
        $outcome->update_final_grade($regraded->id, 2, 'gradebook', false, FORMAT_MOODLE, $teacher->id);
        $this->setAdminUser();
        $this->run_passes();

        $this->assertNull($this->rating($learner));
        $this->assertSame(2, $this->rating($regraded), 'control: the teacher rated this one');
    }

    /**
     * Sites with and without a grade history.
     *
     * @return array
     */
    public static function history_provider(): array {
        return ['with a history' => [true], 'without one' => [false]];
    }

    /**
     * An outcome another interaction still names keeps its ratings, even when learners do not reach that interaction.
     */
    public function test_an_outcome_still_linked_keeps_its_ratings(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $learner = $generator->create_and_enrol($this->course, 'student');
        $plugingenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $advanced = $this->advanced(['mode' => 'fixed', 'level' => 3]);
        $gone = $plugingenerator->create_item($this->instance, ['advanced' => $advanced]);
        // Outside the video's window, so no learner reaches it.
        $kept = $plugingenerator->create_item($this->instance, ['advanced' => $advanced, 'timestamp' => 5000]);
        $this->setUser($learner);
        \interactivevideo_util::save_progress(
            $this->instance->id,
            $learner->id,
            '[]',
            json_encode(['id' => (string) $gone->id]),
            true,
            'richtext'
        );
        $this->assertSame(3, $this->rating($learner), 'precondition');

        $this->setAdminUser();
        $DB->delete_records('interactivevideo_items', ['id' => $gone->id]);
        outcome_mapping::queue_backfill('interactivevideo', $this->instance->id, [$this->outcomeid]);
        $this->run_passes();
        $this->assertSame(3, $this->rating($learner));

        // Control: with the other link gone as well, the rating goes.
        $DB->delete_records('interactivevideo_items', ['id' => $kept->id]);
        outcome_mapping::queue_backfill('interactivevideo', $this->instance->id, [$this->outcomeid]);
        $this->run_passes();
        $this->assertNull($this->rating($learner));
    }

    /**
     * Deleting an interaction hands the pass the outcomes it fed.
     */
    public function test_the_deletion_names_the_outcomes_it_unlinks(): void {
        global $CFG;
        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        $start = strpos($ajax, "case 'delete_item':");
        $body = substr($ajax, $start, strpos($ajax, 'break;', $start) - $start);
        $this->assertMatchesRegularExpression(
            '~\$unlinked = array_keys\([^;]*parse_mapping\(\$deleteditem\)\);.*queue_backfill\([^;]*\$unlinked~s',
            $body
        );
    }

    /**
     * A mapping changed while a pass runs queues another, and changes made within a minute share one.
     */
    public function test_a_change_during_a_pass_queues_another(): void {
        global $DB;
        // On a whole minute, so the seconds below stay inside one.
        $clock = $this->mock_clock_with_frozen(1800000000);
        outcome_mapping::queue_backfill('interactivevideo', $this->instance->id);
        $clock->bump(59);
        outcome_mapping::queue_backfill('interactivevideo', $this->instance->id);
        $running = $DB->get_records('task_adhoc', ['classname' => self::TASK]);
        $this->assertCount(1, $running, 'control: one pass for the two changes');
        $running = reset($running);
        $changed = $clock->time();

        // Cron starts it: its row stays until it ends.
        $clock->set_to((int) $running->nextruntime);
        $DB->set_field('task_adhoc', 'timestarted', $clock->time(), ['id' => $running->id]);
        outcome_mapping::queue_backfill('interactivevideo', $this->instance->id);

        $waiting = $DB->get_records('task_adhoc', ['classname' => self::TASK, 'timestarted' => null]);
        $this->assertCount(1, $waiting);
        // The interaction's row is written after its change is queued, so no pass starts in the minute that follows.
        $this->assertGreaterThanOrEqual($changed + MINSECS, (int) $running->nextruntime);
        $this->assertGreaterThanOrEqual($clock->time() + MINSECS, (int) reset($waiting)->nextruntime);
    }
}
