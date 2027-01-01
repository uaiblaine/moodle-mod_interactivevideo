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
 * Tests for which of a learner's own interaction clears the server accepts.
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

/**
 * A learner's own clear follows the rules the player applies before it shows the delete control.
 *
 * Each refusal is paired with a control on the same activity and the same learner that the server accepts,
 * so a refusal for an unrelated reason cannot pass for the rule.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_util::require_own_clear_allowed
 */
final class own_clear_rules_test extends \advanced_testcase {
    /**
     * An activity with manual activity completion, and a learner.
     *
     * Manual completion lets a test set the learner's activity state directly.
     *
     * @return array [instance, cm, context, student]
     */
    private function setup_activity(): array {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $generator->enable_bundled_contenttypes();
        $enabled = array_filter(explode(',', (string) get_config('mod_interactivevideo', 'enablecontenttypes')));
        $enabled[] = 'ivtestfixture_ownslog';
        set_config('enablecontenttypes', implode(',', array_unique($enabled)), 'mod_interactivevideo');

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $instance = $generator->create_instance([
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        return [$instance, $cm, \context_module::instance($cm->id), $student];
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
     * Store a completed interaction on the learner's row.
     *
     * @param \stdClass $instance The instance.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return int The completion row id.
     */
    private function seed_completion(\stdClass $instance, \stdClass $item, int $userid): int {
        global $DB;
        $row = $DB->get_record('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $userid]);
        $items = $row ? json_decode($row->completeditems) : [];
        $details = $row ? json_decode($row->completiondetails) : [];
        $items[] = (string) $item->id;
        $details[] = json_encode(['id' => (string) $item->id, 'xp' => 10, 'timecompleted' => 1000]);
        $fields = [
            'completeditems' => json_encode($items),
            'completiondetails' => json_encode($details),
            'xp' => 10 * count($items),
        ];
        if ($row) {
            $DB->update_record('interactivevideo_completion', (object) (['id' => $row->id] + $fields));
            return (int) $row->id;
        }
        return (int) $DB->insert_record('interactivevideo_completion', (object) ($fields + [
            'cmid' => $instance->id,
            'userid' => $userid,
            'timecreated' => time(),
            'timecompleted' => 0,
            'completionpercentage' => 0,
        ]));
    }

    /**
     * Clear as ajax.php's delete_own_completion_data does, as the current user.
     *
     * @param int $completionid The completion row id.
     * @param \stdClass $item The interaction.
     * @param \context $context The module context.
     * @return void
     */
    private function clear_own(int $completionid, \stdClass $item, \context $context): void {
        global $USER;
        [$record, $cm] = \interactivevideo_util::resolve_completion_context($completionid);
        \interactivevideo_util::require_user_access($record->userid, $context, 'mod/interactivevideo:editreport');
        $resolved = \interactivevideo_util::require_own_clearable_item((int) $item->id, (int) $record->cmid);
        \interactivevideo_util::require_own_clear_allowed($resolved, $cm, (int) $record->userid);
        \interactivevideo_util::delete_completion_data($completionid, (int) $item->id, $USER->id, $context->id);
    }

    /**
     * Whether the interaction is still among the learner's completed ones.
     *
     * @param int $completionid The completion row id.
     * @param \stdClass $item The interaction.
     * @return bool
     */
    private function still_completed(int $completionid, \stdClass $item): bool {
        global $DB;
        $items = json_decode((string) $DB->get_field('interactivevideo_completion', 'completeditems', ['id' => $completionid]));
        return in_array((string) $item->id, array_map('strval', (array) $items), true);
    }

    /**
     * Assert that clearing is refused with the given error and leaves the completion in place.
     *
     * @param int $completionid The completion row id.
     * @param \stdClass $item The interaction.
     * @param \context $context The module context.
     * @param string $errorcode The expected error code.
     * @return void
     */
    private function assert_clear_refused(int $completionid, \stdClass $item, \context $context, string $errorcode): void {
        try {
            $this->clear_own($completionid, $item, $context);
            $this->fail('the clear was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
            // The player shows this to the learner, so it is a sentence and not the key of a missing string.
            $this->assertStringContainsString(get_string($errorcode, 'mod_interactivevideo'), $e->getMessage());
        }
        $this->assertTrue($this->still_completed($completionid, $item), 'a refused clear removed the completion');
    }

    /**
     * A type that owns its log rows is never cleared by its learner, even with both settings on.
     */
    public function test_an_owned_log_type_is_refused_whatever_its_settings(): void {
        $this->resetAfterTest();
        [$instance, , $context, $student] = $this->setup_activity();
        $both = ['deletebeforecomplete' => 1, 'deleteaftercomplete' => 1];
        $owned = $this->create_item($instance, $both, ['type' => 'testownslog']);
        $plain = $this->create_item($instance, $both);
        $this->seed_completion($instance, $owned, (int) $student->id);
        $completionid = $this->seed_completion($instance, $plain, (int) $student->id);
        $this->setUser($student);

        $this->assert_clear_refused($completionid, $owned, $context, 'ownedlogitem');

        // Control: the plain item with the same settings clears.
        $this->clear_own($completionid, $plain, $context);
        $this->assertFalse($this->still_completed($completionid, $plain));
    }

    /**
     * Before the activity is complete only deletebeforecomplete offers the clear.
     */
    public function test_before_completion_the_before_setting_decides(): void {
        $this->resetAfterTest();
        [$instance, , $context, $student] = $this->setup_activity();
        $afteronly = $this->create_item($instance, ['deletebeforecomplete' => 0, 'deleteaftercomplete' => 1]);
        $beforeonly = $this->create_item($instance, ['deletebeforecomplete' => '1', 'deleteaftercomplete' => '0']);
        $this->seed_completion($instance, $afteronly, (int) $student->id);
        $completionid = $this->seed_completion($instance, $beforeonly, (int) $student->id);
        $this->setUser($student);

        $this->assert_clear_refused($completionid, $afteronly, $context, 'nopermission');

        $this->clear_own($completionid, $beforeonly, $context);
        $this->assertFalse($this->still_completed($completionid, $beforeonly));
    }

    /**
     * Once the activity is complete for the learner only deleteaftercomplete offers the clear.
     */
    public function test_after_completion_the_after_setting_decides(): void {
        $this->resetAfterTest();
        [$instance, $cm, $context, $student] = $this->setup_activity();
        $beforeonly = $this->create_item($instance, ['deletebeforecomplete' => 1, 'deleteaftercomplete' => 0]);
        $afteronly = $this->create_item($instance, ['deletebeforecomplete' => 0, 'deleteaftercomplete' => 1]);
        $this->seed_completion($instance, $beforeonly, (int) $student->id);
        $completionid = $this->seed_completion($instance, $afteronly, (int) $student->id);
        $completion = new \completion_info(get_course($cm->course));
        $completion->update_state($cm, COMPLETION_COMPLETE, (int) $student->id);
        $this->assertSame(COMPLETION_COMPLETE, (int) $completion->get_data($cm, false, (int) $student->id)->completionstate);
        $this->setUser($student);

        $this->assert_clear_refused($completionid, $beforeonly, $context, 'nopermission');

        $this->clear_own($completionid, $afteronly, $context);
        $this->assertFalse($this->still_completed($completionid, $afteronly));
    }

    /**
     * An interaction without automatic completion offers no clear, whatever its settings.
     */
    public function test_an_interaction_without_automatic_completion_is_refused(): void {
        $this->resetAfterTest();
        [$instance, , $context, $student] = $this->setup_activity();
        $both = ['deletebeforecomplete' => 1, 'deleteaftercomplete' => 1];
        $manual = $this->create_item($instance, $both, ['completiontracking' => 'manual']);
        $automatic = $this->create_item($instance, $both);
        $this->seed_completion($instance, $manual, (int) $student->id);
        $completionid = $this->seed_completion($instance, $automatic, (int) $student->id);
        $this->setUser($student);

        $this->assert_clear_refused($completionid, $manual, $context, 'nopermission');

        $this->clear_own($completionid, $automatic, $context);
        $this->assertFalse($this->still_completed($completionid, $automatic));
    }

    /**
     * ajax.php's own-clear action applies the rule after resolving the item, for the row's owner.
     */
    public function test_the_own_clear_action_applies_the_rule(): void {
        $source = file_get_contents(__DIR__ . '/../ajax.php');
        $start = strpos($source, "case 'delete_own_completion_data':");
        $this->assertNotFalse($start);
        $end = strpos($source, 'break;', $start);
        $body = substr($source, $start, $end - $start);

        $resolve = strpos($body, 'interactivevideo_util::require_own_clearable_item(');
        $rule = strpos($body, 'interactivevideo_util::require_own_clear_allowed($item, $cm, (int) $rec->userid)');
        $delete = strpos($body, 'interactivevideo_util::delete_completion_data(');
        $this->assertNotFalse($resolve, 'the item is no longer resolved against the completion row');
        $this->assertNotFalse($rule, 'the own-clear rule is no longer applied');
        $this->assertNotFalse($delete);
        $this->assertGreaterThan($resolve, $rule);
        $this->assertLessThan($delete, $rule, 'the rule runs after the clear');
    }

    /**
     * Save the learner's completion of an interaction as the player does, with a log row.
     *
     * @param \stdClass $instance The instance.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @param bool $markdone Mark done, or un-mark as the player's deleteProgress() does first.
     * @return \stdClass The progress record.
     */
    private function player_save(\stdClass $instance, \stdClass $item, int $userid, bool $markdone): \stdClass {
        $detail = $markdone ? ['id' => (string) $item->id, 'xp' => 10, 'hasDetails' => true] : ['id' => (string) $item->id];
        return \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            '[]',
            json_encode($detail),
            $markdone,
            'richtext',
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
     * The player's clear of an after-only interaction is accepted after its own un-mark made the activity incomplete.
     *
     * deleteProgress() posts the un-mark through save_progress() and then the clear. With a threshold of 100 the
     * un-mark takes the activity back to incomplete, so by the time the clear arrives the before-completion
     * setting would decide, which this interaction does not set. The interaction is no longer among the completed
     * ones, so deleteaftercomplete still offers the clear, and the log row the un-mark left is removed.
     */
    public function test_the_players_clear_after_its_own_unmark_is_accepted(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance([
            'course' => $course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionpercentage' => 100,
        ]);
        $cm = get_fast_modinfo($course->id)->get_cm(
            get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST)->id
        );
        $context = \context_module::instance($cm->id);
        $afteronly = $this->create_item($instance, ['deletebeforecomplete' => 0, 'deleteaftercomplete' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $userid = (int) $student->id;
        $this->setUser($student);
        $completion = new \completion_info(get_course($course->id));

        $record = $this->player_save($instance, $afteronly, $userid, true);
        $this->assertSame(COMPLETION_COMPLETE, (int) $completion->get_data($cm, false, $userid)->completionstate);
        $logs = ['userid' => $userid, 'cmid' => $instance->id, 'annotationid' => $afteronly->id];
        $this->assertTrue($DB->record_exists('interactivevideo_log', $logs));

        $this->player_save($instance, $afteronly, $userid, false);
        $this->assertSame(
            COMPLETION_INCOMPLETE,
            (int) $completion->get_data($cm, false, $userid)->completionstate,
            'the un-mark did not take the activity back to incomplete, so this test proves nothing'
        );
        $this->assertTrue($DB->record_exists('interactivevideo_log', $logs), 'the un-mark already removed the log row');

        $this->clear_own((int) $record->id, $afteronly, $context);
        $this->assertFalse($DB->record_exists('interactivevideo_log', $logs), 'the clear left the log row behind');
    }

    /**
     * A learner answers, clears and answers again with a lower score: the second score is the one that counts.
     *
     * Before the clear a lower answer keeps the higher score, which is the control: the clear is what let it go.
     */
    public function test_an_answer_after_a_clear_counts_afresh(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, , $context, $student] = $this->setup_activity();
        $item = $this->create_item($instance, ['deletebeforecomplete' => 1, 'deleteaftercomplete' => 1]);
        $userid = (int) $student->id;
        $this->setUser($student);
        $answer = function (int $xp, bool $done = true) use ($instance, $item, $userid) {
            $detail = ['id' => (string) $item->id, 'xp' => $xp, 'hasDetails' => true, 'timecompleted' => time() * 1000];
            return \interactivevideo_util::save_progress(
                (int) $instance->id,
                $userid,
                '[]',
                json_encode($detail),
                $done,
                'richtext',
                'x'
            );
        };
        $logs = ['userid' => $userid, 'cmid' => $instance->id, 'annotationid' => $item->id];

        $completionid = (int) $answer(10)->id;
        $this->assertEquals(10, (float) $answer(4)->xp, 'control: without a clear the higher score stays');

        $answer(0, false);
        $this->clear_own($completionid, $item, $context);
        $this->assertEquals(0, (float) $DB->get_field('interactivevideo_completion', 'xp', ['id' => $completionid]));
        $this->assertFalse($DB->record_exists('interactivevideo_log', $logs));

        $record = $answer(4);
        $this->assertSame($completionid, (int) $record->id);
        $this->assertEquals(4, (float) $record->xp, 'the cleared score came back');
        $this->assertTrue($this->still_completed($completionid, $item));
        $this->assertSame(1, $DB->count_records('interactivevideo_log', $logs));
    }

    /**
     * Of an incomplete activity, an after-only interaction is refused while it counts and accepted once it does not.
     *
     * Accepted also for an interaction the learner never completed: there is no completion of it to withdraw, so
     * the clear changes no XP, grade or activity state.
     */
    public function test_an_after_only_interaction_of_an_incomplete_activity_is_cleared_only_when_it_no_longer_counts(): void {
        $this->resetAfterTest();
        [$instance, , $context, $student] = $this->setup_activity();
        $after = ['deletebeforecomplete' => 0, 'deleteaftercomplete' => 1];
        $counted = $this->create_item($instance, $after);
        $nevercompleted = $this->create_item($instance, $after);
        $neither = $this->create_item($instance, ['deletebeforecomplete' => 0, 'deleteaftercomplete' => 0]);
        $completionid = $this->seed_completion($instance, $counted, (int) $student->id);
        $this->setUser($student);

        // Still among the completed ones of an activity that is not complete: refused.
        $this->assert_clear_refused($completionid, $counted, $context, 'nopermission');

        // Never completed by this learner: accepted, and nothing of a completion is there to change.
        $rowbefore = $this->get_row($completionid);
        $this->clear_own($completionid, $nevercompleted, $context);
        $rowafter = $this->get_row($completionid);
        $this->assertSame($rowbefore->completeditems, $rowafter->completeditems);
        $this->assertEquals((float) $rowbefore->xp, (float) $rowafter->xp);

        // An interaction that sets neither is refused in this state too.
        try {
            $this->clear_own($completionid, $neither, $context);
            $this->fail('an interaction offering no clear was cleared');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermission', $e->errorcode);
        }
    }

    /**
     * The player says an interaction's data was deleted only when the server deleted it.
     *
     * The script does not run here. ajax.php answers a refusal with HTTP status 200, so the un-mark's answer and the
     * clear's body are what tell a refusal from a deletion.
     *
     * @return void
     */
    public function test_the_player_reports_a_refused_clear_as_refused(): void {
        $source = file_get_contents(__DIR__ . '/../amd/src/type/base.js');
        $start = strpos($source, 'async deleteProgress(');
        $this->assertNotFalse($start);
        $body = substr($source, $start, strpos($source, "\n    }\n", $start) - $start);

        $unmark = strpos($body, "{}, false) === false");
        $clear = strpos($body, "'delete_own_completion_data'");
        $read = strpos($body, 'getAjaxErrorMessage(');
        $success = strpos($body, "'completiondatadeleted'");
        $this->assertNotFalse($unmark, 'a refused un-mark goes on to the clear');
        $this->assertNotFalse($clear);
        $this->assertNotFalse($success);
        $this->assertLessThan($clear, $unmark);
        $this->assertNotFalse($read, 'the answer of the clear is not read');
        $this->assertGreaterThan($clear, $read);
        $this->assertLessThan($success, $read, 'the success is said before the answer is read');

        $start = strpos($source, 'async toggleCompletion(');
        $body = substr($source, $start, strpos($source, 'getAjaxErrorMessage(res) {', $start) - $start);
        $this->assertSame(2, substr_count($body, 'resolve(false)'), 'a refused or failed save must answer false');
    }

    /**
     * The learner's completion row.
     *
     * @param int $completionid The row id.
     * @return \stdClass
     */
    private function get_row(int $completionid): \stdClass {
        global $DB;
        return $DB->get_record('interactivevideo_completion', ['id' => $completionid], '*', MUST_EXIST);
    }
}
