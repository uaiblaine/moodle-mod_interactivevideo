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

/**
 * Clearing one interaction from a completion row reaches that row's activity only.
 *
 * The completion row is resolved and authorised by the caller; the interaction id beside it is the
 * client's. Each refusal below is paired with a control in which the same call, naming the activity's
 * own interaction, does delete, so a method that deleted nothing would not pass.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \interactivevideo_util::delete_completion_data
 * @covers     \interactivevideo_util::save_progress
 */
final class completion_data_scope_test extends \advanced_testcase {
    /**
     * PHPUnit 9 serialises the globals for a test that runs alone, and the database connection cannot be.
     *
     * Later versions keep a private property of this name, false already, so this one means nothing there.
     *
     * @var bool
     */
    protected $preserveGlobalState = false; // phpcs:ignore moodle.NamingConventions.ValidVariableName.MemberNameUnderscore

    /**
     * An activity with one manually completed interaction.
     *
     * @param int $courseid The course to create it in.
     * @return array [stdClass instance, \context_module context, stdClass item]
     */
    private function create_activity(int $courseid): array {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $courseid]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $item = $generator->create_item($instance, ['xp' => 10]);
        return [$instance, \context_module::instance($cm->id), $item];
    }

    /**
     * A completion row with the interaction done, and one log row of it with an attached file.
     *
     * @param \stdClass $instance The activity.
     * @param \context $context Its module context.
     * @param \stdClass $item The interaction.
     * @param int $userid The learner.
     * @return array [int completion id, int log id]
     */
    private function seed(\stdClass $instance, \context $context, \stdClass $item, int $userid): array {
        global $DB;
        $completionid = (int) $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $instance->id,
            'userid' => $userid,
            'timecreated' => time(),
            'timecompleted' => 0,
            'completeditems' => json_encode([(string) $item->id]),
            'completiondetails' => json_encode([json_encode(['id' => $item->id, 'xp' => 10])]),
            'completionpercentage' => 100,
            'xp' => 10,
        ]);
        $logid = $this->add_log((int) $instance->id, (int) $item->id, $completionid, $userid);
        $this->add_file($context, $logid);
        return [$completionid, $logid];
    }

    /**
     * Insert one log row.
     *
     * @param int $instanceid The value of the log's cmid column, an instance id.
     * @param int $itemid The interaction the log is about.
     * @param int $completionid The completion row it belongs to.
     * @param int $userid The learner.
     * @return int The log id.
     */
    private function add_log(int $instanceid, int $itemid, int $completionid, int $userid): int {
        global $DB;
        return (int) $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $userid,
            'cmid' => $instanceid,
            'annotationid' => $itemid,
            'completionid' => $completionid,
            'char1' => 'richtext',
            'text1' => 'answer',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Attach a learner file to a log row, in the given module context.
     *
     * @param \context $context The module context the file lives in.
     * @param int $logid The log id that keys it.
     * @return void
     */
    private function add_file(\context $context, int $logid): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'attachments',
            'itemid' => $logid,
            'filepath' => '/',
            'filename' => 'answer.txt',
        ], 'submitted answer');
    }

    /**
     * Whether a log row still has its attached file.
     *
     * @param \context $context The module context the file lives in.
     * @param int $logid The log id.
     * @return bool
     */
    private function has_file(\context $context, int $logid): bool {
        return (bool) get_file_storage()->get_area_files($context->id, 'mod_interactivevideo', 'attachments', $logid, 'id', false);
    }

    /**
     * Naming an interaction of another activity is refused, and that activity's logs survive.
     *
     * A teacher of activity A names their learner's completion row in A beside an interaction of B,
     * where the same learner has work. The control clears A's own interaction through the same row.
     *
     * @return void
     */
    public function test_an_interaction_of_another_activity_is_refused(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [$instancea, $contexta, $itema] = $this->create_activity((int) $course->id);
        [$instanceb, $contextb, $itemb] = $this->create_activity((int) $course->id);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$completiona, $loga] = $this->seed($instancea, $contexta, $itema, (int) $learner->id);
        [$completionb, $logb] = $this->seed($instanceb, $contextb, $itemb, (int) $learner->id);
        $before = $DB->get_record('interactivevideo_completion', ['id' => $completiona], '*', MUST_EXIST);

        try {
            \interactivevideo_util::delete_completion_data($completiona, (int) $itemb->id, (int) $learner->id, $contexta->id);
            $this->fail('An interaction of another activity was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermission', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['id' => $logb]), 'the other activity lost its log');
        $this->assertTrue($this->has_file($contextb, $logb), 'the other activity lost its file');
        $after = $DB->get_record('interactivevideo_completion', ['id' => $completiona], '*', MUST_EXIST);
        $this->assertSame($before->completiondetails, $after->completiondetails);
        $this->assertTrue($DB->record_exists('interactivevideo_completion', ['id' => $completionb]));

        // Control: the activity's own interaction, through the same row, is cleared.
        \interactivevideo_util::delete_completion_data($completiona, (int) $itema->id, (int) $learner->id, $contexta->id);
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['id' => $loga]), 'the own log was not deleted');
        $this->assertFalse($this->has_file($contexta, $loga), 'the own file was not deleted');
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['id' => $logb]));
    }

    /**
     * Only the record's activity's logs are deleted, even for a log naming the same interaction.
     *
     * The second log row names A's interaction but is filed under activity B, which is what the cmid
     * column says. It is the case the interaction check cannot see.
     *
     * @return void
     */
    public function test_log_rows_of_another_activity_are_not_deleted(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [$instancea, $contexta, $itema] = $this->create_activity((int) $course->id);
        [$instanceb] = $this->create_activity((int) $course->id);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$completiona, $loga] = $this->seed($instancea, $contexta, $itema, (int) $learner->id);
        $straylog = $this->add_log((int) $instanceb->id, (int) $itema->id, 0, (int) $learner->id);

        \interactivevideo_util::delete_completion_data($completiona, (int) $itema->id, (int) $learner->id, $contexta->id);

        // Control: the call did delete, so the survivor below was spared, not missed.
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['id' => $loga]));
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['id' => $straylog]), 'a log of another activity was deleted');
    }

    /**
     * The peer-review hook is handed only the record's activity's logs.
     *
     * Runs alone because the stand-in for local_ivpeerwork arms the hook for the rest of the process.
     *
     * @runInSeparateProcess
     * @return void
     */
    public function test_peer_review_hook_sees_only_this_activitys_logs(): void {
        require_once(__DIR__ . '/fixtures/ivpeerwork_score_stub.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [$instancea, $contexta, $itema] = $this->create_activity((int) $course->id);
        [$instanceb] = $this->create_activity((int) $course->id);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        [$completiona, $loga] = $this->seed($instancea, $contexta, $itema, (int) $learner->id);
        $straylog = $this->add_log((int) $instanceb->id, (int) $itema->id, 0, (int) $learner->id);

        \interactivevideo_util::delete_completion_data($completiona, (int) $itema->id, (int) $learner->id, $contexta->id);

        // Control: the hook ran and saw the own log, so the absence below is a filter, not silence.
        $this->assertSame([[$loga]], \local_ivpeerwork\score::$logidsseen);
        $this->assertNotContains($straylog, \local_ivpeerwork\score::$logidsseen[0]);
    }

    /**
     * A save labelled peerwork resyncs no score unless the stored interaction is one.
     *
     * The control is the precondition: the hook is armed and the save went through, so the label
     * alone would have been enough had it still decided.
     *
     * @runInSeparateProcess
     * @return void
     */
    public function test_a_forged_peerwork_label_resyncs_no_score(): void {
        global $DB;
        require_once(__DIR__ . '/fixtures/ivpeerwork_score_stub.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        [$instance, , $item] = $this->create_activity((int) $course->id);
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($learner);

        \interactivevideo_util::save_progress(
            $instance->id,
            $learner->id,
            json_encode([]),
            json_encode(['id' => $item->id, 'hasDetails' => true]),
            true,
            'peerwork',
            'log detail text',
            0,
            0,
            0,
            0,
            0,
            true,
            0
        );

        $this->assertTrue(class_exists(\local_ivpeerwork\score::class));
        $this->assertSame('richtext', $DB->get_field('interactivevideo_items', 'type', ['id' => $item->id]));
        $completed = json_decode((string) $DB->get_field(
            'interactivevideo_completion',
            'completeditems',
            ['cmid' => $instance->id, 'userid' => $learner->id]
        ));
        $this->assertContains((string) $item->id, array_map('strval', $completed), 'the save did not go through');
        $this->assertSame([], \local_ivpeerwork\score::$synced, 'a posted type resynced a peer-review score');
    }
}
