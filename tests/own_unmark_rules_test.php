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
 * Tests for which of a learner's own un-marks of an interaction the server accepts.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once(__DIR__ . '/fixtures/ownslog_contenttype.php');
require_once(__DIR__ . '/fixtures/servergraded_contenttype.php');

/**
 * The browser's un-mark of a completed interaction follows the learner's own-clear rule.
 *
 * Each refusal is paired with a control on the same activity and the same learner that the server accepts,
 * so a refusal for an unrelated reason cannot pass for the rule.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_util::save_progress
 * @covers     \interactivevideo_util::record_graded_completion
 */
final class own_unmark_rules_test extends \advanced_testcase {
    /** @var array No deletion setting. */
    private const NEITHER = ['deletebeforecomplete' => 0, 'deleteaftercomplete' => 0];

    /** @var array Deletion offered while the activity is not complete. */
    private const BEFORE = ['deletebeforecomplete' => 1, 'deleteaftercomplete' => 0];

    /** @var array Deletion offered once the activity is complete. */
    private const AFTER = ['deletebeforecomplete' => 0, 'deleteaftercomplete' => 1];

    /**
     * An activity with manual activity completion, and a learner.
     *
     * Manual completion lets a test set the learner's activity state directly, and the saves leave it alone.
     *
     * @return array [instance, cm, student id]
     */
    private function setup_activity(): array {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $generator->enable_bundled_contenttypes();
        $enabled = array_filter(explode(',', (string) get_config('mod_interactivevideo', 'enablecontenttypes')));
        $enabled[] = 'ivtestfixture_ownslog';
        $enabled[] = 'ivtestfixture_graded';
        set_config('enablecontenttypes', implode(',', array_unique($enabled)), 'mod_interactivevideo');

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $generator->create_instance([
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        return [$instance, $cm, (int) $student->id];
    }

    /**
     * An interaction with automatic completion and the given deletion settings.
     *
     * @param \stdClass $instance The instance.
     * @param array $advanced The deletion settings, as base_form stores them.
     * @param array $overrides Other columns.
     * @return \stdClass The item.
     */
    private function create_item(\stdClass $instance, array $advanced, array $overrides = []): \stdClass {
        static $timestamp = 1;
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        return $generator->create_item($instance, $overrides + [
            'timestamp' => $timestamp++,
            'completiontracking' => 'complete',
            'advanced' => json_encode($advanced),
        ]);
    }

    /**
     * Save the learner's completion of an interaction as the player does, with a log row.
     *
     * @param \stdClass $instance The instance.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @param bool $markdone Mark done, or un-mark.
     * @return \stdClass The progress record.
     */
    private function save(\stdClass $instance, \stdClass $item, int $userid, bool $markdone): \stdClass {
        $detail = $markdone ? ['id' => (string) $item->id, 'xp' => 10, 'hasDetails' => true] : ['id' => (string) $item->id];
        return \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            '[]',
            json_encode($detail),
            $markdone,
            (string) $item->type,
            '"an answer"',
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
     * The learner's completion row, with the columns an un-mark rewrites.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The learner.
     * @return \stdClass
     */
    private function row(\stdClass $instance, int $userid): \stdClass {
        global $DB;
        return $DB->get_record(
            'interactivevideo_completion',
            ['cmid' => $instance->id, 'userid' => $userid],
            'id, completeditems, completiondetails, xp, completionpercentage, timecompleted',
            MUST_EXIST
        );
    }

    /**
     * Whether the interaction is among the learner's completed ones.
     *
     * @param \stdClass $instance The instance.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return bool
     */
    private function is_completed(\stdClass $instance, \stdClass $item, int $userid): bool {
        $items = json_decode((string) $this->row($instance, $userid)->completeditems);
        return in_array((string) $item->id, array_map('strval', (array) $items), true);
    }

    /**
     * The learner's log rows for an interaction.
     *
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return array
     */
    private function log_rows(\stdClass $item, int $userid): array {
        global $DB;
        return $DB->get_records('interactivevideo_log', ['annotationid' => $item->id, 'userid' => $userid], 'id');
    }

    /**
     * Assert that un-marking is refused with nopermission and changes neither the completion row nor the log.
     *
     * @param \stdClass $instance The instance.
     * @param \stdClass $item The interaction, among the learner's completed ones.
     * @param int $userid The learner.
     * @return void
     */
    private function assert_unmark_refused(\stdClass $instance, \stdClass $item, int $userid): void {
        global $DB;
        $this->assertTrue($this->is_completed($instance, $item, $userid), 'the interaction is not completed to begin with');
        $rowbefore = $this->row($instance, $userid);
        $logsbefore = $this->log_rows($item, $userid);
        $transactionbefore = $DB->is_transaction_started();
        try {
            $this->save($instance, $item, $userid, false);
            $this->fail('the un-mark was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermission', $e->errorcode);
            // The player shows this to the learner, so it is a sentence and not the key of a missing string.
            $this->assertStringContainsString(get_string('nopermission', 'mod_interactivevideo'), $e->getMessage());
        }
        $this->assertSame($transactionbefore, $DB->is_transaction_started(), 'a refusal left a transaction open or closed one');
        $this->assertEquals($rowbefore, $this->row($instance, $userid), 'a refused un-mark changed the completion row');
        $this->assertEquals($logsbefore, $this->log_rows($item, $userid), 'a refused un-mark changed the log');
    }

    /**
     * Assert that un-marking is accepted and takes the interaction off the completed ones.
     *
     * @param \stdClass $instance The instance.
     * @param \stdClass $item The interaction, among the learner's completed ones.
     * @param int $userid The learner.
     * @return void
     */
    private function assert_unmark_accepted(\stdClass $instance, \stdClass $item, int $userid): void {
        $this->assertTrue($this->is_completed($instance, $item, $userid), 'the interaction is not completed to begin with');
        $this->save($instance, $item, $userid, false);
        $this->assertFalse($this->is_completed($instance, $item, $userid), 'the un-mark was not saved');
    }

    /**
     * Mark the activity complete for the learner, and check it took.
     *
     * @param \stdClass $cm The course module.
     * @param int $userid The learner.
     * @return void
     */
    private function complete_activity(\stdClass $cm, int $userid): void {
        $completion = new \completion_info(get_course($cm->course));
        $completion->update_state($cm, COMPLETION_COMPLETE, $userid);
        $this->assertSame(COMPLETION_COMPLETE, (int) $completion->get_data($cm, false, $userid)->completionstate);
    }

    /**
     * Save an un-mark the way a crafted request can post it: the detail claims it carries details.
     *
     * @param \stdClass $instance The instance.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return \stdClass The progress record.
     */
    private function save_unmark_claiming_details(\stdClass $instance, \stdClass $item, int $userid): \stdClass {
        return \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            '[]',
            json_encode(['id' => (string) $item->id, 'hasDetails' => true]),
            false,
            (string) $item->type,
            '"an answer"',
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
     * A log row of the learner's for an interaction, with a file in each of the areas a log row owns.
     *
     * @param \stdClass $instance The instance.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return int The log row id.
     */
    private function add_log_row_with_files(\stdClass $instance, \stdClass $item, int $userid): int {
        global $DB;
        $logid = (int) $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $userid,
            'cmid' => $instance->id,
            'annotationid' => $item->id,
            'char1' => 'vote',
            'text1' => '{"option":"A"}',
            'timecreated' => 1000,
            'timemodified' => 1000,
        ]);
        $contextid = \context_module::instance(get_coursemodule_from_instance('interactivevideo', $instance->id)->id)->id;
        foreach (\interactivevideo_util::LOG_FILE_AREAS as $area) {
            get_file_storage()->create_file_from_string([
                'contextid' => $contextid,
                'component' => 'mod_interactivevideo',
                'filearea' => $area,
                'itemid' => $logid,
                'filepath' => '/',
                'filename' => 'answer.txt',
            ], 'an answer');
        }
        return $logid;
    }

    /**
     * How many of a log row's files are stored, one per area of LOG_FILE_AREAS when all are.
     *
     * @param \stdClass $instance The instance.
     * @param int $logid The log row id.
     * @return int
     */
    private function count_log_files(\stdClass $instance, int $logid): int {
        $contextid = \context_module::instance(get_coursemodule_from_instance('interactivevideo', $instance->id)->id)->id;
        $count = 0;
        foreach (\interactivevideo_util::LOG_FILE_AREAS as $area) {
            $count += count(get_file_storage()->get_area_files($contextid, 'mod_interactivevideo', $area, $logid, 'id', false));
        }
        return $count;
    }

    /**
     * Assert that the log row and all its files are still there.
     *
     * @param \stdClass $instance The instance.
     * @param int $logid The log row id.
     * @return void
     */
    private function assert_log_row_kept(\stdClass $instance, int $logid): void {
        global $DB;
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['id' => $logid]), 'the un-mark deleted the log row');
        $this->assertSame(
            count(\interactivevideo_util::LOG_FILE_AREAS),
            $this->count_log_files($instance, $logid),
            'the un-mark deleted the log row\'s files'
        );
    }

