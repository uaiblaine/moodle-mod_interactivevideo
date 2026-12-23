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

namespace mod_interactivevideo\task;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * The task on its own, as a cron process that has loaded nothing else of the plugin runs it.
 *
 * This file requires none of the plugin's libraries on purpose; what the task does for a merged learner is tested by
 * {@see \mod_interactivevideo\local\unique_progress_test}.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(settle_merged_progress::class)]
#[CoversClass(\mod_interactivevideo\local\learner_results::class)]
final class settle_merged_progress_test extends \advanced_testcase {
    /**
     * The activity is written row by row, because the module generator would load the library the task has to load.
     *
     * @return void
     */
    #[RunInSeparateProcess]
    public function test_a_cron_process_that_loaded_nothing_settles_a_learner(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        require_once($CFG->libdir . '/gradelib.php');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $instanceid = (int) $DB->insert_record('interactivevideo', (object) [
            'course' => $course->id,
            'name' => 'Video',
            'grade' => 100,
            'timecreated' => 1,
            'timemodified' => 1,
        ]);
        $cmid = (int) $DB->insert_record('course_modules', (object) [
            'course' => $course->id,
            'module' => $DB->get_field('modules', 'id', ['name' => 'interactivevideo'], MUST_EXIST),
            'instance' => $instanceid,
            'section' => $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 0], MUST_EXIST),
        ]);
        grade_update('mod/interactivevideo', $course->id, 'mod', 'interactivevideo', $instanceid, 0, null, [
            'itemname' => 'Video',
            'gradetype' => GRADE_TYPE_VALUE,
            'grademax' => 100,
            'grademin' => 0,
        ]);
        $itemid = (int) $DB->insert_record('interactivevideo_items', (object) [
            'courseid' => $course->id,
            'cmid' => $cmid,
            'annotationid' => $instanceid,
            'contextid' => \context_module::instance($cmid)->id,
            'type' => 'richtext',
            'title' => 'One',
            'timestamp' => 5,
            'xp' => 10,
            'hascompletion' => 1,
            'completiontracking' => 'manual',
            'timecreated' => 1,
            'timemodified' => 1,
        ]);
        $DB->insert_record('interactivevideo_completion', (object) [
            'cmid' => $instanceid,
            'userid' => $student->id,
            'timecreated' => 1,
            'xp' => 10,
            'completeditems' => json_encode([(string) $itemid]),
            'completionpercentage' => 100,
            'completiondetails' => json_encode([json_encode(['id' => $itemid, 'xp' => 10])]),
        ]);
        $this->assertFalse(class_exists('interactivevideo_util', false), 'the precondition: nothing has loaded the library');

        $task = new settle_merged_progress();
        $task->set_custom_data(['pairs' => [[$instanceid, (int) $student->id]]]);
        $task->execute();

        $grades = grade_get_grades($course->id, 'mod', 'interactivevideo', $instanceid, $student->id);
        $this->assertEquals(100.0, (float) $grades->items[0]->grades[$student->id]->grade);
    }
}
