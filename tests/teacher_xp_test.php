<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace mod_interactivevideo;

use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once(__DIR__ . '/fixtures/servergraded_contenttype.php');

/**
 * The XP a teacher gives an interaction stands, and takes nothing from the learner's other interactions.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'save_progress')]
#[CoversMethod(\interactivevideo_util::class, 'record_graded_completion')]
#[CoversMethod(\interactivevideo_util::class, 'delete_completion_data')]
#[CoversMethod(\interactivevideo_util::class, 'override_completion_xp')]
final class teacher_xp_test extends \advanced_testcase {
    /** @var \stdClass The activity, graded out of 100. */
    private $instance;

    /** @var \context_module Its context. */
    private $context;

    /** @var \stdClass The learner. */
    private $student;

    /** @var \stdClass The teacher. */
    private $teacher;

    /**
     * An activity, a teacher and a learner.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->instance = $generator->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $course->id, 'grade' => 100]);
        $this->context = \context_module::instance($this->instance->cmid);
        $this->student = $generator->create_and_enrol($course, 'student');
        $this->teacher = $generator->create_and_enrol($course, 'editingteacher');
    }

    /**
     * An interaction worth 10 XP.
     *
     * @param array $record Other columns.
     * @return \stdClass
     */
    private function item(array $record = []): \stdClass {
        return $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_item($this->instance, $record + ['xp' => 10, 'completiontracking' => 'completepass']);
    }

    /**
     * Save one interaction as the learner's browser posts it.
     *
     * @param \stdClass $item The interaction.
     * @param float $xp The posted XP.
     * @param bool $markdone False to take the completion back.
     * @param array $extra Further keys of the posted detail.
     * @return void
     */
    private function save(\stdClass $item, float $xp, bool $markdone = true, array $extra = []): void {
        $this->setUser($this->student);
        \interactivevideo_util::save_progress(
            $this->instance->id,
            $this->student->id,
            '[]',
            json_encode(['id' => (string) $item->id, 'xp' => $xp] + $extra),
            $markdone,
            'richtext'
        );
    }

    /**
     * Set an interaction's XP as the teacher does in the report.
     *
     * @param \stdClass $item The interaction.
     * @param float $xp The XP.
     * @return void
     */
    private function override(\stdClass $item, float $xp): void {
        $this->setUser($this->teacher);
        $result = json_decode(\interactivevideo_util::override_completion_xp(
            $this->row()->id,
            $item->id,
            $this->student->id,
            $this->context->id,
            $xp
        ));
        $this->assertObjectNotHasProperty('error', $result, 'precondition: the override was accepted');
    }

    /**
     * The learner's row.
     *
     * @return \stdClass
     */
    private function row(): \stdClass {
        global $DB;
        return $DB->get_record(
            'interactivevideo_completion',
            ['cmid' => $this->instance->id, 'userid' => $this->student->id],
            '*',
            MUST_EXIST
        );
    }

    /**
     * The stored detail of an interaction.
     *
     * @param \stdClass $item The interaction.
     * @return \stdClass|null
     */
    private function detail(\stdClass $item): ?\stdClass {
        foreach (json_decode($this->row()->completiondetails) as $entry) {
            $detail = json_decode($entry);
            if ((int) $detail->id === (int) $item->id) {
                return $detail;
            }
        }
        return null;
    }

    /**
     * The learner's grade in the gradebook.
     *
     * @return float|null
     */
    private function grade(): ?float {
        $grades = grade_get_grades($this->instance->course, 'mod', 'interactivevideo', $this->instance->id, $this->student->id);
        $grade = $grades->items[0]->grades[$this->student->id]->grade ?? null;
        return $grade === null ? null : (float) $grade;
    }

    /**
     * A later save of the interaction keeps the teacher's XP, whether it carries more or less.
     */
    public function test_a_later_save_keeps_the_teachers_xp(): void {
        $item = $this->item();
        $other = $this->item(['timestamp' => 5]);
        $this->save($item, 10);
        $this->override($item, 2);
        $this->assertEqualsWithDelta(10.0, $this->grade(), 0.01, 'precondition');

        foreach ([10, 0] as $posted) {
            $this->save($item, $posted);
            $this->assertEquals(2, $this->detail($item)->xp);
            $this->assertEqualsWithDelta(0.2, $this->detail($item)->percent, 0.001);
            $this->assertTrue($this->detail($item)->xpOverridden);
            $this->assertEquals(2, (float) $this->row()->xp);
            $this->assertEqualsWithDelta(10.0, $this->grade(), 0.01);
        }

        // Control: an interaction no teacher graded still takes the learner's better score.
        $this->save($other, 3);
        $this->save($other, 10);
        $this->assertEquals(10, $this->detail($other)->xp);
        $this->assertEquals(12, (float) $this->row()->xp);
    }

    /**
     * Taking the completion back and doing the interaction again does not restore the full score.
     */
    public function test_an_unmark_does_not_undo_the_teachers_xp(): void {
        $item = $this->item(['completiontracking' => 'manual']);
        $other = $this->item(['completiontracking' => 'manual', 'timestamp' => 5]);
        $this->save($item, 10);
        $this->save($other, 10);
        $this->override($item, 2);

        $this->save($item, 0, false);
        $this->save($other, 0, false);
        $this->assertEquals(0, (float) $this->row()->xp, 'the withdrawn interactions earn nothing');
        $this->assertSame([], json_decode($this->row()->completeditems));
        $this->assertNull($this->detail($other), 'control: without a teacher\'s XP the detail just goes');

        $this->save($item, 10);
        $this->assertEquals(2, $this->detail($item)->xp);
        $this->assertTrue($this->detail($item)->xpOverridden);
        $this->save($other, 10);
        $this->assertEquals(12, (float) $this->row()->xp, 'control: the other interaction is worth its XP again');
    }

    /**
     * The learner's own clear keeps the teacher's XP for the next attempt; the teacher's clear removes it.
     */
    public function test_an_own_clear_does_not_undo_the_teachers_xp_and_a_teachers_does(): void {
        $item = $this->item();
        $this->save($item, 10);
        $this->override($item, 2);

        $this->setUser($this->student);
        \interactivevideo_util::delete_completion_data($this->row()->id, $item->id, $this->student->id, $this->context->id);
        $this->assertEquals(0, (float) $this->row()->xp);
        $this->assertNull($this->grade());
        $this->save($item, 10);
        $this->assertEquals(2, (float) $this->row()->xp);

        $this->setUser($this->teacher);
        \interactivevideo_util::delete_completion_data($this->row()->id, $item->id, $this->student->id, $this->context->id);
        $this->save($item, 10);
        $this->assertEquals(10, (float) $this->row()->xp, 'control: the teacher started the interaction over');
    }

    /**
     * An interaction worth 10 XP whose content type is graded on the server.
     *
     * @param string $tracking What completes it.
     * @param int $timestamp Where it is in the video.
     * @return \stdClass
     */
    private function graded_item(string $tracking, int $timestamp): \stdClass {
        $enabled = explode(',', (string) get_config('mod_interactivevideo', 'enablecontenttypes'));
        $enabled[] = 'ivtestfixture_graded';
        set_config('enablecontenttypes', implode(',', array_unique($enabled)), 'mod_interactivevideo');
        return $this->item(['type' => 'testgraded', 'completiontracking' => $tracking, 'timestamp' => $timestamp]);
    }

    /**
     * Record what a server-graded type's grader judged.
     *
     * @param \stdClass $item The interaction.
     * @param float|null $xp The XP earned, or null to withdraw the completion.
     * @param bool $replace Whether it replaces the result on record.
     * @return void
     */
    private function judge(\stdClass $item, ?float $xp, bool $replace = false): void {
        \interactivevideo_util::record_graded_completion(
            (int) $this->instance->id,
            (int) $this->student->id,
            (int) $item->id,
            $xp === null ? [] : ['xp' => $xp],
            '{}',
            $xp !== null,
            $replace
        );
    }

    /**
     * A failed retake ends the teacher's XP as a passing one does: the pass after it counts for what it scored.
     */
    public function test_a_failed_graded_retake_ends_the_teachers_xp(): void {
        $scored = $this->graded_item('completepass', 5);
        $direct = $this->graded_item('completepass', 9);
        $byhand = $this->graded_item('manual', 13);
        foreach ([$scored, $direct, $byhand] as $item) {
            $this->judge($item, 10);
            $this->override($item, 2);
        }
        $this->judge($direct, 9, true);
        $this->assertEquals(9, $this->detail($direct)->xp, 'control: a passing retake replaces the teacher\'s XP');

        // The grader withdraws the completion for the failed attempt, then records the next one as a first result.
        $this->judge($scored, null);
        $this->assertNull($this->detail($scored), 'nothing is kept of the judged result');
        $this->judge($scored, 10);
        $this->assertEquals(10, $this->detail($scored)->xp);
        $this->assertObjectNotHasProperty('xpOverridden', $this->detail($scored));

        // Control: marked done by hand, the learner took it back themselves, and the teacher's XP stands.
        $this->judge($byhand, null);
        $this->judge($byhand, 10);
        $this->assertEquals(2, $this->detail($byhand)->xp);
        $this->assertEquals(21, (float) $this->row()->xp);
    }

    /**
     * What a withdrawn interaction keeps of the teacher's XP never exceeds what it is worth by then.
     */
    public function test_the_kept_xp_is_bounded_by_the_interactions_worth(): void {
        global $DB;
        $item = $this->item();
        $this->save($item, 10);
        $this->override($item, 8);
        $this->setUser($this->student);
        \interactivevideo_util::delete_completion_data($this->row()->id, $item->id, $this->student->id, $this->context->id);
        $DB->set_field('interactivevideo_items', 'xp', 5, ['id' => $item->id]);
        \interactivevideo_util::invalidate_items_cache($this->instance->id);

        $this->save($item, 5);
        $this->assertEquals(5, (float) $this->row()->xp);
        $this->assertTrue($this->detail($item)->xpOverridden, 'control: the kept XP was applied');
    }

    /**
     * A teacher's partial XP stays the same share of an interaction worth less by then, whatever the learner does.
     */
    public function test_the_kept_xp_keeps_its_share_of_a_lowered_worth(): void {
        global $DB;
        $item = $this->item();
        $this->save($item, 10);
        $this->override($item, 8);
        $grade = function (): float {
            $grades = grade_get_grades($this->instance->course, 'mod', 'interactivevideo', $this->instance->id, $this->student->id);
            return (float) $grades->items[0]->grades[$this->student->id]->grade;
        };
        $this->assertEqualsWithDelta(80.0, $grade(), 0.01, 'control: 8 of 10');
        $DB->set_field('interactivevideo_items', 'xp', 5, ['id' => $item->id]);
        \interactivevideo_util::invalidate_items_cache($this->instance->id);

        $this->save($item, 5);
        $this->assertEqualsWithDelta(80.0, $grade(), 0.01, 'saved again');

        \interactivevideo_util::delete_completion_data($this->row()->id, $item->id, $this->student->id, $this->context->id);
        $this->assertEqualsWithDelta(0.0, $grade(), 0.01, 'control: cleared');
        $this->save($item, 5);
        $this->assertEqualsWithDelta(80.0, $grade(), 0.01, 'cleared by the learner and done again');

        $DB->set_field('interactivevideo_items', 'completiontracking', 'manual', ['id' => $item->id]);
        \interactivevideo_util::invalidate_items_cache($this->instance->id);
        $this->save($item, 5, false);
        $this->assertEqualsWithDelta(0.0, $grade(), 0.01, 'control: taken back');
        $this->save($item, 5);
        $this->assertEqualsWithDelta(80.0, $grade(), 0.01, 'taken back and done again');
        $this->assertTrue($this->detail($item)->xpOverridden, 'control: the kept XP was applied');
    }

    /**
     * The browser cannot send the marks of an override.
     */
    public function test_a_posted_override_mark_is_dropped(): void {
        $item = $this->item();
        $this->save($item, 4, true, [
            'xpOverridden' => true, 'overriddenXp' => 10, 'overriddenPercent' => 1, 'duration' => 7,
        ]);
        $this->assertObjectNotHasProperty('xpOverridden', $this->detail($item));
        $this->assertObjectNotHasProperty('overriddenXp', $this->detail($item));
        $this->assertObjectNotHasProperty('overriddenPercent', $this->detail($item));
        $this->assertEquals(7, $this->detail($item)->duration, 'control: the rest of the detail is stored');
        $this->save($item, 9);
        $this->assertEquals(9, $this->detail($item)->xp, 'control: nothing holds the learner\'s own score');
    }

    /**
     * Changing one interaction's XP leaves what details without an xp are worth in the total.
     */
    public function test_an_override_keeps_the_xp_of_details_that_carry_none(): void {
        global $DB;
        $items = [$this->item(), $this->item(['timestamp' => 5]), $this->item(['timestamp' => 9])];
        $this->save($items[2], 10);
        $DB->update_record('interactivevideo_completion', (object) [
            'id' => $this->row()->id,
            'xp' => 30,
            'completeditems' => json_encode(array_map(fn($item) => (string) $item->id, $items)),
            'completiondetails' => json_encode([
                json_encode(['id' => $items[0]->id]),
                json_encode(['id' => $items[1]->id]),
                json_encode(['id' => $items[2]->id, 'xp' => 10]),
            ]),
        ]);

        $sink = $this->redirectEvents();
        $this->override($items[2], 8);
        $this->assertEquals(28, (float) $this->row()->xp);
        $this->assertEqualsWithDelta(93.33, $this->grade(), 0.01);

        // A detail without an xp is charged what the interaction is worth, and the event says so.
        $this->override($items[0], 1);
        $this->assertEquals(19, (float) $this->row()->xp);
        $events = array_values(array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof \mod_interactivevideo\event\xp_overridden
        ));
        $this->assertEquals([10, 10], array_map(fn($event) => $event->other['oldxp'], $events));
    }
}
