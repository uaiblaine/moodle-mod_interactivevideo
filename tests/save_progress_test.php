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
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Tests for save_progress() and the completion reconciler.
 *
 * Every fixture is a real interactivevideo activity with real interactivevideo_items rows: the
 * saver now refuses any interaction id that is not a gradable interaction of the activity being
 * written to, so synthetic instance ids cannot exercise it.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine <anderson@blaine.com.br>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_util::save_progress
 * @covers     \interactivevideo_util::get_progress
 * @covers     \interactivevideo_util::get_completion_lock
 * @covers     \interactivevideo_util::read_from_primary
 * @covers     \interactivevideo_util::get_or_create_completion
 * @covers     \interactivevideo_util::get_completion_items
 * @covers     \interactivevideo_util::calculate_completion_percentage
 * @covers     \interactivevideo_util::set_userprogress_cache
 * @covers     \interactivevideo_util::invalidate_userprogress_cache
 * @covers     \interactivevideo_util::write_owned_completion_fields
 * @covers     \interactivevideo_util::save_log
 * @covers     \interactivevideo_util::delete_user_data_for_instance
 * @covers     \interactivevideo_util::reconcile_completion_from_log
 * @covers     \interactivevideo_util::resolve_target_userid
 * @covers     \interactivevideo_util::validate_module_instance
 * @covers     \mod_interactivevideo\completion_reconciler
 * @covers     \mod_interactivevideo\task\reconcile_completion
 * @covers     \mod_interactivevideo\event\progress_updated
 */
final class save_progress_test extends \advanced_testcase {
    /**
     * Create a real interactivevideo activity with its course module.
     *
     * This mirrors what testing_module_generator does (precreate the course module, insert the
     * instance, point the course module at it) without going through mod_form/add_instance. The
     * module generator in tests/generator/lib.php does go through add_instance and therefore
     * creates a grade item; setup_activity() below uses it for exactly that reason. Fixtures built
     * here have no grade item, so nothing asserting on the gradebook may use them.
     *
     * @param array $overrides Field values to override on the {interactivevideo} record.
     * @param \stdClass|null $course Course to add the activity to. A new one is created when null.
     * @return \stdClass The instance record, plus cmid and courseid.
     */
    private function create_video(array $overrides = [], ?\stdClass $course = null): \stdClass {
        global $DB;
        /* A fresh site's enablecontenttypes holds no bundled type, and since 2.0 the reachability
           rule drops interactions whose type is not enabled, so enable them the way upstream's own
           generator does or every richtext fixture is unreachable. */
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->enable_bundled_contenttypes();

        $course = $course ?? $this->getDataGenerator()->create_course();
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST);

        $cmid = $DB->insert_record('course_modules', (object) [
            'course' => $course->id,
            'module' => $moduleid,
            'instance' => 0,
            'section' => 0,
            'idnumber' => '',
            'added' => time(),
            'visible' => 1,
            'completion' => 0,
        ]);
        course_add_cm_to_section($course->id, $cmid, 0, null, 'interactivevideo');

        $instance = (object) array_merge([
            'course' => $course->id,
            'name' => 'Interactive video',
            'timecreated' => time(),
            'timemodified' => time(),
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'source' => 'url',
            'videourl' => 'https://example.com/video.mp4',
            'type' => 'html5video',
            'video' => '',
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'starttime' => 0,
            'endtime' => 0,
            'completionpercentage' => 0,
            'grade' => 0,
            'displayoptions' => '{}',
        ], $overrides);
        $instance->id = $DB->insert_record('interactivevideo', $instance);

        $DB->set_field('course_modules', 'instance', $instance->id, ['id' => $cmid]);
        \context_module::instance($cmid);
        rebuild_course_cache($course->id, true);

