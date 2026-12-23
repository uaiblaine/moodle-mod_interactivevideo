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
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once(__DIR__ . '/fixtures/recording_lock_factory.php');
require_once(__DIR__ . '/fixtures/throwing_lock_factory.php');
require_once(__DIR__ . '/fixtures/tracking_lock_factory.php');
require_once(__DIR__ . '/fixtures/completion_lock_probe.php');
require_once(__DIR__ . '/fixtures/dying_observer.php');
require_once(__DIR__ . '/fixtures/racing_lock_factory.php');
require_once(__DIR__ . '/fixtures/duplicate_progress.php');

use mod_interactivevideo\local\reconciler_state;
use mod_interactivevideo\local\learner_results;
use mod_interactivevideo\tests\fixtures\completion_lock_probe;
use mod_interactivevideo\tests\fixtures\dying_observer;
use mod_interactivevideo\tests\fixtures\duplicate_progress;
use mod_interactivevideo\tests\fixtures\racing_lock_factory;
use mod_interactivevideo\tests\fixtures\recording_lock_factory;
use mod_interactivevideo\tests\fixtures\throwing_lock_factory;
use mod_interactivevideo\tests\fixtures\tracking_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * The reconciler's merge of duplicate completion rows, and the readers of the logs it leaves.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\mod_interactivevideo\completion_reconciler::class)]
#[CoversClass(\mod_interactivevideo\task\reconcile_completion::class)]
#[CoversFunction('xmldb_interactivevideo_upgrade')]
#[CoversMethod(\interactivevideo_util::class, 'get_newest_log')]
#[CoversMethod(\interactivevideo_util::class, 'is_progress_complete')]
#[CoversMethod(\interactivevideo_util::class, 'update_grade_from_xp')]
#[CoversMethod(\interactivevideo_util::class, 'save_log')]
#[CoversMethod(\interactivevideo_util::class, 'get_log')]
#[CoversMethod(\interactivevideo_util::class, 'get_recording_log_id')]
#[CoversMethod(\interactivevideo_util::class, 'save_progress')]
#[CoversMethod(\interactivevideo_util::class, 'delete_completion_data')]
final class completion_reconciler_test extends \advanced_testcase {
    use duplicate_progress;

