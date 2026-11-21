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
require_once($CFG->dirroot . '/mod/interactivevideo/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');

/**
 * A list of videos dropped on a course page as CSV, run through the handler to the activities it creates.
 *
 * The course has defaults, which is the path every column of the row is read on without a missing one
 * raising a warning; PHPUnit fails a test on a warning, so a read of an undefined name fails here too.
 *
 * @package    mod_interactivevideo
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('interactivevideo_dndupload_handle')]
#[CoversFunction('interactivevideo_dndupload_csv_columns')]
final class dndupload_csv_test extends \advanced_testcase {
    /** @var string The columns every row of these lists carries. */
    const HEADER = 'videourl,type,name,endtime,completion,completionpercentage,grade,gradepass,showdescription,'
        . 'displayasstartscreen';

    /** @var \stdClass The course. */
    private $course;

    /**
     * A course with defaults, as a teacher who drops the list.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecoursesettings', 1, 'mod_interactivevideo');

        $this->course = $this->getDataGenerator()->create_course();
        $DB->insert_record('interactivevideo_settings', (object) [
            'courseid' => $this->course->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'endscreentext' => '',
            'displayasstartscreen' => 0,
            'completion' => 0,
            'completionpercentage' => 0,
            'extendedcompletion' => '',
            'displayoptions' => json_encode(['usecustomposterimage' => 0, 'darkmode' => 1]),
        ]);
    }

    /**
     * Run the handler as core's drag-and-drop does: on a course module it created in section 0.
     *
     * @param string $csv The list.
     * @return array The created instances, oldest first.
     */
    private function drop(string $csv): array {
        global $DB;
        [, , , , $data] = prepare_new_moduleinfo_data($this->course, 'interactivevideo', 0);
        $data->coursemodule = $data->id = add_course_module($data);
        $uploadinfo = (object) ['course' => $this->course, 'coursemodule' => $data->coursemodule, 'draftitemid' => 0];

        $this->assertNotEmpty(interactivevideo_dndupload_handle($uploadinfo, $csv));
        return array_values($DB->get_records('interactivevideo', ['course' => $this->course->id], 'id'));
    }

    /**
     * A column the list does not define never reaches the activity; a defined one does.
     *
     * The early html5video branch leaves posterimage alone, so a posterimage column would be stored as
     * written. The name column is the control. Change that must make it fail: copy every header onto the
     * row again.
     *
     * @return void
     */
    public function test_unknown_columns_are_dropped(): void {
        $csv = self::HEADER . ",posterimage,bogus\n"
            . "https://example.com/media/lesson.mp4,html5video,Lesson one,60,0,0,0,0,0,0,https://example.com/x.png,y\n";

        [$instance] = $this->drop($csv);

        $this->assertSame('Lesson one', $instance->name, 'control: a defined column is stored');
        $this->assertEmpty($instance->posterimage, 'a column the list does not define was stored');
        $this->assertNotContains('posterimage', interactivevideo_dndupload_csv_columns());
        $this->assertContains('darkmode', interactivevideo_dndupload_csv_columns(), 'a display option may be set');
    }
}