    /**
     * A completed interaction that offers no withdrawal keeps its completion; one that does gives it up.
     *
     * A re-save marking it done again is still accepted: the rule is about withdrawing a completion.
     */
    public function test_a_completed_interaction_offering_no_withdrawal_is_not_unmarked(): void {
        $this->resetAfterTest();
        [$instance, , $userid] = $this->setup_activity();
        $neither = $this->create_item($instance, self::NEITHER);
        $before = $this->create_item($instance, self::BEFORE);
        $this->save($instance, $neither, $userid, true);
        $this->save($instance, $before, $userid, true);
        $this->assertCount(1, $this->log_rows($neither, $userid));

        $this->assert_unmark_refused($instance, $neither, $userid);

        $this->save($instance, $neither, $userid, true);
        $this->assertTrue($this->is_completed($instance, $neither, $userid));

        // Control: the interaction that offers it, in the same state.
        $this->assert_unmark_accepted($instance, $before, $userid);
    }

    /**
     * Un-marking an interaction that is not among the completed ones is accepted and changes no completion.
     */
    public function test_an_unmark_of_an_interaction_that_is_not_completed_changes_nothing(): void {
        $this->resetAfterTest();
        [$instance, , $userid] = $this->setup_activity();
        $neither = $this->create_item($instance, self::NEITHER);
        $other = $this->create_item($instance, self::NEITHER);
        $this->save($instance, $other, $userid, true);

        $rowbefore = $this->row($instance, $userid);
        $this->save($instance, $neither, $userid, false);
        $rowafter = $this->row($instance, $userid);
        $this->assertSame($rowbefore->completeditems, $rowafter->completeditems);
        $this->assertEquals((float) $rowbefore->xp, (float) $rowafter->xp);

        // Control: the same interaction once completed is refused.
        $this->save($instance, $neither, $userid, true);
        $this->assert_unmark_refused($instance, $neither, $userid);
    }

