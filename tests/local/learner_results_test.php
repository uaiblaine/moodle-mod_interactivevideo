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

use mod_interactivevideo\completion_reconciler;
use mod_interactivevideo\tests\fixtures\contended_lock_factory;
use mod_interactivevideo\tests\fixtures\interleaving_observer;
use mod_interactivevideo\tests\fixtures\tracking_lock_factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/recording_lock_factory.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/tracking_lock_factory.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/contended_lock_factory.php');
require_once($CFG->dirroot . '/mod/interactivevideo/tests/fixtures/interleaving_observer.php');

/**
 * What follows a learner's progress (grade, outcomes, activity completion) is written from the progress as stored.
 *
 * The other request of each case runs inside an event of the first, so both share one connection: what the locks of
 * two processes do is the lock factory's business, and that the lock is held while a grade is written is asserted here.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(learner_results::class)]
#[CoversMethod(\interactivevideo_util::class, 'save_progress')]
#[CoversMethod(\interactivevideo_util::class, 'delete_progress_by_id')]
#[CoversMethod(\interactivevideo_util::class, 'delete_progress_by_ids')]
#[CoversMethod(\interactivevideo_util::class, 'delete_completion_data')]
#[CoversMethod(\interactivevideo_util::class, 'override_completion_xp')]
#[CoversMethod(outcome_mapping::class, 'rate_all')]
#[CoversMethod(outcome_source::class, 'current_progress')]
final class learner_results_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private $course;

    /** @var \stdClass The activity, graded out of 100. */
    private $iv;

    /** @var \stdClass An interaction worth 10 XP. */
    private $a;

    /** @var \stdClass Another. */
    private $b;

    /** @var \stdClass The learner. */
    private $student;

    /** @var int The outcome grade item. */
    private $outcomeitemid;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enableoutcomes', 1);
        interleaving_observer::$run = null;
        interleaving_observer::$held = [];
        tracking_lock_factory::$held = [];
        contended_lock_factory::$busy = [];
        contended_lock_factory::$holders = [];
        contended_lock_factory::reset();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['enablecompletion' => 1]);
        $ivgenerator = $generator->get_plugin_generator('mod_interactivevideo');
        $this->iv = $ivgenerator->create_instance(
            ['course' => $this->course->id, 'grade' => 100, 'completionpercentage' => 100],
            ['completion' => COMPLETION_TRACKING_AUTOMATIC]
        );
        $scale = $generator->create_scale(['scale' => 'Low,Mid,High', 'courseid' => $this->course->id]);
        $outcome = $generator->create_grade_outcome([
            'courseid' => $this->course->id,
            'shortname' => 'o1',
            'fullname' => 'Outcome 1',
            'scaleid' => $scale->id,
        ]);
        $this->outcomeitemid = (int) $generator->create_grade_item([
            'courseid' => $this->course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'interactivevideo',
            'iteminstance' => $this->iv->id,
            'itemnumber' => 1000,
            'itemname' => $outcome->fullname,
            'outcomeid' => $outcome->id,
        ])->id;
        $mapping = json_encode(['outcomes' => [$outcome->id => ['mode' => 'score', 'thresholds' => [0, 51, 86]]]]);
        $this->a = $ivgenerator->create_item($this->iv, ['xp' => 10, 'completiontracking' => 'complete', 'advanced' => $mapping]);
        $this->b = $ivgenerator->create_item($this->iv, ['xp' => 10, 'completiontracking' => 'complete', 'advanced' => $mapping]);
        $this->student = $generator->create_and_enrol($this->course, 'student');
    }

    protected function tearDown(): void {
        global $CFG;
        unset($CFG->lock_factory);
        interleaving_observer::$run = null;
        contended_lock_factory::$busy = [];
        contended_lock_factory::$holders = [];
        parent::tearDown();
    }

    /**
     * Save an interaction as the learner, or give it up: the first is worth its 10 XP, the second 4 of 10.
     *
     * @param \stdClass $item The interaction.
     * @param bool $markdone Completed, or withdrawn.
     * @return \stdClass The answer.
     */
    private function save(\stdClass $item, bool $markdone = true): \stdClass {
        $xp = $item->id == $this->a->id ? 10 : 4;
        $detail = ['id' => $item->id, 'hasDetails' => true, 'xp' => $xp, 'percent' => $xp / 10];
        return \interactivevideo_util::save_progress(
            $this->iv->id,
            $this->student->id,
            '[]',
            json_encode($detail),
            $markdone,
            'richtext',
            'x',
            0,
            0,
            0,
            0,
            0,
            true,
            0
        );
    }

    /**
     * The learner's completion row id.
     *
     * @return int
     */
    private function rowid(): int {
        global $DB;
        $conditions = ['cmid' => $this->iv->id, 'userid' => $this->student->id];
        return (int) $DB->get_field('interactivevideo_completion', 'id', $conditions, MUST_EXIST);
    }

    /**
     * The final grade stored for the learner.
     *
     * @param int|null $itemid The grade item, or null for the activity's own.
     * @return float|null
     */
    private function grade(?int $itemid = null): ?float {
        global $DB;
        $itemid ??= (int) $DB->get_field('grade_items', 'id', [
            'itemmodule' => 'interactivevideo',
            'iteminstance' => $this->iv->id,
            'itemnumber' => 0,
        ], MUST_EXIST);
        $final = $DB->get_field('grade_grades', 'finalgrade', ['itemid' => $itemid, 'userid' => $this->student->id]);
        return $final === false || $final === null ? null : (float) $final;
    }

    /**
     * Core's stored completion state of the activity for the learner.
     *
     * @return int
     */
    private function corestate(): int {
        global $DB;
        $conditions = ['coursemoduleid' => $this->iv->cmid, 'userid' => $this->student->id];
        return (int) $DB->get_field('course_modules_completion', 'completionstate', $conditions);
    }

    /**
     * Two learners who completed the first interaction, ours the second in every table, and both grades blank.
     *
     * A pass over the activity then has something to write for both, the classmate first.
     *
     * @return void
     */
    private function two_learners_without_grades(): void {
        global $DB;
        $student = $this->student;
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->save($this->a);
        $this->student = $student;
        $this->save($this->a);
        $DB->execute('UPDATE {grade_grades} SET rawgrade = NULL, finalgrade = NULL');
    }

    /**
     * Run something in the middle of the next request, after it released the completion lock.
     *
     * @param callable $run The other request.
     * @param string $event The event the first request raises then.
     * @return void
     */
    private function meanwhile(callable $run, string $event = '\mod_interactivevideo\event\progress_updated'): void {
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => $event,
            'callback' => '\\' . interleaving_observer::class . '::observe',
        ]]);
        interleaving_observer::$run = $run;
    }

    /**
     * A teacher's act on the learner's row.
     *
     * @param string $act override, clear, delete or deletemany.
     * @return void
     */
    private function teacher(string $act): void {
        $rowid = $this->rowid();
        $contextid = \context_module::instance($this->iv->cmid)->id;
        $userid = (int) $this->student->id;
        switch ($act) {
            case 'override':
                $answer = \interactivevideo_util::override_completion_xp($rowid, $this->a->id, $userid, $contextid, 2);
                $this->assertObjectNotHasProperty('error', json_decode($answer));
                break;
            case 'clear':
                \interactivevideo_util::delete_completion_data($rowid, $this->a->id, $userid, $contextid);
                break;
            case 'delete':
                \interactivevideo_util::delete_progress_by_id($contextid, $rowid, $this->course->id, $this->iv->cmid);
                break;
            case 'deletemany':
                \interactivevideo_util::delete_progress_by_ids($contextid, [$rowid], $this->course->id, $this->iv->cmid);
                break;
        }
    }

    public function test_two_saves_that_overlap_leave_the_grade_of_both(): void {
        $this->meanwhile(fn() => $this->save($this->b));
        $answer = $this->save($this->a);

        $this->assertNull(interleaving_observer::$run, 'the control: the second save ran inside the first');
        $this->assertSame(70.0, $this->grade());
        $this->assertSame(2.0, $this->grade($this->outcomeitemid));
        $this->assertEquals(70, $answer->grade, 'the player is told the grade that was stored');
        $this->assertSame(COMPLETION_COMPLETE, $this->corestate());
    }

    public function test_an_unmark_takes_the_completion_away(): void {
        global $DB;
        // Only an interaction the learner marks by hand can be given up.
        $DB->set_field('interactivevideo_items', 'completiontracking', 'manual', ['id' => $this->b->id]);
        \cache::make('mod_interactivevideo', 'iv_items_by_cmid')->purge();
        $this->save($this->a);
        $this->save($this->b);
        $this->assertSame(COMPLETION_COMPLETE, $this->corestate(), 'the control: the activity was complete');

        $this->save($this->b, false);

        $this->assertSame(50.0, $this->grade());
        $this->assertSame(COMPLETION_INCOMPLETE, $this->corestate());
    }

    /**
     * What a teacher's act leaves when it lands in the middle of the learner's save of a second interaction.
     *
     * @return array act, grade, outcome level, core's completion state.
     */
    public static function teacher_acts(): array {
        return [
            'an override to 2 XP of 10' => ['override', 30.0, 1.0, COMPLETION_COMPLETE],
            'one interaction cleared' => ['clear', 20.0, 1.0, COMPLETION_INCOMPLETE],
            'the progress deleted' => ['delete', null, null, COMPLETION_INCOMPLETE],
            'the progress deleted in bulk' => ['deletemany', null, null, COMPLETION_INCOMPLETE],
        ];
    }

    /**
     * The teacher's act decides the grade when a save it overtook finishes after it.
     *
     * @param string $act The act.
     * @param float|null $grade The grade that stays.
     * @param float|null $level The outcome level that stays.
     * @param int $state Core's completion state.
     */
    #[DataProvider('teacher_acts')]
    public function test_a_save_does_not_put_back_what_a_teacher_changed(
        string $act,
        ?float $grade,
        ?float $level,
        int $state
    ): void {
        $this->save($this->a);
        $this->assertSame(50.0, $this->grade(), 'the control: the learner had a grade');

        $this->meanwhile(fn() => $this->teacher($act));
        $this->save($this->b);

        $this->assertNull(interleaving_observer::$run, 'the control: the act ran inside the save');
        $this->assertSame($grade, $this->grade());
        $this->assertSame($level, $this->grade($this->outcomeitemid));
        $this->assertSame($state, $this->corestate());
    }

    /**
     * Every door that writes a learner's grade or outcomes.
     *
     * @return array
     */
    public static function doors(): array {
        return [
            'save' => ['save'],
            'override' => ['override'],
            'clear' => ['clear'],
            'delete' => ['delete'],
            'deletemany' => ['deletemany'],
            'reconciler' => ['reconciler'],
            'rate_all' => ['rate_all'],
        ];
    }

    /**
     * Each door writes under the learner's results lock, and never under the completion lock.
     *
     * @param string $door The door.
     */
    #[DataProvider('doors')]
    public function test_every_door_writes_under_the_results_lock(string $door): void {
        global $CFG, $DB;
        if ($door !== 'save') {
            $this->save($this->a);
            $this->save($this->b);
        }
        if ($door === 'reconciler') {
            $DB->delete_records('course_modules_completion', ['coursemoduleid' => $this->iv->cmid]);
        }
        if (in_array($door, ['reconciler', 'rate_all'], true)) {
            // The passes find something to write: the learner's grades are gone.
            $DB->delete_records('grade_grades', ['userid' => $this->student->id]);
        }
        $CFG->lock_factory = '\\' . tracking_lock_factory::class;
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => '\core\event\user_graded',
            'callback' => '\\' . interleaving_observer::class . '::note_locks',
        ]]);
        // The saves above were graded too, before the locks were tracked.
        interleaving_observer::$held = [];

        match ($door) {
            'save' => $this->save($this->a),
            'reconciler' => completion_reconciler::reconcile(['updatecompletionstate' => true, 'state' => true]),
            'rate_all' => outcome_mapping::rate_all('interactivevideo', (int) $this->iv->id),
            default => $this->teacher($door),
        };

        $this->assertNotEmpty(interleaving_observer::$held, 'the control: something was graded');
        $key = learner_results::lock_key('interactivevideo', (int) $this->iv->id, (int) $this->student->id);
        foreach (interleaving_observer::$held as $held) {
            $this->assertContains($key, $held);
            $this->assertNotContains("completion_{$this->iv->id}_{$this->student->id}", $held);
        }
        $this->assertSame([], tracking_lock_factory::$held, 'every lock was released');
    }

    public function test_a_busy_results_lock_delays_a_save_and_loses_nothing(): void {
        global $CFG;
        $key = learner_results::lock_key('interactivevideo', (int) $this->iv->id, (int) $this->student->id);
        contended_lock_factory::$busy = [$key];
        $CFG->lock_factory = '\\' . contended_lock_factory::class;

        $this->meanwhile(fn() => $this->save($this->b));
        $this->save($this->a);

        $this->assertSame(
            [\interactivevideo_util::SAVE_LOCK_TIMEOUT, \interactivevideo_util::SAVE_LOCK_TIMEOUT],
            contended_lock_factory::timeouts_for($key),
            'the control: both saves asked for the lock, with the wait of a learner'
        );
        $this->assertSame(70.0, $this->grade());
        $this->assertSame(COMPLETION_COMPLETE, $this->corestate());
    }

    public function test_the_progress_is_read_after_the_wait_for_the_lock(): void {
        global $CFG;
        $key = learner_results::lock_key('interactivevideo', (int) $this->iv->id, (int) $this->student->id);
        contended_lock_factory::$holders = [$key => fn() => $this->save($this->b)];
        $CFG->lock_factory = '\\' . contended_lock_factory::class;

        $this->save($this->a);

        $this->assertSame([], contended_lock_factory::$holders, 'the control: the other save ran during the wait');
        $this->assertSame(70.0, $this->grade());
        $this->assertSame(2.0, $this->grade($this->outcomeitemid));
    }

    public function test_the_lock_is_released_when_the_work_throws(): void {
        global $CFG;
        $CFG->lock_factory = '\\' . tracking_lock_factory::class;
        try {
            learner_results::serialise('interactivevideo', 1, 2, function () {
                throw new \coding_exception('the work failed');
            });
            $this->fail('the failure was swallowed');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('the work failed', $e->getMessage());
        }
        $this->assertSame([], tracking_lock_factory::$held);
    }

    public function test_a_whole_activity_update_does_not_put_back_a_grade_a_save_replaced(): void {
        global $DB;
        // The classmate's grade is written first, and the save lands then: after the grades were read.
        $this->two_learners_without_grades();

        $this->meanwhile(fn() => $this->save($this->b), '\core\event\user_graded');
        interactivevideo_update_grades($DB->get_record('interactivevideo', ['id' => $this->iv->id], '*', MUST_EXIST));

        $this->assertNull(interleaving_observer::$run, 'the control: the save ran inside the update');
        $this->assertSame(70.0, $this->grade());
    }

    public function test_a_whole_activity_rating_reads_each_learner_again(): void {
        $this->two_learners_without_grades();

        $this->meanwhile(fn() => $this->save($this->b), '\core\event\user_graded');
        outcome_mapping::rate_all('interactivevideo', (int) $this->iv->id);

        $this->assertNull(interleaving_observer::$run, 'the control: the save ran inside the pass');
        // The first interaction alone, which the pass had read, rates High (3).
        $this->assertSame(2.0, $this->grade($this->outcomeitemid));
    }

    /**
     * No code of the plugin writes a learner's grade, or rates one, past the results lock.
     *
     * A new writer goes through learner_results::derive(), or is added here with the reason it need not.
     */
    public function test_the_writers_of_a_grade_are_the_ones_known(): void {
        global $CFG;
        $root = $CFG->dirroot . '/mod/interactivevideo';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() !== 'php' || preg_match('~(^|/)(tests|lang|docs)/~', $path)) {
                continue;
            }
            $code = '';
            foreach (\PhpToken::tokenize(file_get_contents($file->getPathname())) as $token) {
                $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text;
            }
            $names = 'grade_update|update_raw_grade|update_grade_from_xp|rate_user|clear_user|write_ratings';
            $writers = '/(?<!function )(?<![\w])(' . $names . ')\s*\(/';
            if ($count = preg_match_all($writers, $code, $matches)) {
                $found[$path] = array_count_values($matches[1]);
            }
        }
        ksort($found);
        $this->assertSame([
            // The rescale reads and writes each grade under the lock.
            'classes/local/grade_sync.php' => ['update_raw_grade' => 1],
            // Rate_user() and clear_user() are the helpers; rate_all() and clear_unlinked() write under the lock.
            'classes/local/learner_results.php' => ['update_grade_from_xp' => 1, 'rate_user' => 1],
            'classes/local/outcome_mapping.php' => ['write_ratings' => 3, 'rate_user' => 1],
            // The grade item, its deletion and the whole activity's grades, which are checked again after the write.
            'lib.php' => ['grade_update' => 2],
            // The body of update_grade_from_xp().
            'locallib.php' => ['grade_update' => 1],
        ], $found);
    }

    /**
     * A batch that stops at a learner who is mid-save has finished with the ones before them.
     */
    public function test_a_batch_deletion_that_stops_finishes_the_learners_it_deleted(): void {
        global $CFG, $DB;
        $waiting = $this->student;
        $this->save($this->a);
        $waitingrow = $this->rowid();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->save($this->a);
        $this->save($this->b);
        $row = $this->rowid();
        $this->assertSame(70.0, $this->grade(), 'control: graded');
        $this->assertSame(COMPLETION_COMPLETE, $this->corestate(), 'control: complete');
        contended_lock_factory::$busy = ["completion_{$this->iv->id}_{$waiting->id}"];
        $CFG->lock_factory = '\\' . contended_lock_factory::class;
        $contextid = \context_module::instance($this->iv->cmid)->id;
        $delete = fn() => \interactivevideo_util::delete_progress_by_ids(
            $contextid,
            [$row, $waitingrow],
            $this->course->id,
            $this->iv->cmid
        );

        $sink = $this->redirectEvents();
        try {
            $delete();
            $this->fail('the row of a learner who is mid-save was deleted');
        } catch (\moodle_exception $e) {
            $this->assertSame('locktimeout', $e->errorcode);
        }
        $deleted = array_values(array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof \mod_interactivevideo\event\progress_deleted
        ));
        $sink->close();

        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['id' => $row]));
        $this->assertNull($this->grade());
        $this->assertNull($this->grade($this->outcomeitemid));
        $this->assertSame(COMPLETION_INCOMPLETE, $this->corestate());
        $this->assertSame([$row], array_map(fn($event) => (int) $event->objectid, $deleted));
        $this->assertSame((int) $this->student->id, (int) $deleted[0]->relateduserid);
        $this->student = $waiting;
        $this->assertTrue($DB->record_exists('interactivevideo_completion', ['id' => $waitingrow]));
        $this->assertSame(50.0, $this->grade(), 'the learner the batch did not reach keeps the grade');

        // The same batch sent again finds its activity by the row that is left.
        [$record, $cm, $context] = \interactivevideo_util::resolve_completion_batch_context([$row, $waitingrow]);
        $this->assertSame($waitingrow, (int) $record->id);
        $this->assertSame([(int) $this->iv->cmid, (int) $contextid], [(int) $cm->id, (int) $context->id]);
        // And refuses one that names no row at all.
        $this->expectException(\dml_missing_record_exception::class);
        \interactivevideo_util::resolve_completion_batch_context([$row]);
    }

    /**
     * The bulk action resolves its activity by the rule tested above.
     */
    public function test_the_bulk_deletion_resolves_the_batch(): void {
        global $CFG;
        $ajax = file_get_contents($CFG->dirroot . '/mod/interactivevideo/ajax.php');
        $start = strpos($ajax, "case 'delete_progress_by_ids':");
        $body = substr($ajax, $start, strpos($ajax, "case '", $start + 5) - $start);
        $this->assertStringContainsString('interactivevideo_util::resolve_completion_batch_context($ids)', $body);
        // The helper raises the event of each learner, so the action raising it too would log each deletion twice.
        $this->assertStringNotContainsString('progress_deleted', $body);
    }

    /**
     * A mapping a teacher changes during a pass counts for every learner the pass has still to rate.
     */
    public function test_a_mapping_changed_during_a_pass_is_the_one_that_counts(): void {
        global $DB;
        $this->two_learners_without_grades();
        // The item already rates High (3) for its 10 of 10 XP; from now on nothing does.
        $mapping = str_replace('[0,51,86]', '[0,101,102]', $this->a->advanced, $count);
        $this->assertSame(1, $count);

        $this->meanwhile(function () use ($mapping, $DB) {
            $DB->set_field('interactivevideo_items', 'advanced', $mapping, ['id' => $this->a->id]);
            \interactivevideo_util::invalidate_items_cache($this->iv->id);
        }, '\core\event\user_graded');
        outcome_mapping::rate_all('interactivevideo', (int) $this->iv->id);

        $this->assertNull(interleaving_observer::$run, 'the control: the change landed inside the pass');
        $this->assertSame(1.0, $this->grade($this->outcomeitemid));
        $levels = $DB->get_fieldset('grade_grades', 'finalgrade', ['itemid' => $this->outcomeitemid]);
        $this->assertContains(3.0, array_map('floatval', $levels), 'the control: the learner rated before the change');
    }
}
