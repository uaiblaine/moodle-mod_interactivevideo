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

use mod_interactivevideo\tests\fixtures\completion_lock_probe;
use mod_interactivevideo\tests\fixtures\throwing_lock_factory;
use mod_interactivevideo\tests\fixtures\tracking_lock_factory;

/**
 * The reconciler's merge of duplicate completion rows, and the readers of the logs it leaves.
 *
 * Metadata stays in docblocks while the plugin supports 4.5, whose moodle-cs leg cannot see attributes.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_interactivevideo\completion_reconciler
 * @covers     \mod_interactivevideo\task\reconcile_completion
 * @covers     ::xmldb_interactivevideo_upgrade
 * @covers     \interactivevideo_util::get_newest_log
 * @covers     \interactivevideo_util::is_progress_complete
 * @covers     \interactivevideo_util::update_grade_from_xp
 * @covers     \interactivevideo_util::save_log
 * @covers     \interactivevideo_util::get_log
 * @covers     \interactivevideo_util::get_recording_log_id
 * @covers     \interactivevideo_util::save_progress
 */
final class completion_reconciler_test extends \advanced_testcase {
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
        return (int) $DB->insert_record('interactivevideo_completion', (object) ($fields + [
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
                ['id' => $item, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => time() * 1000],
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
        $this->assertFalse(property_exists($details[$legacy], 'xp'), 'control: the legacy detail kept no xp');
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

        $refused = [
            'alias disagrees' => ['instanceid' => $one->id, 'cmid' => $other->id],
            'course and instance' => ['courseid' => $course->id, 'instanceid' => $one->id],
            'no such course' => ['courseid' => 999999999],
            'no such instance' => ['instanceid' => 999999999],
            'unreadable since' => ['since' => 'yesterday'],
            'impossible date' => ['since' => '2026-02-30'],
            'full and since' => ['full' => true, 'since' => '2026-10-01'],
            'unreadable time limit' => ['time-limit' => 'soon'],
            // A cast would read each of these as 0, which is every activity on the site.
            'word as instance' => ['instanceid' => 'abc'],
            'negative course' => ['courseid' => '-1'],
            'trailing letters' => ['cmid' => '12abc'],
            'explicit zero' => ['instanceid' => '0'],
        ];
        foreach ($refused as $case => $cli) {
            try {
                completion_reconciler::options_from_cli($cli);
                $this->fail("accepted: {$case}");
            } catch (\moodle_exception $e) {
                $this->assertInstanceOf(\moodle_exception::class, $e, $case);
            }
        }

        $midnight = (new \DateTimeImmutable('2026-10-01', \core_date::get_server_timezone_object()))->getTimestamp();
        $this->assertSame($midnight, completion_reconciler::options_from_cli(['since' => '2026-10-01'])['since']);
        $this->assertSame(1700000000, completion_reconciler::options_from_cli(['since' => '1700000000'])['since']);
        $this->assertSame(120, completion_reconciler::options_from_cli(['time-limit' => '120'])['timelimit']);

        // Without --since or --full, the window starts at the task's watermark less the overlap.
        $this->assertSame(0, completion_reconciler::options_from_cli([])['since'], 'before any run, everything');
        set_config('reconcile_lastrun', 1000000, 'mod_interactivevideo');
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
        set_config('reconcile_lastrun', $now - 3 * DAYSECS, 'mod_interactivevideo');
        set_config('reconcile_lastfull', $now - DAYSECS, 'mod_interactivevideo');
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
        $this->assertEquals($now, get_config('mod_interactivevideo', 'reconcile_lastrun'));

        // The command line's --full looks at everyone.
        completion_reconciler::reconcile(completion_reconciler::options_from_cli(['full' => true]));
        $this->assertTrue($this->repaired($oldrepair));
        $this->assertSame(1, $count($olddupe));

        // And the scheduled run makes a full sweep of its own once the last one is a week old.
        set_config('reconcile_lastfull', $now - completion_reconciler::FULL_SWEEP_INTERVAL - 1, 'mod_interactivevideo');
        $summary = completion_reconciler::run_scheduled(null, function () use ($now) {
            return $now + 60;
        });
        $this->assertTrue($summary['full']);
        $this->assertSame(0, $summary['since']);
        $this->assertEquals($now + 60, get_config('mod_interactivevideo', 'reconcile_lastfull'));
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
        $this->assertFalse(get_config('mod_interactivevideo', 'reconcile_lastrun'), 'a stopped run moved the watermark');
        $this->assertNotEmpty(get_config('mod_interactivevideo', 'reconcile_cursor'));

        $second = completion_reconciler::run_scheduled(null, function () {
            return 5000;
        }, 0, 0, 1);

        $this->assertFalse($second['stopped']);
        $this->assertSame(2, $second['scanned'], 'the resumed run started over instead of after the cursor');
        $this->assertSame([true, true, true], array_map([$this, 'repaired'], $learners));
        $this->assertFalse(get_config('mod_interactivevideo', 'reconcile_cursor'), 'a finished period kept its cursor');
        $this->assertEquals(1000, get_config('mod_interactivevideo', 'reconcile_lastrun'), 'the watermark is not the period start');
        $this->assertEquals(1000, get_config('mod_interactivevideo', 'reconcile_lastfull'));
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

        // A fresh install builds from install.xml, which this test site was installed from before any edit.
        $xmldb = new \xmldb_file($CFG->dirroot . '/mod/interactivevideo/db/install.xml');
        $this->assertTrue($xmldb->loadXMLStructure());
        foreach ($indexes as $tablename => [$column, $name]) {
            $declared = $xmldb->getStructure()->getTable($tablename)->getIndex($name);
            $this->assertNotNull($declared, "install.xml does not declare the {$tablename} index");
            $this->assertSame([$column, 'id'], $declared->getFields());
        }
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
        $this->assertEquals(1000, get_config('mod_interactivevideo', 'reconcile_lastrun'));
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
        $retry = json_decode(get_config('mod_interactivevideo', 'reconcile_retry'), true);
        $this->assertSame(["{$id}:{$failing}", "{$id}:{$stuck}"], array_keys($retry));

        // The next run is incremental: the rows are a month old, so only the retry list reaches them.
        throwing_lock_factory::$failon = ["completion_{$id}_{$stuck}"];
        $second = completion_reconciler::run_scheduled();
        $this->assertFalse($second['full']);
        $this->assertSame(0, $second['scanned']);
        $this->assertSame(1, $second['retried']);
        $this->assertTrue($this->repaired($failingrow), 'the retry list did not repair the learner');
        $retry = json_decode(get_config('mod_interactivevideo', 'reconcile_retry'), true);
        $this->assertSame(["{$id}:{$stuck}"], array_keys($retry));

        $said = [];
        for ($run = 0; $run < completion_reconciler::RETRY_ATTEMPTS; $run++) {
            completion_reconciler::run_scheduled(function ($message) use (&$said) {
                $said[] = $message;
            });
        }
        throwing_lock_factory::$failon = [];
        $this->assertFalse(get_config('mod_interactivevideo', 'reconcile_retry'), 'a learner that never succeeds stays forever');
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
        $retry = json_decode(get_config('mod_interactivevideo', 'reconcile_retry'), true);
        $this->assertSame(['n' => 0, 'post' => true], $retry["{$instance->id}:{$student->id}"]);

        $DB->import_record('course', $courserecord);
        $second = completion_reconciler::run_scheduled();

        $this->assertSame(1, $second['retried']);
        $this->assertFalse(get_config('mod_interactivevideo', 'reconcile_retry'));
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

        $retry = json_decode((string) get_config('mod_interactivevideo', 'reconcile_retry'), true);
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
        set_config('reconcile_retry', json_encode($list), 'mod_interactivevideo');
        $first = $learners[0];
        $clock = function () use ($first) {
            return $this->repaired($first) ? 1000000 : 1000;
        };

        $summary = completion_reconciler::run_scheduled(null, $clock, 100);

        $this->assertSame(1, $summary['retried']);
        $this->assertTrue($summary['stopped'], 'the walk started after the deadline');
        $this->assertSame([true, false, false], array_map([$this, 'repaired'], $learners));
        $retry = json_decode((string) get_config('mod_interactivevideo', 'reconcile_retry'), true);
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
        $retry = json_decode((string) get_config('mod_interactivevideo', 'reconcile_retry'), true);
        $this->assertSame(["{$id}:{$failing}" => ['n' => 0, 'post' => false]], $retry, 'the failure was not kept');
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
     * A teacher's clear stays when the interaction is opened again: what a content type tracks then is no completion.
     *
     * A watch percentage written over the tombstone is a live detail beside a fresh log row, which the scheduled repair
     * would otherwise read as the evidence of a completion and credit. The control is the other learner, whose
     * interaction was completed again after the same clear: that one is put back.
     *
     * @return void
     */
    public function test_a_clear_is_not_undone_by_what_a_type_tracks_afterwards(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [, $instance, $cm, [$item]] = $this->activity();
        $id = (int) $instance->id;
        $contextid = \context_module::instance($cm->id)->id;
        $tracked = ['id' => $item, 'percentage' => 12, 'xp' => 10, 'hasDetails' => false];
        $cases = ['tracked' => $tracked, 'completed' => $tracked + ['timecompleted' => time() * 1000]];
        $rows = [];
        foreach ($cases as $name => $detail) {
            $userid = (int) $this->getDataGenerator()->create_user()->id;
            $done = ['id' => $item, 'hasDetails' => true, 'xp' => 10, 'timecompleted' => (time() - HOURSECS) * 1000];
            $completionid = $this->insert_completion($id, $userid, [$item], [$done], ['xp' => 10, 'completionpercentage' => 50]);
            \interactivevideo_util::delete_completion_data($completionid, $item, $userid, $contextid);
            $this->assertTrue($this->merged($id, $userid)[1][$item]->deleted, 'precondition: the clear left its tombstone');
            $stored = json_encode([json_encode($detail)]);
            $DB->set_field('interactivevideo_completion', 'completiondetails', $stored, ['id' => $completionid]);
            $this->insert_log($id, $userid, $item, $completionid, time(), '');
            $rows[$name] = $completionid;
        }

        completion_reconciler::run_scheduled();

        $read = function (string $name) use ($DB, &$rows) {
            return $DB->get_record('interactivevideo_completion', ['id' => $rows[$name]], '*', MUST_EXIST);
        };
        $this->assertSame([(string) $item], json_decode($read('completed')->completeditems), 'control: a completion is put back');
        $this->assertSame([], json_decode($read('tracked')->completeditems), 'the repair undid the clear');
        $this->assertEquals(0, (float) $read('tracked')->xp);

        // Nor when an operator asks for the log rows without a detail to be promoted: this one's detail says unfinished.
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $rows['bare'] = $this->insert_completion($id, $userid, [], [], ['xp' => 0, 'completionpercentage' => 0]);
        $this->insert_log($id, $userid, $item, $rows['bare'], time(), '');
        completion_reconciler::run($id, false, null, false, false, true);
        $this->assertSame([(string) $item], json_decode($read('bare')->completeditems), 'control: a bare log row is promoted');
        $this->assertSame([], json_decode($read('tracked')->completeditems), 'the promotion undid the clear');
    }

    /**
     * A learner taken off the retry list while a run goes on is not written back by it.
     *
     * Two learners fail; the erasure of the first runs after the window that listed them is stored. The control is the
     * second, who stays listed when the run ends.
     *
     * @return void
     */
    public function test_a_learner_erased_during_a_run_stays_off_the_retry_list(): void {
        $this->resetAfterTest();
        [, $instance, , [$item]] = $this->activity();
        $id = (int) $instance->id;
        $now = time();
        [$erased] = $this->drifted_learner($id, $item, $now - 20);
        [$kept] = $this->drifted_learner($id, $item, $now - 10);
        $this->fail_locks_for($id, [$erased, $kept]);
        $erase = function () use ($id, $erased, $kept) {
            if (array_keys(local\reconciler_state::retry_list()) === ["{$id}:{$erased}", "{$id}:{$kept}"]) {
                local\reconciler_state::forget_learners([$id], [$erased]);
            }
            return time();
        };

        // A clock is asked before every window, so the erasure falls between two of them.
        completion_reconciler::run_scheduled(null, $erase, 900, 500, 2);

        $this->assertSame(["{$id}:{$kept}"], array_keys(local\reconciler_state::retry_list()));
    }
}
