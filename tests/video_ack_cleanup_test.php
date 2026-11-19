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

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

/**
 * Video acknowledgements do not outlive the activity or the course they were recorded under.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_delete_instance')]
#[CoversMethod(hook_callbacks::class, 'delete_course_video_acknowledgements')]
final class video_ack_cleanup_test extends \advanced_testcase {
    /**
     * Store an acknowledgement.
     *
     * @param int $userid The user.
     * @param \context $context Where.
     * @return int The row id.
     */
    private function acknowledge(int $userid, \context $context): int {
        global $DB;
        return (int) $DB->insert_record('interactivevideo_videoack', (object) [
            'userid' => $userid,
            'contextid' => $context->id,
            'contenthash' => sha1('video' . $userid . '/' . $context->id),
            'violations' => '[]',
            'acktext' => 'Read.',
            'timecreated' => time(),
        ]);
    }

    /**
     * A course with one activity, and the rows under the course and module contexts.
     *
     * @param \stdClass $user The user who acknowledged.
     * @return array [course, cm, row under the course, row under the module]
     */
    private function seed_course(\stdClass $user): array {
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $course->id]);
        $cm = get_coursemodule_from_instance('interactivevideo', $instance->id, 0, false, MUST_EXIST);
        return [
            $course,
            $cm,
            $this->acknowledge((int) $user->id, \context_course::instance($course->id)),
            $this->acknowledge((int) $user->id, \context_module::instance($cm->id)),
        ];
    }

    /**
     * Deleting the activity removes the rows of its module context; another activity's rows stay.
     *
     * @return void
     */
    public function test_deleting_the_cm_removes_its_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        [, $cm, $courserow, $modrow] = $this->seed_course($user);
        [, , $otherc, $otherm] = $this->seed_course($user);

        \core_courseformat\formatactions::cm($cm->course)->delete($cm->id);

        $this->assertFalse($DB->record_exists('interactivevideo_videoack', ['id' => $modrow]));
        $this->assertTrue($DB->record_exists('interactivevideo_videoack', ['id' => $courserow]));
        $this->assertTrue($DB->record_exists('interactivevideo_videoack', ['id' => $otherc]));
        $this->assertTrue($DB->record_exists('interactivevideo_videoack', ['id' => $otherm]));
    }

    /**
     * Deleting the course removes the rows under the course context and its children; another course's stay.
     *
     * @return void
     */
    public function test_deleting_the_course_removes_its_course_context_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        [$course, , $courserow, $modrow] = $this->seed_course($user);
        [, , $otherc, $otherm] = $this->seed_course($user);

        $hook = new \core_course\hook\before_course_deleted($course);
        hook_callbacks::delete_course_video_acknowledgements($hook);

        $this->assertFalse($DB->record_exists('interactivevideo_videoack', ['id' => $courserow]));
        $this->assertFalse($DB->record_exists('interactivevideo_videoack', ['id' => $modrow]), 'a child context');
        $this->assertTrue($DB->record_exists('interactivevideo_videoack', ['id' => $otherc]));
        $this->assertTrue($DB->record_exists('interactivevideo_videoack', ['id' => $otherm]));

        // The real path: the hook is registered and delete_course() fires it.
        [$second, , $secondrow] = $this->seed_course($user);
        delete_course($second, false);
        $this->assertFalse($DB->record_exists('interactivevideo_videoack', ['id' => $secondrow]));
        $this->assertTrue($DB->record_exists('interactivevideo_videoack', ['id' => $otherc]));
    }
}
