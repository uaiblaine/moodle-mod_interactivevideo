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

namespace mod_interactivevideo\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->libdir . '/upgradelib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/db/upgrade.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/duplicate_progress.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/recording_lock_factory.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/throwing_lock_factory.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/unavailable_lock_factory.php');

use mod_interactivevideo\task\settle_merged_progress;
use mod_interactivevideo\tests\fixtures\duplicate_progress;
use mod_interactivevideo\tests\fixtures\throwing_lock_factory;
use mod_interactivevideo\tests\fixtures\unavailable_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversMethod;

/**
 * One progress row per learner and activity: the unique index, the upgrade that makes it, and a create that loses.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_make_progress_unique')]
#[CoversFunction('xmldb_interactivevideo_upgrade')]
#[CoversClass(settle_merged_progress::class)]
#[CoversClass(\mod_interactivevideo\completion_reconciler::class)]
#[CoversMethod(\interactivevideo_util::class, 'get_or_create_completion')]
final class unique_progress_test extends \advanced_testcase {
    use duplicate_progress;

    /**
     * Reset, and act as admin.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * Give the lock factory and the index back.
     *
     * @return void
     */
    protected function tearDown(): void {
        global $CFG;
        unset($CFG->lock_factory);
        throwing_lock_factory::$failon = [];
        $this->forbid_duplicate_progress();
        parent::tearDown();
    }

    /**
     * An activity graded out of 100 and completed at 100 %, with two interactions of 10 XP and a learner holding a row
     * for each: what two first requests left when nothing refused the second.
     *
     * @return \stdClass course, instance, cm, key (the row's cmid), student, rows
     */
    private function duplicated(): \stdClass {
        $generator = $this->getDataGenerator();
        $plugin = $generator->get_plugin_generator('mod_interactivevideo');
        $data = new \stdClass();
        $data->course = $generator->create_course(['enablecompletion' => 1]);
        $data->instance = $plugin->create_instance(
            ['course' => $data->course->id, 'grade' => 100, 'completionpercentage' => 100],
            ['completion' => COMPLETION_TRACKING_AUTOMATIC]
        );
        $data->cm = get_coursemodule_from_instance('interactivevideo', $data->instance->id, 0, false, MUST_EXIST);
        $data->key = (int) $data->instance->id;
        $data->student = $generator->create_and_enrol($data->course, 'student');
        $data->rows = [];
        foreach ([5, 6] as $timestamp) {
            $item = (int) $plugin->create_item($data->instance, ['xp' => 10, 'timestamp' => $timestamp])->id;
            $data->rows[] = $this->insert_progress_row((object) [
                'cmid' => $data->key,
                'userid' => $data->student->id,
                'timecreated' => 1700000000,
                'timecompleted' => 0,
                'xp' => 10,
                'completeditems' => json_encode([(string) $item]),
                'completionpercentage' => 50,
                'completiondetails' => json_encode([json_encode(['id' => $item, 'xp' => 10, 'hasDetails' => true])]),
            ]);
        }
        return $data;
    }

    /**
     * Whether the table's index on (cmid, userid) is unique; null when it has none.
     *
     * @return bool|null
     */
    private function pair_is_unique(): ?bool {
        global $DB;
        foreach ($DB->get_indexes('interactivevideo_completion') as $index) {
            if ($index['columns'] === ['cmid', 'userid']) {
                return (bool) $index['unique'];
            }
        }
        return null;
    }

    /**
     * Run the plugin's upgrade from the version before the unique index.
     *
     * @return void
     */
    private function upgrade(): void {
        set_config('version', 2026122202, 'mod_interactivevideo');
        ob_start();
        try {
            xmldb_interactivevideo_upgrade(2026122202);
        } finally {
            ob_end_clean();
            // As core does when the upgrade ends; a merge extends its time limit, which marks the site as upgrading.
            unset_config('upgraderunning');
        }
    }

    /**
     * The learner's grade.
     *
     * @param \stdClass $data As duplicated() returns it.
     * @return float|null
     */
    private function grade(\stdClass $data): ?float {
        $grades = grade_get_grades($data->course->id, 'mod', 'interactivevideo', $data->instance->id, $data->student->id);
        $grade = $grades->items[0]->grades[$data->student->id]->grade ?? null;
        return $grade === null ? null : (float) $grade;
    }

    /**
     * A new site has the unique index, and it refuses a learner's second row.
     *
     * @return void
     */
    public function test_a_new_site_allows_one_row_per_learner_and_activity(): void {
        global $CFG, $DB;
        $this->assertTrue($this->pair_is_unique());
        // The test site was built from install.xml before any edit of it, so the file is read as well.
        $xmldb = new \xmldb_file($CFG->dirroot . '/mod/interactivevideo/db/install.xml');
        $this->assertTrue($xmldb->loadXMLStructure());
        $declared = $xmldb->getStructure()->getTable('interactivevideo_completion')->getIndex('cmiduserid');
        $this->assertTrue($declared->getUnique());
        $row = (object) ['cmid' => 4242, 'userid' => 4243, 'timecreated' => 1];
        $DB->insert_record('interactivevideo_completion', $row);
        $DB->insert_record('interactivevideo_completion', (object) (['userid' => 4244] + (array) $row));
        $this->expectException(\dml_write_exception::class);
        $DB->insert_record('interactivevideo_completion', $row);
    }

    /**
     * The upgrade merges the duplicates, makes the pair unique and leaves the grade and the completion to cron.
     *
     * @return void
     */
    public function test_the_upgrade_merges_the_duplicates_and_makes_the_pair_unique(): void {
        global $DB;
        $data = $this->duplicated();
        $bystander = $this->insert_progress_row((object) ['cmid' => $data->key, 'userid' => 4243, 'timecreated' => 1, 'xp' => 3]);
        $this->assertFalse($this->pair_is_unique(), 'the precondition: the index of a site before the upgrade');
        $sink = $this->redirectEvents();

        $this->upgrade();

        $this->assertTrue($this->pair_is_unique());
        $rows = $DB->get_records('interactivevideo_completion', ['cmid' => $data->key], 'id');
        $this->assertSame([$data->rows[0], $bystander], array_map('intval', array_keys($rows)));
        $this->assertCount(2, json_decode($rows[$data->rows[0]]->completeditems), 'both rows\' interactions are kept');
        $this->assertEquals(100, $rows[$data->rows[0]]->completionpercentage);
        $this->assertGreaterThanOrEqual(2026122300, (int) get_config('mod_interactivevideo', 'version'));
        $this->assertSame([], $sink->get_events(), 'an upgrade raises no events');
        $sink->close();
        $this->assertNull($this->grade($data), 'the control: nothing has graded the merged row yet');

        $this->run_all_adhoc_tasks();
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(settle_merged_progress::class));
        $this->assertEquals(100.0, $this->grade($data));
        $completion = new \completion_info(get_course($data->course->id));
        $cminfo = get_fast_modinfo($data->course->id)->get_cm($data->cm->id);
        $this->assertEquals(
            COMPLETION_COMPLETE,
            $completion->get_data($cminfo, false, $data->student->id)->completionstate
        );
    }

    /**
     * A site without duplicates gets the index and no task, also when an earlier attempt stopped with no index at all,
     * and running the step again changes nothing.
     *
     * @return void
     */
    public function test_the_step_can_run_again_from_any_point(): void {
        global $DB;
        $this->allow_duplicate_progress();
        $DB->get_manager()->drop_index(
            new \xmldb_table('interactivevideo_completion'),
            new \xmldb_index('cmiduserid', XMLDB_INDEX_NOTUNIQUE, ['cmid', 'userid'])
        );
        $this->assertNull($this->pair_is_unique());
        foreach (['from no index', 'again'] as $attempt) {
            $this->upgrade();
            $this->assertTrue($this->pair_is_unique(), $attempt);
        }
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(settle_merged_progress::class));
    }

    /**
     * A learner whose rows cannot be merged stops the upgrade with both rows and the old index in place.
     *
     * @return void
     */
    public function test_a_pair_that_cannot_be_merged_stops_the_upgrade_and_loses_nothing(): void {
        global $CFG, $DB;
        $data = $this->duplicated();
        $CFG->lock_factory = '\\' . unavailable_lock_factory::class;
        try {
            $this->upgrade();
            $this->fail('the upgrade went on over two rows');
        } catch (\moodle_exception $e) {
            $this->assertSame('duplicateprogress', $e->errorcode);
            $this->assertStringContainsString((string) $data->student->id, $e->getMessage());
            $this->assertStringContainsString(get_string('duplicateprogressbusy', 'mod_interactivevideo'), $e->getMessage());
        }
        $this->assertSame(2, $DB->count_records('interactivevideo_completion', ['cmid' => $data->key]));
        $this->assertFalse($this->pair_is_unique());

        unset($CFG->lock_factory);
        $this->upgrade();
        $this->assertSame(1, $DB->count_records('interactivevideo_completion', ['cmid' => $data->key]), 'the retry finishes');
        $this->assertTrue($this->pair_is_unique());
    }

    /**
     * The learners merged before the upgrade stopped at another keep their grade work queued: the next attempt no longer
     * sees them as duplicates.
     *
     * @return void
     */
    public function test_an_upgrade_that_stops_half_way_still_owes_every_learner(): void {
        global $CFG, $DB;
        $merged = $this->duplicated();
        $stuck = $this->duplicated();
        $CFG->lock_factory = '\\' . throwing_lock_factory::class;
        throwing_lock_factory::$failon = ["completion_{$stuck->key}_{$stuck->student->id}"];
        try {
            $this->upgrade();
            $this->fail('the upgrade went on over two rows');
        } catch (\moodle_exception $e) {
            $this->assertSame('duplicateprogress', $e->errorcode);
            $this->assertStringContainsString('lock failure for', $e->getMessage(), 'the administrator is not told the cause');
        }
        $this->assertSame(2, $DB->count_records('interactivevideo_completion', ['cmid' => $stuck->key]));

        unset($CFG->lock_factory);
        $this->upgrade();
        $this->run_all_adhoc_tasks();
        foreach ([$merged, $stuck] as $data) {
            $this->assertSame(1, $DB->count_records('interactivevideo_completion', ['cmid' => $data->key]));
            $this->assertEquals(100.0, $this->grade($data));
        }
    }

    /**
     * One learner whose grade cannot be written does not cost the next one theirs, and the task fails, so core runs it
     * again; a row nobody owns is passed over.
     *
     * @return void
     */
    public function test_the_task_tries_every_learner_and_then_fails(): void {
        global $DB;
        $broken = $this->duplicated();
        $sound = $this->duplicated();
        \mod_interactivevideo\completion_reconciler::merge_every_duplicate();
        unset_config('upgraderunning');
        $course = $DB->get_record('course', ['id' => $broken->course->id], '*', MUST_EXIST);
        $DB->delete_records('course', ['id' => $course->id]);
        $task = new settle_merged_progress();
        $task->set_custom_data(['pairs' => [
            [$sound->key, 0],
            [$broken->key, (int) $broken->student->id],
            [$sound->key, (int) $sound->student->id],
        ]]);
        $this->expectOutputRegex('/' . $broken->student->id . '/');
        try {
            $task->execute();
            $this->fail('the task reported success');
        } catch (\dml_missing_record_exception $e) {
            $this->assertEquals(100.0, $this->grade($sound));
        }
        $DB->import_record('course', $course);
        $task->execute();
        $this->assertEquals(100.0, $this->grade($broken), 'the run core repeats finishes the first');
    }

    /**
     * Two requests that both found no row: the second insert is refused, and its request goes on with the first's row,
     * inside a transaction too.
     *
     * @return void
     */
    public function test_a_create_that_loses_answers_with_the_row_that_won(): void {
        global $DB;
        $create = new \ReflectionMethod(\interactivevideo_util::class, 'create_completion');
        $winner = $create->invoke(null, 4242, 4243);
        $DB->set_field('interactivevideo_completion', 'xp', 7, ['id' => $winner->id]);

        $transaction = $DB->start_delegated_transaction();
        $loser = $create->invoke(null, 4242, 4243);
        $DB->set_field('interactivevideo_completion', 'lastviewed', 9, ['id' => $loser->id]);
        $transaction->allow_commit();

        $this->assertSame((int) $winner->id, (int) $loser->id);
        $this->assertEquals(7, $loser->xp, 'the stored row, not an empty one with its id');
        $rows = $DB->get_records('interactivevideo_completion', ['cmid' => 4242, 'userid' => 4243]);
        $this->assertCount(1, $rows);
        $this->assertEquals(9, reset($rows)->lastviewed, 'the transaction went on after the refusal');
    }
}
