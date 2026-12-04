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
 * Tests for what of a posted completion detail is stored.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * The browser's completion detail keeps its own keys, but not the ones the server's writers decide.
 *
 * The id, the completion time and the clear markers are what a merge of duplicate rows and a clear read, and
 * the XP a detail carries is what a clear takes off the stored total.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'save_progress')]
#[CoversMethod(\interactivevideo_util::class, 'delete_completion_data')]
final class completion_detail_input_test extends \advanced_testcase {
    /**
     * A graded activity with one scored interaction worth 10 XP, and a learner.
     *
     * @return array [instance, context, item, student]
     */
    private function setup_activity(): array {
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $course->id, 'grade' => 100]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        // Not manual or view, so the XP the browser reports is kept within the maximum.
        $item = $generator->create_item($instance, ['xp' => 10, 'timestamp' => 5, 'completiontracking' => 'complete']);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        return [$instance, \context_module::instance($cm->id), $item, $student];
    }

    /**
     * Save a posted detail as the player does.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The learner.
     * @param array $detail The posted detail.
     * @param bool $markdone Mark done or un-mark.
     * @return \stdClass|array The progress save_progress() returns.
     */
    private function save(\stdClass $instance, int $userid, array $detail, bool $markdone = true) {
        return \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            '[]',
            json_encode($detail + ['hasDetails' => false]),
            $markdone,
            'richtext',
            '',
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
     * The stored detail of one interaction.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The learner.
     * @param \stdClass $item The interaction.
     * @return \stdClass|null
     */
    private function stored_detail(\stdClass $instance, int $userid, \stdClass $item): ?\stdClass {
        global $DB;
        $details = json_decode((string) $DB->get_field(
            'interactivevideo_completion',
            'completiondetails',
            ['cmid' => $instance->id, 'userid' => $userid]
        ));
        foreach ((array) $details as $entry) {
            $decoded = json_decode($entry);
            if (is_object($decoded) && (string) $decoded->id === (string) $item->id) {
                return $decoded;
            }
        }
        return null;
    }

    /**
     * An id that is not a positive integer is refused; the integer is stored in the player's spelling.
     */
    public function test_the_id_must_be_a_positive_integer(): void {
        $this->resetAfterTest();
        [$instance, , $item, $student] = $this->setup_activity();
        $this->setUser($student);

        foreach ([$item->id . '.1', $item->id + 0.5, '-' . $item->id] as $id) {
            try {
                $this->save($instance, (int) $student->id, ['id' => $id, 'xp' => 10]);
                $this->fail("the id {$id} was accepted");
            } catch (\invalid_parameter_exception $e) {
                $this->assertStringContainsString('numeric id', $e->getMessage());
            }
        }
        $this->assertNull($this->stored_detail($instance, (int) $student->id, $item));

        // Control: the integer itself, posted as a number, is stored as the string the player posts.
        $this->save($instance, (int) $student->id, ['id' => (int) $item->id, 'xp' => 10]);
        $this->assertSame((string) $item->id, $this->stored_detail($instance, (int) $student->id, $item)->id);
    }

    /**
     * A completion time later than now is stored as now; an earlier one as posted; a non-numeric one not at all.
     */
    public function test_the_completion_time_is_no_later_than_now(): void {
        $this->resetAfterTest();
        [$instance, , $item, $student] = $this->setup_activity();
        $this->setUser($student);
        $userid = (int) $student->id;

        $before = (int) floor(microtime(true) * 1000);
        $this->save($instance, $userid, ['id' => $item->id, 'xp' => 10, 'timecompleted' => 99999999999999]);
        $stored = $this->stored_detail($instance, $userid, $item)->timecompleted;
        $this->assertGreaterThanOrEqual($before, $stored);
        $this->assertLessThanOrEqual((int) floor(microtime(true) * 1000), $stored);

        // Control: a time in the past is kept as the browser sent it.
        $this->save($instance, $userid, ['id' => $item->id, 'xp' => 10, 'timecompleted' => 1700000000000]);
        $this->assertEquals(1700000000000, $this->stored_detail($instance, $userid, $item)->timecompleted);

        $this->save($instance, $userid, ['id' => $item->id, 'xp' => 10, 'timecompleted' => 'soon']);
        $this->assertObjectNotHasProperty('timecompleted', $this->stored_detail($instance, $userid, $item));

        // None is added where the browser sent none: such a detail reads as in progress.
        $this->save($instance, $userid, ['id' => $item->id, 'xp' => 10]);
        $this->assertObjectNotHasProperty('timecompleted', $this->stored_detail($instance, $userid, $item));
    }

    /**
     * A posted clear marker is not stored; the type's own keys are.
     */
    public function test_a_posted_clear_marker_is_not_stored(): void {
        $this->resetAfterTest();
        [$instance, , $item, $student] = $this->setup_activity();
        $this->setUser($student);

        $this->save($instance, (int) $student->id, [
            'id' => $item->id,
            'xp' => 10,
            'deleted' => true,
            'timedeleted' => 99999999999999,
            'duration' => 1234,
        ]);

        $stored = $this->stored_detail($instance, (int) $student->id, $item);
        $this->assertObjectNotHasProperty('deleted', $stored);
        $this->assertObjectNotHasProperty('timedeleted', $stored);
        // Control: a key the server does not decide is stored as posted.
        $this->assertEquals(1234, $stored->duration);
    }

    /**
     * A guest's detail, kept in the session, is held to the same rules.
     */
    public function test_a_guests_detail_is_cleaned_too(): void {
        global $USER;
        $this->resetAfterTest();
        [$instance, , $item] = $this->setup_activity();
        $this->setGuestUser();
        $guestid = (int) $USER->id;
        \interactivevideo_util::get_progress($instance->id, $guestid);

        $progress = $this->save($instance, $guestid, [
            'id' => (int) $item->id,
            'deleted' => true,
            'timecompleted' => 99999999999999,
            'duration' => 1234,
        ]);

        $stored = json_decode(json_decode($progress['completiondetails'])[0]);
        $this->assertSame((string) $item->id, $stored->id);
        $this->assertObjectNotHasProperty('deleted', $stored);
        $this->assertLessThanOrEqual((int) floor(microtime(true) * 1000), $stored->timecompleted);
        $this->assertEquals(1234, $stored->duration);
    }

    /**
     * A later save of a completed interaction with less XP keeps the higher XP in the detail, so a clear takes it all.
     *
     * The stored total never drops on such a save, and a clear takes off what the detail says. Were the detail
     * lowered, the learner would keep the difference, and the grade, for an interaction they no longer have.
     */
    public function test_a_lower_save_then_a_clear_leaves_no_xp(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, $context, $item, $student] = $this->setup_activity();
        $userid = (int) $student->id;
        $this->setUser($student);

        $this->save($instance, $userid, ['id' => $item->id, 'xp' => 10, 'timecompleted' => 1000]);
        $record = $this->save($instance, $userid, ['id' => $item->id, 'xp' => 0, 'timecompleted' => 2000]);
        $this->assertEquals(10, (float) $record->xp);
        $detail = $this->stored_detail($instance, $userid, $item);
        $this->assertEquals(10, $detail->xp, 'the detail took the lower XP');
        $this->assertEquals(1, $detail->percent);

        $this->setAdminUser();
        \interactivevideo_util::delete_completion_data($record->id, (int) $item->id, $userid, $context->id);

        $row = $DB->get_record('interactivevideo_completion', ['id' => $record->id], '*', MUST_EXIST);
        $this->assertEquals(0, (float) $row->xp, 'the cleared interaction left XP behind');
        $grades = grade_get_grades($instance->course, 'mod', 'interactivevideo', $instance->id, $userid);
        $this->assertNull($grades->items[0]->grades[$userid]->grade);

        // Control: without the lower save the clear also leaves nothing.
        [$other, $othercontext, $otheritem, $otherstudent] = $this->setup_activity();
        $otherid = (int) $otherstudent->id;
        $this->setUser($otherstudent);
        $record = $this->save($other, $otherid, ['id' => $otheritem->id, 'xp' => 10, 'timecompleted' => 1000]);
        $this->assertEquals(10, (float) $record->xp);
        $this->setAdminUser();
        \interactivevideo_util::delete_completion_data($record->id, (int) $otheritem->id, $otherid, $othercontext->id);
        $this->assertEquals(0, (float) $DB->get_field('interactivevideo_completion', 'xp', ['id' => $record->id]));
        $grades = grade_get_grades($other->course, 'mod', 'interactivevideo', $other->id, $otherid);
        $this->assertNull($grades->items[0]->grades[$otherid]->grade);
    }

    /**
     * Only a live detail of an interaction the learner had completed keeps its XP over a lower save.
     *
     * A detail can sit beside an id missing from the completed list (a content type tracking unfinished
     * progress), and a clear leaves a tombstone; neither was counted in the stored total, so a first completion
     * stores what it reports. The control is the same lower save over a completed live detail.
     */
    public function test_only_a_completed_live_detail_keeps_its_xp(): void {
        global $DB;
        $this->resetAfterTest();
        [$instance, , $item, $student] = $this->setup_activity();
        $userid = (int) $student->id;
        $this->setUser($student);
        $id = (string) $item->id;
        $seed = function (array $completed, array $detail) use ($DB, $instance, $userid) {
            $DB->delete_records('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $userid]);
            $DB->insert_record('interactivevideo_completion', (object) [
                'cmid' => $instance->id,
                'userid' => $userid,
                'timecreated' => time(),
                'timecompleted' => 0,
                'completeditems' => json_encode($completed),
                'completiondetails' => json_encode([json_encode($detail)]),
                'completionpercentage' => 0,
                'xp' => 0,
            ]);
            \interactivevideo_util::invalidate_userprogress_cache($instance->id, $userid);
        };

        $seed([], ['id' => $id, 'xp' => 10]);
        $this->save($instance, $userid, ['id' => $id, 'xp' => 4]);
        $this->assertEquals(4, $this->stored_detail($instance, $userid, $item)->xp, 'an uncompleted detail kept its XP');

        $seed([$id], ['id' => $id, 'xp' => 10, 'deleted' => true, 'timedeleted' => 1000]);
        $this->save($instance, $userid, ['id' => $id, 'xp' => 4]);
        $this->assertEquals(4, $this->stored_detail($instance, $userid, $item)->xp, 'a tombstone kept its XP');

        // Control: a completed live detail keeps it.
        $seed([$id], ['id' => $id, 'xp' => 10]);
        $this->save($instance, $userid, ['id' => $id, 'xp' => 4]);
        $this->assertEquals(10, $this->stored_detail($instance, $userid, $item)->xp);
    }

    /**
     * A posted percentage is stored as a number from 0 to 100, or not at all.
     *
     * The analytics card prints it into a style attribute.
     *
     * Change that must make it fail: store the posted percentage as it arrived.
     */
    public function test_the_percentage_is_a_number_from_zero_to_a_hundred(): void {
        $this->resetAfterTest();
        [$instance, , $item] = $this->setup_activity();
        $stored = function ($percentage) use ($instance, $item): ?\stdClass {
            // A learner of their own for each, so no save meets a row an earlier one made.
            $student = $this->getDataGenerator()->create_and_enrol(get_course($instance->course), 'student');
            $this->setUser($student);
            $this->save($instance, (int) $student->id, ['id' => (int) $item->id, 'xp' => 10, 'percentage' => $percentage]);
            return $this->stored_detail($instance, (int) $student->id, $item);
        };

        $this->assertObjectNotHasProperty('percentage', $stored('50;background:red'));
        $this->assertSame(100, (int) $stored(250)->percentage);
        $this->assertSame(0, (int) $stored(-5)->percentage);
        $this->assertEquals(42.5, $stored('42.5')->percentage, 'control: a number is kept');
    }
}
