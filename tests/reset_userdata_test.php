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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/interactivevideo/lib.php');

/**
 * The course reset of completion data and the learners' files.
 *
 * @package    mod_interactivevideo
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_reset_userdata')]
final class reset_userdata_test extends \advanced_testcase {
    /**
     * The form data of a course reset that resets this module's completion only.
     *
     * @param int $courseid The course.
     * @return \stdClass
     */
    private function reset_data(int $courseid): \stdClass {
        return (object) ['courseid' => $courseid, 'reset_completion' => 1, 'reset_gradebook_grades' => 0];
    }

    /**
     * The reset removes the learners' attachments from every activity of the course.
     *
     * @return void
     */
    public function test_the_reset_removes_the_learners_files(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $course->id]);
        $context = \context_module::instance($instance->cmid);
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_interactivevideo',
            'filearea' => 'attachments',
            'itemid' => 1,
            'filepath' => '/',
            'filename' => 'answer.txt',
        ], 'an answer');

        interactivevideo_reset_userdata($this->reset_data((int) $course->id));

        $this->assertTrue($fs->is_area_empty($context->id, 'mod_interactivevideo', 'attachments'));
    }

    /**
     * A course whose only activity row lost its course module still resets.
     *
     * @return void
     */
    public function test_a_course_without_course_modules_resets(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')
            ->create_instance(['course' => $course->id]);
        $DB->delete_records('course_modules', ['id' => $instance->cmid]);

        $status = interactivevideo_reset_userdata($this->reset_data((int) $course->id));

        $this->assertFalse($status[0]['error']);
    }

    /**
     * A reset submitted with the boxes unticked, which the form then leaves out, raises no warning and touches nothing.
     *
     * @return void
     */
    public function test_a_reset_without_the_unticked_boxes_raises_no_warning(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->get_plugin_generator('mod_interactivevideo')->create_instance(['course' => $course->id]);
        $warnings = [];
        set_error_handler(function (int $number, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $status = interactivevideo_reset_userdata((object) ['courseid' => (int) $course->id]);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
        $this->assertSame([], $status);
    }
}