        $instance->cmid = $cmid;
        $instance->courseid = $course->id;
        return $instance;
    }

    /**
     * Insert an interaction belonging to an activity.
     *
     * annotationid is the interactivevideo INSTANCE id, not course_modules.id.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param float $timestamp Position in the video, in seconds.
     * @param int $xp The configured worth of the interaction.
     * @param string $type The interaction type.
     * @param int $hascompletion 1 when the interaction counts towards completion.
     * @param string $title The interaction title (skip segments store their end time here).
     * @param string $completiontracking How the interaction is tracked: manual, view or completepass.
     * @return int The new interactivevideo_items id.
     */
    private function create_item(
        \stdClass $video,
        $timestamp,
        $xp,
        $type = 'richtext',
        $hascompletion = 1,
        $title = 'Interaction',
        $completiontracking = 'manual'
    ): int {
        global $DB;

        return (int) $DB->insert_record('interactivevideo_items', (object) [
            'timecreated' => time(),
            'timemodified' => time(),
            'courseid' => $video->courseid,
            'cmid' => $video->cmid,
            'annotationid' => $video->id,
            'timestamp' => $timestamp,
            'title' => $title,
            'content' => '',
            'xp' => $xp,
            'displayoptions' => 'popup',
            'type' => $type,
            'hascompletion' => $hascompletion,
            'completiontracking' => $completiontracking,
            'contextid' => \context_module::instance($video->cmid)->id,
        ]);
    }

    /**
     * Toggle one interaction through save_progress().
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param int $userid The learner.
     * @param int $itemid The interaction being toggled.
     * @param bool $markdone True to mark done, false to mark undone.
     * @param array $detailoverrides Extra keys merged into the completiondetails payload (e.g. xp).
     * @param array $clientsnapshot The client's completeditems snapshot, which the server ignores.
     * @param int $clientpercentage The client's percentage, which the server ignores.
     * @param int $clientxp The client's total xp, which the server ignores.
     * @param int $clientcompleted The client's completion flag, used only without a threshold.
     * @return \stdClass The record returned by save_progress().
     */
    private function save_item(
        \stdClass $video,
        $userid,
        $itemid,
        $markdone = true,
        array $detailoverrides = [],
        array $clientsnapshot = [],
        $clientpercentage = 0,
        $clientxp = 0,
        $clientcompleted = 0
    ): \stdClass {
        $detail = array_merge(['id' => $itemid, 'hasDetails' => true], $detailoverrides);

        return \interactivevideo_util::save_progress(
            $video->id,
            $userid,
            json_encode(array_map('strval', $clientsnapshot)),
            json_encode($detail),
            $markdone,
            'richtext',
            'log detail text',
            $clientcompleted,
            $clientpercentage,
            0,
            0,
            $clientxp,
            true,
            0
        );
    }

    /**
     * Assert that save_progress() refuses a completiondetails payload.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param int $userid The learner.
     * @param string $rawdetails The raw completiondetails string sent by the client.
     * @param string $message Explanation shown when the payload is wrongly accepted.
     * @return void
     */
    private function assert_save_rejected(\stdClass $video, $userid, $rawdetails, $message): void {
        try {
            \interactivevideo_util::save_progress(
                $video->id,
                $userid,
                json_encode([]),
                $rawdetails,
                true,
                'richtext',
                '',
                0,
                0,
                0,
                0,
                0,
                false,
                0
            );
        } catch (\Throwable $e) {
            $this->assertInstanceOf(\invalid_parameter_exception::class, $e, $message);
            return;
        }
        $this->fail($message);
    }

    /**
     * Fetch the stored completion record of a learner in an activity.
     *
     * @param \stdClass $video The activity as returned by create_video().
     * @param int $userid The learner.
     * @return \stdClass The completion record.
     */
    private function get_completion(\stdClass $video, $userid): \stdClass {
        global $DB;
        return $DB->get_record('interactivevideo_completion', ['cmid' => $video->id, 'userid' => $userid], '*', MUST_EXIST);
    }

    /**
     * The stored completeditems as a sorted list of ints.
     *
     * @param \stdClass $record A completion record.
     * @return array
     */
    private function completed_ids(\stdClass $record): array {
        $items = array_map('intval', (array) json_decode($record->completeditems));
        sort($items);
        return $items;
    }

    /**
     * The stored completiondetails, decoded and keyed by interaction id.
     *
     * @param \stdClass $record A completion record.
     * @return array Map of interaction id => decoded detail object.
     */
    private function decode_details(\stdClass $record): array {
        $decoded = [];
        foreach ((array) json_decode($record->completiondetails) as $entry) {
            $detail = json_decode($entry);
            if (isset($detail->id)) {
                $decoded[(int) $detail->id] = $detail;
            }
        }
        return $decoded;
    }

    /**
     * A second save_progress() with a stale completeditems snapshot must not drop the item
     * persisted by the first call (the historic race that orphaned log rows).
     *
     * @return void
     */
    public function test_stale_snapshot_does_not_drop_items(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 5);
        $two = $this->create_item($video, 20, 7);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->save_item($video, $user->id, $one, true, ['xp' => 5], [$one]);
        // Second interaction marked done, with a STALE snapshot that omits the first one.
        $this->save_item($video, $user->id, $two, true, ['xp' => 7], [$two]);

        $record = $this->get_completion($video, $user->id);
        $this->assertEquals([$one, $two], $this->completed_ids($record));

        // No orphan logs: every logged annotation id must be present in completeditems.
        $logged = $DB->get_fieldset_select(
            'interactivevideo_log',
            'DISTINCT annotationid',
            'cmid = :cmid AND userid = :userid',
            ['cmid' => $video->id, 'userid' => $user->id]
        );
        $logged = array_map('intval', $logged);
        sort($logged);
        $this->assertEquals([$one, $two], $logged);
    }

    /**
     * Mark-undone must remove the item from completeditems and keep its log row: only a clear deletes it.
     *
     * @return void
     */
    public function test_mark_undone_removes_item_and_keeps_log(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->save_item($video, $user->id, $one, true, ['xp' => 5]);
        $this->assertTrue($DB->record_exists('interactivevideo_log', [
            'cmid' => $video->id,
            'userid' => $user->id,
            'annotationid' => $one,
        ]));

        $this->save_item($video, $user->id, $one, false);

        $record = $this->get_completion($video, $user->id);
        $this->assertSame([], $this->completed_ids($record));
        $this->assertSame([], $this->decode_details($record));
        $this->assertEquals(0, (int) $record->xp);
        $this->assertEquals(0, (int) $record->completionpercentage);
        $this->assertTrue($DB->record_exists('interactivevideo_log', [
            'cmid' => $video->id,
            'userid' => $user->id,
            'annotationid' => $one,
        ]));
    }

    /**
     * save_progress() must create the completion record when none exists yet.
     *
     * @return void
     */
    public function test_creates_missing_completion(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->assertFalse($DB->record_exists('interactivevideo_completion', [
            'cmid' => $video->id,
            'userid' => $user->id,
        ]));

        $this->save_item($video, $user->id, $one, true, ['xp' => 5]);

        $record = $this->get_completion($video, $user->id);
        $this->assertEquals([$one], $this->completed_ids($record));
        $this->assertEquals(1, $DB->count_records('interactivevideo_completion', [
            'cmid' => $video->id,
            'userid' => $user->id,
        ]));
    }

    /**
     * xp and completionpercentage are derived server-side from the merged state; the client's
     * xp and percentage parameters are ignored entirely.
     *
     * @return void
     */
    public function test_xp_and_percentage_are_server_authoritative(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 5);
        $two = $this->create_item($video, 20, 7);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        // Client claims 99% and 999 xp on the very first interaction.
        $this->save_item($video, $user->id, $one, true, ['xp' => 5], [], 99, 999);
        $record = $this->get_completion($video, $user->id);
        $this->assertEquals(5, (int) $record->xp);
        $this->assertEquals(50, (int) $record->completionpercentage);

        // Client now under-reports at 3%, still with a bogus xp total.
        $this->save_item($video, $user->id, $two, true, ['xp' => 7], [], 3, 999);
        $record = $this->get_completion($video, $user->id);
        $this->assertEquals(12, (int) $record->xp);
        $this->assertEquals(100, (int) $record->completionpercentage);
    }

    /**
     * An interaction id that is not a gradable interaction of this activity must be refused.
     *
     * @return void
     */
    public function test_forged_interaction_id_is_rejected(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $real = $this->create_item($video, 10, 5);
        $nongradable = $this->create_item($video, 15, 5, 'richtext', 0);
        $othervideo = $this->create_video();
        $foreign = $this->create_item($othervideo, 10, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->assert_save_rejected(
            $video,
            $user->id,
            json_encode(['id' => $real + 100000, 'hasDetails' => true]),
            'An interaction id that does not exist must be refused'
        );
        $this->assert_save_rejected(
            $video,
            $user->id,
            json_encode(['id' => $nongradable, 'hasDetails' => true]),
            'An interaction that does not count towards completion must be refused'
        );
        $this->assert_save_rejected(
            $video,
            $user->id,
            json_encode(['id' => $foreign, 'hasDetails' => true]),
            'An interaction belonging to another activity must be refused'
        );

        // Nothing was written by the rejected calls, and the genuine id still works.
        $this->save_item($video, $user->id, $real, true, ['xp' => 5]);
        $this->assertEquals([$real], $this->completed_ids($this->get_completion($video, $user->id)));
    }

    /**
     * The xp the client attaches to an interaction is clamped to what the interaction is worth.
     *
     * The two interactions are tracked differently on purpose. A manual one is set to its
     * configured worth outright, so it can only demonstrate the ceiling; only a scored one accepts
     * a claim below its maximum, which is what makes the floor at zero observable.
     *
     * @return void
     */
    public function test_item_xp_is_clamped_to_configured_maximum(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 5);
        $two = $this->create_item($video, 20, 7, 'richtext', 1, 'Interaction', 'completepass');
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->save_item($video, $user->id, $one, true, ['xp' => 500]);
        $record = $this->get_completion($video, $user->id);
        $details = $this->decode_details($record);
        $this->assertEquals(5.0, (float) $details[$one]->xp);
        $this->assertEquals(5, (int) $record->xp);

        // A negative claim is floored at zero rather than subtracting from the total.
        $this->save_item($video, $user->id, $two, true, ['xp' => -10]);
        $record = $this->get_completion($video, $user->id);
        $details = $this->decode_details($record);
        $this->assertEquals(0.0, (float) $details[$two]->xp);
        $this->assertEquals(5, (int) $record->xp);
    }

    /**
     * A completiondetails payload that is not an object with a numeric id must be refused.
     *
     * @return void
     */
    public function test_malformed_completiondetails_is_rejected(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $this->create_item($video, 10, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $payloads = [
            'not json at all',
            '',
            'null',
            '123',
            '"a string"',
            '[]',
            '[{"id":1}]',
            '{"hasDetails":true}',
            '{"id":null,"hasDetails":true}',
            '{"id":"abc","hasDetails":true}',
        ];
        foreach ($payloads as $payload) {
            $this->assert_save_rejected(
                $video,
                $user->id,
                $payload,
                'Malformed completiondetails must be refused: ' . $payload
            );
        }

        $this->assertFalse($DB->record_exists('interactivevideo_completion', [
            'cmid' => $video->id,
            'userid' => $user->id,
        ]));
    }

    /**
     * The percentage denominator must only count interactions inside the trimmed window, so a
     * trimmed video can still reach 100%. This is the regression that pinned trimmed videos below
     * the completion threshold forever.
     *
     * @return void
     */
    public function test_percentage_denominator_honours_trimmed_video(): void {
        $this->resetAfterTest();

        $video = $this->create_video(['starttime' => 10, 'endtime' => 60, 'completionpercentage' => 100]);
        $inwindowone = $this->create_item($video, 20, 10);
        $inwindowtwo = $this->create_item($video, 40, 10);
        $beforestart = $this->create_item($video, 5, 10);
        $afterend = $this->create_item($video, 120, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $counted = array_map('intval', array_keys(\interactivevideo_util::get_completion_items($video->id)));
        sort($counted);
        $this->assertEquals([$inwindowone, $inwindowtwo], $counted);

        $this->save_item($video, $user->id, $inwindowone, true, ['xp' => 10]);
        $record = $this->get_completion($video, $user->id);
        $this->assertEquals(50, (int) $record->completionpercentage);
        $this->assertEquals(0, (int) $record->timecompleted);

        // The two in-window interactions alone are enough to reach 100%.
        $this->save_item($video, $user->id, $inwindowtwo, true, ['xp' => 10]);
        $record = $this->get_completion($video, $user->id);
        $this->assertEquals(100, (int) $record->completionpercentage);
        $this->assertGreaterThan(0, (int) $record->timecompleted);

        // Interactions outside the played window are not gradable, so they cannot be toggled.
        $this->assert_save_rejected(
            $video,
            $user->id,
            json_encode(['id' => $beforestart, 'hasDetails' => true]),
            'An interaction before the trimmed start must be refused'
        );
        $this->assert_save_rejected(
            $video,
            $user->id,
            json_encode(['id' => $afterend, 'hasDetails' => true]),
            'An interaction after the trimmed end must be refused'
        );
    }

    /**
     * A mark-done whose details carry no xp (reconciler-created or legacy rows) must not reduce
     * the stored xp.
     *
     * @return void
     */
    public function test_stored_xp_is_not_reduced_by_details_without_xp(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video(['grade' => 100]);
        $one = $this->create_item($video, 10, 10);
        $two = $this->create_item($video, 20, 6);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        // A legacy row: the xp is recorded on the completion, but not on the per-interaction detail.
        $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $video->id,
            'userid' => $user->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'xp' => 10,
            'completeditems' => json_encode([(string) $one]),
            'completionpercentage' => 50,
            'completiondetails' => json_encode([json_encode(['id' => $one, 'hasDetails' => true])]),
        ]);

        // Marking a second interaction done must not wipe what the first one was worth.
        $this->save_item($video, $user->id, $two, true);

        $record = $this->get_completion($video, $user->id);
        $this->assertEquals(10, (int) $record->xp);
        $this->assertEquals(100, (int) $record->completionpercentage);

        // The gradebook path recomputes from the details, which carry no xp for the first
        // interaction; it must honour the same floor or a core-triggered update lowers the grade.
        global $CFG;
        require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
        $instance = $DB->get_record('interactivevideo', ['id' => $video->id], '*', MUST_EXIST);
        $grades = interactivevideo_get_user_grades($instance, $user->id);
        $this->assertEqualsWithDelta(62.5, (float) $grades[$user->id]->rawgrade, 0.001, '10 of 16 xp');
    }

    /**
     * timecompleted is derived from the activity's own threshold, not the client's flag, and the
     * original instant survives later saves.
     *
     * @return void
     */
    public function test_timecompleted_is_derived_from_threshold(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video(['completionpercentage' => 100]);
        $one = $this->create_item($video, 10, 5);
        $two = $this->create_item($video, 20, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        // The client claims the activity is complete while only half the interactions are done.
        $this->save_item($video, $user->id, $one, true, ['xp' => 5], [], 100, 0, 1);
        $record = $this->get_completion($video, $user->id);
        $this->assertEquals(50, (int) $record->completionpercentage);
        $this->assertEquals(0, (int) $record->timecompleted);

        $this->save_item($video, $user->id, $two, true, ['xp' => 5]);
        $record = $this->get_completion($video, $user->id);
        $this->assertGreaterThan(0, (int) $record->timecompleted);

        // Pin the completion instant to a known past value; a later save must preserve it.
        $DB->set_field('interactivevideo_completion', 'timecompleted', 1234567, ['id' => $record->id]);
        $this->save_item($video, $user->id, $two, true, ['xp' => 5]);
        $record = $this->get_completion($video, $user->id);
        $this->assertEquals(1234567, (int) $record->timecompleted);
    }

    /**
     * get_or_create_completion() returns the existing row, or creates exactly one.
     *
     * @return void
     */
    public function test_get_or_create_completion(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $user = $this->getDataGenerator()->create_user();

        $created = \interactivevideo_util::get_or_create_completion($video->id, $user->id);
        $this->assertNotEmpty($created->id);
        $this->assertEquals(1, $DB->count_records('interactivevideo_completion', [
            'cmid' => $video->id,
            'userid' => $user->id,
        ]));

        $again = \interactivevideo_util::get_or_create_completion($video->id, $user->id);
        $this->assertEquals($created->id, $again->id);
        $this->assertEquals(1, $DB->count_records('interactivevideo_completion', [
            'cmid' => $video->id,
            'userid' => $user->id,
        ]));
    }

    /**
     * The reconciler re-adds items that survive in the log but went missing from the completion,
     * and running it again changes nothing.
     *
     * @return void
     */
    public function test_reconciler_readds_missing_items(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 5);
        $two = $this->create_item($video, 20, 7);
        $user = $this->getDataGenerator()->create_user();

        // The completion only knows about the first interaction ...
        $completion = (object) [
            'cmid' => $video->id,
            'userid' => $user->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'xp' => 5,
            'completeditems' => json_encode([(string) $one]),
            'completionpercentage' => 50,
            'completiondetails' => json_encode([json_encode(['id' => $one, 'hasDetails' => true, 'xp' => 5])]),
        ];
        $completion->id = $DB->insert_record('interactivevideo_completion', $completion);

        // ... but the log also carries the second (an orphan from the historic race).
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id,
            'cmid' => $video->id,
            'annotationid' => $two,
            'completionid' => $completion->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false, null, false, false, true);
        $this->assertEquals(1, $summary['scanned']);
        $this->assertEquals(1, $summary['changed']);
        $this->assertEquals(1, $summary['addeditems']);
        $this->assertEquals(0, $summary['created']);

        $record = $DB->get_record('interactivevideo_completion', ['id' => $completion->id], '*', MUST_EXIST);
        $this->assertEquals([$one, $two], $this->completed_ids($record));
        $this->assertEquals(100, (int) $record->completionpercentage);
        $this->assertEquals(12, (int) $record->xp);

        // Running again is a no-op.
        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false, null, false, false, true);
        $this->assertEquals(0, $summary['changed']);
        $this->assertEquals(0, $summary['addeditems']);
    }

    /**
     * The reconciler merges duplicate completion rows for the same (cmid, userid).
     *
     * @return void
     */
    public function test_reconciler_merges_duplicate_completions(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 5);
        $two = $this->create_item($video, 20, 7);
        $user = $this->getDataGenerator()->create_user();

        $rowone = (object) [
            'cmid' => $video->id,
            'userid' => $user->id,
            'timecreated' => 1000,
            'timecompleted' => 1500,
            'xp' => 5,
            'completeditems' => json_encode([(string) $one]),
            'completionpercentage' => 50,
            'completiondetails' => json_encode([json_encode(['id' => $one, 'hasDetails' => true, 'xp' => 5])]),
        ];
        $rowone->id = $DB->insert_record('interactivevideo_completion', $rowone);

        $rowtwo = (object) [
            'cmid' => $video->id,
            'userid' => $user->id,
            'timecreated' => 2000,
            'timecompleted' => 2500,
            'xp' => 7,
            'completeditems' => json_encode([(string) $two]),
            'completionpercentage' => 50,
            'completiondetails' => json_encode([json_encode(['id' => $two, 'hasDetails' => true, 'xp' => 7])]),
        ];
        $rowtwo->id = $DB->insert_record('interactivevideo_completion', $rowtwo);

        // A log pointing at the row that is about to disappear must be repointed.
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id,
            'cmid' => $video->id,
            'annotationid' => $two,
            'completionid' => $rowtwo->id,
            'timecreated' => 2400,
            'timemodified' => 2400,
        ]);

        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false);
        $this->assertEquals(1, $summary['deduped']);

        $rows = $DB->get_records('interactivevideo_completion', ['cmid' => $video->id, 'userid' => $user->id]);
        $this->assertCount(1, $rows);
        $keep = reset($rows);
        $this->assertEquals($rowone->id, $keep->id);
        $this->assertEquals([$one, $two], $this->completed_ids($keep));
        // The earliest completion instant, the unioned xp and the recomputed percentage survive.
        $this->assertEquals(1500, (int) $keep->timecompleted);
        $this->assertEquals(12, (int) $keep->xp);
        $this->assertEquals(100, (int) $keep->completionpercentage);

        $logcompletionid = $DB->get_field('interactivevideo_log', 'completionid', [
            'cmid' => $video->id,
            'userid' => $user->id,
            'annotationid' => $two,
        ]);
        $this->assertEquals($keep->id, (int) $logcompletionid);
    }

    /**
     * Details created by the reconciler carry the interaction's configured xp, so the next
     * save_progress() adds to that total instead of zeroing it.
     *
     * @return void
     */
    public function test_reconciler_details_carry_xp(): void {
        global $DB;
        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 10);
        $two = $this->create_item($video, 20, 6);
        $user = $this->getDataGenerator()->create_user();

        // Only a log row survives; there is no completion record at all.
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id,
            'cmid' => $video->id,
            'annotationid' => $one,
            'completionid' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false, null, false, false, true);
        $this->assertEquals(1, $summary['created']);

        $record = $this->get_completion($video, $user->id);
        $details = $this->decode_details($record);
        $this->assertTrue(property_exists($details[$one], 'xp'));
        $this->assertEquals(10.0, (float) $details[$one]->xp);
        $this->assertEquals(10, (int) $record->xp);

        // The repaired interaction keeps its worth when the learner completes the next one.
        $this->setUser($user);
        $this->save_item($video, $user->id, $two, true, ['xp' => 6]);
        $record = $this->get_completion($video, $user->id);
        $this->assertEquals(16, (int) $record->xp);
    }

    /**
     * The reconciler's pair scan must keep activities separate for the same learner.
     *
     * @return void
     */
    public function test_reconciler_multi_activity_recordset_isolation(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $videoone = $this->create_video([], $course);
        $videotwo = $this->create_video([], $course);
        $itemone = $this->create_item($videoone, 10, 5);
        $itemtwo = $this->create_item($videotwo, 10, 5);
        $user = $this->getDataGenerator()->create_user();

        foreach ([[$videoone, $itemone], [$videotwo, $itemtwo]] as [$video, $item]) {
            $DB->insert_record('interactivevideo_log', (object) [
                'userid' => $user->id,
                'cmid' => $video->id,
                'annotationid' => $item,
                'completionid' => 0,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }

        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false, null, false, false, true);
        $this->assertEquals(2, $summary['scanned']);
        $this->assertEquals(2, $summary['created']);

        $first = $this->get_completion($videoone, $user->id);
        $this->assertEquals([$itemone], $this->completed_ids($first));
        $this->assertEquals(100, (int) $first->completionpercentage);

        $second = $this->get_completion($videotwo, $user->id);
        $this->assertEquals([$itemtwo], $this->completed_ids($second));
        $this->assertEquals(100, (int) $second->completionpercentage);
    }

    /**
     * get_progress() populates the user progress cache.
     *
     * @return void
     */
    public function test_get_progress_populates_cache(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $this->create_item($video, 10, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $cache = \interactivevideo_util::get_userprogress_cache();
        $cachekey = "{$video->id}_{$user->id}";
        $this->assertFalse($cache->get($cachekey));

        $record = \interactivevideo_util::get_progress($video->id, $user->id);
        $this->assertNotEmpty($record);

        $cached = $cache->get($cachekey);
        $this->assertNotFalse($cached);
        $this->assertEquals($record->id, $cached->id);
        $this->assertEquals($video->id, (int) $cached->cmid);
        $this->assertEquals($user->id, (int) $cached->userid);
    }

    /**
     * save_progress() refreshes the cached record.
     *
     * @return void
     */
    public function test_save_progress_updates_cache(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->save_item($video, $user->id, $one, true, ['xp' => 10]);

        $cache = \interactivevideo_util::get_userprogress_cache();
        $cached = $cache->get("{$video->id}_{$user->id}");
        $this->assertNotFalse($cached);
        $this->assertEquals([$one], array_map('intval', (array) json_decode($cached->completeditems)));
        $this->assertEquals(10, (int) $cached->xp);
        $this->assertEquals(100, (int) $cached->completionpercentage);
    }

    /**
     * Only real database columns reach the shared cache: the transient properties callers attach
     * to a completion record must never be served to a later reader.
     *
     * @return void
     */
    public function test_userprogress_cache_stores_only_database_columns(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $record = \interactivevideo_util::get_progress($video->id, $user->id);
        $record->grade = 42.5;
        $record->gradeiteminstance = $video->id;
        $record->gradeitem = (object) ['userid' => $user->id, 'rawgrade' => 42.5];
        $record->overallcomplete = 1;
        \interactivevideo_util::set_userprogress_cache($record);

        $cached = \interactivevideo_util::get_userprogress_cache()->get("{$video->id}_{$user->id}");
        $this->assertNotFalse($cached);
        $this->assertEquals($record->id, $cached->id);
        $this->assertEquals($video->id, (int) $cached->cmid);
        foreach (['grade', 'gradeiteminstance', 'gradeitem', 'overallcomplete'] as $transient) {
            $this->assertFalse(property_exists($cached, $transient), "transient property {$transient} leaked into the cache");
        }
    }

    /**
     * The invalidation helper clears the cached entry.
     *
     * @return void
     */
    public function test_invalidate_userprogress_cache(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        \interactivevideo_util::get_progress($video->id, $user->id);
        $cache = \interactivevideo_util::get_userprogress_cache();
        $cachekey = "{$video->id}_{$user->id}";
        $this->assertNotFalse($cache->get($cachekey));

        \interactivevideo_util::invalidate_userprogress_cache($video->id, $user->id);
        $this->assertFalse($cache->get($cachekey));
    }

    /**
     * Deleting a learner's progress removes the record, its logs and the cached copy.
     *
     * @return void
     */
    public function test_delete_progress_removes_record_logs_and_cache(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $record = $this->save_item($video, $user->id, $item, true, ['xp' => 10]);
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['completionid' => $record->id]));
        $cache = \interactivevideo_util::get_userprogress_cache();
        $this->assertNotFalse($cache->get("{$video->id}_{$user->id}"));

        $contextid = \context_module::instance($video->cmid)->id;
        \interactivevideo_util::delete_progress_by_id($contextid, $record->id, $video->courseid, $video->id);

        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['id' => $record->id]));
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['completionid' => $record->id]));
        $this->assertFalse($cache->get("{$video->id}_{$user->id}"));
    }

    /**
     * A delete that cannot serialise against the learner's saves does not go ahead anyway.
     *
     * @return void
     */
    public function test_delete_progress_refuses_without_the_lock(): void {
        global $CFG, $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $record = $this->save_item($video, $user->id, $item, true, ['xp' => 10]);
        $contextid = \context_module::instance($video->cmid)->id;

        require_once(__DIR__ . '/fixtures/unavailable_lock_factory.php');
        $CFG->lock_factory = '\\mod_interactivevideo\\tests\\fixtures\\unavailable_lock_factory';

        try {
            \interactivevideo_util::delete_progress_by_id($contextid, $record->id, $video->courseid, $video->id);
            $this->fail('the delete went ahead without the lock');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('locktimeout', $e->errorcode);
        }

        // The row is still there: refusing means refusing, not deleting and then complaining.
        $this->assertTrue($DB->record_exists('interactivevideo_completion', ['id' => $record->id]));
    }

    /**
     * save_log decides which attempt a row belongs to; the caller's completionid is not consulted.
     *
     * The client sends the completion id it was handed at page load — zero when the page loaded
     * before the row existed, and stale once a teacher has deleted that progress. save_progress
     * looks its own row up by that column, so a wrong value there makes it insert a second row.
     *
     * @return void
     */
    public function test_save_log_resolves_the_completion_itself(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $log = \interactivevideo_util::save_log(
            $user->id,
            $item,
            $video->id,
            json_encode(['text1' => 'draft state', 'char1' => 'h5pupload', 'completionid' => 999999]),
            \context_module::instance($video->cmid)->id,
            1
        );

        $completion = $DB->get_record(
            'interactivevideo_completion',
            ['cmid' => $video->id, 'userid' => $user->id],
            '*',
            MUST_EXIST
        );
        $stored = $DB->get_record('interactivevideo_log', ['id' => $log->id], '*', MUST_EXIST);
        $this->assertEquals($completion->id, (int) $stored->completionid, 'the caller chose which attempt the row belongs to');
        // Control: the row really was written from the payload, so the test is not passing on an empty save.
        $this->assertEquals('draft state', $stored->text1);
    }

    /**
     * Replacing keeps matching on (user, interaction), which is what the resume paths read back.
     *
     * local_ivh5pupload and local_ivpdfviewer write their draft state before the interaction is
     * completed and read back the single row this replace keeps overwriting. Adding the completion
     * id to the key would separate the pre-completion draft from everything saved after it.
     *
     * @return void
     */
    public function test_save_log_replace_keeps_one_row_across_the_completion(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $contextid = \context_module::instance($video->cmid)->id;
        $save = function ($text) use ($user, $item, $video, $contextid) {
            return \interactivevideo_util::save_log(
                $user->id,
                $item,
                $video->id,
                json_encode(['text1' => $text, 'char1' => 'pdfviewer']),
                $contextid,
                1
            );
        };

        $first = $save('page 3');
        $this->save_item($video, $user->id, $item, true, ['xp' => 10]);
        $second = $save('page 9');

        $this->assertEquals($first->id, $second->id, 'the resume row was not the one that got replaced');
        $rows = $DB->get_records('interactivevideo_log', ['userid' => $user->id, 'annotationid' => $item]);
        $this->assertCount(1, $rows, 'a second row appeared for the same user and interaction');
        $this->assertEquals('page 9', reset($rows)->text1);
    }

    /**
     * Without the lock, a draft log write updates an existing row but never inserts a competing one.
     *
     * Inserting is the only operation here that can mint a duplicate, so it is the only one given
     * up. Throwing instead would be worse than useless: the caller resolves whatever comes back
     * without inspecting it, so the learner would lose the draft and never be told.
     *
     * @return void
     */
    public function test_save_log_without_the_lock_updates_but_never_inserts(): void {
        global $CFG, $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $existing = $this->create_item($video, 10, 10);
        $fresh = $this->create_item($video, 20, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $contextid = \context_module::instance($video->cmid)->id;
        $save = function ($item, $text) use ($user, $video, $contextid) {
            return \interactivevideo_util::save_log(
                $user->id,
                $item,
                $video->id,
                json_encode(['text1' => $text]),
                $contextid,
                1
            );
        };
        $save($existing, 'first');

        require_once(__DIR__ . '/fixtures/unavailable_lock_factory.php');
        $CFG->lock_factory = '\\mod_interactivevideo\\tests\\fixtures\\unavailable_lock_factory';

        // Control: an existing row is still updated, so the degraded path is doing something.
        $save($existing, 'second');
        $rows = $DB->get_records('interactivevideo_log', ['userid' => $user->id, 'annotationid' => $existing]);
        $this->assertCount(1, $rows);
        $this->assertEquals('second', reset($rows)->text1, 'the degraded path stopped updating rows it can update safely');

        // An interaction with no row yet gets none: the insert is what could duplicate.
        $save($fresh, 'draft');
        $this->assertFalse(
            $DB->record_exists('interactivevideo_log', ['userid' => $user->id, 'annotationid' => $fresh]),
            'a row was inserted without the lock that serialises inserts'
        );
    }

    /**
     * A contended first read serves an unsaved record rather than inserting one unserialised.
     *
     * @return void
     */
    public function test_get_progress_creates_nothing_when_the_lock_is_unavailable(): void {
        global $CFG, $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        require_once(__DIR__ . '/fixtures/unavailable_lock_factory.php');
        $CFG->lock_factory = '\\mod_interactivevideo\\tests\\fixtures\\unavailable_lock_factory';

        $record = \interactivevideo_util::get_progress($video->id, $user->id);

        // Control: the caller still gets a usable record, it simply has nothing to attach to.
        $this->assertEquals($video->id, (int) $record->cmid);
        $this->assertEquals($user->id, (int) $record->userid);
        $this->assertFalse(property_exists($record, 'id') && !empty($record->id), 'a stored row was handed back');
        $this->assertFalse(
            $DB->record_exists('interactivevideo_completion', ['cmid' => $video->id, 'userid' => $user->id]),
            'a completion row was inserted without the lock that serialises inserts'
        );
    }

    /**
     * A teacher's deletion of one interaction is not evidence that it was completed.
     *
     * delete_completion_data leaves a {id, deleted} tombstone in completiondetails rather than
     * removing the entry. Reading that as a surviving detail would let the next log row put the id
     * back into completeditems and undo the deletion.
     *
     * @return void
     */
    public function test_reconciler_does_not_promote_a_deleted_interaction(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $deleted = $this->create_item($video, 10, 5);
        $kept = $this->create_item($video, 20, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->save_item($video, $user->id, $deleted, true, ['xp' => 5]);
        $this->save_item($video, $user->id, $kept, true, ['xp' => 5]);
        $record = $this->get_completion($video, $user->id);

        // The teacher clears one interaction, which tombstones its detail and drops it from the list.
        \interactivevideo_util::delete_completion_data(
            $record->id,
            $deleted,
            $user->id,
            \context_module::instance($video->cmid)->id
        );
        // The learner reopens it and a content type saves draft state against it.
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id,
            'cmid' => $video->id,
            'annotationid' => $deleted,
            'completionid' => $record->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        \interactivevideo_util::reconcile_completion_from_log(0, false);

        $after = $this->get_completion($video, $user->id);
        $this->assertEquals([$kept], $this->completed_ids($after), 'a teacher-deleted interaction was marked complete again');
    }

    /**
     * Erasing one learner leaves every other learner's data in place.
     *
     * The privacy paths drive the erasure per (instance, user), so a learner who has log rows but
     * never completed anything is erased too — the shape a draft save leaves behind.
     *
     * @return void
     */
    public function test_privacy_erasure_is_confined_to_the_named_learner(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 10);
        $erased = $this->getDataGenerator()->create_user();
        $kept = $this->getDataGenerator()->create_user();

        $this->setUser($erased);
        $this->save_item($video, $erased->id, $item, true, ['xp' => 10]);
        $this->setUser($kept);
        $this->save_item($video, $kept->id, $item, true, ['xp' => 10]);

        // A third learner with a draft and no completion at all.
        $draftonly = $this->getDataGenerator()->create_user();
        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $draftonly->id,
            'cmid' => $video->id,
            'annotationid' => $item,
            'completionid' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        \interactivevideo_util::delete_user_data_for_instance($video->id, $erased->id);
        \interactivevideo_util::delete_user_data_for_instance($video->id, $draftonly->id);

        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['cmid' => $video->id, 'userid' => $erased->id]));
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['cmid' => $video->id, 'userid' => $erased->id]));
        $this->assertFalse(
            $DB->record_exists('interactivevideo_log', ['cmid' => $video->id, 'userid' => $draftonly->id]),
            'a learner with logs but no completion record was left behind'
        );
        // Control: the erasure was scoped, not a table sweep.
        $this->assertTrue($DB->record_exists('interactivevideo_completion', ['cmid' => $video->id, 'userid' => $kept->id]));
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['cmid' => $video->id, 'userid' => $kept->id]));
    }

    /**
     * A stale cache does not turn a real interaction into a refused one.
     *
     * The gradable list is served from a cache that content types in other plugins can leave behind:
     * several create interactions from their own forms and web services without invalidating it. The
     * saver asks the database before refusing, so the learner's answer to a newly added interaction
     * is accepted rather than reported as invented.
     *
     * @return void
     */
    public function test_a_stale_cache_does_not_reject_a_real_interaction(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $known = $this->create_item($video, 10, 5);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        // Warm the cache, then add an interaction the way a plugin that does not invalidate would.
        $this->assertCount(1, \interactivevideo_util::get_cached_items($video->id));
        $unseen = $this->create_item($video, 20, 7);
        $this->assertCount(1, \interactivevideo_util::get_cached_items($video->id), 'the cache was not stale');

        $record = $this->save_item($video, $user->id, $unseen, true, ['xp' => 7]);
        $this->assertEquals([$unseen], $this->completed_ids($record));

        // Control: an id that belongs to nothing is still refused.
        $this->assert_save_rejected(
            $video,
            $user->id,
            json_encode(['id' => $known + $unseen + 1000, 'hasDetails' => false]),
            'an invented interaction id was accepted'
        );
    }

    /**
     * An activity with no interactions caches that fact instead of asking again every time.
     *
     * The readers used to treat an empty result as a miss, so a zero-interaction activity queried
     * the table and rewrote the cache on every player load, every course page that shows it inline,
     * and every completion recompute.
     *
     * @return void
     */
    public function test_an_empty_interaction_list_is_cached(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $cache = \cache::make('mod_interactivevideo', 'iv_items_by_cmid');

        $this->assertEquals([], \interactivevideo_util::get_cached_items($video->id));
        $this->assertNotFalse($cache->get($video->id), 'the empty result was not remembered');

        /* Control: the cache really is what answers now. A row inserted behind its back is not seen
           until something invalidates, which is also what the writers exist to do. */
        $this->create_item($video, 10, 5);
        $this->assertEquals([], \interactivevideo_util::get_cached_items($video->id));
        \interactivevideo_util::invalidate_items_cache($video->id);
        $this->assertCount(1, \interactivevideo_util::get_cached_items($video->id));
    }

    /**
     * Editing an interaction invalidates the cached list rather than leaving it to the browser.
     *
     * Freshness used to depend on the editor's JavaScript firing a second, fire-and-forget request
     * after each save. The cache has no expiry, so a lost call left the stale list serving learners
     * and deciding activity completion indefinitely.
     *
     * @return void
     */
    public function test_editing_an_interaction_invalidates_the_cached_list(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 5, 'richtext', 1, 'Before');
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        // Warm it, so the test is about invalidation rather than about a cold read.
        $items = \interactivevideo_util::get_cached_items($video->id);
        $this->assertEquals('Before', $items[$item]->title);

        \interactivevideo_util::quick_edit_field(
            $item,
            'title',
            'After',
            \context_module::instance($video->cmid)->id
        );

        $items = \interactivevideo_util::get_cached_items($video->id);
        $this->assertEquals('After', $items[$item]->title, 'the cached list survived an edit to the row');
    }

    /**
     * Provider metadata is answered from the shared cache instead of going out again.
     *
     * Around nine providers resolve their metadata server-side inside the player's load(), so this
     * runs once per learner per page view; uncached, a cohort opening the same lecture becomes that
     * many identical requests to the provider within minutes.
     *
     * @return void
     */
    public function test_provider_metadata_is_served_from_the_cache(): void {
        $this->resetAfterTest();

        // On the provider allow list: a host off it is refused before the cache is read.
        $url = 'https://vimeo.com/api/oembed.json?url=https%3A%2F%2Fvimeo.com%2F1';
        $cache = \cache::make('mod_interactivevideo', 'oembed_by_url');
        $cache->set(sha1($url), '{"title":"cached"}');

        $this->assertEquals('{"title":"cached"}', \interactivevideo_util::fetch_remote_metadata($url));

        /* Control: with nothing cached it does go out, and says so when that fails. Without this the
           test would pass against a helper that had stopped fetching altogether. The URL has to be
           one the provider allow list accepts, or the refusal comes from the allow list and proves
           nothing -- and remote_fetcher::url_is_allowed() rejects every port but 80 and 443, so an
           unreachable port is not available either. Moodle's own curl security policy supplies the
           failure instead, which keeps the request off the network entirely. */
        set_config('curlsecurityblockedhosts', 'vimeo.com');

        try {
            \interactivevideo_util::fetch_remote_metadata('https://vimeo.com/api/oembed.json?url=x');
            $this->fail('an uncached url must be fetched rather than answered from nothing');
        } catch (\moodle_exception $e) {
            $this->assertNotEquals(
                'fetchurlnotallowed',
                $e->errorcode,
                'the control never reached the fetch: the allow list refused it first'
            );
            // Core's url_blocked event reports the refusal through debugging(); that is the point.
            $this->resetDebugging();
        }
    }

    /**
     * The drift the reconciler exists to repair: the detail survived, completeditems lost the id.
     *
     * That is the shape the historic race produced — the client's stale completeditems snapshot
     * overwrote the stored one while completiondetails, merged per item, kept its entry.
     *
     * @return void
     */
    public function test_reconciler_readds_an_item_whose_detail_survived(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 5);
        $two = $this->create_item($video, 20, 7);
        $user = $this->getDataGenerator()->create_user();

        $completion = (object) [
            'cmid' => $video->id,
            'userid' => $user->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'xp' => 5,
            'completeditems' => json_encode([(string) $one]),
            'completionpercentage' => 50,
            'completiondetails' => json_encode([
                json_encode(['id' => $one, 'hasDetails' => true, 'xp' => 5]),
                json_encode(['id' => $two, 'hasDetails' => true, 'xp' => 7, 'timecompleted' => 1700000000000]),
            ]),
        ];
        $completion->id = $DB->insert_record('interactivevideo_completion', $completion);

        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id,
            'cmid' => $video->id,
            'annotationid' => $two,
            'completionid' => $completion->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false);
        $this->assertEquals(1, $summary['addeditems']);

        $record = $DB->get_record('interactivevideo_completion', ['id' => $completion->id], '*', MUST_EXIST);
        $this->assertEquals([$one, $two], $this->completed_ids($record));
        $this->assertEquals(100, (int) $record->completionpercentage);
        $this->assertEquals(12, (int) $record->xp);
    }

    /**
     * A log row with no completion detail is left alone unless the operator asks otherwise.
     *
     * The H5P resume snapshot, the last PDF page and the analytics watch log are all written to
     * interactivevideo_log while the interaction is unfinished, and nothing in the row separates
     * them from an answer. Promoting them credited the interaction's full configured XP for having
     * opened it.
     *
     * @return void
     */
    public function test_reconciler_leaves_a_draft_log_row_alone(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $answered = $this->create_item($video, 10, 5);
        $draft = $this->create_item($video, 20, 7);
        $user = $this->getDataGenerator()->create_user();

        // The learner answered one interaction and only opened the other.
        $completion = (object) [
            'cmid' => $video->id,
            'userid' => $user->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'xp' => 5,
            'completeditems' => json_encode([]),
            'completionpercentage' => 0,
            'completiondetails' => json_encode([
                json_encode(['id' => $answered, 'hasDetails' => true, 'xp' => 5, 'timecompleted' => 1700000000000]),
            ]),
        ];
        $completion->id = $DB->insert_record('interactivevideo_completion', $completion);

        foreach ([$answered, $draft] as $annotationid) {
            $DB->insert_record('interactivevideo_log', (object) [
                'userid' => $user->id,
                'cmid' => $video->id,
                'annotationid' => $annotationid,
                'completionid' => $completion->id,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }

        \interactivevideo_util::reconcile_completion_from_log(0, false);

        $record = $DB->get_record('interactivevideo_completion', ['id' => $completion->id], '*', MUST_EXIST);
        // Control: the answered interaction is repaired in the same run, so the promotion did run.
        $this->assertEquals([$answered], $this->completed_ids($record), 'an unfinished interaction was completed');
        $this->assertEquals(5, (int) $record->xp, 'XP was credited for an interaction that was only opened');

        // The operator can still ask for it, against data they have checked.
        \interactivevideo_util::reconcile_completion_from_log(0, false, null, false, false, true);
        $record = $DB->get_record('interactivevideo_completion', ['id' => $completion->id], '*', MUST_EXIST);
        $this->assertEquals([$answered, $draft], $this->completed_ids($record));
    }

    /**
     * A log row on an interaction that grades nothing is not evidence of a completion.
     *
     * interactivevideo_log doubles as per-user storage for content types: local_ivreaction keeps one
     * row per comment, on an interaction whose hascompletion is 0. Promoting those put a phantom
     * item into completeditems for every learner who had ever commented.
     *
     * @return void
     */
    public function test_reconciler_ignores_logs_on_non_gradable_interactions(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $gradable = $this->create_item($video, 10, 5);
        $social = $this->create_item($video, -1, 0, 'reaction', 0, 'Comments');
        $user = $this->getDataGenerator()->create_user();

        foreach ([$gradable, $social] as $annotationid) {
            $DB->insert_record('interactivevideo_log', (object) [
                'userid' => $user->id,
                'cmid' => $video->id,
                'annotationid' => $annotationid,
                'completionid' => 0,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }

        \interactivevideo_util::reconcile_completion_from_log(0, false, null, false, false, true);

        $record = $this->get_completion($video, $user->id);
        // Control: the gradable interaction is still repaired, so the run did happen.
        $this->assertEquals([$gradable], $this->completed_ids($record), 'a non-gradable interaction was marked complete');
    }

    /**
     * A learner whose only log rows grade nothing gets no completion record invented for them.
     *
     * @return void
     */
    public function test_reconciler_creates_nothing_from_non_gradable_logs_alone(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $this->create_item($video, 10, 5);
        $social = $this->create_item($video, -1, 0, 'reaction', 0, 'Comments');
        $user = $this->getDataGenerator()->create_user();

        $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $user->id,
            'cmid' => $video->id,
            'annotationid' => $social,
            'completionid' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $summary = \interactivevideo_util::reconcile_completion_from_log(0, false, null, false, false, true);

        // Control: the pair was scanned, so the run reached it and chose to record nothing.
        $this->assertEquals(1, $summary['scanned']);
        $this->assertEquals(0, $summary['created']);
        $this->assertFalse(
            $DB->record_exists('interactivevideo_completion', ['cmid' => $video->id, 'userid' => $user->id]),
            'a completion record was invented from rows that grade nothing'
        );
    }

    /**
     * A locked writer leaves the columns written without the lock as it found them.
     *
     * update_watchedpoint and update_timeended set lastviewed and timeended without taking the
     * completion lock, so a writer that holds the lock can still be handed a record read before
     * those writes landed. Writing the record whole would put the old values back: the resume point
     * regresses, and a timeended that has already satisfied watchtillend returns to zero, which
     * revokes the activity completion it granted.
     *
     * @return void
     */
    public function test_locked_writer_leaves_the_unlocked_columns_alone(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $one = $this->create_item($video, 10, 10);
        $two = $this->create_item($video, 20, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->save_item($video, $user->id, $one, true, ['xp' => 10]);
        $completion = $DB->get_record(
            'interactivevideo_completion',
            ['cmid' => $video->id, 'userid' => $user->id],
            '*',
            MUST_EXIST
        );

        // What the two unlocked endpoints do: one column each, no lock.
        $DB->set_field('interactivevideo_completion', 'lastviewed', 120, ['id' => $completion->id]);
        $DB->set_field('interactivevideo_completion', 'timeended', 1700000000, ['id' => $completion->id]);

        /* The record a concurrent locked writer would be holding: read before those two writes, so
           it still carries the values they replaced. */
        $completion->lastviewed = 0;
        $completion->timeended = 0;
        $completion->completeditems = json_encode([(string) $one, (string) $two]);

        \interactivevideo_util::write_owned_completion_fields($completion, ['completeditems']);

        $stored = $DB->get_record('interactivevideo_completion', ['id' => $completion->id], '*', MUST_EXIST);
        $this->assertEquals(120, (int) $stored->lastviewed, 'the watched point was written back to a stale value');
        $this->assertEquals(1700000000, (int) $stored->timeended, 'timeended was written back to a stale value');
        // Control: without this the test would pass on a writer that never wrote anything at all.
        $this->assertEquals(
            [$one, $two],
            array_map('intval', (array) json_decode($stored->completeditems)),
            'the column the writer owns was not written'
        );
    }

    /**
     * Claiming a column whose writers do not take the lock is a programming error, not a silent write.
     *
     * @return void
     */
    public function test_locked_writer_may_not_claim_an_unlocked_column(): void {
        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $record = $this->save_item($video, $user->id, $item, true, ['xp' => 10]);

        $this->expectException(\coding_exception::class);
        \interactivevideo_util::write_owned_completion_fields($record, ['completeditems', 'lastviewed']);
    }

    /**
     * The cache takes the unlocked columns from the row, not from the record it was handed.
     *
     * The writers of those columns invalidate the entry after writing. Publishing the values a
     * locked writer read before that would undo the invalidation and serve the superseded resume
     * point for the rest of the hour the entry lives.
     *
     * @return void
     */
    public function test_cache_takes_the_unlocked_columns_from_the_row(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $record = $this->save_item($video, $user->id, $item, true, ['xp' => 10]);

        // What update_watchedpoint does: write the column, then drop the cached entry.
        $DB->set_field('interactivevideo_completion', 'lastviewed', 99, ['id' => $record->id]);
        \interactivevideo_util::invalidate_userprogress_cache($video->id, $user->id);

        /* The record the concurrent locked writer still holds: its lastviewed predates that write,
           and its xp is the value it computed and does own. */
        $record->lastviewed = 0;
        $record->xp = 7;
        \interactivevideo_util::set_userprogress_cache($record);

        $cached = \interactivevideo_util::get_userprogress_cache()->get("{$video->id}_{$user->id}");
        $this->assertNotFalse($cached);
        $this->assertEquals(99, (int) $cached->lastviewed, 'the cache republished a superseded watched point');
        // Control: the columns the writer does own still come from the record it was handed.
        $this->assertEquals(7, (int) $cached->xp, 'the record the caller passed was not the source for its own columns');
    }

    /**
     * A row that has been deleted is not republished into the cache.
     *
     * The deleting request and a save for the same learner do not exclude each other, so the saver
     * can reach its cache write after the row is gone. Storing the record it holds would serve a
     * ghost of the deleted progress until the entry expires.
     *
     * @return void
     */
    public function test_deleted_row_is_not_republished_into_the_cache(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $record = $this->save_item($video, $user->id, $item, true, ['xp' => 10]);
        $cache = \interactivevideo_util::get_userprogress_cache();
        $cachekey = "{$video->id}_{$user->id}";

        // Control: the same call populates the cache while the row is there.
        \interactivevideo_util::invalidate_userprogress_cache($video->id, $user->id);
        \interactivevideo_util::set_userprogress_cache($record);
        $this->assertNotFalse($cache->get($cachekey), 'the record was not cached while its row existed');

        $DB->delete_records('interactivevideo_completion', ['id' => $record->id]);
        \interactivevideo_util::set_userprogress_cache($record);

        $this->assertFalse($cache->get($cachekey), 'a deleted completion was served from the cache');
    }

    /**
     * The wait for the completion lock is budgeted by who is waiting for it.
     *
     * A learner's save is answered by someone sitting in front of it, so it gives up quickly and says
     * so; a read only wants to fill a cache and gives up almost at once, because its degraded answer
     * is already correct. The paths nobody is waiting on keep the long budget, because there giving
     * up is worse than waiting — a privacy erasure that throws is one that did not happen.
     *
     * That last one is the control. Lowering the shared constant would satisfy the first two
     * assertions just as well, and would be wrong; only the third one fails when it happens.
     *
     * @return void
     */
    public function test_lock_budgets_differ_by_who_is_waiting(): void {
        global $CFG;

        $this->resetAfterTest();

        $video = $this->create_video();
        $item = $this->create_item($video, 10, 10);
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->save_item($video, $user->id, $item, true, ['xp' => 10]);

        $key = "completion_{$video->id}_{$user->id}";
        $factory = '\\mod_interactivevideo\\tests\\fixtures\\recording_lock_factory';
        require_once(__DIR__ . '/fixtures/recording_lock_factory.php');
        $CFG->lock_factory = $factory;

        // The read asks for the shortest wait of the three. It only takes the lock on a cache miss,
        // so the entry has to be gone for the acquisition to happen at all.
        \interactivevideo_util::invalidate_userprogress_cache($video->id, $user->id);
        $factory::reset();
        \interactivevideo_util::get_progress($video->id, $user->id);
        $this->assertSame(
            [\interactivevideo_util::READ_LOCK_TIMEOUT],
            $factory::timeouts_for($key),
            'the cache-filling read did not ask for the read budget'
        );

        $factory::reset();
        $this->save_item($video, $user->id, $item, false);
        $this->assertSame(
            [\interactivevideo_util::SAVE_LOCK_TIMEOUT],
            $factory::timeouts_for($key),
            'the learner save did not ask for the save budget'
        );

        // Control: a writer no one is waiting on still asks for the full budget. Without this, the
        // two assertions above would pass just as happily if the shared constant had been lowered.
        $factory::reset();
        \interactivevideo_util::delete_user_data_for_instance($video->id, $user->id);
        $this->assertSame(
            [\interactivevideo_util::COMPLETION_LOCK_TIMEOUT],
            $factory::timeouts_for($key),
            'the privacy erasure was shortened along with the learner paths'
        );

        // And the ordering the three numbers exist to express.
        $this->assertLessThan(
            \interactivevideo_util::SAVE_LOCK_TIMEOUT,
            \interactivevideo_util::READ_LOCK_TIMEOUT,
            'a read is willing to wait longer than a save'
        );
        $this->assertLessThan(
            \interactivevideo_util::COMPLETION_LOCK_TIMEOUT,
            \interactivevideo_util::SAVE_LOCK_TIMEOUT,
            'a save is willing to wait as long as an erasure'
        );
    }

    /**
     * The browser outlasts the server on the save it is waiting for.
     *
     * These two numbers live in different languages and neither file mentions the other, which is
     * how they came to be equal: the client aborted at the same instant the lock wait expired, so a
     * save that was committing was reported as failed and the learner answered again. Nothing in the
     * pipeline compares them — phpcs and eslint do not read across the boundary — so the comparison
     * has to be a test or it is only a comment.
     *
     * What is asserted is the ordering, not the particular number: thirty seconds against three is a
     * tuning choice, but a client that gives up before the server has stopped waiting is a defect at
     * any pair of values. So raising the lock budget to meet the client fails this just as reverting
     * the client would.
     *
     * The built bundle is checked as well as the source, and the two are required to agree, because
     * Moodle serves amd/build: an edit to amd/src that was never rebuilt is a value nobody ships,
     * and grunt is the only thing that keeps the pair in step.
     *
     * @return void
     */
    public function test_the_client_waits_longer_than_the_save_lock(): void {
        $floor = \interactivevideo_util::SAVE_LOCK_TIMEOUT * 1000;

        $sources = [
            'amd/src/type/base.js' => __DIR__ . '/../amd/src/type/base.js',
            'amd/build/type/base.min.js' => __DIR__ . '/../amd/build/type/base.min.js',
        ];

        $declared = [];
        foreach ($sources as $label => $path) {
            $this->assertFileExists($path);

            // The bundle writes the same literal as 3e4, hence the exponent in the pattern.
            $found = preg_match_all(
                '/timeout:\s*([0-9]+(?:\.[0-9]+)?(?:[eE]\+?[0-9]+)?)/',
                file_get_contents($path),
                $matches
            );

            /* Without this the test passes by matching nothing, which is exactly what it would do if
               the option were renamed or the bundle were minified into a shape the pattern misses. */
            $this->assertGreaterThan(0, $found, "no ajax timeout was found in {$label} to check");

            $values = array_map('floatval', $matches[1]);
            foreach ($values as $ms) {
                $this->assertGreaterThan(
                    $floor,
                    $ms,
                    "the {$label} timeout of {$ms}ms does not outlast the {$floor}ms save lock"
                );
            }

            sort($values);
            $declared[$label] = $values;
        }

        $this->assertSame(
            $declared['amd/src/type/base.js'],
            $declared['amd/build/type/base.min.js'],
            'the bundle does not carry the timeout the source declares — rebuild the AMD'
        );
    }

    /**
     * Unattended, the reconciler repairs what the evidence supports and promotes nothing.
     *
     * The repair had to be remembered: it existed only as a CLI script, so on a site where nobody
     * ran it the duplicates and the lost ids simply accumulated — and duplicates are minted by
     * exactly the lock contention this work is deployed into. Running it on a schedule is only safe
     * because the argument that would credit a draft is one the task declines to pass.
     *
     * Both halves are asserted together on purpose. The item whose detail survived is the control:
     * if the task did not run the reconciler at all, or ran it over nothing, that assertion fails,
     * and without it "the draft was not promoted" would be satisfied by a task that does nothing.
     *
     * @return void
     */
    public function test_the_scheduled_task_repairs_evidence_and_promotes_no_draft(): void {
        global $DB;

        $this->resetAfterTest();

        $video = $this->create_video();
        $answered = $this->create_item($video, 10, 5);
        $draft = $this->create_item($video, 20, 7);
        $user = $this->getDataGenerator()->create_user();

        // The drift: the detail for $answered survived, completeditems lost its id.
        $completion = (object) [
            'cmid' => $video->id,
            'userid' => $user->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'xp' => 0,
            'completeditems' => json_encode([]),
            'completionpercentage' => 0,
            'completiondetails' => json_encode([
                json_encode(['id' => $answered, 'hasDetails' => true, 'xp' => 5, 'timecompleted' => 1700000000000]),
            ]),
        ];
        $completion->id = $DB->insert_record('interactivevideo_completion', $completion);

        // One log row for each: the answered interaction, and a draft that never finished — the
        // shape an H5P resume snapshot or a stored PDF page leaves behind.
        foreach ([$answered, $draft] as $itemid) {
            $DB->insert_record('interactivevideo_log', (object) [
                'userid' => $user->id,
                'cmid' => $video->id,
                'annotationid' => $itemid,
                'completionid' => $completion->id,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }

        ob_start();
        (new \mod_interactivevideo\task\reconcile_completion())->execute();
        $output = ob_get_clean();

        $record = $DB->get_record('interactivevideo_completion', ['id' => $completion->id], '*', MUST_EXIST);
        $completed = $this->completed_ids($record);

        // Control: the repair the evidence supports did happen, so the reconciler really ran.
        $this->assertContains($answered, $completed, 'the task did not repair the item whose detail survived');
        $this->assertEquals(5, (int) $record->xp);

        // And the draft, which has a log row and nothing else, was left where it was.
        $this->assertNotContains($draft, $completed, 'the task credited an interaction that was never answered');
        $this->assertStringContainsString('mod_interactivevideo:', $output);
    }

    /**
     * The repair runs on a replica site, on every branch, because it owns its decisive reads.
     *
     * It used to refuse on branches without mark_tables_for_primary(); now every read a write is
     * computed from goes through read_from_primary(), which owns the statement everywhere — a pin
     * on 5.2, a per-read transaction before it — so a replica in the configuration must not stop
     * it, and no abort message may appear.
     *
     * The no-replica case is the control. Without it this would pass just as well against a repair
     * that had simply stopped working.
     *
     * @return void
     */
    public function test_the_repair_reads_past_a_replica_and_runs(): void {
        global $CFG, $DB;

        $this->resetAfterTest();

        $seed = function () use ($DB): array {
            $video = $this->create_video();
            $one = $this->create_item($video, 10, 5);
            $two = $this->create_item($video, 20, 7);
            $user = $this->getDataGenerator()->create_user();

            $completion = (object) [
                'cmid' => $video->id,
                'userid' => $user->id,
                'timecreated' => time(),
                'timecompleted' => 0,
                'xp' => 5,
                'completeditems' => json_encode([(string) $one]),
                'completionpercentage' => 50,
                'completiondetails' => json_encode([
                    json_encode(['id' => $one, 'hasDetails' => true, 'xp' => 5]),
                    json_encode(['id' => $two, 'hasDetails' => true, 'xp' => 7, 'timecompleted' => 1700000000000]),
                ]),
            ];
            $completion->id = $DB->insert_record('interactivevideo_completion', $completion);

            // The second pass walks the distinct pairs in the log, so the drift needs one to be seen.
            $DB->insert_record('interactivevideo_log', (object) [
                'userid' => $user->id,
                'cmid' => $video->id,
                'annotationid' => $two,
                'completionid' => $completion->id,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);

            return [$video, $user, $completion, $two];
        };

        // Control: with no replica in the picture the repair does its work.
        unset($CFG->dboptions['readonly']);
        [$video, $user, $completion, $two] = $seed();
        $summary = \mod_interactivevideo\completion_reconciler::run($video->id, false);
        $this->assertEquals(1, $summary['addeditems'], 'the repair did nothing even without a replica');
        $this->assertContains(
            $two,
            $this->completed_ids($DB->get_record('interactivevideo_completion', ['id' => $completion->id], '*', MUST_EXIST))
        );

        // And now with one: the routed reads make the branch irrelevant, so the repair still runs.
        $CFG->dboptions['readonly'] = ['instance' => [['dbhost' => 'replica.invalid']]];
        [$video2, $user2, $completion2, $two2] = $seed();
        $said = [];
        $summary = \mod_interactivevideo\completion_reconciler::run($video2->id, false, function ($message) use (&$said) {
            $said[] = $message;
        });
        $repaired = $this->completed_ids(
            $DB->get_record('interactivevideo_completion', ['id' => $completion2->id], '*', MUST_EXIST)
        );

        $this->assertEquals(1, $summary['addeditems'], 'the repair refused a replica site it can read past');
        $this->assertContains($two2, $repaired);
        $this->assertSame([], array_values(array_filter($said, function ($message) {
            return strpos($message, '[ABORT]') === 0;
        })), 'the repair aborted although its reads are routed to the primary');
    }

    /**
     * A pinned read hands back what it read, lets a failure out, and leaves the caller alone.
     *
     * Deliberately modest, because this suite cannot reach the interesting branch and saying
     * otherwise would be worse than not testing it. What runs here is one of the two early returns —
     * which one depends on the database, see below — and what is asserted is that it is transparent
     * and that it does not disturb whatever transaction state the caller had.
     *
     * That last one is the property worth having. save_progress reaches this helper from inside its
     * own delegated transaction, and a helper that opened a nested one and rolled it back would take
     * the caller's with it, losing a learner's save to a failed read.
     *
     * The branch that opens a transaction is unreachable from any advanced_testcase, and the routing
     * it exists for needs a replica to be visible at all. That half was measured separately against
     * a second PostgreSQL standing in as one; a green suite on a single connection proves nothing
     * about it, which is exactly how the defect reached production in the first place.
     *
     * @return void
     */
    public function test_a_pinned_read_is_transparent(): void {
        global $DB;

        $this->resetAfterTest();

        /* Read rather than asserted, because it is not the same on every database and an earlier
           version of this test assumed it was: advanced_testcase wraps a test in a delegated
           transaction only on postgres and mssql — "Database must allow rollback of DDL, so no mysql
           here" — so on MariaDB there is none, and the helper takes its no-replica early return
           instead of its already-in-a-transaction one. Both are early returns and both must be
           transparent, so what follows holds either way. */
        $before = $DB->is_transaction_started();

        $record = \interactivevideo_util::read_from_primary(function () {
            return (object) ['answer' => 42];
        }, 'interactivevideo_completion');
        $this->assertSame(42, $record->answer, 'the read did not pass its result back');

        try {
            \interactivevideo_util::read_from_primary(function () {
                throw new \coding_exception('the read failed');
            }, 'interactivevideo_completion');
            $this->fail('a throwing read was swallowed');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('the read failed', $e->getMessage());
        }

        $this->assertSame(
            $before,
            $DB->is_transaction_started(),
            'the read changed the transaction state of the code that called it'
        );
    }

    /**
     * Every read whose answer decides a write still goes through read_from_primary.
     *
     * This is the finding in one line: the completion lock serialises the writers of a row and can
     * do nothing about the freshness of the row they read, so with replicas a request holds the lock
     * correctly and still decides from a copy that predates the previous holder's commit.
     *
     * Twenty-one reads in locallib.php qualify, on four grounds. Some choose between updating a row
     * and creating a second one. Some are published: get_cached_items and get_course_settings fill
     * shared caches that have no TTL at all, get_completion_inputs and the reachability read under
     * it supply the numbers a stored percentage is computed from, and the two teacher-side
     * read-modify-writes rewrite the row from the copy they read and then cache it. The rest gate
     * deletions: a stale-empty list of log ids silently skips removing rows and files that look
     * unconditionally removed, which on the erasure paths is personal data surviving an approved
     * deletion. And import_annotations() reads its source rows again, which become the insert payload
     * and decide which context the files are copied from. And an interaction's settings, the learner's
     * completed list and core's activity state decide whether the learner may clear it.
     *
     * Counted rather than described, because the behaviour needs a replica to be visible and this
     * suite has one connection. An exact count is the point: it goes red when one is unwrapped, and
     * equally when a twenty-second is added, which is the moment to decide whether it belongs here.
     *
     * Routed reads outside this file are guarded separately: custom_completion::get_state() by
     * tests/completion/custom_completion_test.php, ajax.php and the privacy provider by the sibling
     * test below.
     *
     * @return void
     */
    public function test_every_deciding_read_is_routed_to_the_primary(): void {
        $source = file_get_contents(__DIR__ . '/../locallib.php');
        $this->assertNotEmpty($source);

        $this->assertSame(
            21,
            substr_count($source, 'self::read_from_primary('),
            'a read that decides a write is no longer routed to the primary, or a new one was added'
        );

        // And they are the intended ones, not sixteen of something else.
        foreach (
            [
                'get_or_create_completion',
                'set_userprogress_cache',
                'save_log',
                'get_cached_items',
                'get_completion_inputs',
                'get_reachable_gradable_items',
                'get_course_settings',
                'copy_item',
                'delete_completion_row',
                'delete_user_data_for_instance',
                'delete_completion_data',
                'override_completion_xp',
                'get_recording_log_id',
                'import_annotations',
                'read_own_withdrawal_settings',
                'require_own_clear_allowed',
                'own_withdrawal_offered',
            ] as $function
        ) {
            $start = strpos($source, "function {$function}(");
            $this->assertNotFalse($start, "{$function}() has been renamed; this test needs updating");
            $body = substr($source, $start, 4000);
            $this->assertStringContainsString(
                'self::read_from_primary(',
                $body,
                "the deciding read in {$function}() is no longer routed to the primary"
            );
        }
    }

    /**
     * The deciding reads outside locallib.php are routed too.
     *
     * Same rule, other files: in ajax.php the delete_item log lookup, the bulk-delete ownership
     * filter and the import source rows; in the privacy provider the two lists that an approved
     * erasure deletes by. Each is a read whose stale-empty answer makes a write silently not happen
     * — on the provider that is personal data surviving the erasure. Structural for the same reason
     * as the count above: the behaviour needs a replica this suite does not have.
     *
     * @return void
     */
    public function test_deciding_reads_outside_locallib_are_routed_to_the_primary(): void {
        $ajax = file_get_contents(__DIR__ . '/../ajax.php');
        $this->assertNotEmpty($ajax);
        $this->assertSame(
            3,
            substr_count($ajax, 'interactivevideo_util::read_from_primary('),
            'a deciding read in ajax.php is no longer routed to the primary, or a new one was added'
        );

        $provider = file_get_contents(__DIR__ . '/../classes/privacy/provider.php');
        $this->assertNotEmpty($provider);
        $this->assertSame(
            2,
            substr_count($provider, '\interactivevideo_util::read_from_primary('),
            'a deciding read in the privacy provider is no longer routed to the primary, or a new one was added'
        );

        // The reconciler's five: the dupe-merge source rows, the per-pair log rows, the
        // create-or-update completion read, the committed row the post-commit work reads, and the
        // backdate gate. What lets it run on replica sites on every branch instead of refusing pre-5.2.
        $reconciler = file_get_contents(__DIR__ . '/../classes/completion_reconciler.php');
        $this->assertNotEmpty($reconciler);
        $this->assertSame(
            5,
            substr_count($reconciler, '\interactivevideo_util::read_from_primary('),
            'a deciding read in the reconciler is no longer routed to the primary, or a new one was added'
        );

        // The two in lib.php: the completion rows the gradebook is written from, and the previous
        // grade maximum that decides whether existing grades are rescaled. The one in grade_sync:
        // the instance whose maximum the rescale factor is computed against.
        $lib = file_get_contents(__DIR__ . '/../lib.php');
        $this->assertNotEmpty($lib);
        $this->assertSame(
            2,
            substr_count($lib, 'interactivevideo_util::read_from_primary('),
            'a deciding read in lib.php is no longer routed to the primary, or a new one was added'
        );
        $gradesync = file_get_contents(__DIR__ . '/../classes/local/grade_sync.php');
        $this->assertNotEmpty($gradesync);
        $this->assertSame(
            1,
            substr_count($gradesync, '\interactivevideo_util::read_from_primary('),
            'the grade sync instance read is no longer routed to the primary, or a new one was added'
        );
    }

    /**
     * Build a course with an interactivevideo instance and its interactions.
     *
     * Unlike create_video() above, this goes through the module generator and therefore through
     * interactivevideo_add_instance(), so the activity has a grade item. Every assertion about the
     * gradebook below depends on that, which is why the two fixtures coexist.
     *
     * @param array $items One field-override array per interaction to create.
     * @param array $instanceoverrides Field overrides for the instance.
     * @return array [course, instance, cm, context, items]
     */
    private function setup_activity(array $items = [['xp' => 10]], array $instanceoverrides = []): array {
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $course->id] + $instanceoverrides);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);

        $created = [];
        foreach ($items as $item) {
            $created[] = $generator->create_item($instance, $item);
        }

        return [$course, $instance, $cm, $context, $created];
    }

    /**
     * Invoke save_progress the way ajax.php does, with the client-supplied values it passes.
     *
     * @param \stdClass $instance The interactivevideo instance.
     * @param int $userid Target user.
     * @param array $completeditems Interaction ids the client claims are complete.
     * @param array $detail The completiondetails payload for the interaction just completed.
     * @param array $claims Client-supplied grade/xp/percentage/completed/gradeiteminstance.
     * @return \stdClass The saved record.
     */
    private function save(
        \stdClass $instance,
        int $userid,
        array $completeditems,
        array $detail,
        array $claims = []
    ): \stdClass {
        $claims += [
            'completed' => 1,
            'percentage' => 100,
            'grade' => 100,
            'gradeiteminstance' => $instance->id,
            'xp' => 9999,
            'courseid' => $instance->course,
        ];

        return \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            json_encode(array_map('strval', $completeditems)),
            json_encode($detail),
            true,
            'richtext',
            '',
            $claims['completed'],
            $claims['percentage'],
            $claims['grade'],
            $claims['gradeiteminstance'],
            $claims['xp'],
            false,
            $claims['courseid']
        );
    }

    /**
     * Read the gradebook grade for a user on an instance.
     *
     * @param \stdClass $instance The interactivevideo instance.
     * @param int $userid The user.
     * @return float|null
     */
    private function gradebook_grade(\stdClass $instance, int $userid): ?float {
        $grades = grade_get_grades($instance->course, 'mod', 'interactivevideo', $instance->id, $userid);
        $grade = $grades->items[0]->grades[$userid]->grade ?? null;

        return $grade === null ? null : (float) $grade;
    }

    /**
     * A student claiming full marks gets the grade their completed interactions are worth.
     */
    public function test_grade_is_recomputed_not_taken_from_request(): void {
        $this->resetAfterTest();
        // Two interactions worth 10 each; completing one is worth half the grade.
        [$course, $instance, , , $items] = $this->setup_activity([['xp' => 10], ['xp' => 10]]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        \interactivevideo_util::get_progress($instance->id, $student->id);
        $record = $this->save(
            $instance,
            $student->id,
            [$items[0]->id],
            ['id' => $items[0]->id, 'hasDetails' => false, 'xp' => 10],
            ['grade' => 100, 'xp' => 9999]
        );

        $this->assertEquals(10, $record->xp, 'XP must come from the completed interactions, not the request');
        $this->assertEqualsWithDelta(50.0, $this->gradebook_grade($instance, $student->id), 0.01);
    }

    /**
     * A committed save announces itself once, naming the row, the learner, the interaction and the XP written;
     * a refused save announces nothing.
     */
    public function test_a_committed_save_triggers_progress_updated(): void {
        $this->resetAfterTest();
        [$course, $instance, $cm, $context, $items] = $this->setup_activity([['xp' => 10], ['xp' => 10]]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $sink = $this->redirectEvents();
        $record = $this->save($instance, $student->id, [$items[0]->id], ['id' => $items[0]->id, 'hasDetails' => false, 'xp' => 10]);
        $events = array_values(array_filter($sink->get_events(), function ($event) {
            return $event instanceof \mod_interactivevideo\event\progress_updated;
        }));
        $sink->close();

        $this->assertCount(1, $events);
        $this->assertSame((int) $record->id, (int) $events[0]->objectid);
        $this->assertSame((int) $context->id, (int) $events[0]->contextid);
        $this->assertSame((int) $student->id, (int) $events[0]->relateduserid);
        $this->assertSame((int) $items[0]->id, (int) $events[0]->other['itemid']);
        $this->assertEquals(10, $events[0]->other['xp']);

        // An interaction of no activity is refused before anything is written, so nothing is announced.
        $sink = $this->redirectEvents();
        try {
            $this->save($instance, $student->id, [], ['id' => 999999, 'hasDetails' => false, 'xp' => 10]);
            $this->fail('A save naming an unknown interaction was accepted.');
        } catch (\invalid_parameter_exception $e) {
            $this->assertCount(0, array_filter($sink->get_events(), function ($event) {
                return $event instanceof \mod_interactivevideo\event\progress_updated;
            }));
        } finally {
            $sink->close();
        }
    }

    /**
     * A manual interaction is worth exactly its configured XP, whatever the client claims.
     */
    public function test_binary_item_xp_is_server_determined(): void {
        $this->resetAfterTest();
        [$course, $instance, , , $items] = $this->setup_activity([
            ['xp' => 10, 'completiontracking' => 'manual'],
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        // Understated rather than inflated: the value must be set by the server, not merely capped.
        \interactivevideo_util::get_progress($instance->id, $student->id);
        $record = $this->save(
            $instance,
            $student->id,
            [$items[0]->id],
            ['id' => $items[0]->id, 'hasDetails' => false, 'xp' => 2]
        );

        $this->assertEquals(10, $record->xp);
    }

    /**
     * A legitimate partial score on a scored interaction is preserved.
     */
    public function test_scored_item_accepts_partial_credit(): void {
        $this->resetAfterTest();
        [$course, $instance, , , $items] = $this->setup_activity([
            ['xp' => 10, 'completiontracking' => 'completepass'],
        ]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        \interactivevideo_util::get_progress($instance->id, $student->id);
        $record = $this->save(
            $instance,
            $student->id,
            [$items[0]->id],
            ['id' => $items[0]->id, 'hasDetails' => false, 'xp' => 4.5]
        );

        $this->assertEqualsWithDelta(4.5, $record->xp, 0.001);
        $this->assertEqualsWithDelta(45.0, $this->gradebook_grade($instance, $student->id), 0.01);
    }

    /**
     * An interaction id from another activity in the client snapshot never reaches the stored list.
     *
     * A control rather than a gap: the saver rebuilds completeditems from the stored row and never
     * reads the snapshot at all, so this passes by construction today. It is kept because it goes
     * red the moment the snapshot becomes an input again, and the first assertion is its own
     * control -- the caller's own interaction does have to arrive in the stored list.
     *
     * @return void
     */
    public function test_a_foreign_id_in_the_client_snapshot_is_not_stored(): void {
        $this->resetAfterTest();
        [$course, $instance, , , $items] = $this->setup_activity([['xp' => 10]]);
        [, , , , $otheritems] = $this->setup_activity([['xp' => 10]]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        \interactivevideo_util::get_progress($instance->id, $student->id);
        $record = $this->save(
            $instance,
            $student->id,
            [$items[0]->id, $otheritems[0]->id],
            ['id' => $items[0]->id, 'hasDetails' => false, 'xp' => 10]
        );

        $stored = json_decode($record->completeditems);
        $this->assertEquals([(string) $items[0]->id], $stored);
        $this->assertNotContains((string) $otheritems[0]->id, $stored);
    }

    /**
     * The grade lands on this activity's grade item, not one named by the client.
     */
    public function test_gradebook_entry_targets_correct_activity(): void {
        $this->resetAfterTest();
        [$course, $instance, , , $items] = $this->setup_activity([['xp' => 10]]);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $victim = $generator->create_instance(['course' => $course->id]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        \interactivevideo_util::get_progress($instance->id, $student->id);
        $this->save(
            $instance,
            $student->id,
            [$items[0]->id],
            ['id' => $items[0]->id, 'hasDetails' => false, 'xp' => 10],
            ['gradeiteminstance' => $victim->id]
        );

        $this->assertNotNull($this->gradebook_grade($instance, $student->id));
        $this->assertNull(
            $this->gradebook_grade($victim, $student->id),
            'A client-named grade item must not receive the grade'
        );
    }

    /**
     * A student may not act on another user.
     */
    public function test_other_user_rejected_without_capability(): void {
        $this->resetAfterTest();
        [$course, , , $context] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $peer = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $this->expectException(\moodle_exception::class);
        \interactivevideo_util::resolve_target_userid($context, $peer->id);
    }

    /**
     * A student acting on themselves resolves to their own id.
     */
    public function test_own_user_is_resolved(): void {
        $this->resetAfterTest();
        [$course, , , $context] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $this->assertEquals($student->id, \interactivevideo_util::resolve_target_userid($context, $student->id));
    }

    /**
     * A teacher holding editreport may act on another user.
     */
    public function test_other_user_allowed_with_editreport(): void {
        $this->resetAfterTest();
        [$course, , , $context] = $this->setup_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($teacher);

        $this->assertEquals($student->id, \interactivevideo_util::resolve_target_userid($context, $student->id));
    }

    /**
     * Reading another user's progress must not create a completion row for them.
     */
    public function test_get_progress_does_not_create_row_for_other_user(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance] = $this->setup_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($teacher);

        $record = \interactivevideo_util::get_progress($instance->id, $student->id);

        $this->assertEquals(0, $record->id, 'A stub is expected rather than a persisted row');
        $this->assertFalse($DB->record_exists('interactivevideo_completion', [
            'cmid' => $instance->id,
            'userid' => $student->id,
        ]));
    }

    /**
     * Reading one's own progress does create the row.
     */
    public function test_get_progress_creates_row_for_self(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $record = \interactivevideo_util::get_progress($instance->id, $student->id);

        $this->assertGreaterThan(0, $record->id);
        $this->assertTrue($DB->record_exists('interactivevideo_completion', [
            'cmid' => $instance->id,
            'userid' => $student->id,
        ]));
    }

    /**
     * An instance outside the checked context is rejected.
     */
    public function test_instance_must_belong_to_context(): void {
        $this->resetAfterTest();
        [, , , $context] = $this->setup_activity();
        [, $otherinstance] = $this->setup_activity();

        $this->expectException(\moodle_exception::class);
        \interactivevideo_util::validate_module_instance($context, $otherinstance->id);
    }

    /**
     * The matching instance is accepted and yields its course module.
     */
    public function test_matching_instance_is_accepted(): void {
        $this->resetAfterTest();
        [, $instance, $cm, $context] = $this->setup_activity();

        $resolved = \interactivevideo_util::validate_module_instance($context, $instance->id);

        $this->assertEquals($cm->id, $resolved->id);
        $this->assertEquals($instance->course, $resolved->course);
    }

    /**
     * A course context is not a valid target for an instance-scoped write.
     */
    public function test_non_module_context_is_rejected(): void {
        $this->resetAfterTest();
        [$course, $instance] = $this->setup_activity();

        $this->expectException(\moodle_exception::class);
        \interactivevideo_util::validate_module_instance(\context_course::instance($course->id), $instance->id);
    }
}