    /**
     * An interaction tracked by hand is un-marked by hand, whatever its deletion settings and the activity's state.
     */
    public function test_a_manual_interaction_is_unmarked_whatever_its_settings(): void {
        $this->resetAfterTest();
        [$instance, $cm, $userid] = $this->setup_activity();
        $manual = $this->create_item($instance, self::NEITHER, ['completiontracking' => 'manual']);
        $automatic = $this->create_item($instance, self::NEITHER);
        $this->save($instance, $manual, $userid, true);
        $this->save($instance, $automatic, $userid, true);

        // Incomplete activity.
        $this->assert_unmark_accepted($instance, $manual, $userid);
        $this->assert_unmark_refused($instance, $automatic, $userid);

        // Complete activity.
        $this->save($instance, $manual, $userid, true);
        $this->complete_activity($cm, $userid);
        $this->assert_unmark_accepted($instance, $manual, $userid);
        $this->assert_unmark_refused($instance, $automatic, $userid);
    }

    /**
     * Before the activity is complete only deletebeforecomplete offers the un-mark.
     */
    public function test_before_completion_the_before_setting_decides(): void {
        $this->resetAfterTest();
        [$instance, , $userid] = $this->setup_activity();
        $after = $this->create_item($instance, self::AFTER);
        $before = $this->create_item($instance, self::BEFORE);
        $this->save($instance, $after, $userid, true);
        $this->save($instance, $before, $userid, true);

        $this->assert_unmark_refused($instance, $after, $userid);
        $this->assert_unmark_accepted($instance, $before, $userid);
    }

