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

use mod_interactivevideo\local\reconciler_state;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

/**
 * The scheduled reconciler's retry entries go with their activity, their course's progress, their course and their learner.
 *
 * Each case seeds two activities in two courses, two learners and the reconciler's own cursor and watermark, and checks
 * that only the entries of what went are removed.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::interactivevideo_delete_instance
 * @covers     ::interactivevideo_reset_userdata
 * @covers     \mod_interactivevideo\hook_callbacks::delete_reconcile_retries
 * @covers     \mod_interactivevideo\hook_callbacks::delete_course_reconcile_retries
 * @covers     \mod_interactivevideo\local\reconciler_state::forget_user
 */
final class reconcile_retry_lifecycle_test extends \advanced_testcase {
    /** @var \stdClass The first course. */
    private $course;

    /** @var \stdClass The activity of the first course. */
    private $one;

    /** @var \stdClass The activity of the second course. */
    private $two;

    /** @var int A learner with entries in both activities. */
    private $alice;

    /** @var int A learner with an entry in the first activity. */
    private $bob;

    /**
     * Two courses with an activity each, two learners on the retry list, and the reconciler's cursor and watermark.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo');
        $this->course = $this->getDataGenerator()->create_course();
        $this->one = $generator->create_instance(['course' => $this->course->id]);
        $this->two = $generator->create_instance(['course' => $this->getDataGenerator()->create_course()->id]);
        $this->alice = (int) $this->getDataGenerator()->create_user()->id;
        $this->bob = (int) $this->getDataGenerator()->create_user()->id;

        set_config('reconcile_cursor', '{"pass":"repair"}', 'mod_interactivevideo');
        set_config('reconcile_lastrun', '1000', 'mod_interactivevideo');
        $entry = ['n' => 1, 'post' => false];
        $this->store([
            "{$this->one->id}:{$this->alice}" => $entry,
            "{$this->one->id}:{$this->bob}" => $entry,
            "{$this->two->id}:{$this->alice}" => $entry,
        ]);
    }

    /**
     * Store a retry list.
     *
     * @param array $list "instanceid:userid" => entry.
     * @return void
     */
    private function store(array $list): void {
        reconciler_state::change_retry_list(function () use ($list) {
            return $list;
        });
    }

    /**
     * The retry list as stored.
     *
     * @return string[] "instanceid:userid" keys.
     */
    private function listed(): array {
        return array_keys(reconciler_state::retry_list());
    }

    /**
     * The reconciler's cursor and watermark are still there.
     *
     * @return void
     */
    private function assert_position_kept(): void {
        $this->assertSame('{"pass":"repair"}', get_config('mod_interactivevideo', 'reconcile_cursor'), 'the cursor went');
        $this->assertSame('1000', get_config('mod_interactivevideo', 'reconcile_lastrun'), 'the watermark went');
    }

    /**
     * Deleting an activity removes its entries; the other activity's entry stays.
     *
     * @return void
     */
    public function test_deleting_an_activity_removes_its_entries(): void {
        $this->setAdminUser();
        // Without the recycle bin, which would back the activity up first.
        set_config('coursebinenable', 0, 'tool_recyclebin');
        // Core moved the deletion from a global function to the format actions in 5.2.
        $actions = \core_courseformat\formatactions::cm($this->course->id);
        if (method_exists($actions, 'delete')) {
            $actions->delete($this->one->cmid);
        } else {
            course_delete_module($this->one->cmid);
        }

        $this->assertSame(["{$this->two->id}:{$this->alice}"], $this->listed());
        $this->assert_position_kept();
    }

    /**
     * A course reset of completion removes the course's entries; a reset that keeps completion keeps them.
     *
     * @return void
     */
    public function test_a_completion_reset_removes_the_course_entries(): void {
        $all = $this->listed();
        $this->assertCount(3, $all, 'fixture');

        interactivevideo_reset_userdata((object) [
            'courseid' => $this->course->id,
            'reset_completion' => 0,
            'reset_gradebook_grades' => 0,
        ]);
        $this->assertSame($all, $this->listed(), 'a reset that keeps completion took entries');

        interactivevideo_reset_userdata((object) [
            'courseid' => $this->course->id,
            'reset_completion' => 1,
            'reset_gradebook_grades' => 0,
        ]);
        $this->assertSame(["{$this->two->id}:{$this->alice}"], $this->listed());
        $this->assert_position_kept();
    }

    /**
     * Deleting an account removes the learner's entries in every activity; another learner's stay.
     *
     * @return void
     */
    public function test_deleting_an_account_removes_its_entries(): void {
        hook_callbacks::delete_reconcile_retries(new \core_user\hook\before_user_deleted(\core_user::get_user($this->alice)));

        $this->assertSame(["{$this->one->id}:{$this->bob}"], $this->listed());
        $this->assert_position_kept();

        // The real path: the hook is registered and delete_user() dispatches it.
        delete_user(\core_user::get_user($this->bob));
        $this->assertSame([], $this->listed());
        $this->assert_position_kept();
    }

    /**
     * Deleting a course removes the entries of its activities; another course's stay.
     *
     * @return void
     */
    public function test_deleting_a_course_removes_its_entries(): void {
        hook_callbacks::delete_course_reconcile_retries(new \core_course\hook\before_course_deleted($this->course));

        $this->assertSame(["{$this->two->id}:{$this->alice}"], $this->listed());
        $this->assert_position_kept();

        // The real path, with the entries back and the course deleted.
        $this->store([
            "{$this->one->id}:{$this->bob}" => ['n' => 1, 'post' => false],
            "{$this->two->id}:{$this->alice}" => ['n' => 1, 'post' => false],
        ]);
        delete_course($this->course, false);
        $this->assertSame(["{$this->two->id}:{$this->alice}"], $this->listed());
        $this->assert_position_kept();
    }
}