    /**
     * Make the pair unique again after a test that needed two rows.
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->forbid_duplicate_progress();
        parent::tearDown();
    }

    /**
     * An activity from the module generator, so it has a grade item, with its interactions.
     *
     * @param array $overrides Instance field overrides.
     * @param int $itemcount How many gradable interactions, each worth 10 XP.
     * @param array $courseoptions Course fields.
     * @return array [course, instance, cm, item ids]
     */
    private function activity(array $overrides = [], int $itemcount = 2, array $courseoptions = []): array {
        $course = $this->getDataGenerator()->create_course($courseoptions);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $course->id] + $overrides);
        $items = [];
        for ($i = 0; $i < $itemcount; $i++) {
            $items[] = (int) $generator->create_item($instance, ['xp' => 10, 'timestamp' => 5 + $i])->id;
        }
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        return [$course, $instance, $cm, $items];
    }

    /**
     * Insert one completion row as a race would have left it.
     *
     * @param int $instanceid The interactive video instance id.
     * @param int $userid The learner.
     * @param array $completed Completed item ids.
     * @param array $details Detail objects as arrays, encoded per entry as the plugin stores them.
     * @param array $fields Further column values.
     * @return int The row id.
     */
    private function insert_completion(
        int $instanceid,
        int $userid,
        array $completed = [],
        array $details = [],
        array $fields = []
    ): int {
        global $DB;
        return $this->insert_progress_row((object) ($fields + [
            'cmid' => $instanceid,
            'userid' => $userid,
            'timecreated' => time(),
            'timecompleted' => 0,
            'xp' => 0,
            'completeditems' => json_encode(array_map('strval', $completed)),
            'completionpercentage' => 0,
            'completiondetails' => json_encode(array_map('json_encode', $details)),
        ]));
    }

    /**
     * Insert one log row.
     *
     * @param int $instanceid The interactive video instance id.
     * @param int $userid The learner.
     * @param int $itemid The interaction.
     * @param int $completionid The completion row it belongs to.
     * @param int $modified Its timemodified.
     * @param string $text Its text1.
     * @return int The row id.
     */
    private function insert_log(int $instanceid, int $userid, int $itemid, int $completionid, int $modified, string $text): int {
        global $DB;
        return (int) $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $userid,
            'cmid' => $instanceid,
            'annotationid' => $itemid,
            'completionid' => $completionid,
            'timecreated' => $modified,
            'timemodified' => $modified,
            'text1' => $text,
        ]);
    }

    /**
     * The only completion row of a learner, decoded details keyed by interaction id.
     *
     * @param int $instanceid The interactive video instance id.
     * @param int $userid The learner.
     * @return array [the row, details keyed by id]
     */
    private function merged(int $instanceid, int $userid): array {
        global $DB;
        $row = $DB->get_record('interactivevideo_completion', ['cmid' => $instanceid, 'userid' => $userid], '*', MUST_EXIST);
        $details = [];
        foreach ((array) json_decode($row->completiondetails) as $entry) {
            $detail = json_decode($entry);
            $details[(int) $detail->id] = $detail;
        }
        return [$row, $details];
    }

    /**
     * Point the completion locks at the throwing factory, failing for the named learners.
     *
     * @param int $instanceid The interactive video instance id.
     * @param array $userids Learners whose lock throws.
     * @return void
     */
    private function fail_locks_for(int $instanceid, array $userids): void {
        global $CFG;
        $CFG->lock_factory = '\\' . throwing_lock_factory::class;
        throwing_lock_factory::$failon = array_map(function ($userid) use ($instanceid) {
            return "completion_{$instanceid}_{$userid}";
        }, $userids);
    }

    /**
     * A pair whose merge throws is reported and counted, and the pairs after it are still merged.
     *
     * @return void
     */
    public function test_a_failing_duplicate_pair_does_not_stop_the_next(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance] = $this->activity([], 1);
        $first = (int) $this->getDataGenerator()->create_user()->id;
        $second = (int) $this->getDataGenerator()->create_user()->id;
        foreach ([$first, $first, $second, $second] as $userid) {
            $this->insert_completion((int) $instance->id, $userid);
        }

        $this->fail_locks_for((int) $instance->id, [$first]);
        $said = [];
        try {
            $summary = completion_reconciler::run(0, false, function ($message) use (&$said) {
                $said[] = $message;
            });
        } finally {
            throwing_lock_factory::$failon = [];
        }

        $this->assertSame(1, $summary['failed']);
        $this->assertSame(1, $summary['deduped']);
        $this->assertSame(2, $DB->count_records('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $first]));
        $this->assertSame(1, $DB->count_records('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $second]));
        $failures = array_values(array_filter($said, function ($message) {
            return strpos($message, '[FAIL]') === 0;
        }));
        $this->assertCount(1, $failures);
        $this->assertStringContainsString("userid={$first}", $failures[0]);
    }

    /**
     * The log pass carries on past a learner whose repair throws too, and the task prints the count.
     *
     * @return void
     */
    public function test_a_failing_log_pair_does_not_stop_the_next(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $rows = [];
        foreach (['first', 'second'] as $name) {
            $userid = (int) $this->getDataGenerator()->create_user()->id;
            // The drift the pass repairs: the detail survived, completeditems lost the id.
            $rows[$name] = [$userid, $this->insert_completion((int) $instance->id, $userid, [], [
                ['id' => $item, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => 1700000000000],
            ])];
            $this->insert_log((int) $instance->id, $userid, $item, $rows[$name][1], time(), '');
        }

        $this->fail_locks_for((int) $instance->id, [$rows['first'][0]]);
        try {
            ob_start();
            (new \mod_interactivevideo\task\reconcile_completion())->execute();
            $output = ob_get_clean();
        } finally {
            throwing_lock_factory::$failon = [];
        }

        $this->assertStringContainsString('failed 1.', $output);
        $this->assertStringContainsString("[FAIL] cmid={$instance->id} userid={$rows['first'][0]}", $output);
        $repaired = $DB->get_field('interactivevideo_completion', 'completeditems', ['id' => $rows['second'][1]]);
        $this->assertSame([(string) $item], json_decode($repaired), 'the pair after the failing one was not repaired');
        $untouched = $DB->get_field('interactivevideo_completion', 'completeditems', ['id' => $rows['first'][1]]);
        $this->assertSame([], json_decode($untouched));
    }

    /**
     * The earliest reached-the-end instant survives whichever row holds it; the resume point is filled only.
     *
     * @return void
     */
    public function test_timeended_keeps_the_earliest_and_lastviewed_is_only_filled(): void {
        $this->resetAfterTest();
        [, $instance] = $this->activity([], 1);
        $id = (int) $instance->id;
        $cases = [
            // Survivor's later than the removed row's: lowered.
            'later' => [['timeended' => 5000, 'lastviewed' => 30], ['timeended' => 1000, 'lastviewed' => 50], 1000, 30],
            // Survivor's earlier: kept.
            'earlier' => [['timeended' => 500], ['timeended' => 1000], 500, 0],
            // Only the removed row reached the end: the learner keeps "watched to the end".
            'onlyextra' => [['timeended' => 0, 'lastviewed' => 0], ['timeended' => 700, 'lastviewed' => 42], 700, 42],
        ];
        $users = [];
        foreach ($cases as $name => [$survivor, $extra]) {
            $users[$name] = (int) $this->getDataGenerator()->create_user()->id;
            $this->insert_completion($id, $users[$name], [], [], $survivor);
            $this->insert_completion($id, $users[$name], [], [], $extra);
        }

        completion_reconciler::run();

        foreach ($cases as $name => [, , $timeended, $lastviewed]) {
            [$row] = $this->merged($id, $users[$name]);
            $this->assertEquals($timeended, (int) $row->timeended, "timeended, case {$name}");
            $this->assertEquals($lastviewed, (int) $row->lastviewed, "lastviewed, case {$name}");
        }
    }

    /**
     * Two below-threshold rows whose union meets the threshold leave a completion instant.
     *
     * @return void
     */
    public function test_timecompleted_is_stamped_when_the_union_meets_the_threshold(): void {
        $this->resetAfterTest();
        [, $instance, , [$one, $two]] = $this->activity(['completionpercentage' => 100]);
        $id = (int) $instance->id;
        $reached = (int) $this->getDataGenerator()->create_user()->id;
        $below = (int) $this->getDataGenerator()->create_user()->id;
        foreach ([[$reached, $one, $two], [$below, $one, $one]] as [$userid, $a, $b]) {
            foreach ([$a, $b] as $item) {
                $this->insert_completion($id, $userid, [$item], [['id' => $item, 'xp' => 10]], ['completionpercentage' => 50]);
            }
        }

        $before = time();
        completion_reconciler::run();

        [$row] = $this->merged($id, $reached);
        $this->assertEquals(100, (int) $row->completionpercentage);
        $this->assertGreaterThanOrEqual($before, (int) $row->timecompleted, 'a reached threshold has no completion instant');
        // The control: the same rows over the same interaction stay below the threshold and uncompleted.
        [$row] = $this->merged($id, $below);
        $this->assertEquals(50, (int) $row->completionpercentage);
        $this->assertEquals(0, (int) $row->timecompleted);
    }

    /**
     * For an interaction both rows carry, the detail showing more progress wins, field by field.
     *
     * @return void
     */
    public function test_the_detail_showing_more_progress_wins(): void {
        $this->resetAfterTest();
        [, $instance, , $items] = $this->activity([], 5);
        [$quiz, $quizcontrol, $analytics, $xponly, $plain] = $items;
        $id = (int) $instance->id;
        $userid = (int) $this->getDataGenerator()->create_user()->id;

        $survivor = [
            // A quiz attempt records when it finished: the later one is the learner's latest.
            ['id' => $quiz, 'timecompleted' => 1000000, 'xp' => 8],
            ['id' => $quizcontrol, 'timecompleted' => 3000000, 'xp' => 2],
            // The analytics content type, local_ivanalytics, records how much was watched.
            ['id' => $analytics, 'percentage' => 40, 'xp' => 10],
            ['id' => $xponly, 'xp' => 3],
            ['id' => $plain, 'note' => 'survivor'],
        ];
        $extra = [
            ['id' => $quiz, 'timecompleted' => 2000000, 'xp' => 5],
            ['id' => $quizcontrol, 'timecompleted' => 2000000, 'xp' => 9],
            ['id' => $analytics, 'percentage' => 90, 'xp' => 2],
            ['id' => $xponly, 'xp' => 7],
            ['id' => $plain, 'note' => 'extra'],
        ];
        $this->insert_completion($id, $userid, $items, $survivor);
        $this->insert_completion($id, $userid, $items, $extra);

        completion_reconciler::run();

        [$row, $details] = $this->merged($id, $userid);
        $this->assertEquals(2000000, $details[$quiz]->timecompleted, 'the later attempt lost to the earlier one');
        $this->assertEquals(5, $details[$quiz]->xp, 'timecompleted decides before xp');
        $this->assertEquals(3000000, $details[$quizcontrol]->timecompleted, 'an earlier attempt replaced a later one');
        $this->assertEquals(90, $details[$analytics]->percentage, 'the lower percentage won');
        $this->assertEquals(2, $details[$analytics]->xp, 'percentage decides before xp');
        $this->assertEquals(7, $details[$xponly]->xp);
        $this->assertSame('survivor', $details[$plain]->note, 'nothing tells these apart, so the survivor stays');
        $this->assertCount(5, $details);
        $this->assertEquals(5 + 2 + 2 + 7, (float) $row->xp, 'the XP is the sum of the chosen details');
    }

    /**
     * The union's grade is written and an activity whose only unmet rule the union meets is completed.
     *
     * @return void
     */
    public function test_the_merge_writes_the_grade_and_rederives_completion(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, [$one, $two]] = $this->activity(
            ['grade' => 100, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionpercentage' => 100],
            2,
            ['enablecompletion' => 1]
        );
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        foreach ([$one, $two] as $item) {
            $this->insert_completion(
                (int) $instance->id,
                (int) $student->id,
                [$item],
                [['id' => $item, 'xp' => 10]],
                ['completionpercentage' => 50, 'xp' => 10]
            );
        }
        $completion = new \completion_info(get_course($course->id));
        $cminfo = get_fast_modinfo($course->id)->get_cm($cm->id);
        // The precondition: neither row alone meets the rule, and nothing has been graded.
        $this->assertEquals(COMPLETION_INCOMPLETE, $completion->get_data($cminfo, false, $student->id)->completionstate);
        // What the duplicates cost meanwhile: core's read of the learner's row warns and takes either.
        $this->assertDebuggingCalled();
        $this->assertEmpty(grade_get_grades($course->id, 'mod', 'interactivevideo', $instance->id, $student->id)
            ->items[0]->grades[$student->id]->grade);

        completion_reconciler::run();

        $grades = grade_get_grades($course->id, 'mod', 'interactivevideo', $instance->id, $student->id);
        $this->assertEquals(100, (float) $grades->items[0]->grades[$student->id]->grade, 'the merged XP was not graded');
        $this->assertEquals(
            COMPLETION_COMPLETE,
            $completion->get_data($cminfo, false, $student->id)->completionstate,
            'completion was not re-derived from the merged row'
        );
    }

    /**
     * The outcomes are rated from the merged row.
     *
     * @return void
     */
    public function test_the_merge_rates_the_outcomes(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('enableoutcomes', 1);
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $instance = $generator->get_plugin_generator('mod_interactivevideo')->create_instance(['course' => $course->id]);
        $scale = $generator->create_scale(['scale' => 'Incompetent,Competent,Highly competent', 'courseid' => $course->id]);
        $outcome = $generator->create_grade_outcome([
            'courseid' => $course->id,
            'shortname' => 'o1',
            'fullname' => 'Outcome o1',
            'scaleid' => $scale->id,
        ]);
        $outcomeitem = $generator->create_grade_item([
            'courseid' => $course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'interactivevideo',
            'iteminstance' => $instance->id,
            'itemnumber' => 1000,
            'itemname' => $outcome->fullname,
            'outcomeid' => $outcome->id,
        ]);
        $items = [];
        foreach ([1, 2] as $position) {
            $items[] = (int) $generator->get_plugin_generator('mod_interactivevideo')->create_item($instance, [
                'xp' => 10,
                'timestamp' => $position,
                'completiontracking' => 'complete',
                'advanced' => json_encode([
                    'autolaunch' => 1,
                    'outcomes' => [$outcome->id => ['mode' => 'score', 'thresholds' => [0, 51, 86]]],
                ]),
            ])->id;
        }
        $student = $generator->create_and_enrol($course, 'student');
        foreach ($items as $item) {
            $this->insert_completion(
                (int) $instance->id,
                (int) $student->id,
                [$item],
                [['id' => $item, 'xp' => 10, 'percent' => 1]],
                ['xp' => 10, 'completionpercentage' => 50]
            );
        }
        $rating = function () use ($DB, $outcomeitem, $student) {
            return $DB->get_field('grade_grades', 'finalgrade', ['itemid' => $outcomeitem->id, 'userid' => $student->id]);
        };
        $this->assertFalse($rating(), 'the learner was rated before the merge');

        completion_reconciler::run();

        $this->assertEquals(3, (int) $rating(), 'the merged row was not rated');
    }

    /**
     * A merge whose details mix xp-bearing and legacy entries keeps the highest XP a row stored.
     *
     * The legacy detail (no xp) sums as zero, so the details alone say 10 where the first row stored 20. The
     * control is the second row's own stored 10, which the details do reach: the merge must not take the
     * lower of the two rows either.
     * Change that must make it fail: take the details' sum whenever any detail carries an xp.
     *
     * @return void
     */
    public function test_a_merge_keeps_the_stored_xp_over_legacy_details(): void {
        $this->resetAfterTest();
        [, $instance, , [$legacy, $scored]] = $this->activity();
        $id = (int) $instance->id;
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $this->insert_completion(
            $id,
            $userid,
            [$legacy, $scored],
            [['id' => $legacy, 'hasDetails' => true], ['id' => $scored, 'hasDetails' => true, 'xp' => 10]],
            ['xp' => 20, 'completionpercentage' => 100]
        );
        $this->insert_completion(
            $id,
            $userid,
            [$scored],
            [['id' => $scored, 'hasDetails' => true, 'xp' => 10]],
            ['xp' => 10, 'completionpercentage' => 50]
        );

        completion_reconciler::run();

        [$row, $details] = $this->merged($id, $userid);
        $this->assertCount(2, $details, 'control: the rows were merged');
        $this->assertObjectNotHasProperty('xp', $details[$legacy], 'control: the legacy detail kept no xp');
        $this->assertEquals(20, (float) $row->xp, 'the merge lowered the XP to what the details carry');
    }

    /**
     * A log repair of a legacy row keeps the stored XP its details without an xp cannot account for.
     *
     * The row stored 20 for two interactions whose details carry no xp; the repaired third interaction's
     * detail carries 10. The details alone sum to 10, which would lower the grade on every run.
     * Change that must make it fail: overwrite the stored XP with the details' sum.
     *
     * @return void
     */
    public function test_a_log_repair_keeps_the_stored_xp_of_a_legacy_row(): void {
        $this->resetAfterTest();
        [, $instance, , [$one, $two, $three]] = $this->activity([], 3);
        $id = (int) $instance->id;
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $completionid = $this->insert_completion(
            $id,
            $userid,
            [$one, $two],
            [
                ['id' => $one, 'hasDetails' => true],
                ['id' => $two, 'hasDetails' => true],
                ['id' => $three, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => 1700000000000],
            ],
            ['xp' => 20, 'completionpercentage' => 67]
        );
        $this->insert_log($id, $userid, $three, $completionid, time(), '');

        completion_reconciler::reconcile([]);

        [$row] = $this->merged($id, $userid);
        $this->assertContains((string) $three, json_decode($row->completeditems), 'control: the row was repaired');
        $this->assertEquals(100, (int) $row->completionpercentage);
        $this->assertEquals(20, (float) $row->xp, 'the repair lowered the stored XP to the details\' sum');
    }

    /**
     * Logs for one interaction on both rows survive the merge, and every single-log reader takes the newest.
     *
     * @return void
     */
    public function test_duplicate_logs_survive_and_the_newest_is_read_and_updated(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, $cm, [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        $contextid = \context_module::instance($cm->id)->id;
        $user = $this->getDataGenerator()->create_user();
        $keep = $this->insert_completion($id, (int) $user->id);
        $extra = $this->insert_completion($id, (int) $user->id);
        $old = $this->insert_log($id, (int) $user->id, $item, $keep, 100, 'old');
        $new = $this->insert_log($id, (int) $user->id, $item, $extra, 200, 'new');

        completion_reconciler::run();

        $logs = $DB->get_records('interactivevideo_log', ['annotationid' => $item], 'id ASC');
        $this->assertSame([$old, $new], array_map('intval', array_keys($logs)), 'a duplicate log was deleted');
        $this->assertSame([$keep, $keep], array_map(function ($log) {
            return (int) $log->completionid;
        }, array_values($logs)));

        $this->setUser($user);
        $this->assertSame($new, (int) \interactivevideo_util::get_log($user->id, $id, $item, $contextid)->id);
        $this->assertSame($new, \interactivevideo_util::get_recording_log_id($id, $user->id, $item));

        $saved = \interactivevideo_util::save_log($user->id, $item, $id, json_encode(['text1' => 'saved']), $contextid, 1);
        $this->assertSame($new, (int) $saved->id);
        $this->assertSame('saved', $DB->get_field('interactivevideo_log', 'text1', ['id' => $new]));

        \interactivevideo_util::save_progress(
            $id,
            $user->id,
            json_encode([]),
            json_encode(['id' => $item, 'hasDetails' => true, 'xp' => 10]),
            true,
            'richtext',
            'progress',
            0,
            0,
            0,
            0,
            0,
            false,
            0
        );
        $this->assertSame('progress', $DB->get_field('interactivevideo_log', 'text1', ['id' => $new]));
        $this->assertSame('old', $DB->get_field('interactivevideo_log', 'text1', ['id' => $old]), 'the older log was written');
        $this->assertSame(2, $DB->count_records('interactivevideo_log', ['annotationid' => $item]));
        $this->assertDebuggingNotCalled();
    }

    /**
     * A learner whose detail survived while completeditems lost the id, with the log row as evidence.
     *
     * @param int $instanceid The interactive video instance id.
     * @param int $item The interaction.
     * @param int $logtime The log row's timemodified.
     * @return array [userid, completion id]
     */
    private function drifted_learner(int $instanceid, int $item, int $logtime): array {
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        // A finished completion, as the player's mark-done records it: with its completion time.
        $detail = ['id' => $item, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => 1700000000000];
        $completionid = $this->insert_completion($instanceid, $userid, [], [$detail]);
        $this->insert_log($instanceid, $userid, $item, $completionid, $logtime, '');
        return [$userid, $completionid];
    }

    /**
     * Whether a drifted learner's item has been put back.
     *
     * @param int $completionid The completion row.
     * @return bool
     */
    private function repaired(int $completionid): bool {
        global $DB;
        return json_decode($DB->get_field('interactivevideo_completion', 'completeditems', ['id' => $completionid])) !== [];
    }

    /**
     * The command line options name instances by course or by id, and set the window.
     *
     * @return void
     */
    public function test_cli_options_name_the_instances_and_the_window(): void {
        $this->resetAfterTest();
        [$course, $one] = $this->activity([], 0);
        $two = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_instance(['course' => $course->id]);
        [, $other] = $this->activity([], 0);
        $empty = $this->getDataGenerator()->create_course();

        $ids = completion_reconciler::options_from_cli(['courseid' => $course->id])['instanceids'];
        sort($ids);
        $this->assertSame([(int) $one->id, (int) $two->id], $ids, '--courseid does not name its instances');
        $this->assertSame([(int) $other->id], completion_reconciler::options_from_cli(['instanceid' => $other->id])['instanceids']);
        $this->assertSame([(int) $other->id], completion_reconciler::options_from_cli(['cmid' => $other->id])['instanceids']);
        $this->assertNull(completion_reconciler::options_from_cli([])['instanceids'], 'no filter is every instance');
        // A course without interactive videos is nothing, not everything.
        $none = completion_reconciler::options_from_cli(['courseid' => $empty->id]);
        $this->assertSame([], $none['instanceids']);
        $this->assertSame(0, completion_reconciler::reconcile($none)['scanned']);

        // Each refused for its own reason: the error message names the option it is about.
        $refused = [
            'alias disagrees' => [['instanceid' => $one->id, 'cmid' => $other->id], 'alias of --instanceid'],
            'course and instance' => [['courseid' => $course->id, 'instanceid' => $one->id], 'not both'],
            'no such course' => [['courseid' => 999999999], 'invalidcourseid'],
            'no such instance' => [['instanceid' => 999999999], 'invalidrecord'],
            'unreadable since' => [['since' => 'yesterday'], '--since takes'],
            'impossible date' => [['since' => '2026-02-30'], '--since takes'],
            'full and since' => [['full' => true, 'since' => '2026-10-01'], '--full or --since'],
            'unreadable time limit' => [['time-limit' => 'soon'], '--time-limit takes'],
            // A cast would read each of these as 0, which is every activity on the site.
            'word as instance' => [['instanceid' => 'abc'], '--instanceid takes a positive id'],
            'negative course' => [['courseid' => '-1'], '--courseid takes a positive id'],
            'trailing letters' => [['cmid' => '12abc'], '--cmid takes a positive id'],
            'explicit zero' => [['instanceid' => '0'], '--instanceid takes a positive id'],
        ];
        foreach ($refused as $case => [$cli, $reason]) {
            try {
                completion_reconciler::options_from_cli($cli);
                $this->fail("accepted: {$case}");
            } catch (\moodle_exception $e) {
                $this->assertStringContainsString($reason, $e->errorcode . ' ' . $e->getMessage(), $case);
            }
        }

        $midnight = (new \DateTimeImmutable('2026-10-01', \core_date::get_server_timezone_object()))->getTimestamp();
        $this->assertSame($midnight, completion_reconciler::options_from_cli(['since' => '2026-10-01'])['since']);
        $this->assertSame(1700000000, completion_reconciler::options_from_cli(['since' => '1700000000'])['since']);
        $this->assertSame(120, completion_reconciler::options_from_cli(['time-limit' => '120'])['timelimit']);

        // Without --since or --full, the window starts at the task's watermark less the overlap.
        $this->assertSame(0, completion_reconciler::options_from_cli([])['since'], 'before any run, everything');
        reconciler_state::load()->set(reconciler_state::LAST_RUN, '1000000');
        $this->assertSame(1000000 - completion_reconciler::WATERMARK_OVERLAP, completion_reconciler::options_from_cli([])['since']);
        $this->assertSame(0, completion_reconciler::options_from_cli(['full' => true])['since']);
    }

    /**
     * An incremental run leaves a pair with no new activity alone; a full one reaches it.
     *
     * @return void
     */
    public function test_an_untouched_old_pair_is_skipped_incrementally_but_not_by_a_full_run(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        $now = time();
        [, $oldrepair] = $this->drifted_learner($id, $item, $now - 30 * DAYSECS);
        [, $newrepair] = $this->drifted_learner($id, $item, $now);
        $olddupe = (int) $this->getDataGenerator()->create_user()->id;
        $newdupe = (int) $this->getDataGenerator()->create_user()->id;
        foreach ([[$olddupe, $now - 30 * DAYSECS], [$newdupe, $now]] as [$userid, $created]) {
            $this->insert_completion($id, $userid, [], [], ['timecreated' => $created]);
            $this->insert_completion($id, $userid, [], [], ['timecreated' => $created]);
        }
        reconciler_state::load()->set(reconciler_state::LAST_RUN, (string) ($now - 3 * DAYSECS));
        reconciler_state::load()->set(reconciler_state::LAST_FULL, (string) ($now - DAYSECS));
        $count = function (int $userid) use ($DB, $id) {
            return $DB->count_records('interactivevideo_completion', ['cmid' => $id, 'userid' => $userid]);
        };

        $summary = completion_reconciler::run_scheduled(null, function () use ($now) {
            return $now;
        });

        $this->assertFalse($summary['full']);
        $this->assertSame($now - 4 * DAYSECS, $summary['since']);
        $this->assertTrue($this->repaired($newrepair), 'the control: the recent pair was repaired');
        $this->assertSame(1, $count($newdupe), 'the control: the recent duplicate was merged');
        $this->assertFalse($this->repaired($oldrepair), 'an incremental run read a pair with no new activity');
        $this->assertSame(2, $count($olddupe), 'an incremental run merged rows created before the window');
        $this->assertEquals($now, reconciler_state::read(reconciler_state::LAST_RUN));

        // The command line's --full looks at everyone.
        completion_reconciler::reconcile(completion_reconciler::options_from_cli(['full' => true]));
        $this->assertTrue($this->repaired($oldrepair));
        $this->assertSame(1, $count($olddupe));

        // And the scheduled run makes a full sweep of its own once the last one is a week old.
        reconciler_state::load()->set(
            reconciler_state::LAST_FULL,
            (string) ($now - completion_reconciler::FULL_SWEEP_INTERVAL - 1)
        );
        $summary = completion_reconciler::run_scheduled(null, function () use ($now) {
            return $now + 60;
        });
        $this->assertTrue($summary['full']);
        $this->assertSame(0, $summary['since']);
        $this->assertEquals($now + 60, reconciler_state::read(reconciler_state::LAST_FULL));
    }

    /**
     * A run stopped by the time limit or the window cap leaves a cursor; the next finishes the period
     * and only then moves the watermark.
     *
     * @return void
     */
    public function test_a_stopped_run_leaves_a_cursor_the_next_run_resumes(): void {
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        $learners = [];
        foreach ([1, 2, 3] as $unused) {
            $learners[] = $this->drifted_learner($id, $item, time())[1];
        }

        // The deadline has passed before the first window.
        $tick = 0;
        $late = completion_reconciler::reconcile(['timelimit' => 10, 'clock' => function () use (&$tick) {
            $tick += 100;
            return $tick;
        }]);
        $this->assertTrue($late['stopped']);
        $this->assertSame(['pass' => 'dedupe', 't' => 0, 'id' => 0], $late['cursor']);
        $this->assertSame([false, false, false], array_map([$this, 'repaired'], $learners));

        // One row per window: three windows of completion rows, then the cap stops the log pass after one.
        $fixed = function () {
            return 1000;
        };
        $first = completion_reconciler::run_scheduled(null, $fixed, 0, 4, 1);

        $this->assertTrue($first['stopped']);
        $this->assertSame(4, $first['windows']);
        $this->assertSame('repair', $first['cursor']['pass']);
        $this->assertSame([true, false, false], array_map([$this, 'repaired'], $learners));
        $this->assertNull(reconciler_state::read(reconciler_state::LAST_RUN), 'a stopped run moved the watermark');
        $this->assertNotEmpty(reconciler_state::read(reconciler_state::CURSOR));

        $second = completion_reconciler::run_scheduled(null, function () {
            return 5000;
        }, 0, 0, 1);

        $this->assertFalse($second['stopped']);
        $this->assertSame(2, $second['scanned'], 'the resumed run started over instead of after the cursor');
        $this->assertSame([true, true, true], array_map([$this, 'repaired'], $learners));
        $this->assertNull(reconciler_state::read(reconciler_state::CURSOR), 'a finished period kept its cursor');
        $this->assertEquals(1000, reconciler_state::read(reconciler_state::LAST_RUN), 'the watermark is not the period start');
        $this->assertEquals(1000, reconciler_state::read(reconciler_state::LAST_FULL));
    }

    /**
     * Deciding from a window's probes repairs exactly what deciding learner by learner does, and a
     * window costs the same few statements however many learners it holds.
     *
     * @return void
     */
    public function test_a_window_decides_as_a_per_learner_read(): void {
        global $DB;
        $this->resetAfterTest();
        $shapes = function (int $id, int $gradable, int $comment) {
            $make = function (array $completed, array $details, array $logged) use ($id) {
                $userid = (int) $this->getDataGenerator()->create_user()->id;
                $completionid = $details || $completed ? $this->insert_completion($id, $userid, $completed, $details) : 0;
                foreach ($logged as $logitem) {
                    $this->insert_log($id, $userid, $logitem, $completionid, time(), '');
                }
                return $userid;
            };
            return [
                'drifted' => $make([], [['id' => $gradable, 'xp' => 10, 'timecompleted' => 1700000000000]], [$gradable]),
                'consistent' => $make([$gradable], [['id' => $gradable, 'xp' => 10]], [$gradable]),
                'draftonly' => $make([], [], [$gradable]),
                'tombstone' => $make([], [['id' => $gradable, 'deleted' => true]], [$gradable]),
                'commented' => $make([], [['id' => $comment, 'xp' => 0]], [$comment]),
                // Two log rows, so with one row per window the learner spans two windows.
                'twologs' => $make([], [['id' => $gradable, 'xp' => 10, 'timecompleted' => 1700000000000]], [$gradable, $gradable]),
            ];
        };
        $outcome = function (int $id, array $learners) use ($DB) {
            $result = [];
            foreach ($learners as $shape => $userid) {
                $row = $DB->get_record('interactivevideo_completion', ['cmid' => $id, 'userid' => $userid]);
                $result[$shape] = $row ? [count(json_decode($row->completeditems)), (float) $row->xp] : null;
            }
            return $result;
        };
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $runs = [];
        foreach ([1, completion_reconciler::WINDOW_SIZE] as $windowsize) {
            [, $instance, , [$gradable]] = $this->activity([], 1);
            $comment = (int) $generator->create_item($instance, ['hascompletion' => 0, 'timestamp' => 9])->id;
            $learners = $shapes((int) $instance->id, $gradable, $comment);
            $summary = completion_reconciler::reconcile(['instanceids' => [(int) $instance->id], 'windowsize' => $windowsize]);
            $this->assertSame(6, $summary['scanned'], 'a learner was examined twice or not at all');
            $runs[$windowsize] = $outcome((int) $instance->id, $learners);
        }
        $expected = [
            'drifted' => [1, 10.0],
            'consistent' => [1, 0.0],
            'draftonly' => null,
            'tombstone' => [0, 0.0],
            'commented' => [0, 0.0],
            'twologs' => [1, 10.0],
        ];
        $this->assertSame($expected, $runs[1], 'the per-learner decision changed');
        $this->assertSame($runs[1], $runs[completion_reconciler::WINDOW_SIZE]);

        // Learners with nothing to repair: one window costs the same however many it holds.
        $queries = [];
        foreach ([20, 40] as $count) {
            [, $instance, , [$gradable]] = $this->activity([], 1);
            for ($i = 0; $i < $count; $i++) {
                $userid = (int) $this->getDataGenerator()->create_user()->id;
                $detail = [['id' => $gradable, 'xp' => 10]];
                $completionid = $this->insert_completion((int) $instance->id, $userid, [$gradable], $detail);
                $this->insert_log((int) $instance->id, $userid, $gradable, $completionid, time(), '');
            }
            $before = $DB->perf_get_queries();
            $summary = completion_reconciler::reconcile(['instanceids' => [(int) $instance->id]]);
            $queries[$count] = $DB->perf_get_queries() - $before;
            $this->assertSame($count, $summary['scanned']);
            $this->assertSame(0, $summary['changed']);
            $this->assertSame(2, $summary['windows']);
        }
        $this->assertSame($queries[20], $queries[40], 'a window costs statements per learner');
    }

    /**
     * A site that never ran the 2026073000 step, having come from an upstream build numbered past it, gets the
     * cmiduserid indexes from the repeat step.
     *
     * @return void
     */
    public function test_the_repeat_step_adds_the_cmiduserid_indexes(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/db/upgrade.php');
        $dbman = $DB->get_manager();
        $tables = ['interactivevideo_completion', 'interactivevideo_log'];
        foreach ($tables as $tablename) {
            $index = new \xmldb_index('cmiduserid', XMLDB_INDEX_NOTUNIQUE, ['cmid', 'userid']);
            $this->assertTrue($dbman->index_exists(new \xmldb_table($tablename), $index), "install: {$tablename}");
            $dbman->drop_index(new \xmldb_table($tablename), $index);
        }

        set_config('version', 2026112001, 'mod_interactivevideo');
        ob_start();
        try {
            xmldb_interactivevideo_upgrade(2026112001);
        } finally {
            ob_end_clean();
        }

        foreach ($tables as $tablename) {
            $index = new \xmldb_index('cmiduserid', XMLDB_INDEX_NOTUNIQUE, ['cmid', 'userid']);
            $this->assertTrue($dbman->index_exists(new \xmldb_table($tablename), $index), "upgrade: {$tablename}");
        }
    }

    /**
     * The incremental reads have their (time, id) indexes, on a fresh install and through the upgrade
     * step, which also replaces the single-column ones a development build created.
     *
     * @return void
     */
    public function test_the_incremental_reads_have_their_indexes(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/db/upgrade.php');
        $dbman = $DB->get_manager();
        $indexes = [
            'interactivevideo_log' => ['timemodified', 'timemodifiedid'],
            'interactivevideo_completion' => ['timecreated', 'timecreatedid'],
        ];
        foreach ($indexes as $tablename => [$column, $name]) {
            $table = new \xmldb_table($tablename);
            $composite = new \xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, [$column, 'id']);
            $this->assertTrue($dbman->index_exists($table, $composite), "install: {$tablename}");
            $dbman->drop_index($table, $composite);
            $dbman->add_index($table, new \xmldb_index($column, XMLDB_INDEX_NOTUNIQUE, [$column]));
        }

        set_config('version', 2026101400, 'mod_interactivevideo');
        ob_start();
        try {
            xmldb_interactivevideo_upgrade(2026101400);
        } finally {
            ob_end_clean();
        }

        foreach ($indexes as $tablename => [$column, $name]) {
            $table = new \xmldb_table($tablename);
            $this->assertTrue(
                $dbman->index_exists($table, new \xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, [$column, 'id'])),
                "upgrade: {$tablename}"
            );
            $this->assertFalse(
                $dbman->index_exists($table, new \xmldb_index($column, XMLDB_INDEX_NOTUNIQUE, [$column])),
                "upgrade left the single-column index on {$tablename}"
            );
        }
        // At least this step's savepoint: later steps run after it in the same upgrade.
        $this->assertGreaterThanOrEqual(2026101401, (int) get_config('mod_interactivevideo', 'version'));
        // The state pass's (timecompleted, id) index comes from a later step of the same upgrade.
        $statewalk = new \xmldb_index('timecompletedid', XMLDB_INDEX_NOTUNIQUE, ['timecompleted', 'id']);
        $this->assertTrue($dbman->index_exists(new \xmldb_table('interactivevideo_completion'), $statewalk), 'upgrade: state walk');

        // A fresh install builds from install.xml, which this test site was installed from before any edit.
        $xmldb = new \xmldb_file($CFG->dirroot . '/mod/interactivevideo/db/install.xml');
        $this->assertTrue($xmldb->loadXMLStructure());
        $indexes['interactivevideo_completion_state'] = ['timecompleted', 'timecompletedid'];
        foreach ($indexes as $key => [$column, $name]) {
            $tablename = str_replace('_state', '', $key);
            $declared = $xmldb->getStructure()->getTable($tablename)->getIndex($name);
            $this->assertNotNull($declared, "install.xml does not declare the {$name} index of {$tablename}");
            $this->assertSame([$column, 'id'], $declared->getFields());
        }
    }

    /**
     * The step that adds the state pass's index adds it where it is missing and leaves a site that has it, as a
     * fresh install from install.xml does, alone.
     *
     * The test site may have been installed before the index was declared, so the test makes each state itself.
     * Change that must make it fail: add the index without asking whether it exists.
     *
     * @return void
     */
    public function test_the_state_walk_index_step_adds_it_once(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/mod/interactivevideo/db/upgrade.php');
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('interactivevideo_completion');
        $index = new \xmldb_index('timecompletedid', XMLDB_INDEX_NOTUNIQUE, ['timecompleted', 'id']);
        $upgrade = function () {
            set_config('version', 2026112023, 'mod_interactivevideo');
            ob_start();
            try {
                xmldb_interactivevideo_upgrade(2026112023);
            } finally {
                ob_end_clean();
            }
        };

        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }
        $upgrade();
        $this->assertTrue($dbman->index_exists($table, $index), 'the step added no index');

        // A site that has it, such as one installed from install.xml, runs the step again.
        $upgrade();
        $this->assertTrue($dbman->index_exists($table, $index));
        $this->assertGreaterThanOrEqual(2026112024, (int) get_config('mod_interactivevideo', 'version'));
    }

    /**
     * A run that dies resumes after the last window it finished, not from the start.
     *
     * @return void
     */
    public function test_a_run_that_dies_resumes_after_its_last_window(): void {
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        $learners = [];
        foreach ([1, 2, 3] as $unused) {
            $learners[] = $this->drifted_learner($id, $item, time())[1];
        }
        // The clock is read before every window; it fails, like a fatal error would, once the
        // second learner has been repaired, which is after the second window of the log pass.
        $second = $learners[1];
        $dying = function () use ($second) {
            if ($this->repaired($second)) {
                throw new \RuntimeException('the run died');
            }
            return 1000;
        };
        try {
            completion_reconciler::run_scheduled(null, $dying, 100000, 0, 1);
            $this->fail('the run did not die');
        } catch (\RuntimeException $e) {
            $this->assertSame('the run died', $e->getMessage());
        }
        $this->assertSame([true, true, false], array_map([$this, 'repaired'], $learners));

        $next = completion_reconciler::run_scheduled(null, function () {
            return 2000;
        }, 0, 0, 1);

        $this->assertSame(1, $next['scanned'], 'the run after a crash started over');
        $this->assertSame([true, true, true], array_map([$this, 'repaired'], $learners));
        $this->assertEquals(1000, reconciler_state::read(reconciler_state::LAST_RUN));
    }

    /**
     * The time limit is checked before each learner that needs a write, and the cursor stops just
     * before that learner.
     *
     * @return void
     */
    public function test_the_deadline_is_checked_before_each_learner(): void {
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        $learners = [];
        foreach ([1, 2, 3] as $unused) {
            $learners[] = $this->drifted_learner($id, $item, time())[1];
        }
        $first = $learners[0];
        $clock = function () use ($first) {
            return $this->repaired($first) ? 1000000 : 0;
        };

        $summary = completion_reconciler::reconcile(['timelimit' => 100, 'clock' => $clock]);

        $this->assertTrue($summary['stopped'], 'one window ran past its deadline');
        $this->assertSame(2, $summary['windows'], 'one window of each table');
        $this->assertSame([true, false, false], array_map([$this, 'repaired'], $learners));
        $this->assertSame('repair', $summary['cursor']['pass']);

        $rest = completion_reconciler::reconcile(['resume' => $summary['cursor']]);
        $this->assertSame(2, $rest['scanned'], 'the cursor is not just before the learner it stopped at');
        $this->assertSame([true, true, true], array_map([$this, 'repaired'], $learners));
    }

    /**
     * A learner whose repair failed is retried by the next scheduled run, even an incremental one
     * that would not read their rows, and let go after RETRY_ATTEMPTS failures.
     *
     * @return void
     */
    public function test_a_failed_learner_is_retried_by_the_next_run(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        $old = time() - 30 * DAYSECS;
        [$failing, $failingrow] = $this->drifted_learner($id, $item, $old);
        [$stuck] = $this->drifted_learner($id, $item, $old);
        $DB->set_field('interactivevideo_completion', 'timecreated', $old, ['cmid' => $id]);

        $this->fail_locks_for($id, [$failing, $stuck]);
        $first = completion_reconciler::run_scheduled();
        $this->assertSame(2, $first['failed']);
        $this->assertFalse($this->repaired($failingrow));
        $retry = reconciler_state::load()->retry_list();
        $this->assertSame(["{$id}:{$failing}", "{$id}:{$stuck}"], array_keys($retry));

        // The next run is incremental: the rows are a month old, so only the retry list reaches them.
        throwing_lock_factory::$failon = ["completion_{$id}_{$stuck}"];
        $second = completion_reconciler::run_scheduled();
        $this->assertFalse($second['full']);
        $this->assertSame(0, $second['scanned']);
        $this->assertSame(1, $second['retried']);
        $this->assertTrue($this->repaired($failingrow), 'the retry list did not repair the learner');
        $retry = reconciler_state::load()->retry_list();
        $this->assertSame(["{$id}:{$stuck}"], array_keys($retry));

        $said = [];
        for ($run = 0; $run < completion_reconciler::RETRY_ATTEMPTS; $run++) {
            completion_reconciler::run_scheduled(function ($message) use (&$said) {
                $said[] = $message;
            });
        }
        throwing_lock_factory::$failon = [];
        $this->assertSame([], reconciler_state::load()->retry_list(), 'a learner that never succeeds stays forever');
        $this->assertCount(1, array_filter($said, function ($message) {
            return strpos($message, '[DROP]') === 0;
        }));
    }

    /**
     * A merge whose grade, outcome or completion work failed after the commit is finished by the next run.
     *
     * @return void
     */
    public function test_a_merge_whose_post_commit_work_failed_is_finished_by_the_next_run(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $cm, [$one, $two]] = $this->activity(
            ['grade' => 100, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionpercentage' => 100],
            2,
            ['enablecompletion' => 1]
        );
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        foreach ([$one, $two] as $item) {
            $this->insert_completion((int) $instance->id, (int) $student->id, [$item], [['id' => $item, 'xp' => 10]], ['xp' => 10]);
        }
        // Core's completion work reads the course record; without it, it fails after the merge committed.
        $courserecord = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
        $DB->delete_records('course', ['id' => $course->id]);

        $first = completion_reconciler::run_scheduled();

        $this->assertSame(1, $first['deduped']);
        $this->assertSame(1, $first['failed']);
        $retry = reconciler_state::load()->retry_list();
        $this->assertSame(['n' => 0, 'post' => true], $retry["{$instance->id}:{$student->id}"]);

        $DB->import_record('course', $courserecord);
        $second = completion_reconciler::run_scheduled();

        $this->assertSame(1, $second['retried']);
        $this->assertSame([], reconciler_state::load()->retry_list());
        $completion = new \completion_info(get_course($course->id));
        $cminfo = get_fast_modinfo($course->id)->get_cm($cm->id);
        $this->assertEquals(COMPLETION_COMPLETE, $completion->get_data($cminfo, false, $student->id)->completionstate);
    }

    /**
     * The repair pass writes the grade, and core's completion events are raised after the lock is released.
     *
     * @return void
     */
    public function test_the_repair_grades_and_raises_completion_events_outside_the_lock(): void {
        global $CFG;
        $this->resetAfterTest();
        [$course, $instance, $cm, [$item]] = $this->activity(
            ['grade' => 100, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionpercentage' => 100],
            1,
            ['enablecompletion' => 1]
        );
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $completionid = $this->insert_completion((int) $instance->id, (int) $student->id, [], [
            ['id' => $item, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => 1700000000000],
        ]);
        $this->insert_log((int) $instance->id, (int) $student->id, $item, $completionid, time(), '');

        $CFG->lock_factory = '\\' . tracking_lock_factory::class;
        tracking_lock_factory::$held = [];
        completion_lock_probe::$seen = [];
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => '\core\event\course_module_completion_updated',
            'callback' => '\\' . completion_lock_probe::class . '::observe',
        ]]);

        completion_reconciler::reconcile(['updatecompletionstate' => true]);

        $this->assertNotEmpty(completion_lock_probe::$seen, 'the control: the repair raised no completion event');
        $this->assertSame([[]], completion_lock_probe::$seen, 'the completion event was raised under the learner\'s lock');
        $grades = grade_get_grades($course->id, 'mod', 'interactivevideo', $instance->id, $student->id);
        $this->assertEquals(100, (float) $grades->items[0]->grades[$student->id]->grade, 'the repair did not grade');
    }

    /**
     * A log repair that brings a learner to the threshold stamps timecompleted, as the merge does.
     *
     * The control is a learner repaired to half the interactions, who stays uncompleted.
     *
     * @return void
     */
    public function test_a_log_repair_reaching_the_threshold_stamps_timecompleted(): void {
        $this->resetAfterTest();
        [, $instance, , [$one, $two]] = $this->activity(['completionpercentage' => 100]);
        $id = (int) $instance->id;
        $learners = [];
        foreach (['reached' => [$one, $two], 'below' => [$one]] as $name => $items) {
            $userid = (int) $this->getDataGenerator()->create_user()->id;
            $details = array_map(
                fn($item) => ['id' => $item, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => 1700000000000],
                $items
            );
            $completionid = $this->insert_completion($id, $userid, [], $details);
            foreach ($items as $item) {
                $this->insert_log($id, $userid, $item, $completionid, time(), '');
            }
            $learners[$name] = $userid;
        }

        $before = time();
        completion_reconciler::reconcile([]);

        [$row] = $this->merged($id, $learners['reached']);
        $this->assertEquals(100, (int) $row->completionpercentage);
        $this->assertGreaterThanOrEqual($before, (int) $row->timecompleted, 'a repaired threshold has no completion instant');
        [$row] = $this->merged($id, $learners['below']);
        $this->assertEquals(50, (int) $row->completionpercentage, 'the control was not repaired');
        $this->assertEquals(0, (int) $row->timecompleted);
    }

    /**
     * An incremental walk follows (time, id), so a window of one row still reaches every learner
     * changed in the period, whatever their ids, and nothing changed after the period ends.
     *
     * @return void
     */
    public function test_an_incremental_walk_follows_time_then_id(): void {
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        // Ids rise while the times fall, so walking by id alone would skip the later rows.
        $inperiod = [];
        foreach ([300, 200, 100] as $logtime) {
            $inperiod[] = $this->drifted_learner($id, $item, $logtime)[1];
        }
        [, $afterperiod] = $this->drifted_learner($id, $item, 2000);

        $summary = completion_reconciler::reconcile(['since' => 50, 'until' => 1000, 'windowsize' => 1]);

        $this->assertSame([true, true, true], array_map([$this, 'repaired'], $inperiod), 'the walk skipped a learner');
        $this->assertFalse($this->repaired($afterperiod), 'the walk went past the end of its period');
        $this->assertSame(3, $summary['scanned']);
    }

    /**
     * Every incremental window read and window probe bounds the time column from below as well, so
     * the database can start the (time, id) index scan at the cursor instead of at its head.
     *
     * @return void
     */
    public function test_the_incremental_reads_bound_the_time_from_below(): void {
        $source = file_get_contents(__DIR__ . '/../classes/completion_reconciler.php');
        $this->assertNotFalse($source);
        $this->assertStringContainsString('WHERE $timecolumn >= :aftertlow', $source, 'the window read has no lower bound');
        $this->assertStringContainsString(
            '"$timecolumn >= :fromtlow AND $timecolumn <= :totlow',
            $source,
            'the window probe is not bounded on both ends'
        );
    }

    /**
     * A run killed after some windows keeps the failures of those windows on the retry list.
     *
     * @return void
     */
    public function test_a_killed_run_keeps_the_failures_of_its_finished_windows(): void {
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        $learners = [];
        foreach ([1, 2, 3] as $unused) {
            $learners[] = $this->drifted_learner($id, $item, time());
        }
        $this->fail_locks_for($id, [$learners[0][0]]);
        $second = $learners[1][1];
        $dying = function () use ($second) {
            if ($this->repaired($second)) {
                throw new \RuntimeException('the run died');
            }
            return 1000;
        };
        try {
            completion_reconciler::run_scheduled(null, $dying, 100000, 0, 1);
            $this->fail('the run did not die');
        } catch (\RuntimeException $e) {
            $this->assertSame('the run died', $e->getMessage());
        } finally {
            throwing_lock_factory::$failon = [];
        }

        $retry = reconciler_state::load()->retry_list();
        $this->assertSame(["{$id}:{$learners[0][0]}"], array_keys((array) $retry), 'the failure died with the run');
    }

    /**
     * The retries share the run's deadline: once it has passed, the rest of the list waits, untouched.
     *
     * @return void
     */
    public function test_the_retries_stop_at_the_deadline(): void {
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        $learners = [];
        $list = [];
        foreach ([1, 2, 3] as $unused) {
            [$userid, $completionid] = $this->drifted_learner($id, $item, time());
            $learners[] = $completionid;
            $list["{$id}:{$userid}"] = ['n' => 0, 'post' => false];
        }
        reconciler_state::load()->save_retry_list($list);
        $first = $learners[0];
        $clock = function () use ($first) {
            return $this->repaired($first) ? 1000000 : 1000;
        };

        $summary = completion_reconciler::run_scheduled(null, $clock, 100);

        $this->assertSame(1, $summary['retried']);
        $this->assertTrue($summary['stopped'], 'the walk started after the deadline');
        $this->assertSame([true, false, false], array_map([$this, 'repaired'], $learners));
        $retry = reconciler_state::load()->retry_list();
        $this->assertSame(array_slice($list, 1, null, true), $retry, 'the entries after the deadline were touched');
    }

    /**
     * A failure in a window the deadline then stops part-way reaches the retry list by the end-of-run
     * write: that window never reaches its checkpoint. (The retry phase's own failures are stored as
     * soon as it ends, before any window.)
     *
     * @return void
     */
    public function test_a_failure_before_a_mid_window_stop_is_kept_for_retry(): void {
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        [$failing] = $this->drifted_learner($id, $item, time());
        [, $waiting] = $this->drifted_learner($id, $item, time());
        $this->fail_locks_for($id, [$failing]);
        $failed = false;
        $report = function ($message) use (&$failed) {
            $failed = $failed || strpos($message, '[FAIL]') === 0;
        };
        // The deadline passes as soon as the first learner has failed, before the second.
        $clock = function () use (&$failed) {
            return $failed ? 1000000 : 1000;
        };
        try {
            $summary = completion_reconciler::run_scheduled($report, $clock, 100);
        } finally {
            throwing_lock_factory::$failon = [];
        }

        $this->assertTrue($summary['stopped']);
        $this->assertSame('repair', $summary['cursor']['pass']);
        $this->assertFalse($this->repaired($waiting), 'the control: the run stopped inside the window');
        $retry = reconciler_state::load()->retry_list();
        $this->assertSame(["{$id}:{$failing}" => ['n' => 0, 'post' => false]], $retry, 'the failure was not kept');
    }

    /**
     * An activity that tracks completion automatically by its percentage rule, in a course with completion on.
     *
     * @param int $itemcount How many gradable interactions, each worth 10 XP.
     * @return array [course, instance, cm, item ids]
     */
    private function tracked_activity(int $itemcount = 1): array {
        return $this->activity(
            ['grade' => 100, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionpercentage' => 100],
            $itemcount,
            ['enablecompletion' => 1]
        );
    }

    /**
     * A learner whose row is complete in every interaction, as a committed save leaves it.
     *
     * @param \stdClass $course The course, to enrol in.
     * @param int $instanceid The interactive video instance id.
     * @param array $items The activity's interaction ids.
     * @param array $fields Further column values.
     * @return int The learner.
     */
    private function completed_learner(\stdClass $course, int $instanceid, array $items, array $fields = []): int {
        $userid = (int) $this->getDataGenerator()->create_and_enrol($course, 'student')->id;
        $details = array_map(fn($item) => ['id' => $item, 'hasDetails' => true, 'xp' => 10], $items);
        $this->insert_completion($instanceid, $userid, $items, $details, $fields + [
            'xp' => 10 * count($items),
            'completionpercentage' => 100,
            'timecompleted' => time(),
        ]);
        return $userid;
    }

    /**
     * Core's stored activity completion of a learner.
     *
     * @param int $cmid The course module id.
     * @param int $userid The learner.
     * @return \stdClass|false The course_modules_completion row.
     */
    private function core_state(int $cmid, int $userid) {
        global $DB;
        return $DB->get_record('course_modules_completion', ['coursemoduleid' => $cmid, 'userid' => $userid]);
    }

    /**
     * Store core's activity completion of a learner as it stands, without asking core.
     *
     * @param int $cmid The course module id.
     * @param int $userid The learner.
     * @param int $state The completion state.
     * @param int|null $overrideby The teacher who overrode it, or null.
     * @return void
     */
    private function store_core_state(int $cmid, int $userid, int $state, ?int $overrideby = null): void {
        global $DB;
        $DB->insert_record('course_modules_completion', (object) [
            'coursemoduleid' => $cmid,
            'userid' => $userid,
            'completionstate' => $state,
            'overrideby' => $overrideby,
            'timemodified' => time() - HOURSECS,
        ]);
    }

    /**
     * The learners named by the [STATE] lines of a run.
     *
     * @param array $said The lines the run reported.
     * @return array User ids, in report order.
     */
    private function state_lines(array $said): array {
        $userids = [];
        foreach ($said as $message) {
            if (preg_match('/^\[STATE\] cmid=\d+ userid=(\d+) /', $message, $matches)) {
                $userids[] = (int) $matches[1];
            }
        }
        return $userids;
    }

    /**
     * The grade a learner holds in an activity, or null.
     *
     * @param int $courseid The course.
     * @param int $instanceid The interactive video instance id.
     * @param int $userid The learner.
     * @return float|null
     */
    private function grade_of(int $courseid, int $instanceid, int $userid): ?float {
        $grades = grade_get_grades($courseid, 'mod', 'interactivevideo', $instanceid, $userid);
        $grade = $grades->items[0]->grades[$userid]->grade ?? null;
        return $grade === null ? null : (float) $grade;
    }

    /**
     * A row complete while core never recorded it gets its grade and its completion; a learner core already
     * has as complete costs no completion work.
     *
     * Change that must make it fail: leave the pass out of run(), or let it take a learner whatever core holds.
     *
     * @return void
     */
    public function test_the_state_pass_finishes_a_completion_core_never_recorded(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $items] = $this->tracked_activity();
        $id = (int) $instance->id;
        $stale = $this->completed_learner($course, $id, $items);
        $recorded = $this->completed_learner($course, $id, $items);
        $this->store_core_state((int) $cm->id, $recorded, COMPLETION_COMPLETE);
        // The precondition: the row says complete, core and the gradebook say nothing.
        $this->assertFalse($this->core_state((int) $cm->id, $stale));
        $this->assertNull($this->grade_of((int) $course->id, $id, $stale));

        $said = [];
        $summary = completion_reconciler::run($id, false, function ($message) use (&$said) {
            $said[] = $message;
        });

        $this->assertSame([$stale], $this->state_lines($said));
        $this->assertSame(1, $summary['stalestate']);
        $this->assertSame(1, $summary['stateupdated'], 'the learner core has as complete cost completion work');
        $this->assertEquals(COMPLETION_COMPLETE, $this->core_state((int) $cm->id, $stale)->completionstate);
        $this->assertEquals(100, $this->grade_of((int) $course->id, $id, $stale), 'the stored XP was not graded');
        $this->assertNull($this->grade_of((int) $course->id, $id, $recorded), 'the control was graded');
    }

    /**
     * A teacher's override, an activity without automatic completion, a course with completion off and a deleted
     * learner are left alone; a stale learner of the same run is not.
     *
     * Change that must make it fail: drop the override, tracking, course or user condition from the window's probe.
     *
     * @return void
     */
    public function test_the_state_pass_leaves_overrides_and_untracked_activities_alone(): void {
        global $DB;
        $this->resetAfterTest();
        $admin = get_admin();
        [$course, $instance, $cm, $items] = $this->tracked_activity();
        $id = (int) $instance->id;
        $stale = $this->completed_learner($course, $id, $items);
        $overridden = $this->completed_learner($course, $id, $items);
        $this->store_core_state((int) $cm->id, $overridden, COMPLETION_INCOMPLETE, (int) $admin->id);
        $deleted = $this->completed_learner($course, $id, $items);
        $DB->set_field('user', 'deleted', 1, ['id' => $deleted]);

        [$manualcourse, $manual, , $manualitems] = $this->activity(
            ['grade' => 100, 'completion' => COMPLETION_TRACKING_MANUAL, 'completionpercentage' => 100],
            1,
            ['enablecompletion' => 1]
        );
        $manuallearner = $this->completed_learner($manualcourse, (int) $manual->id, $manualitems);
        [$offcourse, $off, , $offitems] = $this->tracked_activity();
        $DB->set_field('course', 'enablecompletion', 0, ['id' => $offcourse->id]);
        $offlearner = $this->completed_learner($offcourse, (int) $off->id, $offitems);

        $said = [];
        $summary = completion_reconciler::reconcile(['state' => true], function ($message) use (&$said) {
            $said[] = $message;
        });

        $this->assertSame([$stale], $this->state_lines($said), 'the control: the stale learner was found');
        $this->assertSame(1, $summary['stalestate']);
        $state = $this->core_state((int) $cm->id, $overridden);
        $this->assertEquals(COMPLETION_INCOMPLETE, $state->completionstate, 'the override was undone');
        $this->assertEquals($admin->id, $state->overrideby);
        foreach (['manual' => $manuallearner, 'course off' => $offlearner, 'deleted' => $deleted] as $case => $userid) {
            $this->assertNotContains($userid, $this->state_lines($said), $case);
        }
    }

    /**
     * A dry run reports a stale learner and writes nothing.
     *
     * Change that must make it fail: run the post-commit work on a dry run.
     *
     * @return void
     */
    public function test_a_state_dry_run_writes_nothing(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $items] = $this->tracked_activity();
        $id = (int) $instance->id;
        $stale = $this->completed_learner($course, $id, $items);

        $said = [];
        $summary = completion_reconciler::reconcile(['state' => true, 'dryrun' => true], function ($message) use (&$said) {
            $said[] = $message;
        });

        $this->assertSame([$stale], $this->state_lines($said), 'the control: the dry run found the learner');
        $this->assertSame(1, $summary['stalestate']);
        $this->assertSame(0, $summary['stateupdated']);
        $this->assertFalse($this->core_state((int) $cm->id, $stale), 'a dry run wrote core\'s completion');
        $this->assertNull($this->grade_of((int) $course->id, $id, $stale), 'a dry run wrote the grade');
    }

    /**
     * The deadline is checked before each stale learner, and the cursor the state pass leaves resumes there.
     *
     * Change that must make it fail: check the deadline only between windows, or resume a state cursor from the
     * first pass.
     *
     * @return void
     */
    public function test_the_state_pass_stops_at_the_deadline_and_resumes(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $items] = $this->tracked_activity();
        $id = (int) $instance->id;
        $learners = [];
        foreach ([1, 2, 3] as $unused) {
            $learners[] = $this->completed_learner($course, $id, $items);
        }
        $healed = function () use ($cm, $learners) {
            return array_map(fn($userid) => (bool) $this->core_state((int) $cm->id, $userid), $learners);
        };
        $first = $learners[0];
        $clock = function () use ($cm, $first) {
            return $this->core_state((int) $cm->id, $first) ? 1000000 : 0;
        };

        $summary = completion_reconciler::reconcile(['state' => true, 'timelimit' => 100, 'clock' => $clock]);

        $this->assertTrue($summary['stopped'], 'the pass ran past its deadline');
        $this->assertSame('state', $summary['cursor']['pass']);
        $this->assertSame([true, false, false], $healed());

        $rest = completion_reconciler::reconcile(['state' => true, 'resume' => $summary['cursor']]);
        $this->assertSame(2, $rest['stalestate'], 'the cursor is not just before the learner it stopped at');
        $this->assertSame(1, $rest['windows'], 'a state cursor walked the passes before it again');
        $this->assertSame([true, true, true], $healed());
    }

    /**
     * A cursor a two-pass build stored resumes there and goes on into the state pass.
     *
     * Change that must make it fail: resume a cursor's own pass only.
     *
     * @return void
     */
    public function test_a_two_pass_cursor_resumes_into_the_state_pass(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $items] = $this->tracked_activity();
        $id = (int) $instance->id;
        $stale = $this->completed_learner($course, $id, $items);
        reconciler_state::load()->set(reconciler_state::CURSOR, json_encode([
            'start' => 1000,
            'since' => 0,
            'full' => true,
            'pass' => 'repair',
            't' => 0,
            'id' => 0,
        ]));

        $summary = completion_reconciler::run_scheduled(null, function () {
            return 2000;
        });

        $this->assertFalse($summary['stopped']);
        $this->assertSame(1, $summary['stalestate'], 'the resumed period never reached the state pass');
        $this->assertEquals(COMPLETION_COMPLETE, $this->core_state((int) $cm->id, $stale)->completionstate);
        $this->assertNull(reconciler_state::read(reconciler_state::CURSOR));
        $this->assertEquals(1000, reconciler_state::read(reconciler_state::LAST_RUN));
    }

    /**
     * An incremental state pass reads the rows completed in its period, whenever they were created.
     *
     * Change that must make it fail: walk the state pass by the creation time.
     *
     * @return void
     */
    public function test_an_incremental_state_pass_reads_the_completions_of_its_period(): void {
        $this->resetAfterTest();
        [$course, $instance, , $items] = $this->tracked_activity();
        $id = (int) $instance->id;
        $now = time();
        $old = $now - 30 * DAYSECS;
        $recent = $this->completed_learner($course, $id, $items, ['timecreated' => $old, 'timecompleted' => $now]);
        $earlier = $this->completed_learner($course, $id, $items, ['timecreated' => $now, 'timecompleted' => $old]);

        $said = [];
        $report = function ($message) use (&$said) {
            $said[] = $message;
        };
        completion_reconciler::reconcile(['state' => true, 'since' => $now - DAYSECS, 'until' => $now + 60], $report);
        $this->assertSame([$recent], $this->state_lines($said));

        $said = [];
        completion_reconciler::reconcile(['state' => true], $report);
        $this->assertSame([$earlier], $this->state_lines($said), 'the control: a full run reaches the earlier completion');
    }

    /**
     * A save that died after its commit leaves the row complete and core behind; the state pass finishes it, and
     * when the work fails again the learner is queued for the post-commit work alone and retried by the next run.
     *
     * Change that must make it fail: queue a failed state learner as owing the whole repair.
     *
     * @return void
     */
    public function test_a_save_that_died_after_its_commit_is_finished(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $cm, [$item]] = $this->tracked_activity();
        $id = (int) $instance->id;
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => '\core\event\user_graded',
            'callback' => '\\' . dying_observer::class . '::observe',
        ]]);
        dying_observer::$armed = true;
        $this->setUser($student);
        try {
            \interactivevideo_util::save_progress(
                $id,
                $student->id,
                json_encode([]),
                json_encode(['id' => $item, 'hasDetails' => true, 'xp' => 10]),
                true,
                'richtext',
                'answer',
                0,
                0,
                0,
                0,
                0,
                true,
                0
            );
            $this->fail('the save did not die');
        } catch (\Error $e) {
            $this->assertSame('the request died after the commit', $e->getMessage());
        } finally {
            // The next request starts with a fresh event manager.
            \core\event\manager::phpunit_reset();
        }
        $this->setAdminUser();
        $this->assertGreaterThan(0, (int) $DB->get_field('interactivevideo_completion', 'timecompleted', [
            'cmid' => $id,
            'userid' => $student->id,
        ]), 'the precondition: the row was committed complete');
        $this->assertFalse($this->core_state((int) $cm->id, (int) $student->id), 'the precondition: core never heard');

        // The gradebook still fails on the first run: the grade it wrote is taken away so it writes again.
        $DB->delete_records('grade_grades', ['userid' => $student->id]);
        try {
            $first = completion_reconciler::run_scheduled();
        } finally {
            dying_observer::$armed = false;
            \core\event\manager::phpunit_reset();
        }
        $this->assertSame(1, $first['stalestate']);
        $this->assertSame(1, $first['failed']);
        $retry = reconciler_state::load()->retry_list();
        $this->assertSame(['n' => 0, 'post' => true], $retry["{$id}:{$student->id}"]);

        $second = completion_reconciler::run_scheduled();

        $this->assertSame(1, $second['retried']);
        $this->assertSame([], reconciler_state::load()->retry_list());
        $this->assertEquals(COMPLETION_COMPLETE, $this->core_state((int) $cm->id, (int) $student->id)->completionstate);
        $this->assertEquals(100, $this->grade_of((int) $course->id, $id, (int) $student->id));
    }

    /**
     * A learner whose second row appears while the repair waits for the lock is skipped and kept for retry, not
     * repaired on whichever row came first.
     *
     * Change that must make it fail: read one row under the lock again.
     *
     * @return void
     */
    public function test_the_repair_skips_a_learner_with_two_rows_under_the_lock(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        [$userid, $completionid] = $this->drifted_learner($id, $item, time());
        $CFG->lock_factory = '\\' . racing_lock_factory::class;
        // The dedupe pass takes no lock here: only the repair does, and the duplicate lands as it waits.
        racing_lock_factory::while_waiting(function () use ($id, $userid) {
            $this->insert_completion($id, $userid);
        });

        $said = [];
        try {
            $summary = completion_reconciler::reconcile([], function ($message) use (&$said) {
                $said[] = $message;
            });
        } finally {
            racing_lock_factory::while_waiting(null);
        }

        $this->assertSame(2, $DB->count_records('interactivevideo_completion', ['cmid' => $id, 'userid' => $userid]));
        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(['post' => false], $summary['retry']["{$id}:{$userid}"]);
        $this->assertFalse($this->repaired($completionid), 'the first of two rows was repaired');
        $this->assertContains("[SKIP] cmid={$id} userid={$userid}  duplicate completion rows left unmerged", $said);
        $this->assertDebuggingNotCalled();
    }

    /**
     * Two rows of one learner, each completing both interactions, as a lost lock leaves them.
     *
     * @param int $instanceid The interactive video instance id.
     * @param array $items The two interaction ids.
     * @param array $survivor Details of the older row, which the merge keeps.
     * @param array $extra Details of the newer row.
     * @param array $fields Column values for both rows.
     * @return array [learner, older row id, newer row id]
     */
    private function duplicate_rows(int $instanceid, array $items, array $survivor, array $extra, array $fields = []): array {
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $fields += ['xp' => 20, 'completionpercentage' => 100, 'timecompleted' => time() - DAYSECS];
        $keep = $this->insert_completion($instanceid, $userid, $items, $survivor, $fields);
        $other = $this->insert_completion($instanceid, $userid, $items, $extra, $fields);
        return [$userid, $keep, $other];
    }

    /**
     * A teacher clears an interaction on one of a learner's two rows; the merge keeps it cleared, does not hand its
     * XP back through the other row's stored total, and takes away the completion the union no longer meets.
     *
     * Change that must make it fail: union a tombstoned interaction back in, or floor the XP by the other row's
     * whole stored total, or keep the earliest completion instant after the clear.
     *
     * @return void
     */
    public function test_a_clear_survives_a_merge_of_duplicate_rows(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, $instance, $cm, [$cleared, $kept]] = $this->activity(['completionpercentage' => 100]);
        $id = (int) $instance->id;
        $before = (time() - HOURSECS) * 1000;
        $details = [
            ['id' => $cleared, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => $before],
            ['id' => $kept, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => $before],
        ];
        [$userid, $keep] = $this->duplicate_rows($id, [$cleared, $kept], $details, $details);
        \interactivevideo_util::delete_completion_data($keep, $cleared, $userid, \context_module::instance($cm->id)->id);

        completion_reconciler::run();

        [$row, $merged] = $this->merged($id, $userid);
        $this->assertSame([(string) $kept], json_decode($row->completeditems), 'the cleared interaction came back');
        $this->assertTrue($merged[$cleared]->deleted, 'the tombstone was not kept as the detail');
        $this->assertEquals(10, (float) $row->xp, 'the other row\'s stored XP handed the cleared XP back');
        $this->assertEquals(50, (int) $row->completionpercentage);
        $this->assertEquals(0, (int) $row->timecompleted, 'a completion the clear took away came back');
    }

    /**
     * A row that completed the interaction again after the clear keeps it, and a tombstone without a time beats a
     * live detail whatever its time.
     *
     * Change that must make it fail: ignore a live detail newer than the clear, read an untimed tombstone as the
     * oldest clear, or stop stamping the clear's time.
     *
     * @return void
     */
    public function test_a_clear_gives_way_only_to_a_later_completion(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [, $instance, $cm, [$item, $other]] = $this->activity();
        $id = (int) $instance->id;
        $contextid = \context_module::instance($cm->id)->id;
        $after = (time() + HOURSECS) * 1000;
        $later = ['id' => $item, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => $after];
        $both = [$later, ['id' => $other, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => $after]];

        // The clear on the older row is stamped now; the newer row completed the interaction an hour later.
        [$redone, $keep] = $this->duplicate_rows($id, [$item, $other], $both, $both);
        \interactivevideo_util::delete_completion_data($keep, $item, $redone, $contextid);
        // The same clear, as a build before clears carried a time wrote it.
        [$untimed, $keep] = $this->duplicate_rows($id, [$item, $other], $both, $both);
        \interactivevideo_util::delete_completion_data($keep, $item, $untimed, $contextid);
        $tombstoned = array_map(function ($entry) use ($item) {
            $detail = json_decode($entry);
            return $detail->id == $item ? json_encode(['id' => $detail->id, 'deleted' => true]) : $entry;
        }, json_decode($DB->get_field('interactivevideo_completion', 'completiondetails', ['id' => $keep])));
        $DB->set_field('interactivevideo_completion', 'completiondetails', json_encode($tombstoned), ['id' => $keep]);

        completion_reconciler::run();

        [$row, $merged] = $this->merged($id, $redone);
        $this->assertContains((string) $item, json_decode($row->completeditems), 'a completion after the clear was lost');
        $this->assertEquals($after, $merged[$item]->timecompleted);
        $this->assertEquals(20, (float) $row->xp);
        [$row, $merged] = $this->merged($id, $untimed);
        $this->assertNotContains((string) $item, json_decode($row->completeditems), 'an untimed clear was undone');
        $this->assertTrue($merged[$item]->deleted);
        $this->assertEquals(10, (float) $row->xp);
    }

    /**
     * A cleared interaction a legacy row recorded without an xp is charged its configured XP against that row's
     * floor, so the merge keeps the row's other legacy XP and not the cleared one's.
     *
     * Change that must make it fail: charge a legacy detail nothing, or drop the floor after a clear.
     *
     * @return void
     */
    public function test_a_clear_takes_its_configured_xp_off_a_legacy_floor(): void {
        $this->resetAfterTest();
        [, $instance, , [$cleared, $kept]] = $this->activity();
        $id = (int) $instance->id;
        $legacy = [['id' => $cleared, 'hasDetails' => true], ['id' => $kept, 'hasDetails' => true]];
        $survivor = [['id' => $cleared, 'deleted' => true, 'timedeleted' => time() * 1000], ['id' => $kept, 'hasDetails' => true]];
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $this->insert_completion($id, $userid, [$kept], $survivor, ['xp' => 10, 'completionpercentage' => 50]);
        $this->insert_completion($id, $userid, [$cleared, $kept], $legacy, ['xp' => 20, 'completionpercentage' => 100]);

        completion_reconciler::run();

        [$row] = $this->merged($id, $userid);
        $this->assertSame([(string) $kept], json_decode($row->completeditems));
        $this->assertEquals(10, (float) $row->xp, 'the legacy floor kept the cleared XP, or lost the other\'s');
    }

    /**
     * The scheduled full sweep's state pass reads only the rows completed since the previous full sweep began; the
     * first sweep reads every row, the command line's --full reads every row, and dedupe and repair keep walking
     * every row on a full sweep.
     *
     * A learner complete in the row with core incomplete stands for one owed without a save: core's row is taken
     * away after the first sweep, as an administrator's change of a completion setting can leave it.
     * Change that must make it fail: let a scheduled full sweep's state pass walk every row.
     *
     * @return void
     */
    public function test_a_scheduled_full_sweep_does_not_walk_old_completions_again(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $cm, $items] = $this->tracked_activity();
        $id = (int) $instance->id;
        $now = time();
        $month = $now - 30 * DAYSECS;
        $old = $this->completed_learner($course, $id, $items, ['timecreated' => $month, 'timecompleted' => $month]);
        $said = [];
        $report = function ($message) use (&$said) {
            $said[] = $message;
        };

        $first = completion_reconciler::run_scheduled($report, fn() => $now);
        $this->assertTrue($first['full']);
        $this->assertSame(0, $first['statesince']);
        $this->assertSame([$old], $this->state_lines($said), 'the first sweep did not read every row');

        // A week on: core's record of the old completion is gone, and a learner completed three days ago is owed.
        $DB->delete_records('course_modules_completion', ['coursemoduleid' => $cm->id, 'userid' => $old]);
        $recent = $this->completed_learner($course, $id, $items, ['timecompleted' => $now - 3 * DAYSECS]);
        // Its log row and its completion row are a month old: only a walk of every row reaches them.
        [, $drifted] = $this->drifted_learner($id, $items[0], $month);
        $DB->set_field('interactivevideo_completion', 'timecreated', $month, ['id' => $drifted]);
        $lastfull = $now - completion_reconciler::FULL_SWEEP_INTERVAL - 60;
        reconciler_state::load()->set(reconciler_state::LAST_FULL, (string) $lastfull);
        $said = [];

        $second = completion_reconciler::run_scheduled($report, fn() => $now + 60);

        $this->assertTrue($second['full']);
        $this->assertSame($lastfull - completion_reconciler::WATERMARK_OVERLAP, $second['statesince']);
        $this->assertSame([$recent], $this->state_lines($said), 'a scheduled full sweep read the old completion again');
        $this->assertTrue($this->repaired($drifted), 'the control: the repair still walks every row on a full sweep');
        $this->assertFalse($this->core_state((int) $cm->id, $old));

        // The operator's full run reads every row.
        $said = [];
        completion_reconciler::reconcile(completion_reconciler::options_from_cli(['full' => true]), $report);
        $this->assertSame([$old], $this->state_lines($said));
        $this->assertEquals(COMPLETION_COMPLETE, $this->core_state((int) $cm->id, $old)->completionstate);
    }

    /**
     * A full period stopped in its state pass resumes with the bound it began with, which the cursor carries.
     *
     * Change that must make it fail: compute the bound again instead of reading it from the cursor.
     *
     * @return void
     */
    public function test_a_stopped_full_period_resumes_its_state_pass_with_its_bound(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $items] = $this->tracked_activity();
        $id = (int) $instance->id;
        $now = time();
        $bound = $now - 10 * DAYSECS;
        $before = $this->completed_learner($course, $id, $items, ['timecompleted' => $bound - DAYSECS]);
        $after = $this->completed_learner($course, $id, $items, ['timecompleted' => $bound + DAYSECS]);
        reconciler_state::load()->set(reconciler_state::CURSOR, json_encode([
            'start' => $now,
            'since' => 0,
            'full' => true,
            'statesince' => $bound,
            'pass' => 'state',
            't' => $bound,
            'id' => 0,
        ]));

        $summary = completion_reconciler::run_scheduled(null, fn() => $now + 60);

        $this->assertFalse($summary['stopped']);
        $this->assertSame($bound, $summary['statesince']);
        $this->assertEquals(COMPLETION_COMPLETE, $this->core_state((int) $cm->id, $after)->completionstate, 'the control');
        $this->assertFalse($this->core_state((int) $cm->id, $before), 'the resumed pass lost the bound it began with');
    }

    /**
     * A completion detail as the player's mark-done writes it for an interaction that keeps no log row.
     *
     * @param int $item The interaction.
     * @param array $fields Fields to add or replace.
     * @return array The detail, as insert_completion() takes it.
     */
    private function done_detail(int $item, array $fields = []): array {
        return $fields + [
            'id' => $item,
            'hasDetails' => false,
            'xp' => 10,
            'percent' => 1,
            'timecompleted' => 1700000000000,
        ];
    }

    /**
     * A learner whose row holds the live detail of every interaction and lists only the first: the race's
     * row for interactions that keep no log row.
     *
     * @param int $instanceid The interactive video instance id.
     * @param array $items The interactions; the first stays listed.
     * @param \stdClass|null $course A course to enrol the learner in, or null for none.
     * @return array [userid, completion id]
     */
    private function detail_drifted_learner(int $instanceid, array $items, ?\stdClass $course = null): array {
        $generator = $this->getDataGenerator();
        $userid = (int) ($course ? $generator->create_and_enrol($course, 'student') : $generator->create_user())->id;
        $details = array_map(fn($item) => $this->done_detail($item), $items);
        $completionid = $this->insert_completion($instanceid, $userid, [reset($items)], $details, ['xp' => 10]);
        return [$userid, $completionid];
    }

    /**
     * The interactions a completion row lists, as ints, sorted.
     *
     * @param int $completionid The completion row.
     * @return array
     */
    private function listed(int $completionid): array {
        global $DB;
        $items = array_map('intval', (array) json_decode($DB->get_field('interactivevideo_completion', 'completeditems', [
            'id' => $completionid,
        ])));
        sort($items);
        return $items;
    }

    /**
     * The details pass puts back an interaction whose live detail survived with no log row, as the log
     * repair would: the XP, the percentage, the completion instant, the cache, the grade and core's
     * completion follow. Without the pass, the log-driven repair leaves the row as it is.
     *
     * Change that must make it fail: leave the pass out of reconcile(), or let reconcile_pair() require a log row.
     *
     * @return void
     */
    public function test_a_live_detail_without_a_log_row_is_put_back_from_details(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, [$one, $two]] = $this->tracked_activity(2);
        $id = (int) $instance->id;
        [$userid, $completionid] = $this->detail_drifted_learner($id, [$one, $two], $course);
        // The cache holds the drifted row, as the learner's own page load leaves it.
        $this->setUser($userid);
        $this->assertSame([(string) $one], json_decode(\interactivevideo_util::get_progress($id, $userid)->completeditems));

        // The control: the log-driven repair and the state pass never see it.
        $summary = completion_reconciler::reconcile(['updatecompletionstate' => true, 'state' => true]);
        $this->assertSame(0, $summary['changed']);
        $this->assertSame([$one], $this->listed($completionid));

        $said = [];
        $before = time();
        $summary = completion_reconciler::reconcile(
            ['details' => true, 'updatecompletionstate' => true],
            function ($message) use (&$said) {
                $said[] = $message;
            }
        );

        $this->assertSame(1, $summary['fromdetails']);
        $this->assertSame(1, $summary['addeditems']);
        $lines = array_values(array_filter($said, fn($message) => str_starts_with($message, '[DETAIL]')));
        $this->assertSame(
            ["[DETAIL] cmid={$id} userid={$userid}  +1 item(s) from live details without a log row "
                . "[{$two} completed 1700000000 xp 10]  -> 100%"],
            $lines
        );
        [$row] = $this->merged($id, $userid);
        $this->assertSame([$one, $two], $this->listed($completionid));
        $this->assertEquals(100, (int) $row->completionpercentage);
        $this->assertEquals(20, (float) $row->xp);
        $this->assertGreaterThanOrEqual($before, (int) $row->timecompleted, 'the repaired threshold has no completion instant');
        $this->assertSame(
            [(string) $one, (string) $two],
            json_decode(\interactivevideo_util::get_progress($id, $userid)->completeditems),
            'the cache still serves the drifted row'
        );
        $this->assertEquals(100, $this->grade_of((int) $course->id, $id, $userid));
        $this->assertEquals(COMPLETION_COMPLETE, $this->core_state((int) $cm->id, $userid)->completionstate);
    }

    /**
     * Only a live detail that reads as a finished completion of a reachable gradable interaction keeping no
     * log row is put back: not a tombstone, not an interaction that is gone or grades nothing, not the
     * analytics watch percentage, not a video track in progress, not a completion that wrote a log row.
     *
     * Change that must make it fail: drop any one condition of is_completion_without_log(), or weigh details
     * of interactions outside the activity's gradable set.
     *
     * @return void
     */
    public function test_only_a_finished_detail_of_a_gradable_interaction_is_put_back(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , [$one, $two]] = $this->activity([], 2);
        $id = (int) $instance->id;
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $comment = (int) $generator->create_item($instance, ['hascompletion' => 0, 'timestamp' => 9])->id;
        $gone = (int) $generator->create_item($instance, ['timestamp' => 10])->id;
        $DB->delete_records('interactivevideo_items', ['id' => $gone]);
        \interactivevideo_util::invalidate_items_cache($id);
        $time = 1700000000000;
        $shapes = [
            'drifted' => $this->done_detail($two),
            'tombstone' => ['id' => $two, 'deleted' => true, 'timedeleted' => $time],
            'tombstone with a time' => ['id' => $two, 'deleted' => true, 'timedeleted' => $time, 'timecompleted' => $time],
            'grades nothing' => $this->done_detail($comment),
            'gone' => $this->done_detail($gone),
            'watch percentage' => ['id' => $two, 'percentage' => 40, 'xp' => 0, 'hasDetails' => false,
                'reportView' => '<span>40%</span>'],
            'track in progress' => $this->done_detail($two, ['completed' => false, 'xp' => 3]),
            'track view in progress' => $this->done_detail($two, [
                'xp' => 3,
                'reportView' => json_encode(['xp' => 3, 'completed' => false, 'count' => '1 / 3']),
            ]),
            'track finished' => $this->done_detail($two, [
                'completed' => true,
                'reportView' => json_encode(['xp' => 10, 'completed' => true, 'count' => '3 / 3']),
            ]),
            'wrote a log row' => $this->done_detail($two, ['hasDetails' => true]),
        ];
        $rows = [];
        foreach ($shapes as $shape => $detail) {
            $userid = (int) $this->getDataGenerator()->create_user()->id;
            $rows[$shape] = $this->insert_completion($id, $userid, [$one], [$this->done_detail($one), $detail], ['xp' => 10]);
        }

        $summary = completion_reconciler::reconcile(['details' => true]);

        $listed = array_map([$this, 'listed'], $rows);
        $expected = array_fill_keys(array_keys($shapes), [$one]);
        $expected['drifted'] = [$one, $two];
        $expected['track finished'] = [$one, $two];
        $this->assertSame($expected, $listed);
        $this->assertSame(2, $summary['fromdetails']);
    }

    /**
     * A learner whose row is missing nothing takes no lock and costs no write; one learner who is missing
     * something takes one for the repair and one for the grade and the completion that follow it.
     *
     * Change that must make it fail: send every learner of a window to the locked repair.
     *
     * @return void
     */
    public function test_a_row_with_nothing_missing_costs_no_lock_and_no_write(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity([], 1);
        $id = (int) $instance->id;
        for ($i = 0; $i < 5; $i++) {
            $userid = (int) $this->getDataGenerator()->create_user()->id;
            $this->insert_completion($id, $userid, [$item], [$this->done_detail($item)], ['xp' => 10]);
        }
        $CFG->lock_factory = '\\' . recording_lock_factory::class;
        recording_lock_factory::reset();

        $writes = $DB->perf_get_writes();
        $summary = completion_reconciler::reconcile(['instanceids' => [$id], 'details' => true]);

        $this->assertSame(5, $summary['scanned']);
        $this->assertSame(0, $summary['changed']);
        $this->assertSame([], recording_lock_factory::requests(), 'a learner with nothing missing took the lock');
        $this->assertSame($writes, $DB->perf_get_writes(), 'a learner with nothing missing cost a write');

        // The control: a learner who is missing something takes each lock once and is written.
        [, $two, , $items] = $this->activity([], 2);
        [$userid] = $this->detail_drifted_learner((int) $two->id, $items);
        recording_lock_factory::reset();
        $writes = $DB->perf_get_writes();
        completion_reconciler::reconcile(['instanceids' => [(int) $two->id], 'details' => true]);
        $this->assertSame(
            ["completion_{$two->id}_{$userid}", learner_results::lock_key('interactivevideo', (int) $two->id, $userid)],
            array_column(recording_lock_factory::requests(), 'resource')
        );
        $this->assertGreaterThan($writes, $DB->perf_get_writes());
    }

    /**
     * A learner with two completion rows is left for the merge, on the retry list, without a lock; the next
     * learner of the same run is repaired.
     *
     * Change that must make it fail: let the window's probe send a learner with two rows to the locked repair.
     *
     * @return void
     */
    public function test_the_details_pass_skips_a_learner_with_two_rows(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [, $instance, , $items] = $this->activity([], 2);
        $id = (int) $instance->id;
        [$twice, $first] = $this->detail_drifted_learner($id, $items);
        $details = array_map(fn($item) => $this->done_detail($item), $items);
        $second = $this->insert_completion($id, $twice, [reset($items)], $details, ['xp' => 10]);
        [, $control] = $this->detail_drifted_learner($id, $items);
        $CFG->lock_factory = '\\' . recording_lock_factory::class;
        recording_lock_factory::reset();

        // Resumed at the details pass, so the merge does not run first.
        $said = [];
        $summary = completion_reconciler::reconcile(
            ['details' => true, 'resume' => ['pass' => 'details', 't' => 0, 'id' => 0]],
            function ($message) use (&$said) {
                $said[] = $message;
            }
        );

        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(["{$id}:{$twice}" => ['post' => false]], $summary['retry']);
        $this->assertContains("[SKIP] cmid={$id} userid={$twice}  duplicate completion rows left unmerged", $said);
        $this->assertSame([reset($items)], $this->listed($first));
        $this->assertSame([reset($items)], $this->listed($second));
        $this->assertSame(2, $DB->count_records('interactivevideo_completion', ['cmid' => $id, 'userid' => $twice]));
        $locked = array_column(recording_lock_factory::requests(), 'resource');
        $this->assertNotContains("completion_{$id}_{$twice}", $locked, 'the learner with two rows took the lock');
        $this->assertSame($items, $this->listed($control), 'the control was not repaired');
    }

    /**
     * A dry run of the details pass reports what it would put back and writes nothing.
     *
     * Change that must make it fail: drop the dry run from the details pass's write.
     *
     * @return void
     */
    public function test_a_details_dry_run_writes_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        [, $instance, , $items] = $this->activity([], 2);
        $id = (int) $instance->id;
        [$userid, $completionid] = $this->detail_drifted_learner($id, $items);
        $row = $DB->get_record('interactivevideo_completion', ['id' => $completionid]);

        $said = [];
        $writes = $DB->perf_get_writes();
        $summary = completion_reconciler::reconcile(['details' => true, 'dryrun' => true], function ($message) use (&$said) {
            $said[] = $message;
        });

        $this->assertSame(1, $summary['fromdetails']);
        $prefix = "[DETAIL] cmid={$id} userid={$userid} ";
        $this->assertCount(1, array_filter($said, fn($message) => str_starts_with($message, $prefix)));
        $this->assertEquals($row, $DB->get_record('interactivevideo_completion', ['id' => $completionid]));
        $this->assertSame($writes, $DB->perf_get_writes(), 'a dry run wrote');
    }

    /**
     * A details pass stopped by the window cap leaves a cursor in its own pass that the next run resumes
     * after; a cursor an older build stored, which names an earlier pass, still resumes and goes on to it.
     *
     * Change that must make it fail: walk the details pass by its own time instead of by id, or start it over.
     *
     * @return void
     */
    public function test_the_details_pass_resumes_from_its_cursor_and_an_older_one(): void {
        $this->resetAfterTest();
        [, $instance, , $items] = $this->activity([], 2);
        $id = (int) $instance->id;
        $rows = [];
        foreach ([1, 2, 3] as $unused) {
            $rows[] = $this->detail_drifted_learner($id, $items)[1];
        }
        $repaired = fn() => array_map(fn($row) => count($this->listed($row)) === 2, $rows);

        $first = completion_reconciler::reconcile([
            'details' => true,
            'resume' => ['pass' => 'details', 't' => 0, 'id' => 0],
            'windowsize' => 1,
            'maxwindows' => 1,
        ]);
        $this->assertTrue($first['stopped']);
        $this->assertSame(['pass' => 'details', 't' => 0, 'id' => $rows[0]], $first['cursor']);
        $this->assertSame([true, false, false], $repaired());

        $second = completion_reconciler::reconcile([
            'details' => true,
            'resume' => $first['cursor'],
            'windowsize' => 1,
            'maxwindows' => 1,
        ]);
        $this->assertSame(['pass' => 'details', 't' => 0, 'id' => $rows[1]], $second['cursor']);
        $this->assertSame(1, $second['scanned'], 'the resumed pass started over');
        $this->assertSame([true, true, false], $repaired());

        // A cursor a three-pass build stored names the state pass at the latest; it resumes there and goes on.
        $older = completion_reconciler::reconcile([
            'details' => true,
            'state' => true,
            'resume' => ['pass' => 'state', 't' => 0, 'id' => 0],
        ]);
        $this->assertFalse($older['stopped']);
        $this->assertSame(1, $older['fromdetails']);
        $this->assertSame([true, true, true], $repaired());
    }

    /**
     * The details pass runs on the command line's --repair-from-details only, over every row whatever the
     * watermark; neither the scheduled run, on its first full sweep or a later one, nor run() starts it.
     *
     * Change that must make it fail: let the scheduled run or run() start the pass, or bound its walk by since.
     *
     * @return void
     */
    public function test_the_details_pass_runs_on_the_command_line_only(): void {
        $this->resetAfterTest();
        [, $instance, , $items] = $this->activity([], 2);
        $id = (int) $instance->id;
        [, $completionid] = $this->detail_drifted_learner($id, $items);
        $now = time();

        $this->assertFalse(completion_reconciler::options_from_cli([])['details']);
        $this->assertTrue(completion_reconciler::options_from_cli(['repair-from-details' => true])['details']);

        // The first scheduled run is a full sweep, and so is one a week later: neither repairs from details.
        $summary = completion_reconciler::run_scheduled(null, fn() => $now);
        $this->assertTrue($summary['full']);
        $this->assertSame(0, $summary['fromdetails']);
        $summary = completion_reconciler::run_scheduled(null, fn() => $now + completion_reconciler::FULL_SWEEP_INTERVAL + 60);
        $this->assertTrue($summary['full']);
        $this->assertSame(0, $summary['fromdetails']);
        $this->assertSame(0, completion_reconciler::run($id)['fromdetails']);
        $this->assertSame([reset($items)], $this->listed($completionid), 'a run nobody asked to repair from details did');

        // The command line, incremental from the watermark the scheduled runs left, still walks every row.
        $options = completion_reconciler::options_from_cli(['repair-from-details' => true]);
        $this->assertGreaterThan(0, $options['since'], 'the precondition: an incremental run');
        $summary = completion_reconciler::reconcile($options);
        $this->assertSame(1, $summary['fromdetails']);
        $this->assertSame($items, $this->listed($completionid));
    }

    /**
     * A gradable interaction a content type is still tracking, with its log row and its live in-progress
     * detail, is not completed by the scheduled run nor by $promotefromlogs: the analytics watch percentage
     * (no completion time) and a video track in progress (completed false). A finished detail beside a log
     * row is still put back, and $promotefromlogs still takes a log row with no detail at all.
     *
     * Change that must make it fail: take any live detail as evidence again, or let $promotefromlogs take an
     * interaction whose detail is unfinished.
     *
     * @return void
     */
    public function test_an_interaction_still_tracked_is_not_completed_by_the_log_repair(): void {
        $this->resetAfterTest();
        [, $instance, , [$one, $two]] = $this->activity([], 2);
        $id = (int) $instance->id;
        $shapes = [
            'watch percentage' => ['id' => $two, 'percentage' => 40, 'xp' => 0, 'hasDetails' => false,
                'reportView' => '<span>40%</span>'],
            'track in progress' => $this->done_detail($two, ['completed' => false, 'xp' => 3]),
            'finished' => $this->done_detail($two),
            'no detail' => null,
        ];
        $rows = [];
        foreach ($shapes as $shape => $detail) {
            $userid = (int) $this->getDataGenerator()->create_user()->id;
            $details = $detail === null ? [$this->done_detail($one)] : [$this->done_detail($one), $detail];
            $rows[$shape] = $this->insert_completion($id, $userid, [$one], $details, ['xp' => 10]);
            $this->insert_log($id, $userid, $two, $rows[$shape], time(), '');
        }
        // A gradable interaction: the precondition that makes the log repair weigh it.
        $this->assertArrayHasKey((string) $two, \interactivevideo_util::get_completion_items($id));

        completion_reconciler::run_scheduled(null, fn() => time());

        $expected = array_fill_keys(array_keys($shapes), [$one]);
        $expected['finished'] = [$one, $two];
        $this->assertSame($expected, array_map([$this, 'listed'], $rows), 'the scheduled run');

        completion_reconciler::reconcile(['promotefromlogs' => true]);

        $expected['no detail'] = [$one, $two];
        $this->assertSame($expected, array_map([$this, 'listed'], $rows), 'the promotion from logs');
    }
}
