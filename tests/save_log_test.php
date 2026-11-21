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

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');

/**
 * Tests that interaction logs are written only for the caller and only to known columns.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2024 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'save_log')]
#[CoversMethod(\interactivevideo_util::class, 'resolve_target_userid')]
final class save_log_test extends \advanced_testcase {
    /**
     * Build a course with an activity and one interaction.
     *
     * @return array [course, instance, cm, context, item]
     */
    private function setup_activity(): array {
        $course = $this->getDataGenerator()->create_course();
        $gen = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $gen->create_instance(['course' => $course->id]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $item = $gen->create_item($instance, ['xp' => 10]);

        return [$course, $instance, $cm, $context, $item];
    }

    /**
     * A learner writing their own log stores exactly the known columns.
     */
    public function test_own_log_round_trips(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , , $item] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $completionid = $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $instance->id, 'userid' => $student->id, 'timecreated' => time(),
            'timecompleted' => 0, 'completeditems' => '[]', 'completiondetails' => '[]',
            'completionpercentage' => 0, 'xp' => 0,
        ]);

        // The shape ivquiz sends.
        $log = \interactivevideo_util::save_log(
            $student->id,
            $item->id,
            $instance->id,
            json_encode(['text1' => 'my answer', 'char1' => 'quiz', 'completionid' => $completionid]),
            \context_module::instance(
                get_coursemodule_from_instance('interactivevideo', $instance->id)->id
            )->id,
            0
        );

        $stored = $DB->get_record('interactivevideo_log', ['id' => $log->id]);
        $this->assertEquals('my answer', $stored->text1);
        $this->assertEquals('quiz', $stored->char1);
        $this->assertEquals($completionid, $stored->completionid);
        $this->assertEquals($student->id, $stored->userid);
        $this->assertEquals($instance->id, $stored->cmid);
        $this->assertEquals($item->id, $stored->annotationid);
    }

    /**
     * Columns the caller does not own cannot be set from the payload.
     */
    public function test_server_controlled_columns_are_not_client_writable(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , , $item] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $peer = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $contextid = \context_module::instance(
            get_coursemodule_from_instance('interactivevideo', $instance->id)->id
        )->id;

        $log = \interactivevideo_util::save_log(
            $student->id,
            $item->id,
            $instance->id,
            json_encode([
                'text1' => 'ok',
                'userid' => $peer->id,
                'cmid' => 999999,
                'annotationid' => 888888,
                'timecreated' => 1,
                'notacolumn' => 'x',
            ]),
            $contextid,
            0
        );

        $stored = $DB->get_record('interactivevideo_log', ['id' => $log->id]);
        $this->assertEquals($student->id, $stored->userid, 'userid must come from the caller');
        $this->assertEquals($instance->id, $stored->cmid);
        $this->assertEquals($item->id, $stored->annotationid);
        $this->assertGreaterThan(1, $stored->timecreated);
        // Uses property_exists() rather than assertObjectNotHasProperty(), which is PHPUnit 10+
        // while the oldest supported Moodle ships PHPUnit 9.5.
        $this->assertFalse(property_exists($stored, 'notacolumn'));
    }

    /**
     * A row id in the payload cannot redirect the write at an existing row.
     *
     * Moodle's DML already drops a supplied id on insert and forces it on update, so this
     * locks in behaviour rather than covering a gap; the column allow list is defence in
     * depth against a future column becoming client-writable by default.
     */
    public function test_row_id_is_not_client_writable(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , , $item] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $victim = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $contextid = \context_module::instance(
            get_coursemodule_from_instance('interactivevideo', $instance->id)->id
        )->id;

        $victimlog = $DB->insert_record('interactivevideo_log', (object) [
            'userid' => $victim->id, 'cmid' => $instance->id, 'annotationid' => $item->id,
            'completionid' => 0, 'char1' => 'quiz', 'text1' => 'victim answer',
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $this->setUser($student);
        \interactivevideo_util::save_log(
            $student->id,
            $item->id,
            $instance->id,
            json_encode(['id' => $victimlog, 'text1' => 'overwritten']),
            $contextid,
            1
        );

        $this->assertEquals(
            'victim answer',
            $DB->get_field('interactivevideo_log', 'text1', ['id' => $victimlog]),
            'A supplied row id must not redirect the write'
        );
    }

    /**
     * A completion record belonging to somebody else is never the one the row is keyed to.
     *
     * save_log never reads the payload's completionid: it resolves the caller's own completion row
     * from (cmid, userid) under the completion lock, which also covers a stale id of the caller's own.
     * So the test asserts the stored value, not an exception. See \interactivevideo_util::save_log().
     */
    public function test_foreign_completionid_never_reaches_the_row(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , , $item] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $victim = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $victimcompletion = $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $instance->id, 'userid' => $victim->id, 'timecreated' => time(),
            'timecompleted' => 0, 'completeditems' => '[]', 'completiondetails' => '[]',
            'completionpercentage' => 0, 'xp' => 0,
        ]);
        $contextid = \context_module::instance(
            get_coursemodule_from_instance('interactivevideo', $instance->id)->id
        )->id;

        $log = \interactivevideo_util::save_log(
            $student->id,
            $item->id,
            $instance->id,
            json_encode(['text1' => 'x', 'completionid' => $victimcompletion]),
            $contextid,
            0
        );

        $own = $DB->get_record('interactivevideo_completion', [
            'cmid' => $instance->id,
            'userid' => $student->id,
        ], 'id', MUST_EXIST);
        $stored = $DB->get_record('interactivevideo_log', ['id' => $log->id], '*', MUST_EXIST);

        $this->assertGreaterThan(0, (int) $own->id, 'the caller has no completion row to be keyed to');
        $this->assertNotEquals((int) $victimcompletion, (int) $own->id);
        $this->assertEquals((int) $own->id, (int) $stored->completionid, 'the log was keyed to a foreign completion');
        $this->assertNotEquals((int) $victimcompletion, (int) $stored->completionid);
    }

    /**
     * The guest account writes no log: every guest is that one account, so the row would be shared.
     *
     * The control is the learner's save of the same payload, which is written.
     */
    public function test_guest_log_refused(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , $context, $item] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $payload = json_encode(['text1' => 'draft']);

        $this->setUser($student);
        $log = \interactivevideo_util::save_log($student->id, $item->id, $instance->id, $payload, $context->id, 1);
        $this->assertTrue($DB->record_exists('interactivevideo_log', ['id' => $log->id]), 'control: a learner writes');

        $this->setGuestUser();
        $guestid = (int) guest_user()->id;
        try {
            \interactivevideo_util::save_log($guestid, $item->id, $instance->id, $payload, $context->id, 1);
            $this->fail('a guest wrote a log');
        } catch (\moodle_exception $e) {
            $this->assertSame('guestsarenotallowed', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('interactivevideo_log', ['userid' => $guestid]));
    }

    /**
     * A replace keeps the row's creation time and moves only its modification time.
     *
     * Change that must make it fail: write timecreated on the update again.
     */
    public function test_replace_keeps_timecreated(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, , $context, $item] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $first = \interactivevideo_util::save_log(
            $student->id,
            $item->id,
            $instance->id,
            json_encode(['text1' => 'first']),
            $context->id,
            1
        );
        $DB->update_record('interactivevideo_log', (object) ['id' => $first->id, 'timecreated' => 1000, 'timemodified' => 1000]);

        $second = \interactivevideo_util::save_log(
            $student->id,
            $item->id,
            $instance->id,
            json_encode(['text1' => 'second']),
            $context->id,
            1
        );

        $this->assertEquals($first->id, $second->id, 'control: the replace updated the same row');
        $stored = $DB->get_record('interactivevideo_log', ['id' => $first->id]);
        $this->assertSame('second', $stored->text1);
        $this->assertEquals(1000, $stored->timecreated, 'the replace rewrote when the row was created');
        $this->assertGreaterThan(1000, (int) $stored->timemodified, 'control: the modification time moved');
        $this->assertEquals(1000, $second->timecreated, 'the answer reports a creation time the row does not have');
    }

    /**
     * A learner may not write a log for a peer.
     */
    public function test_peer_userid_rejected(): void {
        $this->resetAfterTest();
        [$course, , , $context] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $peer = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);

        $this->expectException(\moodle_exception::class);
        \interactivevideo_util::resolve_target_userid($context, $peer->id);
    }

    /**
     * A teacher acting deliberately may write another learner's log.
     */
    public function test_editreport_holder_may_target_another_user(): void {
        $this->resetAfterTest();
        [$course, , , $context] = $this->setup_activity();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($teacher);

        $this->assertEquals($student->id, \interactivevideo_util::resolve_target_userid($context, $student->id));
    }

    /**
     * A log cannot claim to belong to a different activity.
     */
    public function test_foreign_instance_rejected(): void {
        $this->resetAfterTest();
        [, , , $context] = $this->setup_activity();
        [, $otherinstance] = $this->setup_activity();

        $this->expectException(\moodle_exception::class);
        \interactivevideo_util::validate_module_instance($context, $otherinstance->id);
    }
}
