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
 * Tests that deleting progress takes the grade and the XP with it.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->libdir . '/gradelib.php');

/**
 * Deleted progress leaves no grade, and a cleared interaction leaves no XP behind the stored-XP floor.
 *
 * The stored XP is a floor in save_progress() and interactivevideo_get_user_grades(), because details
 * written by the reconciler or by old versions carry no xp of their own. A deletion has to lower that
 * floor by what the cleared interaction was worth, and by nothing more.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'delete_progress_by_id')]
#[CoversMethod(\interactivevideo_util::class, 'delete_progress_by_ids')]
#[CoversMethod(\interactivevideo_util::class, 'delete_completion_data')]
#[CoversFunction('interactivevideo_get_user_grades')]
final class progress_deletion_grade_test extends \advanced_testcase {
    /**
     * A graded activity (grade 100) with interactions worth 10 and 20 XP.
     *
     * @return array [course, instance, context, item worth 10, item worth 20]
     */
    private function setup_activity(): array {
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $instance = $generator->create_instance(['course' => $course->id, 'grade' => 100]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        $ten = $generator->create_item($instance, ['xp' => 10, 'timestamp' => 5]);
        $twenty = $generator->create_item($instance, ['xp' => 20, 'timestamp' => 10]);

        return [$course, $instance, \context_module::instance($cm->id), $ten, $twenty];
    }

    /**
     * Mark one interaction done as the learner would.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The learner.
     * @param \stdClass $item The interaction.
     * @return \stdClass The saved progress record.
     */
    private function complete(\stdClass $instance, int $userid, \stdClass $item): \stdClass {
        return \interactivevideo_util::save_progress(
            $instance->id,
            $userid,
            '[]',
            json_encode(['id' => $item->id, 'hasDetails' => false]),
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
    }

    /**
     * The gradebook grade of a user, or null.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The user.
     * @return float|null
     */
    private function gradebook_grade(\stdClass $instance, int $userid): ?float {
        $grades = grade_get_grades($instance->course, 'mod', 'interactivevideo', $instance->id, $userid);
        $grade = $grades->items[0]->grades[$userid]->grade ?? null;

        return $grade === null ? null : (float) $grade;
    }

    /**
     * The stored completion row of a learner.
     *
     * @param \stdClass $instance The instance.
     * @param int $userid The learner.
     * @return \stdClass
     */
    private function completion(\stdClass $instance, int $userid): \stdClass {
        global $DB;

        return $DB->get_record('interactivevideo_completion', ['cmid' => $instance->id, 'userid' => $userid], '*', MUST_EXIST);
    }

    /**
     * Deleting one learner's progress clears their grade and leaves a peer's.
     */
    public function test_deleting_progress_clears_the_grade(): void {
        $this->resetAfterTest();
        [$course, $instance, $context, $ten, $twenty] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $peer = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $this->complete($instance, $student->id, $ten);
        $record = $this->complete($instance, $student->id, $twenty);
        $this->setUser($peer);
        $this->complete($instance, $peer->id, $ten);

        // Control: the grade is there before the deletion.
        $this->assertEqualsWithDelta(100.0, $this->gradebook_grade($instance, $student->id), 0.01);

        $this->setAdminUser();
        \interactivevideo_util::delete_progress_by_id($context->id, $record->id, $course->id, $instance->id);

        $this->assertNull($this->gradebook_grade($instance, $student->id));
        $this->assertEqualsWithDelta(33.33, $this->gradebook_grade($instance, $peer->id), 0.01, 'a peer grade was touched');
    }

    /**
     * The batch deletion clears every owner's grade.
     */
    public function test_batch_deletion_clears_every_owners_grade(): void {
        $this->resetAfterTest();
        [$course, $instance, $context, $ten] = $this->setup_activity();
        $one = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $two = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($one);
        $recordone = $this->complete($instance, $one->id, $ten);
        $this->setUser($two);
        $recordtwo = $this->complete($instance, $two->id, $ten);

        // Control: both grades exist before the deletion.
        $this->assertEqualsWithDelta(33.33, $this->gradebook_grade($instance, $one->id), 0.01);
        $this->assertEqualsWithDelta(33.33, $this->gradebook_grade($instance, $two->id), 0.01);

        $this->setAdminUser();
        \interactivevideo_util::delete_progress_by_ids($context->id, [$recordone->id, $recordtwo->id], $course->id, $instance->id);

        $this->assertNull($this->gradebook_grade($instance, $one->id));
        $this->assertNull($this->gradebook_grade($instance, $two->id));
    }

    /**
     * Clearing one interaction takes its XP off the row and the grade, through every floor.
     *
     * The other interaction's XP stays, and neither the learner's next save, the gradebook recompute nor
     * the reconciler brings the cleared XP back.
     */
    public function test_clearing_one_interaction_drops_its_xp(): void {
        $this->resetAfterTest();
        [$course, $instance, $context, $ten, $twenty] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $this->complete($instance, $student->id, $ten);
        $record = $this->complete($instance, $student->id, $twenty);
        $this->assertEqualsWithDelta(30.0, (float) $record->xp, 0.001);

        $this->setAdminUser();
        \interactivevideo_util::delete_completion_data($record->id, $ten->id, $student->id, $context->id);

        $this->assertEqualsWithDelta(20.0, (float) $this->completion($instance, $student->id)->xp, 0.001);
        $this->assertEqualsWithDelta(66.67, $this->gradebook_grade($instance, $student->id), 0.01);

        // The learner's next mark-done is floored against the stored XP, which must be the lowered one.
        $this->setUser($student);
        $this->complete($instance, $student->id, $twenty);
        $this->assertEqualsWithDelta(20.0, (float) $this->completion($instance, $student->id)->xp, 0.001);

        // The gradebook recompute takes the higher of the stored XP and the details.
        $instancerow = $this->get_instance_row($instance);
        $grades = interactivevideo_get_user_grades($instancerow, $student->id);
        $this->assertEqualsWithDelta(66.67, (float) $grades[$student->id]->rawgrade, 0.01);

        \interactivevideo_util::reconcile_completion_from_log(0, false);
        $this->assertEqualsWithDelta(20.0, (float) $this->completion($instance, $student->id)->xp, 0.001);
    }

    /**
     * On a row whose details carry no xp, clearing one interaction takes only that interaction's worth.
     */
    public function test_clearing_one_interaction_of_a_legacy_row_keeps_the_others_xp(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $context, $ten, $twenty] = $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $recordid = $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $instance->id,
            'userid' => $student->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'xp' => 30,
            'completeditems' => json_encode([(string) $ten->id, (string) $twenty->id]),
            'completionpercentage' => 100,
            'completiondetails' => json_encode([
                json_encode(['id' => $ten->id, 'hasDetails' => true]),
                json_encode(['id' => $twenty->id, 'hasDetails' => true]),
            ]),
        ]);

        $this->setAdminUser();
        \interactivevideo_util::delete_completion_data($recordid, $ten->id, $student->id, $context->id);

        $this->assertEqualsWithDelta(20.0, (float) $this->completion($instance, $student->id)->xp, 0.001);
        $this->assertEqualsWithDelta(66.67, $this->gradebook_grade($instance, $student->id), 0.01);
    }

    /**
     * The reconciler's XP floor does not give back what a teacher cleared from a legacy row.
     *
     * The floor holds the stored XP against details without an xp, so it is only safe because the clear lowers
     * the stored XP itself. The reconciler has work to do here (a third interaction to put back from its log),
     * so it writes the row; the cleared interaction's 10 stays off the total, and the repaired one's 5 is not
     * added on top of a stored total that may already count it.
     */
    public function test_a_log_repair_after_a_clear_keeps_the_xp_lowered(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $instance, $context, $ten, $twenty] = $this->setup_activity();
        $five = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($instance, ['xp' => 5, 'timestamp' => 15]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $recordid = $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $instance->id,
            'userid' => $student->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'xp' => 30,
            'completeditems' => json_encode([(string) $ten->id, (string) $twenty->id]),
            'completionpercentage' => 67,
            'completiondetails' => json_encode([
                json_encode(['id' => $ten->id, 'hasDetails' => true]),
                json_encode(['id' => $twenty->id, 'hasDetails' => true]),
                json_encode(['id' => $five->id, 'hasDetails' => true, 'xp' => 5, 'timecompleted' => 1700000000000]),
            ]),
        ]);
        foreach ([$ten, $five] as $item) {
            $DB->insert_record('interactivevideo_log', (object) [
                'userid' => $student->id,
                'cmid' => $instance->id,
                'annotationid' => $item->id,
                'completionid' => $recordid,
                'timecreated' => time(),
                'timemodified' => time(),
                'text1' => '',
            ]);
        }

        $this->setAdminUser();
        \interactivevideo_util::delete_completion_data($recordid, $ten->id, $student->id, $context->id);
        $this->assertEqualsWithDelta(20.0, (float) $this->completion($instance, $student->id)->xp, 0.001);

        \interactivevideo_util::reconcile_completion_from_log(0, false);

        $row = $this->completion($instance, $student->id);
        $this->assertEqualsCanonicalizing(
            [(string) $twenty->id, (string) $five->id],
            json_decode($row->completeditems),
            'control: the reconciler put the logged interaction back and not the cleared one'
        );
        $this->assertEqualsWithDelta(20.0, (float) $row->xp, 0.001, 'the cleared interaction\'s XP came back');
    }

    /**
     * The instance row as the gradebook callbacks receive it.
     *
     * @param \stdClass $instance The instance.
     * @return \stdClass
     */
    private function get_instance_row(\stdClass $instance): \stdClass {
        global $DB;

        return $DB->get_record('interactivevideo', ['id' => $instance->id], '*', MUST_EXIST);
    }
}