    /**
     * Once the activity is complete for the learner only deleteaftercomplete offers the un-mark.
     */
    public function test_after_completion_the_after_setting_decides(): void {
        $this->resetAfterTest();
        [$instance, $cm, $userid] = $this->setup_activity();
        $before = $this->create_item($instance, self::BEFORE);
        $after = $this->create_item($instance, ['deletebeforecomplete' => '0', 'deleteaftercomplete' => '1']);
        $this->save($instance, $before, $userid, true);
        $this->save($instance, $after, $userid, true);
        $this->complete_activity($cm, $userid);

        $this->assert_unmark_refused($instance, $before, $userid);
        $this->assert_unmark_accepted($instance, $after, $userid);
    }

    /**
     * A type that owns its log rows follows the deletion settings, and its un-mark leaves those rows alone.
     */
    public function test_an_owned_log_type_follows_the_settings(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, , $userid] = $this->setup_activity();
        $neither = $this->create_item($instance, self::NEITHER, ['type' => 'testownslog']);
        $before = $this->create_item($instance, self::BEFORE, ['type' => 'testownslog']);
        $this->save($instance, $neither, $userid, true);
        $this->save($instance, $before, $userid, true);
        $vote = $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $userid,
            'cmid' => $instance->id,
            'annotationid' => $before->id,
            'char1' => 'vote',
            'text1' => '{"option":"A"}',
            'timecreated' => 1000,
            'timemodified' => 1000,
        ]);

        $this->assert_unmark_refused($instance, $neither, $userid);

        // Not refused as the own clear refuses this type: its settings offer the un-mark.
        $this->assert_unmark_accepted($instance, $before, $userid);
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['id' => $vote]));
    }

    /**
     * A server-graded type is refused from the browser before the rule; its grader withdraws it without the rule.
     */
    public function test_a_server_graded_type_is_refused_first_and_its_grader_is_not_ruled(): void {
        $this->resetAfterTest();
        [$instance, , $userid] = $this->setup_activity();
        $graded = $this->create_item($instance, self::NEITHER, ['type' => 'testgraded']);
        $plain = $this->create_item($instance, self::NEITHER);
        \interactivevideo_util::record_graded_completion((int) $instance->id, $userid, (int) $graded->id, ['xp' => 10], '');
        $this->save($instance, $plain, $userid, true);
        $this->assertTrue($this->is_completed($instance, $graded, $userid));

        try {
            $this->save($instance, $graded, $userid, false);
            $this->fail('the browser un-marked a server-graded interaction');
        } catch (\moodle_exception $e) {
            $this->assertSame('servergradeditem', $e->errorcode);
        }
        $this->assertTrue($this->is_completed($instance, $graded, $userid));

        // The grader's withdrawal, with no deletion setting on an incomplete activity.
        \interactivevideo_util::record_graded_completion((int) $instance->id, $userid, (int) $graded->id, [], '', false);
        $this->assertFalse($this->is_completed($instance, $graded, $userid));

        // Control: the browser's un-mark of a plain interaction in that state is refused by the rule.
        $this->assert_unmark_refused($instance, $plain, $userid);
    }

    /**
     * An un-mark of an interaction that is not completed deletes no log row or file, whatever its detail claims.
     */
    public function test_an_unmark_of_an_uncompleted_interaction_keeps_its_log_row_and_files(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, $cm, $userid] = $this->setup_activity();
        $item = $this->create_item($instance, self::NEITHER);
        $other = $this->create_item($instance, self::NEITHER);
        $this->save($instance, $other, $userid, true);
        $logid = $this->add_log_row_with_files($instance, $item, $userid);
        $this->assertFalse($this->is_completed($instance, $item, $userid));

        $this->save_unmark_claiming_details($instance, $item, $userid);
        $this->assert_log_row_kept($instance, $logid);

        // Control: a clear of the same interaction deletes the row and its files, so this fixture can lose them.
        $record = $this->row($instance, $userid);
        $context = \context_module::instance($cm->id);
        \interactivevideo_util::delete_completion_data((int) $record->id, (int) $item->id, $userid, $context->id);
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['id' => $logid]));
        $this->assertSame(0, $this->count_log_files($instance, $logid));
    }

    /**
     * An accepted un-mark of a completed interaction withdraws the completion and keeps the log row and files.
     */
    public function test_an_accepted_unmark_of_a_completed_interaction_keeps_its_log_row_and_files(): void {
        $this->resetAfterTest();
        [$instance, , $userid] = $this->setup_activity();
        $before = $this->create_item($instance, self::BEFORE);
        $this->save($instance, $before, $userid, true);
        $logid = (int) array_key_first($this->log_rows($before, $userid));
        $this->assertGreaterThan(0, $logid, 'marking the interaction wrote no log row, so this test proves nothing');
        $contextid = \context_module::instance(get_coursemodule_from_instance('interactivevideo', $instance->id)->id)->id;
        foreach (\interactivevideo_util::LOG_FILE_AREAS as $area) {
            get_file_storage()->create_file_from_string([
                'contextid' => $contextid,
                'component' => 'mod_interactivevideo',
                'filearea' => $area,
                'itemid' => $logid,
                'filepath' => '/',
                'filename' => 'answer.txt',
            ], 'an answer');
        }
        $this->assertTrue($this->is_completed($instance, $before, $userid));

        $this->save_unmark_claiming_details($instance, $before, $userid);
        $this->assertFalse($this->is_completed($instance, $before, $userid), 'the un-mark did not withdraw the completion');
        $this->assert_log_row_kept($instance, $logid);
    }

    /**
     * A type that owns its log rows keeps them through an accepted un-mark that claims details.
     */
    public function test_an_unmark_of_an_owned_log_type_keeps_its_rows(): void {
        $this->resetAfterTest();
        [$instance, , $userid] = $this->setup_activity();
        $before = $this->create_item($instance, self::BEFORE, ['type' => 'testownslog']);
        $this->save($instance, $before, $userid, true);
        $logid = $this->add_log_row_with_files($instance, $before, $userid);
        $this->assertTrue($this->is_completed($instance, $before, $userid));

        $this->save_unmark_claiming_details($instance, $before, $userid);
        $this->assertFalse($this->is_completed($instance, $before, $userid), 'the un-mark did not withdraw the completion');
        $this->assert_log_row_kept($instance, $logid);
    }

    /**
     * The player takes the activity's state from a save before it draws the delete control from it.
     *
     * Reads the source: the module is AMD, and the order of the two statements decides whether the player offers a
     * withdrawal this class's rules refuse. A save that did not update the state answers none, which must not read as
     * incomplete.
     *
     * @return void
     */
    public function test_the_player_draws_the_controls_from_the_saved_state(): void {
        $source = file_get_contents(__DIR__ . '/../amd/src/type/base.js');
        $source = preg_replace('~^\s*//.*$~m', '', $source);
        $start = strpos($source, 'JSON.parse(res).overallcomplete');
        $this->assertNotFalse($start, 'the save no longer reads the activity state');
        $state = strpos($source, 'this.options.isCompleted = ', $start);
        $draw = strpos($source, 'renderAnnotationItems(annotations, this.start, this.totaltime);', $start);
        $this->assertNotFalse($state);
        $this->assertNotFalse($draw, 'the controls are drawn before the state is read');
        $this->assertLessThan($draw, $state);
        $this->assertStringContainsString('completion !== undefined', substr($source, $start, $state - $start));
    }

    /**
     * The player hands a refused list of logs to no content type.
     *
     * Reads the source, for the same reason. Core answers a refusal with status 200 and an error object, which a
     * content type would otherwise walk as if its members were logs.
     *
     * @return void
     */
    public function test_the_player_does_not_read_a_refusal_as_logs(): void {
        $source = file_get_contents(__DIR__ . '/../amd/src/type/base.js');
        $start = strpos($source, "action: 'get_logs_by_userids'");
        $this->assertNotFalse($start);
        $body = substr($source, $start, strpos($source, 'resolve(logs);', $start) - $start);
        $this->assertStringContainsString('if (isRefusal(logs)) {', $body);
    }
}
