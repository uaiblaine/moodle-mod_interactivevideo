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

use mod_interactivevideo\tests\fixtures\racing_lock_factory;
use mod_interactivevideo\tests\fixtures\recording_lock_factory;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once(__DIR__ . '/fixtures/recording_lock_factory.php');
require_once(__DIR__ . '/fixtures/racing_lock_factory.php');

/**
 * A teacher's change to a completion row whose row another request deleted while this one waited for the lock.
 *
 * The racing lock factory deletes the row as the lock is granted, standing for a progress deletion that held the
 * lock first. Each test's control is the same call with nothing racing it, which changes the row.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversMethod(\interactivevideo_util::class, 'delete_completion_data')]
#[CoversMethod(\interactivevideo_util::class, 'override_completion_xp')]
final class completion_row_vanished_test extends \advanced_testcase {
    /** @var \stdClass The activity. */
    private $instance;

    /** @var \context_module Its module context. */
    private $context;

    /** @var \stdClass Its one interaction, worth 10 XP. */
    private $item;

    /** @var \stdClass The learner. */
    private $learner;

    /**
     * An activity with one interaction, the lock factory that races, and the admin acting.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->lock_factory = '\\' . racing_lock_factory::class;
        recording_lock_factory::reset();
        racing_lock_factory::while_waiting(null);

        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $this->instance = $generator->create_instance(['course' => $course->id, 'grade' => 100]);
        $cm = get_coursemodule_from_instance('interactivevideo', $this->instance->id, 0, false, MUST_EXIST);
        $this->context = \context_module::instance($cm->id);
        $this->item = $generator->create_item($this->instance, ['xp' => 10]);
        $this->learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
    }

    /**
     * Stop racing whatever a test left behind.
     *
     * @return void
     */
    protected function tearDown(): void {
        racing_lock_factory::while_waiting(null);
        parent::tearDown();
    }

    /**
     * A completion row with the interaction done.
     *
     * @return int The row id.
     */
    private function seed(): int {
        global $DB;
        return (int) $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $this->instance->id,
            'userid' => $this->learner->id,
            'timecreated' => time(),
            'timecompleted' => 0,
            'completeditems' => json_encode([(string) $this->item->id]),
            'completiondetails' => json_encode([json_encode(['id' => $this->item->id, 'xp' => 10])]),
            'completionpercentage' => 100,
            'xp' => 10,
        ]);
    }

    /**
     * Delete the row as the next lock is granted.
     *
     * @param int $completionid The row.
     * @return void
     */
    private function delete_while_waiting(int $completionid): void {
        racing_lock_factory::while_waiting(function () use ($completionid) {
            global $DB;
            $DB->delete_records('interactivevideo_completion', ['id' => $completionid]);
        });
    }

    /**
     * Clearing an interaction of a row that is gone reports it, and writes nothing.
     *
     * Change that must make it fail: drop the check after the read under the lock, which then reads
     * properties of false.
     *
     * @return void
     */
    public function test_clearing_an_interaction_of_a_vanished_row(): void {
        global $DB;
        $control = $this->seed();
        \interactivevideo_util::delete_completion_data($control, (int) $this->item->id, 0, $this->context->id);
        $this->assertSame('[]', $DB->get_field('interactivevideo_completion', 'completeditems', ['id' => $control]), 'control');
        $DB->delete_records('interactivevideo_completion', ['id' => $control]);

        $completionid = $this->seed();
        $this->delete_while_waiting($completionid);
        try {
            \interactivevideo_util::delete_completion_data($completionid, (int) $this->item->id, 0, $this->context->id);
            $this->fail('a vanished row was cleared');
        } catch (\moodle_exception $e) {
            $this->assertSame('completionrecordnotfound', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['userid' => $this->learner->id]));
    }

    /**
     * Overriding the XP of a row that is gone answers with the error the endpoint already gives for a missing row.
     *
     * Change that must make it fail: drop the check after the read under the lock.
     *
     * @return void
     */
    public function test_overriding_the_xp_of_a_vanished_row(): void {
        global $DB;
        $control = $this->seed();
        $answer = json_decode(\interactivevideo_util::override_completion_xp(
            $control,
            $this->item->id,
            $this->learner->id,
            $this->context->id,
            4
        ), true);
        $this->assertArrayNotHasKey('error', (array) $answer, 'control');
        $this->assertEquals(4, $DB->get_field('interactivevideo_completion', 'xp', ['id' => $control]), 'control');
        $DB->delete_records('interactivevideo_completion', ['id' => $control]);

        $completionid = $this->seed();
        $this->delete_while_waiting($completionid);
        $answer = json_decode(\interactivevideo_util::override_completion_xp(
            $completionid,
            $this->item->id,
            $this->learner->id,
            $this->context->id,
            4
        ), true);

        $this->assertSame(get_string('completionrecordnotfound', 'mod_interactivevideo'), $answer['error'] ?? null);
        $this->assertFalse($DB->record_exists('interactivevideo_completion', ['userid' => $this->learner->id]));
    }
}
